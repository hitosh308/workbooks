<?php
$this->assign('title', '問題管理');
$scope = $scope ?? null;
$scopeQuery = $scope?->query() ?? [];
$listState = $listState ?? [];
$historyActive = $historyActive ?? false;
$showScopeCodes = $showScopeCodes ?? true;
?>
<?= $this->element('admin_content_navigation') ?>
<h1>問題管理</h1>
<nav aria-label="問題の管理項目" class="mb-3">
    <ul class="nav nav-tabs flex-wrap">
        <?php foreach ([
            'questions' => '問題一覧', 'imports' => '一括登録', 'quality' => '品質・公開管理', 'history' => '履歴・証跡',
        ] as $key => $label) :
            $query = match ($key) {
                'questions' => $listState,
                'quality' => $tab === $key && !$historyActive ? ($qualityQuery ?? $scopeQuery) : $scopeQuery,
                'history' => $scopeQuery + ['panel' => 'history'],
                default => $scopeQuery,
            };
            $active = $historyActive ? $key === 'history' : $tab === $key;
            $url = '/admin/' . ($key === 'history' ? 'quality' : $key)
                . ($query === [] ? '' : '?' . http_build_query($query));
            ?>
            <li class="nav-item">
                <a class="nav-link<?= $active ? ' active' : '' ?>"
                    <?= $active ? 'aria-current="page"' : '' ?>
                    href="<?= h($url) ?>"><?= h($label) ?></a>
            </li>
        <?php endforeach; ?>
    </ul>
</nav>
<?php if ($scope !== null && $tab !== 'questions') : ?>
    <div class="border rounded p-3 mb-3 text-break">
        <p class="mb-2">
            <strong>対象資格</strong> <?= h($scope->certificationName) ?>
            <?php if ($showScopeCodes) : ?><code><?= h($scope->certificationCode) ?></code><?php endif; ?>
            <?php if ($scope->exam !== null) : ?>
                <br><strong>対象試験版</strong> <?= h($scope->examName) ?>
                <?php if ($showScopeCodes) : ?><code><?= h($scope->examCode) ?></code><?php endif; ?>
            <?php endif; ?>
        </p>
        <?php $remaining = $tab === 'quality' ? array_diff_key($qualityQuery ?? [], $scopeQuery)
            : ($historyActive ? ['panel' => 'history'] : []); ?>
        <?= $this->Html->link(
            '対象指定を解除',
            '/admin/' . $tab . ($remaining === [] ? '' : '?' . http_build_query($remaining)),
        ) ?>
    </div>
<?php endif; ?>
