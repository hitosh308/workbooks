<?php
$this->assign('title', $panel === 'scope' ? '出題範囲・知識項目' : '試験版管理');
$qualification = $detail['certification'];
$edition = $detail['exam'];
$reference = $panel === 'scope';
$examUrl = '/admin/exam-versions?' . http_build_query(['cert' => $cert, 'id' => $id]);
$questionScope = http_build_query(['cert' => $cert, 'exam' => $id]);
$qualificationUrl = '/admin/certifications?' . http_build_query(['cert' => $cert, 'id' => $cert, 'exam' => $id]);
$form = fn(string $action, string $label) => $this->element('admin_content_action', compact(
    'action',
    'label',
    'cert',
    'id',
    'detail',
    'section',
) + ['target' => $id]);
?>
<?= $this->element('admin_content_navigation') ?>
<?= $this->element('admin_exam_header', compact('qualification', 'edition', 'examTab', 'examUrl', 'reference')) ?>

<?php if ($examTab === 'basic') : ?>
    <h3 class="h4">基本情報</h3>
    <dl class="row text-break">
        <dt class="col-sm-4">試験版コード</dt>
        <dd class="col-sm-8"><code><?= h($edition['code']) ?></code></dd>
        <dt class="col-sm-4">試験版名称</dt>
        <dd class="col-sm-8"><?= h($edition['name']) ?></dd>
        <dt class="col-sm-4">適用開始日</dt>
        <dd class="col-sm-8"><?= h($edition['valid_from'] ?? '指定なし') ?></dd>
        <dt class="col-sm-4">適用終了日</dt>
        <dd class="col-sm-8"><?= h($edition['valid_to'] ?? '指定なし') ?></dd>
    </dl>
    <?= $form('edit-exam', '基本情報を編集') ?>
    <ul class="list-inline mt-3 mb-0">
        <li class="list-inline-item"><a href="<?= h($qualificationUrl . '&tab=exam') ?>">資格管理の試験指標・日程へ</a></li>
        <li class="list-inline-item"><a href="<?= h($qualificationUrl . '&tab=materials') ?>">資格管理の教材へ</a></li>
    </ul>
<?php elseif ($examTab === 'scope') : ?>
    <?= $this->element('admin_exam_scope', [
        'domains' => $detail['domains'], 'sources' => $detail['sources'], 'sourceSettings' => !$reference,
    ]) ?>
    <?php if (!$reference) : ?>
        <ul class="list-inline mt-3 mb-0">
            <li class="list-inline-item">
                <a href="<?= h($examUrl . '&panel=scope') ?>" target="_blank" rel="noopener noreferrer">出題範囲を別タブで参照</a>
            </li>
            <li class="list-inline-item"><a href="<?= h('/admin/imports?' . $questionScope) ?>">問題管理の一括登録へ</a></li>
        </ul>
    <?php endif; ?>
<?php elseif ($examTab === 'practice') : ?>
    <h3 class="h4">演習設定</h3>
    <dl class="row">
        <dt class="col-sm-4">実力テストの提供</dt>
        <dd class="col-sm-8"><?= $edition['test_enabled'] ? '提供' : '停止' ?></dd>
        <dt class="col-sm-4">既定出題数</dt>
        <dd class="col-sm-8"><?= (int)$edition['default_test_count'] ?>問</dd>
        <dt class="col-sm-4">有効収録問題数</dt>
        <dd class="col-sm-8"><?= $questionCounts['included'] ?>問</dd>
        <dt class="col-sm-4">演習可能問題数</dt>
        <dd class="col-sm-8"><?= $questionCounts['available'] ?>問</dd>
    </dl>
    <?= $form('test-settings', '実力テスト設定を保存') ?>
<?php else : ?>
    <h3 class="h4">公開管理</h3>
    <dl class="row">
        <dt class="col-sm-4">試験版の公開状態</dt>
        <dd class="col-sm-8"><?= $this->element('admin_status', ['status' => $edition['status']]) ?></dd>
        <dt class="col-sm-4">標準試験版</dt>
        <dd class="col-sm-8"><?= $id == $qualification['default_exam_version_id'] ? '指定あり' : '指定なし' ?></dd>
    </dl>
    <?php if ($edition['status'] === 'PUBLISHED') : ?>
        <?php if ($id != $qualification['default_exam_version_id'] && $qualification['status'] === 'PUBLISHED') : ?>
            <?= $form('default-exam', '標準試験版に設定') ?>
        <?php endif; ?>
        <?= $form('stop-exam', '試験版を停止') ?>
    <?php endif; ?>
    <p class="mt-3 mb-0"><a href="<?= h('/admin/quality?' . $questionScope) ?>">問題管理の品質・公開管理へ</a></p>
<?php endif; ?>
