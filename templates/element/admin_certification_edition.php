<div class="d-flex flex-wrap align-items-center gap-2 mb-3 text-break">
    <strong>対象試験版</strong>
    <span><?= h($edition['name']) ?></span>
    <code><?= h($edition['code']) ?></code>
    <?= $this->element('admin_status', ['status' => $edition['status']]) ?>
</div>
