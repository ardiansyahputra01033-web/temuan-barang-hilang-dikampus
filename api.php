<?php
require_once __DIR__ . '/config.php';

header('Content-Type: application/json; charset=utf-8');

function out($ok, $message, $extra = []) {
    echo json_encode(
        array_merge(['success' => $ok, 'message' => $message], $extra),
        JSON_UNESCAPED_UNICODE
    );
    exit;
}

function input() {
    $data = json_decode(file_get_contents('php://input'), true);
    return is_array($data) ? $data : $_POST;
}

function logged() {
    if (empty($_SESSION['user'])) {
        http_response_code(401);
        out(false, 'Silakan masuk terlebih dahulu.');
    }
    return $_SESSION['user'];
}

try {
    $action = $_GET['action'] ?? '';
    $data = input();

    // PENDAFTARAN
    if ($action === 'register') {
        $name = trim($data['nama'] ?? '');
        $nim = trim($data['nim'] ?? '');
        $contact = trim($data['kontak'] ?? '');
        $email = strtolower(trim($data['email'] ?? ''));
        $password = $data['password'] ?? '';

        if (!$name || !$nim || !$contact ||
            !filter_var($email, FILTER_VALIDATE_EMAIL) ||
            strlen($password) < 4 ||
            !preg_match('/^(\+62|0)[0-9]{8,13}$/', $contact)) {
            out(false, 'Lengkapi semua kolom. Kata sandi minimal 4 karakter, nomor HP diawali 0 atau +62.');
        }

        $stmt = $conn->prepare(
            'SELECT id_pelapor FROM pelapor WHERE email = ? OR nim = ?'
        );
        $stmt->bind_param('ss', $email, $nim);
        $stmt->execute();

        if ($stmt->get_result()->num_rows > 0) {
            out(false, 'Email atau NIM sudah terdaftar.');
        }

        $hash = password_hash($password, PASSWORD_DEFAULT);

        $stmt = $conn->prepare(
            'INSERT INTO pelapor (nama, nim, kontak, email, password)
             VALUES (?, ?, ?, ?, ?)'
        );
        $stmt->bind_param('sssss', $name, $nim, $contact, $email, $hash);
        $stmt->execute();

        out(true, 'Akun berhasil dibuat. Silakan masuk.');
    }

    // LOGIN
    if ($action === 'login') {
        $email = strtolower(trim($data['email'] ?? ''));
        $password = $data['password'] ?? '';

        $stmt = $conn->prepare(
            'SELECT id_pelapor, nama, email, password, role
             FROM pelapor WHERE email = ?'
        );
        $stmt->bind_param('s', $email);
        $stmt->execute();

        $user = $stmt->get_result()->fetch_assoc();

        if (!$user || !password_verify($password, $user['password'])) {
            out(false, 'Email atau kata sandi salah.');
        }

        session_regenerate_id(true);

        $_SESSION['user'] = [
            'id' => (int)$user['id_pelapor'],
            'name' => $user['nama'],
            'email' => $user['email'],
            'role' => $user['role'],
            'contact' => ''
        ];

        out(true, 'Berhasil masuk.', ['user' => $_SESSION['user']]);
    }

    // CEK SESI LOGIN
    if ($action === 'me') {
        if (empty($_SESSION['user'])) {
            out(false, 'Belum masuk.');
        }

        out(true, 'OK', ['user' => $_SESSION['user']]);
    }

    // LOGOUT
    if ($action === 'logout') {
        $_SESSION = [];

        if (ini_get('session.use_cookies')) {
            $params = session_get_cookie_params();

            setcookie(
                session_name(),
                '',
                time() - 42000,
                $params['path'],
                $params['domain'],
                $params['secure'],
                $params['httponly']
            );
        }

        session_destroy();
        out(true, 'Berhasil keluar.');
    }

    $user = logged();

    $admin = ($user['role'] ?? '') === 'admin';

    // KHUSUS ADMIN: KATEGORI DAN VERIFIKASI
    if (in_array($action, ['save_category', 'delete_category', 'verify'], true)) {
        if (!$admin) out(false, 'Hanya admin yang boleh melakukan ini.');
        $id = (int)($data['id'] ?? 0);
        if ($action === 'verify') {
            $v = $data['verifikasi'] ?? '';
            if (!in_array($v, ['Terverifikasi', 'Ditolak'], true)) out(false, 'Pilihan tidak valid.');
            $s = $conn->prepare('UPDATE laporan_barang SET verifikasi = ? WHERE id_laporan = ?');
            $s->bind_param('si', $v, $id);
        } elseif ($action === 'save_category') {
            $n = trim($data['nama'] ?? '');
            if (!$n) out(false, 'Nama kategori wajib diisi.');
            if ($id) {
                $s = $conn->prepare('UPDATE kategori_barang SET nama_kategori = ? WHERE id = ?');
                $s->bind_param('si', $n, $id);
            } else {
                $s = $conn->prepare('INSERT INTO kategori_barang (nama_kategori) VALUES (?)');
                $s->bind_param('s', $n);
            }
        } else {
            $c = $conn->query("SELECT COUNT(*) FROM laporan_barang WHERE id_kategori = $id");
            if ($c->fetch_row()[0] > 0) out(false, 'Kategori masih dipakai laporan.');
            $s = $conn->prepare('DELETE FROM kategori_barang WHERE id = ?');
            $s->bind_param('i', $id);
        }
        $s->execute();
        out(true, 'Perubahan disimpan.');
    }

    // AMBIL KATEGORI
    if ($action === 'categories') {
        $result = $conn->query(
            'SELECT id, nama_kategori
             FROM kategori_barang
             ORDER BY nama_kategori'
        );

        out(true, 'OK', [
            'categories' => $result->fetch_all(MYSQLI_ASSOC)
        ]);
    }

    // AMBIL LAPORAN
    if ($action === 'reports') {
        $sql = '
            SELECT
                l.id_laporan,
                l.id_kategori,
                l.id_pelapor,
                l.nama_barang,
                l.tipe AS jenis_laporan,
                l.status,
                l.kontak,
                l.verifikasi,
                l.lokasi,
                l.tanggal AS tanggal_kejadian,
                l.ciri AS deskripsi,
                k.nama_kategori,
                p.nama AS reporter
            FROM laporan_barang l
            JOIN kategori_barang k
                ON k.id = l.id_kategori
            JOIN pelapor p
                ON p.id_pelapor = l.id_pelapor
            ORDER BY l.id_laporan DESC
        ';

        $result = $conn->query($sql);

        out(true, 'OK', [
            'reports' => $result->fetch_all(MYSQLI_ASSOC)
        ]);
    }

    // TAMBAH DAN EDIT LAPORAN
    if ($action === 'save_report') {
        $id = (int)($data['id'] ?? 0);
        if ($id && !$admin) out(false, 'Hanya admin yang boleh mengedit laporan.');
        $name = trim($data['nama_barang'] ?? '');
        $type = $data['jenis_laporan'] ?? '';
        $status = $data['status'] ?? 'Aktif';
        $location = trim($data['lokasi'] ?? '');
        $date = $data['tanggal_kejadian'] ?? '';
        $desc = trim($data['deskripsi'] ?? '');
        $contact = trim($data['kontak'] ?? '');
        $cat = (int)($data['id_kategori'] ?? 0);

        if (!$name || !$location || !$date || !$desc || !$cat ||
            !preg_match('/^(\+62|0)[0-9]{8,13}$/', $contact) ||
            !in_array($type, ['Hilang', 'Ditemukan'], true) ||
            !in_array($status, ['Aktif', 'Cocok/Ditemukan', 'Dikembalikan', 'Ditutup'], true)) {
            out(false, 'Lengkapi semua kolom. Nomor HP diawali 0 atau +62.');
        }

        if ($id) {
            $q = $conn->prepare('SELECT id_pelapor, status FROM laporan_barang WHERE id_laporan = ?');
            $q->bind_param('i', $id);
            $q->execute();
            $old = $q->get_result()->fetch_assoc();
            if (!$old || (!$admin && (int)$old['id_pelapor'] !== $user['id'])) {
                out(false, 'Laporan tidak ditemukan atau bukan milik akun ini.');
            }
            if (!$admin) $status = $old['status'];
            $reset = $admin ? '' : ", verifikasi = 'Belum'";
            $s = $conn->prepare("UPDATE laporan_barang SET id_kategori=?, nama_barang=?, tipe=?, status=?,
                lokasi=?, tanggal=?, ciri=?, kontak=? $reset WHERE id_laporan=?");
            $s->bind_param('isssssssi', $cat, $name, $type, $status, $location, $date, $desc, $contact, $id);
        } else {
            if (!$admin) $status = 'Aktif';
            $s = $conn->prepare('INSERT INTO laporan_barang
                (id_kategori, id_pelapor, nama_barang, tipe, status, lokasi, tanggal, ciri, kontak)
                VALUES (?,?,?,?,?,?,?,?,?)');
            $s->bind_param('iisssssss', $cat, $user['id'], $name, $type, $status, $location, $date, $desc, $contact);
        }
        $s->execute();
        out(true, 'Laporan berhasil disimpan.');
    }

    // HAPUS LAPORAN
    if ($action === 'delete_report') {
        if (!$admin) out(false, 'Hanya admin yang boleh menghapus laporan.');
        $id = (int)($data['id'] ?? 0);

        $stmt = $conn->prepare(
            'DELETE FROM laporan_barang
             WHERE id_laporan = ? AND (id_pelapor = ? OR ?)'
        );

        $all = (int)$admin;
        $stmt->bind_param('iii', $id, $user['id'], $all);
        $stmt->execute();

        if (!$stmt->affected_rows) {
            out(false, 'Laporan tidak ditemukan atau bukan milik akun ini.');
        }

        out(true, 'Laporan berhasil dihapus.');
    }

    out(false, 'Aksi API tidak dikenal.');

} catch (Throwable $e) {
    http_response_code(500);
    out(false, 'Kesalahan server: ' . $e->getMessage());
}
?>
