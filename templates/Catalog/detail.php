<?php
$description = $title . 'の対応試験版・公開問題数・学習情報を確認できます。';
require __DIR__ . '/seo.php';
$stopped = $certification['status'] === 'SUSPENDED' || ($version['status'] ?? null) === 'SUSPENDED';
$selected = $version ?? $standard;
$count = $versionCounts[$selected['id'] ?? 0] ?? 0;
$official = $certification['official_url'];
?>
<?= $this->element('ui/heading', ['title' => $title, 'level' => 1]) ?>
<?php if ($stopped) : ?>
    <p class="alert alert-warning">利用停止中です。演習は開始できません。</p>
<?php endif; ?>
<?php if (!$version) : ?>
    <?php if ($aliases) : ?><p>略称・別名 <?= h(implode('、', $aliases)) ?></p><?php endif; ?>
    <?php if ($certification['description']) : ?><p><?= nl2br(h($certification['description'])) ?></p><?php endif; ?>
    <?php if ($certification['organization']) : ?><p>実施団体 <?= h($certification['organization']) ?></p><?php endif; ?>
    <?php if ($official && filter_var($official, FILTER_VALIDATE_URL)
        && in_array(parse_url($official, PHP_URL_SCHEME), ['https', 'http'], true)) : ?>
        <p><?= $this->Html->link('公式サイト', $official) ?></p>
    <?php endif; ?>
    <?php foreach ($categories as $category) : ?>
        <?= $this->Html->link($category['name'], '/categories/' . rawurlencode($category['code'])) ?>
    <?php endforeach; ?>
<?php else : ?>
    <p>公開状態 <?= $stopped ? '停止中' : '公開中' ?></p>
    <?php if (!$stopped && $standard && $version['id'] !== $standard['id']
        && array_search($version['id'], array_keys($versions), true)
        > array_search($standard['id'], array_keys($versions), true)) : ?>
        <p>旧公開版</p>
    <?php endif; ?>
    <?php if ($version['valid_from'] || $version['valid_to']) : ?>
        <p>適用期間 <?= h($version['valid_from']?->format('Y-m-d')) ?> 〜 <?= h($version['valid_to']?->format('Y-m-d')) ?></p>
    <?php endif; ?>
<?php endif; ?>
<h2 class="h4 mt-4"><?= $version ? '収録問題' : '標準公開版' ?></h2>
<?php if ($selected) : ?>
    <p><?= h($selected['name']) ?>　公開 <?= h($count) ?>問</p>
    <?php if (!$stopped) : ?>
        <p>ブックマークから出題可能 <?= h($examLearning['bookmarks'][$selected['id']] ?? 0) ?> 問</p>
        <?php if (!empty($examLearning['sessions'])) : ?>
            <p><?= $this->Html->link(
                'この試験版の演習の続きへ',
                '/practice/' . rawurlencode($examLearning['sessions'][0]['id']),
                ['class' => 'btn btn-outline-primary'],
            ) ?></p>
        <?php endif; ?>
        <p><?= $this->Html->link('復習メニュー', '/review?' . http_build_query([
            'certification_code' => $certification['code'], 'exam_version_code' => $selected['code'],
        ])) ?></p>
    <?php endif; ?>
    <?php if (!$stopped && $count > 0) : ?>
        <section aria-label="学習メニュー">
            <div class="d-flex flex-wrap gap-2">
                <?= $this->element('ui/practice_post', [
                    'url' => '/learning', 'operationKind' => 'start', 'label' => 'クイック演習（全分野から5問）',
                    'fields' => ['actor' => $actor, 'mode' => 'PRACTICE',
                        'certification_code' => $certification['code'], 'exam_version_code' => $selected['code'],
                        'question_count' => 5, 'quick' => 1],
                ]) ?>
                <?= $this->element('ui/button', ['label' => '演習設定', 'variant' => 'secondary',
                    'url' => '/practice/setup?' . http_build_query([
                        'certification_code' => $certification['code'], 'exam_version_code' => $selected['code'],
                    ])]) ?>
                <?php if ($selected['test_enabled']) : ?>
                    <?= $this->element('ui/button', ['label' => '実力テスト', 'variant' => 'secondary',
                        'url' => '/practice/setup?' . http_build_query([
                            'certification_code' => $certification['code'], 'exam_version_code' => $selected['code'],
                            'mode' => 'MOCK_TEST',
                        ])]) ?>
                <?php endif; ?>
            </div>
        </section>
    <?php elseif (!$stopped) : ?>
        <p>収録問題は準備中です。演習は開始できません。</p>
    <?php endif; ?>
<?php else : ?>
    <p>標準公開版は未設定です。公開中の試験版がある場合は、下の一覧から選べます。</p>
<?php endif; ?>
<?php if ($version && $domains) : ?>
    <h2 class="h4 mt-4">出題分野</h2>
    <p>親分野は子孫分野を含みます。複数の分野に属する問題があるため、分野別件数の合計と全体件数は異なる場合があります。</p>
    <ul>
        <?php foreach ($domains as $domain) : ?>
            <li><?= h($domain['name']) ?> <?= h($domain['count']) ?>問</li>
        <?php endforeach; ?>
    </ul>
<?php endif; ?>
<?php if ($versions) : ?>
    <h2 class="h4 mt-4">対応試験版</h2>
    <ul>
        <?php if ($standard) : ?>
            <li><?= $this->Html->link($standard['name'] . '（標準公開版）', $path . '/' . rawurlencode($standard['code'])) ?></li>
        <?php endif; ?>
        <?php foreach ($versions as $candidate) : ?>
            <?php if ($candidate['id'] !== ($standard['id'] ?? null)) : ?>
                <li><?= $this->Html->link(
                    $candidate['name'] . ($candidate['status'] === 'SUSPENDED' ? '（停止中）' : ''),
                    $path . '/' . rawurlencode($candidate['code']),
                ) ?></li>
            <?php endif; ?>
        <?php endforeach; ?>
    </ul>
<?php endif; ?>
<?php if (!$version && $related) : ?>
    <h2 class="h4 mt-4">関連資格</h2>
    <ul>
    <?php foreach ($related as $item) : ?>
        <li><?= $this->Html->link($item['name'], '/certifications/' . rawurlencode($item['code'])) ?></li>
    <?php endforeach; ?>
    </ul>
<?php endif; ?>
<?php if ($version && isset($learningProgress) && !$stopped) : ?>
    <section aria-label="学習進捗" class="mt-4">
        <?= $this->element('ui/progress', $learningProgress) ?>
    </section>
<?php endif; ?>
<?php if (!empty($materials) && !$stopped) : ?>
    <section aria-label="対応教材" class="mt-4">
        <h2 class="h4">対応教材</h2>
        <?php foreach ($materials as $material) : ?>
            <?= $this->element('ui/material', ['screenId' => $version ? 'S006' : 'S005'] + $material) ?>
        <?php endforeach; ?>
    </section>
<?php endif; ?>
