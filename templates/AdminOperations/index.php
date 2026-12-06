<?php
use App\Service\Operations\AdminOperations;
$title = $members ? '会員管理' : '誤り報告管理';
$this->assign('title', $title);
$path = '/admin/' . $section;
?>
<?= $this->element('admin_content_navigation', ['links' => ['' => 'ダッシュボード', $section => $members ? '会員管理' : '誤り報告管理']]) ?>
<h1><?= h($title) ?></h1>
<?php if ($members) : ?>
<?= $this->Form->create(null, ['class' => 'admin-filter', 'url' => $path . '/search']) ?>
<?= $this->Form->control('q', ['label' => '会員ID・メール検索', 'value' => $q]) ?>
<?= $this->Form->control('status', ['label' => '会員状態', 'value' => $state,
    'options' => ['' => 'すべて', 'ACTIVE' => '利用中', 'SUSPENDED' => '利用停止']]) ?>
<?= $this->Form->button('検索', ['class' => 'btn btn-primary']) ?><?= $this->Form->end() ?>
<?php endif; ?>
<?php if ($rows) : ?>
<div class="table-responsive" role="region" aria-label="<?= h($title) ?>の一覧" tabindex="0">
    <table class="table align-middle">
        <thead><tr><th scope="col">ID</th><th scope="col"><?= $members ? 'メールアドレス' : '対象・優先度' ?></th><th scope="col">状態</th></tr></thead>
        <tbody>
        <?php foreach ($rows as $item) : ?>
            <tr>
                <th scope="row"><?= $this->Html->link('詳細 ' . $item['id'], $path . '?id=' . $item['id']) ?></th>
                <td><?= h($members ? $item['email'] : '問題版ID ' . $item['question_version_id'] . ' ／ ' . AdminOperations::PRIORITIES[$item['priority']]) ?></td>
                <td><?= $members ? $this->element('admin_status', ['status' => $item['status']]) : h(AdminOperations::STATES[$item['status']]) ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
</div>
<?php endif; ?>
<?php if (!$rows) : ?><p>該当するデータはありません。</p><?php endif; ?>
<nav class="admin-pages" aria-label="検索結果ページ">
<?php foreach (['前へ' => $page - 1, '次へ' => $page + 1] as $label => $next) : ?>
<?php if ($next > 0 && ($next < $page || $more)) : ?>
<?php if ($members) : ?>
<?= $this->Form->postButton($label, $path . '/search', ['data' => ['page' => $next, 'q' => $q, 'status' => $state]]) ?>
<?php else : ?>
<?= $this->Html->link($label, $path . '?' . http_build_query(['page' => $next, 'question' => $question])) ?>
<?php endif; ?>
<?php endif; endforeach; ?>
</nav>
<?= $this->Html->link('ダッシュボードに戻る', '/admin') ?>
