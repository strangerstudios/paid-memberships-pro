<?php
/**
 * Connect a site to a paidmembershipspro.com account to get its license key.
 *
 * The admin is sent to paidmembershipspro.com with a state value and a PKCE challenge,
 * logs in or creates a free account there, and comes back with a one-time code.
 * The site then trades the code and its PKCE verifier for the account's license key
 * server to server, so the key never passes through the browser.
 *
 * Other screens can start the flow with pmpro_license_connect_url( $return_url ).
 *
 * @since TBD
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Get the base URL of the server that connects sites to PMPro accounts.
 *
 * @since TBD
 *
 * @return string Base URL without a trailing slash.
 */
function pmpro_license_connect_server_url() {
	/**
	 * Filter the server that connects sites to PMPro accounts.
	 *
	 * @since TBD
	 *
	 * @param string $url Base URL of the server.
	 */
	return untrailingslashit( apply_filters( 'pmpro_license_connect_server_url', 'https://www.paidmembershipspro.com' ) );
}

/**
 * Get the URL that starts connecting this site to a PMPro account.
 *
 * @since TBD
 *
 * @param string $return_url Admin URL to come back to when done. Defaults to the License page.
 * @return string URL with a nonce, for admins with the manage_options capability.
 */
function pmpro_license_connect_url( $return_url = '' ) {
	if ( empty( $return_url ) ) {
		$return_url = admin_url( 'admin.php?page=pmpro-license' );
	}

	return wp_nonce_url(
		add_query_arg(
			array(
				'action'    => 'pmpro_license_connect',
				'return_to' => rawurlencode( $return_url ),
			),
			admin_url( 'admin-post.php' )
		),
		'pmpro_license_connect'
	);
}

/**
 * Get the URL that disconnects this site from its PMPro account.
 *
 * @since TBD
 *
 * @param string $return_url Admin URL to come back to. Defaults to the License page.
 * @return string URL with a nonce.
 */
function pmpro_license_disconnect_url( $return_url = '' ) {
	if ( empty( $return_url ) ) {
		$return_url = admin_url( 'admin.php?page=pmpro-license' );
	}

	return wp_nonce_url(
		add_query_arg(
			array(
				'action'    => 'pmpro_license_disconnect',
				'return_to' => rawurlencode( $return_url ),
			),
			admin_url( 'admin-post.php' )
		),
		'pmpro_license_disconnect'
	);
}

/**
 * Check whether this site's license key came from connecting a PMPro account.
 *
 * @since TBD
 *
 * @return bool True if the key was saved by the connect flow.
 */
function pmpro_license_is_connected() {
	return ! empty( get_option( 'pmpro_license_connected' ) ) && '' !== get_option( 'pmpro_license_key', '' );
}

/**
 * Get a safe admin URL to return to from the request, or the License page.
 *
 * @since TBD
 *
 * @param string $url Requested return URL.
 * @return string
 */
function pmpro_license_connect_return_url( $url ) {
	$default = admin_url( 'admin.php?page=pmpro-license' );
	$url     = wp_validate_redirect( esc_url_raw( $url ), $default );

	// Only return to wp-admin.
	if ( 0 !== strpos( $url, admin_url() ) ) {
		$url = $default;
	}

	return $url;
}

/**
 * Encode bytes as unpadded base64url (RFC 7636).
 *
 * @since TBD
 *
 * @param string $bytes Raw bytes.
 * @return string
 */
function pmpro_license_connect_base64url( $bytes ) {
	return rtrim( strtr( base64_encode( $bytes ), '+/', '-_' ), '=' );
}

/**
 * Send the admin to paidmembershipspro.com to connect this site.
 *
 * @since TBD
 */
function pmpro_license_connect_start() {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( esc_html__( 'You do not have permissions to perform this action.', 'paid-memberships-pro' ) );
	}

	check_admin_referer( 'pmpro_license_connect' );

	$return_url = pmpro_license_connect_return_url( isset( $_REQUEST['return_to'] ) ? wp_unslash( $_REQUEST['return_to'] ) : '' ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Validated by pmpro_license_connect_return_url().

	$state    = pmpro_license_connect_base64url( random_bytes( 24 ) );
	$verifier = pmpro_license_connect_base64url( random_bytes( 48 ) );

	// One pending connection per state, good for 30 minutes so there is time to create an account.
	set_transient(
		'pmpro_license_connect_' . $state,
		array(
			'verifier'   => $verifier,
			'user_id'    => get_current_user_id(),
			'return_url' => $return_url,
		),
		30 * MINUTE_IN_SECONDS
	);

	$url = add_query_arg(
		array(
			'site'                  => rawurlencode( home_url() ),
			'redirect_uri'          => rawurlencode( admin_url( 'admin-post.php?action=pmpro_license_connect_return' ) ),
			'state'                 => $state,
			'code_challenge'        => pmpro_license_connect_base64url( hash( 'sha256', $verifier, true ) ),
			'code_challenge_method' => 'S256',
		),
		pmpro_license_connect_server_url() . '/connect-site/'
	);

	wp_redirect( $url ); // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- Leaves the site for paidmembershipspro.com on purpose.
	exit;
}
add_action( 'admin_post_pmpro_license_connect', 'pmpro_license_connect_start' );

/**
 * Handle the return from paidmembershipspro.com: trade the code for the license key and save it.
 *
 * @since TBD
 */
function pmpro_license_connect_return() {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( esc_html__( 'You do not have permissions to perform this action.', 'paid-memberships-pro' ) );
	}

	// The state value stands in for a nonce: it is random, single use and tied to this admin.
	$state   = isset( $_GET['state'] ) ? sanitize_text_field( wp_unslash( $_GET['state'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
	$pending = ( '' !== $state && preg_match( '/^[A-Za-z0-9_-]{16,128}$/', $state ) ) ? get_transient( 'pmpro_license_connect_' . $state ) : false;
	if ( empty( $pending ) || (int) $pending['user_id'] !== get_current_user_id() ) {
		wp_safe_redirect( add_query_arg( 'pmpro_license_connect', 'expired', admin_url( 'admin.php?page=pmpro-license' ) ) );
		exit;
	}
	delete_transient( 'pmpro_license_connect_' . $state );

	$return_url = $pending['return_url'];

	// The admin cancelled at paidmembershipspro.com.
	if ( ! empty( $_GET['error'] ) || empty( $_GET['code'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		wp_safe_redirect( add_query_arg( 'pmpro_license_connect', 'cancelled', $return_url ) );
		exit;
	}

	$result = pmpro_license_connect_exchange_code( sanitize_text_field( wp_unslash( $_GET['code'] ) ), $pending['verifier'] ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
	if ( is_wp_error( $result ) ) {
		set_transient( 'pmpro_license_connect_error_' . get_current_user_id(), $result->get_error_message(), 5 * MINUTE_IN_SECONDS );
		wp_safe_redirect( add_query_arg( 'pmpro_license_connect', 'error', $return_url ) );
		exit;
	}

	// Keep a paid key that already works on this site.
	$current_key = get_option( 'pmpro_license_key', '' );
	if ( ! empty( $current_key ) && $current_key !== $result && pmpro_license_isValid( $current_key, pmpro_license_get_premium_types() ) ) {
		wp_safe_redirect( add_query_arg( 'pmpro_license_connect', 'kept', $return_url ) );
		exit;
	}

	update_option( 'pmpro_license_key', $result, 'no' );
	update_option( 'pmpro_license_connected', 1, 'no' );
	$check = pmpro_license_check_key( $result );

	if ( is_wp_error( $check ) ) {
		set_transient( 'pmpro_license_connect_error_' . get_current_user_id(), $check->get_error_message(), 5 * MINUTE_IN_SECONDS );
		wp_safe_redirect( add_query_arg( 'pmpro_license_connect', 'error', $return_url ) );
		exit;
	}

	wp_safe_redirect( add_query_arg( 'pmpro_license_connect', 'connected', $return_url ) );
	exit;
}
add_action( 'admin_post_pmpro_license_connect_return', 'pmpro_license_connect_return' );

/**
 * Trade a one-time code for the connected account's license key.
 *
 * @since TBD
 *
 * @param string $code     One-time code from paidmembershipspro.com.
 * @param string $verifier PKCE verifier saved when the flow started.
 * @return string|WP_Error License key, or an error.
 */
function pmpro_license_connect_exchange_code( $code, $verifier ) {
	$response = wp_remote_post(
		pmpro_license_connect_server_url() . '/wp-json/pmpro-license/v1/connect-token',
		array(
			'timeout' => 15,
			'body'    => array(
				'code'          => $code,
				'code_verifier' => $verifier,
				'redirect_uri'  => admin_url( 'admin-post.php?action=pmpro_license_connect_return' ),
				'site'          => home_url(),
			),
		)
	);

	if ( is_wp_error( $response ) ) {
		return new WP_Error( 'connection_error', $response->get_error_message() );
	}

	$body = json_decode( wp_remote_retrieve_body( $response ), true );
	if ( 200 !== wp_remote_retrieve_response_code( $response ) || empty( $body['license_key'] ) ) {
		$message = ! empty( $body['message'] ) ? sanitize_text_field( $body['message'] ) : sprintf( __( 'Bad response code %s.', 'paid-memberships-pro' ), wp_remote_retrieve_response_code( $response ) );
		return new WP_Error( 'exchange_failed', $message );
	}

	// Same format the License page accepts.
	$key = preg_replace( '/[^a-zA-Z0-9]/', '', (string) $body['license_key'] );
	if ( strlen( $key ) < 16 ) {
		return new WP_Error( 'invalid_key', __( 'Invalid license key.', 'paid-memberships-pro' ) );
	}

	return $key;
}

/**
 * Remove a connected license key from this site.
 *
 * @since TBD
 */
function pmpro_license_disconnect() {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( esc_html__( 'You do not have permissions to perform this action.', 'paid-memberships-pro' ) );
	}

	check_admin_referer( 'pmpro_license_disconnect' );

	$return_url = pmpro_license_connect_return_url( isset( $_REQUEST['return_to'] ) ? wp_unslash( $_REQUEST['return_to'] ) : '' ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Validated by pmpro_license_connect_return_url().

	update_option( 'pmpro_license_key', '', 'no' );
	update_option( 'pmpro_license_check', array( 'license' => false, 'enddate' => 0 ), 'no' );
	delete_option( 'pmpro_license_connected' );

	wp_safe_redirect( add_query_arg( 'pmpro_license_connect', 'disconnected', $return_url ) );
	exit;
}
add_action( 'admin_post_pmpro_license_disconnect', 'pmpro_license_disconnect' );

/**
 * Show the result of connecting or disconnecting on the screen the admin returned to.
 *
 * @since TBD
 */
function pmpro_license_connect_notice() {
	if ( empty( $_GET['pmpro_license_connect'] ) || ! current_user_can( 'manage_options' ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		return;
	}

	$status = sanitize_key( $_GET['pmpro_license_connect'] ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
	$class  = 'notice-success';
	switch ( $status ) {
		case 'connected':
			$message = __( 'Your site is connected to your PMPro account.', 'paid-memberships-pro' );
			break;
		case 'disconnected':
			$message = __( 'Your site is disconnected from your PMPro account.', 'paid-memberships-pro' );
			break;
		case 'kept':
			$message = __( 'Your site already has an active paid license, so we kept it.', 'paid-memberships-pro' );
			$class   = 'notice-info';
			break;
		case 'cancelled':
			return;
		case 'expired':
			$message = __( 'That connection request expired. Please try again.', 'paid-memberships-pro' );
			$class   = 'notice-error';
			break;
		default:
			$error   = get_transient( 'pmpro_license_connect_error_' . get_current_user_id() );
			$message = empty( $error ) ? __( 'We could not connect your PMPro account. Please try again.', 'paid-memberships-pro' ) : sprintf( __( 'We could not connect your PMPro account: %s', 'paid-memberships-pro' ), $error );
			$class   = 'notice-error';
			delete_transient( 'pmpro_license_connect_error_' . get_current_user_id() );
	}
	?>
	<div class="notice <?php echo esc_attr( $class ); ?> is-dismissible"><p><?php echo esc_html( $message ); ?></p></div>
	<?php
}
add_action( 'admin_notices', 'pmpro_license_connect_notice' );
