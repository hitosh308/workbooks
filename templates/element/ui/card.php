<article class="card h-100">
    <div class="card-body p-3 p-md-4">
        <h3 class="h5 card-title"><?= h($title) ?></h3>
        <?php if (!empty($description)) : ?>
            <p class="card-text"><?= h($description) ?></p>
        <?php endif; ?>
        <?php if (isset($url, $linkLabel)) : ?>
            <?= $this->element('ui/button', ['label' => $linkLabel, 'url' => $url, 'variant' => 'secondary']) ?>
        <?php endif; ?>
    </div>
</article>
