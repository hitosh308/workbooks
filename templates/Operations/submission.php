<?php
$title = $report ? '問題の誤り報告' : '収録資格リクエスト';
$this->assign('title', $title);
?>
<div class="ui-reading account-page account-panel mx-auto">
    <h1><?= h($title) ?></h1>
    <?php if (!$report) : ?><p>リクエストの受付は資格の収録を確約するものではありません。</p><?php endif; ?>
    <?php if (!empty($complete)) : ?>
    <p class="alert alert-success" role="status">受け付けました。</p>
    <?php else : ?>
    <?= $this->Form->create(null, ['url' => '/' . $kind . '/new']) ?>
    <?= $this->element('ui/practice_fields', ['fields' => $fields]) ?>
    <?php if ($report) : ?>
    <dl class="mb-3"><dt>対象資格・試験版</dt><dd><?= h($fields['certification_code']) ?> ／ <?= h($fields['exam_version_code']) ?></dd>
    <dt>対象問題</dt><dd><?= h($fields['question_code']) ?> ／ 問題版 <?= h($fields['question_version']) ?></dd></dl>
    <?= $this->Form->control('report_type', ['class' => 'form-select', 'label' => '種別', 'options' => \App\Service\Operations\MemberSubmissions::TYPES]) ?>
    <?php else : ?>
    <?= $this->Form->control('certification_name', ['class' => 'form-control', 'label' => '資格名', 'required' => true, 'maxlength' => 255]) ?>
    <?php endif; ?>
    <?= $this->Form->control('description', ['label' => $report ? '内容（その他の場合は必須）' : '補足（任意）',
        'aria-describedby' => 'description-limit', 'class' => 'form-control', 'type' => 'textarea', 'maxlength' => 1000]) ?>
    <p id="description-limit" class="small text-body-secondary">1,000文字以内で入力してください。</p>
    <?= $this->Form->button('送信する', ['class' => 'btn btn-primary']) ?>
    <?= $this->Form->end() ?>
    <?php endif; ?>
    <?= $this->Html->link($returnTo ? '解説に戻る' : ($report ? '問題に戻る' : '資格一覧に戻る'),
        $returnTo ?? ($report ? '/questions/' . rawurlencode($fields['question_code']) : '/certifications')) ?>
</div>
