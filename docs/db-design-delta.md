# DEV-002 / REVIEW-02 DB設計差分

2026-11-30（JST）。照合基準は指定DriveのDB設計Ver.0.4（46テーブル・403カラム）と、優先する承認済み要件Ver.0.2。オーナーの補足指示により、2026年11月28日のT018で承認された46テーブル・403カラムを基本設計のベースラインとする。Driveの表紙には「T018レビュー前」とあるため、承認状態はオーナー確認を優先した。最終物理設計と個別の未承認事項は保留。設計差分は下記の提案5件で、承認反映済みの変更は0件。全候補の採用時は46テーブル・405カラムを想定する（索引・制約を除く）。テーブル追加・削除の提案は0件。リンクは [正式資料フォルダ](https://drive.google.com/drive/folders/12mTDIODXDgWNdwDW9m4eWg-3dlGDWphW)。

## 変更候補

| ID・対象 | Ver.0.4の定義 | 変更後の提案・型・NULL・制約・索引 | 理由・影響・要件 | 実MySQLの証跡・承認 |
| --- | --- | --- | --- | --- |
| DB-01 / `history_migrations.source_guest_hash`（追加） | `source_snapshot_uuid CHAR(36) ASCII/BIN NOT NULL` とそのUQは定義済み。移行元セッションを複数スナップショット間で識別する列なし | `BINARY(32) NOT NULL`、`IDX(source_guest_hash,completed_at)`。Cookieの値を保存せず、サーバー側発行の移行元識別子をハッシュ化。ゲストロック内で既存成功先を照合し、同一ゲストの別会員宛て移行を拒否。スナップショットUUIDと指紋は同じ対象で安定させる。成功記録の保持はゲストが利用可能な全期間を覆う。退会による会員参照解除後も、保持期限まで当該移行元の利用を拒否する | POC-02/03、F006/F105、AC02-023〜029、R08/R10。再プレビューや部分削除を挟んで同一ゲストが別会員へ移行されるのを防ぐ。退会後の記録の最小化、NULL化と保持期間、ゲストCookie失効後の成功照会に影響 | Aで別会員拒否、コミット後の再送、追加回答保護を確認。PoCのバインド先は既存の試験用行で固定。提案列・索引・保持時の失効条件は未試験。承認要 |
| DB-02 / `operation_receipts.operation_uuid/member_id/admin_id` | `operation_uuid CHAR(36) ASCII/BIN NOT NULL`、グローバルUQ。主体FKは両方とも `BIGINT UNSIGNED NULL` | 型・NULLは維持。認証済み主体に限定し、グローバルUQを `UQ(member_id,operation_uuid)` と `UQ(admin_id,operation_uuid)` に変更。両主体のうち一方だけ非NULLとするCHECK。既存 `IDX(expires_at)` と主体FKを維持 | POC-04、F092/F104/F099、AC02-017〜021、R06/R18。主体ごとに操作UUIDを分離しボディのハッシュと結果を主体範囲内で照合。匿名利用、主体の削除順序、管理者側の再送にも影響。既存APIで匿名操作を記録する必要があれば案を再検討 | POC-04で同じUUIDを別会員が各自の対象に使用可能。同一主体の異内容を拒否。会員・管理者共用DDL、NULLとCHECKの組合せは未試験。承認要 |
| DB-03 / `answers.accepted_sequence` | `BIGINT UNSIGNED NOT NULL`、`IDX(member_id,question_id,answered_at,accepted_sequence)`、採番・移行規則は未確定 | 型・NULL・既存索引を維持し、単一の `AUTO_INCREMENT` と `UQ(accepted_sequence)` を付ける。回答UUIDは引き続きPK。ゲスト移行では元回答時刻を保持し、同一時刻内のゲスト順序を保証するため、同一移行の新規回答を元の安定順で採番。番号は欠番を許容し、同時刻の決定的なタイブレークに使用 | POC-03/04、F092/F104/F108、AC02-022、R06。最新回答、集計、保持履歴に影響。採番順とトランザクションのコミット順の一致は前提にしない | POC-04では `AUTO_INCREMENT` のPoC主キーで同一時刻を安定化。正式案のUUID主キー＋別列AUTO_INCREMENTとバッチ移行順は未試験。承認要 |
| DB-04 / `answers.learning_session_id/member_id/exam_version_id/learning_session_item_id/question_version_id` と親索引 | 個別参照と冗長列を定義。R16は複合FKまたは同一TX内検証。参照列はUUID `CHAR(36) ASCII/BIN` と `BIGINT UNSIGNED`、いずれもNOT NULL | 型・NULLを維持。子の `(learning_session_id,member_id,exam_version_id)` → `learning_sessions(id,member_id,exam_version_id)` と、`(learning_session_item_id,learning_session_id,question_version_id)` → `learning_session_items(id,learning_session_id,question_version_id)` に複合FKと親側UQ、対応する子索引。削除RESTRICT。問題IDと版の一致は版参照経路から同一TXで検証 | POC-04/07、F099/F108/F007、R16/R17。別会員・別試験・別出題枠への取り違えを拒否。退会時は回答を出題枠・学習セッションより先に削除。追加索引の書込コストは要計測 | POC-04で類似の複合FKと不一致拒否を確認。正式列の組合せ、削除順・負荷は未試験。承認要 |

| DB-05 / `members.incarnation_uuid`（追加） | `id BIGINT UNSIGNED` 自動採番PK、`google_sub` 一意。復元をまたいで再利用されない登録識別子は定義なし | `CHAR(36) ASCII/BIN NOT NULL`、`UQ(incarnation_uuid)`。登録時に暗号学的乱数からUUIDを一度だけ生成し、削除記録はこの値で照合。既存のPKとFK、Google sub一意制約を維持 | POC-07、F007/F097、AC02-034/038、AC09-009、R09。古いダンプを復元した後の自動採番値再利用で、新しい会員を過去の退会記録から誤削除するのを防ぐ。登録・退会・外部記録と復元再適用に影響 | DのPoCは不変UUIDをPKに使い、同じsubの新旧会員を区別。数値PKとUUID併用、数値IDの再利用、外部保管先と組み合わせた照合は未試験。承認要 |

## 維持する設計と実装差

| 領域 | 判断と根拠 |
| --- | --- |
| 会員・認証 | `members.google_sub` の一意性とバイナリ比較、会員IDのPK、`member_sessions` と `admin_sessions` の独立、トークンハッシュの一意制約を維持。会員7日無操作/30日絶対、管理者30分/8時間、ゲスト24時間/7日。POC-02はファイル側で世代更新・無効化、POC-07はDBのトークン削除と復元隔離で検証。正式DBでは同一トランザクションで会員行の状態と認可を確認し、全端末失効をセッション行の削除または `revoked_at` 更新で実装できる。外部状態を含む方式はISS-003と合わせて確定。 |
| 学習セッション・出題枠・回答 | `learning_sessions.revision` の原子的更新、開始時の出題枠・問題版固定、`answers.id` のUUID維持と `UQ(learning_session_item_id)` を維持。POC-04の数値セッションIDと会員単位の回答UUID制約は試験用の差。正式案のグローバル回答UUID PKに合わせた衝突処理は別途検証する。 |
| テスト・採点 | `test_draft_answers` を確定集計から除外。提出時に確定回答・`test_results` を同一TXで保存し、二重採点を防止。公開停止対象を分母から外す。分野別 `test_domain_results` の正式複合制約と集計は今回未検証。 |
| ブックマーク・設定 | `UQ(member_id,question_id)` で問題単位の和集合、`UQ(member_id,exam_version_id)` で設定の会員側優先を維持。POC-03の移行用ブックマークUUIDは正式テーブルの追加列を要求しない。POC-04の古い更新の順序保護を正式な試験版別設定へ当てはめる粒度は要確認。 |
| 冪等性・期限 | `request_hash BINARY(32)`、対象・内容照合、結果記録と業務更新の同一TX、`expires_at` 索引を維持。SQL実装では操作種別・対象・正規化済み内容をハッシュ対象にする。期限切れ後の重複は回答・提出の業務UQで防ぐ。移行成功と行単位の削除照合を分離し、ゲスト生データはCakePHP Sessionに保持。POC-03の試験用ゲストDB行・プレビュー表の正式採用は提案しない。 |
| 問題版・公開管理 | `questions` と `question_versions`、`exam_versions` と `exam_questions` を分離。開始済み演習は通常版更新後も固定版を継続。停止は別に扱い、`answers.invalidated_at` で原回答を保持して成績から除外。 `exam_questions.active_question_id` は有効時のみ問題ID、他はNULLとし、`UQ(exam_version_id,active_question_id)` を維持。POC-04で同等の生成列と複数NULL、版切替・停止の競合を確認。正式ステータス式は未検証。 |
| 制約と索引 | InnoDBで既存PK・個別FK・業務UQを維持。必須の親子関係はNOT NULL、未確定時刻・無効化印などは資料どおりNULLを許可。採点件数・状態等のCHECKはPoCで一部確認済み。全状態遷移・列単位のCHECK・FK削除規則・索引実行計画は未検証。コンテンツ参照はRESTRICTを基本とし、CASCADEは削除対象が確定した箇所でのみ検証する。 |
| 退会・復元 | 会員ロック取得・再認証確認後、会員のセッション/操作記録/学習子行/設定等を削除し、誤り報告の自由記述を除去して会員関連を解除、会員行を最後に削除する。独立削除記録は削除対象の不変な登録識別子を参照する。復元公開前に再適用と旧認証の全失効を完了。退会前のスナップショットに未収録の再登録会員は、別途差分復旧がない場合は復元対象外。再登録後のダンプで新IDのデータが削除対象外であることを実測。 |

## 外部依存と着手判定

| 課題 | DB設計への影響・確定可能範囲 | 未確定・追加検証 | オーナー対応と期限 |
| --- | --- | --- | --- |
| ISS-001 Google実認証・再認証 | sub識別、内部の不変会員ID、会員/管理者分離、退会時全失効は要件上確定可能 | 実Googleで開発用クライアント、同一sub、再認証鮮度の証拠、別sub・取消・旧証明拒否を実測。必要な認証時刻や一回性チャレンジの永続化要否は保留 | 検証専用OAuthクライアント、許可済みリダイレクトURI、個人情報を使用しない試験用アカウント、秘密の環境注入を用意。期限案はDEV-004の会員認証・退会関連DDLの確定前 |
| ISS-003 独立削除記録の外部保管 | 不変な登録識別子をキーにすること、DBバックアップからの独立、公開前の照合・全失効は要件上確定可能 | 外部ストレージの永続化・更新競合・障害・古い世代への巻戻り・復旧権限・鍵管理・保持期限。復元時の会員認証と外部キャッシュの一貫性も実測 | 利用可能な既存検証用保管先、書込/復元用権限と鍵管理方法、保持・廃棄方針を承認。期限案はDEV-004の退会・復元関連DDLと運用境界の確定前 |

期限は工程上の提案であり日付未承認。DEV-004は **CONDITIONAL GO**。先行可能な範囲は `categories`（TB01、親は同表）、`knowledge_items`（TB07）、`sources`（TB14）の独立マスタ3件。対象は承認済み範囲の列・制約とし、各表の未確定の物理仕様は確定後に適用する。今回の着手判定から残り43表は保留し、特に会員・認証、移行・操作記録、学習・回答と出題版の複合参照、退会・復元の関連表は、該当するDB-01〜05の承認と追加検証後に解除する。ISS-001/003の依存は先行3表から分離できる。

## 2026-12-01に承認されたREV-02

TB10に `approved_quality_review_id BIGINT UNSIGNED NULL` を追加した。DB設計Ver.0.4の設計値は46表・404列（従来403列）、TB10は23列。 `idx_qv_approved_quality_review` を追加し、`fk_qv_approved_quality_review` はTB19の `quality_reviews.id` を参照する。DELETE・UPDATEともにRESTRICT。旧版を含め採用レビューの再選択は行わない。運用上の不備の分類と既存版の補完条件は [REV-02実装記録](rev-02.md) に記載した。[正式DB設計](https://docs.google.com/spreadsheets/d/1wOqsPWlHV3zj5_8zH6_O9-b-aCGkWnDx/edit)


## REV-03・REV-04（2026年12月2日承認）

DB-05の承認を反映。TB22に登録UUIDを1列追加し、論理設計をREV-02時点の46表・404列から**46表・405列**に更新した。DB-01〜04の承認状態は維持する。認証4表のPK・FKを維持し、TB23の失効・絶対期限索引と認証日時の整合性を物理化した。登録・同意・発行・ローテーションを同一トランザクションで扱う。退会・外部削除記録・復元の実装は後続。[REV-03](rev-03.md) · [REV-04](rev-04.md)
