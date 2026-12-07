# シカクモの分離配置と更新

## 本番環境の公開前初期構築

オーナー承認後の順序は **本番初期構築 → アクセス制限下の本番確認 → 検証環境 → 運用基盤 → 総合テスト → サービスイン**。初期構築は `APP_ENV=production` のまま行い、`apply --bootstrap` は完了後も全入口を閉じた状態で終了する。退会・復元・会員受付などの既存ゲート解除、通知送信、実利用者への公開は別工程。正式公開後の通常配備は復元ゲート完成まで保留する。

正規originは `https://shikakumo.heibon-salaryman.com`、DBサーバーは `mysql3120.db.sakura.ne.jp`、DB名は `heibon-salaryman_workbooks`。オーナー報告では2026年12月7日のテストデータ削除後も、47業務表と `cake_migrations` の16履歴が残っている。初期構築はCakeのreader・writerで接続先、認証されたMySQLユーザー、UUID、UTC、48表の一覧とInnoDB、16履歴を照合し、各業務表を `SELECT 1 ... LIMIT 1` で検査する。欠落・追加・残存データ・未適用のmigrationがあれば停止する。DDL、データや履歴の削除、採番リセット、Seedは実行しない。既存のスキーマと制約はバックアップの復元先で照合する。

### DEV-021-2AB-REV03からの再開

オーナー報告では本番checkoutは `cb2fbbd`。旧候補の `check`、`dry-run`、`review` は完了し、`apply` は未実施。さくらの固定HTTPS接続先 `49.212.198.208` では証明書検証が成功し、ループバック経由は接続不可。候補の一時試験は `Require local` ありで403、なしで503、キャッシュヘッダーは `no-store`。正規HTTPSの14経路は上位閉鎖下で成功した。Apacheの認可が先に403を返す経路では、初期構築の503検査が停止する。

本番初期構築専用の `.htaccess` はApacheに届く全Host・パス・メソッドを常時503と `Cache-Control: no-store` で閉鎖する。エラー本文は固定で、PHP・静的配信・プレビューへの分岐を持たない。`bin/deploy` は正規HTTPSのHost・SNI・証明書検証と14経路の503・`no-store` 検査を前検査・適用中・適用完了前に行う。`/home/heibon-salaryman/www/.htaccess` にある対象限定の `RewriteOptions InheritDownBefore` と既存の上位閉鎖を保持し、nginx側の静的配信・キャッシュも含めて再照合する。

既存の `environment.json` とDBを使い、手順2の `init --prepare` と設定切替は省く。既存の暗号化アーカイブ・隔離復元証跡は、同じ整合点、閉鎖・writer停止の継続、ハッシュと取得日時を照合し、取得から24時間以内であれば再利用できる。期限外または整合性を確認できない場合は、手順1で取得と隔離復元をやり直す。mtimeだけの更新で期限を延ばさない。

新しいmain SHAの全回帰成功後、手順2でその版の `bin/deploy` を取り出し、手順3で旧承認と差分を保全して再承認する。新しい候補をレビューし、手順3のさくら互換性試験と全入口の閉鎖再確認を終えてから、オーナー承認済みの作業窓で適用する。

### 1. 保全・全入口の閉鎖

さくらのSSH端末で `sh` を使う。次は実施承認後に限る。既存コード、公開ファイル、DB、非公開媒体、`config/.env` と `config/app_local.php` を保全し、整合したバックアップを取得する。公開用 `index.php` と `.htaccess` は、既存の認証や事業者設定も含めて保存する。

```sh
umask 077
cd /home/heibon-salaryman/workbooks
PRIVATE=/home/heibon-salaryman/.workbooks-private
PUBLIC=/home/heibon-salaryman/www/workbooks
test -d "$PRIVATE" || mkdir -m 700 "$PRIVATE"
mkdir -p "$PRIVATE/backups"
CUTOVER="$PRIVATE/backups/$(date -u +%Y%m%dT%H%M%SZ)-bootstrap"
mkdir -m 700 "$CUTOVER" &&
  cp -p "$PUBLIC/index.php" "$PUBLIC/.htaccess" "$CUTOVER/" &&
  git rev-parse HEAD > "$CUTOVER/previous-head"
```

現行ファイルのいずれかが存在しない場合はその事実を記録する。上位の独立した制限で、正規Host・初期ドメイン・別名・直IP／別経路・HTTP/HTTPSについて外部からのアクセスを閉じる。CDNやnginxの静的直配信・キャッシュ、既存のPHP入口、API、管理、OAuth callbackを含める。cron・ワーカー・メール送信・手動DB作業を停止し、実行中の要求と接続を排出する。**別回線から未認証で**トップ・静的資産・直接PHP・APIと旧入口を確認する。作業端末から正規TLSに到達する固定経路には、全メソッド・全パスで `503` と `Cache-Control: no-store` を返す。単一URLの応答だけでは全入口閉鎖の証拠にしない。

さくらのアクセス制限機能、対象ディレクトリだけの上位Apache制御、提供元が実際に保証する許可IP制限を候補にできる。Apacheの `.htaccess` より先にnginx等がHTTPを完結させる構成は、その層にも閉鎖が必要。既存設定で成立するかは対象契約・vhost別に確認する。提供元の初期Hostや別名、静的直配信を閉じられない場合は適用を保留する。公衆回線側も検査する。

整合点でDBを取得する。接続情報は許可済みアカウントの `$PRIVATE/client.cnf`（0600）に非記録端末のエディタで設定する。

```sh
( set -C; mysqldump --defaults-file="$PRIVATE/client.cnf" --single-transaction --no-tablespaces \
    --set-gtid-purged=OFF heibon-salaryman_workbooks > "$CUTOVER/database.sql" ) &&
  test -s "$CUTOVER/database.sql"
```

DB・公開設定・コード・非公開媒体を同じ整合点の暗号化アーカイブにまとめ、`$PRIVATE/backups` 直下へ0600で置く。隔離した復元先へ読戻し・復号・復元を行い、表・制約・履歴・公開設定と媒体の復元結果を記録する。外部確認に使った別回線・全Host/別経路・対象パスと応答、writer停止/排出、未公開と実利用履歴なしの根拠、取得物と復元結果を `$PRIVATE/bootstrap-evidence.txt`（0600）に保存する。コマンドは記録とバックアップの現物を照合する。さくら側の全経路や復元操作そのものを確認するのはオーナーの工程。

### 2. 対象SHAと設定を準備

```sh
cd /home/heibon-salaryman/workbooks
umask 077
PRIVATE=/home/heibon-salaryman/.workbooks-private
git fetch origin main
TARGET=$(git rev-parse refs/remotes/origin/main)
git log -1 --format='%H %s' "$TARGET"
DEPLOY="$PRIVATE/deploy-$TARGET.php"
```

対象SHAと同一SHAのmain push CI（`checks`、`Full regression`）の成功をオーナーが確認し、その版を私有領域に取り出す。Git checkout、Composer、公開側を先に変更する必要はない。同一の配備CLIを取得済みなら `cmp` だけで照合する。

```sh
( set -C; git show "${TARGET}:bin/deploy" > "$DEPLOY" )
git show "${TARGET}:bin/deploy" | cmp -s - "$DEPLOY"
```

設定が未作成の場合のみ、次でドラフトを開く。`init --prepare` は既存値を引き継ぎ、欠落する初期値を補う。照合したドラフトは閉鎖した作業窓で有効化する。

```sh
php "$DEPLOY" init --prepare && vim -Nu NONE -n -i NONE "$PRIVATE/environment.next.json"
```

配備用checkoutは `main` で変更・未追跡ファイルがないことが条件。過去のmigrationが生成した未追跡の `config/Migrations/schema-dump-default.lock` がある場合は、実行中の処理がないことと生成元を照合し、承認後に私有バックアップへ退避する。追跡中のmigrationやDB内の履歴は変更しない。

| 必須項目 | 本番初期構築の入力 |
|---|---|
| `APP_ENV`、`DEBUG` | `production`、`false`。いずれもJSON文字列 |
| `APP_FULL_BASE_URL`、`APP_WWW_ROOT` | 上記の正規HTTPS originと `/home/heibon-salaryman/www/workbooks` |
| `SECURITY_SALT` | 来歴を確認した本番の64桁hex。露出済みの開発用saltは再利用しない |
| `OPERATION_CONTEXT_KEYS`、`OPERATION_CONTEXT_ACTIVE_KEY`、`OPERATION_CONTEXT_EPOCH` | 未設定との報告。既存値が別の供給経路にあれば先に照合。新規の場合はドラフトの鍵リング・有効ID・epochを使用 |
| `LEARNING_SESSION_EPOCH` | 署名epochと異なる値。旧ゲストCookieを失効させる切替はオーナー承認後に記録する |
| `DEPLOY_DB_HOST`、`DEPLOY_DB_NAME` | 上記の実サーバー名とDB名 |
| `DEPLOY_DB_PORT`、`DEPLOY_DB_USER`、`DEPLOY_DB_UUID` | 独立した管理記録で確認した `<ポート>`、`<ユーザー>`、`<server_uuid>` |

DBパスワードは既存 `app_local.php` に維持し、値の重複供給を避ける。Cake MySQLのtimezoneは `UTC`。既存のローカルsalt設定は、一致を確認して `env('SECURITY_SALT')` を参照させる。Web・CLI・cronに残る同名設定や `config/.env` の読み込みと矛盾すると起動を拒否する。ファイルの内容・実値は端末表示・履歴・ログ・GitHubに転記しない。旧salt・鍵・epochの変更は既存Cookie・フォーム・Sessionの失効と同時に承認する。旧ゲストSessionは `tmp/sessions/guest-practice` など実際の私有保存先を確認し、全入口の停止・排出後に退避する。旧Cookieを失効させ、必要な記録の保存期間後に承認済みの整理を行う。配備CLIはSessionファイルやAUTO_INCREMENTを変更しない。

```sh
php -r '$v=json_decode(file_get_contents($argv[1]),false,flags:JSON_THROW_ON_ERROR);
exit($v instanceof stdClass && !array_filter((array)$v,static fn($x)=>!is_string($x)) ? 0 : 1);' "$PRIVATE/environment.next.json" &&
  mv "$PRIVATE/environment.next.json" "$PRIVATE/environment.json"
```

### 3. オーナー承認・検査・適用

新しい承認を作る前に旧SHAの承認、差分とmanifest、旧証跡を私有領域に保全する。`bootstrap-started.json`、`deployment.json`、`success.json`、`service-in.json`、旧 `bootstrap-preview` のいずれかがある場合は、閉鎖したまま来歴と作業状態を照合する。開始済み記録のある作業は障害時の手順に従う。

```sh
(
  set -eu
  umask 077
  for record in bootstrap-started.json deployment.json success.json service-in.json bootstrap-preview; do
    if [ -e "$PRIVATE/$record" ] || [ -L "$PRIVATE/$record" ]; then
      printf '作業を保留して確認: %s\n' "$record" >&2
      exit 1
    fi
  done
  archive=$(mktemp -d "$PRIVATE/backups/bootstrap-before-$TARGET.XXXXXXXX")
  for item in bootstrap-approval.json review-bootstrap bootstrap-evidence.txt; do
    if [ -e "$PRIVATE/$item" ]; then
      cp -pR "$PRIVATE/$item" "$archive/"
    fi
  done
  printf '%s\n' "$archive"
)
```

保全後、`$PRIVATE/bootstrap-approval-$TARGET.next.json` を非記録の端末で新規作成する。承認は新しいSHA・実パス・正規origin・DBの独立照合結果・バックアップ現物・証跡・作業窓に紐づく。以下の固定文言は、それぞれの確認を終えた場合に記入する。値はいずれもJSON文字列。期限は作成時から24時間以内のUTC `YYYY-MM-DDTHH:MM:SSZ`。バックアップと証跡は取得から24時間以内のものを使う。SHA-256は私有端末で `openssl dgst -sha256 < "$BACKUP"` と同様に求めて記入する。

```sh
BACKUP="$PRIVATE/backups/<承認した暗号化アーカイブ名>"
umask 077
NEXT_APPROVAL="$PRIVATE/bootstrap-approval-$TARGET.next.json"
( set -C; : > "$NEXT_APPROVAL" ) && vim -Nu NONE -n -i NONE "$NEXT_APPROVAL"
```

```json
{
  "purpose": "pre-service-production-bootstrap",
  "target": "<承認した40桁SHA>",
  "checkout": "/home/heibon-salaryman/workbooks",
  "document_root": "/home/heibon-salaryman/www/workbooks",
  "origin": "https://shikakumo.heibon-salaryman.com",
  "db_host": "mysql3120.db.sakura.ne.jp",
  "db_name": "heibon-salaryman_workbooks",
  "db_port": "<ポート>",
  "db_user": "<承認したユーザー>",
  "db_uuid": "<承認したserver_uuid>",
  "site_state": "never-public-no-real-users",
  "writers": "blocked-and-drained",
  "backup_restore": "verified-in-isolation",
  "backup": "/home/heibon-salaryman/.workbooks-private/backups/<暗号化アーカイブ名>",
  "backup_sha256": "<アーカイブのSHA-256>",
  "evidence_sha256": "<bootstrap-evidence.txtのSHA-256>",
  "expires_at": "<作業窓終了のUTC日時>"
}
```

さくらの承認には任意項目 `probe_address` を追加し、独立に照合した文字列 `49.212.198.208` を記入する。一般には既定のループバックで正規TLSに到達できない場合に、照合済みのIPv4/IPv6を指定できる。接続先IPだけを固定し、SNI・Host・証明書を照合する。到達できる安全な経路がない場合は停止する。旧承認の保全と新JSONの内容を確認した後に `chmod 600 "$NEXT_APPROVAL" && mv "$NEXT_APPROVAL" "$PRIVATE/bootstrap-approval.json"` で有効化する。検査は私有の作業用ディレクトリに対象SHAのコードを展開し、現行の `vendor` と私有設定を使って起動する。現行checkoutに新しい検査コードがなくても、先にGitを更新せずに検査できる。

```sh
php "$DEPLOY" check --bootstrap "$TARGET" &&
  php "$DEPLOY" dry-run --bootstrap "$TARGET" &&
  php "$DEPLOY" review --bootstrap "$TARGET"
```

公開設定の差分を、端末に本文を流さず確認する。新しい `.htaccess` は常時閉鎖を構成する `Rewrite`・`Header`・`ErrorDocument` のみを設定する。既存の認証・Rewriteの役割を照合し、シカクモの閉鎖と他サイトへの影響を確認してから承認する。

```sh
# dry-runで差が出たファイルだけ実行する
vim -Nu NONE -n -i NONE -d "$PRIVATE/review-bootstrap/index.php.before" "$PRIVATE/review-bootstrap/index.php.after"
vim -Nu NONE -n -i NONE -d "$PRIVATE/review-bootstrap/.htaccess.before" "$PRIVATE/review-bootstrap/.htaccess.after"
```

#### さくらでの互換性再確認

`review --bootstrap` の直後に、同じSSH端末の `sh` で実行する。上位閉鎖と稼働中の公開設定を維持し、シカクモ配下の一時ディレクトリだけを使う。配置するのは無害なテキストと検査用 `.htaccess`。正規HTTPSで上位単独503、旧 `Require local` 相当の403、レビュー済み新候補のGET/POST 503と `no-store` を照合する。この試験は上位との共存を確認する。新候補単独の閉鎖は上位を無効にした隔離試験で検証する。試験フォルダの片付けを確認してから配備コマンドに進む。

```sh
(
  set -eu
  host=shikakumo.heibon-salaryman.com
  ip=49.212.198.208
  public=/home/heibon-salaryman/www/workbooks
  candidate="$PRIVATE/review-bootstrap/.htaccess.after"
  git show "${TARGET}:deployment/bootstrap-fence.template" | cmp -s - "$candidate"

  dir=$(mktemp -d "$public/rev03-probe.XXXXXXXX")
  trap 'rm -f "$dir/.htaccess" "$dir/check.txt"; rmdir "$dir"' EXIT
  trap 'exit 1' HUP INT TERM
  umask 022
  printf 'bootstrap compatibility probe\n' > "$dir/check.txt"
  chmod 755 "$dir"
  url="https://$host/${dir##*/}/check.txt"

  probe() {
    method=$1 expected=$2 phase=$3
    headers=$(curl -q --silent --show-error --max-time 15 --noproxy '*' \
      --resolve "$host:443:$ip" --request "$method" --header 'Cache-Control: no-cache' \
      --dump-header - --output /dev/null --write-out '\n%{http_code}' "$url?rev03=$phase-$method")
    code=$(printf '%s\n' "$headers" | tail -n 1)
    printf '%s %s HTTP %s\n' "$phase" "$method" "$code"
    test "$code" = "$expected"
    if [ "$expected" = 503 ]; then
      printf '%s\n' "$headers" | grep -Eiq '^Cache-Control:[[:space:]]*([^,]*,[[:space:]]*)*no-store([,[:space:]]|$)'
    fi
  }

  probe GET 503 parent
  printf 'Require local\n' > "$dir/.htaccess"
  probe GET 403 legacy
  cat "$candidate" > "$dir/.htaccess"
  probe GET 503 candidate
  probe POST 503 candidate
)
```

別回線から正規・初期・別名Host、HTTP/HTTPS、直IP、直接PHP、静的ファイル、APIの閉鎖と、既存ブログのトップが200であることも確認する。正規HTTPSの14経路は `check --bootstrap` で再確認する。その他のHostや層も、閉鎖と実データを返さないことをそれぞれ照合する。未一致や500があれば上位閉鎖を維持して適用を保留する。

```sh
# 両方に差がある場合。実際に変わるファイルだけを列挙する
php "$DEPLOY" apply --bootstrap "$TARGET" --window-confirmed --backup "$BACKUP" \
  --approve-public index.php .htaccess &&
  bin/deploy status
```

差がない場合は `--approve-public` を省く。開始後の `bootstrap-started.json` で同じ初期構築の再実行を拒否する。完了は `success.json` の `mode=bootstrap` とSHA、途中段階は `deployment.json` で確認する。異常時は全閉鎖を継続し、実行中の子処理がないこと、停止段階、Git、公開ファイル、設定、DB履歴を記録する。記録を退避して同じコマンドを再実行する手順は用意していない。オーナー承認のもとで前進修正または整合バックアップへの復旧を別途レビューする。完了後も開始・完了の両記録を外部に保全する。正式なサービスイン判断時は `$PRIVATE/service-in.json` を別工程で残し、データが空になっても初期構築に戻さない。

### 4. アクセス制限下の確認

初期構築後も独立した上位閉鎖と候補側の常時閉鎖を保持する。プレビューは無効。アクセス制限下の本番確認は、許可された担当者を識別できる方式と、全別名・静的直配信・直接PHP・APIを含む閉鎖の検証を別工程で承認してから行う。Web側の実行UID、0700/0600の非公開設定の読込み権限、`tmp`・`logs` の書込み権限は実機未検証として残す。CLIの `check` や `status` の成功はPHPモジュール側の権限を保証しない。

現行DBに問題・管理アカウントのデータはない。トップ・資格検索の表示、演習開始・回答・解説・結果、管理者の認証成功は独立した架空データ環境で試験する。実環境でデータを投入したり書込み制限を変更したりする必要があれば別のオーナー承認を得る。BUG-001/002の実配備判定は、そこでの実機確認まで保留する。

## 検証環境の構築・更新

DEV-021-STG01 は次の構成で運用する。配備には `--bootstrap` を付けずに従来の6コマンドを使う。

| 用途 | 実配置 |
|---|---|
| 正規URL | `https://staging-shikakumo.heibon-salaryman.com` |
| Git・Cake・Composer | `/home/heibon-salaryman/staging.workbooks` |
| HTTPSのDocumentRoot | `/home/heibon-salaryman/www/staging.workbooks` |
| 非公開設定・配備記録 | `/home/heibon-salaryman/.staging.workbooks-private` |
| DB | `heibon-salaryman_workbooks_stg` |
| 環境設定 | `APP_ENV=staging`、`DEBUG=false` |
| 手元の開発 | 環境指定省略で `ROOT/webroot/` |

## 実機を調べる

次は参照のみ。SSHでPOSIXシェル（さくらで必要なら最初に `sh`）を使う。ブラウザのphpinfoや設定ファイルの一括表示は使わない。

```sh
cd /home/heibon-salaryman/staging.workbooks
pwd -P
git status --short --branch
ls -ld . ../www/staging.workbooks ../www/staging.workbooks/index.php ../www/staging.workbooks/.htaccess
command -v php composer rsync curl git diff
php -v
php -m
composer --version
composer check-platform-reqs --no-dev --no-plugins
mysql --version
curl --version
df -Pk . ../www/staging.workbooks
```

管理画面で正規Host・追加Hostの実DocumentRoot、TLS、PHP版・SAPIを突き合わせる。検証HostでApache 2.4のRewrite、Options、Require、DirectoryIndexと上位階層のアクセス制限を確認する。実機でCLIとWebに必要な拡張、同一私有ファイルの読取、Session設定変更・flock・rename・fsyncの可否を確かめる。特に `session.save_path` の変更不能な固定はゲストSession切替を妨げる。既存の `index.php` や `.htaccess` は非記録のSSH端末でローカルエディタを使って確認する。認証・事業者指定ディレクティブの移設先を確定してから候補を承認する。

## 検証環境の初回設定

配備にはLinuxまたはFreeBSDのPHP 8.3以上のCLIと対象lockの全拡張、Composer 2、Git、rsync、curl、標準の `diff` を使う。PHP CLIで `proc_open` と、私有領域で `flock`・`fsync`・同一ファイルシステム内の `rename` が使えることを検証する。PHPのファイルAPI、FreeBSD標準の `diff -a`、引数配列での外部コマンド起動を使用する。さくらではWeb・CLIともPHP 8.3.37、Webはモジュールモード。Composer 2.11.3、rsync 3.2.3、curl 7.80.0、MySQLクライアント8.0.35、サーバー8.0.46を確認済み。配備時のPython実行や追加インストールは不要。PHPの場所が複数ある場合は、承認したPHPを最初に解決する `PATH` をCLI・Composer・cronそれぞれで確認する。

初回はDEV-021-STG01を含む承認済みmainコミットを使う。管理画面で正規URLのDocumentRootとTLSを設定し、検証専用のDBとアカウントを準備する。既存サイトの切替準備は後述の手順に従う。[初回移行](#既存サイトの初回移行)

```sh
umask 077
mkdir -p /home/heibon-salaryman/www/staging.workbooks
git clone --branch main https://github.com/hitosh308/workbooks.git /home/heibon-salaryman/staging.workbooks
cd /home/heibon-salaryman/staging.workbooks
mkdir -p logs tmp/cache/models tmp/cache/persistent tmp/cache/views tmp/sessions
composer install --no-dev --prefer-dist --no-interaction --no-scripts
bin/deploy init
PRIVATE=/home/heibon-salaryman/.staging.workbooks-private
ls -ld "$PRIVATE" "$PRIVATE/environment.json"
```

`init` は所有者専用のディレクトリ（0700）と新規ファイル（0600）を作る。saltと鍵を各32バイト、独立した2つのepochを各16バイトの暗号学的乱数から生成し、直接ファイルへ保存する。既存ファイルがあれば停止する。既存データのある環境では既存鍵の来歴と移行・失効範囲を先に確認する。STEP1で露出した開発用saltの廃止・影響範囲・他環境での再利用有無はオーナー確認事項とし、実値の採取・転記を行わない。

`environment.json` は**文字列から文字列へのJSONオブジェクト**。初回の `init` は `staging`、`DEBUG=false`、正規URL、DocumentRootを設定する。接続情報は非公開で追記する。更新時はコピーを私有領域で編集し、形式を確認して同じディレクトリ内でrenameする。作業中はWebとcronの書込みを停止する。

```sh
cd /home/heibon-salaryman/staging.workbooks
PRIVATE=/home/heibon-salaryman/.staging.workbooks-private
umask 077
( set -C; cat "$PRIVATE/environment.json" > "$PRIVATE/environment.next" ) &&
  vim -Nu NONE -n -i NONE "$PRIVATE/environment.next" &&
  php -r 'exit(is_array(json_decode(file_get_contents($argv[1]), true)) ? 0 : 1);' "$PRIVATE/environment.next" &&
  mv "$PRIVATE/environment.next" "$PRIVATE/environment.json"
```

| 項目 | 内容 |
|---|---|
| APP_ENV、DEBUG、APP_FULL_BASE_URL | `staging`、`false`、`https://staging-shikakumo.heibon-salaryman.com`。 |
| APP_WWW_ROOT | `/home/heibon-salaryman/www/staging.workbooks`。Cakeの `App.wwwRoot` と非公開媒体の判定もこのディレクトリを使う。 |
| SECURITY_SALT | 生成済み64桁hex。検査は実際にCakeが採用したsaltとの一致も見る。 |
| OPERATION_CONTEXT_KEYS、OPERATION_CONTEXT_ACTIVE_KEY | 鍵リングの**JSONを表す文字列**と、その中にあるID。IDは英字開始・英数字と `_-` で32文字以内、各鍵は64桁hex。初期IDは `k1`。署名実装自身で全キーを検査する。 |
| OPERATION_CONTEXT_EPOCH、LEARNING_SESSION_EPOCH | 別々の16〜128文字の英数字・`_-`。通常更新で維持する。鍵ローテーション時は新旧鍵を全ワーカーに配布後にactiveを切り替え、有効な旧署名の期限を過ぎてから旧鍵を外す。復元時のepoch切替は復元手順の承認下で行う。 |
| DATABASE_URL | `heibon-salaryman_workbooks_stg` を指定したCakeのMySQL DSN。資格情報の予約文字をpercent encodeする。DBを非公開checkoutの `config/app_local.php` で管理する場合はこの項目を省略できる。Cakeはreader/writer両方のDB名を起動時に照合する。 |
| Google・メール・媒体など | Googleを使う環境だけ `MEMBER_GOOGLE_CLIENT_ID`、`MEMBER_GOOGLE_CLIENT_SECRET`、`MEMBER_GOOGLE_CALLBACK_URL`（正規origin＋`/account/login/callback`）を組で設定。通知には `EMAIL_TRANSPORT_DEFAULT_URL`、`OPERATIONS_NOTIFICATION_TO/FROM`、検証では受け口専用transport。媒体・規約・Session領域は `QUESTION_MEDIA_ROOT`、`MEMBER_POLICY_ROOT`、`MEMBER_LOGIN_SESSION_BASE` に公開外のパスを指定。機能別の残りの項目は [設定台帳](dev-021.md) を参照。 |

オーナーは上位アクセス制限と検証DBの接続情報を独立に確認する。`$PRIVATE/verification.json`（0600）に、文字列で `checkout`（`/home/heibon-salaryman/staging.workbooks`）、`origin`（`https://staging-shikakumo.heibon-salaryman.com`）、`database`（`heibon-salaryman_workbooks_stg`）、`user`、`host`、`port`、`uuid`（検証MySQLの `server_uuid`）を登録する。Unixソケットの場合は `socket` も指定する。

MySQLのグローバル既定値は `SYSTEM`（JST）のまま利用できる。Cakeの `Datasources.default.timezone` は `UTC` を維持する。DSNで上書きする場合も `timezone=UTC` を指定する。CakeのMySQLドライバは接続時にUTCオフセットを設定するため、名前付きタイムゾーン表の追加は不要。検査はreaderとwriterそれぞれでDB・サーバーUUID・セッションのUTC・時刻差（5秒以下）を確認する。グローバルな `SET GLOBAL time_zone` は不要。

Web・CLI・cronは同じファイルをゲート判定前に読み、`putenv()` を通す。同名のプロセス設定とファイルの値が矛盾すれば起動を停止する。Cakeは `app.php`、続いて既存の `app_local.php` を読み込む。後者のDBやメール設定を温存し、二重指定する項目は環境変数を参照させる。PHPUnitは実設定から独立する。従来の開発用 `config/.env` はシェル用。配備にはdotenvやComposer Installerを使わない。

## 既存サイトの初回移行

新コードは分離配置を検知すると、起動時に私有設定を必須とする。先に稼働中のcheckoutを更新したり、公開側の `index.php` を差し替えたりすると、設定の欠落や権限不一致で起動が止まる。

1. 稼働中の入口と設定を維持したまま、別の私有checkout・DocumentRoot・DB・検証Hostを準備する。現行SHA、公開側の `index.php`／`.htaccess`、私有設定、DB、媒体、Sessionの保全と復元手順を確認する。設定やバックアップの実値は私有領域だけで扱う。
2. 検証用コピーで `init` する。現行のsalt・鍵・epochが有効なら維持し、用途を確認したうえで未設定項目を生成値で補う。さくら実機で未設定の署名3項目は `OPERATION_CONTEXT_KEYS`、`OPERATION_CONTEXT_ACTIVE_KEY`、`OPERATION_CONTEXT_EPOCH`。既存の `config/.env` と `config/app_local.php` は0600のまま保全する。既存フォームやSessionへの影響を確認し、別作業として承認する。
3. 候補の `environment.json` を完成させ、実体パス・権限・WebとCLIの実行UID・DB・UTCを確認する。既存の `app_local.php` の設定と照合し、WebのApacheモジュール、CLI、cron相当の環境で同じ値が読み込まれることを確認する。既存の認証やRewriteを差分レビューに含める。
4. 検証用コピーで `check`、`dry-run`、`review`、`apply`、`status` をリハーサルし、正規Hostでトップ・静的資産・私有パス拒否・ゲスト演習の第1問を確認する。異常時は書込み停止を維持し、旧コードと旧公開設定を組で戻す。DBの互換性が崩れた場合は整合バックアップからの承認済み復元手順を使う。
5. 正式公開後の実サイトの切替は復元ゲート完成後に別途承認する。停止窓で全入口を閉鎖・排出し、先に完成済み私有設定と権限を配備する。次に私有コード・依存・DBを同期し、候補が起動できる状態で公開側を切り替える。スモークと切戻し条件を確認してから入口を開く。

## 共有サーバーでのHTTPS検査

既定は `--resolve 正規検証Host:ポート:127.0.0.1`。さくらの共有サーバーでループバックが対象TLS vhostに到達しない場合は、オーナーが当該検証Hostの承認済み接続先を調べ、`staging` の `verification.json` に文字列 `probe_address` としてIPv4またはIPv6を固定できる。接続先だけを変更し、URL・SNI・Host・証明書検証・書込み503・私有パス403の条件は維持する。候補の `Require local` と上位のアクセス制限を満たす経路で `check` からやり直す。

curl 7.80.0の `-q`、`--resolve`、`--noproxy`、`--max-time`、`--request`、`--output`、`--write-out`、`--fail`、`--silent`、`--show-error` を使う。リダイレクト追従、DNSへの自動フォールバック、証明書検証の無効化は行わない。共有サーバー内で制限を保った到達経路を提供できない場合は `apply` を保留し、ローカルTLS vhostを提供できる独立した検証環境で回帰試験を行う。

## 初回配備・日常更新

検証vhostを外部から隔離し、**上位の設定**で全書込みメソッドに503を返す。全Host・静的資産も含めて閉鎖できることを確認し、cron・ワーカーを停止、実行中処理を排出する。ここで整合バックアップを取得し、復元可能性を照合する。ゲートを閉じる主体と解除する主体は運用側。SSH越しの検証TLSには信頼済みの検証CAを用いる。

```sh
cd /home/heibon-salaryman/staging.workbooks
git fetch origin main
TARGET=$(git rev-parse refs/remotes/origin/main)
git log -1 --format='%H %s' "$TARGET"
PRIVATE=/home/heibon-salaryman/.staging.workbooks-private
# オーナーが上の完全SHAを承認してから、その版のスクリプトを使用する
umask 077
git show "${TARGET}:bin/deploy" > "$PRIVATE/deploy-$TARGET.php"
php "$PRIVATE/deploy-$TARGET.php" check "$TARGET"
php "$PRIVATE/deploy-$TARGET.php" dry-run "$TARGET"
```

配備専用checkoutは `main`、未コミット変更なし、fetch済みmain先端へのfast-forwardが条件。上の私有コピーはスクリプト自体が更新されるリリースにも使える。最初の管理版以降は、更新前のアプリで事前検査し、Git・依存反映後に更新済みアプリでDBと署名を再検査する。

`dry-run` はGitの旧・新SHA、実際の導入済み依存と対象lockの差、未適用migration ID、資産名、公開設定の追加・削除行数、対象キャッシュを表示する。既存の公開設定の本文は表示しない。DB履歴はSELECT、静的計画は `rsync --dry-run` を使う。初回と公開設定が変わる回だけ次を実行する。

```sh
php "$PRIVATE/deploy-$TARGET.php" review "$TARGET"
# dry-runで差が出たファイルだけを、記録していないSSH端末で確認する
vim -Nu NONE -n -i NONE -d "$PRIVATE/review/index.php.before" "$PRIVATE/review/index.php.after"
vim -Nu NONE -n -i NONE -d "$PRIVATE/review/.htaccess.before" "$PRIVATE/review/.htaccess.after"
```

検証用 `deployment/staging-index.php` は公開側の `index.php` として配備される。検証用DocumentRootと非公開設定を照合してから検証checkoutの `webroot/index.php` を呼び、Composer・Cakeと復元時の排出を共有する。Rewriteは正規HostとHTTPSを静的配信前に検査し、私有パスを拒否する。既存設定が担う機能と候補が両立しない場合は停止し、上位の制限と候補を修正して再レビューする。

隔離試験は専用DBの実物を用い、CI応答は架空SHAに対応するテストデータに置き換える。DEV-021-STG01は `DEPLOY_TEST_MODE=staging` で実行し、一時ディレクトリとループバックのTLSポートを使う。再現ランナーはCloudの既存MySQLランナーとApache 2.4 prefork／mod_phpを使用する。MySQL 8.0.46とJSTの既定値を試す場合は、隔離MySQLの `WORKBOOKS_MYSQL_ROOT` を指定し、`DEPLOY_TEST_MYSQL_VERSION=8.0.46 DEPLOY_TEST_MYSQL_ZONE=SYSTEM TZ=Asia/Tokyo` を設定する。PHP 8.3では、同じ版のモジュールを `DEPLOY_TEST_PHP_MODULE` に指定する。[再現ランナー](../tests/Support/Deployment/run.sh)

以下はDEV-021-STG01の隔離MySQLでの取得例。実機は既定の暗号化・復元確認の手順で、DBとコード・設定・媒体を同じ整合点で保全する。配備で指定するバックアップは取得から24時間以内とする。`$PRIVATE/client.cnf`（0600）に対象の検証接続を設定し、秘密値やDSNはコマンド引数に出さない。[バックアップ手順](dev-021.md#step2の配備更新戻し方)

```sh
umask 077
mkdir -p "$PRIVATE/backups"
BACKUP="$PRIVATE/backups/$(date -u +%Y%m%dT%H%M%SZ)-staging.sql"
( set -C; mysqldump --defaults-file="$PRIVATE/client.cnf" --single-transaction --no-tablespaces \
    --set-gtid-purged=OFF heibon-salaryman_workbooks_stg > "$BACKUP" ) && test -s "$BACKUP"
```

```sh
# 初回の例。変更する公開ファイル名を過不足なく明示する
php "$PRIVATE/deploy-$TARGET.php" apply "$TARGET" --window-confirmed --backup "$BACKUP" \
  --approve-public index.php .htaccess
# 通常回（公開設定差分なし）の実行形式
# php "$PRIVATE/deploy-$TARGET.php" apply "$TARGET" --window-confirmed --backup "$BACKUP"
bin/deploy status
```

`apply` は排他を取得し、同じSHAのGitHub Actions `ci.yml`／main push成功をGitHub APIで確認する。通信失敗・CI未完了・承認後の公開設定変更は停止条件。Git更新、lockからの `composer install --no-dev --no-scripts`、未適用migration、rsync、承認済み公開設定、Cakeのモデル・翻訳キャッシュの順に反映する。スモークは事前に固定した経路で正規TLSを検証し、トップHTML、配備したCSSのバイト一致、私有パスの403を確認する。

rsyncの対象はGitにある `webroot/{css,img,js,vendor}` の許可形式のみ。シンボリックリンクや未知の形式は停止する。既存ファイルの削除は別途、対象と影響を特定してオーナーの承認を受ける。内容差のある資産だけを同期し、更新前と同じ秒でもmtimeを進める。Cakeの `Asset.timestamp=force` でCSS・JS・ブランド画像のURLが変わる。成功記録と処理中の段階は私有領域のJSONに残る。

## 確認、切戻し、cron

- **配備後**　`bin/deploy status` で最終成功UTC・SHA、DB履歴、資産と設定の差を確認する。書込み・ジョブの再開はオーナーが別途承認する。
- **異常終了**　書込み停止を維持する。`status` の最終段階、実行中の子プロセス、Git、依存、DB履歴とDDL、公開資産を照合する。MySQLの一部DDLは自動コミットされる。DBの自動rollbackやゲート解除は行わない。中途状態の補修・再開が承認された場合だけ、私有記録を退避して同じSHAで再度検査する。
- **切戻し**　静的ファイルだけの不整合も、承認した修正またはrevertコミットをmainでCIに通し、新たなfast-forwardとして配備する。DB・媒体復元が必要なら全入口を閉鎖し、整合バックアップと独立証跡を用いる [復元手順](dev-021.md)。旧版が新スキーマに対応することを確認する。
- **BUG-001**　通常Safariで配備前後のロゴ・CSSのURL、HTTP状態、MIME、表示を比較する。`status` の資産差、実DocumentRoot、共有キャッシュのクエリ処理を確認する。
- **BUG-002**　`check` のenvironment・signature・database、WebとCLIのPHP設定を照合する。GETで操作ID・文脈・CSRFの存在だけを確認し、そのフォームで演習第1問まで進める。Cookie・署名値を記録しない。実機原因は未確定。
- **検証環境のcron**　Webと同じ非公開設定・実行UIDで `cd /home/heibon-salaryman/staging.workbooks && /確認済みの絶対パス/php bin/cake.php purge_guest_sessions` を呼ぶ。これは件数照会。定期起動にはスケジューラ側の排他と復元許可の保持が必要。[ジョブ別条件](dev-021.md#ジョブ一覧と閉鎖手順)

## 正式公開後の通常デプロイ（未解禁）

通常の本番 `check` と `apply` は復元ゲート未実装のため拒否する。公開前の開始・完了記録を維持し、本番で `--bootstrap` を通常更新に再利用しない。運用基盤、全入口の停止・復元、会員・退会・外部サービスの受入と、オーナーの公開承認を別工程で確認する。[DEV-021の公開条件](dev-021.md)

本番cronはゲート実装・周期承認後に設定する。件数照会にはWebと同じ非公開checkout・私有設定・実行UIDで `cd /home/heibon-salaryman/workbooks && /確認済みの絶対パス/php bin/cake.php purge_guest_sessions` を呼ぶ。[ジョブ別条件](dev-021.md#ジョブ一覧と閉鎖手順)
