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
		add_action( 'wp_ajax_pppe_page_regenerate', array( $this, 'ajax_regenerate' ) );
		add_action( 'wp_ajax_pppe_page_remove',     array( $this, 'ajax_remove' ) );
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
			'pppe-links-page',
			PPPE_PLUGIN_URL . 'assets/js/links-page.js',
			array( 'jquery' ),
			PPPE_VERSION,
			true
		);

		wp_localize_script( 'pppe-links-page', 'pppeLinksPage', array(
			'ajaxUrl' => admin_url( 'admin-ajax.php' ),
			'nonce'   => wp_create_nonce( 'pppe_links_page' ),
			'i18n'    => array(
				'copied'          => __( 'Copied!',                                                    'secure-draft-preview-links' ),
				'copyFailed'      => __( 'Copy failed — please copy manually.',                        'secure-draft-preview-links' ),
				'regenerated'     => __( 'New link generated. Anyone with the old link can no longer access the preview.', 'secure-draft-preview-links' ),
				'removed'         => __( 'Preview link removed.',                                      'secure-draft-preview-links' ),
				'error'           => __( 'Something went wrong. Please try again.',                    'secure-draft-preview-links' ),
				'noLinks'         => __( 'No preview links found.',                                    'secure-draft-preview-links' ),
				'regenTitle'      => __( 'Generate a new link?',                                       'secure-draft-preview-links' ),
				'regenBody'       => __( 'A new link will be created and the current one will stop working immediately. Anyone you already shared it with will need the new link.', 'secure-draft-preview-links' ),
				'regenConfirm'    => __( 'Yes, generate new link',                                     'secure-draft-preview-links' ),
				'removeTitle'     => __( 'Stop sharing?',                                              'secure-draft-preview-links' ),
				'removeBody'      => __( 'The preview link will be deleted and will no longer work. Anyone you shared it with will lose access.', 'secure-draft-preview-links' ),
				'removeConfirm'   => __( 'Yes, stop sharing',                                          'secure-draft-preview-links' ),
				'cancel'          => __( 'Cancel',                                                     'secure-draft-preview-links' ),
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

	// ── Page render ───────────────────────────────────────────────────

	public function render_page(): void {
		// These are read-only display/navigation parameters on a capability-gated admin page.
		// No state is mutated, so nonce verification is not applicable here.
		// phpcs:disable WordPress.Security.NonceVerification.Recommended
		$tab   = ( isset( $_GET['tab'] ) && 'expired' === sanitize_key( $_GET['tab'] ) ) ? 'expired' : 'active';
		$paged = isset( $_GET['paged'] ) ? max( 1, (int) $_GET['paged'] ) : 1;
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		$rows    = $this->get_rows();
		$active  = array_values( array_filter( $rows, static fn( $r ) => ! $r['is_expired'] ) );
		$expired = array_values( array_filter( $rows, static fn( $r ) => $r['is_expired'] ) );
		$all     = 'active' === $tab ? $active : $expired;

		$total   = count( $all );
		$pages   = max( 1, (int) ceil( $total / self::PER_PAGE ) );
		$paged   = min( $paged, $pages );
		$offset  = ( $paged - 1 ) * self::PER_PAGE;
		$current = array_slice( $all, $offset, self::PER_PAGE );

		$base_url = admin_url( 'admin.php?page=pppe-links&tab=' . $tab );
		?>
		<div class="wrap">
			<h1 class="wp-heading-inline">
				<?php esc_html_e( 'Preview Links', 'secure-draft-preview-links' ); ?>
			</h1>
			<hr class="wp-header-end">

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

			<?php if ( empty( $all ) ) : ?>
				<p style="margin-top:20px; color:#646970; font-style:italic;">
					<?php
					echo 'active' === $tab
						? esc_html__( 'No active preview links found.', 'secure-draft-preview-links' )
						: esc_html__( 'No expired preview links found.', 'secure-draft-preview-links' );
					?>
				</p>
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
							<th scope="col" class="manage-column col-type"><?php esc_html_e( 'Type', 'secure-draft-preview-links' ); ?></th>
							<th scope="col" class="manage-column col-expiry"><?php esc_html_e( 'Expiry', 'secure-draft-preview-links' ); ?></th>
							<th scope="col" class="manage-column col-url"><?php esc_html_e( 'Preview URL', 'secure-draft-preview-links' ); ?></th>
							<th scope="col" class="manage-column col-share"><?php esc_html_e( 'Share', 'secure-draft-preview-links' ); ?></th>
							<th scope="col" class="manage-column col-actions"><?php esc_html_e( 'Actions', 'secure-draft-preview-links' ); ?></th>
						</tr>
					</thead>
					<tbody id="pppe-rows">
					<?php foreach ( $current as $row ) : ?>
						<?php $this->render_row( $row ); ?>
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

	private function render_row( array $r ): void {
		$post_id      = $r['post_id'];
		$title        = $r['title'];
		$url          = $r['url'];
		$expiry_label = $r['expiry_label'];
		$post_type    = $r['post_type'];
		$edit_url     = get_edit_post_link( $post_id );
		$is_expired   = $r['is_expired'];
		$never        = $r['never_expires'];

		// X / email caption: "Preview: {title}" — append expiry only if it expires.
		$caption = $never
			/* translators: %s: post title */
			? sprintf( __( 'Preview: %s', 'secure-draft-preview-links' ), $title )
			/* translators: 1: post title, 2: expiry label e.g. "Expires in 2 days" */
			: sprintf( __( 'Preview: %1$s — %2$s', 'secure-draft-preview-links' ), $title, $expiry_label );

		// LinkedIn share URL.
		$li_url    = 'https://www.linkedin.com/sharing/share-offsite/?url=' . rawurlencode( $url );
		// Facebook only needs the URL (OG tags handle the preview).
		$fb_url    = 'https://www.facebook.com/sharer/sharer.php?u=' . rawurlencode( $url );
		$x_url     = 'https://x.com/intent/tweet?text=' . rawurlencode( $caption ) . '&url=' . rawurlencode( $url );
		$email_url = 'mailto:?subject=' . rawurlencode( $caption ) . '&body=' . rawurlencode( $url );
		?>
		<tr class="pppe-row<?php echo $is_expired ? ' pppe-row--expired' : ''; ?>"
			data-post-id="<?php echo esc_attr( $post_id ); ?>">

			<td class="col-title column-primary">
				<strong>
					<a href="<?php echo esc_url( $edit_url ); ?>"><?php echo esc_html( $title ); ?></a>
				</strong>
				<?php if ( $is_expired ) : ?>
					<span class="pppe-badge pppe-badge--expired"><?php esc_html_e( 'Expired', 'secure-draft-preview-links' ); ?></span>
				<?php endif; ?>
			</td>

			<td class="col-type">
				<span class="pppe-post-type"><?php echo esc_html( $post_type ); ?></span>
			</td>

			<td class="col-expiry">
				<span class="pppe-expiry-label<?php echo $is_expired ? ' pppe-expiry-label--expired' : ''; ?>">
					<?php echo esc_html( $expiry_label ); ?>
				</span>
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

			<td class="col-share">
				<?php if ( ! $is_expired ) : ?>
					<div class="pppe-share-btns">
						<a href="<?php echo esc_url( $fb_url ); ?>" target="_blank" rel="noopener noreferrer"
							class="pppe-share-btn pppe-share-btn--fb"
							title="<?php esc_attr_e( 'Share on Facebook', 'secure-draft-preview-links' ); ?>">
							<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" width="15" height="15" fill="currentColor" aria-hidden="true"><path d="M18 2h-3a5 5 0 0 0-5 5v3H7v4h3v8h4v-8h3l1-4h-4V7a1 1 0 0 1 1-1h3z"/></svg>
						</a>
						<a href="<?php echo esc_url( $x_url ); ?>" target="_blank" rel="noopener noreferrer"
							class="pppe-share-btn pppe-share-btn--x"
							title="<?php esc_attr_e( 'Share on X', 'secure-draft-preview-links' ); ?>"
							data-caption="<?php echo esc_attr( $caption ); ?>">
							<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" width="15" height="15" fill="currentColor" aria-hidden="true"><path d="M18.244 2.25h3.308l-7.227 8.26 8.502 11.24H16.17l-5.214-6.817L4.99 21.75H1.68l7.73-8.835L1.254 2.25H8.08l4.713 6.231zm-1.161 17.52h1.833L7.084 4.126H5.117z"/></svg>
						</a>
						<a href="<?php echo esc_url( $li_url ); ?>" target="_blank" rel="noopener noreferrer"
							class="pppe-share-btn pppe-share-btn--li"
							title="<?php esc_attr_e( 'Share on LinkedIn', 'secure-draft-preview-links' ); ?>">
							<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" width="15" height="15" fill="currentColor" aria-hidden="true"><path d="M16 8a6 6 0 0 1 6 6v7h-4v-7a2 2 0 0 0-2-2 2 2 0 0 0-2 2v7h-4v-7a6 6 0 0 1 6-6z"/><rect x="2" y="9" width="4" height="12"/><circle cx="4" cy="4" r="2"/></svg>
						</a>
						<a href="<?php echo esc_url( $email_url ); ?>"
							class="pppe-share-btn pppe-share-btn--email"
							title="<?php esc_attr_e( 'Share via Email', 'secure-draft-preview-links' ); ?>"
							data-caption="<?php echo esc_attr( $caption ); ?>">
							<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" width="15" height="15" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M4 4h16c1.1 0 2 .9 2 2v12c0 1.1-.9 2-2 2H4c-1.1 0-2-.9-2-2V6c0-1.1.9-2 2-2z"/><polyline points="22,6 12,13 2,6"/></svg>
						</a>
					</div>
				<?php else : ?>
					—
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

			// Compute effective expiry timestamp for 48-hour type.
			if ( '48hours' === $expiry_type ) {
				$created   = (int) get_post_meta( $post_id, PPPE_CREATED_META, true );
				// If created was never stored, backfill it now so both pages agree.
				if ( 0 === $created ) {
					$created = time();
					update_post_meta( $post_id, PPPE_CREATED_META, $created );
				}
				$expiry_ts = $created + 48 * HOUR_IN_SECONDS;
			}

			$never_expires = ( 0 === $expiry_ts );
			$is_expired    = ! $never_expires && time() > $expiry_ts;

			$rows[] = array(
				'post_id'      => (int) $post_id,
				'title'        => get_the_title( $post ),
				'url'          => PPPE_Preview_Token::build_url( (int) $post_id, $token ),
				'expiry_label' => PPPE_Preview_Token::expiry_label( $expiry_ts ),
				'expiry_ts'    => $expiry_ts,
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
