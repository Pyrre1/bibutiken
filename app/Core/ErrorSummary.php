<?php

final class ErrorSummary
{
    /**
     * Safe for server logs. Exception messages are left out: mail errors can
     * contain the recipient's address (GDPR). PHPMailer's full error is in mail_log.
     */
    public static function forLog(Throwable $error): string
    {
        return get_class($error) . ' at ' . basename($error->getFile()) . ':' . $error->getLine();
    }
}
