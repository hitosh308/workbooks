<?php
use App\Service\Practice\Practice;

$this->assign('title', 'マイページ');
if ($showBookmarks) {
    $this->Html->script('practice-bookmark', ['block' => true, 'defer' => true]);
}
$guest = $memberLogoutContext === null;
$cards = $learning['cards'] ?? [];
$resumable = $learning['resumable'] ?? [];
$latest = array_shift($resumable);
$recent = $learning['recent'] ?? [];
$hasLearning = $cards || $latest || $recent;
$bookmarks = $learning['bookmarks'] ?? ['page' => 1, 'pages' => 1, 'items' => []];
$bookmarkPage = $showBookmarks ? $bookmarks['page'] : $requestedBookmarkPage;
$sort = $byProgress ? 'progress' : '';
$selection = array_filter(['sort' => $sort, 'all' => $showAll ? '1' : null]);
$totals = [
    ['学習中の資格', count($cards), '資格'],
    ['回答済み問題', $learning['answered'] ?? 0, '問'],
    ['ブックマーク', $learning['bookmarked'] ?? 0, '件'],
];
$timezone = new DateTimeZone('Asia/Tokyo');
$localDate = static fn(int $timestamp): DateTimeImmutable =>
    (new DateTimeImmutable('@' . $timestamp))->setTimezone($timezone);
$exerciseUrl = static fn(array $row): string =>
    ($row['mode'] === Practice::MOCK_TEST ? '/mock-test/' : '/practice/') . rawurlencode($row['session_id']);
$dashboardUrl = static function (array $state, int $page, ?string $section = null): string {
    $query = http_build_query($state + ($page > 1 ? ['bookmark_page' => $page] : []));

    return '/mypage' . ($query ? '?' . $query : '') . ($section === null ? '' : '#' . $section);
};
?>
<div class="learning-dashboard my-learning">
    <?= $this->element('ui/heading', ['title' => 'マイページ', 'level' => 1]) ?>
    <?php if (!empty($learningNotice)) : ?>
        <?= $this->element('ui/message', ['message' => $learningNotice]) ?>
    <?php endif; ?>

    <nav class="mb-3" aria-label="マイページの表示" data-mypage-tabs>
        <ul class="nav nav-tabs flex-wrap">
            <?php foreach ([0 => '学習記録', 1 => 'ブックマーク一覧'] as $tab => $label) : ?>
                <?php $selected = $showBookmarks === (bool)$tab; ?>
                <li class="nav-item">
                    <?= $this->Html->link($label, $dashboardUrl(
                        $selection + ($tab ? ['tab' => 'bookmarks'] : []),
                        $bookmarkPage,
                    ), [
                        'class' => 'nav-link' . ($selected ? ' active' : ''),
                        'aria-current' => $selected ? 'page' : null,
                    ]) ?>
                </li>
            <?php endforeach; ?>
        </ul>
    </nav>
    <?php if ($showBookmarks) : ?>
        <?= $this->element('practice/dashboard_bookmarks', compact(
            'bookmarks', 'bookmarkPage', 'selection', 'dashboardUrl',
        )) ?>
    <?php else : ?>
        <?= $this->element('practice/dashboard_learning', compact(
            'guest', 'cards', 'resumable', 'latest', 'recent', 'hasLearning', 'totals', 'localDate', 'exerciseUrl',
            'sort', 'bookmarkPage', 'dashboardUrl',
        )) ?>
    <?php endif; ?>

    <?php if (!$guest) : ?>
        <section class="my-learning-section dashboard-panel" aria-labelledby="learning-account">
            <h2 class="h5" id="learning-account">アカウント</h2>
            <div class="my-learning-links">
                <?php if (!$showBookmarks && !$hasLearning) : ?>
                    <?= $this->Html->link('すべての学習履歴', '/mypage/history') ?>
                <?php endif; ?>
                <?= $this->Html->link('アカウント設定', '/account/settings') ?>
                <?php if (!empty($hasGuestHistory)) : ?>
                    <?= $this->Html->link('ゲストの学習履歴を引き継ぐ', '/account/history-migration') ?>
                <?php endif; ?>
            </div>
        </section>
    <?php else : ?>
        <div class="my-learning-section small text-body-secondary" data-mypage-guest-retention>
            <p class="mb-1">
                <?php if (isset($learning['expires_at'])) : ?>
                    ゲスト履歴の保存期限 <?= h($localDate($learning['expires_at'])->format('Y/m/d H:i')) ?>（JST）
                <?php else : ?>
                    ゲストの学習記録は利用開始から7日間、または最後の学習操作から24時間の早い方まで保存されます。
                <?php endif; ?>
            </p>
            <p class="mb-0">保存上限は回答500件、ブックマーク100件です。
                <?php if (!empty($learning['retained_answers'])) : ?>
                    <span>保持中の演習の回答 <?= h($learning['retained_answers']) ?> 件</span>
                <?php endif; ?>
            </p>
        </div>
    <?php endif; ?>
</div>
