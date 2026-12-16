<?php
use App\Service\Admin\ContentCatalog;

$links = ['' => 'ダッシュボード'] + ContentCatalog::SCREENS + [
    'categories' => !empty($useFieldLabel) ? '分野管理' : 'カテゴリ管理',
    'imports' => 'コンテンツ一括登録', 'catalog/integrated-imports' => '資格情報の一括登録',
    'catalog/imports' => '表示情報の一括登録', 'quality' => '品質・公開管理', 'question-reports' => '誤り報告管理',
    'members' => '会員管理', 'accounts' => '管理者アカウント管理',
];
if (\App\Service\Release\ReleaseMode::guest()) {
    unset($links['question-reports'], $links['members']);
}
$path = $this->getRequest()->getPath();
$items = [];
foreach ($links as $key => $label) {
    $url = $key === '' ? '/admin' : '/admin/' . $key;
    $items[] = [
        'url' => $url, 'label' => $label,
        'active' => $path === $url || ($key !== '' && str_starts_with($path, $url . '/'))
            || ($key === 'exam-versions' && preg_match('~^/admin/catalog/[0-9]+/[1-9][0-9]*/(?:metrics|schedule|materials|images)$~', $path))
            || ($key === 'certifications' && preg_match('~^/admin/catalog/[0-9]+/0/profile$~', $path))
            || ($key === 'catalog/imports' && str_starts_with($path, '/admin/catalog/drafts')),
    ];
}
$this->set('adminNavigation', $items);
