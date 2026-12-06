<?php if (!empty($materials)) : ?>
<section class="mt-4" aria-label="対応教材">
    <h2 class="h4">対応教材</h2>
    <?php foreach ($materials as $book) : ?>
        <?= $this->element('ui/material', ['screenId' => $placement, 'book' => $book,
            'name' => $book['title'], 'description' => $book['description'],
            'certification' => $book['certification'], 'version' => $book['version']]) ?>
    <?php endforeach; ?>
</section>
<?php endif; ?>
