<?php
use App\Service\Question\QuestionMarkdown;

$c = $detail['certification'];
$form = fn($action, $target, $label, $exam = 0) => $this->element('admin_content_action', compact('action', 'target', 'label', 'exam') + [
    'cert' => $cert, 'id' => $id, 'detail' => $detail, 'section' => $section,
]);
?>
<?= $this->element('admin_question_tabs', ['tab' => 'questions'] + compact('scope', 'listState')) ?>
<p><?= h($c['name']) ?> · <?= h($c['code']) ?> · <?= $this->element('admin_status', ['status' => $c['status']]) ?></p>
<?php if (isset($detail['question'])) : ?>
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
        <?php if ($v['group'] !== null) : ?>
            <p><?= $this->Html->link(
                '大問 ' . $v['group']['code'] . ' 第' . $v['group']['version_no'] . '版の全体プレビュー',
                '/admin/questions/groups/' . $v['group']['id'],
            ) ?> · 小問 <?= h($v['group']['position']) ?> / <?= h($v['group']['member_count']) ?></p>
        <?php endif; ?>
        <?= $preview['prompt']->render($v['body'])['html'] ?>
        <ol><?php foreach ($v['choices'] as $choice) : ?>
            <li><?= $preview['prompt']->render($choice['body'])['html'] ?><?= $choice['is_correct'] ? '正解' : '不正解' ?>
            <?= $preview['feedback']->render($choice['explanation'])['html'] ?></li>
        <?php endforeach; ?></ol>
        <h4>全体解説</h4><?= $preview['feedback']->render($v['explanation'])['html'] ?>
        <?php foreach ($preview['videos'] as $url) : ?>
            <?= $this->Ui->externalLink('解説動画を開く', $url, 'noopener noreferrer') ?>
        <?php endforeach; ?>
        <h4>根拠資料</h4>
        <?php if (!$v['sources']) : ?><p>未登録</p><?php endif; ?>
        <?php foreach ($v['sources'] as $s) : ?>
            <p><?= QuestionMarkdown::isAllowedLink($s['url'])
                ? $this->Ui->externalLink($s['title'], $s['url'], 'noopener noreferrer')
                : h($s['title']) ?> · <?= h($s['purpose']) ?> · <?= h($s['reference_location']) ?>
                <?= $this->Html->link('公開リンク設定', '/admin/sources/' . (int)$s['source_id'] . '/public-link') ?>
            </p>
        <?php endforeach; ?>
        <?php if ($v['status'] === 'DRAFT' && $v['group'] === null) : ?><?= $form('edit-draft', $v['id'], '下書きを保存') ?><?php endif; ?>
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
        <?php if ($i['status'] === 'ACTIVE' && $detail['versions'][$i['question_version_id']]['group'] === null && in_array($detail['versions'][$i['question_version_id']]['status'], ['PUBLISHED', 'SUSPENDED'], true)) : ?>
            <?= $form('new-version', $i['id'], 'この収録版から新版を作成', $i['exam_version_id']) ?>
        <?php endif; ?>
        <?php if (in_array($i['status'], ['ACTIVE', 'SUPERSEDED'], true)) : ?>
            <?= $form('stop-inclusion', $i['id'], 'この収録を停止', $i['exam_version_id']) ?>
        <?php endif; ?>
    <?php endforeach; ?>
<?php endif; ?>
