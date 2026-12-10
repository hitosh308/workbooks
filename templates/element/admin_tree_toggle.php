<button type="submit" id="<?= h($toggleId) ?>" name="expanded" value="<?= h($value) ?>"
    class="admin-tree-toggle" aria-expanded="<?= $open ? 'true' : 'false' ?>" aria-controls="<?= h($panelId) ?>">
    <span class="admin-tree-arrow" aria-hidden="true"></span>
    <span class="admin-tree-icon admin-tree-folder" aria-hidden="true"></span>
    <span class="admin-tree-identity">
        <strong><?= h($certification['name']) ?></strong>
        <span class="small text-body-secondary"><?= h($certification['code']) ?></span>
    </span>
    <span class="admin-tree-meta">
        <?= $this->element('admin_status', ['status' => $certification['status']]) ?>
        <span><?= h($countLabel) ?></span>
    </span>
</button>
