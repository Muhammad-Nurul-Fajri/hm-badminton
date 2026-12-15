<?php
/**
 * FILE: admin/reservasi.php (TIDY & PRO UI)
 * FUNGSI: Pusat Manajemen Reservasi Lengkap — KPI Summary, Unified Filter & Tab Bar,
 *         Pengurutan (Default ID 1 ASC), Bulk Actions, Live Slot Preview di Reschedule & Walk-in,
 *         Edit, Ubah Slot Waktu, Konfirmasi, Tandai Selesai, Batalkan, Hapus Permanen, Cetak Struk, Export CSV.
 */

require_once __DIR__ . '/../config/middleware.php';
requireAdmin();

$cabang_id = getAdminCabangId();
$cabangInfo = getCabangById($cabang_id);
$lapangan = getAllLapanganByCabang($cabang_id);
$branch_equipments = getEquipmentByCabang($cabang_id);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCsrfToken($_POST['csrf_token'] ?? '')) {
        setFlash('Token keamanan tidak valid!', 'error');
        redirect('admin/reservasi.php?' . http_build_query($_GET));
    }

    // 1. Bulk actions
    if (isset($_POST['bulk_submit'])) {
        $selectedIds = $_POST['selected_ids'] ?? [];
        $bulkAction = $_POST['bulk_action'] ?? '';
        $res = bulkActionReservasiAdmin($selectedIds, $cabang_id, $bulkAction);
        setFlash($res['message'], $res['success'] ? 'success' : 'error');
        redirect('admin/reservasi.php?' . http_build_query($_GET));
    }

    // 2. Cancel reservation with reason (pending or confirmed)
    if (isset($_POST['cancel_reservasi'])) {
        $rid = (int) ($_POST['reservasi_id'] ?? 0);
        $alasan = trim($_POST['alasan_cancel'] ?? '');
        $r = getReservasiById($rid);
        if ($r && (int) $r['cabang_id'] === (int) $cabang_id) {
            $catatan = $r['catatan'] ? $r['catatan'] . "\n" : '';
            $catatan .= "[DIBATALKAN ADMIN] " . ($alasan ?: 'Dibatalkan oleh admin');
            $db = getDB();
            $db->prepare("UPDATE reservasi SET catatan = ? WHERE id = ?")->execute([$catatan, $rid]);
            updateReservasiStatus($rid, 'cancelled');
            setFlash('Reservasi #' . $rid . ' berhasil dibatalkan. Slot jadwal & stok sewa (jika ada) telah dipulihkan.');
        } else {
            setFlash('Reservasi tidak ditemukan.', 'error');
        }
        redirect('admin/reservasi.php?' . http_build_query($_GET));
    }

    // 3. Mark reservation as completed
    if (isset($_POST['complete_reservasi'])) {
        $rid = (int) ($_POST['reservasi_id'] ?? 0);
        $r = getReservasiById($rid);
        if ($r && (int) $r['cabang_id'] === (int) $cabang_id && $r['status'] === 'confirmed') {
            updateReservasiStatus($rid, 'completed');
            setFlash('Reservasi #' . $rid . ' ditandai Selesai dan peralatan sewa (jika ada) telah dikembalikan.');
        } else {
            setFlash('Reservasi tidak valid untuk diselesaikan.', 'error');
        }
        redirect('admin/reservasi.php?' . http_build_query($_GET));
    }

    // 4. Edit full reservation OR reschedule slot
    if (isset($_POST['edit_reservasi']) || isset($_POST['reschedule_reservasi'])) {
        $rid = (int) ($_POST['reservasi_id'] ?? 0);
        $data = [
            'lapangan_id' => $_POST['lapangan_id'] ?? null,
            'tanggal' => $_POST['tanggal'] ?? null,
            'waktu_mulai' => $_POST['waktu_mulai'] ?? null,
            'durasi_jam' => $_POST['durasi_jam'] ?? null,
            'auto_calc_price' => !empty($_POST['auto_calc_price']),
            'total_harga' => $_POST['total_harga'] ?? null,
            'status' => $_POST['status'] ?? null,
            'payment_status' => $_POST['payment_status'] ?? null,
            'total_dibayar' => $_POST['total_dibayar'] ?? null,
            'catatan' => $_POST['catatan'] ?? null,
        ];
        $data = array_filter($data, function ($v) {
            return $v !== null;
        });
        if (!empty($_POST['auto_calc_price'])) {
            $data['auto_calc_price'] = true;
        }

        $res = updateReservasiAdmin($rid, $cabang_id, $data, $_SESSION['user_id']);
        setFlash($res['message'], $res['success'] ? 'success' : 'error');
        redirect('admin/reservasi.php?' . http_build_query($_GET));
    }

    // 5. Delete reservation permanently
    if (isset($_POST['delete_reservasi'])) {
        $rid = (int) ($_POST['reservasi_id'] ?? 0);
        $res = deleteReservasiAdmin($rid, $cabang_id);
        setFlash($res['message'], $res['success'] ? 'success' : 'error');
        redirect('admin/reservasi.php?' . http_build_query($_GET));
    }

    // 6. Manual booking (walk-in) with multi-slot schedule selection
    if (isset($_POST['manual_booking'])) {
        $nama = trim($_POST['nama_pelanggan'] ?? '');
        $telp = trim($_POST['no_telepon'] ?? '');
        $lap_id = (int) ($_POST['lapangan_id'] ?? 0);
        $tgl = $_POST['tanggal'] ?? '';
        $dur = max(1, min(6, (int) ($_POST['durasi'] ?? 0)));
        $cat = trim($_POST['catatan'] ?? '');
        $initStatus = $_POST['initial_status'] ?? 'confirmed';
        $initPay = $_POST['initial_payment'] ?? 'paid';

        $rawSlots = $_POST['waktu_slots'] ?? [];
        if (!is_array($rawSlots) || empty($rawSlots)) {
            if (!empty($_POST['waktu_mulai'])) {
                $rawSlots = [$_POST['waktu_mulai']];
            } else {
                $rawSlots = [];
            }
        }

        $cleanSlotsMap = [];
        foreach ($rawSlots as $st) {
            if (preg_match('/^([01]?\d|2[0-3]):00(?::00)?$/', trim((string) $st), $m)) {
                $h = (int) $m[1];
                $cleanSlotsMap[$h] = sprintf('%02d:00:00', $h);
            }
        }
        ksort($cleanSlotsMap);
        $selectedSlots = array_values($cleanSlotsMap);

        $rental_items = [];
        if (isset($_POST['rental_qty']) && is_array($_POST['rental_qty'])) {
            foreach ($_POST['rental_qty'] as $equip_id => $qty) {
                $qty = (int) $qty;
                if ($qty > 0) {
                    $rental_items[] = [
                        'equipment_id' => (int) $equip_id,
                        'quantity' => $qty
                    ];
                }
            }
        }

        if ($nama && $telp && $lap_id && $tgl && !empty($selectedSlots) && count($selectedSlots) === $dur) {
            $result = createManualReservasi($_SESSION['user_id'], $cabang_id, $nama, $telp, $lap_id, $tgl, $selectedSlots, $dur, $cat, $rental_items, $initStatus, $initPay);
            if ($result) {
                $kodeRes = formatReservasiCode($result);
                setFlash('Walk-in booking berhasil! Kode: ' . $kodeRes . (!empty($rental_items) ? ' (Termasuk sewa peralatan)' : ''));
            } else {
                setFlash('Slot waktu tidak tersedia, tidak aktif, atau stok peralatan tidak mencukupi!', 'error');
            }
        } elseif ($dur > 0 && count($selectedSlots) !== $dur) {
            setFlash('Jumlah slot jadwal yang dipilih (' . count($selectedSlots) . ') harus sama dengan Durasi Bermain (' . $dur . ' Jam)!', 'error');
        } else {
            setFlash('Lengkapi semua field wajib dan pilih slot jadwal!', 'error');
        }
        redirect('admin/reservasi.php');
    }
}

// Sorting parameters (Default: Mulai dari ID 1 ASC)
$sort_by = $_GET['sort'] ?? 'id';
$sort_dir = strtoupper($_GET['dir'] ?? 'ASC');
if (!in_array($sort_dir, ['ASC', 'DESC'])) {
    $sort_dir = 'ASC';
}

$status_filter = $_GET['status'] ?? '';
$tanggal_filter = $_GET['tanggal'] ?? '';
$lapangan_filter = $_GET['lapangan'] ?? '';
$search_filter = trim($_GET['q'] ?? '');
$page = max(1, (int) ($_GET['page'] ?? 1));

// CSV Export
if (isset($_GET['export']) && $_GET['export'] === 'csv') {
    $data = getReservasiForExport($cabang_id, $_GET['dari'] ?? '', $_GET['sampai'] ?? '', $status_filter, $lapangan_filter, $sort_by, $sort_dir, $search_filter);
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename=reservasi_export_' . date('Ymd_His') . '.csv');
    $out = fopen('php://output', 'w');
    fprintf($out, chr(0xEF) . chr(0xBB) . chr(0xBF));
    fputcsv($out, ['Kode Reservasi', 'Pelanggan', 'No. Telepon', 'Lapangan', 'Tanggal', 'Jam Mulai', 'Jam Selesai', 'Durasi', 'Total Harga', 'Status', 'Status Bayar', 'Dibuat']);
    foreach ($data as $row) {
        fputcsv($out, array_values($row));
    }
    fclose($out);
    exit;
}

$stats = getReservasiStatsByCabang($cabang_id);
$paginasi = getReservasiByCabangPaginated($cabang_id, $status_filter, $tanggal_filter, $lapangan_filter, $page, 10, $sort_by, $sort_dir, $search_filter);
$slotsMap = getReservasiSlotsMap(array_column($paginasi['data'], 'id'));

$currentFilters = array_filter([
    'status' => $status_filter,
    'tanggal' => $tanggal_filter,
    'lapangan' => $lapangan_filter,
    'q' => $search_filter,
]);

if (!function_exists('getSortUrl')) {
    function getSortUrl($column, $currentSort, $currentDir, $filters)
    {
        if ($currentSort === $column) {
            $nextDir = (strtoupper($currentDir) === 'ASC') ? 'DESC' : 'ASC';
        } else {
            $nextDir = 'ASC';
        }
        $params = array_merge($filters, ['sort' => $column, 'dir' => $nextDir, 'page' => 1]);
        return '?' . http_build_query($params);
    }
}

if (!function_exists('getSortIcon')) {
    function getSortIcon($column, $currentSort, $currentDir)
    {
        if ($currentSort !== $column) {
            return '<i class="bi bi-arrow-down-up sort-icon-muted"></i>';
        }
        if (strtoupper($currentDir) === 'ASC') {
            return '<i class="bi bi-arrow-up-short sort-icon-active"></i>';
        }
        return '<i class="bi bi-arrow-down-short sort-icon-active"></i>';
    }
}

$title = 'Data Reservasi - Admin';
$active_page = 'reservasi';
require_once __DIR__ . '/../includes/header.php';
?>

<style>
    /* Compact Section Spacing */
    .res-panel {
        background: #ffffff;
        border-radius: 16px;
        padding: 20px 22px;
        margin-bottom: 18px;
        border: 1px solid #E2E8F0;
        box-shadow: 0 2px 10px rgba(15, 23, 42, 0.03);
    }

    /* Unified Toolbar Header: Status Tabs + Quick Date Pills */
    .res-toolbar-top {
        display: flex;
        justify-content: space-between;
        align-items: center;
        flex-wrap: wrap;
        gap: 12px;
        padding-bottom: 16px;
        border-bottom: 1px solid #F1F5F9;
        margin-bottom: 16px;
    }

    .res-tabs {
        display: flex;
        gap: 6px;
        flex-wrap: wrap;
    }

    .res-tab {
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

    .res-tab:hover {
        background: #E2E8F0;
        color: #0F172A;
    }

    .res-tab.active {
        background: var(--gradient-primary, linear-gradient(135deg, #E11D48, #BE123C));
        color: #ffffff;
        box-shadow: 0 3px 10px rgba(225, 29, 72, 0.22);
    }

    .res-tab .tab-cnt {
        font-size: 0.74rem;
        padding: 1px 7px;
        border-radius: 999px;
        background: rgba(15, 23, 42, 0.08);
    }

    .res-tab.active .tab-cnt {
        background: rgba(255, 255, 255, 0.22);
        color: #ffffff;
    }

    .quick-date-group {
        display: inline-flex;
        align-items: center;
        background: #F1F5F9;
        padding: 3px;
        border-radius: 10px;
        gap: 2px;
    }

    .qd-pill {
        padding: 5px 12px;
        border-radius: 8px;
        font-size: 0.8rem;
        font-weight: 600;
        color: #64748B;
        text-decoration: none;
        transition: all 0.15s;
    }

    .qd-pill:hover { color: #0F172A; }
    .qd-pill.active {
        background: #ffffff;
        color: #0F172A;
        box-shadow: 0 1px 4px rgba(0, 0, 0, 0.08);
    }

    /* Aligned 5-Column Filter Grid */
    .res-filter-grid {
        display: grid;
        grid-template-columns: 1.3fr 1fr 1fr 1.2fr auto;
        gap: 12px;
        align-items: end;
    }

    .res-filter-grid .form-group {
        margin-bottom: 0;
    }

    .res-filter-grid label {
        font-size: 0.78rem;
        font-weight: 600;
        color: #64748B;
        margin-bottom: 5px;
        display: flex;
        align-items: center;
        gap: 5px;
    }

    .res-filter-grid input,
    .res-filter-grid select {
        height: 40px;
        padding: 0 12px;
        font-size: 0.88rem;
        border: 1px solid #CBD5E1;
        border-radius: 10px;
        background: #FAFBFC;
        width: 100%;
    }

    .res-filter-grid input:focus,
    .res-filter-grid select:focus {
        border-color: var(--primary, #E11D48);
        background: #ffffff;
        outline: none;
    }

    .input-icon-wrap {
        position: relative;
    }
    .input-icon-wrap i {
        position: absolute;
        left: 12px;
        top: 50%;
        transform: translateY(-50%);
        color: #94A3B8;
        font-size: 0.88rem;
        pointer-events: none;
    }
    .input-icon-wrap input {
        padding-left: 34px;
    }

    @media (max-width: 1024px) {
        .res-filter-grid {
            grid-template-columns: repeat(2, 1fr);
        }
    }
    @media (max-width: 600px) {
        .res-filter-grid {
            grid-template-columns: 1fr;
        }
    }

    /* Table Refinements */
    .res-table-card {
        background: #ffffff;
        border-radius: 16px;
        border: 1px solid #E2E8F0;
        box-shadow: 0 2px 10px rgba(15, 23, 42, 0.03);
        overflow: visible;
    }

    .res-table-wrap {
        overflow-x: auto;
        border-radius: 16px;
    }

    @media (min-width: 1100px) {
        .res-table-wrap {
            overflow: visible;
        }
    }

    .res-table {
        width: 100%;
        border-collapse: collapse;
    }

    .res-table th {
        background: #F8FAFC;
        padding: 13px 14px;
        font-size: 0.74rem;
        font-weight: 700;
        text-transform: uppercase;
        letter-spacing: 0.5px;
        color: #64748B;
        border-bottom: 1px solid #E2E8F0;
        text-align: left;
        white-space: nowrap;
    }

    .res-table th:first-child { border-top-left-radius: 16px; }
    .res-table th:last-child { border-top-right-radius: 16px; text-align: right; }

    .res-table td {
        padding: 13px 14px;
        border-bottom: 1px solid #F1F5F9;
        vertical-align: middle;
        font-size: 0.88rem;
        color: #1E293B;
    }

    .res-table tbody tr:hover { background: #F8FAFC; }
    .res-table tbody tr:last-child td { border-bottom: none; }

    .sort-header {
        color: inherit;
        text-decoration: none;
        display: inline-flex;
        align-items: center;
        gap: 3px;
        cursor: pointer;
        user-select: none;
    }
    .sort-header:hover { color: var(--primary, #E11D48); }
    .sort-icon-muted { font-size: 0.75rem; opacity: 0.35; }
    .sort-icon-active { font-size: 0.95rem; color: var(--primary, #E11D48); font-weight: 700; }

    .id-badge {
        display: inline-block;
        padding: 3px 8px;
        background: #F1F5F9;
        color: #0F172A;
        border-radius: 6px;
        font-weight: 700;
        font-size: 0.82rem;
    }

    .meta-tags-row {
        display: flex;
        flex-wrap: wrap;
        gap: 4px;
        margin-top: 4px;
    }
    .mini-tag {
        display: inline-flex;
        align-items: center;
        gap: 3px;
        font-size: 0.69rem;
        font-weight: 600;
        padding: 1px 6px;
        border-radius: 5px;
    }
    .mini-tag.equip { background: #E0F2FE; color: #0369A1; }
    .mini-tag.note { background: #FEF3C7; color: #92400E; }
    .mini-tag.timer { background: #FEE2E2; color: #991B1B; }

    .schedule-cell-court {
        font-weight: 700;
        color: #0F172A;
        font-size: 0.88rem;
        display: flex;
        align-items: center;
        gap: 5px;
    }
    .schedule-cell-meta {
        font-size: 0.8rem;
        color: #64748B;
        margin-top: 3px;
        display: flex;
        align-items: center;
        gap: 6px;
        flex-wrap: wrap;
    }
    .dur-chip {
        background: #F1F5F9;
        color: #334155;
        font-weight: 700;
        padding: 1px 6px;
        border-radius: 5px;
        font-size: 0.72rem;
    }

    .status-stack {
        display: flex;
        flex-direction: column;
        align-items: flex-start;
        gap: 4px;
    }
    .status-stack .badge {
        font-size: 0.68rem;
        padding: 3px 10px;
    }

    /* Clean Action Bar + Dropdown */
    .action-bar-tidy {
        display: inline-flex;
        align-items: center;
        justify-content: flex-end;
        gap: 5px;
        position: relative;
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
        text-decoration: none;
        background: #ffffff;
        color: #475569;
        transition: all 0.15s ease;
    }
    .btn-act:hover { transform: translateY(-1px); box-shadow: 0 2px 6px rgba(15, 23, 42, 0.1); }
    .act-view:hover { background: #F1F5F9; color: #0F172A; }
    .act-edit { background: #EFF6FF; color: #1D4ED8; border-color: #BFDBFE; }
    .act-edit:hover { background: #DBEAFE; }
    .act-confirm { background: #DCFCE7; color: #15803D; border-color: #BBF7D0; }
    .act-confirm:hover { background: #BBF7D0; }
    .act-complete { background: #FEF3C7; color: #B45309; border-color: #FDE68A; }
    .act-complete:hover { background: #FDE68A; }
    .act-more { background: #F8FAFC; color: #334155; border-color: #CBD5E1; }
    .act-more:hover { background: #E2E8F0; }

    .row-dropdown {
        position: relative;
        display: inline-block;
    }
    .row-dropdown-menu {
        display: none;
        position: absolute;
        right: 0;
        top: calc(100% + 4px);
        min-width: 190px;
        background: #ffffff;
        border: 1px solid #E2E8F0;
        border-radius: 12px;
        box-shadow: 0 10px 25px rgba(15, 23, 42, 0.15);
        z-index: 500;
        padding: 6px;
        text-align: left;
    }
    .row-dropdown-menu.drop-up {
        top: auto;
        bottom: calc(100% + 4px);
    }
    .row-dropdown-menu.open {
        display: block;
        animation: fadeIn 0.12s ease;
    }
    .dd-item {
        display: flex;
        align-items: center;
        gap: 8px;
        width: 100%;
        padding: 8px 10px;
        border: none;
        background: none;
        border-radius: 8px;
        font-size: 0.83rem;
        font-weight: 500;
        color: #334155;
        cursor: pointer;
        text-align: left;
        text-decoration: none;
    }
    .dd-item:hover { background: #F1F5F9; color: #0F172A; }
    .dd-item.danger { color: #DC2626; }
    .dd-item.danger:hover { background: #FEE2E2; color: #991B1B; }
    .dd-divider { height: 1px; background: #F1F5F9; margin: 4px 0; }

    /* Bulk Toolbar */
    .bulk-toolbar {
        display: none;
        align-items: center;
        justify-content: space-between;
        flex-wrap: wrap;
        gap: 12px;
        background: #0F172A;
        color: #ffffff;
        padding: 12px 18px;
        border-radius: 12px;
        margin-bottom: 14px;
    }
    .bulk-toolbar.visible { display: flex; }

    /* Modal Live Slots Preview */
    .live-slots-preview {
        display: grid;
        grid-template-columns: repeat(auto-fill, minmax(88px, 1fr));
        gap: 6px;
        margin-top: 8px;
        max-height: 155px;
        overflow-y: auto;
        padding: 8px;
        background: #F8FAFC;
        border: 1px solid #E2E8F0;
        border-radius: 10px;
    }
    .mini-slot-chip {
        padding: 6px 4px;
        border-radius: 8px;
        text-align: center;
        font-size: 0.75rem;
        font-weight: 700;
        cursor: pointer;
        border: 1px solid #CBD5E1;
        background: #fff;
        transition: all 0.15s;
    }
    .mini-slot-chip.avail { background: #DCFCE7; border-color: #86EFAC; color: #166534; }
    .mini-slot-chip.avail:hover { transform: scale(1.03); }
    .mini-slot-chip.selected { background: var(--primary, #E11D48); border-color: var(--primary, #E11D48); color: #fff; }
    .mini-slot-chip.booked { background: #FEE2E2; border-color: #FECACA; color: #991B1B; opacity: 0.6; cursor: not-allowed; }
    .mini-slot-chip.unavail { background: #E2E8F0; border-color: #CBD5E1; color: #64748B; opacity: 0.65; cursor: not-allowed; }

    /* Multi-slot Checkbox Picker for Walk-in Booking Modal */
    .wk-slots-grid {
        display: grid;
        grid-template-columns: repeat(auto-fill, minmax(112px, 1fr));
        gap: 7px;
        margin-top: 8px;
        max-height: 205px;
        overflow-y: auto;
        padding: 10px;
        background: #F8FAFC;
        border: 1px solid #E2E8F0;
        border-radius: 10px;
    }
    .wk-slot-check {
        position: relative;
        cursor: pointer;
        margin: 0;
        display: block;
    }
    .wk-slot-check input[type="checkbox"] {
        position: absolute;
        opacity: 0;
        width: 0;
        height: 0;
    }
    .wk-slot-inner {
        display: flex;
        flex-direction: column;
        align-items: center;
        justify-content: center;
        padding: 7px 6px;
        border-radius: 8px;
        border: 1.5px solid #86EFAC;
        background: #DCFCE7;
        color: #166534;
        text-align: center;
        font-size: 0.76rem;
        line-height: 1.3;
        transition: all 0.15s ease;
        user-select: none;
    }
    .wk-slot-check.avail:hover .wk-slot-inner {
        transform: translateY(-1px);
        box-shadow: 0 2px 6px rgba(22, 101, 52, 0.14);
    }
    .wk-slot-check input[type="checkbox"]:checked + .wk-slot-inner {
        background: var(--primary, #E11D48);
        border-color: var(--primary, #E11D48);
        color: #ffffff;
        box-shadow: 0 3px 10px rgba(225, 29, 72, 0.25);
    }
    .wk-slot-check.booked { cursor: not-allowed; }
    .wk-slot-check.booked .wk-slot-inner {
        background: #FEE2E2;
        border-color: #FECACA;
        color: #991B1B;
        opacity: 0.65;
    }
    .wk-slot-check.unavail { cursor: not-allowed; }
    .wk-slot-check.unavail .wk-slot-inner {
        background: #E2E8F0;
        border-color: #CBD5E1;
        color: #64748B;
        opacity: 0.65;
    }

    .receipt-box {
        border: 2px dashed #CBD5E1;
        border-radius: 14px;
        padding: 20px;
        background: #FAFBFC;
    }

    .table-footer-bar {
        padding: 14px 20px;
        border-top: 1px solid #F1F5F9;
        display: flex;
        justify-content: space-between;
        align-items: center;
        flex-wrap: wrap;
        gap: 10px;
    }
    .table-footer-bar .pagination { margin: 0; }
</style>

<div class="dashboard-layout">
    <?php require_once __DIR__ . '/../includes/sidebar_admin.php'; ?>

    <main class="main-content">
        <header class="page-header" style="margin-bottom:20px;">
            <div>
                <h1><i class="bi bi-calendar2-check-fill text-primary"></i> Manajemen Reservasi</h1>
                <p class="page-subtitle">
                    <?php echo htmlspecialchars($cabangInfo['nama'] ?? 'Cabang'); ?> ·
                    <strong><?php echo $paginasi['total']; ?></strong> data ditampilkan
                    <?php if ($stats['today_cnt'] > 0): ?>
                        · <span style="color:#0284C7; font-weight:600;"><i class="bi bi-calendar-event"></i> <?php echo (int) $stats['today_cnt']; ?> booking hari ini</span>
                    <?php endif; ?>
                </p>
            </div>
            <div style="display:flex; gap:8px; flex-wrap:wrap;">
                <button type="button" class="btn btn-gradient-primary btn-sm" onclick="openWalkinModal()">
                    <i class="bi bi-plus-circle-fill"></i> Walk-in Booking
                </button>
                <a href="?export=csv&status=<?php echo urlencode($status_filter); ?>&dari=<?php echo urlencode($tanggal_filter); ?>&lapangan=<?php echo urlencode($lapangan_filter); ?>&q=<?php echo urlencode($search_filter); ?>&sort=<?php echo urlencode($sort_by); ?>&dir=<?php echo urlencode($sort_dir); ?>"
                   class="btn btn-sm btn-secondary">
                    <i class="bi bi-download"></i> Export CSV
                </a>
            </div>
        </header>

        <!-- KPI Summary Strip -->
        <div class="stats-grid-4" style="margin-bottom:18px;">
            <div class="stat-widget-card">
                <div class="stat-widget-icon icon-blue"><i class="bi bi-calendar2-week-fill"></i></div>
                <div class="stat-widget-info">
                    <h4>Total Reservasi</h4>
                    <div class="stat-number"><?php echo (int) $stats['total']; ?> <small style="font-size:0.75rem; font-weight:500; color:#64748B;">(<?php echo (int) $stats['today_cnt']; ?> hari ini)</small></div>
                </div>
            </div>
            <div class="stat-widget-card" style="cursor:pointer;" onclick="window.location='?status=pending&sort=<?php echo urlencode($sort_by); ?>&dir=<?php echo urlencode($sort_dir); ?>'">
                <div class="stat-widget-icon icon-orange"><i class="bi bi-hourglass-split"></i></div>
                <div class="stat-widget-info">
                    <h4>Menunggu Konfirmasi</h4>
                    <div class="stat-number"><?php echo (int) $stats['pending_cnt']; ?></div>
                </div>
            </div>
            <div class="stat-widget-card" style="cursor:pointer;" onclick="window.location='?status=confirmed&sort=<?php echo urlencode($sort_by); ?>&dir=<?php echo urlencode($sort_dir); ?>'">
                <div class="stat-widget-icon icon-green"><i class="bi bi-check-circle-fill"></i></div>
                <div class="stat-widget-info">
                    <h4>Dikonfirmasi Aktif</h4>
                    <div class="stat-number"><?php echo (int) $stats['confirmed_cnt']; ?></div>
                </div>
            </div>
            <div class="stat-widget-card">
                <div class="stat-widget-icon icon-purple"><i class="bi bi-cash-stack"></i></div>
                <div class="stat-widget-info">
                    <h4>Pendapatan Terbayar</h4>
                    <div class="stat-number" style="font-size:1.2rem;"><?php echo formatRupiah($stats['paid_revenue']); ?></div>
                </div>
            </div>
        </div>

        <!-- Unified Tabs + Search & Filter Panel -->
        <div class="res-panel">
            <div class="res-toolbar-top">
                <div class="res-tabs">
                    <a href="?<?php echo http_build_query(array_filter(['tanggal' => $tanggal_filter, 'lapangan' => $lapangan_filter, 'q' => $search_filter, 'sort' => $sort_by, 'dir' => $sort_dir])); ?>"
                       class="res-tab <?php echo $status_filter === '' ? 'active' : ''; ?>">
                        Semua <span class="tab-cnt"><?php echo (int) $stats['total']; ?></span>
                    </a>
                    <a href="?<?php echo http_build_query(array_filter(['status' => 'pending', 'tanggal' => $tanggal_filter, 'lapangan' => $lapangan_filter, 'q' => $search_filter, 'sort' => $sort_by, 'dir' => $sort_dir])); ?>"
                       class="res-tab <?php echo $status_filter === 'pending' ? 'active' : ''; ?>">
                        <i class="bi bi-hourglass-split"></i> Menunggu <span class="tab-cnt"><?php echo (int) $stats['pending_cnt']; ?></span>
                    </a>
                    <a href="?<?php echo http_build_query(array_filter(['status' => 'confirmed', 'tanggal' => $tanggal_filter, 'lapangan' => $lapangan_filter, 'q' => $search_filter, 'sort' => $sort_by, 'dir' => $sort_dir])); ?>"
                       class="res-tab <?php echo $status_filter === 'confirmed' ? 'active' : ''; ?>">
                        <i class="bi bi-check-circle"></i> Dikonfirmasi <span class="tab-cnt"><?php echo (int) $stats['confirmed_cnt']; ?></span>
                    </a>
                    <a href="?<?php echo http_build_query(array_filter(['status' => 'completed', 'tanggal' => $tanggal_filter, 'lapangan' => $lapangan_filter, 'q' => $search_filter, 'sort' => $sort_by, 'dir' => $sort_dir])); ?>"
                       class="res-tab <?php echo $status_filter === 'completed' ? 'active' : ''; ?>">
                        <i class="bi bi-trophy"></i> Selesai <span class="tab-cnt"><?php echo (int) $stats['completed_cnt']; ?></span>
                    </a>
                    <a href="?<?php echo http_build_query(array_filter(['status' => 'cancelled', 'tanggal' => $tanggal_filter, 'lapangan' => $lapangan_filter, 'q' => $search_filter, 'sort' => $sort_by, 'dir' => $sort_dir])); ?>"
                       class="res-tab <?php echo $status_filter === 'cancelled' ? 'active' : ''; ?>">
                        <i class="bi bi-x-circle"></i> Dibatalkan <span class="tab-cnt"><?php echo (int) $stats['cancelled_cnt']; ?></span>
                    </a>
                </div>

                <div class="quick-date-group">
                    <a href="?<?php echo http_build_query(array_filter(['status' => $status_filter, 'lapangan' => $lapangan_filter, 'q' => $search_filter, 'sort' => $sort_by, 'dir' => $sort_dir])); ?>"
                       class="qd-pill <?php echo $tanggal_filter === '' ? 'active' : ''; ?>">Semua Tgl</a>
                    <a href="?<?php echo http_build_query(array_filter(['status' => $status_filter, 'tanggal' => date('Y-m-d'), 'lapangan' => $lapangan_filter, 'q' => $search_filter, 'sort' => $sort_by, 'dir' => $sort_dir])); ?>"
                       class="qd-pill <?php echo $tanggal_filter === date('Y-m-d') ? 'active' : ''; ?>">Hari Ini</a>
                    <a href="?<?php echo http_build_query(array_filter(['status' => $status_filter, 'tanggal' => date('Y-m-d', strtotime('+1 day')), 'lapangan' => $lapangan_filter, 'q' => $search_filter, 'sort' => $sort_by, 'dir' => $sort_dir])); ?>"
                       class="qd-pill <?php echo $tanggal_filter === date('Y-m-d', strtotime('+1 day')) ? 'active' : ''; ?>">Besok</a>
                </div>
            </div>

            <form method="GET" action="">
                <input type="hidden" name="status" value="<?php echo htmlspecialchars($status_filter); ?>">
                <input type="hidden" name="sort" value="<?php echo htmlspecialchars($sort_by); ?>">
                <input type="hidden" name="dir" value="<?php echo htmlspecialchars($sort_dir); ?>">

                <div class="res-filter-grid">
                    <div class="form-group">
                        <label><i class="bi bi-search"></i> Cari Kode / Pelanggan / HP</label>
                        <div class="input-icon-wrap">
                            <i class="bi bi-search"></i>
                            <input type="text" name="q" value="<?php echo htmlspecialchars($search_filter); ?>" placeholder="Contoh: HM-0001, Ahmad, 0812...">
                        </div>
                    </div>

                    <div class="form-group">
                        <label><i class="bi bi-calendar3"></i> Tanggal Main</label>
                        <input type="date" name="tanggal" value="<?php echo htmlspecialchars($tanggal_filter); ?>" onchange="this.form.submit()">
                    </div>

                    <div class="form-group">
                        <label><i class="bi bi-grid-3x3-gap"></i> Lapangan</label>
                        <select name="lapangan" onchange="this.form.submit()">
                            <option value="">Semua Lapangan</option>
                            <?php foreach ($lapangan as $l): ?>
                                <option value="<?php echo $l['id']; ?>" <?php echo $lapangan_filter == $l['id'] ? 'selected' : ''; ?>><?php echo htmlspecialchars($l['nama']); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="form-group">
                        <label><i class="bi bi-sort-down"></i> Urutkan Data</label>
                        <select name="sort_quick"
                            onchange="const v=this.value.split('|'); this.form.sort.value=v[0]; this.form.dir.value=v[1]; this.form.submit();">
                            <option value="id|ASC" <?php echo ($sort_by === 'id' && $sort_dir === 'ASC') ? 'selected' : ''; ?>>Kode: Urutan Awal (HM-0001)</option>
                            <option value="id|DESC" <?php echo ($sort_by === 'id' && $sort_dir === 'DESC') ? 'selected' : ''; ?>>Kode: Terbaru</option>
                            <option value="tanggal|ASC" <?php echo ($sort_by === 'tanggal' && $sort_dir === 'ASC') ? 'selected' : ''; ?>>Tanggal Main: Terdekat</option>
                            <option value="tanggal|DESC" <?php echo ($sort_by === 'tanggal' && $sort_dir === 'DESC') ? 'selected' : ''; ?>>Tanggal Main: Terjauh</option>
                            <option value="created_at|DESC" <?php echo ($sort_by === 'created_at' && $sort_dir === 'DESC') ? 'selected' : ''; ?>>Waktu Dibuat: Terbaru</option>
                            <option value="created_at|ASC" <?php echo ($sort_by === 'created_at' && $sort_dir === 'ASC') ? 'selected' : ''; ?>>Waktu Dibuat: Terlama</option>
                            <option value="user_nama|ASC" <?php echo ($sort_by === 'user_nama' && $sort_dir === 'ASC') ? 'selected' : ''; ?>>Pelanggan: A — Z</option>
                            <option value="user_nama|DESC" <?php echo ($sort_by === 'user_nama' && $sort_dir === 'DESC') ? 'selected' : ''; ?>>Pelanggan: Z — A</option>
                            <option value="total_harga|DESC" <?php echo ($sort_by === 'total_harga' && $sort_dir === 'DESC') ? 'selected' : ''; ?>>Total Biaya: Tertinggi</option>
                            <option value="total_harga|ASC" <?php echo ($sort_by === 'total_harga' && $sort_dir === 'ASC') ? 'selected' : ''; ?>>Total Biaya: Terendah</option>
                        </select>
                    </div>

                    <div class="form-group" style="display:flex; gap:6px;">
                        <button type="submit" class="btn btn-primary" style="height:40px; padding:0 16px;">
                            <i class="bi bi-funnel-fill"></i> Filter
                        </button>
                        <a href="<?php echo BASE_URL; ?>admin/reservasi.php" class="btn btn-secondary" style="height:40px; padding:0 12px; display:inline-flex; align-items:center;" title="Reset Filter &amp; Urutan">
                            <i class="bi bi-arrow-counterclockwise"></i>
                        </a>
                    </div>
                </div>
            </form>
        </div>

        <!-- Bulk Action Bar & Clean 7-Column Table -->
        <form method="POST" id="bulkForm">
            <?php echo csrfInput(); ?>
            <div class="bulk-toolbar" id="bulkToolbar">
                <div>
                    <i class="bi bi-check2-square"></i>
                    <strong id="bulkCount">0</strong> reservasi dipilih
                </div>
                <div style="display:flex; gap:8px; align-items:center; flex-wrap:wrap;">
                    <select name="bulk_action" id="bulkActionSelect" style="padding:7px 12px; border-radius:8px; border:none; font-size:0.85rem;">
                        <option value="">-- Pilih Aksi Massal --</option>
                        <option value="confirm">✓ Konfirmasi Terpilih</option>
                        <option value="complete">🏆 Tandai Selesai Terpilih</option>
                        <option value="cancel">✕ Batalkan Terpilih</option>
                        <option value="delete">🗑️ Hapus Permanen Terpilih</option>
                    </select>
                    <button type="submit" name="bulk_submit" value="1" class="btn btn-sm btn-primary" onclick="return confirmBulkAction()">
                        <i class="bi bi-lightning-fill"></i> Jalankan
                    </button>
                </div>
            </div>

            <div class="res-table-card">
                <?php if (empty($paginasi['data'])): ?>
                    <div class="empty-state" style="padding:48px 20px;">
                        <i class="bi bi-calendar-x" style="font-size:2.8rem; color:#CBD5E1;"></i>
                        <p style="margin-top:8px;">Tidak ada data reservasi yang cocok dengan filter.</p>
                    </div>
                <?php else: ?>
                    <div class="res-table-wrap">
                        <table class="res-table">
                            <thead>
                                <tr>
                                    <th style="width:36px;">
                                        <input type="checkbox" id="selectAllRows" title="Pilih semua" onclick="toggleAllRows(this)">
                                    </th>
                                    <th style="width:50px; text-align:center;">No</th>
                                    <th style="width:120px;">
                                        <a href="<?php echo getSortUrl('id', $sort_by, $sort_dir, $currentFilters); ?>" class="sort-header">
                                            Kode <?php echo getSortIcon('id', $sort_by, $sort_dir); ?>
                                        </a>
                                    </th>
                                    <th>
                                        <a href="<?php echo getSortUrl('user_nama', $sort_by, $sort_dir, $currentFilters); ?>" class="sort-header">
                                            Pelanggan <?php echo getSortIcon('user_nama', $sort_by, $sort_dir); ?>
                                        </a>
                                    </th>
                                    <th>
                                        <a href="<?php echo getSortUrl('lapangan_nama', $sort_by, $sort_dir, $currentFilters); ?>" class="sort-header">
                                            Lapangan <?php echo getSortIcon('lapangan_nama', $sort_by, $sort_dir); ?>
                                        </a>
                                        <span style="opacity:0.4; margin:0 4px;">·</span>
                                        <a href="<?php echo getSortUrl('tanggal', $sort_by, $sort_dir, $currentFilters); ?>" class="sort-header">
                                            Jadwal <?php echo getSortIcon('tanggal', $sort_by, $sort_dir); ?>
                                        </a>
                                    </th>
                                    <th>
                                        <a href="<?php echo getSortUrl('total_harga', $sort_by, $sort_dir, $currentFilters); ?>" class="sort-header">
                                            Total <?php echo getSortIcon('total_harga', $sort_by, $sort_dir); ?>
                                        </a>
                                    </th>
                                    <th>
                                        <a href="<?php echo getSortUrl('status', $sort_by, $sort_dir, $currentFilters); ?>" class="sort-header">
                                            Status <?php echo getSortIcon('status', $sort_by, $sort_dir); ?>
                                        </a>
                                        <span style="opacity:0.4; margin:0 4px;">·</span>
                                        <a href="<?php echo getSortUrl('payment_status', $sort_by, $sort_dir, $currentFilters); ?>" class="sort-header">
                                            Bayar <?php echo getSortIcon('payment_status', $sort_by, $sort_dir); ?>
                                        </a>
                                    </th>
                                    <th style="text-align:right; width:150px;">Aksi</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php $rowTotal = count($paginasi['data']); ?>
                                <?php foreach ($paginasi['data'] as $idx => $r): ?>
                                    <?php
                                    $rowNum = (($paginasi['page'] - 1) * $paginasi['perPage']) + $idx + 1;
                                    $kodeRes = formatReservasiCode($r['id'], $r['kode_reservasi'] ?? null);
                                    $waktuRingkas = formatSlotsListSummary($slotsMap[$r['id']] ?? [], $r['waktu_mulai'], $r['waktu_selesai']);
                                    $rental = getRentalByBookingId($r['id']);
                                    $rentalItems = $rental ? getRentalDetailsWithEquipment($rental['rental_id']) : [];
                                    $payments = getPaymentsByReservasi($r['id']);
                                    $deadlineSec = getReservationPaymentDeadlineSeconds($r);
                                    $rWithExtras = $r;
                                    $rWithExtras['kode_reservasi'] = $kodeRes;
                                    $rWithExtras['waktu_ringkas'] = $waktuRingkas;
                                    $rWithExtras['rental_items'] = $rentalItems;
                                    $rWithExtras['payments'] = $payments;
                                    $rWithExtras['cabang_nama'] = $cabangInfo['nama'] ?? 'HM Badminton';
                                    $isBottomRow = ($rowTotal > 3 && $idx >= $rowTotal - 2);
                                    ?>
                                    <tr>
                                        <td>
                                            <input type="checkbox" class="row-check" name="selected_ids[]" value="<?php echo (int) $r['id']; ?>" onchange="updateBulkToolbar()">
                                        </td>
                                        <td style="text-align:center;"><strong><?php echo $rowNum; ?></strong></td>
                                        <td><?php echo renderReservasiCodeBadge($r['id'], $kodeRes); ?></td>
                                        <td>
                                            <div class="user-cell">
                                                <div class="user-avatar-sm"><?php echo strtoupper(substr($r['user_nama'], 0, 1)); ?></div>
                                                <div>
                                                    <div style="font-weight:600; color:#0F172A;"><?php echo htmlspecialchars($r['user_nama']); ?></div>
                                                    <small style="color:#64748B;"><i class="bi bi-telephone" style="font-size:0.7rem;"></i> <?php echo htmlspecialchars($r['no_telepon']); ?></small>
                                                    <?php if (!empty($rentalItems) || !empty(trim($r['catatan'] ?? '')) || $deadlineSec !== null): ?>
                                                        <div class="meta-tags-row">
                                                            <?php if (!empty($rentalItems)): ?>
                                                                <span class="mini-tag equip"><i class="bi bi-bag-check-fill"></i> <?php echo count($rentalItems); ?> alat</span>
                                                            <?php endif; ?>
                                                            <?php if (!empty(trim($r['catatan'] ?? ''))): ?>
                                                                <span class="mini-tag note" title="<?php echo htmlspecialchars($r['catatan']); ?>"><i class="bi bi-chat-left-text-fill"></i> Catatan</span>
                                                            <?php endif; ?>
                                                            <?php if ($deadlineSec !== null): ?>
                                                                <span class="mini-tag timer"><i class="bi bi-stopwatch-fill"></i> <?php echo sprintf('%02d:%02d', floor($deadlineSec/60), $deadlineSec%60); ?></span>
                                                            <?php endif; ?>
                                                        </div>
                                                    <?php endif; ?>
                                                </div>
                                            </div>
                                        </td>
                                        <td>
                                            <div class="schedule-cell-court">
                                                <i class="bi bi-geo-alt-fill text-primary" style="font-size:0.78rem;"></i>
                                                <?php echo htmlspecialchars($r['lapangan_nama']); ?>
                                            </div>
                                            <div class="schedule-cell-meta">
                                                <span><i class="bi bi-calendar3"></i> <?php echo getHariIndo($r['tanggal']); ?>, <?php echo formatTanggal($r['tanggal']); ?></span>
                                            </div>
                                            <div class="schedule-cell-meta">
                                                <span><i class="bi bi-clock"></i> <?php echo htmlspecialchars($waktuRingkas); ?></span>
                                                <span class="dur-chip"><?php echo (int) $r['durasi_jam']; ?> Jam</span>
                                            </div>
                                        </td>
                                        <td>
                                            <strong style="color:#0F172A;"><?php echo formatRupiah($r['total_harga']); ?></strong>
                                            <?php if ((int) ($r['total_dibayar'] ?? 0) > 0 && (int) $r['total_dibayar'] < (int) $r['total_harga']): ?>
                                                <small style="display:block; color:#64748B;">Terbayar: <?php echo formatRupiah($r['total_dibayar']); ?></small>
                                            <?php endif; ?>
                                        </td>
                                        <td>
                                            <div class="status-stack">
                                                <span class="badge <?php echo getStatusBadgeClass($r['status']); ?>"><?php echo getStatusLabel($r['status']); ?></span>
                                                <span class="badge <?php echo getPaymentStatusBadgeClass($r['payment_status']); ?>"><?php echo getPaymentStatusLabel($r['payment_status']); ?></span>
                                            </div>
                                        </td>
                                        <td style="text-align:right;">
                                            <div class="action-bar-tidy">
                                                <button type="button" class="btn-act act-view" title="Lihat Detail"
                                                    onclick='showDetail(<?php echo htmlspecialchars(json_encode($rWithExtras), ENT_QUOTES, "UTF-8"); ?>)'>
                                                    <i class="bi bi-eye-fill"></i>
                                                </button>

                                                <button type="button" class="btn-act act-edit" title="Edit Reservasi"
                                                    onclick='showEditModal(<?php echo htmlspecialchars(json_encode($r), ENT_QUOTES, "UTF-8"); ?>)'>
                                                    <i class="bi bi-pencil-square"></i>
                                                </button>

                                                <?php if ($r['status'] === 'pending'): ?>
                                                    <a href="<?php echo BASE_URL; ?>admin/konfirmasi.php?id=<?php echo $r['id']; ?>&action=confirm"
                                                       class="btn-act act-confirm" title="Konfirmasi Reservasi"
                                                       onclick="return confirm('Konfirmasi reservasi #<?php echo $r['id']; ?>?')">
                                                        <i class="bi bi-check-lg"></i>
                                                    </a>
                                                <?php elseif ($r['status'] === 'confirmed'): ?>
                                                    <button type="button" class="btn-act act-complete" title="Tandai Selesai"
                                                        onclick="submitComplete(<?php echo (int) $r['id']; ?>)">
                                                        <i class="bi bi-trophy-fill"></i>
                                                    </button>
                                                <?php endif; ?>

                                                <div class="row-dropdown">
                                                    <button type="button" class="btn-act act-more" title="Aksi Lainnya" onclick="toggleRowMenu(this, event)">
                                                        <i class="bi bi-three-dots-vertical"></i>
                                                    </button>
                                                    <div class="row-dropdown-menu <?php echo $isBottomRow ? 'drop-up' : ''; ?>">
                                                        <?php if (in_array($r['status'], ['pending', 'confirmed'])): ?>
                                                            <button type="button" class="dd-item"
                                                                onclick='closeAllRowMenus(); showRescheduleModal(<?php echo htmlspecialchars(json_encode($r), ENT_QUOTES, "UTF-8"); ?>)'>
                                                                <i class="bi bi-clock-history text-primary"></i> Ubah Slot Waktu
                                                            </button>
                                                        <?php endif; ?>

                                                        <button type="button" class="dd-item"
                                                            onclick='closeAllRowMenus(); showReceiptModal(<?php echo htmlspecialchars(json_encode($rWithExtras), ENT_QUOTES, "UTF-8"); ?>)'>
                                                            <i class="bi bi-printer-fill"></i> Cetak Struk
                                                        </button>

                                                        <?php if (in_array($r['status'], ['pending', 'confirmed'])): ?>
                                                            <div class="dd-divider"></div>
                                                            <button type="button" class="dd-item danger"
                                                                onclick='closeAllRowMenus(); showCancelModal(<?php echo (int) $r["id"]; ?>, <?php echo htmlspecialchars(json_encode($r["user_nama"]), ENT_QUOTES, "UTF-8"); ?>)'>
                                                                <i class="bi bi-x-circle-fill"></i> Batalkan Reservasi
                                                            </button>
                                                        <?php endif; ?>

                                                        <div class="dd-divider"></div>
                                                        <button type="button" class="dd-item danger"
                                                            onclick='closeAllRowMenus(); showDeleteModal(<?php echo (int) $r["id"]; ?>, <?php echo htmlspecialchars(json_encode($r["user_nama"]), ENT_QUOTES, "UTF-8"); ?>)'>
                                                            <i class="bi bi-trash3-fill"></i> Hapus Permanen
                                                        </button>
                                                    </div>
                                                </div>
                                            </div>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>

                    <div class="table-footer-bar">
                        <small style="color:#64748B;">
                            Menampilkan <strong><?php echo count($paginasi['data']); ?></strong> dari <strong><?php echo $paginasi['total']; ?></strong> reservasi
                            (Urutan: <strong><?php echo strtoupper($sort_by . ' ' . $sort_dir); ?></strong>)
                        </small>
                        <?php
                        $filterParams = http_build_query(array_filter([
                            'status' => $status_filter,
                            'tanggal' => $tanggal_filter,
                            'lapangan' => $lapangan_filter,
                            'q' => $search_filter,
                            'sort' => $sort_by,
                            'dir' => $sort_dir
                        ]));
                        echo renderPagination($paginasi, BASE_URL . 'admin/reservasi.php?' . $filterParams);
                        ?>
                    </div>
                <?php endif; ?>
            </div>
        </form>
    </main>
</div>

<!-- Hidden Single Complete Form -->
<form method="POST" id="singleCompleteForm" style="display:none;">
    <?php echo csrfInput(); ?>
    <input type="hidden" name="reservasi_id" id="sc_reservasi_id">
    <input type="hidden" name="complete_reservasi" value="1">
</form>

<!-- Detail Modal -->
<div id="detailModal" class="modal-overlay" style="display:none;">
    <div class="modal-box modal-lg">
        <h3><i class="bi bi-file-earmark-text-fill text-primary"></i> Detail Lengkap Reservasi</h3>
        <div class="detail-grid" id="detailContent"></div>
        <div class="modal-actions">
            <button type="button" class="btn btn-secondary" onclick="closeModal('detailModal')">Tutup</button>
        </div>
    </div>
</div>

<!-- Printable Receipt Modal -->
<div id="receiptModal" class="modal-overlay" style="display:none;">
    <div class="modal-box">
        <div class="receipt-box" id="receiptContent"></div>
        <div class="modal-actions no-print">
            <button type="button" class="btn btn-secondary" onclick="closeModal('receiptModal')">Tutup</button>
            <button type="button" class="btn btn-primary" onclick="printReceiptArea()"><i class="bi bi-printer-fill"></i> Cetak Struk</button>
        </div>
    </div>
</div>

<!-- Edit Full Reservation Modal -->
<div id="editModal" class="modal-overlay" style="display:none;">
    <div class="modal-box modal-lg">
        <h3><i class="bi bi-pencil-square text-primary"></i> Edit Reservasi <span id="edit_title_id"></span></h3>
        <p id="edit_customer_info" style="color:#64748B; font-size:0.9rem; margin-bottom:14px;"></p>
        <form method="POST">
            <?php echo csrfInput(); ?>
            <input type="hidden" name="reservasi_id" id="edit_res_id">
            <div class="form-row">
                <div class="form-group">
                    <label>Lapangan</label>
                    <select name="lapangan_id" id="edit_lapangan_id" required>
                        <?php foreach ($lapangan as $l): ?>
                            <option value="<?php echo $l['id']; ?>"><?php echo htmlspecialchars($l['nama']); ?> (<?php echo $l['status']; ?>)</option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="form-group">
                    <label>Tanggal Main</label>
                    <input type="date" name="tanggal" id="edit_tanggal" required>
                </div>
            </div>
            <div class="form-row">
                <div class="form-group">
                    <label>Waktu Mulai</label>
                    <select name="waktu_mulai" id="edit_waktu_mulai" required>
                        <?php for ($i = 0; $i <= 23; $i++): ?>
                            <option value="<?php echo sprintf('%02d:00:00', $i); ?>"><?php echo sprintf('%02d:00', $i); ?></option>
                        <?php endfor; ?>
                    </select>
                </div>
                <div class="form-group">
                    <label>Durasi (Jam)</label>
                    <select name="durasi_jam" id="edit_durasi_jam" required>
                        <?php for ($d = 1; $d <= 6; $d++): ?>
                            <option value="<?php echo $d; ?>"><?php echo $d; ?> Jam</option>
                        <?php endfor; ?>
                    </select>
                </div>
            </div>
            <div class="form-row">
                <div class="form-group">
                    <label>Status Reservasi</label>
                    <select name="status" id="edit_status" required>
                        <option value="pending">⏳ Menunggu (Pending)</option>
                        <option value="confirmed">✅ Dikonfirmasi (Confirmed)</option>
                        <option value="completed">🏆 Selesai (Completed)</option>
                        <option value="cancelled">❌ Dibatalkan (Cancelled)</option>
                    </select>
                </div>
                <div class="form-group">
                    <label>Status Pembayaran</label>
                    <select name="payment_status" id="edit_payment_status" required>
                        <option value="unpaid">Belum Bayar (Unpaid)</option>
                        <option value="dp_paid">DP Dibayar (DP Paid)</option>
                        <option value="paid">Lunas (Paid)</option>
                    </select>
                </div>
            </div>
            <div class="form-row">
                <div class="form-group">
                    <label>Total Harga (Rp)</label>
                    <input type="number" name="total_harga" id="edit_total_harga" min="0" required>
                </div>
                <div class="form-group">
                    <label>Total Sudah Dibayar (Rp)</label>
                    <input type="number" name="total_dibayar" id="edit_total_dibayar" min="0" required>
                </div>
            </div>
            <div class="form-group" style="background:#F8FAFC; border:1px solid #E2E8F0; padding:10px 12px; border-radius:8px;">
                <label style="display:flex; align-items:center; gap:8px; cursor:pointer; margin:0; font-weight:600;">
                    <input type="checkbox" name="auto_calc_price" value="1">
                    Hitung ulang Total Harga otomatis dari tarif jadwal lapangan + biaya sewa peralatan
                </label>
            </div>
            <div class="form-group">
                <label>Catatan</label>
                <textarea name="catatan" id="edit_catatan" rows="2"></textarea>
            </div>
            <div class="modal-actions">
                <button type="button" class="btn btn-secondary" onclick="closeModal('editModal')">Batal</button>
                <button type="submit" name="edit_reservasi" value="1" class="btn btn-primary"><i class="bi bi-save-fill"></i> Simpan Perubahan</button>
            </div>
        </form>
    </div>
</div>

<!-- Quick Reschedule / Ubah Slot Waktu Modal with Live Slot Preview -->
<div id="rescheduleModal" class="modal-overlay" style="display:none;">
    <div class="modal-box modal-lg">
        <h3><i class="bi bi-clock-history text-primary"></i> Ubah Slot Waktu Reservasi <span id="rs_title_id"></span></h3>
        <p id="rs_info" style="color:#64748B; font-size:0.9rem; margin-bottom:14px;"></p>
        <form method="POST">
            <?php echo csrfInput(); ?>
            <input type="hidden" name="reservasi_id" id="rs_res_id">
            <div class="form-row">
                <div class="form-group">
                    <label>Lapangan Tujuan</label>
                    <select name="lapangan_id" id="rs_lapangan_id" required onchange="loadModalSlots('rs')">
                        <?php foreach ($lapangan as $l): ?>
                            <option value="<?php echo $l['id']; ?>"><?php echo htmlspecialchars($l['nama']); ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="form-group">
                    <label>Tanggal Baru</label>
                    <input type="date" name="tanggal" id="rs_tanggal" required onchange="loadModalSlots('rs')">
                </div>
            </div>
            <div class="form-row">
                <div class="form-group">
                    <label>Waktu Mulai Baru</label>
                    <select name="waktu_mulai" id="rs_waktu_mulai" required>
                        <?php for ($i = 0; $i <= 23; $i++): ?>
                            <option value="<?php echo sprintf('%02d:00:00', $i); ?>"><?php echo sprintf('%02d:00', $i); ?></option>
                        <?php endfor; ?>
                    </select>
                </div>
                <div class="form-group">
                    <label>Durasi (Jam)</label>
                    <select name="durasi_jam" id="rs_durasi_jam" required onchange="loadModalSlots('rs')">
                        <?php for ($d = 1; $d <= 6; $d++): ?>
                            <option value="<?php echo $d; ?>"><?php echo $d; ?> Jam</option>
                        <?php endfor; ?>
                    </select>
                </div>
            </div>

            <div class="form-group">
                <label><i class="bi bi-broadcast"></i> Ketersediaan Slot Live (Klik slot hijau untuk memilih)</label>
                <div id="rs_slots_preview" class="live-slots-preview"></div>
            </div>

            <div class="form-group" style="background:#EFF6FF; border:1px solid #BFDBFE; padding:10px 12px; border-radius:8px;">
                <label style="display:flex; align-items:center; gap:8px; cursor:pointer; margin:0; font-weight:600; color:#1E40AF;">
                    <input type="checkbox" name="auto_calc_price" value="1" checked>
                    Sesuaikan Total Harga otomatis mengikuti tarif jadwal baru
                </label>
            </div>
            <div class="modal-actions">
                <button type="button" class="btn btn-secondary" onclick="closeModal('rescheduleModal')">Batal</button>
                <button type="submit" name="reschedule_reservasi" value="1" class="btn btn-primary"><i class="bi bi-check2-circle"></i> Simpan Slot Baru</button>
            </div>
        </form>
    </div>
</div>

<!-- Cancel Modal -->
<div id="cancelModal" class="modal-overlay" style="display:none;">
    <div class="modal-box">
        <h3><i class="bi bi-x-circle-fill text-danger"></i> Batalkan Reservasi</h3>
        <p id="cancelInfo"></p>
        <form method="POST">
            <?php echo csrfInput(); ?>
            <input type="hidden" name="reservasi_id" id="cancel_id">
            <div class="form-group">
                <label>Alasan Pembatalan <span class="required">*</span></label>
                <textarea name="alasan_cancel" rows="3" required placeholder="Masukkan alasan pembatalan..."></textarea>
            </div>
            <div class="modal-actions">
                <button type="button" class="btn btn-secondary" onclick="closeModal('cancelModal')">Batal</button>
                <button type="submit" name="cancel_reservasi" value="1" class="btn btn-danger"><i class="bi bi-x-lg"></i> Ya, Batalkan</button>
            </div>
        </form>
    </div>
</div>

<!-- Delete Modal -->
<div id="deleteModal" class="modal-overlay" style="display:none;">
    <div class="modal-box">
        <h3><i class="bi bi-trash3-fill text-danger"></i> Hapus Reservasi Permanen</h3>
        <p id="deleteInfo" style="margin-bottom:12px;"></p>
        <div style="background:#FEF2F2; border:1px solid #FECACA; padding:10px 12px; border-radius:8px; margin-bottom:14px; font-size:0.88rem; color:#991B1B;">
            <i class="bi bi-exclamation-triangle-fill"></i> Menghapus reservasi akan menghapus data pembayaran &amp; sewa peralatan terkait, membebaskan slot jadwal, serta memulihkan stok alat.
        </div>
        <form method="POST">
            <?php echo csrfInput(); ?>
            <input type="hidden" name="reservasi_id" id="delete_id">
            <div class="modal-actions">
                <button type="button" class="btn btn-secondary" onclick="closeModal('deleteModal')">Batal</button>
                <button type="submit" name="delete_reservasi" value="1" class="btn btn-danger"><i class="bi bi-trash3"></i> Hapus Permanen</button>
            </div>
        </form>
    </div>
</div>

<!-- Manual Walk-In Booking Modal -->
<div id="manualModal" class="modal-overlay" style="display:none;">
    <div class="modal-box modal-lg">
        <h3><i class="bi bi-plus-circle-fill text-success"></i> Walk-in Booking Baru</h3>
        <form method="POST" id="manualBookingForm">
            <?php echo csrfInput(); ?>
            <div class="form-row">
                <div class="form-group"><label>Nama Pelanggan</label><input type="text" name="nama_pelanggan" required placeholder="Contoh: Budi Santoso"></div>
                <div class="form-group"><label>No. Telepon / WhatsApp</label><input type="tel" name="no_telepon" required placeholder="0812..."></div>
            </div>
            <div class="form-row">
                <div class="form-group">
                    <label>Lapangan</label>
                    <select name="lapangan_id" id="wk_lapangan_id" required onchange="loadWalkinMultiSlots()">
                        <?php foreach ($lapangan as $l): ?>
                            <option value="<?php echo $l['id']; ?>"><?php echo htmlspecialchars($l['nama']); ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="form-group">
                    <label>Tanggal</label>
                    <input type="date" name="tanggal" id="wk_tanggal" required value="<?php echo date('Y-m-d'); ?>" min="<?php echo date('Y-m-d'); ?>" onchange="loadWalkinMultiSlots()">
                </div>
            </div>
            <div class="form-group">
                <label>Durasi Bermain <span class="required">*</span></label>
                <select name="durasi" id="wk_durasi_jam" required onchange="onWalkinDurationChange()">
                    <option value="1">1 Jam (Pilih 1 Slot)</option>
                    <option value="2" selected>2 Jam (Pilih 2 Slot)</option>
                    <option value="3">3 Jam (Pilih 3 Slot)</option>
                    <option value="4">4 Jam (Pilih 4 Slot)</option>
                    <option value="5">5 Jam (Pilih 5 Slot)</option>
                    <option value="6">6 Jam (Pilih 6 Slot)</option>
                </select>
            </div>

            <div class="form-group">
                <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:8px;">
                    <label style="margin:0;"><i class="bi bi-broadcast"></i> Pilih Jadwal (Per Jam) — Pilih <strong id="wk_target_durasi">2</strong> slot (boleh jam berbeda)</label>
                    <span id="wk_slot_counter" class="badge badge-pending" style="font-size:0.78rem;">Dipilih: 0 / 2 Jam</span>
                </div>
                <div id="wk_slot_notice" style="display:none; margin-top:8px; padding:8px 12px; border-radius:8px; background:#FEF3C7; border:1px solid #FDE68A; color:#92400E; font-size:0.82rem; font-weight:600;"></div>
                <div id="wk_slots_preview" class="wk-slots-grid"></div>
            </div>

            <div class="form-row">
                <div class="form-group">
                    <label>Status Awal Reservasi</label>
                    <select name="initial_status">
                        <option value="confirmed" selected>✅ Langsung Dikonfirmasi</option>
                        <option value="pending">⏳ Menunggu (Pending)</option>
                    </select>
                </div>
                <div class="form-group">
                    <label>Status Pembayaran Awal</label>
                    <select name="initial_payment">
                        <option value="paid" selected>💵 Lunas Tunai/Transfer</option>
                        <option value="unpaid">🕒 Belum Dibayar</option>
                    </select>
                </div>
            </div>

            <?php if (!empty($branch_equipments)): ?>
                <div class="form-group" style="margin-top:8px;">
                    <label><i class="bi bi-bag-plus"></i> Sewa Peralatan (Opsional)</label>
                    <div style="background:#F8FAFC; border:1px solid #E2E8F0; border-radius:10px; padding:10px 12px; max-height:160px; overflow-y:auto;">
                        <?php foreach ($branch_equipments as $beq): ?>
                            <?php if ($beq['available_stock'] > 0 && $beq['equipment_status'] === 'Available'): ?>
                                <div style="display:flex; justify-content:space-between; align-items:center; padding:6px 0; border-bottom:1px dashed #E2E8F0;">
                                    <div>
                                        <strong style="font-size:0.88rem;"><?php echo htmlspecialchars($beq['equipment_name']); ?></strong>
                                        <small style="display:block; color:#64748B; font-size:0.78rem;"><?php echo formatRupiah($beq['rental_price_per_session']); ?> · Sisa: <?php echo $beq['available_stock']; ?></small>
                                    </div>
                                    <div>
                                        <input type="number" class="wk-equip-qty" data-price="<?php echo (int) $beq['rental_price_per_session']; ?>"
                                            name="rental_qty[<?php echo $beq['equipment_id']; ?>]" min="0"
                                            max="<?php echo $beq['available_stock']; ?>" value="0" onchange="updateWalkinEstimate()"
                                            style="width:65px; padding:4px 8px; font-size:0.9rem; border:1px solid #CBD5E1; border-radius:6px; text-align:center;">
                                    </div>
                                </div>
                            <?php endif; ?>
                        <?php endforeach; ?>
                    </div>
                </div>
            <?php endif; ?>

            <div style="background:#F0FDF4; border:1px solid #BBF7D0; border-radius:10px; padding:10px 14px; margin-bottom:14px; display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:8px;">
                <div>
                    <span style="font-size:0.88rem; color:#166534; font-weight:600; display:block;"><i class="bi bi-calculator"></i> Estimasi Total Tagihan:</span>
                    <small id="wk_selected_summary" style="color:#15803D; font-size:0.78rem;">Pilih slot jadwal</small>
                </div>
                <strong id="wk_total_estimate" style="font-size:1.1rem; color:#15803D;">Rp 0</strong>
            </div>

            <div class="form-group"><label>Catatan</label><textarea name="catatan" rows="2" placeholder="Opsional"></textarea></div>
            <div class="modal-actions">
                <button type="button" class="btn btn-secondary" onclick="closeModal('manualModal')">Batal</button>
                <button type="submit" name="manual_booking" value="1" class="btn btn-primary"><i class="bi bi-check-lg"></i> Simpan Walk-in Booking</button>
            </div>
        </form>
    </div>
</div>

<script>
    const CABANG_ID = <?php echo (int) $cabang_id; ?>;
    const API_JADWAL_URL = '<?php echo BASE_URL; ?>api/api_jadwal.php';
    let wkPromoRule = null;

    function closeAllRowMenus() {
        document.querySelectorAll('.row-dropdown-menu.open').forEach(m => m.classList.remove('open'));
    }

    function toggleRowMenu(btn, evt) {
        evt.stopPropagation();
        const menu = btn.nextElementSibling;
        const wasOpen = menu.classList.contains('open');
        closeAllRowMenus();
        if (!wasOpen) menu.classList.add('open');
    }

    document.addEventListener('click', closeAllRowMenus);

    function submitComplete(id) {
        if (!confirm('Tandai reservasi #' + id + ' Selesai dan pulihkan stok alat sewa?')) return;
        document.getElementById('sc_reservasi_id').value = id;
        document.getElementById('singleCompleteForm').submit();
    }

    function toggleAllRows(master) {
        document.querySelectorAll('.row-check').forEach(cb => { cb.checked = master.checked; });
        updateBulkToolbar();
    }

    function updateBulkToolbar() {
        const checked = document.querySelectorAll('.row-check:checked').length;
        const bar = document.getElementById('bulkToolbar');
        const cnt = document.getElementById('bulkCount');
        if (cnt) cnt.textContent = checked;
        if (bar) bar.classList.toggle('visible', checked > 0);
    }

    function confirmBulkAction() {
        const act = document.getElementById('bulkActionSelect').value;
        if (!act) {
            alert('Pilih aksi massal terlebih dahulu!');
            return false;
        }
        return confirm('Jalankan aksi "' + act.toUpperCase() + '" pada seluruh reservasi yang dipilih?');
    }

    function showDetail(r) {
        const fmt = v => 'Rp ' + Number(v || 0).toLocaleString('id-ID');
        let rentalHtml = '';
        if (r.rental_items && r.rental_items.length > 0) {
            const list = r.rental_items.map(i => `<li>${i.equipment_name} x${i.quantity} (${fmt(i.subtotal)}) — <em>${i.item_status || ''}</em></li>`).join('');
            rentalHtml = `<div class="detail-item" style="grid-column:1/-1;"><label>Peralatan Disewa</label><ul style="margin:4px 0 0 18px;">${list}</ul></div>`;
        }
        let payHtml = '';
        if (r.payments && r.payments.length > 0) {
            const plist = r.payments.map(p => `<li>#${p.id} · ${String(p.jenis).toUpperCase()} · ${fmt(p.jumlah)} · <strong>${String(p.status).toUpperCase()}</strong></li>`).join('');
            payHtml = `<div class="detail-item" style="grid-column:1/-1;"><label>Riwayat Pembayaran</label><ul style="margin:4px 0 0 18px;">${plist}</ul></div>`;
        }
        document.getElementById('detailContent').innerHTML = `
            <div class="detail-item"><label>Kode Reservasi</label><p><strong>${r.kode_reservasi || ('HM-' + String(r.id).padStart(4, '0'))}</strong></p></div>
            <div class="detail-item"><label>Pelanggan</label><p>${r.user_nama}</p></div>
            <div class="detail-item"><label>No. HP</label><p>${r.no_telepon}</p></div>
            <div class="detail-item"><label>Email</label><p>${r.user_email || '-'}</p></div>
            <div class="detail-item"><label>Lapangan</label><p>${r.lapangan_nama}</p></div>
            <div class="detail-item"><label>Tanggal Main</label><p>${r.tanggal}</p></div>
            <div class="detail-item"><label>Waktu</label><p>${r.waktu_ringkas || (r.waktu_mulai.substring(0, 5) + ' - ' + r.waktu_selesai.substring(0, 5))} (${r.durasi_jam} jam)</p></div>
            <div class="detail-item"><label>Total Tagihan</label><p><strong>${fmt(r.total_harga)}</strong></p></div>
            <div class="detail-item"><label>Status Reservasi</label><p>${String(r.status).toUpperCase()}</p></div>
            <div class="detail-item"><label>Status Bayar</label><p>${String(r.payment_status).toUpperCase()} (Terbayar: ${fmt(r.total_dibayar)})</p></div>
            ${rentalHtml}
            ${payHtml}
            ${r.catatan ? `<div class="detail-item" style="grid-column:1/-1;"><label>Catatan</label><p style="white-space:pre-line;">${r.catatan}</p></div>` : ''}
        `;
        document.getElementById('detailModal').style.display = 'flex';
    }

    function showReceiptModal(r) {
        const fmt = v => 'Rp ' + Number(v || 0).toLocaleString('id-ID');
        let equipRows = '';
        if (r.rental_items && r.rental_items.length > 0) {
            equipRows = '<hr style="border:none;border-top:1px dashed #CBD5E1;margin:10px 0;"><div style="font-size:0.85rem;font-weight:700;margin-bottom:4px;">Sewa Peralatan:</div>';
            r.rental_items.forEach(i => {
                equipRows += `<div style="display:flex;justify-content:space-between;font-size:0.84rem;"><span>${i.equipment_name} x${i.quantity}</span><span>${fmt(i.subtotal)}</span></div>`;
            });
        }
        document.getElementById('receiptContent').innerHTML = `
            <div style="text-align:center; margin-bottom:12px;">
                <h4 style="margin:0; color:#0F172A;">🏸 HM BADMINTON COURT</h4>
                <small style="color:#64748B;">${r.cabang_nama || 'Cabang'}</small><br>
                <strong style="font-size:0.9rem;">STRUK RESERVASI ${r.kode_reservasi || ('HM-' + String(r.id).padStart(4, '0'))}</strong>
            </div>
            <hr style="border:none;border-top:1px dashed #CBD5E1;margin:10px 0;">
            <div style="font-size:0.85rem; line-height:1.7;">
                <div><strong>Pelanggan:</strong> ${r.user_nama} (${r.no_telepon})</div>
                <div><strong>Lapangan:</strong> ${r.lapangan_nama}</div>
                <div><strong>Jadwal:</strong> ${r.tanggal} · ${r.waktu_ringkas || (r.waktu_mulai.substring(0,5) + ' - ' + r.waktu_selesai.substring(0,5))} (${r.durasi_jam} jam)</div>
                <div><strong>Status:</strong> ${String(r.status).toUpperCase()} · <strong>Bayar:</strong> ${String(r.payment_status).toUpperCase()}</div>
            </div>
            ${equipRows}
            <hr style="border:none;border-top:1px dashed #CBD5E1;margin:10px 0;">
            <div style="display:flex;justify-content:space-between;font-size:1rem;font-weight:800;color:#E11D48;">
                <span>TOTAL TAGIHAN</span>
                <span>${fmt(r.total_harga)}</span>
            </div>
        `;
        document.getElementById('receiptModal').style.display = 'flex';
    }

    function printReceiptArea() {
        const content = document.getElementById('receiptContent').innerHTML;
        const w = window.open('', '_blank', 'width=420,height=600');
        w.document.write('<html><head><title>Struk Reservasi</title><style>body{font-family:sans-serif;padding:20px;}</style></head><body>' + content + '<script>window.print();window.close();<\/script></body></html>');
        w.document.close();
    }

    function showEditModal(r) {
        document.getElementById('edit_res_id').value = r.id;
        document.getElementById('edit_title_id').textContent = r.kode_reservasi || ('HM-' + String(r.id).padStart(4, '0'));
        document.getElementById('edit_customer_info').textContent = 'Pelanggan: ' + r.user_nama + ' (' + r.no_telepon + ')';
        document.getElementById('edit_lapangan_id').value = r.lapangan_id;
        document.getElementById('edit_tanggal').value = r.tanggal;
        document.getElementById('edit_waktu_mulai').value = r.waktu_mulai;
        document.getElementById('edit_durasi_jam').value = r.durasi_jam;
        document.getElementById('edit_status').value = r.status;
        document.getElementById('edit_payment_status').value = r.payment_status;
        document.getElementById('edit_total_harga').value = r.total_harga;
        document.getElementById('edit_total_dibayar').value = r.total_dibayar || 0;
        document.getElementById('edit_catatan').value = r.catatan || '';
        document.getElementById('editModal').style.display = 'flex';
    }

    function showRescheduleModal(r) {
        document.getElementById('rs_res_id').value = r.id;
        document.getElementById('rs_title_id').textContent = r.kode_reservasi || ('HM-' + String(r.id).padStart(4, '0'));
        document.getElementById('rs_info').textContent =
            'Pelanggan: ' + r.user_nama + ' · Jadwal saat ini: ' + r.lapangan_nama + ' (' + r.tanggal + ' ' + r.waktu_mulai.substring(0,5) + '-' + r.waktu_selesai.substring(0,5) + ')';
        document.getElementById('rs_lapangan_id').value = r.lapangan_id;
        document.getElementById('rs_tanggal').value = r.tanggal;
        document.getElementById('rs_waktu_mulai').value = r.waktu_mulai;
        document.getElementById('rs_durasi_jam').value = r.durasi_jam;
        document.getElementById('rescheduleModal').style.display = 'flex';
        loadModalSlots('rs');
    }

    function openWalkinModal() {
        document.getElementById('manualModal').style.display = 'flex';
        showWalkinNotice('');
        loadWalkinMultiSlots();
    }

    function getWalkinTargetDurasi() {
        return Math.max(1, parseInt(document.getElementById('wk_durasi_jam')?.value || '1', 10) || 1);
    }

    function showWalkinNotice(msg) {
        const el = document.getElementById('wk_slot_notice');
        if (!el) return;
        if (!msg) {
            el.style.display = 'none';
            el.textContent = '';
        } else {
            el.style.display = 'block';
            el.textContent = msg;
        }
    }

    function onWalkinDurationChange() {
        showWalkinNotice('');
        loadWalkinMultiSlots();
    }

    function loadWalkinMultiSlots() {
        const lapId = document.getElementById('wk_lapangan_id')?.value;
        const tanggal = document.getElementById('wk_tanggal')?.value;
        const targetDurasi = getWalkinTargetDurasi();
        const boxEl = document.getElementById('wk_slots_preview');
        if (!lapId || !tanggal || !boxEl) return;

        const prevChecked = Array.from(boxEl.querySelectorAll('input[name="waktu_slots[]"]:checked')).map(c => c.value);
        boxEl.innerHTML = '<span style="grid-column:1/-1; color:#64748B; font-size:0.8rem;">⏳ Memuat ketersediaan jadwal per jam dari database...</span>';

        const params = new URLSearchParams({
            cabang_id: CABANG_ID,
            lapangan_id: lapId,
            tanggal: tanggal,
            durasi: 1,
            promo_durasi: targetDurasi
        });

        fetch(API_JADWAL_URL + '?' + params.toString(), { cache: 'no-store' })
            .then(r => r.json())
            .then(data => {
                if (data.status !== 'success') {
                    boxEl.innerHTML = '<span style="grid-column:1/-1; color:#DC2626; font-size:0.8rem;">Gagal memuat jadwal.</span>';
                    return;
                }
                wkPromoRule = data.special_promo || null;
                const slots = data.slots || [];
                if (slots.length === 0) {
                    boxEl.innerHTML = '<span style="grid-column:1/-1; color:#64748B; font-size:0.8rem;">Belum ada slot jam aktif pada lapangan ini.</span>';
                    updateWalkinEstimate();
                    return;
                }
                let restored = 0;
                let html = '';
                slots.forEach(slot => {
                    const canPick = !!slot.tersedia;
                    let cls = canPick ? 'avail' : (slot.booked_status ? 'booked' : 'unavail');
                    let checkedAttr = '';
                    if (canPick && prevChecked.includes(slot.waktu_mulai) && restored < targetDurasi) {
                        checkedAttr = 'checked';
                        restored++;
                    }
                    const disabledAttr = canPick ? '' : 'disabled';
                    const subTxt = canPick ? ('Rp ' + Number(slot.harga || 0).toLocaleString('id-ID')) : slot.reason;
                    html += `<label class="wk-slot-check ${cls}" title="${slot.reason}">
                        <input type="checkbox" name="waktu_slots[]" value="${slot.waktu_mulai}" data-harga="${slot.harga}" ${disabledAttr} ${checkedAttr} onchange="handleWalkinSlotChange(this)">
                        <span class="wk-slot-inner">
                            <strong>${slot.jam} - ${slot.jam_selesai}</strong>
                            <small>${subTxt}</small>
                        </span>
                    </label>`;
                });
                boxEl.innerHTML = html;
                updateWalkinEstimate();
            })
            .catch(() => {
                boxEl.innerHTML = '<span style="grid-column:1/-1; color:#DC2626; font-size:0.8rem;">Gangguan jaringan saat memuat slot.</span>';
            });
    }

    function handleWalkinSlotChange(cb) {
        const targetDurasi = getWalkinTargetDurasi();
        const checked = Array.from(document.querySelectorAll('#wk_slots_preview input[name="waktu_slots[]"]:checked'));
        if (cb.checked) {
            if (targetDurasi === 1) {
                checked.forEach(other => {
                    if (other !== cb) other.checked = false;
                });
                showWalkinNotice('');
            } else if (checked.length > targetDurasi) {
                cb.checked = false;
                showWalkinNotice('⚠️ Maksimal ' + targetDurasi + ' slot sesuai Durasi Bermain. Hapus salah satu pilihan atau tambah durasi.');
            } else {
                showWalkinNotice('');
            }
        } else {
            showWalkinNotice('');
        }
        updateWalkinEstimate();
    }

    function formatWalkinRangesSummary(checked) {
        if (!checked.length) return '';
        const sorted = Array.from(checked).sort((a, b) => a.value.localeCompare(b.value));
        const blocks = [];
        let curStart = null;
        let curEnd = null;
        sorted.forEach(inp => {
            const h = parseInt(inp.value.substring(0, 2), 10);
            const st = String(h).padStart(2, '0') + ':00';
            const en = String(h + 1).padStart(2, '0') + ':00';
            if (curStart === null) { curStart = st; curEnd = en; }
            else if (curEnd === st) { curEnd = en; }
            else { blocks.push(curStart + ' - ' + curEnd); curStart = st; curEnd = en; }
        });
        if (curStart !== null) blocks.push(curStart + ' - ' + curEnd);
        return blocks.join(', ');
    }

    function loadModalSlots(prefix) {
        const lapId = document.getElementById(prefix + '_lapangan_id').value;
        const tanggal = document.getElementById(prefix + '_tanggal').value;
        const durasi = document.getElementById(prefix + '_durasi_jam').value;
        const selectEl = document.getElementById(prefix + '_waktu_mulai');
        const boxEl = document.getElementById(prefix + '_slots_preview');
        if (!lapId || !tanggal || !boxEl) return;

        boxEl.innerHTML = '<span style="grid-column:1/-1; color:#64748B; font-size:0.8rem;">⏳ Memuat ketersediaan dari database...</span>';
        const params = new URLSearchParams({ cabang_id: CABANG_ID, lapangan_id: lapId, tanggal: tanggal, durasi: durasi });
        fetch(API_JADWAL_URL + '?' + params.toString(), { cache: 'no-store' })
            .then(r => r.json())
            .then(data => {
                if (data.status !== 'success') {
                    boxEl.innerHTML = '<span style="grid-column:1/-1; color:#DC2626; font-size:0.8rem;">Gagal memuat jadwal.</span>';
                    return;
                }
                let html = '';
                (data.slots || []).forEach(slot => {
                    const isSelected = selectEl.value === slot.waktu_mulai;
                    let cls = slot.can_start ? 'avail' : (slot.booked_status ? 'booked' : 'unavail');
                    if (isSelected && slot.can_start) cls = 'selected';
                    const clickAttr = slot.can_start ? `onclick="pickModalSlot('${prefix}', '${slot.waktu_mulai}')"` : '';
                    const rangeTxt = slot.display_range || slot.jam;
                    html += `<div class="mini-slot-chip ${cls}" ${clickAttr} title="${slot.start_reason}">${rangeTxt}<br><small style="font-weight:500;font-size:0.65rem;">${slot.can_start ? 'Tersedia' : slot.start_reason}</small></div>`;
                });
                boxEl.innerHTML = html;
            })
            .catch(() => {
                boxEl.innerHTML = '<span style="grid-column:1/-1; color:#DC2626; font-size:0.8rem;">Gangguan jaringan saat memuat slot.</span>';
            });
    }

    function pickModalSlot(prefix, timeVal) {
        document.getElementById(prefix + '_waktu_mulai').value = timeVal;
        loadModalSlots(prefix);
    }

    function updateWalkinEstimate() {
        const targetDurasi = getWalkinTargetDurasi();
        const checked = document.querySelectorAll('#wk_slots_preview input[name="waktu_slots[]"]:checked');
        const targetEl = document.getElementById('wk_target_durasi');
        if (targetEl) targetEl.textContent = targetDurasi;

        const counterEl = document.getElementById('wk_slot_counter');
        if (counterEl) {
            if (checked.length === targetDurasi) {
                counterEl.className = 'badge badge-confirmed';
                counterEl.textContent = '✅ Dipilih: ' + checked.length + ' / ' + targetDurasi + ' Jam Siap';
            } else {
                counterEl.className = 'badge badge-pending';
                counterEl.textContent = 'Dipilih: ' + checked.length + ' / ' + targetDurasi + ' Jam';
            }
        }

        let courtFee = 0;
        let promoApplied = false;
        checked.forEach(inp => {
            courtFee += parseInt(inp.getAttribute('data-harga') || '0', 10);
        });
        if (wkPromoRule && checked.length === parseInt(wkPromoRule.special_durasi || '0', 10)) {
            const pStart = wkPromoRule.jam_mulai;
            const pEnd = wkPromoRule.jam_selesai;
            if (Array.from(checked).every(inp => inp.value >= pStart && inp.value < pEnd) && parseInt(wkPromoRule.special_price || '0', 10) > 0) {
                courtFee = parseInt(wkPromoRule.special_price, 10);
                promoApplied = true;
            }
        }

        let eqFee = 0;
        document.querySelectorAll('.wk-equip-qty').forEach(inp => {
            eqFee += (parseInt(inp.value || '0', 10) * parseInt(inp.getAttribute('data-price') || '0', 10));
        });

        const sumText = formatWalkinRangesSummary(checked);
        const sumEl = document.getElementById('wk_selected_summary');
        if (sumEl) {
            sumEl.textContent = sumText ? (sumText + ' · ' + checked.length + '/' + targetDurasi + ' Jam' + (promoApplied ? ' (⭐ Special Promo)' : '')) : ('Pilih ' + targetDurasi + ' slot jadwal');
        }

        const estEl = document.getElementById('wk_total_estimate');
        if (estEl) estEl.textContent = 'Rp ' + Number(courtFee + eqFee).toLocaleString('id-ID');
    }

    document.getElementById('manualBookingForm')?.addEventListener('submit', function(e) {
        const targetDurasi = getWalkinTargetDurasi();
        const checkedCount = document.querySelectorAll('#wk_slots_preview input[name="waktu_slots[]"]:checked').length;
        if (checkedCount !== targetDurasi) {
            e.preventDefault();
            showWalkinNotice('⚠️ Pilih tepat ' + targetDurasi + ' slot jadwal sesuai Durasi Bermain (saat ini baru dipilih ' + checkedCount + ' slot).');
        }
    });

    function showCancelModal(id, nama) {
        document.getElementById('cancel_id').value = id;
        document.getElementById('cancelInfo').textContent = 'Batalkan reservasi #' + id + ' (' + nama + ')?';
        document.getElementById('cancelModal').style.display = 'flex';
    }

    function showDeleteModal(id, nama) {
        document.getElementById('delete_id').value = id;
        document.getElementById('deleteInfo').innerHTML = 'Apakah Anda yakin ingin menghapus permanen <strong>Reservasi #' + id + '</strong> atas nama <strong>' + nama + '</strong>?';
        document.getElementById('deleteModal').style.display = 'flex';
    }

    function closeModal(id) { document.getElementById(id).style.display = 'none'; }
</script>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
