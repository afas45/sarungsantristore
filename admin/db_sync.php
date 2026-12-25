<?php
/**
 * Sarung Santri Store - Sinkronisasi Skema Database (Local -> cPanel)
 *
 * KHUSUS PEMILIK (Owner).
 * Membandingkan skema DB aktif saat ini dengan config/schema_snapshot.json:
 *  - Menambah tabel & kolom yang belum ada (TANPA merubah/menghapus data yang sudah ada)
 *  - Tabel / kolom ekstra yang tidak ada di lokal hanya ditampilkan sebagai opsi (tidak otomatis dihapus)
 *  - Mendukung refresh snapshot jika dijalankan di komputer lokal
 */
require_once __DIR__ . '/../config/app.php';
requireLogin();
if (!isOwner()) {
    die('Akses ditolak: halaman ini khusus Pemilik (Owner).');
}

$db = Database::conn();
$pageTitle = 'Sinkronisasi Skema Database';
$breadcrumbs = [['label' => 'Pengaturan', 'url' => BASE_URL . '/admin/settings.php'], ['label' => 'Sinkronisasi DB']];

$snapshotPath = CONFIG_PATH . '/schema_snapshot.json';

function dbSyncBuildColDef(array $col): string {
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

function dbSyncInspectCurrent(PDO $db): array {
    $tables = $db->query("SHOW TABLES")->fetchAll(PDO::FETCH_COLUMN);
    sort($tables);
    $out = [];
    foreach ($tables as $t) {
        $ct = $db->query("SHOW CREATE TABLE `$t`")->fetch(PDO::FETCH_ASSOC)['Create Table'];
        $ct = preg_replace('/^CREATE TABLE /', 'CREATE TABLE IF NOT EXISTS ', $ct);
        $ct = preg_replace('/\s+AUTO_INCREMENT=\d+/', '', $ct);
        $cols = [];
        foreach ($db->query("SHOW FULL COLUMNS FROM `$t`")->fetchAll(PDO::FETCH_ASSOC) as $c) {
            $cols[$c['Field']] = [
                'Field'      => $c['Field'],
                'Type'       => $c['Type'],
                'Null'       => $c['Null'],
                'Key'        => $c['Key'],
                'Default'    => $c['Default'],
                'Extra'      => $c['Extra'],
                'Comment'    => $c['Comment'] ?? '',
                'Generated'  => (stripos((string)$c['Extra'], 'GENERATED') !== false),
                'Definition' => dbSyncBuildColDef($c),
            ];
        }
        $out[$t] = ['create_sql' => $ct, 'columns' => $cols];
    }
    return $out;
}

function dbSyncComputeDiff(array $targetTables, array $currentTables): array {
    $diff = [
        'missing_tables'  => [], // in snapshot, missing in current DB
        'missing_columns' => [], // in snapshot, missing in current DB
        'changed_columns' => [], // type/null mismatch
        'extra_tables'    => [], // in current DB, NOT in snapshot
        'extra_columns'   => [], // in current DB, NOT in snapshot
    ];

    foreach ($targetTables as $tName => $tMeta) {
        if (!isset($currentTables[$tName])) {
            $diff['missing_tables'][$tName] = $tMeta['create_sql'];
            continue;
        }
        $curCols = $currentTables[$tName]['columns'];
        $prevCol = null;
        foreach ($tMeta['columns'] as $cName => $cMeta) {
            if (!isset($curCols[$cName])) {
                $diff['missing_columns'][] = [
                    'table'      => $tName,
                    'column'     => $cName,
                    'definition' => $cMeta['Definition'],
                    'after'      => $prevCol,
                    'generated'  => !empty($cMeta['Generated']),
                ];
            } else {
                $curType = strtolower(preg_replace('/\s+/', ' ', trim($curCols[$cName]['Type'])));
                $tgtType = strtolower(preg_replace('/\s+/', ' ', trim($cMeta['Type'])));
                if ($curType !== $tgtType || $curCols[$cName]['Null'] !== $cMeta['Null']) {
                    $diff['changed_columns'][] = [
                        'table'       => $tName,
                        'column'      => $cName,
                        'current'     => $curCols[$cName]['Type'] . ' (' . $curCols[$cName]['Null'] . ')',
                        'target'      => $cMeta['Type'] . ' (' . $cMeta['Null'] . ')',
                        'definition'  => $cMeta['Definition'],
                        'generated'   => !empty($cMeta['Generated']),
                    ];
                }
            }
            $prevCol = $cName;
        }
        foreach ($curCols as $cName => $cMeta) {
            if (!isset($tMeta['columns'][$cName])) {
                $diff['extra_columns'][] = ['table' => $tName, 'column' => $cName, 'type' => $cMeta['Type']];
            }
        }
    }

    foreach ($currentTables as $tName => $tMeta) {
        if (!isset($targetTables[$tName])) {
            $cnt = (int)$db->query("SELECT COUNT(*) FROM `$tName`")->fetchColumn();
            $diff['extra_tables'][] = ['table' => $tName, 'rows' => $cnt];
        }
    }
    return $diff;
}

// =============================================
// HANDLE POST ACTIONS
// =============================================
$logs = [];
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';

    if ($action === 'refresh_snapshot') {
        $fresh = [
            'generated_at' => date('Y-m-d H:i:s'),
            'source_db'    => (string)$db->query('SELECT DATABASE()')->fetchColumn(),
            'table_count'  => 0,
            'tables'       => dbSyncInspectCurrent($db),
        ];
        $fresh['table_count'] = count($fresh['tables']);
        file_put_contents($snapshotPath, json_encode($fresh, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
        flashMessage('success', "Snapshot skema berhasil diperbarui ({$fresh['table_count']} tabel) ke config/schema_snapshot.json.");
        redirect(BASE_URL . '/admin/db_sync.php');
    }

    if ($action === 'apply_sync' && file_exists($snapshotPath)) {
        $snap = json_decode((string)file_get_contents($snapshotPath), true);
        $targetTables  = $snap['tables'] ?? [];
        $currentTables = dbSyncInspectCurrent($db);

        // Compute diff safely (passing row count inline where needed)
        $missingTables = [];
        $missingCols   = [];
        foreach ($targetTables as $tName => $tMeta) {
            if (!isset($currentTables[$tName])) {
                $missingTables[$tName] = $tMeta['create_sql'];
                continue;
            }
            $prevCol = null;
            foreach ($tMeta['columns'] as $cName => $cMeta) {
                if (!isset($currentTables[$tName]['columns'][$cName]) && empty($cMeta['Generated'])) {
                    $missingCols[] = ['table' => $tName, 'column' => $cName, 'definition' => $cMeta['Definition'], 'after' => $prevCol];
                }
                $prevCol = $cName;
            }
        }

        // 1. Add missing tables (SAFE)
        foreach ($missingTables as $tName => $sqlCreate) {
            try {
                $db->exec($sqlCreate);
                $logs[] = "OK: Tabel baru `$tName` berhasil dibuat.";
            } catch (PDOException $e) {
                $logs[] = "ERR: Gagal buat tabel `$tName`: " . $e->getMessage();
            }
        }

        // 2. Add missing columns (SAFE - does not touch existing values)
        foreach ($missingCols as $mc) {
            try {
                $afterClause = $mc['after'] ? " AFTER `{$mc['after']}`" : '';
                $db->exec("ALTER TABLE `{$mc['table']}` ADD COLUMN {$mc['definition']}{$afterClause}");
                $logs[] = "OK: Kolom `{$mc['table']}.{$mc['column']}` ditambahkan.";
            } catch (PDOException $e) {
                $logs[] = "ERR: Gagal tambah kolom `{$mc['table']}.{$mc['column']}`: " . $e->getMessage();
            }
        }

        // 3. Optional: Modify changed columns (only if explicitly checked)
        foreach ((array)($_POST['modify_cols'] ?? []) as $encoded) {
            [$tName, $cName] = explode('||', $encoded, 2);
            if (isset($targetTables[$tName]['columns'][$cName]) && empty($targetTables[$tName]['columns'][$cName]['Generated'])) {
                $def = $targetTables[$tName]['columns'][$cName]['Definition'];
                try {
                    $db->exec("ALTER TABLE `$tName` MODIFY COLUMN $def");
                    $logs[] = "OK: Kolom `$tName.$cName` disesuaikan tipenya.";
                } catch (PDOException $e) {
                    $logs[] = "ERR: Gagal ubah kolom `$tName.$cName`: " . $e->getMessage();
                }
            }
        }

        // 4. Optional: Drop extra columns (only if explicitly checked)
        foreach ((array)($_POST['drop_cols'] ?? []) as $encoded) {
            [$tName, $cName] = explode('||', $encoded, 2);
            if (isset($currentTables[$tName]['columns'][$cName]) && !isset($targetTables[$tName]['columns'][$cName])) {
                try {
                    $db->exec("ALTER TABLE `$tName` DROP COLUMN `$cName`");
                    $logs[] = "DROP: Kolom ekstra `$tName.$cName` dihapus.";
                } catch (PDOException $e) {
                    $logs[] = "ERR: Gagal hapus kolom `$tName.$cName`: " . $e->getMessage();
                }
            }
        }

        // 5. Optional: Drop extra tables (only if explicitly checked)
        foreach ((array)($_POST['drop_tables'] ?? []) as $tName) {
            if (isset($currentTables[$tName]) && !isset($targetTables[$tName])) {
                try {
                    $db->exec("DROP TABLE `$tName`");
                    $logs[] = "DROP: Tabel ekstra `$tName` dihapus.";
                } catch (PDOException $e) {
                    $logs[] = "ERR: Gagal hapus tabel `$tName`: " . $e->getMessage();
                }
            }
        }

        // 6. Run safe warehouse backfill & master seed
        try {
            ensureWarehouseSchema($db);
            $logs[] = "OK: Seed lokasi gudang, role Gudang, permission menu_gudang, dan backfill stok selesai.";
        } catch (Exception $e) {
            $logs[] = "WARN: Seed gudang: " . $e->getMessage();
        }

        $_SESSION['db_sync_logs'] = $logs;
        flashMessage('success', 'Proses sinkronisasi skema selesai dijalankan (' . count($logs) . ' aksi).');
        logActivity('DB Sync', 'System', 'Sinkronisasi skema database dijalankan');
        redirect(BASE_URL . '/admin/db_sync.php');
    }
}

// Compute current diff for display
$snapshot = file_exists($snapshotPath) ? json_decode((string)file_get_contents($snapshotPath), true) : null;
$currentTables = dbSyncInspectCurrent($db);
$currentDbName = (string)$db->query('SELECT DATABASE()')->fetchColumn();
$lastLogs = $_SESSION['db_sync_logs'] ?? [];
unset($_SESSION['db_sync_logs']);

$diff = [
    'missing_tables'  => [],
    'missing_columns' => [],
    'changed_columns' => [],
    'extra_tables'    => [],
    'extra_columns'   => [],
];
if ($snapshot && !empty($snapshot['tables'])) {
    $targetTables = $snapshot['tables'];
    foreach ($targetTables as $tName => $tMeta) {
        if (!isset($currentTables[$tName])) {
            $diff['missing_tables'][$tName] = $tMeta['create_sql'];
            continue;
        }
        $curCols = $currentTables[$tName]['columns'];
        $prevCol = null;
        foreach ($tMeta['columns'] as $cName => $cMeta) {
            if (!isset($curCols[$cName])) {
                $diff['missing_columns'][] = [
                    'table' => $tName, 'column' => $cName, 'definition' => $cMeta['Definition'],
                    'after' => $prevCol, 'generated' => !empty($cMeta['Generated']),
                ];
            } else {
                $curType = strtolower(preg_replace('/\s+/', ' ', trim($curCols[$cName]['Type'])));
                $tgtType = strtolower(preg_replace('/\s+/', ' ', trim($cMeta['Type'])));
                if ($curType !== $tgtType || $curCols[$cName]['Null'] !== $cMeta['Null']) {
                    $diff['changed_columns'][] = [
                        'table' => $tName, 'column' => $cName,
                        'current' => $curCols[$cName]['Type'] . ' (' . $curCols[$cName]['Null'] . ')',
                        'target'  => $cMeta['Type'] . ' (' . $cMeta['Null'] . ')',
                        'generated' => !empty($cMeta['Generated']),
                    ];
                }
            }
            $prevCol = $cName;
        }
        foreach ($curCols as $cName => $cMeta) {
            if (!isset($tMeta['columns'][$cName])) {
                $diff['extra_columns'][] = ['table' => $tName, 'column' => $cName, 'type' => $cMeta['Type']];
            }
        }
    }
    foreach ($currentTables as $tName => $tMeta) {
        if (!isset($targetTables[$tName])) {
            $cnt = (int)$db->query("SELECT COUNT(*) FROM `$tName`")->fetchColumn();
            $diff['extra_tables'][] = ['table' => $tName, 'rows' => $cnt];
        }
    }
}

$totalDiff = count($diff['missing_tables']) + count($diff['missing_columns']) + count($diff['changed_columns']) + count($diff['extra_tables']) + count($diff['extra_columns']);

include INCLUDES_PATH . '/header.php';
?>

<div class="card" style="margin-bottom:20px;">
    <div class="card-header" style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:10px;">
        <div>
            <h3 class="card-title">Sinkronisasi Skema Database (Aman untuk cPanel)</h3>
            <div class="text-xs text-muted">
                DB Aktif: <strong><?= htmlspecialchars($currentDbName) ?></strong> (<?= count($currentTables) ?> tabel)
                &nbsp;|&nbsp;
                Snapshot Lokal: <strong><?= $snapshot ? htmlspecialchars($snapshot['generated_at']) . ' (' . (int)$snapshot['table_count'] . ' tabel)' : 'Belum ada' ?></strong>
            </div>
        </div>
        <div style="display:flex; gap:8px; flex-wrap:wrap;">
            <?php if (APP_ENV === 'development'): ?>
            <form method="POST" style="display:inline;">
                <input type="hidden" name="action" value="refresh_snapshot">
                <button type="submit" class="btn btn-outline btn-sm">Perbarui Snapshot dari DB Lokal</button>
            </form>
            <?php endif; ?>
        </div>
    </div>
    <div class="card-body">
        <div style="background:#fffaf5; border:1px solid var(--primary-200); color:var(--primary-800); padding:12px 14px; border-radius:10px; font-size:0.84rem; line-height:1.55;">
            <strong>Jaminan Keamanan Data:</strong> Tool ini <strong>tidak pernah mengubah atau menghapus isi data</strong> (produk, transaksi, pelanggan, dll.) yang sudah ada di cPanel.
            Secara default hanya <strong>menambah tabel &amp; kolom yang kurang</strong> serta menjalankan backfill stok gudang yang aman.
            Penghapusan tabel/kolom ekstra atau perubahan tipe kolom hanya dijalankan jika Anda <strong>mencentangnya secara manual</strong>.
        </div>

        <?php if (!empty($lastLogs)): ?>
            <div style="margin-top:16px; background:#0f172a; color:#e2e8f0; padding:14px; border-radius:10px; font-family:monospace; font-size:0.8rem; line-height:1.6;">
                <?php foreach ($lastLogs as $lg): ?>
                    <div><?= htmlspecialchars($lg) ?></div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </div>
</div>

<?php if (!$snapshot): ?>
    <div class="card"><div class="card-body text-center text-muted" style="padding:40px;">File <code>config/schema_snapshot.json</code> tidak ditemukan.</div></div>
<?php elseif ($totalDiff === 0): ?>
    <div class="card">
        <div class="card-body text-center" style="padding:44px;">
            <div style="font-size:2.2rem; margin-bottom:8px;">✓</div>
            <h3 style="color:var(--success); margin-bottom:6px;">Skema Database Sudah Sinkron</h3>
            <p class="text-sm text-muted">Seluruh tabel dan kolom di <strong><?= htmlspecialchars($currentDbName) ?></strong> sudah sesuai dengan snapshot lokal.</p>
        </div>
    </div>
<?php else: ?>
    <form method="POST" onsubmit="return confirm('Jalankan sinkronisasi skema sekarang? Pastikan Anda sudah backup database cPanel terlebih dahulu jika mencentang opsi HAPUS/UBAH.');">
        <input type="hidden" name="action" value="apply_sync">

        <?php if (!empty($diff['missing_tables'])): ?>
        <div class="card" style="margin-bottom:16px;">
            <div class="card-header"><h4 class="card-title" style="color:#15803d;">Tabel Baru yang Akan Dibuat (<?= count($diff['missing_tables']) ?>) — Otomatis &amp; Aman</h4></div>
            <div class="card-body">
                <?php foreach (array_keys($diff['missing_tables']) as $t): ?>
                    <span class="badge badge-success" style="margin:3px; padding:5px 10px; font-size:0.8rem;">+ <?= htmlspecialchars($t) ?></span>
                <?php endforeach; ?>
            </div>
        </div>
        <?php endif; ?>

        <?php if (!empty($diff['missing_columns'])): ?>
        <div class="card" style="margin-bottom:16px;">
            <div class="card-header"><h4 class="card-title" style="color:#1d4ed8;">Kolom Baru yang Akan Ditambahkan (<?= count($diff['missing_columns']) ?>) — Otomatis &amp; Aman</h4></div>
            <div class="card-body" style="padding:0;">
                <table class="table" style="margin:0;">
                    <thead><tr><th>Tabel</th><th>Kolom</th><th>Definisi</th></tr></thead>
                    <tbody>
                        <?php foreach ($diff['missing_columns'] as $mc): ?>
                            <tr>
                                <td><code><?= htmlspecialchars($mc['table']) ?></code></td>
                                <td><strong><?= htmlspecialchars($mc['column']) ?></strong></td>
                                <td><code><?= htmlspecialchars($mc['definition']) ?></code></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
        <?php endif; ?>

        <?php if (!empty($diff['changed_columns'])): ?>
        <div class="card" style="margin-bottom:16px;">
            <div class="card-header"><h4 class="card-title" style="color:#b45309;">Perbedaan Tipe Kolom (<?= count($diff['changed_columns']) ?>) — Opsional</h4></div>
            <div class="card-body" style="padding:0;">
                <table class="table" style="margin:0;">
                    <thead><tr><th style="width:40px;">Ubah?</th><th>Tabel.Kolom</th><th>Di cPanel</th><th>Di Lokal</th></tr></thead>
                    <tbody>
                        <?php foreach ($diff['changed_columns'] as $cc): ?>
                            <tr>
                                <td><?php if (!$cc['generated']): ?><input type="checkbox" name="modify_cols[]" value="<?= htmlspecialchars($cc['table'] . '||' . $cc['column']) ?>"><?php endif; ?></td>
                                <td><code><?= htmlspecialchars($cc['table'] . '.' . $cc['column']) ?></code></td>
                                <td><?= htmlspecialchars($cc['current']) ?></td>
                                <td><strong><?= htmlspecialchars($cc['target']) ?></strong></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
        <?php endif; ?>

        <?php if (!empty($diff['extra_columns'])): ?>
        <div class="card" style="margin-bottom:16px;">
            <div class="card-header"><h4 class="card-title" style="color:#dc2626;">Kolom Ekstra di cPanel (Tidak Ada di Lokal) — Tidak Dihapus Otomatis</h4></div>
            <div class="card-body" style="padding:0;">
                <table class="table" style="margin:0;">
                    <thead><tr><th style="width:40px;">Hapus?</th><th>Tabel.Kolom</th><th>Tipe</th></tr></thead>
                    <tbody>
                        <?php foreach ($diff['extra_columns'] as $ec): ?>
                            <tr>
                                <td><input type="checkbox" name="drop_cols[]" value="<?= htmlspecialchars($ec['table'] . '||' . $ec['column']) ?>"></td>
                                <td><code><?= htmlspecialchars($ec['table'] . '.' . $ec['column']) ?></code></td>
                                <td><?= htmlspecialchars($ec['type']) ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
        <?php endif; ?>

        <?php if (!empty($diff['extra_tables'])): ?>
        <div class="card" style="margin-bottom:16px;">
            <div class="card-header"><h4 class="card-title" style="color:#dc2626;">Tabel Ekstra di cPanel (Tidak Ada di Lokal) — Tidak Dihapus Otomatis</h4></div>
            <div class="card-body" style="padding:0;">
                <table class="table" style="margin:0;">
                    <thead><tr><th style="width:40px;">Hapus?</th><th>Nama Tabel</th><th>Jumlah Baris</th></tr></thead>
                    <tbody>
                        <?php foreach ($diff['extra_tables'] as $et): ?>
                            <tr>
                                <td><input type="checkbox" name="drop_tables[]" value="<?= htmlspecialchars($et['table']) ?>"></td>
                                <td><code><?= htmlspecialchars($et['table']) ?></code></td>
                                <td><?= number_format($et['rows']) ?> baris</td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
        <?php endif; ?>

        <div style="display:flex; justify-content:flex-end; gap:10px;">
            <button type="submit" class="btn btn-primary btn-lg">Jalankan Sinkronisasi Skema</button>
        </div>
    </form>
<?php endif; ?>

<?php include INCLUDES_PATH . '/footer.php'; ?>
