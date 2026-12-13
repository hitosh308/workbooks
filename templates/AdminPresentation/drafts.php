<?php
use App\Service\Admin\PresentationCatalog;
use App\Service\Admin\PresentationDecisions;

$this->assign('title', '下書き・登録履歴');
$kindLabels = array_column(PresentationCatalog::KINDS, 1, 0);
$path = '/admin/catalog/drafts';
?>
<h1>下書き・登録履歴</h1>
<?= $this->element('admin_content_navigation') ?>
<p><a href="/admin/catalog/imports">表示情報の一括登録へ</a></p>
<?php if ($this->getRequest()->getQuery('saved') === '1') : ?>
    <p class="alert alert-success" role="status">下書きの受付を確認しました。</p>
<?php endif; ?>
<form class="d-flex flex-wrap gap-2 align-items-end mb-4" action="<?= h($path) ?>" method="get">
    <?php if ($batch !== 0) : ?><input type="hidden" name="batch" value="<?= $batch ?>"><?php endif; ?>
    <label>状態
        <select class="form-select" name="status">
            <option value="">すべて</option>
            <?php foreach (PresentationDecisions::STATES as $key => $label) : ?>
                <option value="<?= h($key) ?>" <?= $key === $status ? 'selected' : '' ?>><?= h($label) ?></option>
            <?php endforeach; ?>
        </select>
    </label>
    <button class="btn btn-outline-primary">絞り込む</button>
    <?php if ($batch !== 0) : ?><a class="btn btn-outline-secondary" href="<?= h($path) ?>">すべてのバッチ</a><?php endif; ?>
</form>
<?php if (!$items) : ?><p>該当する明細はありません。</p><?php endif; ?>
<?php foreach ($items as $item) : ?>
    <article class="card p-3 mb-2">
        <h2 class="h6 mb-2">
            <a href="<?= h($path . '/' . $item['id']) ?>"><?= h($item['title'] ?? $kindLabels[$item['kind']]) ?>
                #<?= (int)$item['id'] ?></a>
        </h2>
        <p class="mb-1"><?= h($item['name']) ?>（<?= h($item['code']) ?>） · <?= h($item['item_key']) ?></p>
        <p class="mb-1"><?= h(PresentationDecisions::STATES[$item['status']]) ?> · 改訂 <?= (int)$item['revision'] ?>
            <?php if ($item['decided_by'] !== null) : ?>
                · <?= h($item['decided_by']) ?> · <?= h($this->Time->format($item['decided_at'], 'yyyy-MM-dd HH:mm', false, 'Asia/Tokyo')) ?> JST
            <?php endif; ?>
        </p>
        <p class="mb-0 text-body-secondary text-break">受付 <?= h($item['request_uuid']) ?>
            · <a href="<?= h($path . '?batch=' . $item['batch_id']) ?>">バッチ #<?= (int)$item['batch_id'] ?></a>
            · <?= h($item['created_by']) ?></p>
    </article>
<?php endforeach; ?>
<?php if ($next !== null) : ?>
    <p><a class="btn btn-outline-primary" href="<?= h($path . '?' . http_build_query([
        'before' => $next, 'batch' => $batch, 'status' => $status,
    ])) ?>">次の明細</a></p>
<?php endif; ?>
