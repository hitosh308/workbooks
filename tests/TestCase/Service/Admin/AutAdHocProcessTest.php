<?php
declare(strict_types=1);

namespace App\Test\TestCase\Service\Admin;

use App\Service\Admin\AutAdHocProcess;
use PHPUnit\Framework\TestCase;

final class AutAdHocProcessTest extends TestCase
{
    /** The Web endpoint passes the same identity and JST day to the CLI on every replay. */
    public function testRepeatAndRecoveryUseTheBoundRequest(): void
    {
        $request = '12345678-1234-1234-1234-123456789abc';
        $source = '22345678-1234-1234-1234-123456789abc';
        $date = '2031-01-06';
        $calls = [];
        $process = new AutAdHocProcess(static function (array $args) use (&$calls, $request, $date): string {
            $calls[] = $args;

            return json_encode([
                'state' => 'ISSUED', 'production_date' => $date, 'request_uuid' => $request,
            ], JSON_THROW_ON_ERROR);
        });
        $intent = compact('request', 'source', 'date');
        self::assertNull($process->publish(['operation' => 'retry'] + $intent));
        self::assertNull($process->publish(['operation' => 'retry'] + $intent));
        self::assertNull($process->publish(['operation' => 'recover'] + $intent));
        self::assertNull($process->publish(['operation' => 'extra', 'profile' => 2, 'count' => 4] + $intent));
        self::assertSame([
            ['aut017-issue-retry', $request, $source, '--date', $date],
            ['aut017-issue-retry', $request, $source, '--date', $date],
            ['aut017-issue-recover', $request, '--date', $date],
            ['aut017-issue-extra', $request, '2', '4', '--date', $date],
        ], $calls);
    }

    /** A missing, damaged, or unrelated CLI reply cannot be used as confirmation. */
    public function testUnknownAndBlockedOutcomes(): void
    {
        $intent = [
            'operation' => 'recover', 'request' => '12345678-1234-1234-1234-123456789abc', 'date' => '2031-01-06',
        ];
        $cases = [
            [null, 'aut017_result_unknown'],
            ['{}', 'aut017_result_unknown'],
            ['{"state":"ISSUED","request_uuid":"different","production_date":"2031-01-06"}', 'aut017_result_unknown'],
            ['{"state":"BLOCKED","reason":"busy"}', 'busy'],
            ['{"state":"BLOCKED","reason":"<private>"}', 'aut017_preparation'],
        ];
        foreach ($cases as [$bytes, $reason]) {
            self::assertSame($reason, (new AutAdHocProcess(static fn(): ?string => $bytes))->publish($intent));
        }
    }
}
