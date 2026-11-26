<?php
/**
 * Plugin Name:       RadarAddress – Fake and Mistyped Email Check for Ninja Forms
 * Plugin URI:        https://www.radaraddress.com/en/ninja-forms-plugin
 * Description:       Email addresses verified on every submission (unmistakable typos corrected, mailboxes that cannot receive mail flagged), phone numbers verified with a prefix menu, and address autocomplete and verification in the Address fields. The address and the phone never block a submission.
 * Version:           1.2.1
 * Requires at least: 6.4
 * Requires PHP:      8.1
 * Requires Plugins:  ninja-forms
 * Author:            RadarWave
 * Author URI:        https://www.radaraddress.com/
 * License:           GPLv2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       radaraddress-for-ninja-forms
 *
 * (c) 2026 RadarWave di Gianluca Sordiglioni - www.radarwave.it
 */

if (!defined('ABSPATH')) exit;

define('RADARADDRESS_NF_VERSION', '1.2.1');
define('RADARADDRESS_NF_FILE', __FILE__);
define('RADARADDRESS_NF_DIR', plugin_dir_path(__FILE__));
define('RADARADDRESS_NF_URL', plugin_dir_url(__FILE__));
// l'host dell'API: il .com (sul .it senza lingua le chiavi sarebbero italiane); RADARADDRESS_API_URL
// in wp-config.php lo sovrascrive (in sviluppo: il server incorporato di PHP in locale)
if (!defined('RADARADDRESS_API_URL')) define('RADARADDRESS_API_URL', 'https://www.radaraddress.com/api/v1');
if (!defined('RADARADDRESS_SITE_URL')) define('RADARADDRESS_SITE_URL', 'https://www.radaraddress.com');

// Ninja Forms mancante: avviso e niente altro («Requires Plugins» lo impedisce da WordPress 6.5, non da
// una cartella copiata a mano)
add_action('plugins_loaded', function () {
    if (!class_exists('Ninja_Forms')) {
        add_action('admin_notices', function () {
            $scr = function_exists('get_current_screen') ? get_current_screen() : null;
            if (!$scr || $scr->id !== 'plugins') return;   // solo nella pagina dei plugin
            echo '<div class="notice notice-error is-dismissible"><p>' . esc_html__('RadarAddress for Ninja Forms needs Ninja Forms (3.16 or later) to be installed and active.', 'radaraddress-for-ninja-forms') . '</p></div>';
        });
        return;
    }
    foreach (['class-rawnf-result', 'class-rawnf-api', 'class-rawnf-settings', 'class-rawnf-prefissi', 'class-rawnf-telefono', 'class-rawnf-proxy', 'class-rawnf-email',
              'class-rawnf-mappa', 'class-rawnf-form', 'class-rawnf-invio', 'class-rawnf-voci', 'class-rawnf-plugin'] as $f) {
        require_once RADARADDRESS_NF_DIR . 'includes/' . $f . '.php';
    }
    Radaraddress_NF_Plugin::instance();
}, 20);
