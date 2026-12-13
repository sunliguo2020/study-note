<?php
/**
 * Plugin Name: 校园希沃一体机集控
 * Description: Collects threat-blocking completion reports from Seewo classroom devices.
 * Version: 1.0.0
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
    const EXPECTED_DEVICES = 154;
    const REST_NAMESPACE = 'study-note-seewo/v1';

    public static function init()
    {
        add_action('rest_api_init', array(__CLASS__, 'register_routes'));
        add_action('admin_menu', array(__CLASS__, 'register_admin_page'));
        add_action('admin_init', array(__CLASS__, 'register_settings'));
    }

    public static function activate()
    {
        global $wpdb;

        require_once ABSPATH . 'wp-admin/includes/upgrade.php';

        $table_name = $wpdb->prefix . 'seewo_threat_reports';
        $charset_collate = $wpdb->get_charset_collate();
        $sql = "CREATE TABLE {$table_name} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            mac varchar(17) NOT NULL,
            ip varchar(45) NOT NULL,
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

        if (get_option(self::OPTION_TOKEN, false) === false) {
            add_option(self::OPTION_TOKEN, wp_generate_password(48, false, false), '', false);
        }
    }

    public static function register_routes()
    {
        register_rest_route(
            self::REST_NAMESPACE,
            '/report',
            array(
                'methods' => WP_REST_Server::CREATABLE,
                'callback' => array(__CLASS__, 'receive_report'),
                'permission_callback' => array(__CLASS__, 'authorize_report'),
            )
        );
    }

    public static function authorize_report($request)
    {
        $expected_token = (string) get_option(self::OPTION_TOKEN, '');
        $authorization = (string) $request->get_header('authorization');

        if ($expected_token === '' || !preg_match('/^\s*Bearer\s+(.+)\s*$/i', $authorization, $matches)) {
            return new WP_Error('seewo_report_unauthorized', 'Invalid or missing API token.', array('status' => 401));
        }

        if (!hash_equals($expected_token, trim($matches[1]))) {
            return new WP_Error('seewo_report_unauthorized', 'Invalid or missing API token.', array('status' => 401));
        }

        return true;
    }

    public static function receive_report($request)
    {
        global $wpdb;

        $data = $request->get_json_params();
        if (!is_array($data)) {
            return new WP_Error('seewo_report_invalid_json', 'A JSON object is required.', array('status' => 400));
        }

        foreach (array('ip', 'mac', 'status', 'hostname', 'tool_version', 'message') as $field) {
            if (isset($data[$field]) && !is_string($data[$field])) {
                return new WP_Error(
                    'seewo_report_invalid_field',
                    sprintf('Field "%s" must be a string.', $field),
                    array('status' => 400)
                );
            }
        }

        $ip = isset($data['ip']) ? trim((string) $data['ip']) : '';
        if ($ip === '' || filter_var($ip, FILTER_VALIDATE_IP) === false) {
            return new WP_Error('seewo_report_invalid_ip', 'A valid device IP address is required.', array('status' => 400));
        }

        $mac = isset($data['mac']) ? strtoupper(trim((string) $data['mac'])) : '';
        $mac = str_replace('-', ':', $mac);
        if (!preg_match('/^(?:[0-9A-F]{2}:){5}[0-9A-F]{2}$/', $mac)) {
            return new WP_Error('seewo_report_invalid_mac', 'A valid MAC address is required.', array('status' => 400));
        }

        $status = isset($data['status']) ? sanitize_key((string) $data['status']) : '';
        if (!in_array($status, array('completed', 'failed'), true)) {
            return new WP_Error(
                'seewo_report_invalid_status',
                'Status must be either "completed" or "failed".',
                array('status' => 400)
            );
        }

        $hostname = isset($data['hostname'])
            ? wp_html_excerpt(sanitize_text_field((string) $data['hostname']), 255, '')
            : '';
        $tool_version = isset($data['tool_version'])
            ? wp_html_excerpt(sanitize_text_field((string) $data['tool_version']), 64, '')
            : '';
        $message = isset($data['message'])
            ? wp_html_excerpt(sanitize_text_field((string) $data['message']), 1000, '')
            : '';
        $reported_at = current_time('mysql', true);
        $table_name = $wpdb->prefix . 'seewo_threat_reports';

        $result = $wpdb->query(
            $wpdb->prepare(
                "INSERT INTO {$table_name}
                    (mac, ip, hostname, status, message, tool_version, last_reported_at, report_count)
                VALUES (%s, %s, %s, %s, %s, %s, %s, 1)
                ON DUPLICATE KEY UPDATE
                    ip = VALUES(ip),
                    hostname = VALUES(hostname),
                    status = VALUES(status),
                    message = VALUES(message),
                    tool_version = VALUES(tool_version),
                    last_reported_at = VALUES(last_reported_at),
                    report_count = report_count + 1",
                $mac,
                $ip,
                $hostname,
                $status,
                $message,
                $tool_version,
                $reported_at
            )
        );

        if ($result === false) {
            return new WP_Error('seewo_report_save_failed', 'The report could not be saved.', array('status' => 500));
        }

        return new WP_REST_Response(
            array(
                'accepted' => true,
                'mac' => $mac,
                'status' => $status,
                'reported_at' => gmdate('c', strtotime($reported_at . ' UTC')),
            ),
            200
        );
    }

    public static function register_settings()
    {
        register_setting(
            'sn_seewo_reports_settings',
            self::OPTION_TOKEN,
            array(
                'type' => 'string',
                'sanitize_callback' => array(__CLASS__, 'sanitize_api_token'),
                'default' => '',
            )
        );
    }

    public static function sanitize_api_token($value)
    {
        $token = trim(sanitize_text_field((string) $value));
        if (strlen($token) < 32) {
            add_settings_error(
                self::OPTION_TOKEN,
                'seewo_token_too_short',
                'API 令牌至少需要 32 个字符；原令牌未更改。',
                'error'
            );
            return (string) get_option(self::OPTION_TOKEN, '');
        }

        return $token;
    }

    public static function register_admin_page()
    {
        add_options_page(
            '希沃设备上报',
            '希沃设备上报',
            'manage_options',
            'sn-seewo-reports',
            array(__CLASS__, 'render_admin_page')
        );
    }

    public static function render_admin_page()
    {
        if (!current_user_can('manage_options')) {
            return;
        }

        global $wpdb;

        $table_name = $wpdb->prefix . 'seewo_threat_reports';
        $reports = $wpdb->get_results(
            "SELECT mac, ip, hostname, status, message, tool_version, last_reported_at, report_count
            FROM {$table_name}
            ORDER BY last_reported_at DESC
            LIMIT 500",
            ARRAY_A
        );
        $database_error = '';
        if (!is_array($reports)) {
            $database_error = $wpdb->last_error !== '' ? $wpdb->last_error : 'Unknown database error.';
            $reports = array();
        }

        $total = count($reports);
        $completed = 0;
        $failed = 0;

        foreach ($reports as $report) {
            if ($report['status'] === 'completed') {
                $completed++;
            } elseif ($report['status'] === 'failed') {
                $failed++;
            }
        }

        ?>
        <div class="wrap">
            <h1>希沃设备威胁封堵上报</h1>
            <?php if ($database_error !== '') : ?>
                <div class="notice notice-error"><p>无法读取设备上报数据：<?php echo esc_html($database_error); ?></p></div>
            <?php endif; ?>
            <p>
                设备数：<?php echo esc_html((string) self::EXPECTED_DEVICES); ?>；
                已上报：<?php echo esc_html((string) $total); ?>；
                封堵完成：<?php echo esc_html((string) $completed); ?>；
                失败：<?php echo esc_html((string) $failed); ?>；
                未上报（按 <?php echo esc_html((string) self::EXPECTED_DEVICES); ?> 台计算）：<?php echo esc_html((string) max(0, self::EXPECTED_DEVICES - $total)); ?>
            </p>

            <h2>API 令牌</h2>
            <p>请仅将此令牌配置到受信任的设备端并优先通过 HTTPS 上报。HTTP 会明文传输令牌和设备信息，仅建议在可信内网临时使用。保存新令牌后，旧令牌立即失效。</p>
            <form method="post" action="options.php">
                <?php settings_fields('sn_seewo_reports_settings'); ?>
                <input
                    type="text"
                    class="regular-text"
                    name="<?php echo esc_attr(self::OPTION_TOKEN); ?>"
                    value="<?php echo esc_attr((string) get_option(self::OPTION_TOKEN, '')); ?>"
                    autocomplete="new-password"
                    spellcheck="false"
                    required
                />
                <?php submit_button('保存令牌'); ?>
            </form>

            <h2>设备最近上报</h2>
            <table class="widefat striped">
                <thead>
                    <tr>
                        <th>设备名</th>
                        <th>IP</th>
                        <th>MAC</th>
                        <th>封堵状态</th>
                        <th>上报时间（UTC）</th>
                        <th>工具版本</th>
                        <th>上报次数</th>
                        <th>说明</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($reports)) : ?>
                        <tr><td colspan="8">暂无设备上报。</td></tr>
                    <?php else : ?>
                        <?php foreach ($reports as $report) : ?>
                            <tr>
                                <td><?php echo esc_html($report['hostname']); ?></td>
                                <td><?php echo esc_html($report['ip']); ?></td>
                                <td><?php echo esc_html($report['mac']); ?></td>
                                <td><?php echo esc_html($report['status'] === 'completed' ? '封堵完成' : '失败'); ?></td>
                                <td><?php echo esc_html($report['last_reported_at']); ?></td>
                                <td><?php echo esc_html($report['tool_version']); ?></td>
                                <td><?php echo esc_html((string) $report['report_count']); ?></td>
                                <td><?php echo esc_html($report['message']); ?></td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
        <?php
    }
}

register_activation_hook(__FILE__, array('StudyNote_Seewo_Threat_Reports', 'activate'));
StudyNote_Seewo_Threat_Reports::init();
