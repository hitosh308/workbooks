# Codex引継ぎ

## 現在の作業状況

- OPT-001（PR #39）とCI-001（PR #40）は `main` に統合済み。公開済みCodex Cloud環境を再利用する。[環境の使い方](../README.md#codex-cloud) · [CI運用](../README.md#github-actions)
- OPT-002〜004（PR #41）は `main` に統合済み。開発ルール、試験の分担、計測の報告項目は [AGENTS.md](../AGENTS.md) を参照する。
- GAP-005・011は対応媒体と既存機能の範囲で隔離実装完了。78件は隔離PASS 65、PARTIAL 11、BLOCKED 2で、実配備判定は全件未判定。WDR-01〜07は隔離PASS、WDR-08はPARTIAL。[最終判定と検証記録](gap-005-011.md#step6-最終統合検証)
- GAP-022（PR #42）は統合済み。ゲスト保守・履歴移行、会員Session保全を含む [main全回帰](https://github.com/hitosh308/workbooks/actions/runs/47598179743) が成功した。
- GAP-016（PR #43）はmainに統合済み。A〜KのPASSは9件、退会・再登録と全媒体復元はPARTIAL。REV-01とREV-02〜04の39条件、切断再送、統計・履歴、期限保守の根拠は[判定表](gap-016.md)を参照。
- GAP-017（PR #44）はmainに統合済み。自動ルート、Cookie応答のキャッシュ、Host設定異常、共通エラーログを修正。条件別判定と配備ゲートは[検証記録](gap-017.md)を参照。
- CI-002（PR #45）はmain統合済み。全回帰とランナー総時間は[CI #162の実測](../README.md#導入時の検証記録)を参照。
- GAP-009・015・019（PR #46）はmain統合済み。GAP-009はChromiumで主要操作を確認し、対象実機と公開動画の字幕確認をDEV-022へ引継ぎ。GAP-015は現行REV-04で充足、GAP-019は現行実測で証跡を補完。[条件別判定](gap-009-015-019.md)

- DEV-015（PR #47）はmain統合済み。管理者独立認証・監査と旧Session失効の[検証記録](dev-015.md)。[統合後の全回帰](https://github.com/hitosh308/workbooks/actions/runs/47614546815)は4分1秒で成功。
- DEV-016（PR #48）はmain統合済み。[統合後の全回帰](https://github.com/hitosh308/workbooks/actions/runs/47627419660)は3分52秒で成功。S046/S047/S049、TB08/TB16、管理者の再認証付き下書き編集・停止を実装。DEV-016適用時は38表327列。[受入条件別の結果](dev-016.md)

- DEV-017（PR #49）はmain統合済み。[統合後CI](https://github.com/hitosh308/workbooks/actions/runs/47632538001)は3分34秒で成功。S050、ADM01〜03、TB43、登録Schema・生成AIパスポート例を実装。現行39表338列。PR #49の[初回CI](https://github.com/hitosh308/workbooks/actions/runs/47630852758)は3分58秒で成功。別IDの完全重複拒否と本文一致警告を追加し、本文が異なる問題の類似条件・閾値は判断待ち。制作向けエクスポート、取消・再送・異常終了、旧媒体を含む[試験と判断事項](dev-017.md)を参照。

- DEV-018（PR #50）はmain統合済み。[統合後CI](https://github.com/hitosh308/workbooks/actions/runs/47637336865)は4分22秒で成功。S051、ADM04〜06、TB21、セット承認・公開と収録切替を実装。DEV-018適用時は40表349列。CNTの正式な必須項目・配点・重大不備条件は判断待ち。[受入条件・検証記録](dev-018.md)

- DEV-019（PR #51）はmain統合済み。[統合後CI](https://github.com/hitosh308/workbooks/actions/runs/47640532747)は3分47秒で成功。S007/S018/S045/S053/S055、API18/19、TB38/39/45/46を追加し、44表386列。[受入条件・通知・退会と判断事項](dev-019.md)

- DEV-020はS047教材・販売先、掲載4画面、公開SEO、API20解析同意、S038〜044を統合。TB40〜42追加後は47表411列。承認済みASP・実GA4と問い合わせ実受付は初期状態で閉鎖。[受入条件・公開前の判断事項](dev-020.md)

- UI-001（PR #53）はmain統合済み。[統合後CI](https://github.com/hitosh308/workbooks/actions/runs/47647726325)は4分41秒で成功。通常・演習・管理の共通レイアウトとブランド素材を更新。[デザイン仕様](ui-design/design-system.md)をUI-002以降で再利用する。

- UI-002（PR #54）はmain統合済み。[統合後CI](https://github.com/hitosh308/workbooks/actions/runs/47651839014)は4分1秒で成功。

- UI-003（PR #55）はmain統合済み。[統合後CI](https://github.com/hitosh308/workbooks/actions/runs/47654107976)は4分24秒で成功。
- UI-004（PR #56）はmain統合済み。[統合後の全回帰](https://github.com/hitosh308/workbooks/actions/runs/47656553927)はマージコミット `cc33c5d` で4分27秒、成功。
- UI-005（PR #57）はmain統合済み。[統合後CI](https://github.com/hitosh308/workbooks/actions/runs/47659476257)は4分18秒で成功。
- UI-006（PR #58）はmain統合済み。[統合後CI #192](https://github.com/hitosh308/workbooks/actions/runs/47663286284)成功。管理ナビと長い分野名の折返しを修正。隔離環境の画面・状態別結果、受入判定、画像、配備前の残件は[最終レビュー](ui-design/final-review.md)を参照。

- DEV-021 STEP1（PR #59）のマージコミット `cb2fbbd` と [main CI #194](https://github.com/hitosh308/workbooks/actions/runs/47705554059) の全13ジョブ成功を照合。
- DEV-021-2AB（PR #60）は `a55a897` でmain統合済み。分離配置、共通設定、公開設定の差分承認、`bin/deploy`、キャッシュバスティング、CSP対応を実装。[初回・通常更新・障害時の操作](deployment.md)
- DEV-021-2AB-REV01（PR #61）は `b14bb5a` で統合済み。[main CI #198](https://github.com/hitosh308/workbooks/actions/runs/47721781935) 成功。Web・CLIのPHP 8.3.37、モジュールモード、固定IPでのTLS検査とCakeのDB接続単位UTCに対応した。
- DEV-021-2AB-REV02（PR #62）は `3118a1b` で統合済み。[main CI #200](https://github.com/hitosh308/workbooks/actions/runs/47725199823) 成功。初期構築は `production` のまま `--bootstrap` を使い、公開を閉じたまま終了する。
- DEV-021-2AB-REV03（PR #63）は `d19d512` でmain統合済み。初回配備前のさくら固定HTTPS試験で `Require local` が403を返したため、本番初期構築に専用の常時503・`no-store` の公開設定を採用した。[初回配備前の記録](deployment.md#初回配備前の記録と手順) · [隔離試験](../tests/Support/Deployment/run.sh)
- オーナー報告では、本番の初回配備は2026年12月7日13:53:07 JSTに成功。配備SHAは `d19d51229f3008a365a6ee0d8c61c6749484521a`。DBは48表、業務表47表、migration履歴16件、業務データなし。暗号化バックアップ・隔離復元試験・外部への記録保全と、Web・CLIのUID一致、非公開設定の読込み、`tmp`・`logs` の書込み確認は完了。親・子の二重閉鎖を維持し、HTTP 503を確認済み。正式公開は未実施で、本番通常配備は復元ゲート未完成のため **BLOCKED**。[初回配備の実績](deployment.md#本番初回配備の実績)
- DEV-021-STG01（PR #64）はmain統合済み。オーナー再レビュー合格、全回帰CI #204は4分35秒で全13ジョブ成功。正式判定はPASSがAC02・08・09・10、隔離PASSがAC01・03・04・05・06・07。[受入記録](deployment.md#dev-021-stg01の受入記録) · [全回帰CI #204](https://github.com/hitosh308/workbooks/actions/runs/47760625557)
- DEV-021-STG02（PR #65）は `091f10c` でmain統合済み。全回帰CI #208の13ジョブ成功。検証専用DB・アカウント・固定UUID・承認済み接続先、厳密なGRANTと可視スキーマの照合を、既存の個別承認で運用する。[個別承認](deployment.md#さくら共有mysqlの個別承認) · [全回帰CI #208](https://github.com/hitosh308/workbooks/actions/runs/47772596182)
- DEV-021-STG03（PR #66）は `14c6978` でmain統合済み。2026年12月7日のオーナー報告で実機PASSとなったのは、Basic認証、HTTPの書込み停止と閉鎖復元、検証DBユーザーの当日観測範囲。12月8日以降の認証ログ確認、cron・ワーカーの停止と排出、正式配備後のアプリ動作は未確認。[実機証跡と判定](deployment.md#dev-021-stg03の実機証跡と判定)
- DEV-021-STG04は、2026年12月7日に事業オーナーが正式承認したSTG-J04を反映。既存のさくら環境・DB構成を継続し、事業者内部の権限境界が未確認であること単独での配備停止を解消した。DB名衝突は残存リスクとして管理し、他契約者のDBへのアクセス権限を含む想定外の権限を検知した場合は停止する。[STG-J04の設計判断](dev-021.md#dev-021-stg04の設計判断)

- DEV-021-STG05のオーナー報告では、12月7日のさくら検証環境初回配備とゲスト14項目の確認が完了。PHP 8.3.37はbcryptのみで、初期OWNER登録が失敗した時点で `admins` と `admin_audit_logs` はともに0件。[管理者パスワードの互換性と要件変更](dev-015.md#dev-021-stg05-管理者パスワードの互換性)

## 次回の再開位置

STG05のbcrypt利用時の72バイト上限をオーナーがレビューする。PR承認・統合後、オーナーが検証環境の通常更新手順と既存ゲートに従って配備し、初期OWNER登録、仮パスワードの初回変更、再ログインを実機確認する。12月8日以降の認証ログも引き続き確認する。[検証環境の運用条件](deployment.md#dev-021-stg04の次回実機作業)

## 本番公開前の残件

1. DEV-021 STEP1の[配備判断・費用・実測手順](dev-021.md)をレビュー。T021はKAGOYA 4GBを承認し、本番構成をさくらスタンダードへ変更する正式記録は未確認。D21-01〜07の判断と公開ゲート完了まで公開保留。実運用のCNT基準、法務・実案件・問い合わせの保持／外部送信、POC-08の承認記録も公開前に確認する。
2. 本番の初回配備の開始・成功記録と親・子の二重閉鎖を保全する。アクセス制限下の本番アプリの確認は認可方式の承認後に行う。外部台帳・独立証跡と通常配備用の全入口停止には本番アダプタが必要。[本番通常配備の条件](deployment.md#正式公開後の通常デプロイ未解禁)
3. 退会・復元の配備作業は [DEV-021の必須ゲート](gap-005-011.md#本番公開前の必須ゲート) から再開する。外部台帳と独立証跡の権限分離、全バックアップの目録・復元不能証跡、旧版・鍵の扱い、共有短命ストア、監視・運営照会を確定する。[GAP-011](gap-011.md) · [GAP-021](gap-021.md)
4. GAP-011-D02の削除後の期限付き主体照合とOWNER例外削除の本人確認方式を決定する。DEV-021で運営メールと再送ワーカーの定期起動・監視を設定し、DEV-022で実Google・外部ストア・さくらのレンタルサーバ スタンダードの全入口・全媒体の復元を検証する。GAP-017で残した実配備の認可・キャッシュ・全ログの秘匿と、GAP-016の横断E2Eを公開前に実施する。
5. 公開判定・退会の有効化・ISS-001解消は実配備ゲート完了後。オーナーの最終承認まで本番公開を保留する。[隔離試験と閉鎖時の手順](gap-005-011.md#隔離試験の再現手順)
