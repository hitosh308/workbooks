# Codex引継ぎ — GAP-005・GAP-011

## STEP6の結論

- **既存機能と対応媒体の範囲で隔離実装は完了。** 78件は隔離PASS 65、PARTIAL 11、BLOCKED 2。実配備判定は全件未判定。WDR-01〜07は隔離PASS、WDR-08はPARTIAL。[最終判定・個別根拠](gap-005-011.md#step6-最終統合検証)
- ブランチ `fix/gap-005-011-withdrawal` の[ドラフトPR #38](https://github.com/hitosh308/workbooks/pull/38)を継続。検証基準 `77f0a6627e4577014f176cffbca58cd82968faa2` の[CI](https://github.com/hitosh308/workbooks/actions/runs/47563510744)は4/4成功。STEP6の追加は結果画面の案内と対象試験（1件9アサーション）。再開時は[現行HEADのCI](https://github.com/hitosh308/workbooks/actions?query=branch%3Afix%2Fgap-005-011-withdrawal)を照合する。
- 同一HEADのCI成功とオーナー最終承認を条件に、隔離実装としてマージ可。公開判定・退会有効化・ISS-001解消は実配備ゲートの完了後。オーナーの最終承認まで本番公開、新規PR、mainへのマージは保留。

## 再開位置と残課題

- [AGENTS.md](../AGENTS.md)、[GAP-011](gap-011.md)、[GAP-021](gap-021.md)、[公開前の必須ゲート](gap-005-011.md#本番公開前の必須ゲート)を確認する。
- DEV-021で外部台帳・独立証跡と権限分離、バックアップ全系統の目録と復元不能証跡、旧版・鍵の保持／廃棄、共有短命ストア、監視・監査・運営照会を確定する。復元DBは隔離目録で `unknown` を維持する。未確定の媒体と関連台帳・必要鍵を保持する。
- DEV-022で実Googleの署名済み鮮度、独立領域の同時巻戻り・欠損・確定不明、実VPS再起動／再構築、全ワーカー・CLI・静的配信・独立ジョブの閉鎖と承認再開、全媒体の消去と多重復元を実証する。
- DEV-015/019で管理者認証・監査、報告・資格希望・添付・通知キュー等の削除と停止主体照合を実装し、DEV-022で受け入れる。GAP-017の認可・秘匿とGAP-016の横断E2Eも公開前に実施する。
- 未解決AUTHORIZEDが一件でも残る間は新規登録とTB26保守の停止を維持する。欠損・確定不明・再CLOSED中断時は閉鎖を維持し、最新証跡とフェンスを照合する。旧TB47の後付け・無条件再署名、欠損時の再初期化、承認なしのOPENは禁止。

## 隔離試験の入口

- `STEP5_MEDIA_ONLY=1 bash tests/Support/Dev004/run-mysql.sh`。別MySQL・架空データで [媒体fixture](../tests/Support/Deletion/backup-media-mysql.php) を実行する。
- 隔離管理は `bin/cake isolated_backups` の取得・複製・作業コピー・`close-restore`・`apply-restore`。専用の非公開復元先で `inspect-restore` を実行し、同じ承認とフェンスでのみ `open-restore --approve … --fence …` を実行する。新ワーカーの `DATABASE_URL` と `DEV004_MYSQL_SOCKET` は承認済みの読書きDB、`WITHDRAWAL_RESTORE_APPROVAL` は承認ダイジェスト、`WITHDRAWAL_RECEIPT_BOUNDARY` は現行 `epochDigest` を使う。承認後に条件が変わった場合は照会からやり直し、確定応答だけ失った場合は同じ引数で最新独立証跡を照合する。
- 隔離HTTPはループバックの `php -S 127.0.0.1:PORT -t webroot bin/isolated-http.php`。通常CLIも同じゲートを使う。[OPENの照合](gap-005-011.md#step5-c-明示承認と復元先でのopen2026-12-05) · [台帳圧縮と鍵の扱い](gap-005-011.md#step5-d-台帳保持圧縮と繰り返し復元2026-12-05)
- `compact-ledger` と `erase 資産ID` は目録とフェンス下で実行する。中断後は最新ルート、最低有効世代、消去証跡を照合して再試行する。OPEN後の再取得・鍵更新には現行の承認済み接続を使い、次の復元は別の非公開MySQLで新規に照会・承認する。
