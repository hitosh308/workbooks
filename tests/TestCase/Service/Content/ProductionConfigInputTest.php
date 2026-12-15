<?php
declare(strict_types=1);

namespace App\Test\TestCase\Service\Content;

use App\Service\Admin\AdminDenied;
use App\Service\Content\Queue\ProductionConfigInput;
use App\Service\Content\Queue\ProductionConfigSheets;
use App\Service\Content\Queue\QueueDocument;
use App\Service\Drive\DriveFailure;
use App\Service\Drive\ProductionProfiles;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class ProductionConfigInputTest extends TestCase
{
    public function testFixtureValidatesAndKeepsOfficialReviewUnconfirmed(): void
    {
        $candidate = ProductionConfigInput::parse($this->sample());
        $this->expectExceptionMessage('official_review_required');
        $candidate->official();
    }

    #[TestWith(['=SUM(1,2)', 1])]
    #[TestWith(['  -1+2', 1])]
    #[TestWith(["value\tnext", 1])]
    #[TestWith(['explain', 0])]
    #[TestWith(['explain', 101])]
    #[TestWith(['explain', '5'])]
    public function testRejectsInvalidSheetTextAndWeights(string $goal, mixed $weight): void
    {
        $data = QueueDocument::decode($this->sample());
        $data['allocations'][0]['learning_goal'] = $goal;
        $data['allocations'][0]['weight'] = $weight;
        $this->expectException(InvalidArgumentException::class);
        ProductionConfigInput::parse(json_encode($data, JSON_THROW_ON_ERROR));
    }

    public function testRejectsEscapedDuplicateKeys(): void
    {
        $this->expectException(AdminDenied::class);
        ProductionConfigInput::parse('{"f\u006frmat":"duplicate",' . substr($this->sample(), 1));
    }

    public function testUpdatesAndClearsOnlyTargetRanges(): void
    {
        $candidate = ProductionConfigInput::parse($this->sample());
        $pair = array_values($candidate->pair());
        $id = $candidate->data['profile']['id'];
        $otherProfile = ['OTHER-PROFILE', 'OTHER-CERT', '2027-A', 'SINGLE_CHOICE', 4, true, 50];
        $otherAllocation = ['OTHER-PROFILE', 'OTHER-TOPIC', '["OTHER-DOMAIN"]', 'BASIC', 'other goal', '["S1"]', 1];
        $target = [$id, 'CLOUD-WATER', '["GARDEN-BASICS"]', 'BASIC', 'previous', '["CG-1.1"]', 1];
        $raw = ['profiles' => [ProductionProfiles::PROFILES, $otherProfile, [$id, ...$pair, 'SINGLE_CHOICE', 4, true, 50]],
            'allocations' => [ProductionProfiles::ALLOCATIONS, $target, $otherAllocation,
                array_replace($target, [4 => 'extra']), array_replace($target, [4 => 'extra again']), $otherAllocation]];
        // Use a distinct allocation for the second row belonging to the other profile.
        $raw['allocations'][5][4] = 'other next goal';
        $plan = ProductionConfigSheets::plan($raw, $candidate);
        self::assertSame('A5:G5', $plan['edits']['Allocations'][2]['range']);
        self::assertSame('CLEAR', $plan['edits']['Allocations'][2]['operation']);
        self::assertSame($raw['allocations'][2], $plan['after']['allocations'][2]);
        self::assertSame($raw['allocations'][5], $plan['after']['allocations'][5]);
        self::assertSame($otherProfile, $plan['after']['profiles'][1]);
        $readback = ProductionConfigSheets::plan($plan['after'], $candidate);
        self::assertSame($readback['before'], $readback['after']);
        self::assertSame(['UNCHANGED', 'UNCHANGED'], array_column($readback['edits']['Allocations'], 'operation'));
        $raw['profiles'][1][0] = $id;
        $this->expectExceptionMessage('config_profile_conflict');
        ProductionConfigSheets::plan($raw, $candidate);
    }

    public function testDetectsDuplicateAllocationIdentityEvenWithDifferentWeight(): void
    {
        $data = QueueDocument::decode($this->sample());
        $data['allocations'][] = ['weight' => 10] + $data['allocations'][0];
        $candidate = ProductionConfigInput::parse(json_encode($data, JSON_THROW_ON_ERROR));
        $this->expectException(DriveFailure::class);
        $this->expectExceptionMessage('queue_duplicate');
        ProductionConfigSheets::plan(
            ['profiles' => [ProductionProfiles::PROFILES], 'allocations' => [ProductionProfiles::ALLOCATIONS]],
            $candidate,
        );
    }

    /** Load the published fictional candidate used by the operating procedure. */
    private function sample(): string
    {
        $bytes = file_get_contents(ROOT . '/resources/content/aut-production-config-1.example.json');
        self::assertIsString($bytes);

        return $bytes;
    }
}
