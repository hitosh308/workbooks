<details class="catalog-search-choices">
    <summary class="catalog-search-summary">
        <span><?= h($label) ?></span>
        <span class="catalog-search-selection" data-search-count><?= $selected ? count($selected) . '件選択中' : 'すべて' ?></span>
    </summary>
    <?php if ($options) : ?>
        <fieldset class="catalog-search-options">
            <legend class="visually-hidden"><?= h($label) ?>（複数選択可）</legend>
            <?php if (isset($limit) && count($options) > $limit) : ?>
                <p class="small mb-1"><?= $limit ?>件まで選択できます。</p>
            <?php endif; ?>
            <?php foreach ($options as $value => $title) : ?>
                <label class="catalog-search-option">
                    <input class="form-check-input" type="checkbox" name="<?= h($name) ?>[]" value="<?= h($value) ?>"
                        <?= in_array((string)$value, $selected, true) ? 'checked' : '' ?>>
                    <?php if (isset($icons)) : ?>
                        <span class="catalog-icon bg-primary-subtle text-primary-emphasis">
                            <?= $this->element('category_icon', ['iconKey' => $icons[$value]]) ?>
                        </span>
                    <?php endif; ?>
                    <span><?= h($title) ?></span>
                </label>
            <?php endforeach; ?>
        </fieldset>
    <?php else : ?>
        <p class="catalog-search-options small mb-0">選択できる分野はありません。</p>
    <?php endif; ?>
</details>
