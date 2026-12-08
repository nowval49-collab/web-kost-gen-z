<?php
require_once 'config/database.php';
require_once 'config/functions.php';

$roomId = (int) ($_GET['id'] ?? 0);
if ($roomId <= 0) {
    header("Location: index.php");
    exit;
}

$stmt = $pdo->prepare("SELECT * FROM rooms WHERE id = ?");
$stmt->execute([$roomId]);
$room = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$room) {
    http_response_code(404);
    exit("Kamar tidak ditemukan.");
}

$flash = null;

// Proses Pengajuan Booking
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'book_room') {
    if (!isset($_SESSION['user'])) {
        header("Location: login.php?redirect=" . urlencode("room_detail.php?id=" . $roomId));
        exit;
    }

    if (($_SESSION['user']['role'] ?? '') !== 'tenant') {
        $flash = ['type' => 'error', 'msg' => 'Akun Admin tidak dapat melakukan pemesanan kamar. Silakan login sebagai penghuni.'];
    } elseif ($room['status'] !== 'Tersedia') {
        $flash = ['type' => 'error', 'msg' => 'Maaf, kamar ini sedang tidak tersedia untuk dibooking.'];
    } else {
        $userId = (int) $_SESSION['user']['id'];
        $startDate = $_POST['start_date'] ?? '';
        $durasi = max(1, (int) ($_POST['durasi_bulan'] ?? 1));
        $catatan = trim($_POST['catatan'] ?? '');

        // Cek apakah user sudah punya pengajuan Pending di kamar yang sama
        $cek = $pdo->prepare("SELECT COUNT(*) FROM bookings WHERE user_id = ? AND room_id = ? AND status = 'Pending'");
        $cek->execute([$userId, $roomId]);

        if ($cek->fetchColumn() > 0) {
            $flash = ['type' => 'error', 'msg' => 'Kamu sudah mengajukan booking untuk kamar ini dan sedang menunggu konfirmasi admin.'];
        } elseif ($startDate === '' || strtotime($startDate) < strtotime(date('Y-m-d'))) {
            $flash = ['type' => 'error', 'msg' => 'Pilih tanggal masuk minimal hari ini atau setelahnya.'];
        } else {
            $ins = $pdo->prepare("
                INSERT INTO bookings (user_id, room_id, start_date, durasi_bulan, catatan, status, created_at)
                VALUES (?, ?, ?, ?, ?, 'Pending', NOW())
            ");
            $ins->execute([$userId, $roomId, $startDate, $durasi, $catatan]);
            $flash = ['type' => 'success', 'msg' => 'Pengajuan booking berhasil dikirim! Admin akan segera memverifikasi pesananmu.'];
        }
    }
}

$chips = array_filter(array_map('trim', explode(',', $room['fasilitas'] ?? 'Wi-Fi, Kasur, Lemari')));
$gambar = !empty($room['gambar']) ? 'assets/img/' . $room['gambar'] : 'https://images.unsplash.com/photo-1522708323590-d24dbb6b0267?auto=format&fit=crop&w=1000&q=80';
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= e($room['nama_kost']) ?> | RuangVibe</title>
    <link rel="stylesheet" href="assets/css/style.css">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css">
    <link href="https://fonts.googleapis.com/css2?family=DM+Sans:wght@400;500;600;700&family=Manrope:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <style>
        .detail-wrap { max-width: 1180px; margin: 40px auto 80px; padding: 0 24px; display: grid; grid-template-columns: 1.35fr 1fr; gap: 36px; align-items: start; }
        @media (max-width: 900px) { .detail-wrap { grid-template-columns: 1fr; } }
        .detail-hero-img { width: 100%; height: 420px; object-fit: cover; border-radius: 26px; display: block; }
        .detail-card { background: #fff; padding: 32px; border-radius: 26px; box-shadow: 0 10px 30px rgba(0,0,0,.04); }
        .booking-card { background: #fff; padding: 32px; border-radius: 26px; position: sticky; top: 24px; border: 1.5px solid #E5E7EB; }
        .chip { display: inline-flex; align-items: center; gap: 6px; background: #F5F5F0; padding: 8px 14px; border-radius: 12px; font-size: 13px; font-weight: 600; margin: 4px 6px 4px 0; }
        .form-group { margin-bottom: 16px; }
        .form-group label { display: block; font-size: 13px; font-weight: 700; margin-bottom: 6px; color: #1E293B; }
        .form-control { width: 100%; padding: 12px 14px; border: 1.5px solid #E2E8F0; border-radius: 14px; font-family: inherit; font-size: 14px; box-sizing: border-box; }
        .form-control:focus { outline: none; border-color: #8EC5B4; }
        .btn-book { width: 100%; background: #1A362D; color: #fff; border: none; padding: 15px; border-radius: 14px; font-size: 15px; font-weight: 700; cursor: pointer; transition: .2s; }
        .btn-book:hover { background: #8EC5B4; color: #0F172A; }
        .btn-book:disabled { background: #CBD5E1; color: #64748B; cursor: not-allowed; }
        .summary-box { background: #F5F5F0; padding: 16px; border-radius: 16px; margin: 18px 0; font-size: 14px; }
        .alert-box { padding: 14px 18px; border-radius: 14px; margin-bottom: 20px; font-size: 14px; font-weight: 600; }
        .alert-success { background: #DCFCE7; color: #166534; }
        .alert-error { background: #FEE2E2; color: #991B1B; }
    </style>
</head>
<body>

<nav class="navbar">
    <a href="index.php" class="logo">
        <span class="logo-icon"><i class="fa-solid fa-house"></i></span>
        Ruang<span>Vibe.</span>
    </a>
    <div class="nav-actions" style="display:flex;align-items:center;gap:16px;">
        <a href="index.php">Beranda</a>
        <?php if (isset($_SESSION['user'])): ?>
            <?php if ($_SESSION['user']['role'] === 'admin'): ?>
                <a href="admin/dashboard.php" class="btn-outline">Dashboard Admin</a>
            <?php else: ?>
                <a href="my_bookings.php" class="btn-outline">Booking Saya</a>
            <?php endif; ?>
        <?php else: ?>
            <a href="login.php" class="btn-outline">Login</a>
        <?php endif; ?>
    </div>
</nav>

<div class="detail-wrap">
    <!-- Kolom Kiri: Info Kamar -->
    <div>
        <a href="index.php" style="display:inline-flex;align-items:center;gap:8px;text-decoration:none;color:#475569;font-weight:600;margin-bottom:18px;">
            <i class="fa-solid fa-arrow-left"></i> Kembali ke Katalog
        </a>

        <img src="<?= e($gambar) ?>" alt="<?= e($room['nama_kost']) ?>" class="detail-hero-img">

        <div class="detail-card" style="margin-top:24px;">
            <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:10px;">
                <span class="section-tag" style="margin:0;"><?= e($room['tipe'] ?? 'Kost Modern') ?></span>
                <span style="padding:6px 14px;border-radius:999px;font-size:12px;font-weight:800;background:<?= $room['status'] === 'Tersedia' ? '#DCFCE7;color:#166534' : '#FEE2E2;color:#991B1B' ?>;">
                    <?= e($room['status']) ?>
                </span>
            </div>

            <h1 style="font-family:Manrope;font-size:34px;font-weight:800;margin:12px 0;">
                <?= e($room['nama_kost']) ?>
            </h1>

            <p style="color:#475569;line-height:1.7;font-size:15px;">
                <?= nl2br(e($room['deskripsi'] ?? 'Hunian nyaman, bersih, dan strategis dengan suasana estetik untuk mendukung produktivitasmu sehari-hari.')) ?>
            </p>

            <hr style="border:none;border-top:1px solid #F1F5F9;margin:24px 0;">

            <h3 style="font-family:Manrope;font-size:18px;margin-bottom:12px;">Fasilitas Termasuk</h3>
            <div>
                <?php foreach ($chips as $c): ?>
                    <span class="chip"><i class="fa-solid fa-circle-check" style="color:#8EC5B4;"></i> <?= e($c) ?></span>
                <?php endforeach; ?>
            </div>
        </div>
    </div>

    <!-- Kolom Kanan: Kartu Form Booking -->
    <div class="booking-card">
        <div style="font-size:13px;color:#64748B;font-weight:600;">Harga Sewa</div>
        <div style="font-family:Manrope;font-size:30px;font-weight:800;color:#0F172A;margin-bottom:20px;">
            Rp <?= number_format((float)$room['harga'], 0, ',', '.') ?>
            <span style="font-size:14px;font-weight:500;color:#64748B;">/ bulan</span>
        </div>

        <?php if ($flash): ?>
            <div class="alert-box alert-<?= e($flash['type']) ?>">
                <?= e($flash['msg']) ?>
                <?php if ($flash['type'] === 'success'): ?>
                    <div style="margin-top:8px;">
                        <a href="my_bookings.php" style="color:#166534;text-decoration:underline;">Lihat Status Booking &rarr;</a>
                    </div>
                <?php endif; ?>
            </div>
        <?php endif; ?>

        <form method="POST">
            <input type="hidden" name="action" value="book_room">

            <div class="form-group">
                <label>Tanggal Mulai Masuk</label>
                <input type="date" name="start_date" class="form-control" min="<?= date('Y-m-d') ?>" value="<?= date('Y-m-d', strtotime('+1 day')) ?>" required>
            </div>

            <div class="form-group">
                <label>Durasi Sewa Awal</label>
                <select name="durasi_bulan" id="durasiSelect" class="form-control" onchange="hitungTotal()">
                    <option value="1">1 Bulan</option>
                    <option value="3">3 Bulan</option>
                    <option value="6">6 Bulan</option>
                    <option value="12">12 Bulan (1 Tahun)</option>
                </select>
            </div>

            <div class="form-group">
                <label>Catatan untuk Pengelola (Opsional)</label>
                <textarea name="catatan" rows="2" class="form-control" placeholder="Contoh: Rencana survei jam 4 sore, bawa motor..."></textarea>
            </div>

            <div class="summary-box">
                <div style="display:flex;justify-content:space-between;margin-bottom:6px;">
                    <span>Sewa (<span id="lblDurasi">1</span> bulan)</span>
                    <strong id="lblTotal">Rp <?= number_format((float)$room['harga'], 0, ',', '.') ?></strong>
                </div>
                <div style="font-size:12px;color:#64748B;">
                    *Pembayaran dilakukan setelah pengajuan disetujui admin.
                </div>
            </div>

            <?php if (!isset($_SESSION['user'])): ?>
                <a href="login.php?redirect=<?= urlencode('room_detail.php?id=' . $roomId) ?>" class="btn-book" style="display:block;text-align:center;text-decoration:none;">
                    Login untuk Booking
                </a>
            <?php elseif ($room['status'] !== 'Tersedia'): ?>
                <button type="button" class="btn-book" disabled>Kamar Tidak Tersedia</button>
            <?php else: ?>
                <button type="submit" class="btn-book">
                    Ajukan Sewa Sekarang <i class="fa-solid fa-arrow-right"></i>
                </button>
            <?php endif; ?>
        </form>
    </div>
</div>

<script>
const hargaPerBulan = <?= (float) $room['harga'] ?>;
function hitungTotal() {
    const durasi = parseInt(document.getElementById('durasiSelect').value) || 1;
    const total = hargaPerBulan * durasi;
    document.getElementById('lblDurasi').innerText = durasi;
    document.getElementById('lblTotal').innerText = 'Rp ' + total.toLocaleString('id-ID');
}
</script>
</body>
</html>