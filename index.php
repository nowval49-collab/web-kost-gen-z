<?php
require_once 'config/database.php';
require_once 'config/functions.php';

cekBookingKedaluwarsa($pdo);
if (function_exists('sinkronBookingDikonfirmasi')) {
    sinkronBookingDikonfirmasi($pdo);
}

// Deteksi nama kolom status pada tabel booking secara dinamis
$bCols = [];
try {
    $bCols = $pdo->query("SHOW COLUMNS FROM booking")->fetchAll(PDO::FETCH_COLUMN);
} catch (Throwable $e) {
    $bCols = [];
}
$stBookingCol = in_array('status_booking', $bCols, true)
    ? 'status_booking'
    : (in_array('status', $bCols, true) ? 'status' : 'status_booking');

// Kalibrasi otomatis komposisi 17 kamar: 9 unit (1 Kasur) & 8 unit (2 Kasur)
function kalibrasiKomposisi17Kamar(PDO $pdo, string $stBookingCol): void
{
    try {
        $rows = $pdo->query("SELECT id_kamar, kapasitas FROM kamar ORDER BY id_kamar ASC")->fetchAll(PDO::FETCH_ASSOC);
        if (count($rows) !== 17) {
            return;
        }

        $jml1 = 0;
        $jml2 = 0;
        foreach ($rows as $r) {
            if ((int) $r['kapasitas'] === 1) {
                $jml1++;
            } elseif ((int) $r['kapasitas'] === 2) {
                $jml2++;
            }
        }

        if ($jml1 === 9 && $jml2 === 8) {
            return;
        }

        $tipe1Id = null;
        $tipe2Id = null;
        try {
            $tipes = $pdo->query("SELECT id_tipe, nama_tipe FROM tipe_kamar")->fetchAll(PDO::FETCH_ASSOC);
            foreach ($tipes as $tp) {
                $nm = strtolower((string) $tp['nama_tipe']);
                if (str_contains($nm, '1') || str_contains($nm, 'single')) {
                    $tipe1Id = (int) $tp['id_tipe'];
                } elseif (str_contains($nm, '2') || str_contains($nm, 'double') || str_contains($nm, 'twin')) {
                    $tipe2Id = (int) $tp['id_tipe'];
                }
            }
        } catch (Throwable $e) {
        }

        $occupied1Ids = [];
        try {
            $occKs = $pdo->query("SELECT id_kamar FROM kontrak_sewa WHERE status = 'aktif' AND jumlah_orang = 1")->fetchAll(PDO::FETCH_COLUMN);
            $occBk = $pdo->query("SELECT id_kamar FROM booking WHERE LOWER({$stBookingCol}) IN ('menunggu', 'pending', 'sudah_bayar', 'dikonfirmasi', 'disetujui', 'approved') AND jumlah_orang = 1")->fetchAll(PDO::FETCH_COLUMN);
            $occupied1Ids = array_unique(array_map('intval', array_merge($occKs, $occBk)));
        } catch (Throwable $e) {
            $occupied1Ids = [];
        }

        $target1Kasur = [];
        foreach ($occupied1Ids as $oid) {
            if (count($target1Kasur) < 9) {
                $target1Kasur[] = $oid;
            }
        }
        foreach ($rows as $r) {
            $idKm = (int) $r['id_kamar'];
            if (count($target1Kasur) < 9 && !in_array($idKm, $target1Kasur, true)) {
                $target1Kasur[] = $idKm;
            }
        }

        foreach ($rows as $r) {
            $idKm = (int) $r['id_kamar'];
            if (in_array($idKm, $target1Kasur, true)) {
                if ($tipe1Id !== null) {
                    $pdo->prepare("UPDATE kamar SET kapasitas = 1, id_tipe = ? WHERE id_kamar = ?")->execute([$tipe1Id, $idKm]);
                } else {
                    $pdo->prepare("UPDATE kamar SET kapasitas = 1 WHERE id_kamar = ?")->execute([$idKm]);
                }
            } else {
                if ($tipe2Id !== null) {
                    $pdo->prepare("UPDATE kamar SET kapasitas = 2, id_tipe = ? WHERE id_kamar = ?")->execute([$tipe2Id, $idKm]);
                } else {
                    $pdo->prepare("UPDATE kamar SET kapasitas = 2 WHERE id_kamar = ?")->execute([$idKm]);
                }
            }
        }
    } catch (Throwable $e) {
    }
}

kalibrasiKomposisi17Kamar($pdo, $stBookingCol);

// Ambil seluruh data kamar beserta penghuni aktif & booking yang sedang berjalan
$sql = "
    SELECT 
        k.id_kamar,
        k.kapasitas,
        k.status,
        t.nama_tipe,
        IFNULL((
            SELECT SUM(ks.jumlah_orang)
            FROM kontrak_sewa ks
            WHERE ks.id_kamar = k.id_kamar AND ks.status = 'aktif'
        ), 0) AS penghuni_aktif,
        IFNULL((
            SELECT COUNT(*)
            FROM booking b
            WHERE b.id_kamar = k.id_kamar
              AND LOWER(b.{$stBookingCol}) IN ('menunggu', 'pending')
        ), 0) AS booking_menunggu,
        IFNULL((
            SELECT COUNT(*)
            FROM booking b
            WHERE b.id_kamar = k.id_kamar
              AND LOWER(b.{$stBookingCol}) IN ('sudah_bayar', 'dikonfirmasi', 'disetujui', 'approved')
        ), 0) AS booking_bayar
    FROM kamar k
    LEFT JOIN tipe_kamar t ON k.id_tipe = t.id_tipe
    ORDER BY k.id_kamar ASC
";
$allRooms = $pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC);

// Helper deteksi foto lokal di folder assets/img/
function cariFotoLokal(string $kataKunci, string $default): string {
    $daftarFile = glob(__DIR__ . '/assets/img/*.{jpg,jpeg,png,webp,JPG,JPEG,PNG,WEBP}', GLOB_BRACE);
    if (!empty($daftarFile)) {
        foreach ($daftarFile as $file) {
            if (stripos(basename($file), $kataKunci) !== false) {
                return 'assets/img/' . rawurlencode(basename($file));
            }
        }
    }
    return $default;
}

$fotoUtama  = cariFotoLokal('kost-indah-1', 'assets/img/kost-indah-1.jpeg');
$fotoKamar1 = cariFotoLokal('kamar-1-kasur', 'assets/img/kamar-1-kasur.jpeg');
$fotoKamar2 = cariFotoLokal('kamar-2-kasur', 'assets/img/kamar-2-kasur.jpeg');

// Pisahkan kamar ke dalam 2 kelompok: 1 Kasur (9 unit) dan 2 Kasur (8 unit)
$list1Kasur = [];
$list2Kasur = [];

foreach ($allRooms as $r) {
    if ((int) ($r['kapasitas'] ?? 2) === 1) {
        $list1Kasur[] = $r;
    } else {
        $list2Kasur[] = $r;
    }
}

// Susun daftar 17 unit kamar
$daftar17Kamar = [];

foreach ($list1Kasur as $idx => $item) {
    $nomor     = $idx + 1;
    $terisi    = (int) $item['penghuni_aktif'];
    $bkWait    = (int) $item['booking_menunggu'];
    $bkPaid    = (int) $item['booking_bayar'];
    $tersedia  = in_array($item['status'], ['kosong', 'terisi_sebagian'], true) && (1 - $terisi) > 0 && $bkWait === 0 && $bkPaid === 0;
    $statusKet = ($terisi > 0 || $bkPaid > 0) ? 'Sudah Terisi' : 'Sudah Dibooking';

    $daftar17Kamar[] = [
        'id_kamar'       => (int) $item['id_kamar'],
        'kode'           => '1_kasur',
        'badge_nomor'    => "Kamar 1 Kasur • #{$nomor}",
        'judul'          => 'Tipe Kamar 1 Kasur',
        'deskripsi'      => 'Kamar khusus putri lengkap dengan 1 kasur, bantal, lemari pakaian, WiFi, akses kamar mandi luar (2 kamar mandi & 3 WC), serta 2 dapur umum.',
        'gambar'         => $fotoKamar1,
        'fasilitas'      => ['1 Kasur', 'Bantal', 'Lemari', 'WiFi', 'KM Luar (2 KM & 3 WC)', '2 Dapur Umum'],
        'kapasitas_info' => '1 Kasur • Maks. 1 Orang',
        'harga'          => 420000,
        'satuan'         => '/ bln (termasuk WiFi)',
        'tersedia'       => $tersedia,
        'status_ket'     => $statusKet,
    ];
}

foreach ($list2Kasur as $idx => $item) {
    $nomor     = $idx + 1;
    $terisi    = (int) $item['penghuni_aktif'];
    $bkWait    = (int) $item['booking_menunggu'];
    $bkPaid    = (int) $item['booking_bayar'];
    $sisaSlot  = max(0, 2 - $terisi);
    $tersedia  = in_array($item['status'], ['kosong', 'terisi_sebagian'], true) && $sisaSlot > 0 && $bkWait === 0;
    $statusKet = ($terisi >= 2 || $bkPaid > 0) ? 'Sudah Terisi' : 'Sudah Dibooking';

    $kapInfo = $terisi === 1 && $tersedia
        ? '2 Kasur • Sisa 1 Slot (1/2 Terisi)'
        : '2 Kasur • Maks. 2 Orang';

    $daftar17Kamar[] = [
        'id_kamar'       => (int) $item['id_kamar'],
        'kode'           => '2_kasur',
        'badge_nomor'    => "Kamar 2 Kasur • #{$nomor}",
        'judul'          => 'Tipe Kamar 2 Kasur',
        'deskripsi'      => 'Kamar khusus putri lengkap dengan 2 kasur, 2 bantal, lemari pakaian, WiFi, akses kamar mandi luar (2 kamar mandi & 3 WC), serta 2 dapur umum.',
        'gambar'         => $fotoKamar2,
        'fasilitas'      => ['2 Kasur', '2 Bantal', 'Lemari', 'WiFi', 'KM Luar (2 KM & 3 WC)', '2 Dapur Umum'],
        'kapasitas_info' => $kapInfo,
        'harga'          => 220000,
        'satuan'         => '/ org (berdua) • Rp420rb sendiri',
        'tersedia'       => $tersedia,
        'status_ket'     => $statusKet,
    ];
}

// Hitung statistik ketersediaan per tipe
$totalUnit1      = count(array_filter($daftar17Kamar, fn($r) => $r['kode'] === '1_kasur'));
$tersediaUnit1   = count(array_filter($daftar17Kamar, fn($r) => $r['kode'] === '1_kasur' && $r['tersedia']));

$totalUnit2      = count(array_filter($daftar17Kamar, fn($r) => $r['kode'] === '2_kasur'));
$tersediaUnit2   = count(array_filter($daftar17Kamar, fn($r) => $r['kode'] === '2_kasur' && $r['tersedia']));

$totalKamar      = count($daftar17Kamar);
$availableRooms  = $tersediaUnit1 + $tersediaUnit2;
$rooms           = $daftar17Kamar;

$totalPenghuniAktif = (int) $pdo->query("SELECT IFNULL(SUM(jumlah_orang), 0) FROM kontrak_sewa WHERE status = 'aktif'")->fetchColumn();

$bookingPending = 0;
$keluhanBaru    = 0;
if (isAdmin()) {
    $bookingPending = (int) $pdo->query("SELECT COUNT(*) FROM booking WHERE LOWER({$stBookingCol}) IN ('menunggu', 'pending')")->fetchColumn();
    try {
        $keluhanBaru = (int) $pdo->query("SELECT COUNT(*) FROM keluhan WHERE status = 'baru'")->fetchColumn();
    } catch (Throwable $e) {
        $keluhanBaru = 0;
    }
}

$tarifRows     = $pdo->query("SELECT kode, nilai FROM tarif")->fetchAll(PDO::FETCH_KEY_PAIR);
$tarifHarian   = (float) ($tarifRows['SEWA_HARIAN'] ?? 50000);
$tarifMingguan = (float) ($tarifRows['SEWA_MINGGUAN'] ?? 200000);
$tarifBulanan  = (float) ($tarifRows['SEWA_BULANAN'] ?? 400000);
$tarifTahunan  = (float) ($tarifRows['SEWA_TAHUNAN'] ?? 4800000);
$tarifWifi     = (float) ($tarifRows['WIFI_BULANAN'] ?? 20000);

$waOwner    = '6281254690655';
$cssVersion = @filemtime(__DIR__ . '/assets/css/style.css') ?: time();
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>Kost Indah Putri | Sebayan, Sambas</title>

    <link rel="stylesheet" href="assets/css/style.css?v=<?= $cssVersion ?>">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link href="https://fonts.googleapis.com/css2?family=DM+Sans:wght@400;500;600;700&family=Manrope:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css">

    <style>
        html { scroll-behavior: smooth; }
        body { overflow-x: hidden; }

        /* Owner Quick Bar */
        .owner-bar {
            background: #1A362D;
            color: #FFFFFF;
            padding: 12px 7%;
            display: flex;
            justify-content: space-between;
            align-items: center;
            flex-wrap: wrap;
            gap: 12px;
            font-size: 13.5px;
        }
        .owner-bar-badges {
            display: flex;
            gap: 12px;
            flex-wrap: wrap;
            align-items: center;
        }
        .owner-pill {
            background: rgba(255, 255, 255, 0.12);
            padding: 5px 12px;
            border-radius: 999px;
            font-weight: 600;
        }
        .owner-bar a {
            background: #8EC5B4;
            color: #0F172A;
            padding: 6px 14px;
            border-radius: 999px;
            font-weight: 700;
            text-decoration: none;
            font-size: 12.5px;
        }

        /* Banner Hijau */
        .marquee {
            transform: none !important;
            width: 100% !important;
            margin: 0 0 60px !important;
            padding: 18px 0 !important;
        }

        /* Penyelarasan Container Semua Section */
        .rooms-section,
        .tarif-sim-section,
        .how-section,
        .location-section {
            padding: 0 7% !important;
            margin: 0 auto 75px !important;
            max-width: 100% !important;
        }

        /* Tab Cepat Unit */
        .quick-filter-tabs {
            display: flex;
            gap: 10px;
            flex-wrap: wrap;
            margin-bottom: 26px;
        }
        .quick-tab-btn {
            padding: 10px 18px;
            border-radius: 999px;
            border: 1.5px solid #CBD5E1;
            background: #FFFFFF;
            color: #1E293B;
            font-weight: 700;
            font-size: 13.5px;
            cursor: pointer;
            transition: .2s;
        }
        .quick-tab-btn.active,
        .quick-tab-btn:hover {
            background: #1A362D;
            color: #FFFFFF;
            border-color: #1A362D;
        }

        /* Grid Kartu Kamar */
        .rooms-17-grid {
            display: grid;
            grid-template-columns: repeat(3, 1fr);
            gap: 26px;
            width: 100%;
            align-items: stretch;
        }
        .rooms-17-grid .room-card {
            display: flex;
            flex-direction: column;
            height: 100%;
        }
        .rooms-17-grid .room-image {
            height: 225px;
        }
        .rooms-17-grid .room-info {
            padding: 20px 22px 22px;
            display: flex;
            flex-direction: column;
            flex: 1;
        }
        .rooms-17-grid .room-info h3 {
            font-size: 19px;
            margin-top: 12px;
        }
        .rooms-17-grid .room-description {
            font-size: 13px;
            margin-top: 8px;
        }
        .rooms-17-grid .facility-list {
            margin: 14px 0 18px;
            gap: 6px;
        }
        .rooms-17-grid .facility-tag {
            font-size: 11px;
            padding: 6px 10px;
        }
        .rooms-17-grid .room-bottom {
            margin-top: auto;
            padding-top: 15px;
        }
        .rooms-17-grid .room-price strong {
            font-size: 18px;
        }

        .slot-indicator {
            display: flex;
            justify-content: space-between;
            align-items: center;
            background: #F5F5F0;
            padding: 9px 13px;
            border-radius: 11px;
            font-size: 12.5px;
            margin-top: 12px;
            color: #1E293B;
        }

        .occupied-warning {
            background: #FEE2E2;
            border: 1px solid #FECACA;
            color: #991B1B;
            padding: 9px 12px;
            border-radius: 10px;
            font-size: 12px;
            font-weight: 700;
            margin-top: 10px;
            display: flex;
            align-items: center;
            gap: 8px;
        }

        /* Simulasi Tarif & Tata Tertib */
        .tarif-sim-grid {
            display: grid;
            grid-template-columns: repeat(2, 1fr);
            gap: 30px;
            margin-top: 28px;
        }
        .sim-card, .rules-card {
            background: #FFFFFF;
            border-radius: 28px;
            padding: 32px;
            border: 1px solid rgba(0, 0, 0, 0.05);
            box-shadow: 0 12px 30px rgba(0, 0, 0, 0.03);
        }
        .sim-select {
            width: 100%;
            padding: 13px 15px;
            border: 1.5px solid #E2E8F0;
            border-radius: 14px;
            font-family: inherit;
            font-size: 14px;
            margin: 8px 0 18px;
            background: #FAFAFA;
        }
        .sim-result-box {
            background: #E6F4EF;
            border: 1.5px solid #8EC5B4;
            border-radius: 18px;
            padding: 20px;
            margin-top: 8px;
        }
        .rule-item {
            display: flex;
            align-items: flex-start;
            gap: 12px;
            padding: 11px 0;
            border-bottom: 1px solid #F1F5F9;
            font-size: 14px;
            color: #334155;
            line-height: 1.55;
        }
        .rule-item:last-child { border-bottom: none; }
        .rule-item i {
            color: #1A362D;
            background: #E6F4EF;
            width: 28px;
            height: 28px;
            border-radius: 8px;
            display: flex;
            align-items: center;
            justify-content: center;
            flex-shrink: 0;
            margin-top: 2px;
            font-size: 12px;
        }

        /* Section Cara Booking */
        .how-header {
            display: flex;
            justify-content: space-between;
            align-items: flex-end;
            flex-wrap: wrap;
            gap: 20px;
            margin-bottom: 34px;
        }
        .how-header h2 {
            font-family: 'Manrope', sans-serif;
            font-size: clamp(28px, 3.8vw, 44px);
            font-weight: 800;
            letter-spacing: -1.5px;
            margin: 8px 0 0;
            line-height: 1.15;
        }
        .how-header h2 span { color: #8EC5B4; }
        .how-header p {
            color: var(--muted, #64748B);
            max-width: 440px;
            font-size: 14.5px;
            line-height: 1.6;
            margin: 0;
        }
        .how-grid {
            display: grid;
            grid-template-columns: repeat(4, 1fr);
            gap: 22px;
        }
        .how-card {
            background: #FFFFFF;
            border-radius: 26px;
            padding: 28px 24px;
            border: 1px solid rgba(0, 0, 0, 0.05);
            box-shadow: 0 12px 30px rgba(0, 0, 0, 0.03);
            transition: transform 0.25s ease, box-shadow 0.25s ease;
        }
        .how-card:hover {
            transform: translateY(-6px);
            box-shadow: 0 20px 40px rgba(0, 0, 0, 0.07);
        }
        .how-card-top {
            display: flex;
            justify-content: space-between;
            align-items: center;
            margin-bottom: 20px;
        }
        .how-icon {
            width: 48px;
            height: 48px;
            border-radius: 15px;
            background: #F5F5F0;
            color: #1A362D;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 19px;
            transition: background 0.25s ease, color 0.25s ease;
        }
        .how-card:hover .how-icon { background: #8EC5B4; color: #0F172A; }
        .how-step {
            font-family: 'Manrope', sans-serif;
            font-size: 12px;
            font-weight: 800;
            letter-spacing: 1px;
            color: #1A362D;
            background: #E6F4EF;
            padding: 5px 12px;
            border-radius: 999px;
        }
        .how-card h3 {
            font-family: 'Manrope', sans-serif;
            font-size: 19px;
            font-weight: 700;
            margin: 0 0 10px;
            color: #111827;
        }
        .how-card p {
            font-size: 13.5px;
            line-height: 1.65;
            color: var(--muted, #64748B);
            margin: 0;
        }
        .how-cta-bar {
            margin-top: 28px;
            background: #FFFFFF;
            border-radius: 22px;
            padding: 20px 26px;
            display: flex;
            justify-content: space-between;
            align-items: center;
            flex-wrap: wrap;
            gap: 16px;
            border: 1px solid rgba(0, 0, 0, 0.05);
        }
        .how-cta-text {
            display: flex;
            align-items: center;
            gap: 14px;
            font-size: 14.5px;
            font-weight: 600;
            color: #111827;
        }
        .how-cta-text i { color: #8EC5B4; font-size: 22px; }

        /* Section Lokasi & Peta */
        .location-card {
            background: #FFFFFF;
            border-radius: 30px;
            padding: 36px;
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 36px;
            align-items: center;
            border: 1px solid rgba(0, 0, 0, 0.05);
            box-shadow: 0 14px 35px rgba(0, 0, 0, 0.03);
        }
        .location-card h2 {
            font-family: 'Manrope', sans-serif;
            font-size: clamp(26px, 3.5vw, 38px);
            font-weight: 800;
            margin: 10px 0 14px;
            line-height: 1.2;
        }
        .location-card h2 span { color: #8EC5B4; }
        .location-address-box {
            background: #F5F5F0;
            padding: 18px 20px;
            border-radius: 18px;
            display: flex;
            align-items: flex-start;
            gap: 14px;
            margin: 18px 0;
        }
        .location-address-box i {
            color: #1A362D;
            background: #8EC5B4;
            width: 36px;
            height: 36px;
            border-radius: 12px;
            display: flex;
            align-items: center;
            justify-content: center;
            flex-shrink: 0;
            margin-top: 2px;
        }
        .location-meta {
            display: flex;
            flex-direction: column;
            gap: 10px;
            font-size: 14px;
            color: #334155;
            margin-bottom: 24px;
        }
        .location-meta div { display: flex; align-items: center; gap: 10px; }
        .location-meta i { color: #8EC5B4; width: 18px; text-align: center; }
        .location-map {
            border-radius: 22px;
            overflow: hidden;
            height: 360px;
            border: 1px solid #E2E8F0;
        }

        @media (max-width: 1120px) {
            .rooms-17-grid { grid-template-columns: repeat(2, 1fr); }
            .how-grid { grid-template-columns: repeat(2, 1fr); }
        }
        @media (max-width: 768px) {
            .rooms-section,
            .tarif-sim-section,
            .how-section,
            .location-section {
                padding: 0 5% !important;
            }
            .rooms-17-grid,
            .tarif-sim-grid,
            .location-card,
            .how-grid { grid-template-columns: 1fr !important; }
        }
    </style>
</head>

<body>

<?php if (isAdmin()): ?>
<div class="owner-bar">
    <div class="owner-bar-badges">
        <span><i class="fa-solid fa-user-shield"></i> Mode Pengelola: <strong><?= e($_SESSION['user']['nama_lengkap'] ?? $_SESSION['user']['nama'] ?? 'Admin') ?></strong></span>
        <span class="owner-pill">Kamar Tersedia: <?= $availableRooms ?>/<?= $totalKamar ?></span>
        <span class="owner-pill">Penghuni Aktif: <?= $totalPenghuniAktif ?> Orang</span>
        <span class="owner-pill">Booking Menunggu: <?= $bookingPending ?></span>
        <a href="admin/keluhan.php" style="<?= $keluhanBaru > 0 ? 'background:#F59E0B;color:#0F172A;' : '' ?>">
            <i class="fa-solid fa-bell"></i> Keluhan Baru: <?= $keluhanBaru ?>
        </a>
    </div>
    <div style="display:flex;gap:10px;flex-wrap:wrap;">
        <a href="admin/keluhan.php">Kelola Pengaduan</a>
        <a href="admin/dashboard.php">Buka Panel Admin &rarr;</a>
    </div>
</div>
<?php endif; ?>

<!-- NAVBAR -->
<nav class="navbar">
    <a href="index.php" class="logo">
        <span class="logo-icon"><i class="fa-solid fa-house"></i></span>
        Kost<span>Indah.</span>
    </a>

    <div class="nav-menu" id="navMenu">
        <a href="#home">Home</a>
        <a href="#daftar-kamar">Daftar Kamar (<?= $totalKamar ?>)</a>
        <a href="#simulasi-tarif">Tarif &amp; Aturan</a>
        <a href="#cara-booking">Cara Booking</a>
        <a href="pengaduan.php">Pengaduan</a>
        <a href="#lokasi">Lokasi</a>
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

    <button class="menu-toggle" id="menuToggle" aria-label="Menu">
        <i class="fa-solid fa-bars"></i>
    </button>
</nav>

<!-- HERO -->
<section class="hero" id="home">
    <div class="hero-content">
        <div class="hero-label">
            <span class="pulse-dot"></span>
            Kost Putri • Sebayan, Kabupaten Sambas
        </div>

        <h1>
            Nyaman, Aman.<br>
            Di <span class="gradient-text">Kost Indah.</span>
        </h1>

        <p>
            Kost khusus putri dengan total <strong><?= $totalKamar ?> Unit Kamar</strong>: <strong><?= $totalUnit1 ?> Kamar 1 Kasur</strong> (tersisa <strong><?= $tersediaUnit1 ?> unit</strong>) dan <strong><?= $totalUnit2 ?> Kamar 2 Kasur</strong> (tersisa <strong><?= $tersediaUnit2 ?> unit</strong>) dengan fasilitas lengkap di Sebayan, Sambas.
        </p>

        <div class="hero-buttons">
            <a href="#daftar-kamar" class="btn-primary btn-large">
                Lihat <?= $totalKamar ?> Unit Kamar
                <i class="fa-solid fa-arrow-right"></i>
            </a>
            <a href="#simulasi-tarif" class="btn-soft btn-large">
                Hitung Tarif Sewa
            </a>
        </div>

        <div class="hero-stats">
            <div>
                <h3><?= $tersediaUnit1 ?>/<?= $totalUnit1 ?></h3>
                <span>1 Kasur Tersedia</span>
            </div>
            <div>
                <h3><?= $tersediaUnit2 ?>/<?= $totalUnit2 ?></h3>
                <span>2 Kasur Tersedia</span>
            </div>
            <div>
                <h3><?= $availableRooms ?>/<?= $totalKamar ?></h3>
                <span>Total Unit Tersedia</span>
            </div>
        </div>
    </div>

    <div class="hero-visual">
        <div class="hero-image-main">
            <img src="<?= e($fotoUtama) ?>" alt="Lorong Kamar Kost Putri Indah Sebayan">
        </div>

        <div class="floating-card floating-top">
            <div class="floating-icon"><i class="fa-solid fa-shield-heart"></i></div>
            <div>
                <strong>Khusus Putri (<?= $totalKamar ?> Unit)</strong>
                <span><?= $totalUnit1 ?> Kamar 1 Kasur &amp; <?= $totalUnit2 ?> Kamar 2 Kasur</span>
            </div>
        </div>

        <div class="floating-card floating-bottom">
            <div class="rating"><i class="fa-solid fa-wifi"></i> Free</div>
            <div>
                <strong>Gratis WiFi</strong>
                <span>Untuk sewa semester &amp; tahunan</span>
            </div>
        </div>

        <div class="decor-circle"></div>
    </div>
</section>

<!-- MARQUEE -->
<div class="marquee">
    <div class="marquee-track">
        <span>KOST PUTRI INDAH SEBAYAN <i class="fa-solid fa-star"></i></span>
        <span><?= $totalKamar ?> UNIT KAMAR: <?= $totalUnit1 ?> KAMAR 1 KASUR &amp; <?= $totalUnit2 ?> KAMAR 2 KASUR <i class="fa-solid fa-star"></i></span>
        <span>2 KAMAR MANDI • 3 WC • 2 DAPUR UMUM <i class="fa-solid fa-star"></i></span>
        <span>TRANSFER BANK BRI &amp; UANG TUNAI TERSEDIA <i class="fa-solid fa-star"></i></span>
        <span>KOST PUTRI INDAH SEBAYAN <i class="fa-solid fa-star"></i></span>
        <span><?= $totalKamar ?> UNIT KAMAR: <?= $totalUnit1 ?> KAMAR 1 KASUR &amp; <?= $totalUnit2 ?> KAMAR 2 KASUR <i class="fa-solid fa-star"></i></span>
        <span>2 KAMAR MANDI • 3 WC • 2 DAPUR UMUM <i class="fa-solid fa-star"></i></span>
        <span>TRANSFER BANK BRI &amp; UANG TUNAI TERSEDIA <i class="fa-solid fa-star"></i></span>
    </div>
</div>

<!-- DAFTAR 17 UNIT KAMAR -->
<section class="rooms-section" id="daftar-kamar">
    <div class="room-header">
        <div>
            <span class="section-tag">UNIT KOST INDAH</span>
            <h2>Daftar <span>Kamar.</span></h2>
        </div>

        <div style="display:flex;align-items:center;gap:12px;flex-wrap:wrap;">
            <span style="background:#E6F4EF;color:#1A362D;padding:8px 16px;border-radius:999px;font-size:13px;font-weight:800;">
                Total Tersedia : <?= $availableRooms ?> dari <?= $totalKamar ?> unit
            </span>
            <span class="room-count">
                Menampilkan <?= count($rooms) ?> unit kamar
            </span>
        </div>
    </div>

    <div class="quick-filter-tabs">
        <button type="button" class="quick-tab-btn active" onclick="filterUnitTabs('all', this)">
            Semua Unit (<?= count($rooms) ?>)
        </button>
        <button type="button" class="quick-tab-btn" onclick="filterUnitTabs('1_kasur', this)">
            1 Kasur (<?= $totalUnit1 ?> Unit • Tersisa <?= $tersediaUnit1 ?>)
        </button>
        <button type="button" class="quick-tab-btn" onclick="filterUnitTabs('2_kasur', this)">
            2 Kasur (<?= $totalUnit2 ?> Unit • Tersisa <?= $tersediaUnit2 ?>)
        </button>
    </div>

    <div class="rooms-17-grid">
        <?php if (count($rooms) > 0): ?>
            <?php foreach ($rooms as $room): ?>
                <?php
                    $bisaPesan = $room['tersedia'];
                    $pesanWa   = rawurlencode("Halo Pemilik Kost Indah Sebayan, saya ingin menanyakan ketersediaan {$room['judul']} ({$room['badge_nomor']}).");
                ?>
                <article class="room-card unit-card-item" data-tipe="<?= e($room['kode']) ?>">
                    <div class="room-image">
                        <img src="<?= e($room['gambar']) ?>" alt="<?= e($room['judul']) ?>" loading="lazy">

                        <span class="status-badge <?= $bisaPesan ? 'available' : 'occupied' ?>">
                            <span class="status-dot"></span>
                            <?= $bisaPesan ? 'Tersedia' : e($room['status_ket']) ?>
                        </span>

                        <a href="https://wa.me/<?= $waOwner ?>?text=<?= $pesanWa ?>"
                           target="_blank" rel="noopener noreferrer"
                           class="favorite-btn" title="Tanya Owner via WhatsApp">
                            <i class="fa-brands fa-whatsapp" style="color:#16A34A;font-size:18px;"></i>
                        </a>
                    </div>

                    <div class="room-info">
                        <div class="room-top">
                            <span class="room-type"><?= e($room['badge_nomor']) ?></span>
                            <span class="room-location">
                                <i class="fa-solid fa-location-dot"></i>
                                Sebayan
                            </span>
                        </div>

                        <h3><?= e($room['judul']) ?></h3>

                        <p class="room-description">
                            <?= e($room['deskripsi']) ?>
                        </p>

                        <div class="slot-indicator">
                            <span>
                                <i class="fa-solid fa-bed" style="color:#1A362D;"></i>
                                <strong><?= e($room['kapasitas_info']) ?></strong>
                            </span>
                            <span style="font-weight:700;color:<?= $bisaPesan ? '#166534' : '#991B1B' ?>;">
                                <?= $bisaPesan ? 'Siap Huni' : e($room['status_ket']) ?>
                            </span>
                        </div>

                        <?php if (!$bisaPesan): ?>
                            <div class="occupied-warning">
                                <i class="fa-solid fa-circle-exclamation"></i>
                                <span>Kost ini sudah terisi dan tidak bisa mengajukan booking.</span>
                            </div>
                        <?php endif; ?>

                        <div class="facility-list">
                            <?php foreach ($room['fasilitas'] as $fas): ?>
                                <span class="facility-tag"><?= e($fas) ?></span>
                            <?php endforeach; ?>
                        </div>

                        <div class="room-bottom">
                            <div class="room-price">
                                <strong><?= formatRupiah($room['harga']) ?></strong>
                                <span><?= e($room['satuan']) ?></span>
                            </div>

                            <?php if ($bisaPesan): ?>
                                <a href="booking.php?tipe=<?= e($room['kode']) ?>&room_id=<?= (int) $room['id_kamar'] ?>" class="room-link">
                                    Booking <i class="fa-solid fa-arrow-right"></i>
                                </a>
                            <?php else: ?>
                                <button type="button" disabled class="room-link" style="background:#94A3B8;cursor:not-allowed;opacity:0.85;border:none;">
                                    <i class="fa-solid fa-lock"></i> Sudah Terisi
                                </button>
                            <?php endif; ?>
                        </div>
                    </div>
                </article>
            <?php endforeach; ?>
        <?php else: ?>
            <div class="empty-state" style="grid-column:1/-1;">
                <i class="fa-solid fa-house-circle-xmark"></i>
                <h3>Kamar tidak ditemukan</h3>
                <p>Data unit kamar belum tersedia.</p>
            </div>
        <?php endif; ?>
    </div>
</section>

<!-- KALKULATOR SIMULASI TARIF & TATA TERTIB PEMILIK KOST -->
<section class="tarif-sim-section" id="simulasi-tarif">
    <div class="section-heading">
        <div>
            <span class="section-tag">TRANSPARANSI BIAYA &amp; ATURAN</span>
            <h2>Simulasi Tarif &amp; <span>Ketentuan Kost.</span></h2>
        </div>
        <p>Hitung rincian biaya sewa sesuai periode huni dan tipe kamar (1 kasur atau 2 kasur) sebelum melakukan booking.</p>
    </div>

    <div class="tarif-sim-grid">
        <div class="sim-card reveal">
            <span class="section-tag">KALKULATOR TARIF OTOMATIS</span>
            <h3 style="font-family:'Manrope',sans-serif;font-size:24px;margin:6px 0;">Hitung Biaya Sewa</h3>
            <p style="font-size:14px;color:#64748B;margin:0 0 18px;">
                Tarif mengikuti ketentuan resmi Pemilik Kost Indah.
            </p>

            <label style="font-weight:700;font-size:13px;">Pilih Periode Sewa</label>
            <select id="simPeriode" class="sim-select" onchange="hitungSimulasiTarif()">
                <option value="bulanan">Bulanan (1 Bulan)</option>
                <option value="semester">Semester (6 Bulan — Gratis WiFi)</option>
                <option value="tahunan">Tahunan (12 Bulan — Gratis WiFi)</option>
                <option value="mingguan">Mingguan (7 Hari)</option>
                <option value="harian">Harian (Tamu / Peserta CPNS &amp; PPPK)</option>
            </select>

            <label style="font-weight:700;font-size:13px;">Tipe Kamar &amp; Jumlah Penghuni</label>
            <select id="simOrang" class="sim-select" onchange="hitungSimulasiTarif()">
                <option value="1">Tipe 1 Kasur / 1 Orang (Sendiri)</option>
                <option value="2">Tipe 2 Kasur / 2 Orang (Berdua Sekamar)</option>
            </select>

            <div class="sim-result-box">
                <div style="font-size:12px;font-weight:800;color:#1A362D;text-transform:uppercase;">
                    Total Bayar di Muka Per Orang
                </div>
                <div id="simTotal" style="font-family:'Manrope',sans-serif;font-size:30px;font-weight:800;color:#0F172A;margin:6px 0;">
                    Rp 420.000
                </div>
                <div id="simDetail" style="font-size:13.5px;color:#334155;">
                    Sewa kamar Rp400.000 + WiFi Rp20.000/orang
                </div>
            </div>
        </div>

        <div class="rules-card reveal">
            <span class="section-tag">KETENTUAN PEMILIK KOST INDAH</span>
            <h3 style="font-family:'Manrope',sans-serif;font-size:24px;margin:6px 0 14px;">Syarat Masuk &amp; Tata Tertib</h3>

            <div class="rule-item">
                <i class="fa-solid fa-id-card"></i>
                <div><strong>Syarat Masuk:</strong> Wajib melampirkan Foto KTP, Nomor HP Penghuni, dan Nomor HP Orang Tua/Wali.</div>
            </div>
            <div class="rule-item">
                <i class="fa-solid fa-wallet"></i>
                <div><strong>Tanpa Uang Jaminan:</strong> Tidak ada uang deposit/jaminan; penghuni cukup membayar sewa di muka saat masuk.</div>
            </div>
            <div class="rule-item">
                <i class="fa-solid fa-calendar-day"></i>
                <div><strong>Jatuh Tempo &amp; Tenggang:</strong> Jatuh tempo mengikuti tanggal masuk. Pengingat H-3 dan masa tenggang H+3 (<strong>tanpa denda</strong>).</div>
            </div>
            <div class="rule-item">
                <i class="fa-solid fa-file-signature"></i>
                <div><strong>Perjanjian Masa Sewa:</strong> Masa sewa yang sudah dibayar di muka (1/6/12 bulan) harus dihabiskan; berhenti lebih awal tidak dapat pengembalian dana.</div>
            </div>
            <div class="rule-item">
                <i class="fa-solid fa-broom"></i>
                <div><strong>Berhenti Ngekos:</strong> Kamar wajib dikembalikan dalam keadaan bersih saat keluar.</div>
            </div>
        </div>
    </div>
</section>

<!-- CARA BOOKING -->
<section class="how-section" id="cara-booking">
    <div class="how-header">
        <div>
            <span class="section-tag">HOW IT WORKS</span>
            <h2>Cara booking semudah <span>4 langkah.</span></h2>
        </div>
        <p>Proses booking kamar, pencatatan kontrak, hingga penerbitan nomor kuitansi tercatat rapi secara digital.</p>
    </div>

    <div class="how-grid">
        <div class="how-card reveal">
            <div class="how-card-top">
                <div class="how-icon"><i class="fa-solid fa-magnifying-glass"></i></div>
                <span class="how-step">LANGKAH 01</span>
            </div>
            <h3>Pilih Tipe Kamar</h3>
            <p>Pilih salah satu dari <strong><?= $totalUnit1 ?> unit Kamar 1 Kasur</strong> atau <strong><?= $totalUnit2 ?> unit Kamar 2 Kasur</strong> yang tersedia, lalu klik <strong>Booking</strong>.</p>
        </div>

        <div class="how-card reveal">
            <div class="how-card-top">
                <div class="how-icon"><i class="fa-solid fa-clock"></i></div>
                <span class="how-step">LANGKAH 02</span>
            </div>
            <h3>Isi Data &amp; Bayar</h3>
            <p>Lengkapi nama penghuni, pilih metode <strong>Transfer Bank BRI</strong> atau <strong>Uang Tunai</strong>, lalu kirim pengajuan booking.</p>
        </div>

        <div class="how-card reveal">
            <div class="how-card-top">
                <div class="how-icon"><i class="fa-solid fa-key"></i></div>
                <span class="how-step">LANGKAH 03</span>
            </div>
            <h3>Status Sudah Bayar</h3>
            <p>Setelah transfer atau pembayaran tunai tercatat, status otomatis menjadi <strong>Sudah Bayar</strong> dan kamar langsung siap ditempati.</p>
        </div>

        <div class="how-card reveal">
            <div class="how-card-top">
                <div class="how-icon"><i class="fa-solid fa-receipt"></i></div>
                <span class="how-step">LANGKAH 04</span>
            </div>
            <h3>Kuitansi &amp; Tagihan Digital</h3>
            <p>Kontrak sewa langsung aktif dan jadwal tagihan bulan berikutnya tercatat rapi di portal penghuni.</p>
        </div>
    </div>

    <div class="how-cta-bar reveal">
        <div class="how-cta-text">
            <i class="fa-brands fa-whatsapp"></i>
            <span>Butuh informasi jadwal kamar kosong atau survei langsung ke lokasi Sebayan?</span>
        </div>
        <a href="https://wa.me/<?= $waOwner ?>?text=<?= rawurlencode('Halo Pemilik Kost Putri Indah Sebayan, saya ingin menanyakan info kamar kost yang tersedia.') ?>" target="_blank" rel="noopener noreferrer" class="btn-primary">
            Chat Pemilik Kost
        </a>
    </div>
</section>

<!-- LOKASI & PETA -->
<section class="location-section" id="lokasi">
    <div class="location-card reveal">
        <div>
            <span class="section-tag">LOKASI STRATEGIS</span>
            <h2>Dekat &amp; Mudah <span>Dijangkau.</span></h2>
            <p style="color:#64748B;font-size:14.5px;line-height:1.65;">
                Lingkungan hunian khusus putri yang tenang, aman, dan dekat dengan area pendidikan maupun perkantoran di Sebayan, Sambas.
            </p>

            <div class="location-address-box">
                <i class="fa-solid fa-location-dot"></i>
                <div>
                    <strong style="display:block;font-size:14.5px;color:#0F172A;margin-bottom:4px;">Kost Putri Indah Sebayan</strong>
                    <span style="font-size:13.5px;color:#475569;line-height:1.5;">
                        Jalan Dusun Sebayan, RT 005/RW 003, Desa Sebayan, Kecamatan Sambas, Kabupaten Sambas, Kalimantan Barat 79411
                    </span>
                </div>
            </div>

            <div class="location-meta">
                <div><i class="fa-solid fa-shield-halved"></i> Lingkungan khusus putri dengan akses gerbang aman</div>
                <div><i class="fa-solid fa-wifi"></i> WiFi tersedia + 2 Kamar Mandi Luar, 3 WC, 2 Dapur Umum</div>
                <div><i class="fa-solid fa-phone"></i> Kontak Pengelola: <strong>0812-5469-0655</strong></div>
            </div>

            <a href="https://maps.google.com/?q=Sebayan,+Sambas,+Kalimantan+Barat" target="_blank" rel="noopener noreferrer" class="btn-primary">
                <i class="fa-solid fa-map-location-dot"></i> Buka di Google Maps
            </a>
        </div>

        <div class="location-map">
            <iframe
                title="Peta Lokasi Kost Putri Indah Sebayan"
                src="https://www.google.com/maps?q=Sebayan,+Sambas,+Kalimantan+Barat&output=embed"
                width="100%"
                height="100%"
                style="border:0;"
                allowfullscreen=""
                loading="lazy"
                referrerpolicy="no-referrer-when-downgrade">
            </iframe>
        </div>
    </div>
</section>

<!-- FOOTER -->
<footer class="footer">
    <div class="footer-top">
        <div>
            <a href="index.php" class="logo footer-logo">
                <span class="logo-icon"><i class="fa-solid fa-house"></i></span>
                Kost<span>Indah.</span>
            </a>
            <p style="margin-top:10px;font-size:14px;">Hunian khusus putri nyaman dan transparan di Sebayan, Sambas.</p>
        </div>

        <div style="display:flex;gap:14px;flex-wrap:wrap;">
            <a href="#daftar-kamar" class="btn-soft">Lihat <?= $totalKamar ?> Kamar</a>
            <a href="pengaduan.php" class="btn-outline" style="color:#fff;border-color:rgba(255,255,255,.35);">Lapor Keluhan</a>
        </div>
    </div>

    <div class="footer-bottom">
        <p>&copy; <?= date('Y') ?> Kost Putri Indah Sebayan, Sambas. Hak cipta dilindungi.</p>
        <div class="footer-social">
            <a href="https://wa.me/<?= $waOwner ?>" target="_blank" rel="noopener noreferrer" aria-label="WhatsApp">
                <i class="fa-brands fa-whatsapp"></i>
            </a>
            <a href="#lokasi" aria-label="Lokasi">
                <i class="fa-solid fa-location-dot"></i>
            </a>
        </div>
    </div>
</footer>

<script>
// Filter Tab Cepat Unit Kamar
function filterUnitTabs(tipe, btn) {
    document.querySelectorAll('.quick-tab-btn').forEach(b => b.classList.remove('active'));
    btn.classList.add('active');

    document.querySelectorAll('.unit-card-item').forEach(card => {
        if (tipe === 'all' || card.dataset.tipe === tipe) {
            card.style.display = 'flex';
        } else {
            card.style.display = 'none';
        }
    });
}

// Kalkulator Simulasi Tarif Otomatis
function hitungSimulasiTarif() {
    const periode = document.getElementById('simPeriode').value;
    const orang   = parseInt(document.getElementById('simOrang').value, 10) || 1;

    const harian   = <?= $tarifHarian ?>;
    const mingguan = <?= $tarifMingguan ?>;
    const bulanan  = <?= $tarifBulanan ?>;
    const tahunan  = <?= $tarifTahunan ?>;
    const wifi     = <?= $tarifWifi ?>;

    let total  = 0;
    let detail = '';

    if (periode === 'bulanan') {
        const sewa = orang === 2 ? (bulanan / 2) : bulanan;
        total  = sewa + wifi;
        detail = `Sewa kamar Rp${sewa.toLocaleString('id-ID')} + WiFi Rp${wifi.toLocaleString('id-ID')}/orang`;
    } else if (periode === 'semester') {
        const sewa6 = bulanan * 6;
        total  = orang === 2 ? (sewa6 / 2) : sewa6;
        detail = 'Paket 6 bulan bayar di muka (Gratis WiFi selama 6 bulan)';
    } else if (periode === 'tahunan') {
        total  = orang === 2 ? (tahunan / 2) : tahunan;
        detail = 'Paket 12 bulan bayar di muka (Gratis WiFi selama 1 tahun)';
    } else if (periode === 'mingguan') {
        total  = orang === 2 ? (mingguan / 2) : mingguan;
        detail = `Tarif mingguan Rp${mingguan.toLocaleString('id-ID')}/kamar (sudah termasuk WiFi)`;
    } else if (periode === 'harian') {
        total  = orang === 2 ? (harian / 2) : harian;
        detail = `Tarif harian Rp${harian.toLocaleString('id-ID')}/kamar (khusus tamu / tes CPNS & PPPK)`;
    }

    document.getElementById('simTotal').textContent  = 'Rp ' + Math.round(total).toLocaleString('id-ID');
    document.getElementById('simDetail').textContent = detail;
}

// Menu Mobile Hamburger
const menuToggle = document.getElementById('menuToggle');
const navMenu    = document.getElementById('navMenu');
if (menuToggle && navMenu) {
    menuToggle.addEventListener('click', () => {
        navMenu.classList.toggle('mobile-open');
    });
}

// Animasi Muncul Halus (.reveal)
const revealItems = document.querySelectorAll('.reveal');
if ('IntersectionObserver' in window) {
    const observer = new IntersectionObserver((entries) => {
        entries.forEach((entry) => {
            if (entry.isIntersecting) {
                entry.target.classList.add('visible');
                observer.unobserve(entry.target);
            }
        });
    }, { threshold: 0.08 });
    revealItems.forEach((el) => observer.observe(el));
} else {
    revealItems.forEach((el) => el.classList.add('visible'));
}
</script>

</body>
</html>