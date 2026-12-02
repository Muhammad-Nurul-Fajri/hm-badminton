<?php
/**
 * FILE: admin/jadwal.php (PRO UPGRADE)
 * FUNGSI: Kelola Jadwal Lapangan Lengkap — Edit & Hapus Lapangan, Blokir/Edit/Hapus Slot Jam,
 *         Edit/Batalkan/Hapus Booking Langsung dari Grid Jadwal, serta Edit & Hapus Tanggal Diblokir.
 *         Tersinkronisasi 100% dengan Database dan /pelanggan/reservasi.php.
 */

require_once __DIR__ . '/../config/middleware.php';
requireAdmin();

$cabang_id = getAdminCabangId();
$cabang = getCabangById($cabang_id);
$tanggal = $_GET['tanggal'] ?? date('Y-m-d');
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $tanggal)) {
    $tanggal = date('Y-m-d');
}

// Handle POST Actions
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCsrfToken($_POST['csrf_token'] ?? '')) {
        setFlash('Token keamanan tidak valid!', 'error');
        redirect('admin/jadwal.php?tanggal=' . urlencode($tanggal));
    }

    // --- A. LAPANGAN (COURT) CRUD ---
    if (isset($_POST['add_court'])) {
        $nama = trim($_POST['nama'] ?? '');
        $tipe = $_POST['tipe'] ?? 'indoor';
        if ($nama !== '' && in_array($tipe, ['indoor', 'outdoor'])) {
            addLapangan($cabang_id, $nama, $tipe);
            setFlash('Lapangan "' . $nama . '" berhasil ditambahkan dan disinkronkan ke halaman reservasi pelanggan!');
        } else {
            setFlash('Nama lapangan wajib diisi.', 'error');
        }
        redirect('admin/jadwal.php?tanggal=' . urlencode($tanggal));
    }

    if (isset($_POST['edit_court'])) {
        $court_id = (int) ($_POST['lapangan_id'] ?? 0);
        $nama = trim($_POST['nama'] ?? '');
        $tipe = $_POST['tipe'] ?? 'indoor';
        $status = $_POST['status'] ?? 'tersedia';
        $res = updateLapanganAdmin($court_id, $cabang_id, $nama, $tipe, $status);
        setFlash($res['message'], $res['success'] ? 'success' : 'error');
        redirect('admin/jadwal.php?tanggal=' . urlencode($tanggal));
    }

    if (isset($_POST['delete_court'])) {
        $court_id = (int) ($_POST['lapangan_id'] ?? 0);
        $res = deleteLapanganAdmin($court_id, $cabang_id);
        setFlash($res['message'], $res['success'] ? 'success' : 'error');
        redirect('admin/jadwal.php?tanggal=' . urlencode($tanggal));
    }

    // --- B. BLOCKED DATES CRUD ---
    if (isset($_POST['block_date'])) {
        $block_tanggal = $_POST['block_tanggal'] ?? '';
        $alasan = trim($_POST['alasan'] ?? '');
        if ($block_tanggal && $alasan) {
            if (addBlockedDate($cabang_id, $block_tanggal, $alasan, $_SESSION['user_id'])) {
                setFlash('Tanggal ' . formatTanggal($block_tanggal) . ' berhasil diblokir.');
            } else {
                setFlash('Tanggal sudah diblokir sebelumnya.', 'error');
            }
        }
        redirect('admin/jadwal.php?tanggal=' . urlencode($tanggal));
    }

    if (isset($_POST['edit_blocked_date'])) {
        $id = (int) ($_POST['blocked_date_id'] ?? 0);
        $new_tgl = $_POST['block_tanggal'] ?? '';
        $alasan = trim($_POST['alasan'] ?? '');
        $res = updateBlockedDate($id, $cabang_id, $new_tgl, $alasan);
        setFlash($res['message'], $res['success'] ? 'success' : 'error');
        redirect('admin/jadwal.php?tanggal=' . urlencode($tanggal));
    }

    if (isset($_POST['delete_blocked_date'])) {
        $id = (int) ($_POST['blocked_date_id'] ?? 0);
        if (deleteBlockedDate($id, $cabang_id)) {
            setFlash('Blokir tanggal berhasil dihapus. Jadwal kembali terbuka di halaman pelanggan.');
        } else {
            setFlash('Gagal menghapus blokir tanggal.', 'error');
        }
        redirect('admin/jadwal.php?tanggal=' . urlencode($tanggal));
    }

    // --- C. BLOCKED HOURLY SLOTS CRUD ---
    if (isset($_POST['add_blocked_slot'])) {
        $lap_id = (int) ($_POST['lapangan_id'] ?? 0);
        $slot_tgl = $_POST['tanggal'] ?? $tanggal;
        $waktu_mulai = $_POST['waktu_mulai'] ?? '';
        $durasi = (int) ($_POST['durasi'] ?? 1);
        $alasan = trim($_POST['alasan'] ?? 'Ditutup / Perawatan');
        $res = addBlockedSlot($cabang_id, $lap_id, $slot_tgl, $waktu_mulai, $durasi, $alasan, $_SESSION['user_id']);
        setFlash($res['message'], $res['success'] ? 'success' : 'error');
        redirect('admin/jadwal.php?tanggal=' . urlencode($slot_tgl));
    }

    if (isset($_POST['edit_blocked_slot'])) {
        $id = (int) ($_POST['block_id'] ?? 0);
        $lap_id = (int) ($_POST['lapangan_id'] ?? 0);
        $slot_tgl = $_POST['tanggal'] ?? $tanggal;
        $waktu_mulai = $_POST['waktu_mulai'] ?? '';
        $durasi = (int) ($_POST['durasi'] ?? 1);
        $alasan = trim($_POST['alasan'] ?? 'Ditutup / Perawatan');
        $res = updateBlockedSlot($id, $cabang_id, $lap_id, $slot_tgl, $waktu_mulai, $durasi, $alasan);
        setFlash($res['message'], $res['success'] ? 'success' : 'error');
        redirect('admin/jadwal.php?tanggal=' . urlencode($slot_tgl));
    }

    if (isset($_POST['delete_blocked_slot'])) {
        $id = (int) ($_POST['block_id'] ?? 0);
        if (deleteBlockedSlot($id, $cabang_id)) {
            setFlash('Blokir slot waktu berhasil dihapus! Slot kini tersedia kembali untuk pelanggan.');
        } else {
            setFlash('Gagal menghapus blokir slot.', 'error');
        }
        redirect('admin/jadwal.php?tanggal=' . urlencode($tanggal));
    }

    // --- D. QUICK BOOKING OR EDIT/CANCEL/DELETE BOOKED SLOT ---
    if (isset($_POST['quick_book_slot'])) {
        $nama = trim($_POST['nama_pelanggan'] ?? '');
        $telp = trim($_POST['no_telepon'] ?? '');
        $lap_id = (int) ($_POST['lapangan_id'] ?? 0);
        $slot_tgl = $_POST['tanggal'] ?? $tanggal;
        $waktu = $_POST['waktu_mulai'] ?? '';
        $dur = (int) ($_POST['durasi'] ?? 1);
        $cat = trim($_POST['catatan'] ?? '');
        if ($nama && $telp && $lap_id && $slot_tgl && $waktu && $dur) {
            $rid = createManualReservasi($_SESSION['user_id'], $cabang_id, $nama, $telp, $lap_id, $slot_tgl, $waktu, $dur, $cat);
            if ($rid) {
                setFlash('Booking jadwal berhasil dibuat (#ID ' . $rid . ') dan langsung tampil di halaman pelanggan.');
            } else {
                setFlash('Slot waktu tidak tersedia atau melewati jam 24:00!', 'error');
            }
        } else {
            setFlash('Lengkapi nama dan nomor HP pelanggan.', 'error');
        }
        redirect('admin/jadwal.php?tanggal=' . urlencode($slot_tgl));
    }

    if (isset($_POST['edit_booked_slot'])) {
        $rid = (int) ($_POST['reservasi_id'] ?? 0);
        $res = updateReservasiAdmin($rid, $cabang_id, [
            'lapangan_id' => $_POST['lapangan_id'] ?? null,
            'tanggal' => $_POST['tanggal'] ?? null,
            'waktu_mulai' => $_POST['waktu_mulai'] ?? null,
            'durasi_jam' => $_POST['durasi_jam'] ?? null,
            'status' => $_POST['status'] ?? null,
            'auto_calc_price' => !empty($_POST['auto_calc_price']),
            'catatan' => $_POST['catatan'] ?? null,
        ], $_SESSION['user_id']);
        setFlash($res['message'], $res['success'] ? 'success' : 'error');
        redirect('admin/jadwal.php?tanggal=' . urlencode($_POST['tanggal'] ?? $tanggal));
    }

    if (isset($_POST['delete_booked_slot'])) {
        $rid = (int) ($_POST['reservasi_id'] ?? 0);
        $res = deleteReservasiAdmin($rid, $cabang_id);
        setFlash($res['message'], $res['success'] ? 'success' : 'error');
        redirect('admin/jadwal.php?tanggal=' . urlencode($tanggal));
    }

    // --- E. HOURLY SCHEDULE SLOTS ADD / DELETE / RESET ---
    if (isset($_POST['add_hourly_slot'])) {
        $targetLap = $_POST['lapangan_id'] ?? 'all';
        $jamMulai = $_POST['jam_mulai'] ?? '';
        $res = addHourlyScheduleSlot($cabang_id, $targetLap, $jamMulai);
        setFlash($res['message'], $res['success'] ? 'success' : 'error');
        redirect('admin/jadwal.php?tanggal=' . urlencode($tanggal));
    }

    if (isset($_POST['delete_hourly_slot'])) {
        $slotId = (int) ($_POST['slot_id'] ?? 0);
        $res = deleteHourlyScheduleSlot($slotId, $cabang_id);
        setFlash($res['message'], $res['success'] ? 'success' : 'error');
        redirect('admin/jadwal.php?tanggal=' . urlencode($tanggal));
    }

    if (isset($_POST['reset_hourly_slots'])) {
        $targetLap = !empty($_POST['lapangan_id']) ? (int) $_POST['lapangan_id'] : null;
        $res = resetDefaultHourlySlots($cabang_id, $targetLap);
        setFlash($res['message'], $res['success'] ? 'success' : 'error');
        redirect('admin/jadwal.php?tanggal=' . urlencode($tanggal));
    }
}

// Legacy GET actions preserved for quick toggles
if (isset($_GET['unblock'])) {
    deleteBlockedDate((int) $_GET['unblock'], $cabang_id);
    setFlash('Blokir tanggal berhasil dihapus.');
    redirect('admin/jadwal.php?tanggal=' . urlencode($tanggal));
}

if (isset($_GET['toggle_court'])) {
    $court_id = (int) $_GET['toggle_court'];
    $new_status = $_GET['court_status'] ?? 'tersedia';
    if (in_array($new_status, ['tersedia', 'perawatan', 'tidak_aktif'])) {
        $db = getDB();
        $db->prepare("UPDATE lapangan SET status = ? WHERE id = ? AND cabang_id = ?")->execute([$new_status, $court_id, $cabang_id]);
        setFlash('Status lapangan diperbarui.');
    }
    redirect('admin/jadwal.php?tanggal=' . urlencode($tanggal));
}

$lapangan = getAllLapanganByCabang($cabang_id);
$dateBlocked = isDateBlocked($cabang_id, $tanggal);
$blockedDates = getBlockedDates($cabang_id);
$blockedSlotsAll = getBlockedSlots($cabang_id);

// Get schedule data per active court
$jadwalData = [];
foreach ($lapangan as $l) {
    if ($l['status'] === 'tersedia') {
        $jadwalData[$l['id']] = getJadwalTersedia($l['id'], $tanggal, $cabang_id, 1);
    }
}

$title = 'Kelola Jadwal Lapangan - Admin';
$active_page = 'jadwal';
require_once __DIR__ . '/../includes/header.php';
?>

<style>
    .jadwal-admin-slot {
        cursor: pointer;
        border: 2px solid transparent;
        user-select: none;
        position: relative;
    }
    .jadwal-admin-slot:hover {
        transform: translateY(-2px);
        box-shadow: 0 4px 12px rgba(15, 23, 42, 0.12);
    }
    .jadwal-admin-slot.blocked-admin {
        background: #FEF3C7;
        color: #92400E;
        border-color: #FCD34D;
    }
    .jadwal-admin-slot.past-slot {
        background: #F1F5F9;
        color: #64748B;
        border-color: #CBD5E1;
        opacity: 0.72;
    }
    .jadwal-admin-slot .slot-sub {
        display: block;
        font-size: 0.65rem;
        margin-top: 3px;
        opacity: 0.85;
        white-space: nowrap;
        overflow: hidden;
        text-overflow: ellipsis;
    }
    .court-actions-row {
        display: flex;
        gap: 6px;
        justify-content: center;
        flex-wrap: wrap;
        margin-top: 12px;
    }
    .legend-dot.blocked-dot { background: #FEF3C7; border: 2px solid #F59E0B; }
    .legend-dot.past-dot { background: #E2E8F0; border: 2px solid #94A3B8; }
    .action-bar-tidy {
        display: inline-flex;
        gap: 5px;
        align-items: center;
    }
    .btn-act {
        width: 30px;
        height: 30px;
        padding: 0;
        border-radius: 8px;
        display: inline-flex;
        align-items: center;
        justify-content: center;
        border: 1px solid #E2E8F0;
        cursor: pointer;
        background: #fff;
        color: #475569;
        transition: all 0.15s;
    }
    .btn-act:hover { transform: translateY(-1px); }
    .act-edit { background: #EFF6FF; color: #1D4ED8; border-color: #BFDBFE; }
    .act-delete { background: #FEE2E2; color: #991B1B; border-color: #FECACA; }
    .slot-del-btn {
        position: absolute;
        top: 5px;
        right: 5px;
        width: 22px;
        height: 22px;
        border-radius: 6px;
        border: 1px solid rgba(220, 38, 38, 0.25);
        background: rgba(254, 226, 226, 0.92);
        color: #B91C1C;
        font-size: 0.72rem;
        display: inline-flex;
        align-items: center;
        justify-content: center;
        cursor: pointer;
        padding: 0;
        transition: all 0.15s ease;
        z-index: 2;
    }
    .slot-del-btn:hover {
        background: #DC2626;
        color: #FFFFFF;
        border-color: #DC2626;
        transform: scale(1.08);
    }
    .court-slot-header {
        display: flex;
        align-items: center;
        justify-content: space-between;
        flex-wrap: wrap;
        gap: 8px;
        margin-bottom: 10px;
    }
    .court-slot-header h3 { margin: 0; }
</style>

<div class="dashboard-layout">
    <?php require_once __DIR__ . '/../includes/sidebar_admin.php'; ?>

    <main class="main-content">
        <header class="page-header">
            <div>
                <h1><i class="bi bi-calendar-range-fill text-primary"></i> Kelola Jadwal &amp; Lapangan</h1>
                <p class="page-subtitle"><?php echo htmlspecialchars($cabang['nama']); ?> · Kelola ketersediaan lapangan, edit/hapus slot jadwal, dan tanggal diblokir (tersinkronisasi ke halaman pelanggan).</p>
            </div>
            <div style="display:flex; gap:8px; flex-wrap:wrap;">
                <button type="button" class="btn btn-sm btn-secondary" onclick="openModal('addBlockedSlotModal')">
                    <i class="bi bi-slash-circle"></i> Blokir Slot Jam
                </button>
                <button type="button" class="btn btn-gradient-primary btn-sm" onclick="openModal('addCourtModal')">
                    <i class="bi bi-plus-circle-fill"></i> Tambah Lapangan
                </button>
            </div>
        </header>

        <!-- Date Selector -->
        <div class="content-section">
            <form method="GET" action="" class="filter-form">
                <div class="form-row">
                    <div class="form-group">
                        <label><i class="bi bi-calendar3"></i> Pilih Tanggal</label>
                        <input type="date" name="tanggal" value="<?php echo htmlspecialchars($tanggal); ?>" onchange="this.form.submit()">
                    </div>
                    <div class="form-group">
                        <label><i class="bi bi-building"></i> Cabang</label>
                        <input type="text" disabled value="<?php echo htmlspecialchars($cabang['nama']); ?>">
                    </div>
                    <div class="form-group">
                        <label><i class="bi bi-info-circle"></i> Status Hari</label>
                        <?php if ($dateBlocked): ?>
                            <span class="badge badge-cancelled" style="font-size:0.95em;padding:10px 16px;">🚫 DIBLOKIR PENUH</span>
                        <?php else: ?>
                            <span class="badge badge-confirmed" style="font-size:0.95em;padding:10px 16px;">✅ BUKA</span>
                        <?php endif; ?>
                    </div>
                </div>
            </form>
        </div>

        <!-- Date Navigation Strip -->
        <div class="content-section">
            <div class="date-nav">
                <?php for ($d = -3; $d <= 3; $d++):
                    $navDate = date('Y-m-d', strtotime("$tanggal $d days"));
                    $isToday = $navDate === date('Y-m-d');
                    $isActive = $navDate === $tanggal;
                    $isBlk = isDateBlocked($cabang_id, $navDate);
                ?>
                <a href="?tanggal=<?php echo $navDate; ?>" class="date-nav-item <?php echo $isActive ? 'active' : ''; ?> <?php echo $isBlk ? 'blocked' : ''; ?>">
                    <span class="date-nav-day"><?php echo getHariIndo($navDate); ?></span>
                    <span class="date-nav-num"><?php echo date('d', strtotime($navDate)); ?></span>
                    <span class="date-nav-month"><?php echo date('M', strtotime($navDate)); ?></span>
                    <?php if ($isToday): ?><span class="date-today-badge">Hari ini</span><?php endif; ?>
                </a>
                <?php endfor; ?>
            </div>
        </div>

        <!-- Court Management Cards (with Edit & Delete) -->
        <div class="content-section">
            <div class="section-header">
                <h2><i class="bi bi-grid-3x3-gap-fill text-primary"></i> Kelola Status &amp; Data Lapangan</h2>
                <span class="badge badge-info"><?php echo count($lapangan); ?> lapangan</span>
            </div>
            <div class="court-status-grid">
                <?php foreach ($lapangan as $l): ?>
                <div class="court-status-card <?php echo $l['status']; ?>">
                    <h4><?php echo htmlspecialchars($l['nama']); ?></h4>
                    <small style="display:block; color:#64748B; margin-bottom:6px;"><?php echo ucfirst($l['tipe']); ?> Court</small>
                    <span class="badge badge-<?php echo $l['status'] === 'tersedia' ? 'confirmed' : ($l['status'] === 'perawatan' ? 'pending' : 'cancelled'); ?>">
                        <?php echo ucfirst(str_replace('_', ' ', $l['status'])); ?>
                    </span>
                    <div class="court-actions-row">
                        <button type="button" class="btn-act act-edit" title="Edit Lapangan"
                            onclick='showEditCourtModal(<?php echo htmlspecialchars(json_encode($l), ENT_QUOTES, "UTF-8"); ?>)'>
                            <i class="bi bi-pencil-square"></i>
                        </button>
                        <?php if ($l['status'] === 'tersedia'): ?>
                            <a href="?tanggal=<?php echo urlencode($tanggal); ?>&toggle_court=<?php echo $l['id']; ?>&court_status=perawatan"
                               class="btn btn-sm btn-secondary" title="Set ke Perawatan" onclick="return confirm('Set <?php echo addslashes($l['nama']); ?> ke status perawatan?')">
                                <i class="bi bi-wrench"></i> Perawatan
                            </a>
                        <?php else: ?>
                            <a href="?tanggal=<?php echo urlencode($tanggal); ?>&toggle_court=<?php echo $l['id']; ?>&court_status=tersedia"
                               class="btn btn-sm btn-success" title="Aktifkan Kembali" onclick="return confirm('Aktifkan <?php echo addslashes($l['nama']); ?> kembali?')">
                                <i class="bi bi-check-lg"></i> Aktifkan
                            </a>
                        <?php endif; ?>
                        <button type="button" class="btn-act act-delete" title="Hapus Lapangan"
                            onclick='showDeleteCourtModal(<?php echo (int) $l["id"]; ?>, <?php echo htmlspecialchars(json_encode($l["nama"]), ENT_QUOTES, "UTF-8"); ?>)'>
                            <i class="bi bi-trash3-fill"></i>
                        </button>
                    </div>
                </div>
                <?php endforeach; ?>
            </div>
        </div>

        <!-- Interactive Schedule Grid (Click any slot to Book/Block/Edit/Delete) -->
        <?php if (!$dateBlocked): ?>
        <div class="content-section">
            <div class="section-header" style="margin-bottom:12px; display:flex; align-items:flex-start; justify-content:space-between; flex-wrap:wrap; gap:12px;">
                <div>
                    <h2 style="margin-bottom:4px;"><i class="bi bi-clock-fill text-primary"></i> Jadwal Per Jam — <?php echo getHariIndo($tanggal) . ', ' . formatTanggal($tanggal); ?></h2>
                    <small style="color:#64748B;">Tambah/hapus slot jam operasional lapangan, atau klik slot untuk <strong>Blokir / Booking</strong> (kosong) maupun <strong>Edit / Hapus</strong> (terisi/diblokir).</small>
                </div>
                <div style="display:flex; gap:8px; flex-wrap:wrap;">
                    <button type="button" class="btn btn-sm btn-primary" onclick="openAddHourlySlotModal('all')">
                        <i class="bi bi-plus-circle"></i> Tambah Slot Jam
                    </button>
                    <form method="POST" style="display:inline;" onsubmit="return confirm('Pulihkan slot jam default (08:00 - 24:00) untuk semua lapangan cabang ini? Slot tambahan tetap dipertahankan.');">
                        <?php echo csrfInput(); ?>
                        <button type="submit" name="reset_hourly_slots" value="1" class="btn btn-sm btn-secondary">
                            <i class="bi bi-arrow-counterclockwise"></i> Reset Default (08–24)
                        </button>
                    </form>
                </div>
            </div>

            <div class="schedule-legend" style="margin-bottom:16px;">
                <span class="legend-item"><span class="legend-dot available"></span> Tersedia (Klik untuk Blokir/Book)</span>
                <span class="legend-item"><span class="legend-dot booked"></span> Booked (Klik untuk Edit/Hapus)</span>
                <span class="legend-item"><span class="legend-dot blocked-dot"></span> Diblokir Admin (Klik untuk Edit/Hapus)</span>
                <span class="legend-item"><span class="legend-dot past-dot"></span> Waktu Lewat</span>
            </div>

            <?php foreach ($lapangan as $l): ?>
                <?php if ($l['status'] !== 'tersedia') continue; ?>
                <?php $courtSlots = $jadwalData[$l['id']] ?? []; ?>
                <div class="lapangan-jadwal-section">
                    <div class="court-slot-header">
                        <div style="display:flex; align-items:center; gap:8px;">
                            <h3><?php echo htmlspecialchars($l['nama']); ?></h3>
                            <span class="badge badge-info"><?php echo count($courtSlots); ?> slot jam</span>
                        </div>
                        <button type="button" class="btn btn-sm btn-secondary" onclick="openAddHourlySlotModal(<?php echo (int) $l['id']; ?>)">
                            <i class="bi bi-plus-lg"></i> Tambah Jam
                        </button>
                    </div>
                    <?php if (empty($courtSlots)): ?>
                        <div style="padding:14px; background:#F8FAFC; border:1px dashed #CBD5E1; border-radius:10px; color:#64748B; font-size:0.88rem;">
                            Belum ada slot jam aktif untuk lapangan ini. Klik <strong>+ Tambah Jam</strong> untuk menambahkan slot jam.
                        </div>
                    <?php else: ?>
                    <div class="jadwal-admin-grid">
                        <?php foreach ($courtSlots as $j): ?>
                            <?php
                            $slotCls = 'tersedia';
                            $statusTxt = '✓ Kosong';
                            $subTxt = 'Klik aksi';
                            $onclickJs = '';

                            if ($j['booked_status'] === 'blocked') {
                                $slotCls = 'blocked-admin';
                                $statusTxt = '🚫 Diblokir';
                                $subTxt = $j['block_alasan'] ?: 'Ditutup';
                                $blockPayload = [
                                    'id' => $j['block_id'],
                                    'lapangan_id' => $l['id'],
                                    'lapangan_nama' => $l['nama'],
                                    'tanggal' => $tanggal,
                                    'waktu_mulai' => $j['block_waktu_mulai'],
                                    'waktu_selesai' => $j['block_waktu_selesai'],
                                    'alasan' => $j['block_alasan']
                                ];
                                $onclickJs = "showEditBlockedSlotModal(" . htmlspecialchars(json_encode($blockPayload), ENT_QUOTES, 'UTF-8') . ")";
                            } elseif ($j['booked_status'] !== null) {
                                $slotCls = 'booked';
                                $statusTxt = $j['booked_status'] === 'pending' ? '⏳ Pending' : '✕ Booked';
                                $subTxt = '#' . $j['booking_id'] . ' ' . ($j['booking_user'] ?? '');
                                $bookPayload = [
                                    'id' => $j['booking_id'],
                                    'lapangan_id' => $l['id'],
                                    'lapangan_nama' => $l['nama'],
                                    'tanggal' => $tanggal,
                                    'waktu_mulai' => $j['booking_waktu_mulai'],
                                    'durasi_jam' => $j['booking_durasi'],
                                    'status' => $j['booked_status'],
                                    'user_nama' => $j['booking_user']
                                ];
                                $onclickJs = "showBookedSlotModal(" . htmlspecialchars(json_encode($bookPayload), ENT_QUOTES, 'UTF-8') . ")";
                            } elseif ($j['is_past']) {
                                $slotCls = 'past-slot';
                                $statusTxt = 'Lewat';
                                $subTxt = '-';
                            } else {
                                $emptyPayload = [
                                    'slot_id' => $j['slot_id'],
                                    'lapangan_id' => $l['id'],
                                    'lapangan_nama' => $l['nama'],
                                    'tanggal' => $tanggal,
                                    'waktu_mulai' => $j['waktu_mulai'],
                                    'jam' => $j['jam'],
                                    'jam_selesai' => $j['jam_selesai']
                                ];
                                $onclickJs = "showEmptySlotModal(" . htmlspecialchars(json_encode($emptyPayload), ENT_QUOTES, 'UTF-8') . ")";
                            }
                            ?>
                            <div class="jadwal-admin-slot <?php echo $slotCls; ?>"
                                 <?php echo $onclickJs ? 'onclick="' . $onclickJs . '"' : ''; ?>
                                 title="<?php echo htmlspecialchars($j['jam'] . ' - ' . $j['jam_selesai'] . ' · ' . $statusTxt . ($subTxt !== '-' ? ' - ' . $subTxt : '')); ?>">
                                <button type="button"
                                        class="slot-del-btn"
                                        title="Hapus slot jam <?php echo htmlspecialchars($j['jam'] . ' - ' . $j['jam_selesai']); ?>"
                                        onclick='confirmDeleteHourlySlot(event, <?php echo (int) $j["slot_id"]; ?>, <?php echo htmlspecialchars(json_encode($j["jam"] . " - " . $j["jam_selesai"]), ENT_QUOTES, "UTF-8"); ?>, <?php echo htmlspecialchars(json_encode($l["nama"]), ENT_QUOTES, "UTF-8"); ?>)'>
                                    <i class="bi bi-trash3"></i>
                                </button>
                                <span class="jam" style="font-size:0.9em; padding-right:18px;"><?php echo $j['jam'] . ' - ' . $j['jam_selesai']; ?></span>
                                <span class="status"><?php echo $statusTxt; ?></span>
                                <span class="slot-sub"><?php echo htmlspecialchars($subTxt); ?></span>
                            </div>
                        <?php endforeach; ?>
                    </div>
                    <?php endif; ?>
                </div>
            <?php endforeach; ?>
        </div>
        <?php else: ?>
        <div class="content-section">
            <div class="empty-state">
                <span>🚫</span>
                <p>Tanggal ini diblokir penuh. Tidak ada jadwal tersedia bagi pelanggan.</p>
            </div>
        </div>
        <?php endif; ?>

        <!-- Blocked Hourly Slots Management Table (Edit & Delete) -->
        <div class="content-section">
            <div class="section-header">
                <h2><i class="bi bi-clock-history text-warning"></i> Daftar Slot Jam Diblokir</h2>
                <button type="button" class="btn btn-sm btn-primary" onclick="openModal('addBlockedSlotModal')">
                    <i class="bi bi-plus-lg"></i> Tambah Blokir Slot
                </button>
            </div>
            <?php if (empty($blockedSlotsAll)): ?>
                <p style="color:#94A3B8; font-size:0.9rem; margin:0;">Belum ada slot jam spesifik yang diblokir.</p>
            <?php else: ?>
                <div class="table-responsive">
                    <table class="data-table">
                        <thead>
                            <tr>
                                <th>Lapangan</th>
                                <th>Tanggal</th>
                                <th>Rentang Jam</th>
                                <th>Alasan</th>
                                <th>Dibuat Oleh</th>
                                <th style="text-align:right;">Aksi</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($blockedSlotsAll as $bs): ?>
                                <tr>
                                    <td><strong><?php echo htmlspecialchars($bs['lapangan_nama']); ?></strong></td>
                                    <td><?php echo getHariIndo($bs['tanggal']) . ', ' . formatTanggal($bs['tanggal']); ?></td>
                                    <td><code><?php echo substr($bs['waktu_mulai'], 0, 5); ?> - <?php echo substr($bs['waktu_selesai'], 0, 5); ?></code></td>
                                    <td><?php echo htmlspecialchars($bs['alasan']); ?></td>
                                    <td><?php echo htmlspecialchars($bs['created_by_nama']); ?></td>
                                    <td style="text-align:right;">
                                        <div class="action-bar-tidy">
                                            <button type="button" class="btn-act act-edit" title="Edit Blokir Slot"
                                                onclick='showEditBlockedSlotModal(<?php echo htmlspecialchars(json_encode($bs), ENT_QUOTES, "UTF-8"); ?>)'>
                                                <i class="bi bi-pencil-square"></i>
                                            </button>
                                            <form method="POST" style="display:inline;" onsubmit="return confirm('Hapus blokir slot waktu ini? Slot akan langsung terbuka di halaman pelanggan.');">
                                                <?php echo csrfInput(); ?>
                                                <input type="hidden" name="block_id" value="<?php echo (int) $bs['id']; ?>">
                                                <button type="submit" name="delete_blocked_slot" value="1" class="btn-act act-delete" title="Hapus Blokir Slot">
                                                    <i class="bi bi-trash3-fill"></i>
                                                </button>
                                            </form>
                                        </div>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </div>

        <!-- Blocked Full Dates Management (Add, Edit, Delete) -->
        <div class="content-section">
            <h2><i class="bi bi-calendar-x-fill text-danger"></i> Tanggal Diblokir Penuh</h2>
            <form method="POST" class="block-date-form">
                <?php echo csrfInput(); ?>
                <div class="form-row">
                    <div class="form-group">
                        <label>Tanggal</label>
                        <input type="date" name="block_tanggal" required min="<?php echo date('Y-m-d'); ?>">
                    </div>
                    <div class="form-group">
                        <label>Alasan</label>
                        <input type="text" name="alasan" required placeholder="Contoh: Perawatan lapangan, Turnamen, Hari libur">
                    </div>
                    <div class="form-group">
                        <label>&nbsp;</label>
                        <button type="submit" name="block_date" value="1" class="btn btn-danger"><i class="bi bi-slash-circle"></i> Blokir Tanggal</button>
                    </div>
                </div>
            </form>

            <?php if (!empty($blockedDates)): ?>
            <div class="table-responsive" style="margin-top:16px;">
                <table class="data-table">
                    <thead>
                        <tr>
                            <th>Tanggal</th>
                            <th>Alasan</th>
                            <th>Diblokir Oleh</th>
                            <th style="text-align:right;">Aksi</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($blockedDates as $bd): ?>
                        <tr>
                            <td><strong><?php echo getHariIndo($bd['tanggal']) . ', ' . formatTanggal($bd['tanggal']); ?></strong></td>
                            <td><?php echo htmlspecialchars($bd['alasan']); ?></td>
                            <td><?php echo htmlspecialchars($bd['created_by_nama']); ?></td>
                            <td style="text-align:right;">
                                <div class="action-bar-tidy">
                                    <button type="button" class="btn-act act-edit" title="Edit Tanggal Diblokir"
                                        onclick='showEditBlockedDateModal(<?php echo htmlspecialchars(json_encode($bd), ENT_QUOTES, "UTF-8"); ?>)'>
                                        <i class="bi bi-pencil-square"></i>
                                    </button>
                                    <form method="POST" style="display:inline;" onsubmit="return confirm('Hapus blokir tanggal ini?');">
                                        <?php echo csrfInput(); ?>
                                        <input type="hidden" name="blocked_date_id" value="<?php echo (int) $bd['id']; ?>">
                                        <button type="submit" name="delete_blocked_date" value="1" class="btn-act act-delete" title="Hapus Blokir">
                                            <i class="bi bi-trash3-fill"></i>
                                        </button>
                                    </form>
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

<!-- Add Court Modal -->
<div id="addCourtModal" class="modal-overlay" style="display:none;">
    <div class="modal-box">
        <h3><i class="bi bi-plus-circle-fill text-primary"></i> Tambah Lapangan Baru</h3>
        <form method="POST">
            <?php echo csrfInput(); ?>
            <div class="form-group">
                <label>Nama Lapangan <span class="required">*</span></label>
                <input type="text" name="nama" required placeholder="Contoh: Lapangan 3">
            </div>
            <div class="form-group">
                <label>Tipe Lapangan</label>
                <select name="tipe">
                    <option value="indoor">Indoor</option>
                    <option value="outdoor">Outdoor</option>
                </select>
            </div>
            <div class="modal-actions">
                <button type="button" class="btn btn-secondary" onclick="closeModal('addCourtModal')">Batal</button>
                <button type="submit" name="add_court" value="1" class="btn btn-primary">Simpan Lapangan</button>
            </div>
        </form>
    </div>
</div>

<!-- Edit Court Modal -->
<div id="editCourtModal" class="modal-overlay" style="display:none;">
    <div class="modal-box">
        <h3><i class="bi bi-pencil-square text-primary"></i> Edit Data Lapangan</h3>
        <form method="POST">
            <?php echo csrfInput(); ?>
            <input type="hidden" name="lapangan_id" id="ec_id">
            <div class="form-group">
                <label>Nama Lapangan <span class="required">*</span></label>
                <input type="text" name="nama" id="ec_nama" required>
            </div>
            <div class="form-row">
                <div class="form-group">
                    <label>Tipe Lapangan</label>
                    <select name="tipe" id="ec_tipe">
                        <option value="indoor">Indoor</option>
                        <option value="outdoor">Outdoor</option>
                    </select>
                </div>
                <div class="form-group">
                    <label>Status Ketersediaan</label>
                    <select name="status" id="ec_status">
                        <option value="tersedia">✅ Tersedia (Tampil di Pelanggan)</option>
                        <option value="perawatan">🔧 Perawatan (Tutup Sementara)</option>
                        <option value="tidak_aktif">⛔ Tidak Aktif (Disembunyikan)</option>
                    </select>
                </div>
            </div>
            <div class="modal-actions">
                <button type="button" class="btn btn-secondary" onclick="closeModal('editCourtModal')">Batal</button>
                <button type="submit" name="edit_court" value="1" class="btn btn-primary">Simpan Perubahan</button>
            </div>
        </form>
    </div>
</div>

<!-- Delete Court Modal -->
<div id="deleteCourtModal" class="modal-overlay" style="display:none;">
    <div class="modal-box">
        <h3><i class="bi bi-trash3-fill text-danger"></i> Hapus Lapangan</h3>
        <p id="dc_info"></p>
        <form method="POST">
            <?php echo csrfInput(); ?>
            <input type="hidden" name="lapangan_id" id="dc_id">
            <div class="modal-actions">
                <button type="button" class="btn btn-secondary" onclick="closeModal('deleteCourtModal')">Batal</button>
                <button type="submit" name="delete_court" value="1" class="btn btn-danger">🗑️ Hapus Lapangan</button>
            </div>
        </form>
    </div>
</div>

<!-- Add Blocked Slot Modal -->
<div id="addBlockedSlotModal" class="modal-overlay" style="display:none;">
    <div class="modal-box">
        <h3><i class="bi bi-slash-circle text-warning"></i> Blokir Slot Jam Spesifik</h3>
        <form method="POST">
            <?php echo csrfInput(); ?>
            <div class="form-row">
                <div class="form-group">
                    <label>Lapangan</label>
                    <select name="lapangan_id" required>
                        <?php foreach ($lapangan as $l): ?>
                            <option value="<?php echo $l['id']; ?>"><?php echo htmlspecialchars($l['nama']); ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="form-group">
                    <label>Tanggal</label>
                    <input type="date" name="tanggal" required value="<?php echo htmlspecialchars($tanggal); ?>">
                </div>
            </div>
            <div class="form-row">
                <div class="form-group">
                    <label>Jam Mulai</label>
                    <select name="waktu_mulai" required>
                        <?php for ($i = 0; $i <= 23; $i++): ?>
                            <option value="<?php echo sprintf('%02d:00:00', $i); ?>"><?php echo sprintf('%02d:00', $i); ?></option>
                        <?php endfor; ?>
                    </select>
                </div>
                <div class="form-group">
                    <label>Durasi (Jam)</label>
                    <select name="durasi" required>
                        <?php for ($d = 1; $d <= 6; $d++): ?>
                            <option value="<?php echo $d; ?>"><?php echo $d; ?> Jam</option>
                        <?php endfor; ?>
                    </select>
                </div>
            </div>
            <div class="form-group">
                <label>Alasan Blokir <span class="required">*</span></label>
                <input type="text" name="alasan" required placeholder="Contoh: Perbaikan lampu, Latihan klub">
            </div>
            <div class="modal-actions">
                <button type="button" class="btn btn-secondary" onclick="closeModal('addBlockedSlotModal')">Batal</button>
                <button type="submit" name="add_blocked_slot" value="1" class="btn btn-danger">Blokir Slot</button>
            </div>
        </form>
    </div>
</div>

<!-- Empty Slot Quick Action Modal (Block or Quick Book) -->
<div id="emptySlotModal" class="modal-overlay" style="display:none;">
    <div class="modal-box">
        <h3><i class="bi bi-calendar-plus text-primary"></i> Kelola Slot Kosong</h3>
        <p id="es_info" style="color:#64748B; font-size:0.9rem;"></p>

        <div style="display:flex; gap:8px; margin-bottom:16px; flex-wrap:wrap;">
            <button type="button" class="btn btn-sm btn-primary" id="tabBtnBlock" onclick="switchEmptyTab('block')">🚫 Blokir Slot</button>
            <button type="button" class="btn btn-sm btn-secondary" id="tabBtnBook" onclick="switchEmptyTab('book')">➕ Booking Cepat</button>
            <form method="POST" style="margin-left:auto;" onsubmit="return confirm('Hapus slot jam ini dari daftar jadwal? Slot juga akan hilang di halaman pelanggan.');">
                <?php echo csrfInput(); ?>
                <input type="hidden" name="slot_id" id="es_del_slot_id">
                <button type="submit" name="delete_hourly_slot" value="1" class="btn btn-sm btn-danger">🗑️ Hapus Slot Jam</button>
            </form>
        </div>

        <form method="POST" id="esBlockForm">
            <?php echo csrfInput(); ?>
            <input type="hidden" name="lapangan_id" id="es_blk_lap">
            <input type="hidden" name="tanggal" id="es_blk_tgl">
            <input type="hidden" name="waktu_mulai" id="es_blk_waktu">
            <div class="form-group">
                <label>Durasi Blokir</label>
                <select name="durasi">
                    <option value="1">1 Jam</option>
                    <option value="2">2 Jam</option>
                    <option value="3">3 Jam</option>
                    <option value="4">4 Jam</option>
                </select>
            </div>
            <div class="form-group">
                <label>Alasan Blokir <span class="required">*</span></label>
                <input type="text" name="alasan" required placeholder="Contoh: Maintenance net, event internal">
            </div>
            <div class="modal-actions">
                <button type="button" class="btn btn-secondary" onclick="closeModal('emptySlotModal')">Tutup</button>
                <button type="submit" name="add_blocked_slot" value="1" class="btn btn-danger">🚫 Blokir Slot</button>
            </div>
        </form>

        <form method="POST" id="esBookForm" style="display:none;">
            <?php echo csrfInput(); ?>
            <input type="hidden" name="lapangan_id" id="es_bk_lap">
            <input type="hidden" name="tanggal" id="es_bk_tgl">
            <input type="hidden" name="waktu_mulai" id="es_bk_waktu">
            <div class="form-row">
                <div class="form-group"><label>Nama Pelanggan</label><input type="text" name="nama_pelanggan" required></div>
                <div class="form-group"><label>No. HP</label><input type="tel" name="no_telepon" required></div>
            </div>
            <div class="form-row">
                <div class="form-group">
                    <label>Durasi</label>
                    <select name="durasi">
                        <option value="1">1 Jam</option>
                        <option value="2" selected>2 Jam</option>
                        <option value="3">3 Jam</option>
                        <option value="4">4 Jam</option>
                    </select>
                </div>
                <div class="form-group"><label>Catatan</label><input type="text" name="catatan" placeholder="Opsional"></div>
            </div>
            <div class="modal-actions">
                <button type="button" class="btn btn-secondary" onclick="closeModal('emptySlotModal')">Tutup</button>
                <button type="submit" name="quick_book_slot" value="1" class="btn btn-primary">✅ Simpan Booking</button>
            </div>
        </form>
    </div>
</div>

<!-- Edit / Delete Blocked Slot Modal -->
<div id="editBlockedSlotModal" class="modal-overlay" style="display:none;">
    <div class="modal-box">
        <h3><i class="bi bi-pencil-square text-warning"></i> Edit / Hapus Blokir Slot Waktu</h3>
        <form method="POST">
            <?php echo csrfInput(); ?>
            <input type="hidden" name="block_id" id="ebs_id">
            <div class="form-row">
                <div class="form-group">
                    <label>Lapangan</label>
                    <select name="lapangan_id" id="ebs_lap" required>
                        <?php foreach ($lapangan as $l): ?>
                            <option value="<?php echo $l['id']; ?>"><?php echo htmlspecialchars($l['nama']); ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="form-group">
                    <label>Tanggal</label>
                    <input type="date" name="tanggal" id="ebs_tgl" required>
                </div>
            </div>
            <div class="form-row">
                <div class="form-group">
                    <label>Jam Mulai</label>
                    <select name="waktu_mulai" id="ebs_waktu" required>
                        <?php for ($i = 0; $i <= 23; $i++): ?>
                            <option value="<?php echo sprintf('%02d:00:00', $i); ?>"><?php echo sprintf('%02d:00', $i); ?></option>
                        <?php endfor; ?>
                    </select>
                </div>
                <div class="form-group">
                    <label>Durasi (Jam)</label>
                    <select name="durasi" id="ebs_durasi" required>
                        <?php for ($d = 1; $d <= 6; $d++): ?>
                            <option value="<?php echo $d; ?>"><?php echo $d; ?> Jam</option>
                        <?php endfor; ?>
                    </select>
                </div>
            </div>
            <div class="form-group">
                <label>Alasan Blokir <span class="required">*</span></label>
                <input type="text" name="alasan" id="ebs_alasan" required>
            </div>
            <div class="modal-actions" style="justify-content:space-between;">
                <button type="submit" name="delete_blocked_slot" value="1" class="btn btn-danger"
                    onclick="return confirm('Hapus blokir slot ini? Slot akan langsung tersedia di halaman pelanggan.');">
                    <i class="bi bi-trash3"></i> Hapus Blokir
                </button>
                <div style="display:flex; gap:8px;">
                    <button type="button" class="btn btn-secondary" onclick="closeModal('editBlockedSlotModal')">Batal</button>
                    <button type="submit" name="edit_blocked_slot" value="1" class="btn btn-primary">💾 Simpan Perubahan</button>
                </div>
            </div>
        </form>
    </div>
</div>

<!-- Edit / Delete Booked Slot Modal (Direct Reservasi Sync) -->
<div id="bookedSlotModal" class="modal-overlay" style="display:none;">
    <div class="modal-box modal-lg">
        <h3><i class="bi bi-calendar-event-fill text-primary"></i> Edit / Hapus Jadwal Terisi <span id="bs_title"></span></h3>
        <p id="bs_info" style="color:#64748B; font-size:0.9rem; margin-bottom:14px;"></p>
        <form method="POST">
            <?php echo csrfInput(); ?>
            <input type="hidden" name="reservasi_id" id="bs_id">
            <div class="form-row">
                <div class="form-group">
                    <label>Lapangan</label>
                    <select name="lapangan_id" id="bs_lap" required>
                        <?php foreach ($lapangan as $l): ?>
                            <option value="<?php echo $l['id']; ?>"><?php echo htmlspecialchars($l['nama']); ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="form-group">
                    <label>Tanggal</label>
                    <input type="date" name="tanggal" id="bs_tgl" required>
                </div>
            </div>
            <div class="form-row">
                <div class="form-group">
                    <label>Jam Mulai</label>
                    <select name="waktu_mulai" id="bs_waktu" required>
                        <?php for ($i = 0; $i <= 23; $i++): ?>
                            <option value="<?php echo sprintf('%02d:00:00', $i); ?>"><?php echo sprintf('%02d:00', $i); ?></option>
                        <?php endfor; ?>
                    </select>
                </div>
                <div class="form-group">
                    <label>Durasi (Jam)</label>
                    <select name="durasi_jam" id="bs_durasi" required>
                        <?php for ($d = 1; $d <= 6; $d++): ?>
                            <option value="<?php echo $d; ?>"><?php echo $d; ?> Jam</option>
                        <?php endfor; ?>
                    </select>
                </div>
            </div>
            <div class="form-row">
                <div class="form-group">
                    <label>Status Booking</label>
                    <select name="status" id="bs_status">
                        <option value="pending">⏳ Menunggu (Pending)</option>
                        <option value="confirmed">✅ Dikonfirmasi (Confirmed)</option>
                        <option value="completed">🏆 Selesai (Completed)</option>
                        <option value="cancelled">❌ Dibatalkan (Buka Slot Kembali)</option>
                    </select>
                </div>
                <div class="form-group" style="display:flex; align-items:flex-end;">
                    <label style="display:flex; align-items:center; gap:8px; cursor:pointer; font-weight:600; margin-bottom:10px;">
                        <input type="checkbox" name="auto_calc_price" value="1" checked>
                        Auto-sesuaikan total biaya jadwal
                    </label>
                </div>
            </div>
            <div class="modal-actions" style="justify-content:space-between;">
                <button type="submit" name="delete_booked_slot" value="1" class="btn btn-danger"
                    onclick="return confirm('Hapus permanen booking ini? Slot akan langsung terbuka untuk pelanggan.');">
                    <i class="bi bi-trash3"></i> Hapus Booking
                </button>
                <div style="display:flex; gap:8px;">
                    <button type="button" class="btn btn-secondary" onclick="closeModal('bookedSlotModal')">Tutup</button>
                    <button type="submit" name="edit_booked_slot" value="1" class="btn btn-primary">💾 Simpan Jadwal</button>
                </div>
            </div>
        </form>
    </div>
</div>

<!-- Add Hourly Schedule Slot Modal -->
<div id="addHourlySlotModal" class="modal-overlay" style="display:none;">
    <div class="modal-box">
        <h3><i class="bi bi-plus-circle-fill text-primary"></i> Tambah Slot Jam Operasional</h3>
        <p style="color:#64748B; font-size:0.88rem; margin-bottom:14px;">Slot jam yang ditambahkan akan tersimpan di database dan langsung muncul di halaman reservasi pelanggan.</p>
        <form method="POST">
            <?php echo csrfInput(); ?>
            <div class="form-group">
                <label>Lapangan Tujuan <span class="required">*</span></label>
                <select name="lapangan_id" id="ahs_lap" required>
                    <option value="all">Semua Lapangan (Cabang Ini)</option>
                    <?php foreach ($lapangan as $l): ?>
                        <option value="<?php echo (int) $l['id']; ?>"><?php echo htmlspecialchars($l['nama']); ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="form-group">
                <label>Slot Jam (Per Jam) <span class="required">*</span></label>
                <select name="jam_mulai" id="ahs_jam" required>
                    <?php for ($i = 0; $i <= 23; $i++): ?>
                        <?php
                        $sTime = sprintf('%02d:00:00', $i);
                        $sLabel = sprintf('%02d:00 - %02d:00 WIB', $i, $i + 1);
                        ?>
                        <option value="<?php echo $sTime; ?>" <?php echo $i === 7 ? 'selected' : ''; ?>><?php echo $sLabel; ?></option>
                    <?php endfor; ?>
                </select>
            </div>
            <div class="modal-actions">
                <button type="button" class="btn btn-secondary" onclick="closeModal('addHourlySlotModal')">Batal</button>
                <button type="submit" name="add_hourly_slot" value="1" class="btn btn-primary">➕ Tambahkan Slot</button>
            </div>
        </form>
    </div>
</div>

<!-- Hidden Form for Direct Hourly Slot Deletion -->
<form method="POST" id="deleteHourlySlotForm" style="display:none;">
    <?php echo csrfInput(); ?>
    <input type="hidden" name="slot_id" id="dhs_slot_id">
    <input type="hidden" name="delete_hourly_slot" value="1">
</form>

<!-- Edit Blocked Date Modal -->
<div id="editBlockedDateModal" class="modal-overlay" style="display:none;">
    <div class="modal-box">
        <h3><i class="bi bi-pencil-square text-primary"></i> Edit Tanggal Diblokir</h3>
        <form method="POST">
            <?php echo csrfInput(); ?>
            <input type="hidden" name="blocked_date_id" id="ebd_id">
            <div class="form-group">
                <label>Tanggal <span class="required">*</span></label>
                <input type="date" name="block_tanggal" id="ebd_tgl" required>
            </div>
            <div class="form-group">
                <label>Alasan Blokir <span class="required">*</span></label>
                <input type="text" name="alasan" id="ebd_alasan" required>
            </div>
            <div class="modal-actions">
                <button type="button" class="btn btn-secondary" onclick="closeModal('editBlockedDateModal')">Batal</button>
                <button type="submit" name="edit_blocked_date" value="1" class="btn btn-primary">💾 Simpan Perubahan</button>
            </div>
        </form>
    </div>
</div>

<script>
    function openModal(id) { document.getElementById(id).style.display = 'flex'; }
    function closeModal(id) { document.getElementById(id).style.display = 'none'; }

    function showEditCourtModal(l) {
        document.getElementById('ec_id').value = l.id;
        document.getElementById('ec_nama').value = l.nama;
        document.getElementById('ec_tipe').value = l.tipe || 'indoor';
        document.getElementById('ec_status').value = l.status || 'tersedia';
        openModal('editCourtModal');
    }

    function showDeleteCourtModal(id, nama) {
        document.getElementById('dc_id').value = id;
        document.getElementById('dc_info').innerHTML =
            'Apakah Anda yakin ingin menghapus lapangan <strong>' + nama + '</strong>? Data ini juga akan hilang dari pilihan pelanggan.';
        openModal('deleteCourtModal');
    }

    function showEmptySlotModal(s) {
        document.getElementById('es_info').textContent = s.lapangan_nama + ' · ' + s.tanggal + ' · ' + s.jam + ' - ' + s.jam_selesai + ' WIB';
        document.getElementById('es_blk_lap').value = s.lapangan_id;
        document.getElementById('es_blk_tgl').value = s.tanggal;
        document.getElementById('es_blk_waktu').value = s.waktu_mulai;
        document.getElementById('es_bk_lap').value = s.lapangan_id;
        document.getElementById('es_bk_tgl').value = s.tanggal;
        document.getElementById('es_bk_waktu').value = s.waktu_mulai;
        document.getElementById('es_del_slot_id').value = s.slot_id || '';
        switchEmptyTab('block');
        openModal('emptySlotModal');
    }

    function openAddHourlySlotModal(lapId) {
        const sel = document.getElementById('ahs_lap');
        if (sel) {
            sel.value = lapId ? String(lapId) : 'all';
        }
        openModal('addHourlySlotModal');
    }

    function confirmDeleteHourlySlot(ev, slotId, jamRange, courtName) {
        if (ev && ev.stopPropagation) ev.stopPropagation();
        if (!slotId) return;
        if (confirm('Hapus slot jam ' + jamRange + ' pada ' + courtName + '? Slot akan langsung hilang dari jadwal admin & halaman pelanggan.')) {
            document.getElementById('dhs_slot_id').value = slotId;
            document.getElementById('deleteHourlySlotForm').submit();
        }
    }

    function switchEmptyTab(mode) {
        document.getElementById('esBlockForm').style.display = mode === 'block' ? 'block' : 'none';
        document.getElementById('esBookForm').style.display = mode === 'book' ? 'block' : 'none';
        document.getElementById('tabBtnBlock').className = 'btn btn-sm ' + (mode === 'block' ? 'btn-primary' : 'btn-secondary');
        document.getElementById('tabBtnBook').className = 'btn btn-sm ' + (mode === 'book' ? 'btn-primary' : 'btn-secondary');
    }

    function showEditBlockedSlotModal(bs) {
        document.getElementById('ebs_id').value = bs.id;
        document.getElementById('ebs_lap').value = bs.lapangan_id;
        document.getElementById('ebs_tgl').value = bs.tanggal;
        document.getElementById('ebs_waktu').value = bs.waktu_mulai;
        const startH = parseInt(String(bs.waktu_mulai).substring(0, 2), 10);
        const endH = parseInt(String(bs.waktu_selesai).substring(0, 2), 10);
        const dur = Math.max(1, (endH === 0 ? 24 : endH) - startH);
        document.getElementById('ebs_durasi').value = String(Math.min(6, dur));
        document.getElementById('ebs_alasan').value = bs.alasan || '';
        openModal('editBlockedSlotModal');
    }

    function showBookedSlotModal(b) {
        document.getElementById('bs_id').value = b.id;
        document.getElementById('bs_title').textContent = '#' + b.id;
        document.getElementById('bs_info').textContent = 'Pelanggan: ' + (b.user_nama || '-') + ' · Lapangan: ' + b.lapangan_nama;
        document.getElementById('bs_lap').value = b.lapangan_id;
        document.getElementById('bs_tgl').value = b.tanggal;
        document.getElementById('bs_waktu').value = b.waktu_mulai;
        document.getElementById('bs_durasi').value = b.durasi_jam || 1;
        document.getElementById('bs_status').value = b.status || 'confirmed';
        openModal('bookedSlotModal');
    }

    function showEditBlockedDateModal(bd) {
        document.getElementById('ebd_id').value = bd.id;
        document.getElementById('ebd_tgl').value = bd.tanggal;
        document.getElementById('ebd_alasan').value = bd.alasan;
        openModal('editBlockedDateModal');
    }
</script>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
