<?php
$query = $this->getRequest()->getQuery('q');
$keyword = is_string($query) ? trim($query) : '';
$certifications = ['ITパスポート' => 100, '基本情報技術者' => 60];
if ($keyword !== '') {
    $certifications = array_filter(
        $certifications,
        static fn ($name) => mb_stripos($name, $keyword) !== false,
        ARRAY_FILTER_USE_KEY,
    );
}
$this->set('breadcrumbs', [['label' => 'ホーム', 'url' => '/'], ['label' => '利用者プレビュー']]);
?>
<?= $this->element('ui/preview_links') ?>
<?= $this->element('ui/heading', [
    'title' => '資格を探す',
    'description' => '資格名や略称から、学習したい問題集を探せます。',
]) ?>
<div class="ui-empty p-3 p-md-4 mb-4">
    <?= $this->Form->create(null, ['type' => 'get']) ?>
    <?= $this->Ui->field('q', '資格名・略称', 'search', ['placeholder' => '例：ITパスポート', 'value' => $keyword]) ?>
    <?= $this->element('ui/button', ['label' => 'サンプルを検索', 'submit' => true]) ?>
    <?= $this->Form->end() ?>
</div>
<?= $this->element('ui/heading', ['level' => 2, 'title' => '収録資格のサンプル']) ?>
<?php if (!$certifications) : ?>
    <?= $this->element('ui/empty', ['title' => '該当するサンプルはありません']) ?>
<?php endif; ?>
<div class="row g-3">
    <?php foreach ($certifications as $name => $count) : ?>
        <div class="col-md-6">
            <?= $this->element('ui/certification', [
                'name' => $name, 'version' => '2026年度版', 'questionCount' => $count,
                'url' => ['_name' => 'ui-preview', 'screen' => 'exercise'],
                'linkLabel' => '演習の表示例を見る',
            ]) ?>
        </div>
    <?php endforeach; ?>
</div>
