<?php
if (($confirmed ?? false) !== true) {
    return;
}
?>
<section class="card">
    <div class="card-body p-3 p-md-4">
        <?= $this->element('ui/status', ['status' => $status]) ?>
        <h2 class="h5 mt-3">解説</h2>
        <?php if (isset($markdown)) : ?>
            <?= $this->element('ui/question_markdown', ['markdown' => $markdown, 'text' => $explanation]) ?>
        <?php else : ?>
            <p class="ui-prose mt-3"><?= h($explanation) ?></p>
        <?php endif; ?>
        <?php if (!empty($versionContext)) : ?>
            <p class="border-top pt-2 mt-3 text-body-secondary small"><?= h($versionContext) ?></p>
        <?php endif; ?>
        <?php if (!empty($sources)) : ?>
            <h3 class="h6">根拠資料</h3>
            <ul class="mb-0">
                <?php foreach ($sources as $source) : ?>
                    <li>
                        <?php if ($this->Ui->isHttpsUrl($source['url'] ?? '')) : ?>
                            <?= $this->Html->link($source['title'] . '（別タブ）', $source['url'], [
                                'target' => '_blank', 'rel' => 'noopener noreferrer',
                            ]) ?>
                        <?php else : ?>
                            <?= h($source['title']) ?>
                        <?php endif; ?>
                        <div class="small text-body-secondary">
                            <?= h($source['reference_location'] ?? $source['reference'] ?? '') ?>
                            <?php if (isset($source['purpose'])) : ?>
                                （<?= h(match ($source['purpose']) {
                                    'SCOPE' => '出題範囲',
                                    'ANSWER' => '正解の根拠',
                                    'EXPLANATION' => '解説の根拠',
                                    default => $source['purpose'],
                                }) ?>）
                            <?php endif; ?>
                        </div>
                    </li>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>
    </div>
</section>
