<?php
use App\Service\Admin\CatalogImportInput;
use App\Service\Admin\PresentationCatalog;
use App\Service\Admin\PresentationDecisions;

$title = $view === 'approval' ? 'この受付の下書きを一括承認' : '下書き・登録履歴';
$this->assign('title', $title);
$kindLabels = array_column(PresentationCatalog::KINDS, 1, 0);
$path = '/admin/catalog/drafts';
$receipts = $view === 'receipts';
$scope = $certId === 0 ? [] : ['cert' => $certId];
$filters = $scope + ($receipts ? ['view' => 'receipts'] : ['batch' => $batch ?? 0, 'status' => $status ?? '']);
$url = fn(array $query): string => $path . ($query ? '?' . http_build_query($query) : '');
?>
<?= $this->element('admin_certification_header', ['qualification' => $cert, 'subtitle' => $title, 'tab' => 'publication']) ?>
<?php if ($cert === null) : ?><h1><?= h($title) ?></h1><?php else : ?><h2 class="h4"><?= h($title) ?></h2><?php endif; ?>
<nav class="mb-3" aria-label="履歴の種類">
    <ul class="nav nav-pills flex-wrap">
        <li class="nav-item">
            <a class="nav-link<?= $receipts ? '' : ' active' ?>" <?= $receipts ? '' : 'aria-current="page"' ?>
                href="<?= h($url($scope)) ?>">下書き・承認・取消</a>
        </li>
        <li class="nav-item">
            <a class="nav-link<?= $receipts ? ' active' : '' ?>" <?= $receipts ? 'aria-current="page"' : '' ?>
                href="<?= h($url($scope + ['view' => 'receipts'])) ?>">登録受付</a>
        </li>
    </ul>
</nav>
<?php if ($view === 'approval') : ?>
    <?= $this->element('catalog_receipt_approval', compact('cert', 'certId', 'receipt', 'items', 'reviews', 'owner', 'approvalPath',
        'result', 'decisionId', 'kindLabels')) ?>
    <?php return; ?>
<?php endif; ?>
<?php if ($cert === null) : ?><p><a href="/admin/catalog/imports">表示情報の一括登録へ</a></p><?php endif; ?>
<?php if ($this->getRequest()->getQuery('saved') === '1') : ?>
    <p class="alert alert-success" role="status">下書きの受付を確認しました。</p>
<?php endif; ?>
<form class="d-flex flex-wrap gap-2 align-items-end mb-4" action="<?= h($path) ?>" method="get">
    <?php if ($receipts) : ?>
        <input type="hidden" name="view" value="receipts">
    <?php elseif ($batch !== 0) : ?>
        <input type="hidden" name="batch" value="<?= $batch ?>">
    <?php endif; ?>
    <div class="mw-100">
        <label for="history-cert">資格</label>
        <select class="form-select pe-5" id="history-cert" name="cert">
            <option value="0">すべての資格</option>
            <?php foreach ($choices as $choice) : ?>
                <option value="<?= (int)$choice['id'] ?>" <?= $choice['id'] == $certId ? 'selected' : '' ?>>
                    <?= h($choice['name'] . '（' . $choice['code'] . '）') ?>
                </option>
            <?php endforeach; ?>
        </select>
    </div>
    <?php if (!$receipts) : ?>
        <div class="mw-100">
            <label for="history-status">状態</label>
            <select class="form-select pe-5" id="history-status" name="status">
                <option value="">すべて</option>
                <?php foreach (PresentationDecisions::STATES as $key => $label) : ?>
                    <option value="<?= h($key) ?>" <?= $key === $status ? 'selected' : '' ?>><?= h($label) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
    <?php endif; ?>
    <button class="btn btn-outline-primary">絞り込む</button>
    <?php if (!$receipts && $batch !== 0) : ?>
        <a class="btn btn-outline-secondary" href="<?= h($url($scope + ['status' => $status])) ?>">すべてのバッチ</a>
    <?php endif; ?>
</form>
<?php if (!$items) : ?><p><?= $receipts ? '該当する受付はありません。' : '該当する明細はありません。' ?></p><?php endif; ?>
<?php foreach ($items as $item) : ?>
    <article class="card p-3 mb-2 text-break">
        <h3 class="h6 mt-0 mb-2">
            <?php if ($receipts) : ?>
                受付 #<?= (int)$item['id'] ?> · <?= h(match ($item['format']) {
                    CatalogImportInput::FORMAT, CatalogImportInput::AUT_FORMAT => '資格情報の一括登録',
                    default => '表示情報の登録',
                }) ?>
            <?php else : ?>
                <a href="<?= h($path . '/' . $item['id']) ?>"><?= h($item['title'] ?? $kindLabels[$item['kind']]) ?>
                    #<?= (int)$item['id'] ?></a>
            <?php endif; ?>
        </h3>
        <p class="mb-1"><?= h($item['name']) ?>（<?= h($item['code']) ?>）
            <?php if (!$receipts && $item['exam_name'] !== null) : ?>
                · <?= h($item['exam_name']) ?>（<?= h($item['exam_code']) ?>）
            <?php endif; ?>
        </p>
        <?php if ($receipts) : ?>
            <p class="mb-1"><?= h($this->Time->format($item['created'], 'yyyy-MM-dd HH:mm', false, 'Asia/Tokyo')) ?> JST
                <?php if ((int)$item['item_count'] > 0) : ?>
                    · <a href="<?= h($url(['cert' => $item['cert_id'], 'batch' => $item['id']])) ?>">明細 <?= (int)$item['item_count'] ?> 件</a>
                    <?php if (in_array($item['format'], [CatalogImportInput::FORMAT, CatalogImportInput::AUT_FORMAT], true)) : ?>
                        · <a href="<?= h($path . '/batches/' . $item['id'] . '/approval') ?>">一括承認の対象を確認</a>
                    <?php endif; ?>
                <?php else : ?>
                    · 表示情報の明細なし
                <?php endif; ?>
            </p>
        <?php else : ?>
            <p class="mb-1 small text-body-secondary"><?= h($item['item_key']) ?></p>
            <p class="mb-1"><?= h(PresentationDecisions::STATES[$item['status']]) ?> · 改訂 <?= (int)$item['revision'] ?>
                <?php if ($item['decided_by'] !== null) : ?>
                    · <?= h($item['decided_by']) ?> · <?= h($this->Time->format($item['decided_at'], 'yyyy-MM-dd HH:mm', false, 'Asia/Tokyo')) ?> JST
                <?php endif; ?>
                · <a href="<?= h($url($scope + ['batch' => $item['batch_id'], 'status' => $status])) ?>">バッチ #<?= (int)$item['batch_id'] ?></a>
            </p>
        <?php endif; ?>
        <p class="mb-0 text-body-secondary">受付ID <?= h($item['request_uuid']) ?> · <?= h($item['created_by']) ?></p>
    </article>
<?php endforeach; ?>
<?php if ($before !== 0 || $next !== null) : ?>
    <nav class="d-flex flex-wrap gap-2 mt-3" aria-label="履歴のページ">
        <?php if ($before !== 0) : ?>
            <a class="btn btn-outline-secondary" href="<?= h($url($filters)) ?>">最初のページ</a>
        <?php endif; ?>
        <?php if ($next !== null) : ?>
            <a class="btn btn-outline-primary" href="<?= h($url($filters + ['before' => $next])) ?>"><?= $receipts ? '次の受付' : '次の明細' ?></a>
        <?php endif; ?>
    </nav>
<?php endif; ?>
