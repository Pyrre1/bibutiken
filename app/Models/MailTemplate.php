<?php

require_once __DIR__ . '/../Core/Database.php';

/**
 * Mail templates. The three the app sends itself carry a fixed system_key (db/024),
 * so the owner can rename them without breaking a mail flow.
 */
class MailTemplate
{
    public const KEY_ORDER_CONFIRMATION = 'order_confirmation';
    public const KEY_ARRIVAL            = 'arrival';
    public const KEY_REMINDER           = 'reminder';

    /** @return array{amne: string, brodtext: string}|null */
    public static function findBySystemKey(string $systemKey): ?array
    {
        $stmt = Database::getConnection()->prepare(
            'SELECT amne, brodtext FROM mail_templates WHERE system_key = ?'
        );
        $stmt->execute([$systemKey]);
        $template = $stmt->fetch();
        return $template === false ? null : $template;
    }

    /** @return array{system_key: string|null, roll: string}|null */
    public static function findSystemFields(int $templateId): ?array
    {
        $stmt = Database::getConnection()->prepare(
            'SELECT system_key, roll FROM mail_templates WHERE id = ?'
        );
        $stmt->execute([$templateId]);
        $template = $stmt->fetch();
        return $template === false ? null : $template;
    }
}
