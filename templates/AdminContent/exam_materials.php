<?php
$this->assign('title', '対応教材の関連付け');
$catalogUrl = '/admin/catalog/' . (int)$cert . '/' . (int)$id . '/materials';
$edition = $detail['exam'];
?>
<?= $this->element('admin_certification_header', [
    'qualification' => $detail['certification'], 'edition' => $edition,
    'tab' => 'materials', 'subtitle' => '対応教材の関連付け',
]) ?>
<?= $this->element('admin_certification_edition', compact('edition')) ?>
<p><a href="<?= h($catalogUrl) ?>">教材・販売先を管理</a></p>
<h2 class="h4">対応教材の関連付け</h2>
<?php if (!$detail['materials']) : ?><p>対応教材は未登録です。</p><?php endif; ?>
<?php foreach ($detail['materials'] as $book) : ?>
    <section class="border-top py-3">
        <h3 class="h5 text-break"><?= $this->Html->link(
            $book['title'],
            $catalogUrl . '?' . http_build_query(['code' => $book['code']]),
        ) ?> · <?= $this->element('admin_status', ['status' => $book['status']]) ?></h3>
        <?= $this->element('admin_content_action', compact('cert', 'id', 'detail', 'section') + [
            'action' => 'detach-material', 'target' => $book['id'], 'label' => 'この試験版の対応教材から外す',
            'targetLabel' => $edition['name'] . ' ／ ' . $book['title'],
        ]) ?>
    </section>
<?php endforeach; ?>
