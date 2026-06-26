<?php
/**
 * Plugin Name: Limit Checker
 * Description: Logs and tests PHP configuration limits (memory, input vars, upload size, etc.).
 * Version: 1.9.3
 * Author: Mohamad
 * Author URI: https://github.com/rahmanzadehm1
 * Text Domain: limit-checker
 */

defined('ABSPATH') || exit;

define('LIMIT_CHECKER_VERSION', '1.9.3');
define('LIMIT_CHECKER_LOG_FILE', WP_CONTENT_DIR . '/limit-check-log.log');
define('LIMIT_CHECKER_MAX_LOG_LINES', 20);

global $limit_check_errors;
$limit_check_errors = [];

/**
 * PHP limit-related error message patterns.
 */
function limit_check_is_limit_error($errno, $errstr) {
    $patterns = [
        'Allowed memory size',
        'exhausted (tried to allocate',
        'Input variables exceeded',
        'max_input_vars',
        'POST Content-Length',
        'post_max_size',
        'Maximum execution time',
        'maximum execution time',
        'seconds exceeded',
        'upload_max_filesize',
        'UPLOAD_ERR_INI_SIZE',
    ];

    foreach ($patterns as $pattern) {
        if (stripos($errstr, $pattern) !== false) {
            return true;
        }
    }

    return false;
}

function limit_check_error_handler($errno, $errstr, $errfile, $errline) {
    if (!limit_check_is_limit_error($errno, $errstr)) {
        return false;
    }

    global $limit_check_errors;
    $limit_check_errors[] = [
        'type'    => limit_check_error_type_label($errno),
        'message' => $errstr,
        'file'    => $errfile,
        'line'    => $errline,
    ];

    return true;
}

function limit_check_shutdown_function() {
    $error = error_get_last();

    if ($error !== null && limit_check_is_limit_error($error['type'], $error['message'])) {
        limit_check_error_handler($error['type'], $error['message'], $error['file'], $error['line']);
    }

    limit_check_store_errors();
}

set_error_handler('limit_check_error_handler');
register_shutdown_function('limit_check_shutdown_function');

add_action('plugins_loaded', 'limit_check_detect_request_limit_violations', 1);

/**
 * Bytes/count to add above the current ini limit for each test.
 */
function limit_check_get_overrun($key, $limit_value) {
    switch ($key) {
        case 'max_input_vars':
            $n = (int) $limit_value;
            return max(50, (int) ceil($n * 0.05));

        case 'max_execution_time':
            $n = (int) $limit_value;
            return max(2, (int) ceil($n * 0.1));

        default:
            $n = (int) $limit_value;
            return max(1024, (int) ceil($n * 0.01));
    }
}

/**
 * Detect limit violations on any POST request (site-wide, not only tests).
 */
function limit_check_detect_request_limit_violations() {
    static $checked = false;

    if ($checked || !isset($_SERVER['REQUEST_METHOD']) || $_SERVER['REQUEST_METHOD'] !== 'POST') {
        return;
    }

    $checked = true;

    $content_length = isset($_SERVER['CONTENT_LENGTH']) ? (int) $_SERVER['CONTENT_LENGTH'] : 0;
    $post_max       = wp_convert_hr_to_bytes(ini_get('post_max_size'));

    if ($post_max > 0 && $content_length > $post_max) {
        limit_check_log_message(
            sprintf(
                'POST Content-Length of %d bytes exceeds post_max_size (%s / %d bytes)',
                $content_length,
                ini_get('post_max_size'),
                $post_max
            ),
            'DETECT'
        );
    }

    if (!empty($_FILES)) {
        limit_check_scan_upload_errors($_FILES, isset($_SERVER['REQUEST_URI']) ? $_SERVER['REQUEST_URI'] : '');
    }
}

function limit_check_scan_upload_errors($files, $uri, $prefix = '') {
    if (isset($files['error']) && !is_array($files['error'])) {
        if ((int) $files['error'] === UPLOAD_ERR_INI_SIZE) {
            limit_check_log_message(
                sprintf(
                    'Upload exceeds upload_max_filesize (%s) on %s%s',
                    ini_get('upload_max_filesize'),
                    $prefix,
                    $uri ?: 'unknown URI'
                ),
                'DETECT'
            );
        }
        return;
    }

    foreach ($files as $name => $file) {
        limit_check_scan_upload_errors($file, $uri, $prefix . $name . '/');
    }
}

function limit_check_error_type_label($errno) {
    if (is_string($errno) && $errno !== '') {
        return $errno;
    }

    $map = [
        E_ERROR             => 'E_ERROR',
        E_WARNING           => 'E_WARNING',
        E_PARSE             => 'E_PARSE',
        E_NOTICE            => 'E_NOTICE',
        E_CORE_ERROR        => 'E_CORE_ERROR',
        E_COMPILE_ERROR     => 'E_COMPILE_ERROR',
        E_USER_ERROR        => 'E_USER_ERROR',
        E_USER_WARNING      => 'E_USER_WARNING',
        E_USER_NOTICE       => 'E_USER_NOTICE',
        E_RECOVERABLE_ERROR => 'E_RECOVERABLE_ERROR',
    ];

    return $map[$errno] ?? 'PHP';
}

function limit_check_log_message($message, $type = 'TEST') {
    global $limit_check_errors;
    $limit_check_errors[] = [
        'type'    => $type,
        'message' => $message,
        'file'    => '',
        'line'    => 0,
    ];
    limit_check_store_errors();
}

function limit_check_write_temp_file($size) {
    $tmp = wp_tempnam('limit-check');
    $fh  = fopen($tmp, 'wb');

    if (!$fh) {
        return false;
    }

    $chunk     = str_repeat('x', 1024 * 1024);
    $written   = 0;
    $chunk_len = strlen($chunk);

    while ($written < $size) {
        $to_write = min($chunk_len, $size - $written);
        fwrite($fh, substr($chunk, 0, $to_write));
        $written += $to_write;
    }

    fclose($fh);

    return $tmp;
}

function limit_check_curl_available() {
    return function_exists('curl_init') && function_exists('curl_exec');
}

function limit_check_curl_post_multipart($url, $fields, $file_field, $file_path, $filename) {
    if (!limit_check_curl_available() || !file_exists($file_path)) {
        return false;
    }

    $fields[$file_field] = new CURLFile($file_path, 'application/octet-stream', $filename);
    $ch                  = curl_init($url);

    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => $fields,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 300,
        CURLOPT_SSL_VERIFYPEER => false,
        CURLOPT_SSL_VERIFYHOST => false,
    ]);

    $response = curl_exec($ch);
    $error    = curl_error($ch);
    curl_close($ch);

    return $error === '' ? $response : false;
}

function limit_check_trim_log_file($log_file) {
    if (!file_exists($log_file)) {
        return;
    }

    $lines = file($log_file, FILE_IGNORE_NEW_LINES);
    if (count($lines) > LIMIT_CHECKER_MAX_LOG_LINES) {
        $lines = array_slice($lines, -LIMIT_CHECKER_MAX_LOG_LINES);
        file_put_contents($log_file, implode("\n", $lines) . "\n");
    }
}

function limit_check_store_errors() {
    global $limit_check_errors;

    if (empty($limit_check_errors)) {
        return;
    }

    foreach ($limit_check_errors as $error) {
        $timestamp = date('Y-m-d H:i:s');
        $log_message = sprintf(
            "[%s] [%s] %s in %s on line %d\n",
            $timestamp,
            $error['type'],
            $error['message'],
            $error['file'] ?: 'n/a',
            $error['line']
        );
        error_log($log_message, 3, LIMIT_CHECKER_LOG_FILE);
    }

    $limit_check_errors = [];
    limit_check_trim_log_file(LIMIT_CHECKER_LOG_FILE);
}

function limit_check_get_php_settings() {
    return [
        'max_input_vars'      => ini_get('max_input_vars'),
        'memory_limit'        => ini_get('memory_limit'),
        'post_max_size'       => ini_get('post_max_size'),
        'upload_max_filesize' => ini_get('upload_max_filesize'),
        'max_execution_time'  => ini_get('max_execution_time'),
    ];
}

/**
 * Thresholds and recommended values (WordPress hosting guidelines).
 */
function limit_check_get_setting_thresholds() {
    return [
        'max_input_vars' => [
            'good'        => 3000,
            'warning'     => 1000,
            'recommended' => '3000',
        ],
        'memory_limit' => [
            'good'        => 256 * 1024 * 1024,
            'warning'     => 128 * 1024 * 1024,
            'recommended' => '256M',
            'type'        => 'bytes',
        ],
        'post_max_size' => [
            'good'        => 64 * 1024 * 1024,
            'warning'     => 32 * 1024 * 1024,
            'recommended' => '64M',
            'type'        => 'bytes',
        ],
        'upload_max_filesize' => [
            'good'        => 64 * 1024 * 1024,
            'warning'     => 32 * 1024 * 1024,
            'recommended' => '64M',
            'type'        => 'bytes',
        ],
        'max_execution_time' => [
            'good'        => 120,
            'warning'     => 30,
            'recommended' => '120',
            'unlimited'   => true,
        ],
    ];
}

function limit_check_get_recommended_hint($key) {
    $thresholds = limit_check_get_setting_thresholds();

    if (!isset($thresholds[$key])) {
        return '';
    }

    $config = $thresholds[$key];
    $hint   = $config['recommended'];

    if (!empty($config['unlimited'])) {
        $hint .= ' (' . __('or 0 = unlimited', 'limit-checker') . ')';
    }

    return $hint;
}

/**
 * Evaluate a PHP setting against common WordPress hosting recommendations.
 *
 * @return string good|warning|bad
 */
function limit_check_evaluate_setting($key, $value) {
    $thresholds = limit_check_get_setting_thresholds();

    if (!isset($thresholds[$key])) {
        return 'warning';
    }

    $config = $thresholds[$key];

    switch ($key) {
        case 'max_input_vars':
            $num = (int) $value;
            if ($num >= $config['good']) {
                return 'good';
            }
            if ($num >= $config['warning']) {
                return 'warning';
            }
            return 'bad';

        case 'memory_limit':
        case 'post_max_size':
        case 'upload_max_filesize':
            $bytes = wp_convert_hr_to_bytes($value);
            if ($bytes >= $config['good']) {
                return 'good';
            }
            if ($bytes >= $config['warning']) {
                return 'warning';
            }
            return 'bad';

        case 'max_execution_time':
            $seconds = (int) $value;
            if ($seconds === 0) {
                return 'good';
            }
            if ($seconds >= $config['good']) {
                return 'good';
            }
            if ($seconds >= $config['warning']) {
                return 'warning';
            }
            return 'bad';
    }

    return 'warning';
}

function limit_check_status_label($status) {
    switch ($status) {
        case 'good':
            return __('Recommended', 'limit-checker');
        case 'warning':
            return __('Acceptable', 'limit-checker');
        default:
            return __('Below recommended', 'limit-checker');
    }
}

function limit_check_clear_logs() {
    if (file_exists(LIMIT_CHECKER_LOG_FILE)) {
        file_put_contents(LIMIT_CHECKER_LOG_FILE, '');
    }

    global $limit_check_errors;
    $limit_check_errors = [];
}

function limit_check_get_log_contents() {
    if (!file_exists(LIMIT_CHECKER_LOG_FILE)) {
        return '';
    }

    return trim((string) file_get_contents(LIMIT_CHECKER_LOG_FILE));
}

function limit_check_has_logs() {
    return limit_check_get_log_contents() !== '';
}

add_action('admin_init', 'limit_check_handle_clear_logs');

function limit_check_handle_clear_logs() {
    if (!isset($_POST['limit_check_clear_logs'])) {
        return;
    }

    if (!current_user_can('manage_options')) {
        return;
    }

    check_admin_referer('limit_check_clear_logs');
    limit_check_clear_logs();

    wp_safe_redirect(add_query_arg('cleared', '1', admin_url('admin.php?page=limit-check')));
    exit;
}

add_action('admin_menu', 'limit_check_register_menu');

function limit_check_register_menu() {
    add_menu_page(
        __('Limit Checker', 'limit-checker'),
        __('Limit Checker', 'limit-checker'),
        'manage_options',
        'limit-check',
        'limit_check_render_admin_page',
        'dashicons-admin-generic',
        20
    );
}

add_action('admin_enqueue_scripts', 'limit_check_enqueue_admin_assets');

function limit_check_enqueue_admin_assets($hook) {
    if ($hook !== 'toplevel_page_limit-check') {
        return;
    }

    wp_enqueue_style(
        'limit-checker-admin',
        plugin_dir_url(__FILE__) . 'assets/css/admin.css',
        [],
        LIMIT_CHECKER_VERSION
    );

    wp_enqueue_script(
        'limit-checker-admin',
        plugin_dir_url(__FILE__) . 'assets/js/admin.js',
        ['jquery'],
        LIMIT_CHECKER_VERSION,
        true
    );

    wp_localize_script('limit-checker-admin', 'limitChecker', [
        'ajaxUrl' => admin_url('admin-ajax.php'),
        'nonce'   => wp_create_nonce('limit_check_run_test'),
        'limits'  => [
            'max_input_vars'      => (int) ini_get('max_input_vars'),
            'post_max_size'       => wp_convert_hr_to_bytes(ini_get('post_max_size')),
            'upload_max_filesize' => wp_convert_hr_to_bytes(ini_get('upload_max_filesize')),
            'max_execution_time'  => (int) ini_get('max_execution_time'),
        ],
        'overrun' => [
            'max_input_vars'      => limit_check_get_overrun('max_input_vars', ini_get('max_input_vars')),
            'post_max_size'       => limit_check_get_overrun('post_max_size', wp_convert_hr_to_bytes(ini_get('post_max_size'))),
            'upload_max_filesize' => limit_check_get_overrun('upload_max_filesize', wp_convert_hr_to_bytes(ini_get('upload_max_filesize'))),
            'max_execution_time'  => limit_check_get_overrun('max_execution_time', ini_get('max_execution_time')),
        ],
        'maxClientPayload' => 12 * 1024 * 1024,
    ]);
}

add_action('wp_ajax_limit_check_run_test', 'limit_check_ajax_run_test');

function limit_check_ajax_run_test() {
    if (!current_user_can('manage_options')) {
        wp_send_json_error(['message' => 'Unauthorized'], 403);
    }

    check_ajax_referer('limit_check_run_test', 'nonce');

    $test = isset($_POST['test_limit']) ? sanitize_key($_POST['test_limit']) : '';
    $allowed = array_keys(limit_check_get_php_settings());

    if (!in_array($test, $allowed, true)) {
        wp_send_json_error(['message' => 'Invalid test']);
    }

    switch ($test) {
        case 'max_input_vars':
            limit_check_test_max_input_vars();
            break;
        case 'memory_limit':
            limit_check_test_memory_limit();
            break;
        case 'post_max_size':
            limit_check_test_post_max_size();
            break;
        case 'upload_max_filesize':
            limit_check_test_upload_max_filesize();
            break;
        case 'max_execution_time':
            limit_check_test_max_execution_time();
            break;
    }

    wp_send_json_success(['message' => 'Test completed. Check the log for results.']);
}

function limit_check_test_max_input_vars() {
    $expected = isset($_POST['expected_count']) ? (int) $_POST['expected_count'] : 0;
    $received = 0;
    $max_vars = (int) ini_get('max_input_vars');
    $overrun  = limit_check_get_overrun('max_input_vars', $max_vars);

    foreach ($_POST as $key => $value) {
        if (strpos($key, 'var_') === 0) {
            $received++;
        }
    }

    if ($expected > 0 && $received < $expected) {
        limit_check_log_message(
            sprintf(
                'max_input_vars exceeded: sent %d fields, received %d (limit %d + overrun %d)',
                $expected,
                $received,
                $max_vars,
                $overrun
            )
        );
        return;
    }

    if ($expected > 0) {
        limit_check_log_message(
            sprintf(
                'max_input_vars test completed: all %d fields received (limit %d).',
                $received,
                $max_vars
            )
        );
    }
}

function limit_check_test_memory_limit() {
    $chunks = [];

    while (true) {
        $chunks[] = str_repeat('x', 1024 * 1024);
    }
}

function limit_check_test_post_max_size() {
    if (!empty($_POST['server_side'])) {
        limit_check_test_post_max_size_via_curl();
        return;
    }

    $content_length = isset($_SERVER['CONTENT_LENGTH']) ? (int) $_SERVER['CONTENT_LENGTH'] : 0;
    $post_max       = wp_convert_hr_to_bytes(ini_get('post_max_size'));
    $overrun        = limit_check_get_overrun('post_max_size', $post_max);
    $expected       = isset($_POST['expected_bytes']) ? (int) $_POST['expected_bytes'] : 0;

    if ($post_max > 0 && $content_length > $post_max) {
        limit_check_log_message(
            sprintf(
                'post_max_size exceeded: request %d bytes > limit %s (%d bytes, overrun target %d)',
                $content_length,
                ini_get('post_max_size'),
                $post_max,
                $overrun
            )
        );
        return;
    }

    if ($expected > 0 && empty($_POST['payload']) && empty($_FILES['payload']) && $content_length > 0) {
        limit_check_log_message(
            sprintf(
                'post_max_size exceeded: sent ~%d bytes but payload missing (limit %s / %d bytes)',
                $expected,
                ini_get('post_max_size'),
                $post_max
            )
        );
        return;
    }

    if ($expected > 0) {
        $received = 0;
        if (!empty($_FILES['payload']['size'])) {
            $received = (int) $_FILES['payload']['size'];
        } elseif (isset($_POST['payload'])) {
            $received = strlen((string) $_POST['payload']);
        }

        limit_check_log_message(
            sprintf(
                'post_max_size test completed: received %d bytes (limit %s / %d bytes, overrun %d).',
                $received,
                ini_get('post_max_size'),
                $post_max,
                $overrun
            )
        );
    }
}

function limit_check_test_post_max_size_via_curl() {
    $post_max   = wp_convert_hr_to_bytes(ini_get('post_max_size'));
    $overrun    = limit_check_get_overrun('post_max_size', $post_max);
    $test_size  = $post_max + $overrun;
    $tmp        = limit_check_write_temp_file($test_size);

    if (!$tmp) {
        limit_check_log_message('post_max_size test failed: could not create temporary file.');
        return;
    }

    limit_check_log_message(
        sprintf(
            'post_max_size test: sending %d bytes via server (limit %s + %d bytes overrun)',
            $test_size,
            ini_get('post_max_size'),
            $overrun
        )
    );

    if (!limit_check_curl_available()) {
        @unlink($tmp);
        limit_check_log_message('post_max_size test failed: cURL is not available on this server.');
        return;
    }

    $fields = [
        'action'         => 'limit_check_run_test',
        'test_limit'     => 'post_max_size',
        'nonce'          => wp_create_nonce('limit_check_run_test'),
        'expected_bytes' => $test_size,
    ];

    limit_check_curl_post_multipart(admin_url('admin-ajax.php'), $fields, 'payload', $tmp, 'payload.bin');
    @unlink($tmp);
}

function limit_check_test_upload_max_filesize() {
    if (!empty($_POST['server_side'])) {
        limit_check_test_upload_max_filesize_via_curl();
        return;
    }

    $upload_limit = wp_convert_hr_to_bytes(ini_get('upload_max_filesize'));
    $post_max     = wp_convert_hr_to_bytes(ini_get('post_max_size'));
    $overrun      = limit_check_get_overrun('upload_max_filesize', $upload_limit);
    $content_len  = isset($_SERVER['CONTENT_LENGTH']) ? (int) $_SERVER['CONTENT_LENGTH'] : 0;
    $expected     = isset($_POST['expected_bytes']) ? (int) $_POST['expected_bytes'] : 0;

    if (empty($_FILES['limit_check_file'])) {
        if ($post_max > 0 && $content_len > $post_max) {
            limit_check_log_message(
                sprintf(
                    'upload test blocked: request %d bytes exceeds post_max_size (%s). Raise post_max_size above upload test size.',
                    $content_len,
                    ini_get('post_max_size')
                )
            );
            return;
        }

        if ($expected > 0 && $content_len > 0) {
            limit_check_log_message(
                sprintf(
                    'upload_max_filesize exceeded: sent ~%d bytes but file missing (upload limit %s / %d bytes)',
                    $expected,
                    ini_get('upload_max_filesize'),
                    $upload_limit
                )
            );
            return;
        }

        limit_check_log_message('upload test: no file received in request.');
        return;
    }

    $file = $_FILES['limit_check_file'];

    if ((int) $file['error'] === UPLOAD_ERR_INI_SIZE) {
        limit_check_log_message(
            sprintf(
                'upload_max_filesize exceeded: file rejected by PHP (limit %s / %d bytes, overrun %d)',
                ini_get('upload_max_filesize'),
                $upload_limit,
                $overrun
            )
        );
        return;
    }

    if ((int) $file['error'] !== UPLOAD_ERR_OK) {
        limit_check_log_message('upload test failed with PHP upload error code: ' . (int) $file['error']);
        return;
    }

    $received = (int) $file['size'];
    limit_check_log_message(
        sprintf(
            'upload_max_filesize test completed: received %d bytes (limit %s / %d bytes).',
            $received,
            ini_get('upload_max_filesize'),
            $upload_limit
        )
    );
}

function limit_check_test_upload_max_filesize_via_curl() {
    $upload_limit = wp_convert_hr_to_bytes(ini_get('upload_max_filesize'));
    $overrun      = limit_check_get_overrun('upload_max_filesize', $upload_limit);
    $test_size    = $upload_limit + $overrun;
    $tmp          = limit_check_write_temp_file($test_size);

    if (!$tmp) {
        limit_check_log_message('upload_max_filesize test failed: could not create temporary file.');
        return;
    }

    limit_check_log_message(
        sprintf(
            'upload_max_filesize test: sending %d bytes via server (limit %s + %d bytes overrun)',
            $test_size,
            ini_get('upload_max_filesize'),
            $overrun
        )
    );

    if (!limit_check_curl_available()) {
        @unlink($tmp);
        limit_check_log_message('upload_max_filesize test failed: cURL is not available on this server.');
        return;
    }

    $fields = [
        'action'         => 'limit_check_run_test',
        'test_limit'     => 'upload_max_filesize',
        'nonce'          => wp_create_nonce('limit_check_run_test'),
        'expected_bytes' => $test_size,
    ];

    limit_check_curl_post_multipart(
        admin_url('admin-ajax.php'),
        $fields,
        'limit_check_file',
        $tmp,
        'limit-check-test.bin'
    );
    @unlink($tmp);
}

function limit_check_test_max_execution_time() {
    $max_time = (int) ini_get('max_execution_time');

    if ($max_time <= 0) {
        limit_check_log_message('max_execution_time is unlimited; cannot run a timeout test.');
        return;
    }

    $overrun        = limit_check_get_overrun('max_execution_time', $max_time);
    $safety_seconds = $max_time + $overrun + 15;

    @ini_set('max_execution_time', (string) $max_time);
    if (function_exists('set_time_limit')) {
        @set_time_limit($max_time);
    }

    limit_check_log_message(
        sprintf(
            'max_execution_time test started (ini limit: %d s). Using CPU busy-loop because sleep() is not counted on most hosts.',
            $max_time
        )
    );

    // sleep() does not count toward max_execution_time on most PHP builds — use real CPU work.
    $start   = microtime(true);
    $payload = str_repeat('x', 4096);

    while (true) {
        hash('sha256', $payload);

        if ((microtime(true) - $start) >= $safety_seconds) {
            limit_check_log_message(
                sprintf(
                    'max_execution_time test: no PHP fatal after %d s of CPU work (ini limit: %d s). set_time_limit may be disabled on this host.',
                    (int) ceil(microtime(true) - $start),
                    $max_time
                )
            );
            break;
        }
    }
}

function limit_check_render_admin_page() {
    if (!current_user_can('manage_options')) {
        return;
    }

    $settings = limit_check_get_php_settings();
    $log      = limit_check_get_log_contents();

    echo '<div class="wrap">';
    echo '<h1>' . esc_html__('Limit Checker', 'limit-checker') . '</h1>';

    if (isset($_GET['cleared'])) {
        echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__('Logs cleared.', 'limit-checker') . '</p></div>';
    }

    echo '<h2>' . esc_html__('Current PHP Settings', 'limit-checker') . '</h2>';
    echo '<p class="description">' . esc_html__('Colors follow common WordPress hosting recommendations.', 'limit-checker') . '</p>';
    echo '<table class="widefat fixed striped limit-checker-settings">';
    echo '<thead><tr><th>' . esc_html__('Setting', 'limit-checker') . '</th><th>' . esc_html__('Value', 'limit-checker') . '</th><th>' . esc_html__('Status', 'limit-checker') . '</th></tr></thead><tbody>';

    foreach ($settings as $key => $value) {
        $status      = limit_check_evaluate_setting($key, $value);
        $status_text = limit_check_status_label($status);
        $value_html  = '<div class="limit-checker-value-cell">';
        $value_html .= sprintf(
            '<span class="limit-checker-value limit-checker-value--%1$s">%2$s</span>',
            esc_attr($status),
            esc_html($value)
        );

        if ($status !== 'good') {
            $value_html .= sprintf(
                '<span class="limit-checker-recommended-hint limit-checker-recommended-hint--%1$s">%2$s</span>',
                esc_attr($status),
                esc_html(
                    sprintf(
                        /* translators: %s: recommended PHP setting value */
                        __('Recommended: %s', 'limit-checker'),
                        limit_check_get_recommended_hint($key)
                    )
                )
            );
        }

        $value_html .= '</div>';

        printf(
            '<tr><td>%s</td><td>%s</td><td><span class="limit-checker-badge limit-checker-badge--%s">%s</span></td></tr>',
            esc_html($key),
            $value_html,
            esc_attr($status),
            esc_html($status_text)
        );
    }

    echo '</tbody></table>';

    echo '<h2>' . esc_html__('Log Output', 'limit-checker') . '</h2>';
    echo '<p class="description">' . esc_html__('Log types: TEST = plugin test, DETECT = site-wide detection, PHP/E_* = real PHP errors.', 'limit-checker') . '</p>';

    if (limit_check_has_logs()) {
        echo '<pre id="limit-checker-log" class="limit-checker-log">';
        echo esc_html($log);
        echo '</pre>';

        echo '<form method="post" style="margin:16px 0;">';
        wp_nonce_field('limit_check_clear_logs');
        echo '<button type="submit" name="limit_check_clear_logs" class="button button-primary">' . esc_html__('Clear Logs', 'limit-checker') . '</button>';
        echo '</form>';
    } else {
        echo '<p id="limit-checker-log-empty">' . esc_html__('No PHP limit issues logged yet.', 'limit-checker') . '</p>';
    }

    echo '<h2>' . esc_html__('Test PHP Limits', 'limit-checker') . '</h2>';
    echo '<p class="description">' . esc_html__('Each button triggers a test for the corresponding PHP limit. Results appear in the log above.', 'limit-checker') . '</p>';
    echo '<div id="limit-checker-tests">';

    foreach ($settings as $key => $value) {
        $label = sprintf(
            /* translators: %s: PHP setting name */
            __('Test %s', 'limit-checker'),
            ucwords(str_replace('_', ' ', $key))
        );

        printf(
            '<button type="button" class="button button-secondary limit-checker-test" data-limit="%s">%s</button>',
            esc_attr($key),
            esc_html($label)
        );
    }

    echo '</div>';
    echo '<p id="limit-checker-test-status" aria-live="polite"></p>';
    echo '</div>';
}
