# REV-03 会員認証DBの設計差分

起点は `19123e6b0a50bc86c5464e9e306e39fd1a2f06f2`。作業ブランチは `fix/rev-03-04-auth-foundation`。実装根拠は「REV-03・REV-04正式実装指示 Ver.1.0」と、2026年12月2日の事業オーナーによるChatGPT上の承認記録。補足・修正指示なし。[正式資料フォルダ](https://drive.google.com/drive/folders/12mTDIODXDgWNdwDW9m4eWg-3dlGDWphW)

## オーナー承認

| ID | 承認内容 | 判定 |
| --- | --- | --- |
| REV-03-J01 | 認証4表の再利用・差分DDL | 承認 |
| REV-03-J02 | DB-05・会員登録UUIDの追加 | 承認 |
| REV-03-J03 | 物理制約・索引の整備 | 承認 |
| REV-03-J04 | 無操作期限の更新条件 | 承認 |
| REV-03-J05 | revoked_atによる失効 | 承認 |
| REV-03-J06 | 規約版・再同意の管理 | 承認 |
| REV-03-J07 | 通常認証・退会再認証の分離 | 承認 |
| REV-03-J08 | その他DB・ISS課題の後続対応 | 承認 |

## 受入条件

| ID | 受入条件 | 判定 | 証跡 |
| --- | --- | --- | --- |
| REV03-AC01 | 空の隔離MySQLへの全既存DDL適用 | PASS | 空のMySQLに全マイグレーション適用。information_schema実測 |
| REV03-AC02 | REV-02適用済みDBへの差分DDL適用 | PASS | 既存会員・同意・セッション・学習を用意して適用。中断時のNULL補完も確認 |
| REV03-AC03 | ロールバック・再適用と既存データ保持。UUID消失を伴うdownの制約も記録する | PASS | 差分だけdownしてからup。既存データを比較し、UUID消失と再発行を確認 |
| REV03-AC04 | 同一subの重複登録防止、メール変更時の同一会員維持 | PASS | 並行2接続の登録、重複subのDDL拒否、メール変更時のID維持 |
| REV03-AC05 | 登録UUIDの一意性、不変性、再登録時の異なるUUID発行。退会処理自体は実装せず、隔離試験のフィクスチャで検証する | PASS | UUIDの重複拒否、再ログインで値維持、削除・再登録の隔離フィクスチャ |
| REV03-AC06 | トークンハッシュ保存、平文非保存 | PASS | 64桁乱数CookieとDBのSHA-256を照合。DB側はBINARY(32) |
| REV03-AC07 | 無操作7日、絶対30日の境界値、正常アクセスによる更新、期限切れセッションのtouch拒否 | PASS | SQL時計を固定した7日・30日の境界。SSR閲覧の更新、API03と媒体・先読みの読取専用 |
| REV03-AC08 | 複数端末ログイン、当該端末のみのログアウト、同一ブラウザの旧トークン失効 | PASS | 通常の端末単位ログアウトと同一ブラウザーの再認証で旧Cookie失効 |
| REV03-AC09 | 全端末失効、利用停止解除後の旧セッション拒否 | PASS | 全端末失効と停止を同一TXで実行。解除後も旧Cookieを拒否 |
| REV03-AC10 | 規約未同意、旧版同意、重要変更、軽微変更、版変更競合、規約マスタ欠損時の安全性 | PASS | 規約2種、未同意、旧版、軽微改定、重要改定、版競合、マスタ・文書欠損 |
| REV03-AC11 | 会員登録、同意、セッション発行の原子性 | PASS | セッションINSERTを制約で拒否し、会員・同意・セッションが全て取消 |
| REV03-AC12 | 既存ゲスト、会員演習、管理者認証との分離 | PASS | DEV-008／REV-02ゲスト・会員E2EとPOC-02の独立Cookie試験 |

## 実装への対応

| 承認 | 実装 |
| --- | --- |
| J01〜J03 | 差分マイグレーション `20261202000001`。TB22にASCII照合の登録UUIDと状態CHECK、TB23に2索引と日時CHECK。既存の数値PK・FK・一意制約を維持 |
| J04 | 成功した会員演習のSSR閲覧・保存を記録。API03・媒体・静的ファイル・先読み・失敗操作で期限を延長しない |
| J05 | 会員行→セッション行→学習行の順でロック。ログイン時の旧Cookie失効と新規発行を同一TXで行う。単一ログアウトと全端末失効は `revoked_at` を記録 |
| J06 | 利用規約とプライバシーポリシーの発効中の版、発効日、SHA-256を照合。重要変更と同じ版またはそれ以降の明示同意が必要 |
| J07 | Google OIDCの署名・state・nonce・PKCE検証を再利用。通常の `/account/login/callback` とPoCの `/poc/google-oidc/callback` を維持。退会時の本人再認証はISS-001-B |
| J08 | DB-01〜04と退会・外部削除記録・復元は後続。DEV-009本体の残機能およびDEV-010以降の機能は後続 |

`MEMBER_POLICY_ROOT` には、オーナー承認済みでGit管理されるUTF-8の文書を `<sha256>.txt` として配置する。デプロイ済みファイルのダイジェストを `policy_versions.content_hash` に登録し、利用規約とプライバシーポリシーの両方を発効させる。S019で版と適用日を示し、`/account/login/policy/{id}/{hash}` から検証済み原文を表示する。同意フォーム表示時の版・日時・ハッシュをサーバー側のログイントランザクションに紐付け、送信時にも再照合する。従来の固定リンク設定 `MEMBER_TERMS_URL` と `MEMBER_PRIVACY_URL` に代わり、版に紐付く文書を配備する。DB登録済みで発効した版の更新では新しい版の行と文書を追加する。

## 移行と復旧

1. 隔離環境でバックアップからの復元と差分DDLをリハーサルする。適用中はメンテナンスに切り替え、登録・ログイン・会員および学習の全書込みを止めてワーカーを排出する。
2. 既存4表のFK・削除規則、孤児、会員状態、セッション日時を照合する。不整合を検出したら適用を停止し、対象データをオーナーと照合する。
3. UUID列をNULL許容で追加し、未設定行だけをバッチで補完する。重複・NULL・形式を検査後、TB22の必須・一意・状態制約と、TB23の索引・日時制約を表単位のALTERで適用する。
4. MySQLのDDLは暗黙コミットされる。異常終了時は書込み停止を継続し、`cake_migrations` と `information_schema` で、UUID列の追加、補完、TB22・TB23のALTERの状態を照合する。記録が未確定なら同じマイグレーションを再実行する。補完済みUUIDは維持し、各表で追加制約と同じALTERに含まれるCHECKを適用済みの目印にする。手動DDLなどで定義差がある場合は、バックアップと照合して復旧手順を確定する。
5. UUID必須の新コードを書込み再開と同時に配備する。DB定義、文書ハッシュ、ログインと回答のスモーク試験を確認する。

空DBの往復では再適用できることを確認する。業務データを持つDBでは既存会員・同意・セッション・学習を保ったまま差分を戻せることを確認する。**`down` は発行済みUUIDを失う。** 実運用の復旧時は書込みを止め、UUIDを含むバックアップと適用後データの整合を検証して復元する。エラー時に既存データを自動補正しない。

## 引継ぎ

| 課題 | 残作業と依存工程 |
| --- | --- |
| ISS-001-A | 通常認証の実Google接続はBLOCKED。隔離用Googleクライアント、正規のコールバック、承認済み規約本文・発効データが必要 |
| ISS-001-B | 退会本人再認証の同一sub・認証鮮度・操作試行への結合。DEV-014／POC-01 |
| ISS-002 | 正式学習スキーマへのゲスト履歴移行とコミット後の再送。DEV-010／POC-03 |
| ISS-003 | 独立削除記録、鍵管理、復元と世代管理の外部連携。DEV-014・DEV-021／POC-07・10 |
| ISS-004 | 正式スキーマで認証・学習・退会・復元を組み合わせた試験。DEV-010・014・021 |
| ISS-005 | DB-05を本差分で反映。DB-01〜04は各後続工程で引き続き確認 |

DriveのDB設計原本ではTB22〜25、概要と制約を更新した。同じファイルIDから取得し直し、更新用ファイルとバイト単位で一致した。OpenAPI Ver.0.4と画面・API契約は維持。[正式DB設計原本](https://drive.google.com/file/d/1wOqsPWlHV3zj5_8zH6_O9-b-aCGkWnDx/view)

## 検証記録

- `bash tests/Support/Dev004/run-mysql.sh` は4件・251アサーション。空DB往復、REV-02既存データからの差分適用と再試行、差分単体のロールバック再適用、制約拒否を確認。MySQL 8.4.13で計測。[物理スキーマ](db-schema.md#rev-03-認証4表の差分)
- `composer validate --strict`、`composer cs-check`、`composer analyse`、`composer test`、`composer check` を実行。PHPStanレベル8の指摘0件。通常PHPUnitは197件中142件成功、55件は隔離用のためスキップ、1,449アサーション。隔離FoundationとPOC-03・04・07で対象試験を補完した。
- `bash tests/Support/Dev008/run.sh` の回帰は13グループ。 `REV02_OPENAPI=/path/to/openapi.yaml` を設定したゲスト試験、さらに `REV02_MEMBER=1` を設定した会員試験を実行。正式OpenAPI原本のSHA-256は `0a5de197d4fb0aef03cb8fd07e0a753439fa432e7320c948cc17b63f9da8b11e`。日時・URIの形式検証を有効にした。
- 単体・ローカル試験には架空プロフィールとGoogle署名応答のモックを使用。実Google接続はBLOCKED。REV-03の12項目は隔離内PASS。通常認証の外部接続まで含めた総合PASSの判定は保留。

## 変更ファイル一覧

- **設定・マイグレーション** `config/.env.example`、`config/Migrations/20261202000001_AlignMemberAuthentication.php`、`config/routes.php`
- **アプリケーション** `src/Command/Poc02ProvisionCommand.php`、`src/Controller/MemberAccessController.php`、`src/Controller/Poc02/SessionsController.php`、`src/Controller/PracticeController.php`、`src/Middleware/PracticeResponseMiddleware.php`、`src/Poc02/SessionStorageError.php`、`src/Poc02/SessionStore.php`、`src/Poc02/Sessions.php`、`src/Service/Account/MemberAuthException.php`、`src/Service/Account/MemberAuthStatus.php`、`src/Service/Account/MemberAuthentication.php`、`src/Service/Account/MemberPolicies.php`、`src/Service/Account/MemberSessions.php`、`src/Service/Practice/MemberStore.php`、`src/Service/Practice/PracticeActor.php`
- **テンプレート** `templates/Error/error400.php`、`templates/Error/error500.php`、`templates/MemberAccess/index.php`
- **試験・ハーネス** `tests/Support/Dev008/member-fixtures.php`、`tests/Support/Dev008/member.py`、`tests/Support/Dev008/run.sh`、`tests/Support/Poc02/browser.py`、`tests/TestCase/Database/FoundationTest.php`、`tests/TestCase/Database/MemberAuthenticationTest.php`、`tests/TestCase/Poc02/SessionsHttpTest.php`、`tests/TestCase/Poc04/LearningTest.php`、`tests/TestCase/Poc07/WithdrawalTest.php`
- **設計・検証資料** `docs/db-design-delta.md`、`docs/db-schema.md`、`docs/poc-results.md`、`docs/poc-review.md`、`docs/rev-03.md`、`docs/rev-04.md`
