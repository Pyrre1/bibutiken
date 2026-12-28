<?php

require_once __DIR__ . '/BadRequestException.php';

class Router
{
    private const ROUTES = [
        '/'                          => [HomeController::class,               'index'],
        '/bihuset'                   => [BeehouseController::class,           'index'],
        '/biprodukter'               => [BeeProductController::class,         'index'],
        '/vinterfoder'               => [PreOrderController::class,           'index'],
        '/butik'                     => [BeeProductController::class,         'index'],
        '/upplev'                    => [BeehouseController::class,           'index'],
        '/integritetspolicy'         => [PrivacyController::class,            'index'],
        '/avregistrera'              => [UnsubscribeController::class,        'index'],
        '/avregistrera/direkt'       => [UnsubscribeController::class,        'oneClick'],
        '/prenumerera'               => [SubscribeController::class,          'index'],
        '/paminnelse/bekrafta'       => [SubscribeController::class,          'confirmReminder'],
        '/admin'                     => [DashboardController::class,          'index'],
        '/admin/'                    => [DashboardController::class,          'index'],
        '/admin/login'               => [LoginController::class,              'index'],
        '/admin/logout'              => [LogoutController::class,             'index'],
        '/admin/oppettider'          => [HoursController::class,              'index'],
        '/admin/kunder'              => [CustomerController::class,           'index'],
        '/admin/ordrar'              => [AdminOrderController::class,         'index'],
        '/admin/produkter'           => [AdminProductController::class,       'index'],
        '/admin/biprodukter'         => [AdminBeeProductController::class,    'index'],
        '/admin/notiser'             => [BannerController::class,             'index'],
        '/admin/mejl'                => [AdminMailController::class,          'index'],
        '/admin/exportera/ordrar'    => [AdminOrderController::class,     'exportCsv'],
        '/admin/exportera/kunder'    => [CustomerController::class,       'exportCsv'],
    ];

    public function dispatch(): void
    {
        $path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);

        if (!isset(self::ROUTES[$path])) {
            http_response_code(404);
            echo '404 - Sidan kunde inte hittas.';
            return;
        }

        [$class, $method] = self::ROUTES[$path];
        try {
            $class::$method();
        } catch (BadRequestException) {
            // Input is read before any output, so the status code can still be set.
            http_response_code(400);
            echo 'Ogiltig begäran.';
        }
    }
}