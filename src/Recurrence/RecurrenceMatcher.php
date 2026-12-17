<?php

declare(strict_types=1);

/**
 * Implements timezone-aware RFC 5545 recurrence matching.
 */
namespace NoonAwoo\Recurrence;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use RRule\RRule;
use RRule\RSet;

/**
 * Determines whether an RFC 5545 recurrence set is due at a run time.
 */
final class RecurrenceMatcher {

	/**
	 * Determines whether a message recurrence set contains the supplied run time.
	 *
	 * @param  array<string, mixed> $message Validated message configuration.
	 * @param  DateTimeImmutable    $run_at  Absolute run time in UTC or another supported timezone.
	 * @return bool True when the message is due at the supplied run time.
	 * @throws InvalidArgumentException When recurrence values are invalid.
	 */
	public function matches( array $message, DateTimeImmutable $run_at ): bool {
		$timezone = new DateTimeZone( $message['timezone'] );
		$local_run_at = $run_at->setTimezone( $timezone );
		$recurrence = $message['recurrence'];

		$dtstart = $this->parse_date( $recurrence['dtstart'], $timezone );
		$previous_timezone = date_default_timezone_get();
		date_default_timezone_set( $timezone->getName() );
		try {
			$set = new RSet();
			foreach ( $recurrence['rrules'] as $rrule ) {
				if ( !is_string( $rrule ) || trim( $rrule ) === '' || strpbrk( $rrule, "\r\n" ) !== false ) {
					throw new InvalidArgumentException( "Message {$message['id']} has an invalid RRULE." );
				}
				$rule = new RRule( trim( $rrule ), $dtstart );
				$parts = $rule->getRule();
				if ( strtoupper( $parts['FREQ'] ) === 'SECONDLY' ) {
					throw new InvalidArgumentException( "Message {$message['id']} has a sub-minute RRULE." );
				}
				if ( $parts['BYSECOND'] !== null ) {
					foreach ( explode( ',', $parts['BYSECOND'] ) as $second ) {
						if ( (int) $second !== 0 ) {
							throw new InvalidArgumentException( "Message {$message['id']} has a sub-minute RRULE." );
						}
					}
				}
				$set->addRRule( $rule );
			}
			foreach ( $recurrence['rdates'] ?? [] as $rdate ) {
				$set->addDate( $this->parse_date( $rdate, $timezone ) );
			}
			foreach ( $recurrence['exdates'] ?? [] as $exdate ) {
				$set->addExDate( $this->parse_date( $exdate, $timezone ) );
			}
			return $set->occursAt( $local_run_at );
		} finally {
			date_default_timezone_set( $previous_timezone );
		}
	}

	/**
	 * Converts a run time to the canonical UTC occurrence key used for duplicate prevention.
	 *
	 * @param  array<string, mixed> $message Validated message configuration.
	 * @param  DateTimeImmutable    $run_at  Absolute run time.
	 * @return string Canonical UTC occurrence timestamp.
	 */
	public function canonical_occurrence( array $message, DateTimeImmutable $run_at ): string {
		$timezone = new DateTimeZone( $message['timezone'] );
		$local = $run_at->setTimezone( $timezone );
		return $local->setTimezone( new DateTimeZone( 'UTC' ) )->format( 'Y-m-d\TH:i:s\Z' );
	}

	/**
	 * Parses a local or UTC recurrence date at minute precision.
	 *
	 * @param  mixed        $value    ISO 8601 date and time, optionally ending in Z.
	 * @param  DateTimeZone $timezone IANA timezone for the recurrence.
	 * @return DateTimeImmutable Parsed date in its specified timezone.
	 * @throws InvalidArgumentException When the date is malformed or has nonzero seconds.
	 */
	private function parse_date( mixed $value, DateTimeZone $timezone ): DateTimeImmutable {
		if ( !is_string( $value ) || !preg_match( '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:00(Z)?$/', $value, $matches ) ) {
			throw new InvalidArgumentException( 'Recurrence dates must use ISO 8601 minute precision.' );
		}
		$utc = isset( $matches[1] );
		$local_value = $utc ? substr( $value, 0, -1 ) : $value;
		$date = DateTimeImmutable::createFromFormat(
			'!Y-m-d\TH:i:s',
			$local_value,
			$utc ? new DateTimeZone( 'UTC' ) : $timezone
		);
		if ( !$date || $date->format( 'Y-m-d\TH:i:s' ) !== $local_value ) {
			throw new InvalidArgumentException( 'Invalid recurrence date.' );
		}
		return $date;
	}
}
