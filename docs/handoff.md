# Codex引継ぎ
## 現在の作業状況
- IMP-ADM-003-D（`feature/imp-adm-003-d`、基準main `8afc641`）は試験版管理を基本情報・出題範囲・演習設定・公開管理の4タブに再編。試験指標・試験日程・教材は対象版を引き継いで資格管理を開く。次回は当PRの全回帰CIの結果と実測時間、オーナーレビューを確認する。[操作・検証](imp-adm-003-d.md) · [画面キャプチャ](ui-design/imp-adm-003-d/) · [対象PR](https://github.com/hitosh308/workbooks/pulls?q=is%3Apr+head%3Afeature%2Fimp-adm-003-d)
- IMP-ADM-003-Cは [PR #136](https://github.com/hitosh308/workbooks/pull/136) でmainに統合済み（`8afc641`）。資格管理の4タブ、2つの一括登録の導線、対象資格別の下書き・承認・登録受付履歴を実装。[操作・検証](imp-adm-003-c.md) · [統合後CI #397](https://github.com/hitosh308/workbooks/actions/runs/49713096410)
- IMP-ADM-003-Aは [PR #134](https://github.com/hitosh308/workbooks/pull/134) でmainに統合済み（`5a92e0a`）。カテゴリ管理、アイコン設定、資格情報一括登録・S050の参照限定を実装。資格情報JSON制作スキルの更新と配備は別工程。[設計・検証](imp-adm-003-a.md) · [画面キャプチャ](ui-design/imp-adm-003-a/) · [統合後CI #393](https://github.com/hitosh308/workbooks/actions/runs/49699549025)
- IMP-NAV-002（`feature/imp-nav-002`、基準main `89e206f7`）は通常の管理画面でシカクモロゴと「管理コンソール」を一つの `/admin` リンクにした。隔離MySQL・ChromiumでOWNERのTab／Enter、ADMINのスマートフォン幅でのクリック、未認証401・初回パスワード変更中403とリンク非表示を確認。関連PHPUnit 97件、管理者・会員設定回帰（4分59秒）、利用者向け演習回帰（1分59秒）に成功。次回はPR最新HEADの全回帰CIの結果・実測時間とオーナーレビューを確認する。[対象PR](https://github.com/hitosh308/workbooks/pulls?q=is%3Apr+head%3Afeature%2Fimp-nav-002) · [PC](ui-design/imp-nav-002/admin-brand-1280.png) · [スマートフォン](ui-design/imp-nav-002/admin-brand-390.png)
- IMP-NAV-001は [PR #132](https://github.com/hitosh308/workbooks/pull/132) でmainに統合済み。利用者向けPCヘッダー・スマートフォン下部ナビに4種の線画アイコンを追加。関連PHPUnit 25件、DEV-005・DEV-013のChromium試験、隔離MySQLで対象ナビ3状態・6幅を確認。[統合後CI #388](https://github.com/hitosh308/workbooks/actions/runs/49685531947) · [画面キャプチャ](ui-design/imp-nav-001/)
- AUT-016-D（`feature/aut-016-d`、基準main `6794138e`）は候補Schema、マスター参照、50枠Dry Run、既存シートへの行出力と読戻し、停止・排他下でのオーナー承認反映、Queue行の確認を追加。C2の既定無効を維持。次回はPRのCI・オーナーレビュー後、Eで別承認による検証配備、現地のシート・Drive・Work・停止と暗号化復元を確認する。[Dの操作・復旧とEの受入](aut-016.md#aut-016-dの資格試験版追加) · [基準CI #384](https://github.com/hitosh308/workbooks/actions/runs/49488906388) · [C2の統合PR #130](https://github.com/hitosh308/workbooks/pull/130)
- IMP-ADM-002-C（`feature/imp-adm-002-c`、基準main `3ee10ef0`）はA・B統合後の管理画面を実装。2 MiBのファイル／貼り付け、分類別Dry Run、OWNERの再認証付き確定、競合後の再Dry Run、既存の下書き・個別承認へ対応。基準mainの全回帰は17ジョブ成功（4分40秒）。関連PHPUnit 85件、Bの隔離MySQL 8件、S050・既存の表示情報一括登録を含む隔離MySQL・Chromium管理回帰（6分08秒）に成功。次回はPRの最新HEADの全回帰結果・実測時間とレビューを確認する。配備・実データ登録は別工程。[操作手順](imp-adm-002.md#cの管理画面での操作) · [基準CI #373](https://github.com/hitosh308/workbooks/actions/runs/49459827612)
- IMP-ADM-001-FIX01（`feature/imp-adm-001-fix01`、基準main `d7ce6b09`）：[IMP-ADM-001の統合PR #121](https://github.com/hitosh308/workbooks/pull/121) の試験版管理4タブから、既存の `panel=scope` を別タブで参照する。参照先では管理用4タブと編集操作を表示しない。隔離MySQL・Chromiumの管理回帰（PC幅・スマートフォン幅、6分42秒）と管理PHPUnit 24件に成功。次回は対象PRの最新HEADの全回帰結果・実測時間とレビューを確認する。配備は別承認。基準mainの [CI](https://github.com/hitosh308/workbooks/actions/runs/49436388594) は4分04秒で成功。
- IMP-VER-001-STEP3は `feature/imp-ver-001`、基準main `353abc5b`。既存の管理指定を通常の新規演習・復習に統一。旧版参照・履歴文脈と既存JSON APIを維持。実装後はPRのCIとPMレビューを確認する。配備は別承認。[設計・試験・リリース前確認](imp-ad-002-rev01.md#imp-ver-001-標準試験版による新規演習)
- AUT-011-ERR02-STEP7-C01-FIX01は `fix/aut-011-err02-step7-c01-fix01`。基準main `7691e461` は [PR #118](https://github.com/hitosh308/workbooks/pull/118) 統合後で [CI #346](https://github.com/hitosh308/workbooks/actions/runs/49219096946) 成功、検証配備済み（オーナー報告）。`queue-hold partial:inspect` で未定義ROOTとなる原因を独立CLIで再現し、完成ZIP・S050・独立レビューのSchema参照をクラスの配置基準へ修正。次回はドラフトPRと最新CIのPMレビュー後、別承認で検証配備とAUT-REQ-004全50問の比較範囲確認を再開する。46問の登録復旧は見送り。
- IMP-AD-009は `feature/imp-ad-009`。基準main `2e8c43ab` の [CI](https://github.com/hitosh308/workbooks/actions/runs/49093795169) は成功。S005・S006・S011・S014で、書籍・Udemyは広告販売先がなくても正規URLで公開できる。既存の検証環境では第19世代への移行・紹介／日程7件承認・教材9件下書き登録まで完了済み（オーナー報告）。次回は最新PR HEADのCIとレビューを確認し、別承認の配備後に既存9件を個別確認する。発売前教材の公開時期はOWNERが判断する。[設計・画面・隔離受入](imp-ad-002-rev01.md#16-imp-ad-009-教材公開と広告掲載条件の分離) · [登録手順](catalog-import.md) · [制作標準](catalog-production.md)
- AUT-015-REV01は基準main `ddfc69b3` の `feature/aut-015`・PR #108を継続。R01はQueueと設定取得の前後版を通して照合し、取得間の変更を拒否。R02はSHA名の固定原本を重複排除して依頼にSHA・取得版を保存し、既存暗号化保全に追加。旧インライン読取互換・品質・容量・登録・環境分離を維持。関連PHPUnit 214件（11.145秒）、隔離MySQL 78件（46.997秒）、CS 317ファイル・PHPStan成功。前HEAD CI #316成功（7分29秒）。実環境・Drive・cron・本番・main未操作。[列定義・移行・運用・試験](aut-015.md)。次回は最新CIとレビュー、別承認の現地切替・復元受入を確認する。
- DEV-021-DEPLOY-AUTO01-REV02はPR #107を継続し、世代別 `support-<snapshot_id>.zip` と旧 `in-queue-plan-support.zip` の保全漏れを修正。保存名・発行記録の対応とSHA重複排除を既存実MySQLランナーで確認済み（21.780秒）。前HEAD CI #313は成功（7分57秒）。DEV-021-DEPLOY-AUTO01-REV01はPR #107を継続。R01は旧Results＋V2、明示原本・SHA重複排除・秘密の別保管、R02は読取り専用SSH調査と既存ゲート／現地責任の分離、R03は部分再開失敗後の外部再停止・排出確認と確認不能の異常記録を追加。REV01はDrive 61件・4185 assertions、隔離archive 22.609秒、PHPStan・CS成功。旧Results実IDの明示と現地停止接続・実機受入は残る。実機未操作。DEV-021-DEPLOY-AUTO01は開始時main `6e5b522a` から最新main `385c3cc3`（AUT-013-FIX01統合後）へ追随し `feature/dev-021-deploy-auto01` で実装。検証専用の私有ランナーから対象SHAの既存deploy・archive backupを呼ぶ。共有ロック継承、main CI、停止・排出、AUT私有／Drive／Sheets原本の同世代暗号化保全、SQL照合、apply・status、再検証・一時平文削除、明示承認時のみ元状態へ復帰を実装。AUT-013-FIX01とは別。実機配備・cron変更・本番操作・mergeなし。[設置・通常操作・現地ジョブ接続条件](deployment.md#dev-021-deploy-auto01-検証の通常更新)
- AUTO01は既存の実MySQL archive受入20.516秒、HTTP回帰255.096秒（実配備結合17.803秒）、Drive PHPUnit 61件・3992 assertions、CSに成功。基準main CI #311は成功（7分47秒）。現地Work／cron／ワーカー／Web排出コマンドは未確認。私有のレビュー済み停止接続がない場合は書込み停止・AUT停止を保持してBLOCKED。旧方式の結果シートを取得できない構成も保全省略せず停止する。隔離試験の現地制御・CIはfixtureであり実機受入を示さない。次回はPRのCI・実測時間、オーナーレビュー、現地停止接続・実Drive・FreeBSD受入を確認する。
- AUT-013-FIX01（`fix/aut-013-fix01`、基準main `6e5b522a`）は `queue-tick --manual-issue` を追加。同日制限だけ除外し、active・ID再利用禁止・DB一回性・品質・停止・環境分離を維持。既存監査に手動指定を記録し、私有状態・DB・Drive形式は変更しない。初期化済み `staging-generation-02` の再初期化は不要。[手順・試験](aut-013.md) を参照。関連PHPUnit 211件、隔離MySQL 77件、PHPCS・PHPStan・構文・差分検査成功。実stagingへの配備・発行、定期有効化は未実施。
- AUT-013／REV01は [PR #105](https://github.com/hitosh308/workbooks/pull/105) でmain統合済み。基準mainの [CI #309](https://github.com/hitosh308/workbooks/actions/runs/48952401553) は成功。次回はFIX01の最新PR HEADのCI結果・実測時間とオーナーレビューを確認する。mainへのマージは未実施。切替時は旧SHA承認期間・公開保留・部分提出の未確認範囲も照合する。[実装・受入・例外](aut-013.md)
- AUT-010は2026年12月12日のオーナー提示結果で基本経路の実機受入完了。制作5問／合格3／保留2／不合格0、Work30分02秒、自動下書き3問、結果反映・移動確定・S051承認公開成功。公開13:08:38 JST、収録44〜46、採用レビュー35〜37。最終DB確認PASS、公開後演習はオーナー報告OK。個別演習操作ログ等は未取得。定期無人実行は未受入。[完了記録](aut-009.md#aut-010-受入完了記録2026年12月12日)
- 承認後の後続はAUT-014（50問量産の実機受入・性能測定）→AUT-011（新方式の定期自動実行受入）。30分・80%以上／40問以上・重大不備検出0（各候補への残存0は別の必須ゲート）・介入0・正常時SSH0はAUT-014で実測判定。並列能力と利用上限は未確認。50枠の採用計画は同受入の入力確定前にオーナーが確認。[実装・受入条件](aut-012.md#10-後続タスク受入条件) · [追加判断と未確認事項](aut-012.md#11-オーナー判断と設計上の未確認事項)
- AUT-010関連修正は基準mainに統合済み。Driveの同一内容version増加と採用値／新観測の分離、登録直前の主体検証を新方式も継承。各修正時点の試験記録は既存文書に保全する。[D-FIX01・REV01](aut-010-d-fix01.md) · [A-FIX02](aut-010-a-fix02.md) · [A-FIX01の証跡方式](aut-008.md#証跡方式の切替) · [C-FIX01のバックアップ](aut-010-c-fix01.md)
- AUT-009は旧方式の互換性・適用・保全・復元の基準。旧方式のAUT-010／011計画は履歴として保全し、新方式の実行手順には使用しない。新規発行・ルール・権限・切替の差分はAUT-012を優先する。[互換性・保全・受入記録](aut-009.md)
- AUT-008-REV01（PR #93）はWork・さくら間をDrive非同期へ変更。固定 `queue.json`、`support.zip`、`results.json` と実行要求・証跡の読戻しを使用する。独立観測の署名必須とWorkのSSH・生OAuthを廃止し、取得主体・原本・時系列の検証を維持。非空公式例題の比較形式を是正。基準HEAD `deff200` のCI #282は全13ジョブ成功（7分34秒）。基本経路はAUT-010で受入完了、定期実行は新方式のAUT-011へ。[REV01の受入と復旧](aut-008.md) · [基準CI #282](https://github.com/hitosh308/workbooks/actions/runs/48728905626)
- AUT-007-REV01（PR #92）は、CI #279の私有ZIP権限・候補ルール拒否文言と、同一バッチの最終改訂と重複照合の不一致を是正。AUT-008は保留・不合格を含めた `final_records` と重複のみの追記 `wip_recheck` を独立に確認する受信契約を引き継ぐ。当時のWork実測は未実施。基本経路の後日の結果はAUT-010完了記録を参照。[REV01の対応](aut-007.md#rev01-ciと同一バッチ内の最終改訂照合) · [PR #92](https://github.com/hitosh308/workbooks/pull/92)
- AUT-007-C02（`feature/aut-007`）は、固定SHAの制作スキル、Pythonの完成ZIP生成、`CNT122-PRE-1.0` と登録・公開の正式判定、受信証跡の照合、制作中・保留台帳を追加。当時の自動登録は隔離経路のみ。本番適用は別承認。AUT-008は信頼済み依頼・Drive受信・証跡保管と公式例題索引の接続、手動Workの基本経路はAUT-010で受入完了。量産と定期実行はAUT-014・011へ。[実装・受入・次工程](aut-007.md) · [PR一覧](https://github.com/hitosh308/workbooks/pulls?q=is%3Apr+head%3Afeature%2Faut-007)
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
- CI-002（PR #45）はmain統合済み。全回帰とランナー総時間は[CI #162の実測](../README.md#導入時の検証記録)を参照。CI-003は [PR #122](https://github.com/hitosh308/workbooks/pull/122) の `feature/ci-003` を継続。FIX01でUbuntu 24.04の `fonts-noto-cjk` を版・SHA-256ごとにキャッシュし、両経路で完全性と日本語フォントの認識を検証。14試験ランナーと全回帰・マージ・配備ゲートを維持。最新HEADのActionsでキャッシュ復元・フォント準備・全回帰を実測し、オーナーレビューに進む。[CI-003の基準と受入](../README.md#導入時の検証記録)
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
