<?php

require_once __DIR__ . '/../../Models/Banner.php';
require_once __DIR__ . '/../../Core/Database.php';
require_once __DIR__ . '/../../Models/Settings.php';
require_once __DIR__ . '/../../Core/RequestInput.php';

class BannerController
{
    public static function index(): void
    {
        Auth::requireLogin();

        $error = null;
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            if (!Security::validateCsrf($_POST['csrf_token'] ?? null)) {
                $error = 'Ogiltig begäran, försök igen.';
            } else {
                self::handlePost();
                header('Location: /admin/notiser');
                exit;
            }
        }

        $banners        = Banner::getAllBanners();
        $preorderActive = Settings::get('preorder_enabled', '1') === '1';
        $editBanner     = null;
        $editId         = RequestInput::int($_GET, 'edit');
        if ($editId > 0) {
            $editBanner = Banner::getById($editId);
        }
        $pageTitle   = 'Notiser';
        $activePage  = 'notiser';
        $extraStyles = ['/assets/css/admin-notice.css'];

        require __DIR__ . '/../../Views/admin/notiser.php';
    }

    private static function handlePost(): void
    {
        $action = RequestInput::string($_POST, 'action');
        if ($action === 'create') {
            $message = trim(RequestInput::string($_POST, 'message'));
            $type    = RequestInput::string($_POST, 'type', 'info');
            if ($message !== '' && in_array($type, ['info', 'warning', 'success'], true)) {
                Banner::create($message, $type);
            }
        } elseif ($action === 'toggle') {
            $id     = RequestInput::int($_POST, 'id');
            $active = RequestInput::int($_POST, 'active');
            if ($id > 0) {
                Banner::setActive($id, (bool) $active);
            }
        } elseif ($action === 'delete') {
            $id = RequestInput::int($_POST, 'id');
            if ($id > 0) {
                Banner::delete($id);
            }
        } elseif ($action === 'move') {
            $id        = RequestInput::int($_POST, 'id');
            $direction = RequestInput::string($_POST, 'direction');
            if ($id > 0 && in_array($direction, ['up', 'down'], true)) {
                Banner::move($id, $direction);
            }
        } elseif ($action === 'update') {
            $id      = RequestInput::int($_POST, 'id');
            $message = trim(RequestInput::string($_POST, 'message'));
            $type    = RequestInput::string($_POST, 'type', 'info');
            if ($id > 0 && $message !== '' && in_array($type, ['info', 'warning', 'success'], true)) {
                Banner::update($id, $message, $type);
            }
        } elseif ($action === 'toggle_preorder') {
            $current = Settings::get('preorder_enabled', '1');
            Settings::set('preorder_enabled', $current === '1' ? '0' : '1');
        }
    }
}