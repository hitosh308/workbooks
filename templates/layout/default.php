<?php
$items = $navigation ?? [
    ['label' => 'ホーム', 'url' => '/', 'active' => $this->getRequest()->getPath() === '/'],
    ['label' => '資格検索', 'url' => '/certifications'],
    ['label' => '復習', 'url' => '/review',
        'active' => str_starts_with($this->getRequest()->getPath(), '/review')],
    ['label' => 'マイページ', 'url' => '/mypage',
        'active' => $this->getRequest()->getPath() === '/mypage'],
];
$mainNavigationIcons = [
    '/' => 'm3 10 9-7 9 7v10a1 1 0 0 1-1 1H4a1 1 0 0 1-1-1z M9 21v-7h6v7',
    '/certifications' => 'M18 11a7 7 0 1 1-14 0 7 7 0 0 1 14 0z m-2 5 4 4',
    '/review' => 'M12 7v14 M12 7C9 4 5 3 2 4v14c4-1 7 0 10 3 3-3 6-4 10-3V4c-3-1-7 0-10 3z',
    '/mypage' => 'M16 7a4 4 0 1 1-8 0 4 4 0 0 1 8 0z M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2',
];
$guestRelease = \App\Service\Release\ReleaseMode::guest();
if (!$guestRelease) {
    $memberLogoutContext ??= $this->getRequest()->getAttribute('memberLogoutContext');
    $account = $accountNavigation ?? ['label' => 'ログイン', 'url' => \App\Controller\MemberAccessController::loginUrl(
        $this->getRequest()->getPath(),
    )];
}
?>
<?= $this->element('ui/document_start', ['bodyClass' => 'ui-standard']) ?>
<header class="ui-header">
    <div class="container ui-header-row">
        <?= $this->Html->link($this->element('ui/brand'), '/', ['class' => 'ui-brand', 'escapeTitle' => false]) ?>
        <?= $this->element('ui/navigation', [
            'label' => 'メインナビゲーション', 'class' => 'ui-main-nav d-none d-md-block',
            'items' => $items, 'icons' => $mainNavigationIcons,
        ]) ?>
        <div class="ui-header-actions d-flex align-items-center">
            <?php if (!$guestRelease && is_string($memberLogoutContext)) : ?>
                <nav aria-label="アカウント" class="d-flex align-items-center flex-wrap">
                    <?= $this->Html->link('会員設定', '/account/settings', ['class' => 'nav-link px-2 py-2']) ?>
                    <?= $this->Form->postButton('ログアウト', '/account/logout', [
                        'class' => 'btn btn-sm btn-outline-secondary',
                        'data' => ['account_context' => $memberLogoutContext],
                    ]) ?>
                </nav>
            <?php elseif (!$guestRelease) : ?>
                <?= $this->element('ui/navigation', ['label' => 'アカウント', 'items' => [$account]]) ?>
            <?php endif; ?>
            <a href="<?= h($this->Url->build('/announcements')) ?>" aria-label="お知らせ"
               <?= str_starts_with($this->getRequest()->getPath(), '/announcements') ? 'aria-current="page"' : '' ?>
               class="btn ui-header-bell d-inline-flex align-items-center justify-content-center">
                <svg class="ui-nav-icon" aria-hidden="true" focusable="false" width="22" height="22" viewBox="0 0 24 24"
                     fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round">
                    <path d="M18 8a6 6 0 0 0-12 0c0 7-3 7-3 9h18c0-2-3-2-3-9 M10 21a2 2 0 0 0 4 0"/>
                </svg>
            </a>
        </div>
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
    'label' => 'メインナビゲーション', 'class' => 'ui-main-nav ui-bottom-nav d-md-none',
    'items' => $items, 'icons' => $mainNavigationIcons,
]) ?>
<?= $this->element('ui/document_end') ?>
