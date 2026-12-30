<?php

class PrivacyController
{
    public static function index(): void
    {
        // The policy prints the retention periods from these classes, so the text follows the code
        require_once __DIR__ . '/../../Core/MailService.php';
        require_once __DIR__ . '/../../Models/PreOrder.php';
        require_once __DIR__ . '/../../Models/CustomerRetention.php';
        require_once __DIR__ . '/../../Models/ReminderConfirmation.php';

        $pageTitle = 'Integritetspolicy';
        require __DIR__ . '/../../Views/public/_header.php';
        require __DIR__ . '/../../Views/public/integritetspolicy.php';
        require __DIR__ . '/../../Views/public/_footer.php';
    }
}