<?php
use App\Service\Question\QuestionMarkdown;
?>
<ul class="mb-0">
    <?php foreach ($sources as $source) : ?>
        <li class="mb-1">
            <?= is_string($source['url']) && QuestionMarkdown::isAllowedLink($source['url'])
                ? $this->Ui->externalLink($source['title'], $source['url'], 'noopener noreferrer')
                : h($source['title']) ?>
            <span class="small text-body-secondary">
                <?= h($source['reference_location']) ?> · <?= h($source['purpose']) ?>
            </span>
            <?php if ($sourceSettings) : ?>
                <?= $this->Html->link('公開リンク設定', '/admin/sources/' . (int)$source['source_id'] . '/public-link') ?>
            <?php endif; ?>
        </li>
    <?php endforeach; ?>
</ul>
