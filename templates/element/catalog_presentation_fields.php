<?php
use App\Service\Admin\PresentationInput;

$labels = [];
$text = function (string $key, string $label, array $options = []) use ($fields, &$labels): string {
    $labels[$key] = $label;

    return $this->Ui->adminControl('fields.' . $key, $options + [
        'label' => $label, 'value' => $fields[$key] ?? '', 'class' => 'form-control',
        'templates' => ['inputContainer' => '<div class="col-md-6 input {{type}}{{required}}">{{content}}</div>'],
    ]);
};
$select = fn(string $key, string $label, array $options, string|false $empty = '未確認', bool|array $badge = false) =>
    $text($key, $label, ['options' => $options, 'empty' => $empty, 'class' => 'form-select', 'requiredBadge' => $badge]);
$evidence = fn(string $prefix, array $present, array $official, array $estimate = []) =>
    $text($prefix . '_source_url', '出典URL', ['type' => 'url', 'maxlength' => 2048, 'requiredBadge' => $official])
    . $text($prefix . '_checked_on', '確認日（JST）', ['type' => 'date', 'requiredBadge' => $present])
    . $text($prefix . '_conditions', '適用条件・根拠', ['maxlength' => 500, 'requiredBadge' => $estimate]);
$number = fn(string $key, string $caption, int $min, int $max, array $badge = []) =>
    $text($key, $caption, ['type' => 'number', 'min' => $min, 'max' => $max, 'requiredBadge' => $badge]);

// These conditions describe the combinations validated by PresentationInput in the editor.
$hasAny = fn(string ...$keys): array => array_map(static fn(string $key): array => ["fields[$key]" => true], $keys);
$evidenceFields = fn(string $prefix): array => [$prefix . '_source_url', $prefix . '_checked_on', $prefix . '_conditions'];
$category = [['fields[category]' => true]];
$difficulty = ['fields[difficulty_level]' => true];
$study = [['fields[study_hours_min]' => true], ['fields[study_hours_max]' => true]];
$studyBasisAndEvidence = $hasAny('study_basis', ...$evidenceFields('study'));
$pass = ['fields[pass_rate_pct]' => true];
$fee = [['fields[fee_jpy]' => true]];
?>
<?php if ($kind === 'profile') : ?>
<div class="row g-3">
    <?= $select('category', '資格区分', PresentationInput::CATEGORIES,
        badge: $hasAny(...$evidenceFields('category'))) ?>
    <?= $evidence('category', $category, $category) ?>
</div>
<?php elseif ($kind === 'metrics') : ?>
<fieldset class="row g-3 mb-4">
    <legend class="h5">難易度</legend>
    <?= $number('difficulty_level', '難易度（1〜5）', 1, 5,
        $hasAny('difficulty_basis', ...$evidenceFields('difficulty'))) ?>
    <?= $select('difficulty_basis', '根拠区分', PresentationInput::BASIS, badge: [$difficulty]) ?>
    <?= $evidence('difficulty', [$difficulty], [$difficulty + ['fields[difficulty_basis]' => 'OFFICIAL']],
        [['fields[difficulty_basis]' => 'ESTIMATE']]) ?>
</fieldset>
<fieldset class="row g-3 mb-4">
    <legend class="h5">勉強時間</legend>
    <?= $number('study_hours_min', '下限（時間）', 1, 65535,
        [['fields[study_hours_max]' => true], ...$studyBasisAndEvidence]) ?>
    <?= $number('study_hours_max', '上限（時間）', 1, 65535,
        [['fields[study_hours_min]' => true], ...$studyBasisAndEvidence]) ?>
    <?= $select('study_basis', '根拠区分', PresentationInput::BASIS, badge: $study) ?>
    <?= $evidence('study', $study,
        array_map(static fn(array $bound): array => $bound + ['fields[study_basis]' => 'OFFICIAL'], $study),
        [['fields[study_basis]' => 'ESTIMATE']]) ?>
</fieldset>
<fieldset class="row g-3 mb-4">
    <legend class="h5">公式合格率</legend>
    <?= $text('pass_rate_pct', '合格率（%）', ['type' => 'number', 'min' => 0, 'max' => 100, 'step' => '0.01',
        'requiredBadge' => $hasAny('pass_exam_year', 'pass_exam_session', ...$evidenceFields('pass'))]) ?>
    <?= $number('pass_exam_year', '対象年度', 1, 9999, [$pass]) ?>
    <?= $text('pass_exam_session', '対象回（年度集計は空欄）', ['maxlength' => 120,
        'requiredBadge' => [$pass + ['fields[pass_conditions]' => ['lacks' => '年度集計']]]]) ?>
    <?= $evidence('pass', [$pass], [$pass]) ?>
</fieldset>
<fieldset class="row g-3">
    <legend class="h5">公式受験料</legend>
    <?= $number('fee_jpy', '受験料（円）', 0, 4294967295, $hasAny(...$evidenceFields('fee'))) ?>
    <?= $evidence('fee', $fee, $fee) ?>
</fieldset>
<?php elseif ($kind === 'schedule') : ?>
<div class="row g-3">
    <?= $text('title', '開催回名', ['maxlength' => 255]) ?>
    <?= $select('kind', '開催方式', PresentationInput::SCHEDULE, '選択してください', true) ?>
    <?= $select('rolling', 'CBTの受付', [0 => '受付期間を指定、または未確認', 1 => '随時受付'], false) ?>
    <?= $text('official_url', '公式URL', ['type' => 'url', 'maxlength' => 2048, 'requiredBadge' => true]) ?>
    <?= $text('checked_on', '確認日（JST）', ['type' => 'date', 'requiredBadge' => true]) ?>
</div>
<fieldset class="row g-3 mt-3">
    <legend class="h5">公表日時（JST）</legend>
    <p class="mb-0">日付のみは「2027-04-18」、時刻も公表されている場合は「2027-04-18 09:30」の形式で入力します。</p>
    <?php foreach (PresentationInput::BOUNDARIES as $key => [, $label]) : ?>
        <?= $text($key, $label, ['value' => str_replace(['T', '+09:00'], [' ', ''],
            $fields[$key]['date'] ?? $fields[$key]['at'] ?? ''), 'maxlength' => 26,
            'requiredBadge' => $key === 'exam_starts' ? [['fields[kind]' => 'FIXED']] : false]) ?>
    <?php endforeach; ?>
</fieldset>
<?php elseif ($kind === 'materials') : ?>
<div class="row g-3 mb-4">
    <?= $select('material_type', '教材種別', PresentationInput::MATERIALS, '選択してください', true) ?>
    <?= $text('title', '教材名', ['maxlength' => 255, 'requiredBadge' => true]) ?>
    <?= $text('description', '紹介文', ['type' => 'textarea', 'rows' => 3, 'maxlength' => 4000]) ?>
    <?= $text('learning_purpose', 'この試験版での学習目的', ['maxlength' => 255]) ?>
    <?= $text('canonical_url', '正規URL', ['type' => 'url', 'maxlength' => 2048]) ?>
    <?= $text('source_url', '情報出典URL', ['type' => 'url', 'maxlength' => 2048]) ?>
    <?= $text('checked_on', '確認日（JST）', ['type' => 'date']) ?>
    <?= $number('sort_order', 'この試験版での表示順', 0, 4294967295) ?>
    <?= $text('image_code', '許諾確認済みの教材画像コード（任意）', ['maxlength' => 64]) ?>
    <?php if (!empty($state['row']['image_asset_id'])) : ?>
        <?= $select('clear_legacy_image', '従来の画像', [0 => '関連付けを維持', 1 => '教材との関連付けを解除'], false) ?>
    <?php endif; ?>
</div>
<fieldset class="row g-3 mb-4" data-material-types="REFERENCE WORKBOOK">
    <legend class="h5">書籍の項目</legend>
    <?= $text('publisher', '出版社', ['maxlength' => 255]) ?>
    <?= $text('edition', '書籍の版', ['maxlength' => 255]) ?>
    <?= $text('isbn', 'ISBN', ['maxlength' => 64]) ?>
</fieldset>
<fieldset class="row g-3 mb-4" data-material-types="UDEMY YOUTUBE">
    <legend class="h5">講座・動画の項目</legend>
    <?= $text('provider_item_key', '配信元の講座ID・YouTube動画ID', ['maxlength' => 128]) ?>
    <?= $text('presenter_name', '講師名・チャンネル名（任意）', ['maxlength' => 255]) ?>
    <?= $number('duration_seconds', '動画時間（秒、任意）', 1, 4294967295) ?>
</fieldset>
<details class="admin-action" data-material-types="REFERENCE WORKBOOK UDEMY" <?= $offer ? 'open' : '' ?>>
    <summary>アフィリエイト販売先を追加・変更</summary>
    <p>販売先の登録は任意です。広告の掲載には案件承認とリンク確認日が必要です。</p>
    <label class="d-block mb-2"><input class="form-check-input" type="checkbox" name="offer_enabled" value="1"
        <?= $offer ? 'checked' : '' ?>> 販売先の変更を下書きに含める</label>
    <?= $this->element('catalog_offer_fields', [
        'prefix' => 'offer', 'offer' => $offer,
        'offerWhen' => ['offer_enabled' => '1', 'fields[material_type]' => ['not' => 'YOUTUBE']],
    ]) ?>
</details>
<?php endif; ?>
<?php $this->set('catalogFieldLabels', $labels); ?>
