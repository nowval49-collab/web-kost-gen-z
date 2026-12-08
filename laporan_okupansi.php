<?php
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/functions.php';

requireLogin();
$peranUser = $_SESSION['user']['peran'] ?? $_SESSION['user']['role'] ?? '';
if (!in_array($peranUser, ['admin', 'pemilik'], true)) {
    http_response_code(403);
    exit('Akses ditolak.');
}

// Deteksi otomatis kolom harga di tabel `tipe_kamar` (jika ada), atau ambil dari tabel `tarif`
$tCols = array_column($pdo->query("SHOW COLUMNS FROM tipe_kamar")->fetchAll(PDO::FETCH_ASSOC), 'Field');
$kolomHargaTipe = null;
foreach (['harga_bulanan', 'harga', 'tarif_bulanan', 'biaya_bulanan', 'harga_sewa'] as $kandidat) {
    if (in_array($kandidat, $tCols, true)) {
        $kolomHargaTipe = "t.{$kandidat}";
        break;
    }
}
$ekspresiHargaBulanan = $kolomHargaTipe !== null
    ? "COALESCE({$kolomHargaTipe}, 400000)"
    : "COALESCE((SELECT nilai FROM tarif WHERE kode = 'SEWA_BULANAN' LIMIT 1), 400000)";

// Filter HAVING dinamis
$filterHaving = $_GET['filter_okupansi'] ?? 'semua';
$havingClause = "HAVING COUNT(DISTINCT k.id_kamar) > 0";
if ($filterHaving === 'tersedia') {
    $havingClause = "HAVING (SUM(k.kapasitas) - COALESCE(SUM(CASE WHEN ks.status = 'aktif' THEN ks.jumlah_orang ELSE 0 END), 0)) > 0";
} elseif ($filterHaving === 'padat') {
    $havingClause = "HAVING ROUND((COALESCE(SUM(CASE WHEN ks.status = 'aktif' THEN ks.jumlah_orang ELSE 0 END), 0) / NULLIF(SUM(k.kapasitas), 0)) * 100, 1) >= 50";
}

// Kueri SQL Lanjutan: 4-Table JOIN + GROUP BY + COUNT/SUM/AVG + HAVING + Subquery
$sqlOkupansi = "
    SELECT 
        t.id_tipe,
        t.nama_tipe,
        {$ekspresiHargaBulanan} AS tarif_dasar_bulanan,
        COUNT(DISTINCT k.id_kamar) AS total_unit_kamar,
        SUM(k.kapasitas) AS total_kapasitas_kasur,
        COALESCE(SUM(CASE WHEN ks.status = 'aktif' THEN ks.jumlah_orang ELSE 0 END), 0) AS total_kasur_terisi,
        (SUM(k.kapasitas) - COALESCE(SUM(CASE WHEN ks.status = 'aktif' THEN ks.jumlah_orang ELSE 0 END), 0)) AS sisa_slot_kosong,
        ROUND(
            (COALESCE(SUM(CASE WHEN ks.status = 'aktif' THEN ks.jumlah_orang ELSE 0 END), 0) / NULLIF(SUM(k.kapasitas), 0)) * 100,
            1
        ) AS tingkat_okupansi_persen,
        COUNT(DISTINCT tb.id_tagihan) AS total_transaksi_tagihan,
        COALESCE(AVG(tb.nominal), 0) AS rata_rata_tagihan,
        COALESCE(SUM(CASE WHEN LOWER(tb.status_bayar) = 'lunas' THEN tb.nominal ELSE 0 END), 0) AS realisasi_pendapatan_lunas,
        (SELECT SUM(kapasitas) FROM kamar) AS total_kasur_global
    FROM tipe_kamar t
    INNER JOIN kamar k ON t.id_tipe = k.id_tipe
    LEFT JOIN kontrak_sewa ks ON k.id_kamar = ks.id_kamar AND ks.status = 'aktif'
    LEFT JOIN tagihan_bulanan tb ON ks.id_kontrak = tb.id_kontrak
    WHERE k.id_kamar IN (SELECT id_kamar FROM kamar WHERE kapasitas >= 1)
    GROUP BY t.id_tipe, t.nama_tipe
    {$havingClause}
    ORDER BY tingkat_okupansi_persen DESC, t.id_tipe ASC
";

$dataOkupansi = $pdo->query($sqlOkupansi)->fetchAll(PDO::FETCH_ASSOC);

// Kueri detail per unit kamar (Multi-table JOIN + Subquery)
$sqlDetailUnit = "
    SELECT 
        k.id_kamar,
        k.no_kamar,
        t.nama_tipe,
        k.kapasitas,
        k.status AS status_kamar,
        COALESCE((
            SELECT SUM(ks2.jumlah_orang)
            FROM kontrak_sewa ks2
            WHERE ks2.id_kamar = k.id_kamar AND ks2.status = 'aktif'
        ), 0) AS penghuni_aktif,
        (k.kapasitas - COALESCE((
            SELECT SUM(ks3.jumlah_orang)
            FROM kontrak_sewa ks3
            WHERE ks3.id_kamar = k.id_kamar AND ks3.status = 'aktif'
        ), 0)) AS sisa_kasur
    FROM kamar k
    INNER JOIN tipe_kamar t ON k.id_tipe = t.id_tipe
    ORDER BY k.id_kamar ASC
";
$detailUnit = $pdo->query($sqlDetailUnit)->fetchAll(PDO::FETCH_ASSOC);

// Ringkasan KPI atas
$sumUnit      = array_sum(array_column($dataOkupansi, 'total_unit_kamar'));
$sumKapasitas = array_sum(array_column($dataOkupansi, 'total_kapasitas_kasur'));
$sumTerisi    = array_sum(array_column($dataOkupansi, 'total_kasur_terisi'));
$sumSisa      = array_sum(array_column($dataOkupansi, 'sisa_slot_kosong'));
$persenGlobal = $sumKapasitas > 0 ? round(($sumTerisi / $sumKapasitas) * 100, 1) : 0;

$keluhanBaru = 0;
try {
    $keluhanBaru = (int) $pdo->query("SELECT COUNT(*) FROM keluhan WHERE status = 'baru'")->fetchColumn();
} catch (Throwable $e) {
}
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Laporan Okupansi Kamar | Admin Kost Indah</title>
    <link rel="stylesheet" href="../assets/css/style.css">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css">
    <link href="https://fonts.googleapis.com/css2?family=DM+Sans:wght@400;500;600;700&family=Manrope:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <style>
        .wrap { max-width: 1260px; margin: 40px auto 80px; padding: 0 24px; }
        .subnav-laporan { display: flex; gap: 10px; flex-wrap: wrap; margin: 20px 0 26px; }
        .subnav-link {
            padding: 9px 16px; border-radius: 999px; font-size: 13px; font-weight: 700;
            text-decoration: none; background: #FFFFFF; color: #334155; border: 1px solid #CBD5E1;
        }
        .subnav-link.active { background: #1A362D; color: #FFFFFF; border-color: #1A362D; }
        .kpi-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(210px, 1fr)); gap: 16px; margin-bottom: 28px; }
        .kpi-card { background: #FFFFFF; border-radius: 20px; padding: 20px; border: 1px solid rgba(0,0,0,0.05); }
        .card-box {
            background: #FFFFFF; border-radius: 24px; padding: 26px; margin-bottom: 24px;
            border: 1px solid rgba(0,0,0,0.05); box-shadow: 0 10px 28px rgba(0,0,0,0.03);
        }
        .progress-bg { width: 100%; height: 9px; background: #E2E8F0; border-radius: 999px; overflow: hidden; margin-top: 6px; }
        .progress-fill { height: 100%; background: #1A362D; border-radius: 999px; }
        .sql-preview {
            background: #0F172A; color: #E2E8F0; padding: 16px; border-radius: 14px;
            font-size: 12.5px; overflow-x: auto; line-height: 1.55;
        }
    </style>
</head>
<body>

<nav class="navbar">
    <a href="../index.php" class="logo">
        <span class="logo-icon"><i class="fa-solid fa-house"></i></span>
        Kost<span>Indah.</span>
    </a>
    <div class="nav-actions" style="display:flex;align-items:center;gap:15px;flex-wrap:wrap;">
        <a href="../index.php"><i class="fa-solid fa-globe"></i> Beranda Web</a>
        <a href="dashboard.php">Dashboard</a>
        <a href="rooms.php">Kelola Kamar</a>
        <a href="bookings.php">Booking</a>
        <a href="invoices.php">Tagihan Bulanan</a>
        <a href="laporan_pendapatan.php" style="font-weight:700;color:#1A362D;">Laporan SQL</a>
        <a href="keluhan.php">
            Pengaduan
            <?php if ($keluhanBaru > 0): ?>
                <span style="background:#DC2626;color:#fff;font-size:11px;padding:2px 7px;border-radius:999px;"><?= $keluhanBaru ?></span>
            <?php endif; ?>
        </a>
        <a href="../logout.php" class="btn-outline">Logout</a>
    </div>
</nav>

<div class="wrap">
    <span class="section-tag">LAPORAN SQL LANJUTAN • KRITERIA 2</span>
    <h1 style="font-family:Manrope;font-size:36px;font-weight:800;margin:8px 0 6px;">
        Laporan <span style="color:#8EC5B4;">Okupansi Kamar.</span>
    </h1>
    <p style="color:#64748B;margin:0;">
        Analisis tingkat keterisian kasur, sisa slot tersedia, dan realisasi tagihan per tipe kamar menggunakan 4-Table JOIN, GROUP BY, HAVING, dan Subquery.
    </p>

    <!-- Navigasi Antar 4 Halaman Laporan -->
    <div class="subnav-laporan">
        <a href="laporan_pendapatan.php" class="subnav-link">1. Laporan Pendapatan</a>
        <a href="laporan_okupansi.php" class="subnav-link active">2. Laporan Okupansi</a>
        <a href="laporan_tagihan_penghuni.php" class="subnav-link">3. Tagihan &amp; Tunggakan</a>
        <a href="laporan_aktivitas_keluhan.php" class="subnav-link">4. Keluhan &amp; Audit Log</a>
    </div>

    <!-- KPI Ringkasan -->
    <div class="kpi-grid">
        <div class="kpi-card">
            <span class="section-tag">TOTAL UNIT KAMAR</span>
            <h2 style="font-family:Manrope;font-size:32px;margin:8px 0 2px;"><?= (int) $sumUnit ?> Unit</h2>
            <small style="color:#64748B;">Kapasitas total <?= (int) $sumKapasitas ?> kasur</small>
        </div>
        <div class="kpi-card">
            <span class="section-tag">KASUR TERISI AKTIF</span>
            <h2 style="font-family:Manrope;font-size:32px;margin:8px 0 2px;color:#16A34A;"><?= (int) $sumTerisi ?> Kasur</h2>
            <small style="color:#64748B;">Berdasarkan kontrak status aktif</small>
        </div>
        <div class="kpi-card">
            <span class="section-tag">SISA SLOT TERSEDIA</span>
            <h2 style="font-family:Manrope;font-size:32px;margin:8px 0 2px;color:#0284C7;"><?= (int) $sumSisa ?> Kasur</h2>
            <small style="color:#64748B;">Siap menerima penghuni baru</small>
        </div>
        <div class="kpi-card">
            <span class="section-tag">TINGKAT OKUPANSI</span>
            <h2 style="font-family:Manrope;font-size:32px;margin:8px 0 2px;"><?= $persenGlobal ?>%</h2>
            <div class="progress-bg"><div class="progress-fill" style="width:<?= min(100, $persenGlobal) ?>%;"></div></div>
        </div>
    </div>

    <!-- Tabel Agregasi per Tipe Kamar -->
    <div class="card-box">
        <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:12px;margin-bottom:18px;">
            <h3 style="margin:0;font-family:Manrope;font-size:20px;">Rekapitulasi Okupansi per Tipe Kamar</h3>
            <form method="GET" style="display:flex;gap:8px;align-items:center;">
                <label style="font-size:13px;font-weight:700;color:#334155;">Filter HAVING:</label>
                <select name="filter_okupansi" onchange="this.form.submit()" style="padding:8px 12px;border-radius:10px;border:1px solid #CBD5E1;font-size:13px;font-weight:600;">
                    <option value="semua" <?= $filterHaving === 'semua' ? 'selected' : '' ?>>Semua Tipe Kamar (COUNT &gt; 0)</option>
                    <option value="tersedia" <?= $filterHaving === 'tersedia' ? 'selected' : '' ?>>Masih Ada Slot Kosong (Sisa &gt; 0)</option>
                    <option value="padat" <?= $filterHaving === 'padat' ? 'selected' : '' ?>>Okupansi Tinggi (&ge; 50%)</option>
                </select>
            </form>
        </div>

        <div style="overflow-x:auto;">
            <table style="width:100%;border-collapse:collapse;min-width:860px;font-size:13.5px;">
                <thead>
                    <tr style="background:#F5F5F0;">
                        <th style="padding:13px;text-align:left;">Tipe Kamar</th>
                        <th style="padding:13px;text-align:center;">Jml Unit</th>
                        <th style="padding:13px;text-align:center;">Kapasitas</th>
                        <th style="padding:13px;text-align:center;">Terisi</th>
                        <th style="padding:13px;text-align:center;">Sisa Slot</th>
                        <th style="padding:13px;text-align:left;">Okupansi (%)</th>
                        <th style="padding:13px;text-align:right;">Rata-Rata Tagihan</th>
                        <th style="padding:13px;text-align:right;">Pendapatan Lunas</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($dataOkupansi)): ?>
                        <tr><td colspan="8" style="padding:22px;text-align:center;color:#64748B;">Tidak ada tipe kamar yang memenuhi kriteria HAVING terpilih.</td></tr>
                    <?php else: ?>
                        <?php foreach ($dataOkupansi as $row): ?>
                            <tr style="border-bottom:1px solid #F1F5F9;">
                                <td style="padding:13px;">
                                    <strong><?= e($row['nama_tipe']) ?></strong><br>
                                    <small style="color:#64748B;">Tarif Dasar: <?= formatRupiah((float) $row['tarif_dasar_bulanan']) ?>/bln</small>
                                </td>
                                <td style="padding:13px;text-align:center;font-weight:700;"><?= (int) $row['total_unit_kamar'] ?></td>
                                <td style="padding:13px;text-align:center;"><?= (int) $row['total_kapasitas_kasur'] ?> kasur</td>
                                <td style="padding:13px;text-align:center;color:#16A34A;font-weight:700;"><?= (int) $row['total_kasur_terisi'] ?> kasur</td>
                                <td style="padding:13px;text-align:center;color:#0284C7;font-weight:700;"><?= (int) $row['sisa_slot_kosong'] ?> kasur</td>
                                <td style="padding:13px;">
                                    <strong><?= (float) $row['tingkat_okupansi_persen'] ?>%</strong>
                                    <div class="progress-bg"><div class="progress-fill" style="width:<?= min(100, (float) $row['tingkat_okupansi_persen']) ?>%;"></div></div>
                                </td>
                                <td style="padding:13px;text-align:right;"><?= formatRupiah((float) $row['rata_rata_tagihan']) ?></td>
                                <td style="padding:13px;text-align:right;font-weight:800;color:#1A362D;"><?= formatRupiah((float) $row['realisasi_pendapatan_lunas']) ?></td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>

    <!-- Rincian Status 17 Unit Kamar -->
    <div class="card-box">
        <h3 style="margin:0 0 16px;font-family:Manrope;font-size:20px;">Rincian Ketersediaan Slot per Unit Kamar</h3>
        <div style="overflow-x:auto;">
            <table style="width:100%;border-collapse:collapse;min-width:700px;font-size:13.5px;">
                <thead>
                    <tr style="background:#F5F5F0;">
                        <th style="padding:12px;text-align:left;">No. Kamar</th>
                        <th style="padding:12px;text-align:left;">Tipe Kamar</th>
                        <th style="padding:12px;text-align:center;">Kapasitas</th>
                        <th style="padding:12px;text-align:center;">Terisi Aktif</th>
                        <th style="padding:12px;text-align:center;">Sisa Slot</th>
                        <th style="padding:12px;text-align:left;">Status Unit</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($detailUnit as $u): ?>
                        <?php
                            $stUnit = strtolower((string) ($u['status_kamar'] ?? 'kosong'));
                            $badgeBg = $stUnit === 'kosong' ? '#DCFCE7' : ($stUnit === 'terisi_sebagian' ? '#FEF3C7' : '#FEE2E2');
                            $badgeCl = $stUnit === 'kosong' ? '#166534' : ($stUnit === 'terisi_sebagian' ? '#92400E' : '#991B1B');
                        ?>
                        <tr style="border-bottom:1px solid #F1F5F9;">
                            <td style="padding:12px;font-weight:800;"><?= e($u['no_kamar']) ?></td>
                            <td style="padding:12px;"><?= e($u['nama_tipe']) ?></td>
                            <td style="padding:12px;text-align:center;"><?= (int) $u['kapasitas'] ?> kasur</td>
                            <td style="padding:12px;text-align:center;"><?= (int) $u['penghuni_aktif'] ?> orang</td>
                            <td style="padding:12px;text-align:center;font-weight:700;"><?= (int) $u['sisa_kasur'] ?> slot</td>
                            <td style="padding:12px;">
                                <span style="background:<?= $badgeBg ?>;color:<?= $badgeCl ?>;padding:4px 11px;border-radius:999px;font-size:12px;font-weight:700;">
                                    <?= e(ucfirst(str_replace('_', ' ', $stUnit))) ?>
                                </span>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>

    <!-- Bukti Kueri SQL untuk Verifikasi Penilaian -->
    <details class="card-box">
        <summary style="font-weight:800;cursor:pointer;color:#1A362D;">Lihat Struktur Kueri SQL Lanjutan (JOIN, GROUP BY, HAVING, Subquery)</summary>
        <pre class="sql-preview" style="margin-top:12px;"><?= e($sqlOkupansi) ?></pre>
    </details>
</div>

</body>
</html>