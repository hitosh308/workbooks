<nav class="d-flex flex-wrap gap-2 mb-4" aria-label="開発プレビュー切り替え">
    <?php foreach (['standard' => '利用者', 'exercise' => '演習', 'admin' => '管理', 'components' => 'UI部品'] as $key => $label) : ?>
        <?= $this->Html->link($label, ['_name' => 'ui-preview', 'screen' => $key], [
            'class' => 'btn btn-outline-secondary',
            'aria-current' => $this->getRequest()->getParam('screen') === $key ? 'page' : null,
        ]) ?>
    <?php endforeach; ?>
</nav>
