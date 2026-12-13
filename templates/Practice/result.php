<?php
$this->assign('title', '演習結果');
$certUrl = '/certifications/' . rawurlencode($session['certification_code']);
?>
<div class="learning-dashboard">
    <h1>演習結果</h1>
    <p class="dashboard-context"><?= h($session['certification']) ?> ／ <?= h($session['exam']) ?></p>
    <p class="dashboard-state"><?= $session['status'] === 'COMPLETED' ? '完了' : '途中終了' ?></p>
    <?php if ($session['reason'] === 'PUBLICATION_STOPPED') : ?>
        <?= $this->element('ui/message', ['message' => '対象の公開が停止されたため演習を終了しました。']) ?>
    <?php endif; ?>
    <?= $this->element('practice/result_summary', [
        'result' => $result,
        'labels' => ['question_count' => '出題', 'answered_count' => '有効回答', 'correct_count' => '正解',
            'incorrect_count' => '不正解', 'unanswered_count' => '未回答', 'excluded_count' => '除外'],
    ]) ?>
    <?= $this->element('material/result', ['screenId' => 'S011'] + compact('materials', 'materialImageBase')) ?>
    <section class="dashboard-panel">
        <h2>次の学習</h2>
        <div class="dashboard-actions">
            <?php if ($session['reason'] !== 'PUBLICATION_STOPPED') : ?>
                <?php $restart = ['actor' => $actor,
                    'certification_code' => $session['certification_code'], 'exam_version_code' => $session['exam_code']]; ?>
                <?php if (isset(\App\Service\Practice\Practice::REVIEW_MODES[$session['mode']])) : ?>
                    <?= $this->Html->link('もう一度復習', '/practice/setup?' . http_build_query([
                        'certification_code' => $session['certification_code'], 'exam_version_code' => $session['exam_code'],
                        'mode' => $session['mode'],
                    ]), ['class' => 'btn btn-primary']) ?>
                <?php else : ?>
                    <?= $this->element('ui/practice_post', [
                        'url' => '/learning', 'operationKind' => 'start', 'label' => 'もう一度演習',
                        'fields' => $restart + ['mode' => $session['mode'],
                            'repeat_from' => $session['id'], 'question_code' => $session['question_code']] + $session['settings'],
                    ]) ?>
                <?php endif; ?>
                <?= $this->element('ui/practice_post', [
                    'url' => '/learning', 'operationKind' => 'start', 'label' => '別問題で演習', 'variant' => 'secondary',
                    'fields' => $restart + ['mode' => 'PRACTICE',
                        'exclude_from' => $session['id'], 'question_count' => $session['mode'] === 'SINGLE_QUESTION'
                            ? 5 : $session['settings']['question_count']],
                ]) ?>
                <?= $this->Html->link('別の条件で演習', '/practice/setup?' . http_build_query([
                    'certification_code' => $session['certification_code'], 'exam_version_code' => $session['exam_code'],
                ])) ?>
            <?php endif; ?>
            <?= $this->Html->link('資格詳細に戻る', $certUrl) ?>

            <?= $this->Html->link('復習メニュー', '/review?' . http_build_query([
                'certification_code' => $session['certification_code'], 'exam_version_code' => $session['exam_code'],
            ])) ?>
        </div>
    </section>
</div>
