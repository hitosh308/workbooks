<?php
$this->assign('title', '資格情報の一括登録完了');
$cert = (int)$receipt['certification_id'];
?>
<?= $this->element('admin_certification_header', ['subtitle' => '資格情報の一括登録完了']) ?>
<h1>資格情報の一括登録が完了しました</h1>
<?php if ($receipt['replayed']) : ?>
    <p class="alert alert-info" role="status">同じ入力の再送を受け付けました。登録済みの受付結果を表示しています。</p>
<?php endif; ?>
<dl class="row text-break">
    <dt class="col-sm-4">受付ID</dt>
    <dd class="col-sm-8"><code><?= h($receipt['request_id']) ?></code></dd>
    <dt class="col-sm-4">対象資格</dt>
    <dd class="col-sm-8"><a href="/admin/certifications?cert=<?= $cert ?>&amp;id=<?= $cert ?>"><?= h($code) ?></a>（管理ID <?= $cert ?>）</dd>
    <dt class="col-sm-4">表示情報の下書き</dt>
    <dd class="col-sm-8"><?= count($receipt['draft_ids']) ?>件</dd>
</dl>
<?php if (!empty($receipt['aut_production'])) : ?>
    <h2 class="h5">作問設定の登録結果</h2>
    <ul>
        <?php foreach ($receipt['aut_production'] as $production) : ?>
            <li><code><?= h($production['exam_version_code']) ?></code> 作問設定 第<?= h($production['revision_no']) ?>版
                <?= $production['approval_status'] === 'APPROVED' ? '承認済み' : '未承認（この候補は予約不可）' ?>
                <?php if ($production['preserved_active']) : ?>
                    （有効な設定 第<?= h($production['active_revision_no']) ?>版を維持）
                <?php endif; ?>
                <?php if (isset($reservable[$production['exam_version_code']])) : ?>
                    <?= $this->Html->link(
                        'この試験版の作問を予約',
                        '/admin/aut-production?profile=' . $reservable[$production['exam_version_code']],
                    ) ?>
                <?php endif; ?>
                <?php if (!$production['changed']) : ?>
                    （変更なし）
                <?php endif; ?>
            </li>
        <?php endforeach; ?>
    </ul>
<?php endif; ?>
<?php if (isset($receipt['aut_production'])) : ?>
    <p><?= $this->Html->link(
        'この資格の作問準備状況と設定を確認',
        '/admin/aut-production?tab=settings&cert=' . $cert,
    ) ?></p>
<?php endif; ?>
<?php if ($receipt['draft_ids']) : ?>
    <p>表示情報を公開するには、明細ごとに差分を確認して個別承認します。</p>
    <p><a href="/admin/catalog/drafts?batch=<?= h($receipt['id']) ?>&amp;cert=<?= $cert ?>">この受付の下書き一覧</a></p>
    <ul>
        <?php foreach ($receipt['draft_ids'] as $id) : ?>
            <li><a href="/admin/catalog/drafts/<?= h($id) ?>">下書き #<?= h($id) ?> の個別承認</a></li>
        <?php endforeach; ?>
    </ul>
<?php else : ?>
    <p>この受付の処理は完了しました。表示情報の下書きはありません。</p>
<?php endif; ?>
<p><a href="/admin/catalog/drafts?cert=<?= $cert ?>&amp;view=receipts">この資格の登録受付の履歴</a></p>
<p><a href="<?= h($path) ?>">資格情報の一括登録へ</a></p>
