# シカクモの分離配置と更新

## 本番環境の公開前初期構築

本番の初回配備は完了した。親・子の二重閉鎖を維持し、HTTP 503を確認済み。正式公開は未実施。D21-01でさくらのレンタルサーバ スタンダードをMVPの正式な本番とし、D21-02P（2026年12月8日）でゲスト先行・会員第2段階を承認した。GUEST03のゲスト専用経路は実機受入前。現行稼働コードでの本番通常配備は **BLOCKED**。[ゲスト先行公開の設計](dev-021-guest-release.md) · [現在の環境と次回作業](dev-021.md#現在の環境と次回作業)

### 本番初回配備の実績

事業オーナーの報告では、2026年12月7日13:53:07 JSTに初回配備が成功した。配備SHAは `d19d51229f3008a365a6ee0d8c61c6749484521a`。DBは48表（業務表47表と `cake_migrations`）、migration履歴16件で、業務データはない。暗号化バックアップの取得、隔離環境でのDB・ファイル復元試験、初回配備の開始・成功記録の外部保全は完了している。Web・CLIと閉鎖の実機確認結果は[アクセス制限下の確認](#4-アクセス制限下の確認)を参照する。

### 初回配備前の記録と手順

以下の履歴と手順1〜3は、初回配備の記録として残す。当初の計画は **本番初期構築 → アクセス制限下の本番確認 → 検証環境 → 運用基盤 → 総合テスト → サービスイン**。初回配備は一度限りで、完了後は再実行しない。`apply --bootstrap` は `APP_ENV=production` のまま全入口を閉じて終了する。退会・復元・会員受付などのゲート解除、通知送信、実利用者への公開は別工程とする。

正規originは `https://shikakumo.heibon-salaryman.com`、DBサーバーは `mysql3120.db.sakura.ne.jp`、DB名は `heibon-salaryman_workbooks`。オーナー報告では2026年12月7日のテストデータ削除後も、47業務表と `cake_migrations` の16履歴が残っている。初期構築はCakeのreader・writerで接続先、認証されたMySQLユーザー、UUID、UTC、48表の一覧とInnoDB、16履歴を照合し、各業務表を `SELECT 1 ... LIMIT 1` で検査する。欠落・追加・残存データ・未適用のmigrationがあれば停止する。DDL、データや履歴の削除、採番リセット、Seedは実行しない。既存のスキーマと制約はバックアップの復元先で照合する。

DEV-021-2AB-REV03の初回配備前には、本番checkout `cb2fbbd` で旧候補の `check`、`dry-run`、`review` を終え、`apply` 前の状態だった。さくらの固定HTTPS接続先 `49.212.198.208` では証明書検証が成功し、ループバック経由は接続不可だった。候補の一時試験は `Require local` ありで403、なしで503、キャッシュヘッダーは `no-store`。正規HTTPSの14経路は上位閉鎖下で成功した。Apacheの認可が先に403を返す経路では、初期構築の503検査が停止する。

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

初回配備後のオーナー報告では、PHP・Composerの実行、Web・CLIの実行UIDの一致、非公開設定の読込み、`tmp`・`logs` への書込みを確認済み。正規DocumentRootと正規originの一致、SSL検証、HTTP 503も確認済み。親・子の二重閉鎖を維持し、プレビューは無効とする。アクセス制限下で本番アプリを確認する場合は、許可された担当者を識別できる方式と、全別名・静的直配信・直接PHP・APIを含む閉鎖の検証を別工程で承認する。

本番初回配備時のDBには問題・管理アカウントのデータはなかった。トップ・資格検索の表示、演習開始・回答・解説・結果、管理者の認証成功は独立した架空データ環境で試験する。実環境でデータを投入したり書込み制限を変更したりする必要があれば別のオーナー承認を得る。BUG-001/002の実配備判定は、そこでの実機確認まで保留する。

## 検証環境の構築・更新

2026年12月8日時点で、検証環境はBasic認証を維持し、STG-J06の範囲でオーナー限定稼働中。配備SHAは `ada5193e`。STG01〜03の検証構成にはSTG-J04の受入条件を適用する。[実機配備・動作確認](#検証環境の実機配備動作確認) · [検証配備・運用の条件](#検証配備運用の条件)配備には `init`、`check`、`dry-run`、`review`、`apply`、`status` を使う。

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

管理画面で正規Host・追加Hostの実DocumentRoot、TLS、PHP版・SAPIを突き合わせる。検証HostでApache 2.4のRewrite、Options、AuthConfig、Headersと親階層の継承を確認する。実機でCLIとWebに必要な拡張、同一私有ファイルの読取、Session設定変更・flock・rename・fsyncの可否を確かめる。特に `session.save_path` の変更不能な固定はゲストSession切替を妨げる。既存の `index.php` や `.htaccess` は非記録のSSH端末でローカルエディタを使って確認する。

## 検証環境の初回設定

配備にはLinuxまたはFreeBSDのPHP 8.3以上のCLIと対象lockの全拡張、Composer 2、Git、rsync、curl、標準の `diff` を使う。PHP CLIで `proc_open` と、私有領域で `flock`・`fsync`・同一ファイルシステム内の `rename` が使えることを検証する。PHPのファイルAPI、FreeBSD標準の `diff -a`、引数配列での外部コマンド起動を使用する。さくらではWeb・CLIともPHP 8.3.37、Webはモジュールモード。Composer 2.11.3、rsync 3.2.3、curl 7.80.0、MySQLクライアント8.0.35、サーバー8.0.46を確認済み。配備時のPython実行や追加インストールは不要。PHPの場所が複数ある場合は、承認したPHPを最初に解決する `PATH` をCLI・Composer・cronそれぞれで確認する。

初回は全回帰が成功した承認済みmainコミットを使う。既存のさくら共有MySQLの個別承認を実装したDEV-021-STG02を含む版を選ぶ。管理画面で正規URLのDocumentRootとTLSを設定し、既存の検証専用DBとアカウントを照合する。[検証配備・運用の条件](#検証配備運用の条件) · [初回移行](#既存サイトの初回移行)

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
| ログ・媒体・規約・Session | Cakeのログは検証checkoutの `logs/`、ゲストと標準Sessionは `tmp/sessions/`、媒体・規約・ログインSessionは `$PRIVATE/media`、`$PRIVATE/policies`、`$PRIVATE/sessions` に限定する。各ディレクトリは実体パスで0700。標準SessionのCookie名は `workbooks_staging`、アプリのCookieは各Hostに限定する。 |
| 外部サービス | Google SSO、通知の実送信、GA4、アフィリエイトの実案件は無効。メールはCakeのDebug transportに固定する。接続試験はオーナーが専用クライアント、受け口、計測先、架空案件を承認した別の隔離試験で行う。 |

オーナーは上位アクセス制限と検証DBの接続情報を独立に確認する。`$PRIVATE/verification.json`（0600）に、文字列で `checkout`（`/home/heibon-salaryman/staging.workbooks`）、`origin`（`https://staging-shikakumo.heibon-salaryman.com`）、`database`（`heibon-salaryman_workbooks_stg`）、`user`、`host`、`port`、`uuid`（検証MySQLの `server_uuid`）を登録する。Unixソケットの場合は `socket` も指定する。

既定は独立したMySQLへの接続と厳密なDB単位のGRANT。DB管理者は、検証スキーマだけに必要な操作権限を持つ専用ユーザーを用意する。グローバル権限、追加DBの権限、ロール、権限委譲は付与しない。MySQL 8の `partial_revokes=OFF` ではDB名中の `_` と `%` をバックスラッシュでエスケープする。`partial_revokes=ON` ではDB名をそのまま指定する。起動時にreader/writerそれぞれの接続設定を確認し、接続後にDB名・UUID・認証済みユーザーを照合する。配備時には付与範囲も検査する。既知の本番DBホスト、その別名、または本番UUIDを指定する構成には、以下の個別承認が必要。[MySQL 8.0 GRANT](https://dev.mysql.com/doc/refman/8.0/en/grant.html)

既存の `environment.json` がある場合、鍵は保ったまま `mkdir -m 700` で不足する `media`、`policies`、`sessions`、`backups` を `$PRIVATE` 配下に作る。既存の `logs/` と `tmp/sessions/` の実体・所有者・0700を照合する。STG-J02により本番・検証のOSアカウント共用を許容する。checkout・公開先・非公開領域、設定、DB認証情報、署名鍵・salt・epoch、Session、媒体、規約、ログ、バックアップを環境別に管理する。非公開ディレクトリは0700、非公開ファイルは0600とし、検証は原則として架空データを使用する。外部サービスの本番接続は検証で無効にし、接続試験には承認済みの検証専用先を使う。実機ではWeb・CLI・cronのUIDと管理権限、必要な読取り・書込み権限を照合する。同一UIDのプロセスには両環境の所有者権限が及ぶため、環境をまたぐ読取り・変更を防ぎ切れない残存リスクがある。

MySQLのグローバル既定値は `SYSTEM`（JST）のまま利用できる。Cakeの `Datasources.default.timezone` は `UTC` を維持する。DSNで上書きする場合も `timezone=UTC` を指定する。CakeのMySQLドライバは接続時にUTCオフセットを設定するため、名前付きタイムゾーン表の追加は不要。検査はreaderとwriterそれぞれでDB・サーバーUUID・セッションのUTC・時刻差（5秒以下）を確認する。グローバルな `SET GLOBAL time_zone` は不要。

Web・CLI・cronは同じファイルをゲート判定前に読み、`putenv()` を通す。同名のプロセス設定とファイルの値が矛盾すれば起動を停止する。Cakeは `app.php`、続いて既存の `app_local.php` を読み込む。後者で設定済みの検証DB接続は使用できる。検証環境用の外部サービス停止とCookie・Session境界はCake設定の読込み後に適用する。PHPUnitは実設定から独立する。

### さくら共有MySQLの個別承認

STG-J03・J04に従い、本番と検証で既存のMySQLサーバーを共用し、DB名と認証情報を環境ごとに分ける。対象はオーナー報告のMySQL 8.0.46、`mysql3120.db.sakura.ne.jp` または事業者提供の別名 `mysql80.heibon-salaryman.sakura.ne.jp`、TCP 3306、STG02で固定したUUID `a8cb78c3-e172-11f1-a547-5254008f6afc`。検証DBと接続ユーザーはともに `heibon-salaryman_workbooks_stg`、実認証アカウントは `heibon-salaryman_workbooks_stg@%`。本番DB `heibon-salaryman_workbooks` と復元試験DB `heibon-salaryman_workbooks_rst` は別スキーマ。検証専用ユーザーでの確認結果は2026年12月7日のオーナー報告を参照する。[実機証跡と判定](#dev-021-stg03の実機証跡と判定) · [STG-J04の設計判断](dev-021.md#dev-021-stg04の設計判断)

オーナーは設定する値を既存の実機証跡と照合し、検証用のreader/writer双方で、設定したDB名・接続ユーザー・ホスト・TCPポートと、実接続のDB名・UUID・`@@hostname`・ポート・実認証アカウント・GRANT・可視スキーマを再確認する。引継ぎでは実サーバー名を `mysql3120.db.sakura.ne.jp` と報告している。`@@hostname` の生の出力は未確認のため、既存の実測証跡で照合し、証跡が足りなければ再計測する。承認したホストを `environment.json` または `app_local.php` と `verification.json` に同じ表記で設定し、`socket` は省略する。ホストかサーバーが変わった場合は、構成を再確認して改めて承認する。

照合結果とDB名衝突対策に基づき、オーナーから対象構成の個別承認を得て、`config/staging.php` が読む既存の `$PRIVATE/sakura-shared-mysql.json` を0600の通常ファイルとして用意する。実測したポートと実サーバー名を入れ、別名を使う場合は `host` を承認済みの別名にする。運用記録には承認者、日時、照合した証跡、未エスケープのGRANTの使用可否を残す。STG-J03・J04の方針承認に加え、実機構成ごとの個別承認が必要。

```json
{
  "host": "mysql3120.db.sakura.ne.jp",
  "port": "3306",
  "uuid": "a8cb78c3-e172-11f1-a547-5254008f6afc",
  "database": "heibon-salaryman_workbooks_stg",
  "account": "heibon-salaryman_workbooks_stg@%",
  "server_hostname": "<実サーバーの@@hostname>",
  "allow_unescaped_grant": false
}
```

共有構成では起動時と配備検査時に、reader/writer双方の設定済みホスト・ポート・DB名・ユーザーを厳密に照合する。実接続でも `DATABASE()`、`@@server_uuid`、`@@hostname`、`@@port`、`CURRENT_USER()` を厳密に照合する。既存の `allow_unescaped_grant` は、`@@GLOBAL.partial_revokes=0`、`CURRENT_ROLE()` が `NONE`、`SHOW GRANTS` が次の2行と行順を問わず全文一致し、未エスケープGRANTの使用を個別承認された場合に限り、JSONの真偽値 `true` を指定する。追加GRANT、グローバル実権限、ロール、`GRANT OPTION` があれば拒否する。共有構成の `SHOW DATABASES` は、検証DBが存在し、ほかは `information_schema` と `performance_schema` の範囲に収まる場合に通る。

```sql
GRANT USAGE ON *.* TO `heibon-salaryman_workbooks_stg`@`%`
GRANT ALL PRIVILEGES ON `heibon-salaryman_workbooks_stg`.* TO `heibon-salaryman_workbooks_stg`@`%`
```

#### DB名の衝突と権限境界

- MySQLは `partial_revokes=0` のDB単位GRANTにある未エスケープの `_` を、バッククォート内でも任意の1文字として扱う。検証DBと別の名前が `heibon-salaryman?workbooks?stg`（`?` は任意の1文字）に一致すれば、現行のGRANTの範囲に入る。可視スキーマの検査はその時点の証跡であり、将来のDB作成や権限の変化を防げない。[MySQL 8.0 GRANT](https://dev.mysql.com/doc/refman/8.0/en/grant.html) · [MySQL 8.0.46の権限照合実装](https://github.com/mysql/mysql-server/blob/mysql-8.0.46/sql/auth/sql_auth_cache.cc#L1387-L1405)
- 自契約では検証DB以外にパターンに一致する名前の作成・改名・復元を禁止する。対象MySQLサーバーの管理台帳で変更前に名前を照合し、DB追加・改名・復元・権限変更後に接続情報、GRANT、可視スキーマを再検査する。配備・投入・削除の各作業窓でも操作前に再検査し、その間のDB構成・権限変更を止める。想定外のGRANT・権限・可視スキーマを検知したら操作を停止し、閉鎖したまま原因と影響を確認する。
- 既存の基本仕様の調査記録で確認できるのは接続元の制限まで。事業者内部のDB名前空間と他契約者を含む権限境界は未確認。オーナー報告のDB一覧・アクセス拒否は当日の観測範囲の証跡として扱い、将来のDB名衝突を残存リスクとして運用記録に残す。事業拡大時にインフラ分離などを再評価する。[さくらの基本仕様](https://help.sakura.ad.jp/rs/2251/) · [既存の公式仕様調査](dev-021.md#さくらスタンダード適合表)

STG-J04により、事業者内部の権限境界を完全に確認することを配備・投入・削除の必須条件から外す。他契約者のDBへのアクセス権限は禁止する。個別承認情報の欠落、設定値・実接続の不一致、想定外のGRANT・権限・可視スキーマ、他契約者のDBへのアクセス権限を検知した場合はいずれも操作を停止し、上位閉鎖を維持する。MVPでは既存の構成を使い、追加サーバー契約・DBの再作成・事業者への追加調査や問い合わせは行わない。

### 検証用Basic認証と書込み停止

検証専用の `deployment/staging-htaccess.template` は、Basic認証と正規Hostを必須にする。HTTPSはさくらで確認済みの `Require expr` の `reqenv('HTTPS') == 'on'` を使う。`X-Forwarded-Proto` や `HTTPS` リクエストヘッダーで判定を上書きしない。認証は静的ファイルと直接PHPにも適用する。`X-Robots-Tag` と `robots.txt` は検索掲載を抑止する。アクセス制御は常時Basic認証が担う。

1. `$PRIVATE/deploy-basic.json`（0600）に配備検査専用の `user` と `password` を文字列で登録する。ユーザー名は英数字・`_`・`-` の1〜64文字、パスワードは同じ文字集合の24〜72文字で新規生成する。利用者用認証も検証専用に用意する。非記録の端末でエディタの履歴・スワップを無効にして設定し、値をコマンドラインに入れない。
2. `$PRIVATE/basic.htpasswd`（0600）にはbcryptハッシュを格納する。作成時は `umask 077` と排他作成を使い、配備検査専用の値をJSONから標準入力で読み込む。稼働中の追加・更新は私有領域で編集し、同じディレクトリ内で置換する。

```sh
umask 077
( set -C
  php -r '
    $record = json_decode(stream_get_contents(STDIN), true, flags: JSON_THROW_ON_ERROR);
    if (!preg_match("/^[A-Za-z0-9_-]{1,64}$/D", $record["user"] ?? "")
        || !preg_match("/^[A-Za-z0-9_-]{24,72}$/D", $record["password"] ?? "")) {
        exit(1);
    }
    echo $record["user"], ":", password_hash($record["password"], PASSWORD_BCRYPT), PHP_EOL;
  ' < "$PRIVATE/deploy-basic.json" > "$PRIVATE/basic.htpasswd"
)
```

3. STG-J01により、検証用Basic認証のユーザー名はアクセスログに記録してよい。パスワード、`Authorization` ヘッダーの認証情報、認証トークン、Cookie内の秘密情報、その他の秘密情報は全ログと転送先で記録・漏洩を禁止する。管理できるApacheでは検証vhostのアクセスログ書式から秘密を含む項目を除き、必要に応じて `LogLevel warn auth_basic:crit authn_file:crit` を使う。配備および検証利用への切替では、秘密情報の非記録と非公開設定の読取り権限を確認する。認証ログ確認の保留中に進めた初回配備とオーナー限定の利用には、STG-J05・J06の適用条件を用いた。非公開設定の読取り権限の確認と秘密情報の保護は引き続き必要。[正式承認](dev-021.md#stg-j05j07の正式承認) · [認証ログの確認記録](#認証ログの確認記録)
4. 検証専用の上位制御をオーナーが設定し、cron・ワーカーを停止して排出する。共有Apacheの例は `deployment/staging-window.template`。検証DocumentRootまたはその実体への別経路だけを対象にし、`$PRIVATE/write-window`（0600）で閉鎖する。窓中は全書込みメソッド、OAuth callback等のGET、Cookie付きのアクセスに503を返し、Cookieのない固定スモーク経路のGET/HEADだけを通す。管理画面の設定や既存の親ルールと共存することを実測する。供用中の本番側閉鎖制御は既存の手順で管理する。
5. 初回や旧 `Require local` からの切替では、上位制御を有効にしたまま、承認したSHAの `review` が出した `.htaccess.after` を照合し、Basic認証を先行して設定する。公開側 `index.php` は通常の `apply` で反映する。既存の認証やRewriteを変えた場合は `review` を取り直す。匿名401・認証済みプローブ204・私有パス403・書込み503を `check` で確認してから進む。`status` は通常利用時にも実行できる。
6. `apply` 後も窓を保持して結果を保全する。オーナーが別途承認した後、上位の検証用書込み停止だけを解除し、認証なしでは401、認証済みなら試験用の書込みが可能であることを確認する。

## 既存サイトの初回移行

新コードは分離配置を検知すると、起動時に私有設定を必須とする。先に稼働中のcheckoutを更新したり、公開側の `index.php` を差し替えたりすると、設定の欠落や権限不一致で起動が止まる。

1. 稼働中の入口と設定を維持したまま、別の私有checkout・DocumentRoot・DB・検証Hostを準備する。現行SHA、公開側の `index.php`／`.htaccess`、私有設定、DB、媒体、Sessionの保全と復元手順を確認する。設定やバックアップの実値は私有領域だけで扱う。
2. 検証用コピーで `init` する。現行のsalt・鍵・epochが有効なら維持し、用途を確認したうえで未設定項目を生成値で補う。さくら実機で未設定の署名3項目は `OPERATION_CONTEXT_KEYS`、`OPERATION_CONTEXT_ACTIVE_KEY`、`OPERATION_CONTEXT_EPOCH`。既存の `config/.env` と `config/app_local.php` は0600のまま保全する。既存フォームやSessionへの影響を確認し、別作業として承認する。
3. 候補の `environment.json` を完成させ、実体パス・権限・WebとCLIの実行UID・DB・UTCを確認する。既存の `app_local.php` の設定と照合し、WebのApacheモジュール、CLI、cron相当の環境で同じ値が読み込まれることを確認する。既存の認証やRewriteを差分レビューに含める。
4. 検証用コピーで `check`、`dry-run`、`review`、`apply`、`status` をリハーサルし、正規Hostでトップ・静的資産・私有パス拒否・ゲスト演習の第1問を確認する。異常時は書込み停止を維持し、旧コードと旧公開設定を組で戻す。DBの互換性が崩れた場合は整合バックアップからの承認済み復元手順を使う。
5. 本番の切替は公開段階に対応する復元ゲートの実機受入後に別途承認する。停止窓で全入口を閉鎖・排出し、先に完成済み私有設定と権限を配備する。次に私有コード・依存・DBを同期し、候補が起動できる状態で公開側を切り替える。スモークと切戻し条件を確認してから入口を開く。[通常配備の条件](#正式公開後の通常デプロイ未解禁)

## 共有サーバーでのHTTPS検査

既定は `--resolve 正規検証Host:ポート:127.0.0.1`。さくらの共有サーバーでループバックが対象TLS vhostに到達しない場合は、オーナーが当該検証Hostの承認済み接続先を調べ、`verification.json` に文字列 `probe_address` としてIPv4またはIPv6を固定できる。接続先だけを変え、URL・SNI・Host・証明書検証を維持する。`bin/deploy` は認証が必要なHTTPSリクエストだけに `curl --config -` で認証情報を渡す。認証情報は標準入力に限定し、スモーク結果はステータスと検査項目だけを表示する。

curl 7.80.0の `-q`、`--resolve`、`--noproxy`、`--max-time`、`--request`、`--output`、`--write-out`、`--fail`、`--silent`、`--show-error` を使う。リダイレクト追従、DNSへの自動フォールバック、証明書検証の無効化は行わない。共有サーバー内で制限を保った到達経路を提供できない場合は `apply` を保留し、ローカルTLS vhostを提供できる独立した検証環境で回帰試験を行う。

## DEV-021-DEPLOY-AUTO02 検証のワンコマンド配備

検証用SSHに接続し、初回設置後は `deploy-shikakumo-stg` を実行する。コマンド名は `deploy-サービス名-環境名` とする。商用の `deploy-shikakumo-prod` はDEV-021-DEPLOY-AUTO03で扱う。起動を通常配備・外部ジョブ停止と排出・AUT共通制作設定の同期・元の状態への復帰の承認として記録する。配備対象は `hitosh308/workbooks` の最新 `main` の完全SHAに固定する。`checks` と `Full regression` は同じSHAのmain push CIの最新attemptで成功を確認する。最大15分待機し、失敗・時間切れなら停止マーカーを追加せず終了する。配備済みの最新SHAは既存のstatus照合後に `already_deployed` で正常終了する。公開制御ファイルに差分がある場合は既存の個別レビュー手順を使う。

夜間バッチの発行から作問・受信・照合が終わるまでの稼働時間帯は配備しない。日中の作業窓で起動し、CI待機中も既存の `deploy.lock` を保持する。障害対応で手動配備が必要な場合は [AUTO01の手動配備](#手動配備) を使う。

### 初回設置

1. 既存のstaging専用DB照合・上位HTTP制御・暗号化archiveを受入済みにする。オーナーが承認した最新mainの完全SHAで [AUTO01の私有ランナー設置](#初回設置と更新) を実行する。AUTO02対応版が `/home/heibon-salaryman/.staging.workbooks-private/deploy-staging.php` に入る。
2. 既存の [現地ジョブ制御](#外部ジョブの接続条件) に読取り専用の `preflight` を追加し、更新した実バイトのSHA-256を私有の `deploy-staging-jobs.sha256` に反映する。Web・手動DB・cron・外部Workの全対象を実測できる構成を受け入れる。応答は `{"ok":true}` とし、JST 04:00の発行から実際の作問・定期受信・照合終了までの現地時間枠や次の起動予定、稼働中Work、未照合の外部成果物を調べる。判定不能または安全な作業窓を確保できない場合は非0か `{"ok":false}` を返す。`stop` は安全条件を再確認してから停止し、`drained` は同じ世代の停止・排出を実測する。定期スケジュールは維持し、現地の受付ゲートで制御する。
3. `approval: "deploy-stg"` は本経路の包括承認を表す。ランナーは排他下でアダプターの停止・排出・復帰プロセスにだけ `SHIKAKUMO_OWNER_STOP_CONFIRMED=1` を渡す。現地アダプターは承認と実測結果の両方を確認する。初回の現地接続と受入が運用開始条件になる。
4. 同じ承認済みSHAからSSHユーザーのPATHに入口を置く。私有ランナーと同様に既存の承認済みPHP（64ビット8.3以上）・Git・Composerを使う。`bin/deploy-shikakumo-stg` のPHP絶対パスと固定PATH `/usr/local/bin:/usr/bin:/bin:/home/heibon-salaryman/bin` を確認する。検証実機のComposerは `/home/heibon-salaryman/bin/composer` にある。

```sh
(
    set -eu
    umask 077
    cd /home/heibon-salaryman/staging.workbooks
    TARGET='<承認したmainの完全40桁SHA>'
    test "$(git rev-parse refs/remotes/origin/main)" = "$TARGET"
    mkdir -p "$HOME/bin"
    ENTRY=$(mktemp "$HOME/bin/.deploy-shikakumo-stg.XXXXXXXX")
    trap 'rm -f "$ENTRY"' EXIT
    git show "$TARGET:bin/deploy-shikakumo-stg" > "$ENTRY"
    chmod 700 "$ENTRY"
    mv "$ENTRY" "$HOME/bin/deploy-shikakumo-stg"
)
```

必要な場合は初回だけSSHログイン時のPATHに `$HOME/bin` を追加する。次回からの起動コマンドは以下のとおり。

```sh
deploy-shikakumo-stg
```

配備・スモーク成功後に、配備記録と実checkoutを照合し、管理画面と同じ更新処理で共通制作設定を同期する。対応済み品質ルールの整合と発行済み依頼・未発行予約・資格別設定・有効状態・日次上限の保全を検査する。更新は配備の監査主体 `deploy-stg` としてDB監査に記録し、実行記録と旧・新SHAで照合できる。停止時と再開前にローカル原本・外部世代も再照合する。全工程が成功した場合は元からの停止を保持し、この回が止めた対象だけを戻す。

AUT-017提出物は登録済みの検証結果、または [08F-FIX01の終了後再照合](aut-017.md#08f-fix01の終了後再照合) で全枠を照合した比較原本に結び付ける。発行を確認済みで、終了時に未確認だった受信を再照合で解決できた依頼は配備対象に含める。記録されたDrive ID・親・版・ファイル名・MIME型・サイズ・SHA-256と読戻しを照合する。未確認、未解決、部分提出、保全原本に差分がある場合は配備を止める。

進捗はstderrに `2026-12-18 20:15:01 JST START backup-readback` の形式で出る。最終JSONはstdoutに出る。JSON、DB・監査記録の日時、バックアップID、私有実行記録のファイル名はUTCを維持する。私有 `deploy-run-*.json` に対象SHA・バックアップID・失敗工程・所要時間・復帰状態が残る。配備開始後の障害や中断では `deploy-auto.pending.json` を保持し、次回起動を拒否する。残った `deploy.lock` の保持者、停止マーカー、私有結果・ジョブ記録、配備記録と暗号化バックアップを既存の障害時手順で照合し、復旧承認後に整合を回復する。単に記録や停止マーカーを削除して再実行しない。

隔離試験は既存ランナーの `DEPLOY_TEST_MODE=staging-archive` を使う。実HTTPS・実配備処理のAUTO02受入に絞る場合は、Apache・nginx・PHPを指定した `DEPLOY_TEST_MODE=staging` に `DEPLOY_TEST_STAGING_AUTO_ONLY=1` を追加する。

### 既設環境のコマンド切替（AUTO02-FIX02）

1. PMレビューとマージ後、配備が稼働していない作業窓で、承認済みmainの完全SHAを指定して [私有ランナー設置と更新](#初回設置と更新) を実行する。同じSHAで上の設置ブロックを実行する。既存の `deploy-staging-jobs.php` と `deploy-staging-jobs.sha256` をそのまま使う。包括承認と監査主体の値は `deploy-stg` を維持する。
2. 以下を同じSSHユーザーの `sh` で実行する。新コマンドがPATH上で選ばれ、構文・実行権限・私有ランナーのヘルプと固定PATH上のComposerを確認できた場合に旧入口を私有領域へ退避する。配備の起動は承認済みの作業窓で行う。

```sh
(
    set -eu
    umask 077
    PRIVATE="$HOME/.staging.workbooks-private"
    hash -r
    test "$(command -v deploy-shikakumo-stg)" = "$HOME/bin/deploy-shikakumo-stg"
    test -x "$HOME/bin/deploy-shikakumo-stg"
    sh -n "$HOME/bin/deploy-shikakumo-stg"
    HELP=$(/usr/local/bin/php "$PRIVATE/deploy-staging.php" --help)
    printf '%s\n' "$HELP" | grep -F 'Usage: deploy-shikakumo-stg |'
    COMPOSER=$(PATH=/usr/local/bin:/usr/bin:/bin:/home/heibon-salaryman/bin command -v composer)
    test "$COMPOSER" = /home/heibon-salaryman/bin/composer
    test -x "$COMPOSER"
    SAVED=$(mktemp -d "$PRIVATE/retired-deploy.XXXXXXXX")
    mv "$HOME/bin/deploy-stg" "$SAVED/"
    hash -r
    ! command -v deploy-stg
)
```

## DEV-021-DEPLOY-AUTO01 検証の通常更新

検証専用 `bin/deploy-staging` は、承認された完全SHAの既存 `bin/deploy`・`bin/backup staging --method=archive` を統括する。PHP 8.3以上の64ビットCLI、FreeBSDの `flock(2)` と既存のGit・Composer・tar・gzip・MySQLクライアントを使い、PythonやGNU専用コマンドを要求しない。本番パス・環境値・接続先を引数で変更できない。実機設置・配備、cron変更と本番操作は本タスクでは行っていない。

### 初回設置と更新

既存の検証用上位HTTP制御、Basic認証、`verification.json`、必要な共有MySQL承認、archive鍵・ディレクトリは先に受入済みであること。初回設置はオーナーが承認したmainの完全SHAを指定し、検証checkoutのHEAD・vendorを変更せずに行う。次のブロックを1回実行する。PHP・Composerが同じ承認版を解決するPATHを設定しておく。

```sh
(
    set -eu
    umask 077
    cd /home/heibon-salaryman/staging.workbooks
    TARGET='<承認したmainの完全40桁SHA>'
    PRIVATE=/home/heibon-salaryman/.staging.workbooks-private
    git fetch --no-tags origin main
    test "$(git rev-parse origin/main)" = "$TARGET"
    BOOTSTRAP="$PRIVATE/deploy-staging-bootstrap-$TARGET.php"
    ( set -C; git show "$TARGET:bin/deploy-staging" > "$BOOTSTRAP" )
    /usr/local/bin/php "$BOOTSTRAP" install "$TARGET"
)
```

設置先は `$PRIVATE/deploy-staging.php`。通常の実行は毎回、対象SHAのランナー・deploy・backupと補助ファイルを `deploy-tools-<SHA>/` に取り出し、バイト一致を検査してその版へ移る。checkoutを先に更新しない。更新時も同じ1コマンドで対象版のランナーを使用できる。入口のファイル自体を更新する場合だけ、設置済み入口で `install <完全SHA>` を実行する。既存の同名ファイルが違う内容なら上書きせず停止する。

### 外部ジョブの接続条件

`deploy.lock` は配備、バックアップ、支援発行、キュー処理、受信・登録を相互排他にし、ランナーの取得成功がこれらの実行中処理の排出確認になる。ランナーはこのロックを全工程で保持し、子には同じopen-file descriptionをFD 3で渡す。子はinodeと独立FDの排他競合を照合して引継ぎを認める。通常のCLIは従来どおり自ら排他を取得する。

外部Work、ロックを使用しないcron・ワーカー、手動DB作業、既に受付済みのWeb要求・接続は、このロックだけでは排出できない。これらに対する既存の現地停止コマンドを、私有 `$PRIVATE/deploy-staging-jobs.php`（0600）へ接続する。接続用プログラムはオーナーのレビュー後、その実バイトのSHA-256と改行を `$PRIVATE/deploy-staging-jobs.sha256`（0600）へ保存する。実際のジョブ構成とWork停止APIはリポジトリから確認できないため、架空の停止成功を返す既定実装は用意しない。未設定なら `stop` 工程で停止し、書込み停止とAUT停止を保持する。追加承認が必要な操作も同様に停止する。

この接続は配備エンジンではなく、次の3動作だけを行う現地のジョブ制御である。PHPの位置引数に動作、標準入力にJSON `{target, snapshot, previously_stopped}` を受け、stdoutにJSONを1件返す。stderrは記録しない。任意のコマンド文字列は受け付けない。

| 動作 | 必須動作と応答 |
|---|---|
| `stop` | 全対象の実状態を先に保存し、新規起動を止める。`{"ok":true,"snapshot":{...}}` を返す。snapshotは再開に必要な元の状態と対象・世代を含む。途中失敗時も停止を維持する。 |
| `drained` | 同じ対象・世代の新規起動停止、実行中Work／ワーカー／Web要求・DB接続の排出を実測し、未完了なら `{"ok":false}` または非0で返す。タイムアウト・不明を成功扱いしない。 |
| `restore` | 渡されたsnapshotで配備前に稼働していた対象だけを戻す。配備前から停止していた対象と `previously_stopped` の停止は維持する。成功時のみ `{"ok":true}`。ルール・登録許可・制作依頼・キュー世代は変更しない。 |

接続用プログラムは本番を操作せず、実crontabの無条件書換えや全UIDプロセスのkillを使わない。既存の環境別停止ゲートとジョブ管理のAPIを利用し、対象を識別できない場合は具体的な理由を現地の私有記録に残して非0で終了する。実環境の停止・復帰の接続と受入は初回設置の必須条件。接続が整うまで通常配備の実機受入はBLOCKED。

### 手動配備

オーナーが承認した作業窓で、配備対象の完全SHAを `SHIKAKUMO_OWNER_STOP_CONFIRMED` と `run` の両方に指定する。ランナーはSHAの一致を確認し、対象版のランナーと現地ジョブ制御にだけ承認を渡す。ジョブ制御は同じSHAへの承認と停止・排出の実測結果を確認する。`--resume-previous` は成功時にこの回が置いた停止だけを解除し、元の稼働状態へ戻す明示承認である。独立した再開判断を後に行う場合は省く。

```sh
cd /home/heibon-salaryman/staging.workbooks
TARGET='<承認済みの完全40桁SHA>'
SHIKAKUMO_OWNER_STOP_CONFIRMED="$TARGET" /usr/local/bin/php \
    /home/heibon-salaryman/.staging.workbooks-private/deploy-staging.php run "$TARGET" --resume-previous
```

1. fetchした最新mainと対象、cleanなmainとfast-forward、同一SHAのmain push CIの最新attemptの `checks`・`Full regression` 成功、既存配備statusを確認する。配備済みSHAの再指定はapplyせず拒否する。
2. `write-window` と `aut-queue.stop` を置き、元の有無を記録する。ジョブ停止・排出を確認する。未終端依頼、DB結果不明、結果／シート／移動未反映があれば停止する。依頼の保留化や世代更新は行わない。
3. AUTの私有状態・設定・原本・発行／送信記録・公式索引と実行／監査ログ、Drive固定3ファイル、03／05／06の全原本、入力・旧Results・ResultsV2シートを読み取る。実ID・親・版・サイズ・SHA-256とローカルの取得元対応を `deploy-aut/inventory.json` に保全する。フォルダ一覧も再照合し、取得中の追加・移動・差替えを拒否する。参照は既存のDrive認証・固定接続先検査を再利用し、外部ファイルは更新しない。
4. `predeploy` に限り、補完物をSQL・媒体と**同じ暗号化archive**へ収録する。archiveを読戻し、predeploy・現行配備SHA・ID・取得UTC・SHA-256を照合する。日次バックアップの対象と保持は変更しない。古い方式の結果シートなど必要な原本を現行読取り経路で取得できない場合は省略せず停止する。
5. 既存check・dry-runで環境・reader/writer DB・署名・停止HTTPを検査する。公開設定差分があれば、個別reviewが必要な旨を記録して停止する。ランナーは `--approve-public` を付けない。
6. `prepare-deploy` のSQLと記録のSHA-256を照合し、AUT原本・外部世代・排出・最新mainを再確認する。既存applyで反映し、そのスモークと配備後statusを確認する。
7. 再度archiveを読戻してから、この回の一時SQL・補完用平文コピーを削除する。元の私有／外部原本は削除しない。成功し、再開承認がある場合だけ元の稼働状態へ戻す。元からあったAUT停止・書込み停止は削除しない。

異常時は停止を保持し、自動rollback・無条件再実行を行わない。`deploy-run-<UTC>-<乱数>.json`（0600）にSHA、工程別結果・所要ms、終了コード、失敗理由、backup ID／ハッシュと全体時間を記録する。ジョブの元状態は別の私有 `deploy-jobs-*.json` に保全する。秘密値・子の任意stdout／stderrは結果に転記しない。archive再検証失敗時は一時平文を私有領域に保持し、`cleanup=failed_keep_private_files` を記録する。

SIGKILL・停電等では子が継承したロックと停止マーカーを維持する。残存 `deploy-aut`、`deployment.json`、一時SQLを消して再実行する手順にはしない。実行中の子の終了、配備工程、archiveと原本の世代を照合し、既存の障害時手順で前進修正または承認済み復旧を行う。

隔離受入は既存 `DEPLOY_TEST_MODE=staging-archive bin/codex-dev exec bash tests/Support/Deployment/run.sh` を再利用する。実MySQL、暗号化・SQL読戻し・復元と補完物収録を実処理し、配備エンジン／CI／HTTPと現地ジョブ制御はfixtureにする。既存の実HTTP・migrationの配備回帰は `DEPLOY_TEST_MODE=staging` のランナーで扱う。実機の停止接続・実Drive・さくらFreeBSDは別の受入対象とする。

### AUTO01-REV01 PMレビュー対応

R01：旧Resultsはオーナーが実物を照合して `drive.json` の `legacy_results_sheet_id` に明示したスプレッドシートの `Results!A:P`、新版は設定済み結果スプレッドシートの `ResultsV2!A:T` を両方読み、同じDrive版の前後照合と実バイトの再照合を行う。旧ID未設定、または片方が取得不能なら停止する。入力／V2のIDから推測せず、同じファイルならそのIDを明示する。Sheetsの許可追加はこの固定GETだけで、更新先は増やさない。稼働checkoutを先に変えずに新しい読取りを使えるよう、対象SHAのDriveSettings／DriveHttpを同じ私有ツール束へ取り出す。

補完保全は次の役割を明示する。`aut-*` や `drive-work/` 全体を収集しない。環境ファイル全体、Drive設定全体、DB接続資格情報、サービスアカウント鍵、archive鍵は収録せず、既存の別保管方針を維持する。品質ルールは `environment.json` の承認済み2キーだけを抽出する。

- 状態：`aut-queue-state.json`、`aut-batch-state.json`、`aut-queue-profile.json`、接続照合用verification記録、共有MySQL承認、success記録。
- 原本：専用 `aut-official/index.json` と索引がSHA-256で参照する原本、Drive作業領域のsupport、固定したbatch queue、完成・証跡ZIP（既存命名のin-batch／in-run evidence／completion）。
- 発行・観測・送信：queue／batch-publication、registration-results、support-receipt／issuance／observation、registration-observation。
- 監査：アプリの `logs/*.log` とそのローテーション。

同一内容のローカル・外部原本はSHA-256により1つのpayloadにまとめ、取得元ごとのハッシュ対応はinventoryに残す。過去のbackup、任意スクリプト、無関係な作業物は対象外。元ファイルは正規配置・所有UID・通常ファイル・非group/world書込み・単一linkを確認する。元ファイルの0640／0644等を0600へ変更する必要はなく、chmodしない。生成する保全物は従来どおり私有0700／0600にする。

R02：既存のbackup／content-driveは `deploy.lock` の取得で排出済みとなる。HTTPの**新規**書込みは `write-window`、AUTの新規受付は `aut-queue.stop` で抑制する。現地アダプターはこれらを重ねて停止せず、ロック外のワーカー、既に受け付けたWeb・DB接続、外部Work／手動操作だけを担当する。Work停止や管理サービス側スケジュールはサーバーから証明できないため、独立した確認と対象を結び付ける。未設定時の停止は維持する。

オーナーはレビュー済みのこのリポジトリから、次の**1回の読取り専用SSH**で配置・実権限・マーカー有無・cron分類を取得できる。サーバーへのランナー設置前も使用可能。実行は本タスクでは行わない。

```sh
ssh <検証用SSH接続先> 'cd /home/heibon-salaryman/staging.workbooks && /usr/local/bin/php /dev/stdin inspect' < bin/deploy-staging
```

設定本文・鍵・DSN・crontab本文・プロセス引数は出力しない。cronは行番号、分類、ハッシュだけを返し、未知の行は現地管理画面等で確認する。空のcrontabと読取り権限不足を成功扱いで区別せず、確認未完了を返す。調査はマーカー作成、Git fetch、ロック取得、cron書換えをしない。Web排出・Work停止は `not_confirmed`／unverifiableとして出力し、架空の停止成功にはしない。

R03：restore直前に `operation_state=restore_attempting` を永続化する。SIGKILL・電源断でこの状態が残った場合は外部の停止状態を人手で確認する。`restore` を呼び始めた後の捕捉可能な失敗では、マーカーを閉じ直した上で、**同じ元snapshotのまま**現地 `stop`→`drained` を再実行する。stopはrestoreが一部だけ開始したジョブも含めて冪等に停止できること。新しいstop応答で元snapshotを上書きせず、元から停止していた処理は復帰しない。確認成功は `external_stop=confirmed`、停止・排出のいずれかが確認不能なら `external_stop=unconfirmed` と `operation_state=external_stop_unconfirmed` を結果に記録する。後者はマーカーだけで停止成功と判断せず、外部管理側で即時確認する。

REV01の関連試験：既存DriveClientTest 61件・4185 assertions成功（4.254秒）。既存staging-archiveランナーは22.609秒で成功し、読取り専用調査（標準入力での起動、秘密の非出力、既存ファイル不変）、部分restore後の再停止成功／確認不能、既存AUT停止維持と暗号化保全を確認。PHPStanエラーなし（8.064秒）、CS 315ファイル違反なし（10.35秒）。前HEADの [CI #312](https://github.com/hitosh308/workbooks/actions/runs/48960633626) は成功、開始から最終更新まで7分59秒。実機残作業は、調査出力による配置・実権限の確認、旧Resultsの所在と読取り権限の照合、ロック外の対象だけに絞った現地接続、Work停止の独立確認、部分再開失敗時の外部再停止受入である。これらは未実施で、実機受入BLOCKEDを維持する。

### AUTO01-REV02 支援原本の保存名と保全対象

`BatchCommands::prepare()` が保存する `drive-work/support-<snapshot_id>.zip`（snapshot_idは小文字16進32桁）と、旧 `QueueCommands::support()` の読戻し原本 `drive-work/in-queue-plan-support.zip` を明示して補完保全へ追加した。保存コードと `DriveFiles::publish()` の `in-` 接頭辞を照合し、次の対応を確認した。その他の収集範囲・配備機能は変更しない。

| 保存処理 | 実保存名（drive-work配下） | 保全と対応 |
|---|---|---|
| SupportRefresh | `support.zip` | 現在の固定支援。従来から対象。 |
| BatchCommands::prepare | `support-<snapshot_id>.zip` | 発行時点の原本。新たに追加。同IDのreceipt／issuanceと一緒に保持。 |
| 旧QueueCommands::support → DriveFiles::publish | `in-queue-plan-support.zip` | 旧方式で使用した読戻し原本。新たに追加。観測・発行記録と併せて保全。 |
| SupportReceipts | `support-receipt-<snapshot_id>.json`、`support-issuance-<snapshot_id>.json`、`support-observation-<snapshot_id>-*.json` | 従来から対象。manifestのsnapshot_id、ZIPのSHA-256・サイズ、Drive観測を原本と対応付ける。 |
| SupportRefreshの処理途中 | `pending-support.zip`、`support-publication.json`、`.support-build-*/` | 排出未完了なら停止。送信記録と保全済みZIPは私有原本に含める。生成途中の作業物を通常の原本として収録しない。 |

inventoryの `sources` は実保存パスごとのSHA-256を残す。同じ内容の固定ZIP・世代別ZIP・旧読戻しZIPは既存の `blob-<SHA-256>` 1件へ集約する。任意の `support-backup.zip` 等を広く収集しない。現存しない過去原本は生成し直さず、保存されている新旧原本と記録を保持する。

REV02は既存staging-archiveランナー（実MySQL 8.4.13、21.780秒）で成功。固定支援が更新された後も過去snapshot原本と旧読戻し原本が暗号化archiveから復元でき、発行記録のSHAと一致し、同一内容のpayloadが1件になることを確認した。構文・差分検査も成功。前HEADのCI #313は成功（7分57秒）。実機操作・mainへのマージは行わない。

### AUTO01の隔離検証記録（2026年12月12日）

開始時のmain `6e5b522a` を確認後、作業中にAUT-013-FIX01が統合されたmain `385c3cc3` へ追随した。基準mainの [CI #311](https://github.com/hitosh308/workbooks/actions/runs/48959001368) は成功、開始から最終更新まで7分47秒。本変更は専用ブランチ・別PRに分離し、mainへのmergeは行っていない。

- 既存のstaging-archiveランナー：実MySQL 8.4.13、暗号化・復元・SQL・補完物、既存CLIとの互換性をPASS。最終実行20.516秒、その中のランナー受入部分6.251秒。成功、配備済みSHA、CI未成功、バックアップ失敗、途中失敗、元のAUT停止と再開承認なしの停止維持を確認。未知のジョブ接続、未終端依頼、支援／キュー送信不明、短縮SHA、環境不一致、公開設定差分を拒否する。
- 既存staging HTTPランナー：ローカルApache 2.4.71・nginx・Basic認証・正規TLS・MySQL 8.4.13・Web/CLI PHP 8.4.27でPASS。全体255.096秒、実エンジンによる1コマンド配備部分17.803秒。暗号化archive→一時SQL→実apply→HTTPSスモーク・status→平文削除、元から停止中のAUT維持を通した。CI応答と外部ジョブ制御のみfixture。試験用mysqldumpのPATH不足を補って再実行した。失敗・skipped・cancelledの全回帰CIをapply前に拒否することも確認。
- 既存PHPUnit DriveClientTest：61件・3992 assertions、4.528秒。補完用Drive／Sheets通信はOAuth取得とGETだけで、版変更、追加ファイル、バイト不一致を検出する。実Driveは未使用。
- `composer cs-check`：315ファイル、違反なし、10.89秒。PHP構文と `git diff --check` も確認。

実機配備、cron変更、実Work停止接続、実Drive、さくらFreeBSDは未実施。全回帰はPRのCIで確認する。ローカル試験の経過時間はそれぞれの区間であり、並行実行を含むため合算しない。

## 初回配備・日常更新

検証vhostを外部から隔離し、**上位の設定**で全書込みメソッドに503を返す。全Host・静的資産も含めて閉鎖できることを確認し、cron・ワーカーを停止、実行中処理を排出する。STG-J04を反映した配備前条件を照合し、整合バックアップを取得して復元可能性を照合する。ゲートを閉じる主体と解除する主体は運用側。SSH越しの検証TLSには信頼済みの検証CAを用いる。[検証配備・運用の条件](#検証配備運用の条件)

```sh
cd /home/heibon-salaryman/staging.workbooks
git fetch origin main
TARGET=$(git rev-parse refs/remotes/origin/main)
git log -1 --format='%H %s' "$TARGET"
PRIVATE=/home/heibon-salaryman/.staging.workbooks-private
# オーナーが上の完全SHAを承認してから、その版のスクリプトを使用する
umask 077
git show "${TARGET}:bin/deploy" > "$PRIVATE/deploy-$TARGET.php"
# 初回や旧Require localからの切替では、先にreviewとBasic認証の設定手順を実施する
php "$PRIVATE/deploy-$TARGET.php" check "$TARGET"
php "$PRIVATE/deploy-$TARGET.php" dry-run "$TARGET"
```

配備専用checkoutは `main`、未コミット変更なし、fetch済みmain先端へのfast-forwardが条件。上の私有コピーはスクリプト自体が更新されるリリースにも使える。検証環境の事前検査は対象SHAを私有領域の一時ディレクトリに展開して行い、Git・依存反映後に更新済みのアプリでDBと署名を再検査する。

`dry-run` はGitの旧・新SHA、実際の導入済み依存と対象lockの差、未適用migration ID、資産名、公開設定の追加・削除行数、対象キャッシュを表示する。既存の公開設定の本文は表示しない。DB履歴はSELECT、静的計画は `rsync --dry-run` を使う。初回と公開設定が変わる回だけ次を実行する。

```sh
php "$PRIVATE/deploy-$TARGET.php" review "$TARGET"
# dry-runで差が出たファイルだけを、記録していないSSH端末で確認する
vim -Nu NONE -n -i NONE -d "$PRIVATE/review/index.php.before" "$PRIVATE/review/index.php.after"
vim -Nu NONE -n -i NONE -d "$PRIVATE/review/.htaccess.before" "$PRIVATE/review/.htaccess.after"
```

検証用 `deployment/staging-index.php` は公開側の `index.php` として配備される。HTTPS、検証用DocumentRoot、正規Host、非公開設定を照合し、BasicモードではApacheの認証済みユーザーも確認してから検証checkoutの `webroot/index.php` を呼ぶ。ApacheもHTTPSと正規Hostを制限し、私有パス、想定外のPHP、公開許可リスト外の静的ファイルを拒否する。アクセスモードを変更する回は、以下の個別手順を使う。[検証環境の一般閲覧切替](#dev-021-stg-open01-検証環境の一般閲覧切替)

隔離試験は専用DBの実物を用い、CI応答は架空SHAに対応するテストデータに置き換える。`DEPLOY_TEST_MODE=staging`、`DEPLOY_TEST_NGINX`、`DEPLOY_TEST_HTTPD`、`DEPLOY_TEST_MODULES` を指定して `bin/codex-dev exec tests/Support/Deployment/run.sh` を実行する。nginxでTLSを終端し、Apacheへ非ローカルのクライアントとして渡す。Apacheの通常のHTTPS判定と分け、信頼済みの内部経路だけで環境変数を設定する。共有MySQLを再現する場合は `DEPLOY_TEST_DB_SCOPE=shared` を追加する。MySQL 8.0.46とJSTの既定値を試す場合は、`bin/codex-dev exec env WORKBOOKS_MYSQL_ROOT=<隔離MySQLのパス>` でランナーを起動し、`DEPLOY_TEST_MYSQL_VERSION=8.0.46 DEPLOY_TEST_MYSQL_ZONE=SYSTEM TZ=Asia/Tokyo` を設定する。PHP 8.3では、同じ版のモジュールを `DEPLOY_TEST_PHP_MODULE` に指定する。[再現ランナー](../tests/Support/Deployment/run.sh)

以下はDEV-021-STG01の隔離MySQLでの取得例。実機は既定の暗号化・復元確認の手順で、DBとコード・設定・媒体を同じ整合点で保全する。配備で指定するバックアップは取得から24時間以内とする。`$PRIVATE/client.cnf`（0600）に対象の検証接続を設定し、秘密値やDSNはコマンド引数に出さない。[バックアップ手順](dev-021.md#step2の配備更新戻し方)

```sh
umask 077
mkdir -p "$PRIVATE/backups"
BACKUP="$PRIVATE/backups/$(date -u +%Y%m%dT%H%M%SZ)-staging.sql"
( set -C; mysqldump --defaults-file="$PRIVATE/client.cnf" --single-transaction --no-tablespaces \
    --set-gtid-purged=OFF heibon-salaryman_workbooks_stg > "$BACKUP" ) && test -s "$BACKUP"
```

```sh
# 公開設定が両方変わる例。変更する公開ファイル名を過不足なく明示する
php "$PRIVATE/deploy-$TARGET.php" apply "$TARGET" --window-confirmed --backup "$BACKUP" \
  --approve-public index.php .htaccess
# 通常回（公開設定差分なし）の実行形式
# php "$PRIVATE/deploy-$TARGET.php" apply "$TARGET" --window-confirmed --backup "$BACKUP"
bin/deploy status
```

`apply` は排他を取得し、同じSHAのGitHub Actions `ci.yml`／main push成功をGitHub APIで確認する。通信失敗・CI未完了・承認後の公開設定変更は停止条件。Git更新、lockからの `composer install --no-dev --no-scripts`、未適用migration、rsync、承認済み公開設定、Cakeのモデル・翻訳キャッシュの順に反映する。スモークは事前に固定した経路で正規TLSを検証し、トップHTML、配備したCSSのバイト一致、私有パスの403を確認する。

rsyncの対象はGitにある `webroot/{css,img,js,vendor}` の許可形式のみ。シンボリックリンクや未知の形式は停止する。既存ファイルの削除は別途、対象と影響を特定してオーナーの承認を受ける。内容差のある資産だけを同期し、更新前と同じ秒でもmtimeを進める。Cakeの `Asset.timestamp=force` でCSS・JS・ブランド画像のURLが変わる。成功記録と処理中の段階は私有領域のJSONに残る。

## 架空データの投入と削除

検証環境に成功記録のあるSHAを配備し、migration済みで業務データが空であることを確認する。投入・削除の都度、オーナー承認の窓でWebの書込みとcron・ワーカーを停止・排出し、共有MySQLの個別承認、reader/writer双方の接続先・権限・可視スキーマを再確認して検証DBの新しい整合バックアップを保全する。対象は架空の資格・問題・品質記録に限る。[共有MySQLの停止条件](#db名の衝突と権限境界)

```sh
cd /home/heibon-salaryman/staging.workbooks
bin/deploy data-load --window-confirmed --backup "$BACKUP"
# 検証利用の承認後に窓を開け、架空資格からゲスト演習を確認する
# 削除時は窓を閉じ直し、排出後に今回のバックアップを指定する
bin/deploy data-remove --window-confirmed --backup "$BACKUP"
```

実行時は配備済みの検証checkout、上位閉鎖、配備ロック、実DBの接続先・UUID・現在ユーザー・権限を照合する。投入は1トランザクションで行う。削除は投入時のダイジェストと一致するデータだけを対象とし、スキーマ・migration履歴・採番を初期化しない。利用中に業務表へ行が増えたり投入行を編集したりした場合は削除を拒否する。異常終了やダイジェストの不整合では閉鎖を維持し、記録とDBを照合して承認済みの投入前バックアップへの復元を判断する。

## 確認、切戻し、cron

- **配備後**　`bin/deploy status` で最終成功UTC・SHA、DB履歴、資産と設定の差を確認する。書込み・ジョブの再開はオーナーが別途承認する。
- **異常終了**　書込み停止を維持する。`status` の最終段階、実行中の子プロセス、Git、依存、DB履歴とDDL、公開資産を照合する。MySQLの一部DDLは自動コミットされる。DBの自動rollbackやゲート解除は行わない。中途状態の補修・再開が承認された場合だけ、私有記録を退避して同じSHAで再度検査する。
- **切戻し**　静的ファイルだけの不整合も、承認した修正またはrevertコミットをmainでCIに通し、新たなfast-forwardとして配備する。DB・媒体復元が必要なら全入口を閉鎖し、整合バックアップと独立証跡を用いる [復元手順](dev-021.md)。旧版が新スキーマに対応することを確認する。
- **BUG-001**　通常Safariで配備前後のロゴ・CSSのURL、HTTP状態、MIME、表示を比較する。`status` の資産差、実DocumentRoot、共有キャッシュのクエリ処理を確認する。
- **BUG-002**　`check` のenvironment・signature・database、WebとCLIのPHP設定を照合する。GETで操作ID・文脈・CSRFの存在だけを確認し、そのフォームで演習第1問まで進める。Cookie・署名値を記録しない。実機原因は未確定。
- **検証環境のcron**　Webと同じ非公開設定・実行UIDで `cd /home/heibon-salaryman/staging.workbooks && /確認済みの絶対パス/php bin/cake.php purge_guest_sessions` を呼ぶ。これは件数照会。定期起動にはスケジューラ側の排他と復元許可の保持が必要。[ジョブ別条件](dev-021.md#ジョブ一覧と閉鎖手順)

## DEV-021-STG01の受入記録

オーナーによる再レビューで、PR #64のコード `75fcf4f` は合格。以下は正式な受入条件に対する実装・隔離試験段階の判定。隔離試験は nginx 1.26.3、Apache 2.4.71、PHP 8.4.28、MySQL 8.4.13、Chromium 156で実行した。[PR #64](https://github.com/hitosh308/workbooks/pull/64)

| 受入ID | 正式な受入条件 | 判定 | 確認結果 |
|---|---|---|---|
| AC01 | 提案した分離ディレクトリ構成で起動・配備できる。 | 隔離PASS | 指定構成に対応する隔離配置で初回配備・更新とWeb・CLIの起動に成功。旧配置からの起動・配備を拒否した。 |
| AC02 | 本番の設定やDBを変更しない。 | PASS | 変更対象を検証環境に限定し、本番初期構築は既存設定で隔離回帰試験を実施した。 |
| AC03 | HTTPSかつ認証済みの利用者のみ検証環境にアクセスできる。 | 隔離PASS | 非ローカルのnginx→Apache経路で、HTTPSの匿名アクセスは401、認証済みアクセスは200。Apacheの信頼済みリクエスト環境変数でHTTPSを判定した。 |
| AC04 | HTTP、別Host、直接PHP、静的資産などによる認証回避を拒否する。 | 隔離PASS | HTTP・別Host・HTTPS偽装ヘッダーを拒否し、直接PHPと静的資産にBasic認証を適用。私有パスと想定外のPHPを拒否した。 |
| AC05 | 配備中の書込み停止と認証付きスモークテストが成功する。 | 隔離PASS | 上位ルールによる書込み503、認証付きトップ・CSS・私有パスの検査、配備後の停止継続を確認した。窓の解除後は認証付きゲスト演習が成功した。 |
| AC06 | 本番DBへの誤接続を拒否する。 | 隔離PASS | DB名・接続先・実UUID・認証済みユーザーの不一致を拒否。検証専用ユーザーが本番相当の別スキーマにアクセスできないことを隔離MySQLで確認した。 |
| AC07 | 秘密値・Session・媒体等が環境ごとに分離される。 | 隔離PASS | 専用salt・署名鍵・epochの生成、Host限定のSecure Cookie、Session・ログ・媒体・規約・バックアップ・Basic認証の保存先分離を確認した。 |
| AC08 | 既存の本番初期構築・検証配備・隔離試験に回帰がない。 | PASS | 本番初期構築、検証配備、既存の隔離配備の各回帰試験に成功した。 |
| AC09 | さくらでの初回構築手順が明確である。 | PASS | 分離配置、専用DB、Basic認証の先行設定、上位閉鎖、初回配備・切戻しの手順を記載した。 |
| AC10 | 関連試験と全回帰CIが成功する。 | PASS | 関連するローカル試験と `75fcf4f` の全回帰CI #204が成功。CIは全13ジョブ成功、経過4分35秒。[全回帰CI #204](https://github.com/hitosh308/workbooks/actions/runs/47760625557) |

STG01時点で実機確認に残った項目の進捗は、以下の実機証跡と現行の運用条件で管理する。

## DEV-021-STG03の実機証跡と判定

2026年12月7日の検証環境の実機記録は事業オーナーによる報告。表はSTG03時点の判定で、実機PASSは当日の観測範囲に限る。STG04ではこの証跡を引き継ぎ、実機の配備条件を更新した。STG05までの進捗は後続の配備記録を参照する。[検証環境の実機配備・動作確認](#検証環境の実機配備動作確認)[STG03の承認条件](dev-021.md#dev-021-stg03の設計判断) · [STG-J04の設計判断](dev-021.md#dev-021-stg04の設計判断)

| 項目 | 判定 | 証跡・残件 |
|---|---|---|
| Basic認証 | 実機PASS | 診断中、未認証GET 401、認証済みGET 200、認証済みHEAD 200。 |
| HTTPの書込み停止と閉鎖復元 | 実機PASS | 書込み停止マーカー作成、親 `.htaccess` への停止制御追加が成功。認証済みPOST、Cookie付きGET、許可対象外URIは503。診断後に閉鎖設定を復元し、検証・本番は503、既存ブログは200。 |
| 検証専用DBユーザーの観測範囲 | 実機PASS | `partial_revokes=0` と上記のGRANT 2行を確認。本番DB・復元試験DBへの `USE` は各ERROR 1044、検証DBへの `USE` は成功し、テーブル数は0。可視DBは検証DB、`information_schema`、`performance_schema`。 |
| 配備・DB照合・拒否の既存回帰 | 隔離PASS | STG01の配備試験とSTG02のMySQL 8.0.46共有構成試験で確認済み。接続・個別承認の不一致、過剰GRANT、追加可視DBの拒否、初回配備・更新、架空データ投入・削除、本番保護を含む。[STG01受入](#dev-021-stg01の受入記録) · [STG02試験記録](https://github.com/hitosh308/workbooks/pull/65) |
| 認証ログ、実行主体、アプリケーション | 未確認 | 秘密情報の非記録、cron・ワーカーの停止と排出、実DocumentRoot・Web/CLI/cronのUIDと非公開領域の権限、固定TLS経路を含む全入口の確認、暗号化バックアップの読戻し、正式配備後のアプリ動作は当時未確認。診断GET/HEAD 200の記録は、配備用プローブ204やアプリのスモークとは別の経路。 |
| 実機の共有MySQL配備・投入・削除 | 未実施／条件付き | STG-J04適用後は、接続先・権限の再照合と個別承認、認証ログ確認を含む各作業の事前条件を満たしてから進む。事業者内部の権限境界は未確認。 |

## 検証環境の実機配備・動作確認

以下は2026年12月7日の事業オーナー報告。STG01の受入、STG02の共有MySQLの個別承認、STG03の観測範囲、STG04の残存リスクと停止条件を引き継いだ。[STG02の個別承認](#さくら共有mysqlの個別承認) · [STG-J04の設計判断](dev-021.md#dev-021-stg04の設計判断) · [STG-J05〜J07の正式承認](dev-021.md#stg-j05j07の正式承認)

### 初回配備と架空データ投入

- 初回配備は18:44:59 JST、SHA `6a225714363c591ab7fe6e2c4052192808b244fd`。STG-J05に基づき、認証ログ確認を保留したままBasic認証と上位の書込み停止を維持した。初回配備と配備後の `status` は成功。DBは48表（業務表47表と `cake_migrations`）、migration履歴16件。
- PHP 8.3.37、MySQL 8.0.46。Web・CLIのUID一致を確認した。Basic認証、HTTPS、上位の書込み停止、DB接続先・権限の検査は成功した。
- 初回配備前、データ投入前、差分更新前に暗号化バックアップを取得し、復号・アーカイブ整合性を確認した。初回配備前のバックアップは外部転送とハッシュ一致を確認済み。後続2件の外部転送は未確認。ここでの読戻しは保管物の確認であり、検証DBへの実SQL復元試験は未実施。[定期バックアップ・復元の条件](dev-021.md#バックアップ独立台帳と復元)
- `bin/deploy data-load` は成功。下表は投入直後の対象別件数。現在の全業務データ件数はこの記録の範囲外。
- STG-J06承認後に検証環境の上位書込み停止を解除した。検証の未認証アクセス401、本番503、既存ブログ200、認証済みCookie付き診断204を確認した。

| テーブル | 投入直後の件数 |
|---|---:|
| `categories` | 3 |
| `certifications` | 4 |
| `exam_versions` | 4 |
| `exam_domains` | 2 |
| `knowledge_items` | 1 |
| `questions` | 11 |
| `question_versions` | 11 |
| `question_choices` | 20 |
| `quality_reviews` | 7 |

### ゲスト向けの基本動作確認

2026年12月7日、事業オーナーが配備SHA `6a225714` で以下14項目を確認し、全件PASS。

1. トップ画面のデザイン・レイアウト
2. ロゴ・キャラクター画像の表示
3. 資格一覧の表示
4. 資格検索
5. 資格詳細画面の表示
6. 演習条件の設定
7. 問題演習の開始
8. 選択肢の選択・回答
9. 採点結果の表示
10. 解説・根拠資料の表示
11. 次の問題への遷移
12. 演習結果の表示
13. 復習機能
14. マイページの表示

### 差分配備と管理画面の基本動作確認

初期OWNER登録は、さくらのPHP 8.3.37で `PASSWORD_ARGON2ID` が未定義だったため当初失敗した。STG-J07の正式承認を受け、PR #68で修正した。[原因と管理者パスワード要件](dev-015.md#dev-021-stg05-管理者パスワードの互換性) · [PR #68](https://github.com/hitosh308/workbooks/pull/68)

マージSHA `ada5193e3296353ae135459bb88303b3b6c51dac` は当時の最新mainと一致し、main側CI #215の全13ジョブが成功した。検証環境への差分配備は2026年12月7日19:26:47 JST。事前検査、書込み停止、更新前バックアップ、Dry Run、`apply`、配備後 `status` はすべて成功。DBマイグレーション追加なし、公開資産・公開設定変更なし。修正後の初期OWNER登録は成功した。[main CI #215](https://github.com/hitosh308/workbooks/actions/runs/47799368776)

同日、事業オーナーが配備SHA `ada5193e` で以下15項目を確認し、全件PASS。

1. 仮パスワードでの初回ログイン
2. パスワード変更画面の表示
3. 新しいパスワードへの変更
4. 変更後の再ログイン
5. 管理画面トップの表示
6. 資格管理画面の表示
7. 試験版・分野管理画面の表示
8. 問題管理画面の表示
9. 問題一括登録画面の表示
10. 品質管理画面の表示
11. 教材管理画面の表示
12. 誤り報告管理画面の表示
13. 会員管理画面の表示
14. 管理者アカウント管理画面の表示
15. ログアウト

**STG05は実機受入合格・完了。** ゲスト14項目と管理者15項目の計29項目は、異なる配備SHAでの基本動作確認。DEV-022の総合テストおよび全受入条件の判定は残る。

## 認証ログの確認記録

2026年12月8日のオーナー報告では、アクセスログ `access_log_20261207`（13,450行）と検証環境の `debug.log` を検査した。既知のBasic認証パスワード、そのURLエンコード値、Base64認証情報、`Authorization` ヘッダー、診断用Cookieの検出は各0件。診断用アクセスの記録も0件で、検証環境へのアクセスと検査対象ログとの対応は未確認。認証ログは **一部確認済み・最終判定保留**。この検査の結果は対象ファイル内の検出件数に限る。

ホスト名の記録とエラーログの保存が無効だったことが原因候補。2026年12月8日にオーナーが「ホスト名の情報を残す」「エラーログを保存する」を有効化し、保存した。アクセスログ保存は有効、保存期間は3ヶ月、Webalizer公開は非公開。

設定変更後の診断アクセスと対応ログの照合は2026年12月9日以降に行う。

1. 制限した診断経路で認証成功・失敗と診断用Cookie付きのアクセスを行う。使い捨ての検証専用認証情報と診断用Cookie等で、検証Host・時刻・診断アクセスを対応するアクセス・エラー・プロキシ・PHP／アプリのログおよび転送先に照合する。
2. パスワード、`Authorization` ヘッダー、Cookie等の実値を出さず、対象ログ・時刻・確認結果だけを保全する。観測できないログ、診断アクセスに対応付けられないログ、証跡不足は未確認として記録する。秘密情報の記録が判明したときは閉鎖し、影響確認と該当資格の失効または変更、ログ設定修正後の再検査を行う。
3. 診断のため一時的に変更した閉鎖制御は終了後に復元し、承認済みの状態を照合する。全閉鎖時の確認値は検証・本番503と既存ブログ200。検証側の書込み再開はオーナー承認とSTG-J06の条件に従う。

## 検証配備・運用の条件

以下は今後の配備や運用で該当する条件。実機で確認済みの範囲は上の配備記録に記載した。cron・ワーカーの停止と排出、cronのUID、固定TLS経路を含む全入口、非公開領域の権限の確認は、上の実績で確認できた範囲を超える部分を残件として扱う。

1. 最新mainの完全SHAと同SHAのmain push全回帰成功を照合し、対象SHA・検証Host・作業窓のオーナー承認を得る。本番と検証の上位閉鎖を維持し、既存ブログへの影響を確認する。検証のcron・ワーカーの新規起動を止め、実行中の処理と接続を排出してから、書込み停止を確認する。
2. 正規HostのDocumentRoot、TLS・SNI・固定IP経路、初期ドメインと別名、静的・直接PHP・APIを含む上位閉鎖を照合する。ApacheのAuthConfigと認証ファイルの読取り、Web・CLI・cronの実行主体、環境別の保存先、0700／0600、各実行主体による必要な読取り・書込み、外部連携の停止または検証専用先を確認する。
3. 全ログと転送先の秘匿条件を確認する。実機の認証ログ最終確認は上記の手順で継続する。保留中に実施した初回配備とオーナー限定利用の承認範囲はSTG-J05・J06に記録する。[認証ログの確認記録](#認証ログの確認記録) · [正式承認](dev-021.md#stg-j05j07の正式承認)
4. 既存の公開仕様の調査記録とオーナーの実機証跡を使い、検証専用の接続設定と自契約内のDB名を照合する。個別承認前はアプリの起動を伴わない方法で、検証専用のreader/writer双方に対応する接続でDB名・UUID・`@@hostname`・ポート・実認証アカウント、`partial_revokes`・ロール・GRANT・可視スキーマを読み取りで確認する。想定外の結果があれば閉鎖を維持して停止する。照合後、オーナーは証跡と残存リスクを記録し、対象構成を個別承認する。承認内容を `sakura-shared-mysql.json` に反映し、未エスケープGRANTは既存の厳密な検査に合う場合に限り個別承認の対象とする。[個別承認](#さくら共有mysqlの個別承認)
5. ログ秘匿、停止と排出、配備経路、DB再照合・個別承認の各条件を満たした後、現行の整合バックアップを取得し、暗号化・読戻し・復元可能性を確認する。上位の書込み停止を維持して `check` → `dry-run` → 差分の `review`・承認 → `apply` → `status` の既存手順を使う。初回Basic認証の先行設定に必要な `review` は `check` の前に実施する。配備・投入・削除の都度DBと閉鎖を再検査し、未達があれば操作を停止する。[Basic認証の先行設定](#検証用basic認証と書込み停止) · [初回配備・日常更新](#初回配備日常更新)
6. 配備後も書込みとジョブの停止を維持してスモーク結果を保全する。オーナーの再開承認後に検証側の停止を解除し、承認したアクセスモード、非公開パス拒否、主要アプリ動作を架空データで検証する。CSP、通常Safari、承認後のcronを確認する。本番の閉鎖・公開・復元ゲートは既存の本番手順で管理する。

## DEV-021-STG-OPEN01 検証環境の一般閲覧切替

`staging-shikakumo.heibon-salaryman.com` の既定はBasic認証あり。一般閲覧はオーナーが対象SHAと `--staging-access=general` を承認し、検証用の `index.php` と `.htaccess` の差分承認を経て切り替える。既存の `basic.htpasswd` と `deploy-basic.json` は私有領域に保管する。一般閲覧を配備済みの環境でオプションを省略した通常更新は、現行HEADから生成した一般閲覧用 `.htaccess` と稼働ファイルが完全に一致する場合にそのモードを引き継ぐ。不明な状態ではBasicとして検査し、HTTP応答が合わなければ停止する。自動ランナーは公開制御ファイルに差分があれば個別レビュー待ちで停止する。

### 初回の切替と再開

1. 現行 `bin/deploy status`、`git rev-parse HEAD`、最新mainと対象SHAの全回帰成功、検証専用のHost・DocumentRoot・DB識別・GRANT、現行の匿名401とBasic認証付き204を照合する。初期ドメイン・別名でも検証の制限を越えられないこと、HTTPSは信頼したTLS終端経路でのみ成立することを確認する。異常時に検証Host全体を外部から閉じられる事業者側の制御を用意する。[検証配備・運用の条件](#検証配備運用の条件)
2. `write-window` と `aut-queue.stop` を有効にし、Web・cron・外部Work・自動作問・手動DB作業の新規実行を停止し、受付済みの要求、ジョブ、DB接続を排出する。停止前に無効だったジョブも記録する。現行SHAの整合点でDB・媒体を暗号化バックアップし、コード・設定・公開制御・AUT世代の原本も既存の承認済み保全手順で確保する。ハッシュ、ファイル読戻し、専用DBへの復元を確認する。archive方式では `verify`・`restore` と `prepare-deploy` を使い、読戻し済みの私有SQLを `BACKUP` に指定する。[AUTの保全と停止](#aut-005復元時の停止と独立再開) · [取得・読戻し・復元](aut-010-c-fix01.md#検証隔離復元)
3. `deployment/staging-window.template` の親ルールの差分を子ルールと併せて個別レビューする。上位の検証専用範囲を照合し、承認後に親ルールへ固定の `/robots.txt` と `/sitemap.xml` のCookieなしGET/HEADを追加する。書込み、Cookie付き要求、OAuth callbackを含む他の経路には503を維持する。親ルールの適用前に保存した現行版と差分を私有記録に残す。
4. `TARGET`、`PRIVATE`、対象SHAの私有 `deploy-$TARGET.php` を[初回配備・日常更新](#初回配備日常更新)の手順で準備する。以下を順に実行して差分を確認し、オーナーが対象SHA、切替方向、親子ルールの実差分を承認してから `apply` へ進む。公開ファイルの指定はレビュー対象と一致させる。

   ```sh
   php "$PRIVATE/deploy-$TARGET.php" check "$TARGET" --staging-access=general
   php "$PRIVATE/deploy-$TARGET.php" dry-run "$TARGET" --staging-access=general
   php "$PRIVATE/deploy-$TARGET.php" review "$TARGET" --staging-access=general
   # 上記の .before / .after の差分承認と暗号化バックアップの読戻しを済ませてから実行
   php "$PRIVATE/deploy-$TARGET.php" apply "$TARGET" --staging-access=general \
     --window-confirmed --backup "$BACKUP" --approve-public index.php .htaccess
   bin/deploy status
   ```

5. 変更前の検査は匿名401・認証付き204、変更後は匿名204を期待する。書込み停止中にトップHTMLとCSS、XML 200、robots.txt、正規Host/TLS、私有パス403と書込み503を照合する。サイトマップのURLは検証のトップ・資格一覧・公開資格詳細に限定する。書込み停止中の管理画面・会員画面等の503はアプリ認可の証拠と区別する。既存検証データの公開状態・表示権限を照合し、架空データを使う隔離試験と、必要に応じて外部を閉じた検証側で固定の読取り経路だけを許可する承認済みのスモークで、匿名の管理・会員・非公開APIの拒否と下書き・停止済み問題の非露出を確認する。
6. 検証用Google OAuthの利用、稼働ジョブの範囲、架空データ、ログ秘匿と連携先を照合し、結果をオーナーに提出する。オーナーが再開を承認した後、HTTP書込みと自動作問・外部ジョブはそれぞれ承認された範囲で再開する。書込み再開後はアプリ認可と試験用ゲスト動作を再確認する。異常があれば検証Host全体を外部から閉じ、停止状態を保って切戻す。

### Basic認証への切戻し

検証の書込み・自動作問・外部ジョブを再度停止して排出し、現在の配備SHAと暗号化バックアップの読戻しを確認する。正常な配備状態からは、上と同じ `check`・`dry-run`・`review`・`apply` を `--staging-access=basic` で実行する。同じ配備SHAが最新mainなら、そのSHAでも切戻せる。変更前は匿名204、変更後は匿名401・認証付き204、私有パス403、書込み503を確認する。認証付きサイトマップは200を返す。

`deployment.json` が残る中断や公開設定ドリフトでは、上位の検証専用閉鎖を維持する。最後に動作を確認したBasic構成の私有コピーを、対象パス・ハッシュ・権限を照合して `.htaccess`、`index.php` の順で原子的に戻す。新旧コード、DB migration、資産、AUT世代の整合と必要な復元を確認し、失敗記録を保全してから既存の障害復旧手順に従う。書込みやジョブの再開にはオーナーの別承認が必要。[確認、切戻し、cron](#確認切戻しcron)

検証の `robots.txt` は全クロール禁止で、サイトマップを含む応答の `X-Robots-Tag` は `noindex, nofollow, noarchive`。巡回・掲載抑止はクローラーが指示に従うことに依存し、検証URLが検索結果に出る場合がある。アクセスの可否はHTTPS・Host制限と認証・認可で決まる。検証サイトマップをGoogle Search Console等に送信しない。[設計と残存リスク](dev-021.md#dev-021-stg-open01-一般閲覧の設計)

## 検証環境のGoogle会員ログイン

対象は `staging-shikakumo.heibon-salaryman.com` のBasic認証下にあるオーナー限定の検証環境。Google Auth PlatformとOAuthクライアントはオーナーが検証専用プロジェクトに作成済み。検証の承認済み配備、下記の規約登録、実機ログ秘匿の確認を済ませてから、オーナーが有効にする。

### 実Googleを有効にする前のログ確認

2026年12月8日の診断 `shikakumo-logcheck-20261208T104406` ではBasic認証成功204、認証失敗401、架空のOAuth callback 303を観測した。対応するアクセスログ・エラーログは12月9日以降に照合予定。認可コードなどの非記録は未確認。[認証ログの確認記録](#認証ログの確認記録)

1. OAuthを無効にしたまま、診断の検証Host・JSTの時刻・パス・応答ステータスを記録する。再試験が必要な場合は、使い捨てBasic認証情報と、`code`・`state`・診断用Cookieにそれぞれ異なる架空値を使う。同じ時間帯に認証付きの204、認証なしの401、認証付きの `/account/login/callback` の303を観測する。実Googleへの遷移や実認可コードの採取は保留する。
2. 検証Hostと時刻、パス、ステータスを手掛かりに、さくらのアクセス・エラー、TLS終端・プロキシ、Apache、PHP、Cakeのログと転送先を照合する。架空値、Basic認証情報のBase64形、URLエンコード形、`Authorization`、`Cookie`、`Set-Cookie`、callbackのクエリ、トークンや秘密値を含み得るリクエスト・応答ダンプが保存されていないことを確認する。場所・時刻・対応件数・判定を記録し、実値やログ原文は共有資料から除く。対応行を識別できない場合や事業者内部のログを観測できない場合は未確認として残す。
3. アプリのcallbackはGETで、通常の応答に `Referrer-Policy: no-referrer` と `Cache-Control: private, no-store` を設定し、通常のリダイレクト先にはcallbackのクエリを引き継がない。Googleとの通信エラーは汎用の案内に変換する。Cakeの既存 `PrivateErrorLogger` は例外の型・ソース名・行を記録し、リクエスト情報・例外本文・トレースを除外する。これらの制御と、PHPを呼ぶ前にさくら側で付くアクセス・エラーログの制御はそれぞれ確認する。
4. クエリ等が記録される場合は、さくらに検証Host単位の除外可否と、前段・エラー・転送経路も含む適用範囲を確認する。管理可能なApacheではcallback用のアクセスログをメソッド・パス・ステータスなどに限定する。書式では `%U` を使い、リクエスト行 `%r`、クエリ `%q`、Refererや認証・Cookieのヘッダーを含めない。callbackだけをアクセスログの対象外にする案では、他の診断経路の記録と除外設定の根拠を確認し、エラー・前段側でも再試験する。同居ブログに及ぶログ設定の変更はオーナー判断を要する。
5. 検証Host単位の制御や事業者の非記録の裏付けを取れない場合は、有効化を保留して模擬認証を継続するか、ログを管理できる別の検証環境を用意するかをオーナーが判断する。別環境では前段も管理対象に含め、Basic認証、検証専用DBと資格情報、固定callbackの許可リスト、Google側の登録を改めて設計・承認する。

### 検証専用規約の登録

1. オーナーが[利用規約・プライバシーポリシー文案](dev-021.md#検証専用規約の文案)を確認し、確定した各本文をUTF-8テキストとして私有領域に保存する。対象は検証専用。検証側の書込み停止・cron排出と更新前バックアップを済ませ、既存の `bin/deploy check` で検証用の配置とDB接続を照合する。MySQLにも検証専用アカウントで接続し、`SELECT DATABASE(), @@server_uuid, CURRENT_USER(), @@hostname, @@port;` を[個別承認記録](#さくら共有mysqlの個別承認)と照合する。
2. 各本文のSHA-256を `sha256 -q <本文ファイルのパス>` で求める。実体ディレクトリ `$PRIVATE/policies`（0700）に、本文のバイト列を変えず `<小文字64桁のSHA-256>.txt` として置く。同じディレクトリに0600の一時ファイルを作り、内容・ハッシュを照合してから `ln` で新規パスを作り、一時ファイルを除去する。既に同名ファイルがあれば、単一リンクの正規ファイル・0600・同一ハッシュを確認して再利用する。不一致は作業を止めて来歴を確認する。
3. `policy_versions` の `policy_type`、`version_no`、`effective_from`、`requires_reconsent`、`LOWER(HEX(content_hash))` を確認する。以下の版名は初版の例。再実行時に両版が登録済みで、承認した本文のハッシュ・発効時刻・再同意フラグが一致し、両方が現行なら登録済みとして扱う。片方だけ存在する、内容が異なる、別の発効予定版がある場合はオーナーと照合する。改定時は別の版名で登録する。

両版が未登録なら、同じ接続で次のトランザクションを実行する。2つのプレースホルダーを各本文のSHA-256に置き換える。`ROW_COUNT()` が2で、本文のハッシュと発効日時を再照合できた場合に `COMMIT` する。異常時は `ROLLBACK` し、既存版・同意履歴は保持する。`requires_reconsent=1` により、旧版に同意した検証会員にも新しい文面を提示する。

```sql
START TRANSACTION;
SET @effective_at = UTC_TIMESTAMP(6);
INSERT INTO policy_versions
    (policy_type, version_no, effective_from, requires_reconsent, content_hash, created, modified)
SELECT draft.kind, 'staging-oauth01-v1', @effective_at, 1, UNHEX(draft.digest), @effective_at, @effective_at
FROM (
    SELECT 'TERMS' AS kind, '<TERMS_SHA256>' AS digest
    UNION ALL
    SELECT 'PRIVACY', '<PRIVACY_SHA256>'
) AS draft
WHERE DATABASE() = 'heibon-salaryman_workbooks_stg';
SELECT ROW_COUNT();
SELECT policy_type, version_no, effective_from, requires_reconsent, LOWER(HEX(content_hash)) AS sha256
FROM policy_versions
WHERE policy_type IN ('TERMS', 'PRIVACY') AND effective_from <= UTC_TIMESTAMP(6)
ORDER BY policy_type, effective_from DESC, id DESC;
```

### 設定、切替と実機試験

1. 承認済みの検証checkoutで、`/home/heibon-salaryman/.staging.workbooks-private/environment.json` の私有コピーに以下の4キーを追記する。2つのプレースホルダーはオーナー保管の検証専用クライアントIDとシークレットで置き換える。Google側ではWebクライアントと許可済みテストユーザーを確認し、承認済みリダイレクトURIを完全一致させる。スコープは `openid email`。資格情報はコマンド引数・履歴・チケット・チャットに転記せず、端末の記録を止めて編集する。

   ```json
   {
     "MEMBER_GOOGLE_STAGING_ENABLED": "1",
     "MEMBER_GOOGLE_CLIENT_ID": "<検証専用クライアントID>",
     "MEMBER_GOOGLE_CLIENT_SECRET": "<検証専用クライアントシークレット>",
     "MEMBER_GOOGLE_CALLBACK_URL": "https://staging-shikakumo.heibon-salaryman.com/account/login/callback"
   }
   ```

2. 既存キー、0700／0600、実体パスを確認し、[既存の設定置換手順](#検証環境の初回設定)で4キーを同時に反映する。既定は無効。フラグは文字列 `"0"` または未設定で無効、`"1"` で有効。無効時はOAuthの3キーを省略するか空文字にそろえる。部分設定、型・形式・callbackの不一致、Web・CLI・cronの上書き競合は起動前に拒否される。検証以外での `"1"` は拒否される。IDと秘密の組み合わせおよび所属プロジェクトは、オーナーがGoogle側の同一クライアントで照合する。
3. 書込み停止中は `php bin/deploy check <配備済みSHA>`、`php bin/deploy status` と `php bin/cake.php --help` を検証checkoutで実行する。cron再開前に同じ検証設定で `php bin/backup staging manual` の結果を確認する。
4. オーナー承認後に検証側の書込み停止を解除し、`/account/login` がBasic認証なしで401、認証ありでログインボタンを表示することを確認する。Basic認証を維持したブラウザーで検証用Googleアカウントを使い、規約2件の表示と未同意時の登録拒否、同意後の登録、本人のみの学習履歴、ゲスト履歴の確認付き移行、ログアウトと再ログイン、別ブラウザーのセッション分離、Google側の取消を確認する。応答ヘッダーとログの秘匿、GA4・広告・メール・PoCの停止、退会・復元ゲート、本番の閉鎖も照合する。判定は対象SHA・日時・環境・結果のみ記録する。
5. 設定異常やログ秘匿の未達が判明したら、検証側の書込みを停止し、フラグを `"0"` に変更すると同時にOAuthの3キーを取り除く。`check` と `status` を実行し、承認を得て検証を再開する場合はBasic認証とログインボタンの非表示を再確認する。既存セッションは従来の期限・失効手順で扱い、漏洩時は該当資格の失効・変更と影響確認を行う。

## 日次バックアップ

DEV-021-BKP01は、検証・本番のDB、公開画像、質問の非公開画像、規約文書を、D21-02Aで承認した環境別のサーバー内resticリポジトリへ暗号化保存する。検証から受け入れる。本番での実行・cron有効化は各公開段階の本番復元ゲート、全入口の排出と運用条件の確認、オーナー承認まで保留する。現行の本番構成ではCLIも復元ゲートで停止する。[ゲスト段階の取得条件](dev-021-guest-release.md#6-バックアップと復元) · [D21-02Aと残存リスク](dev-021.md#d21-02a-日次バックアップのサーバー内保管)

検証環境では `bin/backup staging <mode> --method=archive` でtar・gzip・OpenSSL方式を選択できる。代替方式の配備前取得、`--backup` に渡すSQL、復元、監視は専用手順を参照する。[AUT-010-C-FIX01](aut-010-c-fix01.md)

### 初回設定

| 環境 | checkout | 非公開領域 | DB照合 |
|---|---|---|---|
| 検証 `staging` | `$HOME/staging.workbooks` | `$HOME/.staging.workbooks-private` | 既存の `verification.json` と該当時の `sakura-shared-mysql.json`。DB名、接続先、UUID、認証アカウント、GRANTを検査 |
| 本番 `production` | `$HOME/workbooks` | `$HOME/.workbooks-private` | 既存の `DEPLOY_DB_*` 設定と本番の固定DB名・ホスト。DB名、接続先、UUID、認証ユーザーを検査 |

既存の `environment.json` とCakeのDB設定を読み、配備完了記録 `success.json` とクリーンなcheckoutの完全SHAを照合する。PHP CLIは配備と同じPHP 8.3系と `pdo_mysql`・`proc_open` を使用する。FreeBSDのカーネルロックはPHPの `flock()` から使い、`bin/deploy` と同じ `deploy.lock` を取得する。コマンドの解決先は配備と同様に確認する。

以下は承認済みの検証環境で使う。対象のPHP CLI、Git、MySQL版 `mysqldump` が `PATH` から解決されることを先に確認する。

```sh
umask 077
cd "$HOME/staging.workbooks" || exit 1
PRIVATE="$HOME/.staging.workbooks-private"
RESTIC="$HOME/.shikakumo-tools/bin/restic"
backup_repo() {
    "$RESTIC" --repo "$PRIVATE/restic-repository" \
        --password-file "$PRIVATE/restic-password" --no-cache "$@"
}
```

`PRIVATE` とリポジトリは0700、パスワードファイルは0600。検証・本番は別のパスワードで独立に初期化する。すでに初期化済みの検証リポジトリは `backup_repo snapshots` で照合して再利用する。新規の場合だけ次を実行し、鍵を別途保全する。

```sh
( set -C; openssl rand -hex 32 > "$PRIVATE/restic-password" ) &&
    backup_repo init
```

日次スナップショットに公開 `img/`、非公開媒体の `images/` にあるPNG/JPEG/WebP、規約のSHA-256名のテキスト、DB SQL、配備SHAを記録した `manifest.json` を含める。復旧時のコード・追跡済み資産は記録したSHAでGitHubから入手する。復元先を特定できるよう、DBとmanifestの元パスは非公開領域の `backup-work/` に固定する。

リポジトリ、復号鍵、ログ、作業コピー、取込途中のファイル、ファイルSession、認証設定は対象外。DB内の `admin_sessions` と `member_sessions` は定義のみ保存する。復旧用の `environment.json`、`config/app_local.php`、必要な公開設定と接続承認記録は、変更時に権限と来歴を確認し、環境別に暗号化して復旧担当の別保全領域で管理する。DB資格情報、外部サービスの秘密値、salt、署名鍵を履歴やログへ転記しない。resticの復号用パスワードは日次リポジトリと別のオーナー管理の鍵保管先にも保管し、別の担当経路から取り出せることを確認する。復元時は新しい失効epochと新しい署名鍵を用意する。ゲスト段階は会員ゼロの来歴と最新の世代証跡、会員段階は独立台帳と最新証跡を照合する。[ゲスト復元設計](dev-021-guest-release.md#62-復元と再開) · [会員復元ゲート](gap-005-011.md#本番公開前の必須ゲート)

### 手動取得・一覧・読戻し

承認済み版を配備したcheckoutで次を実行する。CLIを先に受け入れる場合は、レビュー済みの `bin/backup` を既存 `bin/deploy` と同様にGitから私有領域へ取り出し、checkoutを作業ディレクトリとしてそのファイルをPHPで実行する。

```sh
php bin/backup staging manual
backup_repo snapshots
# 日次経路と保持処理を検証する場合
php bin/backup staging daily
backup_repo snapshots --host workbooks-staging --tag staging,workbooks-daily
```

日次処理は取得成功後、ホストと環境・日次の両タグで限定して `forget --keep-within 30d --prune` を実行する。30日の起点は対象の最新の日次スナップショット。前回の失敗で新しい取得がないときは保持期限の整理も次回成功まで延期する。手動取得は `workbooks-manual`、配備前取得は既存の承認済み手順・タグを使う。`staging-smoke` とこれらの世代は日次削除の対象外。配備前の書込み停止・排出、同じ整合点の暗号化・復元確認と `bin/deploy --backup` の承認条件を適用する。

```sh
SNAPSHOT=<成功記録のスナップショットID>
READBACK=$(mktemp -d "$PRIVATE/restore.XXXXXXXX") || exit 1
backup_repo restore "$SNAPSHOT" --target "$READBACK" --verify
```

新CLIの復元結果は `READBACK` 以下に、元の `$HOME` からの相対階層で展開される。取得時に記録したファイルのハッシュ、または内容が変わっていない元ファイルとの `cmp -s` で照合し、SQL・manifestと画像・規約の件数と来歴を確認する。検証実機では2026年12月8日08:36:28 JSTに、restic 0.20.0で既存の `staging-smoke`（`2c816de3`、取得元79.149 KiB、保存容量13.767 KiB）のmysqldump・取得・ファイル読戻し・diffが成功した。新CLIの実機と専用DBへの実SQL復元は別途受け入れる。

### 専用DBへのSQL復元試験

検証から取得した架空データを使う。復元DBは承認済みの空の専用スキーマ `heibon-salaryman_workbooks_rst` とし、アプリ・ワーカーから切り離す。復元専用アカウントの実接続先・UUID・認証アカウントを独立した承認記録と照合し、権限が専用DBのみに限定され、本番・検証の稼働DBを操作できないことを先に確認する。MySQLオプションは0600の `$PRIVATE/restore-client.cnf` に設定する。

```sh
RESTORE_DB=heibon-salaryman_workbooks_rst
SQL="$READBACK/${PRIVATE##*/}/backup-work/database.sql"
MYSQL_TEST_LOGIN_FILE="$READBACK/.mylogin.cnf"
export MYSQL_TEST_LOGIN_FILE
mysql --defaults-file="$PRIVATE/restore-client.cnf" --database="$RESTORE_DB" \
    --batch -e 'SELECT DATABASE(), @@server_uuid, @@hostname, @@port, CURRENT_USER(); SHOW GRANTS; SHOW TABLES;'
# 承認記録との一致、専用DBの権限範囲、空のスキーマを確認した後に実行
mysql --defaults-file="$PRIVATE/restore-client.cnf" --database="$RESTORE_DB" --binary-mode < "$SQL"
```

表・外部キー・migration履歴・架空データの代表件数と、両認証Sessionテーブルが空であることを照合する。画像と規約をDBの参照・ハッシュと突き合わせ、所要時間と判定を記録する。承認済みの手順で試験用DBと平文読戻し領域を消去する。本番障害復旧では全入口を閉鎖・排出し、Session・旧操作文脈の失効と明示承認を経て再開する。ゲスト段階は会員ゼロの来歴とゲスト専用復元を検証し、会員段階は独立台帳に基づく再削除と会員復元ゲートを検証する。

### cronと障害時の確認

検証環境で手動取得、読戻し、専用DBへの復元、保持と失敗時の挙動を確認してから、承認された検証用cronへ登録する。cronのスケジューラがJSTなら `0 3 * * *`、UTCなら前日18時の `0 18 * * *` を使う。以下はJSTの例。`PATH` は承認済みのPHP CLI・Git・MySQLコマンドの実パスに合わせる。

```cron
PATH=/usr/local/bin:/usr/bin:/bin
0 3 * * * umask 077 && cd /home/heibon-salaryman/staging.workbooks && php -d display_errors=0 -d log_errors=0 bin/backup staging daily >> /home/heibon-salaryman/.staging.workbooks-private/backup-cron.log 2>/dev/null
```

stdoutと `backup-status.json` は対象環境、モード、開始・終了（JST）、結果、失敗工程、取得できた場合のスナップショットID、日次の最終成功日時、終了コードを記録する。D21-07Aにより、MVPでは外部監視・アラートを延期し、オーナーが環境別の `backup-status.json` の `last_success_at` と `backup-cron.log` を手動で読み、未記録・期待した実行窓を越えた欠測・失敗を確認する。障害・バックアップ失敗の発見遅延は残存リスクとし、サービス成長後に再評価する。手動取得では日次の最終成功日時を更新しない。排他を取れなかった実行はcronの要約に記録される。ログを0600で保持し、保存期間に従ってローテーションする。[D21-07A](dev-021.md#d21-07a-mvpの外部監視アラート延期)

異常時は結果の工程、DBの照合記録、配備の進行、媒体の存在と権限、空き容量、resticのスナップショット一覧を順に確認する。失敗後の復元候補は成功記録のIDに照合する。resticの保持工程だけが失敗した場合も、新規IDと失敗を記録し、日次の最終成功日時は前回値を維持する。原因解消後に再実行する。作業領域の平文は終了時に削除する。強制終了・電源断で残った場合は、配備ロックと子プロセスの停止を確認し、次回実行で残存物を清掃する。PHPにpcntlがある場合はSIGTERM・SIGINTでも後始末を行う。

DB内の業務行はInnoDBの `--single-transaction` の整合点から取得する。媒体は別時点で読み取るため、更新・削除が重なるとDBとファイルの対応がずれる場合がある。日次処理は公開状態や書込み停止を切り替えない。全媒体を揃えた整合バックアップが必要な配備・復元では、既存の承認済み停止窓と排出手順を適用する。

## 正式公開後の通常デプロイ（未解禁）

配備済みの初回コードでは通常の本番 `check` と `apply` を拒否する。GUEST03は閉鎖下で承認したゲスト専用候補ランナーから通常配備する経路を追加した。公開前の開始・完了記録を維持し、本番で `--bootstrap` を通常更新に再利用しない。ゲストの初回通常配備には、既存の二重閉鎖と初回記録を起点に、会員ゼロの来歴・全入口停止と排出・整合バックアップ・ゲスト復元・失効・オーナーの明示再開を受け入れる。会員・退会・独立台帳・会員復元ゲートは第2段階の必須条件。いずれの段階も現在は通常配備と公開を解禁していない。[ゲストの通常配備](dev-021-guest-release.md#5-本番通常配備) · [会員公開の必須ゲート](gap-005-011.md#本番公開前の必須ゲート)

本番cronはゲート実装・周期承認後に設定する。件数照会にはWebと同じ非公開checkout・私有設定・実行UIDで `cd /home/heibon-salaryman/workbooks && /確認済みの絶対パス/php bin/cake.php purge_guest_sessions` を呼ぶ。[ジョブ別条件](dev-021.md#ジョブ一覧と閉鎖手順)

### DEV-021-GUEST03 ゲスト専用の通常配備

既存の二重閉鎖、初回記録、ゲスト専用の独立証跡を照合した後、オーナーが非公開の候補checkoutから通常更新を行う。取得、検証済み専用DB読戻し、上位閉鎖、運用署名と公開ファイル差分を同じ窓に固定する。実機での適用と公開の判定は別工程。[GUEST04 実機受入手順](dev-021-guest04-runbook.md)

### ゲスト配備と復元の隔離試験

リポジトリ直下で実行する。復元試験はDockerとrestic 0.20.0を使用し、隔離MySQLの実SQL、専用アカウントの拒否条件、媒体と失効を確認する。全回帰CIでは両MySQL版を必須ステップに含める。

```sh
GUEST03_RESTIC=/確認済みの絶対パス/restic bin/codex-dev exec bash tests/Support/Deployment/run-guest-restore.sh 8.0.46
GUEST03_RESTIC=/確認済みの絶対パス/restic bin/codex-dev exec bash tests/Support/Deployment/run-guest-restore.sh 8.4.13
```

通常配備は既存のnative MySQL 8.4.13、`rsync`、同じPHP版を読み込むローカルApacheを使う。 `DEPLOY_TEST_HTTPD` と `DEPLOY_TEST_MODULES` にApacheとモジュールの絶対パスを渡し、必要に応じて `DEPLOY_TEST_PHP_MODULE` を設定する。GitHubの応答は試験用で、HTTP・TLSとApache Basic、MySQL・resticは実処理。初回と2回目の通常配備、署名、排出、スモーク、明示的再開を一時checkoutで検査する。

```sh
GUEST03_RESTIC=/確認済みの絶対パス/restic bin/codex-dev exec bash tests/Support/Deployment/run-guest-deploy.sh
DEPLOY_TEST_MODE=bootstrap bin/codex-dev exec bash tests/Support/Deployment/run.sh
DEPLOY_TEST_MODE=bootstrap DEPLOY_TEST_BOOTSTRAP_ABORT=1 bin/codex-dev exec bash tests/Support/Deployment/run.sh
```

bootstrapの2実行は旧キャッシュ工程と中断後の閉鎖・再実行拒否を検査する。[レビュー対応の記録](dev-021-guest-release.md#dev-021-guest03-rev01のレビュー対応) · [障害時の手動復旧](dev-021-guest04-runbook.md#障害時の手動復旧)

### DEV-021-AFF01 教材リンク形式の追加

承認済みの通常更新で `dry-run` の未適用migration `20261208000001` を確認する。整合バックアップを取得し、適用後は履歴と47表412列、既存URL行の `affiliate_html IS NULL`、対象HTML行の原本と対応URLを照合する。初回構築で使用した固定migration基準と本番の公開ゲートは従来どおり。初回構築の再実行は行わない。

DBダンプには `affiliate_html` と `affiliate_url` の両方が含まれる。取得・読戻し・復元は既存の暗号化、非公開設定、停止・隔離条件に従う。復元後はバックアップ世代を照合し、表示の再開前にコードとDBを整合させ、承認設定と原本を再確認する。公式HTMLの登録済み行がある状態で列を削除するmigrationの巻戻しは拒否する。Basic認証下の検証環境で実案件は有効化しない。[登録と実機受入](dev-020.md#dev-021-aff01-楽天公式テキストリンク)

## AUT-005のスキーマと証跡復元

通常配備の未適用migrationに `20261211000001` が現れる。旧ゲスト世代からの前進では必要に応じてAFF01を先に適用する。初回bootstrapの固定基準、ゲストの閉鎖・承認・バックアップ確認、全回帰と署名済み配備承認を維持する。ゲストの通常配備はAUT-005のmigrationツリーを固定照合する。適用後は49業務表432列、migration履歴18件と新規2表の制約・件数を照合する。

DBダンプは登録結果・原本と登録済み版への関連を含む。旧16・17件の媒体は対応するスキーマで隔離復元を検査する。18件の媒体は追加2表、外部キー、取得時の件数も検査する。Drive上にある結果をDBの復元世代が欠く場合は登録と結果再送を停止し、確定結果を保持するバックアップ世代を確認する。

日次のファイル保全にはAUTの私有キューとDriveの原本が含まれない。キューを運用する場合は、配備・復元前や停止・排出時の既存の環境別暗号化保全に以下を追加する。通常の運用でも確定結果と外部証跡を追跡できるよう、発行・受付・登録・送信・移動の記録を保持し、保全世代間の差分を照合する。

- 私有側は `aut-queue-state.json`、`aut-queue-profile.json`、`aut-official/`、`drive-work/queue-publication.json`、`support-receipt-*.json` と `support-issuance-*.json` の対、`verification-*.json`、監査ログと実行記録の必要分を取得する。送信不明の `pending-support.zip`、採用済みまたは処理中の完成・証跡ZIPの元バイト、未送信の確定結果に関わる記録も含める。再取得できる一時ファイルは照合済みの原本を確認してから整理する。
- Drive側は固定3ファイルの現行バイトと処理に使用した支援版、入力／結果シートの照合記録、実行要求・チェックポイント・完成ZIP・観測JSON・証跡ZIP（移動済みを含む）を承認範囲内で保全する。原本を読戻し、Drive ID・親・版・サイズ・生SHA-256と、オーナーが照合できる保管参照を残す。配備SHA・環境・取得時刻・キュー世代／更新番号・DB取得点と保全IDで対応付け、暗号化したコピーの読戻しを確認する。
- 資格情報と鍵は既存の別保管を使う。私有ルート全体の収集は避け、対象を上記の許可範囲に絞る。原本の保持は問題版の管理期間とオーナー承認に従う。[AUT-009の保全・容量条件](aut-009.md#バックアップと世代の照合)

`content-drive` は既存の `deploy.lock`、書込み停止、復元停止と環境別のDB接続先確認を使用する。配備先の `registration_enabled` を既定値のまま運用する。正式ルールと受信経路はAUT-007・008の受入を経る。[停止・再開・再送](aut-005.md#結果と再開)

### AUT-005復元時の停止と独立再開

稼働DBの復元・接続先切替に、次の確認を組み込む。自動登録の再開承認は、サイトの書込みや公開の再開承認と別に記録する。

1. 復元作業窓を開く前に、Work・cronと手動の支援発行、キュー処理、登録、結果更新を止める。キュー運用時は私有 `aut-queue.stop` を置き、既存の停止・排出手順で `deploy.lock` 配下の実行を排出する。対象環境の私有 `drive.json` を `registration_enabled: "0"` とし、キュー運用時は `queue_registration_enabled: "0"` も設定する。復元後の起動設定も停止値とする。
2. 対象環境、採用するバックアップのID・取得時刻とDBの実接続先を記録する。照合には固定Drive結果ファイルの読取りと、復元したDBの `aut_registration_results` の読み取りを使用する。DriveのファイルID・版・SHA-256、結果IDごとの全内容、未送信のDB結果を照合し、Drive側だけの結果や内容の差が残る間は停止を継続する。停止ゲートが有効な間のDrive照合は、承認済みの読取り専用手段で行う。
3. バックアップの取得点から障害・排出までの実行記録、控えた台帳、受付・処理中のZIPを照合する。キュー運用時は私有の確定結果とDB、固定キューの環境・世代・番号・版と発行記録を比較する。送信中の固定キューは予定バイトとサイズ・版の進行まで照合する。DBコミット後・Drive送信前の結果は、そのコミットを含まないDBへ復元すると両台帳に現れない。未確定のコミットや欠落の可能性を解消できるバックアップと保全証跡を突き合わせる。解消できるまで自動登録を停止し、結果不明の依頼は同じZIPで照合する。世代不一致を台帳の初期化や上書きで解消しない。
4. オーナーが照合結果、残る未送信結果、再開対象と時刻を個別承認する。承認後、正式ルールと信頼済み受信経路が有効な環境で設定を戻す。キュー運用時は停止ゲート解除後、DB先行の確定結果を `queue-register` で読戻しまで確認し、結果→キュー→Workの順で運用を再開する。キューの入力シートIDが設定されていないAUT-005経路では `resend-results` を使う。[結果台帳と再送](aut-005.md#結果と再開) · [キューの停止・排出・復旧](aut-008.md#停止排出復旧)

## AUT-015 制作設定の保全

[Profiles／Allocationsの列定義・移行・運用](aut-015.md) を参照。検証配備の暗号化AUT保全では、既存Queue読取りに加え同じ入力スプレッドシートのProfiles／Allocations全体をGETで保存する。取得不能は省略せず停止する。発行時の固定設定原本 `aut-production-<64桁sha256>.json` を既存aut-batch-state.jsonとともに保全する。依頼のproduction_ref（原本SHA・取得版）と原本の実バイトSHAを復元時に照合する。同一設定は取得版が違っても原本を再利用する。旧インライン原本も維持する。旧版へ戻す場合も新原本を削除せず、既存の停止・排出・世代照合を行う。書込み権限や書込み対象URLの追加はない。実機切替は未実施。

## AUT-017 の夜間運用・復元と切替

### 夜間バッチ

環境ごとに既存のジョブ実行ユーザーと絶対パスのPHPを使い、対象の配備ディレクトリで起動する。cronのタイムゾーンを実機で確認し、発行を **JST 04:00** に合わせる。UTCで動くcronでは前日19:00に相当する。ChatGPTの定期制作は **JST 04:10**。受信は既存の定期受信時間枠を使い、定期受信コマンドを置き換える。

| 実行 | リポジトリ直下で実行するコマンド |
| --- | --- |
| 発行 | `php bin/content-drive aut017-issue` |
| 定期受信と復旧照合 | `php bin/content-drive aut017-receive` |

検証でのJST発行行のひな形（切替承認後にPHPの実パスへ置き換える）。

```cron
# 0 4 * * * umask 077 && cd /home/heibon-salaryman/staging.workbooks && APP_ENV=staging /ABSOLUTE/PHP bin/content-drive aut017-issue >> /home/heibon-salaryman/.staging.workbooks-private/aut017-cron.log 2>&1
```

既存の環境別 `APP_ENV` とログ出力先を継承し、標準出力と標準エラーを私有のバッチログに保存する。JSON記録の `state`・`reason`・`receipts` と終了値を確認する。ロック競合、通信エラー、未照合は次の受信枠で照合する。定期受信からの発行再試行は当日に固定済みの原本に限る。通常の停止・再開は管理画面の作問設定を使う。配備・復元時は既存の `deploy.lock`、`write-window` と `aut-queue.stop` を使い、実行中の外部作問も排出する。

### AUT-017の随時発行

本番・検証とも対象環境の通常ジョブ実行ユーザー、`APP_ENV`、配備ディレクトリを使う。当日の終端結果と原本照合を確認してから、[IMP01-Bのサービス・CLI契約](aut-017.md#imp01-bのサービスcli契約) の追加発行または再作問コマンドを明示的に実行する。応答不明時は同じ引数で再実行するか、当日の定期受信で照合する。発行が確認できたら `day_sha256` とキューのUUIDを照合し、対象環境の当日分を既存の共通制作手順で起動する。04:00の通常発行、04:10のWork起動、定期受信は既存の設定を使う。

管理画面からの操作は「自動作問管理」→「随時作問」または「実行履歴」を使う。Webは対象環境の同じcheckoutから `/usr/local/bin/php` で `bin/content-drive` を実行する。配備前に本番・検証それぞれで、Web実行ユーザーから同じPHP CLIと `proc_open` を使えること、私有ディレクトリの既存権限でCLIが起動できることを隔離手順で確認する。CLIの起動や環境照合に失敗した場合は画面に理由を表示し、設定を確認する。管理画面の配布確認はAIの起動を示さない。 [画面操作と復旧](aut-017.md#imp01-bの管理画面)

後続の発行が固定Driveファイルを更新しても、私有領域の発行ZIP・キュー・提出原本は保持する。復元時は発行単位ごとの原本とDBを同じ保全世代から復元し、Driveの固定ペアは最新の発行連番の配布記録と照合する。未確認が残る間は既存の停止ゲートを維持する。

### バックアップと復元

1. 復元や切替の前はサーバーと外部タスクの書込みを停止し、排出を確認する。既存の環境別暗号化バックアップに、5テーブルを含むSQLと `aut017-preservation.json`、私有 `drive-work` の発行・受信原本、比較投影と登録確定記録が入る。検証配備の補完では新旧の固定Driveファイル、提出一覧と参照されるファイルを照合する。旧Sheetsの読取りは旧証跡の保全工程に限る。
2. `unconfirmed` を依頼ごとに確認する。途中・部分提出、容量超過、原本を開けない場合は未確認を記録する。一時領域の原票は `temporary_work` で要確認とし、永続の保全件数には含めない。暗号化方式・保存期間・環境別保管は既存手順に従う。
3. 既存の隔離復元先に暗号化媒体とSQLを読み戻す。復元先の接続を承認済みの専用DBと照合した上で、アプリの `Aut017Preservation::verifyRestored($db, $private, $manifest, $environment)` に復元した私有ルートとインベントリを渡し、DB行・関連記録・原本SHA-256を照合する。本番ゲストの既存隔離復元処理ではこの照合を実行する。
4. 再開前に、停止直前のDB・確定記録、固定キューと日別ZIPの実ID・版・SHA-256、提出フォルダ全ページを復元世代と比較する。コミット応答を失った依頼と、バックアップより新しい登録・公開・Drive成果物を確認する。差分があるときは先に新しい保存世代または保全済み原本で整合を回復する。最新世代を証明できない間は、書込み停止と外部タスク停止を維持する。

### 停止・保全・切替・受入・切戻し

1. **停止**　旧ChatGPT定期実行・手動Work、`queue-tick`・`queue-register`・旧支援更新や結果再送のcronを停止・排出する。旧依頼の処置、結果反映・移動結果、公開状態を照合する。旧定期実行が残っている間は新方式を開始しない。
2. **保全**　旧Queue・Profiles・Allocations・Results／ResultsV2、固定Driveファイル、旧私有承認・品質ルール・設定・公式比較原本・監査を保存する。旧承認CLIとSheets編集経路を運用から外す。保存したIDとログ、既存の登録・公開履歴を維持する。
3. **切替**　同じ環境の `drive.json` に新しい固定IDを照合し、承認後に `aut017_enabled` で有効化する。この切替フラグが有効な間、サーバーは旧AUTの発行・登録・設定変更を拒否する。旧設定の `production-config-rollback` も対象とする。状態参照、設定のDry Run、保全用の読取りは利用できる。管理画面で配備済み制作設定、資格・試験版、予約を確認する。
4. **受入**　AUT-017-10で既存受信枠とJST 04:00の発行を接続し、ChatGPTの定期タスクをJST 04:10に切り替える。対象環境、固定ID、提出の読戻し、登録件数とS051、停止・再実行・保全を実AI・実Driveで確認し、オーナーが再開を承認する。
5. **切戻し**　新作問の停止と外部タスク・cronの排出後に、DB・Drive・私有原本の現世代を保全する。未確定依頼と登録済みUUID、下書き・公開状態を照合して、旧側の再開対象から済みの制作を外す。オーナー承認後に切替フラグを戻し、確認できた旧構成を受信、発行、外部Workの順に戻す。

## IMP-AD-003-A 資格紹介・教材カタログの世代更新

- 第19世代の前進マイグレーション `20261213000001` は第18世代の履歴・物理定義の照合を要求する。既存第16・17世代からは従来の移行を順に適用する。MySQLのDDLが途中で中断した場合、再実行で自動補修せず閉鎖を維持する。取得済みバックアップとDDL・履歴を突き合わせ、承認済みの隔離復元からやり直す。
- ゲストの保全・隔離復元は記録された第16〜19世代の定義と履歴を使用する。旧ダンプを元の世代で隔離復元し、件数・参照・画像を照合する。第19世代の稼働コードでの復元確認は、照合が完了してから同じ隔離DBへ承認済み移行を適用する。初回bootstrapの確認は固定された第16世代の契約を使用する。本番側の書込み、復元・セッション失効・再開の承認は従来の手順に従う。
- 新世代の媒体には教材画像の下書き・停止中の実体と取込明細・承認結果を含める。教材画像は既存私有画像ルートの `material-images/` に格納される。保全時はDB行と実体のパス・MIME・サイズ・ハッシュを照合し、欠損・不一致や分類外ファイルがあれば停止する。退会の隔離SQL媒体では画像実体を専用コメントとして同一保全ファイルに収録し、隔離復元でDB行と照合する。既存作問画像のパス、旧教材からの参照、媒体の履歴照合を維持する。
- DEV-021-DEPLOY-AUTO01の隔離保全は教材画像を既存の暗号化アーカイブ・SHA-256照合に含める。複数環境間の復元を行う場合は既存の専用DB・専用資格情報を使い、記録された世代と画像を照合した後に前進移行する。停止、排出、共有ロック、適用後検査、明示承認による再開は従来の手順に従う。[確定設計](imp-ad-002-rev01.md#10-imp-ad-003-a-実装差分)

### 教材画像の登録中断からの復旧（IMP-AD-003-A-REV01）

教材画像の登録は私有画像ルートの `imports/.material-images.lock` で直列化する。登録時のロールバックが確定し、書込み先DBでパスの参照がなく、この登録で新規保存した実体の一致を確認できる場合に限り、その実体を回収する。コミット結果が不明な場合は実体を保全する。

1. 登録が中断した場合は、許諾確認済みの同じコード・画像バイト・代替テキスト・権利記録で再送する。書込み先DBのロック付き読取りで同じ行と実体を確認できれば既存IDを返す。行がなく、保存済みの実体が入力と一致する場合は、その実体を使って行を登録する。既存行・実体の不一致はエラーとして扱う。
2. 再送で照合できない場合や `.pending-*` が残った場合は、既存の停止・排出を維持して、実行中の教材画像登録がないことを確認する。書込み先DBで対象コードと格納パスを照合し、参照行がある実体は保全する。参照がないと確定できたファイルだけを、個別に画像ルート外の私有領域へ隔離する。DBに接続できない場合は確定まで移動を保留する。一括消去は行わない。
3. 教材画像の棚卸しと既存バックアップの読戻しを再実行する。分類外ファイル、参照実体の欠損、ハッシュ不一致が残る間はバックアップと自動配備の停止を維持する。復旧後の再開は既存の承認手順に従う。
