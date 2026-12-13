<?php
use App\Service\Admin\PresentationInput;
use App\Service\RakutenTextLink;

$labels = [];
$text = function (string $key, string $label, array $options = []) use ($fields, &$labels): string {
    $labels[$key] = $label;

    return $this->Form->control('fields.' . $key, $options + [
        'label' => $label, 'value' => $fields[$key] ?? '', 'class' => 'form-control',
        'templates' => ['inputContainer' => '<div class="col-md-6 input {{type}}{{required}}">{{content}}</div>'],
    ]);
};
$select = fn(string $key, string $label, array $options, string|false $empty = '未確認') =>
    $text($key, $label, ['options' => $options, 'empty' => $empty, 'class' => 'form-select']);
$evidence = fn(string $prefix) =>
    $text($prefix . '_source_url', '出典URL', ['type' => 'url', 'maxlength' => 2048])
    . $text($prefix . '_checked_on', '確認日（JST）', ['type' => 'date'])
    . $text($prefix . '_conditions', '適用条件・根拠', ['maxlength' => 500]);
$number = fn(string $key, string $caption, int $min, int $max) =>
    $text($key, $caption, ['type' => 'number', 'min' => $min, 'max' => $max]);
?>
<?php if ($kind === 'profile') : ?>
<div class="row g-3">
    <?= $select('category', '資格区分', PresentationInput::CATEGORIES) ?>
    <?= $evidence('category') ?>
</div>
<?php elseif ($kind === 'metrics') : ?>
<fieldset class="row g-3 mb-4">
    <legend class="h5">難易度</legend>
    <?= $number('difficulty_level', '難易度（1〜5）', 1, 5) ?>
    <?= $select('difficulty_basis', '根拠区分', PresentationInput::BASIS) ?>
    <?= $evidence('difficulty') ?>
</fieldset>
<fieldset class="row g-3 mb-4">
    <legend class="h5">勉強時間</legend>
    <?= $number('study_hours_min', '下限（時間）', 1, 65535) ?>
    <?= $number('study_hours_max', '上限（時間）', 1, 65535) ?>
    <?= $select('study_basis', '根拠区分', PresentationInput::BASIS) ?>
    <?= $evidence('study') ?>
</fieldset>
<fieldset class="row g-3 mb-4">
    <legend class="h5">公式合格率</legend>
    <?= $text('pass_rate_pct', '合格率（%）', ['type' => 'number', 'min' => 0, 'max' => 100, 'step' => '0.01']) ?>
    <?= $number('pass_exam_year', '対象年度', 1, 9999) ?>
    <?= $text('pass_exam_session', '対象回（年度集計は空欄）', ['maxlength' => 120]) ?>
    <?= $evidence('pass') ?>
</fieldset>
<fieldset class="row g-3">
    <legend class="h5">公式受験料</legend>
    <?= $number('fee_jpy', '受験料（円）', 0, 4294967295) ?>
    <?= $evidence('fee') ?>
</fieldset>
<?php elseif ($kind === 'schedule') : ?>
<div class="row g-3">
    <?= $text('title', '開催回名', ['maxlength' => 255]) ?>
    <?= $select('kind', '開催方式', PresentationInput::SCHEDULE, '選択してください') ?>
    <?= $select('rolling', 'CBTの受付', [0 => '受付期間を指定、または未確認', 1 => '随時受付'], false) ?>
    <?= $text('official_url', '公式URL', ['type' => 'url', 'maxlength' => 2048]) ?>
    <?= $text('checked_on', '確認日（JST）', ['type' => 'date']) ?>
</div>
<fieldset class="row g-3 mt-3">
    <legend class="h5">公表日時（JST）</legend>
    <p class="mb-0">日付のみは「2027-04-18」、時刻も公表されている場合は「2027-04-18 09:30」の形式で入力します。</p>
    <?php foreach (PresentationInput::BOUNDARIES as $key => [, $label]) : ?>
        <?= $text($key, $label, ['value' => str_replace(['T', '+09:00'], [' ', ''],
            $fields[$key]['date'] ?? $fields[$key]['at'] ?? ''), 'maxlength' => 26]) ?>
    <?php endforeach; ?>
</fieldset>
<?php elseif ($kind === 'materials') : ?>
<div class="row g-3 mb-4">
    <?= $select('material_type', '教材種別', PresentationInput::MATERIALS, '選択してください') ?>
    <?= $text('title', '教材名', ['maxlength' => 255]) ?>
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
    <p>YouTubeの無料動画は正規視聴URLを使用します。</p>
    <label class="d-block mb-2"><input class="form-check-input" type="checkbox" name="offer_enabled" value="1"
        <?= $offer ? 'checked' : '' ?>> 販売先の変更を下書きに含める</label>
    <?php foreach (['id' => '変更する販売先（新規は0）', 'provider' => 'ASPコード', 'previous_url' => '差し替え前のURL',
        'affiliate_url' => 'アフィリエイトURL', 'affiliate_html' => '楽天のASP公式テキストリンクHTML',
        'checked_at' => 'リンク確認日（JST）', 'sort_order' => '販売先の表示順'] as $key => $label) : ?>
        <?= $this->Form->control('offer.' . $key, ['label' => $label, 'class' => 'form-control',
            'value' => $offer[$key] ?? (in_array($key, ['id', 'sort_order'], true) ? '0' : ''),
            'type' => match ($key) {'affiliate_html' => 'textarea', 'checked_at' => 'date', default => 'text'},
            'maxlength' => $key === 'affiliate_html' ? RakutenTextLink::HTML_LIMIT : RakutenTextLink::URL_LIMIT]) ?>
    <?php endforeach; ?>
</details>
<?php endif; ?>
<?php $this->set('catalogFieldLabels', $labels); ?>
