#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * Runs the scheduled-message CLI entry point.
 */
use NoonAwoo\Bluesky\BlueskyPoster;
use NoonAwoo\Config\MessageConfigLoader;
use NoonAwoo\Recurrence\RecurrenceMatcher;
use NoonAwoo\State\SQLiteStateStore;
use Dotenv\Dotenv;
use potibm\Bluesky\Exception\HttpStatusCodeException;
use Symfony\Component\Cache\Adapter\FilesystemAdapter;
use Symfony\Component\Cache\Psr16Cache;

require dirname( __DIR__ ) . '/vendor/autoload.php';

/**
 * Reads an environment value from the loaded environment or returns a fallback.
 *
 * @param  string $name  Environment variable name.
 * @param  mixed  $value Fallback value.
 * @return mixed Resolved environment or fallback value.
 */
function env_value( string $name, mixed $value=null ): mixed {
	$environment = $_ENV[ $name ] ?? $_SERVER[ $name ] ?? getenv( $name );
	if ( is_string( $environment ) && $environment !== '' ) {
		return $environment;
	}
	return $value;
}

/**
 * Writes the supported command-line usage to standard output.
 *
 * @return void
 */
function usage(): void {
	fwrite( STDOUT, "Usage: php bin/post-messages.php [--dry-run] [--run-at=<ISO8601 datetime>]\n" );
}

/**
 * Appends one structured JSON event to the configured log file.
 *
 * @param  string $log_file Filesystem path for the JSON-lines log.
 * @param  string $event    Stable event name.
 * @param  mixed  $context  Optional event-specific context.
 * @return void
 */
function log_event( string $log_file, string $event, mixed $context=null ): void {
	$entry = [
		'timestamp' => gmdate( 'Y-m-d\TH:i:s\Z' ),
		'event' => $event,
	];
	if ( $context !== null ) {
		$entry['context'] = $context;
	}
	$line = json_encode( $entry, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
	if ( $line === false || file_put_contents( $log_file, $line . PHP_EOL, FILE_APPEND | LOCK_EX ) === false ) {
		fwrite( STDERR, "Could not write an operational log event.\n" );
	}
}

/**
 * Main execution starts here.
 */
$arguments = $GLOBALS['argv'] ?? [];
array_shift( $arguments );
$dry_run = false;
$run_at_value = null;
foreach ( $arguments as $argument ) {
	if ( $argument === '--dry-run' ) {
		$dry_run = true;
		continue;
	}
	if ( str_starts_with( $argument, '--run-at=' ) ) {
		$run_at_value = substr( $argument, 9 );
		continue;
	}
	usage();
	fwrite( STDERR, "Unknown argument: {$argument}\n" );
	exit( 2 );
}

$project_root = dirname( __DIR__ );
umask( 0077 );
$env_file = $project_root . '/.env';
if ( is_file( $env_file ) ) {
	$env_permissions = fileperms( $env_file );
	if ( $env_permissions === false || ($env_permissions & 0077) !== 0 ) {
		fwrite( STDERR, "The .env file must not be accessible to group or other users.\n" );
		exit( 2 );
	}
}
try {
	Dotenv::createImmutable( $project_root )->safeLoad();
} catch ( Throwable $exception ) {
	fwrite( STDERR, "Could not load environment configuration.\n" );
	exit( 2 );
}

$log_file = (string) env_value( 'LOG_FILE', $project_root . '/data/post-messages.log' );
$handle = (string) env_value( 'BLUESKY_HANDLE' );
$app_password = (string) env_value( 'BLUESKY_APP_PASSWORD' );
$messages_file = (string) env_value( 'MESSAGES_FILE', $project_root . '/config/messages.json' );
$state_db = (string) env_value( 'STATE_DB', $project_root . '/data/state.sqlite' );
$cache_dir = (string) env_value( 'CACHE_DIR', $project_root . '/data/cache' );
$lock_file = (string) env_value( 'LOCK_FILE', $project_root . '/data/post-messages.lock' );

if ( !str_starts_with( $messages_file, '/' ) ) {
	$messages_file = $project_root . '/' . $messages_file;
}
if ( !str_starts_with( $state_db, '/' ) ) {
	$state_db = $project_root . '/' . $state_db;
}
if ( !str_starts_with( $cache_dir, '/' ) ) {
	$cache_dir = $project_root . '/' . $cache_dir;
}
if ( !str_starts_with( $lock_file, '/' ) ) {
	$lock_file = $project_root . '/' . $lock_file;
}
if ( !str_starts_with( $log_file, '/' ) ) {
	$log_file = $project_root . '/' . $log_file;
}

if ( !$dry_run && ($handle === '' || $app_password === '') ) {
	log_event( $log_file, 'configuration_error', ['reason' => 'Missing Bluesky credentials'] );
	fwrite( STDERR, "Missing BLUESKY_HANDLE or BLUESKY_APP_PASSWORD.\n" );
	exit( 2 );
}

$lock_directory = dirname( $lock_file );
if ( !is_dir( $lock_directory ) && !mkdir( $lock_directory, 0700, true ) && !is_dir( $lock_directory ) ) {
	fwrite( STDERR, "Cannot create lock directory: {$lock_directory}\n" );
	exit( 2 );
}
$lock_handle = fopen( $lock_file, 'c' );
if ( $lock_handle === false ) {
	fwrite( STDERR, "Cannot open lock file: {$lock_file}\n" );
	exit( 2 );
}
if ( !flock( $lock_handle, LOCK_EX | LOCK_NB ) ) {
	log_event( $log_file, 'overlap_skipped' );
	fclose( $lock_handle );
	exit( 0 );
}

$phase = 'run-time parsing';
try {
	$run_at = $run_at_value === null
		? new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) )
		: new DateTimeImmutable( $run_at_value );
	$run_at_utc = $run_at->setTimezone( new DateTimeZone( 'UTC' ) );
	$run_at = $run_at_utc->setTime(
		(int) $run_at_utc->format( 'H' ),
		(int) $run_at_utc->format( 'i' ),
		0
	);

	$phase = 'configuration loading';
	$messages = (new MessageConfigLoader())->load( $messages_file );
	$matcher = new RecurrenceMatcher();

	$phase = 'state initialization';
	$state = new SQLiteStateStore( $state_db );
	$due = [];

	$phase = 'recurrence validation';
	foreach ( $messages as $message ) {
		$matches = $matcher->matches( $message, $run_at );
		if ( ($message['enabled'] ?? true) !== true ) {
			continue;
		}
		if ( $matches ) {
			$occurrence = $matcher->canonical_occurrence( $message, $run_at );
			$due[] = [$message, $occurrence];
			if ( $dry_run ) {
				fwrite( STDOUT, "{$message['id']} {$occurrence}\n" );
			}
		}
	}

	$post_failed = false;
	if ( !$dry_run && $due !== [] ) {
		$phase = 'posting or state update';
		if ( !is_dir( $cache_dir ) && !mkdir( $cache_dir, 0700, true ) && !is_dir( $cache_dir ) ) {
			throw new RuntimeException( "Cannot create cache directory: {$cache_dir}" );
		}
		$cache_permissions = fileperms( $cache_dir );
		if ( $cache_permissions === false || ($cache_permissions & 0077) !== 0 ) {
			fwrite( STDERR, "The cache directory must not be accessible to group or other users.\n" );
			throw new RuntimeException( 'Cache directory must not be accessible to group or other users.' );
		}
		$cache = new Psr16Cache( new FilesystemAdapter( 'noon-awoo', 0, $cache_dir ) );
		$poster = new BlueskyPoster( $handle, $app_password, $cache );

		foreach ( $due as [$message, $occurrence] ) {
			$message_failed = false;
			for ( $attempt = 1; $attempt <= 3; $attempt++ ) {
				if ( !$state->try_claim( $message['id'], $occurrence, $message['timezone'] ) ) {
					break;
				}

				try {
					$post_result = $poster->post( $message['text'] );
				} catch ( Throwable $exception ) {
					$message_failed = true;
					$rate_limited = $exception instanceof HttpStatusCodeException && $exception->getCode() === 429;
					$error = $rate_limited ? 'Bluesky rate limit' : 'Posting outcome requires manual review';
					$state->mark_failure( $message['id'], $occurrence, $error, !$rate_limited );
					log_event(
						$log_file, 'post_failed', [
						'message_id' => $message['id'],
						'occurrence' => $occurrence,
						'error' => $error,
						]
					);
					if ( $rate_limited && $attempt < 3 ) {
						sleep( $attempt );
						continue;
					}
					break;
				}

				$state->mark_success( $message['id'], $occurrence, $post_result );
				$message_failed = false;
				log_event(
					$log_file, 'post_success', [
					'message_id' => $message['id'],
					'occurrence' => $occurrence,
					]
				);
				break;
			}
			if ( $message_failed ) {
				$post_failed = true;
				fwrite( STDERR, "Posting failed for {$message['id']}; see the operational log.\n" );
			}
		}
	}

	log_event(
		$log_file, 'run_complete', [
		'dry_run' => $dry_run,
		'due_count' => count( $due ),
		'posting_failed' => $post_failed,
		]
	);
	flock( $lock_handle, LOCK_UN );
	fclose( $lock_handle );
	exit( $post_failed ? 1 : 0 );
} catch ( Throwable $exception ) {
	$error_type = $exception::class;
	log_event( $log_file, 'fatal_error', ['phase' => $phase, 'error_type' => $error_type] );
	fwrite( STDERR, "Fatal error during {$phase} ({$error_type}); check configuration, state, and filesystem permissions.\n" );
	if ( is_resource( $lock_handle ) ) {
		flock( $lock_handle, LOCK_UN );
		fclose( $lock_handle );
	}
	exit( 1 );
}
