<?php
$operations = [
    'NEW' => ['新規', 'text-bg-success'],
    'UPDATE' => ['更新', 'text-bg-primary'],
    'UNCHANGED' => ['変更なし', 'text-bg-light'],
    'ERROR' => ['エラー', 'text-bg-danger'],
];
[$operation, $badge] = $operations[$detail['operation']];
$destinations = [
    'MASTER' => 'マスターへ直接反映',
    'DRAFT' => '表示情報の下書き',
    'AUT_APPROVED' => '承認済みの作問設定',
    'AUT_PENDING' => '未承認の作問設定候補・予約不可',
];
$destination = $destinations[$detail['destination']] ?? '未確定';
$format = static fn(mixed $value): string => json_encode(
    $value,
    JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_PRETTY_PRINT,
);
?>
<details class="admin-action text-break mb-2" data-path="<?= h($detail['path']) ?>"
    <?= $detail['operation'] === 'ERROR' || $detail['destination'] === 'AUT_PENDING' ? 'open' : '' ?>>
    <summary class="text-break">
        <span class="badge <?= h($badge) ?>"><?= h($operation) ?></span>
        <?php if ($detail['warnings']) : ?>
            <span class="badge text-bg-warning">警告 <?= count($detail['warnings']) ?>件</span>
        <?php endif; ?>
        <?php if ($detail['holds']) : ?>
            <span class="badge text-bg-light">公開保留</span>
        <?php endif; ?>
        <?php if ($detail['code'] !== '') : ?>
            <code><?= h($detail['code']) ?></code>
        <?php endif; ?>
        <?= h($detail['name'] ?? '') ?>
        <span class="small">（<?= h($destination) ?>）</span>
        <code class="small"><?= h($detail['path'] === '' ? 'JSON全体' : $detail['path']) ?></code>
    </summary>
    <div class="mt-2">
        <?php if ($detail['errors']) : ?>
            <ul class="text-danger">
                <?php foreach ($detail['errors'] as $error) : ?>
                    <li><?= h($error['reason']) ?> <code><?= h($error['rule']) ?></code>
                        <?php if (isset($error['byte_offset'])) : ?>
                            （先頭から <?= h($error['byte_offset']) ?> バイトの位置）
                        <?php endif; ?>
                    </li>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>
        <?php foreach (['warnings' => '警告', 'holds' => '公開保留理由'] as $key => $label) : ?>
            <?php if ($detail[$key]) : ?>
                <p class="fw-semibold mb-1"><?= h($label) ?></p>
                <ul>
                    <?php foreach ($detail[$key] as $message) : ?>
                        <li><?= h($message) ?></li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>
        <?php endforeach; ?>
        <?php if (isset($detail['relation_owner'])) : ?>
            <p class="fw-semibold mb-1">関連元</p>
            <?= $this->element('catalog_integrated_scope', ['scope' => $detail['relation_owner']]) ?>
        <?php endif; ?>
        <?php if ($detail['impact']) : ?>
            <p class="fw-semibold mb-1">共有先・公開影響</p>
            <ul>
                <?php foreach ($detail['impact'] as $scope) : ?>
                    <li><?= $this->element('catalog_integrated_scope', compact('scope')) ?></li>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>
        <?php foreach ($detail['changes'] as $field => $values) : ?>
            <section class="border-top pt-2 mt-2">
                <h4 class="h6"><code><?= h($field) ?></code></h4>
                <dl class="row g-2 mb-0">
                    <div class="col-6">
                        <dt class="small">変更前</dt>
                        <dd class="mb-0">
                            <?php if ($detail['operation'] === 'NEW') : ?>
                                <span class="small">未登録</span>
                            <?php else : ?>
                                <pre class="mb-0 text-break" style="white-space: pre-wrap"><?= h($format($values['before'])) ?></pre>
                            <?php endif; ?>
                        </dd>
                    </div>
                    <div class="col-6">
                        <dt class="small">変更後</dt>
                        <dd class="mb-0">
                            <pre class="mb-0 text-break" style="white-space: pre-wrap"><?= h($format($values['after'])) ?></pre>
                        </dd>
                    </div>
                </dl>
            </section>
        <?php endforeach; ?>
    </div>
</details>
