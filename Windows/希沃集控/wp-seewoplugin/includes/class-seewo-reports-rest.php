<?php
if (!defined('ABSPATH')) {
    exit;
}

final class StudyNote_Seewo_Threat_Reports_REST
{
    public static function register_routes()
    {
        register_rest_route(
            StudyNote_Seewo_Threat_Reports::REST_NAMESPACE,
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
        $expected_token = (string) get_option(StudyNote_Seewo_Threat_Reports::OPTION_TOKEN, '');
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


}
