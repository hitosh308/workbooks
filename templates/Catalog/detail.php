<?php
$description = $title . 'の対応試験版・公開問題数・学習情報を確認できます。';
require __DIR__ . '/seo.php';
$stopped = $certification['status'] === 'SUSPENDED' || ($version['status'] ?? null) === 'SUSPENDED';
$selected = $version ?? $standard;
$count = $statistics['progress']['total'] ?? 0;
$selection = $selected ? http_build_query([
    'certification_code' => $certification['code'], 'exam_version_code' => $selected['code'],
]) : '';
$official = $certification['official_url'];
?>
<div class="catalog-detail">
<header>
    <?= $this->element('ui/heading', ['title' => $title]) ?>
    <div class="d-flex flex-wrap gap-2 align-items-center">
        <?php if ($stopped) : ?>
            <span class="ui-status bg-warning-subtle text-warning-emphasis">停止中</span>
        <?php else : ?>
            <?= $this->element('ui/status', ['status' => 'published']) ?>
        <?php endif; ?>
        <?php foreach ($categories as $category) : ?>
            <?= $this->Html->link($category['name'], '/categories/' . rawurlencode($category['code']), ['class' => 'catalog-tag']) ?>
        <?php endforeach; ?>
    </div>
</header>
<?php if ($stopped) : ?>
    <p class="alert alert-warning mb-0">利用停止中です。演習は開始できません。</p>
<?php endif; ?>
<div class="catalog-overview">
    <section class="card p-3 p-md-4">
        <h2 class="h4 mb-3">概要</h2>
        <?php if ($aliases) : ?><p class="text-body-secondary">略称・別名　<?= h(implode('、', $aliases)) ?></p><?php endif; ?>
        <?php if ($certification['description']) : ?><p><?= nl2br(h($certification['description'])) ?></p><?php endif; ?>
        <?php if ($certification['organization']) : ?><p>実施団体　<?= h($certification['organization']) ?></p><?php endif; ?>
        <?php if ($official && filter_var($official, FILTER_VALIDATE_URL)
            && in_array(parse_url($official, PHP_URL_SCHEME), ['https', 'http'], true)) : ?>
            <p><?= $this->Ui->externalLink('公式サイト', $official) ?></p>
        <?php endif; ?>
        <?php if ($version && !$stopped && $standard && $version['id'] !== $standard['id']
            && array_search($version['id'], array_keys($versions), true)
            > array_search($standard['id'], array_keys($versions), true)) : ?>
            <p>旧公開版</p>
        <?php endif; ?>
        <?php if ($version && ($version['valid_from'] || $version['valid_to'])) : ?>
            <p>適用期間　<?= h($version['valid_from']?->format('Y-m-d')) ?> 〜 <?= h($version['valid_to']?->format('Y-m-d')) ?></p>
        <?php endif; ?>
        <div class="catalog-edition">
            <h3 class="h6"><?= $version ? '収録問題' : '標準公開版' ?></h3>
            <?php if ($selected) : ?>
                <p class="mb-0"><?= h($selected['name']) ?>　<strong>公開 <?= h($count) ?>問</strong></p>
            <?php else : ?>
                <p class="mb-0">標準公開版は未設定です。公開中の試験版がある場合は、下の一覧から選べます。</p>
            <?php endif; ?>
        </div>
    </section>
    <?php if ($selected && !$stopped) : ?>
        <section class="card p-3 p-md-4 catalog-menu" aria-label="学習メニュー">
            <h2 class="h4 mb-3">学習メニュー</h2>
            <?php if ($count > 0) : ?>
                <?= $this->element('ui/practice_post', [
                    'url' => '/learning', 'operationKind' => 'start', 'label' => 'クイック演習（全分野から5問）',
                    'fields' => ['actor' => $actor, 'mode' => 'PRACTICE',
                        'certification_code' => $certification['code'], 'exam_version_code' => $selected['code'],
                        'question_count' => 5, 'quick' => 1],
                ]) ?>
                <?= $this->element('ui/button', ['label' => '演習設定', 'variant' => 'secondary',
                    'url' => '/practice/setup?' . $selection]) ?>
                <?php if ($selected['test_enabled']) : ?>
                    <?= $this->element('ui/button', ['label' => '実力テスト', 'variant' => 'secondary',
                        'url' => '/mock-test/setup?' . $selection]) ?>
                <?php endif; ?>
            <?php else : ?>
                <p>収録問題は準備中です。演習は開始できません。</p>
            <?php endif; ?>
            <?= $this->element('ui/button', ['label' => '復習メニュー', 'variant' => 'secondary', 'url' => '/review?' . $selection]) ?>
            <?php if (!empty($examLearning['sessions'])) : ?>
                <?= $this->Html->link(
                    'この試験版の演習の続きへ',
                    ($examLearning['sessions'][0]['mode'] === 'MOCK_TEST' ? '/mock-test/' : '/practice/')
                        . rawurlencode($examLearning['sessions'][0]['id']),
                    ['class' => 'btn btn-outline-primary'],
                ) ?>
            <?php endif; ?>
        </section>
    <?php endif; ?>
</div>
<?php if ($selected && !$stopped) : ?>
    <section class="card p-3 p-md-4">
        <h2 class="h4 mb-3">学習状況</h2>
        <?= $this->element('practice/learning_progress', $statistics['progress']) ?>
        <p class="mt-3 mb-0">ブックマークから出題可能 <?= h($statistics['review']['bookmarked'] ?? 0) ?> 問</p>
    </section>
<?php endif; ?>
<?php if (!$stopped && !empty($domains)) : ?>
    <section class="card p-3 p-md-4">
        <h2 class="h4">出題分野</h2>
        <p>親分野は子孫分野を含みます。複数の分野に属する問題があるため、分野別件数の合計と全体件数は異なる場合があります。</p>
        <ul class="list-group list-group-flush">
            <?php foreach ($domains as $domain) : ?>
                <li class="list-group-item px-0"><?= h($domain['name']) ?> <?= h($domain['count']) ?>問</li>
            <?php endforeach; ?>
        </ul>
    </section>
<?php endif; ?>
<?php if ($versions) : ?>
    <section class="card p-3 p-md-4">
        <h2 class="h4">対応試験版</h2>
        <ul class="list-group list-group-flush">
            <?php if ($standard) : ?>
                <li class="list-group-item px-0"><?= $this->Html->link($standard['name'] . '（標準公開版）', $path . '/' . rawurlencode($standard['code'])) ?></li>
            <?php endif; ?>
            <?php foreach ($versions as $candidate) : ?>
                <?php if ($candidate['id'] !== ($standard['id'] ?? null)) : ?>
                    <li class="list-group-item px-0"><?= $this->Html->link(
                        $candidate['name'] . ($candidate['status'] === 'SUSPENDED' ? '（停止中）' : ''),
                        $path . '/' . rawurlencode($candidate['code']),
                    ) ?></li>
                <?php endif; ?>
            <?php endforeach; ?>
        </ul>
    </section>
<?php endif; ?>
<?php if (!$version && $related) : ?>
    <section class="card p-3 p-md-4">
        <h2 class="h4">関連資格</h2>
        <ul class="list-group list-group-flush">
        <?php foreach ($related as $item) : ?>
            <li class="list-group-item px-0"><?= $this->Html->link($item['name'], '/certifications/' . rawurlencode($item['code'])) ?></li>
        <?php endforeach; ?>
        </ul>
    </section>
<?php endif; ?>
<?= $this->element('materials', ['placement' => $version ? 'S006' : 'S005']) ?>
</div>
