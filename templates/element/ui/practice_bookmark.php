<?php
$target = rawurlencode($code);
$fields = ['actor' => $actor, 'enabled' => (int)!$bookmarked, 'session_id' => $sessionId];
if (isset($reviewPosition)) {
    $fields['review_position'] = $reviewPosition;
}
$fields += $operationFields($bookmarked ? 'remove' : 'register', $fields, $code);
?>
<?= $this->Form->create(null, [
    'url' => '/learning-bookmarks/' . $target,
    'class' => 'practice-bookmark',
    'data-practice-bookmark' => $code,
    'data-context-url' => $this->Url->build('/api/v1/operation-contexts'),
    'data-bookmark-url' => $this->Url->build('/api/v1/bookmarks/' . $target),
    'data-item-url' => $this->Url->build('/api/v1/learning-sessions/' . $sessionId . '/items/' . $position),
    'data-review-url' => $reviewUrl ?? null,
]) ?>
<?= $this->element('ui/practice_fields', ['fields' => $fields]) ?>
<button type="submit" class="practice-bookmark-button" aria-pressed="<?= $bookmarked ? 'true' : 'false' ?>"
        aria-describedby="practice-bookmark-tooltip">
    <svg aria-hidden="true" focusable="false" width="18" height="18" viewBox="0 0 24 24" fill="none"
         stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round">
        <path d="M6 4h12v16l-6-3.5L6 20z"/>
        <path class="practice-bookmark-check" d="m8.75 10.75 2.25 2.25 4.25-4.5"/>
    </svg>
    <span data-bookmark-label><?= $bookmarked ? '登録済み' : 'ブックマーク' ?></span>
</button>
<span class="practice-bookmark-tooltip" id="practice-bookmark-tooltip" role="tooltip">
    <?= $bookmarked ? 'ブックマークを解除する' : 'ブックマークに登録する' ?>
</span>
<?= $this->Form->end() ?>
