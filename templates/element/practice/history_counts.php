<div>
    出題 <?= h($summary['question_count']) ?>問 ／ 回答 <?= h($summary['answered_count']) ?>件
    ／ 正解 <?= h($summary['correct_count']) ?>件 ／ 不正解 <?= h($summary['incorrect_count']) ?>件
    ／ 未回答 <?= h($summary['unanswered_count']) ?>問 ／ 除外 <?= h($summary['excluded_count']) ?>問
</div>
<div>
    当時の正答率 <?= $summary['accuracy'] === null ? '未測定'
        : h(round($summary['accuracy'], 1)) . '%' ?>
    （<?= h($summary['correct_count']) ?> / <?= h($summary['denominator']) ?>）
</div>
<?php if ($summary['excluded_count'] > 0) : ?>
    <div>演習中に除外された問題を含みます。</div>
<?php endif; ?>
