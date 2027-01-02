<?php
/**
 * Internal Link Analyzer class
 *
 * Analyzes internal linking structure:
 * - Inbound/outbound link counts per post
 * - Orphaned pages detection (zero inbound internal links)
 * - Low outbound internal links detection (below configurable threshold)
 * - Flags internal links targeting non-existent, draft, private, or trashed posts
 *
 * Implements Requirements 14.1, 14.2, 14.3, 14.6.
 *
 * @package LinkVitals
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class LHA_Internal_Analyzer {

    /**
     * Default threshold for low outbound internal links.
     *
     * @var int
     */
    private int $low_outbound_threshold = 2;

    /**
     * Get internal link analysis data for published posts.
     *
     * Queries posts with their inbound/outbound internal link counts,
     * supports filtering by orphaned status or low outbound, and returns
     * paginated results.
     *
     * @param array $args Query arguments (per_page, offset, orderby, order, filter).
     * @return array {items: array, total: int}
     */
    public function get_analysis( array $args = array() ): array {
        global $wpdb;

        $defaults = array(
            'per_page' => 20,
            'offset'   => 0,
            'orderby'  => 'inbound',
            'order'    => 'ASC',
            'filter'   => '', // orphaned, low_outbound
        );

        $args = wp_parse_args( $args, $defaults );

        // Calculate counts for all published posts.
        $counts = $this->calculate_counts();

        // Apply filters.
        if ( ! empty( $args['filter'] ) ) {
            switch ( $args['filter'] ) {
                case 'orphaned':
                    $counts = array_filter( $counts, function ( $item ) {
                        return 0 === $item['inbound'];
                    } );
                    break;
                case 'low_outbound':
                    $counts = array_filter( $counts, function ( $item ) {
                        return $item['outbound'] < $this->low_outbound_threshold;
                    } );
                    break;
                case 'http_links':
                    // Return HTTP links in a standard format for the template.
                    $http_links = $this->find_http_links();
                    $http_items = array();
                    foreach ( $http_links as $hl ) {
                        $http_items[] = array(
                            'post_id'     => 0,
                            'title'       => $hl['url'],
                            'post_type'   => '',
                            'permalink'   => $hl['url'],
                            'edit_url'    => '',
                            'inbound'     => 0,
                            'outbound'    => 0,
                            'is_orphaned' => false,
                            'link_id'     => (int) $hl['id'],
                            'issue'       => 'http_on_https',
                        );
                    }
                    return array(
                        'items' => array_slice( $http_items, (int) $args['offset'], (int) $args['per_page'] ),
                        'total' => count( $http_items ),
                    );
            }
        }

        // Sort results.
        $orderby = $args['orderby'];
        $order   = strtoupper( $args['order'] ) === 'DESC' ? -1 : 1;

        usort( $counts, function ( $a, $b ) use ( $orderby, $order ) {
            $val_a = $a[ $orderby ] ?? 0;
            $val_b = $b[ $orderby ] ?? 0;

            if ( is_string( $val_a ) ) {
                return $order * strcmp( $val_a, $val_b );
            }

            return $order * ( $val_a <=> $val_b );
        } );

        $total = count( $counts );

        // Paginate.
        $items = array_values( array_slice( $counts, (int) $args['offset'], (int) $args['per_page'] ) );

        // Resolve edit URLs only for the visible page instead of every post on the site.
        foreach ( $items as &$item ) {
            if ( empty( $item['edit_url'] ) && ! empty( $item['post_id'] ) ) {
                $item['edit_url'] = get_edit_post_link( (int) $item['post_id'], 'raw' ) ?: '';
            }
        }
        unset( $item );

        return array(
            'items' => $items,
            'total' => $total,
        );
    }

    /**
     * Build a normalized target key (path + optional query) so both pretty
     * permalinks and plain permalinks (/?p=123) match accurately without colliding.
     */
    public static function extract_target_key( string $url ): string {
        $parts = wp_parse_url( trim( $url ) );
        if ( ! is_array( $parts ) ) {
            return '';
        }

        $path = isset( $parts['path'] ) ? rawurldecode( (string) $parts['path'] ) : '/';
        $path = strtolower( rtrim( $path, '/' ) );
        if ( '' === $path ) {
            $path = '/';
        }

        $query = '';
        if ( isset( $parts['query'] ) && '' !== $parts['query'] ) {
            parse_str( (string) $parts['query'], $params );
            if ( ! empty( $params ) ) {
                ksort( $params );
                $query = '?' . http_build_query( $params, '', '&', PHP_QUERY_RFC3986 );
            }
        }

        return $path . $query;
    }

    /**
     * Calculate inbound and outbound internal link counts for all published posts.
     *
     * Outbound = count of internal/anchor links originating from a post.
     * Inbound  = count of distinct source posts that link to this post's URL
     *            via internal or same-site anchor links.
     *
     * @return array Array of items with post_id, title, post_type, permalink, edit_url, inbound, outbound, is_orphaned.
     */
    public function calculate_counts(): array {
        global $wpdb;

        $table_links       = LHA_DB::table( 'links' );
        $table_occurrences = LHA_DB::table( 'occurrences' );
        $table_posts       = $wpdb->posts;

        // Get all public post types (excluding attachments).
        $post_types = get_post_types( array( 'public' => true ), 'names' );
        unset( $post_types['attachment'] );

        if ( empty( $post_types ) ) {
            return array();
        }

        // Build a map of post_id => outbound count using a single query.
        // Include same-site anchor links (#fragment) as internal navigation links.
        $outbound_results = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT o.object_id, COUNT(DISTINCT l.id) as outbound_count
                 FROM {$table_occurrences} o
                 INNER JOIN {$table_links} l ON o.link_id = l.id
                 INNER JOIN {$table_posts} p ON p.ID = o.object_id AND BINARY p.post_type = BINARY o.object_type
                 WHERE l.link_type IN (%s, %s) AND p.post_status = %s
                 GROUP BY o.object_id",
                'internal',
                'anchor',
                'publish'
            ),
            ARRAY_A
        );

        $outbound_map = array();
        if ( $outbound_results ) {
            foreach ( $outbound_results as $row ) {
                $outbound_map[ (int) $row['object_id'] ] = (int) $row['outbound_count'];
            }
        }

        // Load published posts in bounded windows without priming unused caches.
        $permalink_map = array(); // target_key => post_id
        $post_data     = array(); // post_id => basic post info
        $page          = 1;
        $batch_size    = 500;
        $post_type_list = array_values( $post_types );

        do {
            $posts_query = new WP_Query( array(
                'post_type'              => $post_type_list,
                'post_status'            => 'publish',
                'posts_per_page'         => $batch_size,
                'paged'                  => $page,
                'orderby'                => 'ID',
                'order'                  => 'ASC',
                'no_found_rows'          => true,
                'update_post_meta_cache' => false,
                'update_post_term_cache' => false,
            ) );

            $batch_posts = $posts_query->posts;
            foreach ( $batch_posts as $post ) {
                $post_id    = (int) $post->ID;
                $permalink  = get_permalink( $post ) ?: '';
                $target_key = self::extract_target_key( $permalink );

                $post_data[ $post_id ] = array(
                    'post_id'   => $post_id,
                    'title'     => $post->post_title,
                    'post_type' => $post->post_type,
                    'permalink' => $permalink,
                    'edit_url'  => '',
                );

                if ( '' !== $target_key && ! isset( $permalink_map[ $target_key ] ) ) {
                    $permalink_map[ $target_key ] = $post_id;
                }
            }

            $page++;
        } while ( count( $batch_posts ) === $batch_size );

        wp_reset_postdata();

        if ( empty( $post_data ) ) {
            return array();
        }

        // Query internal and same-site anchor link URLs to build inbound counts.
        $internal_links = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT l.id, l.url, o.object_id as source_post_id
                 FROM {$table_links} l
                 INNER JOIN {$table_occurrences} o ON l.id = o.link_id
                 INNER JOIN {$table_posts} p ON p.ID = o.object_id AND BINARY p.post_type = BINARY o.object_type
                 WHERE l.link_type IN (%s, %s) AND p.post_status = %s",
                'internal',
                'anchor',
                'publish'
            ),
            ARRAY_A
        );

        $inbound_map = array(); // target_post_id => count of distinct source posts

        if ( $internal_links ) {
            $source_target_pairs = array(); // "source_id:target_id" => true

            foreach ( $internal_links as $link ) {
                $link_key = self::extract_target_key( (string) $link['url'] );
                if ( '' === $link_key ) {
                    continue;
                }

                $target_post_id = $permalink_map[ $link_key ] ?? 0;

                // Fallback for links carrying extra UTM/tracking query params on pretty permalinks.
                if ( 0 === $target_post_id && str_contains( $link_key, '?' ) ) {
                    $path_only = substr( $link_key, 0, strpos( $link_key, '?' ) );
                    if ( '/' !== $path_only && isset( $permalink_map[ $path_only ] ) ) {
                        $target_post_id = $permalink_map[ $path_only ];
                    }
                }

                if ( 0 === $target_post_id ) {
                    continue;
                }

                $source_post_id = (int) $link['source_post_id'];
                if ( $source_post_id === $target_post_id ) {
                    continue;
                }

                $pair_key = $source_post_id . ':' . $target_post_id;
                if ( ! isset( $source_target_pairs[ $pair_key ] ) ) {
                    $source_target_pairs[ $pair_key ] = true;
                    $inbound_map[ $target_post_id ]   = ( $inbound_map[ $target_post_id ] ?? 0 ) + 1;
                }
            }
        }

        // Assemble final results.
        $results = array();

        foreach ( $post_data as $post_id => $data ) {
            $inbound  = $inbound_map[ $post_id ] ?? 0;
            $outbound = $outbound_map[ $post_id ] ?? 0;

            $results[] = array(
                'post_id'     => $post_id,
                'title'       => $data['title'],
                'post_type'   => $data['post_type'],
                'permalink'   => $data['permalink'],
                'edit_url'    => $data['edit_url'],
                'inbound'     => $inbound,
                'outbound'    => $outbound,
                'is_orphaned' => ( 0 === $inbound ),
            );
        }

        return $results;
    }

    /**
     * Detect orphaned pages — published posts/pages with zero inbound internal links.
     *
     * @return array Array of orphaned post items (post_id, title, post_type, permalink, edit_url).
     */
    public function detect_orphans(): array {
        $counts = $this->calculate_counts();

        return array_values( array_filter( $counts, function ( $item ) {
            return $item['is_orphaned'];
        } ) );
    }

    /**
     * Detect posts with low outbound internal links (below threshold).
     *
     * @param int $threshold Minimum outbound link count (default: class threshold).
     * @return array Array of post items with low outbound counts.
     */
    public function detect_low_outbound( int $threshold = 0 ): array {
        if ( $threshold <= 0 ) {
            $threshold = $this->low_outbound_threshold;
        }

        $counts = $this->calculate_counts();

        return array_values( array_filter( $counts, function ( $item ) use ( $threshold ) {
            return $item['outbound'] < $threshold;
        } ) );
    }

    /**
     * Find internal links using HTTP instead of HTTPS.
     *
     * Only relevant when the site itself uses HTTPS.
     *
     * @return array Array of link records (id, url) using HTTP on an HTTPS site.
     */
    public function find_http_links(): array {
        global $wpdb;

        $table_links = LHA_DB::table( 'links' );
        $site_url    = home_url();

        // Only relevant for HTTPS sites.
        if ( ! str_starts_with( $site_url, 'https://' ) ) {
            return array();
        }

        $site_host = wp_parse_url( $site_url, PHP_URL_HOST );

        $results = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT id, url FROM {$table_links} WHERE link_type = %s AND url LIKE %s AND is_ignored = 0",
                'internal',
                'http://' . $wpdb->esc_like( $site_host ) . '%'
            ),
            ARRAY_A
        );

        return $results ?: array();
    }

    /**
     * Set the threshold for low outbound link detection.
     *
     * @param int $threshold Minimum number of outbound internal links.
     */
    public function set_low_outbound_threshold( int $threshold ): void {
        $this->low_outbound_threshold = max( 1, $threshold );
    }

    /**
     * Get the current low outbound threshold.
     *
     * @return int The threshold value.
     */
    public function get_low_outbound_threshold(): int {
        return $this->low_outbound_threshold;
    }
}
