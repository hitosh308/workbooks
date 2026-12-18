# IMP-ADM-002｜資格情報一括登録

## 入力書式と適用範囲

`certification-catalog-1` は1ファイルで1資格を指定し、複数の試験版を扱う。新規登録と差分更新で同じ書式を使う。AはJSON Schema Draft 2020-12、サンプル、データベースに依存しない入力検証を提供する。BはDry Runと確定登録のサービス、Cは管理画面を提供する。OWNER・ADMINはDry Runを実行でき、確定登録はOWNERが行う。

- [JSON Schema](../resources/catalog/certification-catalog-1.schema.json)
- [新規登録例](../resources/catalog/certification-catalog-1.create.example.json) · [差分更新例](../resources/catalog/certification-catalog-1.patch.example.json)

ルート必須キーは `format`、`request_id`（UUID）、`certification_code`。入力には正式コードを用いる。試験版を識別するキーは `exam_versions` 自身を含めて `exam_version_code` に統一し、所属資格はルートから解決する。数値DB ID、子の資格指定、S050の `update`、公開状態・削除操作、問題・作問プロファイル・自動作問スケジュールは受け付けない。資格区分の `profile` と試験版別指標の `exam_profiles` は表示情報を指す。S050にもカテゴリマスターの事前登録が必要。表示情報2書式は従来の画面・制約で利用する。[S050 Schema](../resources/content/import.schema.json) · [表示情報の登録手順](catalog-import.md) · [調査・制作標準](catalog-production.md) · [表示情報の既存設計](imp-ad-002-rev01.md)

| 任意のルートキー | 明細の識別子 | 新規の入力、または既存値との照合 |
| --- | --- | --- |
| `certification` | ルートの資格コード | `name` |
| `categories` | 登録済みの `code` | 指定した `name`・`parent`・`sort_order` を既存値と照合 |
| `exam_versions` | `exam_version_code` | `name` |
| `exam_domains` | `exam_version_code` + `code` | `name` |
| `knowledge_items` | 行の `code` | `name` |
| `sources` | 行の `code` | `title`、`source_type`、`publisher`、`url` |
| `profile` | ルートの資格コード | 登録する資格区分とそれに対応する根拠 |
| `exam_profiles` | `exam_version_code` | 指定指標とそれに対応する根拠 |
| `occurrences` | `exam_version_code` + `code` | `kind`、`official_url`、`checked_on`、開催方式で必須になる境界 |
| `materials` | 行の `code` | `type`、`title`、`canonical_url`、`source_url`、少なくとも1件の `editions` と新規関連の `sort_order` |
| `default_exam_version_code` | ルートの資格に所属する試験版コード | 資格・試験版ともに公開済み |

### 差分の意味

- 省略したキーや明細は既存値を維持する。空配列は明細の追加・更新が0件という指定。キーがある場合だけ処理し、`false` と `0` は各項目の制約内で有効な値とする。文字列項目の空文字は入力エラーになる。
- 許可項目の `null` は値の明示解除。資格の概要・主催者・公式URL、分野の親、試験版適用期間の各境界、知識項目の説明、資料の版・発行日、表示情報の解除可能項目が該当する。教材の `image_code: null` は既存画像の解除指定。標準試験版の `null` は受け付けない。各項目の許容値はSchemaを参照する。
- 下位配列も明細単位で扱う。資格のカテゴリ関連と分野の知識関連はコード、別名は既存検索正規化後の文字列、出典関連は親明細内の `code`・`purpose`・`reference_location` の組、教材の版関連は教材内の `exam_version_code` を使う。日付・時刻の境界オブジェクトは境界1項目の値として扱う。
- カテゴリは管理メニューの「カテゴリ管理」で事前に登録する。資格との関連付けは従来どおり `certification.categories` に登録済みコードを指定する。ルートの `categories` は省略できる。指定する場合は照合だけを行い、既存値と一致する明細を「変更なし」とする。明示的な `parent: null` は、既存の親が未設定の場合に一致する。サンプルの架空カテゴリコードを試す場合も事前登録が必要。未登録や既存値との矛盾はDry Runでエラーになり、確定時にも照合する。[カテゴリ管理の設計・操作](imp-adm-003-a.md)
- 販売先は教材内で現在のURL（`previous_url`）または候補URLで特定する。楽天の候補URLは公式 `affiliate_html` のhrefから読む。候補を追加する場合は `provider` と `affiliate_url`／`affiliate_html` のいずれか一方を指定する。現在のURLによる差分では、候補URLを省略して確認日・表示順だけを更新できる。候補URLも与えた場合は差し替え候補とする。現在のURLで照合しない場合は `previous_url` を省略する。
- `exam_versions` の `test_enabled` は真偽値、`default_test_count` は10・20・50。各項目を単独で指定できる。登録時の省略値はBの作成規則で扱う。標準版の新規指定・変更は同一資格の公開済み試験版に限り、資格も公開済みであることを要する。新規資格・公開前の版を作るファイルでは標準版指定を省略し、既存の公開手続後に別の差分で指定する。差分例は2027年版が公開済みの状態を想定する。[標準版の既存制約](imp-ad-002-rev01.md#imp-ver-001-標準試験版による新規演習)

## Aの入力検証

`App\Service\Admin\CatalogImportInput::parse(string $json): stdClass` はJSONオブジェクトと配列の形、キーの存在、値、配列順を保持した文書を返す。明示 `null` と省略の判定には `property_exists` を使用する。受付IDの大文字小文字も入力どおり返す。UTF-8、JSON構文、JSONキーの重複、未知キー、必須の識別子、型・列挙・長さ・日付・URL、入力内の明細キーを検証する。確認日は実在するJST日付で今日以前。出典と公開内容との対応やリンク先の確認はB以降の業務検証で扱う。

合格率 `exam_profiles[].pass_rate_pct` は、Schemaで型（数値または `null`）と0〜100の範囲を確認する。PHPは浮動小数点数に変換する前のJSON数値表記から、十進数として0〜100かつ小数第2位までに収まることを確認する。指数表記と末尾のゼロは数値として評価し、`67.25` は有効、`67.251` は入力エラーとなる。Schema単体での検証時は小数精度の確認にPHPの入力検証も使用する。既存の表示情報取込と `PresentationInput` は従来の入力書式と同じ精度・範囲のルールを適用する。

Schemaは既存3ファイルへの相対参照を持ち、PHP実装はリポジトリ内の固定パスから読み込む。入力上限は次のとおり。

| 上限 | 数え方 |
| --- | --- |
| 2 MiB | パース前のUTF-8バイト列 |
| マスター合計1,000明細、各配列500明細 | `certification` を1件とし、`categories`、`exam_versions`、`exam_domains`、`knowledge_items`、`sources` を加算。標準版指定は資格の属性 |
| 表示情報合計100明細 | `profile` を1件とし、`exam_profiles`、`occurrences`、`materials` を加算 |
| 下位配列 | カテゴリ関連・別名・出典関連・知識関連は配列ごとに500件。教材の版関連は教材ごとに100件、販売先は20件 |
| 構造 | 既存スキャナの構造トークン上限500,000とPHP JSONデコーダの深さ引数64 |

`CatalogImportInputError` の `issues` をDry Runのエラー欄に渡せる。各要素に `path`（RFC 6901 JSON Pointer、ルートは空文字）、`rule`、`reason` を持つ。重複JSONキーでは2回目のキーの0始まりUTF-8バイト位置 `byte_offset` を返す。構文・文字コード・合計上限など文書全体のエラーはルートに付ける。Schemaのエラーは最大12件。容量・構造・明細合計の上限超過は413、個別配列の上限を含むSchema違反とその他の入力不備は422とする。

## Bの計画・適用契約

1. 認証済みの権限で対象資格と登録済み明細を照合する。ファイル内で作成予定の参照先も解決し、所属、親子の循環、既存の共有参照、資料の保護、教材の同一実体と販売先の照合を確認する。参照中の出典の改訂で別コードを要する既存規則を維持する。登録済み状態に依存する重複も検出する。
2. 新規明細には作成時の必須項目と既存規則の初期値を適用する。既存明細には指定キーだけを重ね、上記の明細キーで関連を追加・更新する。親の解除は関連する階層条件も検証する。試験版適用期間、日程境界と時系列、公開日程への影響、指標・根拠の対応、教材種別と正規URL・配信元ID、販売先・案件、画像と公開保留の条件を差分適用後の値で検証する。指標を解除するときは従来の根拠情報も解除した結果になることを確認する。確認日が未入力で公開できない教材は、既存の公開保留として扱う。標準版は公開状態、所属、現在の指定を照合し、同じ版を指す場合は変更なしとする。[既存の表示情報ルール](catalog-import.md)
3. Dry Runは新規・更新・変更なし・エラーの件数と、各明細の入力パス・正式識別子・処理区分を返す。変更項目には変更前・変更後を、新規明細には初期値を含む全登録項目を表示する。確定時にマスターへ反映する明細（新規の初期状態は既存規則に従う）と表示情報の下書き明細を明示する。共有対象や公開利用への影響、警告、公開保留理由、JSONエラーの箇所と理由を明細に結び付ける。公開判断は下書きの承認で行う。
4. 確定登録ではOWNER権限を再確認し、必要な行をロックしてDry Runと照合する。対象の状態、共有範囲、権限、変更前の値に競合があれば再Dry Runを求める。受付UUIDは大小文字を同一視し、同一操作者・同一入力の再送には既存結果を返す。同じUUIDの異なる入力・操作者は競合として扱う。マスター更新、表示情報の下書き、受付結果を同一トランザクションで確定する。登録経路で公開状態の直接変更、明細削除、配列全置換を行わない。

### Bのサービス接続

`App\Service\Admin\CatalogImport` に管理操作と同じ CakePHP の `default` 接続を渡す。Cは既存の管理画面用ミドルウェアと管理者Cookieから取得したセッショントークンを使い、次の2メソッドを呼ぶ。

| 呼出し | 返り値と画面での扱い |
| --- | --- |
| `dryRun($token, $json)` | `status`、`counts`、`details`、`confirmation`。検証済み入力では `request_id`、`certification_code` も返す。413は入力上限、422は構文・Schema・業務エラー。200の `confirmation` はサーバー署名付きで、確定時まで元のJSONと一緒に引き継ぐ。 |
| `confirm($token, $json, $confirmation, $password, $reason)` | 受付 `id`、`request_id`、`certification_id`、`draft_ids`、`replayed`。理由は `PresentationCatalog::REASONS` のキー。401・403は認証・権限エラー、409は照合結果の変化または受付ID競合。照合結果が変化した場合はDry Runをやり直し、受付IDが競合した別入力には新しい受付IDを使う。 |

- 集計のキーは `new`、`update`、`unchanged`、`errors`、`warnings`。続く `details` の各行には `type`、`code`、`name`、RFC 6901 の `path`、`operation`（`NEW`、`UPDATE`、`UNCHANGED`、`ERROR`）、`destination`（`MASTER`、`DRAFT`、検証エラーでは `null` の場合あり）、`changes`、`errors`、`warnings`、`impact`、`holds` がある。変更項目は項目名をキーに `before` と `after` を返す。カテゴリ関連、別名、知識関連、資料関連、教材の版関連、販売先も独立した集計行になる。エラー・警告の件数は理由の数。公開保留があっても、登録要件を満たした表示情報は下書きにできる。
- カテゴリ関連・別名・知識関連・資料関連の明細には `relation_owner` を返す。関連元の資格・試験版・分野のうち該当するものを `certification_*`、`exam_version_*`、`exam_domain_*` の `code`・`name`・`status` で示す。公開状態が `PUBLISHED` のマスター、または公開画面に影響する関連の追加・更新には、確定時に直接反映される旨の警告を返す。`UNCHANGED` では関連元を確認でき、警告と `impact` は空になる。
- 関連明細の `impact[].uses` は変更が及ぶ用途を示す。`CERTIFICATION_DETAIL` は資格・試験版の詳細、`CERTIFICATION_LISTING` は公開一覧の表示、`CATEGORY_FILTER` はカテゴリでの絞り込み、`RELATED_CERTIFICATIONS` は関連資格の選出、`CERTIFICATION_SEARCH` は別名による検索照合。別名表記だけを更新した場合は詳細・一覧に反映され、正規化済みの検索キーは変わらない。停止中の資格は詳細の表示範囲を返す。`EXAM_REVIEW_EVIDENCE` と `DOMAIN_REVIEW_EVIDENCE` は公開中の資格・版・分野に対応する管理側のレビュー根拠を指す。利用者向けの根拠表示は問題版の根拠資料から取得する。
- 差分の検証では既存値を補完してから業務規則を適用する。指標を明示解除する場合は、不要になる根拠・適用条件もSchemaで許可された `null` で指定する。教材の版関連を省略して教材本体・販売先だけを変更するときは、対象資格に既存の版関連が必要。教材の共用先を結果に表示し、公開承認で反映する。既存の公開日程を適用期間外にするマスター変更は拒否する。
- 確定は既存の書込み許可・管理者監査を通り、OWNERを再認証してロックした状態で計画を作り直す。マスターや参照先の変更前状態、共用範囲、公開状態と実行予定の差分を署名に結び付ける。マスター反映、表示情報の下書き、受付、成功監査を同一トランザクションで確定する。表示情報がある場合、Cから既存の `/admin/catalog/drafts?batch=<id>` と各明細の個別承認へ接続できる。表示情報がない場合も受付IDを返す。
- 受付は `catalog_import_batches` と `catalog_import_items` を利用する。UUIDは小文字化し、入力の同一性には検証済みJSONのオブジェクトキー順を正規化したSHA-256を使う。配列順は保持する。同一操作者の確定済み再送には同じ受付と下書きIDを返す。
- マイグレーション `20261215000001` は既存の受付テーブルの書式制約に統合JSONを追加し、一意キー付きUUID列を大小文字非区別の照合順序に変更する。追加テーブルと追加列はない。隔離バックアップ・復元では旧世代の履歴とDDLを照合し、新世代への前進移行を検証する。配備と実データ登録は別工程。

## Cの管理画面での操作

1. 管理メニューの**資格情報の一括登録**（`/admin/catalog/integrated-imports`）を開く。UTF-8のJSONファイルを選ぶか、JSONテキストを貼り付ける。どちらも1資格、2 MiBまで。新規登録と差分更新のサンプルは画面からダウンロードできる。
2. **Dry Runで確認**を押す。上部の新規・更新・変更なし・エラー・警告の集計を確認し、分類ごとに明細を開く。処理区分、反映先、JSON上の位置、変更前後、関連元・共有先の公開状態と用途、公開保留理由を確認する。新規明細には初期値も表示する。エラーがあれば入力を修正し、**入力に戻る**で内容を変更した場合もDry Runをやり直す。
3. OWNERは**確定登録**で操作理由と現在のパスワードを入力し、**確認した内容で確定登録**を押す。公開中のマスターへの変更は確定と同時に反映される。表示情報は下書きとして保存される。
4. 完了画面で受付ID、対象資格、下書き件数を確認する。表示情報がある場合は**この受付の下書きを一括承認**を開く。受付の一覧から全件・選択明細の一括承認、または個別確認・承認に進む。マスターだけを反映した場合は下書き0件で完了する。[受付の一括承認](catalog-import.md#受付の一括承認)

確定が409になった場合、対象状態の競合は保持されたJSONでDry Runをやり直す。受付IDの競合は、異なる内容に新しい `request_id`（UUID）を発行してからDry Runを行う。確定の応答が途切れた場合は、同じ操作者で同じJSONと受付IDを再送する。登録済みであれば同じ受付と下書きを表示する。再認証に失敗した場合はログイン状態と現在のパスワードを確認し、保持された入力でDry Runからやり直す。

確定フォームは元JSONをバイト列のまま引き継ぎ、Bの確認署名と元JSONを管理者セッションに結び付ける。再ログイン後はDry Runをやり直す。2 MiBのファイル送信と確認フォームを通せるよう、PHPの `upload_max_filesize` を2 MiB以上、`post_max_size` とWebサーバーの本文上限を3 MiB以上とする。Web実行時の `display_errors` はOffにし、`post_max_size` 超過時のPHP起動警告がレスポンスのステータスを妨げないようにする。入力JSON自体の上限は各操作で2 MiB。

Cloudの隔離MySQL・Chromiumで画面を再検証するには、`bin/codex-dev exec env DEV014_SETTINGS=1 DEV014_BROWSER_ONLY=1 bash tests/Support/Dev008/run.sh` を使う。統合画面と合わせてS050・表示情報の一括登録を確認する。Bのサービス単体の隔離MySQL試験は同じランナーを `IMP_ADM_002_B=1` で実行する。
