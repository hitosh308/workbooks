<?php if ($items) : ?>
<nav aria-label="パンくずリスト">
    <ol class="breadcrumb">
        <?php foreach ($items as $item) : ?>
            <?php if (isset($item['url'])) : ?>
                <li class="breadcrumb-item"><?= $this->Html->link($item['label'], $item['url']) ?></li>
            <?php else : ?>
                <li class="breadcrumb-item active" aria-current="page"><?= h($item['label']) ?></li>
            <?php endif; ?>
        <?php endforeach; ?>
    </ol>
</nav>
<?php endif; ?>
