<section class="question-group border rounded p-3 mb-3" aria-label="大問の共通資料">
    <p class="fw-bold mb-2">共通資料 <span class="fw-normal">小問 <?= h($group['position']) ?> / <?= h($group['total']) ?></span></p>
    <?= $this->element('ui/question_markdown', ['markdown' => $markdown, 'text' => $group['body']]) ?>
</section>
