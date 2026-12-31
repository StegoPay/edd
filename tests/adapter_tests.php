<?php
/**
 * EddStore against stand-ins for the EDD and WordPress functions it calls, and a $wpdb on in-memory SQLite for the
 * claims table (created from the plugin's own CREATE TABLE).
 */

use StegoPay\EDD\{Client, EddStore, Logic};

/** $wpdb with the few methods EddStore uses, on SQLite. */
final class FakeWpdb
{
    public $prefix = 'wp_';
    public $last_error = '';
    public $pdo;
    public $queries = [];
    public $dead = false;
    public function __construct()
    {
        $this->pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    }
    public function get_charset_collate() { return 'DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_520_ci'; }
    public function prepare($sql, ...$args)
    {
        $i = 0;
        return preg_replace_callback('/%[sd]/', function ($m) use (&$i, $args) {
            $v = $args[$i++];
            return $m[0] === '%d' ? (string) (int) $v : "'" . str_replace("'", "''", (string) $v) . "'";
        }, $sql);
    }
    public function query($sql)
    {
        $this->queries[] = $sql;
        if ($this->dead) {
            $this->last_error = 'MySQL server has gone away';
            return false;
        }
        $sql = str_replace('INSERT IGNORE', 'INSERT OR IGNORE', $sql);
        $sql = preg_replace('/\)\s*DEFAULT CHARACTER SET \w+ COLLATE \w+\s*$/', ')', $sql);
        try {
            $n = $this->pdo->exec($sql);
            $this->last_error = '';
            return $n;
        } catch (PDOException $e) {
            $this->last_error = $e->getMessage();
            return false;
        }
    }
    public function count(): int { return (int) $this->pdo->query('SELECT COUNT(*) FROM wp_stegopay_claims')->fetchColumn(); }
}

final class FakeEddOrder
{
    public $id, $type = 'sale', $status = 'pending', $total = 46.0, $currency = 'EUR', $payment_key = 'a1b2c3d4e5f6a7b8c9d0e1f2a3b4c5d6', $number = '';
    public function get_number() { return $this->number !== '' ? $this->number : (string) $this->id; }
}

/** What the stand-in EDD/WordPress functions read and write. */
final class EddWorld
{
    public $orders = [];
    public $meta = [];
    public $txids = [];        // order => transaction id
    public $statusCalls = [];  // [order, status]
    public $notes = [];        // [order, content]
    public $errors = [];       // [title, message, parent]
    public $debug = [];
    public $transients = [];
    public $http = [];         // urls fetched
    public $httpAnswer = [200, '{"amount":1.0,"base":"EUR","date":"2026-12-30","rates":{"USD":1.0597}}'];
    public $statusFails = false;
}

$GLOBALS['edd'] = new EddWorld();
function edd(): EddWorld { return $GLOBALS['edd']; }

function edd_get_order($id) { return isset(edd()->orders[$id]) ? clone edd()->orders[$id] : false; }
function edd_recoverable_order_statuses() { return ['pending', 'abandoned', 'failed']; }
function edd_get_complete_order_statuses() { return ['publish', 'complete', 'completed', 'partially_refunded', 'revoked', 'refunded']; }
function edd_get_status_label($s) { return ['pending' => 'Pending', 'complete' => 'Completed', 'on_hold' => 'On Hold', 'failed' => 'Failed', 'revoked' => 'Revoked', 'processing' => 'Processing'][$s] ?? ucfirst($s); }
function edd_get_order_meta($id, $key, $single) { return edd()->meta[$id][$key] ?? ''; }
function edd_update_order_meta($id, $key, $value) { edd()->meta[$id][$key] = $value; return true; }
function edd_set_payment_transaction_id($id, $tx) { edd()->txids[$id] = $tx; return true; }
function edd_update_order_status($id, $status)
{
    edd()->statusCalls[] = [$id, $status];
    if (edd()->statusFails || !isset(edd()->orders[$id]) || edd()->orders[$id]->status === $status) {
        return false;
    }
    edd()->orders[$id]->status = $status;
    return true;
}
function edd_add_note($data) { edd()->notes[] = [$data['object_id'], $data['content'], $data['object_type']]; return count(edd()->notes); }
function edd_debug_log($m) { edd()->debug[] = $m; }
function edd_record_gateway_error($title, $message, $parent = 0) { edd()->errors[] = [$title, $message, $parent]; }
function get_transient($k) { return edd()->transients[$k][0] ?? false; }
function set_transient($k, $v, $ttl) { edd()->transients[$k] = [$v, $ttl]; return true; }
function wp_remote_get($url, $args) { edd()->http[] = [$url, $args]; return edd()->httpAnswer === null ? new WP_Error() : edd()->httpAnswer; }
final class WP_Error {}
function is_wp_error($v) { return $v instanceof WP_Error; }
function wp_remote_retrieve_response_code($r) { return $r[0]; }
function wp_remote_retrieve_body($r) { return $r[1]; }
function wp_json_encode($v) { return json_encode($v); }

function eddWorld(array $order = []): EddStore
{
    global $wpdb;
    $GLOBALS['edd'] = new EddWorld();
    $wpdb = new FakeWpdb();
    EddStore::install();
    $o = new FakeEddOrder();
    $o->id = 7;
    foreach ($order as $k => $v) { $o->$k = $v; }
    edd()->orders[7] = $o;
    return new EddStore();
}

// ------------------------------------------------------------------ adapter tests

t('edd order(): a pending EUR order, its purchase key and number', function () {
    $st = eddWorld(['number' => 'EDD-0007']);
    eq($st->order(7), ['id' => 7, 'key' => 'a1b2c3d4e5f6a7b8c9d0e1f2a3b4c5d6', 'total' => '46.00', 'currency' => 'EUR',
                       'needs_payment' => true, 'paid' => false, 'status' => 'Pending', 'number' => 'EDD-0007']);
});
t('edd order(): totals as EDD stores them (float, int, "46.000000000"), rounded half-up to cents', function () {
    foreach ([[46.0, '46.00'], [46, '46.00'], ['46.000000000', '46.00'], ['19.995000000', '20.00'], [0.1 + 0.2, '0.30']] as list($in, $out)) {
        eq(eddWorld(['total' => $in])->order(7)['total'], $out, var_export($in, true));
    }
    eq(eddWorld(['currency' => 'usd'])->order(7)['currency'], 'USD');
});
t('edd order(): pending, abandoned and failed can be paid; complete/revoked are paid; on hold and processing are neither', function () {
    foreach ([['pending', true, false], ['abandoned', true, false], ['failed', true, false], ['complete', false, true],
              ['revoked', false, true], ['partially_refunded', false, true], ['on_hold', false, false], ['processing', false, false]] as list($s, $needs, $paid)) {
        $o = eddWorld(['status' => $s])->order(7);
        eq([$o['needs_payment'], $o['paid']], [$needs, $paid], $s);
    }
});
t('edd order(): unknown ids, id 0 and refund records are not orders', function () {
    $st = eddWorld();
    eq([$st->order(8), $st->order(0)], [null, null]);
    eq(eddWorld(['type' => 'refund'])->order(7), null);
});
t('edd usdRate(): fetched once from the ECB source, cached for an hour', function () {
    $st = eddWorld();
    eq($st->usdRate('EUR'), '1.0597');
    eq(edd()->http[0][0], 'https://api.frankfurter.dev/v1/latest?base=EUR&symbols=USD');
    eq(edd()->http[0][1]['redirection'], 0);
    eq(edd()->transients['stegopay_edd_usd_eur'], ['1.0597', 3600]);
    edd()->httpAnswer = [200, '{"rates":{"USD":2}}'];
    eq([$st->usdRate('EUR'), count(edd()->http)], ['1.0597', 1]);
});
t('edd usdRate(): errors, non-200s and odd bodies give no rate and a logged error; bad codes are not fetched', function () {
    $st = eddWorld();
    foreach ([null, [500, '{"rates":{"USD":1.1}}'], [200, 'x'], [200, '{"rates":{"USD":-1}}'], [200, '{}']] as $a) {
        edd()->httpAnswer = $a;
        eq($st->usdRate('GBP'), null);
    }
    eq(count(edd()->errors), 5);
    eq(edd()->errors[0][0], 'Crypto payment error');
    $n = count(edd()->http);
    eq([$st->usdRate('gbp'), $st->usdRate('GB'), count(edd()->http)], [null, null, $n]);
});
t('edd savePayment()/lastPayment(): kept in order meta; junk meta reads as none', function () {
    $st = eddWorld();
    eq($st->lastPayment(7), null);
    $st->savePayment(7, 'pay_a', '48.75', '46.00', 'EUR', NOW);
    eq($st->lastPayment(7), ['payment_id' => 'pay_a', 'amount_usd' => '48.75', 'amount' => '46.00', 'currency' => 'EUR', 'created_at' => NOW]);
    edd()->meta[7][EddStore::META] = ['payment_id' => 'pay_b'];
    eq($st->lastPayment(7), null);
});
t('edd claim(): once per payment id in the claims table; unclaim() lets a retry claim it', function () {
    global $wpdb;
    $st = eddWorld();
    eq([$st->claim('pay_x'), $st->claim('pay_x'), $st->claim("pay_y'"), $st->claim('pay_x')], [true, false, true, false]);
    $st->unclaim('pay_x');
    eq([$st->claim('pay_x'), $st->claim('pay_x')], [true, false]);
    eq($wpdb->count(), 2);
});
t('edd claim(): the table is made again if it went missing; a dead database throws', function () {
    global $wpdb;
    $st = eddWorld();
    $wpdb->pdo->exec('DROP TABLE wp_stegopay_claims');
    eq([$st->claim('pay_x'), $st->claim('pay_x')], [true, false]);
    $wpdb->dead = true;
    throwsMsg(function () use ($st) { $st->claim('pay_z'); }, '/could not record the payment id/');
});
t('edd complete(): transaction id = payment id, status complete, then the note', function () {
    $st = eddWorld();
    $st->complete(7, 'pay_1', 'Crypto payment pay_1 received.');
    eq([edd()->txids, edd()->orders[7]->status, edd()->notes], [[7 => 'pay_1'], 'complete', [[7, 'Crypto payment pay_1 received.', 'order']]]);
});
t('edd complete(): unknown order, or a status change EDD refused, throws (so the webhook is retried)', function () {
    $st = eddWorld();
    throwsMsg(function () use ($st) { $st->complete(8, 'pay_1', 'x'); }, '/not found/');
    edd()->statusFails = true;
    throwsMsg(function () use ($st) { $st->complete(7, 'pay_1', 'x'); }, '/could not be completed/');
    eq([edd()->orders[7]->status, edd()->notes], ['pending', []]);
});
t('edd hold(): on hold with a note; already on hold: just the note; unknown order throws', function () {
    $st = eddWorld();
    $st->hold(7, 'short');
    $st->hold(7, 'again');
    eq([edd()->orders[7]->status, edd()->statusCalls, count(edd()->notes)], ['on_hold', [[7, 'on_hold']], 2]);
    throwsMsg(function () use ($st) { $st->hold(8, 'x'); }, '/not found/');
});
t('edd log(): info to the debug log; warnings and errors to Payment Errors with the order', function () {
    $st = eddWorld();
    $st->log('info', 'started', ['order' => 7]);
    $st->log('warning', 'paid twice', ['order' => 7]);
    $st->log('error', 'boom');
    eq(edd()->debug, ['Crypto payments: started {"order":7}']);
    eq(edd()->errors, [['Crypto payment warning', 'Crypto payments: paid twice {"order":7}', 7], ['Crypto payment error', 'Crypto payments: boom', 0]]);
});
t('edd end to end: EUR 46.00 order -> USD 48.75, paid webhook completes it once with the payment id', function () use ($OPTS, $URLS) {
    $st = eddWorld(['number' => 'EDD-0007']);
    $api = new FakeApi();
    $c = new Client('https://api.stegopay.com', 'stego_live_x', $api->transport());
    $s = Logic::settings($OPTS);
    Logic::startPayment(7, $URLS, $s, $c, $st, NOW);
    eq($api->calls[0][2]['amount_usd'], '48.75');
    eq($api->calls[0][2]['description'], 'Order #EDD-0007');
    eq($api->calls[0][2]['metadata'], ['order_id' => 7, 'order_key' => 'a1b2c3d4e5f6a7b8c9d0e1f2a3b4c5d6', 'amount' => '46.00', 'currency' => 'EUR']);
    eq(edd()->notes[0][1], 'Crypto payment pay_test1 started for 48.75 USD (46.00 EUR).');
    $api->payments['pay_test1']['status'] = 'paid';
    eq(hook($api, $c, $st, 'payment.paid', 'pay_test1', $s), [200, 'ok']);
    eq(hook($api, $c, $st, 'payment.paid', 'pay_test1', $s), [200, 'already recorded']);
    eq([edd()->txids, edd()->orders[7]->status], [[7 => 'pay_test1'], 'complete']);
    eq(count(array_filter(edd()->statusCalls, function ($c) { return $c[1] === 'complete'; })), 1);
});
t('edd end to end: another store\'s order with the same id (other purchase key) is ignored', function () use ($OPTS, $URLS) {
    $st = eddWorld();
    $api = new FakeApi();
    $c = new Client('https://api.stegopay.com', 'stego_live_x', $api->transport());
    $s = Logic::settings($OPTS);
    Logic::startPayment(7, $URLS, $s, $c, $st, NOW);
    $api->payments['pay_test1']['status'] = 'paid';
    edd()->orders[7]->payment_key = 'ffffffffffffffffffffffffffffffff';
    eq(hook($api, $c, $st, 'payment.paid', 'pay_test1', $s), [200, 'ignored']);
    eq([edd()->txids, edd()->orders[7]->status], [[], 'pending']);
});
t('edd end to end: EDD refuses the status change -> 500, unclaimed, and the retry completes it', function () use ($OPTS, $URLS) {
    global $wpdb;
    $st = eddWorld();
    $api = new FakeApi();
    $c = new Client('https://api.stegopay.com', 'stego_live_x', $api->transport());
    $s = Logic::settings($OPTS);
    Logic::startPayment(7, $URLS, $s, $c, $st, NOW);
    $api->payments['pay_test1']['status'] = 'paid';
    edd()->statusFails = true;
    eq(hook($api, $c, $st, 'payment.paid', 'pay_test1', $s)[0], 500);
    eq($wpdb->count(), 0);
    edd()->statusFails = false;
    eq(hook($api, $c, $st, 'payment.paid', 'pay_test1', $s), [200, 'ok']);
    eq(edd()->orders[7]->status, 'complete');
});
t('edd end to end: paid after the order was completed another way: a note, status unchanged', function () use ($OPTS, $URLS) {
    $st = eddWorld();
    $api = new FakeApi();
    $c = new Client('https://api.stegopay.com', 'stego_live_x', $api->transport());
    $s = Logic::settings($OPTS);
    Logic::startPayment(7, $URLS, $s, $c, $st, NOW);
    $api->payments['pay_test1']['status'] = 'paid';
    edd()->orders[7]->status = 'complete';
    eq(hook($api, $c, $st, 'payment.paid', 'pay_test1', $s), [200, 'ok']);
    eq([edd()->orders[7]->status, (bool) preg_match('/paid twice/', end(edd()->notes)[1])], ['complete', true]);
});
