<?php
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/functions.php';
requireAdmin('../login.php');

$minPendapatan = isset($_GET['min_pendapatan']) ? max(0, (float) $_GET['min_pendapatan']) : 0;
$statusFilter  = $_GET['status'] ?? 'semua';

$whereStatus = '';
if ($statusFilter === 'lunas') {
    $whereStatus = "AND LOWER(tb.status_bayar) = 'lunas'";
} elseif ($statusFilter === 'belum') {
    $whereStatus = "AND LOWER(tb.status_bayar) != 'lunas'";
}

// Kueri SQL Lanjutan: JOIN 4 Tabel + GROUP BY (COUNT, SUM, AVG) + HAVING + Subquery
$sqlLaporan = "
    SELECT 
        tb.periode_bulan,
        t.nama_tipe,
        COUNT(tb.id_tagihan) AS total_transaksi,
        SUM(tb.nominal) AS total_pendapatan,
        ROUND(AVG(tb.nominal), 0) AS rata_rata_nominal,
        ROUND(
            (SUM(tb.nominal) / IFNULL((SELECT SUM(nominal) FROM tagihan_bulanan WHERE nominal > 0), 1)) * 100,
            1
        ) AS persentase_kontribusi
    FROM tagihan_bulanan tb
    INNER JOIN kontrak_sewa ks ON tb.id_kontrak = ks.id_kontrak
    INNER JOIN kamar k ON ks.id_kamar = k.id_kamar
    INNER JOIN tipe_kamar t ON k.id_tipe = t.id_tipe
    WHERE ks.id_kamar IN (SELECT id_kamar FROM kamar WHERE kapasitas IN (1, 2))
      {$whereStatus}
    GROUP BY tb.periode_bulan, t.nama_tipe
    HAVING SUM(tb.nominal) >= :min_pendapatan
    ORDER BY total_pendapatan DESC
";

$stmt = $pdo->prepare($sqlLaporan);
$stmt->execute([':min_pendapatan' => $minPendapatan]);
$rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

$grandTotal = array_sum(array_column($rows, 'total_pendapatan'));
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Laporan 1: Pendapatan Sewa | Admin Kost Indah</title>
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
    <span class="section-tag">LAPORAN DINAMIS 1 OF 4 (MULTI-JOIN • GROUP BY • HAVING • SUBQUERY)</span>
    <h1 style="font-family:Manrope;font-size:34px;font-weight:800;margin:8px 0 6px;">Laporan <span>Pendapatan Sewa.</span></h1>

    <div class="report-nav">
        <a href="laporan_pendapatan.php" class="r-link active">1. Pendapatan per Periode</a>
        <a href="laporan_okupansi.php" class="r-link">2. Okupansi &amp; Tipe Kamar</a>
        <a href="laporan_tagihan_penghuni.php" class="r-link">3. Rekap Tagihan Penghuni</a>
        <a href="laporan_aktivitas_keluhan.php" class="r-link">4. Keluhan &amp; Audit Log Trigger</a>
    </div>

    <div class="card-box">
        <form method="GET" style="display:flex;gap:14px;flex-wrap:wrap;align-items:flex-end;margin-bottom:20px;">
            <div>
                <label style="display:block;font-size:12.5px;font-weight:700;margin-bottom:5px;">Filter Status Bayar</label>
                <select name="status" style="padding:10px 14px;border-radius:12px;border:1px solid #CBD5E1;">
                    <option value="semua" <?= $statusFilter === 'semua' ? 'selected' : '' ?>>Semua Status Tagihan</option>
                    <option value="lunas" <?= $statusFilter === 'lunas' ? 'selected' : '' ?>>Sudah Lunas</option>
                    <option value="belum" <?= $statusFilter === 'belum' ? 'selected' : '' ?>>Belum Lunas / Jatuh Tempo</option>
                </select>
            </div>
            <div>
                <label style="display:block;font-size:12.5px;font-weight:700;margin-bottom:5px;">Filter HAVING Minimal Pendapatan (Rp)</label>
                <input type="number" name="min_pendapatan" value="<?= (int) $minPendapatan ?>" step="50000" style="padding:10px 14px;border-radius:12px;border:1px solid #CBD5E1;">
            </div>
            <button type="submit" class="btn-primary" style="padding:11px 18px;">Terapkan Filter</button>
        </form>

        <div style="overflow-x:auto;">
            <table style="width:100%;border-collapse:collapse;">
                <thead>
                    <tr style="background:#F5F5F0;">
                        <th style="padding:13px;text-align:left;">Periode Tagihan</th>
                        <th style="padding:13px;text-align:left;">Tipe Kamar</th>
                        <th style="padding:13px;text-align:center;">Jumlah Transaksi (COUNT)</th>
                        <th style="padding:13px;text-align:right;">Rata-rata (AVG)</th>
                        <th style="padding:13px;text-align:right;">Total Pendapatan (SUM)</th>
                        <th style="padding:13px;text-align:center;">Kontribusi (Subquery)</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($rows as $r): ?>
                        <tr style="border-bottom:1px solid #F1F5F9;">
                            <td style="padding:13px;"><strong><?= e($r['periode_bulan']) ?></strong></td>
                            <td style="padding:13px;"><?= e($r['nama_tipe']) ?></td>
                            <td style="padding:13px;text-align:center;"><?= (int) $r['total_transaksi'] ?> transaksi</td>
                            <td style="padding:13px;text-align:right;"><?= formatRupiah((float) $r['rata_rata_nominal']) ?></td>
                            <td style="padding:13px;text-align:right;font-weight:800;color:#1A362D;"><?= formatRupiah((float) $r['total_pendapatan']) ?></td>
                            <td style="padding:13px;text-align:center;">
                                <span style="background:#DCFCE7;color:#166534;padding:4px 10px;border-radius:999px;font-size:12px;font-weight:700;">
                                    <?= e((string) $r['persentase_kontribusi']) ?>%
                                </span>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
                <tfoot>
                    <tr style="background:#E6F4EF;font-weight:800;">
                        <td colspan="4" style="padding:14px;">TOTAL AKUMULASI PENDAPATAN</td>
                        <td style="padding:14px;text-align:right;font-size:16px;"><?= formatRupiah($grandTotal) ?></td>
                        <td style="padding:14px;text-align:center;">100%</td>
                    </tr>
                </tfoot>
            </table>
        </div>
    </div>

    <details class="card-box">
        <summary style="font-weight:800;cursor:pointer;color:#1A362D;">Lihat Struktur Kueri SQL Lanjutan (JOIN 4 Tabel + GROUP BY + HAVING + Subquery)</summary>
        <pre class="sql-preview" style="margin-top:12px;"><?= e($sqlLaporan) ?></pre>
    </details>
</div>
</body>
</html>