<?php
/**
 * FILE: admin/pengembalian.php (UPGRADED)
 * FUNGSI: Monitoring Lengkap, Pembaruan Status Item/Transaksi Sewa (Sedang Digunakan / Dikembalikan),
 *         Harga & Durasi Sewa, serta Sinkronisasi Ketersediaan Stok Real-Time dengan Database.
 */

require_once __DIR__ . '/../config/middleware.php';
requireAdmin();

$cabang_id = getAdminCabangId();
$title = 'Pengembalian & Kelola Sewa Peralatan - Admin Panel';
$active_page = 'pengembalian';

$db = getDB();

// Handle POST Actions
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCsrfToken($_POST['csrf_token'] ?? '')) {
        setFlash('Token keamanan tidak valid!', 'error');
        redirect('admin/pengembalian.php');
    }

    // 1. Quick full return with condition & notes
    if (isset($_POST['quick_return'])) {
        $rental_id = (int) ($_POST['rental_id'] ?? 0);
        $condition = $_POST['condition_on_return'] ?? 'Good';
        $notes = trim($_POST['notes'] ?? '');
        if ($rental_id > 0) {
            if (processEquipmentReturn($rental_id, $_SESSION['user_id'], $notes ?: 'Pengembalian penuh oleh admin', $condition)) {
                setFlash('Pengembalian transaksi #RNT-' . str_pad($rental_id, 4, '0', STR_PAD_LEFT) . ' berhasil dicatat dan stok dipulihkan!');
            } else {
                setFlash('Gagal memproses pengembalian peralatan.', 'error');
            }
        }
        redirect('admin/pengembalian.php?' . http_build_query($_GET));
    }

    // 2. Update individual item status (in_use / returned / pending / cancelled)
    if (isset($_POST['update_item_status'])) {
        $detail_id = (int) ($_POST['detail_id'] ?? 0);
        $item_status = $_POST['item_status'] ?? 'returned';
        $condition = $_POST['condition_on_return'] ?? 'Good';
        $notes = trim($_POST['notes'] ?? '');

        $res = updateRentalItemStatus($detail_id, $cabang_id, $item_status, $_SESSION['user_id'], $condition, $notes);
        setFlash($res['message'], $res['success'] ? 'success' : 'error');
        redirect('admin/pengembalian.php?' . http_build_query($_GET));
    }

    // 3. Comprehensive edit of rental transaction (status, payment, duration, item qty, condition)
    if (isset($_POST['update_rental_full'])) {
        $rental_id = (int) ($_POST['rental_id'] ?? 0);
        $rental_status = $_POST['rental_status'] ?? 'rented';
        $payment_status = $_POST['payment_status'] ?? 'unpaid';
        $condition = $_POST['condition_on_return'] ?? 'Good';
        $notes = trim($_POST['notes'] ?? '');
        $durasi_jam = isset($_POST['durasi_jam']) ? (int) $_POST['durasi_jam'] : null;
        $item_qtys = isset($_POST['item_qty']) && is_array($_POST['item_qty']) ? $_POST['item_qty'] : [];

        $res = updateRentalTransactionFull($rental_id, $cabang_id, $rental_status, $payment_status, $_SESSION['user_id'], $condition, $notes, $item_qtys, $durasi_jam);
        setFlash($res['message'], $res['success'] ? 'success' : 'error');
        redirect('admin/pengembalian.php?' . http_build_query($_GET));
    }
}

$view_tab = $_GET['view'] ?? 'transaksi';
if (!in_array($view_tab, ['transaksi', 'stok', 'log'])) {
    $view_tab = 'transaksi';
}
$status_filter = $_GET['status'] ?? 'all';
$tanggal_filter = $_GET['tanggal'] ?? '';
$search_filter = trim($_GET['q'] ?? '');

// Fetch all rentals (unfiltered for global stats, and filtered for table)
$all_rentals = getRentalsByCabangDetailed($cabang_id, 'all', '', '');
$rentals = getRentalsByCabangDetailed($cabang_id, $status_filter, $tanggal_filter, $search_filter);
$branch_equipments = getEquipmentByCabang($cabang_id);
$returns_log = getEquipmentReturnsLogByCabang($cabang_id, 40);

// Global KPI stats
$total_rentals = count($all_rentals);
$active_rentals = 0;
$returned_count = 0;
$pending_count = 0;
$total_revenue = 0;
foreach ($all_rentals as $r) {
    if ($r['rental_status'] === 'rented') $active_rentals++;
    elseif ($r['rental_status'] === 'returned') $returned_count++;
    elseif ($r['rental_status'] === 'pending') $pending_count++;
    if ($r['rental_status'] !== 'cancelled') {
        $total_revenue += (int) $r['total_rental_fee'];
    }
}

$total_stock_avail = 0;
$total_stock_rented = 0;
$total_stock_damaged = 0;
foreach ($branch_equipments as $eq) {
    $total_stock_avail += (int) $eq['available_stock'];
    $total_stock_rented += (int) $eq['rented_stock'];
    $total_stock_damaged += (int) $eq['damaged_stock'];
}

function getRentalTimeStatusBadge($tanggal, $mulai, $selesai, $rentalStatus)
{
    if ($rentalStatus === 'returned') {
        return '<span class="badge badge-completed">✅ Sudah Selesai</span>';
    }
    if ($rentalStatus === 'cancelled') {
        return '<span class="badge badge-cancelled">❌ Dibatalkan</span>';
    }
    $now = time();
    $startTs = strtotime($tanggal . ' ' . $mulai);
    $endHour = (int) substr($selesai, 0, 2);
    $endTs = ($endHour === 24) ? strtotime($tanggal . ' 23:59:59') + 1 : strtotime($tanggal . ' ' . $selesai);

    if ($now < $startTs) {
        return '<span class="badge badge-info">⏳ Akan Datang</span>';
    } elseif ($now >= $startTs && $now <= $endTs) {
        return '<span class="badge badge-confirmed">🟢 Sedang Berlangsung</span>';
    } else {
        return '<span class="badge badge-pending">⚠️ Melewati Batas Waktu</span>';
    }
}

include __DIR__ . '/../includes/header.php';
?>

<style>
    .item-status-row {
        display: flex;
        justify-content: space-between;
        align-items: center;
        gap: 8px;
        padding: 6px 8px;
        margin-bottom: 6px;
        background: #F8FAFC;
        border: 1px solid #E2E8F0;
        border-radius: 8px;
    }
    .item-status-row:last-child { margin-bottom: 0; }
    .sub-tabs { display: flex; gap: 8px; flex-wrap: wrap; margin-bottom: 18px; }
    .sub-tab {
        padding: 9px 16px;
        border-radius: 10px;
        background: #fff;
        border: 1px solid #E2E8F0;
        color: #475569;
        text-decoration: none;
        font-weight: 600;
        font-size: 0.9rem;
        transition: all 0.2s;
    }
    .sub-tab.active {
        background: var(--primary, #E11D48);
        color: #fff;
        border-color: var(--primary, #E11D48);
    }
    .badge-item-inuse { background: #DBEAFE; color: #1D4ED8; padding: 3px 8px; border-radius: 999px; font-size: 0.72rem; font-weight: 700; }
    .badge-item-returned { background: #DCFCE7; color: #15803D; padding: 3px 8px; border-radius: 999px; font-size: 0.72rem; font-weight: 700; }
    .badge-item-pending { background: #FEF3C7; color: #B45309; padding: 3px 8px; border-radius: 999px; font-size: 0.72rem; font-weight: 700; }
    .badge-item-cancelled { background: #FEE2E2; color: #B91C1C; padding: 3px 8px; border-radius: 999px; font-size: 0.72rem; font-weight: 700; }
</style>

<div class="dashboard-wrapper">
    <?php include __DIR__ . '/../includes/sidebar_admin.php'; ?>

    <main class="main-content">
        <div class="top-bar" style="margin-bottom:20px; display:flex; justify-content:space-between; align-items:flex-start; flex-wrap:wrap; gap:12px;">
            <div>
                <h2><i class="bi bi-arrow-counterclockwise text-primary"></i> Kelola Sewa & Pengembalian Peralatan</h2>
                <p style="color:#64748B; font-size:0.9rem; margin-top:2px;">Kontrol lengkap status barang (Sedang Digunakan / Dikembalikan), durasi sewa, rincian harga, kondisi alat, dan ketersediaan stok real-time.</p>
            </div>
            <div style="display:flex; gap:8px; align-items:center;">
                <span class="status-chip chip-available">Stok Tersedia Cabang: <strong><?php echo $total_stock_avail; ?></strong> Unit</span>
                <span class="status-chip chip-rented">Sedang Digunakan: <strong><?php echo $total_stock_rented; ?></strong> Unit</span>
            </div>
        </div>

        <!-- Stat Widgets -->
        <div class="stats-grid-4">
            <div class="stat-widget-card">
                <div class="stat-widget-icon icon-blue"><i class="bi bi-receipt-cutoff"></i></div>
                <div class="stat-widget-info">
                    <h4>Total Transaksi Sewa</h4>
                    <div class="stat-number"><?php echo $total_rentals; ?></div>
                </div>
            </div>
            <div class="stat-widget-card">
                <div class="stat-widget-icon icon-orange"><i class="bi bi-hourglass-split"></i></div>
                <div class="stat-widget-info">
                    <h4>Sedang Digunakan</h4>
                    <div class="stat-number"><?php echo $active_rentals; ?> <small style="font-size:0.8rem; font-weight:normal; color:#64748B;">Aktif</small></div>
                </div>
            </div>
            <div class="stat-widget-card">
                <div class="stat-widget-icon icon-green"><i class="bi bi-box-arrow-in-down-left"></i></div>
                <div class="stat-widget-info">
                    <h4>Sudah Dikembalikan</h4>
                    <div class="stat-number"><?php echo $returned_count; ?></div>
                </div>
            </div>
            <div class="stat-widget-card">
                <div class="stat-widget-icon icon-purple"><i class="bi bi-wallet2"></i></div>
                <div class="stat-widget-info">
                    <h4>Total Pendapatan Sewa</h4>
                    <div class="stat-number" style="font-size:1.2rem;"><?php echo formatRupiah($total_revenue); ?></div>
                </div>
            </div>
        </div>

        <!-- View Sub-Tabs -->
        <div class="sub-tabs">
            <a href="?view=transaksi&status=<?php echo urlencode($status_filter); ?>" class="sub-tab <?php echo $view_tab === 'transaksi' ? 'active' : ''; ?>">
                🔄 Transaksi &amp; Status Item (<?php echo $total_rentals; ?>)
            </a>
            <a href="?view=stok" class="sub-tab <?php echo $view_tab === 'stok' ? 'active' : ''; ?>">
                📦 Ketersediaan Stok &amp; Harga Alat (<?php echo count($branch_equipments); ?>)
            </a>
            <a href="?view=log" class="sub-tab <?php echo $view_tab === 'log' ? 'active' : ''; ?>">
                📜 Riwayat Pengembalian (<?php echo count($returns_log); ?>)
            </a>
        </div>

        <?php if ($view_tab === 'transaksi'): ?>
            <!-- Filter Bar -->
            <div class="card" style="border-radius:14px; margin-bottom:18px; padding:16px 20px;">
                <form method="GET" action="" style="display:flex; gap:12px; flex-wrap:wrap; align-items:flex-end;">
                    <input type="hidden" name="view" value="transaksi">
                    <div style="flex:1; min-width:180px;">
                        <label style="font-size:0.82rem; font-weight:600; color:#475569; display:block; margin-bottom:4px;">Cari Pelanggan / ID Rental</label>
                        <input type="text" name="q" value="<?php echo htmlspecialchars($search_filter); ?>" placeholder="Nama, HP, Lapangan, atau ID..."
                            style="width:100%; padding:8px 12px; border:1px solid #CBD5E1; border-radius:8px;">
                    </div>
                    <div style="min-width:170px;">
                        <label style="font-size:0.82rem; font-weight:600; color:#475569; display:block; margin-bottom:4px;">Status Sewa</label>
                        <select name="status" onchange="this.form.submit()" style="width:100%; padding:8px 12px; border:1px solid #CBD5E1; border-radius:8px;">
                            <option value="all" <?php echo $status_filter === 'all' ? 'selected' : ''; ?>>Semua Status</option>
                            <option value="rented" <?php echo $status_filter === 'rented' ? 'selected' : ''; ?>>🔄 Sedang Digunakan (<?php echo $active_rentals; ?>)</option>
                            <option value="returned" <?php echo $status_filter === 'returned' ? 'selected' : ''; ?>>✅ Dikembalikan (<?php echo $returned_count; ?>)</option>
                            <option value="pending" <?php echo $status_filter === 'pending' ? 'selected' : ''; ?>>⏳ Menunggu Bayar (<?php echo $pending_count; ?>)</option>
                            <option value="cancelled" <?php echo $status_filter === 'cancelled' ? 'selected' : ''; ?>>❌ Dibatalkan</option>
                        </select>
                    </div>
                    <div style="min-width:160px;">
                        <label style="font-size:0.82rem; font-weight:600; color:#475569; display:block; margin-bottom:4px;">Tanggal Main</label>
                        <input type="date" name="tanggal" value="<?php echo htmlspecialchars($tanggal_filter); ?>" onchange="this.form.submit()"
                            style="width:100%; padding:8px 12px; border:1px solid #CBD5E1; border-radius:8px;">
                    </div>
                    <div style="display:flex; gap:8px;">
                        <button type="submit" class="btn btn-primary btn-sm">🔍 Filter</button>
                        <a href="<?php echo BASE_URL; ?>admin/pengembalian.php" class="btn btn-secondary btn-sm">Reset</a>
                    </div>
                </form>
            </div>

            <!-- Rental Transactions Table -->
            <div class="card" style="border-radius:16px; overflow:hidden;">
                <div class="card-header" style="background:#ffffff; border-bottom:1px solid #F1F5F9; padding:18px 24px; display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:10px;">
                    <h3 style="font-size:1.1rem; font-weight:700; color:#1E293B; margin:0;">Daftar Transaksi Sewa &amp; Status Per Item</h3>
                    <?php if ($active_rentals > 0): ?>
                        <span class="status-chip chip-rented"><i class="bi bi-exclamation-circle-fill"></i> <?php echo $active_rentals; ?> transaksi sedang digunakan</span>
                    <?php endif; ?>
                </div>
                <div class="card-body" style="padding:0;">
                    <div class="table-responsive">
                        <table class="custom-table">
                            <thead>
                                <tr>
                                    <th>ID Rental</th>
                                    <th>Pelanggan</th>
                                    <th>Jadwal &amp; Durasi Sewa</th>
                                    <th style="min-width:290px;">Item Peralatan &amp; Status Per Item</th>
                                    <th>Harga &amp; Bayar</th>
                                    <th>Status</th>
                                    <th style="text-align:right;">Aksi</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php if (empty($rentals)): ?>
                                    <tr>
                                        <td colspan="7" class="text-center" style="padding:50px; color:#94A3B8;">
                                            <i class="bi bi-inbox" style="font-size:3rem; display:block; margin-bottom:12px; color:#CBD5E1;"></i>
                                            <strong style="font-size:1.1rem; color:#64748B;">Belum Ada Transaksi Sewa</strong><br>
                                            <small>Coba ubah filter pencarian atau buat transaksi sewa baru.</small>
                                        </td>
                                    </tr>
                                <?php else: ?>
                                    <?php foreach ($rentals as $rent): ?>
                                        <?php $details = getRentalDetailsWithEquipment($rent['rental_id']); ?>
                                        <tr style="<?php echo $rent['rental_status'] === 'rented' ? 'background:#EFF6FF;' : ''; ?>">
                                            <td>
                                                <code style="font-size:0.85rem; color:#0F172A; font-weight:700;">#RNT-<?php echo str_pad($rent['rental_id'], 4, '0', STR_PAD_LEFT); ?></code><br>
                                                <small style="color:#64748B;">Reservasi <a href="<?php echo BASE_URL; ?>admin/reservasi.php?sort=id&dir=ASC">#<?php echo (int) $rent['booking_id']; ?></a></small><br>
                                                <small style="color:#94A3B8;"><?php echo date('d/m/y H:i', strtotime($rent['created_at'])); ?></small>
                                            </td>
                                            <td>
                                                <div style="display:flex; align-items:center; gap:10px;">
                                                    <div style="width:36px; height:36px; border-radius:50%; background:linear-gradient(135deg,#E11D48,#BE123C); display:flex; align-items:center; justify-content:center; color:white; font-size:0.8rem; font-weight:700; flex-shrink:0;">
                                                        <?php echo strtoupper(substr($rent['user_nama'], 0, 1)); ?>
                                                    </div>
                                                    <div>
                                                        <strong style="color:#0F172A; font-size:0.95rem;"><?php echo htmlspecialchars($rent['user_nama']); ?></strong><br>
                                                        <small style="color:#64748B;"><i class="bi bi-telephone-fill" style="font-size:0.7rem;"></i> <?php echo htmlspecialchars($rent['no_telepon']); ?></small>
                                                    </div>
                                                </div>
                                            </td>
                                            <td>
                                                <strong style="color:#334155; font-size:0.9rem;"><?php echo htmlspecialchars($rent['lapangan_nama']); ?></strong><br>
                                                <small style="color:#475569;">
                                                    <i class="bi bi-calendar3"></i> <?php echo formatTanggal($rent['tanggal']); ?><br>
                                                    <i class="bi bi-clock"></i> <?php echo substr($rent['waktu_mulai'], 0, 5); ?> — <?php echo substr($rent['waktu_selesai'], 0, 5); ?> WIB
                                                    (<strong><?php echo (int) $rent['durasi_jam']; ?> Jam</strong>)
                                                </small>
                                                <div style="margin-top:4px;">
                                                    <?php echo getRentalTimeStatusBadge($rent['tanggal'], $rent['waktu_mulai'], $rent['waktu_selesai'], $rent['rental_status']); ?>
                                                </div>
                                            </td>
                                            <td>
                                                <?php if (!empty($details)): ?>
                                                    <?php foreach ($details as $d): ?>
                                                        <?php
                                                        $st = $d['item_status'] ?? 'pending';
                                                        $stClass = 'badge-item-pending';
                                                        $stText = '⏳ Menunggu';
                                                        if ($st === 'in_use') { $stClass = 'badge-item-inuse'; $stText = '🔄 Sedang Digunakan'; }
                                                        elseif ($st === 'returned') { $stClass = 'badge-item-returned'; $stText = '✅ Dikembalikan'; }
                                                        elseif ($st === 'cancelled') { $stClass = 'badge-item-cancelled'; $stText = '❌ Dibatalkan'; }
                                                        ?>
                                                        <div class="item-status-row">
                                                            <div>
                                                                <div style="font-size:0.86rem; font-weight:600; color:#1E293B;">
                                                                    <?php echo htmlspecialchars($d['equipment_name']); ?>
                                                                    <span style="color:#64748B;">x<?php echo (int) $d['quantity']; ?></span>
                                                                </div>
                                                                <small style="color:#64748B;">
                                                                    <?php echo formatRupiah($d['unit_price']); ?>/sesi · Sub: <strong><?php echo formatRupiah($d['subtotal']); ?></strong>
                                                                    · Stok ready: <strong><?php echo (int) ($d['available_stock'] ?? 0); ?></strong>
                                                                </small><br>
                                                                <span class="<?php echo $stClass; ?>"><?php echo $stText; ?></span>
                                                                <?php if ($st === 'returned' && !empty($d['condition_on_return'])): ?>
                                                                    <small style="color:#64748B;">(Kondisi: <?php echo htmlspecialchars($d['condition_on_return']); ?>)</small>
                                                                <?php endif; ?>
                                                            </div>
                                                            <?php if (!empty($d['detail_id']) && isset($d['equipment_id'])): ?>
                                                                <button type="button" class="btn btn-sm btn-secondary"
                                                                    style="padding:4px 8px; font-size:0.75rem; white-space:nowrap;"
                                                                    onclick='showItemStatusModal(<?php echo htmlspecialchars(json_encode($d), ENT_QUOTES, "UTF-8"); ?>)'>
                                                                    🔄 Status
                                                                </button>
                                                            <?php endif; ?>
                                                        </div>
                                                    <?php endforeach; ?>
                                                <?php else: ?>
                                                    <small style="color:#94A3B8; font-style:italic;">Detail tidak tersedia</small>
                                                <?php endif; ?>
                                            </td>
                                            <td>
                                                <div style="font-size:0.8rem; color:#64748B;">Biaya Alat:</div>
                                                <strong style="color:#E11D48; font-size:1rem;"><?php echo formatRupiah($rent['total_rental_fee']); ?></strong><br>
                                                <small style="color:#64748B;">Total Tagihan Booking: <?php echo formatRupiah($rent['booking_total_harga']); ?></small><br>
                                                <span class="badge <?php echo getPaymentStatusBadgeClass($rent['payment_status']); ?>" style="margin-top:4px;">
                                                    <?php echo getPaymentStatusLabel($rent['payment_status']); ?>
                                                </span>
                                            </td>
                                            <td>
                                                <?php if ($rent['rental_status'] === 'rented'): ?>
                                                    <span class="status-chip chip-rented"><i class="bi bi-arrow-repeat"></i> Sedang Digunakan</span>
                                                <?php elseif ($rent['rental_status'] === 'returned'): ?>
                                                    <span class="status-chip chip-available"><i class="bi bi-check-circle-fill"></i> Dikembalikan</span>
                                                    <?php if (!empty($rent['return_date'])): ?>
                                                        <br><small style="color:#64748B;"><?php echo date('d M Y H:i', strtotime($rent['return_date'])); ?></small>
                                                    <?php endif; ?>
                                                <?php elseif ($rent['rental_status'] === 'pending'): ?>
                                                    <span class="status-chip chip-maintenance"><i class="bi bi-hourglass-split"></i> Menunggu Bayar</span>
                                                <?php else: ?>
                                                    <span class="status-chip chip-unavailable"><i class="bi bi-x-circle-fill"></i> Dibatalkan</span>
                                                <?php endif; ?>
                                            </td>
                                            <td style="text-align:right; white-space:nowrap;">
                                                <div style="display:flex; flex-direction:column; gap:6px; align-items:flex-end;">
                                                    <?php if ($rent['rental_status'] === 'rented'): ?>
                                                        <button type="button" class="btn btn-sm btn-success"
                                                            onclick='showQuickReturnModal(<?php echo (int) $rent["rental_id"]; ?>, <?php echo htmlspecialchars(json_encode($rent["user_nama"]), ENT_QUOTES, "UTF-8"); ?>)'>
                                                            <i class="bi bi-check-circle-fill"></i> Kembalikan Semua
                                                        </button>
                                                    <?php endif; ?>
                                                    <button type="button" class="btn btn-sm btn-primary"
                                                        onclick='showManageRentalModal(<?php echo htmlspecialchars(json_encode(["rental" => $rent, "details" => $details]), ENT_QUOTES, "UTF-8"); ?>)'>
                                                        ✏️ Kelola / Edit Sewa
                                                    </button>
                                                </div>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>

        <?php elseif ($view_tab === 'stok'): ?>
            <!-- Branch Equipment Stock & Pricing Overview -->
            <div class="card" style="border-radius:16px; overflow:hidden;">
                <div class="card-header" style="background:#fff; border-bottom:1px solid #F1F5F9; padding:18px 24px; display:flex; justify-content:space-between; align-items:center;">
                    <h3 style="font-size:1.1rem; font-weight:700; color:#1E293B; margin:0;">Stok &amp; Harga Sewa Peralatan Cabang (Real-Time)</h3>
                    <a href="<?php echo BASE_URL; ?>admin/inventory.php" class="btn btn-sm btn-secondary">⚙️ Kelola Inventaris</a>
                </div>
                <div class="card-body" style="padding:0;">
                    <div class="table-responsive">
                        <table class="custom-table">
                            <thead>
                                <tr>
                                    <th>ID</th>
                                    <th>Nama Peralatan</th>
                                    <th>Kategori &amp; Merek</th>
                                    <th>Harga / Sesi</th>
                                    <th>Total Stok</th>
                                    <th>Tersedia</th>
                                    <th>Sedang Digunakan</th>
                                    <th>Rusak</th>
                                    <th>Status</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($branch_equipments as $eq): ?>
                                    <tr>
                                        <td>#<?php echo (int) $eq['equipment_id']; ?></td>
                                        <td>
                                            <strong><?php echo htmlspecialchars($eq['equipment_name']); ?></strong><br>
                                            <small style="color:#64748B;">Kondisi: <?php echo htmlspecialchars($eq['equipment_condition']); ?></small>
                                        </td>
                                        <td><?php echo htmlspecialchars($eq['category']); ?> · <?php echo htmlspecialchars($eq['brand']); ?></td>
                                        <td><strong><?php echo formatRupiah($eq['rental_price_per_session']); ?></strong></td>
                                        <td><?php echo (int) $eq['stock_quantity']; ?></td>
                                        <td><span class="status-chip chip-available"><strong><?php echo (int) $eq['available_stock']; ?></strong></span></td>
                                        <td><span class="status-chip chip-rented"><strong><?php echo (int) $eq['rented_stock']; ?></strong></span></td>
                                        <td><span class="status-chip chip-unavailable"><strong><?php echo (int) $eq['damaged_stock']; ?></strong></span></td>
                                        <td><?php echo htmlspecialchars($eq['equipment_status']); ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>

        <?php else: ?>
            <!-- Equipment Returns Audit Log -->
            <div class="card" style="border-radius:16px; overflow:hidden;">
                <div class="card-header" style="background:#fff; border-bottom:1px solid #F1F5F9; padding:18px 24px;">
                    <h3 style="font-size:1.1rem; font-weight:700; color:#1E293B; margin:0;">Riwayat Log Pengembalian Peralatan</h3>
                </div>
                <div class="card-body" style="padding:0;">
                    <div class="table-responsive">
                        <table class="custom-table">
                            <thead>
                                <tr>
                                    <th>Log ID</th>
                                    <th>Waktu Kembali</th>
                                    <th>ID Rental / Booking</th>
                                    <th>Pelanggan</th>
                                    <th>Peralatan</th>
                                    <th>Qty</th>
                                    <th>Kondisi</th>
                                    <th>Diproses Oleh</th>
                                    <th>Catatan</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php if (empty($returns_log)): ?>
                                    <tr><td colspan="9" class="text-center" style="padding:40px; color:#94A3B8;">Belum ada riwayat pengembalian tercatat.</td></tr>
                                <?php else: ?>
                                    <?php foreach ($returns_log as $log): ?>
                                        <tr>
                                            <td>#RET-<?php echo (int) $log['return_id']; ?></td>
                                            <td><?php echo date('d M Y H:i', strtotime($log['return_date'])); ?></td>
                                            <td><code>#RNT-<?php echo str_pad($log['rental_id'], 4, '0', STR_PAD_LEFT); ?></code> (#<?php echo (int) $log['booking_id']; ?>)</td>
                                            <td><?php echo htmlspecialchars($log['customer_nama']); ?></td>
                                            <td><strong><?php echo htmlspecialchars($log['equipment_name']); ?></strong> <small>(<?php echo htmlspecialchars($log['brand']); ?>)</small></td>
                                            <td><strong><?php echo (int) $log['quantity_returned']; ?></strong></td>
                                            <td>
                                                <?php if ($log['condition_on_return'] === 'Good'): ?>
                                                    <span class="status-chip chip-available">Good</span>
                                                <?php elseif ($log['condition_on_return'] === 'Fair'): ?>
                                                    <span class="status-chip chip-maintenance">Fair</span>
                                                <?php else: ?>
                                                    <span class="status-chip chip-unavailable">Damaged</span>
                                                <?php endif; ?>
                                            </td>
                                            <td><?php echo htmlspecialchars($log['admin_nama'] ?? 'Sistem Otomatis'); ?></td>
                                            <td><?php echo htmlspecialchars($log['notes'] ?? '-'); ?></td>
                                        </tr>
                                    <?php endforeach; ?>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        <?php endif; ?>
    </main>
</div>

<!-- Quick Full Return Modal -->
<div id="quickReturnModal" class="modal-overlay" style="display:none;">
    <div class="modal-box">
        <h3>✅ Proses Pengembalian Semua Peralatan</h3>
        <p id="qr_info" style="color:#475569; margin-bottom:14px;"></p>
        <form method="POST">
            <?php echo csrfInput(); ?>
            <input type="hidden" name="rental_id" id="qr_rental_id">
            <div class="form-group">
                <label>Kondisi Peralatan Saat Dikembalikan</label>
                <select name="condition_on_return" required>
                    <option value="Good">✅ Baik (Good) — Langsung masuk stok Tersedia</option>
                    <option value="Fair">⚠️ Cukup Baik (Fair) — Langsung masuk stok Tersedia</option>
                    <option value="Damaged">❌ Rusak (Damaged) — Masuk stok Rusak</option>
                </select>
            </div>
            <div class="form-group">
                <label>Catatan Pengembalian</label>
                <textarea name="notes" rows="2" placeholder="Contoh: Lengkap tanpa kerusakan"></textarea>
            </div>
            <div class="modal-actions">
                <button type="button" class="btn btn-secondary" onclick="closeModal('quickReturnModal')">Batal</button>
                <button type="submit" name="quick_return" value="1" class="btn btn-success">✅ Konfirmasi Dikembalikan</button>
            </div>
        </form>
    </div>
</div>

<!-- Per-Item Status Modal -->
<div id="itemStatusModal" class="modal-overlay" style="display:none;">
    <div class="modal-box">
        <h3>🔄 Ubah Status Item Peralatan</h3>
        <p id="is_item_info" style="color:#475569; margin-bottom:14px;"></p>
        <form method="POST">
            <?php echo csrfInput(); ?>
            <input type="hidden" name="detail_id" id="is_detail_id">
            <div class="form-group">
                <label>Status Barang</label>
                <select name="item_status" id="is_status" required onchange="toggleItemCondition()">
                    <option value="in_use">🔄 Sedang Digunakan (Mengurangi stok tersedia)</option>
                    <option value="returned">✅ Dikembalikan (Memulihkan stok tersedia)</option>
                    <option value="pending">⏳ Menunggu Pembayaran</option>
                    <option value="cancelled">❌ Dibatalkan</option>
                </select>
            </div>
            <div class="form-group" id="is_cond_wrap">
                <label>Kondisi Saat Kembali</label>
                <select name="condition_on_return" id="is_condition">
                    <option value="Good">✅ Baik (Good)</option>
                    <option value="Fair">⚠️ Cukup (Fair)</option>
                    <option value="Damaged">❌ Rusak (Damaged)</option>
                </select>
            </div>
            <div class="form-group">
                <label>Catatan</label>
                <textarea name="notes" id="is_notes" rows="2" placeholder="Contoh: Dikembalikan tepat waktu"></textarea>
            </div>
            <div class="modal-actions">
                <button type="button" class="btn btn-secondary" onclick="closeModal('itemStatusModal')">Batal</button>
                <button type="submit" name="update_item_status" value="1" class="btn btn-primary">💾 Simpan Status Item</button>
            </div>
        </form>
    </div>
</div>

<!-- Comprehensive Manage/Edit Rental Modal -->
<div id="manageRentalModal" class="modal-overlay" style="display:none;">
    <div class="modal-box modal-lg">
        <h3>✏️ Kelola Detail &amp; Status Transaksi Sewa <span id="mr_title_id"></span></h3>
        <p id="mr_context" style="color:#64748B; font-size:0.9rem; margin-bottom:14px;"></p>
        <form method="POST">
            <?php echo csrfInput(); ?>
            <input type="hidden" name="rental_id" id="mr_rental_id">

            <div class="form-row">
                <div class="form-group">
                    <label>Status Sewa</label>
                    <select name="rental_status" id="mr_rental_status" required>
                        <option value="rented">🔄 Sedang Digunakan (Rented)</option>
                        <option value="returned">✅ Dikembalikan (Returned)</option>
                        <option value="pending">⏳ Menunggu Pembayaran (Pending)</option>
                        <option value="cancelled">❌ Dibatalkan (Cancelled)</option>
                    </select>
                </div>
                <div class="form-group">
                    <label>Status Pembayaran</label>
                    <select name="payment_status" id="mr_payment_status" required>
                        <option value="unpaid">Belum Bayar (Unpaid)</option>
                        <option value="dp_paid">DP Dibayar (DP Paid)</option>
                        <option value="paid">Lunas (Paid)</option>
                    </select>
                </div>
            </div>

            <div class="form-row">
                <div class="form-group">
                    <label>Durasi Sewa / Main (Jam)</label>
                    <select name="durasi_jam" id="mr_durasi_jam">
                        <option value="1">1 Jam</option>
                        <option value="2">2 Jam</option>
                        <option value="3">3 Jam</option>
                        <option value="4">4 Jam</option>
                        <option value="5">5 Jam</option>
                        <option value="6">6 Jam</option>
                    </select>
                </div>
                <div class="form-group">
                    <label>Kondisi Pengembalian (Jika Dikembalikan)</label>
                    <select name="condition_on_return" id="mr_condition">
                        <option value="Good">✅ Baik (Good)</option>
                        <option value="Fair">⚠️ Cukup (Fair)</option>
                        <option value="Damaged">❌ Rusak (Damaged)</option>
                    </select>
                </div>
            </div>

            <div class="form-group">
                <label>Rincian Jumlah Item &amp; Harga Sewa</label>
                <div id="mr_items_container" style="background:#F8FAFC; border:1px solid #E2E8F0; border-radius:10px; padding:12px;"></div>
            </div>

            <div class="form-group">
                <label>Catatan Admin</label>
                <textarea name="notes" id="mr_notes" rows="2" placeholder="Catatan pengembalian atau perubahan durasi/qty..."></textarea>
            </div>

            <div class="modal-actions">
                <button type="button" class="btn btn-secondary" onclick="closeModal('manageRentalModal')">Batal</button>
                <button type="submit" name="update_rental_full" value="1" class="btn btn-primary">💾 Simpan &amp; Sinkronkan Database</button>
            </div>
        </form>
    </div>
</div>

<script>
    function showQuickReturnModal(rentalId, userNama) {
        document.getElementById('qr_rental_id').value = rentalId;
        document.getElementById('qr_info').innerHTML =
            'Konfirmasi bahwa seluruh peralatan pada transaksi <strong>#RNT-' + String(rentalId).padStart(4, '0') +
            '</strong> milik <strong>' + userNama + '</strong> telah dikembalikan.';
        document.getElementById('quickReturnModal').style.display = 'flex';
    }

    function showItemStatusModal(d) {
        document.getElementById('is_detail_id').value = d.detail_id;
        document.getElementById('is_item_info').innerHTML =
            '<strong>' + d.equipment_name + '</strong> (' + d.quantity + ' unit · ' +
            'Rp ' + Number(d.unit_price).toLocaleString('id-ID') + '/sesi) · Stok tersedia saat ini: <strong>' + (d.available_stock ?? 0) + '</strong>';
        document.getElementById('is_status').value = d.item_status || 'in_use';
        document.getElementById('is_condition').value = d.condition_on_return || 'Good';
        document.getElementById('is_notes').value = d.return_notes || '';
        toggleItemCondition();
        document.getElementById('itemStatusModal').style.display = 'flex';
    }

    function toggleItemCondition() {
        const st = document.getElementById('is_status').value;
        document.getElementById('is_cond_wrap').style.display = (st === 'returned') ? 'block' : 'none';
    }

    function showManageRentalModal(payload) {
        const rent = payload.rental;
        const details = payload.details || [];
        document.getElementById('mr_rental_id').value = rent.rental_id;
        document.getElementById('mr_title_id').textContent = '#RNT-' + String(rent.rental_id).padStart(4, '0');
        document.getElementById('mr_context').textContent =
            rent.user_nama + ' · ' + rent.lapangan_nama + ' (' + rent.tanggal + ' ' + rent.waktu_mulai.substring(0,5) + '-' + rent.waktu_selesai.substring(0,5) + ')';
        document.getElementById('mr_rental_status').value = rent.rental_status;
        document.getElementById('mr_payment_status').value = rent.payment_status;
        document.getElementById('mr_durasi_jam').value = String(rent.durasi_jam);
        document.getElementById('mr_notes').value = '';

        const box = document.getElementById('mr_items_container');
        if (details.length === 0) {
            box.innerHTML = '<em style="color:#94A3B8;">Tidak ada item detail.</em>';
        } else {
            let html = '';
            details.forEach(d => {
                html += `<div style="display:flex; justify-content:space-between; align-items:center; gap:10px; padding:6px 0; border-bottom:1px dashed #E2E8F0;">
                    <div>
                        <strong>${d.equipment_name}</strong><br>
                        <small style="color:#64748B;">Rp ${Number(d.unit_price).toLocaleString('id-ID')}/unit · Stok ready: ${d.available_stock ?? '-'}</small>
                    </div>
                    <div style="display:flex; align-items:center; gap:6px;">
                        <label style="font-size:0.8rem; margin:0;">Qty:</label>
                        <input type="number" name="item_qty[${d.detail_id}]" value="${d.quantity}" min="1"
                            style="width:70px; padding:4px 8px; border:1px solid #CBD5E1; border-radius:6px; text-align:center;">
                    </div>
                </div>`;
            });
            box.innerHTML = html;
        }
        document.getElementById('manageRentalModal').style.display = 'flex';
    }

    function closeModal(id) { document.getElementById(id).style.display = 'none'; }
</script>

<?php include __DIR__ . '/../includes/footer.php'; ?>
