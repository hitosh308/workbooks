<?php $this->assign('title', 'ログイン・会員登録'); ?>
<div class="ui-reading account-page account-panel mx-auto">
    <div class="account-brand"><?= $this->element('ui/brand') ?></div>
    <h1>ログイン・会員登録</h1>
    <?php if (!empty($notice)) : ?>
        <?= $this->element('ui/message', ['tone' => 'warning', 'message' => $notice]) ?>
    <?php endif; ?>

    <?php if ($signedIn) : ?>
        <p>ログインしています。</p>
        <?php if ($hasGuestHistory) : ?>
            <p><?= $this->Html->link('ゲストの学習履歴を引き継ぐ', [
                'controller' => 'HistoryMigrations', 'action' => 'index', '?' => ['return_to' => $returnTo],
            ]) ?></p>
        <?php endif; ?>
    <?php else : ?>
        <?php if ($pending) : ?>
            <p>利用規約とプライバシーポリシーを確認し、同意する場合は「同意して続ける」を選んでください。</p>
            <?= $this->Form->create(null, ['url' => '/account/login/consent']) ?>
            <?= $this->Form->hidden('confirmation', ['value' => $confirmation]) ?>
            <?= $this->Form->hidden('policy_revision', ['value' => $policyRevision]) ?>
        <?php else : ?>
            <p>無料会員になると、演習の回答や学習設定を保存し、別の端末からも学習を再開できます。</p>
        <?php endif; ?>

        <?php if ($policies) : ?>
            <ul class="account-policies">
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
                        <?php if ($pending) : ?>
                            <?= $this->Form->hidden('policy[]', ['value' => $policy['id']]) ?>
                        <?php endif; ?>
                    </li>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>

        <?php if (!$enabled) : ?>
            <p>現在、Google ログインを利用できません。</p>
        <?php elseif ($pending) : ?>
            <div class="d-flex flex-wrap gap-2">
                <button class="btn btn-primary" name="consent" value="1">同意して続ける</button>
                <button class="btn btn-outline-secondary" name="consent" value="0">同意しない</button>
            </div>
            <?= $this->Form->end() ?>
        <?php else : ?>
            <?= $this->Form->create(null, ['url' => '/account/login/start']) ?>
            <?= $this->Form->hidden('account_context', ['value' => $loginContext]) ?>
            <?= $this->Form->hidden('return_to', ['value' => $returnTo]) ?>
            <button type="submit" class="google-sign-in">
                <?= $this->Html->image('google-sign-in.png', ['alt' => '', 'width' => 18, 'height' => 18]) ?>
                Google でログイン
            </button>
            <?= $this->Form->end() ?>
        <?php endif; ?>
    <?php endif; ?>
    <?php if (!$pending) : ?>
        <p class="account-return"><?= $this->Html->link($signedIn ? '学習を続ける' : 'ゲストで学習を続ける', $returnTo) ?></p>
    <?php endif; ?>
</div>
