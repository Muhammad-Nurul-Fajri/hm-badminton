<?php
/**
 * FILE: admin/pembayaran.php (ENHANCED)
 * FUNGSI: Verifikasi, Edit, dan Hapus Pembayaran — terintegrasi penuh dengan database, reservasi, stok sewa, dan /pelanggan/reservasi.php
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

    // 1. Process approve / reject verification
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

    // 2. Process edit payment
    if (isset($_POST['edit_payment'])) {
        $payment_id = (int) ($_POST['payment_id'] ?? 0);
        $jenis = $_POST['jenis'] ?? 'full';
        $jumlah = (int) ($_POST['jumlah'] ?? 0);
        $status = $_POST['status'] ?? 'pending';
        $catatan_admin = trim($_POST['catatan_admin'] ?? '');
        $cancel_if_rejected = !empty($_POST['cancel_if_rejected']);

        $newBuktiPath = null;
        if (!empty($_FILES['bukti_transfer']['name'])) {
            $upload = uploadBuktiPembayaran($_FILES['bukti_transfer']);
            if (isset($upload['error'])) {
                setFlash($upload['error'], 'error');
                redirect('admin/pembayaran.php?status=' . urlencode($_GET['status'] ?? 'pending'));
            }
            $newBuktiPath = $upload['success'];
        }

        $res = updatePaymentRecord($payment_id, $cabang_id, $jenis, $jumlah, $status, $catatan_admin, $_SESSION['user_id'], $newBuktiPath);
        if ($res['success']) {
            if ($status === 'rejected' && $cancel_if_rejected) {
                $p = getPaymentById($payment_id);
                if ($p) {
                    updateReservasiStatus((int) $p['reservasi_id'], 'cancelled');
                    $res['message'] .= ' Reservasi terkait ikut dibatalkan sehingga slot di halaman pelanggan terbuka kembali.';
                }
            }
            setFlash($res['message'], 'success');
        } else {
            setFlash($res['message'], 'error');
        }
        redirect('admin/pembayaran.php?status=' . urlencode($_GET['status'] ?? 'all'));
    }

    // 3. Process delete payment
    if (isset($_POST['delete_payment'])) {
        $payment_id = (int) ($_POST['payment_id'] ?? 0);
        $also_cancel = !empty($_POST['also_cancel_reservasi']);

        $res = deletePaymentRecord($payment_id, $cabang_id, $_SESSION['user_id'], $also_cancel);
        setFlash($res['message'], $res['success'] ? 'success' : 'error');
        redirect('admin/pembayaran.php?status=' . urlencode($_GET['status'] ?? 'all'));
    }
}

$status_filter = $_GET['status'] ?? 'pending';
if (!in_array($status_filter, ['pending', 'verified', 'rejected', 'all'])) {
    $status_filter = 'pending';
}
$page = max(1, (int) ($_GET['page'] ?? 1));
$paginasi = getPaymentsByCabangPaginated($cabang_id, $status_filter, $page, 10);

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

$title = 'Verifikasi & Kelola Pembayaran - Admin';
$active_page = 'pembayaran';
require_once __DIR__ . '/../includes/header.php';
?>

<div class="dashboard-layout">
    <?php require_once __DIR__ . '/../includes/sidebar_admin.php'; ?>

    <main class="main-content">
        <header class="page-header">
            <div>
                <h1>Verifikasi & Kelola Pembayaran</h1>
                <p style="color:#64748B; font-size:0.9rem; margin-top:4px;">Verifikasi bukti transfer, edit nominal/status, atau hapus data pembayaran — otomatis tersinkron dengan status reservasi, jadwal pelanggan, dan stok alat.</p>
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
                                    <?php echo substr($p['waktu_mulai'], 0, 5); ?> - <?php echo substr($p['waktu_selesai'], 0, 5); ?>
                                    (<?php echo (int) $p['durasi_jam']; ?> jam)
                                </p>
                                <p>
                                    Reservasi <a href="<?php echo BASE_URL; ?>admin/reservasi.php?sort=id&dir=ASC">#<?php echo $p['reservasi_id']; ?></a>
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
                            <?php if ($p['status'] === 'pending'): ?>
                                <button type="button" class="btn btn-success" onclick="showVerifModal(<?php echo $p['id']; ?>)">✅ Approve</button>
                                <button type="button" class="btn btn-danger" onclick="showRejectModal(<?php echo $p['id']; ?>)">❌ Reject</button>
                            <?php endif; ?>

                            <button type="button" class="btn btn-primary"
                                onclick='showEditPaymentModal(<?php echo htmlspecialchars(json_encode($p), ENT_QUOTES, "UTF-8"); ?>)'>
                                ✏️ Edit Pembayaran
                            </button>
                            <button type="button" class="btn btn-danger"
                                onclick='showDeletePaymentModal(<?php echo (int) $p["id"]; ?>, <?php echo (int) $p["reservasi_id"]; ?>, <?php echo htmlspecialchars(json_encode($p["user_nama"]), ENT_QUOTES, "UTF-8"); ?>, <?php echo (int) $p["jumlah"]; ?>)'>
                                🗑️ Hapus
                            </button>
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

<!-- Edit Payment Modal -->
<div id="editPaymentModal" class="modal-overlay" style="display:none;">
    <div class="modal-box modal-lg">
        <h3>✏️ Edit Data Pembayaran <span id="edit_pay_title_id"></span></h3>
        <p id="edit_pay_context" style="color:#64748B; font-size:0.9rem; margin-bottom:14px;"></p>
        <form method="POST" enctype="multipart/form-data">
            <?php echo csrfInput(); ?>
            <input type="hidden" name="payment_id" id="edit_payment_id">
            <div class="form-row">
                <div class="form-group">
                    <label>Jenis Pembayaran</label>
                    <select name="jenis" id="edit_jenis" required>
                        <option value="full">Bayar Penuh (FULL)</option>
                        <option value="dp">Uang Muka (DP)</option>
                        <option value="pelunasan">Pelunasan</option>
                    </select>
                </div>
                <div class="form-group">
                    <label>Jumlah Pembayaran (Rp) <span class="required">*</span></label>
                    <input type="number" name="jumlah" id="edit_jumlah" min="1" required>
                </div>
            </div>
            <div class="form-row">
                <div class="form-group">
                    <label>Status Verifikasi</label>
                    <select name="status" id="edit_status" required onchange="toggleRejectCancelOption()">
                        <option value="pending">⏳ Menunggu (Pending)</option>
                        <option value="verified">✅ Terverifikasi (Verified)</option>
                        <option value="rejected">❌ Ditolak (Rejected)</option>
                    </select>
                </div>
                <div class="form-group">
                    <label>Ganti Bukti Transfer (Opsional)</label>
                    <input type="file" name="bukti_transfer" accept="image/jpeg,image/png,image/jpg" class="file-input">
                </div>
            </div>
            <div class="form-group">
                <label>Catatan Admin</label>
                <textarea name="catatan_admin" id="edit_catatan" rows="2" placeholder="Tambahkan catatan admin..."></textarea>
            </div>
            <div class="form-group" id="rejectCancelWrapper" style="display:none; background:#FEF2F2; border:1px solid #FECACA; padding:10px 12px; border-radius:8px;">
                <label style="display:flex; align-items:center; gap:8px; cursor:pointer; margin:0; color:#991B1B; font-weight:600;">
                    <input type="checkbox" name="cancel_if_rejected" value="1">
                    Sekaligus batalkan reservasi terkait (buka kembali slot jadwal di halaman reservasi pelanggan)
                </label>
            </div>
            <div class="modal-actions">
                <button type="button" class="btn btn-secondary" onclick="closeModal('editPaymentModal')">Batal</button>
                <button type="submit" name="edit_payment" value="1" class="btn btn-primary">💾 Simpan Perubahan</button>
            </div>
        </form>
    </div>
</div>

<!-- Delete Payment Modal -->
<div id="deletePaymentModal" class="modal-overlay" style="display:none;">
    <div class="modal-box">
        <h3>🗑️ Hapus Data Pembayaran</h3>
        <p id="delete_pay_info" style="margin-bottom:12px;"></p>
        <form method="POST">
            <?php echo csrfInput(); ?>
            <input type="hidden" name="payment_id" id="delete_payment_id">
            <div style="background:#FFFBEB; border:1px solid #FDE68A; padding:10px 12px; border-radius:8px; margin-bottom:14px; font-size:0.88rem; color:#92400E;">
                Penghapusan pembayaran akan menghitung ulang total terbayar pada reservasi terkait serta menyinkronkan status sewa &amp; stok peralatan di database.
            </div>
            <div class="form-group" style="background:#FEF2F2; border:1px solid #FECACA; padding:10px 12px; border-radius:8px;">
                <label style="display:flex; align-items:center; gap:8px; cursor:pointer; margin:0; color:#991B1B; font-weight:600;">
                    <input type="checkbox" name="also_cancel_reservasi" value="1">
                    Batalkan juga reservasi terkait agar slot jadwal di <code>/pelanggan/reservasi.php</code> langsung tersedia kembali
                </label>
            </div>
            <div class="modal-actions">
                <button type="button" class="btn btn-secondary" onclick="closeModal('deletePaymentModal')">Batal</button>
                <button type="submit" name="delete_payment" value="1" class="btn btn-danger">🗑️ Hapus Permanen</button>
            </div>
        </form>
    </div>
</div>

<!-- Image Preview Modal -->
<div id="imageModal" class="modal-overlay" style="display:none;" onclick="this.style.display='none'">
    <div class="image-modal-box">
        <img id="modalImage" src="" alt="Preview">
    </div>
</div>

<script>
    function showVerifModal(id) {
        document.getElementById('verif_payment_id').value = id;
        document.getElementById('verifModal').style.display = 'flex';
    }
    function showRejectModal(id) {
        document.getElementById('reject_payment_id').value = id;
        document.getElementById('rejectModal').style.display = 'flex';
    }
    function showEditPaymentModal(p) {
        document.getElementById('edit_payment_id').value = p.id;
        document.getElementById('edit_pay_title_id').textContent = '#' + p.id;
        document.getElementById('edit_pay_context').textContent =
            'Reservasi #' + p.reservasi_id + ' · ' + p.user_nama + ' (' + p.lapangan_nama + ', ' + p.tanggal + ') · Tagihan: Rp ' + Number(p.total_harga).toLocaleString('id-ID');
        document.getElementById('edit_jenis').value = p.jenis || 'full';
        document.getElementById('edit_jumlah').value = p.jumlah || 0;
        document.getElementById('edit_status').value = p.status || 'pending';
        document.getElementById('edit_catatan').value = p.catatan_admin || '';
        toggleRejectCancelOption();
        document.getElementById('editPaymentModal').style.display = 'flex';
    }
    function toggleRejectCancelOption() {
        const st = document.getElementById('edit_status').value;
        document.getElementById('rejectCancelWrapper').style.display = (st === 'rejected') ? 'block' : 'none';
    }
    function showDeletePaymentModal(id, reservasiId, userNama, jumlah) {
        document.getElementById('delete_payment_id').value = id;
        document.getElementById('delete_pay_info').innerHTML =
            'Apakah Anda yakin ingin menghapus <strong>Pembayaran #' + id + '</strong> sebesar <strong>Rp ' +
            Number(jumlah).toLocaleString('id-ID') + '</strong> dari <strong>' + userNama + '</strong> (Reservasi #' + reservasiId + ')?';
        document.getElementById('deletePaymentModal').style.display = 'flex';
    }
    function closeModal(id) { document.getElementById(id).style.display = 'none'; }
    function openImageModal(src) {
        document.getElementById('modalImage').src = src;
        document.getElementById('imageModal').style.display = 'flex';
    }
</script>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
