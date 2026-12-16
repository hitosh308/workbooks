<?php
[$label, $tone] = match ($status) {
    'DRAFT' => ['下書き', 'secondary'],
    'VALIDATED' => ['登録可能', 'success'],
    'REVIEWING' => ['レビュー中', 'warning'],
    'VERIFIED' => ['検証済み', 'success'],
    'COMMITTED' => ['登録済み', 'success'],
    'APPROVED' => ['承認済み', 'success'],
    'PUBLISHED' => ['公開中', 'success'],
    'ACTIVE' => ['有効', 'success'],
    'SUSPENDED' => ['停止中', 'danger'],
    'DISABLED' => ['無効', 'danger'],
    'INVALID' => ['検証エラー', 'danger'],
    'REJECTED' => ['不採用', 'danger'],
    'ARCHIVED' => ['アーカイブ', 'secondary'],
    'ERROR' => ['エラー', 'danger'],
    'FAILED' => ['失敗', 'danger'],
    'WARN' => ['警告あり', 'warning'],
    default => [$status, 'secondary'],
};
?>
<span class="ui-status text-<?= $tone ?>-emphasis bg-<?= $tone ?>-subtle"><?= h($displayLabel
    ?? ($label === $status ? $status : $label . '（' . $status . '）')) ?></span>
