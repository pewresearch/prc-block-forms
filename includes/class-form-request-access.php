<?php
/**
 * Request Access form action.
 *
 * @package PRC\Platform\Block_Forms
 */

namespace PRC\Platform\Block_Forms;

use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

/**
 * `requestAccess`: a public form that asks to join an access group.
 *
 * The form keeps the usual public envelope: per-IP and per-email limits and
 * Turnstile. The group comes from the block's actionConfig, signed when the
 * page renders, so a visitor cannot pick another group. Block Forms does not
 * depend on User Accounts; it passes the request to the
 * `prc_platform_request_access` filter, which User Accounts handles by
 * capturing the email and writing a pending request.
 *
 * The response is the same whether the address was known, already a member,
 * or denied before, so the form says nothing about who has access.
 */
class Form_Request_Access {
	public const ACTION = 'requestAccess';

	public const ROUTE = 'form/request-access';

	public const FILTER = 'prc_platform_request_access';

	public const EDITOR_SCRIPT_HANDLE = 'prc-block-form-editor-script';

	public const THROTTLE_CACHE_GROUP = 'prc_block_form_request_access_throttle';

	public const THROTTLE_IP_LIMIT = 10;

	public const THROTTLE_IP_WINDOW = 10 * MINUTE_IN_SECONDS;

	public const THROTTLE_EMAIL_LIMIT = 3;

	public const THROTTLE_EMAIL_WINDOW = HOUR_IN_SECONDS;

	private const GROUP_ID_PATTERN = '/^[a-z0-9]{6}$/';

	/**
	 * Constructor.
	 *
	 * @param \PRC\Platform\Block_Forms\Loader|null $loader The loader.
	 */
	public function __construct( $loader = null ) {
		if ( null !== $loader ) {
			$loader->add_action( 'rest_api_init', $this, 'register_rest_endpoints' );
			$loader->add_filter( 'prc_block_form_action_config', $this, 'sign_action_config', 10, 2 );
			$loader->add_action( 'enqueue_block_editor_assets', $this, 'print_editor_flag' );
		}
	}

	/**
	 * Register the route.
	 *
	 * @hook rest_api_init
	 * @return void
	 */
	public function register_rest_endpoints(): void {
		register_rest_route(
			'prc-api/v3',
			self::ROUTE,
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'handle_submission' ),
				'permission_callback' => '__return_true',
			)
		);
	}

	/**
	 * Whether something handles access requests on this site.
	 *
	 * @return bool
	 */
	public static function is_available(): bool {
		return has_filter( self::FILTER );
	}

	/**
	 * Tell the Form block's editor script whether to offer Request Access.
	 *
	 * The script registers its actions as soon as it loads, so the flag must be
	 * attached to that script and print before it. Another plugin's inline data
	 * can print after the Form script and arrive too late.
	 *
	 * @hook enqueue_block_editor_assets
	 * @return void
	 */
	public function print_editor_flag(): void {
		if ( ! self::is_available() ) {
			return;
		}
		wp_add_inline_script(
			self::EDITOR_SCRIPT_HANDLE,
			'window.prcBlockFormsRequestAccess = true;',
			'before'
		);
	}

	/**
	 * Sign the authored group ID so the submit handler can trust it.
	 *
	 * @hook prc_block_form_action_config
	 * @param array  $action_config Action config.
	 * @param string $form_action   Form action name.
	 * @return array
	 */
	public function sign_action_config( $action_config, $form_action ) {
		if ( self::ACTION !== $form_action || ! is_array( $action_config ) ) {
			return $action_config;
		}
		$group_id = (string) ( $action_config['groupId'] ?? '' );
		unset( $action_config['groupIdSig'] );
		if ( 1 === preg_match( self::GROUP_ID_PATTERN, $group_id ) ) {
			$action_config['groupIdSig'] = self::sign_group_id( $group_id );
		}
		return $action_config;
	}

	/**
	 * HMAC of a group ID.
	 *
	 * @param string $group_id Access group ID.
	 * @return string
	 */
	public static function sign_group_id( string $group_id ): string {
		return hash_hmac( 'sha256', 'request-access|' . $group_id, wp_salt( 'auth' ) );
	}

	/**
	 * REST callback.
	 *
	 * @param WP_REST_Request $request REST request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function handle_submission( WP_REST_Request $request ) {
		$form_data = json_decode( $request->get_body(), true );
		return self::process( is_array( $form_data ) ? $form_data : array() );
	}

	/**
	 * Validate, check limits and captcha, then hand the request to User Accounts.
	 *
	 * @param array $form_data Decoded body: `formName`, `formId`, `formPostId`, `actionConfig`, `formFields`.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function process( array $form_data ) {
		$form_fields = $form_data['formFields'] ?? array();
		if ( ! is_array( $form_fields ) || empty( $form_fields ) ) {
			return new WP_Error( 'empty_form_fields', 'No form fields provided.', array( 'status' => 400 ) );
		}

		$config   = is_array( $form_data['actionConfig'] ?? null ) ? $form_data['actionConfig'] : array();
		$group_id = (string) ( $config['groupId'] ?? '' );
		$sig      = (string) ( $config['groupIdSig'] ?? '' );
		if ( 1 !== preg_match( self::GROUP_ID_PATTERN, $group_id ) || ! hash_equals( self::sign_group_id( $group_id ), $sig ) ) {
			return new WP_Error( 'invalid_access_group', 'This form is not set up for an access group.', array( 'status' => 400 ) );
		}

		$values = self::read_fields( $form_fields );
		if ( ! is_email( $values['email'] ) ) {
			return new WP_Error( 'invalid_email', 'Enter a valid email address.', array( 'status' => 400 ) );
		}

		$throttled = self::enforce_throttle( $values['email'] );
		if ( is_wp_error( $throttled ) ) {
			return $throttled;
		}

		if ( function_exists( '\\PRC\\Platform\\verify_captcha' ) ) {
			$token = function_exists( '\\PRC\\Platform\\find_captcha_token_in_form_fields' )
				? \PRC\Platform\find_captcha_token_in_form_fields( $form_fields )
				: '';
			$ip    = self::client_ip();
			if ( ! \PRC\Platform\verify_captcha( $token, '' !== $ip ? $ip : null ) ) {
				return new WP_Error( 'captcha_failed', 'Captcha verification failed.', array( 'status' => 403 ) );
			}
		}

		$referer = wp_get_referer();
		// phpcs:ignore WordPressVIPMinimum.Variables.RestrictedVariables.cache_constraints___SERVER__HTTP_USER_AGENT__ -- read in a REST POST, which the page cache never serves.
		$user_agent = isset( $_SERVER['HTTP_USER_AGENT'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ) : '';

		/**
		 * Record a request to join an access group.
		 *
		 * @param true|WP_Error $result   WP_Error until a handler runs.
		 * @param string        $email    Address as typed.
		 * @param string        $group_id Access group ID, from the signed form config.
		 * @param array         $context  Capture context (see User Accounts' Capture_Context).
		 */
		$result = apply_filters(
			self::FILTER,
			new WP_Error( 'access_requests_unavailable', 'Access requests are not available on this site.', array( 'status' => 503 ) ),
			$values['email'],
			$group_id,
			array(
				'created_via'  => 'access-request',
				'site_id'      => get_current_blog_id(),
				'form_id'      => sanitize_text_field( (string) ( $form_data['formId'] ?? '' ) ),
				'form_post_id' => absint( $form_data['formPostId'] ?? 0 ),
				'url'          => $referer ? esc_url_raw( $referer ) : '',
				'ip'           => self::client_ip(),
				'user_agent'   => $user_agent,
				'first_name'   => $values['first_name'],
				'last_name'    => $values['last_name'],
			)
		);

		if ( is_wp_error( $result ) ) {
			do_action( 'qm/warning', 'requestAccess failed: ' . $result->get_error_code() );
			$status = (int) ( $result->get_error_data()['status'] ?? 500 );
			return new WP_Error( 'form_submission_failed', 'Your request could not be sent. Please try again later.', array( 'status' => $status >= 500 ? $status : 500 ) );
		}

		return new WP_REST_Response(
			array(
				'status'  => 'success',
				'message' => __( 'Thanks. We will email you when your request is approved.', 'prc-block-forms' ),
			),
			200
		);
	}

	/**
	 * Email and name from the submitted fields.
	 *
	 * The email is the first `email` field. Names come from fields named
	 * `firstName`/`first_name`/`first` and `lastName`/`last_name`/`last`, or
	 * from one `name` field split at the first space.
	 *
	 * @param array $form_fields Submitted fields.
	 * @return array{email: string, first_name: string, last_name: string}
	 */
	public static function read_fields( array $form_fields ): array {
		$values = array(
			'email'      => '',
			'first_name' => '',
			'last_name'  => '',
		);
		$full   = '';
		foreach ( $form_fields as $field ) {
			if ( ! is_array( $field ) || ! is_scalar( $field['value'] ?? null ) ) {
				continue;
			}
			$value = trim( sanitize_text_field( (string) $field['value'] ) );
			$name  = strtolower( str_replace( array( '_', '-', ' ' ), '', (string) ( $field['name'] ?? '' ) ) );
			if ( 'email' === ( $field['type'] ?? '' ) && '' === $values['email'] ) {
				$values['email'] = sanitize_email( $value );
			} elseif ( in_array( $name, array( 'firstname', 'first', 'givenname' ), true ) ) {
				$values['first_name'] = $value;
			} elseif ( in_array( $name, array( 'lastname', 'last', 'familyname', 'surname' ), true ) ) {
				$values['last_name'] = $value;
			} elseif ( in_array( $name, array( 'name', 'fullname' ), true ) ) {
				$full = $value;
			}
		}
		if ( '' === $values['first_name'] && '' === $values['last_name'] && '' !== $full ) {
			$parts                = preg_split( '/\s+/', $full, 2 );
			$values['first_name'] = $parts[0];
			$values['last_name']  = $parts[1] ?? '';
		}
		return $values;
	}

	/**
	 * Per-IP and per-email limits.
	 *
	 * @param string $email Submitted email.
	 * @return true|WP_Error
	 */
	private static function enforce_throttle( string $email ) {
		if ( ! function_exists( '\\PRC\\Platform\\rate_limit_hit' ) ) {
			return true;
		}

		/**
		 * Filter the throttle limits for the requestAccess form action.
		 *
		 * @param array{ip:array{limit:int,window:int},email:array{limit:int,window:int}} $limits
		 */
		$limits = apply_filters(
			'prc_block_form_request_access_throttle',
			array(
				'ip'    => array(
					'limit'  => self::THROTTLE_IP_LIMIT,
					'window' => self::THROTTLE_IP_WINDOW,
				),
				'email' => array(
					'limit'  => self::THROTTLE_EMAIL_LIMIT,
					'window' => self::THROTTLE_EMAIL_WINDOW,
				),
			)
		);

		$ip = self::client_ip();
		if ( '' !== $ip && isset( $limits['ip']['limit'], $limits['ip']['window'] )
			&& \PRC\Platform\rate_limit_hit( 'ip_' . md5( $ip ), (int) $limits['ip']['limit'], (int) $limits['ip']['window'], self::THROTTLE_CACHE_GROUP ) ) {
			return new WP_Error( 'rate_limited', 'Too many requests. Please try again later.', array( 'status' => 429 ) );
		}
		if ( isset( $limits['email']['limit'], $limits['email']['window'] )
			&& \PRC\Platform\rate_limit_hit( 'email_' . md5( strtolower( $email ) ), (int) $limits['email']['limit'], (int) $limits['email']['window'], self::THROTTLE_CACHE_GROUP ) ) {
			return new WP_Error( 'rate_limited', 'This address has reached its request limit. Please try again later.', array( 'status' => 429 ) );
		}
		return true;
	}

	/**
	 * Visitor IP, or ''.
	 *
	 * @return string
	 */
	private static function client_ip(): string {
		return function_exists( '\\PRC\\Platform\\get_client_ip' ) ? (string) \PRC\Platform\get_client_ip() : '';
	}
}
