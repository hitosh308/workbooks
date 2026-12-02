<?php $this->assign('title', 'ログイン・会員登録'); ?>
<h1>ログイン・会員登録</h1>
<?php if (!empty($notice)) : ?>
    <?= $this->element('ui/message', ['tone' => 'warning', 'message' => $notice]) ?>
<?php endif; ?>
<?php if ($signedIn) : ?>
    <?= $this->Form->postButton('ログアウト', '/account/logout', ['class' => 'btn btn-outline-secondary']) ?>
<?php elseif (!$enabled) : ?>
    <p>現在はゲストで学習できます。</p>
<?php elseif ($pending) : ?>
    <?= $this->Form->create(null, ['url' => '/account/login/consent']) ?>
    <p>会員登録を続けるには、利用規約とプライバシーポリシーを確認してください。</p>
    <ul>
        <?php foreach ($policies as $type => $policy) : ?>
            <li>
                <?= $this->Html->link(
                    $type === 'TERMS' ? '利用規約' : 'プライバシーポリシー',
                    '/account/login/policy/' . $policy['id'] . '/' . $policy['hash'],
                    ['target' => '_blank', 'rel' => 'noopener noreferrer'],
                ) ?>
                <?= h($policy['version']) ?>（<?= h((new DateTimeImmutable(
                    $policy['effective_from'],
                    new DateTimeZone('UTC'),
                ))->setTimezone(new DateTimeZone('Asia/Tokyo'))->format('Y年n月j日')) ?> 適用）
                <?= $this->Form->hidden('policy[]', ['value' => $policy['id']]) ?>
            </li>
        <?php endforeach; ?>
    </ul>
    <button class="btn btn-primary" name="consent" value="1">同意して続ける</button>
    <button class="btn btn-outline-secondary" name="consent" value="0">同意せず戻る</button>
    <?= $this->Form->end() ?>
<?php else : ?>
    <?= $this->Form->postButton('Googleで続ける', '/account/login/start', ['class' => 'btn btn-primary']) ?>
<?php endif; ?>
<p class="mt-3"><?= $this->Html->link('ホームに戻る', '/') ?></p>
