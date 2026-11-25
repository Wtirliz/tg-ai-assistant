<?php
/**
 * Lightweight retrieval (RAG without a vector database): finds site content relevant to a question
 * with keyword search over WordPress posts and builds a context block for the model.
 *
 * @package TgAi
 */

namespace TgAi;

use WP_Query;

defined( 'ABSPATH' ) || exit;

class Knowledge_Base {

	private const MAX_KEYWORDS    = 6;
	private const DOC_CHAR_LIMIT  = 1500;

	/** Common words that carry no meaning for search (English + Ukrainian). */
	private const STOPWORDS = array(
		'the', 'and', 'for', 'are', 'you', 'your', 'what', 'how', 'can', 'with', 'about', 'have', 'does', 'this', 'that', 'from', 'where', 'when', 'which', 'there', 'their', 'will', 'would', 'could', 'please',
		'як', 'що', 'чи', 'де', 'коли', 'який', 'яка', 'яке', 'які', 'для', 'про', 'вас', 'ваш', 'ваша', 'ваші', 'мені', 'можна', 'скільки', 'буде', 'або', 'також', 'тому', 'якщо', 'цей', 'ця', 'це', 'ці', 'хочу', 'треба', 'потрібно', 'будь', 'ласка',
	);

	/**
	 * @return array<int,array{id:int,title:string,url:string,text:string}>
	 */
	public function search( string $question, ?int $limit = null ): array {
		$limit      = $limit ?? max( 1, (int) Settings::get( 'kb_max_docs' ) );
		$post_types = array_values( array_filter( (array) Settings::get( 'kb_post_types' ) ) );
		if ( ! $post_types ) {
			return array();
		}

		$keywords = self::keywords( $question );
		$catalog  = in_array( 'product', $post_types, true ) && self::is_catalog_question( $question );
		if ( ! $keywords && ! $catalog ) {
			return array();
		}

		// Score every candidate post by how many keywords it matches; a match in the title counts more.
		$scores = array();
		foreach ( $keywords as $keyword ) {
			$query = new WP_Query(
				array(
					's'                => $keyword,
					'post_type'        => $post_types,
					'post_status'      => 'publish',
					'posts_per_page'   => 20,
					'fields'           => 'ids',
					'no_found_rows'    => true,
					'suppress_filters' => false,
				)
			);

			foreach ( $query->posts as $post_id ) {
				$post_id            = (int) $post_id;
				$scores[ $post_id ] = ( $scores[ $post_id ] ?? 0 ) + 1;
				if ( false !== mb_stripos( get_the_title( $post_id ), $keyword ) ) {
					$scores[ $post_id ] += 2;
				}
			}
		}

		arsort( $scores );
		$documents = array();

		// "What products do you have?" matches no product by keyword, so give the model the catalog itself.
		if ( $catalog ) {
			$list = self::catalog_document();
			if ( $list ) {
				$documents[] = $list;
				--$limit;
			}
		}

		foreach ( array_slice( array_keys( $scores ), 0, max( 0, $limit ) ) as $post_id ) {
			$documents[] = array(
				'id'    => $post_id,
				'title' => wp_specialchars_decode( get_the_title( $post_id ), ENT_QUOTES ),
				'url'   => (string) get_permalink( $post_id ),
				'text'  => self::post_text( $post_id ),
			);
		}

		/**
		 * Lets themes/plugins add or replace documents (ACF fields, WooCommerce products, FAQ...).
		 *
		 * @param array  $documents Found documents.
		 * @param string $question  User question.
		 */
		return (array) apply_filters( 'tgai_knowledge_documents', $documents, $question );
	}

	/**
	 * Formats documents as a context block for the system prompt.
	 *
	 * @param array<int,array{id:int,title:string,url:string,text:string}> $documents
	 */
	public static function to_context( array $documents ): string {
		if ( ! $documents ) {
			return 'No relevant pages were found on the website for this question.';
		}

		$blocks = array();
		foreach ( $documents as $i => $doc ) {
			$blocks[] = sprintf( "[%d] %s\nURL: %s\n%s", $i + 1, $doc['title'], $doc['url'], $doc['text'] );
		}

		return implode( "\n\n---\n\n", $blocks );
	}

	/**
	 * Splits a question into search keywords. Long words are cut to a stem so that
	 * a LIKE search also matches other word forms ("вікна", "вікнами" → "вікн").
	 *
	 * @return string[]
	 */
	public static function keywords( string $question ): array {
		$words = preg_split( '/[^\p{L}\p{N}]+/u', mb_strtolower( $question ), -1, PREG_SPLIT_NO_EMPTY );
		$found = array();

		foreach ( (array) $words as $word ) {
			$length = mb_strlen( $word );
			if ( $length < 3 || in_array( $word, self::STOPWORDS, true ) ) {
				continue;
			}
			$stem = $length >= 6 ? mb_substr( $word, 0, $length - 2 ) : $word;
			$found[ $stem ] = $length;
		}

		// Longer words are usually more specific, so search them first.
		arsort( $found );
		return array_slice( array_map( 'strval', array_keys( $found ) ), 0, self::MAX_KEYWORDS );
	}

	/**
	 * Questions about the assortment or prices in general ("які товари є?", "what do you sell?").
	 */
	public static function is_catalog_question( string $question ): bool {
		return (bool) preg_match( '/товар|продукт|продукц|каталог|асортимент|ціна|ціни|цін[уиі]|вартіст|кошту|купит|продаєте|продаете|товары|цена|цены|product|catalog|price|sell|shop|buy/iu', $question );
	}

	/**
	 * One document listing published products with prices, so the model can answer
	 * "what products are there" without inventing anything.
	 *
	 * @return array{id:int,title:string,url:string,text:string}|null
	 */
	private static function catalog_document(): ?array {
		$ids = get_posts(
			array(
				'post_type'      => 'product',
				'post_status'    => 'publish',
				'posts_per_page' => (int) apply_filters( 'tgai_catalog_limit', 30 ),
				'fields'         => 'ids',
				'orderby'        => 'menu_order date',
				'order'          => 'ASC',
			)
		);
		if ( ! $ids ) {
			return null;
		}

		$lines = array();
		foreach ( $ids as $id ) {
			$post    = get_post( (int) $id );
			$price   = $post ? Post_Broadcast::price_line( $post ) : '';
			$lines[] = '- ' . wp_specialchars_decode( get_the_title( (int) $id ), ENT_QUOTES )
				. ( '' !== $price ? ' — ' . $price : '' )
				. ' — ' . get_permalink( (int) $id );
		}

		$shop_id = function_exists( 'wc_get_page_id' ) ? (int) wc_get_page_id( 'shop' ) : 0;
		$shop    = $shop_id > 0 ? (string) get_permalink( $shop_id ) : home_url( '/' );
		$title   = $shop_id > 0 ? wp_specialchars_decode( get_the_title( $shop_id ), ENT_QUOTES ) : 'Shop';

		return array(
			'id'    => 0,
			'title' => $title,
			'url'   => $shop,
			'text'  => "Products available on the website:\n" . implode( "\n", $lines ),
		);
	}

	private static function post_text( int $post_id ): string {
		$post = get_post( $post_id );
		if ( ! $post ) {
			return '';
		}

		$price = Post_Broadcast::price_line( $post );
		$text  = ( '' !== $price ? 'Price: ' . $price . "\n" : '' ) . self::plain_text( ( $post->post_excerpt ? $post->post_excerpt . "\n" : '' ) . strip_shortcodes( $post->post_content ) );

		if ( mb_strlen( $text ) > self::DOC_CHAR_LIMIT ) {
			$text = mb_substr( $text, 0, self::DOC_CHAR_LIMIT ) . '…';
		}

		return $text;
	}

	/**
	 * Block editor HTML → readable plain text.
	 *
	 * Block tags are removed without adding spaces, so "<p>One</p><h2>Two</h2>" would become
	 * "OneTwo". We put a line break after every block-level element first, then strip tags and
	 * decode entities (&hellip;, &nbsp;, &#8217; ...).
	 */
	public static function plain_text( string $html ): string {
		$html = (string) preg_replace( '/<!--.*?-->/s', '', $html );
		$html = (string) preg_replace( '#<br\s*/?>|</(p|h[1-6]|li|div|blockquote|figcaption|pre|td|th|tr|summary|details|figure|ul|ol|table)>#i', "$0\n", $html );
		$text = html_entity_decode( wp_strip_all_tags( $html, false ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$text = str_replace( "\u{00A0}", ' ', $text );
		$text = (string) preg_replace( '/[ \t]+/u', ' ', $text );
		$text = (string) preg_replace( '/ *\n */u', "\n", $text );
		$text = (string) preg_replace( '/\n{3,}/', "\n\n", $text );

		return trim( $text );
	}
}
