<?php
/**
 * FILE: config/config.php
 * FUNGSI: Konfigurasi database, session, base URL, helper dasar
 */

if (session_status() === PHP_SESSION_NONE) {
    @session_start();
}
date_default_timezone_set('Asia/Jakarta');

// Base URL & Path
define('BASE_URL', 'http://localhost/hm-badminton/');
define('BASE_PATH', dirname(__DIR__) . '/');

// Database
define('DB_HOST', 'localhost');
define('DB_USER', 'root');
define('DB_PASS', '');
define('DB_NAME', 'hm_badminton');

/**
 * Get PDO database connection (singleton)
 */
function getDB() {
    static $db = null;
    if ($db === null) {
        try {
            $db = new PDO(
                "mysql:host=" . DB_HOST . ";dbname=" . DB_NAME . ";charset=utf8mb4",
                DB_USER,
                DB_PASS,
                [
                    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC
                ]
            );
            // Check if jadwal_slots already exists before ensuring schema
            $hadJadwalSlots = (bool)$db->query("SHOW TABLES LIKE 'jadwal_slots'")->fetchColumn();

            // Ensure extended equipment inventory database tables exist
            $db->exec("CREATE TABLE IF NOT EXISTS equipment_types (
                equipment_type_id INT AUTO_INCREMENT PRIMARY KEY,
                name VARCHAR(100) NOT NULL,
                category ENUM('Racket', 'Shuttlecock', 'Shoes', 'Jersey', 'Sports Bag', 'Grip', 'Net', 'Training Cone', 'Wristband', 'Towel', 'Other') NOT NULL DEFAULT 'Racket',
                rental_price INT NOT NULL,
                description TEXT DEFAULT NULL,
                status ENUM('active', 'inactive') NOT NULL DEFAULT 'active',
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                INDEX idx_category (category),
                INDEX idx_status (status)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

            CREATE TABLE IF NOT EXISTS equipment (
                equipment_id INT AUTO_INCREMENT PRIMARY KEY,
                equipment_type_id INT NOT NULL,
                cabang_id INT NOT NULL,
                equipment_name VARCHAR(150) NOT NULL,
                brand VARCHAR(100) NOT NULL,
                model VARCHAR(100) DEFAULT NULL,
                description TEXT DEFAULT NULL,
                rental_price_per_session INT NOT NULL,
                stock_quantity INT NOT NULL DEFAULT 0,
                available_stock INT NOT NULL DEFAULT 0,
                rented_stock INT NOT NULL DEFAULT 0,
                damaged_stock INT NOT NULL DEFAULT 0,
                equipment_condition ENUM('New', 'Good', 'Fair', 'Damaged') NOT NULL DEFAULT 'Good',
                equipment_status ENUM('Available', 'Unavailable', 'Maintenance') NOT NULL DEFAULT 'Available',
                image_url VARCHAR(255) DEFAULT NULL,
                is_deleted TINYINT(1) NOT NULL DEFAULT 0,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                FOREIGN KEY (equipment_type_id) REFERENCES equipment_types(equipment_type_id) ON DELETE RESTRICT,
                FOREIGN KEY (cabang_id) REFERENCES cabang(id) ON DELETE CASCADE,
                INDEX idx_cabang_status (cabang_id, equipment_status),
                INDEX idx_search (equipment_name, brand, model)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

            CREATE TABLE IF NOT EXISTS inventory (
                inventory_id INT AUTO_INCREMENT PRIMARY KEY,
                cabang_id INT NOT NULL,
                equipment_type_id INT NOT NULL,
                stock_quantity INT NOT NULL DEFAULT 0,
                rented_quantity INT NOT NULL DEFAULT 0,
                damaged_quantity INT NOT NULL DEFAULT 0,
                item_condition ENUM('good', 'fair', 'damaged') NOT NULL DEFAULT 'good',
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                FOREIGN KEY (cabang_id) REFERENCES cabang(id) ON DELETE CASCADE,
                FOREIGN KEY (equipment_type_id) REFERENCES equipment_types(equipment_type_id) ON DELETE RESTRICT,
                UNIQUE KEY uk_cabang_equipment (cabang_id, equipment_type_id),
                INDEX idx_branch_inventory (cabang_id, equipment_type_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

            CREATE TABLE IF NOT EXISTS rental_transactions (
                rental_id INT AUTO_INCREMENT PRIMARY KEY,
                booking_id INT NOT NULL,
                user_id INT NOT NULL,
                rental_date TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                return_date TIMESTAMP NULL DEFAULT NULL,
                total_rental_fee INT NOT NULL DEFAULT 0,
                payment_status ENUM('unpaid', 'dp_paid', 'paid') NOT NULL DEFAULT 'unpaid',
                rental_status ENUM('pending', 'rented', 'returned', 'cancelled') NOT NULL DEFAULT 'pending',
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                FOREIGN KEY (booking_id) REFERENCES reservasi(id) ON DELETE CASCADE,
                FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
                INDEX idx_booking (booking_id),
                INDEX idx_user (user_id),
                INDEX idx_rental_status (rental_status)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

            CREATE TABLE IF NOT EXISTS rental_transaction_details (
                detail_id INT AUTO_INCREMENT PRIMARY KEY,
                rental_id INT NOT NULL,
                equipment_id INT NOT NULL,
                quantity INT NOT NULL,
                unit_price INT NOT NULL,
                subtotal INT NOT NULL,
                item_status ENUM('pending', 'in_use', 'returned', 'cancelled') NOT NULL DEFAULT 'pending',
                condition_on_return ENUM('Good', 'Fair', 'Damaged') NOT NULL DEFAULT 'Good',
                return_notes TEXT DEFAULT NULL,
                returned_at TIMESTAMP NULL DEFAULT NULL,
                FOREIGN KEY (rental_id) REFERENCES rental_transactions(rental_id) ON DELETE CASCADE,
                FOREIGN KEY (equipment_id) REFERENCES equipment(equipment_id) ON DELETE RESTRICT,
                INDEX idx_rental (rental_id),
                INDEX idx_equipment (equipment_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

            CREATE TABLE IF NOT EXISTS rental_details (
                detail_id INT AUTO_INCREMENT PRIMARY KEY,
                rental_id INT NOT NULL,
                inventory_id INT NOT NULL,
                quantity INT NOT NULL,
                unit_price INT NOT NULL,
                subtotal INT NOT NULL,
                FOREIGN KEY (rental_id) REFERENCES rental_transactions(rental_id) ON DELETE CASCADE,
                FOREIGN KEY (inventory_id) REFERENCES inventory(inventory_id) ON DELETE RESTRICT
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

            CREATE TABLE IF NOT EXISTS equipment_returns (
                return_id INT AUTO_INCREMENT PRIMARY KEY,
                rental_id INT NOT NULL,
                equipment_id INT NOT NULL,
                admin_id INT NULL DEFAULT NULL,
                return_date TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                quantity_returned INT NOT NULL,
                condition_on_return ENUM('Good', 'Fair', 'Damaged') NOT NULL DEFAULT 'Good',
                notes TEXT DEFAULT NULL,
                FOREIGN KEY (rental_id) REFERENCES rental_transactions(rental_id) ON DELETE CASCADE,
                FOREIGN KEY (equipment_id) REFERENCES equipment(equipment_id) ON DELETE RESTRICT,
                FOREIGN KEY (admin_id) REFERENCES users(id) ON DELETE SET NULL,
                INDEX idx_return_rental (rental_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

            CREATE TABLE IF NOT EXISTS equipment_maintenance (
                maintenance_id INT AUTO_INCREMENT PRIMARY KEY,
                equipment_id INT NOT NULL,
                admin_id INT NOT NULL,
                start_date TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                end_date TIMESTAMP NULL DEFAULT NULL,
                status ENUM('In_Progress', 'Completed', 'Cancelled') NOT NULL DEFAULT 'In_Progress',
                notes TEXT DEFAULT NULL,
                FOREIGN KEY (equipment_id) REFERENCES equipment(equipment_id) ON DELETE CASCADE,
                FOREIGN KEY (admin_id) REFERENCES users(id) ON DELETE CASCADE,
                INDEX idx_maintenance_equip (equipment_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

            CREATE TABLE IF NOT EXISTS blocked_slots (
                id INT AUTO_INCREMENT PRIMARY KEY,
                cabang_id INT NOT NULL,
                lapangan_id INT NOT NULL,
                tanggal DATE NOT NULL,
                waktu_mulai TIME NOT NULL,
                waktu_selesai TIME NOT NULL,
                alasan VARCHAR(255) NOT NULL DEFAULT 'Ditutup / Perawatan',
                created_by INT NULL DEFAULT NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                FOREIGN KEY (cabang_id) REFERENCES cabang(id) ON DELETE CASCADE,
                FOREIGN KEY (lapangan_id) REFERENCES lapangan(id) ON DELETE CASCADE,
                FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL,
                INDEX idx_slot_lookup (lapangan_id, tanggal)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

            CREATE TABLE IF NOT EXISTS jadwal_slots (
                id INT AUTO_INCREMENT PRIMARY KEY,
                cabang_id INT NOT NULL,
                lapangan_id INT NULL DEFAULT NULL,
                jam_mulai TIME NOT NULL,
                jam_selesai TIME NOT NULL,
                is_active TINYINT(1) NOT NULL DEFAULT 1,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                FOREIGN KEY (cabang_id) REFERENCES cabang(id) ON DELETE CASCADE,
                FOREIGN KEY (lapangan_id) REFERENCES lapangan(id) ON DELETE CASCADE,
                UNIQUE KEY uniq_lapangan_slot (lapangan_id, jam_mulai),
                INDEX idx_jadwal_slot_lookup (cabang_id, lapangan_id, is_active, jam_mulai)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

            CREATE TABLE IF NOT EXISTS reservasi_slots (
                id INT AUTO_INCREMENT PRIMARY KEY,
                reservasi_id INT NOT NULL,
                lapangan_id INT NOT NULL,
                tanggal DATE NOT NULL,
                waktu_mulai TIME NOT NULL,
                waktu_selesai TIME NOT NULL,
                harga INT NOT NULL DEFAULT 0,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                FOREIGN KEY (reservasi_id) REFERENCES reservasi(id) ON DELETE CASCADE,
                FOREIGN KEY (lapangan_id) REFERENCES lapangan(id) ON DELETE CASCADE,
                UNIQUE KEY uniq_res_slot_time (reservasi_id, waktu_mulai),
                INDEX idx_res_slot_lookup (lapangan_id, tanggal, waktu_mulai),
                INDEX idx_res_slot_parent (reservasi_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;");

        // Auto-seed default hourly slots (08:00 - 24:00) per court when table is first created
        if (!$hadJadwalSlots) {
            $courtsForSlots = $db->query("SELECT id, cabang_id FROM lapangan")->fetchAll();
            if (!empty($courtsForSlots)) {
                $seedStmt = $db->prepare("INSERT IGNORE INTO jadwal_slots (cabang_id, lapangan_id, jam_mulai, jam_selesai, is_active) VALUES (?, ?, ?, ?, 1)");
                foreach ($courtsForSlots as $cRow) {
                    for ($h = 8; $h <= 23; $h++) {
                        $jm = sprintf('%02d:00:00', $h);
                        $js = ($h + 1 === 24) ? '24:00:00' : sprintf('%02d:00:00', $h + 1);
                        $seedStmt->execute([(int)$cRow['cabang_id'], (int)$cRow['id'], $jm, $js]);
                    }
                }
            }
        }

            // Ensure reservasi has kode_reservasi column for iconic synchronized codes
            $kodeColCheck = $db->query("SHOW COLUMNS FROM reservasi LIKE 'kode_reservasi'")->fetch();
            if (!$kodeColCheck) {
                $db->exec("ALTER TABLE reservasi ADD COLUMN kode_reservasi VARCHAR(32) NULL DEFAULT NULL AFTER id, ADD UNIQUE KEY uniq_kode_reservasi (kode_reservasi)");
                $db->exec("UPDATE reservasi SET kode_reservasi = CONCAT('HM-', LPAD(id, 4, '0')) WHERE kode_reservasi IS NULL OR kode_reservasi = ''");
            }

            // Ensure rental_transaction_details has per-item status tracking columns
            $colCheck = $db->query("SHOW COLUMNS FROM rental_transaction_details LIKE 'item_status'")->fetch();
            if (!$colCheck) {
                $db->exec("ALTER TABLE rental_transaction_details
                    ADD COLUMN item_status ENUM('pending', 'in_use', 'returned', 'cancelled') NOT NULL DEFAULT 'pending' AFTER subtotal,
                    ADD COLUMN condition_on_return ENUM('Good', 'Fair', 'Damaged') NOT NULL DEFAULT 'Good' AFTER item_status,
                    ADD COLUMN return_notes TEXT DEFAULT NULL AFTER condition_on_return,
                    ADD COLUMN returned_at TIMESTAMP NULL DEFAULT NULL AFTER return_notes");
                $db->exec("UPDATE rental_transaction_details rtd
                    JOIN rental_transactions rt ON rtd.rental_id = rt.rental_id
                    SET rtd.item_status = CASE
                        WHEN rt.rental_status = 'rented' THEN 'in_use'
                        WHEN rt.rental_status = 'returned' THEN 'returned'
                        WHEN rt.rental_status = 'cancelled' THEN 'cancelled'
                        ELSE 'pending'
                    END,
                    rtd.returned_at = CASE WHEN rt.rental_status = 'returned' THEN rt.return_date ELSE NULL END");
            }
        } catch (PDOException $e) {
            error_log("DB Connection Error: " . $e->getMessage());
            die("Terjadi kesalahan pada sistem. Silakan coba lagi nanti.");
        }
    }

    static $isSyncing = false;
    if (!$isSyncing) {
        $isSyncing = true;
        if (function_exists('cancelExpiredUnpaidReservations')) {
            cancelExpiredUnpaidReservations($db);
        }
        if (function_exists('syncConcludedReservationsAndRentals')) {
            syncConcludedReservationsAndRentals($db);
        }
        $isSyncing = false;
    }

    return $db;
}

/**
 * Cek apakah user sudah login
 */
function isLoggedIn() {
    return isset($_SESSION['user_id']);
}

/**
 * Cek apakah user adalah admin
 */
function isAdmin() {
    return isset($_SESSION['role']) && $_SESSION['role'] === 'admin';
}

/**
 * Cek apakah user adalah owner
 */
function isOwner() {
    return isset($_SESSION['role']) && $_SESSION['role'] === 'owner';
}

/**
 * Redirect ke URL (relative terhadap BASE_URL)
 */
function redirect($url) {
    header("Location: " . BASE_URL . $url);
    exit;
}

/**
 * Set flash message ke session
 */
function setFlash($message, $type = 'success') {
    $_SESSION['flash'] = ['message' => $message, 'type' => $type];
}

/**
 * Ambil dan hapus flash message dari session
 */
function flashMessage() {
    if (isset($_SESSION['flash'])) {
        $msg = $_SESSION['flash'];
        unset($_SESSION['flash']);
        return $msg;
    }
    return null;
}
?>
