<?php
use App\Service\Content\Aut017Registration;
use App\Service\Content\AutPublication;

$package = $aut['package'];
$receipts = $aut['receipts'];
$request = $receipts[$package['id'] ?? 0] ?? null;
$counts = $aut['counts'];
$receipt = $aut['receipt'];
$rows = $aut['rows'];
$candidates = $aut['candidates'];
$page = $aut['page'];
$pages = $aut['pages'];
$base = '/admin/quality';
$jump = static fn(array $query): string => $url(changes: $query, anchor: '#aut-publication');
$jst = static fn(string $utc): string => (new DateTimeImmutable($utc, new DateTimeZone('UTC')))
    ->setTimezone(new DateTimeZone('Asia/Tokyo'))->format('Y/m/d H:i:s');
$statusLabels = ['REGISTERED' => '登録済み', 'HELD' => '登録保留', 'REJECTED' => '登録不可'];
$jobLabels = ['COMPLETED' => '全件完了', 'PARTIALLY_COMPLETED' => '一部完了',
    'COMPLETED_ZERO' => '0件完了', 'FAILED' => '失敗'];
$receiptTime = static fn(array $row): string =>
    !empty($row['created_at']) ? '制作 ' . $jst($row['created_at']) : '受付 ' . $jst($row['processed_at']);
$stateLabels = ['published' => '公開済み', 'pending' => '公開承認待ち', 'held' => '保留'];
$production = $package ? json_decode($package['result'], true) : [];
$this->Html->script('aut-publication', ['block' => true, 'defer' => true]);
?>
<section id="aut-publication" aria-labelledby="aut-publication-title"
    data-aut-scope="<?= h(implode(':', [$package['id'] ?? '', $context['cert'] ?? '', $context['exam'] ?? ''])) ?>">
<h2 id="aut-publication-title">自動作問の登録結果・承認</h2>
<?php if ($autError !== null) : ?>
    <p class="alert alert-danger" role="alert" tabindex="-1" autofocus><?= h($autError) ?></p>
<?php endif; ?>
<?php if ($autApproval !== null) : ?>
    <div class="alert alert-success" role="status">
        <strong><?= count($autApproval['members']) ?>件を公開しました。</strong>
        <ul class="mb-2">
        <?php foreach ($autApproval['summary'] as $target) : ?>
            <li><?= h($target['certification'] . ' / ' . $target['exam']) ?> · <?= $target['count'] ?>件
                · <?= h(match (true) {
                    $target['certOpened'] && $target['examOpened'] => '資格・試験版を初公開',
                    $target['certOpened'] => '資格を初公開',
                    $target['examOpened'] => '試験版を初公開',
                    default => '初公開なし',
                }) ?></li>
        <?php endforeach; ?>
        </ul>
        <details>
            <summary>承認セットの詳細</summary>
            <p class="text-break">承認セット <?= h($autApproval['group']) ?> · 管理者 #<?= (int)$autApproval['admin'] ?>
                · <?= h($jst($autApproval['created'])) ?> JST</p>
            <ul class="mb-0 text-break">
            <?php foreach ($autApproval['members'] as $member) : ?>
                <li><?= h($member['code']) ?> 第<?= (int)$member['version'] ?>版
                    · 収録 #<?= (int)$member['inclusion'] ?> · 採用レビュー #<?= (int)$member['review'] ?></li>
            <?php endforeach; ?>
            </ul>
        </details>
    </div>
<?php endif; ?>
<?php if ($receipts) : ?>
    <?= $this->Form->create(null, ['url' => $base . '#aut-publication', 'type' => 'get', 'id' => 'aut-receipt-form',
        'class' => 'd-flex gap-2 flex-wrap align-items-end mb-2']) ?>
    <?php foreach (array_intersect_key($context, array_flip(['cert', 'exam', 'aut_before'])) as $name => $value) : ?>
        <?= $this->Form->hidden($name, ['value' => $value]) ?>
    <?php endforeach; ?>
    <div class="aut-receipt-select">
        <?= $this->Ui->adminControl('aut_result', [
            'type' => 'select', 'label' => '制作依頼', 'value' => $package['id'] ?? null,
            'options' => array_map(static fn(array $row): string => implode(' · ', array_filter([
                $row['certification_name'] ?? '対象情報なし', $row['exam_name'], $receiptTime($row),
                $jobLabels[$row['job_status'] ?? ''] ?? $statusLabels[$row['status']] ?? $row['status'],
            ])), $receipts),
        ]) ?>
    </div>
    <button class="btn btn-outline-primary">登録結果を表示</button>
    <?= $this->Form->end() ?>
    <div class="d-flex flex-wrap gap-3">
    <?php if ($this->request->getQuery('aut_before')) : ?>
        <?= $this->Html->link('最新の登録結果へ', $jump(['aut_before' => null, 'aut_result' => null,
            'aut_page' => null, 'aut_group' => null]), ['data-aut-switch' => true]) ?>
    <?php endif; ?>
    <?php if ($aut['older']) : ?>
        <?= $this->Html->link('以前の登録結果', $jump(['aut_before' => $aut['older'],
            'aut_result' => null, 'aut_page' => null, 'aut_group' => null]), ['data-aut-switch' => true]) ?>
    <?php endif; ?>
    </div>
<?php endif; ?>
<?php if ($package === null) : ?>
    <p class="mt-3">自動制作の登録結果はありません。</p>
<?php else : ?>
    <?php if ($request !== null && $request['certification_name']) : ?>
        <p class="mb-1 mt-3 fw-semibold"><?= h($request['certification_name'] . ' / ' . $request['exam_name']) ?></p>
    <?php endif; ?>
    <p class="mb-2 text-body-secondary"><?= h($receiptTime($request ?? $package)) ?> JST</p>
    <?php if (isset($aut['job'])) : ?>
        <p><?= $this->Html->link('依頼の実行履歴・公開保留', '/admin/aut-production?tab=history&job=' . $aut['job']['id']) ?>
            <?= h(($aut['hold']['active'] ?? false) ? $aut['hold']['reason'] : '') ?></p>
    <?php endif; ?>
    <?php
    $totals = Aut017Registration::displayCounts($production);
    $held = isset($totals['held'], $totals['failed']) ? $totals['held'] + $totals['failed'] + $counts['held'] : null;
    $summary = [
        '制作' => $totals['produced'] ?? null, '合格' => $totals['passed'] ?? null,
        '登録' => $totals['registered'] ?? array_sum($counts), '公開済み' => $counts['published'],
        '公開承認待ち' => $counts['pending'], '保留・不合格' => $held,
    ];
    if (($production['aut017'] ?? null) === Aut017Registration::FORMAT) {
        $summary = [
            '制作' => $totals['produced'] ?? null, 'AI合格' => $totals['passed'] ?? null,
            '登録' => $totals['registered'] ?? null, '登録保留' => $totals['registration_held'] ?? null,
            'AI保留' => $totals['held'] ?? null, '不合格' => $totals['failed'] ?? null,
            '公開済み' => $counts['published'], '公開承認待ち' => $counts['pending'], '公開保留' => $counts['held'],
        ];
    }
    ?>
    <dl class="aut-summary mb-2">
    <?php foreach ($summary as $label => $total) : ?>
        <div><dt><?= h($label) ?></dt><dd><?= $total === null ? '—' : (int)$total . '件' ?></dd></div>
    <?php endforeach; ?>
    </dl>
    <?php if ($aut['issue']) : ?>
        <p class="alert alert-warning"><?= h($aut['issue']) ?></p>
    <?php elseif (($production['job_state'] ?? null) === 'COMPLETED_ZERO') : ?>
        <p>0件完了。登録条件を満たした問題はありません。</p>
    <?php elseif ($package['status'] !== 'REGISTERED') : ?>
        <p class="alert alert-warning"><?= h(match ($production['error'] ?? null) {
            'request_mismatch' => '制作依頼と登録パッケージの対象を確認してください。',
            'rule_unapproved' => '制作依頼の品質ルールが承認済みか確認してください。',
            'package_invalid' => '登録パッケージの内容を確認してください。',
            'package_collision', 'request_registered' => '同じ制作依頼の登録結果を確認してください。',
            default => $statusLabels[$package['status']] . '。登録結果の詳細を確認してください。',
        }) ?></p>
    <?php elseif (isset($receipt['quality_summary']['detected_major_defects']) && $receipt['quality_summary']['detected_major_defects'] > 0) : ?>
        <p class="alert alert-warning py-2">重大不備の検出 <?= (int)$receipt['quality_summary']['detected_major_defects'] ?>件。
            合格・登録候補への残存 0件。</p>
    <?php elseif ($receipt !== null && !$aut['warnings']) : ?>
        <p class="mb-2 text-success-emphasis">品質検証済み</p>
    <?php endif; ?>
    <?php if (!$aut['issue'] && $aut['warnings']) : ?>
        <ul class="alert alert-warning ps-4 mb-2">
        <?php foreach ($aut['warnings'] as $message => $count) : ?>
            <li><?= $count ?>件 · <?= h($message) ?></li>
        <?php endforeach; ?>
        </ul>
    <?php endif; ?>
    <details class="mb-3 text-break">
        <summary>登録結果の詳細</summary>
        <dl class="mt-2">
            <dt>制作依頼ID</dt><dd><?= h($package['request_id'] ?? '記録なし') ?></dd>
            <dt>パッケージUUID</dt><dd><?= h($package['package_id'] ?? '記録なし') ?></dd>
            <dt>登録結果ID・受付日時</dt><dd><?= (int)$package['id'] ?> · <?= h($jst($package['processed_at'])) ?> JST</dd>
            <dt>登録状態</dt><dd><?= h($jobLabels[$production['job_state'] ?? ''] ?? $package['status']) ?> <?= h($production['error'] ?? '') ?></dd>
            <?php if ($receipt !== null) : ?>
                <dt>資格・試験版コード</dt><dd><?= h($receipt['certification'] . ' / ' . $receipt['exam']) ?></dd>
                <dt>品質ルール</dt><dd><?= h($receipt['rule_version']) ?></dd>
                <?php foreach (array_intersect_key($receipt['aut017_artifacts'] ?? [], ['completion' => true, 'evidence' => true])
                    as $kind => $artifact) : ?>
                    <dt><?= $kind === 'completion' ? '完成ZIP' : '証跡ZIP' ?></dt>
                    <dd>版 <?= h($artifact['version']) ?> · SHA-256 <?= h($artifact['sha256Checksum']) ?></dd>
                <?php endforeach; ?>
            <?php endif; ?>
        </dl>
    </details>
<?php endif; ?>

<?php if (!$aut['owner'] && $rows) : ?><p>承認・公開の操作にはオーナー権限が必要です。</p><?php endif; ?>
<?php if ($candidates) : ?>
    <div class="border rounded p-2 p-md-3 mb-3" data-aut-controls hidden>
        <div class="d-flex flex-wrap gap-2 align-items-center">
            <button type="button" class="btn btn-primary" data-aut-review>承認・公開</button>
            <output class="fw-semibold" data-aut-count aria-live="polite">0件選択中</output>
        </div>
        <div class="d-flex flex-wrap gap-2 mt-2">
            <label class="btn btn-sm btn-outline-secondary" data-aut-select-all>
                <input type="checkbox" class="form-check-input me-1"> 表示ページの承認待ち
            </label>
            <label class="btn btn-sm btn-outline-secondary">
                <input type="checkbox" class="form-check-input me-1" data-aut-all> 制作依頼の承認待ち全<?= count($candidates) ?>件
            </label>
        </div>
        <p class="alert alert-warning py-2 mb-0 mt-2" data-aut-error role="alert" hidden></p>
    </div>
    <noscript><p class="alert alert-warning">公開対象の選択と承認にはJavaScriptを有効にしてください。</p></noscript>
    <?= $this->Form->create(null, ['url' => $url('/aut/publish', ['aut_result' => $package['id'],
        'aut_page' => $context['aut_page'] ?? null, 'aut_group' => null, 'panel' => null]),
        'id' => 'aut-approve-form', 'valueSources' => []]) ?>
    <?= $this->Form->hidden('result', ['value' => $package['id']]) ?>
    <dialog class="aut-confirm rounded border p-3 p-md-4" aria-labelledby="aut-confirm-title">
        <h2 class="h4" id="aut-confirm-title">公開内容を確認</h2>
        <p class="fw-semibold" data-aut-confirm-count></p>
        <div data-aut-targets></div>
        <div class="mt-3" data-aut-replacements></div>
        <?= $this->Ui->adminControl('current', ['label' => '本人のパスワード', 'type' => 'password',
            'required' => true, 'autocomplete' => 'current-password', 'value' => '', 'id' => 'aut-current']) ?>
        <div class="d-flex flex-wrap gap-2 mt-3">
            <button type="submit" class="btn btn-primary" data-aut-submit>公開する</button>
            <button type="button" class="btn btn-outline-secondary" data-aut-cancel>戻る</button>
        </div>
    </dialog>
    <div data-aut-payload></div>
    <?= $this->Form->end() ?>
    <template data-aut-candidates><?= h(json_encode([
        'candidates' => $candidates, 'selected' => $autSelected, 'limit' => AutPublication::PAGE_SIZE,
    ], JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR)) ?></template>
<?php endif; ?>

<?php if ($rows) : ?>
    <div class="table-responsive" tabindex="0" role="region" aria-label="公開対象の問題一覧">
    <table class="table table-sm align-middle aut-question-table">
        <thead><tr>
            <?php if ($aut['owner']) : ?><th scope="col" class="aut-select-column">選択</th><?php endif; ?>
            <th scope="col">問題文</th><th scope="col" class="aut-quality-column">品質</th>
            <th scope="col" class="aut-state-column">公開状態</th><th scope="col" class="aut-detail-column"><span class="visually-hidden">詳細</span></th>
        </tr></thead>
        <tbody>
        <?php foreach ($rows as $row) :
            $key = (int)$row['question_version_id'];
            $text = trim(preg_replace('/\s+/u', ' ', $row['content']['body']) ?? $row['content']['body']);
            $excerpt = mb_strimwidth($text, 0, 104, '…');
            ?>
            <tr>
                <?php if ($aut['owner']) : ?>
                    <td>
                        <?php if ($row['state'] === 'pending') : ?>
                            <input type="checkbox" class="form-check-input" data-aut-row disabled
                                aria-label="<?= h('公開対象に選択 ' . $excerpt) ?>"
                                value="<?= h($key . ':' . $row['basis']['revision']) ?>">
                        <?php else : ?>
                            <span aria-label="公開対象外">—</span>
                        <?php endif; ?>
                    </td>
                <?php endif; ?>
                <td class="text-break"><span class="aut-question-excerpt"><?= h($excerpt) ?></span>
                    <small class="d-block text-truncate text-body-secondary"><?= h($row['knowledge_name']) ?></small></td>
                <td><?= ($row['review']['decision'] ?? null) === 'PASS' ? '合格' : h($row['review']['decision'] ?? '—') ?></td>
                <td><?= h($stateLabels[$row['state']]) ?></td>
                <td><button type="button" class="btn btn-sm btn-outline-secondary" data-aut-detail
                    aria-controls="aut-question-<?= $key ?>" aria-expanded="false"
                    aria-label="<?= h('詳細 ' . $excerpt) ?>">詳細</button></td>
            </tr>
            <tr id="aut-question-<?= $key ?>" hidden>
                <td colspan="<?= $aut['owner'] ? 5 : 4 ?>" class="py-3">
                    <?= $this->element('aut_question_detail', compact('row', 'package', 'jst', 'url')) ?>
                </td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    </div>
    <?php if ($pages > 1) : ?>
        <nav aria-label="問題一覧のページ" class="d-flex flex-wrap gap-3 align-items-center">
            <?php if ($page > 1) : ?>
                <?= $this->Html->link('前の問題ページ', $jump(['aut_result' => $package['id'], 'aut_page' => $page - 1])) ?>
            <?php endif; ?>
            <span><?= $page ?> / <?= $pages ?>ページ</span>
            <?php if ($page < $pages) : ?>
                <?= $this->Html->link('次の問題ページ', $jump(['aut_result' => $package['id'], 'aut_page' => $page + 1])) ?>
            <?php endif; ?>
        </nav>
    <?php endif; ?>
<?php endif; ?>
</section>
