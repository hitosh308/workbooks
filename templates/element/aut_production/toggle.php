<?= $this->Form->create(null, ['url' => $path . '/' . $operation, 'id' => $id,
    'class' => 'd-flex flex-wrap align-items-end gap-2 mb-2']) ?>
<?= $this->Form->hidden('expected', ['value' => (int)$enabled]) ?>
<?php if ($profile !== null) : ?>
    <?= $this->Form->hidden('profile', ['value' => $profile]) ?>
<?php endif; ?>
<?php if ($enabled) : ?>
    <button class="btn btn-outline-danger" type="submit"><?= h($button) ?></button>
<?php else : ?>
    <?= $this->element('admin_reauth_button', [
        'label' => $button, 'target' => $target, 'options' => ['class' => 'btn btn-outline-primary'],
    ]) ?>
<?php endif; ?>
<?= $this->Form->end() ?>
