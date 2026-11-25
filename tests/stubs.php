<?php
// Minimal WordPress stubs to unit-test plugin logic without a database.
if ( 'cli' !== PHP_SAPI ) {
	exit;
}
define( 'ABSPATH', __DIR__ . '/' );
define( 'MINUTE_IN_SECONDS', 60 );
define( 'HOUR_IN_SECONDS', 3600 );
define( 'DAY_IN_SECONDS', 86400 );
define( 'WEEK_IN_SECONDS', 604800 );
define( 'MB_IN_BYTES', 1048576 );
define( 'ARRAY_A', 'ARRAY_A' );
define( 'TGAI_DIR', dirname( __DIR__ ) . '/' );
define( 'TGAI_FILE', dirname( __DIR__ ) . '/tg-ai-assistant.php' );

$GLOBALS['options']    = array();
$GLOBALS['transients'] = array();
$GLOBALS['http']       = array();

class WP_Error {
	public function __construct( public $code = '', public $message = '', public $data = array() ) {}
	public function get_error_message() { return $this->message; }
	public function get_error_data() { return $this->data; }
}
function is_wp_error( $x ) { return $x instanceof WP_Error; }
function __( $s ) { return $s; }
function get_option( $k, $d = false ) { return $GLOBALS['options'][ $k ] ?? $d; }
function update_option( $k, $v ) { $GLOBALS['options'][ $k ] = $v; return true; }
function wp_parse_args( $a, $d ) { return array_merge( $d, $a ); }
function home_url( $p = '' ) { return 'https://example.com' . $p; }
function get_bloginfo() { return 'Demo Site'; }
function wp_specialchars_decode( $s ) { return $s; }
function get_transient( $k ) { return $GLOBALS['transients'][ $k ] ?? false; }
function set_transient( $k, $v ) { $GLOBALS['transients'][ $k ] = $v; return true; }
function delete_transient( $k ) { unset( $GLOBALS['transients'][ $k ] ); }
function wp_json_encode( $d, $f = 0 ) { return json_encode( $d, $f ); }
function wp_strip_all_tags( $s, $b = false ) { return trim( strip_tags( preg_replace( '@<(script|style)[^>]*?>.*?</\\1>@si', '', $s ) ) ); }
function wp_trim_words( $t, $n = 55, $more = '&hellip;' ) { $w = preg_split( '/[\n\r\t ]+/u', trim( $t ), -1, PREG_SPLIT_NO_EMPTY ); return count( $w ) > $n ? implode( ' ', array_slice( $w, 0, $n ) ) . $more : implode( ' ', $w ); }
$GLOBALS['cron'] = array();
function wp_next_scheduled( $h ) { return $GLOBALS['cron'][ $h ] ?? false; }
function wp_schedule_single_event( $t, $h ) { $GLOBALS['cron'][ $h ] = $t; return true; }
function untrailingslashit( $s ) { return rtrim( $s, '/\\' ); }
function apply_filters( $h, $v ) { return $v; }
function wp_generate_password() { return 'secret'; }
function wp_generate_uuid4() { return 'uuid'; }
function wp_remote_post( $url, $args ) {
	$GLOBALS['http'][] = array( 'url' => $url, 'body' => json_decode( $args['body'], true ), 'headers' => $args['headers'] );
	if ( str_contains( $url, '/chat/completions' ) ) {
		return $GLOBALS['openai_response'] ?? array( 'code' => 200, 'body' => json_encode( array( 'choices' => array( array( 'message' => array( 'content' => "<think>hmm</think>\nWe build websites." ) ) ), 'usage' => array( 'prompt_tokens' => 12, 'completion_tokens' => 4 ) ) ) );
	}
	if ( str_contains( $url, 'anthropic' ) ) {
		return array( 'code' => 200, 'body' => json_encode( array( 'content' => array( array( 'type' => 'text', 'text' => $GLOBALS['anthropic_text'] ?? 'We build websites, see our Services page.' ) ), 'usage' => array( 'input_tokens' => 10, 'output_tokens' => 5 ) ) ) );
	}
	return array( 'code' => 200, 'body' => json_encode( array( 'ok' => true, 'result' => array( 'message_id' => 1 ) ) ) );
}
function wp_remote_retrieve_response_code( $r ) { return $r['code']; }
function wp_remote_retrieve_body( $r ) { return $r['body']; }

require TGAI_DIR . 'includes/class-settings.php';
require TGAI_DIR . 'includes/class-logger.php';
foreach ( glob( TGAI_DIR . 'includes/class-*.php' ) as $f ) { require_once $f; }

function esc_html( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES, 'UTF-8' ); }
function esc_html__( $s, $d = '' ) { return esc_html( $s ); }
define( 'MONTH_IN_SECONDS', 2592000 );
function sanitize_text_field( $s ) { return trim( preg_replace( '/\s+/', ' ', strip_tags( (string) $s ) ) ); }
function sanitize_textarea_field( $s ) { return trim( strip_tags( (string) $s ) ); }
function esc_url_raw( $u, $p = null ) { return preg_match( '#^(https?|tg)://#', (string) $u ) ? (string) $u : ''; }
function wp_kses( $s, $allowed ) { return strip_tags( (string) $s, '<' . implode( '><', array_keys( $allowed ) ) . '>' ); }
function wp_rand() { return mt_rand(); }
function get_attached_file( $id ) { return $GLOBALS['attachments'][ $id ] ?? ''; }
function wp_basename( $p ) { return basename( (string) $p ); }
function delete_option( $k ) { unset( $GLOBALS['options'][ $k ] ); return true; }
