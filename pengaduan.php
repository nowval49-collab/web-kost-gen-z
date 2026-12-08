<?php
require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/config/functions.php';

$user      = $_SESSION['user'] ?? [];
$idUser    = (int) ($user['id_user'] ?? $user['id'] ?? 0);
$idPenyewa = (int) ($user['id_penyewa'] ?? 0);
$namaUser  = trim((string) ($user['nama_lengkap'] ?? $user['nama'] ?? $user['name'] ?? $user['username'] ?? ''));
$noHpUser  = trim((string) ($user['no_hp'] ?? $user['no_wa'] ?? $user['telepon'] ?? ''));
$waOwner   = '6281254690655';

// Pastikan id_user terdeteksi dari tabel pengguna jika belum ada di session
if ($idUser <= 0 && $namaUser !== '') {
    try {
        $stUid = $pdo->prepare("SELECT id_user FROM pengguna WHERE LOWER(TRIM(nama_lengkap)) = LOWER(?) OR LOWER(TRIM(username)) = LOWER(?) LIMIT 1");
        $stUid->execute([$namaUser, $namaUser]);
        $idUser = (int) $stUid->fetchColumn();
    } catch (Throwable $e) {
    }
}

$flash = null;

// Pastikan kolom relasi & tanggapan pada tabel `keluhan` siap digunakan
try {
    $pdo->exec("ALTER TABLE keluhan MODIFY id_penyewa INT NULL");
} catch (Throwable $e) {
}
try {
    $pdo->exec("ALTER TABLE keluhan MODIFY id_kamar INT NULL");
} catch (Throwable $e) {
}
try {
    $initCols = $pdo->query("SHOW COLUMNS FROM keluhan")->fetchAll(PDO::FETCH_COLUMN);
    if (!in_array('id_user', $initCols, true)) {
        $pdo->exec("ALTER TABLE keluhan ADD COLUMN id_user INT NULL AFTER id_keluhan");
    }
    if (!in_array('tanggapan', $initCols, true)) {
        $pdo->exec("ALTER TABLE keluhan ADD COLUMN tanggapan TEXT NULL");
    }
} catch (Throwable $e) {
}

// Ambil daftar nomor kamar dari tabel `kamar` untuk pilihan di form
$daftarKamar = [];
try {
    $daftarKamar = $pdo->query("SELECT id_kamar, no_kamar FROM kamar ORDER BY no_kamar ASC")->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) {
    $daftarKamar = [];
}

// Cari nomor kamar otomatis jika penghuni sudah punya booking atau kontrak aktif
$kamarDefault = '';
if (isLoggedIn()) {
    try {
        if ($idUser > 0) {
            $stmtBk = $pdo->prepare("
                SELECT k.no_kamar 
                FROM booking b 
                JOIN kamar k ON b.id_kamar = k.id_kamar 
                WHERE b.id_user = ? 
                ORDER BY b.id_booking DESC LIMIT 1
            ");
            $stmtBk->execute([$idUser]);
            $kamarDefault = (string) ($stmtBk->fetchColumn() ?: '');
        }
        if ($kamarDefault === '' && $namaUser !== '') {
            $stmtBk2 = $pdo->prepare("
                SELECT k.no_kamar 
                FROM booking b 
                JOIN kamar k ON b.id_kamar = k.id_kamar 
                WHERE LOWER(TRIM(b.nama_pemesan)) = LOWER(?) 
                ORDER BY b.id_booking DESC LIMIT 1
            ");
            $stmtBk2->execute([$namaUser]);
            $kamarDefault = (string) ($stmtBk2->fetchColumn() ?: '');
        }
    } catch (Throwable $e) {
        $kamarDefault = '';
    }
}

// Helper mencari id_penyewa yang sudah ada di tabel `penyewa`
function findExistingPenyewaId(PDO $pdo, int $sessionPenyewaId, int $userId, string $namaPelapor): ?int {
    try {
        $hasPenyewa = (bool) $pdo->query("SHOW TABLES LIKE 'penyewa'")->fetchColumn();
        if (!$hasPenyewa) {
            return null;
        }

        $pCols     = $pdo->query("SHOW COLUMNS FROM penyewa")->fetchAll(PDO::FETCH_COLUMN);
        $pkPenyewa = in_array('id_penyewa', $pCols, true) ? 'id_penyewa' : ($pCols[0] ?? 'id_penyewa');

        if ($sessionPenyewaId > 0) {
            $stmt = $pdo->prepare("SELECT {$pkPenyewa} FROM penyewa WHERE {$pkPenyewa} = ? LIMIT 1");
            $stmt->execute([$sessionPenyewaId]);
            $found = $stmt->fetchColumn();
            if ($found) {
                return (int) $found;
            }
        }

        if ($userId > 0 && in_array('id_user', $pCols, true)) {
            $stmt = $pdo->prepare("SELECT {$pkPenyewa} FROM penyewa WHERE id_user = ? LIMIT 1");
            $stmt->execute([$userId]);
            $found = $stmt->fetchColumn();
            if ($found) {
                return (int) $found;
            }
        }

        if ($namaPelapor !== '') {
            foreach (['nama_lengkap', 'nama_penyewa', 'nama'] as $colNama) {
                if (in_array($colNama, $pCols, true)) {
                    $stmt = $pdo->prepare("SELECT {$pkPenyewa} FROM penyewa WHERE LOWER(TRIM({$colNama})) = LOWER(?) LIMIT 1");
                    $stmt->execute([$namaPelapor]);
                    $found = $stmt->fetchColumn();
                    if ($found) {
                        return (int) $found;
                    }
                }
            }
        }
    } catch (Throwable $e) {
        return null;
    }

    return null;
}

// Helper mencari atau menyiapkan id_penyewa yang valid dari tabel `penyewa` saat kirim keluhan
function resolveValidPenyewaId(PDO $pdo, int $sessionPenyewaId, int $userId, string $namaPelapor, string $noHp): ?int {
    $existing = findExistingPenyewaId($pdo, $sessionPenyewaId, $userId, $namaPelapor);
    if ($existing !== null && $existing > 0) {
        return $existing;
    }

    try {
        $hasPenyewa = (bool) $pdo->query("SHOW TABLES LIKE 'penyewa'")->fetchColumn();
        if (!$hasPenyewa) {
            return null;
        }

        $pColsMeta  = $pdo->query("SHOW COLUMNS FROM penyewa")->fetchAll(PDO::FETCH_ASSOC);
        $insPenyewa = [];

        foreach ($pColsMeta as $col) {
            $f     = $col['Field'];
            $extra = strtolower((string) ($col['Extra'] ?? ''));
            if (str_contains($extra, 'auto_increment')) {
                continue;
            }

            if ($f === 'id_user' && $userId > 0) {
                $insPenyewa[$f] = $userId;
            } elseif (in_array($f, ['nama_lengkap', 'nama_penyewa', 'nama'], true)) {
                $insPenyewa[$f] = $namaPelapor !== '' ? $namaPelapor : 'Penghuni';
            } elseif (in_array($f, ['no_hp', 'no_wa', 'telepon'], true)) {
                $insPenyewa[$f] = $noHp !== '' ? $noHp : '-';
            } elseif (in_array($f, ['no_hp_ortu', 'no_hp_wali'], true)) {
                $insPenyewa[$f] = '-';
            } elseif (in_array($f, ['no_ktp', 'nik'], true)) {
                $insPenyewa[$f] = 'KTP-' . time() . '-' . mt_rand(100, 999);
            } elseif ($f === 'foto_ktp') {
                $insPenyewa[$f] = 'default-ktp.jpg';
            } elseif ($f === 'jenis_penyewa') {
                $insPenyewa[$f] = 'tetap';
            } elseif (strtoupper((string) ($col['Null'] ?? 'YES')) === 'NO' && $col['Default'] === null) {
                $type = strtolower((string) ($col['Type'] ?? ''));
                if (str_contains($type, 'int') || str_contains($type, 'decimal')) {
                    $insPenyewa[$f] = 0;
                } elseif (str_contains($type, 'datetime') || str_contains($type, 'timestamp')) {
                    $insPenyewa[$f] = date('Y-m-d H:i:s');
                } elseif (str_contains($type, 'date')) {
                    $insPenyewa[$f] = date('Y-m-d');
                } else {
                    $insPenyewa[$f] = '-';
                }
            }
        }

        if (!empty($insPenyewa)) {
            $fList  = array_keys($insPenyewa);
            $pHold  = implode(', ', array_fill(0, count($fList), '?'));
            $stmtIn = $pdo->prepare("INSERT INTO penyewa (" . implode(', ', $fList) . ") VALUES ({$pHold})");
            $stmtIn->execute(array_values($insPenyewa));
            $newId  = (int) $pdo->lastInsertId();
            if ($newId > 0) {
                return $newId;
            }
        }
    } catch (Throwable $e) {
        return null;
    }

    return null;
}

if ($idPenyewa <= 0 && isLoggedIn()) {
    $foundOnLoad = findExistingPenyewaId($pdo, 0, $idUser, $namaUser);
    if ($foundOnLoad !== null && $foundOnLoad > 0) {
        $idPenyewa = $foundOnLoad;
    }
}

// Deteksi struktur kolom aktual tabel `keluhan`
$colsMeta    = [];
$keluhanCols = [];
try {
    $colsMeta = $pdo->query("SHOW COLUMNS FROM keluhan")->fetchAll(PDO::FETCH_ASSOC);
    foreach ($colsMeta as $c) {
        $keluhanCols[] = $c['Field'];
    }
} catch (Throwable $e) {
    $colsMeta    = [];
    $keluhanCols = [];
}

$pkCol = in_array('id_keluhan', $keluhanCols, true)
    ? 'id_keluhan'
    : (in_array('id', $keluhanCols, true) ? 'id' : ($keluhanCols[0] ?? 'id_keluhan'));

$submittedName = '';

// Proses Kirim Pengaduan Baru
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['kirim_keluhan'])) {
    $namaPelapor = trim((string) ($_POST['nama_pelapor'] ?? $namaUser));
    $noKamar     = trim((string) ($_POST['no_kamar'] ?? ''));
    $kategori    = trim((string) ($_POST['kategori'] ?? 'Fasilitas Kamar'));
    $judul       = trim((string) ($_POST['judul'] ?? ''));
    $deskripsi   = trim((string) ($_POST['deskripsi'] ?? ''));

    if ($namaPelapor === '' || $noKamar === '' || $judul === '' || $deskripsi === '') {
        $flash = ['type' => 'error', 'msg' => 'Nama pelapor, nomor kamar, judul keluhan, dan detail masalah wajib diisi.'];
    } elseif (empty($colsMeta)) {
        $flash = ['type' => 'error', 'msg' => 'Tabel keluhan belum tersedia di database.'];
    } else {
        try {
            // Cocokkan nomor kamar (toleran terhadap tanda hubung/spasi, misal K01 = K-01)
            $idKamarMatched = null;
            $normInputKamar = strtolower(preg_replace('/[^a-z0-9]/i', '', $noKamar));
            foreach ($daftarKamar as $km) {
                $normDbKamar = strtolower(preg_replace('/[^a-z0-9]/i', '', (string) $km['no_kamar']));
                if ($normDbKamar !== '' && $normDbKamar === $normInputKamar) {
                    $idKamarMatched = (int) $km['id_kamar'];
                    break;
                }
            }

            // Dapatkan id_penyewa yang valid agar terhubung ke akun penghuni
            $validPenyewaId = resolveValidPenyewaId($pdo, $idPenyewa, $idUser, $namaPelapor, $noHpUser);
            if ($validPenyewaId !== null && $validPenyewaId > 0) {
                $idPenyewa = $validPenyewaId;
            }

            $insertData = [];
            foreach ($colsMeta as $col) {
                $field    = $col['Field'];
                $extra    = strtolower((string) ($col['Extra'] ?? ''));
                $nullable = strtoupper((string) ($col['Null'] ?? 'YES')) === 'YES';

                if (str_contains($extra, 'auto_increment')) {
                    continue;
                }

                if ($field === 'id_user') {
                    $insertData[$field] = $idUser > 0 ? $idUser : null;
                } elseif ($field === 'id_penyewa') {
                    $insertData[$field] = $validPenyewaId;
                } elseif ($field === 'id_kamar') {
                    if ($idKamarMatched !== null) {
                        $insertData[$field] = $idKamarMatched;
                    } elseif ($nullable) {
                        $insertData[$field] = null;
                    } elseif (!empty($daftarKamar)) {
                        $insertData[$field] = (int) $daftarKamar[0]['id_kamar'];
                    }
                } elseif (in_array($field, ['nama_pelapor', 'nama_lengkap', 'nama'], true)) {
                    $insertData[$field] = $namaPelapor;
                } elseif (in_array($field, ['no_kamar', 'kamar'], true)) {
                    $insertData[$field] = $noKamar;
                } elseif ($field === 'kategori') {
                    $insertData[$field] = $kategori;
                } elseif (in_array($field, ['judul', 'subjek'], true)) {
                    $insertData[$field] = $judul;
                } elseif (in_array($field, ['deskripsi', 'isi_keluhan', 'keluhan', 'pesan', 'keterangan'], true)) {
                    $insertData[$field] = $deskripsi;
                } elseif ($field === 'status') {
                    $insertData[$field] = 'baru';
                } elseif (in_array($field, ['tanggal_lapor', 'tanggal', 'tgl_lapor', 'waktu', 'created_at'], true)) {
                    $type = strtolower((string) ($col['Type'] ?? ''));
                    $insertData[$field] = str_contains($type, 'datetime') || str_contains($type, 'timestamp')
                        ? date('Y-m-d H:i:s')
                        : date('Y-m-d');
                } elseif (!$nullable && $col['Default'] === null) {
                    $type = strtolower((string) ($col['Type'] ?? ''));
                    if (str_contains($type, 'int') || str_contains($type, 'decimal')) {
                        $insertData[$field] = 0;
                    } elseif (str_contains($type, 'datetime') || str_contains($type, 'timestamp')) {
                        $insertData[$field] = date('Y-m-d H:i:s');
                    } elseif (str_contains($type, 'date')) {
                        $insertData[$field] = date('Y-m-d');
                    } else {
                        $insertData[$field] = '-';
                    }
                }
            }

            $fieldsList   = array_keys($insertData);
            $placeholders = implode(', ', array_fill(0, count($fieldsList), '?'));
            $sqlInsert    = "INSERT INTO keluhan (" . implode(', ', $fieldsList) . ") VALUES ({$placeholders})";
            $stmtIns      = $pdo->prepare($sqlInsert);
            $stmtIns->execute(array_values($insertData));

            $submittedName = $namaPelapor;
            $flash = ['type' => 'success', 'msg' => 'Laporan pengaduan berhasil dikirim! Anda dapat langsung memantau statusnya pada tabel riwayat di bawah atau di Dashboard Saya.'];
        } catch (Throwable $e) {
            $flash = ['type' => 'error', 'msg' => 'Gagal mengirim pengaduan: ' . $e->getMessage()];
        }
    }
}

// Ambil Riwayat Pengaduan milik penghuni
$riwayatKeluhan = [];
if (!empty($keluhanCols) && isLoggedIn()) {
    try {
        $whereParts = [];
        $params     = [];

        if (in_array('id_user', $keluhanCols, true) && $idUser > 0) {
            $whereParts[] = "id_user = ?";
            $params[]     = $idUser;
        }
        if (in_array('id_penyewa', $keluhanCols, true) && $idPenyewa > 0) {
            $whereParts[] = "id_penyewa = ?";
            $params[]     = $idPenyewa;
        }

        $searchNames = array_values(array_unique(array_filter([$namaUser, $submittedName])));
        foreach ($searchNames as $sName) {
            foreach (['nama_pelapor', 'nama_lengkap', 'nama'] as $colNama) {
                if (in_array($colNama, $keluhanCols, true)) {
                    $whereParts[] = "LOWER(TRIM({$colNama})) = LOWER(?)";
                    $params[]     = $sName;
                }
            }
        }

        if (!empty($whereParts)) {
            $sqlHistory = "SELECT * FROM keluhan WHERE (" . implode(' OR ', $whereParts) . ") ORDER BY {$pkCol} DESC";
            $stmtHist   = $pdo->prepare($sqlHistory);
            $stmtHist->execute($params);
            $riwayatKeluhan = $stmtHist->fetchAll(PDO::FETCH_ASSOC);
        }
    } catch (Throwable $e) {
        $riwayatKeluhan = [];
    }
}
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Pengaduan Fasilitas | Kost Indah Putri</title>

    <link rel="stylesheet" href="assets/css/style.css">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link href="https://fonts.googleapis.com/css2?family=DM+Sans:wght@400;500;600;700&family=Manrope:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css">

    <style>
        html { scroll-behavior: smooth; }
        .page-container {
            max-width: 1140px;
            margin: 45px auto 80px;
            padding: 0 24px;
        }
        .form-card {
            max-width: 720px;
            margin: 32px auto 0;
            background: #FFFFFF;
            border-radius: 30px;
            padding: 36px;
            border: 1px solid rgba(0, 0, 0, 0.05);
            box-shadow: 0 14px 35px rgba(0, 0, 0, 0.04);
        }
        .history-card {
            background: #FFFFFF;
            border-radius: 28px;
            padding: 32px;
            margin-top: 38px;
            border: 1px solid rgba(0, 0, 0, 0.05);
            box-shadow: 0 12px 30px rgba(0, 0, 0, 0.03);
            overflow-x: auto;
        }
        .form-label {
            display: block;
            font-size: 13.5px;
            font-weight: 700;
            color: #1E293B;
            margin-bottom: 6px;
        }
        .form-input {
            width: 100%;
            padding: 13px 15px;
            border: 1.5px solid #E2E8F0;
            border-radius: 14px;
            font-family: inherit;
            font-size: 14px;
            box-sizing: border-box;
            margin-bottom: 16px;
            background: #FAFAFA;
        }
        .form-input:focus {
            outline: none;
            border-color: #1A362D;
            background: #FFFFFF;
        }
        .form-row-2 {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 16px;
        }
        .badge-pill {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            padding: 5px 12px;
            border-radius: 999px;
            font-size: 12px;
            font-weight: 700;
        }
        .st-baru     { background: #FEF3C7; color: #92400E; }
        .st-diproses { background: #DBEAFE; color: #1E40AF; }
        .st-selesai  { background: #DCFCE7; color: #166534; }
        @media (max-width: 680px) {
            .form-row-2 { grid-template-columns: 1fr; }
            .form-card  { padding: 26px 20px; }
        }
    </style>
</head>
<body>

<nav class="navbar">
    <a href="index.php" class="logo">
        <span class="logo-icon"><i class="fa-solid fa-house"></i></span>
        Kost<span>Indah.</span>
    </a>

    <div class="nav-menu">
        <a href="index.php#home">Home</a>
        <a href="index.php#explore">Tipe Kamar</a>
        <a href="index.php#simulasi-tarif">Tarif &amp; Aturan</a>
        <a href="index.php#cara-booking">Cara Booking</a>
        <a href="pengaduan.php" style="font-weight:700;color:#1A362D;">Pengaduan</a>
        <a href="index.php#lokasi">Lokasi</a>
    </div>

    <div class="nav-actions" style="display:flex;align-items:center;gap:12px;">
        <?php if (isLoggedIn()): ?>
            <a href="<?= isAdmin() ? 'admin/dashboard.php' : 'tenant/dashboard.php' ?>" class="btn-outline">
                Dashboard
            </a>
            <a href="logout.php" class="btn-primary">
                Logout <i class="fa-solid fa-right-from-bracket"></i>
            </a>
        <?php else: ?>
            <a href="login.php" class="login-link">Login</a>
            <a href="register.php" class="btn-primary">
                Daftar Penghuni <i class="fa-solid fa-arrow-right"></i>
            </a>
        <?php endif; ?>
    </div>

    <button class="menu-toggle" id="menuToggle">
        <i class="fa-solid fa-bars"></i>
    </button>
</nav>

<div class="page-container">
    <div style="text-align:center;max-width:650px;margin:0 auto;">
        <span class="section-tag">LAYANAN PERAWATAN KOST INDAH</span>
        <h1 style="font-family:'Manrope',sans-serif;font-size:clamp(30px,4vw,42px);font-weight:800;margin:10px 0 12px;">
            Pengaduan <span style="color:#8EC5B4;">Fasilitas.</span>
        </h1>
        <p style="color:#64748B;font-size:15px;line-height:1.65;margin:0;">
            Laporkan kendala fasilitas kamar (kasur, bantal, lemari), jaringan WiFi, 2 kamar mandi luar, 3 WC, atau 2 dapur umum agar segera ditangani pemilik kost.
        </p>
    </div>

    <div class="form-card">
        <?php if ($flash): ?>
            <div style="
                padding:15px 18px;
                border-radius:16px;
                margin-bottom:20px;
                font-size:14px;
                font-weight:600;
                background:<?= $flash['type'] === 'success' ? '#DCFCE7' : '#FEE2E2' ?>;
                color:<?= $flash['type'] === 'success' ? '#166534' : '#991B1B' ?>;
            ">
                <i class="fa-solid <?= $flash['type'] === 'success' ? 'fa-circle-check' : 'fa-circle-exclamation' ?>"></i>
                <?= e($flash['msg']) ?>
            </div>
        <?php endif; ?>

        <form method="POST">
            <div class="form-row-2">
                <div>
                    <label class="form-label">Nama Penghuni</label>
                    <input type="text" name="nama_pelapor" class="form-input" placeholder="Masukkan nama lengkap" value="<?= e($flash && $flash['type'] === 'success' ? $namaUser : ($_POST['nama_pelapor'] ?? $namaUser)) ?>" required>
                </div>

                <div>
                    <label class="form-label">Nomor Kamar / Area</label>
                    <?php if (!empty($daftarKamar)): ?>
                        <input type="text" name="no_kamar" list="listKamarKost" class="form-input" placeholder="Pilih atau ketik (misal: K01)" value="<?= e($flash && $flash['type'] === 'success' ? $kamarDefault : ($_POST['no_kamar'] ?? $kamarDefault)) ?>" required>
                        <datalist id="listKamarKost">
                            <?php foreach ($daftarKamar as $km): ?>
                                <option value="<?= e($km['no_kamar']) ?>">
                            <?php endforeach; ?>
                            <option value="Kamar Mandi Luar">
                            <option value="Dapur Umum">
                        </datalist>
                    <?php else: ?>
                        <input type="text" name="no_kamar" class="form-input" placeholder="Contoh: K01 / Kamar Mandi Luar" value="<?= e($flash && $flash['type'] === 'success' ? $kamarDefault : ($_POST['no_kamar'] ?? $kamarDefault)) ?>" required>
                    <?php endif; ?>
                </div>
            </div>

            <div class="form-row-2">
                <div>
                    <label class="form-label">Kategori Keluhan</label>
                    <select name="kategori" class="form-input">
                        <option value="Air & Keran">Air &amp; Keran</option>
                        <option value="Listrik & Lampu">Listrik &amp; Lampu</option>
                        <option value="Jaringan WiFi">Jaringan WiFi</option>
                        <option value="Kamar Mandi Luar & WC">Kamar Mandi Luar &amp; WC</option>
                        <option value="Dapur Umum">Dapur Umum</option>
                        <option value="Fasilitas Kamar">Fasilitas Kamar (Kasur / Bantal / Lemari)</option>
                        <option value="Kebersihan & Lainnya">Kebersihan &amp; Lainnya</option>
                    </select>
                </div>

                <div>
                    <label class="form-label">Judul Singkat Keluhan</label>
                    <input type="text" name="judul" class="form-input" placeholder="Contoh: Lampu kamar mati / WiFi lambat" required>
                </div>
            </div>

            <label class="form-label">Detail Masalah</label>
            <textarea name="deskripsi" rows="4" class="form-input" placeholder="Jelaskan kondisi kerusakan atau lokasi fasilitas yang perlu diperbaiki..." required></textarea>

            <button type="submit" name="kirim_keluhan" class="btn-primary" style="width:100%;justify-content:center;padding:15px;">
                <i class="fa-solid fa-paper-plane"></i> Kirim Laporan Keluhan
            </button>
        </form>
    </div>

    <div class="history-card">
        <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:12px;margin-bottom:18px;">
            <div>
                <h3 style="font-family:'Manrope',sans-serif;margin:0;font-size:21px;">Riwayat Pengaduan Anda</h3>
                <small style="color:#64748B;">Pantau status penanganan dan tanggapan langsung dari Pemilik Kost Indah.</small>
            </div>
            <div style="display:flex;gap:10px;flex-wrap:wrap;">
                <?php if (isLoggedIn() && !isAdmin()): ?>
                    <a href="tenant/dashboard.php" class="btn-primary" style="font-size:13px;">
                        <i class="fa-solid fa-gauge"></i> Lihat di Dashboard Saya
                    </a>
                <?php endif; ?>
                <a href="https://wa.me/<?= $waOwner ?>?text=<?= rawurlencode('Halo Pemilik Kost Indah Sebayan, saya ingin mengonfirmasi laporan keluhan fasilitas kost.') ?>" target="_blank" rel="noopener noreferrer" class="btn-outline" style="font-size:13px;">
                    <i class="fa-brands fa-whatsapp"></i> Hubungi Pengelola
                </a>
            </div>
        </div>

        <table style="width:100%;border-collapse:collapse;min-width:680px;">
            <thead>
                <tr style="background:#F5F5F0;">
                    <th style="padding:13px;text-align:left;">Kamar / Area</th>
                    <th style="padding:13px;text-align:left;">Kategori</th>
                    <th style="padding:13px;text-align:left;">Detail Keluhan</th>
                    <th style="padding:13px;text-align:left;">Status</th>
                    <th style="padding:13px;text-align:left;">Tanggapan Pengelola</th>
                </tr>
            </thead>
            <tbody>
                <?php if (!isLoggedIn()): ?>
                    <tr>
                        <td colspan="5" style="padding:24px;text-align:center;color:#64748B;">
                            Silakan <a href="login.php" style="font-weight:700;color:#1A362D;text-decoration:underline;">login</a> untuk melihat riwayat pengaduan akun Anda.
                        </td>
                    </tr>
                <?php elseif (empty($riwayatKeluhan)): ?>
                    <tr>
                        <td colspan="5" style="padding:24px;text-align:center;color:#64748B;">
                            Belum ada riwayat pengaduan fasilitas dari akun <strong><?= e($namaUser) ?></strong>.
                        </td>
                    </tr>
                <?php else: ?>
                    <?php foreach ($riwayatKeluhan as $klh): ?>
                        <?php
                            $st = strtolower(trim((string) ($klh['status'] ?? 'baru')));
                            $badgeClass = $st === 'selesai' ? 'st-selesai' : ($st === 'diproses' ? 'st-diproses' : 'st-baru');
                            $labelSt    = $st === 'selesai' ? 'Sudah Dikonfirmasi Selesai' : ($st === 'diproses' ? 'Sedang Diproses' : 'Menunggu Konfirmasi');
                            $isi        = $klh['deskripsi'] ?? $klh['isi_keluhan'] ?? $klh['keluhan'] ?? $klh['pesan'] ?? '-';
                            $balasan    = trim((string) ($klh['tanggapan'] ?? $klh['balasan'] ?? $klh['respon'] ?? $klh['catatan_admin'] ?? ''));
                        ?>
                        <tr>
                            <td style="padding:13px;border-bottom:1px solid #eee;font-weight:700;">
                                <?= e($klh['no_kamar'] ?? '-') ?>
                            </td>
                            <td style="padding:13px;border-bottom:1px solid #eee;">
                                <?= e($klh['kategori'] ?? 'Fasilitas') ?>
                            </td>
                            <td style="padding:13px;border-bottom:1px solid #eee;">
                                <?php if (!empty($klh['judul'])): ?>
                                    <strong><?= e($klh['judul']) ?></strong><br>
                                <?php endif; ?>
                                <small style="color:#475569;"><?= e($isi) ?></small>
                            </td>
                            <td style="padding:13px;border-bottom:1px solid #eee;">
                                <span class="badge-pill <?= $badgeClass ?>"><?= e($labelSt) ?></span>
                            </td>
                            <td style="padding:13px;border-bottom:1px solid #eee;color:#334155;">
                                <?= $balasan !== '' ? e($balasan) : 'Menunggu pemeriksaan pemilik kost' ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<footer class="footer">
    <div class="footer-top">
        <a href="index.php" class="logo footer-logo">
            <span class="logo-icon"><i class="fa-solid fa-house"></i></span>
            Kost<span>Indah.</span>
        </a>
        <p>Jalan Dusun Sebayan, RT 005/RW 003, Sebayan, Kabupaten Sambas, Kalimantan Barat 79411</p>
    </div>

    <div class="footer-bottom">
        <p>&copy; <?= date('Y') ?> Kost Putri Indah Sebayan. All rights reserved.</p>
        <div class="footer-social">
            <a href="https://wa.me/<?= $waOwner ?>" target="_blank" rel="noopener noreferrer" aria-label="WhatsApp">
                <i class="fa-brands fa-whatsapp"></i>
            </a>
        </div>
    </div>
</footer>

<script src="assets/js/app.js"></script>
</body>
</html>