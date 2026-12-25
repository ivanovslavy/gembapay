<?php
/**
 * Removes the plugin's settings (API keys, webhook secret) when the plugin is deleted.
 * The GembaPay details stored on orders stay: they are part of the shop's order records.
 *
 * @package GembaPay
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

if ( is_multisite() ) {
	foreach ( get_sites( array( 'fields' => 'ids', 'number' => 0 ) ) as $gembapay_site_id ) {
		switch_to_blog( $gembapay_site_id );
		delete_option( 'woocommerce_gembapay_settings' );
		restore_current_blog();
	}
} else {
	delete_option( 'woocommerce_gembapay_settings' );
}
