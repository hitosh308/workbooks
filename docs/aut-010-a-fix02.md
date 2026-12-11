# AUT-010-A-FIX02 私有設定の正式品質ルール読込み

基準mainは `0e48faa37b52fc9d7731cc5556b742ca5b48f338`。基準の [CI #297](https://github.com/hitosh308/workbooks/actions/runs/48767230291) は成功。AGENTS.md、AUT-007の承認範囲、AUT-008の設定・証跡切替、AUT-009の手動／自動共存仕様に従う。

## 修正と境界

`AutQualityRule::requireActive()` は `AUT_QUALITY_APPROVED_RULE` を環境変数から取得するが、`config/environment.php` の私有設定キー判定が拒否していた。同ローダーで、固定検証ルートに一致する場合に限り、この1キーの完全一致を許可する。`AUT_` 全体や接尾辞付きのキーは許可しない。

`environment.json` は従来どおり平坦な文字列値のJSON。正式ルールのJSON自体を文字列値に入れる。0700ディレクトリ、0600ファイル、所有者・実体パス・重複キー・サイズ・NUL・値型の検査、外部環境変数（通常／local getenv、SERVER、ENV）との完全一致検査を維持する。設定の欠落・無効・承認不一致は `AutQualityRule` が停止扱いとし、適用範囲・開始停止・必須チェックの検証は変更しない。実設定の有効化は行っていない。

`QUALITY_APPROVED_RULES`、手動の `CNT122-1.0`、WARN受容は変更なし。本番は無効値を含め同AUTキーの私有設定を拒否する。`AutQualityRule` のstaging限定、Driveの登録スイッチ、検証キューの環境ゲート、受信証跡・登録・公開の既存検証を変更していない。

## 他経路と配備検査

- Web／Cakeは `config/paths.php`、`bin/cake.php`、制作CLIは `bin/content-toolkit`、Drive CLIは `bin/content-drive` から同じ `environment.php` を読む。別のAUT許可リストはない。
- `bin/deploy` は私有設定のファイルと環境識別を検査し、`deployment/inspect.php` は実配備・staging-preflightとも同ローダーを読む。今回の修正が両方に適用され、別のキー許可修正は不要。`bin/backup` も同ローダーを使用する。
- 配備検査の `QUALITY_APPROVED_RULES` 制限は本番bootstrap用であり、検証専用AUTキーの許可に拡張しない。配備や実機検査は実施していない。

## 固定スキルSHAと配備SHA

共存可能。`QueueProfile::identity()` は承認済みプロファイルの `skill_commit` を依頼に渡し、Work側 `work_queue.py` は取得したGit HEADと依頼SHAの一致を要求する。受信側 `AutEvidenceVerification` はmanifest・信頼済み依頼・証跡の同SHAを照合する。これらをサーバーの配備HEADと同一にする条件はない。

今回、制作スキル・Python・テンプレート・証跡契約は変更しないため、承認済み固定SHAを維持したまま新しいサーバーSHAを配備できる。依頼と同一SHAのスキル一式を別途取得し、サーバーの新配備HEADでWork側の固定checkoutを置換しない。私有プロファイルの実承認SHAは今回取得しておらず、特定SHAの実機受入は未実施。旧証跡方式・新方式の選択はAUT-008の承認済み切替に従い、設定や証跡の再ラベルは行わない。

## 検証と自己レビュー

既存 `PrivateConfigurationTest` に、テストbootstrapによるスキップを使わず別PHPプロセスで実ローダーを通る17ケースを追加。既存配備試験と同様、固定アカウントのルートだけを一時領域へ置換し、0700／0600の実ファイルを読む。正式有効・欠落・無効・未承認、本番の有効／無効拒否、本番の手動のみ、未承認キー・接尾辞・改行キー、非文字列・NUL、外部値の一致と4経路の不一致を確認する。読込み後は実 `AutQualityRule::requireActive()` と手動 `Publication::requiredChecks()` を呼び、手動14項目の共存も検証する。修正前コードで有効設定が拒否されることも再現した。

| 試験 | 結果 |
|---|---|
| `bin/codex-dev check` | 成功（権限付き実行） |
| `bin/codex-dev exec vendor/bin/phpunit tests/TestCase/Service/Release/PrivateConfigurationTest.php` | 27件・61アサーション成功、0.811秒 |
| `bin/codex-dev exec vendor/bin/phpunit tests/TestCase/Service/Release tests/TestCase/Service/Content tests/TestCase/Content/ContentToolkitTest.php` | 159件・1,150アサーション成功、30.309秒 |
| `bin/codex-dev exec env AUT005_REGISTRATION=1 bash tests/Support/Dev008/run.sh` | 隔離MySQL 59件・11,159アサーション成功、PHPUnit 25.591秒 |
| `bin/codex-dev exec vendor/bin/phpcs --standard=phpcs.xml` | 成功 |
| `bin/codex-dev exec vendor/bin/phpstan analyse --no-progress --memory-limit=512M` | 成功 |
| `git diff --check` | 成功 |

初回の環境チェックはChromium、関連試験とPHPStanはワーカーソケットのサンドボックス制約で失敗し、同じ既存コマンドを権限付きで再実行して成功した。設定ファイルは通常のPHPCS対象外。明示的にPHPCSへ渡すと既存書式違反があるため、無関係な整形は行っていない。

自己レビュー完了。許可追加が固定検証ルート・完全一致キーに限られること、既存の値型と競合検査が後続で必ず実行されること、本番・手動・登録ゲートと制作スキルの差分がないことを確認。追加機能、リファクタリング、DBスキーマ変更、実機操作、問題制作・登録・公開は行っていない。Push後のPR／CIは完了報告で示し、CI完了待ちは行わない。
