<?php
/**
 * FILE: admin/maintenance.php (POLISHED & RESPONSIVE UI)
 * FUNGSI: Monitoring & Kelola Perawatan Peralatan Cabang — Tata letak rapi & responsif (desktop + mobile),
 *         filter status, pencarian, mulai perawatan, edit catatan, pulihkan ke Available, dan hapus log.
 */

require_once __DIR__ . '/../config/middleware.php';
requireAdmin();

$cabang_id = getAdminCabangId();
$cabangInfo = getCabangById($cabang_id);
$title = 'Log Pemeliharaan Peralatan - Admin Panel';
$active_page = 'maintenance';

// Handle POST Actions
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCsrfToken($_POST['csrf_token'] ?? '')) {
        setFlash('Token keamanan tidak valid!', 'error');
        redirect('admin/maintenance.php');
    }

    $action = $_POST['action'] ?? '';

    if ($action === 'restore') {
        $maintenance_id = (int) ($_POST['maintenance_id'] ?? 0);
        $notes = trim($_POST['notes'] ?? 'Perbaikan selesai');
        if ($maintenance_id > 0 && restoreEquipmentFromMaintenance($maintenance_id, $_SESSION['user_id'], $notes)) {
            setFlash('Peralatan berhasil dipulihkan ke status Available (Siap Sewa)!');
        } else {
            setFlash('Gagal memulihkan peralatan dari maintenance.', 'error');
        }
    } elseif ($action === 'start_maintenance') {
        $equipment_id = (int) ($_POST['equipment_id'] ?? 0);
        $notes = trim($_POST['notes'] ?? 'Perawatan berkala');
        $eqCheck = getEquipmentById($equipment_id);
        if ($eqCheck && (int) $eqCheck['cabang_id'] === (int) $cabang_id && $notes !== '') {
            if (sendEquipmentToMaintenance($equipment_id, $_SESSION['user_id'], $notes)) {
                setFlash('Peralatan "' . $eqCheck['equipment_name'] . '" berhasil dikirim ke perawatan!');
            } else {
                setFlash('Gagal memulai perawatan peralatan.', 'error');
            }
        } else {
            setFlash('Pilih peralatan dan masukkan catatan perawatan.', 'error');
        }
    } elseif ($action === 'edit_notes') {
        $maintenance_id = (int) ($_POST['maintenance_id'] ?? 0);
        $notes = trim($_POST['notes'] ?? '');
        if ($maintenance_id > 0 && $notes !== '' && updateMaintenanceLogNotes($maintenance_id, $cabang_id, $notes)) {
            setFlash('Catatan log perawatan berhasil diperbarui.');
        } else {
            setFlash('Gagal memperbarui catatan log perawatan.', 'error');
        }
    } elseif ($action === 'delete_log') {
        $maintenance_id = (int) ($_POST['maintenance_id'] ?? 0);
        $res = deleteMaintenanceLog($maintenance_id, $cabang_id);
        setFlash($res['message'], $res['success'] ? 'success' : 'error');
    }

    redirect('admin/maintenance.php?' . http_build_query(array_filter([
        'status' => $_GET['status'] ?? '',
        'q' => $_GET['q'] ?? ''
    ])));
}

$status_filter = $_GET['status'] ?? '';
$search_filter = trim($_GET['q'] ?? '');

$all_logs = getEquipmentMaintenanceLogs($cabang_id);
$branch_equipments = getEquipmentByCabang($cabang_id);

// Available items that can be sent to maintenance
$available_for_maint = array_values(array_filter($branch_equipments, function ($eq) {
    return $eq['equipment_status'] === 'Available';
}));

// Global KPI stats
$total_logs = count($all_logs);
$in_progress = 0;
$completed = 0;
foreach ($all_logs as $log) {
    if ($log['status'] === 'In_Progress') $in_progress++;
    else $completed++;
}

// Filter logs cleanly
$logs = array_values(array_filter($all_logs, function ($log) use ($status_filter, $search_filter) {
    if ($status_filter !== '' && $log['status'] !== $status_filter) {
        return false;
    }
    if ($search_filter !== '') {
        $hay = strtolower($log['equipment_name'] . ' ' . $log['brand'] . ' ' . $log['admin_nama'] . ' ' . ($log['notes'] ?? '') . ' #MT-' . str_pad($log['maintenance_id'], 4, '0', STR_PAD_LEFT));
        if (strpos($hay, strtolower($search_filter)) === false) {
            return false;
        }
    }
    return true;
}));

require_once __DIR__ . '/../includes/header.php';
?>

<style>
    .maint-panel {
        background: #ffffff;
        border-radius: 16px;
        padding: 20px 22px;
        margin-bottom: 18px;
        border: 1px solid #E2E8F0;
        box-shadow: 0 2px 10px rgba(15, 23, 42, 0.03);
    }

    .maint-toolbar-top {
        display: flex;
        justify-content: space-between;
        align-items: center;
        flex-wrap: wrap;
        gap: 12px;
        padding-bottom: 16px;
        border-bottom: 1px solid #F1F5F9;
        margin-bottom: 16px;
    }

    .maint-tabs {
        display: flex;
        gap: 6px;
        flex-wrap: wrap;
    }

    .maint-tab {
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
    .maint-tab:hover { background: #E2E8F0; color: #0F172A; }
    .maint-tab.active {
        background: var(--gradient-primary, linear-gradient(135deg, #E11D48, #BE123C));
        color: #ffffff;
        box-shadow: 0 3px 10px rgba(225, 29, 72, 0.22);
    }
    .maint-tab .tab-cnt {
        font-size: 0.74rem;
        padding: 1px 7px;
        border-radius: 999px;
        background: rgba(15, 23, 42, 0.08);
    }
    .maint-tab.active .tab-cnt {
        background: rgba(255, 255, 255, 0.22);
        color: #ffffff;
    }

    .maint-filter-grid {
        display: grid;
        grid-template-columns: 1.8fr 1fr auto;
        gap: 12px;
        align-items: end;
    }
    .maint-filter-grid .form-group { margin-bottom: 0; }
    .maint-filter-grid label {
        font-size: 0.78rem;
        font-weight: 600;
        color: #64748B;
        margin-bottom: 5px;
        display: flex;
        align-items: center;
        gap: 5px;
    }
    .maint-filter-grid input,
    .maint-filter-grid select {
        height: 40px;
        padding: 0 12px;
        font-size: 0.88rem;
        border: 1px solid #CBD5E1;
        border-radius: 10px;
        background: #FAFBFC;
        width: 100%;
    }
    .maint-filter-grid input:focus,
    .maint-filter-grid select:focus {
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

    .maint-table-card {
        background: #ffffff;
        border-radius: 16px;
        border: 1px solid #E2E8F0;
        box-shadow: 0 2px 10px rgba(15, 23, 42, 0.03);
        overflow: hidden;
    }

    .maint-table-header {
        padding: 16px 22px;
        border-bottom: 1px solid #F1F5F9;
        display: flex;
        justify-content: space-between;
        align-items: center;
        flex-wrap: wrap;
        gap: 10px;
    }

    .maint-table {
        width: 100%;
        border-collapse: collapse;
    }
    .maint-table th {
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
    .maint-table th:last-child { text-align: right; }
    .maint-table td {
        padding: 14px 16px;
        border-bottom: 1px solid #F1F5F9;
        vertical-align: middle;
        font-size: 0.88rem;
        color: #1E293B;
    }
    .maint-table tbody tr:hover { background: #F8FAFC; }
    .maint-table tbody tr.is-inprogress { background: #FFFDF2; }
    .maint-table tbody tr.is-inprogress:hover { background: #FEF9E7; }
    .maint-table tbody tr:last-child td { border-bottom: none; }

    .id-badge {
        display: inline-block;
        padding: 3px 8px;
        background: #F1F5F9;
        color: #0F172A;
        border-radius: 6px;
        font-family: var(--font-mono, monospace);
        font-weight: 700;
        font-size: 0.8rem;
        white-space: nowrap;
    }

    .notes-preview {
        display: block;
        margin-top: 4px;
        font-size: 0.8rem;
        color: #64748B;
        line-height: 1.4;
        max-width: 310px;
        word-break: break-word;
    }

    .dur-pill {
        display: inline-flex;
        align-items: center;
        gap: 4px;
        padding: 2px 8px;
        border-radius: 6px;
        font-size: 0.74rem;
        font-weight: 700;
        margin-top: 4px;
    }
    .dur-pill.active { background: #FEF3C7; color: #92400E; }
    .dur-pill.done { background: #DCFCE7; color: #166534; }

    .action-bar-tidy {
        display: inline-flex;
        align-items: center;
        justify-content: flex-end;
        gap: 6px;
        flex-wrap: wrap;
    }
    .btn-act {
        width: 31px;
        height: 31px;
        padding: 0;
        border-radius: 8px;
        display: inline-flex;
        align-items: center;
        justify-content: center;
        border: 1px solid #E2E8F0;
        font-size: 0.86rem;
        cursor: pointer;
        background: #ffffff;
        color: #475569;
        transition: all 0.15s ease;
    }
    .btn-act:hover { transform: translateY(-1px); box-shadow: 0 2px 6px rgba(15, 23, 42, 0.1); }
    .act-view { background: #F1F5F9; color: #334155; }
    .act-edit { background: #EFF6FF; color: #1D4ED8; border-color: #BFDBFE; }
    .act-delete { background: #FEE2E2; color: #991B1B; border-color: #FECACA; }

    /* Responsive Breakpoints */
    @media (max-width: 960px) {
        .maint-filter-grid {
            grid-template-columns: 1fr 1fr;
        }
        .maint-filter-grid > div:last-child {
            grid-column: 1 / -1;
        }
    }

    @media (max-width: 768px) {
        .maint-panel { padding: 16px; }
        .maint-filter-grid { grid-template-columns: 1fr; }
        .maint-table-card { background: transparent; border: none; box-shadow: none; }
        .maint-table-header {
            background: #ffffff;
            border: 1px solid #E2E8F0;
            border-radius: 14px;
            margin-bottom: 12px;
        }
        .maint-table thead { display: none; }
        .maint-table,
        .maint-table tbody,
        .maint-table tr,
        .maint-table td {
            display: block;
            width: 100%;
        }
        .maint-table tbody tr {
            background: #ffffff;
            border: 1px solid #E2E8F0;
            border-radius: 14px;
            padding: 12px 14px;
            margin-bottom: 12px;
            box-shadow: 0 2px 8px rgba(15, 23, 42, 0.04);
        }
        .maint-table tbody tr.is-inprogress {
            border-left: 4px solid #F59E0B;
        }
        .maint-table td {
            display: flex;
            justify-content: space-between;
            align-items: flex-start;
            gap: 12px;
            padding: 8px 0;
            border-bottom: 1px dashed #F1F5F9;
            text-align: right;
        }
        .maint-table td:last-child {
            border-bottom: none;
            padding-top: 10px;
            justify-content: flex-end;
        }
        .maint-table td::before {
            content: attr(data-label);
            font-size: 0.75rem;
            font-weight: 700;
            text-transform: uppercase;
            color: #64748B;
            flex-shrink: 0;
            text-align: left;
        }
        .notes-preview {
            max-width: 100%;
            text-align: right;
        }
    }
</style>

<div class="dashboard-layout">
    <?php require_once __DIR__ . '/../includes/sidebar_admin.php'; ?>

    <main class="main-content">
        <header class="page-header" style="margin-bottom:20px;">
            <div>
                <h1><i class="bi bi-tools text-warning"></i> Pusat Pemeliharaan Peralatan</h1>
                <p class="page-subtitle">
                    <?php echo htmlspecialchars($cabangInfo['nama'] ?? 'Cabang'); ?> ·
                    Monitoring status perbaikan, durasi perawatan, dan pemulihan peralatan.
                </p>
            </div>
            <div style="display:flex; gap:8px; flex-wrap:wrap;">
                <a href="<?php echo BASE_URL; ?>admin/inventory.php" class="btn btn-sm btn-secondary">
                    <i class="bi bi-boxes"></i> Data Peralatan
                </a>
                <button type="button" class="btn btn-gradient-primary btn-sm" onclick="openModal('startMaintModal')"
                    <?php echo empty($available_for_maint) ? 'disabled title="Tidak ada alat Available"' : ''; ?>>
                    <i class="bi bi-plus-circle-fill"></i> Mulai Perawatan
                </button>
            </div>
        </header>

        <!-- Balanced 4-Card KPI Summary -->
        <div class="stats-grid-4" style="margin-bottom:18px;">
            <div class="stat-widget-card">
                <div class="stat-widget-icon icon-blue"><i class="bi bi-clipboard2-data-fill"></i></div>
                <div class="stat-widget-info">
                    <h4>Total Log</h4>
                    <div class="stat-number"><?php echo $total_logs; ?></div>
                </div>
            </div>
            <div class="stat-widget-card" style="cursor:pointer;" onclick="window.location='?status=In_Progress'">
                <div class="stat-widget-icon icon-orange"><i class="bi bi-wrench-adjustable-circle-fill"></i></div>
                <div class="stat-widget-info">
                    <h4>Sedang Diperbaiki</h4>
                    <div class="stat-number"><?php echo $in_progress; ?></div>
                </div>
            </div>
            <div class="stat-widget-card" style="cursor:pointer;" onclick="window.location='?status=Completed'">
                <div class="stat-widget-icon icon-green"><i class="bi bi-patch-check-fill"></i></div>
                <div class="stat-widget-info">
                    <h4>Selesai Diperbaiki</h4>
                    <div class="stat-number"><?php echo $completed; ?></div>
                </div>
            </div>
            <div class="stat-widget-card">
                <div class="stat-widget-icon icon-purple"><i class="bi bi-box-seam-fill"></i></div>
                <div class="stat-widget-info">
                    <h4>Alat Siap Sewa</h4>
                    <div class="stat-number"><?php echo count($available_for_maint); ?> <small style="font-size:0.78rem; font-weight:500; color:#64748B;">/ <?php echo count($branch_equipments); ?></small></div>
                </div>
            </div>
        </div>

        <!-- Unified Tabs & Search Panel -->
        <div class="maint-panel">
            <div class="maint-toolbar-top">
                <div class="maint-tabs">
                    <a href="?<?php echo http_build_query(array_filter(['q' => $search_filter])); ?>"
                       class="maint-tab <?php echo $status_filter === '' ? 'active' : ''; ?>">
                        Semua <span class="tab-cnt"><?php echo $total_logs; ?></span>
                    </a>
                    <a href="?<?php echo http_build_query(array_filter(['status' => 'In_Progress', 'q' => $search_filter])); ?>"
                       class="maint-tab <?php echo $status_filter === 'In_Progress' ? 'active' : ''; ?>">
                        <i class="bi bi-gear-wide-connected"></i> Dalam Perbaikan <span class="tab-cnt"><?php echo $in_progress; ?></span>
                    </a>
                    <a href="?<?php echo http_build_query(array_filter(['status' => 'Completed', 'q' => $search_filter])); ?>"
                       class="maint-tab <?php echo $status_filter === 'Completed' ? 'active' : ''; ?>">
                        <i class="bi bi-check-circle"></i> Selesai <span class="tab-cnt"><?php echo $completed; ?></span>
                    </a>
                </div>
                <?php if ($in_progress > 0): ?>
                    <span class="status-chip chip-maintenance"><i class="bi bi-exclamation-triangle-fill"></i> <?php echo $in_progress; ?> alat menunggu pemulihan</span>
                <?php endif; ?>
            </div>

            <form method="GET" action="">
                <div class="maint-filter-grid">
                    <div class="form-group">
                        <label><i class="bi bi-search"></i> Cari Barang / Merek / Petugas / Catatan</label>
                        <div class="input-icon-wrap">
                            <i class="bi bi-search"></i>
                            <input type="text" name="q" value="<?php echo htmlspecialchars($search_filter); ?>" placeholder="Contoh: Yonex, Senar putus, Admin...">
                        </div>
                    </div>
                    <div class="form-group">
                        <label><i class="bi bi-funnel"></i> Filter Status</label>
                        <select name="status" onchange="this.form.submit()">
                            <option value="">Semua Status</option>
                            <option value="In_Progress" <?php echo $status_filter === 'In_Progress' ? 'selected' : ''; ?>>Dalam Perbaikan (In Progress)</option>
                            <option value="Completed" <?php echo $status_filter === 'Completed' ? 'selected' : ''; ?>>Selesai (Completed)</option>
                        </select>
                    </div>
                    <div class="form-group" style="display:flex; gap:6px;">
                        <button type="submit" class="btn btn-primary" style="height:40px; padding:0 16px;">
                            <i class="bi bi-funnel-fill"></i> Filter
                        </button>
                        <?php if ($search_filter !== '' || $status_filter !== ''): ?>
                            <a href="<?php echo BASE_URL; ?>admin/maintenance.php" class="btn btn-secondary" style="height:40px; padding:0 12px; display:inline-flex; align-items:center;" title="Reset Filter">
                                <i class="bi bi-arrow-counterclockwise"></i>
                            </a>
                        <?php endif; ?>
                    </div>
                </div>
            </form>
        </div>

        <!-- Responsive Maintenance Log Table -->
        <div class="maint-table-card">
            <div class="maint-table-header">
                <h3 style="font-size:1.05rem; font-weight:700; color:#0F172A; margin:0;">
                    Riwayat Perawatan Peralatan
                </h3>
                <span class="badge badge-info"><?php echo count($logs); ?> log</span>
            </div>

            <?php if (empty($logs)): ?>
                <div class="empty-state" style="padding:48px 20px;">
                    <i class="bi bi-shield-check" style="font-size:2.8rem; color:#CBD5E1;"></i>
                    <p style="margin-top:8px;">
                        <?php echo ($search_filter !== '' || $status_filter !== '') ? 'Tidak ada log perawatan yang cocok dengan filter.' : 'Semua peralatan cabang dalam kondisi baik.'; ?>
                    </p>
                </div>
            <?php else: ?>
                <div class="table-responsive">
                    <table class="maint-table">
                        <thead>
                            <tr>
                                <th style="width:95px;">ID Log</th>
                                <th>Peralatan &amp; Catatan</th>
                                <th>Waktu &amp; Durasi</th>
                                <th>Petugas</th>
                                <th>Status</th>
                                <th style="width:205px;">Aksi</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($logs as $log): ?>
                                <?php
                                $start = new DateTime($log['start_date']);
                                $end = $log['end_date'] ? new DateTime($log['end_date']) : new DateTime();
                                $diff = $start->diff($end);
                                $duration = ($diff->days > 0 ? $diff->days . ' hr ' : '') . $diff->h . ' jam';
                                if ($diff->days === 0 && $diff->h === 0) {
                                    $duration = max(1, $diff->i) . ' mnt';
                                }
                                $isProg = ($log['status'] === 'In_Progress');
                                ?>
                                <tr class="<?php echo $isProg ? 'is-inprogress' : ''; ?>">
                                    <td data-label="ID Log">
                                        <span class="id-badge">#MT-<?php echo str_pad($log['maintenance_id'], 4, '0', STR_PAD_LEFT); ?></span>
                                    </td>
                                    <td data-label="Peralatan">
                                        <div>
                                            <strong style="color:#0F172A; font-size:0.93rem;"><?php echo htmlspecialchars($log['equipment_name']); ?></strong>
                                            <small style="color:#64748B;">· <?php echo htmlspecialchars($log['brand']); ?></small>
                                            <span class="notes-preview"><?php echo htmlspecialchars($log['notes'] ?? '-'); ?></span>
                                        </div>
                                    </td>
                                    <td data-label="Waktu & Durasi">
                                        <div>
                                            <div style="font-size:0.84rem; font-weight:600; color:#334155;">
                                                <i class="bi bi-play-circle" style="color:#64748B;"></i> <?php echo date('d M Y H:i', strtotime($log['start_date'])); ?>
                                            </div>
                                            <div style="font-size:0.8rem; color:#64748B; margin-top:2px;">
                                                <i class="bi bi-check2-circle"></i>
                                                <?php echo $log['end_date'] ? date('d M Y H:i', strtotime($log['end_date'])) : '<em>Masih berlangsung</em>'; ?>
                                            </div>
                                            <span class="dur-pill <?php echo $isProg ? 'active' : 'done'; ?>">
                                                <i class="bi bi-hourglass-split"></i> <?php echo $duration; ?>
                                            </span>
                                        </div>
                                    </td>
                                    <td data-label="Petugas">
                                        <div class="user-cell" style="justify-content:flex-start;">
                                            <div class="user-avatar-sm" style="background:linear-gradient(135deg,#8B5CF6,#6D28D9);">
                                                <?php echo strtoupper(substr($log['admin_nama'], 0, 1)); ?>
                                            </div>
                                            <span style="font-weight:600; font-size:0.85rem;"><?php echo htmlspecialchars($log['admin_nama']); ?></span>
                                        </div>
                                    </td>
                                    <td data-label="Status">
                                        <?php if ($isProg): ?>
                                            <span class="status-chip chip-maintenance"><i class="bi bi-gear-wide-connected"></i> In Progress</span>
                                        <?php else: ?>
                                            <span class="status-chip chip-available"><i class="bi bi-check-circle-fill"></i> Completed</span>
                                        <?php endif; ?>
                                    </td>
                                    <td data-label="Aksi" style="text-align:right;">
                                        <div class="action-bar-tidy">
                                            <?php if ($isProg): ?>
                                                <button type="button" class="btn btn-sm btn-success"
                                                    onclick='openRestoreModal(<?php echo (int) $log["maintenance_id"]; ?>, <?php echo htmlspecialchars(json_encode($log["equipment_name"]), ENT_QUOTES, "UTF-8"); ?>)'>
                                                    <i class="bi bi-check-circle-fill"></i> Selesai
                                                </button>
                                            <?php endif; ?>

                                            <button type="button" class="btn-act act-view" title="Lihat Detail Log"
                                                onclick='openDetailModal(<?php echo htmlspecialchars(json_encode($log), ENT_QUOTES, "UTF-8"); ?>)'>
                                                <i class="bi bi-eye-fill"></i>
                                            </button>

                                            <button type="button" class="btn-act act-edit" title="Edit Catatan"
                                                onclick='openEditNotesModal(<?php echo (int) $log["maintenance_id"]; ?>, <?php echo htmlspecialchars(json_encode($log["equipment_name"]), ENT_QUOTES, "UTF-8"); ?>, <?php echo htmlspecialchars(json_encode($log["notes"] ?? ""), ENT_QUOTES, "UTF-8"); ?>)'>
                                                <i class="bi bi-pencil-square"></i>
                                            </button>

                                            <button type="button" class="btn-act act-delete" title="Hapus Log"
                                                onclick='openDeleteMaintModal(<?php echo (int) $log["maintenance_id"]; ?>, <?php echo htmlspecialchars(json_encode($log["equipment_name"]), ENT_QUOTES, "UTF-8"); ?>)'>
                                                <i class="bi bi-trash3-fill"></i>
                                            </button>
                                        </div>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </div>
    </main>
</div>

<!-- Start Maintenance Modal -->
<div id="startMaintModal" class="modal-overlay" style="display:none;">
    <div class="modal-box">
        <h3><i class="bi bi-tools text-warning"></i> Mulai Perawatan Peralatan</h3>
        <form method="POST">
            <?php echo csrfInput(); ?>
            <input type="hidden" name="action" value="start_maintenance">
            <div class="form-group">
                <label>Pilih Peralatan (Status Available) <span class="required">*</span></label>
                <select name="equipment_id" required>
                    <option value="">-- Pilih Peralatan --</option>
                    <?php foreach ($available_for_maint as $aeq): ?>
                        <option value="<?php echo (int) $aeq['equipment_id']; ?>">
                            <?php echo htmlspecialchars($aeq['equipment_name'] . ' (' . $aeq['brand'] . ') · Stok: ' . $aeq['available_stock']); ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="form-group">
                <label>Catatan Perawatan / Kerusakan <span class="required">*</span></label>
                <textarea name="notes" rows="3" required placeholder="Contoh: Senar putus, ganti grip, perbaikan rangka..."></textarea>
            </div>
            <div class="modal-actions">
                <button type="button" class="btn btn-secondary" onclick="closeModal('startMaintModal')">Batal</button>
                <button type="submit" class="btn btn-warning"><i class="bi bi-tools"></i> Kirim ke Perawatan</button>
            </div>
        </form>
    </div>
</div>

<!-- Restore Confirmation Modal -->
<div id="restoreModal" class="modal-overlay" style="display:none;">
    <div class="modal-box">
        <h3><i class="bi bi-patch-check-fill text-success"></i> Konfirmasi Selesai Perawatan</h3>
        <div style="background:#F0FDF4; border:1px solid #BBF7D0; border-radius:12px; padding:12px 14px; margin-bottom:16px;">
            <p style="margin:0 0 4px; color:#166534; font-weight:600;"><i class="bi bi-info-circle-fill"></i> Barang: <strong id="restoreEquipName"></strong></p>
            <small style="color:#15803D;">Status peralatan akan dikembalikan ke <strong>Available</strong> (Siap Sewa) di inventaris cabang.</small>
        </div>
        <form method="POST">
            <?php echo csrfInput(); ?>
            <input type="hidden" name="action" value="restore">
            <input type="hidden" name="maintenance_id" id="restoreMaintenanceId">
            <div class="form-group">
                <label>Catatan Penyelesaian (Opsional)</label>
                <textarea name="notes" rows="2" placeholder="Contoh: Senar raket diganti, siap digunakan kembali...">Perbaikan selesai</textarea>
            </div>
            <div class="modal-actions">
                <button type="button" class="btn btn-secondary" onclick="closeModal('restoreModal')">Batal</button>
                <button type="submit" class="btn btn-success"><i class="bi bi-check-circle-fill"></i> Selesai &amp; Restore</button>
            </div>
        </form>
    </div>
</div>

<!-- Detail Modal -->
<div id="detailMaintModal" class="modal-overlay" style="display:none;">
    <div class="modal-box">
        <h3><i class="bi bi-clipboard2-check-fill text-primary"></i> Detail Log Perawatan</h3>
        <div class="detail-grid" id="detailMaintContent"></div>
        <div class="modal-actions">
            <button type="button" class="btn btn-secondary" onclick="closeModal('detailMaintModal')">Tutup</button>
        </div>
    </div>
</div>

<!-- Edit Notes Modal -->
<div id="editNotesModal" class="modal-overlay" style="display:none;">
    <div class="modal-box">
        <h3><i class="bi bi-pencil-square text-primary"></i> Edit Catatan Perawatan</h3>
        <p id="en_equip_name" style="color:#64748B; font-size:0.9rem;"></p>
        <form method="POST">
            <?php echo csrfInput(); ?>
            <input type="hidden" name="action" value="edit_notes">
            <input type="hidden" name="maintenance_id" id="en_id">
            <div class="form-group">
                <label>Catatan Perawatan <span class="required">*</span></label>
                <textarea name="notes" id="en_notes" rows="3" required></textarea>
            </div>
            <div class="modal-actions">
                <button type="button" class="btn btn-secondary" onclick="closeModal('editNotesModal')">Batal</button>
                <button type="submit" class="btn btn-primary"><i class="bi bi-save-fill"></i> Simpan Catatan</button>
            </div>
        </form>
    </div>
</div>

<!-- Delete Log Modal -->
<div id="deleteMaintModal" class="modal-overlay" style="display:none;">
    <div class="modal-box">
        <h3><i class="bi bi-trash3-fill text-danger"></i> Hapus Log Perawatan</h3>
        <p id="dm_info"></p>
        <form method="POST">
            <?php echo csrfInput(); ?>
            <input type="hidden" name="action" value="delete_log">
            <input type="hidden" name="maintenance_id" id="dm_id">
            <div class="modal-actions">
                <button type="button" class="btn btn-secondary" onclick="closeModal('deleteMaintModal')">Batal</button>
                <button type="submit" class="btn btn-danger"><i class="bi bi-trash3"></i> Ya, Hapus Log</button>
            </div>
        </form>
    </div>
</div>

<script>
    function openModal(id) { document.getElementById(id).style.display = 'flex'; }
    function closeModal(id) { document.getElementById(id).style.display = 'none'; }

    function openRestoreModal(id, name) {
        document.getElementById('restoreMaintenanceId').value = id;
        document.getElementById('restoreEquipName').textContent = name;
        openModal('restoreModal');
    }

    function openEditNotesModal(id, name, notes) {
        document.getElementById('en_id').value = id;
        document.getElementById('en_equip_name').textContent = 'Peralatan: ' + name + ' (#MT-' + String(id).padStart(4, '0') + ')';
        document.getElementById('en_notes').value = notes || '';
        openModal('editNotesModal');
    }

    function openDeleteMaintModal(id, name) {
        document.getElementById('dm_id').value = id;
        document.getElementById('dm_info').innerHTML =
            'Apakah Anda yakin ingin menghapus log perawatan <strong>#MT-' + String(id).padStart(4, '0') +
            '</strong> untuk <strong>' + name + '</strong>?';
        openModal('deleteMaintModal');
    }

    function openDetailModal(log) {
        document.getElementById('detailMaintContent').innerHTML = `
            <div class="detail-item"><label>ID Log</label><p>#MT-${String(log.maintenance_id).padStart(4, '0')}</p></div>
            <div class="detail-item"><label>Status</label><p>${log.status === 'In_Progress' ? 'Dalam Perbaikan' : 'Selesai'}</p></div>
            <div class="detail-item"><label>Peralatan</label><p>${log.equipment_name}</p></div>
            <div class="detail-item"><label>Merek</label><p>${log.brand}</p></div>
            <div class="detail-item"><label>Mulai Perawatan</label><p>${log.start_date}</p></div>
            <div class="detail-item"><label>Selesai</label><p>${log.end_date || 'Masih berlangsung'}</p></div>
            <div class="detail-item"><label>Petugas</label><p>${log.admin_nama}</p></div>
            <div class="detail-item"><label>Status Alat Saat Ini</label><p>${log.equipment_status || '-'}</p></div>
            <div class="detail-item" style="grid-column:1/-1;"><label>Catatan Lengkap</label><p style="white-space:pre-line;">${log.notes || '-'}</p></div>
        `;
        openModal('detailMaintModal');
    }
</script>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
