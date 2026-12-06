<?php $this->assign('title', '学習履歴の引き継ぎ結果'); ?>
<div class="ui-reading account-page account-panel mx-auto">
    <h1>学習履歴の引き継ぎが完了しました</h1>
    <p class="alert alert-success">回答<?= h($result['migrated_counts']['answers']) ?>件、演習<?= h($result['migrated_counts']['sessions']) ?>件、
        ブックマーク<?= h($result['migrated_counts']['bookmarks']) ?>件を引き継ぎました。</p>
    <?php if ($result['guest_cleanup_pending']) : ?>
        <p class="alert alert-warning">このブラウザーに保存された元のゲスト履歴の消去を確認できていません。</p>
    <?php endif; ?>
    <?= $this->Html->link('マイページへ', '/mypage', ['class' => 'btn btn-primary']) ?>
</div>
