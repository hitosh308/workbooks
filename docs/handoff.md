# Codex引継ぎ

## 現在の作業状況

- AUT-010-D-FIX01-REV01（PR #103、`fix/aut-010-d-fix01`）は基準HEAD `ea75a0f2` のR01・R02に限定し、登録する完成ZIPの実取得前後でqueueRecordの主体・対象検証を再利用。最新一覧と既存registration-observationのversionを下限として減少を拒否し、採用値・品質証跡・DB結果は維持。固定スキルSHA・DBスキーマ・設定変更なし。関連179件・隔離MySQL75件、PHPCS・PHPStan成功、自己レビュー完了。前HEADのCIは全13ジョブ成功（7分25秒）。次回はREV01最新HEADのCI結果・実測時間とレビューを確認。実機操作・Drive更新・制作・実登録・公開は未実施。[修正範囲・復旧・移行](aut-010-d-fix01.md)
- AUT-010-A-FIX02（`fix/aut-010-a-fix02`）は基準main `0e48faa3` から、固定検証ルートに限り `AUT_QUALITY_APPROVED_RULE` の私有設定を完全一致で許可。値検証・外部値競合・本番無効・手動ルールを維持。実ローダー27件、関連159件、隔離MySQL59件、PHPCS・PHPStan・環境チェック成功、自己レビュー完了。固定スキルSHAと新配備SHAは共存可能（実承認SHAは未取得）。次回はPRのCI結果・実測時間とオーナーレビューを確認。実機操作・制作・登録・公開は未実施。[修正・試験・SHA条件](aut-010-a-fix02.md)
- AUT-010-C-FIX01（`feature/aut-010-c-fix01`）は検証向けのtar・gzip・OpenSSLバックアップを追加。現行配備 `d78de6a6` から承認済み私有CLIを使って取得し、配備用SQLはアーカイブ全体の照合後に準備する。基準mainは `4106b139`。MySQL 8.4.13でGNU tar・bsdtarの隔離試験と既存のゲストrestic復元試験が成功。次回はPRとCIの結果、オーナーによる実機受入、配備前取得と復元結果を確認する。restic終了コード137の原因は未確定。[取得・運用・隔離試験](aut-010-c-fix01.md)
- REV01（PR #95）は全回帰のDBジョブに `staging_archive` を必須化した。深さ1のcheckoutとMySQL 8.0.46・8.4.13で検証。旧HEADのCI #287の `admission-3` はMicrosoftのAPT配信元HTTP 403で失敗。PR最新HEADの全回帰を確認する。[PR #95](https://github.com/hitosh308/workbooks/pull/95) · [CI #287](https://github.com/hitosh308/workbooks/actions/runs/48752586550)
- REV02はCI #288の `Test / database` で不足していた `rg` を、DBアクセス拒否の判定箇所で `grep -Fq` に変更した。`rg` がないPATHでMySQL 8.0.46・8.4.13の隔離試験が成功。次回はPR最新HEADの全回帰を確認する。[CI #288のDBジョブ](https://github.com/hitosh308/workbooks/actions/runs/48753622822/job/149875714657)
- AUT-009（`feature/aut-009`）はS050・S051、手動／自動品質ルール、問題版・採用レビュー・学習履歴との互換性を机上確認した。既存データの再登録・一律再評価・履歴削除は不要。変更は `docs/aut-009.md`、`docs/deployment.md`、`docs/aut-008.md`、本書。日次バックアップ外の保全と復元照合、キュー設定下の再送・停止手順を追記。コード変更なし、差分確認と `git diff --check` を実施。基準 main `9b94611` のCI #284は全13ジョブ成功（7分50秒）。[AUT-009](aut-009.md) · [CI #284](https://github.com/hitosh308/workbooks/actions/runs/48734258290)
- AUT-010-A-FIX01（`feature/aut-010-a-fix01`）は基準 main `cf82a59e` にAUT010-J08・J09を反映。通常は `WORK_PROCESS` と、利用条件・対象範囲に応じた公式例題方式を選ぶ。旧プロファイルは厳格方式を継続。関連PHPUnit 171件、PHPCS、PHPStanが成功。次回はPR・CIと承認済みの索引・プロファイル・固定スキルSHAを確認してから検証受入へ進む。実機操作、登録、制作、公開は未実施。[設定と切替](aut-008.md#証跡方式の切替) · [AUT-010・011受入](aut-009.md#aut-010-手動workによる統合受入)

- AUT-008-REV01（PR #93）はWork・さくら間をDrive非同期へ変更。固定 `queue.json`、`support.zip`、`results.json` と実行要求・証跡の読戻しを使用する。独立観測の署名必須とWorkのSSH・生OAuthを廃止し、取得主体・原本・時系列の検証を維持。非空公式例題の比較形式を是正。基準HEAD `deff200` のCI #282は全13ジョブ成功（7分34秒）。実Workと定期実行はAUT-010・011へ。[REV01の受入と復旧](aut-008.md) · [基準CI #282](https://github.com/hitosh308/workbooks/actions/runs/48728905626)

- AUT-007-REV01（PR #92）は、CI #279の私有ZIP権限・候補ルール拒否文言と、同一バッチの最終改訂と重複照合の不一致を是正。AUT-008は保留・不合格を含めた `final_records` と重複のみの追記 `wip_recheck` を独立に確認する受信契約を引き継ぐ。AUT-010・011のWork実測は未実施。[REV01の対応](aut-007.md#rev01-ciと同一バッチ内の最終改訂照合) · [PR #92](https://github.com/hitosh308/workbooks/pull/92)
- AUT-007-C02（`feature/aut-007`）は、固定SHAの制作スキル、Pythonの完成ZIP生成、`CNT122-PRE-1.0` と登録・公開の正式判定、受信証跡の照合、制作中・保留台帳を追加。自動登録は隔離経路のみ。本番適用は別承認。AUT-008は信頼済み依頼・Drive受信・証跡保管と公式例題索引の接続、AUT-010・011は手動Work・定期実行での実測を引き継ぐ。[実装・受入・次工程](aut-007.md) · [PR一覧](https://github.com/hitosh308/workbooks/pulls?q=is%3Apr+head%3Afeature%2Faut-007)
- AUT-006 REV02統合後の基準 main `9819c51f` はCI #278で全13ジョブ成功（6分34秒）。
- AUT-006 REV02（PR #91）は、再公開時に判定から除外する別試験版の追加収録レビューをPASSに限定した。共通問題版の未解消WARNは再公開を拒否する。REV01の収録・学習履歴の回帰を検証。DBスキーマ変更は0件。次回はREV02のCIとオーナーレビュー、AUT-007の正式ルール・外部証跡を確認する。[再現と受入](aut-006.md#rev02-共通問題版に関するwarn) · [PR #91](https://github.com/hitosh308/workbooks/pull/91) · [基準HEADのCI #276](https://github.com/hitosh308/workbooks/actions/runs/48706896378)
- AUT-005 REV01（PR #90）は登録前と結果送信前にDrive台帳がDBの完全な部分集合であることを照合する。復元後は台帳と未送信コミットの証跡を確認し、独立した再開承認まで自動登録を停止する。main統合後のCI #274は全13ジョブ成功（7分27秒）。[受入条件・運用](aut-005.md) · [PR #90](https://github.com/hitosh308/workbooks/pull/90)
- AUT-004 REV01は基準main `bb791c88` に反映済み。改訂ごとのレビュー会話・担当の照合、支援データの取得から初回利用開始までの36時間判定を継承する。[契約と検証](aut-004.md) · [PR #89](https://github.com/hitosh308/workbooks/pull/89)
- AUT-003（PR #88）は `bab44a3` でmainに統合済み。全資格・全問題版の整合スナップショット、収録集計と固定 `support.zip` の生成・読戻しを実装。[main CI #268](https://github.com/hitosh308/workbooks/actions/runs/48509975447) は全13ジョブ成功（7分17秒）。実Drive、配備、日次cronは承認後の工程。[出力仕様・試験・障害対応](aut-003.md)
- AUT-002（PR #87）は `c2e6d2e` でmainに統合済み。独自プロパティを任意化し、承認済みDriveフォルダ構成に対応。[main CI #266](https://github.com/hitosh308/workbooks/actions/runs/48503949520) は全13ジョブ成功（7分24秒）。検証環境の実Drive受入、AUT-004・005の投入ZIP環境照合、AUT-005の冪等性とAUT-QA-001の正式ルール改訂は後続。[承認・運用・受入結果](aut-002.md) · [PR #87](https://github.com/hitosh308/workbooks/pull/87)

- CNT-112-I13は `feature/cnt-112-i13` で公式サイト、根拠資料、Markdown、教材、管理資料の外部リンクアイコンを統一。楽天指定HTMLは原本と別タブの表示案内を維持。次回はPR最新HEADの全回帰CIの結果・実測時間とオーナーレビューを確認する。[PR一覧](https://github.com/hitosh308/workbooks/pulls?q=is%3Apr+head%3Afeature%2Fcnt-112-i13) · [受入検証・画面キャプチャ](ui-design/cnt-112-i13/README.md)
- CNT-112-I12（PR #84）は `d60e545` でmainに統合済み。S047に試験版ステータス検索を追加し、S049とドロップダウン、GETパラメーター検証を共通化。[全回帰CI #259](https://github.com/hitosh308/workbooks/actions/runs/48445838322) は全13ジョブ成功。[AC01〜20・SQL計測・画面キャプチャ](ui-design/cnt-112-i12/README.md)
- CNT-112-I06（PR #83）は `bff92a0` でmainに統合済み。S049の資格＞試験版＞問題のツリー、最新版の複数状態検索、収録履歴と未収録の表示、独立ページングを追加。[AC01〜42・SQL計測・画面キャプチャ](ui-design/cnt-112-i06/README.md)
- CNT-112-I05（PR #82）は `82b6634` でmainに統合済み。[全回帰CI #255](https://github.com/hitosh308/workbooks/actions/runs/48437202471) は全13ジョブ成功。[S047受入検証・画面キャプチャ](ui-design/cnt-112-i05/README.md)
- CNT-112-I09（PR #81）はmainに統合済み。ブックマークの簡素化、出題ナビゲーションの表示・配色改善、外部リンクの別タブ対応を実装。基準mainの隔離Chromiumでは根拠資料の別タブ動作を再現済み。検証環境での指摘の原因は未特定。[受入検証と画面キャプチャ](ui-design/cnt-112-i09/README.md)
- CNT-112-I02（PR #80）はmainに統合済み。通常演習・復習・個別演習・実力テストの上下に前後ナビゲーションを追加。REV01で残りの未回答がすべて公開停止された通常演習・復習を `PUBLICATION_STOPPED` の結果へ誘導し、HTML本文の受信停止でもブックマーク状態の再照合を再開できるようにした。JavaScript無効時も、完了済み演習の閲覧中の解説へ戻る。[main全回帰](https://github.com/hitosh308/workbooks/actions/runs/48268819349) · [画面キャプチャ](ui-design/cnt-112-i02/README.md)
- CNT-112-I03（PR #79）はmainに統合済み。共通演習・解説画面のブックマークを非同期化。REV01で同一署名・UUIDによる再送とフォーム・API共通の競合判定を追加し、REV02で確定拒否後の保留解除に対応。REV03は試験ランナー起動ごとにソルトを生成し、DockerでDBを再作成しても操作文脈の発行カウンターを試験間で引き継がないようにした。[main全回帰](https://github.com/hitosh308/workbooks/actions/runs/48260461925) · [PC](ui-design/cnt-112-i03/desktop-registered.png) · [スマートフォン](ui-design/cnt-112-i03/mobile-registered.png)
- CNT-112-I01（PR #78）はmainに統合済み。共通解説画面に保存済みの選択状態と選択肢ごとの正誤を表示する。回答確定前・実力テスト提出前の開示条件は既存の判定に従う。[PCの複数選択](ui-design/cnt-112-i01/desktop-multiple-1280.png) · [スマートフォンの単一選択](ui-design/cnt-112-i01/mobile-single-320.png) · [実力テストの未回答](ui-design/cnt-112-i01/mobile-mock-unanswered-390.png)
- CNT-122（PR #77）はGENAI-PASSPORT／2027-02の正式版を `CNT122-1.0` として整備。REV01で未公開の最新版を初公開できるようにした。Workの最終再評価には資格横断の重複照合証跡が必要。Q006・Q015は既存のWARN受容手続きへ引き継ぐ。 [設定・検証・操作手順](cnt-122.md)
- CNT-104-FIX03はPR #71でR04重点再レビュー待ち。台帳v4の6工程、実配布時刻、復元手順は[制作CLIのREADME](../tools/content/README.md)を参照。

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

- DEV-018（PR #50）はmain統合済み。[統合後CI](https://github.com/hitosh308/workbooks/actions/runs/47637336865)は4分22秒で成功。S051、ADM04〜06、TB21、セット承認・公開と収録切替を実装。DEV-018適用時は40表349列。 [受入条件・検証記録](dev-018.md)

- DEV-019（PR #51）はmain統合済み。[統合後CI](https://github.com/hitosh308/workbooks/actions/runs/47640532747)は3分47秒で成功。S007/S018/S045/S053/S055、API18/19、TB38/39/45/46を追加し、44表386列。[受入条件・通知・退会と判断事項](dev-019.md)

- DEV-020はS047教材・販売先、掲載4画面、公開SEO、API20解析同意、S038〜044を統合。TB40〜42追加後は47表411列。承認済みASP・実GA4と問い合わせ実受付は初期状態で閉鎖。[受入条件・公開前の判断事項](dev-020.md)
- DEV-021-AFF01はAFF-J01（2026年12月8日）に基づきS047の教材・販売先管理へ楽天公式テキストリンクを追加。DBは47表412列。楽天の一般公開S005・S006への限定と実機CSPをオーナーレビューに引き継ぐ。[登録・案件承認と実機受入](dev-020.md#dev-021-aff01-楽天公式テキストリンク)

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
- オーナー報告では、本番の初回配備は2026年12月7日13:53:07 JSTに成功。配備SHAは `d19d51229f3008a365a6ee0d8c61c6749484521a`。DBは48表、業務表47表、migration履歴16件、業務データなし。暗号化バックアップ・隔離復元試験・外部への記録保全と、Web・CLIのUID一致、非公開設定の読込み、`tmp`・`logs` の書込み確認は完了。親・子の二重閉鎖を維持し、HTTP 503を確認済み。正式公開は未実施で、本番通常配備は復元ゲート未完成のため **BLOCKED**。初回bootstrapは再実行しない。[初回配備の実績](deployment.md#本番初回配備の実績)
- DEV-021-STG01（PR #64）はmain統合済み。オーナー再レビュー合格、全回帰CI #204は4分35秒で全13ジョブ成功。正式判定はPASSがAC02・08・09・10、隔離PASSがAC01・03・04・05・06・07。[受入記録](deployment.md#dev-021-stg01の受入記録) · [全回帰CI #204](https://github.com/hitosh308/workbooks/actions/runs/47760625557)
- DEV-021-STG02（PR #65）は `091f10c` でmain統合済み。全回帰CI #208の13ジョブ成功。検証専用DB・アカウント・固定UUID・承認済み接続先、厳密なGRANTと可視スキーマの照合を、既存の個別承認で運用する。[個別承認](deployment.md#さくら共有mysqlの個別承認) · [全回帰CI #208](https://github.com/hitosh308/workbooks/actions/runs/47772596182)
- DEV-021-STG03（PR #66）は `14c6978` でmain統合済み。2026年12月7日のオーナー報告で実機PASSとなったのは、Basic認証、HTTPの書込み停止と閉鎖復元、検証DBユーザーの当日観測範囲。当時は認証ログ、cron・ワーカーの停止と排出、配備後のアプリ動作が未確認。[実機証跡と判定](deployment.md#dev-021-stg03の実機証跡と判定)
- DEV-021-STG04は、2026年12月7日に事業オーナーが正式承認したSTG-J04を反映。既存のさくら環境・DB構成を継続し、事業者内部の権限境界が未確認であること単独での配備停止を解消した。DB名衝突は残存リスクとして管理し、他契約者のDBへのアクセス権限を含む想定外の権限を検知した場合は停止する。[STG-J04の設計判断](dev-021.md#dev-021-stg04の設計判断)

- オーナーが2026年12月7日にSTG-J05〜J07を正式承認。検証初回配備ではBasic認証・書込み停止を維持。架空データ投入後、Basic認証を維持した検証環境でオーナーに限り書込みを解禁した。Argon2id非対応時はbcrypt（cost 12）を使用し、管理者パスワードは15〜128文字かつUTF-8で72バイト以内。Argon2id対応時は従来方式を維持する。[正式承認](dev-021.md#stg-j05j07の正式承認)
- DEV-021-STG05は実機受入合格・完了。検証初回配備と架空データ投入は成功し、`6a225714` でゲスト14項目がPASS。初期OWNER登録の失敗はPR #68で修正し、差分配備後の `ada5193e` で登録成功と管理者15項目のPASSを確認した。29項目は各SHAでの基本動作確認で、DEV-022の総合テストと全受入条件の判定は残る。[実機配備・動作確認](deployment.md#検証環境の実機配備動作確認) · [main CI #215](https://github.com/hitosh308/workbooks/actions/runs/47799368776)
- 2026年12月8日時点で検証環境はBasic認証下でオーナー限定稼働中（オーナー報告 `7df6f039`、47表412列、AFF01適用済み）。本番は閉鎖中（`d19d512`）。DEV-021全体は継続中。[現在の環境と次回作業](dev-021.md#現在の環境と次回作業)

## 次回の再開位置

D21-01でさくらのレンタルサーバ スタンダードをMVPの正式な本番として承認。D21-02P（2026年12月8日）でゲスト先行・会員第2段階とする。PR #74でGUEST01の設計レビュー合格。GUEST02で公開モード・会員経路遮断と隔離入場を実装。GUEST03で本番ゲスト運用のコードと隔離試験を追加。GUEST04は二重閉鎖と初回記録の照合、専用DB・上位制御の実機受入から再開する。本番の閉鎖を維持し、公開判断はDEV-024で行う。[実機受入手順](dev-021-guest04-runbook.md) · [設計・受入・依存関係](dev-021-guest-release.md)

GUEST03-REV01は専用復元DBの厳密な共有MySQL例外、復元CI、bootstrapの既存制約と再実行拒否、手動障害復旧を整備。GUEST04でGRANTの採否、FreeBSDの排出、実機mysqldump 8.0.35とサーバー8.0.46の互換性、静的込みの性能、接続権限、RPO/RTOを確認する。[レビュー対応](dev-021-guest-release.md#dev-021-guest03-rev01のレビュー対応) · [手動復旧](dev-021-guest04-runbook.md#障害時の手動復旧)

DEV-021-BKP01で、D21-02Aに基づく同一サーバー内の日次バックアップCLIを実装。検証実機のスモーク `2c816de3` は取得・ファイル読戻し成功。検証の日次cron登録と専用DBへのSQL復元はオーナー報告で成功。cron初回実行と詳細証跡の照合が残る。本番は運用条件達成まで保留。[日次バックアップ運用](deployment.md#日次バックアップ)

認証ログは一部確認済み・最終判定保留。12月8日の検査で診断用アクセスに対応する記録が取れなかった。同日にオーナーがホスト名の記録とエラーログ保存を有効化した。12月9日以降に使い捨て認証情報・診断用Cookie等で診断アクセスと対応ログを照合する。[認証ログの確認記録](deployment.md#認証ログの確認記録)

DEV-021-OAUTH01（PR #72）はmainに統合済み。検証のGoogle OAuth実機受入と第2段階の本番公開は別工程。基点 `4c95750f` の [main CI #219](https://github.com/hitosh308/workbooks/actions/runs/47961150304) は全13ジョブ成功。実Googleを有効にする前に、12月8日の診断 `shikakumo-logcheck-20261208T104406`（Basic成功204、失敗401、架空callback 303）に対応する事業者ログを照合し、オーナーが規約文案を承認・登録する。資格情報はオーナー管理。実Google認証とさくら側のログ秘匿は未確認。[有効化・登録と実機試験手順](deployment.md#検証環境のgoogle会員ログイン)

D21-07AによりMVPの外部監視・アラート設定は延期。障害やバックアップ失敗の発見が遅れるリスクを残し、当面はオーナーがバックアップログ等を手動確認する。サービス成長後に再評価する。[オーナー決定](dev-021.md#d21-07a-mvpの外部監視アラート延期)

規約・プライバシーポリシー登録、GA4 ID発行、Search ConsoleのDNS所有権確認、楽天公式HTMLの下書きと未承認拒否、SMTP送受信はオーナー報告。実機でのHTML原本保持・不正HTML拒否・実GA4・実広告表示は未確認。ISSUE-MAIL-001とBUG-003候補を引き継ぐ。[検証実機記録](dev-021.md#dev-021-guest02-検証実機記録の更新)

## 本番公開前の残件

1. ゲスト段階は会員ゼロの来歴、会員入口遮断、全入口の停止・排出、整合バックアップと専用DBへの復元、旧管理者・ゲストSessionと操作文脈の失効を受け入れる。初回記録・親子閉鎖を保全し、オーナーが通常配備・再開を別途承認する。[本番通常配備の条件](deployment.md#正式公開後の通常デプロイ未解禁)
2. ゲスト段階のDEV-022で認可・キャッシュ・認証ログ・横断E2E、GA4・Search Console・ASP/広告・規約等を確認。問い合わせ実受付は無効、代替窓口はオーナー判断。実運用のCNT基準・権利とPOC-08の承認記録を確認し、DEV-023のコンテンツ登録後にDEV-024の公開判断へ進む。[ゲスト受入条件](dev-021-guest-release.md#10-受入条件)
3. 第2段階は実Google/本人再認証、退会・ISS-001、外部独立台帳/証跡、共有短命状態、全媒体目録・鍵・復元不能証跡、会員規約・通知/定期運用を受け入れる。GAP-011-D02の期限付き主体照合とOWNER例外削除時の本人確認を決定し、総合試験とオーナーの切替承認を経る。[会員公開の必須ゲート](gap-005-011.md#本番公開前の必須ゲート) · [第2段階の条件](dev-021-guest-release.md#8-第2段階への移行条件)
