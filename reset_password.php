
<?php
require_once __DIR__ . '/config/database.php';

$akun = [
    ['noval@gmail.com', 'noval12345'],
    ['putri@gmail.com', 'putri12345'],
    ['amisa@gmail.com', 'amisa12345']
];

foreach ($akun as $data) {
    $email = $data[0];
    $password = $data[1];

    $hash = password_hash($password, PASSWORD_DEFAULT);

    $stmt = $pdo->prepare(
        "UPDATE users SET password = ? WHERE email = ?"
    );

    $stmt->execute([$hash, $email]);

    echo "Password $email berhasil diperbarui.<br>";
}
?>
