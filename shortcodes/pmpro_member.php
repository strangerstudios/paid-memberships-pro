<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Shortcode to show a specific user field for the current user.
 *
 * Example: [pmpro_member field='last_name' levels='1,2,3']
 *
 * @since 3.9.4 The user_id attribute is no longer supported. Protected user meta is no longer shown, and admin-only user fields are not shown to members.
 *
 * @param array       $atts The shortcode attributes passed in.
 * @param string|null $content The content passed in or null if not set.
 * @param string      $shortcode_tag The name of the shortcode tag used.
 *
 * @return string The shortcode output.
 */
function pmpro_member_shortcode( $atts, $content = null, $shortcode_tag = '' ) {
	global $current_user;

	// The user_id attribute is no longer supported. Show nothing rather than a different user's information.
	if ( is_array( $atts ) && isset( $atts['user_id'] ) ) {
		pmpro_member_shortcode_record_issue( 'user_id' );
		return '';
	}

	// Get the attributes and their defaults.
	extract(
		shortcode_atts(
			array(
				'field'   => null,
				'levels'  => null,
				'group'   => null,
			),
			$atts
		)
	);

	// No user logged in, let's bail.
	$user_id = $current_user->ID;
	if ( ! $user_id ) {
		return;
	}
	$user = $current_user;


	// Bail if there's no field attribute.
	if ( empty( $field ) ) {
		return esc_html__( 'The "field" attribute is required in the pmpro_member shortcode.', 'paid-memberships-pro' );
	}

	// Get a list of fields related to the user's level.
	$pmpro_level_fields = array(
		'membership_id',
		'membership_name',
		'membership_description',
		'membership_confirmation',
		'membership_initial_payment',
		'membership_startdate',
		'membership_enddate',
		'level_cost',
	);

	// Get a list of fields related to the user's subscription.
	$pmpro_subscription_fields = array(
		'membership_billing_amount',
		'membership_cycle_number',
		'membership_cycle_period',
		'membership_billing_limit',
		'membership_trial_amount',
		'membership_trial_limit',
		'next_payment_date',
	);

	// Get a list of pmpro-related fields stored in user meta.
	// Note: Most of this information is no longer stored in user meta.
	//       These will likely be deprecated in the future. Use with caution.
	$pmpro_user_meta_fields = array(
		'bfirstname',
		'blastname',
		'baddress1',
		'baddress2',
		'bcity',
		'bstate',
		'bzipcode',
		'bcountry',
		'bphone',
		'bemail',
		'CardType',
		'AccountNumber',
		'ExpirationMonth',
		'ExpirationYear',
	);

	// Get a list of fields saved in the wp_users table.
	$user_column_fields = array(
		'user_login',
		'user_email',
		'user_url',
		'user_registered',
		'display_name',
	);

	// Get a list of date fields.
	$date_fields = array(
		'startdate',
		'enddate',
		'modified',
		'user_registered',
		'next_payment_date',
	);

	// Get a list of price fields.
	$price_fields = array(
		'initial_payment',
		'billing_amount',
		'trial_amount',
	);

	if ( in_array( $field, $pmpro_level_fields ) || in_array( $field, $pmpro_subscription_fields ) || 'level_meta_' === substr( $field, 0, 11 ) ) {
		// Fields about the user's membership or subscription.
		// Get the membership level to show.
		$membership_level = null;
		if ( empty( $levels ) && empty( $group ) ) {
			// Grab any one of the user's levels.
			$membership_level = pmpro_getMembershipLevelForUser( $user_id );
		} else {
			// Find a level from the list of levels or group.
			if ( ! empty( $levels ) ) {
				// Level IDs were passed in.
				$level_ids = explode( ',', $levels );
			} else {
				// A level group was passed in.
				$level_ids = wp_list_pluck( pmpro_get_levels_for_group( intval( $group ) ), 'id' );
			}

			// Grab the first level the user has from the list.
			foreach ( $level_ids as $level_id ) {
				$membership_level = pmpro_getSpecificMembershipLevelForUser( $user_id, $level_id );
				if ( ! empty( $membership_level ) ) {
					break;
				}
			}
		}

		if ( empty( $membership_level ) ) {
			// No level found.
			$r = '';
		} elseif ( in_array( $field, $pmpro_level_fields ) ) {
			// Membership level fields.
			if ( $field === 'level_cost' ) {
				// Special case for level_cost.
				$r = pmpro_getLevelCost( $membership_level, false, true );
			} else {
				// All other fields.
				$field = str_replace( 'membership_', '', $field );
				$r     = $membership_level->{$field};
			}
		} elseif( 'level_meta_' === substr( $field, 0, 11 ) ) {
			// Membership level meta fields.
			$r = get_pmpro_membership_level_meta( $membership_level->id, substr( $field, 11 ), true );
		} else {
			// Subscription fields.
			$subscriptions = PMPro_Subscription::get_subscriptions_for_user( $user_id, $membership_level->id );
			if ( empty( $subscriptions ) ) {
				// No subscription found.
				$r = '';
			} else {
				$field = str_replace( 'membership_', '', $field );
				$r     = call_user_func( array( $subscriptions[0], 'get_' . $field ) );
			}
		}
	} elseif ( in_array( $field, $pmpro_user_meta_fields ) ) {
		// PMPro-related fields stored in user meta, unless the meta key is protected.
		if ( is_protected_meta( 'pmpro_' . $field, 'user' ) ) {
			pmpro_member_shortcode_record_issue( 'field', $field );
			return '';
		}
		$field = 'pmpro_' . $field;
		$r = get_user_meta($user_id, $field, true );
	} elseif ( in_array( $field, $user_column_fields ) ) {
		// wp_users column.
		$r    = $user->{$field};
	} elseif ( $field === 'avatar' ) {
		// Get the user's avatar.
		$r = get_avatar( $user_id );
	} else {
		// Assume user meta, unless the meta key is protected.
		if ( is_protected_meta( $field, 'user' ) ) {
			pmpro_member_shortcode_record_issue( 'field', $field );
			return '';
		}

		// User fields that are only for admins are not shown to members. This matches who can see the field on the profile.
		if ( ! current_user_can( pmpro_get_edit_member_capability() ) ) {
			foreach ( PMPro_Field_Group::get_all() as $field_group ) {
				foreach ( $field_group->get_fields() as $group_field ) {
					if ( in_array( $field, array( $group_field->name, $group_field->meta_key ), true ) && in_array( $group_field->profile, array( 'admins', 'admin', 'only_admin' ), true ) ) {
						pmpro_member_shortcode_record_issue( 'field', $field );
						return '';
					}
				}
			}
		}

		$r = get_user_meta( $user_id, $field, true );
	}

	// Check for dates to reformat them.
	if ( in_array( $field, $date_fields ) ) {
		if ( empty( $r ) || $r === '0000-00-00 00:00:00' ) {
			$r = ''; // Empty date.
		} elseif ( is_numeric( $r ) ) {
			$r = date_i18n( get_option( 'date_format' ), $r ); // Timestamp.
		} else {
			$r = date_i18n( get_option( 'date_format' ), strtotime( $r, current_time( 'timestamp' ) ) ); // YYYY-MM-DD/etc format.
		}
	}

	// Check for prices to reformat them.
	if ( in_array( $field, $price_fields ) ) {
		if ( empty( $r ) || $r == '0.00' ) {
			$r = '';
		} else {
			$r = pmpro_escape_price( pmpro_formatPrice( $r ) );
		}
	}

	// If this is a user field, get the display value.
	$user_field = PMPro_Field_Group::get_field( $field );
	if ( ! empty( $user_field ) ) {
		$r = $user_field->displayValue( $r, false );
	}

	// Check for arrays to reformat them.
	if ( is_array( $r ) ) {
		$r = implode( ', ', $r );
	}

	/**
	 * Filter
	 */
	$r = apply_filters( 'pmpro_member_shortcode_field', $r, $user_id, $field );

	return $r;
}
add_shortcode( 'pmpro_member', 'pmpro_member_shortcode' );

/**
 * Keep track of a [pmpro_member] shortcode that could not be shown, so that admins can be told about it.
 *
 * @since 3.9.4
 *
 * @param string $reason Why the shortcode was not shown. Either 'user_id' or 'field'.
 * @param string $field  The field attribute that could not be shown, if that is the reason.
 */
function pmpro_member_shortcode_record_issue( $reason, $field = '' ) {
	// Issues already checked during this page load.
	static $checked = array();

	$field = sanitize_text_field( $field );

	// Only name the current post if its content has this problem. Otherwise the shortcode is in a widget, template or similar.
	$post    = get_post();
	$post_id = 0;
	if ( $post instanceof WP_Post && false !== strpos( $post->post_content, '[pmpro_member' ) ) {
		$problem = ( 'user_id' === $reason ) ? 'user_id' : $field;
		if ( '' !== $problem && false !== stripos( $post->post_content, $problem ) ) {
			$post_id = $post->ID;
		}
	}

	// Outside of a post, keep one entry per reason so that shortcodes in user-written content can't fill the list.
	if ( empty( $post_id ) ) {
		$field = '';
	}

	// Each issue is saved once, and we only keep a short list.
	$key = $post_id . ':' . $reason . ':' . $field;
	if ( isset( $checked[ $key ] ) ) {
		return;
	}
	$checked[ $key ] = true;

	$issues = get_option( 'pmpro_member_shortcode_issues', array() );
	if ( ! is_array( $issues ) ) {
		$issues = array();
	}

	if ( isset( $issues[ $key ] ) || count( $issues ) >= 50 ) {
		return;
	}

	$issues[ $key ] = array(
		'post_id' => $post_id,
		'reason'  => $reason,
		'field'   => $field,
	);
	update_option( 'pmpro_member_shortcode_issues', $issues, false );
}

/**
 * Show a notice on PMPro admin pages listing the [pmpro_member] shortcodes that could not be shown.
 *
 * @since 3.9.4
 */
function pmpro_member_shortcode_issues_admin_notice() {
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only: only decides which admin pages show the notice.
	if ( empty( $_REQUEST['page'] ) || 0 !== strpos( sanitize_text_field( wp_unslash( $_REQUEST['page'] ) ), 'pmpro' ) ) {
		return;
	}

	if ( ! current_user_can( 'manage_options' ) ) {
		return;
	}

	$issues = get_option( 'pmpro_member_shortcode_issues', array() );
	if ( empty( $issues ) || ! is_array( $issues ) ) {
		return;
	}

	$dismiss_url = wp_nonce_url( add_query_arg( 'pmpro_member_shortcode_issues_dismiss', '1' ), 'pmpro_member_shortcode_issues_dismiss' );
	?>
	<div class="notice notice-warning">
		<p><strong><?php esc_html_e( 'Some [pmpro_member] shortcodes on your site are no longer being shown.', 'paid-memberships-pro' ); ?></strong></p>
		<p><?php esc_html_e( 'The [pmpro_member] shortcode now only shows information about the logged-in user. The user_id attribute is no longer supported, and protected user meta and admin-only user fields are not shown to members. Please update or remove the shortcodes below.', 'paid-memberships-pro' ); ?></p>
		<ul class="ul-disc">
			<?php
			foreach ( $issues as $issue ) {
				// Where the shortcode is.
				$post = empty( $issue['post_id'] ) ? null : get_post( $issue['post_id'] );
				if ( empty( $post ) ) {
					$location = esc_html__( 'A widget, template, or other content outside of a post', 'paid-memberships-pro' );
				} else {
					$title     = get_the_title( $post );
					$title     = '' === $title ? '#' . $post->ID : $title;
					$edit_link = get_edit_post_link( $post->ID );
					$location  = empty( $edit_link ) ? esc_html( $title ) : '<a href="' . esc_url( $edit_link ) . '">' . esc_html( $title ) . '</a>';
				}

				// Why it is not shown.
				if ( 'user_id' === $issue['reason'] ) {
					$reason = esc_html__( 'uses the user_id attribute', 'paid-memberships-pro' );
				} elseif ( empty( $issue['field'] ) ) {
					$reason = esc_html__( 'uses a protected or admin-only field', 'paid-memberships-pro' );
				} else {
					// translators: %s is the value of the shortcode's field attribute.
					$reason = sprintf( esc_html__( 'uses the protected or admin-only field "%s"', 'paid-memberships-pro' ), esc_html( $issue['field'] ) );
				}
				?>
				<li><?php echo $location . ': ' . $reason; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped above. ?></li>
				<?php
			}
			?>
		</ul>
		<p><a class="button" href="<?php echo esc_url( $dismiss_url ); ?>"><?php esc_html_e( 'Dismiss', 'paid-memberships-pro' ); ?></a></p>
	</div>
	<?php
}
add_action( 'admin_notices', 'pmpro_member_shortcode_issues_admin_notice' );

/**
 * Clear the list of [pmpro_member] shortcodes that could not be shown when the notice is dismissed.
 * A shortcode that still can't be shown is added to the list again the next time it is viewed.
 *
 * @since 3.9.4
 */
function pmpro_member_shortcode_issues_dismiss() {
	if ( empty( $_REQUEST['pmpro_member_shortcode_issues_dismiss'] ) || ! current_user_can( 'manage_options' ) ) {
		return;
	}

	check_admin_referer( 'pmpro_member_shortcode_issues_dismiss' );
	delete_option( 'pmpro_member_shortcode_issues' );

	// Leave the dismiss link so that a reload doesn't clear issues recorded later.
	wp_safe_redirect( remove_query_arg( array( 'pmpro_member_shortcode_issues_dismiss', '_wpnonce' ) ) );
	exit;
}
add_action( 'admin_init', 'pmpro_member_shortcode_issues_dismiss' );

/**
 * Strip the [pmpro_member] shortcode from content if the current user can't edit users.
 *
 * @since 2.12.9

 * @param string|array $content The content to strip the shortcode from.
 *                              If an array is passed in, all elements
 *                              will be filtered recursively.
 *                              Non-strings are ignored.
 *
 * @return mixed The content with the shortcode removed. Will be the same type as the input.
 */
function pmpro_maybe_strip_member_shortcode( $content ) {
	// If the user can edit users, we don't need to strip the shortcode.
	if ( current_user_can( 'edit_users' ) ) {
		return $content;
	}

	// If an array is passed in, filter all elements recursively.
	if ( is_array( $content ) ) {
		foreach ( $content as $key => $value ) {
			$content[ $key ] = pmpro_maybe_strip_member_shortcode( $value );
		}
		return $content;
	}

	// If we're not looking at a string, just return it.
	if ( ! is_string( $content ) ) {
		return $content;
	}
	
	// Okay, we have a string, figure out the regex.
	$shortcodeRegex = get_shortcode_regex( array( 'pmpro_member' ) );	

	$blockWrapperPattern = "/<!-- wp:shortcode -->\s*$shortcodeRegex\s*<!-- \/wp:shortcode -->/s";
	$shortcodePattern = "/$shortcodeRegex/";

	// Repeat until nothing changes, since removing one shortcode can leave another behind (e.g. [pmpro_[pmpro_member]member]).
	do {
		$previous_content = $content;

		// Replace shortcode wrapped in block comments.
		$content = preg_replace( $blockWrapperPattern, '', $content );

		// Replace the shortcode by itself.
		$content = preg_replace( $shortcodePattern, '', $content );
	} while ( $content !== $previous_content );

	return $content;
}
// Run last so that kses and other save filters can't rebuild the shortcode after it is stripped.
add_filter( 'content_save_pre', 'pmpro_maybe_strip_member_shortcode', PHP_INT_MAX );
add_filter( 'excerpt_save_pre', 'pmpro_maybe_strip_member_shortcode', PHP_INT_MAX );
add_filter( 'widget_update_callback', 'pmpro_maybe_strip_member_shortcode' );

/**
 * Only allow those with the edit_users capability
 * to use the pmpro_member shortcode in post_meta.
 * Runs when post meta is added or updated.
 *
 * @since 2.12.9
 * @param int    $meta_id     ID of the meta data entry.
 * @param int    $object_id   ID of the object the meta is attached to.
 * @param string $meta_key    Meta key.
 * @param mixed  $_meta_value Meta value.
 * @return void
 */
function pmpro_maybe_strip_member_shortcode_from_post_meta( $meta_id, $object_id, $meta_key, $_meta_value ) {
	// Bail if the value is not a string or array.
	if ( ! is_string( $_meta_value ) && ! is_array( $_meta_value ) ) {
		return;
	}

	// Strip the shortcode from the meta value.
	$stripped_value = pmpro_maybe_strip_member_shortcode( $_meta_value );

	// If there was a change, save our stripped version.
	if ( $stripped_value !== $_meta_value ) {
		// Update only the meta row that fired the hook. Unlike update_post_meta(), this does not
		// unslash the value again, touch other rows with the same key, or redirect revisions to the parent post.
		update_metadata_by_mid( 'post', $meta_id, $stripped_value );
	}
}
add_action( 'added_post_meta', 'pmpro_maybe_strip_member_shortcode_from_post_meta', 10, 4 );
add_action( 'updated_post_meta', 'pmpro_maybe_strip_member_shortcode_from_post_meta', 10, 4 );
