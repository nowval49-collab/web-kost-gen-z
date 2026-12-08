<?php
require_once 'config/database.php';
require_once 'config/functions.php';

// Jika sudah login, langsung arahkan ke dashboard sesuai peran
if (isLoggedIn()) {
    header("Location: " . (isAdmin() ? "admin/dashboard.php" : "tenant/dashboard.php"));
    exit;
}

$error        = '';
$namaLengkap  = '';
$username     = '';
$email        = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    $namaLengkap = trim($_POST['nama_lengkap'] ?? '');
    $username    = strtolower(trim($_POST['username'] ?? ''));
    $email       = trim($_POST['email'] ?? '');
    $password    = $_POST['password'] ?? '';

    if ($namaLengkap === '' || $username === '' || $email === '' || $password === '') {
        $error = "Semua field wajib diisi.";
    } elseif (!preg_match('/^[a-z0-9_.-]{3,30}$/', $username)) {
        $error = "Username hanya boleh berisi huruf kecil, angka, titik, atau garis bawah (3–30 karakter).";
    } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $error = "Format email tidak valid.";
    } elseif (strlen($password) < 8) {
        $error = "Password minimal 8 karakter.";
    } else {

        // Cek apakah username atau email sudah terdaftar di tabel `pengguna`
        $cek = $pdo->prepare("SELECT id_user FROM pengguna WHERE username = ? OR email = ? LIMIT 1");
        $cek->execute([$username, $email]);

        if ($cek->fetch()) {
            $error = "Username atau Email sudah terdaftar. Silakan gunakan yang lain.";
        } else {

            // Deteksi otomatis nilai ENUM kolom `peran` di tabel `pengguna` ('penghuni' atau 'tenant')
            $peranDefault = 'penghuni';
            $colInfo = $pdo->query("SHOW COLUMNS FROM pengguna LIKE 'peran'")->fetch();
            if ($colInfo && !empty($colInfo['Type'])) {
                if (stripos($colInfo['Type'], "'penghuni'") !== false) {
                    $peranDefault = 'penghuni';
                } elseif (stripos($colInfo['Type'], "'tenant'") !== false) {
                    $peranDefault = 'tenant';
                }
            }

            $hash = password_hash($password, PASSWORD_DEFAULT);

            $stmt = $pdo->prepare(
                "INSERT INTO pengguna (username, nama_lengkap, email, password_hash, peran)
                 VALUES (?, ?, ?, ?, ?)"
            );

            $stmt->execute([$username, $namaLengkap, $email, $hash, $peranDefault]);

            header("Location: login.php?registered=1");
            exit;
        }
    }
}
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>Daftar Penghuni | Kost Indah Putri Sebayan</title>

    <link rel="stylesheet" href="assets/css/style.css">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link href="https://fonts.googleapis.com/css2?family=DM+Sans:wght@400;500;600;700&family=Manrope:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css">

    <style>
        body {
            background: #F5F5F0;
            font-family: 'DM Sans', sans-serif;
            color: #0F172A;
            margin: 0;
            min-height: 100vh;
            display: flex;
            flex-direction: column;
        }

        .auth-nav {
            display: flex;
            justify-content: space-between;
            align-items: center;
            padding: 20px 6%;
            background: rgba(245, 245, 240, 0.9);
            backdrop-filter: blur(10px);
        }

        .auth-back-link {
            display: inline-flex;
            align-items: center;
            gap: 8px;
            font-size: 14px;
            font-weight: 600;
            color: #1A362D;
            text-decoration: none;
            padding: 9px 16px;
            border-radius: 999px;
            background: #FFFFFF;
            border: 1px solid rgba(0, 0, 0, 0.06);
            transition: all 0.2s ease;
        }

        .auth-back-link:hover {
            background: #E6F4EF;
            transform: translateX(-2px);
        }

        .auth-wrapper {
            flex: 1;
            display: flex;
            align-items: center;
            justify-content: center;
            padding: 24px 5% 60px;
        }

        .auth-container {
            width: 100%;
            max-width: 1020px;
            background: #FFFFFF;
            border-radius: 32px;
            overflow: hidden;
            display: grid;
            grid-template-columns: 1fr 1.12fr;
            box-shadow: 0 24px 60px rgba(26, 54, 45, 0.08);
            border: 1px solid rgba(0, 0, 0, 0.05);
        }

        .auth-side {
            background: linear-gradient(155deg, #1A362D 0%, #122720 100%);
            color: #FFFFFF;
            padding: 48px 40px;
            display: flex;
            flex-direction: column;
            justify-content: space-between;
            position: relative;
            overflow: hidden;
        }

        .auth-side::before {
            content: '';
            position: absolute;
            width: 240px;
            height: 240px;
            border-radius: 50%;
            background: rgba(142, 197, 180, 0.14);
            top: -70px;
            right: -70px;
        }

        .auth-side::after {
            content: '';
            position: absolute;
            width: 180px;
            height: 180px;
            border-radius: 50%;
            background: rgba(142, 197, 180, 0.09);
            bottom: -50px;
            left: -50px;
        }

        .auth-badge {
            display: inline-flex;
            align-items: center;
            gap: 8px;
            background: rgba(255, 255, 255, 0.12);
            color: #8EC5B4;
            padding: 7px 14px;
            border-radius: 999px;
            font-size: 12px;
            font-weight: 700;
            letter-spacing: 0.4px;
            width: fit-content;
            margin-bottom: 22px;
        }

        .auth-side h1 {
            font-family: 'Manrope', sans-serif;
            font-size: 30px;
            font-weight: 800;
            line-height: 1.25;
            margin: 0 0 14px;
            color: #FFFFFF;
        }

        .auth-side h1 span {
            color: #8EC5B4;
        }

        .auth-side > div > p {
            font-size: 14.5px;
            line-height: 1.65;
            color: rgba(255, 255, 255, 0.78);
            margin: 0 0 32px;
        }

        .auth-perks {
            display: flex;
            flex-direction: column;
            gap: 16px;
            position: relative;
            z-index: 1;
        }

        .auth-perk-item {
            display: flex;
            align-items: flex-start;
            gap: 13px;
            background: rgba(255, 255, 255, 0.07);
            padding: 14px 16px;
            border-radius: 18px;
            border: 1px solid rgba(255, 255, 255, 0.08);
        }

        .auth-perk-icon {
            width: 36px;
            height: 36px;
            border-radius: 11px;
            background: #8EC5B4;
            color: #0F172A;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 14px;
            flex-shrink: 0;
        }

        .auth-perk-item strong {
            display: block;
            font-size: 14px;
            color: #FFFFFF;
            margin-bottom: 2px;
        }

        .auth-perk-item span {
            font-size: 12.5px;
            color: rgba(255, 255, 255, 0.72);
            line-height: 1.45;
        }

        .auth-side-footer {
            margin-top: 32px;
            padding-top: 18px;
            border-top: 1px solid rgba(255, 255, 255, 0.12);
            font-size: 12.5px;
            color: rgba(255, 255, 255, 0.65);
            display: flex;
            align-items: center;
            gap: 8px;
        }

        .auth-form-panel {
            padding: 44px 46px;
            display: flex;
            flex-direction: column;
            justify-content: center;
        }

        .auth-form-panel h2 {
            font-family: 'Manrope', sans-serif;
            font-size: 32px;
            font-weight: 800;
            margin: 8px 0 8px;
            color: #111827;
        }

        .auth-subtitle {
            color: #64748B;
            font-size: 14.5px;
            line-height: 1.6;
            margin: 0 0 22px;
        }

        .alert-error {
            background: #FEF2F2;
            border: 1px solid #FECACA;
            color: #991B1B;
            padding: 13px 16px;
            border-radius: 14px;
            margin-bottom: 18px;
            font-size: 13.5px;
            font-weight: 600;
            display: flex;
            align-items: center;
            gap: 10px;
        }

        .form-group {
            margin-bottom: 16px;
        }

        .form-group label {
            display: block;
            font-size: 13.5px;
            font-weight: 700;
            color: #1E293B;
            margin-bottom: 7px;
        }

        .input-wrapper {
            position: relative;
            display: flex;
            align-items: center;
        }

        .input-wrapper > i.input-icon {
            position: absolute;
            left: 16px;
            color: #64748B;
            font-size: 15px;
            pointer-events: none;
            transition: color 0.2s ease;
        }

        .input-wrapper input {
            width: 100%;
            padding: 13.5px 44px 13.5px 44px;
            border: 1.5px solid #E2E8F0;
            border-radius: 15px;
            font-family: inherit;
            font-size: 14.5px;
            color: #0F172A;
            background: #FAFAFA;
            transition: all 0.2s ease;
            box-sizing: border-box;
        }

        .input-wrapper input:focus {
            outline: none;
            border-color: #1A362D;
            background: #FFFFFF;
            box-shadow: 0 0 0 4px rgba(142, 197, 180, 0.25);
        }

        .input-wrapper:focus-within > i.input-icon {
            color: #1A362D;
        }

        .toggle-pass-btn {
            position: absolute;
            right: 14px;
            background: none;
            border: none;
            color: #64748B;
            cursor: pointer;
            padding: 6px;
            font-size: 15px;
        }

        .toggle-pass-btn:hover {
            color: #1A362D;
        }

        .password-hint {
            display: block;
            font-size: 12px;
            color: #64748B;
            margin-top: 5px;
        }

        .btn-submit-kost {
            width: 100%;
            padding: 15px 24px;
            margin-top: 8px;
            border: none;
            border-radius: 16px;
            background: #1A362D;
            color: #FFFFFF;
            font-family: 'Manrope', sans-serif;
            font-size: 15px;
            font-weight: 700;
            cursor: pointer;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 10px;
            transition: all 0.25s ease;
        }

        .btn-submit-kost:hover {
            background: #122720;
            transform: translateY(-2px);
            box-shadow: 0 12px 24px rgba(26, 54, 45, 0.2);
        }

        .auth-bottom-text {
            text-align: center;
            margin-top: 22px;
            font-size: 14px;
            color: #64748B;
        }

        .auth-bottom-text a {
            color: #1A362D;
            font-weight: 700;
            text-decoration: none;
            border-bottom: 2px solid #8EC5B4;
            padding-bottom: 1px;
        }

        .auth-bottom-text a:hover {
            color: #0F172A;
        }

        @media (max-width: 860px) {
            .auth-container {
                grid-template-columns: 1fr;
                max-width: 520px;
            }
            .auth-side {
                padding: 34px 28px;
            }
            .auth-form-panel {
                padding: 36px 28px;
            }
        }
    </style>
</head>

<body>

<nav class="auth-nav">
    <a href="index.php" class="logo">
        <span class="logo-icon">
            <i class="fa-solid fa-house"></i>
        </span>
        Kost<span>Indah.</span>
    </a>

    <a href="index.php" class="auth-back-link">
        <i class="fa-solid fa-arrow-left"></i>
        Kembali ke Beranda
    </a>
</nav>

<main class="auth-wrapper">
    <div class="auth-container">

        <!-- PANEL INFORMASI KOST INDAH -->
        <aside class="auth-side">
            <div>
                <div class="auth-badge">
                    <i class="fa-solid fa-shield-heart"></i>
                    KOST PUTRI • SEBAYAN, SAMBAS
                </div>

                <h1>
                    Hunian nyaman &amp; <span>administrasi transparan.</span>
                </h1>

                <p>
                    Daftarkan akun penghuni Kost Putri Indah untuk memantau status booking kamar, kuitansi pembayaran digital, dan layanan pengaduan fasilitas.
                </p>

                <div class="auth-perks">
                    <div class="auth-perk-item">
                        <div class="auth-perk-icon">
                            <i class="fa-solid fa-wallet"></i>
                        </div>
                        <div>
                            <strong>Tanpa Uang Jaminan</strong>
                            <span>Cukup bayar sewa di muka tanpa biaya deposit tambahan.</span>
                        </div>
                    </div>

                    <div class="auth-perk-item">
                        <div class="auth-perk-icon">
                            <i class="fa-solid fa-receipt"></i>
                        </div>
                        <div>
                            <strong>Kuitansi Digital Resmi</strong>
                            <span>Bukti pembayaran tercatat rapi dengan nomor kuitansi otomatis.</span>
                        </div>
                    </div>

                    <div class="auth-perk-item">
                        <div class="auth-perk-icon">
                            <i class="fa-solid fa-bell"></i>
                        </div>
                        <div>
                            <strong>Pengingat H-3 Tanpa Denda</strong>
                            <span>Pantau jatuh tempo sewa &amp; lapor keluhan kamar langsung dari akun.</span>
                        </div>
                    </div>
                </div>
            </div>

            <div class="auth-side-footer">
                <i class="fa-solid fa-location-dot" style="color:#8EC5B4;"></i>
                <span>Jalan Dusun Sebayan, RT 005/RW 003, Kab. Sambas</span>
            </div>
        </aside>

        <!-- PANEL FORMULIR PENDAFTARAN -->
        <section class="auth-form-panel">
            <span class="section-tag">AKUN PENGHUNI BARU</span>
            <h2>Daftar Kost Indah.</h2>
            <p class="auth-subtitle">
                Lengkapi data diri di bawah ini untuk membuat akun penghuni.
            </p>

            <?php if ($error): ?>
                <div class="alert-error">
                    <i class="fa-solid fa-circle-exclamation"></i>
                    <span><?= e($error) ?></span>
                </div>
            <?php endif; ?>

            <form method="POST">
                <div class="form-group">
                    <label for="nama_lengkap">Nama Lengkap</label>
                    <div class="input-wrapper">
                        <i class="fa-regular fa-user input-icon"></i>
                        <input
                            type="text"
                            id="nama_lengkap"
                            name="nama_lengkap"
                            placeholder="Masukkan nama lengkap Anda"
                            value="<?= e($namaLengkap) ?>"
                            required
                            autocomplete="name"
                        >
                    </div>
                </div>

                <div class="form-group">
                    <label for="username">Username</label>
                    <div class="input-wrapper">
                        <i class="fa-solid fa-at input-icon"></i>
                        <input
                            type="text"
                            id="username"
                            name="username"
                            placeholder="Contoh: mala_putri (tanpa spasi)"
                            value="<?= e($username) ?>"
                            required
                            autocomplete="username"
                        >
                    </div>
                </div>

                <div class="form-group">
                    <label for="email">Alamat Email</label>
                    <div class="input-wrapper">
                        <i class="fa-regular fa-envelope input-icon"></i>
                        <input
                            type="email"
                            id="email"
                            name="email"
                            placeholder="contoh@email.com"
                            value="<?= e($email) ?>"
                            required
                            autocomplete="email"
                        >
                    </div>
                </div>

                <div class="form-group">
                    <label for="password">Password</label>
                    <div class="input-wrapper">
                        <i class="fa-solid fa-lock input-icon"></i>
                        <input
                            type="password"
                            id="password"
                            name="password"
                            placeholder="Minimal 8 karakter"
                            minlength="8"
                            required
                            autocomplete="new-password"
                        >
                        <button type="button" class="toggle-pass-btn" onclick="togglePassword()" aria-label="Tampilkan atau sembunyikan password">
                            <i class="fa-regular fa-eye" id="togglePassIcon"></i>
                        </button>
                    </div>
                    <span class="password-hint">Gunakan minimal 8 karakter agar akun lebih aman.</span>
                </div>

                <button type="submit" class="btn-submit-kost">
                    Daftar Sekarang
                    <i class="fa-solid fa-arrow-right"></i>
                </button>
            </form>

            <p class="auth-bottom-text">
                Sudah punya akun penghuni?
                <a href="login.php">Login di sini</a>
            </p>
        </section>

    </div>
</main>

<script>
function togglePassword() {
    const input = document.getElementById('password');
    const icon  = document.getElementById('togglePassIcon');
    if (input.type === 'password') {
        input.type = 'text';
        icon.classList.remove('fa-eye');
        icon.classList.add('fa-eye-slash');
    } else {
        input.type = 'password';
        icon.classList.remove('fa-eye-slash');
        icon.classList.add('fa-eye');
    }
}
</script>

</body>
</html>