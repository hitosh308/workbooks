<?php
$this->assign('title', 'ゲストの学習履歴を引き継ぐ');
?>
<div class="ui-reading account-page account-panel mx-auto" data-actor-context="<?= h($actorContext ?? '') ?>">
    <h1>ゲストの学習履歴を引き継ぐ</h1>
    <?php if (isset($conflict)) : ?>
        <?= $this->element('ui/message', ['tone' => 'warning', 'message' => $conflict]) ?>
        <?= $this->Html->link('最新の履歴を確認する', '/account/history-migration?' . http_build_query([
            'return_to' => $returnTo,
        ]), ['class' => 'btn btn-primary']) ?>
        <?= $this->Html->link('今は引き継がない', $returnTo, ['class' => 'btn btn-outline-secondary']) ?>
    </div>
    <?php return; endif; ?>
    <?php if (isset($retry)) : ?>
        <?= $this->element('ui/message', ['tone' => 'warning', 'message' => $retry]) ?>
    <?php else : ?>
        <p>このブラウザーに保存された学習履歴を、ログイン中のアカウントへ引き継げます。</p>
        <dl class="account-counts">
            <dt>回答履歴</dt><dd><?= h($preview['counts']['answers']) ?>件</dd>
            <dt>演習履歴</dt><dd><?= h($preview['counts']['sessions']) ?>件</dd>
            <?php if ($preview['counts']['tests'] > 0) : ?>
                <dt>うち実力テスト</dt><dd><?= h($preview['counts']['tests']) ?>件</dd>
            <?php endif; ?>
            <dt>中断中の演習</dt><dd><?= h($preview['paused']) ?>件</dd>
            <dt>ブックマーク</dt><dd><?= h($preview['counts']['bookmarks']) ?>件</dd>
            <dt>学習設定</dt><dd><?= h($preview['preferences']) ?>件</dd>
        </dl>
        <p>保存期限は<?= h((new DateTimeImmutable($preview['expires_at']))
            ->setTimezone(new DateTimeZone('Asia/Tokyo'))->format('Y年m月d日 H:i')) ?>（日本時間）です。</p>
    <?php endif; ?>
    <?= $this->Form->create(null, ['url' => '/account/history-migration']) ?>
    <?= $this->Form->hidden('return_to', ['value' => $returnTo]) ?>
    <?= $this->Form->hidden('snapshot_id', ['value' => $preview['snapshot_id']]) ?>
    <?= $this->Form->hidden('operation_id', ['value' => $operation['operation_id']]) ?>
    <?= $this->Form->hidden('operation_context', ['value' => $operation['operation_context']]) ?>
    <?= $this->Form->button(isset($retry) ? '同じ操作を再送する' : '学習履歴を引き継ぐ', [
        'name' => 'consent', 'value' => 'true', 'class' => 'btn btn-primary',
    ]) ?>
    <?= $this->Html->link('今は引き継がない', $returnTo, ['class' => 'btn btn-outline-secondary']) ?>
    <?= $this->Form->end() ?>
</div>
