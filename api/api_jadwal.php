<?php
/**
 * FILE: api/api_jadwal.php
 * FUNGSI: Endpoint AJAX untuk mengambil ketersediaan jadwal lapangan per jam, status blokir tanggal,
 *         tarif dinamis, dan stok peralatan secara real-time dari database.
 */

header('Content-Type: application/json; charset=utf-8');
require_once __DIR__ . '/../config/functions.php';

try {
    $db = getDB(); // Juga menjalankan auto-cancel 10 menit & auto-complete jadwal selesai

    $cabang_id = (int) ($_GET['cabang_id'] ?? 0);
    $lapangan_id = (int) ($_GET['lapangan_id'] ?? 0);
    $tanggal = $_GET['tanggal'] ?? date('Y-m-d');
    $durasi = max(1, min(6, (int) ($_GET['durasi'] ?? 2)));

    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $tanggal)) {
        $tanggal = date('Y-m-d');
    }

    if ($lapangan_id <= 0) {
        echo json_encode([
            'status' => 'error',
            'message' => 'Pilih lapangan terlebih dahulu.'
        ]);
        exit;
    }

    $stmtLap = $db->prepare("SELECT id, cabang_id, nama, status FROM lapangan WHERE id = ?");
    $stmtLap->execute([$lapangan_id]);
    $lap = $stmtLap->fetch();

    if (!$lap) {
        echo json_encode([
            'status' => 'error',
            'message' => 'Lapangan tidak ditemukan.'
        ]);
        exit;
    }

    if ($cabang_id <= 0) {
        $cabang_id = (int) $lap['cabang_id'];
    }

    $blocked = isDateBlocked($cabang_id, $tanggal);
    $blockedReason = '';
    if ($blocked) {
        $stmtBlk = $db->prepare("SELECT alasan FROM blocked_dates WHERE cabang_id = ? AND tanggal = ? LIMIT 1");
        $stmtBlk->execute([$cabang_id, $tanggal]);
        $blockedReason = (string) ($stmtBlk->fetchColumn() ?: 'Tanggal ditutup oleh admin');
    }

    $isHoliday = isDateHoliday($tanggal);
    $rawSlots = getJadwalTersedia($lapangan_id, $tanggal, $cabang_id, $durasi);
    $specialPromo = getSpecialPromoRuleForDate($cabang_id, $tanggal, (int) ($_GET['promo_durasi'] ?? 4));

    // Strip internal customer names/IDs for public endpoint privacy
    $slots = array_map(function ($s) {
        unset($s['booking_id'], $s['booking_code'], $s['booking_user'], $s['booking_durasi'], $s['booking_waktu_mulai'], $s['block_id']);
        return $s;
    }, $rawSlots);

    echo json_encode([
        'status' => 'success',
        'cabang_id' => $cabang_id,
        'lapangan_id' => $lapangan_id,
        'lapangan_nama' => $lap['nama'],
        'lapangan_status' => $lap['status'],
        'tanggal' => $tanggal,
        'hari_indo' => getHariIndo($tanggal),
        'is_holiday' => $isHoliday,
        'durasi' => $durasi,
        'special_promo' => $specialPromo,
        'blocked' => $blocked,
        'blocked_reason' => $blockedReason,
        'slots' => $slots,
        'server_time' => date('Y-m-d H:i:s')
    ]);
} catch (Exception $e) {
    http_response_code(500);
    echo json_encode([
        'status' => 'error',
        'message' => 'Gagal memuat jadwal: ' . $e->getMessage()
    ]);
}
?>
