<?php $this->assign('title', '実力テスト結果'); ?>
<h1>実力テスト結果</h1>
<p><?= h($session['certification']) ?> ／ <?= h($session['exam']) ?></p>
<?php if ($session['reason'] === 'PUBLICATION_STOPPED') : ?>
    <p>対象の公開が停止されたためテストを終了しました。</p>
<?php endif; ?>
<?php if (isset($session['test_result'])) : ?>
    <p>提出日時 <?= h((new DateTimeImmutable('@' . $session['test_result']['submitted_at']))
        ->setTimezone(new DateTimeZone('Asia/Tokyo'))->format('Y年n月j日 H:i')) ?></p>
    <dl>
        <dt>正答率</dt>
        <dd><?= $result['accuracy'] === null ? '未測定' : h(round($result['accuracy'], 1)) . '%' ?></dd>
        <?php foreach (['question_count' => '出題', 'denominator' => '有効出題', 'excluded_count' => '停止除外',
            'correct_count' => '正解', 'incorrect_count' => '不正解', 'unanswered_count' => '未回答'] as $key => $label) : ?>
            <dt><?= h($label) ?></dt><dd><?= h($result[$key]) ?>問</dd>
        <?php endforeach; ?>
    </dl>
    <h2>分野別成績</h2>
    <p>複数の分野に属する問題は各分野に含まれます。</p>
    <div class="table-responsive">
    <table class="table">
        <thead>
        <tr><th scope="col">分野</th><th scope="col">有効出題</th><th scope="col">回答</th>
            <th scope="col">正解</th><th scope="col">正答率</th></tr>
        </thead>
        <tbody>
        <?php foreach ($result['domains'] as $domain) : ?>
            <tr>
                <th scope="row"><?= h($domainNames[$domain['domain_code']] ?? $domain['domain_code']) ?></th>
                <td><?= h($domain['question_count'] - $domain['excluded_count']) ?></td>
                <td><?= h($domain['answered_count']) ?></td><td><?= h($domain['correct_count']) ?></td>
                <td><?= $domain['accuracy'] === null ? '未測定' : h(round($domain['accuracy'], 1)) . '%' ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    </div>
    <h2>問題別の結果</h2>
    <ol>
    <?php foreach ($session['slots'] as $position => $slot) : ?>
        <li>
            <?php if ($slot['excluded']) : ?>
                閲覧できません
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
<?= $this->Html->link('実力テスト設定', '/mock-test/setup?' . http_build_query([
    'certification_code' => $session['certification_code'], 'exam_version_code' => $session['exam_code'],
])) ?>

<?= $this->Html->link('復習メニュー', '/review?' . http_build_query([
    'certification_code' => $session['certification_code'], 'exam_version_code' => $session['exam_code'],
])) ?>

<?= $this->element('materials', ['placement' => 'S014']) ?>
