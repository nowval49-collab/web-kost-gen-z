<?php
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/functions.php';

requireLogin('../login.php');

if (isAdmin()) {
    header('Location: ../admin/keluhan.php');
    exit;
}

$user     = $_SESSION['user'] ?? [];
$idUser   = (int) ($user['id_user'] ?? $user['id'] ?? 0);
$namaUser = trim((string) ($user['nama_lengkap'] ?? $user['nama'] ?? 'Penghuni'));
$noHpUser = trim((string) ($user['no_hp'] ?? $user['no_wa'] ?? $user['telepon'] ?? ''));

$flash = null;

// Ambil nomor kamar aktif penghuni jika ada
$noKamarAktif = '';
try {
    $stmtKm = $pdo->prepare("
        SELECT k.no_kamar
        FROM kontrak_sewa ks
        LEFT JOIN kamar k ON ks.id_kamar = k.id_kamar
        LEFT JOIN penyewa p ON ks.id_penyewa = p.id_penyewa
        WHERE ks.status = 'aktif'
          AND LOWER(p.nama_lengkap) = LOWER(?)
        ORDER BY ks.id_kontrak DESC
        LIMIT 1
    ");
    $stmtKm->execute([$namaUser]);
    $noKamarAktif = (string) ($stmtKm->fetchColumn() ?: '');
} catch (Throwable $e) {
    $noKamarAktif = '';
}

// Deteksi struktur kolom tabel `keluhan`
$klColsMeta = [];
$klCols     = [];
try {
    $klColsMeta = $pdo->query("SHOW COLUMNS FROM keluhan")->fetchAll(PDO::FETCH_ASSOC);
    $klCols     = array_column($klColsMeta, 'Field');
} catch (Throwable $e) {
    $klColsMeta = [];
}

// Proses Kirim Keluhan Baru
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['kirim_keluhan'])) {
    $kategori  = trim((string) ($_POST['kategori'] ?? 'Fasilitas Kamar'));
    $noKamar   = trim((string) ($_POST['no_kamar'] ?? $noKamarAktif));
    $deskripsi = trim((string) ($_POST['deskripsi'] ?? ''));

    if ($deskripsi === '') {
        $flash = ['type' => 'error', 'msg' => 'Detail keluhan wajib diisi.'];
    } elseif (empty($klColsMeta)) {
        $flash = ['type' => 'error', 'msg' => 'Tabel keluhan belum tersedia di database.'];
    } else {
        try {
            $insertData = [];
            $nowStr     = date('Y-m-d H:i:s');

            foreach ($klColsMeta as $col) {
                $f        = $col['Field'];
                $extra    = strtolower((string) ($col['Extra'] ?? ''));
                $nullable = strtoupper((string) ($col['Null'] ?? 'YES')) === 'YES';

                if (str_contains($extra, 'auto_increment')) {
                    continue;
                }

                if ($f === 'id_user') {
                    $insertData[$f] = $idUser > 0 ? $idUser : null;
                } elseif (in_array($f, ['nama_pelapor', 'nama_penghuni', 'nama'], true)) {
                    $insertData[$f] = $namaUser;
                } elseif (in_array($f, ['no_hp', 'no_wa', 'telepon'], true)) {
                    $insertData[$f] = $noHpUser !== '' ? $noHpUser : '-';
                } elseif ($f === 'no_kamar') {
                    $insertData[$f] = $noKamar !== '' ? $noKamar : '-';
                } elseif ($f === 'kategori') {
                    $insertData[$f] = $kategori;
                } elseif (in_array($f, ['deskripsi', 'isi_keluhan', 'keluhan', 'pesan'], true)) {
                    $insertData[$f] = ($noKamar !== '' && !in_array('no_kamar', $klCols, true))
                        ? "[Kamar {$noKamar}] {$deskripsi}"
                        : $deskripsi;
                } elseif ($f === 'status') {
                    $insertData[$f] = 'baru';
                } elseif (in_array($f, ['tanggal', 'tgl_keluhan', 'created_at'], true)) {
                    $insertData[$f] = $nowStr;
                } elseif (!$nullable && $col['Default'] === null) {
                    $type = strtolower((string) ($col['Type'] ?? ''));
                    $insertData[$f] = (str_contains($type, 'int') || str_contains($type, 'decimal')) ? 0 : '-';
                }
            }

            $fields       = array_keys($insertData);
            $placeholders = implode(', ', array_fill(0, count($fields), '?'));
            $stmtIns      = $pdo->prepare("INSERT INTO keluhan (" . implode(', ', $fields) . ") VALUES ({$placeholders})");
            $stmtIns->execute(array_values($insertData));

            $flash = ['type' => 'success', 'msg' => 'Laporan keluhan berhasil dikirim ke pemilik kost.'];
        } catch (Throwable $e) {
            $flash = ['type' => 'error', 'msg' => 'Gagal mengirim keluhan: ' . $e->getMessage()];
        }
    }
}

// Ambil Riwayat Keluhan Penghuni
$daftarKeluhan = [];
if (!empty($klCols)) {
    try {
        $pkKeluhan = in_array('id_keluhan', $klCols, true) ? 'id_keluhan' : (in_array('id', $klCols, true) ? 'id' : $klCols[0]);
        $whereKl   = [];
        $paramsKl  = [];

        if (in_array('id_user', $klCols, true) && $idUser > 0) {
            $whereKl[]  = "id_user = ?";
            $paramsKl[] = $idUser;
        }
        foreach (['nama_pelapor', 'nama_penghuni', 'nama'] as $colP) {
            if (in_array($colP, $klCols, true) && $namaUser !== '') {
                $whereKl[]  = "LOWER({$colP}) = LOWER(?)";
                $paramsKl[] = $namaUser;
                break;
            }
        }

        if (!empty($whereKl)) {
            $stmtList = $pdo->prepare("SELECT * FROM keluhan WHERE " . implode(' OR ', $whereKl) . " ORDER BY {$pkKeluhan} DESC");
            $stmtList->execute($paramsKl);
            $daftarKeluhan = $stmtList->fetchAll(PDO::FETCH_ASSOC);
        }
    } catch (Throwable $e) {
        $daftarKeluhan = [];
    }
}
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Pengaduan Fasilitas | Kost Putri Indah</title>
    <link rel="stylesheet" href="../assets/css/style.css">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css">
    <link href="https://fonts.googleapis.com/css2?family=DM+Sans:wght@400;500;600;700&family=Manrope:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <style>
        .tenant-wrap { max-width: 1120px; margin: 40px auto 80px; padding: 0 24px; }
        .panel-card {
            background: #FFFFFF;
            border-radius: 26px;
            padding: 30px;
            margin-top: 24px;
            border: 1px solid rgba(0, 0, 0, 0.05);
            box-shadow: 0 12px 30px rgba(0, 0, 0, 0.03);
        }
        .form-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(220px, 1fr));
            gap: 14px;
        }
        .form-label {
            display: block;
            font-size: 13px;
            font-weight: 700;
            color: #1E293B;
            margin-bottom: 6px;
        }
        .form-input {
            width: 100%;
            padding: 12px 14px;
            border: 1.5px solid #CBD5E1;
            border-radius: 14px;
            font-family: inherit;
            font-size: 14px;
            box-sizing: border-box;
            margin-bottom: 14px;
        }
        .badge-pill {
            display: inline-block;
            padding: 5px 12px;
            border-radius: 999px;
            font-size: 12px;
            font-weight: 700;
        }
        .bg-green { background: #DCFCE7; color: #166534; }
        .bg-amber { background: #FEF3C7; color: #92400E; }
        .bg-blue  { background: #DBEAFE; color: #1E40AF; }
    </style>
</head>
<body>

<nav class="navbar">
    <a href="../index.php" class="logo">
        <span class="logo-icon"><i class="fa-solid fa-house"></i></span>
        Kost<span>Indah.</span>
    </a>

    <div class="nav-actions" style="display:flex;align-items:center;gap:14px;flex-wrap:wrap;">
        <a href="dashboard.php">Dashboard</a>
        <a href="contract.php">Kontrak Saya</a>
        <a href="payments.php">Pembayaran</a>
        <a href="complaints.php" style="font-weight:700;color:#1A362D;">Pengaduan</a>
        <a href="../logout.php" class="btn-outline">Logout</a>
    </div>
</nav>

<div class="tenant-wrap">
    <span class="section-tag">LAYANAN PERBAIKAN &amp; FASILITAS</span>
    <h1 style="font-family:Manrope;font-size:34px;font-weight:800;margin:8px 0 6px;">
        Pengaduan <span style="color:#8EC5B4;">Fasilitas.</span>
    </h1>
    <p style="color:#64748B;margin:0;">
        Laporkan kendala listrik, air/keran, WiFi, kamar mandi luar, atau dapur umum agar segera ditangani pengelola.
    </p>

    <?php if ($flash): ?>
        <div style="
            padding:14px 18px;border-radius:14px;margin-top:20px;font-weight:600;font-size:14px;
            background:<?= $flash['type'] === 'success' ? '#DCFCE7' : '#FEE2E2' ?>;
            color:<?= $flash['type'] === 'success' ? '#166534' : '#991B1B' ?>;
        ">
            <?= e($flash['msg']) ?>
        </div>
    <?php endif; ?>

    <!-- FORM BUAT LAPORAN KELUHAN -->
    <div class="panel-card" style="border-left:5px solid #1A362D;">
        <h3 style="font-family:Manrope;margin:0 0 16px;font-size:20px;">
            <i class="fa-solid fa-screwdriver-wrench" style="color:#1A362D;"></i> Buat Laporan Keluhan Baru
        </h3>

        <form method="POST">
            <div class="form-grid">
                <div>
                    <label class="form-label">Kategori Kerusakan / Keluhan</label>
                    <select name="kategori" class="form-input">
                        <option value="Air & Keran">Air &amp; Keran</option>
                        <option value="Listrik & Lampu">Listrik &amp; Lampu</option>
                        <option value="Jaringan WiFi">Jaringan WiFi</option>
                        <option value="Kamar Mandi Luar">Kamar Mandi Luar</option>
                        <option value="Dapur & Area Jemuran">Dapur &amp; Area Jemuran</option>
                        <option value="Fasilitas Kamar">Fasilitas Kamar (Kasur/Lemari/Pintu)</option>
                    </select>
                </div>
                <div>
                    <label class="form-label">Nomor Kamar / Lokasi</label>
                    <input type="text" name="no_kamar" class="form-input" value="<?= e($noKamarAktif) ?>" placeholder="Contoh: Kamar 03 / Dapur Umum">
                </div>
            </div>

            <label class="form-label">Detail Keluhan</label>
            <textarea name="deskripsi" rows="3" class="form-input" placeholder="Jelaskan kondisi kerusakan secara singkat agar cepat diperbaiki..." required></textarea>

            <button type="submit" name="kirim_keluhan" class="btn-primary" style="padding:12px 22px;">
                <i class="fa-solid fa-paper-plane"></i> Kirim Laporan Keluhan
            </button>
        </form>
    </div>

    <!-- RIWAYAT PENGADUAN -->
    <div class="panel-card" style="overflow-x:auto;">
        <h3 style="font-family:Manrope;margin:0 0 16px;font-size:20px;">Riwayat Laporan Saya</h3>

        <table style="width:100%;border-collapse:collapse;min-width:650px;">
            <thead>
                <tr style="background:#F5F5F0;">
                    <th style="padding:13px;text-align:left;">Kategori</th>
                    <th style="padding:13px;text-align:left;">Keluhan</th>
                    <th style="padding:13px;text-align:left;">Status</th>
                    <th style="padding:13px;text-align:left;">Tanggapan Pengelola</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($daftarKeluhan)): ?>
                    <tr>
                        <td colspan="4" style="padding:24px;text-align:center;color:#64748B;">
                            Belum ada laporan pengaduan fasilitas dari akun Anda.
                        </td>
                    </tr>
                <?php else: ?>
                    <?php foreach ($daftarKeluhan as $kl): ?>
                        <?php
                            $stKl = strtolower(trim($kl['status'] ?? 'baru'));
                            $bgKl = $stKl === 'selesai' ? 'bg-green' : ($stKl === 'diproses' ? 'bg-blue' : 'bg-amber');
                            $isi  = $kl['deskripsi'] ?? $kl['isi_keluhan'] ?? $kl['keluhan'] ?? $kl['pesan'] ?? '-';
                        ?>
                        <tr>
                            <td style="padding:13px;border-bottom:1px solid #eee;font-weight:700;">
                                <?= e($kl['kategori'] ?? 'Fasilitas') ?>
                            </td>
                            <td style="padding:13px;border-bottom:1px solid #eee;">
                                <?= e($isi) ?>
                            </td>
                            <td style="padding:13px;border-bottom:1px solid #eee;">
                                <span class="badge-pill <?= $bgKl ?>"><?= e(ucfirst($stKl)) ?></span>
                            </td>
                            <td style="padding:13px;border-bottom:1px solid #eee;color:#475569;">
                                <?= e($kl['tanggapan'] ?? $kl['balasan'] ?? 'Menunggu pemeriksaan pemilik kost') ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

</body>
</html>