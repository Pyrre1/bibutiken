<?php

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../app/Core/CustomerInput.php';

final class CustomerInputTest extends TestCase
{
    /** @return array<string, array{string}> */
    public static function acceptedNames(): array
    {
        return [
            'plain'           => ['Anna Andersson'],
            'swedish letters' => ['Åsa Öberg-Ängström'],
            'at max length'   => [str_repeat('å', CustomerInput::NAME_MAX_LENGTH)],
        ];
    }

    /** @return array<string, array{string}> */
    public static function rejectedNames(): array
    {
        return [
            'empty'          => [''],
            'over max'       => [str_repeat('a', CustomerInput::NAME_MAX_LENGTH + 1)],
            'line break'     => ["Anna\nAndersson"],
            'carriage return' => ["Anna\rAndersson"],
            'tab'            => ["Anna\tAndersson"],
            'null byte'      => ["Anna\0Andersson"],
            'invalid utf-8'  => ["Anna\xC3"],
        ];
    }

    #[DataProvider('acceptedNames')]
    public function testAcceptsName(string $name): void
    {
        self::assertNull(CustomerInput::nameError($name));
    }

    #[DataProvider('rejectedNames')]
    public function testRejectsName(string $name): void
    {
        self::assertNotNull(CustomerInput::nameError($name));
    }

    public function testAcceptsEmailAtMaxLength(): void
    {
        self::assertNull(CustomerInput::emailError($this->emailOfLength(CustomerInput::EMAIL_MAX_LENGTH)));
    }

    public function testRejectsEmailOverMaxLength(): void
    {
        self::assertNotNull(CustomerInput::emailError($this->emailOfLength(CustomerInput::EMAIL_MAX_LENGTH + 1)));
    }

    public function testRejectsInvalidEmail(): void
    {
        self::assertNotNull(CustomerInput::emailError('not-an-address'));
    }

    /** A valid address of exactly $length bytes: 64-char local part, domain labels of at most 63. */
    private function emailOfLength(int $length): string
    {
        $local = str_repeat('a', 64);
        $domainLength = $length - strlen($local) - 1;
        $labels = [];
        while ($domainLength > 0) {
            $labelLength = min(63, $domainLength);
            $labels[] = str_repeat('b', $labelLength);
            $domainLength -= $labelLength + 1; // +1 for the dot before the next label
        }
        $email = $local . '@' . implode('.', $labels);
        self::assertSame($length, strlen($email), 'test helper built the wrong length');
        return $email;
    }
}
