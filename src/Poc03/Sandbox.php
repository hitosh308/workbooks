<?php
declare(strict_types=1);

namespace App\Poc03;

use PDO;
use RuntimeException;

final class Sandbox
{
    /**
     * Require explicit activation in an isolated environment.
     */
    public static function enabled(): bool
    {
        return getenv('APP_ENV') === 'poc03-isolated' && getenv('POC03_ENABLED') === '1';
    }

    /**
     * Open only the dedicated local PoC database over a Unix socket.
     */
    public static function mysql(): PDO
    {
        $socket = getenv('POC03_MYSQL_SOCKET');
        if (
            !self::enabled() || !is_string($socket) ||
            !preg_match('~\A/tmp/poc03-[a-zA-Z0-9/_\-.]+\.sock\z~', $socket) ||
            str_contains($socket, '..') || !str_starts_with(realpath($socket) ?: '', '/tmp/poc03-')
        ) {
            throw new RuntimeException('PoC database unavailable');
        }

        return new PDO(
            'mysql:unix_socket=' . $socket . ';dbname=poc03_sandbox;charset=utf8mb4',
            'poc03_sandbox',
            getenv('POC03_MYSQL_PASSWORD') ?: '',
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false],
        );
    }

    /**
     * Return synthetic learning records for the verification screen and tests.
     *
     * @return array<string, array<string, mixed>>
     */
    public static function records(): array
    {
        $session = '00000000-0000-4000-8000-000000000001';

        return [
            'session:' . $session => ['state' => 'interrupted'],
            'answer:00000000-0000-4000-8000-000000000002' => [
                'session' => $session, 'question' => 7, 'version' => 2, 'correct' => true, 'confidence' => 4,
                'answered_at' => '2026-01-02T03:04:05Z', 'stopped' => false, 'void' => false,
            ],
            'bookmark:00000000-0000-4000-8000-000000000003' => ['question' => 7],
            'test:00000000-0000-4000-8000-000000000004' => [
                'state' => 'draft', 'score' => null, 'responses' => [[7, 2]],
            ],
            'test:00000000-0000-4000-8000-000000000005' => [
                'state' => 'submitted', 'score' => 80, 'responses' => [[7, 1]],
            ],
            'setting:mode' => ['value' => 'practice'],
        ];
    }
}
