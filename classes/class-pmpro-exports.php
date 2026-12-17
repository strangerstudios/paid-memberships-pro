<?php
/**
 *
 * Paid Memberships Pro — Exports via Action Scheduler (AS).
 *
 * This class provides an interface to schedule and manage export tasks.
 * It leverages our Action Scheduler class to handle background processing.
 *
 * @package pmpro_plugin
 * @subpackage classes
 * @since 3.7
 */

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Export queries read PMPro custom tables and user data in batches; there is no WordPress API or object cache layer for these.

class PMPro_Exports {
	/**
	 * Singleton instance.
	 *
	 * @var PMPro_Exports|null
	 */
	protected static $instance = null;

	/**
	 * Default chunk size.
	 *
	 * How many items (members, orders, etc.) are fetched/written per async batch when processing an export.
	 */
	protected $default_chunk_size = 250;

	/**
	 * Default async threshold. Filterable.
	 *
	 * The total count above which the export switches from synchronous (in the request) to asynchronous (Action Scheduler chunks).
	 */
	protected $default_async_threshold = 499;

	/**
	 * Whether the last process_export_chunk_record() call found another request writing the export.
	 *
	 * @since 3.9.1
	 *
	 * @var bool
	 */
	protected $last_chunk_busy = false;

	/** Default export file expiration time (in seconds).
	 *
	 * How long to keep export files available for download after generation.
	 */
	protected $default_export_exp = 6 * HOUR_IN_SECONDS;

	/**
	 * Pending post-serve cleanup context.
	 * Populated by export_can_access_restricted_files() and consumed by handle_restricted_file_served().
	 *
	 * @var array|null
	 */
	protected $pending_post_serve = null;

	/**
	 * Get singleton instance.
	 *
	 * @return PMPro_Exports
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Constructor sets up Action Scheduler hook.
	 */
	public function __construct() {
		// Background chunk processor.
		add_action( 'pmpro_export_process_chunk', array( $this, 'process_chunk' ), 10, 2 );
		// Scheduled file deletion handler.
		add_action( 'pmpro_export_delete_file', array( $this, 'delete_file_task' ), 10, 1 );
		// File access filter.
		add_filter( 'pmpro_can_access_restricted_file', array( $this, 'export_can_access_restricted_files' ), 10, 2 );
		// Post-serve cleanup (fires after readfile() confirms the file was delivered).
		add_action( 'pmpro_restricted_file_served', array( $this, 'handle_restricted_file_served' ), 10, 2 );
	}

	/**
	 * Allow access to export files for the requesting user if token/export_id validate.
	 *
	 * @param bool   $can_access Whether the user can access the file.
	 * @param string $file_dir   Directory of the restricted file.
	 * @return bool              Whether the user can access the file.
	 */
	public function export_can_access_restricted_files( $can_access, $file_dir ) {
		// Allow access to export files for the requesting user if token/export_id validate.
		if ( 'exports' === $file_dir ) {
			$current_user_id = get_current_user_id();
			$export_id       = isset( $_REQUEST['export_id'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['export_id'] ) ) : '';

			// Do not sanitize token; use raw-unslashed for proper HMAC compare.
			$token = isset( $_REQUEST['token'] ) ? wp_unslash( $_REQUEST['token'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Token is hashed and checked with hash_equals() in validate_file_access(); sanitizing could alter its bytes.
			$file  = isset( $_REQUEST['pmpro_restricted_file'] ) ? basename( sanitize_text_field( wp_unslash( $_REQUEST['pmpro_restricted_file'] ) ) ) : '';

			// Nonce verification.
			if ( isset( $_REQUEST['_wpnonce'] ) ) {
				$nonce = sanitize_text_field( wp_unslash( $_REQUEST['_wpnonce'] ) );
				if ( ! wp_verify_nonce( $nonce, 'pmpro_export_download_' . $export_id ) ) {
					return $can_access;
				}
			}
			if ( ! empty( $export_id ) && ! empty( $token ) && ! empty( $file ) ) {
				$can_access = $this->validate_file_access( $current_user_id, $export_id, $token, $file );
				// If access is granted, store cleanup context for after the file is confirmed served.
				// Actual cleanup runs in handle_restricted_file_served() once readfile() completes.
				if ( $can_access ) {
					$this->pending_post_serve = array(
						'user_id'   => $current_user_id,
						'export_id' => $export_id,
						'file'      => $file,
					);
				}
			}
		}
		return $can_access;
	}

	/**
	 * Cleanup export state after a successful download.
	 * Clears the active pointer and ephemeral transients and removes the stored export record.
	 * Leaves the file on disk.
	 *
	 * @param int    $current_user_id
	 * @param string $export_id
	 * @return void
	 */
	protected function cleanup_after_download( $current_user_id, $export_id, $type = '' ) {
		if ( empty( $current_user_id ) ) {
			return;
		}
		if ( empty( $type ) ) {
			$record = $this->get_export_record_for_user( $export_id, $current_user_id );
			if ( ! empty( $record['type'] ) ) {
				$type = $record['type'];
			}
		}
		// Delete the active export pointer for this type, unless a newer export has replaced it.
		if ( ! empty( $type ) && get_user_meta( $current_user_id, $this->get_active_meta_key( $type ), true ) === $export_id ) {
			delete_user_meta( $current_user_id, $this->get_active_meta_key( $type ) );
		}
		// Delete the export record stored under the owner.
		$key = $this->get_export_meta_key( $export_id );
		delete_user_meta( $current_user_id, $key );
		// Clear transients.
		delete_transient( 'pmpro_export_owner_' . $export_id );
		delete_transient( 'pmpro_export_token_' . $export_id );
	}

	/**
	 * Perform cleanup after a restricted export file has been successfully served.
	 * Fires on the pmpro_restricted_file_served action, which is triggered by
	 * pmpro_restricted_files_check_request() immediately after readfile() completes.
	 * This ensures the export record is only removed once file delivery is confirmed.
	 *
	 * @param string $file_dir Directory of the file that was served.
	 * @param string $file     File name of the file that was served.
	 * @return void
	 */
	public function handle_restricted_file_served( $file_dir, $file ) {
		if ( 'exports' !== $file_dir || empty( $this->pending_post_serve ) || $file !== $this->pending_post_serve['file'] ) {
			return;
		}
		$ctx                    = $this->pending_post_serve;
		$this->pending_post_serve = null;
		$this->cleanup_after_download( $ctx['user_id'], $ctx['export_id'] );
		$this->schedule_file_deletion( $ctx['file'], $this->default_export_exp, $ctx['user_id'], $ctx['export_id'] );
	}

	/**
	 * Schedule deletion of the exported file via Action Scheduler.
	 * Also passes user ID and export ID for post-deletion export record cleanup.
	 *
	 * @param string $file_name The file name within the exports restricted dir.
	 * @param int    $delay     Time from now (in seconds) to delete the file.
	 * @param int    $current_user_id The user ID of the export owner.
	 * @param string $export_id The export ID.
	 *
	 * @return void
	 */
	protected function schedule_file_deletion( $file_name, $delay, $current_user_id, $export_id ) {
		if ( empty( $file_name ) || ! is_string( $file_name ) || empty( $current_user_id ) || empty( $export_id ) ) {
			return;
		}
		$timestamp = time() + max( 0, (int) $delay );
		$data      = array(
			'filename'  => $file_name,
			'user_id'   => $current_user_id,
			'export_id' => $export_id,
		);
		PMPro_Action_Scheduler::instance()->maybe_add_task( 'pmpro_export_delete_file', $data, 'pmpro_async_tasks', $timestamp );
	}

	/**
	 * Action Scheduler task: delete a previously exported file.
	 *
	 * @param array $args Should contain 'file'.
	 * @return void
	 */
	public function delete_file_task( $data ) {
		if ( empty( $data['filename'] ) || ! is_string( $data['filename'] ) ) {
			return;
		}
		$file_path = $this->get_file_path( basename( $data['filename'] ) );
		if ( $file_path && file_exists( $file_path ) ) {
			wp_delete_file( $file_path );
			if ( ! empty( $data['user_id'] ) && ! empty( $data['export_id'] ) ) {
				$this->cleanup_after_download( $data['user_id'], $data['export_id'] );
			}
		}
	}


	/**
	 * Export type configurations.
	 *
	 * @return array
	 */
	protected function get_export_type_configs() {

		$configs = array(
			'members' => array(
				'capabilities'           => array( 'pmpro_memberslistcsv', 'manage_options' ),
				'sanitize_filters'       => 'sanitize_members_filters',
				'count_total'            => 'members_count_total',
				'fetch_ids'              => 'members_fetch_ids_chunk',
				'write_rows'             => 'members_write_rows',
				'chunk_size_filter'      => 'pmpro_members_export_chunk_size',
				'async_threshold_filter' => 'pmpro_members_export_async_threshold',
				'file_prefix'            => 'members',
			),
			'orders'  => array(
				'capabilities'           => array( 'pmpro_orderscsv', 'manage_options' ),
				'sanitize_filters'       => 'sanitize_orders_filters',
				'count_total'            => 'orders_count_total',
				'fetch_ids'              => 'orders_fetch_ids_chunk',
				'write_rows'             => 'orders_write_rows',
				'chunk_size_filter'      => 'pmpro_orders_export_chunk_size',
				'async_threshold_filter' => 'pmpro_orders_export_async_threshold',
				'file_prefix'            => 'orders',
			),
		);

		return apply_filters( 'pmpro_export_type_configs', $configs );
	}

	/**
	 * Return config for a type if available.
	 *
	 * @param string $type
	 * @return array|null
	 */
	protected function get_type_config( $type ) {
		$configs = $this->get_export_type_configs();
		return isset( $configs[ $type ] ) ? $configs[ $type ] : null;
	}

	/**
	 * Check if a user can export the given type.
	 *
	 * @param string $type
	 * @param int    $user_id
	 * @return bool
	 */
	public function user_can_export( $type, $user_id = 0 ) {
		$config = $this->get_type_config( $type );
		if ( empty( $config ) ) {
			return false;
		}
		$user_id = $user_id ? (int) $user_id : get_current_user_id();
		if ( empty( $user_id ) ) {
			return false;
		}
		if ( empty( $config['capabilities'] ) || ! is_array( $config['capabilities'] ) ) {
			return user_can( $user_id, 'manage_options' );
		}

		foreach ( $config['capabilities'] as $capability ) {
			if ( user_can( $user_id, $capability ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Get chunk size for a type.
	 *
	 * @param string $type
	 * @return int
	 */
	protected function get_chunk_size_for_type( $type ) {
		$config     = $this->get_type_config( $type );
		$chunk_size = $this->default_chunk_size;

		if ( $config && ! empty( $config['chunk_size_filter'] ) ) {
			$chunk_size = (int) apply_filters( $config['chunk_size_filter'], $chunk_size );
		}

		// Legacy filter for orders export loop size.
		if ( 'orders' === $type ) {
			$chunk_size = (int) apply_filters( 'pmpro_set_max_orders_per_export_loop', $chunk_size );
		}

		if ( $chunk_size < 1 ) {
			$chunk_size = $this->default_chunk_size;
		}
		return $chunk_size;
	}

	/**
	 * Get async threshold for a type.
	 *
	 * @param string $type
	 * @return int
	 */
	protected function get_async_threshold_for_type( $type ) {
		$config    = $this->get_type_config( $type );
		$threshold = $this->default_async_threshold;

		if ( $config && ! empty( $config['async_threshold_filter'] ) ) {
			$threshold = (int) apply_filters( $config['async_threshold_filter'], $threshold );
		}

		if ( $threshold < 1 ) {
			$threshold = $this->default_async_threshold;
		}
		return $threshold;
	}

	/**
	 * Sanitize filters for a given type.
	 *
	 * @param string $type
	 * @param array  $args
	 * @return array
	 */
	protected function sanitize_filters_for_type( $type, $args ) {
		$config = $this->get_type_config( $type );
		if ( empty( $config ) || empty( $config['sanitize_filters'] ) ) {
			return array();
		}

		$callback = $config['sanitize_filters'];
		if ( is_string( $callback ) && method_exists( $this, $callback ) ) {
			return $this->{$callback}( $args );
		}

		if ( is_callable( $callback ) ) {
			return call_user_func( $callback, $args );
		}

		return array();
	}

	/**
	 * Count total rows for a type.
	 *
	 * @param string $type
	 * @param array  $filters
	 * @return int
	 */
	protected function count_total_for_type( $type, $filters ) {
		$config = $this->get_type_config( $type );
		if ( empty( $config ) || empty( $config['count_total'] ) ) {
			return 0;
		}
		$callback = $config['count_total'];

		if ( is_string( $callback ) && method_exists( $this, $callback ) ) {
			return (int) $this->{$callback}( $filters );
		}
		if ( is_callable( $callback ) ) {
			return (int) call_user_func( $callback, $filters );
		}
		return 0;
	}

	/**
	 * Fetch IDs for a type chunk.
	 *
	 * @param string $type
	 * @param array  $filters
	 * @param int    $offset
	 * @param int    $limit
	 * @return array|\WP_Error
	 */
	protected function fetch_ids_for_type( $type, $filters, $offset, $limit ) {
		$config = $this->get_type_config( $type );
		if ( empty( $config ) || empty( $config['fetch_ids'] ) ) {
			return array();
		}
		$callback = $config['fetch_ids'];

		if ( is_string( $callback ) && method_exists( $this, $callback ) ) {
			return $this->{$callback}( $filters, $offset, $limit );
		}
		if ( is_callable( $callback ) ) {
			return call_user_func( $callback, $filters, $offset, $limit );
		}
		return array();
	}

	/**
	 * Write rows for a type chunk.
	 *
	 * @param string $type
	 * @param array  $export
	 * @param array  $ids
	 * @param bool   $write_header
	 * @return int|\WP_Error
	 */
	protected function write_rows_for_type( $type, $export, $ids, $write_header ) {
		$config = $this->get_type_config( $type );
		if ( empty( $config ) || empty( $config['write_rows'] ) ) {
			return 0;
		}
		$callback = $config['write_rows'];

		if ( is_string( $callback ) && method_exists( $this, $callback ) ) {
			return $this->{$callback}( $export, $ids, $write_header );
		}
		if ( is_callable( $callback ) ) {
			return call_user_func( $callback, $export, $ids, $write_header );
		}
		return 0;
	}

	/**
	 * Build a file name for a type/export id.
	 *
	 * @param string $type
	 * @param string $export_id
	 * @param array  $filters
	 * @return string
	 */
	protected function get_file_name_for_type( $type, $export_id, $filters = array() ) {
		$config      = $this->get_type_config( $type );
		$file_prefix = $type;
		if ( $config && ! empty( $config['file_prefix'] ) ) {
			$file_prefix = $config['file_prefix'];
		}
		$file_name = $file_prefix . '-' . $export_id . '.csv';
		$file_name = apply_filters( 'pmpro_export_file_name', $file_name, $type, $export_id, $filters );
		return sanitize_file_name( $file_name );
	}

	/**
	 * Start an export. Routes to type-specific create routine.
	 * Decides sync (original) vs async (new) method based on threshold.
	 *
	 * @param string $type Export type (currently supports 'members').
	 * @param array  $args Filters, e.g., ['l' => ..., 's' => ...].
	 * @param bool   $force_async Force background processing (for testing).
	 * @return array Result including export_id, status, counts, and optional download_url or error.
	 */
	public function start_export( $type, $args = array(), $force_async = false ) {
		$config = $this->get_type_config( $type );
		if ( empty( $config ) ) {
			return array( 'error' => __( 'Unsupported export type.', 'paid-memberships-pro' ) );
		}

		$user_id = get_current_user_id();
		if ( empty( $user_id ) ) {
			return array( 'error' => __( 'Not logged in.', 'paid-memberships-pro' ) );
		}

		if ( ! $this->user_can_export( $type, $user_id ) ) {
			return array( 'error' => __( 'You do not have permission to export this data.', 'paid-memberships-pro' ) );
		}

		// Normalize and sanitize args.
		$filters = $this->sanitize_filters_for_type( $type, $args );

		// If an active export for this type and these filters exists for the user, return it instead of creating a new one.
		$active = $this->get_active_export_for_user( $user_id, $type );
		if ( $active && $active['filters'] == $filters && ! in_array( $active['status'], array( 'complete', 'error', 'cancelled' ), true ) ) {
			return $this->format_public_export_response( $active );
		}

		// Ensure restricted dir exists.
		pmpro_set_up_restricted_files_directory();

		// Determine counts and chunk sizes.
		$total      = $this->count_total_for_type( $type, $filters );
		$chunk_size = $this->get_chunk_size_for_type( $type );
		$threshold  = $this->get_async_threshold_for_type( $type );

		// Bail early if there is nothing to export.
		if ( 0 === $total ) {
			return array( 'error' => __( 'No records match the selected filters. Nothing to export.', 'paid-memberships-pro' ) );
		}

		// The new export replaces the active one, which can no longer be resumed. Schedule its file for deletion.
		if ( $active ) {
			$this->schedule_file_deletion( $active['file_name'], $this->default_export_exp, $user_id, $active['id'] );
		}

		// Create export record in user meta.
		$export = $this->create_export_record( $user_id, $type, $filters, $total, $chunk_size );

		// Decide sync vs async.
		$should_async = $force_async || ( $total > $threshold );

		if ( ! $should_async ) {
			// Synchronous: process all chunks in this request for smaller datasets.
			$export['status'] = 'running';
			$this->save_export_record( $export );

			while ( 'complete' !== $export['status'] && 'error' !== $export['status'] ) {
				$offset_before = (int) $export['next_offset'];
				$result        = $this->process_export_chunk_record( $export );
				if ( is_wp_error( $result ) ) {
					$export['status'] = 'error';
					$export['error']  = $result->get_error_message();
					$this->save_export_record( $export );
					break;
				}
				// Safety: avoid tight loop if no rows were written.
				if ( 0 === $result && $export['processed_count'] >= $export['total_count'] ) {
					$export['status'] = 'complete';
					$this->save_export_record( $export );
					break;
				}
				// Another request holds the lock or no progress was made; status polling will pick the export back up.
				if ( $this->last_chunk_busy || ( 0 === $result && (int) $export['next_offset'] === $offset_before && 'running' === $export['status'] ) ) {
					break;
				}
			}

			return $this->format_public_export_response( $export );
		}

		// Async: mark as running right away so status polling doesn't get stuck on "queued".
		$export['status'] = 'running';
		$this->save_export_record( $export );

		// Optionally process the first chunk immediately to provide progress on first poll.
		$first_result = $this->process_export_chunk_record( $export );
		if ( is_wp_error( $first_result ) ) {
			$export['status'] = 'error';
			$export['error']  = $first_result->get_error_message();
			$this->save_export_record( $export );
			return $this->format_public_export_response( $export );
		}

		// If the first chunk finished the export, return early.
		if ( 'complete' === $export['status'] ) {
			return $this->format_public_export_response( $export );
		}

		// Async: queue first chunk, include owner to avoid lookup issues in async context.
		$this->enqueue_next_chunk( $export['id'], $user_id );

		// Return initial response.
		return $this->format_public_export_response( $export );
	}

	/**
	 * Enqueue the next chunk for Action Scheduler.
	 *
	 * @param string $export_id
	 * @return void
	 */
	protected function enqueue_next_chunk( $export_id, $user_id = 0 ) {
		// If PMPro is paused, still queue (AS will not run async until resumed).
		// PMPro's Action Scheduler helper respects queue throttling/deduplication.
		$payload = array(
			'export_id' => $export_id,
		);
		if ( ! empty( $user_id ) ) {
			$payload['user_id'] = (int) $user_id;
		}
		// Wrap payload so Action Scheduler passes it as a single argument to the hook.
		PMPro_Action_Scheduler::instance()->maybe_add_task( 'pmpro_export_process_chunk', array( $payload ), 'pmpro_async_tasks' );
	}

	/**
	 * Process one chunk for the given export.
	 *
	 * @param array $args Must contain 'export_id'.
	 * @return void
	 */
	public function process_chunk( $args, $user_id = 0 ) {
		// Normalize Action Scheduler args: previously we passed an associative array directly,
		// which AS delivers as individual params. Accept both shapes.
		if ( is_string( $args ) ) {
			$args = array(
				'export_id' => $args,
			);
		} elseif ( is_array( $args ) && isset( $args[0] ) && is_array( $args[0] ) && isset( $args[0]['export_id'] ) ) {
			$args = $args[0];
		}
		if ( ! isset( $args['user_id'] ) && ! empty( $user_id ) ) {
			$args['user_id'] = (int) $user_id;
		}

		if ( empty( $args['export_id'] ) ) {
			return;
		}

		// Prefer explicit owner passed via args to avoid transient lookup issues in async context.
		if ( ! empty( $args['user_id'] ) ) {
			$export = $this->get_export_record_for_user( $args['export_id'], (int) $args['user_id'] );
		} else {
			$export = $this->get_export_record( $args['export_id'] );
		}
		if ( ! $export ) {
			return; // Nothing to do.
		}
		if ( in_array( $export['status'], array( 'complete', 'error', 'cancelled' ), true ) ) {
			return;
		}

		// Mark as running to reflect progress in status polling.
		if ( 'queued' === $export['status'] ) {
			$export['status'] = 'running';
			$this->save_export_record( $export );
		}

		try {
			$result = $this->process_export_chunk_record( $export );
			if ( is_wp_error( $result ) ) {
				$export['status'] = 'error';
				$export['error']  = $result->get_error_message();
				$this->save_export_record( $export );
				return;
			}

			// Queue next chunk if not finished, unless another request is writing it and will queue it.
			if ( ! $this->last_chunk_busy && ! in_array( $export['status'], array( 'complete', 'error', 'cancelled' ), true ) ) {
				$this->enqueue_next_chunk( $export['id'], $export['user_id'] );
			}
		} catch ( \Throwable $e ) {
			$export['status'] = 'error';
			$export['error']  = $e->getMessage();
			$this->save_export_record( $export );
		}
	}

	/**
	 * Process a single chunk for an export record.
	 *
	 * Holds a per-export lock while writing so two requests can't write the same chunk,
	 * and trims the file back to the last saved length first so a chunk that was written
	 * but never recorded (e.g. the request timed out) isn't appended twice.
	 *
	 * @since 3.9.1 Locks the export and trims uncommitted rows before writing.
	 *
	 * @param array $export Export record (will be mutated/saved).
	 * @return int|\WP_Error Rows written or WP_Error.
	 */
	protected function process_export_chunk_record( &$export ) {
		$lock                  = $this->acquire_export_lock( $export['id'] );
		$this->last_chunk_busy = ( false === $lock );
		if ( $this->last_chunk_busy ) {
			// Another request is writing this export right now and will queue the next chunk; report its latest progress.
			$fresh = $this->reload_export_record( $export );
			if ( ! empty( $fresh ) ) {
				$export = $fresh;
			}
			return 0;
		}

		try {
			// Reload the record now that we hold the lock; the copy passed in may be stale.
			$fresh = $this->reload_export_record( $export );
			if ( empty( $fresh ) ) {
				return 0;
			}
			$export = $fresh;
			if ( in_array( $export['status'], array( 'complete', 'error', 'cancelled' ), true ) ) {
				return 0;
			}

			return $this->write_export_chunk( $export );
		} finally {
			if ( true === $lock ) {
				$this->release_export_lock( $export['id'] );
			}
		}
	}

	/**
	 * Write the next chunk of an export. Call through process_export_chunk_record().
	 *
	 * @since 3.9.1
	 *
	 * @param array $export Export record (will be mutated/saved).
	 * @return int|\WP_Error Rows written or WP_Error.
	 */
	protected function write_export_chunk( &$export ) {
		$total      = (int) $export['total_count'];
		$offset     = (int) $export['next_offset'];
		$chunk_size = (int) $export['chunk_size'];
		$remaining  = max( 0, $total - $offset );

		if ( $remaining <= 0 ) {
			$export['status'] = 'complete';
			$this->save_export_record( $export );
			return 0;
		}

		$limit = min( $chunk_size, $remaining );

		$ids = $this->fetch_ids_for_type( $export['type'], $export['filters'], $offset, $limit );
		if ( is_wp_error( $ids ) ) {
			return $ids;
		}
		if ( empty( $ids ) ) {
			$export['status'] = 'complete';
			$this->save_export_record( $export );
			return 0;
		}

		// Drop anything past the last saved length: rows from an earlier attempt at this chunk that was never recorded.
		$committed_bytes = isset( $export['file_bytes'] ) ? (int) $export['file_bytes'] : ( 0 === $offset ? 0 : null );
		if ( null !== $committed_bytes && ! $this->truncate_export_file( $export, $committed_bytes ) ) {
			return new \WP_Error( 'pmpro_export_file_write_error', __( 'Unable to write to export file.', 'paid-memberships-pro' ) );
		}

		$write_header = ( 0 === $offset );
		if ( $write_header ) {
			$bom_result = $this->maybe_write_csv_bom( $export );
			if ( is_wp_error( $bom_result ) ) {
				return $bom_result;
			}
		}
		$written = $this->write_rows_for_type( $export['type'], $export, $ids, $write_header );
		if ( is_wp_error( $written ) ) {
			return $written;
		}

		// Without a reliable size, stop trimming for this export rather than trim to a wrong length.
		$file_bytes = $this->get_export_file_size( $export );
		if ( null === $file_bytes ) {
			unset( $export['file_bytes'] );
		} else {
			$export['file_bytes'] = $file_bytes;
		}

		$processed                  = (int) $written;
		$export['processed_count'] += $processed;
		$export['next_offset']      = $offset + count( $ids );
		// Use offset-based completion instead of processed_count. Row count can
		// exceed ID count when a single user has multiple memberships (GROUP BY
		// u.ID, mu.membership_id), causing the export to finish early and skip
		// higher-ID users.
		$export['status']           = ( $export['next_offset'] >= $export['total_count'] ) ? 'complete' : 'running';
		$this->save_export_record( $export );

		if ( 'complete' === $export['status'] && 'orders' === $export['type'] ) {
			do_action( 'pmpro_after_order_csv_export', $export );
		}

		return $processed;
	}

	/**
	 * Try to take the per-export lock without waiting.
	 *
	 * The lock is the only protection against two requests writing the same export at once;
	 * without it, trimming to file_bytes still prevents duplicates from a retried chunk.
	 *
	 * @since 3.9.1
	 *
	 * @param string $export_id Export ID.
	 * @return bool|null True if acquired, false if another request holds it, null if locks are unavailable or disabled.
	 */
	protected function acquire_export_lock( $export_id ) {
		global $wpdb;

		/** This filter is documented in services/class-pmpro-stripe-webhook-handler.php */
		if ( ! apply_filters( 'pmpro_use_advisory_locks', true ) ) {
			return null;
		}

		$got_lock = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 0)', $this->get_export_lock_name( $export_id ) ) );
		if ( '1' === $got_lock ) {
			return true;
		}
		if ( '0' === $got_lock ) {
			return false;
		}

		// GET_LOCK errored or isn't supported on this host; continue without the lock.
		return null;
	}

	/**
	 * Release the per-export lock.
	 *
	 * @since 3.9.1
	 *
	 * @param string $export_id Export ID.
	 */
	protected function release_export_lock( $export_id ) {
		global $wpdb;
		$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $this->get_export_lock_name( $export_id ) ) );
	}

	/**
	 * Get the MySQL lock name for an export, namespaced to this site's database and table prefix.
	 *
	 * @since 3.9.1
	 *
	 * @param string $export_id Export ID.
	 * @return string
	 */
	protected function get_export_lock_name( $export_id ) {
		global $wpdb;
		return 'pmpro_export_' . md5( $wpdb->dbname . $wpdb->prefix . $export_id );
	}

	/**
	 * Read an export record fresh from the database, keeping the in-memory download token.
	 *
	 * @since 3.9.1
	 *
	 * @param array $export Export record.
	 * @return array|null
	 */
	protected function reload_export_record( $export ) {
		wp_cache_delete( (int) $export['user_id'], 'user_meta' );
		$fresh = $this->get_export_record_for_user( $export['id'], (int) $export['user_id'] );
		if ( is_array( $fresh ) && isset( $export['token'] ) ) {
			$fresh['token'] = $export['token'];
		}
		return $fresh;
	}

	/**
	 * Trim an export file back to a given length.
	 *
	 * @since 3.9.1
	 *
	 * @param array $export Export record.
	 * @param int   $bytes  Length to keep.
	 * @return bool False if the file couldn't be brought to exactly $bytes (including a missing or short file).
	 */
	protected function truncate_export_file( $export, $bytes ) {
		$bytes     = max( 0, (int) $bytes );
		$file_path = $this->get_file_path( basename( $export['file_name'] ) );
		clearstatcache( true, $file_path );
		if ( ! file_exists( $file_path ) ) {
			return 0 === $bytes;
		}

		$size = filesize( $file_path );
		if ( $size === $bytes ) {
			return true;
		}
		if ( false === $size || $size < $bytes ) {
			// Rows we already counted are missing; don't keep appending to a short file.
			return false;
		}

		$fh = fopen( $file_path, 'r+' );
		if ( false === $fh ) {
			return false;
		}
		$truncated = ftruncate( $fh, $bytes );
		fclose( $fh );

		clearstatcache( true, $file_path );
		return $truncated && filesize( $file_path ) === $bytes;
	}

	/**
	 * Get the current size of an export file in bytes.
	 *
	 * @since 3.9.1
	 *
	 * @param array $export Export record.
	 * @return int|null Size in bytes, or null if it can't be read.
	 */
	protected function get_export_file_size( $export ) {
		$file_path = $this->get_file_path( basename( $export['file_name'] ) );
		clearstatcache( true, $file_path );
		$size = file_exists( $file_path ) ? filesize( $file_path ) : false;
		return false === $size ? null : (int) $size;
	}

	/**
	 * Build a public response structure for REST/UI.
	 */
	protected function format_public_export_response( $export ) {
		$resp = array(
			'export_id'       => $export['id'],
			'type'            => $export['type'],
			'status'          => $export['status'],
			'total_count'     => (int) $export['total_count'],
			'processed_count' => (int) $export['processed_count'],
		);
		if ( 'complete' === $export['status'] ) {
			$url = $this->get_download_url( $export );
			if ( ! empty( $url ) ) {
				$resp['download_url'] = $url;
			}
		}
		if ( ! empty( $export['error'] ) ) {
			$resp['error'] = $export['error'];
		}
		return $resp;
	}

	/**
	 * Get status for an export. If export_id omitted, return active export for current user and type.
	 *
	 * @since 3.9.1 Added the `$filters` parameter.
	 *
	 * @param string     $type      Export type.
	 * @param string     $export_id Optional. Export ID.
	 * @param array|null $filters   Optional. When looking up the active export, only return it if it was started with these filters.
	 */
	public function get_status( $type, $export_id = '', $filters = null ) {
		$user_id = get_current_user_id();
		if ( empty( $user_id ) ) {
			return array( 'error' => __( 'Not logged in.', 'paid-memberships-pro' ) );
		}

		$export = null;
		if ( ! empty( $export_id ) ) {
			$export = $this->get_export_record( $export_id );
		} else {
			$export = $this->get_active_export_for_user( $user_id, $type );
		}
		if ( empty( $export ) || (int) $export['user_id'] !== (int) $user_id || $export['type'] !== $type ) {
			return array( 'error' => __( 'No export found.', 'paid-memberships-pro' ) );
		}
		// Don't offer an export that was started with different filters (e.g. another membership level).
		if ( empty( $export_id ) && null !== $filters && $export['filters'] != $this->sanitize_filters_for_type( $type, $filters ) ) {
			return array( 'error' => __( 'No export found.', 'paid-memberships-pro' ) );
		}
		if ( ! $this->user_can_export( $type, $user_id ) ) {
			return array( 'error' => __( 'You do not have permission to export this data.', 'paid-memberships-pro' ) );
		}

		// Self-heal: if export is queued/running but no chunk task is pending or running, enqueue it.
		if ( in_array( $export['status'], array( 'queued', 'running' ), true ) && class_exists( '\ActionScheduler' ) ) {
			$args   = array(
				array(
					'export_id' => $export['id'],
					'user_id'   => (int) $export['user_id'],
				),
			);
			$exists_pending = PMPro_Action_Scheduler::instance()->has_existing_task( 'pmpro_export_process_chunk', $args, 'pmpro_async_tasks' );

			// Also check for a currently-running task. has_existing_task only
			// checks STATUS_PENDING, so a chunk actively being processed by
			// Action Scheduler would appear as "no task exists", triggering
			// the self-heal to process the same offset concurrently and
			// producing duplicate rows in the CSV.
			$running_actions = as_get_scheduled_actions(
				array(
					'hook'   => 'pmpro_export_process_chunk',
					'args'   => $args,
					'group'  => 'pmpro_async_tasks',
					'status' => \ActionScheduler_Store::STATUS_RUNNING,
				)
			);
			$exists = $exists_pending || ! empty( $running_actions );

			if ( $exists && 'queued' === $export['status'] ) {
				$export['status'] = 'running';
				$this->save_export_record( $export );
			}
			// If no task exists (pending or running), process a chunk inline and enqueue the next.
			if ( ! $exists ) {
				$result = $this->process_export_chunk_record( $export );
				if ( is_wp_error( $result ) ) {
					$export['status'] = 'error';
					$export['error']  = $result->get_error_message();
					$this->save_export_record( $export );
					return $this->format_public_export_response( $export );
				}
				if ( ! $this->last_chunk_busy && ! in_array( $export['status'], array( 'complete', 'error', 'cancelled' ), true ) ) {
					$this->enqueue_next_chunk( $export['id'], $export['user_id'] );
				}
			}
		}
		return $this->format_public_export_response( $export );
	}

	/**
	 * Secure download URL for export file.
	 */
	protected function get_download_url( $export ) {
		// Token is stored transiently; fallback to in-memory value if present (e.g. fresh sync export).
		$token = isset( $export['token'] ) ? $export['token'] : get_transient( 'pmpro_export_token_' . $export['id'] );
		if ( empty( $token ) ) {
			// Token has expired; cannot build a valid download URL.
			return null;
		}
		$query = array(
			'pmpro_restricted_file_dir' => 'exports',
			'pmpro_restricted_file'     => $export['file_name'],
			'export_id'                 => $export['id'],
			'token'                     => $token,
			'_wpnonce'                  => wp_create_nonce( 'pmpro_export_download_' . $export['id'] ),
		);
		return add_query_arg( $query, home_url( '/' ) );
	}

	/**
	 * Validate access to an export file for current user.
	 *
	 * @param int    $user_id
	 * @param string $export_id
	 * @param string $token
	 * @param string $file File name requested.
	 * @return bool
	 */
	public function validate_file_access( $user_id, $export_id, $token, $file ) {
		$export = $this->get_export_record_for_user( $export_id, $user_id );
		if ( empty( $export ) ) {
			return false;
		}
		if ( (int) $export['user_id'] !== (int) $user_id ) {
			return false;
		}
		if ( 'complete' !== $export['status'] ) {
			return false;
		}
		if ( $export['file_name'] !== $file ) {
			return false;
		}
		// Validate token via HMAC compare.
		$calc = hash_hmac( 'sha256', $token, wp_salt( 'auth' ) );
		if ( empty( $token ) || ! hash_equals( $export['token_hash'], $calc ) ) {
			return false;
		}
		// Capability check: must have permission to export this type.
		if ( ! $this->user_can_export( $export['type'], $user_id ) ) {
			return false;
		}
		return true;
	}

	// ===== Storage helpers (User Meta) ===== //

	/**
	 * Get the export meta key for a given export id.
	 *
	 * @param string $export_id Export ID.
	 * @return string User meta key storing the export record.
	 */
	protected function get_export_meta_key( $export_id ) {
		return 'pmpro_export_' . $export_id;
	}

	/**
	 * Get the active export meta key for a given type.
	 *
	 * @param string $type Export type key.
	 * @return string User meta key storing active export id.
	 */
	protected function get_active_meta_key( $type ) {
		return 'pmpro_export_active_' . $type;
	}

	/**
	 * Create and persist a new export record.
	 *
	 * @param int    $user_id
	 * @param string $type
	 * @param array  $filters
	 * @param int    $total
	 * @param int    $chunk_size
	 * @return array The created export record.
	 */
	protected function create_export_record( $user_id, $type, $filters, $total, $chunk_size, $file_name = '' ) {
		$export_id = wp_generate_uuid4();
		// Generate a hex token (256 bits). It is added to the download URL unencoded, so it must never contain reserved characters.
		// Avoid wp_generate_password() here; the random_password filter can add characters such as # & +.
		$token      = bin2hex( random_bytes( 32 ) );
		$token_hash = hash_hmac( 'sha256', $token, wp_salt( 'auth' ) );
		$file_name  = empty( $file_name ) ? $this->get_file_name_for_type( $type, $export_id, $filters ) : $file_name;

		$record = array(
			'id'              => $export_id,
			'user_id'         => (int) $user_id,
			'type'            => $type,
			'status'          => 'queued',
			'filters'         => $filters,
			'total_count'     => (int) $total,
			'processed_count' => 0,
			'chunk_size'      => (int) $chunk_size,
			'file_name'       => $file_name,
			'created_at'      => time(),
			'next_offset'     => 0,
			'error'           => '',
			'token_hash'      => $token_hash,
			// We keep the plaintext token only in memory for the response; not persisted.
			'token'           => $token,
		);
		$this->save_export_record( $record );
		// Mark active for this user/type.
		update_user_meta( $user_id, $this->get_active_meta_key( $type ), $export_id );
		// Store a transient so async Action Scheduler contexts can resolve the owner.
		set_transient( 'pmpro_export_owner_' . $export_id, (int) $user_id, 7 * DAY_IN_SECONDS );
		return $record;
	}

	/**
	 * Save an export record to user meta.
	 *
	 * @param array $record
	 * @return void
	 */
	protected function save_export_record( $record ) {
		$key = $this->get_export_meta_key( $record['id'] );
		// Do not store plaintext token in meta.
		$to_store = $record;
		if ( isset( $record['token'] ) ) {
			// Persist token so download_url can be built after async completion.
			set_transient( 'pmpro_export_token_' . $record['id'], $record['token'], 7 * DAY_IN_SECONDS );
		}
		unset( $to_store['token'] );
		// update_user_meta() strips slashes, so slash the JSON to keep its escapes (accents, quotes, backslashes) intact.
		update_user_meta( (int) $record['user_id'], $key, wp_slash( wp_json_encode( $to_store ) ) );
	}

	/**
	 * Get export record (in user context).
	 *
	 * @param string $export_id
	 * @return array|null
	 */
	protected function get_export_record( $export_id ) {
		$user_id = get_current_user_id();
		$key     = $this->get_export_meta_key( $export_id );
		$raw     = get_user_meta( $user_id, $key, true );
		if ( ! empty( $raw ) ) {
			$data = json_decode( (string) $raw, true );
			if ( is_array( $data ) ) {
				return $data;
			}
		}

		return null;
	}

	/**
	 * Get export record for a specific user.
	 *
	 * @param string $export_id
	 * @param int    $user_id
	 * @return array|null
	 */
	protected function get_active_export_for_user( $user_id, $type ) {
		$active_id = get_user_meta( $user_id, $this->get_active_meta_key( $type ), true );
		if ( empty( $active_id ) ) {
			return null;
		}
		$key = $this->get_export_meta_key( $active_id );
		$raw = get_user_meta( $user_id, $key, true );
		if ( empty( $raw ) ) {
			return null;
		}
		$data = json_decode( (string) $raw, true );
		return is_array( $data ) ? $data : null;
	}

	/**
	 * Get full file path for an export file.
	 *
	 * @param string $file_name
	 * @return string Full file path.
	 */
	protected function get_file_path( $file_name ) {
		return pmpro_get_restricted_file_path( 'exports', $file_name );
	}

	/**
	 * Load an export record for a known owner id.
	 *
	 * @param string $export_id
	 * @param int    $user_id
	 * @return array|null
	 */
	protected function get_export_record_for_user( $export_id, $user_id ) {
		if ( empty( $export_id ) || empty( $user_id ) ) {
			return null;
		}
		$key = $this->get_export_meta_key( $export_id );
		$raw = get_user_meta( (int) $user_id, $key, true );
		if ( empty( $raw ) ) {
			return null;
		}
		$data = json_decode( (string) $raw, true );
		return is_array( $data ) ? $data : null;
	}

	/**
	 * Enclose a value for CSV output.
	 *
	 * @since 3.9 Non-numeric values starting with a spreadsheet formula character are prefixed with a single quote.
	 *
	 * @param mixed $s
	 * @return string
	 */
	protected function csv_enclose( $s ) {
		$s = (string) $s;
		// Prefix formula-like values so spreadsheet apps don't run member-controlled data as a formula.
		if ( ! is_numeric( $s ) && preg_match( '/^[=+\-@\t\r]/', $s ) ) {
			$s = "'" . $s;
		}
		return '"' . str_replace( '"', '""', $s ) . '"';
	}

	/**
	 * Open file handle for an export file.
	 *
	 * @param array $export
	 * @return resource|\WP_Error
	 */
	protected function open_export_file_handle( $export ) {
		$file_path = $this->get_file_path( $export['file_name'] );
		$fh        = fopen( $file_path, 'a' );
		if ( false === $fh ) {
			return new \WP_Error( 'pmpro_export_file_write_error', __( 'Unable to write to export file.', 'paid-memberships-pro' ) );
		}
		return $fh;
	}

	/**
	 * Write the UTF-8 BOM to the start of a new export file.
	 *
	 * Runs before the first chunk so it covers every export type, including
	 * custom types added through the pmpro_export_type_configs filter. Only
	 * .csv and .tsv files get the BOM, so a custom type renamed to another
	 * format (e.g. .json) through pmpro_export_file_name is left alone. The BOM
	 * is only written when the file is missing or empty, so a resumed chunk
	 * never adds a second one.
	 *
	 * @since 3.9.1
	 *
	 * @param array $export Export record.
	 * @return true|\WP_Error
	 */
	protected function maybe_write_csv_bom( $export ) {
		$extension = strtolower( pathinfo( $export['file_name'], PATHINFO_EXTENSION ) );
		if ( ! in_array( $extension, array( 'csv', 'tsv' ), true ) ) {
			return true;
		}

		$bom = pmpro_get_csv_bom( $export['type'] );
		if ( '' === $bom ) {
			return true;
		}

		$file_path = $this->get_file_path( $export['file_name'] );
		clearstatcache( true, $file_path );
		if ( file_exists( $file_path ) && filesize( $file_path ) > 0 ) {
			return true;
		}

		$fh = $this->open_export_file_handle( $export );
		if ( is_wp_error( $fh ) ) {
			return $fh;
		}
		$written = fwrite( $fh, $bom );
		fclose( $fh );
		if ( strlen( $bom ) !== $written ) {
			return new \WP_Error( 'pmpro_export_file_write_error', __( 'Unable to write to export file.', 'paid-memberships-pro' ) );
		}

		return true;
	}

	/**
	 * Write a header row to the CSV if needed.
	 *
	 * @param resource     $fh          File handle.
	 * @param string|array $header_row Header row as array or pre-built string.
	 * @return void
	 */
	protected function write_csv_header_row( $fh, $header_row ) {
		if ( empty( $fh ) || empty( $header_row ) ) {
			return;
		}
		$line = is_array( $header_row ) ? implode( ',', $header_row ) : (string) $header_row;
		fprintf( $fh, "%s\n", $line );
	}

	// ===== Members Exports ===== //

	/**
	 * Sanitize members export filters.
	 *
	 * @param array $args Raw filter args from request.
	 * @return array Sanitized filters array with keys 'l' and 's'.
	 */
	protected function sanitize_members_filters( $args ) {
		$filters      = array();
		$filters['l'] = isset( $args['l'] ) ? sanitize_text_field( $args['l'] ) : '';
		$filters['s'] = isset( $args['s'] ) ? trim( sanitize_text_field( $args['s'] ) ) : '';
		return $filters;
	}

	/**
	 * Count total members matching filters.
	 *
	 * @param array $filters Sanitized filters.
	 * @return int Total matching member count.
	 */
	protected function members_count_total( $filters ) {
		global $wpdb;

		$query               = "SELECT COUNT(DISTINCT u.ID) FROM {$wpdb->users} u ";
		$needs_usermeta_join = false;
		$search              = $this->build_members_search_sql_fragment( $filters, $needs_usermeta_join );
		$query              .= " INNER JOIN {$wpdb->pmpro_memberships_users} mu ON u.ID = mu.user_id ";
		if ( $needs_usermeta_join ) {
			$query .= " LEFT JOIN {$wpdb->usermeta} um ON u.ID = um.user_id ";
		}
		$query .= ' WHERE mu.membership_id > 0 ';

		$filter = $this->build_members_filter_sql_fragment( $filters );
		$query .= $search . $filter;

		// Allow manipulation of SQL if needed.
		$query = apply_filters( 'pmpro_members_list_sql', $query );
		$count = (int) $wpdb->get_var( $query ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- search/filter fragments use esc_sql() inside quotes, whitelisted columns and int casts.
		return max( 0, $count );
	}

	/**
	 * Fetch a chunk of member IDs matching filters.
	 *
	 * @param array $filters Sanitized filters.
	 * @param int   $offset  Row offset.
	 * @param int   $limit   Max rows.
	 * @return array<int> List of user IDs.
	 */
	protected function members_fetch_ids_chunk( $filters, $offset, $limit ) {
		global $wpdb;

		$query               = "SELECT DISTINCT u.ID FROM {$wpdb->users} u ";
		$needs_usermeta_join = false;
		$search              = $this->build_members_search_sql_fragment( $filters, $needs_usermeta_join );
		$query              .= " INNER JOIN {$wpdb->pmpro_memberships_users} mu ON u.ID = mu.user_id ";
		if ( $needs_usermeta_join ) {
			$query .= " LEFT JOIN {$wpdb->usermeta} um ON u.ID = um.user_id ";
		}
		$query .= ' WHERE mu.membership_id > 0 ';

		$filter = $this->build_members_filter_sql_fragment( $filters );
		$query .= $search . $filter;
		$query .= ' ORDER BY u.ID ';
		$query .= $wpdb->prepare( ' LIMIT %d, %d', (int) $offset, (int) $limit );

		$query = apply_filters( 'pmpro_members_list_sql', $query );
		$ids   = $wpdb->get_col( $query ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- search/filter fragments use esc_sql() inside quotes, whitelisted columns and int casts; LIMIT is prepared.
		if ( empty( $ids ) ) {
			return array();
		}
		return array_map( 'intval', $ids );
	}

	/**
	 * Write member rows to the export file.
	 *
	 * @param array $export       Export record.
	 * @param array $user_ids     User IDs to write.
	 * @param bool  $write_header Whether to write header.
	 * @return int|\WP_Error Rows written or WP_Error on failure.
	 */
	protected function members_write_rows( $export, $user_ids, $write_header ) {
		global $wpdb;
		if ( empty( $user_ids ) ) {
			return 0;
		}

		// File path and handle.
		$fh = $this->open_export_file_handle( $export );
		if ( is_wp_error( $fh ) ) {
			return $fh;
		}

		// Columns and header (reuse existing filters to stay compatible).
		$dateformat = apply_filters( 'pmpro_memberslist_csv_dateformat', 'Y-m-d' );

		$default_columns = array(
			array( 'theuser', 'ID' ),
			array( 'theuser', 'user_login' ),
			array( 'metavalues', 'first_name' ),
			array( 'metavalues', 'last_name' ),
			array( 'theuser', 'user_email' ),
			array( 'theuser', 'membership' ),
			array( 'theuser', 'membership_id' ),
			array( 'discount_code', 'id' ),
			array( 'discount_code', 'code' ),
		);
		$default_columns = apply_filters( 'pmpro_members_list_csv_default_columns', $default_columns );
		$extra_columns   = apply_filters( 'pmpro_members_list_csv_extra_columns', array() );

		// Build and write header if needed.
		if ( $write_header ) {
			$heading_map = array(
				'theuser|ID'            => 'id',
				'theuser|user_login'    => 'username',
				'metavalues|first_name' => 'firstname',
				'metavalues|last_name'  => 'lastname',
				'theuser|user_email'    => 'email',
				'theuser|membership'    => 'membership',
				'theuser|membership_id' => 'membership_id',
				'discount_code|id'      => 'discount_code_id',
				'discount_code|code'    => 'discount_code',
			);
			$headers     = array();
			foreach ( $default_columns as $col ) {
				$key       = $col[0] . '|' . $col[1];
				$headers[] = isset( $heading_map[ $key ] ) ? $heading_map[ $key ] : $col[1];
			}
			$headers = array_merge(
				$headers,
				array(
					'subscription_transaction_id',
					'billing_amount',
					'cycle_number',
					'cycle_period',
					'next_payment_date',
					'joined',
					'startdate',
					( isset( $export['filters']['l'] ) && 'oldmembers' === $export['filters']['l'] ) ? 'ended' : 'expires',
				)
			);
			if ( ! empty( $extra_columns ) ) {
				foreach ( $extra_columns as $heading => $callback ) {
					$headers[] = $heading;
				}
			}
			$csv_header = implode( ',', $headers );
			$csv_header = apply_filters( 'pmpro_members_list_csv_heading', $csv_header );
			$this->write_csv_header_row( $fh, $csv_header );
		}

		// Build user rows with a single query similar to the original export for performance.
		$placeholders        = implode( ', ', array_fill( 0, count( $user_ids ), '%d' ) );
		$filter              = $this->build_members_filter_sql_fragment( $export['filters'] );
		$needs_usermeta_join = false;
		$search              = $this->build_members_search_sql_fragment( $export['filters'], $needs_usermeta_join );
		if ( ! empty( $search ) ) {
			$search = str_replace( '%', '%%', $search ); // Escape for prepare.
		}
		$filter = str_replace( '%', '%%', $filter ); // Escape for prepare.

		$user_sql = "
			SELECT DISTINCT
				u.ID,
				u.user_login,
				u.user_email,
				UNIX_TIMESTAMP(CONVERT_TZ(u.user_registered, '+00:00', @@global.time_zone)) as joindate,
				u.user_nicename,
				u.user_url,
				u.user_registered,
				u.user_status,
				u.display_name,
				mu.membership_id,
				UNIX_TIMESTAMP(CONVERT_TZ(min(mu.startdate), '+00:00', @@global.time_zone)) as startdate,
				UNIX_TIMESTAMP(CONVERT_TZ(max(mu.enddate), '+00:00', @@global.time_zone)) as enddate,
				m.name as membership
			FROM {$wpdb->users} u
			" . ( $needs_usermeta_join ? "LEFT JOIN {$wpdb->usermeta} um ON u.ID = um.user_id" : '' ) . "
			LEFT JOIN {$wpdb->pmpro_memberships_users} mu ON u.ID = mu.user_id
			LEFT JOIN {$wpdb->pmpro_membership_levels} m ON mu.membership_id = m.id
			WHERE u.ID in ( {$placeholders} ) AND mu.membership_id > 0 {$filter} {$search}
			GROUP BY u.ID, mu.membership_id
			ORDER BY u.ID
		";
		$user_sql = call_user_func( array( $wpdb, 'prepare' ), $user_sql, $user_ids );
		// Query is already prepared above; safe to execute.
		$usr_data = $wpdb->get_results( $user_sql ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- prepared above via call_user_func( $wpdb->prepare ).

		$rows_written = 0;

		foreach ( $usr_data as $theuser ) {
			// Load user meta values once per user into object.
			$metavalues = new \stdClass();
			$um_values  = get_user_meta( $theuser->ID );
			foreach ( $um_values as $key => $value ) {
				$metavalues->{$key} = isset( $value[0] ) ? $value[0] : null;
			}
			$theuser->metavalues = $metavalues;

			// Discount code used (latest).
			$dis_sql       = $wpdb->prepare(
				"
				SELECT c.id, c.code
				FROM {$wpdb->pmpro_discount_codes_uses} cu
				LEFT JOIN {$wpdb->pmpro_discount_codes} c ON cu.code_id = c.id
				WHERE cu.user_id = %d
				ORDER BY c.id DESC
				LIMIT 1",
				$theuser->ID
			);
			$discount_code = $wpdb->get_row( $dis_sql ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- prepared above with $wpdb->prepare().
			if ( empty( $discount_code ) ) {
				$discount_code = (object) array(
					'id'   => '',
					'code' => '',
				);
			}

			// Default columns
			$csvoutput = array();
			foreach ( $default_columns as $col ) {
				$val         = isset( ${$col[0]}->{$col[1]} ) ? ${$col[0]}->{$col[1]} : null;
				$csvoutput[] = $this->csv_enclose( $val );
			}

			// Subscription info
			$subscriptions = PMPro_Subscription::get_subscriptions_for_user( $theuser->ID, $theuser->membership_id );
			$csvoutput[]   = $this->csv_enclose( empty( $subscriptions ) ? '' : $subscriptions[0]->get_subscription_transaction_id() );
			$csvoutput[]   = $this->csv_enclose( empty( $subscriptions ) ? '' : $subscriptions[0]->get_billing_amount() );
			$csvoutput[]   = $this->csv_enclose( empty( $subscriptions ) ? '' : $subscriptions[0]->get_cycle_number() );
			$csvoutput[]   = $this->csv_enclose( empty( $subscriptions ) ? '' : $subscriptions[0]->get_cycle_period() );
			$csvoutput[]   = $this->csv_enclose( empty( $subscriptions ) ? '' : date_i18n( $dateformat, $subscriptions[0]->get_next_payment_date() ) );

			// Dates
			$csvoutput[] = $this->csv_enclose( $theuser->joindate > 0 ? date_i18n( $dateformat, $theuser->joindate ) : __( 'N/A', 'paid-memberships-pro' ) );
			$csvoutput[] = $this->csv_enclose( $theuser->startdate ? date_i18n( $dateformat, $theuser->startdate ) : __( 'N/A', 'paid-memberships-pro' ) );
			$csvoutput[] = $this->csv_enclose( $theuser->enddate ? date_i18n( $dateformat, $theuser->enddate ) : __( 'N/A', 'paid-memberships-pro' ) );

			// Extra columns
			if ( ! empty( $extra_columns ) ) {
				foreach ( $extra_columns as $heading => $callback ) {
					$val         = call_user_func( $callback, $theuser, $heading );
					$val         = ( is_string( $val ) || ! empty( $val ) ) ? $val : null;
					$csvoutput[] = $this->csv_enclose( $val );
				}
			}

			$line = implode( ',', $csvoutput ) . "\n";
			fprintf( $fh, '%s', $line );
			++$rows_written;
		}

		fclose( $fh );
		return $rows_written;
	}

	/**
	 * Build the membership filter SQL fragment for member queries.
	 *
	 * @param array $filters Sanitized filters.
	 * @return string SQL fragment beginning with " AND ".
	 */
	protected function build_members_filter_sql_fragment( $filters ) {
		global $wpdb;
		$l      = isset( $filters['l'] ) ? $filters['l'] : '';
		$filter = '';
		if ( 'oldmembers' === $l ) {
			$filter = " AND mu.status <> 'active' ";
			$filter .= " AND NOT EXISTS ( SELECT 1 FROM {$wpdb->pmpro_memberships_users} mu2 WHERE mu2.user_id = u.ID AND mu2.status = 'active' ) ";
		}
		if ( 'expired' === $l || 'cancelled' === $l ) {
			$statuses = ( 'expired' === $l ) ? array( 'expired' ) : array( 'cancelled', 'admin_cancelled' );
			$filter   = " AND mu.status IN ('" . implode( "','", array_map( 'esc_sql', $statuses ) ) . "') ";
			$filter  .= " AND NOT EXISTS ( SELECT 1 FROM {$wpdb->pmpro_memberships_users} mu2 WHERE mu2.user_id = u.ID AND mu2.status = 'active' ) ";
		}
		if ( empty( $filter ) && is_numeric( $l ) ) {
			$filter = " AND mu.status = 'active' AND mu.membership_id = " . (int) $l . ' ';
		}
		if ( empty( $filter ) ) {
			$filter = " AND mu.status = 'active' ";
		}

		/**
		 * Filter the SQL that limits the members export to the level or status selected on the Members List.
		 *
		 * Lets code that adds its own option to the Members List filter apply that option to the export too.
		 * The SQL is added to the WHERE clause of the queries that count, select and output the exported members.
		 * Only rely on the users table alias `u` and the memberships users table alias `mu`. The queries join
		 * other tables under other aliases, which differ between queries, so don't reuse those alias names.
		 * The query that outputs rows returns one row per user and level, so the SQL filters membership rows,
		 * not just users.
		 * Return fully escaped SQL with no `$wpdb->prepare()` placeholders.
		 *
		 * @since 3.9.4
		 *
		 * @param string $filter  SQL beginning with " AND ".
		 * @param array  $filters The export filters: `l` (level or status) and `s` (search). These have been
		 *                        through sanitize_text_field() but are not escaped for SQL. Compare them against
		 *                        known values, or escape them, before using them in the returned SQL.
		 */
		return apply_filters( 'pmpro_members_export_filter_sql', $filter, $filters );
	}

	/**
	 * Build the search SQL fragment for member queries.
	 *
	 * @param array $filters             Sanitized filters.
	 * @param bool  $needs_usermeta_join Set true if usermeta JOIN needed.
	 * @return string SQL fragment beginning with " AND ".
	 */
	protected function build_members_search_sql_fragment( $filters, &$needs_usermeta_join = false ) {
		global $wpdb;
		$s = isset( $filters['s'] ) ? $filters['s'] : '';
		if ( empty( $s ) ) {
			return '';
		}
		$search_key = false;
		if ( strpos( $s, ':' ) !== false ) {
			$parts      = explode( ':', $s );
			$search_key = array_shift( $parts );
			$s          = implode( ':', $parts );
		}
		$s = str_replace( '*', '%', $s );
		if ( ! empty( $search_key ) ) {
			if ( in_array( $search_key, array( 'login', 'nicename', 'email', 'url', 'display_name' ), true ) ) {
				// The display name column has no user_ prefix.
				$key_column = 'display_name' === $search_key ? 'u.display_name' : 'u.user_' . $search_key;
				return " AND $key_column LIKE '%" . esc_sql( $s ) . "%' ";
			} elseif ( in_array( $search_key, array( 'discount', 'discount_code', 'dc' ), true ) ) {
				$user_ids = $wpdb->get_col( "SELECT dcu.user_id FROM {$wpdb->pmpro_discount_codes_uses} dcu LEFT JOIN {$wpdb->pmpro_discount_codes} dc ON dcu.code_id = dc.id WHERE dc.code = '" . esc_sql( $s ) . "'" );
				if ( empty( $user_ids ) ) {
					$user_ids = array( 0 ); }
				return ' AND u.ID IN(' . implode( ',', array_map( 'intval', $user_ids ) ) . ') ';
			} elseif ( 'subscription_transaction_id' === $search_key ) {
				// Match the Members List: an active membership with a subscription for that level.
				return " AND mu.status = 'active' AND EXISTS ( SELECT 1 FROM {$wpdb->pmpro_subscriptions} s WHERE s.user_id = mu.user_id AND s.membership_level_id = mu.membership_id AND s.subscription_transaction_id LIKE '%" . esc_sql( $s ) . "%' ) ";
			} else {
				$user_ids = $wpdb->get_col( "SELECT user_id FROM {$wpdb->usermeta} WHERE meta_key = '" . esc_sql( $search_key ) . "' AND meta_value LIKE '%" . esc_sql( $s ) . "%'" );
				if ( empty( $user_ids ) ) {
					$user_ids = array( 0 ); }
				return ' AND u.ID IN(' . implode( ',', array_map( 'intval', $user_ids ) ) . ') ';
			}
		} elseif ( function_exists( 'wp_is_large_user_count' ) && wp_is_large_user_count() ) {
			return " AND ( u.user_login LIKE '%" . esc_sql( $s ) . "%' OR u.user_email LIKE '%" . esc_sql( $s ) . "%' OR u.display_name LIKE '%" . esc_sql( $s ) . "%' ) ";
		} else {
			$needs_usermeta_join = true;
			// Exclude pmpro_export_* meta keys: the export record itself is stored in the
			// exporting admin's usermeta (containing the search term in its JSON), which would
			// otherwise cause the admin to appear as the first row of every export.
			// Like the Members List, also match the ID of an active subscription for the membership.
			return " AND ( u.user_login LIKE '%" . esc_sql( $s ) . "%' OR u.user_email LIKE '%" . esc_sql( $s ) . "%' OR (um.meta_value LIKE '%" . esc_sql( $s ) . "%' AND um.meta_key NOT LIKE 'pmpro\\_export%') OR u.display_name LIKE '%" . esc_sql( $s ) . "%' OR EXISTS ( SELECT 1 FROM {$wpdb->pmpro_subscriptions} s WHERE s.user_id = mu.user_id AND s.membership_level_id = mu.membership_id AND s.status = 'active' AND s.subscription_transaction_id LIKE '%" . esc_sql( $s ) . "%' ) ) ";
		}
	}

	// ===== Orders Exports ===== //

	/**
	 * Sanitize orders export filters.
	 *
	 * @param array $args
	 * @return array
	 */
	protected function sanitize_orders_filters( $args ) {
		$filters                    = array();
		$filters['s']               = isset( $args['s'] ) ? trim( sanitize_text_field( $args['s'] ) ) : '';
		$filters['l']               = isset( $args['l'] ) ? intval( $args['l'] ) : 0;
		$filters['discount_code']   = isset( $args['discount-code'] ) ? intval( $args['discount-code'] ) : 0;
		$filters['status']          = isset( $args['status'] ) ? sanitize_text_field( $args['status'] ) : '';
		$filters['predefined_date'] = isset( $args['predefined-date'] ) ? sanitize_text_field( $args['predefined-date'] ) : '';
		$filters['start_date']      = isset( $args['start-date'] ) ? sanitize_text_field( $args['start-date'] ) : '';
		$filters['end_date']        = isset( $args['end-date'] ) ? sanitize_text_field( $args['end-date'] ) : '';
		$filters['gateway']         = isset( $args['gateway'] ) ? sanitize_text_field( $args['gateway'] ) : '';
		$filters['total']           = isset( $args['total'] ) ? sanitize_text_field( $args['total'] ) : '';
		$filters['limit']           = isset( $args['limit'] ) ? intval( $args['limit'] ) : 0;
		$filters['pn']              = isset( $args['pn'] ) ? intval( $args['pn'] ) : 1;

		if ( $filters['limit'] < 0 ) {
			$filters['limit'] = 0;
		}
		if ( $filters['pn'] < 1 ) {
			$filters['pn'] = 1;
		}

		$filters['offset'] = ! empty( $filters['limit'] ) ? max( 0, ( $filters['pn'] * $filters['limit'] ) - $filters['limit'] ) : 0;

		return $filters;
	}

	/**
	 * Build the base filter condition for orders queries.
	 *
	 * @param array $filters
	 * @return array{sql:string,params:array,joins:array}
	 */
	protected function build_orders_filter_condition( $filters ) {
		global $wpdb;

		$conditions = array();
		$params     = array();
		$join       = array();
		$now        = current_time( 'timestamp' );

		// Level filter.
		if ( ! empty( $filters['l'] ) ) {
			$conditions[] = 'o.membership_id = %d';
			$params[]     = (int) $filters['l'];
		}

		// Status filter.
		if ( ! empty( $filters['status'] ) ) {
			$conditions[] = 'o.status = %s';
			$params[]     = sanitize_text_field( $filters['status'] );
		}

		// Discount code filter.
		if ( ! empty( $filters['discount_code'] ) ) {
			$conditions[] = 'dc.code_id = %d';
			$params[]     = (int) $filters['discount_code'];
			$join[]       = "LEFT JOIN {$wpdb->pmpro_discount_codes_uses} dc ON o.id = dc.order_id";
		}

		// Date filter (predefined or custom range).
		$predefined_date = isset( $filters['predefined_date'] ) ? $filters['predefined_date'] : '';
		$start_date      = isset( $filters['start_date'] ) ? $filters['start_date'] : '';
		$end_date        = isset( $filters['end_date'] ) ? $filters['end_date'] : '';

		if ( ! empty( $predefined_date ) ) {
			$startdate = '';
			$enddate   = '';
			if ( 'Last Month' === $predefined_date ) {
				$startdate = date_i18n( 'Y-m-d', strtotime( 'first day of last month', $now ) );
				$enddate   = date_i18n( 'Y-m-d', strtotime( 'last day of last month', $now ) );
			} elseif ( 'This Year' === $predefined_date ) {
				$year      = date_i18n( 'Y', $now );
				$startdate = date_i18n( 'Y-m-d', strtotime( "first day of January $year", $now ) );
				$enddate   = date_i18n( 'Y-m-d', strtotime( "last day of December $year", $now ) );
			} elseif ( 'Last Year' === $predefined_date ) {
				$year      = (int) date_i18n( 'Y', $now ) - 1;
				$startdate = date_i18n( 'Y-m-d', strtotime( "first day of January $year", $now ) );
				$enddate   = date_i18n( 'Y-m-d', strtotime( "last day of December $year", $now ) );
			} else {
				// Default: This Month.
				$startdate = date_i18n( 'Y-m-d', strtotime( 'first day of this month', $now ) );
				$enddate   = date_i18n( 'Y-m-d', strtotime( 'last day of this month', $now ) );
			}

			if ( ! empty( $startdate ) && ! empty( $enddate ) ) {
				$startdate    = get_gmt_from_date( $startdate . ' 00:00:00' );
				$enddate      = get_gmt_from_date( $enddate . ' 23:59:59' );
				$conditions[] = 'o.timestamp BETWEEN %s AND %s';
				$params[]     = $startdate;
				$params[]     = $enddate;
			}
		} elseif ( ! empty( $start_date ) && ! empty( $end_date ) ) {
			$startdate    = get_gmt_from_date( $start_date . ' 00:00:00' );
			$enddate      = get_gmt_from_date( $end_date . ' 23:59:59' );
			$conditions[] = 'o.timestamp BETWEEN %s AND %s';
			$params[]     = $startdate;
			$params[]     = $enddate;
		}

		// Gateway filter.
		if ( ! empty( $filters['gateway'] ) ) {
			$gateway = sanitize_text_field( $filters['gateway'] );
			if ( 'no_gateway' === $gateway ) {
				$conditions[] = '(o.gateway = "" OR o.gateway IS NULL)';
			} else {
				$conditions[] = 'o.gateway = %s';
				$params[]     = $gateway;
			}
		}

		// Total filter.
		$total = isset( $filters['total'] ) ? $filters['total'] : '';
		if ( 'paid' === $total ) {
			$conditions[] = 'o.total > 0';
		} elseif ( 'free' === $total ) {
			$conditions[] = 'o.total = 0';
		}

		// Combine conditions with AND.
		if ( empty( $conditions ) ) {
			$sql = '1=1';
		} else {
			$sql = implode( ' AND ', $conditions );
		}

		return array(
			'sql'    => $sql,
			'params' => $params,
			'joins'  => $join,
		);
	}

	/**
	 * Build the search fragment for orders queries.
	 *
	 * @param array $filters
	 * @return array{sql:string,params:array,joins:array}
	 */
	protected function build_orders_search_fragment( $filters ) {
		global $wpdb;

		$search = isset( $filters['s'] ) ? trim( $filters['s'] ) : '';
		if ( '' === $search ) {
			return array(
				'sql'    => '',
				'params' => array(),
				'joins'  => array(),
			);
		}

		$joins      = array();
		$params     = array();
		$search_sql = '';

		if ( strpos( $search, ':' ) !== false ) {
			$parts      = explode( ':', $search );
			$search_key = array_shift( $parts );
			$search_val = implode( ':', $parts );
			$like       = '%' . $wpdb->esc_like( $search_val ) . '%';

			if ( in_array( $search_key, array( 'login', 'nicename', 'email', 'url', 'display_name' ), true ) ) {
				// The display name column has no user_ prefix.
				$column = 'display_name' === $search_key ? 'u.display_name' : 'u.user_' . $search_key;
			} else {
				$column = 'o.' . preg_replace( '/[^a-zA-Z0-9_]/', '', $search_key );
			}
			if ( 'o.' === $column || empty( $column ) ) {
				$column = 'o.id';
			}
			$search_sql = "{$column} LIKE %s";
			$params[]   = $like;
		} else {
			$join_usermeta = apply_filters( 'pmpro_orders_search_usermeta', false );

			if ( ! empty( $join_usermeta ) ) {
				$joins[] = "LEFT JOIN {$wpdb->usermeta} um ON o.user_id = um.user_id";
			}

			$fields = array(
				'o.id',
				'o.code',
				'o.billing_name',
				'o.billing_street',
				'o.billing_street2',
				'o.billing_city',
				'o.billing_state',
				'o.billing_zip',
				'o.billing_country',
				'o.billing_phone',
				'o.payment_type',
				'o.cardtype',
				'o.accountnumber',
				'o.status',
				'o.gateway',
				'o.gateway_environment',
				'o.payment_transaction_id',
				'o.subscription_transaction_id',
				'o.notes',
				'u.user_login',
				'u.user_email',
				'u.display_name',
				'ml.name',
			);

			if ( ! empty( $join_usermeta ) ) {
				$fields[] = 'um.meta_value';
			}

			$fields  = apply_filters( 'pmpro_orders_search_fields', $fields );
			$like    = '%' . $wpdb->esc_like( $search ) . '%';
			$clauses = array();

			foreach ( $fields as $field ) {
				$field = preg_replace( '/[^a-zA-Z0-9\._]/', '', $field );
				if ( empty( $field ) ) {
					continue;
				}
				$clauses[] = "{$field} LIKE %s";
				$params[]  = $like;
			}

			if ( ! empty( $clauses ) ) {
				$search_sql = '( ' . implode( ' OR ', $clauses ) . ' )';
			}
		}

		return array(
			'sql'    => $search_sql,
			'params' => $params,
			'joins'  => $joins,
		);
	}

	/**
	 * Combine filter/search parts into a query definition.
	 *
	 * @param array $filters
	 * @return array{joins:array,where:string,params:array}
	 */
	protected function build_orders_query_components( $filters ) {
		global $wpdb;

		$condition = $this->build_orders_filter_condition( $filters );
		$search    = $this->build_orders_search_fragment( $filters );

		$joins = array(
			"LEFT JOIN {$wpdb->users} u ON o.user_id = u.ID",
			"LEFT JOIN {$wpdb->pmpro_membership_levels} ml ON o.membership_id = ml.id",
		);

		if ( ! empty( $condition['joins'] ) ) {
			$joins = array_merge( $joins, (array) $condition['joins'] );
		}
		if ( ! empty( $search['joins'] ) ) {
			$joins = array_merge( $joins, (array) $search['joins'] );
		}

		$joins       = array_values( array_unique( $joins ) );
		$where_parts = array();
		if ( ! empty( $condition['sql'] ) ) {
			$where_parts[] = $condition['sql'];
		}
		if ( ! empty( $search['sql'] ) ) {
			$where_parts[] = $search['sql'];
		}

		$where = ! empty( $where_parts ) ? implode( ' AND ', $where_parts ) : '1=1';

		$params = array_merge(
			isset( $condition['params'] ) ? $condition['params'] : array(),
			isset( $search['params'] ) ? $search['params'] : array()
		);

		return array(
			'joins'  => $joins,
			'where'  => $where,
			'params' => $params,
		);
	}

	/**
	 * Count total orders for filters.
	 *
	 * @param array $filters
	 * @return int
	 */
	protected function orders_count_total( $filters ) {
		global $wpdb;

		$parts  = $this->build_orders_query_components( $filters );
		$joins  = implode( ' ', $parts['joins'] );
		$where  = $parts['where'];
		$params = $parts['params'];

		$sql_base = "FROM {$wpdb->pmpro_membership_orders} AS o {$joins} WHERE {$where}";
		if ( ! empty( $filters['limit'] ) ) {
			$sql      = "SELECT COUNT(*) FROM ( SELECT DISTINCT o.id {$sql_base} ORDER BY o.id DESC, o.timestamp DESC LIMIT %d, %d ) AS counts";
			$params[] = isset( $filters['offset'] ) ? (int) $filters['offset'] : 0;
			$params[] = (int) $filters['limit'];
		} else {
			$sql = "SELECT COUNT(DISTINCT o.id) {$sql_base}";
		}

		if ( ! empty( $params ) ) {
			$sql = call_user_func_array( array( $wpdb, 'prepare' ), array_merge( array( $sql ), $params ) );
		}

		$count = (int) $wpdb->get_var( $sql ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- prepared above when params exist; otherwise only static conditions.
		return max( 0, $count );
	}

	/**
	 * Fetch a chunk of order IDs matching filters.
	 *
	 * @param array $filters
	 * @param int   $offset
	 * @param int   $limit
	 * @return array<int>
	 */
	protected function orders_fetch_ids_chunk( $filters, $offset, $limit ) {
		global $wpdb;

		if ( $limit < 1 ) {
			return array();
		}

		$parts  = $this->build_orders_query_components( $filters );
		$joins  = implode( ' ', $parts['joins'] );
		$where  = $parts['where'];
		$params = $parts['params'];

		$base_offset  = isset( $filters['offset'] ) ? (int) $filters['offset'] : 0;
		$query_offset = $base_offset + (int) $offset;

		if ( ! empty( $filters['limit'] ) ) {
			$remaining = (int) $filters['limit'] - (int) $offset;
			if ( $remaining <= 0 ) {
				return array();
			}
			$limit = min( $limit, $remaining );
		}

		$sql      = "SELECT DISTINCT o.id FROM {$wpdb->pmpro_membership_orders} AS o {$joins} WHERE {$where} ORDER BY o.id DESC, o.timestamp DESC LIMIT %d, %d";
		$params[] = $query_offset;
		$params[] = (int) $limit;

		$sql = call_user_func_array( array( $wpdb, 'prepare' ), array_merge( array( $sql ), $params ) );
		$ids = $wpdb->get_col( $sql ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- prepared above via call_user_func_array( $wpdb->prepare ).
		$ids = is_array( $ids ) ? array_map( 'intval', $ids ) : array();
		return $ids;
	}

	/**
	 * Write order rows to CSV.
	 *
	 * @param array $export
	 * @param array $order_ids
	 * @param bool  $write_header
	 * @return int|\WP_Error
	 */
	protected function orders_write_rows( $export, $order_ids, $write_header ) {
		global $wpdb;

		if ( empty( $order_ids ) ) {
			return 0;
		}

		$fh = $this->open_export_file_handle( $export );
		if ( is_wp_error( $fh ) ) {
			return $fh;
		}

		$csv_file_header_array = array(
			'id',
			'code',
			'user_id',
			'user_login',
			'first_name',
			'last_name',
			'user_email',
			'billing_name',
			'billing_street',
			'billing_city',
			'billing_state',
			'billing_zip',
			'billing_country',
			'billing_phone',
			'membership_id',
			'level_name',
			'subtotal',
			'tax',
			'total',
			'payment_type',
			'cardtype',
			'accountnumber',
			'expirationmonth',
			'expirationyear',
			'status',
			'gateway',
			'gateway_environment',
			'payment_transaction_id',
			'subscription_transaction_id',
			'discount_code_id',
			'discount_code',
			'timestamp',
		);

		$default_columns = array(
			array( 'order', 'id' ),
			array( 'order', 'code' ),
			array( 'user', 'ID' ),
			array( 'user', 'user_login' ),
			array( 'user', 'first_name' ),
			array( 'user', 'last_name' ),
			array( 'user', 'user_email' ),
			array( 'order', 'billing', 'name' ),
			array( 'order', 'billing', 'street' ),
			array( 'order', 'billing', 'city' ),
			array( 'order', 'billing', 'state' ),
			array( 'order', 'billing', 'zip' ),
			array( 'order', 'billing', 'country' ),
			array( 'order', 'billing', 'phone' ),
			array( 'order', 'membership_id' ),
			array( 'level', 'name' ),
			array( 'order', 'subtotal' ),
			array( 'order', 'tax' ),
			array( 'order', 'total' ),
			array( 'order', 'payment_type' ),
			array( 'order', 'cardtype' ),
			array( 'order', 'accountnumber' ),
			array( 'order', 'expirationmonth' ),
			array( 'order', 'expirationyear' ),
			array( 'order', 'status' ),
			array( 'order', 'gateway' ),
			array( 'order', 'gateway_environment' ),
			array( 'order', 'payment_transaction_id' ),
			array( 'order', 'subscription_transaction_id' ),
			array( 'discount_code', 'id' ),
			array( 'discount_code', 'code' ),
		);

		$default_columns       = apply_filters( 'pmpro_order_list_csv_default_columns', $default_columns );
		$csv_file_header_array = apply_filters( 'pmpro_order_list_csv_export_header_array', $csv_file_header_array );
		$dateformat            = apply_filters( 'pmpro_order_list_csv_dateformat', get_option( 'date_format' ) . ' ' . get_option( 'time_format' ) );

		$extra_columns = apply_filters( 'pmpro_orders_csv_extra_columns', array() );
		$extra_columns = apply_filters( 'pmpro_order_list_csv_extra_columns', $extra_columns );

		if ( $write_header ) {
			if ( ! empty( $extra_columns ) ) {
				foreach ( $extra_columns as $heading => $callback ) {
					$csv_file_header_array[] = $heading;
				}
			}
			$csv_header = implode( ',', $csv_file_header_array );
			$this->write_csv_header_row( $fh, $csv_header );
			do_action( 'pmpro_before_order_list_csv_export', $order_ids );
		}

		$rows_written = 0;

		foreach ( $order_ids as $order_id ) {
			$csvoutput = array();

			$order            = new MemberOrder();
			$order->nogateway = true;
			$order->getMemberOrderByID( $order_id );

			if ( empty( $order->id ) ) {
				continue;
			}

			if ( empty( $order->billing ) || ! is_object( $order->billing ) ) {
				$order->billing = new \stdClass();
			}

			$user  = get_userdata( $order->user_id );
			$level = $order->getMembershipLevel();
			if ( ! $user ) {
				$user = new \stdClass();
			}
			if ( empty( $level ) ) {
				$level = new \stdClass();
			}

			$sqlQuery = $wpdb->prepare(
				"
				SELECT c.id, c.code
				FROM {$wpdb->pmpro_discount_codes_uses} AS cu
					LEFT JOIN {$wpdb->pmpro_discount_codes} AS c
					ON cu.code_id = c.id
				WHERE cu.order_id = %s
				LIMIT 1",
				$order_id
			);

			$discount_code = $wpdb->get_row( $sqlQuery ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- prepared above with $wpdb->prepare().
			if ( empty( $discount_code ) ) {
				$discount_code = (object) array(
					'id'   => '',
					'code' => '',
				);
			}

			if ( ! empty( $default_columns ) ) {
				foreach ( $default_columns as $col ) {
					switch ( count( $col ) ) {
						case 3:
							$val = isset( ${$col[0]}->{$col[1]}->{$col[2]} ) ? ${$col[0]}->{$col[1]}->{$col[2]} : null;
							break;

						case 2:
							$val = isset( ${$col[0]}->{$col[1]} ) ? ${$col[0]}->{$col[1]} : null;
							break;

						default:
							$val = null;
					}

					$csvoutput[] = $this->csv_enclose( $val );
				}
			}

			$ts          = date_i18n( $dateformat, $order->getTimestamp() );
			$csvoutput[] = $this->csv_enclose( $ts );

			if ( ! empty( $extra_columns ) ) {
				foreach ( $extra_columns as $heading => $callback ) {
					$val         = call_user_func( $callback, $order );
					$val         = ! empty( $val ) ? $val : null;
					$csvoutput[] = $this->csv_enclose( $val );
				}
			}

			$line = implode( ',', $csvoutput ) . "\n";
			fprintf( $fh, '%s', $line );

			++$rows_written;
		}

		fclose( $fh );
		return $rows_written;
	}
}
