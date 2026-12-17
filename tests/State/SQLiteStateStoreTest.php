<?php

declare(strict_types=1);

/**
 * Tests SQLite occurrence claiming and duplicate prevention.
 */
namespace NoonAwoo\Tests\State;

use NoonAwoo\State\SQLiteStateStore;
use PHPUnit\Framework\TestCase;
use potibm\Bluesky\Response\RecordResponse;

/**
 * Tests occurrence claiming and duplicate-prevention behavior in SQLite.
 */
final class SQLiteStateStoreTest extends TestCase {

	/**
	 * Verifies that a successful occurrence can be claimed only once.
	 *
	 * @return void
	 */
	public function test_occurrence_can_only_be_claimed_once(): void {
		$path = tempnam( sys_get_temp_dir(), 'state' );
		self::assertNotFalse( $path );
		$store = new SQLiteStateStore( $path );

		self::assertTrue( $store->try_claim( 'message', '2026-01-14T17:00:00Z', 'America/New_York' ) );
		$result = new RecordResponse( (object) ['uri' => 'at://did:plc:example/app.bsky.feed.post/123', 'cid' => 'cid'] );
		$store->mark_success( 'message', '2026-01-14T17:00:00Z', $result );
		self::assertFalse( $store->try_claim( 'message', '2026-01-14T17:00:00Z', 'America/New_York' ) );
		$pdo = new \PDO( 'sqlite:' . $path );
		self::assertSame(
			'at://did:plc:example/app.bsky.feed.post/123',
			$pdo->query( 'SELECT post_uri FROM occurrences' )->fetchColumn()
		);
	}

	/**
	 * Verifies uncertain in-progress and terminal outcomes are never reclaimed.
	 *
	 * @return void
	 */
	public function test_uncertain_occurrences_cannot_be_reclaimed(): void {
		$path = tempnam( sys_get_temp_dir(), 'state' );
		self::assertNotFalse( $path );
		$store = new SQLiteStateStore( $path );
		self::assertTrue( $store->try_claim( 'message', '2026-01-14T17:00:00Z', 'UTC' ) );
		self::assertFalse( $store->try_claim( 'message', '2026-01-14T17:00:00Z', 'UTC' ) );
		$store->mark_failure( 'message', '2026-01-14T17:00:00Z', 'Manual review', true );
		self::assertFalse( $store->try_claim( 'message', '2026-01-14T17:00:00Z', 'UTC' ) );
	}

	/**
	 * Verifies known-safe failures can be retried at most three times.
	 *
	 * @return void
	 */
	public function test_safe_retries_are_bounded(): void {
		$path = tempnam( sys_get_temp_dir(), 'state' );
		self::assertNotFalse( $path );
		$store = new SQLiteStateStore( $path );
		for ( $attempt = 0; $attempt < 3; $attempt++ ) {
			self::assertTrue( $store->try_claim( 'message', '2026-01-14T17:00:00Z', 'UTC' ) );
			$store->mark_failure( 'message', '2026-01-14T17:00:00Z', 'Rate limited', false );
		}
		self::assertFalse( $store->try_claim( 'message', '2026-01-14T17:00:00Z', 'UTC' ) );
	}
}
