<?php
$serviceName = (string)\Cake\Core\Configure::read('App.serviceName', 'シカクモ');
$items = $navigation ?? [
    ['label' => 'ホーム', 'url' => '/', 'active' => $this->getRequest()->getPath() === '/'],
    ['label' => '資格検索'],
    ['label' => '復習', 'url' => '/review',
        'active' => str_starts_with($this->getRequest()->getPath(), '/review')],
    ['label' => 'マイページ', 'url' => '/mypage',
        'active' => $this->getRequest()->getPath() === '/mypage'],
];
$memberLogoutContext ??= $this->getRequest()->getAttribute('memberLogoutContext');
$account = $accountNavigation ?? ['label' => 'ログイン', 'url' => \App\Controller\MemberAccessController::loginUrl(
    $this->getRequest()->getPath(),
)];
?>
<?= $this->element('ui/document_start', ['bodyClass' => 'ui-standard']) ?>
<header class="ui-header">
    <div class="container ui-header-row">
        <?= $this->Html->link($serviceName, '/', ['class' => 'ui-brand']) ?>
        <?= $this->element('ui/navigation', [
            'label' => 'メインナビゲーション', 'class' => 'd-none d-md-block', 'items' => $items,
        ]) ?>
        <?php if (is_string($memberLogoutContext)) : ?>
            <nav aria-label="アカウント" class="d-flex align-items-center flex-wrap">
                <?= $this->Html->link('会員設定', '/account/settings', ['class' => 'nav-link px-2 py-2']) ?>
                <?= $this->Form->postButton('ログアウト', '/account/logout', [
                    'class' => 'btn btn-sm btn-outline-secondary',
                    'data' => ['account_context' => $memberLogoutContext],
                ]) ?>
            </nav>
        <?php else : ?>
            <?= $this->element('ui/navigation', ['label' => 'アカウント', 'items' => [$account]]) ?>
        <?php endif; ?>
    </div>
</header>
<main id="main-content" class="container ui-main py-4 py-md-5" tabindex="-1">
    <?= $this->element('ui/breadcrumbs', ['items' => $breadcrumbs ?? []]) ?>
    <?= $this->Flash->render() ?>
    <?= $this->fetch('content') ?>
</main>
<footer class="ui-footer">
    <div class="container py-3 small">
        <nav aria-label="サイト情報" class="d-flex flex-wrap gap-3">
            <?php foreach (\App\Controller\InformationController::PAGES as $page => $label) : ?>
                <?= $this->Html->link($label, '/' . $page) ?>
            <?php endforeach; ?>
        </nav>
    </div>
</footer>
<?= $this->element('ui/navigation', [
    'label' => 'メインナビゲーション', 'class' => 'ui-bottom-nav d-md-none', 'items' => $items,
]) ?>
<?= $this->element('ui/document_end') ?>
