<?php

class CustomerController
{
    /** POST actions on one customer: each needs customer_id to name an existing customer. */
    private const CUSTOMER_ACTIONS = ['edit_customer', 'anonymize_email', 'anonymize_full', 'set_roles'];

    public static function index(): void
    {
        require_once __DIR__ . '/../../Models/Customer.php';
        require_once __DIR__ . '/../../Models/CustomerRetention.php';
        require_once __DIR__ . '/../../Models/BlockedEmail.php';
        require_once __DIR__ . '/../../Core/RequestInput.php';

        Auth::requireLogin();

        $message    = null;
        $error      = null;
        $searchTerm = trim(RequestInput::string($_GET, 'q'));
        $viewId     = RequestInput::int($_GET, 'id') ?: null;
        // Set by "Kontrollera": the block row for the typed address, or false if it isn't blocked
        $checkedBlock = null;

        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            if (!Security::validateCsrf($_POST['csrf_token'] ?? null)) {
                $error = 'Ogiltig begäran, försök igen.';
            } else {
                $action     = RequestInput::string($_POST, 'action');
                $customerId = RequestInput::int($_POST, 'customer_id');
                if (in_array($action, self::CUSTOMER_ACTIONS, true)) {
                    self::requireExistingCustomer($customerId);
                }

                if ($action === 'edit_customer') {
                    $name  = trim(RequestInput::string($_POST, 'name'));
                    $email = trim(RequestInput::string($_POST, 'email'));
                    if ($name === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
                        $error = 'Ange ett giltigt namn och e-postadress.';
                    } else {
                        Customer::updateCustomer($customerId, $name, $email);
                        $message = 'Kundinformation uppdaterad.';
                    }
                    $viewId = $customerId;

                } elseif ($action === 'anonymize_email') {
                    Customer::anonymizeEmail($customerId);
                    $message = 'Mejlutskick till kunden stoppat.';
                    $viewId  = $customerId;

                } elseif ($action === 'anonymize_full') {
                    $confirmName  = trim(RequestInput::string($_POST, 'confirm_name'));
                    $confirmEmail = trim(RequestInput::string($_POST, 'confirm_email'));
                    $customer     = Customer::getCustomerById($customerId);
                    if (
                        mb_strtolower($confirmName)  !== mb_strtolower($customer['name']) ||
                        strtolower($confirmEmail) !== strtolower($customer['email'])
                    ) {
                        $error  = 'Namn eller e-post stämmer inte — ingen ändring gjordes.';
                        $viewId = $customerId;
                    } else {
                        Customer::anonymizeCustomer($customerId);
                        $message = 'Kunden är raderad enligt GDPR.';
                        $viewId  = $customerId;
                    }

                } elseif ($action === 'set_roles') {
                    $roleIds = self::knownRoleIds(RequestInput::intList($_POST, 'roles'));
                    Customer::setCustomerRoles($customerId, $roleIds);
                    $message = 'Roller uppdaterade.';
                    $viewId  = $customerId;

                } elseif ($action === 'prune_inactive') {
                    $prunedCount = CustomerRetention::pruneInactive(CustomerRetention::currentCutoffDate());
                    $message     = $prunedCount . ' kunder gallrade.';

                } elseif ($action === 'block_email') {
                    [$message, $error] = self::blockEmail(
                        trim(RequestInput::string($_POST, 'email')),
                        trim(RequestInput::string($_POST, 'reason'))
                    );

                } elseif ($action === 'check_blocked') {
                    $email = trim(RequestInput::string($_POST, 'email'));
                    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
                        $error = 'Ange en giltig e-postadress.';
                    } else {
                        $checkedBlock = BlockedEmail::findByEmail($email) ?? false;
                    }

                } elseif ($action === 'unblock_email') {
                    $unblocked = BlockedEmail::removeIfAddressMatches(
                        RequestInput::int($_POST, 'block_id'),
                        trim(RequestInput::string($_POST, 'email'))
                    );
                    if ($unblocked) {
                        $message = 'Spärren borttagen. Adressen kan få mejl och anmälas igen.';
                    } else {
                        $error = 'Adressen stämmer inte med spärren — ingen ändring gjordes.';
                    }
                }
            }
        }

        $roleFilter    = self::roleFilter();
        $blockedEmails = BlockedEmail::all();
        $searchResults = [];

        if ($searchTerm !== '') {
            $searchResults = Customer::searchCustomers($searchTerm);
        }

        $allCustomers = (!$viewId && $searchTerm === '')
            ? Customer::getAllCustomers($roleFilter)
            : [];

        $customer = null;
        $allRoles = Customer::getAllRoles();
        $retentionCutoff = CustomerRetention::currentCutoffDate();
        $inactiveCount   = $allCustomers !== [] ? CustomerRetention::countInactive($retentionCutoff) : 0;

        if ($viewId) {
            $customer = Customer::getCustomerById($viewId);
        }

        $pageTitle    = 'Kunder';
        $activePage   = 'customers';
        $extraScripts = ['/assets/js/admin-customers.js'];
        $extraStyles  = ['/assets/css/admin-customers.css', '/assets/css/admin-modal.css'];

        require __DIR__ . '/../../Views/admin/_header.php';
        require __DIR__ . '/../../Views/admin/kunder.php';
        require __DIR__ . '/../../Views/admin/_footer.php';
    }
    
public static function exportCsv(): void
    {
        require_once __DIR__ . '/../../Models/Customer.php';
        require_once __DIR__ . '/../../Core/RequestInput.php';

        Auth::requireLogin();

        error_reporting(E_ALL & ~E_DEPRECATED);

        $roleFilter = self::roleFilter();
        $customers  = Customer::getAllCustomers($roleFilter);
        $customers  = array_filter($customers, fn($c) => !$c['has_ingen_mejl']);

        $rolePart = $roleFilter
            ? '-' . preg_replace('/[^a-z0-9_]/', '', $roleFilter)
            : '-alla';
        $filename = 'kunder' . $rolePart . '-' . date('Y-m-d') . '.csv';

        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . $filename . '"');

        $out = fopen('php://output', 'w');
        fwrite($out, "\xEF\xBB\xBF");

        fputcsv($out, ['Namn', 'Inga mejl', 'E-post', 'Roller', 'Antal order', 'Kund sedan'], ';', '"', '');
        foreach ($customers as $row) {
            fputcsv($out, [
                $row['name'],
                $row['has_ingen_mejl'] ? 'JA - skicka ej mejl' : '',
                $row['email'],
                $row['role_names'] ?? '',
                $row['order_count'],
                date('Y-m-d', strtotime($row['created_at'])),
            ], ';', '"', '');
        }

        fclose($out);
        exit;
    }

    /** Customers are deleted only by "Gallra gamla kunder", so an unknown id is a tampered request (or a stale tab). */
    /**
     * The address is not shown back: the list holds only the reason and date (141).
     * @return array{0: ?string, 1: ?string} [message, error]
     */
    private static function blockEmail(string $email, string $reason): array
    {
        if (!filter_var($email, FILTER_VALIDATE_EMAIL) || $reason === '' || mb_strlen($reason) > BlockedEmail::REASON_MAX_LENGTH) {
            return [null, 'Ange en giltig e-postadress och en orsak (högst ' . BlockedEmail::REASON_MAX_LENGTH . ' tecken).'];
        }
        if (!BlockedEmail::add($email, $reason)) {
            return ['Adressen var redan spärrad.', null];
        }
        return ['Adressen är spärrad. Den får inga mejl och kan inte anmälas eller beställa.', null];
    }

    private static function requireExistingCustomer(int $customerId): void
    {
        if (Customer::getCustomerById($customerId) === null) {
            throw new BadRequestException("Unknown customer_id {$customerId}");
        }
    }

    /**
     * @param array<int|string, int> $roleIds
     * @return list<int>
     */
    private static function knownRoleIds(array $roleIds): array
    {
        $knownIds = array_map('intval', array_column(Customer::getAllRoles(), 'id'));
        $unknown  = array_diff($roleIds, $knownIds);
        if ($unknown !== []) {
            throw new BadRequestException('Unknown role id ' . implode(', ', $unknown));
        }
        return array_values($roleIds);
    }

    /** ?role= (empty) means no filter, as in the view's role links and hidden field. */
    private static function roleFilter(): ?string
    {
        $roleFilter = RequestInput::string($_GET, 'role');
        return $roleFilter === '' ? null : $roleFilter;
    }
}