<?php
/**
 * Plugin Name: 校园希沃一体机集控
 * Description: Collects threat-blocking completion reports from Seewo classroom devices.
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
        add_action('plugins_loaded', array(__CLASS__, 'maybe_upgrade_schema'));
        add_action('rest_api_init', array(__CLASS__, 'register_routes'));
        add_action('admin_menu', array(__CLASS__, 'register_admin_page'));
        add_action('admin_post_sn_seewo_generate_token', array(__CLASS__, 'generate_token'));
        add_action('admin_post_sn_seewo_delete_report', array(__CLASS__, 'delete_report'));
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

        $raw_payload = $request->get_body();
        if (!is_string($raw_payload) || strlen($raw_payload) > 65536) {
            return new WP_Error(
                'seewo_report_payload_too_large',
                'The report body must not exceed 65536 bytes.',
                array('status' => 413)
            );
        }

        foreach (array('ip', 'mac', 'status', 'hostname', 'tool_version', 'message', 'remark') as $field) {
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
        $remark = isset($data['remark'])
            ? wp_html_excerpt(sanitize_text_field((string) $data['remark']), 255, '')
            : '';
        $wired_network = self::sanitize_network_adapter(
            isset($data['wired']) ? $data['wired'] : null,
            'wired'
        );
        if (is_wp_error($wired_network)) {
            return $wired_network;
        }
        $wireless_network = self::sanitize_network_adapter(
            isset($data['wireless']) ? $data['wireless'] : null,
            'wireless'
        );
        if (is_wp_error($wireless_network)) {
            return $wireless_network;
        }
        $reported_at = current_time('mysql', true);
        $table_name = $wpdb->prefix . 'seewo_threat_reports';

        $result = $wpdb->query(
            $wpdb->prepare(
                "INSERT INTO {$table_name}
                    (mac, ip, remark, wired_network, wireless_network, last_report_payload, hostname, status, message, tool_version, last_reported_at, report_count)
                VALUES (%s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, 1)
                ON DUPLICATE KEY UPDATE
                    ip = VALUES(ip),
                    remark = VALUES(remark),
                    wired_network = VALUES(wired_network),
                    wireless_network = VALUES(wireless_network),
                    last_report_payload = VALUES(last_report_payload),
                    hostname = VALUES(hostname),
                    status = VALUES(status),
                    message = VALUES(message),
                    tool_version = VALUES(tool_version),
                    last_reported_at = VALUES(last_reported_at),
                    report_count = report_count + 1",
                $mac,
                $ip,
                $remark,
                $wired_network,
                $wireless_network,
                $raw_payload,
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

    private static function sanitize_network_adapter($adapter, $field)
    {
        if ($adapter === null) {
            return '';
        }
        if (!is_array($adapter)) {
            return new WP_Error(
                'seewo_report_invalid_network',
                sprintf('Field "%s" must be an object or null.', $field),
                array('status' => 400)
            );
        }

        $text_fields = array();
        foreach (array('name' => 255, 'description' => 255, 'type' => 32, 'status' => 32, 'mac' => 17) as $key => $max_length) {
            if (isset($adapter[$key]) && !is_string($adapter[$key])) {
                return new WP_Error(
                    'seewo_report_invalid_network',
                    sprintf('Field "%s.%s" must be a string.', $field, $key),
                    array('status' => 400)
                );
            }
            $text_fields[$key] = isset($adapter[$key])
                ? wp_html_excerpt(sanitize_text_field($adapter[$key]), $max_length, '')
                : '';
        }

        if ($text_fields['mac'] !== '') {
            $text_fields['mac'] = strtoupper(str_replace('-', ':', $text_fields['mac']));
            if (!preg_match('/^(?:[0-9A-F]{2}:){5}[0-9A-F]{2}$/', $text_fields['mac'])) {
                return new WP_Error(
                    'seewo_report_invalid_network',
                    sprintf('Field "%s.mac" must be a valid MAC address.', $field),
                    array('status' => 400)
                );
            }
        }

        $addresses = isset($adapter['addresses']) ? $adapter['addresses'] : array();
        if (!is_array($addresses) || count($addresses) > 16) {
            return new WP_Error(
                'seewo_report_invalid_network',
                sprintf('Field "%s.addresses" must contain at most 16 addresses.', $field),
                array('status' => 400)
            );
        }
        $clean_addresses = array();
        foreach ($addresses as $address) {
            if (!is_array($address) || !isset($address['ip']) || !is_string($address['ip'])) {
                return new WP_Error(
                    'seewo_report_invalid_network',
                    sprintf('Each value in "%s.addresses" must include an IP address.', $field),
                    array('status' => 400)
                );
            }
            $address_ip = trim($address['ip']);
            if (filter_var($address_ip, FILTER_VALIDATE_IP) === false) {
                return new WP_Error(
                    'seewo_report_invalid_network',
                    sprintf('Field "%s.addresses" contains an invalid IP address.', $field),
                    array('status' => 400)
                );
            }

            if (isset($address['subnet_mask']) && !is_string($address['subnet_mask'])) {
                return new WP_Error(
                    'seewo_report_invalid_network',
                    sprintf('Field "%s.addresses.subnet_mask" must be a string.', $field),
                    array('status' => 400)
                );
            }
            $subnet_mask = isset($address['subnet_mask']) ? trim($address['subnet_mask']) : '';
            if ($subnet_mask !== '' && filter_var($subnet_mask, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false) {
                return new WP_Error(
                    'seewo_report_invalid_network',
                    sprintf('Field "%s.addresses" contains an invalid subnet mask.', $field),
                    array('status' => 400)
                );
            }
            $clean_addresses[] = array(
                'ip' => $address_ip,
                'subnet_mask' => $subnet_mask,
            );
        }

        $gateways = self::sanitize_ip_list(isset($adapter['gateways']) ? $adapter['gateways'] : array(), $field . '.gateways');
        if (is_wp_error($gateways)) {
            return $gateways;
        }
        $dns_servers = self::sanitize_ip_list(
            isset($adapter['dns_servers']) ? $adapter['dns_servers'] : array(),
            $field . '.dns_servers'
        );
        if (is_wp_error($dns_servers)) {
            return $dns_servers;
        }

        $dhcp_enabled = isset($adapter['dhcp_enabled']) ? $adapter['dhcp_enabled'] : null;
        if ($dhcp_enabled !== null && !is_bool($dhcp_enabled)) {
            return new WP_Error(
                'seewo_report_invalid_network',
                sprintf('Field "%s.dhcp_enabled" must be a boolean or null.', $field),
                array('status' => 400)
            );
        }

        $clean_adapter = array(
            'name' => $text_fields['name'],
            'description' => $text_fields['description'],
            'type' => $text_fields['type'],
            'status' => $text_fields['status'],
            'mac' => $text_fields['mac'],
            'addresses' => $clean_addresses,
            'gateways' => $gateways,
            'dns_servers' => $dns_servers,
            'dhcp_enabled' => $dhcp_enabled,
        );
        $json = wp_json_encode($clean_adapter);
        if ($json === false) {
            return new WP_Error(
                'seewo_report_invalid_network',
                sprintf('Field "%s" could not be encoded.', $field),
                array('status' => 400)
            );
        }

        return $json;
    }

    private static function sanitize_ip_list($addresses, $field)
    {
        if (!is_array($addresses) || count($addresses) > 16) {
            return new WP_Error(
                'seewo_report_invalid_network',
                sprintf('Field "%s" must contain at most 16 IP addresses.', $field),
                array('status' => 400)
            );
        }

        $clean_addresses = array();
        foreach ($addresses as $address) {
            if (!is_string($address) || filter_var(trim($address), FILTER_VALIDATE_IP) === false) {
                return new WP_Error(
                    'seewo_report_invalid_network',
                    sprintf('Field "%s" contains an invalid IP address.', $field),
                    array('status' => 400)
                );
            }
            $clean_addresses[] = trim($address);
        }
        return array_values(array_unique($clean_addresses));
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

    public static function delete_report()
    {
        if (!current_user_can('manage_options')) {
            wp_die('You are not allowed to delete Seewo reports.');
        }

        if (!isset($_POST['mac']) || !is_string($_POST['mac'])) {
            wp_die('A valid device MAC address is required.');
        }

        $mac = strtoupper(trim(sanitize_text_field(wp_unslash($_POST['mac']))));
        $mac = str_replace('-', ':', $mac);
        if (!preg_match('/^(?:[0-9A-F]{2}:){5}[0-9A-F]{2}$/', $mac)) {
            wp_die('A valid device MAC address is required.');
        }
        check_admin_referer('sn_seewo_delete_report_' . $mac);

        global $wpdb;

        $table_name = $wpdb->prefix . 'seewo_threat_reports';
        $deleted = $wpdb->delete($table_name, array('mac' => $mac), array('%s'));
        if ($deleted === false) {
            wp_die('Unable to delete the device report.');
        }

        $page = isset($_POST['paged']) && is_scalar($_POST['paged']) ? max(1, absint($_POST['paged'])) : 1;
        $requested_orderby = isset($_POST['orderby']) && is_string($_POST['orderby'])
            ? sanitize_key(wp_unslash($_POST['orderby']))
            : '';
        $orderby = in_array($requested_orderby, array('ip', 'mac', 'last_reported_at'), true)
            ? $requested_orderby
            : 'mac';
        $requested_order = isset($_POST['order']) && is_string($_POST['order'])
            ? sanitize_key(wp_unslash($_POST['order']))
            : '';
        $order = $requested_order === 'desc' ? 'desc' : 'asc';
        wp_safe_redirect(
            add_query_arg(
                array(
                    'page' => 'sn-seewo-reports',
                    'paged' => $page,
                    'orderby' => $orderby,
                    'order' => $order,
                    'report_deleted' => $deleted > 0 ? '1' : '0',
                ),
                admin_url('options-general.php')
            )
        );
        exit;
    }

    private static function render_sort_heading($column, $label, $current_orderby, $current_order)
    {
        $is_current = $current_orderby === $column;
        $next_order = $is_current && $current_order === 'asc' ? 'desc' : 'asc';
        $indicator = $is_current ? ($current_order === 'asc' ? ' ↑' : ' ↓') : '';
        $aria_sort = $is_current
            ? ' aria-sort="' . ($current_order === 'asc' ? 'ascending' : 'descending') . '"'
            : '';
        $url = add_query_arg(
            array(
                'page' => 'sn-seewo-reports',
                'orderby' => $column,
                'order' => $next_order,
                'paged' => 1,
            ),
            admin_url('options-general.php')
        );

        echo '<th scope="col"' . $aria_sort . '><a href="' . esc_url($url) . '">' .
            esc_html($label . $indicator) . '</a></th>';
    }

    private static function format_beijing_datetime($utc_datetime)
    {
        $datetime = new DateTimeImmutable($utc_datetime, new DateTimeZone('UTC'));
        return $datetime
            ->setTimezone(new DateTimeZone('Asia/Shanghai'))
            ->format('Y-m-d H:i:s');
    }

    private static function render_network_details($network_json)
    {
        if ($network_json === '') {
            echo '<span>未检测到</span>';
            return;
        }

        $adapter = json_decode($network_json, true);
        if (!is_array($adapter)) {
            echo '<span>网络信息无法解析</span>';
            return;
        }

        $addresses = isset($adapter['addresses']) && is_array($adapter['addresses'])
            ? $adapter['addresses']
            : array();
        $ip_summary = array();
        foreach ($addresses as $address) {
            if (is_array($address) && isset($address['ip']) && is_string($address['ip'])) {
                $ip_summary[] = $address['ip'];
            }
        }
        $summary = empty($ip_summary) ? '无 IP' : implode(', ', $ip_summary);
        $gateway_text = self::format_network_values($adapter, 'gateways');
        $dns_text = self::format_network_values($adapter, 'dns_servers');

        echo '<details><summary>' . esc_html($summary) . '</summary><ul>';
        self::render_network_detail('网卡', isset($adapter['name']) ? $adapter['name'] : '');
        self::render_network_detail('描述', isset($adapter['description']) ? $adapter['description'] : '');
        self::render_network_detail('类型', isset($adapter['type']) ? $adapter['type'] : '');
        self::render_network_detail('状态', isset($adapter['status']) ? $adapter['status'] : '');
        self::render_network_detail('MAC', isset($adapter['mac']) ? $adapter['mac'] : '');
        echo '<li>IP / 掩码：';
        if (empty($addresses)) {
            echo '无';
        } else {
            $address_details = array();
            foreach ($addresses as $address) {
                if (!is_array($address) || !isset($address['ip']) || !is_string($address['ip'])) {
                    continue;
                }
                $mask = isset($address['subnet_mask']) && is_string($address['subnet_mask'])
                    ? $address['subnet_mask']
                    : '';
                $address_details[] = esc_html($address['ip'] . ($mask !== '' ? ' / ' . $mask : ''));
            }
            echo implode('<br />', $address_details);
        }
        echo '</li>';
        echo '<li>网关：' . esc_html($gateway_text) . '</li>';
        echo '<li>DNS：' . esc_html($dns_text) . '</li>';
        if (array_key_exists('dhcp_enabled', $adapter)) {
            $dhcp_text = $adapter['dhcp_enabled'] === true
                ? '启用'
                : ($adapter['dhcp_enabled'] === false ? '关闭' : '未知');
            self::render_network_detail('DHCP', $dhcp_text);
        }
        echo '</ul></details>';
    }

    private static function render_raw_payload($raw_payload, $mac)
    {
        if (!is_string($raw_payload) || $raw_payload === '') {
            echo '<span>无原始数据</span>';
            return;
        }

        $dialog_id = 'sn-seewo-raw-' . md5($mac);
        $title_id = $dialog_id . '-title';

        echo '<button type="button" class="button button-small sn-seewo-open-raw" data-dialog-target="' .
            esc_attr($dialog_id) . '">查看 JSON</button>';
        echo '<dialog id="' . esc_attr($dialog_id) . '" class="sn-seewo-raw-dialog" aria-labelledby="' .
            esc_attr($title_id) . '" style="width:90vw;max-width:1100px;max-height:85vh;padding:20px;border:1px solid #8c8f94;border-radius:4px;">';
        echo '<div style="display:flex;align-items:center;justify-content:space-between;gap:16px;">';
        echo '<h2 id="' . esc_attr($title_id) . '" style="margin:0;">原始上报 JSON</h2>';
        echo '<form method="dialog"><button type="submit" class="button">关闭</button></form>';
        echo '</div>';
        echo '<pre style="white-space:pre-wrap;overflow-wrap:anywhere;max-height:68vh;overflow:auto;background:#f6f7f7;padding:12px;border:1px solid #dcdcde;border-radius:4px;">' .
            esc_html($raw_payload) . '</pre></dialog>';
    }

    private static function format_network_values($adapter, $key)
    {
        if (!isset($adapter[$key]) || !is_array($adapter[$key])) {
            return '无';
        }

        $values = array_filter($adapter[$key], 'is_string');
        return empty($values) ? '无' : implode(', ', $values);
    }

    private static function render_network_detail($label, $value)
    {
        echo '<li>' . esc_html($label) . '：' . esc_html(is_string($value) ? $value : '') . '</li>';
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
        $requested_orderby = isset($_GET['orderby']) && is_string($_GET['orderby'])
            ? sanitize_key(wp_unslash($_GET['orderby']))
            : '';
        $orderby = $requested_orderby !== '' ? $requested_orderby : 'mac';
        if (!in_array($orderby, array('ip', 'mac', 'last_reported_at'), true)) {
            $orderby = 'mac';
        }
        $requested_order = isset($_GET['order']) && is_string($_GET['order'])
            ? sanitize_key(wp_unslash($_GET['order']))
            : '';
        $order = $requested_order === 'desc'
            ? 'desc'
            : 'asc';
        $per_page = 50;
        $current_page = isset($_GET['paged']) && is_scalar($_GET['paged'])
            ? max(1, absint($_GET['paged']))
            : 1;
        $total = is_array($summary) ? (int) $summary['total'] : 0;
        $completed = is_array($summary) ? (int) $summary['completed'] : 0;
        $failed = is_array($summary) ? (int) $summary['failed'] : 0;
        $total_pages = max(1, (int) ceil($total / $per_page));
        $current_page = min($current_page, $total_pages);
        $offset = ($current_page - 1) * $per_page;
        $order_expression = $orderby === 'ip'
            ? 'INET6_ATON(ip)'
            : ($orderby === 'last_reported_at' ? 'last_reported_at' : 'mac');
        $reports = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT mac, ip, remark, wired_network, wireless_network, last_report_payload, hostname, status, message, tool_version, last_reported_at, report_count
                FROM {$table_name}
                ORDER BY {$order_expression} " . strtoupper($order) . ", mac ASC
                LIMIT %d OFFSET %d",
                $per_page,
                $offset
            ),
            ARRAY_A
        );
        $list_error = '';
        if (!is_array($reports)) {
            $list_error = $wpdb->last_error !== '' ? $wpdb->last_error : 'Unable to load device reports.';
            $reports = array();
        }

        $database_error = implode(' ', array_filter(array($summary_error, $list_error)));
        $token_generated = isset($_GET['token_generated']) && is_string($_GET['token_generated']) &&
            sanitize_text_field(wp_unslash($_GET['token_generated'])) === '1';
        $report_deleted = isset($_GET['report_deleted']) && is_string($_GET['report_deleted']) &&
            sanitize_text_field(wp_unslash($_GET['report_deleted'])) === '1';
        $report_missing = isset($_GET['report_deleted']) && is_string($_GET['report_deleted']) &&
            sanitize_text_field(wp_unslash($_GET['report_deleted'])) === '0';
        $pagination_base = remove_query_arg(array('paged', 'token_generated', 'report_deleted'));
        $pagination = $total_pages > 1
            ? paginate_links(
                array(
                    'base' => add_query_arg('paged', '%#%', $pagination_base),
                    'format' => '',
                    'current' => $current_page,
                    'total' => $total_pages,
                    'type' => 'list',
                    'prev_text' => '上一页',
                    'next_text' => '下一页',
                )
            )
            : '';

        ?>
        <div class="wrap">
            <h1>希沃设备威胁封堵上报</h1>
            <?php if ($token_generated) : ?>
                <div class="notice notice-success is-dismissible"><p>已随机生成并保存新的 32 位令牌，旧令牌已失效。</p></div>
            <?php endif; ?>
            <?php if ($report_deleted) : ?>
                <div class="notice notice-success is-dismissible"><p>设备上报记录已删除。</p></div>
            <?php elseif ($report_missing) : ?>
                <div class="notice notice-warning is-dismissible"><p>该设备记录已不存在。</p></div>
            <?php endif; ?>
            <?php if ($database_error !== '') : ?>
                <div class="notice notice-error"><p>无法读取设备上报数据：<?php echo esc_html($database_error); ?></p></div>
            <?php endif; ?>
            <p>
                已上报设备（按 MAC 去重）：<?php echo esc_html((string) $total); ?>；
                封堵完成：<?php echo esc_html((string) $completed); ?>；
                失败：<?php echo esc_html((string) $failed); ?>
            </p>
            <p>共 <?php echo esc_html((string) $total); ?> 条设备记录，每页 <?php echo esc_html((string) $per_page); ?> 条。</p>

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

                var rawButtons = document.querySelectorAll('.sn-seewo-open-raw');
                for (var rawIndex = 0; rawIndex < rawButtons.length; rawIndex++) {
                    rawButtons[rawIndex].addEventListener('click', function () {
                        var dialog = document.getElementById(this.getAttribute('data-dialog-target'));
                        if (dialog && typeof dialog.showModal === 'function') {
                            dialog.showModal();
                        }
                    });
                }

                var rawDialogs = document.querySelectorAll('.sn-seewo-raw-dialog');
                for (var dialogIndex = 0; dialogIndex < rawDialogs.length; dialogIndex++) {
                    rawDialogs[dialogIndex].addEventListener('click', function (event) {
                        if (event.target === this) {
                            this.close();
                        }
                    });
                }
            })();
            </script>

            <h2>设备最近上报</h2>
            <?php if ($pagination) : ?>
                <div class="tablenav"><div class="tablenav-pages"><?php echo $pagination; ?></div></div>
            <?php endif; ?>
            <table class="widefat striped">
                <thead>
                    <tr>
                        <th>设备名</th>
                        <th>教室备注</th>
                        <?php self::render_sort_heading('ip', 'IP', $orderby, $order); ?>
                        <?php self::render_sort_heading('mac', 'MAC', $orderby, $order); ?>
                        <th>有线网卡</th>
                        <th>无线网卡</th>
                        <th>封堵状态</th>
                        <?php self::render_sort_heading('last_reported_at', '上报时间', $orderby, $order); ?>
                        <th>工具版本</th>
                        <th>上报次数</th>
                        <th>说明</th>
                        <th>原始上报</th>
                        <th>操作</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($reports)) : ?>
                        <tr><td colspan="13">暂无设备上报。</td></tr>
                    <?php else : ?>
                        <?php foreach ($reports as $report) : ?>
                            <tr>
                                <td><?php echo esc_html($report['hostname']); ?></td>
                                <td><?php echo esc_html($report['remark']); ?></td>
                                <td><?php echo esc_html($report['ip']); ?></td>
                                <td><?php echo esc_html($report['mac']); ?></td>
                                <td><?php self::render_network_details($report['wired_network']); ?></td>
                                <td><?php self::render_network_details($report['wireless_network']); ?></td>
                                <td><?php echo esc_html($report['status'] === 'completed' ? '封堵完成' : '失败'); ?></td>
                                <td><?php echo esc_html(self::format_beijing_datetime($report['last_reported_at'])); ?></td>
                                <td><?php echo esc_html($report['tool_version']); ?></td>
                                <td><?php echo esc_html((string) $report['report_count']); ?></td>
                                <td><?php echo esc_html($report['message']); ?></td>
                                <td><?php self::render_raw_payload($report['last_report_payload'], $report['mac']); ?></td>
                                <td>
                                    <form
                                        method="post"
                                        action="<?php echo esc_url(admin_url('admin-post.php')); ?>"
                                        onsubmit="return confirm('确定删除这条设备记录？');"
                                    >
                                        <input type="hidden" name="action" value="sn_seewo_delete_report" />
                                        <input type="hidden" name="mac" value="<?php echo esc_attr($report['mac']); ?>" />
                                        <input type="hidden" name="paged" value="<?php echo esc_attr((string) $current_page); ?>" />
                                        <input type="hidden" name="orderby" value="<?php echo esc_attr($orderby); ?>" />
                                        <input type="hidden" name="order" value="<?php echo esc_attr($order); ?>" />
                                        <?php wp_nonce_field('sn_seewo_delete_report_' . $report['mac']); ?>
                                        <button type="submit" class="button button-small button-link-delete">删除</button>
                                    </form>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
            <?php if ($pagination) : ?>
                <div class="tablenav"><div class="tablenav-pages"><?php echo $pagination; ?></div></div>
            <?php endif; ?>
        </div>
        <?php
    }
}

register_activation_hook(__FILE__, array('StudyNote_Seewo_Threat_Reports', 'activate'));
StudyNote_Seewo_Threat_Reports::init();
