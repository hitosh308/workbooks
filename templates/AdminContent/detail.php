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
<?php if ($this->getRequest()->getQuery('panel') !== 'materials' || !isset($detail['exam'])) : ?>
    <?= $this->element('admin_content_navigation') ?>
<?php endif; ?>
<?php if (!isset($detail['exam'])) : ?>
    <h1><?= h($title) ?></h1>
    <p><?= h($c['name']) ?> · <?= h($c['code']) ?> · <?= $this->element('admin_status', ['status' => $c['status']]) ?></p>
<?php endif; ?>
<?php if (isset($detail['exam'])) : ?>
    <?php
    $e = $detail['exam'];
    $panel = $this->getRequest()->getQuery('panel');
    $reference = $panel === 'scope';
    $related = $panel === 'materials';
    ?>
    <?php if ($related) : ?>
        <?= $this->element('admin_certification_header', [
            'qualification' => $c, 'edition' => $e, 'tab' => 'materials', 'subtitle' => '対応教材の関連付け',
        ]) ?>
        <?= $this->element('admin_certification_edition', ['edition' => $e]) ?>
        <p><a href="/admin/catalog/<?= (int)$cert ?>/<?= (int)$id ?>/materials">教材・販売先を管理</a></p>
    <?php else : ?>
        <?= $this->element('admin_exam_header', [
            'certification' => $c, 'examVersion' => $e, 'activeTab' => 'basic', 'reference' => $reference,
        ]) ?>
    <?php endif; ?>
    <?php if ($reference) : ?>
        <?php $this->assign('title', '出題範囲・知識項目'); ?>
        <h3>出題範囲・知識項目</h3>
        <?php
        $domains = [];
        foreach ($detail['domains'] as $domain) {
            $key = $domain['code'];
            $domains[$key] ??= ['name' => $domain['name'], 'status' => $domain['status'], 'knowledge' => []];
            if ($domain['knowledge'] !== null) {
                $domains[$key]['knowledge'][] = $domain['knowledge'];
            }
        }
        ?>
        <?php if (!$domains) : ?><p>出題範囲は未登録です。</p><?php endif; ?>
        <?php foreach ($domains as $domain) : ?>
            <section class="border-top py-3">
                <h4 class="h5"><?= h($domain['name']) ?> · <?= $this->element('admin_status', ['status' => $domain['status']]) ?></h4>
                <?php if ($domain['knowledge']) : ?>
                    <ul class="mb-0">
                    <?php foreach ($domain['knowledge'] as $knowledge) : ?>
                        <li><?= h($knowledge) ?></li>
                    <?php endforeach; ?>
                    </ul>
                <?php else : ?>
                    <p class="mb-0">知識項目は未登録です。</p>
                <?php endif; ?>
            </section>
        <?php endforeach; ?>
        <h3>出題範囲の根拠資料</h3>
        <?php if (!$detail['sources']) : ?><p>根拠資料は未登録です。</p><?php endif; ?>
        <ul>
        <?php foreach ($detail['sources'] as $source) : ?>
            <li class="mb-2"><?= is_string($source['url']) && QuestionMarkdown::isAllowedLink($source['url'])
                ? $this->Ui->externalLink($source['title'], $source['url'], 'noopener noreferrer')
                : h($source['title']) ?>
                <?= h($source['domain'] ?? '') ?> <?= h($source['reference_location']) ?> <?= h($source['purpose']) ?></li>
        <?php endforeach; ?>
        </ul>
    <?php elseif ($related) : ?>
        <h2 class="h4">対応教材の関連付け</h2>
        <?php if (!$detail['materials']) : ?><p>対応教材は未登録です。</p><?php endif; ?>
        <?php foreach ($detail['materials'] as $book) : ?>
            <section class="border-top py-3">
                <h4 class="h5"><?= $this->Html->link($book['title'],
                    '/admin/catalog/' . (int)$cert . '/' . (int)$id . '/materials?' . http_build_query(['code' => $book['code']])) ?>
                    · <?= $this->element('admin_status', ['status' => $book['status']]) ?></h4>
                <?= $form('detach-material', $book['id'], 'この試験版の対応教材から外す') ?>
            </section>
        <?php endforeach; ?>
    <?php else : ?>
        <h3>基本情報</h3>
        <dl class="row">
            <dt class="col-sm-4">適用開始日</dt><dd class="col-sm-8"><?= h($e['valid_from'] ?? '指定なし') ?></dd>
            <dt class="col-sm-4">適用終了日</dt><dd class="col-sm-8"><?= h($e['valid_to'] ?? '指定なし') ?></dd>
            <dt class="col-sm-4">標準版指定</dt><dd class="col-sm-8"><?= $id == $c['default_exam_version_id'] ? '指定あり' : '指定なし' ?></dd>
            <dt class="col-sm-4">実力テスト</dt><dd class="col-sm-8"><?= $e['test_enabled'] ? '提供' : '停止' ?>
                （既定 <?= (int)$e['default_test_count'] ?> 問）</dd>
        </dl>
        <?= $form('edit-exam', $id, '基本情報を編集') ?>
        <?= $form('test-settings', $id, '実力テスト設定を保存') ?>
        <?php if ($e['status'] === 'PUBLISHED') : ?>
            <?php if ($id != $c['default_exam_version_id'] && $c['status'] === 'PUBLISHED') : ?>
                <?= $form('default-exam', $id, '標準試験版に設定') ?>
            <?php endif; ?>
            <?= $form('stop-exam', $id, '試験版を停止') ?>
        <?php endif; ?>
    <?php endif; ?>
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
            <?= $this->Ui->externalLink('解説動画を開く', $url, 'noopener noreferrer') ?>
        <?php endforeach; ?>
        <h4>根拠資料</h4>
        <?php if (!$v['sources']) : ?><p>未登録</p><?php endif; ?>
        <?php foreach ($v['sources'] as $s) : ?>
            <p><?= QuestionMarkdown::isAllowedLink($s['url'])
                ? $this->Ui->externalLink($s['title'], $s['url'], 'noopener noreferrer')
                : h($s['title']) ?> · <?= h($s['purpose']) ?> · <?= h($s['reference_location']) ?></p>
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
