<?php
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- CRUD class for PMPro custom tables, which have no WordPress API or object cache layer.

#[AllowDynamicProperties]
class PMPro_Membership_Level{

    function __construct( $id = NULL ) {
        if ( $id ) {
            return $this->get_membership_level( $id );
        } else {
            return $this->get_empty_membership_level();
        }
    }

    function __get( $key ) {
        if ( isset( $this->$key ) ) {
            $value = $this->$key;
        } else {
            $value = get_pmpro_membership_level_meta( $this->ID, $key, true );
        }
        
        return $value;
    }

    function get_empty_membership_level() {
        
        $this->ID = ''; // for backwards compatibility.
        $this->id = '';
        $this->name ='';
        $this->description = '';
        $this->confirmation = '';
        $this->initial_payment = '';
        $this->billing_amount = '';
        $this->cycle_number = '';
        $this->cycle_period = '';
        $this->billing_limit = '';
        $this->trial_amount = '';
        $this->trial_limit = '';
        $this->allow_signups = '';
        $this->expiration_number = '';
        $this->expiration_period = '';
        $this->categories = array(); // example array(1,2,4,6);

        return $this;

    }

    /**
     * Function to get the membership level object by ID.
     * @since 2.3
     */
    function get_membership_level( $id ) {

        $dblobj = $this->get_membership_level_object( $id );
        $categories = $this->get_membership_level_categories( $id );

        if ( ! empty( $dblobj ) ) {
            $this->ID = $dblobj->id;
            $this->id = $dblobj->id;
            $this->name = $dblobj->name;
            $this->description = $dblobj->description;
            $this->confirmation = $dblobj->confirmation;
            $this->initial_payment = $dblobj->initial_payment;
            $this->billing_amount = $dblobj->billing_amount;
            $this->cycle_number = $dblobj->cycle_number;
            $this->cycle_period = $dblobj->cycle_period;
            $this->billing_limit = $dblobj->billing_limit;
            $this->trial_amount = $dblobj->trial_amount;
            $this->trial_limit = $dblobj->trial_limit;
            $this->allow_signups = $dblobj->allow_signups;
            $this->expiration_number = $dblobj->expiration_number;
            $this->expiration_period = $dblobj->expiration_period;
            $this->categories = $categories;
        } else {
            return false;
        }

        return $this;
    }

    /**
     * Get a list of category ID's that belong to a membership level.
     * @since 2.3
     * @return array An array of category ID's.
     */
    function get_membership_level_categories( $id ) {
        global $wpdb;

        $dblc = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM $wpdb->pmpro_memberships_categories WHERE membership_id = %d", $id ), ARRAY_A );

        $category_array = array();

        foreach( $dblc as $category ) {
            $category_array[] = intval( $category['category_id'] );
        }
        
        return $category_array;
    }

    /**
     * Get the object of a membership level from the database.
     * @since 2.3
     * @return object The level object.
     */
    function get_membership_level_object( $id ) {
        global $wpdb;

        // Get the discount code object.
        $dcobj = $wpdb->get_row(
            $wpdb->prepare(
                "SELECT * 
                FROM $wpdb->pmpro_membership_levels
                WHERE id = %s",
                $id
            ),
            OBJECT   
        );

        return $dcobj;
    }

    /**
     * Save or update an existing level if the level exists.
     * @since 2.3
     */
    function save() {
        global $wpdb;

        if ( empty( $this->id ) ) {
            $before_action = 'pmpro_add_membership_level';
            $after_action = 'pmpro_added_membership_level';
        } else {
            $before_action = 'pmpro_update_membership_level';
            $after_action = 'pmpro_updated_membership_level';
        }

        do_action( $before_action, $this );

        pmpro_insert_or_replace(
			$wpdb->pmpro_membership_levels,
			array(
				'id'=> $this->id,
				'name' => $this->name,
				'description' => $this->description,
				'confirmation' => $this->confirmation,
				'initial_payment' => $this->initial_payment,
				'billing_amount' => $this->billing_amount,
				'cycle_number' => $this->cycle_number,
				'cycle_period' => $this->cycle_period,
				'billing_limit' => $this->billing_limit,
				'trial_amount' => $this->trial_amount,
				'trial_limit' => $this->trial_limit,
				'expiration_number' => $this->expiration_number,
				'expiration_period' => $this->expiration_period,
				'allow_signups' => $this->allow_signups
			),
			array(
				'%d',		//id
				'%s',		//name
				'%s',		//description
				'%s',		//confirmation
				'%f',		//initial_payment
				'%f',		//billing_amount
				'%d',		//cycle_number
				'%s',		//cycle_period
				'%d',		//billing_limit
				'%f',		//trial_amount
				'%d',		//trial_limit
				'%d',		//expiration_number
				'%s',		//expiration_period
				'%d',		//allow_signups
			)
        );

        if ( $wpdb->insert_id ) {
           $this->id = $wpdb->insert_id;
        }

        // Update term restrictions if there are categories set from $this.
        if ( isset( $this->categories ) && is_array( $this->categories ) ) {
            // Only keep term IDs that still exist before linking them to this level.
            $categories = array_filter( array_map( 'intval', $this->categories ), 'term_exists' );

            pmpro_updateMembershipCategories( $this->id, $categories );
        }
        
        do_action( $after_action, $this );
    }
    /**
     * Delete a membership level and related non-historical records.
     * @since 2.3
     */
	/**
	 * Count the active members and active subscriptions for this level.
	 *
	 * Like the Members List, memberships of users who were deleted from WordPress are not counted.
	 *
	 * @since TBD
	 *
	 * @return array {
	 *     @type int|null $members       Number of users with an active membership in this level. Null if they could not be counted.
	 *     @type int|null $subscriptions Number of active subscriptions for this level. Null if they could not be counted.
	 * }
	 */
	public function get_active_counts() {
		global $wpdb;

		$members       = $wpdb->get_var( $wpdb->prepare( "SELECT COUNT( DISTINCT mu.user_id ) FROM $wpdb->pmpro_memberships_users mu INNER JOIN $wpdb->users u ON mu.user_id = u.ID WHERE mu.membership_id = %d AND mu.status = 'active'", $this->id ) );
		$subscriptions = $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM $wpdb->pmpro_subscriptions WHERE membership_level_id = %d AND status = 'active'", $this->id ) );

		return array(
			'members'       => null === $members ? null : (int) $members,
			'subscriptions' => null === $subscriptions ? null : (int) $subscriptions,
		);
	}

	/**
	 * Delete this membership level.
	 *
	 * A level that still has active members or active subscriptions is not deleted.
	 * Members lose access as soon as their level is gone, so those members need to be
	 * moved or cancelled first. Past membership history for the level is kept.
	 *
	 * To tell a level in use apart from an error, check get_active_counts() first.
	 *
	 * @since TBD Refuses to delete a level in use, keeps membership history, and only returns a boolean.
	 *
	 * @return bool True if the level was deleted, false otherwise.
	 */
	function delete() {

		if ( empty( $this->id ) ) {
			return false;
		}

		// Only continue if we know that both counts are zero.
		$active_counts = $this->get_active_counts();
		if ( 0 !== $active_counts['members'] || 0 !== $active_counts['subscriptions'] ) {
			return false;
		}

		global $wpdb;

		do_action( 'pmpro_delete_membership_level', $this->id );

		$relationships_deleted = pmpro_delete_membership_level_relationships( $this->id );
		$level_deleted         = $wpdb->delete( $wpdb->pmpro_membership_levels, array( 'id' => $this->id ), array( '%d' ) );

		return false !== $relationships_deleted && ! empty( $level_deleted );
	}

} // end of class
