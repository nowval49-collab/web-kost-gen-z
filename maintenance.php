<?php

require_once '../config/database.php';
require_once '../config/functions.php';

requireLogin();

if (($_SESSION['user']['role'] ?? '') !== 'admin') {
    http_response_code(403);
    exit("Akses ditolak.");
}

$flash = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';

    if ($action === 'update_ticket') {
        $id = (int) ($_POST['ticket_id'] ?? 0);
        $status = $_POST['status'] ?? 'Pending';
        $catatan = trim($_POST['catatan_admin'] ?? '');

        $stmt = $pdo->prepare("UPDATE maintenance_requests SET status = ?, catatan_admin = ? WHERE id = ?");
        $stmt->execute([$status, $catatan, $id]);
        $flash = ['type' => 'success', 'msg' => 'Status perbaikan berhasil diperbarui.'];
    } elseif ($action === 'create_ticket') {
        $roomId = (int) ($_POST['room_id'] ?? 0);
        $judul = trim($_POST['judul'] ?? '');
        $deskripsi = trim($_POST['deskripsi'] ?? '');
        $prioritas = $_POST['prioritas'] ?? 'Sedang';

        if ($roomId > 0 && $judul !== '') {
            $stmt = $pdo->prepare("
                INSERT INTO maintenance_requests (room_id, judul, deskripsi, prioritas, status, created_at)
                VALUES (?, ?, ?, ?, 'Pending', NOW())
            ");
            $stmt->execute([$roomId, $judul, $deskripsi, $prioritas]);
            $flash = ['type' => 'success', 'msg' => 'Tiket perbaikan baru berhasil dicatat.'];
        }
    }
}

$countPending = $pdo->query("SELECT COUNT(*) FROM maintenance_requests WHERE status = 'Pending'")->fetchColumn();
$countProcess = $pdo->query("SELECT COUNT(*) FROM maintenance_requests WHERE status = 'Diproses'")->fetchColumn();
$countDone    = $pdo->query("SELECT COUNT(*) FROM maintenance_requests WHERE status = 'Selesai'")->fetchColumn();

$tickets = $pdo->query("
    SELECT maintenance_requests.*, rooms.nama_kost AS nama_kamar, users.name AS pelapor
    FROM maintenance_requests
    JOIN rooms ON maintenance_requests.room_id = rooms.id
    LEFT JOIN users ON maintenance_requests.user_id = users.id
    ORDER BY FIELD(maintenance_requests.status, 'Pending', 'Diproses', 'Selesai'), maintenance_requests.created_at DESC
")->fetchAll(PDO::FETCH_ASSOC);

$roomsList = $pdo->query("SELECT id, nama_kost FROM rooms ORDER BY nama_kost ASC")->fetchAll(PDO::FETCH_ASSOC);
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Maintenance & Keluhan | RuangVibe</title>
    <link rel="stylesheet" href="../assets/css/style.css">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css">
    <link href="https://fonts.googleapis.com/css2?family=DM+Sans:wght@400;500;600;700&family=Manrope:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <style>
        .rv-badge { padding: 6px 14px; border-radius: 999px; font-size: 12px; font-weight: 700; display: inline-block; }
        .st-pending { background: #FEE2E2; color: #991B1B; }
        .st-diproses { background: #FEF3C7; color: #92400E; }
        .st-selesai { background: #DCFCE7; color: #166534; }
        .prio-tinggi { color: #DC2626; font-weight: 700; }
        .prio-sedang { color: #D97706; font-weight: 700; }
        .prio-rendah { color: #059669; font-weight: 700; }
        .rv-btn { background: #1E293B; color: #fff; border: none; padding: 12px 22px; border-radius: 14px; font-weight: 600; cursor: pointer; display: inline-flex; align-items: center; gap: 8px; transition: .2s; }
        .rv-btn:hover { background: #8EC5B4; color: #0F172A; }
        .rv-alert { padding: 15px 22px; border-radius: 16px; margin-top: 25px; font-weight: 600; background: #DCFCE7; color: #166534; }
        .modal-backdrop { display: none; position: fixed; inset: 0; background: rgba(15,23,42,.5); z-index: 999; align-items: center; justify-content: center; padding: 20px; }
        .modal-backdrop.open { display: flex; }
        .modal-box { background: #fff; border-radius: 25px; padding: 32px; width: 100%; max-width: 480px; }
        .form-group { margin-bottom: 16px; }
        .form-group label { display: block; font-size: 13px; font-weight: 700; margin-bottom: 6px; color: #334155; }
        .form-control { width: 100%; padding: 12px 14px; border: 1.5px solid #E2E8F0; border-radius: 12px; font-family: inherit; font-size: 14px; box-sizing: border-box; }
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
        <a href="tenants.php">Penghuni</a>
        <a href="invoices.php">Tagihan</a>
        <a href="laporan_pendapatan.php">Hasil Laporan</a>
        <a href="maintenance.php" style="font-weight:700;color:#8EC5B4;">Maintenance</a>
        <a href="../logout.php" class="btn-outline">Logout</a>
    </div>
</nav>

<section class="rooms-section" style="padding-top:60px">
    <div style="display:flex;justify-content:space-between;align-items:flex-end;flex-wrap:wrap;gap:20px;">
        <div>
            <span class="section-tag">FACILITY CARE</span>
            <h2 style="font-family:Manrope;font-size:40px;font-weight:800;margin:8px 0 0;">
                Keluhan & <span style="color:#8EC5B4">Maintenance.</span>
            </h2>
            <p style="color:var(--muted);margin-top:10px">
                Pantau laporan kerusakan kamar dan jadwalkan perbaikan teknisi.
            </p>
        </div>
        <button type="button" class="rv-btn" onclick="document.getElementById('modalNewTicket').classList.add('open')">
            <i class="fa-solid fa-wrench"></i> Catat Perbaikan
        </button>
    </div>

    <?php if ($flash): ?>
        <div class="rv-alert"><?= e($flash['msg']) ?></div>
    <?php endif; ?>

    <!-- Kartu Status Tiket -->
    <div class="room-grid" style="margin-top:35px;grid-template-columns:repeat(auto-fit,minmax(240px,1fr));">
        <div class="room-card">
            <div class="room-info">
                <span class="section-tag">MENUNGGU</span>
                <h2 style="font-size:42px;color:#DC2626;"><?= (int)$countPending ?></h2>
                <p>Laporan baru belum ditangani.</p>
            </div>
        </div>
        <div class="room-card">
            <div class="room-info">
                <span class="section-tag">SEDANG DIPROSES</span>
                <h2 style="font-size:42px;color:#D97706;"><?= (int)$countProcess ?></h2>
                <p>Dalam pengerjaan teknisi.</p>
            </div>
        </div>
        <div class="room-card">
            <div class="room-info">
                <span class="section-tag">SELESAI</span>
                <h2 style="font-size:42px;color:#16A34A;"><?= (int)$countDone ?></h2>
                <p>Perbaikan telah tuntas.</p>
            </div>
        </div>
    </div>

    <!-- Tabel Laporan -->
    <div style="background:white;padding:30px;border-radius:25px;margin-top:40px;overflow-x:auto;">
        <h3 style="margin-bottom:25px;">Daftar Tiket Perbaikan</h3>
        <table style="width:100%;border-collapse:collapse;min-width:760px;">
            <thead>
                <tr style="background:#F5F5F0">
                    <th style="padding:15px;text-align:left">Kamar & Pelapor</th>
                    <th style="padding:15px;text-align:left">Keluhan</th>
                    <th style="padding:15px;text-align:left">Prioritas</th>
                    <th style="padding:15px;text-align:left">Status</th>
                    <th style="padding:15px;text-align:left">Catatan Admin</th>
                    <th style="padding:15px;text-align:left">Aksi</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($tickets)): ?>
                    <tr>
                        <td colspan="6" style="padding:30px;text-align:center;color:var(--muted);">
                            Belum ada laporan kerusakan. Semua fasilitas dalam kondisi prima!
                        </td>
                    </tr>
                <?php else: ?>
                    <?php foreach ($tickets as $tk): ?>
                        <?php
                            $stClass = 'st-pending';
                            if ($tk['status'] === 'Diproses') $stClass = 'st-diproses';
                            elseif ($tk['status'] === 'Selesai') $stClass = 'st-selesai';

                            $prioClass = 'prio-' . strtolower($tk['prioritas'] ?? 'sedang');
                        ?>
                        <tr>
                            <td style="padding:15px;border-bottom:1px solid #eee">
                                <strong><?= e($tk['nama_kamar']) ?></strong><br>
                                <span style="font-size:12px;color:var(--muted);">
                                    Oleh: <?= e($tk['pelapor'] ?? 'Admin / Umum') ?>
                                </span>
                            </td>
                            <td style="padding:15px;border-bottom:1px solid #eee;max-width:260px;">
                                <strong><?= e($tk['judul']) ?></strong>
                                <p style="margin:4px 0 0;font-size:13px;color:var(--muted);"><?= e($tk['deskripsi']) ?></p>
                            </td>
                            <td style="padding:15px;border-bottom:1px solid #eee">
                                <span class="<?= e($prioClass) ?>"><?= e($tk['prioritas']) ?></span>
                            </td>
                            <td style="padding:15px;border-bottom:1px solid #eee">
                                <span class="rv-badge <?= $stClass ?>"><?= e($tk['status']) ?></span>
                            </td>
                            <td style="padding:15px;border-bottom:1px solid #eee;font-size:13px;color:#475569;">
                                <?= !empty($tk['catatan_admin']) ? e($tk['catatan_admin']) : '-' ?>
                            </td>
                            <td style="padding:15px;border-bottom:1px solid #eee">
                                <button type="button"
                                    style="background:#F5F5F0;border:none;padding:8px 14px;border-radius:10px;font-weight:600;cursor:pointer;"
                                    onclick='openUpdateModal(<?= json_encode($tk, JSON_HEX_APOS | JSON_HEX_QUOT) ?>)'>
                                    Update
                                </button>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</section>

<!-- Modal Update Tiket -->
<div class="modal-backdrop" id="modalUpdateTicket" onclick="if(event.target===this)this.classList.remove('open')">
    <div class="modal-box">
        <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:20px;">
            <h3 style="margin:0;font-family:Manrope;">Update Progres Perbaikan</h3>
            <button type="button" onclick="document.getElementById('modalUpdateTicket').classList.remove('open')" style="background:none;border:none;font-size:20px;cursor:pointer;">&times;</button>
        </div>
        <form method="POST">
            <input type="hidden" name="action" value="update_ticket">
            <input type="hidden" name="ticket_id" id="updTicketId">
            <div class="form-group">
                <label>Status Pengerjaan</label>
                <select name="status" id="updStatus" class="form-control">
                    <option value="Pending">Pending</option>
                    <option value="Diproses">Diproses</option>
                    <option value="Selesai">Selesai</option>
                </select>
            </div>
            <div class="form-group">
                <label>Catatan Teknisi / Admin</label>
                <textarea name="catatan_admin" id="updCatatan" rows="3" class="form-control" placeholder="Contoh: Teknisi AC dijadwalkan besok jam 10.00"></textarea>
            </div>
            <button type="submit" class="rv-btn" style="width:100%;justify-content:center;">Simpan Perubahan</button>
        </form>
    </div>
</div>

<!-- Modal Tambah Tiket -->
<div class="modal-backdrop" id="modalNewTicket" onclick="if(event.target===this)this.classList.remove('open')">
    <div class="modal-box">
        <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:20px;">
            <h3 style="margin:0;font-family:Manrope;">Catat Perbaikan Baru</h3>
            <button type="button" onclick="document.getElementById('modalNewTicket').classList.remove('open')" style="background:none;border:none;font-size:20px;cursor:pointer;">&times;</button>
        </div>
        <form method="POST">
            <input type="hidden" name="action" value="create_ticket">
            <div class="form-group">
                <label>Unit / Kamar</label>
                <select name="room_id" class="form-control" required>
                    <option value="">-- Pilih Kamar --</option>
                    <?php foreach ($roomsList as $r): ?>
                        <option value="<?= (int)$r['id'] ?>"><?= e($r['nama_kost']) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="form-group">
                <label>Judul Kerusakan</label>
                <input type="text" name="judul" class="form-control" placeholder="Contoh: Keran kamar mandi bocor" required>
            </div>
            <div class="form-group">
                <label>Prioritas</label>
                <select name="prioritas" class="form-control">
                    <option value="Rendah">Rendah</option>
                    <option value="Sedang" selected>Sedang</option>
                    <option value="Tinggi">Tinggi (Darurat)</option>
                </select>
            </div>
            <div class="form-group">
                <label>Detail Keterangan</label>
                <textarea name="deskripsi" rows="3" class="form-control" placeholder="Jelaskan kondisi kerusakan..."></textarea>
            </div>
            <button type="submit" class="rv-btn" style="width:100%;justify-content:center;">Simpan Tiket</button>
        </form>
    </div>
</div>

<script>
function openUpdateModal(data) {
    document.getElementById('updTicketId').value = data.id;
    document.getElementById('updStatus').value = data.status;
    document.getElementById('updCatatan').value = data.catatan_admin || '';
    document.getElementById('modalUpdateTicket').classList.add('open');
}
</script>
</body>
</html>