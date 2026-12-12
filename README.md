# BudgiePay for WooCommerce

A WordPress plugin that adds a [BudgiePay](https://budgiepay.online) payment method to WooCommerce. Customers pay in USDT or USDC, and an order is marked paid only once the transfer is final on its blockchain.

- Works with the classic and the block checkout, and with WooCommerce order storage (HPOS).
- Customers choose the coin and network: USDT on TRON, USDT on BNB Smart Chain, USDC on Polygon, plus any additional networks your business has turned on.
- Orders update from signed webhooks, and also by asking the API when the customer is on the order page, so a missed webhook does not leave an order stuck.
- Underpaid orders go on hold; expired payments cancel the order.
- A `[budgiepay_button]` shortcode for sites without WooCommerce.

## Install

1. Download **budgiepay.zip** from the [latest release](https://github.com/wallacemyem/budgiepay-woocommerce/releases/latest).
2. In WordPress go to **Plugins → Add New → Upload Plugin**, choose the zip, then **Install** and **Activate**.
3. Go to **WooCommerce → Settings → Payments → BudgiePay (USDT, USDC)**.

## Set up

1. In the BudgiePay dashboard open **API keys & webhooks**. Create an API key with `payments:read` and `payments:write` and paste it into **API key**.
2. Add a webhook endpoint with the URL shown under **Webhook signing secret** (it looks like `https://your-shop.com/wp-json/budgiepay/v1/webhook`), choose the payment events, and paste its signing secret into the plugin.
3. Choose the coins and networks to offer, tick **Enable**, and save.

## Currency

Stablecoins are charged 1:1 with no exchange rate, so the method only appears when the store currency is USD (or USDT/USDC). A $25.50 order asks for exactly 25.50 USDT or USDC. To allow another currency, filter `budgiepay_supported_currencies`, but only if your prices really are in dollars.

## What the customer sees

After placing the order the customer lands on the order-received page with the amount, the network and an **Open the payment page** button. The BudgiePay page shows the deposit address and a QR code. The order page updates itself when the payment is final, and afterwards links to the BudgiePay receipt.

## Shortcode

For a page without WooCommerce, create a payment link in the BudgiePay dashboard and add:

```
[budgiepay_button link="https://budgiepay.online/l/your-link" label="Pay with USDT"]
```

## Requirements

WordPress 6.2+, WooCommerce 7.6+, PHP 7.4+.

## License

MIT
