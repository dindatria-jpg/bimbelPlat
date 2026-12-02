<?php
/**
 * landing.php — Halaman Landing E-Presensi SMK Negeri 1 Pedan
 * ------------------------------------------------------------------
 * • Data pengaturan, jumlah siswa, dan kehadiran dibaca dari db_absensi.
 * • Cache 3 menit menjaga halaman tetap ringan saat banyak siswa mengakses.
 * • Cache dilindungi lock file (flock) agar tidak terjadi query bersamaan.
 * • Membaca kolom sesuai struktur tabel pengaturan, users, dan absensi.
 *   Tabel pengumuman bersifat opsional.
 * • Admin yang login bisa membuka landing.php?refresh=1 untuk memaksa
 *   rebuild cache (hasil deteksi tabel tampil sebagai komentar HTML).
 * • Tautan akses mengikuti sesi yang dipakai index.php.
 */

/* ============================================================
   1. KONFIGURASI
   ============================================================ */
date_default_timezone_set('Asia/Jakarta');

if (isset($_GET['jam_server'])) {
    header('Content-Type: application/json; charset=UTF-8');
    header('Cache-Control: no-store');
    echo json_encode(['epoch_ms' => (int)floor(microtime(true) * 1000)]);
    exit;
}

header('Cache-Control: private, no-cache');

const CACHE_TTL = 180; // Ringkasan diperbarui maksimal setiap 3 menit.
const LOGIN_URL = 'index.php?login=1';

$cacheDir  = __DIR__ . '/cache';
$cacheFile = $cacheDir . '/landing_data_v2.json';
$lockFile  = $cacheDir . '/landing_v2.lock';

$DEFAULTS = [
    'nama_sekolah' => 'SMK Negeri 1 Pedan',
    'slogan'       => 'Presensi harian yang cepat, akurat, dan mudah dipakai langsung dari HP kamu.',
    'jam_masuk'    => '06:00',
    'batas_tepat'  => '07:00',
    'jam_pulang'   => '15:00',
    'alamat'       => 'Pedan, Klaten, Jawa Tengah',
    'radius'       => 100,
    'total_siswa'             => 0,
    'total_hadir_hari_ini'     => 0,
    'total_terlambat_hari_ini'=> 0,
    'total_pulang_hari_ini'    => 0,
    'db_connected'             => false,
    'logo'                     => 'smk.jpeg',
    'pengumuman'               => null,
];

/* ============================================================
   2. FUNGSI BANTU
   ============================================================ */
function h($s) { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }

function tbl_exists($conn, $t) {
    $allowed = ['pengaturan', 'pengaturan_sekolah', 'settings', 'setting', 'sekolah', 'konfigurasi', 'config', 'users', 'siswa', 'absensi', 'pengumuman', 'announcements', 'informasi'];
    if (!in_array($t, $allowed, true)) { return false; }
    $safe = mysqli_real_escape_string($conn, $t);
    $r = @mysqli_query($conn, "SHOW TABLES LIKE '{$safe}'");
    return $r && mysqli_num_rows($r) > 0;
}

function tbl_cols($conn, $t) {
    $cols = [];
    if (!preg_match('/^[a-zA-Z0-9_]+$/', $t)) { return $cols; }
    $r = @mysqli_query($conn, "SHOW COLUMNS FROM `{$t}`");
    if ($r) {
        while ($row = mysqli_fetch_assoc($r)) {
            $cols[strtolower($row['Field'])] = $row['Field'];
        }
    }
    return $cols;
}

function pick_col($cols, $cands) {
    foreach ($cands as $c) {
        $key = strtolower($c);
        if (isset($cols[$key])) { return $cols[$key]; }
    }
    return null;
}

function norm_time($v) {
    $v = trim((string)$v);
    if (preg_match('/^(\d{1,2}):(\d{2})/', $v, $m)) {
        $hour = (int)$m[1];
        $minute = (int)$m[2];
        if ($hour <= 23 && $minute <= 59) { return sprintf('%02d:%02d', $hour, $minute); }
    }
    return null;
}

function cache_read($file) {
    if (!is_file($file)) { return null; }
    $raw = @file_get_contents($file);
    if ($raw === false) { return null; }
    $d = json_decode($raw, true);
    return is_array($d) ? $d : null;
}

function write_cache($dir, $file, $data) {
    if (!is_dir($dir)) { @mkdir($dir, 0750, true); }
    if (!is_dir($dir) || !is_writable($dir)) { return false; }

    $ht = $dir . '/.htaccess';
    if (!file_exists($ht)) {
        @file_put_contents($ht, "Require all denied\n<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n");
    }

    $index = $dir . '/index.php';
    if (!is_file($index)) {
        @file_put_contents($index, "<?php\nhttp_response_code(403);\nexit;\n", LOCK_EX);
    }

    $tmp = $file . '.' . getmypid() . '.tmp';
    $json = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if ($json === false) { return false; }
    $ok = @file_put_contents($tmp, $json, LOCK_EX);
    if ($ok === false) { @unlink($tmp); return false; }
    if (!@rename($tmp, $file)) { @unlink($tmp); return false; }
    return true;
}

function landing_json(array $payload, int $status = 200): void {
    http_response_code($status);
    header('Content-Type: application/json; charset=UTF-8');
    header('Cache-Control: no-store');
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

function with_landing_db(callable $operation) {
    $driver = new mysqli_driver();
    $reportMode = $driver->report_mode;
    $conn = null;
    try {
        // Saat koneksi gagal, mysqli melempar pengecualian sebelum koneksi.php mencapai die().
        mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
        @require __DIR__ . '/koneksi.php';
        if (!($conn instanceof mysqli)) {
            if (($koneksi ?? null) instanceof mysqli) { $conn = $koneksi; }
            elseif (($mysqli ?? null) instanceof mysqli) { $conn = $mysqli; }
        }
        if (!($conn instanceof mysqli)) {
            throw new RuntimeException('Koneksi mysqli tidak tersedia.');
        }
        return $operation($conn);
    } finally {
        mysqli_report($reportMode);
    }
}

function lookup_attendance($conn, string $nis, string $today, string $tomorrow): array {
    if (!tbl_exists($conn, 'absensi')) {
        throw new RuntimeException('Tabel presensi tidak tersedia.');
    }
    $attendance = tbl_cols($conn, 'absensi');
    $attendanceUser = pick_col($attendance, ['user_id', 'id_user', 'siswa_id', 'id_siswa']);
    $date = pick_col($attendance, ['tanggal', 'tanggal_absen', 'tanggal_presensi', 'attendance_date']);
    $time = pick_col($attendance, ['waktu', 'jam', 'waktu_absen', 'jam_absen', 'attendance_time']);
    $type = pick_col($attendance, ['tipe', 'jenis', 'tipe_absen', 'jenis_absen', 'type']);
    $status = pick_col($attendance, ['status', 'status_absen', 'status_presensi', 'keterangan']);
    if (!$attendanceUser || !$date || !$time || !$type || !$status) {
        throw new RuntimeException('Kolom presensi tidak lengkap.');
    }

    $usesStudentId = in_array(strtolower($attendanceUser), ['siswa_id', 'id_siswa'], true);
    $studentTable = $usesStudentId ? 'siswa' : 'users';
    $accountFilter = '';
    $studentId = $studentNis = null;
    if (tbl_exists($conn, $studentTable)) {
        $students = tbl_cols($conn, $studentTable);
        $studentId = pick_col($students, $usesStudentId ? ['id', 'siswa_id', 'id_siswa'] : ['id', 'user_id']);
        $studentNis = pick_col($students, ['nis', 'nomor_induk_siswa', 'username']);
        $role = pick_col($students, ['role', 'level', 'hak_akses', 'jabatan']);
        if ($role) {
            $accountFilter = " AND s.{$role} = 'siswa'";
        } elseif (!$usesStudentId && strtolower((string)$studentNis) === 'username') {
            $studentNis = null;
        }
    }
    if (!$studentId || !$studentNis) {
        throw new RuntimeException('Kolom NIS tidak tersedia.');
    }

    // Nama tabel tetap. Identifier kolom berasal dari daftar kandidat pick_col().
    $sql = "SELECT a.{$type}, a.{$time}, a.{$status}
              FROM {$studentTable} AS s
              JOIN absensi AS a ON a.{$attendanceUser} = s.{$studentId}
             WHERE s.{$studentNis} = ?{$accountFilter}
               AND a.{$date} >= ? AND a.{$date} < ?
               AND a.{$type} IN ('Masuk', 'Pulang')
             ORDER BY a.{$time} ASC";
    $stmt = mysqli_prepare($conn, $sql);
    $result = ['masuk' => null, 'pulang' => null];
    try {
        mysqli_stmt_bind_param($stmt, 'sss', $nis, $today, $tomorrow);
        mysqli_stmt_execute($stmt);
        mysqli_stmt_bind_result($stmt, $typeValue, $timeValue, $statusValue);
        while (mysqli_stmt_fetch($stmt)) {
            $jam = norm_time($timeValue);
            if ($jam === null) { continue; }
            if (strtolower(trim((string)$typeValue)) === 'pulang') {
                $result['pulang'] = $jam;
            } elseif ($result['masuk'] === null) {
                $label = strtolower(trim((string)$statusValue));
                $result['masuk'] = [
                    'status' => $label === 'terlambat' ? 'terlambat' : (in_array($label, ['hadir', 'tepat waktu', 'tepat_waktu'], true) ? 'tepat_waktu' : 'tercatat'),
                    'jam' => $jam,
                ];
            }
        }
    } finally {
        mysqli_stmt_close($stmt);
    }
    return $result;
}

function handle_attendance_api(): void {
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
        header('Allow: POST');
        landing_json(['error' => 'Gunakan formulir cek presensi.'], 405);
    }
    if (session_status() !== PHP_SESSION_ACTIVE && !@session_start(['use_strict_mode' => 1])) {
        landing_json(['error' => 'Sesi cek belum tersedia. Coba lagi.'], 503);
    }
    $now = time();
    $recent = array_values(array_filter($_SESSION['landing_lookup_times'] ?? [], static function ($at) use ($now) {
        return is_int($at) && $at > $now - 60 && $at <= $now;
    }));
    if (count($recent) >= 10) {
        session_write_close();
        header('Retry-After: ' . max(1, 60 - ($now - min($recent))));
        landing_json(['error' => 'Batas 10 kali cek tercapai. Tunggu sebentar, lalu coba lagi.'], 429);
    }
    $recent[] = $now;
    $_SESSION['landing_lookup_times'] = $recent;
    session_write_close();

    $nis = $_POST['nis'] ?? null;
    if (!is_string($nis) || !preg_match('/^[0-9]{5}\z/', $nis)) {
        landing_json(['error' => 'Isi NIS dengan tepat lima angka.'], 422);
    }
    $date = new DateTimeImmutable('today');
    try {
        $result = with_landing_db(static function ($conn) use ($nis, $date) {
            return lookup_attendance($conn, $nis, $date->format('Y-m-d'), $date->modify('+1 day')->format('Y-m-d'));
        });
        landing_json($result);
    } catch (Throwable $error) {
        error_log('E-Presensi landing: cek presensi gagal (' . get_class($error) . ').');
        landing_json(['error' => 'Data presensi belum bisa diakses. Coba lagi sebentar.'], 503);
    }
}

/** Membaca pengaturan dan ringkasan dari skema db_absensi. */
function build_data($conn, $DEFAULTS, &$debug, int $asOf) {
    $data = $DEFAULTS;
    $debug = [];
    @mysqli_set_charset($conn, 'utf8mb4');
    $data['db_connected'] = true;

    // Kolom ini disesuaikan dengan database yang dikirim:
    // pengaturan.jam_buka, jam_terlambat, jam_pulang, dan jarak_max.
    $map = [
        'nama_sekolah' => ['nama_sekolah', 'school_name', 'nama_instansi'],
        'slogan'       => ['slogan', 'deskripsi', 'tagline', 'description', 'motto'],
        'jam_masuk'    => ['jam_buka', 'jam_masuk', 'jam_masuk_mulai', 'jam_mulai', 'masuk'],
        'batas_tepat'  => ['jam_terlambat', 'batas_tepat_waktu', 'batas_masuk', 'jam_batas', 'batas_tepat'],
        'jam_pulang'   => ['jam_pulang', 'pulang', 'jam_selesai'],
        'alamat'       => ['alamat_sekolah', 'alamat', 'address'],
        'radius'       => ['jarak_max', 'radius_meter', 'radius_absen', 'radius', 'jarak_maksimal', 'max_radius', 'jarak'],
        'logo'         => ['logo_sekolah', 'logo'],
    ];

    $settingsTables = ['pengaturan', 'pengaturan_sekolah', 'settings', 'setting', 'sekolah', 'konfigurasi', 'config'];
    foreach ($settingsTables as $t) {
        if (!tbl_exists($conn, $t)) { continue; }
        $cols = tbl_cols($conn, $t);
        if (!$cols) { continue; }

        $kcol = pick_col($cols, ['nama_setting', 'setting_name', 'nama_pengaturan', 'kunci', 'key_name', 'key', 'name']);
        $vcol = pick_col($cols, ['nilai', 'value', 'setting_value', 'isi', 'val']);
        $directCols = [];
        foreach ($map as $candidates) { $directCols = array_merge($directCols, $candidates); }
        $isKV = $kcol && $vcol && !pick_col($cols, $directCols);

        if ($isKV) {
            $kv = [];
            $r = @mysqli_query($conn, "SELECT `{$kcol}` AS k, `{$vcol}` AS v FROM `{$t}` LIMIT 200");
            if ($r) {
                while ($row = mysqli_fetch_assoc($r)) {
                    $kv[strtolower(trim((string)$row['k']))] = $row['v'];
                }
            }
            foreach ($map as $field => $candidates) {
                if (isset($data['_found_' . $field])) { continue; }
                foreach ($candidates as $candidate) {
                    $key = strtolower($candidate);
                    if (isset($kv[$key]) && trim((string)$kv[$key]) !== '') {
                        $data[$field] = $kv[$key];
                        $data['_found_' . $field] = true;
                        $debug[] = $field . ' <- ' . $t . '.' . $candidate . ' (key-value)';
                        break;
                    }
                }
            }
        } else {
            $order = isset($cols['id']) ? ' ORDER BY `id` ASC' : '';
            $r = @mysqli_query($conn, "SELECT * FROM `{$t}`{$order} LIMIT 1");
            $row = $r ? mysqli_fetch_assoc($r) : null;
            if (!$row) { continue; }

            foreach ($map as $field => $candidates) {
                if (isset($data['_found_' . $field])) { continue; }
                $column = pick_col($cols, $candidates);
                if ($column && isset($row[$column]) && trim((string)$row[$column]) !== '') {
                    $data[$field] = $row[$column];
                    $data['_found_' . $field] = true;
                    $debug[] = $field . ' <- ' . $t . '.' . $column;
                }
            }
        }
    }

    foreach ($map as $field => $_) {
        unset($data['_found_' . $field]);
    }

    foreach (['jam_masuk', 'batas_tepat', 'jam_pulang'] as $field) {
        $time = norm_time($data[$field] ?? '');
        if ($time !== null) { $data[$field] = $time; }
        else { $data[$field] = $DEFAULTS[$field]; }
    }
    if (is_numeric($data['radius'] ?? null) && (int)$data['radius'] > 0) {
        $data['radius'] = (int)$data['radius'];
    } else {
        $data['radius'] = (int)$DEFAULTS['radius'];
    }

    // Hitung siswa dari users.role='siswa' (kolom yang benar pada dump).
    if (tbl_exists($conn, 'users')) {
        $userCols = tbl_cols($conn, 'users');
        $roleCol = pick_col($userCols, ['role', 'level', 'hak_akses', 'jabatan']);
        $statusCol = pick_col($userCols, ['status', 'aktif', 'is_active', 'status_aktif']);

        if ($roleCol) {
            $where = "`{$roleCol}` = 'siswa'";
            if ($statusCol) {
                $where .= " AND LOWER(CAST(`{$statusCol}` AS CHAR)) NOT IN ('nonaktif','tidak aktif','0','inactive','keluar','lulus')";
            }
            $r = @mysqli_query($conn, "SELECT COUNT(*) AS n FROM `users` WHERE {$where}");
            if ($r && ($row = mysqli_fetch_assoc($r))) {
                $data['total_siswa'] = (int)$row['n'];
                $debug[] = "total_siswa <- users.role = siswa";
            }
        } elseif (tbl_exists($conn, 'siswa')) {
            $r = @mysqli_query($conn, "SELECT COUNT(*) AS n FROM `siswa`");
            if ($r && ($row = mysqli_fetch_assoc($r))) { $data['total_siswa'] = (int)$row['n']; }
        }
    }

    $today = date('Y-m-d', $asOf);
    $tomorrow = date('Y-m-d', strtotime('tomorrow', $asOf));
    $data['_tanggal'] = $today;
    $data['_stats_available'] = false;
    if (tbl_exists($conn, 'absensi')) {
        $attendance = tbl_cols($conn, 'absensi');
        $user = pick_col($attendance, ['user_id', 'id_user', 'siswa_id', 'id_siswa']);
        $date = pick_col($attendance, ['tanggal', 'tanggal_absen', 'tanggal_presensi', 'attendance_date']);
        $type = pick_col($attendance, ['tipe', 'jenis', 'tipe_absen', 'jenis_absen', 'type']);
        $status = pick_col($attendance, ['status', 'status_absen', 'status_presensi', 'keterangan']);

        if ($user && $date && $type && $status) {
            $joinUsers = '';
            $studentFilter = '';
            if (in_array(strtolower($user), ['user_id', 'id_user'], true) && tbl_exists($conn, 'users')) {
                $users = tbl_cols($conn, 'users');
                $userId = pick_col($users, ['id', 'user_id']);
                $role = pick_col($users, ['role', 'level', 'hak_akses', 'jabatan']);
                if ($userId && $role) {
                    $joinUsers = " INNER JOIN users AS u ON u.{$userId} = a.{$user}";
                    $studentFilter = " AND u.{$role} = 'siswa'";
                }
            }
            $sql = "SELECT
                        COUNT(DISTINCT CASE WHEN a.{$type} = 'Masuk' THEN a.{$user} END),
                        COUNT(DISTINCT CASE WHEN a.{$type} = 'Masuk' AND a.{$status} = 'terlambat' THEN a.{$user} END),
                        COUNT(DISTINCT CASE WHEN a.{$type} = 'Pulang' THEN a.{$user} END)
                    FROM absensi AS a{$joinUsers}
                    WHERE a.{$date} >= ? AND a.{$date} < ?{$studentFilter}";
            $stmt = mysqli_prepare($conn, $sql);
            try {
                mysqli_stmt_bind_param($stmt, 'ss', $today, $tomorrow);
                mysqli_stmt_execute($stmt);
                mysqli_stmt_bind_result($stmt, $hadir, $terlambat, $pulang);
                if (mysqli_stmt_fetch($stmt)) {
                    $data['total_hadir_hari_ini'] = (int)$hadir;
                    $data['total_terlambat_hari_ini'] = (int)$terlambat;
                    $data['total_pulang_hari_ini'] = (int)$pulang;
                    $data['_stats_available'] = true;
                }
            } finally {
                mysqli_stmt_close($stmt);
            }
        }
    }

    // Pengumuman bersifat opsional; dump db_absensi yang dikirim belum memiliki tabel ini.
    foreach (['pengumuman', 'announcements', 'informasi'] as $t) {
        if (!tbl_exists($conn, $t)) { continue; }
        $cols = tbl_cols($conn, $t);
        $titleCol = pick_col($cols, ['judul', 'title', 'subjek']);
        $contentCol = pick_col($cols, ['isi', 'konten', 'pesan', 'deskripsi', 'content', 'keterangan']);
        $statusCol = pick_col($cols, ['status', 'aktif', 'is_active', 'tampil']);
        $dateCol = pick_col($cols, ['tanggal', 'created_at', 'tgl', 'waktu', 'id']);
        if (!$titleCol && !$contentCol) { continue; }

        $select = [];
        if ($titleCol) { $select[] = "`{$titleCol}` AS judul"; }
        if ($contentCol) { $select[] = "`{$contentCol}` AS isi"; }
        $sql = 'SELECT ' . implode(', ', $select) . " FROM `{$t}`";
        if ($statusCol) {
            $sql .= " WHERE LOWER(CAST(`{$statusCol}` AS CHAR)) IN ('1','aktif','active','publish','published','tampil','ya')";
        }
        if ($dateCol) { $sql .= " ORDER BY `{$dateCol}` DESC"; }
        $sql .= ' LIMIT 1';

        $r = @mysqli_query($conn, $sql);
        if ($r && ($row = mysqli_fetch_assoc($r))) {
            $title = trim(strip_tags((string)($row['judul'] ?? '')));
            $content = trim(strip_tags((string)($row['isi'] ?? '')));
            $length = function_exists('mb_strlen') ? mb_strlen($content) : strlen($content);
            if ($length > 220) {
                $content = (function_exists('mb_substr') ? mb_substr($content, 0, 217) : substr($content, 0, 217)) . '...';
            }
            if ($title !== '' || $content !== '') {
                $data['pengumuman'] = ['judul' => $title, 'isi' => $content];
                $debug[] = 'pengumuman <- ' . $t;
            }
        }
        break;
    }

    $data['_dibuat'] = $asOf;
    return $data;
}

/* ============================================================
   3. AMBIL DATA
   ============================================================ */
$api = $_GET['api'] ?? null;
$isKiosk = ($_GET['mode'] ?? null) === 'kiosk';
if ($api === 'attendance') { handle_attendance_api(); }
if ($api !== null && $api !== 'stats') {
    landing_json(['error' => 'Endpoint tidak tersedia.'], 404);
}
if ($api === 'stats' && !in_array($_SERVER['REQUEST_METHOD'] ?? 'GET', ['GET', 'HEAD'], true)) {
    header('Allow: GET, HEAD');
    landing_json(['error' => 'Gunakan GET untuk membaca ringkasan.'], 405);
}

$accessUrl = LOGIN_URL;
$accessLabel = null;
$isAdminRefresh = false;
if ($api === null && (!$isKiosk || isset($_GET['refresh'])) &&
    (isset($_COOKIE[session_name()]) || session_status() === PHP_SESSION_ACTIVE)) {
    if (session_status() === PHP_SESSION_ACTIVE || @session_start(['use_strict_mode' => 1])) {
        $hasAccount = !empty($_SESSION['user_id']);
        $role = is_string($_SESSION['role'] ?? null) ? $_SESSION['role'] : '';
        $name = is_string($_SESSION['nama'] ?? null) ? trim($_SESSION['nama']) : '';
        $isAdminRefresh = $hasAccount && $role === 'admin' && isset($_GET['refresh']);
        session_write_close();

        if ($hasAccount) {
            $destinations = [
                'admin' => ['admin_dashboard.php', 'Admin'],
                'guru' => ['guru_dashboard.php', 'Guru'],
                'guru_mapel' => ['guru_mapel_dashboard.php', 'Guru Mapel'],
                'manajemen' => ['manajemen_dashboard.php', 'Manajemen'],
            ];
            [$accessUrl, $roleLabel] = $destinations[$role] ?? ['absen.php', 'Siswa'];
            $accessLabel = 'Buka Dashboard (' . ($name !== '' ? $name : $roleLabel) . ')';
        }
    }
}

function landing_cache_usable(?array $entry, int $age): bool {
    return $entry !== null && $age < CACHE_TTL && !empty($entry['_dibuat']) &&
        ($entry['_tanggal'] ?? date('Y-m-d', (int)$entry['_dibuat'])) === date('Y-m-d');
}

$data     = null;
$debug    = [];
$stale    = cache_read($cacheFile);
$cacheAge = is_file($cacheFile) ? (time() - (int)@filemtime($cacheFile)) : PHP_INT_MAX;

if (!$isAdminRefresh && landing_cache_usable($stale, $cacheAge)) { $data = $stale; }

if ($data === null) {
    if (!is_dir($cacheDir)) { @mkdir($cacheDir, 0750, true); }
    $lock   = @fopen($lockFile, 'c');
    $locked = false;
    if ($lock) {
        $locked = $isAdminRefresh ? @flock($lock, LOCK_EX) : @flock($lock, LOCK_EX | LOCK_NB);
    }
    if ($locked) {
        clearstatcache(true, $cacheFile);
        $fresh = cache_read($cacheFile);
        $freshAge = is_file($cacheFile) ? (time() - (int)@filemtime($cacheFile)) : PHP_INT_MAX;
        try {
            if (!$isAdminRefresh && landing_cache_usable($fresh, $freshAge)) {
                $data = $fresh;
            } else {
                $data = with_landing_db(static function ($conn) use ($DEFAULTS, &$debug) {
                    return build_data($conn, $DEFAULTS, $debug, time());
                });
                write_cache($cacheDir, $cacheFile, $data);
            }
        } catch (Throwable $e) {
            error_log('E-Presensi landing: gagal memperbarui cache (' . get_class($e) . ').');
            $debug = ['Pembaruan gagal: ' . get_class($e)];
            $data = $fresh ?? $stale ?? $DEFAULTS;
            $data['db_connected'] = false;
        } finally {
            @flock($lock, LOCK_UN);
        }
    }
    if ($lock) { @fclose($lock); }
    if ($data === null) { $data = $stale; }
    if ($data === null) { $data = $DEFAULTS; }
}

$data = array_merge($DEFAULTS, $data);
$serverNow = time();
if (($data['_tanggal'] ?? date('Y-m-d', (int)($data['_dibuat'] ?? 0))) !== date('Y-m-d', $serverNow)) {
    foreach (['total_hadir_hari_ini', 'total_terlambat_hari_ini', 'total_pulang_hari_ini'] as $field) {
        $data[$field] = $DEFAULTS[$field];
    }
    $data['db_connected'] = false;
}
foreach (['jam_masuk', 'batas_tepat', 'jam_pulang'] as $field) {
    $data[$field] = norm_time($data[$field]) ?? $DEFAULTS[$field];
}

$freshDate = date('Y-m-d', $serverNow);
$hasStats = is_array($data) && !empty($data['_dibuat']) &&
    ($data['_tanggal'] ?? date('Y-m-d', (int)$data['_dibuat'])) === $freshDate &&
    ($data['_stats_available'] ?? true);
$totalSiswaNum = max(0, (int)$data['total_siswa']);
$hadirCount = max(0, (int)$data['total_hadir_hari_ini']);
$telatCount = max(0, (int)$data['total_terlambat_hari_ini']);
$pulangCount = max(0, (int)$data['total_pulang_hari_ini']);
$persenHadir = $totalSiswaNum > 0 ? round(min(100, 100 * $hadirCount / $totalSiswaNum), 1) : 0;
$tanggalHariIni = date('d/m/Y', $serverNow);
$statsLabel = !$hasStats || empty($data['db_connected']) ? 'Data terbatas' : $tanggalHariIni;
$peng = is_array($data['pengumuman'] ?? null) ? $data['pengumuman'] : null;
$adaPeng = $peng && (($peng['judul'] ?? '') !== '' || ($peng['isi'] ?? '') !== '');

if ($api === 'stats') {
    landing_json([
        'tanggal' => $freshDate,
        'label' => $statsLabel,
        'tersedia' => (bool)$hasStats,
        'total_siswa' => $totalSiswaNum,
        'hadir' => $hadirCount,
        'terlambat' => $telatCount,
        'pulang' => $pulangCount,
        'persen_hadir' => $persenHadir,
        'pengumuman' => $adaPeng ? ['judul' => (string)($peng['judul'] ?? ''), 'isi' => (string)($peng['isi'] ?? '')] : null,
    ]);
}

$weekend = (int)date('N', $serverNow) >= 6;
$nowWib = date('H:i', $serverNow);
if ($weekend) {
    $sessionText = 'Libur akhir pekan';
} elseif ($nowWib < $data['jam_masuk']) {
    $sessionText = 'Presensi masuk dibuka pukul ' . $data['jam_masuk'];
} elseif ($nowWib <= $data['batas_tepat']) {
    $sessionText = 'Presensi masuk dibuka';
} elseif ($nowWib < $data['jam_pulang']) {
    $sessionText = 'Lewat batas tepat waktu (' . $data['batas_tepat'] . ')';
} else {
    $sessionText = 'Presensi pulang dibuka';
}

$logoUrl = '';
$logoCands = array_filter([
    $data['logo'], 'logo.png', 'logo.jpg', 'logo.webp',
    'assets/logo.png', 'assets/img/logo.png', 'img/logo.png',
    'images/logo.png', 'uploads/logo.png',
]);
foreach ($logoCands as $lc) {
    $lc = ltrim(str_replace(['..', '\\'], '', (string)$lc), '/');
    if ($lc !== '' && is_file(__DIR__ . '/' . $lc)) { $logoUrl = $lc; break; }
}

$nama     = $data['nama_sekolah'];
$totalFmt = number_format($totalSiswaNum, 0, ',', '.');
$hadirFmt = number_format($hadirCount, 0, ',', '.');
$telatFmt = number_format($telatCount, 0, ',', '.');
$pulangFmt = number_format($pulangCount, 0, ',', '.');
$radiusFmt = number_format((int)$data['radius'], 0, ',', '.');
$persenHadirFmt = number_format($persenHadir, 1, ',', '.');
?>
<!DOCTYPE html>
<html lang="id">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<meta name="theme-color" content="#0B0C10">
<link rel="manifest" href="epresensi-pwa/manifest.webmanifest">
<link rel="apple-touch-icon" href="epresensi-pwa/icon-192.png">
<meta name="description" content="Jadwal, ringkasan kehadiran, dan panduan presensi <?= h($nama) ?>.">
<title>E-Presensi | <?= h($nama) ?></title>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=optional" rel="stylesheet">
<style>
:root{color-scheme:dark;--dark:#0b0c10;--paper:#f8f9fa;--ink:#f5f4fb;--soft:#b5b4c4;--violet:#ab9dff;--primary:#5b46f6;--primary-2:#4338ca;--line:rgba(255,255,255,.12);--lime:#c4f6ae;--font:"Plus Jakarta Sans",system-ui,-apple-system,"Segoe UI",sans-serif}
*,*::before,*::after{box-sizing:border-box}
html{scroll-behavior:smooth;scroll-padding-top:96px;scrollbar-gutter:stable}
body{margin:0;background:var(--dark);color:var(--ink);font:400 1rem/1.65 var(--font);-webkit-text-size-adjust:100%}
h1,h2,h3,p,figure,dl,dd{margin:0}
h1,h2,h3{line-height:1.08;letter-spacing:-.04em;text-wrap:balance}
h1{font-size:clamp(36px,6vw,68px);font-weight:800}
h2{font-size:clamp(32px,5vw,56px)}
h3{font-size:clamp(19px,2.2vw,26px)}
a{color:inherit;text-decoration:none}
button,input{font:inherit}
button{cursor:pointer}
svg,img{display:block;max-width:100%}
:focus-visible{outline:3px solid var(--violet);outline-offset:4px}
[hidden]{display:none!important}
.wrap{width:min(100% - 36px,1160px);margin-inline:auto}
.eyebrow{font-size:.72rem;font-weight:800;letter-spacing:.14em;text-transform:uppercase;color:var(--violet)}
.num,time,output{font-variant-numeric:tabular-nums}
.skip{position:fixed;top:9px;left:9px;z-index:10;padding:8px 12px;background:white;color:#10111a;transform:translateY(-150%)}
.skip:focus{transform:none}
.button{display:inline-flex;align-items:center;justify-content:center;gap:.55rem;min-height:48px;padding:9px 19px;border:1px solid transparent;border-radius:100px;background:#f2efff;color:#161228;font-weight:800;font-size:.9rem;text-align:center;line-height:1.25;transition:transform .2s}
.button:hover{background:#dcd2ff;transform:translateY(-2px)}
.button.secondary{background:transparent;border-color:var(--line);color:inherit}
.button.secondary:hover{border-color:var(--violet);background:rgba(118,96,230,.12)}
.button.small{min-height:44px;padding:7px 14px;font-size:.8rem}
.button[aria-disabled="true"]{cursor:wait;opacity:.7}
.button svg,.icon{width:20px;height:20px;flex:none}
.site-header{position:sticky;top:max(9px,env(safe-area-inset-top));z-index:5;padding-top:0;margin-top:12px}
.nav{display:flex;align-items:center;justify-content:space-between;gap:10px;min-height:60px;padding:7px 8px 7px 11px;border:1px solid var(--line);border-radius:32px;background:rgba(17,17,24,.91);backdrop-filter:blur(16px);box-shadow:0 10px 35px #0006}
.brand{display:inline-flex;align-items:center;gap:10px;min-width:0;min-height:44px;font-size:.9rem;font-weight:800;white-space:nowrap}
.brand-icon{width:35px;height:35px;display:grid;place-items:center;flex:none;overflow:hidden;border-radius:12px;background:#262142;color:#c9bcff}
.brand img{width:100%;height:100%;object-fit:cover}
.brand>span:last-child{min-width:0;overflow:hidden;text-overflow:ellipsis}.brand small{overflow:hidden;text-overflow:ellipsis;display:none;color:var(--soft);font-size:.68rem;font-weight:600}
.nav-items{display:none;align-items:center;gap:24px;color:var(--soft);font-size:.84rem;font-weight:700}
.nav-items a:hover,.foot-links a:hover{color:var(--violet)}
.nav-actions{display:flex;align-items:center;gap:5px}
.mobile-menu{position:relative}
.mobile-menu summary{list-style:none;display:grid;place-items:center;width:44px;height:44px;border:1px solid var(--line);border-radius:50%;cursor:pointer}
.mobile-menu summary::-webkit-details-marker,.faq summary::-webkit-details-marker{display:none}
.mobile-menu nav{position:absolute;top:52px;right:0;width:180px;padding:8px;background:#191925;border:1px solid var(--line);border-radius:17px;box-shadow:0 16px 40px #0006}
.mobile-menu a{display:block;padding:9px 12px;border-radius:10px;font-weight:700;font-size:.875rem}
.mobile-menu a:hover{background:#29243e}
.section{padding-block:clamp(64px,9vw,116px)}
.hero{position:relative;isolation:isolate;padding:clamp(43px,8vw,112px) 0 36px;background:radial-gradient(ellipse at 78% 35%,#252044 0,transparent 58%);overflow:clip}
.hero-grid{display:grid;align-items:center;gap:30px}
.hero-copy{min-width:0}
.hero-copy .eyebrow{margin-bottom:14px}
.hero-copy h1 span{color:#c4b7ff}
.lead{max-width:47ch;margin-top:16px;color:var(--soft);font-size:clamp(.97rem,1.5vw,1.1rem)}
.actions{display:flex;flex-wrap:wrap;gap:9px;margin-top:24px}
.live-strip{display:flex;align-items:center;gap:5px 15px;margin-top:24px;color:var(--soft);font-size:.82rem}
.live-strip time{color:var(--ink);font-weight:800;flex:0 0 93px;white-space:nowrap}
.sync{display:inline-flex;align-items:center;gap:7px;min-width:0;flex:1}
.sync::before{content:"";width:7px;height:7px;border-radius:50%;background:currentColor}
.sync[data-state="online"]{color:var(--lime)}
.sync[data-state="offline"]{color:#ffbcaa}
.session{min-height:1.7em;margin-top:8px;font-size:.88rem;font-weight:700;color:#e3dcff}
.session[data-weekend="true"]{color:#f3da9e}
.notice{display:flex;flex-wrap:wrap;gap:4px 12px;padding:12px 16px;margin-bottom:24px;border:1px solid var(--line);border-radius:14px;background:#1b1929;color:#e3dcff;font-size:.85rem}
.telemetry{position:relative;display:grid;justify-items:center;min-width:0;border:1px solid var(--line);border-radius:24px;background:radial-gradient(ellipse at 50% 46%,rgba(104,79,205,.18),transparent 65%),linear-gradient(155deg,#1a1929,#111119 72%);box-shadow:0 30px 74px #0007,inset 0 1px 0 #ffffff0c;overflow:hidden}
.telemetry-head,.telemetry-specs{width:100%;display:flex;justify-content:space-between;align-items:center;gap:9px 16px;padding:15px 17px}
.telemetry-head{border-bottom:1px solid var(--line);font-size:.76rem;color:var(--soft)}
.telemetry-head strong{color:var(--ink);font-weight:750}
.telemetry-specs{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));border-top:1px solid var(--line)}
.telemetry-specs>div:nth-child(2){text-align:center}.telemetry-specs>div:last-child{text-align:end}
.telemetry-specs dt{font-size:.72rem;color:var(--soft)}
.telemetry-specs dd{font-weight:800;font-size:1.06rem;color:var(--ink)}
.radar-motion{width:min(100%,435px);display:grid;place-items:center;aspect-ratio:400/350;transform:translate3d(0,var(--radar-y,0),0) scale(var(--radar-scale,1));isolation:isolate;touch-action:pan-y}
.radar-motion>*{grid-area:1/1}
.radar-motion svg{width:100%;height:auto;aspect-ratio:400/350;overflow:visible}
.radar-student{transform:translate(138px,-75px);transition:transform .46s cubic-bezier(.22,.8,.32,1);fill:#f5a9b8}
.telemetry.is-inside .radar-student{transform:translate(64px,-32px);fill:var(--lime)}
.radar-readout{text-align:center;margin-top:1%;pointer-events:none}
.radar-readout strong{display:block;font-size:clamp(28px,6.5vw,58px);letter-spacing:-.07em;line-height:1.06}
.radar-readout span{color:#d4ccf6;font-size:.72rem}
.gps-demo{display:flex;align-items:center;justify-content:space-between;gap:9px;flex-wrap:wrap;width:100%;padding:0 17px 13px;font-size:.77rem;color:var(--soft)}
.metrics{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));margin-top:30px;border-block:1px solid var(--line)}
.metrics div{padding:13px 0}
.metrics dt{color:var(--soft);font-size:.78rem}
.metrics dd{font-size:clamp(23px,4vw,36px);font-weight:800;letter-spacing:-.055em;line-height:1.24}
.metrics div:nth-child(even){padding-inline-start:15px;border-inline-start:1px solid var(--line)}
.metrics div:nth-child(-n+2){border-bottom:1px solid var(--line)}
.section-head{margin-bottom:28px}
.section-head h2{margin-top:9px}
.section-head p:last-child:not(.eyebrow){margin-top:10px;max-width:53ch;color:var(--soft)}
#fitur{padding-top:clamp(48px,7vw,86px)}
.bento{display:grid;gap:12px}
.spec{position:relative;isolation:isolate;overflow:hidden;display:flex;flex-direction:column;align-items:flex-start;justify-content:space-between;gap:24px;padding:clamp(18px,3vw,29px);min-height:184px;border:1px solid rgba(255,255,255,.08);border-radius:20px;background:linear-gradient(140deg,var(--spec-bg,#191824),#111117 75%);box-shadow:inset 0 1px 0 #ffffff06}
.spec-icon{display:grid;place-items:center;width:45px;height:45px;border:1px solid var(--line);border-radius:13px;color:#d4c9ff;background:#ffffff09}
.spec p{margin-top:7px;color:var(--soft);font-size:.9rem;max-width:44ch}
.spec strong{color:#e8e0ff}
.schedule{padding-top:0}
.schedule-card{display:grid;gap:25px;padding:clamp(16px,4vw,44px);border:1px solid var(--line);border-radius:24px;background:radial-gradient(ellipse at right top,#30264c,transparent 60%),#16151e}
.schedule-card .section-head{margin:0}
.schedule-control label{display:block;font-weight:800;font-size:.85rem}
.schedule-control input{display:block;width:100%;min-height:44px;margin:8px 0;accent-color:#c6b5ff;cursor:pointer}
.milestones{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:6px}
.milestones button{display:grid;align-content:center;gap:2px;min-height:58px;padding:5px;border:1px solid var(--line);border-radius:10px;color:var(--ink);background:transparent;text-align:center;line-height:1.18;font-size:.7rem;overflow-wrap:anywhere}
.milestones button strong{font-size:clamp(.9rem,2vw,1.06rem)}
.milestones button:enabled:hover,.milestones button[aria-pressed="true"]{background:#342d50;border-color:#ad9cf5}
.milestones button:disabled{cursor:default}
.schedule-result{display:grid;align-content:center;min-height:152px;padding:16px 18px;border:1px solid var(--line);border-radius:16px;background:#111016}
.schedule-result time{font-size:.82rem;color:#d1c3ff;font-weight:800}
.schedule-result h3{margin-top:4px}
.schedule-result p{margin-top:7px;color:var(--soft);font-size:.86rem}
.schedule-result[data-stage="late"] h3{color:#f5cf91}
.schedule-result[data-stage="on-time"] h3{color:var(--lime)}
.paper{color-scheme:light;--ink:#151520;--soft:#505263;--line:#d9dce6;--violet:#4735ba;color:var(--ink);background:var(--paper)}
.paper .button:not(.secondary){color:#fff;background:var(--primary-2)}
.paper .button:not(.secondary):hover{background:#312795}
.day-section{padding-bottom:0}
.snap-controls{display:flex;gap:8px}
.day-top{display:flex;flex-wrap:wrap;justify-content:space-between;align-items:end;gap:8px;margin-bottom:22px}
.day-top .section-head{margin:0}
.snap-controls button{width:44px;height:44px;padding:0;border:1px solid var(--line);border-radius:50%;background:#fff;color:var(--ink);font-size:1.2rem}
.snap-controls button:disabled{opacity:.45;cursor:default}
.snap-row{display:grid;grid-auto-flow:column;grid-auto-columns:minmax(228px,82%);gap:12px;overflow-x:auto;scroll-snap-type:x mandatory;scroll-padding-inline:2px;padding:2px 2px 12px;margin-inline:-2px;scrollbar-color:#a79bbd #eeedf3}
.day-card{display:flex;flex-direction:column;justify-content:space-between;gap:39px;min-height:225px;padding:19px;border:1px solid var(--line);border-radius:18px;background:linear-gradient(140deg,var(--day-bg,#eee9ff),#fff 76%);scroll-snap-align:start}
.day-card time{font-size:clamp(31px,5vw,45px);font-weight:800;letter-spacing:-.065em;line-height:1}
.day-card p{margin-top:7px;color:var(--soft);font-size:.88rem}
.ready-grid,.help-grid{display:grid;gap:14px}
.panel{padding:clamp(17px,3.6vw,32px);border:1px solid var(--line);border-radius:20px;background:#fff}
.countdown{background:radial-gradient(ellipse at right top,#43346b,transparent 74%),#1a1728;color:#f5f1ff;border-color:transparent}
.countdown .eyebrow{color:#d5c8ff}
.countdown strong{display:block;margin:9px 0 4px;font-size:clamp(39px,7.3vw,72px);line-height:1.1;letter-spacing:-.065em}
.countdown p:last-child{color:#d5cde5;font-size:.85rem}
.ready p,.help-grid .intro{margin:7px 0 13px;color:var(--soft);font-size:.88rem}
.help{padding-top:0}
.faq{margin-top:16px}
.faq details{border-top:1px solid var(--line)}
.faq summary{display:flex;align-items:center;justify-content:space-between;gap:12px;min-height:48px;cursor:pointer;list-style:none;font-weight:800;font-size:.88rem}
.faq summary::after{content:"+";flex:none;color:var(--violet);font-size:1.2rem}
.faq details[open] summary::after{content:"−"}
.faq details p,.faq ol{margin:0;padding:0 0 12px;color:var(--soft);font-size:.88rem}
.faq ol{padding-inline-start:22px}
.footer{padding:clamp(36px,7vw,76px) 0 0}
.footer-grid{display:grid;gap:22px}
.footer-grid h2{font-size:1.12rem;letter-spacing:-.015em}
.footer-grid p,.foot-links{margin-top:7px;color:var(--soft);font-size:.85rem}
.foot-links{display:flex;flex-wrap:wrap;gap:7px 18px}
.legal{margin-top:28px;padding-top:15px;border-top:1px solid var(--line);color:var(--soft);font-size:.75rem}
.watermark{overflow:hidden;height:.82em;margin-top:.18em;color:#2a2540;font-size:clamp(48px,14.1vw,208px);font-weight:800;line-height:.98;letter-spacing:-.086em;white-space:nowrap;text-align:center;user-select:none}
@media(min-width:560px){
  .brand small{display:block}.ready-grid,.help-grid,.bento{grid-template-columns:repeat(2,minmax(0,1fr))}
  .snap-row{grid-auto-columns:minmax(215px,46%)}.metrics{grid-template-columns:repeat(4,minmax(0,1fr))}
  .metrics div:nth-child(-n+2){border-bottom:0}.metrics div+div{padding-inline-start:18px;border-inline-start:1px solid var(--line)}
  .footer-grid{grid-template-columns:1.25fr 1fr}
}
@media(min-width:790px){
  .nav-items{display:flex}.mobile-menu{display:none}.nav .brand{width:185px}.hero-grid{grid-template-columns:1.02fr .98fr;gap:clamp(24px,5vw,68px)}
  .telemetry-head,.telemetry-specs{padding-inline:22px}.gps-demo{padding-inline:22px}
  .schedule-card{grid-template-columns:1fr 1fr}.schedule-card .section-head{grid-column:1/-1}
  .bento{grid-template-columns:repeat(6,minmax(0,1fr))}.spec{grid-column:span 3;min-height:208px}
  .spec:nth-child(1),.spec:nth-child(4){grid-column:span 4}.spec:nth-child(2),.spec:nth-child(3){grid-column:span 2}
  .snap-row{grid-auto-columns:minmax(218px,calc((100% - 36px) / 4))}.footer-grid{grid-template-columns:1.25fr 1fr 1fr}
}
@media(max-width:350px){.wrap{width:calc(100% - 26px)}.nav .button{padding-inline:9px}.brand{gap:6px}.brand-icon{width:30px;height:30px}.actions .button{flex:1 1 100%}}
@media(prefers-reduced-motion:reduce){
  *,*::before,*::after{scroll-behavior:auto!important;transition:none!important;animation:none!important}
  .radar-motion,.button:hover{transform:none}
}

.hero-grid{grid-template-areas:"copy" "radar" "metrics" "features"}
.hero-copy{grid-area:copy}
.telemetry{grid-area:radar;align-self:start}
.metrics{grid-area:metrics;min-width:0;margin-top:0}
.feature-story{grid-area:features;min-width:0;padding-top:clamp(26px,6vw,72px)}
.hero{padding-bottom:clamp(64px,8vw,110px)}
.hero-copy .session{min-height:2.9em}
.hero .telemetry-head{min-height:50px}
.radar-readout{display:grid;place-items:center;width:74%;min-height:5.4rem}
.radar-reading{grid-area:1/1;min-width:0;transition:opacity .25s,transform .25s}
.radar-reading strong{white-space:nowrap}
.radar-reading .radar-unit{color:inherit;font-size:.5em}
.radar-reading[aria-hidden="true"]{opacity:0;transform:translateY(8px)}
.radar-reading[aria-hidden="false"]{opacity:1;transform:none}
.radar-reading.story-reading strong{font-size:clamp(25px,5vw,43px);letter-spacing:-.055em}
.radar-reading.story-reading span{display:block}
.radar-ring-accent{opacity:0;transition:opacity .3s;pointer-events:none}
.telemetry[data-story="gps"] .radar-ring-accent{opacity:1}
.gps-demo{min-height:58px}
.spotlight-card{position:relative;isolation:isolate}
.spotlight{display:none}
.ambient-bridge{height:clamp(106px,17vw,238px);background:linear-gradient(180deg,#0b0c10 0%,#222232 24%,#5b5b70 54%,#c7c8d3 83%,#f8f9fa 100%);pointer-events:none}
.day-section{padding-top:clamp(35px,6vw,74px)}
.diagnostic-list{padding:0;list-style:none;display:grid;gap:8px;margin:14px 0 0}
.diagnostic-list li{border:1px solid var(--line);border-radius:12px;padding:8px 11px;font-size:.82rem}
.diagnostic-list li[data-state="ok"]{background:#eaf7ed;border-color:#a4cbb0;color:#155633}
.diagnostic-list li[data-state="error"]{background:#fdecef;border-color:#ecafbc;color:#891e37}
.diagnostic-result{display:flex;align-items:flex-start;gap:8px}
.diagnostic-result strong{font-weight:800}
.diagnostic-symbol{display:inline-grid;place-items:center;width:1.4rem;height:1.4rem;flex:none;border:1px solid currentColor;border-radius:50%;font-weight:800;line-height:1}
.diagnostic-list details{margin:6px 0 0 1.9rem}
.diagnostic-list summary{cursor:pointer;min-height:36px;line-height:36px;font-weight:800}
.diagnostic-list details p{margin:0 0 5px;color:inherit}
.install-control{margin:4px 0 6px}
.install-status{min-height:1.4rem;color:var(--soft);font-size:.79rem}
@media(hover:hover) and (pointer:fine) and (prefers-reduced-motion:no-preference){
  .spotlight{position:absolute;display:block;inset:-1px;border-radius:inherit;overflow:hidden;pointer-events:none;z-index:-1;opacity:0;transition:opacity .2s}
  .spotlight::before{content:"";position:absolute;top:0;left:0;width:420px;height:420px;background:radial-gradient(circle,#ae96ff36 0%,#ae96ff12 39%,transparent 70%);transform:translate3d(calc(var(--spot-x,0px) - 210px),calc(var(--spot-y,0px) - 210px),0)}
  .spotlight::after{content:"";position:absolute;inset:0;border-radius:inherit;border:1px solid #ab9dff54;box-shadow:inset 0 0 16px #9e82ff16}
  .spotlight-card.has-spotlight>.spotlight{opacity:1}
}
@media(min-width:790px) and (max-width:899px){
  .hero-grid{grid-template-columns:1.02fr .98fr;grid-template-areas:"copy radar" "metrics metrics" "features features"}
}
@media(min-width:900px){
  .hero-grid{grid-template-columns:minmax(0,1fr) minmax(0,.92fr);grid-template-rows:auto auto 1fr;grid-template-areas:"copy radar" "metrics radar" "features radar";column-gap:clamp(30px,6vw,88px);row-gap:28px;align-items:start}
  .telemetry{position:sticky;top:clamp(83px,13vh,124px)}
  .radar-motion{width:min(100%,435px,max(205px,calc((100svh - 287px) * 1.14)))}
  .feature-story{padding-bottom:clamp(80px,24vh,235px)}
  .feature-story .bento{grid-template-columns:minmax(0,1fr)}
  .feature-story .spec{grid-column:auto;min-height:clamp(176px,27vh,245px)}
  .feature-story .spec[data-active]{border-color:#aa96f57a}
}

.kiosk{background:radial-gradient(ellipse at 82% 31%,#272044 0,transparent 60%),var(--dark);min-height:100svh}
.kiosk-shell{display:grid;align-content:center;gap:clamp(16px,3vh,35px);width:min(94%,1600px);min-height:100svh;margin-inline:auto;padding:clamp(16px,4vh,48px) 0}
.kiosk-header{display:flex;justify-content:space-between;align-items:flex-start;flex-wrap:wrap;gap:10px}
.kiosk-header .sync{flex:none}
.kiosk-header h1{font-size:clamp(25px,4vw,54px)}
.kiosk-header .eyebrow{margin-bottom:8px}
.kiosk-board{display:grid;gap:16px}
.kiosk-clock,.kiosk-ring,.kiosk-notice{padding:clamp(16px,3vw,35px);border:1px solid var(--line);border-radius:22px;background:#191826}
.kiosk-clock{display:grid;align-content:center}
.kiosk-clock time{display:block;font-size:clamp(28px,7.2vw,112px);letter-spacing:-.075em;font-weight:800;line-height:1.12;white-space:nowrap}
.kiosk-clock .session{margin-top:12px;min-height:0;font-size:clamp(.9rem,1.6vw,1.4rem)}
.kiosk .metrics{border:1px solid var(--line);border-radius:18px;padding:0 14px}
.kiosk .metrics div{padding-block:12px}
.kiosk .metrics dt{font-size:clamp(.7rem,1.4vw,1.2rem)}
.kiosk .metrics dd{font-size:clamp(24px,4vw,54px)}
.kiosk-ring{display:grid;place-items:center}
.kiosk-chart{width:min(100%,250px,33vh);aspect-ratio:1;display:grid;place-items:center}
.kiosk-chart>*{grid-area:1/1}
.kiosk-chart svg{width:100%;height:auto}
.kiosk-chart figcaption{text-align:center;color:var(--soft);font-size:.86rem}
.kiosk-chart strong{display:block;color:var(--ink);font-size:clamp(20px,3.5vw,48px);line-height:1;letter-spacing:-.06em}
.kiosk-notice{display:grid;gap:5px}
.kiosk-notice h2{font-size:clamp(19px,2.5vw,33px)}
.kiosk-notice p:last-child{color:var(--soft);overflow-wrap:anywhere}
@media(min-width:760px){
  .kiosk-board{grid-template-columns:minmax(0,1.3fr) minmax(0,1fr)}
}
@media(min-width:760px) and (max-height:820px){
  .kiosk-shell{gap:15px;padding-block:18px}
  .kiosk-header h1{font-size:clamp(24px,3.7vw,44px)}
  .kiosk-clock,.kiosk-ring,.kiosk-notice{padding:clamp(14px,2.2vh,22px)}
  .kiosk-clock time{font-size:clamp(28px,6.8vw,84px)}
  .kiosk-chart{width:min(100%,208px,28vh)}
  .kiosk-chart strong{font-size:clamp(19px,4.9vh,40px)}
  .kiosk .metrics div{padding-block:10px}
  .kiosk .metrics dd{font-size:clamp(24px,5.2vh,45px)}
}
.nav-actions .button{max-width:min(52vw,245px);overflow:hidden}
.access-label{min-width:0;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
.lookup-dialog{padding:0;width:min(94vw,480px);max-height:calc(100dvh - 30px);color:var(--ink);border:1px solid #655786;border-radius:22px;background:#1b1829;box-shadow:0 25px 90px #0009}
.lookup-dialog::backdrop{background:#08080cc9}
.lookup-form{display:grid;gap:13px;padding:clamp(16px,4vw,26px)}
.lookup-title{display:flex;gap:12px;justify-content:space-between;align-items:center}
.lookup-title button{flex:none}
.lookup-form p{color:var(--soft);font-size:.88rem}
.lookup-form label{font-size:.85rem;font-weight:800}
.lookup-form input{min-height:48px;width:100%;padding:8px 12px;border:1px solid #8577a6;border-radius:11px;background:#100e19;color:var(--ink);font:inherit;letter-spacing:.07em}
.lookup-result{padding:11px 13px;border:1px solid var(--line);border-radius:12px}
.lookup-result[data-error="true"]{color:#ffc5c1}
.lookup-result li+li{margin-top:3px}
.lookup-result ul{padding-inline-start:19px;margin:0}
</style>
</head>
<body class="<?= $isKiosk ? 'kiosk' : 'landing' ?>" data-server-time="<?= $serverNow * 1000 ?>" data-jam-masuk="<?= h($data['jam_masuk']) ?>" data-batas-tepat="<?= h($data['batas_tepat']) ?>" data-jam-pulang="<?= h($data['jam_pulang']) ?>">
<svg width="0" height="0" style="position:absolute" aria-hidden="true">
  <symbol id="i-scan" viewBox="0 0 24 24"><path d="M8 3H5a2 2 0 0 0-2 2v3m13-5h3a2 2 0 0 1 2 2v3M3 16v3a2 2 0 0 0 2 2h3m8 0h3a2 2 0 0 0 2-2v-3M9 9v1m6-1v1m-6 5c1.6 1.5 4.4 1.5 6 0"/></symbol>
  <symbol id="i-pin" viewBox="0 0 24 24"><path d="M19 10c0 4-7 11-7 11s-7-7-7-11a7 7 0 1 1 14 0Z"/><circle cx="12" cy="10" r="2.5"/></symbol>
  <symbol id="i-camera" viewBox="0 0 24 24"><path d="M4 7h4l2-3h4l2 3h4a2 2 0 0 1 2 2v9a2 2 0 0 1-2 2H4a2 2 0 0 1-2-2V9a2 2 0 0 1 2-2Z"/><circle cx="12" cy="13" r="3"/></symbol>
  <symbol id="i-clock" viewBox="0 0 24 24"><circle cx="12" cy="12" r="9"/><path d="M12 7v5l4 2"/></symbol>
  <symbol id="i-arrow" viewBox="0 0 24 24"><path d="M4 12h15m-6-6 6 6-6 6"/></symbol>
  <symbol id="i-menu" viewBox="0 0 24 24"><path d="M4 8h16M4 16h16"/></symbol>
</svg>
<?php if ($isKiosk): ?>
<main class="kiosk-shell" aria-labelledby="kioskTitle">
  <header class="kiosk-header">
    <div><p class="eyebrow">E-Presensi · Ruang Piket</p><h1 id="kioskTitle"><?= h($nama) ?></h1></div>
    <span id="serverStatus" class="sync" role="status">Jam dari server</span>
  </header>
  <div class="kiosk-board">
    <section class="kiosk-clock" aria-label="Jam server WIB">
      <p class="eyebrow">Waktu Indonesia Barat</p>
      <time id="serverTime" datetime="<?= h(date(DATE_ATOM, $serverNow)) ?>"><?= h(date('H:i:s', $serverNow)) ?> WIB</time>
      <p class="session" id="sesiTxt" data-weekend="<?= $weekend ? 'true' : 'false' ?>"><?= h($sessionText) ?></p>
    </section>
    <section class="kiosk-ring" aria-label="Grafik kehadiran hari ini">
      <figure class="kiosk-chart">
        <svg width="240" height="240" viewBox="0 0 240 240" aria-hidden="true">
          <circle cx="120" cy="120" r="96" fill="#171324" stroke="#38304e" stroke-width="14"/>
          <circle id="attendanceProgress" cx="120" cy="120" r="96" pathLength="100" fill="none" stroke="#b6a2ff" stroke-width="14" stroke-linecap="round" stroke-dasharray="<?= h($persenHadir) ?> 100" visibility="<?= $persenHadir > 0 ? 'visible' : 'hidden' ?>" transform="rotate(-90 120 120)"/>
        </svg>
        <figcaption><strong class="num" id="attendancePercent"><?= $totalSiswaNum > 0 ? h($persenHadirFmt) . '%' : '—' ?></strong>Siswa tercatat masuk</figcaption>
      </figure>
    </section>
  </div>
  <section aria-labelledby="kioskStatsTitle">
    <p class="eyebrow" id="kioskStatsTitle">Statistik kehadiran hari ini <span aria-hidden="true">·</span> <span data-stats-label><?= h($statsLabel) ?></span></p>
    <dl class="metrics" aria-label="Ringkasan kehadiran">
          <div><dt>Siswa terdaftar</dt><dd class="num" data-stats-count="total_siswa"><?= h($totalFmt) ?></dd></div>
          <div><dt>Tercatat masuk</dt><dd class="num" data-stats-count="hadir"><?= h($hadirFmt) ?></dd></div>
          <div><dt>Terlambat</dt><dd class="num" data-stats-count="terlambat"><?= h($telatFmt) ?></dd></div>
          <div><dt>Tercatat pulang</dt><dd class="num" data-stats-count="pulang"><?= h($pulangFmt) ?></dd></div>
        </dl>
  </section>
  <section class="kiosk-notice" aria-labelledby="kioskNoticeTitle">
    <p class="eyebrow">Pengumuman sekolah</p>
    <h2 id="kioskNoticeTitle"><?= h($adaPeng ? (($peng['judul'] ?? '') ?: 'Informasi sekolah') : 'Belum ada pengumuman') ?></h2>
    <p id="kioskNoticeBody" <?= empty($peng['isi']) ? 'hidden' : '' ?>><?= h($peng['isi'] ?? '') ?></p>
  </section>
</main>
<?php else: ?>
<a class="skip" href="#konten">Lewati navigasi</a>
<header class="site-header">
  <div class="wrap nav">
    <a class="brand" href="#konten">
      <span class="brand-icon">
        <?php if ($logoUrl): ?>
          <img src="<?= h($logoUrl) ?>" width="35" height="35" alt="">
        <?php else: ?>
          <svg class="icon" width="20" height="20" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" aria-hidden="true"><use href="#i-scan"/></svg>
        <?php endif; ?>
      </span>
      <span>E-Presensi<small><?= h($nama) ?></small></span>
    </a>
    <nav class="nav-items" aria-label="Navigasi utama">
      <a href="#fitur">Teknologi</a><a href="#jadwal">Jadwal</a><a href="#cara">Panduan</a><a href="#bantuan">Bantuan</a>
    </nav>
    <div class="nav-actions">
      <a class="button small" href="<?= h($accessUrl) ?>"><span class="access-label"><?= h($accessLabel ?? 'Masuk') ?></span></a>
      <details class="mobile-menu" id="mobileMenu">
        <summary aria-label="Menu navigasi"><svg class="icon" width="20" height="20" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" aria-hidden="true"><use href="#i-menu"/></svg></summary>
        <nav aria-label="Navigasi ponsel">
          <a href="#fitur">Teknologi</a><a href="#jadwal">Jadwal</a><a href="#cara">Panduan</a><a href="#bantuan">Bantuan</a>
        </nav>
      </details>
    </div>
  </div>
</header>

<main id="konten">
  <section class="hero" aria-labelledby="heroTitle">
    <div class="wrap">
      <?php if ($adaPeng): ?>
        <aside class="notice" aria-label="Pengumuman sekolah">
          <strong><?= h(($peng['judul'] ?? '') ?: 'Pengumuman sekolah') ?></strong>
          <?php if (!empty($peng['isi'])): ?><span><?= h($peng['isi']) ?></span><?php endif; ?>
        </aside>
      <?php endif; ?>
      <div class="hero-grid">
        <div class="hero-copy">
          <p class="eyebrow"><?= h($nama) ?></p>
          <h1 id="heroTitle">Presensi sekolah, <span>langsung dari HP.</span></h1>
          <p class="lead"><?= h($data['slogan']) ?></p>
          <div class="actions">
            <a class="button" href="<?= h($accessUrl) ?>"><?= h($accessLabel ?? 'Mulai Presensi') ?> <svg class="icon" width="20" height="20" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" aria-hidden="true"><use href="#i-arrow"/></svg></a>
            <a class="button secondary" href="#persiapan">Cek Perangkat</a>
            <button class="button secondary" id="openLookup" type="button" aria-haspopup="dialog" disabled>Cek Status Hari Ini</button>
          </div>
          <div class="live-strip">
            <time id="serverTime" datetime="<?= h(date(DATE_ATOM, $serverNow)) ?>"><?= h(date('H:i:s', $serverNow)) ?> WIB</time>
            <span class="sync" id="serverStatus" role="status">Jam dari server</span>
          </div>
          <p class="session" id="sesiTxt" data-weekend="<?= $weekend ? 'true' : 'false' ?>" role="status"><?= h($sessionText) ?></p>
        </div>

        <figure class="telemetry" id="telemetry">
          <figcaption class="telemetry-head"><strong>Presensi hari ini</strong><span data-stats-label><?= h($statsLabel) ?></span></figcaption>
          <div class="radar-motion" id="radarMotion">
            <svg width="400" height="350" viewBox="0 0 400 350" aria-hidden="true">
              <defs>
                <linearGradient id="ringSurface" x1="0" y1="0" x2="1" y2="1" gradientUnits="objectBoundingBox">
                  <stop stop-color="#ede7ff"/><stop offset=".23" stop-color="#a58aff"/><stop offset=".47" stop-color="#6050a1"/><stop offset=".72" stop-color="#25213e"/><stop offset="1" stop-color="#ad92ff"/>
                </linearGradient>
                <linearGradient id="ringProgress" x1="0" y1="1" x2="1" y2="0" gradientUnits="objectBoundingBox">
                  <stop stop-color="#8365ff"/><stop offset="1" stop-color="#d0bcff"/>
                </linearGradient>
                <radialGradient id="radarGlow"><stop stop-color="#876bff" stop-opacity=".25"/><stop offset="1" stop-color="#876bff" stop-opacity="0"/></radialGradient>
              </defs>
              <circle cx="200" cy="175" r="171" fill="url(#radarGlow)"/>
              <path d="M28 175h344M200 13v324" fill="none" stroke="#7e72a6" stroke-opacity=".27" stroke-dasharray="3 6"/>
              <circle cx="200" cy="175" r="132" fill="none" stroke="#9e8ade" stroke-dasharray="3 7" stroke-opacity=".56"/>
              <circle cx="200" cy="186" r="109" fill="none" stroke="#080711" stroke-width="22"/>
              <circle cx="200" cy="175" r="109" fill="none" stroke="url(#ringSurface)" stroke-width="20"/>
              <circle cx="200" cy="175" r="119" fill="none" stroke="#d4c3ff" stroke-opacity=".25"/>
              <circle cx="200" cy="175" r="97" fill="none" stroke="#eee3ff" stroke-opacity=".29"/>
              <circle cx="200" cy="175" r="84" pathLength="100" fill="none" stroke="#625287" stroke-opacity=".8" stroke-width="3"/>
              <circle id="attendanceProgress" visibility="<?= $persenHadir > 0 ? 'visible' : 'hidden' ?>" cx="200" cy="175" r="84" pathLength="100" fill="none" stroke="url(#ringProgress)" stroke-width="4" stroke-linecap="round" stroke-dasharray="<?= h($persenHadir) ?> 100" transform="rotate(-90 200 175)"/>

              <circle class="radar-ring-accent" cx="200" cy="175" r="132" fill="none" stroke="#c4f6ae" stroke-width="2" stroke-dasharray="4 6"/>
              <circle class="radar-student" cx="200" cy="175" r="5" stroke="#201932" stroke-width="2"/>
            </svg>
            <div class="radar-readout">
              <div class="radar-reading" data-reading="attendance" aria-hidden="false">
                <strong class="num" id="attendancePercent"><?= $totalSiswaNum > 0 ? h($persenHadirFmt) . '%' : '—' ?></strong><span>Tercatat masuk</span>
              </div>
              <div class="radar-reading story-reading" data-reading="face" aria-hidden="true"><strong>Wajah</strong><span>Verifikasi profil siswa</span></div>
              <div class="radar-reading story-reading" data-reading="gps" aria-hidden="true"><strong class="num"><?= h($radiusFmt) ?> <small class="radar-unit">m</small></strong><span>Radius GPS sekolah</span></div>
              <div class="radar-reading story-reading" data-reading="photo" aria-hidden="true"><strong>Foto</strong><span>Bukti kehadiran</span></div>
              <div class="radar-reading story-reading" data-reading="sync" aria-hidden="true"><strong class="num" id="radarClock"><?= h($nowWib) ?></strong><span>Jam server · WIB</span></div>
            </div>
          </div>
          <div class="gps-demo">
            <span id="radiusStatus" role="status">Contoh posisi di luar radius.</span>
            <button class="button secondary small" type="button" id="radiusToggle" aria-controls="radiusStatus" disabled>Pindah ke dalam</button>
          </div>
          <dl class="telemetry-specs">
            <div><dt>Jam masuk</dt><dd><time><?= h($data['jam_masuk']) ?></time></dd></div>
            <div><dt>Radius GPS</dt><dd class="num"><?= h($radiusFmt) ?> m</dd></div>
            <div><dt>Jam pulang</dt><dd><time><?= h($data['jam_pulang']) ?></time></dd></div>
          </dl>
        </figure>
        <dl class="metrics" aria-label="Ringkasan kehadiran">
          <div><dt>Siswa terdaftar</dt><dd class="num" data-stats-count="total_siswa"><?= h($totalFmt) ?></dd></div>
          <div><dt>Tercatat masuk</dt><dd class="num" data-stats-count="hadir"><?= h($hadirFmt) ?></dd></div>
          <div><dt>Terlambat</dt><dd class="num" data-stats-count="terlambat"><?= h($telatFmt) ?></dd></div>
          <div><dt>Tercatat pulang</dt><dd class="num" data-stats-count="pulang"><?= h($pulangFmt) ?></dd></div>
        </dl>
        <section class="feature-story" id="fitur" aria-labelledby="featureTitle">
          <div class="section-head"><p class="eyebrow">Teknologi presensi</p><h2 id="featureTitle">Cara sistem mencatat kehadiran</h2></div>
          <div class="bento">
            <article class="spec spotlight-card" data-story="face" style="--spec-bg:#241d35"><span class="spotlight" aria-hidden="true"></span>
              <span class="spec-icon"><svg class="icon" width="20" height="20" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" aria-hidden="true"><use href="#i-scan"/></svg></span>
              <div><h3>Verifikasi Wajah AI</h3><p>Kamera mencocokkan wajahmu dengan profil yang terdaftar di akun.</p></div>
            </article>
            <article class="spec spotlight-card" data-story="gps" style="--spec-bg:#1d2634"><span class="spotlight" aria-hidden="true"></span>
              <span class="spec-icon"><svg class="icon" width="20" height="20" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" aria-hidden="true"><use href="#i-pin"/></svg></span>
              <div><h3>Geofencing GPS</h3><p>Presensi bisa dilakukan dalam radius <strong class="num"><?= h($radiusFmt) ?> m</strong> dari titik sekolah.</p></div>
            </article>
            <article class="spec spotlight-card" data-story="photo" style="--spec-bg:#28202e"><span class="spotlight" aria-hidden="true"></span>
              <span class="spec-icon"><svg class="icon" width="20" height="20" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" aria-hidden="true"><use href="#i-camera"/></svg></span>
              <div><h3>Foto Bukti Kehadiran</h3><p>Foto dari kamera dicatat bersama presensi yang berhasil.</p></div>
            </article>
            <article class="spec spotlight-card" data-story="sync" style="--spec-bg:#20243a"><span class="spotlight" aria-hidden="true"></span>
              <span class="spec-icon"><svg class="icon" width="20" height="20" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" aria-hidden="true"><use href="#i-clock"/></svg></span>
              <div><h3>Sinkronisasi Real-time</h3><p>Jam presensi mengikuti WIB dari server. Ringkasan siswa di halaman ini diperbarui berkala.</p></div>
            </article>
          </div>
        </section>
      </div>

    </div>
  </section>

  <section class="section schedule" id="jadwal" aria-labelledby="scheduleTitle">
    <div class="wrap schedule-card spotlight-card"><span class="spotlight" aria-hidden="true"></span>
      <div class="section-head"><p class="eyebrow">Jadwal sekolah · WIB</p><h2 id="scheduleTitle">Kapan harus absen?</h2><p>Geser jam atau pilih salah satu waktu untuk melihat simulasi status pada hari sekolah. Untuk jadwal khusus kelas, cek akunmu.</p></div>
      <div class="schedule-control">
        <label for="scheduleRange" id="timelineLabel">Jam simulasi WIB</label>
        <input type="range" id="scheduleRange" step="1" aria-describedby="scheduleDetail" disabled>
        <div class="milestones">
          <button type="button" data-time="<?= h($data['jam_masuk']) ?>" aria-controls="scheduleResult" disabled><strong class="num"><?= h($data['jam_masuk']) ?></strong>Masuk</button>
          <button type="button" data-time="<?= h($data['batas_tepat']) ?>" aria-controls="scheduleResult" disabled><strong class="num"><?= h($data['batas_tepat']) ?></strong>Batas tepat waktu</button>
          <button type="button" data-time="<?= h($data['jam_pulang']) ?>" aria-controls="scheduleResult" disabled><strong class="num"><?= h($data['jam_pulang']) ?></strong>Pulang</button>
        </div>
      </div>
      <div class="schedule-result" id="scheduleResult" data-stage="on-time">
        <time id="scheduleTime" datetime="<?= h($data['jam_masuk']) ?>"><?= h($data['jam_masuk']) ?> WIB</time>
        <div role="status"><h3 id="scheduleState">Tepat Waktu</h3><p id="scheduleDetail">Jika verifikasi berhasil, presensi masuk tercatat tepat waktu.</p></div>
      </div>
    </div>
  </section>

  <div class="ambient-bridge" aria-hidden="true"></div>
  <div class="paper">
    <section class="section day-section" id="cara" aria-labelledby="dayTitle">
      <div class="wrap">
        <div class="day-top">
          <div class="section-head"><p class="eyebrow">Contoh hari sekolah</p><h2 id="dayTitle">Sehari bersama E-Presensi</h2></div>
          <div class="snap-controls" id="snapControls" style="visibility:hidden">
            <button type="button" id="snapPrev" aria-controls="dayCards" aria-label="Kartu sebelumnya" disabled>←</button>
            <button type="button" id="snapNext" aria-controls="dayCards" aria-label="Kartu berikutnya" disabled>→</button>
          </div>
        </div>
        <div class="snap-row" id="dayCards" aria-label="Alur harian siswa" role="region" tabindex="0">
          <article class="day-card"><time>06:30</time><div><h3>Tiba di Gerbang</h3><p>Aktifkan lokasi dan siapkan NIS serta kata sandi sekolah.</p></div></article>
          <article class="day-card" style="--day-bg:#e8eafa"><time>06:45</time><div><h3>Scan Wajah &amp; GPS</h3><p>Masuk ke akun, verifikasi lokasi, lalu hadapkan wajah ke kamera.</p></div></article>
          <article class="day-card" style="--day-bg:#e9f3ef"><time>12:00</time><div><h3>Pantau Rekap/Izin</h3><p>Lihat catatan presensimu atau ajukan izin dari akun siswa.</p></div></article>
          <article class="day-card" style="--day-bg:#f1e9f6"><time><?= h($data['jam_pulang']) ?></time><div><h3>Absen Pulang</h3><p>Lakukan presensi pulang sebelum meninggalkan area sekolah.</p></div></article>
        </div>
      </div>
    </section>

    <section class="section" id="persiapan" aria-labelledby="readyTitle">
      <div class="wrap">
        <div class="section-head"><p class="eyebrow">Persiapan singkat</p><h2 id="readyTitle">Cek sebelum absen</h2></div>
        <div class="ready-grid">
          <article class="panel countdown">
            <p class="eyebrow">Hitung mundur sesi</p>
            <h3 id="countdownTitle">Jadwal presensi berikutnya</h3>
            <strong class="num" id="countdown" role="timer" aria-live="off">—</strong>
            <p id="countdownTarget">Masuk <?= h($data['jam_masuk']) ?> WIB · Batas tepat waktu <?= h($data['batas_tepat']) ?> WIB</p>
          </article>
          <article class="panel ready">
            <h3>Cek kesiapan perangkat</h3>
            <p id="readinessHelp">Uji GPS, kamera depan, dan koneksi sebelum absen. Lokasi dan foto tetap di perangkatmu.</p>
            <button class="button" type="button" id="readinessButton" aria-describedby="readinessHelp" aria-controls="readinessResults" disabled>Uji Kesiapan HP Saya</button>
            <ul class="diagnostic-list" id="readinessResults" aria-label="Hasil diagnostik HP" hidden>
              <li id="gpsResult">
                <div class="diagnostic-result"><span class="diagnostic-symbol" aria-hidden="true">·</span><span role="status"><strong>GPS</strong> <span data-message>Menunggu giliran.</span></span></div>
                <details hidden><summary>Cara memperbaiki GPS</summary><p>Buka setelan situs dari ikon di samping alamat, lalu izinkan Lokasi. Aktifkan lokasi akurat di setelan HP dan coba di tempat terbuka.</p></details>
              </li>
              <li id="cameraResult">
                <div class="diagnostic-result"><span class="diagnostic-symbol" aria-hidden="true">·</span><span role="status"><strong>Kamera depan</strong> <span data-message>Menunggu giliran.</span></span></div>
                <details hidden><summary>Cara memperbaiki kamera</summary><p>Buka setelan situs dan izinkan Kamera. Tutup aplikasi yang memakai kamera. Jika memakai browser di dalam aplikasi lain, buka halaman ini langsung di Chrome atau Safari.</p></details>
              </li>
              <li id="networkResult">
                <div class="diagnostic-result"><span class="diagnostic-symbol" aria-hidden="true">·</span><span role="status"><strong>Koneksi</strong> <span data-message>Menunggu giliran.</span></span></div>
                <details hidden><summary>Cara memperbaiki koneksi</summary><p>Pastikan data seluler atau Wi-Fi menyala. Pindah ke area dengan sinyal lebih kuat, lalu jalankan tes lagi.</p></details>
              </li>
            </ul>
            <noscript><p>Aktifkan JavaScript untuk menjalankan cek perangkat.</p></noscript>
          </article>
        </div>
      </div>
    </section>

    <section class="section help" id="bantuan" aria-labelledby="helpTitle">
      <div class="wrap">
        <div class="section-head"><p class="eyebrow">Bantuan</p><h2 id="helpTitle">Saat presensi terkendala</h2></div>
        <div class="help-grid">
          <div class="panel" id="tips">
            <h3>Pasang ke layar utama</h3>
            <p class="intro">Buka E-Presensi langsung dari ikon di layar HP.</p>
            <div class="install-control" id="installControl">
              <button class="button secondary small" type="button" id="installButton" aria-controls="installInstructions" disabled>Pasang ke Layar Utama</button>
              <p class="install-status" id="installStatus" role="status"></p>
            </div>
            <div class="faq" id="installInstructions">
              <details><summary>Android · Chrome</summary><ol><li>Buka E-Presensi di Chrome.</li><li>Ketuk menu titik tiga.</li><li>Pilih <b>Tambahkan ke layar utama</b>, lalu ketuk <b>Tambah</b>.</li></ol></details>
              <details><summary>iPhone · Safari</summary><ol><li>Buka E-Presensi di Safari.</li><li>Ketuk <b>Bagikan</b>.</li><li>Pilih <b>Tambah ke Layar Utama</b>, lalu ketuk <b>Tambah</b>.</li></ol></details>
            </div>
          </div>
          <div class="panel">
            <h3>Pertanyaan yang sering muncul</h3>
            <div class="faq">
              <details><summary>Kenapa aku di luar radius?</summary><p>Pastikan kamu berada dalam <?= h($radiusFmt) ?> meter dari titik sekolah. Nyalakan lokasi dengan akurasi tinggi, lalu coba dari tempat terbuka.</p></details>
              <details><summary>Kenapa scan wajah gagal?</summary><p>Bersihkan lensa, hadap ke arah cahaya, dan pastikan izin kamera aktif. Jika masih gagal, minta bantuan guru piket.</p></details>
              <details><summary>Bagaimana kalau lupa kata sandi?</summary><p>Masuk dengan NIS. Jika kata sandi tetap salah, minta wali kelas atau admin mengaturnya ulang.</p></details>
              <details><summary>Bagaimana kalau HP tertinggal?</summary><p>Temui guru piket atau wali kelas untuk mencatat kehadiranmu.</p></details>
            </div>
          </div>
        </div>
      </div>
    </section>
  </div>
</main>

<footer class="footer">
  <div class="wrap">
    <div class="footer-grid">
      <div><h2><?= h($nama) ?></h2><p><?= h($data['alamat']) ?></p></div>
      <div><h2>Jam presensi</h2><p>Senin–Jumat · <time><?= h($data['jam_masuk']) ?></time>–<time><?= h($data['jam_pulang']) ?></time> WIB</p></div>
      <div><h2>Akses cepat</h2><nav class="foot-links" aria-label="Navigasi footer"><a href="<?= h($accessUrl) ?>"><span class="access-label"><?= h($accessLabel ?? 'Masuk') ?></span></a><a href="#jadwal">Jadwal</a><a href="#cara">Panduan</a><a href="#bantuan">Bantuan</a></nav></div>
    </div>
    <p class="legal">&copy; <?= date('Y', $serverNow) ?> <?= h($nama) ?> · Layanan Presensi Digital</p>
  </div>
  <p class="watermark" aria-hidden="true">E-Presensi</p>
</footer>

<dialog class="lookup-dialog" id="attendanceDialog" aria-labelledby="lookupTitle">
  <form class="lookup-form" id="attendanceForm" method="post" action="?api=attendance">
    <div class="lookup-title">
      <h2 id="lookupTitle" style="font-size:clamp(22px,5vw,30px)">Cek Status Hari Ini</h2>
      <button class="button secondary small" id="closeLookup" type="button">Tutup</button>
    </div>
    <p>Masukkan NIS untuk melihat jam presensi hari ini dalam WIB.</p>
    <label for="attendanceNis">NIS · 5 angka</label>
    <input id="attendanceNis" name="nis" type="text" inputmode="numeric" pattern="[0-9]{5}" maxlength="5" autocomplete="off" required autofocus>
    <button class="button" id="submitLookup" type="submit">Cek status absen</button>
    <div class="lookup-result" id="attendanceResult" role="status" hidden></div>
  </form>
</dialog>
<?php endif; ?>

<?php if ($isAdminRefresh): ?>
<!-- <?= h(implode("\n", $debug ?: ['Tidak ada hasil pembaruan cache.'])) ?> -->
<?php endif; ?>

<script>
(() => {
  'use strict';

  const byId = (id) => document.getElementById(id);
  const setText = (node, value) => { if (node.textContent !== value) node.textContent = value; };
  const pad = (value) => String(value).padStart(2, '0');
  const toMinutes = (value) => {
    const [hours, minutes] = value.split(':').map(Number);
    return hours * 60 + minutes;
  };
  const formatMinutes = (minutes) => pad(Math.floor(minutes / 60)) + ':' + pad(minutes % 60);
  const minuteMs = 60000;
  const dayMs = 1440 * minuteMs;
  const wibOffset = 420 * minuteMs;
  const days = ['Minggu', 'Senin', 'Selasa', 'Rabu', 'Kamis', 'Jumat', 'Sabtu'];
  const reducedMotion = matchMedia('(prefers-reduced-motion: reduce)');

  const range = byId('scheduleRange');
  const milestones = Array.from(document.querySelectorAll('.milestones button'));
  const { jamMasuk, batasTepat, jamPulang } = document.body.dataset;
  const [start, cutoff, end] = [jamMasuk, batasTepat, jamPulang].map(toMinutes);
  const scheduleResult = byId('scheduleResult'), scheduleTime = byId('scheduleTime');
  const scheduleState = byId('scheduleState'), scheduleDetail = byId('scheduleDetail');
  const stages = {
    early: ['Belum dibuka', 'Tunggu sampai jam masuk sebelum mulai presensi.'],
    'on-time': ['Tepat Waktu', 'Jika verifikasi berhasil, presensi masuk tercatat tepat waktu.'],
    late: ['Terlambat', 'Presensi masuk tetap bisa tercatat dengan status terlambat selama sesi masih dibuka.'],
    home: ['Sesi Pulang', 'Jika sudah tercatat masuk, lakukan presensi pulang sebelum meninggalkan area sekolah.']
  };

  function stageAt(minutes) {
    if (minutes < start) return 'early';
    if (minutes >= end) return 'home';
    return minutes <= cutoff ? 'on-time' : 'late';
  }

  function renderSchedule(value) {
    const stage = stageAt(value);
    const [status, detail] = stages[stage];
    const label = formatMinutes(value) + ' WIB';
    range.value = value;
    range.setAttribute('aria-valuetext', label + ' · ' + status);
    scheduleResult.dataset.stage = stage;
    scheduleTime.dateTime = formatMinutes(value);
    setText(scheduleTime, label);
    setText(scheduleState, status);
    setText(scheduleDetail, detail);
    milestones.forEach((button) => button.setAttribute('aria-pressed', String(toMinutes(button.dataset.time) === value)));
  }

  if (range) {
    range.min = Math.min(start, cutoff, end);
    range.max = Math.max(start, cutoff, end);
    range.disabled = false;
    range.addEventListener('input', () => renderSchedule(Number(range.value)));
    milestones.forEach((button) => {
      button.disabled = false;
      button.addEventListener('click', () => renderSchedule(toMinutes(button.dataset.time)));
    });
    renderSchedule(start);
  }

  const serverTime = byId('serverTime'), serverStatus = byId('serverStatus'), session = byId('sesiTxt');
  const radarClock = byId('radarClock');
  const countdownTitle = byId('countdownTitle'), countdown = byId('countdown'), countdownTarget = byId('countdownTarget');
  let anchor = { epoch: Number(document.body.dataset.serverTime), received: performance.now() };
  let displayedSecond;
  let clockRequest;


  const countdownPhases = [
    { minute: start, title: 'Menuju jam masuk' },
    { minute: cutoff, title: 'Menuju batas tepat waktu' },
    { minute: end, title: 'Menuju sesi pulang' }
  ].sort((a, b) => a.minute - b.minute);

  function renderCountdown(wibMs, today, weekday) {
    const isWeekend = weekday === 0 || weekday === 6;
    let phase = isWeekend ? null : countdownPhases.find(({ minute }) => wibMs < today + minute * minuteMs);
    let day = weekday;
    let offset = 0;
    if (!phase) {
      phase = countdownPhases[0];
      do {
        offset++;
        day = (day + 1) % 7;
      } while (day === 0 || day === 6);
    }
    const deadline = today + offset * dayMs + phase.minute * minuteMs;
    const remaining = Math.ceil((deadline - wibMs) / 1000);
    const hours = Math.floor(remaining / 3600);
    const minutes = Math.floor(remaining / 60) % 60;
    setText(countdownTitle, phase.title);
    setText(countdown, pad(hours) + ':' + pad(minutes) + ':' + pad(remaining % 60));
    setText(countdownTarget, (offset === 0 ? 'Hari ini' : days[day]) + ' · ' + formatMinutes(phase.minute) + ' WIB');
  }

  function renderClock() {
    const epochSecond = Math.floor((anchor.epoch + performance.now() - anchor.received) / 1000);
    if (epochSecond === displayedSecond) return;
    displayedSecond = epochSecond;
    const wibMs = epochSecond * 1000 + wibOffset;
    const today = Math.floor(wibMs / dayMs) * dayMs;
    const date = new Date(wibMs);
    const weekday = date.getUTCDay();
    const weekend = weekday === 0 || weekday === 6;
    const localMinutes = (wibMs - today) / minuteMs;
    const formatted = formatMinutes(Math.floor(localMinutes)) + ':' + pad(date.getUTCSeconds());
    setText(serverTime, formatted + ' WIB');
    if (radarClock) setText(radarClock, formatted.slice(0,5));
    serverTime.dateTime = date.toISOString().slice(0, 19) + '+07:00';

    const labels = {
      early: 'Presensi masuk dibuka pukul ' + formatMinutes(start),
      'on-time': 'Presensi masuk dibuka',
      late: 'Lewat batas tepat waktu (' + formatMinutes(cutoff) + ')',
      home: 'Sesi presensi pulang'
    };
    session.dataset.weekend = String(weekend);
    setText(session, weekend ? 'Libur akhir pekan' : labels[stageAt(localMinutes)]);
    if (countdown) renderCountdown(wibMs, today, weekday);
  }

  function setConnection(online) {
    serverStatus.dataset.state = online ? 'online' : 'offline';
    setText(serverStatus, online ? 'Server terhubung' : 'Jam belum tersinkron ulang');
  }

  async function syncClock() {
    if (clockRequest || document.hidden) return;
    const controller = new AbortController();
    clockRequest = controller;
    const timeout = setTimeout(() => controller.abort(), 5000);
    const sent = performance.now();
    try {
      const response = await fetch('?jam_server=1', { cache: 'no-store', signal: controller.signal });
      if (!response.ok) throw new Error('Jam server tidak tersedia');
      const { epoch_ms: epoch } = await response.json();
      const received = performance.now();
      if (!Number.isSafeInteger(epoch) || epoch <= 0 || epoch >= 8640000000000000 - wibOffset) {
        throw new Error('Jam server tidak valid');
      }
      anchor = { epoch: epoch + (received - sent) / 2, received };
      setConnection(true);
      renderClock();
    } catch {
      setConnection(false);
    } finally {
      clearTimeout(timeout);
      clockRequest = null;
    }
  }

  const statsCounts = [...document.querySelectorAll('[data-stats-count]')];
  const statsLabels = [...document.querySelectorAll('[data-stats-label]')];
  const attendancePercent = byId('attendancePercent');
  const attendanceProgress = byId('attendanceProgress');
  const noticeTitle = byId('kioskNoticeTitle'), noticeBody = byId('kioskNoticeBody');
  const countFormat = new Intl.NumberFormat('id-ID');
  const percentFormat = new Intl.NumberFormat('id-ID', { minimumFractionDigits: 1, maximumFractionDigits: 1 });
  let lastStatsRequest = -Infinity;
  let statsPending = false;

  function animateStat(node) {
    if (!reducedMotion.matches && node.animate) node.animate([{ opacity: .48 }, { opacity: 1 }], { duration: 325 });
  }

  function updateNotice(announcement) {
    if (!noticeTitle) return;
    setText(noticeTitle, announcement ? (announcement.judul || 'Informasi sekolah') : 'Belum ada pengumuman');
    setText(noticeBody, announcement?.isi || '');
    noticeBody.hidden = !announcement?.isi;
  }

  async function refreshTelemetry() {
    if (document.hidden || statsPending || performance.now() - lastStatsRequest < 10000 || navigator.onLine === false) return;
    lastStatsRequest = performance.now();
    statsPending = true;
    const controller = new AbortController();
    const timeout = setTimeout(() => controller.abort(), 8000);
    try {
      const response = await fetch('?api=stats', { cache: 'no-store', signal: controller.signal });
      if (!response.ok) return;
      const stats = await response.json();
      if (!['total_siswa', 'hadir', 'terlambat', 'pulang'].every((key) => Number.isSafeInteger(stats[key]) && stats[key] >= 0) ||
          !Number.isFinite(stats.persen_hadir) || typeof stats.label !== 'string') return;

      statsLabels.forEach((node) => setText(node, stats.label));
      statsCounts.forEach((node) => {
        const text = countFormat.format(stats[node.dataset.statsCount]);
        if (text !== node.textContent) {
          setText(node, text);
          animateStat(node);
        }
      });
      const percent = Math.max(0, Math.min(100, stats.persen_hadir));
      const display = stats.total_siswa > 0 ? percentFormat.format(percent) + '%' : '—';
      if (attendancePercent.textContent !== display) {
        setText(attendancePercent, display);
        animateStat(attendancePercent);
      }
      const dash = percent + ' 100';
      if (attendanceProgress.getAttribute('stroke-dasharray') !== dash) {
        attendanceProgress.setAttribute('stroke-dasharray', dash);
        attendanceProgress.setAttribute('visibility', percent > 0 ? 'visible' : 'hidden');
        if (percent > 0) animateStat(attendanceProgress);
      }
      updateNotice(stats.pengumuman);
    } catch {
      // Pertahankan ringkasan terakhir saat koneksi terputus.
    } finally {
      clearTimeout(timeout);
      statsPending = false;
    }
  }

  renderClock();
  syncClock();
  setInterval(() => { if (!document.hidden) renderClock(); }, 250);
  setInterval(() => { syncClock(); refreshTelemetry(); }, 60000);
  document.addEventListener('visibilitychange', () => {
    if (!document.hidden) { renderClock(); syncClock(); refreshTelemetry(); }
  });
  window.addEventListener('online', () => { syncClock(); refreshTelemetry(); });
  window.addEventListener('offline', () => { clockRequest?.abort(); setConnection(false); });
  window.addEventListener('pageshow', (event) => {
    if (event.persisted) { syncClock(); refreshTelemetry(); }
  });

  if (document.body.classList.contains('kiosk')) return;

  const lookup = byId('attendanceDialog');
  const lookupForm = byId('attendanceForm'), nisInput = byId('attendanceNis');
  const lookupResult = byId('attendanceResult'), lookupSubmit = byId('submitLookup');
  const lookupOpen = byId('openLookup');
  let lookupRequest;

  function showLookupError(message) {
    lookupResult.dataset.error = 'true';
    setText(lookupResult, message);
    lookupResult.hidden = false;
  }

  function showAttendance({ masuk, pulang }) {
    lookupResult.dataset.error = 'false';
    lookupResult.replaceChildren();
    if (!masuk && !pulang) {
      setText(lookupResult, 'Belum Absen. Belum ada catatan masuk atau pulang untuk hari ini.');
    } else {
      const items = document.createElement('ul');
      const labels = { terlambat: 'Terlambat', tepat_waktu: 'Tepat Waktu', tercatat: 'Tercatat' };
      const entries = [
        masuk && 'Masuk (' + (labels[masuk.status] || labels.tercatat) + ') · ' + masuk.jam + ' WIB',
        pulang && 'Pulang · ' + pulang + ' WIB'
      ];
      entries.filter(Boolean).forEach((entry) => {
        const item = document.createElement('li');
        item.textContent = entry;
        items.append(item);
      });
      lookupResult.append(items);
    }
    lookupResult.hidden = false;
  }

  if (typeof lookup.showModal === 'function') {
    lookupOpen.disabled = false;
    lookupOpen.addEventListener('click', () => lookup.showModal());
    byId('closeLookup').addEventListener('click', () => lookup.close());
    lookup.addEventListener('close', () => {
      lookupRequest?.abort();
      lookupRequest = null;
      lookupSubmit.disabled = false;
      lookupForm.reset();
      lookupResult.hidden = true;
      lookupResult.replaceChildren();
      lookupOpen.focus();
    });
  }

  lookupForm.addEventListener('submit', async (event) => {
    event.preventDefault();
    if (lookupRequest || !lookupForm.reportValidity()) return;
    const controller = new AbortController();
    lookupRequest = controller;
    lookupSubmit.disabled = true;
    lookupResult.dataset.error = 'false';
    setText(lookupResult, 'Mengecek catatan hari ini…');
    lookupResult.hidden = false;
    const timeout = setTimeout(() => controller.abort(), 10000);
    try {
      const response = await fetch(lookupForm.action, {
        method: 'POST',
        body: new URLSearchParams({ nis: nisInput.value }),
        cache: 'no-store',
        signal: controller.signal
      });
      const data = await response.json();
      if (lookupRequest !== controller) return;
      if (!response.ok) {
        showLookupError(typeof data.error === 'string' ? data.error : 'Cek presensi belum berhasil. Coba lagi.');
        return;
      }
      showAttendance(data);
    } catch {
      if (lookupRequest === controller) showLookupError('Cek presensi belum berhasil. Periksa koneksi dan coba lagi.');
    } finally {
      clearTimeout(timeout);
      if (lookupRequest === controller) {
        lookupRequest = null;
        lookupSubmit.disabled = false;
      }
    }
  });

  const telemetry = byId('telemetry'), radar = byId('radarMotion');
  const radiusToggle = byId('radiusToggle'), radiusStatus = byId('radiusStatus');
  radiusToggle.disabled = false;
  radiusToggle.addEventListener('click', () => {
    const inside = telemetry.classList.toggle('is-inside');
    setText(radiusStatus, inside ? 'Contoh posisi di dalam radius.' : 'Contoh posisi di luar radius.');
    setText(radiusToggle, inside ? 'Pindah ke luar' : 'Pindah ke dalam');
  });

  const storyViewport = matchMedia('(min-width: 900px)');
  const storyCards = Array.from(document.querySelectorAll('.feature-story .spec'));
  const storyReadings = Array.from(telemetry.querySelectorAll('[data-reading]'));
  let currentStory;
  let scrollFrame = 0;

  function paintRadar() {
    scrollFrame = 0;
    let activeCard = null;
    if (storyViewport.matches) {
      const readingLine = innerHeight * .59;
      for (const card of storyCards) {
        if (card.getBoundingClientRect().top > readingLine) break;
        activeCard = card;
      }
    }
    const story = activeCard?.dataset.story || 'attendance';
    if (currentStory !== story) {
      currentStory = story;
      telemetry.dataset.story = story;
      storyCards.forEach((card) => card.toggleAttribute('data-active', card === activeCard));
      storyReadings.forEach((reading) => reading.setAttribute('aria-hidden', String(reading.dataset.reading !== story)));
    }
    if (reducedMotion.matches) {
      radar.style.removeProperty('--radar-y');
      radar.style.removeProperty('--radar-scale');
      return;
    }
    const reference = storyViewport.matches ? activeCard : telemetry;
    const bounds = reference?.getBoundingClientRect();
    if (!bounds || bounds.bottom < 0 || bounds.top > innerHeight) {
      radar.style.removeProperty('--radar-y');
      radar.style.removeProperty('--radar-scale');
      return;
    }
    const progress = Math.max(-1, Math.min(1, (innerHeight / 2 - bounds.top - bounds.height / 2) / innerHeight));
    radar.style.setProperty('--radar-y', (progress * 18).toFixed(2) + 'px');
    radar.style.setProperty('--radar-scale', (1 + progress * .065).toFixed(3));
  }
  function queueRadarPaint() {
    if (!scrollFrame) scrollFrame = requestAnimationFrame(paintRadar);
  }
  window.addEventListener('scroll', queueRadarPaint, { passive: true });
  window.addEventListener('resize', queueRadarPaint, { passive: true });
  storyViewport.addEventListener('change', queueRadarPaint);
  reducedMotion.addEventListener('change', queueRadarPaint);
  queueRadarPaint();

  const spotlightMedia = matchMedia('(hover: hover) and (pointer: fine) and (prefers-reduced-motion: no-preference)');
  const spotlightCards = document.querySelectorAll('.spotlight-card');
  function trackSpotlight(event) {
    if (event.pointerType === 'touch') return;
    const card = event.currentTarget;
    const bounds = card.getBoundingClientRect();
    card.style.setProperty('--spot-x', (event.clientX - bounds.left) + 'px');
    card.style.setProperty('--spot-y', (event.clientY - bounds.top) + 'px');
    card.classList.add('has-spotlight');
  }
  function clearSpotlight(event) { event.currentTarget.classList.remove('has-spotlight'); }
  function updateSpotlights() {
    spotlightCards.forEach((card) => {
      if (spotlightMedia.matches) {
        card.addEventListener('pointermove', trackSpotlight, { passive: true });
        card.addEventListener('pointerleave', clearSpotlight, { passive: true });
      } else {
        card.removeEventListener('pointermove', trackSpotlight);
        card.removeEventListener('pointerleave', clearSpotlight);
        card.classList.remove('has-spotlight');
      }
    });
  }
  spotlightMedia.addEventListener('change', updateSpotlights);
  updateSpotlights();

  const row = byId('dayCards'), snapControls = byId('snapControls');
  const prev = byId('snapPrev'), next = byId('snapNext');
  function updateSnapControls() {
    const max = row.scrollWidth - row.clientWidth;
    snapControls.style.visibility = max < 2 ? 'hidden' : 'visible';
    prev.disabled = row.scrollLeft < 2;
    next.disabled = row.scrollLeft >= max - 2;
  }
  function moveCards(direction) {
    const step = row.children[1].offsetLeft - row.children[0].offsetLeft;
    row.scrollBy({ left: step * direction, behavior: reducedMotion.matches ? 'instant' : 'smooth' });
  }
  prev.addEventListener('click', () => moveCards(-1));
  next.addEventListener('click', () => moveCards(1));
  row.addEventListener('scroll', updateSnapControls, { passive: true });
  window.addEventListener('resize', updateSnapControls, { passive: true });
  updateSnapControls();

  const mobileMenu = byId('mobileMenu');
  mobileMenu.querySelectorAll('a').forEach((link) => link.addEventListener('click', () => { mobileMenu.open = false; }));
  document.addEventListener('keydown', (event) => {
    if (event.key === 'Escape' && mobileMenu.open) {
      mobileMenu.open = false;
      mobileMenu.querySelector('summary').focus();
    }
  });

  const readinessButton = byId('readinessButton');
  const readinessResults = byId('readinessResults');
  let pendingCamera;

  class DiagnosticError extends Error {}

  async function requirePermission(name, deniedMessage) {
    if (!navigator.permissions?.query) return;
    const permission = await navigator.permissions.query({ name }).catch(() => null);
    if (permission?.state === 'denied') throw new DiagnosticError(deniedMessage);
  }

  async function checkLocation() {
    if (!window.isSecureContext) throw new DiagnosticError('Buka situs ini lewat HTTPS untuk memberi izin lokasi.');
    if (!navigator.geolocation) throw new DiagnosticError('Browser ini tidak mendukung GPS.');
    await requirePermission('geolocation', 'Izin lokasi diblokir.');
    try {
      const position = await new Promise((resolve, reject) => {
        navigator.geolocation.getCurrentPosition(resolve, reject, {
          enableHighAccuracy: true, timeout: 10000, maximumAge: 0
        });
      });
      const accuracy = position.coords.accuracy;
      return Number.isFinite(accuracy)
        ? 'Izin aktif. Perkiraan akurasi ±' + Math.round(accuracy) + ' m.'
        : 'Izin aktif. Akurasi belum tersedia.';
    } catch (error) {
      if (error.code === 1) throw new DiagnosticError('Izin lokasi ditolak.');
      if (error.code === 2) throw new DiagnosticError('Sinyal GPS belum ditemukan.');
      throw new DiagnosticError('GPS belum mendapat posisi. Coba di tempat terbuka.');
    }
  }

  async function openFrontCamera() {
    if (!window.isSecureContext) throw new DiagnosticError('Buka situs ini lewat HTTPS untuk memberi izin kamera.');
    const media = navigator.mediaDevices;
    if (!media?.getUserMedia) throw new DiagnosticError('Browser ini tidak mendukung akses kamera.');
    await requirePermission('camera', 'Izin kamera diblokir.');
    if (media.enumerateDevices) {
      // Browser dapat menyembunyikan daftar kamera sebelum izin diberikan.
      await media.enumerateDevices().catch(() => []);
    }
    let stream;
    try {
      const explicitFacing = media.getSupportedConstraints?.().facingMode;
      if (explicitFacing) {
        try {
          stream = await media.getUserMedia({ video: { facingMode: { exact: 'user' } }, audio: false });
          return 'Izin aktif. Kamera depan siap dipakai.';
        } catch (error) {
          if (error.name !== 'OverconstrainedError' && error.name !== 'NotFoundError') throw error;
        }
      }
      stream = await media.getUserMedia({ video: { facingMode: { ideal: 'user' } }, audio: false });
      const track = stream.getVideoTracks()[0];
      if (track?.getSettings?.().facingMode === 'user') return 'Izin aktif. Kamera depan siap dipakai.';
      throw new DiagnosticError('Kamera bisa dibuka, tetapi kamera depan belum bisa dipastikan.');
    } catch (error) {
      if (error instanceof DiagnosticError) throw error;
      if (error.name === 'NotAllowedError' || error.name === 'SecurityError') throw new DiagnosticError('Izin kamera ditolak.');
      if (error.name === 'NotFoundError') throw new DiagnosticError('Kamera tidak ditemukan.');
      if (error.name === 'NotReadableError') throw new DiagnosticError('Kamera mungkin sedang dipakai aplikasi lain.');
      throw new DiagnosticError('Kamera belum bisa dibuka.');
    } finally {
      stream?.getTracks().forEach((track) => track.stop());
    }
  }

  function checkCamera() {
    if (!pendingCamera) pendingCamera = openFrontCamera().finally(() => { pendingCamera = null; });
    return pendingCamera;
  }

  async function checkNetwork() {
    if (navigator.onLine === false) throw new DiagnosticError('HP sedang offline.');
    const times = [];
    for (let sample = 0; sample < 3; sample++) {
      const controller = new AbortController();
      const timeout = setTimeout(() => controller.abort(), 2000);
      const started = performance.now();
      try {
        const response = await fetch('?jam_server=1', { cache: 'no-store', signal: controller.signal });
        const data = response.ok ? await response.json() : null;
        if (Number.isSafeInteger(data?.epoch_ms)) times.push(Math.round(performance.now() - started));
      } catch {
        // Sampel gagal dihitung sebagai respons yang hilang.
      } finally {
        clearTimeout(timeout);
      }
    }
    if (times.length === 0) throw new DiagnosticError('Server belum bisa dijangkau dari HP ini.');
    if (times.length < 3) throw new DiagnosticError('Hanya ' + times.length + ' dari 3 permintaan sampai ke server.');
    times.sort((a, b) => a - b);
    const [, median, max] = times;
    if (median > 600 || max - times[0] > 350) {
      throw new DiagnosticError('Respons berubah-ubah atau lambat. Median ' + median + ' ms.');
    }
    return 'Stabil saat dites. Median ' + median + ' ms dari 3 percobaan.';
  }

  const checks = [
    { row: byId('gpsResult'), run: checkLocation, waiting: 'Membaca izin dan akurasi lokasi…', limit: 16000 },
    { row: byId('cameraResult'), run: checkCamera, waiting: 'Membuka kamera depan…', limit: 16000 },
    { row: byId('networkResult'), run: checkNetwork, waiting: 'Menguji respons server…', limit: 8000 }
  ];

  function showDiagnostic(row, message, state) {
    row.dataset.state = state;
    row.querySelector('[data-message]').textContent = message;
    row.querySelector('.diagnostic-symbol').textContent = state === 'ok' ? '✓' : state === 'error' ? '!' : '·';
    const guide = row.querySelector('details');
    guide.open = false;
    guide.hidden = state !== 'error';
  }

  async function runDiagnostic(check) {
    showDiagnostic(check.row, check.waiting, 'pending');
    let timeout;
    const deadline = new Promise((_, reject) => {
      timeout = setTimeout(() => reject(new DiagnosticError('Tes melewati batas waktu. Jawab permintaan izin jika muncul, lalu coba lagi.')), check.limit);
    });
    try {
      const message = await Promise.race([check.run(), deadline]);
      showDiagnostic(check.row, message, 'ok');
    } catch (error) {
      const message = error instanceof DiagnosticError ? error.message : 'Tes belum berhasil. Coba lagi.';
      showDiagnostic(check.row, message, 'error');
    } finally {
      clearTimeout(timeout);
    }
  }

  readinessButton.disabled = false;
  readinessButton.addEventListener('click', async () => {
    if (readinessButton.getAttribute('aria-disabled') === 'true') return;
    readinessButton.setAttribute('aria-disabled', 'true');
    readinessButton.textContent = 'Sedang menguji…';
    checks.forEach(({ row }) => showDiagnostic(row, 'Menunggu giliran.', 'pending'));
    readinessResults.hidden = false;
    try {
      for (const check of checks) await runDiagnostic(check);
    } finally {
      readinessButton.removeAttribute('aria-disabled');
      readinessButton.textContent = 'Uji Kesiapan HP Saya';
    }
  });

  const installButton = byId('installButton');
  const installStatus = byId('installStatus');
  const installInstructions = byId('installInstructions');
  let deferredInstall;
  let installInProgress = false;
  let installed = matchMedia('(display-mode: standalone)').matches || navigator.standalone === true;
  installButton.disabled = installed;

  function markInstalled() {
    installed = true;
    deferredInstall = null;
    installButton.disabled = true;
    setText(installStatus, 'E-Presensi sudah terpasang.');
  }

  function showInstallInstructions() {
    const isAppleMobile = /iPhone|iPad|iPod/.test(navigator.userAgent) ||
      (/Macintosh/.test(navigator.userAgent) && navigator.maxTouchPoints > 1);
    const guide = installInstructions.querySelectorAll('details')[isAppleMobile ? 1 : 0];
    guide.open = true;
    guide.querySelector('summary').focus();
    setText(installStatus, 'Ikuti langkah pemasangan di bawah.');
  }

  if (installed) markInstalled();
  window.addEventListener('beforeinstallprompt', (event) => {
    if (installed) return;
    event.preventDefault();
    deferredInstall = event;
  });
  installButton.addEventListener('click', async () => {
    if (installed || installInProgress) return;
    if (!deferredInstall) {
      showInstallInstructions();
      return;
    }
    installInProgress = true;
    const prompt = deferredInstall;
    deferredInstall = null;
    try {
      await prompt.prompt();
      const { outcome } = await prompt.userChoice;
      if (outcome === 'accepted') markInstalled();
      else if (!installed) setText(installStatus, 'Pemasangan dibatalkan.');
    } catch {
      showInstallInstructions();
    } finally {
      installInProgress = false;
    }
  });
  window.addEventListener('appinstalled', markInstalled);

})();
</script>
</body>
</html>

