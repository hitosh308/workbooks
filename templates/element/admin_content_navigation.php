<?php
use App\Service\Admin\ContentCatalog;

$links ??= ContentCatalog::SCREENS + [
    'quality' => '品質・公開管理', 'imports' => 'コンテンツ一括登録', 'accounts' => '管理者アカウント管理',
];
$path = $this->getRequest()->getPath();
$items = [];
foreach ($links as $key => $label) {
    $url = $key === '' ? '/admin' : '/admin/' . $key;
    $items[] = [
        'url' => $url, 'label' => $label,
        'active' => $path === $url || ($key !== '' && str_starts_with($path, $url . '/')),
    ];
}
$this->set('adminNavigation', $items);
