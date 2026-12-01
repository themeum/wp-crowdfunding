<?php
/**
 * Persistent progress of a batch run (migration or data removal).
 *
 * @package WPCF\Growfund_Migration
 */

namespace WPCF\Growfund_Migration;

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( '\WPCF\Growfund_Migration\State' ) ) {

	class State {

		const STATUS_IDLE            = 'idle';
		const STATUS_RUNNING         = 'running';
		const STATUS_PAUSED          = 'paused';
		const STATUS_FAILED          = 'failed';
		const STATUS_NEEDS_ATTENTION = 'needs_attention';
		const STATUS_COMPLETED       = 'completed';

		const MAX_ERRORS       = 100;
		const MAX_FAILED_ITEMS = 1000;

		/** @var string */
		protected $option;

		/** @var array */
		protected $data;

		/**
		 * @param string $option Option name holding the state.
		 */
		public function __construct( $option ) {
			$this->option = $option;
			$this->load();
		}

		public function load() {
			wp_cache_delete( $this->option, 'options' );
			$data       = get_option( $this->option, array() );
			$this->data = array_merge( self::defaults(), is_array( $data ) ? $data : array() );
			return $this;
		}

		public static function defaults() {
			return array(
				'status'       => self::STATUS_IDLE,
				'mode'         => '',
				'current_step' => '',
				'steps'        => array(),
				'errors'       => array(),
				'failed'       => array(),
				'context'      => array(),
				'started_at'   => 0,
				'updated_at'   => 0,
				'completed_at' => 0,
			);
		}

		/**
		 * The status saved in the database right now, read past the object
		 * cache (another request may have paused the run).
		 *
		 * @return string|null Null when nothing is saved.
		 */
		public function stored_status() {
			global $wpdb;
			$raw = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $this->option ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			if ( null === $raw ) {
				return null;
			}
			$data = maybe_unserialize( $raw );
			return is_array( $data ) && isset( $data['status'] ) ? (string) $data['status'] : null;
		}

		public function save() {
			$this->data['updated_at'] = time();
			update_option( $this->option, $this->data, false );
			return $this;
		}

		public function reset( array $data = array() ) {
			$this->data = array_merge( self::defaults(), $data );
			return $this->save();
		}

		public function delete() {
			delete_option( $this->option );
			$this->data = self::defaults();
		}

		public function get( $key, $default = null ) {
			return array_key_exists( $key, $this->data ) ? $this->data[ $key ] : $default;
		}

		public function set( $key, $value ) {
			$this->data[ $key ] = $value;
			return $this;
		}

		public function status() {
			return (string) $this->data['status'];
		}

		public function is( $status ) {
			return $status === $this->data['status'];
		}

		public function context( $key, $default = null ) {
			return isset( $this->data['context'][ $key ] ) ? $this->data['context'][ $key ] : $default;
		}

		public function set_context( $key, $value ) {
			$this->data['context'][ $key ] = $value;
			return $this;
		}

		/**
		 * Progress of one step.
		 *
		 * @param string $step Step key.
		 * @return array{cursor: int, total: int, processed: int, migrated: int, skipped: int, failed: int, done: bool}
		 */
		public function step( $step ) {
			$defaults = array(
				'cursor'    => 0,
				'total'     => 0,
				'processed' => 0,
				'migrated'  => 0,
				'skipped'   => 0,
				'failed'    => 0,
				'done'      => false,
				'counted'   => false,
			);
			$current  = isset( $this->data['steps'][ $step ] ) && is_array( $this->data['steps'][ $step ] ) ? $this->data['steps'][ $step ] : array();
			return array_merge( $defaults, $current );
		}

		public function update_step( $step, array $values ) {
			$this->data['steps'][ $step ] = array_merge( $this->step( $step ), $values );
			return $this;
		}

		public function add_error( $step, $item_id, $message ) {
			array_unshift(
				$this->data['errors'],
				array(
					'step'    => (string) $step,
					'item'    => (string) $item_id,
					'message' => wp_strip_all_tags( (string) $message ),
					'time'    => time(),
				)
			);
			$this->data['errors'] = array_slice( $this->data['errors'], 0, self::MAX_ERRORS );
			return $this;
		}

		public function add_failed( $step, $item_id, $message ) {
			if ( ! isset( $this->data['failed'][ $step ] ) || ! is_array( $this->data['failed'][ $step ] ) ) {
				$this->data['failed'][ $step ] = array();
			}
			if ( count( $this->data['failed'][ $step ] ) < self::MAX_FAILED_ITEMS ) {
				$this->data['failed'][ $step ][ (string) $item_id ] = wp_strip_all_tags( (string) $message );
			}
			return $this->add_error( $step, $item_id, $message );
		}

		public function clear_failed( $step, $item_id ) {
			unset( $this->data['failed'][ $step ][ (string) $item_id ] );
			if ( empty( $this->data['failed'][ $step ] ) ) {
				unset( $this->data['failed'][ $step ] );
			}
			return $this;
		}

		public function failed_items( $step = null ) {
			if ( null === $step ) {
				return $this->data['failed'];
			}
			return isset( $this->data['failed'][ $step ] ) ? $this->data['failed'][ $step ] : array();
		}

		public function failed_count() {
			$count = 0;
			foreach ( $this->data['failed'] as $items ) {
				$count += count( (array) $items );
			}
			return $count;
		}

		public function to_array() {
			return $this->data;
		}
	}
}
