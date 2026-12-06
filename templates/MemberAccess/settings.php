<?php
$this->assign('title', '会員設定');
$toJst = static fn(string $utc): string => (new DateTimeImmutable($utc, new DateTimeZone('UTC')))
    ->setTimezone(new DateTimeZone('Asia/Tokyo'))->format('Y年n月j日 H:i');
?>
<div class="ui-reading account-page mx-auto">
    <h1>会員設定</h1>

    <section class="my-4">
        <h2 class="h4">会員情報</h2>
        <dl>
            <dt>登録メールアドレス</dt>
            <dd class="text-break"><?= h($account['email']) ?></dd>
            <dt>登録日時</dt>
            <dd><?= h($toJst($account['registered'])) ?>（日本時間）</dd>
            <?php foreach (['TERMS' => '利用規約', 'PRIVACY' => 'プライバシーポリシー'] as $kind => $label) : ?>
                <?php $policy = $policies[$kind]; ?>
                <dt><?= $this->Html->link(
                    $label,
                    '/account/login/policy/' . $policy['id'] . '/' . $policy['hash'],
                ) ?></dt>
                <?php if (isset($account['consents'][$kind])) : ?>
                    <?php $consent = $account['consents'][$kind]; ?>
                    <dd>同意済みの版 <?= h($consent['version']) ?> ／ <?= h($toJst($consent['at'])) ?>（日本時間）</dd>
                <?php endif; ?>
            <?php endforeach; ?>
        </dl>
    </section>

    <?= $this->element('analytics_consent') ?>

    <section class="my-4 account-caution">
        <h2 class="h4">退会</h2>
        <p><?= $this->Html->link('退会手続きの案内', '/account/withdrawal') ?></p>
    </section>
    <p><?= $this->Html->link('マイページに戻る', '/mypage') ?></p>
</div>
