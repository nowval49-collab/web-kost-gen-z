<?php
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/functions.php';
requireAdmin('../login.php');

$minTotalTagihan = isset($_GET['min_total']) ? max(0, (float) $_GET['min_total']) : 0;

$pCols       = $pdo->query("SHOW COLUMNS FROM penyewa")->fetchAll(PDO::FETCH_COLUMN);
$colNamaPeny = in_array('nama_lengkap', $pCols, true) ? 'nama_lengkap' : 'nama';

// Kueri SQL Lanjutan: JOIN 4 Tabel + GROUP BY + HAVING + Subquery
$sqlTagihan = "
    SELECT 
        p.id_penyewa,
        p.{$colNamaPeny} AS nama_penghuni,
        k.no_kamar,
        t.nama_tipe,
        COUNT(tb.id_tagihan) AS jumlah_tagihan,
        SUM(tb.nominal) AS total_tagihan,
        ROUND(AVG(tb.nominal), 0) AS rata_rata_tagihan,
        (
            SELECT COUNT(*) 
            FROM tagihan_bulanan tb2 
            WHERE tb2.id_kontrak = ks.id_kontrak 
              AND LOWER(tb2.status_bayar) != 'lunas'
        ) AS tagihan_belum_lunas
    FROM penyewa p
    INNER JOIN kontrak_sewa ks ON p.id_penyewa = ks.id_penyewa
    INNER JOIN kamar k ON ks.id_kamar = k.id_kamar
    INNER JOIN tipe_kamar t ON k.id_tipe = t.id_tipe
    INNER JOIN tagihan_bulanan tb ON ks.id_kontrak = tb.id_kontrak
    WHERE p.id_penyewa IN (SELECT id_penyewa FROM kontrak_sewa)
    GROUP BY p.id_penyewa, p.{$colNamaPeny}, k.no_kamar, t.nama_tipe, ks.id_kontrak
    HAVING SUM(tb.nominal) >= :min_total
    ORDER BY total_tagihan DESC
";

$stmt = $pdo->prepare($sqlTagihan);
$stmt->execute([':min_total' => $minTotalTagihan]);
$listTagihan = $stmt->fetchAll(PDO::FETCH_ASSOC);
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Laporan 3: Tagihan Penghuni | Admin Kost Indah</title>
    <link rel="stylesheet" href="../assets/css/style.css">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css">
    <link href="https://fonts.googleapis.com/css2?family=DM+Sans:wght@400;500;600;700&family=Manrope:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <style>
        .wrap { max-width: 1220px; margin: 40px auto 80px; padding: 0 24px; }
        .report-nav { display: flex; gap: 10px; flex-wrap: wrap; margin: 18px 0 24px; }
        .r-link { padding: 9px 16px; border-radius: 999px; font-size: 13px; font-weight: 700; text-decoration: none; background: #fff; color: #334155; border: 1px solid #CBD5E1; }
        .r-link.active { background: #1A362D; color: #fff; border-color: #1A362D; }
        .card-box { background: #fff; border-radius: 24px; padding: 26px; border: 1px solid rgba(0,0,0,.05); box-shadow: 0 12px 28px rgba(0,0,0,.03); margin-bottom: 22px; }
        .sql-preview { background: #0F172A; color: #E2E8F0; padding: 16px; border-radius: 14px; font-family: monospace; font-size: 12px; overflow-x: auto; line-height: 1.5; }
    </style>
</head>
<body>
<nav class="navbar">
    <a href="../index.php" class="logo"><span class="logo-icon"><i class="fa-solid fa-house"></i></span>Kost<span>Indah.</span></a>
    <div class="nav-actions" style="display:flex;gap:14px;align-items:center;">
        <a href="dashboard.php">Dashboard</a>
        <a href="bookings.php">Booking</a>
        <a href="laporan_pendapatan.php" style="font-weight:800;color:#1A362D;">4 Laporan SQL</a>
        <a href="../logout.php" class="btn-outline">Logout</a>
    </div>
</nav>

<div class="wrap">
    <span class="section-tag">LAPORAN DINAMIS 3 OF 4 (MULTI-JOIN • GROUP BY • HAVING • SUBQUERY)</span>
    <h1 style="font-family:Manrope;font-size:34px;font-weight:800;margin:8px 0 6px;">Laporan <span>Rekap Tagihan Penghuni.</span></h1>

    <div class="report-nav">
        <a href="laporan_pendapatan.php" class="r-link">1. Pendapatan per Periode</a>
        <a href="laporan_okupansi.php" class="r-link">2. Okupansi &amp; Tipe Kamar</a>
        <a href="laporan_tagihan_penghuni.php" class="r-link active">3. Rekap Tagihan Penghuni</a>
        <a href="laporan_aktivitas_keluhan.php" class="r-link">4. Keluhan &amp; Audit Log Trigger</a>
    </div>

    <div class="card-box">
        <form method="GET" style="display:flex;gap:14px;align-items:flex-end;margin-bottom:20px;">
            <div>
                <label style="display:block;font-size:12.5px;font-weight:700;margin-bottom:5px;">Filter HAVING Minimal Total Tagihan (Rp)</label>
                <input type="number" name="min_total" step="50000" value="<?= (int) $minTotalTagihan ?>" style="padding:10px 14px;border-radius:12px;border:1px solid #CBD5E1;">
            </div>
            <button type="submit" class="btn-primary" style="padding:11px 18px;">Saring Data</button>
        </form>

        <div style="overflow-x:auto;">
            <table style="width:100%;border-collapse:collapse;">
                <thead>
                    <tr style="background:#F5F5F0;">
                        <th style="padding:13px;text-align:left;">Nama Penghuni</th>
                        <th style="padding:13px;text-align:left;">Unit &amp; Tipe</th>
                        <th style="padding:13px;text-align:center;">Jml Tagihan (COUNT)</th>
                        <th style="padding:13px;text-align:right;">Rata-rata (AVG)</th>
                        <th style="padding:13px;text-align:right;">Total Akumulasi (SUM)</th>
                        <th style="padding:13px;text-align:center;">Belum Lunas (Subquery)</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($listTagihan as $t): ?>
                        <tr style="border-bottom:1px solid #F1F5F9;">
                            <td style="padding:13px;"><strong><?= e($t['nama_penghuni']) ?></strong></td>
                            <td style="padding:13px;"><?= e($t['no_kamar']) ?> • <?= e($t['nama_tipe']) ?></td>
                            <td style="padding:13px;text-align:center;"><?= (int) $t['jumlah_tagihan'] ?>x</td>
                            <td style="padding:13px;text-align:right;"><?= formatRupiah((float) $t['rata_rata_tagihan']) ?></td>
                            <td style="padding:13px;text-align:right;font-weight:800;color:#1A362D;"><?= formatRupiah((float) $t['total_tagihan']) ?></td>
                            <td style="padding:13px;text-align:center;">
                                <?php if ((int) $t['tagihan_belum_lunas'] > 0): ?>
                                    <span style="background:#FEF3C7;color:#92400E;padding:4px 10px;border-radius:999px;font-size:12px;font-weight:700;">
                                        <?= (int) $t['tagihan_belum_lunas'] ?> tagihan
                                    </span>
                                <?php else: ?>
                                    <span style="background:#DCFCE7;color:#166534;padding:4px 10px;border-radius:999px;font-size:12px;font-weight:700;">Lunas Semua</span>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>

    <details class="card-box">
        <summary style="font-weight:800;cursor:pointer;color:#1A362D;">Lihat Struktur Kueri SQL Lanjutan</summary>
        <pre class="sql-preview" style="margin-top:12px;"><?= e($sqlTagihan) ?></pre>
    </details>
</div>
</body>
</html>