<?php
$title = $report ? '問題の誤り報告' : '収録資格リクエスト';
$this->assign('title', $title);
?>
<h1><?= h($title) ?></h1>
<?php if (!$report) : ?><p>リクエストの受付は資格の収録を確約するものではありません。</p><?php endif; ?>
<?php if (!empty($complete)) : ?>
<p role="status">受け付けました。</p>
<?php else : ?>
<?= $this->Form->create(null, ['url' => '/' . $kind . '/new']) ?>
<?= $this->element('ui/practice_fields', ['fields' => $fields]) ?>
<?php if ($report) : ?>
<p><?= h($fields['question_code']) ?> ／ 問題版 <?= h($fields['question_version']) ?></p>
<?= $this->Form->control('report_type', ['label' => '種別', 'options' => \App\Service\Operations\MemberSubmissions::TYPES]) ?>
<?php else : ?>
<?= $this->Form->control('certification_name', ['label' => '資格名', 'required' => true, 'maxlength' => 255]) ?>
<?php endif; ?>
<?= $this->Form->control('description', ['label' => $report ? '内容（その他の場合は必須）' : '補足（任意）',
    'type' => 'textarea', 'maxlength' => 1000]) ?>
<?= $this->Form->button('送信する') ?>
<?= $this->Form->end() ?>
<?php endif; ?>
<?= $this->Html->link($returnTo ? '解説に戻る' : ($report ? '問題に戻る' : '資格一覧に戻る'),
    $returnTo ?? ($report ? '/questions/' . rawurlencode($fields['question_code']) : '/certifications')) ?>
