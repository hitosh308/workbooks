<?php if ($materials) : ?>
    <section class="dashboard-panel" aria-labelledby="result-material-heading">
        <h2 id="result-material-heading">おすすめの学習教材</h2>
        <p class="small text-body-secondary">購入は任意です。学習機能は無料で利用できます。</p>
        <div class="result-material-grid">
            <?php foreach ($materials as $material) : ?>
                <?= $this->element('material/card', compact('material', 'screenId', 'materialImageBase')) ?>
            <?php endforeach; ?>
        </div>
    </section>
<?php endif; ?>
