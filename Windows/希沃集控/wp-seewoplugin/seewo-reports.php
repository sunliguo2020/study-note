<?php
/**
 * Plugin Name: 校园希沃一体机集控
 * Description: Collects task execution reports from Seewo classroom devices.
 * Version: 1.1.0
 * Requires at least: 5.8
 * Requires PHP: 7.4
 * Text Domain: study-note-seewo-reports
 */

if (!defined('ABSPATH')) {
    exit;
}

final class StudyNote_Seewo_Threat_Reports
{
    const OPTION_TOKEN = 'sn_seewo_reports_api_token';
    const OPTION_SCHEMA_VERSION = 'sn_seewo_reports_schema_version';
    const SCHEMA_VERSION = '3';
    const REST_NAMESPACE = 'study-note-seewo/v1';

    public static function init()
    {
        require_once __DIR__ . '/includes/class-seewo-reports-rest.php';
        require_once __DIR__ . '/includes/class-seewo-reports-admin.php';

        add_action('plugins_loaded', array(__CLASS__, 'maybe_upgrade_schema'));
        add_action('rest_api_init', array('StudyNote_Seewo_Threat_Reports_REST', 'register_routes'));
        add_action('admin_menu', array('StudyNote_Seewo_Threat_Reports_Admin', 'register_admin_page'));
        add_action('admin_post_sn_seewo_generate_token', array('StudyNote_Seewo_Threat_Reports_Admin', 'generate_token'));
        add_action('admin_post_sn_seewo_delete_report', array('StudyNote_Seewo_Threat_Reports_Admin', 'delete_report'));
        add_action('admin_post_sn_seewo_export_reports', array('StudyNote_Seewo_Threat_Reports_Admin', 'export_reports'));
    }

    public static function activate()
    {
        self::maybe_upgrade_schema();

        if (get_option(self::OPTION_TOKEN, false) === false) {
            add_option(self::OPTION_TOKEN, wp_generate_password(32, false, false), '', false);
        }
    }

    public static function maybe_upgrade_schema()
    {
        if ((string) get_option(self::OPTION_SCHEMA_VERSION, '') === self::SCHEMA_VERSION) {
            return;
        }

        global $wpdb;

        require_once ABSPATH . 'wp-admin/includes/upgrade.php';

        $table_name = $wpdb->prefix . 'seewo_threat_reports';
        $charset_collate = $wpdb->get_charset_collate();
        $sql = "CREATE TABLE {$table_name} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            mac varchar(17) NOT NULL,
            ip varchar(45) NOT NULL,
            remark varchar(255) NOT NULL DEFAULT '',
            wired_network text NOT NULL,
            wireless_network text NOT NULL,
            last_report_payload longtext NOT NULL,
            hostname varchar(255) NOT NULL DEFAULT '',
            status varchar(16) NOT NULL,
            message text NOT NULL,
            tool_version varchar(64) NOT NULL DEFAULT '',
            last_reported_at datetime NOT NULL,
            report_count bigint(20) unsigned NOT NULL DEFAULT 1,
            PRIMARY KEY  (id),
            UNIQUE KEY mac (mac),
            KEY status (status),
            KEY last_reported_at (last_reported_at)
        ) {$charset_collate};";

        dbDelta($sql);
        update_option(self::OPTION_SCHEMA_VERSION, self::SCHEMA_VERSION, false);
    }
}

register_activation_hook(__FILE__, array('StudyNote_Seewo_Threat_Reports', 'activate'));
StudyNote_Seewo_Threat_Reports::init();
