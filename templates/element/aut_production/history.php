<?php
use App\Service\Admin\AutProduction;
use App\Service\Content\Aut017Registration;

$publication = '/admin/quality?panel=aut';
?>
<p><?= $this->Html->link('問題公開管理（S051）へ', $publication) ?></p>
<?php if ($detail !== null) : ?>
    <?php
    $jst = static function (?string $value): string {
        return $value === null ? '—' : (new DateTimeImmutable($value, new DateTimeZone('UTC')))
            ->setTimezone(new DateTimeZone('Asia/Tokyo'))->format('Y-m-d H:i:s');
    };
    $result = $detail['result'] === null ? [] : json_decode($detail['result'], true, 64, JSON_THROW_ON_ERROR);
    $issuance = $detail['issued_conditions'] === null ? []
        : json_decode($detail['issued_conditions'], true, 64, JSON_THROW_ON_ERROR);
    $totals = Aut017Registration::displayCounts($result);
    $registered = $totals['registered'] ?? null;
    $hold = $issuance['publication_hold'] ?? null;
    $recovery = $issuance['recovery_check'] ?? null;
    $closed = $issuance['closed'] ?? null;
    ?>
    <section class="border rounded p-3 mb-3 text-break" aria-labelledby="aut-job-heading">
        <h2 class="h5" id="aut-job-heading">依頼 #<?= h($detail['id']) ?> の実行結果</h2>
        <p><?= h($detail['scheduled_on']) ?> <?= h($detail['cert_name']) ?> ／ <?= h($detail['exam_name']) ?>
            <?= h($detail['question_count']) ?>問（<?= h($label($detail['status'])) ?>）</p>
        <dl class="row mb-2">
            <dt class="col-sm-4">発行時の設定版</dt><dd class="col-sm-8">
                <?= $detail['issued_revision_no'] === null ? '—' : '第' . h($detail['issued_revision_no']) . '版' ?>
            </dd>
            <?php if (isset($issuance['confirmed_at'])) : ?>
                <dt class="col-sm-4">発行確認日時</dt>
                <dd class="col-sm-8"><?= h($jst($issuance['confirmed_at'])) ?> JST</dd>
            <?php elseif ($detail['status'] === 'ISSUING') : ?>
                <dt class="col-sm-4">Drive配布</dt><dd class="col-sm-8">確認待ち
                    <?= isset($issuance['delivery_error']) ? '（' . h($issuance['delivery_error']) . '）' : '' ?>
                </dd>
            <?php endif; ?>
            <dt class="col-sm-4">登録結果</dt><dd class="col-sm-8">
                <?php if ($detail['result_status'] === null) : ?>
                    <?= $detail['status'] === 'RECEIPT_PENDING' ? '受信確認待ち' : '記録なし' ?>
                <?php else : ?>
                    <?= h($label($detail['result_status'])) ?>（<?= h($jst($detail['processed_at'])) ?> JST）
                    <?php if (isset($result['aut017']) || $detail['result_status'] === 'REGISTERED') : ?>
                        <?= $this->Html->link('この登録結果をS051で開く', $publication
                            . '&aut_result=' . $detail['registration_result_id']) ?>
                    <?php endif; ?>
                <?php endif; ?>
            </dd>
            <dt class="col-sm-4">登録件数</dt><dd class="col-sm-8"><?= $registered === null ? '—' : h($registered) . '問' ?></dd>
            <?php if (isset($result['aut017'])) : ?>
                <?php foreach (['requested' => '予約数', 'produced' => '制作数', 'passed' => 'AI合格数',
                    'registration_held' => '登録保留数', 'held' => 'AI保留数', 'failed' => '不合格数', 'unproduced' => '未制作数'] as $key => $caption) : ?>
                    <dt class="col-sm-4"><?= h($caption) ?></dt>
                    <dd class="col-sm-8"><?= isset($totals[$key]) ? h($totals[$key]) . '問' : '—' ?></dd>
                <?php endforeach; ?>
            <?php endif; ?>
            <dt class="col-sm-4">登録エラー</dt>
            <dd class="col-sm-8"><?= h($result['error'] ?? $issuance['receipt_error'] ?? '—') ?></dd>
            <?php if ($recovery !== null) : ?>
                <dt class="col-sm-4">復旧照合</dt>
                <dd class="col-sm-8"><?= h(match ($recovery['state']) {
                    'ABSENT' => '未配布または提出なしを確認',
                    'CONFIRMED' => '発行原本とDriveの一致を確認',
                    default => '原本・成果物に未確認あり',
                }) ?>（<?= h($jst($recovery['at'])) ?> JST）
                    <?= h($recovery['reason'] ?? '') ?></dd>
            <?php endif; ?>
            <?php if ($closed !== null) : ?>
                <dt class="col-sm-4">終了理由</dt>
                <dd class="col-sm-8"><?= h($closed['reason']) ?>（管理者 #<?= h($closed['actor']) ?>、
                    <?= h($jst($closed['at'])) ?> JST）</dd>
            <?php endif; ?>
            <?php if (isset($issuance['comparison_recovery'])) :
                $comparison = $issuance['comparison_recovery']; ?>
                <dt class="col-sm-4">比較原本の再照合</dt>
                <dd class="col-sm-8">
                    <?= isset($comparison['artifacts']['production']) ? '確認済み原本を比較に利用' : '比較原本は未確認' ?>
                    <?= isset($comparison['missing']) ? '（未確認の提出あり）' : '' ?>
                    <?= h($comparison['reason'] ?? '') ?>（<?= h($jst($comparison['checked_at'])) ?> JST）
                </dd>
            <?php endif; ?>
            <?php if ($hold !== null) : ?>
                <dt class="col-sm-4"><?= $hold['active'] ? '公開保留中' : '公開保留を解除済み' ?></dt>
                <dd class="col-sm-8"><?= h($hold['reason']) ?>（管理者 #<?= h($hold['actor']) ?>、
                    <?= h($jst($hold['at'])) ?> JST）</dd>
            <?php endif; ?>
        </dl>
        <h3 class="h6">試行履歴（JST）</h3>
        <?php if ($detail['attempts'] === []) : ?>
            <p>試行の記録はありません。</p>
        <?php endif; ?>
        <ul class="list-unstyled">
            <?php foreach ($detail['attempts'] as $attempt) : ?>
                <li class="border-top py-2">
                    <strong>第<?= h($attempt['attempt_no']) ?>回</strong> <?= h($label($attempt['status'])) ?>
                    <?= (int)$attempt['id'] === (int)$detail['adopted_attempt_id'] ? '（採用）' : '' ?>
                    <div>開始 <?= h($jst($attempt['started_at'])) ?> ／ 終了 <?= h($jst($attempt['finished_at'])) ?></div>
                    <?php if ($attempt['error_details'] !== null) : ?>
                        <details>
                            <summary>試行エラーの詳細</summary>
                            <pre class="mb-0"><?= h($attempt['error_details']) ?></pre>
                        </details>
                    <?php endif; ?>
                </li>
            <?php endforeach; ?>
        </ul>
        <?php
        $decision = match (true) {
            $closed === null && in_array($recovery['state'] ?? '', ['ABSENT', 'UNCONFIRMED'], true)
                && $detail['registration_result_id'] === null
                => ['close', $detail['status'] === 'ISSUING' ? 'この日の発行確認待ちを終了' : 'この依頼を終了', true],
            $detail['result_status'] === 'REGISTERED' && isset($result['aut017']) => ($hold['active'] ?? false)
                ? ['release', '公開保留を解除', true] : ['hold', '依頼の未公開問題を一括保留', false],
            default => null,
        };
        ?>
        <?php if ($owner && $decision !== null) : ?>
            <?= $this->Form->create(null, ['url' => $path . '/' . $decision[0], 'class' => 'mb-3']) ?>
            <?= $this->Form->hidden('job', ['value' => $detail['id']]) ?>
            <?php if ($decision[2]) : ?>
                <?= $this->element('admin_reauth_reason', ['options' => ['label' => '理由', 'maxlength' => 255]]) ?>
                <?= $this->element('admin_reauth_button', [
                    'label' => $decision[1], 'target' => '制作依頼 #' . $detail['id'] . ' ／ ' . $detail['exam_name'],
                    'options' => ['class' => 'btn btn-outline-primary mt-2'],
                ]) ?>
            <?php else : ?>
                <?= $this->Form->control('reason', ['label' => '理由', 'maxlength' => 255, 'required' => true]) ?>
                <button class="btn btn-outline-primary mt-2" type="submit"><?= h($decision[1]) ?></button>
            <?php endif; ?>
            <?= $this->Form->end() ?>
        <?php endif; ?>
        <?php if ($owner && AutProduction::retryable($detail['status'])) : ?>
            <?= $this->Html->link('この依頼から再予約', $path . '?retry=' . $detail['id'], ['class' => 'btn btn-primary']) ?>
        <?php endif; ?>
    </section>
<?php endif; ?>
<h2 class="h5">発行履歴</h2>
<?php if ($jobs === []) : ?>
    <p>実行履歴はありません。</p>
<?php else : ?>
    <div class="table-responsive">
        <table class="table table-sm align-middle">
            <thead>
                <tr><th scope="col">制作日（JST）</th><th scope="col">資格・試験版</th>
                    <th scope="col">問題数</th><th scope="col">状態</th><th scope="col">依頼</th></tr>
            </thead>
            <tbody>
            <?php foreach (array_slice($jobs, 0, AutProduction::PAGE_SIZE) as $row) : ?>
                <tr>
                    <th scope="row"><?= h($row['scheduled_on']) ?></th>
                    <td class="text-break"><?= h($row['cert_name']) ?> ／ <?= h($row['exam_name']) ?></td>
                    <td><?= h($row['question_count']) ?>問</td>
                    <td><?= h($label($row['status'])) ?></td>
                    <td><?= $this->Html->link('#' . $row['id'], $url(['job' => $row['id'], 'page' => $page]),
                        ['aria-label' => '依頼 #' . $row['id'] . ' の詳細']) ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
<?php endif; ?>
<?= $this->element('aut_production/pagination', ['url' => $url, 'more' => count($jobs) > AutProduction::PAGE_SIZE, 'query' => []]) ?>
