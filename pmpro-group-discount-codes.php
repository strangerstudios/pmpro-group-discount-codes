<?php
/*
Plugin Name: Paid Memberships Pro - Group Discount Codes Add On
Plugin URI: https://www.paidmembershipspro.com/add-ons/group-discount-codes/
Description: Adds features to PMPro to better manage grouped discount codes or large numbers of discount codes.
Version: 0.5.3
Author: Paid Memberships Pro
Author URI: https://www.paidmembershipspro.com/
Text Domain: pmpro-group-discount-codes
Domain Path: /languages
*/

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Queries run against PMPro custom tables; no WP API or cache layer exists for them.

/**
 * Load the textdomain.
 */
function pmpro_groupcodes_load_textdomain() {
	load_plugin_textdomain( 'pmpro-group-discount-codes', false, basename( dirname( __FILE__ ) ) . '/languages' );
}
add_action( 'plugins_loaded', 'pmpro_groupcodes_load_textdomain' );

/*
 * Setup DB Tables
 */
function pmpro_groupcodes_set_up_db() {
	global $wpdb;
	$wpdb->pmpro_group_discount_codes = $wpdb->prefix . "pmpro_group_discount_codes";

	if ( is_admin() ) {
		$db_version = get_option('pmpro_groupcodes_db_version', 0);

		if ( empty( $db_version ) ) {
			// Set up DB.
			require_once(ABSPATH . 'wp-admin/includes/upgrade.php');

			// Create/update wp_pmpro_group_discount_codes table.
			$sqlQuery = "
				CREATE TABLE `" . $wpdb->pmpro_group_discount_codes . "` (
				`id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				`code` varchar(32) NOT NULL,
				`code_parent` bigint(20) unsigned NOT NULL,
				`order_id` bigint(20) unsigned NOT NULL,
				PRIMARY KEY (`id`),
				UNIQUE KEY `code` (`code`),
				KEY `code_parent` (`code_parent`),
				KEY `order_id` (`order_id`)
				);
			";
			dbDelta($sqlQuery);

			update_option('pmpro_groupcodes_db_version', ".1");
		}
	}
}
pmpro_groupcodes_set_up_db();

/**
 * Add the group code field to the discount code form.
 */
function pmpro_groupcodes_pmpro_discount_code_after_settings() {
	global $wpdb;

	// Get the current group codes.
	$code_id = isset( $_REQUEST['edit'] ) ? intval( $_REQUEST['edit'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only; selects which code's group codes to display on the capability-gated discount code edit page.
	if ( $code_id > 0 ) {
		$group_codes = $wpdb->get_col( $wpdb->prepare( "SELECT code FROM $wpdb->pmpro_group_discount_codes WHERE code_parent = %d", $code_id ) );
	} else {
		$group_codes = array();
	}

	// Show the field.
	?>
	<hr />
	<h2><?php esc_html_e( 'Group Codes', 'pmpro-group-discount-codes' ); ?></h2>
	<p>
		<?php
		echo wp_kses(
			sprintf(
				// translators: %s is a link to a random string generator.
				__( 'Enter additional codes that will use the same settings, one code per line. Codes may only contain letters and numbers (use a <a href="%s" target="_blank">random string generator</a> or a spreadsheet program to create bulk codes). <strong>Keep the main code secret, and leave the uses of the main code blank.</strong> Each code below may only be used once.', 'pmpro-group-discount-codes' ),
				'https://www.random.org/strings/'
			),
			array(
				'strong' => array(),
				'a' => array(
					'href' => array(),
					'target' => array()
				)
			)
		);
		?>
		<?php
		$group_codes_link = '<a title="' . esc_attr__( 'Group Discount Codes Add On Documentation', 'pmpro-group-discount-codes' ) . '" target="_blank" rel="nofollow noopener" href="https://www.paidmembershipspro.com/add-ons/group-discount-codes/?utm_source=plugin&utm_medium=pmpro-group-discount-codes&utm_campaign=add-ons&utm_content=&utm_term=">' . esc_html__( 'Group Discount Codes', 'pmpro-group-discount-codes' ) . '</a>';
		printf( esc_html__( 'Learn more about %s.', 'pmpro-group-discount-codes' ), $group_codes_link ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		?>
	</p>
	<textarea id="group_codes" name="group_codes" cols="70" rows="8"><?php echo esc_attr( implode( "\n", $group_codes ) );?></textarea>
	<hr />
	<?php
}
add_action( 'pmpro_discount_code_after_settings', 'pmpro_groupcodes_pmpro_discount_code_after_settings' );

/**
 * Save the group codes.
 *
 * @param int $code_id The ID of the discount code.
 */
function pmpro_groupcodes_pmpro_save_discount_code( $code_id ) {
	global $wpdb;

	// Make sure we have a code ID.
	if ( empty( $code_id ) ) {
		return;
	}

	// Make sure the group codes field was submitted.
	if ( ! isset( $_REQUEST['group_codes'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Nonce and capability verified by core adminpages/discountcodes.php (check_admin_referer 'save') before pmpro_save_discount_code fires.
		return;
	}

	// Get old codes.
	$old_group_codes = $wpdb->get_col( $wpdb->prepare( "SELECT code FROM $wpdb->pmpro_group_discount_codes WHERE code_parent = %d", $code_id ) );

	// Get new codes.
	$group_codes = sanitize_textarea_field( wp_unslash( $_REQUEST['group_codes'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Nonce and capability verified by core adminpages/discountcodes.php (check_admin_referer 'save') before pmpro_save_discount_code fires.
	$group_codes = str_replace( "\r", "", $group_codes );
	$group_codes = explode( "\n", str_replace( array( ", ", ",", "; ", ";", " " ), "\n", $group_codes ) );

	// Figure out which codes to add and delete.
	$intersect = array_intersect( $old_group_codes, $group_codes );
	$codes_to_add = array_diff( $group_codes, $intersect );
	$codes_to_delete = array_diff( $old_group_codes, $intersect );

	// Add new group codes.
	foreach( $codes_to_add as $code ) {
		$wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO $wpdb->pmpro_group_discount_codes (id, code, code_parent) VALUES('', %s, %d)", trim( $code ), $code_id ) );
	}

	// Delete old group codes.
	foreach( $codes_to_delete as $code ) {
		$wpdb->query( $wpdb->prepare( "DELETE FROM $wpdb->pmpro_group_discount_codes WHERE code = %s LIMIT 1", $code ) );
	}
}
add_action( 'pmpro_save_discount_code', 'pmpro_groupcodes_pmpro_save_discount_code' );

/**
 * Delete group codes when the parent code is deleted.
 *
 * @param int $code_id The ID of the parent discount code.
 */
function pmpro_groupcodes_pmpro_delete_discount_code( $code_id ) {
	global $wpdb;

	$wpdb->query( $wpdb->prepare( "DELETE FROM $wpdb->pmpro_group_discount_codes WHERE code_parent = %d", $code_id ) );
}
add_action( 'pmpro_delete_discount_code', 'pmpro_groupcodes_pmpro_delete_discount_code' );

/**
 * Get the database entry for a group code.
 *
 * @param string $group_code The group code.
 * @return object|false The database entry for the group code, or false if not found.
 */
function pmpro_groupcodes_getGroupCode( $group_code ) {
	global $wpdb;

	$group_code = trim( $group_code );

	// Try an exact match first so the unique index on `code` can be used.
	$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM $wpdb->pmpro_group_discount_codes WHERE code = %s LIMIT 1", $group_code ) );

	// Fall back to a case-insensitive match so lookups work even when the column uses a case-sensitive collation (e.g. utf8mb4_bin).
	// Both sides are lowercased in SQL so non-ASCII letters are handled consistently (PHP's strtolower() only handles ASCII).
	// Case-sensitive tables can hold codes that differ only by case, so prefer unused codes, then the oldest, for a deterministic result.
	if ( empty( $row ) ) {
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM $wpdb->pmpro_group_discount_codes WHERE LOWER(code) = LOWER(%s) ORDER BY (order_id > 0), id LIMIT 1", $group_code ) );
	}

	return $row;
}

/**
 * Get the group code database entry for a particular order.
 *
 * @since 0.4
 *
 * @param int $order_id The order ID.
 * @return object|false The database entry for the group code, or false if not found.
 */
function pmpro_groupcodes_get_group_code_for_order( $order_id ) {
	global $wpdb;
	return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM $wpdb->pmpro_group_discount_codes WHERE order_id = %d LIMIT 1", $order_id ) );
}

/*
 * Make sure checkDiscountCode works for group codes.
 *
 * @param bool|string $okay True if okay, false or error message string if not okay
 * @param string $dbcode The discount code.
 * @param int $level_id The level ID.
 * @param string $code The discount code.
 * @return bool|string True if okay, false or error message string if not okay
 */
function pmpro_groupcodes_pmpro_check_discount_code( $okay, $dbcode, $level_id, $code ) {
	// If okay, just return.
	if ( $okay === true ) {
		return $okay;
	}

	$group_code = pmpro_groupcodes_getGroupCode( $code );

	if ( ! empty( $group_code ) ) {
		global $wpdb;

		// Check if this group code was used already.
		if ( $group_code->order_id > 0 ) {
			return esc_html__( 'This code has already been used.', 'pmpro-group-discount-codes' );
		}

		// Okay check parent.
		$code_parent = $wpdb->get_var( $wpdb->prepare( "SELECT code FROM $wpdb->pmpro_discount_codes WHERE id = %d LIMIT 1", $group_code->code_parent ) );
		if ( ! empty( $code_parent) ) {
			return pmpro_checkDiscountCode($code_parent, $level_id);
		}
	}

	return $okay;
}
add_filter( 'pmpro_check_discount_code', 'pmpro_groupcodes_pmpro_check_discount_code', 10, 4 );

/**
 * Fix code level when a group code is used.
 *
 * @param object $code_level The level object.
 * @param int $discount_code_id The discount code ID used.
 * @return object The level object.
 */
function pmpro_groupcodes_pmpro_discount_code_level( $code_level, $discount_code_id ) {
	global $wpdb;

	// If we don't have a level, bail.
	if ( empty( $code_level ) || empty( $code_level->id ) ) {
		return $code_level;
	}

	// If a real discount code was used, we don't want to make any futher changes.
	if ( ! empty( $discount_code_id ) ) {
		return $code_level;
	}

	// Check if a group code was used.
	// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only lookup of the discount code entered at checkout / applydiscountcode.php; PMPro core validates the checkout request.
	$group_code = false;
	// Check prefixed parameter in PMPro v3.0+.
	if ( ! empty( $_REQUEST['pmpro_discount_code'] ) ) {
		$group_code = pmpro_groupcodes_getGroupCode( sanitize_text_field( wp_unslash( $_REQUEST['pmpro_discount_code'] ) ) );
	}
	// Check the non-prefixed paramter for PMPro < 3.0.
	if ( empty( $group_code ) && ! empty( $_REQUEST['discount_code'] ) ) {
		$group_code = pmpro_groupcodes_getGroupCode( sanitize_text_field( wp_unslash( $_REQUEST['discount_code'] ) ) );
	}
	// Check the code parameter for the applydiscountcode.php service.
	if ( empty( $group_code ) && ! empty( $_REQUEST['code'] ) ) {
		$group_code = pmpro_groupcodes_getGroupCode( sanitize_text_field( wp_unslash( $_REQUEST['code'] ) ) );
	}
	// phpcs:enable WordPress.Security.NonceVerification.Recommended

	// If we don't have a group code, bail.
	if ( empty( $group_code ) ) {
		return $code_level;
	}

	// If this group code was used already, bail.
	if ( $group_code->order_id > 0 ) {
		return $code_level;
	}

	// Get the parent code.
	$parent_code = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM $wpdb->pmpro_discount_codes WHERE id = %d LIMIT 1", $group_code->code_parent ) );
	if ( empty( $parent_code ) ) {
		return $code_level;
	}

	// Unhook this function and get the checkout level with the parent code.
	remove_filter( 'pmpro_discount_code_level', 'pmpro_groupcodes_pmpro_discount_code_level', 10, 2 );
	$code_level = pmpro_getLevelAtCheckout( (int) $code_level->id, $parent_code->code );
	add_filter( 'pmpro_discount_code_level', 'pmpro_groupcodes_pmpro_discount_code_level', 10, 2 );

	// Update the discount_code property on the level to the group code to avoid leaking the parent code.
	$code_level->discount_code = $group_code->code;

	return $code_level;
}
add_filter( 'pmpro_discount_code_level', 'pmpro_groupcodes_pmpro_discount_code_level', 10, 2 );

/**
 * When a group code is used, update the discount code uses, group discount code uses, and order notes.
 * Note: Moved from pmpro_discount_code_used to pmpro_added_order in version 0.5.
 * 
 * @since 0.4
 *
 * @param MemberOrder $order The Paid Memberships Pro order object.
 */
function pmpro_groupcodes_pmpro_discount_code_used( $order ) {
	global $wpdb;

	// Get the membership level object associated with the order.
	$level = $order->getMembershipLevelAtCheckout( true );

	// Bail if no discount code was used at checkout
	if ( empty( $level->discount_code ) ) {
		return;
	}

	// Get the discount code object for the discount code used at checkout
	$discount_code = new PMPro_Discount_Code( $level->discount_code );

	// Get the discount code id from the discount code object
	$discount_code_id = $discount_code->id;

	// If $discount_code_id is not empty, then a legitemate discount code was used. Bail.
	if ( ! empty( $discount_code_id ) ) {
		return;
	}

	// Clean up any discount code uses that were already created for this order.
	$wpdb->query( $wpdb->prepare( "DELETE FROM $wpdb->pmpro_discount_codes_uses WHERE order_id = %d", $order->id ) );

	// If the discount code used does not have a parent code, bail.
	$group_code = pmpro_groupcodes_getGroupCode( $level->discount_code );

	if ( empty( $group_code ) || empty( $group_code->code_parent ) ) {
		return;
	}

	// Update the discount code uses.
	$wpdb->query( $wpdb->prepare(
		"INSERT INTO $wpdb->pmpro_discount_codes_uses (code_id, user_id, order_id, timestamp) VALUES(%d, %d, %d, %s)",
		$group_code->code_parent,
		$order->user_id,
		$order->id,
		current_time( "mysql" )
	) );

	// Update the group discount code uses.
	$wpdb->query( $wpdb->prepare( "UPDATE $wpdb->pmpro_group_discount_codes SET order_id = %d WHERE code = %s LIMIT 1", $order->id, $group_code->code ) );

	// Update the order notes (legacy functionality, the custom table is the "source of truth").
	$order->notes .= "\n---\n{GROUPCODE:" . $group_code->code . "}\n---\n";
	$order->saveOrder();
}
add_action( 'pmpro_added_order', 'pmpro_groupcodes_pmpro_discount_code_used' );

/**
 * Filter discount code when showing invoice.
 *
 * @param object $code The discount code.
 * @param MemberOrder $order The order object.
 * @return object The discount code.
 */
function pmpro_groupcodes_pmpro_order_discount_code( $code, $order ) {
	// Check if this order is part of an entry in the group discount codes table.
	$group_code = pmpro_groupcodes_get_group_code_for_order( $order->id );

	// If so, set the code to the group code.
	if ( ! empty( $group_code->code ) ) {
		$code->code = $group_code->code;
	}

	return $code;
}
add_filter( 'pmpro_order_discount_code', 'pmpro_groupcodes_pmpro_order_discount_code', 10, 2 );

/*
 * Show group discount codes in emails.
 *
 * @param array $data The email data.
 * @param PMProEmail $email The email object.
 * @return array The email data.
 */
function pmpro_groupcodes_pmpro_email_data( $data, $email ) {
	if ( ! empty( $data['invoice_id'] ) ) {
		// Check if this invoice is part of an entry in the group discount codes table.
		$group_code = pmpro_groupcodes_get_group_code_for_order( $data['invoice_id'] );
		if ( ! empty( $group_code ) ) {
			// Set the discount code variable to the group code.
			$data['discount_code'] = $group_code->code;
		}
	}

	return $data;
}
add_filter( 'pmpro_email_data', 'pmpro_groupcodes_pmpro_email_data', 10, 2 );

/**
 * Add group codes column to the discount codes table view.
 */
function pmpro_groupcodes_pmpro_discountcodes_extra_cols_header() {
	?>
	<th><?php esc_html_e( 'Group Code Uses', 'pmpro-group-discount-codes' );?></th>
	<?php
}
add_action( 'pmpro_discountcodes_extra_cols_header', 'pmpro_groupcodes_pmpro_discountcodes_extra_cols_header' );

/**
 * Fill the group codes column in the discount codes table view.
 *
 * @param object $code The discount code.
 */
function pmpro_groupcodes_pmpro_discountcodes_extra_cols_body( $code ) {
	global $wpdb;
	
	// Get number of group codes and number of codes that have been used.
	if ( $code->id > 0 ) {
		$number_total_codes = $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(code) FROM $wpdb->pmpro_group_discount_codes WHERE code_parent = %d", $code->id ) ); 
		$number_used_codes = $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(code) FROM $wpdb->pmpro_group_discount_codes WHERE code_parent = %d AND order_id > 0", $code->id ) ); 
	}
	?>
	<td>
		<?php if ( ! empty( $number_total_codes ) ) {
			echo '<strong>' . esc_html( $number_used_codes ) . '</strong>/' . esc_html( $number_total_codes );
		} else {
			echo '--';
		} ?>
	</td>
	<?php
}
add_action( 'pmpro_discountcodes_extra_cols_body', 'pmpro_groupcodes_pmpro_discountcodes_extra_cols_body' );

/**
 * Adds an extra colum to your Memberships > Orders > Export to CSV file. Displays the group discount code used.
 *
 * @param array $columns The columns to export.
 * @return array The columns to export.
 */
function pmpro_groupcodes_pmpro_orders_csv_extra_columns( $columns ) {
	$columns['group_code'] = 'pmpro_groupcodes_pmpro_orders_csv_extra_columns_group_code';
	return $columns;
}
add_filter( 'pmpro_orders_csv_extra_columns', 'pmpro_groupcodes_pmpro_orders_csv_extra_columns' );

/**
 * Fill the extra colum for the Memberships > Orders > Export to CSV file. Displays the group discount code used.
 *
 * @param MemberOrder $order The order object.
 * @return string The group code.
 */
function pmpro_groupcodes_pmpro_orders_csv_extra_columns_group_code( $order ) {
	// Check if this order is part of an entry in the group discount codes table.
	$group_code = pmpro_groupcodes_get_group_code_for_order( $order->id );

	if ( ! empty( $group_code ) ) {
		return $group_code->code;
	} else {
		return '';
	}
}

// Load deprecated functions.
require_once( dirname( __FILE__ ) . '/includes/deprecated.php' );

/*
 * Function to add links to the plugin action links.
 *
 * @param array $links The links array.
 * @return array The links array.
 */
function pmpro_groupcodes_add_action_links($links) {
	$new_links = array(
			'<a href="' . get_admin_url(NULL, '/admin.php?page=pmpro-discountcodes') . '">' . esc_html__( 'Manage Discount Codes', 'pmpro-group-discount-codes' ) . '</a>',
	);
	return array_merge( $new_links, $links );
}
add_filter( 'plugin_action_links_' . plugin_basename(__FILE__), 'pmpro_groupcodes_add_action_links' );

/*
 * Function to add links to the plugin row meta.
 *
 * @param array $links The links array.
 * @param string $file The plugin file.
 * @return array The links array.
 */
function pmpro_groupcodes_plugin_row_meta( $links, $file ) {
	if ( strpos( $file, 'pmpro-group-discount-codes.php') !== false ) {
		$new_links = array(
			'<a href="' . esc_url('https://www.paidmembershipspro.com/add-ons/group-discount-codes/' ) . '" title="' . esc_attr( __( 'View Documentation', 'pmpro-group-discount-codes' ) ) . '">' . __( 'Docs', 'pmpro-group-discount-codes' ) . '</a>',
			'<a href="' . esc_url('https://www.paidmembershipspro.com/support/') . '" title="' . esc_attr( __( 'Visit Customer Support Forum', 'pmpro-group-discount-codes' ) ) . '">' . __( 'Support', 'pmpro-group-discount-codes' ) . '</a>',
		);
		$links = array_merge( $links, $new_links );
	}
	return $links;
}
add_filter( 'plugin_row_meta', 'pmpro_groupcodes_plugin_row_meta', 10, 2 );
