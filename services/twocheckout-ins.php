<?php
	//set this in your wp-config.php for debugging
	//define('PMPRO_INS_DEBUG', true);

	//in case the file is loaded directly
	if( ! defined( 'ABSPATH' ) ) {
		exit;
	}

	// phpcs:disable WordPress.Security.NonceVerification.Recommended, WordPress.Security.NonceVerification.Missing -- 2Checkout INS/return requests come from the gateway and cannot carry a WordPress nonce. Every request is authenticated by pmpro_twocheckoutValidate() (MD5 hash check with the 2Checkout secret word) before any processing.

	// Require TwoCheckout class
	if(!class_exists("Twocheckout"))
		require_once(PMPRO_DIR . "/includes/lib/Twocheckout/Twocheckout.php");

	//some globals
	global $wpdb, $gateway_environment, $logstr;
	$logstr = "";	//will put debug info here and write to inslog.txt

	// Sets the PMPRO_DOING_WEBHOOK constant and fires the pmpro_doing_webhook action.
	pmpro_doing_webhook( 'twocheckout', true );

	//validate?
	if( ! pmpro_twocheckoutValidate() ) {

		inslog("(!!FAILED VALIDATION!!)");

		//validation failed
		pmpro_twocheckoutExit();
	}

	//assign posted variables to local variables
	$message_type = pmpro_getParam( 'message_type', 'REQUEST' );
	$md5_hash = pmpro_getParam( 'md5_hash', 'REQUEST' );
	$txn_id = pmpro_getParam( 'sale_id', 'REQUEST' );
	$recurring = pmpro_getParam( 'recurring', 'REQUEST' );
	$order_id = pmpro_getParam( 'merchant_order_id', 'REQUEST' );
	$order_number = pmpro_getParam( 'order_number', 'REQUEST' );
	if(empty($order_id))
		$order_id = pmpro_getParam( 'vendor_order_id', 'REQUEST' );
	$product_id = pmpro_getParam( 'item_id_1', 'REQUEST' ); // Should be item 0 or 1?
	if(empty($order_id))
		$order_id = $product_id;
	$invoice_status = pmpro_getParam( 'invoice_status', 'REQUEST' ); // On single we need to check for deposited
	$fraud_status = pmpro_getParam( 'fraud_status', 'REQUEST' ); // Check fraud status?
	$invoice_list_amount = pmpro_getParam( 'invoice_list_amount', 'REQUEST' ); // Price paid by customer in seller currency code
	$customer_email = pmpro_getParam( 'customer_email', 'REQUEST', '', 'sanitize_email' );

	// No message = return processing
	if( empty($message_type) ) {
		//initial payment, get the order
		$morder = new MemberOrder( $order_id );
		$morder->getMembershipLevel();
		$morder->getUser();

		inslog("NO MESSAGE: ORDER: " . var_export($morder, true) . "\n---\n");

		//update membership
		if( ! empty ( $morder ) && ! empty ( $morder->status ) && $morder->status === 'success' ) {
			inslog( "Checkout was already processed (" . $morder->code . "). Ignoring this request." );
		}
		elseif ( ! pmpro_twocheckoutReturnMatchesOrder( $morder, $order_number, pmpro_getParam( 'total', 'REQUEST' ) ) ) {
			inslog( "ERROR: The return for 2Checkout sale #" . $order_number . " does not match order (" . $morder->code . "). The order was not processed." );
		}
		elseif (pmpro_insChangeMembershipLevel( $order_number, $morder ) ) {
			inslog( "Checkout processed (" . $morder->code . ") success!" );
		}
		else {
			inslog( "ERROR: Couldn't change level for order (" . $morder->code . ")." );
		}

		pmpro_twocheckoutExit(pmpro_url("confirmation", "?pmpro_level=" . $morder->membership_level->id));
	}

	// First Payment (checkout) (Will probably want to update order, but not send another email/etc)
	if( $message_type == 'ORDER_CREATED' ) {
		//initial payment, get the order
		$morder = new MemberOrder( $order_id );
		$morder->getMembershipLevel();
		$morder->getUser();

		inslog("ORDER_CREATED: ORDER: " . var_export($morder, true) . "\n---\n");

		//update membership
		if( ! empty ( $morder ) && ! empty ( $morder->status ) && $morder->status === 'success' ) {
			inslog( "Checkout was already processed (" . $morder->code . "). Ignoring this request." );
		}
		elseif ( ! pmpro_twocheckoutNotificationMatchesOrder( $morder, $txn_id ) ) {
			inslog( "ERROR: 2Checkout sale #" . $txn_id . " does not match order (" . $morder->code . "). The order was not processed." );
		}
		elseif (pmpro_insChangeMembershipLevel( $txn_id, $morder ) ) {
			inslog( "Checkout processed (" . $morder->code . ") success!" );

		}
		else {
			inslog( "ERROR: Couldn't change level for order (" . $morder->code . ")." );
		}

		pmpro_twocheckoutExit(pmpro_url("confirmation", "?pmpro_level=" . $morder->membership_level->id));
	}

	// Recurring Payment Success (recurring installment success and recurring is true)
	if( $message_type == 'RECURRING_INSTALLMENT_SUCCESS' ) {
		//is this a first payment?
		$last_subscr_order = new MemberOrder();
		if( $last_subscr_order->getLastMemberOrderBySubscriptionTransactionID( $txn_id ) == false) {
			//first payment, get order
			$morder = new MemberOrder( $order_id );
			$morder->getMembershipLevel();
			$morder->getUser();

			//update membership
			if ( ! pmpro_twocheckoutNotificationMatchesOrder( $morder, $txn_id ) ) {
				inslog( "ERROR: 2Checkout sale #" . $txn_id . " does not match order (" . $morder->code . "). The order was not processed." );
			}
			elseif( pmpro_insChangeMembershipLevel( $txn_id, $morder ) ) {
				inslog( "Checkout processed (" . $morder->code . ") success!" );

				//hook for successful subscription payments
				do_action("pmpro_subscription_payment_completed", $morder);

			}
			else {
				inslog( "ERROR: Couldn't change level for order (" . $morder->code . ")." );
			}
		}
		else {
			pmpro_insSaveOrder( $txn_id, $last_subscr_order );
		}

		pmpro_twocheckoutExit();
	}

	// Recurring Payment Failed (recurring installment failed and recurring is true)
	if( $message_type == 'RECURRING_INSTALLMENT_FAILED' && $recurring ) {
		//is this a first payment?
		$last_subscr_order = new MemberOrder();
		$last_subscr_order->getLastMemberOrderBySubscriptionTransactionID( $txn_id );
		pmpro_insFailedPayment( $last_subscr_order );

		pmpro_twocheckoutExit();
	}


	/*
	// Recurring Payment Stopped (recurring stopped and recurring is true)
	if( $message_type == 'RECURRING_STOPPED' && $recurring ) {
		//initial payment, get the order
		$morder = new MemberOrder( $product_id );
		$morder->getMembershipLevel();
		$morder->getUser();

		// stop membership
		if ( pmpro_insRecurringStopped( $morder ) ) {
			inslog( "Recurring stopped for order (" . $morder->code . ")!" );
		}
		else {
			inslog( "Recurring NOT stopped for order (" . $morder->code . ")!" );
		}

		pmpro_twocheckoutExit();
	}


	// Recurring Payment Restarted (recurring restarted and recurring is true)
	if( $message_type == 'RECURRING_RESTART' && $recurring ) {
		//initial payment, get the order
		$morder = new MemberOrder( $product_id );
		$morder->getMembershipLevel();
		$morder->getUser();

		// stop membership
		if ( pmpro_insRecurringRestarted( $morder ) ) {
			inslog( "Recurring restarted for order (" . $morder->code . ")!" );
		}
		else {
			inslog( "Recurring NOT restarted for order (" . $morder->code . ")!" );
		}

		pmpro_twocheckoutExit();
	}
	*/

	//Other
	//if we got here, this is a different kind of txn
	inslog("The PMPro INS handler does not process this type of message. message_type = " . $message_type);

	pmpro_unhandled_webhook();
	pmpro_twocheckoutExit();

	/*
		Add message to inslog string
	*/
	function inslog( $s )
	{
		global $logstr;
		$logstr .= "\t" . $s . "\n";
	}

	/*
		Output inslog and exit;
	*/
	function pmpro_twocheckoutExit($redirect = false)
	{
		global $logstr;
		//echo esc_html( $logstr );

		$logstr = var_export($_REQUEST, true) . "Logged On: " . date_i18n("m/d/Y H:i:s") . "\n" . $logstr . "\n-------------\n";

		//log in file or email?
		if(defined('PMPRO_INS_DEBUG') && PMPRO_INS_DEBUG === "log")
		{
			//file
			$logfile = apply_filters( 'pmpro_twocheckout_ins_logfile', pmpro_get_restricted_file_path( 'logs', 'ipn.txt' ) );
			$loghandle = fopen( $logfile, "a+" );
			fwrite($loghandle, $logstr);
			fclose($loghandle);
		}
		elseif(defined('PMPRO_INS_DEBUG'))
		{
			//email
			if(strpos(PMPRO_INS_DEBUG, "@"))
				$log_email = PMPRO_INS_DEBUG;	//constant defines a specific email address
			else
				$log_email = get_option("admin_email");

			wp_mail( $log_email, get_option( "blogname" ) . " 2Checkout INS Log", nl2br( esc_html( $logstr ) ) );
		}

		if(!empty($redirect))
			wp_redirect($redirect); // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- Destination is built with pmpro_url(), which is filterable and may point to another host (e.g. Network Subsite add-on).

		exit;
	}

	/*
		Validate the $_POST with TwoCheckout
	*/
	function pmpro_twocheckoutValidate() {
		$params = array();
		foreach ( $_REQUEST as $k => $v )
			$params[$k] = $v;

		//2Checkout uses an order number of 1 in the hash for demo orders for some reason
		if(!empty($params['demo']) && $params['demo'] == 'Y')
			$params['order_number'] = 1;

		// Get the secret word
		$secret_word = get_option('pmpro_twocheckout_secretword');

		// Validate that the secret word is not empty
		if ( empty( $secret_word ) ) {
			return false;
		}

		// Is this a return call or notification
		if (empty($params['message_type'])) {
			$check = Twocheckout_Return::check( $params, $secret_word );
		} else {
			$check = Twocheckout_Notification::check( $params, $secret_word );
		}


		if( empty ( $check ) )
			$r = false;	//HTTP failure
		else if( empty ( $check['response_code'] ) )
			$r = false;	//Invalid response
		else
			$r = $check['response_code'] === 'Success';

		/**
		 * Filter if an twocheckout request is valid or not.
		 *
		 * @since 1.8.6.3
		 *
		 * @param bool $r true or false if the request is valid
		 * @param mixed $check remote post object from request to Twocheckout
		 */
		$r = apply_filters('pmpro_twocheckout_validate', $r, $check);

		return $r;
	}

	/**
	 * Check that a 2Checkout sale can be used to complete an order.
	 *
	 * The order must be a 2Checkout order, and the sale must not be on another
	 * order already. The sale is locked until this request ends, so that
	 * requests for the same sale are checked one at a time.
	 *
	 * @since 3.9.4
	 *
	 * @param MemberOrder $morder  The order to complete.
	 * @param string      $sale_id The 2Checkout sale number.
	 * @return bool True if the sale can be used to complete the order.
	 */
	function pmpro_twocheckoutSaleMatchesOrder( $morder, $sale_id ) {
		global $wpdb;

		// The order must exist and must have been sent to 2Checkout.
		if ( empty( $morder->id ) || 'twocheckout' !== $morder->gateway ) {
			inslog( 'ERROR: The order was not found or is not a 2Checkout order.' );
			return false;
		}

		if ( empty( $sale_id ) ) {
			inslog( 'ERROR: No 2Checkout sale number was sent.' );
			return false;
		}

		// Wait for any other request for this sale to finish, so that two requests can't both pass the check below. MySQL releases the lock when this request ends.
		$lock = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK( %s, 10 )', 'pmpro_2co_' . md5( $sale_id ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- A database lock has no WordPress API.
		if ( '1' !== (string) $lock ) {
			inslog( 'ERROR: Could not lock 2Checkout sale #' . $sale_id . '.' );
			return false;
		}

		// The sale must not have been used for another order already.
		$other_order_id = $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Reads a PMPro custom table with no WordPress API.
			$wpdb->prepare(
				"SELECT id FROM $wpdb->pmpro_membership_orders WHERE gateway = 'twocheckout' AND id <> %d AND ( payment_transaction_id = %s OR subscription_transaction_id = %s ) LIMIT 1",
				$morder->id,
				$sale_id,
				$sale_id
			)
		);
		if ( ! empty( $other_order_id ) ) {
			inslog( 'ERROR: 2Checkout sale #' . $sale_id . ' was already used for order ID ' . $other_order_id . '.' );
			return false;
		}

		return true;
	}

	/**
	 * Check that a return from 2Checkout belongs to the order that it names.
	 *
	 * 2Checkout signs the sale number and the total of a return, but not the
	 * order code. Without these checks, the return for one sale could be used
	 * to complete a different order.
	 *
	 * @since 3.9.4
	 *
	 * @param MemberOrder $morder       The order named in the return.
	 * @param string      $order_number The 2Checkout sale number from the return.
	 * @param string      $total        The total from the return.
	 * @return bool True if the return can be used to complete the order.
	 */
	function pmpro_twocheckoutReturnMatchesOrder( $morder, $order_number, $total ) {
		if ( ! pmpro_twocheckoutSaleMatchesOrder( $morder, $order_number ) ) {
			return false;
		}

		// Demo sales are not signed with their sale number, so only accept them for sandbox orders. This also means the check for a sale that was already used can't be relied on for demo returns.
		if ( 'Y' === pmpro_getParam( 'demo', 'REQUEST' ) && ! in_array( $morder->gateway_environment, array( 'sandbox', 'beta-sandbox' ), true ) ) {
			inslog( 'ERROR: A demo sale can not complete a live order.' );
			return false;
		}

		// 2Checkout signs demo sales with a sale number of 1, so that sale number can't complete a live order either.
		if ( '1' === (string) $order_number && ! in_array( $morder->gateway_environment, array( 'sandbox', 'beta-sandbox' ), true ) ) {
			inslog( 'ERROR: A demo sale can not complete a live order.' );
			return false;
		}

		// The sale must be in the site's currency.
		if ( ! pmpro_twocheckoutCurrencyMatchesSite( pmpro_getParam( 'currency_code', 'REQUEST' ) ) ) {
			inslog( 'ERROR: The currency of the sale (' . pmpro_getParam( 'currency_code', 'REQUEST' ) . ') is not the currency of this site.' );
			return false;
		}

		// The sale must be for this site's 2Checkout account.
		if ( trim( (string) get_option( 'pmpro_twocheckout_accountnumber' ) ) !== pmpro_getParam( 'sid', 'REQUEST' ) ) {
			inslog( 'ERROR: The 2Checkout account number of the sale (' . pmpro_getParam( 'sid', 'REQUEST' ) . ') is not the account number of this site.' );
			return false;
		}

		// If the amount sent to 2Checkout for this order was saved, the total must be exactly that amount, written without leading zeros.
		$first_payment = get_pmpro_membership_order_meta( $morder->id, 'twocheckout_first_payment', true );
		if ( '' !== $first_payment ) {
			if ( ! preg_match( '/^(0|[1-9][0-9]*)(\.[0-9]+)?$/', $total ) || pmpro_round_price( $total ) != pmpro_round_price( $first_payment ) ) {
				inslog( 'ERROR: The total of the sale (' . $total . ') is not the amount sent to 2Checkout (' . $first_payment . ').' );
				return false;
			}
			return true;
		}

		// Otherwise, the sale must cover the order total.
		if ( pmpro_round_price( $total ) < pmpro_round_price( $morder->total ) ) {
			inslog( 'ERROR: The total of the sale (' . $total . ') is less than the order total (' . $morder->total . ').' );
			return false;
		}

		return true;
	}

	/**
	 * Check that a 2Checkout notification for a first payment belongs to the order that it names and covers it.
	 *
	 * The price and currency are sent to 2Checkout in the purchase URL, so a buyer
	 * can change them before paying. The amount and currency that 2Checkout
	 * reports for the sale are checked against the order here.
	 *
	 * 2Checkout reports the amount in the seller's currency (invoice_list_amount and
	 * list_currency) and in the customer's currency (invoice_cust_amount and
	 * cust_currency). Either one can cover the order, as long as it is in the
	 * currency of this site.
	 *
	 * 2Checkout only sends the parameters that are turned on in the account's INS
	 * settings. If list_currency is missing, invoice_list_amount is taken to be in the
	 * currency of this site, so that good sales still complete on those accounts.
	 *
	 * If this sale already completed the order, the notification is for a later payment
	 * and its amount is not compared with the order.
	 *
	 * @since 3.9.5
	 *
	 * @param MemberOrder $morder  The order named in the notification.
	 * @param string      $sale_id The 2Checkout sale number from the notification.
	 * @return bool True if the notification can be used to complete the order.
	 */
	function pmpro_twocheckoutNotificationMatchesOrder( $morder, $sale_id ) {
		if ( ! pmpro_twocheckoutSaleMatchesOrder( $morder, $sale_id ) ) {
			return false;
		}

		// If this sale already completed the order, this is a later payment for it, which can be less than the order total.
		if ( 'success' === $morder->status && (string) $sale_id === (string) $morder->payment_transaction_id ) {
			inslog( '2Checkout sale #' . $sale_id . ' already completed order (' . $morder->code . '). The amount was not checked.' );
			return true;
		}

		$list_amount   = pmpro_getParam( 'invoice_list_amount', 'REQUEST' );
		$list_currency = pmpro_getParam( 'list_currency', 'REQUEST' );
		$cust_amount   = pmpro_getParam( 'invoice_cust_amount', 'REQUEST' );
		$cust_currency = pmpro_getParam( 'cust_currency', 'REQUEST' );
		$order_total   = pmpro_round_price( $morder->total );

		$list_covers_order = '' !== $list_amount && pmpro_twocheckoutCurrencyMatchesSite( $list_currency ) && pmpro_round_price( $list_amount ) >= $order_total;
		$cust_covers_order = '' !== $cust_amount && '' !== $cust_currency && pmpro_twocheckoutCurrencyMatchesSite( $cust_currency ) && pmpro_round_price( $cust_amount ) >= $order_total;

		if ( ! $list_covers_order && ! $cust_covers_order ) {
			inslog( 'ERROR: The sale does not cover the order total (' . $morder->total . ') in the currency of this site. invoice_list_amount: ' . $list_amount . ' ' . $list_currency . ', invoice_cust_amount: ' . $cust_amount . ' ' . $cust_currency . '. If the amounts are empty, turn on these parameters in the 2Checkout INS settings.' );
			return false;
		}

		return true;
	}

	/**
	 * Check that a currency sent by 2Checkout is the currency of this site.
	 *
	 * The currency is only checked when 2Checkout sends one.
	 *
	 * @since 3.9.5
	 *
	 * @param string $currency The currency code from the request.
	 * @return bool True if no currency was sent or it matches the site's currency.
	 */
	function pmpro_twocheckoutCurrencyMatchesSite( $currency ) {
		global $pmpro_currency;

		return empty( $currency ) || strtoupper( $currency ) === strtoupper( $pmpro_currency );
	}

	/*
		Change the membership level. We also update the membership order to include filtered values.
	*/
	function pmpro_insChangeMembershipLevel($txn_id, &$morder)
	{
		global $wpdb;
		$recurring = pmpro_getParam( 'recurring', 'POST' );

		// Get discount code.
		$morder->getDiscountCode();
		if ( ! empty( $morder->discount_code ) ) {
			// Update membership level
			$morder->getMembershipLevel(true);
			$discount_code_id = $morder->discount_code->id;
		} else {
			$discount_code_id = "";
		}

		// If this is an initial payment...
		if ( empty( pmpro_getParam( 'message_type', 'REQUEST' ) ) || pmpro_getParam( 'message_type', 'REQUEST' ) === 'ORDER_CREATED' ) {
			// Apply discount code level changes.
			if ( ! empty( $discount_code_id ) ) {
				$morder->membership_level = pmpro_get_discounted_level_for_code( $morder->membership_level->level_id, $morder->discount_code );
			}
	
			// Extend membership if renewal.
			// Added manually because pmpro_checkout_level filter is not run.
			$morder->membership_level = pmpro_checkout_level_extend_memberships( $morder->membership_level );
		}

		//filter for level
		$morder->membership_level = apply_filters("pmpro_inshandler_level", $morder->membership_level, $morder->user_id);

		//set the start date to current_time('mysql') but allow filters (documented in preheaders/checkout.php)
		$startdate = apply_filters("pmpro_checkout_start_date", "'" . current_time('mysql') . "'", $morder->user_id, $morder->membership_level);
		
		//apply any set expiration date (in days, like the retired Set Expiration Dates Add On)
		$set_expiration_date      = ! empty( $morder->membership_level->id ) ? pmpro_get_set_expiration_date( $morder->membership_level->id, ! empty( $morder->membership_level->code_id ) ? $morder->membership_level->code_id : null ) : '';
		$resolved_expiration_date = ! empty( $set_expiration_date ) ? pmpro_resolve_expiration_date_pattern( $set_expiration_date ) : false;
		if ( ! empty( $resolved_expiration_date ) )
		{
			$morder->membership_level->expiration_number = max( 1, intval( round( ( strtotime( $resolved_expiration_date ) - strtotime( date( 'Y-m-d', current_time( 'timestamp' ) ) ) ) / DAY_IN_SECONDS ) ) );
			$morder->membership_level->expiration_period = 'Day';
		}

		//fix expiration date
		if(!empty($morder->membership_level->expiration_number))
		{
			$enddate = "'" . date_i18n("Y-m-d", strtotime("+ " . $morder->membership_level->expiration_number . " " . $morder->membership_level->expiration_period, current_time("timestamp"))) . "'";
		}
		else
		{
			$enddate = "NULL";
		}

		//filter the enddate (documented in preheaders/checkout.php)
		$enddate = apply_filters("pmpro_checkout_end_date", $enddate, $morder->user_id, $morder->membership_level, $startdate);

		//custom level to change user to
		$custom_level = array(
			'user_id' => $morder->user_id,
			'membership_id' => $morder->membership_level->id,
			'code_id' => $discount_code_id,
			'initial_payment' => $morder->membership_level->initial_payment,
			'billing_amount' => $morder->membership_level->billing_amount,
			'cycle_number' => $morder->membership_level->cycle_number,
			'cycle_period' => $morder->membership_level->cycle_period,
			'billing_limit' => $morder->membership_level->billing_limit,
			'trial_amount' => $morder->membership_level->trial_amount,
			'trial_limit' => $morder->membership_level->trial_limit,
			'startdate' => $startdate,
			'enddate' => $enddate);

		global $pmpro_error;
		if(!empty($pmpro_error))
		{
			echo esc_html( $pmpro_error );
			inslog($pmpro_error);
		}

		if( pmpro_changeMembershipLevel($custom_level, $morder->user_id) !== false ) {
			//update order status and transaction ids
			$morder->status = "success";
			$morder->payment_transaction_id = $txn_id;
			if( $recurring )
				$morder->subscription_transaction_id = $txn_id;
			else
				$morder->subscription_transaction_id = '';
			$morder->saveOrder();

			//add discount code use
			if(!empty($discount_code) && !empty($use_discount_code))
			{
				$wpdb->query( $wpdb->prepare( "INSERT INTO $wpdb->pmpro_discount_codes_uses (code_id, user_id, order_id, timestamp) VALUES(%d, %d, %d, %s)", $discount_code_id, $morder->user_id, $morder->id, current_time( 'mysql' ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Writes to a PMPro custom table with no WordPress API.
			}

			//save first and last name fields
			if(!empty($_POST['first_name']))
			{
				$old_firstname = get_user_meta($morder->user_id, "first_name", true);
				if(!empty($old_firstname))
					update_user_meta($morder->user_id, "first_name", sanitize_text_field($_POST['first_name'])); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- update_user_meta() unslashes its value, so the slashed $_POST value is passed as WordPress expects.
			}
			if(!empty($_POST['last_name']))
			{
				$old_lastname = get_user_meta($morder->user_id, "last_name", true);
				if(!empty($old_lastname))
					update_user_meta($morder->user_id, "last_name", sanitize_text_field($_POST['last_name'])); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- update_user_meta() unslashes its value, so the slashed $_POST value is passed as WordPress expects.
			}

			//hook
			do_action("pmpro_after_checkout", $morder->user_id, $morder);

			//setup some values for the emails
			if(!empty($morder))
				$order = new MemberOrder($morder->id);
			else
				$order = NULL;

			inslog("CHANGEMEMBERSHIPLEVEL: ORDER: " . var_export($morder, true) . "\n---\n");

			$user = get_userdata($morder->user_id);
			if(empty($user))
				return false;

			$user->membership_level = $morder->membership_level;		//make sure they have the right level info

			//send email to member
			$pmproemail = new PMProEmail();
			$pmproemail->sendCheckoutEmail($user, $order);

			//send email to admin
			$pmproemail = new PMProEmail();
			$pmproemail->sendCheckoutAdminEmail($user, $order);

			return true;
		}
		else
			return false;
	}

	/*
		Send an email RE a failed payment.
		$last_order passed in is the previous order for this subscription.
	*/
	function pmpro_insFailedPayment( $last_order ) {
		//hook to do other stuff when payments fail
		do_action("pmpro_subscription_payment_failed", $last_order);

		//create a blank order for the email
		$morder = new MemberOrder();
		$morder->user_id = $last_order->user_id;

		// get the user
		$user = get_userdata( $morder->user_id );

		// Email the user and ask them to update their credit card information
		$pmproemail = new PMProEmail();
		$pmproemail->sendBillingFailureEmail($user, $morder);

		// Email admin so they are aware of the failure
		$pmproemail = new PMProEmail();
		$pmproemail->sendBillingFailureAdminEmail(get_bloginfo("admin_email"), $morder);

		inslog("Payment failed. Emails sent to " . $user->user_email . " and " . get_bloginfo("admin_email") . ".");

		return true;
	}

	/*
		Save a new order from IPN info.
		$last_order passed in is the previous order for this subscription.
	*/
	function pmpro_insSaveOrder( $txn_id, $last_order ) {
		global $wpdb;

		//check that txn_id has not been previously processed
		$old_txn = $wpdb->get_var("SELECT payment_transaction_id FROM $wpdb->pmpro_membership_orders WHERE payment_transaction_id = '" . esc_sql( $txn_id ) . "' LIMIT 1"); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Duplicate-transaction check against the PMPro orders table; must hit the database, not a cache.

		if( empty( $old_txn ) ) {

			//save order
			$morder = new MemberOrder();
			$morder->user_id = $last_order->user_id;
			$morder->membership_id = $last_order->membership_id;
			$morder->payment_transaction_id = $txn_id;
			$morder->subscription_transaction_id = $last_order->subscription_transaction_id;
			$morder->InitialPayment = isset( $_POST['item_list_amount_1'] ) ? sanitize_text_field( wp_unslash( $_POST['item_list_amount_1'] ) ) : '';	//not the initial payment, but the class is expecting that
			$morder->PaymentAmount = isset( $_POST['item_list_amount_1'] ) ? sanitize_text_field( wp_unslash( $_POST['item_list_amount_1'] ) ) : '';
			$morder->datetime = isset( $_POST['timestamp'] ) ? sanitize_text_field( wp_unslash( $_POST['timestamp'] ) ) : '';

			//Assume no tax for now. Add ons will handle it later.
			$morder->tax = 0;

			$morder->FirstName = isset( $_POST['customer_first_name'] ) ? sanitize_text_field( wp_unslash( $_POST['customer_first_name'] ) ) : '';
			$morder->LastName = isset( $_POST['customer_last_name'] ) ? sanitize_text_field( wp_unslash( $_POST['customer_last_name'] ) ) : '';
			$morder->Email = isset( $_POST['customer_email'] ) ? sanitize_text_field( wp_unslash( $_POST['customer_email'] ) ) : '';

			$morder->gateway = $last_order->gateway;
			$morder->gateway_environment = $last_order->gateway_environment;

			//save
			$morder->saveOrder();
			$morder->getMemberOrderByID( $morder->id );

			//email the user their order
			$pmproemail = new PMProEmail();
			$pmproemail->sendInvoiceEmail( get_userdata( $last_order->user_id ), $morder );

			inslog( "New order (" . $morder->code . ") created." );

			return true;
		}
		else {
			inslog( "Duplicate Transaction ID: " . $txn_id );
			return false;
		}
	}


	/*
		Cancel a subscription and send an email RE a recurring.
		$morder passed in is the previous order for this subscription.
	*/
	function pmpro_insRecurringStopped( $morder ) {
		global $pmpro_error;
		//hook to do other stuff when payments stop		
		do_action( 'pmpro_subscription_recurring_stopped', $morder );
		do_action( 'pmpro_subscription_recuring_stopped', $morder );    // Keeping the misspelled version in case. Will deprecate.
	
		$worked = pmpro_cancelMembershipLevel( $morder->membership_level->id, $morder->user->ID, 'inactive' );
		if( $worked === true ) {
			//$pmpro_msg = __("Your membership has been cancelled.", 'paid-memberships-pro' );
			//$pmpro_msgt = "pmpro_success";

			//send an email to the member
			$myemail = new PMProEmail();
			$myemail->sendCancelEmail( $morder->user, $morder->membership_level->id );

			//send an email to the admin
			$myemail = new PMProEmail();
			$myemail->sendCancelAdminEmail( $morder->user, $morder->membership_level->id );

			inslog("Subscription cancelled due to 'recurring stopped' INS notification.");

			return true;
		}
		else {
			return false;
		}
	}


	/*
		Restart a subscription and send an email RE a recurring.
		$morder passed in is the previous order for this subscription.
	*/
	function pmpro_insRecurringRestarted( $morder ) {
		global $pmpro_error;
		//hook to do other stuff when payments restart
		do_action( 'pmpro_subscription_recuring_restarted', $morder);
		do_action( 'pmpro_subscription_recurring_restarted', $morder);

		$worked = pmpro_changeMembershipLevel( $morder->membership_level->id, $morder->user->ID );
		if( $worked === true ) {
			//$pmpro_msg = __("Your membership has been cancelled.", 'paid-memberships-pro' );
			//$pmpro_msgt = "pmpro_success";

			//send an email to the member
			$pmproemail = new PMProEmail();
			$pmproemail->sendCheckoutEmail( $morder->user, $morder );

			//send email to admin
			$pmproemail = new PMProEmail();
			$pmproemail->sendCheckoutAdminEmail( $morder->user, $morder );

			inslog("Subscription restarted due to 'recurring restarted' INS notification.");

			return true;
		}
		else {
			return false;
		}
	}
