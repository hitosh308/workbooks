<?php
$percent = $total > 0 ? (int)round(min(1, max(0, $completed / $total)) * 100) : 0;
?>
<div class="d-flex flex-wrap justify-content-between gap-1 small mb-1">
    <span><?= h($label) ?></span><span><?= h($completed) ?> / <?= h($total) ?>問（<?= $percent ?>%）</span>
</div>
<progress class="ui-progress" max="100" value="<?= $percent ?>" aria-label="<?= h($label) ?>"><?= $percent ?>%</progress>
