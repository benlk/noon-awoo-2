<?php

declare(strict_types=1);

/**
 * Tests JSON message configuration loading and validation.
 */
namespace NoonAwoo\Tests\Config;

use NoonAwoo\Config\MessageConfigLoader;
use PHPUnit\Framework\TestCase;

/**
 * Tests loading and validation of the messages JSON configuration.
 */
final class MessageConfigLoaderTest extends TestCase {

	/**
	 * Verifies that the Wednesday noon example is loaded and validated.
	 *
	 * @return void
	 */
	public function test_loads_wednesday_noon_example(): void {
		$messages = (new MessageConfigLoader())->load(
			dirname( __DIR__, 2 ) . '/config/messages.json'
		);

		self::assertCount( 1, $messages );
		self::assertSame( 'America/New_York', $messages[0]['timezone'] );
		self::assertSame( 'FREQ=WEEKLY;BYDAY=WE', $messages[0]['recurrence']['rrules'][0] );
	}

	/**
	 * Verifies that two messages cannot reuse the same stable ID.
	 *
	 * @return void
	 */
	public function test_rejects_duplicate_message_ids(): void {
		$path = tempnam( sys_get_temp_dir(), 'messages' );
		self::assertNotFalse( $path );
		file_put_contents(
			$path, json_encode(
				[
				'messages' => [
				[
					'id' => 'duplicate',
					'text' => 'First',
					'timezone' => 'America/New_York',
					'recurrence' => [
						'dtstart' => '2026-01-07T12:00:00',
						'rrules' => ['FREQ=WEEKLY;BYDAY=WE'],
					],
				],
				[
					'id' => 'duplicate',
					'text' => 'Second',
					'timezone' => 'America/New_York',
					'recurrence' => [
						'dtstart' => '2026-01-07T12:00:00',
						'rrules' => ['FREQ=WEEKLY;BYDAY=WE'],
					],
				],
				],
				]
			)
		);

		$this->expectException( \InvalidArgumentException::class );
		(new MessageConfigLoader())->load( $path );
	}

	/**
	 * Verifies the post limit counts Unicode graphemes rather than UTF-8 bytes.
	 *
	 * @return void
	 */
	public function test_accepts_multibyte_text_within_the_character_limit(): void {
		$path = tempnam( sys_get_temp_dir(), 'messages' );
		self::assertNotFalse( $path );
		$document = [
			'messages' => [
				[
					'id' => 'unicode',
					'text' => str_repeat( "\u{00E9}", 300 ),
					'timezone' => 'UTC',
					'recurrence' => [
						'dtstart' => '2026-01-07T12:00:00',
						'rrules' => ['FREQ=DAILY'],
					],
				],
			],
		];
		file_put_contents( $path, json_encode( $document, JSON_THROW_ON_ERROR ) );
		self::assertCount( 1, (new MessageConfigLoader())->load( $path ) );
		$document['messages'][0]['text'] .= 'a';
		file_put_contents( $path, json_encode( $document, JSON_THROW_ON_ERROR ) );
		$this->expectException( \InvalidArgumentException::class );
		(new MessageConfigLoader())->load( $path );
	}
}
