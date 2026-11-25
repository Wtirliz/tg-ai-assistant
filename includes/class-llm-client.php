<?php
/**
 * LLM client with two backends:
 * - "anthropic": Anthropic Messages API (Claude);
 * - "openai": any OpenAI-compatible Chat Completions API — Groq, Google Gemini, OpenRouter,
 *   a local Ollama. Only the base URL, key and model differ.
 *
 * @package TgAi
 */

namespace TgAi;

use WP_Error;

defined( 'ABSPATH' ) || exit;

class Llm_Client {

	private const ENDPOINT    = 'https://api.anthropic.com/v1/messages';
	private const API_VERSION = '2023-06-01';

	private string $api_key;
	private string $model;
	private int $max_tokens;
	private string $provider;
	private string $base_url;

	public function __construct( ?string $api_key = null, ?string $model = null, ?int $max_tokens = null, ?string $provider = null, ?string $base_url = null ) {
		$this->provider   = $provider ?? Settings::provider();
		$this->api_key    = $api_key ?? Settings::api_key();
		$this->model      = $model ?? Settings::active_model();
		$this->max_tokens = $max_tokens ?? max( 100, (int) Settings::get( 'max_tokens' ) );
		$this->base_url   = untrailingslashit( $base_url ?? (string) Settings::get( 'openai_base_url' ) );
	}

	/**
	 * Sends a conversation to Claude.
	 *
	 * @param string                                          $system   System prompt.
	 * @param array<int,array{role:string,content:string}>    $messages Alternating user/assistant messages, last one from the user.
	 * @return array{text:string,tokens_in:int,tokens_out:int}|WP_Error
	 */
	public function complete( string $system, array $messages ) {
		if ( '' === $this->api_key ) {
			return new WP_Error( 'tgai_no_api_key', __( 'AI API key is not set.', 'tg-ai-assistant' ) );
		}

		return 'openai' === $this->provider
			? $this->complete_openai( $system, $messages )
			: $this->complete_anthropic( $system, $messages );
	}

	/**
	 * @param array<int,array{role:string,content:string}> $messages
	 * @return array{text:string,tokens_in:int,tokens_out:int}|WP_Error
	 */
	private function complete_anthropic( string $system, array $messages ) {
		$response = wp_remote_post(
			self::ENDPOINT,
			array(
				'timeout' => 45,
				'headers' => array(
					'x-api-key'         => $this->api_key,
					'anthropic-version' => self::API_VERSION,
					'content-type'      => 'application/json',
				),
				'body'    => wp_json_encode(
					array(
						'model'      => $this->model,
						'max_tokens' => $this->max_tokens,
						'system'     => $system,
						'messages'   => self::normalize_messages( $messages ),
					)
				),
			)
		);

		if ( is_wp_error( $response ) ) {
			Logger::log( 'llm_http_error', array( 'error' => $response->get_error_message() ) );
			return $response;
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		$body = json_decode( wp_remote_retrieve_body( $response ), true );

		if ( 200 !== $code || ! is_array( $body ) ) {
			$message = is_array( $body ) ? (string) ( $body['error']['message'] ?? 'Unknown error' ) : 'Invalid response';
			Logger::log( 'llm_api_error', array( 'code' => $code, 'error' => $message ) );
			return new WP_Error( 'tgai_llm_error', $message, array( 'http_code' => $code ) );
		}

		$text = '';
		foreach ( (array) ( $body['content'] ?? array() ) as $block ) {
			if ( 'text' === ( $block['type'] ?? '' ) ) {
				$text .= (string) $block['text'];
			}
		}

		if ( '' === trim( $text ) ) {
			return new WP_Error( 'tgai_llm_empty', 'Empty answer from the model' );
		}

		return array(
			'text'       => trim( $text ),
			'tokens_in'  => (int) ( $body['usage']['input_tokens'] ?? 0 ),
			'tokens_out' => (int) ( $body['usage']['output_tokens'] ?? 0 ),
		);
	}

	/**
	 * OpenAI Chat Completions format: the system prompt is the first message.
	 *
	 * @param array<int,array{role:string,content:string}> $messages
	 * @return array{text:string,tokens_in:int,tokens_out:int}|WP_Error
	 */
	private function complete_openai( string $system, array $messages ) {
		if ( '' === $this->base_url ) {
			return new WP_Error( 'tgai_no_base_url', __( 'API base URL is not set.', 'tg-ai-assistant' ) );
		}

		$response = wp_remote_post(
			$this->base_url . '/chat/completions',
			array(
				'timeout' => 60,
				'headers' => array(
					'Authorization' => 'Bearer ' . $this->api_key,
					'Content-Type'  => 'application/json',
				),
				'body'    => wp_json_encode(
					array(
						'model'      => $this->model,
						'max_tokens' => $this->max_tokens,
						'messages'   => array_merge(
							array(
								array(
									'role'    => 'system',
									'content' => $system,
								),
							),
							self::normalize_messages( $messages )
						),
					)
				),
			)
		);

		if ( is_wp_error( $response ) ) {
			Logger::log( 'llm_http_error', array( 'provider' => 'openai', 'error' => $response->get_error_message() ) );
			return $response;
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		$body = json_decode( wp_remote_retrieve_body( $response ), true );

		// Gemini wraps errors in a list: [{"error": {...}}].
		if ( is_array( $body ) && array_is_list( $body ) ) {
			$body = (array) ( $body[0] ?? array() );
		}

		$text = is_array( $body ) ? trim( (string) ( $body['choices'][0]['message']['content'] ?? '' ) ) : '';

		if ( 200 !== $code || '' === $text ) {
			$message = is_array( $body ) ? (string) ( $body['error']['message'] ?? ( '' === $text && 200 === $code ? 'Empty answer from the model' : 'Unknown error' ) ) : 'Invalid response';
			Logger::log( 'llm_api_error', array( 'provider' => 'openai', 'code' => $code, 'error' => $message ) );
			return new WP_Error( 'tgai_llm_error', $message, array( 'http_code' => $code ) );
		}

		// Some reasoning models (DeepSeek R1, Qwen QwQ) put their thoughts in <think>…</think>.
		$text = trim( (string) preg_replace( '#<think>.*?</think>#s', '', $text ) );

		return array(
			'text'       => $text,
			'tokens_in'  => (int) ( $body['usage']['prompt_tokens'] ?? 0 ),
			'tokens_out' => (int) ( $body['usage']['completion_tokens'] ?? 0 ),
		);
	}

	/**
	 * The API requires roles to alternate and the first message to come from the user.
	 * History from the database may break that (e.g. a failed answer), so we merge neighbours.
	 *
	 * @param array<int,array{role:string,content:string}> $messages
	 * @return array<int,array{role:string,content:string}>
	 */
	public static function normalize_messages( array $messages ): array {
		$result = array();

		foreach ( $messages as $message ) {
			$role    = 'assistant' === ( $message['role'] ?? '' ) ? 'assistant' : 'user';
			$content = trim( (string) ( $message['content'] ?? '' ) );
			if ( '' === $content ) {
				continue;
			}
			if ( ! $result && 'assistant' === $role ) {
				continue;
			}
			$last = count( $result ) - 1;
			if ( $last >= 0 && $result[ $last ]['role'] === $role ) {
				$result[ $last ]['content'] .= "\n\n" . $content;
				continue;
			}
			$result[] = array(
				'role'    => $role,
				'content' => $content,
			);
		}

		return $result;
	}
}
