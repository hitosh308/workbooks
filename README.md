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

## Gitと正式資料

`main` を安定ブランチとし、タスク単位で `feature/*` または `fix/*` からPRを作る。直接マージは禁止。PRには変更内容、テスト結果、未解決事項を記載し、本番公開にはオーナー承認を得る。

要件定義Ver.0.2を最優先とする。正式な要件・設計資料の管理先は [プロジェクトのGoogle Drive](https://drive.google.com/drive/folders/12mTDIODXDgWNdwDW9m4eWg-3dlGDWphW)。
