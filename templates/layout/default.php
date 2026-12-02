<?php
$serviceName = (string)\Cake\Core\Configure::read('App.serviceName', '資格試験問題集');
$items = $navigation ?? [
    ['label' => 'ホーム', 'url' => '/', 'active' => $this->getRequest()->getPath() === '/'],
    ['label' => '資格検索'],
    ['label' => '復習'],
    ['label' => 'マイページ'],
];
$account = $accountNavigation ?? ['label' => 'ログイン', 'url' => '/account/login'];
?>
<?= $this->element('ui/document_start', ['bodyClass' => 'ui-standard']) ?>
<header class="ui-header">
    <div class="container ui-header-row">
        <?= $this->Html->link($serviceName, '/', ['class' => 'ui-brand']) ?>
        <?= $this->element('ui/navigation', [
            'label' => 'メインナビゲーション', 'class' => 'd-none d-md-block', 'items' => $items,
        ]) ?>
        <?= $this->element('ui/navigation', ['label' => 'アカウント', 'items' => [$account]]) ?>
    </div>
</header>
<main id="main-content" class="container ui-main py-4 py-md-5" tabindex="-1">
    <?= $this->element('ui/breadcrumbs', ['items' => $breadcrumbs ?? []]) ?>
    <?= $this->Flash->render() ?>
    <?= $this->fetch('content') ?>
</main>
<footer class="ui-footer">
    <div class="container py-3 small"><?= h($serviceName) ?></div>
</footer>
<?= $this->element('ui/navigation', [
    'label' => 'メインナビゲーション', 'class' => 'ui-bottom-nav d-md-none', 'items' => $items,
]) ?>
<?= $this->element('ui/document_end') ?>
