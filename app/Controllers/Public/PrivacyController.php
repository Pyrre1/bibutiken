<?php

class PrivacyController
{
    public static function index(): void
    {
        $pageTitle = 'Integritetspolicy';
        require __DIR__ . '/../../Views/public/_header.php';
        require __DIR__ . '/../../Views/public/integritetspolicy.php';
        require __DIR__ . '/../../Views/public/_footer.php';
    }
}