<?php

require_once __DIR__ . '/../Core/Database.php';
require_once __DIR__ . '/../Core/AnonymizedEmail.php';

class Customer
{
    private const NO_MAIL_ROLE = 'ingen_mejl';
    private const ANONYMIZED_NAME = 'Raderad på begäran';
    private const ERASED_SUBJECT = '(raderad)';

    /**
     * Returns the customer with this email, or creates one with $roleForNewCustomer.
     * Only the public forms call this, where anyone can type any address: an existing
     * customer's name and roles are never changed (the owner's ingen_mejl block, an unsubscribe).
     */
    public static function findOrCreateCustomer(string $name, string $email, string $roleForNewCustomer = 'vinterfoder'): int
    {
        $email = strtolower(trim($email));
        $name  = trim($name);

        return Database::transaction(static function (PDO $pdo) use ($name, $email, $roleForNewCustomer): int {
            $stmt = $pdo->prepare('SELECT id FROM customers WHERE email = ?');
            $stmt->execute([$email]);
            $existingId = $stmt->fetchColumn();
            if ($existingId !== false) {
                return (int) $existingId;
            }

            $pdo->prepare('INSERT INTO customers (name, email) VALUES (?, ?)')
                ->execute([$name, $email]);
            $customerId = (int) $pdo->lastInsertId();

            $pdo->prepare(
                'INSERT IGNORE INTO customer_role_assignments (customer_id, role_id)
                 SELECT ?, id FROM customer_roles WHERE name = ?'
            )->execute([$customerId, $roleForNewCustomer]);

            return $customerId;
        });
    }

    public static function searchCustomers(string $term): array
    {
        $pdo = Database::getConnection();
        $like = '%' . $term . '%';
        $stmt = $pdo->prepare(
            'SELECT c.id, c.name, c.email, c.created_at,
                    COUNT(o.id) AS order_count
            FROM customers c
            LEFT JOIN pre_orders o ON o.customer_id = c.id
            WHERE c.email LIKE ? OR c.name LIKE ?
            GROUP BY c.id
            ORDER BY c.name ASC'
        );
        $stmt->execute([$like, $like]);
        return $stmt->fetchAll();
    }

    /**
     * "Stoppa mejlutskick": no more mail, order history and name kept (decision 2026-12-22).
     * Not a GDPR erase: an erase request is anonymizeCustomer().
     */
    public static function anonymizeEmail(int $customerId): void
    {
        self::anonymize($customerId, false);
    }

    /** GDPR erase: name and address removed everywhere the app keeps them; orders kept. */
    public static function anonymizeCustomer(int $customerId): void
    {
        self::anonymize($customerId, true);
    }

    /** One transaction: a failure part-way must not leave the customer without the ingen_mejl block. */
    private static function anonymize(int $customerId, bool $removeName): void
    {
        Database::transaction(static function (PDO $pdo) use ($customerId, $removeName): void {
            // Looked up before any change: a missing role must not leave the customer with no roles
            $noMailRoleId = self::noMailRoleId($pdo);
            $oldEmail = self::emailOf($pdo, $customerId);
            $anonymizedEmail = AnonymizedEmail::forCustomer($customerId);

            $pdo->prepare('UPDATE customers SET email = ? WHERE id = ?')
                ->execute([$anonymizedEmail, $customerId]);
            if ($removeName) {
                $pdo->prepare('UPDATE customers SET name = ? WHERE id = ?')
                    ->execute([self::ANONYMIZED_NAME, $customerId]);
            }

            $pdo->prepare('DELETE FROM customer_role_assignments WHERE customer_id = ?')
                ->execute([$customerId]);
            $pdo->prepare('INSERT INTO customer_role_assignments (customer_id, role_id) VALUES (?, ?)')
                ->execute([$customerId, $noMailRoleId]);

            self::scrubMailLog($pdo, $customerId, $oldEmail, $anonymizedEmail, $removeName);

            $pdo->prepare('DELETE FROM preorder_rejected_log WHERE LOWER(attempted_email) = ?')
                ->execute([$oldEmail]);
        });
    }

    /**
     * Rows without customer_id (reminder confirmation mails, 28b) are found by address.
     * error_msg is PHPMailer's ErrorInfo, which can name the address; the subject has
     * placeholders substituted, so it can hold the name.
     */
    private static function scrubMailLog(
        PDO $pdo,
        int $customerId,
        string $oldEmail,
        string $anonymizedEmail,
        bool $removeName
    ): void {
        $subjectSql = $removeName ? ', subject = ?' : '';
        $params = $removeName
            ? [$anonymizedEmail, self::ERASED_SUBJECT, $customerId, $oldEmail]
            : [$anonymizedEmail, $customerId, $oldEmail];
        $pdo->prepare(
            "UPDATE mail_log SET recipient = ?, error_msg = NULL{$subjectSql}
             WHERE customer_id = ? OR LOWER(recipient) = ?"
        )->execute($params);
    }

    private static function emailOf(PDO $pdo, int $customerId): string
    {
        $stmt = $pdo->prepare('SELECT email FROM customers WHERE id = ?');
        $stmt->execute([$customerId]);
        $email = $stmt->fetchColumn();
        if ($email === false) {
            throw new RuntimeException('Customer ' . $customerId . ' does not exist');
        }
        return strtolower((string) $email);
    }

    /** Role ids differ between databases with another history (live import, id gaps). */
    private static function noMailRoleId(PDO $pdo): int
    {
        $stmt = $pdo->prepare('SELECT id FROM customer_roles WHERE name = ?');
        $stmt->execute([self::NO_MAIL_ROLE]);
        $roleId = $stmt->fetchColumn();
        if ($roleId === false) {
            throw new RuntimeException('Role ' . self::NO_MAIL_ROLE . ' is missing in customer_roles');
        }
        return (int) $roleId;
    }

    // Edit customer info
    public static function updateCustomer(int $customerId, string $name, string $email): void
    {
        $pdo = Database::getConnection();
        $pdo->prepare('UPDATE customers SET name = ?, email = ? WHERE id = ?')
            ->execute([trim($name), strtolower(trim($email)), $customerId]);
    }

    // Get customer with roles and orders
    public static function getCustomerById(int $customerId): ?array
    {
        $pdo = Database::getConnection();
        $stmt = $pdo->prepare(
            'SELECT c.id, c.name, c.email, c.created_at
            FROM customers c WHERE c.id = ?'
        );
        $stmt->execute([$customerId]);
        $customer = $stmt->fetch();
        if (!$customer) return null;

        $stmt2 = $pdo->prepare(
            'SELECT r.id, r.name FROM customer_roles r
            JOIN customer_role_assignments a ON a.role_id = r.id
            WHERE a.customer_id = ?'
        );
        $stmt2->execute([$customerId]);
        $customer['roles'] = $stmt2->fetchAll();

        $stmt3 = $pdo->prepare(
            'SELECT o.id, o.order_number, o.created_at, o.is_delivered, o.has_manual_work
            FROM pre_orders o
            WHERE o.customer_id = ?
            ORDER BY o.created_at DESC'
        );
        $stmt3->execute([$customerId]);
        $customer['orders'] = $stmt3->fetchAll();

        return $customer;
    }

    /**
     * Remove a single role from a customer by role name.
     * Logs the unsubscribe timestamp on the role assignment row.
     * Returns true if role was present and removed, false if not found.
     */
    public static function removeRole(int $customerId, string $roleName): bool
    {
        $pdo = Database::getConnection();

        $stmt = $pdo->prepare(
            'SELECT cr.id FROM customer_roles cr
            JOIN customer_role_assignments cra ON cra.role_id = cr.id
            WHERE cra.customer_id = ? AND cr.name = ?'
        );
        $stmt->execute([$customerId, $roleName]);
        $role = $stmt->fetch();

        if (!$role) {
            return false;
        }

        $roleId = (int)$role['id'];

        $pdo->prepare(
            'DELETE FROM customer_role_assignments
            WHERE customer_id = ? AND role_id = ?'
        )->execute([$customerId, $roleId]);

        $pdo->prepare(
            'INSERT INTO customer_role_unsubscribed (customer_id, role_id)
            VALUES (?, ?)'
        )->execute([$customerId, $roleId]);

        return true;
    }

    /**
     * Adds a role; a role the customer already has keeps its subscribed_at (the consent date).
     * Selecting from customers makes an unknown id a no-op instead of a foreign key error.
     */
    public static function addRole(int $customerId, string $roleName): void
    {
        Database::getConnection()->prepare(
            'INSERT IGNORE INTO customer_role_assignments (customer_id, role_id)
            SELECT c.id, cr.id FROM customers c JOIN customer_roles cr ON cr.name = ?
            WHERE c.id = ?'
        )->execute([$roleName, $customerId]);
    }

    /**
     * Returns role names that are allowed to be unsubscribed via email link.
     * Driven by the unsubscribable column in customer_roles — no hardcoding.
     */
    public static function getUnsubscribableRoles(): array
    {
        $pdo = Database::getConnection();
        $stmt = $pdo->query(
            'SELECT name FROM customer_roles WHERE unsubscribable = 1'
        );
        return $stmt->fetchAll(\PDO::FETCH_COLUMN);
    }

    /**
     * Check if a customer exists and has a specific role.
     * Returns the customer row or null.
     */
    public static function getCustomerWithRole(int $customerId, string $roleName): ?array
    {
        $pdo = Database::getConnection();

        $stmt = $pdo->prepare(
            'SELECT c.id, c.name, c.email
            FROM customers c
            JOIN customer_role_assignments cra ON cra.customer_id = c.id
            JOIN customer_roles cr ON cr.id = cra.role_id
            WHERE c.id = ? AND cr.name = ?'
        );
        $stmt->execute([$customerId, $roleName]);
        $row = $stmt->fetch();

        return $row ?: null;
    }

    public static function getAllRoles(): array
    {
        $pdo = Database::getConnection();
        return $pdo->query('SELECT id, name FROM customer_roles ORDER BY id')->fetchAll();
    }

    /**
     * Admin role checkboxes. Only changes what changed: a kept role keeps subscribed_at
     * (the consent date), a removed one is recorded in customer_role_unsubscribed like
     * an unsubscribe by link. Unknown role ids fail before any change.
     *
     * @param list<int> $roleIds
     */
    public static function setCustomerRoles(int $customerId, array $roleIds): void
    {
        Database::transaction(static function (PDO $pdo) use ($customerId, $roleIds): void {
            $wantedRoleIds = array_values(array_unique(array_map('intval', $roleIds)));
            self::requireKnownRoleIds($pdo, $wantedRoleIds);

            $stmt = $pdo->prepare('SELECT role_id FROM customer_role_assignments WHERE customer_id = ?');
            $stmt->execute([$customerId]);
            $currentRoleIds = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));

            $delete = $pdo->prepare('DELETE FROM customer_role_assignments WHERE customer_id = ? AND role_id = ?');
            $recordUnsubscribe = $pdo->prepare(
                'INSERT INTO customer_role_unsubscribed (customer_id, role_id) VALUES (?, ?)'
            );
            foreach (array_diff($currentRoleIds, $wantedRoleIds) as $removedRoleId) {
                $delete->execute([$customerId, $removedRoleId]);
                $recordUnsubscribe->execute([$customerId, $removedRoleId]);
            }

            // IGNORE: the customer may confirm the same role by link at the same moment
            $add = $pdo->prepare('INSERT IGNORE INTO customer_role_assignments (customer_id, role_id) VALUES (?, ?)');
            foreach (array_diff($wantedRoleIds, $currentRoleIds) as $addedRoleId) {
                $add->execute([$customerId, $addedRoleId]);
            }
        });
    }

    /**
     * INSERT IGNORE turns a foreign key error into a warning, so unknown ids are checked first.
     *
     * @param list<int> $roleIds
     */
    private static function requireKnownRoleIds(PDO $pdo, array $roleIds): void
    {
        if ($roleIds === []) {
            return;
        }
        $placeholders = implode(',', array_fill(0, count($roleIds), '?'));
        $stmt = $pdo->prepare("SELECT COUNT(*) FROM customer_roles WHERE id IN ($placeholders)");
        $stmt->execute($roleIds);
        if ((int) $stmt->fetchColumn() !== count($roleIds)) {
            throw new InvalidArgumentException('Unknown role id in ' . implode(',', $roleIds));
        }
    }

    /**
     * Returns all customers, optionally filtered by role name.
     * Each row includes order_count and has_ingen_mejl flag.
     */
    public static function getAllCustomers(?string $roleFilter = null): array
    {
        $pdo = Database::getConnection();

        $noMailId = $pdo->query(
            'SELECT id FROM customer_roles WHERE name = "ingen_mejl"'
        )->fetchColumn();

        $sql = 'SELECT c.id, c.name, c.email, c.created_at,
                    COUNT(DISTINCT o.id) AS order_count,
                    MAX(CASE WHEN ra.role_id = ' . (int)$noMailId . ' THEN 1 ELSE 0 END) AS has_ingen_mejl,
                    GROUP_CONCAT(DISTINCT r.name ORDER BY r.id SEPARATOR ", ") AS role_names
                FROM customers c
                LEFT JOIN pre_orders o ON o.customer_id = c.id
                LEFT JOIN customer_role_assignments ra ON ra.customer_id = c.id
                LEFT JOIN customer_roles r ON r.id = ra.role_id';

        if ($roleFilter !== null) {
            $sql .= ' WHERE c.id IN (
                        SELECT customer_id FROM customer_role_assignments
                        JOIN customer_roles ON customer_roles.id = customer_role_assignments.role_id
                        WHERE customer_roles.name = ?
                    )';
        }

        $sql .= ' GROUP BY c.id ORDER BY c.name ASC';

        $stmt = $pdo->prepare($sql);
        $stmt->execute($roleFilter !== null ? [$roleFilter] : []);
        return $stmt->fetchAll();
    }
}