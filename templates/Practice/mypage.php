<?php
$this->assign('title', 'マイページ');
$guest = $memberLogoutContext === null;
$history = $learning['history'] ?? [];
$statistics = $learning['statistics'] ?? [];
$versions = [];
$results = [];
foreach ($history as $result) {
    $versions[$result['certification_code']][$result['exam_code']] ??= $result;
    if (in_array($result['status'], ['COMPLETED', 'TERMINATED'], true)) {
        $results[] = $result;
    }
}
usort($results, static fn(array $a, array $b): int =>
    [$b['ended_at'], $b['session_id']] <=> [$a['ended_at'], $a['session_id']]);
?>
<div class="learning-dashboard">
    <?= $this->element('ui/heading', ['title' => 'マイページ', 'level' => 1]) ?>
    <section class="dashboard-panel">
        <h2 class="h5"><?= $guest ? 'ゲストの学習記録' : '会員の学習記録' ?></h2>
        <?php if (!empty($learningNotice)) : ?>
            <?= $this->element('ui/message', ['message' => $learningNotice]) ?>
        <?php endif; ?>
        <?php if ($guest) : ?>
            <p>保持中の演習の回答 <?= h($learning['retained_answers'] ?? 0) ?> 件</p>
            <?php if (isset($learning['expires_at'])) : ?>
                <p>ゲスト履歴の保存期限 <?= h((new \DateTimeImmutable('@' . $learning['expires_at']))
                    ->setTimezone(new \DateTimeZone('Asia/Tokyo'))->format('Y/m/d H:i')) ?>（日本時間）</p>
            <?php else : ?>
                <p>保存期限は利用開始から7日間、または最後の学習操作から24時間の早い方です。</p>
            <?php endif; ?>
            <p>ゲストの保存上限は回答500件、ブックマーク100件です。</p>
            <?php if (!\App\Service\Release\ReleaseMode::guest()) : ?>
            <p><?= $this->Html->link('無料会員登録・ログイン', '/account/login') ?></p>
            <?php endif; ?>
        <?php else : ?>
            <p class="d-flex flex-wrap gap-3">
                <?= $this->Html->link('学習履歴', '/mypage/history') ?>
                <?= $this->Html->link('アカウント設定', '/account/settings') ?>
            </p>
            <?php if (!empty($hasGuestHistory)) : ?>
                <p><?= $this->Html->link('ゲストの学習履歴を引き継ぐ', '/account/history-migration') ?></p>
            <?php endif; ?>
        <?php endif; ?>
    </section>
    <div class="dashboard-actions">
        <?php if (!$statistics) : ?>
            <?= $this->element('ui/button', ['label' => '復習メニュー', 'url' => '/review', 'variant' => 'secondary']) ?>
        <?php endif; ?>
        <?= $this->element('ui/button', ['label' => 'ブックマーク一覧', 'url' => '/review/bookmarks', 'variant' => 'secondary']) ?>
    </div>
    <?php if (!$history) : ?>
        <div class="dashboard-panel">
            <p>表示できる学習記録はありません。</p>
            <p><?= $this->Html->link('資格を探す', '/certifications', ['class' => 'btn btn-primary']) ?></p>
        </div>
    <?php endif; ?>
    <?php if (!empty($learning['sessions'])) : ?>
        <section class="dashboard-panel">
            <h2 class="h4">演習を続ける</h2>
            <ul class="dashboard-list">
            <?php foreach ($learning['sessions'] as $session) : ?>
                <li class="mb-2">
                    <div><?= h($session['certification']) ?> ／ <?= h($session['exam']) ?>
                        <?= $session['mode'] === 'MOCK_TEST' ? ' ／ 実力テスト' : '' ?></div>
                    <?= $this->Html->link(
                        $session['status'] === 'PAUSED' ? '再開画面へ' : '続きから',
                        ($session['mode'] === 'MOCK_TEST' ? '/mock-test/' : '/practice/') . rawurlencode($session['id']),
                        ['class' => 'btn btn-outline-primary my-1'],
                    ) ?>
                </li>
            <?php endforeach; ?>
            </ul>
        </section>
    <?php endif; ?>
    <?php if ($versions) : ?>
        <section class="dashboard-panel">
            <h2 class="h4">最近利用した資格・試験版</h2>
            <ul class="dashboard-list">
            <?php foreach ($versions as $exams) : ?>
                <?php foreach ($exams as $exam) : ?>
                    <li class="mb-3">
                        <div><?= $this->Html->link(
                            $exam['certification'] . ' ／ ' . $exam['exam'],
                            '/certifications/' . rawurlencode($exam['certification_code']) . '/'
                                . rawurlencode($exam['exam_code']),
                        ) ?></div>
                    </li>
                <?php endforeach; ?>
            <?php endforeach; ?>
            </ul>
        </section>
    <?php endif; ?>
    <?php if ($statistics) : ?>
        <section class="dashboard-panel">
            <h2 class="h4">試験版別の学習状況</h2>
            <div class="row g-3">
                <?php foreach ($statistics as $exam) :
                    $examPath = rawurlencode($exam['certification_code']) . '/' . rawurlencode($exam['exam_code']);
                    $reviewQuery = http_build_query([
                        'certification_code' => $exam['certification_code'], 'exam_version_code' => $exam['exam_code'],
                    ]);
                    ?>
                    <div class="col-12 col-md-6 flex-grow-1">
                        <section class="card p-3 h-100">
                            <h3 class="h5 text-break"><?= h($exam['certification'] . ' ／ ' . $exam['exam']) ?></h3>
                            <p>累計回答数 <?= h($exam['answers']) ?> 件</p>
                            <?= $this->element('practice/learning_progress', $exam['progress']) ?>
                            <ul class="dashboard-list my-3">
                                <li>不正解復習 <?= h($exam['review']['incorrect']) ?> 問</li>
                                <li>未回答復習 <?= h($exam['review']['unanswered']) ?> 問</li>
                                <li>ブックマークから出題可能 <?= h($exam['review']['bookmarked']) ?> 問</li>
                            </ul>
                            <div class="d-flex flex-wrap gap-2">
                                <?php if (!$guest) : ?>
                                    <?= $this->Html->link('詳細学習状況', '/mypage/statistics/' . $examPath, [
                                        'class' => 'btn btn-outline-primary',
                                    ]) ?>
                                <?php endif; ?>
                                <?= $this->Html->link('復習メニュー', '/review?' . $reviewQuery, [
                                    'class' => 'btn btn-outline-primary',
                                ]) ?>
                            </div>
                        </section>
                    </div>
                <?php endforeach; ?>
            </div>
        </section>
    <?php endif; ?>
    <?php if ($results) : ?>
        <section class="dashboard-panel">
            <h2 class="h4">最近の演習結果</h2>
            <ul class="dashboard-list">
            <?php foreach (array_slice($results, 0, 5) as $result) : ?>
                <li class="mb-3">
                    <div><?= h($result['certification']) ?> ／ <?= h($result['exam']) ?>
                        <?= $result['mode'] === 'MOCK_TEST' ? ' ／ 実力テスト' : '' ?></div>
                    <div><?= $result['status'] === 'TERMINATED' ? '途中終了' : '完了' ?>　
                        回答 <?= h($result['answered_count']) ?> 件、正解 <?= h($result['correct_count']) ?> 件</div>
                    <?php $resultPrefix = $result['mode'] === 'MOCK_TEST' ? '/mock-test/' : '/practice/'; ?>
                    <?= $this->Html->link('演習結果へ', $resultPrefix . rawurlencode($result['session_id']) . '/result', [
                        'class' => 'btn btn-outline-primary my-1',
                    ]) ?>
                </li>
            <?php endforeach; ?>
            </ul>
        </section>
    <?php endif; ?>
</div>
