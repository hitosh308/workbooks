<?php
use App\Service\Admin\ContentCatalog;

$links = ['' => 'ダッシュボード'] + ContentCatalog::SCREENS + [
    'aut-production' => '自動作問管理',
    'categories' => '分野管理',
    'announcements' => 'お知らせ管理',
    'question-reports' => '誤り報告管理',
    'members' => '会員管理', 'accounts' => '管理者アカウント管理',
];
if (\App\Service\Release\ReleaseMode::guest()) {
    unset($links['question-reports'], $links['members']);
}
$path = $this->getRequest()->getPath();
$certificationPage = str_starts_with($path, '/admin/catalog/')
    || $path === '/admin/exam-versions/actions/detach-material'
    || ($path === '/admin/exam-versions' && $this->getRequest()->getQuery('panel') === 'materials');
if ($certificationPage) {
    $links['categories'] = '分野管理';
}
$questionPage = preg_match('~^/admin/(imports|quality)(/|$)~', $path) === 1;
$items = [];
foreach ($links as $key => $label) {
    $url = $key === '' ? '/admin' : '/admin/' . $key;
    $items[] = [
        'url' => $url, 'label' => $label,
        'active' => $certificationPage ? $key === 'certifications'
            : ($path === $url || ($key === 'questions' && $questionPage)
                || ($key !== '' && str_starts_with($path, $url . '/'))),
    ];
}
$this->set('adminNavigation', $items);
