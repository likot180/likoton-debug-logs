<?php
namespace Likoton\DebugLogs;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/* Admin interface for LiKoToN Debug Logs */
class Likoton_Debug_Logs_Admin {

    public static function init() {
        add_action( 'admin_menu', [ __CLASS__, 'menu' ] );
        add_action( 'admin_post_likoton_debug_logs_delete_logs', [ __CLASS__, 'handle_delete_logs' ] );
        add_action( 'admin_post_likoton_debug_logs_export_logs', [ __CLASS__, 'handle_export_logs' ] );
        add_action( 'wp_ajax_likoton_debug_logs_save_settings', [ __CLASS__, 'ajax_save_settings' ] );
        add_action( 'wp_ajax_likoton_debug_logs_load_more_logs', [ __CLASS__, 'ajax_load_more_logs' ] );
        add_action( 'wp_ajax_likoton_debug_logs_delete_selected', [ __CLASS__, 'ajax_delete_selected' ] );
        add_action( 'wp_ajax_likoton_debug_logs_ignore_selected', [ __CLASS__, 'ajax_ignore_selected' ] );
        add_action( 'wp_ajax_likoton_debug_logs_unignore_selected', [ __CLASS__, 'ajax_unignore_selected' ] );
        add_filter( 'cron_schedules', [ __CLASS__, 'add_schedules' ] );

        if ( ! wp_next_scheduled( 'likoton_debug_logs_cleanup_logs' ) ) {
            wp_schedule_event( time(), 'daily', 'likoton_debug_logs_cleanup_logs' );
        }

        add_action( 'likoton_debug_logs_cleanup_logs', [ __CLASS__, 'cleanup_logs' ] );
    }

    /* Levels */
    private static function get_all_levels() {
        return [
            'debug', 'info', 'notice', 'warning', 'error',
            'critical', 'alert', 'emergency',
            'deprecated', 'user_deprecated', 'strict', 'parse',
            'core_error', 'core_warning', 'compile_error', 'compile_warning',
            'recoverable_error', 'user_error', 'user_warning', 'user_notice',
        ];
    }

    /* Allowed values (in seconds) for the "don't log identical errors more often than" setting. 0 = no limit. */
    public static function get_dedup_intervals() {
        return [ 0, 10, 30, 60, 900, 1800, 3600 ];
    }

    /* Schedules */
    public static function add_schedules( $schedules ) {
        $schedules['likoton_debug_logs_every_30_minutes'] = [
            'interval' => 30 * 60,
            'display'  => 'LiKoToN Debug Logs: Every 30 minutes',
        ];

        $schedules['likoton_debug_logs_every_hour'] = [
            'interval' => 60 * 60,
            'display'  => 'LiKoToN Debug Logs: Every hour',
        ];

        return $schedules;
    }

    /* Auto-save */
    public static function ajax_save_settings() {
        check_ajax_referer( 'likoton_debug_logs_save_settings', 'likoton_debug_logs_nonce' );

        if ( ! current_user_can( get_option( 'likoton_debug_logs_capability', 'manage_options' ) ) ) {
            wp_die( -1 );
        }

        $theme      = self::sanitize_theme( isset( $_POST['likoton_debug_logs_theme'] ) ? sanitize_key( wp_unslash( $_POST['likoton_debug_logs_theme'] ) ) : '' );
        $ignore_enabled = isset( $_POST['likoton_debug_logs_ignore_enabled'] ) ? 1 : 0;
        $language       = self::sanitize_language( isset( $_POST['likoton_debug_logs_language'] ) ? sanitize_text_field( wp_unslash( $_POST['likoton_debug_logs_language'] ) ) : '' );
        $capability = isset( $_POST['likoton_debug_logs_capability'] )
            ? sanitize_text_field( wp_unslash( $_POST['likoton_debug_logs_capability'] ) )
            : 'manage_options';

        $retention = isset( $_POST['likoton_debug_logs_retention'] )
            ? sanitize_text_field( wp_unslash( $_POST['likoton_debug_logs_retention'] ) )
            : '1m';

        $dedup_interval = isset( $_POST['likoton_debug_logs_dedup_interval'] )
            ? (int) $_POST['likoton_debug_logs_dedup_interval']
            : 0;

        if ( ! in_array( $dedup_interval, self::get_dedup_intervals(), true ) ) {
            $dedup_interval = 0;
        }

            $levels = isset( $_POST['likoton_debug_logs_enabled_levels'] )
                ? array_map( 'sanitize_text_field', wp_unslash( (array) $_POST['likoton_debug_logs_enabled_levels'] ) )
                : [];

        update_option( 'likoton_debug_logs_enabled_levels', $levels );
        update_option( 'likoton_debug_logs_theme', $theme );
        update_option( 'likoton_debug_logs_ignore_enabled', $ignore_enabled );
        update_option( 'likoton_debug_logs_language', $language );
        update_option( 'likoton_debug_logs_capability', $capability );
        update_option( 'likoton_debug_logs_retention', $retention );
        update_option( 'likoton_debug_logs_dedup_interval', $dedup_interval );

        wp_clear_scheduled_hook( 'likoton_debug_logs_cleanup_logs' );

        switch ( $retention ) {
            case '30m':
                wp_schedule_event( time() + 30 * 60, 'likoton_debug_logs_every_30_minutes', 'likoton_debug_logs_cleanup_logs' );
                break;

            case '1h':
                wp_schedule_event( time() + 60 * 60, 'likoton_debug_logs_every_hour', 'likoton_debug_logs_cleanup_logs' );
                break;

            default:
                wp_schedule_event( time() + DAY_IN_SECONDS, 'daily', 'likoton_debug_logs_cleanup_logs' );
        }

        wp_send_json_success();
        wp_die();
    }

    /* infinite scroll */
    public static function ajax_load_more_logs() {
        check_ajax_referer( 'likoton_debug_logs_load_more_logs', 'likoton_debug_logs_nonce' );

        if ( ! current_user_can( get_option( 'likoton_debug_logs_capability', 'manage_options' ) ) ) {
            wp_die( -1 );
        }

        $page   = isset( $_GET['page_num'] ) ? max( 1, (int) $_GET['page_num'] ) : 1;
        $search = isset( $_GET['s'] ) ? sanitize_text_field( wp_unslash( $_GET['s'] ) ) : '';
        $level  = isset( $_GET['level'] ) ? sanitize_text_field( wp_unslash( $_GET['level'] ) ) : '';
        $source = isset( $_GET['source'] ) ? sanitize_text_field( wp_unslash( $_GET['source'] ) ) : '';
        $last_raw = isset( $_GET['last'] ) ? sanitize_text_field( wp_unslash( $_GET['last'] ) ) : 50;

        if ( $last_raw === 'all' || $last_raw === 'range' ) {
            wp_send_json_success( [ 'html' => '', 'done' => true ] );
        }

        $time_windowed = in_array( $last_raw, [ 'hour', 'today', 'week' ], true );

        if ( $time_windowed ) {
            $per_page = 100;
        } else {
            $per_page = (int) $last_raw;
            if ( $per_page <= 0 ) {
                $per_page = 50;
            }
        }

        [ $orderby, $order ] = self::get_sort_args();

        $logs = Likoton_Debug_Logs_Installer::get_logs( [
            'search'   => $search,
            'level'    => $level,
            'source'   => $source,
            'page'     => $page,
            'per_page' => $per_page,
            'since'    => $time_windowed ? self::compute_since( $last_raw ) : '',
            'orderby'  => $orderby,
            'order'    => $order,
        ] );

        ob_start();

        foreach ( $logs as $row ) {
            self::render_log_row( $row );
        }

        $html = ob_get_clean();

        if ( empty( $logs ) ) {
            wp_send_json_success( [ 'html' => '', 'done' => true ] );
            return;
        }

        wp_send_json_success( [ 'html' => $html, 'done' => false ] );
    }

    /* Delete the selected log rows (ids sent as one comma-separated field to stay under max_input_vars). */
    public static function ajax_delete_selected() {
        check_ajax_referer( 'likoton_debug_logs_delete_selected', 'likoton_debug_logs_nonce' );

        if ( ! current_user_can( get_option( 'likoton_debug_logs_capability', 'manage_options' ) ) ) {
            wp_send_json_error( null, 403 );
        }

        $raw_ids = isset( $_POST['ids'] ) ? sanitize_text_field( wp_unslash( $_POST['ids'] ) ) : '';
        $ids     = self::parse_ids( $raw_ids );

        if ( empty( $ids ) ) {
            wp_send_json_error( null, 400 );
        }

        global $wpdb;
        $table   = $wpdb->prefix . Likoton_Debug_Logs_Installer::TABLE_NAME;
        $deleted = 0;

        foreach ( array_chunk( $ids, 500 ) as $chunk ) {
            $placeholders = implode( ',', array_fill( 0, count( $chunk ), '%d' ) );

            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
            $deleted += (int) $wpdb->query( $wpdb->prepare( "DELETE FROM `{$table}` WHERE id IN ( {$placeholders} )", $chunk ) );
        }

        wp_send_json_success( [ 'deleted' => $deleted ] );
    }

    /* Only a shipped language (or '' for "System default") may be stored. */
    private static function sanitize_language( $language ) {
        return isset( Likoton_Debug_Logs_Installer::get_available_languages()[ $language ] ) ? $language : '';
    }

    private static function sanitize_theme( $theme ) {
        return in_array( $theme, [ 'system', 'light', 'dark' ], true ) ? $theme : 'system';
    }

    /* Whether the "ignore selected records" feature is switched on in the settings. */
    public static function is_ignore_enabled() {
        return (bool) get_option( 'likoton_debug_logs_ignore_enabled', 0 );
    }

    /* Add the selected log rows to the ignore list (identity: level + source + message). */
    public static function ajax_ignore_selected() {
        check_ajax_referer( 'likoton_debug_logs_ignore_selected', 'likoton_debug_logs_nonce' );

        if ( ! current_user_can( get_option( 'likoton_debug_logs_capability', 'manage_options' ) ) || ! self::is_ignore_enabled() ) {
            wp_send_json_error( null, 403 );
        }

        $raw_ids = isset( $_POST['ids'] ) ? sanitize_text_field( wp_unslash( $_POST['ids'] ) ) : '';
        $ids     = self::parse_ids( $raw_ids );

        if ( empty( $ids ) ) {
            wp_send_json_error( null, 400 );
        }

        global $wpdb;
        $logs_table    = $wpdb->prefix . Likoton_Debug_Logs_Installer::TABLE_NAME;
        $ignored_table = $wpdb->prefix . Likoton_Debug_Logs_Installer::IGNORED_TABLE_NAME;
        $now           = current_time( 'mysql', true );
        $added         = 0;

        foreach ( array_chunk( $ids, 500 ) as $chunk ) {
            $placeholders = implode( ',', array_fill( 0, count( $chunk ), '%d' ) );

            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
            $rows = $wpdb->get_results( $wpdb->prepare( "SELECT level, source, message FROM `{$logs_table}` WHERE id IN ( {$placeholders} )", $chunk ) );

            foreach ( (array) $rows as $row ) {
                // INSERT IGNORE + the unique signature key: ignoring the same log twice is a no-op.
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
                $added += (int) $wpdb->query( $wpdb->prepare(
                    "INSERT IGNORE INTO `{$ignored_table}` (signature, level, source, message, occurrences, created_at) VALUES (%s, %s, %s, %s, 0, %s)", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
                    Likoton_Debug_Logs_Installer::get_signature( $row->level, $row->source, $row->message ),
                    $row->level,
                    $row->source,
                    $row->message,
                    $now
                ) );
            }
        }

        wp_send_json_success( [ 'added' => $added ] );
    }

    /* Remove records from the ignore list so identical logs are stored again. */
    public static function ajax_unignore_selected() {
        check_ajax_referer( 'likoton_debug_logs_unignore_selected', 'likoton_debug_logs_nonce' );

        if ( ! current_user_can( get_option( 'likoton_debug_logs_capability', 'manage_options' ) ) ) {
            wp_send_json_error( null, 403 );
        }

        $raw_ids = isset( $_POST['ids'] ) ? sanitize_text_field( wp_unslash( $_POST['ids'] ) ) : '';
        $ids     = self::parse_ids( $raw_ids );

        if ( empty( $ids ) ) {
            wp_send_json_error( null, 400 );
        }

        global $wpdb;
        $table        = $wpdb->prefix . Likoton_Debug_Logs_Installer::IGNORED_TABLE_NAME;
        $placeholders = implode( ',', array_fill( 0, count( $ids ), '%d' ) );

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
        $deleted = (int) $wpdb->query( $wpdb->prepare( "DELETE FROM `{$table}` WHERE id IN ( {$placeholders} )", $ids ) );

        wp_send_json_success( [ 'deleted' => $deleted ] );
    }

    /* Parse a comma-separated list of ids into unique positive integers. */
    private static function parse_ids( $raw ) {
        $ids = array_map( 'absint', explode( ',', (string) $raw ) );
        $ids = array_filter( $ids );

        return array_values( array_unique( $ids ) );
    }

    /* Render a single log table row (shared by the page render and infinite scroll). */
    private static function render_log_row( $row ) {
        ?>
        <tr>
            <td class="column-cb"><input type="checkbox" class="ldl-row-cb" value="<?php echo (int) $row->id; ?>" aria-label="<?php
                /* translators: %d: log ID */
                echo esc_attr( sprintf( __( 'Select log %d', 'likoton-debug-logs' ), (int) $row->id ) );
            ?>" /></td>
            <td><?php echo (int) $row->id; ?></td>
            <td><span class="ldl-badge ldl-level-<?php echo esc_attr( $row->level ); ?>"><?php echo esc_html( self::format_level( $row->level ) ); ?></span></td>
            <td><span class="ldl-badge ldl-source-<?php echo esc_attr( $row->source ); ?>"><?php echo esc_html( $row->source ); ?></span></td>
            <td><?php echo esc_html( $row->message ); ?></td>
            <td><?php echo wp_kses( self::format_local_date( $row->created_at ), [ 'span' => [ 'title' => [] ] ] ); ?></td>
        </tr>
        <?php
    }

    /* Automatic log cleanup */

    public static function cleanup_logs() {
        $retention = get_option( 'likoton_debug_logs_retention', '1m' );

        switch ( $retention ) {
            case '30m': $interval = '30 minutes'; break;
            case '1h':  $interval = '1 hour';     break;
            case '12h': $interval = '12 hours';   break;
            case '1d':  $interval = '1 day';      break;
            case '1w':  $interval = '7 days';     break;
            case '2w':  $interval = '14 days';    break;
            case '1m':  $interval = '30 days';    break;
            default:    $interval = '30 days';
        }

        global $wpdb;
        $table = $wpdb->prefix . Likoton_Debug_Logs_Installer::TABLE_NAME;

        $date_threshold = gmdate( 'Y-m-d H:i:s', strtotime( "-{$interval}" ) );

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $wpdb->query(
            $wpdb->prepare(
                // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
                "DELETE FROM `{$table}` WHERE created_at < %s",
                $date_threshold
            )
        );
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $wpdb->query( "OPTIMIZE TABLE `{$table}`" );
    }

    /* Register admin menu */
    public static function menu() {
        $capability = get_option( 'likoton_debug_logs_capability', 'manage_options' );

        // Main menu
        add_menu_page(
            __( 'Logs', 'likoton-debug-logs' ),
            'LiKoToN Logs',
            $capability,
            'likoton-debug-logs-logs',
            [ __CLASS__, 'render_logs_page' ],
            'dashicons-list-view',
            80
        );

        // Submenu: Logs
        add_submenu_page(
            'likoton-debug-logs-logs',
            __( 'Logs', 'likoton-debug-logs' ),
            __( 'Logs', 'likoton-debug-logs' ),
            $capability,
            'likoton-debug-logs-logs',
            [ __CLASS__, 'render_logs_page' ]
        );

        // Submenu: Ignored (only when the "ignore selected records" setting is on)
        if ( self::is_ignore_enabled() ) {
            add_submenu_page(
                'likoton-debug-logs-logs',
                __( 'Ignored', 'likoton-debug-logs' ),
                __( 'Ignored', 'likoton-debug-logs' ),
                $capability,
                'likoton-debug-logs-ignored',
                [ __CLASS__, 'render_ignored_page' ]
            );
        }

        // Submenu: Settings
        add_submenu_page(
            'likoton-debug-logs-logs',
            __( 'Settings', 'likoton-debug-logs' ),
            __( 'Settings', 'likoton-debug-logs' ),
            $capability,
            'likoton-debug-logs-settings',
            [ __CLASS__, 'render_settings_page' ]
        );

        // Hidden submenu: Donation
        add_submenu_page(
            'likoton-debug-logs-logs',
            __( 'Donation', 'likoton-debug-logs' ),
            __( 'Donation', 'likoton-debug-logs' ),
            $capability,
            'likoton-debug-logs-donation',
            [ __CLASS__, 'render_donation_page' ]
        );
    }

    /* Header */
    public static function render_header() {
        ?>
        <div class="ldl-head">
            <h1>
                <span class="dashicons dashicons-list-view" aria-hidden="true"></span>
                LiKoToN Debug Logs
            </h1>
            <div class="ldl-tools">
                <span class="ldl-save" id="ldl-save" role="status" aria-live="polite" hidden><i aria-hidden="true"></i><span id="ldl-save-text"><?php esc_html_e( 'Saved', 'likoton-debug-logs' ); ?></span><button type="button" class="ldl-link ldl-retry" id="ldl-retry" hidden><?php esc_html_e( 'Error – retry', 'likoton-debug-logs' ); ?></button></span>
            </div>
        </div>
        <hr class="wp-header-end" />
        <?php
    }

    /* Tabs in display order: slug => title. */
    private static function get_tabs() {
        return [
            'logs'     => __( 'Logs', 'likoton-debug-logs' ),
            'ignored'  => __( 'Ignored', 'likoton-debug-logs' ),
            'settings' => __( 'Settings', 'likoton-debug-logs' ),
            'donation' => __( 'Donation', 'likoton-debug-logs' ),
        ];
    }

    public static function render_logs_page() {
        self::render_app( 'logs' );
    }

    public static function render_ignored_page() {
        self::render_app( 'ignored' );
    }

    public static function render_settings_page() {
        self::render_app( 'settings' );
    }

    public static function render_donation_page() {
        self::render_app( 'donation' );
    }

    /* Whether the current request is for the given tab's page. */
    private static function is_requested_page( $slug ) {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only comparison, no state change
        return isset( $_GET['page'] ) && 'likoton-debug-logs-' . $slug === sanitize_key( wp_unslash( $_GET['page'] ) );
    }

    /* The whole screen: every tab is rendered at once and switched in the browser. */
    private static function render_app( $active ) {
        $tabs = self::get_tabs();

        // The "Ignored" tab exists only while the feature is switched on.
        if ( ! self::is_ignore_enabled() ) {
            unset( $tabs['ignored'] );
        }

        if ( ! isset( $tabs[ $active ] ) ) {
            $active = 'logs';
        }
        ?>
        <div class="wrap">
            <div id="ldl-app" class="ldl-app">
                <?php
                self::render_header();

                // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only flag set by wp_safe_redirect after nonce-verified delete
                if ( isset( $_GET['deleted'] ) ) : ?>
                    <div class="notice notice-success is-dismissible">
                        <p><?php esc_html_e( 'All logs deleted.', 'likoton-debug-logs' ); ?></p>
                    </div>
                <?php endif; ?>

                <?php self::render_tabs( $tabs, $active ); ?>

                <?php foreach ( $tabs as $slug => $title ) : ?>
                    <div class="ldl-pane" role="tabpanel" id="ldl-panel-<?php echo esc_attr( $slug ); ?>" aria-labelledby="ldl-tab-<?php echo esc_attr( $slug ); ?>" data-tab="<?php echo esc_attr( $slug ); ?>"<?php echo $slug === $active ? '' : ' hidden'; ?>>
                        <?php
                        switch ( $slug ) {
                            case 'logs':
                                self::render_logs_content();
                                break;
                            case 'ignored':
                                self::render_ignored_content();
                                break;
                            case 'settings':
                                self::render_settings_content();
                                break;
                            case 'donation':
                                self::render_donation_content();
                                break;
                        }
                        ?>
                    </div>
                <?php endforeach; ?>

                <div id="ldl-toast" class="ldl-toast" style="display:none;"></div>

                <?php self::render_confirm_modal(); ?>
            </div>
        </div>
        <?php
    }

    /* Ignored tab: the list of ignored records with their repeat counters. */
    private static function render_ignored_content() {
        // phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only filter/sort preferences, no state change
        // The Logs tab uses the same parameter names, so read them only on this tab's own page.
        $query  = self::is_requested_page( 'ignored' ) ? $_GET : [];
        $search = isset( $query['s'] ) ? sanitize_text_field( wp_unslash( $query['s'] ) ) : '';
        $level  = isset( $query['level'] ) ? sanitize_text_field( wp_unslash( $query['level'] ) ) : '';
        $source = isset( $query['source'] ) ? sanitize_text_field( wp_unslash( $query['source'] ) ) : '';
        $orderby = isset( $query['orderby'] ) ? sanitize_key( wp_unslash( $query['orderby'] ) ) : 'created_at';
        $order   = isset( $query['order'] ) ? sanitize_key( wp_unslash( $query['order'] ) ) : 'desc';
        // phpcs:enable WordPress.Security.NonceVerification.Recommended

        if ( ! in_array( $orderby, Likoton_Debug_Logs_Installer::get_ignored_sortable(), true ) ) {
            $orderby = 'created_at';
        }

        $order = ( 'asc' === strtolower( $order ) ) ? 'asc' : 'desc';

        $rows = Likoton_Debug_Logs_Installer::get_ignored( [
            'search'  => $search,
            'level'   => $level,
            'source'  => $source,
            'orderby' => $orderby,
            'order'   => $order,
        ] );

        $sort_class = function ( $column ) use ( $orderby, $order ) {
            if ( $column !== $orderby ) {
                return '';
            }
            return ' sorted-column ' . ( 'asc' === $order ? 'sorted-asc' : 'sorted-desc' );
        };

        $total = count( $rows );
        ?>
            <p class="description ldl-ignored-intro">
                <?php esc_html_e( 'Logs identical to the records below (same level, source and message) are not saved to the database. Their repeats are only counted here. Delete a record to start saving such logs again.', 'likoton-debug-logs' ); ?>
            </p>

            <div class="ldl-card"><div class="ldl-in">
            <form id="ldl-ignored-filters" method="get" action="<?php echo esc_url( admin_url( 'admin.php' ) ); ?>">
                <input type="hidden" name="page" value="likoton-debug-logs-ignored" />
                <input type="hidden" name="orderby" id="ldl-ignored-orderby" value="<?php echo esc_attr( $orderby ); ?>" />
                <input type="hidden" name="order" id="ldl-ignored-order" value="<?php echo esc_attr( $order ); ?>" />

                <div class="ldl-filters">
                    <div class="ldl-search-wrapper">
                        <input type="search" name="s" value="<?php echo esc_attr( $search ); ?>"
                               placeholder="<?php esc_attr_e( 'Search ignored records…', 'likoton-debug-logs' ); ?>" />
                        <span class="ldl-clear-search">×</span>
                    </div>

                    <select name="level">
                        <option value=""><?php esc_html_e( 'All levels', 'likoton-debug-logs' ); ?></option>
                        <?php foreach ( Likoton_Debug_Logs_Installer::get_ignored_filter_values( 'level' ) as $lvl ) : ?>
                            <option value="<?php echo esc_attr( $lvl ); ?>" <?php selected( $level, $lvl ); ?>><?php echo esc_html( self::format_level( $lvl ) ); ?></option>
                        <?php endforeach; ?>
                    </select>

                    <select name="source">
                        <option value=""><?php esc_html_e( 'All sources', 'likoton-debug-logs' ); ?></option>
                        <?php foreach ( Likoton_Debug_Logs_Installer::get_ignored_filter_values( 'source' ) as $src ) : ?>
                            <option value="<?php echo esc_attr( $src ); ?>" <?php selected( $source, $src ); ?>><?php echo esc_html( $src ); ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
            </form>

            <div id="ldl-ignored-results">
                <div class="ldl-toolbar" id="ldl-ignored-toolbar">
                    <div class="ldl-toolbar-actions">
                        <input type="checkbox" id="ldl-ignored-select-all" aria-label="<?php esc_attr_e( 'Select all', 'likoton-debug-logs' ); ?>" <?php disabled( 0 === $total ); ?> />

                        <button type="button" class="ldl-bulk-action" id="ldl-ignored-delete" disabled
                                title="<?php esc_attr_e( 'Stop ignoring', 'likoton-debug-logs' ); ?>"
                                aria-label="<?php esc_attr_e( 'Stop ignoring', 'likoton-debug-logs' ); ?>">
                            <span class="dashicons dashicons-trash"></span>
                        </button>
                    </div>

                    <div class="ldl-toolbar-info" id="ldl-ignored-info" aria-live="polite">
                        <?php
                        /* translators: %d: number of ignored records shown in the table */
                        echo esc_html( sprintf( __( 'Records: %d', 'likoton-debug-logs' ), $total ) );
                        ?>
                    </div>
                </div>

                <div class="ldl-ignored-wrapper">
                    <table id="ldl-ignored-table" class="wp-list-table widefat fixed striped ldl-logs ldl-ignored">
                        <thead>
                        <tr>
                            <th class="column-cb"></th>
                            <th class="column-level<?php echo esc_attr( $sort_class( 'level' ) ); ?>" data-orderby="level"><?php esc_html_e( 'Level', 'likoton-debug-logs' ); ?></th>
                            <th class="column-source<?php echo esc_attr( $sort_class( 'source' ) ); ?>" data-orderby="source"><?php esc_html_e( 'Source', 'likoton-debug-logs' ); ?></th>
                            <th class="column-message<?php echo esc_attr( $sort_class( 'message' ) ); ?>" data-orderby="message"><?php esc_html_e( 'Message', 'likoton-debug-logs' ); ?></th>
                            <th class="column-count<?php echo esc_attr( $sort_class( 'occurrences' ) ); ?>" data-orderby="occurrences"><?php esc_html_e( 'Occurrences', 'likoton-debug-logs' ); ?></th>
                            <th class="column-date<?php echo esc_attr( $sort_class( 'last_seen_at' ) ); ?>" data-orderby="last_seen_at"><?php esc_html_e( 'Last seen', 'likoton-debug-logs' ); ?></th>
                            <th class="column-date<?php echo esc_attr( $sort_class( 'created_at' ) ); ?>" data-orderby="created_at"><?php esc_html_e( 'Added', 'likoton-debug-logs' ); ?></th>
                        </tr>
                        </thead>
                        <tbody>
                        <?php if ( $rows ) : ?>
                            <?php foreach ( $rows as $row ) : ?>
                                <tr>
                                    <td class="column-cb"><input type="checkbox" class="ldl-ignored-cb" value="<?php echo (int) $row->id; ?>" aria-label="<?php
                                        /* translators: %d: ignored record ID */
                                        echo esc_attr( sprintf( __( 'Select record %d', 'likoton-debug-logs' ), (int) $row->id ) );
                                    ?>" /></td>
                                    <td><span class="ldl-badge ldl-level-<?php echo esc_attr( $row->level ); ?>"><?php echo esc_html( self::format_level( $row->level ) ); ?></span></td>
                                    <td><span class="ldl-badge ldl-source-<?php echo esc_attr( $row->source ); ?>"><?php echo esc_html( $row->source ); ?></span></td>
                                    <td><?php echo esc_html( $row->message ); ?></td>
                                    <td class="column-count"><?php echo esc_html( number_format_i18n( (int) $row->occurrences ) ); ?></td>
                                    <td><?php echo $row->last_seen_at ? wp_kses( self::format_local_date( $row->last_seen_at ), [ 'span' => [ 'title' => [] ] ] ) : '&mdash;'; ?></td>
                                    <td><?php echo wp_kses( self::format_local_date( $row->created_at ), [ 'span' => [ 'title' => [] ] ] ); ?></td>
                                </tr>
                            <?php endforeach; ?>
                        <?php else : ?>
                            <tr class="ldl-ignored-empty">
                                <td colspan="7"><?php esc_html_e( 'No ignored records.', 'likoton-debug-logs' ); ?></td>
                            </tr>
                        <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
            </div></div>
        <?php
    }

    /* Markup of the styled confirmation dialog (texts are overridden from JS per action). */
    private static function render_confirm_modal() {
        ?>
        <div class="ldl-modal" id="ldl-confirm-modal" hidden>
            <div class="ldl-modal-backdrop" data-ldl-modal-close></div>
            <div class="ldl-modal-dialog" role="alertdialog" aria-modal="true" aria-labelledby="ldl-modal-title" aria-describedby="ldl-modal-message">
                <h2 class="ldl-modal-heading">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M12 3l10 18H2z"/><path d="M12 10v5M12 18v.01"/></svg>
                    <span id="ldl-modal-title"><?php esc_html_e( 'Delete selected logs', 'likoton-debug-logs' ); ?></span>
                </h2>
                <p class="ldl-modal-message" id="ldl-modal-message"><?php esc_html_e( 'Delete the selected logs? This cannot be undone.', 'likoton-debug-logs' ); ?></p>
                <p class="ldl-modal-meta" id="ldl-modal-meta"></p>
                <div class="ldl-modal-actions">
                    <button type="button" class="button" id="ldl-modal-cancel" data-ldl-modal-close><?php esc_html_e( 'Cancel', 'likoton-debug-logs' ); ?></button>
                    <button type="button" class="button ldl-danger" id="ldl-modal-confirm"><?php esc_html_e( 'Delete', 'likoton-debug-logs' ); ?></button>
                </div>
            </div>
        </div>
        <?php
    }

    /* Settings tab */
    private static function render_settings_content() {

        $enabled_levels = get_option( 'likoton_debug_logs_enabled_levels', [] );
        $cron_disabled = defined('DISABLE_WP_CRON') && DISABLE_WP_CRON;

        if ( isset( $_POST['likoton_debug_logs_settings_action'] ) && check_admin_referer( 'likoton_debug_logs_save_settings' ) ) {

            $theme      = self::sanitize_theme( isset( $_POST['likoton_debug_logs_theme'] ) ? sanitize_key( wp_unslash( $_POST['likoton_debug_logs_theme'] ) ) : '' );
            $ignore_enabled = isset( $_POST['likoton_debug_logs_ignore_enabled'] ) ? 1 : 0;
            $language       = self::sanitize_language( isset( $_POST['likoton_debug_logs_language'] ) ? sanitize_text_field( wp_unslash( $_POST['likoton_debug_logs_language'] ) ) : '' );
            $capability = isset( $_POST['likoton_debug_logs_capability'] )
                ? sanitize_text_field( wp_unslash( $_POST['likoton_debug_logs_capability'] ) )
                : 'manage_options';

            $cron_disabled = defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON;
            $retention = isset( $_POST['likoton_debug_logs_retention'] )
                ? sanitize_text_field( wp_unslash( $_POST['likoton_debug_logs_retention'] ) )
                : '1m';

            $dedup_interval = isset( $_POST['likoton_debug_logs_dedup_interval'] )
                ? (int) $_POST['likoton_debug_logs_dedup_interval']
                : 0;

            if ( ! in_array( $dedup_interval, self::get_dedup_intervals(), true ) ) {
                $dedup_interval = 0;
            }

            $levels = isset( $_POST['likoton_debug_logs_enabled_levels'] )
                ? array_map( 'sanitize_text_field', wp_unslash( (array) $_POST['likoton_debug_logs_enabled_levels'] ) )
                : [];

            update_option( 'likoton_debug_logs_enabled_levels', $levels );
            update_option( 'likoton_debug_logs_theme', $theme );
            update_option( 'likoton_debug_logs_ignore_enabled', $ignore_enabled );
            update_option( 'likoton_debug_logs_language', $language );
            update_option( 'likoton_debug_logs_capability', $capability );
            update_option( 'likoton_debug_logs_retention', $retention );
            update_option( 'likoton_debug_logs_dedup_interval', $dedup_interval );

            $enabled_levels = $levels;
        }

        $theme          = Likoton_Debug_Logs_Assets::get_theme();
        $ignore_enabled = self::is_ignore_enabled();
        $language       = Likoton_Debug_Logs_Installer::get_selected_language();
        $capability     = get_option( 'likoton_debug_logs_capability', 'manage_options' );
        $retention      = get_option( 'likoton_debug_logs_retention', '1m' );
        $dedup_interval = (int) get_option( 'likoton_debug_logs_dedup_interval', 0 );

    ?>

        <form method="post" id="ldl-settings-form">
                <?php wp_nonce_field( 'likoton_debug_logs_save_settings', 'likoton_debug_logs_nonce' ); ?>
                <input type="hidden" name="likoton_debug_logs_settings_action" value="1" />

                    <div class="ldl-card">
                        <h3><?php esc_html_e( 'Basics', 'likoton-debug-logs' ); ?></h3>
                        <div class="ldl-in">
                        <div class="ldl-row">
                            <div class="ldl-l"><span class="ldl-lt" id="ldl-theme-label"><?php esc_html_e( 'Panel theme', 'likoton-debug-logs' ); ?></span></div>
                            <div class="ldl-c">
                                <input type="hidden" name="likoton_debug_logs_theme" id="likoton_debug_logs_theme" value="<?php echo esc_attr( $theme ); ?>" />
                                <div class="ldl-seg" role="radiogroup" aria-labelledby="ldl-theme-label">
                                    <?php
                                    $themes = [
                                        'system' => __( 'System', 'likoton-debug-logs' ),
                                        'light'  => __( 'Light', 'likoton-debug-logs' ),
                                        'dark'   => __( 'Dark', 'likoton-debug-logs' ),
                                    ];
                                    foreach ( $themes as $value => $label ) :
                                        ?>
                                        <button type="button" role="radio" data-value="<?php echo esc_attr( $value ); ?>" aria-checked="<?php echo $theme === $value ? 'true' : 'false'; ?>" tabindex="<?php echo $theme === $value ? '0' : '-1'; ?>"><?php echo esc_html( $label ); ?></button>
                                    <?php endforeach; ?>
                                </div>
                            </div>
                        </div>
                        <div class="ldl-row">
                            <div class="ldl-l"><label for="likoton_debug_logs_language"><?php esc_html_e( 'Language', 'likoton-debug-logs' ); ?></label></div>
                            <div class="ldl-c">
                            <select name="likoton_debug_logs_language" id="likoton_debug_logs_language">
                                <option value="" <?php selected( $language, '' ); ?>><?php esc_html_e( 'System default', 'likoton-debug-logs' ); ?></option>
                                <?php foreach ( Likoton_Debug_Logs_Installer::get_available_languages() as $code => $name ) : ?>
                                    <option value="<?php echo esc_attr( $code ); ?>" <?php selected( $language, $code ); ?>><?php echo esc_html( $name ); ?></option>
                                <?php endforeach; ?>
                            </select>
                            </div>
                        </div>
                        </div>
                    </div>

                    <div class="ldl-card">
                        <h3><?php esc_html_e( 'Recording', 'likoton-debug-logs' ); ?></h3>
                        <div class="ldl-in">
                        <div class="ldl-row">
                            <div class="ldl-l"><label for="likoton_debug_logs_retention"><?php esc_html_e( 'Log retention', 'likoton-debug-logs' ); ?></label></div>
                            <div class="ldl-c">
                            <select name="likoton_debug_logs_retention" id="likoton_debug_logs_retention" <?php disabled( $cron_disabled ); ?>>
                                <option value="30m" <?php selected( $retention, '30m' ); ?>><?php esc_html_e( '30 minutes', 'likoton-debug-logs' ); ?></option>
                                <option value="1h" <?php selected( $retention, '1h' ); ?>><?php esc_html_e( '1 hour', 'likoton-debug-logs' ); ?></option>
                                <option value="12h" <?php selected( $retention, '12h' ); ?>><?php esc_html_e( '12 hours', 'likoton-debug-logs' ); ?></option>
                                <option value="1d"  <?php selected( $retention, '1d' ); ?>><?php esc_html_e( '1 day', 'likoton-debug-logs' ); ?></option>
                                <option value="1w"  <?php selected( $retention, '1w' ); ?>><?php esc_html_e( '1 week', 'likoton-debug-logs' ); ?></option>
                                <option value="2w"  <?php selected( $retention, '2w' ); ?>><?php esc_html_e( '2 weeks', 'likoton-debug-logs' ); ?></option>
                                <option value="1m"  <?php selected( $retention, '1m' ); ?>><?php esc_html_e( '1 month', 'likoton-debug-logs' ); ?></option>
                            </select>
                            <?php if ( $cron_disabled ) : ?>
                                <p class="ldl-note ldl-note-error">
                                    <?php esc_html_e( 'WP-Cron is disabled. Log cleanup will not run automatically.', 'likoton-debug-logs' ); ?>
                                </p>
                            <?php endif; ?>
                            </div>
                        </div>
                        <div class="ldl-row ldl-row-top">
                            <div class="ldl-l"><span class="ldl-lt"><?php esc_html_e( 'Log levels to record', 'likoton-debug-logs' ); ?></span></div>
                            <div class="ldl-c">
                            <div class="ldl-levels-control">

                                <div class="ldl-levels-actions">
                                    <button type="button" class="button button-secondary ldl-select-all">
                                        <?php esc_html_e( 'Select all', 'likoton-debug-logs' ); ?>
                                    </button>

                                    <button type="button" class="button button-secondary ldl-deselect-all">
                                        <?php esc_html_e( 'Deselect all', 'likoton-debug-logs' ); ?>
                                    </button>
                                </div>


                                <div class="ldl-segmented">
                                    <?php foreach ( self::get_all_levels() as $lvl ) : ?>
                                        <label class="ldl-segment">
                                            <input type="checkbox"
                                                name="likoton_debug_logs_enabled_levels[]"
                                                value="<?php echo esc_attr( $lvl ); ?>"
                                                <?php checked( in_array( $lvl, $enabled_levels, true ) ); ?> />
                                            <span><?php echo esc_html( self::format_level( $lvl ) ); ?></span>
                                        </label>
                                    <?php endforeach; ?>
                                </div>
                            </div>
                            </div>
                        </div>
                        <div class="ldl-row ldl-row-top">
                            <div class="ldl-l"><label for="likoton_debug_logs_ignore_enabled"><?php esc_html_e( 'Ignore selected records', 'likoton-debug-logs' ); ?></label></div>
                            <div class="ldl-c">
                            <label class="components-form-toggle">
                                <input type="checkbox"
                                       class="components-form-toggle__input"
                                       name="likoton_debug_logs_ignore_enabled"
                                       id="likoton_debug_logs_ignore_enabled"
                                       value="1"
                                       <?php checked( $ignore_enabled ); ?> />
                                <span class="components-form-toggle__track"></span>
                                <span class="components-form-toggle__thumb"></span>
                            </label>
                            <p class="ldl-note"><?php esc_html_e( 'Adds an Ignore button to the logs and an Ignored tab. Logs identical to an ignored record (same level, source and message) are not saved to the database; only their occurrences are counted on the Ignored tab.', 'likoton-debug-logs' ); ?></p>
                            </div>
                        </div>
                        <div class="ldl-row ldl-row-top">
                            <div class="ldl-l"><label for="likoton_debug_logs_dedup_interval"><?php esc_html_e( "Don't log identical errors more often than every:", 'likoton-debug-logs' ); ?></label></div>
                            <div class="ldl-c">
                            <select name="likoton_debug_logs_dedup_interval" id="likoton_debug_logs_dedup_interval">
                                <option value="0" <?php selected( $dedup_interval, 0 ); ?>><?php esc_html_e( 'No limit', 'likoton-debug-logs' ); ?></option>
                                <option value="10" <?php selected( $dedup_interval, 10 ); ?>><?php esc_html_e( '10 seconds', 'likoton-debug-logs' ); ?></option>
                                <option value="30" <?php selected( $dedup_interval, 30 ); ?>><?php esc_html_e( '30 seconds', 'likoton-debug-logs' ); ?></option>
                                <option value="60" <?php selected( $dedup_interval, 60 ); ?>><?php esc_html_e( '1 minute', 'likoton-debug-logs' ); ?></option>
                                <option value="900" <?php selected( $dedup_interval, 900 ); ?>><?php esc_html_e( '15 minutes', 'likoton-debug-logs' ); ?></option>
                                <option value="1800" <?php selected( $dedup_interval, 1800 ); ?>><?php echo esc_html( _x( '30 minutes', 'dedup interval', 'likoton-debug-logs' ) ); ?></option>
                                <option value="3600" <?php selected( $dedup_interval, 3600 ); ?>><?php echo esc_html( _x( '1 hour', 'dedup interval', 'likoton-debug-logs' ) ); ?></option>
                            </select>
                            <p class="ldl-note"><?php esc_html_e( 'Skips writing a new log row when the same level, source and message was already logged within this time window.', 'likoton-debug-logs' ); ?></p>
                            </div>
                        </div>
                        </div>
                    </div>

                    <div class="ldl-card">
                        <h3><?php esc_html_e( 'Access', 'likoton-debug-logs' ); ?></h3>
                        <div class="ldl-in">
                        <div class="ldl-row ldl-row-top">
                            <div class="ldl-l"><label for="likoton_debug_logs_capability"><?php esc_html_e( 'Capability', 'likoton-debug-logs' ); ?></label></div>
                            <div class="ldl-c">
                            <select name="likoton_debug_logs_capability" id="likoton_debug_logs_capability">
                                <option value="manage_options" <?php selected( $capability, 'manage_options' ); ?>>
                                    <?php esc_html_e( 'Administrator (full access)', 'likoton-debug-logs' ); ?>
                                </option>
                                <option value="edit_posts" <?php selected( $capability, 'edit_posts' ); ?>>
                                    <?php esc_html_e( 'Editor (can edit posts)', 'likoton-debug-logs' ); ?>
                                </option>
                                <option value="list_users" <?php selected( $capability, 'list_users' ); ?>>
                                    <?php esc_html_e( 'Moderator (can list users)', 'likoton-debug-logs' ); ?>
                                </option>
                            </select>
                            <p class="ldl-note"><?php esc_html_e( 'Minimum capability required to view logs.', 'likoton-debug-logs' ); ?></p>
                            </div>
                        </div>
                        </div>
                    </div>

        </form>
        <?php
    }

    /* Donation tab */
    private static function render_donation_content() {
    ?>
        <p class="ldl-donation"><?php esc_html_e( 'If you like what I do, please consider a small donation to support further development.', 'likoton-debug-logs' ); ?></p>

        <div class="ldl-donation-box">
            <a href="https://buycoffee.to/likoton" target="_blank" rel="noopener noreferrer">
                <img src="<?php echo esc_url( LIKOTON_DEBUG_LOGS_PLUGIN_URL . 'images/buycoffee.png' ); ?>" alt="Buy me a coffee" />
            </a>
            <a href="https://revolut.me/piotr7c5k" target="_blank" rel="noopener noreferrer">
                <img src="<?php echo esc_url( LIKOTON_DEBUG_LOGS_PLUGIN_URL . 'images/revolut.png' ); ?>" alt="Buy me a coffee" />
            </a>
        </div>
        <p class="ldl-donation"><?php esc_html_e( 'Thank you!', 'likoton-debug-logs' ); ?></p>
    <?php
    }

    /* Render tabs navigation */
    private static function render_tabs( $tabs, $active ) {
        ?>
        <div class="ldl-tabswrap" id="ldl-tw">
            <nav class="health-check-tabs-wrapper ldl-tabs" id="ldl-tabs" role="tablist" aria-label="<?php esc_attr_e( 'Bookmark menu', 'likoton-debug-logs' ); ?>">
                <?php foreach ( $tabs as $slug => $title ) : ?>
                    <a class="health-check-tab ldl-tab<?php echo $slug === $active ? ' active' : ''; ?>" role="tab"
                        id="ldl-tab-<?php echo esc_attr( $slug ); ?>"
                        data-tab="<?php echo esc_attr( $slug ); ?>"
                        href="<?php echo esc_url( admin_url( 'admin.php?page=likoton-debug-logs-' . $slug ) ); ?>"
                        aria-controls="ldl-panel-<?php echo esc_attr( $slug ); ?>"
                        aria-selected="<?php echo $slug === $active ? 'true' : 'false'; ?>"
                        <?php echo $slug === $active ? 'aria-current="page"' : ''; ?>
                        tabindex="<?php echo $slug === $active ? '0' : '-1'; ?>"><?php echo esc_html( $title ); ?></a>
                <?php endforeach; ?>
            </nav>
        </div>
        <?php
    }

    /* Format log level */
    private static function format_level( $level ) {
        return ucwords( str_replace( '_', ' ', $level ) );
    }

    /* Compute the UTC datetime lower bound for the "hour" / "today" / "week" quick filters. */
    private static function compute_since( $last_raw ) {
        $now = current_datetime();

        switch ( $last_raw ) {
            case 'hour':
                $since = $now->modify( '-1 hour' );
                break;

            case 'today':
                $since = $now->setTime( 0, 0, 0 );
                break;

            case 'week':
                $since = $now->modify( '-7 days' );
                break;

            default:
                return '';
        }

        return $since->setTimezone( new \DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' );
    }

    /* Sanitize the requested sort column/direction against a whitelist. */
    private static function get_sort_args( $default_orderby = 'created_at', $default_order = 'desc' ) {
        $allowed_orderby = [ 'id', 'level', 'source', 'message', 'created_at' ];

        if ( ! in_array( $default_orderby, $allowed_orderby, true ) ) {
            $default_orderby = 'created_at';
        }

        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only sort preference, no state change
        $orderby = isset( $_GET['orderby'] ) ? sanitize_key( wp_unslash( $_GET['orderby'] ) ) : $default_orderby;
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only sort preference, no state change
        $order = isset( $_GET['order'] ) ? sanitize_key( wp_unslash( $_GET['order'] ) ) : $default_order;

        if ( ! in_array( $orderby, $allowed_orderby, true ) ) {
            $orderby = 'created_at';
        }

        $order = ( 'asc' === strtolower( $order ) ) ? 'ASC' : 'DESC';

        return [ $orderby, $order ];
    }

    /* Format UTC date to local WordPress time */
    public static function format_local_date( $utc_string ) {

        if ( empty( $utc_string ) ) {
            return '';
        }

        $timestamp = strtotime( $utc_string . ' UTC' );

        $local = wp_date(
            get_option( 'date_format' ) . ' ' . get_option( 'time_format' ),
            $timestamp
        );

        return sprintf(
            '<span title="%s UTC">%s</span>',
            esc_attr( $utc_string ),
            esc_html( $local )
        );
    }

    /* Delete logs */
    public static function handle_delete_logs() {

        if ( ! current_user_can( get_option( 'likoton_debug_logs_capability', 'manage_options' ) ) ) {
            wp_die( 'No permission' );
        }

        check_admin_referer( 'likoton_debug_logs_delete_logs', 'likoton_debug_logs_delete_logs_nonce' );

        global $wpdb;
        $table = $wpdb->prefix . Likoton_Debug_Logs_Installer::TABLE_NAME;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $wpdb->query( "TRUNCATE TABLE $table" );

        wp_safe_redirect( admin_url( 'admin.php?page=likoton-debug-logs-logs&deleted=1' ) );
        exit;
    }

    /* Export logs */
    public static function handle_export_logs() {

        if ( ! current_user_can( get_option( 'likoton_debug_logs_capability', 'manage_options' ) ) ) {
            wp_die( 'No permission' );
        }

        check_admin_referer( 'likoton_debug_logs_export_logs', 'likoton_debug_logs_export_logs_nonce' );

        global $wpdb;
        $table = $wpdb->prefix . Likoton_Debug_Logs_Installer::TABLE_NAME;

        // Optional subset: ids of the rows selected in the logs table (empty = export everything).
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified above via check_admin_referer
        $raw_ids = isset( $_POST['ids'] ) ? sanitize_text_field( wp_unslash( $_POST['ids'] ) ) : '';

        if ( '' !== $raw_ids ) {
            $ids  = self::parse_ids( $raw_ids );
            $rows = [];

            if ( ! empty( $ids ) ) {
                $placeholders = implode( ',', array_fill( 0, count( $ids ), '%d' ) );

                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- export query, caching not applicable
                $rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM `{$table}` WHERE id IN ( {$placeholders} ) ORDER BY id ASC", $ids ), ARRAY_A );
            }
        } else {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- export query, caching not applicable
            $rows = $wpdb->get_results(
                // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
                "SELECT * FROM `{$table}` ORDER BY id ASC",
                ARRAY_A
            );
        }

        nocache_headers();
        header( 'Content-Type: text/csv; charset=utf-8' );
        header( 'Content-Disposition: attachment; filename=likoton-debug-logs.csv' );

        $output = fopen( 'php://output', 'w' );

        if ( ! empty( $rows ) ) {
            $headers = array_keys( $rows[0] );
            $headers = array_map( function( $h ) {
                return $h === 'created_at' ? 'created_at_utc' : $h;
            }, $headers );

            $headers[] = 'created_at_local';

            fputcsv( $output, $headers, ',', '"', '\\' );

            foreach ( $rows as $row ) {
                $row['created_at_utc'] = $row['created_at'];
                unset( $row['created_at'] );

                $timestamp = strtotime( $row['created_at_utc'] . ' UTC' );
                $row['created_at_local'] = wp_date(
                    get_option( 'date_format' ) . ' ' . get_option( 'time_format' ),
                    $timestamp
                );

                fputcsv( $output, $row, ',', '"', '\\' );
            }
        }

        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
        fclose( $output );
        exit;
    }

    /* Render logs table and filters */
    public static function render_logs_content() {

        $filter_keys = [ 's', 'level', 'source', 'last', 'date_from', 'date_to' ];
        $user_id     = get_current_user_id();

        // Every tab is rendered on every screen, so the query string belongs to this list only on its own page.
        $own_request = self::is_requested_page( 'logs' );

        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only presence check, no state change
        $has_explicit_filters = $own_request && (bool) array_filter( $filter_keys, function( $key ) {
            return isset( $_GET[ $key ] ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        } );

        if ( $has_explicit_filters ) {
            // phpcs:disable WordPress.Security.NonceVerification.Recommended
            $search    = isset( $_GET['s'] )         ? sanitize_text_field( wp_unslash( $_GET['s'] ) )         : '';
            $last_raw  = isset( $_GET['last'] )      ? sanitize_text_field( wp_unslash( $_GET['last'] ) )      : 'today';
            $level     = isset( $_GET['level'] )     ? sanitize_text_field( wp_unslash( $_GET['level'] ) )     : '';
            $source    = isset( $_GET['source'] )    ? sanitize_text_field( wp_unslash( $_GET['source'] ) )    : '';
            $date_from = isset( $_GET['date_from'] ) ? sanitize_text_field( wp_unslash( $_GET['date_from'] ) ) : '';
            $date_to   = isset( $_GET['date_to'] )   ? sanitize_text_field( wp_unslash( $_GET['date_to'] ) )   : '';
            // phpcs:enable WordPress.Security.NonceVerification.Recommended

            [ $remembered_orderby, $remembered_order ] = self::get_sort_args();

            // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only flag, no state change itself
            $is_auto_refresh = isset( $_GET['auto_refresh'] );

            if ( $user_id && ! $is_auto_refresh ) {
                update_user_meta( $user_id, 'likoton_debug_logs_filters', [
                    's'         => $search,
                    'level'     => $level,
                    'source'    => $source,
                    'last'      => $last_raw,
                    'date_from' => $date_from,
                    'date_to'   => $date_to,
                    'orderby'   => $remembered_orderby,
                    'order'     => $remembered_order,
                ] );
            }
        } else {
            $remembered = $user_id ? get_user_meta( $user_id, 'likoton_debug_logs_filters', true ) : '';
            $remembered = is_array( $remembered ) ? $remembered : [];

            $search    = isset( $remembered['s'] )         ? $remembered['s']         : '';
            $last_raw  = isset( $remembered['last'] )      ? $remembered['last']      : 'today';
            $level     = isset( $remembered['level'] )     ? $remembered['level']     : '';
            $source    = isset( $remembered['source'] )    ? $remembered['source']    : '';
            $date_from = isset( $remembered['date_from'] ) ? $remembered['date_from'] : '';
            $date_to   = isset( $remembered['date_to'] )   ? $remembered['date_to']   : '';

            $remembered_orderby = isset( $remembered['orderby'] ) ? $remembered['orderby'] : 'created_at';
            $remembered_order   = isset( $remembered['order'] )   ? $remembered['order']   : 'desc';
        }

        $page = 1;

        $time_windowed = in_array( $last_raw, [ 'hour', 'today', 'week' ], true );

        if ( $last_raw === 'all' || $last_raw === 'range' ) {
            $per_page = 999999;
        } elseif ( $time_windowed ) {
            $per_page = 100;
        } else {
            $per_page = (int) $last_raw;
            if ( $per_page <= 0 ) {
                $per_page = 50;
            }
        }

        $last = $last_raw;

        $today_local = current_datetime()->format( 'Y-m-d' );

        if ( '' === $date_from ) {
            $date_from = current_datetime()->modify( '-1 day' )->format( 'Y-m-d' );
        }

        if ( '' === $date_to ) {
            $date_to = $today_local;
        }

        [ $orderby, $order ] = $own_request
            ? self::get_sort_args( $remembered_orderby, $remembered_order )
            : [ $remembered_orderby, strtoupper( $remembered_order ) ];

        $logs = Likoton_Debug_Logs_Installer::get_logs( [
            'search'    => $search,
            'level'     => $level,
            'source'    => $source,
            'page'      => $page,
            'per_page'  => $per_page,
            'date_from' => $last_raw === 'range' ? $date_from : '',
            'date_to'   => $last_raw === 'range' ? $date_to : '',
            'since'     => $time_windowed ? self::compute_since( $last_raw ) : '',
            'orderby'   => $orderby,
            'order'     => $order,
        ] );
        ?>
        <form id="ldl-filters" method="get" action="<?php echo esc_url( admin_url( 'admin.php' ) ); ?>">
            <input type="hidden" name="page" value="likoton-debug-logs-logs" />
            <input type="hidden" name="orderby" id="ldl-orderby" value="<?php echo esc_attr( $orderby ); ?>" />
            <input type="hidden" name="order" id="ldl-order" value="<?php echo esc_attr( strtolower( $order ) ); ?>" />

            <div class="ldl-card"><div class="ldl-in">
            <div class="ldl-filters">

                <div class="ldl-search-wrapper">
                    <input type="search" name="s" value="<?php echo esc_attr( $search ); ?>"
                           placeholder="<?php esc_attr_e( 'Search logs…', 'likoton-debug-logs' ); ?>" />
                    <span class="ldl-clear-search">×</span>
                </div>

                <select name="level">
                    <option value=""><?php esc_html_e( 'All levels', 'likoton-debug-logs' ); ?></option>
                    <?php
                    $levels = get_option( 'likoton_debug_logs_enabled_levels', self::get_all_levels() );
                    foreach ( $levels as $lvl ) :
                        ?>
                        <option value="<?php echo esc_attr( $lvl ); ?>" <?php selected( $level, $lvl ); ?>>
                            <?php echo esc_html( self::format_level( $lvl ) ); ?>
                        </option>
                    <?php endforeach; ?>
                </select>

                <select name="source">
                    <option value=""><?php esc_html_e( 'All sources', 'likoton-debug-logs' ); ?></option>
                    <?php
                    $sources = Likoton_Debug_Logs_Installer::get_unique_sources();
                    foreach ( $sources as $src ) :
                    ?>
                        <option value="<?php echo esc_attr( $src ); ?>" <?php selected( $source, $src ); ?>>
                            <?php echo esc_html( $src ); ?>
                        </option>
                    <?php endforeach; ?>
                </select>

                <select name="last">
                    <option value="hour" <?php selected( $last, 'hour' ); ?>><?php esc_html_e( 'Last hour', 'likoton-debug-logs' ); ?></option>
                    <option value="today" <?php selected( $last, 'today' ); ?>><?php esc_html_e( 'Today', 'likoton-debug-logs' ); ?></option>
                    <option value="week" <?php selected( $last, 'week' ); ?>><?php esc_html_e( 'Last week', 'likoton-debug-logs' ); ?></option>
                    <option value="all" <?php selected( $last, 'all' ); ?>><?php esc_html_e( 'All logs', 'likoton-debug-logs' ); ?></option>
                    <option value="range" <?php selected( $last, 'range' ); ?>><?php esc_html_e( 'Date range', 'likoton-debug-logs' ); ?></option>
                </select>

                <div class="ldl-date-range<?php echo $last_raw === 'range' ? ' is-visible' : ''; ?>" id="ldl-date-range">
                    <label for="ldl-date-from"><?php esc_html_e( 'From date', 'likoton-debug-logs' ); ?></label>
                    <div class="ldl-date-field">
                        <input type="text" name="date_from" id="ldl-date-from" class="ldl-date-input"
                               value="<?php echo esc_attr( $date_from ); ?>"
                               data-max="<?php echo esc_attr( $date_to ); ?>"
                               readonly="readonly" autocomplete="off" />
                        <button type="button" class="ldl-date-trigger" aria-label="<?php esc_attr_e( 'Choose date', 'likoton-debug-logs' ); ?>">
                            <span class="dashicons dashicons-calendar-alt"></span>
                        </button>
                    </div>

                    <label for="ldl-date-to"><?php esc_html_e( 'To date', 'likoton-debug-logs' ); ?></label>
                    <div class="ldl-date-field">
                        <input type="text" name="date_to" id="ldl-date-to" class="ldl-date-input"
                               value="<?php echo esc_attr( $date_to ); ?>"
                               data-min="<?php echo esc_attr( $date_from ); ?>"
                               data-max="<?php echo esc_attr( $today_local ); ?>"
                               readonly="readonly" autocomplete="off" />
                        <button type="button" class="ldl-date-trigger" aria-label="<?php esc_attr_e( 'Choose date', 'likoton-debug-logs' ); ?>">
                            <span class="dashicons dashicons-calendar-alt"></span>
                        </button>
                    </div>
                </div>

            </div>

            <?php
            $sort_class = function ( $column ) use ( $orderby, $order ) {
                if ( $column !== $orderby ) {
                    return '';
                }
                return ' sorted-column ' . ( 'ASC' === $order ? 'sorted-asc' : 'sorted-desc' );
            };
            $logs_total = is_array( $logs ) ? count( $logs ) : 0;
            ?>
            <div class="ldl-toolbar" id="ldl-toolbar">
                <div class="ldl-toolbar-actions">
                    <input type="checkbox" id="ldl-select-all" aria-label="<?php esc_attr_e( 'Select all', 'likoton-debug-logs' ); ?>" <?php disabled( 0 === $logs_total ); ?> />

                    <button type="button" class="ldl-bulk-action" id="ldl-bulk-delete" disabled
                            title="<?php esc_attr_e( 'Delete selected logs', 'likoton-debug-logs' ); ?>"
                            aria-label="<?php esc_attr_e( 'Delete selected logs', 'likoton-debug-logs' ); ?>">
                        <span class="dashicons dashicons-trash"></span>
                    </button>

                    <button type="button" class="ldl-bulk-action" id="ldl-bulk-download" disabled
                            title="<?php esc_attr_e( 'Download selected logs (CSV)', 'likoton-debug-logs' ); ?>"
                            aria-label="<?php esc_attr_e( 'Download selected logs (CSV)', 'likoton-debug-logs' ); ?>">
                        <span class="dashicons dashicons-download"></span>
                    </button>

                    <button type="button" class="ldl-bulk-action" id="ldl-bulk-copy" disabled
                            title="<?php esc_attr_e( 'Copy', 'likoton-debug-logs' ); ?>"
                            aria-label="<?php esc_attr_e( 'Copy', 'likoton-debug-logs' ); ?>">
                        <span class="dashicons dashicons-admin-page"></span>
                    </button>

                    <?php if ( self::is_ignore_enabled() ) : ?>
                        <button type="button" class="ldl-bulk-action" id="ldl-bulk-ignore" disabled
                                title="<?php esc_attr_e( 'Ignore selected logs', 'likoton-debug-logs' ); ?>"
                                aria-label="<?php esc_attr_e( 'Ignore selected logs', 'likoton-debug-logs' ); ?>">
                            <svg class="ldl-icon-ignore" xmlns="http://www.w3.org/2000/svg" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true" focusable="false">
                                <circle cx="12" cy="12" r="9"></circle>
                                <line x1="5.64" y1="5.64" x2="18.36" y2="18.36"></line>
                            </svg>
                        </button>
                    <?php endif; ?>
                </div>

                <div class="ldl-toolbar-info" id="ldl-toolbar-info" aria-live="polite">
                    <?php
                    /* translators: %d: number of logs shown in the table */
                    echo esc_html( sprintf( __( 'Logs: %d', 'likoton-debug-logs' ), $logs_total ) );
                    ?>
                </div>
            </div>

            <div class="ldl-logs-container">
            <div class="ldl-logs-wrapper">
                <table id="ldl-logs-table" class="wp-list-table widefat fixed striped ldl-logs">
                    <thead>
                    <tr>
                        <th class="column-cb"></th>
                        <th class="column-id<?php echo esc_attr( $sort_class( 'id' ) ); ?>">ID</th>
                        <th class="column-level<?php echo esc_attr( $sort_class( 'level' ) ); ?>"><?php esc_html_e( 'Level', 'likoton-debug-logs' ); ?></th>
                        <th class="column-source<?php echo esc_attr( $sort_class( 'source' ) ); ?>"><?php esc_html_e( 'Source', 'likoton-debug-logs' ); ?></th>
                        <th class="column-message<?php echo esc_attr( $sort_class( 'message' ) ); ?>"><?php esc_html_e( 'Message', 'likoton-debug-logs' ); ?></th>
                        <th class="column-date<?php echo esc_attr( $sort_class( 'created_at' ) ); ?>"><?php esc_html_e( 'Date', 'likoton-debug-logs' ); ?></th>
                    </tr>
                    </thead>
                    <tbody>
                    <?php if ( $logs ) : ?>
                        <?php foreach ( $logs as $row ) : ?>
                            <?php self::render_log_row( $row ); ?>
                        <?php endforeach; ?>
                    <?php else : ?>
                        <tr>
                            <td colspan="6"><?php esc_html_e( 'No logs found.', 'likoton-debug-logs' ); ?></td>
                        </tr>
                    <?php endif; ?>
                    </tbody>
                </table>
            </div>
            </div>
            </div></div>
        </form>

        <div class="ldl-actions">
            <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="ldl-delete-form">
                <?php wp_nonce_field( 'likoton_debug_logs_delete_logs', 'likoton_debug_logs_delete_logs_nonce' ); ?>
                <input type="hidden" name="action" value="likoton_debug_logs_delete_logs" />
                <button class="button button-secondary">
                    <?php esc_html_e( 'Delete all logs', 'likoton-debug-logs' ); ?>
                </button>
            </form>

            <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
                <?php wp_nonce_field( 'likoton_debug_logs_export_logs', 'likoton_debug_logs_export_logs_nonce' ); ?>
                <input type="hidden" name="action" value="likoton_debug_logs_export_logs" />
                <button class="button button-primary">
                    <?php esc_html_e( 'Export logs (CSV)', 'likoton-debug-logs' ); ?>
                </button>
            </form>
        </div>

        <?php
    }
}
