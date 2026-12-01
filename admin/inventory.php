<?php
/**
 * FILE: admin/inventory.php (POLISHED & TIDY UI)
 * FUNGSI: Kelola Data Peralatan & Inventaris Cabang — Tata letak rapi, filter status/kategori,
 *         indikator stok visual, modal modern, dan sinkronisasi penuh dengan database.
 */

require_once __DIR__ . '/../config/middleware.php';
requireAdmin();

$cabang_id = getAdminCabangId();
$cabangInfo = getCabangById($cabang_id);
$title = 'Data Peralatan - Admin Panel';
$active_page = 'inventory';

$category_filter = trim($_GET['category'] ?? '');
$status_filter = trim($_GET['status'] ?? '');
$search_query = trim($_GET['search'] ?? '');

// Handle POST actions
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCsrfToken($_POST['csrf_token'] ?? '')) {
        setFlash('Token keamanan tidak valid!', 'error');
        redirect('admin/inventory.php');
    }

    $action = $_POST['action'] ?? '';

    if ($action === 'create') {
        $equipment_type_id = (int) ($_POST['equipment_type_id'] ?? 0);
        $equipment_name = trim($_POST['equipment_name'] ?? '');
        $brand = trim($_POST['brand'] ?? '');
        $model = trim($_POST['model'] ?? '');
        $description = trim($_POST['description'] ?? '');
        $rental_price = (int) ($_POST['rental_price_per_session'] ?? 0);
        $stock_quantity = (int) ($_POST['stock_quantity'] ?? 0);
        $condition = trim($_POST['equipment_condition'] ?? 'Good');

        if ($equipment_type_id > 0 && !empty($equipment_name) && !empty($brand) && $stock_quantity > 0) {
            if (createEquipmentItem($equipment_type_id, $cabang_id, $equipment_name, $brand, $model, $description, $rental_price, $stock_quantity, $condition)) {
                setFlash('Peralatan "' . $equipment_name . '" berhasil ditambahkan ke inventaris cabang!');
            } else {
                setFlash('Gagal menambahkan data peralatan.', 'error');
            }
        } else {
            setFlash('Mohon lengkapi kategori, nama barang, merek, dan stok fisik (>0)!', 'error');
        }
    } elseif ($action === 'update') {
        $equipment_id = (int) ($_POST['equipment_id'] ?? 0);
        $equipment_name = trim($_POST['equipment_name'] ?? '');
        $brand = trim($_POST['brand'] ?? '');
        $model = trim($_POST['model'] ?? '');
        $description = trim($_POST['description'] ?? '');
        $rental_price = (int) ($_POST['rental_price_per_session'] ?? 0);
        $stock_quantity = (int) ($_POST['stock_quantity'] ?? 0);
        $condition = trim($_POST['equipment_condition'] ?? 'Good');
        $eq_status = trim($_POST['equipment_status'] ?? '');

        $eqCheck = getEquipmentById($equipment_id);
        if ($eqCheck && (int) $eqCheck['cabang_id'] === (int) $cabang_id && !empty($equipment_name) && $stock_quantity >= 0) {
            if (updateEquipmentItem($equipment_id, $equipment_name, $brand, $model, $description, $rental_price, $stock_quantity, $condition)) {
                if (in_array($eq_status, ['Available', 'Unavailable', 'Maintenance'])) {
                    $db = getDB();
                    $db->prepare("UPDATE equipment SET equipment_status = ?, updated_at = NOW() WHERE equipment_id = ? AND cabang_id = ?")
                        ->execute([$eq_status, $equipment_id, $cabang_id]);
                }
                setFlash('Data peralatan "' . $equipment_name . '" berhasil diperbarui!');
            } else {
                setFlash('Gagal memperbarui data peralatan.', 'error');
            }
        } else {
            setFlash('Data peralatan tidak valid.', 'error');
        }
    } elseif ($action === 'delete') {
        $equipment_id = (int) ($_POST['equipment_id'] ?? 0);
        $eqCheck = getEquipmentById($equipment_id);
        if ($eqCheck && (int) $eqCheck['cabang_id'] === (int) $cabang_id) {
            deleteEquipmentItem($equipment_id);
            setFlash('Peralatan berhasil dihapus / dinonaktifkan.');
        }
    } elseif ($action === 'send_maintenance') {
        $equipment_id = (int) ($_POST['equipment_id'] ?? 0);
        $notes = trim($_POST['notes'] ?? 'Perawatan berkala');
        $eqCheck = getEquipmentById($equipment_id);
        if ($eqCheck && (int) $eqCheck['cabang_id'] === (int) $cabang_id) {
            sendEquipmentToMaintenance($equipment_id, $_SESSION['user_id'], $notes);
            setFlash('Peralatan berhasil dikirim ke log perawatan / maintenance.');
        }
    }

    redirect('admin/inventory.php?' . http_build_query(array_filter([
        'category' => $category_filter,
        'status' => $status_filter,
        'search' => $search_query
    ])));
}

// Fetch global branch equipment for accurate KPI summary
$all_equipments = getEquipmentByCabang($cabang_id, '', '');
$equipments_raw = getEquipmentByCabang($cabang_id, $category_filter, $search_query);

// Apply status filter cleanly
$equipments = array_values(array_filter($equipments_raw, function ($eq) use ($status_filter) {
    if ($status_filter === '') return true;
    return $eq['equipment_status'] === $status_filter;
}));

$categories = getAllEquipmentTypes('active');

// Summary stats
$total_items = count($all_equipments);
$total_available = 0;
$total_rented = 0;
$total_damaged = 0;
$cnt_avail_status = 0;
$cnt_maint_status = 0;
$cnt_unavail_status = 0;

foreach ($all_equipments as $eq) {
    $total_available += (int) $eq['available_stock'];
    $total_rented += (int) $eq['rented_stock'];
    $total_damaged += (int) $eq['damaged_stock'];
    if ($eq['equipment_status'] === 'Available') $cnt_avail_status++;
    elseif ($eq['equipment_status'] === 'Maintenance') $cnt_maint_status++;
    else $cnt_unavail_status++;
}

require_once __DIR__ . '/../includes/header.php';
?>

<style>
    .inv-panel {
        background: #ffffff;
        border-radius: 16px;
        padding: 20px 22px;
        margin-bottom: 18px;
        border: 1px solid #E2E8F0;
        box-shadow: 0 2px 10px rgba(15, 23, 42, 0.03);
    }

    .inv-toolbar-top {
        display: flex;
        justify-content: space-between;
        align-items: center;
        flex-wrap: wrap;
        gap: 12px;
        padding-bottom: 16px;
        border-bottom: 1px solid #F1F5F9;
        margin-bottom: 16px;
    }

    .inv-tabs {
        display: flex;
        gap: 6px;
        flex-wrap: wrap;
    }

    .inv-tab {
        display: inline-flex;
        align-items: center;
        gap: 6px;
        padding: 7px 14px;
        border-radius: 10px;
        text-decoration: none;
        font-size: 0.85rem;
        font-weight: 600;
        color: #475569;
        background: #F1F5F9;
        transition: all 0.18s ease;
    }
    .inv-tab:hover { background: #E2E8F0; color: #0F172A; }
    .inv-tab.active {
        background: var(--gradient-primary, linear-gradient(135deg, #E11D48, #BE123C));
        color: #ffffff;
        box-shadow: 0 3px 10px rgba(225, 29, 72, 0.22);
    }
    .inv-tab .tab-cnt {
        font-size: 0.74rem;
        padding: 1px 7px;
        border-radius: 999px;
        background: rgba(15, 23, 42, 0.08);
    }
    .inv-tab.active .tab-cnt {
        background: rgba(255, 255, 255, 0.22);
        color: #ffffff;
    }

    .inv-filter-grid {
        display: grid;
        grid-template-columns: 1.8fr 1fr 1fr auto;
        gap: 12px;
        align-items: end;
    }
    .inv-filter-grid .form-group { margin-bottom: 0; }
    .inv-filter-grid label {
        font-size: 0.78rem;
        font-weight: 600;
        color: #64748B;
        margin-bottom: 5px;
        display: flex;
        align-items: center;
        gap: 5px;
    }
    .inv-filter-grid input,
    .inv-filter-grid select {
        height: 40px;
        padding: 0 12px;
        font-size: 0.88rem;
        border: 1px solid #CBD5E1;
        border-radius: 10px;
        background: #FAFBFC;
        width: 100%;
    }
    .inv-filter-grid input:focus,
    .inv-filter-grid select:focus {
        border-color: var(--primary, #E11D48);
        background: #ffffff;
        outline: none;
    }

    .input-icon-wrap { position: relative; }
    .input-icon-wrap i {
        position: absolute;
        left: 12px;
        top: 50%;
        transform: translateY(-50%);
        color: #94A3B8;
        font-size: 0.88rem;
        pointer-events: none;
    }
    .input-icon-wrap input { padding-left: 34px; }

    @media (max-width: 960px) {
        .inv-filter-grid { grid-template-columns: 1fr 1fr; }
    }
    @media (max-width: 560px) {
        .inv-filter-grid { grid-template-columns: 1fr; }
    }

    .inv-table-card {
        background: #ffffff;
        border-radius: 16px;
        border: 1px solid #E2E8F0;
        box-shadow: 0 2px 10px rgba(15, 23, 42, 0.03);
        overflow: hidden;
    }

    .inv-table-header {
        padding: 16px 22px;
        border-bottom: 1px solid #F1F5F9;
        display: flex;
        justify-content: space-between;
        align-items: center;
        flex-wrap: wrap;
        gap: 10px;
    }

    .inv-table {
        width: 100%;
        border-collapse: collapse;
    }
    .inv-table th {
        background: #F8FAFC;
        padding: 13px 16px;
        font-size: 0.74rem;
        font-weight: 700;
        text-transform: uppercase;
        letter-spacing: 0.5px;
        color: #64748B;
        border-bottom: 1px solid #E2E8F0;
        text-align: left;
        white-space: nowrap;
    }
    .inv-table th:last-child { text-align: right; }
    .inv-table td {
        padding: 14px 16px;
        border-bottom: 1px solid #F1F5F9;
        vertical-align: middle;
        font-size: 0.88rem;
        color: #1E293B;
    }
    .inv-table tbody tr:hover { background: #F8FAFC; }
    .inv-table tbody tr:last-child td { border-bottom: none; }

    .id-badge {
        display: inline-block;
        padding: 3px 8px;
        background: #F1F5F9;
        color: #0F172A;
        border-radius: 6px;
        font-family: var(--font-mono, monospace);
        font-weight: 700;
        font-size: 0.8rem;
    }

    .stock-bar-wrap {
        width: 130px;
        height: 6px;
        background: #E2E8F0;
        border-radius: 999px;
        overflow: hidden;
        margin: 5px 0;
    }
    .stock-bar-fill {
        height: 100%;
        background: #10B981;
        border-radius: 999px;
        transition: width 0.3s ease;
    }
    .stock-bar-fill.low { background: #F59E0B; }
    .stock-bar-fill.empty { background: #EF4444; }

    .stock-sub-pills {
        display: flex;
        gap: 5px;
        flex-wrap: wrap;
        margin-top: 3px;
    }
    .stock-mini {
        font-size: 0.7rem;
        font-weight: 700;
        padding: 1px 6px;
        border-radius: 5px;
    }
    .stock-mini.rented { background: #E0F2FE; color: #0369A1; }
    .stock-mini.damaged { background: #FEE2E2; color: #B91C1C; }

    .cond-pill {
        display: inline-block;
        font-size: 0.72rem;
        font-weight: 600;
        padding: 2px 8px;
        border-radius: 6px;
        background: #F1F5F9;
        color: #475569;
        margin-top: 4px;
    }

    .action-bar-tidy {
        display: inline-flex;
        align-items: center;
        justify-content: flex-end;
        gap: 6px;
        white-space: nowrap;
    }
    .btn-act {
        width: 32px;
        height: 32px;
        padding: 0;
        border-radius: 8px;
        display: inline-flex;
        align-items: center;
        justify-content: center;
        border: 1px solid #E2E8F0;
        font-size: 0.88rem;
        cursor: pointer;
        text-decoration: none;
        background: #ffffff;
        color: #475569;
        transition: all 0.15s ease;
    }
    .btn-act:hover { transform: translateY(-1px); box-shadow: 0 2px 6px rgba(15, 23, 42, 0.1); }
    .act-edit { background: #EFF6FF; color: #1D4ED8; border-color: #BFDBFE; }
    .act-edit:hover { background: #DBEAFE; }
    .act-maint { background: #FEF3C7; color: #B45309; border-color: #FDE68A; }
    .act-maint:hover { background: #FDE68A; }
    .act-delete { background: #FEE2E2; color: #991B1B; border-color: #FECACA; }
    .act-delete:hover { background: #FECACA; }
</style>

<div class="dashboard-layout">
    <?php require_once __DIR__ . '/../includes/sidebar_admin.php'; ?>

    <main class="main-content">
        <header class="page-header" style="margin-bottom:20px;">
            <div>
                <h1><i class="bi bi-boxes text-primary"></i> Data Peralatan Cabang</h1>
                <p class="page-subtitle">
                    <?php echo htmlspecialchars($cabangInfo['nama'] ?? 'Cabang'); ?> ·
                    Kelola stok fisik, tarif sewa per sesi, kondisi, dan status peralatan.
                </p>
            </div>
            <div style="display:flex; gap:8px; flex-wrap:wrap;">
                <a href="<?php echo BASE_URL; ?>admin/pengembalian.php" class="btn btn-sm btn-secondary">
                    <i class="bi bi-arrow-counterclockwise"></i> Pengembalian Alat
                </a>
                <button type="button" class="btn btn-gradient-primary btn-sm" onclick="openCreateModal()">
                    <i class="bi bi-plus-circle-fill"></i> Tambah Peralatan
                </button>
            </div>
        </header>

        <!-- KPI Stat Widgets -->
        <div class="stats-grid-4" style="margin-bottom:18px;">
            <div class="stat-widget-card">
                <div class="stat-widget-icon icon-blue"><i class="bi bi-box-seam-fill"></i></div>
                <div class="stat-widget-info">
                    <h4>Jenis Peralatan</h4>
                    <div class="stat-number"><?php echo $total_items; ?> <small style="font-size:0.78rem; font-weight:500; color:#64748B;">Item</small></div>
                </div>
            </div>
            <div class="stat-widget-card">
                <div class="stat-widget-icon icon-green"><i class="bi bi-check-circle-fill"></i></div>
                <div class="stat-widget-info">
                    <h4>Stok Siap Sewa</h4>
                    <div class="stat-number"><?php echo $total_available; ?> <small style="font-size:0.78rem; font-weight:500; color:#64748B;">Unit</small></div>
                </div>
            </div>
            <div class="stat-widget-card">
                <div class="stat-widget-icon icon-orange"><i class="bi bi-arrow-repeat"></i></div>
                <div class="stat-widget-info">
                    <h4>Sedang Disewa</h4>
                    <div class="stat-number"><?php echo $total_rented; ?> <small style="font-size:0.78rem; font-weight:500; color:#64748B;">Unit</small></div>
                </div>
            </div>
            <div class="stat-widget-card">
                <div class="stat-widget-icon icon-purple"><i class="bi bi-tools"></i></div>
                <div class="stat-widget-info">
                    <h4>Rusak / Perawatan</h4>
                    <div class="stat-number"><?php echo $total_damaged; ?> <small style="font-size:0.78rem; font-weight:500; color:#64748B;">Unit</small></div>
                </div>
            </div>
        </div>

        <!-- Unified Tabs + Search & Filter Bar -->
        <div class="inv-panel">
            <div class="inv-toolbar-top">
                <div class="inv-tabs">
                    <a href="?<?php echo http_build_query(array_filter(['category' => $category_filter, 'search' => $search_query])); ?>"
                       class="inv-tab <?php echo $status_filter === '' ? 'active' : ''; ?>">
                        Semua <span class="tab-cnt"><?php echo $total_items; ?></span>
                    </a>
                    <a href="?<?php echo http_build_query(array_filter(['status' => 'Available', 'category' => $category_filter, 'search' => $search_query])); ?>"
                       class="inv-tab <?php echo $status_filter === 'Available' ? 'active' : ''; ?>">
                        <i class="bi bi-check-circle"></i> Tersedia <span class="tab-cnt"><?php echo $cnt_avail_status; ?></span>
                    </a>
                    <a href="?<?php echo http_build_query(array_filter(['status' => 'Maintenance', 'category' => $category_filter, 'search' => $search_query])); ?>"
                       class="inv-tab <?php echo $status_filter === 'Maintenance' ? 'active' : ''; ?>">
                        <i class="bi bi-tools"></i> Maintenance <span class="tab-cnt"><?php echo $cnt_maint_status; ?></span>
                    </a>
                    <a href="?<?php echo http_build_query(array_filter(['status' => 'Unavailable', 'category' => $category_filter, 'search' => $search_query])); ?>"
                       class="inv-tab <?php echo $status_filter === 'Unavailable' ? 'active' : ''; ?>">
                        <i class="bi bi-slash-circle"></i> Nonaktif <span class="tab-cnt"><?php echo $cnt_unavail_status; ?></span>
                    </a>
                </div>
                <a href="<?php echo BASE_URL; ?>admin/maintenance.php" class="btn btn-sm btn-secondary">
                    <i class="bi bi-wrench-adjustable"></i> Log Pemeliharaan
                </a>
            </div>

            <form method="GET" action="">
                <input type="hidden" name="status" value="<?php echo htmlspecialchars($status_filter); ?>">
                <div class="inv-filter-grid">
                    <div class="form-group">
                        <label><i class="bi bi-search"></i> Cari Nama / Merek / Model</label>
                        <div class="input-icon-wrap">
                            <i class="bi bi-search"></i>
                            <input type="text" name="search" value="<?php echo htmlspecialchars($search_query); ?>" placeholder="Contoh: Yonex, Arcsaber, Sepatu...">
                        </div>
                    </div>

                    <div class="form-group">
                        <label><i class="bi bi-tags"></i> Kategori</label>
                        <select name="category" onchange="this.form.submit()">
                            <option value="">Semua Kategori</option>
                            <?php
                            $cat_list = ['Racket', 'Shuttlecock', 'Shoes', 'Jersey', 'Sports Bag', 'Grip', 'Net', 'Training Cone', 'Wristband', 'Towel', 'Other'];
                            foreach ($cat_list as $cat): ?>
                                <option value="<?php echo $cat; ?>" <?php echo $category_filter === $cat ? 'selected' : ''; ?>><?php echo $cat; ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="form-group">
                        <label><i class="bi bi-toggle-on"></i> Status Alat</label>
                        <select name="status" onchange="this.form.submit()">
                            <option value="">Semua Status</option>
                            <option value="Available" <?php echo $status_filter === 'Available' ? 'selected' : ''; ?>>Tersedia (Available)</option>
                            <option value="Maintenance" <?php echo $status_filter === 'Maintenance' ? 'selected' : ''; ?>>Maintenance</option>
                            <option value="Unavailable" <?php echo $status_filter === 'Unavailable' ? 'selected' : ''; ?>>Nonaktif (Unavailable)</option>
                        </select>
                    </div>

                    <div class="form-group" style="display:flex; gap:6px;">
                        <button type="submit" class="btn btn-primary" style="height:40px; padding:0 16px;">
                            <i class="bi bi-funnel-fill"></i> Filter
                        </button>
                        <?php if ($search_query !== '' || $category_filter !== '' || $status_filter !== ''): ?>
                            <a href="<?php echo BASE_URL; ?>admin/inventory.php" class="btn btn-secondary" style="height:40px; padding:0 12px; display:inline-flex; align-items:center;" title="Reset Filter">
                                <i class="bi bi-arrow-counterclockwise"></i>
                            </a>
                        <?php endif; ?>
                    </div>
                </div>
            </form>
        </div>

        <!-- Clean 7-Column Equipment Table -->
        <div class="inv-table-card">
            <div class="inv-table-header">
                <h3 style="font-size:1.05rem; font-weight:700; color:#0F172A; margin:0;">
                    Katalog Peralatan Cabang
                </h3>
                <span class="badge badge-info"><?php echo count($equipments); ?> item</span>
            </div>

            <div class="table-responsive">
                <table class="inv-table">
                    <thead>
                        <tr>
                            <th style="width:95px;">ID</th>
                            <th>Peralatan &amp; Merek</th>
                            <th>Kategori</th>
                            <th>Harga / Sesi</th>
                            <th>Ketersediaan Stok</th>
                            <th>Status &amp; Kondisi</th>
                            <th style="width:125px;">Aksi</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($equipments)): ?>
                            <tr>
                                <td colspan="7" class="text-center" style="padding:48px 20px; color:#94A3B8;">
                                    <i class="bi bi-inbox" style="font-size:2.6rem; display:block; margin-bottom:10px; color:#CBD5E1;"></i>
                                    Tidak ada barang peralatan yang cocok dengan filter.
                                </td>
                            </tr>
                        <?php else: ?>
                            <?php foreach ($equipments as $eq): ?>
                                <?php
                                $totalSt = max(1, (int) $eq['stock_quantity']);
                                $availSt = (int) $eq['available_stock'];
                                $rentedSt = (int) $eq['rented_stock'];
                                $damagedSt = (int) $eq['damaged_stock'];
                                $pct = min(100, round(($availSt / $totalSt) * 100));
                                $barCls = $availSt === 0 ? 'empty' : ($pct <= 25 ? 'low' : '');
                                ?>
                                <tr>
                                    <td><span class="id-badge">#EQ-<?php echo str_pad($eq['equipment_id'], 4, '0', STR_PAD_LEFT); ?></span></td>
                                    <td>
                                        <div style="font-weight:700; color:#0F172A; font-size:0.93rem;">
                                            <?php echo htmlspecialchars($eq['equipment_name']); ?>
                                        </div>
                                        <small style="color:#64748B;">
                                            <i class="bi bi-tag" style="font-size:0.72rem;"></i>
                                            <?php echo htmlspecialchars($eq['brand']); ?>
                                            <?php if (!empty($eq['model'])): ?>
                                                · <?php echo htmlspecialchars($eq['model']); ?>
                                            <?php endif; ?>
                                        </small>
                                        <?php if (!empty($eq['description'])): ?>
                                            <small style="display:block; color:#94A3B8; font-size:0.76rem; margin-top:2px;">
                                                <?php echo htmlspecialchars(mb_strimwidth($eq['description'], 0, 55, '...')); ?>
                                            </small>
                                        <?php endif; ?>
                                    </td>
                                    <td><span class="equip-badge-category"><?php echo htmlspecialchars($eq['category']); ?></span></td>
                                    <td><strong style="color:var(--primary, #E11D48); font-size:0.95rem;"><?php echo formatRupiah($eq['rental_price_per_session']); ?></strong></td>
                                    <td>
                                        <div>
                                            <strong style="color:#16A34A;"><?php echo $availSt; ?></strong>
                                            <span style="color:#64748B; font-size:0.82rem;">/ <?php echo (int) $eq['stock_quantity']; ?> ready</span>
                                        </div>
                                        <div class="stock-bar-wrap">
                                            <div class="stock-bar-fill <?php echo $barCls; ?>" style="width:<?php echo $pct; ?>%;"></div>
                                        </div>
                                        <?php if ($rentedSt > 0 || $damagedSt > 0): ?>
                                            <div class="stock-sub-pills">
                                                <?php if ($rentedSt > 0): ?>
                                                    <span class="stock-mini rented">Disewa: <?php echo $rentedSt; ?></span>
                                                <?php endif; ?>
                                                <?php if ($damagedSt > 0): ?>
                                                    <span class="stock-mini damaged">Rusak: <?php echo $damagedSt; ?></span>
                                                <?php endif; ?>
                                            </div>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <div>
                                            <?php if ($eq['equipment_status'] === 'Available'): ?>
                                                <span class="status-chip chip-available"><i class="bi bi-check-circle-fill"></i> Available</span>
                                            <?php elseif ($eq['equipment_status'] === 'Maintenance'): ?>
                                                <span class="status-chip chip-maintenance"><i class="bi bi-tools"></i> Maintenance</span>
                                            <?php else: ?>
                                                <span class="status-chip chip-unavailable"><i class="bi bi-x-circle-fill"></i> Unavailable</span>
                                            <?php endif; ?>
                                        </div>
                                        <span class="cond-pill">Kondisi: <?php echo htmlspecialchars($eq['equipment_condition']); ?></span>
                                    </td>
                                    <td style="text-align:right;">
                                        <div class="action-bar-tidy">
                                            <button type="button" class="btn-act act-edit" title="Edit Peralatan"
                                                onclick='openEditModal(<?php echo htmlspecialchars(json_encode($eq), ENT_QUOTES, "UTF-8"); ?>)'>
                                                <i class="bi bi-pencil-square"></i>
                                            </button>

                                            <?php if ($eq['equipment_status'] === 'Available'): ?>
                                                <button type="button" class="btn-act act-maint" title="Kirim ke Maintenance"
                                                    onclick='openMaintModal(<?php echo (int) $eq["equipment_id"]; ?>, <?php echo htmlspecialchars(json_encode($eq["equipment_name"]), ENT_QUOTES, "UTF-8"); ?>)'>
                                                    <i class="bi bi-tools"></i>
                                                </button>
                                            <?php endif; ?>

                                            <button type="button" class="btn-act act-delete" title="Hapus / Nonaktifkan"
                                                onclick='openDeleteModal(<?php echo (int) $eq["equipment_id"]; ?>, <?php echo htmlspecialchars(json_encode($eq["equipment_name"]), ENT_QUOTES, "UTF-8"); ?>)'>
                                                <i class="bi bi-trash3-fill"></i>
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
    </main>
</div>

<!-- Create Equipment Modal -->
<div id="createModal" class="modal-overlay" style="display:none;">
    <div class="modal-box modal-lg">
        <h3><i class="bi bi-plus-circle-fill text-primary"></i> Tambah Barang Peralatan Baru</h3>
        <form method="POST">
            <?php echo csrfInput(); ?>
            <input type="hidden" name="action" value="create">

            <div class="form-row">
                <div class="form-group">
                    <label>Kategori (Master Owner) <span class="required">*</span></label>
                    <select name="equipment_type_id" required>
                        <option value="">-- Pilih Kategori --</option>
                        <?php foreach ($categories as $cat): ?>
                            <option value="<?php echo $cat['equipment_type_id']; ?>"><?php echo htmlspecialchars($cat['name']); ?> (<?php echo htmlspecialchars($cat['category']); ?>)</option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="form-group">
                    <label>Nama Barang (Lengkap) <span class="required">*</span></label>
                    <input type="text" name="equipment_name" required placeholder="Contoh: Yonex Arcsaber 11 Play">
                </div>
            </div>

            <div class="form-row">
                <div class="form-group">
                    <label>Merek (Brand) <span class="required">*</span></label>
                    <input type="text" name="brand" required placeholder="Yonex, Li-Ning, Victor, Mizuno">
                </div>
                <div class="form-group">
                    <label>Model / Tipe</label>
                    <input type="text" name="model" placeholder="Arcsaber 11, PC 65Z">
                </div>
            </div>

            <div class="form-row">
                <div class="form-group">
                    <label>Harga Sewa per Sesi (Rp) <span class="required">*</span></label>
                    <input type="number" name="rental_price_per_session" min="1000" step="500" required value="15000">
                </div>
                <div class="form-group">
                    <label>Jumlah Stok Fisik <span class="required">*</span></label>
                    <input type="number" name="stock_quantity" min="1" required value="10">
                </div>
            </div>

            <div class="form-row">
                <div class="form-group">
                    <label>Kondisi Barang</label>
                    <select name="equipment_condition">
                        <option value="New">New / Baru</option>
                        <option value="Good" selected>Good / Baik</option>
                        <option value="Fair">Fair / Cukup Baik</option>
                    </select>
                </div>
                <div class="form-group">
                    <label>Deskripsi (Opsional)</label>
                    <input type="text" name="description" placeholder="Spesifikasi raket / ukuran sepatu">
                </div>
            </div>

            <div class="modal-actions">
                <button type="button" class="btn btn-secondary" onclick="closeModal('createModal')">Batal</button>
                <button type="submit" class="btn btn-primary"><i class="bi bi-check-lg"></i> Simpan Peralatan</button>
            </div>
        </form>
    </div>
</div>

<!-- Edit Equipment Modal -->
<div id="editModal" class="modal-overlay" style="display:none;">
    <div class="modal-box modal-lg">
        <h3><i class="bi bi-pencil-square text-primary"></i> Edit Data Peralatan</h3>
        <form method="POST">
            <?php echo csrfInput(); ?>
            <input type="hidden" name="action" value="update">
            <input type="hidden" name="equipment_id" id="editEquipId">

            <div class="form-row">
                <div class="form-group">
                    <label>Nama Barang <span class="required">*</span></label>
                    <input type="text" name="equipment_name" id="editEquipName" required>
                </div>
                <div class="form-group">
                    <label>Merek (Brand) <span class="required">*</span></label>
                    <input type="text" name="brand" id="editBrand" required>
                </div>
            </div>

            <div class="form-row">
                <div class="form-group">
                    <label>Model</label>
                    <input type="text" name="model" id="editModel">
                </div>
                <div class="form-group">
                    <label>Harga Sewa per Sesi (Rp) <span class="required">*</span></label>
                    <input type="number" name="rental_price_per_session" id="editRentalPrice" min="0" required>
                </div>
            </div>

            <div class="form-row">
                <div class="form-group">
                    <label>Total Stok Fisik <span class="required">*</span></label>
                    <input type="number" name="stock_quantity" id="editStockQty" min="0" required>
                </div>
                <div class="form-group">
                    <label>Kondisi Barang</label>
                    <select name="equipment_condition" id="editCondition">
                        <option value="New">New / Baru</option>
                        <option value="Good">Good / Baik</option>
                        <option value="Fair">Fair / Cukup</option>
                        <option value="Damaged">Damaged / Rusak</option>
                    </select>
                </div>
            </div>

            <div class="form-row">
                <div class="form-group">
                    <label>Status Ketersediaan</label>
                    <select name="equipment_status" id="editStatus">
                        <option value="Available">✅ Tersedia (Available)</option>
                        <option value="Maintenance">🔧 Maintenance</option>
                        <option value="Unavailable">⛔ Nonaktif (Unavailable)</option>
                    </select>
                </div>
                <div class="form-group">
                    <label>Deskripsi</label>
                    <input type="text" name="description" id="editDescription" placeholder="Opsional">
                </div>
            </div>

            <div class="modal-actions">
                <button type="button" class="btn btn-secondary" onclick="closeModal('editModal')">Batal</button>
                <button type="submit" class="btn btn-primary"><i class="bi bi-save-fill"></i> Simpan Perubahan</button>
            </div>
        </form>
    </div>
</div>

<!-- Send to Maintenance Modal -->
<div id="maintModal" class="modal-overlay" style="display:none;">
    <div class="modal-box">
        <h3><i class="bi bi-tools text-warning"></i> Kirim Barang ke Maintenance</h3>
        <p>Barang Target: <strong id="maintEquipName" style="color:#0F172A;"></strong></p>
        <form method="POST">
            <?php echo csrfInput(); ?>
            <input type="hidden" name="action" value="send_maintenance">
            <input type="hidden" name="equipment_id" id="maintEquipId">

            <div class="form-group">
                <label>Catatan Perawatan / Kerusakan <span class="required">*</span></label>
                <textarea name="notes" rows="3" required placeholder="Contoh: Senar raket putus, perbaikan grip, sol sepatu terkelupas..."></textarea>
            </div>

            <div class="modal-actions">
                <button type="button" class="btn btn-secondary" onclick="closeModal('maintModal')">Batal</button>
                <button type="submit" class="btn btn-warning"><i class="bi bi-tools"></i> Kirim ke Maintenance</button>
            </div>
        </form>
    </div>
</div>

<!-- Delete Confirmation Modal -->
<div id="deleteModal" class="modal-overlay" style="display:none;">
    <div class="modal-box">
        <h3><i class="bi bi-trash3-fill text-danger"></i> Hapus / Nonaktifkan Peralatan</h3>
        <p id="deleteEquipInfo"></p>
        <form method="POST">
            <?php echo csrfInput(); ?>
            <input type="hidden" name="action" value="delete">
            <input type="hidden" name="equipment_id" id="deleteEquipId">
            <div class="modal-actions">
                <button type="button" class="btn btn-secondary" onclick="closeModal('deleteModal')">Batal</button>
                <button type="submit" class="btn btn-danger"><i class="bi bi-trash3"></i> Ya, Hapus</button>
            </div>
        </form>
    </div>
</div>

<script>
function openCreateModal() {
    document.getElementById('createModal').style.display = 'flex';
}

function openEditModal(data) {
    document.getElementById('editEquipId').value = data.equipment_id;
    document.getElementById('editEquipName').value = data.equipment_name;
    document.getElementById('editBrand').value = data.brand;
    document.getElementById('editModel').value = data.model || '';
    document.getElementById('editRentalPrice').value = data.rental_price_per_session;
    document.getElementById('editStockQty').value = data.stock_quantity;
    document.getElementById('editCondition').value = data.equipment_condition;
    document.getElementById('editStatus').value = data.equipment_status || 'Available';
    document.getElementById('editDescription').value = data.description || '';
    document.getElementById('editModal').style.display = 'flex';
}

function openMaintModal(id, name) {
    document.getElementById('maintEquipId').value = id;
    document.getElementById('maintEquipName').textContent = name;
    document.getElementById('maintModal').style.display = 'flex';
}

function openDeleteModal(id, name) {
    document.getElementById('deleteEquipId').value = id;
    document.getElementById('deleteEquipInfo').innerHTML =
        'Apakah Anda yakin ingin menghapus / menonaktifkan peralatan <strong>' + name + '</strong> dari katalog cabang?';
    document.getElementById('deleteModal').style.display = 'flex';
}

function closeModal(id) {
    document.getElementById(id).style.display = 'none';
}
</script>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
