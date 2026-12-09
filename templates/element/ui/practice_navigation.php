<?php
$active = $session['status'] === 'IN_PROGRESS';
$showResult = $session['status'] === 'COMPLETED' && $navigation['next'] === null;
if ($navigation['previous'] === null && $navigation['next'] === null && !$showResult) {
    return;
}
?>
<nav class="d-flex flex-wrap justify-content-between gap-2 my-3<?= !empty($spaceForBookmarkTooltip) ? ' pt-3' : '' ?>"
     aria-label="問題ナビゲーション（<?= $placement === 'top' ? '上部' : '下部' ?>）"
     data-question-navigation="<?= h($placement) ?>">
    <?php foreach (['previous' => '前の問題', 'next' => '次の問題'] as $direction => $label) : ?>
        <?php
        $target = $navigation[$direction];
        $result = $direction === 'next' && $showResult;
        if ($target === null && !$result) {
            continue;
        }
        ?>
        <div<?= $direction === 'previous' ? ' data-practice-previous' : ' class="ms-auto"' ?>>
            <?php if ($active) : ?>
                <?= $this->element('ui/practice_post', [
                    'url' => '/learning/' . $session['id'] . '/navigate', 'label' => $label, 'variant' => 'secondary',
                    'operationKind' => 'navigate', 'operationTarget' => $session['id'],
                    'fields' => ['actor' => $actor, 'revision' => $session['revision'], 'position' => $target],
                ]) ?>
            <?php else : ?>
                <?= $this->element('ui/button', [
                    'label' => $result ? '演習結果を見る' : $label,
                    'variant' => $result ? 'primary' : 'secondary',
                    'url' => $exerciseUrl . ($result ? '/result' : '/explanation/' . $target),
                ]) ?>
            <?php endif; ?>
        </div>
    <?php endforeach; ?>
</nav>
