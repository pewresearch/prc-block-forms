<?php
/**
 * REST controller for form funnel analytics.
 *
 * @package PRC\Platform\Block_Forms
 */

namespace PRC\Platform\Block_Forms;

/**
 * Two routes over Form_Analytics_Repository:
 *
 * - `POST form/analytics` is public. The form view script sends batches of
 *   funnel events there. Every event adds exactly one to a daily counter.
 * - `GET form/analytics/{id}` is the funnel report for editors.
 *
 * @package PRC\Platform\Block_Forms
 */
class Form_Analytics_REST_Controller {
	/**
	 * Most events one request may record. Extra events are ignored.
	 */
	const MAX_EVENTS = 20;

	/**
	 * Highest page index a page-aware stage records.
	 */
	const MAX_PAGE_INDEX = 49;

	/**
	 * Longest report window, in days.
	 */
	const MAX_REPORT_DAYS = 366;

	/**
	 * Default report window, in days.
	 */
	const DEFAULT_REPORT_DAYS = 30;

	/**
	 * Object-cache group for per-form field name lists.
	 */
	const FIELDS_CACHE_GROUP = 'prc_block_form_analytics_fields';

	/**
	 * Object-cache group for the collect throttle buckets.
	 */
	const THROTTLE_CACHE_GROUP = 'prc_block_form_analytics_throttle';

	/**
	 * Default per-IP request limit and window (fixed window).
	 */
	const THROTTLE_IP_LIMIT  = 120;
	const THROTTLE_IP_WINDOW = 10 * MINUTE_IN_SECONDS;

	/**
	 * Constructor.
	 *
	 * @param \PRC\Platform\Block_Forms\Loader $loader The loader.
	 */
	public function __construct( $loader ) {
		$loader->add_action( 'rest_api_init', $this, 'register_rest_endpoints' );
	}

	/**
	 * Register the analytics routes.
	 *
	 * @hook rest_api_init
	 */
	public function register_rest_endpoints() {
		register_rest_route(
			'prc-api/v3',
			'form/analytics',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'collect' ),
				'permission_callback' => '__return_true',
			)
		);

		register_rest_route(
			'prc-api/v3',
			'form/analytics/(?P<id>\d+)',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'get_report' ),
				'permission_callback' => array( $this, 'report_permission_callback' ),
				'args'                => array(
					'from' => array(
						'type'    => 'string',
						'default' => '',
					),
					'to'   => array(
						'type'    => 'string',
						'default' => '',
					),
					'days' => array(
						'description' => 'Window length ending on `to`. Used when `from` is empty.',
						'type'        => 'integer',
						'minimum'     => 1,
						'maximum'     => self::MAX_REPORT_DAYS,
						'default'     => self::DEFAULT_REPORT_DAYS,
					),
				),
			)
		);
	}

	/**
	 * Permission callback for the report route.
	 *
	 * @return bool
	 */
	public function report_permission_callback() {
		return current_user_can( Forms::get_responses_capability() );
	}

	/**
	 * Record a batch of funnel events.
	 *
	 * Always answers 204 for a well-formed request, even when every event is
	 * dropped, so a client cannot probe which forms or fields exist.
	 *
	 * @param \WP_REST_Request $request The request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function collect( $request ) {
		$throttled = $this->enforce_throttle();
		if ( is_wp_error( $throttled ) ) {
			return $throttled;
		}

		$body = $request->get_json_params();
		if ( ! is_array( $body ) ) {
			// sendBeacon posts text/plain when the browser omits the JSON type.
			$body = json_decode( (string) $request->get_body(), true );
		}
		$events = is_array( $body ) && isset( $body['events'] ) && is_array( $body['events'] ) ? $body['events'] : array();

		/**
		 * Filter whether form funnel analytics record events. Return false to stop recording.
		 *
		 * @param bool $enabled Default true.
		 */
		if ( apply_filters( 'prc_block_form_analytics_enabled', true ) ) {
			( new Form_Analytics_Repository() )->increment(
				self::normalize_events( $events, array( __CLASS__, 'resolve_form_fields' ) )
			);
		}

		return new \WP_REST_Response( null, 204 );
	}

	/**
	 * Validate raw client events and return the rows to count.
	 *
	 * An event is kept when its form is a published form post and its stage
	 * is in the registry. Page index and field name are kept only on stages
	 * that take them, and a field name only when the form has that field.
	 * Each kept event adds one, whatever count the client sends.
	 *
	 * @param array<int, mixed> $events         Raw events from the client.
	 * @param callable          $resolve_fields Takes a form post ID and returns the form's field names, or null when it is not a published form.
	 * @return array<int, array<string, mixed>> Rows with form_id, stage, page_index, field_name, hits.
	 */
	public static function normalize_events( array $events, callable $resolve_fields ) {
		$stages = Form_Analytics_Repository::get_stages();
		$fields = array();
		$kept   = array();

		foreach ( array_slice( $events, 0, self::MAX_EVENTS ) as $event ) {
			if ( ! is_array( $event ) ) {
				continue;
			}

			$form_id = absint( $event['form_id'] ?? 0 );
			$stage   = isset( $event['stage'] ) && is_string( $event['stage'] ) ? $event['stage'] : '';
			if ( $form_id < 1 || ! isset( $stages[ $stage ] ) ) {
				continue;
			}

			if ( ! array_key_exists( $form_id, $fields ) ) {
				$fields[ $form_id ] = $resolve_fields( $form_id );
			}
			if ( null === $fields[ $form_id ] ) {
				continue;
			}

			$rules      = $stages[ $stage ];
			$page_index = 0;
			if ( ! empty( $rules['page'] ) ) {
				$page_index = min( self::MAX_PAGE_INDEX, absint( $event['page_index'] ?? 0 ) );
			}

			$field_name = '';
			if ( ! empty( $rules['field'] ) ) {
				$candidate = $event['field_name'] ?? '';
				if ( is_string( $candidate ) && in_array( $candidate, $fields[ $form_id ], true ) ) {
					$field_name = $candidate;
				}
			}
			if ( ! empty( $rules['fieldRequired'] ) && '' === $field_name ) {
				continue;
			}

			$kept[] = array(
				'form_id'    => $form_id,
				'stage'      => $stage,
				'page_index' => $page_index,
				'field_name' => $field_name,
				'hits'       => 1,
			);
		}

		return $kept;
	}

	/**
	 * The field names of a published form post.
	 *
	 * @param int $form_id Form post ID.
	 * @return string[]|null Field names, or null when the post is not a published form.
	 */
	public static function resolve_form_fields( $form_id ) {
		$post = get_post( $form_id );
		if ( ! $post || Forms::POST_TYPE !== $post->post_type || 'publish' !== $post->post_status ) {
			return null;
		}

		$cache_key = $form_id . ':' . $post->post_modified_gmt;
		$cached    = wp_cache_get( $cache_key, self::FIELDS_CACHE_GROUP );
		if ( is_array( $cached ) ) {
			return $cached;
		}

		$names     = array();
		$structure = Form_Structure::from_content( (string) $post->post_content );
		foreach ( $structure['fields'] as $field ) {
			if ( '' !== $field['name'] ) {
				$names[] = $field['name'];
			}
		}
		$names = array_values( array_unique( $names ) );

		wp_cache_set( $cache_key, $names, self::FIELDS_CACHE_GROUP, HOUR_IN_SECONDS );
		return $names;
	}

	/**
	 * The funnel report for one form.
	 *
	 * @param \WP_REST_Request $request The request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function get_report( $request ) {
		$form_id = absint( $request->get_param( 'id' ) );
		$post    = get_post( $form_id );
		if ( ! $post || Forms::POST_TYPE !== $post->post_type ) {
			return new \WP_Error( 'form_not_found', 'Form not found.', array( 'status' => 404 ) );
		}

		$today = current_time( 'Y-m-d' );
		$to    = self::sanitize_day( (string) $request->get_param( 'to' ), $today );
		$from  = self::sanitize_day( (string) $request->get_param( 'from' ), self::shift_day( $to, -( max( 1, (int) $request->get_param( 'days' ) ) - 1 ) ) );
		if ( $from > $to ) {
			$from = $to;
		}
		$earliest = self::shift_day( $to, -( self::MAX_REPORT_DAYS - 1 ) );
		if ( $from < $earliest ) {
			$from = $earliest;
		}

		return new \WP_REST_Response( ( new Form_Analytics_Repository() )->get_report( $form_id, $from, $to ) );
	}

	/**
	 * A valid Y-m-d day, or the fallback.
	 *
	 * @param string $value    Candidate day.
	 * @param string $fallback Day to use when the candidate is not a real date.
	 * @return string
	 */
	public static function sanitize_day( $value, $fallback ) {
		if ( 1 === preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/', $value, $parts ) && checkdate( (int) $parts[2], (int) $parts[3], (int) $parts[1] ) ) {
			return $value;
		}
		return $fallback;
	}

	/**
	 * A day plus or minus a number of days.
	 *
	 * @param string $day   Y-m-d.
	 * @param int    $delta Days to add. Negative goes back.
	 * @return string
	 */
	private static function shift_day( $day, $delta ) {
		return gmdate( 'Y-m-d', strtotime( $day . ' ' . ( $delta >= 0 ? '+' : '' ) . $delta . ' days' ) );
	}

	/**
	 * Enforce per-IP request throttling.
	 *
	 * @return true|\WP_Error
	 */
	private function enforce_throttle() {
		if ( ! function_exists( '\\PRC\\Platform\\rate_limit_hit' ) ) {
			return true;
		}

		/**
		 * Filter the throttle limits for the analytics collect route.
		 *
		 * @param array{limit:int,window:int} $limits
		 */
		$limits = apply_filters(
			'prc_block_form_analytics_throttle',
			array(
				'limit'  => self::THROTTLE_IP_LIMIT,
				'window' => self::THROTTLE_IP_WINDOW,
			)
		);

		$ip = function_exists( '\\PRC\\Platform\\get_client_ip' )
			? \PRC\Platform\get_client_ip()
			: '';

		if ( '' !== $ip && isset( $limits['limit'], $limits['window'] ) ) {
			if ( \PRC\Platform\rate_limit_hit(
				'ip_' . md5( $ip ),
				(int) $limits['limit'],
				(int) $limits['window'],
				self::THROTTLE_CACHE_GROUP
			) ) {
				return new \WP_Error( 'rate_limited', 'Too many requests. Please try again later.', array( 'status' => 429 ) );
			}
		}

		return true;
	}
}
