<div role="status" class="ui-loading"<?= ($hidden ?? false) ? ' hidden' : '' ?>>
    <span class="spinner-border spinner-border-sm text-primary" aria-hidden="true"></span>
    <?= h($label ?? '処理中です') ?>
</div>
