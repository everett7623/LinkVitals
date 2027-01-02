<?php
/**
 * Anchor Checker class
 *
 * Validates that anchor links (#fragment) point to existing id="" or name=""
 * attributes in the target page content. Supports both internal pages
 * (direct DB lookup) and external pages (HTTP fetch).
 *
 * @package LinkVitals
 * @since   1.0.0
 * @requires PHP 8.0
 *
 * Implements Requirements 15.1, 15.2, 15.3, 15.4, 15.5.
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class LHA_Anchor_Checker {

    /** Maximum response size read when verifying remote HTML anchors (2 MB). */
    private const MAX_RESPONSE_BYTES = 2097152;

    /**
     * Check if an anchor fragment exists in the target page.
     *
     * Parses the URL to extract the fragment, retrieves the target page content
     * (from DB for internal links or via WordPress HTTP API for external), and
     * searches for an element with id or name attribute matching the fragment.
     *
     * @param string $url      Full URL with #fragment.
     * @param array  $settings Optional plugin settings for timeout, redirects, and proxy.
     * @return array Check result with keys: status, error_type, http_code.
     */
    public function check_anchor( string $url, array $settings = array() ): array {
        // Parse URL to extract the fragment.
        $parsed = wp_parse_url( $url );

        if ( empty( $parsed['fragment'] ) ) {
            // No fragment in URL — nothing to check, consider it OK.
            return array(
                'status'     => 'ok',
                'error_type' => '',
                'http_code'  => 200,
            );
        }

        $fragment = $parsed['fragment'];

        // Build the URL without the fragment to fetch the page.
        $base_url = $url;
        $hash_pos = strpos( $base_url, '#' );
        if ( false !== $hash_pos ) {
            $base_url = substr( $base_url, 0, $hash_pos );
        }

        // For internal links, try to get post content directly (faster than HTTP).
        $post_id = url_to_postid( $base_url );

        if ( $post_id > 0 ) {
            $html  = $this->get_post_full_content( $post_id );
            $found = $this->is_anchor_present( $html, $fragment );

            if ( $found ) {
                return array(
                    'status'     => 'ok',
                    'error_type' => '',
                    'http_code'  => 200,
                );
            }

            return array(
                'status'     => 'broken',
                'error_type' => 'broken_anchor',
                'http_code'  => 200,
            );
        }

        if ( empty( $settings ) && function_exists( 'get_option' ) ) {
            $settings = get_option( 'lha_settings', array() );
        }

        $timeout       = isset( $settings['http_timeout'] ) ? min( 30, max( 1, absint( $settings['http_timeout'] ) ) ) : 8;
        $max_redirects = isset( $settings['max_redirects'] ) ? min( 10, max( 1, absint( $settings['max_redirects'] ) ) ) : 5;
        $is_internal   = LHA_Link_Checker::is_internal_url( $base_url );
        $use_safe      = ! $is_internal;
        if ( function_exists( 'apply_filters' ) ) {
            $use_safe = (bool) apply_filters( 'lha_use_safe_remote_request', $use_safe, $base_url );
        }

        $request_args = array(
            'timeout'             => $timeout,
            'redirection'         => $max_redirects,
            'limit_response_size' => self::MAX_RESPONSE_BYTES,
            'user-agent'          => sprintf(
                'Mozilla/5.0 (compatible; LinkVitals/%s; +https://github.com/everett7623/LinkVitals)',
                defined( 'LHA_VERSION' ) ? LHA_VERSION : '1.0'
            ),
            'sslverify'           => true,
            'headers'             => array(
                'Accept' => 'text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8',
            ),
        );

        $fetch = static function() use ( $base_url, $request_args, $use_safe ) {
            if ( $use_safe && function_exists( 'wp_safe_remote_get' ) ) {
                return wp_safe_remote_get( $base_url, $request_args );
            }
            return wp_remote_get( $base_url, $request_args );
        };

        $response = $is_internal
            ? $fetch()
            : LHA_Link_Checker::with_proxy( $settings, $fetch );

        if ( is_wp_error( $response ) ) {
            return array(
                'status'     => 'broken',
                'error_type' => 'broken_anchor',
                'http_code'  => 0,
            );
        }

        $code = (int) wp_remote_retrieve_response_code( $response );

        if ( $code < 200 || $code >= 400 ) {
            return array(
                'status'     => 'broken',
                'error_type' => 'broken_anchor',
                'http_code'  => $code,
            );
        }

        $content_type = strtolower( (string) wp_remote_retrieve_header( $response, 'content-type' ) );
        if ( '' !== $content_type && ! str_contains( $content_type, 'html' ) && ! str_contains( $content_type, 'xml' ) ) {
            return array(
                'status'     => 'broken',
                'error_type' => 'broken_anchor',
                'http_code'  => $code,
            );
        }

        $body  = wp_remote_retrieve_body( $response );
        $found = $this->is_anchor_present( $body, $fragment );

        if ( $found ) {
            return array(
                'status'     => 'ok',
                'error_type' => '',
                'http_code'  => $code,
            );
        }

        return array(
            'status'     => 'broken',
            'error_type' => 'broken_anchor',
            'http_code'  => $code,
        );
    }

    /**
     * Check if a fragment identifier exists in HTML content.
     *
     * Searches for an element with id attribute or name attribute matching
     * the fragment (case-sensitive match) using DOMDocument and XPath.
     *
     * @param string $html     HTML content to search.
     * @param string $fragment Anchor fragment identifier (without #).
     * @return bool True if an element with matching id or name exists.
     */
    public function is_anchor_present( string $html, string $fragment ): bool {
        if ( empty( $html ) || empty( $fragment ) ) {
            return false;
        }

        // Suppress DOM parsing errors for malformed HTML.
        $previous_errors = libxml_use_internal_errors( true );

        $dom = new DOMDocument();
        $dom->loadHTML(
            '<?xml encoding="UTF-8">' . $html,
            LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD | LIBXML_NOERROR
        );

        libxml_clear_errors();
        libxml_use_internal_errors( $previous_errors );

        $xpath   = new DOMXPath( $dom );
        $literal = $this->escape_xpath_value( $fragment );

        // Search for id="fragment" (case-sensitive).
        $by_id = $xpath->query( sprintf( '//*[@id=%s]', $literal ) );
        if ( $by_id && $by_id->length > 0 ) {
            return true;
        }

        // Search for name="fragment" (case-sensitive, legacy HTML anchors).
        $by_name = $xpath->query( sprintf( '//*[@name=%s]', $literal ) );
        if ( $by_name && $by_name->length > 0 ) {
            return true;
        }

        return false;
    }

    /**
     * Batch check multiple anchor links.
     *
     * Processes an array of link records. When anchor checking is disabled
     * in settings, marks all links as 'skipped' with error_type 'anchors_disabled'.
     *
     * @param array $links    Array of link records with 'id' and 'url' keys.
     * @param array $settings Plugin settings array.
     * @return array Results keyed by link ID.
     */
    public function check_batch( array $links, array $settings = array() ): array {
        $results = array();

        // When anchor checking is disabled, mark all as skipped (Req 15.5).
        if ( empty( $settings['check_anchors'] ) ) {
            foreach ( $links as $link ) {
                $link_id = (int) $link['id'];
                $results[ $link_id ] = array(
                    'status'     => 'skipped',
                    'error_type' => 'anchors_disabled',
                    'http_code'  => 0,
                );

                LHA_DB::update_link_result( $link_id, array(
                    'status'     => 'skipped',
                    'error_type' => 'anchors_disabled',
                    'http_code'  => 0,
                ) );
            }
            return $results;
        }

        // Anchor checking is enabled — verify each link.
        foreach ( $links as $link ) {
            $link_id = (int) $link['id'];
            $result  = $this->check_anchor( $link['url'], $settings );

            $results[ $link_id ] = $result;

            LHA_DB::update_link_result( $link_id, $result );
        }

        return $results;
    }

    /**
     * Get the full rendered content of a post (including blocks and shortcodes).
     *
     * Applies the_content filters to render Gutenberg blocks and shortcodes
     * so that dynamically-generated IDs are included in the search.
     *
     * @param int $post_id WordPress post ID.
     * @return string Rendered HTML content.
     */
    private function get_post_full_content( int $post_id ): string {
        $post = get_post( $post_id );
        if ( ! $post ) {
            return '';
        }

        // Apply content filters to render blocks, shortcodes, etc.
        $content = apply_filters( 'the_content', $post->post_content );
        return $content;
    }

    /**
     * Build a safe XPath string literal for an arbitrary fragment value.
     *
     * Handles single quotes, double quotes, and combinations of both via
     * XPath concat() so attribute comparisons remain exact.
     *
     * @param string $value The raw fragment value.
     * @return string XPath string expression safe for attribute comparison.
     */
    private function escape_xpath_value( string $value ): string {
        if ( ! str_contains( $value, '"' ) ) {
            return '"' . $value . '"';
        }

        if ( ! str_contains( $value, "'" ) ) {
            return "'" . $value . "'";
        }

        $parts  = explode( '"', $value );
        $tokens = array();
        foreach ( $parts as $index => $part ) {
            if ( '' !== $part ) {
                $tokens[] = '"' . $part . '"';
            }
            if ( $index < count( $parts ) - 1 ) {
                $tokens[] = '\'"\'';
            }
        }

        return 'concat(' . implode( ', ', $tokens ) . ')';
    }
}
