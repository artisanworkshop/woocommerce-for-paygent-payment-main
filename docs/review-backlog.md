# レビューバックログ(今回対応しない指摘)
| 追記日 | ID | 重大度 | 場所 | 内容 | 起票状況 |
|---|---|---|---|---|---|
| 2026-10-23 | R1-X1 | Low | includes/artws-php-security-notice/class-notice.php:558-567 | 「今後表示しない」の送信失敗（nonce 切れ等）を握りつぶし、user meta が保存されず次の画面で再表示される。共通コピーのため JP4WC 側で修正し Notice::VERSION を上げて配り直す | 未起票（JP4WC 側の課題） |
| 2026-10-23 | R1-L1 | Low | .distignore | .mo 配布により、言語パックが無いサイトでは PHP 文字列は同梱和訳・Block JS（.json 配布除外）は英語の混在が起きる。避けるなら通知専用 .mo に分ける | 未起票 |
| 2026-10-23 | R1-L2 | Low | tests/Integration/PhpSecurityNoticeTest.php | `test_plugin_registers_its_copy_when_wordpress_loads_it` は bootstrap が手動 require するため名前の経路を通っていない（中身は unit と同等） | 未起票 |
| 2026-10-23 | R1-L3 | Low | woocommerce-for-paygent-payment-main.php | `@since 3.0.1` は次の版数の想定。リリース時に合わせる | 未起票 |
| 2026-10-23 | G1-1 | 誤検知 | woocommerce-for-paygent-payment-main.php:85 | Copilot: WP 5.0〜5.4 の gettext は 2 引数という指摘。WP 5.0/5.4 の l10n.php は 3 引数で apply しており誤り | 対応不要 |
| 2026-10-23 | G1-2 | 誤検知 | includes/artws-php-security-notice/class-notice.php:458 | Codex: WP 5.0 では src=false のハンドルのインライン JS が出ないという指摘。WP 5.0 の do_item は src 無しでも出力しており誤り | 対応不要 |
| 2026-10-23 | G1-3 | Low | woocommerce-for-paygent-payment-main.php:89 | Copilot: 補完が determine_locale() で、paygent_for_wc_plugin_locale の上書きと食い違い得る（独自ディレクトリの .mo＋上書き構成のみ） | 未起票 |
| 2026-12-27 | R1-X1 | Medium | includes/gateways/paygent/class-wc-gateway-paygent-cc.php:1994 | 決済できなかった CC の更新注文を手動で完了にすると、引き継いだ番号で親注文の決済に 022 を送ることがある（fix/mb-renewal-completion のレビュー） | #59 |
| 2026-12-27 | R1-X2 | Low | includes/gateways/paygent/class-wc-gateway-paygent-addon-mb.php | 自動売上を申請していない d払いの加盟店向けに、更新月の 121 を送る機能が無い（以前から無い） | 未起票 |
| 2026-12-27 | R1-L1 | Low | includes/gateways/paygent/class-wc-gateway-paygent-mb.php:783 | 更新注文が定期購入の `trading_id` を引き継ぎ、100 の取引 ID が継続課金と重複する（CC を後から無効にした店） | #57 に補足 |
| 2026-12-27 | R1-L2 | Low | tests/Integration/MbStatusCompletedSaleTest.php | 親注文の完了で 121 を送ることの自動テストが無い（Subscriptions の実環境では確認済み） | 未起票 |
| 2026-12-27 | R2-L1 | Low | includes/gateways/paygent/class-wc-gateway-paygent-mb.php:1078 | 数字入りの旧接頭辞で 100 を申し込んだ更新注文は、完了ページへ戻らず、その間に設定が保存されると「自分の決済なし」と判定される | PR #60 の 8f0fb3b・3a66e79 で修正（G1-2・G2-1） |
| 2026-12-27 | G1-3 | 誤検知 | includes/gateways/paygent/class-wc-gateway-paygent-mb.php:481 | Copilot: `add_meta_data( …, true )` は引き継いだ値を置き換えないという指摘。`WC_Data::add_meta_data()` は unique のとき既存の値を消してから足すので誤り（WC 8.0.0 / 11.4.1 で確認） | 対応不要 |
| 2026-12-27 | G3-1 | Low | includes/gateways/paygent/class-wc-gateway-paygent-mb.php:1090 | 3.0.1 以前の申込で、引き継いだ番号が偶然自分の注文 ID で終わり、かつ更新注文の作成後に定期購入の値が変わっていると、親注文の決済に 101 を送り得る（親が未確定のときだけ）。直すなら親注文の `_paygent_order_id` とも比べる（PR #60） | #61 |
| 2026-12-27 | G4-1 | 誤検知 | includes/gateways/paygent/class-wc-gateway-paygent-mb.php:670 | Copilot: docomo の申込の経路で注文メタが保存されないという指摘。`mb_check_open_id()` の末尾の `save_meta_data()` で保存しており誤り（PR #60） | 対応不要 |
| 2026-12-29 | R1-X1 | Low | includes/gateways/paygent/class-wc-gateway-paygent-mb.php:1107 | WooCommerce Subscriptions の停止中は、完了処理の `is_renewal_without_own_payment()` が働かず、更新注文を完了にすると引き継いだ番号で 094 → 101 に進み得る（fix/mb-renewal-refund のレビュー。返金側は修正済み） | 未起票 |
| 2026-12-29 | R1-X2 | Low | includes/gateways/paygent/class-wc-gateway-paygent-mb.php:1014 | 管理画面で定期購入から作った保留中の親注文は、引き継いだ番号で 094 を照会する（返金の電文は 122 で、102 / 103 は送らない） | 未起票 |
| 2026-12-29 | R1-L1 | Low | includes/gateways/paygent/includes/class-wc-gateway-paygent-request.php:409 | 3.0.1 以前に au で支払った更新注文は、自分の決済 ID と引き継いだ番号の両方を 094 に送るので一致せず、理由の分からないエラーで返金できない（以前から。別の決済は取り消さない） | 対応済み（PR #64 の 1ff93a5。何も送らず、理由と手順を出して止まる） |
| 2026-12-29 | R1-L2 | Low | includes/gateways/paygent/class-wc-gateway-paygent-mb.php:481,668 | SoftBank と docomo は 120 の申込でも `_paygent_applied_order_id` を書く。#56 で更新注文に 120 を送るようにするなら、100 のときだけ書くように直す | 未起票（#56 と一緒に） |
| 2026-12-29 | R1-L3 | Low | tests/Integration/MbRefundStatusMatchTest.php | 親注文の返金が 122 に進むことの自動テストが無い（Subscriptions の実環境では確認済み） | 未起票 |
| 2026-12-29 | G1-1 | Low | includes/gateways/paygent/class-wc-gateway-paygent-mb.php:788 | Copilot: 更新注文の 100 の申込が引き継いだ `trading_id` を使い、取引 ID が以前の決済と重なる。取引 ID だけの返金は仕様上エラーになる。注文の決済 ID が、同じ取引 ID を持つ別の決済のものだと、その決済を取り消し得る（G3-1）（PR #64。2026-12-27 の R1-L1 と同じ原因） | #57 に補足済み |
| 2026-12-29 | G3-2 | Low | includes/gateways/paygent/class-wc-gateway-paygent-mb.php:668,714 | Copilot: 都度課金の申込の応答が `result = 0` で中身が空でも、申し込んだ注文として `_paygent_applied_order_id` を記録する。支払い画面へ進めるときだけ記録するほうがよい（顧客は支払えないので、返金の相手は無い。PR #64） | 未起票 |
