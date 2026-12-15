<?php
$levels = ['certification' => '資格', 'exam_version' => '試験版', 'exam_domain' => '分野'];
$statuses = ['PUBLISHED' => '公開中', 'DRAFT' => '下書き', 'SUSPENDED' => '公開停止中'];
$uses = [
    'CERTIFICATION_DETAIL' => '資格・試験版の詳細',
    'CERTIFICATION_LISTING' => '公開資格一覧',
    'CATEGORY_FILTER' => 'カテゴリでの絞り込み',
    'RELATED_CERTIFICATIONS' => '関連資格の選出',
    'CERTIFICATION_SEARCH' => '別名による資格検索',
    'EXAM_REVIEW_EVIDENCE' => '試験版の管理レビュー用根拠',
    'DOMAIN_REVIEW_EVIDENCE' => '分野の管理レビュー用根拠',
];
?>
<ul class="list-unstyled mb-2">
    <?php foreach ($levels as $key => $label) : ?>
        <?php if (isset($scope[$key . '_code'])) : ?>
            <?php $status = $scope[$key . '_status'] ?? ''; ?>
            <li><?= h($label) ?> <code><?= h($scope[$key . '_code']) ?></code>
                <?= h($scope[$key . '_name'] ?? '') ?>
                <?php if ($status !== '') : ?>
                    （<?= h($statuses[$status] ?? $status) ?>）
                <?php endif; ?>
            </li>
        <?php endif; ?>
    <?php endforeach; ?>
    <?php if (!empty($scope['uses'])) : ?>
        <li>用途 <?= h(implode('、', array_map(static fn(string $use): string => $uses[$use] ?? $use, $scope['uses']))) ?></li>
    <?php endif; ?>
</ul>
