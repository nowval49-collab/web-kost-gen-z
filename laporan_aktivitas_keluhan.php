<?php
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/functions.php';
requireAdmin('../login.php');

$minKeluhan = isset($_GET['min_keluhan']) ? max(1, (int) $_GET['min_keluhan']) : 1;

// Kueri SQL Lanjutan: JOIN 3 Tabel + GROUP BY + HAVING + Subquery
$sqlKeluhan = "
    SELECT 
        kl.kategori,
        IFNULL(t.nama_tipe, 'Fasilitas Umum') AS tipe_kamar,
        COUNT(kl.id_keluhan) AS jumlah_laporan,
        SUM(CASE WHEN kl.status = 'selesai' THEN 1 ELSE 0 END) AS sudah_selesai,
        ROUND(AVG(TIMESTAMPDIFF(HOUR, kl.created_at, NOW())), 1) AS rata_rata_usia_jam,
        ROUND(
            (COUNT(kl.id_keluhan) / IFNULL((SELECT COUNT(*) FROM keluhan), 1)) * 100,
            1
        ) AS persentase_kategori
    FROM keluhan kl
    LEFT JOIN kamar k ON kl.id_kamar = k.id_kamar
    LEFT JOIN tipe_kamar t ON k.id_tipe = t.id_tipe
    WHERE kl.id_keluhan IN (SELECT id_keluhan FROM keluhan WHERE nama_pelapor != '')
    GROUP BY kl.kategori, t.nama_tipe
    HAVING COUNT(kl.id_keluhan) >= :min_keluhan
    ORDER BY jumlah_laporan DESC
";

$stmt = $pdo->prepare($sqlKeluhan);
$stmt->execute([':min_keluhan' => $minKeluhan]);
$rekapKeluhan = $stmt->fetchAll(PDO::FETCH_ASSOC);

// Ambil log_aktivitas yang dihasilkan otomatis oleh Trigger
$logs = [];
try {
    $logs = $pdo->query("SELECT * FROM log_aktivitas ORDER BY id_log DESC LIMIT 15")->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) {
    $logs = [];
}
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Laporan 4: Keluhan & Audit Log | Admin Kost Indah</title>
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
    <span class="section-tag">LAPORAN DINAMIS 4 OF 4 (MULTI-JOIN • GROUP BY • HAVING • SUBQUERY • TRIGGER LOG)</span>
    <h1 style="font-family:Manrope;font-size:34px;font-weight:800;margin:8px 0 6px;">Laporan <span>Keluhan &amp; Audit Log Trigger.</span></h1>

    <div class="report-nav">
        <a href="laporan_pendapatan.php" class="r-link">1. Pendapatan per Periode</a>
        <a href="laporan_okupansi.php" class="r-link">2. Okupansi &amp; Tipe Kamar</a>
        <a href="laporan_tagihan_penghuni.php" class="r-link">3. Rekap Tagihan Penghuni</a>
        <a href="laporan_aktivitas_keluhan.php" class="r-link active">4. Keluhan &amp; Audit Log Trigger</a>
    </div>

    <div class="card-box">
        <form method="GET" style="display:flex;gap:14px;align-items:flex-end;margin-bottom:20px;">
            <div>
                <label style="display:block;font-size:12.5px;font-weight:700;margin-bottom:5px;">Filter HAVING Minimal Jumlah Keluhan</label>
                <input type="number" name="min_keluhan" min="1" value="<?= $minKeluhan ?>" style="padding:10px 14px;border-radius:12px;border:1px solid #CBD5E1;">
            </div>
            <button type="submit" class="btn-primary" style="padding:11px 18px;">Terapkan</button>
        </form>

        <div style="overflow-x:auto;">
            <table style="width:100%;border-collapse:collapse;">
                <thead>
                    <tr style="background:#F5F5F0;">
                        <th style="padding:13px;text-align:left;">Kategori Keluhan</th>
                        <th style="padding:13px;text-align:left;">Tipe Kamar</th>
                        <th style="padding:13px;text-align:center;">Total Laporan (COUNT)</th>
                        <th style="padding:13px;text-align:center;">Selesai (SUM)</th>
                        <th style="padding:13px;text-align:center;">Rata-rata Usia (AVG)</th>
                        <th style="padding:13px;text-align:center;">Proporsi (Subquery)</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($rekapKeluhan as $kl): ?>
                        <tr style="border-bottom:1px solid #F1F5F9;">
                            <td style="padding:13px;"><strong><?= e($kl['kategori']) ?></strong></td>
                            <td style="padding:13px;"><?= e($kl['tipe_kamar']) ?></td>
                            <td style="padding:13px;text-align:center;"><?= (int) $kl['jumlah_laporan'] ?> laporan</td>
                            <td style="padding:13px;text-align:center;"><?= (int) $kl['sudah_selesai'] ?> selesai</td>
                            <td style="padding:13px;text-align:center;"><?= e((string) $kl['rata_rata_usia_jam']) ?> jam</td>
                            <td style="padding:13px;text-align:center;font-weight:700;"><?= e((string) $kl['persentase_kategori']) ?>%</td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>

    <!-- Riwayat Log Aktivitas dari Database Trigger -->
    <div class="card-box">
        <h3 style="font-family:Manrope;font-size:20px;margin:0 0 12px;">Riwayat Audit Log Otomatis (Hasil Trigger Database)</h3>
        <div style="overflow-x:auto;">
            <table style="width:100%;border-collapse:collapse;font-size:13px;">
                <thead>
                    <tr style="background:#F5F5F0;">
                        <th style="padding:11px;text-align:left;">Waktu</th>
                        <th style="padding:11px;text-align:left;">Tabel &amp; Aksi</th>
                        <th style="padding:11px;text-align:left;">Keterangan Aktivitas</th>
                        <th style="padding:11px;text-align:left;">Eksekutor</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($logs)): ?>
                        <tr><td colspan="4" style="padding:18px;text-align:center;color:#64748B;">Belum ada aktivitas tercatat. Lakukan transaksi booking baru untuk memicu Trigger.</td></tr>
                    <?php else: ?>
                        <?php foreach ($logs as $lg): ?>
                            <tr style="border-bottom:1px solid #F1F5F9;">
                                <td style="padding:11px;"><?= e($lg['waktu_log']) ?></td>
                                <td style="padding:11px;"><strong><?= e($lg['tabel_terkait']) ?></strong> (<?= e($lg['aksi']) ?>)</td>
                                <td style="padding:11px;"><?= e($lg['keterangan']) ?></td>
                                <td style="padding:11px;"><?= e($lg['user_eksekutor']) ?></td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>

    <details class="card-box">
        <summary style="font-weight:800;cursor:pointer;color:#1A362D;">Lihat Struktur Kueri SQL Lanjutan</summary>
        <pre class="sql-preview" style="margin-top:12px;"><?= e($sqlKeluhan) ?></pre>
    </details>
</div>
</body>
</html>