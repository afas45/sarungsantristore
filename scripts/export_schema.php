<?php
/**
 * Sarung Santri Store - Export Local Database Schema Snapshot (CLI Only)
 *
 * Memperbarui config/schema_snapshot.json dari database lokal (hanya struktur, TANPA data).
 * Dipanggil otomatis oleh deploy.bat sebelum git push agar perubahan skema ikut ter-deploy.
 */
if (php_sapi_name() !== 'cli') {
    http_response_code(403);
    exit("Forbidden: CLI only.\n");
}

date_default_timezone_set('Asia/Jakarta');

$rootDir = dirname(__DIR__);
$dbConfigPath = $rootDir . '/config/database.php';
$snapshotPath = $rootDir . '/config/schema_snapshot.json';

if (!file_exists($dbConfigPath)) {
    fwrite(STDERR, "[ERR] File config/database.php tidak ditemukan.\n");
    exit(1);
}

require_once $dbConfigPath;

function buildExportColDef(array $col): string {
    $def = "`{$col['Field']}` {$col['Type']}";
    $def .= ($col['Null'] === 'NO') ? ' NOT NULL' : ' NULL';
    if ($col['Default'] !== null) {
        $d = $col['Default'];
        if (strtoupper($d) === 'CURRENT_TIMESTAMP' || strtoupper($d) === 'CURRENT_TIMESTAMP()') {
            $def .= ' DEFAULT CURRENT_TIMESTAMP';
        } else {
            $def .= " DEFAULT '" . str_replace("'", "''", $d) . "'";
        }
    } elseif ($col['Null'] === 'YES') {
        $def .= ' DEFAULT NULL';
    }
    if (!empty($col['Extra']) && stripos($col['Extra'], 'GENERATED') === false) {
        $def .= ' ' . $col['Extra'];
    }
    return $def;
}

try {
    $db = Database::conn();
    $dbName = (string)$db->query('SELECT DATABASE()')->fetchColumn();
} catch (Throwable $e) {
    fwrite(STDERR, "[WARN] Gagal koneksi database lokal: " . $e->getMessage() . "\n");
    exit(2);
}

$tables = $db->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);
sort($tables);

$out = [];
foreach ($tables as $t) {
    $ct = $db->query("SHOW CREATE TABLE `{$t}`")->fetch(PDO::FETCH_ASSOC)['Create Table'];
    $ct = preg_replace('/^CREATE TABLE /', 'CREATE TABLE IF NOT EXISTS ', $ct);
    $ct = preg_replace('/\s+AUTO_INCREMENT=\d+/', '', $ct);
    $cols = [];
    foreach ($db->query("SHOW FULL COLUMNS FROM `{$t}`")->fetchAll(PDO::FETCH_ASSOC) as $c) {
        $cols[$c['Field']] = [
            'Field'      => $c['Field'],
            'Type'       => $c['Type'],
            'Null'       => $c['Null'],
            'Key'        => $c['Key'],
            'Default'    => $c['Default'],
            'Extra'      => $c['Extra'],
            'Comment'    => $c['Comment'] ?? '',
            'Generated'  => (stripos((string)$c['Extra'], 'GENERATED') !== false),
            'Definition' => buildExportColDef($c),
        ];
    }
    $out[$t] = ['create_sql' => $ct, 'columns' => $cols];
}

// Bandingkan struktur tabel tanpa mengubah generated_at jika tidak ada perubahan skema
$existing = file_exists($snapshotPath) ? json_decode((string)file_get_contents($snapshotPath), true) : null;
if (is_array($existing) && isset($existing['tables']) && $existing['tables'] === $out) {
    echo "[OK] Skema database tidak berubah ({$dbName}, " . count($out) . " tabel). Snapshot tetap.\n";
    exit(0);
}

$payload = [
    'generated_at' => date('Y-m-d H:i:s'),
    'source_db'    => $dbName . ' (local)',
    'table_count'  => count($out),
    'tables'       => $out,
];

file_put_contents(
    $snapshotPath,
    json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
);
echo "[UPDATED] config/schema_snapshot.json diperbarui ({$dbName}, " . count($out) . " tabel).\n";
