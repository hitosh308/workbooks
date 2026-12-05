# Codex引継ぎ — GAP-005・GAP-011

STEP5は **PARTIAL**。STEP5-A・WDR-05は隔離検証 **PASS**。STEP5-Bは **PARTIAL**。独立取得証跡、復元用SQL作業コピー、既存許可のCLOSEDと排出まで実装済み。非公開隔離DBへの適用から再開する。

## ブランチと基準

- リポジトリは `hitosh308/workbooks`。作業ブランチは `fix/gap-005-011-withdrawal`。
- [ドラフトPR #38](https://github.com/hitosh308/workbooks/pull/38) を継続使用。ベースは `main`。
- 今回の基準は `2635b2c5d4d48f1c224b91b3e687b956fb06d72e`。[基準CI](https://github.com/hitosh308/workbooks/actions/runs/47478835639) は3分割成功、`checks` の隔離MySQLステップ失敗。過去の[CI](https://github.com/hitosh308/workbooks/actions/runs/47478047700) は全4ジョブキャンセル。
- 最新のコードと引継ぎの基準は、隔離DB試験と媒体試験の連続実行を修正したコミット。再開時は `git log -1 --format=%H -- docs/handoff.md` とPRのHEADを照合する。[最新CI](https://github.com/hitosh308/workbooks/actions?query=branch%3Afix%2Fgap-005-011-withdrawal) は同じSHAの実行を参照する。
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

## STEP5-B 取得証跡と閉鎖

- [J01承認と条件別記録](gap-005-011.md#step5-b-j01承認と残件対応partial)。案B「独立取得証跡と復元先の現物照合」を承認済み。
- `acquire` は既存公開ゲート、復元フェンス、MySQL READロックで取得を保護し、取得時台帳ルート、スキーマとTB47の検証ダイジェスト、必要鍵、取得境界、実媒体SHA-256を独立ダイジェスト付き目録で確定する。取得元MySQLにはDBの `LOCK TABLES` 権限が必要。台帳オブジェクトと独立最新証跡は事前準備済みのものを使う。
- `stage-restore 作業ID 元媒体ID --boundary 取得境界` は実媒体、派生関係、取得証跡、取得時の台帳ルートへの到達性、必要鍵を照合し、SQL作業コピーを登録する。旧媒体には取得証跡を付与しない。CLOSED操作の前に作業コピーを準備する。
- `close-restore` は独立証跡ディレクトリの `restore-closed` に復元セッションを記録し、`publication` をCLOSEDにしてから既存共有許可を排出する。同じ操作の再試行は同じ復元セッションを保持。実運用の独立証跡は再起動・再構築後にも残る配置が必要。試験は専用の一時領域を使用。
- 実MySQL 8.4.13の媒体試験は成功。独立ワーカーと直接SQL更新の排他、証跡・ルート・鍵の異常拒否、旧媒体、CLOSED直後のSIGKILL・再試行を確認。既存隔離DB 5件・471アサーション、既存フェンス6件・14アサーション、規約と静的解析も成功。
- SQL適用経路、復元DB資産、再削除、旧TB47やEの現物照合、全入口・ジョブの閉鎖とVPS再起動試験は未実施。復元先の公開は保留。

## 残件と次回の再開位置

1. **STEP5-B／WDR-08・IAC24〜37** — [J05](gap-011.md#j05-保持と安全な消去)・[J06](gap-011.md#j06-隔離復元と公開再開) に従い、`IsolatedBackupMedia::stageRestore` と `MemberAdmission::closeForRestore` の先から再開。CLOSEDと排出済みを確認できる同じ管理フェンス内で、通常DBとは別の非公開・ジョブ停止済みMySQLを識別してから実ダンプを適用する。DB資産をSQL適用前に目録登録し、途中停止と再試行を実MySQLで検証する。
2. 固定した最新台帳からAUTHORIZED・COMPLETED世代を再適用し、旧認証・ゲスト・操作文脈を失効する。旧境界のTB47行は由来検証専用とし、新境界での現物再検証まで閉鎖を維持する。
3. STEP5-Cは着手保留。STEP5-Dで台帳廃棄と媒体の復元不能確認を整合させ、履歴圧縮・廃棄後もJ01の認証フロー世代を単調増加させる。
4. スナップショット・差分・binlog・レプリカ・外部コピー等の取り扱い、実ストレージ・運用鍵・権限分離・監視はDEV-021以降。DEV-022は実環境受入。78件の正式受入と本番公開は保留。

## 隔離環境と試験コマンド

- 新規チェックアウトでは `composer install` と `cp config/app_local.example.php config/app_local.php` を行う。隔離ランナーが `DATABASE_URL` を設定する。
- PHP 8.4（`pdo_mysql` 等）、Composer、Docker／MySQL 8.4、Python 3／Playwright、Chromium。依存の指定版は[CI定義](../.github/workflows/ci.yml)を参照。
- 試験ランナーが隔離DB名 `dev004_sandbox`、Unixソケット、UTC、架空データ、専用台帳・独立証跡と鍵を準備する。Chromiumのパスは必要時に `DEV008_CHROMIUM` で指定する。
- 運営CLIの隔離設定は `WITHDRAWAL_ADMISSION=isolated`、書込み時は `WITHDRAWAL_RECOVERY=isolated`。TB26・TB44の隔離保守は `WITHDRAWAL_MAINTENANCE=isolated`、TB44の適用には `OPERATION_RECEIPT_PURGE=1` も必要。
- TB47のDB外設定は `WITHDRAWAL_RECEIPT_ENVIRONMENT`、`WITHDRAWAL_RECEIPT_BOUNDARY`、`WITHDRAWAL_RECEIPT_KEY`、必要時のみ `WITHDRAWAL_RECEIPT_PREVIOUS_KEY`。名前と配置は[ランナー](../tests/Support/Dev008/run.sh)と[設計記録](gap-005-011.md#step4-c-追加実装)を参照。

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
