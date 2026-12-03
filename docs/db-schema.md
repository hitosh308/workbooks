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

MySQL 8.4.13で基準の7件とGAP-007追加適用後を再構築し、`information_schema` で計測した。CakePHPの管理表を除く業務表は、変更前 **28表・249列**、変更後 **28表・249列**。承認済み論理定義は **46表・406列**。物理済み28表の列名はすべて論理定義に対応し、残りは下表の **18表・157列**。Ver.0.4とREV-02/03・GAP-008の追加承認を合わせて、型・桁数・NULL・既定値を照合した。BOOLEANはMySQLの `TINYINT(1)`、NULL可の暗黙既定値はNULLとして比較した。既存のUTC `DATETIME(6)`、UUID `ascii_bin`、キー・生成列・参照規則を確認した。[設計差分と採否](db-design-delta.md#gap-007の実装差分)

| 担当 | 未物理化テーブル | 列数 |
| --- | --- | ---: |
| GAP-001 | TB26 `history_migrations`（J01の移行元ハッシュを含む） | 10 |
| GAP-002/018 | TB30 `test_draft_answers`、TB31 `test_results`、TB32 `test_domain_results` | 24 |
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

同時刻は `ORDER BY answered_at, accepted_sequence` を使用する。番号はコミット順を表さず、ロールバックの欠番を許容する。正式な履歴移行は元の日時を保存し同時刻内で元ゲスト順、正式提出は固定位置順でINSERTする。同じ会員は会員行ロックで直列化する。順序比較は符号なし64ビットを扱えるMySQLで行う。GAP-020が有効回答の対象と版継承を定義する。

### GAP-007の隔離MySQL検証

- 基準7件、空の対象表への8件目の適用・取消・再適用を確認。旧データありの試験では2会員3回答を同一UTC時刻で作成し、旧番号 `(2, 9), (2)` が `(1, 2), (3)` となることを確認した。UUID、各参照ID、JSON選択肢、正誤、確信度、UTCの回答日時・作成日時、無効化時刻と受付記録は比較で一致した。
- 旧データに不正主体の受付または別会員参照の回答を入れ、事前検査で停止することを確認した。旧UQを外した後にCHECK違反を注入して旧番号が保全されること、原因除去後に同じマイグレーションを再実行できること、回答・受付ありの `down` が拒否されることを確認した。
- PDO永続接続を無効にし、異なる接続IDの2接続で異なる会員の回答を確定した。先取得の番号を持つ未確定行が他接続から見えず、後の番号を持つ行が先にコミットできること、ロールバック後の新規行にも一意の番号が払い出されることを確認した。
- 主体が同じ受付UUIDの重複、両NULL・両非NULL、孤児会員を拒否。別会員・別管理者・会員と管理者の同一UUIDを登録できることを確認した。回答の別会員・別試験版・別セッション・別出題枠・異なる問題版・孤児、親の変更・削除を拒否した。
- `tests/Support/Dev004/run-mysql.sh` は5件・336アサーション、失敗・スキップ0。通常の `composer check` はPHPCS、PHPStan level 8、PHPUnitを実行。PHPUnit 217件中161件実行、失敗0、56件は専用ランナー用にスキップ。
- REV-02ゲスト・会員HTTP回帰は承認済みOpenAPI Ver.0.4（SHA-256 `0a5de197d4fb0aef03cb8fd07e0a753439fa432e7320c948cc17b63f9da8b11e`）で成功。GAP-006の参照専用性、公開停止と回答の競合、REV-03/04の世代・失効、同一会員の2端末競合、コミット失敗時の回答と受付の原子性を検証した。
- 同一UUIDの会員間独立処理、同一会員の異内容拒否、期限切れのブックマーク・設定・回答・一時停止・不足確認をHTTPで検証した。期限切れの要求で状態は更新されなかった。
- GitHub Actionsで隔離MySQL、DEV-008/009、DEV-012〜014、既存PoCを含む回帰を確認した。外部Google OAuthと本番・外部台帳の横断試験は従前の制約を維持する。[GAP-007 PR](https://github.com/hitosh308/workbooks/pull/27) · [最初の成功したCI](https://github.com/hitosh308/workbooks/actions/runs/47071443811)
