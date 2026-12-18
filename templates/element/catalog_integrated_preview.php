<?php
$counts = ['new' => '新規', 'update' => '更新', 'unchanged' => '変更なし', 'errors' => 'エラー', 'warnings' => '警告'];
$types = [
    'input' => 'JSON入力',
    'certifications' => '資格',
    'exam_versions' => '試験版',
    'default_exam_version' => '標準試験版',
    'categories' => '分野',
    'exam_domains' => '分野',
    'knowledge_items' => '知識項目',
    'sources' => '根拠資料',
    'profile' => '資格紹介',
    'metrics' => '指標',
    'schedule' => '試験日程',
    'materials' => '教材',
    'material_edition' => '教材の試験版関連',
    'material_offer' => '教材の販売先',
    'certification_categories' => '資格・分野関連',
    'certification_aliases' => '資格の別名',
    'aliases' => '資格の別名',
    'exam_domain_knowledge_items' => '分野・知識項目関連',
    'knowledge' => '分野・知識項目関連',
    'exam_version_sources' => '試験版・分野の根拠資料関連',
    'aut_production' => '作問設定',
];
$sections = ['errors' => 'エラーのある明細', 'warnings' => '警告のある明細', 'changes' => '変更明細', 'unchanged' => '変更なしの明細'];
$groups = [];
foreach ($preview['details'] as $detail) {
    $section = match (true) {
        $detail['operation'] === 'ERROR' => 'errors',
        $detail['warnings'] !== [] => 'warnings',
        $detail['operation'] === 'UNCHANGED' => 'unchanged',
        default => 'changes',
    };
    $groups[$section][$types[$detail['type']] ?? '関連情報'][] = $detail;
}
?>
<section class="mt-3" aria-labelledby="catalog-integrated-review">
    <h2 id="catalog-integrated-review">Dry Run</h2>
    <?php if (isset($preview['request_id'])) : ?>
        <p class="text-break">対象資格 <code><?= h($preview['certification_code']) ?></code>
            <br>受付ID <code><?= h($preview['request_id']) ?></code></p>
    <?php endif; ?>
    <dl class="d-flex flex-wrap gap-2" id="integrated-counts">
        <?php foreach ($counts as $key => $label) : ?>
            <div class="border rounded px-3 py-2">
                <dt><?= h($label) ?></dt>
                <dd class="mb-0" data-count="<?= h($key) ?>"><?= h($preview['counts'][$key]) ?>件</dd>
            </div>
        <?php endforeach; ?>
    </dl>
    <?php if ($preview['counts']['errors']) : ?>
        <p class="alert alert-danger" role="alert">エラーを修正し、Dry Runをやり直してください。</p>
    <?php elseif ($preview['confirmation'] !== null) : ?>
        <p><a href="#catalog-confirm-heading">確定登録・入力に戻る</a></p>
    <?php endif; ?>
    <?php foreach ($sections as $key => $label) : ?>
        <?php if (isset($groups[$key])) : ?>
            <section class="mt-4">
                <h3 class="h5"><?= h($label) ?></h3>
                <?php foreach ($groups[$key] as $type => $rows) : ?>
                    <details class="border rounded p-2 p-md-3 mb-2" <?= $key !== 'unchanged' ? 'open' : '' ?>>
                        <summary class="fw-semibold"><?= h($type) ?>（<?= count($rows) ?>件）</summary>
                        <div class="mt-2">
                            <?php foreach ($rows as $detail) : ?>
                                <?= $this->element('catalog_integrated_detail', compact('detail')) ?>
                            <?php endforeach; ?>
                        </div>
                    </details>
                <?php endforeach; ?>
            </section>
        <?php endif; ?>
    <?php endforeach; ?>
</section>
