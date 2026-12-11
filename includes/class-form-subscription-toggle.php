<?php
/**
 * Subscribe toggle for newsletter signup forms.
 *
 * @package PRC\Platform\Block_Forms
 */

namespace PRC\Platform\Block_Forms;

use Closure;
use PRC\Platform\User_Accounts\Subscriptions\Subscription_Catalog;
use PRC\Platform\User_Accounts\Subscriptions\Subscriptions;

/**
 * A Newsletter Signup form that names an audience and a saved segment can
 * match one Subscription Center row. When it does, the form carries that
 * row's term ID and name in `actionConfig`, and renders a switch.
 *
 * The page is cached for every visitor, so the page cannot know who is
 * signed in. The view script shows the switch only to a signed-in reader.
 * It hides the email field and the submit button, reads the reader's status
 * from the Subscription Center route, and changes it through the same route.
 * A signed-out visitor sees the form as before.
 *
 * The term ID is never taken from the author or the visitor. The filter
 * removes any value in `actionConfig` and sets one only from a catalog row.
 */
class Form_Subscription_Toggle {
	public const ACTION = 'subscribe';

	public const NAMESPACE = 'prc-block/form-subscription-toggle';

	/**
	 * Returns the catalog rows: fn(): list<array>, or null when the Subscription Center is off.
	 *
	 * @var Closure
	 */
	private Closure $rows;

	/**
	 * Constructor.
	 *
	 * @param \PRC\Platform\Block_Forms\Loader|null $loader Loader. Null registers no hooks.
	 * @param Closure|null                          $rows   Defaults to the User Accounts catalog while its flag is on.
	 */
	public function __construct( $loader = null, ?Closure $rows = null ) {
		$this->rows = $rows ?? static fn(): ?array => self::catalog_rows();
		if ( null !== $loader ) {
			$loader->add_filter( 'prc_block_form_action_config', $this, 'add_subscription_row', 10, 2 );
		}
	}

	/**
	 * Set `subscriptionTermId` and `subscriptionName` when a catalog row matches the form's audience and segment.
	 *
	 * @hook prc_block_form_action_config
	 * @param array  $action_config Action config.
	 * @param string $form_action   Form action name.
	 * @return array
	 */
	public function add_subscription_row( $action_config, $form_action ) {
		if ( ! is_array( $action_config ) ) {
			return $action_config;
		}
		unset( $action_config['subscriptionTermId'], $action_config['subscriptionName'] );
		if ( self::ACTION !== $form_action ) {
			return $action_config;
		}

		$audience_id = trim( (string) ( $action_config['audienceId'] ?? '' ) );
		$segment_id  = trim( (string) ( $action_config['segmentId'] ?? '' ) );
		if ( '' === $audience_id || '' === $segment_id ) {
			return $action_config;
		}

		$rows = ( $this->rows )();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			if ( $audience_id === (string) $row['audienceId'] && $segment_id === (string) $row['segmentId'] ) {
				$action_config['subscriptionTermId'] = (int) $row['termId'];
				$action_config['subscriptionName']   = html_entity_decode( (string) $row['name'], ENT_QUOTES | ENT_HTML5, 'UTF-8' );
				break;
			}
		}
		return $action_config;
	}

	/**
	 * The switch markup. The view script shows it to a signed-in reader.
	 *
	 * @param array $action_config Action config with `subscriptionName`.
	 * @return string
	 */
	public static function markup( array $action_config ): string {
		$label_id = wp_unique_id( 'prc-block-form-subscription-label-' );
		$name     = (string) ( $action_config['subscriptionName'] ?? '' );
		$context  = wp_json_encode(
			array(
				'busy'    => false,
				'message' => '',
			)
		);

		return sprintf(
			'<div class="wp-block-prc-block-form-subscription-toggle" hidden data-wp-interactive="%3$s" data-wp-context="%4$s" data-wp-bind--hidden="!state.isReaderSignedIn" data-wp-class--is-busy="context.busy"><span class="wp-block-prc-block-form-subscription-toggle__label" id="%1$s">%2$s</span><button type="button" role="switch" class="wp-block-prc-block-form-subscription-toggle__switch" aria-checked="false" aria-labelledby="%1$s" aria-disabled="true" data-wp-bind--aria-checked="state.isOn" data-wp-bind--aria-disabled="state.isLocked" data-wp-on--click="actions.toggle"><span class="wp-block-prc-block-form-subscription-toggle__thumb" aria-hidden="true"></span></button><span class="wp-block-prc-block-form-subscription-toggle__status" role="status" aria-live="polite" data-wp-text="state.statusText"></span><p class="wp-block-prc-block-form-subscription-toggle__message" role="status" aria-live="polite" data-wp-text="context.message"></p></div>',
			esc_attr( $label_id ),
			esc_html( $name ),
			esc_attr( self::NAMESPACE ),
			esc_attr( (string) $context )
		);
	}

	/**
	 * The Subscription Center rows, or null while its flag is off.
	 *
	 * @return array|null
	 */
	private static function catalog_rows(): ?array {
		if ( ! class_exists( Subscriptions::class ) || ! class_exists( Subscription_Catalog::class ) || ! Subscriptions::is_enabled() ) {
			return null;
		}
		return ( new Subscription_Catalog() )->lists();
	}
}
