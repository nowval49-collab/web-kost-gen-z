<?php
require_once 'config/database.php';
require_once 'config/functions.php';

// Jika sudah login, langsung arahkan ke dashboard sesuai peran
if (isLoggedIn()) {
    header("Location: " . (isAdmin() ? "admin/dashboard.php" : "tenant/dashboard.php"));
    exit;
}

$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    $loginId  = trim($_POST['login_id'] ?? '');
    $password = $_POST['password'] ?? '';

    // Mendukung login menggunakan username atau email di tabel `pengguna`
    $stmt = $pdo->prepare(
        "SELECT * FROM pengguna WHERE username = ? OR email = ? LIMIT 1"
    );
    $stmt->execute([$loginId, $loginId]);
    $user = $stmt->fetch();

    if ($user && password_verify($password, $user['password_hash'])) {

        session_regenerate_id(true);

        $_SESSION['user'] = [
            'id_user'      => (int) $user['id_user'],
            'username'     => $user['username'],
            'nama_lengkap' => $user['nama_lengkap'],
            'email'        => $user['email'],
            'peran'        => $user['peran'],
            'id_penyewa'   => $user['id_penyewa'] ? (int) $user['id_penyewa'] : null,
        ];

        if (in_array($user['peran'], ['admin', 'pemilik'], true)) {
            header("Location: admin/dashboard.php");
        } else {
            header("Location: tenant/dashboard.php");
        }
        exit;

    } else {
        $error = "Username/Email atau password salah.";
    }
}
?>
<!DOCTYPE html>
<html lang="id">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Login | Kost Indah - RuangVibe</title>

    <link rel="stylesheet" href="assets/css/style.css">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css">
    <link href="https://fonts.googleapis.com/css2?family=DM+Sans:wght@400;500;600;700&family=Manrope:wght@400;500;600;700;800&display=swap" rel="stylesheet">

    <style>
        .input-group {
            position: relative;
            margin: 10px 0 22px;
        }
        .form-control-custom {
            width: 100%;
            padding: 15px;
            border: 1.5px solid var(--border, #E2E8F0);
            border-radius: 15px;
            font-family: inherit;
            font-size: 14.5px;
            box-sizing: border-box;
            transition: border-color 0.2s ease;
        }
        .form-control-custom:focus {
            outline: none;
            border-color: #1A362D;
        }
        .toggle-pass {
            position: absolute;
            right: 16px;
            top: 50%;
            transform: translateY(-50%);
            background: none;
            border: none;
            color: #64748B;
            cursor: pointer;
            font-size: 15px;
        }
    </style>
</head>

<body>

<nav class="navbar">
    <a href="index.php" class="logo">
        <span class="logo-icon">
            <i class="fa-solid fa-house"></i>
        </span>
        Kost<span>Indah.</span>
    </a>

    <div class="nav-actions">
        <a href="index.php" class="btn-outline">
            <i class="fa-solid fa-arrow-left"></i> Beranda
        </a>
    </div>
</nav>

<section style="padding:60px 5%">

    <div style="
        max-width:480px;
        margin:auto;
        background:white;
        padding:40px;
        border-radius:30px;
        box-shadow:var(--shadow, 0 15px 35px rgba(0, 0, 0, 0.05));
    ">

        <span class="section-tag">
            WELCOME BACK
        </span>

        <h2 style="
            font-family:Manrope;
            font-size:34px;
            font-weight:800;
            margin:8px 0 12px;
        ">
            Login.
        </h2>

        <p style="color:var(--muted, #64748B);margin-bottom:28px;font-size:14.5px;">
            Masuk sebagai <strong>Penghuni</strong> maupun <strong>Pemilik / Admin</strong> Kost Indah.
        </p>

        <?php if (isset($_GET['registered'])): ?>
            <div style="
                background:#DCFCE7;
                color:#166534;
                padding:14px 16px;
                border-radius:15px;
                margin-bottom:20px;
                font-size:14px;
                font-weight:600;
            ">
                <i class="fa-solid fa-circle-check"></i> Registrasi berhasil. Silakan login.
            </div>
        <?php endif; ?>

        <?php if (isset($_GET['reset'])): ?>
            <div style="
                background:#DCFCE7;
                color:#166534;
                padding:14px 16px;
                border-radius:15px;
                margin-bottom:20px;
                font-size:14px;
                font-weight:600;
            ">
                <i class="fa-solid fa-circle-check"></i> Password berhasil diperbarui. Silakan login kembali.
            </div>
        <?php endif; ?>

        <?php if ($error): ?>
            <div style="
                background:#FEE2E2;
                color:#991B1B;
                padding:14px 16px;
                border-radius:15px;
                margin-bottom:20px;
                font-size:14px;
                font-weight:600;
            ">
                <i class="fa-solid fa-circle-exclamation"></i> <?= e($error) ?>
            </div>
        <?php endif; ?>

        <form method="POST">

            <label style="font-weight:700;font-size:13.5px;">Username atau Email</label>
            <div class="input-group" style="margin-bottom:18px;">
                <input
                    type="text"
                    name="login_id"
                    required
                    autocomplete="username"
                    placeholder="Contoh: admin atau aisyah@gmail.com"
                    value="<?= e($_POST['login_id'] ?? '') ?>"
                    class="form-control-custom"
                >
            </div>

            <div style="display:flex;justify-content:space-between;align-items:center;">
                <label style="font-weight:700;font-size:13.5px;">Password</label>
                <a href="reset_password.php" style="font-size:12.5px;color:#1A362D;font-weight:600;text-decoration:none;">
                    Lupa password?
                </a>
            </div>
            <div class="input-group" style="margin-bottom:26px;">
                <input
                    type="password"
                    name="password"
                    id="inputPassword"
                    required
                    autocomplete="current-password"
                    placeholder="••••••••"
                    class="form-control-custom"
                    style="padding-right:46px;"
                >
                <button type="button" class="toggle-pass" onclick="togglePassword()" aria-label="Lihat Password">
                    <i class="fa-regular fa-eye" id="iconEye"></i>
                </button>
            </div>

            <button
                type="submit"
                class="btn-primary"
                style="width:100%;justify-content:center;"
            >
                Login
                <i class="fa-solid fa-arrow-right"></i>
            </button>

        </form>

        <p style="text-align:center;margin-top:25px;font-size:14px;color:#64748B;">
            Belum punya akun penghuni?
            <a href="register.php" style="font-weight:700;color:#1A362D;">
                Daftar di sini
            </a>
        </p>

    </div>

</section>

<script>
function togglePassword() {
    const inp  = document.getElementById('inputPassword');
    const icon = document.getElementById('iconEye');
    if (inp.type === 'password') {
        inp.type = 'text';
        icon.classList.replace('fa-eye', 'fa-eye-slash');
    } else {
        inp.type = 'password';
        icon.classList.replace('fa-eye-slash', 'fa-eye');
    }
}
</script>

</body>
</html>