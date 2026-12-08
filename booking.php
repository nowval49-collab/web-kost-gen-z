<?php
require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/config/functions.php';

cekBookingKedaluwarsa($pdo);
if (function_exists('sinkronBookingDikonfirmasi')) {
    sinkronBookingDikonfirmasi($pdo);
}

if (isAdmin()) {
    header('Location: admin/bookings.php');
    exit;
}

$user        = $_SESSION['user'] ?? [];
$idUser      = (int) ($user['id_user'] ?? $user['id'] ?? 0);
$namaDefault = trim((string) ($user['nama_lengkap'] ?? $user['nama'] ?? ''));
$noHpDefault = trim((string) ($user['no_hp'] ?? $user['no_wa'] ?? $user['telepon'] ?? ''));

$bankNama     = 'Bank BRI';
$bankNoRek    = '385801034132534';
$bankAtasNama = 'Pengelola Kost Putri Indah';
$waOwner      = '6281254690655';

// Ambil master tarif langsung dari tabel `tarif` di database (tanpa hardcode di codingan)
$tarifRows        = $pdo->query("SELECT kode, nilai FROM tarif")->fetchAll(PDO::FETCH_KEY_PAIR);
$tarifHarian      = (float) ($tarifRows['SEWA_HARIAN_2_KASUR'] ?? $tarifRows['SEWA_HARIAN'] ?? 0);
$tarifMingguan    = (float) ($tarifRows['SEWA_MINGGUAN'] ?? 0);
$tarifBulanan     = (float) ($tarifRows['SEWA_BULANAN'] ?? 0);
$tarifTahunan     = (float) ($tarifRows['SEWA_TAHUNAN'] ?? 0);
$tarifWifi        = (float) ($tarifRows['WIFI_BULANAN'] ?? 0);

// Deteksi kolom tabel booking
$bColsMeta = $pdo->query("SHOW COLUMNS FROM booking")->fetchAll(PDO::FETCH_ASSOC);
$bCols     = array_column($bColsMeta, 'Field');
$stBooking = in_array('status_booking', $bCols, true) ? 'status_booking' : (in_array('status', $bCols, true) ? 'status' : 'status_booking');

foreach ($bColsMeta as $colMeta) {
    if ($colMeta['Field'] === $stBooking && stripos((string) $colMeta['Type'], 'enum') !== false) {
        if (stripos((string) $colMeta['Type'], 'sudah_bayar') === false) {
            try {
                $pdo->exec("ALTER TABLE booking MODIFY {$stBooking} VARCHAR(30) NOT NULL DEFAULT 'menunggu'");
            } catch (Throwable $e) {
            }
        }
        break;
    }
}

// Pastikan komposisi database 9 unit (kapasitas=1) & 8 unit (kapasitas=2)
$cekRows = $pdo->query("SELECT id_kamar, kapasitas FROM kamar ORDER BY id_kamar ASC")->fetchAll(PDO::FETCH_ASSOC);
if (count($cekRows) === 17) {
    $c1 = count(array_filter($cekRows, fn($r) => (int) $r['kapasitas'] === 1));
    $c2 = count(array_filter($cekRows, fn($r) => (int) $r['kapasitas'] === 2));
    if ($c1 !== 9 || $c2 !== 8) {
        foreach ($cekRows as $i => $r) {
            $kapBaru = $i < 9 ? 1 : 2;
            $pdo->prepare("UPDATE kamar SET kapasitas = ? WHERE id_kamar = ?")->execute([$kapBaru, (int) $r['id_kamar']]);
        }
    }
}

// Ambil status real-time seluruh unit kamar
$sqlKamar = "
    SELECT 
        k.id_kamar,
        k.kapasitas,
        k.status,
        IFNULL((
            SELECT SUM(ks.jumlah_orang)
            FROM kontrak_sewa ks
            WHERE ks.id_kamar = k.id_kamar AND ks.status = 'aktif'
        ), 0) AS penghuni_aktif,
        IFNULL((
            SELECT COUNT(*)
            FROM booking b
            WHERE b.id_kamar = k.id_kamar
              AND LOWER(b.{$stBooking}) IN ('menunggu', 'pending', 'sudah_bayar', 'dikonfirmasi', 'disetujui', 'approved')
        ), 0) AS booking_aktif
    FROM kamar k
    ORDER BY k.id_kamar ASC
";
$semuaKamar = $pdo->query($sqlKamar)->fetchAll(PDO::FETCH_ASSOC);

$total1Kasur    = 0;
$total2Kasur    = 0;
$tersedia1Kasur = [];
$tersedia2Kasur = [];
$kamarById      = [];

foreach ($semuaKamar as $km) {
    $idKm     = (int) $km['id_kamar'];
    $satuBed  = (int) ($km['kapasitas'] ?? 2) === 1;
    $kap      = $satuBed ? 1 : 2;
    $terisi   = (int) ($km['penghuni_aktif'] ?? 0);
    $bkAktif  = (int) ($km['booking_aktif'] ?? 0);
    $sisaSlot = max(0, $kap - $terisi);
    $isReady  = in_array($km['status'], ['kosong', 'terisi_sebagian'], true) && $sisaSlot > 0 && $bkAktif === 0;

    $km['is_ready']  = $isReady;
    $km['sisa_slot'] = $sisaSlot;
    $kamarById[$idKm] = $km;

    if ($satuBed) {
        $total1Kasur++;
        if ($isReady) {
            $tersedia1Kasur[] = $km;
        }
    } else {
        $total2Kasur++;
        if ($isReady) {
            $tersedia2Kasur[] = $km;
        }
    }
}

$jmlTersedia1 = count($tersedia1Kasur);
$jmlTersedia2 = count($tersedia2Kasur);

// Cek parameter URL (?tipe=... & ?room_id=...)
$roomIdReq           = (int) ($_POST['room_id'] ?? $_GET['room_id'] ?? $_GET['id'] ?? 0);
$tipeDipilih         = $_POST['tipe_kasur'] ?? ($_GET['tipe'] ?? '');
$peringatanUnitPenuh = null;

if ($roomIdReq > 0 && isset($kamarById[$roomIdReq])) {
    $unitReq = $kamarById[$roomIdReq];
    if ($tipeDipilih === '') {
        $tipeDipilih = ((int) $unitReq['kapasitas'] === 1) ? '1_kasur' : '2_kasur';
    }
    if (!$unitReq['is_ready']) {
        $peringatanUnitPenuh = 'Kost pada unit tersebut sudah terisi / dibooking. Sistem mengalihkan ke sisa unit lain yang tersedia; jika seluruh unit terisi, pengajuan booking tidak dapat dikirim.';
        $roomIdReq = 0;
    }
}

if (!in_array($tipeDipilih, ['1_kasur', '2_kasur'], true)) {
    $tipeDipilih = $jmlTersedia1 > 0 ? '1_kasur' : '2_kasur';
}

// Default penghuni & harga awal menyesuaikan data dari tabel `tarif`
$defaultJumlahOrang = isset($_POST['jumlah_orang'])
    ? (int) $_POST['jumlah_orang']
    : ($tipeDipilih === '2_kasur' ? 2 : 1);

$defaultPeriode = trim((string) ($_POST['jenis_periode'] ?? 'bulanan'));
$defaultHari    = max(1, (int) ($_POST['jumlah_hari'] ?? 3));

$isBerduaAwal = ($tipeDipilih === '2_kasur' && $defaultJumlahOrang === 2);

if ($defaultPeriode === 'harian') {
    $hargaAwalTampil   = $tarifHarian * $defaultHari;
    $rincianAwalTampil = "Sewa Harian Kamar 2 Kasur: {$defaultHari} hari × " . formatRupiah($tarifHarian) . ' (dari tabel tarif)';
} else {
    $hargaAwalTampil = $isBerduaAwal
        ? (($tarifBulanan / 2) + $tarifWifi)
        : ($tarifBulanan + $tarifWifi);

    $rincianAwalTampil = $isBerduaAwal
        ? 'Berdua sekamar: Sewa ' . formatRupiah($tarifBulanan / 2) . ' + WiFi ' . formatRupiah($tarifWifi) . ' / orang'
        : '1 Orang (Sendiri): Sewa ' . formatRupiah($tarifBulanan) . ' + WiFi ' . formatRupiah($tarifWifi);
}

$labelInfoTipe = $tipeDipilih === '2_kasur'
    ? "Tipe Kamar 2 Kasur • Tersisa {$jmlTersedia2} dari {$total2Kasur} Unit"
    : "Tipe Kamar 1 Kasur • Tersisa {$jmlTersedia1} dari {$total1Kasur} Unit";

$nama1Value = trim((string) ($_POST['nama_pemesan'] ?? $namaDefault));
$nama2Value = trim((string) ($_POST['nama_pemesan_2'] ?? ''));

$flash         = null;
$bookingSukses = false;
$ringkasanBook = [];

// Proses Submit Form Booking
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['submit_booking'])) {
    $tipeKasur    = ($_POST['tipe_kasur'] ?? '1_kasur') === '2_kasur' ? '2_kasur' : '1_kasur';
    $namaPemesan1 = trim((string) ($_POST['nama_pemesan'] ?? ''));
    $namaPemesan2 = trim((string) ($_POST['nama_pemesan_2'] ?? ''));
    $noWa         = trim((string) ($_POST['no_wa'] ?? ''));
    $tglMasuk     = trim((string) ($_POST['tanggal_masuk'] ?? ''));
    $periodeSewa  = trim((string) ($_POST['jenis_periode'] ?? 'bulanan'));
    $jumlahHari   = max(1, min(30, (int) ($_POST['jumlah_hari'] ?? 3)));
    $jumlahOrang  = $tipeKasur === '1_kasur' ? 1 : max(1, min(2, (int) ($_POST['jumlah_orang'] ?? 2)));
    $metodeRaw    = trim((string) ($_POST['metode_pembayaran'] ?? 'Uang Tunai'));
    $metodeBayar  = $metodeRaw === 'Transfer Bank BRI' ? 'Transfer Bank BRI' : 'Uang Tunai';
    $statusTunai  = trim((string) ($_POST['status_tunai'] ?? 'sudah'));

    // Paket harian dikhususkan untuk Tipe Kamar 2 Kasur sesuai tarif database
    if ($periodeSewa === 'harian') {
        $tipeKasur = '2_kasur';
    }

    $isBerduaPost = ($tipeKasur === '2_kasur' && $jumlahOrang === 2);

    $poolKamar = $tipeKasur === '1_kasur' ? $tersedia1Kasur : $tersedia2Kasur;
    $labelTipe = $tipeKasur === '1_kasur'
        ? 'Tipe Kamar 1 Kasur'
        : 'Tipe Kamar 2 Kasur';

    if ($namaPemesan1 === '' || $noWa === '' || $tglMasuk === '') {
        $flash = ['type' => 'error', 'msg' => 'Nama lengkap penghuni, nomor WhatsApp, dan rencana tanggal masuk wajib diisi.'];
    } elseif ($isBerduaPost && $namaPemesan2 === '') {
        $flash = ['type' => 'error', 'msg' => 'Untuk tipe kamar 2 kasur (berdua), wajib mengisi Nama Penghuni 1 dan Nama Penghuni 2.'];
    } elseif (empty($poolKamar)) {
        $flash = ['type' => 'error', 'msg' => "Kost sudah terisi penuh! Tidak ada unit kosong untuk {$labelTipe}, pengajuan booking tidak dapat dikirim."];
    } else {
        $kamarTerpilih = null;
        if ($roomIdReq > 0) {
            foreach ($poolKamar as $cand) {
                if ((int) $cand['id_kamar'] === $roomIdReq && (int) $cand['sisa_slot'] >= $jumlahOrang) {
                    $kamarTerpilih = $cand;
                    break;
                }
            }
        }
        if ($kamarTerpilih === null) {
            foreach ($poolKamar as $cand) {
                if ((int) $cand['sisa_slot'] >= $jumlahOrang) {
                    $kamarTerpilih = $cand;
                    break;
                }
            }
        }

        if ($kamarTerpilih === null) {
            $flash = ['type' => 'error', 'msg' => 'Slot kamar untuk tipe yang dipilih sudah terisi penuh. Pengajuan booking tidak dapat dikirim.'];
        } else {
            $namaTersimpan = $isBerduaPost
                ? "{$namaPemesan1} & {$namaPemesan2}"
                : $namaPemesan1;

            // Hitung nominal dari nilai tabel `tarif`
            $totalBayar = 0.0;
            if ($periodeSewa === 'harian') {
                $totalBayar = $tarifHarian * $jumlahHari;
            } elseif ($periodeSewa === 'mingguan') {
                $totalBayar = $jumlahOrang === 2 ? ($tarifMingguan / 2) : $tarifMingguan;
            } elseif ($periodeSewa === 'semester') {
                $sewa6      = $tarifBulanan * 6;
                $totalBayar = $jumlahOrang === 2 ? ($sewa6 / 2) : $sewa6;
            } elseif ($periodeSewa === 'tahunan') {
                $totalBayar = $jumlahOrang === 2 ? ($tarifTahunan / 2) : $tarifTahunan;
            } else {
                $sewaPerOrg = $jumlahOrang === 2 ? ($tarifBulanan / 2) : $tarifBulanan;
                $totalBayar = $sewaPerOrg + $tarifWifi;
            }

            // Upload bukti bayar jika ada
            $buktiPath = null;
            if (!empty($_FILES['bukti_bayar']['name'])) {
                $ext = strtolower(pathinfo($_FILES['bukti_bayar']['name'], PATHINFO_EXTENSION));
                if (!in_array($ext, ['jpg', 'jpeg', 'png', 'webp'], true)) {
                    $flash = ['type' => 'error', 'msg' => 'Format file bukti bayar harus JPG, PNG, atau WEBP.'];
                } else {
                    $uploadDir = __DIR__ . '/uploads/bukti_booking';
                    if (!is_dir($uploadDir)) {
                        mkdir($uploadDir, 0777, true);
                    }
                    $fileName = 'bk_' . time() . '_' . mt_rand(100, 999) . '.' . $ext;
                    if (move_uploaded_file($_FILES['bukti_bayar']['tmp_name'], $uploadDir . '/' . $fileName)) {
                        $buktiPath = 'uploads/bukti_booking/' . $fileName;
                    }
                }
            }

            if ($flash === null && $metodeBayar === 'Transfer Bank BRI' && $buktiPath === null) {
                $flash = ['type' => 'error', 'msg' => 'Silakan upload bukti transfer Bank BRI terlebih dahulu agar status pembayaran otomatis menjadi Sudah Bayar.'];
            }

            if ($flash === null) {
                $otomatisSudahBayar = false;
                if ($metodeBayar === 'Transfer Bank BRI' && $buktiPath !== null) {
                    $otomatisSudahBayar = true;
                } elseif ($metodeBayar === 'Uang Tunai' && ($statusTunai === 'sudah' || $buktiPath !== null)) {
                    $otomatisSudahBayar = true;
                }

                $statusSimpan = $otomatisSudahBayar ? 'sudah_bayar' : 'menunggu';

                try {
                    // 1. START TRANSACTION
                    $pdo->beginTransaction();

                    // 2. SAVEPOINT sebelum validasi kapasitas & simpan data
                    $pdo->exec("SAVEPOINT sp_sebelum_simpan_booking");

                    $idKamar = (int) $kamarTerpilih['id_kamar'];

                    // 3. Kunci baris kamar (FOR UPDATE) & cek sisa slot via Stored Function
                    $stmtLock = $pdo->prepare("SELECT kapasitas, status FROM kamar WHERE id_kamar = ? FOR UPDATE");
                    $stmtLock->execute([$idKamar]);
                    $rowKamarLock = $stmtLock->fetch(PDO::FETCH_ASSOC);

                    $stmtCekSlot = $pdo->prepare("SELECT fn_cek_sisa_slot_kamar(?) AS sisa_slot");
                    $stmtCekSlot->execute([$idKamar]);
                    $sisaSlotDb = (int) $stmtCekSlot->fetchColumn();

                    if (!$rowKamarLock || $sisaSlotDb < $jumlahOrang) {
                        $pdo->exec("ROLLBACK TO SAVEPOINT sp_sebelum_simpan_booking");
                        $pdo->rollBack();
                        throw new RuntimeException('Slot kamar sudah terisi penuh oleh pemesan lain. Transaksi dibatalkan (Rollback to Savepoint).');
                    }

                    // 4. Panggil Stored Function fn_hitung_total_sewa() yang membaca langsung dari tabel `tarif`
                    $stmtHitung = $pdo->prepare("SELECT fn_hitung_total_sewa(?, ?) AS total_sewa");
                    $stmtHitung->execute([$periodeSewa, $jumlahOrang]);
                    $totalBayarDb = (float) $stmtHitung->fetchColumn();
                    if ($totalBayarDb > 0) {
                        $totalBayar = $periodeSewa === 'harian'
                            ? ($totalBayarDb * $jumlahHari)
                            : $totalBayarDb;
                    }

                    $nowStr = date('Y-m-d H:i:s');
                    if ($otomatisSudahBayar) {
                        $durasiTambah = $periodeSewa === 'harian' ? "+{$jumlahHari} days" : '+30 days';
                        $batasStr     = date('Y-m-d H:i:s', strtotime($tglMasuk . ' ' . $durasiTambah));
                    } else {
                        $batasStr = date('Y-m-d H:i:s', strtotime('+24 hours'));
                    }

                    $labelPeriodeSimpan = $periodeSewa === 'harian'
                        ? "harian ({$jumlahHari} hari)"
                        : $periodeSewa;

                    $insertData = [];
                    foreach ($bColsMeta as $col) {
                        $f        = $col['Field'];
                        $extra    = strtolower((string) ($col['Extra'] ?? ''));
                        $nullable = strtoupper((string) ($col['Null'] ?? 'YES')) === 'YES';

                        if (str_contains($extra, 'auto_increment')) continue;

                        if ($f === 'id_user') {
                            $insertData[$f] = $idUser > 0 ? $idUser : null;
                        } elseif ($f === 'id_kamar') {
                            $insertData[$f] = $idKamar;
                        } elseif (in_array($f, ['nama_pemesan', 'nama_lengkap', 'nama'], true)) {
                            $insertData[$f] = $namaTersimpan;
                        } elseif (in_array($f, ['nama_penghuni_2', 'nama_teman', 'penghuni_2'], true)) {
                            $insertData[$f] = $isBerduaPost ? $namaPemesan2 : null;
                        } elseif (in_array($f, ['catatan', 'keterangan'], true)) {
                            $infoNote = $otomatisSudahBayar
                                ? 'Sudah Bayar - Boleh Menempati Kamar'
                                : 'Menunggu Pembayaran Tunai Saat Check-In';
                            $infoHari = $periodeSewa === 'harian' ? " [Sewa Harian {$jumlahHari} Hari]" : '';
                            $insertData[$f] = ($isBerduaPost
                                ? "Penghuni 1: {$namaPemesan1} | Penghuni 2: {$namaPemesan2} ({$infoNote})"
                                : $infoNote) . $infoHari;
                        } elseif (in_array($f, ['no_wa', 'no_hp', 'telepon'], true)) {
                            $insertData[$f] = $noWa;
                        } elseif (in_array($f, ['tanggal_masuk', 'tgl_masuk'], true)) {
                            $insertData[$f] = $tglMasuk;
                        } elseif (in_array($f, ['jenis_periode', 'paket_sewa', 'durasi'], true)) {
                            $insertData[$f] = $labelPeriodeSimpan;
                        } elseif ($f === 'jumlah_hari') {
                            $insertData[$f] = $periodeSewa === 'harian' ? $jumlahHari : 30;
                        } elseif ($f === 'jumlah_orang') {
                            $insertData[$f] = $jumlahOrang;
                        } elseif ($f === 'metode_pembayaran') {
                            $insertData[$f] = $metodeBayar;
                        } elseif ($f === 'bukti_bayar') {
                            $insertData[$f] = $buktiPath;
                        } elseif ($f === 'total_bayar') {
                            $insertData[$f] = $totalBayar;
                        } elseif (in_array($f, ['waktu_booking', 'tanggal_booking', 'created_at'], true)) {
                            $insertData[$f] = $nowStr;
                        } elseif ($f === 'batas_waktu') {
                            $insertData[$f] = $batasStr;
                        } elseif ($f === $stBooking) {
                            $insertData[$f] = $statusSimpan;
                        } elseif (!$nullable && $col['Default'] === null) {
                            $type           = strtolower((string) ($col['Type'] ?? ''));
                            $insertData[$f] = (str_contains($type, 'int') || str_contains($type, 'decimal')) ? 0 : '-';
                        }
                    }

                    $fields       = array_keys($insertData);
                    $placeholders = implode(', ', array_fill(0, count($fields), '?'));
                    $stmtIns      = $pdo->prepare("INSERT INTO booking (" . implode(', ', $fields) . ") VALUES ({$placeholders})");
                    $stmtIns->execute(array_values($insertData));
                    $idBookingBaru = (int) $pdo->lastInsertId();

                    // Sinkronkan status kamar di database
                    if ($otomatisSudahBayar) {
                        $kapKamar       = (int) ($rowKamarLock['kapasitas'] ?? 2);
                        $totalPenghuni  = (int) ($kamarTerpilih['penghuni_aktif'] ?? 0) + $jumlahOrang;
                        $statusKamarSet = ($totalPenghuni >= $kapKamar) ? 'terisi' : 'terisi_sebagian';
                        $pdo->prepare("UPDATE kamar SET status = ? WHERE id_kamar = ?")->execute([$statusKamarSet, $idKamar]);
                    } else {
                        $pdo->prepare("UPDATE kamar SET status = 'dibooking' WHERE id_kamar = ?")->execute([$idKamar]);
                    }

                    // 5. COMMIT transaksi utama
                    $pdo->commit();

                    // 6. Jika sudah bayar di muka, aktifkan kontrak & catat kuitansi lunas
                    if ($otomatisSudahBayar) {
                        if (function_exists('sinkronBookingDikonfirmasi')) {
                            sinkronBookingDikonfirmasi($pdo, $idBookingBaru);
                        }

                        $stmtKontrak = $pdo->prepare("SELECT id_kontrak FROM kontrak_sewa WHERE id_kamar = ? AND status = 'aktif' ORDER BY id_kontrak DESC LIMIT 1");
                        $stmtKontrak->execute([$idKamar]);
                        $idKontrakAktif = (int) $stmtKontrak->fetchColumn();

                        if ($idKontrakAktif > 0) {
                            // Jika paket harian, sesuaikan tgl_selesai & paket_sewa kontrak menjadi +jumlahHari
                            if ($periodeSewa === 'harian') {
                                $tglSelesaiHarian = date('Y-m-d', strtotime($tglMasuk . " +{$jumlahHari} days"));
                                $pdo->prepare("UPDATE kontrak_sewa SET paket_sewa = 'harian', tgl_selesai = ? WHERE id_kontrak = ?")
                                    ->execute([$tglSelesaiHarian, $idKontrakAktif]);
                            }

                            $tbColsMeta  = $pdo->query("SHOW COLUMNS FROM tagihan_bulanan")->fetchAll(PDO::FETCH_ASSOC);
                            $bulanIndo   = [
                                '01' => 'Januari', '02' => 'Februari', '03' => 'Maret', '04' => 'April',
                                '05' => 'Mei', '06' => 'Juni', '07' => 'Juli', '08' => 'Agustus',
                                '09' => 'September', '10' => 'Oktober', '11' => 'November', '12' => 'Desember'
                            ];
                            $blnNum      = date('m', strtotime($tglMasuk));
                            $thnNum      = date('Y', strtotime($tglMasuk));
                            $periodeAwal = $periodeSewa === 'harian'
                                ? "Sewa Harian ({$jumlahHari} Hari)"
                                : 'Sewa Bulanan (' . ($bulanIndo[$blnNum] ?? $blnNum) . " {$thnNum})";

                            $stmtCekLunas = $pdo->prepare("SELECT COUNT(*) FROM tagihan_bulanan WHERE id_kontrak = ? AND periode_bulan = ? AND LOWER(status_bayar) = 'lunas'");
                            $stmtCekLunas->execute([$idKontrakAktif, $periodeAwal]);

                            if ((int) $stmtCekLunas->fetchColumn() === 0) {
                                $tbInsert = [];
                                foreach ($tbColsMeta as $tCol) {
                                    $tf     = $tCol['Field'];
                                    $tExtra = strtolower((string) ($tCol['Extra'] ?? ''));
                                    $tNull  = strtoupper((string) ($tCol['Null'] ?? 'YES')) === 'YES';
                                    if (str_contains($tExtra, 'auto_increment')) continue;

                                    if ($tf === 'id_kontrak') {
                                        $tbInsert[$tf] = $idKontrakAktif;
                                    } elseif (in_array($tf, ['no_kuitansi', 'kode_tagihan', 'nomor_tagihan'], true)) {
                                        $tbInsert[$tf] = 'INV-' . date('Ymd', strtotime($tglMasuk)) . '-BK' . str_pad((string) $idBookingBaru, 3, '0', STR_PAD_LEFT);
                                    } elseif (in_array($tf, ['periode_bulan', 'bulan', 'periode'], true)) {
                                        $tbInsert[$tf] = $periodeAwal;
                                    } elseif (in_array($tf, ['jatuh_tempo', 'tanggal_jatuh_tempo'], true)) {
                                        $tbInsert[$tf] = $periodeSewa === 'harian'
                                            ? date('Y-m-d', strtotime($tglMasuk . " +{$jumlahHari} days"))
                                            : $tglMasuk;
                                    } elseif (in_array($tf, ['nominal', 'jumlah_tagihan', 'total_tagihan'], true)) {
                                        $tbInsert[$tf] = $totalBayar;
                                    } elseif (in_array($tf, ['status_bayar', 'status'], true)) {
                                        $tbInsert[$tf] = 'lunas';
                                    } elseif (in_array($tf, ['tanggal_bayar', 'tgl_bayar', 'paid_at'], true)) {
                                        $tbInsert[$tf] = $nowStr;
                                    } elseif (in_array($tf, ['metode_bayar', 'metode_pembayaran'], true)) {
                                        $tbInsert[$tf] = $metodeBayar;
                                    } elseif (in_array($tf, ['bukti_bayar', 'bukti_pembayaran'], true)) {
                                        $tbInsert[$tf] = $buktiPath;
                                    } elseif (!$tNull && $tCol['Default'] === null) {
                                        $tType         = strtolower((string) ($tCol['Type'] ?? ''));
                                        $tbInsert[$tf] = (str_contains($tType, 'int') || str_contains($tType, 'decimal')) ? 0 : '-';
                                    }
                                }

                                if (!empty($tbInsert)) {
                                    $tFields = array_keys($tbInsert);
                                    $tMarks  = implode(', ', array_fill(0, count($tFields), '?'));
                                    $pdo->prepare("INSERT INTO tagihan_bulanan (" . implode(', ', $tFields) . ") VALUES ({$tMarks})")
                                        ->execute(array_values($tbInsert));
                                }
                            }
                        }
                    }

                    $bookingSukses = true;
                    $ringkasanBook = [
                        'id_kamar'    => $idKamar,
                        'nama1'       => $namaPemesan1,
                        'nama2'       => $isBerduaPost ? $namaPemesan2 : '',
                        'gabungan'    => $namaTersimpan,
                        'tipe'        => $labelTipe,
                        'tgl_masuk'   => date('d M Y', strtotime($tglMasuk)),
                        'periode'     => $periodeSewa === 'harian' ? "Harian ({$jumlahHari} Hari)" : ucfirst($periodeSewa),
                        'orang'       => $jumlahOrang,
                        'metode'      => $metodeBayar,
                        'total'       => $totalBayar,
                        'sudah_bayar' => $otomatisSudahBayar,
                        'status_teks' => $otomatisSudahBayar ? 'Sudah Bayar' : 'Menunggu Pembayaran',
                        'batas'       => date('d M Y', strtotime($batasStr)),
                    ];
                } catch (Throwable $e) {
                    if ($pdo->inTransaction()) {
                        $pdo->rollBack();
                    }
                    $flash = ['type' => 'error', 'msg' => 'Gagal menyimpan pemesanan (Transaksi di-Rollback): ' . $e->getMessage()];
                }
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
    <title>Booking Kamar Putri | Kost Putri Indah</title>
    <link rel="stylesheet" href="assets/css/style.css?v=<?= time() ?>">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css">
    <link href="https://fonts.googleapis.com/css2?family=DM+Sans:wght@400;500;600;700&family=Manrope:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <style>
        .book-wrap { max-width: 780px; margin: 110px auto 80px; padding: 0 20px; }
        .book-card {
            background: #FFFFFF;
            border-radius: 30px;
            padding: 36px;
            box-shadow: 0 16px 40px rgba(0, 0, 0, 0.05);
            border: 1px solid rgba(0, 0, 0, 0.05);
        }
        .selected-room-pill {
            display: inline-flex;
            align-items: center;
            gap: 8px;
            background: #E6F4EF;
            color: #1A362D;
            padding: 7px 14px;
            border-radius: 999px;
            font-size: 13px;
            font-weight: 700;
            margin-bottom: 20px;
        }
        .form-grid-2 {
            display: grid;
            grid-template-columns: repeat(2, 1fr);
            gap: 14px;
        }
        @media (max-width: 620px) { .form-grid-2 { grid-template-columns: 1fr; } }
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
            background: #FFFFFF;
        }
        .price-banner {
            background: #E6F4EF;
            border: 1.5px solid #8EC5B4;
            border-radius: 18px;
            padding: 18px 20px;
            margin: 6px 0 20px;
            display: flex;
            justify-content: space-between;
            align-items: center;
            flex-wrap: wrap;
            gap: 10px;
        }
        .pay-methods {
            display: grid;
            grid-template-columns: repeat(2, 1fr);
            gap: 12px;
            margin-bottom: 16px;
        }
        @media (max-width: 600px) { .pay-methods { grid-template-columns: 1fr; } }
        .method-pill {
            border: 1.5px solid #CBD5E1;
            border-radius: 14px;
            padding: 14px 16px;
            cursor: pointer;
            display: flex;
            align-items: center;
            gap: 10px;
            font-weight: 700;
            font-size: 14px;
            transition: .2s;
        }
        .method-pill:has(input:checked) {
            border-color: #1A362D;
            background: #F0FDF4;
        }
        .bri-box {
            background: linear-gradient(135deg, #00529C 0%, #003B73 100%);
            color: #FFFFFF;
            border-radius: 18px;
            padding: 18px 20px;
            margin-bottom: 18px;
        }
        .tunai-box {
            background: #F0FDF4;
            border: 1.5px solid #86EFAC;
            color: #166534;
            border-radius: 18px;
            padding: 16px 18px;
            margin-bottom: 18px;
            font-size: 13.5px;
            line-height: 1.55;
        }
        .tunai-radio-group {
            display: flex;
            flex-direction: column;
            gap: 8px;
            margin-top: 10px;
        }
        .tunai-radio-item {
            background: #FFFFFF;
            border: 1px solid #BBF7D0;
            border-radius: 11px;
            padding: 10px 12px;
            display: flex;
            align-items: center;
            gap: 10px;
            cursor: pointer;
            font-weight: 600;
            color: #14532D;
        }
        .status-paid-badge {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            background: #16A34A;
            color: #FFFFFF;
            padding: 5px 14px;
            border-radius: 999px;
            font-size: 12.5px;
            font-weight: 800;
        }
        .status-wait-badge {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            background: #F59E0B;
            color: #FFFFFF;
            padding: 5px 14px;
            border-radius: 999px;
            font-size: 12.5px;
            font-weight: 800;
        }
    </style>
</head>
<body>

<nav class="navbar">
    <a href="index.php" class="logo">
        <span class="logo-icon"><i class="fa-solid fa-house"></i></span>
        Kost<span>Indah.</span>
    </a>

    <div class="nav-actions" style="display:flex;align-items:center;gap:12px;">
        <?php if (isLoggedIn()): ?>
            <a href="tenant/dashboard.php" class="btn-outline">Dashboard</a>
        <?php endif; ?>
        <a href="index.php#daftar-kamar" class="btn-outline">
            <i class="fa-solid fa-arrow-left"></i> Kembali
        </a>
    </div>
</nav>

<div class="book-wrap">
    <div class="book-card">
        <span class="section-tag">FORMULIR PEMESANAN KAMAR PUTRI</span>
        <h1 style="font-family:Manrope;font-size:32px;font-weight:800;margin:8px 0 8px;">
            Booking <span style="color:#8EC5B4;">Kamar Kost.</span>
        </h1>
        <p style="color:#64748B;font-size:14px;margin:0 0 14px;">
            Seluruh tarif sewa (termasuk tarif harian Kamar 2 Kasur <strong><?= formatRupiah($tarifHarian) ?>/hari</strong>) diambil langsung dari tabel <code>tarif</code> di database.
        </p>

        <div class="selected-room-pill">
            <i class="fa-solid fa-bed"></i>
            <span id="labelInfoTipe"><?= e($labelInfoTipe) ?></span>
        </div>

        <?php if ($peringatanUnitPenuh): ?>
            <div style="background:#FEF3C7;border:1.5px solid #F59E0B;color:#92400E;padding:14px 16px;border-radius:14px;margin-bottom:18px;font-size:13.5px;font-weight:600;">
                <i class="fa-solid fa-triangle-exclamation"></i> <?= e($peringatanUnitPenuh) ?>
            </div>
        <?php endif; ?>

        <?php if ($flash): ?>
            <div style="
                padding:14px 16px;border-radius:14px;margin-bottom:20px;font-size:13.5px;font-weight:700;
                background:<?= $flash['type'] === 'success' ? '#DCFCE7' : '#FEE2E2' ?>;
                color:<?= $flash['type'] === 'success' ? '#166534' : '#991B1B' ?>;
            ">
                <i class="fa-solid fa-circle-exclamation"></i> <?= e($flash['msg']) ?>
            </div>
        <?php endif; ?>

        <?php if ($bookingSukses): ?>
            <div style="background:#F0FDF4;border:2px solid #16A34A;border-radius:22px;padding:24px;">
                <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:10px;margin-bottom:12px;">
                    <div style="display:flex;align-items:center;gap:10px;color:#166534;font-weight:800;font-size:18px;">
                        <i class="fa-solid fa-circle-check" style="font-size:26px;"></i>
                        <?= $ringkasanBook['sudah_bayar']
                            ? 'Sudah Melakukan Pembayaran — Silakan Menempati Kamar!'
                            : 'Booking Berhasil — Menunggu Pembayaran Tunai' ?>
                    </div>
                    <span class="<?= $ringkasanBook['sudah_bayar'] ? 'status-paid-badge' : 'status-wait-badge' ?>">
                        <i class="fa-solid <?= $ringkasanBook['sudah_bayar'] ? 'fa-check-double' : 'fa-clock' ?>"></i>
                        Status: <?= e($ringkasanBook['status_teks']) ?>
                    </span>
                </div>

                <div style="background:#DCFCE7;border:1px solid #86EFAC;color:#14532D;padding:13px 16px;border-radius:14px;font-size:14px;line-height:1.6;margin-bottom:16px;">
                    <strong><i class="fa-solid fa-key"></i> Ringkasan Pemesanan:</strong><br>
                    Nama Penyewa: <strong><?= e($ringkasanBook['gabungan']) ?></strong><br>
                    Unit Kamar: <strong>Kamar #<?= (int) $ringkasanBook['id_kamar'] ?> (<?= e($ringkasanBook['tipe']) ?>)</strong><br>
                    Paket Sewa: <strong><?= e($ringkasanBook['periode']) ?></strong> (Mulai <?= e($ringkasanBook['tgl_masuk']) ?> s/d <?= e($ringkasanBook['batas']) ?>)<br>
                    Total Biaya (dari tabel tarif): <strong><?= formatRupiah((float) $ringkasanBook['total']) ?></strong>
                </div>

                <div style="display:flex;gap:12px;flex-wrap:wrap;">
                    <a href="tenant/dashboard.php" class="btn-primary">
                        <i class="fa-solid fa-gauge"></i> Lihat di Dashboard Saya
                    </a>
                    <a href="https://wa.me/<?= $waOwner ?>?text=<?= rawurlencode("Halo Pengelola Kost Indah, saya {$ringkasanBook['gabungan']} telah booking Kamar #{$ringkasanBook['id_kamar']} ({$ringkasanBook['periode']}) total " . formatRupiah((float) $ringkasanBook['total']) . ".") ?>" target="_blank" rel="noopener noreferrer" class="btn-outline">
                        <i class="fa-brands fa-whatsapp"></i> Konfirmasi ke Pengelola
                    </a>
                </div>
            </div>
        <?php else: ?>
            <form method="POST" enctype="multipart/form-data">
                <input type="hidden" name="room_id" value="<?= (int) $roomIdReq ?>">

                <div class="form-grid-2">
                    <div>
                        <label class="form-label">Tipe Kamar</label>
                        <select name="tipe_kasur" id="tipeKasur" class="form-input">
                            <option value="1_kasur" <?= $tipeDipilih === '1_kasur' ? 'selected' : '' ?>>
                                Tipe Kamar 1 Kasur (Tersisa <?= $jmlTersedia1 ?> unit)
                            </option>
                            <option value="2_kasur" <?= $tipeDipilih === '2_kasur' ? 'selected' : '' ?>>
                                Tipe Kamar 2 Kasur (Tersisa <?= $jmlTersedia2 ?> unit)
                            </option>
                        </select>
                    </div>

                    <div>
                        <label class="form-label">Paket Durasi Sewa</label>
                        <select name="jenis_periode" id="jenisPeriode" class="form-input">
                            <option value="bulanan" <?= $defaultPeriode === 'bulanan' ? 'selected' : '' ?>>Bulanan</option>
                            <option value="harian" <?= $defaultPeriode === 'harian' ? 'selected' : '' ?>>Harian — Kamar 2 Kasur (<?= formatRupiah($tarifHarian) ?>/hari)</option>
                            <option value="mingguan" <?= $defaultPeriode === 'mingguan' ? 'selected' : '' ?>>Mingguan</option>
                            <option value="semester" <?= $defaultPeriode === 'semester' ? 'selected' : '' ?>>Semester (6 Bulan)</option>
                            <option value="tahunan" <?= $defaultPeriode === 'tahunan' ? 'selected' : '' ?>>Tahunan</option>
                        </select>
                    </div>
                </div>

                <div class="form-grid-2">
                    <div id="wrapJumlahOrang">
                        <label class="form-label">Jumlah Penghuni di Kamar</label>
                        <select name="jumlah_orang" id="jumlahOrang" class="form-input">
                            <option value="1" <?= $defaultJumlahOrang === 1 ? 'selected' : '' ?>>1 Orang (Sendiri)</option>
                            <option value="2" <?= $defaultJumlahOrang === 2 ? 'selected' : '' ?>>2 Orang (Berdua Sekamar)</option>
                        </select>
                    </div>

                    <div id="wrapJumlahHari" style="display:<?= $defaultPeriode === 'harian' ? 'block' : 'none' ?>;">
                        <label class="form-label">Durasi Sewa Harian (Hari)</label>
                        <input type="number" name="jumlah_hari" id="jumlahHari" class="form-input" min="1" max="30" value="<?= (int) $defaultHari ?>">
                    </div>
                </div>

                <div class="form-grid-2">
                    <div>
                        <label class="form-label">Nama Lengkap Penyewa</label>
                        <input type="text" name="nama_pemesan" class="form-input" value="<?= e($nama1Value) ?>" placeholder="Masukkan nama lengkap penyewa" required>
                    </div>
                    <div id="wrapNama2" style="display:<?= $isBerduaAwal ? 'block' : 'none' ?>;">
                        <label class="form-label">Nama Penghuni 2 (Teman Sekamar)</label>
                        <input type="text" name="nama_pemesan_2" id="namaPemesan2" class="form-input" value="<?= e($nama2Value) ?>" placeholder="Nama penghuni kedua">
                    </div>
                </div>

                <div class="form-grid-2">
                    <div>
                        <label class="form-label">Nomor WhatsApp Aktif</label>
                        <input type="text" name="no_wa" class="form-input" value="<?= e($noHpDefault) ?>" placeholder="08xxxxxxxxxx" required>
                    </div>
                    <div>
                        <label class="form-label">Rencana Tanggal Masuk</label>
                        <input type="date" name="tanggal_masuk" class="form-input" value="<?= e($_POST['tanggal_masuk'] ?? date('Y-m-d')) ?>" required>
                    </div>
                </div>

                <div class="price-banner">
                    <div>
                        <div style="font-size:12px;font-weight:800;color:#1A362D;text-transform:uppercase;letter-spacing:0.8px;">
                            Estimasi Total Bayar (Sumber: Tabel <code>tarif</code>)
                        </div>
                        <div id="rincianTarif" style="font-size:13px;color:#334155;margin-top:3px;">
                            <?= e($rincianAwalTampil) ?>
                        </div>
                    </div>
                    <div id="totalHargaTampil" style="font-family:Manrope;font-size:24px;font-weight:800;color:#1A362D;">
                        <?= formatRupiah($hargaAwalTampil) ?>
                    </div>
                </div>

                <label class="form-label">Metode Pembayaran</label>
                <div class="pay-methods">
                    <label class="method-pill">
                        <input type="radio" name="metode_pembayaran" value="Uang Tunai" checked>
                        <i class="fa-solid fa-money-bill-wave" style="color:#16A34A;"></i> Uang Tunai
                    </label>
                    <label class="method-pill">
                        <input type="radio" name="metode_pembayaran" value="Transfer Bank BRI">
                        <i class="fa-solid fa-building-columns" style="color:#00529C;"></i> Transfer Bank BRI
                    </label>
                </div>

                <div id="boxTunai" class="tunai-box">
                    <strong>Pembayaran Tunai ke Pengelola:</strong>
                    <div class="tunai-radio-group">
                        <label class="tunai-radio-item">
                            <input type="radio" name="status_tunai" value="sudah" checked>
                            Sudah bayar tunai langsung (Status otomatis Sudah Bayar)
                        </label>
                        <label class="tunai-radio-item">
                            <input type="radio" name="status_tunai" value="belum">
                            Bayar tunai saat tiba / check-in (Status Menunggu Pembayaran)
                        </label>
                    </div>
                </div>

                <div id="boxBri" class="bri-box" style="display:none;">
                    <div style="font-size:12px;opacity:0.85;">Transfer ke Rekening Resmi <?= e($bankNama) ?>:</div>
                    <div style="font-family:Manrope;font-size:22px;font-weight:800;margin:4px 0;letter-spacing:1px;">
                        <?= e($bankNoRek) ?>
                    </div>
                    <div style="font-size:13px;">a.n. <strong><?= e($bankAtasNama) ?></strong></div>
                </div>

                <div>
                    <label class="form-label">Upload Bukti Pembayaran / Kuitansi (Wajib untuk Transfer BRI)</label>
                    <input type="file" name="bukti_bayar" accept="image/*" class="form-input" style="padding:10px;">
                </div>

                <button type="submit" name="submit_booking" class="btn-primary" style="width:100%;justify-content:center;padding:15px;font-size:15px;">
                    <i class="fa-solid fa-paper-plane"></i> Kirim Pengajuan Booking
                </button>
            </form>
        <?php endif; ?>
    </div>
</div>

<script>
// Seluruh angka tarif dikirim langsung dari tabel database `tarif` (bukan hardcode JS)
const DB_TARIF = <?= json_encode([
    'harian'   => $tarifHarian,
    'mingguan' => $tarifMingguan,
    'bulanan'  => $tarifBulanan,
    'tahunan'  => $tarifTahunan,
    'wifi'     => $tarifWifi,
]) ?>;

const elTipe    = document.getElementById('tipeKasur');
const elPeriode = document.getElementById('jenisPeriode');
const elOrang   = document.getElementById('jumlahOrang');
const elHari    = document.getElementById('jumlahHari');
const wrapHari  = document.getElementById('wrapJumlahHari');
const wrapNama2 = document.getElementById('wrapNama2');
const elTotal   = document.getElementById('totalHargaTampil');
const elRinci   = document.getElementById('rincianTarif');
const boxTunai  = document.getElementById('boxTunai');
const boxBri    = document.getElementById('boxBri');

function rupiah(n) {
    return 'Rp ' + Math.round(n).toLocaleString('id-ID');
}

function hitungDariTabelTarif() {
    if (!elTipe || !elPeriode) return;

    // Jika memilih paket harian, otomatis arahkan ke Tipe Kamar 2 Kasur (Rp 25.000/hari)
    if (elPeriode.value === 'harian') {
        elTipe.value = '2_kasur';
        wrapHari.style.display = 'block';
    } else {
        wrapHari.style.display = 'none';
    }

    if (elTipe.value === '1_kasur') {
        elOrang.value = '1';
    }

    const orang = parseInt(elOrang.value || '1', 10);
    const hari  = Math.max(1, parseInt(elHari.value || '3', 10));
    wrapNama2.style.display = (elTipe.value === '2_kasur' && orang === 2) ? 'block' : 'none';

    let total = 0;
    let ket   = '';

    if (elPeriode.value === 'harian') {
        total = DB_TARIF.harian * hari;
        ket   = `Kamar 2 Kasur Harian: ${hari} hari × ${rupiah(DB_TARIF.harian)} (dari tabel tarif)`;
    } else if (elPeriode.value === 'mingguan') {
        total = orang === 2 ? (DB_TARIF.mingguan / 2) : DB_TARIF.mingguan;
        ket   = `Paket Mingguan (${orang} orang) dari tabel tarif`;
    } else if (elPeriode.value === 'semester') {
        const s6 = DB_TARIF.bulanan * 6;
        total = orang === 2 ? (s6 / 2) : s6;
        ket   = `Paket Semester 6 Bulan (${orang} orang) dari tabel tarif`;
    } else if (elPeriode.value === 'tahunan') {
        total = orang === 2 ? (DB_TARIF.tahunan / 2) : DB_TARIF.tahunan;
        ket   = `Paket Tahunan (${orang} orang) dari tabel tarif`;
    } else {
        const sewa = orang === 2 ? (DB_TARIF.bulanan / 2) : DB_TARIF.bulanan;
        total = sewa + DB_TARIF.wifi;
        ket   = `Sewa ${rupiah(sewa)} + WiFi ${rupiah(DB_TARIF.wifi)} / orang (dari tabel tarif)`;
    }

    elTotal.textContent = rupiah(total);
    elRinci.textContent = ket;
}

if (elTipe && elPeriode && elOrang && elHari) {
    elTipe.addEventListener('change', hitungDariTabelTarif);
    elPeriode.addEventListener('change', hitungDariTabelTarif);
    elOrang.addEventListener('change', hitungDariTabelTarif);
    elHari.addEventListener('input', hitungDariTabelTarif);
    hitungDariTabelTarif();
}

document.querySelectorAll('input[name="metode_pembayaran"]').forEach((r) => {
    r.addEventListener('change', () => {
        const isBri = r.value === 'Transfer Bank BRI' && r.checked;
        boxBri.style.display   = isBri ? 'block' : 'none';
        boxTunai.style.display = isBri ? 'none' : 'block';
    });
});
</script>

</body>
</html>