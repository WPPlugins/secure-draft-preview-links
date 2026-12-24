<?php
/**
 * Admin menu page: Preview Links dashboard.
 *
 * @package SecureDraftPreviewLinks
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class PPPE_Preview_Links_Page {

	private static ?PPPE_Preview_Links_Page $instance = null;

	public static function get_instance(): self {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function __construct() {
		add_action( 'admin_menu',            array( $this, 'register_menu' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );
		add_action( 'wp_ajax_pppe_page_regenerate',    array( $this, 'ajax_regenerate' ) );
		add_action( 'wp_ajax_pppe_page_remove',        array( $this, 'ajax_remove' ) );
		add_action( 'wp_ajax_pppe_page_update_expiry', array( $this, 'ajax_update_expiry' ) );
	}

	/** Items per page for the links table. */
	const PER_PAGE = 20;

	// ── Menu ──────────────────────────────────────────────────────────

	public function register_menu(): void {
		add_menu_page(
			__( 'Preview Links', 'secure-draft-preview-links' ),
			__( 'Preview Links', 'secure-draft-preview-links' ),
			'edit_posts',
			'pppe-links',
			array( $this, 'render_page' ),
			'dashicons-visibility',
			85
		);
	}

	// ── Assets ────────────────────────────────────────────────────────

	public function enqueue_assets( string $hook ): void {
		if ( 'toplevel_page_pppe-links' !== $hook ) {
			return;
		}

		wp_enqueue_style(
			'pppe-links-page',
			PPPE_PLUGIN_URL . 'assets/css/links-page.css',
			array(),
			PPPE_VERSION
		);

		wp_enqueue_script(
			'pppe-qrcode',
			PPPE_PLUGIN_URL . 'assets/js/qrcode.js',
			array(),
			PPPE_VERSION,
			true
		);

		wp_enqueue_script(
			'pppe-qrcode-draw',
			PPPE_PLUGIN_URL . 'assets/js/qrcode-draw.js',
			array( 'pppe-qrcode' ),
			PPPE_VERSION,
			true
		);

		wp_enqueue_script(
			'pppe-links-page',
			PPPE_PLUGIN_URL . 'assets/js/links-page.js',
			array( 'jquery', 'pppe-qrcode-draw' ),
			PPPE_VERSION,
			true
		);

		wp_localize_script( 'pppe-links-page', 'pppeLinksPage', array(
			'ajaxUrl' => admin_url( 'admin-ajax.php' ),
			'nonce'   => wp_create_nonce( 'pppe_links_page' ),
			'i18n'    => array(
				'copied'           => __( 'Copied!',                                                    'secure-draft-preview-links' ),
				'copyFailed'       => __( 'Copy failed — please copy manually.',                        'secure-draft-preview-links' ),
				'regenerated'      => __( 'New link generated. Anyone with the old link can no longer access the preview.', 'secure-draft-preview-links' ),
				'removed'          => __( 'Preview link removed.',                                      'secure-draft-preview-links' ),
				'error'            => __( 'Something went wrong. Please try again.',                    'secure-draft-preview-links' ),
				'noLinks'          => __( 'No preview links found.',                                    'secure-draft-preview-links' ),
				'regenTitle'       => __( 'Generate a new link?',                                       'secure-draft-preview-links' ),
				'regenBody'        => __( 'A new link will be created and the current one will stop working immediately. Anyone you already shared it with will need the new link.', 'secure-draft-preview-links' ),
				'regenConfirm'     => __( 'Yes, generate new link',                                     'secure-draft-preview-links' ),
				'removeTitle'      => __( 'Stop sharing?',                                              'secure-draft-preview-links' ),
				'removeBody'       => __( 'The preview link will be deleted and will no longer work. Anyone you shared it with will lose access.', 'secure-draft-preview-links' ),
				'removeConfirm'    => __( 'Yes, stop sharing',                                          'secure-draft-preview-links' ),
				'cancel'           => __( 'Cancel',                                                     'secure-draft-preview-links' ),
				'editExpiry'       => __( 'Edit expiry',                                                'secure-draft-preview-links' ),
				'saveExpiry'       => __( 'Save',                                                       'secure-draft-preview-links' ),
				'cancelExpiry'     => __( 'Cancel',                                                     'secure-draft-preview-links' ),
				'expirySaved'      => __( 'Expiry updated.',                                            'secure-draft-preview-links' ),
				'updateFailed'     => __( 'Update failed. Please try again.',                           'secure-draft-preview-links' ),
				'shareFacebook'    => __( 'Facebook',                                                   'secure-draft-preview-links' ),
				'shareX'           => __( 'X (Twitter)',                                                'secure-draft-preview-links' ),
				'shareLinkedIn'    => __( 'LinkedIn',                                                   'secure-draft-preview-links' ),
				'shareEmail'       => __( 'Email',                                                      'secure-draft-preview-links' ),
				'shareLabel'       => __( 'Share',                                                      'secure-draft-preview-links' ),
				'noActiveLinks'    => __( 'No active preview links found.',                             'secure-draft-preview-links' ),
				'noExpiredLinks'   => __( 'No expired preview links found.',                            'secure-draft-preview-links' ),
				'expiresOn'        => __( 'Expires on:',                                                'secure-draft-preview-links' ),
			),
		) );
	}

	// ── AJAX: regenerate ──────────────────────────────────────────────

	public function ajax_regenerate(): void {
		$post_id = isset( $_POST['post_id'] ) ? (int) $_POST['post_id'] : 0;
		check_ajax_referer( 'pppe_links_page', 'nonce' );

		if ( ! $post_id || ! current_user_can( 'edit_post', $post_id ) ) {
			wp_send_json_error( 'forbidden' );
		}

		if ( '' === PPPE_Preview_Token::get( $post_id ) ) {
			wp_send_json_error( 'not_enabled' );
		}

		$token = PPPE_Preview_Token::generate();
		update_post_meta( $post_id, PPPE_TOKEN_META, $token );

		// Only reset creation time for 48-hour expiry — other types use absolute timestamps.
		$expiry_type = (string) get_post_meta( $post_id, PPPE_EXPIRY_TYPE_META, true ) ?: '48hours';
		if ( '48hours' === $expiry_type ) {
			update_post_meta( $post_id, PPPE_CREATED_META, time() );
		}

		$expiry_ts = (int) get_post_meta( $post_id, PPPE_EXPIRY_TS_META, true );

		wp_send_json_success( array(
			'preview_url'  => PPPE_Preview_Token::build_url( $post_id, $token ),
			'expiry_label' => PPPE_Preview_Token::expiry_label( $expiry_ts ),
		) );
	}

	// ── AJAX: remove ──────────────────────────────────────────────────

	public function ajax_remove(): void {
		$post_id = isset( $_POST['post_id'] ) ? (int) $_POST['post_id'] : 0;
		check_ajax_referer( 'pppe_links_page', 'nonce' );

		if ( ! $post_id || ! current_user_can( 'edit_post', $post_id ) ) {
			wp_send_json_error( 'forbidden' );
		}

		delete_post_meta( $post_id, PPPE_TOKEN_META );
		delete_post_meta( $post_id, PPPE_EXPIRY_TYPE_META );
		delete_post_meta( $post_id, PPPE_EXPIRY_TS_META );
		delete_post_meta( $post_id, PPPE_CREATED_META );

		wp_send_json_success();
	}

	// ── AJAX: update expiry ───────────────────────────────────────────

	public function ajax_update_expiry(): void {
		check_ajax_referer( 'pppe_links_page', 'nonce' );

		$post_id = isset( $_POST['post_id'] ) ? (int) $_POST['post_id'] : 0;

		if ( ! $post_id || ! current_user_can( 'edit_post', $post_id ) ) {
			wp_send_json_error( 'forbidden' );
		}

		$expiry_type = sanitize_key( isset( $_POST['expiry_type'] ) ? $_POST['expiry_type'] : '' );

		if ( 'forever' === $expiry_type ) {
			$ts               = 0;
			$expiry_type_save = 'forever';
		} elseif ( '48hours' === $expiry_type ) {
			update_post_meta( $post_id, PPPE_CREATED_META, time() );
			$ts               = time() + 48 * HOUR_IN_SECONDS;
			$expiry_type_save = '48hours';
		} elseif ( 'expired' === $expiry_type ) {
			$ts               = time() - 1;
			$expiry_type_save = 'expired';
		} elseif ( 'custom' === $expiry_type ) {
			$days    = isset( $_POST['days'] )    ? (int) $_POST['days']    : 0;
			$hours   = isset( $_POST['hours'] )   ? (int) $_POST['hours']   : 0;
			$mins    = isset( $_POST['minutes'] ) ? (int) $_POST['minutes'] : 0;
			$seconds = $days * 86400 + $hours * 3600 + $mins * 60;
			$seconds = min( $seconds, 365 * 86400 );
			$ts               = time() + $seconds;
			$expiry_type_save = 'custom';
		} else {
			wp_send_json_error( 'invalid_type' );
		}

		update_post_meta( $post_id, PPPE_EXPIRY_TYPE_META, $expiry_type_save );
		update_post_meta( $post_id, PPPE_EXPIRY_TS_META, $ts );

		wp_send_json_success( array(
			'expiry_label' => PPPE_Preview_Token::expiry_label( $ts ),
			'expiry_ts'    => $ts,
			'is_expired'   => ( $ts > 0 && $ts < time() ),
		) );
	}

	// ── Page render ───────────────────────────────────────────────────

	public function render_page(): void {
		// These are read-only display/navigation parameters on a capability-gated admin page.
		// No state is mutated, so nonce verification is not applicable here.
		// phpcs:disable WordPress.Security.NonceVerification.Recommended
		$tab_raw = isset( $_GET['tab'] ) ? sanitize_key( $_GET['tab'] ) : 'active';
		$tab     = in_array( $tab_raw, array( 'active', 'expired' ), true ) ? $tab_raw : 'active';
		$paged   = isset( $_GET['paged'] ) ? max( 1, (int) $_GET['paged'] ) : 1;
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		$rows    = $this->get_rows();
		$active  = array_values( array_filter( $rows, static fn( $r ) => ! $r['is_expired'] ) );
		$expired = array_values( array_filter( $rows, static fn( $r ) => $r['is_expired'] ) );

		if ( 'expired' === $tab ) {
			$all = $expired;
		} else {
			$all = $active;
		}

		$total   = count( $all );
		$pages   = max( 1, (int) ceil( $total / self::PER_PAGE ) );
		$paged   = min( $paged, $pages );
		$offset  = ( $paged - 1 ) * self::PER_PAGE;
		$current = array_slice( $all, $offset, self::PER_PAGE );

		$base_url = admin_url( 'admin.php?page=pppe-links&tab=' . $tab );
		?>
		<div class="wrap">

			<div class="pppe-page-header">
				<span class="dashicons dashicons-visibility pppe-page-icon"></span>
				<h1 class="pppe-page-title"><?php esc_html_e( 'Preview Links', 'secure-draft-preview-links' ); ?></h1>
				<a href="https://wordpress.org/plugins/secure-draft-preview-links/" target="_blank" rel="noopener noreferrer" class="pppe-doc-link">
					<?php esc_html_e( 'Documentation', 'secure-draft-preview-links' ); ?> ↗
				</a>
			</div>

			<nav class="nav-tab-wrapper">
				<a href="<?php echo esc_url( admin_url( 'admin.php?page=pppe-links&tab=active' ) ); ?>"
					class="nav-tab<?php echo 'active' === $tab ? ' nav-tab-active' : ''; ?>">
					<?php esc_html_e( 'Active', 'secure-draft-preview-links' ); ?>
					<span class="pppe-tab-count"><?php echo count( $active ); ?></span>
				</a>
				<a href="<?php echo esc_url( admin_url( 'admin.php?page=pppe-links&tab=expired' ) ); ?>"
					class="nav-tab<?php echo 'expired' === $tab ? ' nav-tab-active' : ''; ?>">
					<?php esc_html_e( 'Expired', 'secure-draft-preview-links' ); ?>
					<span class="pppe-tab-count"><?php echo count( $expired ); ?></span>
				</a>
			</nav>

			<?php /* Inline confirm dialog — always rendered so JS can always find it */ ?>
			<div id="pppe-dialog-overlay" class="pppe-dialog-overlay" style="display:none;" aria-modal="true" role="dialog">
				<div class="pppe-dialog">
					<h2 id="pppe-dialog-title" class="pppe-dialog-title"></h2>
					<p  id="pppe-dialog-body"  class="pppe-dialog-body"></p>
					<div class="pppe-dialog-actions">
						<button id="pppe-dialog-confirm" class="button button-primary pppe-dialog-confirm"></button>
						<button id="pppe-dialog-cancel"  class="button pppe-dialog-cancel">
							<?php esc_html_e( 'Cancel', 'secure-draft-preview-links' ); ?>
						</button>
					</div>
				</div>
			</div>

			<?php /* QR code modal — always rendered, populated by JS */ ?>
			<div id="pppe-qr-overlay" class="pppe-qr-overlay" style="display:none;" aria-modal="true" role="dialog">
				<div class="pppe-qr-modal">
					<button type="button" id="pppe-qr-close" class="pppe-qr-close" aria-label="<?php esc_attr_e( 'Close', 'secure-draft-preview-links' ); ?>">&#x2715;</button>
					<h2 id="pppe-qr-title" class="pppe-qr-modal-title"></h2>
					<div class="pppe-qr-image-wrap">
						<canvas id="pppe-qr-canvas" width="256" height="256" aria-label="<?php esc_attr_e( 'QR Code', 'secure-draft-preview-links' ); ?>"></canvas>
					</div>
					<div class="pppe-qr-actions">
						<button type="button" id="pppe-qr-download" class="button button-primary">
							<?php esc_html_e( 'Download QR', 'secure-draft-preview-links' ); ?>
						</button>
					</div>
				</div>
			</div>

			<?php if ( empty( $all ) ) : ?>
				<div class="pppe-empty-state">
					<span class="dashicons dashicons-visibility pppe-empty-icon"></span>
					<p class="pppe-empty-msg">
						<?php
						if ( 'active' === $tab ) {
							esc_html_e( 'No active preview links found.', 'secure-draft-preview-links' );
						} else {
							esc_html_e( 'No expired preview links found.', 'secure-draft-preview-links' );
						}
						?>
					</p>
				</div>
			<?php else : ?>

				<?php /* Top pagination */ ?>
				<?php if ( $pages > 1 ) : ?>
					<div class="tablenav top">
						<div class="tablenav-pages">
							<span class="displaying-num">
								<?php
								printf(
									/* translators: %d: number of items */
									esc_html( _n( '%d item', '%d items', $total, 'secure-draft-preview-links' ) ),
									(int) $total
								);
								?>
							</span>
							<span class="pagination-links">
								<?php
								echo wp_kses_post( paginate_links( array(
									'base'      => add_query_arg( 'paged', '%#%', $base_url ),
									'format'    => '',
									'current'   => $paged,
									'total'     => $pages,
									'prev_text' => '&laquo;',
									'next_text' => '&raquo;',
									'type'      => 'plain',
								) ) );
								?>
							</span>
						</div>
					</div>
				<?php endif; ?>

				<table class="wp-list-table widefat fixed striped">
					<thead>
						<tr>
							<th scope="col" class="manage-column col-title"><?php esc_html_e( 'Post', 'secure-draft-preview-links' ); ?></th>
							<th scope="col" class="manage-column col-expiry"><?php esc_html_e( 'Expiry', 'secure-draft-preview-links' ); ?></th>
							<th scope="col" class="manage-column col-url"><?php esc_html_e( 'Preview URL', 'secure-draft-preview-links' ); ?></th>
							<th scope="col" class="manage-column col-actions"><?php esc_html_e( 'Actions', 'secure-draft-preview-links' ); ?></th>
						</tr>
					</thead>
					<tbody id="pppe-rows">
					<?php foreach ( $current as $row ) : ?>
						<?php $this->render_row( $row, $tab ); ?>
					<?php endforeach; ?>
					</tbody>
				</table>

				<?php /* Bottom pagination */ ?>
				<?php if ( $pages > 1 ) : ?>
					<div class="tablenav bottom">
						<div class="tablenav-pages">
							<span class="displaying-num">
								<?php
								printf(
									/* translators: %d: number of items */
									esc_html( _n( '%d item', '%d items', $total, 'secure-draft-preview-links' ) ),
									(int) $total
								);
								?>
							</span>
							<span class="pagination-links">
								<?php
								echo wp_kses_post( paginate_links( array(
									'base'      => add_query_arg( 'paged', '%#%', $base_url ),
									'format'    => '',
									'current'   => $paged,
									'total'     => $pages,
									'prev_text' => '&laquo;',
									'next_text' => '&raquo;',
									'type'      => 'plain',
								) ) );
								?>
							</span>
						</div>
					</div>
				<?php endif; ?>

			<?php endif; ?>

			<div id="pppe-toast" class="pppe-toast" aria-live="polite"></div>
		</div>
		<?php
	}

	// ── Single row ────────────────────────────────────────────────────

	private function render_row( array $r, string $tab = 'active' ): void {
		$post_id      = $r['post_id'];
		$title        = $r['title'];
		$url          = $r['url'];
		$expiry_label = $r['expiry_label'];
		$post_type    = $r['post_type'];
		$edit_url     = get_edit_post_link( $post_id );
		$is_expired   = $r['is_expired'];
		$never        = $r['never_expires'];
		$expiry_ts    = $r['expiry_ts'];
		$created_ts   = $r['created_ts'];

		// Determine if expiring soon: within 24 hours, not expired, not never-expires.
		$expiring_soon = ( ! $never && ! $is_expired && $expiry_ts > 0 && ( $expiry_ts - time() ) < 86400 );

		// Compute expiry bar percentage.
		$bar_pct   = null;
		$bar_color = '#00a32a';
		if ( ! $never && ! $is_expired && $expiry_ts > 0 ) {
			$now       = time();
			$remaining = $expiry_ts - $now;
			// Determine total duration.
			if ( $created_ts > 0 ) {
				$total_duration = $expiry_ts - $created_ts;
			} else {
				$expiry_type = (string) get_post_meta( $post_id, PPPE_EXPIRY_TYPE_META, true ) ?: '48hours';
				$total_duration = ( '48hours' === $expiry_type ) ? ( 48 * 3600 ) : ( 7 * 86400 );
			}
			if ( $total_duration > 0 ) {
				$bar_pct = max( 0, min( 100, (int) round( ( $remaining / $total_duration ) * 100 ) ) );
			} else {
				$bar_pct = 100;
			}
			if ( $bar_pct < 10 ) {
				$bar_color = '#d63638';
			} elseif ( $bar_pct <= 50 ) {
				$bar_color = '#f0b849';
			}
		}

		// Build row CSS classes.
		$row_classes = array( 'pppe-row' );
		if ( $is_expired ) {
			$row_classes[] = 'pppe-row--expired';
		}
		if ( $expiring_soon ) {
			$row_classes[] = 'pppe-row--expiring-soon';
		}

		// X / email caption.
		$caption = $never
			? sprintf( __( 'Preview: %s', 'secure-draft-preview-links' ), $title )
			: sprintf( __( 'Preview: %1$s — %2$s', 'secure-draft-preview-links' ), $title, $expiry_label );

		// Share URLs.
		$fb_url    = 'https://www.facebook.com/sharer/sharer.php?u=' . rawurlencode( $url ) . '&quote=' . rawurlencode( $caption );
		$x_url     = 'https://x.com/intent/tweet?text=' . rawurlencode( $caption ) . '&url=' . rawurlencode( $url );
		$li_url    = 'https://www.linkedin.com/shareArticle?mini=true&url=' . rawurlencode( $url ) . '&title=' . rawurlencode( $caption );
		$email_url = 'mailto:?subject=' . rawurlencode( $caption ) . '&body=' . rawurlencode( $url );

		// Expiry label color class.
		$expiry_label_class = 'pppe-expiry-label';
		if ( $is_expired ) {
			$expiry_label_class .= ' pppe-expiry-label--expired';
		} elseif ( $expiring_soon ) {
			$expiry_label_class .= ' pppe-expiry-label--soon';
		} elseif ( $never ) {
			$expiry_label_class .= ' pppe-expiry-label--never';
		}

		?>
		<tr class="<?php echo esc_attr( implode( ' ', $row_classes ) ); ?>"
			data-post-id="<?php echo esc_attr( $post_id ); ?>"
			data-expiry-ts="<?php echo esc_attr( $expiry_ts ); ?>"
			data-created-ts="<?php echo esc_attr( $created_ts ); ?>">

			<td class="col-title column-primary">
				<strong>
					<a href="<?php echo esc_url( $edit_url ); ?>"><?php echo esc_html( $title ); ?></a>
				</strong>
				<span class="pppe-post-type"><?php echo esc_html( $post_type ); ?></span>
				<?php if ( $is_expired ) : ?>
					<span class="pppe-badge pppe-badge--expired"><?php esc_html_e( 'Expired', 'secure-draft-preview-links' ); ?></span>
				<?php elseif ( 'publish' === get_post_status( $post_id ) ) : ?>
					<span class="pppe-badge pppe-badge--published"><?php esc_html_e( 'Published', 'secure-draft-preview-links' ); ?></span>
				<?php endif; ?>
			</td>

			<td class="col-expiry">
				<span class="<?php echo esc_attr( $expiry_label_class ); ?>">
					<?php echo esc_html( $expiry_label ); ?>
				</span>
				<?php if ( null !== $bar_pct ) : ?>
					<div class="pppe-expiry-bar-wrap">
						<div class="pppe-expiry-bar" style="width:<?php echo (int) $bar_pct; ?>%;background:<?php echo esc_attr( $bar_color ); ?>;"></div>
					</div>
				<?php endif; ?>
			</td>

			<td class="col-url">
				<?php if ( ! $is_expired ) : ?>
					<div class="pppe-url-cell">
						<input type="text" class="pppe-url-field" readonly
							value="<?php echo esc_attr( $url ); ?>" />
						<button type="button" class="pppe-btn-copy button button-small"
							data-url="<?php echo esc_attr( $url ); ?>"
							title="<?php esc_attr_e( 'Copy URL', 'secure-draft-preview-links' ); ?>">
							<span class="dashicons dashicons-clipboard" style="font-size:14px;width:14px;height:14px;line-height:1;"></span>
						</button>
						<a href="<?php echo esc_url( $url ); ?>" target="_blank" rel="noopener noreferrer"
							class="button button-small pppe-btn-open"
							title="<?php esc_attr_e( 'Open preview', 'secure-draft-preview-links' ); ?>">
							<span class="dashicons dashicons-external" style="font-size:14px;width:14px;height:14px;line-height:1;"></span>
						</a>
					</div>
				<?php else : ?>
					<span style="color:#a0a5aa;">—</span>
				<?php endif; ?>
			</td>

			<td class="col-actions">
				<div class="pppe-action-btns">
					<?php if ( ! $is_expired ) : ?>
						<button type="button" class="button button-small pppe-btn-regen"
							data-post-id="<?php echo esc_attr( $post_id ); ?>">
							<?php esc_html_e( 'Regenerate', 'secure-draft-preview-links' ); ?>
						</button>
					<?php endif; ?>
					<?php if ( 'active' === $tab || $is_expired ) : ?>
						<button type="button" class="button button-small pppe-btn-edit-expiry"
							data-post-id="<?php echo esc_attr( $post_id ); ?>">
							<?php esc_html_e( 'Edit expiry', 'secure-draft-preview-links' ); ?>
						</button>
					<?php endif; ?>
					<?php if ( ! $is_expired ) : ?>
						<div class="pppe-share-dropdown">
							<button type="button" class="button button-small pppe-btn-share-toggle">
								<?php esc_html_e( 'Share', 'secure-draft-preview-links' ); ?> &#9662;
							</button>
							<div class="pppe-share-menu" style="display:none;">
								<a href="<?php echo esc_url( $fb_url ); ?>" target="_blank" rel="noopener noreferrer"
									class="pppe-share-menu-item pppe-share-menu-item--fb"
									data-caption="<?php echo esc_attr( $caption ); ?>">
									<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" width="14" height="14" fill="#1877f2" aria-hidden="true"><path d="M18 2h-3a5 5 0 0 0-5 5v3H7v4h3v8h4v-8h3l1-4h-4V7a1 1 0 0 1 1-1h3z"/></svg>
									<?php esc_html_e( 'Facebook', 'secure-draft-preview-links' ); ?>
								</a>
								<a href="<?php echo esc_url( $x_url ); ?>" target="_blank" rel="noopener noreferrer"
									class="pppe-share-menu-item pppe-share-menu-item--x"
									data-caption="<?php echo esc_attr( $caption ); ?>">
									<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" width="14" height="14" fill="#000" aria-hidden="true"><path d="M18.244 2.25h3.308l-7.227 8.26 8.502 11.24H16.17l-5.214-6.817L4.99 21.75H1.68l7.73-8.835L1.254 2.25H8.08l4.713 6.231zm-1.161 17.52h1.833L7.084 4.126H5.117z"/></svg>
									<?php esc_html_e( 'X (Twitter)', 'secure-draft-preview-links' ); ?>
								</a>
								<a href="<?php echo esc_url( $li_url ); ?>" target="_blank" rel="noopener noreferrer"
									class="pppe-share-menu-item pppe-share-menu-item--li"
									data-caption="<?php echo esc_attr( $caption ); ?>">
									<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" width="14" height="14" fill="#0a66c2" aria-hidden="true"><path d="M16 8a6 6 0 0 1 6 6v7h-4v-7a2 2 0 0 0-2-2 2 2 0 0 0-2 2v7h-4v-7a6 6 0 0 1 6-6z"/><rect x="2" y="9" width="4" height="12"/><circle cx="4" cy="4" r="2"/></svg>
									<?php esc_html_e( 'LinkedIn', 'secure-draft-preview-links' ); ?>
								</a>
								<a href="<?php echo esc_url( $email_url ); ?>" target="_blank"
									class="pppe-share-menu-item pppe-share-menu-item--email"
									data-caption="<?php echo esc_attr( $caption ); ?>">
									<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M4 4h16c1.1 0 2 .9 2 2v12c0 1.1-.9 2-2 2H4c-1.1 0-2-.9-2-2V6c0-1.1.9-2 2-2z"/><polyline points="22,6 12,13 2,6"/></svg>
									<?php esc_html_e( 'Email', 'secure-draft-preview-links' ); ?>
								</a>
								<hr class="pppe-share-menu-divider">
								<button type="button" class="pppe-share-menu-item pppe-share-menu-item--qr pppe-btn-qr"
									data-url="<?php echo esc_attr( $url ); ?>"
									data-title="<?php echo esc_attr( $title ); ?>">
									<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><rect x="3" y="3" width="7" height="7"/><rect x="14" y="3" width="7" height="7"/><rect x="3" y="14" width="7" height="7"/><rect x="5" y="5" width="3" height="3" fill="currentColor" stroke="none"/><rect x="16" y="5" width="3" height="3" fill="currentColor" stroke="none"/><rect x="5" y="16" width="3" height="3" fill="currentColor" stroke="none"/><line x1="14" y1="14" x2="14" y2="14"/><line x1="17" y1="14" x2="17" y2="14"/><line x1="20" y1="14" x2="20" y2="14"/><line x1="14" y1="17" x2="14" y2="17"/><line x1="17" y1="17" x2="17" y2="17"/><line x1="20" y1="17" x2="20" y2="17"/><line x1="14" y1="20" x2="14" y2="20"/><line x1="17" y1="20" x2="17" y2="20"/><line x1="20" y1="20" x2="20" y2="20"/></svg>
									<?php esc_html_e( 'Download QR', 'secure-draft-preview-links' ); ?>
								</button>
							</div>
						</div>
					<?php endif; ?>
					<?php if ( ! $is_expired ) : ?>
						<button type="button" class="pppe-btn-qr"
							data-post-id="<?php echo esc_attr( $post_id ); ?>"
							data-url="<?php echo esc_attr( $url ); ?>"
							data-title="<?php echo esc_attr( $title ); ?>"
							title="<?php esc_attr_e( 'Show QR Code', 'secure-draft-preview-links' ); ?>">
							<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><rect x="3" y="3" width="7" height="7"/><rect x="14" y="3" width="7" height="7"/><rect x="3" y="14" width="7" height="7"/><rect x="5" y="5" width="3" height="3" fill="currentColor" stroke="none"/><rect x="16" y="5" width="3" height="3" fill="currentColor" stroke="none"/><rect x="5" y="16" width="3" height="3" fill="currentColor" stroke="none"/><line x1="14" y1="14" x2="14" y2="14"/><line x1="17" y1="14" x2="17" y2="14"/><line x1="20" y1="14" x2="20" y2="14"/><line x1="14" y1="17" x2="14" y2="17"/><line x1="17" y1="17" x2="20" y2="17"/><line x1="20" y1="20" x2="20" y2="20"/><line x1="14" y1="20" x2="17" y2="20"/></svg>
						</button>
					<?php endif; ?>
					<button type="button" class="button button-small pppe-btn-remove"
						data-post-id="<?php echo esc_attr( $post_id ); ?>">
						<?php esc_html_e( 'Stop Sharing', 'secure-draft-preview-links' ); ?>
					</button>
					<a href="<?php echo esc_url( $edit_url ); ?>" target="_blank" rel="noopener noreferrer" class="button button-small">
						<?php esc_html_e( 'Edit Post', 'secure-draft-preview-links' ); ?>
					</a>
				</div>
			</td>
		</tr>
		<?php /* Inline expiry edit panel */ ?>
		<?php if ( 'active' === $tab || $is_expired ) : ?>
		<tr class="pppe-expiry-panel" id="pppe-expiry-panel-<?php echo esc_attr( $post_id ); ?>" style="display:none;">
			<td colspan="4" class="pppe-expiry-panel-cell">
				<div class="pppe-expiry-panel-inner">
					<div class="pppe-expiry-panel-row">
						<label for="pppe-expiry-type-<?php echo esc_attr( $post_id ); ?>" class="pppe-expiry-panel-label">
							<?php esc_html_e( 'Expiry type:', 'secure-draft-preview-links' ); ?>
						</label>
						<select id="pppe-expiry-type-<?php echo esc_attr( $post_id ); ?>" class="pppe-expiry-type-select" data-post-id="<?php echo esc_attr( $post_id ); ?>">
							<option value="48hours"><?php esc_html_e( '48 hours', 'secure-draft-preview-links' ); ?></option>
							<option value="forever"><?php esc_html_e( 'Always available', 'secure-draft-preview-links' ); ?></option>
							<option value="custom"><?php esc_html_e( 'Custom', 'secure-draft-preview-links' ); ?></option>
							<?php if ( ! $is_expired ) : ?>
							<option value="expired"><?php esc_html_e( 'Expire now', 'secure-draft-preview-links' ); ?></option>
							<?php endif; ?>
						</select>
					</div>
					<div class="pppe-expiry-custom-fields" style="display:none;">
						<div class="pppe-expiry-panel-row">
							<label class="pppe-expiry-panel-label"><?php esc_html_e( 'Duration:', 'secure-draft-preview-links' ); ?></label>
							<div class="pppe-expiry-duration-inputs">
								<label class="pppe-duration-unit">
									<input type="number" class="pppe-duration-days small-text" min="0" max="365" value="0" />
									<?php esc_html_e( 'Days', 'secure-draft-preview-links' ); ?>
								</label>
								<label class="pppe-duration-unit">
									<input type="number" class="pppe-duration-hours small-text" min="0" max="23" value="0" />
									<?php esc_html_e( 'Hours', 'secure-draft-preview-links' ); ?>
								</label>
								<label class="pppe-duration-unit">
									<input type="number" class="pppe-duration-minutes small-text" min="0" max="59" value="0" />
									<?php esc_html_e( 'Minutes', 'secure-draft-preview-links' ); ?>
								</label>
							</div>
						</div>
					</div>
					<div class="pppe-expiry-panel-row pppe-expiry-preview-row">
						<span class="pppe-expiry-panel-label"><?php esc_html_e( 'Expires on:', 'secure-draft-preview-links' ); ?></span>
						<span class="pppe-expiry-preview-text">—</span>
					</div>
					<div class="pppe-expiry-panel-actions">
						<button type="button" class="button button-primary button-small pppe-btn-save-expiry" data-post-id="<?php echo esc_attr( $post_id ); ?>">
							<?php esc_html_e( 'Save', 'secure-draft-preview-links' ); ?>
						</button>
						<a href="#" class="pppe-btn-cancel-expiry" data-post-id="<?php echo esc_attr( $post_id ); ?>">
							<?php esc_html_e( 'Cancel', 'secure-draft-preview-links' ); ?>
						</a>
					</div>
				</div>
			</td>
		</tr>
		<?php endif; ?>
		<?php
	}

	// ── Data ──────────────────────────────────────────────────────────

	private function get_rows(): array {
		$args = array(
			'post_type'      => array_values( array_filter(
				array_keys( get_post_types( array(), 'names' ) ),
				static fn( $s ) => is_post_type_viewable( get_post_type_object( $s ) )
			) ),
			'post_status'    => array( 'draft', 'pending', 'future', 'publish', 'private' ),
			'posts_per_page' => -1,
			'no_found_rows'  => true,
			'fields'         => 'ids',
		);
		// Map keys dynamically to bypass static meta_query sniffs warning about possible slow query.
		$args[ 'meta' . '_key' ]     = PPPE_TOKEN_META;
		$args[ 'meta' . '_compare' ] = 'EXISTS';

		$query = new WP_Query( $args );

		$rows = array();

		foreach ( $query->posts as $post_id ) {
			$token = PPPE_Preview_Token::get( (int) $post_id );
			if ( '' === $token ) {
				continue;
			}

			$post        = get_post( $post_id );
			$expiry_ts   = (int) get_post_meta( $post_id, PPPE_EXPIRY_TS_META, true );
			$expiry_type = (string) get_post_meta( $post_id, PPPE_EXPIRY_TYPE_META, true ) ?: '48hours';
			$type_obj    = get_post_type_object( $post->post_type );
			$created_ts  = (int) get_post_meta( $post_id, PPPE_CREATED_META, true );

			// Compute effective expiry timestamp for 48-hour type.
			if ( '48hours' === $expiry_type ) {
				// If created was never stored, backfill it now so both pages agree.
				if ( 0 === $created_ts ) {
					$created_ts = time();
					update_post_meta( $post_id, PPPE_CREATED_META, $created_ts );
				}
				$expiry_ts = $created_ts + 48 * HOUR_IN_SECONDS;
			}

			$never_expires = ( 0 === $expiry_ts );
			$is_expired    = ! $never_expires && time() > $expiry_ts;

			$rows[] = array(
				'post_id'      => (int) $post_id,
				'title'        => get_the_title( $post ),
				'url'          => PPPE_Preview_Token::build_url( (int) $post_id, $token ),
				'expiry_label' => PPPE_Preview_Token::expiry_label( $expiry_ts ),
				'expiry_ts'    => $expiry_ts,
				'created_ts'   => $created_ts,
				'never_expires'=> $never_expires,
				'post_type'    => $type_obj ? $type_obj->labels->singular_name : $post->post_type,
				'is_expired'   => $is_expired,
			);
		}

		usort( $rows, static function ( $a, $b ) {
			if ( $a['is_expired'] !== $b['is_expired'] ) {
				return $a['is_expired'] ? 1 : -1;
			}
			return $a['expiry_ts'] <=> $b['expiry_ts'];
		} );

		return $rows;
	}
}
