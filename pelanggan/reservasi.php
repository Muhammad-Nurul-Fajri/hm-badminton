<?php
/**
 * FILE: pelanggan/reservasi.php (UPGRADED)
 * FUNGSI: Halaman reservasi dengan "Pilih Jadwal (Per Jam)" tersinkronisasi dinamis dengan database,
 *         pengecekan blokir tanggal, validasi stok peralatan, dan kalkulasi biaya real-time.
 */

require_once __DIR__ . '/../config/middleware.php';
requireCustomer();

$cabang_id = isset($_GET['cabang']) ? (int) $_GET['cabang'] : 0;
$cabang = getCabang();
$selected_cabang = null;
$lapangan = [];

if ($cabang_id > 0) {
    foreach ($cabang as $c) {
        if ((int) $c['id'] === $cabang_id) {
            $selected_cabang = $c;
            break;
        }
    }
    $lapangan = getLapanganByCabang($cabang_id);
}

// Proses form
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['submit_reservasi'])) {
    $lapangan_id = (int) ($_POST['lapangan_id'] ?? 0);
    $tanggal = $_POST['tanggal'] ?? '';
    $durasi = max(1, min(6, (int) ($_POST['durasi'] ?? 1)));
    $catatan = trim($_POST['catatan'] ?? '');

    // Collect multi-slot selections (or single fallback)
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

    $errors = [];
    if (!$lapangan_id) $errors[] = 'Pilih lapangan!';
    if (empty($tanggal) || $tanggal < date('Y-m-d')) $errors[] = 'Tanggal tidak valid atau sudah lewat!';
    if (empty($selectedSlots)) {
        $errors[] = 'Pilih minimal 1 slot jadwal!';
    } elseif (count($selectedSlots) !== $durasi) {
        $errors[] = 'Jumlah slot jam yang dipilih (' . count($selectedSlots) . ' slot) harus sama dengan Durasi Bermain (' . $durasi . ' Jam)!';
    }

    if (empty($errors) && $tanggal === date('Y-m-d')) {
        $nowTime = date('H:i:s');
        foreach ($selectedSlots as $jm) {
            if ($jm <= $nowTime) {
                $errors[] = 'Salah satu slot waktu (' . substr($jm, 0, 5) . ') sudah lewat!';
                break;
            }
        }
    }

    if (empty($errors) && isDateBlocked($cabang_id, $tanggal)) {
        $errors[] = 'Tanggal yang dipilih sedang diblokir oleh admin cabang!';
    }

    // Verify court belongs to branch and is active
    $db = getDB();
    $stmtLap = $db->prepare("SELECT id, status FROM lapangan WHERE id = ? AND cabang_id = ?");
    $stmtLap->execute([$lapangan_id, $cabang_id]);
    $lapRow = $stmtLap->fetch();
    if (empty($errors) && (!$lapRow || $lapRow['status'] !== 'tersedia')) {
        $errors[] = 'Lapangan tidak tersedia atau sedang dalam perawatan!';
    }

    if (empty($errors)) {
        $stmtBlkSlot = $db->prepare("SELECT alasan FROM blocked_slots WHERE lapangan_id = ? AND tanggal = ? AND (waktu_mulai < ? AND waktu_selesai > ?) LIMIT 1");
        foreach ($selectedSlots as $jm) {
            $h = (int) substr($jm, 0, 2);
            $js = ($h + 1 === 24) ? '24:00:00' : sprintf('%02d:00:00', $h + 1);
            $stmtBlkSlot->execute([$lapangan_id, $tanggal, $js, $jm]);
            $blkReason = $stmtBlkSlot->fetchColumn();
            if ($blkReason !== false) {
                $errors[] = 'Slot ' . substr($jm, 0, 5) . ' sedang diblokir admin (' . $blkReason . ').';
                break;
            }
        }
    }

    // Collect & validate equipment rental items BEFORE creating reservation
    $rental_items = [];
    if (empty($errors) && isset($_POST['rental_qty']) && is_array($_POST['rental_qty'])) {
        foreach ($_POST['rental_qty'] as $inv_id => $qty) {
            $qty = (int) $qty;
            if ($qty > 0) {
                $eq = getEquipmentById((int) $inv_id);
                if (!$eq || (int) $eq['cabang_id'] !== $cabang_id || $eq['equipment_status'] !== 'Available' || $qty > (int) $eq['available_stock']) {
                    $errors[] = 'Stok peralatan yang dipilih sudah berubah atau tidak mencukupi!';
                    break;
                }
                $rental_items[] = [
                    'equipment_id' => (int) $inv_id,
                    'inventory_id' => (int) $inv_id,
                    'quantity' => $qty
                ];
            }
        }
    }

    if (empty($errors)) {
        $reservasi_id = createMultiSlotReservasi(
            $_SESSION['user_id'],
            $lapangan_id,
            $tanggal,
            $selectedSlots,
            $catatan
        );

        if ($reservasi_id) {
            if (!empty($rental_items)) {
                createRentalTransaction($reservasi_id, $_SESSION['user_id'], $rental_items);
            }

            $updated_reservasi = getReservasiById($reservasi_id);
            $grand_total = $updated_reservasi['total_harga'] ?? 0;
            $kodeDisplay = formatReservasiCode($reservasi_id, $updated_reservasi['kode_reservasi'] ?? null);

            setFlash('Reservasi ' . $kodeDisplay . ' berhasil! Total Tagihan (Lapangan + Sewa Alat): ' . formatRupiah($grand_total) . '. Silakan upload bukti pembayaran dalam 10 menit.');
            redirect('pelanggan/pembayaran.php?reservasi_id=' . $reservasi_id);
        } else {
            setFlash('Salah satu slot waktu yang dipilih sudah dipesan atau tidak tersedia! Silakan pilih slot lain.', 'error');
            redirect('pelanggan/reservasi.php?cabang=' . $cabang_id . '&tanggal=' . urlencode($tanggal) . '&lapangan=' . $lapangan_id . '&durasi=' . $durasi);
        }
    } else {
        setFlash(implode(' ', $errors), 'error');
        redirect('pelanggan/reservasi.php?cabang=' . $cabang_id . '&tanggal=' . urlencode($tanggal) . '&lapangan=' . $lapangan_id . '&durasi=' . $durasi);
    }
}

// Get available equipment for selected branch
$available_equipments = [];
if ($cabang_id > 0) {
    $equip_db_items = getEquipmentByCabang($cabang_id);
    if (!empty($equip_db_items)) {
        foreach ($equip_db_items as $eq_item) {
            if ((int) $eq_item['available_stock'] > 0 && $eq_item['equipment_status'] === 'Available') {
                $available_equipments[] = [
                    'equipment_id' => $eq_item['equipment_id'],
                    'inventory_id' => $eq_item['equipment_id'],
                    'equipment_type_id' => $eq_item['equipment_type_id'],
                    'name' => $eq_item['equipment_name'] . ' (' . $eq_item['brand'] . ')',
                    'category' => $eq_item['category'],
                    'rental_price' => (int) $eq_item['rental_price_per_session'],
                    'description' => $eq_item['description'] ? $eq_item['description'] . ' - Kondisi: ' . $eq_item['equipment_condition'] : 'Kondisi: ' . $eq_item['equipment_condition'],
                    'available_quantity' => (int) $eq_item['available_stock']
                ];
            }
        }
    } else {
        $available_equipments = getAvailableEquipmentForBranch($cabang_id);
    }
}

$selected_tanggal = $_GET['tanggal'] ?? date('Y-m-d');
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $selected_tanggal) || $selected_tanggal < date('Y-m-d')) {
    $selected_tanggal = date('Y-m-d');
}
$selected_durasi = max(1, min(6, (int) ($_GET['durasi'] ?? 2)));
$selected_lapangan_id = isset($_GET['lapangan']) ? (int) $_GET['lapangan'] : (!empty($lapangan) ? (int) $lapangan[0]['id'] : 0);

// Initial schedule data synced with DB (individual 1-hour slots for multi-slot picking)
$initialSlots = [];
$isSelectedBlocked = false;
$initialSpecialPromo = null;
if ($selected_lapangan_id > 0) {
    $isSelectedBlocked = isDateBlocked($cabang_id, $selected_tanggal);
    $initialSlots = getJadwalTersedia($selected_lapangan_id, $selected_tanggal, $cabang_id, 1);
    $initialSpecialPromo = getSpecialPromoRuleForDate($cabang_id, $selected_tanggal, $selected_durasi);
}

$title = 'Buat Reservasi - HM Badminton Court';
$active_page = 'reservasi';
require_once __DIR__ . '/../includes/header.php';
?>

<style>
    .jadwal-legend {
        display: flex;
        gap: 16px;
        flex-wrap: wrap;
        margin: 10px 0 14px;
        font-size: 0.85rem;
        color: #475569;
    }
    .legend-item { display: inline-flex; align-items: center; gap: 6px; }
    .legend-dot { width: 14px; height: 14px; border-radius: 4px; display: inline-block; border: 1px solid #CBD5E1; }
    .legend-dot.avail { background: #c6f6d5; border-color: #68d391; }
    .legend-dot.booked { background: #fed7d7; border-color: #fc8181; }
    .legend-dot.unavail { background: #E2E8F0; border-color: #CBD5E1; }

    .jadwal-slot.unavailable .jadwal-slot-inner {
        border-color: #CBD5E1;
        background: #F1F5F9;
        color: #64748B;
        opacity: 0.65;
        cursor: not-allowed;
    }
    .slot-price-hint {
        display: block;
        font-size: 0.72rem;
        margin-top: 3px;
        opacity: 0.85;
    }
    .summary-price-box {
        background: #F8FAFC;
        border: 1px solid #E2E8F0;
        border-radius: 12px;
        padding: 16px 20px;
        margin: 18px 0;
        display: flex;
        justify-content: space-between;
        align-items: center;
        flex-wrap: wrap;
        gap: 12px;
    }
</style>

<div class="dashboard-layout">
    <?php require_once __DIR__ . '/../includes/sidebar_pelanggan.php'; ?>

    <main class="main-content">
        <header class="page-header">
            <h1>Buat Reservasi</h1>
        </header>

        <?php if (!$selected_cabang): ?>
            <!-- STEP 1: PILIH CABANG -->
            <div class="content-section">
                <h2>1. Pilih Cabang</h2>
                <div class="cabang-grid">
                    <?php foreach ($cabang as $c): ?>
                        <a href="<?php echo BASE_URL; ?>pelanggan/reservasi.php?cabang=<?php echo $c['id']; ?>" class="cabang-card-link">
                            <div class="cabang-card">
                                <h3><?php echo htmlspecialchars($c['nama']); ?></h3>
                                <p class="cabang-alamat">📍 <?php echo htmlspecialchars($c['alamat']); ?></p>
                                <p class="cabang-lapangan"><?php echo (int) $c['jumlah_lapangan']; ?> Lapangan Indoor</p>
                                <span class="btn btn-primary btn-full" style="margin-top:15px;">Pilih Cabang Ini</span>
                            </div>
                        </a>
                    <?php endforeach; ?>
                </div>
            </div>

        <?php else: ?>
            <!-- STEP 2 & 3: PILIH LAPANGAN & JADWAL -->
            <div class="content-section">
                <h2>📍 <?php echo htmlspecialchars($selected_cabang['nama']); ?></h2>
                <p style="color:#718096; margin-bottom:20px;"><?php echo htmlspecialchars($selected_cabang['alamat']); ?></p>

                <form method="POST" action="<?php echo BASE_URL; ?>pelanggan/reservasi.php?cabang=<?php echo $cabang_id; ?>" id="bookingForm">

                    <div class="form-row">
                        <div class="form-group">
                            <label>1. Pilih Tanggal Main <span class="required">*</span></label>
                            <input type="date" name="tanggal" id="inputTanggal" required
                                   min="<?php echo date('Y-m-d'); ?>"
                                   value="<?php echo htmlspecialchars($selected_tanggal); ?>">
                        </div>

                        <div class="form-group">
                            <label>Durasi Bermain <span class="required">*</span></label>
                            <select name="durasi" id="selectDurasi" required>
                                <option value="1" <?php echo $selected_durasi === 1 ? 'selected' : ''; ?>>1 Jam (Pilih 1 Slot)</option>
                                <option value="2" <?php echo $selected_durasi === 2 ? 'selected' : ''; ?>>2 Jam (Pilih 2 Slot)</option>
                                <option value="3" <?php echo $selected_durasi === 3 ? 'selected' : ''; ?>>3 Jam (Pilih 3 Slot)</option>
                                <option value="4" <?php echo $selected_durasi === 4 ? 'selected' : ''; ?>>4 Jam (Pilih 4 Slot) <?php echo $cabang_id == 2 ? '· Promo 150K' : ''; ?></option>
                                <option value="5" <?php echo $selected_durasi === 5 ? 'selected' : ''; ?>>5 Jam (Pilih 5 Slot)</option>
                                <option value="6" <?php echo $selected_durasi === 6 ? 'selected' : ''; ?>>6 Jam (Pilih 6 Slot)</option>
                            </select>
                        </div>
                    </div>

                    <div class="form-section">
                        <h3>2. Pilih Lapangan</h3>
                        <?php if (empty($lapangan)): ?>
                            <div class="alert alert-danger">Belum ada lapangan yang tersedia di cabang ini saat ini.</div>
                        <?php else: ?>
                            <div class="lapangan-grid">
                                <?php foreach ($lapangan as $l): ?>
                                    <label class="lapangan-option">
                                        <input type="radio" name="lapangan_id" value="<?php echo $l['id']; ?>"
                                            <?php echo ((int) $l['id'] === $selected_lapangan_id) ? 'checked' : ''; ?> required>
                                        <div class="lapangan-card">
                                            <h4><?php echo htmlspecialchars($l['nama']); ?></h4>
                                            <p>Indoor Court · Tersedia</p>
                                        </div>
                                    </label>
                                <?php endforeach; ?>
                            </div>
                        <?php endif; ?>
                    </div>

                    <div class="form-section">
                        <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:10px;">
                            <h3 style="margin:0;">3. Pilih Jadwal (Per Jam)</h3>
                            <div style="display:flex; gap:8px; flex-wrap:wrap; align-items:center;">
                                <span id="slotSelectionCounter" class="badge badge-pending" style="font-size:0.8rem;">Dipilih: 0 / <?php echo $selected_durasi; ?> Jam</span>
                                <span id="scheduleSyncBadge" class="badge badge-confirmed" style="font-size:0.78rem;">🔄 Tersinkronisasi dengan Database</span>
                            </div>
                        </div>

                        <div class="info-harga" id="infoHargaBanner" style="margin-top:12px;">
                            <strong>💰 Tarif Lapangan:</strong><br>
                            Senin-Kamis: 08:00-16:00 = Rp 50.000/jam | 16:00-24:00 = Rp 80.000/jam<br>
                            Jumat-Minggu &amp; Tgl Merah: Rp 80.000/jam
                            <?php if ($cabang_id == 2): ?>
                                <br><strong>⭐ Special Cab Garu:</strong> Senin-Jumat 08:00-16:00 = Rp 150.000/4 jam
                            <?php endif; ?>
                        </div>

                        <div id="blockedAlert" class="alert alert-danger" style="display:<?php echo $isSelectedBlocked ? 'block' : 'none'; ?>; margin-top:10px;">
                            🚫 Tanggal ini ditutup/diblokir oleh admin. Silakan pilih tanggal lain.
                        </div>

                        <div class="jadwal-legend">
                            <span class="legend-item"><span class="legend-dot avail"></span> Tersedia (Bisa pilih beberapa jam)</span>
                            <span class="legend-item"><span class="legend-dot booked"></span> Sudah Dipesan / Pending</span>
                            <span class="legend-item"><span class="legend-dot unavail"></span> Waktu Lewat / Diblokir</span>
                        </div>

                        <label id="slotDurationLabel" style="font-weight:600; margin-bottom:8px; display:block;">
                            Pilih <span id="targetDurasiNum"><?php echo $selected_durasi; ?></span> Slot Waktu Bermain (boleh jam berbeda, masing-masing 1 jam · Operasional hingga 24:00 WIB):
                        </label>
                        <div id="slotLimitNotice" style="display:none; margin-bottom:10px; padding:9px 14px; border-radius:8px; background:#FEF3C7; border:1px solid #FDE68A; color:#92400E; font-size:0.85rem; font-weight:600;"></div>

                        <div class="jadwal-grid" id="jadwalGrid">
                            <?php foreach ($initialSlots as $slot): ?>
                                <?php
                                $canPick = !empty($slot['tersedia']);
                                $slotClass = 'tersedia';
                                if (!$canPick) {
                                    $slotClass = !empty($slot['booked_status']) ? 'booked' : 'unavailable';
                                }
                                $rangeText = $slot['jam'] . ' - ' . $slot['jam_selesai'];
                                ?>
                                <label class="jadwal-slot <?php echo $slotClass; ?>">
                                    <input type="checkbox" name="waktu_slots[]"
                                           value="<?php echo htmlspecialchars($slot['waktu_mulai']); ?>"
                                           data-harga="<?php echo (int) ($slot['harga'] ?? 0); ?>"
                                           data-range="<?php echo htmlspecialchars($rangeText); ?>"
                                           <?php echo !$canPick ? 'disabled' : ''; ?>>
                                    <span class="jadwal-slot-inner">
                                        <span class="jam-display"><?php echo htmlspecialchars($rangeText); ?></span>
                                        <span class="status-display"><?php echo htmlspecialchars($slot['reason'] ?? 'Tersedia'); ?></span>
                                        <?php if ($canPick): ?>
                                            <span class="slot-price-hint"><?php echo formatRupiah($slot['harga']); ?></span>
                                        <?php endif; ?>
                                    </span>
                                </label>
                            <?php endforeach; ?>
                        </div>
                    </div>

                    <div class="form-section">
                        <h3>4. Sewa Peralatan Badminton (Opsional)</h3>
                        <p style="color:#718096; margin-bottom:15px;">Pilih raket atau perlengkapan untuk melengkapi permainan Anda (stok tersinkronisasi real-time):</p>

                        <?php if (empty($available_equipments)): ?>
                            <p class="text-muted"><em>Tidak ada peralatan yang tersedia untuk disewa di cabang ini saat ini.</em></p>
                        <?php else: ?>
                            <div class="equip-card-grid">
                                <?php foreach ($available_equipments as $eq): ?>
                                    <div class="equip-card">
                                        <div>
                                            <span class="equip-badge-category"><?php echo htmlspecialchars($eq['category']); ?></span>
                                            <h4 class="equip-title"><?php echo htmlspecialchars($eq['name']); ?></h4>
                                            <p class="equip-price"><?php echo formatRupiah($eq['rental_price']); ?> <small style="font-size:0.75rem; color:#64748B; font-weight:normal;">/ sesi</small></p>
                                            <?php if ($eq['description']): ?>
                                                <p style="font-size:0.85rem; color:#64748B; margin-bottom:12px;"><?php echo htmlspecialchars($eq['description']); ?></p>
                                            <?php endif; ?>
                                        </div>
                                        <div>
                                            <div class="equip-stock-info">
                                                <span>Stok Tersedia</span>
                                                <strong style="color:var(--success); font-size:1.05rem;"><?php echo (int) $eq['available_quantity']; ?> Unit</strong>
                                            </div>
                                            <div style="display:flex; align-items:center; justify-content:space-between;">
                                                <span style="font-weight:600; font-size:0.9rem;">Sewa Qty:</span>
                                                <div class="qty-picker-group">
                                                    <button type="button" class="qty-picker-btn" onclick="changeQty(<?php echo $eq['inventory_id']; ?>, -1)">-</button>
                                                    <input type="number" id="qty_<?php echo $eq['inventory_id']; ?>"
                                                           name="rental_qty[<?php echo $eq['inventory_id']; ?>]"
                                                           data-price="<?php echo (int) $eq['rental_price']; ?>"
                                                           class="qty-input equip-qty-input" min="0" max="<?php echo (int) $eq['available_quantity']; ?>" value="0" readonly>
                                                    <button type="button" class="qty-picker-btn" onclick="changeQty(<?php echo $eq['inventory_id']; ?>, 1, <?php echo (int) $eq['available_quantity']; ?>)">+</button>
                                                </div>
                                            </div>
                                        </div>
                                    </div>
                                <?php endforeach; ?>
                            </div>
                        <?php endif; ?>
                    </div>

                    <div class="summary-price-box">
                        <div>
                            <div style="font-size:0.85rem; color:#64748B;">
                                Estimasi Biaya (<span id="sumScheduleText">Pilih slot jadwal</span>)
                            </div>
                            <div style="font-size:0.82rem; color:#92400E; margin-top:2px;">⏱️ Selesaikan pembayaran maksimal 10 menit setelah konfirmasi reservasi.</div>
                        </div>
                        <div style="text-align:right;">
                            <div style="font-size:0.85rem; color:#475569;">
                                Lapangan: <strong id="sumCourt">Rp 0</strong> · Alat: <strong id="sumEquip">Rp 0</strong>
                            </div>
                            <div style="font-size:1.35rem; font-weight:800; color:var(--primary, #E11D48);" id="sumTotal">Rp 0</div>
                        </div>
                    </div>

                    <div class="form-group">
                        <label>Catatan (Opsional)</label>
                        <textarea name="catatan" rows="2" placeholder="Contoh: Main bareng teman kantor"></textarea>
                    </div>

                    <div class="form-actions">
                        <a href="<?php echo BASE_URL; ?>pelanggan/reservasi.php" class="btn btn-secondary">← Ganti Cabang</a>
                        <button type="submit" name="submit_reservasi" class="btn btn-primary btn-lg">
                            Konfirmasi Reservasi
                        </button>
                    </div>
                </form>
            </div>
        <?php endif; ?>
    </main>
</div>

<script>
const CABANG_ID = <?php echo (int) $cabang_id; ?>;
const API_JADWAL_URL = '<?php echo BASE_URL; ?>api/api_jadwal.php';
let CURRENT_PROMO_RULE = <?php echo json_encode($initialSpecialPromo); ?>;

function formatRupiahJS(num) {
    return 'Rp ' + Number(num || 0).toLocaleString('id-ID');
}

function getTargetDurasi() {
    const durasiEl = document.getElementById('selectDurasi');
    return Math.max(1, parseInt(durasiEl ? durasiEl.value : '1', 10) || 1);
}

function showSlotNotice(msg) {
    const el = document.getElementById('slotLimitNotice');
    if (!el) return;
    if (!msg) {
        el.style.display = 'none';
        el.textContent = '';
    } else {
        el.style.display = 'block';
        el.textContent = msg;
    }
}

function formatSelectedRangesSummary(checkedInputs) {
    if (!checkedInputs.length) return '';
    const sorted = Array.from(checkedInputs).sort((a, b) => a.value.localeCompare(b.value));
    const blocks = [];
    let curStart = null;
    let curEnd = null;
    sorted.forEach(inp => {
        const startH = parseInt(inp.value.substring(0, 2), 10);
        const st = String(startH).padStart(2, '0') + ':00';
        const en = String(startH + 1).padStart(2, '0') + ':00';
        if (curStart === null) {
            curStart = st;
            curEnd = en;
        } else if (curEnd === st) {
            curEnd = en;
        } else {
            blocks.push(curStart + ' - ' + curEnd);
            curStart = st;
            curEnd = en;
        }
    });
    if (curStart !== null) {
        blocks.push(curStart + ' - ' + curEnd);
    }
    return blocks.join(', ');
}

function updateTotalSummary() {
    const targetDurasi = getTargetDurasi();
    const checkedSlots = document.querySelectorAll('#jadwalGrid input[name="waktu_slots[]"]:checked');
    const selectedCount = checkedSlots.length;

    const targetNumEl = document.getElementById('targetDurasiNum');
    if (targetNumEl) targetNumEl.textContent = targetDurasi;

    const counterEl = document.getElementById('slotSelectionCounter');
    if (counterEl) {
        if (selectedCount === targetDurasi) {
            counterEl.className = 'badge badge-confirmed';
            counterEl.textContent = '✅ Dipilih: ' + selectedCount + ' / ' + targetDurasi + ' Jam Siap';
        } else {
            counterEl.className = 'badge badge-pending';
            counterEl.textContent = 'Dipilih: ' + selectedCount + ' / ' + targetDurasi + ' Jam';
        }
    }

    let courtFee = 0;
    let promoApplied = false;
    checkedSlots.forEach(inp => {
        courtFee += parseInt(inp.getAttribute('data-harga') || '0', 10);
    });

    if (CURRENT_PROMO_RULE && selectedCount === parseInt(CURRENT_PROMO_RULE.special_durasi || '0', 10)) {
        const promoStart = CURRENT_PROMO_RULE.jam_mulai;
        const promoEnd = CURRENT_PROMO_RULE.jam_selesai;
        const allInPromo = Array.from(checkedSlots).every(inp => inp.value >= promoStart && inp.value < promoEnd);
        if (allInPromo && parseInt(CURRENT_PROMO_RULE.special_price || '0', 10) > 0) {
            courtFee = parseInt(CURRENT_PROMO_RULE.special_price, 10);
            promoApplied = true;
        }
    }

    const slotRange = formatSelectedRangesSummary(checkedSlots);
    const sumSched = document.getElementById('sumScheduleText');
    if (sumSched) {
        if (slotRange) {
            sumSched.textContent = slotRange + ' · ' + selectedCount + '/' + targetDurasi + ' Jam' + (promoApplied ? ' (⭐ Special Promo)' : '');
        } else {
            sumSched.textContent = 'Pilih ' + targetDurasi + ' slot jadwal';
        }
    }

    let equipFee = 0;
    document.querySelectorAll('.equip-qty-input').forEach(inp => {
        const qty = parseInt(inp.value || '0', 10);
        const price = parseInt(inp.getAttribute('data-price') || '0', 10);
        if (qty > 0 && price > 0) {
            equipFee += qty * price;
        }
    });

    const elCourt = document.getElementById('sumCourt');
    const elEquip = document.getElementById('sumEquip');
    const elTotal = document.getElementById('sumTotal');
    if (elCourt) elCourt.textContent = formatRupiahJS(courtFee);
    if (elEquip) elEquip.textContent = formatRupiahJS(equipFee);
    if (elTotal) elTotal.textContent = formatRupiahJS(courtFee + equipFee);
}

function changeQty(invId, delta, maxQty = 99) {
    const input = document.getElementById('qty_' + invId);
    if (!input) return;
    let val = parseInt(input.value, 10) || 0;
    val += delta;
    if (val < 0) val = 0;
    if (val > maxQty) val = maxQty;
    input.value = val;
    updateTotalSummary();
}

function handleSlotToggle(evt) {
    const cb = evt.target;
    const targetDurasi = getTargetDurasi();
    const allChecked = Array.from(document.querySelectorAll('#jadwalGrid input[name="waktu_slots[]"]:checked'));

    if (cb.checked) {
        if (targetDurasi === 1) {
            allChecked.forEach(other => {
                if (other !== cb) other.checked = false;
            });
            showSlotNotice('');
        } else if (allChecked.length > targetDurasi) {
            cb.checked = false;
            showSlotNotice('⚠️ Maksimal ' + targetDurasi + ' slot jam sudah dipilih sesuai Durasi Bermain. Hapus salah satu pilihan dulu atau tambah durasi.');
        } else {
            showSlotNotice('');
        }
    } else {
        showSlotNotice('');
    }
    updateTotalSummary();
}

function bindSlotListeners() {
    document.querySelectorAll('#jadwalGrid input[name="waktu_slots[]"]').forEach(cb => {
        cb.addEventListener('change', handleSlotToggle);
    });
}

function loadDynamicSchedule() {
    const tanggalEl = document.getElementById('inputTanggal');
    const durasiEl = document.getElementById('selectDurasi');
    const lapEl = document.querySelector('input[name="lapangan_id"]:checked');
    const gridEl = document.getElementById('jadwalGrid');
    const syncBadge = document.getElementById('scheduleSyncBadge');
    const blockedEl = document.getElementById('blockedAlert');

    if (!tanggalEl || !durasiEl || !lapEl || !gridEl) return;

    const targetDurasi = getTargetDurasi();
    const prevCheckedValues = Array.from(document.querySelectorAll('#jadwalGrid input[name="waktu_slots[]"]:checked')).map(c => c.value);
    if (syncBadge) syncBadge.textContent = '⏳ Menyinkronkan jadwal...';

    const params = new URLSearchParams({
        cabang_id: CABANG_ID,
        lapangan_id: lapEl.value,
        tanggal: tanggalEl.value,
        durasi: 1,
        promo_durasi: targetDurasi
    });

    fetch(API_JADWAL_URL + '?' + params.toString(), { cache: 'no-store' })
        .then(res => res.json())
        .then(data => {
            if (data.status !== 'success') {
                if (syncBadge) syncBadge.textContent = '⚠️ Gagal memuat jadwal';
                return;
            }

            CURRENT_PROMO_RULE = data.special_promo || null;

            if (blockedEl) {
                if (data.blocked) {
                    blockedEl.style.display = 'block';
                    blockedEl.textContent = '🚫 Tanggal ini diblokir oleh admin: ' + (data.blocked_reason || 'Tutup');
                } else {
                    blockedEl.style.display = 'none';
                }
            }

            let html = '';
            const slotsList = data.slots || [];
            if (slotsList.length === 0) {
                html = '<div style="grid-column:1 / -1; padding:16px; text-align:center; background:#F8FAFC; border:1px dashed #CBD5E1; border-radius:10px; color:#64748B;">Belum ada slot jam operasional aktif untuk lapangan ini.</div>';
            }

            let restoredCount = 0;
            slotsList.forEach(slot => {
                const canPick = !!slot.tersedia;
                let cls = 'tersedia';
                if (!canPick) {
                    cls = slot.booked_status ? 'booked' : 'unavailable';
                }
                let checkedAttr = '';
                if (canPick && prevCheckedValues.includes(slot.waktu_mulai) && restoredCount < targetDurasi) {
                    checkedAttr = 'checked';
                    restoredCount++;
                }
                const disabledAttr = canPick ? '' : 'disabled';
                const priceHtml = canPick ? `<span class="slot-price-hint">${formatRupiahJS(slot.harga)}</span>` : '';
                const rangeText = slot.jam + ' - ' + slot.jam_selesai;

                html += `
                    <label class="jadwal-slot ${cls}">
                        <input type="checkbox" name="waktu_slots[]" value="${slot.waktu_mulai}" data-harga="${slot.harga}" data-range="${rangeText}" ${disabledAttr} ${checkedAttr}>
                        <span class="jadwal-slot-inner">
                            <span class="jam-display">${rangeText}</span>
                            <span class="status-display">${slot.reason}</span>
                            ${priceHtml}
                        </span>
                    </label>
                `;
            });

            gridEl.innerHTML = html;
            bindSlotListeners();
            updateTotalSummary();
            if (syncBadge) {
                const tLabel = data.is_holiday ? ' (Hari Libur)' : '';
                syncBadge.textContent = '✅ Live DB · ' + data.lapangan_nama + ' (' + data.hari_indo + tLabel + ')';
            }
        })
        .catch(() => {
            if (syncBadge) syncBadge.textContent = '⚠️ Gangguan koneksi';
        });
}

document.addEventListener('DOMContentLoaded', () => {
    bindSlotListeners();
    updateTotalSummary();

    const tanggalEl = document.getElementById('inputTanggal');
    const durasiEl = document.getElementById('selectDurasi');
    const bookingForm = document.getElementById('bookingForm');

    if (tanggalEl) tanggalEl.addEventListener('change', () => {
        showSlotNotice('');
        loadDynamicSchedule();
    });
    if (durasiEl) durasiEl.addEventListener('change', () => {
        showSlotNotice('');
        loadDynamicSchedule();
    });
    document.querySelectorAll('input[name="lapangan_id"]').forEach(r => {
        r.addEventListener('change', () => {
            showSlotNotice('');
            loadDynamicSchedule();
        });
    });

    if (bookingForm) {
        bookingForm.addEventListener('submit', e => {
            const targetDurasi = getTargetDurasi();
            const checkedCount = document.querySelectorAll('#jadwalGrid input[name="waktu_slots[]"]:checked').length;
            if (checkedCount !== targetDurasi) {
                e.preventDefault();
                showSlotNotice('⚠️ Pilih tepat ' + targetDurasi + ' slot jam bermain sesuai Durasi Bermain (saat ini baru dipilih ' + checkedCount + ' slot).');
                document.getElementById('jadwalGrid')?.scrollIntoView({ behavior: 'smooth', block: 'center' });
            }
        });
    }

    // Periodic background sync every 30s so bookings/cancellations appear in real-time
    if (document.getElementById('jadwalGrid')) {
        loadDynamicSchedule();
        setInterval(loadDynamicSchedule, 30000);
    }
});
</script>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
