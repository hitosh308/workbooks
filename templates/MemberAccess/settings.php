<?php
$this->assign('title', '会員設定');
$toJst = static fn(string $utc): string => (new DateTimeImmutable($utc, new DateTimeZone('UTC')))
    ->setTimezone(new DateTimeZone('Asia/Tokyo'))->format('Y年n月j日 H:i');
$this->Html->script('analytics-consent', ['block' => true, 'defer' => true]);
?>
<div class="ui-reading">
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

    <section class="my-4">
        <h2 class="h4">アクセス解析</h2>
        <p>アクセス解析への同意は任意です。設定にかかわらず学習できます。現在、アクセス解析は準備中です。</p>
        <?= $this->Form->create(null, [
            'id' => 'analytics-consent',
            'url' => '/api/v1/analytics-consent',
            'data-actor' => $actorContext,
        ]) ?>
        <fieldset disabled>
            <legend class="h6">このブラウザーの解析設定</legend>
            <p>現在の設定 <strong id="analytics-current"><?= match ($analytics) {
                true => '同意する',
                false => '同意しない',
                null => '未設定',
            } ?></strong></p>
            <div class="form-check">
                <input class="form-check-input" type="radio" name="analytics_enabled" value="1" id="analytics-yes"
                    <?= $analytics === true ? 'checked' : '' ?> required>
                <label class="form-check-label" for="analytics-yes">同意する</label>
            </div>
            <div class="form-check">
                <input class="form-check-input" type="radio" name="analytics_enabled" value="0" id="analytics-no"
                    <?= $analytics === false ? 'checked' : '' ?>>
                <label class="form-check-label" for="analytics-no">同意しない</label>
            </div>
            <button type="submit" class="btn btn-primary mt-3">設定を保存</button>
        </fieldset>
        <p id="analytics-result" class="mt-2" role="status"></p>
        <noscript><p>解析設定の変更にはJavaScriptが必要です。</p></noscript>
        <?= $this->Form->end() ?>
    </section>

    <section class="my-4">
        <h2 class="h4">退会</h2>
        <p><?= $this->Html->link('退会手続きの案内', '/account/withdrawal') ?></p>
    </section>
    <p><?= $this->Html->link('マイページに戻る', '/mypage') ?></p>
</div>
