<?php
require_once '../config/database.php';
require_once '../config/functions.php';

requireLogin();

// Cek hak akses berdasarkan kunci sesi 'peran' dari login.php
$peranUser = $_SESSION['user']['peran'] ?? $_SESSION['user']['role'] ?? '';
if (!in_array($peranUser, ['admin', 'pemilik'], true)) {
    http_response_code(403);
    exit("Akses ditolak.");
}

// Pastikan tabel notifikasi tersedia untuk mengirim pesan otomatis ke akun penyewa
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

$flash = null;
$filterStatus = $_GET['status'] ?? '';

// Deteksi struktur kolom tabel `keluhan` di database db_kost_indah
$keluhanCols = [];
try {
    $keluhanCols = $pdo->query("SHOW COLUMNS FROM keluhan")->fetchAll(PDO::FETCH_COLUMN);
} catch (Throwable $e) {
    $keluhanCols = [];
}

$pkCol = in_array('id_keluhan', $keluhanCols, true)
    ? 'id_keluhan'
    : (in_array('id', $keluhanCols, true) ? 'id' : ($keluhanCols[0] ?? 'id_keluhan'));

// Cari kolom tanggal yang tersedia, jika tidak ada gunakan primary key
$dateCol = '';
foreach (['created_at', 'tanggal_lapor', 'tanggal', 'tgl_lapor', 'waktu'] as $kandidatTgl) {
    if (in_array($kandidatTgl, $keluhanCols, true)) {
        $dateCol = $kandidatTgl;
        break;
    }
}
$orderCol = $dateCol !== '' ? $dateCol : $pkCol;

// Cari atau siapkan kolom tanggapan admin
$replyCol = '';
foreach (['tanggapan', 'balasan', 'respon', 'catatan_admin'] as $kandidatBalas) {
    if (in_array($kandidatBalas, $keluhanCols, true)) {
        $replyCol = $kandidatBalas;
        break;
    }
}
if ($replyCol === '' && !empty($keluhanCols)) {
    try {
        $pdo->exec("ALTER TABLE keluhan ADD COLUMN tanggapan TEXT NULL");
        $replyCol = 'tanggapan';
    } catch (Throwable $e) {
        $replyCol = '';
    }
}

// Proses ubah status / simpan tanggapan / hapus keluhan
if ($_SERVER['REQUEST_METHOD'] === 'POST' && !empty($keluhanCols)) {
    $action    = $_POST['action'] ?? '';
    $idKeluhan = (int) ($_POST['id_keluhan'] ?? 0);

    if ($action === 'update_keluhan' && $idKeluhan > 0) {
        $isQuickSelesai = isset($_POST['quick_selesai']);
        $newStatus      = $isQuickSelesai ? 'selesai' : strtolower(trim((string) ($_POST['status'] ?? 'baru')));
        $tanggapan      = trim((string) ($_POST['tanggapan'] ?? ''));

        if ($newStatus === 'selesai' && $tanggapan === '') {
            $tanggapan = 'Laporan keluhan fasilitas Anda telah selesai diperbaiki dan diperiksa oleh pengelola kost.';
        }

        try {
            // Ambil detail keluhan sebelum diperbarui untuk mendapatkan data pelapor
            $stmtGet = $pdo->prepare("SELECT * FROM keluhan WHERE {$pkCol} = ? LIMIT 1");
            $stmtGet->execute([$idKeluhan]);
            $rowKeluhan = $stmtGet->fetch(PDO::FETCH_ASSOC);

            if ($replyCol !== '') {
                $stmt = $pdo->prepare("UPDATE keluhan SET status = ?, {$replyCol} = ? WHERE {$pkCol} = ?");
                $stmt->execute([$newStatus, $tanggapan, $idKeluhan]);
            } else {
                $stmt = $pdo->prepare("UPDATE keluhan SET status = ? WHERE {$pkCol} = ?");
                $stmt->execute([$newStatus, $idKeluhan]);
            }

            // Jika status menjadi 'selesai', otomatis kirim pesan notifikasi ke akun penyewa
            $notifTerkirim = false;
            if ($newStatus === 'selesai' && $rowKeluhan) {
                $idUserTarget = (int) ($rowKeluhan['id_user'] ?? 0);

                // Fallback 1: cari id_user melalui tabel penyewa jika id_keluhan terhubung ke id_penyewa
                if ($idUserTarget === 0 && !empty($rowKeluhan['id_penyewa'])) {
                    try {
                        $stmtP = $pdo->prepare("SELECT id_user FROM penyewa WHERE id_penyewa = ? LIMIT 1");
                        $stmtP->execute([(int) $rowKeluhan['id_penyewa']]);
                        $idUserTarget = (int) $stmtP->fetchColumn();
                    } catch (Throwable $e) {
                    }
                }

                // Fallback 2: cari id_user melalui tabel pengguna berdasarkan nama pelapor
                if ($idUserTarget === 0) {
                    $namaCari = trim((string) ($rowKeluhan['nama_pelapor'] ?? $rowKeluhan['nama'] ?? ''));
                    if ($namaCari !== '') {
                        try {
                            $stmtU = $pdo->prepare("SELECT id_user FROM pengguna WHERE nama_lengkap = ? LIMIT 1");
                            $stmtU->execute([$namaCari]);
                            $idUserTarget = (int) $stmtU->fetchColumn();
                        } catch (Throwable $e) {
                        }
                    }
                }

                if ($idUserTarget > 0) {
                    $kategoriInfo = trim((string) ($rowKeluhan['kategori'] ?? 'Fasilitas'));
                    $judulInfo    = trim((string) ($rowKeluhan['judul'] ?? ''));
                    $labelKeluhan = $judulInfo !== '' ? "{$kategoriInfo} - {$judulInfo}" : $kategoriInfo;

                    $judulNotif = 'Laporan Keluhan Selesai Diproses';
                    $pesanNotif = "Halo, laporan keluhan Anda ({$labelKeluhan}) sudah selesai diproses oleh admin. Catatan pengelola: {$tanggapan}";

                    // Cek apakah notifikasi untuk keluhan ini sudah ada (misal dari trigger DB)
                    $stmtCek = $pdo->prepare("SELECT id_notifikasi FROM notifikasi WHERE id_user = ? AND id_keluhan = ? LIMIT 1");
                    $stmtCek->execute([$idUserTarget, $idKeluhan]);
                    $existingNotifId = (int) $stmtCek->fetchColumn();

                    if ($existingNotifId > 0) {
                        $pdo->prepare("UPDATE notifikasi SET judul = ?, pesan = ?, is_read = 0, created_at = NOW() WHERE id_notifikasi = ?")
                            ->execute([$judulNotif, $pesanNotif, $existingNotifId]);
                    } else {
                        $pdo->prepare("INSERT INTO notifikasi (id_user, id_keluhan, judul, pesan, is_read, created_at) VALUES (?, ?, ?, ?, 0, NOW())")
                            ->execute([$idUserTarget, $idKeluhan, $judulNotif, $pesanNotif]);
                    }
                    $notifTerkirim = true;
                }
            }

            if ($newStatus === 'selesai') {
                $flash = [
                    'type' => 'success',
                    'msg'  => $notifTerkirim
                        ? 'Pengaduan dikonfirmasi SELESAI dan pesan pemberitahuan otomatis telah dikirim ke akun penyewa.'
                        : 'Pengaduan dikonfirmasi SELESAI dan tanggapan berhasil disimpan.'
                ];
            } else {
                $flash = ['type' => 'success', 'msg' => 'Status pengaduan dan tanggapan berhasil disimpan.'];
            }
        } catch (Throwable $e) {
            $flash = ['type' => 'error', 'msg' => 'Gagal memperbarui pengaduan: ' . $e->getMessage()];
        }
    } elseif ($action === 'delete_keluhan' && $idKeluhan > 0) {
        try {
            $stmt = $pdo->prepare("DELETE FROM keluhan WHERE {$pkCol} = ?");
            $stmt->execute([$idKeluhan]);
            $flash = ['type' => 'success', 'msg' => 'Data pengaduan berhasil dihapus.'];
        } catch (Throwable $e) {
            $flash = ['type' => 'error', 'msg' => 'Gagal menghapus pengaduan: ' . $e->getMessage()];
        }
    }
}

// Hitung statistik & ambil daftar pengaduan
$countBaru     = 0;
$countDiproses = 0;
$countSelesai  = 0;
$complaints    = [];

if (!empty($keluhanCols)) {
    try {
        $countBaru     = (int) $pdo->query("SELECT COUNT(*) FROM keluhan WHERE status = 'baru'")->fetchColumn();
        $countDiproses = (int) $pdo->query("SELECT COUNT(*) FROM keluhan WHERE status = 'diproses'")->fetchColumn();
        $countSelesai  = (int) $pdo->query("SELECT COUNT(*) FROM keluhan WHERE status = 'selesai'")->fetchColumn();

        $selectFields = "klh.*";
        $joins = "";

        if (in_array('id_kamar', $keluhanCols, true)) {
            $selectFields .= ", k.no_kamar AS kamar_nomor";
            $joins .= " LEFT JOIN kamar k ON klh.id_kamar = k.id_kamar";
        }
        if (in_array('id_user', $keluhanCols, true)) {
            $selectFields .= ", pg.nama_lengkap AS user_nama";
            $joins .= " LEFT JOIN pengguna pg ON klh.id_user = pg.id_user";
        }

        $whereSql = "";
        $params   = [];
        if ($filterStatus !== '') {
            $whereSql = " WHERE klh.status = ?";
            $params[] = $filterStatus;
        }

        $sql = "SELECT {$selectFields} FROM keluhan klh {$joins} {$whereSql} ORDER BY klh.{$orderCol} DESC";
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $complaints = $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
        $complaints = [];
    }
}
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Kelola Pengaduan | Admin Kost Indah</title>
    <link rel="stylesheet" href="../assets/css/style.css">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css">
    <link href="https://fonts.googleapis.com/css2?family=DM+Sans:wght@400;500;600;700&family=Manrope:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <style>
        .panel-card {
            background: #FFFFFF;
            padding: 28px;
            border-radius: 25px;
            margin-top: 28px;
            box-shadow: 0 10px 30px rgba(0, 0, 0, 0.03);
        }
        .filter-tabs {
            display: flex;
            gap: 10px;
            flex-wrap: wrap;
            margin-top: 24px;
        }
        .filter-tab {
            padding: 9px 18px;
            border-radius: 999px;
            font-size: 13.5px;
            font-weight: 700;
            text-decoration: none;
            background: #FFFFFF;
            color: #334155;
            border: 1px solid #E2E8F0;
            transition: 0.2s;
        }
        .filter-tab.active, .filter-tab:hover {
            background: #1A362D;
            color: #FFFFFF;
            border-color: #1A362D;
        }
        .badge-status {
            padding: 5px 12px;
            border-radius: 999px;
            font-size: 12px;
            font-weight: 700;
            display: inline-block;
        }
        .st-baru { background: #FEF3C7; color: #92400E; }
        .st-diproses { background: #DBEAFE; color: #1E40AF; }
        .st-selesai { background: #DCFCE7; color: #166534; }
    </style>
</head>
<body>

<nav class="navbar">
    <a href="../index.php" class="logo">
        <span class="logo-icon">
            <i class="fa-solid fa-house"></i>
        </span>
        Kost<span>Indah.</span>
    </a>

    <div class="nav-actions" style="display:flex;align-items:center;gap:15px;flex-wrap:wrap;">
        <a href="../index.php"><i class="fa-solid fa-globe"></i> Beranda Web</a>
        <a href="dashboard.php">Dashboard</a>
        <a href="rooms.php">Kelola Kamar</a>
        <a href="bookings.php">Booking</a>
        <a href="invoices.php">Tagihan Bulanan</a>
        <a href="laporan_pendapatan.php">Hasil Laporan</a>
        <a href="keluhan.php" style="font-weight:700;color:#1A362D;display:inline-flex;align-items:center;gap:6px;">
            Pengaduan
            <?php if ($countBaru > 0): ?>
                <span style="background:#DC2626;color:#fff;font-size:11px;font-weight:700;padding:2px 8px;border-radius:999px;">
                    <?= $countBaru ?>
                </span>
            <?php endif; ?>
        </a>
        <a href="../logout.php" class="btn-outline">Logout</a>
    </div>
</nav>

<section class="rooms-section" style="padding-top:50px;padding-bottom:80px;">
    <span class="section-tag">LAYANAN &amp; PERAWATAN FASILITAS</span>
    <h2 style="font-family:Manrope;font-size:38px;font-weight:800;margin:8px 0;">
        Kelola <span style="color:#8EC5B4">Pengaduan.</span>
    </h2>
    <p style="color:var(--muted);">
        Pantau laporan kerusakan fasilitas (keran, lampu, WiFi, kebersihan). Saat status diubah menjadi <strong>Selesai</strong>, sistem otomatis mengirim pesan pemberitahuan ke akun penghuni.
    </p>

    <?php if ($flash): ?>
        <div style="
            margin-top:20px;
            padding:14px 18px;
            border-radius:14px;
            font-weight:600;
            background:<?= $flash['type'] === 'success' ? '#DCFCE7' : '#FEE2E2' ?>;
            color:<?= $flash['type'] === 'success' ? '#166534' : '#991B1B' ?>;
        ">
            <i class="fa-solid <?= $flash['type'] === 'success' ? 'fa-circle-check' : 'fa-circle-exclamation' ?>"></i>
            <?= e($flash['msg']) ?>
        </div>
    <?php endif; ?>

    <!-- Ringkasan Status Pengaduan -->
    <div class="room-grid" style="margin-top:30px;">
        <div class="room-card">
            <div class="room-info">
                <span class="section-tag" style="background:#FEF3C7;color:#92400E;">BARU MASUK</span>
                <h2 style="font-size:40px;color:#D97706;"><?= $countBaru ?></h2>
                <p>Laporan keluhan belum ditangani.</p>
            </div>
        </div>

        <div class="room-card">
            <div class="room-info">
                <span class="section-tag" style="background:#DBEAFE;color:#1E40AF;">SEDANG DIPROSES</span>
                <h2 style="font-size:40px;color:#1D4ED8;"><?= $countDiproses ?></h2>
                <p>Fasilitas sedang dalam perbaikan.</p>
            </div>
        </div>

        <div class="room-card">
            <div class="room-info">
                <span class="section-tag" style="background:#DCFCE7;color:#166534;">SELESAI</span>
                <h2 style="font-size:40px;color:#166534;"><?= $countSelesai ?></h2>
                <p>Keluhan selesai &amp; notifikasi terkirim.</p>
            </div>
        </div>
    </div>

    <!-- Tab Filter -->
    <div class="filter-tabs">
        <a href="keluhan.php" class="filter-tab <?= $filterStatus === '' ? 'active' : '' ?>">Semua Pengaduan</a>
        <a href="keluhan.php?status=baru" class="filter-tab <?= $filterStatus === 'baru' ? 'active' : '' ?>">Baru (<?= $countBaru ?>)</a>
        <a href="keluhan.php?status=diproses" class="filter-tab <?= $filterStatus === 'diproses' ? 'active' : '' ?>">Diproses (<?= $countDiproses ?>)</a>
        <a href="keluhan.php?status=selesai" class="filter-tab <?= $filterStatus === 'selesai' ? 'active' : '' ?>">Selesai (<?= $countSelesai ?>)</a>
    </div>

    <!-- Tabel Pengaduan -->
    <div class="panel-card" style="overflow-x:auto;">
        <table style="width:100%;border-collapse:collapse;min-width:850px;">
            <thead>
                <tr style="background:#F5F5F0;">
                    <th style="padding:14px;text-align:left;">Pelapor &amp; Waktu</th>
                    <th style="padding:14px;text-align:left;">Kamar</th>
                    <th style="padding:14px;text-align:left;">Detail Keluhan</th>
                    <th style="padding:14px;text-align:left;">Status</th>
                    <th style="padding:14px;text-align:left;">Tanggapan &amp; Aksi</th>
                    <th style="padding:14px;text-align:left;">Hapus</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($complaints)): ?>
                    <tr>
                        <td colspan="6" style="padding:28px;text-align:center;color:var(--muted);">
                            Belum ada laporan pengaduan pada kategori ini.
                        </td>
                    </tr>
                <?php else: ?>
                    <?php foreach ($complaints as $klh): ?>
                        <?php
                            $idKeluhan   = (int) ($klh[$pkCol] ?? 0);
                            $namaPelapor = $klh['nama_pelapor'] ?? $klh['user_nama'] ?? $klh['nama'] ?? 'Penghuni';
                            $noKamar     = $klh['no_kamar'] ?? $klh['kamar_nomor'] ?? '-';
                            $kategori    = $klh['kategori'] ?? 'Fasilitas';
                            $judul       = $klh['judul'] ?? '';
                            $isiKeluhan  = $klh['deskripsi'] ?? $klh['isi_keluhan'] ?? $klh['keluhan'] ?? $klh['pesan'] ?? $klh['keterangan'] ?? '';
                            $tanggapan   = $replyCol !== '' ? ($klh[$replyCol] ?? '') : '';
                            $tglRaw      = $dateCol !== '' ? ($klh[$dateCol] ?? '') : '';
                            $st          = strtolower(trim($klh['status'] ?? 'baru'));

                            $badgeClass = 'st-baru';
                            if ($st === 'diproses') $badgeClass = 'st-diproses';
                            elseif ($st === 'selesai') $badgeClass = 'st-selesai';
                        ?>
                        <tr>
                            <td style="padding:14px;border-bottom:1px solid #eee;vertical-align:top;">
                                <strong><?= e($namaPelapor) ?></strong><br>
                                <?php if ($tglRaw !== ''): ?>
                                    <small style="color:#64748B;"><?= date('d M Y, H:i', strtotime($tglRaw)) ?></small>
                                <?php else: ?>
                                    <small style="color:#64748B;">Laporan #<?= $idKeluhan ?></small>
                                <?php endif; ?>
                            </td>
                            <td style="padding:14px;border-bottom:1px solid #eee;vertical-align:top;">
                                <strong><?= e($noKamar) ?></strong>
                            </td>
                            <td style="padding:14px;border-bottom:1px solid #eee;vertical-align:top;max-width:300px;">
                                <span style="font-size:11.5px;font-weight:700;color:#1A362D;background:#E6F4EF;padding:2px 8px;border-radius:6px;">
                                    <?= e($kategori) ?>
                                </span>
                                <?php if ($judul !== ''): ?>
                                    <div style="font-weight:700;margin-top:6px;color:#0F172A;"><?= e($judul) ?></div>
                                <?php endif; ?>
                                <?php if ($isiKeluhan !== ''): ?>
                                    <div style="font-size:13.5px;color:#475569;margin-top:4px;line-height:1.5;">
                                        <?= nl2br(e($isiKeluhan)) ?>
                                    </div>
                                <?php endif; ?>
                            </td>
                            <td style="padding:14px;border-bottom:1px solid #eee;vertical-align:top;">
                                <span class="badge-status <?= $badgeClass ?>">
                                    <?= e(ucfirst($st)) ?>
                                </span>
                                <?php if ($st === 'selesai'): ?>
                                    <div style="font-size:11px;color:#166534;font-weight:600;margin-top:5px;">
                                        <i class="fa-solid fa-paper-plane"></i> Pesan terkirim ke user
                                    </div>
                                <?php endif; ?>
                            </td>
                            <td style="padding:14px;border-bottom:1px solid #eee;vertical-align:top;">
                                <form method="POST" style="display:flex;flex-direction:column;gap:8px;margin:0;min-width:240px;">
                                    <input type="hidden" name="action" value="update_keluhan">
                                    <input type="hidden" name="id_keluhan" value="<?= $idKeluhan ?>">

                                    <select name="status" style="padding:7px 10px;border:1px solid #CBD5E1;border-radius:8px;font-size:13px;">
                                        <option value="baru" <?= $st === 'baru' ? 'selected' : '' ?>>Baru</option>
                                        <option value="diproses" <?= $st === 'diproses' ? 'selected' : '' ?>>Diproses</option>
                                        <option value="selesai" <?= $st === 'selesai' ? 'selected' : '' ?>>Selesai</option>
                                    </select>

                                    <?php if ($replyCol !== ''): ?>
                                        <input type="text" name="tanggapan" value="<?= e($tanggapan) ?>" placeholder="Tulis balasan untuk penghuni..." style="padding:7px 10px;border:1px solid #CBD5E1;border-radius:8px;font-size:12.5px;">
                                    <?php endif; ?>

                                    <div style="display:flex;gap:6px;flex-wrap:wrap;">
                                        <button type="submit" style="background:#1A362D;color:#fff;border:none;padding:7px 12px;border-radius:8px;font-size:12px;font-weight:700;cursor:pointer;">
                                            Simpan
                                        </button>
                                        <?php if ($st !== 'selesai'): ?>
                                            <button type="submit" name="quick_selesai" value="1" style="background:#16A34A;color:#fff;border:none;padding:7px 12px;border-radius:8px;font-size:12px;font-weight:700;cursor:pointer;">
                                                <i class="fa-solid fa-check"></i> Konfirmasi Selesai
                                            </button>
                                        <?php endif; ?>
                                    </div>
                                </form>
                            </td>
                            <td style="padding:14px;border-bottom:1px solid #eee;vertical-align:top;">
                                <form method="POST" style="margin:0;" onsubmit="return confirm('Hapus pengaduan #<?= $idKeluhan ?>?');">
                                    <input type="hidden" name="action" value="delete_keluhan">
                                    <input type="hidden" name="id_keluhan" value="<?= $idKeluhan ?>">
                                    <button type="submit" style="background:#FEE2E2;color:#991B1B;border:none;padding:7px 11px;border-radius:8px;font-size:12px;font-weight:700;cursor:pointer;">
                                        Hapus
                                    </button>
                                </form>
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