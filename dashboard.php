<?php
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/functions.php';

if (!isLoggedIn()) {
    header('Location: ../login.php');
    exit;
}

if (isAdmin()) {
    header('Location: ../admin/dashboard.php');
    exit;
}

cekBookingKedaluwarsa($pdo);
sinkronBookingDikonfirmasi($pdo);

$user     = $_SESSION['user'] ?? [];
$idUser   = (int) ($user['id_user'] ?? $user['id'] ?? 0);
$namaUser = trim((string) ($user['nama_lengkap'] ?? $user['nama'] ?? $user['username'] ?? 'Penghuni'));
$noHpUser = trim((string) ($user['no_hp'] ?? $user['no_wa'] ?? ''));

// Ambil tarif referensi dari tabel `tarif` (tanpa hardcode)
$masterTarif      = function_exists('ambilMasterTarif') ? ambilMasterTarif($pdo) : [];
$defaultNominalDb = (float) (($masterTarif['bulanan'] ?? 0) + ($masterTarif['wifi'] ?? 0));

// Pastikan id_user terdeteksi dari tabel pengguna
if ($idUser <= 0 && $namaUser !== '') {
    try {
        $stUid = $pdo->prepare("SELECT id_user FROM pengguna WHERE LOWER(TRIM(nama_lengkap)) = LOWER(?) OR LOWER(TRIM(username)) = LOWER(?) LIMIT 1");
        $stUid->execute([$namaUser, $namaUser]);
        $idUser = (int) $stUid->fetchColumn();
    } catch (Throwable $e) {
    }
}

// Pastikan tabel notifikasi tersedia
try {
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS notifikasi (
            id_notifikasi INT AUTO_INCREMENT PRIMARY KEY,
            id_user INT NOT NULL,
            id_keluhan INT NULL,
            judul VARCHAR(150) NOT NULL,
            pesan TEXT NOT NULL,
            is_read TINYINT(1) NOT NULL DEFAULT 0,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");
} catch (Throwable $e) {
}

// Proses tandai pesan notifikasi sudah dibaca
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['baca_notifikasi'])) {
    $idNotif = (int) ($_POST['id_notifikasi'] ?? 0);
    if ($idNotif > 0 && $idUser > 0) {
        try {
            $pdo->prepare("UPDATE notifikasi SET is_read = 1 WHERE id_notifikasi = ? AND id_user = ?")
                ->execute([$idNotif, $idUser]);
        } catch (Throwable $e) {
        }
    }
    header('Location: dashboard.php');
    exit;
}

// Ambil pesan pemberitahuan keluhan selesai yang belum dibaca
$pesanNotifikasi = [];
if ($idUser > 0) {
    try {
        $stNotif = $pdo->prepare("
            SELECT id_notifikasi, id_keluhan, judul, pesan, created_at
            FROM notifikasi
            WHERE id_user = ? AND is_read = 0
            ORDER BY id_notifikasi DESC
        ");
        $stNotif->execute([$idUser]);
        $pesanNotifikasi = $stNotif->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
        $pesanNotifikasi = [];
    }
}

// Deteksi kolom tabel booking
$bColsMeta = $pdo->query("SHOW COLUMNS FROM booking")->fetchAll(PDO::FETCH_ASSOC);
$bCols     = array_column($bColsMeta, 'Field');
$pkBooking = in_array('id_booking', $bCols, true) ? 'id_booking' : (in_array('id', $bCols, true) ? 'id' : $bCols[0]);
$stBooking = in_array('status_booking', $bCols, true) ? 'status_booking' : (in_array('status', $bCols, true) ? 'status' : 'status_booking');
$colTglBk  = in_array('tanggal_masuk', $bCols, true) ? 'tanggal_masuk' : 'tgl_masuk';

if (in_array('nama_penyewa', $bCols, true)) {
    $colNamaBk = 'nama_penyewa';
} elseif (in_array('nama_pemesan', $bCols, true)) {
    $colNamaBk = 'nama_pemesan';
} elseif (in_array('nama_lengkap', $bCols, true)) {
    $colNamaBk = 'nama_lengkap';
} else {
    $colNamaBk = 'nama';
}

// Ambil riwayat booking milik akun ini
if ($idUser > 0 && in_array('id_user', $bCols, true)) {
    $stmtBk = $pdo->prepare("
        SELECT b.*, k.no_kamar, k.kapasitas, t.nama_tipe
        FROM booking b
        LEFT JOIN kamar k ON b.id_kamar = k.id_kamar
        LEFT JOIN tipe_kamar t ON k.id_tipe = t.id_tipe
        WHERE b.id_user = ? OR LOWER(TRIM(b.{$colNamaBk})) = LOWER(?)
        ORDER BY b.{$pkBooking} DESC
    ");
    $stmtBk->execute([$idUser, $namaUser]);
} else {
    $stmtBk = $pdo->prepare("
        SELECT b.*, k.no_kamar, k.kapasitas, t.nama_tipe
        FROM booking b
        LEFT JOIN kamar k ON b.id_kamar = k.id_kamar
        LEFT JOIN tipe_kamar t ON k.id_tipe = t.id_tipe
        WHERE LOWER(TRIM(b.{$colNamaBk})) = LOWER(?)
        ORDER BY b.{$pkBooking} DESC
    ");
    $stmtBk->execute([$namaUser]);
}
$myBookings = $stmtBk->fetchAll(PDO::FETCH_ASSOC);

// Ambil booking paling terbaru untuk banner status
$latestBooking     = $myBookings[0] ?? null;
$bookingSudahBayar = null;
foreach ($myBookings as $bkItem) {
    $stItem = strtolower(trim((string) ($bkItem[$stBooking] ?? '')));
    if (in_array($stItem, ['sudah_bayar', 'dikonfirmasi', 'disetujui', 'approved'], true)) {
        $bookingSudahBayar = $bkItem;
        break;
    }
}

// Cari seluruh id_penyewa & kontrak aktif milik penghuni ini
$pCols     = array_column($pdo->query("SHOW COLUMNS FROM penyewa")->fetchAll(PDO::FETCH_ASSOC), 'Field');
$pkPenyewa = in_array('id_penyewa', $pCols, true) ? 'id_penyewa' : $pCols[0];
$colNamaP  = in_array('nama', $pCols, true) ? 'nama' : 'nama_lengkap';

$penyewaIds = [];
if ($idUser > 0 && in_array('id_user', $pCols, true)) {
    $stP = $pdo->prepare("SELECT {$pkPenyewa} FROM penyewa WHERE id_user = ?");
    $stP->execute([$idUser]);
    $penyewaIds = array_map('intval', $stP->fetchAll(PDO::FETCH_COLUMN));
}
if (empty($penyewaIds) && $namaUser !== '') {
    $stP = $pdo->prepare("SELECT {$pkPenyewa} FROM penyewa WHERE LOWER(TRIM({$colNamaP})) = LOWER(?)");
    $stP->execute([$namaUser]);
    $penyewaIds = array_map('intval', $stP->fetchAll(PDO::FETCH_COLUMN));
}
$penyewaIds = array_values(array_unique(array_filter($penyewaIds)));
$idPenyewa  = $penyewaIds[0] ?? 0;

$activeContract = null;
$allContracts   = [];
$myInvoices     = [];
$noKamarAktif   = '';

if (!empty($penyewaIds)) {
    $phPenyewa = implode(',', array_fill(0, count($penyewaIds), '?'));

    $stKs = $pdo->prepare("
        SELECT ks.*, k.no_kamar, k.kapasitas, t.nama_tipe
        FROM kontrak_sewa ks
        LEFT JOIN kamar k ON ks.id_kamar = k.id_kamar
        LEFT JOIN tipe_kamar t ON k.id_tipe = t.id_tipe
        WHERE ks.id_penyewa IN ({$phPenyewa})
        ORDER BY (ks.status = 'aktif') DESC, ks.id_kontrak DESC
    ");
    $stKs->execute($penyewaIds);
    $allContracts = $stKs->fetchAll(PDO::FETCH_ASSOC);

    foreach ($allContracts as $cItem) {
        if (strtolower(trim((string) ($cItem['status'] ?? ''))) === 'aktif') {
            $activeContract = $cItem;
            break;
        }
    }
    if ($activeContract && !empty($activeContract['no_kamar'])) {
        $noKamarAktif = trim((string) $activeContract['no_kamar']);
    }

    // Ambil seluruh tagihan & kuitansi milik penyewa ini beserta nama penyewa
    $stTb = $pdo->prepare("
        SELECT tb.*, p.{$colNamaP} AS nama_penyewa_tagihan, k.no_kamar AS no_kamar_tagihan
        FROM tagihan_bulanan tb
        JOIN kontrak_sewa ks ON tb.id_kontrak = ks.id_kontrak
        LEFT JOIN penyewa p ON ks.id_penyewa = p.{$pkPenyewa}
        LEFT JOIN kamar k ON ks.id_kamar = k.id_kamar
        WHERE ks.id_penyewa IN ({$phPenyewa})
        ORDER BY tb.jatuh_tempo ASC
    ");
    $stTb->execute($penyewaIds);
    $myInvoices = $stTb->fetchAll(PDO::FETCH_ASSOC);
}

if ($noKamarAktif === '' && !empty($myBookings[0]['no_kamar'])) {
    $noKamarAktif = trim((string) $myBookings[0]['no_kamar']);
}

// Kumpulkan seluruh nomor kamar & id_kamar milik user (dari semua kontrak & booking)
$userRoomNos = [];
$userRoomIds = [];
if ($noKamarAktif !== '') {
    $userRoomNos[] = strtoupper($noKamarAktif);
}
foreach ($allContracts as $cRow) {
    if (!empty($cRow['no_kamar'])) {
        $userRoomNos[] = strtoupper(trim((string) $cRow['no_kamar']));
    }
    if (!empty($cRow['id_kamar'])) {
        $userRoomIds[] = (int) $cRow['id_kamar'];
    }
}
foreach ($myBookings as $bkRow) {
    if (!empty($bkRow['no_kamar'])) {
        $userRoomNos[] = strtoupper(trim((string) $bkRow['no_kamar']));
    }
    if (!empty($bkRow['id_kamar'])) {
        $userRoomIds[] = (int) $bkRow['id_kamar'];
    }
}
$userRoomNos = array_values(array_unique(array_filter($userRoomNos)));
$userRoomIds = array_values(array_unique(array_filter($userRoomIds)));

// Ambil riwayat pengaduan fasilitas milik akun / penyewa / seluruh kamar penghuni ini
$myComplaints = [];
$klhReplyCol  = '';
$klhDateCol   = '';
$klhPkCol     = 'id_keluhan';

try {
    $klhCols = $pdo->query("SHOW COLUMNS FROM keluhan")->fetchAll(PDO::FETCH_COLUMN);
    if (!empty($klhCols)) {
        $klhPkCol = in_array('id_keluhan', $klhCols, true) ? 'id_keluhan' : (in_array('id', $klhCols, true) ? 'id' : $klhCols[0]);

        foreach (['tanggapan', 'balasan', 'respon', 'catatan_admin'] as $cRep) {
            if (in_array($cRep, $klhCols, true)) {
                $klhReplyCol = $cRep;
                break;
            }
        }
        foreach (['created_at', 'tanggal_lapor', 'tanggal', 'tgl_lapor', 'waktu'] as $cDt) {
            if (in_array($cDt, $klhCols, true)) {
                $klhDateCol = $cDt;
                break;
            }
        }

        $conds  = [];
        $params = [];

        if ($idUser > 0 && in_array('id_user', $klhCols, true)) {
            $conds[]  = "klh.id_user = ?";
            $params[] = $idUser;
        }
        if (!empty($penyewaIds) && in_array('id_penyewa', $klhCols, true)) {
            $phP      = implode(',', array_fill(0, count($penyewaIds), '?'));
            $conds[]  = "klh.id_penyewa IN ({$phP})";
            $params   = array_merge($params, $penyewaIds);
        }
        if ($namaUser !== '') {
            foreach (['nama_pelapor', 'nama_penyewa', 'nama'] as $cNm) {
                if (in_array($cNm, $klhCols, true)) {
                    $conds[]  = "LOWER(TRIM(klh.{$cNm})) = LOWER(?)";
                    $params[] = $namaUser;
                }
            }
        }
        if (!empty($userRoomNos) && in_array('no_kamar', $klhCols, true)) {
            $phNo     = implode(',', array_fill(0, count($userRoomNos), '?'));
            $conds[]  = "UPPER(TRIM(klh.no_kamar)) IN ({$phNo})";
            $params   = array_merge($params, $userRoomNos);
        }
        if (!empty($userRoomIds) && in_array('id_kamar', $klhCols, true)) {
            $phId     = implode(',', array_fill(0, count($userRoomIds), '?'));
            $conds[]  = "klh.id_kamar IN ({$phId})";
            $params   = array_merge($params, $userRoomIds);
        }

        if (!empty($conds)) {
            $orderByKlh = $klhDateCol !== '' ? "klh.{$klhDateCol} DESC, klh.{$klhPkCol} DESC" : "klh.{$klhPkCol} DESC";
            $sqlKlh     = "SELECT klh.* FROM keluhan klh WHERE (" . implode(' OR ', $conds) . ") ORDER BY {$orderByKlh}";
            $stKlh      = $pdo->prepare($sqlKlh);
            $stKlh->execute($params);
            $myComplaints = $stKlh->fetchAll(PDO::FETCH_ASSOC);
        }
    }
} catch (Throwable $e) {
    $myComplaints = [];
}

$waOwner = '6281254690655';

function labelTipeKamar(?int $kapasitas, ?string $namaTipe): string {
    $kap = (int) ($kapasitas ?? 1);
    if ($kap === 1 || stripos((string) $namaTipe, '1') !== false) {
        return 'Tipe Kamar 1 Kasur';
    }
    return 'Tipe Kamar 2 Kasur';
}
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Dashboard Penghuni | Kost Indah</title>
    <link rel="stylesheet" href="../assets/css/style.css?v=<?= time() ?>">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css">
    <link href="https://fonts.googleapis.com/css2?family=DM+Sans:wght@400;500;600;700&family=Manrope:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <style>
        .dash-wrap {
            max-width: 1120px;
            margin: 38px auto 80px;
            padding: 0 24px;
        }
        .notif-stack {
            display: flex;
            flex-direction: column;
            gap: 12px;
            margin-top: 22px;
        }
        .notif-banner {
            background: #ECFDF5;
            border: 1.5px solid #10B981;
            color: #064E3B;
            border-radius: 20px;
            padding: 18px 22px;
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 16px;
            flex-wrap: wrap;
            box-shadow: 0 8px 24px rgba(16, 185, 129, 0.08);
        }
        .paid-welcome-banner {
            background: #DCFCE7;
            border: 1.5px solid #16A34A;
            color: #14532D;
            border-radius: 22px;
            padding: 20px 24px;
            margin-top: 22px;
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 16px;
            flex-wrap: wrap;
        }
        .pending-welcome-banner {
            background: #FEF3C7;
            border: 1.5px solid #D97706;
            color: #78350F;
            border-radius: 22px;
            padding: 20px 24px;
            margin-top: 22px;
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 16px;
            flex-wrap: wrap;
        }
        .dash-stats {
            display: grid;
            grid-template-columns: repeat(3, 1fr);
            gap: 20px;
            margin: 26px 0 30px;
        }
        @media (max-width: 820px) {
            .dash-stats { grid-template-columns: 1fr; }
        }
        .stat-box {
            background: #FFFFFF;
            border-radius: 24px;
            padding: 24px 26px;
            border: 1px solid rgba(0,0,0,0.05);
            box-shadow: 0 10px 28px rgba(0,0,0,0.03);
        }
        .stat-box small {
            display: block;
            font-size: 11px;
            font-weight: 800;
            letter-spacing: 1.5px;
            color: #82B8A7;
            text-transform: uppercase;
            margin-bottom: 8px;
        }
        .stat-box h3 {
            font-family: 'Manrope', sans-serif;
            font-size: 23px;
            font-weight: 800;
            color: #0F172A;
            margin: 0 0 8px;
        }
        .stat-box p {
            font-size: 13px;
            color: #64748B;
            line-height: 1.55;
            margin: 0;
        }
        .panel-card {
            background: #FFFFFF;
            border-radius: 26px;
            padding: 28px 30px;
            border: 1px solid rgba(0,0,0,0.05);
            box-shadow: 0 12px 30px rgba(0,0,0,0.03);
            margin-bottom: 26px;
        }
        .panel-head {
            display: flex;
            justify-content: space-between;
            align-items: center;
            flex-wrap: wrap;
            gap: 12px;
            margin-bottom: 18px;
        }
        .panel-head h2 {
            font-family: 'Manrope', sans-serif;
            font-size: 21px;
            font-weight: 800;
            margin: 0 0 4px;
            color: #0F172A;
        }
        .panel-head p {
            margin: 0;
            font-size: 13.5px;
            color: #64748B;
        }
        .table-responsive {
            overflow-x: auto;
        }
        .dash-table {
            width: 100%;
            border-collapse: collapse;
            font-size: 13.5px;
        }
        .dash-table th {
            background: #F5F5F0;
            color: #1E293B;
            font-weight: 700;
            text-align: left;
            padding: 13px 16px;
        }
        .dash-table th:first-child { border-radius: 12px 0 0 12px; }
        .dash-table th:last-child { border-radius: 0 12px 12px 0; }
        .dash-table td {
            padding: 15px 16px;
            border-bottom: 1px solid #F1F5F9;
            color: #1E293B;
            vertical-align: middle;
        }
        .dash-table tr:last-child td { border-bottom: none; }
        .pill {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            padding: 5px 12px;
            border-radius: 999px;
            font-size: 12px;
            font-weight: 700;
        }
        .pill-green  { background: #DCFCE7; color: #166534; }
        .pill-amber  { background: #FEF3C7; color: #92400E; }
        .pill-red    { background: #FEE2E2; color: #991B1B; }
        .pill-blue   { background: #DBEAFE; color: #1E40AF; }
    </style>
</head>
<body>

<nav class="navbar">
    <a href="../index.php" class="logo">
        <span class="logo-icon"><i class="fa-solid fa-house"></i></span>
        Kost<span>Indah.</span>
    </a>

    <div class="nav-menu">
        <a href="../index.php">Beranda</a>
        <a href="../index.php#daftar-kamar">Pilih Kamar</a>
        <a href="../pengaduan.php">Lapor Keluhan</a>
        <a href="dashboard.php" style="color:#0F172A;font-weight:700;">Dashboard Saya</a>
    </div>

    <div class="nav-actions" style="display:flex;align-items:center;gap:12px;">
        <a href="../logout.php" class="btn-outline">Logout</a>
    </div>
</nav>

<div class="dash-wrap">
    <h1 style="font-family:Manrope;font-size:32px;font-weight:800;margin:0 0 6px;">
        Halo, <span style="color:#8EC5B4;"><?= e($namaUser) ?>!</span>
    </h1>
    <p style="color:#64748B;font-size:14px;margin:0;">
        Pantau status booking kamar, masa huni aktif, tenggat tagihan &amp; kuitansi digital, serta status konfirmasi pengaduan fasilitas Anda.
    </p>

    <!-- NOTIFIKASI PESAN MASUK DARI ADMIN (KELUHAN SELESAI DIPROSES) -->
    <?php if (!empty($pesanNotifikasi)): ?>
        <div class="notif-stack">
            <?php foreach ($pesanNotifikasi as $ntf): ?>
                <div class="notif-banner">
                    <div style="display:flex;align-items:flex-start;gap:14px;flex:1;min-width:250px;">
                        <div style="width:40px;height:40px;border-radius:12px;background:#10B981;color:#FFFFFF;display:flex;align-items:center;justify-content:center;flex-shrink:0;margin-top:2px;">
                            <i class="fa-solid fa-bell"></i>
                        </div>
                        <div>
                            <strong style="font-family:Manrope;font-size:15.5px;display:block;margin-bottom:4px;color:#064E3B;">
                                <?= e($ntf['judul']) ?>
                                <span style="font-size:11.5px;font-weight:600;color:#047857;margin-left:8px;">
                                    • <?= date('d M Y, H:i', strtotime((string) $ntf['created_at'])) ?> WIB
                                </span>
                            </strong>
                            <span style="font-size:13.5px;line-height:1.55;color:#065F46;display:block;">
                                <?= e($ntf['pesan']) ?>
                            </span>
                        </div>
                    </div>
                    <form method="POST" style="margin:0;">
                        <input type="hidden" name="id_notifikasi" value="<?= (int) $ntf['id_notifikasi'] ?>">
                        <button type="submit" name="baca_notifikasi" style="background:#1A362D;color:#FFFFFF;border:none;padding:9px 15px;border-radius:12px;font-size:12.5px;font-weight:700;cursor:pointer;display:inline-flex;align-items:center;gap:6px;">
                            <i class="fa-solid fa-check-double"></i> Tandai Sudah Dibaca
                        </button>
                    </form>
                </div>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>

    <!-- BANNER STATUS BOOKING TERBARU & NAMA PENYEWA -->
    <?php if ($latestBooking): ?>
        <?php
            $stLatest       = strtolower(trim((string) ($latestBooking[$stBooking] ?? 'menunggu')));
            $namaPenyewaTop = trim((string) ($latestBooking[$colNamaBk] ?? $latestBooking['nama_penyewa'] ?? $latestBooking['nama_pemesan'] ?? $namaUser));
            if ($namaPenyewaTop === '') $namaPenyewaTop = $namaUser;
            $noKmTop        = $latestBooking['no_kamar'] ?? ('#' . ($latestBooking['id_kamar'] ?? '-'));
            $tipeKmTop      = labelTipeKamar((int) ($latestBooking['kapasitas'] ?? 1), $latestBooking['nama_tipe'] ?? '');
            $tglMskTop      = date('d M Y', strtotime((string) ($latestBooking[$colTglBk] ?? 'now')));
            $isPaidTop      = in_array($stLatest, ['sudah_bayar', 'dikonfirmasi', 'disetujui', 'approved'], true);
        ?>
        <?php if ($isPaidTop): ?>
            <div class="paid-welcome-banner">
                <div style="display:flex;align-items:flex-start;gap:14px;">
                    <i class="fa-solid fa-circle-check" style="font-size:26px;color:#16A34A;margin-top:2px;"></i>
                    <div>
                        <strong style="font-size:15.5px;display:block;margin-bottom:3px;">
                            Booking Berhasil — Nama Penyewa: <?= e($namaPenyewaTop) ?> (Status: Sudah Bayar)
                        </strong>
                        <span style="font-size:13.5px;line-height:1.55;">
                            Pembayaran untuk <strong>Kamar <?= e((string) $noKmTop) ?> (<?= e($tipeKmTop) ?>)</strong> telah tercatat lunas. Anda diperbolehkan langsung menempati kamar mulai <strong><?= e($tglMskTop) ?></strong>.
                        </span>
                    </div>
                </div>
                <span class="pill pill-green" style="background:#16A34A;color:#FFFFFF;">
                    <i class="fa-solid fa-key"></i> Status Booking: Sudah Bayar
                </span>
            </div>
        <?php else: ?>
            <div class="pending-welcome-banner">
                <div style="display:flex;align-items:flex-start;gap:14px;">
                    <i class="fa-solid fa-clock" style="font-size:26px;color:#D97706;margin-top:2px;"></i>
                    <div>
                        <strong style="font-size:15.5px;display:block;margin-bottom:3px;">
                            Pengajuan Booking Diterima — Nama Penyewa: <?= e($namaPenyewaTop) ?>
                        </strong>
                        <span style="font-size:13.5px;line-height:1.55;">
                            Pesanan untuk <strong>Kamar <?= e((string) $noKmTop) ?> (<?= e($tipeKmTop) ?>)</strong> rencana masuk <strong><?= e($tglMskTop) ?></strong> sedang menunggu penyelesaian pembayaran / konfirmasi admin.
                        </span>
                    </div>
                </div>
                <span class="pill pill-amber" style="background:#D97706;color:#FFFFFF;">
                    <i class="fa-solid fa-hourglass-half"></i> Status Booking: Menunggu Pembayaran
                </span>
            </div>
        <?php endif; ?>
    <?php endif; ?>

    <!-- 3 KARTU RINGKASAN -->
    <div class="dash-stats">
        <div class="stat-box">
            <small>Status Kamar</small>
            <?php if ($activeContract): ?>
                <h3><?= e(labelTipeKamar((int) $activeContract['kapasitas'], $activeContract['nama_tipe'] ?? '')) ?></h3>
                <p>
                    Status: <strong style="color:#16A34A;">Sudah Bayar &amp; Aktif</strong> •
                    Masuk <strong><?= date('d M Y', strtotime($activeContract['tgl_mulai'])) ?></strong> •
                    Tenggat berikutnya <strong><?= date('d M Y', strtotime($activeContract['tgl_selesai'])) ?></strong>
                </p>
            <?php elseif ($bookingSudahBayar): ?>
                <h3>Sudah Bayar (Siap Huni)</h3>
                <p>Anda sudah melakukan pembayaran dan boleh menempati kamar yang telah dibooking.</p>
            <?php else: ?>
                <h3>Menunggu Pembayaran</h3>
                <p style="margin-bottom:14px;">Selesaikan pembayaran agar kamar langsung berstatus aktif.</p>
                <a href="../index.php#daftar-kamar" class="btn-primary" style="padding:9px 15px;font-size:12.5px;">
                    Pilih Kamar Lain <i class="fa-solid fa-arrow-right"></i>
                </a>
            <?php endif; ?>
        </div>

        <div class="stat-box">
            <small>Riwayat Booking</small>
            <h3><?= count($myBookings) ?> Pesanan</h3>
            <p>Booking dengan status <strong>Sudah Bayar</strong> otomatis aktif dan boleh langsung ditempati.</p>
        </div>

        <div class="stat-box">
            <small>Tagihan &amp; Kuitansi</small>
            <h3><?= count($myInvoices) ?> Transaksi</h3>
            <p>
                <?php if (!empty($myInvoices)): ?>
                    Tenggat terdekat: <strong><?= date('d M Y', strtotime($myInvoices[0]['jatuh_tempo'])) ?></strong> (Pengingat H-3 &amp; tenggang H+3 tanpa denda).
                <?php else: ?>
                    Pengingat H-3 &amp; masa tenggang H+3 tanpa denda.
                <?php endif; ?>
            </p>
        </div>
    </div>

    <!-- STATUS BOOKING KAMAR & NAMA PENYEWA -->
    <div class="panel-card">
        <div class="panel-head">
            <div>
                <h2>Status Booking Kamar</h2>
                <p>Daftar pengajuan booking kamar beserta nama penyewa dan status pembayaran terkini.</p>
            </div>
            <a href="../booking.php" class="btn-outline" style="font-size:13px;padding:10px 16px;">
                + Booking Kamar Baru
            </a>
        </div>

        <div class="table-responsive">
            <table class="dash-table">
                <thead>
                    <tr>
                        <th>Nama Penyewa</th>
                        <th>Unit &amp; Tipe Kamar</th>
                        <th>Rencana Masuk</th>
                        <th>Metode Bayar</th>
                        <th>Estimasi Total</th>
                        <th>Status Booking &amp; Izin Kamar</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (!empty($myBookings)): ?>
                        <?php foreach ($myBookings as $bk): ?>
                            <?php
                                $namaPenyewaRow = trim((string) ($bk[$colNamaBk] ?? $bk['nama_penyewa'] ?? $bk['nama_pemesan'] ?? $bk['nama_lengkap'] ?? $bk['nama'] ?? ''));
                                if ($namaPenyewaRow === '') {
                                    $namaPenyewaRow = $namaUser;
                                }

                                $st = strtolower(trim((string) ($bk[$stBooking] ?? 'menunggu')));
                                $badgeClass = 'pill-amber';
                                $labelSt    = 'Menunggu Pembayaran';
                                $ketIzin    = 'Menunggu konfirmasi / pelunasan pembayaran';

                                if ($st === 'sudah_bayar') {
                                    $badgeClass = 'pill-green';
                                    $labelSt    = 'Sudah Bayar';
                                    $ketIzin    = 'Sudah melakukan pembayaran • Boleh menempati kamar';
                                } elseif (in_array($st, ['dikonfirmasi', 'disetujui', 'approved'], true)) {
                                    $badgeClass = 'pill-green';
                                    $labelSt    = 'Sudah Bayar';
                                    $ketIzin    = 'Boleh menempati kamar';
                                } elseif (in_array($st, ['ditolak', 'dibatalkan', 'batal', 'kedaluwarsa'], true)) {
                                    $badgeClass = 'pill-red';
                                    $labelSt    = ucfirst($st);
                                    $ketIzin    = 'Pesanan dibatalkan / tidak aktif';
                                }
                            ?>
                            <tr>
                                <td>
                                    <strong><?= e($namaPenyewaRow) ?></strong>
                                    <div style="font-size:11.5px;color:#64748B;margin-top:2px;">
                                        ID Booking #<?= (int) ($bk[$pkBooking] ?? 0) ?>
                                    </div>
                                </td>
                                <td>
                                    <strong>Kamar #<?= (int) ($bk['id_kamar'] ?? 0) ?> — <?= e(labelTipeKamar((int) ($bk['kapasitas'] ?? 1), $bk['nama_tipe'] ?? '')) ?></strong>
                                </td>
                                <td><?= date('d M Y', strtotime((string) ($bk[$colTglBk] ?? 'now'))) ?></td>
                                <td><?= e($bk['metode_pembayaran'] ?? 'Transfer Bank BRI') ?></td>
                                <td><strong><?= formatRupiah((float) ($bk['total_bayar'] ?? $defaultNominalDb)) ?></strong></td>
                                <td>
                                    <span class="pill <?= $badgeClass ?>">
                                        <?php if ($st === 'sudah_bayar'): ?>
                                            <i class="fa-solid fa-check-double"></i>
                                        <?php elseif (in_array($st, ['menunggu', 'pending', 'menunggu_pembayaran'], true)): ?>
                                            <i class="fa-solid fa-clock"></i>
                                        <?php endif; ?>
                                        <?= e($labelSt) ?>
                                    </span>
                                    <?php if ($ketIzin !== ''): ?>
                                        <div style="font-size:11.5px;color:<?= $badgeClass === 'pill-green' ? '#166534' : ($badgeClass === 'pill-red' ? '#991B1B' : '#92400E') ?>;font-weight:700;margin-top:4px;">
                                            <i class="fa-solid <?= $badgeClass === 'pill-green' ? 'fa-key' : 'fa-circle-info' ?>"></i> <?= e($ketIzin) ?>
                                        </div>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php else: ?>
                        <tr>
                            <td colspan="6" style="text-align:center;color:#64748B;padding:26px;">
                                Belum ada pengajuan booking kamar.
                            </td>
                        </tr>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>

    <!-- TAGIHAN & KUITANSI DIGITAL -->
    <div class="panel-card">
        <div class="panel-head">
            <div>
                <h2>Tagihan &amp; Kuitansi Digital</h2>
                <p>Setiap booking yang berstatus Sudah Bayar otomatis menjadwalkan tenggat waktu tagihan untuk periode berikutnya.</p>
            </div>
        </div>

        <div class="table-responsive">
            <table class="dash-table">
                <thead>
                    <tr>
                        <th>No. Kuitansi</th>
                        <th>Nama Penyewa</th>
                        <th>Periode</th>
                        <th>Jatuh Tempo (Tenggat)</th>
                        <th>Nominal</th>
                        <th>Status</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (!empty($myInvoices)): ?>
                        <?php foreach ($myInvoices as $idxInv => $inv): ?>
                            <?php
                                $noKuitansi   = $inv['no_kuitansi'] ?? $inv['kode_tagihan'] ?? ('INV-' . str_pad((string) ($inv['id_tagihan'] ?? ($idxInv + 1)), 4, '0', STR_PAD_LEFT));
                                $namaPenyewaT = trim((string) ($inv['nama_penyewa_tagihan'] ?? $inv['nama_penghuni'] ?? ''));
                                if ($namaPenyewaT === '') {
                                    $namaPenyewaT = $namaUser;
                                }
                                $kamarTagihan = trim((string) ($inv['no_kamar_tagihan'] ?? $inv['no_kamar'] ?? $noKamarAktif));
                                $periodeTxt   = (string) ($inv['periode_bulan'] ?? $inv['periode'] ?? ('Bulan ' . ($inv['bulan'] ?? '') . ' ' . ($inv['tahun'] ?? '')));
                                $jatuhTempo   = (string) ($inv['jatuh_tempo'] ?? $inv['tgl_jatuh_tempo'] ?? date('Y-m-d', strtotime('+1 month')));
                                $nominal      = (float) ($inv['nominal'] ?? $inv['jumlah_tagihan'] ?? $inv['total_tagihan'] ?? $defaultNominalDb);
                                $stInv        = strtolower(trim((string) ($inv['status_bayar'] ?? $inv['status'] ?? 'belum_lunas')));

                                $isHarianInv = stripos($periodeTxt, 'harian') !== false;
                                $hariSisa    = (int) floor((strtotime($jatuhTempo) - strtotime(date('Y-m-d'))) / 86400);

                                if ($hariSisa > 0) {
                                    $ketTenggat = $isHarianInv
                                        ? "Masa sewa harian aktif (sisa {$hariSisa} hari)"
                                        : "Tenggat bulan depan (H-{$hariSisa})";
                                } elseif ($hariSisa === 0) {
                                    $ketTenggat = "Jatuh tempo hari ini";
                                } else {
                                    $lewat = abs($hariSisa);
                                    $ketTenggat = $lewat <= 3 ? "Masa tenggang H+{$lewat} (Tanpa denda)" : "Lewat {$lewat} hari";
                                }

                                $isLunas = in_array($stInv, ['lunas', 'paid', 'dibayar'], true);
                            ?>
                            <tr>
                                <td><strong><?= e($noKuitansi) ?></strong></td>
                                <td>
                                    <strong><?= e($namaPenyewaT) ?></strong>
                                    <?php if ($kamarTagihan !== ''): ?>
                                        <div style="font-size:11.5px;color:#64748B;margin-top:2px;">
                                            Kamar <?= e($kamarTagihan) ?>
                                        </div>
                                    <?php endif; ?>
                                </td>
                                <td><?= e($periodeTxt) ?></td>
                                <td>
                                    <strong><?= date('d M Y', strtotime($jatuhTempo)) ?></strong>
                                    <div style="font-size:11.5px;color:#166534;font-weight:600;margin-top:2px;">
                                        <?= e($ketTenggat) ?>
                                    </div>
                                </td>
                                <td><strong><?= formatRupiah($nominal) ?></strong></td>
                                <td>
                                    <?php if ($isLunas): ?>
                                        <span class="pill pill-green"><i class="fa-solid fa-check"></i> Lunas</span>
                                    <?php else: ?>
                                        <span class="pill pill-amber">Belum Lunas</span>
                                        <a href="https://wa.me/<?= $waOwner ?>?text=<?= rawurlencode("Halo Pemilik Kost Indah, saya {$namaPenyewaT} ingin konfirmasi pembayaran tagihan {$noKuitansi} periode {$periodeTxt} (jatuh tempo " . date('d M Y', strtotime($jatuhTempo)) . ").") ?>"
                                           target="_blank" rel="noopener noreferrer"
                                           style="display:inline-block;margin-left:6px;font-size:12px;font-weight:700;color:#1A362D;text-decoration:underline;">
                                            Konfirmasi Bayar
                                        </a>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php else: ?>
                        <tr>
                            <td colspan="6" style="text-align:center;color:#64748B;padding:26px;">
                                Belum ada catatan tagihan atau kuitansi untuk akun Anda.
                            </td>
                        </tr>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>

    <!-- RIWAYAT PENGADUAN & STATUS KONFIRMASI ADMIN -->
    <div class="panel-card">
        <div class="panel-head">
            <div>
                <h2>Riwayat Pengaduan &amp; Status Konfirmasi</h2>
                <p>Pantau apakah laporan keluhan Anda masih menunggu konfirmasi, sedang diproses, atau sudah selesai diperbaiki.</p>
            </div>
            <a href="../pengaduan.php" class="btn-primary" style="font-size:13px;padding:10px 16px;">
                <i class="fa-solid fa-bullhorn"></i> Buat Laporan Keluhan
            </a>
        </div>

        <div class="table-responsive">
            <table class="dash-table">
                <thead>
                    <tr>
                        <th>Nama Penyewa</th>
                        <th>Kamar / Area</th>
                        <th>Kategori &amp; Detail Keluhan</th>
                        <th>Status Konfirmasi</th>
                        <th>Tanggapan Pengelola</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (!empty($myComplaints)): ?>
                        <?php foreach ($myComplaints as $klh): ?>
                            <?php
                                $namaPelaporKlh = trim((string) ($klh['nama_pelapor'] ?? $klh['nama_penyewa'] ?? $klh['nama'] ?? ''));
                                if ($namaPelaporKlh === '') {
                                    $namaPelaporKlh = $namaUser;
                                }
                                $kamarKlh   = $klh['no_kamar'] ?? ($noKamarAktif !== '' ? $noKamarAktif : '-');
                                $katKlh     = $klh['kategori'] ?? 'Fasilitas';
                                $judulKlh   = trim((string) ($klh['judul'] ?? ''));
                                $isiKlh     = trim((string) ($klh['deskripsi'] ?? $klh['isi_keluhan'] ?? $klh['keluhan'] ?? $klh['pesan'] ?? $klh['keterangan'] ?? ''));
                                $stKlh      = strtolower(trim((string) ($klh['status'] ?? 'baru')));
                                $balasanKlh = $klhReplyCol !== '' ? trim((string) ($klh[$klhReplyCol] ?? '')) : '';
                                $tglKlh     = $klhDateCol !== '' ? trim((string) ($klh[$klhDateCol] ?? '')) : '';

                                $pillKlh  = 'pill-amber';
                                $labelKlh = 'Belum Dikonfirmasi (Baru)';
                                if ($stKlh === 'diproses') {
                                    $pillKlh  = 'pill-blue';
                                    $labelKlh = 'Sedang Diproses';
                                } elseif ($stKlh === 'selesai') {
                                    $pillKlh  = 'pill-green';
                                    $labelKlh = 'Sudah Dikonfirmasi Selesai';
                                }
                            ?>
                            <tr>
                                <td>
                                    <strong><?= e($namaPelaporKlh) ?></strong>
                                    <?php if ($tglKlh !== ''): ?>
                                        <div style="font-size:11.5px;color:#64748B;margin-top:3px;">
                                            <?= date('d M Y, H:i', strtotime($tglKlh)) ?>
                                        </div>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <strong><?= e((string) $kamarKlh) ?></strong>
                                </td>
                                <td style="max-width:320px;">
                                    <span style="font-size:11px;font-weight:700;color:#1A362D;background:#E6F4EF;padding:2px 8px;border-radius:6px;">
                                        <?= e((string) $katKlh) ?>
                                    </span>
                                    <?php if ($judulKlh !== ''): ?>
                                        <div style="font-weight:700;margin-top:5px;color:#0F172A;"><?= e($judulKlh) ?></div>
                                    <?php endif; ?>
                                    <?php if ($isiKlh !== ''): ?>
                                        <div style="font-size:13px;color:#475569;margin-top:3px;line-height:1.45;">
                                            <?= nl2br(e($isiKlh)) ?>
                                        </div>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <span class="pill <?= $pillKlh ?>">
                                        <i class="fa-solid <?= $stKlh === 'selesai' ? 'fa-circle-check' : ($stKlh === 'diproses' ? 'fa-wrench' : 'fa-clock') ?>"></i>
                                        <?= e($labelKlh) ?>
                                    </span>
                                </td>
                                <td style="max-width:260px;color:#334155;">
                                    <?= $balasanKlh !== '' ? nl2br(e($balasanKlh)) : '<span style="color:#94A3B8;">Menunggu tanggapan pengelola...</span>' ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php else: ?>
                        <tr>
                            <td colspan="5" style="text-align:center;color:#64748B;padding:26px;">
                                Belum ada riwayat pengaduan fasilitas dari akun <strong><?= e($namaUser) ?></strong>. Klik <strong>Buat Laporan Keluhan</strong> untuk mengirim laporan baru.
                            </td>
                        </tr>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

</body>
</html>