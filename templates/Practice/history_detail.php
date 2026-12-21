<?php
$this->assign('title', '学習履歴詳細');
$this->Html->script(['/vendor/katex-0.19.1/katex.min.js', 'question-content'], ['block' => true, 'defer' => true]);
$timezone = new \DateTimeZone('Asia/Tokyo');
$prefix = $session['mode'] === 'MOCK_TEST' ? '/mock-test/' : '/practice/';
$confidence = ['LOW' => '低い', 'NORMAL' => '普通', 'HIGH' => '高い'];
$back = array_intersect_key($this->getRequest()->getQueryParams(), array_flip([
    'certification', 'version', 'mode', 'page',
]));
?>
<div class="learning-dashboard">
    <?= $this->element('ui/heading', ['title' => '学習履歴詳細', 'level' => 1]) ?>
    <p><?= $this->Html->link('学習履歴に戻る', '/mypage/history' . ($back ? '?' . http_build_query($back) : '')) ?></p>
    <section class="dashboard-panel">
        <h2 class="h4"><?= h($session['certification']) ?> ／ <?= h($session['exam']) ?></h2>
        <p><?= h((new \DateTimeImmutable('@' . $session['started_at']))->setTimezone($timezone)->format('Y/m/d H:i')) ?>（JST）
            ／ <?= h($modes[$session['mode']] ?? $session['mode']) ?>
            ／ <?= h($states[$session['status']] ?? $session['status']) ?></p>
        <?= $this->element('practice/history_counts', compact('summary')) ?>
        <?php if ($summary['resumable']) : ?>
            <p><?= $this->Html->link('演習の続きへ', $prefix . rawurlencode($session['id'])) ?></p>
        <?php endif; ?>
    </section>
    <h2 class="h4 mt-4">問題ごとの履歴</h2>
    <?php foreach ($session['slots'] as $position => $slot) :
        $question = $questions[$position] ?? null;
        $markdown = $renderers[$position] ?? null;
        $answer = $session['answers'][$position] ?? null;
        ?>
        <section class="dashboard-panel">
            <h3 class="h5">第<?= h($position) ?>問（問題版 <?= h($slot['version_no']) ?>）</h3>
            <?php if ($question === null) : ?>
                <p>現在、この問題の本文・選択肢・解説は表示できません。</p>
            <?php else : ?>
                <?php if (isset($question['group'])) : ?>
                    <?= $this->element('ui/question_group', ['group' => $question['group'], 'markdown' => $markdown]) ?>
                <?php endif; ?>
                <?= $this->element('ui/question_markdown', ['text' => $question['body'], 'markdown' => $markdown]) ?>
            <?php endif; ?>
            <?php if ($answer === null) : ?>
                <p>回答記録なし</p>
            <?php else : ?>
                <dl class="dashboard-facts">
                    <dt>当時の判定</dt>
                    <dd><?= $this->element('ui/status', ['status' => $answer['correct'] ? 'correct' : 'incorrect']) ?></dd>
                    <dt>回答時の自信度</dt><dd><?= h($confidence[$answer['confidence'] ?? ''] ?? '未設定') ?></dd>
                    <dt>回答日時</dt>
                    <dd><?= h((new \DateTimeImmutable($answer['answered_at'], new \DateTimeZone('UTC')))
                        ->setTimezone($timezone)->format('Y/m/d H:i:s')) ?>（JST）</dd>
                    <dt>現在の回答の有効性</dt>
                    <dd><?= match (true) {
                        !$answer['valid'] => '無効',
                        !empty($answer['score_invalidated']) => '無効（問題版の採点無効化）',
                        !isset($effectiveIds[$answer['id']]) => '現在の集計対象外',
                        default => '有効',
                    } ?></dd>
                    <dt>選択した回答</dt>
                    <?php if ($question === null) : ?>
                        <dd>表示制限中</dd>
                    <?php else : ?>
                        <dd>
                            <ul>
                            <?php foreach ($answer['selected'] as $choice) : ?>
                                <li><?= $this->element('ui/question_markdown', [
                                    'text' => $question['choices'][$choice] ?? '', 'markdown' => $markdown,
                                ]) ?></li>
                            <?php endforeach; ?>
                            </ul>
                        </dd>
                    <?php endif; ?>
                </dl>
                <?php if ($question !== null && $answer['valid']) : ?>
                    <?= $this->Html->link('正解・解説を確認', $prefix . rawurlencode($session['id'])
                        . '/explanation/' . rawurlencode((string)$position)) ?>
                <?php endif; ?>
            <?php endif; ?>
        </section>
    <?php endforeach; ?>
</div>
