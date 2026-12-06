<?php
/**
 * Plugin Name:       CD Creative Form to Sheets
 * Plugin URI:        https://cdcreative.net
 * Description:       Send Gravity Forms entries to Google Sheets. One sheet per form, or one shared workbook with a tab per form. Optional Name+Email dedupe, status indicator, manual push, and admin email alerts on failure.
 * Version:           1.0.0
 * Requires at least: 6.0
 * Requires PHP:      7.4
 * Author:            CD Creative
 * Author URI:        https://cdcreative.net
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       cdc-fts
 *
 * Built by CD Creative (cdcreative.net).
 * Development assistance: Grok (xAI).
 *
 * THIS SOFTWARE IS PROVIDED "AS IS" WITHOUT WARRANTY OF ANY KIND.
 * See DISCLAIMER.txt in this folder. Use is entirely at the buyer's risk.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'CDC_FTS_VERSION', '1.0.0' );
define( 'CDC_FTS_FILE', __FILE__ );
define( 'CDC_FTS_PATH', plugin_dir_path( __FILE__ ) );
define( 'CDC_FTS_URL', plugin_dir_url( __FILE__ ) );
define( 'CDC_FTS_CAP', 'manage_options' );

require_once CDC_FTS_PATH . 'includes/class-google.php';
require_once CDC_FTS_PATH . 'includes/class-sync.php';
require_once CDC_FTS_PATH . 'includes/class-admin.php';

register_activation_hook(
	__FILE__,
	function () {
		if ( ! get_option( 'cdc_fts_settings' ) ) {
			update_option( 'cdc_fts_settings', CDC_FTS_Google::defaults() );
		}
		CDC_FTS_Sync::reschedule();
	}
);

register_deactivation_hook(
	__FILE__,
	function () {
		wp_clear_scheduled_hook( CDC_FTS_Sync::CRON_HOOK );
	}
);

add_action(
	'plugins_loaded',
	function () {
		CDC_FTS_Admin::init();
		CDC_FTS_Sync::init();
	}
);
