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

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// Jika sudah login reseller dan akun aktif, arahkan langsung ke index.php
if (isset($_SESSION['reseller_id'])) {
    $r_id = (int)$_SESSION['reseller_id'];
    $r_data = null;
    try {
        $check = mysqli_query($conn, "SELECT id, status FROM resellers WHERE id='$r_id' LIMIT 1");
        if ($check) {
            $r_data = mysqli_fetch_assoc($check);
        }
    } catch (Throwable $e) {
        error_log("Login session check error: " . $e->getMessage());
    }

    if ($r_data && $r_data['status'] === 'active') {
        header("Location: index.php");
        exit;
    } else {
        unset($_SESSION['reseller_id']);
        unset($_SESSION['reseller_username']);
        unset($_SESSION['reseller_name']);
    }
}

$error_login = null;
if (isset($_GET['error']) && $_GET['error'] === 'inactive') {
    $error_login = "Akun Anda sedang dinonaktifkan oleh administrator. Silakan hubungi CS.";
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $username = trim($_POST['username'] ?? '');
    $password = $_POST['password'] ?? '';

    if (empty($username) || empty($password)) {
        $error_login = "Harap masukkan username dan password.";
    } else {
        $u_esc = mysqli_real_escape_string($conn, $username);
        $reseller = null;
        try {
            $q_u = mysqli_query($conn, "SELECT * FROM resellers WHERE username='$u_esc' LIMIT 1");
            if ($q_u) {
                $reseller = mysqli_fetch_assoc($q_u);
            }
        } catch (Throwable $e) {
            error_log("Login query error: " . $e->getMessage());
        }

        if ($reseller && password_verify($password, $reseller['password'])) {
            if ($reseller['status'] === 'active') {
                session_regenerate_id(true);
                $_SESSION['reseller_id'] = (int)$reseller['id'];
                $_SESSION['reseller_username'] = $reseller['username'];
                $_SESSION['reseller_name'] = $reseller['name'];
                header("Location: index.php");
                exit;
            } else {
                $error_login = "Akun Anda berstatus nonaktif. Silakan hubungi Customer Service.";
            }
        } else {
            $error_login = "Username atau password salah!";
        }
    }
}

$web_name = $settings['web_name'] ?? 'ArkPrem';
$nomor_admin = $settings['nomor_admin'] ?? '';
?>
<!DOCTYPE html>
<html lang="id" class="dark">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Login Reseller - <?= htmlspecialchars($web_name) ?></title>
    
    <!-- Favicon & PWA Manifest -->
    <link rel="icon" href="logo_kit/web/favicon.ico" sizes="48x48">
    <link rel="icon" href="logo_kit/web/favicon.svg" type="image/svg+xml">
    <link rel="apple-touch-icon" href="logo_kit/web/apple-touch-icon.png">
    <link rel="manifest" href="logo_kit/web/site.webmanifest">
    <meta name="theme-color" content="#121212">

    <!-- Fonts & Icons -->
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
                    fontFamily: {
                        sans: ['"Plus Jakarta Sans"', 'system-ui', 'sans-serif'],
                    },
                    colors: {
                        deepTeal: { DEFAULT: '#0E9594', hover: '#0B7B7A' },
                        poppyCoral: { DEFAULT: '#ED5535', hover: '#D44425' },
                        darkSlate: {
                            canvas: '#121212',
                            card: '#1E1E20',
                            cardHover: '#27272A',
                            border: '#323236',
                        },
                        charcoal: '#161616',
                    }
                }
            }
        }
    </script>
</head>
<body class="bg-[#121212] text-white font-sans min-h-screen flex flex-col justify-between p-4 sm:p-6">

    <!-- Top Spacer / Brand Minimal -->
    <div class="pt-6 sm:pt-10 flex justify-center">
        <a href="login.php" class="inline-block focus:outline-none">
            <img src="logo_kit/variants/arkprem-horizontal-white.svg" alt="ArkPrem" class="h-9 sm:h-10 object-contain">
        </a>
    </div>

    <!-- Login Container -->
    <div class="max-w-md w-full mx-auto my-8">
        <div class="bg-[#1E1E20] border border-[#323236] rounded-2xl p-6 sm:p-8 shadow-2xl">
            <!-- Header Text -->
            <div class="text-center mb-6">
                <span class="inline-flex items-center gap-1.5 px-3 py-1 rounded-full bg-[#27272A] border border-[#323236] text-[11px] font-bold text-gray-300 uppercase tracking-wider mb-2.5">
                    <i class="fa-solid fa-lock text-xs"></i> Reseller Portal
                </span>
                <h1 class="text-xl sm:text-2xl font-extrabold tracking-tight text-white">Akses Khusus Reseller</h1>
                <p class="text-xs text-[#A1A1AA] mt-1.5 leading-relaxed">
                    Masuk dengan kredensial resmi untuk mengakses katalog dan transaksi otomatis.
                </p>
            </div>

            <?php if($error_login): ?>
            <div class="mb-5 p-3.5 rounded-xl bg-red-500/10 border border-red-500/30 text-red-400 text-xs flex items-center gap-2.5">
                <i class="fa-solid fa-triangle-exclamation text-sm shrink-0"></i>
                <span><?= htmlspecialchars($error_login) ?></span>
            </div>
            <?php endif; ?>

            <!-- Form -->
            <form method="POST" action="login.php" class="space-y-4">
                <div>
                    <label class="block text-xs font-bold uppercase tracking-wider text-gray-300 mb-1.5">
                        Username
                    </label>
                    <div class="relative">
                        <span class="absolute left-3.5 top-1/2 -translate-y-1/2 text-gray-500 text-xs">
                            <i class="fa-solid fa-user"></i>
                        </span>
                        <input type="text" name="username" required autocomplete="username"
                               placeholder="Username Anda..." 
                               class="w-full h-11 bg-[#27272A] border border-[#323236] rounded-xl pl-9 pr-3.5 text-xs sm:text-sm font-medium text-white placeholder-gray-500 focus:outline-none focus:border-white focus:ring-1 focus:ring-white transition-all shadow-sm">
                    </div>
                </div>

                <div>
                    <label class="block text-xs font-bold uppercase tracking-wider text-gray-300 mb-1.5">
                        Password
                    </label>
                    <div class="relative">
                        <span class="absolute left-3.5 top-1/2 -translate-y-1/2 text-gray-500 text-xs">
                            <i class="fa-solid fa-key"></i>
                        </span>
                        <input type="password" name="password" required autocomplete="current-password"
                               placeholder="Password Anda..." 
                               class="w-full h-11 bg-[#27272A] border border-[#323236] rounded-xl pl-9 pr-3.5 text-xs sm:text-sm font-medium text-white placeholder-gray-500 focus:outline-none focus:border-white focus:ring-1 focus:ring-white transition-all shadow-sm">
                    </div>
                </div>

                <button type="submit" 
                        class="w-full h-11 rounded-xl bg-white hover:bg-gray-100 text-[#121212] font-bold text-xs sm:text-sm transition-all shadow-md flex items-center justify-center gap-2 active:scale-[0.99] mt-2">
                    <span>Masuk ke Dashboard</span>
                    <i class="fa-solid fa-arrow-right text-xs"></i>
                </button>
            </form>

            <!-- CS Notice -->
            <?php if($nomor_admin): ?>
            <div class="mt-6 pt-5 border-t border-[#323236] text-center text-xs text-[#A1A1AA]">
                Belum punya akun atau lupa password? 
                <a href="https://wa.me/<?= htmlspecialchars(preg_replace('/\D+/', '', (string)$nomor_admin)) ?>" target="_blank" rel="noopener noreferrer"
                   class="text-white font-bold hover:underline">
                    Hubungi Admin
                </a>
            </div>
            <?php endif; ?>
        </div>
    </div>

    <!-- Footer Attribution Mandatory -->
    <div class="py-6 text-center text-[11px] text-gray-500 font-medium border-t border-[#1E1E20]">
        <div class="max-w-md mx-auto flex flex-col sm:flex-row items-center justify-between gap-1.5">
            <span>&copy; <?= date('Y') ?> <?= htmlspecialchars($web_name) ?>. All rights reserved.</span>
            <span>Original Script Engine by <strong class="text-white">MARSHEP OLLO</strong> &copy; 2026</span>
        </div>
    </div>

</body>
</html>
