# Adding a payment gateway

PressPaywall sends each currency to one gateway, chosen under **Settings → Payment Gateways → Payment Gateway per Currency**. Stripe, PayPal, Paystack and Flutterwave are built in. You can add any other gateway, such as Monnify, Squad or Zest, as a small add-on plugin. Once it is registered, it appears in the Naira and US dollar lists for the currencies it supports.

An add-on does four things. The examples below use `squad`.

## 1. Register the gateway

```php
add_filter( 'presspaywall_payment_gateways', function ( $gateways, $settings ) {
	$gateways['squad'] = array(
		'label'      => 'Squad',
		'currencies' => array( 'NGN', 'USD' ), // Only list the currencies your merchant account can collect.
		'configured' => ! empty( $settings['squad_public_key'] ) && ! empty( $settings['squad_secret_key'] ),
	);
	return $gateways;
}, 10, 2 );
```

- `configured` should be true only when the keys are present. The checkout hides a gateway that isn't configured, and the settings page shows a warning.
- The add-on stores its own keys, either in its own option or in `presspaywall_settings`.
- Add-ons can't replace the built-in gateways.

## 2. Draw the checkout button

```php
add_action( 'presspaywall_checkout_button', function ( $gateway, $args ) {
	if ( 'squad' !== $gateway ) {
		return;
	}
	// $args: context ('b2c' | 'b2b-upgrade'), label (button text), currency (the reader's currency).
	printf( '<button type="button" class="presspaywall-btn presspaywall-btn-block squad-pay">%s via Squad</button>', esc_html( $args['label'] ) );
}, 10, 2 );
```

PressPaywall wraps the button in `<div data-ap-gateway="squad">` and shows it only for currencies routed to Squad.

## 3. Start the payment and confirm it in the browser

Always get the amount and reference from the server. Never compute them in the browser.

```js
jQuery(document).on('click', '.squad-pay', function () {
	var tier = jQuery('#ap_selected_tier').val() || 'monthly';
	var coupon = (jQuery('#ap_coupon_code_input').val() || '').trim();
	var currency = jQuery('#ap_pricing_currency_select').val() || '';
	presspaywallStartPayment('squad', tier, coupon, currency).then(function (pp) {
		// pp = { reference, amount, currency }. Open the gateway's popup with exactly these values;
		// pp.reference must be the gateway's transaction reference.
		// ...then, when the popup reports success:
		presspaywallCompletePayment('squad', pp.reference).catch(alert);
	}, alert);
});
```

`presspaywallCompletePayment` asks the server to verify the payment, as described in step 4. When verification passes, PressPaywall activates the plan and sends the reader back to the article they were reading.

## 4. Verify on the server

PressPaywall only activates a plan after your add-on confirms the payment with the gateway's API, using the secret key:

```php
add_filter( 'presspaywall_verify_squad_payment', function ( $result, $reference ) {
	// Call the gateway's "verify transaction" API for $reference with the secret key.
	// Return a WP_Error on failure, or for a successful payment:
	return array( 'amount' => 59999.00, 'currency' => 'NGN' ); // In major units (naira or dollars), not kobo or cents.
}, 10, 2 );
```

PressPaywall then checks three things before activating the plan:
- the reference was issued to this reader for this gateway;
- the currency is right for the reader's country;
- the amount covers the price.

Each payment is applied only once.

### Webhook (recommended)

A webhook confirms the payment even if the reader closes the popup before it finishes. Register a REST route, check the gateway's signature, and then call:

```php
$status = PressPaywall_Gateways::confirm_gateway_payment( 'squad', $reference, $amount_in_major_units, $currency );
// 'success', or 'already_processed' when the browser got there first. Other values are logged on the
// payments review list for the site owner.
```

Respond with HTTP 200 once the signature is valid, even when `$status` is not `success`; otherwise the gateway keeps retrying.
