<?php
use App\Service\Admin\PresentationInput;

$description = $title . 'の対応試験版・公開問題数・学習情報を確認できます。';
require __DIR__ . '/seo.php';
$stopped = $certification['status'] === 'SUSPENDED' || ($version['status'] ?? null) === 'SUSPENDED';
$selected = $version ?? $standard;
$count = $statistics['progress']['total'] ?? 0;
$selection = $selected ? http_build_query([
    'certification_code' => $certification['code'], 'exam_version_code' => $selected['code'],
]) : '';
$official = $certification['official_url'];
$profile ??= [];
$metrics ??= [];
$schedule ??= [];
$materials ??= [];
?>
<div class="catalog-detail">
<header>
    <?php if (!$stopped) : ?>
        <p class="mb-2"><span class="catalog-tag"><?= h(PresentationInput::CATEGORIES[$profile['category'] ?? ''] ?? '資格区分 未確認') ?></span></p>
    <?php endif; ?>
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
</section>
<?php if (!$stopped) : ?>
    <?= $this->element('catalog/metrics', compact('metrics')) ?>
    <div class="catalog-overview">
        <?= $this->element('catalog/exercise', compact('selected', 'count', 'selection')) ?>
        <?= $this->element('catalog/schedule', compact('schedule', 'selected')) ?>
    </div>
    <?= $this->element('material/groups', ['materials' => $materials, 'screenId' => $version ? 'S006' : 'S005', 'limit' => 2]) ?>
    <?= $this->element('catalog/sources', compact('profile', 'metrics')) ?>
<?php elseif ($selected) : ?>
    <section class="card p-3 p-md-4">
        <h2 class="h4 mb-3"><?= $version ? '収録問題' : '標準公開版' ?></h2>
        <p class="mb-0"><?= h($selected['name']) ?>　<strong>公開 <?= h($count) ?>問</strong></p>
    </section>
<?php endif; ?>
<?php if ($selected && !$stopped) : ?>
    <section class="card p-3 p-md-4" id="catalog-learning">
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
    <section class="card p-3 p-md-4" id="catalog-versions">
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
</div>
