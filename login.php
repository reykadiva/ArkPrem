<?php
/**
 * ====================================================================
 * ArkPrem - AUTOMATED DIGITAL PRODUCT STORE
 * ====================================================================
 * @author      : MARSHEP OLLO
 * @copyright   : 2026 [MARSHEP OLLO X PT PACIFIC PEDIA DIGITAL]
 * @license     : STRICT ATTRIBUTION (Wajib Cantumkan Credit)
 * ====================================================================
 */
require 'config.php';
require 'core.php';
require __DIR__ . '/includes/log_center.php';

// Kolom audit login ditambah aman untuk pemasangan lama.
$lastLoginCol = @mysqli_query($conn, "SHOW COLUMNS FROM resellers LIKE 'last_login'");
if ($lastLoginCol && mysqli_num_rows($lastLoginCol) === 0) {
    @mysqli_query($conn, "ALTER TABLE resellers ADD COLUMN last_login DATETIME NULL DEFAULT NULL");
}

// Sudah punya sesi reseller aktif (termasuk dari cookie ingat-sesi)
$existing = ark_reseller();
if ($existing) {
    header("Location: index.php");
    exit;
}

$error_login = null;
if (isset($_GET['error']) && $_GET['error'] === 'inactive') {
    $error_login = "Akun Anda sedang dinonaktifkan oleh administrator. Silakan hubungi CS.";
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $username = trim((string)($_POST['username'] ?? ''));
    $password = (string)($_POST['password'] ?? '');

    if ($username === '' || $password === '') {
        $error_login = "Harap masukkan username dan password.";
    } else {
        $u_esc = mysqli_real_escape_string($conn, $username);
        $reseller = null;
        try {
            $q_u = mysqli_query($conn, "SELECT * FROM resellers WHERE username='$u_esc' LIMIT 1");
            if ($q_u) $reseller = mysqli_fetch_assoc($q_u);
        } catch (Throwable $e) {
            error_log("Login query error: " . $e->getMessage());
        }

        if ($reseller && password_verify($password, $reseller['password'])) {
            if ($reseller['status'] === 'active') {
                @mysqli_query($conn, "UPDATE resellers SET last_login=NOW() WHERE id=" . (int)$reseller['id'] . " LIMIT 1");
                ark_login_reseller($reseller);
                ark_log_auth('reseller', $username, 'success', ['ip' => $_SERVER['REMOTE_ADDR'] ?? '', 'password_length' => strlen($password)]);
                header("Location: index.php");
                exit;
            }
            $error_login = "Akun Anda berstatus nonaktif. Silakan hubungi Customer Service.";
            ark_log_auth('reseller', $username, 'blocked', ['ip' => $_SERVER['REMOTE_ADDR'] ?? '', 'password_length' => strlen($password)]);
        } elseif ($reseller) {
            $error_login = "Username atau password salah.";
            ark_log_auth('reseller', $username, 'password_wrong', ['ip' => $_SERVER['REMOTE_ADDR'] ?? '', 'password_length' => strlen($password)]);
        } else {
            $error_login = "Username atau password salah.";
            ark_log_auth('reseller', $username, 'account_not_found', ['ip' => $_SERVER['REMOTE_ADDR'] ?? '', 'password_length' => strlen($password)]);
        }
    }
}

$web_name = ark_setting('web_name', 'ArkPrem');
$nomor_admin = ark_setting('nomor_admin', '');
$wa_link = ark_wa_link("Halo Admin " . $web_name . ", saya butuh bantuan akun reseller saya.");
?>
<!DOCTYPE html>
<html lang="id" class="dark">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Masuk Portal Reseller - <?= htmlspecialchars($web_name) ?></title>

    <link rel="icon" href="logo_kit/web/favicon.ico" sizes="48x48">
    <link rel="icon" href="logo_kit/web/favicon.svg" type="image/svg+xml">
    <link rel="apple-touch-icon" href="logo_kit/web/apple-touch-icon.png">
    <link rel="manifest" href="logo_kit/web/site.webmanifest">
    <meta name="theme-color" content="#121212">

    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css" rel="stylesheet">

    <script src="https://cdn.tailwindcss.com"></script>
    <script>
        tailwind.config = {
            darkMode: 'class',
            theme: {
                extend: {
                    fontFamily: { sans: ['"Plus Jakarta Sans"', 'system-ui', 'sans-serif'] },
                    colors: {
                        deepTeal: { DEFAULT: '#0E9594', hover: '#0B7B7A' },
                        poppyCoral: { DEFAULT: '#ED5535', hover: '#D44425' },
                        darkSlate: { canvas: '#121212', card: '#1B1B1E', cardHover: '#232327', border: '#34343A' }
                    }
                }
            }
        }
    </script>
    <style>
        /* Tombol berisi teks putih: teal dan coral digelapkan sedikit supaya kontras teks lolos 4.5:1 */
        .bg-deepTeal { background-color: #0B7B7A !important; }
        .hover\:bg-deepTeal-hover:hover { background-color: #096A69 !important; }
        .bg-poppyCoral { background-color: #C9411F !important; }
        .hover\:bg-poppyCoral-hover:hover { background-color: #AE3719 !important; }

        /* Skala teks layar sempit: label terkecil dinaikkan supaya tidak perlu diperbesar manual */
        @media (max-width: 767px) {
            .text-\[9px\] { font-size: 10.5px !important; line-height: 1.3 !important; }
            .text-\[10px\] { font-size: 11.5px !important; line-height: 1.45 !important; }
            .text-\[11px\] { font-size: 12.5px !important; line-height: 1.5 !important; }
            .text-xs { font-size: 13px !important; line-height: 1.5 !important; }
        }
    </style>
</head>
<body class="bg-[#121212] text-white font-sans min-h-screen flex flex-col justify-between">

    <div class="pt-8 sm:pt-12 flex justify-center px-4">
        <a href="index.php" class="inline-block focus:outline-none">
            <img src="logo_kit/variants/arkprem-horizontal-white.svg" alt="ArkPrem" class="h-9 sm:h-10 object-contain">
        </a>
    </div>

    <main class="w-full max-w-md mx-auto px-4 my-8">
        <div class="bg-darkSlate-card border border-darkSlate-border rounded-2xl p-6 sm:p-8">
            <div class="flex items-start gap-3 mb-6">
                <div class="w-10 h-10 rounded-xl bg-deepTeal/15 text-deepTeal flex items-center justify-center shrink-0">
                    <i class="fa-solid fa-shop"></i>
                </div>
                <div>
                    <h1 class="text-lg sm:text-xl font-extrabold tracking-tight text-white">Masuk Portal Reseller</h1>
                    <p class="text-[11px] text-[#A1A1AA] leading-relaxed mt-1">
                        Harga modal, stok real-time, dan riwayat transaksi hanya tersedia di akun reseller.
                    </p>
                </div>
            </div>

            <?php if($error_login): ?>
            <div class="mb-5 p-3.5 rounded-xl bg-red-500/10 border border-red-500/30 text-red-300 text-xs flex items-start gap-2.5" role="alert">
                <i class="fa-solid fa-triangle-exclamation text-sm shrink-0 mt-0.5"></i>
                <span><?= htmlspecialchars($error_login) ?></span>
            </div>
            <?php endif; ?>

            <form method="POST" action="login.php" class="space-y-4">
                <div>
                    <label for="reseller-username" class="block text-xs font-bold uppercase tracking-wider text-gray-300 mb-1.5">
                        Username
                    </label>
                    <div class="relative">
                        <span class="absolute left-3.5 top-1/2 -translate-y-1/2 text-gray-500 text-xs pointer-events-none">
                            <i class="fa-solid fa-user"></i>
                        </span>
                        <input id="reseller-username" type="text" name="username" required autocomplete="username"
                               placeholder="Username reseller"
                               class="w-full h-11 bg-[#232327] border border-[#34343A] rounded-xl pl-9 pr-3.5 text-xs sm:text-sm font-medium text-white placeholder-gray-500 focus:outline-none focus:border-deepTeal focus:ring-1 focus:ring-deepTeal transition-all">
                    </div>
                </div>

                <div>
                    <label for="reseller-password" class="block text-xs font-bold uppercase tracking-wider text-gray-300 mb-1.5">
                        Password
                    </label>
                    <div class="relative">
                        <span class="absolute left-3.5 top-1/2 -translate-y-1/2 text-gray-500 text-xs pointer-events-none">
                            <i class="fa-solid fa-key"></i>
                        </span>
                        <input id="reseller-password" type="password" name="password" required autocomplete="current-password"
                               placeholder="Password reseller"
                               class="w-full h-11 bg-[#232327] border border-[#34343A] rounded-xl pl-9 pr-11 text-xs sm:text-sm font-medium text-white placeholder-gray-500 focus:outline-none focus:border-deepTeal focus:ring-1 focus:ring-deepTeal transition-all">
                        <button type="button" id="togglePassword" aria-label="Tampilkan kata sandi" aria-pressed="false"
                                class="absolute right-0 top-1/2 -translate-y-1/2 w-11 h-11 rounded-lg text-gray-400 hover:text-white hover:bg-white/5 flex items-center justify-center transition-colors">
                            <svg id="eyeOpen" viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M2 12s3.6-6.5 10-6.5S22 12 22 12s-3.6 6.5-10 6.5S2 12 2 12z"/><circle cx="12" cy="12" r="2.8"/></svg>
                            <svg id="eyeClosed" viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" style="display:none"><path d="M3 3l18 18"/><path d="M10.6 10.6a2 2 0 0 0 2.8 2.8"/><path d="M6.7 6.7C4.6 8.1 2 12 2 12s3.6 6.5 10 6.5c1.6 0 3-.4 4.3-1"/><path d="M14 5.9A11 11 0 0 1 22 12s-1 1.9-2.9 3.6"/></svg>
                        </button>
                    </div>
                </div>

                <div class="flex items-start gap-2.5 rounded-xl bg-deepTeal/[0.07] border border-deepTeal/25 p-3">
                    <i class="fa-solid fa-shield-halved text-deepTeal text-xs mt-0.5"></i>
                    <p class="text-[11px] text-[#C7C7CE] leading-relaxed">
                        Sesi login diingat 7 hari sejak kunjungan terakhir lewat cookie aman. Jangan aktifkan di perangkat bersama.
                    </p>
                </div>

                <button type="submit"
                        class="w-full h-11 rounded-xl bg-deepTeal hover:bg-deepTeal-hover text-white font-bold text-xs sm:text-sm transition-all flex items-center justify-center gap-2 active:scale-[0.99]">
                    <span>Masuk Portal</span>
                    <i class="fa-solid fa-arrow-right text-xs"></i>
                </button>
            </form>

            <div class="mt-5 pt-5 border-t border-darkSlate-border space-y-2 text-[11px] text-[#A1A1AA]">
                <p>
                    Belum punya akun?
                    <a href="join.php" class="text-white font-bold hover:underline">Daftar jadi reseller</a>
                </p>
                <p>
                    Ingin belanja tanpa akun?
                    <a href="index.php?mode=buyer" class="text-deepTeal font-bold hover:underline">Lanjut sebagai Buyer</a>
                </p>
                <?php if($wa_link): ?>
                <p>
                    Kendala login?
                    <a href="<?= htmlspecialchars($wa_link) ?>" target="_blank" rel="noopener noreferrer" class="text-white font-bold hover:underline">Hubungi admin</a>
                </p>
                <?php endif; ?>
            </div>
        </div>
    </main>

    <?php require_once __DIR__ . '/includes/footer.php'; ?>

<script>
(function () {
    var btn = document.getElementById('togglePassword');
    var input = document.getElementById('reseller-password');
    if (!btn || !input) return;
    var open = document.getElementById('eyeOpen');
    var closed = document.getElementById('eyeClosed');
    btn.addEventListener('click', function () {
        var show = input.type === 'password';
        input.type = show ? 'text' : 'password';
        btn.setAttribute('aria-pressed', show ? 'true' : 'false');
        btn.setAttribute('aria-label', show ? 'Sembunyikan kata sandi' : 'Tampilkan kata sandi');
        if (open) open.style.display = show ? 'none' : '';
        if (closed) closed.style.display = show ? '' : 'none';
        input.focus();
    });
})();
</script>
</body>
</html>
