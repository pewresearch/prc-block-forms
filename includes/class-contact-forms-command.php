<?php
/**
 * WP-CLI inventory of contact forms.
 *
 * @package PRC\Platform\Block_Forms
 */

namespace PRC\Platform\Block_Forms;

/**
 * `wp prc block-forms contact-forms`: every published sendToEmail form and
 * whether it can capture its sender. Editors fix the "no" rows before the
 * user-accounts/contact-capture flag goes on.
 */
class Contact_Forms_Command {
	private const BATCH = 100;

	/**
	 * Register the command.
	 */
	public function __construct() {
		if ( defined( 'WP_CLI' ) && WP_CLI && class_exists( '\\WP_CLI' ) ) {
			\WP_CLI::add_command( 'prc block-forms contact-forms', array( $this, 'contact_forms' ) );
		}
	}

	/**
	 * List each published sendToEmail form: whether its first email field is the sender, whether it has the terms box, and whether captureContact is on.
	 *
	 * A form captures only with all three. Read the sender field name to judge whether the first email field is the sender's own address.
	 *
	 * ## OPTIONS
	 *
	 * [--format=<format>]
	 * : Output format.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - csv
	 *   - json
	 *   - yaml
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp prc block-forms contact-forms --url=https://www.pewresearch.org/pewresearch-org/
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Associative arguments.
	 * @return void
	 */
	public function contact_forms( $args, $assoc_args ): void {
		$rows = self::rows();
		\WP_CLI\Utils\format_items(
			$assoc_args['format'] ?? 'table',
			$rows,
			array( 'post_id', 'post_type', 'title', 'form_name', 'sender_field', 'terms_box', 'capture_contact' )
		);
		if ( 'table' === ( $assoc_args['format'] ?? 'table' ) ) {
			$counts = Form_Contact_Capture::counts();
			\WP_CLI::log( sprintf( '%d forms. Capture skips today: %s.', count( $rows ), implode( ', ', array_map( static fn( $name, $count ) => "{$name} {$count}", array_keys( $counts ), $counts ) ) ) );
		}
	}

	/**
	 * One row per sendToEmail form in published posts of any type.
	 *
	 * @return array<int, array<string, string|int>>
	 */
	public static function rows(): array {
		global $wpdb;

		$rows    = array();
		$last_id = 0;
		$like    = '%' . $wpdb->esc_like( '"action":"sendToEmail"' ) . '%';
		do {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a one-off operator report, batched by ID.
			$results = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT ID, post_type, post_title, post_content FROM {$wpdb->posts} WHERE ID > %d AND post_status = 'publish' AND post_content LIKE %s ORDER BY ID ASC LIMIT %d",
					$last_id,
					$like,
					self::BATCH
				)
			);
			$posts   = is_array( $results ) ? $results : array();
			$fetched = count( $posts );
			foreach ( $posts as $post ) {
				$last_id = (int) $post->ID;
				foreach ( Form_Contact_Capture::send_to_email_forms( parse_blocks( (string) $post->post_content ) ) as $form ) {
					$rows[] = self::row( $post, $form );
				}
			}
			if ( function_exists( 'vip_inmemory_cleanup' ) ) {
				vip_inmemory_cleanup();
			}
		} while ( self::BATCH === $fetched );

		return $rows;
	}

	/**
	 * One inventory row.
	 *
	 * @param object $post A posts row.
	 * @param array  $form A parsed prc-block/form block.
	 * @return array<string, string|int>
	 */
	private static function row( $post, array $form ): array {
		$attrs  = is_array( $form['attrs'] ?? null ) ? $form['attrs'] : array();
		$inner  = is_array( $form['innerBlocks'] ?? null ) ? $form['innerBlocks'] : array();
		$sender = self::first_email_field( $inner );
		return array(
			'post_id'         => (int) $post->ID,
			'post_type'       => (string) $post->post_type,
			'title'           => (string) $post->post_title,
			'form_name'       => (string) ( $attrs['formName'] ?? '' ),
			'sender_field'    => null === $sender ? 'no email field' : ( '' === $sender ? 'yes (unnamed)' : "yes ({$sender})" ),
			'terms_box'       => Form_Contact_Capture::has_terms_box( $inner ) ? 'yes' : 'no',
			'capture_contact' => Form_Contact_Capture::capture_on( $attrs ) ? 'on' : 'off',
		);
	}

	/**
	 * The name of the first email input, the field the handler reads as the sender.
	 *
	 * @param array $blocks Inner blocks of a form.
	 * @return string|null The input name, '' when it has none, or null when the form has no email input.
	 */
	private static function first_email_field( array $blocks ): ?string {
		foreach ( $blocks as $block ) {
			if ( ! is_array( $block ) ) {
				continue;
			}
			if ( 'prc-block/form-input-text' === ( $block['blockName'] ?? '' ) && 1 === preg_match( '/<input\b[^>]*\btype="email"/i', (string) ( $block['innerHTML'] ?? '' ) ) ) {
				return (string) ( $block['attrs']['metadata']['name'] ?? '' );
			}
			$nested = self::first_email_field( is_array( $block['innerBlocks'] ?? null ) ? $block['innerBlocks'] : array() );
			if ( null !== $nested ) {
				return $nested;
			}
		}
		return null;
	}
}
