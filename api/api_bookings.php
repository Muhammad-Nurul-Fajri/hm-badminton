<?php
/**
 * FILE: api/api_bookings.php
 * FUNGSI: API publik untuk mengambil jadwal booking aktif (tersinkronisasi langsung dengan admin/reservasi.php & database)
 */

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
require_once __DIR__ . '/../config/functions.php';

try {
    $db = getDB(); // Juga menjalankan auto-cancel 10 menit & auto-complete sesi selesai
    $cabangFilter = isset($_GET['cabang_id']) ? (int) $_GET['cabang_id'] : 0;

    $where = [
        "r.status IN ('pending', 'confirmed')",
        "(r.tanggal > CURDATE() OR (r.tanggal = CURDATE() AND r.waktu_selesai > CURTIME()))"
    ];
    $params = [];
    if ($cabangFilter > 0) {
        $where[] = "c.id = ?";
        $params[] = $cabangFilter;
    }

    $stmt = $db->prepare("
        SELECT 
            r.id,
            r.kode_reservasi,
            r.tanggal,
            r.waktu_mulai,
            r.waktu_selesai,
            r.durasi_jam,
            r.status,
            r.payment_status,
            l.id AS lapangan_id,
            l.nama AS lapangan_nama,
            c.id AS cabang_id,
            c.nama AS cabang_nama,
            c.alamat AS cabang_alamat,
            c.no_telepon AS cabang_telepon,
            u.nama AS user_nama
        FROM reservasi r
        JOIN lapangan l ON r.lapangan_id = l.id
        JOIN cabang c ON l.cabang_id = c.id
        JOIN users u ON r.user_id = u.id
        WHERE " . implode(' AND ', $where) . "
        ORDER BY r.tanggal ASC, r.waktu_mulai ASC, r.id ASC
        LIMIT 30
    ");
    $stmt->execute($params);
    $bookings = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $slotsMap = getReservasiSlotsMap(array_column($bookings, 'id'));

    // Per-branch live active booking counts
    $stmtBranchCnt = $db->query("SELECT l.cabang_id, COUNT(r.id) AS active_count
        FROM reservasi r
        JOIN lapangan l ON r.lapangan_id = l.id
        WHERE r.status IN ('pending', 'confirmed')
          AND (r.tanggal > CURDATE() OR (r.tanggal = CURDATE() AND r.waktu_selesai > CURTIME()))
        GROUP BY l.cabang_id");
    $branchCounts = [];
    foreach ($stmtBranchCnt->fetchAll(PDO::FETCH_ASSOC) as $bcRow) {
        $branchCounts[(int) $bcRow['cabang_id']] = (int) $bcRow['active_count'];
    }

    // Format tanggal Indonesia, kode ikonik, rincian slot multi-jam, dan samarkan nama pelanggan demi privasi
    $formattedBookings = [];
    foreach ($bookings as $b) {
        $namaParts = preg_split('/\s+/', trim((string) $b['user_nama']));
        $maskedNama = $namaParts[0] ?? 'Pelanggan';
        if (count($namaParts) > 1) {
            $maskedNama .= ' ' . strtoupper(substr($namaParts[1], 0, 1)) . '.';
        }

        $formattedDate = getHariIndo($b['tanggal']) . ', ' . formatTanggal($b['tanggal']);
        $waktuRingkas = formatSlotsListSummary($slotsMap[$b['id']] ?? [], $b['waktu_mulai'], $b['waktu_selesai']);

        $formattedBookings[] = [
            'id' => (int) $b['id'],
            'kode_reservasi' => formatReservasiCode($b['id'], $b['kode_reservasi'] ?? null),
            'tanggal_raw' => $b['tanggal'],
            'tanggal_formatted' => $formattedDate,
            'waktu_mulai' => substr($b['waktu_mulai'], 0, 5),
            'waktu_selesai' => substr($b['waktu_selesai'], 0, 5),
            'waktu_summary' => $waktuRingkas,
            'durasi_jam' => (int) $b['durasi_jam'],
            'status' => $b['status'],
            'payment_status' => $b['payment_status'],
            'cabang_id' => (int) $b['cabang_id'],
            'lapangan_id' => (int) $b['lapangan_id'],
            'lapangan_nama' => $b['lapangan_nama'],
            'cabang_id' => (int) $b['cabang_id'],
            'cabang_nama' => $b['cabang_nama'],
            'cabang_alamat' => $b['cabang_alamat'] ?? '',
            'cabang_telepon' => $b['cabang_telepon'] ?? '',
            'user_nama' => $maskedNama
        ];
    }

    echo json_encode([
        'status' => 'success',
        'total' => count($formattedBookings),
        'server_time' => date('d/m/Y H:i:s'),
        'cabang_list' => getCabang(),
        'branch_counts' => $branchCounts,
        'bookings' => $formattedBookings
    ]);

} catch (Exception $e) {
    http_response_code(500);
    echo json_encode([
        'status' => 'error',
        'message' => 'Gagal mengambil data jadwal langsung: ' . $e->getMessage()
    ]);
}
?>
