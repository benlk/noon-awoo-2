<?php

declare(strict_types=1);

/**
 * Provides the Bluesky posting adapter used by the scheduler.
 */
namespace NoonAwoo\Bluesky;

use potibm\Bluesky\BlueskyApi;
use potibm\Bluesky\BlueskyPostService;
use potibm\Bluesky\Feed\Post;
use potibm\Bluesky\HttpComponentsManager;
use potibm\Bluesky\Response\RecordResponse;
use Psr\SimpleCache\CacheInterface;

/**
 * Posts a validated message through the phluesky library.
 */
final class BlueskyPoster {

	/**
	 * Low-level Bluesky API client.
	 *
	 * @var BlueskyApi
	 */
	private BlueskyApi $api;
	/**
	 * Rich-text post service used to add mentions, links, and tags.
	 *
	 * @var BlueskyPostService
	 */
	private BlueskyPostService $post_service;

	/**
	 * Creates a Bluesky API client and post service for a persisted cache.
	 *
	 * @param  string         $handle       Bluesky account handle.
	 * @param  string         $app_password Bluesky app password.
	 * @param  CacheInterface $cache        PSR-16 session cache.
	 * @return void
	 */
	public function __construct( string $handle, string $app_password, CacheInterface $cache ) {
		$this->api = new BlueskyApi(
			$handle,
			$app_password,
			new HttpComponentsManager(),
			cache: $cache
		);
		$this->post_service = new BlueskyPostService( $this->api );
	}

	/**
	 * Creates rich text and submits a single post to Bluesky.
	 *
	 * @param  string $text Validated post text.
	 * @return RecordResponse Bluesky API response for the created record.
	 */
	public function post( string $text ): RecordResponse {
		$post = Post::create( $text );
		$post = $this->post_service->addFacetsFromMentionsAndLinksAndTags( $post );
		return $this->api->createRecord( $post );
	}
}
