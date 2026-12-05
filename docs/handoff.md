# Codex引継ぎ — GAP-005・GAP-011

STEP5-A・WDR-05は隔離検証 **PASS**。STEP5-BのA〜E実媒体・異常系はローカル隔離MySQLで成功し、最終判定は最新HEADのCI結果に従う。WDR-08全体は公開再開フェンスの検証まで **PARTIAL**。最新の判定・再開位置はこのファイル末尾を参照。

## ブランチと基準

- リポジトリは `hitosh308/workbooks`。作業ブランチは `fix/gap-005-011-withdrawal`。
- [ドラフトPR #38](https://github.com/hitosh308/workbooks/pull/38) を継続使用。ベースは `main`。
- 今回作業の基準HEADは `a854783485a8198f249f5cbcbf088cd79a87fda9`。[基準CIは4/4成功](https://github.com/hitosh308/workbooks/actions/runs/47482781706)。変更後の結果とは区別する。
- 再開時にPR #38のHEADと `git log -1 --format=%H -- docs/handoff.md` を照合し、[同じSHAのCI](https://github.com/hitosh308/workbooks/actions?query=branch%3Afix%2Fgap-005-011-withdrawal) を確認する。
- STEP4-Cの実装・検証基準は `e7ddeace8b83f347fffcd47c3b91445c67a21f86`。[基準CIは4/4成功](https://github.com/hitosh308/workbooks/actions/runs/47474667792)。
- 引継ぎ作成時のリモートmainは `e32945fca123b81c6f6dce8012f85d2c953fa9e6`。再開時にHEAD・PR・main・CIを再確認する。

## 承認済み仕様と正本

- [GAP-005・011の実装記録](gap-005-011.md#step4-c-追加実装) — STEP4-C、WDR-01〜08、IAC20〜22、既存78条件への対応。
- [GAP-011](gap-011.md) のJ01〜08、D01〜04 — 独立台帳、状態遷移、J05の保持、J06の隔離復元と公開再開。
- [GAP-021](gap-021.md) のJ01〜08 — Google本人再認証、DB UTCの鮮度、証跡と操作文脈。
- [DB設計差分](db-design-delta.md) — TB47の承認済み5列、命名・制約、適用前後の表数・列数。
- [GAP-008引継ぎ](gap-008-handoff.md) と [GAP-001](gap-001.md) — TB26の元Guest絶対期限、再移行防止、履歴移行。
- STEP4B-J01は認証フロー世代。STEP4C-J01案BとSTEP4C-D01〜05は承認済み。TB47は削除と同一TXでINSERTし、専用HMACを外部復元境界へ結合する。
- [AGENTS.md](../AGENTS.md) と [CI定義](../.github/workflows/ci.yml) を作業・検証の入口とする。

## 実装済み

- 隔離環境のS029・S030、本人再認証、署名付き退会確認、短命証跡の一回消費。
- 独立台帳の `PREPARED → pending → AUTHORIZED → COMPLETED`、最新証跡CAS、登録世代と共通認可。不可逆確定点はAUTHORIZEDのCAS。
- 正式DB削除、TB26最小化、全端末失効、短命証跡とOAuth・保留同意ファイルの消去、完了表示。
- [TB47マイグレーション](../config/Migrations/20261205000001_CreateWithdrawalDeletionReceipts.php) と [TB47検証](../src/Service/Deletion/WithdrawalDeletionReceipts.php)。削除TXと確認行が原子的。
- 有効な確認行から異常終了後に再開し、周辺状態を再確認してCOMPLETEDを確定。根拠不足の旧操作はAUTHORIZEDを維持。
- [回復サービス](../src/Service/Deletion/WithdrawalRecovery.php) と既存 `recover_withdrawals` で照会・再試行・完了確認行の清掃。
- TB26・TB44保守の排他。AUTHORIZEDが残る間のTB26保守停止を維持。

## 検証済み

- 空DBへの全適用、既存DBへのTB47追加、前進復旧、物理 **33表288列**。隔離DB専用PHPUnitは5件・471アサーション。
- WDR-01〜07の隔離条件はPASS。WDR-05の既存条件はSTEP4-Cの記録を参照。STEP5-Aでは実ダンプ・コピー・期限後消去、取得中および消去直後のSIGKILL、目録欠損・改ざん、旧鍵廃棄・更新条件、取得との両順序の競合、旧ワーカー拒否を確認。
- IAC20・21・22は各62/62経路PASS。正式退会E2E、無効時503・証跡非消費、認証・学習回帰も基準CIで成功。
- ケース別結果は[実装・試験記録](gap-005-011.md#追加実装の隔離検証記録)を参照。

## STEP5-A 実媒体と鍵管理

- [実装・検証結果](gap-005-011.md#step5-a-実媒体tb47鍵更新) を参照。取得・コピー・期限後消去、独立目録、TB47鍵照合を同じ復元フェンスに接続した。
- [管理CLI](../src/Command/IsolatedBackupsCommand.php) の `acquire ID`、`copy 新ID 元ID`、`erase ID`、`rotate-key`、`discard-previous-key`。隔離MySQLの完全な論理SQLダンプと完全コピーを扱う。内部実装は [IsolatedBackupMedia](../src/Service/Deletion/IsolatedBackupMedia.php)。
- 排他順は既設公開ゲート→復元管理フェンス→DBロック。作業開始・終了、取得境界、派生元、必要鍵世代、SHA-256、終了から30日、確定消去証跡を外部目録へ保存する。進行状態不明・未知の媒体・目録や証跡の不一致では安全側停止する。
- 管理モードは独立証跡付き鍵状態を使い、最新鍵世代と環境・境界が一致するワーカーだけに署名を許可する。現用と旧鍵1本を使い、旧鍵が必要なTB47・媒体がある場合は通常更新も止める。
- 隔離管理モードの初回準備は [MySQL試験の provision](../tests/Support/Deletion/backup-media-mysql.php) を参照。専用 `/dev/shm` 配下のプライベートな公開許可ルート、既設 `gate.lock` と `restore/lock`、初回だけ世代 `0`・空目録・鍵状態、別デバイスに独立ダイジェストを準備する。既存ワーカーを停止し、モード `ready:managed-receipts` をセットする。状態の欠損時は再準備しない。
- 管理モードのワーカーは `WITHDRAWAL_RECEIPT_GENERATION` と環境・境界を鍵状態に一致させる。鍵文字列の環境変数は既存隔離回帰モードでのみ使用する。新しい復元境界への切替と安全な再開はSTEP5-B以降。

## STEP5-B 適用と再削除

- [承認、条件別判定、媒体別結果](gap-005-011.md#step5-b-隔離mysql適用と退会世代の再削除) を参照。J01案B承認済み。追加オーナー判断事項なし。
- SQL適用前に `stage-restore 作業ID 元媒体ID --boundary 取得境界`、次に `close-restore`。独立側の閉鎖記録を先に確定し公開ゲートをCLOSEDにする。排出後に独立最新台帳を固定する。
- `apply-restore DB資産ID 作業ID` は同じゲートと復元フェンスを保持。 `WITHDRAWAL_RESTORE_SOCKET`、 `WITHDRAWAL_RESTORE_SERVER_UUID`、 `WITHDRAWAL_RESTORE_PASSWORD` は非公開・ジョブ停止済みの別MySQLを事前配置して設定。具体的な権限と起動設定は[隔離ランナー](../tests/Support/Dev004/run-mysql.sh)。
- 目録の `applying` はSQL途中、 `sql-verified` はSQLと現物照合済み、 `replayed` は現存退会世代のDB再削除済み、 `evidence-insufficient` は消去済み世代の受理停止。再試行は同一のDB資産IDと作業IDで実行する。復元中の資産を消去せず、通常公開を保留する。
- 隔離MySQL 8.4.13と独立PHPワーカーでA〜E、SQLと再削除途中のSIGKILLと再試行、台帳異常、pending、鍵更新とTB26保守の競合を確認した。既存隔離DBは5件・471アサーション、復元フェンスは6件・14アサーション。
- A/Bでは現存するAUTHORIZED・COMPLETED世代を再削除。C/D/Eでは取得時・最新の固定台帳、TB47またはその清掃状態、取得境界のTB26ダイジェストと復元現物を照合する。元Guest期限の推定や旧TB47・取得証跡の後付けはしない。

## 残件と次回の再開位置

1. **STEP5-B** — C/D/Eの受理条件、TB26現物照合、完了CAS、旧TB47整理、復元境界の短命状態消去を実装済み。変更後の隔離MySQL CIが未確定なら実行中として扱い、結果を確認してSTEP5-B完了を確定する。
2. **STEP5-C** — 必要範囲の旧会員・Guest Session、OAuth/保留同意、短命再認証証跡、操作文脈の失効・物理消去を先行実装した。残るHTTP入口・ジョブ・通知の閉鎖、VPS再起動、正式OPEN、運営者承認、公開先切替の検証へ着手可能。
3. STEP5-Dで台帳廃棄と媒体の復元不能確認を整合させ、履歴圧縮・廃棄後もJ01の認証フロー世代を単調増加させる。外部媒体、実ストレージ、運用鍵、権限分離、監視はDEV-021以降。DEV-022は実環境受入。78件の正式受入、本番公開、mainへのマージは保留。

## 隔離環境と試験コマンド

- 新規チェックアウトでは `composer install` と `cp config/app_local.example.php config/app_local.php` を行う。隔離ランナーが `DATABASE_URL` を設定する。
- PHP 8.4（`pdo_mysql` 等）、Composer、Docker／MySQL 8.4、Python 3／Playwright、Chromium。依存の指定版は[CI定義](../.github/workflows/ci.yml)を参照。
- 試験ランナーが隔離DB名 `dev004_sandbox`、Unixソケット、UTC、架空データ、専用台帳・独立証跡と鍵を準備する。Chromiumのパスは必要時に `DEV008_CHROMIUM` で指定する。
- 運営CLIの隔離設定は `WITHDRAWAL_ADMISSION=isolated`、書込み時は `WITHDRAWAL_RECOVERY=isolated`。TB26・TB44の隔離保守は `WITHDRAWAL_MAINTENANCE=isolated`、TB44の適用には `OPERATION_RECEIPT_PURGE=1` も必要。
- TB47のDB外設定は `WITHDRAWAL_RECEIPT_ENVIRONMENT`、`WITHDRAWAL_RECEIPT_BOUNDARY`、`WITHDRAWAL_RECEIPT_KEY`、必要時のみ `WITHDRAWAL_RECEIPT_PREVIOUS_KEY`。名前と配置は[ランナー](../tests/Support/Dev008/run.sh)と[設計記録](gap-005-011.md#step4-c-追加実装)を参照。

## 最新更新 — STEP5-B 最終残件（2026-12-05）

- 基準コミットは `a854783485a8198f249f5cbcbf088cd79a87fda9`。作業ブランチ `fix/gap-005-011-withdrawal`、既存ドラフトPR #38を継続する。新規PR・mainへのマージはしない。
- Cは取得時AUTHORIZEDと有効な旧TB47、取得証跡、TB26現物を照合し、周辺状態消去後に独立台帳CASでCOMPLETEDへ進める。Dは取得時・最新COMPLETEDと実在する旧TB47を照合し、CLOSEDの復元フェンス下で整理する。Eは取得時・最新COMPLETED、TB26/FK/依存現物を照合し、同じ数値IDの別世代を保護する。
- 取得時TB26 SHA-256は復元現物の同一性確認専用。C/Dの元Guest期限の正しさは削除TX内の旧TB47に依拠し、Eは取得時と最新のCOMPLETEDを利用する。ダイジェストだけから期限を推定しない。取得TB26不一致または取得証跡なしは受理拒否。
- CLOSED境界でmember_sessions、会員ログインSession内のOAuth・保留同意、Guest Session/pending、短命再認証証跡を物理消去する。会員/Guest署名と操作文脈にDB外の復元エポックを適用し、閉鎖証跡に結び付かないエポックはfail-closed。消去中SIGKILLとCの完了CAS直後SIGKILLから同一作業を再試行する。正式OPEN・運営者承認・公開先切替は未実施。
- PHP 8.4のPHPUnit 287件・1771 assertions成功、57件は専用MySQL環境未設定でskip。PHPCSとPHPStanは成功。ローカルの実MySQL媒体試験はMySQL 8.4.13イメージ展開時のDocker空き領域不足で開始できなかった。変更後MySQL CIの確認を待つ。基準時点のCIは4/4成功で、変更後CIとは区別する。
- 現時点のSTEP5-Bは実装完了・変更後MySQL CI確認待ち。CI成功後に完了可否を確定する。STEP5-Cの残工程には着手可能。WDR-08全体PASS、IAC24〜37の全件判定、78件の正式受入、本番公開、mainへのマージは保留。

```bash
composer validate --strict
composer cs-check
composer analyse
vendor/bin/phpunit tests/TestCase/Service/Deletion/IsolatedRestoreFenceTest.php
STEP5_MEDIA_ONLY=1 bash tests/Support/Dev004/run-mysql.sh
GAP011_FINALIZE=1 bash tests/Support/Dev008/run.sh
GAP011_DELETE=1 bash tests/Support/Dev008/run.sh
for part in 1 2 3 4; do
  GAP011_ADMISSION=1 GAP011_IAC21_PART="$part" bash tests/Support/Dev008/run.sh || break
done
```

隔離設定済みの運営環境で `bin/cake recover_withdrawals` は照会。 `--cleanup-receipts` は完了確認行の清掃対象を照会し、`--apply` を付けた場合だけ実行する。

## 制約

- 隔離環境と架空データを使用する。本番接続・デプロイ・有効化は禁止。
- 未承認DDL・OpenAPI・個人情報保持の変更、認証・認可・排他やTB26保守条件の緩和は禁止。
- 台帳異常、根拠不足、復元フェンス未確認は安全側停止。復元したTB47だけで完了や公開を判断しない。
- mainへのマージ、新規PR作成は禁止。既存ブランチとドラフトPR #38を維持する。


## 最新更新 — STEP5-B CI障害修正（2026-12-05）

- 今回の作業開始HEADは `ddbb30aa025a7dc866fed25b87d7b57d18f1e521`。[失敗CI](https://github.com/hitosh308/workbooks/actions/runs/47489258239) の媒体試験準備では、会員Sessionフィクスチャの期限1日が既存の30日CHECKに違反した。修正後に、CLOSED中の隔離DB確認と、C完了CAS後の資産目録の旧台帳版を使った再試行にも不整合を確認した。原因・修正・試験詳細は[STEP5-B CI障害修正](gap-005-011.md#step5-b-ci障害修正2026-12-05)を参照。
- 既存制約どおりのSessionフィクスチャ、隔離DBを確認するストレージ、CLOSEDと復元フェンスで限定した完了CAS、完了遷移だけを認める目録の版照合を適用。復旧マーカーなしの短命証跡・独立ダイジェスト不一致は拒否する。通常CAS、認証、認可、排他、TB26保守を緩和していない。
- PHP 8.4.28・`pdo_mysql`・MySQL 8.4.13で `STEP5_MEDIA_ONLY=1 bash tests/Support/Dev004/run-mysql.sh` は `dd05450` 時点で成功。A/Bの再削除、Cの完了CASと直後のSIGKILL後再試行、D/Eの受理、同一数値IDの別世代、TB26不一致・取得証跡欠損拒否、エポック・短命証跡不一致拒否、周辺状態消去中のSIGKILL後再試行とCLOSED維持を確認した。
- Composer厳格検証・PHPCS・PHPStan、台帳／復元フェンス24件97アサーション、短命証跡ストア4件15アサーション、正式退会と会員削除の隔離MySQL・Chromium回帰は成功。全PHPUnitは287件1,778アサーションで、専用環境未設定の56件はskip。変更後のCIで専用DB・全経路の回帰を確認する。
- 作業ブランチは `fix/gap-005-011-withdrawal`、既存[ドラフトPR #38](https://github.com/hitosh308/workbooks/pull/38)。再開時はリモートHEADと、この文書を含む最新コミットの[CI](https://github.com/hitosh308/workbooks/actions?query=branch%3Afix%2Fgap-005-011-withdrawal)を確認する。最新CIが全ジョブ成功した場合にSTEP5-Bを隔離検証PASSとし、それまではCI確認待ちとする。
- STEP5-C残工程は最新CIの成功確認後に着手可能。WDR-08は公開再開フェンスの検証完了までPARTIAL。STEP5-D、IAC24〜37の全件判定、78件の正式受入、本番公開、mainへのマージは保留。追加オーナー判断事項はない。


## 最新更新 — STEP5-B CI追試（2026-12-05）

- `dd05450f92f0637c0f4410e1a367eb585300dfe1` の[CI 47494470430](https://github.com/hitosh308/workbooks/actions/runs/47494470430) は3/4ジョブ成功。失敗した媒体Bは、先行DB試験が残した架空TB26行2件の未最小化ハッシュを `MemberDeletion::verifyRestoreMigrations` が `RuntimeException: Restore migration state unverifiable` と拒否した。照合条件は正しく、緩和しない。
- [ランナー](../tests/Support/Dev004/run-mysql.sh)はDB試験の終了後に同じMySQLイメージから新しい使い捨てサーバーを起動し、媒体試験のGuest Sessionも専用一時アプリ領域に分離する。既存ファイルは削除・移動しない。証跡不一致の拒否がSQL照合後の目的位置で起きたことを試験で明示する。
- 最終版の `bash tests/Support/Dev004/run-mysql.sh` はDB試験5件・471アサーションと媒体A〜E・異常系・再試行を成功。先行試験のGuestファイル8件は内容・権限を保持。正式退会・会員削除回帰、PHPUnit等は一つ前の更新の記録を参照。
- この更新を含む最新HEADの[CI](https://github.com/hitosh308/workbooks/actions?query=branch%3Afix%2Fgap-005-011-withdrawal)が全ジョブ成功した場合にSTEP5-Bを隔離検証PASSとし、STEP5-C残工程に着手可能。それまではCI確認待ち。WDR-08はPARTIAL、STEP5-D・78件の正式受入・本番公開・mainへのマージは保留。追加オーナー判断事項はない。
