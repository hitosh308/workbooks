<?php
$this->assign('title', '学習履歴');
$certifications = [];
$versions = [];
foreach ($exams as $exam) {
    $certifications[$exam['certification_code']] = $exam['certification'];
    if ($filters['certification'] === '' || $filters['certification'] === $exam['certification_code']) {
        $versions[$exam['exam_code']] ??= $exam['exam'];
    }
}
$search = array_diff_key($filters, ['page' => true]);
$historyUrl = static fn(int $number): string => '/mypage/history?' . http_build_query(
    array_filter($search, static fn(string $value): bool => $value !== '') + ['page' => $number],
);
$timezone = new \DateTimeZone('Asia/Tokyo');
?>
<div class="learning-dashboard">
    <?= $this->element('ui/heading', ['title' => '学習履歴', 'level' => 1]) ?>
    <p><?= $this->Html->link('マイページ', '/mypage') ?></p>
    <div class="dashboard-panel">
        <?= $this->Form->create(null, ['type' => 'get', 'url' => '/mypage/history', 'class' => 'row g-3 align-items-end']) ?>
        <?php foreach ([
            'certification' => ['資格', $certifications],
            'version' => ['試験版', $versions],
            'mode' => ['演習種別', $modes],
        ] as $key => [$label, $options]) : ?>
            <div class="col-sm">
                <?= $this->Ui->field($key, $label, 'select', [
                    'options' => $options, 'value' => $filters[$key], 'empty' => 'すべて',
                ]) ?>
            </div>
        <?php endforeach; ?>
        <div class="col-sm-auto mb-3"><?= $this->element('ui/button', ['label' => '絞り込む', 'submit' => true]) ?></div>
        <?= $this->Form->end() ?>
    </div>
    <?php if (!$rows) : ?>
        <p>条件に一致する学習履歴はありません。</p>
    <?php else : ?>
        <ul class="list-unstyled">
            <?php foreach ($rows as $row) : ?>
                <li class="dashboard-panel">
                    <div class="small text-body-secondary">
                        開始日時 <?= h((new \DateTimeImmutable('@' . $row['started_at']))->setTimezone($timezone)
                            ->format('Y/m/d H:i')) ?>（JST）
                    </div>
                    <div><strong><?= h($row['certification']) ?> ／ <?= h($row['exam']) ?></strong></div>
                    <div><?= h($modes[$row['mode']] ?? $row['mode']) ?> ／ <?= h($states[$row['status']] ?? $row['status']) ?></div>
                    <?= $this->element('practice/history_counts', ['summary' => $row]) ?>
                    <div class="d-flex flex-wrap gap-2 mt-2">
                        <?= $this->Html->link('履歴詳細', $historyUrl($page) . '&session=' . rawurlencode($row['id']),
                            ['class' => 'btn btn-outline-primary']) ?>
                        <?php if ($row['mode'] === 'MOCK_TEST' && !$row['resumable']) : ?>
                            <?= $this->Html->link('実力テスト結果', '/mock-test/' . rawurlencode($row['id']) . '/result',
                                ['class' => 'btn btn-outline-primary']) ?>
                        <?php endif; ?>
                        <?php if ($row['resumable']) : ?>
                            <?php $prefix = $row['mode'] === 'MOCK_TEST' ? '/mock-test/' : '/practice/'; ?>
                            <?= $this->Html->link('演習の続きへ', $prefix . rawurlencode($row['id']),
                                ['class' => 'btn btn-outline-primary']) ?>
                        <?php endif; ?>
                        <?= $this->Html->link('復習メニュー', '/review?' . http_build_query([
                            'certification_code' => $row['certification_code'], 'exam_version_code' => $row['exam_code'],
                        ]), ['class' => 'btn btn-outline-primary']) ?>
                    </div>
                </li>
            <?php endforeach; ?>
        </ul>
        <?php if ($pages > 1) : ?>
            <nav aria-label="履歴一覧のページ" class="d-flex align-items-center flex-wrap gap-3">
                <?php if ($page > 1) : ?>
                    <?= $this->Html->link('前のページ', $historyUrl($page - 1), ['class' => 'btn btn-outline-primary']) ?>
                <?php endif; ?>
                <span><?= h($page) ?> / <?= h($pages) ?>ページ</span>
                <?php if ($page < $pages) : ?>
                    <?= $this->Html->link('次のページ', $historyUrl($page + 1), ['class' => 'btn btn-outline-primary']) ?>
                <?php endif; ?>
            </nav>
        <?php endif; ?>
    <?php endif; ?>
</div>
