<?php if ($panel === 'manual') : ?>
<h2 id="manual-reviews">問題版別レビュー</h2>
<?php if (!$reviews) : ?>
    <p>表示できるレビューはありません。</p>
<?php else : ?>
<?= $this->Form->create(null, ['url' => $url('/actions/approve')]) ?>
<fieldset>
<legend class="h6">操作対象のレビュー（1件以上）<?= $this->Ui->requiredBadge(group: true) ?></legend>
<?php foreach ($reviews as $r) :
    $id = (int)$r['id'];
    $record = $r['record'];
    $selected = [['selected[]' => (string)$id]];
    $warnItems = array_filter($r['items'], static fn(array $item): bool => $item['result'] === 'WARN' && !$item['resolved_at']);
    ?>
<fieldset class="border rounded p-3 mb-3" id="review-<?= $id ?>">
<legend class="float-none w-auto"><?= h($record['question_code'] . ' 第' . $record['version_no'] . '版') ?></legend>
<label><input type="checkbox" name="selected[]" value="<?= $id ?>"
    data-reauth-item="<?= h($record['question_code'] . ' 第' . $record['version_no'] . '版（レビュー #' . $id . '）') ?>">
    レビュー #<?= $id ?> を選択</label>
<p><?= $this->element('admin_status', ['status' => $r['status']]) ?> · <?= h($record['certification'] . ' / ' . $record['exam'] . ' · ' . $r['result'] . ' · ' . $record['score'] . '点') ?></p>
<?php if ($r['question_group'] !== null) : ?>
    <?php $questionGroup = $r['question_group']; ?>
    <p><?= $this->Html->link('大問 ' . $questionGroup['code'] . ' の全体プレビュー', '/admin/questions/groups/' . $questionGroup['id']) ?>
        · 第<?= h($questionGroup['version_no']) ?>版 · 小問 <?= h($questionGroup['position']) ?> / <?= h($questionGroup['member_count']) ?>
        · <?= $this->Html->link('この大問のレビューを表示', $url(changes: ['question_group' => $questionGroup['id']])) ?></p>
    <p>SHARED_MATERIALでは、共通資料と対象の小問だけで解答できること、先行小問の解説から後続小問の正解が分からないことを確認してください。</p>
<?php endif; ?>
<p>検証日時 <?= h(gmdate('Y-m-d H:i:s', strtotime($r['reviewed_at'] . ' UTC') + 32400)) ?> JST · <?= h($r['rule_version']) ?></p>
<?php if (!$r['configured']) : ?><p class="alert alert-warning">この資格・試験版の評価基準は未設定です。承認・公開は保留です。</p><?php endif; ?>
<span>問題版ハッシュ</span> <code class="text-break"><?= h($record['content_hash']) ?></code>
<p>モデル <?= h($r['model_name'] ?? '記録なし') ?> · 独立解答 <?= h(implode('、', $record['blind_answer_ids'])) ?></p>
<p>収録適合性 <?= h($record['suitability_evidence'] ?? '未検証') ?></p>
<p>重大不備 <?= h(implode('、', $record['major_defects']) ?: '記録なし') ?></p>
<?php if ($warnItems && $r['status'] === 'REVIEWING') : ?>
<fieldset>
<legend class="h6">警告の処理時に対象の警告を1件選択<?= $this->Ui->requiredBadge($selected, group: true) ?></legend>
<?php endif; ?>
<dl><?php foreach ($r['items'] as $item) : ?>
<dt><?= h($item['check_code']) ?> · <?= $this->element('admin_status', ['status' => $item['result']]) ?></dt>
<dd><?= h($item['findings']) ?> <?= h(implode('、', json_decode($item['evidence'], true) ?? [])) ?> <?= h($item['resolution']) ?>
<?php if ($item['resolved_at']) : ?>
管理者 #<?= (int)$item['resolved_by'] ?> · <?= h(gmdate('Y-m-d H:i:s', strtotime($item['resolved_at'] . ' UTC') + 32400)) ?> JST
<?php endif; ?>
<?php if ($item['result'] === 'WARN' && !$item['resolved_at']) : ?>
<label><input type="radio" name="item[<?= $id ?>]" value="<?= (int)$item['id'] ?>"> この警告を処理</label>
<?php endif; ?></dd>
<?php endforeach; ?></dl>
<?php if ($warnItems && $r['status'] === 'REVIEWING') : ?></fieldset><?php endif; ?>
<input type="hidden" name="revision[<?= $id ?>]" value="<?= h($r['revision']) ?>">
<?php if ($r['status'] === 'VERIFIED') : ?>
<p class="mb-1">選択セットを承認する場合</p>
<label><input type="checkbox" name="parents[<?= $id ?>]" value="1"> 記載の資格・試験版が下書きなら、このセットと一緒に初公開する<?= $r['approval_requires_parent'] ? $this->Ui->requiredBadge($selected) : '' ?></label><br>
<?php if ($record['scope_only']) : ?>
<label><input type="checkbox" name="change[<?= $id ?>]" value="ADD"> 同じ公開版をこの試験版に追加する。別の試験版の学習履歴は継承しない<?= $this->Ui->requiredBadge($selected) ?></label>
<input type="hidden" name="prior[<?= $id ?>]" value="0"><input type="hidden" name="inherit[<?= $id ?>]" value="0">
<?php elseif ($r['inclusion_state']['current_version']) : ?>
<p>現在の有効収録は第<?= (int)$r['inclusion_state']['current_no'] ?>版（問題版ID <?= (int)$r['inclusion_state']['current_version'] ?>）です。<br><code class="text-break"><?= h($r['inclusion_state']['current_hash']) ?></code></p>
<label>確認した置換前の問題版ID<?= $this->Ui->requiredBadge($selected) ?> <input type="number" min="1" name="prior[<?= $id ?>]"></label>
<label>修正区分<?= $this->Ui->requiredBadge($selected) ?> <select name="change[<?= $id ?>]"><option value="">選択</option><option value="MINOR">軽微</option><option value="SCORING">採点影響</option></select></label>
<label>過去の学習履歴<?= $this->Ui->requiredBadge($selected) ?> <select name="inherit[<?= $id ?>]"><option value="">選択</option><option value="0">継承しない</option><option value="1">継承する</option></select></label>
<?php elseif ($r['can_publish_initially']) : ?>
<?php if ($r['predecessor_version_id'] !== null) : ?>
<p>制作時の改訂 <?= h($r['change_type']) ?> · 前版ID <?= (int)$r['predecessor_version_id'] ?> · <?= h($r['change_reason']) ?></p>
<?php endif; ?>
<label><input type="checkbox" name="change[<?= $id ?>]" value="INITIAL"> この版を初公開する（履歴継承なし）<?= $this->Ui->requiredBadge($selected) ?></label>
<input type="hidden" name="prior[<?= $id ?>]" value="0"><input type="hidden" name="inherit[<?= $id ?>]" value="0">
<?php else : ?>
<p class="alert alert-warning">初公開には、公開履歴のない問題の最新版を選択してください。</p>
<?php endif; ?>
<?php endif; ?>
</fieldset>
<?php endforeach; ?>
</fieldset>
<?= $this->element('admin_reauth_reason', ['options' => ['label' => '確認内容・操作理由', 'maxlength' => 500]]) ?>
<?php foreach ([
    '警告の処理' => ['resolve' => '解消済みの警告を記録', 'accept-warn' => '理由を記録して警告を承認'],
    '検証と承認' => ['verify' => '品質を検証', 'approve' => '選択セットを承認'],
    '公開状態の変更' => ['draft' => '下書きに戻す', 'republish' => '再公開', 'archive' => 'アーカイブ'],
] as $groupLabel => $actions) : ?>
    <fieldset class="admin-quality-actions">
        <legend><?= h($groupLabel) ?></legend>
        <?php foreach ($actions as $op => $label) : ?>
            <?= $this->element('admin_reauth_button', [
                'label' => $label, 'options' => [
                    'class' => in_array($op, ['archive', 'draft'], true) ? 'btn btn-outline-danger' : 'btn btn-outline-primary',
                    'formaction' => $url('/actions/' . $op),
                ],
            ]) ?>
        <?php endforeach; ?>
    </fieldset>
<?php endforeach; ?>
<?= $this->Form->end() ?>
<?php endif; ?>
<?php if (count($reviews) === 100) : ?>
<?= $this->Html->link('以前のレビュー', $url(changes: ['before_review' => (int)end($reviews)['id']], anchor: '#manual-reviews')) ?>
<?php endif; ?>
<?php elseif ($panel === 'history') : ?>
<h2 id="approval-sets">承認セットの公開</h2>
<?= $this->Form->create(null, ['url' => '/admin/quality#approval-sets', 'type' => 'get']) ?>
<?php foreach (['panel' => 'history'] + array_diff_key($context, ['group' => true]) as $name => $value) : ?>
    <?= $this->Form->hidden($name, ['value' => $value]) ?>
<?php endforeach; ?>
<?= $this->Ui->adminControl('group', ['label' => '承認セットID', 'value' => $group, 'required' => true]) ?>
<button class="btn btn-outline-primary">承認した内訳を表示</button>
<?= $this->Form->end() ?>
<?php if ($group && !$members) : ?><p>表示対象にこの承認セットはありません。</p><?php endif; ?>
<?php if ($members) : ?>
<ul><?php foreach ($members as $member) :
    $decision = json_decode($member['reason'], true);
    ?>
<li><?= h($member['certification'] . ' / ' . $member['exam'] . ' · ' . $member['code'] . ' 第' . $member['version_no'] . '版') ?>
 · レビュー #<?= (int)$member['review_id'] ?> · <?= $decision['change'] === 'INITIAL' ? '初公開' : h($decision['change']) ?> · <?= $decision['inherit'] === '1' ? '履歴継承あり' : '履歴継承なし' ?> · <?= h($decision['reason']) ?><br>
<?php if (isset($decision['production_revision'])) :
    $production = $decision['production_revision'];
    ?>
制作時の改訂 <?= h($production['change_type']) ?> · 前版ID <?= (int)$production['predecessor_version_id'] ?> · <?= h($production['change_reason']) ?><br>
<?php endif; ?>
<code class="text-break"><?= h($member['digest']) ?></code>
<?php if ($member['question_group'] !== null) : ?>
    <?= $this->Html->link('大問 ' . $member['question_group']['code'], '/admin/questions/groups/' . $member['question_group']['id']) ?>
<?php endif; ?>
</li>
<?php endforeach; ?></ul>
<?php if ($initialBlocked) : ?>
<p class="alert alert-warning">承認後に問題の最新版または公開履歴が変わったため、このセットは公開できません。</p>
<?php else : ?>
<?= $this->Form->create(null, ['url' => $url('/actions/publish')]) ?>
<?= $this->Form->hidden('group', ['value' => $group]) ?>
<?= $this->element('admin_reauth_reason', ['options' => ['label' => '公開理由', 'maxlength' => 500]]) ?>
<?= $this->element('admin_reauth_button', [
    'label' => '承認セットを公開', 'target' => '承認セット ' . $group . ' ／ ' . count($members) . '件',
    'options' => ['class' => 'btn btn-primary my-2'],
]) ?>
<?= $this->Form->end() ?>
<?php endif; ?>
<?php endif; ?>
<h2 id="publication-history">公開操作の監査履歴<?= $scope === null ? '' : '（全対象）' ?></h2>
<ul><?php foreach ($events as $event) :
    $details = json_decode((string)$event['reason'], true);
    $reason = is_array($details) ? ($details['reason'] ?? '') : $event['reason'];
    $groupUrl = $event['aut_group']
        ? '/admin/quality?aut_group=' . $event['approval_group_uuid'] . '#aut-publication'
        : '/admin/quality?group=' . $event['approval_group_uuid'] . '#approval-sets';
    ?>
<li><?= h(gmdate('Y-m-d H:i:s', strtotime($event['created'] . ' UTC') + 32400)) ?> JST ·
<?= h($event['action'] . ' · ' . $event['target_type'] . ' #' . $event['target_id'] . ' · ' . $event['previous_status'] . ' → ' . $event['new_status']) ?> ·
管理者 #<?= (int)$event['admin_id'] ?> <?php if ($event['approval_group_uuid']) : ?><?= $this->Html->link('承認セット ' . $event['approval_group_uuid'], $groupUrl) ?><?php endif; ?> <?= h($reason) ?></li>
<?php endforeach; ?></ul>
<?php if (count($events) === 100) : ?>
<?= $this->Html->link('以前の監査履歴', $url(changes: ['panel' => 'history', 'before_event' => (int)end($events)['id']], anchor: '#publication-history')) ?>
<?php endif; ?>
<?php else : ?>
<h2>問題版別レビュー履歴</h2>
<?php if (!$reviews) : ?><p>表示できるレビューはありません。</p><?php endif; ?>
<ul>
<?php foreach ($reviews as $review) :
    $record = $review['record'];
    ?>
    <li><?= $this->Html->link(
        $record['question_code'] . ' 第' . $record['version_no'] . '版（レビュー #' . (int)$review['id'] . '）',
        $url(changes: ['panel' => 'manual'], anchor: '#review-' . (int)$review['id']),
    ) ?> · <?= h($record['certification'] . ' / ' . $record['exam']) ?>
        · <?= $this->element('admin_status', ['status' => $review['result']]) ?>
        · <?= $this->element('admin_status', ['status' => $review['status']]) ?>
        · <?= h(gmdate('Y-m-d H:i:s', strtotime($review['reviewed_at'] . ' UTC') + 32400)) ?> JST</li>
<?php endforeach; ?>
</ul>
<?php if (count($reviews) === 100) : ?>
    <?= $this->Html->link('以前のレビュー', $url(changes: ['before_review' => (int)end($reviews)['id']])) ?>
<?php endif; ?>
<?php endif; ?>
