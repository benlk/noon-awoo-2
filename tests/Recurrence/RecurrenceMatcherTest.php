<?php

declare(strict_types=1);

/**
 * Tests timezone-aware recurrence matching and exclusions.
 */
namespace NoonAwoo\Tests\Recurrence;

use DateTimeImmutable;
use DateTimeZone;
use NoonAwoo\Recurrence\RecurrenceMatcher;
use PHPUnit\Framework\TestCase;

/**
 * Tests timezone-aware RRULE, run-time, and EXDATE matching behavior.
 */
final class RecurrenceMatcherTest extends TestCase {

	/**
	 * Example Wednesday-noon recurrence used by the test methods.
	 *
	 * @var array<string, mixed>
	 */
	private array $message = [
		'id' => 'wednesday-noon',
		'timezone' => 'America/New_York',
		'recurrence' => [
			'dtstart' => '2026-01-07T12:00:00',
			'rrules' => ['FREQ=WEEKLY;BYDAY=WE'],
			'rdates' => [],
			'exdates' => [],
		],
	];

	/**
	 * Verifies a Wednesday at noon in America/New_York matches.
	 *
	 * @return void
	 */
	public function test_matches_wednesday_at_noon_new_york(): void {
		$run_at = new DateTimeImmutable( '2026-01-14 17:00:00', new DateTimeZone( 'UTC' ) );
		self::assertTrue( (new RecurrenceMatcher())->matches( $this->message, $run_at ) );
	}

	/**
	 * Verifies a Wednesday outside noon does not match.
	 *
	 * @return void
	 */
	public function test_does_not_match_wednesday_at_another_time(): void {
		$run_at = new DateTimeImmutable( '2026-01-14 16:59:00', new DateTimeZone( 'UTC' ) );
		self::assertFalse( (new RecurrenceMatcher())->matches( $this->message, $run_at ) );
	}

	/**
	 * Verifies an EXDATE suppresses an otherwise matching occurrence.
	 *
	 * @return void
	 */
	public function test_exdate_suppresses_occurrence(): void {
		$message = $this->message;
		$message['recurrence']['exdates'] = ['2026-01-14T12:00:00'];
		$run_at = new DateTimeImmutable( '2026-01-14 17:00:00', new DateTimeZone( 'UTC' ) );
		self::assertFalse( (new RecurrenceMatcher())->matches( $message, $run_at ) );
	}

	/**
	 * Verifies UTC recurrence dates retain their absolute time.
	 *
	 * @return void
	 */
	public function test_utc_dates_are_not_interpreted_as_local_time(): void {
		$message = $this->message;
		$message['recurrence']['rdates'] = ['2026-01-15T12:00:00Z'];
		$matcher = new RecurrenceMatcher();
		self::assertTrue( $matcher->matches( $message, new DateTimeImmutable( '2026-01-15T12:00:00Z' ) ) );
		self::assertFalse( $matcher->matches( $message, new DateTimeImmutable( '2026-01-15T17:00:00Z' ) ) );
	}

	/**
	 * Verifies a UTC DTSTART remains in UTC when building the recurrence.
	 *
	 * @return void
	 */
	public function test_utc_dtstart_remains_in_utc(): void {
		$message = $this->message;
		$message['recurrence']['dtstart'] = '2026-01-07T12:00:00Z';
		$matcher = new RecurrenceMatcher();
		self::assertTrue( $matcher->matches( $message, new DateTimeImmutable( '2026-01-14T12:00:00Z' ) ) );
		self::assertFalse( $matcher->matches( $message, new DateTimeImmutable( '2026-01-14T17:00:00Z' ) ) );
	}

	/**
	 * Verifies explicit inclusions can precede DTSTART.
	 *
	 * @return void
	 */
	public function test_rdate_before_dtstart_matches(): void {
		$message = $this->message;
		$message['recurrence']['rdates'] = ['2026-01-01T12:00:00Z'];
		self::assertTrue(
			(new RecurrenceMatcher())->matches( $message, new DateTimeImmutable( '2026-01-01T12:00:00Z' ) )
		);
	}

	/**
	 * Verifies future recurrences are parsed before any message can be posted.
	 *
	 * @return void
	 */
	public function test_invalid_future_rule_is_rejected(): void {
		$message = $this->message;
		$message['recurrence']['dtstart'] = '2030-01-01T12:00:00';
		$message['recurrence']['rrules'] = ['FREQ=INVALID'];
		$this->expectException( \InvalidArgumentException::class );
		(new RecurrenceMatcher())->matches( $message, new DateTimeImmutable( '2026-01-01T12:00:00Z' ) );
	}

	/**
	 * Verifies unsupported sub-minute schedules are rejected.
	 *
	 * @return void
	 */
	public function test_subminute_rule_is_rejected(): void {
		$message = $this->message;
		$message['recurrence']['rrules'] = ['FREQ=MINUTELY;BYSECOND=15'];
		$this->expectException( \InvalidArgumentException::class );
		(new RecurrenceMatcher())->matches( $message, new DateTimeImmutable( '2026-01-14T17:00:00Z' ) );
	}

	/**
	 * Verifies sub-minute recurrence dates are rejected.
	 *
	 * @return void
	 */
	public function test_subminute_date_is_rejected(): void {
		$message = $this->message;
		$message['recurrence']['rdates'] = ['2026-01-14T12:00:30'];
		$this->expectException( \InvalidArgumentException::class );
		(new RecurrenceMatcher())->matches( $message, new DateTimeImmutable( '2026-01-14T17:00:00Z' ) );
	}
}
