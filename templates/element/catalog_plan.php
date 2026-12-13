<?php
$labels = [
    'category' => '資格区分', 'difficulty_level' => '難易度', 'study_hours_min' => '勉強時間の下限',
    'study_hours_max' => '勉強時間の上限', 'pass_rate_pct' => '合格率', 'pass_exam_year' => '合格率の対象年度',
    'pass_exam_session' => '合格率の対象回', 'fee_jpy' => '受験料',
    'kind' => '開催方式', 'rolling' => '随時受付', 'official_url' => '公式URL', 'checked_on' => '確認日（JST）',
    'exam_starts' => '試験開始', 'exam_ends' => '試験終了', 'apply_starts' => '申込開始', 'apply_deadline' => '申込期限',
    'title' => $plan['kind'] === 'schedule' ? '開催回名' : '教材名', 'material_type' => '教材種別',
    'canonical_url' => '正規URL', 'source_url' => '情報出典URL', 'description' => '紹介文', 'publisher' => '出版社',
    'edition' => '書籍の版', 'isbn' => 'ISBN', 'presenter_name' => '講師名・チャンネル名',
    'duration_seconds' => '動画時間（秒）', 'provider_item_key' => '配信元ID',
    'image_code' => '教材画像コード', 'clear_legacy_image' => '従来の画像の解除',
];
foreach (['category' => '資格区分', 'difficulty' => '難易度', 'study' => '勉強時間', 'pass' => '合格率', 'fee' => '受験料']
    as $prefix => $name
) {
    foreach (['basis' => '根拠区分', 'source_url' => '出典URL', 'checked_on' => '確認日', 'conditions' => '適用条件・根拠']
        as $suffix => $caption
    ) {
        $labels[$prefix . '_' . $suffix] = $name . 'の' . $caption;
    }
}
$labels = ($this->get('catalogFieldLabels') ?? []) + $labels;
$display = static function (mixed $value): string {
    if (is_array($value)) {
        return str_replace(['T', '+09:00'], [' ', ' JST'], $value['date'] ?? $value['at'] ?? '');
    }

    return $value === null || $value === '' ? '未設定' : (string)$value;
};
?>
<?php if ($plan['changes']) : ?>
    <dl class="mb-3">
    <?php foreach ($plan['changes'] as $field => [$old, $new]) : ?>
        <dt><?= h($labels[$field] ?? $field) ?></dt>
        <dd class="text-break">変更前 <?= h($display($old)) ?><br>変更後 <?= h($display($new)) ?></dd>
    <?php endforeach; ?>
    </dl>
<?php endif; ?>
<?php if ($plan['editions']) : ?>
    <h4 class="h6">承認対象の試験版対応</h4>
    <ul>
    <?php foreach ($plan['editions'] as $edition) : ?>
        <li class="mb-2">
            <?= h($edition['scope']['exam_name']) ?>（<?= h($edition['scope']['exam_code']) ?>）
            <?php if ($edition['changed']) : ?>
                <br>変更前 <?= $edition['before'] === null ? '関連なし' :
                    '表示順 ' . (int)$edition['before']['sort_order'] . ' · ' . h($display($edition['before']['learning_purpose'])) ?>
            <?php endif; ?>
            <br>表示順 <?= (int)$edition['after']['sort_order'] ?> · <?= h($display($edition['after']['learning_purpose'])) ?>
        </li>
    <?php endforeach; ?>
    </ul>
<?php endif; ?>
<?php if ($plan['kind'] === 'materials' && $plan['data']['material_type'] !== 'YOUTUBE') : ?>
    <h4 class="h6">広告掲載</h4>
    <?php if ($plan['adScreens']) : ?>
        <p>案件承認の対象画面 · <?= h(implode('、', $plan['adScreens'])) ?></p>
    <?php else : ?>
        <p>掲載条件を満たす広告リンクはありません。教材公開時は正規URLを使用します。</p>
    <?php endif; ?>
<?php endif; ?>
<?php if ($plan['offers']) : ?>
    <h4 class="h6">承認対象の販売先</h4>
    <ul class="text-break">
    <?php $offerChanges = array_column(array_filter($plan['offerChanges'], fn($change) => $change['id'] !== 0), null, 'id'); ?>
    <?php foreach ($plan['offers'] as $offer) : ?>
        <li class="mb-2">
            <?= h($offer['provider']) ?> · <?= h($offer['affiliate_url']) ?>
            <br>表示順 <?= (int)$offer['sort_order'] ?> · 確認日 <?= h($display($offer['checked_at'])) ?>
            · <?= h(implode('、', $offer['approved_screens']) ?: '掲載承認なし') ?>
            <?php if (isset($offerChanges[$offer['id']])) : ?>
                <?php $old = $offerChanges[$offer['id']]['before']; ?>
                <br>変更前 <?= h($old['provider']) ?> · <?= h($old['affiliate_url']) ?> · 表示順 <?= (int)$old['sort_order'] ?>
                · 確認日 <?= h($display($old['checked_at'])) ?>
                <?php if ($old['affiliate_html'] !== $offer['affiliate_html']) : ?> · ASP公式HTMLを変更<?php endif; ?>
            <?php endif; ?>
        </li>
    <?php endforeach; ?>
    </ul>
<?php endif; ?>
<?php if ($plan['impact']) : ?>
    <h4 class="h6">影響する資格・試験版</h4>
    <ul>
    <?php foreach ($plan['impact'] as $affected) : ?>
        <li><?= h($affected['cert_name']) ?>（<?= h($affected['cert_code']) ?>）
            · <?= h($affected['exam_name']) ?>（<?= h($affected['exam_code']) ?>）</li>
    <?php endforeach; ?>
    </ul>
<?php endif; ?>
<?php if ($plan['requiresRepublish']) : ?>
    <p class="text-danger">停止済みの情報が含まれます。再公開にはOWNERの明示承認が必要です。</p>
<?php endif; ?>
<?php if ($plan['holds']) : ?>
    <h4 class="h6">公開保留理由</h4>
    <ul class="text-danger"><?php foreach ($plan['holds'] as $hold) : ?><li><?= h($hold) ?></li><?php endforeach; ?></ul>
<?php endif; ?>
<?php if ($plan['missing']) : ?>
    <p class="mb-2">未設定の任意項目 · <?= h(implode('、', $plan['missing'])) ?></p>
<?php endif; ?>
<?php foreach ($plan['warnings'] as $warning) : ?>
    <p class="mb-2"><?= h($warning) ?></p>
<?php endforeach; ?>
