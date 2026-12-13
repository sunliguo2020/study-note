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
    const REST_NAMESPACE = 'study-note-seewo/v1';

    public static function init()
    {
        add_action('rest_api_init', array(__CLASS__, 'register_routes'));
        add_action('admin_menu', array(__CLASS__, 'register_admin_page'));
        add_action('admin_post_sn_seewo_generate_token', array(__CLASS__, 'generate_token'));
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
            add_option(self::OPTION_TOKEN, wp_generate_password(32, false, false), '', false);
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

    public static function generate_token()
    {
        if (!current_user_can('manage_options')) {
            wp_die('You are not allowed to manage the Seewo report token.');
        }

        check_admin_referer('sn_seewo_generate_token');
        $token = wp_generate_password(32, false, false);
        update_option(self::OPTION_TOKEN, $token, false);
        if (!hash_equals($token, (string) get_option(self::OPTION_TOKEN, ''))) {
            wp_die('Unable to save the new Seewo report token.');
        }

        wp_safe_redirect(
            add_query_arg(
                array(
                    'page' => 'sn-seewo-reports',
                    'token_generated' => '1',
                ),
                admin_url('options-general.php')
            )
        );
        exit;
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
        $summary = $wpdb->get_row(
            "SELECT
                COUNT(*) AS total,
                COALESCE(SUM(CASE WHEN status = 'completed' THEN 1 ELSE 0 END), 0) AS completed,
                COALESCE(SUM(CASE WHEN status = 'failed' THEN 1 ELSE 0 END), 0) AS failed
            FROM {$table_name}",
            ARRAY_A
        );
        $summary_error = !is_array($summary)
            ? ($wpdb->last_error !== '' ? $wpdb->last_error : 'Unable to load report counts.')
            : '';
        $reports = $wpdb->get_results(
            "SELECT mac, ip, hostname, status, message, tool_version, last_reported_at, report_count
            FROM {$table_name}
            ORDER BY last_reported_at DESC
            LIMIT 500",
            ARRAY_A
        );
        $list_error = '';
        if (!is_array($reports)) {
            $list_error = $wpdb->last_error !== '' ? $wpdb->last_error : 'Unable to load device reports.';
            $reports = array();
        }

        $database_error = implode(' ', array_filter(array($summary_error, $list_error)));
        $total = is_array($summary) ? (int) $summary['total'] : 0;
        $completed = is_array($summary) ? (int) $summary['completed'] : 0;
        $failed = is_array($summary) ? (int) $summary['failed'] : 0;
        $token_generated = isset($_GET['token_generated']) &&
            sanitize_text_field(wp_unslash($_GET['token_generated'])) === '1';

        ?>
        <div class="wrap">
            <h1>希沃设备威胁封堵上报</h1>
            <?php if ($token_generated) : ?>
                <div class="notice notice-success is-dismissible"><p>已随机生成并保存新的 32 位令牌，旧令牌已失效。</p></div>
            <?php endif; ?>
            <?php if ($database_error !== '') : ?>
                <div class="notice notice-error"><p>无法读取设备上报数据：<?php echo esc_html($database_error); ?></p></div>
            <?php endif; ?>
            <p>
                已上报设备（按 MAC 去重）：<?php echo esc_html((string) $total); ?>；
                封堵完成：<?php echo esc_html((string) $completed); ?>；
                失败：<?php echo esc_html((string) $failed); ?>
            </p>

            <h2>设备上报配置</h2>
            <p>请仅将令牌配置到受信任的设备端并优先通过 HTTPS 上报。HTTP 会明文传输令牌和设备信息，仅建议在可信内网临时使用。保存新令牌后，旧令牌立即失效。</p>
            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                <input type="hidden" name="action" value="sn_seewo_generate_token" />
                <?php wp_nonce_field('sn_seewo_generate_token'); ?>
                <p>
                    <label for="sn-seewo-report-url">上报接口地址</label><br />
                    <input
                        type="text"
                        id="sn-seewo-report-url"
                        class="regular-text code"
                        value="<?php echo esc_attr(rest_url(self::REST_NAMESPACE . '/report')); ?>"
                        readonly
                    />
                    <button type="button" class="button sn-seewo-copy" data-copy-target="sn-seewo-report-url">复制地址</button>
                </p>
                <p>
                    <label for="sn-seewo-report-token">当前 API 令牌</label><br />
                    <input
                        type="text"
                        id="sn-seewo-report-token"
                        class="regular-text code"
                        value="<?php echo esc_attr((string) get_option(self::OPTION_TOKEN, '')); ?>"
                        autocomplete="new-password"
                        spellcheck="false"
                        readonly
                    />
                    <button type="button" class="button sn-seewo-copy" data-copy-target="sn-seewo-report-token">复制令牌</button>
                </p>
                <p id="sn-seewo-copy-feedback" aria-live="polite"></p>
                <?php submit_button('随机生成并保存新令牌', 'primary', 'submit', false); ?>
            </form>

            <script>
            (function () {
                var buttons = document.querySelectorAll('.sn-seewo-copy');
                var feedback = document.getElementById('sn-seewo-copy-feedback');

                function fallbackCopy(input) {
                    input.focus();
                    input.select();
                    try {
                        if (document.execCommand('copy')) {
                            feedback.textContent = '已复制。';
                            return;
                        }
                    } catch (error) {
                    }
                    feedback.textContent = '复制失败，请选中内容后按 Ctrl+C。';
                }

                for (var index = 0; index < buttons.length; index++) {
                    buttons[index].addEventListener('click', function () {
                        var input = document.getElementById(this.getAttribute('data-copy-target'));
                        if (!input) {
                            feedback.textContent = '找不到要复制的内容。';
                            return;
                        }

                        if (navigator.clipboard && window.isSecureContext) {
                            try {
                                navigator.clipboard.writeText(input.value).then(
                                    function () { feedback.textContent = '已复制。'; },
                                    function () { fallbackCopy(input); }
                                );
                            } catch (error) {
                                fallbackCopy(input);
                            }
                        } else {
                            fallbackCopy(input);
                        }
                    });
                }
            })();
            </script>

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
