<?php
$description = $home ? '資格試験・検定の無料問題集サイト「シカクモ」。'
    . '問題演習、詳しい解説、復習、実力テストで資格取得をサポート。スマートフォンでも手軽に学習できます。'
    : $title . 'から、収録資格と公開問題数を確認できます。';
require __DIR__ . '/seo.php';
?>
<?php if ($home) : ?>
    <header class="catalog-hero mb-4">
        <div class="catalog-intro">
            <h1>資格試験の無料問題集で、合格を目指そう。</h1>
            <p class="fw-semibold mb-2">スキマ時間を、合格への一歩に。</p>
            <p>問題演習・解説・復習・実力テスト。会員登録なしでも無料で学習できます。</p>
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
        <?php $this->Html->script('catalog-search', ['block' => true, 'defer' => true]); ?>
        <aside class="card catalog-search-panel p-3 p-md-4" aria-labelledby="catalog-search-title" data-search-panel>
            <div class="catalog-search-header">
                <h2 id="catalog-search-title" class="h5 mb-0">検索条件</h2>
                <button type="button" class="btn btn-outline-secondary" data-search-close hidden>閉じる</button>
            </div>
            <?= $this->element('catalog/search', ['advanced' => true]) ?>
            <?php if ($categoryCode !== null) : ?><?= $this->element('catalog/categories') ?><?php endif; ?>
        </aside>
        <dialog class="catalog-search-drawer" id="catalog-search-drawer" aria-labelledby="catalog-search-title"></dialog>
    <?php endif; ?>
    <section>
        <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-3">
            <h2 class="mb-0"><?= $home ? '収録資格' : '該当する資格' ?></h2>
            <?php if ($home) : ?>
                <?= $this->Html->link('資格一覧へ', '/certifications') ?>
            <?php else : ?>
                <strong>検索結果 <?= h($total) ?>件</strong>
                <?php $activeFilters = count($categoryCodes) + count($qualifications) + count($difficulties)
                    + (int)($keyword !== ''); ?>
                <button type="button" class="btn btn-outline-primary catalog-search-open" aria-haspopup="dialog"
                    aria-controls="catalog-search-drawer" data-search-open hidden>
                    検索条件<?php if ($activeFilters > 0) : ?>（<?= $activeFilters ?>件適用中）<?php endif; ?>
                </button>
            <?php endif; ?>
        </div>
        <?php if (!$items) : ?>
            <?= $this->element('ui/empty', [
                'title' => $home ? '収録資格は準備中です' : '該当する資格がありません',
                'description' => $home ? '公開された資格がここに表示されます。' : 'キーワードや絞り込み条件を変更してください。',
                'url' => '/certifications', 'actionLabel' => '資格一覧へ',
            ]) ?>
        <?php endif; ?>
        <div class="row row-cols-1 <?= $home ? 'catalog-home-cards row-cols-md-2 row-cols-lg-3 g-lg-4' : '' ?> g-3 mb-4">
        <?php foreach ($items as $item) :
            $standardId = $item['default_exam_version_id'];
            $standard = $versions[$standardId] ?? null;
            $count = $versionCounts[$standardId] ?? 0;
            $itemCategories = array_intersect_key($categories, array_flip($memberships[$item['id']] ?? []));
            ?>
            <div class="col">
                <?= $this->element('ui/certification', [
                    'name' => $item['name'],
                    'version' => $standard ? $standard['name'] : '標準公開版は未設定',
                    'questionCount' => $count,
                    'categories' => array_column($itemCategories, 'name', 'id'),
                    'categoryIcons' => $home ? array_column($itemCategories, 'icon_key', 'id') : [],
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
