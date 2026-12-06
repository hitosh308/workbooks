<?= $this->Form->create(null, ['type' => 'get', 'url' => '/certifications/search',
    'role' => 'search', 'class' => 'catalog-search']) ?>
<?= $this->Ui->field('q', '資格名・略称・別名', 'search', [
    'value' => $keyword, 'maxlength' => 255, 'placeholder' => 'キーワードを入力',
]) ?>
<?= $this->Ui->field('category', 'カテゴリ', 'select', ['empty' => 'すべて',
    'value' => $categoryCode, 'options' => array_column($categories, 'name', 'code')]) ?>
<?= $this->element('ui/button', ['label' => '検索', 'submit' => true]) ?>
<?= $this->Form->end() ?>
