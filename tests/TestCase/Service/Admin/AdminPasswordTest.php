<?php
declare(strict_types=1);

namespace App\Test\TestCase\Service\Admin;

use App\Service\Admin\AdminPassword;
use PHPUnit\Framework\TestCase;

final class AdminPasswordTest extends TestCase
{
    public function testLengthIsMeasuredInCharactersAndDoesNotRequireCharacterClasses(): void
    {
        $characters = '春の長い道を歩いて山の景色を見る';
        $sample = mb_substr($characters, 0, 15);
        self::assertTrue(AdminPassword::allowed($sample, 'operator'));
        self::assertFalse(AdminPassword::allowed(mb_substr($sample, 0, 14), 'operator'));
        $maximum = substr(bin2hex(random_bytes(64)), 0, 127) . '冬';
        self::assertTrue(AdminPassword::allowed($maximum, 'operator'));
        self::assertFalse(AdminPassword::allowed($maximum . '春', 'operator'));
    }

    public function testPredictableOrCompromisedPasswordsAreRejected(): void
    {
        foreach (
            ['password123456789', 'ThisIsMyPassword', str_repeat('春', 20), str_repeat('12345', 3), 'operator-account'] as $weak
        ) {
            self::assertFalse(AdminPassword::allowed($weak, 'operator-account'));
        }
    }
}
