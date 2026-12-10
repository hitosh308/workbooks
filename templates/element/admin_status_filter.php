<?php
$this->Html->script('admin-status-filter', ['block' => true, 'defer' => true]);
?>
<details class="admin-status-filter" id="<?= h($id) ?>" data-admin-status-filter>
    <summary class="btn btn-outline-secondary">
        <?= h($label) ?> <span data-status-summary><?= $statuses === [] ? 'すべて' : count($statuses) . '件選択' ?></span>
    </summary>
    <fieldset class="admin-status-filter-options">
        <legend class="visually-hidden"><?= h($legend) ?></legend>
        <div class="d-flex flex-wrap gap-2" data-status-actions hidden>
            <button type="button" class="btn btn-outline-secondary btn-sm" data-status-all>すべて選択</button>
            <button type="button" class="btn btn-outline-secondary btn-sm" data-status-clear>絞り込み解除</button>
        </div>
        <?php foreach ($options as $status) : ?>
        <label class="admin-status-filter-option">
            <input type="checkbox" name="status[]" value="<?= h($status) ?>" class="form-check-input"
                <?= $statuses === [] || in_array($status, $statuses, true) ? 'checked' : '' ?>>
            <?= $this->element('admin_status', ['status' => $status]) ?>
        </label>
        <?php endforeach; ?>
    </fieldset>
</details>
