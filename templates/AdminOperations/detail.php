<?php
use App\Service\Operations\AdminOperations;
use App\Service\Operations\MemberSubmissions;
$title = $members ? '会員詳細' : '誤り報告詳細';
$this->assign('title', $title);
$path = '/admin/' . $section;
?>
<?= $this->element('admin_content_navigation') ?>
<h1><?= h($title) ?></h1>
<p>ID <?= h($row['id']) ?></p>
<?php if ($members) : ?>
<p><?= h($row['email']) ?> ／ <?= $this->element('admin_status', ['status' => $row['status']]) ?></p>
<?php else : ?>
<p><?= h($row['code']) ?> ／ 問題版 <?= h($row['version_no']) ?> ／ <?= h(MemberSubmissions::TYPES[$row['report_type']]) ?></p>
<dl><dt>対応状態</dt><dd><?= h(AdminOperations::STATES[$row['status']]) ?></dd>
<dt>報告内容</dt><dd><?= nl2br(h($row['description'] ?? '')) ?></dd></dl>
<p>対応理由　<?= nl2br(h($row['resolution'] ?? '')) ?></p>
<?= $this->Html->link('同じ問題の報告一覧', '/admin/question-reports?question=' . $row['question']) ?>
<?= $this->Html->link('問題の修正・停止', '/admin/questions?' . http_build_query(['id' => $row['question'], 'cert' => $row['cert']])) ?>
<?php endif; ?>
<h2><?= $members ? '会員状態の操作' : '対応状態の変更' ?></h2>
<?= $this->Form->create(null, ['url' => "$path/" . $row['id']]) ?>
<?= $this->element('ui/practice_fields', ['fields' => ['operation_id' => $uuid, 'revision' => $row['revision'], 'context' => $context]]) ?>
<?php if ($members) : ?>
<?= $this->Ui->adminControl('action', ['label' => '操作', 'options' => AdminOperations::ACTIONS, 'requiredBadge' => true]) ?>
<?php else : ?>
<?= $this->Ui->adminControl('priority', ['label' => '優先度', 'options' => AdminOperations::PRIORITIES,
    'value' => $row['priority'], 'requiredBadge' => true]) ?>
<?= $this->Ui->adminControl('status', ['label' => '対応状態', 'options' => AdminOperations::STATES,
    'value' => $row['status'], 'requiredBadge' => true]) ?>
<?php endif; ?>
<?= $this->element('admin_reauth_reason', ['options' => ['label' => '理由', 'type' => 'textarea', 'maxlength' => 1000]]) ?>
<?= $this->element('admin_reauth_button', [
    'label' => '確定する',
    'target' => $members ? $row['email'] . '（ID ' . $row['id'] . '）' : $row['code'] . '（誤り報告 #' . $row['id'] . '）',
    'options' => ['class' => $members ? 'btn btn-outline-danger' : 'btn btn-primary',
        'data-reauth-action-field' => $members ? 'action' : null,
        'data-reauth-confirm' => $members ? null : '対応状態を変更',
        'data-reauth-action' => $members ? null : '対応状態の変更'],
]) ?>
<?= $this->Form->end() ?>
<?= $this->Html->link('一覧に戻る', $path) ?>
