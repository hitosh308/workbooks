<?php
use App\Service\Announcements;
use App\View\ExternalLink;

$this->assign('title', $item['title']);
?>
<article>
    <h1 class="h2 text-break"><?= h($item['title']) ?></h1>
    <p class="d-flex flex-wrap gap-2 align-items-center small mb-4">
        <time datetime="<?= h(Announcements::jst($item['starts_at'], DATE_ATOM)) ?>"><?= h(Announcements::jst($item['starts_at'])) ?> JST</time>
        <span class="badge text-bg-light"><?= h(Announcements::CATEGORIES[$item['category']]) ?></span>
    </p>
    <div class="announcement-body text-break mb-4"><?= h($item['body']) ?></div>
    <?php if ($item['related_url'] !== null && Announcements::safeLink($item['related_url'])) : ?>
        <p><?= $this->Html->link('関連リンク', $item['related_url'], ExternalLink::attributes($item['related_url'])) ?></p>
    <?php endif; ?>
</article>
<p><?= $this->Html->link('お知らせ一覧へ戻る', '/announcements') ?></p>
