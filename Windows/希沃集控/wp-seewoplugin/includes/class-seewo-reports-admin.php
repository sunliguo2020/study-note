<?php
if (!defined('ABSPATH')) {
    exit;
}

final class StudyNote_Seewo_Threat_Reports_Admin
{
    public static function generate_token()
    {
        if (!current_user_can('manage_options')) {
            wp_die('You are not allowed to manage the Seewo report token.');
        }

        check_admin_referer('sn_seewo_generate_token');
        $token = wp_generate_password(32, false, false);
        update_option(StudyNote_Seewo_Threat_Reports::OPTION_TOKEN, $token, false);
        if (!hash_equals($token, (string) get_option(StudyNote_Seewo_Threat_Reports::OPTION_TOKEN, ''))) {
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
        $search_term = isset($_POST['search']) && is_string($_POST['search'])
            ? sanitize_text_field(wp_unslash($_POST['search']))
            : '';
        $search_status = isset($_POST['status_filter']) && is_string($_POST['status_filter'])
            ? sanitize_key(wp_unslash($_POST['status_filter']))
            : '';
        if (!in_array($search_status, array('completed', 'failed'), true)) {
            $search_status = '';
        }
        $requested_orderby = isset($_POST['orderby']) && is_string($_POST['orderby'])
            ? sanitize_key(wp_unslash($_POST['orderby']))
            : '';
        $orderby = in_array($requested_orderby, array('ip', 'mac', 'last_reported_at'), true)
            ? $requested_orderby
            : 'last_reported_at';
        $requested_order = isset($_POST['order']) && is_string($_POST['order'])
            ? sanitize_key(wp_unslash($_POST['order']))
            : '';
        $order = $requested_order === 'asc' ? 'asc' : 'desc';
        wp_safe_redirect(
            add_query_arg(
                array(
                    'page' => 'sn-seewo-reports',
                    'paged' => $page,
                    'orderby' => $orderby,
                    'order' => $order,
                    'search' => $search_term,
                    'status_filter' => $search_status,
                    'report_deleted' => $deleted > 0 ? '1' : '0',
                ),
                admin_url('options-general.php')
            )
        );
        exit;
    }

    public static function export_reports()
    {
        if (!current_user_can('manage_options')) {
            wp_die('You are not allowed to export Seewo reports.');
        }
        check_admin_referer('sn_seewo_export_reports');

        global $wpdb;

        $table_name = $wpdb->prefix . 'seewo_threat_reports';
        $exported_at = wp_date('Y-m-d H:i:s');
        $filename_timestamp = wp_date('Ymd-His');
        $last_id = 0;
        $batch_size = 200;

        $output = fopen('php://temp/maxmemory:5242880', 'w+');
        if ($output === false) {
            wp_die('Unable to create the CSV export stream.');
        }

        fwrite($output, "\xEF\xBB\xBF");
        fputcsv($output, array(
            '记录 ID',
            'MAC',
            'IP',
            '教室备注',
            '设备名',
            '任务状态',
            '说明',
            '工具版本',
            '最近上报时间（UTC）',
            '上报次数',
            '有线网卡信息（JSON）',
            '无线网卡信息（JSON）',
            '原始上报内容（JSON）',
        ));

        while (true) {
            $reports = $wpdb->get_results(
                $wpdb->prepare(
                    "SELECT id, mac, ip, remark, hostname, status, message, tool_version, last_reported_at,
                        report_count, wired_network, wireless_network, last_report_payload
                    FROM {$table_name}
                    WHERE id > %d
                    ORDER BY id ASC
                    LIMIT %d",
                    $last_id,
                    $batch_size
                ),
                ARRAY_A
            );
            if (!is_array($reports)) {
                fclose($output);
                wp_die(
                    'Unable to load report records for export. ' .
                    ($wpdb->last_error !== '' ? esc_html($wpdb->last_error) : '')
                );
            }
            if (empty($reports)) {
                break;
            }

            foreach ($reports as $report) {
                fputcsv($output, array_map(array(__CLASS__, 'csv_safe_value'), array_values($report)));
                $last_id = (int) $report['id'];
            }
        }

        fputcsv($output, array('导出时间', $exported_at));
        rewind($output);
        nocache_headers();
        header('Content-Type: text/csv; charset=UTF-8');
        header('Content-Disposition: attachment; filename="seewo-reports-' . $filename_timestamp . '.csv"');
        header('X-Content-Type-Options: nosniff');
        fpassthru($output);
        fclose($output);
        exit;
    }

    private static function csv_safe_value($value)
    {
        $value = is_scalar($value) ? (string) $value : '';
        if (preg_match('/^[\t\r\n ]*[=+\-@]/', $value)) {
            return "'" . $value;
        }
        return $value;
    }

    private static function render_sort_heading($column, $label, $current_orderby, $current_order, $search_term, $search_status)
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
                'search' => $search_term,
                'status_filter' => $search_status,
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
        $search_term = isset($_GET['search']) && is_string($_GET['search'])
            ? sanitize_text_field(wp_unslash($_GET['search']))
            : '';
        $search_term = substr($search_term, 0, 100);
        $requested_status = isset($_GET['status_filter']) && is_string($_GET['status_filter'])
            ? sanitize_key(wp_unslash($_GET['status_filter']))
            : '';
        $search_status = in_array($requested_status, array('completed', 'failed'), true)
            ? $requested_status
            : '';

        $where_clauses = array();
        $where_args = array();
        if ($search_status !== '') {
            $where_clauses[] = 'status = %s';
            $where_args[] = $search_status;
        }
        if ($search_term !== '') {
            $like = '%' . $wpdb->esc_like($search_term) . '%';
            $where_clauses[] = '(hostname LIKE %s OR remark LIKE %s OR ip LIKE %s OR mac LIKE %s OR status LIKE %s OR message LIKE %s OR tool_version LIKE %s OR wired_network LIKE %s OR wireless_network LIKE %s)';
            for ($index = 0; $index < 9; $index++) {
                $where_args[] = $like;
            }
        }
        $where_sql = empty($where_clauses) ? '' : ' WHERE ' . implode(' AND ', $where_clauses);

        $summary_sql = "SELECT
                COUNT(*) AS total,
                COALESCE(SUM(CASE WHEN status = 'completed' THEN 1 ELSE 0 END), 0) AS completed,
                COALESCE(SUM(CASE WHEN status = 'failed' THEN 1 ELSE 0 END), 0) AS failed
            FROM {$table_name}" . $where_sql;
        $summary = empty($where_args)
            ? $wpdb->get_row($summary_sql, ARRAY_A)
            : $wpdb->get_row($wpdb->prepare($summary_sql, $where_args), ARRAY_A);
        $summary_error = !is_array($summary)
            ? ($wpdb->last_error !== '' ? $wpdb->last_error : 'Unable to load report counts.')
            : '';
        $requested_orderby = isset($_GET['orderby']) && is_string($_GET['orderby'])
            ? sanitize_key(wp_unslash($_GET['orderby']))
            : '';
        $orderby = $requested_orderby !== '' ? $requested_orderby : 'last_reported_at';
        if (!in_array($orderby, array('ip', 'mac', 'last_reported_at'), true)) {
            $orderby = 'last_reported_at';
        }
        $requested_order = isset($_GET['order']) && is_string($_GET['order'])
            ? sanitize_key(wp_unslash($_GET['order']))
            : '';
        $order = $requested_order === 'asc' ? 'asc' : 'desc';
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
        $reports_sql =
            "SELECT mac, ip, remark, wired_network, wireless_network, last_report_payload, hostname, status, message, tool_version, last_reported_at, report_count
            FROM {$table_name}" . $where_sql .
            " ORDER BY {$order_expression} " . strtoupper($order) . ", mac ASC
            LIMIT %d OFFSET %d";
        $reports_args = array_merge($where_args, array($per_page, $offset));
        $reports = $wpdb->get_results($wpdb->prepare($reports_sql, $reports_args), ARRAY_A);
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
            <h1>希沃设备任务执行上报</h1>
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
                任务完成：<?php echo esc_html((string) $completed); ?>；
                失败：<?php echo esc_html((string) $failed); ?>
                <?php if ($search_term !== '' || $search_status !== '') : ?>（当前筛选结果）<?php endif; ?>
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
                        value="<?php echo esc_attr(rest_url(StudyNote_Seewo_Threat_Reports::REST_NAMESPACE . '/report')); ?>"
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
                        value="<?php echo esc_attr((string) get_option(StudyNote_Seewo_Threat_Reports::OPTION_TOKEN, '')); ?>"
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

                document.addEventListener('click', function (event) {
                    var target = event.target;
                    if (!target || typeof target.closest !== 'function') {
                        return;
                    }

                    var openButton = target.closest('.sn-seewo-open-raw');
                    if (openButton) {
                        var dialog = document.getElementById(openButton.getAttribute('data-dialog-target'));
                        if (dialog && typeof dialog.showModal === 'function') {
                            dialog.showModal();
                        }
                        return;
                    }

                    if (target.classList.contains('sn-seewo-raw-dialog') && typeof target.close === 'function') {
                        target.close();
                    }
                });
            })();
            </script>

            <h2>设备最近上报</h2>
            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" style="margin:12px 0;">
                <input type="hidden" name="action" value="sn_seewo_export_reports" />
                <?php wp_nonce_field('sn_seewo_export_reports'); ?>
                <?php submit_button('导出全部记录为 CSV', 'secondary', 'submit', false); ?>
                <span class="description">导出全部设备记录，不受当前查找或筛选条件影响。</span>
            </form>
            <form method="get" class="search-box" style="margin:12px 0;">
                <input type="hidden" name="page" value="sn-seewo-reports" />
                <input type="hidden" name="orderby" value="<?php echo esc_attr($orderby); ?>" />
                <input type="hidden" name="order" value="<?php echo esc_attr($order); ?>" />
                <label for="sn-seewo-search" class="screen-reader-text">查找设备</label>
                <input
                    type="search"
                    id="sn-seewo-search"
                    name="search"
                    value="<?php echo esc_attr($search_term); ?>"
                    placeholder="设备名、备注、IP、MAC、说明..."
                    class="regular-text"
                />
                <label for="sn-seewo-status-filter" class="screen-reader-text">筛选任务状态</label>
                <select id="sn-seewo-status-filter" name="status_filter">
                    <option value="">全部状态</option>
                    <option value="completed"<?php selected($search_status, 'completed'); ?>>任务完成</option>
                    <option value="failed"<?php selected($search_status, 'failed'); ?>>失败</option>
                </select>
                <button type="submit" class="button">查找 / 筛选</button>
                <?php if ($search_term !== '' || $search_status !== '') : ?>
                    <a class="button" href="<?php echo esc_url(add_query_arg(array(
                        'page' => 'sn-seewo-reports',
                        'orderby' => $orderby,
                        'order' => $order,
                    ), admin_url('options-general.php'))); ?>">清除筛选</a>
                <?php endif; ?>
            </form>
            <?php if ($pagination) : ?>
                <div class="tablenav"><div class="tablenav-pages"><?php echo $pagination; ?></div></div>
            <?php endif; ?>
            <table class="widefat striped">
                <thead>
                    <tr>
                        <th>设备名</th>
                        <th>教室备注</th>
                        <?php self::render_sort_heading('ip', 'IP', $orderby, $order, $search_term, $search_status); ?>
                        <?php self::render_sort_heading('mac', 'MAC', $orderby, $order, $search_term, $search_status); ?>
                        <th>有线网卡</th>
                        <th>无线网卡</th>
                        <th>任务状态</th>
                        <?php self::render_sort_heading('last_reported_at', '上报时间', $orderby, $order, $search_term, $search_status); ?>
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
                                <td><?php echo esc_html($report['status'] === 'completed' ? '任务完成' : '失败'); ?></td>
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
                                        <input type="hidden" name="search" value="<?php echo esc_attr($search_term); ?>" />
                                        <input type="hidden" name="status_filter" value="<?php echo esc_attr($search_status); ?>" />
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
