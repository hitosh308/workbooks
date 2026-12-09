# CNT-112-I09 演習UI・外部リンク改善

基準 main は `6d341ea8ece78c64f953ad6f1b7ccf4e89924cac`。画面は架空データを使い、隔離 MySQL 8.4.13 と Chromium で取得した。PC は幅 1280px、スマートフォンは幅 390px。

| 演習状態 | PC | スマートフォン |
| --- | --- | --- |
| 第1問の回答前・ブックマーク未登録 | [PNG](navigation-question-pc.png) | [PNG](navigation-question-mobile.png) |
| 第1問の回答前・ブックマーク登録済み | [PNG](navigation-question-registered-pc.png) | [PNG](navigation-question-registered-mobile.png) |
| 第2問の回答前 | [PNG](navigation-second-question-pc.png) | [PNG](navigation-second-question-mobile.png) |
| 第1問の回答後 | [PNG](navigation-explanation-pc.png) | [PNG](navigation-explanation-mobile.png) |
| 最終解説 | [PNG](navigation-final-pc.png) | [PNG](navigation-final-mobile.png) |

## 受入検証

| 条件 | 隔離環境での確認内容 |
| --- | --- |
| AC01 | 両状態の通常表示で枠線幅 0px、背景は透明 |
| AC02 | ブックマーク形状とチェックの表示、文言、`aria-pressed` が状態と一致 |
| AC03 | 問題番号の横の右寄せ、状態遷移前後で同じ位置・幅、幅 320・365・390px でタップ領域 44px 以上 |
| AC04 | 登録・解除、入力とスクロール維持、通信障害後の再照合、競合、同一操作再送 |
| AC05 | アイコンと文言双方のクリック、キーボードフォーカス、ツールチップと Escape、エラーの表示 |
| AC06 | 上下とも移動先のない前後ボタンが DOM に存在しない |
| AC07 | 第1問の回答前と個別演習の回答前にナビゲーション要素が存在しない |
| AC08 | 前後移動に `btn-outline-secondary` を使用 |
| AC09 | 回答・結果に `btn-primary` を使用 |
| AC10 | 前のみ左端、次または結果のみ右端 |
| AC11 | 上下で移動先の位置・リンクを照合。両方の導線から操作を実行 |
| AC12 | 通常・復習・個別演習の遷移、実力テストの仮回答と提出、提出前後の開示 |
| AC13 | 資格詳細の公式サイトで別タブが生成され、元の資格詳細を維持 |
| AC14 | 基準 main と変更後の根拠資料で別タブが生成され、元の解説を維持 |
| AC15 | 問題文・選択肢・解説の Markdown から実際に別タブを生成 |
| AC16 | 教材の承認済み URL リンクと楽天の公式 HTML リンクから別タブを生成。管理用の根拠資料も確認 |
| AC17 | 問題文・選択肢のリンクを開いた後の URL、未確定の選択肢・自信度、保存済みセッションを照合 |
| AC18 | 内部リンクの同一タブ動作、Google 認証フィクスチャのログイン・同意経路 |
| AC19 | Markdown の URL・HTML 拒否、`noopener`・既存の `noreferrer` と `sponsored`、楽天 HTML の原本一致 |
| AC20 | PC・スマートフォンの再配置、320px と文字200%の横スクロール、ツールチップとボタンの境界を確認 |
| AC21 | デザインシステムの既存ボタン、操作色、フォーカスリング、タップ領域を使用 |
| AC22 | DB・API契約・学習履歴・採点ロジックに差分がないことを確認。隔離試験で API 応答と保存内容を照合 |

外部リンクはブラウザで実際に開き、外部サーバーへのリクエストには架空のテスト応答を返した。公開される根拠資料には基準 main の時点で `target="_blank"`、`rel="noopener noreferrer"`、別タブの案内があり、隔離試験で動作を確認した。検証環境での指摘の原因は未特定。実機での再確認はオーナーレビュー時に行う。
