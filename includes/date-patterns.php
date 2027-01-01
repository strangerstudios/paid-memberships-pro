<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Date pattern utilities for subscription delays and set expiration dates.
 *
 * A date pattern is "{year}-{month}-{day}" where the year can be a Y token
 * (Y, Y2-Y99) meaning the current/next year and the month can be an M token
 * (M, M2-M99) meaning the current/next month, e.g. "Y-M-15" for the 15th of
 * each month or "Y-12-31" for December 31st each year. Previously provided by
 * the Subscription Delays and Set Expiration Dates Add Ons, which share these
 * option formats.
 *
 * @since 3.9
 */

/**
 * Check whether a string is a valid date pattern.
 *
 * A valid pattern is "{year}-{month}-{day}" where {year} is a 4-digit year or
 * a Y token (Y, Y2-Y99), {month} is a 1-12 month number or an M token
 * (M, M2-M99), and {day} is 1-31. Zero tokens (Y0, M0) and offsets over 99
 * are rejected rather than resolving to surprising dates.
 *
 * @since 3.9
 *
 * @param string $date_pattern The date pattern string to check.
 * @return bool True if the pattern is valid.
 */
function pmpro_is_valid_date_pattern( $date_pattern ) {
	if ( ! is_string( $date_pattern ) && ! is_numeric( $date_pattern ) ) {
		return false;
	}

	if ( ! preg_match( '/^(Y[1-9][0-9]?|Y|\d{4})-(M[1-9][0-9]?|M|\d{1,2})-(\d{1,2})$/', strtoupper( trim( (string) $date_pattern ) ), $matches ) ) {
		return false;
	}

	// A literal month must be 1-12.
	if ( strpos( $matches[2], 'M' ) !== 0 ) {
		$month = intval( $matches[2] );
		if ( $month < 1 || $month > 12 ) {
			return false;
		}
	}

	// The day must be 1-31.
	$day = intval( $matches[3] );
	return $day >= 1 && $day <= 31;
}

/**
 * Convert a date pattern string to an actual date.
 *
 * Supports patterns like:
 * - "Y-01-01"  => January 1st of current/next year (whichever is next)
 * - "Y2-06-15" => June 15th of next year (Y2 skips the current year's occurrence)
 * - "Y-M-01"   => 1st of current/next month
 * - "2025-12-31" => Fixed date
 * - "Y" alone in year means "Y1" (next occurrence)
 * - "M" alone in month means "M1" (next occurrence)
 *
 * A pattern that resolves to today advances to the next occurrence: the next
 * month for M patterns and the next year for Y patterns.
 *
 * @since 3.9
 *
 * @param string $date_pattern      The date pattern string.
 * @param int    $current_timestamp Optional. Unix timestamp to use as "today". Defaults to current_time( "timestamp" ).
 * @return string|false Date in Y-m-d format, or false if the pattern is invalid.
 */
function pmpro_resolve_date_pattern( $date_pattern, $current_timestamp = null ) {
	// Bail on anything that isn't a well-formed pattern so that malformed input
	// can never produce an invalid date string.
	if ( ! pmpro_is_valid_date_pattern( $date_pattern ) ) {
		return false;
	}

	// Handle lower-cased y/m values.
	$set_date = strtoupper( trim( $date_pattern ) );

	// Change "Y-" and "M-" to "Y1-" and "M1-".
	$set_date = str_replace( array( 'Y-', 'M-' ), array( 'Y1-', 'M1-' ), $set_date );

	// Get number of months and years to add. Token values are capped at 99 by
	// pmpro_is_valid_date_pattern().
	$add_months = 0;
	$add_years  = 0;
	if ( stripos( $set_date, 'M' ) !== false ) {
		$add_months = intval( pmpro_getMatches( '/M([0-9]*)/', $set_date, true ) );
	}
	if ( stripos( $set_date, 'Y' ) !== false ) {
		$add_years = intval( pmpro_getMatches( '/Y([0-9]*)/', $set_date, true ) );
	}

	// Callers may pass a custom "today" timestamp (e.g. the pmprosed_fixDate() shim).
	if ( empty( $current_timestamp ) ) {
		$current_timestamp = current_time( 'timestamp' );
	}

	/**
	 * Filter the current date used for date pattern calculations.
	 *
	 * Carried over from the retired Subscription Delays Add On.
	 *
	 * @param int $current_timestamp Unix timestamp of the current date.
	 */
	$current_timestamp = apply_filters( 'pmprosd_current_date', $current_timestamp );

	// Get current date parts.
	$current_y = intval( date( 'Y', $current_timestamp ) );
	$current_m = intval( date( 'm', $current_timestamp ) );
	$current_d = intval( date( 'd', $current_timestamp ) );

	// Get set date parts. The validator guarantees three parts with a day of 1-31.
	$date_parts = explode( '-', $set_date );
	$set_y      = intval( $date_parts[0] );
	$set_m      = intval( $date_parts[1] );
	$set_d      = intval( $date_parts[2] );

	// Get temporary date parts.
	$temp_y = $set_y > 0 ? $set_y : $current_y;
	$temp_m = $set_m > 0 ? $set_m : $current_m;
	$temp_d = $set_d;

	// Add months.
	if ( ! empty( $add_months ) ) {
		for ( $i = 0; $i < $add_months; $i++ ) {
			// If "M1", only add months if the day of the month has already passed.
			// A pattern that lands on today counts as passed so that the resolved
			// date is always in the future. The day is clamped to the month's
			// length first so that e.g. the "31st" of a 30-day month compares as
			// its last day instead of resolving to today or the past.
			if ( 0 == $i ) {
				$clamped_d = min( $temp_d, intval( date( 't', mktime( 0, 0, 0, $temp_m, 1, $temp_y ) ) ) );
				if ( $clamped_d <= $current_d ) {
					$temp_m++;
					$add_months--;
				}
			} else {
				$temp_m++;
			}

			// If we hit 13, reset to Jan of next year and subtract one of the years to add.
			if ( $temp_m == 13 ) {
				$temp_m = 1;
				$temp_y++;
				$add_years--;
			}
		}
	}

	// Add years.
	if ( ! empty( $add_years ) ) {
		for ( $i = 0; $i < $add_years; $i++ ) {
			// If "Y1", only add years if the date has already passed. The day is
			// clamped to the month's length (e.g. Y-02-31 is the end of February)
			// and the comparison is date-granular so that a date landing on today
			// counts as passed exactly once.
			if ( 0 == $i ) {
				$clamped_d = min( $temp_d, intval( date( 't', mktime( 0, 0, 0, $temp_m, 1, $temp_y ) ) ) );
				if ( mktime( 0, 0, 0, $temp_m, $clamped_d, $temp_y ) <= strtotime( date( 'Y-m-d', $current_timestamp ) ) ) {
					$temp_y++;
					$add_years--;
				}
			} else {
				$temp_y++;
			}
		}
	}

	// Clamp the day to the resolved month's length (the "31st" of a 30-day month
	// is its last day) and put it all together.
	$temp_d = min( $temp_d, intval( date( 't', mktime( 0, 0, 0, $temp_m, 1, $temp_y ) ) ) );

	return sprintf( '%04d-%02d-%02d', $temp_y, $temp_m, $temp_d );
}

/**
 * Resolve a set expiration date pattern to an actual date, running the
 * expiration-specific filters.
 *
 * This is the expiration counterpart to calling pmpro_resolve_date_pattern()
 * directly and runs the filters that the retired Set Expiration Dates Add On
 * ran inside pmprosed_fixDate().
 *
 * @since 3.9
 *
 * @param string $set_expiration_date The expiration date pattern.
 * @param int    $current_timestamp        Optional. Unix timestamp to use as "today".
 * @return string|false Date in Y-m-d format, or false if the pattern is invalid.
 */
function pmpro_resolve_expiration_date_pattern( $set_expiration_date, $current_timestamp = null ) {
	$set_expiration_date = strtoupper( trim( (string) $set_expiration_date ) );

	/**
	 * Filter the raw expiration date pattern before it is resolved.
	 *
	 * Carried over from the retired Set Expiration Dates Add On.
	 *
	 * @param string $set_expiration_date The uppercased expiration date pattern.
	 */
	$set_expiration_date = apply_filters( 'pmprosed_expiration_date_raw', $set_expiration_date );

	$resolved_date = pmpro_resolve_date_pattern( $set_expiration_date, $current_timestamp );
	if ( empty( $resolved_date ) ) {
		return false;
	}

	/**
	 * Filter the resolved expiration date.
	 *
	 * Carried over from the retired Set Expiration Dates Add On.
	 *
	 * @param string $resolved_date The resolved date in Y-m-d format.
	 */
	return apply_filters( 'pmprosed_expiration_date', $resolved_date );
}

/**
 * Check whether a discount code applies a formula to the level's own pricing.
 *
 * Percentage and fixed amount codes inherit their pricing schedule from the level,
 * so they also inherit the level's subscription delay and set expiration date.
 * Custom pricing codes define their own schedule per level.
 *
 * @since 3.9
 *
 * @param int $code_id The discount code ID.
 * @return bool True for percentage and fixed amount codes, false for custom pricing codes or unknown codes.
 */
function pmpro_discount_code_uses_level_pricing( $code_id ) {
	global $wpdb;

	// Look up by ID. pmpro_get_discount_code() would match a code named e.g. "12" before the code with ID 12.
	$discount_type = $wpdb->get_var( $wpdb->prepare( "SELECT discount_type FROM $wpdb->pmpro_discount_codes WHERE id = %d LIMIT 1", $code_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Queries a PMPro custom table, which has no WordPress API or object cache layer.
	return ! empty( $discount_type ) && 'set_price' !== $discount_type;
}

/**
 * Get the subscription delay value for a level, optionally with a discount code.
 *
 * When a custom pricing discount code is passed, only the code's own setting is
 * used - a code with no delay configured means no delay, even if the level has
 * one. This matches the behavior of the retired Subscription Delays Add On.
 * Percentage and fixed amount codes have no pricing schedule of their own and
 * always mirror the level's delay.
 *
 * @since 3.9
 *
 * @param int      $level_id The membership level ID.
 * @param int|null $code_id  Optional discount code ID.
 * @return string The subscription delay value (days or date pattern), or empty string.
 */
function pmpro_get_subscription_delay( $level_id, $code_id = null ) {
	if ( ! empty( $code_id ) && ! pmpro_discount_code_uses_level_pricing( $code_id ) ) {
		// Discount code delays are stored as a nested array in a single option.
		$all_delays         = get_option( 'pmpro_discount_code_subscription_delays', array() );
		$subscription_delay = is_array( $all_delays ) && ! empty( $all_delays[ $code_id ][ $level_id ] ) ? $all_delays[ $code_id ][ $level_id ] : '';
	} else {
		$subscription_delay = get_option( 'pmpro_subscription_delay_' . intval( $level_id ), '' );
	}

	// A day count below 1 means no delay.
	if ( is_numeric( $subscription_delay ) && intval( $subscription_delay ) < 1 ) {
		$subscription_delay = '';
	}

	return $subscription_delay;
}

/**
 * Get the date of the first subscription payment for a level with a subscription delay.
 *
 * Used to set the profile start date at checkout and to show that date in the
 * level cost text, so that both always agree.
 *
 * @since 3.9
 *
 * @param int      $level_id          The membership level ID.
 * @param int|null $code_id           Optional discount code ID.
 * @param int|null $current_timestamp Optional UTC timestamp of the checkout. Defaults to now.
 * @return string|false The first payment date in Y-m-d format, or false if there is no valid delay.
 */
function pmpro_get_subscription_delay_date( $level_id, $code_id = null, $current_timestamp = null ) {
	$profile_start_date = pmpro_get_subscription_delay_profile_start_date( $level_id, $code_id, $current_timestamp );
	if ( empty( $profile_start_date ) ) {
		return false;
	}

	return function_exists( 'wp_date' ) ? wp_date( 'Y-m-d', strtotime( $profile_start_date ) ) : gmdate( 'Y-m-d', strtotime( $profile_start_date ) );
}

/**
 * Get the profile start date in UTC for a level with a subscription delay.
 *
 * For numeric delays, this preserves the current time of day in UTC so that
 * evening checkouts in time zones behind UTC receive the full configured
 * trial length. For date patterns, local midnight of the resolved date is
 * converted to UTC.
 *
 * @since TBD
 *
 * @param int      $level_id          The membership level ID.
 * @param int|null $code_id           Optional discount code ID.
 * @param int|null $current_timestamp Optional UTC timestamp to calculate the delay from (defaults to time()).
 * @return string|false The profile start date in Y-m-d\TH:i:s format (UTC), or false if no valid delay.
 */
function pmpro_get_subscription_delay_profile_start_date( $level_id, $code_id = null, $current_timestamp = null ) {
	$subscription_delay = pmpro_get_subscription_delay( $level_id, $code_id );
	if ( empty( $subscription_delay ) ) {
		return false;
	}

	$utc_timestamp = null !== $current_timestamp ? $current_timestamp : time();

	if ( is_numeric( $subscription_delay ) ) {
		return gmdate( 'Y-m-d\TH:i:s', strtotime( '+ ' . intval( $subscription_delay ) . ' Days', $utc_timestamp ) );
	}

	$timezone = function_exists( 'wp_timezone' ) ? wp_timezone() : new DateTimeZone( 'UTC' );
	try {
		$utc_dt   = new DateTimeImmutable( '@' . $utc_timestamp );
		$local_dt = $utc_dt->setTimezone( $timezone );
	} catch ( Exception $e ) {
		return false;
	}

	$current_local_date = $local_dt->format( 'Y-m-d' );
	// pmpro_resolve_date_pattern() uses date('Y', $current_timestamp) which evaluates in UTC,
	// so pass a timestamp whose UTC components match the site's local date and time.
	$local_wall_clock_timestamp = strtotime( $local_dt->format( 'Y-m-d H:i:s' ) );

	$delay_date = pmpro_resolve_date_pattern( $subscription_delay, $local_wall_clock_timestamp );
	if ( empty( $delay_date ) ) {
		return false;
	}

	// Don't let a resolved date in the past move the start date backwards.
	if ( $delay_date < $current_local_date ) {
		$delay_date = $current_local_date;
	}

	// Convert local midnight of the resolved date to UTC.
	try {
		$start_dt = new DateTimeImmutable( $delay_date . ' 00:00:00', $timezone );
		return $start_dt->setTimezone( new DateTimeZone( 'UTC' ) )->format( 'Y-m-d\TH:i:s' );
	} catch ( Exception $e ) {
		return false;
	}
}

/**
 * Get the set expiration date pattern for a level, optionally with a discount code.
 *
 * When a custom pricing discount code is passed, only the code's own setting is
 * used - a code with no expiration date configured means no set expiration date,
 * even if the level has one. This matches the behavior of the retired Set
 * Expiration Dates Add On. Percentage and fixed amount codes have no pricing
 * schedule of their own and always mirror the level's set expiration date.
 *
 * @since 3.9
 *
 * @param int      $level_id The membership level ID.
 * @param int|null $code_id  Optional discount code ID.
 * @return string The expiration date pattern, or empty string.
 */
function pmpro_get_set_expiration_date( $level_id, $code_id = null ) {
	if ( ! empty( $code_id ) && ! pmpro_discount_code_uses_level_pricing( $code_id ) ) {
		// Discount code expiration dates: pmprosed_{level_id}_{code_id}
		$set_expiration_date = get_option( 'pmprosed_' . intval( $level_id ) . '_' . intval( $code_id ), '' );
	} else {
		$set_expiration_date = get_option( 'pmprosed_' . intval( $level_id ), '' );
	}

	return $set_expiration_date;
}

/**
 * Check whether a date pattern is a fixed date that has already passed.
 *
 * Patterns with Y or M tokens always resolve to their next occurrence, so only
 * a fixed date such as "2022-12-31" can pass.
 *
 * @since 3.9.1
 *
 * @param string $date_pattern The date pattern to check.
 * @return bool True if the pattern resolves to a date before today.
 */
function pmpro_date_pattern_has_passed( $date_pattern ) {
	$resolved_date = pmpro_resolve_date_pattern( $date_pattern );
	return ! empty( $resolved_date ) && $resolved_date < date( 'Y-m-d', current_time( 'timestamp' ) );
}

/**
 * Get the checkout error for a level whose subscription delay or set expiration date is a fixed date that has already passed.
 *
 * Checkout can't give the member a first payment date or expiration date in the past.
 *
 * @since 3.9.1
 *
 * @param object $level The level object. When code_id is set, the discount code's settings are checked.
 * @return string The error message, or an empty string if neither date has passed.
 */
function pmpro_get_level_passed_date_error( $level ) {
	if ( empty( $level->id ) ) {
		return '';
	}

	$code_id = ! empty( $level->code_id ) ? $level->code_id : null;

	// Resolve the set expiration date the same way checkout does, including filters.
	$set_expiration_date      = pmpro_get_set_expiration_date( $level->id, $code_id );
	$resolved_expiration_date = ! empty( $set_expiration_date ) ? pmpro_resolve_expiration_date_pattern( $set_expiration_date ) : false;
	if ( ! empty( $resolved_expiration_date ) && $resolved_expiration_date < date( 'Y-m-d', current_time( 'timestamp' ) ) ) {
		return __( 'The expiration date for this membership level is in the past, so checkout cannot be completed. Please contact the site owner.', 'paid-memberships-pro' );
	}

	// Subscription delays only apply to recurring levels, and a number of days can't pass.
	if ( pmpro_isLevelRecurring( $level ) && pmpro_date_pattern_has_passed( pmpro_get_subscription_delay( $level->id, $code_id ) ) ) {
		return __( 'The subscription delay date for this membership level is in the past, so checkout cannot be completed. Please contact the site owner.', 'paid-memberships-pro' );
	}

	return '';
}

/**
 * Halt checkout if the level's subscription delay or set expiration date has already passed.
 *
 * @since 3.9.1
 *
 * @param object|null $level The level being checked out.
 */
function pmpro_checkout_check_passed_dates( $level ) {
	$error = pmpro_get_level_passed_date_error( $level );
	if ( ! empty( $error ) ) {
		pmpro_setMessage( $error, 'pmpro_error' );
	}
}
add_action( 'pmpro_checkout_preheader_after_get_level_at_checkout', 'pmpro_checkout_check_passed_dates' );

/**
 * Show a notice on PMPro admin pages listing the levels that allow signups but can't be checked out
 * because their subscription delay or set expiration date has already passed.
 *
 * @since 3.9.1
 */
function pmpro_passed_dates_admin_notice() {
	// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only: only decides which admin pages show the notice.
	if ( empty( $_REQUEST['page'] ) || 0 !== strpos( sanitize_text_field( wp_unslash( $_REQUEST['page'] ) ), 'pmpro' ) ) {
		return;
	}
	// phpcs:enable WordPress.Security.NonceVerification.Recommended

	if ( ! current_user_can( 'pmpro_membershiplevels' ) ) {
		return;
	}

	$level_links = array();
	foreach ( pmpro_getAllLevels( true ) as $level ) {
		if ( $level->allow_signups && pmpro_get_level_passed_date_error( $level ) ) {
			$level_links[] = '<a href="' . esc_url( add_query_arg( array( 'page' => 'pmpro-membershiplevels', 'edit' => $level->id ), admin_url( 'admin.php' ) ) ) . '">' . esc_html( $level->name ) . '</a>';
		}
	}

	if ( empty( $level_links ) ) {
		return;
	}
	?>
	<div class="notice notice-error">
		<p>
			<?php
			printf(
				// translators: %s is a comma-separated list of linked membership level names.
				wp_kses_post( __( '<strong>Checkout is blocked</strong> for these membership levels because their subscription delay or set expiration date has passed: %s. Edit each level to set a new date.', 'paid-memberships-pro' ) ),
				wp_kses_post( implode( ', ', $level_links ) )
			);
			?>
		</p>
	</div>
	<?php
}
add_action( 'admin_notices', 'pmpro_passed_dates_admin_notice' );

/**
 * Reject a custom pricing discount code whose own subscription delay or set expiration date has already passed.
 *
 * Percentage and fixed amount codes use the level's dates, which are checked at checkout.
 *
 * @since 3.9.1
 *
 * @param bool|string $okay     True if the code is okay, or false or an error message if not.
 * @param object      $dbcode   The discount code row.
 * @param int|string|array $level_id The level ID, or a comma-separated list or array of level IDs, being checked out.
 * @return bool|string The error message if a date has passed, otherwise $okay.
 */
function pmpro_check_discount_code_passed_dates( $okay, $dbcode, $level_id ) {
	if ( true !== $okay || empty( $dbcode->id ) || empty( $level_id ) || pmpro_discount_code_uses_level_pricing( $dbcode->id ) ) {
		return $okay;
	}

	// pmpro_checkDiscountCode() only flattens an array of level IDs when it checks the code's levels.
	$level_ids = is_array( $level_id ) ? $level_id : explode( ',', (string) $level_id );
	foreach ( array_map( 'intval', $level_ids ) as $code_level_id ) {
		$error = pmpro_get_level_passed_date_error( pmpro_get_discounted_level_for_code( $code_level_id, $dbcode ) );
		if ( ! empty( $error ) ) {
			return $error;
		}
	}

	return $okay;
}
add_filter( 'pmpro_check_discount_code', 'pmpro_check_discount_code_passed_dates', 10, 3 );

/**
 * Render a date pattern builder.
 *
 * Used on the Edit Level and Edit Discount Code pages. Outputs a mode select
 * plus per-mode inputs named "{$field_prefix}_mode", "{$field_prefix}_monthly_day",
 * "{$field_prefix}_yearly_month", "{$field_prefix}_yearly_day", and
 * "{$field_prefix}_custom". Visibility is handled by the declarative depends
 * engine in pmpro-admin.js; the parts are assembled into a date pattern at save
 * time by pmpro_get_date_pattern_from_request().
 *
 * @since 3.9
 *
 * @param string $field_prefix   Prefix for the input names and ids. Must be unique on the page.
 * @param string $existing_value The stored date pattern to preselect.
 */
function pmpro_render_date_pattern_builder( $field_prefix, $existing_value ) {
	$month_names = array(
		'01' => __( 'January', 'paid-memberships-pro' ), '02' => __( 'February', 'paid-memberships-pro' ),
		'03' => __( 'March', 'paid-memberships-pro' ), '04' => __( 'April', 'paid-memberships-pro' ),
		'05' => __( 'May', 'paid-memberships-pro' ), '06' => __( 'June', 'paid-memberships-pro' ),
		'07' => __( 'July', 'paid-memberships-pro' ), '08' => __( 'August', 'paid-memberships-pro' ),
		'09' => __( 'September', 'paid-memberships-pro' ), '10' => __( 'October', 'paid-memberships-pro' ),
		'11' => __( 'November', 'paid-memberships-pro' ), '12' => __( 'December', 'paid-memberships-pro' ),
	);

	// Parse the stored pattern into the builder's initial state. Anything that
	// isn't a valid monthly or yearly pattern - including unparseable values -
	// belongs in the custom box exactly as stored, so a resave can't change it.
	$mode           = '';
	$monthly_day    = '01';
	$yearly_month   = '01';
	$yearly_day     = '01';
	$custom_pattern = '';
	$existing_value = strtoupper( trim( (string) $existing_value ) );
	if ( pmpro_is_valid_date_pattern( $existing_value ) && preg_match( '/^Y-M-(\d{1,2})$/', $existing_value, $matches ) ) {
		$mode        = 'monthly';
		$monthly_day = str_pad( intval( $matches[1] ), 2, '0', STR_PAD_LEFT );
	} elseif ( pmpro_is_valid_date_pattern( $existing_value ) && preg_match( '/^Y-(\d{1,2})-(\d{1,2})$/', $existing_value, $matches ) ) {
		$mode         = 'yearly';
		$yearly_month = str_pad( intval( $matches[1] ), 2, '0', STR_PAD_LEFT );
		$yearly_day   = str_pad( intval( $matches[2] ), 2, '0', STR_PAD_LEFT );
	} elseif ( '' !== $existing_value ) {
		$mode           = 'custom';
		$custom_pattern = $existing_value;
	}

	$mode_id = $field_prefix . '_mode';
	?>
	<div class="pmpro_date_pattern_builder">
		<select name="<?php echo esc_attr( $mode_id ); ?>" id="<?php echo esc_attr( $mode_id ); ?>" aria-label="<?php esc_attr_e( 'Date pattern type', 'paid-memberships-pro' ); ?>">
			<option value=""><?php esc_html_e( 'Choose...', 'paid-memberships-pro' ); ?></option>
			<option value="monthly" <?php selected( $mode, 'monthly' ); ?>><?php esc_html_e( 'The same day each month', 'paid-memberships-pro' ); ?></option>
			<option value="yearly" <?php selected( $mode, 'yearly' ); ?>><?php esc_html_e( 'The same date each year', 'paid-memberships-pro' ); ?></option>
			<option value="custom" <?php selected( $mode, 'custom' ); ?>><?php esc_html_e( 'Custom pattern', 'paid-memberships-pro' ); ?></option>
		</select>
		<span class="<?php echo 'monthly' === $mode ? '' : 'pmpro-hidden'; ?>" data-pmpro-depends="<?php echo esc_attr( wp_json_encode( array( array( 'id' => $mode_id, 'value' => 'monthly' ) ) ) ); ?>">
			<?php esc_html_e( 'on the', 'paid-memberships-pro' ); ?>
			<select name="<?php echo esc_attr( $field_prefix ); ?>_monthly_day" aria-label="<?php esc_attr_e( 'Day of the month', 'paid-memberships-pro' ); ?>">
				<?php for ( $d = 1; $d <= 31; $d++ ) : ?>
					<option value="<?php echo esc_attr( str_pad( $d, 2, '0', STR_PAD_LEFT ) ); ?>" <?php selected( $monthly_day, str_pad( $d, 2, '0', STR_PAD_LEFT ) ); ?>><?php echo esc_html( $d ); ?></option>
				<?php endfor; ?>
			</select>
		</span>
		<span class="<?php echo 'yearly' === $mode ? '' : 'pmpro-hidden'; ?>" data-pmpro-depends="<?php echo esc_attr( wp_json_encode( array( array( 'id' => $mode_id, 'value' => 'yearly' ) ) ) ); ?>">
			<?php esc_html_e( 'on', 'paid-memberships-pro' ); ?>
			<select name="<?php echo esc_attr( $field_prefix ); ?>_yearly_month" aria-label="<?php esc_attr_e( 'Month', 'paid-memberships-pro' ); ?>">
				<?php foreach ( $month_names as $val => $name ) : ?>
					<option value="<?php echo esc_attr( $val ); ?>" <?php selected( $yearly_month, $val ); ?>><?php echo esc_html( $name ); ?></option>
				<?php endforeach; ?>
			</select>
			<select name="<?php echo esc_attr( $field_prefix ); ?>_yearly_day" aria-label="<?php esc_attr_e( 'Day of the month', 'paid-memberships-pro' ); ?>">
				<?php for ( $d = 1; $d <= 31; $d++ ) : ?>
					<option value="<?php echo esc_attr( str_pad( $d, 2, '0', STR_PAD_LEFT ) ); ?>" <?php selected( $yearly_day, str_pad( $d, 2, '0', STR_PAD_LEFT ) ); ?>><?php echo esc_html( $d ); ?></option>
				<?php endfor; ?>
			</select>
		</span>
		<span class="<?php echo 'custom' === $mode ? '' : 'pmpro-hidden'; ?>" data-pmpro-depends="<?php echo esc_attr( wp_json_encode( array( array( 'id' => $mode_id, 'value' => 'custom' ) ) ) ); ?>">
			<input type="text" name="<?php echo esc_attr( $field_prefix ); ?>_custom" placeholder="<?php echo esc_attr( sprintf( /* translators: %s: an example date pattern. */ __( 'e.g. %s', 'paid-memberships-pro' ), 'Y-01-01' ) ); ?>"
				value="<?php echo esc_attr( $custom_pattern ); ?>"
				aria-label="<?php esc_attr_e( 'Custom date pattern', 'paid-memberships-pro' ); ?>" />
			<p class="description">
				<?php
				echo esc_html(
					sprintf(
						/* translators: 1: the literal Y token, 2: the literal M token, 3 and 4: example date patterns. Do not translate the tokens or patterns. */
						__( 'Use %1$s or %2$s in place of the year or month to mean the next one that occurs, so %3$s is the next January 1 and %4$s is the next 15th of the month.', 'paid-memberships-pro' ),
						'Y',
						'M',
						'Y-01-01',
						'Y-M-15'
					)
				);
				?>
				<a href="<?php echo esc_url( 'https://www.paidmembershipspro.com/documentation/membership-levels/date-patterns/?utm_source=plugin&utm_medium=pmpro-membershiplevels&utm_campaign=documentation&utm_content=date-patterns' ); ?>" target="_blank" rel="nofollow noopener"><?php esc_html_e( 'Learn more about date patterns', 'paid-memberships-pro' ); ?></a>
			</p>
			<?php if ( pmpro_date_pattern_has_passed( $custom_pattern ) ) { ?>
				<div class="notice notice-alt notice-error inline">
					<p><?php esc_html_e( 'This date has already passed. Checkout will fail until you set a new date.', 'paid-memberships-pro' ); ?></p>
				</div>
			<?php } elseif ( '' !== $custom_pattern && ! pmpro_is_valid_date_pattern( $custom_pattern ) ) { ?>
				<div class="notice notice-alt notice-error inline">
					<p>
						<?php
						echo esc_html(
							sprintf(
								/* translators: 1 and 2: example date patterns. Do not translate the patterns. */
								__( 'This is not a valid date pattern, so it is ignored at checkout. Enter the year, month, and day in that order, separated by dashes, such as %1$s or %2$s.', 'paid-memberships-pro' ),
								'Y-12-31',
								( (int) current_time( 'Y' ) + 1 ) . '-12-31'
							)
						);
						?>
					</p>
				</div>
			<?php } ?>
		</span>
	</div>
	<?php
}

/**
 * Assemble a date pattern from a date pattern builder's submitted fields.
 *
 * @since 3.9
 *
 * @param string $field_prefix The prefix used when rendering the builder.
 * @return string The assembled date pattern, or empty string if no mode was chosen.
 */
function pmpro_get_date_pattern_from_request( $field_prefix ) {
	// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Only called while saving a level or discount code, after pmpro_membershiplevels_nonce or pmpro_discountcodes_nonce is verified with check_admin_referer().
	$mode = isset( $_REQUEST[ $field_prefix . '_mode' ] ) ? sanitize_text_field( wp_unslash( $_REQUEST[ $field_prefix . '_mode' ] ) ) : '';

	if ( 'monthly' === $mode ) {
		$day = isset( $_REQUEST[ $field_prefix . '_monthly_day' ] ) ? max( 1, min( 31, intval( $_REQUEST[ $field_prefix . '_monthly_day' ] ) ) ) : 1;
		return 'Y-M-' . str_pad( $day, 2, '0', STR_PAD_LEFT );
	}

	if ( 'yearly' === $mode ) {
		$month = isset( $_REQUEST[ $field_prefix . '_yearly_month' ] ) ? max( 1, min( 12, intval( $_REQUEST[ $field_prefix . '_yearly_month' ] ) ) ) : 1;
		$day   = isset( $_REQUEST[ $field_prefix . '_yearly_day' ] ) ? max( 1, min( 31, intval( $_REQUEST[ $field_prefix . '_yearly_day' ] ) ) ) : 1;
		return 'Y-' . str_pad( $month, 2, '0', STR_PAD_LEFT ) . '-' . str_pad( $day, 2, '0', STR_PAD_LEFT );
	}

	if ( 'custom' === $mode && isset( $_REQUEST[ $field_prefix . '_custom' ] ) ) {
		return strtoupper( trim( sanitize_text_field( wp_unslash( $_REQUEST[ $field_prefix . '_custom' ] ) ) ) );
	}
	// phpcs:enable WordPress.Security.NonceVerification.Recommended

	return '';
}
