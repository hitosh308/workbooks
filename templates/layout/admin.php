<?php
$items = $adminNavigation ?? array_map(static fn ($label) => ['label' => $label], [
    'ダッシュボード', '資格管理', '試験版管理', '問題管理',
    '誤り報告管理', '会員管理', '管理者アカウント管理',
]);
$showSidebar = empty($adminAuthentication) || !empty($adminNavigation);
$this->Html->script('admin-required-badges', ['block' => true, 'defer' => true]);
?>
<?= $this->element('ui/document_start', ['bodyClass' => isset($adminAuthentication) ? 'ui-admin admin-workspace' : 'ui-admin']) ?>
<header class="ui-admin-header">
    <div class="container-fluid px-3 px-lg-4 ui-header-row">
        <?php if (!empty($adminNavigation)) : ?>
        <a href="<?= h($this->Url->build('/admin')) ?>"
           class="d-flex flex-wrap align-items-center gap-2 text-reset text-decoration-none">
            <?= $this->element('ui/brand') ?>
            <strong>管理コンソール</strong>
        </a>
        <?php else : ?>
        <div class="d-flex flex-wrap align-items-center gap-2">
            <?= $this->element('ui/brand') ?>
            <strong>管理コンソール</strong>
        </div>
        <?php endif; ?>
        <?php if (!empty($administratorLabel)) : ?>
            <span class="small"><?= h($administratorLabel) ?></span>
        <?php endif; ?>
    </div>
</header>
<div class="<?= $showSidebar ? 'ui-admin-grid' : 'container text-break admin-entry' ?>">
    <?php if ($showSidebar) : ?>
    <aside class="ui-sidebar">
        <details class="d-lg-none">
            <summary>管理メニュー</summary>
            <?= $this->element('ui/navigation', ['label' => '管理メニュー', 'items' => $items]) ?>
        </details>
        <?= $this->element('ui/navigation', [
            'label' => '管理メニュー', 'items' => $items, 'class' => 'd-none d-lg-block',
        ]) ?>
    </aside>
    <?php endif; ?>
    <main id="main-content" class="p-3 p-lg-4" tabindex="-1">
        <?= empty($adminAuthentication) ? $this->Flash->render() : '' ?>
        <div class="<?= isset($adminAuthentication) ? 'admin-sheet' : '' ?>">
            <?= $this->fetch('content') ?>
        </div>
    </main>
</div>
<?php if ($this->fetch('adminReauth')) : ?>
    <?= $this->element('admin_reauth_dialog') ?>
    <?php $this->Html->script('admin-reauth', ['block' => true, 'defer' => true]); ?>
<?php endif; ?>
<?= $this->element('ui/document_end') ?>
