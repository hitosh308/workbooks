<?php
[$label, $tone] = match ($status) {
    'correct' => ['正解', 'success'],
    'incorrect' => ['不正解', 'danger'],
    'unanswered' => ['未回答', 'secondary'],
    'excluded' => ['除外', 'warning'],
    'published' => ['公開中', 'success'],
    'draft' => ['下書き', 'secondary'],
    default => ['状態未設定', 'secondary'],
};
?>
<span class="ui-status text-<?= $tone ?>-emphasis bg-<?= $tone ?>-subtle"><?= h($label) ?></span>
