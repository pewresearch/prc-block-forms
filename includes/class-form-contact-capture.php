<?php
/**
 * Contact capture from sendToEmail forms.
 *
 * @package PRC\Platform\Block_Forms
 */

namespace PRC\Platform\Block_Forms;

/**
 * Saves the sender of a sent contact form as a silent, unverified contact.
 *
 * The request only queues an Action Scheduler job for the stored response
 * row, so the form's reply never changes. The job hands the address to the
 * `prc_platform_capture_email` filter, which User Accounts handles. Block
 * Forms does not depend on User Accounts.
 *
 * The authored form must hold the terms box (a checkbox named
 * agreeToTermsAndConditions), and the sender must tick it. No ticked box, no
 * capture. A form opts out with `captureContact: false` in its action config.
 */
class Form_Contact_Capture {
	public const HOOK = 'prc_block_forms_capture_contact';

	public const GROUP = 'prc-contact-capture';

	public const FLAG = 'user-accounts/contact-capture';

	public const FILTER = 'prc_platform_capture_email';

	public const TERMS_FIELD = 'agreeToTermsAndConditions';

	public const TERMS_FIELD_FILTER = 'prc_contact_capture_terms_field';

	public const LIMITS_FILTER = 'prc_contact_capture_limits';

	public const CACHE_GROUP = 'prc_contact_capture';

	public const MAX_RETRIES = 4;

	public const RETRY_BASE_DELAY = MINUTE_IN_SECONDS;

	public const MAX_TERMS_LABEL = 300;

	/**
	 * Gate results: capture is off for this form, the box is not ticked, or the row can be queued.
	 */
	public const OFF      = 'off';
	public const NO_TERMS = 'no_terms';
	public const READY    = 'ready';

	public const COUNTERS = array( 'no_terms', 'ip_limit', 'deduped', 'global_budget', 'write_conflict' );

	/**
	 * Errors from a profiles service that is down. They do not depend on the address.
	 */
	private const OUTAGE_CODES = array( 'firestore_unreachable', 'firestore_token' );

	/**
	 * Constructor.
	 *
	 * @param \PRC\Platform\Block_Forms\Loader|null $loader The loader.
	 */
	public function __construct( $loader = null ) {
		if ( null !== $loader ) {
			$loader->add_action( self::HOOK, $this, 'run', 10, 2 );
			$loader->add_filter( 'prc_block_form_action_config', $this, 'sign_action_config', 10, 3 );
		}
	}

	/**
	 * Sign captureContact, as forwardTo is signed, so a visitor cannot turn
	 * capture on for an inline form whose author turned it off or left out
	 * the terms box.
	 *
	 * @hook prc_block_form_action_config
	 * @param array          $action_config Action config.
	 * @param string         $form_action   Form action name.
	 * @param \WP_Block|null $block         Form block instance.
	 * @return array
	 */
	public function sign_action_config( $action_config, $form_action, $block = null ) {
		if ( 'sendToEmail' !== $form_action || ! is_array( $action_config ) ) {
			return $action_config;
		}
		unset( $action_config['captureContactSig'] );
		$forward_to = (string) ( $action_config['forwardTo'] ?? '' );
		if ( $block instanceof \WP_Block && self::form_can_capture( $block->parsed_block ) && filter_var( $forward_to, FILTER_VALIDATE_EMAIL ) ) {
			$action_config['captureContactSig'] = self::sign_capture( $forward_to );
		}
		return $action_config;
	}

	/**
	 * HMAC that says capture is on for the inline form that sends to this recipient.
	 *
	 * @param string $forward_to The form's signed recipient.
	 * @return string
	 */
	public static function sign_capture( string $forward_to ): string {
		return hash_hmac( 'sha256', 'capture-contact|' . strtolower( $forward_to ), wp_salt( 'auth' ) );
	}

	/**
	 * Whether a form block's attributes leave capture on. It is on unless the author turned it off.
	 *
	 * @param array $attrs Attributes of a prc-block/form block.
	 * @return bool
	 */
	public static function capture_on( array $attrs ): bool {
		$config = is_array( $attrs['actionConfig'] ?? null ) ? $attrs['actionConfig'] : array();
		return false !== ( $config['captureContact'] ?? true );
	}

	/**
	 * Whether an authored form can capture: captureContact is on and the form holds the terms box.
	 * A terms field that only the request carries is not consent.
	 *
	 * @param array $form A parsed prc-block/form block.
	 * @return bool
	 */
	public static function form_can_capture( array $form ): bool {
		$attrs = is_array( $form['attrs'] ?? null ) ? $form['attrs'] : array();
		$inner = is_array( $form['innerBlocks'] ?? null ) ? $form['innerBlocks'] : array();
		return self::capture_on( $attrs ) && self::has_terms_box( $inner );
	}

	/**
	 * Whether the blocks hold a checkbox with the terms field name.
	 *
	 * @param array $blocks Parsed blocks, such as a form's inner blocks.
	 * @return bool
	 */
	public static function has_terms_box( array $blocks ): bool {
		$name = self::terms_field();
		foreach ( $blocks as $block ) {
			if ( ! is_array( $block ) ) {
				continue;
			}
			$input_name = $block['attrs']['metadata']['name'] ?? null;
			if ( 'prc-block/form-input-checkbox' === ( $block['blockName'] ?? '' ) && $name === $input_name && 'checkbox' === ( $block['attrs']['type'] ?? 'checkbox' ) ) {
				return true;
			}
			if ( self::has_terms_box( is_array( $block['innerBlocks'] ?? null ) ? $block['innerBlocks'] : array() ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Every prc-block/form block with the sendToEmail action, in document order.
	 *
	 * @param array $blocks Parsed blocks.
	 * @return array<int, array> The form blocks.
	 */
	public static function send_to_email_forms( array $blocks ): array {
		$forms = array();
		foreach ( $blocks as $block ) {
			if ( ! is_array( $block ) ) {
				continue;
			}
			if ( 'prc-block/form' === ( $block['blockName'] ?? '' ) && 'sendToEmail' === ( $block['attrs']['action'] ?? '' ) ) {
				$forms[] = $block;
			}
			if ( ! empty( $block['innerBlocks'] ) && is_array( $block['innerBlocks'] ) ) {
				array_push( $forms, ...self::send_to_email_forms( $block['innerBlocks'] ) );
			}
		}
		return $forms;
	}

	/**
	 * The name of the terms checkbox. createContact in User Accounts reads the same filter.
	 *
	 * @return string
	 */
	public static function terms_field(): string {
		$name = apply_filters( self::TERMS_FIELD_FILTER, self::TERMS_FIELD );
		return is_string( $name ) && '' !== $name ? $name : self::TERMS_FIELD;
	}

	/**
	 * The ticked terms box among the fields, as consent evidence.
	 *
	 * @param array $fields Submitted or stored fields.
	 * @return array{terms_field: string, terms_label: string}|null Null when no box with the terms name is ticked.
	 */
	public static function ticked_terms( array $fields ): ?array {
		$name = self::terms_field();
		foreach ( $fields as $field ) {
			$field_name = is_array( $field ) ? ( $field['name'] ?? null ) : null;
			if ( $name !== $field_name || 'checkbox' !== ( $field['type'] ?? null ) || true !== ( $field['checked'] ?? null ) ) {
				continue;
			}
			$label = is_scalar( $field['label'] ?? null ) ? sanitize_text_field( (string) $field['label'] ) : '';
			return array(
				'terms_field' => $name,
				'terms_label' => mb_substr( $label, 0, self::MAX_TERMS_LABEL ),
			);
		}
		return null;
	}

	/**
	 * Whether contact capture is on for the site and something handles it.
	 *
	 * @return bool
	 */
	public static function enabled(): bool {
		if ( ! class_exists( '\\PRC\\Primitives\\Feature_Flags\\FeatureFlags' ) || ! function_exists( '\\PRC\\Primitives\\Feature_Flags\\is_feature_enabled' ) ) {
			return false;
		}
		if ( null === \PRC\Primitives\Feature_Flags\FeatureFlags::get( self::FLAG ) ) {
			return false;
		}
		return \PRC\Primitives\Feature_Flags\is_feature_enabled( self::FLAG, new \PRC\Primitives\Feature_Flags\VisitorContext() ) && false !== has_filter( self::FILTER );
	}

	/**
	 * Decide, before the row is stored, whether this entry can be captured.
	 *
	 * @param array  $form_data Decoded request body.
	 * @param string $target    The resolved recipient.
	 * @param array  $fields    Validated fields.
	 * @return string self::OFF, self::NO_TERMS, or self::READY.
	 */
	public static function gate( array $form_data, string $target, array $fields ): string {
		try {
			if ( ! self::enabled() || ! self::form_allows_capture( $form_data, $target ) ) {
				return self::OFF;
			}
			return null === self::ticked_terms( $fields ) ? self::NO_TERMS : self::READY;
		} catch ( \Throwable $e ) {
			self::log( sprintf( 'Contact capture gate failed (%s). The form answers as usual.', get_class( $e ) ) );
			return self::OFF;
		}
	}

	/**
	 * After a sent, non-spam row is stored: queue its capture job, or count why not.
	 *
	 * It never throws. The email is already sent, and a failure here must not change the answer.
	 *
	 * @param int    $row_id The stored response row.
	 * @param string $gate   The result of gate().
	 * @return void
	 */
	public static function queue( int $row_id, string $gate ): void {
		try {
			if ( self::NO_TERMS === $gate ) {
				self::count( 'no_terms' );
				return;
			}
			if ( self::READY !== $gate || $row_id <= 0 || ! function_exists( 'as_enqueue_async_action' ) ) {
				return;
			}
			$ip = self::client_ip();
			if ( '' !== $ip && self::over( 'ip', self::hmac( 'ip', $ip ) ) ) {
				self::count( 'ip_limit' );
				return;
			}
			as_enqueue_async_action( self::HOOK, array( $row_id ), self::GROUP, true );
		} catch ( \Throwable $e ) {
			self::log( sprintf( 'Contact capture for response %d could not be queued (%s). The form answered as usual.', $row_id, get_class( $e ) ) );
		}
	}

	/**
	 * The visitor IP for the row and the per-IP limit, or ''.
	 *
	 * @return string
	 */
	public static function client_ip(): string {
		return function_exists( '\\PRC\\Platform\\get_client_ip' ) ? (string) \PRC\Platform\get_client_ip() : '';
	}

	/**
	 * Action Scheduler callback.
	 *
	 * @hook prc_block_forms_capture_contact
	 * @param mixed $row_id  Response row ID.
	 * @param mixed $attempt Retries so far.
	 * @return void
	 * @throws \RuntimeException When the capture failed, so Action Scheduler records the failure. The message holds codes only.
	 */
	public function run( $row_id, $attempt = 0 ): void {
		$result = self::capture( (int) $row_id, (int) $attempt );
		if ( is_wp_error( $result ) ) {
			throw new \RuntimeException( esc_html( sprintf( '%s response %d try %d: %s', self::HOOK, (int) $row_id, (int) $attempt + 1, $result->get_error_code() ) ) );
		}
	}

	/**
	 * Capture the sender of one stored response.
	 *
	 * @param int $row_id  Response row ID.
	 * @param int $attempt Retries so far. The dedupe and the global budget count the first try only.
	 * @return string|\WP_Error The outcome (captured, disabled, gone, skipped, no_terms, no_email, deduped, global_budget, write_conflict, unhandled), or the error of a failed try. An outage error schedules the next try first.
	 */
	public static function capture( int $row_id, int $attempt = 0 ) {
		if ( ! self::enabled() ) {
			return 'disabled';
		}

		$row = ( new Form_Response_Repository() )->get( $row_id );
		if ( null === $row ) {
			return 'gone';
		}
		if ( ! empty( $row['is_spam'] ) || in_array( $row['status'] ?? '', array( 'spam', 'send_failed' ), true ) ) {
			return 'skipped';
		}

		$fields = is_array( $row['fields'] ?? null ) ? $row['fields'] : array();
		$terms  = self::ticked_terms( $fields );
		if ( null === $terms ) {
			self::count( 'no_terms' );
			return 'no_terms';
		}

		$values = Form_Request_Access::read_fields( $fields );
		if ( ! is_email( $values['email'] ) ) {
			return 'no_email';
		}

		if ( 0 === $attempt ) {
			if ( self::over( 'dedupe', self::hmac( 'dedupe', strtolower( $values['email'] ) ) ) ) {
				self::count( 'deduped' );
				return 'deduped';
			}
			if ( self::over( 'global', 'site' ) ) {
				self::count( 'global_budget' );
				self::alert_budget_spent();
				return 'global_budget';
			}
		}

		$form_post_id = (int) ( $row['form_id'] ?? 0 );
		/**
		 * Capture an address as a contact. User Accounts handles it.
		 *
		 * @param string|\WP_Error|null $result  Null until a handler runs.
		 * @param string                $email   The sender's address.
		 * @param array                 $context Capture context (see User Accounts' Capture_Context).
		 */
		$result = apply_filters(
			self::FILTER,
			null,
			$values['email'],
			array(
				'created_via'  => 'contact',
				'site_id'      => get_current_blog_id(),
				'form_id'      => (string) ( $row['form_name'] ?? '' ),
				'form_post_id' => $form_post_id > 0 ? $form_post_id : (int) ( $row['source_post_id'] ?? 0 ),
				'url'          => (string) ( $row['source_url'] ?? '' ),
				'ip'           => (string) ( $row['ip'] ?? '' ),
				'user_agent'   => (string) ( $row['user_agent'] ?? '' ),
				'first_name'   => $values['first_name'],
				'last_name'    => $values['last_name'],
				'actor'        => 'user',
			) + $terms
		);

		if ( is_string( $result ) && '' !== $result ) {
			return 'captured';
		}
		if ( ! is_wp_error( $result ) ) {
			self::log( sprintf( 'Contact capture for response %d: nothing handled %s.', $row_id, self::FILTER ) );
			return 'unhandled';
		}

		$code = $result->get_error_code();
		if ( 'prc_profiles_write_conflict' === $code ) {
			self::count( 'write_conflict' );
			return 'write_conflict';
		}
		if ( self::is_outage( $result ) && $attempt < self::MAX_RETRIES && function_exists( 'as_schedule_single_action' ) ) {
			as_schedule_single_action( time() + self::RETRY_BASE_DELAY * ( 2 ** $attempt ), self::HOOK, array( $row_id, $attempt + 1 ), self::GROUP, true );
			self::log( sprintf( 'Contact capture for response %d try %d failed: %s. Retrying.', $row_id, $attempt + 1, $code ) );
			return $result;
		}
		self::log( sprintf( 'Contact capture for response %d try %d failed: %s. Stopped.', $row_id, $attempt + 1, $code ) );
		return $result;
	}

	/**
	 * Whether an error comes from a profiles service that is down: Firestore 5xx or unreachable, or a Firebase Auth connection failure or 5xx.
	 *
	 * @param \WP_Error $error The capture error.
	 * @return bool
	 */
	public static function is_outage( \WP_Error $error ): bool {
		$code = $error->get_error_code();
		if ( in_array( $code, self::OUTAGE_CODES, true ) ) {
			return true;
		}
		if ( str_starts_with( $code, 'firestore_' ) ) {
			$data = $error->get_error_data();
			return is_array( $data ) && (int) ( $data['http_status'] ?? 0 ) >= 500;
		}
		if ( 'prc_profiles_auth' === $code && 1 === preg_match( '/\(([^()]*)\)\.?$/', $error->get_error_message(), $cause ) ) {
			return 1 === preg_match( '/^HTTP 5\d\d$|(?:ApiConnectionFailed|ConnectException|ServerException)$/', $cause[1] );
		}
		return false;
	}

	/**
	 * The capture limits, filterable.
	 *
	 * @return array<string, array{limit: int, window: int}>
	 */
	public static function limits(): array {
		/**
		 * Filter the contact capture limits: per IP when queuing, per address (dedupe) and site-wide in the job.
		 *
		 * @param array{ip: array{limit: int, window: int}, dedupe: array{limit: int, window: int}, global: array{limit: int, window: int}} $limits
		 */
		$limits = apply_filters(
			self::LIMITS_FILTER,
			array(
				'ip'     => array(
					'limit'  => 5,
					'window' => HOUR_IN_SECONDS,
				),
				'dedupe' => array(
					'limit'  => 1,
					'window' => 6 * HOUR_IN_SECONDS,
				),
				'global' => array(
					'limit'  => 300,
					'window' => HOUR_IN_SECONDS,
				),
			)
		);
		return is_array( $limits ) ? $limits : array();
	}

	/**
	 * Today's counts of skipped captures and write conflicts, from the object cache.
	 *
	 * @return array<string, int>
	 */
	public static function counts(): array {
		$counts = array();
		foreach ( self::COUNTERS as $counter ) {
			$counts[ $counter ] = (int) wp_cache_get( self::counter_key( $counter ), self::CACHE_GROUP );
		}
		return $counts;
	}

	/**
	 * Count one skipped capture or write conflict for today.
	 *
	 * @param string $counter One of self::COUNTERS.
	 * @return void
	 */
	private static function count( string $counter ): void {
		$key = self::counter_key( $counter );
		wp_cache_add( $key, 0, self::CACHE_GROUP, 2 * DAY_IN_SECONDS );
		wp_cache_incr( $key, 1, self::CACHE_GROUP );
	}

	/**
	 * Cache key of today's counter.
	 *
	 * @param string $counter Counter name.
	 * @return string
	 */
	private static function counter_key( string $counter ): string {
		return 'count_' . $counter . '_' . gmdate( 'Ymd' );
	}

	/**
	 * Hit one capture limit. Returns false when the limit or the rate limiter is missing.
	 *
	 * @param string $name One of ip, dedupe, global.
	 * @param string $key  Bucket key, never an address or an IP.
	 * @return bool Whether this hit is over the limit.
	 */
	private static function over( string $name, string $key ): bool {
		$limit = self::limits()[ $name ] ?? null;
		if ( ! function_exists( '\\PRC\\Platform\\rate_limit_hit' ) || ! isset( $limit['limit'], $limit['window'] ) ) {
			return false;
		}
		return \PRC\Platform\rate_limit_hit( $name . '_' . $key, (int) $limit['limit'], (int) $limit['window'], self::CACHE_GROUP );
	}

	/**
	 * HMAC of an address or an IP, so no bucket key holds one.
	 *
	 * @param string $kind  Bucket kind.
	 * @param string $value Address or IP.
	 * @return string
	 */
	private static function hmac( string $kind, #[\SensitiveParameter] string $value ): string {
		return hash_hmac( 'sha256', $kind . '|' . $value, wp_salt( 'auth' ) );
	}

	/**
	 * When the global budget is spent, log one line and alert Sentry, at most once an hour.
	 *
	 * @return void
	 */
	private static function alert_budget_spent(): void {
		if ( ! wp_cache_add( 'global_budget_alerted', 1, self::CACHE_GROUP, HOUR_IN_SECONDS ) ) {
			return;
		}
		$message = 'The contact capture budget for this site is spent. Captures are skipped until the window ends.';
		self::log( $message );
		if ( function_exists( 'wp_sentry_safe' ) ) {
			wp_sentry_safe(
				static function ( $hub ) use ( $message ) {
					$hub->captureMessage( '[prc-block-forms] ' . $message, \Sentry\Severity::warning() );
				}
			);
		}
	}

	/**
	 * One log line. Callers pass codes and row IDs only, never an address.
	 *
	 * @param string $message Message.
	 * @return void
	 */
	private static function log( string $message ): void {
		error_log( '[prc-block-forms] ' . $message ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- VIP routes this to the log stream.
	}

	/**
	 * Whether the form leaves capture on. A synced form is read from its form post. An inline form needs the signature made at render.
	 *
	 * @param array  $form_data Decoded request body.
	 * @param string $target    The resolved recipient.
	 * @return bool
	 */
	private static function form_allows_capture( array $form_data, string $target ): bool {
		$form_post_id = absint( $form_data['formPostId'] ?? 0 );
		if ( $form_post_id > 0 ) {
			$post  = get_post( $form_post_id );
			$forms = $post instanceof \WP_Post ? self::send_to_email_forms( parse_blocks( (string) $post->post_content ) ) : array();
			return isset( $forms[0] ) && self::form_can_capture( $forms[0] );
		}
		$config = is_array( $form_data['actionConfig'] ?? null ) ? $form_data['actionConfig'] : array();
		$sig    = $config['captureContactSig'] ?? '';
		return is_string( $sig ) && '' !== $sig && hash_equals( self::sign_capture( $target ), $sig );
	}
}
