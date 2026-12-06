<nav class="d-flex gap-3 flex-wrap mb-3" aria-label="管理メニュー">
<?php
use App\Service\Admin\ContentCatalog; foreach (ContentCatalog::SCREENS + ['quality' => '品質・公開管理', 'imports' => 'コンテンツ一括登録', 'accounts' => '管理者アカウント管理'] as $path => $label) : ?>
    <?= $this->Html->link($label, '/admin/' . $path) ?>
<?php endforeach; ?>
</nav>
