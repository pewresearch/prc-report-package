<?php
/**
 * Content for Agents integration.
 *
 * @package PRC\Platform\Report_Package
 */

namespace PRC\Platform\Report_Package;

use Content_For_Agents\Markdown_Cache_Invalidator;
use Content_For_Agents\Markdown_Endpoint;

/**
 * Add report contents and chapter navigation to served Markdown, and keep both fresh.
 */
class Content_For_Agents_Integration {

	/**
	 * Chapter IDs before a report's metadata changes.
	 *
	 * @var array<int, int[]>
	 */
	private array $previous_chapters = array();

	/**
	 * Constructor.
	 *
	 * @param Loader $loader Loader instance.
	 */
	public function __construct( $loader ) {
		$loader->add_filter( 'content_for_agents_after_markdown', $this, 'append_report_navigation', 10, 2 );
		$loader->add_action( 'save_post_post', $this, 'post_saved', 100, 2 );
		$loader->add_action( 'wp_trash_post', $this, 'post_removed' );
		$loader->add_action( 'before_delete_post', $this, 'post_removed' );
		$loader->add_filter( 'update_post_metadata', $this, 'remember_previous_chapters', 10, 3 );
		$loader->add_filter( 'delete_post_metadata', $this, 'remember_previous_chapters', 10, 3 );
		foreach ( array( 'added_post_meta', 'updated_post_meta', 'deleted_post_meta' ) as $hook ) {
			$loader->add_action( $hook, $this, 'report_chapters_changed', 10, 4 );
		}
	}

	/**
	 * Add a table of contents to report roots and a next link to chapters.
	 *
	 * @hook content_for_agents_after_markdown
	 *
	 * @param string|\WP_Error $markdown_body Converted Markdown body or an earlier failure.
	 * @param \WP_Post         $post          Post being converted.
	 * @return string|\WP_Error Markdown body or the earlier failure.
	 */
	public function append_report_navigation( string|\WP_Error $markdown_body, \WP_Post $post ): string|\WP_Error {
		if ( is_wp_error( $markdown_body ) ) {
			return $markdown_body;
		}

		if ( is_report_package( $post->ID ) ) {
			$real_materials = array_filter(
				(array) get_package_materials( $post->ID ),
				static function ( $material ): bool {
					return is_array( $material ) && 'printEngineBeta' !== ( $material['type'] ?? '' );
				}
			);
			if ( ! empty( $real_materials ) ) {
				$toc = apply_filters( 'prc_markdown_toc_for_post', '', $post );
				if ( is_string( $toc ) && '' !== $toc ) {
					$markdown_body = $toc . "\n\n" . $markdown_body;
				}
			}
		}

		if ( ! is_chapter_part_of_report_package( $post->ID ) ) {
			return $markdown_body;
		}

		$pagination = get_pagination( $post->ID );
		$next_post  = is_array( $pagination ) ? ( $pagination['next_post'] ?? null ) : null;
		if ( ! is_array( $next_post ) || empty( $next_post['id'] ) || empty( $next_post['title'] ) ) {
			return $markdown_body;
		}

		// Use the post ID so Content for Agents can choose the correct Markdown endpoint format.
		$next_url = Markdown_Endpoint::get_url( (int) $next_post['id'] );
		if ( '' === $next_url ) {
			return $markdown_body;
		}

		return $markdown_body . "\n\n---\n\n**Next:** " . sprintf( '[%s](%s)', $next_post['title'], $next_url );
	}

	/**
	 * Refresh documents whose navigation depends on a saved report post.
	 *
	 * @hook save_post_post 100
	 *
	 * @param int      $post_id Saved post ID.
	 * @param \WP_Post $post    Saved post.
	 */
	public function post_saved( int $post_id, \WP_Post $post ): void {
		if ( wp_is_post_revision( $post_id ) || wp_is_post_autosave( $post_id ) ) {
			return;
		}
		$this->purge_report_navigation( $post );
	}

	/**
	 * Refresh documents while the report's relationships still exist.
	 *
	 * @hook wp_trash_post
	 * @hook before_delete_post
	 *
	 * @param int $post_id Post ID.
	 */
	public function post_removed( int $post_id ): void {
		$post = get_post( $post_id );
		if ( $post instanceof \WP_Post && 'post' === $post->post_type ) {
			$this->purge_report_navigation( $post );
		}
	}

	/**
	 * Remember removed chapters before WordPress replaces the report metadata.
	 *
	 * @hook update_post_metadata
	 * @hook delete_post_metadata
	 *
	 * @param mixed  $check    Short-circuit value, returned unchanged.
	 * @param int    $post_id  Report root ID.
	 * @param string $meta_key Metadata key.
	 * @return mixed
	 */
	public function remember_previous_chapters( $check, int $post_id, string $meta_key ) {
		if ( 'multiSectionReport' === $meta_key ) {
			$this->previous_chapters[ $post_id ] = $this->chapter_ids( get_post_meta( $post_id, $meta_key, true ) );
		}
		return $check;
	}

	/**
	 * Reordering chapters changes their Next links even if no chapter is edited.
	 *
	 * @hook added_post_meta
	 * @hook updated_post_meta
	 * @hook deleted_post_meta
	 *
	 * @param mixed  $meta_id    Metadata row ID or IDs.
	 * @param int    $post_id    Report root ID.
	 * @param string $meta_key   Changed metadata key.
	 * @param mixed  $meta_value New value, or removed value on deletion.
	 */
	public function report_chapters_changed( $meta_id, int $post_id, string $meta_key, $meta_value ): void {
		unset( $meta_id );
		if ( 'multiSectionReport' !== $meta_key || wp_is_post_revision( $post_id ) || 'post' !== get_post_type( $post_id ) ) {
			return;
		}
		$ids = array_merge(
			array( $post_id ),
			$this->previous_chapters[ $post_id ] ?? array(),
			$this->chapter_ids( $meta_value )
		);
		unset( $this->previous_chapters[ $post_id ] );
		$this->purge_post_ids( $ids );
	}

	/**
	 * Extract the ordered chapter IDs from report metadata.
	 *
	 * @param mixed $chapters Report metadata value.
	 * @return int[]
	 */
	private function chapter_ids( $chapters ): array {
		$ids = array();
		if ( is_array( $chapters ) && isset( $chapters['postId'] ) ) {
			$chapters = array( $chapters );
		}
		foreach ( (array) $chapters as $chapter ) {
			if ( is_array( $chapter ) && ! empty( $chapter['postId'] ) ) {
				$ids[] = (int) $chapter['postId'];
			}
		}
		return $ids;
	}

	/**
	 * Purge report chapters on a root save, or the prior chapter on a child save.
	 *
	 * @param \WP_Post $post Changed post.
	 */
	private function purge_report_navigation( \WP_Post $post ): void {
		if ( is_report_package( $post->ID ) ) {
			$ids = array();
			foreach ( get_package_chapters( $post->ID ) as $chapter ) {
				if ( is_array( $chapter ) && ! empty( $chapter['id'] ) && (int) $chapter['id'] !== $post->ID ) {
					$ids[] = (int) $chapter['id'];
				}
			}
			$this->purge_post_ids( $ids );
			return;
		}

		if ( ! $post->post_parent || ! is_chapter_part_of_report_package( $post->ID ) ) {
			return;
		}

		$pagination = get_pagination( $post->ID );
		$previous   = is_array( $pagination ) ? ( $pagination['previous_post'] ?? null ) : null;
		if ( is_array( $previous ) && ! empty( $previous['id'] ) ) {
			Markdown_Cache_Invalidator::invalidate_post( (int) $previous['id'] );
		}
	}

	/**
	 * Ask the base plugin to purge matching published documents in bounded batches.
	 *
	 * @param int[] $ids Post IDs.
	 */
	private function purge_post_ids( array $ids ): void {
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $ids ) ) ) );
		if ( $ids ) {
			do_action( 'content_for_agents_purge_related_documents', array( 'post__in' => $ids ) );
		}
	}
}
