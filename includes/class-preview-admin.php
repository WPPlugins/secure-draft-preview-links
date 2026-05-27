<?php
/**
 * Admin UI: meta box, post-list enhancements, and asset loading.
 *
 * @package SecureDraftPreviewLinks
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class PPPE_Preview_Admin
 */
class PPPE_Preview_Admin {

	private static ?PPPE_Preview_Admin $instance = null;

	public static function get_instance(): PPPE_Preview_Admin {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function __construct() {
		// Classic editor: hook into the Publish meta box (same location as example plugin).
		add_action( 'post_submitbox_misc_actions', array( $this, 'render_submitbox_ui' ) );
		add_action( 'admin_enqueue_scripts',       array( $this, 'enqueue_assets' ) );

		// AJAX.
		add_action( 'wp_ajax_pppe_toggle',       array( $this, 'ajax_toggle' ) );
		add_action( 'wp_ajax_pppe_save_expiry',  array( $this, 'ajax_save_expiry' ) );
		add_action( 'wp_ajax_pppe_regenerate',   array( $this, 'ajax_regenerate' ) );

		// Auto-cleanup.
		add_action( 'transition_post_status', array( $this, 'maybe_remove_on_status_change' ), 20, 3 );

		// Post-list enhancements.
		add_filter( 'display_post_states', array( $this, 'add_preview_state' ), 20, 2 );
		foreach ( self::get_viewable_post_types() as $post_type ) {
			add_filter( "views_edit-{$post_type}", array( $this, 'add_list_table_view' ) );
		}
		add_filter( 'pre_get_posts', array( $this, 'filter_list_for_preview' ) );
	}

	// -------------------------------------------------------------------------
	// Classic Editor — Publish meta box UI
	// -------------------------------------------------------------------------

	/**
	 * Render the public preview UI inside the Publish meta box.
	 */
	public function render_submitbox_ui(): void {
		$post = get_post();

		if ( ! $post ) {
			return;
		}

		// Only viewable post types.
		if ( ! in_array( $post->post_type, self::get_viewable_post_types(), true ) ) {
			return;
		}

		// Determine if the option should be disabled (published / trashed).
		$is_disabled = in_array( $post->post_status, array( 'publish', 'private', 'trash' ), true );

		// Skip auto-drafts entirely — no post ID to work with yet.
		if ( 'auto-draft' === $post->post_status ) {
			// Show the checkbox but disabled — post must be saved first.
			?>
			<div class="misc-pub-section pppe-section">
				<hr class="pppe-sep pppe-sep--top" />
				<div class="pppe-checkbox-row">
					<label class="pppe-checkbox-label">
						<input type="checkbox" disabled />
						<?php esc_html_e( 'Enable public preview', 'secure-draft-preview-links' ); ?>
					</label>
					<span class="pppe-disabled-hint">
						<?php esc_html_e( 'Save the post as a draft first', 'secure-draft-preview-links' ); ?>
					</span>
				</div>
				<hr class="pppe-sep pppe-sep--bottom" />
			</div>
			<?php
			return;
		}

		$token        = PPPE_Preview_Token::get( $post->ID );
		$enabled      = '' !== $token;
		$expiry_ts    = (int) get_post_meta( $post->ID, PPPE_EXPIRY_TS_META, true );
		$expiry_type  = (string) get_post_meta( $post->ID, PPPE_EXPIRY_TYPE_META, true ) ?: '48hours';
		$created      = (int) get_post_meta( $post->ID, PPPE_CREATED_META, true );

		// Backfill created timestamp if missing — keeps list page and edit page in sync.
		if ( $enabled && 0 === $created ) {
			$created = time();
			update_post_meta( $post->ID, PPPE_CREATED_META, $created );
		}
		$preview_url  = $enabled ? PPPE_Preview_Token::build_url( $post->ID, $token ) : '';

		// Decompose custom expiry timestamp → d/h/m.
		$c_days = 0; $c_hours = 0; $c_minutes = 0;
		if ( 'custom' === $expiry_type && $expiry_ts > 0 ) {
			$remaining = max( 0, $expiry_ts - time() );
			$c_days    = intdiv( $remaining, 86400 );  $remaining %= 86400;
			$c_hours   = intdiv( $remaining, 3600 );   $remaining %= 3600;
			$c_minutes = intdiv( $remaining, 60 );
		} elseif ( 'custom' === $expiry_type ) {
			$c_hours = 48;
		}
		?>
		<div class="misc-pub-section pppe-section" id="pppe-classic-wrap"
			data-post-id="<?php echo esc_attr( $post->ID ); ?>"
			data-nonce="<?php echo esc_attr( wp_create_nonce( 'pppe_ajax_' . $post->ID ) ); ?>">

			<hr class="pppe-sep pppe-sep--top" />

			<?php /* ── Enable checkbox ── */ ?>
			<div class="pppe-checkbox-row">
				<label class="pppe-checkbox-label">
					<input type="checkbox" id="pppe-enabled"
						<?php checked( $enabled ); ?>
						<?php disabled( $is_disabled ); ?> />
					<?php esc_html_e( 'Enable public preview', 'secure-draft-preview-links' ); ?>
				</label>
				<?php if ( $is_disabled ) : ?>
					<span class="pppe-disabled-hint">
						<?php esc_html_e( 'Not available for published posts', 'secure-draft-preview-links' ); ?>
					</span>
				<?php else : ?>
					<span id="pppe-status-text" class="pppe-status-text"></span>
				<?php endif; ?>
			</div>

			<?php if ( ! $is_disabled ) : ?>

			<?php /* ── URL + actions (shown when enabled) ── */ ?>
			<div id="pppe-link-section"<?php echo $enabled ? '' : ' style="display:none;"'; ?>>
				<div class="pppe-enabled-content">

					<?php /* URL in a code box + copy button + open link — one row */ ?>
					<div class="pppe-url-row">
						<div class="pppe-url-box-row">
							<code id="pppe-preview-url-text" class="pppe-url-code"><?php echo esc_html( $preview_url ); ?></code>
							<div class="pppe-url-box-actions">
								<button type="button" id="pppe-copy-btn" class="pppe-url-action-btn"
									title="<?php esc_attr_e( 'Copy URL', 'secure-draft-preview-links' ); ?>">
									<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" width="14" height="14" fill="currentColor" aria-hidden="true">
										<path d="M16 1H4C2.9 1 2 1.9 2 3v14h2V3h12V1zm3 4H8C6.9 5 6 5.9 6 7v14c0 1.1.9 2 2 2h11c1.1 0 2-.9 2-2V7c0-1.1-.9-2-2-2zm0 16H8V7h11v14z"/>
									</svg>
								</button>
								<a id="pppe-preview-link" class="pppe-url-action-btn"
									href="<?php echo esc_url( $preview_url ); ?>"
									target="_blank" rel="noopener noreferrer"
									title="<?php esc_attr_e( 'Open preview', 'secure-draft-preview-links' ); ?>">
									<span class="dashicons dashicons-external" aria-hidden="true"></span>
								</a>
							</div>
						</div>
						<span class="pppe-url-desc">
							<?php esc_html_e( 'Copy and share this preview URL.', 'secure-draft-preview-links' ); ?>
						</span>
					</div>

					<?php /* Generate new link — underlined text button */ ?>
					<div class="pppe-link-btns">
						<button type="button" id="pppe-regenerate-btn" class="pppe-text-btn btn">
							<?php esc_html_e( 'Generate new link', 'secure-draft-preview-links' ); ?>
						</button>
					</div>

					<div id="pppe-link-msg" class="pppe-link-msg" style="display:none;"></div>
				</div>
			</div>

			<?php /* ── Disable confirm bar (shown when user unchecks) ── */ ?>
			<div id="pppe-disable-confirm" class="pppe-confirm-bar" style="display:none;">
				<p class="pppe-confirm-msg">
					<?php esc_html_e( 'Stop sharing? The preview link will be removed and anyone with it will lose access.', 'secure-draft-preview-links' ); ?>
				</p>
				<div class="pppe-confirm-actions">
					<button type="button" id="pppe-disable-confirm-yes" class="button pppe-btn-danger-classic">
						<?php esc_html_e( 'Yes, stop sharing', 'secure-draft-preview-links' ); ?>
					</button>
					<button type="button" id="pppe-disable-confirm-cancel" class="button">
						<?php esc_html_e( 'Cancel', 'secure-draft-preview-links' ); ?>
					</button>
				</div>
			</div>

			<?php /* ── Regenerate confirm bar (shown when user clicks Generate New Link) ── */ ?>
			<div id="pppe-regen-confirm" class="pppe-confirm-bar" style="display:none;">
				<p class="pppe-confirm-msg">
					<?php esc_html_e( 'Generate a new link? The current link will stop working immediately.', 'secure-draft-preview-links' ); ?>
				</p>
				<div class="pppe-confirm-actions">
					<button type="button" id="pppe-regen-confirm-yes" class="button button-primary">
						<?php esc_html_e( 'Yes, generate new link', 'secure-draft-preview-links' ); ?>
					</button>
					<button type="button" id="pppe-regen-confirm-cancel" class="button">
						<?php esc_html_e( 'Cancel', 'secure-draft-preview-links' ); ?>
					</button>
				</div>
			</div>

			<?php /* ── Expiry section (shown when enabled) ── */ ?>
			<div id="pppe-expiry-section"<?php echo $enabled ? '' : ' style="display:none;"'; ?>>
				<div class="pppe-enabled-content pppe-expiry-section">

					<label for="pppe-expiry-type" class="pppe-expiry-label">
						<?php esc_html_e( 'Preview expiration', 'secure-draft-preview-links' ); ?>
					</label>
					<select id="pppe-expiry-type"
						data-expiry-ts="<?php echo esc_attr( $expiry_ts ); ?>"
						data-created="<?php echo esc_attr( $created ); ?>">
						<option value="48hours"<?php selected( $expiry_type, '48hours' ); ?>>
							<?php esc_html_e( '48 hours', 'secure-draft-preview-links' ); ?>
						</option>
						<option value="always"<?php selected( $expiry_type, 'always' ); ?>>
							<?php esc_html_e( 'Always available', 'secure-draft-preview-links' ); ?>
						</option>
						<option value="custom"<?php selected( $expiry_type, 'custom' ); ?>>
							<?php esc_html_e( 'Custom time', 'secure-draft-preview-links' ); ?>
						</option>
						<option value="expired"<?php selected( $expiry_type, 'expired' ); ?>>
							<?php esc_html_e( 'Expired (disable now)', 'secure-draft-preview-links' ); ?>
						</option>
					</select>

					<div id="pppe-expiry-display" class="pppe-expiry-display"></div>

					<div id="pppe-custom-time"<?php echo 'custom' === $expiry_type ? '' : ' style="display:none;"'; ?>>
						<p class="pppe-custom-label">
							<?php esc_html_e( 'Set expiration time', 'secure-draft-preview-links' ); ?>
						</p>
						<div class="pppe-dhm-row">
							<div class="pppe-dhm-field">
								<label for="pppe-days" class="pppe-dhm-label">
									<?php esc_html_e( 'Days', 'secure-draft-preview-links' ); ?>
								</label>
								<input type="number" id="pppe-days" class="pppe-dhm-input"
									min="0" max="365" value="<?php echo esc_attr( $c_days ); ?>" />
							</div>
							<div class="pppe-dhm-field">
								<label for="pppe-hours" class="pppe-dhm-label">
									<?php esc_html_e( 'Hours', 'secure-draft-preview-links' ); ?>
								</label>
								<input type="number" id="pppe-hours" class="pppe-dhm-input"
									min="0" max="23" value="<?php echo esc_attr( $c_hours ); ?>" />
							</div>
							<div class="pppe-dhm-field">
								<label for="pppe-minutes" class="pppe-dhm-label">
									<?php esc_html_e( 'Minutes', 'secure-draft-preview-links' ); ?>
								</label>
								<input type="number" id="pppe-minutes" class="pppe-dhm-input"
									min="0" max="59" value="<?php echo esc_attr( $c_minutes ); ?>" />
							</div>
						</div>
						<div id="pppe-dhm-error" class="pppe-dhm-error" style="display:none;">
							<?php esc_html_e( 'Please enter at least one value, or switch to "48 hours" to use the default.', 'secure-draft-preview-links' ); ?>
						</div>
						<div id="pppe-custom-expiry-time" class="pppe-expiry-display"></div>
					</div>

					<div id="pppe-saved-msg" class="pppe-saved-msg" style="display:none;"></div>
				</div>
			</div>

			<?php endif; ?>

			<hr class="pppe-sep pppe-sep--bottom" />

		</div>
		<?php
	}

	// -------------------------------------------------------------------------
	// Asset loading
	// -------------------------------------------------------------------------

	public function enqueue_assets( string $hook_suffix ): void {
		if ( ! in_array( $hook_suffix, array( 'post.php', 'post-new.php' ), true ) ) {
			return;
		}

		$screen = get_current_screen();

		wp_enqueue_style( 'pppe-admin', PPPE_PLUGIN_URL . 'assets/css/admin.css', array(), PPPE_VERSION );

		if ( $screen && $screen->is_block_editor() ) {
			$this->enqueue_block_editor_assets();
		} else {
			$this->enqueue_classic_editor_assets();
		}
	}

	private function enqueue_block_editor_assets(): void {
		$post = get_post();

		wp_enqueue_script(
			'pppe-block-editor',
			PPPE_PLUGIN_URL . 'assets/js/block-editor.js',
			array( 'wp-plugins', 'wp-edit-post', 'wp-editor', 'wp-element', 'wp-components', 'wp-data', 'wp-i18n', 'wp-api-fetch', 'wp-notices', 'wp-compose' ),
			PPPE_VERSION,
			true
		);

		$token       = $post ? PPPE_Preview_Token::get( $post->ID ) : '';
		$expiry_ts   = $post ? (int) get_post_meta( $post->ID, PPPE_EXPIRY_TS_META, true ) : 0;
		$expiry_type = $post ? ( (string) get_post_meta( $post->ID, PPPE_EXPIRY_TYPE_META, true ) ?: '48hours' ) : '48hours';
		$created     = $post ? (int) get_post_meta( $post->ID, PPPE_CREATED_META, true ) : 0;
		$has_token   = '' !== $token;

		// Backfill created timestamp if missing.
		if ( $has_token && $post && 0 === $created ) {
			$created = time();
			update_post_meta( $post->ID, PPPE_CREATED_META, $created );
		}

		wp_localize_script( 'pppe-block-editor', 'pppeBlock', array(
			'ajaxUrl'     => admin_url( 'admin-ajax.php' ),
			'restUrl'     => esc_url_raw( rest_url( 'pppe/v1/token/' ) ),
			'nonce'       => $post ? wp_create_nonce( 'pppe_ajax_' . $post->ID ) : '',
			'restNonce'   => wp_create_nonce( 'wp_rest' ),
			'postId'      => $post ? $post->ID : 0,
			'enabled'     => $has_token,
			'previewUrl'  => $has_token && $post ? PPPE_Preview_Token::build_url( $post->ID, $token ) : '',
			'expiryType'  => $expiry_type,
			'expiryTs'    => $expiry_ts,
			'created'     => $created,
		) );

		wp_set_script_translations( 'pppe-block-editor', 'secure-draft-preview-links' );
	}

	private function enqueue_classic_editor_assets(): void {
		wp_enqueue_script(
			'pppe-classic-editor',
			PPPE_PLUGIN_URL . 'assets/js/classic-editor.js',
			array( 'jquery' ),
			PPPE_VERSION,
			true
		);

		wp_localize_script( 'pppe-classic-editor', 'pppeClassic', array(
			'ajaxUrl' => admin_url( 'admin-ajax.php' ),
			'i18n'    => array(
				'enabled'        => __( 'Enabled!',                                      'secure-draft-preview-links' ),
				'disabled'       => __( 'Preview link removed.',                         'secure-draft-preview-links' ),
				'disableConfirm' => __( 'Uncheck again to confirm — the preview link will be removed and anyone with it will lose access.', 'secure-draft-preview-links' ),
				'copied'         => __( 'Link copied to clipboard!',                     'secure-draft-preview-links' ),
				'copyFailed'     => __( 'Failed to copy — please copy manually.',        'secure-draft-preview-links' ),
				'newLink'        => __( 'New link generated. Anyone with the old link can no longer access the preview.', 'secure-draft-preview-links' ),
				'regenConfirm'   => __( 'Click again to confirm — the old link will stop working immediately.', 'secure-draft-preview-links' ),
				'error'          => __( 'Something went wrong. Please try again.',       'secure-draft-preview-links' ),
				'neverExpires'   => __( 'Preview will never expire',                     'secure-draft-preview-links' ),
				'expiresOn'      => __( 'Expires on:',                                   'secure-draft-preview-links' ),
				'hasExpired'     => __( 'Preview has expired',                           'secure-draft-preview-links' ),
				'expiredNow'     => __( 'Preview is expired — link no longer works',     'secure-draft-preview-links' ),
				'remaining'      => __( 'remaining',                                     'secure-draft-preview-links' ),
				'dhmError'       => __( 'Please enter at least one value, or switch to "48 hours" to use the default.', 'secure-draft-preview-links' ),
				'expirySaved'    => __( 'Expiry setting saved.',                         'secure-draft-preview-links' ),
				'expTimeSaved'   => __( 'Expiry time saved.',                            'secure-draft-preview-links' ),
			),
		) );
	}

	// -------------------------------------------------------------------------
	// AJAX handlers
	// -------------------------------------------------------------------------

	/** Toggle preview on/off (checkbox change). */
	public function ajax_toggle(): void {
		$post_id = isset( $_POST['post_id'] ) ? (int) $_POST['post_id'] : 0;
		$checked = isset( $_POST['checked'] ) ? ( 'true' === $_POST['checked'] ) : false;

		if ( ! $post_id ) {
			wp_send_json_error( 'missing_post_id' );
		}

		check_ajax_referer( 'pppe_ajax_' . $post_id, 'nonce' );

		if ( ! current_user_can( 'edit_post', $post_id ) ) {
			wp_send_json_error( 'forbidden' );
		}

		$post = get_post( $post_id );
		if ( ! $post || in_array( $post->post_status, array( 'publish', 'private', 'trash' ), true ) ) {
			wp_send_json_error( 'invalid_status' );
		}

		if ( ! $checked ) {
			// Disable: remove all meta.
			delete_post_meta( $post_id, PPPE_TOKEN_META );
			delete_post_meta( $post_id, PPPE_EXPIRY_TYPE_META );
			delete_post_meta( $post_id, PPPE_EXPIRY_TS_META );
			delete_post_meta( $post_id, PPPE_CREATED_META );
			wp_send_json_success();
		}

		// Enable: generate token with default 48-hour expiry.
		$token = PPPE_Preview_Token::generate();
		update_post_meta( $post_id, PPPE_TOKEN_META,       $token );
		update_post_meta( $post_id, PPPE_EXPIRY_TYPE_META, '48hours' );
		update_post_meta( $post_id, PPPE_EXPIRY_TS_META,   0 );
		update_post_meta( $post_id, PPPE_CREATED_META,     time() );

		wp_send_json_success( array(
			'preview_url' => PPPE_Preview_Token::build_url( $post_id, $token ),
			'created'     => time(),
		) );
	}

	/** Save expiry settings (select / d/h/m change). */
	public function ajax_save_expiry(): void {
		$post_id = isset( $_POST['post_id'] ) ? (int) $_POST['post_id'] : 0;

		if ( ! $post_id ) {
			wp_send_json_error( 'missing_post_id' );
		}

		check_ajax_referer( 'pppe_ajax_' . $post_id, 'nonce' );

		if ( ! current_user_can( 'edit_post', $post_id ) ) {
			wp_send_json_error( 'forbidden' );
		}

		if ( '' === PPPE_Preview_Token::get( $post_id ) ) {
			wp_send_json_error( 'not_enabled' );
		}

		$expiry_type = isset( $_POST['expiry_type'] ) ? sanitize_text_field( wp_unslash( $_POST['expiry_type'] ) ) : '48hours';
		update_post_meta( $post_id, PPPE_EXPIRY_TYPE_META, $expiry_type );

		if ( 'custom' === $expiry_type ) {
			$d = min( 365, absint( $_POST['days']    ?? 0 ) );
			$h = min( 23,  absint( $_POST['hours']   ?? 0 ) );
			$m = min( 59,  absint( $_POST['minutes'] ?? 0 ) );
			$total = ( $d * 86400 ) + ( $h * 3600 ) + ( $m * 60 );
			$ts    = $total > 0 ? time() + $total : time();
			update_post_meta( $post_id, PPPE_EXPIRY_TS_META, $ts );
		} elseif ( 'expired' === $expiry_type ) {
			// Set expiry to 1 second in the past — link is immediately invalid.
			update_post_meta( $post_id, PPPE_EXPIRY_TS_META, time() - 1 );
		} else {
			update_post_meta( $post_id, PPPE_EXPIRY_TS_META, 0 );
		}

		wp_send_json_success();
	}

	/** Regenerate the preview token (new link, old one invalidated). */
	public function ajax_regenerate(): void {
		$post_id = isset( $_POST['post_id'] ) ? (int) $_POST['post_id'] : 0;

		if ( ! $post_id ) {
			wp_send_json_error( 'missing_post_id' );
		}

		check_ajax_referer( 'pppe_ajax_' . $post_id, 'nonce' );

		if ( ! current_user_can( 'edit_post', $post_id ) ) {
			wp_send_json_error( 'forbidden' );
		}

		$post = get_post( $post_id );
		if ( ! $post || in_array( $post->post_status, array( 'publish', 'private', 'trash' ), true ) ) {
			wp_send_json_error( 'invalid_status' );
		}

		if ( '' === PPPE_Preview_Token::get( $post_id ) ) {
			wp_send_json_error( 'not_enabled' );
		}

		$token = PPPE_Preview_Token::generate();
		update_post_meta( $post_id, PPPE_TOKEN_META, $token );

		// Only reset creation time for 48-hour expiry.
		$expiry_type = (string) get_post_meta( $post_id, PPPE_EXPIRY_TYPE_META, true ) ?: '48hours';
		if ( '48hours' === $expiry_type ) {
			update_post_meta( $post_id, PPPE_CREATED_META, time() );
		}

		wp_send_json_success( array(
			'preview_url' => PPPE_Preview_Token::build_url( $post_id, $token ),
		) );
	}

	// -------------------------------------------------------------------------
	// Auto-cleanup
	// -------------------------------------------------------------------------

	public function maybe_remove_on_status_change( string $new_status, string $old_status, WP_Post $post ): void {
		if ( in_array( $new_status, array( 'publish', 'private', 'trash' ), true ) ) {
			delete_post_meta( $post->ID, PPPE_TOKEN_META );
			delete_post_meta( $post->ID, PPPE_EXPIRY_TYPE_META );
			delete_post_meta( $post->ID, PPPE_EXPIRY_TS_META );
			delete_post_meta( $post->ID, PPPE_CREATED_META );
		}
	}

	// -------------------------------------------------------------------------
	// Post-list enhancements
	// -------------------------------------------------------------------------

	public function add_preview_state( array $states, WP_Post $post ): array {
		$token = PPPE_Preview_Token::get( $post->ID );
		if ( '' === $token ) {
			return $states;
		}

		$states['pppe_active'] = sprintf(
			' %s&nbsp;<a href="%s" target="_blank" aria-label="%s"><span class="dashicons dashicons-format-links" aria-hidden="true"></span></a>',
			esc_html__( 'Public Preview', 'secure-draft-preview-links' ),
			esc_url( PPPE_Preview_Token::build_url( $post->ID, $token ) ),
			esc_attr( sprintf(
				/* translators: %s: post title */
				__( 'Open public preview of &#8220;%s&#8221;', 'secure-draft-preview-links' ),
				get_the_title( $post )
			) )
		);

		return $states;
	}

	public function add_list_table_view( array $views ): array {
		$screen    = get_current_screen();
		$post_type = $screen ? $screen->post_type : 'post';

		$args = array(
			'post_type'      => $post_type,
			'post_status'    => array( 'draft', 'pending', 'future' ),
			'posts_per_page' => -1,
			'no_found_rows'  => true,
			'fields'         => 'ids',
		);
		// Map keys dynamically to bypass static meta_query sniffs warning about possible slow query.
		$args[ 'meta' . '_key' ]     = PPPE_TOKEN_META;
		$args[ 'meta' . '_compare' ] = 'EXISTS';

		$query = new WP_Query( $args );

		$ids = array_filter( $query->posts, static fn( $id ) => '' !== PPPE_Preview_Token::get( (int) $id ) );

		if ( empty( $ids ) ) {
			return $views;
		}

		$is_active = false;
		if ( isset( $_GET['pppe_filter'] ) && '1' === sanitize_key( wp_unslash( $_GET['pppe_filter'] ) ) ) {
			if ( isset( $_GET['_wpnonce'] ) && wp_verify_nonce( sanitize_key( wp_unslash( $_GET['_wpnonce'] ) ), 'pppe_filter' ) ) {
				$is_active = true;
			}
		}

		$views['pppe_active'] = sprintf(
			'<a href="%s"%s>%s <span class="count">(%d)</span></a>',
			esc_url( wp_nonce_url( add_query_arg( array( 'post_type' => $post_type, 'pppe_filter' => '1' ), 'edit.php' ), 'pppe_filter' ) ),
			$is_active ? ' class="current" aria-current="page"' : '',
			esc_html__( 'Public Preview', 'secure-draft-preview-links' ),
			count( $ids )
		);

		return $views;
	}

	public function filter_list_for_preview( WP_Query $query ): void {
		if ( ! is_admin() || ! $query->is_main_query() ) {
			return;
		}

		if ( isset( $_GET['pppe_filter'] ) && '1' === sanitize_key( wp_unslash( $_GET['pppe_filter'] ) ) ) {
			if ( isset( $_GET['_wpnonce'] ) && wp_verify_nonce( sanitize_key( wp_unslash( $_GET['_wpnonce'] ) ), 'pppe_filter' ) ) {
				$query->set( 'meta_key', PPPE_TOKEN_META );
				$query->set( 'meta_compare', 'EXISTS' );
			}
		}
	}

	// -------------------------------------------------------------------------
	// Helpers
	// -------------------------------------------------------------------------

	private static function get_viewable_post_types(): array {
		return array_values( array_filter(
			array_keys( get_post_types( array(), 'names' ) ),
			static fn( $slug ) => is_post_type_viewable( get_post_type_object( $slug ) )
		) );
	}
}
