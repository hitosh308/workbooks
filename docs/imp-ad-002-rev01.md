# IMP-AD-002-REV01｜資格紹介・教材表示拡張 確定設計・実装引継ぎ

- 作成日：2026-12-13 JST
- 対象：hitosh308/workbooks（https://github.com/hitosh308/workbooks）
- 設計基準main：`04f853ea17b4d1901462cdf9f5036d1c5f1001e5`
- 根拠：オーナー承認済みIMP-AD-J01〜J07、IMP-AD-002詳細設計、PM指摘R01〜R04、IMP-AD-002-REV01、REV01合格時のPM補足（年度集計のみの合格率も登録可能）。IMP-AD-001/002のチャット報告を統合した実装引継ぎ版。
- 状態：基本方針・REV01はPMレビュー済み。DDLは設計値であり実測未確定。既存の正式要件に対する本改修の承認済み差分を記載する。本文に記した実装上の補足（内部識別子・検証方法等）はPMの具体化であり、重大な仕様変更を無断で追加する根拠ではない。
- 参照順位：本書の承認済み変更点 → 現行要件・設計・コード（変更対象外は現行を維持）。実装開始時は最新mainとAGENTS.mdを確認する。競合・重大な不整合があれば根拠を示してPMへ返す。
- 現在の対象タスクは **IMP-AD-003-Aのみ**。後続の管理画面・インポート・公開UIは本書に全体設計として掲載するが、Aでは実装しない。

## 1. 承認済み方針（J01〜J07）

| ID | 決定事項 |
|---|---|
| J01 | 紹介用情報を作問マスターから分離。既存名称・概要・主催・公式URLを読み取り再利用。資格区分は資格、難易度・勉強時間・合格率・受験料は試験版単位。各値の出典・確認日・適用条件、公式値と推定の区別。未確認は「未確認」。 |
| J02 | 複数開催回を試験版単位で管理。固定日程、随時CBT、未発表、受付前・中・終了等。JST基準の締切とカウントダウン。旧版に無関係な日程を出さない。 |
| J03 | 既存S047、TB40〜42を再利用。書籍（REFERENCE/WORKBOOK）・Udemy・YouTube。詳細は各2件、結果は各1件、適格条件を先に適用して並べる。空の種別は非表示。 |
| J04 | S005/S006：名称・概要・区分、4指標、演習と実力テスト導線、次回日程、書籍、Udemy、YouTube、更新日・出典。目次・長文記事なし。既存の進捗・分野別演習・関連資格等は維持。S011/S014：全体正答率・回答数の集計直後に教材を置く。S014では分野別成績の前。既存結果・学習導線を維持。 |
| J05 | ASPの掲載制約・広告明示・画像許諾を維持。楽天は従来どおりS005/S006限定。YouTubeは無料動画の外部リンク方式、埋め込みなし、広告・ASP承認・affiliate_click対象外。学習中は広告なし。報酬は採点・解説・分析に影響しない。 |
| J06 | Work調査結果を独立した表示用JSONからDry Run・下書き登録。画像・広告リンク未確定でも候補登録可。オーナーが補完し教材単位で承認。既存S050の作問契約は変更しない。 |
| J07 | 紹介・教材・画像の変更で作問用比較値を変えない。既存support-1/2、固定スキル、発行済み依頼・完成ZIP・登録契約を維持。既存問題の再制作・再登録・再レビュー不要。移行・退会・復元・配備の既存厳密ゲートを維持。通常更新で日次作問を停止しない。 |

REV01修正：R01は試験版別指標、R02は未確定候補の登録と明細単位の承認・共用影響確認、R03は画像・補足情報の任意化と代替画像、R04は教材画像の作問画像からの分離と案件別掲載面制御。価格・セール価格・評価・レビュー数・在庫・価格API・合格率履歴分析は対象外。

## 2. DB物理設計（003-A対象）

基準は業務49表432列、migration18件。6表84列＋materialsへの7列＝業務55表523列、migration19件を想定。cake_migrations込み56表530列。最新mainに変更があれば実差分から再算出。既存ID・列・FK・データを削除・再採番しない。

共通規約：新表はInnoDB、utf8mb4_0900_ai_ci。コード・状態・列挙識別子・UUID等のASCII識別子は CHARACTER SET ascii COLLATE ascii_bin。ID/FKはBIGINT UNSIGNED。日時DATETIME(6) UTC、確認日DATE。下記「?」はNULL可（既定NULL）、他はNOT NULL。明示のないNOT NULL列は既定値なし。FKはON DELETE/UPDATE RESTRICT（既存実装と同等の拒否動作）。索引・制約の物理名は既存規約に合わせ実装で確定する。既存列の照合順序や型は不要に変更しない。コードやUUIDの構文、URLの正規性、実日付・未来確認日、権利・案件承認等の外部条件は後続の共通業務検証で検証する。DB CHECKはNULLのUNKNOWNを許容して組合せ違反が通らないようIS NULL/IS NOT NULLを明示する。

### 2.1 certification_profiles（8列）

| 列 | 型 | NULL/既定 |
|---|---|---|
| certification_id | BIGINT UNSIGNED | NOT NULL、PK/FK certifications.id |
| status | VARCHAR(16) ASCII | NOT NULL |
| category | VARCHAR(16) ASCII | ? |
| category_source_url | VARCHAR(2048) | ? |
| category_checked_on | DATE | ? |
| category_conditions | VARCHAR(500) | ? |
| created | DATETIME(6) | NOT NULL |
| modified | DATETIME(6) | NOT NULL |

CHECK status IN (PUBLISHED,SUSPENDED)、categoryはNATIONAL/PUBLIC/PRIVATE/OTHERまたはNULL。値ありなら出典URLと確認日必須。値がない場合は未確認と扱い、孤立した根拠グループを持たない。日本語表示：国家資格、公的資格、民間資格、その他。既存カテゴリとは別概念。下書きは取込明細に保持し、ここにDRAFT行を作らない。

### 2.2 exam_version_profiles（25列）

| 列 | 型 | NULL/既定 |
|---|---|---|
| exam_version_id | BIGINT UNSIGNED | NOT NULL、PK/FK exam_versions.id |
| status | VARCHAR(16) ASCII | NOT NULL |
| difficulty_level | TINYINT UNSIGNED | ? |
| difficulty_basis | VARCHAR(16) ASCII | ? |
| difficulty_source_url | VARCHAR(2048) | ? |
| difficulty_checked_on | DATE | ? |
| difficulty_conditions | VARCHAR(500) | ? |
| study_hours_min | SMALLINT UNSIGNED | ? |
| study_hours_max | SMALLINT UNSIGNED | ? |
| study_basis | VARCHAR(16) ASCII | ? |
| study_source_url | VARCHAR(2048) | ? |
| study_checked_on | DATE | ? |
| study_conditions | VARCHAR(500) | ? |
| pass_rate_pct | DECIMAL(5,2) | ? |
| pass_exam_year | SMALLINT UNSIGNED | ? |
| pass_exam_session | VARCHAR(120) | ? |
| pass_source_url | VARCHAR(2048) | ? |
| pass_checked_on | DATE | ? |
| pass_conditions | VARCHAR(500) | ? |
| fee_jpy | INT UNSIGNED | ? |
| fee_source_url | VARCHAR(2048) | ? |
| fee_checked_on | DATE | ? |
| fee_conditions | VARCHAR(500) | ? |
| created | DATETIME(6) | NOT NULL |
| modified | DATETIME(6) | NOT NULL |

CHECKと業務検証の意味：
- statusはPUBLISHED/SUSPENDED。各指標は独立して任意。値がなければ付帯値はNULLにし、値がある指標は確認日必須。
- 難易度1〜5、basisはOFFICIAL/ESTIMATE。OFFICIALなら出典URL必須。ESTIMATEならconditionsに推定根拠の説明必須、参照URLは任意。勉強時間は上下とも1以上・下限≦上限・両方の登録を要求。単一値は上下同値。basisと根拠の扱いは難易度と同様。
- 合格率0〜100（0%は欠損ではない）。対象年度、公式出典URL、確認日必須。試験回別の値は対象回名も必須。**年度集計のみの公式発表はpass_exam_session=NULLを許可し、pass_conditionsに年度集計であることを記録する（REV01に対するPM確定補足）。** 対象回を作り出さない。年度は実在する正の年。代表値1件のみ。過去開催回レコードへのFKは不要。
- 受験料は円単位の非負整数（確認済み無料は0円）。公式出典URL・確認日必須。税込/税別、手数料、受験方式など公表されている条件はconditionsに記録。
- 公式値／推定値・対象版・年度・試験回を識別できるよう後続UIで表示する。難易度の具体的評価基準は初期データ整備前に決定し、今は数値を捏造しない。
- 版を越える自動フォールバック・伝播なし。管理者が適用を確認して別版へ複製することは後続で可能にする。

### 2.3 exam_occurrences（19列）

| 列 | 型 | NULL/既定 |
|---|---|---|
| id | BIGINT UNSIGNED | NOT NULL、AUTO_INCREMENT PK |
| exam_version_id | BIGINT UNSIGNED | NOT NULL、FK exam_versions.id |
| code | VARCHAR(64) ASCII | NOT NULL |
| title | VARCHAR(255) | ? |
| kind | VARCHAR(16) ASCII | NOT NULL |
| status | VARCHAR(16) ASCII | NOT NULL |
| rolling | TINYINT UNSIGNED | NOT NULL DEFAULT 0 |
| exam_starts_at | DATETIME(6) | ? |
| exam_ends_exclusive_at | DATETIME(6) | ? |
| apply_starts_at | DATETIME(6) | ? |
| apply_deadline_exclusive_at | DATETIME(6) | ? |
| exam_starts_precision | VARCHAR(8) ASCII | ? |
| exam_ends_precision | VARCHAR(8) ASCII | ? |
| apply_starts_precision | VARCHAR(8) ASCII | ? |
| apply_deadline_precision | VARCHAR(8) ASCII | ? |
| official_url | VARCHAR(2048) | NOT NULL |
| checked_on | DATE | NOT NULL |
| created | DATETIME(6) | NOT NULL |
| modified | DATETIME(6) | NOT NULL |

UQ(exam_version_id,code)、INDEX(exam_version_id,status,exam_starts_at,id)。CHECK：kind FIXED/CBT/UNANNOUNCED、status PUBLISHED/SUSPENDED、rolling 0/1。日時と精度（DATE/TIME）はそれぞれ対で登録、FIXEDは試験開始必須、UNANNOUNCEDは全4日時NULL、rolling=1はCBTかつ受付開始・締切の双方NULLに限る。試験/受付各組の開始・終了が揃えば開始＜排他的終了。試験版と無関係な開催回は登録不可（業務検証）。

日時契約：日付だけの開始はJST当日0時、日付だけの終了・締切はJST翌日0時を排他的境界としてUTC保存。時刻指定は公表時刻を排他的境界とする。精度は公表値のDATE/TIMEを保持。時刻未公表を23:59と捏造しない。

### 2.4 material_images（11列）

| 列 | 型 | NULL/既定 |
|---|---|---|
| id | BIGINT UNSIGNED | NOT NULL、AUTO_INCREMENT PK |
| code | VARCHAR(64) ASCII | NOT NULL、UQ |
| storage_path | VARCHAR(255) | NOT NULL、UQ |
| mime_type | VARCHAR(32) ASCII | NOT NULL |
| content_hash | BINARY(32) | NOT NULL |
| file_size | INT UNSIGNED | NOT NULL |
| alt_text | VARCHAR(255) | NOT NULL |
| rights_notes | TEXT | NOT NULL |
| status | VARCHAR(16) ASCII | NOT NULL |
| created | DATETIME(6) | NOT NULL |
| modified | DATETIME(6) | NOT NULL |

CHECK：status DRAFT/PUBLISHED/SUSPENDED、mime_type image/png・image/jpeg・image/webp、file_size>0。既存の非公開画像領域の下で、問題画像と衝突しない教材専用パス/命名を採用。既存QuestionMedia等の安全なファイル検証を再利用できる範囲で共用するが、media_assetsへの書込みや作問画像への上書き・削除はしない。権利の確認できた実体だけを保存し、実MIME、サイズ、SHA-256、生パスの境界、シンボリックリンク等の既存拒否条件を適用。差し替えは新しいファイル/行＋参照切替。停止/許諾取消は公開経路から除外し、代替画像。旧書籍のimage_asset_idは読取り継続し、教材側の停止は教材の関連解除または停止で行う。旧作問画像自体の変更はしない。バックアップ・復元では保全対象の実体と参照を厳密照合。未承認素材を取得・保存しない。

### 2.5 catalog_import_batches（8列）

| 列 | 型 | NULL/既定 |
|---|---|---|
| id | BIGINT UNSIGNED | NOT NULL、AUTO_INCREMENT PK |
| request_uuid | CHAR(36) ASCII | NOT NULL、UQ |
| certification_id | BIGINT UNSIGNED | NOT NULL、FK certifications.id |
| format | VARCHAR(40) ASCII | NOT NULL |
| payload_hash | BINARY(32) | NOT NULL |
| plan_hash | BINARY(32) | NOT NULL |
| created_by | BIGINT UNSIGNED | NOT NULL、FK admins.id |
| created | DATETIME(6) | NOT NULL |

INDEX(certification_id,created,id)。formatはcertification-presentation-1/certification-materials-1。状態は明細から集計し、バッチに状態列や元payload列を追加しない。入力の同一性はpayload_hash、検証計画はplan_hash。受付UUID再送・異なる入力の拒否は後続サービスで行う。

### 2.6 catalog_import_items（13列）

| 列 | 型 | NULL/既定 |
|---|---|---|
| id | BIGINT UNSIGNED | NOT NULL、AUTO_INCREMENT PK |
| batch_id | BIGINT UNSIGNED | NOT NULL、FK catalog_import_batches.id |
| item_key | VARCHAR(191) ASCII | NOT NULL |
| kind | VARCHAR(16) ASCII | NOT NULL |
| draft_payload | JSON | NOT NULL |
| base_hash | BINARY(32) | NOT NULL |
| status | VARCHAR(16) ASCII | NOT NULL |
| revision | INT UNSIGNED | NOT NULL DEFAULT 1 |
| decision_uuid | CHAR(36) ASCII | ?、UQ |
| decided_by | BIGINT UNSIGNED | ?、FK admins.id |
| modified | DATETIME(6) | NOT NULL |
| decided_at | DATETIME(6) | ? |
| result | JSON | ? |

UQ(batch_id,item_key)、INDEX(batch_id,status,id)。status DRAFT/APPLIED/CANCELLED、revision>=1。DRAFTはdecision_uuid/decided_by/decided_at/resultの全てNULL、APPLIED/CANCELLEDは全て非NULL。kindは資格紹介・試験版指標・開催回・教材を区別（内部コード案PROFILE/EXAM_PROFILE/OCCURRENCE/MATERIAL、Aで確定し文書化。既存命名規約を優先）。JSONは業務契約でオブジェクトとして検証。明細の適用・監査・終端状態更新は同一トランザクション。旧改訂と異なる決定操作は拒否し、同一決定UUIDかつ同一操作再送に確定結果を返す。停止後に古い明細を再送して再公開しない。明細のbase_hashは共用範囲を含む競合照合に使用。承認・取消に関する業務処理は003-C。

### 2.7 materials（既存TB40へ7列追加）

| 追加列 | 型 | NULL/既定 |
|---|---|---|
| checked_on | DATE | ? |
| presenter_name | VARCHAR(255) | ? |
| duration_seconds | INT UNSIGNED | ? |
| provider_item_key | VARCHAR(128) ASCII | ? |
| material_image_id | BIGINT UNSIGNED | ?、FK material_images.id |
| canonical_url | VARCHAR(2048) | ? |
| source_url | VARCHAR(2048) | ? |

UQ(material_type,provider_item_key)、FK支持索引。CHECK：新旧画像ID（image_asset_id/material_image_id）の同時指定不可、duration_secondsはNULLまたは正。既存material_type VARCHAR(32)を維持し、REFERENCE/WORKBOOK/UDEMY/YOUTUBEを扱う。新規の種別制約は既存値の事前確認と整合させる。既存書籍のコード・版・ISBN・publisher・edition・description・status・日時・画像参照は変更しない。TB41 material_exam_versionsおよびTB42 material_links（楽天affiliate_html含む）は列追加なし。旧公開書籍は新列NULLのまま従来条件で継続可能とし、新規公開または同一性・販売先変更時はcanonical_urlとsource_urlを補完。新規動画の配信元安定IDは公開時必須、講師名/チャンネル名・時間・画像は任意。YouTubeは動画IDから正規watch URLを生成する（無料リンク用TB42行なし）。canonical_urlは正規商品/講座/動画URL、source_urlは根拠、affiliate_url/HTMLは別途承認するリンク。

## 3. 後続の管理・一括登録設計（003-B/C。Aでは実装しない）

S046で資格紹介、S047で試験版指標・日程・教材・販売先の編集。既存管理ナビ・認証・再認証・CSRF・監査・競合検出を共用。表示用の個別編集も取込明細の下書き・差分確認・承認と整合。既存S050（JSON/ZIP 1.0、authoring-1）は変更しない。新規の専用公開APIは不要。

登録書式案：`certification-presentation-1` / `certification-materials-1`。共通必須format/request_id(UUID)/certification_code。UTF-8、初期1MiB・主要レコード100件上限。JSON Schemaと業務検証、未知キー・重複JSONキー・不正な型・存在しないコード・対象版違いを拒否。紹介は資格区分、exam_version_codeごとの4指標、occurrencesの任意組合せ。各指標は値・確認日・根拠区分/出典・条件・対象年度/回。開催回は版コード・開催回コード・kind・official_url・checked_on必須、境界は{"date":"YYYY-MM-DD"}または{"at":"RFC3339 +09:00"}。教材はmaterials配列、code/type/title/canonical_url/source_url/editions（対象版・sort_order、任意learning_purpose）。画像コード、広告リンク、補足項目は任意、動画は配信元識別子を確認。前回サンプルの値を実データとして登録しない。省略項目・未記載行は保持、明示nullは解除可能な任意項目だけ。教材コード・版との関連・開催回の複合キーで照合。リンク差し替えは旧URLを明示、ISBN・版一致候補はDry Runで既存コード確認。別コード同一動画/講座は一意制約。

Dry RunはDB業務・バッチ未更新。入力エラーと公開保留と任意欠損を分離。ADMIN/OWNERの再認証付き下書き保存時に再検証。バッチ＋明細を一つのトランザクションで保存し、同じrequest_uuidと同じ入力は既存IDを返す。UUIDが同じで入力が違えば409。S047で補完・差分/共用版確認、OWNERが個別承認。教材本体＋承認対象の版関連・リンク＋監査＋明細確定を一つのトランザクションで適用。未承認他明細・既存公開行は維持。競合・失敗で対象明細は部分反映しない。停止・取消は再認証済み管理者が理由付き操作、再公開はOWNER明示承認。監査はadmin_audit_logsへ操作者・対象・影響版・改訂・操作/理由/結果/受付ID・必要ハッシュ、原本広告HTML・URLクエリ・認証情報は転記しない。

## 4. 後続の公開面仕様（003-B/C、004、005）

### 4.1 資格詳細 S005/S006

S005は標準公開版、S006はURLで指定した版の参照用画面。名前/対応試験版/収録問題数→概要→主要指標→演習導線・次回試験日程→教材→学習状況・出題分野・関連資格→情報更新日・出典。PC：指標4列、演習・試験日程2列、各教材種別2列（画像左）。スマホ：指標2×2、演習・日程縦、書籍2列（画像上）、動画縦（画像上）。教材各2件＋3件目以降同一ページのdetails展開。実際の演習可能数、進捗、分野別演習、関連資格、ゲスト案内、復習/再開等は削除しない。長文記事・目次はなし。未確認項目は「未確認」、公開反映日と根拠ごとの確認日を区別。既存canonical・OGP・パンくず・sitemap/noindex/個人化ページprivate no-storeを保持。

日程選択：対象版公開行のみ。終了済み除外、実施中FIXED→最も近い未来FIXED→現在有効CBT→UNANNOUNCED、同順位は開始日時・開催回コード順。時間指定で終了未公表なら開始までを次回候補とする。開始未来で受付前、締切到来で受付終了、両境界確認済みかつ開始≦現在＜締切なら受付中、rolling CBTは随時受付。確認不足は受付期間未確認、該当行なしは日程未確認。未発表確認行は日程未発表。日付精度はJST暦日差で「あとN日」「締切当日」、時刻精度は残り日・時間・分。受付中で締切確定時のみカウントダウン。サーバー初期判定と境界/タブ復帰再評価、JSなしでも公表値表示。

### 4.2 結果 S011/S014

全体正答率・回答数のサマリー→おすすめ学習教材（各1件、PC最大3列/スマホ縦、画像左のコンパクトカード）→S014分野別成績→問題別結果→既存学習導線。S011は既存の次の学習等を維持。成績閲覧認可後、COMPLETED、終了理由PUBLICATION_STOPPED以外、denominator>0、accuracy非NULL。S014は確定test_result必須。有効な0%は表示可。未提出・途中終了・公開停止による終了・全除外には教材なし。結果の教材はセッションに固定した試験版を使う。採点、解説、学習分析、既存結果APIは変更しない。

### 4.3 教材の公開判定

資格・対象版・教材の公開と、対象版へのTB41の明示的な関連が必要。書籍はREFERENCE/WORKBOOKを一枠に合算する。書籍・Udemyは正規URL、出典、確認日を公開承認時に確認する。Udemyは安定した配信元IDも確認する。S005・S006・S011・S014では、その面で有効な広告販売先があれば表示し、なければ有効な正規商品・講座ページを表示する。旧教材の正規URLは空でも有効な販売先で表示可能。YouTubeは安全な動画IDと正規URL、対応版、確認日、公開状態の確認が必要。講師名・チャンネル名・時間・許諾済み画像は任意。未確認の補足は非表示とし、画像なし・停止時は共通代替画像を使う。画像の直接取得も教材の掲載可否と権利・実体を確認する。購入は任意とし、学習機能は無料と明示する。[IMP-AD-009](#16-imp-ad-009-教材公開と広告掲載条件の分離)

既存Materials.campaignsを拡張し、案件のASP・正確なHTTPSホスト・URL・教材コード・許可画面(S005/S006/S011/S014)を公開時と表示時に照合。未設定/取消/不一致はfail closed。既存案件は切替前にオーナーが許可面を明示。楽天は現行の公式テキスト原本/href検証、一般公開S005/S006のみ、staging/Basic/結果画面除外を維持し、案件設定で拡張不可。YouTubeは自サイト配信の許諾済み画像または代替画像＋外部リンクのみ。ページ閲覧時のYouTube第三者通信なし。無料動画に広告表記/ASP承認/affiliate_clickなし。アフィリエイトは同意後既存計測・sponsored等維持。リンク不適格を除外した後、TB41.sort_order ASC、materials.id ASCで並べ、各種別件数制限。販売先はTB42.sort_order ASC、id ASC。0件の種別見出しと全種別0件の領域を非表示。ASPの実案件・公開面・素材許諾はオーナー確認前に有効化しない。

## 5. 003-A：移行・保全・互換性（実装対象）

1. 追加の前進migration 1件を基本とする。新表は空、新列はNULL、既存データを保持。MySQL DDLの暗黙commitを考慮し、部分適用・未知スキーマを検知して停止。自動で修復・スキーマ指紋採用・破壊的downを行わない。既存データを持つ旧世代からの移行も試験。実DDL・索引・FK・CHECK・履歴をMySQL 8.0.46/8.4.13で採取し、期待値は隔離実測で確定。
2. GuestSchema、GuestDataInventory、GuestBackupRecord、GuestRestoreSql、IsolatedBackupMedia、MemberDeletion、bin/deploy、DEV-021-DEPLOY-AUTO01および関連する固定世代・列数・画像・監査・履歴検査を確認/更新。旧16〜18世代の既存厳密検査を保持し、旧バックアップを記録された世代のまま隔離復元、照合してから承認済み移行。新世代は公開・下書き・明細・承認記録・教材画像実体を整合保全。欠損/ハッシュ違い/未知表/未知列/未知DDL/余分なmigration履歴を拒否。自動配備は既存停止・排出・共有ロック・暗号化保全・適用後検査・明示再開を維持。本番ゲストの独立承認を維持。復元・退会の検査対象に新表/列を追加し、会員データへの新参照を作らず共有コンテンツを保全する。
3. 作問マスター（certifications、exam_versions、sources、media_assets等）の通常更新を伴わず、表示専用データの追加・更新・停止を実現。既存エクスポートの明示抽出列・形式を維持。support-1（manifest/authoring-content/coverage）、support-2（比較投影追加）、比較ダイジェストを変更しない。取得時刻・ZIPメタ情報を除き、同条件でauthoring-content.json、coverage.jsonの生バイトとcomparison_digest、support-2のcomparison-content.json投影を比較する。表示情報・教材・画像の追加/更新/停止で不変。作問データを変更した対照では変化することを確認。旧支援ZIP、既存S050、固定スキル、発行済み依頼、完成ZIP、自動登録、AUT-015の固定原本・Queue/Profiles/Allocations/Results/ResultsV2を維持。日次作問や実環境の設定は操作しない。
4. 保全対象はDBと既存私有画像領域を基本とする。新しい教材画像の名前空間・バックアップパス・復元時の検証を一貫させる。実装によって既存作問画像のファイル実体やmedia_assetsが変わらないようにする。画像基盤はA、管理UI・取込・公開配信の最終条件はB〜E（003-B/C、004/005）で検証する。

## 6. 受入条件・試験

- A01：新6表84列＋既存7列、列数・FK・CHECK・一意制約・索引の一致、旧データ保持、孤児・不正な組合せ拒否。年度のみの合格率と0円/0%の有効値。
- A02：実MySQL両対応版での第18→19世代移行。旧16〜18世代・新19世代の隔離復元、履歴超過・部分DDL・不明世代拒否。既存のゲスト配備・自動配備の回帰。
- A03：教材画像基盤の安全性・許諾・型/サイズ/ハッシュ/パス検証、差替・停止、欠損/ハッシュ不一致検出、画像とDBの整合保全、旧画像参照維持。
- A04：退会・再退会・セッション失効・共有教材保全・退会関連復元。既存保全と復元ゲートの非緩和。
- A05：前節の比較不変性と対照ケース、作問支援・自動登録回帰。既存の試験ランナーを使用する。A未実装の後続画面・承認操作を成功扱いしない。
- 後続REV01-AC01：同資格2版の異なる指標、標準版切替、未確認、合格率年度・回の区別。AC02：リンク/画像なし下書き、1件承認・未承認保持。AC03：共用範囲・競合・冪等性・原子性。AC04：代替画像・任意補足・未許諾拒否・直URL停止。AC05：案件別掲載面・楽天制約・YouTube無計測/閲覧時外部通信なし。AC06：両支援形式の比較不変・旧契約回帰。AC07：新旧世代・退会・復元・配備。元の結果/資格画面、JST境界、各種件数、旧版、0問、同意・撤回・タグ障害・XSS等の試験も維持。

## 7. タスク分割・引継ぎ

- IMP-AD-001：調査完了。IMP-AD-002：REV01 PMレビュー完了。
- IMP-AD-003-A：DB・移行・画像/保全基盤（今回）。003-B：資格/日程/教材管理・案件掲載面。003-C：表示用2書式・Dry Run・明細下書き・個別承認。004：資格詳細。005：演習・実力テスト結果。006：資格追加手順・制作プロンプト。007：初期データ。008：統合回帰・検証配備（別承認）。
- 今回のブランチは既存の `feature/imp-ad-003-a` を継続し、既存作業を捨てない。main更新があればAGENTS.mdに従い差分確認。実装・関連試験・自己レビュー後に対象PRを作成。main直接マージ、自動マージ、実機配備、日次制作操作は禁止。
- 本書を受領した実装担当は、承認済み差分・物理定義と実測DDLを `docs/imp-ad-002-rev01.md`（既存設計文書に同等の正本があればそこを更新）に反映し、003-AのPRに含める。`docs/db-schema.md`、配備・復元文書、handoff.md等の関連箇所も必要最小限更新。設計書だけの別PRは不要。次の作業はマージ済み設計正本を参照できるようにする。
- 基準版試験はCodexから2026-12-13に成功報告済み（物理DB5件517 assertions、MySQL両版のゲスト復元、退会、配備、自動配備、作問支援65件/自動登録78件、main CI #318）。新世代の試験は未実施。基準SHAが一致する結果は参考にして不要な再測定を避けるが、変更後の関連試験・回帰・最新CIは必ず実行する。
- 完了報告：変更内容、実測スキーマ、試験別判定/実測時間、作問互換性、残課題、コミット・PR・CI URL/状態、モデル・推論・利用量（取得可能な実測値）。未実施・BLOCKEDを成功扱いしない。

## 8. 残る事業判断（Aの開始条件ではない）

実案件・許可画面・素材の使用権、難易度の5段階評価基準・独自勉強時間の根拠、複数の公式合格率から代表値を選ぶ編集基準、代替画像の具体的な素材、初期データ、実環境配備/公開承認。根拠のない実数値、架空案件、未許諾素材は登録・公開しない。

## 9. 参照資料

- https://github.com/hitosh308/workbooks/blob/04f853ea17b4d1901462cdf9f5036d1c5f1001e5/AGENTS.md
- https://github.com/hitosh308/workbooks/blob/04f853ea17b4d1901462cdf9f5036d1c5f1001e5/docs/dev-020.md （AFF01を含む）
- https://github.com/hitosh308/workbooks/blob/04f853ea17b4d1901462cdf9f5036d1c5f1001e5/docs/aut-003.md
- https://github.com/hitosh308/workbooks/blob/04f853ea17b4d1901462cdf9f5036d1c5f1001e5/docs/aut-012.md
- https://github.com/hitosh308/workbooks/blob/04f853ea17b4d1901462cdf9f5036d1c5f1001e5/docs/aut-015.md
- https://github.com/hitosh308/workbooks/blob/04f853ea17b4d1901462cdf9f5036d1c5f1001e5/docs/deployment.md
- https://github.com/hitosh308/workbooks/blob/04f853ea17b4d1901462cdf9f5036d1c5f1001e5/config/Migrations/20261201000001_CreateCertificationCatalog.php
- https://github.com/hitosh308/workbooks/blob/04f853ea17b4d1901462cdf9f5036d1c5f1001e5/config/Migrations/20261206000006_CreateMaterials.php
- https://github.com/hitosh308/workbooks/blob/04f853ea17b4d1901462cdf9f5036d1c5f1001e5/src/Service/Release/GuestSchema.php
- 正式要件Ver.0.2：https://docs.google.com/spreadsheets/d/1V9pnjayykBA4hInyUaiJ0HyhbX-2KPI2gGViSC1-u3U/edit

## 10. IMP-AD-003-A 実装差分

- 承認原本の取得時点のSHA-256は `fa592f746a0fb295d3c2c41b8e38a7af8d0a50dd6d014fe6bf6feb7e9f629197`（30,021バイト）。第1〜9節はPM確定版を収録する。
- 前進migrationは `20261213000001_ExtendPresentationCatalog`。業務55表523列、`cake_migrations` を含め56表530列、適用済み19件をMySQL 8.0.46と8.4.13で実測した。明細のkindは `PROFILE`、`EXAM_PROFILE`、`OCCURRENCE`、`MATERIAL`。FKの参照動作はMySQLの既定のRESTRICT相当。開催回と版の業務照合、年度集計と明記する条件文の検証、JSON書式の検証は後続の登録処理で実施する。
- 両MySQL版の第19世代メタデータ指紋は `0656b85507eec37ed518d7777aeda7740bb3c371bbf97bd7d54c8f1654285809`、コンパクトダンプDDL指紋は `4ee9ad20fe9084beac8a3eef28a6d3c1c42bdca729f27d6cfdea09b05df2e61e`。列、索引、FK、CHECKの詳細は[実DDL](../config/Migrations/20261213000001_ExtendPresentationCatalog.php)を参照。開発用Seed履歴表がある場合はCakePHPの既知定義を照合して業務指紋を計算する。ゲスト本番の表目録にはSeed履歴表を含めない。
- 教材画像の実体は既存私有画像ルートの `material-images/material-<SHA-256>.<png|jpg|webp>` に保存し、ファイル名のハッシュは画像コードと実体SHA-256から作る。実体のSHA-256はDBに別途保存する。許諾を確認したローカル入力だけを受け付け、既存の8 MiBと画像デコード・寸法の上限を再利用する。書込みは下書きから始まり、差し替えでは別の画像コードと新規ファイルを用いる。停止行も保全対象。公開UIや画像の配信経路は後続で実装する。
- 保全・復元・配備の手順は[配備手順](deployment.md#imp-ad-003-a-資格紹介教材カタログの世代更新)を参照。

## 11. IMP-AD-003-B 実装差分

### 管理操作

- S046の資格詳細から資格紹介情報、S047の試験版詳細から指標、日程、教材・販売先、教材画像を開く。資格紹介と指標は登録済み値と下書きを別に保持する。年度集計の公式合格率は対象回を空欄にして「年度集計」を条件に記録する。別版の指標は同じ資格の登録済み情報を入力欄へ複製し、適用先の確認と複製元のハッシュ照合を経て下書きにできる。
- 開催回は試験版IDと開催回コードで識別する。試験期間は試験版の `valid_from` と `valid_to` がある場合に照合する。申込期間は試験期間より前に始められる。公表値はJSTのまま明細に記録し、共通検証でUTC・精度・排他的終了を算出する。
- 教材はTB40〜42と既存コードで照合する。共用教材の編集と停止前に登録済みの関連資格・試験版を表示する。既存コードを別版で開いてその試験版との関連を下書きにできる。講座・動画の配信元IDや確認情報が不足する候補は公開前の確認事項を表示する。YouTubeは動画IDから正規URLを確定し、販売先を受け付けない。
- TB40・TB42の既存直接保存とTB41の直接追加は終了した。登録済みの紹介、指標、開催回、教材、販売先、教材画像の停止と、明示した教材関連の取り外しは再認証、理由、競合照合、同一トランザクションの監査付きで実行する。停止は公開行の状態を狭める操作で、候補の値を適用しない。停止や関連変更が先行した場合は以前の下書きの基準ハッシュが失効する。DB追加変更は0件。
- 教材画像の受け入れはS047から許諾確認付きの私有アップロードで行う。画像と監査を同じDBトランザクションで保存し、書込み先DBでの読戻しを確認する。同じコード・実体・代替テキスト・許諾根拠の再送は既存IDに収束する。差し替えは別コードの画像を教材の下書きに指定する。公開参照の切替は003-C。登録した画像は管理者認証付きでプレビューし、停止した画像は代替表示にする。異常終了の復旧は[003-Aの手順](deployment.md#教材画像の登録中断からの復旧imp-ad-003-a-rev01)を使う。認証付き登録のコミット結果が不明な場合も実体を保全して同一入力を再送する。管理ルートには既存の排出と本番ゲストの媒体保守ゲートを適用する。ゲスト環境の監査照合は003-Bの操作と対象テーブルの許可済み組合せに対応する。

### 案件設定の切替

`MATERIAL_CAMPAIGNS` のASPコードごとの `hosts` に加え、`placements` の各要素に承認済みの正確な `url`、`material_code`、`screens` を明記する。以下は構造だけを示す架空例。

```json
{
  "example-asp": {
    "hosts": ["seller.invalid"],
    "placements": [
      {"url": "https://seller.invalid/product?ref=example", "material_code": "example-book", "screens": ["S005", "S006"]}
    ]
  }
}
```

- 旧設定の `urls` だけでは掲載を許可しない。切替前にオーナーがASP、URL全文、教材コード、S005/S006/S011/S014の許可面を照合し、承認済みの組合せだけを `placements` に移す。既存の教材・リンク行、ID、表示順、楽天のHTML原本は保持され、確認済みの旧書籍は追加7列がNULLでもこの設定で従来表示できる。
- 下書きの案件照合と表示時の照合は `Materials::approvedScreens()` を共用する。楽天は既存の公式テキストHTMLとhrefが一致する場合に限り、S005/S006の一般公開で表示できる。Basic認証、検証環境、結果画面は除外する。案件設定を削除すると次回の表示で反映する。

### 003-Cへの接続

- `PresentationInput` は値・出典・JST境界・種別固有項目・販売先の共通検証を担う。`PresentationCatalog::plan()` はDBを書き換えず、既存行・対象版・画像・案件・関連範囲から、差分、公開保留、正規化した値、`baseHash` と `planHash` を得る。フォームは再認証後に書込み先で計画を再作成し、プレビュー時の値と照合する。
- 第19世代の明細のkindは `PROFILE`、`EXAM_PROFILE`、`OCCURRENCE`、`MATERIAL`。内部の `draft_payload` は `exam_version_id`（資格紹介は0）、`code`（コードなしはNULL）、`fields`、`offer_input`、`copied_from` を持つ。日程の `fields` は `{date}` または `{at}` を保持し、`plan()` がDB書込み向けUTC列を返す。明細キーは内部kind、試験版ID、必要時に対象コードをコロンで連結する。新規下書きはバッチの受付UUIDと入力ハッシュで再送を照合し、編集は同じ明細の改訂を進める。
- 一括側は外部書式の解析、未知キー・重複JSONキーの拒否、上限、資格／試験版コード解決を行ってから `plan()` を呼ぶ。トランザクション内で `createBatch()` と `insertDraft()` を再利用できる。承認は最新の権限・改訂・基準ハッシュ・出典・教材画像・案件を再照合し、該当行・監査・決定明細をまとめて適用する。取込、取消、OWNERの個別承認、公開面の追加は後続工程。

### 隔離試験と画面キャプチャ

| 管理画面 | PC 1440 px | スマホ 390 px |
|---|---|---|
| S046 資格紹介 | [PC](ui-design/imp-ad-003-b/s046-profile-pc.png) | [スマホ](ui-design/imp-ad-003-b/s046-profile-mobile.png) |
| S047 試験版別の指標 | [PC](ui-design/imp-ad-003-b/s047-metrics-pc.png) | [スマホ](ui-design/imp-ad-003-b/s047-metrics-mobile.png) |
| S047 試験日程 | [PC](ui-design/imp-ad-003-b/s047-schedule-pc.png) | [スマホ](ui-design/imp-ad-003-b/s047-schedule-mobile.png) |
| S047 教材・販売先 | [PC](ui-design/imp-ad-003-b/s047-materials-pc.png) | [スマホ](ui-design/imp-ad-003-b/s047-materials-mobile.png) |
| S047 教材画像 | [PC](ui-design/imp-ad-003-b/s047-images-pc.png) | [スマホ](ui-design/imp-ad-003-b/s047-images-mobile.png) |

- mainの [CI #321](https://github.com/hitosh308/workbooks/actions/runs/49060609732) は指定SHAで成功。隔離MySQL 8.4.13・ChromiumでS046/S047の下書き、版間分離、出典、JST境界、共用範囲、停止、認証・再認証・CSRF・競合・監査、画像の監査失敗時の再送と作問画像の保護、および既存の管理・教材を確認した。管理・ブラウザー回帰ランナーは4分22秒。
- 物理DBは5件・574アサーション。作問支援は67件・4,973アサーションでsupport-1/2の比較値とZIP内の対象ファイルが一致。S046/S047の実操作前後でも既存のauthoring-1書出しのバイト一致を確認した。自動登録は78件・14,027アサーション。通常PHPUnitは530件（環境条件による56件のスキップを含む）・7,877アサーション。PHPStan、PHPCS、差分検査に成功。
- ゲスト公開モードの隔離ランナーは2分54秒。下書き保存と画像登録の後に管理画面・認証付き画像取得が可能であること、未分類の監査対象が拒否されること、保守停止後の画像GET・登録POSTが503になることを確認した。

## 12. IMP-AD-003-C 実装差分

- 基準main b38315d7 の [CI #323](https://github.com/hitosh308/workbooks/actions/runs/49064675279) 成功後に着手。第19世代のDBを使用し、追加migrationは0件。[登録手順・JSON Schema・サンプル](catalog-import.md)
- 管理ナビ「表示情報の一括登録」でJSONをアップロードまたは貼り付け、認証を通過したDry Runでは業務データ・監査・セッションを更新せず差分確認を実行する。登録時は再認証後にUUID・入力ハッシュを照合し、現行の差分・公開条件を再計算する。バッチと全明細、登録監査を同時に保存する。元の受付UUIDと入力ハッシュが一致する再送は登録済みのバッチを返す。
- 教材1件を1明細として登録する。S047で開く基準版は入力の最初の版とし、追加の版対応と販売先を明細の material_group に保存する。他の対応版からも同じ明細を確認できる。003-Bの単体明細は従来の fields・offer_input を読み取って承認できる。掲載済み関連・販売先のうち今回の差分に含めなかった行は維持する。
- OWNERの承認では下書き改訂、基準ハッシュ、影響版、画像とリンク条件を作業中の書込み接続で再照合し、教材、選択版対応、候補販売先、画像公開・参照切替、決定、監査を同一トランザクションで確定する。管理者による取消も再認証し、決定UUIDで照合する。停止後に作成した下書きでも、停止中の対象には別途明示した再公開確認が必要。
- 教材画像は既存書籍の画像表示・画像取得ルートで公開状態・許諾・実体・ハッシュを再照合する。停止・欠損には代替表示を用いる。案件と楽天の表示条件は既存の判定を使用する。資格紹介・試験予定・Udemy・YouTubeを含む新しい公開画面の構成は004／005で実装する。

### 画面キャプチャ

架空の資格・教材を使い、ChromiumでPC 1440 pxとスマホ390 pxの横スクロールが発生しないことを確認した。

| 管理画面 | PC | スマホ |
| --- | --- | --- |
| 一括登録 | [PC](ui-design/imp-ad-003-c/import-pc.png) | [スマホ](ui-design/imp-ad-003-c/import-mobile.png) |
| Dry Run | [PC](ui-design/imp-ad-003-c/dry-run-pc.png) | [スマホ](ui-design/imp-ad-003-c/dry-run-mobile.png) |
| 下書き・登録履歴 | [PC](ui-design/imp-ad-003-c/drafts-pc.png) | [スマホ](ui-design/imp-ad-003-c/drafts-mobile.png) |
| 個別確認・承認 | [PC](ui-design/imp-ad-003-c/approval-pc.png) | [スマホ](ui-design/imp-ad-003-c/approval-mobile.png) |

### 隔離試験

- 開発用の第19世代MySQLで、2書式の正常・異常入力、Dry RunのDB非更新、バッチ一括保存、複数試験版と販売先の補完、旧下書き、個別確定と未確定明細の維持を確認した。
- ADMINの承認拒否、CSRFと再認証、監査、受付・決定の同時再送、旧改訂と二重確定の拒否を確認した。DBの障害を注入し、下書き一括保存と個別承認でバッチ・教材・画像・監査・明細が部分適用されないことを確認した。
- 案件取消、画像停止後の直接取得拒否と代替表示、共用版の維持、旧決定の再送による再公開防止、OWNERの明示再公開を確認した。YouTubeはOWNERが動画公開状態を確認した明細だけを承認し、販売先を登録しない。
- 作問支援（67件・4,973アサーション）ではsupport-1／support-2の対象ファイルと比較ダイジェストの一致を確認した。一括登録・承認・停止の実操作前後でもauthoring-1出力がバイト単位で一致した。S050のJSON／ZIPと自動登録（78件・14,027アサーション）の回帰を確認した。
- 既存のゲスト公開モードランナーとMySQL 8.0.46／8.4.13のバックアップ・専用DB復元ランナーを使用した。第19世代の画像・バッチ・下書き／承認済み明細と、旧世代からの復元・移行を照合した。

## 13. IMP-AD-004 実装差分

S005は管理者が指定した標準公開版、S006はURLで指定した公開版（参照用）の指標・開催回・教材を読む。資格区分は承認済みの資格プロフィールから表示する。指標の公式値と独自推定、合格率の年度・試験回、確認日と公開反映日を表示する。0円と0%を確認済みの値として扱う。無料演習の問題数と実力テストの提供状態は既存判定を使用する。復習・再開は演習カード内、学習状況・出題分野は演習カード内のリンクからたどれる。対応試験版と収録問題数は見出しにまとめ、情報更新日・出典は資格詳細の最下部に置く。[IMP-VER-001](#imp-ver-001-標準試験版による新規演習)

開催回の初期表示はサーバー側で選ぶ。日付のみの試験日は、終了の記録がない定期開催でもJSTの当日中は候補とする。公表値が時刻指定で終了未公表の場合は開始時刻で候補から外す。未来のCBTはほかの公表日程から確認でき、開催条件を満たすと優先順位に入る。REV01では、サーバーが初期判定に使った時刻をHTMLで渡し、ブラウザーで応答受信後の単調時計（`performance.now()`）の経過時間を加える。端末の時計設定に影響されず、申込の排他的境界、JSTの暦日差、時刻指定の残り時間を外部通信なしで更新し、タブ復帰時にも再評価する。公表値と追加の開催回はJavaScript無効時も確認できる。

`Materials::forPlacement()` は版への明示的な関連と公開状態を確認し、案件条件に合う販売先または確認済みのYouTube正規視聴URLを持つ教材を並び順どおりに返す。教材カードと広告リンクを要素に分け、詳細画面では種別ごとに先頭2件と同ページ展開を使う。画像は同一オリジンで配信し、直接取得でも画面・案件・公開状態・権利・実体を照合する。S005の画像URLは標準公開版の変更も追従する。許諾済みの画像が取得できない教材には共通代替画像を使用する。

### 隔離画面キャプチャ

MySQL 8.4.13 と Chromium を使い、資格名・教材・許諾・案件・出典を架空のデータで構成した。

| 画面 | PC 1440px | スマートフォン 390px |
|---|---|---|
| S005 紹介・複数日程・教材3種 | [PC](ui-design/imp-ad-004/s005-populated-pc.png) | [スマホ](ui-design/imp-ad-004/s005-populated-mobile.png) |
| S006 旧公開版 | [PC](ui-design/imp-ad-004/s006-old-pc.png) | [スマホ](ui-design/imp-ad-004/s006-old-mobile.png) |
| S005 紹介情報・教材未登録 | [PC](ui-design/imp-ad-004/s005-unregistered-pc.png) | [スマホ](ui-design/imp-ad-004/s005-unregistered-mobile.png) |
| S005 教材3種を展開 | [PC](ui-design/imp-ad-004/s005-expanded-pc.png) | [スマホ](ui-design/imp-ad-004/s005-expanded-mobile.png) |

### 試験

```sh
bin/codex-dev exec vendor/bin/phpunit tests/TestCase/Service/ExamScheduleTest.php
bin/codex-dev exec env IMP_AD004_DETAILS=1 DEV008_SCREENSHOTS=tmp/imp-ad-004 bash tests/Support/Dev008/run.sh
```

| 条件 | 確認範囲 |
|---|---|
| D01・D02 | 標準版・選択版・旧版の切替、停止プロフィール、0円・0%・0問、未設定版、実力テスト停止、既存の学習操作 |
| D03 | 固定開催の優先順位、終了済み・停止行の除外、複数開催回、随時CBT、日程未発表、JSTの日付・時刻境界、端末時刻の進み・遅れ・表示中の変更、タブ復帰、JavaScript無効 |
| D04・D05 | 各種別0〜3件、先頭の不適格行、複数販売先、案件・URLの不一致、書籍とUdemyの広告、YouTubeの非広告・閲覧時の第三者通信なし、画像の停止・欠損・権利と直接URL |
| D06 | ゲストと会員の演習・復習・進捗、結果画面の広告、楽天公式HTML、同意・撤回・計測障害、canonical・OGP・sitemap・noindex・キャッシュ |

既存の隔離ランナーで、作問支援の比較ダイジェスト（67件・4,973アサーション）と自動登録（78件・14,027アサーション）、S050のJSON／ZIP、S011・S014の教材・計測、通常演習・復習・実力テストを確認した。

### REV02 基盤回帰試験

CI #327のFoundation試験は、旧世代の試験DBで現行の資格詳細を開き、`certification_profiles` がなくHTTP 500となった。旧世代の移行・ロールバック、問題読取、解説承認の検証を先に行い、問題読取・解説承認の試験データ変更を巻き戻してから、同じカタログの初期データで正式マイグレーションを第19世代まで適用する。現行画面の試験では、旧版の提供外案内と実力テストの開始リンクの非表示を確認する。

基盤ランナーはFoundationと残りのDB試験にそれぞれ空の隔離MySQLを割り当て、STEP5媒体・復元にも新しいMySQLを使用する。後続の認証・物理設計試験は引き続き旧世代から開始する。

### IMP-AD-005への引継ぎ

結果閲覧の認可と確定結果の判定後に、セッションに固定された試験版で `Materials::forPlacement()` と教材カードを再利用する。結果用は各種別1件とし、画像URLはその結果面の確認方法を接続する。現行の結果コントローラーは既存の書籍取得経路を利用する。005で採点・解説・学習分析の回帰と、楽天除外・公開停止・分母0の結果条件を確認する。

## 14. IMP-AD-005 実装差分

基準は main `97a46d28785f8b77e96515286d59e18ea021f894`。着手前に [main CI #329](https://github.com/hitosh308/workbooks/actions/runs/49088455180) の全13ジョブ成功を確認した。

S011とS014では、結果の閲覧認可と既存集計の後に教材の表示条件を判定する。セッションに記録された試験版で `Materials::forPlacement()` を呼び、公開状態・版との関連・掲載面・案件承認を満たす候補から、既存の表示順で書籍、Udemy講座、YouTube学習動画を各1件まで選ぶ。教材がある場合は全体成績の直後に共通教材カードを表示する。PCは3列、スマートフォンは1列で、カード内は画像左・情報右とした。

有効な0%は表示対象。S014は提出済みの確定結果を要求し、提出後に全問の公開が停止した場合も教材を非表示とする。確定済み成績は従来どおり提出時の集計を表示する。

結果専用画像URLは所有者、セッションのモードと試験版、結果の表示条件、現時点の選出結果、画像の権利・公開状態・実体を再確認する。画像の欠損や読込失敗には共通代替画像を表示する。書籍とUdemy講座は広告表記と同意後の既存計測を使用する。YouTubeは無料視聴先へのリンクで、結果ページのCSPは同一オリジンの画像・スクリプト・計測フレームを許可する。

### 隔離画面キャプチャ

隔離MySQL 8.4.13とChromiumで架空の資格・問題・教材・案件を使用した。

| 画面 | PC 1440px | スマートフォン 390px |
|---|---|---|
| S011 演習結果・教材3種 | [PC](ui-design/imp-ad-005/s011-materials-pc.png) | [スマホ](ui-design/imp-ad-005/s011-materials-mobile.png) |
| S014 実力テスト結果・教材3種 | [PC](ui-design/imp-ad-005/s014-materials-pc.png) | [スマホ](ui-design/imp-ad-005/s014-materials-mobile.png) |
| S011 演習結果・教材0件 | [PC](ui-design/imp-ad-005/s011-no-materials-pc.png) | [スマホ](ui-design/imp-ad-005/s011-no-materials-mobile.png) |

### 受入結果

隔離ランナーは39.8秒で成功した。

```sh
bin/codex-dev exec env IMP_AD005_RESULTS=1 DEV008_SCREENSHOTS=tmp/imp-ad-005 bash tests/Support/Dev008/run.sh
```

| 条件 | 隔離MySQL・Chromiumでの確認結果 |
|---|---|
| E01 表示位置 | 両画面で成績サマリーの直後に一度だけ表示。S011は次の学習へ、S014は分野別成績・問題別結果・学習導線へ続く。 |
| E02 結果の表示可否 | ゲストと会員の正常完了、有効な0%、未提出、途中終了、資格・版・問題の公開停止による終了、全問除外を確認。提出後の全問停止で教材を非表示にし、確定済みの得点は保持。 |
| E03 教材選出 | 固定された旧版、教材0件、一部種別のみ、3種、各種別に複数候補、先頭不適格候補の除外、販売先2件を確認。書籍は参考書・問題集を一枠に集約。 |
| E04 レイアウト | 1440pxで横3列、390pxで縦1列。両方で画像左・情報右と横スクロールなしを確認。 |
| E05 掲載・画像・認可 | 楽天公式リンクの結果面除外、Udemyの画面別承認と案件取消、YouTubeの非広告・無計測・閲覧時の第三者通信なしを確認。書籍の同意後計測、撤回、計測障害時の外部遷移を確認。ゲスト間・会員間・ゲストと会員間の他者結果と画像を拒否。画像の直接GET・HEAD、候補外、画面不一致、停止・欠損・権利空欄、読込失敗時の代替画像、noindex・private/no-store・CSPを確認。 |

### 回帰試験

- IMP-AD-004の資格詳細・旧版・試験日程・S005/S006の画像配信とキャッシュを既存ランナーで確認（23.0秒）。
- DEV-008の通常演習・採点・解説・再演習・ブックマーク復習・公開停止を、ゲストセッション保存先も分離した作業ディレクトリで確認（1分30.8秒）。
- GAP-002のゲスト・会員実力テスト、採点・提出・解説、提出後の確定スコア、並行処理と障害復旧を確認（49.1秒）。GAP-003の復習、各API、公開停止、操作主体と並行処理の回帰も成功（35.7秒）。
- DEV-014の既存ランナーでDEV-020の教材・SEO・同意と計測障害、会員・管理機能、S050 JSON／ZIPの回帰を確認（4分58.7秒）。
- 作問比較ダイジェストは67件・4,973アサーション、自動登録は78件・14,027アサーション成功。演習サービスとUI要素の関連PHPUnitは32件・92アサーション成功。
- PHPCS、PHPStan、シェル・JavaScriptの構文検査と差分検査に成功。

## 15. IMP-AD-006 制作手順改訂

PR #109〜113統合後の main `7cfa8cbb39c75264434d6a12f8674054f06c2805` を基準とし、[main CI #331](https://github.com/hitosh308/workbooks/actions/runs/49091483994) の成功確認後に着手した。

- 新規資格では既存手順で正式な資格・試験版を登録してから、既存資格では対象版を照合してから、資格紹介・試験版別指標・日程・教材をWorkでまとめて調査する。共通プロンプトは [制作手順](catalog-production.md#work用共通プロンプト) に収録する。公式出典と適用条件、年度集計、推定基準案、教材の版・同一性、公開保留、更新時の確認方法も同文書を正本とする。
- 登録は003-Cの2書式、JSON Schemaと既存サンプル、管理画面Dry Run・下書き、S046／S047での補完とOWNER個別承認を使用する。Workは調査・ファイル制作と検証を担当する。アプリケーションおよびDBの契約は変更しない。[一括登録仕様](catalog-import.md)
- PRM-001・PRM-002で確認済みの公式資料と正式コードを活用する。表示情報・教材の欠損は問題制作の停止条件としない。日次50問、固定制作スキル、support-1／support-2、comparison_digest、S050、AUT-015の制作設定・配分・登録契約を維持する。
- 007は採用対象の正式資格・試験版、基準コミット、対象環境、保存先を確定し、調査・検証済み成果物から下書き登録へ進む。独自推定基準と個別の公開・素材許諾・案件はオーナーの判断事項とする。[007への実行引継ぎ](catalog-production.md#imp-ad-007への実行引継ぎ)
- 確定済み2スキーマと対応サンプルをDraft 2020-12および既存取込パーサーで照合した。サンプルの年度集計・JST境界・教材の版関連、指標の省略と明示解除、不正入力の拒否を確認した。差分の対象は文書4件。実データによるWork実行と管理画面受入は007へ引き継ぐ。

## 16. IMP-AD-009 教材公開と広告掲載条件の分離

基準は main `2e8c43ab64eeff4136d2c885955b0cf0d65d24b3`。DBは第19世代の既存列を使う。

- `PresentationCatalog::plan()` は教材の必須項目・画像・関連する試験版を照合し、販売先ゼロの書籍・Udemyを承認できる。同じ明細に追加・変更する販売先には、既存の案件承認・確認日・再認証・競合照合・監査を適用する。S047と一括登録のDry Run・個別承認は教材の差分と広告掲載状況を表示する。発売前の教材の公開時期はOWNERが判断する。[登録手順](catalog-import.md)
- `MaterialCanonicalUrl` は管理入力と表示条件で共用する。書籍はHTTPSの直接の商品ページを使用し、必要な場合は商品識別子のクエリーを1つ許可する。Udemyは `/course/<slug>/` の正規講座URLを使用する。ASP・短縮ホスト、追跡・転送用のパスやクエリー、既知の案件URL、停止済みを含む登録済み広告URLを除外する。ページの内容と直接遷移先は制作・承認時に確認する。[制作手順](catalog-production.md#教材の調査基準)
- `Materials::forPlacement()` は公開状態、版との関連、掲載面、販売先の案件条件を再照合する。その面の広告を従来の順序と計測で表示し、広告が0件なら正規URLで表示する。正規URLによる表示にはリンクの広告表記・`sponsored`・`affiliate_click` を付けない。正規URLのない旧教材に有効な広告販売先がある場合は広告リンクを表示する。両方が無効なら教材を表示しない。
- S005／S006の教材カードの上限・展開と、S011／S014の種別ごとの上限・順序・結果の公開条件を維持する。直接画像取得は同じ掲載判定を用い、結果画像では所有者・モード・試験版・現時点の選出結果も再確認する。許諾、公開状態、実体チェックおよび代替画像を維持する。
- 検証環境の `MATERIAL_CAMPAIGNS` は空固定。楽天の公式テキスト原本は一般公開のS005／S006のみの広告掲載を維持し、検証・Basic認証・結果画面では除外する。YouTubeの公開と無料リンクは従来仕様を適用する。

### 隔離画面キャプチャ

MySQL 8.4.13とChromiumで架空の資格・教材・広告設定を使用した。

| 画面 | PC 1440px | スマートフォン 390px |
| --- | --- | --- |
| S005 資格詳細・正規リンク | [PC](ui-design/imp-ad-009/s005-canonical-pc.png) | [スマホ](ui-design/imp-ad-009/s005-canonical-mobile.png) |
| S011 演習結果・正規リンク | [PC](ui-design/imp-ad-009/s011-canonical-pc.png) | [スマホ](ui-design/imp-ad-009/s011-canonical-mobile.png) |
| S014 実力テスト結果・書籍広告とUdemy正規リンク | [PC](ui-design/imp-ad-009/s014-materials-pc.png) | [スマホ](ui-design/imp-ad-009/s014-materials-mobile.png) |

### 隔離受入

- `DEV014_SETTINGS=1` の既存ランナーで、広告設定が空の場合の一括Dry Runと既存形式の下書きの個別承認、未承認の販売先を含む明細の保留、既知の広告URLの入力拒否を確認する。同じランナーはS050、楽天、作問支援・比較ダイジェストと自動登録の回帰を実行する。
- `IMP_AD004_DETAILS=1` および `IMP_AD005_RESULTS=1` の既存ランナーで、資格詳細・結果・画像の直接取得、正規リンクへの遷移、案件取消および掲載面不一致、解析同意後の広告計測と正規リンクの無計測、旧教材・YouTube・結果の認可を確認する。
- 検証環境の設定ローダーを一時ディレクトリで分離して実行し、`MATERIAL_CAMPAIGNS` 未指定時は空になり、私有設定ファイルと継承環境変数での非空指定が拒否されることを確認した。
- 実機の既存9件は、配備が別途承認された後にOWNERが確認する。既存バッチを開き、教材の必須項目・対象版・実ページ・発売情報を確認し、公開する明細を個別に承認する。

## IMP-VER-001 標準試験版による新規演習

- 通常の新規演習と復習は管理者が同資格に指定した公開版に統一する。ホーム・一覧・検索・カテゴリ・S005・実力テスト・S005教材も同じIDを参照する。改定日・版の追加公開・問題数の変化で指定を変えない。未設定・非公開は準備中、公開版が0問なら版名と0問を表示して新規開始を止める。非公開版の名前・指標・教材を表示しない。
- 設定画面で確認した版は開始フォームの署名対象。通常復習の印も署名対象に含め、出題数確認へ引き継ぐ。開始済みの操作を既存の冪等性判定で処理し、通常の新規開始は保存前に資格行を共有ロックして標準版を再確認する。管理変更も資格行からロックする。版が一致しない場合は409と資格詳細への案内を返す。
- S006は版別の参照用URL。旧版の明示URL、結果・統計・履歴からの復習、再開、所有セッションを指定した再演習、全ブックマークの参照と解除を維持する。既存のJSON API・S017・管理・自動制作の契約を継承する。
- リリース前にS049の資格・試験版と標準版表示を確認する。未設定の公開資格はS005で準備中となることを確認し、即時提供が必要な資格は管理者が公開済みの対象版を指定する。指定版のS005で件数、実力テスト可否、教材を確認する。旧版の参照・継続が必要な場合は標準版切替と公開停止を別々に判断する。この確認は配備承認後の担当者作業とする。
- 受入は既存の隔離MySQL・Chromiumランナーを使用する。`IMP_AD004_DETAILS=1` でS005/S006・PC1440px/スマートフォン390px・出典のDOM順・教材と画像、`DEV012_REVIEW=1` でゲスト・会員の切替前フォーム・共有ロック・署名・不足確認・再送・明示旧版を確認する。標準版を変更しない新版登録・公開の回帰には `AUT005_REGISTRATION=1` と `AUT006_PUBLICATION=1` を使う。通常演習、実力テスト、操作文脈、統計、教材結果は既存の関連ランナーで確認する。
