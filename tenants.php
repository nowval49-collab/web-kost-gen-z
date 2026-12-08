<?php

require_once '../config/database.php';
require_once '../config/functions.php';

requireLogin();

if (($_SESSION['user']['role'] ?? '') !== 'admin') {
    http_response_code(403);
    exit("Akses ditolak.");
}

$flash = null;

// Aksi Konfirmasi Booking / Check-Out Penghuni
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';
    $bookingId = (int) ($_POST['booking_id'] ?? 0);
    $roomId = (int) ($_POST['room_id'] ?? 0);

    if ($action === 'approve_booking' && $bookingId > 0) {
        $pdo->prepare("UPDATE bookings SET status = 'Approved' WHERE id = ?")->execute([$bookingId]);
        if ($roomId > 0) {
            $pdo->prepare("UPDATE rooms SET status = 'Terisi' WHERE id = ?")->execute([$roomId]);
        }
        $flash = ['type' => 'success', 'msg' => 'Penghuni disetujui masuk & status kamar diperbarui menjadi Terisi.'];
    } elseif ($action === 'checkout_tenant' && $bookingId > 0) {
        $pdo->prepare("UPDATE bookings SET status = 'Selesai' WHERE id = ?")->execute([$bookingId]);
        if ($roomId > 0) {
            $pdo->prepare("UPDATE rooms SET status = 'Tersedia' WHERE id = ?")->execute([$roomId]);
        }
        $flash = ['type' => 'success', 'msg' => 'Proses check-out selesai & kamar kembali Tersedia.'];
    }
}

$search = trim($_GET['q'] ?? '');

$sql = "
    SELECT 
        users.id AS user_id,
        users.name,
        users.email,
        bookings.id AS booking_id,
        bookings.room_id,
        bookings.start_date,
        bookings.status AS booking_status,
        rooms.nama_kost AS nama_kamar
    FROM users
    LEFT JOIN bookings ON bookings.id = (
        SELECT b2.id FROM bookings b2 
        WHERE b2.user_id = users.id 
        ORDER BY b2.id DESC LIMIT 1
    )
    LEFT JOIN rooms ON bookings.room_id = rooms.id
    WHERE users.role = 'tenant'
";

if ($search !== '') {
    $sql .= " AND (users.name LIKE :q OR users.email LIKE :q OR rooms.nama_kost LIKE :q)";
}
$sql .= " ORDER BY users.id DESC";

$stmt = $pdo->prepare($sql);
if ($search !== '') {
    $stmt->bindValue(':q', '%' . $search . '%');
}
$stmt->execute();
$tenants = $stmt->fetchAll(PDO::FETCH_ASSOC);
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Data Penghuni | RuangVibe</title>
    <link rel="stylesheet" href="../assets/css/style.css">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css">
    <link href="https://fonts.googleapis.com/css2?family=DM+Sans:wght@400;500;600;700&family=Manrope:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <style>
        .avatar-circle { width: 42px; height: 42px; border-radius: 50%; background: #8EC5B4; color: #0F172A; font-weight: 800; display: inline-flex; align-items: center; justify-content: center; font-family: Manrope; font-size: 16px; flex-shrink: 0; }
        .rv-badge { padding: 6px 14px; border-radius: 999px; font-size: 12px; font-weight: 700; display: inline-block; }
        .st-aktif { background: #DCFCE7; color: #166534; }
        .st-pending { background: #FEF3C7; color: #92400E; }
        .st-kosong { background: #F1F5F9; color: #475569; }
        .search-box { display: flex; gap: 10px; max-width: 380px; width: 100%; }
        .search-input { flex: 1; padding: 11px 16px; border: 1.5px solid #E2E8F0; border-radius: 14px; font-family: inherit; font-size: 14px; }
        .search-input:focus { outline: none; border-color: #8EC5B4; }
        .rv-btn-sm { padding: 8px 14px; border-radius: 10px; font-size: 12px; border: none; cursor: pointer; font-weight: 700; }
        .rv-alert { padding: 15px 22px; border-radius: 16px; margin-top: 25px; font-weight: 600; background: #DCFCE7; color: #166534; }
    </style>
</head>
<body>

<nav class="navbar">
    <a href="../index.php" class="logo">
        <span class="logo-icon"><i class="fa-solid fa-house"></i></span>
        Ruang<span>Vibe.</span>
    </a>
    <div class="nav-actions" style="display:flex;align-items:center;gap:18px;">
        <a href="dashboard.php">Dashboard</a>
        <a href="rooms.php">Kamar</a>
        <a href="tenants.php" style="font-weight:700;color:#8EC5B4;">Penghuni</a>
        <a href="invoices.php">Tagihan</a>
        <a href="laporan_pendapatan.php">Hasil Laporan</a>
        <a href="maintenance.php">Maintenance</a>
        <a href="../logout.php" class="btn-outline">Logout</a>
    </div>
</nav>

<section class="rooms-section" style="padding-top:60px">
    <span class="section-tag">TENANT DIRECTORY</span>
    <h2 style="font-family:Manrope;font-size:40px;font-weight:800;margin:8px 0 0;">
        Data <span style="color:#8EC5B4">Penghuni.</span>
    </h2>
    <p style="color:var(--muted);margin-top:10px">
        Kelola akun penghuni aktif, penempatan kamar, dan proses check-in / check-out.
    </p>

    <?php if ($flash): ?>
        <div class="rv-alert"><?= e($flash['msg']) ?></div>
    <?php endif; ?>

    <div style="background:white;padding:30px;border-radius:25px;margin-top:35px;overflow-x:auto;">
        <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:15px;margin-bottom:25px;">
            <h3 style="margin:0;">Total Penghuni Terdaftar (<?= count($tenants) ?>)</h3>
            <form method="GET" class="search-box">
                <input type="text" name="q" value="<?= e($search) ?>" class="search-input" placeholder="Cari nama, email, atau kamar...">
                <button type="submit" style="background:#1E293B;color:#fff;border:none;padding:0 18px;border-radius:14px;cursor:pointer;">
                    <i class="fa-solid fa-magnifying-glass"></i>
                </button>
            </form>
        </div>

        <table style="width:100%;border-collapse:collapse;min-width:760px;">
            <thead>
                <tr style="background:#F5F5F0">
                    <th style="padding:15px;text-align:left">Penghuni</th>
                    <th style="padding:15px;text-align:left">Kamar Ditempati</th>
                    <th style="padding:15px;text-align:left">Tanggal Masuk</th>
                    <th style="padding:15px;text-align:left">Status Hunian</th>
                    <th style="padding:15px;text-align:left">Aksi</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($tenants)): ?>
                    <tr>
                        <td colspan="5" style="padding:30px;text-align:center;color:var(--muted);">
                            Data penghuni tidak ditemukan.
                        </td>
                    </tr>
                <?php else: ?>
                    <?php foreach ($tenants as $tn): ?>
                        <?php
                            $initial = strtoupper(mb_substr($tn['name'], 0, 1));
                            $bStatus = $tn['booking_status'] ?? '';
                            $badgeClass = 'st-kosong';
                            $badgeLabel = 'Belum Booking';

                            if ($bStatus === 'Approved' || $bStatus === 'Aktif') {
                                $badgeClass = 'st-aktif';
                                $badgeLabel = 'Menghuni';
                            } elseif ($bStatus === 'Pending') {
                                $badgeClass = 'st-pending';
                                $badgeLabel = 'Pending Masuk';
                            } elseif ($bStatus === 'Selesai') {
                                $badgeClass = 'st-kosong';
                                $badgeLabel = 'Alumni / Check-Out';
                            }
                        ?>
                        <tr>
                            <td style="padding:15px;border-bottom:1px solid #eee;">
                                <div style="display:flex;align-items:center;gap:12px;">
                                    <div class="avatar-circle"><?= e($initial) ?></div>
                                    <div>
                                        <div style="font-weight:700;color:#0F172A;"><?= e($tn['name']) ?></div>
                                        <div style="font-size:13px;color:var(--muted);"><?= e($tn['email']) ?></div>
                                    </div>
                                </div>
                            </td>
                            <td style="padding:15px;border-bottom:1px solid #eee;font-weight:600;">
                                <?= !empty($tn['nama_kamar']) ? e($tn['nama_kamar']) : '<span style="color:var(--muted);font-weight:400;">-</span>' ?>
                            </td>
                            <td style="padding:15px;border-bottom:1px solid #eee;">
                                <?= !empty($tn['start_date']) ? e(date('d M Y', strtotime($tn['start_date']))) : '-' ?>
                            </td>
                            <td style="padding:15px;border-bottom:1px solid #eee;">
                                <span class="rv-badge <?= $badgeClass ?>"><?= e($badgeLabel) ?></span>
                            </td>
                            <td style="padding:15px;border-bottom:1px solid #eee;">
                                <?php if ($bStatus === 'Pending'): ?>
                                    <form method="POST" style="margin:0;">
                                        <input type="hidden" name="action" value="approve_booking">
                                        <input type="hidden" name="booking_id" value="<?= (int)$tn['booking_id'] ?>">
                                        <input type="hidden" name="room_id" value="<?= (int)$tn['room_id'] ?>">
                                        <button type="submit" class="rv-btn-sm" style="background:#8EC5B4;color:#0F172A;">
                                            <i class="fa-solid fa-check"></i> Setujui Masuk
                                        </button>
                                    </form>
                                <?php elseif ($bStatus === 'Approved' || $bStatus === 'Aktif'): ?>
                                    <form method="POST" style="margin:0;" onsubmit="return confirm('Konfirmasi check-out untuk <?= e($tn['name']) ?>?');">
                                        <input type="hidden" name="action" value="checkout_tenant">
                                        <input type="hidden" name="booking_id" value="<?= (int)$tn['booking_id'] ?>">
                                        <input type="hidden" name="room_id" value="<?= (int)$tn['room_id'] ?>">
                                        <button type="submit" class="rv-btn-sm" style="background:#FEE2E2;color:#991B1B;">
                                            Check-Out
                                        </button>
                                    </form>
                                <?php else: ?>
                                    <span style="font-size:12px;color:var(--muted);">-</span>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</section>

</body>
</html>