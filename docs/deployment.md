# シカクモの分離配置と更新

現在の本番候補は `https://shikakumo.heibon-salaryman.com`。本番の復元ゲートは未実装のため、`apply` は本番パスと本番環境を拒否する。以下の変更コマンドの対象は、オーナーが管理するアクセス制限済みの**検証用コピー**。さくらのSAPI、実行UID、DB接続先、既存の公開設定は実機確認待ち。公開判断、外部証跡、バックアップの保持条件は [DEV-021](dev-021.md) を参照。

| 用途 | 実配置 |
|---|---|
| Git・Cake・Composer | `/home/heibon-salaryman/workbooks` |
| HTTPSのDocumentRoot | `/home/heibon-salaryman/www/workbooks` |
| 共通設定・配備記録 | `/home/heibon-salaryman/.workbooks-private` |
| 手元の開発 | 環境指定省略で `ROOT/webroot/` |

## 実機を調べる

次は参照のみ。SSHでPOSIXシェル（さくらで必要なら最初に `sh`）を使う。ブラウザのphpinfoや設定ファイルの一括表示は使わない。

```sh
cd /home/heibon-salaryman/workbooks
pwd -P
git status --short --branch
ls -ld . ../www/workbooks ../www/workbooks/index.php ../www/workbooks/.htaccess
command -v php composer python3 rsync curl git
php -v
php -m
df -Pk . ../www/workbooks
```

管理画面で正規Host・追加Hostの実DocumentRoot、TLS、PHP版・SAPIを突き合わせる。検証HostでApache 2.4のRewrite、Options、Require、DirectoryIndexと上位階層のアクセス制限を確認する。実機でCLIとWebに必要な拡張、同一私有ファイルの読取、Session設定変更・flock・rename・fsyncの可否を確かめる。特に `session.save_path` の変更不能な固定はゲストSession切替を妨げる。既存の `index.php` や `.htaccess` は非記録のSSH端末でローカルエディタを使って確認する。認証・事業者指定ディレクティブの移設先を確定してから候補を承認する。

## 検証環境の初回設定

LinuxまたはFreeBSDのPython 3.9以上、PHP 8.2以上かつ対象lockの全拡張、Composer 2、Git、rsync、curlが前提。初回はこの機能を含む承認済みmainコミットを使う。既存サイトは独立したコピーで初回リハーサルする。次の `BASE` は空の検証領域の例。実配備のディレクトリを流用しない。

```sh
umask 077
BASE="$HOME/dev021-verify"
mkdir -p "$BASE/www/workbooks"
git clone --branch main https://github.com/hitosh308/workbooks.git "$BASE/workbooks"
cd "$BASE/workbooks"
mkdir -p logs tmp/cache/models tmp/cache/persistent tmp/cache/views tmp/sessions
composer install --no-dev --prefer-dist --no-interaction --no-scripts
bin/deploy init
PRIVATE="$BASE/.workbooks-private"
ls -ld "$PRIVATE" "$PRIVATE/environment.json"
```

`init` は所有者専用のディレクトリ（0700）と新規ファイル（0600）を作る。saltと鍵を各32バイト、独立した2つのepochを各16バイトの暗号学的乱数から生成し、直接ファイルへ保存する。既存ファイルがあれば停止する。既存データのある環境では既存鍵の来歴と移行・失効範囲を先に確認する。STEP1で露出した開発用saltの廃止・影響範囲・他環境での再利用有無はオーナー確認事項とし、実値の採取・転記を行わない。

`environment.json` は**文字列から文字列へのJSONオブジェクト**。シェル展開は行わない。初期状態は `production`、`DEBUG=false`、originは空。更新時はコピーを私有領域で編集し、形式を確認して同じディレクトリ内でrenameする。作業中はWebとcronの書込みを停止する。

```sh
cd "$BASE/workbooks"
PRIVATE="$BASE/.workbooks-private"
umask 077
( set -C; cat "$PRIVATE/environment.json" > "$PRIVATE/environment.next" ) &&
  vim -Nu NONE -n -i NONE "$PRIVATE/environment.next" &&
  php -r 'exit(is_array(json_decode(file_get_contents($argv[1]), true)) ? 0 : 1);' "$PRIVATE/environment.next" &&
  mv "$PRIVATE/environment.next" "$PRIVATE/environment.json"
```

| 項目 | 内容 |
|---|---|
| APP_ENV、DEBUG、APP_FULL_BASE_URL | 本番は `production`、`false`、上記の正規HTTPS origin。独立した検証Hostは `staging`、`false`、承認したHTTPS origin。Cloud隔離試験は既存の `dev004-isolated`、`false`、ループバックのTLS vhost（例 `https://deploy.test:8443`）。役割を変更する目的で本番の環境名を書き換えない。 |
| APP_WWW_ROOT | 末尾スラッシュなしの絶対実体パス `$BASE/www/workbooks`。環境設定には変数を展開した文字列を記入する。Cakeの `App.wwwRoot` と非公開媒体の判定もこのディレクトリを使う。 |
| SECURITY_SALT | 生成済み64桁hex。検査は実際にCakeが採用したsaltとの一致も見る。 |
| OPERATION_CONTEXT_KEYS、OPERATION_CONTEXT_ACTIVE_KEY | 鍵リングの**JSONを表す文字列**と、その中にあるID。IDは英字開始・英数字と `_-` で32文字以内、各鍵は64桁hex。初期IDは `k1`。署名実装自身で全キーを検査する。 |
| OPERATION_CONTEXT_EPOCH、LEARNING_SESSION_EPOCH | 別々の16〜128文字の英数字・`_-`。通常更新で維持する。鍵ローテーション時は新旧鍵を全ワーカーに配布後にactiveを切り替え、有効な旧署名の期限を過ぎてから旧鍵を外す。復元時のepoch切替は復元手順の承認下で行う。 |
| DATABASE_URL | CakeのMySQL DSN。資格情報の予約文字をpercent encodeする。DBを `app_local.php` で管理する場合はこの項目を省略できる。deployはCakeが実際に構成したreader/writerを調べる。 |
| DB照合 | Cloud隔離試験は専用のMySQL 8、`dev004_sandbox` DB／ユーザー、TCP無効、`DEV004_MYSQL_SOCKET` に専用ソケット、DSNの `unix_socket` に同じパスを指定。`DEPLOY_DB_UUID` は管理者が承認したサーバーUUID。本番の読取検査には加えて `DEPLOY_DB_HOST`、`DEPLOY_DB_PORT`、`DEPLOY_DB_NAME`、`DEPLOY_DB_USER` を別途確認した構成台帳から記入する。UTCと5秒以内の時差も検査する。 |
| Google・メール・媒体など | Googleを使う環境だけ `MEMBER_GOOGLE_CLIENT_ID`、`MEMBER_GOOGLE_CLIENT_SECRET`、`MEMBER_GOOGLE_CALLBACK_URL`（正規origin＋`/account/login/callback`）を組で設定。通知には `EMAIL_TRANSPORT_DEFAULT_URL`、`OPERATIONS_NOTIFICATION_TO/FROM`、検証では受け口専用transport。媒体・規約・Session領域は `QUESTION_MEDIA_ROOT`、`MEMBER_POLICY_ROOT`、`MEMBER_LOGIN_SESSION_BASE` に公開外のパスを指定。機能別の残りの項目は [設定台帳](dev-021.md) を参照。 |

実サーバーの検証用コピーで `staging` を使う場合、オーナーは独立に確認した検証対象を `$PRIVATE/verification.json`（0600）に登録する。文字列項目は `checkout`（私有Git絶対パス）、`origin`（検証HTTPS）、`database`、`user`、`host`、`port`、`uuid`（検証MySQLのserver_uuid）。Unixソケットの場合だけ `socket` も指定する。本番用パス・正規Hostは拒否される。専用のDB・ユーザーと上位アクセス制限の実在を確認してから使用する。アプリの接続設定のコピーを承認記録にしない。

Web・CLI・cronは同じファイルをゲート判定前に読み、`putenv()` を通す。同名のプロセス設定とファイルの値が矛盾すれば起動を停止する。Cakeは `app.php`、続いて既存の `app_local.php` を読み込む。後者のDBやメール設定を温存し、二重指定する項目は環境変数を参照させる。PHPUnitは実設定から独立する。従来の開発用 `config/.env` はシェル用。配備にはdotenvやComposer Installerを使わない。

## 初回配備・日常更新

検証vhostを外部から隔離し、**上位の設定**で全書込みメソッドに503を返す。全Host・静的資産も含めて閉鎖できることを確認し、cron・ワーカーを停止、実行中処理を排出する。ここで整合バックアップを取得し、復元可能性を照合する。ゲートを閉じる主体と解除する主体は運用側。SSH越しの検証TLSには信頼済みの検証CAを用いる。

```sh
cd "$BASE/workbooks"
git fetch origin main
TARGET=$(git rev-parse refs/remotes/origin/main)
git log -1 --format='%H %s' "$TARGET"
PRIVATE="$BASE/.workbooks-private"
# オーナーが上の完全SHAを承認してから、その版のスクリプトを使用する
git show "${TARGET}:bin/deploy" > "$PRIVATE/deploy-$TARGET.py"
python3 "$PRIVATE/deploy-$TARGET.py" check "$TARGET"
python3 "$PRIVATE/deploy-$TARGET.py" dry-run "$TARGET"
```

配備専用checkoutは `main`、未コミット変更なし、fetch済みmain先端へのfast-forwardが条件。上の私有コピーはスクリプト自体が更新されるリリースにも使える。最初の管理版以降は、更新前のアプリで事前検査し、Git・依存反映後に更新済みアプリでDBと署名を再検査する。

`dry-run` はGitの旧・新SHA、実際の導入済み依存と対象lockの差、未適用migration ID、資産名、公開設定の追加・削除行数、対象キャッシュを表示する。既存の公開設定の本文は表示しない。DB履歴はSELECT、静的計画は `rsync --dry-run` を使う。初回と公開設定が変わる回だけ次を実行する。

```sh
python3 "$PRIVATE/deploy-$TARGET.py" review "$TARGET"
# dry-runで差が出たファイルだけを、記録していないSSH端末で確認する
vim -Nu NONE -n -i NONE -d "$PRIVATE/review/index.php.before" "$PRIVATE/review/index.php.after"
vim -Nu NONE -n -i NONE -d "$PRIVATE/review/.htaccess.before" "$PRIVATE/review/.htaccess.after"
```

候補のindexは非公開checkoutの既存フロントコントローラーを呼び、Composer・Cakeと復元時の排出を共有する。Rewriteは正規HostとHTTPSを静的配信前に検査し、私有パスを拒否する。既存設定が担う機能と候補が両立しない場合は停止し、上位の制限と候補を修正して再レビューする。

隔離試験は専用DBの実物を用い、CI応答のみを架空SHAに対応するテストデータに置き換える。[再現ランナー](../tests/Support/Deployment/run.sh) はCloudの既存MySQLランナーとApache 2.4 prefork／mod_phpを使用する。

以下のDB取得例は隔離MySQL専用。`$PRIVATE/client.cnf` には承認済み検証接続をエディタで設定し0600にする。コード・設定・媒体等も同じ整合点で保全し、読戻しを確認する。指定するSQLファイルは直近24時間以内の今回のバックアップ。秘密値やDSNをコマンド引数に入れない。

```sh
umask 077
mkdir -p "$PRIVATE/backups"
BACKUP="$PRIVATE/backups/$(date -u +%Y%m%dT%H%M%SZ)-dev004.sql"
( set -C; mysqldump --defaults-file="$PRIVATE/client.cnf" --single-transaction --no-tablespaces \
    --set-gtid-purged=OFF dev004_sandbox > "$BACKUP" ) && test -s "$BACKUP"
```

```sh
# 初回の例。変更する公開ファイル名を過不足なく明示する
python3 "$PRIVATE/deploy-$TARGET.py" apply "$TARGET" --window-confirmed --backup "$BACKUP" \
  --approve-public index.php .htaccess
# 通常回（公開設定差分なし）の実行形式
# python3 "$PRIVATE/deploy-$TARGET.py" apply "$TARGET" --window-confirmed --backup "$BACKUP"
bin/deploy status
```

`apply` は排他を取得し、同じSHAのGitHub Actions `ci.yml`／main push成功をGitHub APIで確認する。通信失敗・CI未完了・承認後の公開設定変更は停止条件。Git更新、lockからの `composer install --no-dev --no-scripts`、未適用migration、rsync、承認済み公開設定、Cakeのモデル・翻訳キャッシュの順に反映する。スモークはループバックで正規TLSを検証し、トップHTML、配備したCSSのバイト一致、私有パスの403を確認する。

rsyncの対象はGitにある `webroot/{css,img,js,vendor}` の許可形式のみ。シンボリックリンクや未知の形式は停止する。既存ファイルの削除は別途、対象と影響を特定してオーナーの承認を受ける。内容差のある資産だけを同期し、更新前と同じ秒でもmtimeを進める。Cakeの `Asset.timestamp=force` でCSS・JS・ブランド画像のURLが変わる。成功記録と処理中の段階は私有領域のJSONに残る。

## 確認、切戻し、cron

- **配備後**　`bin/deploy status` で最終成功UTC・SHA、DB履歴、資産と設定の差を確認する。書込み・ジョブの再開はオーナーが別途承認する。
- **異常終了**　書込み停止を維持する。`status` の最終段階、実行中の子プロセス、Git、依存、DB履歴とDDL、公開資産を照合する。MySQLの一部DDLは自動コミットされる。DBの自動rollbackやゲート解除は行わない。中途状態の補修・再開が承認された場合だけ、私有記録を退避して同じSHAで再度検査する。
- **切戻し**　静的ファイルだけの不整合も、承認した修正またはrevertコミットをmainでCIに通し、新たなfast-forwardとして配備する。DB・媒体復元が必要なら全入口を閉鎖し、整合バックアップと独立証跡を用いる [復元手順](dev-021.md)。旧版が新スキーマに対応することを確認する。
- **BUG-001**　通常Safariで配備前後のロゴ・CSSのURL、HTTP状態、MIME、表示を比較する。`status` の資産差、実DocumentRoot、共有キャッシュのクエリ処理を確認する。
- **BUG-002**　`check` のenvironment・signature・database、WebとCLIのPHP設定を照合する。GETで操作ID・文脈・CSRFの存在だけを確認し、そのフォームで演習第1問まで進める。Cookie・署名値を記録しない。実機原因は未確定。
- **cron**　将来はWebと同じ非公開checkout・私有設定・実行UIDで `cd /home/heibon-salaryman/workbooks && /確認済みの絶対パス/php bin/cake.php purge_guest_sessions` を呼ぶ。これは件数照会。定期起動にはスケジューラ側の排他と復元許可の保持が必要。本番cronはゲート実装・周期承認後に設定する。[ジョブ別条件](dev-021.md#ジョブ一覧と閉鎖手順)
