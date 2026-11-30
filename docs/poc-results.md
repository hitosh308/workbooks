# DEV-002 / POC-01 — Google OIDC・本人再認証

## 目的と判定

F002、F007、IF001 および AC02-007〜010、AC02-030 のうち、Google OIDC の認可コードフローと、重要操作直前に同一の Google アカウントで本人再認証したことを確認できるかを検証した。会員の代わりに、初回ログインで検証した Google の `sub` を PoC 専用のサーバーセッションに保持した。規約同意を伴う新規登録、管理者認証、退会処理は今回の検証範囲外。

| 検証項目 | 判定 | 根拠 |
| --- | --- | --- |
| PoC 実装・自動試験 | PASS | HTTP モックと合成 ID トークンによる検証。署名検証は実ライブラリを使用 |
| ローカル HTTP スモーク試験 | PASS | 検証画面、CSRF 付き POST、セッション保持、Google 宛リダイレクト、模擬キャンセルの結果表示 |
| Google OIDC 実接続 | BLOCKED | OAuth 検証用クライアントが未設定。認可コード取得と交換は未実行 |
| Google によるオンデマンドの本人再認証 | BLOCKED | Google はアプリからの Google アカウント再認証要求をサポートしないと明記している |
| Composer ロック全体の脆弱性監査 | BLOCKED | Packagist の監査 API への接続が環境のプロキシから HTTP 403 を返した |
| **POC-01 総合** | **BLOCKED** | Google 実接続が未確認で、重要操作の開始に合わせて Google 再認証を強制できない |

## ライブラリと選定理由

**`firebase/php-jwt` v7.2.2**（BSD-3-Clause）を採用した。既存の CakePHP 5.4.5 と PHP 8.4.28 に適合し、既存の CakePHP HTTP Client で Google のコード交換と JWKS 取得を行える。JWT ライブラリが公開鍵の取り込み、RS256 署名の照合、有効期限などの JWT 検証を担い、アプリが OIDC に固有のクレームとトランザクションを検証する。選定時点で v7.2.2 のリリースと公式の検証 API を確認した。既存の依存パッケージの更新は 0 件で、追加はこの 1 件。RSA 検証に使用する OpenSSL 拡張が実行環境で有効なことも確認した。[公式リポジトリ](https://github.com/googleapis/php-jwt/tree/v7.2.2) · [Packagist](https://packagist.org/packages/firebase/php-jwt)

比較した `google/apiclient` は Apache-2.0 の Google 公式クライアントで、Google API を広く扱い、保守モードで重大バグとセキュリティ修正が提供される。今回は CakePHP の HTTP 機能を再利用し、追加依存を署名検証に絞れる `firebase/php-jwt` を採用した。[Google APIs Client Library for PHP](https://github.com/googleapis/google-api-php-client)

## 実装と実現可能性

- 有効化は `POC_GOOGLE_OIDC_ENABLED=1` の明示設定で行う。ルートは PoC プレフィックスに限定し、開始は CSRF 保護付き POST、コールバックは GET。state・nonce・PKCE verifier はサーバー側で生成する。既存の PHP ファイルセッションのロック下でトランザクションを読み出して消費し、成功・拒否・キャンセル後の再送を拒否する。同じセッションで新たに開始すると前のトランザクションは失効する。
- Discovery に基づき PKCE `S256` と RS256 を使用。コード交換と JWKS 取得は TLS を検証し、タイムアウトを設け、リダイレクト追従を無効にした。ID トークンの `iss`、`aud`、存在する場合の `azp`、`exp`、`iat`、`nonce` と `sub` を検証する。成功時にセッション ID を更新し、検証済み `sub` を保持する。アクセストークン、ID トークン、メール、プロフィールは保存・表示しない。エラー画面には固定メッセージを表示する。[Google Discovery](https://accounts.google.com/.well-known/openid-configuration) · [Google OIDC API リファレンス](https://developers.google.com/identity/openid-connect/reference)
- 個人情報を最小化するため PoC は `scope=openid` のみリクエストする。Google の OIDC リファレンスでは `profile` または `email` の併用が記載されているため、この最小スコープで実クライアントを使った認証が成立するかは未確認。Google が追加スコープを要求した場合は、取得される項目と必要性をオーナーに報告し、承認後に検証する。[Google OIDC リファレンスの認証リクエスト](https://developers.google.com/identity/openid-connect/reference#authenticationrequest)
- 再認証要求には `claims={"id_token":{"auth_time":{"essential":true}}}` と、検証用に `max_age=0` を付ける。OIDC Core では `max_age=0` は `prompt=login` 相当だが、Google のリファレンスは `max_age` を掲載しておらず、`prompt` に掲載されている値は `none`、`consent`、`select_account`。Google はアプリからの再認証要求を非サポートとしている。PoC は `max_age` の効力に依存しない。[OIDC Core §3.1.2.1](https://openid.net/specs/openid-connect-core-1_0.html#AuthRequest) · [Google OIDC API リファレンス](https://developers.google.com/identity/openid-connect/reference) · [Google Security Bundle](https://developers.google.com/identity/siwg/security-bundle)
- 再認証を受け入れる条件は、検証済みの `sub` が再認証開始時と現在の PoC セッションの両方に一致し、署名済み ID トークンの整数 `auth_time` が開始時刻より後で、受信時点から 300 秒以内、かつ発行時刻と現在時刻より後でないこと。300 秒は PoC のトランザクション上限で、承認済みの本番値ではない。秒単位で前後が確定しない開始同秒の結果は拒否する。`iat`、同意、アカウント選択は本人認証の証拠として扱わない。Google の認証時刻が条件に合えば鮮度を確認できるが、アプリがその Google 認証を毎回起こせる保証はない。[Google Security Bundle — Authentication time](https://developers.google.com/identity/siwg/security-bundle#authentication-time)

## 変更ファイル

| ファイル | 内容 |
| --- | --- |
| `composer.json`、`composer.lock` | JWT ライブラリの追加とロック |
| `config/.env.example` | 有効化フラグと OAuth 設定のダミー値 |
| `config/routes.php`、`src/Application.php` | PoC のルーティングとサービス登録 |
| `src/Poc/GoogleOidc.php` | PKCE、コード交換、JWT と鮮度の検証 |
| `src/Controller/Poc/GoogleOidcController.php` | 開始・コールバック、セッション、結果表示 |
| `templates/Poc/GoogleOidc/index.php` | Bootstrap の SSR 検証画面 |
| `tests/TestCase/Controller/Poc/GoogleOidcControllerTest.php` | CakePHP の HTTP 統合試験と Google 通信のモック |
| `webroot/index.php` | チェックアウトに欠けていた HTTP エントリーポイント |
| `docs/poc-results.md` | 本結果書 |

## 実行コマンドとテスト結果

既存クラウド環境では `export PATH=/workspace/.workbooks-runtime/bin:$PATH` を設定した。PHP 8.4.28、PHPUnit 12.5.45、テスト用 SQLite を使用。本番 DB や Google の実クライアントには接続していない。

| コマンド・試験 | 結果 |
| --- | --- |
| 変更前の `vendor/bin/phpunit` | PASS。既存 9 テスト、23 アサーション |
| `composer install --no-interaction --no-scripts` | PASS。GitHub API のアーカイブ取得は HTTP 403。ロック済みの同一コミットの公式アーカイブを GitHub codeload から一時 Composer キャッシュに取得してインストール |
| `composer validate --strict` | PASS |
| `vendor/bin/phpunit --filter GoogleOidcControllerTest` | PASS。PoC の 21 テスト、227 アサーション |
| `vendor/bin/phpunit` | PASS。既存を含む 30 テスト、250 アサーション |
| `vendor/bin/phpcs --report=summary` | PASS |
| `git diff --check` | PASS |
| ローカル PHP サーバーと `curl` | PASS。ダミー OAuth 設定で画面・開始リダイレクト・模擬キャンセル確認。初回起動では既定セッション保存先を使えず HTTP 500。書込み可能な専用ディレクトリを指定して再試験 |
| `composer audit --locked` | BLOCKED。監査 API への接続が HTTP 403 |
| Google Authorization / Token / JWKS による OAuth 実接続試験 | BLOCKED。検証用 OAuth クライアント未設定 |

モック試験では、正常認証、state・nonce 不一致、不正署名・発行者・audience・azp、期限切れトークン、同一 sub での再認証、別 sub、古い・開始と同秒・将来の認証時刻、認証時刻欠落、取引期限切れ、キャンセル、正常・キャンセル両方のコールバックの再送、通信障害、PoC 無効時の全ルート、開始 POST の CSRF 保護を確認した。通信障害後に既存ホームが 200 で返ることも確認した。ホームはこのチェックアウトで使用できる既存のゲスト入口であり、学習機能全体の障害試験は実施していない。

## オーナー側の設定と再現手順

1. アプリ本番環境と分離した Google Cloud プロジェクトで、Google Auth Platform の同意画面と OAuth の「ウェブ アプリケーション」クライアントを設定する。検証専用のテストアカウントを使い、テスト公開の場合は対象アカウントをテストユーザーに追加する。
2. 承認済みのリダイレクト URI に `http://localhost:8765/poc/google-oidc/callback` を完全一致で登録する。ブラウザーとサーバーが別の環境なら、隔離した検証用 HTTPS ホストの URI に置き換え、`APP_FULL_BASE_URL` もそのホストに合わせる。コールバックのクエリ文字列をアクセスログやプロキシログに記録しないようにする。
3. `auth_time` の実測には、Google が要求する OAuth アプリの公開・確認済みステータスと、Google Auth Platform の **Settings → Advanced Settings → Session age claims** が必要。ここでの「In production」は Google の OAuth アプリ公開ステータス。検証専用プロジェクトを使用し、公開・審査が必要ならオーナーが判断する。設定できない場合は鮮度の実接続試験を BLOCKED と記録する。[Google Security Bundle — Setup](https://developers.google.com/identity/siwg/security-bundle#setup)
4. 既存手順で `config/app_local.php` を準備し、検証環境では CakePHP のログにコールバック URL が記録されないよう `'Error' => ['log' => false]` を追記する。下記の環境変数は検証プロセスのみに注入する。クライアントシークレットは環境のシークレット設定を使い、コマンド履歴、Git、チャットに貼らない。既存の `.env` 自動読込みは初期状態でコメントアウトされているため、実行プロセスに直接環境変数を渡す。

   ```sh
   composer install --no-interaction
   vendor/bin/phpunit
   composer audit --locked

   export DEBUG=false
   export APP_FULL_BASE_URL=http://localhost:8765
   export POC_GOOGLE_OIDC_ENABLED=1
   export POC_GOOGLE_CALLBACK_URL=http://localhost:8765/poc/google-oidc/callback
   # POC_GOOGLE_CLIENT_ID と POC_GOOGLE_CLIENT_SECRET は検証用環境から供給する
   poc_sessions=$(mktemp -d)
   php -d "session.save_path=$poc_sessions" -d log_errors=0 \
       -S localhost:8765 -t webroot webroot/index.php >/dev/null 2>&1
   ```

5. 検証専用ブラウザープロファイルで `http://localhost:8765/poc/google-oidc` を開く。初回ログインのあと、Google にログイン済みの状態から再認証を開始し、Google が新しい本人認証を要求するか、PoC がどう判定するかを確認する。別テストアカウント、既存セッションの再利用、キャンセルも試す。署名済み `auth_time` が開始後のケースを観測できても、Google が毎回その認証を強制できるという判定には使わない。試験記録は結果の区分と観測内容だけを残す。
6. 終了時にサーバーを停止し、専用セッションディレクトリとブラウザーの検証セッションを破棄して有効化フラグを戻す。

## 残課題と本実装への提案

- まず検証用クライアントで `openid` 単独、PKCE のコード交換、実際の `auth_time` の返却を確認する。Google の制約上、退会を Google 再認証だけで承認できるという判断は保留する。
- 要件変更案として、ログインの Google OIDC を維持し、退会直前にはサービス側で登録済みパスキーを用いた WebAuthn のユーザー検証を要求する。チャレンジを既存会員 ID と退会操作に結び付け、短時間・一度限りとする。登録・紛失時の復旧手順と受入条件はオーナー承認の対象。承認までは現行の退会要件を維持する。
- 本実装では JWKS を Google のキャッシュ指示に従ってキャッシュし、鍵の更新時に再取得する案を評価する。複数インスタンスでセッションを運用する場合は、コールバックの一度限りの消費を共有ストア上で原子的に保証する。再認証の結果は対象会員と対象操作に紐付け、処理直前に一度だけ使えるようにする。

## DEV-002 / POC-02 — 3独立セッション

検証日 2026-11-28（日本時間）。CakePHP 5.4.5、PHP 8.4.28、PHPUnit 12.5.45。ブランチは `poc02-independent-sessions`。初回検証は POC-01 を含まないコミット `8fc8f1a` で実施し、PR作成時に POC-01 がマージ済みの `main` に統合した。POC-02 は POC-01 を前提とせず、承認済み要件の変更は提案しない。

### 採用方式と選定理由

| 比較項目 | 検証結果・設計 |
| --- | --- |
| PHP / CakePHP 標準 Session の多重利用 | 起動中のネイティブセッションは PHP リクエストにつき1つ。Cookie名を変えた Session インスタンスを並べても、`$_SESSION` とネイティブハンドラは共有される。同一リクエストで3つを順に切り替える方式には、設定・状態の復元や保存順序の管理が必要。 |
| 採用方式 | ゲストの学習ペイロードは `Cake\Http\Session` の `read/write` で扱う。ゲスト処理の間だけネイティブセッションを開き、専用ハンドラがシリアライズ結果を受け取る。会員・管理者は独立したファイルの状態を参照し、PHP のネイティブセッションを開かない。3種別の状態を単一の GET で確認できる。 |
| セッションIDと保存領域 | 種別ごとに `__Host-poc02-guest`、`__Host-poc02-member`、`__Host-poc02-admin`。各IDは `random_bytes(32)` から独立に生成され、HTTP Cookie からのみ受け取る。保存キーはIDの SHA-256。保存領域は `tmp/poc02-sessions/{guest,member,admin}/`。PHP内部のゲストIDは外部に発行せず、アプリケーション上の保存キーにも使わない。 |
| CSRF | CakePHP のCookieベースの署名付きCSRFミドルウェアを PoC 専用Cookie `__Host-poc02-csrf` で使う。SSRフォームのトークンを全状態変更で検証する。3セッションの開始や終了とCSRFトークンの寿命は独立する。通常ルートの既存CSRF設定は維持した。 |
| 同時アクセス・保存失敗 | 種別ごとの安定したロックファイルに `flock` を取得する。ゲストでは期限確認、revision照合、CakePHPのデータ更新とシリアライズ、同一ディレクトリ内の `rename` によるコミットをロック内で実施する。競合は 409、保存エラーは 503。レスポンス描画はロック解放後。 |
| 通常ログアウトと全端末失効 | 通常ログアウトは対象レコードを削除し、対応Cookieを期限切れにする。ログイン成功時には旧IDのレコードを削除して新IDを発行する。アカウント無効化・管理者認証リセット時は、種別と対象アカウントの世代を原子的に変更して旧世代を拒否する。別端末のCookieは、その端末からの次回リクエストで削除する。 |
| 期限切れの削除 | アクセス時に無効レコードを削除し、アクセスされないレコードは `poc02_purge` で掃除できる。検証環境で定期実行を設定すれば未アクセス分も自動削除される。PHP既定の確率的GCはこの保存領域に使用しない。 |

| 種別 | 無操作期限 | 最大期限 | Cookie |
| --- | --- | --- | --- |
| ゲスト | 24時間 | 7日 | 絶対期限まで永続 |
| 一般会員 | 7日 | 30日 | 絶対期限まで永続 |
| 管理者 | 30分 | 8時間 | ブラウザセッションCookie |

全Cookieに `Secure`、`HttpOnly`、`SameSite=Lax`、`Path=/` を付け、`Domain` は指定しない。Lax は Google OIDC の一般的なクロスサイトのトップレベルGETコールバックと両立する。実際のGoogle連携は範囲外。生成・最終アクセス・最大期限はUTCのUnix秒で保存し、期限到達時点で失効する。Cookieの有効期限とサーバー側の最大期限はアクセスで延長しない。検証では時刻を注入した。

ゲストは明示操作で開始し、閲覧のみではゲストレコードやゲストCookieを生成しない。Cookieを削除して新規に開始すると空の学習状態になる。学習データに認証情報を格納せず、会員の学習データもコピーしない。互換性のない `schema_version` はゲスト学習データを初期化し、revisionを進め、SSR画面で通知する。簡易データで、回答500件を超えると終了済みの最も古い演習を削除できる場合に限り保存する。進行中データだけで上限に達した場合は保存を拒否する。ブックマーク100件では解除を案内する。

検証用画面は `POC02_ENABLED=1`、`APP_ENV=poc02-isolated`、デバッグ無効、Webサーバーが設定したHTTPS、ホスト直下の5条件を必要とする。固定の架空アカウント2件を会員・管理者それぞれの名前空間で使う。Cookie値やセッションIDは画面・PoCログに出力せず、セッション画面は `Cache-Control: no-store, private` を返す。学習履歴DB、会員DB、本番DBへの接続は行わない。

### 試験結果

**判定 PASS（PoCの実装・検証範囲）。**

| 検証区分 | 成功 | 失敗 | 未実施 |
| --- | ---: | ---: | ---: |
| PHPUnit／PoC-02 | 17 | 0 | 0 |
| PHPUnit／既存 | 9 | 0 | 0 |
| Chromium／ローカルTLS | 4 | 0 | 0 |
| 外部連携の実環境検証 | 0 | 0 | 2 |

- PHPUnit は CakePHP の実HTTP処理とネイティブPHPセッションを使用する。TLSの代わりにテストルーターがサーバー側の `HTTPS` を設定し、クライアント側では応答のCookieヘッダーを検査する。3種別の共存・独立ログアウト、ログイン後の旧ID、アカウント単位の全端末失効、別アカウントへの非波及、逆種別Cookie、期限境界、期限延長防止、CSRF、無効環境、schema_version、容量、掃除を検証した。
- 同じゲストCookieとrevisionを、別々のPHPプロセスへ並行送信した。応答は 200 が1件と 409 が1件で、保存された回答は1件だった。書き込み権限を外した試験では 503 が返り、元データは維持された。
- Chromium 156 では実際のローカルTLS上で、3種別の共存とCookie属性・ゲスト保存、別サイトからのトップレベルGET、ブラウザプロファイル再起動後のゲスト・会員の継続、復元された管理者Cookieの無操作30分での失効を検証した。TLS証明書は試験用に生成し、Chromiumにテスト証明書の公開鍵をピン留めした。PHP側のHTTPS情報はテスト用ルーターで設定した。
- 外部連携の未実施2件は実Google OIDCとMySQL上の認証・学習連携。PoCはファイルのみを使い、既存PHPUnitのテストDBはインメモリSQLiteに切り替えた。

### 技術的制約、本実装への影響、未解決事項

- Chromiumの同じプロファイルを再起動した際、永続化属性のない管理者Cookieも復元された。初回の追加試験で想定した「再起動直後に管理者Cookieが必ず消える」という挙動は確認できなかった。ブラウザ終了をサーバー側で確実に観測する手段はなく、復元後もサーバーが無操作30分と最大8時間を適用する。重要な管理操作で都度の本人確認が必要かは、本認証設計で決める。
- 種別単位のファイルロックは単一ホストの検証向け。ゲスト更新は他のゲストと同じロックを使う。複数ホスト構成では共有ストアの原子操作を使い、停止・退会・認証リセットとアカウント世代の更新を整合させる。会員と管理者の名前空間は分ける。DBテーブルの追加はない。
- ゲスト学習データのフォーマット、上限時の利用者導線、同期、DB排他、冪等性、OWNER・ADMINの認可は後続工程で扱う。Google OIDC実装ではコールバックの応答モードと `state`・`nonce`・PKCE を実環境で確認する。

### 再現手順

1. 既存のComposer依存があるチェックアウトを用意する。Codex Cloudの今回の環境では `export PATH=/workspace/.workbooks-runtime/bin:$PATH` で既存PHPを使える。
2. 全PHPUnitは `DATABASE_URL=sqlite:///:memory: DATABASE_TEST_URL=sqlite:///:memory: php vendor/bin/phpunit`。PoCのみ実行するときは同コマンドに `tests/TestCase/Poc02` を追加する。HTTP試験はループバックの空きポート、一時領域、PHP cURLを使用する。
3. 実ブラウザ試験は Python Playwright、Chromium、OpenSSL がある環境で `python3 tests/Support/Poc02/browser.py`。PHPの実行パスは `POC02_PHP`、Chromiumの実行パスは `POC02_CHROMIUM` で指定できる。一時証明書とブラウザプロファイルを生成して終了時に破棄する。
4. 手動確認では、専用のHTTPSホストに既存のCakePHPフロントコントローラを置き、公開ディレクトリを限定してリポジトリと `tmp` は公開しない。WebサーバーでHTTPSリクエスト時にPHPの `HTTPS=on` を設定する。隔離したPHPプロセスに `APP_ENV=poc02-isolated POC02_ENABLED=1 DEBUG=0 APP_FULL_BASE_URL=https://<隔離検証ホスト>` を設定し、`/poc02/sessions` を開く。ゲスト保存、会員・管理者ログイン、個別ログアウトを確認する。
5. 放置レコードの掃除は、同じ検証環境と実行ユーザーで `APP_ENV=poc02-isolated POC02_ENABLED=1 php bin/cake.php poc02_purge`。PoCを継続稼働させる場合は同コマンドを定期実行に登録する。

### 変更ファイル

- ルート・ミドルウェア `config/routes.php`、`src/Application.php`、`src/Middleware/Poc02AccessMiddleware.php`
- セッション処理 `src/Poc02/SessionKind.php`、`src/Poc02/SessionStore.php`、`src/Poc02/Sessions.php`、`src/Poc02/GuestSessionHandler.php`、`src/Poc02/GuestLearning.php`、`src/Command/Poc02PurgeCommand.php`
- 検証画面 `src/Controller/Poc02/SessionsController.php`、`templates/Poc02/Sessions/index.php`
- テスト `tests/TestCase/Poc02/SessionsHttpTest.php`、`tests/Support/Poc02/router.php`、`tests/Support/Poc02/browser.py`
- 検証記録 `docs/poc-results.md`

## DEV-002 / POC-03 — ゲスト学習履歴の会員移行

### 判定

**POC-03 総合 PASS（隔離環境でのPoC）**。PHP 8.4.28、CakePHP 5.4.5、PHPUnit 12.5.45、MySQL Community Server 8.4.13／InnoDB。MySQLはネットワークを無効にした使い捨てコンテナで起動し、ローカルUnixソケットで接続した。作業ブランチ `work` の開始点 `5827c4e` にPOC-01・POC-02がマージ済み。F006、F090〜F092、F104、F105、F108およびAC02-023〜029については、今回提示された条件を検証対象とした。会員登録・ログインは架空アカウントを使い、学習履歴が空の会員と既存履歴を持つ会員の両方を試験した。 全PHPUnitは70件、908アサーション、失敗・スキップともに0件。内訳はPOC-03が23件、既存が47件。変更PHPファイルのCakePHP CodeSnifferもPASS。

| 検証項目 | 判定 | 実施内容 |
| --- | --- | --- |
| 正常移行・既存履歴との統合 | PASS | UUID、回答日時・問題版・当時の正誤・自信度、中断演習の別管理、提出前の実力テストと選択内容、提出済み結果、ブックマーク和集合、会員設定の優先、停止・無効化の保持と進捗再計算 |
| 冪等性と排他 | PASS | 移行IDと内容の不一致、同一IDの再送、別IDの同一スナップショット、同一ID・同一回答の重複、異内容の競合、InnoDBの主キー制約。別PHPプロセスから同時実行し、同一会員の二重登録防止と別会員の拒否を確認 |
| ロールバックと復旧 | PASS | 登録途中とコミット直前の障害注入、コミット前後にPHPプロセスを強制停止して接続を切断、応答消失・削除失敗からの再実行、既存データ保護、コミット後に更新・追加・同一IDで再作成されたデータの保護 |
| 認証・同意・期限・CSRF | PASS | CakePHPのルーティングとCSRFミドルウェアを通した拒否を確認。実MySQLを使った画面の試験で、架空ログイン、件数提示、同意の有無、入力した会員IDの無視、移行先と削除を確認 |
| POC-02形式からの実データ連携 | BLOCKED | POC-02の検証形式は演習ごとの回答件数のみを保存する。回答単位のUUID・日時・問題版・当時の正誤などは既存形式から復元できない |
| 本番認証・本格的な並行更新 | 対象外 | 本番認証との統合は後続工程。本格的な並行更新検証はPOC-04 |

### 移行・障害復旧方式

- 検証画面でゲストの種類別件数を表示し、同意された移行IDとダイジェストだけを受け付ける。会員とゲストの識別子はサーバーセッションから取得する。スキップはDBを変更せず、検証用ゲスト作成時の絶対期限（24時間）を維持する。画面は隔離フラグ・HTTPS・デバッグ無効・ホスト直下を条件とし、署名付きCSRFトークンを検証する。架空ログイン用Cookieは専用名で、移行データには認証情報やCookieを含めない。
- スナップショットは、会員・移行元・全体revision・行の識別子・行の内容と行revisionのSHA-256に結び付く。会員行、ゲスト行の順で `SELECT ... FOR UPDATE` し、対象確認、学習データの取込み、重複判定、参照検証、移行元と会員の紐付け、成功記録を単一トランザクションで処理する。問題の版や当時の判定は保存値を使う。回答の親セッションは統合後の同一会員のデータで確認する。
- 会員・種別・元IDの複合主キーで重複を排除する。同IDで内容が違う場合はロールバックする。学習設定の競合では明示された優先ルールを適用し、会員側を残す。ブックマークは元UUIDを維持し、同じ問題を指す複数のUUIDは和集合の表示で1件にまとめる。進捗は統合後に停止・無効化された回答を除いて計算し、成功時の結果として保存する。
- 成功時は移行ID、会員、移行元のPoC識別子、対象とハッシュ、完了時刻、結果を記録する。同じスナップショットの別移行IDでも元の結果を参照できる。移行に成功したゲストは以後同一会員に限定する。成功記録からの応答と後処理は期限後にも可能。期限後の新規移行は拒否する。
- 後処理はコミット後に別トランザクションでゲストを再ロックし、対象スナップショットと現行データを照合する。行のハッシュとrevisionが一致する場合に限って削除する。後から追加された回答が参照するゲストセッションは残す。削除と後処理完了印を原子的に保存するため、失敗時は成功記録を使って削除だけ再試行できる。ゲストの回答・ブックマーク更新に相当する検証用更新にも同じロックとrevision照合を適用した。

### DB設計への影響・POC-02統合・本実装への推奨

- PoC用のInnoDBテーブルは4つ（架空会員、ゲスト状態、会員学習レコード、移行台帳）。DDLと架空会員シードは `tests/Support/Poc03/schema.sql` に隔離し、CakePHPの本番マイグレーションに含めていない。会員の存在と台帳の参照は外部キーで、可変レコードの親子関係はトランザクション内のアプリケーション検証で担保する。
- POC-02の会員セッションから失効・無効化を確認した会員IDを取得する。ゲスト保存には回答UUID・演習UUID・版・回答時刻・判定・自信度と、実力テスト・設定・項目単位のrevisionを追加する必要がある。既存の集計値を回答履歴として復元することはできないため、旧形式の案内と扱いは統合前に確定する。
- POC-02のゲスト保存ロックの中でrevisionと無操作・絶対期限を確認してスナップショットを作る。会員DBコミット後の削除も、同じゲストロックと項目単位の照合を使う。ファイルの期限掃除やCookie失効でゲスト識別子を失う場合も、検証済みの同一会員に成功の照会と安全な後処理ができる識別子の寿命を定義する。
- PoCでは台帳を隔離DBの廃棄まで保持する。本実装では成功記録・未確定スナップショット・移行元と会員の紐付けの保持期間および削除順序を確定する。紐付けを破棄しても旧データが別会員に引き継がれない設計が必要。設定ごとの競合粒度、停止・無効化の現行状態と履歴状態の扱い、ブックマークUUIDと問題単位の一意制約、進捗集計の更新方法、運用時のリトライ設計は本実装で確定する。

### 再現手順

1. 既存のComposer依存関係と `pdo_mysql`、`pdo_sqlite` が有効なPHPを用意する。アプリ既存のPHPUnit用DBをインメモリSQLiteとし、POC-03専用接続にだけMySQLを使う。
2. ローカルの使い捨てMySQL 8.4を起動する。ネットワークを無効にし、例として `/tmp/poc03-local/mysql.sock` にUnixソケットを作る。空の `poc03_sandbox` DBと同名の専用ユーザーを用意し、このDBのみに権限を与える。SQLの実行と接続に使うOSユーザーからソケットを利用できる権限にする。初期化は `mysql --protocol=SOCKET --socket=/tmp/poc03-local/mysql.sock -u poc03_sandbox -p poc03_sandbox < tests/Support/Poc03/schema.sql`。
3. `APP_ENV=poc03-isolated POC03_ENABLED=1 POC03_TEST_MYSQL=1 POC03_MYSQL_SOCKET=/tmp/poc03-local/mysql.sock DATABASE_URL=sqlite:///:memory: DATABASE_TEST_URL=sqlite:///:memory: php vendor/bin/phpunit` を実行する。専用ユーザーに設定した試験用パスワードは `POC03_MYSQL_PASSWORD` で環境に渡す。PoCのテストのみなら末尾に `tests/TestCase/Poc03` を追加する。サービス試験は実行ごとに専用DBの学習・ゲスト・移行データを初期化する。同じDBを使ったスイートの並列起動は避ける。
4. 手動確認では、隔離したHTTPSホストの公開ディレクトリを `webroot/` に限定する。PHPに `HTTPS=on` を渡し、`DEBUG=0`、`APP_FULL_BASE_URL=https://<検証ホスト>` および上記のPoC・DB設定で `/poc03/transfer` を開く。架空ゲスト作成、架空ログイン、件数確認、スキップ、同意して移行、同じフォームの再送を確認する。

### 変更ファイル

- ルート・設定・CSRF `config/routes.php`、`src/Application.php`、`src/Middleware/Poc02AccessMiddleware.php`
- 移行処理・検証データ `src/Poc03/Transfer.php`、`src/Poc03/Learning.php`、`src/Poc03/Sandbox.php`、`src/Poc03/Rejected.php`
- 検証画面 `src/Controller/Poc03/TransferController.php`、`templates/Poc03/Transfer/index.php`
- DDL・テスト `tests/Support/Poc03/schema.sql`、`tests/Support/Poc03/worker.php`、`tests/TestCase/Poc03/TransferTest.php`、`tests/TestCase/Poc03/TransferHttpTest.php`
- 検証記録 `docs/poc-results.md`

## DEV-002 / POC-04 — 並行更新・冪等性・データ整合性

2026-11-29（日本時間）。既存のCakePHP 5.4.5チェックアウト `5827c4e` を使用した。POC-01・02を確認し、チェックアウトにPOC-03は含まれていなかった。POC-04は `App\Poc04` のアプリケーションサービス、専用SQL、PHPUnitで独立して動く。会員IDは認証済み主体として呼び出し側から受け取る。実際のHTTP認証、管理者認可、POC間の連携は本実装で接続する。

### 更新・採点・冪等性

| 対象 | 検証した方式 |
| --- | --- |
| 演習の排他 | 所有会員のセッションを `FOR UPDATE` で取得。 `UPDATE ... WHERE id=? AND member_id=? AND revision=?` による比較と加算を1文で実行し、更新件数1を要求する。対象なし・他会員は同じ `not_found`、古いrevisionは `stale_revision`。再取得は `state()`。同じ会員の別演習も並行更新できる。 |
| 回答確定 | 出題枠の確定済みチェック後、revision更新、回答UUID・選択肢・正誤・問題版の保存、操作結果の保存を同一TXで行う。セッションと出題枠の組で確定回答を一意にする。同じ問題でも異なる演習・異なる回答UUIDなら受け付ける。 |
| 実力テスト | 仮回答変更と提出が同じセッション行で直列化される。提出時に有効な仮回答を採点し、確定回答、当初の成績、提出状態、revision、操作結果を一括コミットする。新しい操作UUIDでの再提出も確定済み成績の参照を返す。表示時は停止を反映して有効出題数と正答数を再集計する。未回答は有効出題数に含める。提出後に全問除外された成績は正答率 `null`。未提出で全問除外・試験版停止に達したテストは終了扱いとし、新規提出を拒否する。 |
| ブックマーク・設定 | 会員ごとの設定行をロックし、共有のサーバー採番 `sequence_no` を照合・加算する。最後に受理された新規操作を保持する。並行端末の古いsequenceは競合として返し、利用者は `syncState()` で更新後の状態を取得できる。成功済みの追加を再送しても解除は取り消されない。 |

操作記録の主キーは `(member_id, operation_id)`。会員の有効性と対象の所有権を先に確認し、UUID行を確保してから、既存結果の照合を行う。照合はrevision・sequenceの判定より先に行う。同じUUIDを別会員が独立利用できる。同じ会員・同じUUIDで内容が異なれば `operation_id_conflict`。結果はUUID・revision・成績参照・sequenceの範囲に収め、問題本文を含めない。問題本文と成績の読み取りは毎回現在の停止状態を確認する。最初の処理がロールバックされた場合は操作行も消え、再送で処理を開始できる。

ハッシュは SHA-256のバイナリ32バイト。入力は固定順のJSON配列 `[形式版1, 操作種別, 対象ID, ...操作固有項目]`。PHPの型付き引数で整数・真偽を区別し、UUIDは形式検査の後に小文字化する。暗黙の日時、リクエストの空白・キー順序、クライアント時刻は入力に使わない。操作主体と操作UUIDは主キー側に含める。

| 操作 | 対象ID | 固有項目の順序 |
| --- | --- | --- |
| 回答確定 | 演習ID | revision、枠番号、回答UUID、選択肢 |
| 仮回答 | 演習ID | revision、枠番号、選択肢 |
| 提出 | 演習ID | revision |
| ブックマーク | 問題ID | sequence、資格ID、追加・解除の真偽値 |
| 学習設定 | 会員ID | sequence、出題数 |

### 問題版、公開停止、ロック

新規出題は試験版の現行収録から選ぶ。通常公開切替は試験版を排他ロックし、現行収録を切り替える。開始済み演習は固定済みの出題枠から旧版を参照し続ける。資格、試験版、問題、問題版、収録の停止はそれぞれ専用行に保存する。対象行を停止側が `FOR UPDATE`、開始・回答・提出・履歴参照側が `FOR SHARE` でロックする。単一回答は当該枠の範囲をロックする。試験版停止・全問除外による終了状態、成績の有効性、復習対象は停止フラグから導出する。

回答が先なら当初の正誤と問題版を保持し、その後は履歴の有効フラグを偽にして集計と復習から外す。停止が先なら回答を採点しない。PoCでは理由を問わず停止時に本文を非表示とする。確定回答の正誤は変更しない。公開停止を解除する操作は設けていない。解除や遡及範囲が必要な本設計では、停止事由・適用範囲・効力発生時刻・失効記録を明示し、表示可否と成績の有効性を個別に決定する。

InnoDBの `READ COMMITTED` を採用。会員 → セッション（同期では設定行）→ 操作UUID → 資格 → 試験版 → 問題 → 問題版 → 収録の順が基本。複数枠では問題ID・問題版・枠番号順に走査する。単一の停止操作は対象行をロックする。公開切替は資格・試験版・問題・問題版・収録の順。完全な主キーで読み、ロック保持中に外部通信を行わない。FK検査や一意制約の競合もあるため、順序を定めてもデッドロックは発生しうる。MySQL 1213と1205に限りTX全体をロールバックし、短い待機を挟んで最大2回再試行する。ロック待機は試験接続で2秒。1205は文だけ取り消す構成でも業務TX全体を明示的に戻す。未知のコミット結果の解決には、呼び出し側から同じUUIDと内容を再送する。

### DB制約と日時

- PK、外部キー、一意・複合一意制約、複合外部キー、NOT NULL、CHECKを使用。回答は `(session_id, slot_no)` と `(member_id,answer_id)`、操作は `(member_id,operation_id)`、ブックマークは `(member_id,qualification_id,problem_id)` を一意にする。回答はセッション所有者および固定枠全体へ複合FKで参照する。収録自体も資格・試験版・問題版を複合FKで整合させる。状態はバイナリ文字列とCHECKで大小文字を区別する。
- `offerings.active_problem` は `current_version=1` のとき問題ID、それ以外はNULLとなる格納生成列。 `(qualification_id,exam_id,active_problem)` の一意索引で現行版は最大1つ。MySQLの一意索引は複数のNULLを許すため旧版を複数保持できる。停止した現行版の予約枠は通常公開で切り替える。FKは既定の `RESTRICT/NO ACTION` 相当で、親を消して履歴を連鎖削除しない。複合FKの参照先に主キーまたは複合一意索引を設け、参照元の不足索引はInnoDBが作成する。利用条件はMySQL 8.0.19以上（CHECKの強制は8.0.16以上、INSERT行別名は8.0.19以上）。実測は8.4.13。
- 接続タイムゾーンをUTCに固定し、 `DATETIME(6)` をサーバーで設定する。履歴表示はAsia/Tokyoへ変換する。旧履歴取り込みは元のUTC日時を明示的に挿入する。演習内は `revision, slot_no, id` で並べ、複数演習をまたぐ問題別の最新回答は `answered_at DESC, id DESC` を提案する。後者に対応する複合索引を用意した。採番は同時刻の順序を決める安定したキーで、別TX間のコミット順を表す保証はない。

### 試験結果

**PASS（POC-04の実装・検証範囲）。** MySQL Community Server 8.4.13（InnoDB）、PHP 8.4.28、PHPUnit 12.5.45で実行した。PHPUnitは合計69件、907アサーション。POC-04は22件、既存は47件で、失敗・スキップは0件。追加PHPのPHPCS、再現スクリプトのBash構文検査も通過した。

| 検証区分 | 実行した主な試験 |
| --- | --- |
| 排他・冪等性 | 同一revisionの競合、別演習の同時更新、同一UUIDの並行再送・異内容、コミット直後に子プロセスが結果を送らず終了するケース、会員間の分離と失効後の拒否 |
| 採点・提出 | 同枠で異なる回答UUIDの競合、別演習間で同一回答UUIDの競合、提出対再提出・仮回答変更、採点途中と操作記録保存後の例外に伴うロールバック |
| 同期 | ブックマークの追加と解除の再送、端末間の並行更新、記録削除後の古いsequenceの拒否、設定の連続更新 |
| 問題版・停止 | 通常公開切替、5単位の停止、回答確定と停止の両順序、復習除外、成績再集計、全問除外、正誤履歴の保持 |
| DB制約・障害・日時 | 各制約違反、旧版のNULL生成列、実デッドロックの1213とロックタイムアウトの1205、再試行回数とロールバック、UTC/JST変換、同一日時の取り込み順序 |

InnoDBの暗黙の挿入ロックでは待機側のスレッドIDがブロック側にも報告される場合があった。待機の検証では、 `data_lock_waits` のブロック側トランザクションIDを `information_schema.innodb_trx` に照合してブロック元の接続を識別した。本番データを用いた移行、MySQL 8.4.13以外での互換性、負荷試験、POC間の認証連携は今回のPASS判定の範囲外。

### 本実装への提案と未解決事項

- 既存の会員・試験版・問題版・演習・回答テーブルに要件を対応づけてから、孤立行・既存重複を調べ、複合FKと一意索引を追加する。問題版の固定と採点結果保全のため、公開済み問題版の変更は新規版で表現する。移行時の一意キー・元日時・無効状態の補完、取り込み対象、索引の書き込みコストを設計レビューで評価する。
- 操作結果を30日保持する案を検討する。応答の再現が不要になった後も、同期sequenceは保持して古い変更を拒否する。UUIDの異内容再利用拒否を削除後も保証する場合は、元の会員・UUID・ハッシュだけを期限付きで別途保持するか、サーバー発行の期限付き操作識別子を採用する。今回は削除を模擬したsequence試験まで。保存期間、削除方式、端末側の再送上限、退会時の取り扱いは未決定。
- POC-01・02の会員ID・セッション失効と本サービスの会員状態を接続し、管理者による停止・版公開の認可と監査を追加する。POC-03の実装が入った時点で演習ID、出題枠ID、問題版、回答・提出状態を対応づける。本番の可用性や負荷下でのロック粒度、待機時間、ジッター、監視、成績無効化の監査方式は別途検証する。今回の試験値を本番設定として確定しない。
- DB制約は不正参照と重複に適用した。提出済み回答を更新しない運用と停止時に本文を返さない制御はサービス経由の保証である。別の管理・移行経路も同じルールを守れるよう、権限分離と監査を設計する。

### 再現手順

1. 既存のComposer依存、PHP 8.2以上（インストール済みPHPUnitが必要とする版）、pdo_mysql、pdo_sqlite、Dockerを用意する。
2. リポジトリ直下で `bash tests/Support/Poc04/run.sh` を実行する。POC-04だけなら `bash tests/Support/Poc04/run.sh tests/TestCase/Poc04`。PHPのパスは `POC04_PHP` で指定できる。スクリプトはMySQL 8.4.13をループバックの一時ポートに起動し、ランダムなDB名で各テストを分離する。実行後に検証コンテナとその匿名ボリュームを削除する。CakePHPの従来テストにはインメモリSQLiteを使う。
3. 競合だけを確認する例は `bash tests/Support/Poc04/run.sh --filter 'testAnswerThenConcurrentStop|testStopThenConcurrentAnswer|testRealDeadlock|testLockTimeout'`。PHPの子プロセスを対象SQL直後にパイプで止め、別接続を開始する。親がMySQLの `performance_schema.data_lock_waits` で待機元・待機先を確認してから先行TXを進める。デッドロック試験では行の取得順を意図的に逆転する。タイムアウト試験では待機元が再試行を使い切るまで先行ロックを保持する。

### 変更ファイル

- サービス `src/Poc04/Learning.php`、`src/Poc04/Store.php`、`src/Poc04/Rejected.php`
- 専用スキーマ・データ `tests/Support/Poc04/schema.sql`、`tests/Support/Poc04/seed.sql`
- 接続・並行再現 `tests/Support/Poc04/Connection.php`、`tests/Support/Poc04/Worker.php`、`tests/Support/Poc04/process.php`、`tests/Support/Poc04/run.sh`
- 自動テスト `tests/TestCase/Poc04/LearningTest.php`
- 追記 `docs/poc-results.md`

## DEV-002 / POC-07 — 退会処理・バックアップ復元

### 対象と判定

F007、F004、F088、F091、F097、F099、NFR007、NFR008、IF007と、AC02-030〜034、AC02-038、AC09-008〜009の技術検証。POC-01、POC-02がマージ済み。作業開始時のチェックアウトにはPOC-03・04が含まれておらず、PR作成時に両PoCを含む最新のmainを取り込んだ。既存ルート・マイグレーション・依存関係から分離し、`dev-002/poc-07-withdrawal` で実施した。

| 検証 | 判定 | 実施範囲 |
| --- | --- | --- |
| 実MySQLでの退会、障害復旧、並行制御、論理バックアップ復元 | PASS | MySQL Community Server 8.4.13、InnoDB、専用Dockerコンテナ |
| CakePHPのCSRFミドルウェアとサーバー側の退会操作検証 | PASS | テスト専用リクエストハンドラー |
| Google再認証の代替インターフェース | PASS | サーバー側テストダブルでsub、鮮度、最終確認を検証 |
| 実Googleによる退会時再認証 | BLOCKED | POC-01の実接続未確認と、Google側でオンデマンド再認証を強制できない制約を継承 |
| ファイルで代用した外部セッション・キャッシュ | PASS | 失効障害後の再処理、アクセス遮断、復元ゲート閉鎖を確認 |
| 実外部削除記録・オブジェクトストレージ | BLOCKED | 未設定。改ざん・欠損・I/O障害はローカルファイルで検証 |
| 既存POC-02の外部セッションと本番キャッシュへの統合 | BLOCKED | 専用DBとローカル代替アダプターで検証。既存のファイルセッション、実外部キャッシュ、複数ホストの失効は統合後の検証対象 |
| **総合** | **BLOCKED** | 実Google・実外部保管を使った受入判定が残る |

PHP 8.4.28、PHPUnit 12.5.45で、POC-07は23件・535アサーション、既存スイートは47件・728アサーションが通過した。PHP_CodeSniffer、再現スクリプトの構文検査、差分の空白検査も通過した。障害注入でPHP例外を使った試験のほか、権限変更による実ファイル書込失敗とSIGKILLによるプロセス停止を再現した。

### 退会・二重書込・再処理

1. 会員セッションから対象の会員IDを取得し、InnoDBの会員行を `SELECT … FOR UPDATE` でロックする。ロック取得後にセッショントークンを再検証する。クライアントが指定する会員IDを受け取る引数は設けない。
2. 操作に紐づいたサーバー側再認証結果を取得する。登録済みsubとの完全一致、開始より後かつ現在から300秒以内の認証時刻、開始から300秒以内、CSRFトークン、説明に対する最終確認を要求する。300秒はPOC-01に合わせた検証値。退会理由、管理者承認、猶予期間は用意しない。受領票は暗号学的乱数256ビットで発行し、サーバー側で認証セッション・退会試行に紐付けることをアダプターの契約とする。
3. ローカルの独立記録に `prepared` を保存し、その場で検証済みの意思を `authorized` に遷移させる。最新のスナップショット参照を同期保存した時点が不可逆点。準備のみなら削除を実行せず、通常アクセスを継続し、再送時は引き続き新鮮な本人確認を要求する。復元時にも削除対象から外す。
4. `authorized` 以後は対象会員のログイン、キャッシュ参照、学習更新を拒否する。誤り報告と対応履歴を匿名化し、DB管理下の会員セッションとログイン確認用トークン、学習データ、会員キャッシュ、会員を一つのトランザクションで物理削除する。報告の参照解除を先に実行し、学習データとキャッシュは外部キーの `ON DELETE CASCADE` で削除する。途中障害でDBがロールバックしても、確定した意思は残る。
5. DBコミット後に接続済みの外部セッション・キャッシュの失効を確認し、`completed` を同期保存して再取得する。完了照会では保存済みの確定記録と会員行の消失を両方確認する。記録が取得できないときは完了を返さない。通信断後に会員セッションが消えていても、秘密の操作受領票で完了状態だけを照会できる。受領票にメールや会員IDを埋め込まず、ログやURLへ出力しない運用を前提とする。
6. `recover()` は真正性を確認した `authorized` だけを再実行する。DB削除やコミット直後の障害に対しても同じIDで削除を繰り返せる。準備しか保存されていない場合は本人による再試行に委ねる。本実装でのジョブのスケジュール、監視、再試行の間隔は別途接続する。

| 障害時点 | DB会員行 | 独立記録 | 会員アクセス | 完了表示 | 復元時 |
| --- | --- | --- | --- | --- | --- |
| 最初の記録書込前／書込のI/O失敗 | 残る | なし | 既存の真正な記録を読めれば許可 | 不可 | 対象外 |
| 準備保存直後・プロセス停止 | 残る | prepared | 許可 | 不可 | 対象外 |
| 意思確定直後・DB削除途中・セッション失効途中・コミット直前 | ロールバックで残る | authorized | 拒否 | 不可 | 再削除 |
| DBコミット直後・外部失効の失敗・完了記録の書込前 | 消失 | authorized | 拒否 | 不可 | 再削除 |
| 完了記録保存後に応答消失 | 消失 | completed | 拒否 | 受領票で確認可 | 再削除 |

会員アクセスの判定で台帳の取得・検証に失敗した場合は拒否する。MySQLの並行試験では、独立した接続を使い、`performance_schema.data_lock_waits` に競合が出たことを確認してから退会のロックを解放した。回答、設定、ブックマーク、履歴移行、ログイン、別操作IDでの退会、同一操作IDの退会を競合させた。最初に確定した削除だけが残り、旧セッションからの書込は拒否された。

報告本文と対応本文は全文削除し、コンテンツID、誤り分類、対応状況を保持する。個人情報の自動検出に依存しない。実テーブルの追加自由記述、添付、履歴、ログ、検索インデックスは統合前に所在を棚卸しし、退会前後のダミーデータの照合とサンプリングで削除範囲を確認する。現行PoCではDB内の他会員・ゲスト・管理者セッションが退会後も保持される。画面でゲストに切り替える処理は既存ゲスト導線への接続時に検証する。

### 独立削除記録と保存期限

記録の項目は、操作ID、会員ID、処理状態、状態更新のUTC時刻。sub、メール、履歴は含めない。全件スナップショットをHMAC-SHA-256で認証し、先に内容、次にスナップショットを指す参照ファイルを、同一ファイルシステム内の一時ファイルに書き込み、`fsync` とアトミックな名前変更で公開する。プロセス間の `flock` は並行書込を直列化する。途中で残った未参照のファイルは次の書込時に回収する。明示的に初期化された署名済みの空集合と、参照・実体の欠損や取得不能は区別する。単純な過去参照への差替えは旧スナップショットの欠損として拒否する。参照・スナップショット双方を過去の整合した組に差し替える攻撃は、このローカル構成だけでは検知できない。

30日保存には、棚卸し・障害調査・再削除の余裕として7日を加え、削除意思確定から最低37日を暫定提案とする。37日が経過しても、対象会員が含まれ得るバックアップ、スナップショット、binlog、複製、エクスポート、復元作業中のコピーがすべて復元不能と確認できるまで失効を停止する。バックアップ削除失敗や棚卸し不能の間は保持を延長して通知する。PoCは期限による自動削除を行わず、終了時に検証ファイルを破棄する。本番での保存期限は要件承認を経て確定する。

### バックアップ復元と公開再開

- `mysqldump --single-transaction --no-tablespaces` で退会前と再登録後の2本を取得した。新会員には新しいランダムな会員IDを発行し、新規同意を同じDBトランザクションで記録した。再登録後のダンプでは新会員の同意とブックマークを保持し、旧会員の履歴がないことを検証した。
- 切替時は元DBのゲートを閉じて書込を止めてから、別の隔離スキーマを使う。復元先のゲートを閉じたまま `mysql` でダンプを取り込む。参照ファイル、スナップショット、HMAC鍵、ゲートはDBダンプの外に置く。
- `authorized` と `completed` の旧会員IDを再削除する。複数退会、DBコミット前に中断した意思確定済みの退会、準備段階の会員、新旧会員と対象外会員を比較した。再削除は操作を繰り返しても同じ結果になり、復元先から元DBの完了記録を更新することはない。
- 全種別のDBセッションとログイン確認用トークン、会員キャッシュを消去する。外部キーの参照整合性、旧IDの不在、報告本文の消去、セッションとキャッシュが空であること、記録が処理中に変わっていないことを確認する。トランザクションのコミットと外部セッション・キャッシュの失効確認後に、復元先ゲートで公開可能を判定する。記録の欠損、改ざん、取得不能、再削除の失敗では閉じたままにする。PoCのゲートはローカルファイルで、実サービスの公開操作は行わない。

### 変更ファイル

- `src/Poc07/Withdrawal.php` — 退会、認証セッション、会員更新、再登録、再処理、復元後の再削除・検証
- `src/Poc07/DeletionLedger.php`、`AtomicFile.php`、`PublicationGate.php` — 独立記録、永続化、隔離と公開判定
- `src/Poc07/Reauthentication.php`、`ExternalMemberState.php` — 再認証結果と外部状態失効の接続インターフェース
- `tests/Support/Poc07/schema.sql`、`run-mysql.sh`、`tests/TestCase/Poc07/WithdrawalTest.php` — 専用スキーマ、再現スクリプト、自動テスト
- `docs/poc-results.md` — 既存記録に追記

### 再現手順

1. ロックファイルに従って既存Composer依存をインストールする。PHPに `pdo_mysql`、`pcntl`、`posix` があり、ローカルまたはCloudのDockerで `mysql:8.4` が取得可能であることを確認する。実ファイル書込障害の再現にはPHPを非rootで実行する。
2. リポジトリルートから `tests/Support/Poc07/run-mysql.sh` を実行する。別のPHP実行ファイルを使う場合は `POC07_PHP=/path/to/php tests/Support/Poc07/run-mysql.sh` を使う。専用コンテナをネットワークなし・TCPポート0・Unixソケットのみで起動し、DBはtmpfsに置く。テストはコンテナの設定と接続先を確認してから、生成した名前の専用スキーマだけを操作する。ダンプと復元はテストが実行する。終了時にコンテナと一時ファイルを削除する。
3. 既存テストは `php vendor/bin/phpunit --exclude-group poc07-mysql`。コード規約の確認は `php vendor/bin/phpcs src/Poc07 tests/TestCase/Poc07`。

### 本実装に向けた設計提案と未解決事項

- **DB設計** — 会員世代を表す再利用しないIDを学習データ、移行処理、セッション、キャッシュの主参照にする。会員行ロックと外部キーを、非同期ジョブや遅延リクエストを含む全書込入口で適用する。46テーブルの削除・匿名化マッピング、外部キー、ログ、個人を特定できない集計の確認が必要。個別の利用停止回避を扱う場合は、別目的の承認を得たうえで、鍵付き識別子と必要最小限の期限・根拠に絞る。
- **認証** — POC-01の検証を引き継ぎ、実Googleの `auth_time` と重要操作の開始・会員・試行への結合を検証する。POC-02のファイルセッション、キャッシュ、管理者・ゲスト導線にはDB側の会員世代チェックを接続する。外部失効は確認可能で再実行できる処理とし、その完了まで退会完了を保留する。復元時は別管理の世代を更新し、外部セッション、署名付きトークン、OAuthの進行中取引とキャッシュを一括無効化する。
- **インフラ** — R2等で暗号化した削除記録とDBバックアップの資格情報・保存管理を分離する。最新版の参照は独立した単調カウンタや追記専用の監査先で照合し、参照とスナップショットの同時巻き戻しを検出する。条件付き更新と複数プロセスの排他、鍵の保管・更新、取得不能時の待機、実外部環境での耐障害性を検証する。公開ゲートは全入口に適用し、元サービスの書込停止と復元先への切替を同じ運用手順に含める。
- **後続範囲** — RPO/RTO各24時間、暗号化外部バックアップの運用検証はPOC-10とDEV-021で実施する。上記は変更提案であり、承認済み要件や既存本番DB定義へは反映していない。
