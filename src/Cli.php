<?php
/**
 * WP-CLI: capture every media address before a switch, and compare after it.
 *
 * @package Shakewell\MediaOffload
 */

namespace Shakewell\MediaOffload;

defined( 'ABSPATH' ) || exit;

/**
 * Both commands only read. They print what the site produces right now, whichever plugin is serving media.
 */
final class Cli {

	/**
	 * Every attachment's address, original and each size, then every address on every published page, as the
	 * site makes them now. A page row is the post's ID with "content <file name>" (its rendered content) or "filter <file name>"
	 * (the WP Offload Media filter the theme calls) and the file name of the address.
	 *
	 * @return array<int,array{id:int,size:string,url:string}>
	 */
	public static function collect(): array {
		global $wpdb;

		$rows  = self::attachments();
		$last  = 0;
		$types = array_values( array_diff( get_post_types( array( 'public' => true ) ), array( 'attachment' ) ) );
		if ( ! $types ) {
			return $rows;
		}
		$marks = implode( ',', array_fill( 0, count( $types ), '%s' ) );
		do {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,PluginCheck.Security.DirectDB.UnescapedDBParameter -- paged read of published posts for a one-off command; the placeholders are built from the type count.
			$posts = $wpdb->get_results( $wpdb->prepare( "SELECT ID, post_content FROM {$wpdb->posts} WHERE post_status = 'publish' AND post_type IN ($marks) AND ID > %d ORDER BY ID LIMIT 200", ...array_merge( $types, array( $last ) ) ) );
			foreach ( $posts as $post ) {
				$last = (int) $post->ID;
				// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- blocks and shortcodes read the current post.
				$GLOBALS['post'] = get_post( $last );
				setup_postdata( $GLOBALS['post'] );
				// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core's filter and WP Offload Media's, both run as a visitor's page would.
				// Output printed while rendering (a shortcode that echoes, a notice) must not end up in the CSV.
				ob_start();
				$views = array( 'content' => (string) apply_filters( 'the_content', $post->post_content ) );
				if ( has_filter( 'as3cf_filter_post_local_to_provider' ) ) {
					$views['filter'] = (string) apply_filters( 'as3cf_filter_post_local_to_provider', $post->post_content );
				}
				ob_end_clean();
				$seen = array();
				// phpcs:enable
				foreach ( $views as $view => $html ) {
					preg_match_all( '#(?<![\w/:.])(?:https?:)?//[^\s"\'<>]+#', $html, $found );
					// Labelled by file name, not position, so one added link does not shift every later row.
					// ponytail: two different addresses with one file name in a post share a row; the first is kept.
					foreach ( $found[0] as $url ) {
						$name = "$view " . wp_basename( (string) strtok( $url, '?#' ) );
						if ( ! isset( $seen[ $name ] ) ) {
							$seen[ $name ] = true;
							$rows[]        = array(
								'id'   => $last,
								'size' => $name,
								'url'  => $url,
							);
						}
					}
				}
			}
			wp_reset_postdata();
			wp_cache_flush_runtime();
		} while ( $posts );

		return $rows;
	}

	/**
	 * Every attachment's address, original and each size.
	 *
	 * @return array<int,array{id:int,size:string,url:string}>
	 */
	private static function attachments(): array {
		global $wpdb;

		$rows = array();
		$last = 0;
		do {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- paged read of attachment IDs for a one-off command.
			$ids = $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_type = 'attachment' AND ID > %d ORDER BY ID LIMIT 500", $last ) );
			foreach ( $ids as $id ) {
				$id     = (int) $id;
				$last   = $id;
				$rows[] = array(
					'id'   => $id,
					'size' => 'full',
					'url'  => (string) wp_get_attachment_url( $id ),
				);
				$meta   = wp_get_attachment_metadata( $id );
				foreach ( array_keys( (array) ( is_array( $meta ) ? ( $meta['sizes'] ?? array() ) : array() ) ) as $size ) {
					$image  = wp_get_attachment_image_src( $id, (string) $size );
					$rows[] = array(
						'id'   => $id,
						'size' => (string) $size,
						'url'  => $image ? (string) $image[0] : '',
					);
				}
			}
			wp_cache_flush_runtime();
		} while ( $ids );

		return $rows;
	}

	/**
	 * Prints every attachment's URLs.
	 *
	 * ## OPTIONS
	 *
	 * [--format=<format>]
	 * : table, csv or json.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - csv
	 *   - json
	 * ---
	 *
	 * @param array $args       Unused.
	 * @param array $assoc_args Flags.
	 */
	public function urls( $args, $assoc_args ): void {
		\WP_CLI\Utils\format_items( $assoc_args['format'] ?? 'table', self::collect(), array( 'id', 'size', 'url' ) );
	}

	/**
	 * Compares the current URLs with a CSV made earlier by `urls --format=csv`. Exits with an error if any differ.
	 *
	 * ## OPTIONS
	 *
	 * <file>
	 * : The CSV from `urls --format=csv`.
	 *
	 * @param array $args File path.
	 */
	public function compare( $args ): void {
		$before = self::read( (string) $args[0] );
		$diff   = self::diff( $before, self::collect() );

		foreach ( $diff as $line ) {
			\WP_CLI::line( $line );
		}
		if ( $diff ) {
			\WP_CLI::error( sprintf( '%d address(es) differ.', count( $diff ) ) );
		}
		\WP_CLI::success( sprintf( 'All %d addresses are identical.', count( $before ) ) );
	}

	/**
	 * Reads a CSV from `urls`.
	 *
	 * @param string $file Path.
	 * @return array<int,array{id:int,size:string,url:string}>
	 */
	public static function read( string $file ): array {
		$handle = is_readable( $file ) ? fopen( $file, 'r' ) : false; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- a local CSV the operator named.
		if ( ! $handle ) {
			\WP_CLI::error( 'Cannot read the CSV file.' );
		}

		$rows = array();
		fgetcsv( $handle, 0, ',', '"', '' );
		do {
			$line = fgetcsv( $handle, 0, ',', '"', '' );
			if ( false === $line ) {
				break;
			}
			if ( count( $line ) >= 3 ) {
				$rows[] = array(
					'id'   => (int) $line[0],
					'size' => $line[1],
					'url'  => $line[2],
				);
			}
		} while ( true );
		fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- paired with the fopen above.

		return $rows;
	}

	/**
	 * Lines describing every difference between two lists.
	 *
	 * @param array $before Earlier list.
	 * @param array $after  Current list.
	 * @return string[]
	 */
	public static function diff( array $before, array $after ): array {
		$map = static function ( array $rows ): array {
			$out = array();
			foreach ( $rows as $r ) {
				$out[ $r['id'] . ' ' . $r['size'] ] = $r['url'];
			}

			return $out;
		};
		$old = $map( $before );
		$new = $map( $after );
		$out = array();

		foreach ( $old as $name => $url ) {
			if ( ! isset( $new[ $name ] ) ) {
				$out[] = "MISSING $name: was $url";
			} elseif ( $new[ $name ] !== $url ) {
				$out[] = "CHANGED $name: was $url, now {$new[ $name ]}";
			}
		}

		return $out;
	}
}
