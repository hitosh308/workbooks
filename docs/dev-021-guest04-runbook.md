# DEV-021-GUEST04 実機受入手順

ここに記載するサーバー操作、資格情報、署名、承認はオーナーが扱う。GUEST03ではCodex Cloud内に実装と隔離試験を置いた。配備対象はPRがmainに統合された後の完全SHAと、そのSHAのmain push全回帰成功。GUEST04の作業窓では一般公開を閉じ、公開判断はDEV-024で行う。

本番は `/home/heibon-salaryman/workbooks`、検証は `/home/heibon-salaryman/staging.workbooks`。対応する公開先は `/home/heibon-salaryman/www/` 以下の同名ディレクトリ。私有設定は `~/.workbooks-private` と `~/.staging.workbooks-private` に分離する。正式URLは `https://shikakumo.heibon-salaryman.com/`。PHPは実機で照合した8.3以上の絶対パスを `PHP` に設定する。端末の録画、シェルのトレース、資格情報・署名鍵を含むファイルの表示を止めてから作業する。

## 1. 検証への差分配備

検証checkoutをcwdとし、正規TLS、Basic認証、対象限定の親の書込み停止、専用DBのreaderとwriterを [検証配備手順](deployment.md#検証配備運用の条件) で再照合する。検証側のcronと子プロセスを排出して整合バックアップを取り、既存の `bin/deploy check`、`dry-run`、`review`、`apply`、`status` を実行する。承認には対象SHAと公開設定差分を含める。失敗時はBasic認証と書込み停止を維持し、`deployment.json` の工程を確認する。

## 2. ゲスト相当の動作検査

まず発行元をCloud内の隔離MySQLとし、`DEV021_GUEST_RELEASE=1 bin/codex-dev exec bash tests/Support/Dev008/run.sh` で会員入口拒否、ゲスト学習、管理者・コンテンツの動作を再現する。実機の検証は既存の `APP_ENV=staging`、Basic認証、架空データ、外部送信停止とし、同じ画面と資産、モジュール版PHP、CSP・Cookie・ログを確認する。本番専用のゲートと閉鎖内確認は以下の対象で検査する。

## 3. 本番の閉鎖と来歴

本番checkoutをcwdとし、初回配備記録、保全した初回承認、当時のSHAとMySQL同定記録をオーナーの別保管先で照合する。上位と子の二重閉鎖を観測する。別回線から正規・別名・初期Host、HTTP/HTTPS、静的画像・CSS、直接PHP、Web・API・管理、エラーとキャッシュを確認する。既存ブログの代表URLは期待した正常応答を維持する。nginx直配信等でPHPを通らない資産がある場合は、同等の独立フェンスを実測できるまで停止する。

cron停止、旧PHP/CLI/子プロセスとトランザクション完了、phpMyAdmin・SQL・媒体の直接作業停止を確認する。旧版には共有許可が存在しないため、既存の閉鎖が継続した記録と排出の実測が初回の前提。会員利用歴、旧DB、ログ、一時領域、旧媒体と派生バックアップについて証跡を比較する。来歴不明または会員利用の痕跡が一つでもあれば閉鎖を維持して停止する。初回の開始・完了・承認記録は保全する。

## 4. 本番ライフサイクル

本番checkoutの親子閉鎖下で以下を準備する。`CANDIDATE="$PRIVATE/guest-candidate"` とし、モード0700の非公開の別checkoutに承認済みmain SHAを取得し、Composer lockから依存を導入する。候補と本番の両方でGit状態を確認する。候補の私有 `config/app_local.php` は稼働checkoutと同じバイト列を0600で用意する。候補の `tmp/sessions` と関連キャッシュ、ログ用ディレクトリを私有で作る。コード、依存ファイル、私有設定の置き場を公開領域と分ける。候補のコマンドもcwdは本番checkoutに固定する。

```sh
umask 077
PRIVATE=/home/heibon-salaryman/.workbooks-private
CANDIDATE="$PRIVATE/guest-candidate"
RELEASE="$PRIVATE/guest-release"
cd /home/heibon-salaryman/workbooks
```

両環境の `environment.json` 等を別途暗号化保全する。既存の本番設定に `APP_RELEASE_MODE=guest`、`APP_GUEST_OWNER_KEY_SHA256`、固定の `QUESTION_MEDIA_ROOT=$PRIVATE/media` と `MEMBER_POLICY_ROOT=$PRIVATE/policies` を加える。既存のsaltとepoch・鍵はこの段階で維持する。 `APP_ENV=production` と正規URL、公開パス、`DEBUG=false` を維持する。本番の `tmp/sessions`・私有媒体ルート・規約ルートは0700。公開用規約本文の照合値はオーナー承認後に設定する。固定設定とディレクトリを照合して `"$PHP" "$CANDIDATE/bin/guest-release" prepare` を実行する。

`$RELEASE/live-db.json` と `restore-db.json` はオーナーが実観測と承認記録から作成する。以下のキーはすべてJSON文字列。

| キー | 観測と照合 |
| --- | --- |
| `database`, `host`, `port` | 本番 `heibon-salaryman_workbooks` と専用 `heibon-salaryman_workbooks_rst`。現在の承認ホストは `mysql3120.db.sakura.ne.jp`。検証 `heibon-salaryman_workbooks_stg` と資格を分ける |
| `uuid`, `server_hostname`, `user`, `account` | `@@server_uuid`、`@@hostname`、設定ログイン名、`CURRENT_USER()` の認証済みアカウント。reader・writerを個別に確認する |
| `grants`, `allow_unescaped_grant` | Cロケールでソートした `SHOW GRANTS` の値を各行LF付きでSHA-256化する。原則 `no`。STG-J03/J04相当の個別承認がある対象だけ `yes`。`partial_revokes=0` で既定の照合はエスケープ付きのDB範囲 |

両接続のUTC、`CURRENT_ROLE()=NONE`、`partial_revokes`、GRANT・可視DBを別途照合する。他スキーマに権限がある、実際のプロバイダ構成で専用DBを分離できない、あるいは対象MySQLのメタデータに合わない場合は中止。専用DBのパスワードは `restore-credentials.json` に `password` と `profile`（`"$PHP" "$CANDIDATE/bin/guest-release" restore-profile` が返すダイジェスト）のみ置く。権限はDBごとに固定し、通常運用中の運営者直書きと権限変更は止める。

### 専用復元DBの共有MySQL例外

GUEST04でオーナーが例外の採否を承認する。対象は `mysql3120.db.sakura.ne.jp`、UUID `a8cb78c3-e172-11f1-a547-5254008f6afc`、DB・ログイン名 `heibon-salaryman_workbooks_rst`、実認証アカウント `heibon-salaryman_workbooks_rst@%`。ポートと実サーバー名も承認記録と実測を照合する。`partial_revokes=0` では次の2行の全文と、ソート済み全文ハッシュが一致する場合に限り、`allow_unescaped_grant=yes` を使う。

```sql
GRANT USAGE ON *.* TO `heibon-salaryman_workbooks_rst`@`%`
GRANT ALL PRIVILEGES ON `heibon-salaryman_workbooks_rst`.* TO `heibon-salaryman_workbooks_rst`@`%`
```

`CURRENT_ROLE()=NONE` と、可視DBが復元DBと `information_schema`、`performance_schema` の範囲であることを確認する。本番・検証DBへの接続は拒否されることを専用資格で照合する。実機の個別承認には承認者、日時、実測証跡と対象プロファイルのハッシュを残し、`restore.json` の `destination` にそのハッシュを署名する。

ワイルドカード扱いの `_` に一致する将来のDB名との衝突リスクが残る。DB名・権限の追加や変更は作業窓の外でも台帳で事前照合し、該当パターンの新設を避ける。追加の可視DB、追加GRANT、ロール、権限変更、接続先の不一致を検知したら閉鎖を維持して作業を停止する。既存の実機権限はオーナー確認の対象。


`lineage.json` では `continuous_closure`、`drained`、`legacy_media`、`member_history`、`owner_acceptance` に対応する証跡のSHA-256を文字列で記録する。初回配備とDBの同定記録は関連証跡に含める。 `initial-binding` の値、対象と証跡を所有者側の別端末・別保管先と照合する。下記の署名方法で `initialize.json` と `witness.json` を発行し、`initialize` を実行する。 `bootstrap-success.json` と `lifecycle.json` が作られ、状態はCLOSEDを維持する。作成途中の記録、欠落、巻戻りはオーナーが独立保全と照合するまで作業を止める。

### オーナー署名と独立保全

署名秘密鍵はオーナーの別端末で管理する。例として `openssl genpkey -algorithm RSA -pkeyopt rsa_keygen_bits:3072 -out owner-private.pem` で専用鍵を作り、`openssl pkey -in owner-private.pem -pubout -out owner-public.pem` で書き出した公開鍵だけを0600でサーバーに配置する。公開鍵ファイルのSHA-256を `APP_GUEST_OWNER_KEY_SHA256` に固定する。

すべての承認JSONは値を文字列で作り、`environment=production`、`operation`、`expires`（24時間以内のUTC Unix秒文字列、witnessのみ期限なし）を含める。署名前のフィールドをキー昇順、UTF-8、スラッシュ非エスケープ、空白・末尾改行なしでJSON化したバイト列を `openssl dgst -sha256 -sign owner-private.pem -out signature.bin payload.json` で署名する。 `openssl base64 -A -in signature.bin` を `signature` キーの値とし、合成した承認を0600で `$RELEASE/<operation>.json` に原子的に置く。 `binding` は秘密を含まない環境・閉鎖世代・ライフサイクル・DB・SHA・設定の照合値を返す。

初回の世代は別端末で生成する64桁小文字hex。 `initialize` は `initial-binding` の全項目と `generation` を署名する。署名する `witness` は `generation` と、次の順序のライフサイクルJSONのSHA-256を `lifecycle` に持つ。生成するライフサイクルJSONは `environment,state,generation,first_sha,bootstrap,lineage,database` の順、空白と改行なし、`state=guest-only`。`first_sha` は `initial-binding` の `sha`。正式な `lifecycle.json` とダイジェスト・世代・初回証跡・最新運用窓をサーバー外で保全する。配備・復元・再開の各署名前に、別保全先の最新版と照合する。サーバーが全面的に巻き戻ったときは親の閉鎖を先に行い、オーナーの別保全記録から照合を再開する。 `member-enabled` の昇格と第2段階の手順は別工程。

## 5. バックアップ準備

本番専用のresticリポジトリ、復号パスワード、作業領域・目録を用意する。resticは `/home/heibon-salaryman/.shikakumo-tools/bin/restic`。既存リポジトリを初期化し直す前に、用途、環境、鍵と旧媒体の来歴を確認する。リポジトリは0700、パスワードは0600。`$RELEASE/backup-key.json` に鍵とは独立した64桁hexの `generation` を置く。復旧用設定、鍵、公開制御とDBの承認記録は別端末で暗号化保全し、復号資格と別管理する。

## 6. 更新前整合バックアップ

`binding` の値と対象候補SHAを `candidate` に含めて `predeploy.json` を署名する。閉鎖継続と排出確認を条件に `"$PHP" "$CANDIDATE/bin/backup" production predeploy` を実行する。`snapshot_id` の完全値と `snapshot <ID>` の `catalogue` を記録する。同じ閉鎖世代で手順10の専用DB復元を先に実施し、`<ID>.verified.json` を得てから手順7へ進む。この間の本番DB・画像・規約の人手操作を止める。失敗時は閉鎖を維持し、成功時刻や目録を手で進めない。

## 7. 本番初回通常デプロイ

本番のcwdを維持する。 `git fetch origin main` の後、現在の `main` が初回成功SHA、候補 `TARGET` が取得済み `origin/main` の完全SHAで、main CIが成功していることを照合する。以下の検査で承認済みAFF01のみ未適用と出ることを確認する。既に17件の場合、未適用は0件。未知のDDL・履歴・権限や公開制御差分が出た場合は停止する。

```sh
"$PHP" "$CANDIDATE/bin/deploy" check "$TARGET"
"$PHP" "$CANDIDATE/bin/deploy" dry-run "$TARGET"
"$PHP" "$CANDIDATE/bin/deploy" review "$TARGET"
```

署名する `deploy.json` は現在の `binding`、`candidate`、`snapshot`、`catalogue`、`public`（私有 `review/manifest.json` のSHA-256）を持つ。`"$PHP" "$CANDIDATE/bin/deploy" apply "$TARGET" --backup "$ID" --approve-public index.php .htaccess` を使う。差分のあるファイルだけを列挙し、差分がなければオプション自体を省く。 `apply` はGit・Composer・migration・資産・公開設定・キャッシュ・外向け閉鎖を確認し、完了記録とCLOSEDを残す。 `--bootstrap` の再利用は禁止。中断時は `deployment.json` とロック、子プロセス、SQL履歴を照合し、前進修正または承認済み復旧を選ぶ。

## 8. DB・媒体・配備の照合

本番checkoutの `"$PHP" bin/deploy status` で配備完了、47表412列・17履歴、資産と制御を検査する。さくらの上位制御はサイトのDocumentRootと実パスに限定する。正規HTTPSの作業窓だけにオーナー専用Basic認証を使用し、認証済み `REMOTE_USER` をApacheから直接PHPへ伝える。認証ファイルは私有領域、認証値とヘッダーは記録しない。 `smoke.json` は `binding` と `owner`（固有のBasicユーザー名）を期限付きで署名する。閉鎖中の正規Host・HTTPSでも、未認証回線や別Hostでは静的、PHP、管理、APIを拒否することを確認してから確認経路を使う。期限後は署名済みの確認経路も閉じる。

## 9. OWNER限定保守

`owner-init.json` または `owner-recover.json` に `binding` と `login` を期限付きで署名する。本番の非記録の対話端末で `"$PHP" bin/cake.php admin_owner init OWNER_LOGIN` または `recover OWNER_LOGIN` を実行する。仮資格は端末だけで取り扱い、直ちに変更する。正規HTTPSの閉鎖内で再認証、bcrypt互換、OWNER権限、監査、会員経路拒否を確認する。誤った窓・ユーザー・再実行・リダイレクトやパイプ出力は拒否する。

## 10. 専用DB復元

空の専用DB、専用管理資格、スナップショットの来歴を確認する。 `restore.json` に現在の `binding`、`snapshot`、`catalogue`、`destination`（承認済み専用DBプロファイルのダイジェスト）を署名する。本番cwdで `"$PHP" "$CANDIDATE/bin/guest-release" restore "$ID"` を初回通常更新前に使う。更新後は `"$PHP" bin/guest-release restore "$ID"` を使う。成功すると `$RELEASE/snapshots/<ID>.verified.json` ができる。復元エンジンは専用DBの空を検査し、照合済みのSQLを読み込み、FK、履歴、件数、媒体参照、会員ゼロを確認する。成功時は私有平文を片付け、専用DBは証跡照合のため保持する。失敗時は平文作業領域と部分DBを立入り制限して調査する。専用DBの再初期化は対象を照合し、オーナー個別承認を得て行う。本番DBへの適用や接続先切替は別途承認と変更レビューが必要。

## 11. 失効確認

専用DBの旧認証Sessionが空であることを確認する。本番の短命状態を実機で失効させる試験は、新しい同一閉鎖世代の復元証跡と、別署名 `invalidate.json`（`binding`、`snapshot`、`catalogue`）を得てから `"$PHP" bin/guest-release invalidate "$ID"` を使う。設定世代とCakeのsalt、操作署名鍵、両epochを更新し、旧Session・発行カウンター・取込領域を私有へ隔離する。旧Cookie、旧CSRF、旧操作、旧ワーカー、旧取込を拒否し、再ログインとゲスト学習を閉鎖内で確認する。旧 `smoke.json` は設定世代が変わるため新しく署名する。中断時は `invalidation-in-progress.json` と実DB・私有設定・隔離先を照合し、閉鎖を維持する。

## 12. 定期ジョブと点検

JST 03:00に `bin/backup production daily`。日次の30日保持はresticのタグで実施する。手動は閉鎖中の `manual.json` 署名と `bin/backup production manual` を使う。手動・更新前は取得目録と別に原則30日、例外は理由・責任者・保留期限を管理する。期間満了前に残す世代、鍵と復旧上の依存を確認し、承認済みの完全IDだけを対象に `restic forget --dry-run <ID>` と実行結果を照合する。日次保管と手動の状態・ログを確認し、既存手動世代を一律削除しない。

オーナーが `crontab -l` を私有ファイルに保存し、[本番専用cron例](../deployment/guest-crontab.example) の絶対PHPパス、ローカル時刻とJSTの対応、他ジョブとの重複、ログ・実行UIDを確認し、登録と復元に `crontab - < FILE` を使う。公開前の確認では登録せず、まず件数照会を実行する。管理者操作受付の削除を有効にする場合は `OPERATION_RECEIPT_PURGE=1` を私有設定で承認し登録する。会員・退会・通知ジョブは起動しない。日次実行中は管理者DB・媒体操作が503または競合失敗となる。ゲスト学習継続と整合取得を実測できない場合、短い全入口停止窓で手動バックアップを取る運用の追加承認を得る。

翌実行までに最新の日次成功日時、要約ログ、空き容量（`df -k`、対象の `du -sk`）、証明書、外部Host拒否を点検する。長いジョブ、失敗・欠測、容量超過、キーや媒体の不一致は停止して原因を確認する。外部監視はD21-07Aで延期。RPO/RTOは初回前と3か月ごとの復元試験で計測し、値が取れるまで実機未計測とする。

## 13. 公開前の確認と独立再開

GUEST04終了時はCLOSEDを記録し親子閉鎖を維持する。DEV-024の公開・再開承認では、確定した閉鎖世代の `binding` と `snapshot` に `result=passed` を加え `inspection.json` として保全する。検査内容には上位全入口、別回線、ゲスト・管理・旧文脈拒否、正規静的ハッシュ、休止ジョブ、法務・外部設定を含める。 `open.json` は `binding`、`snapshot`、`catalogue`、`inspection`（検査ファイルのSHA-256）を期限付きで署名する。承認窓で `"$PHP" bin/guest-release open` を実行し、外向け上位閉鎖を最後にオーナーが解除する。別回線で正規HTTPSと別Host拒否を確認後、ゲストcronだけを再開する。失敗したら上位閉鎖を直ちに再適用し、`"$PHP" bin/guest-release close` を実行して世代を更新する。共有処理やdeploy.lockの排出を待たずCLOSEDにでき、その後で作業を排出する。

## 障害時の手動復旧

対象は本番の `/home/heibon-salaryman/workbooks` と `$PRIVATE`。この手順のデータ変更・資格変更・再開はオーナーの別承認と作業窓を必要とする。障害対応中は通常運用のcron、ワーカー、別端末のSQL・媒体作業を停止する。AUT-005が入っている環境では自動登録を停止・排出して設定も無効にし、結果台帳の照合と別途承認まで停止を保つ。[AUT-005復元時の停止と独立再開](deployment.md#aut-005復元時の停止と独立再開)

### 1. 停止と証跡保全

1. 対象サイトの上位閉鎖を先に適用し、本番cwdで `"$PHP" bin/guest-release close` を実行する。配備途中のため稼働コードを信用できない場合は、承認済み候補checkoutの `"$PHP" "$CANDIDATE/bin/guest-release" close` を使う。初期ドメイン・別名、未認証・静的・API・管理の拒否と、既存ブログの正常応答を別回線から照合する。
2. `umask 077` で私有の障害記録領域を作る。`deployment.json`、`success.json`、フェンス、最新ライフサイクル、バックアップ目録・復元検査記録、配備・失効関連の記録を保全する。GitのHEAD・変更の有無、Composer lock、DBの同定と適用済み履歴、資産と媒体のハッシュ、障害開始と閉鎖時刻を保存する。非機密の世代・SHA・結果はオーナーの別保全先に記録する。
3. `bin/deploy status` は中断した工程を表示して非0で終了する。通常の `binding`、`restore`、`invalidate`、`open` は、`deployment.json` がある間や、HEADと `success.json` が食い違う間は拒否される。ジャーナルを退避しただけで作業を進めない。PHPの要求と終了処理、配備・restic・mysqldumpの子プロセス、DBトランザクションの終了を確認する。ロックを保持したプロセスがいないことを確認し、手動作業でも `deploy.lock` → 排出済みゲスト排他の順を守る。子の実行や書込み可否が不明なら停止する。

### 2. 配備の中断点に応じて復旧経路を選ぶ

| 中断点 | 確認と処置 |
| --- | --- |
| Git更新前 | HEAD、Composer、DB履歴、上位・公開側の制御、配備済み資産が直前の成功点と一致するかを確認する。一致した場合はオーナーの承認を得て、中断記録をハッシュ付きで私有領域に退避し、通常の配備 preflight を閉鎖中に再開する |
| Git、Composer、キャッシュ、公開資産・制御 | 対象main SHAと全回帰、依存・配置、DB履歴とスキーマを照合する。直前の成功点のコードと資産を承認済みのGit・Composer lock・控えから閉鎖中に再構成でき、DBと媒体が同じ成功点に適合する場合はその点に戻す。前進復旧は、承認済みSHAのコード・依存・資産とDB・媒体を全工程で照合し、手動復旧完了記録を作る。途中工程のまま完了扱いにしない |
| Migration以降でDBの一部変更、DB障害、媒体欠落 | DBを自動で下げたり上書きしたりせず、以下の専用DB試験と承認済みの復旧経路に進む。目録・SQL・媒体が合わない、または復元可能なスキーマ世代を選べない場合は閉鎖を継続する |

完了記録を再構成する場合は、現在のHEAD、メインCI成功、Composer lockとインストール結果、DBの識別・migration・関係制約、画像と規約の全参照、公開資産と制御、閉鎖証跡をオーナーが確認する。その後、同一FSで旧 `success.json` と `deployment.json` を保全して、中断記録を私有の障害記録領域に退避する。HEADが既存の `success.json` と一致する復旧では成功記録を再利用する。前進復旧で新しい成功記録が必要な場合は、上記の検証記録とオーナー承認に基づき、完全コミットと完了時刻を `bin/deploy` と同じ形式で原子的に記録する。初回の開始・承認・成功の保全記録を維持する。 `"$PHP" bin/deploy status` で一致を再確認し、異常なら閉鎖のまま復旧判断に戻る。

### 3. 専用DBの検証から本番適用まで

1. オーナーの独立保全と `guest-release` にある現行ライフサイクル、取得時点・固定DBの識別・鍵世代、候補SHAと目録を突き合わせる。専用復元DB `heibon-salaryman_workbooks_rst` の個別資格で接続し、DB名、認証済みユーザー、UUID、GRANT、見えるDBを確認する。未使用または別途承認して空にした状態で、手順10の専用DB復元を行う。
2. 稼働DBが壊れている、または中断記録との不一致で手順10が実行できない場合は、閉鎖・排出下でオーナーが専用DBを手動で検証復元する。 候補ランナーの `guest-release snapshot "$ID"` で目録を参照する。このコマンドは稼働DBに接続せず、ライフサイクルとIDを確認する。承認済みのresticバイナリを `RESTIC` に設定し、`"$RESTIC" --repo "$PRIVATE/restic-repository" --password-file "$PRIVATE/restic-password" --no-cache restore "$ID" --verify --target "$READBACK"` で新規の0700領域に読み戻す。 `$READBACK/.workbooks-private/backup-work/` 内のmanifest、SQLと媒体目録のSHA-256、配置された媒体ファイルの集合と各ハッシュを目録と照合する。専用TCP接続を `GuestDatabase::profile(..., restore: true)` と `GuestDatabase::verify()` で同定し、空であることを確認する。照合後、対応コードの `GuestRestoreSql::inspect()` と `GuestRestoreSql::import()` を専用接続に使用する。直接mysql入力に渡す運用は行わない。 `GuestSchema::verify()`、`GuestDataInventory::check()`、`GuestBackupRecord::counts()` と `media()` で世代、FK、会員ゼロ、代表件数、画像・規約参照を突き合わせる。この手動検査の結果は障害記録に保全し、自動の復元証明ファイルとして書き換えない。
3. 事業オーナーが、復元対象フルID、復旧先、消える可能性のある更新範囲、DB・コード・媒体の対応とロールバック条件を個別承認する。現在のコードの固定稼働先は `heibon-salaryman_workbooks`。同じDB名で復旧する場合は、障害時のDB・媒体・設定を可能な範囲で別に保全し、その回収方法とデータへの影響を確認した後に、オーナーが承認した空の本番DBを準備する。読戻し済みの同一SQLだけを、対象名・UUID・稼働側の認証済みアカウント・権限・可視DB・空状態を再確認した本番接続へ、上記と同じSQL検査・適用と整合検査で手動適用する。中断・非空・想定外のDB・来歴不明なら作業を停止してオーナーに戻す。
4. 別のDBへ接続先を切り替える案は、固定DBプロファイルとライフサイクルの独立証跡を変更するため、別レビューと承認を行ってから実施する。検証専用DBをそのまま稼働先に転用したり、`DATABASE_URL` だけを書き換えたりする手順は用いない。旧スナップショットは元のDB・ライフサイクルに結び付けたまま保全する。
5. 復元時SHAに対応する資産、公開制御、規約・画像を整合した一組として戻す。ハッシュを照合できた媒体だけを非公開の復旧作業先から配置し、旧媒体は保全してから切り替える。Session、旧設定、OAuthキャッシュ、作業ファイル、鍵類は復元しない。16履歴の取得点を17履歴対応コードへ戻す場合はAFF01の承認済み更新を閉鎖下で適用し、適用後の世代を再検査する。

### 4. 失効・閉鎖内確認・再開

本番のコード・接続・スキーマ・媒体が整合し、配備成功と中断記録を確認した後、手順10を新しい閉鎖世代で再実行し、現行の `binding` に対応する専用DB検証を取得する。続けて手順11の `invalidate` を別途承認して実行し、`admin_sessions` の空、両epoch・署名鍵・saltの更新、旧Session・取込領域の退避を確認する。 `invalidation-in-progress.json` が残った場合は、その中断点とDB・設定・退避先をオーナーが照合して失効を完了させ、証跡を保全する。旧Cookie、旧CSRF・操作文脈、旧ワーカーの更新が通らず、新規認証とゲスト学習ができることを閉鎖内で確認する。その後、別の署名承認で手順13に従って再開する。障害宣言、使用した取得点、復旧確認済みの再開時刻を実測として残す。

失効の途中で中断した場合は、旧セッションや旧設定を戻さない。たとえば `tmp/sessions` の退避後に新しいフォルダの作成が失敗した場合は、退避先を確認し、所定の位置に空の0700ディレクトリを作り直す。中断記録・退避先・現在設定を保全した後、オーナーが中断窓を終了し、新しい閉鎖世代で専用DBの検証と失効を再承認する。保全済みの旧失効ジャーナルを退避したら、新世代の `invalidate` の成功と再検査まで閉鎖を継続する。

### GUEST04の実測項目

- FreeBSD上の共有・排他ロック、PHP後処理、配備・取得の子プロセス、DBトランザクションの排出
- さくら実機の `mysqldump` 8.0.35とMySQLサーバー8.0.46の組み合わせで取得・読戻し・SQL照合
- 静的資産を含めた正規HTTPSの実レスポンス性能と上位直配信の有無
- 専用復元DBを含む実機の接続権限、可視DB、接続拒否と例外の採否
- 実データ量での取得・復元時の空き容量と実機RPO/RTO
