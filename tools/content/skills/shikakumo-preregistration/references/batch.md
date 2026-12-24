# 50問の制作・独立レビュー・提出

いずれの依頼も検証環境、既存マスター、媒体なし、4択単一選択に限定する。`aut-production-request-2` は GENAI-PASSPORT／2027-02 を対象にする。`aut-production-request-3` は固定承認行にある資格・試験版を対象とし、以下の隔離経路で開始する。信頼済みの起動条件から固定SHA・環境・世代・Drive ID・主体を確認する。承認済みの1回のWork起動で以下を実行する。実行申請、途中のDrive保存、過去証跡ZIPの一括取得、Sheets更新、移動、登録待ちは行わない。再起動時は新しい私有領域と試行を使う。

同一SHAのクリーンなチェックアウトで `python3 -B tools/content/skills/shikakumo-preregistration/batch.py 私有作業ディレクトリ 操作 [入力ファイル]` を使う。ディレクトリは0700。入力・出力はUTF-8 JSON、実時刻はUTCのZ表記。ローカルの固定済み原本を上書きしない。観測できない時刻・応答・別会話の実行を補わない。

## AUT-016-C1の汎用依頼

発行時にサーバーが固定した `aut-production-request-3` と同じ世代の `support.zip`、`aut-production-<sha256>.json` の実バイトを用意する。保持原文方式では `aut-official-original-<sha256>` も用意する。資格・試験版、承認行、50枠、資料・比較集合はサーバー原本で確定する。作問時に不足が見つかった枠は理由を記録して保留する。

- 隔離入力の `queue` は `aut-drive-queue-3`、`state=READY`、正の `number`、`environment`、`generation`、`request`、`official_examples` を持つ。既存の `aut-drive-queue-2` と組み合わせない。C1ではサーバーの `PREPARED` を変更せず、隔離試験の引渡しデータとしてのみ `READY` を組み立てる。
- `start input.json --launch launch.json --production-original <固定原本>` を使う。保持原文方式では `--official-originals <原本ディレクトリ>` も指定する。`launch.json` の `environment`、`generation`、`request_sha256`、`created_by`、`skill_commit` は、信頼済みのサーバー引渡し元から取得する。作問入力や取得したキューから組み立てると独立照合が成立しない。隔離試験では発行直後のPHP原本を引渡し元とする。
- `support_path`、取得観測の `observation`、`submission_inventory` の項目は下記と同じ。支援ZIPの実バイト、発行時の取得版、観測できた取得前後の版、36時間の使用開始期限を照合する。観測できない版は `null` として残す。同じrunの既存提出がある場合や、提出一覧の確認を完了できない場合は着手しない。
- 支援の `exam_sources` にある同じ資格・試験版の全体資料、または当該枠の分野に紐づく資料を使う。Aには中立束だけを提示し、Bで固定した資料の該当箇所を現物と照合し、計画中の学習目標・シラバス項目に適合する理由を記録する。登録済み全版・未登録原本は全資格を比較する。公式例題は当該ペアの承認索引全体を比較する。
- 隔離経路では `finish`、`evidence`、`confirm` に私有領域のZIP読戻しを使う。IDは試験用の識別子とし、ZIPを実運用フォルダへ転送しない。実際の発行・受信・登録を接続する条件は [AUT-016-C2への接続契約](../../../../../docs/aut-016.md#aut-016-c2への接続契約) を参照する。

`aut018-request-1` の権利確認と公式資料の事前閲覧は [単一依頼のERR02手順](aut017.md#err02の事前閲覧と権利証跡)を使う。

## 固定と制作

1. 着手時刻をスキル取得前から記録する。既存の `aut-drive-queue-2` はWorkのDrive接続で01の固定 `queue.json` の最新実バイトを取得し、対象の `READY`、新契約、承認参照、計画、提出先を照合する。同じ接続で、依頼が指定する03・06それぞれのフォルダの非ゴミ箱項目を、対象の `<run_id>-` 接頭辞で漏れなく確認する。全ページを読み、最後に固定 `queue.json` の実バイトを再確認する。依頼が変わった場合や通信・権限・一覧の結果が確認できない場合は着手を見送る。片側だけでも同じrunの項目があれば新規制作せず、既存原本をサーバーの受信に委ねる。両方空の場合のみ02の支援ZIPを1回取得する。各取得前後にID、名前、親、許可主体、MIMEを確認し、取得した実バイトのサイズとSHA-256を照合する。版はコネクタが返したときだけ記録する。版の非提供だけでは止めない。内容の変動、主体や原本を確認できない場合は保留する。
2. `start input.json` に `queue`（文書全体）、`support_path`（実ZIP）、`observation`（generation, file_id, parent_id, worker, started_at, downloaded_at と取得前の version、取得後の after_version）を渡す。worker は接続主体を確認した上で対応する承認済みの識別子を使い、依頼の created_by と照合する。版は観測した側のみ正の10進文字列、未観測側は省略またはnullとする。発行値 drive_version の転記・前後の補完は禁止。実ZIPから算出する zip_size、zip_sha256 と発行値の一致、観測版の非逆行を確認する。36時間以内の利用開始、発行記録、全資格・全状態の全登録版、保留等の比較投影・原本対応、公式索引を確認する。旧支援への切替や対象削減は禁止。出力の incomplete は過去の部分提出範囲。recovered は保留原本として比較し、missing と unconfirmed は未確認のまま報告する。未確認範囲を比較済み・未制作と推定しない。出力の `prefix` と5グループの割当を固定する。

   `submission_inventory` に観測した `queue_number`、`request_sha256`、`run_id`、`completion` と `evidence` を渡す。各一覧は `folder_id`、全ページ確認後のみ `complete: true`、対象runのファイル名一覧 `names` を記録する。エラー、途中のページ、見えていないフォルダを空の一覧として扱わない。

3. 実際に使える並列数に応じ、10問ずつの作問を並列または順次実行する。STD-001に従い計画枠・範囲・難易度・根拠を渡す。資料の版、適用日、具体箇所、利用条件を確認する。作問者は正解の一意性、全誤答の理由、全体解説、権利を自己検査する。資料未確認をPASSにしない。
4. `freeze drafts.json --revision 1` に制作IDをキーとした `{author,question}` を全組まとめて渡す。author は id, context_id, model_name（不明はnull）。question はS050の問題行から certification を除く。新規は local_id、version_no=1、question_type=SINGLE、required_selection_count=null、media=[]。choices は code, body, explanation, is_correct。sources は code, reference_location, purpose。参照・正解数等を確認し中立束を得る。未着手は入力から除き、最終処置に理由を残す。

## 独立解答と開示

1. 組ごとに作問者と異なる新規の子エージェントを文脈継承なしで実際に起動する。起動・分離を確認できなければ保留。作問原本・共有作業領域・過去ログを参照させない。中立束の配列だけを渡し「問題ごとに question_id と選んだ中立選択肢の ids 配列を返す。曖昧さ・漏洩疑義があれば concerns に記す」と依頼する。元ID、対応表、正誤、解説、根拠、推測可能なファイル名を渡さない。
2. `seal event.json --revision 1 --group 0`（組番号0〜4）に実 reviewer（author と同形式）、work_launch（reviewer_context_id, inherited_context=NONE, launched_at）、distributed_at、received_at、distribution（実配布配列）、responses（実応答配列）を渡す。束の受領分すべてが固定されて初めて開示できる。欠落分は保留し、解答を後付けしない。
3. `compare` の出力はローカルで保持する。各問の release と sources、該当する候補だけを固定済みの同じ独立会話に渡す。実際の送信時刻・内容とBの実応答を記録する。Aの解答は変更しない。
4. `review reports.json --revision 1` に制作ID別の reviewer_context_id, sent（release実原本）, sent_at, received_at, output を渡す。output は checks, suitability_evidence, recommendations, major_defects, rights。[品質定義](../../../../../docs/aut-012.md#7-新品質ルールとs051の互換性) の8コードを各1回、check_code, result（PASS／FAIL／NOT_CHECKED）, findings, evidence（根拠配列）で返す。正解・一意性・全肢と解説・明確性・資料・試験範囲・重複と著作権・登録条件を実査する。推奨は文字列配列、採点やWARNは使わない。
5. rights は rights_checked_at, authorship_rights, sources。各資料は原稿の参照に url, basis, checked_at, rights を加える。各権利は status, terms, basis。許諾確認済みだけ PERMITTED。重大指摘は id（英字始まりで試行内一意）, scope（ITEM／BATCH）, reason, stage（AUTHOR／A／B）, at を実検出時から保持する。特定不能・共通根拠の誤りはBATCHとして全体保留する。独立性を失った記録を作り直さない。
6. 必須品質を回復できる問だけ reason を加え、対象をまとめて `--revision 2` で再固定し、新規会話でAから再実行する。既存原票は保持し、同一登録版の修正は1回まで。推奨のみなら修正しない。

`review` は独立レビューの資料を、固定済み問題の `code`・`reference_location`・`purpose` と完全一致で照合する。資料の順序は自由。件数、欠落、重複、余分な資料、HTTPS URLと支援マスターとの一致、資料確認がレビュー完了以前であること、著作権確認が固定からレビュー完了までの間であること、許諾・根拠を確認する。個別で確認できない場合は `HELD` とし、応答原票と固定済み解答をそのまま保持する。該当問に限って上記の改訂・保留手順を使う。

## 比較・最終提出

- 最終 `compare` で全制作分、登録済み、未登録等、許諾済み公式原文を比較する。機械方式はNFKC・casefold・空白正規化、本文または選択肢の文字2-gram Jaccard 55%以上、同一主知識または学習目標。`machine.pairs` と `rows` を使い、候補を省略せず、改訂で失効した比較のみ元の独立会話で更新する。観測不能な同時試行は対象外。候補なしを意味比較済みと報告しない。
- `finish comparison.json` に machine 原本、checked_at、semantic（制作ID→候補キー→ context_id, result, goal, conditions, basis, distractors）、reasons（合格以外の全枠→具体理由）を渡す。意味比較は学習目標・判断条件・正答根拠・誤答構成の差を記す。重複はFOUND、不明はNOT_CHECKED、非重複を確認した場合だけCLEAR。`PUBLIC_SOURCE_REVIEW` では公式原文を転記せず公開元を直接確認し、public に制作ID別の索引順の全資料と各 examples の id, result, basis を記録する。欠落・閲覧不能・候補過多は保留する。
- `finish` で、固定済み原本と保存済みの独立レビュー応答の資料を再照合する。個別の不整合は完成ZIPから外し、処置理由に `mechanical_review` と条件コードを記録する。証跡ZIPには元のレビューと最終固定原本を含める。依頼・比較集合、固定内容、中立ID、配布・解答・開示・レビューの結合、会話分離に異常があれば試行全体の提出を停止する。既存のBATCH重大指摘は従来どおり合格分を全件保留する。
- 件数、検出と残存、ZIP・各JSON・索引の容量を確認する。旧バッチ経路の完成ZIPは合格分だけを03へ `<prefix>-completion.zip` で作成する。実バイトを読戻し `evidence 読戻しZIP --completion-id 実ID` を実行する。0合格は完成ZIPなしで `evidence`。最後に06へ `<prefix>-evidence.zip` を作成して読戻し、`confirm 読戻し証跡ZIP` で終了時刻を得る。応答不明は全ページを照合し、同名別内容は停止。未確認の提出を成功扱いしない。
- 各試行の実時間、取得先・回数・転送量、子起動数・同時数、上限待ち、介入、処置、検出数・段階別残存数を記録する。未確認値はnull。Work自己記録を第三者観測として扱わない。
