<?php
require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/config/functions.php';

cekBookingKedaluwarsa($pdo);

$id = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT);

if (!$id) {
    header("Location: index.php");
    exit;
}

// Ambil detail kamar dari tabel `kamar` + `tipe_kamar` + hitung penghuni aktif dari `kontrak_sewa`
$stmt = $pdo->prepare("
    SELECT 
        k.id_kamar,
        k.no_kamar,
        k.kapasitas,
        k.status,
        t.nama_tipe,
        t.fasilitas,
        IFNULL((
            SELECT SUM(ks.jumlah_orang)
            FROM kontrak_sewa ks
            WHERE ks.id_kamar = k.id_kamar AND ks.status = 'aktif'
        ), 0) AS penghuni_aktif
    FROM kamar k
    LEFT JOIN tipe_kamar t ON k.id_tipe = t.id_tipe
    WHERE k.id_kamar = ?
");
$stmt->execute([$id]);
$room = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$room) {
    header("Location: index.php");
    exit;
}

// Ambil master harga dari tabel `tarif`
$tarifRows     = $pdo->query("SELECT kode, nilai FROM tarif")->fetchAll(PDO::FETCH_KEY_PAIR);
$tarifHarian   = (float) ($tarifRows['SEWA_HARIAN'] ?? 50000);
$tarifMingguan = (float) ($tarifRows['SEWA_MINGGUAN'] ?? 200000);
$tarifBulanan  = (float) ($tarifRows['SEWA_BULANAN'] ?? 400000);
$tarifTahunan  = (float) ($tarifRows['SEWA_TAHUNAN'] ?? 4800000);
$tarifWifi     = (float) ($tarifRows['WIFI_BULANAN'] ?? 20000);

// Hitung okupansi & sisa slot
$terisi    = (int) $room['penghuni_aktif'];
$kapasitas = max(1, (int) $room['kapasitas']);
$sisaSlot  = max(0, $kapasitas - $terisi);
$canBook   = in_array($room['status'], ['kosong', 'terisi_sebagian'], true) && $sisaSlot > 0;

// Penamaan tipe kamar berdasarkan jumlah kasur
$is1Kasur      = ($kapasitas === 1 || stripos($room['nama_tipe'] ?? '', '1') !== false);
$namaTipeKamar = $is1Kasur ? 'Tipe Kamar 1 Kasur' : 'Tipe Kamar 2 Kasur';
$fotoKamar     = $is1Kasur ? 'assets/img/kamar-1-kasur.jpeg' : 'assets/img/kamar-2-kasur.jpeg';

// Pemetaan label & warna badge status kamar
$statusLabel = ucfirst($room['status']);
$statusStyle = 'background:#FEE2E2;color:#991B1B;';

if ($room['status'] === 'kosong') {
    $statusLabel = 'Tersedia (Kosong)';
    $statusStyle = 'background:#DCFCE7;color:#166534;';
} elseif ($room['status'] === 'terisi_sebagian') {
    $statusLabel = 'Tersedia 1 Slot';
    $statusStyle = 'background:#DBEAFE;color:#1E40AF;';
} elseif ($room['status'] === 'dibooking') {
    $statusLabel = 'Sedang Dibooking';
    $statusStyle = 'background:#FEF3C7;color:#92400E;';
} elseif ($room['status'] === 'penuh') {
    $statusLabel = 'Penuh (2/2)';
    $statusStyle = 'background:#FEE2E2;color:#991B1B;';
} elseif ($room['status'] === 'perbaikan') {
    $statusLabel = 'Dalam Perbaikan';
    $statusStyle = 'background:#F1F5F9;color:#475569;';
}

// Gabungkan fasilitas standar Kost Indah + fasilitas dari `tipe_kamar`
$fasilitasDb   = array_filter(array_map('trim', explode(',', $room['fasilitas'] ?? '')));
$fasilitasList = array_unique(array_merge(
    ['Khusus Putri', 'Non-AC', '2 Kamar Mandi Luar', '3 WC', '2 Dapur Umum', 'WiFi'],
    $fasilitasDb
));

// Data khusus Owner/Admin: siapa penghuni aktif di kamar ini
$penghuniKamar = [];
if (isAdmin()) {
    try {
        $stmtPenghuni = $pdo->prepare("
            SELECT p.*, ks.jenis_periode, ks.tgl_mulai, ks.tgl_selesai, ks.jumlah_orang
            FROM kontrak_sewa ks
            JOIN penyewa p ON ks.id_penyewa = p.id_penyewa
            WHERE ks.id_kamar = ? AND ks.status = 'aktif'
        ");
        $stmtPenghuni->execute([$id]);
        $penghuniKamar = $stmtPenghuni->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
        $penghuniKamar = [];
    }
}

$waOwner = '6281254690655';
$pesanWa = rawurlencode("Halo Pemilik Kost Indah Sebayan, saya tertarik untuk booking {$namaTipeKamar} (Unit {$room['no_kamar']}). Apakah masih tersedia?");
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= e($namaTipeKamar) ?> (Unit <?= e($room['no_kamar']) ?>) | Kost Putri Indah</title>

    <link rel="stylesheet" href="assets/css/style.css">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css">
    <link href="https://fonts.googleapis.com/css2?family=DM+Sans:wght@400;500;600;700&family=Manrope:wght@400;500;600;700;800&display=swap" rel="stylesheet">

    <style>
        .detail-container {
            max-width: 920px;
            margin: 0 auto;
            background: #FFFFFF;
            padding: 30px;
            border-radius: 30px;
            box-shadow: var(--shadow, 0 15px 35px rgba(0, 0, 0, 0.05));
        }
        .detail-cover {
            width: 100%;
            height: 430px;
            object-fit: cover;
            border-radius: 22px;
            display: block;
        }
        @media (max-width: 640px) {
            .detail-cover { height: 260px; }
            .detail-container { padding: 20px; }
        }
        .detail-badge {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            padding: 6px 14px;
            border-radius: 999px;
            font-size: 13px;
            font-weight: 700;
        }
        .facility-chips {
            display: flex;
            flex-wrap: wrap;
            gap: 8px;
            margin-top: 10px;
        }
        .facility-chip {
            background: #F5F5F0;
            color: #1E293B;
            padding: 7px 14px;
            border-radius: 12px;
            font-size: 13px;
            font-weight: 600;
            display: inline-flex;
            align-items: center;
            gap: 6px;
        }
        .detail-meta-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(200px, 1fr));
            gap: 16px;
            background: #F9F9F6;
            padding: 18px 20px;
            border-radius: 18px;
            margin-top: 24px;
        }
        .tarif-table {
            width: 100%;
            border-collapse: collapse;
            margin-top: 12px;
            font-size: 14px;
            background: #F8FAFC;
            border-radius: 16px;
            overflow: hidden;
        }
        .tarif-table th, .tarif-table td {
            padding: 12px 16px;
            border-bottom: 1px solid #E2E8F0;
            text-align: left;
        }
        .tarif-table th {
            background: #E6F4EF;
            color: #1A362D;
            font-weight: 700;
            font-size: 13px;
        }
        .tarif-table tr:last-child td {
            border-bottom: none;
        }
        .owner-info-box {
            margin-top: 24px;
            background: #F0FDF4;
            border: 1.5px solid #8EC5B4;
            border-radius: 18px;
            padding: 18px 20px;
        }
    </style>
</head>
<body>

<nav class="navbar">
    <a href="index.php" class="logo">
        <span class="logo-icon">
            <i class="fa-solid fa-house"></i>
        </span>
        Kost<span>Indah.</span>
    </a>

    <div class="nav-actions" style="display:flex;align-items:center;gap:12px;">
        <?php if (isLoggedIn()): ?>
            <a href="<?= isAdmin() ? 'admin/dashboard.php' : 'tenant/dashboard.php' ?>" class="btn-outline">Dashboard</a>
        <?php endif; ?>
        <a href="index.php#explore" class="btn-outline">
            <i class="fa-solid fa-arrow-left"></i> Kembali
        </a>
    </div>
</nav>

<section class="rooms-section" style="padding-top:50px;padding-bottom:80px;">

    <div class="room-header" style="max-width:920px;margin:0 auto 24px;">
        <div>
            <span class="section-tag">DETAIL UNIT KOST INDAH</span>
            <h2><?= e($namaTipeKamar) ?></h2>
        </div>
    </div>

    <div class="detail-container">

        <img
            src="<?= e($fotoKamar) ?>"
            alt="<?= e($namaTipeKamar) ?>"
            class="detail-cover"
        >

        <div style="padding-top:28px;">

            <div style="display:flex;justify-content:space-between;align-items:flex-start;flex-wrap:wrap;gap:14px;">
                <div>
                    <h2 style="margin:0;font-family:Manrope;font-size:30px;">
                        <?= e($namaTipeKamar) ?>
                        <span style="font-size:16px;font-weight:700;color:#64748B;">(Unit <?= e($room['no_kamar']) ?>)</span>
                    </h2>
                    <p style="margin-top:10px;color:#64748B;font-size:14px;display:flex;align-items:center;gap:8px;">
                        <i class="fa-solid fa-location-dot" style="color:#8EC5B4;"></i>
                        Jalan Dusun Sebayan, RT 005/RW 003, Sebayan, Kabupaten Sambas, Kalimantan Barat 79411
                    </p>
                </div>

                <div style="text-align:right;">
                    <h2 style="margin:0;font-family:Manrope;font-size:28px;color:#0F172A;">
                        <?= formatRupiah(!$is1Kasur && $terisi === 1 ? ($tarifBulanan / 2) + $tarifWifi : $tarifBulanan + $tarifWifi) ?>
                        <span style="font-size:14px;font-weight:500;color:#64748B;">
                            <?= !$is1Kasur && $terisi === 1 ? '/ org (berdua)' : '/ bulan (1 org)' ?>
                        </span>
                    </h2>
                    <?php if (!$is1Kasur): ?>
                        <small style="color:#166534;font-weight:600;">
                            <?= $terisi === 1 ? 'Sudah ada 1 penghuni, sisa 1 slot kosong' : 'Atau ' . formatRupiah(($tarifBulanan / 2) + $tarifWifi) . '/org jika berdua' ?>
                        </small>
                    <?php else: ?>
                        <small style="color:#166534;font-weight:600;">
                            Kapasitas khusus 1 penghuni (termasuk WiFi)
                        </small>
                    <?php endif; ?>
                </div>
            </div>

            <div class="detail-meta-grid">
                <div>
                    <span style="display:block;font-size:12px;color:#64748B;margin-bottom:4px;">Jenis Penghuni &amp; Tipe</span>
                    <strong style="font-size:15px;color:#0F172A;">
                        Khusus Putri • <?= e($namaTipeKamar) ?>
                    </strong>
                </div>

                <div>
                    <span style="display:block;font-size:12px;color:#64748B;margin-bottom:4px;">Kapasitas &amp; Okupansi</span>
                    <strong style="font-size:15px;color:#0F172A;">
                        <?= $terisi ?> / <?= $kapasitas ?> Orang (Sisa <?= $sisaSlot ?> slot)
                    </strong>
                </div>

                <div>
                    <span style="display:block;font-size:12px;color:#64748B;margin-bottom:6px;">Status Ketersediaan</span>
                    <span class="detail-badge" style="<?= $statusStyle ?>">
                        <?= e($statusLabel) ?>
                    </span>
                </div>
            </div>

            <div style="margin-top:24px;">
                <strong style="font-size:15px;color:#0F172A;">Fasilitas Kamar &amp; Umum:</strong>
                <div class="facility-chips">
                    <?php foreach ($fasilitasList as $fas): ?>
                        <span class="facility-chip">
                            <i class="fa-solid fa-check" style="color:#8EC5B4;"></i>
                            <?= e($fas) ?>
                        </span>
                    <?php endforeach; ?>
                </div>
            </div>

            <div style="margin-top:24px;">
                <strong style="font-size:15px;color:#0F172A;">Rincian Tarif Sewa (Sesuai Periode):</strong>
                <table class="tarif-table">
                    <thead>
                        <tr>
                            <th>Periode Sewa</th>
                            <th>1 Orang (Sendiri)</th>
                            <th>2 Orang (Berdua Sekamar)</th>
                            <th>Keterangan WiFi</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr>
                            <td><strong>Bulanan</strong></td>
                            <td><?= formatRupiah($tarifBulanan + $tarifWifi) ?> / bln</td>
                            <td><?= formatRupiah(($tarifBulanan / 2) + $tarifWifi) ?> / org / bln</td>
                            <td>Termasuk WiFi Rp20.000/org</td>
                        </tr>
                        <tr>
                            <td><strong>Semester (6 Bulan)</strong></td>
                            <td><?= formatRupiah($tarifBulanan * 6) ?></td>
                            <td><?= formatRupiah(($tarifBulanan * 6) / 2) ?> / org</td>
                            <td><strong style="color:#166534;">Gratis WiFi</strong></td>
                        </tr>
                        <tr>
                            <td><strong>Tahunan (12 Bulan)</strong></td>
                            <td><?= formatRupiah($tarifTahunan) ?></td>
                            <td><?= formatRupiah($tarifTahunan / 2) ?> / org</td>
                            <td><strong style="color:#166534;">Gratis WiFi</strong></td>
                        </tr>
                        <tr>
                            <td><strong>Mingguan</strong></td>
                            <td><?= formatRupiah($tarifMingguan) ?> / mgg</td>
                            <td><?= formatRupiah($tarifMingguan) ?> / kamar / mgg</td>
                            <td>Sudah termasuk WiFi</td>
                        </tr>
                        <tr>
                            <td><strong>Harian (CPNS/PPPK)</strong></td>
                            <td><?= formatRupiah($tarifHarian) ?> / hari</td>
                            <td><?= formatRupiah($tarifHarian) ?> / kamar / hari</td>
                            <td>Khusus tamu / tes CPNS &amp; PPPK</td>
                        </tr>
                    </tbody>
                </table>
            </div>

            <div style="margin-top:24px;">
                <strong style="font-size:15px;color:#0F172A;">Ketentuan &amp; Syarat Masuk:</strong>
                <p style="margin-top:8px;line-height:1.8;color:#475569;font-size:14.5px;">
                    Kamar putri bersih dan nyaman di lingkungan Sebayan, Sambas. Calon penghuni wajib menyerahkan <strong>Foto KTP</strong>, <strong>No. HP Penghuni</strong>, dan <strong>No. HP Orang Tua/Wali</strong> saat check-in. Pembayaran dilakukan di muka <strong>tanpa uang jaminan</strong>, dengan pengingat H-3 dan masa tenggang H+3 tanpa denda.
                </p>
            </div>

            <?php if (isAdmin()): ?>
                <div class="owner-info-box">
                    <strong style="color:#1A362D;font-size:14.5px;display:block;margin-bottom:8px;">
                        <i class="fa-solid fa-user-shield"></i> Info Penghuni Aktif <?= e($namaTipeKamar) ?> — Unit <?= e($room['no_kamar']) ?> (Khusus Owner/Admin)
                    </strong>
                    <?php if (!empty($penghuniKamar)): ?>
                        <ul style="margin:0;padding-left:18px;color:#1E293B;font-size:14px;line-height:1.7;">
                            <?php foreach ($penghuniKamar as $pk): ?>
                                <li>
                                    <strong><?= e($pk['nama'] ?? $pk['nama_lengkap'] ?? 'Penghuni') ?></strong> (<?= e($pk['no_hp'] ?? '-') ?>) —
                                    Paket <?= e(ucfirst($pk['jenis_periode'] ?? 'bulanan')) ?>, jatuh tempo <strong><?= date('d M Y', strtotime($pk['tgl_selesai'])) ?></strong>
                                </li>
                            <?php endforeach; ?>
                        </ul>
                    <?php else: ?>
                        <p style="margin:0;font-size:13.5px;color:#475569;">Belum ada kontrak aktif di kamar ini.</p>
                    <?php endif; ?>
                </div>
            <?php endif; ?>

            <div style="margin-top:32px;display:flex;gap:12px;flex-wrap:wrap;align-items:center;">
                <?php if ($canBook): ?>
                    <a
                        href="booking.php?room_id=<?= (int) $room['id_kamar'] ?>"
                        class="btn-primary"
                        style="display:inline-flex;align-items:center;gap:8px;"
                    >
                        <?= $room['status'] === 'terisi_sebagian' ? 'Booking Sisa 1 Slot' : 'Booking ' . e($namaTipeKamar) ?>
                        <i class="fa-solid fa-arrow-right"></i>
                    </a>
                <?php else: ?>
                    <button
                        type="button"
                        class="btn-outline"
                        disabled
                        style="opacity:0.6;cursor:not-allowed;"
                    >
                        <?= e($statusLabel) ?>
                    </button>
                <?php endif; ?>

                <a
                    href="https://wa.me/<?= $waOwner ?>?text=<?= $pesanWa ?>"
                    target="_blank"
                    rel="noopener noreferrer"
                    class="btn-outline"
                    style="display:inline-flex;align-items:center;gap:8px;"
                >
                    <i class="fa-brands fa-whatsapp" style="color:#16A34A;font-size:17px;"></i> Tanya Pemilik
                </a>

                <?php if (isAdmin()): ?>
                    <a href="admin/rooms.php" class="btn-outline">
                        <i class="fa-solid fa-pen-to-square"></i> Kelola Kamar di Admin
                    </a>
                <?php endif; ?>
            </div>

        </div>

    </div>

</section>

</body>
</html>