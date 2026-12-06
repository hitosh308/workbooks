# Codex引継ぎ

## CI-001 GitHub Actionsの実行効率化

基準HEADは `44989da3e1ed0a95593b96b0fe96f1bd9347df99`。公開済みOPT-001環境で `bin/codex-dev check` が **6.94秒** で成功した。既定サンドボックスで Chromium のソケット操作が拒否されたため、ローカル通信を許可したコマンド実行で計測した。環境の再構築は不要だった。この値はチェックの実行時間で、Cloud VMの起動時間は計測対象外。

### 試験の選択とマージ条件

ドラフトPRの開始・更新時は、PRベースとHEADの共通祖先からHEADまでの累積差分を調べる。リネームの移動元・移動先も判定する。試験はGitHubが作るテストマージコミットで実行し、CIのサマリーにそのSHAとPR HEAD SHAを表示する。

| ドラフトPRの変更 | 選択する試験 |
| --- | --- |
| `docs/` 配下のMarkdown、`README.md`、`AGENTS.md` のみ | `docs`。累積差分の空白エラーを検査 |
| `ui.css`、`ui.js`、ホーム・開発プレビューの指定テンプレート | `ui`。画面関連PHPUnitとゲスト演習Chromium |
| 資格カタログの指定コントローラ・サービス・テンプレート | `catalog`。DEV-004/006隔離MySQLとゲスト演習Chromium |
| 学習統計の集計サービス・画面テンプレート | `statistics`。集計PHPUnitとGAP-004隔離MySQL・Chromium |
| 認証、DB、共有レイアウト・基盤、依存関係、既存試験、CI定義、契約・SQLファイル、未登録パス | `full`。既存の全回帰 |
| 既知機能とMarkdownの混在 | 機能の試験を選択 |
| 複数の機能分類、アプリファイルの追加・削除、判定不能・空の差分 | `full` |

コードの選択試験でも Composer検証・ロック依存関係インストール、PHPCS、PHPStanを実行する。正確な許可リストは [.github/ci/classify.py](../.github/ci/classify.py) を参照。

- **Ready for review** への切り替え、レビュー可能なPRの開始・再開・更新、`main` へのPush、手動実行は全回帰。手動実行は、このワークフローがデフォルトブランチに入った後に **Actions → CI → Run workflow** で対象ブランチを選ぶか、`gh workflow run ci.yml --ref <branch>` を使用する。マージ判定には最新PR HEADを取り込んだ `pull_request` 実行を使う。
- `checks` はそのプロファイルで必須の全ステップの成功を検証する。失敗、キャンセル、未実施の必須ステップがあれば `Full regression` は成功しない。通常PHPUnitのスキップは専用MySQLランナーでも試験する既存ファイルに限り許容し、専用ランナーの成功も必須。外部PoCのBLOCKED表示は従来の受入判定どおり。
- `Full regression` は全回帰成功時だけ成功する。選択試験が成功したドラフトでは `checks` が緑、`Full regression` はマージのために全回帰が必要であることを表示して失敗として終了する。ドキュメントだけのPRもレビュー可能にすれば全回帰を実行する。
- 同一PRの旧実行をキャンセルする。全回帰ではGAP-011のパーティション1〜4を各々独立の隔離DBで実行し、PHP・Composer・Python・フォントの準備と、取得済みMySQLイメージを同じランナーで再利用する。Composerはロックファイルをキーにダウンロードキャッシュを使う。Pythonは全回帰で1回のインストールに減り、pipキャッシュの転送時間・保管容量に見合う効果を確認できていないため今回は採用しない。
- スクリーンショットは失敗時、または手動全回帰で `screenshots` を指定した場合にまとめて保存する。保持は7日。通常成功時のアップロードは省く。

### 計測と検証

| 指標 | 基準実測 | 変更後の試算 |
| --- | --- | --- |
| 全回帰の経過時間 | 9分22秒 | 約16分。パーティションを同一ランナーで直列実行するため全回帰単体の待ち時間は増える |
| 全回帰の合計ランナー稼働 | 17分15秒（9:19 + 2:15 + 3:28 + 2:13） | 約16分15秒。重複準備・イメージ取得を削減し、判定ジョブの分を含む |
| 選択試験の合計ランナー稼働 | いずれも17分15秒 | `docs` 約15秒、`ui` 約1分30秒、`catalog` 約3分30秒、`statistics` 約45秒 |
| 通常成功のスクリーンショット | 5アーティファクト、1,722,420バイト、約90日保持 | 0バイト。失敗・手動保存は別途発生 |

基準値は指定CIの開始・完了時刻、ジョブ時刻、アーティファクトを取得して集計した。変更後は各ステップの基準実測を使った概算で、キャッシュヒット、キュー時間、キャンセルの効果は未測定。秒単位の稼働量で、課金額への換算はしていない。[基準CI](https://github.com/hitosh308/workbooks/actions/runs/47582961716)

月100実行で、全回帰を30〜45件（マージ前・`main` Push・ドラフト中の高リスク変更等を含む）、残りを文書20%、UI30%、資格カタログ20%、学習統計30%と仮定すると、**1,725分から約587〜810分（53〜66%削減）**。全回帰の比率が高い月は削減率が下がる。失敗時と手動保存の頻度、Composerキャッシュの容量とヒット率を含め、実際の月間稼働・ストレージは導入後に計測する。

ローカルでは `actionlint`、分類の自動試験、必須結果の成功・失敗・スキップ・キャンセル・欠落を与えるゲート検証、PHPCS・PHPStanが成功した。既存PHPUnitは291件中235件成功、1,800アサーション、56件は専用ランナー対象。関連PHPUnitは画面22件と学習統計10件すべて成功。隔離MySQLの物理DB試験5件、既存Chromiumのゲスト演習・学習統計も成功した。ローカルのMySQL・ブラウザはOPT-001環境を使用した。新CIの全回帰、実行時間、キャッシュ容量とヒット率はPR側で確認する。

### オーナー操作

1. GitHub API上で `main` は未保護、必須チェック一覧と適用ルールは空だった。保護設定の詳細APIは403。初回PRでジョブ名を確認後、Settings の Rulesets または Branch protection で `main` に GitHub Actions の **`checks` と `Full regression`** を必須として登録する。既存の個別パーティション名を登録しているルールがあれば `Full regression` に移行する。
2. 最新のベースを要求するオプションとPR経由の変更を有効にし、通常のマージで必須チェックをバイパスできないようにする。
3. PRの最新HEADに対応する `pull_request` のCIサマリーで、`full` と Source HEADを照合し、両チェックの成功を確認する。ベース更新時はブランチを更新して最新の実行を確認する。オーナー承認後にマージする。

## OPT-001

### 開発環境の準備

Codex Cloud の Debian 13 x86-64 で、リポジトリ直下から実行する。

```bash
bin/codex-dev setup
bin/codex-dev check
bin/codex-dev exec composer test -- --display-skipped
bin/codex-dev exec composer analyse
bin/codex-dev exec env DEV004_DB_ONLY=1 bash tests/Support/Dev004/run-mysql.sh
bin/codex-dev exec bash tests/Support/Dev008/run.sh
```

- `setup` は PHP 8.4 とCI指定拡張、Composer 2、`composer.lock` の依存、MySQL 8.4.13、CIと同じ Python パッケージを揃える。Python、Chromium、日本語フォントはCloudの既存環境を使用する。必要なら `DEV008_CHROMIUM` で既存の互換ブラウザを指定できる。
- `check` は依存を導入せず、空き容量、ロックと導入済みパッケージの一致、Chromiumの起動、PDOでの実MySQL接続を検査する。ロック更新後は `setup` を実行する。`exec` は準備済みツールを選択して渡されたコマンドを実行する。
- 再利用先の既定は `/workspace/.workbooks-opt001`。変更する場合は `WORKBOOKS_RUNTIME` に固定の絶対パスを指定する。MySQLは公式イメージのサーバー層だけをSHA-256で照合・展開する。DBは実行ごとに専用の一時ディレクトリに作成し、TCPとX Protocolを無効化して、ランダムな認証情報とUnixソケットで接続する。終了時にDBと設定を破棄する。
- `DEV004_DB_ONLY=1` は既存の物理DB試験を選択する。STEP5媒体・復元試験とPOC-03/04/07には、対応する従来のDockerランナーを使う。必要な場合は一度取得した `mysql:8.4.13` を共有し、容量不足時は既存資産を削除する前に別の容量のある環境で実施する。通常のPHPUnitが元から使うSQLiteの実行経路も従来どおり。
- `setup` は未作成時だけ `app_local.example.php` をコピーし、試験用のディレクトリを作る。専用のCloudチェックアウトを使い、本番の `app_local.php`、`.env`、資格情報を持ち込まない。ブラウザランナーは試験ごとにsaltを生成する。

### オーナーによる Codex Cloud の設定

1. オーナー承認後にPRを統合する。Webまたはデスクトップの **Settings → Codex Cloud → Environments → Create environment** を開き、`hitosh308/workbooks` を選んで **Get started**。既存環境を使う場合は **⋯ → Edit**。
2. セットアップチャットで **Install script** を `cd /workspace/workbooks && bin/codex-dev setup` に設定し、実行して確認するよう依頼する。**Start skill** には `bin/codex-dev check` を実行し、ロック差分で失敗したら `bin/codex-dev setup` を実行する手順を登録する。リポジトリの自動更新ではインストールは走らない。
3. **Enable package manager domains** を使用する。必要なのはDebian、GitHubのリリース／API／アーカイブ、PyPI、Docker Hubの認証・レジストリ・配信先。HTTP secrets・本番用の環境変数・公開用ポートは空のままでよい。セットアップ中は環境チェックまで実施し、試験DB、スクリーンショット、試験ログや認証情報を含まない状態で **Save draft → Publish**（既存環境は **Republish**）する。
4. 新規タスクで公開済み環境を選び、`bin/codex-dev check` と上記の代表試験を実行する。セットアップの同一タスク内での再実行時間と、公開した環境から起動した新規タスクの準備時間は別々に計測する。[現行Cloudの環境設定](https://learn.chatgpt.com/docs/environments/cloud-environments)

### OPT-001の検証

同じ Cloud VM 上で、依存・キャッシュがない新規チェックアウトから計測した。PHP 8.4.28、Composer 2.11.3、MySQL 8.4.13、Python 3.12.14、Playwright 1.58.0、Chromium 156。セットアップの計測にはChromiumの起動と一時MySQLの起動・接続・停止を含む。

| 操作 | 実測 |
| --- | ---: |
| 初回 `setup` | 41.4秒 |
| 同一環境で `setup` 再実行 | 11.5秒 |
| 準備済み環境の `check` | 8.9秒 |

- Composerの厳格検証、依存照合、PHPCS（192ファイル）、PHPStanは成功。未準備の環境に対する `check` は、`setup` を案内して終了コード1を返した。
- 通常のPHPUnitは291件中235件通過、1,800アサーション、失敗0件、専用ランナーを要する56件はスキップ。隔離MySQLの物理DB試験は5件・471アサーション、失敗・スキップ0件。
- Chromiumと隔離MySQLによるゲスト演習・復習ランナーは完走。通常／クイック演習、再送・同時送信、公開停止との競合、100件のブックマークとページングを確認。GAP-007のブラウザ試験でも実ダンプの復元と旧認証・操作の失効を確認。

ローカルソケットの作成やChromiumの起動が `Operation not permitted` になる場合は、Cloudのコマンド実行権限を確認する。既定のコマンドサンドボックスで発生し、ローカル通信が許可された実行設定で再検証した。公開済み環境からの新規タスク起動時間とクレジットの計測はオーナーの環境公開後に実施する。CI実行条件の変更はCI-001で扱う。

## GAP-005・GAP-011の最終引継ぎ

### STEP6の結論

- **既存機能と対応媒体の範囲で隔離実装は完了。** 78件は隔離PASS 65、PARTIAL 11、BLOCKED 2。実配備判定は全件未判定。WDR-01〜07は隔離PASS、WDR-08はPARTIAL。[最終判定・個別根拠](gap-005-011.md#step6-最終統合検証)
- [PR #38](https://github.com/hitosh308/workbooks/pull/38) は `38f0aea3ba4ef7f573ff546f0cef3158249ada25` でマージ済み。PR最終HEAD `5efe3dd` の[CI](https://github.com/hitosh308/workbooks/actions/runs/47576195940)とマージ後の[main CI](https://github.com/hitosh308/workbooks/actions/runs/47577369337)はいずれも4/4成功。検証基準 `77f0a6627e4577014f176cffbca58cd82968faa2` の[CI](https://github.com/hitosh308/workbooks/actions/runs/47563510744)は4/4成功。STEP6の追加は結果画面の案内と対象試験（1件9アサーション）。
- 公開判定・退会有効化・ISS-001解消は実配備ゲートの完了後。オーナーの最終承認まで本番公開は保留。

### 再開位置と残課題

- [AGENTS.md](../AGENTS.md)、[GAP-011](gap-011.md)、[GAP-021](gap-021.md)、[公開前の必須ゲート](gap-005-011.md#本番公開前の必須ゲート)を確認する。
- DEV-021で外部台帳・独立証跡と権限分離、バックアップ全系統の目録と復元不能証跡、旧版・鍵の保持／廃棄、共有短命ストア、監視・監査・運営照会を確定する。復元DBは隔離目録で `unknown` を維持する。未確定の媒体と関連台帳・必要鍵を保持する。
- DEV-022で実Googleの署名済み鮮度、独立領域の同時巻戻り・欠損・確定不明、実VPS再起動／再構築、全ワーカー・CLI・静的配信・独立ジョブの閉鎖と承認再開、全媒体の消去と多重復元を実証する。
- DEV-015/019で管理者認証・監査、報告・資格希望・添付・通知キュー等の削除と停止主体照合を実装し、DEV-022で受け入れる。GAP-017の認可・秘匿とGAP-016の横断E2Eも公開前に実施する。
- 未解決AUTHORIZEDが一件でも残る間は新規登録とTB26保守の停止を維持する。欠損・確定不明・再CLOSED中断時は閉鎖を維持し、最新証跡とフェンスを照合する。旧TB47の後付け・無条件再署名、欠損時の再初期化、承認なしのOPENは禁止。

### 隔離試験の入口

- `STEP5_MEDIA_ONLY=1 bash tests/Support/Dev004/run-mysql.sh`。別MySQL・架空データで [媒体fixture](../tests/Support/Deletion/backup-media-mysql.php) を実行する。
- 隔離管理は `bin/cake isolated_backups` の取得・複製・作業コピー・`close-restore`・`apply-restore`。専用の非公開復元先で `inspect-restore` を実行し、同じ承認とフェンスでのみ `open-restore --approve … --fence …` を実行する。新ワーカーの `DATABASE_URL` と `DEV004_MYSQL_SOCKET` は承認済みの読書きDB、`WITHDRAWAL_RESTORE_APPROVAL` は承認ダイジェスト、`WITHDRAWAL_RECEIPT_BOUNDARY` は現行 `epochDigest` を使う。承認後に条件が変わった場合は照会からやり直し、確定応答だけ失った場合は同じ引数で最新独立証跡を照合する。
- 隔離HTTPはループバックの `php -S 127.0.0.1:PORT -t webroot bin/isolated-http.php`。通常CLIも同じゲートを使う。[OPENの照合](gap-005-011.md#step5-c-明示承認と復元先でのopen2026-12-05) · [台帳圧縮と鍵の扱い](gap-005-011.md#step5-d-台帳保持圧縮と繰り返し復元2026-12-05)
- `compact-ledger` と `erase 資産ID` は目録とフェンス下で実行する。中断後は最新ルート、最低有効世代、消去証跡を照合して再試行する。OPEN後の再取得・鍵更新には現行の承認済み接続を使い、次の復元は別の非公開MySQLで新規に照会・承認する。
