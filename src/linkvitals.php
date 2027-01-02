<?php
/**
 * Plugin Name: LinkVitals – Link Health & SEO Auditor
 * Plugin URI: https://github.com/everett7623/LinkVitals
 * Description: Comprehensive link health audit plugin for WordPress. Detects broken links, redirects, timeouts, SSL errors, orphaned pages, and SEO link risks across posts, pages, menus, and custom post types.
 * Version: 0.3.43
 * Requires at least: 6.4
 * Requires PHP: 8.0
 * Author: everettlabs
 * Author URI: https://github.com/everett7623
 * License: GPLv2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: linkvitals
 * Domain Path: /languages
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

// Plugin constants
define( 'LHA_VERSION', '0.3.43' );
define( 'LHA_PLUGIN_FILE', __FILE__ );
define( 'LHA_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'LHA_PLUGIN_URL', plugin_dir_url( __FILE__ ) );
define( 'LHA_PLUGIN_BASENAME', plugin_basename( __FILE__ ) );

// Include required files
require_once LHA_PLUGIN_DIR . 'includes/class-lha-activator.php';
require_once LHA_PLUGIN_DIR . 'includes/class-lha-deactivator.php';
require_once LHA_PLUGIN_DIR . 'includes/class-lha-db.php';
require_once LHA_PLUGIN_DIR . 'includes/class-lha-security.php';
require_once LHA_PLUGIN_DIR . 'includes/class-lha-scanner.php';
require_once LHA_PLUGIN_DIR . 'includes/class-lha-link-extractor.php';
require_once LHA_PLUGIN_DIR . 'includes/class-lha-link-checker.php';
require_once LHA_PLUGIN_DIR . 'includes/class-lha-internal-analyzer.php';
require_once LHA_PLUGIN_DIR . 'includes/class-lha-admin.php';
require_once LHA_PLUGIN_DIR . 'includes/class-lha-settings.php';
require_once LHA_PLUGIN_DIR . 'includes/class-lha-list-table.php';
require_once LHA_PLUGIN_DIR . 'includes/class-lha-queue.php';
require_once LHA_PLUGIN_DIR . 'includes/class-lha-cron.php';
require_once LHA_PLUGIN_DIR . 'includes/class-lha-exporter.php';
require_once LHA_PLUGIN_DIR . 'includes/class-lha-repair.php';
require_once LHA_PLUGIN_DIR . 'includes/class-lha-image-repair.php';
require_once LHA_PLUGIN_DIR . 'includes/class-lha-logger.php';
require_once LHA_PLUGIN_DIR . 'includes/class-lha-anchor-checker.php';
require_once LHA_PLUGIN_DIR . 'includes/class-lha-seo-checker.php';
require_once LHA_PLUGIN_DIR . 'includes/class-lha-ai.php';
require_once LHA_PLUGIN_DIR . 'includes/class-lha-ai-internal.php';
require_once LHA_PLUGIN_DIR . 'includes/class-lha-ai-jobs.php';

// Activation and deactivation hooks
register_activation_hook( __FILE__, array( 'LHA_Activator', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'LHA_Deactivator', 'deactivate' ) );

/**
 * LinkVitals main plugin class - singleton pattern
 */
final class LinkVitals_Plugin {

    private const UPGRADE_LOCK_OPTION = 'lha_upgrade_lock';
    private const UPGRADE_LOCK_MINUTES = 15;

    private static ?self $instance = null;

    public static function get_instance(): self {
        if ( null === self::$instance ) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    private function __construct() {
        $this->init_hooks();
    }

    private function init_hooks(): void {
        add_action( 'init', array( $this, 'load_textdomain' ) );
        add_action( 'admin_init', array( $this, 'check_version' ) );
        add_action( 'wp_initialize_site', array( LHA_Activator::class, 'activate_new_site' ), 200 );

        // Add settings link on plugins page
        add_filter( 'plugin_action_links_' . LHA_PLUGIN_BASENAME, array( $this, 'add_action_links' ) );

        // Initialize admin
        if ( is_admin() ) {
            new LHA_Admin();
        }

        // Initialize cron
        new LHA_Cron();
        LHA_AI_Jobs::register();
    }

    /**
     * Add quick links on the Plugins page
     */
    public function add_action_links( array $links ): array {
        $settings_link = sprintf(
            '<a href="%s">%s</a>',
            esc_url( admin_url( 'admin.php?page=lha-dashboard' ) ),
            esc_html__( 'Dashboard', 'linkvitals' )
        );
        $settings_link2 = sprintf(
            '<a href="%s">%s</a>',
            esc_url( admin_url( 'admin.php?page=lha-dashboard&tab=settings' ) ),
            esc_html__( 'Settings', 'linkvitals' )
        );
        array_unshift( $links, $settings_link, $settings_link2 );
        return $links;
    }

    /**
     * Normalize stored language values without lowercasing locale case.
     */
    private function normalize_language_setting( mixed $language ): string {
        $language = str_replace( '-', '_', (string) $language );
        $normalized = strtolower( $language );

        if ( '' === $normalized || 'auto' === $normalized ) {
            return 'auto';
        }

        if ( 'zh_cn' === $normalized ) {
            return 'zh_CN';
        }

        if ( 'en_us' === $normalized ) {
            return 'en_US';
        }

        return 'auto';
    }

    /**
     * Move old saved language values to Auto unless a future manual choice is marked.
     */
    private function migrate_legacy_language_setting( array $settings ): array {
        if ( array_key_exists( 'language_manually_selected', $settings ) ) {
            return $settings;
        }

        $settings['language'] = 'auto';
        $settings['language_manually_selected'] = 0;
        update_option( 'lha_settings', $settings );

        return $settings;
    }

    /**
     * Load plugin text domain for translations
     */
    public function load_textdomain(): void {
        // Keep public front-end requests free of plugin disk I/O and option writes.
        if ( ! is_admin() && ! wp_doing_cron() && ! ( defined( 'WP_CLI' ) && WP_CLI ) ) {
            return;
        }

        $settings = get_option( 'lha_settings', false );
        if ( is_array( $settings ) ) {
            $settings = $this->migrate_legacy_language_setting( $settings );
        }

        $stored_language     = is_array( $settings ) ? $this->normalize_language_setting( $settings['language'] ?? 'auto' ) : 'auto';
        $normalized_language = strtolower( $stored_language );

        if ( '' === $normalized_language || 'auto' === $normalized_language ) {
            $site_locale         = strtolower( str_replace( '-', '_', get_locale() ) );
            $normalized_language = str_starts_with( $site_locale, 'zh' ) ? 'zh_cn' : 'en_us';
        }

        $selected_locale = 'zh_cn' === $normalized_language ? 'zh_CN' : 'en_US';
        add_filter(
            'plugin_locale',
            static function( string $locale, string $domain ) use ( $selected_locale ): string {
                return 'linkvitals' === $domain ? $selected_locale : $locale;
            },
            10,
            2
        );

        unload_textdomain( 'linkvitals' );

        if ( 'zh_cn' === $normalized_language ) {
            $mofile = LHA_PLUGIN_DIR . 'languages/linkvitals-zh_CN.mo';
            if ( file_exists( $mofile ) ) {
                load_textdomain( 'linkvitals', $mofile );
            }
            return;
        }
    }

    /**
     * Check if plugin version has changed and run upgrade routines
     */
    public function check_version(): void {
        $current_version = (string) get_option( 'lha_version', '0' );
        if ( ! version_compare( $current_version, LHA_VERSION, '<' ) ) {
            return;
        }

        $lock_token = $this->acquire_upgrade_lock();
        if ( false === $lock_token ) {
            return;
        }

        try {
            // Another request may have completed the upgrade while this one
            // waited for the mutex, so decide from the authoritative marker.
            $current_version = (string) get_option( 'lha_version', '0' );
            if ( ! version_compare( $current_version, LHA_VERSION, '<' ) ) {
                return;
            }

            // Provision schema/default changes without committing the version
            // marker before all required upgrade routines finish.
            LHA_Activator::activate( false, false );
            $upgraded = $this->run_upgrade_routines( $current_version );
            if ( $upgraded ) {
                update_option( 'lha_version', LHA_VERSION );
            }
        } finally {
            $this->release_upgrade_lock( $lock_token );
        }
    }

    /** Acquire the site-local mutex covering the complete version transaction. */
    private function acquire_upgrade_lock(): string|false {
        $token = wp_generate_uuid4();
        $value = array(
            'token'       => $token,
            'acquired_at' => time(),
        );

        if ( add_option( self::UPGRADE_LOCK_OPTION, $value, '', false ) ) {
            return $token;
        }

        $current     = get_option( self::UPGRADE_LOCK_OPTION, array() );
        $acquired_at = is_array( $current ) ? (int) ( $current['acquired_at'] ?? 0 ) : 0;
        if ( $acquired_at > time() - ( self::UPGRADE_LOCK_MINUTES * MINUTE_IN_SECONDS ) ) {
            return false;
        }

        // Replace only the stale value that was observed. A plain
        // delete_option() could delete a replacement lock won by another request.
        global $wpdb;
        $updated = $wpdb->query(
            $wpdb->prepare(
                "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s",
                maybe_serialize( $value ),
                self::UPGRADE_LOCK_OPTION,
                maybe_serialize( $current )
            )
        );
        // Invalidate both cache locations: an autoloaded lock row is served
        // from the alloptions cache, and a stale cached token would make
        // release_upgrade_lock() refuse to free the recovered mutex.
        wp_cache_delete( self::UPGRADE_LOCK_OPTION, 'options' );
        wp_cache_delete( 'alloptions', 'options' );

        return 1 === $updated ? $token : false;
    }

    /** Release the upgrade mutex only while this request still owns it. */
    private function release_upgrade_lock( string $token ): void {
        $current = get_option( self::UPGRADE_LOCK_OPTION, array() );
        if ( is_array( $current ) && $token === (string) ( $current['token'] ?? '' ) ) {
            delete_option( self::UPGRADE_LOCK_OPTION );
        }
    }

    /**
     * Run version-specific upgrade routines
     *
     * @param string $old_version The previous plugin version.
     * @return bool Whether all required routines completed safely.
     */
    private function run_upgrade_routines( string $old_version ): bool {
        // Recheck all links when upgrading to fix status classification changes
        // (e.g. corrected redirect detection). Anything below the current version
        // predates the latest classification logic and should be re-evaluated.
        if ( version_compare( $old_version, LHA_VERSION, '<' ) ) {
            return $this->recheck_all_links();
        }

        return true;
    }

    /**
     * Queue all links for rechecking via the existing scan pipeline.
     *
     * Rather than performing blocking HTTP requests inline (which would stall
     * admin_init and risk timeouts on large sites), this resets every
     * non-ignored link to 'pending'. The background cron pipeline
     * (lha_process_queue -> LHA_DB::get_unchecked_links -> check_links_batch)
     * then rechecks them in batches, correctly applying ignore lists, per-type
     * settings, non-HTTP skipping, and the atomic check_count increment.
     *
     * @return bool Whether the recheck was queued or no links required it.
     */
    private function recheck_all_links(): bool {
        $result = ( new LHA_Scanner() )->queue_all_links_for_recheck();
        return ! in_array( $result['status'], array( 'busy', 'failed' ), true );
    }
}

// Initialize plugin
add_action( 'plugins_loaded', function() {
    LinkVitals_Plugin::get_instance();
});
