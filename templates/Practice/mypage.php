<?php
use App\Service\Practice\Practice;

$this->assign('title', 'マイページ');
$guest = $memberLogoutContext === null;
$cards = $learning['cards'] ?? [];
$resumable = $learning['resumable'] ?? [];
$latest = array_shift($resumable);
$recent = $learning['recent'] ?? [];
$hasLearning = $cards || $latest || $recent;
$bookmarks = $learning['bookmarks'] ?? ['page' => 1, 'pages' => 1, 'items' => []];
$bookmarkPage = $bookmarks['page'];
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
$dashboardUrl = static function (array $state, int $page, string $section): string {
    $query = http_build_query($state + ($page > 1 ? ['bookmark_page' => $page] : []));

    return '/mypage' . ($query ? '?' . $query : '') . '#' . $section;
};
?>
<div class="learning-dashboard my-learning">
    <?= $this->element('ui/heading', ['title' => 'マイページ', 'level' => 1]) ?>
    <?php if (!empty($learningNotice)) : ?>
        <?= $this->element('ui/message', ['message' => $learningNotice]) ?>
    <?php endif; ?>

    <?php if ($hasLearning) : ?>
        <section class="my-learning-section" aria-labelledby="learning-summary">
            <h2 class="h4" id="learning-summary">学習全体</h2>
            <dl class="my-learning-totals">
                <?php foreach ($totals as [$label, $count, $unit]) : ?>
                    <div>
                        <dt><?= h($label) ?></dt>
                        <dd><strong><?= h(number_format($count)) ?></strong> <span><?= h($unit) ?></span></dd>
                    </div>
                <?php endforeach; ?>
            </dl>
            <p class="small text-body-secondary mb-0">回答済み問題は、学習した公開試験版ごとの有効回答がある問題の合計です。
                同じ問題に複数の試験版で回答した場合は、版ごとに数えます。</p>
        </section>
    <?php else : ?>
        <section class="dashboard-panel">
            <h2 class="h4">資格を探して学習を始める</h2>
            <p>表示できる学習記録はありません。</p>
            <?= $this->Html->link('資格を探す', '/certifications', ['class' => 'btn btn-primary']) ?>
        </section>
    <?php endif; ?>

    <?php if ($latest) : ?>
        <section class="my-learning-section" aria-labelledby="learning-resume">
            <h2 class="h4" id="learning-resume">演習を続ける</h2>
            <div class="dashboard-panel my-learning-resume">
                <div class="my-learning-resume-row">
                    <div>
                        <h3 class="h5 mb-1"><?= h($latest['certification']) ?></h3>
                        <p class="small text-body-secondary mb-2">
                            <?= h(Practice::MODE_LABELS[$latest['mode']] ?? $latest['mode']) ?>
                            ／ <?= h($latest['exam']) ?>
                        </p>
                        <?= $this->element('ui/progress', [
                            'completed' => $latest['answered_count'],
                            'total' => $latest['question_count'] - $latest['excluded_count'],
                            'label' => '演習の回答状況',
                        ]) ?>
                    </div>
                    <?= $this->Html->link('続きから解く', $exerciseUrl($latest), ['class' => 'btn btn-primary']) ?>
                </div>
                <?php if ($resumable) : ?>
                    <details class="my-learning-other">
                        <summary>ほかの再開できる演習（<?= h(count($resumable)) ?>件）</summary>
                        <ul class="dashboard-list mb-0 mt-1">
                            <?php foreach ($resumable as $row) : ?>
                                <li class="my-learning-resume-row">
                                    <div>
                                        <strong><?= h($row['certification']) ?></strong>
                                        <div class="small text-body-secondary mb-1">
                                            <?= h(Practice::MODE_LABELS[$row['mode']] ?? $row['mode']) ?> ／ <?= h($row['exam']) ?>
                                        </div>
                                        <?= $this->element('ui/progress', [
                                            'completed' => $row['answered_count'],
                                            'total' => $row['question_count'] - $row['excluded_count'],
                                            'label' => '演習の回答状況',
                                        ]) ?>
                                    </div>
                                    <?= $this->Html->link('続きから解く', $exerciseUrl($row), ['class' => 'btn btn-outline-primary']) ?>
                                </li>
                            <?php endforeach; ?>
                        </ul>
                    </details>
                <?php endif; ?>
            </div>
        </section>
    <?php endif; ?>

    <?php if ($cards) : ?>
        <section class="my-learning-section" aria-labelledby="learning-qualifications">
            <div class="my-learning-heading">
                <h2 class="h4 mb-0" id="learning-qualifications" tabindex="-1">学習中の資格</h2>
                <?= $this->Form->create(null, [
                    'type' => 'get', 'url' => '/mypage#learning-qualifications', 'class' => 'my-learning-sort',
                ]) ?>
                <?php if ($showAll) : ?>
                    <?= $this->Form->hidden('all', ['value' => '1']) ?>
                <?php endif; ?>
                <?php if ($bookmarkPage > 1) : ?>
                    <?= $this->Form->hidden('bookmark_page', ['value' => $bookmarkPage]) ?>
                <?php endif; ?>
                <?= $this->Ui->field('sort', '並び替え', 'select', [
                    'value' => $sort, 'data-submit-on-change' => true,
                    'options' => ['' => '最近の学習順', 'progress' => '学習進捗率順'],
                ]) ?>
                <?= $this->Form->button('並び替えを適用', ['class' => 'btn btn-outline-primary']) ?>
                <?= $this->Form->end() ?>
            </div>
            <div class="my-learning-cards<?= $showAll ? ' my-learning-cards-all' : '' ?>">
                <?php foreach ($showAll ? $cards : array_slice($cards, 0, 3) as $index => $card) : ?>
                    <?= $this->element('practice/dashboard_certification', [
                        'card' => $card, 'expanded' => $index === 0, 'guest' => $guest, 'localDate' => $localDate,
                    ]) ?>
                <?php endforeach; ?>
            </div>
            <?php if (count($cards) > 3) : ?>
                <p class="mt-3 mb-0"><?= $this->Html->link(
                    $showAll ? '上位3資格を表示' : '全件表示（' . count($cards) . '資格）',
                    $dashboardUrl(
                        array_filter(['sort' => $sort, 'all' => $showAll ? null : '1']),
                        $bookmarkPage,
                        'learning-qualifications',
                    ),
                    ['class' => 'btn btn-outline-primary'],
                ) ?></p>
            <?php endif; ?>
        </section>
    <?php endif; ?>

    <?php if ($recent || (!$guest && $hasLearning)) : ?>
        <section class="my-learning-section" aria-labelledby="learning-history">
            <h2 class="h4" id="learning-history">最近の学習履歴</h2>
            <?php if ($recent) : ?>
                <ul class="dashboard-panel dashboard-list my-learning-history">
                    <?php foreach ($recent as $row) :
                        $date = $localDate($row['ended_at'] ?? $row['started_at']);
                        $accuracy = $row['accuracy'] === null ? '未測定' : round($row['accuracy'], 1) . '%';
                        ?>
                        <li>
                            <div>
                                <time class="small text-body-secondary" datetime="<?= h($date->format(DATE_ATOM)) ?>">
                                    <?= h($date->format('Y/m/d H:i')) ?>（JST）
                                </time>
                                <div><strong><?= h($row['certification']) ?></strong></div>
                                <div class="small text-body-secondary">
                                    <?= h(Practice::MODE_LABELS[$row['mode']] ?? $row['mode']) ?> ／ <?= h($row['exam']) ?>
                                    ／ <?= $row['status'] === 'TERMINATED' ? '途中終了' : '完了' ?>
                                </div>
                            </div>
                            <div class="small my-learning-history-score">
                                <span>回答 <?= h($row['answered_count']) ?> 件</span>
                                <span>正答率 <strong><?= h($accuracy) ?></strong></span>
                            </div>
                            <?= $this->Html->link('演習結果へ', $exerciseUrl($row) . '/result', ['class' => 'btn btn-outline-primary']) ?>
                        </li>
                    <?php endforeach; ?>
                </ul>
            <?php else : ?>
                <p class="small text-body-secondary">完了または途中終了した演習がここに表示されます。</p>
            <?php endif; ?>
            <?php if (!$guest) : ?>
                <?= $this->Html->link('すべての学習履歴', '/mypage/history', ['class' => 'btn btn-outline-primary']) ?>
            <?php endif; ?>
        </section>
    <?php endif; ?>

    <section class="my-learning-section dashboard-panel" aria-labelledby="learning-bookmarks">
        <h2 class="h4" id="learning-bookmarks" tabindex="-1">ブックマーク一覧</h2>
        <?php if (!$bookmarks['items']) : ?>
            <p class="mb-0">ブックマークした問題はありません。</p>
        <?php else : ?>
            <table class="table my-learning-bookmarks align-top">
                <thead>
                    <tr><th scope="col">資格名</th><th scope="col">問題</th></tr>
                </thead>
                <tbody>
                    <?php foreach ($bookmarks['items'] as $item) : ?>
                        <tr>
                            <td><?= h($item['certification']) ?></td>
                            <td>
                                <?php if ($item['prompt'] === null) : ?>
                                    <p class="mb-2 text-body-secondary">公開停止・利用不可</p>
                                <?php else : ?>
                                    <p class="mb-2"><?= $this->Html->link(
                                        $item['prompt'],
                                        '/questions/' . rawurlencode($item['code']),
                                    ) ?></p>
                                <?php endif; ?>
                                <?= $this->element('ui/practice_post', [
                                    'url' => '/learning-bookmarks/' . rawurlencode($item['code']),
                                    'operationKind' => 'remove', 'operationTarget' => $item['code'],
                                    'bookmarkBase' => $item['bookmark_base'],
                                    'label' => 'ブックマーク解除', 'variant' => 'secondary', 'buttonClass' => 'btn-sm',
                                    'fields' => $selection + [
                                        'actor' => $actor, 'return_to' => 'mypage', 'enabled' => 0,
                                        'bookmark_page' => $bookmarkPage,
                                    ],
                                ]) ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
            <?= $this->element('ui/pagination', [
                'page' => $bookmarkPage, 'totalPages' => $bookmarks['pages'],
                'label' => 'ブックマーク一覧のページ',
                'previousUrl' => $dashboardUrl($selection, $bookmarkPage - 1, 'learning-bookmarks'),
                'nextUrl' => $dashboardUrl($selection, $bookmarkPage + 1, 'learning-bookmarks'),
            ]) ?>
        <?php endif; ?>
    </section>

    <?php if (!$guest) : ?>
        <section class="my-learning-section dashboard-panel" aria-labelledby="learning-account">
            <h2 class="h5" id="learning-account">アカウント</h2>
            <div class="my-learning-links">
                <?php if (!$hasLearning) : ?>
                    <?= $this->Html->link('すべての学習履歴', '/mypage/history') ?>
                <?php endif; ?>
                <?= $this->Html->link('アカウント設定', '/account/settings') ?>
                <?php if (!empty($hasGuestHistory)) : ?>
                    <?= $this->Html->link('ゲストの学習履歴を引き継ぐ', '/account/history-migration') ?>
                <?php endif; ?>
            </div>
        </section>
    <?php else : ?>
        <div class="my-learning-section small text-body-secondary">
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
