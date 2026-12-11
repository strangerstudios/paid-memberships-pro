<?php
/**
 * Register Paid Memberships Pro abilities for the WordPress Abilities API.
 *
 * @package PaidMembershipsPro
 * @since 3.9
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

add_action( 'wp_abilities_api_categories_init', 'pmpro_abilities_register_category' );
add_action( 'wp_abilities_api_init', 'pmpro_abilities_register_abilities' );

/**
 * Check whether the WordPress Abilities API is available.
 *
 * @since 3.9
 *
 * @return bool
 */
function pmpro_abilities_is_abilities_api_available() {
	return function_exists( 'wp_register_ability' )
		&& function_exists( 'wp_register_ability_category' )
		&& class_exists( 'WP_Ability' );
}

/**
 * Check whether PMPro can register abilities.
 *
 * @since 3.9
 *
 * @return bool
 */
function pmpro_abilities_can_boot() {
	/**
	 * Filter whether PMPro should register Abilities API categories and abilities.
	 *
	 * @since 3.9
	 *
	 * @param bool $enabled Whether ability registration is enabled.
	 */
	return pmpro_abilities_is_abilities_api_available()
		&& apply_filters( 'pmpro_enable_abilities_api', true );
}

/**
 * Register the PMPro ability category.
 *
 * @return void
 */
function pmpro_abilities_register_category() {
	if ( ! pmpro_abilities_can_boot() ) {
		return;
	}

	if ( function_exists( 'wp_has_ability_category' ) && wp_has_ability_category( 'pmpro' ) ) {
		return;
	}

	wp_register_ability_category(
		'pmpro',
		array(
			'label'       => __( 'Paid Memberships Pro', 'paid-memberships-pro' ),
			'description' => __( 'Membership management and commerce abilities provided by Paid Memberships Pro.', 'paid-memberships-pro' ),
		)
	);
}

/**
 * Register PMPro abilities.
 *
 * @return void
 */
function pmpro_abilities_register_abilities() {
	if ( ! pmpro_abilities_can_boot() ) {
		return;
	}

	$abilities = array(
		'pmpro/levels-query'              => pmpro_abilities_get_levels_query_definition(),
		'pmpro/level-create'              => pmpro_abilities_get_level_create_definition(),
		'pmpro/level-update'              => pmpro_abilities_get_level_update_definition(),
		'pmpro/level-delete'              => pmpro_abilities_get_level_delete_definition(),
		'pmpro/member-memberships-get'    => pmpro_abilities_get_member_memberships_definition(),
		'pmpro/member-membership-change'  => pmpro_abilities_get_member_membership_change_definition(),
		'pmpro/member-membership-cancel'  => pmpro_abilities_get_member_membership_cancel_definition(),
		'pmpro/orders-query'              => pmpro_abilities_get_orders_query_definition(),
		'pmpro/order-get'                 => pmpro_abilities_get_order_get_definition(),
		'pmpro/subscriptions-query'       => pmpro_abilities_get_subscriptions_query_definition(),
		'pmpro/subscription-get'          => pmpro_abilities_get_subscription_get_definition(),
		'pmpro/search-query'              => pmpro_abilities_get_search_query_definition(),
	);

	foreach ( $abilities as $name => $args ) {
		wp_register_ability( $name, $args );
	}
}

/**
 * Get the shared public MCP meta.
 *
 * @param array $annotations Ability annotations.
 * @return array
 */
function pmpro_abilities_get_public_meta( $annotations = array() ) {
	return array(
		'show_in_rest' => true,
		'annotations'  => wp_parse_args(
			$annotations,
			array(
				'readonly'    => null,
				'destructive' => null,
				'idempotent'  => null,
			)
		),
		'mcp'          => array(
			'public' => true,
			'type'   => 'tool',
		),
	);
}

/**
 * Get the generic pagination schema.
 *
 * @param array $item_schema Item schema.
 * @return array
 */
function pmpro_abilities_get_list_output_schema( $item_schema ) {
	return array(
		'type'       => 'object',
		'properties' => array(
			'items'  => array(
				'type'  => 'array',
				'items' => $item_schema,
			),
			'total'  => array(
				'type' => 'integer',
			),
			'page'   => array(
				'type' => 'integer',
			),
			'limit'  => array(
				'type' => 'integer',
			),
		),
	);
}

/**
 * Get the normalized level schema.
 *
 * @return array
 */
function pmpro_abilities_get_level_schema() {
	return array(
		'type'       => 'object',
		'properties' => array(
			'id'                => array( 'type' => 'integer' ),
			'name'              => array( 'type' => 'string' ),
			'description'       => array( 'type' => 'string' ),
			'allow_signups'     => array( 'type' => 'boolean' ),
			'initial_payment'   => array( 'type' => 'number' ),
			'billing_amount'    => array( 'type' => 'number' ),
			'cycle_number'      => array( 'type' => 'integer' ),
			'cycle_period'      => array( 'type' => 'string' ),
			'billing_limit'     => array( 'type' => 'integer' ),
			'trial_amount'      => array( 'type' => 'number' ),
			'trial_limit'       => array( 'type' => 'integer' ),
			'expiration_number' => array( 'type' => 'integer' ),
			'expiration_period' => array( 'type' => 'string' ),
		),
	);
}

/**
 * Get the normalized member level schema.
 *
 * @return array
 */
function pmpro_abilities_get_member_level_schema() {
	return array(
		'type'       => 'object',
		'properties' => array(
			'id'                => array( 'type' => 'integer' ),
			'name'              => array( 'type' => 'string' ),
			'description'       => array( 'type' => 'string' ),
			'status'            => array( 'type' => 'string' ),
			'startdate'         => array( 'type' => array( 'string', 'null' ) ),
			'enddate'           => array( 'type' => array( 'string', 'null' ) ),
			'initial_payment'   => array( 'type' => 'number' ),
			'billing_amount'    => array( 'type' => 'number' ),
			'cycle_number'      => array( 'type' => 'integer' ),
			'cycle_period'      => array( 'type' => 'string' ),
			'billing_limit'     => array( 'type' => 'integer' ),
			'trial_amount'      => array( 'type' => 'number' ),
			'trial_limit'       => array( 'type' => 'integer' ),
			'expiration_number' => array( 'type' => 'integer' ),
			'expiration_period' => array( 'type' => 'string' ),
		),
	);
}

/**
 * Get the normalized order schema.
 *
 * @return array
 */
function pmpro_abilities_get_order_schema() {
	return array(
		'type'       => 'object',
		'properties' => array(
			'id'                  => array( 'type' => 'integer' ),
			'code'                => array( 'type' => 'string' ),
			'user_id'             => array( 'type' => 'integer' ),
			'membership_level_id' => array( 'type' => 'integer' ),
			'status'              => array( 'type' => 'string' ),
			'total'               => array( 'type' => 'number' ),
			'subtotal'            => array( 'type' => 'number' ),
			'tax'                 => array( 'type' => 'number' ),
			'gateway'             => array( 'type' => 'string' ),
			'gateway_environment' => array( 'type' => 'string' ),
			'timestamp'           => array( 'type' => array( 'string', 'null' ) ),
		),
	);
}

/**
 * Get the normalized subscription schema.
 *
 * @return array
 */
function pmpro_abilities_get_subscription_schema() {
	return array(
		'type'       => 'object',
		'properties' => array(
			'id'                  => array( 'type' => 'integer' ),
			'user_id'             => array( 'type' => 'integer' ),
			'membership_level_id' => array( 'type' => 'integer' ),
			'status'              => array( 'type' => 'string' ),
			'gateway'             => array( 'type' => 'string' ),
			'startdate'           => array( 'type' => array( 'string', 'null' ) ),
			'enddate'             => array( 'type' => array( 'string', 'null' ) ),
			'next_payment_date'   => array( 'type' => array( 'string', 'null' ) ),
			'billing_amount'      => array( 'type' => 'number' ),
			'cycle_number'        => array( 'type' => 'integer' ),
			'cycle_period'        => array( 'type' => 'string' ),
			'billing_limit'       => array( 'type' => 'integer' ),
			'trial_amount'        => array( 'type' => 'number' ),
			'trial_limit'         => array( 'type' => 'integer' ),
		),
	);
}

/**
 * Build the memberships query definition.
 *
 * @return array
 */
function pmpro_abilities_get_levels_query_definition() {
	return array(
		'label'               => __( 'Query Membership Levels', 'paid-memberships-pro' ),
		'description'         => __( 'Query Paid Memberships Pro membership levels with pagination and optional text filtering.', 'paid-memberships-pro' ),
		'category'            => 'pmpro',
		'execute_callback'    => 'pmpro_abilities_execute_levels_query',
		'permission_callback' => 'pmpro_abilities_can_query_levels',
		'input_schema'        => array(
			'type'       => 'object',
			'default'    => array(
				'include_hidden' => false,
				'query'          => '',
				'limit'          => 20,
				'page'           => 1,
			),
			'properties' => array(
				'include_hidden' => array(
					'type' => 'boolean',
				),
				'query'          => array(
					'type' => 'string',
				),
				'limit'          => array(
					'type'    => 'integer',
					'minimum' => 1,
					'maximum' => 50,
				),
				'page'           => array(
					'type'    => 'integer',
					'minimum' => 1,
				),
			),
		),
		'output_schema'       => pmpro_abilities_get_list_output_schema( pmpro_abilities_get_level_schema() ),
		'meta'                => pmpro_abilities_get_public_meta(
			array(
				'readonly'    => true,
				'destructive' => false,
				'idempotent'  => true,
			)
		),
	);
}

/**
 * Build the member memberships get definition.
 *
 * @return array
 */
function pmpro_abilities_get_member_memberships_definition() {
	return array(
		'label'               => __( 'Get Member Memberships', 'paid-memberships-pro' ),
		'description'         => __( 'Retrieve the active membership assignments for a specific user. Set include_inactive to also return the user\'s past membership history.', 'paid-memberships-pro' ),
		'category'            => 'pmpro',
		'execute_callback'    => 'pmpro_abilities_execute_member_memberships_get',
		'permission_callback' => 'pmpro_abilities_can_manage_members',
		'input_schema'        => array(
			'type'       => 'object',
			'default'    => array(
				'include_inactive' => false,
			),
			'properties' => array(
				'user_id'          => array(
					'type' => 'integer',
				),
				'include_inactive' => array(
					'type' => 'boolean',
				),
			),
			'required'   => array( 'user_id' ),
		),
		'output_schema'       => array(
			'type'       => 'object',
			'properties' => array(
				'user_id'      => array( 'type' => 'integer' ),
				'memberships'  => array(
					'type'  => 'array',
					'items' => pmpro_abilities_get_member_level_schema(),
				),
				'membership_count' => array( 'type' => 'integer' ),
			),
		),
		'meta'                => pmpro_abilities_get_public_meta(
			array(
				'readonly'    => true,
				'destructive' => false,
				'idempotent'  => true,
			)
		),
	);
}

/**
 * Build the member membership change definition.
 *
 * @return array
 */
function pmpro_abilities_get_member_membership_change_definition() {
	return array(
		'label'               => __( 'Change Member Membership', 'paid-memberships-pro' ),
		'description'         => __( 'Administratively reassign a membership level directly through PMPro without running checkout or payment collection.', 'paid-memberships-pro' ),
		'category'            => 'pmpro',
		'execute_callback'    => 'pmpro_abilities_execute_member_membership_change',
		'permission_callback' => 'pmpro_abilities_can_manage_members',
		'input_schema'        => array(
			'type'       => 'object',
			'properties' => array(
				'user_id'          => array( 'type' => 'integer' ),
				'level_id'         => array( 'type' => 'integer' ),
				'old_level_status' => array( 'type' => 'string' ),
			),
			'required'   => array( 'user_id', 'level_id' ),
		),
		'output_schema'       => array(
			'type'       => 'object',
			'properties' => array(
				'success'              => array( 'type' => 'boolean' ),
				'status'               => array( 'type' => 'string' ),
				'user_id'              => array( 'type' => 'integer' ),
				'level_id'             => array( 'type' => 'integer' ),
				'previous_memberships' => array(
					'type'  => 'array',
					'items' => pmpro_abilities_get_member_level_schema(),
				),
				'current_memberships'  => array(
					'type'  => 'array',
					'items' => pmpro_abilities_get_member_level_schema(),
				),
				'message'              => array( 'type' => 'string' ),
			),
		),
		'meta'                => pmpro_abilities_get_public_meta(
			array(
				'readonly'    => false,
				'destructive' => true,
				'idempotent'  => true,
			)
		),
	);
}

/**
 * Build the member membership cancel definition.
 *
 * @return array
 */
function pmpro_abilities_get_member_membership_cancel_definition() {
	return array(
		'label'               => __( 'Cancel Member Membership', 'paid-memberships-pro' ),
		'description'         => __( 'Administratively cancel a specific active membership level for a user.', 'paid-memberships-pro' ),
		'category'            => 'pmpro',
		'execute_callback'    => 'pmpro_abilities_execute_member_membership_cancel',
		'permission_callback' => 'pmpro_abilities_can_manage_members',
		'input_schema'        => array(
			'type'       => 'object',
			'properties' => array(
				'user_id' => array( 'type' => 'integer' ),
				'level_id' => array( 'type' => 'integer' ),
			),
			'required'   => array( 'user_id', 'level_id' ),
		),
		'output_schema'       => array(
			'type'       => 'object',
			'properties' => array(
				'success'              => array( 'type' => 'boolean' ),
				'status'               => array( 'type' => 'string' ),
				'user_id'              => array( 'type' => 'integer' ),
				'level_id'             => array( 'type' => 'integer' ),
				'previous_memberships' => array(
					'type'  => 'array',
					'items' => pmpro_abilities_get_member_level_schema(),
				),
				'current_memberships'  => array(
					'type'  => 'array',
					'items' => pmpro_abilities_get_member_level_schema(),
				),
				'message'              => array( 'type' => 'string' ),
			),
		),
		'meta'                => pmpro_abilities_get_public_meta(
			array(
				'readonly'    => false,
				'destructive' => true,
				'idempotent'  => true,
			)
		),
	);
}

/**
 * Build the orders query definition.
 *
 * @return array
 */
function pmpro_abilities_get_orders_query_definition() {
	return array(
		'label'               => __( 'Query Orders', 'paid-memberships-pro' ),
		'description'         => __( 'Query PMPro orders with structured filters and pagination.', 'paid-memberships-pro' ),
		'category'            => 'pmpro',
		'execute_callback'    => 'pmpro_abilities_execute_orders_query',
		'permission_callback' => 'pmpro_abilities_can_manage_orders',
		'input_schema'        => array(
			'type'       => 'object',
			'default'    => array(
				'limit' => 20,
				'page'  => 1,
			),
			'properties' => array(
				'user_id'             => array( 'type' => 'integer' ),
				'membership_level_id' => array( 'type' => 'integer' ),
				'status'              => array( 'type' => 'string' ),
				'gateway'             => array( 'type' => 'string' ),
				'limit'               => array(
					'type'    => 'integer',
					'minimum' => 1,
					'maximum' => 50,
				),
				'page'                => array(
					'type'    => 'integer',
					'minimum' => 1,
				),
			),
		),
		'output_schema'       => pmpro_abilities_get_list_output_schema( pmpro_abilities_get_order_schema() ),
		'meta'                => pmpro_abilities_get_public_meta(
			array(
				'readonly'    => true,
				'destructive' => false,
				'idempotent'  => true,
			)
		),
	);
}

/**
 * Build the order get definition.
 *
 * @return array
 */
function pmpro_abilities_get_order_get_definition() {
	return array(
		'label'               => __( 'Get Order', 'paid-memberships-pro' ),
		'description'         => __( 'Retrieve a single PMPro order by internal ID or order code.', 'paid-memberships-pro' ),
		'category'            => 'pmpro',
		'execute_callback'    => 'pmpro_abilities_execute_order_get',
		'permission_callback' => 'pmpro_abilities_can_manage_orders',
		'input_schema'        => array(
			'type'       => 'object',
			'properties' => array(
				'order_id'   => array( 'type' => 'integer' ),
				'order_code' => array( 'type' => 'string' ),
			),
		),
		'output_schema'       => pmpro_abilities_get_order_schema(),
		'meta'                => pmpro_abilities_get_public_meta(
			array(
				'readonly'    => true,
				'destructive' => false,
				'idempotent'  => true,
			)
		),
	);
}

/**
 * Build the subscriptions query definition.
 *
 * @return array
 */
function pmpro_abilities_get_subscriptions_query_definition() {
	return array(
		'label'               => __( 'Query Subscriptions', 'paid-memberships-pro' ),
		'description'         => __( 'Query PMPro subscriptions with safe, redacted outputs suitable for REST and MCP surfaces.', 'paid-memberships-pro' ),
		'category'            => 'pmpro',
		'execute_callback'    => 'pmpro_abilities_execute_subscriptions_query',
		'permission_callback' => 'pmpro_abilities_can_manage_members',
		'input_schema'        => array(
			'type'       => 'object',
			'default'    => array(
				'limit' => 20,
				'page'  => 1,
			),
			'properties' => array(
				'user_id'             => array( 'type' => 'integer' ),
				'membership_level_id' => array( 'type' => 'integer' ),
				'status'              => array( 'type' => 'string' ),
				'gateway'             => array( 'type' => 'string' ),
				'limit'               => array(
					'type'    => 'integer',
					'minimum' => 1,
					'maximum' => 50,
				),
				'page'                => array(
					'type'    => 'integer',
					'minimum' => 1,
				),
			),
		),
		'output_schema'       => pmpro_abilities_get_list_output_schema( pmpro_abilities_get_subscription_schema() ),
		'meta'                => pmpro_abilities_get_public_meta(
			array(
				'readonly'    => true,
				'destructive' => false,
				'idempotent'  => true,
			)
		),
	);
}

/**
 * Build the subscription get definition.
 *
 * @return array
 */
function pmpro_abilities_get_subscription_get_definition() {
	return array(
		'label'               => __( 'Get Subscription', 'paid-memberships-pro' ),
		'description'         => __( 'Retrieve a single PMPro subscription using a privacy-filtered output contract.', 'paid-memberships-pro' ),
		'category'            => 'pmpro',
		'execute_callback'    => 'pmpro_abilities_execute_subscription_get',
		'permission_callback' => 'pmpro_abilities_can_manage_members',
		'input_schema'        => array(
			'type'       => 'object',
			'properties' => array(
				'subscription_id' => array( 'type' => 'integer' ),
			),
			'required'   => array( 'subscription_id' ),
		),
		'output_schema'       => pmpro_abilities_get_subscription_schema(),
		'meta'                => pmpro_abilities_get_public_meta(
			array(
				'readonly'    => true,
				'destructive' => false,
				'idempotent'  => true,
			)
		),
	);
}

/**
 * Build the search query definition.
 *
 * @return array
 */
function pmpro_abilities_get_search_query_definition() {
	return array(
		'label'               => __( 'Search PMPro Data', 'paid-memberships-pro' ),
		'description'         => __( 'Search PMPro users, subscriptions, orders, reports, levels, and discount codes using the same scoped buckets as the PMPro quick-search UI.', 'paid-memberships-pro' ),
		'category'            => 'pmpro',
		'execute_callback'    => 'pmpro_abilities_execute_search_query',
		'permission_callback' => 'pmpro_abilities_can_run_search_query',
		'input_schema'        => array(
			'type'       => 'object',
			'properties' => array(
				'query' => array(
					'type' => 'string',
				),
				'scope' => array(
					'type' => 'string',
					'enum' => array( 'all', 'users', 'subscriptions', 'orders', 'reports', 'levels', 'discount_codes' ),
				),
				'limit' => array(
					'type'    => 'integer',
					'minimum' => 1,
					'maximum' => 20,
				),
			),
			'required'   => array( 'query', 'scope' ),
		),
		'output_schema'       => array(
			'type'       => 'object',
			'properties' => array(
				'query'   => array( 'type' => 'string' ),
				'scope'   => array( 'type' => 'string' ),
				'results' => array(
					'type'  => 'array',
					'items' => array(
						'type'       => 'object',
						'properties' => array(
							'scope' => array( 'type' => 'string' ),
							'label' => array( 'type' => 'string' ),
							'items' => array(
								'type'  => 'array',
								'items' => array(
									'type'       => 'object',
									'properties' => array(
										'id'          => array( 'type' => 'string' ),
										'title'       => array( 'type' => 'string' ),
										'url'         => array( 'type' => 'string' ),
										'entity_type' => array( 'type' => 'string' ),
										'summary'     => array( 'type' => 'object' ),
									),
								),
							),
						),
					),
				),
			),
		),
		'meta'                => pmpro_abilities_get_public_meta(
			array(
				'readonly'    => true,
				'destructive' => false,
				'idempotent'  => true,
			)
		),
	);
}

/**
 * Get the confirmation rules shared by the level write ability descriptions.
 *
 * @since TBD
 *
 * @return string
 */
function pmpro_abilities_get_level_write_description_rules() {
	return implode(
		' ',
		array(
			__( 'The first call never changes anything: it returns a preview with the changes, the impact on existing members and subscriptions, plain-language notes, and a confirm token.', 'paid-memberships-pro' ),
			__( 'Show the person the preview in plain words, including what will NOT change, and wait for their explicit yes.', 'paid-memberships-pro' ),
			__( 'Only then call again with exactly the same input plus confirm set to the token. Never send confirm in the same turn you received the preview.', 'paid-memberships-pro' ),
			__( 'The token is tied to the current user and this exact input and expires after about 10 minutes; if anything differs, a fresh preview is returned and nothing changes.', 'paid-memberships-pro' ),
			__( 'Price, billing, trial, and expiration changes apply to new checkouts only: existing subscriptions keep billing the old amount at the payment gateway, and existing members keep their current end dates.', 'paid-memberships-pro' ),
			__( 'To retire a level, prefer pmpro/level-update with allow_signups set to false, which hides it from new checkouts while existing members keep it.', 'paid-memberships-pro' ),
			__( 'Deleting a level is refused while it has any active members or active subscriptions.', 'paid-memberships-pro' ),
		)
	);
}

/**
 * Get the input schema properties for level create and update.
 *
 * @since TBD
 *
 * @return array
 */
function pmpro_abilities_get_level_write_properties() {
	return array(
		'name'              => array( 'type' => 'string' ),
		'description'       => array( 'type' => 'string' ),
		'confirmation'      => array(
			'type'        => 'string',
			'description' => __( 'Message shown on the confirmation page after checkout.', 'paid-memberships-pro' ),
		),
		'initial_payment'   => array(
			'type'        => 'number',
			'minimum'     => 0,
			'description' => __( 'Amount charged at checkout.', 'paid-memberships-pro' ),
		),
		'billing_amount'    => array(
			'type'        => 'number',
			'minimum'     => 0,
			'description' => __( 'Recurring amount. Set to 0 for a level without recurring payments, which also clears the cycle, billing limit, and trial.', 'paid-memberships-pro' ),
		),
		'cycle_number'      => array(
			'type'        => 'integer',
			'minimum'     => 0,
			'description' => __( 'Bill every N cycle periods. Recurring levels bill at least every 1 period.', 'paid-memberships-pro' ),
		),
		'cycle_period'      => array(
			'type' => 'string',
			'enum' => array( 'Day', 'Week', 'Month', 'Year' ),
		),
		'billing_limit'     => array(
			'type'        => 'integer',
			'minimum'     => 0,
			'description' => __( 'Total number of recurring payments, including trial payments. 0 means bill until cancelled.', 'paid-memberships-pro' ),
		),
		'trial_amount'      => array(
			'type'        => 'number',
			'minimum'     => 0,
			'description' => __( 'Recurring amount charged during the trial.', 'paid-memberships-pro' ),
		),
		'trial_limit'       => array(
			'type'        => 'integer',
			'minimum'     => 0,
			'description' => __( 'Number of recurring payments at the trial amount. 0 means no trial.', 'paid-memberships-pro' ),
		),
		'expiration_number' => array(
			'type'        => 'integer',
			'minimum'     => 0,
			'description' => __( 'Membership ends after N expiration periods. 0 means it never expires.', 'paid-memberships-pro' ),
		),
		'expiration_period' => array(
			'type' => 'string',
			'enum' => array( 'Hour', 'Day', 'Week', 'Month', 'Year' ),
		),
		'allow_signups'     => array(
			'type'        => 'boolean',
			'description' => __( 'Whether new members can check out for this level.', 'paid-memberships-pro' ),
		),
		'group_id'          => array(
			'type'        => 'integer',
			'minimum'     => 1,
			'description' => __( 'Level group ID. New levels default to the first level group.', 'paid-memberships-pro' ),
		),
		'confirm'           => array(
			'type'        => 'string',
			'description' => __( 'Token from the preview. Send it only after the person has approved the preview.', 'paid-memberships-pro' ),
		),
	);
}

/**
 * Get the output schema shared by the level write abilities.
 *
 * @since TBD
 *
 * @return array
 */
function pmpro_abilities_get_level_write_output_schema() {
	$value_types = array( 'string', 'number', 'integer', 'boolean', 'null' );

	return array(
		'type'       => 'object',
		'properties' => array(
			'preview'    => array( 'type' => 'boolean' ),
			'success'    => array( 'type' => 'boolean' ),
			'status'     => array( 'type' => 'string' ),
			'level_id'   => array( 'type' => 'integer' ),
			'changes'    => array(
				'type'  => 'array',
				'items' => array(
					'type'       => 'object',
					'properties' => array(
						'field' => array( 'type' => 'string' ),
						'from'  => array( 'type' => $value_types ),
						'to'    => array( 'type' => $value_types ),
					),
				),
			),
			'impact'     => array(
				'type'       => 'object',
				'properties' => array(
					'active_members'                  => array( 'type' => 'integer' ),
					'active_subscriptions'            => array( 'type' => 'integer' ),
					'active_subscriptions_by_gateway' => array(
						'type'                 => 'object',
						'additionalProperties' => array( 'type' => 'integer' ),
					),
				),
			),
			'notes'      => array(
				'type'  => 'array',
				'items' => array( 'type' => 'string' ),
			),
			'confirm'    => array( 'type' => 'string' ),
			'expires_at' => array( 'type' => 'string' ),
			'error'      => array( 'type' => 'string' ),
			'level'      => pmpro_abilities_get_level_schema(),
			'message'    => array( 'type' => 'string' ),
		),
	);
}

/**
 * Build the level create definition.
 *
 * @since TBD
 *
 * @return array
 */
function pmpro_abilities_get_level_create_definition() {
	return array(
		'label'               => __( 'Create Membership Level', 'paid-memberships-pro' ),
		'description'         => __( 'Create a new membership level.', 'paid-memberships-pro' ) . ' ' . pmpro_abilities_get_level_write_description_rules(),
		'category'            => 'pmpro',
		'execute_callback'    => 'pmpro_abilities_execute_level_create',
		'permission_callback' => 'pmpro_abilities_can_query_levels',
		'input_schema'        => array(
			'type'       => 'object',
			'properties' => pmpro_abilities_get_level_write_properties(),
			'required'   => array( 'name' ),
		),
		'output_schema'       => pmpro_abilities_get_level_write_output_schema(),
		'meta'                => pmpro_abilities_get_public_meta(
			array(
				'readonly'    => false,
				'destructive' => false,
				'idempotent'  => false,
			)
		),
	);
}

/**
 * Build the level update definition.
 *
 * @since TBD
 *
 * @return array
 */
function pmpro_abilities_get_level_update_definition() {
	return array(
		'label'               => __( 'Update Membership Level', 'paid-memberships-pro' ),
		'description'         => __( 'Update the settings of an existing membership level. Send level_id and only the fields to change.', 'paid-memberships-pro' ) . ' ' . pmpro_abilities_get_level_write_description_rules(),
		'category'            => 'pmpro',
		'execute_callback'    => 'pmpro_abilities_execute_level_update',
		'permission_callback' => 'pmpro_abilities_can_query_levels',
		'input_schema'        => array(
			'type'       => 'object',
			'properties' => array_merge(
				array(
					'level_id' => array(
						'type'    => 'integer',
						'minimum' => 1,
					),
				),
				pmpro_abilities_get_level_write_properties()
			),
			'required'   => array( 'level_id' ),
		),
		'output_schema'       => pmpro_abilities_get_level_write_output_schema(),
		'meta'                => pmpro_abilities_get_public_meta(
			array(
				'readonly'    => false,
				'destructive' => false,
				'idempotent'  => true,
			)
		),
	);
}

/**
 * Build the level delete definition.
 *
 * @since TBD
 *
 * @return array
 */
function pmpro_abilities_get_level_delete_definition() {
	return array(
		'label'               => __( 'Delete Membership Level', 'paid-memberships-pro' ),
		'description'         => __( 'Delete a membership level that has no active members and no active subscriptions, along with its content restrictions, discount code links, and settings. Past membership history for the level is kept.', 'paid-memberships-pro' ) . ' ' . pmpro_abilities_get_level_write_description_rules(),
		'category'            => 'pmpro',
		'execute_callback'    => 'pmpro_abilities_execute_level_delete',
		'permission_callback' => 'pmpro_abilities_can_query_levels',
		'input_schema'        => array(
			'type'       => 'object',
			'properties' => array(
				'level_id' => array(
					'type'    => 'integer',
					'minimum' => 1,
				),
				'confirm'  => array(
					'type'        => 'string',
					'description' => __( 'Token from the preview. Send it only after the person has approved the preview.', 'paid-memberships-pro' ),
				),
			),
			'required'   => array( 'level_id' ),
		),
		'output_schema'       => pmpro_abilities_get_level_write_output_schema(),
		'meta'                => pmpro_abilities_get_public_meta(
			array(
				'readonly'    => false,
				'destructive' => true,
				'idempotent'  => true,
			)
		),
	);
}

/**
 * Check member-management permissions.
 *
 * @return bool
 */
function pmpro_abilities_can_manage_members() {
	if ( ! defined( 'PMPRO_VERSION' ) ) {
		return false;
	}

	$capability = function_exists( 'pmpro_get_edit_member_capability' ) ? pmpro_get_edit_member_capability() : 'pmpro_edit_members';

	return current_user_can( $capability ) || current_user_can( 'manage_options' );
}

/**
 * Check level-management permissions.
 *
 * @return bool
 */
function pmpro_abilities_can_query_levels() {
	if ( ! defined( 'PMPRO_VERSION' ) ) {
		return false;
	}

	return current_user_can( 'pmpro_membershiplevels' ) || current_user_can( 'manage_options' );
}

/**
 * Check order-management permissions.
 *
 * @return bool
 */
function pmpro_abilities_can_manage_orders() {
	if ( ! defined( 'PMPRO_VERSION' ) ) {
		return false;
	}

	return current_user_can( 'pmpro_orders' ) || current_user_can( 'manage_options' );
}

/**
 * Check search permissions based on requested scope.
 *
 * @param array $input Search input.
 * @return bool
 */
function pmpro_abilities_can_run_search_query( $input ) {
	if ( ! defined( 'PMPRO_VERSION' ) ) {
		return false;
	}

	$scope = isset( $input['scope'] ) ? $input['scope'] : 'all';

	$scope_map = array(
		'users'          => pmpro_abilities_can_manage_members(),
		'subscriptions'  => pmpro_abilities_can_manage_members(),
		'orders'         => pmpro_abilities_can_manage_orders(),
		'reports'        => current_user_can( 'pmpro_reports' ) || current_user_can( 'manage_options' ),
		'levels'         => current_user_can( 'pmpro_membershiplevels' ) || current_user_can( 'manage_options' ),
		'discount_codes' => current_user_can( 'pmpro_discountcodes' ) || current_user_can( 'manage_options' ),
	);

	if ( 'all' === $scope ) {
		return in_array( true, array_values( $scope_map ), true );
	}

	return ! empty( $scope_map[ $scope ] );
}

/**
 * Normalize an input array with defaults.
 *
 * @param array $input    Ability input.
 * @param array $defaults Default values.
 * @return array
 */
function pmpro_abilities_parse_input( $input, $defaults = array() ) {
	if ( ! is_array( $input ) ) {
		$input = array();
	}

	return wp_parse_args( $input, $defaults );
}

/**
 * Paginate an array of items.
 *
 * @param array $items Items.
 * @param int   $page  Page number.
 * @param int   $limit Page size.
 * @return array
 */
function pmpro_abilities_slice_items( array $items, $page, $limit ) {
	$offset = max( 0, ( $page - 1 ) * $limit );
	return array_slice( $items, $offset, $limit );
}

/**
 * Normalize a UNIX timestamp to ISO 8601.
 *
 * @param mixed $timestamp Timestamp.
 * @return string|null
 */
function pmpro_abilities_normalize_unix_timestamp( $timestamp ) {
	if ( empty( $timestamp ) || ! is_numeric( $timestamp ) ) {
		return null;
	}

	return gmdate( 'c', (int) $timestamp );
}

/**
 * Normalize a membership level object.
 *
 * @param object $level Level object.
 * @return array
 */
function pmpro_abilities_normalize_level( $level ) {
	return array(
		'id'                => isset( $level->id ) ? (int) $level->id : 0,
		'name'              => isset( $level->name ) ? (string) $level->name : '',
		'description'       => isset( $level->description ) ? wp_strip_all_tags( $level->description ) : '',
		'allow_signups'     => ! empty( $level->allow_signups ),
		'initial_payment'   => isset( $level->initial_payment ) ? (float) $level->initial_payment : 0.0,
		'billing_amount'    => isset( $level->billing_amount ) ? (float) $level->billing_amount : 0.0,
		'cycle_number'      => isset( $level->cycle_number ) ? (int) $level->cycle_number : 0,
		'cycle_period'      => isset( $level->cycle_period ) ? (string) $level->cycle_period : '',
		'billing_limit'     => isset( $level->billing_limit ) ? (int) $level->billing_limit : 0,
		'trial_amount'      => isset( $level->trial_amount ) ? (float) $level->trial_amount : 0.0,
		'trial_limit'       => isset( $level->trial_limit ) ? (int) $level->trial_limit : 0,
		'expiration_number' => isset( $level->expiration_number ) ? (int) $level->expiration_number : 0,
		'expiration_period' => isset( $level->expiration_period ) ? (string) $level->expiration_period : '',
	);
}

/**
 * Normalize a member level assignment.
 *
 * @param object $membership Membership object.
 * @return array
 */
function pmpro_abilities_normalize_member_level( $membership ) {
	return array(
		'id'                => isset( $membership->id ) ? (int) $membership->id : 0,
		'name'              => isset( $membership->name ) ? (string) $membership->name : '',
		'description'       => isset( $membership->description ) ? wp_strip_all_tags( $membership->description ) : '',
		'status'            => isset( $membership->status ) ? (string) $membership->status : 'active',
		'startdate'         => isset( $membership->startdate ) ? pmpro_abilities_normalize_unix_timestamp( $membership->startdate ) : null,
		'enddate'           => isset( $membership->enddate ) ? pmpro_abilities_normalize_unix_timestamp( $membership->enddate ) : null,
		'initial_payment'   => isset( $membership->initial_payment ) ? (float) $membership->initial_payment : 0.0,
		'billing_amount'    => isset( $membership->billing_amount ) ? (float) $membership->billing_amount : 0.0,
		'cycle_number'      => isset( $membership->cycle_number ) ? (int) $membership->cycle_number : 0,
		'cycle_period'      => isset( $membership->cycle_period ) ? (string) $membership->cycle_period : '',
		'billing_limit'     => isset( $membership->billing_limit ) ? (int) $membership->billing_limit : 0,
		'trial_amount'      => isset( $membership->trial_amount ) ? (float) $membership->trial_amount : 0.0,
		'trial_limit'       => isset( $membership->trial_limit ) ? (int) $membership->trial_limit : 0,
		'expiration_number' => isset( $membership->expiration_number ) ? (int) $membership->expiration_number : 0,
		'expiration_period' => isset( $membership->expiration_period ) ? (string) $membership->expiration_period : '',
	);
}

/**
 * Normalize an order object.
 *
 * @param MemberOrder $order Order object.
 * @return array
 */
function pmpro_abilities_normalize_order( $order ) {
	return array(
		'id'                  => (int) $order->id,
		'code'                => (string) $order->code,
		'user_id'             => (int) $order->user_id,
		'membership_level_id' => (int) $order->membership_id,
		'status'              => (string) $order->status,
		'total'               => (float) $order->total,
		'subtotal'            => (float) $order->subtotal,
		'tax'                 => (float) $order->tax,
		'gateway'             => (string) $order->gateway,
		'gateway_environment' => (string) $order->gateway_environment,
		'timestamp'           => (int) $order->timestamp > 0 ? gmdate( 'c', (int) $order->timestamp ) : null,
	);
}

/**
 * Normalize a subscription object.
 *
 * @param PMPro_Subscription $subscription Subscription object.
 * @return array
 */
function pmpro_abilities_normalize_subscription( $subscription ) {
	return array(
		'id'                  => (int) $subscription->get_id(),
		'user_id'             => (int) $subscription->get_user_id(),
		'membership_level_id' => (int) $subscription->get_membership_level_id(),
		'status'              => (string) $subscription->get_status(),
		'gateway'             => (string) $subscription->get_gateway(),
		'startdate'           => $subscription->get_startdate( 'c' ),
		'enddate'             => $subscription->get_enddate( 'c' ),
		'next_payment_date'   => $subscription->get_next_payment_date( 'c' ),
		'billing_amount'      => (float) $subscription->get_billing_amount(),
		'cycle_number'        => (int) $subscription->get_cycle_number(),
		'cycle_period'        => (string) $subscription->get_cycle_period(),
		'billing_limit'       => (int) $subscription->get_billing_limit(),
		'trial_amount'        => (float) $subscription->get_trial_amount(),
		'trial_limit'         => (int) $subscription->get_trial_limit(),
	);
}

/**
 * Validate and fetch a user.
 *
 * @param int $user_id User ID.
 * @return WP_User|WP_Error
 */
function pmpro_abilities_get_user_or_error( $user_id ) {
	$user = get_userdata( (int) $user_id );

	if ( ! $user ) {
		return new WP_Error(
			'pmpro_abilities_user_not_found',
			__( 'User not found.', 'paid-memberships-pro' ),
			array( 'status' => 404 )
		);
	}

	return $user;
}

/**
 * Execute memberships query.
 *
 * @param array $input Ability input.
 * @return array
 */
function pmpro_abilities_execute_levels_query( $input ) {
	if ( ! defined( 'PMPRO_VERSION' ) ) {
		return new WP_Error( 'pmpro_abilities_missing_pmpro', __( 'Paid Memberships Pro is not active.', 'paid-memberships-pro' ), array( 'status' => 503 ) );
	}

	$input          = pmpro_abilities_parse_input(
		$input,
		array(
			'include_hidden' => false,
			'query'          => '',
			'limit'          => 20,
			'page'           => 1,
		)
	);
	$include_hidden = rest_sanitize_boolean( $input['include_hidden'] );
	$query          = strtolower( trim( (string) $input['query'] ) );
	$limit          = max( 1, min( 50, (int) $input['limit'] ) );
	$page           = max( 1, (int) $input['page'] );
	$levels         = array_values( pmpro_getAllLevels( $include_hidden ) );

	if ( '' !== $query ) {
		$levels = array_values(
			array_filter(
				$levels,
				static function( $level ) use ( $query ) {
					$haystack = strtolower( wp_strip_all_tags( trim( $level->name . ' ' . $level->description ) ) );
					return false !== strpos( $haystack, $query );
				}
			)
		);
	}

	$total = count( $levels );
	$items = array_map( 'pmpro_abilities_normalize_level', pmpro_abilities_slice_items( $levels, $page, $limit ) );

	return array(
		'items' => $items,
		'total' => $total,
		'page'  => $page,
		'limit' => $limit,
	);
}

/**
 * Execute member memberships get.
 *
 * @param array $input Ability input.
 * @return array|WP_Error
 */
function pmpro_abilities_execute_member_memberships_get( $input ) {
	if ( ! defined( 'PMPRO_VERSION' ) ) {
		return new WP_Error( 'pmpro_abilities_missing_pmpro', __( 'Paid Memberships Pro is not active.', 'paid-memberships-pro' ), array( 'status' => 503 ) );
	}

	$user = pmpro_abilities_get_user_or_error( (int) $input['user_id'] );
	if ( is_wp_error( $user ) ) {
		return $user;
	}

	$include_inactive = ! empty( $input['include_inactive'] ) && rest_sanitize_boolean( $input['include_inactive'] );

	$memberships = pmpro_getMembershipLevelsForUser( $user->ID, $include_inactive );
	if ( ! is_array( $memberships ) ) {
		$memberships = array();
	}

	return array(
		'user_id'          => (int) $user->ID,
		'memberships'      => array_map( 'pmpro_abilities_normalize_member_level', $memberships ),
		'membership_count' => count( $memberships ),
	);
}

/**
 * Execute membership change.
 *
 * @param array $input Ability input.
 * @return array|WP_Error
 */
function pmpro_abilities_execute_member_membership_change( $input ) {
	global $pmpro_error;

	if ( ! defined( 'PMPRO_VERSION' ) ) {
		return new WP_Error( 'pmpro_abilities_missing_pmpro', __( 'Paid Memberships Pro is not active.', 'paid-memberships-pro' ), array( 'status' => 503 ) );
	}

	$user = pmpro_abilities_get_user_or_error( (int) $input['user_id'] );
	if ( is_wp_error( $user ) ) {
		return $user;
	}

	$level = pmpro_getLevel( (int) $input['level_id'] );
	if ( empty( $level ) ) {
		return new WP_Error( 'pmpro_abilities_level_not_found', __( 'Membership level not found.', 'paid-memberships-pro' ), array( 'status' => 404 ) );
	}

	$previous_memberships = pmpro_getMembershipLevelsForUser( $user->ID );
	if ( ! is_array( $previous_memberships ) ) {
		$previous_memberships = array();
	}

	$valid_old_level_statuses = array( 'inactive', 'changed', 'admin_changed', 'cancelled', 'admin_cancelled', 'expired' );
	$old_level_status         = ! empty( $input['old_level_status'] ) ? pmpro_sanitize_with_safelist( (string) $input['old_level_status'], $valid_old_level_statuses ) : 'admin_changed';
	if ( empty( $old_level_status ) ) {
		return new WP_Error(
			'pmpro_abilities_invalid_old_level_status',
			sprintf(
				/* translators: %s: comma-separated list of valid statuses */
				__( 'Invalid old level status. Valid values are: %s.', 'paid-memberships-pro' ),
				implode( ', ', $valid_old_level_statuses )
			),
			array( 'status' => 400 )
		);
	}
	$result = pmpro_changeMembershipLevel( (int) $level->id, (int) $user->ID, $old_level_status );

	$current_memberships = pmpro_getMembershipLevelsForUser( $user->ID );
	if ( ! is_array( $current_memberships ) ) {
		$current_memberships = array();
	}

	if ( false === $result ) {
		return new WP_Error(
			'pmpro_abilities_membership_change_failed',
			! empty( $pmpro_error ) ? $pmpro_error : __( 'PMPro could not change the membership level.', 'paid-memberships-pro' ),
			array( 'status' => 400 )
		);
	}

	$status  = null === $result ? 'unchanged' : 'changed';
	$message = 'unchanged' === $status
		? __( 'The user already has the requested membership level.', 'paid-memberships-pro' )
		: __( 'Membership level changed successfully. PMPro side effects and integrations were triggered.', 'paid-memberships-pro' );

	return array(
		'success'              => true,
		'status'               => $status,
		'user_id'              => (int) $user->ID,
		'level_id'             => (int) $level->id,
		'previous_memberships' => array_map( 'pmpro_abilities_normalize_member_level', $previous_memberships ),
		'current_memberships'  => array_map( 'pmpro_abilities_normalize_member_level', $current_memberships ),
		'message'              => $message,
	);
}

/**
 * Execute membership cancel.
 *
 * @param array $input Ability input.
 * @return array|WP_Error
 */
function pmpro_abilities_execute_member_membership_cancel( $input ) {
	global $pmpro_error;

	if ( ! defined( 'PMPRO_VERSION' ) ) {
		return new WP_Error( 'pmpro_abilities_missing_pmpro', __( 'Paid Memberships Pro is not active.', 'paid-memberships-pro' ), array( 'status' => 503 ) );
	}

	$user = pmpro_abilities_get_user_or_error( (int) $input['user_id'] );
	if ( is_wp_error( $user ) ) {
		return $user;
	}

	$level = pmpro_getLevel( (int) $input['level_id'] );
	if ( empty( $level ) ) {
		return new WP_Error( 'pmpro_abilities_level_not_found', __( 'Membership level not found.', 'paid-memberships-pro' ), array( 'status' => 404 ) );
	}

	$previous_memberships = pmpro_getMembershipLevelsForUser( $user->ID );
	if ( ! is_array( $previous_memberships ) ) {
		$previous_memberships = array();
	}

	$result = pmpro_cancelMembershipLevel( (int) $level->id, (int) $user->ID, 'admin_cancelled' );

	$current_memberships = pmpro_getMembershipLevelsForUser( $user->ID );
	if ( ! is_array( $current_memberships ) ) {
		$current_memberships = array();
	}

	if ( false === $result ) {
		return new WP_Error(
			'pmpro_abilities_membership_cancel_failed',
			! empty( $pmpro_error ) ? $pmpro_error : __( 'PMPro could not cancel the membership level.', 'paid-memberships-pro' ),
			array( 'status' => 400 )
		);
	}

	return array(
		'success'              => true,
		'status'               => 'cancelled',
		'user_id'              => (int) $user->ID,
		'level_id'             => (int) $level->id,
		'previous_memberships' => array_map( 'pmpro_abilities_normalize_member_level', $previous_memberships ),
		'current_memberships'  => array_map( 'pmpro_abilities_normalize_member_level', $current_memberships ),
		'message'              => __( 'Membership level cancelled successfully.', 'paid-memberships-pro' ),
	);
}

/**
 * Execute orders query.
 *
 * @param array $input Ability input.
 * @return array|WP_Error
 */
function pmpro_abilities_execute_orders_query( $input ) {
	if ( ! defined( 'PMPRO_VERSION' ) ) {
		return new WP_Error( 'pmpro_abilities_missing_pmpro', __( 'Paid Memberships Pro is not active.', 'paid-memberships-pro' ), array( 'status' => 503 ) );
	}

	$input = pmpro_abilities_parse_input(
		$input,
		array(
			'limit' => 20,
			'page'  => 1,
		)
	);
	$page   = max( 1, (int) $input['page'] );
	$limit  = max( 1, min( 50, (int) $input['limit'] ) );
	$offset = ( $page - 1 ) * $limit;

	$query_args = array();
	foreach ( array( 'user_id', 'membership_level_id', 'status', 'gateway' ) as $key ) {
		if ( isset( $input[ $key ] ) && '' !== $input[ $key ] && null !== $input[ $key ] ) {
			$query_args[ $key ] = $input[ $key ];
		}
	}

	$total = (int) MemberOrder::get_orders(
		array_merge(
			$query_args,
			array(
				'return_count' => true,
			)
		)
	);

	$orders = MemberOrder::get_orders(
		array_merge(
			$query_args,
			array(
				'limit'  => $limit,
				'offset' => $offset,
			)
		)
	);

	return array(
		'items' => array_map( 'pmpro_abilities_normalize_order', $orders ),
		'total' => $total,
		'page'  => $page,
		'limit' => $limit,
	);
}

/**
 * Execute order get.
 *
 * @param array $input Ability input.
 * @return array|WP_Error
 */
function pmpro_abilities_execute_order_get( $input ) {
	if ( ! defined( 'PMPRO_VERSION' ) ) {
		return new WP_Error( 'pmpro_abilities_missing_pmpro', __( 'Paid Memberships Pro is not active.', 'paid-memberships-pro' ), array( 'status' => 503 ) );
	}

	$order = null;
	if ( ! empty( $input['order_id'] ) ) {
		$order = MemberOrder::get_order( (int) $input['order_id'] );
	} elseif ( ! empty( $input['order_code'] ) ) {
		$order = new MemberOrder();
		$order->getMemberOrderByCode( (string) $input['order_code'] );
	}

	if ( empty( $order ) || empty( $order->id ) ) {
		return new WP_Error( 'pmpro_abilities_order_not_found', __( 'Order not found.', 'paid-memberships-pro' ), array( 'status' => 404 ) );
	}

	return pmpro_abilities_normalize_order( $order );
}

/**
 * Execute subscriptions query.
 *
 * @param array $input Ability input.
 * @return array|WP_Error
 */
function pmpro_abilities_execute_subscriptions_query( $input ) {
	if ( ! defined( 'PMPRO_VERSION' ) ) {
		return new WP_Error( 'pmpro_abilities_missing_pmpro', __( 'Paid Memberships Pro is not active.', 'paid-memberships-pro' ), array( 'status' => 503 ) );
	}

	$input = pmpro_abilities_parse_input(
		$input,
		array(
			'limit' => 20,
			'page'  => 1,
		)
	);
	$page   = max( 1, (int) $input['page'] );
	$limit  = max( 1, min( 50, (int) $input['limit'] ) );
	$offset = ( $page - 1 ) * $limit;

	$query_args = array();
	foreach ( array( 'user_id', 'membership_level_id', 'status', 'gateway' ) as $key ) {
		if ( isset( $input[ $key ] ) && '' !== $input[ $key ] && null !== $input[ $key ] ) {
			$query_args[ $key ] = $input[ $key ];
		}
	}

	$total = (int) PMPro_Subscription::get_subscriptions(
		array_merge(
			$query_args,
			array(
				'return_count' => true,
			)
		)
	);

	$subscriptions = PMPro_Subscription::get_subscriptions(
		array_merge(
			$query_args,
			array(
				'limit'  => $limit,
				'offset' => $offset,
			)
		)
	);

	return array(
		'items' => array_map( 'pmpro_abilities_normalize_subscription', $subscriptions ),
		'total' => $total,
		'page'  => $page,
		'limit' => $limit,
	);
}

/**
 * Execute subscription get.
 *
 * @param array $input Ability input.
 * @return array|WP_Error
 */
function pmpro_abilities_execute_subscription_get( $input ) {
	if ( ! defined( 'PMPRO_VERSION' ) ) {
		return new WP_Error( 'pmpro_abilities_missing_pmpro', __( 'Paid Memberships Pro is not active.', 'paid-memberships-pro' ), array( 'status' => 503 ) );
	}

	$subscription = new PMPro_Subscription( (int) $input['subscription_id'] );
	if ( empty( $subscription->get_id() ) ) {
		return new WP_Error( 'pmpro_abilities_subscription_not_found', __( 'Subscription not found.', 'paid-memberships-pro' ), array( 'status' => 404 ) );
	}

	return pmpro_abilities_normalize_subscription( $subscription );
}

/**
 * Execute search query.
 *
 * @param array $input Ability input.
 * @return array|WP_Error
 */
function pmpro_abilities_execute_search_query( $input ) {
	if ( ! defined( 'PMPRO_VERSION' ) ) {
		return new WP_Error( 'pmpro_abilities_missing_pmpro', __( 'Paid Memberships Pro is not active.', 'paid-memberships-pro' ), array( 'status' => 503 ) );
	}

	if ( ! class_exists( 'PMPro_REST_API_Routes' ) ) {
		return new WP_Error( 'pmpro_abilities_search_unavailable', __( 'PMPro quick search is unavailable.', 'paid-memberships-pro' ), array( 'status' => 500 ) );
	}

	$scope_map = array(
		'all'            => 'all',
		'users'          => 'users',
		'subscriptions'  => 'subscriptions',
		'orders'         => 'orders',
		'reports'        => 'reports',
		'levels'         => 'levels',
		'discount_codes' => 'discounts',
	);

	$scope      = isset( $scope_map[ $input['scope'] ] ) ? $scope_map[ $input['scope'] ] : 'all';
	$limit      = isset( $input['limit'] ) ? max( 1, min( 20, (int) $input['limit'] ) ) : 10;
	$request    = new WP_REST_Request( 'GET', '/pmpro/v1/quick_search' );
	$request->set_param( 'search', (string) $input['query'] );
	$request->set_param( 'type', $scope );
	$controller = new PMPro_REST_API_Routes();
	$response   = $controller->pmpro_rest_api_quick_search( $request, true, $limit );

	if ( is_wp_error( $response ) ) {
		return $response;
	}

	$data = $response instanceof WP_REST_Response ? $response->get_data() : array();
	if ( isset( $data['error'] ) ) {
		return new WP_Error( 'pmpro_abilities_search_failed', (string) $data['error'], array( 'status' => $response->get_status() ) );
	}

	$allowed_groups = array( 'users', 'subscriptions', 'orders', 'reports', 'levels', 'discounts' );
	$results        = array();

	foreach ( $allowed_groups as $group_key ) {
		if ( empty( $data[ $group_key ]['items'] ) || ! is_array( $data[ $group_key ]['items'] ) ) {
			continue;
		}

		$normalized_scope = 'discounts' === $group_key ? 'discount_codes' : $group_key;
		$items            = array();

		foreach ( array_slice( $data[ $group_key ]['items'], 0, $limit ) as $item ) {
			$url   = ! empty( $item['url'] ) ? esc_url_raw( $item['url'] ) : '';
			$title = ! empty( $item['label'] ) ? wp_strip_all_tags( (string) $item['label'] ) : '';
			$items[] = array(
				'id'          => $url ? $url : md5( $normalized_scope . '|' . $title ),
				'title'       => $title,
				'url'         => $url,
				'entity_type' => $normalized_scope,
				'summary'     => (object) array(),
			);
		}

		$results[] = array(
			'scope' => $normalized_scope,
			'label' => isset( $data[ $group_key ]['label'] ) ? wp_strip_all_tags( (string) $data[ $group_key ]['label'] ) : ucfirst( str_replace( '_', ' ', $normalized_scope ) ),
			'items' => $items,
		);
	}

	return array(
		'query'   => (string) $input['query'],
		'scope'   => (string) $input['scope'],
		'results' => $results,
	);
}

/**
 * Get the writable field values of a level, or the defaults for a new level.
 *
 * @since TBD
 *
 * @param PMPro_Membership_Level|null $level Level object.
 * @return array
 */
function pmpro_abilities_get_level_write_values( $level = null ) {
	if ( empty( $level ) || empty( $level->id ) ) {
		return array(
			'name'              => '',
			'description'       => '',
			'confirmation'      => '',
			'initial_payment'   => 0.0,
			'billing_amount'    => 0.0,
			'cycle_number'      => 0,
			'cycle_period'      => '',
			'billing_limit'     => 0,
			'trial_amount'      => 0.0,
			'trial_limit'       => 0,
			'expiration_number' => 0,
			'expiration_period' => '',
			'allow_signups'     => true,
			'group_id'          => 0,
		);
	}

	return array(
		'name'              => (string) $level->name,
		'description'       => (string) $level->description,
		'confirmation'      => (string) $level->confirmation,
		'initial_payment'   => (float) $level->initial_payment,
		'billing_amount'    => (float) $level->billing_amount,
		'cycle_number'      => (int) $level->cycle_number,
		'cycle_period'      => (string) $level->cycle_period,
		'billing_limit'     => (int) $level->billing_limit,
		'trial_amount'      => (float) $level->trial_amount,
		'trial_limit'       => (int) $level->trial_limit,
		'expiration_number' => (int) $level->expiration_number,
		'expiration_period' => (string) $level->expiration_period,
		'allow_signups'     => ! empty( $level->allow_signups ),
		'group_id'          => (int) pmpro_get_group_id_for_level( $level->id ),
	);
}

/**
 * Clear and default dependent level fields the same way the level edit screen does on save.
 *
 * @since TBD
 *
 * @param array $values Level field values.
 * @return array
 */
function pmpro_abilities_normalize_level_write_values( $values ) {
	if ( $values['billing_amount'] <= 0 ) {
		$values['billing_amount'] = 0.0;
		$values['cycle_number']   = 0;
		$values['cycle_period']   = '';
		$values['billing_limit']  = 0;
		$values['trial_amount']   = 0.0;
		$values['trial_limit']    = 0;
	} else {
		if ( $values['cycle_number'] < 1 ) {
			$values['cycle_number'] = 1;
		}
		if ( ! in_array( $values['cycle_period'], array( 'Day', 'Week', 'Month', 'Year' ), true ) ) {
			$values['cycle_period'] = 'Month';
		}
		if ( $values['trial_limit'] < 1 ) {
			$values['trial_amount'] = 0.0;
			$values['trial_limit']  = 0;
		}
	}

	if ( $values['expiration_number'] < 1 ) {
		$values['expiration_number'] = 0;
		$values['expiration_period'] = '';
	} elseif ( ! in_array( $values['expiration_period'], array( 'Hour', 'Day', 'Week', 'Month', 'Year' ), true ) ) {
		$values['expiration_period'] = 'Month';
	}

	return $values;
}

/**
 * Merge, sanitize, and validate requested level fields over the current values.
 *
 * @since TBD
 *
 * @param array $current Current level field values.
 * @param array $input   Ability input.
 * @return array|WP_Error
 */
function pmpro_abilities_prepare_level_write_values( $current, $input ) {
	global $allowedposttags;

	$values = $current;

	foreach ( array( 'name', 'description', 'confirmation' ) as $field ) {
		if ( isset( $input[ $field ] ) ) {
			$values[ $field ] = wp_kses( (string) $input[ $field ], $allowedposttags );
		}
	}

	foreach ( array( 'initial_payment', 'billing_amount', 'trial_amount' ) as $field ) {
		if ( isset( $input[ $field ] ) ) {
			$values[ $field ] = max( 0.0, (float) $input[ $field ] );
		}
	}

	foreach ( array( 'cycle_number', 'billing_limit', 'trial_limit', 'expiration_number' ) as $field ) {
		if ( isset( $input[ $field ] ) ) {
			$values[ $field ] = max( 0, (int) $input[ $field ] );
		}
	}

	if ( isset( $input['cycle_period'] ) ) {
		$values['cycle_period'] = pmpro_sanitize_with_safelist( (string) $input['cycle_period'], array( 'Day', 'Week', 'Month', 'Year' ) );
	}

	if ( isset( $input['expiration_period'] ) ) {
		$values['expiration_period'] = pmpro_sanitize_with_safelist( (string) $input['expiration_period'], array( 'Hour', 'Day', 'Week', 'Month', 'Year' ) );
	}

	if ( isset( $input['allow_signups'] ) ) {
		$values['allow_signups'] = rest_sanitize_boolean( $input['allow_signups'] );
	}

	if ( isset( $input['group_id'] ) ) {
		if ( empty( pmpro_get_level_group( (int) $input['group_id'] ) ) ) {
			return new WP_Error( 'pmpro_abilities_level_group_not_found', __( 'Level group not found.', 'paid-memberships-pro' ), array( 'status' => 404 ) );
		}
		$values['group_id'] = (int) $input['group_id'];
	}

	if ( '' === trim( wp_strip_all_tags( $values['name'] ) ) ) {
		return new WP_Error( 'pmpro_abilities_level_name_required', __( 'A level name is required.', 'paid-memberships-pro' ), array( 'status' => 400 ) );
	}

	return pmpro_abilities_normalize_level_write_values( $values );
}

/**
 * List the fields that differ between two sets of level values.
 *
 * @since TBD
 *
 * @param array $from Current values.
 * @param array $to   Requested values.
 * @return array
 */
function pmpro_abilities_get_level_changes( $from, $to ) {
	$changes = array();
	foreach ( $to as $field => $value ) {
		if ( $from[ $field ] !== $value ) {
			$changes[] = array(
				'field' => $field,
				'from'  => $from[ $field ],
				'to'    => $value,
			);
		}
	}

	return $changes;
}

/**
 * Count active members and active subscriptions for a level.
 *
 * @since TBD
 *
 * @param int $level_id Level ID.
 * @return array
 */
function pmpro_abilities_get_level_impact( $level_id ) {
	global $wpdb;

	$impact = array(
		'active_members'                  => 0,
		'active_subscriptions'            => 0,
		'active_subscriptions_by_gateway' => array(),
	);

	if ( ! empty( $level_id ) ) {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Queries PMPro custom tables, which have no WordPress API or object cache layer.
		$impact['active_members'] = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(DISTINCT user_id) FROM $wpdb->pmpro_memberships_users WHERE membership_id = %d AND status = 'active'", $level_id ) );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Queries PMPro custom tables, which have no WordPress API or object cache layer.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT gateway, COUNT(*) AS total FROM $wpdb->pmpro_subscriptions WHERE membership_level_id = %d AND status = 'active' GROUP BY gateway", $level_id ) );
		foreach ( $rows as $row ) {
			$impact['active_subscriptions_by_gateway'][ (string) $row->gateway ] = (int) $row->total;
			$impact['active_subscriptions'] += (int) $row->total;
		}
	}

	// Encode an empty gateway list as a JSON object.
	$impact['active_subscriptions_by_gateway'] = (object) $impact['active_subscriptions_by_gateway'];

	return $impact;
}

/**
 * Build plain-language notes about what a level change does and does not affect.
 *
 * @since TBD
 *
 * @param int   $level_id Level ID, or 0 for a new level.
 * @param array $changes  Field changes.
 * @param array $impact   Level impact counts.
 * @param array $values   Requested level values.
 * @return array
 */
function pmpro_abilities_get_level_change_notes( $level_id, $changes, $impact, $values ) {
	$notes   = array();
	$changed = wp_list_pluck( $changes, 'field' );

	if ( ! empty( $level_id ) ) {
		$billing_fields = array( 'initial_payment', 'billing_amount', 'cycle_number', 'cycle_period', 'billing_limit', 'trial_amount', 'trial_limit' );
		if ( array_intersect( $billing_fields, $changed ) ) {
			$notes[] = __( 'Price and billing changes apply to new checkouts only. Existing subscriptions keep billing the old amount at the payment gateway.', 'paid-memberships-pro' );
			if ( $impact['active_subscriptions'] > 0 ) {
				$notes[] = sprintf(
					/* translators: %d: number of active subscriptions */
					_n( '%d active subscription on this level will keep its current billing.', '%d active subscriptions on this level will keep their current billing.', $impact['active_subscriptions'], 'paid-memberships-pro' ),
					$impact['active_subscriptions']
				);
			}
		}

		if ( array_intersect( array( 'expiration_number', 'expiration_period' ), $changed ) ) {
			$notes[] = __( 'Expiration changes apply to new checkouts only. Existing members keep their current end dates.', 'paid-memberships-pro' );
		}

		if ( in_array( 'allow_signups', $changed, true ) && empty( $values['allow_signups'] ) ) {
			$notes[] = __( 'New checkouts for this level will be turned off. Existing members keep the level.', 'paid-memberships-pro' );
		}

		$notes[] = __( 'Fields not listed in changes stay the same.', 'paid-memberships-pro' );
	} elseif ( ! empty( $values['group_id'] ) ) {
		$group = pmpro_get_level_group( $values['group_id'] );
		if ( ! empty( $group ) ) {
			$notes[] = sprintf(
				/* translators: %s: level group name */
				__( 'The new level will be added to the "%s" level group.', 'paid-memberships-pro' ),
				$group->name
			);
		}
	}

	if ( $values['billing_amount'] > 0 && $values['expiration_number'] > 0 && ( empty( $level_id ) || array_intersect( array( 'billing_amount', 'expiration_number' ), $changed ) ) ) {
		$notes[] = __( 'This level has both a recurring payment and an expiration. When a membership expires, its subscription is cancelled too. Usually only one of these is needed.', 'paid-memberships-pro' );
	}

	return $notes;
}

/**
 * Get the current confirmation time bucket.
 *
 * @since TBD
 *
 * @return int
 */
function pmpro_abilities_get_level_confirm_bucket() {
	return (int) floor( time() / ( 10 * MINUTE_IN_SECONDS ) );
}

/**
 * Generate the confirm token for a level write.
 *
 * @since TBD
 *
 * @param string $ability  Ability name.
 * @param int    $level_id Level ID, or 0 for a new level.
 * @param array  $payload  Normalized requested changes.
 * @param int    $bucket   Time bucket.
 * @return string
 */
function pmpro_abilities_get_level_confirm_token( $ability, $level_id, $payload, $bucket ) {
	$data = wp_json_encode( array( $ability, (int) $level_id, $payload, get_current_user_id(), (int) $bucket ) );

	return hash_hmac( 'sha256', $data, wp_salt( 'auth' ) );
}

/**
 * Check a confirm token against the current and previous time buckets.
 *
 * @since TBD
 *
 * @param mixed  $token    Token from the ability input.
 * @param string $ability  Ability name.
 * @param int    $level_id Level ID, or 0 for a new level.
 * @param array  $payload  Normalized requested changes.
 * @return bool
 */
function pmpro_abilities_verify_level_confirm_token( $token, $ability, $level_id, $payload ) {
	if ( ! is_string( $token ) || '' === $token ) {
		return false;
	}

	$bucket = pmpro_abilities_get_level_confirm_bucket();
	foreach ( array( $bucket, $bucket - 1 ) as $check_bucket ) {
		if ( hash_equals( pmpro_abilities_get_level_confirm_token( $ability, $level_id, $payload, $check_bucket ), $token ) ) {
			return true;
		}
	}

	return false;
}

/**
 * Build a level write preview with a fresh confirm token.
 *
 * @since TBD
 *
 * @param string $ability  Ability name.
 * @param int    $level_id Level ID, or 0 for a new level.
 * @param array  $changes  Field changes.
 * @param array  $impact   Level impact counts.
 * @param array  $notes    Plain-language notes.
 * @param array  $payload  Normalized requested changes.
 * @param array  $input    Ability input.
 * @return array
 */
function pmpro_abilities_build_level_preview( $ability, $level_id, $changes, $impact, $notes, $payload, $input ) {
	$bucket  = pmpro_abilities_get_level_confirm_bucket();
	$preview = array(
		'preview'    => true,
		'level_id'   => (int) $level_id,
		'changes'    => $changes,
		'impact'     => $impact,
		'notes'      => $notes,
		'confirm'    => pmpro_abilities_get_level_confirm_token( $ability, $level_id, $payload, $bucket ),
		'expires_at' => gmdate( 'c', ( $bucket + 2 ) * 10 * MINUTE_IN_SECONDS ),
		'message'    => __( 'Nothing has changed yet. Show this preview to the person and wait for their explicit yes before calling again with the same input and this confirm token.', 'paid-memberships-pro' ),
	);

	if ( ! empty( $input['confirm'] ) ) {
		$preview['error'] = __( 'The confirm token does not match this change or has expired, so nothing was changed. The change differs from what was previewed. Show the person this new preview and ask again.', 'paid-memberships-pro' );
	}

	return $preview;
}

/**
 * Copy level field values onto a level object.
 *
 * @since TBD
 *
 * @param PMPro_Membership_Level $level  Level object.
 * @param array                  $values Level field values.
 * @return void
 */
function pmpro_abilities_apply_level_write_values( $level, $values ) {
	foreach ( $values as $field => $value ) {
		if ( 'group_id' === $field ) {
			continue;
		}
		$level->$field = 'allow_signups' === $field ? (int) $value : $value;
	}
}

/**
 * Delete a level and its non-historical relationships while keeping membership history.
 *
 * @since TBD
 *
 * @param int $level_id Level ID.
 * @return bool
 */
function pmpro_abilities_delete_level_keep_history( $level_id ) {
	global $wpdb;

	$level_id = (int) $level_id;

	do_action( 'pmpro_delete_membership_level', $level_id );

	$relationships_deleted = pmpro_delete_membership_level_relationships( $level_id );

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Queries PMPro custom tables, which have no WordPress API or object cache layer.
	$level_deleted = $wpdb->delete( $wpdb->pmpro_membership_levels, array( 'id' => $level_id ), array( '%d' ) );

	return false !== $relationships_deleted && ! empty( $level_deleted );
}

/**
 * Load a level for writing.
 *
 * @since TBD
 *
 * @param int $level_id Level ID.
 * @return PMPro_Membership_Level|WP_Error
 */
function pmpro_abilities_get_level_for_write( $level_id ) {
	global $wpdb;

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Queries PMPro custom tables, which have no WordPress API or object cache layer.
	$exists = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM $wpdb->pmpro_membership_levels WHERE id = %d LIMIT 1", (int) $level_id ) );
	if ( empty( $exists ) ) {
		return new WP_Error( 'pmpro_abilities_level_not_found', __( 'Membership level not found.', 'paid-memberships-pro' ), array( 'status' => 404 ) );
	}

	return new PMPro_Membership_Level( (int) $level_id );
}

/**
 * Execute level create.
 *
 * @since TBD
 *
 * @param array $input Ability input.
 * @return array|WP_Error
 */
function pmpro_abilities_execute_level_create( $input ) {
	if ( ! defined( 'PMPRO_VERSION' ) ) {
		return new WP_Error( 'pmpro_abilities_missing_pmpro', __( 'Paid Memberships Pro is not active.', 'paid-memberships-pro' ), array( 'status' => 503 ) );
	}

	$ability = 'pmpro/level-create';
	$input   = pmpro_abilities_parse_input( $input );
	$values  = pmpro_abilities_prepare_level_write_values( pmpro_abilities_get_level_write_values(), $input );
	if ( is_wp_error( $values ) ) {
		return $values;
	}

	if ( empty( $values['group_id'] ) ) {
		$groups             = pmpro_get_level_groups_in_order();
		$values['group_id'] = empty( $groups ) ? 0 : (int) reset( $groups )->id;
	}

	$changes = array();
	foreach ( $values as $field => $value ) {
		$changes[] = array(
			'field' => $field,
			'from'  => null,
			'to'    => $value,
		);
	}

	$impact = pmpro_abilities_get_level_impact( 0 );

	if ( ! pmpro_abilities_verify_level_confirm_token( isset( $input['confirm'] ) ? $input['confirm'] : '', $ability, 0, $changes ) ) {
		$notes = pmpro_abilities_get_level_change_notes( 0, $changes, $impact, $values );
		return pmpro_abilities_build_level_preview( $ability, 0, $changes, $impact, $notes, $changes, $input );
	}

	$level = new PMPro_Membership_Level();
	pmpro_abilities_apply_level_write_values( $level, $values );
	$level->save();

	if ( empty( $level->id ) ) {
		return new WP_Error( 'pmpro_abilities_level_create_failed', __( 'PMPro could not create the membership level.', 'paid-memberships-pro' ), array( 'status' => 500 ) );
	}

	if ( ! empty( $values['group_id'] ) ) {
		pmpro_add_level_to_group( $level->id, $values['group_id'] );
	}

	return array(
		'preview'  => false,
		'success'  => true,
		'status'   => 'created',
		'level_id' => (int) $level->id,
		'changes'  => $changes,
		'level'    => pmpro_abilities_normalize_level( new PMPro_Membership_Level( $level->id ) ),
		'message'  => __( 'Membership level created.', 'paid-memberships-pro' ),
	);
}

/**
 * Execute level update.
 *
 * @since TBD
 *
 * @param array $input Ability input.
 * @return array|WP_Error
 */
function pmpro_abilities_execute_level_update( $input ) {
	if ( ! defined( 'PMPRO_VERSION' ) ) {
		return new WP_Error( 'pmpro_abilities_missing_pmpro', __( 'Paid Memberships Pro is not active.', 'paid-memberships-pro' ), array( 'status' => 503 ) );
	}

	$ability = 'pmpro/level-update';
	$input   = pmpro_abilities_parse_input( $input );
	$level   = pmpro_abilities_get_level_for_write( (int) $input['level_id'] );
	if ( is_wp_error( $level ) ) {
		return $level;
	}

	$current = pmpro_abilities_get_level_write_values( $level );
	if ( ! array_intersect_key( $input, $current ) ) {
		return new WP_Error( 'pmpro_abilities_level_no_fields', __( 'Provide at least one level field to change.', 'paid-memberships-pro' ), array( 'status' => 400 ) );
	}

	$values = pmpro_abilities_prepare_level_write_values( $current, $input );
	if ( is_wp_error( $values ) ) {
		return $values;
	}

	$level_id = (int) $level->id;
	$changes  = pmpro_abilities_get_level_changes( pmpro_abilities_normalize_level_write_values( $current ), $values );

	if ( empty( $changes ) ) {
		return array(
			'preview'  => false,
			'success'  => true,
			'status'   => 'unchanged',
			'level_id' => $level_id,
			'changes'  => array(),
			'level'    => pmpro_abilities_normalize_level( $level ),
			'message'  => __( 'The level already has these values. Nothing was changed.', 'paid-memberships-pro' ),
		);
	}

	$impact = pmpro_abilities_get_level_impact( $level_id );

	if ( ! pmpro_abilities_verify_level_confirm_token( isset( $input['confirm'] ) ? $input['confirm'] : '', $ability, $level_id, $changes ) ) {
		$notes = pmpro_abilities_get_level_change_notes( $level_id, $changes, $impact, $values );
		return pmpro_abilities_build_level_preview( $ability, $level_id, $changes, $impact, $notes, $changes, $input );
	}

	pmpro_abilities_apply_level_write_values( $level, $values );
	$level->save();

	if ( in_array( 'group_id', wp_list_pluck( $changes, 'field' ), true ) ) {
		pmpro_add_level_to_group( $level_id, $values['group_id'] );
	}

	return array(
		'preview'  => false,
		'success'  => true,
		'status'   => 'updated',
		'level_id' => $level_id,
		'changes'  => $changes,
		'level'    => pmpro_abilities_normalize_level( new PMPro_Membership_Level( $level_id ) ),
		'message'  => __( 'Membership level updated. Existing members and subscriptions were not changed.', 'paid-memberships-pro' ),
	);
}

/**
 * Execute level delete.
 *
 * @since TBD
 *
 * @param array $input Ability input.
 * @return array|WP_Error
 */
function pmpro_abilities_execute_level_delete( $input ) {
	if ( ! defined( 'PMPRO_VERSION' ) ) {
		return new WP_Error( 'pmpro_abilities_missing_pmpro', __( 'Paid Memberships Pro is not active.', 'paid-memberships-pro' ), array( 'status' => 503 ) );
	}

	$ability = 'pmpro/level-delete';
	$input   = pmpro_abilities_parse_input( $input );
	$level   = pmpro_abilities_get_level_for_write( (int) $input['level_id'] );
	if ( is_wp_error( $level ) ) {
		return $level;
	}

	$level_id = (int) $level->id;
	$impact   = pmpro_abilities_get_level_impact( $level_id );

	if ( $impact['active_members'] > 0 || $impact['active_subscriptions'] > 0 ) {
		return new WP_Error(
			'pmpro_abilities_level_in_use',
			sprintf(
				/* translators: 1: number of active members, 2: number of active subscriptions */
				__( 'This level cannot be deleted while it has active members (%1$d) or active subscriptions (%2$d). Move those members to another level or cancel their memberships first. To stop new signups without deleting, use pmpro/level-update to set allow_signups to false.', 'paid-memberships-pro' ),
				$impact['active_members'],
				$impact['active_subscriptions']
			),
			array(
				'status' => 409,
				'impact' => $impact,
			)
		);
	}

	$changes = array(
		array(
			'field' => 'level',
			'from'  => (string) $level->name,
			'to'    => null,
		),
	);
	$payload = pmpro_abilities_get_level_write_values( $level );

	if ( ! pmpro_abilities_verify_level_confirm_token( isset( $input['confirm'] ) ? $input['confirm'] : '', $ability, $level_id, $payload ) ) {
		$notes = array(
			__( 'Deleting removes the level and its content restrictions, discount code links, level group assignment, and level settings. This cannot be undone.', 'paid-memberships-pro' ),
			__( 'Past membership history and orders for this level are kept.', 'paid-memberships-pro' ),
			__( 'To keep the level but stop new signups, use pmpro/level-update to set allow_signups to false instead.', 'paid-memberships-pro' ),
		);
		return pmpro_abilities_build_level_preview( $ability, $level_id, $changes, $impact, $notes, $payload, $input );
	}

	if ( ! pmpro_abilities_delete_level_keep_history( $level_id ) ) {
		return new WP_Error( 'pmpro_abilities_level_delete_failed', __( 'PMPro could not delete the membership level.', 'paid-memberships-pro' ), array( 'status' => 500 ) );
	}

	return array(
		'preview'  => false,
		'success'  => true,
		'status'   => 'deleted',
		'level_id' => $level_id,
		'changes'  => $changes,
		'message'  => __( 'Membership level deleted. Past membership history for this level was kept.', 'paid-memberships-pro' ),
	);
}
