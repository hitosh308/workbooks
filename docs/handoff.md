# Codex引継ぎ — GAP-005・GAP-011

STEP4-C追加実装は **PARTIAL**。隔離環境のTB47・自動復旧は実装済み。次はSTEP5の隔離実装とWDR-05残件の接続から再開する。

## ブランチと基準

- リポジトリは `hitosh308/workbooks`。作業ブランチは `fix/gap-005-011-withdrawal`。
- [ドラフトPR #38](https://github.com/hitosh308/workbooks/pull/38) を継続使用。ベースは `main`。
- 引継ぎの実装・検証基準は `e7ddeace8b83f347fffcd47c3b91445c67a21f86`。[基準CIは4/4成功](https://github.com/hitosh308/workbooks/actions/runs/47474667792)。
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
- WDR-01〜04・06〜07はPASS。WDR-05の改ざん・欠損・異なる環境や復元境界・旧鍵欠損の拒否を確認。
- IAC20・21・22は各62/62経路PASS。正式退会E2E、無効時503・証跡非消費、認証・学習回帰も基準CIで成功。
- ケース別結果は[実装・試験記録](gap-005-011.md#追加実装の隔離検証記録)を参照。

## 未解消事項とSTEP5の再開位置

1. **WDR-05残件** — 独立資産目録で、未完了確認行と復元可能なバックアップ・派生コピーに必要な旧鍵を追跡する。安全性を証明できない通常鍵更新・廃棄を止める配備境界を実証する。
2. **WDR-08／IAC24〜37** — [J05](gap-011.md#j05-保持と安全な消去)・[J06](gap-011.md#j06-隔離復元と公開再開) を起点に、復元管理排他・独立フェンス・隔離DBへの実復元から進める。
3. 固定した最新台帳からAUTHORIZED・COMPLETED世代を再適用し、全旧認証・ゲスト・操作文脈を失効。TB47の旧境界行は現在の完了証拠に使わず、再検証まで閉鎖を維持する。
4. 台帳廃棄と媒体の復元不能確認を整合させる。履歴の圧縮・廃棄後もJ01の認証フロー世代を単調増加させる。
5. 実ストレージ・運用鍵・権限・監視はDEV-021、実環境受入はDEV-022。78件の正式受入と本番公開は保留。

## 隔離環境と試験コマンド

- PHP 8.4（`pdo_mysql` 等）、Composer、Docker／MySQL 8.4、Python 3／Playwright、Chromium。依存の指定版は[CI定義](../.github/workflows/ci.yml)を参照。
- 試験ランナーが隔離DB名 `dev004_sandbox`、Unixソケット、UTC、架空データ、専用台帳・独立証跡と鍵を準備する。Chromiumのパスは必要時に `DEV008_CHROMIUM` で指定する。
- 運営CLIの隔離設定は `WITHDRAWAL_ADMISSION=isolated`、書込み時は `WITHDRAWAL_RECOVERY=isolated`。TB26・TB44の隔離保守は `WITHDRAWAL_MAINTENANCE=isolated`、TB44の適用には `OPERATION_RECEIPT_PURGE=1` も必要。
- TB47のDB外設定は `WITHDRAWAL_RECEIPT_ENVIRONMENT`、`WITHDRAWAL_RECEIPT_BOUNDARY`、`WITHDRAWAL_RECEIPT_KEY`、必要時のみ `WITHDRAWAL_RECEIPT_PREVIOUS_KEY`。名前と配置は[ランナー](../tests/Support/Dev008/run.sh)と[設計記録](gap-005-011.md#step4-c-追加実装)を参照。

```bash
composer validate --strict
composer check
bash tests/Support/Dev004/run-mysql.sh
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
