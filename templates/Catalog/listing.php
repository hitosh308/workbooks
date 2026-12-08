<?php
$description = $home ? '資格試験の問題集で無料で学習できます。資格名やカテゴリから探しましょう。'
    : $title . 'から、収録資格と公開問題数を確認できます。';
require __DIR__ . '/seo.php';
?>
<?php if ($home) : ?>
    <header class="catalog-hero mb-4">
        <div class="catalog-intro">
            <h1><span class="d-block">無料で学べる</span>資格問題集『シカクモ』</h1>
            <p>問題演習・実力テスト・復習で、資格合格に向けて学べます。</p>
            <?= $this->element('catalog/search') ?>
        </div>
        <?= $this->Html->image('brand/shikakumo-character.webp', [
            'alt' => '', 'width' => 566, 'height' => 426, 'class' => 'catalog-character',
        ]) ?>
    </header>
<?php else : ?>
    <?= $this->element('ui/heading', ['title' => $title]) ?>
<?php endif; ?>
<?php if (!empty($learningNotice)) : ?>
    <?= $this->element('ui/message', ['message' => $learningNotice]) ?>
<?php endif; ?>
<?php if (!empty($learning['sessions'])) : ?>
    <section class="card p-3 p-md-4 my-4">
        <h2 class="h4">演習を続ける</h2>
        <ul class="list-group list-group-flush">
        <?php foreach ($learning['sessions'] as $session) : ?>
            <li class="list-group-item d-flex align-items-center flex-wrap gap-2">
                <?= h($session['certification']) ?> ／ <?= h($session['exam']) ?>
                （<?= h($session['position']) ?> / <?= count($session['slots']) ?>問）
                <?php if ($session['status'] === 'PAUSED') : ?>
                    <?= $this->element('ui/practice_post', [
                        'url' => '/learning/' . $session['id'] . '/resume', 'label' => '再開',
                        'operationKind' => 'resume', 'operationTarget' => $session['id'],
                        'fields' => ['actor' => $actor, 'revision' => $session['revision']],
                    ]) ?>
                <?php else : ?>
                    <?= $this->Html->link('続きから', '/practice/' . $session['id']) ?>
                <?php endif; ?>
            </li>
        <?php endforeach; ?>
        </ul>
    </section>
<?php endif; ?>
<?php if (!empty($learning['recent'])) : ?>
    <section class="card p-3 p-md-4 my-4">
        <h2 class="h4">最近利用した資格</h2>
        <ul class="list-group list-group-flush">
        <?php foreach ($learning['recent'] as $code => $name) : ?>
            <li class="list-group-item"><?= $this->Html->link($name, '/certifications/' . rawurlencode((string)$code)) ?></li>
        <?php endforeach; ?>
        </ul>
    </section>
<?php endif; ?>
<?php if ($home) : ?>
    <?= $this->element('catalog/categories') ?>
<?php endif; ?>
<div class="<?= $home ? 'd-block' : 'catalog-layout' ?>">
    <?php if (!$home) : ?>
        <aside class="card p-3 p-md-4">
            <h2 class="h5 mb-3">検索条件</h2>
            <?= $this->element('catalog/search') ?>
            <?php if ($categoryCode !== '') : ?><?= $this->element('catalog/categories') ?><?php endif; ?>
        </aside>
    <?php endif; ?>
    <section>
        <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-3">
            <h2 class="mb-0"><?= $home ? '収録資格' : '該当する資格' ?></h2>
            <?php if ($home) : ?>
                <?= $this->Html->link('資格一覧へ', '/certifications') ?>
            <?php else : ?>
                <strong>検索結果 <?= h($total) ?>件</strong>
            <?php endif; ?>
        </div>
        <?php if (!$items) : ?>
            <?= $this->element('ui/empty', [
                'title' => $home ? '収録資格は準備中です' : '該当する資格がありません',
                'description' => $home ? '公開された資格がここに表示されます。' : '検索キーワードやカテゴリを変更してください。',
                'url' => '/certifications', 'actionLabel' => '資格一覧へ',
            ]) ?>
        <?php endif; ?>
        <div class="row row-cols-1 <?= $home ? 'row-cols-md-2 row-cols-lg-3' : '' ?> g-3 mb-4">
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
        <?php if (!$home) : ?>
            <?= $this->element('ui/pagination', compact('page', 'totalPages', 'previousUrl', 'nextUrl')) ?>
        <?php endif; ?>
        <?php if (!\App\Service\Release\ReleaseMode::guest() && $this->getRequest()->getAttribute('memberLogoutContext') !== null) : ?>
            <?= $this->Html->link('収録資格をリクエスト', '/certification-requests/new') ?>
        <?php endif; ?>
    </section>
</div>
