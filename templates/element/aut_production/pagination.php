<?php if ($page > 1 || $more) : ?>
    <nav aria-label="一覧のページ" class="d-flex flex-wrap gap-3 mt-3">
        <?php if ($page > 1) : ?>
            <?= $this->Html->link('前のページ', $url(['page' => $page - 1] + $query)) ?>
        <?php endif; ?>
        <?php if ($more) : ?>
            <?= $this->Html->link('次のページ', $url(['page' => $page + 1] + $query)) ?>
        <?php endif; ?>
    </nav>
<?php endif; ?>
