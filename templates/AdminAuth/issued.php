<?php $this->assign('title', '仮パスワード発行'); ?>
<h1>仮パスワード発行</h1>
<p class="alert alert-warning">この表示は一度限りです。本人に安全な経路で渡してください。24時間以内に一度だけ使用できます。</p>
<p><code class="text-break"><?= h($temporary) ?></code></p>
<a href="/admin/accounts">管理者アカウント管理へ</a>
