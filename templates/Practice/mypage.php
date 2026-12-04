<?php
$this->assign('title', 'マイページ');
$guest = $memberLogoutContext === null;
$history = $learning['history'] ?? [];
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
<?= $this->element('ui/heading', ['title' => 'マイページ', 'level' => 1]) ?>
<p><?= $guest ? 'ゲストの学習記録' : '会員の学習記録' ?></p>
<?php if (!empty($learningNotice)) : ?>
    <?= $this->element('ui/message', ['message' => $learningNotice]) ?>
<?php endif; ?>
<?php if ($guest) : ?>
    <p>保持中の演習の回答 <?= h(array_sum(array_column($history, 'answered_count'))) ?> 件</p>
    <?php if (isset($learning['expires_at'])) : ?>
        <p>ゲスト履歴の保存期限 <?= h((new \DateTimeImmutable('@' . $learning['expires_at']))
            ->setTimezone(new \DateTimeZone('Asia/Tokyo'))->format('Y/m/d H:i')) ?>（日本時間）</p>
    <?php endif; ?>
    <p><?= $this->Html->link('無料会員登録・ログイン', '/account/login') ?></p>
<?php else : ?>
    <p><?= $this->Html->link('学習履歴', '/mypage/history') ?></p>
    <?php if (!empty($hasGuestHistory)) : ?>
        <p><?= $this->Html->link('ゲストの学習履歴を引き継ぐ', '/account/history-migration') ?></p>
    <?php endif; ?>
<?php endif; ?>
<?php if (!$history) : ?>
    <p>表示できる学習記録はありません。</p>
    <p><?= $this->Html->link('資格を探す', '/certifications') ?></p>
<?php endif; ?>
<?php if (!empty($learning['sessions'])) : ?>
    <section class="my-4">
        <h2 class="h4">演習を続ける</h2>
        <ul>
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
    <section class="my-4">
        <h2 class="h4">最近利用した資格・試験版</h2>
        <ul>
        <?php foreach ($versions as $exams) : ?>
            <?php foreach ($exams as $exam) : ?>
                <li class="mb-3">
                    <div><?= $this->Html->link(
                        $exam['certification'] . ' ／ ' . $exam['exam'],
                        '/certifications/' . rawurlencode($exam['certification_code']) . '/'
                            . rawurlencode($exam['exam_code']),
                    ) ?></div>
                    <div>ブックマークから出題可能 <?= h($learning['bookmarks'][$exam['exam_id']] ?? 0) ?> 問</div>
                    <?= $this->Html->link('復習メニュー', '/review?' . http_build_query([
                        'certification_code' => $exam['certification_code'], 'exam_version_code' => $exam['exam_code'],
                    ]), ['class' => 'btn btn-outline-primary my-1']) ?>
                </li>
            <?php endforeach; ?>
        <?php endforeach; ?>
        </ul>
    </section>
<?php endif; ?>
<?php if ($results) : ?>
    <section class="my-4">
        <h2 class="h4">最近の演習結果</h2>
        <ul>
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
<p><?= $this->Html->link('ブックマーク一覧', '/review/bookmarks') ?></p>
