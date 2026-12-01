# REV-02 通常演習の根拠資料・問題検証日・関連媒体

承認日 2026-12-01。開始時ブランチは `work`、開始コミットは `b6cc80f569e910e1efab6d02fd5ec46493397d61`。作業開始時に未コミット変更はなく、`git ls-remote` で `origin/main` の先端と一致することを確認した。実装ブランチは `fix/rev-02-explanation-metadata`。

## 調査と設計判断

- 受入条件AC01-009・011〜019、AC04-009〜011・016〜017、DB設計のTB10・15・17〜21とR02・03・05・06、画面・API設計のS009・S010・API03・API04、OpenAPIの `Item`・`Answer`・`Explanation`・`Source`・`Error`、コンテンツスキーマの `source_use`・媒体定義・独立レビューの定義を正式原本で確認した。[要件定義 Ver.0.2](https://docs.google.com/spreadsheets/d/1V9pnjayykBA4hInyUaiJ0HyhbX-2KPI2gGViSC1-u3U/edit) · [DB設計](https://drive.google.com/file/d/1wOqsPWlHV3zj5_8zH6_O9-b-aCGkWnDx/view) · [画面・API設計](https://drive.google.com/file/d/16y2RDFL7fRUDLiNG6UYxRx7FxJMzTAwN/view) · [OpenAPI](https://drive.google.com/file/d/1ny_kkvHbtGFEiOEx3jNv0jy3hmou_5UN/view) · [コンテンツスキーマ](https://drive.google.com/file/d/1cOsJCkTKpx0RvoDl7be1AvoeCEKgMOsG/view)
- DEV-007の `QuestionReader` は収録適合性確認日を解説の検証日に流用していた。DEV-008の `GuestStore` はCakePHP Sessionに所有者、試験版・収録・問題版、選択順、確定回答、操作ID、リビジョンを保持する。通常更新後も `SUPERSEDED` の固定収録を取得し、重大誤り・権利停止等は `PublicQuestions` の公開判定で優先する。通常演習の正式な会員認証、学習DB・会員回答保存ハンドラは現行ブランチに存在せず、PoCの会員用テーブルと処理は隔離されている。
- TB10にnullableな採用レビューIDを追加した。TB15・17〜20は設計済みの物理依存表として今回作成した。設計値は46表・404列。採用レビューの `reviewed_at` はUTC `DATETIME(6)`。 `import_batch_id` と `resolved_by` のFKは、物理DBに参照先TB43・TB35が追加される工程で整備する。
- `ExplanationService::publish()` は、公開承認フローが認可済みの採用レビューID、適用ルール版、必須コード一覧を渡すサービス境界。問題版をロックし、所属・ハッシュ・`INDEPENDENT_AI`・検証結果・必須項目・根拠を同一トランザクションで照合して、採用IDと公開状態を保存する。公開済み問題版は再採用対象外。レビュー定義の `check_code` は自由識別子のため、正式な必須コード一覧は承認フロー側のルールで管理する。読取時は採用ID、版・ハッシュ・レビュー種別、記録済みの全項目を再照合する。WARNは解消・承認理由、担当者、日時の記録を、N/Aは `resolution` の理由を要求する。取込、承認主体の認証、監査イベント、必須項目のルール登録は後続。採用レビューとその検証項目の変更権限は承認・監査経路に限定する。
- API03は保存済みの現在位置を読取専用で取得し、未回答なら `explanation: null`。API04はバリデーション後・採点前に品質情報を照合し、MySQLの公開判定行の共有ロックと既存のSession排他・原子的保存を維持する。Session保存の成功とトランザクションの終了後に確定済み回答から応答を構築する。再送には保存済みの正誤・選択を用いる。個別の停止は `CONTENT_SUSPENDED`、品質情報不足は `SERVICE_UNAVAILABLE`。S010は保存済み解説の提供不能時に503と再読込導線を表示する。履歴の無効化は既存の正式停止経路に限定する。
- 公開候補、出題枠を確保する際の再照合、資格・試験版・分野の件数に同じ品質条件を使う。根拠には版別の `ANSWER` または `EXPLANATION` を1件以上要求し、`SCOPE` も関連資料として表示できる。リンク切れは登録情報の欠損と別に扱い、回答時のURL疎通チェックは行わない。HTTPSの安全なURLを `target="_blank"` と `rel="noopener noreferrer"` で開く。
- Markdownの既存 `![alt](media:code)` を共通パーサーで解析する。問題文・選択肢にある画像をS009で、全体・選択肢解説にある画像と許可された動画をS010で解決する。配信ごとに所有者、現在位置、固定版、公開状態、回答フェーズ、該当フィールド内の参照、版別関連、媒体公開状態、権利メモを照合する。静的配信から隔離するため、画像はWebルート外の `QUESTION_MEDIA_ROOT` （既定 `storage/question-media`）に、`images/` 配下のPNG・JPEG・WebPとして配置する。配信時にパス・MIME・記録済みSHA-256を照合する。動画は `QUESTION_YOUTUBE_ENABLED=1` かつ許可済みYouTube IDの場合のみ表示し、ボタン操作時に認可ルートから `youtube-nocookie.com` に遷移する。
- OpenAPI Ver.0.4は既存の `body`・`explanation` 文字列に含まれる参照を保持する。UI用の認可ルートは `/practice/{id}/media/{position}/{code}`。媒体の列挙フィールドや試験版名はAPIに追加していない。独立クライアントの媒体表示を正式対応する際は、承認後に、認可済みの媒体参照を解決する操作・ステータス・動画読み込み条件を契約に追記する案を推奨する。

## データ棚卸しと本番適用手順

- 棚卸しSQLは [rev-02-inventory.sql](rev-02-inventory.sql)。隔離開発DBでDDL適用後、架空メタデータシード前に問題版単位で実行する。生データの根拠、レビュー、承認監査、学習履歴はこの作業環境で取得できる対象がなかったため、実データの件数は未調査。開発用のシードは架空テストデータだけを対象とする。
- 適用計画ではまず検証環境への復元、`migrations status`、対応するスキーマ・承認監査・履歴の確認を行う。承認を得た本番作業者はバックアップと復元検証を行い、対象接続へマイグレーションを適用し、読取専用で棚卸しを再実行する。SQLの媒体検出は参照候補の抽出用。該当フィールドをMarkdownパーサーで確認して、版との関連、ファイル・ハッシュ、権利を照合する。採用可能性は適用当時の必須コード、WARN処理、N/A理由、監査原本、学習履歴の参照件数と突合する。
- 補完は承認当時の監査記録で採用レビューIDを一意に証明できる版に限る。1版ずつ問題版と該当レビューをロックし、同じゲートを検証して、採用IDが未設定の場合にのみ設定する。既設定の同じIDはそのまま扱い、別IDとの衝突は手動確認へ回す。出典や内容の意味を変える修復には新版・再検証・再承認を使用する。既存の回答・正誤は保持する。本番へのマイグレーション、データ補完、デプロイは実施していない。
- 検証環境では `bin/cake migrations migrate -c <検証接続名>` と `bin/cake migrations status -c <検証接続名>` を使用する。マイグレーションは新規依存表を再検出して作成済みのDDLを再発行しない。隔離試験ではロールバック・再適用を確認する。データ投入後のdownは新規表を消去するため、運用DBの復旧にはバックアップを用いた復元計画が必要。

## 検証手順

- `composer check`、`bash tests/Support/Dev004/run-mysql.sh`、`bash tests/Support/Dev008/run.sh`、`REV02_OPENAPI=/path/to/openapi.yaml bash tests/Support/Dev008/run.sh` を実行する。ComposerとPHPの接続先は検証用。E2EにはMySQL 8.4、PHPの `pdo_mysql`、Chromium、Playwright、PyYAML、`jsonschema[format]` が必要。OpenAPI原本のSHA-256は `0a5de197d4fb0aef03cb8fd07e0a753439fa432e7320c948cc17b63f9da8b11e`。
- 既存の会員関連PoCの回帰は `tests/Support/Poc03/run-mysql.sh`、`tests/Support/Poc04/run.sh tests/TestCase/Poc04`、`tests/Support/Poc07/run-mysql.sh` で確認する。実力テストの仮回答・確定、会員の履歴移行・退会等のPoCを対象とする。通常演習の正式会員接続、復習、コンテンツ取込・承認UIの全経路は未実装。

## 検証結果

開始時のPHPUnitは182件中130成功、失敗0、52スキップ、1,291アサーション。現行の `composer check` はPHPCS・PHPStanレベル8を通過し、PHPUnit 183件中131成功、失敗0、52スキップ、1,292アサーションだった。通常スイートから除外されるMySQLの条件付きテストは、下記の隔離コマンドでも実行した。

| 実行対象 | 成功 | 失敗 | アサーション・検証範囲 |
| --- | ---: | ---: | --- |
| DEV-004/006＋REV-02 Foundation | 1 | 0 | 174。実MySQL 8.4.13でDDLの適用・再適用・ロールバック、RESTRICT、公開・品質ゲート |
| POC-03 | 24 | 0 | 186。隔離MySQLで会員への履歴移行と競合 |
| POC-04 | 22 | 0 | 191。隔離MySQLで会員用PoCの保存・競合・停止・提出・集計 |
| POC-07 | 24 | 0 | 591。隔離MySQLで退会・復旧・並行更新 |
| DEV-008回帰ブラウザー | 13グループ | 0 | 実MySQL、CakePHP Session、Chromium。通常演習、3形式、選択肢順、再開、終了・集計、公開停止、ファイル保存失敗、出題数、クイック、個別問題、並行更新 |

棚卸しでは、物理業務スキーマが18表・162列（CakePHP管理表を除く）であることを確認した。メタデータシード前は架空問題11版すべてが、根拠未関連、独立レビューなし、採用不明。媒体参照は0版。問題版の状態は公開10・下書き1。そのうち問題自体の状態は公開9・停止1・下書き1。監査記録による自動補完は0件で、架空フィクスチャとして7版にテスト用メタデータを投入した。ゲストの保存履歴は隔離試験のSessionにあり、実データの件数は確認対象外。

表中の「HTTP」は `tests/Support/Dev008/rev02.py`、「回帰E2E」は同ディレクトリの `browser.py`、「Foundation」は `tests/TestCase/Database/FoundationTest.php`。HTTP・回帰E2Eは実MySQL 8.4.13、PHP 8.4.28、実CakePHP Session、Chromium。動画外部サービスの再生は対象外で、ブラウザーからの要求と認可先を検証した。

| 受入条件 | テスト内容 | 判定 | 環境・証跡 | 残課題 |
| --- | --- | --- | --- | --- |
| REV02-AC01 | 正解・不正解。API04とS010の版・採点・解説・根拠・検証日・媒体 | PASS | HTTP、S010キャプチャ、API04応答例 | 会員はAC11 |
| REV02-AC02 | API03とAPI04の一致、S010再読込、中断・再開・ブラウザー再起動 | PASS | HTTP、回帰E2E A/B | 会員はAC11 |
| REV02-AC03 | Ver.2公開後のVer.1回答・再取得。旧収録SUPERSEDED・新版の別根拠、別日時、別画像 | PASS | HTTP、回帰E2E | 会員はAC11 |
| REV02-AC04 | 正式OpenAPIで成功・エラー、日時のnull・欠落・不正日付、未定義キーを検査 | PASS | HTTP。JSON Schema 2020-12、RFC 3339のformat検証あり | 会員の応答はAC11 |
| REV02-AC05 | API/SSR/直接S010/直接媒体の回答確定前遮断 | PASS | HTTP、回帰E2E | 会員はAC11 |
| REV02-AC06 | 保存失敗、排他、再試行 | ゲスト PASS／会員 未実施 | 回帰E2Eの実ファイル書込失敗とChromium 2タブ競合 | 正式会員DBの保存失敗・コミット失敗 |
| REV02-AC07 | 別版、ハッシュ不一致、種別、必須欠落、FAIL、未検証、保留WARN、理由なしN/Aを拒否 | PASS | Foundationの実MySQL | 正式な承認フロー側のルール定義・取込 |
| REV02-AC08 | 適合性確認日が異なる試験版でも同じ問題検証日 | PASS | HTTP。実DBの別収録とJST表示 | — |
| REV02-AC09 | 根拠/レビュー/採用記録不足、ハッシュ不一致。候補除外、保留、履歴保持、修復 | PASS | HTTP、実Sessionのスナップショット | 実データの棚卸しと承認記録の確認 |
| REV02-AC10 | 正式停止が品質不足・旧版継続より優先。権利停止媒体の遮断 | PASS | HTTP、回帰E2EのMySQL停止先行競合 | 会員はAC11 |
| REV02-AC11 | ゲストの保存・再取得・旧版・失敗、他のゲストからの取得・回答・媒体遮断 | ゲスト PASS／会員 未実施 | HTTP、回帰E2E。学習用テーブルなし | 正式会員の対応と他会員アクセス制御 |
| REV02-AC12 | 3箇所の画像、動画要求の遅延、別版・停止・未許可媒体、危険な入力の拒否 | PASS | HTTP、S010キャプチャ、QuestionMarkdownTest | 外部動画実再生、外部APIクライアント向け契約 |
| REV02-AC13 | 同一ID・異内容拒否、保存後応答エラーからの再取得・再送 | PASS | HTTP、回帰E2E。失敗箇所はテスト用障害注入。DB・Session保存は実物 | 会員はAC06/11 |
| REV02-AC14 | 後日レビュー追加後の採用ID・日時固定 | PASS | HTTPの実MySQLとAPI03 | — |

## 正式資料への反映と残課題

DB設計Ver.0.4の概要、TB10、カラム定義、整合性制約に採用レビューを追記し、画面・API設計Ver.0.4のS009・S010・API03・API04に取得・表示・エラーの条件を反映した。Driveの元ファイルIDを保持し、更新後の再取得でファイルを照合した。OpenAPI Ver.0.4とコンテンツスキーマの契約は維持した。[DB設計](https://drive.google.com/file/d/1wOqsPWlHV3zj5_8zH6_O9-b-aCGkWnDx/view) · [画面・API設計](https://drive.google.com/file/d/16y2RDFL7fRUDLiNG6UYxRx7FxJMzTAwN/view)

REV-02全体の完了条件には、正式な会員経路でのAC06・AC11の確認、適用対象データの正本と承認監査の特定、後続の公開承認フローへの接続が残る。オーナー判断が必要な点は、採用記録を復元できない公開版の新版化・再承認と、独立APIクライアント向けの媒体取得契約を追加するかどうか。

変更ファイルは開始コミットからの `git diff --name-only b6cc80f..HEAD` で確認できる。
