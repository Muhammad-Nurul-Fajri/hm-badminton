<?php
/**
 * FILE: pelanggan/riwayat.php (UPGRADED)
 * FUNGSI: Menampilkan riwayat reservasi pelanggan + Batas Waktu Pembayaran 10 Menit (Auto-Cancel)
 */

require_once __DIR__ . '/../config/middleware.php';
requireCustomer();

$db = getDB();

// Lightweight AJAX endpoint when countdown hits 00:00
if (isset($_GET['ajax_expire'])) {
    header('Content-Type: application/json');
    $cancelledCount = cancelExpiredUnpaidReservations($db);
    $ongoing = getOngoingReservasiSummaryByUser($_SESSION['user_id']);
    echo json_encode(['status' => 'success', 'cancelled' => $cancelledCount, 'ongoing' => $ongoing]);
    exit;
}

// Ambil semua reservasi milik pelanggan yang sedang login (tersinkron dengan DB & admin/reservasi.php)
$reservasi = getReservasiByUser($_SESSION['user_id']);
$slotsMap = getReservasiSlotsMap(array_column($reservasi, 'id'));
$totalReservasi = count($reservasi);

$title = 'Riwayat Reservasi - HM Badminton Court';
$active_page = 'riwayat';

require_once __DIR__ . '/../includes/header.php';
?>

<style>
    .countdown-pill {
        display: inline-flex;
        align-items: center;
        gap: 5px;
        padding: 4px 10px;
        border-radius: 999px;
        font-size: 0.78rem;
        font-weight: 700;
        background: #FEF3C7;
        color: #92400E;
        border: 1px solid #FDE68A;
        margin-top: 4px;
    }

    .countdown-pill.urgent {
        background: #FEE2E2;
        color: #991B1B;
        border-color: #FECACA;
        animation: pulseWarn 1.2s infinite;
    }

    @keyframes pulseWarn {

        0%,
        100% {
            opacity: 1;
        }

        50% {
            opacity: 0.7;
        }
    }

    .policy-banner {
        display: flex;
        align-items: center;
        gap: 12px;
        background: #EFF6FF;
        border: 1px solid #BFDBFE;
        color: #1E3A8A;
        padding: 12px 16px;
        border-radius: 12px;
        margin-bottom: 18px;
        font-size: 0.9rem;
    }
</style>

<div class="dashboard-layout">
    <?php require_once __DIR__ . '/../includes/sidebar_pelanggan.php'; ?>

    <main class="main-content">
        <header class="page-header">
            <h1>Riwayat Reservasi</h1>
        </header>

        <div class="policy-banner">
            <span style="font-size:1.3rem;">⏱️</span>
            <div>
                <strong>Kebijakan Batas Pembayaran 10 Menit:</strong>
                Reservasi berstatus <em>Menunggu</em> yang belum
                diunggah bukti pembayarannya dalam waktu <strong>10 menit</strong>
                sejak dibuat akan <strong>dibatalkan secara otomatis</strong>
                agar slot jadwal dapat digunakan pelanggan lain.
            </div>
        </div>

        <div class="content-section">
            <?php if (empty($reservasi)): ?>
                <div class="empty-state">
                    <span>📋</span>
                    <p>Belum ada reservasi</p>
                    <a href="<?php echo BASE_URL; ?>pelanggan/reservasi.php" class="btn btn-primary">
                        Buat Reservasi
                    </a>
                </div>
            <?php else: ?>
                <div class="table-responsive">
                    <table class="data-table">
                        <thead>
                            <tr>
                                <th style="width:50px;">No</th>
                                <th>Kode</th>
                                <th>Cabang &amp; Lapangan</th>
                                <th>Tanggal &amp; Waktu</th>
                                <th>Durasi</th>
                                <th>Total</th>
                                <th>Status</th>
                                <th>Bayar</th>
                                <th>Batas Waktu Bayar</th>
                                <th>Aksi</th>
                            </tr>
                        </thead>

                        <tbody>
                            <?php foreach ($reservasi as $index => $r): ?>
                                <?php
                                $nomorReservasi = $index + 1;
                                $waktuRingkas = formatSlotsListSummary($slotsMap[$r['id']] ?? [], $r['waktu_mulai'], $r['waktu_selesai']);
                                $remainingSec = getReservationPaymentDeadlineSeconds($r);
                                $paymentsForRes = getPaymentsByReservasi($r['id']);

                                $hasPendingProof = false;
                                $hasRejectedProof = false;

                                foreach ($paymentsForRes as $pf) {
                                    if ($pf['status'] === 'pending') {
                                        $hasPendingProof = true;
                                    }

                                    if ($pf['status'] === 'rejected') {
                                        $hasRejectedProof = true;
                                    }
                                }

                                $rental = getRentalByBookingId($r['id']);
                                $rentalItems = $rental
                                    ? getRentalDetailsWithEquipment($rental['rental_id'])
                                    : [];
                                ?>

                                <tr id="row-res-<?php echo (int) $r['id']; ?>">
                                    <td><strong><?php echo $nomorReservasi; ?></strong></td>
                                    <td><?php echo renderReservasiCodeBadge($r['id'], $r['kode_reservasi'] ?? null); ?></td>

                                    <td>
                                        <strong>
                                            <?php echo htmlspecialchars($r['cabang_nama'] ?? '-'); ?>
                                        </strong><br>

                                        <small style="color:#64748B;">
                                            <?php echo htmlspecialchars($r['lapangan_nama'] ?? '-'); ?>
                                        </small>

                                        <?php if (!empty($rentalItems)): ?>
                                            <div style="font-size:0.75rem; color:#475569; margin-top:3px;">
                                                🎾 <?php echo count($rentalItems); ?> item alat disewa
                                            </div>
                                        <?php endif; ?>
                                    </td>

                                    <td>
                                        <?php
                                        echo htmlspecialchars(
                                            getHariIndo($r['tanggal']) . ', ' .
                                            formatTanggal($r['tanggal'])
                                        );
                                        ?><br>

                                        <small style="color:#475569;">
                                            <?php echo htmlspecialchars($waktuRingkas); ?> WIB
                                        </small>
                                    </td>

                                    <td>
                                        <?php echo (int) $r['durasi_jam']; ?> jam
                                    </td>

                                    <td>
                                        <strong>
                                            <?php echo htmlspecialchars(formatRupiah($r['total_harga'])); ?>
                                        </strong>
                                    </td>

                                    <td>
                                        <span id="status-badge-<?php echo (int) $r['id']; ?>"
                                            class="badge <?php echo htmlspecialchars(getStatusBadgeClass($r['status'])); ?>">
                                            <?php echo htmlspecialchars(getStatusLabel($r['status'])); ?>
                                        </span>
                                    </td>

                                    <td>
                                        <span
                                            class="badge <?php echo htmlspecialchars(getPaymentStatusBadgeClass($r['payment_status'])); ?>">
                                            <?php echo htmlspecialchars(getPaymentStatusLabel($r['payment_status'])); ?>
                                        </span>

                                        <?php if ($r['payment_status'] === 'dp_paid' && $r['status'] !== 'cancelled'): ?>
                                            <?php $sisaBayarRow = max(0, (int) $r['total_harga'] - hitungTotalDibayar($r['id'])); ?>
                                            <?php if ($sisaBayarRow > 0): ?>
                                                <br>
                                                <small style="color:#B45309; font-weight:600;">
                                                    Sisa: <?php echo htmlspecialchars(formatRupiah($sisaBayarRow)); ?>
                                                </small>
                                            <?php endif; ?>
                                            <?php if ($hasRejectedProof): ?>
                                                <br>
                                                <small style="color:#DC2626; font-weight:600;">
                                                    Bukti pelunasan ditolak — unggah ulang
                                                </small>
                                            <?php endif; ?>
                                        <?php elseif ($hasRejectedProof && $r['payment_status'] === 'unpaid'): ?>
                                            <br>
                                            <small style="color:#DC2626; font-weight:600;">
                                                Bukti ditolak — unggah ulang
                                            </small>
                                        <?php endif; ?>
                                    </td>

                                    <td>
                                        <?php if ($remainingSec !== null): ?>
                                            <div class="countdown-pill <?php echo $remainingSec <= 180 ? 'urgent' : ''; ?>"
                                                data-res-id="<?php echo (int) $r['id']; ?>"
                                                data-remaining="<?php echo (int) $remainingSec; ?>">
                                                ⏱️
                                                <span class="cd-text">
                                                    <?php
                                                    echo sprintf(
                                                        '%02d:%02d',
                                                        floor($remainingSec / 60),
                                                        $remainingSec % 60
                                                    );
                                                    ?>
                                                </span>
                                            </div>

                                        <?php elseif ($r['payment_status'] === 'dp_paid' && $r['status'] !== 'cancelled'): ?>
                                            <?php if ($hasPendingProof): ?>
                                                <span class="badge badge-info">
                                                    ⏳ Verifikasi Pelunasan
                                                </span>
                                            <?php else: ?>
                                                <span class="badge badge-pending">
                                                    💳 Menunggu Pelunasan
                                                </span>
                                            <?php endif; ?>

                                        <?php elseif ($r['status'] === 'pending' && $hasPendingProof): ?>
                                            <span class="badge badge-info">
                                                ⏳ Menunggu Verifikasi
                                            </span>

                                        <?php elseif ($r['status'] === 'cancelled'): ?>
                                            <small style="color:#94A3B8;">
                                                Dibatalkan
                                            </small>

                                        <?php else: ?>
                                            <small style="color:#16A34A; font-weight:600;">
                                                ✓ Selesai
                                            </small>
                                        <?php endif; ?>
                                    </td>

                                    <td class="action-cell" id="actions-<?php echo (int) $r['id']; ?>">
                                        <?php if ($r['status'] === 'pending' && $r['payment_status'] === 'unpaid'): ?>

                                            <a href="<?php echo BASE_URL; ?>pelanggan/pembayaran.php?reservasi_id=<?php echo (int) $r['id']; ?>"
                                                class="btn btn-sm btn-primary">
                                                💳 <?php echo $hasPendingProof ? 'Detail Bayar' : 'Bayar'; ?>
                                            </a>

                                            <a href="<?php echo BASE_URL; ?>pelanggan/batal.php?id=<?php echo (int) $r['id']; ?>"
                                                class="btn btn-sm btn-danger"
                                                onclick="return confirm('Yakin batalkan reservasi ini?')">
                                                ✕ Batal
                                            </a>

                                        <?php elseif ($r['payment_status'] === 'dp_paid' && $r['status'] !== 'cancelled'): ?>

                                            <div style="display:flex; gap:6px; flex-wrap:wrap; align-items:center;">
                                                <a href="<?php echo BASE_URL; ?>pelanggan/pembayaran.php?reservasi_id=<?php echo (int) $r['id']; ?>"
                                                    class="btn btn-sm btn-primary">
                                                    💳 <?php echo $hasPendingProof ? 'Detail Pelunasan' : 'Ajukan Pelunasan'; ?>
                                                </a>

                                                <?php if ($r['status'] === 'confirmed' || $r['status'] === 'completed'): ?>
                                                    <a href="<?php echo BASE_URL; ?>pelanggan/tiket.php?id=<?php echo (int) $r['id']; ?>"
                                                        class="btn btn-sm btn-success">
                                                        🎫 Tiket
                                                    </a>
                                                <?php endif; ?>
                                            </div>

                                        <?php elseif (
                                            $r['status'] === 'confirmed' ||
                                            $r['status'] === 'completed' ||
                                            $r['payment_status'] === 'paid'
                                        ): ?>

                                            <a href="<?php echo BASE_URL; ?>pelanggan/tiket.php?id=<?php echo (int) $r['id']; ?>"
                                                class="btn btn-sm btn-success">
                                                🎫 Tiket
                                            </a>

                                        <?php else: ?>
                                            <span style="color:#CBD5E1;">—</span>
                                        <?php endif; ?>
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

<script>
    (function () {
        const pills = document.querySelectorAll('.countdown-pill[data-remaining]');
        if (!pills.length) return;

        let expiringTriggered = false;

        function formatMMSS(sec) {
            const m = Math.floor(sec / 60);
            const s = sec % 60;

            return String(m).padStart(2, '0') + ':' +
                String(s).padStart(2, '0');
        }

        function updateSidebarOngoingBadge(ongoing) {
            const tabEl = document.getElementById('sidebarRiwayatTab');
            const badgeEl = document.getElementById('sidebarOngoingBadge');
            if (!ongoing || !ongoing.total) {
                if (badgeEl) badgeEl.remove();
                if (tabEl) tabEl.setAttribute('title', 'Riwayat Reservasi');
                return;
            }
            if (tabEl && ongoing.tooltip) {
                tabEl.setAttribute('title', ongoing.tooltip);
            }
            if (badgeEl) {
                badgeEl.className = 'nav-badge nav-badge-' + (ongoing.badge_type || 'active');
                badgeEl.textContent = ongoing.badge_text;
            }
        }

        function triggerServerExpire(pill) {
            const resId = pill.getAttribute('data-res-id');

            if (!expiringTriggered) {
                expiringTriggered = true;

                fetch('?ajax_expire=1', { cache: 'no-store' })
                    .then(r => r.json())
                    .then(data => {
                        if (data && data.ongoing) {
                            updateSidebarOngoingBadge(data.ongoing);
                        }
                    })
                    .catch(() => { })
                    .finally(() => {
                        expiringTriggered = false;
                    });
            }

            pill.outerHTML =
                '<small style="color:#DC2626; font-weight:700;">⏱️ Kedaluwarsa (Dibatalkan)</small>';

            const badge = document.getElementById('status-badge-' + resId);

            if (badge) {
                badge.className = 'badge badge-cancelled';
                badge.textContent = 'Dibatalkan';
            }

            const actions = document.getElementById('actions-' + resId);

            if (actions) {
                actions.innerHTML = '<span style="color:#CBD5E1;">—</span>';
            }
        }

        setInterval(() => {
            document.querySelectorAll('.countdown-pill[data-remaining]').forEach(pill => {
                let rem = parseInt(pill.getAttribute('data-remaining'), 10);

                if (isNaN(rem) || rem <= 0) {
                    triggerServerExpire(pill);
                    return;
                }

                rem -= 1;
                pill.setAttribute('data-remaining', rem);

                const txt = pill.querySelector('.cd-text');

                if (txt) {
                    txt.textContent = formatMMSS(rem);
                }

                if (rem <= 180) {
                    pill.classList.add('urgent');
                }

                if (rem <= 0) {
                    triggerServerExpire(pill);
                }
            });
        }, 1000);
    })();
</script>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>