<?php
/**
 * Share a Draft bridge for report packages.
 *
 * @package PRC\Platform\Report_Package
 */

declare(strict_types=1);

namespace PRC\Platform\Report_Package;

use WP_Post;
use WP_Query;
use WP_REST_Request;
use WP_REST_Response;

/**
 * Makes one VIP Share a Draft link open a report package and its chapters.
 *
 * Share a Draft stores each link as a row of post meta on one post and looks
 * the row up by the ID of the post it loads. It has no hook to map a chapter
 * to its parent. So this class copies the parent's link rows to each chapter.
 * A copy keeps the same token hash, expiry, viewer limit, IP ranges and
 * reviewers, so the one URL the editor copies opens every chapter.
 *
 * This class depends on Share a Draft's private row format (meta keys
 * `_shareadraft_token` and `_shareadraft_uses`, row version 3). It copies rows
 * as opaque arrays and fails closed:
 *
 * - A parent row it does not recognise is never copied.
 * - A copy the parent no longer authorises is deleted when a request uses it.
 *
 * Scope is one way. A parent link opens the chapters listed in the parent's
 * `multiSectionReport` meta. A chapter link opens only that chapter.
 *
 * @package PRC\Platform\Report_Package
 */
class Share_A_Draft_Bridge {

	/**
	 * Share a Draft post meta key: one row per link.
	 */
	public const TOKEN_META_KEY = '_shareadraft_token';

	/**
	 * Share a Draft post meta key: one row per link, holds the viewer count.
	 */
	public const USES_META_KEY = '_shareadraft_uses';

	/**
	 * Share a Draft row version this bridge knows how to copy.
	 */
	public const SUPPORTED_ROW_VERSION = 3;

	/**
	 * Parent post meta: ledger of copies, `token_hash => chapter IDs`.
	 *
	 * Never registered for REST, so Safe Publish does not carry it.
	 */
	public const LEDGER_META_KEY = '_prc_sad_mirrors';

	/**
	 * Chapter post meta: where each copy came from, `token_hash => parent ID`.
	 */
	public const SOURCE_META_KEY = '_prc_sad_source';

	/**
	 * Parent post meta: chapter IDs left out because the link creator cannot edit them, `creator user ID => chapter IDs`.
	 */
	public const SKIPPED_META_KEY = '_prc_sad_skipped';

	/**
	 * Query argument Share a Draft uses for the link token.
	 */
	public const TOKEN_QUERY_ARG = 'shareadraft-token';

	/**
	 * Post statuses that Share a Draft discards links for and never unlocks.
	 */
	private const TERMINAL_STATUSES = array( 'publish', 'private', 'trash' );

	/**
	 * Depth of bridge writes in progress. Meta hooks ignore events while above zero.
	 *
	 * @var int
	 */
	private $busy = 0;

	/**
	 * Construct the bridge.
	 *
	 * @param mixed $loader The loader.
	 */
	public function __construct( $loader = null ) {
		$this->init( $loader );
	}

	/**
	 * Register hooks.
	 *
	 * @param mixed $loader The loader.
	 */
	public function init( $loader = null ): void {
		if ( null === $loader ) {
			return;
		}
		$loader->add_action( 'added_post_meta', $this, 'on_meta_change', 10, 3 );
		$loader->add_action( 'updated_post_meta', $this, 'on_meta_change', 10, 3 );
		$loader->add_action( 'deleted_post_meta', $this, 'on_meta_change', 10, 3 );
		$loader->add_action( 'transition_post_status', $this, 'on_status_transition', 20, 3 );
		$loader->add_action( 'prc_platform_async_on_incremental_save', $this, 'on_incremental_save', 10, 1 );
		$loader->add_filter( 'posts_results', $this, 'enforce_mirror_integrity', 5, 2 );
		$loader->add_filter( 'post_link', $this, 'carry_token_in_chapter_links', 10, 2 );
		$loader->add_action( 'rest_api_init', $this, 'register_rest_routes' );
	}

	/**
	 * Whether the bridge is on.
	 *
	 * On when Share a Draft is loaded. A site can switch the bridge off with the
	 * `prc_report_package_share_a_draft_bridge_enabled` filter.
	 *
	 * @return bool
	 */
	public function is_enabled(): bool {
		/**
		 * Filters whether report packages mirror Share a Draft links to chapters.
		 *
		 * @param bool $enabled True when Share a Draft is loaded.
		 */
		return (bool) apply_filters( 'prc_report_package_share_a_draft_bridge_enabled', defined( 'VIP_SHAREADRAFT_LOADED' ) );
	}

	/**
	 * Reconcile a package when its link rows or chapter list change.
	 *
	 * @hook added_post_meta
	 * @hook updated_post_meta
	 * @hook deleted_post_meta
	 *
	 * @param mixed  $meta_id  Meta ID, or meta IDs on delete.
	 * @param int    $post_id  Post ID.
	 * @param string $meta_key Meta key.
	 */
	public function on_meta_change( $meta_id, $post_id, $meta_key ): void {
		if ( $this->busy > 0 ) {
			return;
		}
		if ( self::TOKEN_META_KEY !== $meta_key && Rest_API::$package_chapters_meta_key !== $meta_key ) {
			return;
		}
		$this->reconcile( (int) $post_id );
	}

	/**
	 * Reconcile the package when the parent or a chapter changes status, after Share a Draft discards its links.
	 *
	 * @hook transition_post_status 20
	 *
	 * @param string  $new_status New status.
	 * @param string  $old_status Old status.
	 * @param WP_Post $post       The post.
	 */
	public function on_status_transition( $new_status, $old_status, $post ): void {
		if ( $new_status === $old_status || ! $post instanceof WP_Post || ! in_array( $post->post_type, PRC_REPORT_PACKAGE_ENABLED_POST_TYPES, true ) || ! $this->is_enabled() ) {
			return;
		}
		$this->reconcile( (int) $post->ID );
		foreach ( $this->get_candidate_package_ids( (int) $post->ID ) as $parent_id ) {
			$this->reconcile( $parent_id );
		}
	}

	/**
	 * Package parents that list the post as a chapter.
	 *
	 * Candidates are the parents that copied a link to the post and the post's
	 * `post_parent`. Do not search `multiSectionReport` meta values here: a LIKE
	 * scan of postmeta takes over ten seconds on production-sized data, and this
	 * runs on every status change. The parent's own meta and status hooks give a
	 * chapter that is in neither set its first copy.
	 *
	 * @param int $post_id Chapter post ID.
	 * @return int[]
	 */
	private function get_candidate_package_ids( int $post_id ): array {
		$candidates   = array_values( $this->get_sources( $post_id ) );
		$candidates[] = (int) wp_get_post_parent_id( $post_id );

		return array_values(
			array_filter(
				array_unique( $candidates ),
				static function ( int $parent_id ) use ( $post_id ): bool {
					return $parent_id > 0 && $parent_id !== $post_id && in_array( $post_id, get_chapter_ids( $parent_id ), true );
				}
			)
		);
	}

	/**
	 * Safety net: reconcile after an incremental save.
	 *
	 * @hook prc_platform_async_on_incremental_save
	 *
	 * @param mixed $post The post object.
	 */
	public function on_incremental_save( $post ): void {
		if ( $post instanceof WP_Post ) {
			$this->reconcile( (int) $post->ID );
		}
	}

	/**
	 * Bring every chapter's copies in line with the parent's link rows.
	 *
	 * Idempotent. Adds a copy of each live parent row to each chapter, passes a
	 * parent's revocation and expiry on to existing copies, and deletes copies
	 * whose parent row is gone or whose chapter left the package.
	 *
	 * @param int $parent_id Package parent post ID.
	 */
	public function reconcile( int $parent_id ): void {
		if ( ! $this->is_enabled() || ! $this->is_package_root( $parent_id ) ) {
			return;
		}

		$chapters = get_chapter_ids( $parent_id );
		$ledger   = $this->get_ledger( $parent_id );
		if ( array() === $chapters && array() === $ledger ) {
			$this->store_skipped( $parent_id, array() );
			return;
		}

		$lock_key = 'sad_reconcile_' . $parent_id;
		// The lock is best effort. When the object cache cannot store it, run anyway: the steps are idempotent and the request guard covers a missed revoke.
		if ( ! wp_cache_add( $lock_key, 1, REPORT_PACKAGE_CACHE_GROUP, 10 ) && false !== wp_cache_get( $lock_key, REPORT_PACKAGE_CACHE_GROUP ) ) {
			return;
		}

		++$this->busy;
		try {
			$this->run_reconcile( $parent_id, $chapters, $ledger );
		} finally {
			--$this->busy;
			wp_cache_delete( $lock_key, REPORT_PACKAGE_CACHE_GROUP );
		}
	}

	/**
	 * Body of {@see reconcile()}.
	 *
	 * @param int   $parent_id Package parent post ID.
	 * @param int[] $chapters  Chapter IDs from the parent's meta.
	 * @param array $ledger    Current ledger, `token_hash => chapter IDs`.
	 */
	private function run_reconcile( int $parent_id, array $chapters, array $ledger ): void {
		$rows    = $this->get_authoritative_rows( $parent_id );
		$now     = time();
		$skipped = array();

		foreach ( $rows as $hash => $row ) {
			foreach ( $chapters as $chapter_id ) {
				if ( in_array( $chapter_id, $ledger[ $hash ] ?? array(), true ) ) {
					$this->sync_mirror( $chapter_id, $hash, $row );
					continue;
				}
				if ( ! $this->is_live( $row, $now ) ) {
					continue;
				}
				if ( 0 === $row['created_by'] ) {
					do_action( 'prc_report_package_share_a_draft_skipped', 'no_creator', $parent_id, $chapter_id );
					continue;
				}
				if ( ! $this->is_mirror_target( $chapter_id ) ) {
					do_action( 'prc_report_package_share_a_draft_skipped', 'ineligible_chapter', $parent_id, $chapter_id );
					continue;
				}
				if ( null !== $this->find_row( $chapter_id, $hash ) ) {
					continue;
				}
				if ( ! user_can( $row['created_by'], 'edit_post', $chapter_id ) ) {
					$skipped[ $row['created_by'] ][] = $chapter_id;
					do_action( 'prc_report_package_share_a_draft_skipped', 'cannot_edit', $parent_id, $chapter_id );
					continue;
				}
				if ( $this->write_mirror( $parent_id, $chapter_id, $hash, $row ) ) {
					$ledger[ $hash ][] = $chapter_id;
				}
			}
		}

		foreach ( $ledger as $hash => $mirrored_ids ) {
			foreach ( $mirrored_ids as $index => $chapter_id ) {
				// Share a Draft discards a chapter's copies at a terminal status, so drop the entry to copy again when the chapter returns.
				$still_listed = isset( $rows[ $hash ] ) && in_array( $chapter_id, $chapters, true );
				if ( $still_listed && $this->is_mirror_target( $chapter_id ) ) {
					continue;
				}
				// Keep the source map of a chapter that is only at a terminal status: `post_parent` may not be set yet, and the source map is how its return finds this parent.
				$this->delete_mirror( $parent_id, $chapter_id, $hash, $still_listed );
				unset( $ledger[ $hash ][ $index ] );
			}
			if ( array() === $ledger[ $hash ] ) {
				unset( $ledger[ $hash ] );
			} else {
				$ledger[ $hash ] = array_values( $ledger[ $hash ] );
			}
		}

		$this->store_ledger( $parent_id, $ledger );
		$this->store_skipped(
			$parent_id,
			array_map(
				static function ( array $ids ): array {
					return array_values( array_unique( $ids ) );
				},
				$skipped
			)
		);
	}

	/**
	 * Parent rows that may be copied: recognised, not themselves copies, and parent still shareable.
	 *
	 * An unrecognised row is treated as absent, which removes its copies. That
	 * is the fail-closed answer to a Share a Draft format change.
	 *
	 * @param int $parent_id Package parent post ID.
	 * @return array<string, array> Rows keyed by token hash.
	 */
	private function get_authoritative_rows( int $parent_id ): array {
		if ( in_array( get_post_status( $parent_id ), self::TERMINAL_STATUSES, true ) ) {
			return array();
		}

		$copied_here = $this->get_sources( $parent_id );
		$rows        = array();
		foreach ( $this->read_rows( $parent_id ) as $hash => $row ) {
			if ( isset( $copied_here[ $hash ] ) ) {
				continue;
			}
			if ( ! $this->is_supported_row( $row ) ) {
				do_action( 'prc_report_package_share_a_draft_skipped', 'unsupported_row', $parent_id, 0 );
				continue;
			}
			$rows[ $hash ] = $row;
		}
		return $rows;
	}

	/**
	 * Whether a row has the shape this bridge knows how to copy.
	 *
	 * @param array $row A `_shareadraft_token` row.
	 * @return bool
	 */
	public function is_supported_row( array $row ): bool {
		return self::SUPPORTED_ROW_VERSION === ( $row['version'] ?? null )
			&& is_string( $row['token_hash'] ?? null )
			&& 1 === preg_match( '/^[a-f0-9]{64}$/', $row['token_hash'] )
			&& is_int( $row['expires_at'] ?? null )
			&& is_int( $row['created_by'] ?? null )
			&& ( null === ( $row['revoked_at'] ?? null ) || is_int( $row['revoked_at'] ) );
	}

	/**
	 * Whether a supported row still opens its post.
	 *
	 * @param array $row Supported row.
	 * @param int   $now Unix time.
	 * @return bool
	 */
	private function is_live( array $row, int $now ): bool {
		return empty( $row['revoked_at'] ) && $now < $row['expires_at'];
	}

	/**
	 * Read a post's link rows, keyed by token hash.
	 *
	 * @param int $post_id Post ID.
	 * @return array<string, array>
	 */
	private function read_rows( int $post_id ): array {
		$stored = get_post_meta( $post_id, self::TOKEN_META_KEY, false );
		$rows   = array();
		foreach ( is_array( $stored ) ? $stored : array() as $row ) {
			if ( is_array( $row ) && is_string( $row['token_hash'] ?? null ) && 1 === preg_match( '/^[a-f0-9]{64}$/', $row['token_hash'] ) ) {
				$rows[ $row['token_hash'] ] = $row;
			}
		}
		return $rows;
	}

	/**
	 * Find one link row on a post.
	 *
	 * @param int    $post_id Post ID.
	 * @param string $hash    Token hash.
	 * @return array|null
	 */
	private function find_row( int $post_id, string $hash ): ?array {
		return $this->read_rows( $post_id )[ $hash ] ?? null;
	}

	/**
	 * Whether the post is a report package parent that can hold link copies for chapters.
	 *
	 * Chapters never qualify, so a chapter link cannot spread to the parent or siblings.
	 *
	 * @param int $post_id Post ID.
	 * @return bool
	 */
	private function is_package_root( int $post_id ): bool {
		$post = $post_id > 0 ? get_post( $post_id ) : null;
		return $post instanceof WP_Post
			&& in_array( $post->post_type, PRC_REPORT_PACKAGE_ENABLED_POST_TYPES, true )
			&& 0 === (int) $post->post_parent
			&& empty( get_post_meta( $post_id, '_prc_fork_parent', true ) );
	}

	/**
	 * Whether a chapter can receive a copy: a `post` that is not public, private or trashed.
	 *
	 * @param int $chapter_id Chapter post ID.
	 * @return bool
	 */
	private function is_mirror_target( int $chapter_id ): bool {
		$chapter = get_post( $chapter_id );
		return $chapter instanceof WP_Post
			&& 'post' === $chapter->post_type
			&& ! in_array( $chapter->post_status, self::TERMINAL_STATUSES, true );
	}

	/**
	 * Copy a parent row, byte for byte, to a chapter.
	 *
	 * @param int    $parent_id  Parent post ID.
	 * @param int    $chapter_id Chapter post ID.
	 * @param string $hash       Token hash.
	 * @param array  $row        Parent row.
	 * @return bool Whether the chapter now holds the copy.
	 */
	private function write_mirror( int $parent_id, int $chapter_id, string $hash, array $row ): bool {
		if ( false === add_post_meta( $chapter_id, self::TOKEN_META_KEY, $row ) ) {
			return false;
		}
		$uses_row = array(
			'token_hash' => $hash,
			'uses'       => 0,
		);
		if ( false === add_post_meta( $chapter_id, self::USES_META_KEY, $uses_row ) ) {
			delete_post_meta( $chapter_id, self::TOKEN_META_KEY, $row );
			return false;
		}
		$sources          = $this->get_sources( $chapter_id );
		$sources[ $hash ] = $parent_id;
		update_post_meta( $chapter_id, self::SOURCE_META_KEY, $sources );
		return true;
	}

	/**
	 * Pass the parent's revocation and expiry on to a copy.
	 *
	 * A copy an editor revoked on the chapter stays revoked. A copy an editor
	 * deleted on the chapter stays deleted.
	 *
	 * @param int    $chapter_id Chapter post ID.
	 * @param string $hash       Token hash.
	 * @param array  $parent_row Parent row.
	 */
	private function sync_mirror( int $chapter_id, string $hash, array $parent_row ): void {
		$chapter_row = $this->find_row( $chapter_id, $hash );
		if ( null === $chapter_row || ! empty( $chapter_row['revoked_at'] ) ) {
			return;
		}
		$synced = array_merge(
			$chapter_row,
			array(
				'revoked_at' => $parent_row['revoked_at'] ?? null,
				'expires_at' => $parent_row['expires_at'],
			)
		);
		if ( $synced !== $chapter_row ) {
			update_post_meta( $chapter_id, self::TOKEN_META_KEY, $synced, $chapter_row );
		}
	}

	/**
	 * Delete a copy and its use count from a chapter, if the parent put it there.
	 *
	 * @param int    $parent_id   Parent post ID.
	 * @param int    $chapter_id  Chapter post ID.
	 * @param string $hash        Token hash.
	 * @param bool   $keep_source Whether to keep the chapter's source map entry.
	 */
	private function delete_mirror( int $parent_id, int $chapter_id, string $hash, bool $keep_source = false ): void {
		$sources = $this->get_sources( $chapter_id );
		if ( ( $sources[ $hash ] ?? 0 ) !== $parent_id ) {
			return;
		}

		++$this->busy;
		try {
			$row = $this->find_row( $chapter_id, $hash );
			if ( null !== $row ) {
				delete_post_meta( $chapter_id, self::TOKEN_META_KEY, $row );
			}
			$uses = get_post_meta( $chapter_id, self::USES_META_KEY, false );
			foreach ( is_array( $uses ) ? $uses : array() as $uses_row ) {
				if ( is_array( $uses_row ) && ( $uses_row['token_hash'] ?? null ) === $hash ) {
					delete_post_meta( $chapter_id, self::USES_META_KEY, $uses_row );
				}
			}
			if ( $keep_source ) {
				return;
			}
			unset( $sources[ $hash ] );
			if ( array() === $sources ) {
				delete_post_meta( $chapter_id, self::SOURCE_META_KEY );
			} else {
				update_post_meta( $chapter_id, self::SOURCE_META_KEY, $sources );
			}
		} finally {
			--$this->busy;
		}
	}

	/**
	 * Read the ledger of copies on a parent.
	 *
	 * @param int $parent_id Parent post ID.
	 * @return array<string, int[]>
	 */
	private function get_ledger( int $parent_id ): array {
		$stored = get_post_meta( $parent_id, self::LEDGER_META_KEY, true );
		$ledger = array();
		foreach ( is_array( $stored ) ? $stored : array() as $hash => $ids ) {
			if ( is_string( $hash ) && is_array( $ids ) ) {
				$ledger[ $hash ] = array_values( array_map( 'intval', $ids ) );
			}
		}
		return $ledger;
	}

	/**
	 * Save the ledger, or delete it when empty.
	 *
	 * @param int                  $parent_id Parent post ID.
	 * @param array<string, int[]> $ledger    Ledger.
	 */
	private function store_ledger( int $parent_id, array $ledger ): void {
		if ( array() === $ledger ) {
			delete_post_meta( $parent_id, self::LEDGER_META_KEY );
			return;
		}
		update_post_meta( $parent_id, self::LEDGER_META_KEY, $ledger );
	}

	/**
	 * Save the chapters skipped for capability, or delete the record when none.
	 *
	 * @param int               $parent_id Parent post ID.
	 * @param array<int, int[]> $skipped   Chapter IDs, keyed by link creator user ID.
	 */
	private function store_skipped( int $parent_id, array $skipped ): void {
		if ( array() === $skipped ) {
			if ( metadata_exists( 'post', $parent_id, self::SKIPPED_META_KEY ) ) {
				delete_post_meta( $parent_id, self::SKIPPED_META_KEY );
			}
			return;
		}
		update_post_meta( $parent_id, self::SKIPPED_META_KEY, $skipped );
	}

	/**
	 * Read where a post's link copies came from.
	 *
	 * @param int $post_id Chapter post ID.
	 * @return array<string, int> `token_hash => parent ID`.
	 */
	private function get_sources( int $post_id ): array {
		$stored  = get_post_meta( $post_id, self::SOURCE_META_KEY, true );
		$sources = array();
		foreach ( is_array( $stored ) ? $stored : array() as $hash => $parent_id ) {
			if ( is_string( $hash ) ) {
				$sources[ $hash ] = (int) $parent_id;
			}
		}
		return $sources;
	}

	/**
	 * Request-time guard. Delete a copy that its parent no longer authorises.
	 *
	 * Runs before Share a Draft checks the token (priority 10). If a revoke or
	 * chapter removal did not reach the copy, the copy is deleted here, and
	 * Share a Draft then finds no link for the chapter.
	 *
	 * @hook posts_results 5
	 *
	 * @param mixed $posts Queried posts.
	 * @param mixed $query The query.
	 * @return mixed
	 */
	public function enforce_mirror_integrity( $posts, $query ) {
		if ( ! is_array( $posts ) || array() === $posts || ! $query instanceof WP_Query || ! $query->is_preview() || ! $this->is_enabled() ) {
			return $posts;
		}
		$token = $this->get_request_token();
		if ( '' === $token ) {
			return $posts;
		}
		$hash = hash( 'sha256', $token );

		foreach ( $posts as $post ) {
			if ( ! $post instanceof WP_Post ) {
				continue;
			}
			$parent_id = $this->get_sources( (int) $post->ID )[ $hash ] ?? 0;
			if ( 0 === $parent_id || $this->is_mirror_authorized( $parent_id, (int) $post->ID, $hash ) ) {
				continue;
			}
			$this->delete_mirror( $parent_id, (int) $post->ID, $hash );
			$ledger = $this->get_ledger( $parent_id );
			if ( isset( $ledger[ $hash ] ) ) {
				$ledger[ $hash ] = array_values( array_diff( $ledger[ $hash ], array( (int) $post->ID ) ) );
				if ( array() === $ledger[ $hash ] ) {
					unset( $ledger[ $hash ] );
				}
				$this->store_ledger( $parent_id, $ledger );
			}
		}

		return $posts;
	}

	/**
	 * Whether the parent still holds a live row for this hash and still lists the chapter.
	 *
	 * @param int    $parent_id  Parent post ID.
	 * @param int    $chapter_id Chapter post ID.
	 * @param string $hash       Token hash.
	 * @return bool
	 */
	private function is_mirror_authorized( int $parent_id, int $chapter_id, string $hash ): bool {
		if ( ! $this->is_package_root( $parent_id ) || ! in_array( $chapter_id, get_chapter_ids( $parent_id ), true ) ) {
			return false;
		}
		$row = $this->get_authoritative_rows( $parent_id )[ $hash ] ?? null;
		return null !== $row && $this->is_live( $row, time() );
	}

	/**
	 * Carry the link token in links between a package's posts.
	 *
	 * A reviewer opens the package with a Share a Draft URL. The table of
	 * contents and pagination build links with `get_permalink()`, which for a
	 * draft is a bare `?p=ID` that an anonymous visitor cannot open. This adds
	 * the preview flag and the request's token to such a link, only when:
	 *
	 * - the visitor is anonymous and the request is a singular preview with a well-formed token;
	 * - the target post is the package parent or one of its listed chapters; and
	 * - the target post holds a row for that token, so a chapter link never points at the parent or siblings.
	 *
	 * @hook post_link
	 *
	 * @param mixed $url  The permalink.
	 * @param mixed $post The target post.
	 * @return mixed
	 */
	public function carry_token_in_chapter_links( $url, $post ) {
		global $wp_query;

		if ( ! is_string( $url ) || ! $post instanceof WP_Post || is_user_logged_in() ) {
			return $url;
		}
		if ( ! $wp_query instanceof WP_Query || ! $wp_query->is_preview() || ! $wp_query->is_singular() ) {
			return $url;
		}
		if ( in_array( $post->post_status, self::TERMINAL_STATUSES, true ) || ! $this->is_enabled() ) {
			return $url;
		}
		$token      = $this->get_request_token();
		$queried_id = (int) $wp_query->get_queried_object_id();
		if ( '' === $token || $queried_id <= 0 ) {
			return $url;
		}
		$hash = hash( 'sha256', $token );

		$package_id = $this->get_sources( $queried_id )[ $hash ] ?? get_package_id( $queried_id );
		if ( (int) $post->ID !== $package_id && ! in_array( (int) $post->ID, get_chapter_ids( $package_id ), true ) ) {
			return $url;
		}
		if ( null === $this->find_row( (int) $post->ID, $hash ) ) {
			return $url;
		}

		return add_query_arg(
			array(
				'preview'             => 'true',
				self::TOKEN_QUERY_ARG => $token,
			),
			$url
		);
	}

	/**
	 * Read the Share a Draft token from the request, or an empty string if malformed.
	 *
	 * @return string
	 */
	private function get_request_token(): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only token that Share a Draft validates; it is not a form submission.
		$token = isset( $_GET[ self::TOKEN_QUERY_ARG ] ) && is_string( $_GET[ self::TOKEN_QUERY_ARG ] ) ? sanitize_text_field( wp_unslash( $_GET[ self::TOKEN_QUERY_ARG ] ) ) : '';
		return 1 === preg_match( '/^[a-f0-9]{64}$/', $token ) ? $token : '';
	}

	/**
	 * Register the route the editor uses to show the skipped-chapters notice.
	 *
	 * @hook rest_api_init
	 */
	public function register_rest_routes(): void {
		register_rest_route(
			'prc-api/v3',
			'report-package/(?P<id>\d+)/share-a-draft',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'get_share_a_draft_status' ),
				'permission_callback' => static function ( WP_REST_Request $request ) {
					return current_user_can( 'edit_post', (int) $request['id'] );
				},
				'args'                => array(
					'id' => array(
						'type'     => 'integer',
						'required' => true,
					),
				),
			)
		);
	}

	/**
	 * REST callback: chapters that the current user's Share a Draft links on this package do not open.
	 *
	 * @param WP_REST_Request $request The request.
	 * @return WP_REST_Response
	 */
	public function get_share_a_draft_status( WP_REST_Request $request ): WP_REST_Response {
		$parent_id = (int) $request['id'];
		$skipped   = array();
		if ( $this->is_package_root( $parent_id ) ) {
			$stored = get_post_meta( $parent_id, self::SKIPPED_META_KEY, true );
			$mine   = is_array( $stored ) ? ( $stored[ get_current_user_id() ] ?? array() ) : array();
			foreach ( is_array( $mine ) ? $mine : array() as $chapter_id ) {
				$chapter_id = (int) $chapter_id;
				$skipped[]  = array(
					'id'    => $chapter_id,
					'title' => current_user_can( 'read_post', $chapter_id ) ? html_entity_decode( get_the_title( $chapter_id ) ) : '',
				);
			}
		}

		return new WP_REST_Response(
			array(
				'skipped'      => $skipped,
				'chapterCount' => count( get_chapter_ids( $parent_id ) ),
			)
		);
	}
}
