<?php
declare(strict_types=1);

namespace App\Test\TestCase\Service\Admin;

use App\Service\Admin\AdminPassword;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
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
        $argonAvailable = in_array('argon2id', password_algos(), true);
        self::assertSame($argonAvailable, AdminPassword::allowed($maximum, 'operator'));
        self::assertFalse(AdminPassword::allowed($maximum . '春', 'operator'));
    }

    public function testNativeAlgorithmAndExistingHashes(): void
    {
        $argonAvailable = in_array('argon2id', password_algos(), true);
        $password = bin2hex(random_bytes($argonAvailable ? 64 : 36));
        $hash = AdminPassword::hash($password);
        self::assertSame($argonAvailable ? 'argon2id' : 'bcrypt', password_get_info($hash)['algoName']);
        self::assertTrue(AdminPassword::verify($password, $hash));
        self::assertFalse(AdminPassword::verify($password . 'x', $hash));

        // Stored bcrypt credentials keep their byte limit even on an Argon2id writer.
        $prefix = bin2hex(random_bytes(36));
        $existing = password_hash($prefix, PASSWORD_BCRYPT, ['cost' => 10]);
        self::assertTrue(AdminPassword::verify($prefix, $existing));
        self::assertFalse(AdminPassword::verify($prefix . 'x', $existing));
        $short = substr($prefix, 0, 24);
        self::assertFalse(AdminPassword::verify($short . "\0x", password_hash($short, PASSWORD_BCRYPT)));
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testBcryptOnlyGenerationAndByteBoundaries(): void
    {
        require TESTS . 'Support/Admin/bcrypt-only.php';
        $ascii = bin2hex(random_bytes(36));
        $japanese = '春の長い道を歩いて山の景色を見る' . bin2hex(random_bytes(12));
        foreach ([$ascii, $japanese] as $password) {
            self::assertSame(72, strlen($password));
            self::assertTrue(AdminPassword::allowed($password, 'operator'));
            $hash = AdminPassword::hash($password);
            $info = password_get_info($hash);
            self::assertSame('bcrypt', $info['algoName']);
            self::assertSame(12, $info['options']['cost']);
            self::assertTrue(AdminPassword::verify($password, $hash));
            self::assertFalse(AdminPassword::allowed($password . 'x', 'operator'));
            self::assertFalse(AdminPassword::verify($password . 'x', $hash));
        }
        $this->expectException(InvalidArgumentException::class);
        AdminPassword::hash($japanese . 'x');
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
