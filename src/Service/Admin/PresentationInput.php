<?php
declare(strict_types=1);

namespace App\Service\Admin;

use App\Service\MaterialCanonicalUrl;
use App\Service\Question\QuestionMarkdown;
use App\Service\RakutenTextLink;
use DateTimeImmutable;
use DateTimeZone;

final class PresentationInput
{
    public const CATEGORIES = ['NATIONAL' => '国家資格', 'PUBLIC' => '公的資格', 'PRIVATE' => '民間資格', 'OTHER' => 'その他'];
    public const BASIS = ['OFFICIAL' => '公式情報', 'ESTIMATE' => '独自推定'];
    public const SCHEDULE = ['FIXED' => '定期開催', 'CBT' => 'CBT', 'UNANNOUNCED' => '日程未発表'];
    public const MATERIALS = ['REFERENCE' => '書籍（参考書）', 'WORKBOOK' => '書籍（問題集）',
        'UDEMY' => 'Udemy講座', 'YOUTUBE' => 'YouTube学習動画'];
    public const BOUNDARIES = [
        'exam_starts' => ['exam_starts_at', '試験開始', false],
        'exam_ends' => ['exam_ends_exclusive_at', '試験終了', true],
        'apply_starts' => ['apply_starts_at', '申込開始', false],
        'apply_deadline' => ['apply_deadline_exclusive_at', '申込期限', true],
    ];

    /**
     * @param array<string,mixed> $v Input merged with the unchanged values of an existing record.
     * @return array<string,mixed> Validated field values.
     */
    public static function profile(array $v): array
    {
        $category = self::choice($v['category'] ?? null, self::CATEGORIES, '資格区分');

        return ['category' => $category] + self::evidence($v, 'category', $category !== null, true);
    }

    /**
     * @param array<string,mixed> $v Input merged with the unchanged values of an existing record.
     * @return array<string,mixed> Validated field values.
     */
    public static function metrics(array $v): array
    {
        $level = self::integer($v['difficulty_level'] ?? null, 1, 5, '難易度');
        $min = self::integer($v['study_hours_min'] ?? null, 1, 65535, '勉強時間の下限');
        $max = self::integer($v['study_hours_max'] ?? null, 1, 65535, '勉強時間の上限');
        if (($min === null) !== ($max === null) || $min > $max) {
            self::invalid('勉強時間の上下限');
        }
        $rawRate = $v['pass_rate_pct'] ?? null;
        $pass = self::text(is_int($rawRate) || is_float($rawRate) ? (string)$rawRate : $rawRate, 6, '合格率');
        if (
            $pass !== null
            && (!preg_match('/\A(?:0|[1-9][0-9]{0,2})(?:\.[0-9]{1,2})?\z/', $pass) || (float)$pass > 100)
        ) {
            self::invalid('合格率（0〜100%、小数第2位まで）');
        }
        $year = self::integer($v['pass_exam_year'] ?? null, 1, 9999, '合格率の対象年度');
        $session = self::text($v['pass_exam_session'] ?? null, 120, '合格率の対象回');
        $passEvidence = self::evidence($v, 'pass', $pass !== null, true);
        if ($pass !== null && $session === null && $passEvidence['pass_conditions'] === null) {
            $passEvidence['pass_conditions'] = '年度集計（公式発表）';
        }
        if (
            ($pass === null && ($year !== null || $session !== null))
            || ($pass !== null && ($year === null
            || ($session === null && !str_contains($passEvidence['pass_conditions'], '年度集計'))))
        ) {
            self::invalid('合格率の対象年度・試験回または年度集計の条件');
        }
        $fee = self::integer($v['fee_jpy'] ?? null, 0, 4294967295, '受験料');

        return ['difficulty_level' => $level] + self::estimated($v, 'difficulty', $level !== null)
            + ['study_hours_min' => $min, 'study_hours_max' => $max] + self::estimated($v, 'study', $min !== null)
            + ['pass_rate_pct' => $pass === null ? null : number_format((float)$pass, 2, '.', ''),
                'pass_exam_year' => $year, 'pass_exam_session' => $session] + $passEvidence
            + ['fee_jpy' => $fee] + self::evidence($v, 'fee', $fee !== null, true);
    }

    /**
     * Accept the shared boundary objects, then persist an exclusive UTC boundary with its public precision.
     *
     * @param array<string,mixed> $v Public schedule values.
     * @param array<string,mixed> $exam Target version.
     * @return array<string,mixed> Validated UTC fields and precision.
     */
    public static function occurrence(array $v, array $exam): array
    {
        $kind = self::choice($v['kind'] ?? null, self::SCHEDULE, '開催方式') ?? self::invalid('開催方式');
        $rolling = self::integer($v['rolling'] ?? 0, 0, 1, '随時受付') ?? 0;
        $result = [
            'title' => self::text($v['title'] ?? null, 255, '開催回名'),
            'kind' => $kind, 'rolling' => $rolling,
            'official_url' => self::url($v['official_url'] ?? null, '公式URL') ?? self::invalid('公式URL'),
            'checked_on' => self::checkedOn($v['checked_on'] ?? null) ?? self::invalid('確認日'),
        ];
        $boundaries = ['exam_starts_at' => null, 'exam_ends_exclusive_at' => null,
            'apply_starts_at' => null, 'apply_deadline_exclusive_at' => null];
        foreach (self::BOUNDARIES as $key => [$column, $label, $exclusive]) {
            [$boundaries[$column], $result[$key . '_precision']] = self::boundary($v[$key] ?? null, $label, $exclusive);
        }
        $pairs = ['exam_starts_at' => 'exam_ends_exclusive_at', 'apply_starts_at' => 'apply_deadline_exclusive_at'];
        foreach ($pairs as $start => $end) {
            if (
                $boundaries[$start] !== null && $boundaries[$end] !== null
                && $boundaries[$start] >= $boundaries[$end]
            ) {
                self::invalid('開始と終了・期限の順序');
            }
        }
        $start = $boundaries['exam_starts_at'];
        $end = $boundaries['exam_ends_exclusive_at'];
        if (
            ($kind === 'FIXED' && $start === null)
            || ($kind === 'UNANNOUNCED' && ($start !== null || $end !== null
                || $boundaries['apply_starts_at'] !== null || $boundaries['apply_deadline_exclusive_at'] !== null))
            || ($rolling && ($kind !== 'CBT' || $boundaries['apply_starts_at'] !== null
                || $boundaries['apply_deadline_exclusive_at'] !== null))
            || !self::occurrenceFitsVersion($start, $end, $exam)
        ) {
            self::invalid('開催方式、日程と試験版の適用期間');
        }

        return $result + $boundaries;
    }

    /**
     * @param array<string,mixed> $v Stored UTC boundary columns.
     * @return array<string,mixed> Validated field values.
     */
    public static function occurrenceForInput(array $v): array
    {
        $out = array_intersect_key($v, array_flip(['title', 'kind', 'rolling', 'official_url', 'checked_on']));
        foreach (self::BOUNDARIES as $key => [$column, , $exclusive]) {
            $out[$key] = null;
            if (!isset($v[$column])) {
                continue;
            }
            $jst = (new DateTimeImmutable($v[$column], new DateTimeZone('UTC')))->setTimezone(self::jst());
            if ($v[$key . '_precision'] === 'DATE') {
                $out[$key] = ['date' => ($exclusive ? $jst->modify('-1 day') : $jst)->format('Y-m-d')];
            } else {
                $fraction = rtrim($jst->format('u'), '0');
                $stamp = $jst->format('Y-m-d\TH:i:s');
                $out[$key] = ['at' => $stamp . ($fraction === '' ? '' : '.' . $fraction) . '+09:00'];
            }
        }

        return $out;
    }

    /**
     * @param array<string,mixed> $v Material values, separate from the edition and offer.
     * @return array<string,mixed> Validated field values.
     */
    public static function material(array $v): array
    {
        $type = self::choice($v['material_type'] ?? null, self::MATERIALS, '教材種別') ?? self::invalid('教材種別');
        $canonical = self::url($v['canonical_url'] ?? null, '正規URL');
        $providerKey = self::text($v['provider_item_key'] ?? null, 128, '配信元ID');
        $video = in_array($type, ['UDEMY', 'YOUTUBE'], true);
        if ($providerKey !== null && !preg_match('/\A[A-Za-z0-9_-]+\z/', $providerKey)) {
            self::invalid('配信元ID');
        }
        if ($type === 'YOUTUBE') {
            if ($providerKey !== null && strlen($providerKey) !== 11) {
                self::invalid('YouTube動画ID（11文字）');
            }
            if ($canonical !== null) {
                $pattern = '~\Ahttps://www\.youtube\.com/watch\?v=([A-Za-z0-9_-]{11})\z~';
                if (!preg_match($pattern, $canonical, $matches)) {
                    self::invalid('YouTubeの正規視聴URL');
                }
                $providerKey ??= $matches[1];
            }
            if ($providerKey !== null) {
                $expected = 'https://www.youtube.com/watch?v=' . $providerKey;
                if ($canonical !== null && $canonical !== $expected) {
                    self::invalid('YouTube動画IDと正規URLの一致');
                }
                $canonical = $expected;
            }
        }
        if ($type !== 'YOUTUBE' && $canonical !== null && !MaterialCanonicalUrl::isAllowed($type, $canonical)) {
            self::invalid($type === 'UDEMY' ? 'Udemyの正規講座URL' : '書籍の正規商品URL');
        }
        $result = ['material_type' => $type,
            'title' => self::text($v['title'] ?? null, 255, '教材名') ?? self::invalid('教材名'),
            'canonical_url' => $canonical,
            'source_url' => self::url($v['source_url'] ?? null, '情報出典URL'),
            'checked_on' => self::checkedOn($v['checked_on'] ?? null),
            'description' => self::text($v['description'] ?? null, 4000, '紹介文') ?? '',
            'publisher' => self::text($v['publisher'] ?? null, 255, '出版社') ?? '',
            'edition' => self::text($v['edition'] ?? null, 255, '書籍の版') ?? '',
            'isbn' => self::text($v['isbn'] ?? null, 64, 'ISBN') ?? '',
            'presenter_name' => self::text($v['presenter_name'] ?? null, 255, '講師名・チャンネル名'),
            'duration_seconds' => self::integer($v['duration_seconds'] ?? null, 1, 4294967295, '動画時間'),
            'provider_item_key' => $providerKey,
            'image_code' => self::code($v['image_code'] ?? null),
            'clear_legacy_image' => self::integer($v['clear_legacy_image'] ?? 0, 0, 1, '既存画像の解除') ?? 0,
        ];
        if (
            ($video && ($result['publisher'] !== '' || $result['edition'] !== '' || $result['isbn'] !== ''))
            || (!$video && ($result['presenter_name'] !== null || $result['duration_seconds'] !== null
                || $providerKey !== null))
        ) {
            self::invalid('教材種別の固有項目');
        }

        return $result;
    }

    /**
     * @param array<string,mixed> $v Candidate offer, awaiting separate approval.
     * @return array<string,mixed> Validated field values.
     */
    public static function offer(array $v): array
    {
        $keys = ['id', 'provider', 'affiliate_url', 'affiliate_html', 'checked_at', 'sort_order', 'previous_url'];
        if (array_diff_key($v, array_flip($keys))) {
            self::invalid('販売先の入力項目');
        }
        $provider = self::text($v['provider'] ?? null, 32, 'ASPコード');
        if ($provider === null || !preg_match('/\A[A-Za-z0-9_-]+\z/', $provider)) {
            self::invalid('ASPコード');
        }
        $url = self::url($v['affiliate_url'] ?? null, 'アフィリエイトURL');
        $html = $v['affiliate_html'] ?? null;
        if ($html === '') {
            $html = null;
        }
        if ($html !== null) {
            if (!is_string($html) || $url !== null || $provider !== RakutenTextLink::PROVIDER) {
                self::invalid('楽天の公式テキストリンクHTML');
            }
            $url = RakutenTextLink::href($html) ?? self::invalid('楽天の公式テキストリンクHTML');
        } elseif ($url === null || RakutenTextLink::requiresHtml($provider, $url)) {
            self::invalid('ASPのURLまたは楽天の公式HTML');
        }

        $id = self::integer($v['id'] ?? 0, 0, PHP_INT_MAX, '販売先ID') ?? 0;
        $previous = self::url($v['previous_url'] ?? null, '差し替え前のURL');
        if (($id !== 0) !== ($previous !== null)) {
            self::invalid('差し替え対象と現在のURL');
        }

        return ['id' => $id, 'previous_url' => $previous,
            'provider' => $provider, 'affiliate_url' => $url, 'affiliate_html' => $html,
            'checked_at' => self::checkedOn($v['checked_at'] ?? null),
            'sort_order' => self::integer($v['sort_order'] ?? 0, 0, 4294967295, '販売先の表示順') ?? 0];
    }

    /** Validate a stable public identifier. */
    public static function code(mixed $value): ?string
    {
        $code = self::text($value, 64, 'コード');
        if ($code !== null && !preg_match('/\A[A-Za-z0-9_-]+\z/', $code)) {
            self::invalid('コード（半角英数字、_、-）');
        }

        return $code;
    }

    /** Read a nullable UTF-8 field and reject unexpected arrays, markup bytes and overlength values. */
    public static function text(mixed $value, int $limit, string $label): ?string
    {
        if ($value === null) {
            return null;
        }
        if (
            !is_string($value) || !mb_check_encoding($value, 'UTF-8')
            || mb_strlen($value) > $limit || str_contains($value, "\0")
        ) {
            self::invalid($label);
        }
        $text = trim($value);

        return $text === '' ? null : $text;
    }

    /** Normalize HTML decimal fields and typed JSON integers. */
    public static function integer(mixed $value, int $min, int $max, string $label): ?int
    {
        if ($value === '' || $value === null) {
            return null;
        }
        if (is_string($value) && ctype_digit($value) && (string)(int)$value === $value) {
            $value = (int)$value;
        }
        if (!is_int($value) || $value < $min || $value > $max) {
            self::invalid($label);
        }

        return $value;
    }

    /**
     * Validate a nullable selector.
     *
     * @param array<string,string> $choices Values and labels.
     */
    private static function choice(mixed $value, array $choices, string $label): ?string
    {
        $selection = self::text($value, 32, $label);
        if ($selection !== null && !isset($choices[$selection])) {
            self::invalid($label);
        }

        return $selection;
    }

    /**
     * @param array<string,mixed> $v Form data.
     * @return array<string,mixed> Validated field values.
     */
    private static function estimated(array $v, string $prefix, bool $present): array
    {
        $basis = self::choice($v[$prefix . '_basis'] ?? null, self::BASIS, '公式情報・独自推定の区分');
        $result = self::evidence($v, $prefix, $present, $basis === 'OFFICIAL');
        if (
            ($present !== ($basis !== null))
            || ($basis === 'ESTIMATE' && $result[$prefix . '_conditions'] === null)
        ) {
            self::invalid('公式情報・独自推定の区分と推定根拠');
        }

        return [$prefix . '_basis' => $basis] + $result;
    }

    /**
     * @param array<string,mixed> $v Form data.
     * @return array<string,mixed> Validated field values.
     */
    private static function evidence(array $v, string $prefix, bool $present, bool $official): array
    {
        $url = self::url($v[$prefix . '_source_url'] ?? null, '出典URL');
        $checked = self::checkedOn($v[$prefix . '_checked_on'] ?? null);
        $conditions = self::text($v[$prefix . '_conditions'] ?? null, 500, '適用条件・根拠');
        if (
            (!$present && ($url !== null || $checked !== null || $conditions !== null))
            || ($present && ($checked === null || ($official && $url === null)))
        ) {
            self::invalid('値と出典URL・確認日・適用条件の組み合わせ');
        }

        return [$prefix . '_source_url' => $url, $prefix . '_checked_on' => $checked,
            $prefix . '_conditions' => $conditions];
    }

    /** Validate an exact HTTPS source or product URL without dereferencing it. */
    private static function url(mixed $value, string $label): ?string
    {
        $url = self::text($value, 2048, $label);
        if ($url !== null && (!QuestionMarkdown::isAllowedLink($url) || parse_url($url, PHP_URL_PORT) !== null)) {
            self::invalid($label);
        }

        return $url;
    }

    /** Accept a real calendar date up to today in JST. */
    public static function checkedOn(mixed $v): ?string
    {
        $date = self::text($v, 10, '確認日');
        $today = (new DateTimeImmutable('now', self::jst()))->format('Y-m-d');
        if ($date !== null && (!self::validDate($date) || $date > $today)) {
            self::invalid('確認日（JST、未来日は指定不可）');
        }

        return $date;
    }

    /**
     * Validate inclusive, nullable calendar bounds for an exam version.
     *
     * @return array{valid_from:?string,valid_to:?string}
     */
    public static function examPeriod(mixed $from, mixed $to): array
    {
        $start = self::text($from, 10, '適用開始日');
        $end = self::text($to, 10, '適用終了日');
        if (
            ($start !== null && !self::validDate($start))
            || ($end !== null && !self::validDate($end))
            || ($start !== null && $end !== null && $start > $end)
        ) {
            self::invalid('試験版の適用期間');
        }

        return ['valid_from' => $start, 'valid_to' => $end];
    }

    /** Verify a MySQL-compatible calendar date. */
    private static function validDate(string $date): bool
    {
        return preg_match('/\A([1-9][0-9]{3})-([0-9]{2})-([0-9]{2})\z/', $date, $m) === 1
            && checkdate((int)$m[2], (int)$m[3], (int)$m[1]);
    }

    /** @return array{?string,?string} UTC timestamp and precision. */
    private static function boundary(mixed $value, string $label, bool $exclusive): array
    {
        if ($value === null) {
            return [null, null];
        }
        if (!is_array($value) || count($value) !== 1) {
            self::invalid($label);
        }
        if (is_string($value['date'] ?? null) && self::validDate($value['date'])) {
            $point = new DateTimeImmutable($value['date'], self::jst());
            $point = $exclusive ? $point->modify('+1 day') : $point;
            $precision = 'DATE';
        } elseif (
            is_string($value['at'] ?? null) && preg_match(
                '/\A([0-9]{4}-[0-9]{2}-[0-9]{2})T(?:[01][0-9]|2[0-3]):[0-5][0-9]:[0-5][0-9](?:\.[0-9]{1,6})?\+09:00\z/',
                $value['at'],
                $m,
            ) && self::validDate($m[1])
        ) {
            $point = new DateTimeImmutable($value['at']);
            $precision = 'TIME';
        } else {
            self::invalid($label . '（JST）');
        }
        $utc = $point->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s.u');
        if (!self::validDate(substr($utc, 0, 10)) || strlen($utc) !== 26) {
            self::invalid($label);
        }

        return [$utc, $precision];
    }

    /** @param array<string,mixed> $exam Target version validity dates. */
    public static function occurrenceFitsVersion(?string $start, ?string $end, array $exam): bool
    {
        return ($start === null || self::inVersion($start, $exam))
            && ($end === null || self::inVersion($end, $exam, true));
    }

    /** @param array<string,mixed> $exam Target version validity dates. */
    private static function inVersion(string $utc, array $exam, bool $exclusive = false): bool
    {
        $point = (new DateTimeImmutable($utc, new DateTimeZone('UTC')))->setTimezone(self::jst());
        $day = ($exclusive ? $point->modify('-1 microsecond') : $point)->format('Y-m-d');

        return (!isset($exam['valid_from']) || $day >= $exam['valid_from'])
            && (!isset($exam['valid_to']) || $day <= $exam['valid_to']);
    }

    /** Create the timezone used by all official schedule and confirmation fields. */
    private static function jst(): DateTimeZone
    {
        return new DateTimeZone('+09:00');
    }

    /** Report the invalid field without reflecting submitted data. */
    private static function invalid(string $label): never
    {
        throw new AdminDenied($label . 'を確認してください。', 422);
    }
}
