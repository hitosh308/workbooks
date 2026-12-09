<?php if ($totalPages > 1) : ?>
<nav aria-label="<?= h($label ?? 'ページ切り替え') ?>" class="d-flex flex-wrap align-items-center gap-2">
    <?php if ($page > 1 && isset($previousUrl)) : ?>
        <?= $this->element('ui/button', ['label' => '前へ', 'variant' => 'secondary', 'url' => $previousUrl]) ?>
    <?php endif; ?>
    <span aria-current="page"><?= h($page) ?> / <?= h($totalPages) ?>ページ</span>
    <?php if ($page < $totalPages && isset($nextUrl)) : ?>
        <?= $this->element('ui/button', ['label' => '次へ', 'variant' => 'secondary', 'url' => $nextUrl]) ?>
    <?php endif; ?>
</nav>
<?php endif; ?>
