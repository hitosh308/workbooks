<?php
$this->assign('title', $title);
$guestRelease = \App\Service\Release\ReleaseMode::guest();
?>
<div class="ui-reading account-page account-panel info-document mx-auto">
<h1><?= h($title) ?></h1>
<?php if ($page === 'about') : ?>
    <p>シカクモは資格試験の問題を解き、結果から復習できる完全無料の学習サービスです。</p>
    <h2>問題を公開するまで</h2>
    <p>問題の作成と独立したAIレビューを分け、根拠資料と指摘事項を管理者が確認して公開を承認する方針です。試験実施団体の公式教材ではありません。</p>
<?php elseif ($page === 'faq') : ?>
    <h2>登録せずに学習できますか？</h2><p>ゲストでも演習と復習ができます。ゲスト履歴は無操作24時間、最長7日で期限切れになります。</p>
    <?php if ($guestRelease) : ?>
    <h2>保存先と上限は？</h2><p>学習記録は、ご利用中のブラウザーに発行されたCookieとサーバー側のセッションを利用して保存します。保存上限は回答500件、ブックマーク100件です。復元作業後にゲストの学習記録を利用できなくなることがあります。</p>
    <?php else : ?>
    <h2>端末を変えても続けられますか？</h2><p>Googleでログインすると会員履歴を参照できます。会員の学習履歴は原則として退会まで保持されます。</p>
    <?php endif; ?>
    <h2>教材の購入は必要ですか？</h2><p>すべての学習機能は無料です。参考書や問題集の購入は任意です。</p>
    <h2>回答を保存できないときは？</h2><p>画面の再試行案内に従ってください。障害が続く場合はエラー画面の問い合わせIDを控えてください。</p>
<?php elseif ($page === 'advertising') : ?>
    <p>「広告・アフィリエイトリンク」と表示したリンクから購入すると、販売事業者からシカクモに紹介料が支払われる場合があります。</p>
    <p>教材の購入は任意です。紹介料は問題の採点、解説、学習分析に影響しません。演習中に広告は表示しません。</p>
<?php elseif ($page === 'contact') : ?>
    <?php if ($guestRelease) : ?>
    <p>現在はお問い合わせを受け付けていません。</p>
    <?php else : ?>
    <p>非会員の方、利用停止中の方も対象です。</p>
    <?php if (!$contactEnabled) : ?><p class="alert alert-warning">現在は受付を準備しています。個人情報の入力・送信はお控えください。</p><?php endif; ?>
    <?php if (!empty($invalid)) : ?><p class="alert alert-danger" role="alert">入力内容を確認してください。</p><?php endif; ?>
    <?= $this->Form->create(null, ['url' => '/contact']) ?>
    <fieldset <?= $contactEnabled ? '' : 'disabled' ?>>
        <label class="d-block">返信先メールアドレス <input class="form-control" type="email" name="reply" maxlength="254" required></label>
        <label class="d-block">種別 <select class="form-select" name="kind"><option value="service">サービス</option><option value="privacy">個人情報</option><option value="other">その他</option></select></label>
        <label class="d-block">内容（2,000文字以内）<textarea class="form-control" name="body" maxlength="2000" required></textarea></label>
        <label><input type="checkbox" name="consent" value="1" required> 返信・対応のための情報利用に同意します</label>
        <button class="btn btn-primary">送信する</button>
    </fieldset>
    <?= $this->Form->end() ?>
    <?php endif; ?>
    <?= $this->Html->link('個人情報の取り扱いを確認する', '/privacy') ?>
<?php else : ?>
    <?php if (isset($policy)) : ?>
        <p>版 <?= h($policy['version']) ?> ／ 適用日時 <?= h((new DateTimeImmutable($policy['effective_from'], new DateTimeZone('UTC')))->setTimezone(new DateTimeZone('Asia/Tokyo'))->format('Y年n月j日 H:i')) ?>（日本時間）</p>
    <?php elseif (!$guestRelease) : ?>
        <p>公開前の文案です。承認済みの版番号・適用日を現在表示できません。</p>
    <?php endif; ?>
    <p class="policy-text"><?= nl2br(h($document)) ?></p>
    <?php if ($page === 'privacy') : ?><?= $this->element('analytics_consent') ?><?php endif; ?>
<?php endif; ?>
</div>
