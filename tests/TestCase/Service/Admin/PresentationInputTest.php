<?php
declare(strict_types=1);

namespace App\Test\TestCase\Service\Admin;

use App\Service\Admin\AdminDenied;
use App\Service\Admin\PresentationInput;
use App\Service\Materials;
use Cake\Core\Configure;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PresentationInputTest extends TestCase
{
    /** Confirm separate date and time boundaries and lossless round trips. */
    public function testJstBoundariesRetainPrecisionAndExclusiveMidnight(): void
    {
        $input = [
            'kind' => 'FIXED', 'official_url' => 'https://exam.invalid/schedule', 'checked_on' => '2020-02-29',
            'exam_starts' => ['date' => '2026-04-18'], 'exam_ends' => ['date' => '2026-04-18'],
            'apply_starts' => ['date' => '2026-04-01'],
            'apply_deadline' => ['at' => '2026-04-17T00:15:00.125+09:00'],
        ];
        $version = ['valid_from' => '2026-04-18', 'valid_to' => '2026-04-18'];
        $stored = PresentationInput::occurrence($input, $version);
        self::assertSame('2026-04-17 15:00:00.000000', $stored['exam_starts_at']);
        self::assertSame('2026-04-18 15:00:00.000000', $stored['exam_ends_exclusive_at']);
        self::assertSame('2026-04-16 15:15:00.125000', $stored['apply_deadline_exclusive_at']);
        self::assertSame('TIME', $stored['apply_deadline_precision']);
        self::assertSame('DATE', $stored['exam_ends_precision']);
        self::assertSame($input['apply_deadline'], PresentationInput::occurrenceForInput($stored)['apply_deadline']);
        self::assertSame($input['exam_ends'], PresentationInput::occurrenceForInput($stored)['exam_ends']);
        self::assertSame($stored, PresentationInput::occurrence(PresentationInput::occurrenceForInput($stored), $version));
    }

    /** Inclusive, optional version dates use the same calendar rules as schedules. */
    public function testVersionPeriodAndScheduleBoundaries(): void
    {
        self::assertSame(['valid_from' => null, 'valid_to' => null], PresentationInput::examPeriod('', ''));
        $period = PresentationInput::examPeriod('2028-02-29', '2028-02-29');
        self::assertTrue(PresentationInput::occurrenceFitsVersion(
            '2028-02-28 15:00:00',
            '2028-02-29 15:00:00',
            $period,
        ));
        self::assertFalse(PresentationInput::occurrenceFitsVersion('2028-02-29 15:00:00', null, $period));
        $this->expectException(AdminDenied::class);
        $this->expectExceptionCode(422);
        PresentationInput::examPeriod('2028-03-01', '2028-02-29');
    }

    /** The editor rejects non-calendar dates before converting them to UTC. */
    public function testImpossibleCalendarDateIsRejected(): void
    {
        $this->expectException(AdminDenied::class);
        $this->expectExceptionCode(422);
        PresentationInput::occurrence([
            'kind' => 'FIXED', 'official_url' => 'https://exam.invalid/schedule', 'checked_on' => '2020-02-29',
            'exam_starts' => ['date' => '2026-02-29'],
        ], []);
    }

    /** @return array<string,array{string,string}> */
    public static function nonCanonicalProductUrls(): array
    {
        return [
            'Amazon affiliate' => ['REFERENCE', 'https://www.amazon.co.jp/dp/0123456789?tag=fixture-22'],
            'Rakuten redirect' => ['WORKBOOK', 'https://hb.afl.rakuten.co.jp/ichiba/fixture/'],
            'A8 redirect' => ['REFERENCE', 'https://px.a8.net/svt/ejp'],
            'short URL' => ['REFERENCE', 'https://amzn.to/book'],
            'redirect parameter' => ['WORKBOOK', 'https://publisher.invalid/book?next=https://example.invalid'],
            'redirect path' => ['WORKBOOK', 'https://publisher.invalid/redirect.php?id=book'],
            'encoded path' => ['WORKBOOK', 'https://publisher.invalid/%72edirect/book'],
            'dot path' => ['WORKBOOK', 'https://publisher.invalid/book/../workbook'],
            'credentials' => ['REFERENCE', 'https://publisher.invalid@example.invalid/books/one'],
            'control characters' => ['REFERENCE', 'https://publisher.invalid/book%0A'],
            'IPv4 shortcut' => ['REFERENCE', 'https://127.1/book'],
            'home page' => ['REFERENCE', 'https://publisher.invalid/'],
            'Udemy affiliate host' => ['UDEMY', 'https://udemy.pxf.io/course/test/'],
            'Udemy referral code' => ['UDEMY', 'https://www.udemy.com/course/test/?couponCode=fixture'],
        ];
    }

    #[DataProvider('nonCanonicalProductUrls')]
    public function testMaterialRejectsNonCanonicalProductUrl(string $type, string $url): void
    {
        $this->expectException(AdminDenied::class);
        $this->expectExceptionCode(422);
        PresentationInput::material(['material_type' => $type, 'title' => '検証用教材', 'canonical_url' => $url]);
    }

    public function testProductUrlRejectsKnownCampaignAndAcceptsDirectProductPages(): void
    {
        $configuration = Configure::read('Materials.campaigns');
        $offer = 'https://shop.invalid/books/approved-ad';
        try {
            Configure::write('Materials.campaigns', [
                'sample' => ['hosts' => ['shop.invalid'], 'placements' => [
                    ['url' => $offer, 'material_code' => 'another-book', 'screens' => ['S014']],
                ]],
            ]);
            $direct = [
                ['REFERENCE', 'https://shop.invalid/books/ordinary/'],
                ['WORKBOOK', 'https://publisher.invalid/book/detail.php?bookId=1234'],
                ['WORKBOOK', 'https://publisher.invalid/ec/products/detail/id=1234'],
                ['WORKBOOK', 'https://publisher.invalid/books/%E6%95%99%E6%9D%90'],
                ['UDEMY', 'https://www.udemy.com/course/test/'],
            ];
            foreach ($direct as [$type, $url]) {
                self::assertSame($url, PresentationInput::material([
                    'material_type' => $type, 'title' => '検証用教材', 'canonical_url' => $url,
                ])['canonical_url']);
            }
            $this->expectException(AdminDenied::class);
            $this->expectExceptionCode(422);
            PresentationInput::material([
                'material_type' => 'REFERENCE', 'title' => '検証用教材', 'canonical_url' => $offer . '/',
            ]);
        } finally {
            Configure::write('Materials.campaigns', $configuration);
        }
    }

    /** Check exact campaign scope and the cutover for grants without approved placements. */
    public function testCampaignMatchingRequiresApprovedMaterialAndScreen(): void
    {
        $configuration = Configure::read('Materials.campaigns');
        $offer = 'https://shop.invalid/book?tag=abc';
        try {
            Configure::write('Materials.campaigns', [
                'legacy' => ['hosts' => ['shop.invalid'], 'urls' => [$offer]],
                'approved' => ['hosts' => ['shop.invalid'], 'placements' => [
                    ['url' => $offer, 'material_code' => 'book-a', 'screens' => ['S006', 'S014']],
                ]],
            ]);
            self::assertSame([], Materials::approvedScreens('legacy', $offer, 'book-a', null));
            self::assertSame(['S006', 'S014'], Materials::approvedScreens('approved', $offer, 'book-a', null));
            self::assertTrue(Materials::approved('approved', $offer, 'book-a', 'S006', null));
            self::assertFalse(Materials::approved('approved', $offer, 'book-a', 'S005', null));
            self::assertFalse(Materials::approved('approved', $offer, 'book-b', 'S006', null));
            self::assertFalse(Materials::approved('approved', $offer . '&extra=1', 'book-a', 'S006', null));
            self::assertFalse(Materials::approved('other', $offer, 'book-a', 'S006', null));
        } finally {
            Configure::write('Materials.campaigns', $configuration);
        }
    }

    /** Apply the Rakuten environment restriction even when the campaign approves the exact HTML. */
    public function testRakutenStillRequiresGeneralPublicDetail(): void
    {
        $configuration = Configure::read('Materials.campaigns');
        $environment = getenv('APP_ENV');
        $url = 'https://hb.afl.rakuten.co.jp/ichiba/isolated-fixture/?pc=https%3A%2F%2Fshop.invalid%2Fbook&link_type=text';
        $html = '<a href="' . str_replace('&', '&amp;', $url) . '" target="_blank"'
            . ' rel="nofollow sponsored noopener" style="word-wrap:break-word;">隔離教材</a>';
        try {
            Configure::write('Materials.campaigns', [
                'rakuten' => ['hosts' => ['hb.afl.rakuten.co.jp'], 'placements' => [
                    ['url' => $url, 'material_code' => 'book-a', 'screens' => Materials::SCREENS],
                ]],
            ]);
            self::assertSame(Materials::DETAIL_SCREENS, Materials::approvedScreens('rakuten', $url, 'book-a', $html));
            putenv('APP_ENV=staging');
            self::assertFalse(Materials::approved('rakuten', $url, 'book-a', 'S005', $html));
            self::assertFalse(Materials::approved('rakuten', $url, 'book-a', 'S006', $html));
        } finally {
            Configure::write('Materials.campaigns', $configuration);
            putenv($environment === false ? 'APP_ENV' : 'APP_ENV=' . $environment);
        }
    }
}
