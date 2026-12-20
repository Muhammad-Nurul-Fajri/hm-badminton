<?php
/**
 * FILE: pelanggan/pembayaran.php (UPGRADED)
 * FUNGSI: Upload bukti pembayaran (transfer bank) + Validasi batas waktu 10 menit & catatan admin
 */

require_once __DIR__ . '/../config/middleware.php';
requireCustomer();

$reservasi_id = filter_input(INPUT_GET, 'reservasi_id', FILTER_VALIDATE_INT);
if (!$reservasi_id) {
    setFlash('Reservasi tidak valid!', 'error');
    redirect('pelanggan/riwayat.php');
}

$reservasi = getReservasiById($reservasi_id);
if (!$reservasi || $reservasi['user_id'] != $_SESSION['user_id']) {
    setFlash('Reservasi tidak ditemukan!', 'error');
    redirect('pelanggan/riwayat.php');
}

if ($reservasi['status'] === 'cancelled') {
    $kodeCancel = formatReservasiCode($reservasi_id, $reservasi['kode_reservasi'] ?? null);
    setFlash('Reservasi ' . $kodeCancel . ' sudah dibatalkan (termasuk karena batas waktu pembayaran 10 menit habis). Silakan buat reservasi baru.', 'error');
    redirect('pelanggan/riwayat.php');
}

$remainingSec = getReservationPaymentDeadlineSeconds($reservasi);

// Hitung sisa bayar & nominal tetap per jenis pembayaran (otomatis & tidak dapat diubah pengguna)
$totalTagihan = (int) $reservasi['total_harga'];
$totalDibayar = hitungTotalDibayar($reservasi_id);
$sisaBayar = max(0, $totalTagihan - $totalDibayar);
$dpDefaultAmount = min($sisaBayar, (int) ceil($totalTagihan * 0.5));
$fullDefaultAmount = $sisaBayar;
$pelunasanDefaultAmount = $sisaBayar;
$defaultJenis = ($totalDibayar > 0) ? 'pelunasan' : 'dp';
$initialDefaultJumlah = ($defaultJenis === 'dp') ? $dpDefaultAmount : $pelunasanDefaultAmount;

// Ambil riwayat pembayaran
$payments = getPaymentsByReservasi($reservasi_id);

// Proses upload
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['upload_bukti'])) {
    // Re-check reservation expiration right before saving
    $freshRes = getReservasiById($reservasi_id);
    if (!$freshRes || $freshRes['status'] === 'cancelled') {
        setFlash('Waktu pembayaran 10 menit telah habis sehingga reservasi otomatis dibatalkan.', 'error');
        redirect('pelanggan/riwayat.php');
    }

    $jenis = $_POST['jenis'] ?? $defaultJenis;
    if (!in_array($jenis, ['full', 'dp', 'pelunasan'])) {
        $jenis = $defaultJenis;
    }
    if ($totalDibayar > 0 && in_array($jenis, ['full', 'dp'])) {
        $jenis = 'pelunasan';
    } elseif ($totalDibayar == 0 && $jenis === 'pelunasan') {
        $jenis = 'dp';
    }

    // Enforce exact fixed transfer amount per payment type on server (cannot be modified by user)
    if ($jenis === 'dp') {
        $jumlah = $dpDefaultAmount;
    } elseif ($jenis === 'pelunasan') {
        $jumlah = $pelunasanDefaultAmount;
    } else {
        $jumlah = $fullDefaultAmount;
    }

    $errors = [];
    if ($jumlah <= 0) $errors[] = 'Jumlah pembayaran harus lebih dari 0';
    if ($jumlah > $sisaBayar) $errors[] = 'Jumlah melebihi sisa tagihan';
    if (empty($_FILES['bukti_transfer']['name'])) $errors[] = 'Upload bukti transfer wajib diisi';

    if (empty($errors)) {
        $upload = uploadBuktiPembayaran($_FILES['bukti_transfer']);

        if (isset($upload['error'])) {
            $errors[] = $upload['error'];
        } else {
            $payment_id = createPayment($reservasi_id, $jenis, $jumlah, $upload['success']);
            if ($payment_id) {
                setFlash('Bukti pembayaran berhasil diupload! Menunggu verifikasi admin.');
                redirect('pelanggan/riwayat.php');
            } else {
                $errors[] = 'Gagal menyimpan pembayaran';
            }
        }
    }
}

$title = 'Upload Pembayaran - HM Badminton Court';
$active_page = 'riwayat';
require_once __DIR__ . '/../includes/header.php';
?>

<div class="dashboard-layout">
    <?php require_once __DIR__ . '/../includes/sidebar_pelanggan.php'; ?>

    <main class="main-content">
        <header class="page-header">
            <h1>Upload Bukti Pembayaran</h1>
        </header>

        <?php if ($remainingSec !== null): ?>
            <div class="alert alert-warning" style="background:#FEF3C7; border:1px solid #FDE68A; color:#92400E; padding:12px 16px; border-radius:10px; margin-bottom:18px; display:flex; align-items:center; justify-content:space-between; flex-wrap:wrap; gap:10px;">
                <span>⏱️ <strong>Sisa Waktu Pembayaran:</strong> Selesaikan unggah bukti transfer sebelum waktu habis agar reservasi tidak dibatalkan otomatis.</span>
                <strong id="payDeadlineTimer" data-remaining="<?php echo (int) $remainingSec; ?>" style="font-size:1.15rem; color:#B45309;">
                    <?php echo sprintf('%02d:%02d', floor($remainingSec / 60), $remainingSec % 60); ?>
                </strong>
            </div>
        <?php endif; ?>

        <!-- Detail Reservasi -->
        <?php
        $resSlots = getReservasiSlots($reservasi['id'], $reservasi['waktu_mulai'], $reservasi['waktu_selesai']);
        $waktuRingkas = formatSlotsListSummary($resSlots, $reservasi['waktu_mulai'], $reservasi['waktu_selesai']);
        $kodeDisplay = formatReservasiCode($reservasi['id'], $reservasi['kode_reservasi'] ?? null);
        ?>
        <div class="content-section">
            <h2>Detail Reservasi <?php echo renderReservasiCodeBadge($reservasi['id'], $reservasi['kode_reservasi'] ?? null); ?></h2>
            <div class="detail-grid">
                <div class="detail-item">
                    <label>Cabang</label>
                    <p><?php echo htmlspecialchars($reservasi['cabang_nama']); ?></p>
                </div>
                <div class="detail-item">
                    <label>Lapangan</label>
                    <p><?php echo htmlspecialchars($reservasi['lapangan_nama']); ?></p>
                </div>
                <div class="detail-item">
                    <label>Tanggal</label>
                    <p><?php echo htmlspecialchars(getHariIndo($reservasi['tanggal']) . ', ' . formatTanggal($reservasi['tanggal'])); ?></p>
                </div>
                <div class="detail-item">
                    <label>Waktu</label>
                    <p><?php echo htmlspecialchars($waktuRingkas); ?> WIB (<?php echo (int) $reservasi['durasi_jam']; ?> jam)</p>
                </div>
                <div class="detail-item">
                    <label>Total Harga</label>
                    <p class="price-highlight"><?php echo formatRupiah($reservasi['total_harga']); ?></p>
                </div>
                <div class="detail-item">
                    <label>Sudah Dibayar (Verified)</label>
                    <p><?php echo formatRupiah($totalDibayar); ?></p>
                </div>
                <div class="detail-item">
                    <label>Sisa Bayar</label>
                    <p class="price-highlight" style="color: <?php echo $sisaBayar > 0 ? '#e53e3e' : '#38a169'; ?>">
                        <?php echo formatRupiah($sisaBayar); ?>
                    </p>
                </div>
            </div>
        </div>

        <!-- Info Rekening -->
        <div class="content-section">
            <h2>💰 Informasi Pembayaran</h2>
            <div class="bank-info">
                <div class="bank-card">
                    <h4>Bank BNI</h4>
                    <p class="rekening-number">1751870110</p>
                    <p>a.n. Salsabila Putri</p>
                </div>
            </div>
        </div>

        <?php if ($sisaBayar > 0): ?>
        <!-- Form Upload -->
        <div class="content-section">
            <h2>📤 Upload Bukti Transfer</h2>

            <?php if (!empty($errors)): ?>
            <div class="alert alert-danger">
                <ul><?php foreach ($errors as $e) echo "<li>" . htmlspecialchars($e) . "</li>"; ?></ul>
            </div>
            <?php endif; ?>

            <form method="POST" enctype="multipart/form-data">
                <div class="form-row">
                    <div class="form-group">
                        <label>Jenis Pembayaran</label>
                        <select name="jenis" id="jenisPembayaran" required>
                            <option value="dp"
                                    data-amount="<?php echo $dpDefaultAmount; ?>"
                                    data-hint="🔒 Nominal otomatis 50% Uang Muka dari total tagihan (<?php echo htmlspecialchars(formatRupiah($dpDefaultAmount)); ?>) — tidak dapat diubah."
                                    <?php echo $totalDibayar == 0 ? 'selected' : 'disabled'; ?>>
                                Uang Muka 50% (DP 50% · <?php echo formatRupiah($dpDefaultAmount); ?>)
                            </option>
                            <option value="full"
                                    data-amount="<?php echo $fullDefaultAmount; ?>"
                                    data-hint="🔒 Nominal otomatis 100% penuh dari total tagihan (<?php echo htmlspecialchars(formatRupiah($fullDefaultAmount)); ?>) — tidak dapat diubah."
                                    <?php echo $totalDibayar == 0 ? '' : 'disabled'; ?>>
                                Bayar Penuh (100% · <?php echo formatRupiah($fullDefaultAmount); ?>)
                            </option>
                            <option value="pelunasan"
                                    data-amount="<?php echo $pelunasanDefaultAmount; ?>"
                                    data-hint="🔒 Nominal otomatis seluruh sisa tagihan yang belum dibayar (<?php echo htmlspecialchars(formatRupiah($pelunasanDefaultAmount)); ?>) — tidak dapat diubah."
                                    <?php echo $totalDibayar > 0 ? 'selected' : 'disabled'; ?>>
                                Pelunasan Sisa Tagihan (<?php echo formatRupiah($pelunasanDefaultAmount); ?>)
                            </option>
                        </select>
                    </div>
                    <div class="form-group">
                        <label>Jumlah Transfer (Rp) <span style="font-size:0.78rem; color:#64748B; font-weight:500;">(Otomatis &amp; Terkunci)</span></label>
                        <div style="position:relative;">
                            <input type="number" name="jumlah" id="jumlahTransfer" required
                                   value="<?php echo $initialDefaultJumlah; ?>" readonly
                                   aria-readonly="true"
                                   style="background:#F1F5F9; color:#0F172A; font-weight:700; cursor:not-allowed; padding-right:36px;">
                            <i class="bi bi-lock-fill" style="position:absolute; right:12px; top:50%; transform:translateY(-50%); color:#64748B;" title="Nominal terkunci otomatis"></i>
                        </div>
                        <small id="jumlahTransferHint" style="display:block; margin-top:6px; color:#1E40AF; font-weight:600; font-size:0.8rem;"></small>
                    </div>
                </div>
                <div class="form-group">
                    <label>Bukti Transfer (JPG/PNG, max 5MB) <span class="required">*</span></label>
                    <input type="file" name="bukti_transfer" accept="image/jpeg,image/png,image/jpg" required class="file-input">
                </div>
                <div class="form-actions">
                    <a href="<?php echo BASE_URL; ?>pelanggan/riwayat.php" class="btn btn-secondary">← Kembali</a>
                    <button type="submit" name="upload_bukti" class="btn btn-primary btn-lg">📤 Upload Bukti</button>
                </div>
            </form>
        </div>
        <?php else: ?>
        <div class="content-section">
            <div style="background:#DCFCE7; border:1px solid #86EFAC; color:#166534; padding:16px 20px; border-radius:12px; font-weight:600;">
                ✅ Tagihan reservasi ini sudah lunas seluruhnya. Terima kasih!
            </div>
        </div>
        <?php endif; ?>

        <!-- Riwayat Pembayaran -->
        <?php if (!empty($payments)): ?>
        <div class="content-section">
            <h2>📋 Riwayat Pembayaran</h2>
            <div class="table-responsive">
                <table class="data-table">
                    <thead>
                        <tr><th>ID</th><th>Jenis</th><th>Jumlah</th><th>Status</th><th>Catatan Admin</th><th>Tanggal</th><th>Bukti</th></tr>
                    </thead>
                    <tbody>
                        <?php foreach ($payments as $p): ?>
                        <tr>
                            <td>#<?php echo $p['id']; ?></td>
                            <td><?php echo strtoupper($p['jenis']); ?></td>
                            <td><?php echo formatRupiah($p['jumlah']); ?></td>
                            <td><span class="badge badge-<?php echo $p['status']; ?>"><?php echo getVerifStatusLabel($p['status']); ?></span></td>
                            <td><?php echo htmlspecialchars($p['catatan_admin'] ?: '-'); ?></td>
                            <td><?php echo date('d M Y H:i', strtotime($p['created_at'])); ?></td>
                            <td><a href="<?php echo BASE_URL . htmlspecialchars($p['bukti_transfer']); ?>" target="_blank" class="btn btn-sm btn-secondary">Lihat</a></td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
        <?php endif; ?>
    </main>
</div>

<script>
(function() {
    const jenisSel = document.getElementById('jenisPembayaran');
    const jumlahInp = document.getElementById('jumlahTransfer');
    const hintEl = document.getElementById('jumlahTransferHint');

    function syncAmountByPaymentType() {
        if (!jenisSel || !jumlahInp) return;
        const selectedOpt = jenisSel.options[jenisSel.selectedIndex];
        if (!selectedOpt) return;
        const fixedAmt = parseInt(selectedOpt.getAttribute('data-amount') || '0', 10);
        const hintText = selectedOpt.getAttribute('data-hint') || '';
        if (!isNaN(fixedAmt) && fixedAmt > 0) {
            jumlahInp.value = fixedAmt;
            jumlahInp.min = fixedAmt;
            jumlahInp.max = fixedAmt;
        }
        jumlahInp.readOnly = true;
        if (hintEl) {
            hintEl.textContent = hintText;
        }
    }

    if (jenisSel) {
        jenisSel.addEventListener('change', syncAmountByPaymentType);
        syncAmountByPaymentType();
    }
    if (jumlahInp) {
        // Prevent manual keyboard/paste/wheel edits even if attempted
        ['input', 'keydown', 'paste', 'wheel'].forEach(ev => {
            jumlahInp.addEventListener(ev, function(e) {
                e.preventDefault();
                syncAmountByPaymentType();
            });
        });
    }

    const timerEl = document.getElementById('payDeadlineTimer');
    if (!timerEl) return;
    let rem = parseInt(timerEl.getAttribute('data-remaining'), 10);
    const iv = setInterval(() => {
        if (isNaN(rem) || rem <= 0) {
            clearInterval(iv);
            window.location.href = '<?php echo BASE_URL; ?>pelanggan/riwayat.php';
            return;
        }
        rem -= 1;
        const m = Math.floor(rem / 60);
        const s = rem % 60;
        timerEl.textContent = String(m).padStart(2, '0') + ':' + String(s).padStart(2, '0');
    }, 1000);
})();
</script>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
