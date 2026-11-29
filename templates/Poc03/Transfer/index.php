<h1>ゲスト学習履歴の移行（検証用）</h1>
<?php if ($notice !== '') : ?>
    <p role="status"><?= h($notice) ?></p>
<?php endif; ?>
<?php foreach (
    [
    'fixture' => $guest === null ? '検証用ゲストデータを作成' : null,
    'login' => $member === null ? '検証用会員としてログイン' : null,
    'preview' => $member !== null && $guest !== null ? '移行対象を確認' : null,
    ] as $operation => $label
) : ?>
    <?php if ($label !== null) : ?>
        <?= $this->Form->create() ?>
        <?= $this->Form->hidden('operation', ['value' => $operation]) ?>
        <?= $this->Form->button($label) ?>
        <?= $this->Form->end() ?>
    <?php endif; ?>
<?php endforeach; ?>
<?php if ($preview !== null) : ?>
    <h2>移行対象 <?= h((string)array_sum($preview['counts'])) ?> 件</h2>
    <ul>
    <?php foreach (
    [
        'session' => '学習セッション', 'answer' => '回答履歴', 'bookmark' => 'ブックマーク',
        'test' => '実力テスト', 'setting' => '学習設定',
    ] as $kind => $label
) : ?>
        <li><?= h($label) ?> <?= h((string)($preview['counts'][$kind] ?? 0)) ?> 件</li>
    <?php endforeach; ?>
    </ul>
    <?= $this->Form->create() ?>
    <?= $this->Form->hidden('transfer_id', ['value' => $preview['id']]) ?>
    <?= $this->Form->hidden('digest', ['value' => $preview['digest']]) ?>
    <label><input type="checkbox" name="consent" value="yes"> この会員への移行に同意する</label>
    <?= $this->Form->button('移行する', ['name' => 'operation', 'value' => 'migrate']) ?>
    <?= $this->Form->button('スキップ', ['name' => 'operation', 'value' => 'skip']) ?>
    <?= $this->Form->end() ?>
<?php endif; ?>
