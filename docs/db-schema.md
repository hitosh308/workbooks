# DEV-004 DBスキーマ

DEV-002 REVIEW-02の着手判定に基づき、独立マスタ3表・28列を先行実装した。DB設計Ver.0.4の照合基準は46表・403列で、残り43表・375列は保留。承認済み要件Ver.0.2を優先し、PoCの設計変更候補5件は保留した。[正式資料](https://drive.google.com/drive/folders/12mTDIODXDgWNdwDW9m4eWg-3dlGDWphW) · [PoCレビュー](poc-review.md) · [DB設計差分](db-design-delta.md)

## 実装と照合

| 設計ID / テーブル | 列数 | 実装済みカラム（設計順） |
| --- | ---: | --- |
| TB01 `categories` | 8 | `id`, `code`, `name`, `parent_id`, `sort_order`, `status`, `created`, `modified` |
| TB07 `knowledge_items` | 7 | `id`, `code`, `name`, `description`, `status`, `created`, `modified` |
| TB14 `sources` | 13 | `id`, `code`, `title`, `source_type`, `publisher`, `url`, `edition`, `published_at`, `checked_at`, `status`, `notes`, `created`, `modified` |

先行3表の列名・順序・型・長さ・NULL可否・既定値をVer.0.4のカラム定義と照合する。MySQL 8.4の `information_schema` から実定義を取得し、主キー・索引・外部キー・照合順序・エンジンも自動検証する。マイグレーション管理テーブルは業務テーブルの集計から除外する。

- 3表ともInnoDB、utf8mb4、主キーは自動採番の `BIGINT UNSIGNED`。日時はUTCの `DATETIME(6)`、資料の発行日は `DATE`。
- 文字列の既定照合順序は `utf8mb4_0900_ai_ci`。一意な `code` は識別子として大小文字や末尾空白を区別する `utf8mb4_0900_bin` を採用した。日本語検索の正規化と検索順位は後続の業務処理で扱う。
- `categories(parent_id, sort_order)` に索引を作成し、`parent_id` に自己参照外部キーを設定した。親を参照する子がある場合の削除・主キー更新には `RESTRICT` を適用する。ルートの親はNULL、表示順の既定値は0。
- マイグレーションはCakePHP MigrationsのAPIを使用する。MySQL固有のDDLを直接実行する箇所はない。状態CHECKと生成列は、状態値や収録方式の確定後に追加できるよう保留した。
- 各TableにTimestamp、必須・桁数・型の入力検証、コード重複チェックを設定した。カテゴリの親子関連、親の存在、自分自身を親にする指定をORMで検証する。根拠資料URLはHTTPSを検証し、内部メモはEntityのJSON出力から除外する。自動採番IDとTimestamp列は一括代入の対象外。

## DBと業務処理の責務

| 項目 | 保証する箇所 |
| --- | --- |
| 主キー・コードの一意性、カテゴリ親の存在、参照される親の削除禁止 | MySQL。ORMの整合性チェックで入力エラーも返す |
| 複数階層にまたがるカテゴリ循環の防止 | 後続Service。経路確認と競合する階層更新の排他を同じトランザクションで処理する |
| 資料公開可否・資料リンク表示・内部メモへのアクセス制御 | 後続Service・画面。ORMではURL形式とHTTPSを検証し、Entityの既定シリアライズから内部メモを除外する |
| 問題版と公開、学習、退会 | 後続の正式スキーマとService。状態遷移、公開済み版の不変性、版の固定、トランザクション、削除・復元を組み合わせて保証する |

## 保留と引継ぎ

| 対象 | 保留理由・解除時の確認 |
| --- | --- |
| TB02–06、TB08–13、TB15–21 | REVIEW-02の着手範囲外。資格と標準試験版の循環FK、試験版・問題・分野の参照一致、状態体系を確認する。有効収録の一意性はPoCで生成列方式を検証済み。正式な状態式と版継承元・無効化の提案は承認待ち |
| TB22–26 | ISS-001の実Google認証と再認証、ISS-002の正式スキーマでの移行、ISS-003の独立削除記録。移行元識別と会員登録UUIDの提案（DB-01・05）を確認する |
| TB27–34 | ISS-002・004・005。確定回答順序、冗長参照、退会削除との横断検証（DB-03・04）。出題枠への二重回答、重複ブックマーク、提出の一意性を正式MySQLで試験する |
| TB35–39 | REVIEW-02の着手範囲外。独立認証、監査保護、退会時の匿名化・削除規則を正式スキーマで確認する |
| TB40–46 | REVIEW-02の着手範囲外。教材・取込の参照先、操作IDの一意性（DB-02）、通知とレート制限の定義を確認する |

ISS-002はサービス連携PoCでPASS、ISS-004は外部連携を含む総合判定がBLOCKED。ISS-005の設計候補は承認反映0件。DEV-005には、利用可能な独立マスタ、コード比較、カテゴリ階層の更新ルール、上表の依存関係を引き継ぐ。ゲスト学習データはCakePHP Sessionを使用する。

## 実行手順

専用MySQLを起動して検証する場合は、PHP 8.4・PDO MySQL・Dockerが利用できる環境で次を実行する。専用コンテナはネットワーク接続を無効化し、一時Unixソケット経由でアクセスする。

```sh
bash tests/Support/Dev004/run-mysql.sh
```

空DBでの適用と状態確認、全ロールバック、既存の検証テーブルを保持した再適用、Seed、再実行、DB制約とORMを検証する。Dockerコンテナと一時ソケットは試験終了時に破棄する。

明示的に隔離した開発用MySQLへ適用する場合は、`config/app_local.php` 等に専用接続を設定して実行する。以下は接続名を `dev004` とした例。

```sh
bin/cake migrations status -c dev004
bin/cake migrations migrate -c dev004
bin/cake migrations status -c dev004
```

今回の適用分を戻す場合は、検証専用DBで以下を実行する。ロールバックはマイグレーションが作成したテーブルとその行を削除する。`-t 0` はこの3件のみを管理する専用DBで使う。

```sh
bin/cake migrations rollback -c dev004 -t 0
bin/cake migrations status -c dev004
bin/cake migrations migrate -c dev004
```

検証Seedは架空カテゴリ、知識項目、根拠資料の各1件。承認待ちテーブルを必要とする資格・試験版・出題分野・問題3形式・教材は保留。Seedを単独実行する場合は、データベース名 `dev004_sandbox` の専用MySQLへUnixソケットを指定し、空の3表に対して実行する。

```sh
APP_ENV=dev004-isolated bin/cake seeds run -c dev004 DevelopmentMastersSeed
```

Seedは本番データ投入に使用しない。実行済みSeedの強制再投入はコードの一意制約で拒否され、Seedの書き込みはトランザクションで取り消される。

## DEV-006で追加したカタログ

DEV-006の先行整備として承認されたTB02〜06・TB09〜13を追加した。10表は既存のカテゴリ・共通知識マスタを参照する。識別子は既存カテゴリと同じバイナリ照合順序を使う。資格コードの `search` は固定検索ルート用に予約する。MySQLの生成列 `exam_questions.active_question_id` は `ACTIVE` の行だけに問題IDを設定し、試験版内の有効収録を一意にする。

- 標準試験版、同試験版内の親分野、問題版と親問題の一致を複合外部キーで保証する。標準公開版の解決時に同資格の `PUBLISHED` 版であることを確認する。
- `PublicQuestions` は資格・試験版・問題・問題版が `PUBLISHED`、収録が `ACTIVE`、問題版が非表示指定外である行を新規出題候補とする。資格と問題の所属一致も照合する。分野別集計は対象版の公開分野に絞り、子孫分野を含めて問題IDを重複排除する。
- 問題と試験版の資格一致、収録と分野の試験版一致は公開取得時に照合する。これらの収録・分野リンクを管理画面から保存する際の検証と、回答の無効化・履歴継承処理は該当機能の実装時に扱う。

## REV-02の問題版メタデータ

CakePHP Migrationsの `20261201000002` が、従来物理カタログに未実装のTB15・TB17–20（版別根拠、媒体、媒体関連、品質レビュー、検証項目）を作成し、TB10から採用レビューへ外部キーを追加する。レビューの採用と公開は業務サービスで同一トランザクションにまとめる。ファイルはWebルート外の `QUESTION_MEDIA_ROOT` に保管する。公開承認監査・取込や管理者の物理テーブルは後続の実装に依存する。[REV-02実装記録](rev-02.md)

### 会員通常演習の先行実装

`20261201000003` がDB設計のTB22〜25・27〜29・33〜34・44を物理化する。隔離MySQLではCakePHP管理表を除いて28表・248列。採用レビューを含む論理設計値は46表・404列。回答UUID、会員内の採番、出題枠一意制約、所有権と固定版を照合するサービス、保存とコミットの境界は [REV-02実装記録](rev-02.md) を参照。


## REV-03 認証4表の差分

`20261202000001` を隔離MySQL 8.4.13へ適用。CakePHP管理表を除き **28表・249列**（REV-02の28表・248列から1列追加）。論理設計は **46表・405列**。

| テーブル | 実測列数 | 物理制約・索引 |
| --- | ---: | --- |
| members | 8 | 数値PK。既存 `google_sub VARCHAR(255) COLLATE utf8mb4_0900_bin` の一意制約。追加 `incarnation_uuid CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL UNIQUE`、状態CHECK |
| member_sessions | 9 | 数値PK、`token_hash BINARY(32) NOT NULL UNIQUE`、会員FK。既存 `(member_id,expires_at)`、追加 `(member_id,revoked_at)` と `(expires_at)`。認証・最終アクセス・絶対期限・失効の日時CHECK |
| member_consents | 5 | 数値PK、`(member_id,policy_version_id)` の複合UQ、会員とポリシー版へのFK |
| policy_versions | 8 | 数値PK、`(policy_type,version_no)` の複合UQ、`content_hash BINARY(32) NOT NULL` |

認証4表のFK 3本はInnoDBの `NO ACTION`（RESTRICT相当）。日時はUTCの `DATETIME(6)`。絶対期限は認証時刻＋30日。稼働データの復旧でUUIDを維持するため、差分の `down` の前に復元計画を確認する。[マイグレーション適用・復旧手順](rev-03.md#移行と復旧)

## GAP-008の照合基準

2026-12-03 JSTの基準は `origin/main` の `b3715b543ba764eccded249674a8b41a5cdf5a12`。GAP-006のマージで7件の既存マイグレーションに変更はない。業務 **28表・249列** は、このDDLのREV-03およびREVIEW-001における隔離MySQL 8.4.13の実測値（管理表除外）。本作業では実DBへの接続・再計測を行わず、最新mainのDDL・CIと既存実測証跡を突合した。GAP-008反映後の論理設計は **46表・406列**。物理適用はテーブルの担当工程と承認済み範囲に従う。[DB設計差分](db-design-delta.md#gap-008承認反映2026-12-03-jst) · [GAP-007引継ぎ](gap-008-handoff.md) · [REVIEW-001原本](https://drive.google.com/drive/folders/1xYxnqs4YRInwwXD2yJeTNLdX_CkJWxT8)

STEP2でD01〜D05を承認済み。TB26の保存は既存JSONを利用し、実力テストの当時成績と現在分析は既存論理表で分離する。論理46表406列への追加はゼロ。TB44の安全な期限削除の具体化・検証と、索引・制約候補の個別評価はGAP-007以降に引き継ぐ。[STEP2承認記録](db-design-delta.md#gap-008承認反映2026-12-03-jst) · [受入と残課題](gap-008-handoff.md#gap-008受入判定)

## GAP-007正式アプリの物理スキーマ

MySQL 8.4.13で基準の7件とGAP-007追加適用後を再構築し、`information_schema` で計測した。CakePHPの管理表を除く業務表は、基準とSTEP1は **28表・249列**、STEP2適用後は **32表・283列**。承認済み論理定義は **46表・406列**。物理済み32表の列名はすべて論理定義に対応し、残りは下表の **14表・123列**。Ver.0.4とREV-02/03・GAP-008の追加承認を合わせて、型・桁数・NULL・既定値を照合した。BOOLEANはMySQLの `TINYINT(1)`、NULL可の暗黙既定値はNULLとして比較した。既存のUTC `DATETIME(6)`、UUID `ascii_bin`、キー・生成列・参照規則を確認した。[設計差分と採否](db-design-delta.md#gap-007の実装差分)

| 担当 | 未物理化テーブル | 列数 |
| --- | --- | ---: |
| DEV-015 | TB35 `admins`、TB36 `admin_sessions`、TB37 `admin_audit_logs` | 27 |
| DEV-016 | TB08 `exam_domain_knowledge_items`、TB16 `exam_version_sources` | 12 |
| DEV-017 | TB43 `import_batches` | 11 |
| DEV-018 | TB21 `publication_events` | 11 |
| DEV-019 | TB38 `question_reports`、TB39 `certification_requests`、TB45 `notification_outbox`、TB46 `rate_limit_counters` | 37 |
| DEV-020 | TB40 `materials`、TB41 `material_exam_versions`、TB42 `material_links` | 25 |

`20261203000001_AlignPracticePhysicalDesign` の実測定義は以下のとおり。

| テーブル | 変更 |
| --- | --- |
| TB44 | `uq_receipts_member_operation (member_id, operation_uuid)`、`uq_receipts_admin_operation (admin_id, operation_uuid)`、`ck_receipts_one_actor` を追加。旧全体UQを廃止。会員FK・期限IDXを維持。 |
| TB27 | 親UQ `uq_learning_sessions_scope (id, member_id, exam_version_id)` を追加。 |
| TB28 | 親UQ `uq_learning_items_scope (id, learning_session_id, question_version_id)` を追加。 |
| TB29 | UUID PKと枠UQ、問題IDと版の複合FKを維持。会員内UQを全体UQ `uq_answers_sequence` へ置換し、`accepted_sequence BIGINT UNSIGNED NOT NULL AUTO_INCREMENT` に変更。子索引 `ix_answers_session_scope` と `ix_answers_item_scope`、同じ列順の複合FKを追加。両FKは更新・削除ともRESTRICT。 |
| TB22 | `incarnation_uuid CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL UNIQUE` と既存発行・認証を維持。 |

### 切替と復旧

1. 全書込入口（旧アプリ、バッチ、ワーカーを含む）を停止する。整合した切替前バックアップを取得し、別の隔離MySQLで復元可能か確認する。バックアップと切替記録に旧回答の `id, member_id, accepted_sequence`、新旧のテーブル定義と行数を保全する。適用先で外部キー検査を有効にする。
2. 既存TB44の主体・会員参照・結果、TB29の親・版・旧連番を検査する。矛盾があれば適用を止め、由来と修復方針を確認する。既存行を個別に書き換えたり削除したりしない。
3. TB44に新UQ/CHECKを追加し旧全体UQを外す。TB29は旧 `(member_id, accepted_sequence)` の昇順で、UUIDをキーとする新旧番号の一時対応表を作成する。旧UQを外してからUUIDで置換し、対応をトランザクション内で再確認する。番号以外の列を更新しない。全体UQを追加後、AUTO_INCREMENTを有効にし、親UQ・子索引・FKを適用する。
4. MySQL DDLの暗黙コミットがあるため、途中で失敗したら書込停止を維持する。確認済みのDDL段階から同じマイグレーションを再実行できる。番号置換が確定した後も、その時点の採番順で対応表を再作成すると同じ番号になる。旧版に戻す必要がある場合、書込再開前は別途保全したバックアップから復元する。
5. 旧アプリを停止したまま、主体付きの操作UUID照合とDB採番を使用するアプリへ切り替える。新定義での検証後に書込を再開する。以後の障害は前進修正を優先し、旧版へ戻す場合は切替後の差分を保全して再適用方針を決める。別主体で同じUUIDが使われた後に全体UQを戻したり、新回答を無断で破棄したりしない。
6. `down` はTB29とTB44がともに空の場合に限る。空表での取消と再適用、データ保持時の取消拒否を検証する。管理表のマイグレーション状態も併せて確認する。

同時刻は `ORDER BY answered_at, accepted_sequence` を使用する。番号はコミット順を表さず、ロールバックの欠番を許容する。正式な履歴移行は元の日時を保存し同時刻内で元ゲスト順、正式提出は固定位置順でINSERTする。同じ会員は会員行ロックで直列化する。順序比較は符号なし64ビットを扱えるMySQLで行う。有効回答の対象、版継承、既存TB10・TB29との対応は [GAP-020](gap-020.md) を参照。

### GAP-007 STEP1の隔離MySQL検証

- 基準7件、空の対象表への8件目の適用・取消・再適用を確認。旧データありの試験では2会員3回答を同一UTC時刻で作成し、旧番号 `(2, 9), (2)` が `(1, 2), (3)` となることを確認した。UUID、各参照ID、JSON選択肢、正誤、確信度、UTCの回答日時・作成日時、無効化時刻と受付記録は比較で一致した。
- 旧データに不正主体の受付または別会員参照の回答を入れ、事前検査で停止することを確認した。旧UQを外した後にCHECK違反を注入して旧番号が保全されること、原因除去後に同じマイグレーションを再実行できること、回答・受付ありの `down` が拒否されることを確認した。
- PDO永続接続を無効にし、異なる接続IDの2接続で異なる会員の回答を確定した。先取得の番号を持つ未確定行が他接続から見えず、後の番号を持つ行が先にコミットできること、ロールバック後の新規行にも一意の番号が払い出されることを確認した。
- 主体が同じ受付UUIDの重複、両NULL・両非NULL、孤児会員を拒否。別会員・別管理者・会員と管理者の同一UUIDを登録できることを確認した。回答の別会員・別試験版・別セッション・別出題枠・異なる問題版・孤児、親の変更・削除を拒否した。
- `tests/Support/Dev004/run-mysql.sh` は5件・336アサーション、失敗・スキップ0。通常の `composer check` はPHPCS、PHPStan level 8、PHPUnitを実行。PHPUnit 217件中161件実行、失敗0、56件は専用ランナー用にスキップ。
- REV-02ゲスト・会員HTTP回帰は承認済みOpenAPI Ver.0.4（SHA-256 `0a5de197d4fb0aef03cb8fd07e0a753439fa432e7320c948cc17b63f9da8b11e`）で成功。GAP-006の参照専用性、公開停止と回答の競合、REV-03/04の世代・失効、同一会員の2端末競合、コミット失敗時の回答と受付の原子性を検証した。
- 同一UUIDの会員間独立処理、同一会員の異内容拒否、期限切れのブックマーク・設定・回答・一時停止・不足確認をHTTPで検証した。期限切れの要求で状態は更新されなかった。
- GitHub Actionsで隔離MySQL、DEV-008/009、DEV-012〜014、既存PoCを含む回帰を確認した。外部Google OAuthと本番・外部台帳の横断試験は従前の制約を維持する。[GAP-007 PR](https://github.com/hitosh308/workbooks/pull/27) · [最初の成功したCI](https://github.com/hitosh308/workbooks/actions/runs/47071443811)

### GAP-007 STEP2の追加4表

`20261203000002_CreateMigrationAndTestTables` がTB26とTB30〜32の承認済み34列を追加する。前回の保留は実装順の指定による。STEP2でDDLを先行し、業務機能は承認済みの担当に引き継ぐ。[カラム原本](https://docs.google.com/spreadsheets/d/1wOqsPWlHV3zj5_8zH6_O9-b-aCGkWnDx/edit) · [GAP-008の追加承認](db-design-delta.md#gap-008承認反映2026-12-03-jst)

| テーブル | 承認済み列・物理実装 | キーと責任 |
| --- | --- | --- |
| TB26 `history_migrations` | 数値の自動採番PK、2 UUID、NULL可の `member_id`、32バイトの `snapshot_hash` と `source_guest_hash`、JSON、UTC日時3列。会員列は既定NULL、他の業務列はNOT NULLで既定値なし | 2 UUIDは個別UQ。ハッシュと完了日時を非一意索引にし、会員FKをRESTRICTで追加。退会時は参照をNULLにしてJSONを `{}` にできる。 |
| TB30 `test_draft_answers` | 数値の自動採番PK、出題枠ID、選択肢JSON、`VARCHAR(32)` の確信度、UTC日時2列。確信度のみNULL可・既定NULL | 枠へのUQ/FK。版とセッションはTB28の固定参照からたどる。確定回答TB29とは出題枠を共有でき、提出前の仮回答は確定回答がなくても保存できる。選択肢の所属、仮回答の置換・消去はGAP-002/018の提出TXで扱う。 |
| TB31 `test_results` | 結果UUID PK、セッションUUID、非負の出題・回答・正解・未回答・除外の5件数、提出時刻と作成時刻。全列NOT NULL、業務列に既定値なし | セッションUQ/FK。件数の合計一致と正解≦回答をCHECK。試験版はセッションからたどる。提出時点の行を正本として保存し、現在のTB29の無効化で更新しない。 |
| TB32 `test_domain_results` | 数値の自動採番PK、結果UUID、分野ID、同じ5件数、作成時刻。全列NOT NULL、業務列に既定値なし | 結果×分野のUQ、結果と分野へのFK。分野FKの支持索引と同じ件数CHECK。セッションと分野の試験版一致、固定枠との対応はGAP-002/018の提出TXで照合する。 |

UUIDは `CHAR(36) CHARACTER SET ascii COLLATE ascii_bin`、数値IDは `BIGINT UNSIGNED`、件数は `INT UNSIGNED`、日時はUTC `DATETIME(6)`。参照FKはいずれも更新・削除RESTRICT。TB30・31のUQ、TB32の結果を左端とするUQを対応するFKの索引として使う。TB26ハッシュと完了日時以外の新規検索索引は、既存UQとFKの支持に必要なものだけを追加した。

TB26の成功行では、既存JSONにD02の4件数、登録世代、ゲスト絶対期限、削除状態を置く。本人照会は成功後7日で、成功行は `max(ゲスト絶対期限, completed_at + 7日)` まで保存する。退会時はD01のとおり、関連解除した拒否記録を必要な場合だけ元ゲスト絶対期限まで残す。複合索引は検索を支え、同じ移行元で異なるスナップショットの記録を許容する。GAP-001では正規ゲストSessionの共有ファイルロックを取得し、移行元照合からDB確定・削除確認まで維持する。別会員や解除後の記録を確認したら拒否する。現行の共有排他を成立させられない構成では、移行機能の有効化前に別途排他方式を確定する。

確定成績は `question_count = answered_count + unanswered_count + excluded_count`、`correct_count <= answered_count` を満たす。有効出題数は出題数から除外数を引いた値。正解数0で有効出題があるときは測定値0、分母0はNULL（未測定）。未提出はTB31の行がない。提出時に全除外なら未測定の終了理由を既存の学習状態で扱う。TB31/32の確定時点の件数と、現在有効なTB29回答の分析は独立する。分野は複数所属を許し、分野別合計を全体と一致させる制約は置かない。分野の試験版、採点、固定出題枠の整合性は、GAP-002/018の提出TXとGAP-001の移行TXで確認する。確定後の成績の不変性は、提出と移行の各サービスが確定済み結果を保持することで保証する。公開停止の本文・解説・媒体は既存の表示制限を適用する。

STEP2の取消は4表がすべて空の場合に限る。退会時の削除順はTB32→TB31、TB30とTB29→TB28、これらの後にTB27。TB26の関連解除を会員削除より先に行う。DDLの途中停止時は書込停止を維持し、作成済み表の `SHOW CREATE TABLE` が承認済み定義と一致することを確認して再適用する。行がある場合は前進修正または保持したバックアップからの復旧を選び、DDL取消による行の消失を避ける。

STEP2の隔離MySQL試験は5件・424アサーション、失敗・スキップ0。`information_schema`から取得した34列の型・桁数・NULL・既定値・PK・自動採番・UUID照合を原本と比較し、全列一致した。STEP1の既存データから4表を追加し、回答と受付が保持されることを比較した。空の追加表は取消・再適用でき、行があると取消を拒否した。TB26は同一移行元の別スナップショットを保存でき、同一スナップショット、同一移行UUID、NULLのハッシュおよび孤児会員を拒否した。会員削除は明示的に関連解除した後に成功し、元ゲスト期限と匿名の拒否行が残った。

TB30〜32は仮回答の重複・孤児、結果・分野の重複、孤児参照、件数矛盾を実MySQLで拒否した。4枠（2回答・1未回答・1除外）の提出を模したTXを実行し、未コミットの結果が別接続から見えないことを確認した。公開停止と回答無効化、分野所属変更の後に、現在有効な回答の検証用集計が2回答・1正解から1回答・0正解へ変化した。TB31/32の保存行と確定回答の正誤は保持した。分野の数値0と未測定NULLも確認した。

### GAP-007 STEP3の保持と期限削除

TB44の列と索引を維持する。署名文脈、署名鍵、失効境界はTB44に保存しない。会員受付の初回UTC時刻から30日後に `expires_at` を設定する。同内容の再送や不足確認の置換では延長しない。会員のUUIDと文脈はサーバー発行時刻を持ち、期限を受付とコミット直前の双方で確認する。ゲストの業務結果と受付は引き続きゲストSessionに属する。

期限削除コマンドは `expires_at <= UTC_TIMESTAMP(6) - INTERVAL 5 MINUTE` を満たすTB44行だけを削除する。現行の期限索引を使用する。正式リリースの旧形式停止とキーリングを確認した後、明示的な環境設定と `--apply` で有効化する。標準は件数のみの確認。正式環境での日次設定はDEV-021とする。[有効化と復元の手順](../README.md#学習操作文脈の設定と切替)

## GAP-011の退会・復元設計

最新mainの照合基準はGAP-007の物理32表283列と論理46表406列。退会時の世代UUID、FKに従う削除順、TB26の関連解除、外部台帳と復元公開条件は [GAP-011 STEP1](gap-011.md) を参照。STEP1によるスキーマ変更はゼロ。

## DEV-016の物理スキーマ

DEV-015適用後の業務36表315列にTB08・TB16の12列を追加し、38表327列となる。TB08は分野IDと知識項目IDの複合主キーと両親へのFK。TB16は試験版と資料が必須で、分野指定時は `(exam_version_id, exam_domain_id)` の複合FKにより同じ試験版内に限定する。両表を退会時の共有データ保全対象に含める。隔離媒体では33表288列、36表315列、38表327列の世代を区別し、部分適用や復元前後のDDL不一致を拒否する。[DEV-016の検証記録](dev-016.md)

### DEV-017 の登録履歴

TB43 `import_batches` の11列を加えたDEV-017適用時点は39表338列。package_uuid は一意の ascii_bin、package_hash は BINARY(32)、admin_id は admins の外部キー。業務更新・操作受付・完了履歴は同じトランザクションで確定する。退会試験では会員と同じ数値 ID の管理者が持つ登録履歴を共有表チェックサムに含める。旧媒体の33表288列・36表315列・38表327列の照合を保持する。[受入条件と復元回帰](dev-017.md)

### DEV-018 の公開監査

TB21 `publication_events` の11列を追加し、現行業務DBは40表349列。対象種別・ID・作成日時と承認グループUUIDに索引を持つ。TB19の `import_batch_id` とTB20の `resolved_by` にそれぞれTB43・TB35への外部キーを整備した。TB21の主体もTB35を参照する。退会後も公開監査を保持し、復元時には33表288列、36表315列、38表327列、39表338列の旧媒体と現行媒体を区別する。[判定・試験](dev-018.md)

### DEV-019 と DEV-020 の物理スキーマ

DEV-019でTB38・39・45・46を加えた世代は44表386列。DEV-020のTB40 `materials` は12列で教材コードを一意とし、許諾画像は `media_assets` の媒体行を参照する。TB41 `material_exam_versions` は4列で教材・試験版の複合主キーを持ち、学習目的と表示順を組合せ別に管理する。DEV-020時点のTB42 `material_links` は9列で販売先別URL・表示順・確認日時・公開状態を保持し、業務全体は47表411列。3表は共有データとして退会後も保持する。問い合わせの返信先・本文を保存する業務表は追加していない。[受入条件と実運用の判断事項](dev-020.md)

DEV-021-AFF01の追加migration `20261208000001` はTB42に `affiliate_html TEXT NULL` を加える。業務全体は47表412列。既存行は `NULL` のURL形式で、HTML形式の行は元のソースと検証済みの `href` を保持する。退会・隔離復元のスキーマ照合ではmigration履歴、列数、追加列の型とNULL許容を照合し、47表411列およびそれ以前の媒体も識別する。[登録形式と公開条件](dev-020.md#dev-021-aff01-楽天公式テキストリンク)

### AUT-005の登録結果と登録前レビュー

`20261211000001` 適用後の業務物理スキーマは49表432列。18件目のmigrationでInnoDBの2表20列を追加する。

| 表 | 列数 | 用途と制約 |
| --- | --- | --- |
| `aut_registration_results` | 13 | 自動主体 `content-drive`、package_id・request_id、ZIP SHA-256、結果・時刻・所要時間。成功行に登録前レビューと証跡の原本を格納。成功行のみ生成列でpackage_id・request_idを一意に制約する |
| `aut_preregistration_reviews` | 7 | 結果＋制作IDを主キーとし、制作改訂・実登録版・収録・版ハッシュ・スコープハッシュを格納。問題版と収録をそれぞれ一意に制約し、結果・問題版・収録の各FKで保護する |

人間の `import_batches.admin_id` と後段の `quality_reviews`・`quality_review_items` の契約はDEV-017・018の定義に従う。登録前レビュー原本の各時刻を保持し、登録完了は対応する結果の `processed_at` で取得する。記録がある世代からのDDL巻戻しは前進復旧を選ぶ。[AUT-005契約](aut-005.md)

## IMP-AD-003-Aの資格紹介・教材カタログ

`20261213000001` 適用後は業務55表523列、migration履歴19件。資格紹介・試験版別指標・開催回・教材画像・取込バッチと明細の6表を追加し、既存 `materials` にNULL許容の7列を追加した。物理定義、年度集計のみの公式合格率の登録条件、旧画像参照と新画像参照の排他、取込明細の終端条件は[確定設計](imp-ad-002-rev01.md#2-db物理設計003-a対象)を参照。
