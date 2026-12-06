<?php $this->Html->script('analytics-consent', ['block' => true, 'defer' => true]); ?>
    <section class="my-4">
        <h2 class="h4">アクセス解析</h2>
        <p>アクセス解析への同意は任意です。設定にかかわらず学習できます。</p>
        <?php if (\App\Service\Account\AnalyticsEvents::stream() === '') : ?>
            <p>現在、Google Analytics 4への送信は停止しています。</p>
        <?php else : ?>
            <p>同意すると、アクセスと学習機能の利用状況を集計するためGoogle Analytics 4を読み込みます。
                Googleには画面・操作の種類、流入元の区分、教材・資格・試験版の公開コードなどのほか、通信に伴うIPアドレスとブラウザー情報が伝わります。</p>
        <?php endif; ?>
        <?= $this->Form->create(null, [
            'id' => 'analytics-consent',
            'url' => '/api/v1/analytics-consent',
            'data-actor' => $actorContext,
        ]) ?>
        <fieldset disabled>
            <legend class="h6">このブラウザーの解析設定</legend>
            <p>現在の設定 <strong id="analytics-current"><?= match ($analytics) {
                true => '同意する',
                false => '同意しない',
                null => '未設定',
            } ?></strong></p>
            <div class="form-check">
                <input class="form-check-input" type="radio" name="analytics_enabled" value="1" id="analytics-yes"
                    <?= $analytics === true ? 'checked' : '' ?> required>
                <label class="form-check-label" for="analytics-yes">同意する</label>
            </div>
            <div class="form-check">
                <input class="form-check-input" type="radio" name="analytics_enabled" value="0" id="analytics-no"
                    <?= $analytics === false ? 'checked' : '' ?>>
                <label class="form-check-label" for="analytics-no">同意しない</label>
            </div>
            <button type="submit" class="btn btn-primary mt-3">設定を保存</button>
        </fieldset>
        <p id="analytics-result" class="mt-2" role="status"></p>
        <noscript><p>解析設定の変更にはJavaScriptが必要です。</p></noscript>
        <?= $this->Form->end() ?>
    </section>
