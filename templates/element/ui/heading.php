<?php
$level = $level ?? 1;
$tag = $level === 1 ? 'h1' : 'h2';
if ($level === 1) {
    $this->assign('title', $title);
}
?>
<div class="mb-3">
    <<?= $tag ?>><?= h($title) ?></<?= $tag ?>>
    <?php if (!empty($description)) : ?>
        <p class="text-body-secondary mb-0"><?= h($description) ?></p>
    <?php endif; ?>
</div>
