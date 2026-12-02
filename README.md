# 資格試験問題集 Webサービス

日本国内の資格試験向けの問題集サービス。全学習機能を無料で提供し、教材等のアフィリエイトで運営する。アプリケーションはCakePHP 5のSSRを採用し、UIはBootstrapでレスポンシブ対応する方針。

## 開発環境

- PHP 8.4、Composer 2、MySQL 8.4。バージョンは既存のCodexクラウド環境・Composerロック・MySQL検証環境に合わせている。
- PHP拡張は `curl`、`intl`、`mbstring`、`dom`、`simplexml`、`xml`、`xmlwriter`、`pdo_sqlite` を有効にする。MySQLを使う場合は `pdo_mysql`、PoCのプロセス試験には `pcntl` と `posix` も有効にする。
- Codexクラウドでは環境にセットアップ済みのPHP・Composerを使用する。隔離MySQL試験にはDockerも使用する。

既存リポジトリのルートで以下を実行する。既にある `config/app_local.php` と `config/.env` はその環境の設定を確認してから使用する。

```bash
composer install --no-interaction
test -f config/.env || cp config/.env.example config/.env
source config/.env
bin/cake server -H localhost -p 8765
```

ブラウザで <http://localhost:8765> を開く。Composerの初回セットアップで生成される `config/app_local.php` に加え、シェルから読み込んだ環境変数でローカル設定を指定できる。検証用DB接続が必要な場合は専用アカウント付きの `DATABASE_URL` を設定する。

## 環境設定

| 環境 | 設定 |
| --- | --- |
| 開発 | `APP_ENV=development`。必要に応じて `DEBUG=true`、開発専用のDBとソルトを使用する。 |
| テスト | PHPUnitでは `config/app_local.php` を読み込まず、CakePHPの `default` を `test` にエイリアスする。接続先はプロセスごとのインメモリSQLiteで固定。MySQLのPoCは専用の使い捨てコンテナを使用する。 |
| 検証 | 本番から分離したホストとDBにダミーデータを用意する。PoCの有効化条件と再現手順は [PoC検証記録](docs/poc-results.md) を参照する。 |
| 本番 | `APP_ENV=production`、`DEBUG=false`、正規のHTTPS `APP_FULL_BASE_URL` を設定し、PoCフラグはすべて無効にする。DB接続情報や `SECURITY_SALT` は実行環境から供給する。 |

`config/app.php` を共通設定に使い、環境差分は環境変数またはGit管理外の `config/app_local.php` で指定する。`config/.env` もGit管理外とし、設定例にはダミー値のみを記載する。内部日時はUTC、画面表示はJSTとする。

## チェックとCI

| コマンド | 実行内容 |
| --- | --- |
| `composer test -- --display-skipped` | PHPUnitの単体・統合テスト。別途MySQL環境が必要なケースはスキップ理由を表示する。 |
| `composer cs-check` | 既存CakePHP規約で `src/` と `tests/` をチェックする。 |
| `composer cs-fix` | 自動修正。対象を限定する場合は `composer cs-fix -- <対象ファイル>` を使う。 |
| `composer analyse` | `src/` を既存のPHPStanレベル8で解析する。 |
| `composer check` | 規約、静的解析、PHPUnitを順に実行し、最初の失敗で終了する。 |

Pull Requestと `main` へのpushでCIが起動し、Composer設定の検証とロック済み依存のインストール後に各チェックを実行する。DBが必要なPoCは次の手順を別ステップで実行する。

```bash
bash tests/Support/Poc03/run-mysql.sh
bash tests/Support/Poc04/run.sh tests/TestCase/Poc04 --fail-on-skipped
bash tests/Support/Poc07/run-mysql.sh --fail-on-skipped
```

Googleへの実接続や外部保管・キャッシュとの統合確認はCIの判定範囲外。POC-01・07の外部接続項目はBLOCKEDとしてCIサマリーと [PoC検証記録](docs/poc-results.md) に表示する。

## 資格カタログ（DEV-006）

起動前に開発用 MySQL 8.4 に `bin/cake migrations migrate` を適用する。設定済みの接続名を使う場合は `-c <接続名>` を指定する。

| 画面 | GET URL |
| --- | --- |
| S001 トップ | `/` |
| S002 資格一覧 | `/certifications` |
| S003 カテゴリ一覧 | `/categories/{code}` |
| S004 資格検索 | `/certifications/search?q=...&category=...&page=...` |
| S005 資格詳細 | `/certifications/{code}` |
| S006 試験版詳細 | `/certifications/{code}/{version}` |

- `SearchText::normalize()` で英数字の全半角・英字大小・空白を統一する。別名登録とSeedに再利用できる。正式名は元の表記を保持し、検索時にMySQLで同じ変換を行う。
- トークンごとに正式名と登録別名を部分一致で照合し、全トークンの一致を要求する。別名テーブルは略称・別名・検索用語を共通の行として扱う。順位は正式名完全一致、登録別名完全一致、いずれかの前方一致、部分一致の順を採用し、同順位は資格名・コード順。
- 一覧は20件単位。カテゴリ絞り込みは子孫を含む所属のサブクエリを使い、所属・別名・試験版・公開問題数はページごとにまとめて取得する。部分一致と正規化式を使う検索はB-treeによる一致範囲の絞り込みが効かないため、本番相当件数での応答時間はデータ投入後に計測する。
- 資格の件数は標準公開版を使う。未設定時は選べる公開版を個別件数付きで案内する。カテゴリ・試験版は品質確認が済むまで `noindex` とする。
- 実MySQLでの再現には `bash tests/Support/Dev004/run-mysql.sh` を実行する。DEV-004マイグレーションとSeedに加え、DEV-006マイグレーションの往復、架空資格Seed、SSRの検索・公開状態・ページングを検証する。
- DEV-007は `PublicQuestions::forVersions()` で新規出題候補を取得できる。クイック演習は選択した試験版の全分野からランダム5問を基本とする。開始処理を接続する際は、その時点の候補件数・停止状態を再検証する。

## Gitと正式資料

`main` を安定ブランチとし、タスク単位で `feature/*` または `fix/*` からPRを作る。直接マージは禁止。PRには変更内容、テスト結果、未解決事項を記載し、本番公開にはオーナー承認を得る。

要件定義Ver.0.2を最優先とする。正式な要件・設計資料の管理先は [プロジェクトのGoogle Drive](https://drive.google.com/drive/folders/12mTDIODXDgWNdwDW9m4eWg-3dlGDWphW)。

## 共通UI（DEV-005）

開発機のリポジトリルートで起動する。PHPセッションは書き込み可能なローカルディレクトリを使用する。

```bash
mkdir -p tmp/sessions
APP_ENV=development UI_PREVIEW_ENABLED=1 DEBUG=false \
  php -d session.save_path="$PWD/tmp/sessions" -S 127.0.0.1:8765 -t webroot
```
<http://127.0.0.1:8765/_dev/ui/components> を開く。`standard`、`exercise`、`admin` で各レイアウト、
`/_dev/ui/404` などで実際のHTTPエラー応答を確認できる。DB・Google認証は不要。

PlaywrightとChromiumがある環境では、起動後に `python tests/Support/Dev005/browser.py --screenshots /tmp/dev005-screenshots` で画面を検証できる。

- レイアウトは `default`、`exercise`、`admin`、`error`。共通部品は `templates/element/ui/`、入力は `UiHelper` と `FormHelper` を使用する。暫定名は `App.serviceName` で設定できる。
- 利用者・管理ナビにURLを渡すのは接続済み機能のみ。管理ルートの公開時には別途サーバー側の認証・認可を適用する。確認ダイアログの操作先はPOST用ルートを渡し、サーバー側でも操作を検証する。
- 問題表示には問題文・表示用の選択肢IDとラベルだけを渡す。解説の `confirmed` はサーバーで確定した状態から設定する。正答率の分母が0なら `percent => null`。教材は利用者標準レイアウトの S005・S006・S011・S014 に限定する。
- Bootstrap CSS 5.3.8（MIT）を `webroot/vendor/bootstrap-5.3.8/` に固定して自サイトから配信する。ソースマップの参照行を除いた [配布CSS](https://cdn.jsdelivr.net/npm/bootstrap@5.3.8/dist/css/bootstrap.min.css) と [ライセンス](https://github.com/twbs/bootstrap/blob/v5.3.8/LICENSE) を同梱する。

### DEV-008 ゲスト演習

- 架空の検証データと実 MySQL、CakePHP Session、Chromium で一連の演習を再現するには、PHP の `pdo_mysql`、Docker、Playwright の Python パッケージ、Chromium を用意し、`bash tests/Support/Dev008/run.sh` を実行する。`DEV008_CHROMIUM` でブラウザ実行ファイル、`DEV008_SCREENSHOTS` で画面キャプチャ先を指定できる。キャプチャ先の既定値は `tmp/dev008-screenshots`。
- ゲスト学習データの保存先は `tmp/sessions/guest-practice`。運用構成には、全 PHP ワーカーから同じ `flock` と同一ディレクトリ内の原子的な上書きが有効な非公開ファイル領域が必要。検証結果と GATE-B の残課題は [DEV-008 検証記録](docs/dev-008-verification.md) を参照。

### REV-02の検証

正式DriveのOpenAPI Ver.0.4を展開し、既存の隔離MySQL・実Session・Chromiumのハーネスにファイルを渡す。追加のPython依存は `jsonschema[format]` と `PyYAML`。契約検証には日時とURIのformatを有効にする。

```sh
REV02_OPENAPI=/path/to/openapi.yaml bash tests/Support/Dev008/run.sh
```

S010のキャプチャと実HTTP応答例の保存先は既定で `tmp/rev02-screenshots`。既存のDEV-008回帰試験は変数を付けずに実行する。[REV-02実装記録](docs/rev-02.md)

会員経路の隔離試験は `REV02_MEMBER=1` も指定する。実際のGoogleログインを有効にする設定と、発効済みのポリシー版の前提は [REV-02実装記録](docs/rev-02.md) を参照。
