<h1>試験版管理</h1>
<p><a href="/admin/exam-versions">試験版一覧へ戻る</a></p>
<div class="d-flex flex-wrap align-items-center gap-2 mb-2 text-break">
    <span><?= h($qualification['name']) ?></span>
    <code><?= h($qualification['code']) ?></code>
    <?= $this->element('admin_status', ['status' => $qualification['status']]) ?>
</div>
<h2 class="text-break"><?= h($edition['name']) ?></h2>
<div class="d-flex flex-wrap align-items-center gap-2 mb-3 text-break">
    <code><?= h($edition['code']) ?></code>
    <?= $this->element('admin_status', ['status' => $edition['status']]) ?>
</div>
<?php if ($reference) : ?>
    <p><a href="<?= h($examUrl . '&tab=scope') ?>">出題範囲の管理タブへ戻る</a></p>
<?php else : ?>
    <?= $this->element('admin_exam_tabs', compact('examUrl', 'examTab')) ?>
<?php endif; ?>
