<?php if ($categories) : ?>
<nav aria-label="カテゴリ" class="my-4">
    <h2>分野から資格を探す</h2>
    <ul class="catalog-categories list-unstyled">
        <?php foreach ($categories as $category) :
            $name = $category['name'];
            [$symbol, $tone] = match (true) {
                (bool)preg_match('/IT|情報|AI/iu', $name) => ['▣', 'info'],
                (bool)preg_match('/会計|金融|簿記/u', $name) => ['¥', 'warning'],
                (bool)preg_match('/法律|不動産/u', $name) => ['⚖', 'primary'],
                (bool)preg_match('/語学|国際/u', $name) => ['A', 'success'],
                (bool)preg_match('/医療|福祉/u', $name) => ['✚', 'danger'],
                default => ['⋯', 'secondary'],
            };
            ?>
            <li>
                <a href="<?= h($this->Url->build('/categories/' . rawurlencode($category['code']))) ?>">
                    <span class="catalog-icon bg-<?= $tone ?>-subtle text-<?= $tone ?>-emphasis" aria-hidden="true"><?= h($symbol) ?></span>
                    <span><?= h($name) ?></span><span class="ms-auto" aria-hidden="true">›</span>
                </a>
            </li>
        <?php endforeach; ?>
    </ul>
</nav>
<?php endif; ?>
