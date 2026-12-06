<?php
use App\Service\Admin\ContentCatalog;
use App\Service\Question\QuestionMarkdown;

$title = ContentCatalog::SCREENS[$section];
$this->assign('title', $title);
$c = $detail['certification'];
$form = fn($action, $target, $label, $exam = 0) => $this->element('admin_content_action', compact('action', 'target', 'label', 'exam') + [
    'cert' => $cert, 'id' => $id, 'detail' => $detail, 'section' => $section,
]);
?>
<h1><?= h($title) ?></h1>
<?= $this->element('admin_content_navigation') ?>
<p><?= h($c['name']) ?> · <?= h($c['code']) ?> · <?= $this->element('admin_status', ['status' => $c['status']]) ?></p>
<?php if ($section === 'certifications' && $c['status'] === 'PUBLISHED') : ?>
    <?= $form('stop-certification', $id, '資格を停止') ?>
<?php elseif (isset($detail['exam'])) : ?>
    <?php $e = $detail['exam']; ?>
    <h2><?= h($e['name']) ?></h2>
    <p><?= h($e['code']) ?> · <?= $this->element('admin_status', ['status' => $e['status']]) ?> <?= $id == $c['default_exam_version_id'] ? ' · 標準版' : '' ?></p>
    <?php foreach ($detail['domains'] as $domain) : ?>
        <p>分野 <?= h($domain['name']) ?> · <?= $this->element('admin_status', ['status' => $domain['status']]) ?> <?= h($domain['knowledge'] ?? '') ?></p>
    <?php endforeach; ?>
    <?php foreach ($detail['sources'] as $source) : ?>
        <p>出題範囲の根拠 · <?= h($source['title']) ?> <?= h($source['domain'] ?? '') ?> <?= h($source['reference_location']) ?></p>
    <?php endforeach; ?>
    <?php if ($e['status'] === 'PUBLISHED') : ?>
        <?php if ($id != $c['default_exam_version_id'] && $c['status'] === 'PUBLISHED') : ?>
            <?= $form('default-exam', $id, '標準試験版に設定') ?>
        <?php endif; ?>
        <?= $form('stop-exam', $id, '試験版を停止') ?>
    <?php endif; ?>
    <h3>教材・販売先リンク</h3>
    <?= $form('save-material', 0, '教材を登録') ?>
    <?= $form('attach-material', 0, '既存教材をこの試験版に追加') ?>
    <?php foreach ($detail['materials'] as $book) : ?>
        <h4><?= h($book['title']) ?> · <?= $this->element('admin_status', ['status' => $book['status']]) ?></h4>
        <?= $form('save-material', $book['id'], '教材を変更・停止') ?>
        <?= $form('detach-material', $book['id'], 'この試験版の対応教材から外す') ?>
        <?= $form('save-link', 0, '販売先を追加', $book['id']) ?>
        <?php foreach ($detail['links'] as $link) : ?>
            <?php if ($link['material_id'] == $book['id']) : ?>
                <?= $form('save-link', $link['id'], $link['provider'] . ' の変更・停止', $book['id']) ?>
            <?php endif; ?>
        <?php endforeach; ?>
    <?php endforeach; ?>
    <?= $form('test-settings', $id, '実力テスト設定を保存') ?>
<?php elseif (isset($detail['question'])) : ?>
    <?php $question = $detail['question']; ?>
    <h2><?= h($question['code']) ?> · <?= $this->element('admin_status', ['status' => $question['status']]) ?></h2>
    <?php if ($question['status'] === 'PUBLISHED') : ?><?= $form('stop-question', $id, '問題を停止') ?><?php endif; ?>
    <h2>版履歴・プレビュー</h2>
    <?php foreach ($detail['versions'] as $v) : ?>
    <?php $preview = $previews[$v['id']]; ?>
    <section class="border-top py-3">
        <h3>第<?= (int)$v['version_no'] ?>版 · <?= $this->element('admin_status', ['status' => $v['status']]) ?></h3>
        <p>問題版ID <?= (int)$v['id'] ?> · <?= h($v['question_type']) ?> · <?= h($v['difficulty']) ?>
            · 更新 <?= h((new DateTimeImmutable($v['modified'], new DateTimeZone('UTC')))->setTimezone(new DateTimeZone('Asia/Tokyo'))->format('Y/m/d H:i')) ?> JST</p>
        <?php if ($v['predecessor_version_id']) : ?>
        <p>前版ID <?= (int)$v['predecessor_version_id'] ?> · <?= h($v['change_type']) ?> · <?= h($v['change_reason']) ?> · <?= $v['inherits_history'] ? '履歴継承あり' : '履歴継承なし' ?></p>
        <?php endif; ?>
        <?= $preview['prompt']->render($v['body'])['html'] ?>
        <ol><?php foreach ($v['choices'] as $choice) : ?>
            <li><?= $preview['prompt']->render($choice['body'])['html'] ?><?= $choice['is_correct'] ? '正解' : '不正解' ?>
            <?= $preview['feedback']->render($choice['explanation'])['html'] ?></li>
        <?php endforeach; ?></ol>
        <h4>全体解説</h4><?= $preview['feedback']->render($v['explanation'])['html'] ?>
        <?php foreach ($preview['videos'] as $url) : ?>
            <?= $this->Html->link('解説動画を開く', $url, ['target' => '_blank', 'rel' => 'noopener noreferrer']) ?>
        <?php endforeach; ?>
        <h4>根拠資料</h4>
        <?php if (!$v['sources']) : ?><p>未登録</p><?php endif; ?>
        <?php foreach ($v['sources'] as $s) : ?>
            <p><?= QuestionMarkdown::isAllowedLink($s['url']) ? $this->Html->link($s['title'], $s['url'], ['target' => '_blank', 'rel' => 'noopener noreferrer']) : h($s['title']) ?> · <?= h($s['purpose']) ?> · <?= h($s['reference_location']) ?></p>
        <?php endforeach; ?>
        <?php if ($v['status'] === 'DRAFT') : ?><?= $form('edit-draft', $v['id'], '下書きを保存') ?><?php endif; ?>
        <?php if ($v['status'] === 'PUBLISHED') : ?>
            <?= $form('stop-version', $v['id'], 'この問題版を停止') ?>
        <?php elseif ($v['status'] === 'SUSPENDED' && \App\Service\Admin\ContentChanges::stoppedVersionReasons($v)) : ?>
            <?= $form('stop-version', $v['id'], '停止中の版に制限を追加') ?>
        <?php endif; ?>
    </section>
    <?php endforeach; ?>
    <h2>試験版への収録</h2>
    <?php foreach ($detail['inclusions'] as $i) : ?>
        <p><?= h($i['name']) ?> · 第<?= (int)$detail['versions'][$i['question_version_id']]['version_no'] ?>版 · <?= $this->element('admin_status', ['status' => $i['status']]) ?></p>
        <?php if ($i['status'] === 'ACTIVE' && in_array($detail['versions'][$i['question_version_id']]['status'], ['PUBLISHED', 'SUSPENDED'], true)) : ?>
            <?= $form('new-version', $i['id'], 'この収録版から新版を作成', $i['exam_version_id']) ?>
        <?php endif; ?>
        <?php if (in_array($i['status'], ['ACTIVE', 'SUPERSEDED'], true)) : ?>
            <?= $form('stop-inclusion', $i['id'], 'この収録を停止', $i['exam_version_id']) ?>
        <?php endif; ?>
    <?php endforeach; ?>
<?php endif; ?>
