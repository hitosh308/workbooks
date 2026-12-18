<?php
use App\Service\Admin\AnnouncementManagement;
use App\Service\Announcements;

$this->assign('title', 'お知らせ管理');
?>
<?= $this->element('admin_content_navigation') ?>
<h1>お知らせ管理</h1>
<p><?= $this->Html->link('新規登録', '/admin/announcements/new', ['class' => 'btn btn-primary']) ?></p>
<?php if (!$items) : ?>
    <p>登録済みのお知らせはありません。</p>
<?php else : ?>
    <div class="table-responsive">
        <table class="table align-middle">
            <thead>
                <tr>
                    <th scope="col">タイトル</th>
                    <th scope="col">カテゴリ</th>
                    <th scope="col">状態</th>
                    <th scope="col">公開開始（JST）</th>
                    <th scope="col">公開終了（JST）</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($items as $item) : ?>
                <tr>
                    <th scope="row" class="text-break"><?= $this->Html->link($item['title'], '/admin/announcements/' . $item['id']) ?></th>
                    <td><?= h(Announcements::CATEGORIES[$item['category']]) ?></td>
                    <td><?= h(AnnouncementManagement::STATUSES[$item['display_status']]) ?></td>
                    <td><?= h(Announcements::jst($item['starts_at']) ?: '—') ?></td>
                    <td><?= h(Announcements::jst($item['ends_at']) ?: '—') ?></td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
<?php endif; ?>
