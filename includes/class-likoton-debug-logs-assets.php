<?php

namespace Likoton\DebugLogs;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class Likoton_Debug_Logs_Assets {

    public static function init() {
        add_action( 'admin_enqueue_scripts', [ __CLASS__, 'enqueue' ] );
        add_filter( 'admin_body_class', [ __CLASS__, 'body_class' ] );
        add_action( 'admin_head', [ __CLASS__, 'early_theme' ] );
    }

    /* Marks the plugin screens so the styles (and the dark theme) can be scoped to them. */
    public static function body_class( $classes ) {
        $screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;

        if ( $screen && false !== strpos( $screen->id, 'likoton-debug-logs-' ) ) {
            $classes .= ' ldl-page';
        }

        return $classes;
    }

    /* Panel theme: system, light or dark. Before the theme option existed there was only a "Dark mode" switch. */
    public static function get_theme() {
        $theme = get_option( 'likoton_debug_logs_theme', '' );

        if ( in_array( $theme, [ 'system', 'light', 'dark' ], true ) ) {
            return $theme;
        }

        $dark_mode = get_option( 'likoton_debug_logs_dark_mode', null );

        if ( null === $dark_mode ) {
            return 'system';
        }

        return $dark_mode ? 'dark' : 'light';
    }

    /* Tiny script in <head>: marks <html> as dark before the first paint (no light flash), also for "system". */
    public static function early_theme() {
        $screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
        $theme  = self::get_theme();

        if ( ! $screen || false === strpos( $screen->id, 'likoton-debug-logs-' ) || 'light' === $theme ) {
            return;
        }

        wp_print_inline_script_tag(
            'dark' === $theme
                ? "document.documentElement.classList.add('ldl-is-dark');"
                : "if(window.matchMedia&&window.matchMedia('(prefers-color-scheme:dark)').matches){document.documentElement.classList.add('ldl-is-dark');}"
        );
    }

    public static function enqueue( $hook ) {
        if ( strpos( $hook, 'likoton-debug-logs-' ) === false ) {
            return;
        }

		// CSS (light)
		wp_enqueue_style(
			'likoton-debug-logs-admin',
			LIKOTON_DEBUG_LOGS_PLUGIN_URL . 'assets/admin.css',
			[],
			filemtime( LIKOTON_DEBUG_LOGS_PLUGIN_DIR . 'assets/admin.css' )
		);

		// CSS (dark): active only under body.ldl-is-dark, so the toggle works without a reload.
		wp_enqueue_style(
			'likoton-debug-logs-admin-dark',
			LIKOTON_DEBUG_LOGS_PLUGIN_URL . 'assets/admin-dark.css',
			[ 'likoton-debug-logs-admin' ],
			filemtime( LIKOTON_DEBUG_LOGS_PLUGIN_DIR . 'assets/admin-dark.css' )
		);

		// JS
		wp_enqueue_script(
			'likoton-debug-logs-admin',
			LIKOTON_DEBUG_LOGS_PLUGIN_URL . 'assets/admin.js',
			[ 'jquery' ],
			filemtime( LIKOTON_DEBUG_LOGS_PLUGIN_DIR . 'assets/admin.js' ),
			true
		);

		wp_localize_script( 'likoton-debug-logs-admin', 'likotonDebugLogsData', [
			'nonce'       => wp_create_nonce( 'likoton_debug_logs_load_more_logs' ),
			'deleteNonce' => wp_create_nonce( 'likoton_debug_logs_delete_selected' ),
			'exportNonce' => wp_create_nonce( 'likoton_debug_logs_export_logs' ),
			'ignoreNonce'   => wp_create_nonce( 'likoton_debug_logs_ignore_selected' ),
			'unignoreNonce' => wp_create_nonce( 'likoton_debug_logs_unignore_selected' ),
			'exportUrl'   => admin_url( 'admin-post.php' ),
			'locale'      => str_replace( '_', '-', Likoton_Debug_Logs_Installer::get_selected_language() ?: get_user_locale() ),
			'i18n'        => [
				'today'         => __( 'Today', 'likoton-debug-logs' ),
				'saving'        => __( 'Saving…', 'likoton-debug-logs' ),
				'saved'         => __( 'Saved', 'likoton-debug-logs' ),
				'clear'         => __( 'Clear', 'likoton-debug-logs' ),
				/* translators: %d: number of logs shown in the table */
				'logsCount'     => __( 'Logs: %d', 'likoton-debug-logs' ),
				/* translators: 1: number of selected logs, 2: number of logs shown in the table */
				'selectedCount' => __( '%1$d of %2$d selected', 'likoton-debug-logs' ),
				'copied'        => __( 'Copied to clipboard', 'likoton-debug-logs' ),
				'copyFailed'    => __( 'Could not copy to clipboard.', 'likoton-debug-logs' ),
				'deleteFailed'  => __( 'Could not delete the selected logs.', 'likoton-debug-logs' ),
				'deleteAllTitle'   => __( 'Delete all logs', 'likoton-debug-logs' ),
				'deleteAllConfirm' => __( 'Delete all logs? This cannot be undone.', 'likoton-debug-logs' ),
				/* translators: %d: number of records added to the ignore list */
				'ignoreAdded'      => __( 'Added to ignored: %d', 'likoton-debug-logs' ),
				'ignoreFailed'     => __( 'Could not ignore the selected logs.', 'likoton-debug-logs' ),
				'unignoreTitle'    => __( 'Stop ignoring', 'likoton-debug-logs' ),
				'unignoreConfirm'  => __( 'Remove the selected records from the ignored list? Identical logs will be saved to the database again.', 'likoton-debug-logs' ),
				/* translators: %d: number of ignored records shown in the table */
				'recordsCount'     => __( 'Records: %d', 'likoton-debug-logs' ),
				'unignoreDone'     => __( 'Removed from ignored', 'likoton-debug-logs' ),
				'unignoreFailed'   => __( 'Could not remove the record from the ignored list.', 'likoton-debug-logs' ),
				'noIgnored'        => __( 'No ignored records.', 'likoton-debug-logs' ),
			],
		] );
    }
}
