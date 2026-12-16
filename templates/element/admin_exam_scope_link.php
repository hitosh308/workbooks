<?php
$basicUrl = '/admin/exam-versions?' . http_build_query([
    'cert' => $certification['id'], 'id' => $examVersion['id'],
]);
?>
<a class="btn btn-outline-primary btn-sm ms-md-auto"
    href="<?= h($basicUrl . ($reference ? '' : '&panel=scope')) ?>"
    <?php if (!$reference) : ?>target="_blank" rel="noopener noreferrer"<?php endif; ?>>
    <?= $reference ? '基本情報へ戻る' : '出題範囲を参照' ?>
</a>
