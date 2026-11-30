<?php
$description = $home ? '資格試験の問題集で無料で学習できます。資格名やカテゴリから探しましょう。'
    : $title . 'から、収録資格と公開問題数を確認できます。';
require __DIR__ . '/seo.php';
?>
<?= $this->element('ui/heading', ['title' => $title, 'level' => 1, 'description' => $home ? $description : '']) ?>
<?= $this->Form->create(null, ['type' => 'get', 'url' => '/certifications/search', 'class' => 'my-4']) ?>
<div class="row gx-3 align-items-end">
    <div class="col-md">
        <?= $this->Ui->field('q', '資格名・略称・別名', 'search', ['value' => $keyword, 'maxlength' => 255]) ?>
    </div>
    <div class="col-md">
        <?= $this->Ui->field('category', 'カテゴリ', 'select', ['empty' => 'すべて',
            'value' => $categoryCode, 'options' => array_column($categories, 'name', 'code')]) ?>
    </div>
    <div class="col-md-auto mb-3"><?= $this->element('ui/button', ['label' => '検索', 'submit' => true]) ?></div>
</div>
<?= $this->Form->end() ?>
<?php if ($home || $categoryCode !== '') : ?>
    <nav aria-label="カテゴリ" class="mb-4">
        <h2 class="h5">カテゴリ</h2>
        <ul class="list-inline">
        <?php foreach ($categories as $category) : ?>
            <li class="list-inline-item">
                <?= $this->Html->link($category['name'], '/categories/' . rawurlencode($category['code'])) ?>
            </li>
        <?php endforeach; ?>
        </ul>
    </nav>
<?php endif; ?>
<h2 class="h4"><?= $home ? '収録資格' : '該当する資格' ?></h2>
<?php if (!$home) : ?><p><?= h($total) ?>件</p><?php endif; ?>
<?php if (!$items) : ?>
    <?= $this->element('ui/empty', [
        'title' => '該当する資格がありません',
        'description' => '検索キーワードやカテゴリを変更してください。',
        'url' => '/certifications', 'actionLabel' => '資格一覧へ',
    ]) ?>
<?php endif; ?>
<div class="row row-cols-1 row-cols-md-2 row-cols-lg-3 g-3 mb-4">
<?php foreach ($items as $item) :
    $standardId = $item['default_exam_version_id'];
    $standard = $versions[$standardId] ?? null;
    $count = $versionCounts[$standardId] ?? 0;
    $otherVersions = [];
    if (!$standard) {
        foreach ($versions as $candidate) {
            if ($candidate['certification_id'] === $item['id']) {
                $otherVersions[] = $candidate['name'] . ' ' . ($versionCounts[$candidate['id']] ?? 0) . '問';
            }
        }
    }
    $labels = array_column(array_intersect_key($categories, array_flip($memberships[$item['id']] ?? [])), 'name');
    ?>
    <div class="col">
        <?= $this->element('ui/certification', [
            'name' => $item['name'],
            'version' => $standard ? $standard['name'] : '標準公開版は未設定',
            'questionCount' => $standard || !$otherVersions ? $count : null,
            'otherVersions' => $otherVersions,
            'categories' => $labels,
            'aliases' => $aliases[$item['id']] ?? [],
            'url' => '/certifications/' . rawurlencode($item['code']),
        ]) ?>
    </div>
<?php endforeach; ?>
</div>
<?php if ($home) : ?>
    <?= $this->Html->link('資格一覧へ', '/certifications', ['class' => 'btn btn-outline-primary']) ?>
<?php else : ?>
    <?= $this->element('ui/pagination', compact('page', 'totalPages', 'previousUrl', 'nextUrl')) ?>
<?php endif; ?>
