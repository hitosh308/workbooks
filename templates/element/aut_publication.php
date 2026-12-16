<?php
use App\Service\Content\AutPublication;
use App\Service\Question\QuestionMarkdown;

$package = $aut['package'];
$receipts = array_column($aut['receipts'], null, 'id');
if ($package !== null && !isset($receipts[$package['id']])) {
    $receipts = [$package['id'] => $package] + $receipts;
}
$rows = $aut['rows'];
$receipt = $aut['receipt'];
$counts = $aut['counts'];
$page = $aut['page'];
$owner = $aut['owner'];
$base = '/admin/quality';
$jump = static fn(array $query): string => $url(changes: $query, anchor: '#aut-publication');
$jst = static fn(string $utc): string => (new DateTimeImmutable($utc, new DateTimeZone('UTC')))
    ->setTimezone(new DateTimeZone('Asia/Tokyo'))->format('Y-m-d H:i:s T');
?>
<section class="my-4" id="aut-publication" aria-labelledby="aut-publication-title">
<h2 id="aut-publication-title">自動作問の登録結果・承認</h2>
<?php if ($autApproval !== null) : ?>
    <div class="alert alert-success" role="status">
        <?= count($autApproval['members']) ?>件を公開しました。承認セット <code><?= h($autApproval['group']) ?></code>
        · 管理者 #<?= (int)$autApproval['admin'] ?> · <?= h($jst($autApproval['created'])) ?>
        <ul class="mb-0">
        <?php foreach ($autApproval['members'] as $member) : ?>
            <li><?= h($member['code']) ?> 第<?= (int)$member['version'] ?>版
                · 収録 #<?= (int)$member['inclusion'] ?> · 採用レビュー #<?= (int)$member['review'] ?></li>
        <?php endforeach; ?>
        </ul>
    </div>
<?php endif; ?>
<?php if ($receipts) : ?>
    <?= $this->Form->create(null, ['url' => $base . '#aut-publication', 'type' => 'get']) ?>
    <?php foreach (array_diff_key($context, ['aut_result' => true, 'aut_page' => true, 'aut_group' => true]) as $name => $value) : ?>
        <?= $this->Form->hidden($name, ['value' => $value]) ?>
    <?php endforeach; ?>
    <?= $this->Ui->adminControl('aut_result', [
        'type' => 'select', 'label' => '制作依頼・登録パッケージ', 'value' => $package['id'] ?? null,
        'options' => array_column(array_map(static fn($r) => $r + ['label' =>
            ($r['request_id'] ?? '制作依頼ID不明') . ' · ' . ($r['package_id'] ?? 'パッケージID不明')
            . ' · ' . $jst($r['processed_at'])], $receipts), 'label', 'id'),
        ]) ?>
    <?php if ($this->request->getQuery('aut_before')) : ?>
        <?= $this->Html->link('最新の登録結果へ', $jump(['aut_before' => null, 'aut_result' => null,
            'aut_page' => null, 'aut_group' => null])) ?>
    <?php endif; ?>
    <button class="btn btn-outline-primary btn-sm my-2">登録結果を表示</button>
    <?= $this->Form->end() ?>
    <?php if ($aut['older']) : ?>
        <?= $this->Html->link('以前の登録結果', $jump(['aut_before' => $aut['older'], 'aut_result' => null, 'aut_page' => null, 'aut_group' => null])) ?>
    <?php endif; ?>
<?php endif; ?>
<?php if ($package === null) : ?>
    <p>自動制作の登録結果はありません。</p>
<?php else : ?>
    <p>
        <?= h($package['request_id'] ?? '制作依頼ID不明') ?> ·
        <?= h($jst($package['processed_at'])) ?> · <?= h($package['status']) ?>
        <?php if ($receipt !== null) : ?>
            · <?= h($receipt['certification'] . ' / ' . $receipt['exam']) ?> · <?= h($receipt['rule_version']) ?>
        <?php endif; ?>
    </p>
    <?php if ($package['package_id']) : ?>
        <p>パッケージ <code class="text-break"><?= h($package['package_id']) ?></code></p>
    <?php endif; ?>
    <?php if (isset($receipt['quality_summary'])) : ?>
        <p>重大不備の検出 <?= (int)$receipt['quality_summary']['detected_major_defects'] ?>件
            · 合格・登録候補への残存 0件 · 公開候補は承認時に再確認</p>
    <?php endif; ?>
    <p>登録 <?= $receipt === null ? array_sum($counts) : count($receipt['reviews']) ?>件 · 公開済み <?= $counts['published'] ?>件
        · 公開承認待ち <?= $counts['pending'] ?>件 · 保留 <?= $counts['held'] ?>件</p>
    <?php if ($aut['issue']) : ?><p class="alert alert-warning"><?= h($aut['issue']) ?></p><?php endif; ?>
    <?php if ($package['status'] !== 'REGISTERED') : ?>
        <p>処理結果 <?= h(json_decode($package['result'], true)['error'] ?? $package['status']) ?></p>
    <?php endif; ?>
<?php endif; ?>
<?php if (!$owner && $rows) : ?><p>承認・公開の操作にはオーナー権限が必要です。</p><?php endif; ?>
<?php if ($rows) : ?>
    <?php
    $canSelect = $owner && in_array('pending', array_column($rows, 'state'), true);
    if ($canSelect) :
        $this->Html->script('aut-publication', ['block' => true, 'defer' => true]);
        echo $this->Form->create(null, ['url' => $url('/aut/publish'), 'id' => 'aut-approve-form']);
        echo $this->Form->hidden('result', ['value' => $package['id']]);
        ?>
        <fieldset>
        <legend class="h6">公開対象の問題版（1件以上）<?= $this->Ui->requiredBadge(group: true) ?></legend>
        <label data-aut-select-all hidden><input type="checkbox"> このページの公開承認待ちをすべて選択</label>
    <?php endif; ?>
    <?php foreach ($rows as $row) :
        $id = (int)$row['question_version_id'];
        $review = $row['review'];
        $item = $row['item'];
        $content = $row['content'];
        $selectable = $canSelect && $row['state'] === 'pending';
        $selection = $id . ':' . ($row['basis']['revision'] ?? '');
        $selected = [['selected[]' => $selection]];
        ?>
        <fieldset class="border rounded p-3 mb-3">
            <legend class="float-none w-auto fs-5"><?= h($row['question_code']) ?> 第<?= (int)$row['version_no'] ?>版</legend>
            <?php if ($selectable) : ?>
                <label>
                    <input type="checkbox" name="selected[]" value="<?= h($selection) ?>">
                    公開対象に選択
                </label>
            <?php endif; ?>
            <p>
                <?= h($row['certification'] . ' / ' . $row['exam']) ?> · 収録 #<?= (int)$row['exam_question_id'] ?> ·
                <?= $this->element('admin_status', ['status' => $row['status']]) ?> /
                <?= $this->element('admin_status', ['status' => $row['inclusion_status']]) ?> ·
                <?= h(['published' => '公開済み', 'pending' => '公開承認待ち', 'held' => '保留'][$row['state']]) ?>
                <?php if ($review) : ?>
                    <?= isset($review['score']) ? '· ' . (int)$review['score'] . '点' : '· 必須8項目' ?> · <?= h($review['decision']) ?>
                    · レビュー <?= h($jst($review['reviewed_at'])) ?>
                <?php endif; ?>
            </p>
            <?php if ($row['blocked']) : ?><p class="alert alert-warning"><?= h($row['blocked']) ?></p><?php endif; ?>
            <?php if ($row['prior_id'] && (int)$row['prior_id'] !== $id) : ?>
                <p>置換前の有効収録 第<?= (int)$row['prior_no'] ?>版（問題版 #<?= (int)$row['prior_id'] ?>）</p>
            <?php endif; ?>
            <?php if ($row['predecessor_version_id'] !== null) : ?>
                <p>制作時の前版 #<?= (int)$row['predecessor_version_id'] ?> ·
                    <?= h(['MINOR' => '軽微修正', 'SCORING' => '採点影響修正'][$row['change_type']] ?? $row['change_type']) ?>
                    · <?= h($row['change_reason']) ?></p>
            <?php endif; ?>
            <?php if ($selectable && $row['prior_id']) : ?>
                <label><input type="checkbox" name="replace[<?= $id ?>]" value="1"> 表示の有効収録を置換する<?= $this->Ui->requiredBadge($selected) ?></label>
                <?php if ($row['change_type'] === 'MINOR') : ?>
                    <label>学習履歴の継承<?= $this->Ui->requiredBadge($selected) ?> <select name="inherit[<?= $id ?>]">
                        <option value="">選択</option><option value="0">継承しない</option><option value="1">継承する</option>
                    </select></label>
                <?php else : ?>
                    <p>採点影響修正のため履歴継承はできません。</p>
                    <input type="hidden" name="inherit[<?= $id ?>]" value="0">
                <?php endif; ?>
            <?php endif; ?>
            <?php if ($selectable && in_array('DRAFT', [$row['cert_status'], $row['exam_status']], true)) : ?>
                <p><label><input type="checkbox" name="parents[<?= $id ?>]" value="1"> 表示の下書き資格・試験版も初公開する<?= $this->Ui->requiredBadge($selected) ?></label></p>
            <?php endif; ?>
            <details>
                <summary>問題・解説・根拠資料・登録前レビューを確認</summary>
                <p class="mt-2"><?= nl2br(h($content['body'])) ?></p>
                <ol>
                <?php foreach ($content['choices'] as $choice) : ?>
                    <li><?= h($choice['code']) ?> · <?= h($choice['body']) ?>
                        <?= $choice['is_correct'] ? '（正解）' : '' ?><br><?= h($choice['explanation']) ?></li>
                <?php endforeach; ?>
                </ol>
                <p>解説 <?= nl2br(h($content['explanation'])) ?></p>
                <p>根拠資料<?= $item ? '（登録前レビュー時）' : '' ?></p>
                <ul>
                <?php foreach ($item['sources'] ?? $content['sources'] as $source) : ?>
                    <li><?= h($source['code'] . ' · ' . $source['reference_location'] . ' · ' . $source['purpose']) ?>
                        <?php if (isset($source['url']) && QuestionMarkdown::isAllowedLink($source['url'])) : ?>
                            <?= $this->Html->link('根拠資料を開く', $source['url'], ['target' => '_blank', 'rel' => 'noopener noreferrer']) ?>
                        <?php endif; ?>
                    </li>
                <?php endforeach; ?>
                </ul>
                <?php if ($review && $item) :
                    $choiceCodes = array_column($item['neutral_mapping']['choices'], 'code', 'id');
                    $answer = array_map(static fn($key) => $choiceCodes[$key] ?? $key, $review['independent_answer_ids']);
                    ?>
                    <p>独立解答 <?= h(implode('、', $answer)) ?> · <?= h($jst($review['answered_at'])) ?></p>
                    <p>制作ID <?= h($row['production_id']) ?> · 改訂 <?= (int)$row['production_revision'] ?>
                        · 作問 <?= h($review['author']['id']) ?> · レビュー <?= h($review['reviewer']['id']) ?>
                        · 自動登録 <?= h($package['actor']) ?></p>
                    <p>収録適合性 <?= h($review['suitability_evidence']) ?></p>
                    <details>
                    <?php if (isset($review['recommendations'])) : ?>
                        <summary>必須8項目・推奨事項・改訂証跡</summary>
                        <pre class="text-wrap"><?= h(json_encode([
                            'checks' => $review['checks'], 'recommendations' => $review['recommendations'],
                            'history' => $item['history'], 'comparison_sha256' => $item['comparison_sha256'],
                            'sources' => $item['sources'],
                        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)) ?></pre>
                    <?php else : ?>
                        <summary>7項目の評価・正式14チェック・NG-01〜10・改訂証跡</summary>
                        <pre class="text-wrap"><?= h(json_encode([
                            'ratings' => $review['ratings'], 'checks' => $review['checks'],
                            'critical_findings' => $review['critical_findings'], 'major_defects' => $review['major_defects'],
                            'history' => $item['history'], 'duplicate_checks' => $item['duplicate_checks'],
                            'sources' => $item['sources'],
                        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)) ?></pre>
                    <?php endif; ?>
                    </details>
                <?php endif; ?>
            </details>
        </fieldset>
    <?php endforeach; ?>
    <?php if ($canSelect) : ?>
        </fieldset>
        <?= $this->Ui->adminControl('current', ['label' => '本人のパスワード', 'type' => 'password',
            'required' => true, 'autocomplete' => 'current-password', 'id' => 'aut-current']) ?>
        <button class="btn btn-primary my-2">承認・公開</button>
        <?= $this->Form->end() ?>
    <?php endif; ?>
    <?php foreach ($rows as $row) :
        $maintenance = $row['maintenance'];
        if ($maintenance === null) {
            continue;
        }
        ?>
        <details class="mb-3">
            <summary><?= h($row['question_code']) ?> 第<?= (int)$row['version_no'] ?>版の停止後の管理</summary>
            <?= $this->Form->create(null, ['url' => $url('/aut/republish')]) ?>
            <?= $this->Form->hidden('result', ['value' => $package['id']]) ?>
            <input type="hidden" name="selected[]" value="<?= $maintenance['id'] ?>">
            <input type="hidden" name="revision[<?= $maintenance['id'] ?>]" value="<?= h($maintenance['revision']) ?>">
            <?= $this->Ui->adminControl('reason', ['label' => '停止後の操作理由', 'required' => true, 'maxlength' => 500,
                'id' => 'aut-reason-' . $maintenance['id']]) ?>
            <?= $this->Ui->adminControl('current', ['label' => '本人のパスワード', 'type' => 'password', 'required' => true,
                'id' => 'aut-current-' . $maintenance['id']]) ?>
            <button class="btn btn-outline-primary my-2">再公開</button>
            <?php if ($row['status'] === 'SUSPENDED') : ?>
                <button class="btn btn-outline-danger my-2" formaction="<?= h($url('/aut/archive')) ?>">アーカイブ</button>
            <?php endif; ?>
            <?= $this->Form->end() ?>
        </details>
    <?php endforeach; ?>
    <?php $paging = ['aut_result' => $package['id'], 'aut_before' => $this->request->getQuery('aut_before')]; ?>
    <?php if ($page > 1) : ?>
        <?= $this->Html->link('前の問題ページ', $jump($paging + ['aut_page' => $page - 1])) ?>
    <?php endif; ?>
    <?php if ($page * AutPublication::PAGE_SIZE < array_sum($counts)) : ?>
        <?= $this->Html->link('次の問題ページ', $jump($paging + ['aut_page' => $page + 1])) ?>
    <?php endif; ?>
<?php endif; ?>
</section>
