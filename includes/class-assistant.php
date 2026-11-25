<?php
/**
 * AI answers: retrieval from the site + conversation history + Claude.
 *
 * @package TgAi
 */

namespace TgAi;


defined( 'ABSPATH' ) || exit;

class Assistant {

	private const MANAGER_TAG = '/\s*\[\s*MANAGER\s*\]\s*/i';

	public function __construct(
		private ?Llm_Client $llm = null,
		private ?Knowledge_Base $knowledge = null,
		private ?Conversation $conversation = null
	) {
		$this->llm          = $llm ?? new Llm_Client();
		$this->knowledge    = $knowledge ?? new Knowledge_Base();
		$this->conversation = $conversation ?? new Conversation();
	}

	/**
	 * Builds an answer to a user question. Always returns text that can be sent to the user:
	 * on API errors the user gets a friendly message and the details go to the log.
	 */
	/** Set by answer(): the AI decided the client should talk to a human. */
	public bool $needs_manager = false;

	public function answer( int $user_id, string $question ): string {
		$this->needs_manager = false;
		$question            = trim( mb_substr( $question, 0, 2000 ) );

		if ( $this->is_rate_limited( $user_id ) ) {
			return Settings::text( 'rate_limit_message' );
		}

		$history   = $this->conversation->recent( $user_id, (int) Settings::get( 'history_length' ) );
		$documents = $this->knowledge->search( $question );

		// Follow-ups like "give me the link" or "and the price?" have no keywords of their own:
		// search again together with the previous question so the context stays on topic.
		if ( ! $documents ) {
			$previous = self::last_user_message( $history );
			if ( '' !== $previous ) {
				$documents = $this->knowledge->search( $previous . ' ' . $question );
			}
		}

		$system    = $this->build_system_prompt( $documents );
		$history[] = array(
			'role'    => 'user',
			'content' => $question,
		);

		$result = $this->llm->complete( $system, $history );

		if ( is_wp_error( $result ) ) {
			Logger::log( 'assistant_failed', array( 'user_id' => $user_id, 'error' => $result->get_error_message() ) );
			return Settings::text( 'error_message' );
		}

		$text = $result['text'];
		if ( preg_match( self::MANAGER_TAG, $text ) ) {
			$this->needs_manager = true;
			$text                = trim( (string) preg_replace( self::MANAGER_TAG, ' ', $text ) );
		}

		$this->conversation->add( $user_id, 'user', $question );
		$this->conversation->add( $user_id, 'assistant', $text, $result['tokens_in'], $result['tokens_out'] );

		return $text . $this->sources_footer( $documents, $text );
	}

	/**
	 * @param array<int,array{id:int,title:string,url:string,text:string}> $documents
	 */
	public function build_system_prompt( array $documents ): string {
		$parts = array( Settings::system_prompt() );

		$extra = trim( (string) Settings::get( 'extra_context' ) );
		if ( '' !== $extra ) {
			$parts[] = "General information about the company:\n" . $extra;
		}

		$parts[] = "Website context (search results for the user's question):\n<context>\n"
			. Knowledge_Base::to_context( $documents )
			. "\n</context>";

		$parts[] = 'Reply in plain text without Markdown: Telegram shows it as is. When you mention a product or page from the context, add its URL from the context.';

		if ( Settings::handoff_ready() ) {
			$parts[] = 'A human manager is available. If the user needs a personal consultation (choosing an option for their case, a custom price or order, a complaint, something the context does not answer) or asks for a person, end your reply with the tag [MANAGER]. The user will see a "Talk to a manager" button instead of the tag, so do not mention the tag itself.';
		}

		return implode( "\n\n", $parts );
	}

	/**
	 * @param array<int,array{id:int,title:string,url:string,text:string}> $documents
	 */
	private function sources_footer( array $documents, string $answer ): string {
		if ( ! Settings::get( 'show_sources' ) || ! $documents ) {
			return '';
		}

		// Only pages the answer is actually about: a greeting or "I don't know" gets no links.
		$used = array_filter(
			$documents,
			static fn( array $doc ): bool => ( '' !== $doc['title'] && false !== mb_stripos( $answer, $doc['title'] ) ) || str_contains( $answer, untrailingslashit( $doc['url'] ) )
		);
		// ...and not the links the answer already contains.
		$links = array();
		foreach ( array_slice( $used, 0, 3 ) as $doc ) {
			if ( ! str_contains( $answer, untrailingslashit( $doc['url'] ) ) ) {
				$links[] = '• ' . $doc['title'] . ' — ' . $doc['url'];
			}
		}

		return $links ? "\n\n" . Settings::text( 'sources_title' ) . "\n" . implode( "\n", $links ) : '';
	}

	/**
	 * @param array<int,array{role:string,content:string}> $history
	 */
	private static function last_user_message( array $history ): string {
		for ( $i = count( $history ) - 1; $i >= 0; $i-- ) {
			if ( 'user' === ( $history[ $i ]['role'] ?? '' ) ) {
				return (string) $history[ $i ]['content'];
			}
		}
		return '';
	}

	/**
	 * Simple per-user limit to protect the API budget from spam.
	 */
	private function is_rate_limited( int $user_id ): bool {
		$limit = (int) Settings::get( 'rate_limit_per_hour' );
		if ( $limit <= 0 || Settings::is_admin( $user_id ) ) {
			return false;
		}

		$key   = 'tgai_rl_' . $user_id;
		$count = (int) get_transient( $key );
		if ( $count >= $limit ) {
			return true;
		}

		set_transient( $key, $count + 1, HOUR_IN_SECONDS );
		return false;
	}

	/**
	 * Light Markdown → Telegram HTML: models often add **bold** and [text](url) despite the prompt.
	 */
	public static function to_html( string $text ): string {
		$html = htmlspecialchars( $text, ENT_NOQUOTES, 'UTF-8' );
		$html = (string) preg_replace_callback(
			'/\[([^\]\n]+)\]\((https?:\/\/[^\s)]+)\)/u',
			static fn( array $m ): string => '<a href="' . str_replace( '"', '&quot;', $m[2] ) . '">' . $m[1] . '</a>',
			$html
		);
		$html = (string) preg_replace( '/\*\*(?=\S)(.+?)(?<=\S)\*\*/su', '<b>$1</b>', $html );
		$html = (string) preg_replace( '/^#{1,6}\s+(.+)$/mu', '<b>$1</b>', $html );
		return $html;
	}

	public static function strip_markdown( string $text ): string {
		$text = (string) preg_replace( '/\[([^\]\n]+)\]\((https?:\/\/[^\s)]+)\)/u', '$1 ($2)', $text );
		$text = str_replace( '**', '', $text );
		return (string) preg_replace( '/^#{1,6}\s+/mu', '', $text );
	}
}
