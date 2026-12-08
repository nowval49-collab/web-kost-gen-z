<?php
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/functions.php';

$autoCanceledCount = cekBookingKedaluwarsa($pdo);
sinkronBookingDikonfirmasi($pdo);
requireAdmin('../login.php');

$flash = null;
if ($autoCanceledCount > 0) {
    $flash = [
        'type' => 'warning',
        'msg'  => "{$autoCanceledCount} pengajuan booking belum bayar otomatis dibatalkan oleh sistem karena melewati batas waktu 24 jam."
    ];
}

// Deteksi struktur kolom aktual tabel `booking`
$colsMeta  = $pdo->query("SHOW COLUMNS FROM booking")->fetchAll(PDO::FETCH_ASSOC);
$cols      = array_column($colsMeta, 'Field');
$pkCol     = in_array('id_booking', $cols, true) ? 'id_booking' : (in_array('id', $cols, true) ? 'id' : $cols[0]);
$statusCol = in_array('status_booking', $cols, true) ? 'status_booking' : (in_array('status', $cols, true) ? 'status' : 'status_booking');

// Pastikan kolom status bertipe VARCHAR agar semua nilai status ('menunggu', 'sudah_bayar', 'dibatalkan') tersimpan utuh
foreach ($colsMeta as $cm) {
    if ($cm['Field'] === $statusCol && stripos((string) $cm['Type'], 'enum') !== false) {
        try {
            $pdo->exec("ALTER TABLE booking MODIFY {$statusCol} VARCHAR(30) NOT NULL DEFAULT 'menunggu'");
        } catch (Throwable $e) {
        }
        break;
    }
}

// Normalisasi jika ada baris dengan status kosong ('') atau NULL menjadi 'menunggu'
try {
    $pdo->exec("UPDATE booking SET {$statusCol} = 'menunggu' WHERE {$statusCol} IS NULL OR TRIM({$statusCol}) = ''");
} catch (Throwable $e) {
}

// Daftar kelompok status yang konsisten antara SQL Filter dan Tampilan Tabel
$listSudahBayar = ['sudah_bayar', 'dikonfirmasi', 'disetujui', 'approved', 'lunas', 'selesai'];
$listBatal      = ['ditolak', 'dibatalkan', 'batal', 'expired', 'kadaluarsa', 'cancelled', 'canceled'];

// Proses Update Status atau Hapus Booking
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action    = $_POST['action'] ?? '';
    $idBooking = (int) ($_POST['id_booking'] ?? 0);

    if ($idBooking > 0 && $action === 'update_status') {
        $statusBaru = strtolower(trim((string) ($_POST['status_booking'] ?? 'menunggu')));

        try {
            $stmtGet = $pdo->prepare("SELECT * FROM booking WHERE {$pkCol} = ? LIMIT 1");
            $stmtGet->execute([$idBooking]);
            $rowBk = $stmtGet->fetch(PDO::FETCH_ASSOC);

            if ($rowBk) {
                if (in_array('status_booking', $cols, true) && in_array('status', $cols, true)) {
                    $pdo->prepare("UPDATE booking SET status_booking = ?, status = ? WHERE {$pkCol} = ?")
                        ->execute([$statusBaru, $statusBaru, $idBooking]);
                } else {
                    $pdo->prepare("UPDATE booking SET {$statusCol} = ? WHERE {$pkCol} = ?")
                        ->execute([$statusBaru, $idBooking]);
                }

                $idKamar = (int) ($rowBk['id_kamar'] ?? 0);

                if (in_array($statusBaru, $listSudahBayar, true)) {
                    sinkronBookingDikonfirmasi($pdo, $idBooking);
                } elseif (in_array($statusBaru, $listBatal, true) && $idKamar > 0) {
                    $stmtKm = $pdo->prepare("SELECT kapasitas FROM kamar WHERE id_kamar = ? LIMIT 1");
                    $stmtKm->execute([$idKamar]);
                    $kap = max(1, (int) ($stmtKm->fetchColumn() ?: 1));

                    $stmtAktif = $pdo->prepare("SELECT IFNULL(SUM(jumlah_orang), 0) FROM kontrak_sewa WHERE id_kamar = ? AND status = 'aktif'");
                    $stmtAktif->execute([$idKamar]);
                    $terisi = (int) $stmtAktif->fetchColumn();

                    $stKamar = $terisi === 0 ? 'kosong' : ($terisi < $kap ? 'terisi_sebagian' : 'penuh');
                    $pdo->prepare("UPDATE kamar SET status = ? WHERE id_kamar = ?")->execute([$stKamar, $idKamar]);
                }

                $labelStatusTampil = in_array($statusBaru, $listSudahBayar, true)
                    ? 'Sudah Bayar (Boleh Menempati Kamar)'
                    : (in_array($statusBaru, $listBatal, true) ? 'Dibatalkan' : 'Menunggu Pembayaran');

                $flash = ['type' => 'success', 'msg' => "Status booking #{$idBooking} berhasil diperbarui menjadi {$labelStatusTampil}."];
            }
        } catch (Throwable $e) {
            $flash = ['type' => 'error', 'msg' => 'Gagal memperbarui status: ' . $e->getMessage()];
        }
    } elseif ($idBooking > 0 && $action === 'delete_booking') {
        try {
            $stmtGet = $pdo->prepare("SELECT id_kamar FROM booking WHERE {$pkCol} = ? LIMIT 1");
            $stmtGet->execute([$idBooking]);
            $idKamar = (int) ($stmtGet->fetchColumn() ?: 0);

            $pdo->prepare("DELETE FROM booking WHERE {$pkCol} = ?")->execute([$idBooking]);

            if ($idKamar > 0) {
                $stmtAktif = $pdo->prepare("SELECT IFNULL(SUM(jumlah_orang), 0) FROM kontrak_sewa WHERE id_kamar = ? AND status = 'aktif'");
                $stmtAktif->execute([$idKamar]);
                $terisi = (int) $stmtAktif->fetchColumn();

                if ($terisi === 0) {
                    $pdo->prepare("UPDATE kamar SET status = 'kosong' WHERE id_kamar = ? AND status IN ('dibooking', 'terisi', 'penuh')")
                        ->execute([$idKamar]);
                }
            }

            $flash = ['type' => 'success', 'msg' => "Data booking #{$idBooking} berhasil dihapus."];
        } catch (Throwable $e) {
            $flash = ['type' => 'error', 'msg' => 'Gagal menghapus booking: ' . $e->getMessage()];
        }
    }
}

// Ekspresi SQL status yang bersih dari spasi/NULL/huruf besar
$exprStatus = "COALESCE(LOWER(TRIM(b.{$statusCol})), '')";
$inPaidSql  = "'" . implode("','", $listSudahBayar) . "'";
$inBatalSql = "'" . implode("','", $listBatal) . "'";

// Hitung jumlah tiap kategori untuk badge pada tombol tab
$countRow = $pdo->query("
    SELECT
        COUNT(*) AS total_semua,
        SUM(CASE WHEN {$exprStatus} IN ({$inPaidSql}) THEN 1 ELSE 0 END) AS total_paid,
        SUM(CASE WHEN {$exprStatus} IN ({$inBatalSql}) THEN 1 ELSE 0 END) AS total_batal,
        SUM(CASE WHEN {$exprStatus} NOT IN ({$inPaidSql}, {$inBatalSql}) THEN 1 ELSE 0 END) AS total_menunggu
    FROM booking b
")->fetch(PDO::FETCH_ASSOC);

$jmlSemua    = (int) ($countRow['total_semua'] ?? 0);
$jmlPaid     = (int) ($countRow['total_paid'] ?? 0);
$jmlMenunggu = (int) ($countRow['total_menunggu'] ?? 0);
$jmlBatal    = (int) ($countRow['total_batal'] ?? 0);

// Filter status tab (100% sinkron dengan badge tampilan)
$filter = strtolower(trim((string) ($_GET['filter'] ?? 'semua')));
$whereClause = '';
if ($filter === 'sudah_bayar') {
    $whereClause = "WHERE {$exprStatus} IN ({$inPaidSql})";
} elseif ($filter === 'menunggu') {
    $whereClause = "WHERE {$exprStatus} NOT IN ({$inPaidSql}, {$inBatalSql})";
} elseif (in_array($filter, ['batal', 'ditolak', 'dibatalkan'], true)) {
    $filter = 'batal';
    $whereClause = "WHERE {$exprStatus} IN ({$inBatalSql})";
}

$sqlList = "
    SELECT 
        b.*,
        k.no_kamar,
        k.kapasitas,
        t.nama_tipe
    FROM booking b
    LEFT JOIN kamar k ON b.id_kamar = k.id_kamar
    LEFT JOIN tipe_kamar t ON k.id_tipe = t.id_tipe
    {$whereClause}
    ORDER BY b.{$pkCol} DESC
";
$bookings = $pdo->query($sqlList)->fetchAll(PDO::FETCH_ASSOC);

// Hitung pengaduan baru untuk badge navbar
$keluhanBaru = 0;
try {
    $keluhanBaru = (int) $pdo->query("SELECT COUNT(*) FROM keluhan WHERE status = 'baru'")->fetchColumn();
} catch (Throwable $e) {
    $keluhanBaru = 0;
}

$nowTs = time();
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Kelola Booking | Admin Kost Indah</title>
    <link rel="stylesheet" href="../assets/css/style.css">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css">
    <link href="https://fonts.googleapis.com/css2?family=DM+Sans:wght@400;500;600;700&family=Manrope:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <style>
        .admin-wrap { max-width: 1280px; margin: 40px auto 80px; padding: 0 24px; }
        .filter-tabs { display: flex; gap: 10px; flex-wrap: wrap; margin: 22px 0 26px; }
        .tab-btn {
            display: inline-flex;
            align-items: center;
            gap: 8px;
            padding: 9px 18px;
            border-radius: 999px;
            font-size: 13.5px;
            font-weight: 700;
            text-decoration: none;
            background: #FFFFFF;
            color: #334155;
            border: 1px solid #E2E8F0;
        }
        .tab-btn.active {
            background: #1A362D;
            color: #FFFFFF;
            border-color: #1A362D;
        }
        .tab-count {
            background: rgba(148, 163, 184, 0.22);
            padding: 2px 8px;
            border-radius: 999px;
            font-size: 11.5px;
        }
        .tab-btn.active .tab-count {
            background: rgba(255, 255, 255, 0.2);
            color: #FFFFFF;
        }
        .panel-table {
            background: #FFFFFF;
            border-radius: 26px;
            padding: 26px;
            border: 1px solid rgba(0, 0, 0, 0.05);
            box-shadow: 0 12px 30px rgba(0, 0, 0, 0.03);
            overflow-x: auto;
        }
        .badge-status {
            display: inline-flex;
            align-items: center;
            gap: 5px;
            padding: 5px 12px;
            border-radius: 999px;
            font-size: 12px;
            font-weight: 700;
        }
        .st-menunggu     { background: #FEF3C7; color: #92400E; }
        .st-sudah-bayar  { background: #DCFCE7; color: #166534; }
        .st-ditolak      { background: #FEE2E2; color: #991B1B; }
        .btn-wa-mini {
            display: inline-flex;
            align-items: center;
            gap: 5px;
            margin-top: 6px;
            background: #DCFCE7;
            color: #166534;
            padding: 4px 10px;
            border-radius: 999px;
            font-size: 12px;
            font-weight: 700;
            text-decoration: none;
        }
        .btn-bukti-mini {
            display: inline-flex;
            align-items: center;
            gap: 5px;
            margin-top: 6px;
            background: #DBEAFE;
            color: #1E40AF;
            padding: 4px 10px;
            border-radius: 8px;
            font-size: 11.5px;
            font-weight: 700;
            text-decoration: none;
        }
        .timer-pill {
            display: inline-flex;
            align-items: center;
            gap: 5px;
            margin-top: 5px;
            padding: 4px 10px;
            border-radius: 8px;
            font-size: 11.5px;
            font-weight: 700;
            background: #FEF3C7;
            color: #92400E;
        }
        .paid-pill-mini {
            display: inline-flex;
            align-items: center;
            gap: 5px;
            margin-top: 5px;
            padding: 4px 10px;
            border-radius: 8px;
            font-size: 11.5px;
            font-weight: 700;
            background: #DCFCE7;
            color: #166534;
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
        <a href="bookings.php" style="font-weight:700;color:#1A362D;">Booking</a>
        <a href="invoices.php">Tagihan Bulanan</a>
        <a href="laporan_pendapatan.php">Hasil Laporan</a>
        <a href="keluhan.php">
            Pengaduan
            <?php if ($keluhanBaru > 0): ?>
                <span style="background:#DC2626;color:#fff;font-size:11px;padding:2px 7px;border-radius:999px;margin-left:3px;">
                    <?= $keluhanBaru ?>
                </span>
            <?php endif; ?>
        </a>
        <a href="../logout.php" class="btn-outline">Logout</a>
    </div>
</nav>

<div class="admin-wrap">
    <span class="section-tag">MANAJEMEN PEMESANAN</span>
    <h1 style="font-family:Manrope;font-size:38px;font-weight:800;margin:8px 0 6px;">
        Kelola <span style="color:#8EC5B4;">Booking.</span>
    </h1>
    <p style="color:#64748B;margin:0;">
        Penyewa yang sudah melakukan transfer atau pembayaran tunai otomatis berstatus <strong>Sudah Bayar</strong> dan diperbolehkan langsung menempati kamar.
    </p>

    <div class="filter-tabs">
        <a href="bookings.php?filter=semua" class="tab-btn <?= $filter === 'semua' ? 'active' : '' ?>">
            Semua Booking <span class="tab-count"><?= $jmlSemua ?></span>
        </a>
        <a href="bookings.php?filter=sudah_bayar" class="tab-btn <?= $filter === 'sudah_bayar' ? 'active' : '' ?>">
            Sudah Bayar <span class="tab-count"><?= $jmlPaid ?></span>
        </a>
        <a href="bookings.php?filter=menunggu" class="tab-btn <?= $filter === 'menunggu' ? 'active' : '' ?>">
            Menunggu Bayar <span class="tab-count"><?= $jmlMenunggu ?></span>
        </a>
        <a href="bookings.php?filter=batal" class="tab-btn <?= $filter === 'batal' ? 'active' : '' ?>">
            Ditolak / Batal <span class="tab-count"><?= $jmlBatal ?></span>
        </a>
    </div>

    <?php if ($flash): ?>
        <div style="
            padding:14px 18px;
            border-radius:14px;
            margin-bottom:20px;
            font-weight:600;
            font-size:14px;
            background:<?= $flash['type'] === 'success' ? '#DCFCE7' : ($flash['type'] === 'warning' ? '#FEF3C7' : '#FEE2E2') ?>;
            color:<?= $flash['type'] === 'success' ? '#166534' : ($flash['type'] === 'warning' ? '#92400E' : '#991B1B') ?>;
        ">
            <?= e($flash['msg']) ?>
        </div>
    <?php endif; ?>

    <div class="panel-table">
        <table style="width:100%;border-collapse:collapse;min-width:1040px;">
            <thead>
                <tr style="background:#F5F5F0;">
                    <th style="padding:14px;text-align:left;">ID</th>
                    <th style="padding:14px;text-align:left;">Calon Penghuni</th>
                    <th style="padding:14px;text-align:left;">Kamar Dipilih</th>
                    <th style="padding:14px;text-align:left;">Waktu Booking</th>
                    <th style="padding:14px;text-align:left;">Rencana Masuk &amp; Pembayaran</th>
                    <th style="padding:14px;text-align:left;">Status</th>
                    <th style="padding:14px;text-align:left;">Ubah Status</th>
                    <th style="padding:14px;text-align:left;">Hapus</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($bookings)): ?>
                    <tr>
                        <td colspan="8" style="padding:28px;text-align:center;color:#64748B;">
                            Belum ada data pemesanan kamar pada kategori ini.
                        </td>
                    </tr>
                <?php else: ?>
                    <?php foreach ($bookings as $b): ?>
                        <?php
                            $idBooking    = (int) ($b[$pkCol] ?? 0);
                            $namaPemesan  = $b['nama_pemesan'] ?? $b['nama_lengkap'] ?? $b['nama'] ?? 'Calon Penghuni';
                            $noHp         = trim((string) ($b['no_wa'] ?? $b['no_hp'] ?? $b['telepon'] ?? ''));
                            $noKamar      = $b['no_kamar'] ?? ($b['id_kamar'] ?? '-');
                            $tipeKamar    = ((int) ($b['kapasitas'] ?? 1)) === 1 ? '1 Kasur (Single)' : '2 Kasur (Twin)';
                            $stRaw        = strtolower(trim((string) ($b[$statusCol] ?? 'menunggu')));
                            $isSudahBayar = in_array($stRaw, $listSudahBayar, true);
                            $isBatal      = in_array($stRaw, $listBatal, true);
                            $isMenunggu   = !$isSudahBayar && !$isBatal;

                            // Format WhatsApp (62...)
                            $waDigits = preg_replace('/\D+/', '', $noHp);
                            if (str_starts_with($waDigits, '0')) {
                                $waDigits = '62' . substr($waDigits, 1);
                            }

                            // Waktu Booking & Batas 24 Jam
                            $waktuRaw = $b['waktu_booking'] ?? $b['tanggal_booking'] ?? $b['created_at'] ?? '';
                            $batasRaw = $b['batas_waktu'] ?? ($waktuRaw !== '' ? date('Y-m-d H:i:s', strtotime($waktuRaw . ' +24 hours')) : '');

                            $waktuTampil = $waktuRaw !== '' ? date('d M Y, H:i', strtotime($waktuRaw)) . ' WIB' : '-';
                            $batasTampil = $batasRaw !== '' ? date('d M Y, H:i', strtotime($batasRaw)) . ' WIB' : '-';

                            $sisaText = '';
                            if ($isMenunggu && $batasRaw !== '') {
                                $sisaDetik = strtotime($batasRaw) - $nowTs;
                                if ($sisaDetik > 0) {
                                    $jam      = floor($sisaDetik / 3600);
                                    $menit    = floor(($sisaDetik % 3600) / 60);
                                    $sisaText = "Sisa {$jam} jam {$menit} menit";
                                } else {
                                    $sisaText = "Waktu habis";
                                }
                            }

                            $tglMasuk    = $b['tanggal_masuk'] ?? $b['tgl_masuk'] ?? '-';
                            $tglMasukFmt = ($tglMasuk !== '-' && $tglMasuk !== '') ? date('d M Y', strtotime($tglMasuk)) : '-';
                            $metodeBayar = $b['metode_pembayaran'] ?? 'Uang Tunai';
                            $totalBayar  = (float) ($b['total_bayar'] ?? 0);
                            $buktiBayar  = trim((string) ($b['bukti_bayar'] ?? ''));

                            $badgeClass = 'st-menunggu';
                            $badgeLabel = 'Menunggu Pembayaran';
                            if ($isSudahBayar) {
                                $badgeClass = 'st-sudah-bayar';
                                $badgeLabel = 'Sudah Bayar';
                            } elseif ($isBatal) {
                                $badgeClass = 'st-ditolak';
                                $badgeLabel = 'Dibatalkan';
                            }

                            $pesanWaAdmin = $isSudahBayar
                                ? "Halo {$namaPemesan}, pembayaran booking Kamar #{$noKamar} Kost Putri Indah sudah tercatat (Sudah Bayar). Anda dipersilakan langsung menempati kamar pada tanggal {$tglMasukFmt}."
                                : "Halo {$namaPemesan}, kami dari Pengelola Kost Putri Indah mengingatkan pengajuan booking Kamar #{$noKamar} untuk tanggal masuk {$tglMasukFmt}.";
                        ?>
                        <tr style="border-bottom:1px solid #F1F5F9;">
                            <td style="padding:14px;font-weight:700;">#<?= $idBooking ?></td>

                            <td style="padding:14px;">
                                <strong><?= e($namaPemesan) ?></strong><br>
                                <span style="font-size:12.5px;color:#64748B;"><?= e($noHp !== '' ? $noHp : '-') ?></span>
                                <?php if ($waDigits !== ''): ?>
                                    <br>
                                    <a href="https://wa.me/<?= e($waDigits) ?>?text=<?= rawurlencode($pesanWaAdmin) ?>"
                                       target="_blank" rel="noopener noreferrer" class="btn-wa-mini">
                                        <i class="fa-brands fa-whatsapp"></i> Hubungi WA
                                    </a>
                                <?php endif; ?>
                            </td>

                            <td style="padding:14px;">
                                <strong>Kamar #<?= e((string) $noKamar) ?></strong><br>
                                <span style="font-size:12.5px;color:#64748B;"><?= e($tipeKamar) ?> (<?= (int) ($b['jumlah_orang'] ?? 1) ?> org)</span>
                            </td>

                            <td style="padding:14px;font-size:13px;">
                                <div><?= e($waktuTampil) ?></div>
                                <?php if ($isSudahBayar): ?>
                                    <span class="paid-pill-mini">
                                        <i class="fa-solid fa-shield-check"></i> Lunas (Bebas Batas 24 Jam)
                                    </span>
                                <?php elseif ($sisaText !== ''): ?>
                                    <span class="timer-pill">
                                        <i class="fa-regular fa-clock"></i> <?= e($sisaText) ?>
                                    </span>
                                    <div style="font-size:11px;color:#94A3B8;margin-top:3px;">Batas: <?= e($batasTampil) ?></div>
                                <?php endif; ?>
                            </td>

                            <td style="padding:14px;font-size:13px;">
                                <div>Masuk: <strong><?= e($tglMasukFmt) ?></strong></div>
                                <div>Metode: <strong><?= e($metodeBayar) ?></strong></div>
                                <?php if ($totalBayar > 0): ?>
                                    <div>Nominal: <strong style="color:#1A362D;"><?= formatRupiah($totalBayar) ?></strong></div>
                                <?php endif; ?>
                                <?php if ($buktiBayar !== ''): ?>
                                    <a href="../<?= e($buktiBayar) ?>" target="_blank" rel="noopener noreferrer" class="btn-bukti-mini">
                                        <i class="fa-solid fa-image"></i> Lihat Bukti Bayar
                                    </a>
                                <?php endif; ?>
                            </td>

                            <td style="padding:14px;">
                                <span class="badge-status <?= $badgeClass ?>">
                                    <?php if ($isSudahBayar): ?>
                                        <i class="fa-solid fa-check-double"></i>
                                    <?php endif; ?>
                                    <?= e($badgeLabel) ?>
                                </span>
                                <?php if ($isSudahBayar): ?>
                                    <div style="font-size:11.5px;color:#166534;font-weight:700;margin-top:4px;">
                                        Boleh menempati kamar
                                    </div>
                                <?php endif; ?>
                            </td>

                            <td style="padding:14px;">
                                <form method="POST" style="display:flex;gap:6px;align-items:center;">
                                    <input type="hidden" name="action" value="update_status">
                                    <input type="hidden" name="id_booking" value="<?= $idBooking ?>">
                                    <select name="status_booking" style="padding:7px 10px;border:1px solid #CBD5E1;border-radius:10px;font-size:12.5px;font-weight:600;">
                                        <option value="sudah_bayar" <?= $isSudahBayar ? 'selected' : '' ?>>Sudah Bayar</option>
                                        <option value="menunggu" <?= $isMenunggu ? 'selected' : '' ?>>Menunggu Bayar</option>
                                        <option value="dibatalkan" <?= $isBatal ? 'selected' : '' ?>>Dibatalkan</option>
                                    </select>
                                    <button type="submit" class="btn-primary" style="padding:7px 12px;font-size:12px;">
                                        Simpan
                                    </button>
                                </form>
                            </td>

                            <td style="padding:14px;">
                                <form method="POST" onsubmit="return confirm('Hapus data booking #<?= $idBooking ?> ini?');">
                                    <input type="hidden" name="action" value="delete_booking">
                                    <input type="hidden" name="id_booking" value="<?= $idBooking ?>">
                                    <button type="submit" style="background:#FEE2E2;color:#991B1B;border:none;padding:7px 11px;border-radius:10px;cursor:pointer;font-size:12px;font-weight:700;" title="Hapus Booking">
                                        <i class="fa-solid fa-trash"></i>
                                    </button>
                                </form>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

</body>
</html>