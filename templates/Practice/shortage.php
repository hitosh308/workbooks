<?php $this->assign('title', '出題数の確認'); ?>
<div class="ui-reading card mx-auto p-3 p-md-4 align-items-start gap-2">
    <h1 class="h3">出題数の確認</h1>
    <p>指定の<?= h($input['question_count']) ?>問に対し、出題可能な問題は<?= h($available) ?>問です。</p>
    <?php if ($available > 0) : ?>
        <?= $this->element('ui/practice_post', [
            'url' => '/learning', 'fields' => ['confirmed_count' => $available, 'actor' => $actor]
                + array_intersect_key($input, array_flip([
                    'operation_id', 'operation_context', 'certification_code', 'exam_version_code', 'mode',
                    'domain_codes', 'question_count', 'quick', 'order', 'shuffle_choices', 'question_code',
                    'repeat_from', 'exclude_from', 'standard_review',
                ])),
            'label' => $available . '問で開始',
        ]) ?>
    <?php endif; ?>
    <?php $setup = $input['mode'] === 'MOCK_TEST' ? '/mock-test/setup' : '/practice/setup'; ?>
    <?= $this->Html->link('演習設定に戻る', $setup . '?' . http_build_query([
        'certification_code' => $input['certification_code'], 'exam_version_code' => $input['exam_version_code'],
        'mode' => $input['mode'], 'standard_review' => $input['standard_review'] ?? null,
    ])) ?>
</div>
