# Codex引継ぎ — OPT-001

## 開発環境の準備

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

## オーナーによる Codex Cloud の設定

1. オーナー承認後にPRを統合する。Webまたはデスクトップの **Settings → Codex Cloud → Environments → Create environment** を開き、`hitosh308/workbooks` を選んで **Get started**。既存環境を使う場合は **⋯ → Edit**。
2. セットアップチャットで **Install script** を `cd /workspace/workbooks && bin/codex-dev setup` に設定し、実行して確認するよう依頼する。**Start skill** には `bin/codex-dev check` を実行し、ロック差分で失敗したら `bin/codex-dev setup` を実行する手順を登録する。リポジトリの自動更新ではインストールは走らない。
3. **Enable package manager domains** を使用する。必要なのはDebian、GitHubのリリース／API／アーカイブ、PyPI、Docker Hubの認証・レジストリ・配信先。HTTP secrets・本番用の環境変数・公開用ポートは空のままでよい。セットアップ中は環境チェックまで実施し、試験DB、スクリーンショット、試験ログや認証情報を含まない状態で **Save draft → Publish**（既存環境は **Republish**）する。
4. 新規タスクで公開済み環境を選び、`bin/codex-dev check` と上記の代表試験を実行する。セットアップの同一タスク内での再実行時間と、公開した環境から起動した新規タスクの準備時間は別々に計測する。[現行Cloudの環境設定](https://learn.chatgpt.com/docs/environments/cloud-environments)

## OPT-001の検証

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
