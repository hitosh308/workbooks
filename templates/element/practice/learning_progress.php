<?php if ($total === 0) : ?>
    <p class="mb-1">学習進捗率 <strong>未測定</strong>（演習可能な問題がありません）</p>
<?php else : ?>
    <?= $this->element('ui/progress', [
        'completed' => $completed, 'total' => $total, 'label' => '学習進捗率',
    ]) ?>
<?php endif; ?>
