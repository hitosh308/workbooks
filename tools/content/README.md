# コンテンツ制作CLI（CNT-104）

PHP 8.2以上、プロジェクトのComposer依存（Opis、CakePHP、CommonMark）、GD、Zipを使用する。CLIはローカルファイルを読み書きする。DB設定、管理者資格情報、AI APIキーは不要。実環境への登録・検証・承認はS050/S051で行う。

## まず架空標本で試す

リポジトリルートから実行する。出力ストアには制作元と別の新規ディレクトリを使う。ストアには正解・レビュー証跡も入るため、独立解答者には指定のファイルだけを渡す。

```sh
export PATH="/path/to/php/bin:$PATH"   # php が PATH にあれば不要
tool=bin/content-toolkit
examples=tools/content/examples
store=./tmp/content-releases
release=lamp-demo
"$tool" validate "$examples/exam-config.json" "$examples/production.json"
"$tool" build "$store" "$examples/exam-config.json" "$examples/production.json" zip
"$tool" report "$store" "$release" staging
"$tool" release-manifest "$store" "$release"
```

最後の引数を `json` にすると単体JSONを生成する。リリースごとに形式を固定する。同じストア・リリースID・入力バイト・形式なら確定済みファイルを再利用する。内容、設定、形式を変えた場合は新しいリリースIDを指定する。パッケージUUIDは初回に生成して台帳に保存する。別ストアでbuildし直すと別リリースになる。再配布・バックアップではストアを含めて確定版を保全する。

`examples/output/` にJSON、同内容のZIP、独立解答用JSON、未検証のレビュー形式標本、集計、台帳を収録した。全て架空の標本で、実登録・独立レビュー・公開の証明には使えない。台帳・集計は証跡を取り込む前の状態。レビュー標本の0点・固定日時は形式試験値。標本ZIPのUUIDは配布済みファイル固有で、手元で新規buildしたUUIDとは異なる。

## 入力とマッピング

1バッチを1資格・1試験版・1リリースとして扱う。資格別設定のひな形は `exam-config.template.json`。実行可能な入力一式は `examples/exam-config.json`、`examples/production.json`。入力の機械定義は `config.schema.json` と `production.schema.json` で、読み込み時に既存 `resources/content/import.schema.json` の `$defs` を結合する。

| 制作入力 | 登録・台帳 |
|---|---|
| 設定の資格・試験版・標準版・目標数 | 対象範囲と台帳。資格名や件数はCLIに埋め込まない |
| `syllabus[].id/kind` と各問題の `syllabus_ids` | 分母は重複のない公式項目ITEM・詳細語KEYWORD。各問題に明示した項目だけを分子に加える |
| `plan` | 任意の分野・主知識・難易度・制作形式別の期待件数。キー名はサンプルとschemaを参照。途中バッチの差は警告 |
| `release.release_id/batch_id/created_by/created_at` | 制作バッチ・リリース識別子、manifestの作成者・作成日時。スタンプの再採番はしない |
| `masters` | カテゴリ、資格（別名・カテゴリ）、試験版・分野（資料リンク）、分野と知識、知識項目、資料、媒体。項目は登録Schemaと同名。参照するマスタは既登録の場合も既知の値を記載する。親は先に定義する。変更・関連追加は該当行の明示的な `update:true` でのみ要求する |
| `question_code/version_no` | 制作ID。新規は版1とlocal_id、既存の新版は `update:{"code":"正式コード","change_type":"MINOR","change_reason":"理由"}` と次版。採点影響修正はSCORING。既登録の状態・直前版はS050で確認 |
| 資格、試験版、分野、主知識 | 問題へ `certification,knowledge`、収録へ `certification,exam,domains,question,version_no,sort_order` |
| `TRUE_FALSE/SINGLE/MULTIPLE` | 正誤式はSINGLEの2択に変換。選択肢コード・順序・本文・各解説を保持。正解集合からis_correctを導出。指定選択数の省略またはnullは登録時null |
| `references[].source_code/purpose/reference_location` | `sources[].code/purpose/reference_location`。問題にANSWERかEXPLANATIONを1件以上要求 |
| `production_metadata`、学習目標、派生元等 | 原本に保持。登録JSONへ転記しない。practice_onlyはCNT-124、画像を参照する問題はCNT-123を保留理由として記録。画像バイトはパッケージに入れない |
| 動画 | 既存のYouTube提供元・IDと権利情報、解説中の媒体参照を使用。実環境の有効設定・再生は後続確認 |
| 4種類のハッシュ | 登録比較はQuestionContent::registrationDigest、版予測は方式1の意味項目・媒体メタデータとImportPackage::digest、論理パッケージはImportPackage::read/readReview、実ファイルはSHA-256。正式コード予測もS050と突合するまで未確定 |

`validate` は構造・型、コード・版・選択肢・正解・参照、資料用途、Markdown、完全重複、正規化本文の一致候補、正解位置、配分、生成パッケージのSchema・件数・容量を確認する。媒体参照は許可済み参照として構文を検査し、画像付き問題は保留する。正解位置は全正解位置の過半数が1位置に集まったときの目視用警告。意味的重複、事実・権利、外部URLの実在、既存DBとの参照・重複・明示更新、実媒体、公開ゲートは未検証として返す。

## S050の実登録以降

ここからの例で `inputs/` は担当者が保管した実証跡のディレクトリ。日時はタイムゾーン付きISO 8601を使用する。各段階の標準出力はJSON。保存する場合は新しいパスにリダイレクトする。

```sh
"$tool" reconcile "$store" "$release" staging inputs/s050-evidence.json
"$tool" blind-export "$store" "$release" staging
"$tool" blind-record "$store" "$release" staging inputs/independent-answers.json
"$tool" review-build "$store" "$release" staging inputs/assessment.json inputs/approved-rules.json
"$tool" report "$store" "$release" staging
"$tool" publication-record "$store" "$release" staging inputs/publication-evidence.json
"$tool" release-manifest "$store" "$release"
```

- **reconcile** は環境名、registration_package_id、registered_at、receipt_reference、s050を受け取る。s050には確定結果のstatus=COMMITTED、package_id、package_hash、version_hashes（正式コード/版→ハッシュ）が必要。全問突合して `staging/receipt.json` を固定する。S050のWeb結果は版ハッシュを表示する。管理APIの簡略応答にはpackage_id・version_hashesが含まれず、登録完了の実日時も別証跡から転記する必要がある。不足時は保留。CLIは提出証跡の真正性を認証しない。
- **blind-export** は実登録に対応する問題だけを `staging/blind.json` に出力する。別コンテキストに渡すのはこのファイルだけ。本文等の自由記述が答えを示していないか制作側で確認する。
- **blind-record** の入力は環境名、registration_package_id、blind_sha256とanswers配列。各行はquestion_code、version_no、blind_answer_ids（選択肢コード配列）、blind_answered_at。全対象・版を照合し、正解開示前に `staging/answers.json` を固定する。sealed_atはローカルで固定した実時刻。登録・解答日時の置換や過去の解答の上書きは行わない。解答理由等を含む独立解答の原本は別途保全する。
- **review-build** は同じ環境の確定記録・固定解答を必要とする。評価入力のルートはenvironment、registration_package_id、rule_version、created_at、reviews。各行にはproduction_id、正式question_code、version_no、実content_hash、reviewed_at、model_name（不明ならnull）、suitability_evidence、ratings、critical_findings、checksを指定。登録・解答・固定・レビュー・原票作成の実時系列を照合する。一部の問題だけを評価することもできる。
- ratingsは `accuracy/sources/scope/clarity/choices/learning/difficulty` の7キー。それぞれ `{"coefficient":0.8,"reason":"実際の理由"}` の形。配点30/20/15/10/10/10/5、係数を整数の十分率で計算して合計後に切り捨てる。NG-01〜10はcritical_findingsの各キーでCLEAR／FOUND／NOT_CHECKED。未記載は未確認。checksはreview-1.0と同じcheck_code/result/findings/evidence、N/Aにはreasonが必要。
- 外部ルール設定はstatus、environment、certification、exam、version、required_checks、approval_referenceを持つ。別途承認を得た設定だけをAPPROVEDとして担当者が渡す。`examples/candidate-rules.json` の14候補は未承認。正式設定がない場合には最後の引数に `-` または候補設定を渡す。CNT-122待ちの評価記録は保存するが、対応する登録レビューは出力しない。SYSTEM_BODY_MATCHは予約済み。
- 評価履歴は `staging/assessments/連番/result.json`。対象、係数、理由、NG、未丸め総点、整数値、品質判定を保存する。判定可能な行は同ディレクトリの `review.json` にまとめて既存readReviewで最終検査する。FAILは失敗証跡として取り込める。WARNはS051で解消・受容するまで保留。NG未確認・必須欠落・未承認設定の行は登録用出力から除外する。同じ入力・ルール・固定解答の再実行は以前の同じ成果物を返す。
- **publication-record** は明示的な観測用オプション。environment、registration_package_id、observed_at、export（既存authoring-1の完全なスナップショット）が必要。同一資格・試験版・正式コード・版・ハッシュで、公開版かつACTIVE収録の件数を観測日時別に保存する。オーナー承認を推定しない。
- **report / release-manifest** は標準出力。制作済み、ローカル検査に通った件数、保留を除くパッケージ対象、独立レビュー合格、未着手／保留／不合格、スコア分布、分野等の件数を確認できる。網羅率は公式項目と詳細キーワードごとに、制作済み／検証済み（自動検査・独立レビューPASS）／公開観測済みを分離する。証跡のない登録・公開はnull。複数の評価記録のある問題は最新の記録を集計する。台帳には両環境の状態、配布ファイル名・ハッシュ、版予測と実登録結果が入る。

例の記号値は説明用である。次の形に実証跡を転記する。

```json
{
  "environment": "staging",
  "registration_package_id": "<S050のUUID>",
  "registered_at": "<登録完了の実日時>",
  "receipt_reference": "<保存した登録完了記録の参照>",
  "s050": {
    "status": "COMMITTED",
    "package_id": "<S050のUUID>",
    "package_hash": "<S050の論理ハッシュ>",
    "version_hashes": {"<正式コード>/1": "<S050の版ハッシュ>"}
  }
}
```

## 終了コード・再実行

| コード | 対応 |
|---|---|
| 0 | コマンド完了。検証警告、個別のHELD／WARN／FAILは出力を確認。評価記録の保存成功は品質合格を意味しない |
| 1 | 入力不適合、証跡不足、日時・ハッシュ不一致、確定済みリリース変更など。診断された入力を修正。すでに配布した内容の改訂には新release_idと、新版に必要な再レビューを用意する |
| 2 | 引数、I/O、権限、ディスク容量等の実行エラー。環境を修復して再実行。ストアは同一ローカルファイルシステムでflock、ハードリンク、renameが使える場所に置く |

ストアは担当者だけが書ける場所で管理する。CLIの排他と追記専用ファイルは競合・誤上書きを防ぐ。外部から編集された台帳や偽の承認証跡を認証する署名機能は持たない。

## STD-003・004への修正提案と後続タスク

- STD-003は制作IDと登録用local_id・正式コード・版を分け、指定選択数nullと正誤式2択を明記する。各問題の公式項目・詳細語との明示リンク、保留理由、解答固定時刻、環境別登録証跡を追加する。
- STD-002/003は7項目の未丸め得点・理由と、登録時の切り捨て整数を併記する。未知のNG・未検証・WARNを合格に算入しない。
- **CNT-121** までは検証と本番で登録結果・独立解答・レビュー原票を別々に管理する。同一コンテンツファイルを配布し、本番へのレビュー移送は保留。STD-004の順序を移送契約の確定後に更新する。
- **CNT-122** で対象資格・版・環境の承認済み必須集合とルール版を配付し、S051設定との一致を確認する。
- **CNT-123 / CNT-124** の実装・受入後に、画像参照問題と独自演習問題の出力保留を個別に見直す。

## テスト

```sh
python3 -B tools/content/tests/acceptance.py
vendor/bin/phpunit tests/TestCase/Content/ContentToolkitTest.php
```

AC01〜24は一時ディレクトリの架空2資格でCLIの実入口を検査する。通常テストは同梱標本を変更しない。PHPUnitから同じ検査を実行する。採点境界、環境間拒否、ID・ハッシュ不一致、固定解答、公開観測、再配布を含む。隔離テスト内のAPPROVED、S050、採点・公開観測は試験値である。
