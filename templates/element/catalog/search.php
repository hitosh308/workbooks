<?= $this->Form->create(null, ['type' => 'get', 'url' => '/certifications/search',
    'role' => 'search', 'class' => 'catalog-search']) ?>
<?= $this->Ui->field('q', '資格名・略称・別名', 'search', [
    'value' => $keyword, 'maxlength' => 255, 'placeholder' => 'キーワードを入力',
]) ?>
<?php if (!empty($advanced)) : ?>
    <?= $this->element('catalog/search_choices', [
        'name' => 'category', 'label' => '分野', 'options' => array_column($categories, 'name', 'code'),
        'selected' => $categoryCodes, 'icons' => array_column($categories, 'icon_key', 'code'),
        'limit' => $categorySelectionLimit,
    ]) ?>
    <?= $this->element('catalog/search_choices', [
        'name' => 'qualification', 'label' => '資格区分', 'options' => $qualificationOptions, 'selected' => $qualifications,
    ]) ?>
    <?= $this->element('catalog/search_choices', [
        'name' => 'difficulty', 'label' => '難易度', 'options' => $difficultyOptions, 'selected' => $difficulties,
    ]) ?>
    <div class="catalog-search-actions">
        <?= $this->element('ui/button', ['label' => '検索', 'submit' => true]) ?>
        <?= $this->element('ui/button', [
            'label' => 'クリア', 'variant' => 'secondary', 'url' => '/certifications/search',
        ]) ?>
    </div>
<?php else : ?>
    <?= $this->Ui->field('category', '分野', 'select', ['empty' => 'すべて',
        'value' => $categoryCode, 'options' => array_column($categories, 'name', 'code')]) ?>
    <?= $this->element('ui/button', ['label' => '検索', 'submit' => true]) ?>
<?php endif; ?>
<?= $this->Form->end() ?>
