<?php
/**
 * The Store interface on top of Easy Digital Downloads 3. Orders are changed only through EDD's own functions
 * (edd_update_order_status, edd_set_payment_transaction_id, edd_add_note), so receipts, download access, sales
 * counts and emails work as for any other gateway.
 *
 * @license GPL-2.0-or-later
 */

namespace StegoPay\EDD;

if (!defined('ABSPATH')) {
    exit;
}

final class EddStore implements Store
{
    const META = '_stegopay_payment';
    const RATES = 'https://api.frankfurter.dev/v1/latest';   // European Central Bank reference rates, daily
    const RATE_TTL = 3600;

    /** The table that records each payment id once, so a repeated webhook can't apply it twice. */
    public static function claimTable(): string
    {
        global $wpdb;
        return $wpdb->prefix . 'stegopay_claims';
    }

    /** Creates the plugin's one table (on activation, and again if it went missing). */
    public static function install(): void
    {
        global $wpdb;
        $wpdb->query('CREATE TABLE IF NOT EXISTS `' . self::claimTable() . '` (
            `payment_id` VARCHAR(64) NOT NULL PRIMARY KEY,
            `created_at` INT UNSIGNED NOT NULL
        ) ' . $wpdb->get_charset_collate());
    }

    public function order(int $id): ?array
    {
        $o = $id > 0 ? edd_get_order($id) : false;
        if (!$o || (isset($o->type) && $o->type !== 'sale')) {
            return null;
        }
        $status = (string) $o->status;
        return [
            'id' => (int) $o->id,
            'key' => (string) $o->payment_key,
            'total' => Money::norm(self::decimal($o->total)),
            'currency' => strtoupper((string) $o->currency),
            // pending, abandoned and failed orders can still be paid (EDD's "recoverable" statuses)
            'needs_payment' => in_array($status, edd_recoverable_order_statuses(), true),
            'paid' => in_array($status, edd_get_complete_order_statuses(), true),
            'status' => (string) edd_get_status_label($status),
            'number' => (string) $o->get_number(),
        ];
    }

    public function usdRate(string $currency): ?string
    {
        if (!preg_match('/^[A-Z]{3}$/', $currency)) {
            return null;
        }
        $key = 'stegopay_edd_usd_' . strtolower($currency);
        $cached = get_transient($key);
        if (is_string($cached) && preg_match('/^\d+(\.\d+)?$/', $cached)) {
            return $cached;
        }
        $r = wp_remote_get(self::RATES . '?base=' . $currency . '&symbols=USD', ['timeout' => 8, 'redirection' => 0]);
        $j = (!is_wp_error($r) && (int) wp_remote_retrieve_response_code($r) === 200) ? json_decode((string) wp_remote_retrieve_body($r), true) : null;
        $usd = is_array($j) ? ($j['rates']['USD'] ?? null) : null;
        if (!is_numeric($usd) || (float) $usd <= 0) {
            $this->log('error', 'exchange rate lookup failed for ' . $currency);
            return null;
        }
        $rate = rtrim(rtrim(sprintf('%.8F', (float) $usd), '0'), '.');
        set_transient($key, $rate, self::RATE_TTL);
        return $rate;
    }

    public function lastPayment(int $orderId): ?array
    {
        $m = edd_get_order_meta($orderId, self::META, true);
        if (!is_array($m) || !isset($m['payment_id'], $m['amount_usd'], $m['amount'], $m['currency'], $m['created_at'])) {
            return null;
        }
        $m['created_at'] = (int) $m['created_at'];
        return $m;
    }

    public function savePayment(int $orderId, string $paymentId, string $amountUsd, string $amount, string $currency, int $now): void
    {
        edd_update_order_meta($orderId, self::META, ['payment_id' => $paymentId, 'amount_usd' => $amountUsd, 'amount' => $amount,
                                                     'currency' => $currency, 'created_at' => $now]);
    }

    public function claim(string $paymentId): bool
    {
        global $wpdb;
        // one row per payment id (primary key): of two webhooks at once, only one inserts it
        $sql = $wpdb->prepare('INSERT IGNORE INTO `' . self::claimTable() . '` (`payment_id`, `created_at`) VALUES (%s, %d)', $paymentId, time());
        $ok = $wpdb->query($sql);
        if ($ok === false) {
            self::install();   // the table went missing (plugin copied in without activation): make it and try once more
            $ok = $wpdb->query($sql);
            if ($ok === false) {
                throw new \RuntimeException('could not record the payment id: ' . $wpdb->last_error);
            }
        }
        return (int) $ok === 1;
    }

    public function unclaim(string $paymentId): void
    {
        global $wpdb;
        $wpdb->query($wpdb->prepare('DELETE FROM `' . self::claimTable() . '` WHERE `payment_id` = %s', $paymentId));
    }

    public function complete(int $orderId, string $paymentId, string $note): void
    {
        if (!edd_get_order($orderId)) {
            throw new \RuntimeException('order ' . $orderId . ' not found');
        }
        edd_set_payment_transaction_id($orderId, $paymentId);
        // runs edd_complete_purchase: receipt email, download access, sales and earnings
        edd_update_order_status($orderId, 'complete');
        $o = edd_get_order($orderId);
        if (!$o || $o->status !== 'complete') {
            throw new \RuntimeException('order ' . $orderId . ' could not be completed');
        }
        $this->note($orderId, $note);
    }

    public function hold(int $orderId, string $note): void
    {
        $o = edd_get_order($orderId);
        if (!$o) {
            throw new \RuntimeException('order ' . $orderId . ' not found');
        }
        if ($o->status !== 'on_hold') {
            edd_update_order_status($orderId, 'on_hold');
        }
        $this->note($orderId, $note);
    }

    public function note(int $orderId, string $note): void
    {
        edd_add_note(['object_id' => $orderId, 'object_type' => 'order', 'content' => $note, 'user_id' => 0]);
    }

    public function log(string $level, string $message, array $context = []): void
    {
        $line = 'Crypto payments: ' . $message . ($context ? ' ' . wp_json_encode($context) : '');
        if ($level === 'info') {
            edd_debug_log($line);
            return;
        }
        // Downloads > Tools > Logs > Payment Errors
        edd_record_gateway_error($level === 'error' ? 'Crypto payment error' : 'Crypto payment warning', $line, (int) ($context['order'] ?? 0));
    }

    /** EDD keeps amounts as floats or decimal strings ("46.000000000"): a plain decimal string. */
    private static function decimal($v): string
    {
        if (is_float($v) || is_int($v)) {
            return rtrim(rtrim(sprintf('%.8F', $v), '0'), '.');
        }
        return trim((string) $v);
    }
}
