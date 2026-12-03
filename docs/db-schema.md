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
