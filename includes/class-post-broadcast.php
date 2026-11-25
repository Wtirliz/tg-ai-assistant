<?php
/**
 * "Send to bot" button for posts: a panel in the editor and a link in the posts list.
 *
 * The first click sends the post to all subscribers. Every next click removes the previous
 * message from all chats and sends the current version of the post again.
 *
 * @package TgAi
 */

namespace TgAi;

use WP_Error;
use WP_Post;
use WP_REST_Request;
use WP_REST_Response;

defined( 'ABSPATH' ) || exit;

class Post_Broadcast {

	private const META_SENT_AT = '_tgai_sent_at';
	private const META_COUNT   = '_tgai_sent_count';
	private const NOTICE       = 'tgai_post_notice_';

	public function register(): void {
		add_action( 'rest_api_init', array( $this, 'register_route' ) );

		if ( is_admin() ) {
			add_action( 'add_meta_boxes', array( $this, 'add_meta_box' ), 10, 2 );
			add_filter( 'post_row_actions', array( $this, 'row_action' ), 10, 2 );
			add_filter( 'page_row_actions', array( $this, 'row_action' ), 10, 2 );
			add_action( 'admin_post_tgai_send_post', array( $this, 'handle_row_action' ) );
			add_action( 'admin_notices', array( $this, 'print_notice' ) );
		}
	}

	/**
	 * Post types that get the button (Telegram AI → Settings → News).
	 *
	 * @return string[]
	 */
	public static function post_types(): array {
		return array_values( array_filter( (array) Settings::get( 'send_post_types' ) ) );
	}

	public static function is_enabled_for( WP_Post $post ): bool {
		return in_array( $post->post_type, self::post_types(), true );
	}

	/**
	 * Sends or re-sends a post. Shared by the REST endpoint and the list action.
	 *
	 * @return array{queued:int,deleted:int,cancelled:int,resend:bool}|WP_Error
	 */
	public static function send( int $post_id ) {
		$post = get_post( $post_id );

		if ( ! $post || ! self::is_enabled_for( $post ) ) {
			return new WP_Error( 'tgai_post_type', __( 'Sending is not enabled for this post type.', 'tg-ai-assistant' ) );
		}
		if ( 'publish' !== $post->post_status || '' !== $post->post_password ) {
			return new WP_Error( 'tgai_not_public', __( 'Publish the post first: subscribers must be able to open the link.', 'tg-ai-assistant' ) );
		}
		if ( ! ( new Telegram_Client() )->has_token() ) {
			return new WP_Error( 'tgai_no_token', __( 'Telegram bot token is not set.', 'tg-ai-assistant' ) );
		}

		$resend = (bool) get_post_meta( $post_id, self::META_SENT_AT, true );
		$image  = self::image_path( $post );
		$text   = self::announcement_for( $post, '' !== $image ? Telegram_Client::MAX_CAPTION_LENGTH : Telegram_Client::MAX_MESSAGE_LENGTH );
		$result = ( new Broadcast_Queue() )->resend_post( $post_id, $text, $image );

		update_post_meta( $post_id, self::META_SENT_AT, time() );
		update_post_meta( $post_id, self::META_COUNT, $result['queued'] );

		return $result + array( 'resend' => $resend );
	}

	public static function announcement_for( WP_Post $post, int $limit = Telegram_Client::MAX_MESSAGE_LENGTH ): string {
		$text = self::announcement(
			html_entity_decode( get_the_title( $post ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ),
			$post->post_excerpt ?: strip_shortcodes( $post->post_content ),
			(string) get_permalink( $post ),
			self::price_line( $post ),
			$limit
		);

		/**
		 * Lets themes change the message text, e.g. add stock status or a promo code.
		 *
		 * @param string  $text Message text.
		 * @param WP_Post $post The post being sent.
		 */
		return (string) apply_filters( 'tgai_post_announcement', $text, $post );
	}

	/**
	 * Message in Telegram HTML: bold title, price (for products), an excerpt that keeps links,
	 * bold, italic etc., and a readable link to the post.
	 * When the visible text does not fit $limit (1024 for a photo caption), the excerpt is shortened.
	 */
	public static function announcement( string $title, string $content_html, string $url, string $price = '', int $limit = Telegram_Client::MAX_MESSAGE_LENGTH ): string {
		// Cyrillic slugs come percent-encoded (%d1%82%d0%b5...). Telegram accepts readable
		// Unicode links, so decode the URL for display.
		$url  = Telegram_Html::escape( rawurldecode( $url ) );
		$head = '📰 <b>' . Telegram_Html::escape( $title ) . '</b>' . ( '' !== $price ? "\n💰 " . Telegram_Html::escape( $price ) : '' );

		for ( $words = 40; $words > 0; $words -= 5 ) {
			$excerpt = Telegram_Html::convert( $content_html, $words );
			$body    = $excerpt['html'] . ( $excerpt['truncated'] && '' !== $excerpt['html'] ? '…' : '' );
			$text    = implode( "\n\n", array_filter( array( $head, $body, $url ), 'strlen' ) );

			// Telegram counts the limit on visible text, not on the HTML markup.
			if ( mb_strlen( Telegram_Html::to_text( $text ) ) <= $limit ) {
				return $text;
			}
		}

		return $head . "\n\n" . $url;
	}

	/**
	 * Price of a WooCommerce product as plain text: "1 200 ₴", "1 200 ₴ instead of 1 500 ₴", "from 900 ₴".
	 */
	public static function price_line( WP_Post $post ): string {
		if ( 'product' !== $post->post_type || ! function_exists( 'wc_get_product' ) ) {
			return '';
		}

		$product = wc_get_product( $post );
		if ( ! $product || '' === (string) $product->get_price() ) {
			return '';
		}

		if ( $product->is_type( 'variable' ) ) {
			$min = (float) $product->get_variation_price( 'min', true );
			$max = (float) $product->get_variation_price( 'max', true );
			/* translators: %s: lowest price */
			return $min === $max ? self::money( $min ) : sprintf( __( 'from %s', 'tg-ai-assistant' ), self::money( $min ) );
		}

		$price = (float) wc_get_price_to_display( $product );

		if ( $product->is_on_sale() && '' !== (string) $product->get_regular_price() ) {
			$regular = (float) wc_get_price_to_display( $product, array( 'price' => $product->get_regular_price() ) );
			/* translators: 1: sale price, 2: regular price */
			return sprintf( __( '%1$s instead of %2$s', 'tg-ai-assistant' ), self::money( $price ), self::money( $regular ) );
		}

		return self::money( $price );
	}

	/**
	 * wc_price() returns HTML with entities (&#8372;, &nbsp;): turn it into plain text.
	 */
	private static function money( float $amount ): string {
		$text = html_entity_decode( wp_strip_all_tags( wc_price( $amount ) ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		return trim( str_replace( "\u{00A0}", ' ', $text ) );
	}

	/**
	 * Local file of the image to send: featured image, else the first image in the content,
	 * else the first image of a product gallery. Uses the "large" size to keep uploads small.
	 * Returns '' when there is no suitable image (the post is then sent as text).
	 */
	public static function image_path( WP_Post $post ): string {
		$id = (int) get_post_thumbnail_id( $post );

		if ( ! $id && preg_match( '/wp-image-(\d+)|<!-- wp:image \{[^}]*"id":(\d+)/', $post->post_content, $m ) ) {
			$id = (int) ( $m[1] ?: $m[2] );
		}

		if ( ! $id && 'product' === $post->post_type && function_exists( 'wc_get_product' ) ) {
			$product = wc_get_product( $post );
			$gallery = $product ? $product->get_gallery_image_ids() : array();
			$id      = (int) ( $gallery[0] ?? 0 );
		}

		if ( ! $id ) {
			return '';
		}

		$path  = (string) get_attached_file( $id );
		$large = image_get_intermediate_size( $id, 'large' );
		if ( is_array( $large ) && ! empty( $large['path'] ) ) {
			$path = trailingslashit( wp_get_upload_dir()['basedir'] ) . $large['path'];
		}

		$type = strtolower( (string) pathinfo( $path, PATHINFO_EXTENSION ) );

		// Telegram photos: JPG, PNG or WebP up to 10 MB. Anything else goes out as text.
		if ( ! in_array( $type, array( 'jpg', 'jpeg', 'png', 'webp' ), true ) || ! is_readable( $path ) || filesize( $path ) > 10 * MB_IN_BYTES ) {
			return '';
		}

		return $path;
	}

	/**
	 * Human-readable result for notices and the editor panel.
	 *
	 * @param array{queued:int,deleted:int,cancelled:int,resend:bool} $result
	 */
	public static function result_message( array $result ): string {
		if ( $result['resend'] ) {
			/* translators: 1: removed messages, 2: subscribers */
			return sprintf( __( 'Re-sending: %1$d old messages will be removed, the new version is queued for %2$d subscribers.', 'tg-ai-assistant' ), $result['deleted'], $result['queued'] );
		}
		/* translators: %d: subscribers */
		return sprintf( __( 'Queued for %d subscribers. Delivery takes up to a minute.', 'tg-ai-assistant' ), $result['queued'] );
	}

	// ----- REST: used by the button in the editor -----

	public function register_route(): void {
		register_rest_route(
			Webhook_Controller::NAMESPACE,
			'/posts/(?P<id>\d+)/send',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'rest_send' ),
				'permission_callback' => static fn( WP_REST_Request $request ): bool => current_user_can( 'edit_post', (int) $request['id'] ),
			)
		);
	}

	public function rest_send( WP_REST_Request $request ): WP_REST_Response {
		$result = self::send( (int) $request['id'] );

		if ( is_wp_error( $result ) ) {
			return new WP_REST_Response( array( 'message' => $result->get_error_message() ), 400 );
		}

		return new WP_REST_Response(
			array(
				'message' => self::result_message( $result ),
				'status'  => self::status_text( (int) $request['id'] ),
			)
		);
	}

	// ----- Editor panel -----

	public function add_meta_box( string $post_type, $post ): void {
		if ( ! $post instanceof WP_Post || ! self::is_enabled_for( $post ) ) {
			return;
		}

		add_meta_box( 'tgai-send', __( 'Telegram bot', 'tg-ai-assistant' ), array( $this, 'render_meta_box' ), $post_type, 'side', 'high' );
	}

	public function render_meta_box( WP_Post $post ): void {
		$sent = (bool) get_post_meta( $post->ID, self::META_SENT_AT, true );
		?>
		<p class="tgai-status"><?php echo esc_html( self::status_text( $post->ID ) ); ?></p>
		<button type="button" class="button button-primary tgai-send" data-resend="<?php echo $sent ? '1' : '0'; ?>">
			<?php echo esc_html( $sent ? __( 'Re-send to bot', 'tg-ai-assistant' ) : __( 'Send to bot', 'tg-ai-assistant' ) ); ?>
		</button>
		<p class="description tgai-result" aria-live="polite"></p>
		<?php if ( $sent ) : ?>
			<p class="description"><?php esc_html_e( 'Re-sending removes the previous message from all chats (Telegram allows this within 48 hours) and sends the current version.', 'tg-ai-assistant' ); ?></p>
		<?php endif; ?>
		<script>
		( () => {
			const box = document.getElementById( 'tgai-send' );
			const button = box && box.querySelector( '.tgai-send' );
			if ( ! button ) return;

			button.addEventListener( 'click', async () => {
				const resend = button.dataset.resend === '1';
				if ( resend && ! window.confirm( <?php echo wp_json_encode( __( 'Remove the previous message from all subscribers and send this post again?', 'tg-ai-assistant' ) ); ?> ) ) {
					return;
				}

				const result = box.querySelector( '.tgai-result' );
				button.disabled = true;
				result.textContent = <?php echo wp_json_encode( __( 'Sending…', 'tg-ai-assistant' ) ); ?>;

				try {
					const response = await fetch( <?php echo wp_json_encode( rest_url( Webhook_Controller::NAMESPACE . '/posts/' . $post->ID . '/send' ) ); ?>, {
						method: 'POST',
						headers: { 'X-WP-Nonce': <?php echo wp_json_encode( wp_create_nonce( 'wp_rest' ) ); ?> },
						credentials: 'same-origin',
					} );
					const data = await response.json();
					result.textContent = data.message || '';
					if ( response.ok ) {
						box.querySelector( '.tgai-status' ).textContent = data.status;
						button.dataset.resend = '1';
						button.textContent = <?php echo wp_json_encode( __( 'Re-send to bot', 'tg-ai-assistant' ) ); ?>;
					}
				} catch ( e ) {
					result.textContent = <?php echo wp_json_encode( __( 'Request failed. Check your connection and try again.', 'tg-ai-assistant' ) ); ?>;
				}
				button.disabled = false;
			} );
		} )();
		</script>
		<?php
	}

	public static function status_text( int $post_id ): string {
		$sent_at = (int) get_post_meta( $post_id, self::META_SENT_AT, true );
		if ( ! $sent_at ) {
			return __( 'Not sent to the bot yet.', 'tg-ai-assistant' );
		}

		/* translators: 1: date, 2: subscribers */
		return sprintf(
			__( 'Last sent: %1$s, to %2$d subscribers.', 'tg-ai-assistant' ),
			wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $sent_at ),
			(int) get_post_meta( $post_id, self::META_COUNT, true )
		);
	}

	// ----- Posts list -----

	/**
	 * @param array<string,string> $actions
	 * @return array<string,string>
	 */
	public function row_action( array $actions, WP_Post $post ): array {
		if ( ! self::is_enabled_for( $post ) || 'publish' !== $post->post_status || ! current_user_can( 'edit_post', $post->ID ) ) {
			return $actions;
		}

		$sent  = (bool) get_post_meta( $post->ID, self::META_SENT_AT, true );
		$url   = wp_nonce_url( admin_url( 'admin-post.php?action=tgai_send_post&post=' . $post->ID ), 'tgai_send_post_' . $post->ID );
		$label = $sent ? __( 'Re-send to bot', 'tg-ai-assistant' ) : __( 'Send to bot', 'tg-ai-assistant' );

		$confirm = $sent
			? sprintf( ' onclick="return confirm(%s)"', esc_attr( wp_json_encode( __( 'Remove the previous message from all subscribers and send this post again?', 'tg-ai-assistant' ) ) ) )
			: '';

		$actions['tgai_send'] = sprintf( '<a href="%s"%s>%s</a>', esc_url( $url ), $confirm, esc_html( $label ) );
		return $actions;
	}

	public function handle_row_action(): void {
		$post_id = absint( $_GET['post'] ?? 0 );
		check_admin_referer( 'tgai_send_post_' . $post_id );
		if ( ! current_user_can( 'edit_post', $post_id ) ) {
			wp_die( esc_html__( 'Not allowed.', 'tg-ai-assistant' ) );
		}

		$result = self::send( $post_id );
		set_transient(
			self::NOTICE . get_current_user_id(),
			is_wp_error( $result ) ? array( 'error', $result->get_error_message() ) : array( 'success', self::result_message( $result ) ),
			MINUTE_IN_SECONDS
		);

		wp_safe_redirect( wp_get_referer() ?: admin_url( 'edit.php?post_type=' . get_post_type( $post_id ) ) );
		exit;
	}

	public function print_notice(): void {
		$notice = get_transient( self::NOTICE . get_current_user_id() );
		if ( ! is_array( $notice ) ) {
			return;
		}
		delete_transient( self::NOTICE . get_current_user_id() );
		printf( '<div class="notice notice-%s is-dismissible"><p>%s</p></div>', esc_attr( $notice[0] ), esc_html( $notice[1] ) );
	}
}
