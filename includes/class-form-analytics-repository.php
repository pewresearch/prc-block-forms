<?php
/**
 * Data access for form funnel analytics counters.
 *
 * @package PRC\Platform\Block_Forms
 */

namespace PRC\Platform\Block_Forms;

/**
 * Increments and reads the daily funnel counters.
 *
 * The stage registry lives in `analytics-stages.json`, the one file the PHP
 * allow-list and the view script both read, so a stage cannot exist on one
 * side only.
 *
 * @package PRC\Platform\Block_Forms
 */
class Form_Analytics_Repository {
	// The counters live in a dedicated table, so queries are direct and uncached by design.
	// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

	/**
	 * Most rows a report lists for a ranked breakdown (fields, pages).
	 */
	const TOP_LIMIT = 10;

	/**
	 * Funnel stages a report totals, in funnel order.
	 *
	 * @var string[]
	 */
	const TOTAL_STAGES = array( 'view', 'start', 'submit_attempt', 'success', 'error', 'abandon', 'validation_error' );

	/**
	 * Parsed stage registry, loaded once per request.
	 *
	 * @var array<string, array<string, bool>>|null
	 */
	private static $stages = null;

	/**
	 * Schema manager.
	 *
	 * @var Form_Analytics_Schema
	 */
	private $schema;

	/**
	 * Constructor.
	 *
	 * @param Form_Analytics_Schema|null $schema Schema manager. Default: a new one.
	 */
	public function __construct( $schema = null ) {
		$this->schema = $schema ? $schema : new Form_Analytics_Schema();
	}

	/**
	 * The stage registry: stage name => the extra dimensions it accepts.
	 *
	 * Keys per stage: `page` (takes a page index), `field` (takes a field
	 * name), `fieldRequired` (an event without a known field is dropped).
	 *
	 * @return array<string, array<string, bool>>
	 */
	public static function get_stages() {
		if ( null === self::$stages ) {
			$json         = file_get_contents( __DIR__ . '/analytics-stages.json' ); // phpcs:ignore WordPressVIPMinimum.Performance.FetchingRemoteData.FileGetContentsUnknown, WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local file.
			$decoded      = json_decode( (string) $json, true );
			self::$stages = is_array( $decoded ) ? $decoded : array();
		}
		return self::$stages;
	}

	/**
	 * Collapse events that share a bucket into one row with a summed count.
	 *
	 * @param array<int, array<string, mixed>> $events Normalized events.
	 * @return array<int, array<string, mixed>> One row per bucket.
	 */
	public static function aggregate( array $events ) {
		$buckets = array();
		foreach ( $events as $event ) {
			$key = implode( '|', array( $event['form_id'], $event['stage'], $event['page_index'], $event['field_name'] ) );
			if ( isset( $buckets[ $key ] ) ) {
				$buckets[ $key ]['hits'] += $event['hits'];
			} else {
				$buckets[ $key ] = $event;
			}
		}
		return array_values( $buckets );
	}

	/**
	 * Add events to today's counters.
	 *
	 * @param array<int, array<string, mixed>> $events Normalized events: form_id, stage, page_index, field_name, hits.
	 * @return bool True when every row was written.
	 */
	public function increment( array $events ) {
		$rows = self::aggregate( $events );
		if ( empty( $rows ) ) {
			return true;
		}

		if ( false !== $this->upsert( $rows ) ) {
			return true;
		}

		// The version option can say the schema is current while the table is
		// missing or broken (for example after a database sync). Repair once,
		// then try once more.
		$this->schema->maybe_upgrade_table( true );

		return false !== $this->upsert( $rows );
	}

	/**
	 * Run one multi-row upsert.
	 *
	 * @param array<int, array<string, mixed>> $rows Aggregated rows.
	 * @return int|false Rows affected, or false on failure.
	 */
	private function upsert( array $rows ) {
		global $wpdb;

		$day          = current_time( 'Y-m-d' );
		$placeholders = array();
		$values       = array();
		foreach ( $rows as $row ) {
			$placeholders[] = '(%d,%s,%s,%d,%s,%d)';
			array_push(
				$values,
				$row['form_id'],
				$day,
				$row['stage'],
				$row['page_index'],
				$row['field_name'],
				$row['hits']
			);
		}

		$sql = 'INSERT INTO ' . $this->schema->get_table_name() . ' (form_id, day, stage, page_index, field_name, hits) VALUES '
			. implode( ',', $placeholders )
			. ' ON DUPLICATE KEY UPDATE hits = hits + VALUES(hits)';

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- placeholders are built above, values are bound here.
		return $wpdb->query( $wpdb->prepare( $sql, $values ) );
	}

	/**
	 * A form's funnel between two days, inclusive.
	 *
	 * @param int    $form_id Form post ID.
	 * @param string $from    First day, Y-m-d.
	 * @param string $to      Last day, Y-m-d.
	 * @return array<string, mixed> See build_report().
	 */
	public function get_report( $form_id, $from, $to ) {
		global $wpdb;

		$table = $this->schema->get_table_name();
		$rows  = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT stage, page_index, field_name, SUM(hits) AS total FROM {$table} WHERE form_id = %d AND day BETWEEN %s AND %s GROUP BY stage, page_index, field_name",
				$form_id,
				$from,
				$to
			),
			ARRAY_A
		);

		return self::build_report( is_array( $rows ) ? $rows : array(), $from, $to );
	}

	/**
	 * Turn grouped counter rows into a report.
	 *
	 * Rates are fractions between 0 and 1, or null when the denominator is zero.
	 *
	 * @param array<int, array<string, mixed>> $rows Rows with stage, page_index, field_name, total.
	 * @param string                           $from First day, Y-m-d.
	 * @param string                           $to   Last day, Y-m-d.
	 * @return array<string, mixed>
	 */
	public static function build_report( array $rows, $from, $to ) {
		$totals            = array_fill_keys( self::TOTAL_STAGES, 0 );
		$pages             = array();
		$abandon_fields    = array();
		$abandon_pages     = array();
		$validation_fields = array();

		foreach ( $rows as $row ) {
			$stage = (string) $row['stage'];
			$total = (int) $row['total'];
			$page  = (int) $row['page_index'];
			$field = (string) $row['field_name'];

			if ( isset( $totals[ $stage ] ) ) {
				$totals[ $stage ] += $total;
			}

			if ( 'page_reached' === $stage ) {
				$pages[ $page ] = ( $pages[ $page ] ?? 0 ) + $total;
			} elseif ( 'abandon' === $stage ) {
				$abandon_pages[ $page ] = ( $abandon_pages[ $page ] ?? 0 ) + $total;
				if ( '' !== $field ) {
					$abandon_fields[ $field ] = ( $abandon_fields[ $field ] ?? 0 ) + $total;
				}
			} elseif ( 'validation_error' === $stage && '' !== $field ) {
				$validation_fields[ $field ] = ( $validation_fields[ $field ] ?? 0 ) + $total;
			}
		}

		ksort( $pages );
		$page_rows = array();
		foreach ( $pages as $page => $reached ) {
			$page_rows[] = array(
				'page_index' => $page,
				'reached'    => $reached,
			);
		}

		return array(
			'from'              => $from,
			'to'                => $to,
			'totals'            => $totals,
			'rates'             => array(
				'start_rate'      => self::ratio( $totals['start'], $totals['view'] ),
				'completion_rate' => self::ratio( $totals['success'], $totals['start'] ),
				'abandon_rate'    => self::ratio( $totals['abandon'], $totals['start'] ),
			),
			'pages'             => $page_rows,
			'abandon_fields'    => self::rank( $abandon_fields, 'field_name' ),
			'abandon_pages'     => self::rank( $abandon_pages, 'page_index' ),
			'validation_fields' => self::rank( $validation_fields, 'field_name' ),
		);
	}

	/**
	 * Completion rate per form for the last N days.
	 *
	 * @param int $days Window length in days, counting today.
	 * @return array<int, float> Form post ID => completion rate. Forms with no starts are absent.
	 */
	public function get_completion_rates( $days ) {
		global $wpdb;

		$table = $this->schema->get_table_name();
		$from  = gmdate( 'Y-m-d', strtotime( current_time( 'Y-m-d' ) . ' -' . max( 0, (int) $days - 1 ) . ' days' ) );
		$rows  = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT form_id, SUM(CASE WHEN stage = 'start' THEN hits ELSE 0 END) AS starts, SUM(CASE WHEN stage = 'success' THEN hits ELSE 0 END) AS successes FROM {$table} WHERE day >= %s AND stage IN ('start', 'success') GROUP BY form_id",
				$from
			),
			ARRAY_A
		);

		$rates = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$rate = self::ratio( (int) $row['successes'], (int) $row['starts'] );
			if ( null !== $rate ) {
				$rates[ (int) $row['form_id'] ] = $rate;
			}
		}
		return $rates;
	}

	/**
	 * Delete counters older than a day.
	 *
	 * @param string $day Rows with a day before this one (Y-m-d) are deleted.
	 * @return int Rows deleted.
	 */
	public function purge_before( $day ) {
		global $wpdb;

		$table = $this->schema->get_table_name();
		return (int) $wpdb->query(
			$wpdb->prepare(
				"DELETE FROM {$table} WHERE day < %s",
				$day
			)
		);
	}

	/**
	 * Delete every counter of one form.
	 *
	 * @param int $form_id Form post ID.
	 * @return int Rows deleted.
	 */
	public function delete_form( $form_id ) {
		global $wpdb;

		if ( ! $this->schema->table_exists() ) {
			return 0;
		}

		$table = $this->schema->get_table_name();
		return (int) $wpdb->query(
			$wpdb->prepare(
				"DELETE FROM {$table} WHERE form_id = %d",
				(int) $form_id
			)
		);
	}

	/**
	 * A fraction rounded to four places, or null when the denominator is zero.
	 *
	 * @param int $numerator   Numerator.
	 * @param int $denominator Denominator.
	 * @return float|null
	 */
	private static function ratio( $numerator, $denominator ) {
		return $denominator > 0 ? round( $numerator / $denominator, 4 ) : null;
	}

	/**
	 * Order a count map highest first and keep the top rows.
	 *
	 * @param array<string|int, int> $counts Key => count.
	 * @param string                 $label  Name of the key in each output row.
	 * @return array<int, array<string, mixed>>
	 */
	private static function rank( array $counts, $label ) {
		// Equal counts keep their input order, so a report does not reshuffle between loads.
		uasort(
			$counts,
			static function ( $a, $b ) {
				return $b <=> $a;
			}
		);

		$ranked = array();
		foreach ( array_slice( $counts, 0, self::TOP_LIMIT, true ) as $key => $count ) {
			$ranked[] = array(
				$label  => $key,
				'count' => $count,
			);
		}
		return $ranked;
	}

	// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
}
