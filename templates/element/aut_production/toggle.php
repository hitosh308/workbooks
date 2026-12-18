<?= $this->Form->create(null, ['url' => $path . '/' . $operation, 'id' => $id,
    'class' => 'd-flex flex-wrap align-items-end gap-2 mb-2']) ?>
<?= $this->Form->hidden('expected', ['value' => (int)$enabled]) ?>
<?php if ($profile !== null) : ?>
    <?= $this->Form->hidden('profile', ['value' => $profile]) ?>
<?php endif; ?>
<?php if (!$enabled) : ?>
    <div><?= $this->element('aut_production/password', ['id' => $id . '-current']) ?></div>
<?php endif; ?>
<button class="btn <?= $enabled ? 'btn-outline-danger' : 'btn-outline-primary' ?>" type="submit"><?= h($button) ?></button>
<?= $this->Form->end() ?>
