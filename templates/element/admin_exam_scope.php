<?php
$byId = [];
foreach ($domains as $domain) {
    $byId[$domain['id']] ??= $domain + ['knowledgeItems' => []];
    if ($domain['knowledge'] !== null) {
        $byId[$domain['id']]['knowledgeItems'][] = $domain['knowledge'];
    }
}
$references = [];
foreach ($sources as $source) {
    $references[$source['exam_domain_id'] ?? 0][] = $source;
}
?>
<h3 class="h4">出題範囲・知識項目</h3>
<?php if ($byId === []) : ?><p>出題範囲は未登録です。</p><?php endif; ?>
<?php foreach ($byId as $id => $domain) : ?>
    <?php
    $ancestors = [];
    $parent = $domain['parent_id'];
    while (isset($byId[$parent]) && $parent != $id && !isset($ancestors[$parent])) {
        $ancestors[$parent] = $byId[$parent]['name'];
        $parent = $byId[$parent]['parent_id'];
    }
    ?>
    <section class="border-top py-3 text-break">
        <?php if ($ancestors) : ?>
            <p class="small text-body-secondary mb-1">上位分野 <?= h(implode(' › ', array_reverse($ancestors))) ?></p>
        <?php endif; ?>
        <h4 class="h5"><?= h($domain['name']) ?></h4>
        <p class="d-flex flex-wrap align-items-center gap-2">
            <code><?= h($domain['code']) ?></code>
            <?= $this->element('admin_status', ['status' => $domain['status']]) ?>
        </p>
        <h5 class="h6">知識項目</h5>
        <?php if ($domain['knowledgeItems']) : ?>
            <ul class="mb-0">
                <?php foreach ($domain['knowledgeItems'] as $item) : ?>
                    <li><?= h($item) ?></li>
                <?php endforeach; ?>
            </ul>
        <?php else : ?>
            <p class="mb-0">知識項目は未登録です。</p>
        <?php endif; ?>
        <?php if (isset($references[$id])) : ?>
            <h5 class="h6 mt-3">この分野の根拠資料</h5>
            <?= $this->element('admin_exam_sources', [
                'sources' => $references[$id], 'sourceSettings' => $sourceSettings ?? false,
            ]) ?>
        <?php endif; ?>
    </section>
<?php endforeach; ?>
<section class="border-top py-3 text-break">
    <h3 class="h4">試験版全体の根拠資料</h3>
    <?php if (isset($references[0])) : ?>
        <?= $this->element('admin_exam_sources', [
            'sources' => $references[0], 'sourceSettings' => $sourceSettings ?? false,
        ]) ?>
    <?php else : ?>
        <p class="mb-0">試験版全体の根拠資料は未登録です。</p>
    <?php endif; ?>
</section>
