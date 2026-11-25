<?php
/**
 * Converts post HTML to the small HTML subset Telegram understands (parse_mode=HTML).
 *
 * Keeps bold, italic, underline, strikethrough, inline code and links. Everything else becomes
 * plain text with line breaks between blocks. The result is cut after a number of words, and
 * because the output is built from a DOM tree, cutting never leaves a tag unclosed.
 *
 * @package TgAi
 */

namespace TgAi;

use DOMDocument;
use DOMElement;
use DOMNode;

defined( 'ABSPATH' ) || exit;

class Telegram_Html {

	/** HTML tag → Telegram tag. */
	private const INLINE = array(
		'b'      => 'b',
		'strong' => 'b',
		'i'      => 'i',
		'em'     => 'i',
		'u'      => 'u',
		'ins'    => 'u',
		's'      => 's',
		'strike' => 's',
		'del'    => 's',
		'code'   => 'code',
	);

	private const BLOCK = array( 'p', 'div', 'section', 'article', 'header', 'footer', 'blockquote', 'pre', 'figure', 'figcaption', 'ul', 'ol', 'table', 'tr', 'details', 'summary', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6' );

	private const SKIP = array( 'script', 'style', 'noscript', 'svg', 'img', 'iframe', 'video', 'audio', 'form', 'button', 'input', 'select', 'textarea', 'template' );

	private int $words_left = 0;
	private bool $truncated = false;

	/**
	 * @return array{html:string,text:string,truncated:bool}
	 */
	public static function convert( string $html, int $max_words = PHP_INT_MAX ): array {
		$converter             = new self();
		$converter->words_left = $max_words;

		$html = (string) preg_replace( '/<!--.*?-->/s', '', $html );
		if ( '' === trim( $html ) ) {
			return array( 'html' => '', 'text' => '', 'truncated' => false );
		}

		// Without the DOM extension: plain escaped text, cut by words.
		if ( ! class_exists( DOMDocument::class ) ) {
			$words = preg_split( '/\s+/u', Knowledge_Base::plain_text( $html ), -1, PREG_SPLIT_NO_EMPTY ) ?: array();
			$text  = implode( ' ', array_slice( $words, 0, $max_words ) );
			return array( 'html' => self::escape( $text ), 'text' => $text, 'truncated' => count( $words ) > $max_words );
		}

		$dom      = new DOMDocument();
		$previous = libxml_use_internal_errors( true );
		$dom->loadHTML( '<?xml encoding="UTF-8"><div id="tgai-root">' . $html . '</div>', LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD | LIBXML_NONET );
		libxml_clear_errors();
		libxml_use_internal_errors( $previous );

		$root   = $dom->getElementById( 'tgai-root' ) ?? $dom->documentElement;
		$output = $root ? $converter->children( $root ) : '';

		$output = (string) preg_replace( '/[ \t]+/u', ' ', $output );
		$output = (string) preg_replace( '/ *\n */u', "\n", $output );
		$output = trim( (string) preg_replace( '/\n{3,}/', "\n\n", $output ) );

		return array(
			'html'      => $output,
			'text'      => self::to_text( $output ),
			'truncated' => $converter->truncated,
		);
	}

	/**
	 * Visible text of Telegram HTML: this is what Telegram counts against its length limits.
	 */
	public static function to_text( string $html ): string {
		return html_entity_decode( strip_tags( $html ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
	}

	public static function escape( string $text ): string {
		return htmlspecialchars( $text, ENT_NOQUOTES | ENT_SUBSTITUTE, 'UTF-8' );
	}

	private function children( DOMNode $node ): string {
		$out = '';
		foreach ( $node->childNodes as $child ) {
			$out .= $this->node( $child );
		}
		return $out;
	}

	private function node( DOMNode $node ): string {
		if ( XML_TEXT_NODE === $node->nodeType ) {
			return $this->text( (string) $node->nodeValue );
		}
		if ( ! $node instanceof DOMElement ) {
			return '';
		}
		if ( $this->words_left <= 0 ) {
			// Anything after the cut point with visible words means the text was shortened.
			$this->truncated = $this->truncated || '' !== trim( (string) $node->textContent );
			return '';
		}

		$tag = strtolower( $node->tagName );

		if ( in_array( $tag, self::SKIP, true ) ) {
			return '';
		}
		if ( 'br' === $tag ) {
			return "\n";
		}

		$inner = $this->children( $node );

		if ( isset( self::INLINE[ $tag ] ) ) {
			return $this->wrap( self::INLINE[ $tag ], $inner );
		}
		if ( 'a' === $tag ) {
			$href = self::safe_url( (string) $node->getAttribute( 'href' ) );
			return '' !== $href && '' !== trim( $inner )
				? '<a href="' . htmlspecialchars( $href, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8' ) . '">' . $inner . '</a>'
				: $inner;
		}
		if ( 'li' === $tag ) {
			return '' !== trim( $inner ) ? '• ' . trim( $inner ) . "\n" : '';
		}
		if ( in_array( $tag, array( 'h1', 'h2', 'h3', 'h4', 'h5', 'h6' ), true ) ) {
			return "\n" . $this->wrap( 'b', trim( $inner ) ) . "\n";
		}
		if ( in_array( $tag, array( 'td', 'th' ), true ) ) {
			return $inner . ' ';
		}
		if ( in_array( $tag, self::BLOCK, true ) ) {
			return "\n" . $inner . "\n";
		}

		return $inner;
	}

	private function text( string $text ): string {
		$text = (string) preg_replace( '/\s+/u', ' ', $text );
		if ( '' === trim( $text ) ) {
			return $text;
		}
		if ( $this->words_left <= 0 ) {
			$this->truncated = true;
			return '';
		}

		// Keep the original spacing, count only words.
		$parts = preg_split( '/(\s+)/u', $text, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY ) ?: array();
		$out   = '';
		foreach ( $parts as $part ) {
			if ( '' === trim( $part ) ) {
				$out .= $part;
				continue;
			}
			if ( $this->words_left <= 0 ) {
				$this->truncated = true;
				break;
			}
			$out .= $part;
			--$this->words_left;
		}

		return self::escape( $out );
	}

	private function wrap( string $tag, string $inner ): string {
		if ( '' === trim( $inner ) ) {
			return $inner;
		}
		// Keep surrounding spaces outside the tag: "<b> word</b>" looks odd in Telegram.
		preg_match( '/^(\s*)(.*?)(\s*)$/su', $inner, $m );
		return $m[1] . "<{$tag}>" . $m[2] . "</{$tag}>" . $m[3];
	}

	/**
	 * Only http(s) and mailto links; relative links become absolute.
	 */
	public static function safe_url( string $href ): string {
		$href = trim( html_entity_decode( $href, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
		if ( '' === $href || '#' === $href[0] ) {
			return '';
		}
		if ( str_starts_with( $href, '//' ) ) {
			return 'https:' . $href;
		}
		if ( '/' === $href[0] ) {
			return home_url( $href );
		}
		return preg_match( '#^(https?:|mailto:)#i', $href ) ? $href : '';
	}
}
