<?php
/**
 * FILE: admin/pengembalian.php (POLISHED & UPGRADED)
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

// Fetch all rentals (unfiltered for global stats, and filtered for display)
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

if (!function_exists('getRentalTimeStatusBadge')) {
    function getRentalTimeStatusBadge($tanggal, $mulai, $selesai, $rentalStatus)
    {
        if ($rentalStatus === 'returned') {
            return '<span class="badge badge-completed">✅ Selesai &amp; Kembali</span>';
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
}

require_once __DIR__ . '/../includes/header.php';
?>

<style>
    .rental-cards-stack {
        display: flex;
        flex-direction: column;
        gap: 18px;
    }

    .rental-card {
        background: #ffffff;
        border: 1px solid #E2E8F0;
        border-radius: 16px;
        box-shadow: 0 2px 10px rgba(15, 23, 42, 0.04);
        overflow: hidden;
        transition: box-shadow 0.2s ease, border-color 0.2s ease;
    }

    .rental-card:hover {
        box-shadow: 0 6px 20px rgba(15, 23, 42, 0.08);
        border-color: #CBD5E1;
    }

    .rental-card.is-active-rent {
        border-left: 4px solid #0284C7;
    }

    .rental-card-header {
        display: flex;
        justify-content: space-between;
        align-items: center;
        flex-wrap: wrap;
        gap: 14px;
        padding: 16px 22px;
        background: #F8FAFC;
        border-bottom: 1px solid #E2E8F0;
    }

    .rental-card-header-left {
        display: flex;
        align-items: center;
        gap: 14px;
        flex-wrap: wrap;
    }

    .rental-id-pill {
        background: #0F172A;
        color: #ffffff;
        font-family: var(--font-mono, monospace);
        font-size: 0.82rem;
        font-weight: 700;
        padding: 5px 11px;
        border-radius: 8px;
        letter-spacing: 0.3px;
    }

    .rental-schedule-strip {
        display: flex;
        align-items: center;
        flex-wrap: wrap;
        gap: 16px;
        padding: 12px 22px;
        background: #ffffff;
        border-bottom: 1px dashed #E2E8F0;
        font-size: 0.875rem;
        color: #475569;
    }

    .rental-schedule-strip .meta-item {
        display: inline-flex;
        align-items: center;
        gap: 6px;
    }

    .rental-items-table-wrap {
        padding: 0 22px;
    }

    .rental-items-mini {
        width: 100%;
        border-collapse: collapse;
    }

    .rental-items-mini th {
        font-size: 0.72rem;
        text-transform: uppercase;
        letter-spacing: 0.5px;
        color: #64748B;
        font-weight: 700;
        padding: 10px 8px;
        border-bottom: 1px solid #E2E8F0;
        text-align: left;
    }

    .rental-items-mini td {
        padding: 12px 8px;
        border-bottom: 1px solid #F1F5F9;
        font-size: 0.88rem;
        vertical-align: middle;
        color: #1E293B;
    }

    .rental-items-mini tr:last-child td {
        border-bottom: none;
    }

    .rental-card-footer {
        display: flex;
        justify-content: space-between;
        align-items: center;
        flex-wrap: wrap;
        gap: 12px;
        padding: 14px 22px;
        background: #F8FAFC;
        border-top: 1px solid #E2E8F0;
    }

    .rental-pricing-summary {
        display: flex;
        align-items: center;
        flex-wrap: wrap;
        gap: 18px;
        font-size: 0.88rem;
        color: #475569;
    }

    .rental-fee-highlight {
        font-size: 1.05rem;
        font-weight: 800;
        color: var(--primary, #E11D48);
    }

    .status-toggle-btn {
        display: inline-flex;
        align-items: center;
        gap: 6px;
        padding: 5px 12px;
        border-radius: 999px;
        font-size: 0.78rem;
        font-weight: 700;
        border: 1px solid transparent;
        cursor: pointer;
        transition: all 0.15s ease;
    }

    .status-toggle-btn:hover {
        transform: translateY(-1px);
        box-shadow: 0 2px 6px rgba(0, 0, 0, 0.08);
    }

    .st-inuse { background: #DBEAFE; color: #1D4ED8; border-color: #BFDBFE; }
    .st-returned { background: #DCFCE7; color: #15803D; border-color: #BBF7D0; }
    .st-pending { background: #FEF3C7; color: #B45309; border-color: #FDE68A; }
    .st-cancelled { background: #FEE2E2; color: #B91C1C; border-color: #FECACA; }

    .stock-meter {
        width: 110px;
        height: 6px;
        background: #E2E8F0;
        border-radius: 999px;
        overflow: hidden;
        margin-top: 4px;
    }
    .stock-meter-fill {
        height: 100%;
        background: #10B981;
        border-radius: 999px;
    }

    @media (max-width: 768px) {
        .rental-card-header, .rental-schedule-strip, .rental-card-footer {
            padding: 12px 16px;
        }
        .rental-items-table-wrap {
            padding: 0 12px;
            overflow-x: auto;
        }
    }
</style>

<div class="dashboard-layout">
    <?php require_once __DIR__ . '/../includes/sidebar_admin.php'; ?>

    <main class="main-content">
        <header class="page-header">
            <div>
                <h1>Pengembalian &amp; Sewa Peralatan</h1>
                <p class="page-subtitle">Kelola status pemakaian alat, rincian harga &amp; durasi sewa, serta ketersediaan stok cabang.</p>
            </div>
            <div style="display:flex; gap:8px; flex-wrap:wrap; align-items:center;">
                <span class="status-chip chip-available">Tersedia: <strong><?php echo $total_stock_avail; ?></strong> Unit</span>
                <span class="status-chip chip-rented">Digunakan: <strong><?php echo $total_stock_rented; ?></strong> Unit</span>
                <a href="<?php echo BASE_URL; ?>admin/inventory.php" class="btn btn-sm btn-secondary">⚙️ Inventaris</a>
            </div>
        </header>

        <!-- Stat Widgets -->
        <div class="stats-grid-4">
            <div class="stat-widget-card">
                <div class="stat-widget-icon icon-blue"><i class="bi bi-receipt-cutoff"></i></div>
                <div class="stat-widget-info">
                    <h4>Total Transaksi</h4>
                    <div class="stat-number"><?php echo $total_rentals; ?></div>
                </div>
            </div>
            <div class="stat-widget-card">
                <div class="stat-widget-icon icon-orange"><i class="bi bi-hourglass-split"></i></div>
                <div class="stat-widget-info">
                    <h4>Sedang Digunakan</h4>
                    <div class="stat-number"><?php echo $active_rentals; ?> <small style="font-size:0.78rem; font-weight:500; color:#64748B;">Aktif</small></div>
                </div>
            </div>
            <div class="stat-widget-card">
                <div class="stat-widget-icon icon-green"><i class="bi bi-box-arrow-in-down-left"></i></div>
                <div class="stat-widget-info">
                    <h4>Dikembalikan</h4>
                    <div class="stat-number"><?php echo $returned_count; ?></div>
                </div>
            </div>
            <div class="stat-widget-card">
                <div class="stat-widget-icon icon-purple"><i class="bi bi-wallet2"></i></div>
                <div class="stat-widget-info">
                    <h4>Pendapatan Sewa</h4>
                    <div class="stat-number" style="font-size:1.25rem;"><?php echo formatRupiah($total_revenue); ?></div>
                </div>
            </div>
        </div>

        <!-- View Sub-Tabs -->
        <div class="content-section" style="padding:16px 20px;">
            <div class="filter-tabs">
                <a href="?view=transaksi&status=<?php echo urlencode($status_filter); ?>" class="tab <?php echo $view_tab === 'transaksi' ? 'active' : ''; ?>">
                    🔄 Transaksi &amp; Status Sewa (<?php echo $total_rentals; ?>)
                </a>
                <a href="?view=stok" class="tab <?php echo $view_tab === 'stok' ? 'active' : ''; ?>">
                    📦 Ketersediaan Stok &amp; Harga (<?php echo count($branch_equipments); ?>)
                </a>
                <a href="?view=log" class="tab <?php echo $view_tab === 'log' ? 'active' : ''; ?>">
                    📜 Riwayat Pengembalian (<?php echo count($returns_log); ?>)
                </a>
            </div>
        </div>

        <?php if ($view_tab === 'transaksi'): ?>
            <!-- Filter Bar -->
            <div class="content-section">
                <form method="GET" action="" class="filter-form">
                    <input type="hidden" name="view" value="transaksi">
                    <div class="form-row">
                        <div class="form-group">
                            <label>Cari Pelanggan / Rental ID</label>
                            <input type="text" name="q" value="<?php echo htmlspecialchars($search_filter); ?>" placeholder="Nama, No. HP, Lapangan, ID...">
                        </div>
                        <div class="form-group">
                            <label>Status Sewa</label>
                            <select name="status" onchange="this.form.submit()">
                                <option value="all" <?php echo $status_filter === 'all' ? 'selected' : ''; ?>>Semua Status</option>
                                <option value="rented" <?php echo $status_filter === 'rented' ? 'selected' : ''; ?>>🔄 Sedang Digunakan (<?php echo $active_rentals; ?>)</option>
                                <option value="returned" <?php echo $status_filter === 'returned' ? 'selected' : ''; ?>>✅ Dikembalikan (<?php echo $returned_count; ?>)</option>
                                <option value="pending" <?php echo $status_filter === 'pending' ? 'selected' : ''; ?>>⏳ Menunggu Bayar (<?php echo $pending_count; ?>)</option>
                                <option value="cancelled" <?php echo $status_filter === 'cancelled' ? 'selected' : ''; ?>>❌ Dibatalkan</option>
                            </select>
                        </div>
                        <div class="form-group">
                            <label>Tanggal Main</label>
                            <input type="date" name="tanggal" value="<?php echo htmlspecialchars($tanggal_filter); ?>" onchange="this.form.submit()">
                        </div>
                        <div class="form-group" style="display:flex; gap:8px; align-items:flex-end;">
                            <button type="submit" class="btn btn-primary" style="flex:1;">🔍 Filter</button>
                            <a href="<?php echo BASE_URL; ?>admin/pengembalian.php" class="btn btn-secondary">Reset</a>
                        </div>
                    </div>
                </form>
            </div>

            <!-- Clean Card-Based Rental List -->
            <?php if (empty($rentals)): ?>
                <div class="content-section">
                    <div class="empty-state">
                        <span>📦</span>
                        <p>Belum ada transaksi sewa yang sesuai filter.</p>
                    </div>
                </div>
            <?php else: ?>
                <div class="rental-cards-stack">
                    <?php foreach ($rentals as $rent): ?>
                        <?php $details = getRentalDetailsWithEquipment($rent['rental_id']); ?>
                        <div class="rental-card <?php echo $rent['rental_status'] === 'rented' ? 'is-active-rent' : ''; ?>">
                            <!-- Card Header -->
                            <div class="rental-card-header">
                                <div class="rental-card-header-left">
                                    <span class="rental-id-pill">#RNT-<?php echo str_pad($rent['rental_id'], 4, '0', STR_PAD_LEFT); ?></span>
                                    <div class="user-cell">
                                        <div class="user-avatar-sm"><?php echo strtoupper(substr($rent['user_nama'], 0, 1)); ?></div>
                                        <div>
                                            <strong style="color:#0F172A; font-size:0.95rem;"><?php echo htmlspecialchars($rent['user_nama']); ?></strong>
                                            <small style="display:block; color:#64748B;">📱 <?php echo htmlspecialchars($rent['no_telepon']); ?> · Reservasi <a href="<?php echo BASE_URL; ?>admin/reservasi.php?sort=id&dir=ASC">#<?php echo (int) $rent['booking_id']; ?></a></small>
                                        </div>
                                    </div>
                                </div>
                                <div style="display:flex; align-items:center; gap:8px; flex-wrap:wrap;">
                                    <?php if ($rent['rental_status'] === 'rented'): ?>
                                        <span class="status-chip chip-rented"><i class="bi bi-arrow-repeat"></i> Sedang Digunakan</span>
                                    <?php elseif ($rent['rental_status'] === 'returned'): ?>
                                        <span class="status-chip chip-available"><i class="bi bi-check-circle-fill"></i> Dikembalikan</span>
                                    <?php elseif ($rent['rental_status'] === 'pending'): ?>
                                        <span class="status-chip chip-maintenance"><i class="bi bi-hourglass-split"></i> Menunggu Bayar</span>
                                    <?php else: ?>
                                        <span class="status-chip chip-unavailable"><i class="bi bi-x-circle-fill"></i> Dibatalkan</span>
                                    <?php endif; ?>

                                    <?php echo getRentalTimeStatusBadge($rent['tanggal'], $rent['waktu_mulai'], $rent['waktu_selesai'], $rent['rental_status']); ?>
                                </div>
                            </div>

                            <!-- Schedule & Duration Strip -->
                            <div class="rental-schedule-strip">
                                <span class="meta-item">🏸 <strong><?php echo htmlspecialchars($rent['lapangan_nama']); ?></strong></span>
                                <span class="meta-item">📅 <?php echo formatTanggal($rent['tanggal']); ?></span>
                                <span class="meta-item">⏰ <?php echo substr($rent['waktu_mulai'], 0, 5); ?> – <?php echo substr($rent['waktu_selesai'], 0, 5); ?> WIB</span>
                                <span class="meta-item">⏱️ Durasi: <strong><?php echo (int) $rent['durasi_jam']; ?> Jam</strong></span>
                                <span class="meta-item" style="margin-left:auto; color:#94A3B8; font-size:0.8rem;">Dibuat: <?php echo date('d M Y H:i', strtotime($rent['created_at'])); ?></span>
                            </div>

                            <!-- Per-Item Details Table -->
                            <div class="rental-items-table-wrap">
                                <?php if (empty($details)): ?>
                                    <p style="padding:14px 8px; color:#94A3B8; font-style:italic; margin:0;">Detail item peralatan tidak tersedia.</p>
                                <?php else: ?>
                                    <table class="rental-items-mini">
                                        <thead>
                                            <tr>
                                                <th>Peralatan</th>
                                                <th>Qty</th>
                                                <th>Harga / Sesi</th>
                                                <th>Subtotal</th>
                                                <th>Stok Cabang</th>
                                                <th style="text-align:right;">Status Item (Klik untuk Ubah)</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            <?php foreach ($details as $d): ?>
                                                <?php
                                                $st = $d['item_status'] ?? 'pending';
                                                $btnCls = 'st-pending';
                                                $stLabel = '⏳ Menunggu';
                                                if ($st === 'in_use') { $btnCls = 'st-inuse'; $stLabel = '🔄 Sedang Digunakan'; }
                                                elseif ($st === 'returned') { $btnCls = 'st-returned'; $stLabel = '✅ Dikembalikan'; }
                                                elseif ($st === 'cancelled') { $btnCls = 'st-cancelled'; $stLabel = '❌ Dibatalkan'; }
                                                ?>
                                                <tr>
                                                    <td>
                                                        <strong><?php echo htmlspecialchars($d['equipment_name']); ?></strong>
                                                        <?php if (!empty($d['brand'])): ?>
                                                            <small style="color:#64748B;">· <?php echo htmlspecialchars($d['brand']); ?></small>
                                                        <?php endif; ?>
                                                        <?php if ($st === 'returned' && !empty($d['condition_on_return'])): ?>
                                                            <small style="display:block; color:#64748B;">Kondisi kembali: <strong><?php echo htmlspecialchars($d['condition_on_return']); ?></strong></small>
                                                        <?php endif; ?>
                                                    </td>
                                                    <td><strong><?php echo (int) $d['quantity']; ?></strong> unit</td>
                                                    <td><?php echo formatRupiah($d['unit_price']); ?></td>
                                                    <td><strong><?php echo formatRupiah($d['subtotal']); ?></strong></td>
                                                    <td>
                                                        <span style="color:#16A34A; font-weight:700;"><?php echo (int) ($d['available_stock'] ?? 0); ?></span>
                                                        <span style="color:#94A3B8;">/ <?php echo (int) ($d['stock_quantity'] ?? 0); ?> ready</span>
                                                    </td>
                                                    <td style="text-align:right;">
                                                        <?php if (!empty($d['detail_id']) && isset($d['equipment_id'])): ?>
                                                            <button type="button" class="status-toggle-btn <?php echo $btnCls; ?>"
                                                                title="Klik untuk ubah status item ini"
                                                                onclick='showItemStatusModal(<?php echo htmlspecialchars(json_encode($d), ENT_QUOTES, "UTF-8"); ?>)'>
                                                                <?php echo $stLabel; ?> <i class="bi bi-pencil-square" style="font-size:0.72rem; opacity:0.75;"></i>
                                                            </button>
                                                        <?php else: ?>
                                                            <span class="status-toggle-btn <?php echo $btnCls; ?>"><?php echo $stLabel; ?></span>
                                                        <?php endif; ?>
                                                    </td>
                                                </tr>
                                            <?php endforeach; ?>
                                        </tbody>
                                    </table>
                                <?php endif; ?>
                            </div>

                            <!-- Card Footer: Pricing & Main Actions -->
                            <div class="rental-card-footer">
                                <div class="rental-pricing-summary">
                                    <span>Biaya Sewa Alat: <span class="rental-fee-highlight"><?php echo formatRupiah($rent['total_rental_fee']); ?></span></span>
                                    <span>Total Booking (Lapangan + Alat): <strong><?php echo formatRupiah($rent['booking_total_harga']); ?></strong></span>
                                    <span class="badge <?php echo getPaymentStatusBadgeClass($rent['payment_status']); ?>">
                                        <?php echo getPaymentStatusLabel($rent['payment_status']); ?>
                                    </span>
                                    <?php if ($rent['rental_status'] === 'returned' && !empty($rent['return_date'])): ?>
                                        <small style="color:#15803D; font-weight:600;">✓ Kembali: <?php echo date('d M Y H:i', strtotime($rent['return_date'])); ?></small>
                                    <?php endif; ?>
                                </div>
                                <div style="display:flex; gap:8px; flex-wrap:wrap;">
                                    <?php if ($rent['rental_status'] === 'rented'): ?>
                                        <button type="button" class="btn btn-sm btn-success"
                                            onclick='showQuickReturnModal(<?php echo (int) $rent["rental_id"]; ?>, <?php echo htmlspecialchars(json_encode($rent["user_nama"]), ENT_QUOTES, "UTF-8"); ?>)'>
                                            ✅ Kembalikan Semua
                                        </button>
                                    <?php endif; ?>
                                    <button type="button" class="btn btn-sm btn-primary"
                                        onclick='showManageRentalModal(<?php echo htmlspecialchars(json_encode(["rental" => $rent, "details" => $details]), ENT_QUOTES, "UTF-8"); ?>)'>
                                        ✏️ Kelola / Edit Sewa
                                    </button>
                                </div>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>

        <?php elseif ($view_tab === 'stok'): ?>
            <!-- Branch Equipment Stock & Pricing Overview -->
            <div class="content-section">
                <div class="section-header">
                    <h2>📦 Ketersediaan Stok &amp; Tarif Sewa Peralatan Cabang</h2>
                    <a href="<?php echo BASE_URL; ?>admin/inventory.php" class="btn btn-sm btn-secondary">⚙️ Kelola Master Inventaris</a>
                </div>
                <div class="table-responsive">
                    <table class="data-table">
                        <thead>
                            <tr>
                                <th>ID</th>
                                <th>Peralatan</th>
                                <th>Kategori &amp; Merek</th>
                                <th>Harga / Sesi</th>
                                <th>Ketersediaan Stok</th>
                                <th>Digunakan</th>
                                <th>Rusak</th>
                                <th>Status Alat</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($branch_equipments as $eq): ?>
                                <?php
                                $totalSt = max(1, (int) $eq['stock_quantity']);
                                $availSt = (int) $eq['available_stock'];
                                $pct = min(100, round(($availSt / $totalSt) * 100));
                                ?>
                                <tr>
                                    <td><strong>#<?php echo (int) $eq['equipment_id']; ?></strong></td>
                                    <td>
                                        <strong><?php echo htmlspecialchars($eq['equipment_name']); ?></strong><br>
                                        <small style="color:#64748B;">Kondisi: <?php echo htmlspecialchars($eq['equipment_condition']); ?></small>
                                    </td>
                                    <td>
                                        <span class="badge badge-info"><?php echo htmlspecialchars($eq['category']); ?></span>
                                        <small style="color:#64748B; display:block; margin-top:2px;"><?php echo htmlspecialchars($eq['brand']); ?></small>
                                    </td>
                                    <td><strong><?php echo formatRupiah($eq['rental_price_per_session']); ?></strong></td>
                                    <td>
                                        <strong><?php echo $availSt; ?></strong> / <?php echo (int) $eq['stock_quantity']; ?> unit
                                        <div class="stock-meter"><div class="stock-meter-fill" style="width:<?php echo $pct; ?>%;"></div></div>
                                    </td>
                                    <td><span class="status-chip chip-rented"><?php echo (int) $eq['rented_stock']; ?> unit</span></td>
                                    <td><span class="status-chip chip-unavailable"><?php echo (int) $eq['damaged_stock']; ?> unit</span></td>
                                    <td>
                                        <span class="status-chip <?php echo $eq['equipment_status'] === 'Available' ? 'chip-available' : 'chip-maintenance'; ?>">
                                            <?php echo htmlspecialchars($eq['equipment_status']); ?>
                                        </span>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </div>

        <?php else: ?>
            <!-- Equipment Returns Audit Log -->
            <div class="content-section">
                <div class="section-header">
                    <h2>📜 Riwayat Log Pengembalian Peralatan</h2>
                </div>
                <div class="table-responsive">
                    <table class="data-table">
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
                                        <td><strong>#RET-<?php echo (int) $log['return_id']; ?></strong></td>
                                        <td><?php echo date('d M Y H:i', strtotime($log['return_date'])); ?></td>
                                        <td><code>#RNT-<?php echo str_pad($log['rental_id'], 4, '0', STR_PAD_LEFT); ?></code> (#<?php echo (int) $log['booking_id']; ?>)</td>
                                        <td><?php echo htmlspecialchars($log['customer_nama']); ?></td>
                                        <td><strong><?php echo htmlspecialchars($log['equipment_name']); ?></strong> <small style="color:#64748B;">(<?php echo htmlspecialchars($log['brand']); ?>)</small></td>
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
        <?php endif; ?>
    </main>
</div>

<!-- Quick Full Return Modal -->
<div id="quickReturnModal" class="modal-overlay" style="display:none;">
    <div class="modal-box">
        <h3>✅ Proses Pengembalian Semua Peralatan</h3>
        <p id="qr_info"></p>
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
        <p id="is_item_info"></p>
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
        <p id="mr_context"></p>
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

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
