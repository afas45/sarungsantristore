<?php
/**
 * Kasir Ibtidaiyah - Profil Pengguna
 */
require_once __DIR__ . '/../../config/app.php';
requireLogin();

$db = Database::conn();
$storeName = getSetting('store_name', APP_NAME);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $fullName = sanitize($_POST['full_name']);
    $phone = formatPhoneNumber(sanitize($_POST['phone']));
    $email = sanitize($_POST['email']);
    $address = sanitize($_POST['address'] ?? '');
    $password = $_POST['password'];
    
    try {
        if (isCustomer()) {
            if ($password) {
                $stmt = $db->prepare("UPDATE customers SET name = ?, phone = ?, email = ?, address = ?, password = ? WHERE id = ?");
                $stmt->execute([$fullName, $phone, $email, $address, hashPassword($password), $_SESSION['customer_id']]);
            } else {
                $stmt = $db->prepare("UPDATE customers SET name = ?, phone = ?, email = ?, address = ? WHERE id = ?");
                $stmt->execute([$fullName, $phone, $email, $address, $_SESSION['customer_id']]);
            }
        } else {
            if ($password) {
                $stmt = $db->prepare("UPDATE users SET full_name = ?, phone = ?, email = ?, password_hash = ? WHERE id = ?");
                $stmt->execute([$fullName, $phone, $email, hashPassword($password), $_SESSION['user_id']]);
            } else {
                $stmt = $db->prepare("UPDATE users SET full_name = ?, phone = ?, email = ? WHERE id = ?");
                $stmt->execute([$fullName, $phone, $email, $_SESSION['user_id']]);
            }
        }
        
        $_SESSION['full_name'] = $fullName;
        
        flashMessage('success', 'Profil berhasil diperbarui!');
    } catch (Exception $e) {
        flashMessage('error', 'Terjadi kesalahan: ' . $e->getMessage());
    }
    
    redirect(BASE_URL . '/shop/account/profile.php');
}

if (isCustomer()) {
    $stmt = $db->prepare("SELECT * FROM customers WHERE id = ?");
    $stmt->execute([$_SESSION['customer_id'] ?? 0]);
    $user = $stmt->fetch();
    if ($user) {
        $user['username'] = $user['email'] ?: $user['phone'];
        $user['full_name'] = $user['name'];
    }
} else {
    $stmt = $db->prepare("SELECT * FROM users WHERE id = ?");
    $stmt->execute([$_SESSION['user_id'] ?? 0]);
    $user = $stmt->fetch();
}

if (!$user) {
    // If user not found in DB, force logout
    logout();
    redirect(BASE_URL . '/login.php');
}

$customerMember = null;
$nextTier = null;
if (isCustomer()) {
    $customerMember = getCustomerMembership($_SESSION['customer_id'] ?? 0);
    if ($customerMember) {
        $curSpending = (float)$customerMember['total_spending'];
        $curTx = (int)($customerMember['total_transactions'] ?? 0);

        // Cari tier berikutnya yang belum dicapai
        $tiers = $db->query("SELECT * FROM membership_tiers WHERE is_active = 1 ORDER BY min_spending ASC, min_transactions ASC")->fetchAll(PDO::FETCH_ASSOC);
        foreach ($tiers as $t) {
            $basis = $t['upgrade_basis'] ?? 'spending';
            $tSpend = (float)$t['min_spending'];
            $tTx = (int)($t['min_transactions'] ?? 0);

            $met = false;
            if ($basis === 'spending') $met = ($curSpending >= $tSpend);
            elseif ($basis === 'transactions') $met = ($curTx >= $tTx);
            elseif ($basis === 'both') $met = ($curSpending >= $tSpend && $curTx >= $tTx);
            elseif ($basis === 'either') $met = ($curSpending >= $tSpend || $curTx >= $tTx);

            if (!$met) {
                $nextTier = $t;
                break;
            }
        }
    }
}

$cartCount = isset($_SESSION['shop_cart']) ? array_sum(array_column($_SESSION['shop_cart'], 'qty')) : 0;
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Profil Saya - <?= $storeName ?></title>
    <link rel="icon" type="image/png" href="<?= ASSETS_URL ?>/img/logo_header.png">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="<?= ASSETS_URL ?>/css/main.css?v=<?= APP_VERSION ?>">
    <link rel="stylesheet" href="<?= ASSETS_URL ?>/css/ecommerce.css?v=<?= APP_VERSION ?>">
</head>
<body>
    <div class="shop-layout">
        <?php
        $showSearch = false;
        $searchVal  = '';
        $cartCount  = array_sum(array_column($_SESSION['shop_cart'] ?? [], 'qty'));
        include INCLUDES_PATH . '/shop_navbar.php';
        ?>
        
        <div class="shop-content">
            <?= renderFlashMessage() ?>
            <h1 style="font-size: 1.5rem; font-weight: 800; margin-bottom: 24px; display: flex; align-items: center; gap: 8px;">
                <svg width="28" height="28" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" style="color: var(--primary-600);"><path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"/><circle cx="12" cy="7" r="4"/></svg>
                Profil Saya
            </h1>

            <?php if (isCustomer()): ?>
                <div class="card mb-20" style="max-width: 600px; margin: 0 auto 20px auto; overflow: hidden; border: 1.5px solid <?= htmlspecialchars($customerMember['tier_color'] ?? '#e2e8f0') ?>;">
                    <div style="background: linear-gradient(135deg, <?= htmlspecialchars($customerMember['tier_color'] ?? '#4f46e5') ?>, #1e293b); color: #fff; padding: 20px 24px;">
                        <div style="display:flex; justify-content:space-between; align-items:flex-start;">
                            <div>
                                <span style="font-size: 0.75rem; text-transform: uppercase; letter-spacing: 0.1em; opacity: 0.85; font-weight: 600;">Status Keanggotaan</span>
                                <h3 style="font-size: 1.35rem; font-weight: 800; margin: 4px 0 0 0; color: #fff;">
                                    <?= $customerMember ? 'MEMBER ' . strtoupper(htmlspecialchars($customerMember['tier_name'] ?? 'Aktif')) : 'PELANGGAN REGULER' ?>
                                </h3>
                            </div>
                            <span style="background: rgba(255,255,255,0.2); backdrop-filter: blur(4px); padding: 4px 10px; border-radius: 999px; font-size: 0.75rem; font-weight: 700; border: 1px solid rgba(255,255,255,0.3);">
                                <?= $customerMember ? '⭐ ' . htmlspecialchars($customerMember['tier_name'] ?? '') : 'Standard' ?>
                            </span>
                        </div>
                    </div>
                    <div class="card-body" style="padding: 18px 24px;">
                        <?php if ($customerMember): ?>
                            <div style="display:grid; grid-template-columns: repeat(auto-fit, minmax(130px, 1fr)); gap: 12px; margin-bottom: 16px;">
                                <div style="background: var(--gray-50); padding: 12px; border-radius: 8px;">
                                    <div style="font-size: 0.75rem; color: var(--gray-500); margin-bottom: 4px;">Benefit Diskon</div>
                                    <div style="font-size: 1.125rem; font-weight: 800; color: #16a34a;">
                                        <?= (float)$customerMember['discount_percent'] ?>%
                                    </div>
                                    <div style="font-size: 0.75rem; color: var(--gray-500); margin-top: 2px;">
                                        Min. <?= formatRupiah($customerMember['min_transaction']) ?>
                                    </div>
                                </div>
                                <div style="background: var(--gray-50); padding: 12px; border-radius: 8px;">
                                    <div style="font-size: 0.75rem; color: var(--gray-500); margin-bottom: 4px;">Total Belanja</div>
                                    <div style="font-size: 1.125rem; font-weight: 800; color: var(--gray-900);">
                                        <?= formatRupiah($customerMember['total_spending']) ?>
                                    </div>
                                    <div style="font-size: 0.75rem; color: var(--gray-500); margin-top: 2px;">
                                        Akumulasi belanja
                                    </div>
                                </div>
                                <div style="background: var(--gray-50); padding: 12px; border-radius: 8px;">
                                    <div style="font-size: 0.75rem; color: var(--gray-500); margin-bottom: 4px;">Frekuensi Belanja</div>
                                    <div style="font-size: 1.125rem; font-weight: 800; color: #4f46e5;">
                                        <?= (int)($customerMember['total_transactions'] ?? 0) ?>x
                                    </div>
                                    <div style="font-size: 0.75rem; color: var(--gray-500); margin-top: 2px;">
                                        Transaksi sukses
                                    </div>
                                </div>
                            </div>

                            <?php if ($nextTier): ?>
                                <?php 
                                $basis = $nextTier['upgrade_basis'] ?? 'spending';
                                $needSpend = max(0, (float)$nextTier['min_spending'] - (float)$customerMember['total_spending']);
                                $needTx = max(0, (int)$nextTier['min_transactions'] - (int)($customerMember['total_transactions'] ?? 0));

                                if ($basis === 'transactions') {
                                    $progress = $nextTier['min_transactions'] > 0 ? min(100, round(((int)$customerMember['total_transactions'] / (int)$nextTier['min_transactions']) * 100)) : 100;
                                    $note = "Transaksi <strong>" . $needTx . "x lagi</strong> untuk otomatis naik ke tier " . htmlspecialchars($nextTier['name']) . ".";
                                } elseif ($basis === 'both') {
                                    $progSpend = (float)$nextTier['min_spending'] > 0 ? ((float)$customerMember['total_spending'] / (float)$nextTier['min_spending']) : 1;
                                    $progTx = (int)$nextTier['min_transactions'] > 0 ? ((int)$customerMember['total_transactions'] / (int)$nextTier['min_transactions']) : 1;
                                    $progress = min(100, round(min($progSpend, $progTx) * 100));
                                    $note = "Belanja <strong>" . formatRupiah($needSpend) . "</strong> DAN <strong>" . $needTx . "x transaksi lagi</strong> untuk naik ke tier " . htmlspecialchars($nextTier['name']) . ".";
                                } elseif ($basis === 'either') {
                                    $progSpend = (float)$nextTier['min_spending'] > 0 ? ((float)$customerMember['total_spending'] / (float)$nextTier['min_spending']) : 0;
                                    $progTx = (int)$nextTier['min_transactions'] > 0 ? ((int)$customerMember['total_transactions'] / (int)$nextTier['min_transactions']) : 0;
                                    $progress = min(100, round(max($progSpend, $progTx) * 100));
                                    $note = "Belanja <strong>" . formatRupiah($needSpend) . "</strong> ATAU <strong>" . $needTx . "x transaksi lagi</strong> untuk naik ke tier " . htmlspecialchars($nextTier['name']) . ".";
                                } else {
                                    // spending
                                    $progress = (float)$nextTier['min_spending'] > 0 ? min(100, round(((float)$customerMember['total_spending'] / (float)$nextTier['min_spending']) * 100)) : 100;
                                    $note = "Belanja <strong>" . formatRupiah($needSpend) . "</strong> lagi untuk otomatis naik ke tier " . htmlspecialchars($nextTier['name']) . ".";
                                }
                                ?>
                                <div style="border-top: 1px dashed var(--border-color); padding-top: 14px;">
                                    <div style="display:flex; justify-content:space-between; font-size: 0.8125rem; margin-bottom: 6px;">
                                        <span style="color: var(--gray-600);">Menuju Tier <strong><?= htmlspecialchars($nextTier['name']) ?></strong> (Diskon <?= (float)$nextTier['discount_percent'] ?>%)</span>
                                        <span style="font-weight: 700; color: var(--primary-700);"><?= $progress ?>%</span>
                                    </div>
                                    <div style="background: var(--gray-200); height: 8px; border-radius: 4px; overflow: hidden; margin-bottom: 6px;">
                                        <div style="background: <?= htmlspecialchars($nextTier['color'] ?? 'var(--primary-600)') ?>; height: 100%; width: <?= $progress ?>%; border-radius: 4px; transition: width 0.3s;"></div>
                                    </div>
                                    <div style="font-size: 0.75rem; color: var(--gray-500);">
                                        <?= $note ?>
                                    </div>
                                </div>
                            <?php else: ?>
                                <div style="border-top: 1px dashed var(--border-color); padding-top: 12px; font-size: 0.8125rem; color: #16a34a; font-weight: 600;">
                                    🏆 Selamat! Anda telah mencapai tier tertinggi (<?= htmlspecialchars($customerMember['tier_name'] ?? '') ?>).
                                </div>
                            <?php endif; ?>

                        <?php else: ?>
                            <div style="font-size: 0.875rem; color: var(--gray-600); line-height: 1.5;">
                                Kumpulkan transaksi belanja Anda untuk meraih status <strong>Member</strong> dan nikmati diskon otomatis serta promo voucher spesial pada setiap transaksi!
                            </div>
                        <?php endif; ?>
                    </div>
                </div>
            <?php endif; ?>
            
            <div class="card" style="max-width: 600px; margin: 0 auto;">
                <div class="card-body">
                    <form method="POST">
                        <div class="form-group">
                            <label class="form-label">Username</label>
                            <input type="text" class="form-control" value="<?= htmlspecialchars($user['username'] ?? '') ?>" disabled>
                            <div class="text-xs text-muted mt-4">Username tidak dapat diubah.</div>
                        </div>
                        <div class="form-group">
                            <label class="form-label">Nama Lengkap</label>
                            <input type="text" name="full_name" class="form-control" value="<?= htmlspecialchars($user['full_name'] ?? '') ?>" required>
                        </div>
                        <div class="form-group">
                            <label class="form-label">No. Telepon / WhatsApp</label>
                            <input type="text" name="phone" class="form-control" value="<?= htmlspecialchars($user['phone'] ?? '') ?>">
                        </div>
                        <div class="form-group">
                            <label class="form-label">Email</label>
                            <input type="email" name="email" class="form-control" value="<?= htmlspecialchars($user['email'] ?? '') ?>">
                        </div>
                        <?php if (isCustomer()): ?>
                        <div class="form-group">
                            <label class="form-label">Alamat Lengkap</label>
                            <textarea name="address" class="form-control" rows="3"><?= htmlspecialchars($user['address'] ?? '') ?></textarea>
                            <div class="text-xs text-muted mt-2">Alamat ini akan menjadi alamat utama Anda saat berbelanja.</div>
                        </div>
                        <?php endif; ?>
                        <div class="form-group">
                            <label class="form-label">Password Baru</label>
                            <input type="password" name="password" class="form-control" placeholder="Kosongkan jika tidak ingin mengubah">
                        </div>
                        <button type="submit" class="btn btn-primary" style="width: 100%;">Simpan Perubahan</button>
                    </form>
                </div>
            </div>
        </div>
        
        <footer class="shop-footer">
            <div class="shop-footer-bottom">&copy; <?= date('Y') ?> <?= $storeName ?></div>
        </footer>
    </div>
</body>
</html>
