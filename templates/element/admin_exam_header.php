<h1>試験版管理</h1>
<p><a href="/admin/exam-versions">試験版一覧へ戻る</a></p>
<p class="mb-2">
    <?= h($certification['name']) ?> · <?= h($certification['code']) ?>
    <?= $this->element('admin_status', ['status' => $certification['status']]) ?>
</p>
<h2><?= h($examVersion['name']) ?></h2>
<div class="d-flex flex-wrap align-items-center gap-2 mb-3">
    <span class="text-body-secondary"><?= h($examVersion['code']) ?></span>
    <?= $this->element('admin_status', ['status' => $examVersion['status']]) ?>
    <?= $this->element('admin_exam_scope_link', compact('certification', 'examVersion', 'reference')) ?>
</div>
<?php if (!$reference) : ?>
    <?= $this->element('admin_exam_tabs', compact('certification', 'examVersion', 'activeTab')) ?>
<?php endif; ?>
