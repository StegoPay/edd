<?php
/**
 * Plugin Name:       StegoPay Crypto Payments for Easy Digital Downloads
 * Description:       Take USDT, USDC, Bitcoin and other coins at checkout. Non-custodial: the money goes to wallets whose keys are on your own server.
 * Version:           0.2.0
 * Requires at least: 6.4
 * Requires PHP:      7.4
 * Requires Plugins:  easy-digital-downloads
 * Author:            StegoPay
 * Author URI:        https://stegopay.com
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       stegopay-edd
 */

if (!defined('ABSPATH')) {
    exit;
}

define('STEGOPAY_EDD_FILE', __FILE__);

foreach (['core/Money', 'core/Client', 'core/Store', 'core/Logic', 'EddStore', 'gateway'] as $stegopay_edd_f) {
    require_once __DIR__ . '/includes/' . $stegopay_edd_f . '.php';
}
unset($stegopay_edd_f);

register_activation_hook(__FILE__, ['\StegoPay\EDD\EddStore', 'install']);

add_filter('plugin_action_links_' . plugin_basename(__FILE__), function ($links) {
    array_unshift($links, '<a href="' . esc_url(admin_url('edit.php?post_type=download&page=edd-settings&tab=gateways&section=stegopay')) . '">Settings</a>');
    return $links;
});
