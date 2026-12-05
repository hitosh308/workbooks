# Codex引継ぎ — GAP-005・GAP-011

## 現在の判定と再開位置

- **STEP5-DのJ01は隔離検証PASS。WDR-08の全体判定はPARTIAL。STEP6の隔離統合検証は着手可。**
- STEP5-A〜Cの隔離結果と今回の確認範囲は[実装・条件別記録](gap-005-011.md)を参照。
- ブランチは `fix/gap-005-011-withdrawal`、ベースは `main`。既存の[ドラフトPR #38](https://github.com/hitosh308/workbooks/pull/38)を継続する。
- 基準HEADは `a22c5b11043d464f68a0265a55ec68d041e1e1d8`。[基準CI](https://github.com/hitosh308/workbooks/actions/runs/47560488072)は4/4成功。
- 引継ぎ再開時は本書を含むHEADと[同一SHAのCI](https://github.com/hitosh308/workbooks/actions?query=branch%3Afix%2Fgap-005-011-withdrawal)を照合する。
- 78件の正式受入、本番接続・公開、新規PR、mainへのマージは保留。

## 正本と制約

- [AGENTS.md](../AGENTS.md)、[GAP-011 J05・D01](gap-011.md#j05-保持と安全な消去)、[J06](gap-011.md#j06-隔離復元と公開再開)、[実装・条件別記録](gap-005-011.md) を最初に読む。
- STEP5D-J01案B、STEP5B-J01案B、STEP4C-D01〜05を適用。旧TB47は取得時の由来証拠に限定し、後付け・無条件再署名をしない。
- 未承認DDL・OpenAPI・個人情報の追加保持、認証・認可・排他やTB26保守条件の緩和は禁止。隔離MySQLと架空データのみを使う。
- AUTHORIZEDが残る間は新規登録とTB26保守の停止を維持。旧境界の媒体と必要鍵は、検証・復元可能性が消えるまで保全する。
- 独立証跡やフェンスの欠損・不正・確定不明ではCLOSED。欠損時の再初期化や承認なしの自動OPENは禁止。

## 実装済み

- S029・S030、本人再認証、短命証跡、独立台帳 `PREPARED → pending → AUTHORIZED → COMPLETED`、共通認可と正式退会。
- TB47の5列と専用HMAC、復旧CLI、TB26・TB44保守排他。WDR-01〜07とIAC20〜22の隔離結果は[既存記録](gap-005-011.md#追加実装の隔離検証記録)を参照。
- STEP5-Aは実ダンプ・コピー・期限後消去、独立目録、必要鍵と旧鍵廃棄の制約を検証済み。
- A/Bの再削除TXで新しい復元エポックのTB47を発行し、周辺認証の消去確認後に完了CASを実行する。Cの完了CAS、D/Eの受理と取得証跡の照合を継続する。
- 復元時に旧会員Session、会員OAuth・保留同意、Guest Session、短命再認証証跡を消去。操作・会員・Guest署名へDB外復元エポックを適用。
- 対象世代と同一数値IDの別世代を保護し、TB26不一致・取得証跡欠損・エポック不一致を拒否。SQL適用、周辺消去、C完了CASのSIGKILL後再試行を確認。
- 管理CLIは `bin/cake isolated_backups` の取得・複製・作業コピー・`close-restore`・`apply-restore` と鍵管理を使う。
- 復元先は別の非公開MySQL。管理処理は公開ゲート排他、単調増加する復元フェンス、対象DBの接続所有リースを保持する。
- 詳細な履歴と媒体別根拠は[STEP5-A](gap-005-011.md#step5-a-実媒体tb47鍵更新)、[STEP5-B](gap-005-011.md#step5-b-隔離mysql適用と退会世代の再削除)、[CI障害修正](gap-005-011.md#step5-b-ci障害修正2026-12-05)を参照。

## 隔離での復元・再取得

1. PHPワーカーを更新し、ループバック専用で `php -S 127.0.0.1:PORT -t webroot bin/isolated-http.php` を使う。このルーターでは静的ファイルも共有ゲートを保持する。通常Cake CLIは同じゲートを使う。
2. 従来どおりダンプ取得・作業コピー・`close-restore`・`apply-restore` を行う。運営CLIはソースDBの隔離設定、非公開MySQLの対象ソケット・サーバーUUID・認証情報を使う。
3. `bin/cake isolated_backups inspect-restore DB資産ID` で非機密の要約を確認する。表示された `approval` と `fence` は今回の照会と次のフェンスに結び付く。照会中、通常入口はCLOSED。
4. 運営者が確認した場合のみ `bin/cake isolated_backups open-restore DB資産ID --approve ダイジェスト --fence 照会世代` を実行する。DB・設定等が変化した場合や確定前中断で世代が進んだ場合は照会からやり直す。成功応答を失った場合は同じ引数で独立証跡を再読取する。
5. アプリの `DATABASE_URL` と `DEV004_MYSQL_SOCKET` は承認済み復元先に切り替える。`WITHDRAWAL_RESTORE_APPROVAL` に照会の承認ダイジェスト、`WITHDRAWAL_RECEIPT_BOUNDARY` に `epochDigest` を設定する。環境と鍵世代は鍵状態に一致させる。OPEN確定前や接続先・設定が異なる場合は通常処理を拒否する。
6. 独立台帳の署名付きOPENと最新ルートを毎回確認する。DB外のCLOSED印・ローカル公開ファイル・旧鍵状態の削除や書換えで公開状態を切り替えない。

7. OPEN後の管理CLIは承認済み現行DBの接続と承認・境界設定を使う。取得時の境界は派生先に継承する。鍵更新後、ワーカーの鍵世代を切り替える。
8. 次回は現行DBからCLOSEDに移し、別の非公開MySQLを復元先として指定する。次の照会・承認で新しい復元セッションと認証エポックを確定する。

## 台帳保持・圧縮と再開条件

- `bin/cake isolated_backups compact-ledger` は通常の隔離管理入口から実行する。公開ゲート排他と復元管理フェンス下で全目録、SQL媒体、取得ルート、現行DB内の旧TB47を照合する。
- 対象を復元し得る媒体または復元不能を確認できない復元DBが残る場合はCOMPLETEDを保持する。期限だけで廃棄しない。SQL媒体の30日後消去は従来どおり `erase 資産ID` と証跡の読戻しを使う。
- SQL媒体では、取得時の同一COMPLETED、会員世代の不存在、TB47が空であることが同じ境界で確認できた場合、当該対象の保持を妨げない。媒体が残る間は固定取得ルートを保持し、失効後にその旧版も消去する。
- 作業中断・未登録媒体・欠損・期限不明は保留。結果は論理除去数、保留件数、消去した旧ファイル数で返す。
- 圧縮時は固定取得ルートとそのレコードを保護し、ライブ台帳の履歴を打ち切る。独立証跡の最低有効世代確定後に不要な旧版・候補を削除する。復元目的の固定読取と現在ルートへの再公開の判定は、それぞれ独立証跡で行う。
- SIGKILL後は同じ `compact-ledger` で最新ルートと最低有効世代を照合する。未確定の媒体消去は期限・ファイル不存在だけで証跡へ昇格しない。
- 再CLOSEDのフェンス更新から閉鎖証跡確定までに停止した場合は安全側に保留する。運用上の照合手順はDEV-021/022で確認する。
- 期限到達かつ消費済み証跡のあるPREPAREDをCASで整理する。期限前、証跡不足、遅延要求の無効化を証明できない場合は保留する。認証フロー世代は圧縮前の累積値を保持する。管理ゲート排出後に登録世代ロックのファイル名も整理する。
- A/B再削除後に根拠が不足する場合はAUTHORIZEDを維持する。中断先は同一セッションの検証済みSQLから再適用する。新TB47を含み得る中断先の鍵を目録で保護する。
- STEP6の隔離統合検証では新HEADのCIを確認して再開する。実配備条件の判定はDEV-021/022で証跡を取得してから行う。

| 条件 | 隔離判定 | 残条件 |
| --- | --- | --- |
| WDR-08 | PARTIAL | 復元DBの廃棄証跡、外部配備と運用検証 |
| IAC24 | 隔離PASS | A/Bの個別依存行と対照会員、D/Eの別世代を確認 |
| IAC25 | 隔離PASS | A〜Eと旧状態の拒否を確認 |
| IAC26 | PARTIAL | 外部媒体全体の照合 |
| IAC27 | PARTIAL | 独立ストア全体の置換・巻戻り |
| IAC28 | 隔離PASS | 実外部ストアはDEV-021/022 |
| IAC29 | PARTIAL | 独立ジョブ・保守の競合網羅 |
| IAC30 | 隔離PASS | 実配備の停止と再試行はDEV-021/022 |
| IAC31 | PARTIAL | 隔離SQL媒体の保持と廃棄を確認。復元DB・外部媒体の復元不能証跡が残る |
| IAC32 | 隔離PASS | Bの取得ルートと複製が残る間の台帳保持。外部媒体はDEV-021/022 |
| IAC33 | 隔離PASS | チェックポイント、旧ルート拒否、SIGKILL後の再試行。外部旧版はDEV-021/022 |
| IAC34 | 隔離PASS | OPEN後の再取得・鍵更新と2回の復元。外部鍵管理はDEV-021/022 |
| IAC35 | PARTIAL | 実VPS再起動・再構築、DEV-021/022 |
| IAC36 | 隔離PASS | 実外部ストアの確定不明はDEV-021/022 |
| IAC37 | PARTIAL | 実配備の静的配信・古いワーカー・独立ジョブ |

## 試験・環境

- A/Bは復元境界の新TB47でCOMPLETED、Cは取得証跡から完了CAS、D/Eは既存完了を維持。元Guest期限、全依存行、TB23、対照と別世代を照合した。
- 再削除TX中、TXコミット後、完了CAS直前・直後のSIGKILLから再試行した。旧境界のMACと別エポックを拒否。
- 承認済みOPEN後に模擬Googleから新規登録・同意とTB26期限清掃を確認。取得根拠が不足してAUTHORIZEDが残る場合は、OPEN後も両処理の停止を確認。
- 承認なし、DB・取得目録・最新台帳の不一致、誤った接続先、古いフェンスとエポックは安全側停止。署名付きOPENの直前と直後を分けてSIGKILL試験を行った。
- プロセス再起動相当の別CLI・HTTPでOPENとエポックを継承。証跡のタイムアウト、旧台帳への置換、閉鎖証跡の欠損、公開ファイルの巻戻りを拒否。
- HTTPでは旧会員Cookie、Guest、保留同意、OAuth、再認証、操作・移行を拒否し、合成Googleログインと学習の書込みを確認。
- PHP 8.4.28は既存ランタイム、MySQL拡張は同版のDebianパッケージを一時領域に展開。試験に `pdo_mysql` を読み込ませる。
- `STEP5_MEDIA_ONLY=1 bash tests/Support/Dev004/run-mysql.sh` が媒体試験の入口。先行DB試験と媒体試験のDB、Guest Session専用領域を分ける。
- CloudのDocker VFS容量不足時は、同じ `mysql:8.4.13` から取り出した実行ファイルで、一時領域にネットワーク無効・別UUIDのMySQLを起動して同じPHP fixtureを使う。
- 隔離媒体fixtureは `tests/Support/Deletion/backup-media-mysql.php`。取得・鍵更新・復元と圧縮の競合、保持、SIGKILL、最低世代、D01と複数回のOPENの結果は[今回の記録](gap-005-011.md)を参照。
- 関連PHPUnitは `tests/TestCase/Service/Deletion` と `tests/TestCase/ApplicationTest.php`。先行DB試験は `tests/TestCase/Database`。静的検査はPHPCSとPHPStan。
- 隔離設定は [DEV-004ランナー](../tests/Support/Dev004/run-mysql.sh) と [DEV-008ランナー](../tests/Support/Dev008/run.sh) を参照。鍵・Cookie・個人情報をログに出さない。

## DEV-021/022の必須受入条件

- DEV-021で、復元DB・外部スナップショット・差分・binlog・手動コピーの消去完了を独立目録へ確定する具体的な証跡を確認する。隔離の復元DBは `unknown` として追跡を続ける。
- 物理消去と台帳更新の権限分離、外部ストアの旧版の保持期限・削除、作業中の不明応答、外部監視・失敗通知を確認する。
- DEV-022で、実Google、実VPS再起動・再構築、独立ストア同時巻戻りや欠損、PHP外の静的配信・旧ワーカー・独立ジョブを確認する。
- 復元不能証跡が不足する資産と台帳・必要鍵を保持する。追加オーナー判断は現時点でなし。実配備条件と78件の正式受入は未判定。
