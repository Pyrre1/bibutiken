<?php

require_once __DIR__ . '/../../Core/RequestInput.php';

class LoginController
{
    public static function index(): void
    {
        if (Auth::isLoggedIn()) {
            header('Location: /admin');
            exit;
        }

        $error = null;

        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            if (!Security::validateCsrf($_POST['csrf_token'] ?? null)) {
                // Username unchecked here, so not logged: it may be a password typed in the wrong field.
                LoginLog::record(null, LoginLog::RESULT_CSRF);
                $error = 'Ogiltig begäran, försök igen.';
            } else {
                $result = Auth::attemptLogin(
                    RequestInput::string($_POST, 'username'),
                    RequestInput::string($_POST, 'password')
                );
                if ($result['success']) {
                    header('Location: /admin');
                    exit;
                }
                $error = $result['message'];
            }
        }

        require __DIR__ . '/../../Views/admin/login.php';
    }
}