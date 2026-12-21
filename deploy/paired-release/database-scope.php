<?php
declare(strict_types=1);

try {
    if ($argc !== 2 || !function_exists('posix_geteuid') || posix_geteuid() === 0) {
        throw new RuntimeException('Scope probe requires its unprivileged account.');
    }
    $ini = @parse_ini_file($argv[1], true, INI_SCANNER_RAW);
    $config = $ini['workspace'] ?? [];
    $database = $config['DB_NAME'] ?? '';
    $user = $config['DB_USER'] ?? '';
    $password = $config['DB_PASSWORD'] ?? null;
    $socket = $config['DB_SOCKET'] ?? '';
    if (!is_string($database) || !preg_match('/^[a-zA-Z][a-zA-Z0-9_]{0,63}$/D', $database)
        || !is_string($user) || $user === '' || !is_string($password) || !is_string($socket)) {
        throw new RuntimeException('Invalid workspace DB config.');
    }
    if ($socket !== '') {
        if (!str_starts_with($socket, '/') || preg_match('/[;\x00-\x1F\x7F]/', $socket)) {
            throw new RuntimeException('Invalid workspace DB socket.');
        }
        $endpoint = 'unix_socket='.$socket;
    } else {
        $host = $config['DB_HOST'] ?? '127.0.0.1';
        $port = $config['DB_PORT'] ?? '3306';
        if (!is_string($host) || !in_array($host, ['127.0.0.1', 'localhost', '::1'], true)
            || !is_string($port) || !ctype_digit($port) || (int)$port < 1 || (int)$port > 65535) {
            throw new RuntimeException('Invalid workspace DB endpoint.');
        }
        $endpoint = 'host='.$host.';port='.$port;
    }
    $db = new PDO('mysql:'.$endpoint.';dbname='.$database.';charset=utf8mb4', $user, $password, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_TIMEOUT => 4,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
    $db->exec('START TRANSACTION READ ONLY');
    try {
        [$name, $hostname] = $db->query('SELECT DATABASE(),@@hostname')->fetch(PDO::FETCH_NUM);
        $marker = $db->query("SELECT JSON_UNQUOTE(value) FROM workspace_meta WHERE `key`='marker'")->fetchColumn();
        if ($name !== $database || $marker !== 'dltk-workspace-v1') {
            throw new RuntimeException('Unexpected workspace marker.');
        }
        $enabled = $db->query("SELECT COUNT(*) FROM crone_job_schedules
            WHERE job_key='transport-document-status' AND enabled=1")->fetchColumn();
        echo json_encode([$name, $hostname, (int)$enabled], JSON_THROW_ON_ERROR);
    } finally {
        $db->rollBack();
    }
} catch (Throwable) {
    // Suppress PDO errors that could expose endpoint or credential details.
    fwrite(STDERR, "Workspace DB probe failed.\n");
    exit(1);
}
