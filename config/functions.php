<?php
/**
 * FILE: config/functions.php
 * FUNGSI: Semua fungsi bisnis logic & helper database
 */

require_once __DIR__ . '/config.php';

// ============================================================
// USER FUNCTIONS
// ============================================================

function getUserByEmail($email)
{
    $db = getDB();
    $stmt = $db->prepare("SELECT * FROM users WHERE email = ?");
    $stmt->execute([$email]);
    return $stmt->fetch();
}

function getUserById($id)
{
    $db = getDB();
    $stmt = $db->prepare("SELECT * FROM users WHERE id = ?");
    $stmt->execute([$id]);
    return $stmt->fetch();
}

function registerUser($nama, $email, $password, $no_telepon)
{
    $db = getDB();
    $hashed = password_hash($password, PASSWORD_DEFAULT);
    try {
        $stmt = $db->prepare("INSERT INTO users (nama, email, password, no_telepon, role) VALUES (?, ?, ?, ?, 'user')");
        $stmt->execute([$nama, $email, $hashed, $no_telepon]);
        return $db->lastInsertId();
    } catch (PDOException $e) {
        return false;
    }
}

function getAllUsers()
{
    $db = getDB();
    return $db->query("SELECT * FROM users ORDER BY created_at DESC")->fetchAll();
}

function getUsersByBranch($cabang_id)
{
    $db = getDB();
    $stmt = $db->prepare("SELECT DISTINCT u.* FROM users u 
        JOIN reservasi r ON u.id = r.user_id 
        JOIN lapangan l ON r.lapangan_id = l.id 
        WHERE l.cabang_id = ? AND u.role = 'user'
        ORDER BY u.nama");
    $stmt->execute([$cabang_id]);
    return $stmt->fetchAll();
}

function updateUserProfile($id, $nama, $email, $no_telepon)
{
    $db = getDB();
    $stmt = $db->prepare("UPDATE users SET nama = ?, email = ?, no_telepon = ? WHERE id = ?");
    return $stmt->execute([$nama, $email, $no_telepon, $id]);
}

function updateUserPassword($id, $newPassword)
{
    $db = getDB();
    $hashed = password_hash($newPassword, PASSWORD_DEFAULT);
    $stmt = $db->prepare("UPDATE users SET password = ? WHERE id = ?");
    return $stmt->execute([$hashed, $id]);
}

function getAdmins()
{
    $db = getDB();
    return $db->query("SELECT u.*, c.nama as cabang_nama FROM users u 
        LEFT JOIN cabang c ON u.cabang_id = c.id 
        WHERE u.role = 'admin' 
        ORDER BY u.nama")->fetchAll();
}

function createAdmin($nama, $email, $password, $no_telepon, $cabang_id)
{
    $db = getDB();
    $hashed = password_hash($password, PASSWORD_DEFAULT);
    try {
        $stmt = $db->prepare("INSERT INTO users (nama, email, password, no_telepon, role, cabang_id) VALUES (?, ?, ?, ?, 'admin', ?)");
        $stmt->execute([$nama, $email, $hashed, $no_telepon, $cabang_id]);
        return $db->lastInsertId();
    } catch (PDOException $e) {
        return false;
    }
}

function updateAdmin($id, $nama, $email, $no_telepon, $cabang_id)
{
    $db = getDB();
    $stmt = $db->prepare("UPDATE users SET nama = ?, email = ?, no_telepon = ?, cabang_id = ? WHERE id = ? AND role = 'admin'");
    return $stmt->execute([$nama, $email, $no_telepon, $cabang_id, $id]);
}

function toggleAdminStatus($id)
{
    $db = getDB();
    $stmt = $db->prepare("UPDATE users SET is_active = NOT is_active WHERE id = ? AND role = 'admin'");
    return $stmt->execute([$id]);
}

// ============================================================
// CABANG FUNCTIONS
// ============================================================

function getCabang()
{
    $db = getDB();
    return $db->query("SELECT * FROM cabang ORDER BY id")->fetchAll();
}

function getCabangById($id)
{
    $db = getDB();
    $stmt = $db->prepare("SELECT * FROM cabang WHERE id = ?");
    $stmt->execute([$id]);
    return $stmt->fetch();
}

function updateCabang($id, $nama, $alamat, $no_telepon)
{
    $db = getDB();
    $stmt = $db->prepare("UPDATE cabang SET nama = ?, alamat = ?, no_telepon = ? WHERE id = ?");
    return $stmt->execute([$nama, $alamat, $no_telepon, $id]);
}

// ============================================================
// LAPANGAN FUNCTIONS
// ============================================================

function getLapanganByCabang($cabang_id)
{
    $db = getDB();
    $stmt = $db->prepare("SELECT * FROM lapangan WHERE cabang_id = ? AND status = 'tersedia'");
    $stmt->execute([$cabang_id]);
    return $stmt->fetchAll();
}

function getAllLapanganByCabang($cabang_id)
{
    $db = getDB();
    $stmt = $db->prepare("SELECT * FROM lapangan WHERE cabang_id = ? ORDER BY nama");
    $stmt->execute([$cabang_id]);
    return $stmt->fetchAll();
}

function addLapangan($cabang_id, $nama, $tipe = 'indoor')
{
    $db = getDB();
    $stmt = $db->prepare("INSERT INTO lapangan (cabang_id, nama, tipe) VALUES (?, ?, ?)");
    $stmt->execute([$cabang_id, $nama, $tipe]);
    $newId = (int) $db->lastInsertId();
    // Update jumlah_lapangan
    $db->prepare("UPDATE cabang SET jumlah_lapangan = (SELECT COUNT(*) FROM lapangan WHERE cabang_id = ?) WHERE id = ?")->execute([$cabang_id, $cabang_id]);
    // Seed default hourly slots (08:00 - 24:00) for the new court
    $slotStmt = $db->prepare("INSERT IGNORE INTO jadwal_slots (cabang_id, lapangan_id, jam_mulai, jam_selesai, is_active) VALUES (?, ?, ?, ?, 1)");
    for ($h = 8; $h <= 23; $h++) {
        $jm = sprintf('%02d:00:00', $h);
        $js = ($h + 1 === 24) ? '24:00:00' : sprintf('%02d:00:00', $h + 1);
        $slotStmt->execute([$cabang_id, $newId, $jm, $js]);
    }
    return $newId;
}

function updateLapanganStatus($id, $status)
{
    $db = getDB();
    $stmt = $db->prepare("UPDATE lapangan SET status = ? WHERE id = ?");
    return $stmt->execute([$status, $id]);
}

function updateLapanganAdmin($lapangan_id, $cabang_id, $nama, $tipe, $status)
{
    $db = getDB();
    $nama = trim($nama);
    if ($nama === '' || !in_array($tipe, ['indoor', 'outdoor']) || !in_array($status, ['tersedia', 'perawatan', 'tidak_aktif'])) {
        return ['success' => false, 'message' => 'Data lapangan tidak valid.'];
    }
    $stmt = $db->prepare("SELECT id FROM lapangan WHERE id = ? AND cabang_id = ?");
    $stmt->execute([$lapangan_id, $cabang_id]);
    if (!$stmt->fetch()) {
        return ['success' => false, 'message' => 'Lapangan tidak ditemukan di cabang Anda.'];
    }
    $db->prepare("UPDATE lapangan SET nama = ?, tipe = ?, status = ? WHERE id = ? AND cabang_id = ?")
        ->execute([$nama, $tipe, $status, $lapangan_id, $cabang_id]);
    return ['success' => true, 'message' => 'Data lapangan "' . $nama . '" berhasil diperbarui.'];
}

function deleteLapanganAdmin($lapangan_id, $cabang_id)
{
    $db = getDB();
    $stmt = $db->prepare("SELECT id, nama FROM lapangan WHERE id = ? AND cabang_id = ?");
    $stmt->execute([$lapangan_id, $cabang_id]);
    $lap = $stmt->fetch();
    if (!$lap) {
        return ['success' => false, 'message' => 'Lapangan tidak ditemukan di cabang Anda.'];
    }
    // Guard against deleting court with active upcoming reservations
    $stmtActive = $db->prepare("SELECT COUNT(*) FROM reservasi WHERE lapangan_id = ? AND status IN ('pending', 'confirmed') AND tanggal >= CURDATE()");
    $stmtActive->execute([$lapangan_id]);
    if ((int) $stmtActive->fetchColumn() > 0) {
        return ['success' => false, 'message' => 'Tidak dapat menghapus "' . $lap['nama'] . '" karena masih memiliki reservasi aktif/mendatang. Set ke Perawatan/Nonaktif atau batalkan reservasi terlebih dahulu.'];
    }
    $db->prepare("DELETE FROM lapangan WHERE id = ? AND cabang_id = ?")->execute([$lapangan_id, $cabang_id]);
    $db->prepare("UPDATE cabang SET jumlah_lapangan = (SELECT COUNT(*) FROM lapangan WHERE cabang_id = ?) WHERE id = ?")->execute([$cabang_id, $cabang_id]);
    return ['success' => true, 'message' => 'Lapangan "' . $lap['nama'] . '" berhasil dihapus.'];
}

// ============================================================
// HARGA FUNCTIONS
// ============================================================

function isDateHoliday($tanggal)
{
    $db = getDB();
    $stmt = $db->prepare("SELECT COUNT(*) FROM jadwal_libur WHERE tanggal = ? AND is_active = 1");
    $stmt->execute([$tanggal]);
    return $stmt->fetchColumn() > 0;
}

function getHarga($cabang_id, $tanggal, $waktu_mulai, $durasi)
{
    $db = getDB();
    $hariNum = (int) date('N', strtotime($tanggal)); // 1=Senin, 7=Minggu
    $jam = (int) substr($waktu_mulai, 0, 2);
    $durasi = max(1, (int) $durasi);

    $hariMap = [
        1 => 'Senin',
        2 => 'Selasa',
        3 => 'Rabu',
        4 => 'Kamis',
        5 => 'Jumat',
        6 => 'Sabtu',
        7 => 'Minggu'
    ];
    $hariNama = isDateHoliday($tanggal) ? 'Minggu' : ($hariMap[$hariNum] ?? 'Senin');

    // Check special price in DB (e.g. Cabang 2 Senin-Jumat 08:00-16:00 durasi 4 jam = 150K)
    if (!isDateHoliday($tanggal)) {
        $slotTime = sprintf('%02d:00:00', $jam);
        $stmtSpec = $db->prepare("SELECT special_price FROM harga
            WHERE (cabang_id = ? OR cabang_id = 0)
              AND hari IN (?, 'Semua')
              AND is_active = 1
              AND special_price IS NOT NULL
              AND special_durasi = ?
              AND jam_mulai <= ? AND jam_selesai > ?
            ORDER BY cabang_id DESC LIMIT 1");
        $stmtSpec->execute([(int) $cabang_id, $hariNama, $durasi, $slotTime, $slotTime]);
        $specPrice = $stmtSpec->fetchColumn();
        if ($specPrice !== false && $specPrice > 0) {
            return (int) $specPrice;
        }
    }

    // Calculate hour-by-hour from harga table (branch override takes precedence)
    $total = 0;
    $stmtHour = $db->prepare("SELECT harga_per_jam FROM harga
        WHERE (cabang_id = ? OR cabang_id = 0)
          AND hari IN (?, 'Semua')
          AND is_active = 1
          AND special_price IS NULL
          AND jam_mulai <= ? AND jam_selesai > ?
        ORDER BY cabang_id DESC LIMIT 1");

    for ($i = 0; $i < $durasi; $i++) {
        $curHour = $jam + $i;
        $curTime = sprintf('%02d:00:00', $curHour);
        $stmtHour->execute([(int) $cabang_id, $hariNama, $curTime, $curTime]);
        $rate = $stmtHour->fetchColumn();

        if ($rate !== false && $rate > 0) {
            $total += (int) $rate;
        } else {
            // Fallback tariff
            if ($hariNum >= 1 && $hariNum <= 4 && !isDateHoliday($tanggal) && $curHour < 16) {
                $total += 50000;
            } else {
                $total += 80000;
            }
        }
    }

    return $total;
}

// ============================================================
// JADWAL FUNCTIONS
// ============================================================

function getHourlySlotsByCourt($lapangan_id, $cabang_id = null)
{
    $db = getDB();
    if ($cabang_id === null) {
        $stmt = $db->prepare("SELECT id, cabang_id, lapangan_id, jam_mulai, jam_selesai FROM jadwal_slots WHERE lapangan_id = ? AND is_active = 1 ORDER BY jam_mulai ASC");
        $stmt->execute([(int) $lapangan_id]);
    } else {
        $stmt = $db->prepare("SELECT id, cabang_id, lapangan_id, jam_mulai, jam_selesai FROM jadwal_slots WHERE cabang_id = ? AND lapangan_id = ? AND is_active = 1 ORDER BY jam_mulai ASC");
        $stmt->execute([(int) $cabang_id, (int) $lapangan_id]);
    }
    return $stmt->fetchAll();
}

function addHourlyScheduleSlot($cabang_id, $lapangan_target, $jam_mulai)
{
    $db = getDB();
    $cabang_id = (int) $cabang_id;

    if (!preg_match('/^([01]?\d|2[0-3]):00(?::00)?$/', trim((string) $jam_mulai), $m)) {
        return ['success' => false, 'message' => 'Format jam mulai tidak valid (harus 00:00 - 23:00).'];
    }

    $startHour = (int) $m[1];
    $jm = sprintf('%02d:00:00', $startHour);
    $js = ($startHour + 1 === 24) ? '24:00:00' : sprintf('%02d:00:00', $startHour + 1);

    $courtIds = [];
    if ($lapangan_target === 'all' || (int) $lapangan_target === 0) {
        $stmtC = $db->prepare("SELECT id FROM lapangan WHERE cabang_id = ? ORDER BY nama");
        $stmtC->execute([$cabang_id]);
        $courtIds = $stmtC->fetchAll(PDO::FETCH_COLUMN);
        if (empty($courtIds)) {
            return ['success' => false, 'message' => 'Tidak ada lapangan ditemukan pada cabang ini.'];
        }
    } else {
        $lapId = (int) $lapangan_target;
        $stmtCheck = $db->prepare("SELECT id FROM lapangan WHERE id = ? AND cabang_id = ?");
        $stmtCheck->execute([$lapId, $cabang_id]);
        if (!$stmtCheck->fetch()) {
            return ['success' => false, 'message' => 'Lapangan tidak valid untuk cabang ini.'];
        }
        $courtIds = [$lapId];
    }

    $stmtUpsert = $db->prepare("INSERT INTO jadwal_slots (cabang_id, lapangan_id, jam_mulai, jam_selesai, is_active)
        VALUES (?, ?, ?, ?, 1)
        ON DUPLICATE KEY UPDATE jam_selesai = VALUES(jam_selesai), is_active = 1");

    $added = 0;
    foreach ($courtIds as $cid) {
        $stmtUpsert->execute([$cabang_id, (int) $cid, $jm, $js]);
        $added++;
    }

    $rangeLabel = substr($jm, 0, 5) . ' - ' . substr($js, 0, 5);
    return [
        'success' => true,
        'message' => 'Slot jam ' . $rangeLabel . ' berhasil ditambahkan untuk ' . $added . ' lapangan dan langsung tersinkron ke halaman pelanggan.'
    ];
}

function deleteHourlyScheduleSlot($slot_id, $cabang_id)
{
    $db = getDB();
    $stmt = $db->prepare("DELETE FROM jadwal_slots WHERE id = ? AND cabang_id = ?");
    $stmt->execute([(int) $slot_id, (int) $cabang_id]);
    if ($stmt->rowCount() > 0) {
        return ['success' => true, 'message' => 'Slot jam berhasil dihapus dari jadwal dan tersinkron ke halaman pelanggan.'];
    }
    return ['success' => false, 'message' => 'Slot jam tidak ditemukan atau gagal dihapus.'];
}

function resetDefaultHourlySlots($cabang_id, $lapangan_id = null)
{
    $db = getDB();
    $cabang_id = (int) $cabang_id;

    if ($lapangan_id !== null && (int) $lapangan_id > 0) {
        $stmtCheck = $db->prepare("SELECT id FROM lapangan WHERE id = ? AND cabang_id = ?");
        $stmtCheck->execute([(int) $lapangan_id, $cabang_id]);
        if (!$stmtCheck->fetch()) {
            return ['success' => false, 'message' => 'Lapangan tidak valid untuk cabang ini.'];
        }
        $courtIds = [(int) $lapangan_id];
    } else {
        $stmtC = $db->prepare("SELECT id FROM lapangan WHERE cabang_id = ?");
        $stmtC->execute([$cabang_id]);
        $courtIds = $stmtC->fetchAll(PDO::FETCH_COLUMN);
    }

    $stmtUpsert = $db->prepare("INSERT INTO jadwal_slots (cabang_id, lapangan_id, jam_mulai, jam_selesai, is_active)
        VALUES (?, ?, ?, ?, 1)
        ON DUPLICATE KEY UPDATE jam_selesai = VALUES(jam_selesai), is_active = 1");

    foreach ($courtIds as $cid) {
        for ($h = 8; $h <= 23; $h++) {
            $jm = sprintf('%02d:00:00', $h);
            $js = ($h + 1 === 24) ? '24:00:00' : sprintf('%02d:00:00', $h + 1);
            $stmtUpsert->execute([$cabang_id, (int) $cid, $jm, $js]);
        }
    }

    return ['success' => true, 'message' => 'Slot jam default (08:00 - 24:00) berhasil dipulihkan untuk ' . count($courtIds) . ' lapangan.'];
}

function getJadwalTersedia($lapangan_id, $tanggal, $cabang_id = null, $durasi = 1)
{
    $db = getDB();
    $durasi = max(1, (int) $durasi);

    // Fetch court info
    $stmtLap = $db->prepare("SELECT id, cabang_id, status FROM lapangan WHERE id = ?");
    $stmtLap->execute([$lapangan_id]);
    $lap = $stmtLap->fetch();

    if (!$lap) {
        return [];
    }
    if ($cabang_id === null) {
        $cabang_id = (int) $lap['cabang_id'];
    }

    $isBlocked = isDateBlocked($cabang_id, $tanggal);
    $courtInactive = ($lap['status'] !== 'tersedia');

    $stmt = $db->prepare("
        SELECT r.id, r.kode_reservasi, rs.waktu_mulai, rs.waktu_selesai, r.durasi_jam, r.status, r.payment_status, r.catatan, u.nama as user_nama
        FROM reservasi_slots rs
        JOIN reservasi r ON rs.reservasi_id = r.id
        JOIN users u ON r.user_id = u.id
        WHERE rs.lapangan_id = ? AND rs.tanggal = ? AND r.status != 'cancelled'
        UNION ALL
        SELECT r.id, r.kode_reservasi, r.waktu_mulai, r.waktu_selesai, r.durasi_jam, r.status, r.payment_status, r.catatan, u.nama as user_nama
        FROM reservasi r
        JOIN users u ON r.user_id = u.id
        WHERE r.lapangan_id = ? AND r.tanggal = ? AND r.status != 'cancelled'
          AND NOT EXISTS (SELECT 1 FROM reservasi_slots rs2 WHERE rs2.reservasi_id = r.id)
    ");
    $stmt->execute([$lapangan_id, $tanggal, $lapangan_id, $tanggal]);
    $booked = $stmt->fetchAll();

    // Fetch admin-blocked hourly slots for this court & date
    $stmtBlk = $db->prepare("SELECT id, waktu_mulai, waktu_selesai, alasan FROM blocked_slots WHERE lapangan_id = ? AND tanggal = ?");
    $stmtBlk->execute([$lapangan_id, $tanggal]);
    $blockedSlots = $stmtBlk->fetchAll();

    // Fetch active configured hourly slots from database
    $configuredSlots = getHourlySlotsByCourt($lapangan_id, $cabang_id);

    $today = date('Y-m-d');
    $nowTime = date('H:i:s');

    // First build single-hour availability from configured jadwal_slots
    $hourly = [];
    foreach ($configuredSlots as $cs) {
        $i = (int) substr($cs['jam_mulai'], 0, 2);
        $slot_mulai = sprintf('%02d:00:00', $i);
        $slot_selesai = ($cs['jam_selesai'] === '24:00:00' || $i + 1 === 24) ? '24:00:00' : sprintf('%02d:00:00', $i + 1);

        $isPast = ($tanggal < $today) || ($tanggal === $today && $slot_mulai <= $nowTime);
        $bookedStatus = null;
        $bookingMeta = null;
        foreach ($booked as $b) {
            if ($slot_mulai < $b['waktu_selesai'] && $slot_selesai > $b['waktu_mulai']) {
                $bookedStatus = $b['status'];
                $bookingMeta = $b;
                break;
            }
        }

        $blockMeta = null;
        if ($bookedStatus === null) {
            foreach ($blockedSlots as $bs) {
                if ($slot_mulai < $bs['waktu_selesai'] && $slot_selesai > $bs['waktu_mulai']) {
                    $bookedStatus = 'blocked';
                    $blockMeta = $bs;
                    break;
                }
            }
        }

        $tersedia = (!$isBlocked && !$courtInactive && !$isPast && $bookedStatus === null);
        $reason = 'Tersedia';
        if ($isBlocked) {
            $reason = 'Diblokir';
        } elseif ($courtInactive) {
            $reason = $lap['status'] === 'perawatan' ? 'Perawatan' : 'Nonaktif';
        } elseif ($bookedStatus === 'blocked') {
            $reason = 'Diblokir Admin';
        } elseif ($bookedStatus !== null) {
            $reason = $bookedStatus === 'pending' ? 'Menunggu Bayar' : 'Booked';
        } elseif ($isPast) {
            $reason = 'Waktu Lewat';
        }

        $hourly[$i] = [
            'slot_id' => (int) $cs['id'],
            'hour' => $i,
            'jam' => sprintf('%02d:00', $i),
            'jam_selesai' => sprintf('%02d:00', $i + 1),
            'waktu_mulai' => $slot_mulai,
            'waktu_selesai' => $slot_selesai,
            'tersedia' => $tersedia,
            'booked_status' => $bookedStatus,
            'is_past' => $isPast,
            'reason' => $reason,
            'booking_id' => $bookingMeta ? (int) $bookingMeta['id'] : null,
            'booking_code' => $bookingMeta ? formatReservasiCode($bookingMeta['id'], $bookingMeta['kode_reservasi'] ?? null) : null,
            'booking_user' => $bookingMeta ? $bookingMeta['user_nama'] : null,
            'booking_durasi' => $bookingMeta ? (int) $bookingMeta['durasi_jam'] : null,
            'booking_waktu_mulai' => $bookingMeta ? $bookingMeta['waktu_mulai'] : null,
            'block_id' => $blockMeta ? (int) $blockMeta['id'] : null,
            'block_alasan' => $blockMeta ? $blockMeta['alasan'] : null,
            'block_waktu_mulai' => $blockMeta ? $blockMeta['waktu_mulai'] : null,
            'block_waktu_selesai' => $blockMeta ? $blockMeta['waktu_selesai'] : null,
        ];
    }

    // Determine whether each slot can serve as start time for selected duration
    $jadwal = [];
    foreach ($hourly as $i => $item) {
        $canStart = $item['tersedia'];
        $startReason = $item['reason'];
        $endHourDurasi = $i + $durasi;

        if ($canStart && $endHourDurasi > 24) {
            $canStart = false;
            $maxHours = 24 - $i;
            $startReason = 'Maks. ' . $maxHours . ' Jam (Tutup 24:00)';
        } elseif ($canStart && $durasi > 1) {
            for ($offset = 1; $offset < $durasi; $offset++) {
                $nextH = $i + $offset;
                if (!isset($hourly[$nextH])) {
                    $canStart = false;
                    $startReason = 'Slot Berikutnya Tidak Aktif';
                    break;
                }
                if (!$hourly[$nextH]['tersedia']) {
                    $canStart = false;
                    $startReason = 'Bentrok Durasi';
                    break;
                }
            }
        }

        $displayEndHour = min(24, $endHourDurasi);
        $item['jam_selesai_durasi'] = sprintf('%02d:00', $displayEndHour);
        $item['display_range'] = sprintf('%02d:00 - %02d:00', $i, $displayEndHour);
        $item['durasi'] = $durasi;
        $item['can_start'] = $canStart;
        $item['start_reason'] = $startReason;
        $item['harga'] = getHarga($cabang_id, $tanggal, $item['waktu_mulai'], $durasi);
        $jadwal[] = $item;
    }

    return $jadwal;
}

// ============================================================
// RESERVASI FUNCTIONS
// ============================================================

function formatReservasiCode($id, $kode = null)
{
    $kode = trim((string) $kode);
    if ($kode !== '') {
        return $kode;
    }
    return 'HM-' . str_pad((int) $id, 4, '0', STR_PAD_LEFT);
}

function renderReservasiCodeBadge($id, $kode = null)
{
    $codeText = htmlspecialchars(formatReservasiCode($id, $kode));
    return '<span class="res-code-badge"><i class="bi bi-ticket-perforated-fill"></i> ' . $codeText . '</span>';
}

function getSpecialPromoRuleForDate($cabang_id, $tanggal, $durasi)
{
    $db = getDB();
    if (isDateHoliday($tanggal)) {
        return null;
    }
    $hariNum = (int) date('N', strtotime($tanggal));
    $hariMap = [
        1 => 'Senin', 2 => 'Selasa', 3 => 'Rabu', 4 => 'Kamis',
        5 => 'Jumat', 6 => 'Sabtu', 7 => 'Minggu'
    ];
    $hariNama = $hariMap[$hariNum] ?? 'Senin';

    $stmt = $db->prepare("SELECT jam_mulai, jam_selesai, special_price, special_durasi, keterangan
        FROM harga
        WHERE (cabang_id = ? OR cabang_id = 0)
          AND hari IN (?, 'Semua')
          AND is_active = 1
          AND special_price IS NOT NULL
          AND special_durasi = ?
        ORDER BY cabang_id DESC LIMIT 1");
    $stmt->execute([(int) $cabang_id, $hariNama, (int) $durasi]);
    $row = $stmt->fetch();
    return $row ?: null;
}

function calculateMultiSlotPrice($cabang_id, $tanggal, array $slotStartTimes)
{
    $clean = [];
    foreach ($slotStartTimes as $t) {
        if (preg_match('/^([01]?\d|2[0-3]):00(?::00)?$/', trim((string) $t), $m)) {
            $h = (int) $m[1];
            $clean[$h] = sprintf('%02d:00:00', $h);
        }
    }
    ksort($clean);
    if (empty($clean)) {
        return ['total' => 0, 'per_slot' => [], 'promo_applied' => false];
    }

    $durasi = count($clean);
    $perSlot = [];
    $sum = 0;
    foreach ($clean as $h => $jm) {
        $p = getHarga($cabang_id, $tanggal, $jm, 1);
        $perSlot[$jm] = $p;
        $sum += $p;
    }

    $promoRule = getSpecialPromoRuleForDate($cabang_id, $tanggal, $durasi);
    $promoApplied = false;
    if ($promoRule && (int) $promoRule['special_price'] > 0) {
        $allInRange = true;
        foreach ($clean as $jm) {
            if (!($promoRule['jam_mulai'] <= $jm && $promoRule['jam_selesai'] > $jm)) {
                $allInRange = false;
                break;
            }
        }
        if ($allInRange) {
            $sum = (int) $promoRule['special_price'];
            $promoApplied = true;
        }
    }

    return ['total' => $sum, 'per_slot' => $perSlot, 'promo_applied' => $promoApplied];
}

function getReservasiSlots($reservasi_id, $fallbackMulai = null, $fallbackSelesai = null)
{
    $db = getDB();
    $stmt = $db->prepare("SELECT * FROM reservasi_slots WHERE reservasi_id = ? ORDER BY waktu_mulai ASC");
    $stmt->execute([(int) $reservasi_id]);
    $rows = $stmt->fetchAll();
    if (!empty($rows)) {
        return $rows;
    }
    if ($fallbackMulai && $fallbackSelesai) {
        return [[
            'waktu_mulai' => $fallbackMulai,
            'waktu_selesai' => $fallbackSelesai,
            'harga' => 0
        ]];
    }
    return [];
}

function getReservasiSlotsMap(array $reservasiIds)
{
    $ids = array_values(array_unique(array_filter(array_map('intval', $reservasiIds))));
    if (empty($ids)) {
        return [];
    }
    $db = getDB();
    $ph = implode(',', array_fill(0, count($ids), '?'));
    $stmt = $db->prepare("SELECT * FROM reservasi_slots WHERE reservasi_id IN ($ph) ORDER BY waktu_mulai ASC");
    $stmt->execute($ids);
    $map = [];
    foreach ($stmt->fetchAll() as $row) {
        $map[(int) $row['reservasi_id']][] = $row;
    }
    return $map;
}

function formatSlotsListSummary(array $slots, $fallbackMulai = '', $fallbackSelesai = '', $separator = ', ')
{
    if (empty($slots)) {
        if ($fallbackMulai !== '' && $fallbackSelesai !== '') {
            return substr($fallbackMulai, 0, 5) . ' - ' . substr($fallbackSelesai, 0, 5);
        }
        return '-';
    }

    usort($slots, function ($a, $b) {
        return strcmp($a['waktu_mulai'], $b['waktu_mulai']);
    });

    $ranges = [];
    $curStart = null;
    $curEnd = null;
    foreach ($slots as $s) {
        $st = substr($s['waktu_mulai'], 0, 5);
        $en = substr($s['waktu_selesai'], 0, 5);
        if ($curStart === null) {
            $curStart = $st;
            $curEnd = $en;
        } elseif ($curEnd === $st) {
            $curEnd = $en;
        } else {
            $ranges[] = $curStart . ' - ' . $curEnd;
            $curStart = $st;
            $curEnd = $en;
        }
    }
    if ($curStart !== null) {
        $ranges[] = $curStart . ' - ' . $curEnd;
    }
    return implode($separator, $ranges);
}

function insertHourlySlotsForReservasi(PDO $db, $reservasi_id, $cabang_id, $lapangan_id, $tanggal, array $slotStartTimes, array $perSlotPrices = [])
{
    $stmtSlot = $db->prepare("INSERT INTO reservasi_slots (reservasi_id, lapangan_id, tanggal, waktu_mulai, waktu_selesai, harga) VALUES (?, ?, ?, ?, ?, ?)");
    foreach ($slotStartTimes as $jm) {
        $h = (int) substr($jm, 0, 2);
        $js = ($h + 1 === 24) ? '24:00:00' : sprintf('%02d:00:00', $h + 1);
        $price = $perSlotPrices[$jm] ?? getHarga($cabang_id, $tanggal, $jm, 1);
        $stmtSlot->execute([(int) $reservasi_id, (int) $lapangan_id, $tanggal, $jm, $js, (int) $price]);
    }
}

function createMultiSlotReservasi($user_id, $lapangan_id, $tanggal, array $slotStartTimes, $catatan = '')
{
    $db = getDB();

    // Normalize, deduplicate, and sort requested 1-hour slots
    $cleanHours = [];
    foreach ($slotStartTimes as $t) {
        if (preg_match('/^([01]?\d|2[0-3]):00(?::00)?$/', trim((string) $t), $m)) {
            $h = (int) $m[1];
            $cleanHours[$h] = sprintf('%02d:00:00', $h);
        }
    }
    ksort($cleanHours);
    if (empty($cleanHours)) {
        return false;
    }

    $stmtLap = $db->prepare("SELECT id, cabang_id, status FROM lapangan WHERE id = ?");
    $stmtLap->execute([(int) $lapangan_id]);
    $lap = $stmtLap->fetch();
    if (!$lap || $lap['status'] !== 'tersedia') {
        return false;
    }
    $cabang_id = (int) $lap['cabang_id'];

    if (isDateBlocked($cabang_id, $tanggal)) {
        return false;
    }

    // Verify all chosen hours are active in jadwal_slots
    $configuredSlots = getHourlySlotsByCourt($lapangan_id, $cabang_id);
    if (empty($configuredSlots)) {
        return false;
    }
    $activeHours = [];
    foreach ($configuredSlots as $cs) {
        $activeHours[(int) substr($cs['jam_mulai'], 0, 2)] = true;
    }

    $today = date('Y-m-d');
    $nowTime = date('H:i:s');
    foreach ($cleanHours as $h => $jm) {
        if (!isset($activeHours[$h])) {
            return false;
        }
        if ($tanggal < $today || ($tanggal === $today && $jm <= $nowTime)) {
            return false;
        }
    }

    try {
        $db->beginTransaction();

        // Check conflict for every individual slot
        $stmtChkNew = $db->prepare("SELECT COUNT(*) FROM reservasi_slots rs
            JOIN reservasi r ON rs.reservasi_id = r.id
            WHERE rs.lapangan_id = ? AND rs.tanggal = ? AND r.status != 'cancelled'
              AND (rs.waktu_mulai < ? AND rs.waktu_selesai > ?) FOR UPDATE");
        $stmtChkLegacy = $db->prepare("SELECT COUNT(*) FROM reservasi r
            WHERE r.lapangan_id = ? AND r.tanggal = ? AND r.status != 'cancelled'
              AND NOT EXISTS (SELECT 1 FROM reservasi_slots rs2 WHERE rs2.reservasi_id = r.id)
              AND (r.waktu_mulai < ? AND r.waktu_selesai > ?) FOR UPDATE");
        $stmtChkBlk = $db->prepare("SELECT COUNT(*) FROM blocked_slots
            WHERE lapangan_id = ? AND tanggal = ?
              AND (waktu_mulai < ? AND waktu_selesai > ?)");

        foreach ($cleanHours as $h => $jm) {
            $js = ($h + 1 === 24) ? '24:00:00' : sprintf('%02d:00:00', $h + 1);
            $stmtChkNew->execute([$lapangan_id, $tanggal, $js, $jm]);
            if ((int) $stmtChkNew->fetchColumn() > 0) {
                $db->rollBack();
                return false;
            }
            $stmtChkLegacy->execute([$lapangan_id, $tanggal, $js, $jm]);
            if ((int) $stmtChkLegacy->fetchColumn() > 0) {
                $db->rollBack();
                return false;
            }
            $stmtChkBlk->execute([$lapangan_id, $tanggal, $js, $jm]);
            if ((int) $stmtChkBlk->fetchColumn() > 0) {
                $db->rollBack();
                return false;
            }
        }

        $slotTimesList = array_values($cleanHours);
        $pricing = calculateMultiSlotPrice($cabang_id, $tanggal, $slotTimesList);
        $totalHarga = (int) $pricing['total'];

        $firstHour = min(array_keys($cleanHours));
        $lastHour = max(array_keys($cleanHours));
        $waktuMulai = sprintf('%02d:00:00', $firstHour);
        $waktuSelesai = ($lastHour + 1 === 24) ? '24:00:00' : sprintf('%02d:00:00', $lastHour + 1);
        $durasi = count($cleanHours);

        $stmtIns = $db->prepare("INSERT INTO reservasi
            (user_id, lapangan_id, tanggal, waktu_mulai, waktu_selesai, durasi_jam, total_harga, catatan, status, payment_status)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'pending', 'unpaid')");
        $stmtIns->execute([(int) $user_id, (int) $lapangan_id, $tanggal, $waktuMulai, $waktuSelesai, $durasi, $totalHarga, $catatan]);
        $newId = (int) $db->lastInsertId();

        $kode = formatReservasiCode($newId);
        $db->prepare("UPDATE reservasi SET kode_reservasi = ? WHERE id = ?")->execute([$kode, $newId]);

        insertHourlySlotsForReservasi($db, $newId, $cabang_id, $lapangan_id, $tanggal, $slotTimesList, $pricing['per_slot']);

        $db->commit();
        return $newId;
    } catch (Exception $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        error_log("createMultiSlotReservasi error: " . $e->getMessage());
        return false;
    }
}

function createReservasi($user_id, $lapangan_id, $tanggal, $waktu_mulai, $waktu_selesai, $durasi, $total_harga, $catatan)
{
    $db = getDB();

    // Pastikan setiap jam dalam rentang durasi masih aktif di tabel jadwal_slots
    $startHour = (int) substr($waktu_mulai, 0, 2);
    $durasiInt = max(1, (int) $durasi);
    $configuredSlots = getHourlySlotsByCourt($lapangan_id);
    if (!empty($configuredSlots)) {
        $activeHours = [];
        foreach ($configuredSlots as $cs) {
            $activeHours[(int) substr($cs['jam_mulai'], 0, 2)] = true;
        }
        for ($h = 0; $h < $durasiInt; $h++) {
            if (!isset($activeHours[$startHour + $h])) {
                return false;
            }
        }
    } else {
        return false;
    }

    // Cek ketersediaan pada tabel reservasi_slots dan reservasi (legacy)
    $stmtNew = $db->prepare("SELECT COUNT(*) FROM reservasi_slots rs
        JOIN reservasi r ON rs.reservasi_id = r.id
        WHERE rs.lapangan_id = ? AND rs.tanggal = ? AND r.status != 'cancelled'
        AND (rs.waktu_mulai < ? AND rs.waktu_selesai > ?)");
    $stmtNew->execute([$lapangan_id, $tanggal, $waktu_selesai, $waktu_mulai]);
    if ($stmtNew->fetchColumn() > 0) {
        return false;
    }

    $stmt = $db->prepare("SELECT COUNT(*) FROM reservasi 
        WHERE lapangan_id = ? AND tanggal = ? AND status != 'cancelled'
        AND NOT EXISTS (SELECT 1 FROM reservasi_slots rs2 WHERE rs2.reservasi_id = id)
        AND (waktu_mulai < ? AND waktu_selesai > ?)");
    $stmt->execute([$lapangan_id, $tanggal, $waktu_selesai, $waktu_mulai]);

    if ($stmt->fetchColumn() > 0) {
        return false;
    }

    // Cek ketersediaan terhadap slot yang diblokir admin
    $stmtBlk = $db->prepare("SELECT COUNT(*) FROM blocked_slots
        WHERE lapangan_id = ? AND tanggal = ?
        AND (waktu_mulai < ? AND waktu_selesai > ?)");
    $stmtBlk->execute([$lapangan_id, $tanggal, $waktu_selesai, $waktu_mulai]);
    if ($stmtBlk->fetchColumn() > 0) {
        return false;
    }

    $stmt = $db->prepare("INSERT INTO reservasi 
        (user_id, lapangan_id, tanggal, waktu_mulai, waktu_selesai, durasi_jam, total_harga, catatan, status, payment_status) 
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'pending', 'unpaid')");

    $stmt->execute([$user_id, $lapangan_id, $tanggal, $waktu_mulai, $waktu_selesai, $durasi, $total_harga, $catatan]);
    $newId = (int) $db->lastInsertId();
    $kode = formatReservasiCode($newId);
    $db->prepare("UPDATE reservasi SET kode_reservasi = ? WHERE id = ?")->execute([$kode, $newId]);

    $stmtCab = $db->prepare("SELECT cabang_id FROM lapangan WHERE id = ?");
    $stmtCab->execute([$lapangan_id]);
    $cabId = (int) $stmtCab->fetchColumn();
    $slots = [];
    for ($h = 0; $h < $durasiInt; $h++) {
        $slots[] = sprintf('%02d:00:00', $startHour + $h);
    }
    insertHourlySlotsForReservasi($db, $newId, $cabId, $lapangan_id, $tanggal, $slots);

    return $newId;
}

function getReservasiById($id)
{
    $db = getDB();
    $stmt = $db->prepare("SELECT r.*, l.nama as lapangan_nama, l.cabang_id, c.nama as cabang_nama, c.alamat, u.nama as user_nama, u.no_telepon as user_telepon, u.email as user_email
        FROM reservasi r 
        JOIN lapangan l ON r.lapangan_id = l.id 
        JOIN cabang c ON l.cabang_id = c.id 
        JOIN users u ON r.user_id = u.id
        WHERE r.id = ?");
    $stmt->execute([$id]);
    return $stmt->fetch();
}

function getReservasiByUser($user_id)
{
    $db = getDB();
    $stmt = $db->prepare("SELECT r.*, l.nama as lapangan_nama, c.nama as cabang_nama, c.alamat 
        FROM reservasi r 
        JOIN lapangan l ON r.lapangan_id = l.id 
        JOIN cabang c ON l.cabang_id = c.id 
        WHERE r.user_id = ? 
        ORDER BY r.created_at DESC");
    $stmt->execute([$user_id]);
    return $stmt->fetchAll();
}

function getReservasiByCabang($cabang_id, $status = '', $tanggal = '')
{
    $db = getDB();
    $where = ["l.cabang_id = ?"];
    $params = [$cabang_id];

    if ($status) {
        $where[] = "r.status = ?";
        $params[] = $status;
    }
    if ($tanggal) {
        $where[] = "r.tanggal = ?";
        $params[] = $tanggal;
    }

    $sql = "SELECT r.*, l.nama as lapangan_nama, c.nama as cabang_nama, u.nama as user_nama, u.no_telepon 
        FROM reservasi r 
        JOIN lapangan l ON r.lapangan_id = l.id 
        JOIN cabang c ON l.cabang_id = c.id 
        JOIN users u ON r.user_id = u.id 
        WHERE " . implode(' AND ', $where) . " 
        ORDER BY r.created_at DESC";

    $stmt = $db->prepare($sql);
    $stmt->execute($params);
    return $stmt->fetchAll();
}

function getAllReservasi($status = '', $cabang = '')
{
    $db = getDB();
    $where = [];
    $params = [];

    if ($status) {
        $where[] = "r.status = ?";
        $params[] = $status;
    }
    if ($cabang) {
        $where[] = "c.id = ?";
        $params[] = $cabang;
    }

    $sql = "SELECT r.*, l.nama as lapangan_nama, c.nama as cabang_nama, u.nama as user_nama, u.no_telepon 
        FROM reservasi r 
        JOIN lapangan l ON r.lapangan_id = l.id 
        JOIN cabang c ON l.cabang_id = c.id 
        JOIN users u ON r.user_id = u.id";

    if (!empty($where)) {
        $sql .= " WHERE " . implode(' AND ', $where);
    }
    $sql .= " ORDER BY r.created_at DESC";

    $stmt = $db->prepare($sql);
    $stmt->execute($params);
    return $stmt->fetchAll();
}

function updateReservasiStatus($id, $status)
{
    $db = getDB();
    $stmt = $db->prepare("UPDATE reservasi SET status = ?, updated_at = NOW() WHERE id = ?");
    $res = $stmt->execute([$status, $id]);

    // Handle associated rental transaction status and inventory counts
    try {
        $stmtRental = $db->prepare("SELECT * FROM rental_transactions WHERE booking_id = ?");
        $stmtRental->execute([$id]);
        $rental = $stmtRental->fetch();
        if ($rental) {
            if ($status === 'confirmed' && in_array($rental['rental_status'], ['pending', 'cancelled'])) {
                $db->prepare("UPDATE rental_transactions SET rental_status = 'rented', payment_status = 'paid', updated_at = NOW() WHERE rental_id = ?")->execute([$rental['rental_id']]);
                deductEquipmentInventory($rental['rental_id']);
            } elseif ($status === 'cancelled') {
                if ($rental['rental_status'] === 'rented') {
                    $adminId = $_SESSION['user_id'] ?? null;
                    restoreEquipmentInventory($rental['rental_id'], $adminId, 'Dibatalkan: Reservasi #' . $id . ' dibatalkan');
                }
                $db->prepare("UPDATE rental_transaction_details SET item_status = 'cancelled' WHERE rental_id = ?")->execute([$rental['rental_id']]);
                $db->prepare("UPDATE rental_transactions SET rental_status = 'cancelled', updated_at = NOW() WHERE rental_id = ?")->execute([$rental['rental_id']]);
                syncEquipmentStockWithActiveRentals($db);
            } elseif ($status === 'completed' && $rental['rental_status'] === 'rented') {
                $adminId = $_SESSION['user_id'] ?? null;
                restoreEquipmentInventory($rental['rental_id'], $adminId, 'Selesai: Periode reservasi #' . $id . ' telah selesai');
            } elseif ($status === 'pending' && $rental['rental_status'] === 'rented') {
                $db->prepare("UPDATE rental_transaction_details SET item_status = 'pending', returned_at = NULL WHERE rental_id = ?")->execute([$rental['rental_id']]);
                $db->prepare("UPDATE rental_transactions SET rental_status = 'pending', return_date = NULL, updated_at = NOW() WHERE rental_id = ?")->execute([$rental['rental_id']]);
                syncEquipmentStockWithActiveRentals($db);
            }
        }
    } catch (Exception $e) {
        error_log("Error updating rental on reservasi status change: " . $e->getMessage());
    }

    return $res;
}

function updateReservasiPayment($id, $payment_status, $total_dibayar)
{
    $db = getDB();
    $stmt = $db->prepare("UPDATE reservasi SET payment_status = ?, total_dibayar = ?, updated_at = NOW() WHERE id = ?");
    return $stmt->execute([$payment_status, $total_dibayar, $id]);
}

// ============================================================
// PAYMENT FUNCTIONS
// ============================================================

function createPayment($reservasi_id, $jenis, $jumlah, $bukti_transfer)
{
    $db = getDB();
    $stmt = $db->prepare("INSERT INTO payments (reservasi_id, jenis, jumlah, bukti_transfer, status) VALUES (?, ?, ?, ?, 'pending')");
    $stmt->execute([$reservasi_id, $jenis, $jumlah, $bukti_transfer]);
    return $db->lastInsertId();
}

function getPaymentById($id)
{
    $db = getDB();
    $stmt = $db->prepare("SELECT p.*, r.total_harga, r.user_id, u.nama as user_nama 
        FROM payments p 
        JOIN reservasi r ON p.reservasi_id = r.id 
        JOIN users u ON r.user_id = u.id
        WHERE p.id = ?");
    $stmt->execute([$id]);
    return $stmt->fetch();
}

function getPaymentsByReservasi($reservasi_id)
{
    $db = getDB();
    $stmt = $db->prepare("SELECT * FROM payments WHERE reservasi_id = ? ORDER BY created_at DESC");
    $stmt->execute([$reservasi_id]);
    return $stmt->fetchAll();
}

function getPaymentsByCabang($cabang_id, $status = 'pending')
{
    $db = getDB();
    $stmt = $db->prepare("SELECT p.*, r.id as reservasi_id, r.total_harga, u.nama as user_nama 
        FROM payments p 
        JOIN reservasi r ON p.reservasi_id = r.id 
        JOIN lapangan l ON r.lapangan_id = l.id 
        JOIN users u ON r.user_id = u.id 
        WHERE l.cabang_id = ? AND p.status = ? 
        ORDER BY p.created_at DESC");
    $stmt->execute([$cabang_id, $status]);
    return $stmt->fetchAll();
}

function getAllPayments($status = 'pending')
{
    $db = getDB();
    $stmt = $db->prepare("SELECT p.*, r.id as reservasi_id, r.total_harga, u.nama as user_nama, c.nama as cabang_nama
        FROM payments p 
        JOIN reservasi r ON p.reservasi_id = r.id 
        JOIN lapangan l ON r.lapangan_id = l.id 
        JOIN cabang c ON l.cabang_id = c.id
        JOIN users u ON r.user_id = u.id 
        WHERE p.status = ? 
        ORDER BY p.created_at DESC");
    $stmt->execute([$status]);
    return $stmt->fetchAll();
}

function updatePaymentStatus($id, $status, $catatan = '', $verified_by = null)
{
    $db = getDB();
    $stmt = $db->prepare("UPDATE payments SET status = ?, catatan_admin = ?, verified_by = ?, updated_at = NOW() WHERE id = ?");
    return $stmt->execute([$status, $catatan, $verified_by, $id]);
}

function hitungTotalDibayar($reservasi_id)
{
    $db = getDB();
    $stmt = $db->prepare("SELECT COALESCE(SUM(jumlah), 0) FROM payments WHERE reservasi_id = ? AND status = 'verified'");
    $stmt->execute([$reservasi_id]);
    return (int) $stmt->fetchColumn();
}

// ============================================================
// STATUS LABEL HELPERS
// ============================================================

function getStatusLabel($status)
{
    $labels = [
        'pending' => 'Menunggu',
        'confirmed' => 'Dikonfirmasi',
        'cancelled' => 'Dibatalkan',
        'completed' => 'Selesai'
    ];
    return $labels[$status] ?? ucfirst($status);
}

function getStatusBadgeClass($status)
{
    return 'badge-' . $status;
}

function getPaymentStatusLabel($status)
{
    $labels = [
        'unpaid' => 'Belum Bayar',
        'dp_paid' => 'DP Dibayar',
        'paid' => 'Lunas'
    ];
    return $labels[$status] ?? ucfirst($status);
}

function getPaymentStatusBadgeClass($status)
{
    $classes = [
        'unpaid' => 'badge-pending',
        'dp_paid' => 'badge-confirmed',
        'paid' => 'badge-completed'
    ];
    return $classes[$status] ?? 'badge-pending';
}

function getVerifStatusLabel($status)
{
    $labels = [
        'pending' => 'Menunggu Verifikasi',
        'verified' => 'Terverifikasi',
        'rejected' => 'Ditolak'
    ];
    return $labels[$status] ?? ucfirst($status);
}

// ============================================================
// FORMAT HELPERS
// ============================================================

function formatRupiah($angka)
{
    return 'Rp ' . number_format($angka, 0, ',', '.');
}

function formatTanggal($tanggal)
{
    $bulan = ['', 'Januari', 'Februari', 'Maret', 'April', 'Mei', 'Juni', 'Juli', 'Agustus', 'September', 'Oktober', 'November', 'Desember'];
    $t = explode('-', substr($tanggal, 0, 10));
    if (count($t) < 3)
        return $tanggal;
    return (int) $t[2] . ' ' . $bulan[(int) $t[1]] . ' ' . $t[0];
}

function getHariIndo($tanggal)
{
    $hari = ['Minggu', 'Senin', 'Selasa', 'Rabu', 'Kamis', 'Jumat', 'Sabtu'];
    return $hari[date('w', strtotime($tanggal))];
}

// ============================================================
// FILE UPLOAD HELPER
// ============================================================

function uploadBuktiPembayaran($file)
{
    $allowed = ['image/jpeg', 'image/png', 'image/jpg'];
    $maxSize = 5 * 1024 * 1024; // 5MB

    if (!in_array($file['type'], $allowed)) {
        return ['error' => 'Format file harus JPG atau PNG'];
    }
    if ($file['size'] > $maxSize) {
        return ['error' => 'Ukuran file maksimal 5MB'];
    }

    $ext = pathinfo($file['name'], PATHINFO_EXTENSION);
    $filename = 'bukti_' . time() . '_' . mt_rand(1000, 9999) . '.' . $ext;
    $uploadDir = BASE_PATH . 'uploads/bukti_pembayaran/';

    if (!is_dir($uploadDir)) {
        mkdir($uploadDir, 0755, true);
    }

    $path = $uploadDir . $filename;
    if (move_uploaded_file($file['tmp_name'], $path)) {
        return ['success' => 'uploads/bukti_pembayaran/' . $filename];
    }

    return ['error' => 'Gagal mengupload file'];
}

// ============================================================
// REPORT FUNCTIONS
// ============================================================

function getStatistikBulanan($bulan, $tahun, $cabang_id = null)
{
    $db = getDB();
    $where = "MONTH(r.tanggal) = ? AND YEAR(r.tanggal) = ?";
    $params = [$bulan, $tahun];

    if ($cabang_id) {
        $where .= " AND l.cabang_id = ?";
        $params[] = $cabang_id;
    }

    $stmt = $db->prepare("SELECT 
        COUNT(*) as total_reservasi,
        SUM(CASE WHEN r.status = 'confirmed' THEN 1 ELSE 0 END) as confirmed,
        SUM(CASE WHEN r.status = 'cancelled' THEN 1 ELSE 0 END) as cancelled,
        SUM(CASE WHEN r.status = 'completed' THEN 1 ELSE 0 END) as completed,
        SUM(CASE WHEN r.payment_status = 'paid' THEN r.total_harga ELSE 0 END) as pendapatan_lunas,
        SUM(CASE WHEN r.payment_status = 'dp_paid' THEN r.total_dibayar ELSE 0 END) as pendapatan_dp
        FROM reservasi r 
        JOIN lapangan l ON r.lapangan_id = l.id
        WHERE $where");
    $stmt->execute($params);
    return $stmt->fetch();
}

function getLaporanPerCabang($bulan, $tahun)
{
    $db = getDB();
    $stmt = $db->prepare("SELECT c.nama, COUNT(r.id) as jumlah, COALESCE(SUM(r.total_harga), 0) as total
        FROM cabang c
        LEFT JOIN lapangan l ON c.id = l.cabang_id
        LEFT JOIN reservasi r ON l.id = r.lapangan_id AND MONTH(r.tanggal) = ? AND YEAR(r.tanggal) = ?
        GROUP BY c.id
        ORDER BY c.id");
    $stmt->execute([$bulan, $tahun]);
    return $stmt->fetchAll();
}

function getTopPelanggan($bulan, $tahun, $cabang_id = null, $limit = 5)
{
    $db = getDB();
    $where = "MONTH(r.tanggal) = ? AND YEAR(r.tanggal) = ?";
    $params = [$bulan, $tahun];

    if ($cabang_id) {
        $where .= " AND l.cabang_id = ?";
        $params[] = $cabang_id;
    }

    $stmt = $db->prepare("SELECT u.nama, COUNT(r.id) as jumlah, SUM(r.total_harga) as total
        FROM reservasi r
        JOIN users u ON r.user_id = u.id
        JOIN lapangan l ON r.lapangan_id = l.id
        WHERE $where
        GROUP BY r.user_id
        ORDER BY jumlah DESC
        LIMIT $limit");
    $stmt->execute($params);
    return $stmt->fetchAll();
}

// ============================================================
// PAGINATION HELPER
// ============================================================

function paginate($query, $params, $page = 1, $perPage = 10)
{
    $db = getDB();

    // Build count query: strip ORDER BY, wrap safely
    $countQuery = $query;
    // Remove ORDER BY clause
    $countQuery = preg_replace('/\s+ORDER\s+BY\s+.+$/i', '', $countQuery);

    // Check if query has GROUP BY — need different counting approach
    if (preg_match('/\bGROUP\s+BY\b/i', $countQuery)) {
        $countSql = "SELECT COUNT(*) FROM (" . $countQuery . ") as count_tbl";
    } else {
        // Replace SELECT ... FROM with SELECT COUNT(*) FROM
        $countSql = preg_replace('/^SELECT\s+.+?\s+FROM\s+/is', 'SELECT COUNT(*) FROM ', $countQuery);
    }

    try {
        $stmt = $db->prepare($countSql);
        $stmt->execute($params);
        $total = (int) $stmt->fetchColumn();
    } catch (PDOException $e) {
        // Fallback: run original query and count results
        $stmt = $db->prepare($countQuery);
        $stmt->execute($params);
        $total = $stmt->rowCount();
    }

    $perPage = (int) $perPage;
    $totalPages = max(1, ceil($total / $perPage));
    $page = max(1, min((int) $page, $totalPages));
    $offset = (int) (($page - 1) * $perPage);

    // Get data
    $dataSql = $query . " LIMIT $perPage OFFSET $offset";
    $stmt = $db->prepare($dataSql);
    $stmt->execute($params);
    $data = $stmt->fetchAll();

    return [
        'data' => $data,
        'total' => $total,
        'page' => $page,
        'perPage' => $perPage,
        'totalPages' => $totalPages,
        'hasNext' => $page < $totalPages,
        'hasPrev' => $page > 1
    ];
}


function renderPagination($paginasi, $baseUrl)
{
    if ($paginasi['totalPages'] <= 1)
        return '';

    $html = '<div class="pagination">';

    if ($paginasi['hasPrev']) {
        $html .= '<a href="' . $baseUrl . '&page=' . ($paginasi['page'] - 1) . '" class="page-link">← Prev</a>';
    }

    for ($i = 1; $i <= $paginasi['totalPages']; $i++) {
        $active = $i == $paginasi['page'] ? ' active' : '';
        $html .= '<a href="' . $baseUrl . '&page=' . $i . '" class="page-link' . $active . '">' . $i . '</a>';
    }

    if ($paginasi['hasNext']) {
        $html .= '<a href="' . $baseUrl . '&page=' . ($paginasi['page'] + 1) . '" class="page-link">Next →</a>';
    }

    $html .= '</div>';
    return $html;
}

// ============================================================
// ENHANCED ADMIN FUNCTIONS
// ============================================================

function getReservasiByCabangPaginated($cabang_id, $status = '', $tanggal = '', $lapangan_id = '', $page = 1, $perPage = 10, $sort_by = 'id', $sort_dir = 'ASC', $search = '')
{
    $where = [];
    $params = [];

    if (!empty($cabang_id)) {
        $where[] = "l.cabang_id = ?";
        $params[] = $cabang_id;
    }

    if ($status) {
        $where[] = "r.status = ?";
        $params[] = $status;
    }
    if ($tanggal) {
        $where[] = "r.tanggal = ?";
        $params[] = $tanggal;
    }
    if ($lapangan_id) {
        $where[] = "r.lapangan_id = ?";
        $params[] = $lapangan_id;
    }
    if ($search !== '') {
        $s = "%$search%";
        $numericId = (int) preg_replace('/[^0-9]/', '', $search);
        $where[] = "(r.kode_reservasi LIKE ? OR u.nama LIKE ? OR u.no_telepon LIKE ? OR u.email LIKE ? OR l.nama LIKE ? OR r.id = ?)";
        $params = array_merge($params, [$s, $s, $s, $s, $s, $numericId]);
    }

    // Whitelist allowed sort columns to prevent SQL injection
    $allowed_sort = [
        'id' => 'r.id',
        'created_at' => 'r.created_at',
        'tanggal' => 'r.tanggal',
        'waktu_mulai' => 'r.waktu_mulai',
        'durasi_jam' => 'r.durasi_jam',
        'total_harga' => 'r.total_harga',
        'status' => 'r.status',
        'payment_status' => 'r.payment_status',
        'user_nama' => 'u.nama',
        'lapangan_nama' => 'l.nama',
    ];
    $order_col = $allowed_sort[$sort_by] ?? 'r.id';
    $sort_dir = strtoupper($sort_dir) === 'DESC' ? 'DESC' : 'ASC';
    $whereClause = !empty($where) ? "WHERE " . implode(' AND ', $where) : "";

    $sql = "SELECT r.*, l.nama as lapangan_nama, c.nama as cabang_nama, u.nama as user_nama, u.no_telepon, u.email as user_email
        FROM reservasi r 
        JOIN lapangan l ON r.lapangan_id = l.id 
        JOIN cabang c ON l.cabang_id = c.id 
        JOIN users u ON r.user_id = u.id 
        $whereClause 
        ORDER BY $order_col $sort_dir";

    return paginate($sql, $params, $page, $perPage);
}

function getReservasiStatsByCabang($cabang_id)
{
    $db = getDB();
    $stmt = $db->prepare("SELECT
        COUNT(*) as total,
        SUM(CASE WHEN r.status = 'pending' THEN 1 ELSE 0 END) as pending_cnt,
        SUM(CASE WHEN r.status = 'confirmed' THEN 1 ELSE 0 END) as confirmed_cnt,
        SUM(CASE WHEN r.status = 'completed' THEN 1 ELSE 0 END) as completed_cnt,
        SUM(CASE WHEN r.status = 'cancelled' THEN 1 ELSE 0 END) as cancelled_cnt,
        SUM(CASE WHEN r.tanggal = CURDATE() AND r.status != 'cancelled' THEN 1 ELSE 0 END) as today_cnt,
        COALESCE(SUM(CASE WHEN r.payment_status = 'paid' THEN r.total_harga ELSE r.total_dibayar END), 0) as paid_revenue
        FROM reservasi r
        JOIN lapangan l ON r.lapangan_id = l.id
        WHERE l.cabang_id = ?");
    $stmt->execute([$cabang_id]);
    $row = $stmt->fetch();
    return $row ?: [
        'total' => 0, 'pending_cnt' => 0, 'confirmed_cnt' => 0,
        'completed_cnt' => 0, 'cancelled_cnt' => 0, 'today_cnt' => 0, 'paid_revenue' => 0
    ];
}

function bulkActionReservasiAdmin($ids, $cabang_id, $action)
{
    if (empty($ids) || !is_array($ids)) {
        return ['success' => false, 'message' => 'Pilih minimal satu reservasi.'];
    }
    $processed = 0;
    foreach ($ids as $id) {
        $rid = (int) $id;
        $r = getReservasiById($rid);
        if (!$r || (int) $r['cabang_id'] !== (int) $cabang_id) {
            continue;
        }
        if ($action === 'confirm' && $r['status'] === 'pending') {
            updateReservasiStatus($rid, 'confirmed');
            $processed++;
        } elseif ($action === 'complete' && $r['status'] === 'confirmed') {
            updateReservasiStatus($rid, 'completed');
            $processed++;
        } elseif ($action === 'cancel' && in_array($r['status'], ['pending', 'confirmed'])) {
            $db = getDB();
            $cat = $r['catatan'] ? ($r['catatan'] . "\n[DIBATALKAN MASSAL ADMIN]") : "[DIBATALKAN MASSAL ADMIN]";
            $db->prepare("UPDATE reservasi SET catatan = ? WHERE id = ?")->execute([$cat, $rid]);
            updateReservasiStatus($rid, 'cancelled');
            $processed++;
        } elseif ($action === 'delete') {
            $del = deleteReservasiAdmin($rid, $cabang_id);
            if ($del['success']) $processed++;
        }
    }
    if ($processed === 0) {
        return ['success' => false, 'message' => 'Tidak ada reservasi yang memenuhi syarat aksi massal tersebut.'];
    }
    return ['success' => true, 'message' => $processed . ' reservasi berhasil diproses.'];
}

function getUsersByBranchPaginated($cabang_id, $search = '', $page = 1, $perPage = 10)
{
    $where = ["l.cabang_id = ?", "u.role = 'user'"];
    $params = [$cabang_id];

    if ($search) {
        $where[] = "(u.nama LIKE ? OR u.email LIKE ? OR u.no_telepon LIKE ?)";
        $s = "%$search%";
        $params = array_merge($params, [$s, $s, $s]);
    }

    $sql = "SELECT DISTINCT u.*, COUNT(r.id) as total_booking, COALESCE(SUM(r.total_harga), 0) as total_spending
        FROM users u 
        JOIN reservasi r ON u.id = r.user_id 
        JOIN lapangan l ON r.lapangan_id = l.id 
        WHERE " . implode(' AND ', $where) . " 
        GROUP BY u.id 
        ORDER BY u.nama";

    return paginate($sql, $params, $page, $perPage);
}

function toggleUserStatus($id)
{
    $db = getDB();
    $stmt = $db->prepare("UPDATE users SET is_active = NOT is_active WHERE id = ? AND role = 'user'");
    return $stmt->execute([$id]);
}

function getPaymentsByCabangPaginated($cabang_id, $status = 'pending', $page = 1, $perPage = 10)
{
    $where = ["l.cabang_id = ?"];
    $params = [$cabang_id];

    if ($status !== '' && $status !== 'all') {
        $where[] = "p.status = ?";
        $params[] = $status;
    }

    $sql = "SELECT p.*, r.kode_reservasi, r.tanggal, r.waktu_mulai, r.waktu_selesai, r.total_harga, r.durasi_jam,
            r.status as reservasi_status, r.payment_status as reservasi_payment_status, r.total_dibayar, r.lapangan_id, r.catatan as reservasi_catatan,
            u.nama as user_nama, u.no_telepon, u.email as user_email, l.nama as lapangan_nama,
            c.nama as cabang_nama, c.alamat as cabang_alamat, adm.nama as verified_by_nama
        FROM payments p 
        JOIN reservasi r ON p.reservasi_id = r.id 
        JOIN lapangan l ON r.lapangan_id = l.id 
        JOIN cabang c ON l.cabang_id = c.id
        JOIN users u ON r.user_id = u.id 
        LEFT JOIN users adm ON p.verified_by = adm.id
        WHERE " . implode(' AND ', $where) . " 
        ORDER BY p.created_at DESC";

    return paginate($sql, $params, $page, $perPage);
}

function getOngoingReservasiSummaryByUser($user_id)
{
    $user_id = (int) $user_id;
    $empty = [
        'total' => 0,
        'pending_unpaid' => 0,
        'pending_verif' => 0,
        'confirmed' => 0,
        'label' => '',
        'badge_text' => '',
        'badge_type' => 'none',
        'tooltip' => ''
    ];
    if ($user_id <= 0) {
        return $empty;
    }

    try {
        $db = getDB();
        $stmt = $db->prepare("SELECT r.id, r.status, r.payment_status,
                (SELECT COUNT(*) FROM payments p WHERE p.reservasi_id = r.id AND p.status = 'pending') AS pending_proof_cnt
            FROM reservasi r
            WHERE r.user_id = ?
              AND r.status IN ('pending', 'confirmed')
              AND (r.status = 'pending' OR r.tanggal > CURDATE() OR (r.tanggal = CURDATE() AND r.waktu_selesai > CURTIME()))");
        $stmt->execute([$user_id]);
        $rows = $stmt->fetchAll();

        $pendingUnpaid = 0;
        $pendingVerif = 0;
        $confirmed = 0;
        foreach ($rows as $row) {
            if ($row['status'] === 'confirmed') {
                $confirmed++;
            } elseif ((int) $row['pending_proof_cnt'] > 0) {
                $pendingVerif++;
            } else {
                $pendingUnpaid++;
            }
        }

        $total = $pendingUnpaid + $pendingVerif + $confirmed;
        if ($total === 0) {
            return $empty;
        }

        $parts = [];
        if ($pendingUnpaid > 0) $parts[] = $pendingUnpaid . ' menunggu bayar';
        if ($pendingVerif > 0) $parts[] = $pendingVerif . ' verifikasi';
        if ($confirmed > 0) $parts[] = $confirmed . ' aktif';

        if ($pendingUnpaid > 0) {
            $label = 'Bayar';
            $badgeType = 'urgent';
            $badgeText = $total . ' · Bayar';
        } elseif ($pendingVerif > 0) {
            $label = 'Verifikasi';
            $badgeType = 'verif';
            $badgeText = $total . ' · Verifikasi';
        } else {
            $label = 'Aktif';
            $badgeType = 'active';
            $badgeText = $total . ' · Aktif';
        }

        return [
            'total' => $total,
            'pending_unpaid' => $pendingUnpaid,
            'pending_verif' => $pendingVerif,
            'confirmed' => $confirmed,
            'label' => $label,
            'badge_text' => $badgeText,
            'badge_type' => $badgeType,
            'tooltip' => 'Reservasi berjalan: ' . implode(', ', $parts)
        ];
    } catch (Exception $e) {
        return $empty;
    }
}

// ============================================================
// CHART / DASHBOARD DATA
// ============================================================

function getBookingLast7Days($cabang_id)
{
    $db = getDB();
    $data = [];
    for ($i = 6; $i >= 0; $i--) {
        $date = date('Y-m-d', strtotime("-$i days"));
        $stmt = $db->prepare("SELECT COUNT(*) FROM reservasi r JOIN lapangan l ON r.lapangan_id = l.id WHERE l.cabang_id = ? AND r.tanggal = ? AND r.status != 'cancelled'");
        $stmt->execute([$cabang_id, $date]);
        $data[] = [
            'tanggal' => date('d M', strtotime($date)),
            'hari' => getHariIndo($date),
            'jumlah' => (int) $stmt->fetchColumn()
        ];
    }
    return $data;
}

function getRevenueLast7Days($cabang_id)
{
    $db = getDB();
    $data = [];
    for ($i = 6; $i >= 0; $i--) {
        $date = date('Y-m-d', strtotime("-$i days"));
        $stmt = $db->prepare("SELECT COALESCE(SUM(CASE WHEN r.payment_status = 'paid' THEN r.total_harga ELSE r.total_dibayar END), 0)
            FROM reservasi r JOIN lapangan l ON r.lapangan_id = l.id
            WHERE l.cabang_id = ? AND r.tanggal = ? AND r.status != 'cancelled'");
        $stmt->execute([$cabang_id, $date]);
        $data[] = [
            'tanggal' => date('d M', strtotime($date)),
            'pendapatan' => (int) $stmt->fetchColumn()
        ];
    }
    return $data;
}

function getMonthlyRevenue($cabang_id, $tahun)
{
    $db = getDB();
    $data = [];
    for ($m = 1; $m <= 12; $m++) {
        $stmt = $db->prepare("SELECT COALESCE(SUM(CASE WHEN r.payment_status = 'paid' THEN r.total_harga ELSE r.total_dibayar END), 0)
            FROM reservasi r JOIN lapangan l ON r.lapangan_id = l.id
            WHERE l.cabang_id = ? AND MONTH(r.tanggal) = ? AND YEAR(r.tanggal) = ? AND r.status != 'cancelled'");
        $stmt->execute([$cabang_id, $m, $tahun]);
        $namaBulan = ['', 'Jan', 'Feb', 'Mar', 'Apr', 'Mei', 'Jun', 'Jul', 'Ags', 'Sep', 'Okt', 'Nov', 'Des'];
        $data[] = [
            'bulan' => $namaBulan[$m],
            'pendapatan' => (int) $stmt->fetchColumn()
        ];
    }
    return $data;
}

function getTodayStats($cabang_id)
{
    $db = getDB();
    $today = date('Y-m-d');

    $stmt = $db->prepare("SELECT COUNT(*) FROM reservasi r JOIN lapangan l ON r.lapangan_id = l.id WHERE l.cabang_id = ? AND r.tanggal = ? AND r.status != 'cancelled'");
    $stmt->execute([$cabang_id, $today]);
    $totalHariIni = $stmt->fetchColumn();

    $stmt = $db->prepare("SELECT COALESCE(SUM(CASE WHEN r.payment_status = 'paid' THEN r.total_harga ELSE r.total_dibayar END), 0)
        FROM reservasi r JOIN lapangan l ON r.lapangan_id = l.id
        WHERE l.cabang_id = ? AND r.tanggal = ? AND r.status != 'cancelled'");
    $stmt->execute([$cabang_id, $today]);
    $revenueHariIni = $stmt->fetchColumn();

    $stmt = $db->prepare("SELECT COUNT(*) FROM payments p JOIN reservasi r ON p.reservasi_id = r.id JOIN lapangan l ON r.lapangan_id = l.id WHERE l.cabang_id = ? AND p.status = 'pending'");
    $stmt->execute([$cabang_id]);
    $pendingPayments = $stmt->fetchColumn();

    $stmt = $db->prepare("SELECT COUNT(*) FROM reservasi r JOIN lapangan l ON r.lapangan_id = l.id WHERE l.cabang_id = ? AND r.status = 'pending'");
    $stmt->execute([$cabang_id]);
    $pendingBookings = $stmt->fetchColumn();

    return [
        'booking_hari_ini' => (int) $totalHariIni,
        'revenue_hari_ini' => (int) $revenueHariIni,
        'pending_payments' => (int) $pendingPayments,
        'pending_bookings' => (int) $pendingBookings
    ];
}

// ============================================================
// BLOCKED DATES
// ============================================================

function getBlockedDates($cabang_id)
{
    $db = getDB();
    $stmt = $db->prepare("SELECT bd.*, u.nama as created_by_nama FROM blocked_dates bd JOIN users u ON bd.created_by = u.id WHERE bd.cabang_id = ? ORDER BY bd.tanggal DESC");
    $stmt->execute([$cabang_id]);
    return $stmt->fetchAll();
}

function addBlockedDate($cabang_id, $tanggal, $alasan, $created_by)
{
    $db = getDB();
    try {
        $stmt = $db->prepare("INSERT INTO blocked_dates (cabang_id, tanggal, alasan, created_by) VALUES (?, ?, ?, ?)");
        $stmt->execute([$cabang_id, $tanggal, $alasan, $created_by]);
        return $db->lastInsertId();
    } catch (PDOException $e) {
        return false;
    }
}

function deleteBlockedDate($id, $cabang_id)
{
    $db = getDB();
    $stmt = $db->prepare("DELETE FROM blocked_dates WHERE id = ? AND cabang_id = ?");
    return $stmt->execute([$id, $cabang_id]);
}

function updateBlockedDate($id, $cabang_id, $tanggal, $alasan)
{
    $db = getDB();
    $alasan = trim($alasan);
    if ($alasan === '' || empty($tanggal)) {
        return ['success' => false, 'message' => 'Tanggal dan alasan blokir wajib diisi.'];
    }
    try {
        $stmt = $db->prepare("UPDATE blocked_dates SET tanggal = ?, alasan = ? WHERE id = ? AND cabang_id = ?");
        $stmt->execute([$tanggal, $alasan, $id, $cabang_id]);
        return ['success' => true, 'message' => 'Tanggal diblokir berhasil diperbarui.'];
    } catch (PDOException $e) {
        return ['success' => false, 'message' => 'Tanggal tersebut sudah ada dalam daftar blokir cabang.'];
    }
}

function isDateBlocked($cabang_id, $tanggal)
{
    $db = getDB();
    $stmt = $db->prepare("SELECT COUNT(*) FROM blocked_dates WHERE cabang_id = ? AND tanggal = ?");
    $stmt->execute([$cabang_id, $tanggal]);
    return $stmt->fetchColumn() > 0;
}

// ============================================================
// BLOCKED SLOTS (Per-Court Hourly Slot Blocking)
// ============================================================

function getBlockedSlots($cabang_id, $tanggal = '')
{
    $db = getDB();
    $where = ["bs.cabang_id = ?"];
    $params = [$cabang_id];
    if ($tanggal !== '') {
        $where[] = "bs.tanggal = ?";
        $params[] = $tanggal;
    }
    $stmt = $db->prepare("SELECT bs.*, l.nama as lapangan_nama, COALESCE(u.nama, 'Admin') as created_by_nama
        FROM blocked_slots bs
        JOIN lapangan l ON bs.lapangan_id = l.id
        LEFT JOIN users u ON bs.created_by = u.id
        WHERE " . implode(' AND ', $where) . "
        ORDER BY bs.tanggal DESC, bs.waktu_mulai ASC");
    $stmt->execute($params);
    return $stmt->fetchAll();
}

function addBlockedSlot($cabang_id, $lapangan_id, $tanggal, $waktu_mulai, $durasi, $alasan, $created_by)
{
    $db = getDB();
    $durasi = max(1, (int) $durasi);
    if (strlen($waktu_mulai) === 5) $waktu_mulai .= ':00';
    $waktu_selesai = computeEndTime($waktu_mulai, $durasi);
    if (!$waktu_selesai) {
        return ['success' => false, 'message' => 'Jam slot harus antara 08:00 dan 24:00 WIB.'];
    }
    $alasan = trim($alasan) ?: 'Ditutup Admin';

    // Ensure court belongs to branch
    $stmtLap = $db->prepare("SELECT id FROM lapangan WHERE id = ? AND cabang_id = ?");
    $stmtLap->execute([$lapangan_id, $cabang_id]);
    if (!$stmtLap->fetch()) {
        return ['success' => false, 'message' => 'Lapangan tidak valid.'];
    }

    // Check overlap with existing non-cancelled reservation
    $stmtRes = $db->prepare("SELECT COUNT(*) FROM reservasi WHERE lapangan_id = ? AND tanggal = ? AND status != 'cancelled' AND (waktu_mulai < ? AND waktu_selesai > ?)");
    $stmtRes->execute([$lapangan_id, $tanggal, $waktu_selesai, $waktu_mulai]);
    if ((int) $stmtRes->fetchColumn() > 0) {
        return ['success' => false, 'message' => 'Slot waktu bertabrakan dengan reservasi yang sudah ada!'];
    }

    // Check overlap with existing blocked slot
    $stmtBlk = $db->prepare("SELECT COUNT(*) FROM blocked_slots WHERE lapangan_id = ? AND tanggal = ? AND (waktu_mulai < ? AND waktu_selesai > ?)");
    $stmtBlk->execute([$lapangan_id, $tanggal, $waktu_selesai, $waktu_mulai]);
    if ((int) $stmtBlk->fetchColumn() > 0) {
        return ['success' => false, 'message' => 'Slot waktu tersebut sudah diblokir sebelumnya.'];
    }

    $stmt = $db->prepare("INSERT INTO blocked_slots (cabang_id, lapangan_id, tanggal, waktu_mulai, waktu_selesai, alasan, created_by) VALUES (?, ?, ?, ?, ?, ?, ?)");
    $stmt->execute([$cabang_id, $lapangan_id, $tanggal, $waktu_mulai, $waktu_selesai, $alasan, $created_by]);
    return ['success' => true, 'message' => 'Slot waktu berhasil diblokir dan langsung disinkronkan ke halaman pelanggan.'];
}

function updateBlockedSlot($id, $cabang_id, $lapangan_id, $tanggal, $waktu_mulai, $durasi, $alasan)
{
    $db = getDB();
    $durasi = max(1, (int) $durasi);
    if (strlen($waktu_mulai) === 5) $waktu_mulai .= ':00';
    $waktu_selesai = computeEndTime($waktu_mulai, $durasi);
    if (!$waktu_selesai) {
        return ['success' => false, 'message' => 'Jam slot harus antara 08:00 dan 24:00 WIB.'];
    }
    $alasan = trim($alasan) ?: 'Ditutup Admin';

    $stmtExist = $db->prepare("SELECT id FROM blocked_slots WHERE id = ? AND cabang_id = ?");
    $stmtExist->execute([$id, $cabang_id]);
    if (!$stmtExist->fetch()) {
        return ['success' => false, 'message' => 'Data blokir slot tidak ditemukan.'];
    }

    $stmtLap = $db->prepare("SELECT id FROM lapangan WHERE id = ? AND cabang_id = ?");
    $stmtLap->execute([$lapangan_id, $cabang_id]);
    if (!$stmtLap->fetch()) {
        return ['success' => false, 'message' => 'Lapangan tidak valid.'];
    }

    $stmtRes = $db->prepare("SELECT COUNT(*) FROM reservasi WHERE lapangan_id = ? AND tanggal = ? AND status != 'cancelled' AND (waktu_mulai < ? AND waktu_selesai > ?)");
    $stmtRes->execute([$lapangan_id, $tanggal, $waktu_selesai, $waktu_mulai]);
    if ((int) $stmtRes->fetchColumn() > 0) {
        return ['success' => false, 'message' => 'Slot baru bertabrakan dengan reservasi aktif!'];
    }

    $stmtBlk = $db->prepare("SELECT COUNT(*) FROM blocked_slots WHERE lapangan_id = ? AND tanggal = ? AND id != ? AND (waktu_mulai < ? AND waktu_selesai > ?)");
    $stmtBlk->execute([$lapangan_id, $tanggal, $id, $waktu_selesai, $waktu_mulai]);
    if ((int) $stmtBlk->fetchColumn() > 0) {
        return ['success' => false, 'message' => 'Slot baru bertabrakan dengan blokir slot lainnya!'];
    }

    $db->prepare("UPDATE blocked_slots SET lapangan_id = ?, tanggal = ?, waktu_mulai = ?, waktu_selesai = ?, alasan = ?, updated_at = NOW() WHERE id = ? AND cabang_id = ?")
        ->execute([$lapangan_id, $tanggal, $waktu_mulai, $waktu_selesai, $alasan, $id, $cabang_id]);
    return ['success' => true, 'message' => 'Blokir slot waktu berhasil diperbarui.'];
}

function deleteBlockedSlot($id, $cabang_id)
{
    $db = getDB();
    $stmt = $db->prepare("DELETE FROM blocked_slots WHERE id = ? AND cabang_id = ?");
    return $stmt->execute([$id, $cabang_id]);
}

// ============================================================
// HARGA LOG
// ============================================================

function addHargaLog($cabang_id, $admin_id, $hari, $jam_mulai, $jam_selesai, $harga_lama, $harga_baru, $keterangan = '')
{
    $db = getDB();
    $stmt = $db->prepare("INSERT INTO harga_log (cabang_id, admin_id, hari, jam_mulai, jam_selesai, harga_lama, harga_baru, keterangan) VALUES (?, ?, ?, ?, ?, ?, ?, ?)");
    return $stmt->execute([$cabang_id, $admin_id, $hari, $jam_mulai, $jam_selesai, $harga_lama, $harga_baru, $keterangan]);
}

function getHargaLog($cabang_id, $limit = 20)
{
    $db = getDB();
    $stmt = $db->prepare("SELECT hl.*, u.nama as admin_nama FROM harga_log hl JOIN users u ON hl.admin_id = u.id WHERE hl.cabang_id = ? ORDER BY hl.created_at DESC LIMIT ?");
    $stmt->bindValue(1, $cabang_id, PDO::PARAM_INT);
    $stmt->bindValue(2, $limit, PDO::PARAM_INT);
    $stmt->execute();
    return $stmt->fetchAll();
}

function getHargaByCabang($cabang_id)
{
    $db = getDB();
    // Sort by primary ID ascending so the displayed list starts from record 1 onwards.
    $stmt = $db->prepare("SELECT * FROM harga WHERE (cabang_id = ? OR cabang_id = 0) AND is_active = 1 ORDER BY id ASC");
    $stmt->execute([$cabang_id]);
    return $stmt->fetchAll();
}

function updateHargaRecord($id, $harga_per_jam, $special_price = null, $special_durasi = null)
{
    $db = getDB();
    $stmt = $db->prepare("UPDATE harga SET harga_per_jam = ?, special_price = ?, special_durasi = ? WHERE id = ?");
    return $stmt->execute([$harga_per_jam, $special_price, $special_durasi, $id]);
}

// ============================================================
// PROFILE PHOTO UPLOAD
// ============================================================

function uploadFotoProfil($file)
{
    $allowed = ['image/jpeg', 'image/png', 'image/jpg'];
    $maxSize = 2 * 1024 * 1024; // 2MB

    if (!in_array($file['type'], $allowed)) {
        return ['error' => 'Format file harus JPG atau PNG'];
    }
    if ($file['size'] > $maxSize) {
        return ['error' => 'Ukuran file maksimal 2MB'];
    }

    $ext = pathinfo($file['name'], PATHINFO_EXTENSION);
    $filename = 'foto_' . time() . '_' . mt_rand(1000, 9999) . '.' . $ext;
    $uploadDir = BASE_PATH . 'uploads/foto_profil/';

    if (!is_dir($uploadDir)) {
        mkdir($uploadDir, 0755, true);
    }

    if (move_uploaded_file($file['tmp_name'], $uploadDir . $filename)) {
        return ['success' => 'uploads/foto_profil/' . $filename];
    }
    return ['error' => 'Gagal mengupload file'];
}

function updateUserFoto($id, $foto)
{
    $db = getDB();
    $stmt = $db->prepare("UPDATE users SET foto = ? WHERE id = ?");
    return $stmt->execute([$foto, $id]);
}

// ============================================================
// MANUAL BOOKING (WALK-IN by Admin)
// ============================================================

function computeEndTime($waktu_mulai, $durasi)
{
    $startHour = (int) substr($waktu_mulai, 0, 2);
    $endHour = $startHour + max(1, (int) $durasi);
    if ($startHour < 0 || $endHour > 24) {
        return false;
    }
    return ($endHour === 24) ? '24:00:00' : sprintf('%02d:00:00', $endHour);
}

function createManualReservasi($admin_id, $cabang_id, $nama_pelanggan, $no_telepon, $lapangan_id, $tanggal, $waktu_mulai_or_slots, $durasi = 1, $catatan = '', $rental_items = [], $initialStatus = 'confirmed', $initialPayment = 'paid')
{
    $db = getDB();

    if (!in_array($initialStatus, ['pending', 'confirmed'])) $initialStatus = 'confirmed';
    if (!in_array($initialPayment, ['unpaid', 'dp_paid', 'paid'])) $initialPayment = 'paid';

    // Support both multi-slot array (e.g. ['09:00:00', '15:00:00']) and legacy single start time string
    $slotTimes = [];
    if (is_array($waktu_mulai_or_slots)) {
        $cleanHours = [];
        foreach ($waktu_mulai_or_slots as $t) {
            if (preg_match('/^([01]?\d|2[0-3]):00(?::00)?$/', trim((string) $t), $m)) {
                $h = (int) $m[1];
                $cleanHours[$h] = sprintf('%02d:00:00', $h);
            }
        }
        ksort($cleanHours);
        if (empty($cleanHours)) {
            return false;
        }
        $slotTimes = array_values($cleanHours);
        $durasi = count($slotTimes);
        $firstHour = min(array_keys($cleanHours));
        $lastHour = max(array_keys($cleanHours));
        $waktu_mulai = sprintf('%02d:00:00', $firstHour);
        $waktu_selesai = ($lastHour + 1 === 24) ? '24:00:00' : sprintf('%02d:00:00', $lastHour + 1);
    } else {
        $waktu_mulai = (string) $waktu_mulai_or_slots;
        $durasi = max(1, (int) $durasi);
        $waktu_selesai = computeEndTime($waktu_mulai, $durasi);
        if (!$waktu_selesai) {
            return false;
        }
        $startH = (int) substr($waktu_mulai, 0, 2);
        for ($h = 0; $h < $durasi; $h++) {
            $slotTimes[] = sprintf('%02d:00:00', $startH + $h);
        }
    }

    // Verify court belongs to branch
    $stmtLap = $db->prepare("SELECT id, status FROM lapangan WHERE id = ? AND cabang_id = ?");
    $stmtLap->execute([(int) $lapangan_id, (int) $cabang_id]);
    $lapRow = $stmtLap->fetch();
    if (!$lapRow || $lapRow['status'] !== 'tersedia') {
        return false;
    }

    if (isDateBlocked($cabang_id, $tanggal)) {
        return false;
    }

    // Verify all requested hours are active in jadwal_slots and have no booking/block conflict
    $configuredSlots = getHourlySlotsByCourt($lapangan_id, $cabang_id);
    if (empty($configuredSlots)) {
        return false;
    }
    $activeHours = [];
    foreach ($configuredSlots as $cs) {
        $activeHours[(int) substr($cs['jam_mulai'], 0, 2)] = true;
    }

    $stmtNew = $db->prepare("SELECT COUNT(*) FROM reservasi_slots rs
        JOIN reservasi r ON rs.reservasi_id = r.id
        WHERE rs.lapangan_id = ? AND rs.tanggal = ? AND r.status != 'cancelled' AND (rs.waktu_mulai < ? AND rs.waktu_selesai > ?)");
    $stmtLegacy = $db->prepare("SELECT COUNT(*) FROM reservasi
        WHERE lapangan_id = ? AND tanggal = ? AND status != 'cancelled'
          AND NOT EXISTS (SELECT 1 FROM reservasi_slots rs2 WHERE rs2.reservasi_id = id)
          AND (waktu_mulai < ? AND waktu_selesai > ?)");
    $stmtBlk = $db->prepare("SELECT COUNT(*) FROM blocked_slots
        WHERE lapangan_id = ? AND tanggal = ? AND (waktu_mulai < ? AND waktu_selesai > ?)");

    foreach ($slotTimes as $jm) {
        $h = (int) substr($jm, 0, 2);
        if (!isset($activeHours[$h])) {
            return false;
        }
        $js = ($h + 1 === 24) ? '24:00:00' : sprintf('%02d:00:00', $h + 1);
        $stmtNew->execute([$lapangan_id, $tanggal, $js, $jm]);
        if ((int) $stmtNew->fetchColumn() > 0) return false;
        $stmtLegacy->execute([$lapangan_id, $tanggal, $js, $jm]);
        if ((int) $stmtLegacy->fetchColumn() > 0) return false;
        $stmtBlk->execute([$lapangan_id, $tanggal, $js, $jm]);
        if ((int) $stmtBlk->fetchColumn() > 0) return false;
    }

    $pricing = calculateMultiSlotPrice($cabang_id, $tanggal, $slotTimes);
    $total = (int) $pricing['total'];

    // Validate equipment stock upfront
    if (!empty($rental_items)) {
        foreach ($rental_items as $ri) {
            $eqId = (int) ($ri['equipment_id'] ?? 0);
            $qty = (int) ($ri['quantity'] ?? 0);
            if ($qty > 0) {
                $eq = getEquipmentById($eqId);
                if (!$eq || (int) $eq['available_stock'] < $qty) {
                    return false;
                }
            }
        }
    }

    // Find or create walk-in user
    $user = getUserByEmail('walkin_' . preg_replace('/[^0-9]/', '', $no_telepon) . '@hm.local');
    if (!$user) {
        $stmt = $db->prepare("INSERT INTO users (nama, email, password, no_telepon, role) VALUES (?, ?, ?, ?, 'user')");
        $email = 'walkin_' . preg_replace('/[^0-9]/', '', $no_telepon) . '@hm.local';
        $stmt->execute([$nama_pelanggan, $email, password_hash('walkin123', PASSWORD_DEFAULT), $no_telepon]);
        $user_id = $db->lastInsertId();
    } else {
        $user_id = $user['id'];
    }

    $paidAmount = ($initialPayment === 'paid') ? $total : 0;
    $stmt = $db->prepare("INSERT INTO reservasi (user_id, lapangan_id, tanggal, waktu_mulai, waktu_selesai, durasi_jam, total_harga, total_dibayar, catatan, status, payment_status) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
    $stmt->execute([$user_id, $lapangan_id, $tanggal, $waktu_mulai, $waktu_selesai, $durasi, $total, $paidAmount, $catatan ? $catatan : 'Walk-in booking oleh admin', $initialStatus, $initialPayment]);
    $reservasi_id = (int) $db->lastInsertId();

    if ($reservasi_id) {
        $kode = formatReservasiCode($reservasi_id);
        $db->prepare("UPDATE reservasi SET kode_reservasi = ? WHERE id = ?")->execute([$kode, $reservasi_id]);
        insertHourlySlotsForReservasi($db, $reservasi_id, $cabang_id, $lapangan_id, $tanggal, $slotTimes, $pricing['per_slot']);
    }

    if ($reservasi_id && !empty($rental_items)) {
        $rental_id = createRentalTransaction($reservasi_id, $user_id, $rental_items);
        if ($rental_id && $initialPayment === 'paid') {
            $updatedRes = getReservasiById($reservasi_id);
            if ($updatedRes) {
                updateReservasiPayment($reservasi_id, 'paid', (int) $updatedRes['total_harga']);
            }
        }
    }

    return $reservasi_id;
}

// ============================================================
// REPORT FUNCTIONS (ENHANCED)
// ============================================================

function getStatistikByDateRange($cabang_id, $dari, $sampai)
{
    $db = getDB();
    $stmt = $db->prepare("SELECT 
        COUNT(*) as total_reservasi,
        SUM(CASE WHEN r.status = 'confirmed' THEN 1 ELSE 0 END) as confirmed,
        SUM(CASE WHEN r.status = 'cancelled' THEN 1 ELSE 0 END) as cancelled,
        SUM(CASE WHEN r.status = 'completed' THEN 1 ELSE 0 END) as completed,
        SUM(CASE WHEN r.status = 'pending' THEN 1 ELSE 0 END) as pending,
        COALESCE(SUM(CASE WHEN r.payment_status = 'paid' THEN r.total_harga ELSE 0 END), 0) as pendapatan
        FROM reservasi r JOIN lapangan l ON r.lapangan_id = l.id
        WHERE l.cabang_id = ? AND r.tanggal BETWEEN ? AND ?");
    $stmt->execute([$cabang_id, $dari, $sampai]);
    return $stmt->fetch();
}

function getReservasiForExport($cabang_id, $dari = '', $sampai = '', $status = '', $lapangan_id = '', $sort_by = 'id', $sort_dir = 'ASC', $search = '')
{
    $db = getDB();
    $where = [];
    $params = [];

    if (!empty($cabang_id)) {
        $where[] = "l.cabang_id = ?";
        $params[] = $cabang_id;
    }

    if ($dari) {
        $where[] = "r.tanggal >= ?";
        $params[] = $dari;
    }
    if ($sampai) {
        $where[] = "r.tanggal <= ?";
        $params[] = $sampai;
    }
    if ($status) {
        $where[] = "r.status = ?";
        $params[] = $status;
    }
    if ($lapangan_id) {
        $where[] = "r.lapangan_id = ?";
        $params[] = $lapangan_id;
    }
    if ($search !== '') {
        $s = "%$search%";
        $numericId = (int) preg_replace('/[^0-9]/', '', $search);
        $where[] = "(r.kode_reservasi LIKE ? OR u.nama LIKE ? OR u.no_telepon LIKE ? OR u.email LIKE ? OR l.nama LIKE ? OR r.id = ?)";
        $params = array_merge($params, [$s, $s, $s, $s, $s, $numericId]);
    }

    $allowed_sort = ['id', 'created_at', 'tanggal', 'total_harga', 'status', 'waktu_mulai', 'durasi_jam', 'user_nama'];
    if (!in_array($sort_by, $allowed_sort))
        $sort_by = 'id';
    $sort_dir = strtoupper($sort_dir) === 'DESC' ? 'DESC' : 'ASC';
    $order_col = $sort_by === 'user_nama' ? 'u.nama' : ($sort_by === 'id' ? 'r.id' : 'r.' . $sort_by);
    $whereClause = !empty($where) ? "WHERE " . implode(' AND ', $where) : "";

    $sql = "SELECT COALESCE(r.kode_reservasi, CONCAT('HM-', LPAD(r.id, 4, '0'))) as kode_reservasi, u.nama as pelanggan, u.no_telepon, l.nama as lapangan, r.tanggal, r.waktu_mulai, r.waktu_selesai, r.durasi_jam, r.total_harga, r.status, r.payment_status, r.created_at
        FROM reservasi r 
        JOIN lapangan l ON r.lapangan_id = l.id 
        JOIN cabang c ON l.cabang_id = c.id 
        JOIN users u ON r.user_id = u.id 
        $whereClause ORDER BY {$order_col} {$sort_dir}";

    $stmt = $db->prepare($sql);
    $stmt->execute($params);
    return $stmt->fetchAll();
}

function getLaporanForExport($cabang_id, $dari, $sampai)
{
    $db = getDB();
    $stmt = $db->prepare("SELECT r.tanggal, l.nama as lapangan, COUNT(r.id) as jumlah_booking, 
        COALESCE(SUM(CASE WHEN r.payment_status = 'paid' THEN r.total_harga ELSE 0 END), 0) as pendapatan
        FROM reservasi r JOIN lapangan l ON r.lapangan_id = l.id
        WHERE l.cabang_id = ? AND r.tanggal BETWEEN ? AND ?
        GROUP BY r.tanggal, l.id ORDER BY r.tanggal DESC");
    $stmt->execute([$cabang_id, $dari, $sampai]);
    return $stmt->fetchAll();
}

// ============================================================
// CSRF PROTECTION FUNCTIONS
// ============================================================

function generateCsrfToken()
{
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

function verifyCsrfToken($token)
{
    if (!isset($_SESSION['csrf_token']) || empty($token)) {
        return false;
    }
    return hash_equals($_SESSION['csrf_token'], $token);
}

function csrfInput()
{
    $token = generateCsrfToken();
    return '<input type="hidden" name="csrf_token" value="' . htmlspecialchars($token) . '">';
}

// ============================================================
// EQUIPMENT RENTAL MODULE FUNCTIONS
// ============================================================

// --- OWNER: EQUIPMENT TYPE MASTER DATA ---

function getAllEquipmentTypes($status = '')
{
    $db = getDB();
    if ($status) {
        $stmt = $db->prepare("SELECT * FROM equipment_types WHERE status = ? ORDER BY name");
        $stmt->execute([$status]);
        return $stmt->fetchAll();
    }
    return $db->query("SELECT * FROM equipment_types ORDER BY name")->fetchAll();
}

function getEquipmentTypeById($id)
{
    $db = getDB();
    $stmt = $db->prepare("SELECT * FROM equipment_types WHERE equipment_type_id = ?");
    $stmt->execute([$id]);
    return $stmt->fetch();
}

function createEquipmentType($name, $category, $rental_price, $description, $status = 'active')
{
    $db = getDB();
    $stmt = $db->prepare("INSERT INTO equipment_types (name, category, rental_price, description, status) VALUES (?, ?, ?, ?, ?)");
    $stmt->execute([$name, $category, $rental_price, $description, $status]);
    return $db->lastInsertId();
}

function updateEquipmentType($id, $name, $category, $rental_price, $description, $status)
{
    $db = getDB();
    $stmt = $db->prepare("UPDATE equipment_types SET name = ?, category = ?, rental_price = ?, description = ?, status = ? WHERE equipment_type_id = ?");
    return $stmt->execute([$name, $category, $rental_price, $description, $status, $id]);
}

function toggleEquipmentTypeStatus($id)
{
    $db = getDB();
    $stmt = $db->prepare("UPDATE equipment_types SET status = IF(status = 'active', 'inactive', 'active') WHERE equipment_type_id = ?");
    return $stmt->execute([$id]);
}

function deleteEquipmentType($id)
{
    $db = getDB();

    try {
        $db->beginTransaction();

        $equipmentStmt = $db->prepare("SELECT equipment_id FROM equipment WHERE equipment_type_id = ?");
        $equipmentStmt->execute([$id]);
        $equipmentIds = $equipmentStmt->fetchAll(PDO::FETCH_COLUMN);

        foreach ($equipmentIds as $equipmentId) {
            $db->prepare("DELETE FROM equipment_returns WHERE equipment_id = ?")->execute([$equipmentId]);
            $db->prepare("DELETE FROM rental_transaction_details WHERE equipment_id = ?")->execute([$equipmentId]);
            $db->prepare("DELETE FROM equipment_maintenance WHERE equipment_id = ?")->execute([$equipmentId]);
            $db->prepare("DELETE FROM equipment WHERE equipment_id = ?")->execute([$equipmentId]);
        }

        $inventoryStmt = $db->prepare("SELECT inventory_id FROM inventory WHERE equipment_type_id = ?");
        $inventoryStmt->execute([$id]);
        $inventoryIds = $inventoryStmt->fetchAll(PDO::FETCH_COLUMN);

        if (!empty($inventoryIds)) {
            $placeholders = implode(',', array_fill(0, count($inventoryIds), '?'));
            $db->prepare("DELETE FROM rental_details WHERE inventory_id IN (" . $placeholders . ")")->execute($inventoryIds);
        }

        $db->prepare("DELETE FROM inventory WHERE equipment_type_id = ?")->execute([$id]);
        $stmt = $db->prepare("DELETE FROM equipment_types WHERE equipment_type_id = ?");
        $result = $stmt->execute([$id]);

        $db->commit();
        return $result;
    } catch (PDOException $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        error_log("Failed to delete equipment type #{$id}: " . $e->getMessage());
        return false;
    }
}

// --- ADMIN: INVENTORY MANAGEMENT ---

function getInventoryByCabang($cabang_id)
{
    $db = getDB();
    $stmt = $db->prepare("SELECT i.*, et.name as equipment_name, et.category, et.rental_price, et.status as type_status,
            (i.stock_quantity - i.rented_quantity - i.damaged_quantity) as available_quantity
        FROM inventory i 
        JOIN equipment_types et ON i.equipment_type_id = et.equipment_type_id 
        WHERE i.cabang_id = ?
        ORDER BY et.name");
    $stmt->execute([$cabang_id]);
    return $stmt->fetchAll();
}

function addOrUpdateInventory($cabang_id, $equipment_type_id, $stock_quantity, $item_condition = 'good')
{
    $db = getDB();
    $stmt = $db->prepare("INSERT INTO inventory (cabang_id, equipment_type_id, stock_quantity, item_condition) 
        VALUES (?, ?, ?, ?) 
        ON DUPLICATE KEY UPDATE stock_quantity = stock_quantity + VALUES(stock_quantity), item_condition = VALUES(item_condition)");
    return $stmt->execute([$cabang_id, $equipment_type_id, $stock_quantity, $item_condition]);
}

function updateInventoryStock($inventory_id, $new_stock, $damaged_quantity = 0, $item_condition = 'good')
{
    $db = getDB();
    $stmt = $db->prepare("UPDATE inventory SET stock_quantity = ?, damaged_quantity = ?, item_condition = ? WHERE inventory_id = ?");
    return $stmt->execute([$new_stock, $damaged_quantity, $item_condition, $inventory_id]);
}

// --- USER: EQUIPMENT RENTAL ---

function getAvailableEquipmentForBranch($cabang_id)
{
    $db = getDB();
    $stmt = $db->prepare("SELECT i.inventory_id, et.equipment_type_id, et.name, et.category, et.rental_price, et.description,
            i.stock_quantity, i.rented_quantity, i.damaged_quantity,
            (i.stock_quantity - i.rented_quantity - i.damaged_quantity) as available_quantity
        FROM inventory i 
        JOIN equipment_types et ON i.equipment_type_id = et.equipment_type_id 
        WHERE i.cabang_id = ? AND et.status = 'active' AND (i.stock_quantity - i.rented_quantity - i.damaged_quantity) > 0
        ORDER BY et.name");
    $stmt->execute([$cabang_id]);
    return $stmt->fetchAll();
}

function createRentalTransaction($booking_id, $user_id, $items)
{
    $db = getDB();

    if (empty($items))
        return false;

    try {
        $db->beginTransaction();

        $total_rental_fee = 0;
        $validated_items = [];

        foreach ($items as $item) {
            $itemId = (int) ($item['equipment_id'] ?? $item['inventory_id'] ?? 0);
            $qty = (int) ($item['quantity'] ?? 0);

            if ($qty <= 0 || $itemId <= 0)
                continue;

            // First try finding physical equipment in equipment table
            $stmtEq = $db->prepare("SELECT e.*, et.rental_price as default_price, et.status as type_status
                FROM equipment e
                JOIN equipment_types et ON e.equipment_type_id = et.equipment_type_id
                WHERE e.equipment_id = ? AND e.is_deleted = 0 FOR UPDATE");
            $stmtEq->execute([$itemId]);
            $eq = $stmtEq->fetch();

            if ($eq) {
                if ($eq['equipment_status'] !== 'Available' || $eq['type_status'] !== 'active') {
                    $db->rollBack();
                    return false;
                }
                if ($qty > $eq['available_stock']) {
                    $db->rollBack();
                    return false;
                }
                $price = $eq['rental_price_per_session'] > 0 ? $eq['rental_price_per_session'] : $eq['default_price'];
                $subtotal = $price * $qty;
                $total_rental_fee += $subtotal;

                // Find matching inventory row for compatibility
                $stmtInv = $db->prepare("SELECT inventory_id FROM inventory WHERE cabang_id = ? AND equipment_type_id = ? LIMIT 1");
                $stmtInv->execute([$eq['cabang_id'], $eq['equipment_type_id']]);
                $invId = $stmtInv->fetchColumn() ?: null;

                $validated_items[] = [
                    'equipment_id' => $eq['equipment_id'],
                    'inventory_id' => $invId,
                    'quantity' => $qty,
                    'unit_price' => $price,
                    'subtotal' => $subtotal
                ];
                continue;
            }

            // Fallback: Check inventory table
            $stmtInv = $db->prepare("SELECT i.*, et.rental_price, et.status as type_status
                FROM inventory i
                JOIN equipment_types et ON i.equipment_type_id = et.equipment_type_id
                WHERE i.inventory_id = ? FOR UPDATE");
            $stmtInv->execute([$itemId]);
            $inv = $stmtInv->fetch();

            if (!$inv || $inv['type_status'] !== 'active') {
                $db->rollBack();
                return false;
            }

            $available = $inv['stock_quantity'] - $inv['rented_quantity'] - $inv['damaged_quantity'];
            if ($qty > $available) {
                $db->rollBack();
                return false;
            }

            $subtotal = $inv['rental_price'] * $qty;
            $total_rental_fee += $subtotal;
            $validated_items[] = [
                'equipment_id' => null,
                'inventory_id' => $inv['inventory_id'],
                'quantity' => $qty,
                'unit_price' => $inv['rental_price'],
                'subtotal' => $subtotal
            ];
        }

        if (empty($validated_items)) {
            $db->rollBack();
            return false;
        }

        // Check if reservation is already confirmed and paid (e.g. walk-in booking)
        $stmtBooking = $db->prepare("SELECT status, payment_status FROM reservasi WHERE id = ?");
        $stmtBooking->execute([$booking_id]);
        $booking = $stmtBooking->fetch();
        $isAlreadyConfirmed = ($booking && $booking['status'] === 'confirmed' && $booking['payment_status'] === 'paid');

        $initialRentalStatus = $isAlreadyConfirmed ? 'rented' : 'pending';
        $initialPaymentStatus = $isAlreadyConfirmed ? 'paid' : 'unpaid';

        // Insert rental transaction header
        $stmt = $db->prepare("INSERT INTO rental_transactions (booking_id, user_id, total_rental_fee, payment_status, rental_status) VALUES (?, ?, ?, ?, ?)");
        $stmt->execute([$booking_id, $user_id, $total_rental_fee, $initialPaymentStatus, $initialRentalStatus]);
        $rental_id = $db->lastInsertId();

        // Insert into rental_transaction_details and rental_details
        $initialItemStatus = $isAlreadyConfirmed ? 'in_use' : 'pending';
        $stmtRTD = $db->prepare("INSERT INTO rental_transaction_details (rental_id, equipment_id, quantity, unit_price, subtotal, item_status) VALUES (?, ?, ?, ?, ?, ?)");
        $stmtRD = $db->prepare("INSERT INTO rental_details (rental_id, inventory_id, quantity, unit_price, subtotal) VALUES (?, ?, ?, ?, ?)");

        foreach ($validated_items as $vi) {
            if (!empty($vi['equipment_id'])) {
                $stmtRTD->execute([$rental_id, $vi['equipment_id'], $vi['quantity'], $vi['unit_price'], $vi['subtotal'], $initialItemStatus]);
            }
            if (!empty($vi['inventory_id'])) {
                $stmtRD->execute([$rental_id, $vi['inventory_id'], $vi['quantity'], $vi['unit_price'], $vi['subtotal']]);
            }
        }

        // Update booking total price to include rental
        $stmtUpdateBooking = $db->prepare("UPDATE reservasi SET total_harga = total_harga + ? WHERE id = ?");
        $stmtUpdateBooking->execute([$total_rental_fee, $booking_id]);

        $db->commit();

        // If already confirmed/rented (walk-in), deduct inventory counts immediately
        if ($initialRentalStatus === 'rented') {
            deductEquipmentInventory($rental_id);
        }

        return $rental_id;
    } catch (Exception $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        error_log("createRentalTransaction error: " . $e->getMessage());
        return false;
    }
}

// --- SYSTEM: INVENTORY DEDUCTION ON PAYMENT VERIFICATION & RETURN RESTORATION ---

function processPaymentVerificationWithRental($payment_id, $status, $catatan = '', $verified_by = null)
{
    $db = getDB();
    try {
        $stmt = $db->prepare("UPDATE payments SET status = ?, catatan_admin = ?, verified_by = ?, updated_at = NOW() WHERE id = ?");
        $stmt->execute([$status, $catatan, $verified_by, $payment_id]);

        $payment = getPaymentById($payment_id);
        if (!$payment) {
            return false;
        }
        $reservasi_id = (int) $payment['reservasi_id'];

        syncReservasiAfterPaymentChange($reservasi_id, $verified_by);
        syncConcludedReservationsAndRentals($db);
        return true;
    } catch (Exception $e) {
        error_log("processPaymentVerificationWithRental error: " . $e->getMessage());
        return false;
    }
}

function processEquipmentReturn($rental_id, $admin_id = null, $notes = '', $condition = 'Good')
{
    if (!$admin_id && isset($_SESSION['user_id'])) {
        $admin_id = $_SESSION['user_id'];
    }
    restoreEquipmentInventory($rental_id, $admin_id, $notes ?: 'Pengembalian peralatan manual oleh admin', $condition);
    return true;
}

function getRentalByBookingId($booking_id)
{
    $db = getDB();
    $stmt = $db->prepare("SELECT * FROM rental_transactions WHERE booking_id = ?");
    $stmt->execute([$booking_id]);
    return $stmt->fetch();
}

function getRentalDetailsWithEquipment($rental_id)
{
    $db = getDB();
    $stmt = $db->prepare("SELECT rtd.detail_id, rtd.rental_id, rtd.equipment_id, rtd.quantity, rtd.unit_price, rtd.subtotal,
            rtd.item_status, rtd.condition_on_return, rtd.return_notes, rtd.returned_at,
            e.equipment_name, e.brand, e.model, e.available_stock, e.stock_quantity, e.rented_stock, e.damaged_stock,
            et.category
        FROM rental_transaction_details rtd
        JOIN equipment e ON rtd.equipment_id = e.equipment_id
        JOIN equipment_types et ON e.equipment_type_id = et.equipment_type_id
        WHERE rtd.rental_id = ?");
    $stmt->execute([$rental_id]);
    $details = $stmt->fetchAll();

    if (!empty($details)) {
        return $details;
    }

    $stmt2 = $db->prepare("SELECT rd.*, et.name as equipment_name, et.category, '' as brand, '' as model,
            'pending' as item_status, 'Good' as condition_on_return, '' as return_notes, NULL as returned_at,
            (i.stock_quantity - i.rented_quantity - i.damaged_quantity) as available_stock,
            i.stock_quantity, i.rented_quantity as rented_stock, i.damaged_quantity as damaged_stock
        FROM rental_details rd
        JOIN inventory i ON rd.inventory_id = i.inventory_id
        JOIN equipment_types et ON i.equipment_type_id = et.equipment_type_id
        WHERE rd.rental_id = ?");
    $stmt2->execute([$rental_id]);
    return $stmt2->fetchAll();
}

// ============================================================
// EXTENDED EQUIPMENT INVENTORY DATABASE FUNCTIONS
// ============================================================

function getEquipmentByCabang($cabang_id, $category = '', $search = '')
{
    $db = getDB();
    $where = ["e.cabang_id = ?", "e.is_deleted = 0"];
    $params = [$cabang_id];

    if ($category) {
        $where[] = "et.category = ?";
        $params[] = $category;
    }
    if ($search) {
        $where[] = "(e.equipment_name LIKE ? OR e.brand LIKE ? OR e.model LIKE ?)";
        $s = "%$search%";
        $params[] = $s;
        $params[] = $s;
        $params[] = $s;
    }

    $sql = "SELECT e.*, et.name as category_type_name, et.category 
        FROM equipment e 
        JOIN equipment_types et ON e.equipment_type_id = et.equipment_type_id 
        WHERE " . implode(' AND ', $where) . " 
        ORDER BY e.equipment_name";

    $stmt = $db->prepare($sql);
    $stmt->execute($params);
    return $stmt->fetchAll();
}

function getEquipmentById($equipment_id)
{
    $db = getDB();
    $stmt = $db->prepare("SELECT e.*, et.name as category_type_name, et.category 
        FROM equipment e 
        JOIN equipment_types et ON e.equipment_type_id = et.equipment_type_id 
        WHERE e.equipment_id = ?");
    $stmt->execute([$equipment_id]);
    return $stmt->fetch();
}

function createEquipmentItem($equipment_type_id, $cabang_id, $equipment_name, $brand, $model, $description, $rental_price, $stock_quantity, $condition = 'Good', $image_url = null)
{
    $db = getDB();
    $available_stock = (int) $stock_quantity;
    $stmt = $db->prepare("INSERT INTO equipment (equipment_type_id, cabang_id, equipment_name, brand, model, description, rental_price_per_session, stock_quantity, available_stock, rented_stock, damaged_stock, equipment_condition, equipment_status, image_url)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 0, 0, ?, 'Available', ?)");
    return $stmt->execute([$equipment_type_id, $cabang_id, $equipment_name, $brand, $model, $description, $rental_price, $stock_quantity, $available_stock, $condition, $image_url]);
}

function updateEquipmentItem($equipment_id, $equipment_name, $brand, $model, $description, $rental_price, $stock_quantity, $condition, $image_url = null)
{
    $db = getDB();
    $eq = getEquipmentById($equipment_id);
    if (!$eq)
        return false;

    $new_available = max(0, $stock_quantity - $eq['rented_stock'] - $eq['damaged_stock']);

    $sql = "UPDATE equipment 
        SET equipment_name = ?, brand = ?, model = ?, description = ?, rental_price_per_session = ?, 
            stock_quantity = ?, available_stock = ?, equipment_condition = ?";
    $params = [$equipment_name, $brand, $model, $description, $rental_price, $stock_quantity, $new_available, $condition];

    if ($image_url) {
        $sql .= ", image_url = ?";
        $params[] = $image_url;
    }
    $sql .= " WHERE equipment_id = ?";
    $params[] = $equipment_id;

    $stmt = $db->prepare($sql);
    return $stmt->execute($params);
}

function deleteEquipmentItem($equipment_id)
{
    $db = getDB();
    // Check transaction details
    $stmt = $db->prepare("SELECT COUNT(*) FROM rental_transaction_details WHERE equipment_id = ?");
    $stmt->execute([$equipment_id]);
    if ($stmt->fetchColumn() > 0) {
        // Soft delete
        $stmtDel = $db->prepare("UPDATE equipment SET is_deleted = 1, equipment_status = 'Unavailable' WHERE equipment_id = ?");
        return $stmtDel->execute([$equipment_id]);
    }
    // Hard delete
    $stmtDel = $db->prepare("DELETE FROM equipment WHERE equipment_id = ?");
    return $stmtDel->execute([$equipment_id]);
}

function sendEquipmentToMaintenance($equipment_id, $admin_id, $notes = '')
{
    $db = getDB();
    try {
        $db->beginTransaction();
        $stmt = $db->prepare("UPDATE equipment SET equipment_status = 'Maintenance' WHERE equipment_id = ?");
        $stmt->execute([$equipment_id]);

        $stmtMaint = $db->prepare("INSERT INTO equipment_maintenance (equipment_id, admin_id, status, notes) VALUES (?, ?, 'In_Progress', ?)");
        $stmtMaint->execute([$equipment_id, $admin_id, $notes]);
        $db->commit();
        return true;
    } catch (Exception $e) {
        $db->rollBack();
        return false;
    }
}

function restoreEquipmentFromMaintenance($maintenance_id, $admin_id, $notes = '')
{
    $db = getDB();
    try {
        $db->beginTransaction();
        $stmtM = $db->prepare("SELECT * FROM equipment_maintenance WHERE maintenance_id = ? FOR UPDATE");
        $stmtM->execute([$maintenance_id]);
        $maint = $stmtM->fetch();

        if ($maint && $maint['status'] === 'In_Progress') {
            $db->prepare("UPDATE equipment_maintenance SET end_date = NOW(), status = 'Completed', notes = CONCAT(notes, ' | Resumed: ', ?) WHERE maintenance_id = ?")->execute([$notes, $maintenance_id]);
            $db->prepare("UPDATE equipment SET equipment_status = 'Available', equipment_condition = 'Good' WHERE equipment_id = ?")->execute([$maint['equipment_id']]);
        }
        $db->commit();
        return true;
    } catch (Exception $e) {
        $db->rollBack();
        return false;
    }
}

function getEquipmentMaintenanceLogs($cabang_id)
{
    $db = getDB();
    $stmt = $db->prepare("SELECT em.*, e.equipment_name, e.brand, e.model, e.equipment_condition, e.equipment_status, u.nama as admin_nama
        FROM equipment_maintenance em
        JOIN equipment e ON em.equipment_id = e.equipment_id
        JOIN users u ON em.admin_id = u.id
        WHERE e.cabang_id = ?
        ORDER BY FIELD(em.status, 'In_Progress', 'Completed', 'Cancelled'), em.start_date DESC");
    $stmt->execute([$cabang_id]);
    return $stmt->fetchAll();
}

function updateMaintenanceLogNotes($maintenance_id, $cabang_id, $notes)
{
    $db = getDB();
    $stmt = $db->prepare("SELECT em.maintenance_id FROM equipment_maintenance em
        JOIN equipment e ON em.equipment_id = e.equipment_id
        WHERE em.maintenance_id = ? AND e.cabang_id = ?");
    $stmt->execute([$maintenance_id, $cabang_id]);
    if (!$stmt->fetch()) {
        return false;
    }
    $db->prepare("UPDATE equipment_maintenance SET notes = ? WHERE maintenance_id = ?")
        ->execute([trim($notes), $maintenance_id]);
    return true;
}

function deleteMaintenanceLog($maintenance_id, $cabang_id)
{
    $db = getDB();
    $stmt = $db->prepare("SELECT em.maintenance_id, em.status, em.equipment_id FROM equipment_maintenance em
        JOIN equipment e ON em.equipment_id = e.equipment_id
        WHERE em.maintenance_id = ? AND e.cabang_id = ?");
    $stmt->execute([$maintenance_id, $cabang_id]);
    $row = $stmt->fetch();
    if (!$row) {
        return ['success' => false, 'message' => 'Log perawatan tidak ditemukan di cabang Anda.'];
    }
    if ($row['status'] === 'In_Progress') {
        // Ensure equipment status is restored to Available if active maintenance log is deleted
        $db->prepare("UPDATE equipment SET equipment_status = 'Available' WHERE equipment_id = ?")->execute([$row['equipment_id']]);
    }
    $db->prepare("DELETE FROM equipment_maintenance WHERE maintenance_id = ?")->execute([$maintenance_id]);
    return ['success' => true, 'message' => 'Log perawatan #MT-' . str_pad($maintenance_id, 4, '0', STR_PAD_LEFT) . ' berhasil dihapus.'];
}

// ============================================================
// INVENTORY AUTO-SYNC: Deduct, Restore, and Conclude Helpers
// ============================================================

/**
 * Reconcile equipment (rented_stock, available_stock) and inventory (rented_quantity)
 * deterministically from active rented rental_transaction_details.
 */
function syncEquipmentStockWithActiveRentals($db = null)
{
    if ($db === null) {
        $db = getDB();
    }
    try {
        $db->exec("UPDATE equipment e
            LEFT JOIN (
                SELECT rtd.equipment_id, COALESCE(SUM(rtd.quantity), 0) AS qty_rented
                FROM rental_transaction_details rtd
                JOIN rental_transactions rt ON rtd.rental_id = rt.rental_id
                WHERE rt.rental_status = 'rented' AND rtd.item_status = 'in_use'
                GROUP BY rtd.equipment_id
            ) x ON e.equipment_id = x.equipment_id
            SET e.rented_stock = COALESCE(x.qty_rented, 0),
                e.available_stock = GREATEST(0, e.stock_quantity - e.damaged_stock - COALESCE(x.qty_rented, 0))");

        $db->exec("UPDATE inventory i
            LEFT JOIN (
                SELECT e.cabang_id, e.equipment_type_id, COALESCE(SUM(e.rented_stock), 0) AS qty_rented
                FROM equipment e
                WHERE e.is_deleted = 0
                GROUP BY e.cabang_id, e.equipment_type_id
            ) x ON i.cabang_id = x.cabang_id AND i.equipment_type_id = x.equipment_type_id
            SET i.rented_quantity = COALESCE(x.qty_rented, 0)");
    } catch (Exception $e) {
        error_log("syncEquipmentStockWithActiveRentals error: " . $e->getMessage());
    }
}

/**
 * Mark items as in_use and sync equipment/inventory stock when a rental becomes 'rented'.
 */
function deductEquipmentInventory($rental_id)
{
    $db = getDB();
    $db->prepare("UPDATE rental_transaction_details SET item_status = 'in_use', returned_at = NULL WHERE rental_id = ? AND item_status IN ('pending', 'cancelled')")->execute([$rental_id]);
    syncEquipmentStockWithActiveRentals($db);
}

/**
 * Restore equipment stock when equipment is returned (reservation concluded or manual return).
 */
function restoreEquipmentInventory($rental_id, $admin_id = null, $notes = '', $condition = 'Good')
{
    $db = getDB();
    $allowedConditions = ['Good', 'Fair', 'Damaged'];
    if (!in_array($condition, $allowedConditions)) {
        $condition = 'Good';
    }

    // Fetch items not yet returned
    $stmtEqDetails = $db->prepare("SELECT * FROM rental_transaction_details WHERE rental_id = ? AND item_status != 'returned'");
    $stmtEqDetails->execute([$rental_id]);
    $eqDetails = $stmtEqDetails->fetchAll();

    foreach ($eqDetails as $ed) {
        $db->prepare("UPDATE rental_transaction_details SET item_status = 'returned', condition_on_return = ?, return_notes = ?, returned_at = NOW() WHERE detail_id = ?")
            ->execute([$condition, $notes ?: 'Dikembalikan', $ed['detail_id']]);

        if ($condition === 'Damaged') {
            $db->prepare("UPDATE equipment SET damaged_stock = LEAST(stock_quantity, damaged_stock + ?) WHERE equipment_id = ?")
                ->execute([$ed['quantity'], $ed['equipment_id']]);
        }

        try {
            $stmtReturn = $db->prepare("INSERT INTO equipment_returns (rental_id, equipment_id, admin_id, quantity_returned, condition_on_return, notes) VALUES (?, ?, ?, ?, ?, ?)");
            $stmtReturn->execute([$rental_id, $ed['equipment_id'], $admin_id, $ed['quantity'], $condition, $notes ?: 'Pengembalian otomatis saat periode reservasi selesai']);
        } catch (Exception $e) {
            error_log("equipment_returns insert error: " . $e->getMessage());
        }
    }

    // Update rental_transactions status
    $db->prepare("UPDATE rental_transactions SET rental_status = 'returned', return_date = NOW(), updated_at = NOW() WHERE rental_id = ? AND rental_status = 'rented'")->execute([$rental_id]);
    syncEquipmentStockWithActiveRentals($db);
}

/**
 * PHP-level sync: auto-cancel pending unpaid reservations whose 10-minute payment window expired.
 */
function cancelExpiredUnpaidReservations($db = null)
{
    if ($db === null) {
        $db = getDB();
    }
    try {
        $stmt = $db->query("SELECT r.id, r.catatan FROM reservasi r
            WHERE r.status = 'pending'
              AND r.payment_status = 'unpaid'
              AND r.created_at <= DATE_SUB(NOW(), INTERVAL 10 MINUTE)
              AND NOT EXISTS (
                  SELECT 1 FROM payments p
                  WHERE p.reservasi_id = r.id AND p.status IN ('pending', 'verified')
              )
            LIMIT 50");
        $expired = $stmt->fetchAll();

        if (empty($expired)) {
            return 0;
        }

        $ids = [];
        foreach ($expired as $row) {
            $newNote = trim((string) $row['catatan']);
            $expireTag = '[OTOMATIS DIBATALKAN] Batas waktu pembayaran 10 menit berakhir.';
            if (strpos($newNote, $expireTag) === false) {
                $newNote = $newNote ? ($newNote . "\n" . $expireTag) : $expireTag;
            }
            $db->prepare("UPDATE reservasi SET status = 'cancelled', catatan = ?, updated_at = NOW() WHERE id = ? AND status = 'pending'")
                ->execute([$newNote, $row['id']]);
            $ids[] = (int) $row['id'];
        }

        if (!empty($ids)) {
            $placeholders = implode(',', array_fill(0, count($ids), '?'));
            $db->prepare("UPDATE rental_transaction_details rtd
                JOIN rental_transactions rt ON rtd.rental_id = rt.rental_id
                SET rtd.item_status = 'cancelled'
                WHERE rt.booking_id IN ($placeholders)")->execute($ids);
            $db->prepare("UPDATE rental_transactions SET rental_status = 'cancelled', updated_at = NOW() WHERE booking_id IN ($placeholders)")->execute($ids);
            syncEquipmentStockWithActiveRentals($db);
        }

        return count($ids);
    } catch (Exception $e) {
        error_log("cancelExpiredUnpaidReservations error: " . $e->getMessage());
        return 0;
    }
}

/**
 * Get remaining payment window seconds (600s = 10 minutes) if reservation is awaiting first payment upload.
 * Returns null if countdown does not apply (already paid/confirmed/cancelled or has pending payment awaiting verification).
 */
function getReservationPaymentDeadlineSeconds($reservasi)
{
    if (($reservasi['status'] ?? '') !== 'pending' || ($reservasi['payment_status'] ?? '') !== 'unpaid') {
        return null;
    }
    $db = getDB();
    $stmt = $db->prepare("SELECT COUNT(*) FROM payments WHERE reservasi_id = ? AND status IN ('pending', 'verified')");
    $stmt->execute([$reservasi['id']]);
    if ((int) $stmt->fetchColumn() > 0) {
        return null; // Has uploaded proof awaiting admin review
    }

    $createdTs = strtotime($reservasi['created_at']);
    $deadlineTs = $createdTs + (10 * 60);
    return max(0, $deadlineTs - time());
}

/**
 * PHP-level sync: auto-conclude confirmed reservations whose play period has ended.
 */
function syncConcludedReservationsAndRentals($db)
{
    try {
        $stmt = $db->query("SELECT r.id FROM reservasi r
            WHERE r.status = 'confirmed'
            AND (r.tanggal < CURDATE() OR (r.tanggal = CURDATE() AND r.waktu_selesai <= CURTIME()))
            LIMIT 50");
        $concluded = $stmt->fetchAll();

        foreach ($concluded as $row) {
            $db->prepare("UPDATE reservasi SET status = 'completed', updated_at = NOW() WHERE id = ? AND status = 'confirmed'")->execute([$row['id']]);

            $stmtRental = $db->prepare("SELECT rental_id FROM rental_transactions WHERE booking_id = ? AND rental_status = 'rented'");
            $stmtRental->execute([$row['id']]);
            $rental = $stmtRental->fetch();

            if ($rental) {
                restoreEquipmentInventory($rental['rental_id'], null, 'Otomatis: Reservasi #' . $row['id'] . ' selesai');
            }
        }
    } catch (Exception $e) {
        error_log("syncConcludedReservationsAndRentals error: " . $e->getMessage());
    }
}

// ============================================================
// PAYMENT EDIT, DELETE & SYNC FUNCTIONS
// ============================================================

/**
 * Recalculate reservation and linked rental status after a payment is verified, edited, or deleted.
 */
function syncReservasiAfterPaymentChange($reservasi_id, $admin_id = null)
{
    $db = getDB();
    $res = getReservasiById($reservasi_id);
    if (!$res) {
        return false;
    }

    $totalDibayar = hitungTotalDibayar($reservasi_id);
    $totalHarga = (int) $res['total_harga'];

    if ($totalDibayar >= $totalHarga && $totalDibayar > 0) {
        $newPaymentStatus = 'paid';
    } elseif ($totalDibayar > 0) {
        $newPaymentStatus = 'dp_paid';
    } else {
        $newPaymentStatus = 'unpaid';
    }

    updateReservasiPayment($reservasi_id, $newPaymentStatus, $totalDibayar);

    // Sync reservation status
    $newResStatus = $res['status'];
    if ($totalDibayar > 0 && $res['status'] === 'pending') {
        $newResStatus = 'confirmed';
        $db->prepare("UPDATE reservasi SET status = 'confirmed', updated_at = NOW() WHERE id = ?")->execute([$reservasi_id]);
    } elseif ($totalDibayar === 0 && $res['status'] === 'confirmed') {
        $newResStatus = 'pending';
        $db->prepare("UPDATE reservasi SET status = 'pending', updated_at = NOW() WHERE id = ?")->execute([$reservasi_id]);
    }

    // Sync linked rental transaction
    $stmtRental = $db->prepare("SELECT * FROM rental_transactions WHERE booking_id = ?");
    $stmtRental->execute([$reservasi_id]);
    $rental = $stmtRental->fetch();

    if ($rental) {
        if ($totalDibayar > 0 && $newResStatus !== 'cancelled') {
            $db->prepare("UPDATE rental_transactions SET payment_status = ?, updated_at = NOW() WHERE rental_id = ?")
                ->execute([$newPaymentStatus, $rental['rental_id']]);
            if (in_array($rental['rental_status'], ['pending', 'cancelled']) && $newResStatus !== 'completed') {
                $db->prepare("UPDATE rental_transactions SET rental_status = 'rented', return_date = NULL, updated_at = NOW() WHERE rental_id = ?")
                    ->execute([$rental['rental_id']]);
                deductEquipmentInventory($rental['rental_id']);
            }
        } else {
            // Unpaid or cancelled
            $targetRentalStatus = ($newResStatus === 'cancelled') ? 'cancelled' : 'pending';
            $targetItemStatus = ($newResStatus === 'cancelled') ? 'cancelled' : 'pending';
            $db->prepare("UPDATE rental_transactions SET payment_status = 'unpaid', rental_status = ?, return_date = NULL, updated_at = NOW() WHERE rental_id = ?")
                ->execute([$targetRentalStatus, $rental['rental_id']]);
            $db->prepare("UPDATE rental_transaction_details SET item_status = ?, returned_at = NULL WHERE rental_id = ?")
                ->execute([$targetItemStatus, $rental['rental_id']]);
            syncEquipmentStockWithActiveRentals($db);
        }
    }

    return true;
}

/**
 * Edit an existing payment record (admin) with branch check and full reservation/rental sync.
 */
function updatePaymentRecord($payment_id, $cabang_id, $jenis, $jumlah, $status, $catatan, $admin_id, $new_bukti_path = null)
{
    $db = getDB();
    $stmt = $db->prepare("SELECT p.*, l.cabang_id FROM payments p
        JOIN reservasi r ON p.reservasi_id = r.id
        JOIN lapangan l ON r.lapangan_id = l.id
        WHERE p.id = ? AND l.cabang_id = ?");
    $stmt->execute([$payment_id, $cabang_id]);
    $existing = $stmt->fetch();
    if (!$existing) {
        return ['success' => false, 'message' => 'Pembayaran tidak ditemukan atau bukan milik cabang Anda.'];
    }

    if (!in_array($jenis, ['full', 'dp', 'pelunasan']) || !in_array($status, ['pending', 'verified', 'rejected'])) {
        return ['success' => false, 'message' => 'Data jenis atau status pembayaran tidak valid.'];
    }
    $jumlah = (int) $jumlah;
    if ($jumlah <= 0) {
        return ['success' => false, 'message' => 'Jumlah pembayaran harus lebih dari 0.'];
    }

    $buktiPath = $existing['bukti_transfer'];
    if ($new_bukti_path) {
        $oldFile = BASE_PATH . $existing['bukti_transfer'];
        if ($existing['bukti_transfer'] && strpos($existing['bukti_transfer'], 'uploads/bukti_pembayaran/') === 0 && file_exists($oldFile)) {
            @unlink($oldFile);
        }
        $buktiPath = $new_bukti_path;
    }

    $verifiedBy = in_array($status, ['verified', 'rejected']) ? $admin_id : null;
    $stmtUpd = $db->prepare("UPDATE payments SET jenis = ?, jumlah = ?, status = ?, catatan_admin = ?, bukti_transfer = ?, verified_by = ?, updated_at = NOW() WHERE id = ?");
    $stmtUpd->execute([$jenis, $jumlah, $status, $catatan, $buktiPath, $verifiedBy, $payment_id]);

    syncReservasiAfterPaymentChange((int) $existing['reservasi_id'], $admin_id);
    syncConcludedReservationsAndRentals($db);

    return ['success' => true, 'message' => 'Data pembayaran #' . $payment_id . ' berhasil diperbarui dan disinkronkan.'];
}

/**
 * Delete a payment record (admin), clean up file, sync reservation/rental/stock, optionally cancel reservation.
 */
function deletePaymentRecord($payment_id, $cabang_id, $admin_id = null, $also_cancel_reservasi = false)
{
    $db = getDB();
    $stmt = $db->prepare("SELECT p.*, l.cabang_id FROM payments p
        JOIN reservasi r ON p.reservasi_id = r.id
        JOIN lapangan l ON r.lapangan_id = l.id
        WHERE p.id = ? AND l.cabang_id = ?");
    $stmt->execute([$payment_id, $cabang_id]);
    $existing = $stmt->fetch();
    if (!$existing) {
        return ['success' => false, 'message' => 'Pembayaran tidak ditemukan atau bukan milik cabang Anda.'];
    }

    $reservasi_id = (int) $existing['reservasi_id'];

    // Delete proof file if unused by other payment rows
    if (!empty($existing['bukti_transfer']) && strpos($existing['bukti_transfer'], 'uploads/bukti_pembayaran/') === 0) {
        $stmtRef = $db->prepare("SELECT COUNT(*) FROM payments WHERE bukti_transfer = ? AND id != ?");
        $stmtRef->execute([$existing['bukti_transfer'], $payment_id]);
        if ((int) $stmtRef->fetchColumn() === 0) {
            $fullPath = BASE_PATH . $existing['bukti_transfer'];
            if (file_exists($fullPath)) {
                @unlink($fullPath);
            }
        }
    }

    $db->prepare("DELETE FROM payments WHERE id = ?")->execute([$payment_id]);
    syncReservasiAfterPaymentChange($reservasi_id, $admin_id);

    if ($also_cancel_reservasi) {
        $res = getReservasiById($reservasi_id);
        if ($res) {
            $note = trim((string) $res['catatan']);
            $tag = '[DIBATALKAN ADMIN] Pembayaran #' . $payment_id . ' dihapus.';
            $note = $note ? ($note . "\n" . $tag) : $tag;
            $db->prepare("UPDATE reservasi SET catatan = ? WHERE id = ?")->execute([$note, $reservasi_id]);
            updateReservasiStatus($reservasi_id, 'cancelled');
        }
    }

    return ['success' => true, 'message' => 'Pembayaran #' . $payment_id . ' berhasil dihapus dan status reservasi disinkronkan.'];
}

// ============================================================
// COMPREHENSIVE RENTAL & RETURN FUNCTIONS (admin/pengembalian.php)
// ============================================================

function getRentalsByCabangDetailed($cabang_id, $status_filter = '', $tanggal_filter = '', $search = '')
{
    $db = getDB();
    $where = ["l.cabang_id = ?"];
    $params = [$cabang_id];

    if ($status_filter !== '' && $status_filter !== 'all') {
        $where[] = "rt.rental_status = ?";
        $params[] = $status_filter;
    }
    if ($tanggal_filter !== '') {
        $where[] = "r.tanggal = ?";
        $params[] = $tanggal_filter;
    }
    if ($search !== '') {
        $where[] = "(u.nama LIKE ? OR u.no_telepon LIKE ? OR l.nama LIKE ? OR rt.rental_id = ?)";
        $s = "%$search%";
        $params[] = $s;
        $params[] = $s;
        $params[] = $s;
        $params[] = (int) preg_replace('/[^0-9]/', '', $search);
    }

    $sql = "SELECT rt.*, r.tanggal, r.waktu_mulai, r.waktu_selesai, r.durasi_jam,
            r.total_harga as booking_total_harga, r.status as booking_status, r.payment_status as booking_payment_status,
            l.nama as lapangan_nama, u.nama as user_nama, u.no_telepon, u.email as user_email
        FROM rental_transactions rt
        JOIN reservasi r ON rt.booking_id = r.id
        JOIN lapangan l ON r.lapangan_id = l.id
        JOIN users u ON rt.user_id = u.id
        WHERE " . implode(' AND ', $where) . "
        ORDER BY FIELD(rt.rental_status, 'rented', 'pending', 'returned', 'cancelled'), r.tanggal DESC, rt.created_at DESC";

    $stmt = $db->prepare($sql);
    $stmt->execute($params);
    return $stmt->fetchAll();
}

function updateRentalItemStatus($detail_id, $cabang_id, $new_status, $admin_id, $condition = 'Good', $notes = '')
{
    $db = getDB();
    $allowedStatus = ['pending', 'in_use', 'returned', 'cancelled'];
    $allowedCond = ['Good', 'Fair', 'Damaged'];
    if (!in_array($new_status, $allowedStatus)) {
        return ['success' => false, 'message' => 'Status item tidak valid.'];
    }
    if (!in_array($condition, $allowedCond)) {
        $condition = 'Good';
    }

    $stmt = $db->prepare("SELECT rtd.*, rt.booking_id, rt.rental_status, e.cabang_id, e.equipment_name, e.available_stock, e.damaged_stock, e.stock_quantity
        FROM rental_transaction_details rtd
        JOIN rental_transactions rt ON rtd.rental_id = rt.rental_id
        JOIN equipment e ON rtd.equipment_id = e.equipment_id
        WHERE rtd.detail_id = ? AND e.cabang_id = ?");
    $stmt->execute([$detail_id, $cabang_id]);
    $item = $stmt->fetch();
    if (!$item) {
        return ['success' => false, 'message' => 'Item sewa tidak ditemukan di cabang ini.'];
    }

    $oldStatus = $item['item_status'];
    $oldCond = $item['condition_on_return'];
    $qty = (int) $item['quantity'];

    if ($new_status === 'in_use' && $oldStatus !== 'in_use') {
        if ((int) $item['available_stock'] < $qty) {
            return ['success' => false, 'message' => 'Stok tersedia (' . $item['available_stock'] . ') untuk ' . $item['equipment_name'] . ' tidak mencukupi untuk status Sedang Digunakan (' . $qty . ' unit).'];
        }
        // Revert damaged_stock if previously marked damaged
        if ($oldStatus === 'returned' && $oldCond === 'Damaged') {
            $db->prepare("UPDATE equipment SET damaged_stock = GREATEST(0, damaged_stock - ?) WHERE equipment_id = ?")
                ->execute([$qty, $item['equipment_id']]);
        }
        $db->prepare("UPDATE rental_transaction_details SET item_status = 'in_use', condition_on_return = 'Good', return_notes = ?, returned_at = NULL WHERE detail_id = ?")
            ->execute([$notes ?: null, $detail_id]);
        $db->prepare("UPDATE rental_transactions SET rental_status = 'rented', return_date = NULL, updated_at = NOW() WHERE rental_id = ?")
            ->execute([$item['rental_id']]);
    } elseif ($new_status === 'returned') {
        if ($oldStatus !== 'returned' || $oldCond !== $condition) {
            if ($oldCond !== 'Damaged' && $condition === 'Damaged') {
                $db->prepare("UPDATE equipment SET damaged_stock = LEAST(stock_quantity, damaged_stock + ?) WHERE equipment_id = ?")
                    ->execute([$qty, $item['equipment_id']]);
            } elseif ($oldCond === 'Damaged' && $condition !== 'Damaged') {
                $db->prepare("UPDATE equipment SET damaged_stock = GREATEST(0, damaged_stock - ?) WHERE equipment_id = ?")
                    ->execute([$qty, $item['equipment_id']]);
            }
        }
        $db->prepare("UPDATE rental_transaction_details SET item_status = 'returned', condition_on_return = ?, return_notes = ?, returned_at = NOW() WHERE detail_id = ?")
            ->execute([$condition, $notes ?: 'Dikembalikan via panel admin', $detail_id]);

        if ($oldStatus !== 'returned') {
            $db->prepare("INSERT INTO equipment_returns (rental_id, equipment_id, admin_id, quantity_returned, condition_on_return, notes) VALUES (?, ?, ?, ?, ?, ?)")
                ->execute([$item['rental_id'], $item['equipment_id'], $admin_id, $qty, $condition, $notes ?: 'Update status item menjadi Dikembalikan']);
        }

        // Check if all items in rental are now returned
        $stmtRem = $db->prepare("SELECT COUNT(*) FROM rental_transaction_details WHERE rental_id = ? AND item_status IN ('in_use', 'pending')");
        $stmtRem->execute([$item['rental_id']]);
        if ((int) $stmtRem->fetchColumn() === 0) {
            $db->prepare("UPDATE rental_transactions SET rental_status = 'returned', return_date = NOW(), updated_at = NOW() WHERE rental_id = ?")
                ->execute([$item['rental_id']]);
        }
    } else {
        // pending or cancelled
        if ($oldStatus === 'returned' && $oldCond === 'Damaged') {
            $db->prepare("UPDATE equipment SET damaged_stock = GREATEST(0, damaged_stock - ?) WHERE equipment_id = ?")
                ->execute([$qty, $item['equipment_id']]);
        }
        $db->prepare("UPDATE rental_transaction_details SET item_status = ?, return_notes = ?, returned_at = NULL WHERE detail_id = ?")
            ->execute([$new_status, $notes ?: null, $detail_id]);
        $stmtRem = $db->prepare("SELECT COUNT(*) FROM rental_transaction_details WHERE rental_id = ? AND item_status = 'in_use'");
        $stmtRem->execute([$item['rental_id']]);
        if ((int) $stmtRem->fetchColumn() === 0) {
            $db->prepare("UPDATE rental_transactions SET rental_status = ?, return_date = NULL, updated_at = NOW() WHERE rental_id = ?")
                ->execute([$new_status === 'cancelled' ? 'cancelled' : 'pending', $item['rental_id']]);
        }
    }

    syncEquipmentStockWithActiveRentals($db);
    return ['success' => true, 'message' => 'Status item "' . $item['equipment_name'] . '" berhasil diperbarui dan stok disinkronkan.'];
}

function updateRentalTransactionFull($rental_id, $cabang_id, $rental_status, $payment_status, $admin_id, $condition = 'Good', $notes = '', $item_quantities = [], $durasi_jam = null)
{
    $db = getDB();
    if (!in_array($rental_status, ['pending', 'rented', 'returned', 'cancelled'])) {
        return ['success' => false, 'message' => 'Status sewa tidak valid.'];
    }
    if (!in_array($payment_status, ['unpaid', 'dp_paid', 'paid'])) {
        return ['success' => false, 'message' => 'Status pembayaran tidak valid.'];
    }
    if (!in_array($condition, ['Good', 'Fair', 'Damaged'])) {
        $condition = 'Good';
    }

    $stmt = $db->prepare("SELECT rt.*, r.id as booking_id, r.total_harga as booking_total_harga, r.durasi_jam, r.waktu_mulai, r.tanggal, l.cabang_id
        FROM rental_transactions rt
        JOIN reservasi r ON rt.booking_id = r.id
        JOIN lapangan l ON r.lapangan_id = l.id
        WHERE rt.rental_id = ? AND l.cabang_id = ?");
    $stmt->execute([$rental_id, $cabang_id]);
    $rental = $stmt->fetch();
    if (!$rental) {
        return ['success' => false, 'message' => 'Transaksi sewa tidak ditemukan di cabang ini.'];
    }

    // Update quantities if provided and recalculate fees
    $oldFee = (int) $rental['total_rental_fee'];
    $details = getRentalDetailsWithEquipment($rental_id);
    if (!empty($item_quantities)) {
        $newTotalFee = 0;
        foreach ($details as $d) {
            $detailId = (int) $d['detail_id'];
            $newQty = isset($item_quantities[$detailId]) ? max(1, (int) $item_quantities[$detailId]) : (int) $d['quantity'];
            $oldQty = (int) $d['quantity'];

            if ($rental_status === 'rented' && $newQty > $oldQty) {
                $neededExtra = $newQty - $oldQty;
                if ((int) $d['available_stock'] < $neededExtra) {
                    return ['success' => false, 'message' => 'Stok tidak mencukupi untuk menambah jumlah ' . $d['equipment_name']];
                }
            }
            $newSub = $newQty * (int) $d['unit_price'];
            $newTotalFee += $newSub;
            $db->prepare("UPDATE rental_transaction_details SET quantity = ?, subtotal = ? WHERE detail_id = ?")
                ->execute([$newQty, $newSub, $detailId]);
        }
        $feeDelta = $newTotalFee - $oldFee;
        $db->prepare("UPDATE rental_transactions SET total_rental_fee = ?, updated_at = NOW() WHERE rental_id = ?")
            ->execute([$newTotalFee, $rental_id]);
        if ($feeDelta !== 0) {
            $db->prepare("UPDATE reservasi SET total_harga = GREATEST(0, total_harga + ?), updated_at = NOW() WHERE id = ?")
                ->execute([$feeDelta, $rental['booking_id']]);
        }
    }

    // Optional duration update on linked reservation
    if ($durasi_jam !== null && (int) $durasi_jam > 0 && (int) $durasi_jam !== (int) $rental['durasi_jam']) {
        $newDurasi = (int) $durasi_jam;
        $startHour = (int) substr($rental['waktu_mulai'], 0, 2);
        if ($startHour + $newDurasi <= 24) {
            $newEnd = ($startHour + $newDurasi === 24) ? '24:00:00' : sprintf('%02d:00:00', $startHour + $newDurasi);
            $oldCourtPrice = getHarga($cabang_id, $rental['tanggal'], $rental['waktu_mulai'], (int) $rental['durasi_jam']);
            $newCourtPrice = getHarga($cabang_id, $rental['tanggal'], $rental['waktu_mulai'], $newDurasi);
            $courtDelta = $newCourtPrice - $oldCourtPrice;
            $db->prepare("UPDATE reservasi SET durasi_jam = ?, waktu_selesai = ?, total_harga = GREATEST(0, total_harga + ?), updated_at = NOW() WHERE id = ?")
                ->execute([$newDurasi, $newEnd, $courtDelta, $rental['booking_id']]);
        }
    }

    // If transitioning to rented, verify available stock for items not already in_use
    if ($rental_status === 'rented') {
        $freshDetails = getRentalDetailsWithEquipment($rental_id);
        foreach ($freshDetails as $fd) {
            if ($fd['item_status'] !== 'in_use' && (int) $fd['available_stock'] < (int) $fd['quantity']) {
                return ['success' => false, 'message' => 'Stok tersedia untuk "' . $fd['equipment_name'] . '" tidak mencukupi (' . $fd['available_stock'] . ' tersedia, butuh ' . $fd['quantity'] . ').'];
            }
        }
    }

    // Update transaction header
    $returnDateSql = ($rental_status === 'returned') ? 'NOW()' : 'NULL';
    $db->prepare("UPDATE rental_transactions SET rental_status = ?, payment_status = ?, return_date = $returnDateSql, updated_at = NOW() WHERE rental_id = ?")
        ->execute([$rental_status, $payment_status, $rental_id]);

    // Update child item statuses cleanly
    if ($rental_status === 'returned') {
        restoreEquipmentInventory($rental_id, $admin_id, $notes ?: 'Dikembalikan melalui kelola transaksi sewa', $condition);
    } elseif ($rental_status === 'rented') {
        $db->prepare("UPDATE rental_transaction_details SET item_status = 'in_use', returned_at = NULL, return_notes = ? WHERE rental_id = ?")
            ->execute([$notes ?: null, $rental_id]);
        syncEquipmentStockWithActiveRentals($db);
    } elseif ($rental_status === 'cancelled') {
        $db->prepare("UPDATE rental_transaction_details SET item_status = 'cancelled', returned_at = NULL, return_notes = ? WHERE rental_id = ?")
            ->execute([$notes ?: null, $rental_id]);
        syncEquipmentStockWithActiveRentals($db);
    } else {
        $db->prepare("UPDATE rental_transaction_details SET item_status = 'pending', returned_at = NULL, return_notes = ? WHERE rental_id = ?")
            ->execute([$notes ?: null, $rental_id]);
        syncEquipmentStockWithActiveRentals($db);
    }

    return ['success' => true, 'message' => 'Transaksi sewa #RNT-' . str_pad($rental_id, 4, '0', STR_PAD_LEFT) . ' berhasil diperbarui.'];
}

function getEquipmentReturnsLogByCabang($cabang_id, $limit = 30)
{
    $db = getDB();
    $stmt = $db->prepare("SELECT er.*, e.equipment_name, e.brand, rt.booking_id,
            u.nama as customer_nama, adm.nama as admin_nama
        FROM equipment_returns er
        JOIN equipment e ON er.equipment_id = e.equipment_id
        JOIN rental_transactions rt ON er.rental_id = rt.rental_id
        JOIN users u ON rt.user_id = u.id
        LEFT JOIN users adm ON er.admin_id = adm.id
        WHERE e.cabang_id = ?
        ORDER BY er.return_date DESC
        LIMIT " . (int) $limit);
    $stmt->execute([$cabang_id]);
    return $stmt->fetchAll();
}

// ============================================================
// ADMIN RESERVASI EDIT & DELETE FUNCTIONS (admin/reservasi.php)
// ============================================================

function updateReservasiAdmin($reservasi_id, $cabang_id, $data, $admin_id = null)
{
    $db = getDB();
    $res = getReservasiById($reservasi_id);
    if (!$res || (int) $res['cabang_id'] !== (int) $cabang_id) {
        return ['success' => false, 'message' => 'Reservasi tidak ditemukan di cabang ini.'];
    }

    $lapangan_id = (int) ($data['lapangan_id'] ?? $res['lapangan_id']);
    $tanggal = $data['tanggal'] ?? $res['tanggal'];
    $waktu_mulai = $data['waktu_mulai'] ?? $res['waktu_mulai'];
    if (strlen($waktu_mulai) === 5) {
        $waktu_mulai .= ':00';
    }
    $durasi = max(1, (int) ($data['durasi_jam'] ?? $res['durasi_jam']));
    $startHour = (int) substr($waktu_mulai, 0, 2);
    if ($startHour < 0 || ($startHour + $durasi) > 24) {
        return ['success' => false, 'message' => 'Jam main harus berada antara 00:00 dan 24:00 WIB.'];
    }
    $waktu_selesai = ($startHour + $durasi === 24) ? '24:00:00' : sprintf('%02d:00:00', $startHour + $durasi);

    // Verify court belongs to branch
    $stmtLap = $db->prepare("SELECT id FROM lapangan WHERE id = ? AND cabang_id = ?");
    $stmtLap->execute([$lapangan_id, $cabang_id]);
    if (!$stmtLap->fetch()) {
        return ['success' => false, 'message' => 'Lapangan tidak valid untuk cabang ini.'];
    }

    $status = $data['status'] ?? $res['status'];
    $payment_status = $data['payment_status'] ?? $res['payment_status'];
    if (!in_array($status, ['pending', 'confirmed', 'completed', 'cancelled'])) {
        return ['success' => false, 'message' => 'Status reservasi tidak valid.'];
    }
    if (!in_array($payment_status, ['unpaid', 'dp_paid', 'paid'])) {
        return ['success' => false, 'message' => 'Status pembayaran tidak valid.'];
    }

    // Check slot conflict if not cancelled (checking both reservasi_slots & legacy reservasi)
    if ($status !== 'cancelled') {
        $stmtConflictNew = $db->prepare("SELECT COUNT(*) FROM reservasi_slots rs
            JOIN reservasi r ON rs.reservasi_id = r.id
            WHERE rs.lapangan_id = ? AND rs.tanggal = ? AND r.id != ? AND r.status != 'cancelled'
              AND (rs.waktu_mulai < ? AND rs.waktu_selesai > ?)");
        $stmtConflictNew->execute([$lapangan_id, $tanggal, $reservasi_id, $waktu_selesai, $waktu_mulai]);
        if ((int) $stmtConflictNew->fetchColumn() > 0) {
            return ['success' => false, 'message' => 'Slot waktu pada lapangan dan tanggal tersebut sudah dipesan!'];
        }

        $stmtConflict = $db->prepare("SELECT COUNT(*) FROM reservasi
            WHERE lapangan_id = ? AND tanggal = ? AND id != ? AND status != 'cancelled'
              AND NOT EXISTS (SELECT 1 FROM reservasi_slots rs2 WHERE rs2.reservasi_id = id)
              AND (waktu_mulai < ? AND waktu_selesai > ?)");
        $stmtConflict->execute([$lapangan_id, $tanggal, $reservasi_id, $waktu_selesai, $waktu_mulai]);
        if ((int) $stmtConflict->fetchColumn() > 0) {
            return ['success' => false, 'message' => 'Slot waktu pada lapangan dan tanggal tersebut sudah dipesan!'];
        }

        $stmtBlk = $db->prepare("SELECT COUNT(*) FROM blocked_slots
            WHERE lapangan_id = ? AND tanggal = ? AND (waktu_mulai < ? AND waktu_selesai > ?)");
        $stmtBlk->execute([$lapangan_id, $tanggal, $waktu_selesai, $waktu_mulai]);
        if ((int) $stmtBlk->fetchColumn() > 0) {
            return ['success' => false, 'message' => 'Slot waktu pada lapangan dan tanggal tersebut sedang diblokir admin!'];
        }
    }

    // Calculate total_harga if auto-recalculate requested or omitted
    if (!empty($data['auto_calc_price'])) {
        $courtPrice = getHarga($cabang_id, $tanggal, $waktu_mulai, $durasi);
        $rental = getRentalByBookingId($reservasi_id);
        $rentalFee = $rental ? (int) $rental['total_rental_fee'] : 0;
        $total_harga = $courtPrice + $rentalFee;
    } else {
        $total_harga = max(0, (int) ($data['total_harga'] ?? $res['total_harga']));
    }

    $total_dibayar = isset($data['total_dibayar']) ? max(0, (int) $data['total_dibayar']) : (int) $res['total_dibayar'];
    if ($payment_status === 'paid' && $total_dibayar === 0) {
        $total_dibayar = $total_harga;
    } elseif ($payment_status === 'unpaid') {
        $total_dibayar = 0;
    }

    $catatan = trim($data['catatan'] ?? $res['catatan'] ?? '');
    $kode = formatReservasiCode($reservasi_id, $res['kode_reservasi'] ?? null);

    $stmtUpd = $db->prepare("UPDATE reservasi
        SET kode_reservasi = ?, lapangan_id = ?, tanggal = ?, waktu_mulai = ?, waktu_selesai = ?, durasi_jam = ?,
            total_harga = ?, status = ?, payment_status = ?, total_dibayar = ?, catatan = ?, updated_at = NOW()
        WHERE id = ?");
    $stmtUpd->execute([
        $kode, $lapangan_id, $tanggal, $waktu_mulai, $waktu_selesai, $durasi,
        $total_harga, $status, $payment_status, $total_dibayar, $catatan, $reservasi_id
    ]);

    // Sync reservasi_slots when schedule changed or slots weren't recorded yet
    $scheduleChanged = ((int)$lapangan_id !== (int)$res['lapangan_id']) || ($tanggal !== $res['tanggal']) || ($waktu_mulai !== $res['waktu_mulai']) || ((int)$durasi !== (int)$res['durasi_jam']);
    $existingSlotsCount = (int)$db->query("SELECT COUNT(*) FROM reservasi_slots WHERE reservasi_id = " . (int)$reservasi_id)->fetchColumn();
    if ($scheduleChanged || $existingSlotsCount === 0) {
        $db->prepare("DELETE FROM reservasi_slots WHERE reservasi_id = ?")->execute([$reservasi_id]);
        $slotTimes = [];
        for ($h = 0; $h < $durasi; $h++) {
            $slotTimes[] = sprintf('%02d:00:00', $startHour + $h);
        }
        insertHourlySlotsForReservasi($db, $reservasi_id, $cabang_id, $lapangan_id, $tanggal, $slotTimes);
    }

    // Sync associated rental transaction & inventory
    updateReservasiStatus($reservasi_id, $status);

    $rental = getRentalByBookingId($reservasi_id);
    if ($rental) {
        $db->prepare("UPDATE rental_transactions SET payment_status = ?, updated_at = NOW() WHERE rental_id = ?")
            ->execute([$payment_status, $rental['rental_id']]);
    }

    return ['success' => true, 'message' => 'Reservasi ' . $kode . ' berhasil diperbarui dan disinkronkan!'];
}

function deleteReservasiAdmin($reservasi_id, $cabang_id)
{
    $db = getDB();
    $res = getReservasiById($reservasi_id);
    if (!$res || (int) $res['cabang_id'] !== (int) $cabang_id) {
        return ['success' => false, 'message' => 'Reservasi tidak ditemukan di cabang ini.'];
    }

    // Remove payment proof files safely
    $payments = getPaymentsByReservasi($reservasi_id);
    foreach ($payments as $p) {
        if (!empty($p['bukti_transfer']) && strpos($p['bukti_transfer'], 'uploads/bukti_pembayaran/') === 0) {
            $fullPath = BASE_PATH . $p['bukti_transfer'];
            if (file_exists($fullPath)) {
                @unlink($fullPath);
            }
        }
    }

    // Cancel any rented equipment before cascade delete
    $rental = getRentalByBookingId($reservasi_id);
    if ($rental) {
        $db->prepare("UPDATE rental_transaction_details SET item_status = 'cancelled' WHERE rental_id = ?")->execute([$rental['rental_id']]);
        $db->prepare("UPDATE rental_transactions SET rental_status = 'cancelled' WHERE rental_id = ?")->execute([$rental['rental_id']]);
    }

    $db->prepare("DELETE FROM reservasi WHERE id = ?")->execute([$reservasi_id]);
    syncEquipmentStockWithActiveRentals($db);

    return ['success' => true, 'message' => 'Reservasi #' . $reservasi_id . ' berhasil dihapus permanen dan stok/jadwal telah dibebaskan.'];
}
?>