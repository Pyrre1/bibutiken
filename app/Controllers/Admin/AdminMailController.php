<?php

class AdminMailController
{
    private const TEMPLATE_ROLES = ['vinterfoder', 'nyhetsbrev', 'upplevelse', 'generell'];

    public static function index(): void
    {
        require_once __DIR__ . '/../../Core/MailService.php';
        require_once __DIR__ . '/../../Core/OrderMailVars.php';
        require_once __DIR__ . '/../../Core/RequestInput.php';
        require_once __DIR__ . '/../../Models/MailTemplate.php';

        Auth::requireLogin();

        $pdo     = Database::getConnection();
        $message = null;
        $error   = null;
        // Typed values of a save that failed validation, so the view can refill that form.
        // Never set on a failed CSRF check: a forged POST must not pre-fill a template.
        $failedTemplate = null;
        $allRoles = self::allowedRoles($pdo);

        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            if (!Security::validateCsrf($_POST['csrf_token'] ?? null)) {
                $error = 'Ogiltig begäran, försök igen.';
            } else {
                $action = RequestInput::string($_POST, 'action');

                if ($action === 'save_template') {
                    $id       = RequestInput::int($_POST, 'template_id');
                    $namn     = trim(RequestInput::string($_POST, 'namn'));
                    $amne     = trim(RequestInput::string($_POST, 'amne'));
                    $brodtext = trim(RequestInput::string($_POST, 'brodtext'));
                    // A system template keeps its stored role: the app looks it up by key, not role
                    $systemTemplate = self::systemTemplate($id);
                    $roll = $systemTemplate !== null
                        ? $systemTemplate['roll']
                        : trim(RequestInput::string($_POST, 'roll'));
                    $unknownPlaceholders = OrderMailVars::unknownPlaceholders($amne . "\n" . $brodtext);

                    if ($namn === '' || $amne === '' || $brodtext === '' || $roll === '') {
                        $error = 'Alla fält måste fyllas i.';
                    } elseif (!in_array($roll, $allRoles, true)) {
                        $error = 'Okänd roll.';
                    } elseif ($unknownPlaceholders !== []) {
                        $error = 'Mallen sparades inte. Okänd variabel: '
                            . implode(', ', $unknownPlaceholders)
                            . '. Tillåtna: {namn}, {varor}, {ordernr}.';
                    }

                    if ($error !== null) {
                        $failedTemplate = [
                            'id'       => $id,
                            'namn'     => $namn,
                            'amne'     => $amne,
                            'brodtext' => $brodtext,
                            'roll'     => $roll,
                        ];
                    } elseif ($id > 0) {
                        $stmt = $pdo->prepare(
                            'UPDATE mail_templates
                              SET namn = ?, amne = ?, brodtext = ?, roll = ?, updated_at = NOW()
                              WHERE id = ?'
                        );
                        $stmt->execute([$namn, $amne, $brodtext, $roll, $id]);
                        $message = 'Mall uppdaterad.';
                    } else {
                        $stmt = $pdo->prepare(
                            'INSERT INTO mail_templates (namn, amne, brodtext, roll, created_at, updated_at)
                              VALUES (?, ?, ?, ?, NOW(), NOW())'
                        );
                        $stmt->execute([$namn, $amne, $brodtext, $roll]);
                        $message = 'Mall skapad.';
                    }

                } elseif ($action === 'delete_template') {
                    $id = RequestInput::int($_POST, 'template_id');
                    if (self::systemTemplate($id) !== null) {
                        $error = 'Systemmallar kan inte tas bort.';
                    } elseif ($id > 0) {
                        $pdo->prepare('DELETE FROM mail_templates WHERE id = ?')->execute([$id]);
                        $message = 'Mall borttagen.';
                    }
                }
            }
        }

        // Fetch all templates, newest first within each roll
        $templates = $pdo->query(
            'SELECT id, system_key, namn, amne, brodtext, roll, created_at, updated_at
              FROM mail_templates
              ORDER BY roll ASC, namn ASC'
        )->fetchAll();

        $pageTitle    = 'Mejlmallar';
        $activePage   = 'mail';
        $extraStyles  = ['/assets/css/admin-modal.css'];
        $extraScripts = ['/assets/js/admin-mail.js'];

        require __DIR__ . '/../../Views/admin/_header.php';
        require __DIR__ . '/../../Views/admin/mejl.php';
        require __DIR__ . '/../../Views/admin/_footer.php';
    }

    /** @return array{system_key: string, roll: string}|null The template's system fields, or null if it has none. */
    private static function systemTemplate(int $templateId): ?array
    {
        if ($templateId <= 0) {
            return null;
        }
        $fields = MailTemplate::findSystemFields($templateId);
        return $fields !== null && $fields['system_key'] !== null ? $fields : null;
    }

    /**
     * Known roles plus any role already stored. A stored role missing from the dropdown
     * would make the <select> fall back to its first option and change the role on save.
     *
     * @return list<string>
     */
    private static function allowedRoles(PDO $pdo): array
    {
        $storedRoles = $pdo->query('SELECT DISTINCT roll FROM mail_templates')->fetchAll(PDO::FETCH_COLUMN);
        $allowedRoles = array_values(array_unique(array_merge(self::TEMPLATE_ROLES, $storedRoles)));
        sort($allowedRoles);
        return $allowedRoles;
    }
}
