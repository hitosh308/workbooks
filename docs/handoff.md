# Codex引継ぎ — GAP-005・GAP-011

## 現在の判定と再開位置

- **STEP5-A・STEP5-Bは隔離検証PASS。STEP5-Cの公開再開は隔離ローカル検証PASS、WDR-08はPARTIAL。**
- STEP5-Cで明示承認、独立台帳のOPEN CAS、承認済み接続先への切替とエポック継承を実装。条件別の確認範囲と残件は本書と実装記録を参照する。
- STEP5-Dは今回対象外。後続着手の判定は変更後CIと残条件を確認して行う。78件の正式受入、本番接続・公開、mainへのマージは保留。
- 次回は本書を含む最新コミットをHEADとして、[既存ドラフトPR #38](https://github.com/hitosh308/workbooks/pull/38) と[同一SHAのCI](https://github.com/hitosh308/workbooks/actions?query=branch%3Afix%2Fgap-005-011-withdrawal) を確認する。
- STEP5-B基準 `de2d8dddf6a92ae713cfd480faa0722e4e227594` の[CI](https://github.com/hitosh308/workbooks/actions/runs/47496332808) は4/4成功。STEP5-C前半の `97b2bb7126cbf1b222ae0104b24526afd3d4ec1a` の[CI](https://github.com/hitosh308/workbooks/actions/runs/47501308963) は3/4成功。
- ブランチは `fix/gap-005-011-withdrawal`、ベースは `main`。新規PR作成は禁止。

## 正本と制約

- [AGENTS.md](../AGENTS.md)、[GAP-011 J06](gap-011.md#j06-隔離復元と公開再開)、[実装・条件別記録](gap-005-011.md) を最初に読む。
- STEP5B-J01案B、STEP4C-D01〜05は承認済み。旧TB47は取得時の由来証拠に限定し、後付け・無条件再署名をしない。
- 未承認DDL・OpenAPI・個人情報の追加保持、認証・認可・排他やTB26保守条件の緩和は禁止。隔離MySQLと架空データのみを使う。
- AUTHORIZEDが残る間はTB26保守停止を維持。旧境界の媒体と必要鍵は、検証・復元可能性が消えるまで保全する。
- 独立証跡やフェンスの欠損・不正・確定不明ではCLOSED。欠損時の再初期化や承認なしの自動OPENは禁止。

## 実装済み

- S029・S030、本人再認証、短命証跡、独立台帳 `PREPARED → pending → AUTHORIZED → COMPLETED`、共通認可と正式退会。
- TB47の5列と専用HMAC、復旧CLI、TB26・TB44保守排他。WDR-01〜07とIAC20〜22の隔離結果は[既存記録](gap-005-011.md#追加実装の隔離検証記録)を参照。
- STEP5-Aは実ダンプ・コピー・期限後消去、独立目録、必要鍵と旧鍵廃棄の制約を検証済み。
- STEP5-BはA/BのUUIDによる再削除、Cの完了CAS、D/Eの受理、TB26・FK・旧TB47・取得証跡を実MySQLで検証済み。
- 復元時に旧会員Session、会員OAuth・保留同意、Guest Session、短命再認証証跡を消去。操作・会員・Guest署名へDB外復元エポックを適用。
- 対象世代と同一数値IDの別世代を保護し、TB26不一致・取得証跡欠損・エポック不一致を拒否。SQL適用、周辺消去、C完了CASのSIGKILL後再試行を確認。
- 管理CLIは `bin/cake isolated_backups` の取得・複製・作業コピー・`close-restore`・`apply-restore` と鍵管理を使う。
- 復元先は別の非公開MySQL。管理処理は公開ゲート排他、単調増加する復元フェンス、対象DBの接続所有リースを保持する。
- 詳細な履歴と媒体別根拠は[STEP5-A](gap-005-011.md#step5-a-実媒体tb47鍵更新)、[STEP5-B](gap-005-011.md#step5-b-隔離mysql適用と退会世代の再削除)、[CI障害修正](gap-005-011.md#step5-b-ci障害修正2026-12-05)を参照。

## STEP5-Cの隔離手順

1. PHPワーカーを更新し、ループバック専用で `php -S 127.0.0.1:PORT -t webroot bin/isolated-http.php` を使う。このルーターでは静的ファイルも共有ゲートを保持する。通常Cake CLIは同じゲートを使う。
2. 従来どおりダンプ取得・作業コピー・`close-restore`・`apply-restore` を行う。運営CLIはソースDBの隔離設定、非公開MySQLの対象ソケット・サーバーUUID・認証情報を使う。
3. `bin/cake isolated_backups inspect-restore DB資産ID` で非機密の要約を確認する。表示された `approval` と `fence` は今回の照会と次のフェンスに結び付く。照会中、通常入口はCLOSED。
4. 運営者が確認した場合のみ `bin/cake isolated_backups open-restore DB資産ID --approve ダイジェスト --fence 照会世代` を実行する。DB・設定等が変化した場合や確定前中断で世代が進んだ場合は照会からやり直す。成功応答を失った場合は同じ引数で独立証跡を再読取する。
5. アプリの `DATABASE_URL` と `DEV004_MYSQL_SOCKET` は承認済み復元先に切り替える。`WITHDRAWAL_RESTORE_APPROVAL` に照会の承認ダイジェスト、`WITHDRAWAL_RECEIPT_BOUNDARY` に `epochDigest` を設定する。環境と鍵世代は鍵状態に一致させる。OPEN確定前や接続先・設定が異なる場合は通常処理を拒否する。
6. 独立台帳の署名付きOPENと最新ルートを毎回確認する。DB外のCLOSED印・ローカル公開ファイル・旧鍵状態の削除や書換えで公開状態を切り替えない。

## 判定と再開位置

- [WDR-08とIAC24〜37の個別判定](gap-005-011.md) に試験済みの範囲と残条件を記録した。IAC31〜33のうち保持と台帳廃棄の連動はSTEP5-Dで扱う。
- OPEN後は会員・Guest・OAuth・保留同意・再認証・操作・移行の旧状態を拒否する。合成Googleのコールバック、新しい会員Session、対照会員と同一数値IDの別世代、学習の書込みを隔離HTTPで確認した。実プロバイダーはDEV-022の範囲。
- OPEN後の新規受付は署名済みルート、復元フェンス、エポック、目録・鍵証跡、MySQLの読取・書込両経路で判定する。独立ストア全体の置換・同時巻戻り耐性はDEV-021/022で実証する。
- 旧TB47は由来の確認専用。旧境界の設定と媒体・必要鍵を保持したまま、新規署名は復元エポックで分離する。公開後の再取得・鍵更新と次の復元セッションのライフサイクルは追加検証が必要。
- 次は現在のHEADのCIを照合する。後続の再開位置はWDR-08／IAC24・26・27・29・34・35・37の残条件と、STEP5-D依存のIAC31〜33。A/B再削除後にAUTHORIZEDが残る場合はTB26保守を閉じたまま、承認済み根拠での完了条件を確認する。
- 実配備ではPHP外の静的配信、稼働中の古いバイナリ、独立ジョブ、外部留保を確認する。管理者認証・通知機能の実装では同じ排出境界を適用する。未実装機能は未判定。

| 条件 | 隔離判定 | 残条件 |
| --- | --- | --- |
| WDR-08 | PARTIAL | 外部配備、媒体と鍵の運用検証 |
| IAC24 | PARTIAL | 全依存行の個別対照 |
| IAC25 | 隔離PASS | A〜Eと旧状態の拒否を確認 |
| IAC26 | PARTIAL | 外部媒体全体の照合 |
| IAC27 | PARTIAL | 独立ストア全体の置換・巻戻り |
| IAC28 | 隔離PASS | 実外部ストアはDEV-021/022 |
| IAC29 | PARTIAL | 独立ジョブ・保守の競合網羅 |
| IAC30 | 隔離PASS | 実配備の停止と再試行はDEV-021/022 |
| IAC31 | PARTIAL | 台帳廃棄と全媒体保持の連動、STEP5-D |
| IAC32 | 未実施 | Bの復元可能期間と台帳保持、STEP5-D |
| IAC33 | 未実施 | 台帳圧縮・廃棄、STEP5-D |
| IAC34 | PARTIAL | 再取得・鍵更新と複数回の復元 |
| IAC35 | PARTIAL | 実VPS再起動・再構築、DEV-021/022 |
| IAC36 | 隔離PASS | 実外部ストアの確定不明はDEV-021/022 |
| IAC37 | PARTIAL | 実配備の静的配信・古いワーカー・独立ジョブ |

## 試験・環境

- A/Bは世代UUIDで再削除、Cは完了CAS、Dは旧TB47照合後の整理、Eは清掃後の受理と別世代保護。TB26現物不一致・取得証跡欠損を拒否。
- 承認なし、DB・取得目録・最新台帳の不一致、誤った接続先、古いフェンスとエポックは安全側停止。署名付きOPENの直前と直後を分けてSIGKILL試験を行った。
- プロセス再起動相当の別CLI・HTTPでOPENとエポックを継承。証跡のタイムアウト、旧台帳への置換、閉鎖証跡の欠損、公開ファイルの巻戻りを拒否。
- HTTPでは旧会員Cookie、Guest、保留同意、OAuth、再認証、操作・移行を拒否し、合成Googleログインと学習の書込みを確認。
- PHP 8.4、`pdo_mysql`、Docker空き容量を開始前に確認。既存 `mysql:8.4.13` を使用し、他の作業資産を削除しない。
- `STEP5_MEDIA_ONLY=1 bash tests/Support/Dev004/run-mysql.sh` は既存イメージと隔離データを利用する。先行DB試験と媒体試験の分離、Guest Session専用領域を維持する。
- 関連単体試験は `vendor/bin/phpunit tests/TestCase/Service/Deletion/IsolatedRestoreFenceTest.php`、`tests/TestCase/Service/Deletion/DeletionLedgerTest.php`、`tests/TestCase/ApplicationTest.php`。
- 静的検査は `composer cs-check` と `composer analyse`。隔離POC-03は24件186アサーション成功。
- 今回はDockerの展開容量不足のため、同じ既存イメージ由来のMySQL 8.4.13を一時Unixソケットで起動し、同じ媒体fixtureを完走した。CIのDockerランナーとは区別する。詳細は[今回の記録](gap-005-011.md)を参照。
- 環境設定の名前と隔離準備は [DEV-004ランナー](../tests/Support/Dev004/run-mysql.sh) と [DEV-008ランナー](../tests/Support/Dev008/run.sh) を参照。鍵・Cookie・個人情報をログに出さない。
- 実VPS再起動・再構築、独立ストレージの権限分離・実バックアップ媒体・外部監視はDEV-021/022へ引き継ぐ。隔離で行っていない実機試験をPASSにしない。
