<?php
$active = $session['status'] === 'IN_PROGRESS';
$completed = $session['status'] === 'COMPLETED';
?>
<nav class="d-flex flex-wrap justify-content-between gap-2 my-3<?= !empty($spaceForBookmarkTooltip) ? ' pt-3' : '' ?>"
     aria-label="問題ナビゲーション（<?= $placement === 'top' ? '上部' : '下部' ?>）"
     data-question-navigation="<?= h($placement) ?>">
    <?php foreach (['previous' => ['前の問題', 'secondary'], 'next' => ['次の問題', 'primary']] as $direction => [$label, $variant]) : ?>
        <?php $target = $navigation[$direction]; ?>
        <div<?= $direction === 'previous' ? ' data-practice-previous' : ' class="ms-auto"' ?>>
            <?php if ($target !== null && $active) : ?>
                <?= $this->element('ui/practice_post', [
                    'url' => '/learning/' . $session['id'] . '/navigate', 'label' => $label, 'variant' => $variant,
                    'operationKind' => 'navigate', 'operationTarget' => $session['id'],
                    'fields' => ['actor' => $actor, 'revision' => $session['revision'], 'position' => $target],
                ]) ?>
            <?php else : ?>
                <?php $showResult = $completed && $direction === 'next' && $target === null;
                $url = match (true) {
                    $target !== null => $exerciseUrl . '/explanation/' . $target,
                    $showResult => $exerciseUrl . '/result',
                    default => null,
                }; ?>
                <?= $this->element('ui/button', [
                    'label' => $showResult ? '演習結果を見る' : $label,
                    'variant' => $variant, 'url' => $url, 'disabled' => $url === null,
                ]) ?>
            <?php endif; ?>
        </div>
    <?php endforeach; ?>
</nav>
