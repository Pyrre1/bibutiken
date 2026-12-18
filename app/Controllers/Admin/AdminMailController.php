<?php

class AdminMailController
{
    public static function index(): void
    {
        require_once __DIR__ . '/../../Core/MailService.php';
        require_once __DIR__ . '/../../Core/OrderMailVars.php';

        Auth::requireLogin();

        $pdo     = Database::getConnection();
        $message = null;
        $error   = null;
        // Typed values of a save that failed validation, so the view can refill that form.
        // Never set on a failed CSRF check: a forged POST must not pre-fill a template.
        $failedTemplate = null;

        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            if (!Security::validateCsrf($_POST['csrf_token'] ?? null)) {
                $error = 'Ogiltig begäran, försök igen.';
            } else {
                $action = $_POST['action'] ?? '';

                if ($action === 'save_template') {
                    $id      = (int)($_POST['template_id'] ?? 0);
                    $namn    = trim($_POST['namn']     ?? '');
                    $amne    = trim($_POST['amne']     ?? '');
                    $brodtext = trim($_POST['brodtext'] ?? '');
                    $roll    = trim($_POST['roll']     ?? '');
                    $unknownPlaceholders = OrderMailVars::unknownPlaceholders($amne . "\n" . $brodtext);

                    if ($namn === '' || $amne === '' || $brodtext === '' || $roll === '') {
                        $error = 'Alla fält måste fyllas i.';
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
                    $id = (int)($_POST['template_id'] ?? 0);
                    if ($id > 0) {
                        $pdo->prepare('DELETE FROM mail_templates WHERE id = ?')->execute([$id]);
                        $message = 'Mall borttagen.';
                    }
                }
            }
        }

        // Fetch all templates, newest first within each roll
        $templates = $pdo->query(
            'SELECT id, namn, amne, brodtext, roll, created_at, updated_at
              FROM mail_templates
              ORDER BY roll ASC, namn ASC'
        )->fetchAll();

        // Distinct roles for the dropdown (existing in DB + known defaults)
        $existingRoles = array_unique(array_column($templates, 'roll'));
        $knownRoles    = ['vinterfoder', 'nyhetsbrev', 'upplevelse', 'generell'];
        $allRoles      = array_unique(array_merge($knownRoles, $existingRoles));
        sort($allRoles);

        $pageTitle    = 'Mejlmallar';
        $activePage   = 'mail';
        $extraStyles  = ['/assets/css/admin-modal.css'];
        $extraScripts = ['/assets/js/admin-mail.js'];

        require __DIR__ . '/../../Views/admin/_header.php';
        require __DIR__ . '/../../Views/admin/mejl.php';
        require __DIR__ . '/../../Views/admin/_footer.php';
    }
}