<?php
use App\Service\Account\AnalyticsConsent;
use App\Service\Account\AnalyticsEvents;

if (AnalyticsEvents::stream() === '') {
    return;
}
$request = $this->getRequest();
$screen = match ($request->getParam('controller')) {
    'Catalog' => match ($request->getParam('action')) {
        'home' => 'home', 'index' => 'catalog', 'search' => 'search', 'category' => 'category',
        'detail' => 'detail', 'version' => 'version', default => null,
    },
    'Practice' => match ($request->getParam('action')) {
        'result' => 'result', 'individual' => 'individual', 'mypage' => 'mypage', 'review' => 'review',
        default => 'practice',
    },
    'Information' => 'information',
    'MemberAccess' => $request->getParam('action') === 'settings' ? 'account' : null,
    default => null,
};
if ($screen !== null) {
    echo $this->Html->script('analytics', ['defer' => true, 'data-screen' => $screen,
        'data-consented' => AnalyticsConsent::read($request) === true ? '1' : '0',
        'data-certification' => $certification['code'] ?? '', 'data-edition' => $version['code'] ?? $standard['code'] ?? '']);
}
