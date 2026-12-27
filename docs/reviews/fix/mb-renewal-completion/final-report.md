# dev-cycle 最終報告: fix/mb-renewal-completion

## 開発内容
- タスク: Issue #51 MB の自動更新の注文を「完了」にすると、都度課金の売上処理（094 → 101）に入る
- PR: #60 https://github.com/artisanworkshop/woocommerce-for-paygent-payment-main/pull/60（base: trunk）
- 承認された計画の要約:
  - 自分の決済を持たない更新注文なら、MB の完了処理で何も送らずに抜ける
  - 顧客が都度課金（100）で支払った更新注文は、今までどおり 094 → 101 で売上を確定する（Issue の「更新注文なら抜ける」とは違う点。Subscriptions 9.5.1 の実物で確認してユーザーが承認）
  - CC・多通貨 CC は、決済方法の確認を 094 の照会より前に移す
- コード・テスト・設定のコミット:
  - bad34e1 fix(mb): send no capture when an automatic renewal order is completed
  - 8313023 fix(cc): check the payment method before querying Paygent on completion
  - fa1e274 test: read the payment_id meta row without assuming its index
  - 0110120 fix(mb): recognize renewals paid under an order prefix with digits（R1-1）
  - 8f0fb3b fix(mb): record which order sent the application instead of guessing（G1-1・G1-2）
  - ac5f550 test: raise the memory limit of the integration suite to 256M
  - a406fdf build(deps-dev): bump @playwright/test from 1.59.1 to 1.64.1
  - 4d9ad7d fix(mb): treat a trading ID shared with the subscription as inherited（G1-4）
  - 7d318c3 build: raise WP_MEMORY_LIMIT to 256M in wp-env
  - 3a66e79 fix(mb): recognize older renewal payments whatever the prefix is now（G2-1）
  - ほかはレビュー記録（docs）
- 計画からの差分:
  - 新しい注文メタ `_paygent_applied_order_id`（申し込んだ注文の ID）を足した。番号の文字列から持ち主を推測しないため
  - `@playwright/test` の更新と `.wp-env.json` の `WP_MEMORY_LIMIT`（どちらもユーザーの判断）。この PR と無関係に E2E ジョブが止まっていたため
  - `phpunit-integration.xml.dist` の `memory_limit` と、`MbThankyouPaymentIdMetaTest` の 1 行（WooCommerce 11.4 への追従）

## review-loop（PR 前）
| ラウンド | 指摘 | 修正 | backlog |
|---|---|---|---|
| R1 | Medium 1 | 1 | 4 |
| R2 | Low 1 | 0 | 1（後に G1-2・G2-1 で修正） |

## Codex / Copilot ゲート
| ラウンド | bot | 新規指摘 | 修正 | 保留 | 状態 |
|---|---|---|---|---|---|
| G1 | Copilot（自動レビュー 3 回） | 4 | 3 | 1（誤検知） | 未収束 |
| G2 | Copilot | 0 | 0 | 0 | （G3 の自動レビューで再び指摘） |
| G2 | Codex | 1 | 1 | 0 | 未収束 |
| G3 | Copilot（自動レビュー） | 1 | 0 | 1（Low） | 未収束 |
| G3 | Codex | 0 | 0 | 0 | 収束 |
| G4 | Copilot | 1 | 0 | 1（誤検知） | 未収束 |
| G5 | Copilot | 0 | 0 | 0 | 収束 |

依頼回数は Copilot 3 回、Codex 2 回。Copilot は push のたびに自動でもレビューする。

### 修正した指摘
| ID | bot | 重大度 | 内容 | コミット | スレッド |
|---|---|---|---|---|---|
| R1-1 | （review-loop） | Medium | 数字入りの旧接頭辞で、支払い済みの更新注文を見落とす | 0110120 | - |
| G1-1 | Copilot | Medium | 引き継いだ番号の数字が、自分の番号と偶然一致する | 8f0fb3b | https://github.com/artisanworkshop/woocommerce-for-paygent-payment-main/pull/60#discussion_r5065894245 |
| G1-2 | Copilot | Medium | 接頭辞が変わると、支払い済みの更新注文を見落とす | 8f0fb3b | https://github.com/artisanworkshop/woocommerce-for-paygent-payment-main/pull/60#discussion_r5065894255 |
| G1-4 | Copilot | Medium | 3.0.1 以前の申込で、引き継いだ番号が自分の番号と同じ文字列になる | 4d9ad7d | https://github.com/artisanworkshop/woocommerce-for-paygent-payment-main/pull/60#discussion_r5065956413 |
| G2-1 | Codex | Medium | 3.0.1 以前の申込で、接頭辞が変わると売上要求を送らない | 3a66e79 | https://github.com/artisanworkshop/woocommerce-for-paygent-payment-main/pull/60#discussion_r5066405391 |

### 修正しなかった指摘
| ID | bot | 重大度 | 理由 | スレッド |
|---|---|---|---|---|
| G3-1 | Copilot | Low | 3.0.1 以前の申込で 4 つの条件が重なったときだけ、親注文の決済に 101 を送り得る。起きる可能性がごく低く、売上処理をさらに変えても bot の再レビューを受けられないため、#61 に分けた。直し方は、親注文の値とも比べること | https://github.com/artisanworkshop/woocommerce-for-paygent-payment-main/pull/60#discussion_r5066455290（未解決） |
| G1-3 | Copilot | 誤検知 | `WC_Data::add_meta_data( …, true )` は既存の値を置き換える | https://github.com/artisanworkshop/woocommerce-for-paygent-payment-main/pull/60#discussion_r5065934867（Copilot が解決済みにした） |
| G4-1 | Copilot | 誤検知 | docomo の経路は `mb_check_open_id()` の末尾で保存している | https://github.com/artisanworkshop/woocommerce-for-paygent-payment-main/pull/60#discussion_r5066515500（Copilot が解決済みにした） |

## 品質ゲート
- CI: https://github.com/artisanworkshop/woocommerce-for-paygent-payment-main/actions/runs/52117162709 green（984f0c3。E2E を含む）
- 品質チェック: green（3a66e79。以後のコミットは docs だけ）
  - unit 183 件、integration 102 件（WordPress 7.2 / WooCommerce 11.4.1 / PHP 8.3）
  - phpcs の指摘は増減なし
  - WooCommerce Subscriptions 9.5.1 の実物で、HPOS の有効・無効の両方を確認（Paygent との通信は差し替え）
- 見た目: 対象外（画面の表示は変わらない）
- 確かめていないこと: 実際の Paygent サンドボックスでの 094 / 101 の応答

## 起票した Issue
- #55 更新注文を返金すると、以前の注文の決済に取消を送ることがある
- #56 顧客が更新注文をキャリア決済で手動で支払えない
- #57 CC を無効にすると、MB が継続課金に対応しないクラスで登録される
- #58 キャリア継続課金のスキルの記述の誤り
- #59 決済できなかった CC の更新注文を完了にすると、親注文の決済に 022 を送ることがある
- #61 3.0.1 以前の申込で、まれに親注文の決済に 101 を送ることがある（G3-1）

## 次にできること（人間の判断）
- マージ（GitHub 上で人間が行う）→ マージ後は `/post-merge`
- 新しい注文メタ `_paygent_applied_order_id` を保存することの確認（計画には無かった変更）
- 実際のサンドボックスでの確認（顧客が 100 で支払った更新注文を完了にして 094 → 101 が通ること）
- G3-1（#61）をこの PR で直す場合: `/dev-cycle fix G3-1`（比較の相手に親注文の `_paygent_order_id` を加える）
- backlog の未起票分（R1-X2・R1-L2。どちらも Low）の Issue 化: `/backlog-issue`
