# AUT-010-C-FIX01 検証環境の暗号化バックアップ

検証で restic 0.20.0（FreeBSD amd64）の `backup`、`list locks`、`snapshots` が終了コード137で停止した。Goの並列度・メモリ設定を変更しても解消せず、原因は未確定。今回の配備元は `d78de6a6e2685dd93ebc381cb9c4f698ce1edf24`、依頼時の配備先 main は `4106b139448a713eb6d8694c06e751ea46857e9f`。

| 項目 | 検証の代替方式 |
|---|---|
| 選択 | `bin/backup staging <mode> --method=archive`。取得は `daily`、`manual`、`predeploy` |
| 取得対象 | 現行checkoutの配備SHA、既存のInnoDB SQL・配備manifest・公開画像・非公開画像・規約。DBの `admin_sessions`／`member_sessions` は定義のみ。ファイルSession・鍵・DB接続設定・作業ログ・Drive／キューの私有原本は収録対象外 |
| 排他・照合 | 既存 `deploy.lock`、`success.json`、cleanな配備checkout、検証DBのreader/writerと接続・権限確認を使用。配備前取得・配備用SQL作成は私有 `write-window` が必要 |
| 保存 | `$PRIVATE/archive-backups/<BACKUP_ID>.wba`、0600。IDは `wba1-<UTC時刻>-<ランダム128ビット>` |
| 監視 | `$PRIVATE/backup-archive-status.json` と新方式のcronログ。取得結果に `backup_id`、`method`、`backup_mode`、`created_at`（UTC）、`deployed_sha`、アーカイブ・gzip・SQLのSHA-256を記録。日次の最終成功は `last_success_at`（JST）。確認・復元操作はstdoutに結果を出す |
| 依存 | 64ビットPHP 8.3以上、PHPのOpenSSL・zlib、既存のDB／CLI拡張、POSIX ustar対応のtar、gzip、既存のGit・MySQL版mysqldump。PHPのOpenSSL API（AES-256-GCM）を使用 |
| 保持 | 各世代をフル保存。自動削除なし。日次30日分を目安に空き容量と所要時間を監視し、保存期間や対象世代はオーナーが判断する |

既存の3引数呼び出し、resticリポジトリ・パスワード・`snapshot_id`・状態ファイル・日次保持は従来どおり。本番で `--method=archive` は使用不可。既存 `bin/deploy` は変更していない。検証の `--backup` に渡すのは私有領域の一時SQLの絶対パス。本番ゲスト配備の `--backup` に渡すのは既存のresticスナップショットID。[既存方式と追加の保全対象](deployment.md#日次バックアップ) · [AUT証跡の復元と再開](aut-009.md#バックアップと世代の照合)

## 検証への初期設定

承認済みの検証作業窓で、既存の私有ルートに配備と同じUIDで設定する。鍵を復号担当の既存の鍵保管先にも保全し、参照できることを確認する。以下は初回作成時のコマンド。既存の鍵で作ったアーカイブを読む場合はその鍵を使う。

```sh
PRIVATE=/home/heibon-salaryman/.staging.workbooks-private
umask 077
mkdir -m 700 "$PRIVATE/archive-backups" "$PRIVATE/archive-restores"
( set -C; openssl rand -hex 32 > "$PRIVATE/backup-archive.key" )
```

`archive-backups`、`archive-restores`、既存の `backups` は実体パスで0700。鍵は64桁の小文字16進数と改行の通常ファイルで0600。鍵、アーカイブ、作業領域、出力先は公開領域外。同一ファイルシステムで `flock`、`fsync`、`rename` を使う。鍵は表示・環境変数への設定・コマンド引数への渡し込みをせず、DB認証情報は0600の一時MySQLオプションファイルで渡す。新方式のログには固定の結果項目を記録する。

## 今回の配備前取得

配備元SHAと承認済みのバックアップCLI SHAを分けて記録する。オーナーがBasic認証、上位の書込み停止、私有 `write-window`、Work・cron・ワーカー・手動操作の停止と排出、`aut-queue.stop` を確認する。マーカーの存在はCLIでも確認する。上位のHTTP制御と排出の確認、およびAUT私有原本の補完保全は既存手順を適用する。[検証環境への適用](aut-009.md#検証環境への適用) · [配備前検査](deployment.md#初回配備日常更新)

以下は承認後にオーナーが検証環境で実行する。先頭の `BACKUP_CLI_SHA` にレビュー済みの**完全コミットSHA**を設定する。Gitはそのコミットを読み取り、配備元のcheckoutのHEAD、作業ツリー、vendorは切り替えない。新CLIを同じ版の2ファイルで私有領域に設置し、稼働中のcheckoutの設定・ライブラリを使用する。

```sh
(
    set -eu
    umask 077
    PRIVATE=/home/heibon-salaryman/.staging.workbooks-private
    LIVE_SHA=d78de6a6e2685dd93ebc381cb9c4f698ce1edf24
    BACKUP_CLI_SHA='<承認済みバックアップCLIの完全コミットSHA>'
    PHP=/usr/local/bin/php
    cd /home/heibon-salaryman/staging.workbooks
    test "$(git rev-parse HEAD)" = "$LIVE_SHA"
    test -z "$(git --no-optional-locks status --porcelain)"
    case "$BACKUP_CLI_SHA" in *[!0-9a-f]*|'') exit 2 ;; esac
    test "${#BACKUP_CLI_SHA}" -eq 40
    git fetch --no-tags origin "$BACKUP_CLI_SHA"
    test "$(git rev-parse FETCH_HEAD)" = "$BACKUP_CLI_SHA"
    CLI="$PRIVATE/backup-cli-$BACKUP_CLI_SHA"
    mkdir -m 700 "$CLI"
    ( set -C; git show "$BACKUP_CLI_SHA:bin/backup" > "$CLI/backup"
              git show "$BACKUP_CLI_SHA:bin/backup-archive.php" > "$CLI/backup-archive.php" )
    "$PHP" -d memory_limit=64M "$CLI/backup" staging predeploy --method=archive
)
```

再取得時は、既に設置した同じSHAの私有CLIを使い、2ファイルがそのコミットのバイト列に一致することを確認して取得行を実行する。出力の `result=success`、`backup_mode=predeploy`、`deployed_sha`、`backup_id`、`created_at`、`archive_sha256`、`sql_sha256` を私有の配備記録に残す。既存resticのエラーやロックはそのまま記録する。新方式の取得が失敗した場合は配備に進まない。

## 配備用SQLの準備

同じ停止窓・同じcheckoutで次を実行する。上記出力から `BACKUP_ID`、承認記録から `BACKUP_CLI_SHA` を設定する。

```sh
(
    set -eu
    umask 077
    PRIVATE=/home/heibon-salaryman/.staging.workbooks-private
    BACKUP_CLI_SHA='<取得に使った完全コミットSHA>'
    BACKUP_ID='<成功したwba1-...のID>'
    cd /home/heibon-salaryman/staging.workbooks
    /usr/local/bin/php -d memory_limit=64M "$PRIVATE/backup-cli-$BACKUP_CLI_SHA/backup" \
        staging prepare-deploy --method=archive "$BACKUP_ID"
)
```

CLIはタグ、gzip、全ファイルを再検証し、`predeploy` の取得点と現行配備SHAが一致し、取得後24時間以内であれば `$PRIVATE/backups/$BACKUP_ID.sql` を0600で新規作成する。mtimeは元の取得時刻。既に同名SQLがある場合は上書きしない。出力のアーカイブ・SQL SHA-256を取得記録と照合し、配備直前にSQLの実バイトも `openssl dgst -sha256 "$PRIVATE/backups/$BACKUP_ID.sql"` で照合する。既存手順の `check`・`dry-run` と対象SHAのmain CI成功を確認し、`bin/deploy apply` の `--window-confirmed --backup "$PRIVATE/backups/$BACKUP_ID.sql"` に渡す。配備先には別途承認したSHAの私有 `deploy-<SHA>.php` を使う。[既存の配備と公開設定差分の承認](deployment.md#初回配備日常更新)

配備完了または中止後は、照合済みの暗号化アーカイブが読めることを確認し、この回に生成した平文の一時SQLを消去する。世代・方式・SHAと一時SQLの来歴を私有記録に残す。配備窓の解除とAUT再開は個別の条件に従う。[停止・世代照合と再開](deployment.md#aut-005復元時の停止と独立再開)

## 日次・手動・監視

検証で取得・復元を受け入れた後、承認済みのCLIを起動する。配備済みcheckoutにこの機能が入るまでは、同じcheckoutを作業ディレクトリにして上記の私有CLIを使う。

```sh
cd /home/heibon-salaryman/staging.workbooks
/usr/local/bin/php -d memory_limit=64M bin/backup staging manual --method=archive
/usr/local/bin/php -d memory_limit=64M bin/backup staging daily --method=archive
```

切替時に従来の検証用cronのバックアップ行を次の例へ変更する。検証・配備で承認済みの `PATH` と時刻を適用する。この例はcronがJST解釈の場合の03:00。ログを0600で保全し、既存の運用に従ってローテーションする。

```cron
0 3 * * * umask 077 && cd /home/heibon-salaryman/staging.workbooks && /usr/local/bin/php -d memory_limit=64M bin/backup staging daily --method=archive >> /home/heibon-salaryman/.staging.workbooks-private/backup-archive-cron.log 2>/dev/null
```

失敗工程、終了コード、日次の `last_success_at`、世代の増加量を確認する。排他競合はcron要約で確認できる。状態書込みまたは後始末だけが失敗した場合は、世代の有無を確認し、`verify` で照合してから記録・再実行する。処理中の平文は0700の `backup-archive-work` に置き、終了時に片付ける。強制終了後は子プロセスの停止を確認し、次回のCLIが同じ排他を取得して残存作業物を片付ける。ロックファイルの削除・置換やresticの強制ロック解除を運用に含めない。

## 検証・隔離復元

同じ検証checkoutから承認済みCLIで実行する。確認とファイル展開はDBに接続しない。既存の復元先がある場合は、その世代を確認して私有の別の場所へ管理下で移してから再出力する。

```sh
cd /home/heibon-salaryman/staging.workbooks
/usr/local/bin/php -d memory_limit=64M bin/backup staging verify --method=archive "$BACKUP_ID"
/usr/local/bin/php -d memory_limit=64M bin/backup staging restore --method=archive "$BACKUP_ID"
```

`$PRIVATE/archive-restores/$BACKUP_ID/` に元のホーム相対の階層で展開する。SQLは `.staging.workbooks-private/backup-archive-work/database.sql`、同階層に配備manifestがある。展開先は0700、ファイルは0600。取得記録の方式・ID・SHA・時刻、SQL・媒体・規約、復元専用DBの接続先・権限を照合する。専用DBで既存の復元手順に従ってSQLを取り込み、Session2表の定義とデータ0件、migration履歴、代表行、展開した媒体、AUT世代を確認する。復旧対象への反映と再開は承認済み手順で行い、平文の隔離コピーは照合後に片付ける。[隔離復元と検証項目](deployment.md#専用dbへのsql復元試験) · [AUTの整合と再開](deployment.md#aut-005復元時の停止と独立再開)

## フォーマットと使用量

`WORKBOOKS-ARCHIVE-1\n` と32バイトのランダムsaltからなるヘッダにフレームを続ける。鍵ファイルの32バイト値をHKDF-SHA-256に渡し、ヘッダのsaltとマジック文字列（info）から世代固有のAES-256-GCM鍵を導出する。フレームは平文長（32ビットbig endian）、同長の暗号文、16バイトのタグ。nonceはゼロ32ビットと連番64ビットbig endian。認証データはヘッダ、平文長、連番。フレーム0は暗号化メタデータ、以降は最大1 MiBのgzipされたustar、末尾は認証された空フレーム。連番は0起点。タグの不一致、終了欠落、末尾の余剰、gzipエラー、許容外のtar形式／パス、欠落・余剰メンバー、ファイルのSHA-256差異を拒否する。検証時に任意のtarエントリーを一般的な展開コマンドに渡さず、パスと順序を確認した通常ファイルを私有作業領域にだけ作る。

公開前に全フレームを復号し、元gzipのSHA-256と対象全ファイルを照合する。PHPは1 MiB単位と行単位で処理する。現行形式は圧縮データ最大64 GiB、元ファイル合計最大64 GiB、ustarの1ファイル8 GiB未満とパス表現上限に従う。空き容量は、既存世代に加え、取得時はSQL・圧縮データ・暗号化ファイル、検証時は圧縮データ、全復元時は圧縮データと展開ファイル、一時SQL作成時は圧縮データとSQLを見込む。複数世代を同じサーバーに保管するため、ストレージ障害や同一UIDの侵害に対する分離は既存運用と同水準。

## 隔離テスト

```sh
DEPLOY_TEST_MODE=staging-archive bin/codex-dev exec bash tests/Support/Deployment/run.sh
```

現行配備版を基にした一時checkout、ローカルMySQL、検証・復元専用アカウント、GNU tarまたはPATHで選択したbsdtarを使用する。私有CLIでの取得、従来CLI呼び出し、排他、DB照合、Session除外、復元SQLの実インポート、暗号文とファイルの完全性、異なる鍵、切断・追加・並べ替え、ファイル改変の拒否、24 MiBのPHP上限で32 MiBの疑似媒体を確認する。

REV01では、全回帰CIの `Test / database` に `staging_archive` を追加した。既存のゲスト復元と同じMySQL 8.0.46・8.4.13のイメージを再利用し、両方で配備試験ランナーを実行する。配備元の固定コミットがcheckoutにない場合は、一時checkoutへそのSHAだけを取得する。必須ステップの未実行・スキップは既存の全回帰ゲートで失敗になる。
