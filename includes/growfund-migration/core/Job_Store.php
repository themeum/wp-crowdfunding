<?php
/**
 * Persistent state of one job (the migration or the removal), stored in the
 * jobs table.
 *
 * Concurrency: a request may only process a batch while it holds the job's
 * lease. The lease is taken with one conditional UPDATE (atomic), expires on
 * its own if the request dies, and every progress write is conditioned on the
 * lease token, so a request that lost its lease can never commit progress.
 *
 * @package WPCF\Growfund_Migration
 */

namespace WPCF\Growfund_Migration\Core;

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( '\WPCF\Growfund_Migration\Core\Job_Store' ) ) {

	class Job_Store {

		const STATUS_IDLE            = 'idle';
		const STATUS_RUNNING         = 'running';
		const STATUS_PAUSED          = 'paused';
		const STATUS_FAILED          = 'failed';
		const STATUS_NEEDS_ATTENTION = 'needs_attention';
		const STATUS_COMPLETED       = 'completed';

		/** Seconds before a lease left by a crashed request can be taken over. */
		const LEASE_SECONDS = 60;

		const MAX_ERRORS = 100;

		/** @var string */
		protected $job;

		/** @var array */
		protected $data;

		/** @var string|null Lease token held by this request. */
		protected $token = null;

		/**
		 * @param string $job Job name ('migration' or 'removal').
		 */
		public function __construct( $job ) {
			$this->job = $job;
		}

		public function job() {
			return $this->job;
		}

		public static function defaults() {
			return array(
				'status'       => self::STATUS_IDLE,
				'mode'         => '',
				'current_step' => '',
				'steps'        => array(),
				'context'      => array(),
				'errors'       => array(),
				'started_at'   => 0,
				'updated_at'   => 0,
			);
		}

		/**
		 * Read the row (fresh from the database).
		 *
		 * @return bool Whether the job exists.
		 */
		public function load() {
			$this->data = self::defaults();
			if ( ! Schema::exists( Schema::JOBS ) ) {
				return false;
			}
			$rows = Db::select( 'SELECT * FROM ' . Db::table( Schema::JOBS ) . ' WHERE job = :job', array( 'job' => $this->job ) );
			if ( ! $rows ) {
				return false;
			}
			$row        = $rows[0];
			$this->data = array(
				'status'       => (string) $row->status,
				'mode'         => (string) $row->mode,
				'current_step' => (string) $row->current_step,
				'steps'        => self::decode( $row->steps ),
				'context'      => self::decode( $row->context ),
				'errors'       => self::decode( $row->errors ),
				'started_at'   => (int) $row->started_at,
				'updated_at'   => (int) $row->updated_at,
			);
			return true;
		}

		/**
		 * Create (or replace) the job row.
		 *
		 * @param array $data Initial values.
		 * @return void
		 */
		public function create( array $data ) {
			$this->data = array_merge( self::defaults(), $data );
			Db::execute( 'DELETE FROM ' . Db::table( Schema::JOBS ) . ' WHERE job = :job', array( 'job' => $this->job ) );
			Db::insert_rows(
				Schema::JOBS,
				array( 'job', 'status', 'mode', 'lease_token', 'lease_until', 'current_step', 'steps', 'context', 'errors', 'started_at', 'updated_at' ),
				array(
					array(
						$this->job,
						$this->data['status'],
						$this->data['mode'],
						null,
						0,
						'',
						self::encode( $this->data['steps'] ),
						self::encode( $this->data['context'] ),
						self::encode( $this->data['errors'] ),
						time(),
						time(),
					),
				)
			);
		}

		public function delete() {
			if ( Schema::exists( Schema::JOBS ) ) {
				Db::execute( 'DELETE FROM ' . Db::table( Schema::JOBS ) . ' WHERE job = :job', array( 'job' => $this->job ) );
			}
			$this->data = self::defaults();
		}

		/* ---------- Lease ---------- */

		/**
		 * Take the job's lease.
		 *
		 * @return bool
		 */
		public function acquire() {
			if ( ! Schema::exists( Schema::JOBS ) ) {
				return false;
			}
			$token   = bin2hex( random_bytes( 16 ) );
			$now     = time();
			$updated = Db::execute(
				'UPDATE ' . Db::table( Schema::JOBS ) . ' SET lease_token = :token, lease_until = :until
				WHERE job = :job AND ( lease_token IS NULL OR lease_until < :now )',
				array(
					'token' => $token,
					'until' => $now + self::LEASE_SECONDS,
					'job'   => $this->job,
					'now'   => $now,
				)
			);
			if ( 1 !== $updated ) {
				return false;
			}
			$this->token = $token;
			return true;
		}

		/**
		 * Extend the lease (called between batches of a long request).
		 *
		 * @return bool False when the lease was lost.
		 */
		public function renew() {
			if ( ! $this->token ) {
				return false;
			}
			$changed = Db::execute(
				'UPDATE ' . Db::table( Schema::JOBS ) . ' SET lease_until = :until WHERE job = :job AND lease_token = :token',
				array(
					'until' => time() + self::LEASE_SECONDS,
					'job'   => $this->job,
					'token' => $this->token,
				)
			);
			// MySQL counts changed rows only: within the same second nothing changes.
			return 1 === $changed || $this->holds_lease();
		}

		public function release() {
			if ( ! $this->token ) {
				return;
			}
			try {
				Db::execute(
					'UPDATE ' . Db::table( Schema::JOBS ) . ' SET lease_token = NULL, lease_until = 0 WHERE job = :job AND lease_token = :token',
					array(
						'job'   => $this->job,
						'token' => $this->token,
					)
				);
			} catch ( \Throwable $e ) {
				// The lease expires by itself.
				unset( $e );
			}
			$this->token = null;
		}

		public function is_locked() {
			if ( ! Schema::exists( Schema::JOBS ) ) {
				return false;
			}
			return (bool) Db::scalar(
				'SELECT COUNT(*) FROM ' . Db::table( Schema::JOBS ) . ' WHERE job = :job AND lease_token IS NOT NULL AND lease_until >= :now',
				array(
					'job' => $this->job,
					'now' => time(),
				)
			);
		}

		/* ---------- Writes ---------- */

		/**
		 * Persist progress (steps, current step, context, errors). Conditioned on
		 * the lease, so it is meant to run inside the batch's transaction.
		 *
		 * @throws Migration_Exception When this request no longer holds the lease.
		 */
		public function save_progress() {
			$updated = Db::execute(
				'UPDATE ' . Db::table( Schema::JOBS ) . ' SET current_step = :step, steps = :steps, context = :context, errors = :errors, updated_at = :now
				WHERE job = :job AND lease_token = :token',
				array(
					'step'    => (string) $this->data['current_step'],
					'steps'   => self::encode( $this->data['steps'] ),
					'context' => self::encode( $this->data['context'] ),
					'errors'  => self::encode( $this->data['errors'] ),
					'now'     => time(),
					'job'     => $this->job,
					'token'   => (string) $this->token,
				)
			);
			// MySQL reports 0 affected rows when nothing changed; check the lease explicitly then.
			if ( 0 === $updated && ! $this->holds_lease() ) {
				throw new Lease_Lost_Exception( 'Another request took over this job.' );
			}
		}

		protected function holds_lease() {
			return (bool) Db::scalar(
				'SELECT COUNT(*) FROM ' . Db::table( Schema::JOBS ) . ' WHERE job = :job AND lease_token = :token',
				array(
					'job'   => $this->job,
					'token' => (string) $this->token,
				)
			);
		}

		/**
		 * Change the status. With $from, only when the stored status is one of them
		 * (atomic transition, e.g. running → paused from another request).
		 *
		 * @param string        $status New status.
		 * @param string[]|null $from   Allowed current statuses.
		 * @return bool Whether the row changed.
		 */
		public function set_status( $status, array $from = null ) {
			$bindings = array(
				'status' => $status,
				'job'    => $this->job,
				'now'    => time(),
			);
			$where    = '';
			if ( $from ) {
				list( $in, $in_bindings ) = Db::in_list( $from, 'f' );
				$where                    = " AND status IN ({$in})";
				$bindings                 = array_merge( $bindings, $in_bindings );
			}
			$changed = Db::execute( 'UPDATE ' . Db::table( Schema::JOBS ) . " SET status = :status, updated_at = :now WHERE job = :job{$where}", $bindings );
			if ( $changed ) {
				$this->data['status'] = $status;
			}
			return $changed > 0;
		}

		/**
		 * The status saved right now (another request may have paused the job).
		 *
		 * @return string
		 */
		public function stored_status() {
			$status = Db::scalar( 'SELECT status FROM ' . Db::table( Schema::JOBS ) . ' WHERE job = :job', array( 'job' => $this->job ) );
			return null === $status ? self::STATUS_IDLE : (string) $status;
		}

		/* ---------- In-memory state ---------- */

		public function status() {
			return (string) $this->data['status'];
		}

		public function is( $status ) {
			return $status === $this->data['status'];
		}

		public function get( $key, $default = null ) {
			return array_key_exists( $key, $this->data ) ? $this->data[ $key ] : $default;
		}

		public function set( $key, $value ) {
			$this->data[ $key ] = $value;
			return $this;
		}

		public function context( $key, $default = null ) {
			return isset( $this->data['context'][ $key ] ) ? $this->data['context'][ $key ] : $default;
		}

		public function set_context( $key, $value ) {
			$this->data['context'][ $key ] = $value;
			return $this;
		}

		/**
		 * @param string $step Step key.
		 * @return array{cursor: int, total: int, processed: int, migrated: int, skipped: int, failed: int, done: bool, counted: bool}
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

		public function to_array() {
			return $this->data;
		}

		/* ---------- Failures ---------- */

		/**
		 * Record failed source records (bulk, idempotent).
		 *
		 * @param string            $step     Step key.
		 * @param array<int,string> $failures Source ID => message.
		 * @return void
		 */
		public function add_failures( $step, array $failures ) {
			if ( ! $failures ) {
				return;
			}
			$rows = array();
			foreach ( $failures as $id => $message ) {
				$rows[] = array( $this->job, $step, (int) $id, wp_strip_all_tags( (string) $message ), time() );
				$this->add_error( $step, $id, $message );
			}
			$table = Db::table( Schema::FAILURES );
			// Re-failing a record keeps one row with the latest message.
			Db::execute( "DELETE FROM {$table} WHERE job = :job AND step = :step AND source_id IN (" . Db::id_list( array_keys( $failures ) ) . ')', array( 'job' => $this->job, 'step' => $step ) );
			Db::insert_rows( Schema::FAILURES, array( 'job', 'step', 'source_id', 'message', 'created_at' ), $rows );
		}

		public function clear_failures( $step, array $ids ) {
			if ( ! $ids ) {
				return;
			}
			Db::execute(
				'DELETE FROM ' . Db::table( Schema::FAILURES ) . ' WHERE job = :job AND step = :step AND source_id IN (' . Db::id_list( $ids ) . ')',
				array(
					'job'  => $this->job,
					'step' => $step,
				)
			);
		}

		/**
		 * @param string|null $step  Step key, or null for all steps.
		 * @param int         $limit Maximum number of IDs.
		 * @return array<string, int[]> Step => failed source IDs (ascending).
		 */
		public function failed_ids( $step = null, $limit = 500, $after = 0 ) {
			if ( ! Schema::exists( Schema::FAILURES ) ) {
				return array();
			}
			$bindings = array(
				'job'   => $this->job,
				'after' => (int) $after,
			);
			$where    = ' AND source_id > :after';
			if ( null !== $step ) {
				$where           .= ' AND step = :step';
				$bindings['step'] = $step;
			}
			$out = array();
			foreach ( Db::select( 'SELECT step, source_id FROM ' . Db::table( Schema::FAILURES ) . " WHERE job = :job{$where} ORDER BY step, source_id LIMIT " . (int) $limit, $bindings ) as $row ) {
				$out[ (string) $row->step ][] = (int) $row->source_id;
			}
			return $out;
		}

		public function failed_count() {
			if ( ! Schema::exists( Schema::FAILURES ) ) {
				return 0;
			}
			return (int) Db::scalar( 'SELECT COUNT(*) FROM ' . Db::table( Schema::FAILURES ) . ' WHERE job = :job', array( 'job' => $this->job ) );
		}

		public function delete_failures() {
			if ( Schema::exists( Schema::FAILURES ) ) {
				Db::execute( 'DELETE FROM ' . Db::table( Schema::FAILURES ) . ' WHERE job = :job', array( 'job' => $this->job ) );
			}
		}

		/* ---------- JSON ---------- */

		protected static function encode( $value ) {
			$json = wp_json_encode( $value );
			return false === $json ? '[]' : $json;
		}

		protected static function decode( $value ) {
			$data = json_decode( (string) $value, true );
			return is_array( $data ) ? $data : array();
		}
	}
}
