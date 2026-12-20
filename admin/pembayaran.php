<?php
/**
 * FILE: admin/pembayaran.php (ENHANCED)
 * FUNGSI: Verifikasi Pembayaran & Lihat Detail Pembayaran Lengkap — terintegrasi penuh dengan database, reservasi, dan stok peralatan.
 */

require_once __DIR__ . '/../config/middleware.php';
requireAdmin();

$cabang_id = getAdminCabangId();
$db = getDB();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCsrfToken($_POST['csrf_token'] ?? '')) {
        setFlash('Token keamanan tidak valid!', 'error');
        redirect('admin/pembayaran.php?status=' . urlencode($_GET['status'] ?? 'pending'));
    }

    // Process approve / reject verification
    if (isset($_POST['verifikasi'])) {
        $payment_id = (int) ($_POST['payment_id'] ?? 0);
        $status = $_POST['status'] ?? '';
        $catatan = trim($_POST['catatan'] ?? '');

        if ($status === 'rejected' && empty($catatan)) {
            setFlash('Alasan penolakan wajib diisi!', 'error');
            redirect('admin/pembayaran.php?status=' . urlencode($_GET['status'] ?? 'pending'));
        }

        if (in_array($status, ['verified', 'rejected'])) {
            $payment = getPaymentById($payment_id);
            if ($payment) {
                $ok = processPaymentVerificationWithRental($payment_id, $status, $catatan, $_SESSION['user_id']);
                if ($ok) {
                    $msg = $status === 'verified'
                        ? 'Pembayaran #' . $payment_id . ' berhasil diverifikasi! Status reservasi & stok peralatan diperbarui.'
                        : 'Pembayaran #' . $payment_id . ' ditolak dan status sewa disinkronkan.';
                    setFlash($msg, $status === 'verified' ? 'success' : 'error');
                } else {
                    setFlash('Gagal memproses verifikasi pembayaran.', 'error');
                }
            }
        }
        redirect('admin/pembayaran.php?status=' . urlencode($_GET['status'] ?? 'pending'));
    }
}

$status_filter = $_GET['status'] ?? 'pending';
if (!in_array($status_filter, ['pending', 'verified', 'rejected', 'all'])) {
    $status_filter = 'pending';
}
$page = max(1, (int) ($_GET['page'] ?? 1));
$paginasi = getPaymentsByCabangPaginated($cabang_id, $status_filter, $page, 10);
$slotsMap = getReservasiSlotsMap(array_column($paginasi['data'], 'reservasi_id'));

// Count per tab
$stmtCounts = $db->prepare("SELECT p.status, COUNT(*) as cnt
    FROM payments p
    JOIN reservasi r ON p.reservasi_id = r.id
    JOIN lapangan l ON r.lapangan_id = l.id
    WHERE l.cabang_id = ?
    GROUP BY p.status");
$stmtCounts->execute([$cabang_id]);
$counts = ['pending' => 0, 'verified' => 0, 'rejected' => 0];
foreach ($stmtCounts->fetchAll() as $row) {
    $counts[$row['status']] = (int) $row['cnt'];
}
$totalAll = $counts['pending'] + $counts['verified'] + $counts['rejected'];

$title = 'Verifikasi & Detail Pembayaran - Admin';
$active_page = 'pembayaran';
require_once __DIR__ . '/../includes/header.php';
?>

<div class="dashboard-layout">
    <?php require_once __DIR__ . '/../includes/sidebar_admin.php'; ?>

    <main class="main-content">
        <header class="page-header">
            <div>
                <h1>Verifikasi &amp; Detail Pembayaran</h1>
                <p style="color:#64748B; font-size:0.9rem; margin-top:4px;">Verifikasi bukti transfer dan tinjau rincian lengkap pembayaran — otomatis tersinkron dengan status reservasi, jadwal pelanggan, dan stok alat.</p>
            </div>
            <span class="badge badge-info"><?php echo $paginasi['total']; ?> data</span>
        </header>

        <div class="content-section">
            <div class="filter-tabs">
                <a href="?status=pending" class="tab <?php echo $status_filter === 'pending' ? 'active' : ''; ?>">⏳ Menunggu (<?php echo $counts['pending']; ?>)</a>
                <a href="?status=verified" class="tab <?php echo $status_filter === 'verified' ? 'active' : ''; ?>">✅ Terverifikasi (<?php echo $counts['verified']; ?>)</a>
                <a href="?status=rejected" class="tab <?php echo $status_filter === 'rejected' ? 'active' : ''; ?>">❌ Ditolak (<?php echo $counts['rejected']; ?>)</a>
                <a href="?status=all" class="tab <?php echo $status_filter === 'all' ? 'active' : ''; ?>">📋 Semua (<?php echo $totalAll; ?>)</a>
            </div>
        </div>

        <?php if (empty($paginasi['data'])): ?>
            <div class="content-section">
                <div class="empty-state">
                    <span>💳</span>
                    <p>Tidak ada data pembayaran pada kategori ini.</p>
                </div>
            </div>
        <?php else: ?>
            <div class="payments-admin-list">
                <?php foreach ($paginasi['data'] as $p): ?>
                    <?php
                    $rental = getRentalByBookingId($p['reservasi_id']);
                    $rental_details = $rental ? getRentalDetailsWithEquipment($rental['rental_id']) : [];
                    $allPaymentsForRes = getPaymentsByReservasi($p['reservasi_id']);
                    $kodeRes = formatReservasiCode($p['reservasi_id'], $p['kode_reservasi'] ?? null);
                    $waktuRingkas = formatSlotsListSummary($slotsMap[$p['reservasi_id']] ?? [], $p['waktu_mulai'], $p['waktu_selesai']);
                    $rentalFee = $rental ? (int) $rental['total_rental_fee'] : 0;
                    $courtFee = max(0, (int) $p['total_harga'] - $rentalFee);
                    $sisaBayar = max(0, (int) $p['total_harga'] - (int) $p['total_dibayar']);

                    $detailPayload = $p;
                    $detailPayload['kode_reservasi'] = $kodeRes;
                    $detailPayload['waktu_ringkas'] = $waktuRingkas;
                    $detailPayload['tanggal_formatted'] = getHariIndo($p['tanggal']) . ', ' . formatTanggal($p['tanggal']);
                    $detailPayload['status_label'] = getVerifStatusLabel($p['status']);
                    $detailPayload['reservasi_status_label'] = getStatusLabel($p['reservasi_status']);
                    $detailPayload['payment_status_label'] = getPaymentStatusLabel($p['reservasi_payment_status']);
                    $detailPayload['rental_info'] = $rental ? [
                        'rental_code' => '#RNT-' . str_pad($rental['rental_id'], 4, '0', STR_PAD_LEFT),
                        'rental_status' => $rental['rental_status'],
                        'total_rental_fee' => $rentalFee,
                        'items' => $rental_details
                    ] : null;
                    $detailPayload['court_fee'] = $courtFee;
                    $detailPayload['sisa_bayar'] = $sisaBayar;
                    $detailPayload['all_payments'] = array_map(function ($ap) {
                        return [
                            'id' => (int) $ap['id'],
                            'jenis' => strtoupper($ap['jenis']),
                            'jumlah' => (int) $ap['jumlah'],
                            'status' => $ap['status'],
                            'status_label' => getVerifStatusLabel($ap['status']),
                            'catatan_admin' => $ap['catatan_admin'] ?? '',
                            'created_at' => date('d M Y H:i', strtotime($ap['created_at']))
                        ];
                    }, $allPaymentsForRes);
                    $detailPayload['created_formatted'] = date('d M Y H:i', strtotime($p['created_at']));
                    $detailPayload['updated_formatted'] = !empty($p['updated_at']) ? date('d M Y H:i', strtotime($p['updated_at'])) : '-';
                    $detailPayload['bukti_url'] = !empty($p['bukti_transfer']) ? (BASE_URL . $p['bukti_transfer']) : '';
                    ?>
                    <div class="content-section payment-admin-card">
                        <div class="payment-header">
                            <div>
                                <div style="display:flex; align-items:center; gap:8px; flex-wrap:wrap; margin-bottom:6px;">
                                    <h4 style="margin:0;">Pembayaran #<?php echo $p['id']; ?> — <?php echo strtoupper($p['jenis']); ?></h4>
                                    <span class="badge badge-<?php echo $p['status']; ?>"><?php echo getVerifStatusLabel($p['status']); ?></span>
                                    <span class="badge <?php echo getStatusBadgeClass($p['reservasi_status']); ?>">Reservasi: <?php echo getStatusLabel($p['reservasi_status']); ?></span>
                                    <span class="badge <?php echo getPaymentStatusBadgeClass($p['reservasi_payment_status']); ?>">Tagihan: <?php echo getPaymentStatusLabel($p['reservasi_payment_status']); ?></span>
                                </div>
                                <p>👤 <?php echo htmlspecialchars($p['user_nama']); ?> · 📱 <?php echo htmlspecialchars($p['no_telepon']); ?></p>
                                <p>🏸 <?php echo htmlspecialchars($p['lapangan_nama']); ?> · <?php echo formatTanggal($p['tanggal']); ?> ·
                                    <?php echo htmlspecialchars($waktuRingkas); ?> WIB
                                    (<?php echo (int) $p['durasi_jam']; ?> jam)
                                </p>
                                <p>
                                    Reservasi <a href="<?php echo BASE_URL; ?>admin/reservasi.php?q=<?php echo urlencode($kodeRes); ?>&sort=id&dir=ASC"><?php echo renderReservasiCodeBadge($p['reservasi_id'], $kodeRes); ?></a>
                                    · Total Tagihan: <strong><?php echo formatRupiah($p['total_harga']); ?></strong>
                                    · Terbayar Verified: <strong style="color:#16A34A;"><?php echo formatRupiah($p['total_dibayar']); ?></strong>
                                </p>
                                <?php if (!empty($rental_details)): ?>
                                    <div style="margin-top:8px; padding:8px 12px; background:#F8FAFC; border:1px solid #E2E8F0; border-radius:8px; font-size:0.85rem;">
                                        <strong>🎾 Sewa Peralatan (#RNT-<?php echo str_pad($rental['rental_id'], 4, '0', STR_PAD_LEFT); ?> · <?php echo strtoupper($rental['rental_status']); ?>):</strong>
                                        <?php
                                        $eqStrings = [];
                                        foreach ($rental_details as $rd) {
                                            $eqStrings[] = htmlspecialchars($rd['equipment_name']) . ' x' . (int) $rd['quantity'];
                                        }
                                        echo implode(', ', $eqStrings);
                                        ?>
                                    </div>
                                <?php endif; ?>
                            </div>
                            <div class="payment-amount">
                                <h3><?php echo formatRupiah($p['jumlah']); ?></h3>
                                <small>Dibuat: <?php echo date('d M Y H:i', strtotime($p['created_at'])); ?></small>
                            </div>
                        </div>

                        <div class="bukti-section">
                            <p><strong>Bukti Transfer:</strong></p>
                            <?php if (!empty($p['bukti_transfer'])): ?>
                                <img src="<?php echo BASE_URL . htmlspecialchars($p['bukti_transfer']); ?>" alt="Bukti" class="bukti-preview"
                                    onclick="openImageModal(this.src)">
                            <?php else: ?>
                                <span class="text-muted">Tidak ada gambar bukti.</span>
                            <?php endif; ?>
                        </div>

                        <?php if (!empty($p['catatan_admin'])): ?>
                            <div class="catatan-admin" style="margin-bottom:12px;">
                                <strong>Catatan Admin:</strong> <?php echo htmlspecialchars($p['catatan_admin']); ?>
                            </div>
                        <?php endif; ?>

                        <div class="verifikasi-actions" style="display:flex; gap:8px; flex-wrap:wrap; align-items:center;">
                            <button type="button" class="btn btn-primary"
                                onclick='showPaymentDetailModal(<?php echo htmlspecialchars(json_encode($detailPayload), ENT_QUOTES, "UTF-8"); ?>)'>
                                <i class="bi bi-eye-fill"></i> Lihat Detail Pembayaran
                            </button>

                            <?php if ($p['status'] === 'pending'): ?>
                                <button type="button" class="btn btn-success" onclick="showVerifModal(<?php echo $p['id']; ?>)">✅ Approve</button>
                                <button type="button" class="btn btn-danger" onclick="showRejectModal(<?php echo $p['id']; ?>)">❌ Reject</button>
                            <?php endif; ?>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>

            <?php echo renderPagination($paginasi, BASE_URL . 'admin/pembayaran.php?status=' . urlencode($status_filter)); ?>
        <?php endif; ?>
    </main>
</div>

<!-- Approve Modal -->
<div id="verifModal" class="modal-overlay" style="display:none;">
    <div class="modal-box">
        <h3>✅ Konfirmasi Verifikasi</h3>
        <p>Apakah Anda yakin ingin <strong>menyetujui</strong> pembayaran ini?</p>
        <form method="POST" id="verifForm">
            <?php echo csrfInput(); ?>
            <input type="hidden" name="payment_id" id="verif_payment_id">
            <input type="hidden" name="status" value="verified">
            <div class="form-group">
                <label>Catatan (opsional)</label>
                <textarea name="catatan" rows="2" placeholder="Contoh: Nominal sesuai"></textarea>
            </div>
            <div class="modal-actions">
                <button type="button" class="btn btn-secondary" onclick="closeModal('verifModal')">Batal</button>
                <button type="submit" name="verifikasi" value="1" class="btn btn-success">✅ Approve</button>
            </div>
        </form>
    </div>
</div>

<!-- Reject Modal -->
<div id="rejectModal" class="modal-overlay" style="display:none;">
    <div class="modal-box">
        <h3>❌ Tolak Pembayaran</h3>
        <p>Masukkan alasan penolakan:</p>
        <form method="POST" id="rejectForm">
            <?php echo csrfInput(); ?>
            <input type="hidden" name="payment_id" id="reject_payment_id">
            <input type="hidden" name="status" value="rejected">
            <div class="form-group">
                <label>Alasan Penolakan <span class="required">*</span></label>
                <textarea name="catatan" rows="3" required placeholder="Contoh: Nominal tidak sesuai / bukti tidak jelas"></textarea>
            </div>
            <div class="modal-actions">
                <button type="button" class="btn btn-secondary" onclick="closeModal('rejectModal')">Batal</button>
                <button type="submit" name="verifikasi" value="1" class="btn btn-danger">❌ Tolak</button>
            </div>
        </form>
    </div>
</div>

<!-- View Full Payment Details Modal -->
<div id="detailPaymentModal" class="modal-overlay" style="display:none;">
    <div class="modal-box modal-lg" style="max-width:780px;">
        <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:8px; margin-bottom:12px;">
            <h3 style="margin:0;"><i class="bi bi-receipt-cutoff text-primary"></i> Detail Lengkap Pembayaran <span id="dp_title_id"></span></h3>
            <span id="dp_status_badge" class="badge"></span>
        </div>
        <div id="dp_content"></div>
        <div class="modal-actions" style="justify-content:space-between; margin-top:16px;">
            <div id="dp_quick_verif" style="display:flex; gap:8px; flex-wrap:wrap;"></div>
            <button type="button" class="btn btn-secondary" onclick="closeModal('detailPaymentModal')">Tutup</button>
        </div>
    </div>
</div>

<!-- Image Preview Modal -->
<div id="imageModal" class="modal-overlay" style="display:none;" onclick="this.style.display='none'">
    <div class="image-modal-box">
        <img id="modalImage" src="" alt="Preview">
    </div>
</div>

<script>
    function fmtRp(val) {
        return 'Rp ' + Number(val || 0).toLocaleString('id-ID');
    }
    function escHtml(txt) {
        const d = document.createElement('div');
        d.textContent = txt == null ? '' : String(txt);
        return d.innerHTML;
    }
    function showVerifModal(id) {
        document.getElementById('verif_payment_id').value = id;
        document.getElementById('verifModal').style.display = 'flex';
    }
    function showRejectModal(id) {
        document.getElementById('reject_payment_id').value = id;
        document.getElementById('rejectModal').style.display = 'flex';
    }
    function showPaymentDetailModal(p) {
        document.getElementById('dp_title_id').textContent = '#' + p.id + ' (' + p.kode_reservasi + ')';
        const stBadge = document.getElementById('dp_status_badge');
        stBadge.className = 'badge badge-' + (p.status || 'pending');
        stBadge.textContent = p.status_label || String(p.status).toUpperCase();

        const jenisMap = { full: 'Bayar Penuh (100%)', dp: 'Uang Muka 50% (DP)', pelunasan: 'Pelunasan Sisa Tagihan' };
        const jenisText = jenisMap[p.jenis] || String(p.jenis || '').toUpperCase();

        let rentalHtml = '';
        if (p.rental_info && p.rental_info.items && p.rental_info.items.length > 0) {
            const rows = p.rental_info.items.map(it =>
                `<tr>
                    <td>${escHtml(it.equipment_name)}</td>
                    <td style="text-align:center;">${it.quantity}</td>
                    <td>${fmtRp(it.unit_price)}</td>
                    <td><strong>${fmtRp(it.subtotal)}</strong></td>
                    <td><span class="badge badge-info">${escHtml(it.item_status || 'pending')}</span></td>
                </tr>`
            ).join('');
            rentalHtml = `
                <div style="margin-top:16px;">
                    <h4 style="margin:0 0 8px; font-size:0.95rem;"><i class="bi bi-bag-check-fill text-primary"></i> Rincian Sewa Peralatan (${escHtml(p.rental_info.rental_code)} · ${escHtml(String(p.rental_info.rental_status).toUpperCase())})</h4>
                    <div class="table-responsive">
                        <table class="data-table" style="font-size:0.84rem;">
                            <thead><tr><th>Peralatan</th><th style="text-align:center;">Qty</th><th>Harga/Sesi</th><th>Subtotal</th><th>Status Item</th></tr></thead>
                            <tbody>${rows}</tbody>
                        </table>
                    </div>
                </div>
            `;
        }

        let historyHtml = '';
        if (p.all_payments && p.all_payments.length > 0) {
            const hRows = p.all_payments.map(ap =>
                `<tr style="${Number(ap.id) === Number(p.id) ? 'background:#EFF6FF; font-weight:600;' : ''}">
                    <td>#${ap.id}</td>
                    <td>${escHtml(ap.jenis)}</td>
                    <td>${fmtRp(ap.jumlah)}</td>
                    <td><span class="badge badge-${escHtml(ap.status)}">${escHtml(ap.status_label)}</span></td>
                    <td>${escHtml(ap.created_at)}</td>
                    <td>${escHtml(ap.catatan_admin || '-')}</td>
                </tr>`
            ).join('');
            historyHtml = `
                <div style="margin-top:16px;">
                    <h4 style="margin:0 0 8px; font-size:0.95rem;"><i class="bi bi-clock-history text-primary"></i> Seluruh Riwayat Pembayaran Reservasi ${escHtml(p.kode_reservasi)}</h4>
                    <div class="table-responsive">
                        <table class="data-table" style="font-size:0.84rem;">
                            <thead><tr><th>ID</th><th>Jenis</th><th>Nominal</th><th>Status</th><th>Tanggal</th><th>Catatan Admin</th></tr></thead>
                            <tbody>${hRows}</tbody>
                        </table>
                    </div>
                </div>
            `;
        }

        const buktiBlock = p.bukti_url
            ? `<div style="margin-top:12px;">
                    <label style="display:block; font-size:0.8rem; color:#64748B; font-weight:600; margin-bottom:6px;">Bukti Transfer (Klik untuk memperbesar)</label>
                    <img src="${escHtml(p.bukti_url)}" alt="Bukti Transfer" style="max-width:100%; max-height:240px; border-radius:10px; border:1px solid #CBD5E1; cursor:pointer;" onclick="openImageModal('${escHtml(p.bukti_url)}')">
               </div>`
            : `<p class="text-muted">Tidak ada file bukti transfer.</p>`;

        document.getElementById('dp_content').innerHTML = `
            <div class="detail-grid">
                <div class="detail-item"><label>Kode Reservasi</label><p><strong>${escHtml(p.kode_reservasi)}</strong></p></div>
                <div class="detail-item"><label>Pelanggan</label><p>${escHtml(p.user_nama)} (${escHtml(p.no_telepon)})</p></div>
                <div class="detail-item"><label>Email Pelanggan</label><p>${escHtml(p.user_email || '-')}</p></div>
                <div class="detail-item"><label>Cabang &amp; Lokasi</label><p>${escHtml(p.cabang_nama || '-')} · ${escHtml(p.cabang_alamat || '')}</p></div>
                <div class="detail-item"><label>Lapangan</label><p>${escHtml(p.lapangan_nama)}</p></div>
                <div class="detail-item"><label>Jadwal Main</label><p>${escHtml(p.tanggal_formatted)} · ${escHtml(p.waktu_ringkas)} WIB (${p.durasi_jam} jam)</p></div>
                <div class="detail-item"><label>Status Reservasi</label><p>${escHtml(p.reservasi_status_label)} (${escHtml(p.payment_status_label)})</p></div>
                <div class="detail-item"><label>Jenis Pembayaran</label><p>${escHtml(jenisText)}</p></div>
                <div class="detail-item"><label>Nominal Transaksi Ini</label><p><strong style="color:#E11D48; font-size:1.05rem;">${fmtRp(p.jumlah)}</strong></p></div>
                <div class="detail-item"><label>Rincian Tagihan</label><p>Lapangan: ${fmtRp(p.court_fee)} · Alat: ${fmtRp(p.rental_info ? p.rental_info.total_rental_fee : 0)}</p></div>
                <div class="detail-item"><label>Total Tagihan / Terbayar / Sisa</label><p><strong>${fmtRp(p.total_harga)}</strong> / <span style="color:#16A34A;">${fmtRp(p.total_dibayar)}</span> / <span style="color:#DC2626;">${fmtRp(p.sisa_bayar)}</span></p></div>
                <div class="detail-item"><label>Waktu Upload &amp; Verifikator</label><p>${escHtml(p.created_formatted)} · Verifikator: ${escHtml(p.verified_by_nama || '-')} (${escHtml(p.updated_formatted)})</p></div>
                ${p.catatan_admin ? `<div class="detail-item" style="grid-column:1/-1;"><label>Catatan Admin</label><p>${escHtml(p.catatan_admin)}</p></div>` : ''}
                ${p.reservasi_catatan ? `<div class="detail-item" style="grid-column:1/-1;"><label>Catatan Reservasi</label><p style="white-space:pre-line;">${escHtml(p.reservasi_catatan)}</p></div>` : ''}
            </div>
            ${buktiBlock}
            ${rentalHtml}
            ${historyHtml}
        `;

        const quickVerifEl = document.getElementById('dp_quick_verif');
        if (p.status === 'pending') {
            quickVerifEl.innerHTML = `
                <button type="button" class="btn btn-success" onclick="closeModal('detailPaymentModal'); showVerifModal(${p.id});">✅ Approve Pembayaran Ini</button>
                <button type="button" class="btn btn-danger" onclick="closeModal('detailPaymentModal'); showRejectModal(${p.id});">❌ Tolak Pembayaran Ini</button>
            `;
        } else {
            quickVerifEl.innerHTML = '';
        }

        document.getElementById('detailPaymentModal').style.display = 'flex';
    }
    function closeModal(id) { document.getElementById(id).style.display = 'none'; }
    function openImageModal(src) {
        document.getElementById('modalImage').src = src;
        document.getElementById('imageModal').style.display = 'flex';
    }
</script>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
