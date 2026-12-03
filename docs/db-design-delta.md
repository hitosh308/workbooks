# DB設計差分

現在の設計は [GAP-008承認反映](#gap-008承認反映2026-12-03-jst) を参照。DEV-002、REV-02〜04の記述は各時点の記録。

## DEV-002 / REVIEW-02（当時の記録）

2026-11-30（JST）。照合基準は指定DriveのDB設計Ver.0.4（46テーブル・403カラム）と、優先する承認済み要件Ver.0.2。オーナーの補足指示により、2026年11月28日のT018で承認された46テーブル・403カラムを基本設計のベースラインとする。Driveの表紙には「T018レビュー前」とあるため、承認状態はオーナー確認を優先した。最終物理設計と個別の未承認事項は保留。設計差分は下記の提案5件で、承認反映済みの変更は0件。全候補の採用時は46テーブル・405カラムを想定する（索引・制約を除く）。テーブル追加・削除の提案は0件。リンクは [正式資料フォルダ](https://drive.google.com/drive/folders/12mTDIODXDgWNdwDW9m4eWg-3dlGDWphW)。

## 変更候補

| ID・対象 | Ver.0.4の定義 | 変更後の提案・型・NULL・制約・索引 | 理由・影響・要件 | 実MySQLの証跡・承認 |
| --- | --- | --- | --- | --- |
| DB-01 / `history_migrations.source_guest_hash`（追加） | `source_snapshot_uuid CHAR(36) ASCII/BIN NOT NULL` とそのUQは定義済み。移行元セッションを複数スナップショット間で識別する列なし | `BINARY(32) NOT NULL`、`IDX(source_guest_hash,completed_at)`。Cookieの値を保存せず、サーバー側発行の移行元識別子をハッシュ化。ゲストロック内で既存成功先を照合し、同一ゲストの別会員宛て移行を拒否。スナップショットUUIDと指紋は同じ対象で安定させる。成功記録の保持はゲストが利用可能な全期間を覆う。退会による会員参照解除後も、保持期限まで当該移行元の利用を拒否する | POC-02/03、F006/F105、AC02-023〜029、R08/R10。再プレビューや部分削除を挟んで同一ゲストが別会員へ移行されるのを防ぐ。退会後の記録の最小化、NULL化と保持期間、ゲストCookie失効後の成功照会に影響 | Aで別会員拒否、コミット後の再送、追加回答保護を確認。PoCのバインド先は既存の試験用行で固定。提案列・索引・保持時の失効条件は未試験。承認要 |
| DB-02 / `operation_receipts.operation_uuid/member_id/admin_id` | `operation_uuid CHAR(36) ASCII/BIN NOT NULL`、グローバルUQ。主体FKは両方とも `BIGINT UNSIGNED NULL` | 型・NULLは維持。認証済み主体に限定し、グローバルUQを `UQ(member_id,operation_uuid)` と `UQ(admin_id,operation_uuid)` に変更。両主体のうち一方だけ非NULLとするCHECK。既存 `IDX(expires_at)` と主体FKを維持 | POC-04、F092/F104/F099、AC02-017〜021、R06/R18。主体ごとに操作UUIDを分離しボディのハッシュと結果を主体範囲内で照合。匿名利用、主体の削除順序、管理者側の再送にも影響。既存APIで匿名操作を記録する必要があれば案を再検討 | POC-04で同じUUIDを別会員が各自の対象に使用可能。同一主体の異内容を拒否。会員・管理者共用DDL、NULLとCHECKの組合せは未試験。承認要 |
| DB-03 / `answers.accepted_sequence` | `BIGINT UNSIGNED NOT NULL`、`IDX(member_id,question_id,answered_at,accepted_sequence)`、採番・移行規則は未確定 | 型・NULL・既存索引を維持し、単一の `AUTO_INCREMENT` と `UQ(accepted_sequence)` を付ける。回答UUIDは引き続きPK。ゲスト移行では元回答時刻を保持し、同一時刻内のゲスト順序を保証するため、同一移行の新規回答を元の安定順で採番。番号は欠番を許容し、同時刻の決定的なタイブレークに使用 | POC-03/04、F092/F104/F108、AC02-022、R06。最新回答、集計、保持履歴に影響。採番順とトランザクションのコミット順の一致は前提にしない | POC-04では `AUTO_INCREMENT` のPoC主キーで同一時刻を安定化。正式案のUUID主キー＋別列AUTO_INCREMENTとバッチ移行順は未試験。承認要 |
| DB-04 / `answers.learning_session_id/member_id/exam_version_id/learning_session_item_id/question_version_id` と親索引 | 個別参照と冗長列を定義。R16は複合FKまたは同一TX内検証。参照列はUUID `CHAR(36) ASCII/BIN` と `BIGINT UNSIGNED`、いずれもNOT NULL | 型・NULLを維持。子の `(learning_session_id,member_id,exam_version_id)` → `learning_sessions(id,member_id,exam_version_id)` と、`(learning_session_item_id,learning_session_id,question_version_id)` → `learning_session_items(id,learning_session_id,question_version_id)` に複合FKと親側UQ、対応する子索引。削除RESTRICT。問題IDと版の一致は版参照経路から同一TXで検証 | POC-04/07、F099/F108/F007、R16/R17。別会員・別試験・別出題枠への取り違えを拒否。退会時は回答を出題枠・学習セッションより先に削除。追加索引の書込コストは要計測 | POC-04で類似の複合FKと不一致拒否を確認。正式列の組合せ、削除順・負荷は未試験。承認要 |

| DB-05 / `members.incarnation_uuid`（追加） | `id BIGINT UNSIGNED` 自動採番PK、`google_sub` 一意。復元をまたいで再利用されない登録識別子は定義なし | `CHAR(36) ASCII/BIN NOT NULL`、`UQ(incarnation_uuid)`。登録時に暗号学的乱数からUUIDを一度だけ生成し、削除記録はこの値で照合。既存のPKとFK、Google sub一意制約を維持 | POC-07、F007/F097、AC02-034/038、AC09-009、R09。古いダンプを復元した後の自動採番値再利用で、新しい会員を過去の退会記録から誤削除するのを防ぐ。登録・退会・外部記録と復元再適用に影響 | DのPoCは不変UUIDをPKに使い、同じsubの新旧会員を区別。数値PKとUUID併用、数値IDの再利用、外部保管先と組み合わせた照合は未試験。承認要 |

## 維持する設計と実装差

| 領域 | 判断と根拠 |
| --- | --- |
| 会員・認証 | `members.google_sub` の一意性とバイナリ比較、会員IDのPK、`member_sessions` と `admin_sessions` の独立、トークンハッシュの一意制約を維持。会員7日無操作/30日絶対、管理者30分/8時間、ゲスト24時間/7日。POC-02はファイル側で世代更新・無効化、POC-07はDBのトークン削除と復元隔離で検証。正式DBでは同一トランザクションで会員行の状態と認可を確認し、全端末失効をセッション行の削除または `revoked_at` 更新で実装できる。外部状態を含む方式はISS-003と合わせて確定。 |
| 学習セッション・出題枠・回答 | `learning_sessions.revision` の原子的更新、開始時の出題枠・問題版固定、`answers.id` のUUID維持と `UQ(learning_session_item_id)` を維持。POC-04の数値セッションIDと会員単位の回答UUID制約は試験用の差。正式案のグローバル回答UUID PKに合わせた衝突処理は別途検証する。 |
| テスト・採点 | `test_draft_answers` を確定集計から除外。提出時に確定回答・`test_results` を同一TXで保存し、二重採点を防止。公開停止対象を分母から外す。分野別 `test_domain_results` の正式複合制約と集計は今回未検証。 |
| ブックマーク・設定 | `UQ(member_id,question_id)` で問題単位の和集合、`UQ(member_id,exam_version_id)` で設定の会員側優先を維持。POC-03の移行用ブックマークUUIDは正式テーブルの追加列を要求しない。POC-04の古い更新の順序保護を正式な試験版別設定へ当てはめる粒度は要確認。 |
| 冪等性・期限 | `request_hash BINARY(32)`、対象・内容照合、結果記録と業務更新の同一TX、`expires_at` 索引を維持。SQL実装では操作種別・対象・正規化済み内容をハッシュ対象にする。期限切れ後の重複は回答・提出の業務UQで防ぐ。移行成功と行単位の削除照合を分離し、ゲスト生データはCakePHP Sessionに保持。POC-03の試験用ゲストDB行・プレビュー表の正式採用は提案しない。 |
| 問題版・公開管理 | `questions` と `question_versions`、`exam_versions` と `exam_questions` を分離。開始済み演習は通常版更新後も固定版を継続。停止は別に扱い、`answers.invalidated_at` で原回答を保持して成績から除外。 `exam_questions.active_question_id` は有効時のみ問題ID、他はNULLとし、`UQ(exam_version_id,active_question_id)` を維持。POC-04で同等の生成列と複数NULL、版切替・停止の競合を確認。正式ステータス式は未検証。 |
| 制約と索引 | InnoDBで既存PK・個別FK・業務UQを維持。必須の親子関係はNOT NULL、未確定時刻・無効化印などは資料どおりNULLを許可。採点件数・状態等のCHECKはPoCで一部確認済み。全状態遷移・列単位のCHECK・FK削除規則・索引実行計画は未検証。コンテンツ参照はRESTRICTを基本とし、CASCADEは削除対象が確定した箇所でのみ検証する。 |
| 退会・復元 | 会員ロック取得・再認証確認後、会員のセッション/操作記録/学習子行/設定等を削除し、誤り報告の自由記述を除去して会員関連を解除、会員行を最後に削除する。独立削除記録は削除対象の不変な登録識別子を参照する。復元公開前に再適用と旧認証の全失効を完了。退会前のスナップショットに未収録の再登録会員は、別途差分復旧がない場合は復元対象外。再登録後のダンプで新IDのデータが削除対象外であることを実測。 |

## 外部依存と着手判定

| 課題 | DB設計への影響・確定可能範囲 | 未確定・追加検証 | オーナー対応と期限 |
| --- | --- | --- | --- |
| ISS-001 Google実認証・再認証 | sub識別、内部の不変会員ID、会員/管理者分離、退会時全失効は要件上確定可能 | 実Googleで開発用クライアント、同一sub、再認証鮮度の証拠、別sub・取消・旧証明拒否を実測。必要な認証時刻や一回性チャレンジの永続化要否は保留 | 検証専用OAuthクライアント、許可済みリダイレクトURI、個人情報を使用しない試験用アカウント、秘密の環境注入を用意。期限案はDEV-004の会員認証・退会関連DDLの確定前 |
| ISS-003 独立削除記録の外部保管 | 不変な登録識別子をキーにすること、DBバックアップからの独立、公開前の照合・全失効は要件上確定可能 | 外部ストレージの永続化・更新競合・障害・古い世代への巻戻り・復旧権限・鍵管理・保持期限。復元時の会員認証と外部キャッシュの一貫性も実測 | 利用可能な既存検証用保管先、書込/復元用権限と鍵管理方法、保持・廃棄方針を承認。期限案はDEV-004の退会・復元関連DDLと運用境界の確定前 |

期限は工程上の提案であり日付未承認。DEV-004は **CONDITIONAL GO**。先行可能な範囲は `categories`（TB01、親は同表）、`knowledge_items`（TB07）、`sources`（TB14）の独立マスタ3件。対象は承認済み範囲の列・制約とし、各表の未確定の物理仕様は確定後に適用する。今回の着手判定から残り43表は保留し、特に会員・認証、移行・操作記録、学習・回答と出題版の複合参照、退会・復元の関連表は、該当するDB-01〜05の承認と追加検証後に解除する。ISS-001/003の依存は先行3表から分離できる。

## 2026-12-01に承認されたREV-02

TB10に `approved_quality_review_id BIGINT UNSIGNED NULL` を追加した。DB設計Ver.0.4の設計値は46表・404列（従来403列）、TB10は23列。 `idx_qv_approved_quality_review` を追加し、`fk_qv_approved_quality_review` はTB19の `quality_reviews.id` を参照する。DELETE・UPDATEともにRESTRICT。旧版を含め採用レビューの再選択は行わない。運用上の不備の分類と既存版の補完条件は [REV-02実装記録](rev-02.md) に記載した。[正式DB設計](https://docs.google.com/spreadsheets/d/1wOqsPWlHV3zj5_8zH6_O9-b-aCGkWnDx/edit)


## REV-03・REV-04（2026年12月2日承認）

DB-05の承認を反映。TB22に登録UUIDを1列追加し、論理設計をREV-02時点の46表・404列から**46表・405列**に更新した。DB-01〜04の承認状態は維持する。認証4表のPK・FKを維持し、TB23の失効・絶対期限索引と認証日時の整合性を物理化した。登録・同意・発行・ローテーションを同一トランザクションで扱う。退会・外部削除記録・復元の実装は後続。[REV-03](rev-03.md) · [REV-04](rev-04.md)

## GAP-008承認反映（2026-12-03 JST）

事業オーナーの2026年12月3日付タスク指示を正式な追加承認記録とする。補足指示なし。

| 承認ID | 承認済み定義 |
| --- | --- |
| GAP-008-J01 / DB-01 | TB26に `source_guest_hash BINARY(32) NOT NULL` と非一意索引 `(source_guest_hash, completed_at)`。既存論理定義の `UNIQUE(source_snapshot_uuid)` と `UNIQUE(migration_uuid)` を維持。 |
| GAP-008-J02 / DB-02 | TB44の全体 `UNIQUE(operation_uuid)` を `UNIQUE(member_id, operation_uuid)` と `UNIQUE(admin_id, operation_uuid)` に変更。`CHECK ((member_id IS NULL) <> (admin_id IS NULL))`。UUID型、期限索引、主体FKを維持。 |
| GAP-008-J03 / DB-03 | TB29の `accepted_sequence BIGINT UNSIGNED NOT NULL AUTO_INCREMENT UNIQUE`。回答UUIDのPKと `(member_id, question_id, answered_at, accepted_sequence)` を維持。 |
| GAP-008-J04 / DB-04 | TB29からTB27とTB28への下記2本の複合FK、親UQと子索引。既存の同等以上の保証を維持。 |
| REV-03-J02 / DB-05 | TB22の `incarnation_uuid CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL UNIQUE`。登録時に一度発行し不変。既存の数値PK・FKを継続使用。 |

論理設計は **46表403列（T018）→404列（REV-02、TB10採用レビューID）→405列（REV-03、TB22登録UUID）→406列（GAP-008、TB26移行元ハッシュ）**。TB26は9→10列。DB-02〜04の列数増減はゼロ。物理基準は [DBスキーマ](db-schema.md#gap-008の照合基準) に記載。DriveのVer.0.4は参照元として保持し、本節を追加承認の差分として適用する。[要件Ver.0.2](https://docs.google.com/spreadsheets/d/1V9pnjayykBA4hInyUaiJ0HyhbX-2KPI2gGViSC1-u3U/edit) · [DB Ver.0.4](https://docs.google.com/spreadsheets/d/1wOqsPWlHV3zj5_8zH6_O9-b-aCGkWnDx/edit) · [GAP-007引継ぎ・受入判定](gap-008-handoff.md)

### DB-01とGAP-001の履歴移行

**移行元とスナップショット。** ゲスト学習の作成時にサーバーが推測困難な移行元識別子を生成し、既存のCakePHPゲストSessionに属させる。TB26にはそのSHA-256の32バイトのみ保存する。Cookie、認証情報、平文識別子は保存しない。ログイン、Cookie再発行、再プレビュー、部分削除で同じ履歴の移行元を変えない。無操作24時間・絶対7日、Cookie喪失、非互換初期化等で旧データが利用不能になった後、新規学習用の空のSessionに新しい識別子を発行する。既存の有効なゲストデータは差分導入時に、Session排他下で初回の移行準備又は学習更新時に識別子を一度だけ補完する。最初の新規回答を移行の前提としない。破損・読取障害では初期化せず処理を中断する。旧Sessionを新識別子の下にコピーしない。

**契約。** S020は有効なゲスト履歴がある新規・既存会員に件数・期限を示す。スキップは同意もデータ削除も行わず、有効期限を延長しない。以下は承認済みOpenAPIの外部形状を維持する。全3 APIは会員Cookieと `X-Actor-Context` を要求し、API16は契約のCSRF条件も適用する。移行先をリクエストから受け取らない。[画面・API Ver.0.4](https://docs.google.com/spreadsheets/d/16y2RDFL7fRUDLiNG6UYxRx7FxJMzTAwN/edit) · [OpenAPI Ver.0.4原本](https://drive.google.com/file/d/1ny_kkvHbtGFEiOEx3jNv0jy3hmou_5UN/view)

| API | 契約と確定する挙動 |
| --- | --- |
| API15 GET `/api/v1/history-migrations/preview` | `MigrationPreview` の `snapshot_id, expires_at, counts, eligible`。件数キーは `sessions, answers, bookmarks, tests`。プレビュー時点の有効なゲストデータの集合と版を固定し、移行元・対象会員の登録世代・残存期限へ結び付ける。同一の範囲と改訂の再表示は固定済みの参照を使い、範囲・改訂・宛先が変わる場合は別のスナップショットを生成する。学習本体・TB26は更新しない。スナップショットの保管方法は GAP-008-D02。 |
| API16 POST `/api/v1/history-migrations` | `operation_id, snapshot_id, consent: true`。期限切れの新規移行は拒否。対象の同意範囲、ハッシュ、参照整合性、認証・登録世代を確認し、全件を一つのTXで保存。処理済みは同じ `migration_id` と結果を返す。異内容・別会員・別世代は既存の認可・競合エラーの範囲で拒否。 |
| API17 GET `/api/v1/history-migrations/{id}` | `id` は `migration_id`。本人・現登録世代の成功記録だけを照会し、移行や削除は起こさない。API16/17の `Migration` は `migration_id, status: COMPLETED, migrated_counts, completed_at, guest_cleanup_pending`。失効後の成功照会とフラグの記録方式は GAP-008-D01/D02。 |

`source_snapshot_uuid` は一回の固定対象、`snapshot_hash` は固定内容、`migration_uuid` は成功記録のID、`operation_id` は主体別再送キー。別のプレビューを取得しても移行元の紐付けは継続する。対象は通常演習と実力テストの履歴、回答・自信度、提出済み成績・分野別成績、未提出・中断セッションと仮回答、ブックマーク、学習設定。セッション・回答・成績UUID、元日時、出題版、当時判定を維持し、確定済み回答は再採点しない。停止や無効履歴は表示・現在集計の規則を適用する。既存会員履歴を上書きせず、同一業務IDは所有者・内容一致を確認し、異内容は全件取消。ブックマークは問題単位の和集合、設定は試験版単位で会員側優先、進捗は統合後の有効履歴から計算する。

**排他と成功の原子性。** 全移行・再試行・選択削除は同じ移行元の排他を取得する。現在の単一共有先を前提とする方式では、同一の正規ゲストSessionに帰着する既存ファイルロックを、認証再確認・TB26検索前からDB確定・削除結果確認まで保持する。Cookieや移行先をロックキーにした独立ロックは使わない。全ワーカーで同じ排他を共有できない構成は有効化前に別途方式を確定する。DB内は REV-04 の会員行→認証Session行→学習行の順を維持し、会員行のロック下で世代・状態を再確認する。退会側は同じ会員行とTB26の更新を直列化する。退会中に新規認可される経路や、会員行をロックしたままゲストロックを待つ経路を設けない。

TB26はロック取得後の最新値で移行元ハッシュの成功行をすべて確認する。別会員や、退会で `member_id` を解除済みの行が一件でもあれば拒否。記録の欠損や矛盾は安全側に倒す。会員行の世代確認と移行元照合の間も排他を維持し、会員データ、TB26、TB44を同一TXで確定する。初回に検索結果が空の場合も正規Sessionのロックが効く。非一意索引は検索用。別々のスナップショットへの同時POSTもテストする。コミットの応答が不明なら成功のDB再照合が済むまでSessionを変更しない。

**コミット後処理と退会。** スナップショット中のIDと項目ごとの改訂を突合し、引き継いだ版だけを削除する。追加・変更・削除後に再作成された項目は保護し、依存する出題枠・セッションも残す。保持期限に達したデータは通常の期限ポリシーで失効する。削除失敗は成功記録を保持し `guest_cleanup_pending` で示す。再送は再挿入せず、同一対象の削除だけを再試行する。元データや改訂の照合ができなければ推測で削除しない。退会時はTB26の会員参照を明示解除する。移行元の再利用を拒否する最小記録は旧データの利用可能期間を少なくとも覆う。会員照会期間、匿名化後に残す情報と消去日は GAP-008-D01。退会前の会員IDや旧Cookieを新登録世代の所有証跡に使わない。復元後の再適用と失効はGAP-011で検証し、独立削除記録はREV-03の `incarnation_uuid` で照合する。

### DB-02の主体別冪等性

会員と管理者は別認証境界とし、会員は認証済み現在世代の `member_id`、管理者は独立認証の `admin_id` を用いる。ゲストはSession内だけで操作IDを取り扱う。主体の認証・認可、対象の所有権、失効状態の確認を既存結果の返却にも適用。正常な再送では状態遷移・revision確認より先に、主体と操作UUIDで一意に取得し、操作種別・対象・正規化済み内容のハッシュを照合する。一致なら保存済み結果、異内容なら契約の競合、別主体は独立。失効済みセッション・退会済み世代からは再送を受理しない。同時挿入のUQ競合時は自TXを取り消し、同一主体を再認証・認可して確定行の内容を照合する。回答・出題枠・セッション・試験結果の業務UQは独立して維持する。

現行 `MemberStore::open` はUUIDだけで取得し別会員を拒否する。`saveReceipt` は会員ID付きで不足件数の確認行を置き換え、通常の書込はUTCで30日後を `expires_at` に設定する。現行は `SHORTAGE` に期限を適用する一方、通常の行を読取時に期限だけで除外しない。GAP-007では期限セマンティクスの無断変更を避ける。期限内は照合、期限切れは失効フローで同じ主体・対象を確認し、確定回答・提出・移行はそれぞれの業務記録を正本として扱う。古いブックマーク・設定操作等が期限削除後に新規扱いとなる問題は GAP-008-D03。期限が来ただけで再実行・再利用を許さない。

旧データは両NULL・両非NULL・参照孤児と内容照合不能行の件数を検査し、不一致を勝手に帰属変更・削除しない。管理者基盤までは会員受付のみ、管理者行の発生はゼロであることを検査する。両UQと片側CHECKは先行できる。TB35と管理者FKはDEV-015で、参照キー・照合を確認してから追加する。会員退会では旧認証の無効化を確定点と連携し、TB44を会員削除より先に削除する。

### DB-03の採番と既存変換

`ORDER BY answered_at ASC, accepted_sequence ASC`。既存データは旧 `(member_id, accepted_sequence)` の順で新しい全体一意の連番に置換する。同一会員内は元の連番順を厳密に保持し、会員間は会員ID順で決定的に並べる。旧組が重複、欠損又は順序根拠を失っていれば停止する。UUID・UTCの元日時・正誤・無効情報は保持する。書込停止下で旧番号とUUIDの対応を保全し、並行衝突を避けるステージングで検証済みの番号を反映。新しい採番の開始値は移行済み最大値より上とし、全書込経路で明示採番を止める。変換後の数値上限、PHP側の整数表現、既存参照・マッピングも検査する。

同一日時では、既に採番済みの会員回答が今回の新規移行回答より前に並ぶ。元時刻が異なれば元時刻を優先する。移行内では同一日時の元ゲスト採番昇順で挿入し、順序根拠が欠損したデータを推測で変換しない。実力テスト一括提出の同時刻回答は固定された出題位置の昇順で挿入する。同じ会員の通常回答・移行・提出を会員行のロックで直列化し、同時刻の前後は採番で定まる。別会員間で番号の割込みが起きても各バッチ内の相対順序は保持する。エラーや取消による欠番は許容し、採番順を処理完了時刻・コミット順として利用しない。これは承認済みの比較式と新規INSERTの採番から導く順序規則。初回・再回答・最新有効回答の対象集合、問題版継承と無効化の業務判断はGAP-020で確定し、GAP-003/004で共通利用する。

### DB-04のキーと削除規則

| 子 `answers` のFK列（同順の子索引を追加） | 親の参照列（同順のUQを追加） | 保証 |
| --- | --- | --- |
| `(learning_session_id, member_id, exam_version_id)` | `learning_sessions(id, member_id, exam_version_id)` | 回答の所有者と試験版がセッションに一致 |
| `(learning_session_item_id, learning_session_id, question_version_id)` | `learning_session_items(id, learning_session_id, question_version_id)` | 回答の出題枠、セッション、固定問題版が一致 |

全参照列を既存のNOT NULL・型・符号・UUID照合で揃える。両FKのDELETE/UPDATEをRESTRICTとし、親の業務IDや所属を付け替えない。既存の `answers(question_id, question_version_id) → question_versions(question_id, id)` と親キー、出題枠一意・既存の個別FK、回答検索索引を残す。問題IDの単独FKがなくても複合参照経由で同じ問題の版へ拘束される。収録枠の試験版・収録と問題版の一致は既存のサービス照合も継続し、DB-04の2本で収録・分野の全制約まで保証されるとは扱わない。追加前に既存親子を全行照合し、業務IDの付け替えを要する不整合は適用停止。既存のより厳格な保証を維持し、単なる重複索引や制約の整理は実行計画と保証を照合するGAP-007に引き継ぐ。

退会は会員行をロックして認証失効と競合させない。学習は `test_domain_results → test_results`、`test_draft_answers / answers → learning_session_items` を先に処理し、これらの後に `learning_sessions`。ブックマーク、設定、会員同意、認証Session、操作受付を会員行より先に削除し、TB26を明示解除する。誤り報告の匿名化・関連解除と収録要望の削除は該当表の担当工程で接続し、会員行を最後に削除。独立削除記録の不可逆点・障害復旧はGAP-005/011。

### GAP-002・018の実力テスト

S012は試験版の提供可否、既定数（初期20）、10/20/50問、全分野ランダム・不足時の確認を扱う。API01の `MOCK_TEST` 開始で試験版・収録・問題版・枠位置・選択肢順を固定し、重複出題を避ける。S013はAPI02/03/05/06/07とともに中断・再開・前後移動・未提出終了に対応。API03は提出前 `explanation=null` とし、正解を含む応答・媒体を提供しない。確定後の固定版解説はREV-02と公開制限に従う。

| API・保存先 | 確定する設計 |
| --- | --- |
| API08 PUT `/learning-sessions/{id}/drafts/{position}`・TB30 | 認証と対象の所有権、受理済み操作、revision、出題枠、固定版の選択肢を確認。`UNIQUE(learning_session_item_id)` で枠ごとの最新仮回答を置換し、空配列で選択解除。応答は `Session`。`confidence` は契約どおりキー必須・値NULL可。提出済み、終了、除外枠への変更は拒否。ゲストはSession内で同じ規則。 |
| API09 POST `/learning-sessions/{id}/submit`・TB29/31/32 | `operation_id, revision, confirmed_unanswered`。最新公開状態をロック下で確認し、有効な未回答があれば明示確認。全問未回答も確認後に提出可。選択集合の完全一致で均等配点。確定回答、全体・分野別成績、提出状態、操作受付を同一TXで確定。TB31は結果UUIDをPK、`UNIQUE(learning_session_id)` で1回の提出。TB32は `UNIQUE(test_result_id, exam_domain_id)`。同時提出は確定結果を返し再採点しない。中断・終了かつ未提出の成績を作らない。 |
| API10 GET `/learning-sessions/{id}/result`・S014 | `Result` は保存済み確定結果を基準とする。未提出テストに確定結果はなく、GETで学習状態を保存しない。結果UUIDは内部の正本であり、APIは `session_id` を返す。出題・回答・正解・不正解・未回答・除外を区別。テスト分母は有効出題数（出題数−除外数）、不正解数は有効回答数−正解数。分母0は `accuracy: null`、測定した0点は数値0。通常演習の分母は有効回答数。 |

分野別も同じ分母規則で、固定出題に対応する同一試験版の分野を使用する。複数所属は各分野に1回、分野合計と全体の件数は一致しない場合がある。提出と公開停止の競合は更新TXで再確認し、先に停止した枠は未回答と区別して除外し採点しない。試験版停止・全枠除外は終了理由を示して未測定として扱い、架空の0点を保存しない。提出済みの当時成績・回答を保持し、後日の停止で再採点しない。現在の公開状態による本文・解説の閲覧制限と有効履歴集計は分離し、結果表示の詳細は GAP-008-D04。TB30の未提出データとTB31/32の成績はそれぞれ移行の対象。履歴では元日時・版・結果を保持し、退会は分野別成績を結果より先、結果・仮回答・確定回答を参照先の学習行より先に削除する。

現行の `PracticeController` はAPI01/03/10の通常演習等を提供する。正式テストモード、API08/09とTB30〜32は未実装。PoC-04は隔離用採番・提出ストアを使い、DB-03の正式UUIDと正式TB30〜32一式、分野別移行・削除の証明には該当しない。PoC-03も正式の学習ストアに接続するGAP-001と区別する。[PoC証跡](poc-results.md) · [承認済みOpenAPI](https://drive.google.com/file/d/1ny_kkvHbtGFEiOEx3jNv0jy3hmou_5UN/view)
