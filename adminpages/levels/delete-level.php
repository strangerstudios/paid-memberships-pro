<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Nonce and capability verified in adminpages/membershiplevels.php (check_admin_referer() on pmpro_membershiplevels_nonce) before this file is included.

$ml_id = isset( $_REQUEST['deleteid'] ) ? intval( $_REQUEST['deleteid'] ) : 0;
$level = new PMPro_Membership_Level( $ml_id );

if ( empty( $level->id ) ) {
	$page_msg  = -3;
	$page_msgt = __( 'Error deleting membership level.', 'paid-memberships-pro' );
} else {
	$active_counts = $level->get_active_counts();
	if ( ! empty( $active_counts['members'] ) || ! empty( $active_counts['subscriptions'] ) ) {
		$page_msg  = -3;
		$page_msgt = sprintf(
			// translators: 1: Level name, 2: Number of active members, 3: Number of active subscriptions.
			esc_html__( 'Membership level %1$s was not deleted because it is still in use (active members: %2$d, active subscriptions: %3$d). Members lose access when their level is deleted, so move or cancel these members and subscriptions first. To stop new signups instead, edit the level and check "Disable New Signups".', 'paid-memberships-pro' ),
			esc_html( $level->name ),
			$active_counts['members'],
			$active_counts['subscriptions']
		);
		if ( ! empty( $active_counts['members'] ) ) {
			$page_msgt .= ' <a href="' . esc_url( add_query_arg( array( 'page' => 'pmpro-memberslist', 'l' => $level->id ), admin_url( 'admin.php' ) ) ) . '">' . esc_html__( 'View members', 'paid-memberships-pro' ) . '</a>';
		}
		if ( ! empty( $active_counts['subscriptions'] ) ) {
			$page_msgt .= ' <a href="' . esc_url( add_query_arg( array( 'page' => 'pmpro-subscriptions', 'level' => $level->id, 'status' => 'active' ), admin_url( 'admin.php' ) ) ) . '">' . esc_html__( 'View subscriptions', 'paid-memberships-pro' ) . '</a>';
		}
	} elseif ( $level->delete() ) {
		$page_msg  = 3;
		$page_msgt = __( 'Membership level deleted successfully.', 'paid-memberships-pro' );
	} else {
		$page_msg  = -3;
		$page_msgt = __( 'Error deleting membership level.', 'paid-memberships-pro' );
	}
}
