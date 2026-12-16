<?php
use App\Service\Admin\PresentationInput;

$displayBoundary = static fn(?array $boundary): string => $boundary === null ? '未確認'
    : ($boundary['date'] ?? str_replace(['T', '+09:00'], [' ', ''], $boundary['at']));
?>
<?php if ($records === []) : ?>
    <p>登録済みの情報はありません。</p>
<?php else : ?>
    <div class="table-responsive" tabindex="0" role="region" aria-label="<?= h($recordsLabel) ?>">
        <table class="table align-middle">
            <thead><tr>
                <th scope="col"><?= $kind === 'images' ? '画像名' : ($kind === 'materials' ? '教材名' : '開催回') ?></th>
                <?php if ($kind === 'materials') : ?><th scope="col">種別</th><?php endif; ?>
                <?php if ($kind === 'schedule') : ?><th scope="col">試験日</th><th scope="col">申込期間</th><?php endif; ?>
                <th scope="col">状態</th>
            </tr></thead>
            <tbody>
            <?php foreach ($records as $entry) : ?>
                <tr>
                    <td class="text-break">
                        <a href="<?= h($url(['code' => $entry['code']])) ?>"><?= h($entry['title'] ?: $entry['code']) ?></a>
                        <div class="small text-body-secondary"><?= h($entry['code']) ?></div>
                    </td>
                    <?php if ($kind === 'materials') : ?>
                        <td><?= h(PresentationInput::MATERIALS[$entry['material_type']] ?? $entry['material_type']) ?></td>
                    <?php endif; ?>
                    <?php if ($kind === 'schedule') : ?>
                        <?php $dates = PresentationInput::occurrenceForInput($entry); ?>
                        <td><?= $entry['kind'] === 'UNANNOUNCED' ? '日程未発表' : h($displayBoundary($dates['exam_starts'])) ?>
                            <?php if ($dates['exam_ends'] !== null && $dates['exam_ends'] !== $dates['exam_starts']) : ?>
                                〜 <?= h($displayBoundary($dates['exam_ends'])) ?>
                            <?php endif; ?>
                        </td>
                        <td><?= $entry['rolling'] ? '随時受付' : h($displayBoundary($dates['apply_starts']) . ' 〜 ' .
                            $displayBoundary($dates['apply_deadline'])) ?></td>
                    <?php endif; ?>
                    <td><?= $this->element('admin_status', ['status' => $entry['status']]) ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
<?php endif; ?>
