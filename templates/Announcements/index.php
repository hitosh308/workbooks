<?php
use App\Service\Announcements;

$this->assign('title', 'お知らせ');
$itemsByCategory = [];
foreach (['' => 'すべて'] + Announcements::CATEGORIES as $key => $label) {
    $itemsByCategory[] = [
        'label' => $label,
        'url' => '/announcements' . ($key === '' ? '' : '?category=' . $key),
        'active' => ($category ?? '') === $key,
    ];
}
?>
<h1 class="h2 mb-3">お知らせ</h1>
<?= $this->element('ui/navigation', ['label' => 'お知らせのカテゴリ', 'class' => 'mb-4', 'items' => $itemsByCategory]) ?>
<?php if (!$items) : ?>
    <p>お知らせはありません。</p>
<?php else : ?>
    <ul class="list-group mb-4">
        <?php foreach ($items as $item) : ?>
        <li class="list-group-item py-3">
            <div class="d-flex flex-wrap gap-2 align-items-center mb-1 small">
                <time datetime="<?= h(Announcements::jst($item['starts_at'], DATE_ATOM)) ?>"><?= h(Announcements::jst($item['starts_at'])) ?> JST</time>
                <span class="badge text-bg-light"><?= h(Announcements::CATEGORIES[$item['category']]) ?></span>
            </div>
            <?= $this->Html->link($item['title'], '/announcements/' . $item['id'], ['class' => 'text-break']) ?>
        </li>
        <?php endforeach; ?>
    </ul>
    <?= $this->element('ui/pagination', compact('page', 'totalPages', 'previousUrl', 'nextUrl')) ?>
<?php endif; ?>
