<?php
require_once '../config/database.php';
require_once '../config/functions.php';

requireLogin();

// Cek hak akses menggunakan kunci sesi 'peran' dari login.php
$peranUser = $_SESSION['user']['peran'] ?? $_SESSION['user']['role'] ?? '';
if (!in_array($peranUser, ['admin', 'pemilik'], true)) {
    http_response_code(403);
    exit("Akses ditolak.");
}

$flash = null;

// Ambil daftar tipe kamar dari tabel `tipe_kamar`
$tipeList = [];
try {
    $tipeList = $pdo->query("SELECT * FROM tipe_kamar ORDER BY id_tipe ASC")->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) {
    $tipeList = [];
}

// Proses Tambah, Ubah Status, atau Hapus Kamar
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';

    if ($action === 'add_room') {
        $noKamar   = trim($_POST['no_kamar'] ?? '');
        $idTipe    = (int) ($_POST['id_tipe'] ?? 0);
        $kapasitas = (int) ($_POST['kapasitas'] ?? 1);
        $status    = $_POST['status'] ?? 'kosong';

        if ($noKamar === '') {
            $flash = ['type' => 'error', 'msg' => 'Nomor atau nama kamar wajib diisi.'];
        } else {
            try {
                // Cek duplikasi nomor kamar
                $cek = $pdo->prepare("SELECT COUNT(*) FROM kamar WHERE no_kamar = ?");
                $cek->execute([$noKamar]);
                if ((int) $cek->fetchColumn() > 0) {
                    $flash = ['type' => 'error', 'msg' => "Kamar {$noKamar} sudah terdaftar."];
                } else {
                    if ($idTipe > 0) {
                        $stmt = $pdo->prepare("INSERT INTO kamar (no_kamar, id_tipe, kapasitas, status) VALUES (?, ?, ?, ?)");
                        $stmt->execute([$noKamar, $idTipe, $kapasitas, $status]);
                    } else {
                        $stmt = $pdo->prepare("INSERT INTO kamar (no_kamar, kapasitas, status) VALUES (?, ?, ?)");
                        $stmt->execute([$noKamar, $kapasitas, $status]);
                    }
                    $flash = ['type' => 'success', 'msg' => "Unit kamar {$noKamar} berhasil ditambahkan."];
                }
            } catch (Throwable $e) {
                $flash = ['type' => 'error', 'msg' => 'Gagal menambah kamar: ' . $e->getMessage()];
            }
        }
    } elseif ($action === 'update_status') {
        $idKamar   = (int) ($_POST['id_kamar'] ?? 0);
        $status    = $_POST['status'] ?? 'kosong';
        $kapasitas = max(1, (int) ($_POST['kapasitas'] ?? 1));

        try {
            $stmt = $pdo->prepare("UPDATE kamar SET status = ?, kapasitas = ? WHERE id_kamar = ?");
            $stmt->execute([$status, $kapasitas, $idKamar]);
            $flash = ['type' => 'success', 'msg' => 'Status dan kapasitas kamar berhasil diperbarui.'];
        } catch (Throwable $e) {
            $flash = ['type' => 'error', 'msg' => 'Gagal memperbarui kamar: ' . $e->getMessage()];
        }
    } elseif ($action === 'delete_room') {
        $idKamar = (int) ($_POST['id_kamar'] ?? 0);
        try {
            $stmt = $pdo->prepare("DELETE FROM kamar WHERE id_kamar = ?");
            $stmt->execute([$idKamar]);
            $flash = ['type' => 'success', 'msg' => 'Unit kamar berhasil dihapus.'];
        } catch (Throwable $e) {
            $flash = ['type' => 'error', 'msg' => 'Kamar tidak dapat dihapus karena masih terhubung dengan riwayat booking atau kontrak sewa.'];
        }
    }
}

// Ambil semua data kamar beserta jumlah penghuni aktif
$rooms = [];
try {
    $sql = "
        SELECT 
            k.id_kamar,
            k.no_kamar,
            k.id_tipe,
            k.kapasitas,
            k.status,
            t.nama_tipe,
            t.fasilitas,
            IFNULL((
                SELECT SUM(ks.jumlah_orang)
                FROM kontrak_sewa ks
                WHERE ks.id_kamar = k.id_kamar AND ks.status = 'aktif'
            ), 0) AS penghuni_aktif
        FROM kamar k
        LEFT JOIN tipe_kamar t ON k.id_tipe = t.id_tipe
        ORDER BY k.id_kamar ASC
    ";
    $rooms = $pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) {
    $rooms = [];
}

// Hitung pengaduan baru untuk badge navbar
$newComplaints = 0;
try {
    $newComplaints = (int) $pdo->query("SELECT COUNT(*) FROM keluhan WHERE status = 'baru'")->fetchColumn();
} catch (Throwable $e) {
    $newComplaints = 0;
}
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Kelola Kamar | Admin Kost Indah</title>
    <link rel="stylesheet" href="../assets/css/style.css">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css">
    <link href="https://fonts.googleapis.com/css2?family=DM+Sans:wght@400;500;600;700&family=Manrope:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <style>
        .panel-card {
            background: #FFFFFF;
            padding: 28px;
            border-radius: 25px;
            margin-top: 30px;
            box-shadow: 0 10px 30px rgba(0, 0, 0, 0.03);
        }
        .form-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(190px, 1fr));
            gap: 14px;
            align-items: end;
        }
        .form-input {
            width: 100%;
            padding: 12px 14px;
            border: 1.5px solid #E2E8F0;
            border-radius: 12px;
            font-family: inherit;
            font-size: 14px;
            box-sizing: border-box;
        }
        .badge-status {
            padding: 5px 12px;
            border-radius: 999px;
            font-size: 12px;
            font-weight: 700;
            display: inline-block;
        }
        .st-kosong { background: #DCFCE7; color: #166534; }
        .st-sebagian { background: #FEF3C7; color: #92400E; }
        .st-penuh { background: #FEE2E2; color: #991B1B; }
        .st-perbaikan { background: #E2E8F0; color: #334155; }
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
        <a href="rooms.php" style="font-weight:700;color:#1A362D;">Kelola Kamar</a>
        <a href="bookings.php">Booking</a>
        <a href="invoices.php">Tagihan Bulanan</a>
        <a href="laporan_pendapatan.php">Hasil Laporan</a>
        <a href="keluhan.php" style="display:inline-flex;align-items:center;gap:6px;">
            Pengaduan
            <?php if ($newComplaints > 0): ?>
                <span style="background:#DC2626;color:#fff;font-size:11px;font-weight:700;padding:2px 8px;border-radius:999px;">
                    <?= $newComplaints ?>
                </span>
            <?php endif; ?>
        </a>
        <a href="../logout.php" class="btn-outline">Logout</a>
    </div>
</nav>

<section class="rooms-section" style="padding-top:50px;padding-bottom:80px;">
    <span class="section-tag">MANAJEMEN UNIT</span>
    <h2 style="font-family:Manrope;font-size:38px;font-weight:800;margin:8px 0;">
        Kelola <span style="color:#8EC5B4">Kamar.</span>
    </h2>
    <p style="color:var(--muted);">
        Tambah unit kamar baru, atur jumlah kasur (kapasitas 1 atau 2 orang), dan perbarui status ketersediaan kamar.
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
            <?= e($flash['msg']) ?>
        </div>
    <?php endif; ?>

    <!-- Form Tambah Unit Kamar -->
    <div class="panel-card">
        <h3 style="margin:0 0 18px;font-family:Manrope;">Tambah Unit Kamar Baru</h3>
        <form method="POST" class="form-grid">
            <input type="hidden" name="action" value="add_room">

            <div>
                <label style="display:block;font-size:13px;font-weight:700;margin-bottom:6px;">Nomor / Nama Kamar</label>
                <input type="text" name="no_kamar" class="form-input" placeholder="Contoh: K-18" required>
            </div>

            <?php if (!empty($tipeList)): ?>
            <div>
                <label style="display:block;font-size:13px;font-weight:700;margin-bottom:6px;">Tipe Kamar</label>
                <select name="id_tipe" class="form-input">
                    <?php foreach ($tipeList as $tp): ?>
                        <option value="<?= (int) $tp['id_tipe'] ?>">
                            <?= e($tp['nama_tipe']) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <?php endif; ?>

            <div>
                <label style="display:block;font-size:13px;font-weight:700;margin-bottom:6px;">Jumlah Kasur / Kapasitas</label>
                <select name="kapasitas" class="form-input">
                    <option value="1">1 Kasur (Maks. 1 Orang)</option>
                    <option value="2" selected>2 Kasur (Maks. 2 Orang)</option>
                </select>
            </div>

            <div>
                <label style="display:block;font-size:13px;font-weight:700;margin-bottom:6px;">Status Awal</label>
                <select name="status" class="form-input">
                    <option value="kosong">Kosong (Tersedia)</option>
                    <option value="terisi_sebagian">Terisi Sebagian</option>
                    <option value="penuh">Penuh</option>
                    <option value="perbaikan">Perbaikan</option>
                </select>
            </div>

            <div>
                <button type="submit" class="btn-primary" style="width:100%;justify-content:center;padding:13px 20px;">
                    <i class="fa-solid fa-plus"></i> Tambah Kamar
                </button>
            </div>
        </form>
    </div>

    <!-- Tabel Daftar Kamar -->
    <div class="panel-card" style="overflow-x:auto;">
        <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:20px;">
            <h3 style="margin:0;font-family:Manrope;">Daftar Seluruh Unit Kamar (<?= count($rooms) ?> Unit)</h3>
        </div>

        <table style="width:100%;border-collapse:collapse;min-width:720px;">
            <thead>
                <tr style="background:#F5F5F0;">
                    <th style="padding:14px;text-align:left;">No. Kamar</th>
                    <th style="padding:14px;text-align:left;">Tipe &amp; Fasilitas</th>
                    <th style="padding:14px;text-align:left;">Penghuni Aktif</th>
                    <th style="padding:14px;text-align:left;">Status</th>
                    <th style="padding:14px;text-align:left;">Ubah Kapasitas &amp; Status</th>
                    <th style="padding:14px;text-align:left;">Hapus</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($rooms)): ?>
                    <tr>
                        <td colspan="6" style="padding:25px;text-align:center;color:var(--muted);">
                            Belum ada data kamar di database.
                        </td>
                    </tr>
                <?php else: ?>
                    <?php foreach ($rooms as $r): ?>
                        <?php
                            $st = $r['status'] ?? 'kosong';
                            $badgeClass = 'st-kosong';
                            if ($st === 'terisi_sebagian') $badgeClass = 'st-sebagian';
                            elseif ($st === 'penuh') $badgeClass = 'st-penuh';
                            elseif ($st === 'perbaikan') $badgeClass = 'st-perbaikan';
                        ?>
                        <tr>
                            <td style="padding:14px;border-bottom:1px solid #eee;">
                                <strong>Kamar <?= e($r['no_kamar']) ?></strong>
                            </td>
                            <td style="padding:14px;border-bottom:1px solid #eee;">
                                <strong><?= e($r['nama_tipe'] ?: ($r['kapasitas'] == 1 ? 'Tipe 1 Kasur' : 'Tipe 2 Kasur')) ?></strong><br>
                                <small style="color:#64748B;"><?= e($r['fasilitas'] ?: 'Kasur, Lemari, Non-AC, KM Luar, WiFi') ?></small>
                            </td>
                            <td style="padding:14px;border-bottom:1px solid #eee;">
                                <?= (int) $r['penghuni_aktif'] ?> / <?= (int) $r['kapasitas'] ?> orang
                            </td>
                            <td style="padding:14px;border-bottom:1px solid #eee;">
                                <span class="badge-status <?= $badgeClass ?>">
                                    <?= e(ucwords(str_replace('_', ' ', $st))) ?>
                                </span>
                            </td>
                            <td style="padding:14px;border-bottom:1px solid #eee;">
                                <form method="POST" style="display:flex;gap:8px;align-items:center;margin:0;">
                                    <input type="hidden" name="action" value="update_status">
                                    <input type="hidden" name="id_kamar" value="<?= (int) $r['id_kamar'] ?>">
                                    <select name="kapasitas" style="padding:7px 10px;border:1px solid #CBD5E1;border-radius:8px;font-size:13px;">
                                        <option value="1" <?= (int) $r['kapasitas'] === 1 ? 'selected' : '' ?>>1 Kasur</option>
                                        <option value="2" <?= (int) $r['kapasitas'] === 2 ? 'selected' : '' ?>>2 Kasur</option>
                                    </select>
                                    <select name="status" style="padding:7px 10px;border:1px solid #CBD5E1;border-radius:8px;font-size:13px;">
                                        <option value="kosong" <?= $st === 'kosong' ? 'selected' : '' ?>>Kosong</option>
                                        <option value="terisi_sebagian" <?= $st === 'terisi_sebagian' ? 'selected' : '' ?>>Terisi Sebagian</option>
                                        <option value="penuh" <?= $st === 'penuh' ? 'selected' : '' ?>>Penuh</option>
                                        <option value="perbaikan" <?= $st === 'perbaikan' ? 'selected' : '' ?>>Perbaikan</option>
                                    </select>
                                    <button type="submit" style="background:#1A362D;color:#fff;border:none;padding:7px 12px;border-radius:8px;font-size:12px;font-weight:700;cursor:pointer;">
                                        Simpan
                                    </button>
                                </form>
                            </td>
                            <td style="padding:14px;border-bottom:1px solid #eee;">
                                <form method="POST" style="margin:0;" onsubmit="return confirm('Hapus Kamar <?= e($r['no_kamar']) ?>?');">
                                    <input type="hidden" name="action" value="delete_room">
                                    <input type="hidden" name="id_kamar" value="<?= (int) $r['id_kamar'] ?>">
                                    <button type="submit" style="background:#FEE2E2;color:#991B1B;border:none;padding:7px 12px;border-radius:8px;font-size:12px;font-weight:700;cursor:pointer;">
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