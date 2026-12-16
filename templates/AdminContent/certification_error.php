<?php $this->assign('title', '資格管理'); ?>
<?= $this->element('admin_content_navigation', ['useFieldLabel' => true]) ?>
<h1>資格を保存できませんでした</h1>
<p class="alert alert-danger" role="alert"><?= h($message) ?></p>
<p><?= $this->Html->link('入力画面を開き直す', $path) ?></p>
<p><a href="/admin/certifications">資格一覧に戻る</a></p>
