<?php $this->assign('title', '実力テスト結果'); ?>
<div class="learning-dashboard">
    <h1>実力テスト結果</h1>
    <p class="dashboard-context"><?= h($session['certification']) ?> ／ <?= h($session['exam']) ?></p>
    <?php if ($session['reason'] === 'PUBLICATION_STOPPED') : ?>
        <p>対象の公開が停止されたためテストを終了しました。</p>
    <?php endif; ?>
    <?php if (isset($session['test_result'])) : ?>
        <p>提出日時 <?= h((new DateTimeImmutable('@' . $session['test_result']['submitted_at']))
            ->setTimezone(new DateTimeZone('Asia/Tokyo'))->format('Y年n月j日 H:i')) ?></p>
        <?= $this->element('practice/result_summary', [
            'result' => $result,
            'labels' => ['question_count' => '出題', 'denominator' => '有効出題', 'excluded_count' => '停止除外',
                'correct_count' => '正解', 'incorrect_count' => '不正解', 'unanswered_count' => '未回答'],
        ]) ?>
        <?= $this->element('material/result', ['screenId' => 'S014'] + compact('materials', 'materialImageBase')) ?>
        <section class="dashboard-panel">
            <h2>分野別成績</h2>
            <p>複数の分野に属する問題は各分野に含まれます。</p>
            <ul class="dashboard-list">
                <?php foreach ($result['domains'] as $domain) : ?>
                    <li>
                        <strong><?= h($domainNames[$domain['domain_code']] ?? $domain['domain_code']) ?></strong>
                        <div>正答率 <?= $domain['accuracy'] === null ? '未測定' : h(round($domain['accuracy'], 1)) . '%' ?></div>
                        <?php if ($domain['accuracy'] !== null) : ?>
                            <progress class="ui-progress" aria-label="分野の正答率" max="100"
                                value="<?= h(round($domain['accuracy'], 1)) ?>"></progress>
                        <?php endif; ?>
                        <div class="small">有効出題 <?= h($domain['question_count'] - $domain['excluded_count']) ?>問 ／
                            回答 <?= h($domain['answered_count']) ?>問 ／ 正解 <?= h($domain['correct_count']) ?>問</div>
                    </li>
                <?php endforeach; ?>
            </ul>
        </section>
        <h2>問題別の結果</h2>
        <ol class="dashboard-questions">
            <?php foreach ($session['slots'] as $position => $slot) : ?>
                <li>
                    <?php if ($slot['excluded']) : ?>
                        <?= h($position) ?>問目 閲覧できません
                    <?php else : ?>
                        <?php $correct = $session['answers'][$position]['correct'] ?? null; ?>
                        <?= $this->Html->link(
                            $position . '問目 ' . match ($correct) { true => '正解', false => '不正解', null => '未回答' },
                            '/mock-test/' . $session['id'] . '/explanation/' . $position,
                        ) ?>
                    <?php endif; ?>
                </li>
            <?php endforeach; ?>
        </ol>
    <?php elseif ($session['reason'] === 'PUBLICATION_STOPPED') : ?>
        <p>正答率 未測定</p>
    <?php else : ?>
        <p>提出されなかったため成績はありません。</p>
    <?php endif; ?>
    <div class="dashboard-actions">
        <?= $this->Html->link('実力テスト設定', '/mock-test/setup?' . http_build_query([
            'certification_code' => $session['certification_code'], 'exam_version_code' => $session['exam_code'],
        ]), ['class' => 'btn btn-outline-primary']) ?>

        <?= $this->Html->link('復習メニュー', '/review?' . http_build_query([
            'certification_code' => $session['certification_code'], 'exam_version_code' => $session['exam_code'],
        ]), ['class' => 'btn btn-outline-primary']) ?>
    </div>
</div>
