<?php
require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/config/functions.php';

requireLogin('login.php');

if (isAdmin()) {
    header('Location: admin/dashboard.php');
    exit;
}

$user     = $_SESSION['user'] ?? [];
$userId   = (int) ($user['id_user'] ?? $user['id'] ?? 0);
$userName = trim((string) ($user['nama_lengkap'] ?? $user['nama'] ?? $user['name'] ?? 'Penghuni'));
$userHp   = trim((string) ($user['no_hp'] ?? $user['no_wa'] ?? $user['telepon'] ?? ''));
$flash    = null;

if (isset($_GET['success']) || ($_GET['booking'] ?? '') === 'success') {
    $flash = [
        'type' => 'success',
        'msg'  => 'Pengajuan booking berhasil dikirim! Unit kamar dikunci sementara selama 24 jam menunggu konfirmasi pemilik kost.'
    ];
}

// Deteksi kolom aktual tabel `booking` di database db_kost_indah
$bookingCols   = [];
try {
    $bookingCols = $pdo->query("SHOW COLUMNS FROM booking")->fetchAll(PDO::FETCH_COLUMN);
} catch (Throwable $e) {
    $bookingCols = [];
}

$pkCol     = in_array('id_booking', $bookingCols, true) ? 'id_booking' : (in_array('id', $bookingCols, true) ? 'id' : 'id_booking');
$statusCol = in_array('status_booking', $bookingCols, true) ? 'status_booking' : (in_array('status', $bookingCols, true) ? 'status' : 'status_booking');
$userCol   = in_array('id_user', $bookingCols, true) ? 'id_user' : (in_array('user_id', $bookingCols, true) ? 'user_id' : '');

// Susun filter kepemilikan booking (berdasarkan id_user, nama pemesan, atau nomor HP)
$ownerConds  = [];
$ownerParams = [];

if ($userCol !== '' && $userId > 0) {
    $ownerConds[]  = "b.{$userCol} = ?";
    $ownerParams[] = $userId;
}
foreach (['nama_pemesan', 'nama_lengkap', 'nama'] as $colNama) {
    if (in_array($colNama, $bookingCols, true) && $userName !== '') {
        $ownerConds[]  = "b.{$colNama} = ?";
        $ownerParams[] = $userName;
        break;
    }
}
foreach (['no_wa', 'no_hp', 'telepon'] as $colHp) {
    if (in_array($colHp, $bookingCols, true) && $userHp !== '') {
        $ownerConds[]  = "b.{$colHp} = ?";
        $ownerParams[] = $userHp;
        break;
    }
}

// Proses pembatalan pengajuan jika status masih Menunggu
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'cancel_booking' && !empty($bookingCols) && !empty($ownerConds)) {
    $bookingId = (int) ($_POST['booking_id'] ?? 0);
    if ($bookingId > 0) {
        try {
            $sqlCheck  = "SELECT b.* FROM booking b WHERE b.{$pkCol} = ? AND (" . implode(' OR ', $ownerConds) . ") LIMIT 1";
            $stmtCheck = $pdo->prepare($sqlCheck);
            $stmtCheck->execute(array_merge([$bookingId], $ownerParams));
            $rowBk = $stmtCheck->fetch(PDO::FETCH_ASSOC);

            if ($rowBk) {
                $stNow = strtolower(trim((string) ($rowBk[$statusCol] ?? '')));
                if (in_array($stNow, ['menunggu', 'pending'], true)) {
                    $pdo->prepare("DELETE FROM booking WHERE {$pkCol} = ?")->execute([$bookingId]);

                    $idKamarBatal = (int) ($rowBk['id_kamar'] ?? 0);
                    if ($idKamarBatal > 0) {
                        $pdo->prepare("UPDATE kamar SET status = 'kosong' WHERE id_kamar = ? AND kapasitas = 1 AND status = 'dibooking'")
                            ->execute([$idKamarBatal]);
                    }

                    $flash = ['type' => 'success', 'msg' => 'Pengajuan booking berhasil dibatalkan.'];
                }
            }
        } catch (Throwable $e) {
            $flash = ['type' => 'error', 'msg' => 'Gagal membatalkan booking: ' . $e->getMessage()];
        }
    }
}

// Ambil seluruh daftar booking penghuni
$bookings = [];
if (!empty($bookingCols) && !empty($ownerConds)) {
    try {
        $sql = "
            SELECT 
                b.*,
                k.no_kamar,
                k.kapasitas,
                t.nama_tipe
            FROM booking b
            LEFT JOIN kamar k ON b.id_kamar = k.id_kamar
            LEFT JOIN tipe_kamar t ON k.id_tipe = t.id_tipe
            WHERE " . implode(' OR ', $ownerConds) . "
            ORDER BY b.{$pkCol} DESC
        ";
        $stmt = $pdo->prepare($sql);
        $stmt->execute($ownerParams);
        $bookings = $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
        $bookings = [];
    }
}

$waOwner = '6281254690655';
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Status Booking Saya | Kost Indah Putri</title>
    <link rel="stylesheet" href="assets/css/style.css">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css">
    <link href="https://fonts.googleapis.com/css2?family=DM+Sans:wght@400;500;600;700&family=Manrope:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <style>
        .alert-box {
            padding: 15px 20px;
            border-radius: 16px;
            margin-top: 24px;
            font-weight: 600;
            display: flex;
            align-items: center;
            gap: 10px;
        }
        .alert-success { background: #DCFCE7; color: #166534; }
        .alert-error   { background: #FEE2E2; color: #991B1B; }
        .status-pill {
            padding: 6px 13px;
            border-radius: 999px;
            font-size: 12px;
            font-weight: 800;
            display: inline-block;
        }
        .pill-approved { background: #DCFCE7; color: #166534; }
        .pill-pending  { background: #FEF3C7; color: #92400E; }
        .pill-rejected { background: #FEE2E2; color: #991B1B; }
        .pill-other    { background: #DBEAFE; color: #1E40AF; }
        .meta-row {
            display: flex;
            justify-content: space-between;
            align-items: center;
            padding: 9px 0;
            border-bottom: 1px solid #F1F5F9;
            font-size: 13.5px;
        }
        .meta-row span { color: #64748B; }
        .meta-row strong { color: #0F172A; }
    </style>
</head>
<body>

<nav class="navbar">
    <a href="index.php" class="logo">
        <span class="logo-icon"><i class="fa-solid fa-house"></i></span>
        Kost<span>Indah.</span>
    </a>

    <div class="nav-menu">
        <a href="index.php#explore">Pilih Kamar</a>
        <a href="dashboard.php">Dashboard</a>
        <a href="my_bookings.php" style="font-weight:700;color:#1A362D;">Status Booking</a>
        <a href="pengaduan.php">Keluhan</a>
    </div>

    <div class="nav-actions" style="display:flex;align-items:center;gap:14px;">
        <span style="font-size:14px;font-weight:600;color:#334155;">Halo, <?= e($userName) ?></span>
        <a href="logout.php" class="btn-outline">Logout</a>
    </div>
</nav>

<section class="rooms-section" style="padding-top:50px;padding-bottom:80px;">
    <div style="display:flex;justify-content:space-between;align-items:flex-end;flex-wrap:wrap;gap:20px;">
        <div>
            <span class="section-tag">RIWAYAT PEMESANAN KAMAR</span>
            <h1 style="font-family:Manrope;font-size:38px;font-weight:800;margin:8px 0 0;">
                Status <span style="color:#8EC5B4">Booking Saya.</span>
            </h1>
            <p style="color:var(--muted);margin-top:8px;">
                Pantau konfirmasi pemesanan kamar Anda di Kost Putri Indah Sebayan.
            </p>
        </div>

        <a href="index.php#explore" class="btn-primary">
            <i class="fa-solid fa-plus"></i> Ajukan Booking Baru
        </a>
    </div>

    <?php if ($flash): ?>
        <div class="alert-box <?= $flash['type'] === 'error' ? 'alert-error' : 'alert-success' ?>">
            <i class="fa-solid <?= $flash['type'] === 'error' ? 'fa-circle-exclamation' : 'fa-circle-check' ?>"></i>
            <?= e($flash['msg']) ?>
        </div>
    <?php endif; ?>

    <div class="room-grid" style="margin-top:34px;">
        <?php if (empty($bookings)): ?>
            <div style="grid-column:1/-1;background:#FFFFFF;padding:50px 30px;border-radius:26px;text-align:center;">
                <i class="fa-solid fa-calendar-check" style="font-size:42px;color:#8EC5B4;margin-bottom:14px;"></i>
                <h3 style="font-family:Manrope;font-size:22px;margin:0 0 8px;">Belum ada pengajuan booking</h3>
                <p style="color:var(--muted);margin-bottom:22px;">
                    Silakan pilih Tipe Kamar 1 Kasur atau Tipe Kamar 2 Kasur untuk mulai memesan.
                </p>
                <a href="index.php#explore" class="btn-primary">
                    Pilih Kamar Sekarang <i class="fa-solid fa-arrow-right"></i>
                </a>
            </div>
        <?php else: ?>
            <?php foreach ($bookings as $b): ?>
                <?php
                    $idBk      = (int) ($b[$pkCol] ?? 0);
                    $statusRaw = strtolower(trim((string) ($b[$statusCol] ?? 'menunggu')));
                    $pillClass = 'pill-pending';
                    $badgeTop  = 'soon';

                    if (in_array($statusRaw, ['dikonfirmasi', 'disetujui', 'approved', 'aktif'], true)) {
                        $pillClass = 'pill-approved';
                        $badgeTop  = 'available';
                    } elseif (in_array($statusRaw, ['ditolak', 'batal', 'dibatalkan'], true)) {
                        $pillClass = 'pill-rejected';
                    } elseif ($statusRaw === 'selesai') {
                        $pillClass = 'pill-other';
                        $badgeTop  = 'available';
                    }

                    $kapasitas  = (int) ($b['kapasitas'] ?? 2);
                    $is1Kasur   = ($kapasitas === 1 || stripos($b['nama_tipe'] ?? '', '1') !== false);
                    $noKamar    = $b['no_kamar'] ?? '-';
                    $judulKamar = ($is1Kasur ? 'Tipe Kamar 1 Kasur' : 'Tipe Kamar 2 Kasur') . ($noKamar !== '-' ? " (Unit {$noKamar})" : '');
                    $gambar     = $is1Kasur ? 'assets/img/kamar-1-kasur.jpeg' : 'assets/img/kamar-2-kasur.jpeg';

                    $tglRaw   = $b['tanggal_masuk'] ?? $b['tgl_masuk'] ?? $b['created_at'] ?? '';
                    $tglMasuk = $tglRaw !== '' ? date('d M Y', strtotime($tglRaw)) : '-';
                    $metode   = trim((string) ($b['metode_pembayaran'] ?? 'Uang Tunai'));
                    $total    = (float) ($b['total_bayar'] ?? 0);
                    $bukti    = trim((string) ($b['bukti_bayar'] ?? ''));

                    $waPesan = rawurlencode("Halo Pemilik Kost Indah Sebayan, saya {$userName} ingin konfirmasi booking #{$idBk} untuk Kamar {$noKamar} (Metode: {$metode}).");
                ?>
                <article class="room-card">
                    <div class="room-image">
                        <img src="<?= e($gambar) ?>" alt="<?= e($judulKamar) ?>" loading="lazy">
                        <span class="status-badge <?= $badgeTop ?>">
                            <span class="status-dot"></span>
                            <?= e(ucfirst($statusRaw)) ?>
                        </span>
                    </div>

                    <div class="room-info">
                        <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:8px;">
                            <span class="room-type">Booking #<?= $idBk ?></span>
                            <span class="status-pill <?= $pillClass ?>">
                                <?= e(ucfirst($statusRaw)) ?>
                            </span>
                        </div>

                        <h3 style="margin:6px 0 12px;"><?= e($judulKamar) ?></h3>

                        <div class="meta-row">
                            <span>Rencana Masuk</span>
                            <strong><?= e($tglMasuk) ?></strong>
                        </div>

                        <div class="meta-row">
                            <span>Metode Pembayaran</span>
                            <strong><?= e($metode) ?></strong>
                        </div>

                        <div class="meta-row" style="border-bottom:none;">
                            <span>Estimasi Biaya</span>
                            <strong><?= $total > 0 ? formatRupiah($total) : 'Rp 420.000' ?></strong>
                        </div>

                        <?php if ($bukti !== ''): ?>
                            <div style="margin-top:8px;">
                                <a href="<?= e($bukti) ?>" target="_blank" rel="noopener noreferrer" style="font-size:13px;font-weight:700;color:#1D4ED8;text-decoration:underline;">
                                    <i class="fa-solid fa-image"></i> Lihat Bukti Pembayaran QRIS
                                </a>
                            </div>
                        <?php endif; ?>

                        <div style="display:flex;gap:10px;margin-top:18px;flex-wrap:wrap;">
                            <a href="https://wa.me/<?= $waOwner ?>?text=<?= $waPesan ?>" target="_blank" rel="noopener noreferrer" class="btn-primary" style="flex:1;justify-content:center;padding:11px 14px;font-size:13px;">
                                <i class="fa-brands fa-whatsapp"></i> Konfirmasi WA
                            </a>

                            <?php if (in_array($statusRaw, ['menunggu', 'pending'], true)): ?>
                                <form method="POST" style="margin:0;" onsubmit="return confirm('Batalkan pengajuan booking Kamar <?= e($noKamar) ?>?');">
                                    <input type="hidden" name="action" value="cancel_booking">
                                    <input type="hidden" name="booking_id" value="<?= $idBk ?>">
                                    <button type="submit" style="background:#FEE2E2;color:#991B1B;border:none;padding:11px 14px;border-radius:12px;font-size:13px;font-weight:700;cursor:pointer;">
                                        Batalkan
                                    </button>
                                </form>
                            <?php endif; ?>
                        </div>
                    </div>
                </article>
            <?php endforeach; ?>
        <?php endif; ?>
    </div>
</section>

</body>
</html>