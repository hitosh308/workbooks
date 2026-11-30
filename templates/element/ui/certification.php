<article class="card h-100">
    <div class="card-body p-3 p-md-4">
        <h3 class="h5 card-title"><?= h($name) ?></h3>
        <p class="text-body-secondary mb-3">
            <?= h($version) ?> <span class="ms-2">収録 <?= h($questionCount) ?>問</span>
        </p>
        <?php if (isset($url)) : ?>
            <?= $this->element('ui/button', ['label' => $linkLabel ?? '資格の詳細を見る', 'url' => $url, 'variant' => 'secondary']) ?>
        <?php endif; ?>
    </div>
</article>
