# 制作依頼と工程入出力

コマンドの共通部は `python3 -B tools/content/skills/shikakumo-preregistration/produce.py 私有台帳ディレクトリ RUN_ID`。環境ごとに台帳ディレクトリを分け、アクセス権を0700に設定する。コマンドはローカル作業領域に書き込み、標準出力にJSONを返す。以降のコマンド名は同ツールのサブコマンド。

| 操作 | 引数 | 入力と出力 |
|---|---|---|
| `begin` | `REQUEST.json SUPPORT.zip` | 固定依頼と支援原本を検証し、`run.json`、初回利用時刻、元バイトを保存 |
| `fix` | `PRODUCTION_ID REVISION DRAFT.json` | 制作対象を固定し、Aへ渡せる `blind` だけを出力。出力と同じJSONを送信し、実バイトを記録 |
| `preserve` | `FILE ORIGIN` | 記録原本を保全し `reference, version, origin, size, sha256` を返す。 `version` はローカルの論理保管版。実際のDrive版とは別 |
| `digest` | `FILE.json` | 配布JSON等の論理SHA-256を返す |
| `seal` | `PRODUCTION_ID REVISION ANSWER.json` | 実配布と回答を照合、固定し、`answer_sha256` を出力 |
| `disclose` | `PRODUCTION_ID REVISION` | 固定成功後の開示データ。実送信後にそのバイトと時刻を別途保全 |
| `ledger` | なし | 台帳のカットオフ時点の制作中・登録待ち・保留。現在の同一依頼内に固定済みの他問を含む。出力を比較用に保全 |
| `review` | `PRODUCTION_ID REVISION EVALUATION.json` | 独立評価と観測を検証し、PASS／HELD／FAIL、保全済みの原票・改訂・証跡を保存 |
| `recheck-wip` | `PRODUCTION_ID REVISION COMPARISON.json` | 変更されていない最新PASS原票を対象に、最新台帳だけで重複照合を追記する |
| `finish` | なし | `complete/result.json` の件数・配分・未着手、合格があれば `completion.zip` と `external-evidence.json`。保留／不合格があれば `dispositions.json` |

時間はUTCの実測値。既に固定した内容で再開する。異なる内容を固定済み原本へ書き戻す代わりに、レビュー終了後に許可された修正理由で次の改訂を作る。ローカル保全が欠けた場合は状態を調べ、欠けた実観測を推測して再作成しない。

## 依頼と原稿

- `REQUEST` は `package_id`（UUID）、`request_id`、`run_id`、`environment`、`certification`、`exam`、`rule_version`、`approval_ref`、`skill_commit`、`requested`、`created_by`、`support`、`plan`。支援は `snapshot_id, comparison_digest, file_id, parent_id, mime_type, size, sha256, version, before_version, after_version, downloaded_at` を持ち、依頼・検証結果で確認した値を登録する。容量設定の `support_limit` は省略可能。
- `plan` は制作IDをキーとする。各項目は `knowledge, domains, sort_order, practice_only: false, difficulty, choice_count, learning_goal, syllabus_ids`。件数は `requested` と一致させる。マスター不足、独自演習、媒体付きの計画は保留。
- `DRAFT` の `question` は [S050 Schema](../../../../../resources/content/import.schema.json) の問題から資格コードを除いたもの。資格・収録は固定依頼から投影する。 `author` は `id, context_id, model_name`、改訂2・3では `reason` を追加。原稿の別の学習目標で計画を書き換えない。

## Aの応答、固定、Bの評価

Aの出力形式は `{"question_id":"中立問題ID","ids":["中立選択肢ID"]}`。懸念がある場合は文字列の `concerns` を追加する。 `ANSWER` はこの `question_id, ids`、 `reviewer`（`id, context_id, model_name`）、実 `distributed_at, received_at`、 `distributed_sha256`（配布JSONの論理ハッシュ）、 `distribution, response`（保全した実送受信の原本情報）。対応表はAへ渡さない。同じIDの受領を確認してから固定する。

`EVALUATION` は以下を持つ。レビューの品質欄は [AUT-004/007 Schema](../../../../../resources/content/aut-content.schema.json) の `review` 定義を参照する。

- `suitability_evidence, ratings, major_defects, critical_findings, checks`。点数・判定・固定ハッシュはツールが計算する。
- `sources, authorship_rights, rights_checked_at`。資料ごとのURL、参照箇所、確認日時、版・適用時点・権利の理由を記録する。 `authority_artifacts` は公式適用範囲の `official_scope` と、資料コードごとの `sources` に原本情報を持つ。原本を保存できない資料は、許可された範囲の同時確認記録を保全する。
- `populations` は `registered, work_in_progress, official_examples` ごとに `semantic_result, semantic_basis, source_sha256`。後二つは取得原本の `file` を渡す。形式は `aut-comparison-population-1` で、`population, certification, exam, acquired_at, basis, rows` を持つ。各行は `id, revision, sha256, body, choices`。台帳行には `package_id, state` も含む。空の `rows` には全範囲を確認した記録が必要。照合ごとにカットオフを固定し、同一バッチでは保留・不合格の制作対象も含め、制作ID・改訂・内容ハッシュを最後まで追跡する。
- `execution` は `agent_launch, conversation_separation, run`。 `CAPTURED` には `artifact`（reference・sha256）、`NOT_CHECKED` には `reason`。実原本情報は `execution_originals`。
- `disclosure_original` は実際に送信した開示JSONの原本情報。 `independent_observation` には実測の `disclosure_sent_at`、`inherited_context: "NONE"`、`reviewer_context_id`、`answer_sha256`、`disclosure_sha256`。取得できない情報は省略し、その結果を保留する。Workの入力は受信側の独立観測と区別して扱う。


## 同一バッチの改訂後の重複再照合

`finish` が `WIP recheck required for …` を返した場合は、`ledger` で現在の全対象を含むスナップショットを取り直す。比較担当は他問の変更分と現時点の比較範囲を確認する。`COMPARISON.json` は `file, source_sha256, semantic_result, semantic_basis` を持つ。元の制作IDと改訂で `recheck-wip` を実行し、最新の記録がCLEARになってから `finish` を再実行する。

再照合は固定済み原票・正解・内容・改訂番号を保持し、別ファイルとして追記する。Workは再照合に制作スコープと元原票のSHA-256を結び付ける。受信側は非公開領域で独立に確認した最新の再照合参照と、最終固定原本・最新スナップショット・比較ログを照合する。固定問題自体を修正する場合は、新規レビュー会話で独立解答からやり直す。
