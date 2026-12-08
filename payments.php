<?php
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/functions.php';

requireLogin('../login.php');
cekBookingKedaluwarsa($pdo);
sinkronisasiTagihanOtomatis($pdo);

if (isAdmin()) {
    header('Location: ../admin/invoices.php');
    exit;
}

$user      = $_SESSION['user'] ?? [];
$idUser    = (int) ($user['id_user'] ?? $user['id'] ?? 0);
$idPenyewa = (int) ($user['id_penyewa'] ?? 0);
$namaUser  = trim((string) ($user['nama_lengkap'] ?? $user['nama'] ?? 'Penghuni'));
$noHpUser  = trim((string) ($user['no_hp'] ?? $user['no_wa'] ?? $user['telepon'] ?? ''));

// Data Rekening & Kontak Pemilik Kost Indah
$bankNama     = 'Bank BRI';
$bankNoRek    = '385801034132534';
$bankAtasNama = 'Pengelola Kost Putri Indah'; // Sesuaikan dengan nama di buku tabungan BRI
$waOwner      = '6281254690655';

// Pastikan kolom `bukti_bayar` tersedia pada tabel `tagihan_bulanan`
try {
    $tCols = $pdo->query("SHOW COLUMNS FROM tagihan_bulanan")->fetchAll(PDO::FETCH_COLUMN);
    if (!in_array('bukti_bayar', $tCols, true)) {
        $pdo->exec("ALTER TABLE tagihan_bulanan ADD COLUMN bukti_bayar VARCHAR(255) NULL");
    }
} catch (Throwable $e) {
    // Abaikan jika tabel belum siap
}

// Deteksi primary key & status tabel `booking`
$bCols     = $pdo->query("SHOW COLUMNS FROM booking")->fetchAll(PDO::FETCH_COLUMN);
$pkBooking = in_array('id_booking', $bCols, true) ? 'id_booking' : (in_array('id', $bCols, true) ? 'id' : $bCols[0]);
$stBooking = in_array('status_booking', $bCols, true) ? 'status_booking' : (in_array('status', $bCols, true) ? 'status' : 'status_booking');

// Ambil daftar tagihan penghuni yang belum lunas
$tagihanBelumLunas = [];
try {
    $stmtT = $pdo->prepare("
        SELECT * FROM tagihan_bulanan
        WHERE LOWER(nama_penghuni) = LOWER(?)
          AND status_bayar != 'Lunas'
        ORDER BY jatuh_tempo ASC
    ");
    $stmtT->execute([$namaUser]);
    $tagihanBelumLunas = $stmtT->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) {
    $tagihanBelumLunas = [];
}

// Ambil daftar booking penghuni yang masih menunggu / dikonfirmasi
$bookingAktifList = [];
try {
    $whereB  = [];
    $paramsB = [];
    if (in_array('id_user', $bCols, true) && $idUser > 0) {
        $whereB[]  = "b.id_user = ?";
        $paramsB[] = $idUser;
    }
    foreach (['nama_pemesan', 'nama_lengkap', 'nama'] as $colN) {
        if (in_array($colN, $bCols, true) && $namaUser !== '') {
            $whereB[]  = "LOWER(b.{$colN}) = LOWER(?)";
            $paramsB[] = $namaUser;
            break;
        }
    }
    if (!empty($whereB)) {
        $sqlB = "
            SELECT b.*, k.no_kamar
            FROM booking b
            LEFT JOIN kamar k ON b.id_kamar = k.id_kamar
            WHERE (" . implode(' OR ', $whereB) . ")
              AND LOWER(b.{$stBooking}) IN ('menunggu', 'pending', 'dikonfirmasi', 'disetujui')
            ORDER BY b.{$pkBooking} DESC
        ";
        $stmtB = $pdo->prepare($sqlB);
        $stmtB->execute($paramsB);
        $bookingAktifList = $stmtB->fetchAll(PDO::FETCH_ASSOC);
    }
} catch (Throwable $e) {
    $bookingAktifList = [];
}

// Tentukan item pembayaran yang dipilih
$reqTagihanId = (int) ($_GET['tagihan_id'] ?? $_POST['tagihan_id'] ?? 0);
$reqBookingId = (int) ($_GET['booking_id'] ?? $_POST['booking_id'] ?? 0);

$selectedType  = '';
$selectedId    = 0;
$judulItem     = '';
$subJudulItem  = '';
$nominalBayar  = 0.0;
$buktiExisting = '';

if ($reqTagihanId > 0) {
    foreach ($tagihanBelumLunas as $tg) {
        if ((int) $tg['id_tagihan'] === $reqTagihanId) {
            $selectedType  = 'tagihan';
            $selectedId    = $reqTagihanId;
            $judulItem     = $tg['periode_bulan'] . ' (Kamar ' . ($tg['no_kamar'] ?? '-') . ')';
            $subJudulItem  = 'No. Kuitansi: ' . $tg['no_kuitansi'] . ' • Jatuh Tempo: ' . date('d M Y', strtotime($tg['jatuh_tempo']));
            $nominalBayar  = (float) $tg['nominal'];
            $buktiExisting = (string) ($tg['bukti_bayar'] ?? '');
            break;
        }
    }
} elseif ($reqBookingId > 0) {
    foreach ($bookingAktifList as $bk) {
        if ((int) $bk[$pkBooking] === $reqBookingId) {
            $selectedType  = 'booking';
            $selectedId    = $reqBookingId;
            $judulItem     = 'Booking Kamar ' . ($bk['no_kamar'] ?? $bk['id_kamar']);
            $tglMsk        = $bk['tanggal_masuk'] ?? $bk['tgl_masuk'] ?? '';
            $subJudulItem  = 'Rencana Masuk: ' . ($tglMsk !== '' ? date('d M Y', strtotime($tglMsk)) : '-');
            $nominalBayar  = (float) ($bk['total_bayar'] ?? 0);
            $buktiExisting = (string) ($bk['bukti_bayar'] ?? '');
            break;
        }
    }
} elseif (!empty($tagihanBelumLunas)) {
    $tg            = $tagihanBelumLunas[0];
    $selectedType  = 'tagihan';
    $selectedId    = (int) $tg['id_tagihan'];
    $judulItem     = $tg['periode_bulan'] . ' (Kamar ' . ($tg['no_kamar'] ?? '-') . ')';
    $subJudulItem  = 'No. Kuitansi: ' . $tg['no_kuitansi'] . ' • Jatuh Tempo: ' . date('d M Y', strtotime($tg['jatuh_tempo']));
    $nominalBayar  = (float) $tg['nominal'];
    $buktiExisting = (string) ($tg['bukti_bayar'] ?? '');
} elseif (!empty($bookingAktifList)) {
    $bk            = $bookingAktifList[0];
    $selectedType  = 'booking';
    $selectedId    = (int) $bk[$pkBooking];
    $judulItem     = 'Booking Kamar ' . ($bk['no_kamar'] ?? $bk['id_kamar']);
    $tglMsk        = $bk['tanggal_masuk'] ?? $bk['tgl_masuk'] ?? '';
    $subJudulItem  = 'Rencana Masuk: ' . ($tglMsk !== '' ? date('d M Y', strtotime($tglMsk)) : '-');
    $nominalBayar  = (float) ($bk['total_bayar'] ?? 0);
    $buktiExisting = (string) ($bk['bukti_bayar'] ?? '');
}

$flash = null;

// Proses Simpan Bukti Pembayaran
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['kirim_pembayaran'])) {
    $jenisTarget = trim((string) ($_POST['jenis_target'] ?? ''));
    $idTarget    = (int) ($_POST['id_target'] ?? 0);
    $metodeBayar = trim((string) ($_POST['metode_pembayaran'] ?? 'Transfer Bank BRI'));

    if ($idTarget <= 0 || !in_array($jenisTarget, ['tagihan', 'booking'], true)) {
        $flash = ['type' => 'error', 'msg' => 'Tidak ada tagihan atau booking aktif yang dipilih.'];
    } else {
        $buktiPath = null;
        if (!empty($_FILES['bukti_bayar']['name'])) {
            $ext = strtolower(pathinfo($_FILES['bukti_bayar']['name'], PATHINFO_EXTENSION));
            if (!in_array($ext, ['jpg', 'jpeg', 'png', 'webp'], true)) {
                $flash = ['type' => 'error', 'msg' => 'Format file harus berupa gambar (JPG, PNG, atau WEBP).'];
            } else {
                $uploadDir = __DIR__ . '/../uploads/bukti_booking';
                if (!is_dir($uploadDir)) {
                    mkdir($uploadDir, 0777, true);
                }
                $fileName = 'pay_' . $jenisTarget . '_' . $idTarget . '_' . time() . '.' . $ext;
                if (move_uploaded_file($_FILES['bukti_bayar']['tmp_name'], $uploadDir . '/' . $fileName)) {
                    $buktiPath = 'uploads/bukti_booking/' . $fileName;
                }
            }
        } elseif ($metodeBayar !== 'Uang Tunai' && $buktiExisting === '') {
            $flash = ['type' => 'error', 'msg' => 'Silakan unggah foto/screenshot bukti transfer BRI atau QRIS terlebih dahulu.'];
        }

        if ($flash === null) {
            try {
                if ($jenisTarget === 'tagihan') {
                    if ($buktiPath !== null) {
                        $pdo->prepare("UPDATE tagihan_bulanan SET metode_bayar = ?, bukti_bayar = ? WHERE id_tagihan = ?")
                            ->execute([$metodeBayar, $buktiPath, $idTarget]);
                        $buktiExisting = $buktiPath;
                    } else {
                        $pdo->prepare("UPDATE tagihan_bulanan SET metode_bayar = ? WHERE id_tagihan = ?")
                            ->execute([$metodeBayar, $idTarget]);
                    }
                } elseif ($jenisTarget === 'booking') {
                    if ($buktiPath !== null) {
                        $pdo->prepare("UPDATE booking SET metode_pembayaran = ?, bukti_bayar = ? WHERE {$pkBooking} = ?")
                            ->execute([$metodeBayar, $buktiPath, $idTarget]);
                        $buktiExisting = $buktiPath;
                    } else {
                        $pdo->prepare("UPDATE booking SET metode_pembayaran = ? WHERE {$pkBooking} = ?")
                            ->execute([$metodeBayar, $idTarget]);
                    }
                }

                $flash = [
                    'type' => 'success',
                    'msg'  => 'Konfirmasi pembayaran berhasil dikirim! Admin Kost Indah akan segera memverifikasi dan menerbitkan status Lunas.'
                ];
            } catch (Throwable $e) {
                $flash = ['type' => 'error', 'msg' => 'Gagal menyimpan bukti pembayaran: ' . $e->getMessage()];
            }
        }
    }
}
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Pembayaran Sewa Kost | Kost Putri Indah</title>
    <link rel="stylesheet" href="../assets/css/style.css">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css">
    <link href="https://fonts.googleapis.com/css2?family=DM+Sans:wght@400;500;600;700&family=Manrope:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <script src="https://cdnjs.cloudflare.com/ajax/libs/qrcodejs/1.0.0/qrcode.min.js"></script>
    <style>
        .pay-wrap {
            max-width: 720px;
            margin: 42px auto 80px;
            padding: 0 20px;
        }
        .pay-card {
            background: #FFFFFF;
            border-radius: 30px;
            padding: 34px;
            box-shadow: 0 16px 40px rgba(0, 0, 0, 0.05);
            border: 1px solid rgba(0, 0, 0, 0.05);
        }
        .bill-summary {
            background: #F8FAFC;
            border: 1px solid #E2E8F0;
            border-radius: 18px;
            padding: 18px 20px;
            margin: 20px 0;
        }
        .bri-banner {
            background: linear-gradient(135deg, #00529C 0%, #003B73 100%);
            color: #FFFFFF;
            border-radius: 18px;
            padding: 20px;
            margin-bottom: 18px;
        }
        .btn-copy-rek {
            background: rgba(255, 255, 255, 0.2);
            color: #FFFFFF;
            border: 1px solid rgba(255, 255, 255, 0.45);
            padding: 6px 12px;
            border-radius: 8px;
            font-size: 12px;
            font-weight: 700;
            cursor: pointer;
        }
        .pay-methods {
            display: grid;
            grid-template-columns: repeat(3, 1fr);
            gap: 10px;
            margin-bottom: 18px;
        }
        @media (max-width: 600px) {
            .pay-methods { grid-template-columns: 1fr; }
        }
        .method-pill {
            border: 1.5px solid #CBD5E1;
            border-radius: 14px;
            padding: 12px;
            cursor: pointer;
            display: flex;
            align-items: center;
            gap: 8px;
            font-weight: 700;
            font-size: 13.5px;
        }
        .method-pill:has(input:checked) {
            border-color: #1A362D;
            background: #F0FDF4;
        }
        .qr-box {
            background: #F8FAFC;
            border: 1px dashed #CBD5E1;
            border-radius: 18px;
            padding: 18px;
            text-align: center;
            margin-bottom: 18px;
        }
        .qr-inner {
            background: #FFFFFF;
            padding: 12px;
            border-radius: 14px;
            display: inline-block;
            border: 1px solid #E2E8F0;
            margin: 8px auto;
        }
        .form-label {
            display: block;
            font-size: 13.5px;
            font-weight: 700;
            color: #1E293B;
            margin-bottom: 6px;
        }
        .form-input {
            width: 100%;
            padding: 12px 14px;
            border: 1.5px solid #CBD5E1;
            border-radius: 14px;
            font-family: inherit;
            font-size: 14px;
            box-sizing: border-box;
            margin-bottom: 16px;
        }
    </style>
</head>
<body>

<nav class="navbar">
    <a href="../index.php" class="logo">
        <span class="logo-icon"><i class="fa-solid fa-house"></i></span>
        Kost<span>Indah.</span>
    </a>

    <div class="nav-actions" style="display:flex;align-items:center;gap:14px;flex-wrap:wrap;">
        <a href="../index.php">Beranda</a>
        <a href="dashboard.php">Dashboard Saya</a>
        <a href="payments.php" style="font-weight:700;color:#1A362D;">Pembayaran</a>
        <a href="../pengaduan.php">Lapor Keluhan</a>
        <a href="../logout.php" class="btn-outline">Logout</a>
    </div>
</nav>

<div class="pay-wrap">
    <div class="pay-card">
        <span class="section-tag">PEMBAYARAN DIGITAL &amp; KONFIRMASI</span>
        <h1 style="font-family:Manrope;font-size:32px;font-weight:800;margin:8px 0 4px;">
            Pembayaran <span style="color:#8EC5B4;">Kost Indah.</span>
        </h1>
        <p style="color:#64748B;font-size:14px;margin:0;">
            Lakukan transfer ke rekening Bank BRI resmi atau pindai Kode QR di bawah ini, lalu unggah bukti pembayaran Anda.
        </p>

        <?php if ($flash): ?>
            <div style="
                padding:14px 16px;border-radius:14px;margin-top:18px;font-size:13.5px;font-weight:600;
                background:<?= $flash['type'] === 'success' ? '#DCFCE7' : '#FEE2E2' ?>;
                color:<?= $flash['type'] === 'success' ? '#166534' : '#991B1B' ?>;
            ">
                <?= e($flash['msg']) ?>
            </div>
        <?php endif; ?>

        <!-- Pilihan Tagihan / Booking jika penghuni memiliki lebih dari 1 item -->
        <?php if (count($tagihanBelumLunas) + count($bookingAktifList) > 1): ?>
            <div style="margin-top:18px;">
                <label class="form-label">Pilih Tagihan / Booking yang Akan Dibayar:</label>
                <select class="form-input" onchange="if(this.value) window.location.href=this.value;">
                    <?php foreach ($tagihanBelumLunas as $tg): ?>
                        <option value="payments.php?tagihan_id=<?= (int) $tg['id_tagihan'] ?>" <?= ($selectedType === 'tagihan' && $selectedId === (int) $tg['id_tagihan']) ? 'selected' : '' ?>>
                            [Tagihan] <?= e($tg['periode_bulan']) ?> — <?= formatRupiah((float) $tg['nominal']) ?>
                        </option>
                    <?php endforeach; ?>
                    <?php foreach ($bookingAktifList as $bk): ?>
                        <option value="payments.php?booking_id=<?= (int) $bk[$pkBooking] ?>" <?= ($selectedType === 'booking' && $selectedId === (int) $bk[$pkBooking]) ? 'selected' : '' ?>>
                            [Booking] Kamar <?= e($bk['no_kamar'] ?? $bk['id_kamar']) ?> — <?= formatRupiah((float) ($bk['total_bayar'] ?? 0)) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
        <?php endif; ?>

        <!-- Kartu Rekening Bank BRI -->
        <div class="bri-banner" style="margin-top:20px;">
            <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:8px;">
                <span style="font-weight:800;font-size:15px;">
                    <i class="fa-solid fa-building-columns"></i> TRANSFER <?= e(strtoupper($bankNama)) ?>
                </span>
                <button type="button" class="btn-copy-rek" onclick="salinNoRek('<?= e($bankNoRek) ?>', this)">
                    <i class="fa-regular fa-copy"></i> Salin No. Rek
                </button>
            </div>
            <div style="font-family:monospace;font-size:24px;font-weight:800;letter-spacing:1.5px;margin-bottom:4px;">
                <?= e($bankNoRek) ?>
            </div>
            <div style="font-size:13px;opacity:0.92;">
                a.n. <strong><?= e($bankAtasNama) ?></strong>
            </div>
        </div>

        <!-- Kode QR Pembayaran -->
        <div class="qr-box">
            <strong style="display:block;color:#1A362D;font-size:14.5px;">Scan Kode QR Pembayaran</strong>
            <small style="display:block;color:#64748B;font-size:12.5px;margin-bottom:6px;">
                Berisi detail rekening Bank BRI <?= e($bankNoRek) ?> Kost Putri Indah Sebayan
            </small>
            <?php if (file_exists(__DIR__ . '/../assets/img/qris.jpeg')): ?>
                <img src="../assets/img/qris.jpeg" alt="QRIS Kost Indah" style="max-width:200px;border-radius:14px;margin:6px auto;display:block;border:1px solid #E2E8F0;">
            <?php else: ?>
                <div class="qr-inner">
                    <div id="paymentQrCode"></div>
                </div>
            <?php endif; ?>
        </div>

        <?php if ($selectedId > 0): ?>
            <!-- Rincian Tagihan / Booking Terpilih -->
            <div class="bill-summary">
                <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:8px;">
                    <div>
                        <strong style="font-size:16px;color:#0F172A;"><?= e($judulItem) ?></strong>
                        <div style="font-size:12.5px;color:#64748B;margin-top:3px;"><?= e($subJudulItem) ?></div>
                    </div>
                    <div style="text-align:right;">
                        <small style="display:block;color:#64748B;font-size:11.5px;">Total Tagihan</small>
                        <strong style="font-size:20px;font-family:Manrope;color:#1A362D;">
                            <?= $nominalBayar > 0 ? formatRupiah($nominalBayar) : 'Sesuai Paket' ?>
                        </strong>
                    </div>
                </div>

                <?php if ($buktiExisting !== ''): ?>
                    <div style="margin-top:12px;padding-top:10px;border-top:1px solid #E2E8F0;font-size:12.5px;color:#166534;font-weight:700;">
                        <i class="fa-solid fa-circle-check"></i> Bukti transfer sudah diunggah:
                        <a href="../<?= e($buktiExisting) ?>" target="_blank" rel="noopener noreferrer" style="color:#1D4ED8;text-decoration:underline;">Lihat Bukti</a>
                    </div>
                <?php endif; ?>
            </div>

            <!-- Form Upload Bukti Pembayaran -->
            <form method="POST" enctype="multipart/form-data">
                <input type="hidden" name="jenis_target" value="<?= e($selectedType) ?>">
                <input type="hidden" name="id_target" value="<?= $selectedId ?>">

                <label class="form-label">Metode Pembayaran yang Digunakan</label>
                <div class="pay-methods">
                    <label class="method-pill">
                        <input type="radio" name="metode_pembayaran" value="Transfer Bank BRI" checked>
                        <i class="fa-solid fa-building-columns" style="color:#00529C;"></i> Transfer BRI
                    </label>
                    <label class="method-pill">
                        <input type="radio" name="metode_pembayaran" value="QRIS">
                        <i class="fa-solid fa-qrcode" style="color:#7C3AED;"></i> Kode QR
                    </label>
                    <label class="method-pill">
                        <input type="radio" name="metode_pembayaran" value="Uang Tunai">
                        <i class="fa-solid fa-money-bill-wave" style="color:#16A34A;"></i> Uang Tunai
                    </label>
                </div>

                <label class="form-label">Upload Bukti Transfer / Struk Pembayaran (JPG / PNG / WEBP)</label>
                <input type="file" name="bukti_bayar" accept="image/*" class="form-input" style="background:#fff;">

                <div style="display:flex;gap:12px;flex-wrap:wrap;">
                    <button type="submit" name="kirim_pembayaran" class="btn-primary" style="flex:1;justify-content:center;padding:14px;">
                        <i class="fa-solid fa-upload"></i> Kirim Bukti Pembayaran
                    </button>

                    <a href="https://wa.me/<?= $waOwner ?>?text=<?= rawurlencode("Halo Pemilik Kost Indah Sebayan, saya {$namaUser} mengonfirmasi pembayaran {$judulItem} sebesar " . formatRupiah($nominalBayar) . " ke Bank BRI {$bankNoRek}.") ?>" target="_blank" rel="noopener noreferrer" class="btn-outline" style="justify-content:center;padding:14px 18px;">
                        <i class="fa-brands fa-whatsapp" style="color:#16A34A;"></i> Konfirmasi WA
                    </a>
                </div>
            </form>
        <?php else: ?>
            <div style="background:#DCFCE7;color:#166534;padding:18px;border-radius:16px;text-align:center;font-weight:600;font-size:14px;">
                <i class="fa-solid fa-circle-check"></i> Saat ini tidak ada tagihan atau booking yang menunggu pembayaran.
            </div>
        <?php endif; ?>
    </div>
</div>

<script>
const qrEl = document.getElementById('paymentQrCode');
if (qrEl) {
    new QRCode(qrEl, {
        text: "TRANSFER BANK BRI | NO REK: <?= e($bankNoRek) ?> | KOST PUTRI INDAH SEBAYAN<?= $nominalBayar > 0 ? ' | NOMINAL: Rp' . number_format($nominalBayar, 0, '', '') : '' ?>",
        width: 170,
        height: 170,
        colorDark: "#1A362D",
        colorLight: "#FFFFFF",
        correctLevel: QRCode.CorrectLevel.M
    });
}

function salinNoRek(nomor, btn) {
    navigator.clipboard.writeText(nomor).then(() => {
        const asli = btn.innerHTML;
        btn.innerHTML = '<i class="fa-solid fa-check"></i> Tersalin!';
        setTimeout(() => { btn.innerHTML = asli; }, 2000);
    });
}
</script>
</body>
</html>