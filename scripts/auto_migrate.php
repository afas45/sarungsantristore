<?php
/**
 * Sarung Santri Store - Safe Additive Auto-Migration (CLI Only)
 *
 * Dijalankan otomatis oleh .cpanel.yml saat `git push` ke cPanel.
 * Prinsip keamanan:
 *  - HANYA boleh dijalankan lewat CLI (bukan browser/HTTP).
 *  - HANYA menambah tabel & kolom yang belum ada (CREATE TABLE IF NOT EXISTS / ADD COLUMN).
 *  - TIDAK PERNAH menjalankan DROP TABLE, DROP COLUMN, TRUNCATE, DELETE, atau MODIFY COLUMN.
 *  - Menjalankan seed master gudang & backfill aman jika tabel baru dibuat.
 *
 * Penggunaan:
 *   php scripts/auto_migrate.php [/path/ke/config/database.php]
 */

if (php_sapi_name() !== 'cli') {
    http_response_code(403);
    exit("Forbidden: CLI only.\n");
}

date_default_timezone_set('Asia/Jakarta');

$rootDir = dirname(__DIR__);
$dbConfigPath = $argv[1] ?? ($rootDir . '/config/database.php');
$snapshotPath = $argv[2] ?? ($rootDir . '/config/schema_snapshot.json');

echo "=== [auto_migrate] " . date('Y-m-d H:i:s') . " ===\n";

if (!file_exists($dbConfigPath)) {
    echo "[SKIP] File database config tidak ditemukan: {$dbConfigPath}\n";
    exit(0);
}
if (!file_exists($snapshotPath)) {
    echo "[SKIP] File snapshot skema tidak ditemukan: {$snapshotPath}\n";
    exit(0);
}

$snapshot = json_decode((string)file_get_contents($snapshotPath), true);
if (!is_array($snapshot) || empty($snapshot['tables'])) {
    echo "[SKIP] Snapshot skema kosong atau tidak valid.\n";
    exit(0);
}

require_once $dbConfigPath;
$warehouseHelper = $rootDir . '/includes/warehouse.php';
if (file_exists($warehouseHelper)) {
    require_once $warehouseHelper;
}

try {
    $db = Database::conn();
    $dbName = (string)$db->query('SELECT DATABASE()')->fetchColumn();
    echo "[INFO] Terhubung ke database: {$dbName}\n";
} catch (Throwable $e) {
    echo "[WARN] Gagal koneksi ke database: " . $e->getMessage() . "\n";
    exit(0);
}

// Ambil daftar tabel & kolom yang ada saat ini
$existingTables = [];
foreach ($db->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN) as $t) {
    $cols = [];
    foreach ($db->query("SHOW COLUMNS FROM `{$t}`")->fetchAll(PDO::FETCH_ASSOC) as $c) {
        $cols[$c['Field']] = true;
    }
    $existingTables[$t] = $cols;
}

$createdTables = 0;
$addedColumns  = 0;
$errors        = 0;

foreach ($snapshot['tables'] as $tName => $tMeta) {
    // 1. Buat tabel baru jika belum ada
    if (!isset($existingTables[$tName])) {
        $sqlCreate = (string)($tMeta['create_sql'] ?? '');
        if ($sqlCreate === '') continue;
        // Pastikan selalu menggunakan IF NOT EXISTS
        if (stripos($sqlCreate, 'IF NOT EXISTS') === false) {
            $sqlCreate = preg_replace('/^CREATE TABLE /i', 'CREATE TABLE IF NOT EXISTS ', $sqlCreate);
        }
        try {
            $db->exec($sqlCreate);
            $createdTables++;
            echo "[ADD TABLE] {$tName}\n";
            // Refresh daftar kolom agar tidak memproses ADD COLUMN untuk tabel yang baru saja dibuat
            $newCols = [];
            foreach ($db->query("SHOW COLUMNS FROM `{$tName}`")->fetchAll(PDO::FETCH_ASSOC) as $c) {
                $newCols[$c['Field']] = true;
            }
            $existingTables[$tName] = $newCols;
        } catch (Throwable $e) {
            $errors++;
            echo "[ERR TABLE] {$tName}: " . $e->getMessage() . "\n";
        }
        continue;
    }

    // 2. Tambahkan kolom yang belum ada (non-generated saja)
    $prevCol = null;
    foreach (($tMeta['columns'] ?? []) as $cName => $cMeta) {
        if (!isset($existingTables[$tName][$cName]) && empty($cMeta['Generated'])) {
            $def = (string)($cMeta['Definition'] ?? '');
            if ($def === '') continue;
            $afterClause = ($prevCol && isset($existingTables[$tName][$prevCol])) ? " AFTER `{$prevCol}`" : '';
            try {
                $db->exec("ALTER TABLE `{$tName}` ADD COLUMN {$def}{$afterClause}");
                $existingTables[$tName][$cName] = true;
                $addedColumns++;
                echo "[ADD COL]   {$tName}.{$cName}\n";
            } catch (Throwable $e) {
                $errors++;
                echo "[ERR COL]   {$tName}.{$cName}: " . $e->getMessage() . "\n";
            }
        }
        $prevCol = $cName;
    }
}

// 3. Jalankan seed master gudang & backfill aman (tidak menimpa data yang sudah ada)
if (function_exists('ensureWarehouseSchema')) {
    try {
        ensureWarehouseSchema($db);
        echo "[SEED]      ensureWarehouseSchema() selesai.\n";
    } catch (Throwable $e) {
        $errors++;
        echo "[WARN SEED] " . $e->getMessage() . "\n";
    }
}

echo "=== [DONE] Tabel baru: {$createdTables}, Kolom baru: {$addedColumns}, Error: {$errors} ===\n";
exit(0);
