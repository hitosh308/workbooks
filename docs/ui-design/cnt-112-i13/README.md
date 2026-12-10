# CNT-112-I13 外部リンクアイコンの統一

基準 main は `d60e5458ac5e33801ba05aa5334b4625739fbf38`。既存の外部リンク判定と共通スタイルを使い、同一オリジン配信のPNGをマスクとしてリンク色で表示する。アイコンはリンク内の装飾とし、リンクのアクセシブルな説明に「別タブで開きます」を設定する。

## 画面キャプチャ

架空データを使い、隔離 MySQL 8.4.13 と Chromium 156 で取得した。

| 画面 | PC 1280px | スマートフォン 390px | 幅320px・文字200% |
| --- | --- | --- | --- |
| 資格詳細の公式サイト・内部リンク | [PNG](external-links-certification-pc.png) | [PNG](external-links-certification-mobile.png) | [PNG](external-links-certification-mobile-200.png) |
| 問題文・選択肢のMarkdown | [PNG](external-links-question-pc.png) | [PNG](external-links-question-mobile.png) | [PNG](external-links-question-mobile-200.png) |
| 回答解説のMarkdown・根拠資料 | [PNG](external-links-explanation-pc.png) | [PNG](external-links-explanation-mobile.png) | [PNG](external-links-explanation-mobile-200.png) |
| 教材紹介の承認済みURL・楽天指定HTML | [PNG](external-links-materials-pc.png) | [PNG](external-links-materials-mobile.png) | [PNG](external-links-materials-mobile-200.png) |

## 受入検証

| 条件 | 隔離環境での確認内容 |
| --- | --- |
| AC01 | リンク末尾に四角から右上へ矢印が出るアイコンを表示。本文と同色で、文字サイズに連動 |
| AC02 | 公式サイトと公開・管理画面の根拠資料が同じアイコン素材を利用 |
| AC03 | 問題文・選択肢・解説のMarkdownリンクに表示 |
| AC04 | アイコン座標をクリックして別タブを開き、遷移先・元ページ・`window.opener` を確認 |
| AC05 | 演習設定はアイコンなしで同一タブ遷移。同一オリジンのMarkdownリンクの属性もPHPUnitで確認 |
| AC06 | 上記の各画面で横スクロールなし。折り返すリンクでもアイコンは末尾の文字と同じ行 |
| AC07 | Tabでフォーカスと輪郭を確認し、Enterで別タブを開いた。アクセシブルな名前と別タブの説明をChromiumで照合 |
| AC08 | `noopener` と既存の `noreferrer`・`sponsored` を確認。URL検証・Markdownサニタイズの回帰試験が成功 |
| AC09 | 承認済みURLをアイコンから開いた操作のアフィリエイト計測を確認。楽天指定HTMLは原本一致・既存属性・計測を確認 |
| AC10 | CNT-112-I09の公式サイト、根拠資料、Markdown、教材、管理資料、内部リンク、Google認証フィクスチャの関連回帰を実施 |
| AC11 | 同一オリジンのCSSとPNGを `default-src 'self'` のChromiumで読み込み、CSP違反なし。強制カラーモードでもリンクと同色 |
| AC12 | DB・API契約・業務ロジックに差分なし。既存OpenAPIでAPI03/04のレスポンスと保存済み回答を照合 |

別タブの試験ではブラウザで実際にタブを開き、外部通信に架空のテスト応答を使用した。楽天の指定HTMLは原本のまま表示するためアイコン対象外とし、隣接する別タブの案内を維持した。

ゲスト公開モードの隔離試験では幅320px・文字200%で、旧アイコンに戻した場合と同じくヘッダーのロゴ領域が右にはみ出す。同モードでのページ全体の文字200%検証は幅390pxで実施した。

## 回帰試験

- `composer check` でPHPCS、PHPStan、PHPUnitを実行。PHPUnitは321件中56件がスキップされ、Markdown単体の17件は全件成功。
- 既存のDEV-008ランナーを使い、DEV-009認証、GUEST02、REV02のOpenAPI照合、DEV-014の管理画面・教材・計測を実MySQLとChromiumで検証。
- REV02のCloud実行では、JSON Schemaの日時とURIの検証用依存を試験用の隔離ディレクトリに追加。
