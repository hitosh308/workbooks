# コンテンツ制作CLI（CNT-104）

PHP 8.2以上、プロジェクトのComposer依存（Opis、CakePHP、CommonMark）、GD、Zipを使用する。CLIはローカルファイルを読み書きする。DB設定、管理者資格情報、AI APIキーは不要。実環境への登録・検証・承認はS050/S051で行う。

AUT-004の登録前完成ZIPは `php bin/content-toolkit verify-completion ZIP ENVIRONMENT CERTIFICATION EXAM [SUPPORT_ZIP]` で検証できる。候補ルールの整合検証結果とS050互換のパッケージハッシュを返す。[契約・架空標本・検証方法](../../docs/aut-004.md)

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

`examples/output/` にJSON、同内容のZIP、独立配布・返却JSON、未検証のレビュー形式標本、集計、台帳を収録した。全て架空の標本で、実登録・独立レビュー・公開の証明には使えない。台帳・集計は証跡を取り込む前の状態。レビュー標本の0点・固定日時は形式試験値。標本ZIPのUUIDは配布済みファイル固有で、手元で新規buildしたUUIDとは異なる。

## 入力とマッピング

1バッチを1資格・1試験版・1リリースとして扱う。対象外の資格・試験版・分野は新規行も更新行も拒否する。同じ正式問題コードの複数版は別バッチに分ける。共有カテゴリ・知識・資料の明示更新と既存S050の参照済み資料・媒体の更新制約は引き続き適用する。資格別設定のひな形は `exam-config.template.json`。実行可能な入力一式は `examples/exam-config.json`、`examples/production.json`。入力の機械定義は `config.schema.json` と `production.schema.json` で、読み込み時に既存 `resources/content/import.schema.json` の `$defs` を結合する。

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

- **reconcile** は環境名、registration_package_id、registered_at、receipt_reference、s050を受け取る。s050には確定結果のstatus=COMMITTED、package_id、package_hash、version_hashes（正式コード/版→ハッシュ）が必要。全件を突合して `staging/registration/receipt.json` と対応するダイジェストを確定する。S050のWeb結果と、別に保存した登録完了の実日時を使用する。管理APIの簡略応答で不足する項目は元の記録を確認する。CLIは提出証跡の一致を照合する。真正性の確認は担当者が行う。
- **blind-export** は `staging/distribution/blind.json` を確定する。配布仕様は `blind-2.0`。解答者に渡すのはこのファイルと解答手順だけとする。ランダムな `distribution_id` と、提示順で決める `question_id`（Q001等）、`choice_id`（C01等）を使用する。問題種別・本文・選択肢本文と、明示指定がある場合の選択数を含む。指定のない選択数は `null`。元コード、版・ハッシュ、対応表、正解・解説は制作側だけに保管する。本文や選択肢本文に答えを示すヒントがないか配布前に確認する。
- **blind-record** の入力仕様は `blind-answer-2.0`。環境・登録パッケージUUIDは担当者が付け、配布IDとSHA-256は実際に解答者へ渡したファイルの値を用いる。解答者から受領した問題ID・中立選択肢ID・実解答日時を全件提出し、正解開示前に固定する。標準出力の `answer_digest` と `distribution_id` を次の評価原票に転記する。解答理由等の受領原本も別途保全する。非公開マッピングの `issued_at` は初回配布の確定日時。登録完了 ≤ 初回配布確定 ≤ 解答 ≤ 解答固定 ≤ レビュー実施をUTCの時点で照合する。再配布では初回配布日時とファイルを維持する。
- **review-build** の入力は `environment`、`registration_package_id`、`distribution_id`、`answer_digest`、`rule_version`、`created_at`、`reviews`。各行にはproduction_id、正式question_code、version_no、実content_hash、reviewed_at、model_name（不明ならnull）、suitability_evidence、ratings、critical_findings、checksを指定する。登録・解答・固定・レビュー・原票作成の時系列を照合する。固定後の中立選択肢IDを元コードへ戻して採点し、登録用 `review-1.0` に元コードを出す。一部の問題だけの評価も可能。
- ratingsは `accuracy/sources/scope/clarity/choices/learning/difficulty` の7キー。それぞれ `{"coefficient":0.8,"reason":"実際の理由"}` の形。配点30/20/15/10/10/10/5、係数を整数の十分率で計算して合計後に切り捨てる。NG-01〜10はcritical_findingsの各キーでCLEAR／FOUND／NOT_CHECKED。未記載は未確認。checksはreview-1.0と同じcheck_code/result/findings/evidence、N/Aにはreasonが必要。
- 外部ルール設定はstatus、environment、certification、exam、version、required_checks、approval_referenceを持つ。GENAI-PASSPORT／2027-02の正式版は `CNT122-1.0`。実行環境に合う `rules/CNT122-1.0/approved-rules.staging.json` または `approved-rules.production.json` を渡す。正式版の出力には環境を含める。承認済み設定がない対象は最後の引数に `-` を渡すと評価記録だけを保全する。`examples/candidate-rules.json` は候補記録。SYSTEM_BODY_MATCHは予約済み。 [正式設定・運用](../../docs/cnt-122.md)
- 評価履歴は `staging/assessments/連番/result.json`。対象、係数、理由、NG、未丸め総点、整数値、品質判定を保存する。判定可能な行は同ディレクトリの `review.json` にまとめて既存readReviewで最終検査する。FAILは失敗証跡として取り込める。WARNはS051で解消・受容するまで保留。NG未確認・必須欠落・未承認設定の行は登録用出力から除外する。評価履歴は保持し、台帳・点数・検証済み網羅率は `reviewed_at` のUTC時点で最新の行を採用する。後着の旧評価は履歴に記録し、新しい登録用ファイルには含めない。同じ時点・同じ内容は再登録せず、相反する内容は競合として拒否する。最新のHELD・WARN・FAILは古いPASSより優先する。同一入力の再実行では元の評価とファイルを保全し、現在の登録可否を再計算する。
- **publication-record** は明示的な観測用オプション。environment、registration_package_id、observed_at、export（既存authoring-1の完全なスナップショット）が必要。同一資格・試験版・正式コード・版・ハッシュで、公開版かつACTIVE収録の件数を観測日時別に保存する。オーナー承認を推定しない。
- **report / release-manifest** は標準出力。制作済み、ローカル検査に通った件数、保留を除くパッケージ対象、独立レビュー合格、未着手／保留／不合格、スコア分布、分野等の件数を確認できる。網羅率は公式項目と詳細キーワードごとに、制作済み／検証済み（自動検査・独立レビューPASS）／公開観測済みを分離する。未実施の登録・公開は `null`。前提証跡の欠損や不一致はエラーを返す。台帳には両環境の状態、配布ファイル名・ハッシュ、版予測と実登録結果が入る。
- 集計の `produced`、`registered`、`published` は対象の論理問題数。対応する `*_versions` は対象の版数。1バッチで同一問題は1版なので値は一致する。制作数は `new_questions` と `revised_questions` に分ける。別リリースの件数を合算する際は正式コードで重複を除く。公開観測は当該リリースの正式コード・版・ハッシュに限定する。

### S051へ取り込むファイル

1. 取込み直前に対象環境の `report` または `release-manifest` を取り直し、`review_files` に対象ファイルがあることを確認する。ファイルの全行がその時点の最新評価である場合に掲載する。FAIL・WARNのファイルは現在の失敗証跡・警告として扱い、公開合格の根拠には使わない。
2. ストア内または実際に持ち出すファイルのSHA-256を算出し、台帳に表示された `sha256` と一致することを確認する。すでに持ち出した古いコピーはCLIから失効できないため、取込みの都度照合する。
3. 旧原票の再実行は `historical` で識別する。複数問題入りファイルの1行でも後続評価で置き換わった場合、応答の `registration_eligible` はfalse、`file` はnullとなり、元ファイルは `historical_file` と台帳の `historical_review_files` に残る。
4. 複数問題入りの旧ファイルから現在有効な評価だけを取り出す場合は、対象行を選んだ評価原票に `reissue_current: true` を付けて `review-build` を実行する。元の `reviewed_at`、評価内容、ルール、固定解答を保つ。既存の最新評価に一致し保留でない行だけを受理し、新しいファイルUUIDを発行する。再生成した成果物も手順1・2で照合する。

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

独立解答の形式は架空標本を参照。実際の運用では解答者から受領した日時とIDを使用する。[返却JSON標本](examples/output/independent-answers.json)

## 入力容量

通常ファイルを開いた直後にサイズを検査し、読込み量にも上限を設ける。JSONは深さ64まで。

| 種別 | 上限 | 根拠 |
|---|---:|---|
| 資格別設定・品質ルール | 1 MiB | シラバス、件数計画、必須項目のための設定枠 |
| 制作原本 | 8 MiB | 登録対象のほか、保留問題・制作メタデータを含む |
| 登録証跡・独立解答 | 2 MiB | 1バッチの対象版・解答の一覧を収容 |
| 評価原票 | 4 MiB | 登録用レビューのほか、7項目の理由・NG判定を含む |
| 公開観測入力 | 32 MiB | authoring-1の資格横断スナップショットを受け取る |
| 内部台帳・評価履歴の1記録 | 16 MiB | 原票と集計根拠を保持 |

登録パッケージの既存制約（格納JSON 2 MiB、パッケージ8 MiB、全セクション合計1,000件）と `review-1.0` の2 MiB・500件上限も適用する。

## 終了コード・再実行

| コード | 対応 |
|---|---|
| 0 | コマンド完了。検証警告、個別のHELD／WARN／FAILは出力を確認。評価記録の保存成功は品質合格を意味しない |
| 1 | 入力不適合、証跡不足、日時・ハッシュ不一致、確定済みリリース変更など。診断された入力を修正。すでに配布した内容の改訂には新release_idと、新版に必要な再レビューを用意する |
| 2 | 引数、I/O、権限、ディスク容量等の実行エラー。環境を修復して再実行。ストアは同一ローカルファイルシステムでflock、ハードリンク、renameが使える場所に置く |

ストアは担当者だけが書ける専用ディレクトリに置く。CLIは管理パスの祖先・ファイルのシンボリックリンクを拒否し、ストアの実体パスを確認する。各成果物はストア内の排他制御下で、同一ファイルシステム上の一時ディレクトリから確定する。強制終了で残った `.tmp-*` は確定履歴に含めない。

## 証跡台帳とバックアップ

各リリース直下の `evidence-staging.json` と `evidence-production.json` は、リリースID・環境・登録パッケージUUIDに結び付く。`evidence-2.0` の `stages` には登録・配布・解答固定の各1回の確定を、`records` には評価・公開観測の各回の連番・種別・記録ID・ダイジェスト・準備済みバンドルIDを記録する。新規リリースでは両方とも空で始まる。

| 工程 | 前提と確定記録 | 欠損・中断・再実行 |
|---|---|---|
| リリース | 検証済み制作入力から登録パッケージ、`release.json` とダイジェスト、両環境の初期台帳を一括配置する | 配置前の中断はbuildで再試行。確定後の配布ファイル欠損・改変は停止。同じ入力・形式の再実行は同じUUID・バイト列を返す |
| 環境別登録 | リリースとS050全件の照合後、`registration/receipt.json` とダイジェストを配置し、環境別台帳の `stages.receipt` を確定する | 同じ登録証跡は再利用する。次工程がなくても、台帳と登録ディレクトリの片方だけなら停止する |
| 独立配布 | 登録証跡を前提に `distribution/blind.json` を確定パスへ配置する。配置成功後の実時計で `issued_at` を採取し、非公開のmapping・ダイジェストと `stages.mapping` を保全してから成功を返す | 再配布は同じID・ファイル・初回日時を返す。配置後から台帳確定前までの中断は停止。配布はCLIの正常終了後に行う |
| 独立解答固定 | 確定した配布とUTC時刻を照合し、`independent/answers.json` とダイジェストを配置する。`stages.answers` は配布ID、登録証跡ダイジェスト、固定UUID、正規化原票のダイジェスト、固定日時、両ファイル名とSHA-256を保持する | 初回評価前でもディレクトリ全体の欠落を検知する。同じ解答の再提出は最初の固定結果を返す。台帳確定前の中断は停止 |
| レビュー評価 | 登録・配布・固定解答と対象版を照合し、原票、ダイジェスト、該当する登録用JSONを準備。台帳更新後に確定名へ配置する | 中断後は原票と台帳のダイジェスト、および原票が指定したレビューJSONの有無とSHA-256を照合してから配置する。不一致なら準備データを保持して停止。再提出では現在の登録可否を再計算する |
| 公開観測 | 登録証跡と照合した観測記録・ダイジェストを準備し、台帳更新後に確定名へ配置する | 評価と同様に回復し、記録欠損は停止。同じ時点・同じ内容は再利用する。最新の観測は観測日時で決まる |

登録・配布・固定の書込みと台帳の原子的な置換は、同じストアロックの下で行う。処理が台帳置換後に終了した場合は同じ入力で再試行できる。台帳と確定ディレクトリの片方だけが残った場合は、残ったストアを診断用に保全し、別ディレクトリに完全なバックアップを復元して以下の手順で照合する。配布時刻・過去の解答固定をファイルの更新時刻から復元しない。完全なバックアップがない場合は、登録済み版の個別引継ぎに進む。

1. 書込みのない時点でストア全体をコピーする。リリース直下に移動し、`sha256sum evidence-staging.json evidence-production.json > /path/outside-backup/cnt104-evidence.sha256` で台帳ハッシュをバックアップ本体とは別に保全する。複数リリースでは照合ファイル名もリリースごとに分ける。
2. 復元先のリリース直下で `sha256sum -c /path/outside-backup/cnt104-evidence.sha256` を実行する。続けて `release-manifest` を実行し、配布ファイルと両環境の証跡チェーンを照合する。どちらかに不一致がある場合は欠損を補った完全なバックアップで再実施する。
3. 固定解答の `independent/answers.sha256` は原票とは別ファイルで、環境・登録証跡・配布ID・対象版・配布SHA-256・初回配布時刻・解答・固定日時を含む正規化記録を照合する。専用ストアの書込権限と別保管記録の管理は担当者が行う。

ストア全体と証跡台帳が同じ過去の正常状態に戻った場合の検出には、外部に保全した台帳ハッシュが必要。原票と保全値の双方を変更できる権限者に対する真正性は、CLIの照合範囲に含まれない。復元中はCLIを並行実行しない。

台帳は `ledger_version: 4`。v3以前の台帳と、現行環境に混在する旧配置の `receipt.json`・`blind.json`・`answers.json`・旧公開観測JSONを検出して停止する。独立解答の旧入力形式は `blind-answer-2.0` の検査で拒否し、以前の配布を参照する解答は配布IDとSHA-256の照合で拒否する。旧ストア、登録・配布済みファイル、実証跡はそのまま保全する。v3には配置後の初回確定日時と工程台帳がないため自動変換しない。未登録バッチは新しいリリースIDで再生成できる。登録済み版は再採番や旧解答の転用を避け、担当者が実登録記録・正式コード・版・ハッシュを突合して個別に引き継ぐ。Web取込のSchema 1.0とreview-1.0は同じ。

## STD-003・004への修正提案と後続タスク

- STD-003は制作ID・local_id・正式コード・版・中立IDを分け、指定選択数nullと正誤式2択、1バッチ1資格・1試験版・1問題1版、公式項目・詳細語とのリンク、保留理由、環境別の工程台帳と構成ファイルの識別値、問題数と版数を明記する。
- STD-004は実登録→環境別配布→独立解答固定→正解開示→評価→S051・公開観測の順序、配置後の実時刻の保全、固定UUID・ダイジェストの台帳照合、復元後の6工程の確認、最新評価のUTC時点・同時刻競合、台帳ハッシュの別保全、登録直前の現行ファイル・SHA照合を定める。
- PRM-000〜006のうち該当する工程に、制作マスタのスコープ検査、配布専用JSONと中立ID、配布確定前の日時の拒否、固定UUID・ダイジェストの受渡し、台帳と工程ディレクトリの片側欠損時の停止、正式ルール不在時の保留、版別の履歴と登録可否を反映する。個別プロンプトへの割当は正式原本を確認して決める。
- STD-002/003は7項目の未丸め得点・理由と、登録時の切り捨て整数を併記する。未知のNG・未検証・WARNを合格に算入しない。
- **CNT-121** までは検証と本番で登録結果・独立解答・レビュー原票を別々に管理する。同一コンテンツファイルを配布し、本番へのレビュー移送は保留。STD-004の順序を移送契約の確定後に更新する。
- **CNT-122** で対象資格・版・環境の承認済み必須集合とルール版を配付し、S051設定との一致を確認する。
- **CNT-123 / CNT-124** の実装・受入後に、画像参照問題と独自演習問題の出力保留を個別に見直す。

## テスト

```sh
python3 -B tools/content/tests/acceptance.py
python3 -B tools/content/tests/fix_acceptance.py
python3 -B tools/content/tests/fix02_acceptance.py
python3 -B tools/content/tests/fix03_acceptance.py
vendor/bin/phpunit tests/TestCase/Content/ContentToolkitTest.php
```

AC01〜24は一時ディレクトリの架空2資格でCLIの実入口を検査する。通常テストは同梱標本を変更しない。PHPUnitから同じ検査を実行する。採点境界、環境間拒否、ID・ハッシュ不一致、固定解答、公開観測、再配布を含む。隔離テスト内のAPPROVED、S050、採点・公開観測は試験値である。

FX-AC01〜15は独立解答の匿名化・改変や混入の検知、時系列、集計、パス・容量・静的検査と再実行を確認する。FX2-AC01〜11は証跡台帳の欠損・混入、旧レビューの登録可否、配布日時、新旧混在、不正な祖先、確定途中の再開を確認する。FX3-AC01〜07は工程ディレクトリ全体の欠損、実際の配置前後の時刻、台帳更新前後の異常終了、準備ファイルの欠損・破損時の配置拒否を確認する。4スイートはフルCIのPHPUnitから実行する。

## 自動制作の登録前レビュー

固定コミットの [制作スキル](skills/shikakumo-preregistration/SKILL.md) を依頼から読み込む。Work側の制作工程はPython標準ライブラリを使う。PHPの検証は受信・開発環境で実施する。

```bash
bin/content-toolkit verify-completion ZIP ENVIRONMENT CERTIFICATION EXAM [SUPPORT_ZIP]
bin/content-toolkit verify-formal-completion ZIP staging GENAI-PASSPORT 2027-02 SUPPORT_ZIP
```

候補の `CANDIDATE_VALIDATED` と正式版の `FORMAL_OFFLINE_VALIDATED` はいずれも `registration_eligible: false`。正式版の適用・証跡受信とS051の公開承認は [AUT-007](../../docs/aut-007.md) を参照。
