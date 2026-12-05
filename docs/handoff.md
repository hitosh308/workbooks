# Codex引継ぎ — GAP-005・GAP-011

## 現在の判定と再開位置

- **STEP5-A・STEP5-Bは隔離検証PASS。STEP5-CはPARTIAL、WDR-08はPARTIAL。**
- STEP5-Cの残工程は承認済み。今回の作業は入口の排出と暫定照会まで。運営者承認、条件付きOPEN、接続先切替とOPEN後の実経路検証は未完了。
- **STEP5-Dには進まない。** 78件の正式受入、本番接続・公開、mainへのマージは保留。
- 次回は本書を含む最新コミットをHEADとして、[既存ドラフトPR #38](https://github.com/hitosh308/workbooks/pull/38) と[同一SHAのCI](https://github.com/hitosh308/workbooks/actions?query=branch%3Afix%2Fgap-005-011-withdrawal) を確認する。
- 作業開始基準は `de2d8dddf6a92ae713cfd480faa0722e4e227594`、[基準CI](https://github.com/hitosh308/workbooks/actions/runs/47496332808) は4/4成功。今回変更後のCIと区別する。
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

## STEP5-Cの今回の変更

- CakePHPのHTTP処理に共有排出許可を追加。AssetMiddleware・RoutingMiddlewareの前から応答構築まで保持し、CLOSED発行後の新規処理を拒否する。
- 通常のCake CLIも共有許可を保持。隔離バックアップ管理CLIは既存の管理排他・CLOSED検査を使う。
- 会員認可は既存どおり独立台帳の最新ルートと署名を確認し、欠損・破損・タイムアウトでは旧許可を使わない。復元前の匿名公開ページは台帳障害時も利用できる既存仕様を維持する。
- 独立CLOSED印だけを取り除いても、復元台帳アンカーまたは復元エポックが残れば通常許可を拒否する。
- 前回の復元フェンス世代が変わっていない場合だけ、**次の新しい世代**を取得する条件付きAPIを追加。旧世代の再利用はしない。
- `bin/cake isolated_backups inspect-restore DB資産ID` はCLOSED・管理フェンス下の暫定照会。既存資産・取得証跡、最新台帳、対象MySQL、スキーマ、FK、旧SessionとTB47、TB26、復元エポックを照合し、非機密の要約とDB内容の指紋を出力する。
- 照会の `status=preliminary-only`、`openAuthorized=false` は承認や公開許可ではない。DB指紋を承認・CASに束縛する仕組みはまだない。
- PHPを通さずWebサーバーが直接返す静的ファイルはmiddleware外。古いワーカー、独立ジョブ・将来の管理者機能・通知機能も、実配備側の経路・停止・排出を別途検証する。未実装機能を検証済みにしない。
- CLOSED印・台帳アンカー・エポックを独立側でまとめて欠損させた場合や復元前の独立状態一式へ巻き戻した場合は、現在の初期状態と区別できない。単独欠損の拒否だけで全巻戻り耐性を主張しない。

## 次回の具体的な作業

1. PHPを通らない静的配信を含む実装済み全入口と、PHPワーカー・保守CLI・実装済みジョブを隔離構成で閉鎖・排出。後続DEVの未実装管理機能・通知送信には同じ境界の適用を明記する。
2. 暫定照会の結果と承認を分離し、環境ID、復元セッション、DB資産、実際のMySQL UUIDとソケット識別、最新台帳、フェンス、エポック、検証結果、運営者の明示承認を結合する。
3. DBを読取排他で固定した最終再検証と、同じ独立証跡上の条件付きOPEN CASを接続する。台帳・DB・接続先・フェンス・エポック・目録の変化や未承認なら拒否する。
4. CAS応答消失は最新独立証跡で照合し、確定不明の間は閉鎖する。OPEN後のアプリ接続が照合済み復元先と一致することを毎回保証する。
5. 古いワーカーや設定の再利用で旧状態を復活させない。独立CLOSED印を単に削除して公開しない。OPEN後も認証エポックを継承し、旧媒体を検証できる旧境界・鍵を保全しつつ新境界を適用する。
6. A/Bの再削除後にAUTHORIZEDが残った場合、通常回復が新境界のTB47不在で完了できない点を確認し、既承認J06/J01の根拠を損なわずに再開可能な処理を検証する。
7. 未承認・誤接続先・承認後変更・台帳変化・古いフェンス／エポック・タイムアウト・競合・SIGKILL・応答消失・再起動・ゲート欠損／破損／巻戻りを試験する。
8. OPEN後の実経路で旧Cookie、Guest、OAuth、保留同意、再認証、旧操作・移行文脈を拒否し、新規ログイン・学習、別世代・対照会員の正常利用を確認する。
9. A〜Eと正式退会回帰を確認し、[WDR-08とIAC24〜37の個別判定](gap-005-011.md)を更新する。STEP5-D依存条件は残す。

## 個別判定の現在地

| 条件 | 隔離判定 | 主な残件 |
| --- | --- | --- |
| WDR-08 | PARTIAL | 明示承認・OPEN・復元先での実利用 |
| IAC24 | PARTIAL | 全依存行と公開後の別世代利用 |
| IAC25 | PARTIAL | 旧認証・操作文脈のOPEN後の拒否 |
| IAC26 | PARTIAL | 独立証跡の全障害条件 |
| IAC27 | PARTIAL | 独立ストア全体の置換・巻戻り |
| IAC28 | PARTIAL | OPEN後のタイムアウトと旧許可キャッシュ |
| IAC29 | PARTIAL | 復元と保守の競合網羅 |
| IAC30 | PARTIAL | OPEN直前・確定時の異常終了 |
| IAC31 | PARTIAL | 台帳廃棄と媒体保持の連動、STEP5-D |
| IAC32 | 未実施 | Bの復元可能期間と台帳保持、STEP5-D |
| IAC33 | 未実施 | 台帳圧縮・廃棄、STEP5-D |
| IAC34 | PARTIAL | 新境界切替後の旧媒体と鍵の検証 |
| IAC35 | PARTIAL | 実VPS再起動、DEV-021/022 |
| IAC36 | PARTIAL | 運営者承認・OPEN CASと応答消失 |
| IAC37 | PARTIAL | 直接静的配信・古いワーカー・全ゲート障害 |

## 試験・環境

- PHP 8.4、`pdo_mysql`、Docker空き容量を開始前に確認。既存 `mysql:8.4.13` を使用し、他の作業資産を削除しない。
- `STEP5_MEDIA_ONLY=1 bash tests/Support/Dev004/run-mysql.sh` は既存イメージと隔離データを利用する。先行DB試験と媒体試験の分離、Guest Session専用領域を維持する。
- 関連単体試験は `vendor/bin/phpunit tests/TestCase/Service/Deletion/IsolatedRestoreFenceTest.php`、`tests/TestCase/Service/Deletion/DeletionLedgerTest.php`、`tests/TestCase/ApplicationTest.php`。
- 静的検査は `composer cs-check` と `composer analyse`。HTTP・退会の関連回帰とCIの結果は[今回の記録](gap-005-011.md)を参照。
- 環境設定の名前と隔離準備は [DEV-004ランナー](../tests/Support/Dev004/run-mysql.sh) と [DEV-008ランナー](../tests/Support/Dev008/run.sh) を参照。鍵・Cookie・個人情報をログに出さない。
- 実VPS再起動・再構築、独立ストレージの権限分離・実バックアップ媒体・外部監視はDEV-021/022へ引き継ぐ。隔離で行っていない実機試験をPASSにしない。
