<?php
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/functions.php';
cekBookingKedaluwarsa($pdo);
sinkronBookingDikonfirmasi($pdo);
requireAdmin('../login.php');

// Jalankan sinkronisasi otomatis tagihan H-3 (Bulanan, Semester, Tahunan)
$jumlahTagihanOtomatis = sinkronisasiTagihanOtomatis($pdo);

$flash = null;
if ($jumlahTagihanOtomatis > 0) {
    $flash = [
        'type' => 'warning',
        'msg'  => "{$jumlahTagihanOtomatis} tagihan perpanjangan otomatis diterbitkan karena masa sewa penghuni sudah memasuki H-3 jatuh tempo."
    ];
}

// Ambil master tarif
$tarifRows     = $pdo->query("SELECT kode, nilai FROM tarif")->fetchAll(PDO::FETCH_KEY_PAIR);
$tarifHarian   = (float) ($tarifRows['SEWA_HARIAN'] ?? 50000);
$tarifMingguan = (float) ($tarifRows['SEWA_MINGGUAN'] ?? 200000);
$tarifBulanan  = (float) ($tarifRows['SEWA_BULANAN'] ?? 400000);
$tarifTahunan  = (float) ($tarifRows['SEWA_TAHUNAN'] ?? 4800000);
$tarifWifi     = (float) ($tarifRows['WIFI_BULANAN'] ?? 20000);

// Deteksi kolom nama & hp pada tabel `penyewa`
$pColsMeta = $pdo->query("SHOW COLUMNS FROM penyewa")->fetchAll(PDO::FETCH_ASSOC);
$pCols     = array_column($pColsMeta, 'Field');
$colNamaP  = in_array('nama_lengkap', $pCols, true) ? 'nama_lengkap' : (in_array('nama', $pCols, true) ? 'nama' : 'nama');
$colHpP    = in_array('no_hp', $pCols, true) ? 'no_hp' : (in_array('no_wa', $pCols, true) ? 'no_wa' : 'no_hp');

// Proses Form POST
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';

    // A. Aktivasi Kontrak Sewa Baru (Penyewa sudah bayar awal & menempati kamar)
    if ($action === 'aktivasi_kontrak') {
        $namaPenghuni = trim((string) ($_POST['nama_penghuni'] ?? ''));
        $noHp         = trim((string) ($_POST['no_hp'] ?? ''));
        $noHpOrtu     = trim((string) ($_POST['no_hp_ortu'] ?? '-'));
        $noKtp        = trim((string) ($_POST['no_ktp'] ?? '-'));
        $idKamar      = (int) ($_POST['id_kamar'] ?? 0);
        $jenisPeriode = trim((string) ($_POST['jenis_periode'] ?? 'bulanan'));
        $jumlahOrang  = max(1, (int) ($_POST['jumlah_orang'] ?? 1));
        $tglMulai     = trim((string) ($_POST['tgl_mulai'] ?? date('Y-m-d')));
        $metodeBayar  = trim((string) ($_POST['metode_bayar'] ?? 'Tunai'));

        if ($namaPenghuni === '' || $idKamar <= 0) {
            $flash = ['type' => 'error', 'msg' => 'Nama penghuni dan unit kamar wajib dipilih.'];
        } else {
            try {
                // 1. Cari atau buat data di tabel `penyewa`
                $stmtCekP = $pdo->prepare("SELECT id_penyewa FROM penyewa WHERE LOWER({$colNamaP}) = LOWER(?) LIMIT 1");
                $stmtCekP->execute([$namaPenghuni]);
                $idPenyewa = (int) ($stmtCekP->fetchColumn() ?: 0);

                if ($idPenyewa === 0) {
                    $insP = [];
                    foreach ($pColsMeta as $col) {
                        $f     = $col['Field'];
                        $extra = strtolower((string) ($col['Extra'] ?? ''));
                        if (str_contains($extra, 'auto_increment')) continue;

                        if ($f === $colNamaP) $insP[$f] = $namaPenghuni;
                        elseif ($f === $colHpP) $insP[$f] = $noHp !== '' ? $noHp : '-';
                        elseif (in_array($f, ['no_hp_ortu', 'no_hp_wali'], true)) $insP[$f] = $noHpOrtu !== '' ? $noHpOrtu : '-';
                        elseif (in_array($f, ['no_ktp', 'nik'], true)) $insP[$f] = $noKtp !== '' ? $noKtp : '-';
                        elseif (strtoupper((string) ($col['Null'] ?? 'YES')) === 'NO' && $col['Default'] === null) {
                            $insP[$f] = str_contains(strtolower($col['Type']), 'int') ? 0 : '-';
                        }
                    }
                    $fList = array_keys($insP);
                    $pdo->prepare("INSERT INTO penyewa (" . implode(', ', $fList) . ") VALUES (" . implode(', ', array_fill(0, count($fList), '?')) . ")")
                        ->execute(array_values($insP));
                    $idPenyewa = (int) $pdo->lastInsertId();
                }

                // 2. Hitung tgl_selesai otomatis sesuai paket (Bulanan / Semester / Tahunan / Mingguan / Harian)
                $tglSelesai = hitungTanggalSelesaiPaket($tglMulai, $jenisPeriode);

                // Simpan kontrak aktif ke `kontrak_sewa`
                $stmtKs = $pdo->prepare("
                    INSERT INTO kontrak_sewa (id_penyewa, id_kamar, jenis_periode, tgl_mulai, tgl_selesai, jumlah_orang, status)
                    VALUES (?, ?, ?, ?, ?, ?, 'aktif')
                ");
                $stmtKs->execute([$idPenyewa, $idKamar, $jenisPeriode, $tglMulai, $tglSelesai, $jumlahOrang]);
                $idKontrak = (int) $pdo->lastInsertId();

                // 3. Perbarui okupansi status kamar
                $stmtKm = $pdo->prepare("SELECT no_kamar, kapasitas FROM kamar WHERE id_kamar = ? LIMIT 1");
                $stmtKm->execute([$idKamar]);
                $km = $stmtKm->fetch(PDO::FETCH_ASSOC);
                $noKamar   = $km['no_kamar'] ?? '-';
                $kapasitas = max(1, (int) ($km['kapasitas'] ?? 1));

                $stmtSum = $pdo->prepare("SELECT IFNULL(SUM(jumlah_orang), 0) FROM kontrak_sewa WHERE id_kamar = ? AND status = 'aktif'");
                $stmtSum->execute([$idKamar]);
                $totalTerisi = (int) $stmtSum->fetchColumn();

                $statusKamarBaru = $totalTerisi >= $kapasitas ? 'penuh' : 'terisi_sebagian';
                $pdo->prepare("UPDATE kamar SET status = ? WHERE id_kamar = ?")->execute([$statusKamarBaru, $idKamar]);

                // 4. Hitung tarif pembayaran pertama & terbitkan kuitansi LUNAS
                $nominalAwal = match ($jenisPeriode) {
                    'harian'   => $tarifHarian,
                    'mingguan' => $tarifMingguan,
                    'semester' => $jumlahOrang === 2 ? ($tarifBulanan * 6) / 2 : ($tarifBulanan * 6),
                    'tahunan'  => $jumlahOrang === 2 ? ($tarifTahunan / 2) : $tarifTahunan,
                    default    => $jumlahOrang === 2 ? (($tarifBulanan / 2) + $tarifWifi) : ($tarifBulanan + $tarifWifi),
                };

                $labelPaket = match ($jenisPeriode) {
                    'harian'   => 'Paket Harian (' . date('d M Y', strtotime($tglMulai)) . ')',
                    'mingguan' => 'Paket Mingguan (' . date('d M Y', strtotime($tglMulai)) . ')',
                    'semester' => 'Paket Semester 6 Bln (' . date('M Y', strtotime($tglMulai)) . ' - ' . date('M Y', strtotime($tglSelesai)) . ')',
                    'tahunan'  => 'Paket Tahunan 12 Bln (' . date('Y', strtotime($tglMulai)) . ')',
                    default    => 'Sewa Bulanan (' . date('F Y', strtotime($tglMulai)) . ')',
                };

                $noKuitansi = 'INV-' . date('Ymd') . '-' . mt_rand(100, 999);
                $pdo->prepare("
                    INSERT INTO tagihan_bulanan (id_kontrak, no_kuitansi, nama_penghuni, no_kamar, periode_bulan, jatuh_tempo, nominal, metode_bayar, status_bayar)
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'Lunas')
                ")->execute([$idKontrak, $noKuitansi, $namaPenghuni, $noKamar, $labelPaket, $tglMulai, $nominalAwal, $metodeBayar]);

                $flash = [
                    'type' => 'success',
                    'msg'  => "Penghuni {$namaPenghuni} resmi menempati Kamar {$noKamar} (Paket " . ucfirst($jenisPeriode) . ", Bayar via {$metodeBayar}). Kuitansi LUNAS terbit & tagihan berikutnya otomatis muncul menjelang " . date('d M Y', strtotime($tglSelesai)) . "."
                ];
            } catch (Throwable $e) {
                $flash = ['type' => 'error', 'msg' => 'Gagal mengaktifkan kontrak: ' . $e->getMessage()];
            }
        }
    }

    // B. Buat Tagihan Manual
    elseif ($action === 'buat_tagihan') {
        $idKontrak    = !empty($_POST['id_kontrak']) ? (int) $_POST['id_kontrak'] : null;
        $namaPenghuni = trim((string) ($_POST['nama_penghuni'] ?? ''));
        $noKamar      = trim((string) ($_POST['no_kamar'] ?? ''));
        $periodeBulan = trim((string) ($_POST['periode_bulan'] ?? ''));
        $jatuhTempo   = trim((string) ($_POST['jatuh_tempo'] ?? date('Y-m-d')));
        $nominal      = (float) ($_POST['nominal'] ?? 0);
        $statusBayar  = trim((string) ($_POST['status_bayar'] ?? 'Belum Lunas'));
        $metodeBayar  = trim((string) ($_POST['metode_bayar'] ?? 'Tunai'));

        if ($namaPenghuni === '' || $nominal <= 0) {
            $flash = ['type' => 'error', 'msg' => 'Nama penghuni dan nominal wajib diisi.'];
        } else {
            $noKuitansi = 'INV-' . date('Ymd') . '-' . mt_rand(100, 999);
            $pdo->prepare("
                INSERT INTO tagihan_bulanan (id_kontrak, no_kuitansi, nama_penghuni, no_kamar, periode_bulan, jatuh_tempo, nominal, metode_bayar, status_bayar)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
            ")->execute([$idKontrak, $noKuitansi, $namaPenghuni, $noKamar, $periodeBulan, $jatuhTempo, $nominal, $metodeBayar, $statusBayar]);

            $flash = ['type' => 'success', 'msg' => "Tagihan & nomor kuitansi {$noKuitansi} berhasil disimpan."];
        }
    }

    // C. Lunasi Tagihan & Otomatis Perpanjang Masa Sewa Kontrak ke Periode Berikutnya
    elseif ($action === 'lunasi_tagihan') {
        $idTagihan   = (int) ($_POST['id_tagihan'] ?? 0);
        $metodeBayar = trim((string) ($_POST['metode_bayar'] ?? 'Tunai'));

        if ($idTagihan > 0) {
            $stmtTg = $pdo->prepare("SELECT * FROM tagihan_bulanan WHERE id_tagihan = ? LIMIT 1");
            $stmtTg->execute([$idTagihan]);
            $tg = $stmtTg->fetch(PDO::FETCH_ASSOC);

            if ($tg && ($tg['status_bayar'] ?? '') !== 'Lunas') {
                $pdo->prepare("UPDATE tagihan_bulanan SET status_bayar = 'Lunas', metode_bayar = ? WHERE id_tagihan = ?")
                    ->execute([$metodeBayar, $idTagihan]);

                // Perpanjang tgl_selesai pada kontrak_sewa otomatis sesuai paketnya
                $idKontrak = (int) ($tg['id_kontrak'] ?? 0);
                $infoPerpanjang = '';
                if ($idKontrak > 0) {
                    $stmtKs = $pdo->prepare("SELECT * FROM kontrak_sewa WHERE id_kontrak = ? LIMIT 1");
                    $stmtKs->execute([$idKontrak]);
                    $ks = $stmtKs->fetch(PDO::FETCH_ASSOC);

                    if ($ks && ($ks['status'] ?? '') === 'aktif') {
                        $tglBase = !empty($tg['jatuh_tempo']) ? $tg['jatuh_tempo'] : $ks['tgl_selesai'];
                        $tglSelesaiBaru = hitungTanggalSelesaiPaket($tglBase, $ks['jenis_periode'] ?? 'bulanan');

                        $pdo->prepare("UPDATE kontrak_sewa SET tgl_selesai = ? WHERE id_kontrak = ?")
                            ->execute([$tglSelesaiBaru, $idKontrak]);

                        $infoPerpanjang = " Masa sewa kontrak otomatis diperpanjang hingga " . date('d M Y', strtotime($tglSelesaiBaru)) . ".";
                    }
                }

                $flash = ['type' => 'success', 'msg' => "Pembayaran kuitansi {$tg['no_kuitansi']} ({$metodeBayar}) ditandai LUNAS.{$infoPerpanjang}"];
            }
        }
    }

    // D. Hapus Tagihan
    elseif ($action === 'hapus_tagihan') {
        $idTagihan = (int) ($_POST['id_tagihan'] ?? 0);
        if ($idTagihan > 0) {
            $pdo->prepare("DELETE FROM tagihan_bulanan WHERE id_tagihan = ?")->execute([$idTagihan]);
            $flash = ['type' => 'success', 'msg' => 'Data tagihan berhasil dihapus.'];
        }
    }
}

// Ambil daftar kamar tersedia untuk form Check-In
$kamarTersedia = $pdo->query("
    SELECT id_kamar, no_kamar, kapasitas, status 
    FROM kamar 
    WHERE status IN ('kosong', 'terisi_sebagian', 'dibooking')
    ORDER BY no_kamar ASC
")->fetchAll(PDO::FETCH_ASSOC);

// Ambil daftar kontrak aktif
$kontrakAktifList = $pdo->query("
    SELECT ks.*, k.no_kamar, p.{$colNamaP} AS nama_penghuni, p.{$colHpP} AS no_hp
    FROM kontrak_sewa ks
    LEFT JOIN kamar k ON ks.id_kamar = k.id_kamar
    LEFT JOIN penyewa p ON ks.id_penyewa = p.id_penyewa
    WHERE ks.status = 'aktif'
    ORDER BY ks.tgl_selesai ASC
")->fetchAll(PDO::FETCH_ASSOC);

// Hitung statistik ringkasan
$countBelumLunas = (int) $pdo->query("SELECT COUNT(*) FROM tagihan_bulanan WHERE status_bayar != 'Lunas'")->fetchColumn();
$countLunas      = (int) $pdo->query("SELECT COUNT(*) FROM tagihan_bulanan WHERE status_bayar = 'Lunas'")->fetchColumn();
$totalPemasukan  = (float) $pdo->query("SELECT IFNULL(SUM(nominal), 0) FROM tagihan_bulanan WHERE status_bayar = 'Lunas'")->fetchColumn();

// Filter daftar tagihan
$filter = $_GET['filter'] ?? 'semua';
$whereSql = '';
if ($filter === 'belum') {
    $whereSql = "WHERE tb.status_bayar != 'Lunas'";
} elseif ($filter === 'lunas') {
    $whereSql = "WHERE tb.status_bayar = 'Lunas'";
}

$daftarTagihan = $pdo->query("
    SELECT tb.*, ks.jenis_periode, p.{$colHpP} AS no_hp_penyewa
    FROM tagihan_bulanan tb
    LEFT JOIN kontrak_sewa ks ON tb.id_kontrak = ks.id_kontrak
    LEFT JOIN penyewa p ON ks.id_penyewa = p.id_penyewa
    {$whereSql}
    ORDER BY tb.id_tagihan DESC
")->fetchAll(PDO::FETCH_ASSOC);

$keluhanBaru = 0;
try {
    $keluhanBaru = (int) $pdo->query("SELECT COUNT(*) FROM keluhan WHERE status = 'baru'")->fetchColumn();
} catch (Throwable $e) {
    $keluhanBaru = 0;
}
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Tagihan Bulanan &amp; Kontrak Sewa | Admin Kost Indah</title>
    <link rel="stylesheet" href="../assets/css/style.css">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css">
    <link href="https://fonts.googleapis.com/css2?family=DM+Sans:wght@400;500;600;700&family=Manrope:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <style>
        .admin-wrap { max-width: 1240px; margin: 40px auto 80px; padding: 0 24px; }
        .stats-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(260px, 1fr)); gap: 20px; margin: 26px 0; }
        .stat-card { background: #FFFFFF; border-radius: 24px; padding: 24px; border: 1px solid rgba(0,0,0,0.05); box-shadow: 0 10px 25px rgba(0,0,0,0.03); }
        .panel-box { background: #FFFFFF; border-radius: 26px; padding: 28px; margin-bottom: 26px; border: 1px solid rgba(0,0,0,0.05); box-shadow: 0 12px 30px rgba(0,0,0,0.03); overflow-x: auto; }
        .form-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(180px, 1fr)); gap: 14px; align-items: end; }
        .form-label { display: block; font-size: 12.5px; font-weight: 700; color: #334155; margin-bottom: 6px; }
        .form-input { width: 100%; padding: 11px 13px; border: 1.5px solid #E2E8F0; border-radius: 12px; font-family: inherit; font-size: 13.5px; box-sizing: border-box; }
        .filter-tabs { display: flex; gap: 10px; margin-bottom: 20px; flex-wrap: wrap; }
        .tab-btn { padding: 8px 18px; border-radius: 999px; font-size: 13px; font-weight: 700; text-decoration: none; background: #fff; color: #334155; border: 1px solid #E2E8F0; }
        .tab-btn.active { background: #1A362D; color: #fff; border-color: #1A362D; }
        .badge-pill { display: inline-block; padding: 5px 12px; border-radius: 999px; font-size: 12px; font-weight: 700; }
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
        <a href="bookings.php">Booking</a>
        <a href="invoices.php" style="font-weight:700;color:#1A362D;">Tagihan Bulanan</a>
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
    <span class="section-tag">ADMINISTRASI &amp; KUITANSI DIGITAL</span>
    <h1 style="font-family:Manrope;font-size:38px;font-weight:800;margin:8px 0 6px;">
        Tagihan <span style="color:#8EC5B4;">Bulanan.</span>
    </h1>
    <p style="color:#64748B;margin:0;">
        Catat kontrak penghuni masuk (Bulanan, Semester, Tahunan), pantau jatuh tempo otomatis H-3 &amp; masa tenggang H+3 tanpa denda.
    </p>

    <?php if ($flash): ?>
        <div style="
            padding:14px 18px;border-radius:14px;margin-top:20px;font-weight:600;font-size:14px;
            background:<?= $flash['type'] === 'success' ? '#DCFCE7' : ($flash['type'] === 'warning' ? '#FEF3C7' : '#FEE2E2') ?>;
            color:<?= $flash['type'] === 'success' ? '#166534' : ($flash['type'] === 'warning' ? '#92400E' : '#991B1B') ?>;
        ">
            <?= e($flash['msg']) ?>
        </div>
    <?php endif; ?>

    <!-- RINGKASAN TAGIHAN -->
    <div class="stats-grid">
        <div class="stat-card">
            <span class="section-tag">BELUM LUNAS</span>
            <h2 style="font-family:Manrope;font-size:36px;color:#D97706;margin:10px 0 4px;"><?= $countBelumLunas ?></h2>
            <p style="color:#64748B;font-size:13.5px;margin:0;">Tagihan menunggu pembayaran penghuni.</p>
        </div>
        <div class="stat-card">
            <span class="section-tag">SUDAH LUNAS</span>
            <h2 style="font-family:Manrope;font-size:36px;color:#16A34A;margin:10px 0 4px;"><?= $countLunas ?></h2>
            <p style="color:#64748B;font-size:13.5px;margin:0;">Transaksi kuitansi digital terverifikasi.</p>
        </div>
        <div class="stat-card">
            <span class="section-tag">TOTAL PEMASUKAN LUNAS</span>
            <h2 style="font-family:Manrope;font-size:34px;color:#0F172A;margin:10px 0 4px;"><?= formatRupiah($totalPemasukan) ?></h2>
            <p style="color:#64748B;font-size:13.5px;margin:0;">Akumulasi sewa &amp; WiFi yang sudah lunas.</p>
        </div>
    </div>

    <!-- PANEL 1: CHECK-IN PENGHUNI BARU (AKTIVASI KONTRAK SEWA OTOMATIS) -->
    <div class="panel-box" style="border-left:5px solid #1A362D;">
        <h3 style="font-family:Manrope;margin:0 0 4px;font-size:20px;">
            <i class="fa-solid fa-key" style="color:#1A362D;"></i> Aktivasi Kontrak Penghuni Masuk (Check-In &amp; Bayar Awal)
        </h3>
        <p style="color:#64748B;font-size:13px;margin:0 0 18px;">
            Gunakan form ini saat penyewa sudah membayar paket awal (Bulanan / 1 Semester / 1 Tahun) dan menempati kamar. Sistem akan otomatis menagih kembali saat memasuki H-3 akhir paket.
        </p>

        <form method="POST">
            <input type="hidden" name="action" value="aktivasi_kontrak">
            <div class="form-grid">
                <div>
                    <label class="form-label">Nama Penghuni (Sesuai KTP)</label>
                    <input type="text" name="nama_penghuni" class="form-input" placeholder="Nama lengkap penghuni" required>
                </div>
                <div>
                    <label class="form-label">No. HP / WhatsApp Penghuni</label>
                    <input type="text" name="no_hp" class="form-input" placeholder="0812..." required>
                </div>
                <div>
                    <label class="form-label">Unit Kamar</label>
                    <select name="id_kamar" class="form-input" required>
                        <option value="">-- Pilih Kamar --</option>
                        <?php foreach ($kamarTersedia as $km): ?>
                            <option value="<?= (int) $km['id_kamar'] ?>">
                                Kamar <?= e($km['no_kamar']) ?> (<?= ((int)$km['kapasitas']) === 1 ? '1 Kasur' : '2 Kasur' ?>)
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div>
                    <label class="form-label">Paket Pembayaran Awal</label>
                    <select name="jenis_periode" class="form-input">
                        <option value="bulanan">Bulanan (+1 Bulan)</option>
                        <option value="semester">1 Semester Full (+6 Bulan)</option>
                        <option value="tahunan">1 Tahun Full (+12 Bulan)</option>
                        <option value="mingguan">Mingguan (+7 Hari)</option>
                        <option value="harian">Harian CPNS/PPPK (+1 Hari)</option>
                    </select>
                </div>
                <div>
                    <label class="form-label">Jumlah Penghuni Sekamar</label>
                    <select name="jumlah_orang" class="form-input">
                        <option value="1">1 Orang (Sendiri)</option>
                        <option value="2">2 Orang (Berdua)</option>
                    </select>
                </div>
                <div>
                    <label class="form-label">Tanggal Mulai Menempati</label>
                    <input type="date" name="tgl_mulai" class="form-input" value="<?= date('Y-m-d') ?>" required>
                </div>
                <div>
                    <label class="form-label">Metode Bayar</label>
                    <select name="metode_bayar" class="form-input">
                        <option value="Tunai">Uang Tunai</option>
                        <option value="Transfer Bank BRI">Transfer Bank BRI (385801034132534)</option>
                        <option value="QRIS">QRIS / Kode QR</option>
                    </select>
                </div>
                <div>
                    <button type="submit" class="btn-primary" style="width:100%;justify-content:center;padding:12px;">
                        <i class="fa-solid fa-check-circle"></i> Simpan &amp; Aktifkan
                    </button>
                </div>
            </div>
        </form>
    </div>

    <!-- PANEL 2: DAFTAR KONTRAK AKTIF & JADWAL JATUH TEMPO BERIKUTNYA -->
    <?php if (!empty($kontrakAktifList)): ?>
        <div class="panel-box">
            <h3 style="font-family:Manrope;margin:0 0 14px;font-size:19px;">Jadwal Masa Sewa Penghuni Aktif</h3>
            <table style="width:100%;border-collapse:collapse;min-width:700px;">
                <thead>
                    <tr style="background:#F5F5F0;">
                        <th style="padding:12px;text-align:left;">Penghuni</th>
                        <th style="padding:12px;text-align:left;">Kamar</th>
                        <th style="padding:12px;text-align:left;">Paket Sewa</th>
                        <th style="padding:12px;text-align:left;">Mulai Masuk</th>
                        <th style="padding:12px;text-align:left;">Jatuh Tempo Berikutnya</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($kontrakAktifList as $ka): ?>
                        <?php $sisaHari = (int) floor((strtotime($ka['tgl_selesai']) - strtotime(date('Y-m-d'))) / 86400); ?>
                        <tr>
                            <td style="padding:12px;border-bottom:1px solid #eee;"><strong><?= e($ka['nama_penghuni']) ?></strong></td>
                            <td style="padding:12px;border-bottom:1px solid #eee;">Kamar <?= e($ka['no_kamar']) ?></td>
                            <td style="padding:12px;border-bottom:1px solid #eee;"><?= e(ucfirst($ka['jenis_periode'])) ?></td>
                            <td style="padding:12px;border-bottom:1px solid #eee;"><?= date('d M Y', strtotime($ka['tgl_mulai'])) ?></td>
                            <td style="padding:12px;border-bottom:1px solid #eee;">
                                <strong><?= date('d M Y', strtotime($ka['tgl_selesai'])) ?></strong>
                                <?php if ($sisaHari <= 3): ?>
                                    <span style="background:#FEF3C7;color:#92400E;padding:3px 9px;border-radius:999px;font-size:11.5px;font-weight:700;margin-left:6px;">
                                        <?= $sisaHari < 0 ? 'Lewat ' . abs($sisaHari) . ' hari' : ($sisaHari === 0 ? 'Hari Ini' : "H-{$sisaHari}") ?>
                                    </span>
                                <?php else: ?>
                                    <span style="color:#16A34A;font-size:12px;margin-left:6px;">(Sisa <?= $sisaHari ?> hari)</span>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>

    <!-- FILTER TAB & TABEL TAGIHAN / KUITANSI -->
    <div class="filter-tabs">
        <a href="invoices.php?filter=semua" class="tab-btn <?= $filter === 'semua' ? 'active' : '' ?>">Semua Tagihan</a>
        <a href="invoices.php?filter=belum" class="tab-btn <?= $filter === 'belum' ? 'active' : '' ?>">Belum Lunas / Jatuh Tempo</a>
        <a href="invoices.php?filter=lunas" class="tab-btn <?= $filter === 'lunas' ? 'active' : '' ?>">Sudah Lunas</a>
    </div>

    <div class="panel-box">
        <table style="width:100%;border-collapse:collapse;min-width:920px;">
            <thead>
                <tr style="background:#F5F5F0;">
                    <th style="padding:13px;text-align:left;">No. Kuitansi</th>
                    <th style="padding:13px;text-align:left;">Penghuni &amp; Kamar</th>
                    <th style="padding:13px;text-align:left;">Periode Tagihan</th>
                    <th style="padding:13px;text-align:left;">Jatuh Tempo</th>
                    <th style="padding:13px;text-align:left;">Nominal</th>
                    <th style="padding:13px;text-align:left;">Status</th>
                    <th style="padding:13px;text-align:left;">Aksi</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($daftarTagihan)): ?>
                    <tr>
                        <td colspan="7" style="padding:26px;text-align:center;color:#64748B;">
                            Belum ada data tagihan atau kuitansi pada kategori ini.
                        </td>
                    </tr>
                <?php else: ?>
                    <?php foreach ($daftarTagihan as $tg): ?>
                        <?php
                            [$labelSt, $bgSt, $colorSt] = badgeStatusTagihan($tg['status_bayar'] ?? 'Belum Lunas');
                            $isLunas = ($tg['status_bayar'] ?? '') === 'Lunas';

                            $hpWa = preg_replace('/[^0-9]/', '', (string) ($tg['no_hp_penyewa'] ?? ''));
                            if (str_starts_with($hpWa, '0')) {
                                $hpWa = '62' . substr($hpWa, 1);
                            }
                            $pesanWaTagihan = rawurlencode(
                                "Halo {$tg['nama_penghuni']}, pengingat pembayaran sewa Kost Putri Indah Sebayan (Kamar {$tg['no_kamar']}) periode {$tg['periode_bulan']} sebesar " .
                                formatRupiah($tg['nominal']) . " jatuh tempo pada " . date('d M Y', strtotime($tg['jatuh_tempo'])) .
                                ". Pembayaran dapat dilakukan tunai atau transfer ke Bank BRI: 385801034132534. Terima kasih."
                            );
                        ?>
                        <tr>
                            <td style="padding:13px;border-bottom:1px solid #eee;font-family:monospace;font-weight:700;">
                                <?= e($tg['no_kuitansi']) ?>
                            </td>
                            <td style="padding:13px;border-bottom:1px solid #eee;">
                                <strong><?= e($tg['nama_penghuni']) ?></strong><br>
                                <small style="color:#64748B;">Kamar <?= e($tg['no_kamar'] ?? '-') ?></small>
                            </td>
                            <td style="padding:13px;border-bottom:1px solid #eee;">
                                <?= e($tg['periode_bulan']) ?>
                            </td>
                            <td style="padding:13px;border-bottom:1px solid #eee;">
                                <?= !empty($tg['jatuh_tempo']) ? date('d M Y', strtotime($tg['jatuh_tempo'])) : '-' ?>
                            </td>
                            <td style="padding:13px;border-bottom:1px solid #eee;">
                                <strong><?= formatRupiah((float) ($tg['nominal'] ?? 0)) ?></strong>
                            </td>
                            <td style="padding:13px;border-bottom:1px solid #eee;">
                                <span class="badge-pill" style="background:<?= $bgSt ?>;color:<?= $colorSt ?>;">
                                    <?= e($labelSt) ?>
                                </span>
                            </td>
                            <td style="padding:13px;border-bottom:1px solid #eee;">
                                <div style="display:flex;gap:8px;align-items:center;flex-wrap:wrap;">
                                    <?php if (!$isLunas): ?>
                                        <form method="POST" style="display:flex;gap:6px;margin:0;">
                                            <input type="hidden" name="action" value="lunasi_tagihan">
                                            <input type="hidden" name="id_tagihan" value="<?= (int) $tg['id_tagihan'] ?>">
                                            <select name="metode_bayar" style="padding:6px 8px;border:1px solid #CBD5E1;border-radius:8px;font-size:12px;">
                                                <option value="Tunai">Tunai</option>
                                                <option value="Transfer Bank BRI">Transfer BRI</option>
                                                <option value="QRIS">QRIS</option>
                                            </select>
                                            <button type="submit" style="background:#16A34A;color:#fff;border:none;padding:6px 12px;border-radius:8px;font-size:12px;font-weight:700;cursor:pointer;">
                                                Lunasi
                                            </button>
                                        </form>

                                        <?php if ($hpWa !== ''): ?>
                                            <a href="https://wa.me/<?= $hpWa ?>?text=<?= $pesanWaTagihan ?>" target="_blank" rel="noopener noreferrer" style="background:#DCFCE7;color:#166534;padding:6px 10px;border-radius:8px;font-size:12px;font-weight:700;text-decoration:none;">
                                                <i class="fa-brands fa-whatsapp"></i> Tagih WA
                                            </a>
                                        <?php endif; ?>
                                    <?php else: ?>
                                        <span style="font-size:12px;color:#166534;font-weight:600;">
                                            <i class="fa-solid fa-check"></i> Lunas (<?= e($tg['metode_bayar'] ?? 'Tunai') ?>)
                                        </span>
                                    <?php endif; ?>
                                </div>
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