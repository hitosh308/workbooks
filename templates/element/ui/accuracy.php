<dl class="mb-0">
    <dt><?= h($label ?? '正答率') ?></dt>
    <dd class="fs-4 fw-semibold mb-0"><?= $percent === null ? '未測定' : h($percent) . '%' ?></dd>
</dl>
