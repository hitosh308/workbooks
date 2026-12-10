<button type="submit" id="<?= h($toggleId) ?>" name="<?= h($parameter ?? 'expanded') ?>" value="<?= h($value) ?>"
    <?php if (isset($formId, $action)) : ?>
        form="<?= h($formId) ?>" formaction="<?= h($action) ?>"
    <?php endif; ?>
    class="admin-tree-toggle" aria-expanded="<?= $open ? 'true' : 'false' ?>" aria-controls="<?= h($panelId) ?>">
    <span class="admin-tree-arrow" aria-hidden="true"></span>
    <span class="admin-tree-icon admin-tree-folder" aria-hidden="true"></span>
    <span class="admin-tree-identity">
        <strong><?= h($folder['name']) ?></strong>
        <?php if (isset($folder['code'])) : ?>
            <span class="small text-body-secondary"><?= h($folder['code']) ?></span>
        <?php endif; ?>
    </span>
    <span class="admin-tree-meta">
        <?php if (isset($folder['status'])) : ?>
            <?= $this->element('admin_status', ['status' => $folder['status']]) ?>
        <?php endif; ?>
        <span><?= h($countLabel) ?></span>
    </span>
</button>
