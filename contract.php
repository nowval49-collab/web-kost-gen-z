<?php
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/functions.php';

requireLogin('../login.php');
cekBookingKedaluwarsa($pdo);
sinkronisasiTagihanOtomatis($pdo);

if (isAdmin()) {
    header('Location: ../admin/dashboard.php');
    exit;
}

$user      = $_SESSION['user'] ?? [];
$idUser    = (int) ($user['id_user'] ?? $user['id'] ?? 0);
$idPenyewa = (int) ($user['id_penyewa'] ?? 0);
$namaUser  = trim((string) ($user['nama_lengkap'] ?? $user['nama'] ?? 'Penghuni'));
$noHpUser  = trim((string) ($user['no_hp'] ?? $user['no_wa'] ?? $user['telepon'] ?? ''));
$waOwner   = '6281254690655';

$tableExists = function (string $tableName) use ($pdo): bool {
    try {
        return (bool) $pdo->query("SHOW TABLES LIKE " . $pdo->quote($tableName))->fetchColumn();
    } catch (Throwable $e) {
        return false;
    }
};

$semuaKontrak = [];
if ($tableExists('kontrak_sewa') && $tableExists('kamar')) {
    try {
        $kCols      = $pdo->query("SHOW COLUMNS FROM kontrak_sewa")->fetchAll(PDO::FETCH_COLUMN);
        $whereParts = [];
        $params     = [];

        if (in_array('id_user', $kCols, true) && $idUser > 0) {
            $whereParts[] = "ks.id_user = ?";
            $params[]     = $idUser;
        }
        if (in_array('id_penyewa', $kCols, true) && $idPenyewa > 0) {
            $whereParts[] = "ks.id_penyewa = ?";
            $params[]     = $idPenyewa;
        }

        $joinPenyewa = "";
        if ($tableExists('penyewa')) {
            $joinPenyewa = "LEFT JOIN penyewa p ON ks.id_penyewa = p.id_penyewa";
            $pCols       = $pdo->query("SHOW COLUMNS FROM penyewa")->fetchAll(PDO::FETCH_COLUMN);

            foreach (['nama_lengkap', 'nama_penyewa', 'nama'] as $colNamaP) {
                if (in_array($colNamaP, $pCols, true) && $namaUser !== '') {
                    $whereParts[] = "LOWER(p.{$colNamaP}) = LOWER(?)";
                    $params[]     = $namaUser;
                    break;
                }
            }
            foreach (['no_hp', 'no_wa', 'telepon'] as $colHpP) {
                if (in_array($colHpP, $pCols, true) && $noHpUser !== '') {
                    $whereParts[] = "p.{$colHpP} = ?";
                    $params[]     = $noHpUser;
                    break;
                }
            }
        }

        if (!empty($whereParts)) {
            $sql = "
                SELECT ks.*, k.no_kamar, k.kapasitas, t.nama_tipe, t.fasilitas
                FROM kontrak_sewa ks
                LEFT JOIN kamar k ON ks.id_kamar = k.id_kamar
                LEFT JOIN tipe_kamar t ON k.id_tipe = t.id_tipe
                {$joinPenyewa}
                WHERE (" . implode(' OR ', $whereParts) . ")
                ORDER BY ks.id_kontrak DESC
            ";
            $stmt = $pdo->prepare($sql);
            $stmt->execute($params);
            $semuaKontrak = $stmt->fetchAll(PDO::FETCH_ASSOC);
        }
    } catch (Throwable $e) {
        $semuaKontrak = [];
    }
}

$kontrakAktif = null;
foreach ($semuaKontrak as $ks) {
    if (strtolower((string) ($ks['status'] ?? '')) === 'aktif') {
        $kontrakAktif = $ks;
        break;
    }
}
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Kontrak Sewa Saya | Kost Putri Indah</title>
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
        .info-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(210px, 1fr));
            gap: 16px;
            margin-top: 20px;
        }
        .info-item {
            background: #F8FAFC;
            border: 1px solid #E2E8F0;
            border-radius: 16px;
            padding: 16px;
        }
        .info-item small {
            display: block;
            color: #64748B;
            font-size: 12px;
            margin-bottom: 4px;
        }
        .info-item strong {
            font-size: 16px;
            color: #0F172A;
            font-family: Manrope, sans-serif;
        }
        .rules-list {
            margin: 14px 0 0;
            padding-left: 20px;
            color: #334155;
            font-size: 14px;
            line-height: 1.8;
        }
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
        <a href="contract.php" style="font-weight:700;color:#1A362D;">Kontrak Saya</a>
        <a href="payments.php">Pembayaran</a>
        <a href="complaints.php">Pengaduan</a>
        <a href="../logout.php" class="btn-outline">Logout</a>
    </div>
</nav>

<div class="tenant-wrap">
    <span class="section-tag">INFORMASI HUNIAN &amp; MASA SEWA</span>
    <h1 style="font-family:Manrope;font-size:34px;font-weight:800;margin:8px 0 6px;">
        Kontrak <span style="color:#8EC5B4;">Sewa Saya.</span>
    </h1>
    <p style="color:#64748B;margin:0;">
        Rincian kamar yang ditempati, durasi paket sewa aktif, serta ketentuan tata tertib Kost Putri Indah Sebayan.
    </p>

    <?php if ($kontrakAktif): ?>
        <?php
            $sisaHari = !empty($kontrakAktif['tgl_selesai'])
                ? (int) floor((strtotime($kontrakAktif['tgl_selesai']) - strtotime(date('Y-m-d'))) / 86400)
                : 0;
        ?>
        <div class="panel-card" style="border-left:5px solid #1A362D;">
            <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:12px;">
                <div>
                    <span style="background:#DCFCE7;color:#166534;padding:5px 12px;border-radius:999px;font-size:12px;font-weight:700;">
                        <i class="fa-solid fa-circle-check"></i> Kontrak Aktif
                    </span>
                    <h2 style="font-family:Manrope;font-size:26px;margin:10px 0 2px;">
                        Kamar <?= e($kontrakAktif['no_kamar']) ?> (<?= ((int) ($kontrakAktif['kapasitas'] ?? 1)) === 1 ? '1 Kasur' : '2 Kasur' ?>)
                    </h2>
                    <small style="color:#64748B;">Jalan Dusun Sebayan, RT 005/RW 003, Sebayan, Sambas</small>
                </div>

                <div style="display:flex;gap:10px;flex-wrap:wrap;">
                    <a href="payments.php" class="btn-primary" style="font-size:13px;padding:11px 18px;">
                        <i class="fa-solid fa-wallet"></i> Bayar / Perpanjang Sewa
                    </a>
                    <a href="https://wa.me/<?= $waOwner ?>?text=<?= rawurlencode("Halo Pemilik Kost Indah Sebayan, saya {$namaUser} (Kamar {$kontrakAktif['no_kamar']}) ingin menanyakan perihal kontrak sewa saya.") ?>" target="_blank" rel="noopener noreferrer" class="btn-outline" style="font-size:13px;padding:11px 16px;">
                        <i class="fa-brands fa-whatsapp" style="color:#16A34A;"></i> Hubungi Pemilik
                    </a>
                </div>
            </div>

            <div class="info-grid">
                <div class="info-item">
                    <small>Nama Penghuni</small>
                    <strong><?= e($namaUser) ?></strong>
                </div>
                <div class="info-item">
                    <small>Paket Pembayaran</small>
                    <strong><?= e(ucfirst($kontrakAktif['jenis_periode'] ?? 'Bulanan')) ?> (<?= (int) ($kontrakAktif['jumlah_orang'] ?? 1) ?> Orang)</strong>
                </div>
                <div class="info-item">
                    <small>Tanggal Mulai Huni</small>
                    <strong><?= !empty($kontrakAktif['tgl_mulai']) ? date('d M Y', strtotime($kontrakAktif['tgl_mulai'])) : '-' ?></strong>
                </div>
                <div class="info-item">
                    <small>Jatuh Tempo Berikutnya</small>
                    <strong><?= !empty($kontrakAktif['tgl_selesai']) ? date('d M Y', strtotime($kontrakAktif['tgl_selesai'])) : '-' ?></strong>
                    <span style="display:block;font-size:12px;margin-top:3px;color:<?= $sisaHari <= 3 ? '#D97706' : '#16A34A' ?>;font-weight:700;">
                        <?= $sisaHari < 0 ? 'Lewat ' . abs($sisaHari) . ' hari' : "Sisa {$sisaHari} hari" ?>
                    </span>
                </div>
            </div>

            <?php if (!empty($kontrakAktif['fasilitas'])): ?>
                <div style="margin-top:18px;padding:14px 16px;background:#F0FDF4;border-radius:14px;font-size:13.5px;color:#166534;">
                    <strong>Fasilitas Unit:</strong> <?= e($kontrakAktif['fasilitas']) ?>
                </div>
            <?php endif; ?>
        </div>
    <?php else: ?>
        <div class="panel-card" style="text-align:center;padding:42px 24px;">
            <i class="fa-solid fa-file-contract" style="font-size:38px;color:#8EC5B4;margin-bottom:12px;"></i>
            <h3 style="font-family:Manrope;margin:0 0 8px;">Belum Ada Kontrak Sewa Aktif</h3>
            <p style="color:#64748B;font-size:14px;max-width:480px;margin:0 auto 20px;">
                Kontrak aktif akan muncul otomatis setelah pengajuan booking Anda dikonfirmasi dan check-in diverifikasi oleh pemilik kost.
            </p>
            <a href="../index.php#explore" class="btn-primary">Pilih Kamar Sekarang</a>
        </div>
    <?php endif; ?>

    <!-- KETENTUAN & TATA TERTIB KOST -->
    <div class="panel-card">
        <h3 style="font-family:Manrope;margin:0 0 4px;font-size:20px;">
            <i class="fa-solid fa-shield-heart" style="color:#1A362D;"></i> Ketentuan &amp; Tata Tertib Kost Putri Indah
        </h3>
        <ul class="rules-list">
            <li><strong>Khusus Putri:</strong> Tamu laki-laki dilarang masuk ke area kamar hunian maupun koridor dalam kost.</li>
            <li><strong>Jadwal Pembayaran:</strong> Pengingat tagihan dikirim otomatis pada <strong>H-3</strong> sebelum jatuh tempo dengan masa tenggang hingga <strong>H+3 tanpa denda</strong>.</li>
            <li><strong>Fasilitas Bersama:</strong> Harap menjaga kebersihan dapur umum, area jemuran, dan kamar mandi luar setelah digunakan.</li>
            <li><strong>Keamanan &amp; Ketertiban:</strong> Pintu gerbang utama dikunci pada malam hari demi keamanan seluruh penghuni.</li>
        </ul>
    </div>

    <!-- RIWAYAT KONTRAK SEBELUMNYA -->
    <?php if (count($semuaKontrak) > 1): ?>
        <div class="panel-card" style="overflow-x:auto;">
            <h3 style="font-family:Manrope;margin:0 0 14px;font-size:19px;">Riwayat Kontrak Hunian</h3>
            <table style="width:100%;border-collapse:collapse;min-width:600px;">
                <thead>
                    <tr style="background:#F5F5F0;">
                        <th style="padding:12px;text-align:left;">Kamar</th>
                        <th style="padding:12px;text-align:left;">Paket</th>
                        <th style="padding:12px;text-align:left;">Mulai</th>
                        <th style="padding:12px;text-align:left;">Selesai</th>
                        <th style="padding:12px;text-align:left;">Status</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($semuaKontrak as $item): ?>
                        <tr>
                            <td style="padding:12px;border-bottom:1px solid #eee;"><strong>Kamar <?= e($item['no_kamar']) ?></strong></td>
                            <td style="padding:12px;border-bottom:1px solid #eee;"><?= e(ucfirst($item['jenis_periode'] ?? 'Bulanan')) ?></td>
                            <td style="padding:12px;border-bottom:1px solid #eee;"><?= !empty($item['tgl_mulai']) ? date('d M Y', strtotime($item['tgl_mulai'])) : '-' ?></td>
                            <td style="padding:12px;border-bottom:1px solid #eee;"><?= !empty($item['tgl_selesai']) ? date('d M Y', strtotime($item['tgl_selesai'])) : '-' ?></td>
                            <td style="padding:12px;border-bottom:1px solid #eee;"><?= e(ucfirst($item['status'] ?? '-')) ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</div>

</body>
</html>