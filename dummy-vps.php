<?php

/**
 * Dummy VPS Monitoring Agent untuk testing lokal Ardata Monitor.
 *
 * Cara menjalankan:
 *   VPS Dummy 1 (Penuh): php -S 127.0.0.1:9001 dummy-vps.php
 *   VPS Dummy 2 (Aman) : php -S 127.0.0.1:9002 dummy-vps.php
 *
 * Endpoint tersedia:
 *   http://127.0.0.1:9001/penuh           -> Disk 96% (sisa 2 GB dari 50 GB) -> status merah (penuh)
 *   http://127.0.0.1:9001/warning         -> Disk 82% -> status kuning (warning)
 *   http://127.0.0.1:9001/aman            -> Disk 35% -> status hijau (aman)
 *   http://127.0.0.1:9001/metrics-healthy -> VPS Dummy 2 (RAM 16 GB, Disk 100 GB, status aman)
 *   http://127.0.0.1:9002/                -> Default VPS Dummy 2 (RAM 16 GB, Disk 100 GB, status aman)
 *   http://127.0.0.1:9001/random          -> Nilai acak tiap dicek
 *   http://127.0.0.1:9001/error           -> Simulasi HTTP 500 (agent error)
 *
 * Bisa juga override manual lewat query string, contoh:
 *   http://127.0.0.1:9001/penuh?disk=98&ram=91&cpu=85
 */

header('Content-Type: application/json; charset=utf-8');

$expectedToken = getenv('DUMMY_VPS_TOKEN');
if ($expectedToken !== false && $expectedToken !== '') {
    $authHeader = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
    if (! hash_equals('Bearer '.$expectedToken, trim($authHeader))) {
        http_response_code(401);
        echo json_encode(['ok' => false, 'message' => 'Unauthorized: invalid Bearer token'], JSON_PRETTY_PRINT);
        exit;
    }
}

$path = trim(parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH), '/');

if ($path === 'error') {
    http_response_code(500);
    echo json_encode([
        'ok' => false,
        'message' => 'Simulated VPS agent failure',
    ], JSON_PRETTY_PRINT);
    exit;
}

$presets = [
    'penuh' => [
        'cpu_usage' => 78.4,
        'ram_usage' => 84.2,
        'ram_total_gb' => 8,
        'ram_used_gb' => 6.74,
        'ram_free_gb' => 1.26,
        'disk_usage' => 96.0, // 48 GB terpakai dari 50 GB (sisa 2 GB)
        'disk_total_gb' => 50,
        'disk_used_gb' => 48,
        'disk_free_gb' => 2,
        'uptime' => '14 hari 6 jam',
    ],
    'warning' => [
        'cpu_usage' => 64.5,
        'ram_usage' => 74.0,
        'ram_total_gb' => 8,
        'ram_used_gb' => 5.92,
        'ram_free_gb' => 2.08,
        'disk_usage' => 82.0, // 41 GB terpakai dari 50 GB (sisa 9 GB)
        'disk_total_gb' => 50,
        'disk_used_gb' => 41,
        'disk_free_gb' => 9,
        'uptime' => '14 hari 6 jam',
    ],
    'aman' => [
        'cpu_usage' => 22.5,
        'ram_usage' => 41.0,
        'ram_total_gb' => 8,
        'ram_used_gb' => 3.28,
        'ram_free_gb' => 4.72,
        'disk_usage' => 35.0, // 17.5 GB terpakai dari 50 GB (sisa 32.5 GB)
        'disk_total_gb' => 50,
        'disk_used_gb' => 17.5,
        'disk_free_gb' => 32.5,
        'uptime' => '14 hari 6 jam',
    ],
    'metrics-healthy' => [
        'cpu_usage' => 24.5,
        'ram_usage' => 35.0,
        'ram_total_gb' => 16,
        'ram_used_gb' => 5.6,
        'ram_free_gb' => 10.4,
        'disk_usage' => 28.0, // 28 GB terpakai dari 100 GB (sisa 72 GB)
        'disk_total_gb' => 100,
        'disk_used_gb' => 28,
        'disk_free_gb' => 72,
        'uptime' => '32 hari 14 jam',
    ],
];

$isHealthyPort = (string) ($_SERVER['SERVER_PORT'] ?? '') === '9002';

if ($path === 'random') {
    $ram = round(mt_rand(250, 950) / 10, 1);
    $ramTotalGb = 8;
    $ramUsedGb = round($ramTotalGb * ($ram / 100), 2);

    $disk = round(mt_rand(300, 990) / 10, 1);
    $totalGb = 50;
    $usedGb = round($totalGb * ($disk / 100), 1);

    $metrics = [
        'cpu_usage' => round(mt_rand(150, 950) / 10, 1),
        'ram_usage' => $ram,
        'ram_total_gb' => $ramTotalGb,
        'ram_used_gb' => $ramUsedGb,
        'ram_free_gb' => round($ramTotalGb - $ramUsedGb, 2),
        'disk_usage' => $disk,
        'disk_total_gb' => $totalGb,
        'disk_used_gb' => $usedGb,
        'disk_free_gb' => round($totalGb - $usedGb, 1),
        'uptime' => '14 hari 6 jam',
    ];
} else {
    $defaultKey = $isHealthyPort ? 'metrics-healthy' : 'penuh';
    $metrics = $presets[$path] ?? $presets[$defaultKey];
}

// Override opsional via query string (?cpu=..&ram=..&disk=..)
if (isset($_GET['cpu']) && is_numeric($_GET['cpu'])) {
    $metrics['cpu_usage'] = (float) $_GET['cpu'];
}
if (isset($_GET['ram']) && is_numeric($_GET['ram'])) {
    $ram = max(0, min(100, (float) $_GET['ram']));
    $metrics['ram_usage'] = $ram;
    $metrics['ram_used_gb'] = round($metrics['ram_total_gb'] * ($ram / 100), 2);
    $metrics['ram_free_gb'] = round($metrics['ram_total_gb'] - $metrics['ram_used_gb'], 2);
}
if (isset($_GET['disk']) && is_numeric($_GET['disk'])) {
    $disk = max(0, min(100, (float) $_GET['disk']));
    $metrics['disk_usage'] = $disk;
    $metrics['disk_used_gb'] = round($metrics['disk_total_gb'] * ($disk / 100), 1);
    $metrics['disk_free_gb'] = round($metrics['disk_total_gb'] - $metrics['disk_used_gb'], 1);
}

$scenario = match (true) {
    $path === 'metrics-healthy' || ($path === '' && $isHealthyPort) => 'aman',
    $path !== '' => $path,
    default => 'penuh',
};

echo json_encode([
    'ok' => true,
    'scenario' => $scenario,
    'data' => $metrics,
    'timestamp' => date(DATE_ATOM),
], JSON_PRETTY_PRINT);
