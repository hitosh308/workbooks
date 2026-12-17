<?php
use App\Service\Practice\Practice;
use App\Service\Release\ReleaseMode;

$this->assign('title', 'マイページ');
$guest = $memberLogoutContext === null;
$cards = $learning['cards'] ?? [];
$resumable = $learning['resumable'] ?? [];
$latest = array_shift($resumable);
$recent = $learning['recent'] ?? [];
$hasLearning = $cards || $latest || $recent;
$bookmarked = $learning['bookmarked'] ?? 0;
$totals = [
    ['学習中の資格', count($cards), '資格'],
    ['回答済み問題', $learning['answered'] ?? 0, '問'],
    ['ブックマーク', $bookmarked, '件'],
];
$timezone = new DateTimeZone('Asia/Tokyo');
$localDate = static fn(int $timestamp): DateTimeImmutable =>
    (new DateTimeImmutable('@' . $timestamp))->setTimezone($timezone);
$exerciseUrl = static fn(array $row): string =>
    ($row['mode'] === Practice::MOCK_TEST ? '/mock-test/' : '/practice/') . rawurlencode($row['session_id']);
$cardsUrl = static function (bool $progress, bool $all): string {
    $query = http_build_query(array_filter(['sort' => $progress ? 'progress' : null, 'all' => $all ? '1' : null]));

    return '/mypage' . ($query ? '?' . $query : '') . '#learning-qualifications';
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
                <nav class="my-learning-sort" aria-label="学習中の資格の並べ替え">
                    <?php foreach ([0 => '最近の学習順', 1 => '学習進捗率順'] as $order => $label) : ?>
                        <?= $this->Html->link($label, $cardsUrl((bool)$order, $showAll), [
                            'class' => 'btn btn-sm btn-outline-primary',
                            'aria-current' => (bool)$order === $byProgress ? 'true' : null,
                        ]) ?>
                    <?php endforeach; ?>
                </nav>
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
                    $cardsUrl($byProgress, !$showAll),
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

    <section class="my-learning-section dashboard-panel" aria-labelledby="learning-account">
        <h2 class="h5" id="learning-account">ブックマークとアカウント</h2>
        <div class="my-learning-links">
            <?= $this->Html->link(
                'ブックマーク一覧' . (!$hasLearning && $bookmarked ? '（' . $bookmarked . '件）' : ''),
                '/review/bookmarks',
            ) ?>
            <?= $this->Html->link('復習メニュー', '/review') ?>
            <?php if (!$guest) : ?>
                <?php if (!$hasLearning) : ?>
                    <?= $this->Html->link('すべての学習履歴', '/mypage/history') ?>
                <?php endif; ?>
                <?= $this->Html->link('アカウント設定', '/account/settings') ?>
                <?php if (!empty($hasGuestHistory)) : ?>
                    <?= $this->Html->link('ゲストの学習履歴を引き継ぐ', '/account/history-migration') ?>
                <?php endif; ?>
            <?php elseif (!ReleaseMode::guest()) : ?>
                <?= $this->Html->link('無料会員登録・ログイン', '/account/login') ?>
            <?php endif; ?>
        </div>
        <?php if ($guest) : ?>
            <div class="small text-body-secondary my-learning-guest">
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
    </section>
</div>
