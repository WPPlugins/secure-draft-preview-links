<?php
/**
 * Token generation, validation, and expiry helpers.
 *
 * @package SecureDraftPreviewLinks
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class PPPE_Preview_Token
 *
 * All token logic lives here: creation, storage, validation, expiry, and URL building.
 */
class PPPE_Preview_Token {

	/**
	 * Register post meta fields.
	 *
	 * The token itself is intentionally kept out of the REST API to prevent
	 * information disclosure — any authenticated user with read access to a
	 * post could otherwise retrieve the token via /wp-json/wp/v2/posts/<id>.
	 * Non-sensitive expiry metadata is exposed for the block editor.
	 */
	public static function register_meta(): void {
		// Token: never exposed via REST — read/write only through our own endpoints.
		register_post_meta( '', PPPE_TOKEN_META, array(
			'single'            => true,
			'show_in_rest'      => false,
			'type'              => 'string',
			'description'       => 'Public preview token.',
			'default'           => '',
			'auth_callback'     => static fn() => current_user_can( 'edit_posts' ),
		) );

		$shared = array(
			'single'       => true,
			'show_in_rest' => true,
		);

		register_post_meta( '', PPPE_EXPIRY_TYPE_META, array_merge( $shared, array(
			'type'        => 'string',
			'description' => 'Expiry type: forever, hours, days, weeks, months, years.',
			'default'     => 'forever',
		) ) );

		register_post_meta( '', PPPE_EXPIRY_TS_META, array_merge( $shared, array(
			'type'        => 'integer',
			'description' => 'Unix timestamp when the preview expires (0 = never).',
			'default'     => 0,
		) ) );

		register_post_meta( '', PPPE_CREATED_META, array_merge( $shared, array(
			'type'        => 'integer',
			'description' => 'Unix timestamp when the preview token was created.',
			'default'     => 0,
		) ) );
	}

	/**
	 * Generate a cryptographically secure token.
	 *
	 * Returns a 64-character hex string suitable for use as a preview token.
	 * The caller is responsible for persisting the token via update_post_meta().
	 *
	 * @return string 64-character hex token.
	 */
	public static function generate(): string {
		return bin2hex( random_bytes( 32 ) );
	}

	/**
	 * Retrieve the stored token for a post.
	 *
	 * @param int $post_id Post ID.
	 * @return string Token, or empty string if none.
	 */
	public static function get( int $post_id ): string {
		return (string) get_post_meta( $post_id, PPPE_TOKEN_META, true );
	}

	/**
	 * Validate a token against the stored value using a timing-safe comparison.
	 *
	 * @param int    $post_id Post ID.
	 * @param string $token   Token to validate.
	 * @return bool
	 */
	public static function validate( int $post_id, string $token ): bool {
		$stored = self::get( $post_id );
		if ( '' === $stored || '' === $token ) {
			return false;
		}
		return hash_equals( $stored, $token );
	}

	/**
	 * Check whether the preview link for a post has expired.
	 *
	 * @param int $post_id Post ID.
	 * @return bool True if expired or token is missing.
	 */
	public static function is_expired( int $post_id ): bool {
		if ( '' === self::get( $post_id ) ) {
			return true;
		}

		$expiry = (int) get_post_meta( $post_id, PPPE_EXPIRY_TS_META, true );

		// 0 means "forever".
		if ( 0 === $expiry ) {
			return false;
		}

		return time() > $expiry;
	}

	/**
	 * Calculate a Unix expiry timestamp from a type + value pair.
	 *
	 * Values are clamped to reasonable upper bounds to prevent tokens from
	 * being set to effectively never expire via an oversized custom duration.
	 *
	 * @param string $type  One of: forever, hours, days, weeks, months, years.
	 * @param int    $value Numeric amount (ignored for "forever").
	 * @return int Unix timestamp, or 0 for forever.
	 */
	public static function calculate_expiry( string $type, int $value = 0 ): int {
		if ( 'forever' === $type ) {
			return 0;
		}

		$value = max( 1, $value );

		// Clamp to sensible maximums so no token can be set to an absurdly
		// distant future date through a large custom value.
		$value = match ( $type ) {
			'hours'  => min( $value, 8760 ),   // max 1 year in hours
			'days'   => min( $value, 365 ),
			'weeks'  => min( $value, 52 ),
			'months' => min( $value, 12 ),
			'years'  => min( $value, 1 ),
			default  => $value,
		};

		return match ( $type ) {
			'hours'  => time() + ( $value * HOUR_IN_SECONDS ),
			'days'   => time() + ( $value * DAY_IN_SECONDS ),
			'weeks'  => time() + ( $value * WEEK_IN_SECONDS ),
			'months' => time() + ( $value * 30 * DAY_IN_SECONDS ),
			'years'  => time() + ( $value * 365 * DAY_IN_SECONDS ),
			default  => time() + DAY_IN_SECONDS,
		};
	}

	/**
	 * Build the public preview URL for a post and token.
	 *
	 * Uses WordPress's native preview query vars so themes render the post
	 * through the standard template hierarchy.
	 *
	 * @param int    $post_id Post ID.
	 * @param string $token   Preview token.
	 * @return string Full URL.
	 */
	public static function build_url( int $post_id, string $token ): string {
		$post = get_post( $post_id );
		if ( ! $post ) {
			return '';
		}

		if ( 'page' === $post->post_type ) {
			$args = array( 'page_id' => $post_id );
		} elseif ( 'post' === $post->post_type ) {
			$args = array( 'p' => $post_id );
		} else {
			$args = array( 'p' => $post_id, 'post_type' => $post->post_type );
		}

		$args['preview'] = 'true';
		$args['_pppe']   = $token;

		return add_query_arg( $args, home_url( '/' ) );
	}

	/**
	 * Return an exact expiry label showing days, hours, and minutes remaining.
	 *
	 * @param int $expiry Unix timestamp, or 0 for forever.
	 * @return string
	 */
	public static function expiry_label( int $expiry ): string {
		if ( 0 === $expiry ) {
			return __( 'Never expires', 'secure-draft-preview-links' );
		}

		$diff = $expiry - time();

		if ( $diff <= 0 ) {
			return __( 'Expired', 'secure-draft-preview-links' );
		}

		$days    = intdiv( $diff, DAY_IN_SECONDS );
		$diff   -= $days * DAY_IN_SECONDS;
		$hours   = intdiv( $diff, HOUR_IN_SECONDS );
		$diff   -= $hours * HOUR_IN_SECONDS;
		$minutes = intdiv( $diff, MINUTE_IN_SECONDS );

		$parts = array();
		if ( $days > 0 ) {
			/* translators: %d: number of days */
			$parts[] = sprintf( _n( '%d day', '%d days', $days, 'secure-draft-preview-links' ), $days );
		}
		if ( $hours > 0 ) {
			/* translators: %d: number of hours */
			$parts[] = sprintf( _n( '%d hour', '%d hours', $hours, 'secure-draft-preview-links' ), $hours );
		}
		if ( $minutes > 0 || empty( $parts ) ) {
			/* translators: %d: number of minutes */
			$parts[] = sprintf( _n( '%d minute', '%d minutes', $minutes, 'secure-draft-preview-links' ), $minutes );
		}

		return sprintf(
			/* translators: %s: exact time remaining, e.g. "1 day 4 hours 30 minutes" */
			__( 'Expires in %s', 'secure-draft-preview-links' ),
			implode( ' ', $parts )
		);
	}
}
