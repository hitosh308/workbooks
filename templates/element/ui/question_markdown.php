<?php
/** @var \App\Service\Question\QuestionMarkdown $markdown */
?>
<div class="question-markdown"<?= isset($id) ? ' id="' . h($id) . '"' : '' ?>>
    <?= $markdown->render($text)['html'] ?>
</div>
