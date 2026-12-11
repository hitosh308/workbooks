# AUT-008 Work起動手順

GitHubの承認済み40桁SHAで [SKILL.md](../SKILL.md) と同じ版のPythonを使う。オーナーから環境、世代、固定キュー・支援・結果のID、証跡・完成・移動先のフォルダID、自動反映シートIDとResultsタブIDを受け取る。

> シカクモ検証の制作キューについて、承認済みGitHub SHAの `tools/content/skills/shikakumo-preregistration/SKILL.md` とこの手順を読んでください。まず固定キューと前回の確定結果を照合し、現在の実行許可を確認してください。私有Driveから保全済み原本を復元し、固定計画と独立レビューに従って進めてください。必要な実記録が得られないときは保留理由を残してください。最終公開はオーナーがS051で承認します。

## コネクタと決定処理

- 固定ファイルと提出物はDriveの `get_file_metadata` と `fetch(download_raw_file=true, include_base64=false)` で取得する。認証済みファイル参照から元バイトを私有作業領域に置く。同じ固定キューIDを独立に2回読み直し、`work_queue.py <queue> <queue_recheck> <generation> <step>` に渡す。ダウンロードの説明テキストを原本として扱わない。
- 提出はDriveの `upload_file(file_uri, file_name, mime_type, parent_folder_id)` を使う。作成前と応答不明時は `list_folder_page` の継続トークンを最後まで読み、対象名の実ID・親と保存バイトを確認する。ゼロ件が確認できた場合だけ新規作成する。異なる内容は受信側の競合として扱う。
- 自動反映は `work_queue.py … results <results.json> --sheet-id <ResultsタブID> [--store <ledger>]` の `requests` をSheetsの `batch_update_spreadsheet` に渡す。既存行が別の依頼IDに割り当てられていないことを読み取ってから更新し、結果を同じ範囲から読戻す。出力は文字列・数値・真偽値を明示した `userEnteredValue`。
- 移動は `results` の登録確認済み `moves` の実IDだけを対象にする。読戻しバイトをSHA-256とサイズで照合し、Driveの `update_file(fileId, addParents, removeParents)` で `03` から `05` に移動する。応答不明時は両フォルダの実IDとバイトを確認する。さくら側が移動後の版・ハッシュを読戻して確定する。

## 制作手順

1. `results` で前回の確定結果を照合する。`RESULT_UNKNOWN`／`RESULT_UNSENT` なら受信側の照合を優先する。
2. 初回は現在の未許可依頼に対して `claim <output.json>` を実行し、指定名のJSONを `06` に提出する。後続Work実行で固定キューを読み直し、採用された `grant.file.id` と実行識別子を確認する。拒否・競合時は新しい実行として制作しない。
3. 再開前には `06` の対象runのチェックポイント全版を確認し、`restore <ledger> <checkpoint1.zip> …` で連鎖を復元する。比較に必要な過去の保留台帳も `--request-id` で復元する。過去のDB結果を `results --store <ledger>` で取り込み、実登録済みの合格原本を制作中集合から除く。最初の着手であることを確認できない状態で保存済み原本が欠けている場合は保留する。
4. 固定支援を実IDで読戻し、`prepare <ledger> <support.zip> <実ID> <実取得UTC時刻>` を実行する。両読戻しと元バイトを保全する。`official <official.json>` で固定した方式の索引投影を取得し、`produce.py <ledger> <run_id> ledger` の制作中集合と合わせて使用する。公開元参照方式では索引の全範囲を確認し、原文を保存しない。
5. [制作標準](production.md) に従い、対象を `fix` して中立版を実配布する。作問コンテキストを継承しない独立会話で回答を受領し、`seal` の固定成功を記録してから `disclose` する。実開示と `review` を別工程として保全する。 `WORK_PROCESS` は起動時の記録と受領したBの実出力も保全する。
6. 各確定工程の後、特に解答固定から開示へ進む前に `checkpoint <ledger> <出力ディレクトリ> [--previous <直前ZIP>]` を実行し、`06` へ提出して読戻す。工程原本、保全参照、固定解答、レビュー、追記は含める。異なるバイトで同じチェックポイント番号を公開しない。
7. 必要な改訂は最大2回。古くなった同一バッチの重複照合は `recheck-wip` で再確認し、解消不能なら `hold-wip` で確定保留を記録する。証跡を失った場合、採用した方式の必須記録や公式例題の確認結果を取得できない場合は、既存原本を保存し、`hold <ledger> <evidence.zip> <理由>` で保留を提出できる。完成ZIPを既に送信した場合は同一IDを照合し、受信側で保留を判断する。
8. `finish` が完成ZIPを生成した場合は `03` へアップロードし、実ID・原バイトを読戻す。ゼロ件の場合はZIPの送信を省略する。厳格方式を選んだ依頼は、実IDを受け取った承認済み取得主体が別ファイルの観測JSONを `06` に保存する。 `WORK_PROCESS` はWork工程記録を次の証跡ZIPに同梱する。会話・実開示・固定成功は確認できた実記録だけを扱う。
9. `evidence <ledger> <evidence.zip> [--completion-id <実ID> --completion-readback <読戻しZIP>]` を実行して `06` へ提出する。合格分がある場合は両引数を必ず指定する。次回実行は現在のキューと確定結果を再取得してから進める。

実際のWorkで取得可能なコネクタファイル参照、履歴、工程の記録元はAUT-010・011で確認する。元バイトや会話の真正性を確認できない場合は `NOT_CHECKED` として扱う。
