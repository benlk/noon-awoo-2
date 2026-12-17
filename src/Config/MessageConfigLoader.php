<?php

declare(strict_types=1);

/**
 * Loads and validates JSON message scheduling configuration.
 */
namespace NoonAwoo\Config;

use InvalidArgumentException;
use JsonException;

/**
 * Loads and validates the messages configuration.
 */
final class MessageConfigLoader {

	/**
	 * Loads, validates, and returns all messages from a JSON configuration file.
	 *
	 * @param  string $path Absolute or repository-relative path to the messages JSON file.
	 * @return array<int, array<string, mixed>> Validated message definitions.
	 * @throws InvalidArgumentException When the file cannot be read or contains invalid configuration.
	 */
	public function load( string $path ): array {
		if ( !is_file( $path ) ) {
			throw new InvalidArgumentException( "Messages configuration not found: {$path}" );
		}

		try {
			$document = json_decode( (string) file_get_contents( $path ), true, 512, JSON_THROW_ON_ERROR );
		} catch ( JsonException $exception ) {
			throw new InvalidArgumentException( 'Messages configuration is invalid JSON.', previous: $exception );
		}

		if ( !is_array( $document ) || !isset( $document['messages'] ) || !is_array( $document['messages'] ) ) {
			throw new InvalidArgumentException( 'Messages configuration must contain a messages array.' );
		}

		$ids = [];
		foreach ( $document['messages'] as $index => $message ) {
			$this->validate_message( $message, $index );
			$id = $message['id'];
			if ( isset( $ids[ $id ] ) ) {
				throw new InvalidArgumentException( "Duplicate message ID: {$id}" );
			}
			$ids[ $id ] = true;
		}

		return $document['messages'];
	}

	/**
	 * Validates one message and all required recurrence fields.
	 *
	 * @param  mixed $message Message value from the configuration array.
	 * @param  int   $index   Zero-based message index.
	 * @return void
	 * @throws InvalidArgumentException When the message is malformed.
	 */
	private function validate_message( mixed $message, int $index ): void {
		if ( !is_array( $message ) ) {
			throw new InvalidArgumentException( "Message at index {$index} must be an object." );
		}

		foreach ( ['id', 'text', 'timezone', 'recurrence'] as $required ) {
			if ( !isset( $message[ $required ] ) ) {
				throw new InvalidArgumentException( "Message at index {$index} is missing {$required}." );
			}
		}

		if ( !is_string( $message['id'] ) || empty( trim( $message['id'] ) ) ) {
			throw new InvalidArgumentException( "Message at index {$index} has an invalid ID." );
		}

		if ( !is_string( $message['text'] ) || empty( trim( $message['text'] ) ) ) {
			throw new InvalidArgumentException( "Message {$message['id']} has invalid text." );
		}

		$length = grapheme_strlen( $message['text'] );
		if ( $length === false || $length > 300 || strlen( $message['text'] ) > 3000 ) {
			throw new InvalidArgumentException( "Message {$message['id']} exceeds 300 characters." );
		}

		if ( isset( $message['enabled'] ) && !is_bool( $message['enabled'] ) ) {
			throw new InvalidArgumentException( "Message {$message['id']} has an invalid enabled flag." );
		}

		// @link https://www.php.net/manual/en/function.timezone-open.php
		if ( !is_string( $message['timezone'] ) || @timezone_open( $message['timezone'] ) === false ) {
			throw new InvalidArgumentException( "Message {$message['id']} has an invalid timezone." );
		}

		if ( !is_array( $message['recurrence'] ) ) {
			throw new InvalidArgumentException( "Message {$message['id']} has an invalid recurrence." );
		}

		foreach ( ['dtstart', 'rrules'] as $required ) {
			if ( !isset( $message['recurrence'][ $required ] ) ) {
				throw new InvalidArgumentException( "Message {$message['id']} recurrence is missing {$required}." );
			}
		}

		if ( !is_string( $message['recurrence']['dtstart'] ) ) {
			throw new InvalidArgumentException( "Message {$message['id']} DTSTART must be an ISO 8601 string." );
		}

		if ( !is_array( $message['recurrence']['rrules'] ) || $message['recurrence']['rrules'] === [] ) {
			throw new InvalidArgumentException( "Message {$message['id']} must define at least one RRULE." );
		}

		foreach ( ['rdates', 'exdates'] as $field ) {
			if ( isset( $message['recurrence'][ $field ] ) && !is_array( $message['recurrence'][ $field ] ) ) {
				throw new InvalidArgumentException( "Message {$message['id']} has invalid {$field}." );
			}
		}
	}
}
