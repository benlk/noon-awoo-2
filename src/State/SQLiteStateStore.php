<?php

declare(strict_types=1);

/**
 * Persists due-occurrence claims and posting outcomes in SQLite.
 */
namespace NoonAwoo\State;

use PDO;
use potibm\Bluesky\Response\RecordResponse;
use RuntimeException;

/**
 * Persists occurrence claims and Bluesky posting outcomes.
 */
final class SQLiteStateStore {
	/**
	 * SQLite connection used for occurrence state and duplicate prevention.
	 *
	 * @var PDO
	 */
	private PDO $pdo;

	/**
	 * Opens or creates the SQLite state database and initializes its schema.
	 *
	 * @param  string $path Filesystem path for the SQLite database.
	 * @throws RuntimeException When the state directory cannot be created.
	 * @return void
	 */
	public function __construct( string $path ) {
		$directory = dirname( $path );
		if ( !is_dir( $directory ) && !mkdir( $directory, 0700, true ) && !is_dir( $directory ) ) {
			throw new RuntimeException( "Cannot create state directory: {$directory}" );
		}

		$this->pdo = new PDO( 'sqlite:' . $path );
		$this->pdo->setAttribute( PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION );
		$this->pdo->exec( 'PRAGMA busy_timeout = 5000' );
		$this->pdo->exec(
			'CREATE TABLE IF NOT EXISTS occurrences (
                message_id TEXT NOT NULL,
                occurrence TEXT NOT NULL,
                timezone TEXT NOT NULL,
                status TEXT NOT NULL,
                attempts INTEGER NOT NULL DEFAULT 0,
                post_uri TEXT,
                error TEXT,
                created_at TEXT NOT NULL,
                updated_at TEXT NOT NULL,
                PRIMARY KEY (message_id, occurrence)
            )'
		);
	}

	/**
	 * Atomically claims a new occurrence or retries a known-safe failure.
	 *
	 * @param  string $message_id Stable ID of the configured message.
	 * @param  string $occurrence Canonical UTC occurrence timestamp.
	 * @param  string $timezone   IANA timezone used by the recurrence.
	 * @return bool True when this invocation claimed the occurrence.
	 */
	public function try_claim( string $message_id, string $occurrence, string $timezone ): bool {
		$this->pdo->beginTransaction();
		try {
			$statement = $this->pdo->prepare(
				'INSERT INTO occurrences (
                    message_id, occurrence, timezone, status, attempts, created_at, updated_at
                ) VALUES (:message_id, :occurrence, :timezone, :status, 1, :now, :now)
                ON CONFLICT(message_id, occurrence) DO UPDATE SET
                    status = "in-progress",
                    attempts = attempts + 1,
                    updated_at = excluded.updated_at
                WHERE occurrences.status = "failed"
                  AND occurrences.attempts < 3'
			);
			$now = gmdate( 'Y-m-d\TH:i:s\Z' );
			$statement->execute(
				[
					':message_id' => $message_id,
					':occurrence' => $occurrence,
					':timezone'   => $timezone,
					':status'     => 'in-progress',
					':now'        => $now,
				]
			);
			$claimed = $statement->rowCount() === 1;
			$this->pdo->commit();
			return $claimed;
		} catch ( \Throwable $exception ) {
			if ( $this->pdo->inTransaction() ) {
				$this->pdo->rollBack();
			}
			throw $exception;
		}
	}

	/**
	 * Records a successful Bluesky posting result for an occurrence.
	 *
	 * @param  string         $message_id  Stable ID of the configured message.
	 * @param  string         $occurrence  Canonical UTC occurrence timestamp.
	 * @param  RecordResponse $post_result Bluesky API response containing the post URI.
	 * @return void
	 */
	public function mark_success( string $message_id, string $occurrence, RecordResponse $post_result ): void {
		$statement = $this->pdo->prepare(
			'UPDATE occurrences SET status = "success", post_uri = :post_uri, error = NULL, updated_at = :now
             WHERE message_id = :message_id AND occurrence = :occurrence'
		);
		$statement->execute(
			[
				':post_uri'   => (string) $post_result->getUri(),
				':now'        => gmdate( 'Y-m-d\TH:i:s\Z' ),
				':message_id' => $message_id,
				':occurrence' => $occurrence,
			]
		);
	}

	/**
	 * Records a failed posting attempt for an occurrence.
	 *
	 * @param  string $message_id Stable ID of the configured message.
	 * @param  string $occurrence Canonical UTC occurrence timestamp.
	 * @param  string $error      Redacted or safe error text for state diagnostics.
	 * @param  bool   $terminal   Whether the failure should prevent further retries.
	 * @return void
	 */
	public function mark_failure( string $message_id, string $occurrence, string $error, bool $terminal ): void {
		$status = $terminal ? 'terminal-failure' : 'failed';
		$statement = $this->pdo->prepare(
			'UPDATE occurrences SET status = :status, error = :error, updated_at = :now
             WHERE message_id = :message_id AND occurrence = :occurrence'
		);
		$statement->execute(
			[
				':status'     => $status,
				':error'      => $error,
				':now'        => gmdate( 'Y-m-d\TH:i:s\Z' ),
				':message_id' => $message_id,
				':occurrence' => $occurrence,
			]
		);
	}
}
