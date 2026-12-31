<?php
/**
 * The EDD gateway: registration, settings, sending the buyer to the hosted checkout, the confirmation page, and
 * StegoPay's signed webhooks (index.php?edd-listener=cryptocurrency). Customers see the label you set
 * ("Cryptocurrency" by default); nothing they see at your store names a payment company.
 *
 * @license GPL-2.0-or-later
 */

if (!defined('ABSPATH')) {
    exit;
}

use StegoPay\EDD\Client;
use StegoPay\EDD\EddStore;
use StegoPay\EDD\Logic;

// The gateway id shows up in checkout URLs (payment-mode=, payment-confirmation=), so it names the method, not us.
const STEGOPAY_EDD_ID = 'cryptocurrency';

/** The plugin's settings, named as the shared logic expects them. Test mode follows EDD's own Test Mode. */
function stegopay_edd_options(): array
{
    $o = [];
    foreach (['live_api_key', 'live_webhook_secret', 'test_api_key', 'test_webhook_secret'] as $k) {
        $o[$k] = (string) edd_get_option('stegopay_' . $k, '');
    }
    $o['test_mode'] = edd_is_test_mode() ? 'yes' : 'no';
    $o['accept_late'] = (string) edd_get_option('stegopay_hold_late', '') === '1' ? 'no' : 'yes';
    // EDD drops unticked checkboxes, so the box is "hide": never ticked means the line shows
    $o['powered_by'] = (string) edd_get_option('stegopay_hide_powered_by', '') === '1' ? 'no' : 'yes';
    // Local tests only; Logic accepts https, or plain http to 127.0.0.1 when STEGOPAY_EDD_ALLOW_LOCAL_HTTP=1.
    $o['api_base'] = (string) apply_filters('stegopay_edd_api_base', '');
    return $o;
}

function stegopay_edd_checkout_label(): string
{
    $label = trim((string) edd_get_option('stegopay_checkout_label', ''));
    return $label !== '' ? $label : 'Cryptocurrency';
}

function stegopay_edd_webhook_url(): string
{
    return add_query_arg('edd-listener', STEGOPAY_EDD_ID, home_url('index.php'));
}

/** EDD's failed-transaction page. EDD adds a trailing slash, which breaks a plain-permalink URL (?page_id=6/). */
function stegopay_edd_failed_uri(): string
{
    $uri = edd_get_failed_transaction_uri();
    return strpos($uri, '?') !== false ? untrailingslashit($uri) : $uri;
}

// ------------------------------------------------------------------ registration and settings

add_filter('edd_payment_gateways', function ($gateways) {
    $gateways[STEGOPAY_EDD_ID] = [
        'admin_label' => 'Crypto (StegoPay)',
        'checkout_label' => stegopay_edd_checkout_label(),
        'supports' => [],
    ];
    return $gateways;
});

// Not offered at checkout until the keys for the current mode are in.
add_filter('edd_enabled_payment_gateways', function ($gateways) {
    if (isset($gateways[STEGOPAY_EDD_ID]) && !is_admin()) {
        $s = Logic::settings(stegopay_edd_options());
        if ($s['key'] === '' || $s['secret'] === '') {
            unset($gateways[STEGOPAY_EDD_ID]);
        }
    }
    return $gateways;
});

// No card form: a line saying where the buyer goes next, and the powered-by line.
add_action('edd_' . STEGOPAY_EDD_ID . '_cc_form', function () {
    $d = trim((string) edd_get_option('stegopay_description', ''));
    if ($d === '') {
        $d = 'Pay with USDT, USDC, Bitcoin and other coins. You will choose the coin on the next page.';
    }
    // then the small "Powered by StegoPay" line (fixed HTML), unless the merchant hid it
    echo '<fieldset id="edd_cryptocurrency_fields"><p class="edd-cryptocurrency-description">' . esc_html($d) . '</p>'
        . \StegoPay\EDD\Logic::poweredBy(\StegoPay\EDD\Logic::settings(stegopay_edd_options())) // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup
        . '</fieldset>';
});

add_filter('edd_settings_sections_gateways', function ($sections) {
    $sections[STEGOPAY_EDD_ID] = 'Crypto (StegoPay)';
    return $sections;
});

add_filter('edd_settings_gateways', function ($settings) {
    $settings[STEGOPAY_EDD_ID] = [
        'stegopay_intro' => [
            'id' => 'stegopay_intro',
            'name' => 'Webhook URL',
            'type' => 'descriptive_text',
            'desc' => '<code>' . esc_html(stegopay_edd_webhook_url()) . '</code><br>Set this as the webhook URL in the StegoPay dashboard and paste its signing secret below (test and live can share the URL). '
                . 'Test mode follows EDD\'s own <strong>Test Mode</strong> (Payments &gt; General): the test keys are used while it is on.',
        ],
        'stegopay_live_api_key' => ['id' => 'stegopay_live_api_key', 'name' => 'Live API key', 'type' => 'password', 'size' => 'regular',
                                    'desc' => 'Starts with stego_live_. StegoPay dashboard &gt; API keys.'],
        'stegopay_live_webhook_secret' => ['id' => 'stegopay_live_webhook_secret', 'name' => 'Live webhook secret', 'type' => 'password', 'size' => 'regular'],
        'stegopay_test_api_key' => ['id' => 'stegopay_test_api_key', 'name' => 'Test API key', 'type' => 'password', 'size' => 'regular',
                                    'desc' => 'Starts with stego_test_. No real coins move in test mode.'],
        'stegopay_test_webhook_secret' => ['id' => 'stegopay_test_webhook_secret', 'name' => 'Test webhook secret', 'type' => 'password', 'size' => 'regular'],
        'stegopay_checkout_label' => ['id' => 'stegopay_checkout_label', 'name' => 'Checkout label', 'type' => 'text', 'size' => 'regular',
                                      'std' => 'Cryptocurrency', 'desc' => 'What buyers see at checkout. Default: Cryptocurrency.'],
        'stegopay_description' => ['id' => 'stegopay_description', 'name' => 'Checkout description', 'type' => 'text', 'size' => 'large',
                                   'desc' => 'Shown under the payment method. Default: "Pay with USDT, USDC, Bitcoin and other coins. You will choose the coin on the next page."'],
        'stegopay_hold_late' => ['id' => 'stegopay_hold_late', 'name' => 'Late payments', 'type' => 'checkbox',
                                 'desc' => 'Put orders paid in full after the 30-minute price window on hold instead of completing them (the coin\'s price may have moved).'],
        'stegopay_hide_powered_by' => ['id' => 'stegopay_hide_powered_by', 'name' => 'Powered by', 'type' => 'checkbox',
                                       'desc' => 'Hide the small "Powered by StegoPay" line under the payment method at checkout (shown by default).'],
        'stegopay_notes' => [
            'id' => 'stegopay_notes',
            'name' => 'Good to know',
            'type' => 'descriptive_text',
            'desc' => 'Prices are charged in US dollars. A store in another currency is converted with the European Central Bank\'s daily rate (frankfurter.dev), cached for an hour. '
                . 'Refunds aren\'t automatic: send them from your own wallet, then mark the order refunded.',
        ],
    ];
    return $settings;
});

// ------------------------------------------------------------------ checkout

add_action('edd_gateway_' . STEGOPAY_EDD_ID, 'stegopay_edd_process_purchase');

/** Builds the pending order, starts (or reuses) its crypto payment and sends the buyer to the hosted checkout. */
function stegopay_edd_process_purchase($purchase_data)
{
    if (class_exists('\EDD\Gateways\Nonce') && !\EDD\Gateways\Nonce::verify($purchase_data)) {
        wp_die('Nonce verification has failed', 'Error', ['response' => 403]);
    }
    $back = ['payment-mode' => STEGOPAY_EDD_ID];
    $s = Logic::settings(stegopay_edd_options());
    if ($s['key'] === '' || $s['secret'] === '') {
        edd_set_error('cryptocurrency_setup', 'This payment method is not set up yet. Please choose another one.');
        edd_send_back_to_checkout($back);
        return;
    }

    $payment_data = [
        'price' => $purchase_data['price'],
        'date' => $purchase_data['date'] ?? null,
        'user_email' => $purchase_data['user_email'],
        'purchase_key' => $purchase_data['purchase_key'],
        'downloads' => $purchase_data['downloads'],
        'user_info' => $purchase_data['user_info'],
        'cart_details' => $purchase_data['cart_details'],
        'gateway' => STEGOPAY_EDD_ID,
        'status' => 'pending',
    ];
    if ($payment_data['date'] === null) {
        unset($payment_data['date']);
    }
    $order_id = edd_build_order($payment_data);
    if (!$order_id) {
        edd_record_gateway_error('Crypto payment error', 'Order creation failed before sending the buyer to the crypto checkout.');
        edd_set_error('cryptocurrency_order', 'Your order could not be created. Please try again.');
        edd_send_back_to_checkout($back);
        return;
    }
    // EDD 3.7.2+: a discount whose uses ran out fails the order and tells the buyer.
    if (class_exists('\EDD\Discounts\OrderValidation') && method_exists('\EDD\Discounts\OrderValidation', 'refuse_unclaimed')
        && \EDD\Discounts\OrderValidation::refuse_unclaimed($order_id)) {
        edd_send_back_to_checkout($back);
        return;
    }
    EDD()->session->set('edd_resume_payment', $order_id);

    $order = edd_get_order($order_id);
    $return = ['payment-confirmation' => STEGOPAY_EDD_ID, 'payment-id' => $order_id];
    if ($order && method_exists($order, 'get_receipt_hash')) {
        // with the hash the confirmation page finds the order even in another browser session
        $return['order'] = $order->get_receipt_hash();
        $return['id'] = $order_id;
    }
    try {
        $url = Logic::startPayment((int) $order_id, [
            'success' => add_query_arg($return, edd_get_confirmation_page_uri()),
            'cancel' => add_query_arg('payment-id', $order_id, stegopay_edd_failed_uri()),
        ], $s, new Client($s['api'], $s['key']), new EddStore(), time());
    } catch (\RuntimeException $e) {
        edd_set_error('cryptocurrency', $e->getMessage());
        edd_send_back_to_checkout($back);
        return;
    }
    $host = (string) wp_parse_url($url, PHP_URL_HOST);
    add_filter('allowed_redirect_hosts', function ($hosts) use ($host) {
        $hosts[] = $host;
        return $hosts;
    });
    edd_redirect($url);
}

// Back from the hosted checkout: empty the cart, and show "processing" until the webhook completes the order.
add_filter('edd_payment_confirm_' . STEGOPAY_EDD_ID, function ($content) {
    $order_id = isset($_GET['payment-id']) ? absint($_GET['payment-id']) : 0;
    $order = $order_id ? edd_get_order($order_id) : false;
    if (!$order) {
        return $content;
    }
    $session = edd_get_purchase_session();
    $session_ok = is_array($session) && !empty($session['purchase_key']) && hash_equals((string) $order->payment_key, (string) $session['purchase_key']);
    $hash = isset($_GET['order']) ? sanitize_text_field(wp_unslash($_GET['order'])) : '';
    $hash_ok = $hash !== '' && method_exists($order, 'is_receipt_hash_valid') && $order->is_receipt_hash_valid($hash);
    if (!$session_ok && !$hash_ok) {
        return $content;
    }
    if (!$session_ok) {
        edd_set_purchase_session(['purchase_key' => $order->payment_key]);
    }
    edd_empty_cart();
    if (in_array($order->status, ['pending', 'abandoned', 'failed'], true)) {
        ob_start();
        edd_get_template_part('payment', 'processing');
        return ob_get_clean();
    }
    return $content;
});

// ------------------------------------------------------------------ webhooks

add_action('init', function () {
    if (!isset($_GET['edd-listener']) || strtolower((string) $_GET['edd-listener']) !== STEGOPAY_EDD_ID) {
        return;
    }
    stegopay_edd_webhook();
});

/** StegoPay's signed webhooks. Answers 2xx once handled; anything else is retried by StegoPay. */
function stegopay_edd_webhook()
{
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
        status_header(405);
        exit;
    }
    $raw = (string) file_get_contents('php://input');
    $ts = isset($_SERVER['HTTP_X_STEGO_TIMESTAMP']) ? (string) wp_unslash($_SERVER['HTTP_X_STEGO_TIMESTAMP']) : null;
    $sig = isset($_SERVER['HTTP_X_STEGO_SIGNATURE']) ? (string) wp_unslash($_SERVER['HTTP_X_STEGO_SIGNATURE']) : null;
    $now = time();
    try {
        $s = Logic::webhookMode(stegopay_edd_options(), $raw, $ts, $sig, $now);
        if ($s === null) {
            list($code, $text) = [401, 'bad signature'];
        } else {
            list($code, $text) = Logic::webhook($raw, $ts, $sig, $s, new Client($s['api'], $s['key']), new EddStore(), $now);
        }
    } catch (\Throwable $e) {
        edd_record_gateway_error('Crypto payment error', 'Crypto payments: webhook failed: ' . $e->getMessage());
        list($code, $text) = [500, 'error'];
    }
    status_header($code);
    nocache_headers();
    header('Content-Type: text/plain; charset=utf-8');
    echo esc_html($text);
    exit;
}
