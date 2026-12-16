<?php if ($categories) : ?>
<nav aria-label="カテゴリ" class="my-4">
    <h2>分野から資格を探す</h2>
    <ul class="catalog-categories list-unstyled">
        <?php foreach ($categories as $category) : ?>
            <li>
                <a href="<?= h($this->Url->build('/categories/' . rawurlencode($category['code']))) ?>">
                    <span class="catalog-icon bg-primary-subtle text-primary-emphasis">
                        <?= $this->element('category_icon', ['iconKey' => $category['icon_key']]) ?>
                    </span>
                    <span><?= h($category['name']) ?></span><span class="ms-auto" aria-hidden="true">›</span>
                </a>
            </li>
        <?php endforeach; ?>
    </ul>
</nav>
<?php endif; ?>
