=== start | How it works, getting the keys, testing them, safety, go-live checklist
- Step 1: Products come in. ResellerBrain products, photos, prices and stock come to your website.
- Step 2: You set the price. You choose your own selling price.
- Step 3: A customer orders. Your website sends the order to ResellerBrain by itself.
- Step 4: We deliver. The product is sent, the courier collects the money, and your profit is added to your ResellerBrain account.

Keys: sign in to ResellerBrain, open My Website (API) at /app/my-website, type the store name and save. The page shows the API Key, API Secret and Webhook Signing Secret. A developer keeps them in the server's settings (for example .env).

Base address: https://apidropship.resellerbrain.com/public/api/partner/v1
Send X-RB-API-KEY and X-RB-API-SECRET as headers with every request, only from a server. Never put them in the browser, JavaScript, a theme or a mobile app. Never paste them in a chat, also not in Claude. A new secret can be made on the My Website page; the old one stops at once.

Test the keys:
```
curl "https://apidropship.resellerbrain.com/public/api/partner/v1/auth/verify" \
  -H "Accept: application/json" \
  -H "X-RB-API-KEY: rb_live_pk_..." \
  -H "X-RB-API-SECRET: rb_live_sk_..."
```

Before going live:
- The keys are only on the server and /auth/verify answers with the store name.
- Customers never see admin_price (the wholesale price).
- The checkout shows the same delivery charge as ResellerBrain.
- order_number is saved with each order, and 409 is not treated as an error.
- Prices and stock are refreshed every 15 to 30 minutes.
- There is no test mode: every order is real. Agree on a test order with ResellerBrain first.

Words:
- API: The way two websites talk to each other.
- API Key: It says which store you are, like a username.
- API Secret: The password of your store. Keep it private.
- Server: The computer behind the website that customers do not see. The keys stay there.
- Webhook: ResellerBrain tells your website by itself when something changes.
- Sync: Keeping prices and stock the same in both places.
- admin_price: Your buying price (wholesale). Do not show it to customers.
- COD: Cash on delivery: the customer pays when the parcel arrives.

=== website_types | Can my website connect? Steps for custom sites, WordPress/WooCommerce, Shopify, Wix, HTML/React only, or no website; also selling own products
## Custom built (Laravel, PHP, Node.js, Python...)
Yes. It can be written in any language.
The shop owner:
- Save your store name on the My Website page. It makes your API Key and Secret.
- Give the keys and the link of this page only to a developer you trust.
The developer:
- Put both keys in the server's .env file and test them with /auth/verify.
- Add fields for our product id and variant id to your products table, then import the products.
- Refresh prices and stock every 15 to 30 minutes.
- When an order is confirmed, send it from the server to /orders/create and save our order_number.
- Use a webhook for the status, or ask /orders/{number}/status.

## WordPress / WooCommerce
Yes. We have no ready plugin yet, so a developer makes a small one.
The shop owner:
- Save your store name on the My Website page. It makes your API Key and Secret.
- Give the keys and the link of this page only to a developer you trust.
The developer:
- Put both keys in wp-config.php, not in the theme.
- Import the products. Save _rb_product_id and _rb_variant_id as meta on each product or variation.
- Refresh prices and stock with WP-Cron or the server's cron.
- Send the order when it becomes Processing, as in the code below.
- Use cash on delivery for our products and set the same delivery charge.

## Shopify
Yes, but a developer has to make a custom app and a small server.
The shop owner:
- Save your store name on the My Website page. It makes your API Key and Secret.
- Give the keys and the link of this page only to a developer you trust.
- Turn on cash on delivery in Shopify.
The developer:
- Keep the ResellerBrain keys on the server, never in the theme's Liquid or JavaScript.
- Create the products with the Shopify Admin API and save our ids in metafields.
- Receive Shopify's new order webhook on the server, check it, then send the order to /orders/create.
- Refresh prices and stock on a schedule.

## Wix or another website builder
It depends. It works if the builder can run server code. If not, you need a small separate server.
The shop owner:
- Ask the builder's support: “Can I send requests to an outside API from the server?”
- Save your store name on the My Website page. It makes your API Key and Secret.
- Give the keys and the link of this page only to a developer you trust.
The developer:
- Keep the keys in the builder's secret settings, not in the page code.
- If it can not run server code, put a small server in between.
- Then add products, orders and status as described in the guide below.

## Only HTML or React, no server
Not directly. It needs a small server first, because anyone can read keys that are in the browser.
The shop owner:
- Save your store name on the My Website page. It makes your API Key and Secret.
- Give the keys and the link of this page only to a developer you trust.
The developer:
- Make a small server or a serverless function and keep the keys there.
- The website talks only to your server, and the server talks to ResellerBrain.
- Work out prices and totals on the server. Do not trust a price that comes from the browser.
- Never send admin_price to the browser.

## I have no website yet
You can get a website from ResellerBrain. Then you do not need your own developer.
The shop owner:
- Sign in to ResellerBrain and open the Get Ecommerce Website page.
- Talk to us at the number on this page.

## Also selling own products
- Your own products stay as they are. Send us only the ResellerBrain products of an order.
- If a customer buys both kinds together, there are two parcels and two delivery charges. Say so at checkout.
- Use only cash on delivery for our products. If you take the money online, the courier will ask for it again.

=== questions | Common questions and answers
## Before you start
Q: Someone else built my website. Can I connect it?
A: Yes. It does not matter who built it. It only needs a server that can send requests.
Q: I can not code. Can I do it myself?
A: You can make the keys, but a developer has to connect them. Send them the link of this page.
Q: Is there a ready plugin for WordPress or Shopify?
A: Not yet. A developer adds the connection with this guide.
Q: I have two websites. Can I connect both?
A: One account has one set of keys and one webhook address. Both servers can use the same keys, but their order numbers must differ (for example A-1001 and B-1001).

## Products and prices
Q: Can I sell at my own price?
A: Yes, but not below admin_price. The price must also cover the 1% COD charge.
Q: Do I have to take all products?
A: No. Import only the ones you want to sell.
Q: What if a product is sold out?
A: The order is refused and the answer says why. So refresh the stock regularly.

## Orders and delivery
Q: What if the customer pays online?
A: Turn online payment off for our products. The courier always collects the full amount, so the customer would pay twice.
Q: How much is the delivery charge?
A: ৳70 in Dhaka and ৳130 elsewhere. Send the district in English (Dhaka), or ৳130 is used.
Q: Is a deposit needed?
A: Until you have 5 completed orders, each order needs a deposit equal to its delivery charge. It is your money, not an extra cost for the customer.
Q: How do I cancel or change an order?
A: This is not possible through the API. Contact ResellerBrain quickly.
Q: What if the same order is sent twice?
A: With the same external_order_id, no second order is made.

## Problems and safety
Q: An order from my website is not in ResellerBrain. Why?
A: Ask the developer to read the message in the API's answer. Common reasons: a wrong key, no stock, a price too low, or no phone or address.
Q: It worked before and suddenly stopped. What now?
A: Check that the connection is on in My Website. After making a new Secret, change it on the server too. If it still fails, tell us.
Q: What if someone else sees my Secret?
A: Make a new one on the My Website page at once. The old one stops immediately. Do this too when you change developers.
Q: Is there a test mode?
A: No, every order is real. Tell us before you send a test order, so it can be cancelled.

=== products | For developers: categories, products, stock, variants
GET /categories: all categories in one list; parent_id 0 is a top category.

GET /products: products that can be ordered, latest change first. Parameters: page, per_page (default 24, at most 100), search (name words or SKU), category_id, in_stock_only (default 1; 0 also gives products without stock), updated_after (UTC, for example 2026-12-27 06:00:00).

Answer:
```
{
  "status": "success",
  "message": "Products retrieved successfully",
  "data": {
    "current_page": 1,
    "per_page": 24,
    "total": 310,
    "last_page": 13,
    "products": [
      {
        "id": 494,
        "available": true,
        "name": "Rice Cooker 1.8L",
        "slug": "rice-cooker-18l",
        "sku": "p494v63",
        "admin_price": 750,
        "suggested_price": 975,
        "max_resell_price": 1125,
        "current_stock": 20,
        "in_stock": true,
        "min_qty": 1,
        "weight": 1.5,
        "primary_image_url": "https://.../cooker.jpg",
        "gallery_images": [
          "https://.../cooker.jpg",
          "https://.../cooker-2.jpg"
        ],
        "description": "<p>...</p>",
        "category": {
          "id": 12,
          "name": "Kitchen",
          "slug": "kitchen"
        },
        "variants": [
          {
            "id": 881,
            "attribute_id": 3,
            "attribute": "Color",
            "value": "Red",
            "color_code": "#ff0000",
            "stock": 8,
            "is_active": true
          }
        ],
        "updated_at": "2026-12-27T06:00:00+00:00"
      }
    ]
  }
}
```

admin_price is what the dropshipper pays: never show it to customers. suggested_price is a selling price to start with, max_resell_price the highest recommended one. Send variants[].id as attribute_id in an order. attributes is an older copy of variants.

GET /products?ids=494,501: check up to 100 products you already have. Hide the ones in unavailable_ids.

GET /products/{id}: one product by id or SKU, 404 when it is not on sale.

=== orders | For developers: sending an order, every field, PHP and Node.js code, order status
POST /orders/create, after the customer confirmed the order.

Body:
```
{
  "external_order_id": "WEB-1001",
  "customer_name": "Rahim Uddin",
  "customer_phone": "01700000000",
  "shipping_address": "House 1, Road 2, Jashore Sadar",
  "district": "Jashore",
  "note": "Call before delivery",
  "pay_advance_from_wallet": false,
  "items": [
    {
      "product_id": 494,
      "quantity": 1,
      "selling_price": 1000,
      "attribute_id": 881
    }
  ]
}
```

- external_order_id (required): the shop's own order number, letters, numbers, dot, dash, underscore, at most 100. Different for every order of this account.
- customer_name (at most 191), customer_phone (20), shipping_address (500): required.
- district: in English, for example Dhaka or Jashore. Without it, or in Bangla, the outside-Dhaka charge is used.
- zone, area (100 each), note (500): optional.
- pay_advance_from_wallet: true takes the deposit from the dropshipper's wallet, if one is needed.
- items (1 to 50): product_id, quantity (not more than the stock), selling_price for one piece without delivery and not below admin_price, attribute_id when the product has variants.

Answer 201:
```
{
  "status": "success",
  "message": "Order received and successfully queued for fulfillment in ResellerBrain",
  "data": {
    "order_number": "ORD-P7-20261227-AB12C",
    "external_order_id": "WEB-1001",
    "status": "Pending",
    "customer_name": "Rahim Uddin",
    "delivery_charge": 130,
    "total_cod": 1130,
    "cod_fee": 11.3,
    "reseller_profit": 238.7,
    "advance_required": true,
    "advance_amount": 130,
    "advance_status": "pending",
    "items_count": 1,
    "created_at": "2026-12-27T06:00:00+00:00"
  }
}
```

Safe to try again: the same external_order_id never makes a second order.

Answer 409:
```
{
  "status": "failed",
  "message": "Order with external_order_id [WEB-1001] was already received.",
  "errors": {
    "order_number": "ORD-P7-20261227-AB12C",
    "status": "Pending"
  }
}
```

PHP:
```
<?php
$ch = curl_init('https://apidropship.resellerbrain.com/public/api/partner/v1/orders/create');
curl_setopt_array($ch, [
    CURLOPT_POST => true,
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_TIMEOUT => 20,
    CURLOPT_HTTPHEADER => [
        'Accept: application/json',
        'Content-Type: application/json',
        'X-RB-API-KEY: ' . getenv('RB_API_KEY'),
        'X-RB-API-SECRET: ' . getenv('RB_API_SECRET'),
    ],
    CURLOPT_POSTFIELDS => json_encode($order), // the body shown above
]);
$answer = json_decode(curl_exec($ch), true);
$code = curl_getinfo($ch, CURLINFO_HTTP_CODE);

if ($code === 201) {
    $number = $answer['data']['order_number'];
} elseif ($code === 409) {
    $number = $answer['errors']['order_number']; // already received: not an error
} else {
    error_log('ResellerBrain: ' . ($answer['message'] ?? "HTTP $code"));
}
```

Node.js:
```
const response = await fetch("https://apidropship.resellerbrain.com/public/api/partner/v1/orders/create", {
  method: "POST",
  headers: {
    Accept: "application/json",
    "Content-Type": "application/json",
    "X-RB-API-KEY": process.env.RB_API_KEY,
    "X-RB-API-SECRET": process.env.RB_API_SECRET,
  },
  body: JSON.stringify(order), // the body shown above
});
const answer = await response.json();

let number;
if (response.status === 201) number = answer.data.order_number;
else if (response.status === 409) number = answer.errors.order_number; // already received: not an error
else console.error("ResellerBrain:", answer.message, answer.errors);
```

GET /orders/{order_number}/status: works with the ResellerBrain number or external_order_id.

Answer:
```
{
  "status": "success",
  "message": "Order status retrieved successfully",
  "data": {
    "order_number": "ORD-P7-20261227-AB12C",
    "status_id": 1,
    "status_name": "Pending",
    "status_type": "pending",
    "payment_status": "unpaid",
    "customer_name": "Rahim Uddin",
    "customer_phone": "01700000000",
    "subtotal": 1000,
    "shipping_fee": 130,
    "total": 1130,
    "reseller_profit": 238.7,
    "courier": null,
    "items_count": 1,
    "created_at": "2026-12-27T06:00:00+00:00",
    "updated_at": "2026-12-27T06:00:00+00:00"
  }
}
```

courier is null until the parcel is booked, then it has consignment_id, tracking_code, delivery_fee and total_fee. New status names can be added. Orders can not be changed or cancelled through the API.

=== woocommerce_code | For developers: WordPress/WooCommerce plugin code that sends orders
A starting point that must be tested on a copy of the shop first. Each ResellerBrain product or variation needs the meta _rb_product_id (and _rb_variant_id).

Plugin:
```
<?php
/* Plugin Name: ResellerBrain Orders
   In wp-config.php: define('RB_API_KEY', '...'); define('RB_API_SECRET', '...');
   A starting point: test it on a copy of your shop first. */
if (!defined('ABSPATH')) exit;

add_action('woocommerce_order_status_processing', 'rb_send_order');

function rb_send_order($order_id) {
    $order = wc_get_order($order_id);
    if (!$order || $order->get_meta('_rb_order_number')) return; // already sent

    $items = [];
    foreach ($order->get_items() as $item) {
        $product = $item->get_product(); // the variation, if one was chosen
        if (!$product) continue;
        $rb_id = $product->get_meta('_rb_product_id');
        if (!$rb_id) continue; // your own product: not sent to ResellerBrain
        $line = [
            'product_id' => (int) $rb_id,
            'quantity' => (int) $item->get_quantity(),
            'selling_price' => round((float) $item->get_total() / $item->get_quantity(), 2),
        ];
        $variant = $product->get_meta('_rb_variant_id');
        if ($variant) $line['attribute_id'] = (int) $variant;
        $items[] = $line;
    }
    if (!$items) return;

    if ($order->get_payment_method() !== 'cod') {
        $order->add_order_note('Not sent to ResellerBrain: only cash on delivery is possible.');
        return;
    }

    // WooCommerce saves the district as a code such as BD-13. ResellerBrain needs the name, and Dhaka in English.
    $code = $order->get_shipping_state() ?: $order->get_billing_state();
    $districts = WC()->countries->get_states('BD') ?: [];
    $address = $order->get_shipping_address_1()
        ? [$order->get_shipping_address_1(), $order->get_shipping_address_2(), $order->get_shipping_city()]
        : [$order->get_billing_address_1(), $order->get_billing_address_2(), $order->get_billing_city()];

    $response = wp_remote_post('https://apidropship.resellerbrain.com/public/api/partner/v1/orders/create', [
        'timeout' => 20,
        'headers' => [
            'Accept' => 'application/json',
            'Content-Type' => 'application/json',
            'X-RB-API-KEY' => RB_API_KEY,
            'X-RB-API-SECRET' => RB_API_SECRET,
        ],
        'body' => wp_json_encode([
            'external_order_id' => 'WC-' . $order->get_id(),
            'customer_name' => trim($order->get_shipping_first_name() . ' ' . $order->get_shipping_last_name()) ?: $order->get_formatted_billing_full_name(),
            'customer_phone' => $order->get_billing_phone(),
            'shipping_address' => implode(', ', array_filter($address)),
            'district' => $code === 'BD-13' ? 'Dhaka' : ($districts[$code] ?? $code),
            'items' => $items,
        ]),
    ]);

    $status = (int) wp_remote_retrieve_response_code($response);
    $answer = json_decode(wp_remote_retrieve_body($response), true);
    $number = $status === 201 ? $answer['data']['order_number'] : ($status === 409 ? $answer['errors']['order_number'] : null);

    if ($number) {
        $order->update_meta_data('_rb_order_number', $number);
        $order->save();
        $order->add_order_note("Sent to ResellerBrain: $number");
    } else {
        $order->add_order_note('ResellerBrain did not take the order: ' . ($answer['message'] ?? 'no answer. Please send it again.'));
    }
}
```

=== webhooks | For developers: messages about status and product changes, checking the signature
Optional. Save a Webhook URL on the My Website page; the test button there sends an event named ping.

Order status changed:
```
{
  "event": "order.status_changed",
  "timestamp": "2026-12-27T09:30:00+00:00",
  "store_id": 7,
  "data": {
    "order_number": "ORD-P7-20261227-AB12C",
    "external_order_id": "WEB-1001",
    "status_id": 10,
    "status_name": "Delivered",
    "status_type": "delivered",
    "payment_status": "unpaid",
    "updated_at": "2026-12-27T09:30:00+00:00"
  }
}
```

Product changed (get the product again to see price and stock):
```
{
  "event": "product.updated",
  "timestamp": "2026-12-27T09:30:00+00:00",
  "store_id": 7,
  "data": {
    "product_id": 494,
    "available": true,
    "updated_at": "2026-12-27T09:30:00+00:00"
  }
}
```

X-RB-Signature is the HMAC-SHA256 (hex) of the raw body, made with the Webhook Signing Secret.

PHP:
```
<?php
$body = file_get_contents('php://input'); // the raw body, before json_decode
$sent = $_SERVER['HTTP_X_RB_SIGNATURE'] ?? '';
$ours = hash_hmac('sha256', $body, getenv('RB_WEBHOOK_SECRET'));

if (!hash_equals($ours, $sent)) {
    http_response_code(401);
    exit;
}

$event = json_decode($body, true);
http_response_code(200); // answer within 5 seconds, do slow work later
```

Node.js:
```
import crypto from "node:crypto";
import express from "express";

const app = express();

app.post("/webhooks/resellerbrain", express.raw({ type: "application/json" }), (req, res) => {
  const ours = crypto.createHmac("sha256", process.env.RB_WEBHOOK_SECRET).update(req.body).digest();
  const sent = Buffer.from(req.get("X-RB-Signature") || "", "hex");
  if (sent.length !== ours.length || !crypto.timingSafeEqual(sent, ours)) return res.sendStatus(401);

  const event = JSON.parse(req.body);
  res.sendStatus(200); // answer within 5 seconds, do slow work later
});
```

Answer 200 within 5 seconds. A message that fails is not sent again, so also check products and open orders every 15 to 30 minutes.

=== money | Delivery charge, COD charge, deposit, profit example
- Cash on delivery only: the courier collects total_cod. Do not send orders already paid online, or the customer pays twice.
- Delivery charge: ৳70 inside Dhaka, ৳130 elsewhere. ResellerBrain sets it.
- COD charge: 1% of the total, from the dropshipper's profit.
- Deposit: until 5 completed orders, each order needs a deposit equal to its delivery charge. It is the dropshipper's money, not an extra cost for the customer.
- Example outside Dhaka: selling price ৳1,000 + delivery ৳130 = customer pays ৳1,130. Minus wholesale ৳750, delivery ৳130 and COD ৳11.30 = profit ৳238.70.

=== errors | Error codes and what to do
- 401: a key is missing or wrong. Check both headers; after making a new secret, change it on the server too.
- 403: the connection is switched off on the My Website page, or the dropshipper's account is not active.
- 404: product or order not found. Hide the product, or check the number.
- 409: this external_order_id was already received. Save the order number from errors; do not send a new order.
- 422: something in the order is wrong: missing field, no stock, price too low, or not enough wallet balance for the deposit. Read message and errors.
- 500: a problem at ResellerBrain. Wait a little and send the same order again.
