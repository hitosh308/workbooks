# 資格試験問題集 Webサービス

日本国内の資格試験向けの問題集サービス。全学習機能を無料で提供し、教材等のアフィリエイトで運営する。アプリケーションはCakePHP 5のSSRを採用し、UIはBootstrapでレスポンシブ対応する方針。

## 開発環境

- PHP 8.4、Composer 2、MySQL 8.4。バージョンは既存のCodexクラウド環境・Composerロック・MySQL検証環境に合わせている。
- PHP拡張は `curl`、`intl`、`mbstring`、`dom`、`simplexml`、`xml`、`xmlwriter`、`pdo_sqlite` を有効にする。MySQLを使う場合は `pdo_mysql`、PoCのプロセス試験には `pcntl` と `posix` も有効にする。

既存リポジトリのルートで以下を実行する。既にある `config/app_local.php` と `config/.env` はその環境の設定を確認してから使用する。

```bash
composer install --no-interaction
test -f config/.env || cp config/.env.example config/.env
source config/.env
bin/cake server -H localhost -p 8765
```

ブラウザで <http://localhost:8765> を開く。Composerの初回セットアップで生成される `config/app_local.php` に加え、シェルから読み込んだ環境変数でローカル設定を指定できる。検証用DB接続が必要な場合は専用アカウント付きの `DATABASE_URL` を設定する。

### Codex Cloud

公開済みの `hitosh308/workbooks` 開発環境を選び、リポジトリ直下で `bin/codex-dev check` を実行する。初回準備または依存関係を変更した場合は `bin/codex-dev setup` を実行する。`check` は依存を追加せず、ロックと導入済みパッケージの一致、空き容量、Chromiumの起動、PDOでの実MySQL接続を検査する。ソケット作成やChromium起動が権限で拒否された場合は、ローカル通信を許可した実行設定を確認する。

- `setup` は PHP 8.4 とCI指定拡張、Composer 2、ロック済み依存、MySQL 8.4.13、CIと同じPythonパッケージを準備する。Cloudの既存Python・Chromium・日本語フォントを再利用する。既存の互換ブラウザは `DEV008_CHROMIUM` で指定できる。
- 再利用先は既定で `/workspace/.workbooks-opt001`。変更時は `WORKBOOKS_RUNTIME` に固定の絶対パスを指定する。MySQLは公式イメージから照合したサーバーを使用し、実行ごとに専用DB、ランダムな認証情報、Unixソケットで起動する。TCPとX Protocolは無効で、終了時にDBと設定を破棄する。
- 専用の開発チェックアウトと架空データを使い、本番の `app_local.php`、`.env`、資格情報を持ち込まない。`setup` はローカル設定が未作成の場合だけ設定例をコピーする。ブラウザランナーは試験ごとにsaltを生成する。

環境を作成・更新するオーナーは **Settings → Codex Cloud → Environments** で対象リポジトリの環境を開く。**Install script** には `cd /workspace/workbooks && bin/codex-dev setup` を設定する。**Start skill** には `bin/codex-dev check` と、ロック差分で失敗した場合の `bin/codex-dev setup` を登録する。リポジトリの自動更新ではインストールは走らない。パッケージマネージャーのドメインを有効にし、試験DB・成果物・資格情報を残さずに **Publish**（更新時は **Republish**）する。公開済み環境からの新規タスクで `check` と関連試験を確認する。[Cloud環境設定](https://learn.chatgpt.com/docs/environments/cloud-environments)

## ゲスト学習データの保守（GAP-022）

アプリと同じ設定・実行ユーザーで、リポジトリ直下から実行する。

```sh
bin/cake purge_guest_sessions
bin/cake purge_guest_sessions --apply
```

最初のコマンドは処理対象のゲストSession件数を確認する。`--apply` で保存済みの最終操作時刻から24時間、または作成から7日間に達した学習データと移行プレビュー情報を整理する。旧Cookieが有効な可能性がある間は失効フラグと掃除可能時刻を保持し、その時刻に達した失効記録は次の掃除で削除する。旧形式の失効記録でCookie期限が不明な場合、初回整理から既存のCookie有効期間を上限として保持する。

保守は学習・移行と同じファイルロックを使う。中断後は同じコマンドで再開できる。終了コードが非ゼロの場合はログの件数と復元ゲートを確認し、ゲートが開き原因が解消してから再実行する。

DEV-021でアプリと同じ非公開Session領域、実行ユーザー、復元ゲートを使うジョブを設定し、終了コードと件数の監視を受け入れる。実行間隔の暫定案は日次。配備環境では復元ゲートが利用可能になるまで保守を停止する。

## 環境設定

さくら向けの分離配置、非公開設定の作成、日常の配備と障害時の照合は [デプロイ手順書](docs/deployment.md) を参照する。

| 環境 | 設定 |
| --- | --- |
| 開発 | `APP_ENV=development`。必要に応じて `DEBUG=true`、開発専用のDBとソルトを使用する。 |
| テスト | PHPUnitでは `config/app_local.php` を読み込まず、CakePHPの `default` を `test` にエイリアスする。接続先はプロセスごとのインメモリSQLiteで固定。MySQLのPoCは専用の使い捨てコンテナを使用する。 |
| 検証 | 検証専用のWebホスト・DBスキーマ・DB認証情報に架空データを用意する。さくらでのOSアカウント・MySQLサーバー共用にはSTG-J04を反映した承認条件を適用する。[共有構成の承認条件](docs/dev-021.md#dev-021-stg04の設計判断) · [PoCの有効化条件と再現手順](docs/poc-results.md) |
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

ローカル試験の範囲は [試験ルール](AGENTS.md#試験ルール) に従う。通常実装では `composer test -- --display-skipped <対象のテストファイルまたはディレクトリ>` で絞り込み、Codex Cloudでは `bin/codex-dev exec` を前置して準備済みツールを使う。関連する実MySQL・Chromium試験も既存のランナーから選ぶ。

```bash
bin/codex-dev exec env DEV004_DB_ONLY=1 bash tests/Support/Dev004/run-mysql.sh
bin/codex-dev exec bash tests/Support/Dev008/run.sh
```

`DEV004_DB_ONLY=1` は物理DB試験を選択する。認証などの試験に使う `Dev008` の各モードは [CI定義](.github/workflows/ci.yml) を参照する。STEP5媒体・復元試験とDBが必要なPoCは、それぞれ既存のDockerランナーを使用する。[STEP5の再現手順](docs/gap-005-011.md#隔離試験の再現手順)

```bash
bash tests/Support/Poc03/run-mysql.sh
bash tests/Support/Poc04/run.sh tests/TestCase/Poc04 --fail-on-skipped
bash tests/Support/Poc07/run-mysql.sh --fail-on-skipped
```

Googleへの実接続や外部保管・キャッシュとの統合確認はCIの判定範囲外。POC-01・07の外部接続項目はBLOCKEDとしてCIサマリーと [PoC検証記録](docs/poc-results.md) に表示する。

### GitHub Actions

ドラフトPRの開始・再開・更新時は、ベースとHEADの共通祖先からHEADまでの累積差分でプロファイルを選ぶ。文書のみ（`docs/` 配下のMarkdown、`README.md`、`AGENTS.md`）は `docs` で空白エラーを検査する。指定されたUI、資格カタログ、学習統計の変更は関連試験を実行し、Composer検証、PHPCS、PHPStanも実行する。資格紹介・日程・教材管理の既存4テンプレート（AdminPresentation）の変更のみは `admin-ui` とし、ゲスト公開モード・管理者とアカウントの隔離ブラウザ試験を実行する。認証、DB、共通基盤、未登録パス、複数の機能分類、アプリファイルの追加・削除、判定不能は `full` とする。[分類の詳細](.github/ci/classify.py)

- 作業途中はドラフトでPRを作成する。実装・自己レビューが完了しローカル関連試験が成功した場合は、最初から **Ready for review** で作成できる。
- レビュー可能なPRの開始・再開・更新、**Ready for review** への切り替え、`main` へのPush、手動実行は全回帰を実施する。PR実行のサマリーにはテストマージコミットと `Source HEAD` が表示される。
- 選択試験に成功したドラフトでは `checks` が成功し、全回帰を要求する `Full regression` は失敗で終了する。文書のみのPRを含め、マージ前に最新ベースを取り込んだ `pull_request` 実行の `Source HEAD` とPRの最新HEADを照合し、`full` の `checks` と `Full regression` の成功を確認する。手動実行と `main` の実行はマージ判定に使わない。
- `main` の保護ではPR経由、最新ベース、`checks` と `Full regression` を必須にし、通常のマージでバイパスしない。オーナー承認後にマージする。

全回帰は静的解析・PHPUnit、DB基盤・カタログ、バックアップ・復元、学習機能、GUEST02ゲスト公開、DEV-008/009演習・会員認証、管理者・アカウント・操作文脈、自動作問の隔離MySQL、GAP-011 admission（partition 1〜4に各1台）、削除・正式退会、その他PoCの計14試験ランナーで並列実行する。CI-003ではGUEST02と演習・会員認証を異なる必須ステップとし、自動作問の支援・登録PHPUnitを別々の必須ステップで実行する。DEV-014の通常ローカルランナーは従来どおり自動作問も実行し、CIでのみ `DEV014_BROWSER_ONLY=1` を指定する。自動作問のMySQL専用ジョブはPython依存を準備するが、Chromiumの日本語フォントは不要。MySQL 8.0.46／8.4.13の両版復元、隔離条件、全回帰ゲートは維持する。各ランナーは担当する必須ステップの結果を照合し、`checks` が選択と全グループの成否を集約する。PRではテストマージコミットの親が対象のbase・HEADと一致することを確認し、全回帰ゲートの終了時にもGitHub上のPRのbaseとHEADを照合する。[プロファイル別の試験一覧](.github/ci/plan.py)

各開発タスク完了時にGitHub Actionsの実行画面で経過時間を確認する。実行中ならURLと状態を引き継ぎ、次回開始時に実測を確認する。DEVタスク5件完了ごとと大規模機能追加時に試験構成を見直す。全回帰が10分を超えた場合は各ジョブの所要時間と待ち時間から改善を検討する。サービスインまではPublicを維持して開発サイクルの短縮を優先する。Private化前にジョブの合計利用時間、利用枠、コストを再評価する。通常の計測にはActionsの実測値を使う。

### 導入時の検証記録

- **OPT-001** はCloudの新規チェックアウトで初回 `setup` 41.4秒、同一環境の再実行11.5秒、準備済み `check` 8.9秒を実測した。通常PHPUnitは291件中235件成功・専用ランナー対象56件スキップ、隔離MySQLの物理DB試験は5件・471アサーション成功。ゲスト演習・復習とGAP-007のChromium試験も成功した。[詳細記録](https://github.com/hitosh308/workbooks/blob/44989da3e1ed0a95593b96b0fe96f1bd9347df99/docs/handoff.md#opt-001の検証)
- **CI-001** は公開済み環境の `check` を6.94秒と実測した。基準CIは経過9分22秒、合計ランナー稼働17分15秒、スクリーンショット1,722,420バイト。変更後のランナー稼働と保存容量の見積もり、分類・ゲート検証とローカル回帰の実績は導入時の記録を参照する。[基準CI](https://github.com/hitosh308/workbooks/actions/runs/47582961716) · [詳細記録](https://github.com/hitosh308/workbooks/blob/10b15bba7bcc80b0fdc2f409d706dabc8dbf2669/docs/handoff.md#計測と検証)
- **CI-002 完了**。PR #45 の CI #162 は全13ジョブ成功。全回帰の経過時間は3分59秒（#159 は16分15秒、#160 は19分20秒）、ランナー総時間は24分20秒。経過時間は目標の5〜8分を下回った。[CI #162](https://github.com/hitosh308/workbooks/actions/runs/47608890753)
- **CI-003（2026-12-15、PR検証待ち）**。基準main `2a48cf03` の [CI #356](https://github.com/hitosh308/workbooks/actions/runs/49298735957) は初回8分09秒（退会試験失敗、認証7分44秒）、再実行を含め11分15秒で成功。直前の単回成功 [CI #346](https://github.com/hitosh308/workbooks/actions/runs/49219096946) は10分12秒、[直前のCI](https://github.com/hitosh308/workbooks/actions/runs/49226558518) は9分42秒。全回帰4〜6分を目標に、既存の標準Linuxランナーと現行の必須チェックを維持して分割する。最新PR HEADの全必須試験成功、経過時間、各ジョブ時間、ランナー総稼働時間、再実行有無を旧構成と比較して受入を判断する。Private化前の利用枠・費用再評価は継続する。Composerキャッシュは既存のまま、Pythonの追加キャッシュは導入しない（直近ログでpip導入は数秒、キャッシュの追加効果は未確認）。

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

スレッドの開始、ブランチ・ドラフトPRの継続、Push、マージ、完了報告は [AGENTS.md](AGENTS.md) に従う。作業の再開位置は [引継ぎ](docs/handoff.md) を参照する。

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

### DEV-009 Google会員認証

S019は `GET /account/login`。承認済みの `POST /account/login/start`、`GET /account/login/callback`、`POST /account/login/consent`、`POST /account/logout` を使う。規約原文はS019の版別リンクから確認できる。

1. Google Cloudの **Google Auth Platform** で、環境ごとに別のOAuth Webアプリケーションクライアントを作成する。検証用は公開ステータスを「テスト」にし、試験用Googleアカウントをテストユーザーに登録する。OAuth同意画面のアプリ情報、対象ユーザー、ポリシーURLを構成する。
2. 承認済みリダイレクトURIに、ブラウザーからアクセスする正確なスキーム・ホスト・ポートと `/account/login/callback` を登録する。開発用の例は `http://localhost:8765/account/login/callback`。検証と本番はHTTPSを使う。スコープは `openid email`。認可コードとPKCE S256を使う。
3. `config/.env.example` に従い `MEMBER_GOOGLE_CLIENT_ID`、`MEMBER_GOOGLE_CLIENT_SECRET`、`MEMBER_GOOGLE_CALLBACK_URL` を対象環境のシークレット管理またはGit管理外の環境設定から注入する。開発・検証・本番でOAuthの資格情報、DB、セッション領域、`SECURITY_SALT` を分離する。メンバーCookieの世代照合には全PHPワーカーで同じ安定した `SECURITY_SALT` が必要で、値を変更すると新方式の既存Cookieは再ログインが必要になる。
4. 隔離環境に既存マイグレーションを適用する。オーナーと法務が承認した利用規約・プライバシーポリシー本文をUTF-8でGit管理し、公開ディレクトリ外の `MEMBER_POLICY_ROOT` に `<sha256>.txt` として配備する。両方の発効済み版を `policy_versions` に登録して文書のSHA-256を一致させる。重要改定は新規版に `requires_reconsent` を指定する。試験の架空本文・発効データは隔離環境専用。本文またはDBの版情報が欠損・不一致なら、アプリは会員認証を拒否する。[規約と移行の承認記録](docs/rev-03.md)
5. Webサーバーとリバースプロキシで、`/account/login/callback` のアクセスログにクエリ文字列やCookieを含めない。ログイン開始はブラウザーのログイン用Session内で1分間に5回まで。共有プロキシ側での濫用制御は演習ルートと分けて設定する。
6. 検証用URLのS019で試験用Googleアカウントを使い、同意、同じアカウントでの再ログイン、別端末のセッション、同意拒否・Google側のキャンセル、ログアウト後のゲスト復帰を確認する。実Googleの結果は [POC-01検証記録](docs/poc-results.md) に記録する。

`DEV009_AUTH=1 bash tests/Support/Dev008/run.sh` は、隔離MySQL・ChromiumでGoogleの署名済み応答を模擬し、S019から登録・ログイン・同意・ログアウトを検証する。その後、既存ゲスト演習回帰を実行する。アプリは当該試験でだけPHPのCLIサーバーに注入されるテストアダプターを使う。実Google接続は手順6で確認する。

GoogleボタンのロゴはGoogleの公式FirebaseUI配布素材をPNGに変換し、サイト内で配信する。[ブランドガイドライン](https://developers.google.com/identity/branding-guidelines) · [素材](https://github.com/firebase/firebaseui-web/blob/master/image/google.svg)

### DEV-010 個別問題のブックマーク表示

個別問題（S017）は、会員のブックマークをMySQLから、ゲストのブックマークを独立したゲストSessionから表示する。既存の `DEV009_AUTH=1` の隔離試験で、別端末での登録の反映とログアウト後の表示分離を確認できる。

### DEV-011 ゲスト回答容量の検証

`vendor/bin/phpunit tests/TestCase/Service/Practice/ProgressTest.php` で、一括確定分の容量確保、容量不足時の履歴・仮回答の保持、全問未回答の0%と有効出題数0件の未測定を確認できる。画面・APIの接続にはTB30〜32の物理定義、履歴移行にはTB26と正式な移行契約が必要。[DB設計差分](docs/db-design-delta.md) · [移行検証記録](docs/poc-results.md#dev-010でのpoc-0304再検証)

## DEV-012 ブックマーク復習

`/review` で資格・試験版を選ぶと、出題できるブックマーク件数を確認できる。`/review/bookmarks` では公開停止中の登録も確認・解除できる。復習は既存の演習設定と開始 API を `REVIEW_BOOKMARK` で利用する。

`DEV012_REVIEW=1 bash tests/Support/Dev008/run.sh` で隔離 MySQL と Chromium を使って検証する。会員は隔離環境のセッションフィクスチャを使用する。画面キャプチャの既定出力先は `tmp/dev012-screenshots`。

不正解・未回答の抽出と API13 の共通業務仕様は [GAP-020](docs/gap-020.md) を参照。正式実装には DEV-010 の正式な履歴移行と DEV-011 の実力テスト確定回答への依存が残る。[DB設計と承認状況](docs/db-schema.md) · [DB設計差分](docs/db-design-delta.md)

## DEV-013 マイページ

`GET /mypage` は最近利用した資格・試験版、最近の演習結果、再開導線、試験版別の累計回答数・進捗・復習件数を表示する。会員の最新20セッションは最近の表示に使い、累計は本人の全有効回答から算出する。ゲストの指標は保持中の学習データに基づき、保存期限も表示する。資格詳細と試験版詳細にも対象試験版の進捗、ブックマーク出題可能件数と再開導線を表示する。ページの表示では学習データと保存期限を更新しない。

`DEV013_MYPAGE=1 bash tests/Support/Dev008/run.sh` で隔離 MySQL、Chromium、会員のモック認証を使って検証する。画面キャプチャの既定出力先は `tmp/dev013-screenshots`。

会員は `/mypage/history` で確定済み・中断中の既存演習を確認できる。資格・試験版・演習種別で絞り込み、20件ずつ表示する。詳細は `?session={uuid}` で開き、当時の回答・正誤・自信度を参照できる。通常演習とクイック演習の区分は既存履歴に保存されていないため、一覧では同じ種別にまとめる。

`GET /mypage/statistics/{certification}/{version}`（S022）は、会員本人のM01〜06と分野別学習状況を表示する。復習と同じ有効回答の判定を使い、受付済みの回答と現在の公開状態から再計算する。`GAP004_STATISTICS=1 bash tests/Support/Dev008/run.sh` で固定例、復習件数、当時成績、移行、参照専用性と画面を検証する。[実装・検証記録](docs/gap-004.md) · [GAP-020の共通業務仕様](docs/gap-020.md)

### 学習操作文脈の設定と切替

学習更新はAPI21またはSSRが発行する署名付き操作文脈を使う。Webワーカーと削除用CLIに同じ環境設定を供給する。鍵は秘密管理から注入する。

| 環境変数 | 設定 |
| --- | --- |
| `OPERATION_CONTEXT_KEYS` | キーIDから32バイトの乱数を16進表記した鍵へのJSONオブジェクト。例 `{"key_a":"<64桁の16進鍵>"}`。 |
| `OPERATION_CONTEXT_ACTIVE_KEY` | 新規発行に使うキーID。例 `key_a`。 |
| `OPERATION_CONTEXT_EPOCH` | バックアップ外で管理する環境固有のランダムな失効境界。16〜128文字の英数字、ハイフン、下線。 |
| `LEARNING_SESSION_EPOCH` | 認証SessionとゲストSessionの復元時失効境界。初回切替は従来のCookieを維持する場合に未設定。設定後は空に戻さず、復元ごとに新しい乱数に変更する。 |
| `OPERATION_RECEIPT_PURGE` | 既定で無効。下記の切替確認後に、削除用プロセスだけで `1` にする。 |

全Webワーカーへ鍵と失効境界を配布し、旧版への書込を停止してキューと旧プロセスをドレインする。API、SSR、直接リクエストで、署名付き文脈のない旧形式が拒否されることを確認する。既存受付と業務データは保持する。ローリング更新中や旧版への復旧時は削除用CLIの設定を無効にする。

```sh
bin/cake purge_operation_receipts
bin/cake purge_operation_receipts --apply
```

最初のコマンドは削除条件に該当する件数を表示する。後者は有効な鍵設定と明示的な有効化がある場合に、最大5,000件を250件ずつ削除する。空振りや競合の後も再実行できる。DEV-021で共有ストレージの発行制限、時刻監視、日次のスケジューラー、件数監視を検証して設定する。

通常の鍵更新は新キーを全ノードの検証リングに配布し、発行キーを変更してから、旧キーで発行した文脈を最長期限まで照合する。緊急失効では旧キーを削除し、必要なら文脈の失効境界も更新する。DB復元時は公開・書込・削除を停止し、旧ノードを停止する。バックアップから独立した設定で、両失効境界を新しい値にし、旧署名鍵を検証リングから除去する。旧Member Cookie、旧Guest Cookie、旧文脈の拒否と新規の正常操作を確認して再開する。[GAP-007の設計差分](docs/db-design-delta.md) · [OpenAPI](docs/openapi.yaml)

## コンテンツ制作CLI

架空標本での実行、独立解答の固定、環境別の登録証跡との照合については [CNT-104 制作CLI](tools/content/README.md) を参照。
