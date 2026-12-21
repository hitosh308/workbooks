<?php
use App\Service\Question\QuestionMarkdown;

$id = (int)$row['question_version_id'];
$content = $row['content'];
$review = $row['review'];
$item = $row['item'];
$maintenance = $row['maintenance'];
$group = $review['target']['group'] ?? null;
?>
<div class="text-break">
    <p>
        <?= h($row['certification_name'] . ' / ' . $row['exam_name'] . ' · ' . $row['knowledge_name']) ?><br>
        <?= h($row['question_code']) ?> 第<?= (int)$row['version_no'] ?>版 · 問題版 #<?= $id ?>
        · 収録 #<?= (int)$row['exam_question_id'] ?>
        <?php if ($row['approved_quality_review_id']) : ?>
            · 採用レビュー #<?= (int)$row['approved_quality_review_id'] ?>
        <?php endif; ?>
    </p>
    <?php if ($group !== null) : ?>
        <p>
            <?php if (!empty($row['group_id'])) : ?>
                <?= $this->Html->link('大問の全体プレビュー', '/admin/questions/groups/' . $row['group_id']) ?>
            <?php endif; ?>
            · 大問 <?= h($group['code']) ?> · 小問 <?= h($group['position']) ?>
            · 公開時は大問の全小問を選択してください。
        </p>
    <?php endif; ?>
    <p>
        <?= $this->element('admin_status', ['status' => $row['status']]) ?> /
        <?= $this->element('admin_status', ['status' => $row['inclusion_status']]) ?>
        <?php if ($review) : ?>
            · <?= isset($review['score']) ? (int)$review['score'] . '点' : '必須' . count($review['checks']) . '項目' ?>
            · <?= h($review['decision']) ?> · レビュー <?= h($jst($review['reviewed_at'])) ?>
        <?php endif; ?>
    </p>
    <?php if ($row['blocked']) : ?><p class="alert alert-warning"><?= h($row['blocked']) ?></p><?php endif; ?>
    <?php if ($row['prior_id'] && (int)$row['prior_id'] !== $id) : ?>
        <p>置換前の有効収録 第<?= (int)$row['prior_no'] ?>版（問題版 #<?= (int)$row['prior_id'] ?>）</p>
    <?php endif; ?>
    <?php if ($row['predecessor_version_id'] !== null) : ?>
        <p>制作時の前版 #<?= (int)$row['predecessor_version_id'] ?> ·
            <?= h(['MINOR' => '軽微修正', 'SCORING' => '採点影響修正'][$row['change_type']] ?? $row['change_type']) ?>
            · <?= h($row['change_reason']) ?></p>
    <?php endif; ?>
    <p class="mt-2"><?= nl2br(h($content['body'])) ?></p>
    <ol>
    <?php foreach ($content['choices'] as $choice) : ?>
        <li><?= h($choice['code']) ?> · <?= h($choice['body']) ?>
            <?= $choice['is_correct'] ? '（正解）' : '' ?><br><?= h($choice['explanation']) ?></li>
    <?php endforeach; ?>
    </ol>
    <p>解説 <?= nl2br(h($content['explanation'])) ?></p>
    <p>根拠資料<?= $item ? '（登録前レビュー時）' : '' ?></p>
    <ul>
    <?php foreach ($item['sources'] ?? $content['sources'] as $source) : ?>
        <li><?= h($source['code'] . ' · ' . $source['reference_location'] . ' · ' . $source['purpose']) ?>
            <?php if (isset($source['url']) && QuestionMarkdown::isAllowedLink($source['url'])) : ?>
                <?= $this->Html->link('根拠資料を開く', $source['url'], ['target' => '_blank', 'rel' => 'noopener noreferrer']) ?>
            <?php endif; ?>
        </li>
    <?php endforeach; ?>
    </ul>
    <?php if ($review && $item) :
        $choiceCodes = array_column($item['neutral_mapping']['choices'], 'code', 'id');
        $answer = array_map(static fn($key) => $choiceCodes[$key] ?? $key, $review['independent_answer_ids']);
        ?>
        <p>独立解答 <?= h(implode('、', $answer)) ?> · <?= h($jst($review['answered_at'])) ?></p>
        <p>制作ID <?= h($row['production_id']) ?> · 改訂 <?= (int)$row['production_revision'] ?>
            · 作問 <?= h($review['author']['id']) ?> · レビュー <?= h($review['reviewer']['id']) ?>
            · 自動登録 <?= h($package['actor']) ?></p>
        <p>収録適合性 <?= h($review['suitability_evidence']) ?></p>
        <details>
        <?php if (isset($review['recommendations'])) : ?>
            <summary>必須項目・推奨事項・改訂証跡</summary>
            <pre class="text-wrap"><?= h(json_encode([
                'checks' => $review['checks'], 'recommendations' => $review['recommendations'],
                'history' => $item['history'], 'comparison_sha256' => $item['comparison_sha256'],
                'sources' => $item['sources'],
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)) ?></pre>
        <?php else : ?>
            <summary>7項目の評価・正式14チェック・NG-01〜10・改訂証跡</summary>
            <pre class="text-wrap"><?= h(json_encode([
                'ratings' => $review['ratings'], 'checks' => $review['checks'],
                'critical_findings' => $review['critical_findings'], 'major_defects' => $review['major_defects'],
                'history' => $item['history'], 'duplicate_checks' => $item['duplicate_checks'],
                'sources' => $item['sources'],
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)) ?></pre>
        <?php endif; ?>
        </details>
    <?php endif; ?>
    <?php if ($maintenance !== null) : ?>
        <details class="mt-3">
            <summary>停止後の管理</summary>
            <?= $this->Form->create(null, ['url' => $url('/aut/republish')]) ?>
            <?= $this->Form->hidden('result', ['value' => $package['id']]) ?>
            <input type="hidden" name="selected[]" value="<?= $maintenance['id'] ?>">
            <input type="hidden" name="revision[<?= $maintenance['id'] ?>]" value="<?= h($maintenance['revision']) ?>">
            <?= $this->element('admin_reauth_reason', ['options' => ['label' => '停止後の操作理由', 'maxlength' => 500]]) ?>
            <?php $target = '問題版 #' . $row['question_version_id'] . ' ／ 登録結果 #' . $package['id']; ?>
            <?= $this->element('admin_reauth_button', [
                'label' => '再公開', 'target' => $target, 'options' => ['class' => 'btn btn-outline-primary my-2'],
            ]) ?>
            <?php if ($row['status'] === 'SUSPENDED') : ?>
                <?= $this->element('admin_reauth_button', [
                    'label' => 'アーカイブ', 'target' => $target, 'options' => ['class' => 'btn btn-outline-danger my-2',
                        'formaction' => $url('/aut/archive')],
                ]) ?>
            <?php endif; ?>
            <?= $this->Form->end() ?>
        </details>
    <?php endif; ?>
</div>
