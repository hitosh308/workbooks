<?php
use App\Service\Operations\AdminOperations;
$title = $members ? '会員管理' : '誤り報告管理';
$this->assign('title', $title);
$path = '/admin/' . $section;
?>
<h1><?= h($title) ?></h1>
<?php if ($members) : ?>
<?= $this->Form->create(null, ['url' => $path . '/search']) ?>
<?= $this->Form->control('q', ['label' => '会員ID・メール検索', 'value' => $q]) ?>
<?= $this->Form->control('status', ['label' => '会員状態', 'value' => $state,
    'options' => ['' => 'すべて', 'ACTIVE' => '利用中', 'SUSPENDED' => '利用停止']]) ?>
<?= $this->Form->button('検索') ?><?= $this->Form->end() ?>
<?php endif; ?>
<ul><?php foreach ($rows as $item) : ?>
<li><?= $this->Html->link('詳細 ' . $item['id'], $path . '?id=' . $item['id']) ?>
<?= h($members ? $item['email'] : '問題版ID ' . $item['question_version_id'] . ' ／ ' . AdminOperations::PRIORITIES[$item['priority']]) ?>
／ <?= h($members ? $item['status'] : AdminOperations::STATES[$item['status']]) ?></li>
<?php endforeach; ?></ul>
<?php if (!$rows) : ?><p>該当するデータはありません。</p><?php endif; ?>
<?php foreach (['前へ' => $page - 1, '次へ' => $page + 1] as $label => $next) : ?>
<?php if ($next > 0 && ($next < $page || $more)) : ?>
<?php if ($members) : ?>
<?= $this->Form->postButton($label, $path . '/search', ['data' => ['page' => $next, 'q' => $q, 'status' => $state]]) ?>
<?php else : ?>
<?= $this->Html->link($label, $path . '?' . http_build_query(['page' => $next, 'question' => $question])) ?>
<?php endif; ?>
<?php endif; endforeach; ?>
<?= $this->Html->link('ダッシュボードに戻る', '/admin') ?>
