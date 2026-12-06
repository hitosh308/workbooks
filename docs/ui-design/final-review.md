# UI-006 全画面レビュー（隔離環境）

対象は PR #57 統合後の main `7877242`。既存の Codex Cloud、PHP 8.4.28、ソケット専用 MySQL 8.4.13、Chromium 156 を使用した。[マージ後全回帰 #189](https://github.com/hitosh308/workbooks/actions/runs/47659476257) は4分18秒で成功。

## 棚卸しと検証結果

正式資料 Ver.0.2 の S001〜S062 のうち対象42件は、UI/API 設計 v0.4「画面定義」の42行に一致する。以下は `config/routes.php`、Controller の render・状態分岐、`templates/` 以下の実ファイルを照合した結果。表のパスは拡張子 `.php` を省略した。[正式画面一覧](https://docs.google.com/spreadsheets/d/1V9pnjayykBA4hInyUaiJ0HyhbX-2KPI2gGViSC1-u3U/edit#gid=102) · [画面定義](https://docs.google.com/spreadsheets/d/16y2RDFL7fRUDLiNG6UYxRx7FxJMzTAwN/edit) · [採用画像01〜04](https://drive.google.com/drive/folders/1wdloSZ4ih1hNtSMDNBzQhpjGCxwIkGjp)

| ID | SSRテンプレート | 今回確認した画面・状態と根拠 |
|---|---|---|
| S001 | Catalog/listing | 初回・再訪・中断・収録0件。検索から開始、再開へ（DEV-008） |
| S002・003・004 | Catalog/listing | 一覧、階層カテゴリ、キーワード検索・該当なし。GETとパンくず、資格詳細への遷移 |
| S005・006 | Catalog/detail | 資格／版の表示、分野、出題可能件数、旧版、教材、クイック・通常・実力テストへの入口。停止時の制限（DEV-008・020） |
| S007・018 | Operations/submission | 資格リクエスト／問題版指定の誤り報告、会員フォーム・受付後、ゲスト拒否、入力エラー・再送（DEV-019） |
| S008 | Practice/setup, shortage | 通常／復習設定、設定保存、0件、出題数の調整、長い分野名（DEV-008・012、GAP-004） |
| S009・010 | Practice/question, paused, conflict | 未回答→回答・自信度→判定・解説→次問、中断・再開・途中終了、二重回答・復帰、公開停止（DEV-007・008） |
| S011 | Practice/result | 完了・途中終了、0%／100%／未測定、再演習・集計と公開教材の条件（DEV-008・013・020） |
| S012 | Practice/mock_setup, shortage | 10／20／50問、出題不足・未提供の版（GAP-002） |
| S013 | Practice/mock_question, mock_retry, paused, conflict | 仮回答の保存・解除、前後移動、未保存抑止、提出確認、再送・競合（GAP-002）。隔離DBの既存障害機構で提出保存を失敗させ、SSRの「同じ操作を再送する」から結果へ復帰 |
| S014 | Practice/mock_result, question | 未回答を含む採点・分野別結果、提出後のみ問題別解説、未提出または停止、復習（GAP-002） |
| S015・016 | Practice/review | 未選択／選択後、復習3種、ブックマーク一覧・解除、0件・公開停止（DEV-008・012） |
| S017 | Practice/individual | 個別問題から1問開始、解説、停止後の閲覧制限（DEV-008）。公開直後の問題から会員報告も実行 |
| S019 | MemberAccess/index | ログイン、取消・失敗、初回同意・再同意・拒否。署名付きGoogleフィクスチャ（DEV-009） |
| S020 | HistoryMigrations/index, completed | 件数・期限、同意／スキップ、競合・再送、完了と履歴反映（GAP-001） |
| S021 | Practice/mypage | ゲストの空・進捗・中断・期限、会員の学習状況・履歴への導線（DEV-013） |
| S022 | Practice/statistics | 試験版別の6指標、分野ごとの未測定・0%・100%、多重所属・停止・長文（GAP-004） |
| S023 | Practice/history, history_detail | 空・絞り込み・ページ移動、詳細、当時の判定・版、本人以外の制限（DEV-013、GAP-004） |
| S029 | MemberAccess/settings | 会員設定、解析同意・拒否・撤回、別端末とログアウト（DEV-014・020） |
| S030 | MemberAccess/withdrawal, withdrawal_result | 閉鎖時の表示・復帰、隔離署名フィクスチャによる本人再認証。完了・復元は隔離試験用ゲートのみ |
| S038・039 | Information/show | サイトについて／FAQを個別にGET。見出し、共通フッター、狭幅 |
| S040 | Information/show | 問い合わせ閉鎖時の表示と受付制御（DEV-020） |
| S041・042・043 | Information/show | 規約／プライバシー／広告を個別にGET。規約の版、同意、外部送信条件はDEV-009・020 |
| S044 | Error/error400, error500, layout/error | 403・404・500・503のプレビューで実ステータスと表示を確認。業務画面では失効・権限不足と戻り先も確認 |
| S045 | AdminOperations/dashboard | 認証後の集計、直近登録・リクエスト、PCサイドバー・モバイル開閉・現在位置 |
| S046・047・049 | AdminContent/index, detail | 資格／試験版／問題の一覧・詳細、教材、フォーム展開、下書き変更・停止（DEV-016・020） |
| S050・051 | AdminImports/index、element/publication | 履歴、JSON/ZIP、Dry Run、無効・警告、差分・登録結果、独立レビュー、基準未設定、保留・承認セット・公開／停止（DEV-017・018） |
| S053・055 | AdminOperations/index, detail | 報告／会員一覧・詳細、空、検索、再認証付き対応とセッション失効（DEV-019） |
| S061 | AdminAuth/login, rejected | 未認証、初回変更、失効、拒否。業務ナビなし（DEV-015） |
| S062 | AdminAuth/accounts, issued | 本人パスワード変更、OWNER用の登録・再発行・無効化。ADMINからの拒否。発行時は横幅とナビ非表示を確認し撮影対象から除外 |

MVP対象外の20件は S024〜028、S031〜037、S048、S052、S054、S056〜060。S054の集計はS045、教材の管理はS047に含まれる。別画面の実装やメニューを追加する根拠にはしていない。

論理IDの外では `Pages/home`（`/pages/home`）、非表示の同意制御用 `AnalyticsConsent/frame`（DEV-020）、開発用UI・問題プレビューを区別した。`Catalog/seo` は共通の出力断片。PoCのセッション・移行・Google画面は試験専用で、製品の画面数に含めていない。

## 修正と横断シナリオ

- 管理ダッシュボード、運営一覧・詳細、コンテンツ系で異なっていたナビを、業務画面が呼ぶ既存elementの9項目に統一。PCとモバイル、ダッシュボードのショートカットが同じ定義を使う。S062はADMINも本人パスワード変更で利用する。管理者一覧と他者の資格情報操作はOWNER条件を維持。認証前・初回変更・拒否・一時発行は既存のレイアウト分岐を維持。DEV-015に両ロール×9画面のリンク順、現在地と制限画面の回帰を追加した。
- GAP-004の長い分野名で、演習設定が320pxで21px、640px・文字200%で90px横にはみ出した。分野ラベル内で改行し、チェックボックスの縮小を防止。GAP-004の既存フィクスチャで折り返しを再検証する。
- ゲストは初回トップから検索、資格詳細、設定、回答・解説、次問、結果、復習、マイページへ遷移。中断から再開・完了と、署名した開始POSTを確認。BUG-002の隔離環境での確認に限る。
- 実力テストは仮回答保存、問題移動、提出確認、一括採点の既存試験に加え、同一ゲストの結果から問題別解説と復習画面を表示した。
- 同一ブラウザーでゲスト回答を作成し、隔離Googleログイン→初回同意→履歴移行→会員で演習→履歴詳細→資格・版別学習状況→会員設定を通過した。
- 管理では隔離の既存許可ルールを使用。資格・版確認、Dry Run、登録、独立レビュー取込、警告処理、品質確認、承認、公開を通し、その**同じ公開済み問題版**を会員画面で開いて誤り報告し、管理画面で対応中に更新。DBの対象版と状態を照合した。

## 表示・操作の確認方法

Chromiumで実SSRの画面遷移後、同一DOMの幅を320・375・390・768・1024・1440 CSS pxに切替え、ルート要素のscrollWidthとinnerWidthを比較した。文字200%はルート文字サイズを2倍にして再計測した（基本640px）。資格・試験版・問題・会員管理の展開フォーム、狭い一覧表、初回発行、カタログ0件等は各指定幅で100%・200%を確認。実力テスト提出確認と保存失敗、誤り報告入力エラー、一括登録の検証・確定結果も各指定幅で100%・200%を計測した。認証Cookie、フォームの秘密値、発行情報を証跡に保存しない。これは幅・折返しの計測であり、全状態の全要素間の重なりを判定するものではない。

採用画像01〜04と主要画面の画像を照合。通常画面は白いブランドヘッダーと淡い背景、演習は非リンクロゴと問題中心の白地、管理は白い作業領域と現在位置を表示する。管理表はフォーカス可能な領域内で横移動する。ChromeでのPNG/WebPデコード、64pxファビコン、ローカルBootstrap・ui.css・ui.jsを確認。トップ・カタログ・共通情報・エラーで資産失敗、予期しない外部リクエスト、スクリプトエラーを監視した。DEV-007では外部動画を選んだ時のリクエストを遮断して検証した。

DEV-005のプレビューで下部ナビと最終操作、スキップリンク、ダイアログのEscapeとフォーカス復帰、フォームのラベル・エラーを確認。DEV-007ではTab・Enter・Spaceによる回答、長いコードの局所スクロール、Markdown表、画像の代替、MathMLを確認。実管理メニューでSpace開閉、Tab・Shift+Tabによる往復、Enter閉鎖を確認。デザイン変数の白地に対する本文12.48:1、操作色5.67:1、入力枠3.94:1、主要部品の最小高さ2.75remを照合。正誤・公開・停止には文字ラベルがある。全配色・支援技術の網羅評価、第三者認証は未実施。

## UI-001〜005の受入条件

各PRの受入表を条件単位で照合した。以前の目視・変更前後差分の証拠は当時の記録を参照し、今回の実行結果と区別する。

| PR・条件 | 以前の確認内容 | UI-006で再確認した範囲 |
|---|---|---|
| [UI-001 #53](https://github.com/hitosh308/workbooks/pull/53) AC01〜10 | ロゴ・変数・共通部品・3レイアウト・保護仕様 | ブランド資産、エラーを含むレイアウト、Dev005、View／Controller |
| [UI-002 #54](https://github.com/hitosh308/workbooks/pull/54) AC01〜14 | 検索・カテゴリ、公開資格・版、学習導線、SEO・教材 | トップ→演習、空カタログ・検索0件、版別入口、DEV-020。旧PNGとのピクセル比較は再実行せず |
| [UI-003 #55](https://github.com/hitosh308/workbooks/pull/55) AC01〜18 | 演習の設定・回答・保存・提出前の公開制限・復帰 | 通常／実力テスト、保存競合、Dev007の長文・数式・画像、長い分野名の新規回帰 |
| [UI-004 #56](https://github.com/hitosh308/workbooks/pull/56) AC01〜20 | 結果・復習・履歴・統計、0件・未測定・公開停止 | DEV-012・013、GAP-002・004。円グラフの本番CSPは継続 |
| [UI-005 #57](https://github.com/hitosh308/workbooks/pull/57) AC01〜22 | 会員・共通・管理、処理の分離と閉鎖条件 | DEV-009・014〜020、隔離退会。AC09の画面ごとのメニュー不統一を今回修正 |

## UI-006受入判定

| 条件 | 隔離環境での判定 | 根拠 |
|---|---|---|
| AC01 | PASS | 正式画面一覧・UI/API設計・ルート・表示分岐・物理テンプレートの対応を上表に記録 |
| AC02 | PASS（確認範囲） | 採用4画像、ロゴとファビコン、ヘッダー・フッター、見出し、フォームと操作の序列、空・正誤・公開状態を確認 |
| AC03 | PASS | OWNER／ADMINで9項目、両ナビの順序・URLと現在地。制限画面では非表示 |
| AC04 | PASS | DEV-008でゲスト検索から回答・結果・復習・マイページ |
| AC05 | PASS | GAP-002と問題別解説・復習への画面遷移 |
| AC06 | PASS | DEV-008・012・013で中断、再開、完了、公開停止時の除外 |
| AC07 | PASS | 隔離Google署名・同意・履歴移行、同一会員の演習と履歴詳細・統計・設定 |
| AC08 | PASS | 同一公開版の登録→レビュー→公開→会員からの報告→管理対応。公開ゲートは試験用 |
| AC09 | PASS | DEV-015の会員とのCookie分離、OWNER専用操作のADMIN拒否、初回変更・失効・再認証 |
| AC10 | PASS（計測範囲） | 指定6幅の実SSR。長い分野名による横スクロール解消後に再計測。主要画面は下記画像でも確認 |
| AC11 | PASS（計測範囲） | 文字200%、長文、Markdown表・長いコード・画像・MathML。管理フォーム展開、表の局所スクロール |
| AC12 | PASS（既存方針の確認範囲） | キーボード、スキップリンク、フォーカス復帰、状態ラベル、入力エラー、主要色と操作領域。全要素の全状態を個別測定していない |
| AC13 | PASS（隔離） | 主要画面の静的資産をHTTP・画像デコード・ブラウザーで確認。DEV-020で解析同意境界 |
| AC14 | PASS（既存隔離試験の範囲） | 不足・0件、未測定、停止、回答失敗・競合、失効・拒否、登録エラー・警告、品質・閉鎖ゲート、安全なエラー応答 |
| AC15 | PASS | 退会、問い合わせ、解析送信、品質ルール未設定を既存ゲートで検証 |
| AC16 | PASS | 実装差分はテンプレートとCSS。Controller、Service、routes、設定、API、DB、依存関係とCI定義は差分なし |
| AC17 | ローカルPASS・全回帰は下記CI参照 | 下記の実行記録。最新HEADの全回帰の最終結果と実行URLはPR本文に追記する |
| AC18 | PASS | 以下に実配備・実機・未計測の範囲と再開先を記載 |

## 最終画像

隔離フィクスチャで撮影したビューポート画像。日付・件数・資格名は各撮影時にSSRが返した値。

| 画面 | スマートフォン幅 | PC幅 |
|---|---|---|
| トップ | [390px](final-review/home-390.png) | [1440px](final-review/home-1440.png) |
| 資格詳細 | [390px](final-review/certification-390.png) | [1440px](final-review/certification-1440.png) |
| 演習設定 | [390px](final-review/setup-390.png) | [1440px](final-review/setup-1440.png) |
| 問題演習 | [390px](final-review/practice-390.png) | [1440px](final-review/practice-1440.png) |
| 演習結果 | [390px](final-review/result-390.png) | [1440px](final-review/result-1440.png) |
| 実力テスト設定 | [390px](final-review/mock-setup-390.png) | [1440px](final-review/mock-setup-1440.png) |
| 実力テスト結果 | [390px](final-review/mock-result-390.png) | [1440px](final-review/mock-result-1440.png) |
| 復習 | [390px](final-review/review-390.png) | [1440px](final-review/review-1440.png) |
| マイページ | [390px](final-review/mypage-390.png) | [1440px](final-review/mypage-1440.png) |
| 会員ログイン | [390px](final-review/login-390.png) | [1440px](final-review/login-1440.png) |
| 管理ダッシュボード | [390px](final-review/admin-390.png) | [1440px](final-review/admin-1440.png) |

## 試験・計測・残件

- PHPUnit View・Controllerは63テスト、563 assertions、2.627秒。Dev005は5画面×6幅、640pxで文字200%、キーボード操作。Dev007はChromiumの問題表示・採点・セッション分離・メディア。動画の確認には開発プレビュー専用の既存設定を使用。初回は動画用フラグ不足でタイムアウトし、正しい設定で成功した。
- Dev008ランナーは毎回専用MySQLで実施。DEV009_AUTH内の署名認証・移行が終了した後、別の表示計測とゲストSessionディレクトリを共有していたため、後続のゲスト試験がファイル数検査で停止（183秒）。表示計測と分離し、後続のDEV-008を単独で再実行して成功（125秒）。失敗した回全体はPASSに含めない。
- DEV014_SETTINGS（DEV-014〜020）は236秒、GAP002_MOCKは84秒、DEV013_MYPAGEは28秒、DEV012_REVIEWは22秒、GAP004_STATISTICSは41秒。CSSと回帰チェック追加後のGAP004は38秒。実力テストの幅計測を追加したGAP002は51秒。GAP011_FINALIZEの隔離退会・復旧試験は96秒。これらはランナー準備と終了処理を含む実測で、一部並行したため合算は作業時間を表さない。
- [PRブランチの全回帰](https://github.com/hitosh308/workbooks/actions/workflows/ci.yml?query=branch%3Afeature%2Fui-006-final-review)をマージ判定に使う。UI-001〜005のmain全回帰は4分1秒〜4分41秒で、DEV5件ごとの見直し基準10分以内。会員・管理・復習ランナー間でDB準備とChromium起動は重複するが、隔離データの分離が必要。今後は経過時間と並列ジョブ合計時間を別々に見直す。CI定義の変更なし。
- 使用モデルはCodex（GPT-6）。推論レベルの設定値、トークン・クレジット消費は取得不可。公開済み環境の `bin/codex-dev check` は8.683秒。作業開始からローカルの自己レビューまで約16分（14:16〜14:32 UTC、分単位、CI待ちを含まない）。今回のPushは成果物をまとめて1回とし、実績はPR・作業報告に記録する。
- **DEV-021** で実配備の静的資産・CSPと配備設定、インフラ・監視・定期処理、退会・復元の配備ゲートを扱う。`templates/element/practice/result_summary.php` は測定済み正答率をインラインstyleの `--score` に渡し、CSSのconic-gradientが参照する。割合は文字でも表示する。本番ポリシーでstyle属性が許可されるかは未検証。
- **DEV-022** で実機Safari等、実Google、BUG-001（配備時画像・CSS）とBUG-002（配備時開始HTTP 400）、本番CSP下の描画、配備上の退会・復元を検証する。未実施は本番HTTP・実データ・外部サービス・全実機・支援技術での試験。法務・品質基準の承認、初期コンテンツ登録、本番公開は継続課題。

**隔離環境の完了条件**　上記ローカル回帰は成功。今回のPRの最新HEADで全回帰が成功した時点で、確認範囲のUI改善工程を完了と判定する。Push後の実行番号・確定結果はPR本文を正本とする。配備環境・実機・外部接続は未判定。画面状態と端末、入力方式、任意データ長の全組合せの目視は未実施。
