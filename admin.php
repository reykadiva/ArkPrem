<?php
require 'config.php';
require 'core.php';
require __DIR__ . '/includes/log_center.php';

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

if (empty($_SESSION['admin_csrf'])) {
    $_SESSION['admin_csrf'] = bin2hex(random_bytes(16));
}

/** simpan catatan percobaan login, dibatasi 400 entri terakhir biar file ga membengkak */
function admin_throttle_write($handle, array $book): void
{
    if (count($book) > 400) {
        $book = array_slice($book, -400, null, true);
    }
    ftruncate($handle, 0);
    rewind($handle);
    fwrite($handle, (string)json_encode($book, JSON_UNESCAPED_SLASHES));
    fflush($handle);
}

function ark_admin_pass_is_hash(string $value): bool
{
    return $value !== '' && password_get_info($value)['algo'] !== null;
}

function ark_admin_pass_store(string $hash): void
{
    global $conn;
    $stmt = mysqli_prepare($conn, "UPDATE settings SET setting_value=? WHERE setting_key='admin_password'");
    if ($stmt) {
        mysqli_stmt_bind_param($stmt, 's', $hash);
        mysqli_stmt_execute($stmt);
        mysqli_stmt_close($stmt);
    }
}

/** cocokin password admin, sekalian migrasi ke bcrypt kalau yang tersimpan masih plaintext */
function ark_admin_pass_ok(string $input): bool
{
    $stored = (string) ADMIN_PASSWORD;
    if ($stored === '') {
        return false;
    }
    if (ark_admin_pass_is_hash($stored)) {
        return password_verify($input, $stored);
    }
    if (!hash_equals($stored, $input)) {
        return false;
    }

    ark_admin_pass_store(password_hash($input, PASSWORD_DEFAULT));

    return true;
}

$alert = null;

// ============================================================
// 0. AUTO CREATE TABLE KUPON & RESELLERS (PENTING BIAR GA ERROR)
// ============================================================
try {
    mysqli_query($conn, "CREATE TABLE IF NOT EXISTS coupons (
        id INT AUTO_INCREMENT PRIMARY KEY,
        code VARCHAR(50) UNIQUE,
        discount_percent INT,
        max_discount DOUBLE,
        min_order DOUBLE,
        quota INT,
        expired_at DATE,
        status ENUM('active', 'inactive') DEFAULT 'active'
    )");

    mysqli_query($conn, "CREATE TABLE IF NOT EXISTS resellers (
        id INT AUTO_INCREMENT PRIMARY KEY,
        name VARCHAR(100) NOT NULL,
        username VARCHAR(50) NOT NULL UNIQUE,
        password VARCHAR(255) NOT NULL,
        whatsapp VARCHAR(25) NOT NULL,
        status ENUM('active', 'inactive') DEFAULT 'active',
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
    )");

    $col_check = mysqli_query($conn, "SHOW COLUMNS FROM transactions LIKE 'reseller_id'");
    if ($col_check && mysqli_num_rows($col_check) == 0) {
        mysqli_query($conn, "ALTER TABLE transactions ADD COLUMN reseller_id INT NULL");
    }
    $last_login_check = mysqli_query($conn, "SHOW COLUMNS FROM resellers LIKE 'last_login'");
    if ($last_login_check && mysqli_num_rows($last_login_check) == 0) {
        mysqli_query($conn, "ALTER TABLE resellers ADD COLUMN last_login DATETIME NULL DEFAULT NULL");
    }
} catch (Throwable $e) {
    error_log("Admin auto-migration warning: " . $e->getMessage());
}

// ============================================================
// 1. CEK LOGIN
// ============================================================
if (!isset($_SESSION['admin_logged'])) {
    if (isset($_POST['pass'])) {
        $ip = (string)($_SERVER['REMOTE_ADDR'] ?? '');
        $csrfOk = isset($_POST['csrf']) && hash_equals((string)$_SESSION['admin_csrf'], (string)$_POST['csrf']);
        $throttleFile = __DIR__ . '/storage/admin-login-attempts.json';
        $attempts = 0;
        $throttle = null;

        if ($csrfOk && is_dir(dirname($throttleFile))) {
            $throttle = @fopen($throttleFile, 'c+');
        }
        $book = [];
        if ($throttle) {
            flock($throttle, LOCK_EX);
            $raw = (string)stream_get_contents($throttle);
            $book = is_array(json_decode($raw, true)) ? json_decode($raw, true) : [];
            $cut = time() - 900;
            foreach ($book as $key => $times) {
                $kept = array_values(array_filter((array)$times, static fn ($t): bool => (int)$t > $cut));
                if ($kept === []) {
                    unset($book[$key]);
                } else {
                    $book[$key] = $kept;
                }
            }
            $attempts = count($book[$ip] ?? []);
        }

        if (!$csrfOk) {
            $error_login = "Form kedaluwarsa. Muat ulang halaman lalu masuk lagi.";
        } elseif ($attempts >= 8) {
            $error_login = "Kebanyakan percobaan dari jaringan ini. Coba lagi 15 menit lagi.";
            ark_log_auth('admin', 'admin', 'blocked', ['ip' => $ip, 'password_length' => strlen((string)$_POST['pass']), 'attempts' => $attempts . '/8']);
        } elseif (ark_admin_pass_ok((string)$_POST['pass'])) {
            session_regenerate_id(true);
            $_SESSION['admin_logged'] = true;
            ark_log_auth('admin', 'admin', 'success', ['ip' => $ip, 'password_length' => strlen((string)$_POST['pass'])]);
            if ($throttle && isset($book[$ip])) {
                unset($book[$ip]);
                admin_throttle_write($throttle, $book);
            }
        } else {
            $error_login = "Password salah.";
            ark_log_auth('admin', 'admin', 'password_wrong', ['ip' => $ip, 'password_length' => strlen((string)$_POST['pass']), 'attempts' => ($attempts + 1) . '/8']);
            if ($throttle) {
                $book[$ip][] = time();
                admin_throttle_write($throttle, $book);
            }
        }

        if ($throttle) {
            flock($throttle, LOCK_UN);
            fclose($throttle);
        }
    }

    // pintasan ke panel Arbakti setelah masuk
    if (isset($_SESSION['admin_logged']) && (string)($_GET['next'] ?? '') === 'arbakti') {
        header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
        header('Location: admin_arbakti.php', true, 303);
    exit;
}

    if (!isset($_SESSION['admin_logged'])) {
        $q_logo = mysqli_fetch_assoc(mysqli_query($conn, "SELECT setting_value FROM settings WHERE setting_key='web_logo'"))['setting_value'] ?? '';
        $fav = $q_logo ? $q_logo : 'https://cdn-icons-png.flaticon.com/512/3003/3003149.png';
?>
<!DOCTYPE html>
<html lang="id" class="dark">
<head>
    <title>Admin Login</title>
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="theme-color" content="#121212">
    <meta name="color-scheme" content="dark">
    <link rel="icon" type="image/png" href="<?= htmlspecialchars($fav) ?>">
    <script src="https://cdn.tailwindcss.com"></script>
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css" rel="stylesheet">
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <style>
        :root { color-scheme: dark; --canvas: #121212; --surface: #1E1E20; --line: #323236; --ink: #FFFFFF; --accent: #0E9594; --accent-ink: #FFFFFF; }
        html { background: var(--canvas); }
        body { font-family: 'Plus Jakarta Sans', sans-serif; background-color: var(--canvas); color: var(--ink); overflow-x: clip; }
        .brutal-border { border: 1px solid var(--line); }
        .shadow-brutal { box-shadow: 0 18px 40px -30px rgba(0, 0, 0, .95), 0 1px 0 rgba(255, 255, 255, .03) inset; }
        input, button, a, select, label, summary { cursor: pointer; }
        input { cursor: text; }
        button:focus-visible, a:focus-visible, input:focus-visible { outline: 2px solid var(--accent); outline-offset: 2px; }
    </style>
</head>
<body class="bg-[#121212] text-white min-h-screen flex flex-col justify-between">
    <div class="pt-8 sm:pt-10 flex justify-center px-4">
        <?php if($q_logo): ?><img src="<?= htmlspecialchars($q_logo) ?>" alt="Logo web" width="120" height="40" class="h-9 w-auto object-contain" onerror="this.style.display='none'"><?php endif; ?>
    </div>

    <main class="w-full max-w-md mx-auto px-4 my-8">
        <form method="post" class="bg-[#1E1E20] border border-[#323236] rounded-2xl p-6 sm:p-8 shadow-2xl">
            <input type="hidden" name="csrf" value="<?= htmlspecialchars($_SESSION['admin_csrf']) ?>">
            <div class="flex items-start gap-3 mb-6">
                <div class="w-10 h-10 rounded-xl bg-[#0B7B7A]/15 text-[#0E9594] flex items-center justify-center shrink-0">
                    <i class="fa-solid fa-shield-halved"></i>
                </div>
                <div>
                    <h1 class="text-lg sm:text-xl font-extrabold tracking-tight text-white">Admin Area</h1>
                    <p class="text-[11px] text-[#A1A1AA] leading-relaxed mt-1">Masuk untuk mengelola Command Center <?= htmlspecialchars(WEB_NAME) ?>.</p>
                </div>
            </div>

            <?php if(isset($error_login)): ?>
            <div class="mb-5 p-3.5 rounded-xl bg-[#C9411F]/10 border border-[#ED5535]/30 text-[#FF9B86] text-xs flex items-start gap-2.5" role="alert">
                <i class="fa-solid fa-triangle-exclamation text-sm shrink-0 mt-0.5"></i>
                <span><?= htmlspecialchars($error_login) ?></span>
            </div>
            <?php endif; ?>

            <label for="admin-pass" class="block text-xs font-bold text-[#D4D4D8] mb-1.5">Password Admin</label>
            <input id="admin-pass" type="password" name="pass" placeholder="Password..." required autocomplete="current-password"
                   class="w-full h-11 bg-[#27272A] border border-[#323236] rounded-xl px-3.5 text-sm font-medium text-white placeholder-[#9A9AA3] focus:outline-none focus:border-[#0E9594] focus:ring-1 focus:ring-[#0E9594] transition-colors">
            <button class="w-full h-11 mt-4 rounded-xl bg-[#0B7B7A] hover:bg-[#096A69] text-white font-bold transition-colors flex items-center justify-center gap-2 active:scale-[0.99]">
                Masuk <i class="fa-solid fa-arrow-right text-xs"></i>
            </button>

            <div class="mt-5 pt-5 border-t border-[#323236] text-center">
                <a href="index.php" class="text-[11px] font-bold text-[#A1A1AA] hover:text-white transition-colors">Kembali ke web</a>
            </div>
        </form>
    </main>

    <footer class="py-6 text-center text-[11px] text-[#9A9AA3] font-medium">
        &copy; <?= date('Y') ?> <?= htmlspecialchars(WEB_NAME) ?>
    </footer>
</body>
</html>
<?php exit; } }

$walletFlashAlert = (string)($_GET['tab'] ?? '') === 'wallet' && !empty($_SESSION['admin_wallet_alert']) && is_array($_SESSION['admin_wallet_alert'])
    ? $_SESSION['admin_wallet_alert']
    : null;
if ($walletFlashAlert !== null) unset($_SESSION['admin_wallet_alert']);

// AJAX detail reseller. Admin session only. Placed after login barrier.
if (isset($_GET['ajax_reseller_detail']) && !empty($_SESSION['admin_logged'])) {
    while (ob_get_level() > 0) ob_end_clean();
    header('Content-Type: application/json; charset=utf-8');
    try {
        $resellerId = (int)$_GET['ajax_reseller_detail'];
        if ($resellerId < 1) throw new RuntimeException('ID reseller tidak valid.');
        $rq = mysqli_query($conn, "SELECT id, name, username, whatsapp, status, created_at, last_login FROM resellers WHERE id=$resellerId LIMIT 1");
        if (!$rq) throw new RuntimeException('Query reseller gagal: ' . mysqli_error($conn));
        $reseller = mysqli_fetch_assoc($rq);
        if (!$reseller) throw new RuntimeException('Reseller tidak ditemukan.');

        $tz = new DateTimeZone('Asia/Jakarta');
        $now = new DateTimeImmutable('now', $tz);
        $monday = $now->modify('monday this week')->setTime(0, 0, 0);
        $nextMonday = $monday->modify('+7 days');
        $from = mysqli_real_escape_string($conn, $monday->format('Y-m-d H:i:s'));
        $until = mysqli_real_escape_string($conn, $nextMonday->format('Y-m-d H:i:s'));
        $weekQ = mysqli_query($conn, "SELECT COUNT(*) AS total FROM transactions WHERE reseller_id=$resellerId AND status='COMPLETED' AND created_at >= '$from' AND created_at < '$until'");
        if (!$weekQ) throw new RuntimeException('Query week gagal: ' . mysqli_error($conn));
        $weekSuccess = (int)(mysqli_fetch_assoc($weekQ)['total'] ?? 0);

        $history = [];
        $hq = mysqli_query($conn, "SELECT t.trx_local, t.product_name, t.amount_pay, t.status, t.created_at, t.arb_source, s.name AS service_name FROM transactions t LEFT JOIN services s ON t.service_id=s.id WHERE t.reseller_id=$resellerId ORDER BY t.id DESC LIMIT 100");
        if (!$hq) throw new RuntimeException('Query history gagal: ' . mysqli_error($conn));
        while ($row = mysqli_fetch_assoc($hq)) $history[] = $row;

        $premkuTotal = 0.0;
        $arbaktiTotal = 0.0;
        $sumQ = mysqli_query($conn, "SELECT
            COALESCE(SUM(CASE WHEN (arb_source IS NULL OR arb_source='') THEN amount_pay ELSE 0 END), 0) AS premku_total,
            COALESCE(SUM(CASE WHEN arb_source IN ('topup','sosmed') THEN amount_pay ELSE 0 END), 0) AS arbakti_total
            FROM transactions WHERE reseller_id=$resellerId AND status='COMPLETED'");
        if (!$sumQ) throw new RuntimeException('Query sum gagal: ' . mysqli_error($conn));
        $sum = mysqli_fetch_assoc($sumQ);
        $premkuTotal = (float)($sum['premku_total'] ?? 0);
        $arbaktiTotal = (float)($sum['arbakti_total'] ?? 0);

        foreach ($history as &$row) {
            $row['is_arbakti'] = in_array((string)($row['arb_source'] ?? ''), ['topup', 'sosmed'], true);
        }
        unset($row);

        echo json_encode(['ok' => true, 'reseller' => $reseller, 'week_success' => $weekSuccess,
            'week_range' => $monday->format('d M Y') . ' – ' . $nextMonday->modify('-1 day')->format('d M Y'),
            'premku_total' => $premkuTotal, 'arbakti_total' => $arbaktiTotal, 'history' => $history], JSON_UNESCAPED_UNICODE);
    } catch (Throwable $e) {
        http_response_code(500);
        echo json_encode(['ok' => false, 'error' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
    }
    exit;
}

// ============================================================
// HELPER PRODUK MANUAL: PAKET & GALERI FOTO
// ============================================================
if (!function_exists('admin_manual_collect_packages')) {
    function admin_manual_collect_packages() {
        $names = $_POST['package_name'] ?? [];
        $prices_reseller = $_POST['package_price_reseller'] ?? [];
        $prices_buyer = $_POST['package_price_buyer'] ?? [];
        $out = [];
        $error = null;

        foreach ((array)$names as $i => $raw_name) {
            $name = trim((string)$raw_name);
            $pr = max(0, (float)($prices_reseller[$i] ?? 0));
            $pb = max(0, (float)($prices_buyer[$i] ?? 0));
            if ($name === '' && $pr <= 0 && $pb <= 0) continue;
            if ($name === '') {
                $error = 'Nama paket wajib diisi.';
                break;
            }
            if ($pr <= 0 || $pb <= 0) {
                $error = 'Harga reseller dan buyer setiap paket wajib lebih dari 0.';
                break;
            }
            $out[] = ['name' => $name, 'price_reseller' => $pr, 'price_buyer' => $pb, 'sort_order' => count($out)];
        }

        if ($error === null && empty($out)) $error = 'Minimal satu paket harus diisi.';
        return [$out, $error];
    }
}

if (!function_exists('admin_manual_save_packages')) {
    function admin_manual_save_packages($service_id, array $packages) {
        global $conn;
        $service_id = (int)$service_id;
        mysqli_query($conn, "DELETE FROM service_packages WHERE service_id='$service_id'");
        foreach ($packages as $pkg) {
            $name = mysqli_real_escape_string($conn, $pkg['name']);
            $pr = (float)$pkg['price_reseller'];
            $pb = (float)$pkg['price_buyer'];
            $sort = (int)$pkg['sort_order'];
            mysqli_query($conn, "INSERT INTO service_packages (service_id, name, price_reseller, price_buyer, sort_order)
                                 VALUES ('$service_id', '$name', '$pr', '$pb', '$sort')");
        }
    }
}

if (!function_exists('admin_manual_upload_images')) {
    function admin_manual_upload_images($service_id, $existing_count = 0) {
        global $conn;
        $service_id = (int)$service_id;
        $saved = 0;
        $skipped = 0;
        $count = (int)$existing_count;

        if (empty($_FILES['manual_images']) || !is_array($_FILES['manual_images']['name'] ?? null)) {
            return [$saved, $skipped];
        }

        $dir = __DIR__ . '/assets/manual';
        if (!is_dir($dir)) @mkdir($dir, 0777, true);
        $allowed = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'image/gif' => 'gif'];

        foreach ($_FILES['manual_images']['name'] as $i => $original) {
            if ($count >= 5) {
                $skipped++;
                continue;
            }
            $error_code = (int)($_FILES['manual_images']['error'][$i] ?? UPLOAD_ERR_NO_FILE);
            if ($error_code !== UPLOAD_ERR_OK) continue;
            $tmp = $_FILES['manual_images']['tmp_name'][$i] ?? '';
            $size = (int)($_FILES['manual_images']['size'][$i] ?? 0);
            if ($tmp === '' || $size <= 0 || $size > 3 * 1024 * 1024) {
                $skipped++;
                continue;
            }
            $info = @getimagesize($tmp);
            if (!$info || !isset($allowed[$info['mime']])) {
                $skipped++;
                continue;
            }
            $filename = 'manual_' . $service_id . '_' . bin2hex(random_bytes(5)) . '.' . $allowed[$info['mime']];
            if (!move_uploaded_file($tmp, $dir . '/' . $filename)) {
                $skipped++;
                continue;
            }
            $path = mysqli_real_escape_string($conn, 'assets/manual/' . $filename);
            mysqli_query($conn, "INSERT INTO service_images (service_id, file_path, sort_order) VALUES ('$service_id', '$path', '$count')");
            $saved++;
            $count++;
        }

        return [$saved, $skipped];
    }
}

if (!function_exists('admin_manual_delete_images')) {
    function admin_manual_delete_images($service_id, array $image_ids) {
        global $conn;
        $service_id = (int)$service_id;
        $remaining = 0;
        foreach ($image_ids as $raw_id) {
            $image_id = (int)$raw_id;
            if ($image_id < 1) continue;
            $q = mysqli_query($conn, "SELECT file_path FROM service_images WHERE id='$image_id' AND service_id='$service_id' LIMIT 1");
            $row = $q ? mysqli_fetch_assoc($q) : null;
            if (!$row) continue;
            $path = (string)$row['file_path'];
            if (strpos($path, 'assets/manual/') === 0) {
                $full = __DIR__ . '/' . $path;
                if (is_file($full)) @unlink($full);
            }
            mysqli_query($conn, "DELETE FROM service_images WHERE id='$image_id' AND service_id='$service_id'");
            $remaining++;
        }
        return $remaining;
    }
}

// ============================================================
// 2. LOGIC TRANSAKSI
// ============================================================
$adminCsrfOk = isset($_POST['csrf']) && hash_equals((string)$_SESSION['admin_csrf'], (string)$_POST['csrf']);
if ($_SERVER['REQUEST_METHOD'] === 'POST' && !$adminCsrfOk) {
    $alert = ['type' => 'error', 'title' => 'Sesi tidak valid', 'text' => 'Token keamanan tidak cocok. Muat ulang halaman lalu coba lagi.'];
}

if ($adminCsrfOk && (string)($_GET['tab'] ?? '') === 'wallet' && isset($_POST['wallet_adjust_balance'])) {
    require_once __DIR__ . '/includes/wallet.php';
    $adjustTokenPosted = (string)($_POST['wallet_adjust_token'] ?? '');
    $adjustTokenSession = (string)($_SESSION['admin_wallet_adjust_token'] ?? '');
    unset($_SESSION['admin_wallet_adjust_token']);
    $adjustTokenOk = $adjustTokenSession !== '' && hash_equals($adjustTokenSession, $adjustTokenPosted);
    $rId = (int)($_POST['reseller_id'] ?? 0);
    $direction = (string)($_POST['direction'] ?? '');
    $amountRaw = trim((string)($_POST['amount'] ?? ''));
    $reason = trim((string)($_POST['reason'] ?? ''));
    if (!$adjustTokenOk) {
        $alert = ['type'=>'error','title'=>'Koreksi ditolak','text'=>'Form koreksi sudah dipakai atau sesi kedaluwarsa. Muat ulang halaman lalu coba lagi.'];
    } elseif (!ark_wallet_schema_ready($conn)) {
        $alert = ['type'=>'error','title'=>'Wallet belum siap','text'=>'Fitur saldo belum tersedia. Jalankan migrasi database terlebih dahulu.'];
    } elseif ($rId < 1 || !in_array($direction, ['credit','debit'], true) || !preg_match('/^[0-9]+(?:\.[0-9]{1,2})?$/', $amountRaw) || !is_finite((float)$amountRaw) || (float)$amountRaw <= 0 || (float)$amountRaw > 1000000000 || mb_strlen($reason) < 3 || mb_strlen($reason) > 400) {
        $alert = ['type'=>'error','title'=>'Koreksi ditolak','text'=>'Pilih reseller, isi nominal positif, jenis koreksi, dan alasan.'];
    } else {
        $actorType = $direction === 'credit' ? 'admin_credit' : 'admin_debit';
        $ref = 'ADJ-' . date('YmdHis') . '-' . strtoupper(bin2hex(random_bytes(3)));
        $result = $direction === 'credit'
            ? ark_wallet_credit_atomic($conn, $rId, (float)$amountRaw, $actorType, 'admin_adjustment', $ref, $reason, 'admin', 'admin')
            : ark_wallet_debit_atomic($conn, $rId, (float)$amountRaw, $actorType, 'admin_adjustment', $ref, $reason, 'admin', 'admin');
        if (!empty($result['ok']) && ($result['status'] ?? '') !== 'already_processed') {
            $actorStmt = mysqli_prepare($conn, 'SELECT username FROM resellers WHERE id=? LIMIT 1');
            if ($actorStmt) {
                mysqli_stmt_bind_param($actorStmt, 'i', $rId);
                mysqli_stmt_execute($actorStmt);
                $actorResult = mysqli_stmt_get_result($actorStmt);
                $actor = $actorResult ? mysqli_fetch_assoc($actorResult) : null;
                if ($actorResult) mysqli_free_result($actorResult);
                mysqli_stmt_close($actorStmt);
            } else {
                $actor = null;
            }
            $actorName = $actor ? '@' . (string)$actor['username'] : 'Reseller #' . $rId;
            ark_log_audit('admin', 'admin', 'resellers', 'wallet_adjust', $actorName, [
                'before' => 'balance=' . (string)($result['balance_before'] ?? ''),
                'after' => 'balance=' . (string)($result['balance_after'] ?? '') . ' | ' . $direction . ' ' . $amountRaw . ' | alasan=' . (function_exists('ark_censor_text') ? ark_censor_text($reason) : '[REDACTED]'),
            ]);
            $alert = ['type'=>'success','title'=>'Koreksi tersimpan','text'=>'Mutasi saldo tercatat dengan referensi ' . $ref . '.'];
        } else {
            $alert = ['type'=>'error','title'=>'Koreksi gagal','text'=>(string)($result['message'] ?? 'Mutasi saldo gagal diproses.')];
        }
    }
    $_SESSION['admin_wallet_alert'] = $alert;
    header('Location: admin.php?tab=wallet&wallet_sub=resellers', true, 303);
    exit;
}

if($adminCsrfOk && isset($_POST['update_trx_status'])) {
    $trx_id = (int)$_POST['trx_id'];
    $allowed = ['WAITING', 'PAID', 'PROCESSING', 'COMPLETED', 'FAILED'];
    $new_status = in_array($_POST['status'], $allowed, true) ? $_POST['status'] : 'WAITING';
    if(mysqli_query($conn, "UPDATE transactions SET status='$new_status' WHERE id='$trx_id'")) {
        $alert = ['type' => 'success', 'title' => 'Status diperbarui', 'text' => 'Transaksi #' . $trx_id . ' sekarang ' . $new_status];
    }
}

// ============================================================
// 2.1 HARGA DUAL (RESELLER & BUYER) UNTUK PRODUK SINKRON
// ============================================================
if($adminCsrfOk && isset($_POST['save_prices'])) {
    $id = (int)$_POST['id'];
    $pr_raw = trim((string)($_POST['price_reseller'] ?? ''));
    $pb_raw = trim((string)($_POST['price_buyer'] ?? ''));
    $pr = $pr_raw === '' ? null : max(0, (float)$pr_raw);
    $pb = $pb_raw === '' ? null : max(0, (float)$pb_raw);

    if ($id > 0) {
        $oldPriceRow = mysqli_fetch_assoc(mysqli_query($conn, "SELECT price_reseller, price_buyer FROM services WHERE id='$id' LIMIT 1"));
        $oldPriceText = 'reseller=' . (($oldPriceRow['price_reseller'] ?? null) === null ? 'auto' : (string)$oldPriceRow['price_reseller'])
            . ', buyer=' . (($oldPriceRow['price_buyer'] ?? null) === null ? 'auto' : (string)$oldPriceRow['price_buyer']);
        $newPriceText = 'reseller=' . ($pr === null ? 'auto' : (string)$pr) . ', buyer=' . ($pb === null ? 'auto' : (string)$pb);
        if ($pr === null && $pb === null) {
            mysqli_query($conn, "DELETE FROM services WHERE id='$id' AND order_type <> 'manual'");
            ark_log_audit('admin', 'admin', 'products', 'reset', 'Produk #' . $id, ['before' => $oldPriceText, 'after' => 'auto markup (harga manual dihapus)']);
            $alert = ['type' => 'success', 'title' => 'Kembali ke auto', 'text' => 'Harga manual produk ini dihapus, sekarang ikut Auto Markup.'];
        } else {
            $pr_sql = $pr === null ? 'NULL' : (string)$pr;
            $pb_sql = $pb === null ? 'NULL' : (string)$pb;
            $legacy = $pr === null ? 0 : $pr;
            $sql = "INSERT INTO services (id, name, description, price_modal, price_jual, price_reseller, price_buyer, order_type, status)
                    VALUES ('$id', '', '', 0, '$legacy', $pr_sql, $pb_sql, 'automatic', 'available')
                    ON DUPLICATE KEY UPDATE
                        price_reseller = VALUES(price_reseller),
                        price_buyer = VALUES(price_buyer),
                        price_jual = VALUES(price_jual)";
            if (mysqli_query($conn, $sql)) {
                ark_log_audit('admin', 'admin', 'products', 'update', 'Produk #' . $id, ['before' => $oldPriceText, 'after' => $newPriceText]);
                $alert = ['type' => 'success', 'title' => 'Harga disimpan', 'text' => 'Harga Reseller dan Buyer untuk produk #' . $id . ' sudah diperbarui.'];
            }
        }
    }
}

// ============================================================
// 2.2 PRODUK MANUAL ORDER (CRUD admin, aman dari sinkronisasi)
// ============================================================
if($adminCsrfOk && isset($_POST['add_manual_product'])) {
    $name = trim((string)($_POST['name'] ?? ''));
    $desc = trim((string)($_POST['description'] ?? ''));
    $stock = max(0, (int)($_POST['stock'] ?? 0));
    list($packages, $package_error) = admin_manual_collect_packages();

    if ($name === '') {
        $alert = ['type' => 'error', 'title' => 'Gagal', 'text' => 'Nama produk manual wajib diisi.'];
    } elseif ($package_error !== null) {
        $alert = ['type' => 'error', 'title' => 'Gagal', 'text' => $package_error];
    } else {
        $min_reseller = min(array_column($packages, 'price_reseller'));
        $min_buyer = min(array_column($packages, 'price_buyer'));
        $max_row = mysqli_fetch_assoc(mysqli_query($conn, "SELECT MAX(id) AS mx FROM services"));
        $new_id = max(900001, (int)($max_row['mx'] ?? 0) + 1);

        $n = mysqli_real_escape_string($conn, $name);
        $d = mysqli_real_escape_string($conn, $desc);
        $sql = "INSERT INTO services (id, name, description, price_modal, price_jual, price_reseller, price_buyer, stock, order_type, status, category)
                VALUES ('$new_id', '$n', '$d', 0, '$min_buyer', '$min_reseller', '$min_buyer', '$stock', 'manual', 'available', 'Manual Order')";
        if (mysqli_query($conn, $sql)) {
            $placeNew = mysqli_real_escape_string($conn, (string)($_POST['manual_placement'] ?? 'botwa'));
            mysqli_query($conn, "UPDATE services SET manual_placement='$placeNew' WHERE id='$new_id' LIMIT 1");
            admin_manual_save_packages($new_id, $packages);
            list($saved, $skipped) = admin_manual_upload_images($new_id, 0);
            ark_log_audit('admin', 'admin', 'manual', 'create', 'Manual #' . $new_id, [
                'before' => null,
                'after' => $name . ' | paket: ' . count($packages) . ' | stok: ' . $stock . ' | harga mulai reseller=' . $min_reseller . ', buyer=' . $min_buyer,
            ]);
            $text = $name . ' sudah tampil di katalog Manual Order dengan ' . count($packages) . ' paket.';
            if ($saved > 0) $text .= ' ' . $saved . ' foto tersimpan.';
            if ($skipped > 0) $text .= ' ' . $skipped . ' foto dilewati (maksimal 5 foto, format jpg/png/webp/gif, maksimal 3MB).';
            $alert = ['type' => 'success', 'title' => 'Produk manual dibuat', 'text' => $text];
        } else {
            $alert = ['type' => 'error', 'title' => 'Gagal', 'text' => 'Produk manual gagal disimpan. Coba lagi.'];
        }
    }
}

if($adminCsrfOk && isset($_POST['update_manual_product'])) {
    $id = (int)$_POST['manual_id'];
    $name = trim((string)($_POST['name'] ?? ''));
    $desc = trim((string)($_POST['description'] ?? ''));
    $stock = max(0, (int)($_POST['stock'] ?? 0));
    list($packages, $package_error) = admin_manual_collect_packages();
    $existing = $id > 0 ? mysqli_fetch_assoc(mysqli_query($conn, "SELECT id, name, stock, price_reseller, price_buyer FROM services WHERE id='$id' AND order_type='manual' LIMIT 1")) : null;

    if (!$existing) {
        $alert = ['type' => 'error', 'title' => 'Gagal', 'text' => 'Produk manual tidak ditemukan.'];
    } elseif ($name === '') {
        $alert = ['type' => 'error', 'title' => 'Gagal', 'text' => 'Nama produk wajib diisi.'];
    } elseif ($package_error !== null) {
        $alert = ['type' => 'error', 'title' => 'Gagal', 'text' => $package_error];
    } else {
        $min_reseller = min(array_column($packages, 'price_reseller'));
        $min_buyer = min(array_column($packages, 'price_buyer'));
        $n = mysqli_real_escape_string($conn, $name);
        $d = mysqli_real_escape_string($conn, $desc);

        try {
            mysqli_begin_transaction($conn);
            $placeUpd = mysqli_real_escape_string($conn, (string)($_POST['manual_placement'] ?? 'botwa'));
            mysqli_query($conn, "UPDATE services SET name='$n', description='$d', price_reseller='$min_reseller', price_buyer='$min_buyer', price_jual='$min_buyer', stock='$stock', manual_placement='$placeUpd' WHERE id='$id' AND order_type='manual'");
            admin_manual_save_packages($id, $packages);
            mysqli_commit($conn);

            $removed = admin_manual_delete_images($id, (array)($_POST['delete_image_ids'] ?? []));
            $remaining = (int)mysqli_fetch_assoc(mysqli_query($conn, "SELECT COUNT(*) AS c FROM service_images WHERE service_id='$id'"))['c'];
            list($saved, $skipped) = admin_manual_upload_images($id, $remaining);

            ark_log_audit('admin', 'admin', 'manual', 'update', 'Manual #' . $id, [
                'before' => (string)$existing['name'] . ' | stok: ' . (int)$existing['stock'] . ' | harga mulai reseller=' . (string)$existing['price_reseller'] . ', buyer=' . (string)$existing['price_buyer'],
                'after' => $name . ' | stok: ' . $stock . ' | harga mulai reseller=' . $min_reseller . ', buyer=' . $min_buyer . ' | paket: ' . count($packages),
            ]);

            $text = $name . ' sudah diperbarui dengan ' . count($packages) . ' paket.';
            if ($removed > 0) $text .= ' ' . $removed . ' foto dihapus.';
            if ($saved > 0) $text .= ' ' . $saved . ' foto ditambahkan.';
            if ($skipped > 0) $text .= ' ' . $skipped . ' foto dilewati (maksimal 5 foto per produk).';
            $alert = ['type' => 'success', 'title' => 'Produk manual diupdate', 'text' => $text];
        } catch (Throwable $e) {
            mysqli_rollback($conn);
            error_log('update manual: ' . $e->getMessage());
            $alert = ['type' => 'error', 'title' => 'Gagal', 'text' => 'Produk manual gagal disimpan. Coba lagi.'];
        }
    }
}

if($adminCsrfOk && isset($_POST['delete_manual_product'])) {
    $id = (int)$_POST['manual_id'];
    $oldManual = mysqli_fetch_assoc(mysqli_query($conn, "SELECT name, stock FROM services WHERE id='$id' AND order_type='manual' LIMIT 1"));
    $images = mysqli_query($conn, "SELECT file_path FROM service_images WHERE service_id='$id'");
    while ($images && ($img = mysqli_fetch_assoc($images))) {
        $path = (string)$img['file_path'];
        if (strpos($path, 'assets/manual/') === 0) {
            $full = __DIR__ . '/' . $path;
            if (is_file($full)) @unlink($full);
        }
    }
    mysqli_query($conn, "DELETE FROM service_images WHERE service_id='$id'");
    mysqli_query($conn, "DELETE FROM service_packages WHERE service_id='$id'");
    mysqli_query($conn, "DELETE FROM services WHERE id='$id' AND order_type='manual'");
    ark_log_audit('admin', 'admin', 'manual', 'delete', 'Manual #' . $id, [
        'before' => $oldManual ? ((string)$oldManual['name'] . ' | stok: ' . (int)$oldManual['stock']) : null,
        'after' => null,
    ]);
    $alert = ['type' => 'success', 'title' => 'Produk manual dihapus', 'text' => 'Paket, foto, dan produk manual dihapus. Produk sinkron tidak tersentuh.'];
}

// Reset hanya harga manual produk sinkron. Produk Manual Order tetap aman.
if($adminCsrfOk && isset($_POST['reset_all_prices'])) {
    mysqli_query($conn, "DELETE FROM services WHERE order_type <> 'manual'");
    ark_log_audit('admin', 'admin', 'products', 'reset', 'Semua produk sinkron', ['before' => 'harga manual sinkron', 'after' => 'auto markup']);
    $alert = ['type' => 'success', 'title' => 'Harga sync direset', 'text' => 'Semua harga manual produk sinkron dihapus. Produk Manual Order tetap utuh.'];
}

// ============================================================
// 2.3 KUPON
// ============================================================
if($adminCsrfOk && isset($_POST['add_coupon'])) {
    $rawCode = strtoupper(trim((string)($_POST['code'] ?? '')));
    $code = mysqli_real_escape_string($conn, $rawCode);
    $disc = (int)$_POST['discount_percent']; $max = (double)$_POST['max_discount'];
    $min = (double)$_POST['min_order']; $quota = (int)$_POST['quota'];
    $expRaw = trim((string)($_POST['expired_at'] ?? ''));
    $exp = mysqli_real_escape_string($conn, $expRaw);
    try {
        mysqli_query($conn, "INSERT INTO coupons (code, discount_percent, max_discount, min_order, quota, expired_at) VALUES ('$code', '$disc', '$max', '$min', '$quota', '$exp')");
        ark_log_audit('admin', 'admin', 'coupons', 'create', $rawCode, [
            'before' => null,
            'after' => 'diskon=' . $disc . '% | maks diskon=' . $max . ' | min order=' . $min . ' | kuota=' . $quota . ' | kedaluwarsa=' . $expRaw,
        ]);
        $alert = ['type' => 'success', 'title' => 'Kupon dibuat', 'text' => 'Kode ' . $code . ' siap dipakai.'];
    } catch(Throwable $e) {
        $alert = ['type' => 'error', 'title' => 'Gagal', 'text' => 'Kode kupon sudah pernah dipakai. Cari kode lain.'];
    }
}

if($adminCsrfOk && isset($_POST['delete_coupon'])) {
    $id = (int)$_POST['coupon_id'];
    $oldCoupon = mysqli_fetch_assoc(mysqli_query($conn, "SELECT code, discount_percent, quota, expired_at FROM coupons WHERE id='$id' LIMIT 1"));
    mysqli_query($conn, "DELETE FROM coupons WHERE id='$id'");
    ark_log_audit('admin', 'admin', 'coupons', 'delete', $oldCoupon ? (string)$oldCoupon['code'] : ('Kupon #' . $id), [
        'before' => $oldCoupon ? ('diskon=' . (int)$oldCoupon['discount_percent'] . '% | kuota=' . (int)$oldCoupon['quota'] . ' | kedaluwarsa=' . (string)$oldCoupon['expired_at']) : null,
        'after' => null,
    ]);
    $alert = ['type' => 'success', 'title' => 'Dihapus', 'text' => 'Kupon berhasil dihapus.'];
}

// ============================================================
// 2.4 RESELLER CRUD & PASSWORD RESET
// ============================================================
if($adminCsrfOk && isset($_POST['add_reseller'])) {
    $name = trim(mysqli_real_escape_string($conn, $_POST['name']));
    $username = trim(strtolower(mysqli_real_escape_string($conn, $_POST['username'])));
    $pass = $_POST['password'] ?? '';
    $wa = preg_replace('/\D+/', '', (string)($_POST['whatsapp'] ?? ''));

    if($name !== '' && $username !== '' && $pass !== '') {
        if (!preg_match('/^628[0-9]{7,11}$/', $wa)) {
            $alert = ['type' => 'error', 'title' => 'Nomor WA ditolak', 'text' => 'Nomor WhatsApp wajib diawali 628, bukan 08. Contoh: 628123456789. Perbaiki dulu lalu simpan lagi.'];
        } else {
            $hash = password_hash($pass, PASSWORD_DEFAULT);
            try {
                $sql = "INSERT INTO resellers (name, username, password, whatsapp, status) VALUES ('$name', '$username', '$hash', '$wa', 'active')";
                if(mysqli_query($conn, $sql)) {
                    $rawUsername = strtolower(trim((string)($_POST['username'] ?? '')));
                    $rawName = trim((string)($_POST['name'] ?? ''));
                    ark_log_audit('admin', 'admin', 'resellers', 'create', '@' . $rawUsername, [
                        'before' => null,
                        'after' => 'nama=' . $rawName . ' | WA=' . $wa . ' | status=active | password: [REDACTED]',
                    ]);
                    $alert = ['type' => 'success', 'title' => 'Akun reseller dibuat', 'text' => '@' . $username . ' tersimpan dengan WA ' . ark_format_wa($wa) . ' dan bisa langsung login dengan sesi 7 hari.'];
                }
            } catch(Throwable $e) {
                $alert = ['type' => 'error', 'title' => 'Gagal', 'text' => 'Username reseller sudah terdaftar. Gunakan username lain.'];
            }
        }
    } else {
        $alert = ['type' => 'error', 'title' => 'Gagal', 'text' => 'Nama, username, dan password wajib diisi.'];
    }
}

if($adminCsrfOk && isset($_POST['toggle_reseller_status'])) {
    $r_id = (int)$_POST['reseller_id'];
    $new_status = ($_POST['status'] ?? '') === 'active' ? 'active' : 'inactive';
    $oldReseller = mysqli_fetch_assoc(mysqli_query($conn, "SELECT username, status FROM resellers WHERE id='$r_id' LIMIT 1"));
    if(mysqli_query($conn, "UPDATE resellers SET status='$new_status' WHERE id='$r_id'")) {
        ark_log_audit('admin', 'admin', 'resellers', 'change_status', $oldReseller ? ('@' . $oldReseller['username']) : ('Reseller #' . $r_id), [
            'before' => 'status=' . (string)($oldReseller['status'] ?? 'tidak diketahui'),
            'after' => 'status=' . $new_status,
        ]);
        $alert = ['type' => 'success', 'title' => 'Status berubah', 'text' => 'Status reseller sekarang ' . $new_status . '.'];
    }
}

if($adminCsrfOk && isset($_POST['reset_reseller_password'])) {
    $r_id = (int)$_POST['reseller_id'];
    $new_pass = $_POST['new_password'] ?? '';
    if($new_pass !== '') {
        $hash = password_hash($new_pass, PASSWORD_DEFAULT);
        $oldReseller = mysqli_fetch_assoc(mysqli_query($conn, "SELECT username FROM resellers WHERE id='$r_id' LIMIT 1"));
        mysqli_query($conn, "UPDATE resellers SET password='$hash', remember_selector=NULL, remember_hash=NULL, remember_expires=NULL WHERE id='$r_id'");
        ark_log_audit('admin', 'admin', 'resellers', 'reset_password', $oldReseller ? ('@' . $oldReseller['username']) : ('Reseller #' . $r_id), [
            'before' => 'password: [REDACTED]',
            'after' => 'password: [REDACTED] (direset, sesi persisten dicabut)',
        ]);
        $alert = ['type' => 'success', 'title' => 'Password direset', 'text' => 'Sesi persisten reseller ini ikut dicabut, minta login ulang.'];
    } else {
        $alert = ['type' => 'error', 'title' => 'Gagal', 'text' => 'Password baru tidak boleh kosong.'];
    }
}

// ============================================================
// 3. SETTINGS, MARKUP GANDA, KETENTUAN RESELLER
// ============================================================
if($adminCsrfOk && isset($_POST['save_settings'])) {
    $openPass = trim((string)($_POST['pass'] ?? ''));
    $texts = [
        'nomor_admin'         => $_POST['wa'] ?? '',
        'api_key'             => $_POST['api'] ?? '',
        'web_name'            => $_POST['web_name'] ?? '',
        'markup_reseller'     => $_POST['markup_reseller'] ?? '0',
        'markup_type_reseller'=> $_POST['markup_type_reseller'] ?? 'percent',
        'markup_buyer'        => $_POST['markup_buyer'] ?? '0',
        'markup_type_buyer'   => $_POST['markup_type_buyer'] ?? 'percent',
        'wa_template_reseller_join' => $_POST['wa_template_reseller_join'] ?? '',
        'wa_template_manual_order'  => $_POST['wa_template_manual_order'] ?? '',
    ];
    for ($i = 1; $i <= 4; $i++) {
        $texts['reseller_term_' . $i . '_title'] = $_POST['reseller_term_' . $i . '_title'] ?? '';
        $texts['reseller_term_' . $i . '_body']  = $_POST['reseller_term_' . $i . '_body'] ?? '';
    }

    // Catat perubahan setting untuk audit sebelum disimpan (nilai rahasia disensor).
    $auditBefore = [];
    $auditAfter = [];
    foreach ($texts as $key => $val) {
        $oldVal = (string)ark_setting($key, '');
        $newVal = trim((string)$val);
        if ($oldVal === $newVal) continue;
        if (ark_is_sensitive_key($key)) {
            $auditBefore[] = $key . ': [REDACTED]';
            $auditAfter[] = $key . ': [REDACTED] (diubah)';
        } else {
            $auditBefore[] = $key . ': ' . mb_substr($oldVal, 0, 120);
            $auditAfter[] = $key . ': ' . mb_substr($newVal, 0, 120);
        }
    }

    foreach ($texts as $key => $val) {
        ark_save_setting($key, trim((string)$val));
    }

    // password admin disimpan sebagai hash, bukan teks biasa
    if ($openPass !== '') {
        ark_admin_pass_store(password_hash($openPass, PASSWORD_DEFAULT));
        $auditBefore[] = 'admin_password: [REDACTED]';
        $auditAfter[] = 'admin_password: [REDACTED] (diganti)';
    }

    // Jaga kompatibilitas setting lama (dipakai file cron yang tidak ikut deploy)
    ark_save_setting('profit_markup', (string)($_POST['markup_reseller'] ?? '0'));
    ark_save_setting('markup_type', ($_POST['markup_type_reseller'] ?? 'percent') === 'nominal' ? 'nominal' : 'percent');

    if(isset($_FILES['logo_file']) && $_FILES['logo_file']['error'] == 0) {
        if(!is_dir('assets')) mkdir('assets', 0777, true);
        $ext = strtolower(pathinfo($_FILES['logo_file']['name'], PATHINFO_EXTENSION));
        if(in_array($ext, ['png', 'jpg', 'jpeg', 'gif', 'webp'], true)) {
            $logo_path = 'assets/logo_' . time() . '.' . $ext;
            if(move_uploaded_file($_FILES['logo_file']['tmp_name'], $logo_path)) {
                $oldLogoValue = (string)ark_setting('web_logo', '');
                ark_save_setting('web_logo', $logo_path);
                $auditBefore[] = 'web_logo: ' . mb_substr($oldLogoValue, 0, 120);
                $auditAfter[] = 'web_logo: ' . $logo_path;
            }
        }
    }
    if (!empty($auditBefore) || !empty($auditAfter)) {
        ark_log_audit('admin', 'admin', 'settings', 'update', 'Setting Web', [
            'before' => !empty($auditBefore) ? implode('; ', $auditBefore) : null,
            'after' => !empty($auditAfter) ? implode('; ', $auditAfter) : null,
        ]);
    }
    $alert = ['type' => 'success', 'title' => 'Tersimpan', 'text' => 'Semua setting, markup ganda, dan ketentuan reseller sudah diperbarui.'];
}

// ============================================================
// 3b. LOG SISTEM (detail error API, khusus admin)
// ============================================================
if ($adminCsrfOk && isset($_POST['delete_log'])) {
    $logId = (int)$_POST['delete_log'];
    if ($logId > 0) mysqli_query($conn, "DELETE FROM system_logs WHERE id=$logId LIMIT 1");
    $alert = ['type' => 'success', 'title' => 'Log dihapus', 'text' => 'Satu catatan log sistem sudah dihapus.'];
}
if ($adminCsrfOk && isset($_POST['clear_logs'])) {
    mysqli_query($conn, "DELETE FROM system_logs");
    $alert = ['type' => 'success', 'title' => 'Log dibersihkan', 'text' => 'Semua catatan log sistem dihapus.'];
}
// Query & tampilan seluruh tab logs (5 sub-pill) ada di partial terpisah.

// ============================================================
// 4. DATA DASHBOARD & SEARCH
// ============================================================
$settings = ark_settings(true);

$total_trx = mysqli_fetch_assoc(mysqli_query($conn, "SELECT COUNT(*) as total FROM transactions WHERE status = 'COMPLETED'"))['total'];
$val_web_name = ark_setting('web_name', 'ArkPrem');
$web_logo = ark_setting('web_logo', '');
$favicon = $web_logo ? $web_logo : 'https://cdn-icons-png.flaticon.com/512/3003/3003149.png';
$total_income = mysqli_fetch_assoc(mysqli_query($conn, "SELECT SUM(amount_pay) as total FROM transactions WHERE status = 'COMPLETED'"))['total'] ?? 0;
list($mk_res_type, $mk_res_val) = ark_markup('reseller');
list($mk_buy_type, $mk_buy_val) = ark_markup('buyer');
$search_query = ""; $search_val = "";
if(!empty($_GET['search_order'])) {
    $search_val = mysqli_real_escape_string($conn, $_GET['search_order']);
    $search_query = " AND (t.trx_local LIKE '%$search_val%' OR t.target_wa LIKE '%$search_val%' OR t.inv_order LIKE '%$search_val%' OR t.product_name LIKE '%$search_val%' OR s.name LIKE '%$search_val%') ";
}
$limit = 20; $page = isset($_GET['page']) ? max(1, (int)$_GET['page']) : 1; $start = ($page - 1) * $limit;
$total_rows = mysqli_fetch_assoc(mysqli_query($conn, "SELECT COUNT(*) as total FROM transactions t LEFT JOIN services s ON t.service_id = s.id WHERE 1=1 $search_query"))['total'];
$total_pages = ceil($total_rows / $limit); $start_page = max(1, $page - 2); $end_page = min($total_pages, $start_page + 4);

$res_api = requestAPI('products', []);
$api_products = isset($res_api['success']) && $res_api['success'] ? $res_api['products'] : [];
$api_name_map = [];
foreach ($api_products as $p) { $api_name_map[(int)$p['id']] = $p['name']; }

$res_profile = requestAPI('profile', []);
$premku_saldo = 0;
$premku_user = '-';
if (isset($res_profile['success']) && $res_profile['success']) {
    $premku_saldo = $res_profile['data']['saldo'] ?? 0;
    $premku_user = $res_profile['data']['username'] ?? '-';
}

$service_rows = ark_load_service_overrides();
$manualPlacements = ark_service_registry();
$manual_products = ark_manual_catalog();
$terms_admin = ark_reseller_terms();
$reseller_form_text = ark_setting('wa_template_reseller_join', ARK_RESELLER_FORM_TEMPLATE);
?>
<!DOCTYPE html>
<html lang="id" class="dark">
<head>
    <title>Command Center - <?= htmlspecialchars($val_web_name) ?></title>
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="theme-color" content="#121212">
    <meta name="color-scheme" content="dark">
    <link rel="icon" type="image/png" href="<?= htmlspecialchars($favicon) ?>">
    <script src="https://cdn.tailwindcss.com"></script>
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css" rel="stylesheet">
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
    <style>
        :root {
            color-scheme: dark;
            --canvas: #121212;
            --surface: #1E1E20;
            --surface-2: #27272A;
            --line: #323236;
            --line-strong: #3F3F46;
            --ink: #FFFFFF;
            --muted: #A1A1AA;
            --muted-2: #9A9AA3;
            --accent: #0E9594;
            --accent-strong: #0B7B7A;
            --accent-ink: #FFFFFF;
        }
        html { background: var(--canvas); }
        body { font-family: 'Plus Jakarta Sans', sans-serif; background-color: var(--canvas); color: var(--ink); overflow-x: clip; }
        * { scrollbar-width: thin; scrollbar-color: #3F3F46 var(--canvas); }
        .brutal-border { border: 1px solid var(--line); }
        .shadow-brutal { box-shadow: 0 18px 40px -30px rgba(0, 0, 0, .95), 0 1px 0 rgba(255, 255, 255, .03) inset; }
        .shadow-brutal-sm { box-shadow: none; }
        .tab-active { background-color: var(--accent-strong) !important; color: var(--accent-ink) !important; border-color: var(--accent-strong) !important; }
        input, select, textarea { background-color: #27272A; color: var(--ink); }
        input[type="text"], input[type="number"], input[type="password"], input[type="date"], select, textarea {
            border-width: 1px !important;
            border-style: solid !important;
            border-color: #3F3F46 !important;
            border-radius: 12px;
        }
        input::placeholder, textarea::placeholder { color: #9A9AA3; }
        input:focus, select:focus, textarea:focus { outline: 2px solid rgba(14, 149, 148, .55); outline-offset: 1px; border-color: var(--accent) !important; }
        .status-select { border: 1px solid #3F3F46; border-radius: 12px; background: #27272A; color: #E4E4E7; font-weight: 800; cursor: pointer; }
        .status-select.st-wait { background: #27272A; color: #D4D4D8; border-color: #3F3F46; }
        .status-select.st-paid { background: #3F3512; color: #FACC15; border-color: #713F12; }
        .status-select.st-processing { background: #172554; color: #93C5FD; border-color: #1E3A8A; }
        .status-select.st-completed { background: #10312A; color: #5EEAD4; border-color: #115E59; }
        .status-select.st-failed { background: #3A1B1B; color: #FF9B86; border-color: #7F2C22; }
        /* Track progres mingguan: warna tetap kontras walau baris sedang di-hover */
        .week-track { height: 10px; background: #121212; border: 1px solid #52525B; border-radius: 6px; overflow: hidden; }
        .week-fill { height: 100%; border-radius: 5px; }
        #orderSearch, #orderSearch:focus { border: 0 !important; border-radius: 0 !important; background: transparent !important; box-shadow: none !important; outline: none !important; }
        button { border-radius: 12px; }
        select, input:not([type="file"]), textarea { border-radius: 12px; }
        div[class*="bg-[#1E1E20]"], div[class*="overflow-x-auto"] { border-radius: 16px; }
        a[class*="bg-[#0B7B7A]"], a[class*="bg-[#C9411F]"], a[class*="bg-[#1E1E20]"] { border-radius: 12px; }
        button:focus-visible, a:focus-visible { outline: 2px solid var(--accent); outline-offset: 2px; }
        .no-scrollbar::-webkit-scrollbar { display: none; }
        .no-scrollbar { -ms-overflow-style: none; scrollbar-width: none; }
        label, button, a, select, summary { cursor: pointer; }
        input[type="text"], input[type="number"], input[type="password"], input[type="date"], input[type="file"], textarea { cursor: text; }
        input[type="file"] { color: var(--muted); font-size: 12.5px; }
        input[type="file"]::file-selector-button {
            margin-right: 10px; padding: 8px 12px; border-radius: 10px;
            border: 1px solid var(--accent-strong); background: var(--accent-strong);
            color: var(--accent-ink); font-weight: 700; font-family: inherit; cursor: pointer;
        }
        input[type="file"]::file-selector-button:hover { background: #096A69; }
        select, option { color: var(--ink); }
        option { background: var(--surface-2); }

        /* Tabel jadi kartu bertumpuk di layar sempit: tidak ada tabel 1000px yang dipaksa scroll */
        @media (max-width: 1023px) {
            /* Skala teks mobile: label terkecil naik supaya tetap terbaca di layar HP */
            .text-\[9px\] { font-size: 11px !important; line-height: 1.3 !important; }
            .text-\[10px\] { font-size: 11.5px !important; line-height: 1.4 !important; }
            .text-\[11px\] { font-size: 12.5px !important; line-height: 1.45 !important; }
            .text-xs { font-size: 13px !important; line-height: 1.45 !important; }
            header a, header button { min-height: 44px; }
            .tab-content button, .tab-content select { min-height: 44px; }

            .rtable { min-width: 0 !important; width: 100%; }
            .rtable thead { display: none; }
            .rtable tbody tr { display: grid; grid-template-columns: 1fr 1fr; gap: 10px 14px; padding: 13px; border-bottom: 1px solid #27272A; }
            .rtable tbody tr:last-child { border-bottom: 0; }
            .rtable tbody td { display: block; padding: 0; border: 0 !important; text-align: left !important; min-width: 0; overflow-wrap: anywhere; word-break: break-word; }
            .rtable tbody td::before { content: attr(data-label); display: block; font-size: 9.5px; font-weight: 800; letter-spacing: .06em; text-transform: uppercase; color: var(--muted-2); margin-bottom: 3px; }
            .rtable tbody td[data-label=""]::before { display: none; }
            .rtable tbody td[colspan] { display: block; grid-column: 1 / -1; }
            .rtable tbody td[colspan]::before { display: none; }
            .rtable tbody td > form { width: 100%; }
            .rtable tbody td select { width: 100%; min-height: 44px; }
            .rtable tbody td button, .rtable tbody td > a { min-height: 42px; min-width: 42px; }

            /* Kartu pesanan: pasangan field pendek duduk sebaris supaya kartu tidak memanjang */
            .rtable tbody td[data-label="Waktu & ID Pesanan"],
            .rtable tbody td[data-label="Produk"] { grid-column: 1 / -1; }
        }
    </style>
</head>
<body class="min-h-screen">

    <header class="sticky top-0 z-40 bg-[#121212]/95 backdrop-blur-md border-b border-[#323236]">
        <div class="max-w-[1400px] mx-auto px-4 sm:px-6 h-16 flex items-center justify-between gap-3">
            <div class="flex items-center gap-2.5 min-w-0">
                <?php if($web_logo): ?><img src="<?= htmlspecialchars($web_logo) ?>" alt="Logo" width="32" height="32" class="h-8 w-auto object-contain" onerror="this.style.display='none'"><?php endif; ?>
                <span class="font-extrabold tracking-tight text-base sm:text-lg truncate">Command Center</span>
                <span class="hidden md:inline-flex items-center gap-1.5 px-2.5 py-1 rounded-lg bg-[#1E1E20] border border-[#323236] text-[11px] font-semibold text-[#A1A1AA]">
                    <i class="fa-solid fa-lock text-[10px] text-[#0E9594]"></i> Sesi admin
                </span>
            </div>
            <div class="flex items-center gap-2 sm:gap-3 shrink-0">
                <a href="index.php" target="_blank" rel="noopener" class="inline-flex items-center gap-1.5 px-3 py-2 rounded-lg bg-[#1E1E20] hover:bg-[#27272A] border border-[#323236] hover:border-white/40 text-white text-xs font-semibold transition-colors">
                    <i class="fa-solid fa-store text-xs"></i> <span class="hidden md:inline">Cek Web</span>
                </a>
                <a href="admin_arbakti.php" class="inline-flex items-center gap-1.5 px-3 py-2 rounded-lg bg-[#0E9594]/10 hover:bg-[#0E9594]/20 border border-[#0E9594]/30 text-[#5EEAD4] text-xs font-bold transition-colors">
                    <i class="fa-solid fa-plug text-xs"></i> <span class="hidden md:inline">Arbakti</span>
                </a>
                <form method="post" action="logout.php" class="inline m-0">
                    <input type="hidden" name="csrf" value="<?= htmlspecialchars(ark_logout_csrf()) ?>">
                    <input type="hidden" name="type" value="admin">
                    <button type="submit" class="inline-flex items-center gap-1.5 px-3 py-2 rounded-lg bg-[#C9411F]/10 hover:bg-[#C9411F]/20 text-[#FF9B86] border border-[#ED5535]/20 text-xs font-bold transition-colors">
                        <i class="fa-solid fa-power-off text-xs"></i> <span class="hidden md:inline">Keluar</span>
                    </button>
                </form>
            </div>
        </div>
    </header>

    <div class="max-w-[1400px] mx-auto p-3.5 md:p-8">
        <div class="grid grid-cols-1 sm:grid-cols-3 gap-2.5 md:gap-6 mb-5 md:mb-8">
<div class="bg-[#1E1E20] border border-[#323236] p-3.5 md:p-5 flex flex-col gap-1">
                <p class="font-bold text-[10px] tracking-wide text-[#A1A1AA]">Transaksi Sukses</p>
                <h2 class="text-lg md:text-2xl font-bold leading-tight"><?= number_format((float)$total_trx) ?></h2>
                <p class="text-[10px] font-bold text-[#9A9AA3]">Status COMPLETED</p>
            </div>
            <div class="bg-[#1E1E20] border border-[#0E9594]/40 p-3.5 md:p-5 flex flex-col gap-1">
                <p class="font-bold text-[10px] tracking-wide text-[#5EEAD4]">Status API Premku</p>
                <div class="border border-[#115E59] bg-[#121212] text-[#5EEAD4] inline-flex items-center gap-1.5 self-start px-2 py-0.5 font-bold text-xs leading-snug">
                    <i class="fa-solid fa-satellite-dish" aria-hidden="true"></i> <?= !empty($api_products) ? 'Terhubung' : 'Tidak Merespons' ?>
                </div>
                <p class="text-[10px] font-bold text-[#A1A1AA]"><?= count($api_products) ?> produk terbaca</p>
            </div>
            <div class="bg-[#1E1E20] border border-[#323236] p-3.5 md:p-5 flex flex-col gap-1">
                <p class="font-bold text-[10px] tracking-wide text-[#A1A1AA]">Saldo Premku</p>
                <h2 class="text-lg md:text-2xl font-bold leading-tight">Rp <?= number_format((float)$premku_saldo, 0, ',', '.') ?></h2>
                <p class="text-[10px] font-bold text-[#9A9AA3]">Akun: <?= htmlspecialchars($premku_user) ?></p>
            </div>
        </div>

        <a href="admin_arbakti.php" class="flex items-center gap-3 mb-5 md:mb-8 px-3.5 md:px-4 py-3 bg-[#1E1E20] border border-[#0E9594]/35 hover:border-[#0E9594]/70 hover:bg-[#232326] transition-colors">
            <span class="w-9 h-9 shrink-0 bg-[#0E9594]/15 border border-[#0E9594]/35 flex items-center justify-center text-[#5EEAD4]"><i class="fa-solid fa-plug-circle-bolt text-sm" aria-hidden="true"></i></span>
            <span class="min-w-0 flex-1">
                <span class="block text-[12.5px] font-bold text-white leading-tight">Integrasi Arbakti</span>
                <span class="block text-[11px] text-[#9A9AA3] leading-snug mt-0.5">Kunci API, saldo, dan sinkron katalog top up</span>
            </span>
            <span class="shrink-0 text-[#5EEAD4] text-[11.5px] font-bold flex items-center gap-1.5"><span class="hidden sm:inline">Buka</span> <i class="fa-solid fa-arrow-right text-[10px]" aria-hidden="true"></i></span>
        </a>

        <div class="mb-5 md:mb-8 overflow-x-auto no-scrollbar -mx-3.5 md:mx-0" role="tablist" aria-label="Bagian Command Center">
            <div class="flex md:flex-wrap gap-2 px-3.5 py-3 md:px-0 md:py-0 min-w-max md:min-w-0">
                <button type="button" role="tab" onclick="switchTab('orders')" id="tab-orders" aria-selected="false" class="tab-btn shrink-0 px-3.5 sm:px-6 py-2 bg-[#1E1E20] brutal-border font-bold text-xs sm:text-sm whitespace-nowrap shadow-brutal-sm transition-colors">Orders</button>
                <button type="button" role="tab" onclick="switchTab('resellers')" id="tab-resellers" aria-selected="false" class="tab-btn shrink-0 px-3.5 sm:px-6 py-2 bg-[#1E1E20] brutal-border font-bold text-xs sm:text-sm whitespace-nowrap shadow-brutal-sm transition-colors">Manajemen Reseller</button>
                <button type="button" role="tab" onclick="switchTab('products')" id="tab-products" aria-selected="false" class="tab-btn shrink-0 px-3.5 sm:px-6 py-2 bg-[#1E1E20] brutal-border font-bold text-xs sm:text-sm whitespace-nowrap shadow-brutal-sm transition-colors">Produk Harga</button>
                <button type="button" role="tab" onclick="switchTab('manual')" id="tab-manual" aria-selected="false" class="tab-btn shrink-0 px-3.5 sm:px-6 py-2 bg-[#1E1E20] brutal-border font-bold text-xs sm:text-sm whitespace-nowrap shadow-brutal-sm transition-colors">Produk Manual</button>
                <button type="button" role="tab" onclick="switchTab('coupons')" id="tab-coupons" aria-selected="false" class="tab-btn shrink-0 px-3.5 sm:px-6 py-2 bg-[#1E1E20] brutal-border font-bold text-xs sm:text-sm whitespace-nowrap shadow-brutal-sm transition-colors">Voucher Kupon</button>
                <button type="button" role="tab" onclick="switchTab('settings')" id="tab-settings" aria-selected="false" class="tab-btn shrink-0 px-3.5 sm:px-6 py-2 bg-[#1E1E20] brutal-border font-bold text-xs sm:text-sm whitespace-nowrap shadow-brutal-sm transition-colors">Setting Web</button>
                <button type="button" role="tab" onclick="switchTab('logs')" id="tab-logs" aria-selected="false" class="tab-btn shrink-0 px-3.5 sm:px-6 py-2 bg-[#1E1E20] brutal-border font-bold text-xs sm:text-sm whitespace-nowrap shadow-brutal-sm transition-colors">Log Sistem</button>
                <button type="button" role="tab" onclick="switchTab('wallet')" id="tab-wallet" aria-selected="false" class="tab-btn shrink-0 px-3.5 sm:px-6 py-2 bg-[#1E1E20] brutal-border font-bold text-xs sm:text-sm whitespace-nowrap shadow-brutal-sm transition-colors">Deposit Reseller</button>
            </div>
        </div>

        <!-- ================= ORDERS ================= -->
        <div id="orders" class="tab-content hidden" role="tabpanel" aria-labelledby="tab-orders">
            <div class="mb-4 md:mb-6 flex">
                <form method="GET" action="" class="flex w-full md:w-2/3 rounded-xl overflow-hidden border border-[#323236] bg-[#27272A]">
                    <input type="hidden" name="tab" value="orders">
                    <label for="orderSearch" class="sr-only">Cari order</label>
                    <input id="orderSearch" type="text" name="search_order" value="<?= htmlspecialchars($search_val) ?>" placeholder="Cari ID, WA, atau produk..."
                           class="w-full py-2.5 md:py-3 px-3.5 md:px-4 font-medium text-sm outline-none border-0 bg-transparent min-w-0">
                    <button type="submit" aria-label="Cari pesanan" class="rounded-none bg-[#0B7B7A] hover:bg-[#096A69] text-[#FFFFFF] px-4 md:px-5 font-bold transition-colors shrink-0"><i class="fa-solid fa-search" aria-hidden="true"></i></button>
                    <?php if($search_val): ?>
                        <a href="?tab=orders" class="rounded-none bg-[#C9411F] hover:bg-[#AE3719] text-[#FFFFFF] px-3.5 md:px-4 flex items-center justify-center font-bold transition-colors shrink-0" aria-label="Reset pencarian"><i class="fa-solid fa-times" aria-hidden="true"></i></a>
                    <?php endif; ?>
                </form>
            </div>

            <div class="bg-[#1E1E20] border border-[#323236] overflow-x-auto">
                <table class="rtable w-full text-left font-bold min-w-[1000px]">
                    <caption class="sr-only">Daftar pesanan ArkPrem</caption>
                    <thead class="bg-[#27272A] text-[#E4E4E7] text-[10px] tracking-wide border-b border-[#323236]">
                        <tr>
                            <th scope="col" class="px-5 py-3">Waktu & ID Pesanan</th>
                            <th scope="col" class="px-5 py-3">Pembeli</th>
                            <th scope="col" class="px-5 py-3">WA Pembeli</th>
                            <th scope="col" class="px-5 py-3">Produk</th>
                            <th scope="col" class="px-5 py-3">Total Bayar</th>
                            <th scope="col" class="px-5 py-3">Status & Aksi</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-[#27272A] text-sm">
                        <?php
                        $q_trx = mysqli_query($conn, "SELECT t.*,
                                COALESCE(NULLIF(t.product_name, ''), s.name) AS snap_name,
                                s.name AS service_name,
                                r.username AS reseller_username,
                                r.name AS reseller_name
                            FROM transactions t
                            LEFT JOIN services s ON t.service_id = s.id
                            LEFT JOIN resellers r ON t.reseller_id = r.id
                            WHERE 1=1 $search_query
                            ORDER BY t.id DESC LIMIT $start, $limit");
                        if($q_trx && mysqli_num_rows($q_trx) > 0):
                            while($r = mysqli_fetch_assoc($q_trx)):
                                switch($r['status']) {
                                    case 'COMPLETED': $st_bg = 'st-completed'; break;
                                    case 'FAILED': $st_bg = 'st-failed'; break;
                                    case 'PROCESSING': $st_bg = 'st-processing'; break;
                                    case 'PAID': $st_bg = 'st-paid'; break;
                                    default: $st_bg = 'st-wait'; break;
                                }
                                $is_buyer = ($r['role_type'] ?? 'reseller') === 'buyer' || empty($r['reseller_id']);
                                $prod_label = trim((string)$r['snap_name']);
                                if ($prod_label === '') $prod_label = $api_name_map[(int)$r['service_id']] ?? '';
                                if ($prod_label === '') $prod_label = 'Produk #' . (int)$r['service_id'];
                                $package_label = trim((string)($r['package_name'] ?? ''));
                                $order_source_label = ($r['order_source'] ?? '') === 'web' ? 'Web' : ((($r['order_source'] ?? '') === 'api') ? 'API' : '');
                                $payment_method_label = ($r['payment_method'] ?? '') === 'wallet' ? 'Saldo Deposit' : ((($r['payment_method'] ?? '') === 'qris') ? 'QRIS' : '');
                        ?>
                        <tr class="hover:bg-[#27272A] cursor-pointer transition-colors" onclick="openAdminInvoice('<?= htmlspecialchars((string)$r['trx_local'], ENT_QUOTES) ?>', <?= !empty($r['arb_source']) ? 'true' : 'false' ?>, event)">
                            <td class="px-5 py-4">
                                <div class="mb-1 text-[11px] text-[#A1A1AA]"><?= date('d M Y, H:i', strtotime($r['created_at'])) ?></div>
                                <div class="text-[11px] font-bold text-[#5EEAD4] hover:underline">#<?= htmlspecialchars($r['trx_local']) ?></div>
                                <?php if(!empty($r['inv_order'])): ?><div class="text-[10px] text-[#93C5FD] font-bold mt-0.5">Provider: <?= htmlspecialchars($r['inv_order']) ?></div><?php endif; ?>
                            </td>
                            <td class="px-5 py-4">
                                <?php if($is_buyer): ?>
                                    <span class="inline-block bg-[#C9411F]/15 text-[#FF9B86] border border-[#7F2C22] px-2 py-0.5 text-[10px] font-bold">Buyer</span>
                                    <div class="text-[10px] text-[#A1A1AA] font-bold mt-1">Pembeli umum</div>
                                <?php else: ?>
                                    <span class="inline-block bg-[#0B7B7A]/15 text-[#5EEAD4] border border-[#115E59] px-2 py-0.5 text-[10px] font-bold">Reseller</span>
                                    <div class="text-[11px] font-bold mt-1">@<?= htmlspecialchars((string)$r['reseller_username']) ?></div>
                                    <div class="text-[10px] text-[#A1A1AA] font-bold"><?= htmlspecialchars((string)$r['reseller_name']) ?></div>
                                <?php endif; ?>
                            </td>
                            <td class="px-5 py-4 font-bold text-xs" onclick="event.stopPropagation()"><a href="https://wa.me/<?= htmlspecialchars(ark_wa_digits($r['target_wa'])) ?>" target="_blank" rel="noopener" class="text-[#5EEAD4] hover:underline"><i class="fa-brands fa-whatsapp"></i> <?= htmlspecialchars($r['target_wa']) ?></a></td>
                            <td class="px-5 py-4">
                                <div class="text-xs font-bold leading-snug"><?= htmlspecialchars($prod_label) ?> (x<?= (int)($r['qty'] ?? 1) ?>)</div>
                                <div class="text-[10px] text-[#A1A1AA] font-bold mt-1 flex items-center gap-2">
                                    <span>ID <?= (int)$r['service_id'] ?></span>
                                    <span class="px-1.5 py-0.5 border border-[#323236] text-[9px]"><?= (($r['order_kind'] ?? 'automatic') === 'manual') ? 'Manual' : 'Automatic' ?></span>
                                    <?php if ($order_source_label !== ''): ?><span class="px-1.5 py-0.5 border border-[#323236] text-[9px]">Sumber: <?= htmlspecialchars($order_source_label) ?></span><?php endif; ?>
                                    <?php if ($payment_method_label !== ''): ?><span class="px-1.5 py-0.5 border border-[#0E9594]/40 text-[#5EEAD4] text-[9px]">Bayar: <?= htmlspecialchars($payment_method_label) ?></span><?php endif; ?>
                                    <?php if($package_label !== '' && strcasecmp($package_label, $prod_label) !== 0): ?>
                                    <span><?= htmlspecialchars($package_label) ?></span>
                                    <?php endif; ?>
                                </div>
                            </td>
                            <td class="px-5 py-4 text-base font-bold">Rp <?= number_format((float)$r['amount_pay'], 0, ',', '.') ?></td>
                            <td class="px-5 py-4">
                                <form method="post" action="?tab=orders" class="m-0" onclick="event.stopPropagation()">
                                    <input type="hidden" name="csrf" value="<?= htmlspecialchars($_SESSION['admin_csrf']) ?>">
                                    <input type="hidden" name="update_trx_status" value="1">
                                    <input type="hidden" name="trx_id" value="<?= (int)$r['id'] ?>">
                                    <label class="sr-only" for="status-<?= (int)$r['id'] ?>">Status transaksi</label>
                                    <select id="status-<?= (int)$r['id'] ?>" name="status" onchange="this.form.submit()" class="status-select <?= $st_bg ?> outline-none font-bold text-[11px] px-2 py-1">
                                        <option value="WAITING" <?= $r['status'] == 'WAITING' ? 'selected' : '' ?>>WAITING</option>
                                        <option value="PAID" <?= $r['status'] == 'PAID' ? 'selected' : '' ?>>PAID</option>
                                        <option value="PROCESSING" <?= $r['status'] == 'PROCESSING' ? 'selected' : '' ?>>PROCESSING</option>
                                        <option value="COMPLETED" <?= $r['status'] == 'COMPLETED' ? 'selected' : '' ?>>COMPLETED</option>
                                        <option value="FAILED" <?= $r['status'] == 'FAILED' ? 'selected' : '' ?>>FAILED</option>
                                    </select>
                                </form>
                            </td>
                        </tr>
                        <?php endwhile; else: ?>
                        <tr><td colspan="6" class="px-5 py-10 text-center">
                            <p class="uppercase font-bold text-sm">Belum ada pesanan yang cocok</p>
                            <p class="text-[11px] text-[#A1A1AA] font-bold mt-1"><?= $search_val ? 'Coba kata kunci lain atau reset pencarian.' : 'Pesanan baru akan muncul di sini setelah buyer melakukan checkout.' ?></p>
                        </td></tr>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
            <?php if($total_pages > 1): ?>
            <nav class="mt-6 flex gap-2 justify-center" aria-label="Navigasi halaman pesanan">
                <a href="?page=<?= max(1, $page - 1) ?>&tab=orders<?= $search_val ? '&search_order=' . urlencode($search_val) : '' ?>" class="px-3 py-1 bg-[#1E1E20] brutal-border font-bold" aria-label="Halaman sebelumnya">&lt;</a>
                <?php for($i=$start_page; $i<=$end_page; $i++): ?>
                    <a href="?page=<?= $i ?>&tab=orders<?= $search_val ? '&search_order=' . urlencode($search_val) : '' ?>" class="px-3 py-1 <?= $page == $i ? 'bg-[#0B7B7A] text-[#FFFFFF]' : 'bg-[#1E1E20]' ?> brutal-border font-bold"><?= $i ?></a>
                <?php endfor; ?>
                <a href="?page=<?= min($total_pages, $page + 1) ?>&tab=orders<?= $search_val ? '&search_order=' . urlencode($search_val) : '' ?>" class="px-3 py-1 bg-[#1E1E20] brutal-border font-bold" aria-label="Halaman berikutnya">&gt;</a>
            </nav>
            <?php endif; ?>
        </div>

        <!-- ================= RESELLERS ================= -->
        <div id="resellers" class="tab-content hidden" role="tabpanel" aria-labelledby="tab-resellers">
            <div class="flex flex-col sm:flex-row sm:items-end sm:justify-between gap-3 mb-5">
                <div>
                    <h2 class="text-lg font-bold tracking-tight">Manajemen Reseller</h2>
                    <p class="text-[11px] font-bold text-[#A1A1AA] mt-1">Calon reseller menghubungi WhatsApp? Salin format pendaftaran ini lalu kirim.</p>
                </div>
                <button type="button" onclick="copyResellerForm()"
                        class="inline-flex items-center justify-center gap-2 px-4 py-2.5 bg-[#0B7B7A] text-[#FFFFFF] font-bold text-[11px] shrink-0">
                    <i class="fa-regular fa-copy"></i> Salin Form Pendaftaran
                </button>
            </div>
            <?php
            $reseller_stats = [];
            $q_res = mysqli_query($conn, "SELECT r.*,
                COUNT(t.id) AS total_orders,
                SUM(CASE WHEN t.status = 'COMPLETED' THEN 1 ELSE 0 END) AS completed_orders,
                SUM(CASE WHEN t.status = 'COMPLETED' THEN t.amount_pay ELSE 0 END) AS total_spent
                FROM resellers r
                LEFT JOIN transactions t ON r.id = t.reseller_id
                GROUP BY r.id
                ORDER BY completed_orders DESC, total_orders DESC, r.id DESC");
            if ($q_res) {
                while ($rr = mysqli_fetch_assoc($q_res)) {
                    $reseller_stats[] = $rr;
                }
            }

            ?>
            <div class="grid grid-cols-1 xl:grid-cols-3 gap-6">
                <div class="xl:col-span-1 bg-[#1E1E20] border border-[#323236] p-6 self-start">
                    <h2 class="text-lg font-bold mb-4 border-b-2 border-[#323236] pb-2"><i class="fa-solid fa-user-plus"></i> Tambah Reseller</h2>
                    <form method="POST" action="?tab=resellers" class="space-y-3">
                        <input type="hidden" name="csrf" value="<?= htmlspecialchars($_SESSION['admin_csrf']) ?>">
                        <div>
                            <label for="res-name" class="text-[10px] font-bold tracking-wide">Nama Lengkap / Konter</label>
                            <input id="res-name" type="text" name="name" required placeholder="Contoh: Budi Cell" class="w-full border border-[#323236] px-3 py-2 font-bold mt-1">
                        </div>
                        <div>
                            <label for="res-username" class="text-[10px] font-bold tracking-wide">Username (huruf kecil / angka)</label>
                            <input id="res-username" type="text" name="username" required placeholder="Contoh: budicell" class="w-full border border-[#323236] px-3 py-2 font-bold mt-1">
                        </div>
                        <div>
                            <label for="res-pass" class="text-[10px] font-bold tracking-wide">Password Awal</label>
                            <input id="res-pass" type="text" name="password" required placeholder="Password login..." class="w-full border border-[#323236] px-3 py-2 font-bold mt-1">
                        </div>
                        <div>
                            <label for="res-wa" class="text-[10px] font-bold tracking-wide">Nomor WhatsApp Reseller</label>
                            <input id="res-wa" type="tel" inputmode="numeric" name="whatsapp" required maxlength="15"
                                   pattern="628[0-9]{7,11}" autocomplete="tel" aria-describedby="res-wa-hint res-wa-error"
                                   placeholder="628123456789"
                                   class="w-full border border-[#323236] px-3 py-2 font-bold mt-1">
                            <p id="res-wa-hint" class="text-[10px] font-bold text-[#9A9AA3] mt-1 leading-relaxed">Wajib diawali 628, bukan 08. Contoh: 628123456789.</p>
                            <p id="res-wa-error" class="text-[10px] font-bold text-[#FF9B86] mt-1 hidden" role="alert">Nomor ditolak. Harus diawali 628, bukan 08.</p>
                        </div>
                        <button id="btn-add-reseller" type="submit" name="add_reseller" class="w-full bg-[#0B7B7A] text-[#FFFFFF] font-bold py-3 mt-2 hover:brightness-110 transition-colors">
                            Buat Akun Reseller
                        </button>
                    </form>

                </div>

                <div class="xl:col-span-2 bg-[#1E1E20] border border-[#323236] rounded-lg overflow-hidden self-start">
                    <div class="bg-[#27272A] text-[#E4E4E7] border-b border-[#323236] p-4 text-[10px] font-bold tracking-wide">
                        <div class="flex items-center justify-between gap-3 mb-3">
                            <span><i class="fa-solid fa-users"></i> Data Reseller</span>
                            <span id="reseller-count"><?= count($reseller_stats) ?> akun</span>
                        </div>
                        <input type="text" id="reseller-search" placeholder="Cari nama, username, atau no WA..." class="w-full border border-[#323236] bg-[#1E1E20] text-[#E4E4E7] px-3 py-2 text-xs font-bold rounded">
                    </div>
                    <div class="overflow-x-auto">
                        <table class="rtable w-full text-left font-bold min-w-[760px]">
                            <caption class="sr-only">Daftar reseller dan statistik penjualan</caption>
                            <thead class="bg-[#27272A] text-[#E4E4E7] text-[9px] tracking-wide border-b border-[#323236]">
                                <tr>
                                    <th scope="col" class="px-4 py-3">Reseller</th>
                                    <th scope="col" class="px-4 py-3">Kontak WA</th>
                                    <th scope="col" class="px-4 py-3 text-center">Total Order</th>
                                    <th scope="col" class="px-4 py-3 text-center">Sukses</th>
                                    <th scope="col" class="px-4 py-3 text-center">Status</th>
                                    <th scope="col" class="px-4 py-3 text-center">Aksi</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-[#27272A] text-sm" id="reseller-tbody">
                                <?php if(!empty($reseller_stats)): ?>
                                    <?php foreach($reseller_stats as $res): ?>
                                        <?php $is_act = ($res['status'] === 'active'); ?>
                                <tr class="reseller-row hover:bg-[#27272A] cursor-pointer transition-colors <?= !$is_act ? 'bg-[#C9411F]/5' : '' ?>" onclick="openResellerDetail(<?= (int)$res['id'] ?>, event)"
                                    data-name="<?= htmlspecialchars($res['name']) ?>"
                                    data-username="<?= htmlspecialchars($res['username']) ?>"
                                    data-wa="<?= htmlspecialchars($res['whatsapp']) ?>">
                                    <td class="px-4 py-3">
                                        <div class="font-bold text-xs"><?= htmlspecialchars($res['name']) ?></div>
                                        <div class="text-[11px] text-[#93C5FD] font-bold">@<?= htmlspecialchars($res['username']) ?></div>
                                        <div class="text-[9px] text-[#9A9AA3] font-medium">Gabung: <?= date('d M Y', strtotime($res['created_at'])) ?></div>
                                    </td>
                                    <td class="px-4 py-3 text-xs">
                                        <a href="https://wa.me/<?= htmlspecialchars(ark_wa_digits($res['whatsapp'])) ?>" target="_blank" rel="noopener" class="text-[#5EEAD4] hover:underline" onclick="event.stopPropagation()">
                                            <i class="fa-brands fa-whatsapp"></i> <?= htmlspecialchars(ark_format_wa($res['whatsapp']) ?: (string)$res['whatsapp']) ?>
                                        </a>
                                    </td>
                                    <td class="px-4 py-3 text-center font-bold text-xs"><?= number_format((float)$res['total_orders']) ?></td>
                                    <td class="px-4 py-3 text-center font-bold text-xs text-[#5EEAD4] border-x-2 border-[#323236]"><?= number_format((float)$res['completed_orders']) ?></td>
                                    <td class="px-4 py-3 text-center">
                                        <span class="px-2 py-0.5 text-[9px] font-bold <?= $is_act ? 'bg-[#0B7B7A] text-[#FFFFFF]' : 'bg-[#C9411F] text-[#FFFFFF]' ?>">
                                            <?= $is_act ? 'Aktif' : 'Nonaktif' ?>
                                        </span>
                                    </td>
                                    <td class="px-4 py-3 text-center">
                                        <div class="flex items-center justify-center gap-1.5" onclick="event.stopPropagation()">
                                            <form method="post" action="?tab=resellers" class="m-0">
                                                <input type="hidden" name="csrf" value="<?= htmlspecialchars($_SESSION['admin_csrf']) ?>">
                                                <input type="hidden" name="toggle_reseller_status" value="1">
                                                <input type="hidden" name="reseller_id" value="<?= (int)$res['id'] ?>">
                                                <input type="hidden" name="status" value="<?= $is_act ? 'inactive' : 'active' ?>">
                                                <button type="submit" title="<?= $is_act ? 'Nonaktifkan akun' : 'Aktifkan akun' ?>"
                                                        class="px-2 py-1 text-[10px] font-bold <?= $is_act ? 'bg-[#27272A]' : 'bg-[#0B7B7A]' ?> text-[#FFFFFF] hover:brightness-110">
                                                    <?= $is_act ? 'Off' : 'On' ?>
                                                </button>
                                            </form>
                                            <button type="button" onclick="promptResetPassword(<?= (int)$res['id'] ?>, '<?= htmlspecialchars($res['username'], ENT_QUOTES) ?>')"
                                                    class="px-2 py-1 bg-[#0B7B7A] text-[#FFFFFF] text-[10px] font-bold hover:brightness-110" title="Reset password">
                                                <i class="fa-solid fa-key"></i>
                                            </button>
                                        </div>
                                    </td>
                                </tr>
                                <?php endforeach; else: ?>
                                <tr><td colspan="6" class="px-4 py-8 text-center font-bold text-[#9A9AA3] text-xs">Belum ada reseller terdaftar.</td></tr>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>

            <form id="formResetPass" method="post" action="?tab=resellers" class="hidden">
                <input type="hidden" name="csrf" value="<?= htmlspecialchars($_SESSION['admin_csrf']) ?>">
                <input type="hidden" name="reset_reseller_password" value="1">
                <input type="hidden" name="reseller_id" id="resetResellerId">
                <input type="hidden" name="new_password" id="resetNewPass">
            </form>
        </div>

        <!-- ================= MANUAL PRODUCTS ================= -->
        <div id="manual" class="tab-content hidden" role="tabpanel" aria-labelledby="tab-manual">
            <div class="bg-[#1E1E20] border border-[#323236] p-6 mb-6">
                <h2 class="text-lg font-bold border-b border-[#323236] pb-2 mb-4"><i class="fa-solid fa-plus"></i> Produk Manual Order</h2>
                <p class="text-[11px] text-[#A1A1AA] mb-4 leading-relaxed">
                    Produk manual tampil di tab Manual Order dan prosesnya diarahkan ke WhatsApp admin. Setiap produk bisa punya beberapa paket dan sampai 5 foto pratinjau. Sinkronisasi Premku tidak menyentuh data ini.
                </p>
                <form method="POST" action="?tab=manual" enctype="multipart/form-data" class="grid grid-cols-1 lg:grid-cols-12 gap-4">
                    <input type="hidden" name="csrf" value="<?= htmlspecialchars($_SESSION['admin_csrf']) ?>">
                    <div class="lg:col-span-6">
                        <label for="mp-name" class="text-[10px] font-bold tracking-wide block mb-1">Nama Produk</label>
                        <input id="mp-name" type="text" name="name" required placeholder="Contoh: Jasa Setup Akun" class="w-full border border-[#323236] px-3 py-2 font-bold">
                    </div>
                    <div class="lg:col-span-2">
                        <label for="mp-stock" class="text-[10px] font-bold tracking-wide block mb-1">Stok</label>
                        <input id="mp-stock" type="number" name="stock" min="0" value="0" class="w-full border border-[#323236] px-3 py-2 font-bold">
                    </div>
                    <div class="lg:col-span-4">
                        <label for="mp-placement" class="text-[10px] font-bold tracking-wide block mb-1">Tampilkan di Halaman Layanan</label>
                        <select id="mp-placement" name="manual_placement" class="w-full border border-[#323236] px-3 py-2 font-bold">
                            <option value="all">Semua Halaman Layanan</option>
                            <?php foreach ($manualPlacements as $pkey => $prow): ?>
                            <option value="<?= htmlspecialchars($pkey) ?>"<?= $pkey === 'botwa' ? ' selected' : '' ?>><?= htmlspecialchars($prow['name']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="lg:col-span-4">
                        <label for="mp-images" class="text-[10px] font-bold tracking-wide block mb-1">Foto Pratinjau (1 sampai 5)</label>
                        <input id="mp-images" type="file" name="manual_images[]" accept="image/*" multiple class="w-full text-xs font-bold">
                        <p class="text-[10px] text-[#9A9AA3] mt-1">JPG, PNG, WEBP, atau GIF. Maksimal 3MB per foto.</p>
                    </div>
                    <div class="lg:col-span-12">
                        <label for="mp-desc" class="text-[10px] font-bold tracking-wide block mb-1">Deskripsi Produk</label>
                        <textarea id="mp-desc" name="description" rows="3" placeholder="Contoh: Akun legal bergaransi, proses pengerjaan 1x24 jam oleh admin." class="w-full border border-[#323236] px-3 py-2 font-bold"></textarea>
                    </div>
                    <div class="lg:col-span-12">
                        <div class="flex items-center justify-between gap-3 mb-2">
                            <label class="text-[10px] font-bold tracking-wide">Daftar Paket</label>
                            <button type="button" onclick="addPackageRow('addPackages')" class="px-3 py-1.5 rounded-lg bg-[#27272A] hover:bg-[#323236] border border-[#323236] text-[11px] font-bold">
                                <i class="fa-solid fa-plus text-[10px]"></i> Tambah Paket
                            </button>
                        </div>
                        <div id="addPackages" class="package-list space-y-2"></div>
                    </div>
                    <div class="lg:col-span-12">
                        <button type="submit" name="add_manual_product" class="w-full bg-[#0B7B7A] hover:bg-[#096A69] text-white font-bold py-3 rounded-xl transition-colors">
                            Tambah Produk Manual
                        </button>
                    </div>
                </form>
            </div>

            <div class="bg-[#1E1E20] border border-[#323236]">
                <div class="bg-[#27272A] text-[#E4E4E7] border-b border-[#323236] p-4 text-[10px] font-bold tracking-wide flex items-center justify-between">
                    <span><i class="fa-solid fa-list-check"></i> Daftar Produk Manual Order</span>
                    <span><?= count($manual_products) ?> produk</span>
                </div>
                <?php if(!empty($manual_products)): ?>
                <div class="divide-y divide-[#323236]">
                    <?php foreach($manual_products as $mp):
                        $mp_id = (int)$mp['id'];
                        $mp_packages = $mp['packages'] ?? [];
                        $mp_images = $mp['images'] ?? [];
                    ?>
                    <form method="POST" action="?tab=manual" enctype="multipart/form-data" class="p-4 sm:p-5 space-y-4">
                        <input type="hidden" name="csrf" value="<?= htmlspecialchars($_SESSION['admin_csrf']) ?>">
                        <input type="hidden" name="manual_id" value="<?= $mp_id ?>">
                        <div class="grid grid-cols-1 md:grid-cols-12 gap-3">
                            <div class="md:col-span-6">
                                <label class="text-[9px] font-bold tracking-wide text-[#A1A1AA] block mb-1">Nama Produk</label>
                                <input type="text" name="name" value="<?= htmlspecialchars($mp['name']) ?>" required class="w-full border border-[#323236] px-2 py-1.5 font-bold text-xs">
                            </div>
                            <div class="md:col-span-2">
                                <label class="text-[9px] font-bold tracking-wide text-[#A1A1AA] block mb-1">Stok</label>
                                <input type="number" name="stock" value="<?= (int)($mp['stock'] ?? 0) ?>" min="0" class="w-full border border-[#323236] px-2 py-1.5 font-bold text-xs">
                            </div>
                            <div class="md:col-span-4">
                                <label class="text-[9px] font-bold tracking-wide text-[#A1A1AA] block mb-1">Tampilkan di Halaman</label>
                                <?php $mpPlace = (string)($mp['manual_placement'] ?? ''); if ($mpPlace === '') $mpPlace = 'botwa'; ?>
                                <select name="manual_placement" class="w-full border border-[#323236] px-2 py-1.5 font-bold text-xs">
                                    <option value="all"<?= $mpPlace === 'all' ? ' selected' : '' ?>>Semua Halaman Layanan</option>
                                    <?php foreach ($manualPlacements as $pkey => $prow): ?>
                                    <option value="<?= htmlspecialchars($pkey) ?>"<?= $mpPlace === $pkey ? ' selected' : '' ?>><?= htmlspecialchars($prow['name']) ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="md:col-span-4">
                                <label class="text-[9px] font-bold tracking-wide text-[#A1A1AA] block mb-1">Tambah Foto (maksimal 5 total)</label>
                                <input type="file" name="manual_images[]" accept="image/*" multiple class="w-full text-[11px] font-bold">
                            </div>
                            <div class="md:col-span-12">
                                <label class="text-[9px] font-bold tracking-wide text-[#A1A1AA] block mb-1">Deskripsi Produk</label>
                                <textarea name="description" rows="2" class="w-full border border-[#323236] px-2 py-1.5 font-bold text-xs"><?= htmlspecialchars((string)($mp['description'] ?? '')) ?></textarea>
                            </div>
                        </div>

                        <div>
                            <div class="flex items-center justify-between gap-3 mb-2">
                                <span class="text-[9px] font-bold tracking-wide text-[#A1A1AA]">Daftar Paket</span>
                                <button type="button" onclick="addPackageRow('packages-<?= $mp_id ?>')" class="px-2.5 py-1 rounded-lg bg-[#27272A] hover:bg-[#323236] border border-[#323236] text-[10px] font-bold">
                                    <i class="fa-solid fa-plus text-[9px]"></i> Tambah Paket
                                </button>
                            </div>
                            <div id="packages-<?= $mp_id ?>" class="package-list space-y-2" data-existing="<?= htmlspecialchars(json_encode(array_values($mp_packages), JSON_UNESCAPED_UNICODE), ENT_QUOTES, 'UTF-8') ?>"></div>
                        </div>

                        <?php if(!empty($mp_images)): ?>
                        <div>
                            <span class="text-[9px] font-bold tracking-wide text-[#A1A1AA] block mb-2">Foto Tersimpan (centang untuk hapus)</span>
                            <div class="flex flex-wrap gap-2">
                                <?php foreach($mp_images as $img): ?>
                                <label class="relative block w-20 h-20 rounded-lg overflow-hidden border border-[#323236] bg-[#121212] cursor-pointer">
                                    <img src="<?= htmlspecialchars($img['file_path']) ?>" alt="Foto produk" width="80" height="80" class="w-full h-full object-cover">
                                    <input type="checkbox" name="delete_image_ids[]" value="<?= (int)$img['id'] ?>" class="absolute top-1.5 left-1.5 w-4 h-4 accent-[#ED5535]" aria-label="Hapus foto ini">
                                </label>
                                <?php endforeach; ?>
                            </div>
                        </div>
                        <?php endif; ?>

                        <div class="flex flex-wrap gap-2 justify-end">
                            <button type="submit" name="update_manual_product" class="bg-[#0B7B7A] hover:bg-[#096A69] text-white px-4 py-2 rounded-xl text-[11px] font-bold transition-colors" title="Simpan perubahan">Simpan Perubahan</button>
                            <button type="submit" name="delete_manual_product" onclick="return confirm('Hapus produk manual ini beserta paket dan fotonya?')" class="bg-[#C9411F] hover:bg-[#D44425] text-white px-3 py-2 rounded-xl text-[11px] font-bold transition-colors" title="Hapus produk">
                                <i class="fa-solid fa-trash"></i>
                            </button>
                        </div>
                    </form>
                    <?php endforeach; ?>
                </div>
                <?php else: ?>
                <div class="p-8 text-center">
                    <p class="text-xs font-bold">Belum ada produk manual</p>
                    <p class="text-[11px] text-[#A1A1AA] font-bold mt-1">Tambahkan lewat form di atas. Produk ini tidak akan terhapus saat sinkronisasi.</p>
                </div>
                <?php endif; ?>
            </div>

        </div>

        <!-- ================= PRODUCTS ================= -->
        <div id="products" class="tab-content hidden" role="tabpanel" aria-labelledby="tab-products">
            <?php
            $manual_price_count = 0;
            foreach ($api_products as $p) {
                $sid = (int)$p['id'];
                if ((float)($service_rows[$sid]['price_reseller'] ?? 0) > 0 || (float)($service_rows[$sid]['price_buyer'] ?? 0) > 0) $manual_price_count++;
            }
            ?>
            <div class="flex flex-col md:flex-row md:items-center md:justify-between gap-3 mb-4">
                <div>
                    <h2 class="text-lg font-bold">Harga Produk Sinkron Premku</h2>
                    <p class="text-[11px] text-[#A1A1AA] font-bold mt-1">
                        Auto Markup Reseller: <?= $mk_res_val ?><?= $mk_res_type === 'nominal' ? ' (Rp)' : '%' ?> &middot;
                        Auto Markup Buyer: <?= $mk_buy_val ?><?= $mk_buy_type === 'nominal' ? ' (Rp)' : '%' ?>
                    </p>
                    <p class="text-[11px] font-bold mt-1 <?= $manual_price_count > 0 ? 'text-[#FF9B86]' : 'text-[#5EEAD4]' ?>">
                        <?php if ($manual_price_count > 0): ?>
                        <?= $manual_price_count ?> produk masih pakai harga manual, jadi tidak ikut Auto Markup. Kosongkan kolom harganya lalu Simpan untuk kembali auto.
                        <?php else: ?>
                        Semua produk ikut Auto Markup otomatis.
                        <?php endif; ?>
                    </p>
                </div>
                <form method="post" action="?tab=products">
                    <input type="hidden" name="csrf" value="<?= htmlspecialchars($_SESSION['admin_csrf']) ?>">
                    <button name="reset_all_prices" onclick="return confirm('Hapus semua harga manual produk sinkron dan kembalikan ke Auto Markup? Produk Manual Order tetap aman.')"
                            class="bg-[#C9411F] text-[#FFFFFF] px-4 py-2.5 font-bold hover:brightness-110 transition-colors text-[11px]">
                        <i class="fa-solid fa-rotate-left"></i> Reset Harga Sync
                    </button>
                </form>
            </div>

            <div class="bg-[#1E1E20] border border-[#323236] overflow-x-auto">
                <div class="p-3 sm:p-4 border-b border-[#323236] flex flex-col sm:flex-row sm:items-center gap-2 sm:gap-3">
                    <div class="relative flex-1">
                        <label for="productFilterInput" class="sr-only">Cari layanan atau ID produk</label>
                        <input id="productFilterInput" type="search" placeholder="Cari nama layanan atau ID produk..." autocomplete="off"
                               class="w-full bg-[#121212] border border-[#323236] px-3 py-2 text-xs font-bold text-white placeholder-[#71717A] focus:outline-none focus:border-[#0E9594]">
                    </div>
                    <span id="productFilterCount" class="text-[11px] font-bold text-[#A1A1AA] shrink-0"><?= count($api_products) ?> produk</span>
                </div>
                <table class="rtable w-full text-left font-bold min-w-[980px]">
                    <caption class="sr-only">Pengaturan harga reseller dan buyer tiap produk Premku</caption>
                    <thead class="bg-[#27272A] text-[#E4E4E7] text-[10px] tracking-wide border-b border-[#323236]">
                        <tr>
                            <th scope="col" class="px-5 py-3">Layanan & ID</th>
                            <th scope="col" class="px-5 py-3 text-center">Stok API</th>
                            <th scope="col" class="px-5 py-3">Modal</th>
                            <th scope="col" class="px-5 py-3">Auto Reseller</th>
                            <th scope="col" class="px-5 py-3">Auto Buyer</th>
                            <th scope="col" class="px-5 py-3">Harga Reseller</th>
                            <th scope="col" class="px-5 py-3">Harga Buyer</th>
                            <th scope="col" class="px-5 py-3 text-center">Aksi</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-[#27272A] text-sm">
                        <?php foreach($api_products as $p):
                            $id = (int)$p['id'];
                            $modal = (double)$p['price'];
                            $custom_res = isset($service_rows[$id]['price_reseller']) && (float)$service_rows[$id]['price_reseller'] > 0 ? (float)$service_rows[$id]['price_reseller'] : '';
                            $custom_buy = isset($service_rows[$id]['price_buyer']) && (float)$service_rows[$id]['price_buyer'] > 0 ? (float)$service_rows[$id]['price_buyer'] : '';
                            // Auto selalu dihitung murni dari modal + markup, harga manual tidak boleh menimpa angka ini
                            $auto_res = ark_auto_price($modal, 'reseller');
                            $auto_buy = ark_markup_on($auto_res, 'buyer');
                            $badge = ($p['status'] == 'available' && $p['stock'] > 0) ? 'bg-[#10312A] text-[#5EEAD4] border-[#115E59]' : 'bg-[#3A1B1B] text-[#FF9B86] border-[#7F2C22]';
                        ?>
                        <tr class="hover:bg-[#27272A] prod-price-row" data-search="<?= htmlspecialchars(strtolower($p['name'] . ' ' . $id)) ?>">
                            <td class="px-5 py-4">
                                <div class="font-bold text-xs leading-snug"><?= htmlspecialchars($p['name']) ?></div>
                                <div class="text-[10px] text-[#A1A1AA]">ID: <?= $id ?> | <?= htmlspecialchars(ucfirst((string)$p['status'])) ?></div>
                            </td>
                            <td class="px-5 py-4 text-center">
                                <span class="px-2 py-1 text-[9px] font-bold <?= $badge ?>"><?= $p['stock'] < 1 ? 'Kosong' : (int)$p['stock'] ?></span>
                            </td>
                            <td class="px-5 py-4 font-bold text-xs">Rp <?= number_format($modal, 0, ',', '.') ?></td>
                            <td class="px-5 py-4 font-bold text-xs text-[#93C5FD]">Rp <?= number_format($auto_res, 0, ',', '.') ?></td>
                            <td class="px-5 py-4 font-bold text-xs text-[#FF9B86]">Rp <?= number_format($auto_buy, 0, ',', '.') ?></td>
                            <td class="px-5 py-4">
                                <label for="pr-<?= $id ?>" class="sr-only">Harga reseller produk <?= $id ?></label>
                                <input id="pr-<?= $id ?>" form="prod-price-<?= $id ?>" type="number" name="price_reseller" value="<?= $custom_res ?>" placeholder="<?= number_format($auto_res, 0, ',', '.') ?>" title="Kosongkan untuk ikut Auto Reseller" class="w-28 border border-[#323236] px-2 py-1.5 text-xs font-bold">
                            </td>
                            <td class="px-5 py-4">
                                <label for="pb-<?= $id ?>" class="sr-only">Harga buyer produk <?= $id ?></label>
                                <input id="pb-<?= $id ?>" form="prod-price-<?= $id ?>" type="number" name="price_buyer" value="<?= $custom_buy ?>" placeholder="<?= number_format($auto_buy, 0, ',', '.') ?>" title="Kosongkan untuk ikut Auto Buyer" class="w-28 border border-[#323236] px-2 py-1.5 text-xs font-bold">
                            </td>
                            <td class="px-5 py-4 text-center">
                                <form id="prod-price-<?= $id ?>" method="post" action="?tab=products" class="inline-flex flex-col items-center gap-1">
                                    <input type="hidden" name="csrf" value="<?= htmlspecialchars($_SESSION['admin_csrf']) ?>">
                                    <input type="hidden" name="id" value="<?= $id ?>">
                                    <button name="save_prices" class="bg-[#0B7B7A] text-[#FFFFFF] px-3 py-1.5 font-bold text-[10px] hover:bg-[#096A69] transition-colors">Simpan</button>
                                    <?php if ($custom_res !== '' || $custom_buy !== ''): ?>
                                    <span class="text-[9px] font-bold text-[#FF9B86]">Manual aktif</span>
                                    <?php endif; ?>
                                </form>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                        <?php if(empty($api_products)): ?>
                        <tr><td colspan="8" class="px-5 py-10 text-center">
                            <p class="text-xs font-bold">Katalog Premku tidak bisa dibaca</p>
                            <p class="text-[11px] text-[#A1A1AA] font-bold mt-1">Cek API key dan koneksi server. Harga manual yang sudah ada tetap tersimpan di database.</p>
                        </td></tr>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>

        <!-- ================= COUPONS ================= -->
        <div id="coupons" class="tab-content hidden" role="tabpanel" aria-labelledby="tab-coupons">
            <div class="grid grid-cols-1 xl:grid-cols-3 gap-6">
                <div class="xl:col-span-1 bg-[#1E1E20] border border-[#323236] p-6 self-start">
                    <h2 class="text-lg font-bold mb-4 border-b-2 border-[#323236] pb-2"><i class="fa-solid fa-ticket"></i> Buat Kupon</h2>
                    <form method="POST" action="?tab=coupons" class="space-y-3">
                        <input type="hidden" name="csrf" value="<?= htmlspecialchars($_SESSION['admin_csrf']) ?>">
                        <div>
                            <label for="cp-code" class="text-[10px] font-bold tracking-wide">Kode Kupon (tanpa spasi)</label>
                            <input id="cp-code" type="text" name="code" required class="w-full border border-[#323236] px-3 py-2 font-bold mt-1">
                        </div>
                        <div class="grid grid-cols-2 gap-3">
                            <div>
                                <label for="cp-disc" class="text-[10px] font-bold tracking-wide">Diskon (%)</label>
                                <input id="cp-disc" type="number" name="discount_percent" required min="1" max="100" class="w-full border border-[#323236] px-3 py-2 font-bold mt-1">
                            </div>
                            <div>
                                <label for="cp-quota" class="text-[10px] font-bold tracking-wide">Kuota</label>
                                <input id="cp-quota" type="number" name="quota" required min="1" class="w-full border border-[#323236] px-3 py-2 font-bold mt-1">
                            </div>
                        </div>
                        <div>
                            <label for="cp-max" class="text-[10px] font-bold tracking-wide">Maks Potongan (Rp)</label>
                            <input id="cp-max" type="number" name="max_discount" required class="w-full border border-[#323236] px-3 py-2 font-bold mt-1">
                        </div>
                        <div>
                            <label for="cp-min" class="text-[10px] font-bold tracking-wide">Min Belanja (Rp)</label>
                            <input id="cp-min" type="number" name="min_order" required class="w-full border border-[#323236] px-3 py-2 font-bold mt-1">
                        </div>
                        <div>
                            <label for="cp-exp" class="text-[10px] font-bold tracking-wide">Expired Date</label>
                            <input id="cp-exp" type="date" name="expired_at" required class="w-full border border-[#323236] px-3 py-2 font-bold mt-1">
                        </div>
                        <button type="submit" name="add_coupon" class="w-full bg-[#0B7B7A] text-[#FFFFFF] font-bold py-3 mt-2 hover:bg-[#096A69] transition-colors">Tambah Kupon</button>
                    </form>
                </div>

                <div class="xl:col-span-2 bg-[#1E1E20] border border-[#323236] self-start overflow-x-auto">
                    <table class="rtable w-full text-left font-bold min-w-[640px]">
                        <caption class="sr-only">Daftar kupon promo</caption>
                        <thead class="bg-[#27272A] text-[#E4E4E7] text-[10px] tracking-wide border-b border-[#323236]">
                            <tr>
                                <th scope="col" class="px-4 py-3">Kode</th>
                                <th scope="col" class="px-4 py-3 text-center">Diskon</th>
                                <th scope="col" class="px-4 py-3">Maks Potongan</th>
                                <th scope="col" class="px-4 py-3 text-center">Sisa Kuota</th>
                                <th scope="col" class="px-4 py-3 text-center">Expired</th>
                                <th scope="col" class="px-4 py-3 text-center">Aksi</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-[#27272A] text-sm">
                            <?php
                            $q_coup = mysqli_query($conn, "SELECT * FROM coupons ORDER BY id DESC");
                            if($q_coup && mysqli_num_rows($q_coup) > 0): while($c = mysqli_fetch_assoc($q_coup)):
                                $is_active = ($c['status'] == 'active' && strtotime($c['expired_at']) >= strtotime('today') && $c['quota'] > 0);
                            ?>
                            <tr class="hover:bg-[#27272A] <?= !$is_active ? 'opacity-50' : '' ?>">
                                <td class="px-4 py-3 font-bold text-[#93C5FD]"><?= htmlspecialchars($c['code']) ?></td>
                                <td class="px-4 py-3 text-center bg-[#0B7B7A]/15 text-[#5EEAD4] border-x border-[#323236] font-bold"><?= (int)$c['discount_percent'] ?>%</td>
                                <td class="px-4 py-3">
                                    <div class="text-xs">Max: Rp <?= number_format((float)$c['max_discount'], 0, ',', '.') ?></div>
                                    <div class="text-[9px] text-[#A1A1AA] mt-0.5">Min: Rp <?= number_format((float)$c['min_order'], 0, ',', '.') ?></div>
                                </td>
                                <td class="px-4 py-3 font-bold text-center"><?= (int)$c['quota'] ?></td>
                                <td class="px-4 py-3 text-xs text-center font-bold text-[#FF9B86]"><?= date('d M Y', strtotime($c['expired_at'])) ?></td>
                                <td class="px-4 py-3 text-center">
                                    <form method="post" action="?tab=coupons" class="m-0">
                                        <input type="hidden" name="csrf" value="<?= htmlspecialchars($_SESSION['admin_csrf']) ?>">
                                        <input type="hidden" name="coupon_id" value="<?= (int)$c['id'] ?>">
                                        <button name="delete_coupon" onclick="return confirm('Hapus kupon ini?')" class="bg-[#C9411F] text-[#FFFFFF] px-3 py-1 font-bold text-[10px] hover:brightness-110">Hapus</button>
                                    </form>
                                </td>
                            </tr>
                            <?php endwhile; else: ?>
                            <tr><td colspan="6" class="px-4 py-8 text-center font-bold text-[#9A9AA3] text-xs">Belum ada kupon.</td></tr>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>

        <!-- ================= SETTINGS ================= -->
        <div id="settings" class="tab-content hidden" role="tabpanel" aria-labelledby="tab-settings">
            <form method="post" action="?tab=settings" enctype="multipart/form-data">
            <input type="hidden" name="csrf" value="<?= htmlspecialchars($_SESSION['admin_csrf']) ?>">
            <div class="grid grid-cols-1 xl:grid-cols-2 gap-6 items-start">
                <div class="bg-[#1E1E20] border border-[#323236] p-6 space-y-5">
                    <h2 class="text-lg font-bold border-b-2 border-[#323236] pb-2">Identitas & Koneksi</h2>

                    <div class="bg-[#121212] border border-[#323236] p-4">
                        <label for="logoFile" class="text-[10px] font-bold tracking-wide block mb-2">Upload Logo / Favicon (.png/svg)</label>
                        <input id="logoFile" type="file" name="logo_file" accept="image/*" class="w-full text-xs font-bold">
                    </div>

                    <div>
                        <label for="webName" class="text-[10px] font-bold tracking-wide block mb-1">Nama Website</label>
                        <input id="webName" type="text" name="web_name" value="<?= htmlspecialchars($val_web_name) ?>" class="w-full border border-[#323236] py-3 px-4 font-bold">
                    </div>
                    <div>
                        <label for="waAdmin" class="text-[10px] font-bold tracking-wide block mb-1">WA Admin (CS)</label>
                        <input id="waAdmin" type="text" name="wa" value="<?= htmlspecialchars(ark_setting('nomor_admin', '')) ?>" class="w-full border border-[#323236] py-3 px-4 font-bold">
                    </div>
                    <div>
                        <label for="adminPass" class="text-[10px] font-bold tracking-wide block mb-1">Password Admin</label>
                        <input id="adminPass" type="password" name="pass" value="" autocomplete="new-password" placeholder="kosongin kalau ga mau ganti" class="w-full border border-[#323236] py-3 px-4 font-bold text-sm">
                    </div>
                    <div>
                        <label for="apiKey" class="text-[10px] font-bold tracking-wide block mb-1">API Key Premku</label>
                        <input id="apiKey" type="text" name="api" value="<?= htmlspecialchars(ark_setting('api_key', '')) ?>" class="w-full border border-[#323236] py-3 px-4 text-xs font-bold">
                    </div>
                </div>

                <div class="space-y-6">
                    <div class="bg-[#1E1E20] border border-[#323236] p-6">
                        <h2 class="text-lg font-bold border-b-2 border-[#323236] pb-2 mb-4">Auto Markup Ganda</h2>
                        <p class="text-[11px] font-bold text-[#A1A1AA] mb-4 leading-relaxed">
                            Harga Reseller dihitung dari modal API. Harga Buyer dihitung dari harga reseller yang aktif, jadi margin buyer selalu di atas harga modal reseller.
                        </p>

                        <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                            <div class="border border-[#0E9594]/40 p-4">
                                <h3 class="text-[11px] font-bold tracking-wide text-[#5EEAD4] mb-3">Auto Markup Reseller</h3>
                                <label for="mkResType" class="text-[10px] font-bold block mb-1">Tipe</label>
                                <select id="mkResType" name="markup_type_reseller" class="w-full border border-[#323236] py-2 px-2 font-bold text-xs mb-3">
                                    <option value="percent" <?= $mk_res_type === 'percent' ? 'selected' : '' ?>>Persen (%)</option>
                                    <option value="nominal" <?= $mk_res_type === 'nominal' ? 'selected' : '' ?>>Nominal (Rp)</option>
                                </select>
                                <label for="mkResVal" class="text-[10px] font-bold block mb-1">Jumlah Markup</label>
                                <input id="mkResVal" type="number" step="any" name="markup_reseller" value="<?= htmlspecialchars((string)$mk_res_val) ?>" class="w-full border border-[#323236] py-2 px-3 font-bold">
                            </div>

                            <div class="border border-[#ED5535]/45 p-4">
                                <h3 class="text-[11px] font-bold tracking-wide text-[#FF9B86] mb-3">Auto Markup Buyer</h3>
                                <label for="mkBuyType" class="text-[10px] font-bold block mb-1">Tipe</label>
                                <select id="mkBuyType" name="markup_type_buyer" class="w-full border border-[#323236] py-2 px-2 font-bold text-xs mb-3">
                                    <option value="percent" <?= $mk_buy_type === 'percent' ? 'selected' : '' ?>>Persen (%)</option>
                                    <option value="nominal" <?= $mk_buy_type === 'nominal' ? 'selected' : '' ?>>Nominal (Rp)</option>
                                </select>
                                <label for="mkBuyVal" class="text-[10px] font-bold block mb-1">Jumlah Markup</label>
                                <input id="mkBuyVal" type="number" step="any" name="markup_buyer" value="<?= htmlspecialchars((string)$mk_buy_val) ?>" class="w-full border border-[#323236] py-2 px-3 font-bold">
                            </div>
                        </div>
                    </div>

                    <div class="bg-[#1E1E20] border border-[#323236] p-6">
                        <h2 class="text-lg font-bold border-b-2 border-[#323236] pb-2 mb-4">Template WhatsApp</h2>
                        <label for="waJoin" class="text-[10px] font-bold block mb-1">Pendaftaran Reseller</label>
                        <textarea id="waJoin" name="wa_template_reseller_join" rows="10" class="w-full border border-[#323236] px-3 py-2 font-bold text-xs mb-4"><?= htmlspecialchars($reseller_form_text) ?></textarea>
                        <label for="waManual" class="text-[10px] font-bold block mb-1">Order Manual (variable: {produk} {paket} {jenis} {qty} {role} {harga} {kupon} {total})</label>
                        <textarea id="waManual" name="wa_template_manual_order" rows="7" class="w-full border border-[#323236] px-3 py-2 font-bold text-xs"><?= htmlspecialchars(ark_setting('wa_template_manual_order', ARK_MANUAL_ORDER_TEMPLATE)) ?></textarea>
                    </div>
                </div>
            </div>

            <div class="bg-[#1E1E20] border border-[#323236] p-6 mt-6">
                <h2 class="text-lg font-bold border-b-2 border-[#323236] pb-2 mb-4">Syarat & Ketentuan Reseller</h2>
                <p class="text-[11px] font-bold text-[#A1A1AA] mb-4 leading-relaxed">Teks ini tampil di halaman Join Reseller. Kosongkan satu poin bila tidak ingin ditampilkan.</p>
                <div class="grid grid-cols-1 lg:grid-cols-2 gap-4">
                    <?php for($i = 1; $i <= 4; $i++): ?>
                    <div class="border border-[#323236] p-4">
                        <label for="term<?= $i ?>Title" class="text-[10px] font-bold tracking-wide block mb-1">Poin <?= $i ?>: Judul</label>
                        <input id="term<?= $i ?>Title" type="text" name="reseller_term_<?= $i ?>_title" value="<?= htmlspecialchars(ark_setting('reseller_term_' . $i . '_title', '')) ?>" class="w-full border border-[#323236] px-3 py-2 font-bold text-xs mb-2">
                        <label for="term<?= $i ?>Body" class="text-[10px] font-bold tracking-wide block mb-1">Isi</label>
                        <textarea id="term<?= $i ?>Body" name="reseller_term_<?= $i ?>_body" rows="4" class="w-full border border-[#323236] px-3 py-2 font-bold text-xs"><?= htmlspecialchars(ark_setting('reseller_term_' . $i . '_body', '')) ?></textarea>
                    </div>
                    <?php endfor; ?>
                </div>
            </div>

            <div class="bg-[#1E1E20] border border-[#323236] p-6 mt-6">
                <h2 class="text-lg font-bold border-b-2 border-[#323236] pb-2 mb-4">Simpan Perubahan</h2>
                <p class="text-[11px] font-bold text-[#A1A1AA] mb-4">Menyimpan sekaligus memperbarui markup reseller, markup buyer, template WhatsApp, dan ketentuan reseller di halaman Join.</p>
                <button name="save_settings" class="w-full bg-[#0B7B7A] text-[#FFFFFF] font-bold py-4 hover:bg-[#096A69] transition-colors tracking-wide">
                    Simpan Semua Setting
                </button>
            </div>

            <div class="bg-[#1E1E20] border border-[#323236] p-6 mt-6">
                <h2 class="text-lg font-bold border-b-2 border-[#323236] pb-2 mb-4">Cron Manual</h2>
                <p class="font-bold text-[11px] mb-2 text-[#A1A1AA]">Kalau server cron nyantol, jalankan dari sini.</p>
                <div class="flex flex-wrap gap-2">
                    <button type="button" onclick="runCron('depo')" class="bg-[#27272A] text-[#FFFFFF] px-3 py-2 font-bold text-[10px] hover:brightness-110 transition-colors">
                        <i class="fa-solid fa-money-bill"></i> Cek Depo
                    </button>
                    <button type="button" onclick="runCron('order')" class="bg-[#0B7B7A] text-[#FFFFFF] px-3 py-2 font-bold text-[10px] hover:brightness-110 transition-colors">
                        <i class="fa-solid fa-truck-fast"></i> Cek Order
                    </button>
                </div>
                <p class="text-[10px] font-bold text-[#9A9AA3] mt-3">Tombol ini hanya memicu skrip cron, tidak mengubah setting apa pun.</p>
            </div>
            </form>
        </div>

        <?php require __DIR__ . '/includes/admin_logs_tab.php'; ?>
        <?php
        if ($walletFlashAlert !== null) $alert = $walletFlashAlert;
        require __DIR__ . '/includes/admin_wallet_tab.php';
        ?>

    </div>

    <?php if($alert): ?>
    <script>
        Swal.fire({
            icon: '<?= $alert['type'] ?>',
            title: '<?= htmlspecialchars($alert['title'], ENT_QUOTES) ?>',
            text: `<?= htmlspecialchars($alert['text'], ENT_QUOTES) ?>`,
            confirmButtonColor: '#0B7B7A',
            customClass: { popup: 'rounded-none' }
        });
    </script>
    <?php endif; ?>

    <script>
        const RESELLER_FORM_TEMPLATE = <?= json_encode($reseller_form_text, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?>;

        function copyResellerForm() {
            const notify = function () {
                Swal.fire({
                    icon: 'success',
                    title: 'Form disalin',
                    text: 'Template pendaftaran reseller siap ditempel di WhatsApp.',
                    toast: true,
                    position: 'top-end',
                    showConfirmButton: false,
                    timer: 2600
                });
            };
            const legacyCopy = function () {
                const area = document.createElement('textarea');
                area.value = RESELLER_FORM_TEMPLATE;
                area.setAttribute('readonly', 'readonly');
                area.style.position = 'fixed';
                area.style.top = '-1000px';
                area.style.opacity = '0';
                document.body.appendChild(area);
                area.select();
                let ok = false;
                try { ok = document.execCommand('copy'); } catch (err) { ok = false; }
                document.body.removeChild(area);
                if (ok) {
                    notify();
                } else {
                    Swal.fire({ icon: 'info', title: 'Salin manual', text: 'Browser menolak clipboard otomatis. Salin teks dari kolom Template WhatsApp di tab Setting Web.', confirmButtonColor: '#0B7B7A' });
                }
            };

            if (navigator.clipboard && window.isSecureContext) {
                navigator.clipboard.writeText(RESELLER_FORM_TEMPLATE).then(notify).catch(legacyCopy);
            } else {
                legacyCopy();
            }
        }

        function packageEsc(value) {
            return String(value === null || value === undefined ? '' : value)
                .replace(/&/g, '&amp;').replace(/"/g, '&quot;')
                .replace(/</g, '&lt;').replace(/>/g, '&gt;');
        }

        function addPackageRow(containerId, data) {
            const list = document.getElementById(containerId);
            if (!list) return;
            const item = data || {};
            const row = document.createElement('div');
            row.className = 'package-row grid grid-cols-1 sm:grid-cols-12 gap-2 items-end';
            row.innerHTML =
                '<label class="sm:col-span-5 block min-w-0">' +
                    '<span class="text-[9px] font-bold tracking-wide text-[#A1A1AA] block mb-1">Nama Paket</span>' +
                    '<input type="text" name="package_name[]" value="' + packageEsc(item.name) + '" placeholder="Contoh: 1 Bulan" class="w-full min-w-0 border border-[#323236] px-2 py-1.5 font-bold text-xs">' +
                '</label>' +
                '<label class="sm:col-span-3 block min-w-0">' +
                    '<span class="text-[9px] font-bold tracking-wide text-[#A1A1AA] block mb-1">Harga Reseller</span>' +
                    '<input type="number" name="package_price_reseller[]" value="' + packageEsc(item.price_reseller) + '" min="0" placeholder="0" class="w-full min-w-0 border border-[#323236] px-2 py-1.5 font-bold text-xs">' +
                '</label>' +
                '<label class="sm:col-span-3 block min-w-0">' +
                    '<span class="text-[9px] font-bold tracking-wide text-[#A1A1AA] block mb-1">Harga Buyer</span>' +
                    '<input type="number" name="package_price_buyer[]" value="' + packageEsc(item.price_buyer) + '" min="0" placeholder="0" class="w-full min-w-0 border border-[#323236] px-2 py-1.5 font-bold text-xs">' +
                '</label>' +
                '<div class="sm:col-span-1">' +
                    '<button type="button" onclick="removePackageRow(this)" title="Hapus paket" aria-label="Hapus paket" class="w-full h-[34px] rounded-lg bg-[#27272A] hover:bg-[#C9411F]/20 border border-[#323236] text-[#FF9B86] flex items-center justify-center">' +
                        '<i class="fa-solid fa-trash text-[10px]"></i>' +
                    '</button>' +
                '</div>';
            list.appendChild(row);
        }

        function removePackageRow(button) {
            const list = button.closest('.package-list');
            if (!list) return;
            if (list.querySelectorAll('.package-row').length <= 1) return;
            const row = button.closest('.package-row');
            if (row) row.remove();
        }

        function initPackageLists() {
            document.querySelectorAll('.package-list').forEach(function (list) {
                let items = [];
                try { items = JSON.parse(list.getAttribute('data-existing') || '[]'); } catch (err) { items = []; }
                if (!Array.isArray(items) || items.length === 0) items = [{ name: '', price_reseller: '', price_buyer: '' }];
                items.forEach(function (item) { addPackageRow(list.id, item); });
            });
            if (document.getElementById('addPackages') && !document.querySelector('#addPackages .package-row')) {
                addPackageRow('addPackages', {});
            }
        }

        function promptResetPassword(resellerId, username) {            Swal.fire({
                title: 'RESET PASSWORD',
                html: `Masukkan password baru untuk reseller <strong>@${username}</strong>:`,
                input: 'text',
                inputPlaceholder: 'Password baru...',
                showCancelButton: true,
                confirmButtonText: 'RESET SEKARANG',
                cancelButtonText: 'BATAL',
                confirmButtonColor: '#0B7B7A',
                cancelButtonColor: '#EF4444',
                inputValidator: (value) => {
                    if (!value) return 'Password baru wajib diisi.';
                    return null;
                }
            }).then((result) => {
                if (result.isConfirmed && result.value) {
                    document.getElementById('resetResellerId').value = resellerId;
                    document.getElementById('resetNewPass').value = result.value;
                    document.getElementById('formResetPass').submit();
                }
            });
        }

        // Live search reseller
        (function () {
            const searchInput = document.getElementById('reseller-search');
            const countDisplay = document.getElementById('reseller-count');
            if (!searchInput) return;

            const rows = Array.from(document.querySelectorAll('.reseller-row'));
            const totalCount = rows.length;

            searchInput.addEventListener('input', function () {
                const query = this.value.toLowerCase().trim();
                let visibleCount = 0;

                rows.forEach(function (row) {
                    const name = (row.dataset.name || '').toLowerCase();
                    const username = (row.dataset.username || '').toLowerCase();
                    const wa = (row.dataset.wa || '').replace(/[^0-9]/g, '');

                    let match = false;

                    // Cocokkan nama
                    if (name.includes(query)) match = true;

                    // Cocokkan username (dengan atau tanpa @)
                    if (username.includes(query) || ('@' + username).includes(query)) match = true;

                    // Cocokkan nomor WA (normalisasi angka saja)
                    if (query.length > 0) {
                        const queryDigits = query.replace(/[^0-9]/g, '');
                        if (queryDigits.length > 0) {
                            // Dukung pencarian 08 atau 628
                            if (wa.includes(queryDigits)) {
                                match = true;
                            } else if (queryDigits.startsWith('08')) {
                                const normalized = '628' + queryDigits.substring(2);
                                if (wa.includes(normalized)) match = true;
                            } else if (queryDigits.startsWith('628')) {
                                const alt08 = '08' + queryDigits.substring(3);
                                if (wa.includes(alt08.replace(/[^0-9]/g, ''))) match = true;
                            }
                        }
                    }

                    if (match) {
                        row.style.display = '';
                        visibleCount++;
                    } else {
                        row.style.display = 'none';
                    }
                });

                countDisplay.textContent = visibleCount + ' akun';
            });
        })();

        async function runCron(type) {
            const url = type === 'depo' ? 'cron_depo.php' : 'cron_ord.php';
            Swal.fire({ title: 'Menjalankan skrip...', allowOutsideClick: false, didOpen: () => { Swal.showLoading(); } });
            try {
                const body = new FormData();
                body.append('csrf', '<?= htmlspecialchars($_SESSION['admin_csrf']) ?>');
                const response = await fetch(url, { method: 'POST', body });
                const text = await response.text();
                let json = null;
                try { json = JSON.parse(text); } catch (e) {}
                if (!response.ok || (json && json.success === false)) {
                    Swal.fire({
                        icon: 'error',
                        title: 'Gagal',
                        text: (json && json.message) ? json.message : 'Perintah cron gagal dijalankan.',
                        confirmButtonColor: '#0B7B7A'
                    });
                    return;
                }
                Swal.fire({
                    icon: 'success',
                    title: 'Berhasil',
                    text: (json && json.message) ? json.message : 'Perintah dieksekusi.',
                    confirmButtonColor: '#0B7B7A'
                }).then(() => window.location.reload());
            } catch (error) {
                Swal.fire({ icon: 'error', title: 'Gagal', text: 'File cron tidak merespons.', confirmButtonColor: '#0B7B7A' });
            }
        }

        function switchTab(tabId) {
            const currentUrl = new URL(window.location);
            if (['logs', 'wallet'].indexOf(tabId) !== -1 && currentUrl.searchParams.get('tab') !== tabId) {
                currentUrl.searchParams.set('tab', tabId);
                if (tabId === 'logs' || tabId === 'wallet') {
                    currentUrl.searchParams.delete('sub');
                    currentUrl.searchParams.delete('range');
                    currentUrl.searchParams.delete('q');
                    currentUrl.searchParams.delete('f');
                    currentUrl.searchParams.delete('pg');
                }
                window.location.assign(currentUrl.toString());
                return;
            }
            document.querySelectorAll('.tab-content').forEach(el => el.classList.add('hidden'));
            document.querySelectorAll('.tab-btn').forEach(btn => {
                btn.classList.remove('tab-active');
                btn.setAttribute('aria-selected', 'false');
            });
            const target = document.getElementById(tabId);
            if (target) target.classList.remove('hidden');
            const activeBtn = document.getElementById('tab-' + tabId);
            if (activeBtn) {
                activeBtn.classList.add('tab-active');
                activeBtn.setAttribute('aria-selected', 'true');
                activeBtn.scrollIntoView({ block: 'nearest', inline: 'center' });
            }
            const url = new URL(window.location);
            url.searchParams.set('tab', tabId);
            window.history.pushState({}, '', url);
        }

        const urlParams = new URLSearchParams(window.location.search);
        switchTab(urlParams.get('tab') || 'orders');
        initPackageLists();

        // Tabel lebar otomatis jadi kartu di layar sempit; label diambil dari header.
        document.querySelectorAll('table.rtable').forEach(function (table) {
            const heads = Array.prototype.map.call(table.querySelectorAll('thead th'), function (th) {
                return th.textContent.trim();
            });
            table.querySelectorAll('tbody tr').forEach(function (row) {
                Array.prototype.forEach.call(row.children, function (cell, index) {
                    if (cell.tagName === 'TD') cell.setAttribute('data-label', heads[index] || '');
                });
            });
        });

        // Nomor WA reseller wajib 628: input 08 ditolak sebelum form terkirim.
        (function () {
            const prodInput = document.getElementById('productFilterInput');
            const prodCount = document.getElementById('productFilterCount');
            if (prodInput) {
                const prodRows = Array.prototype.slice.call(document.querySelectorAll('.prod-price-row'));
                prodInput.addEventListener('input', function () {
                    const term = prodInput.value.trim().toLowerCase();
                    let shown = 0;
                    prodRows.forEach(function (row) {
                        const hay = row.getAttribute('data-search') || '';
                        const match = term === '' || hay.indexOf(term) !== -1;
                        row.style.display = match ? '' : 'none';
                        if (match) shown++;
                    });
                    if (prodCount) prodCount.textContent = shown + ' produk';
                });
            }

            const input = document.getElementById('res-wa');
            const form = input ? input.closest('form') : null;
            const error = document.getElementById('res-wa-error');
            if (!input || !form) return;
            const valid = function (value) { return /^628[0-9]{7,11}$/.test(value); };
            const refresh = function () {
                input.value = input.value.replace(/[^0-9]/g, '');
                const value = input.value;
                const ok = valid(value);
                const empty = value === '';
                if (error) error.classList.toggle('hidden', ok || empty);
                input.style.borderColor = (ok || empty) ? '' : '#C9411F';
                return ok;
            };
            input.addEventListener('input', refresh);
            input.addEventListener('blur', refresh);
            form.addEventListener('submit', function (event) {
                if (!refresh()) {
                    event.preventDefault();
                    input.focus();
                }
            });
        let resellerDetailModal = null;
        window.openResellerDetail = function (id, event) {
            if (event) event.stopPropagation();
            if (!resellerDetailModal) {
                resellerDetailModal = document.createElement('div');
                resellerDetailModal.id = 'resellerDetailModal';
                resellerDetailModal.style.cssText = 'position:fixed;inset:0;z-index:9999;background:rgba(0,0,0,.82);display:flex;align-items:center;justify-content:center;padding:16px;';
                resellerDetailModal.innerHTML = '<div id="resellerDetailPanel" style="background:#1E1E20;border:1px solid #323236;border-radius:14px;width:min(960px,100%);max-height:90vh;overflow:auto;color:#E4E4E7;"></div>';
                resellerDetailModal.addEventListener('click', function (e) { if (e.target === resellerDetailModal) window.closeResellerDetail(); });
                document.body.appendChild(resellerDetailModal);
            }
            resellerDetailModal.style.display = 'flex';
            const panel = document.getElementById('resellerDetailPanel');
            panel.innerHTML = '<div style="padding:28px;text-align:center;color:#9A9AA4;"><i class="fa-solid fa-spinner fa-spin"></i> Memuat detail reseller...</div>';
            fetch('admin.php?ajax_reseller_detail=' + encodeURIComponent(id), { headers: { 'X-Requested-With': 'fetch' } })
                .then(r => r.text().then(text => ({ ok: r.ok, text: text })))
                .then(resp => {
                    let data;
                    try { data = JSON.parse(resp.text); } catch (e) { throw new Error('HTTP ' + (resp.ok ? 200 : 'error') + ': ' + resp.text.substring(0, 240)); }
                    if (!resp.ok || !data.ok) throw new Error(data.error || 'Gagal memuat reseller.');
                    const r = data.reseller;
                    const money = n => 'Rp ' + Number(n || 0).toLocaleString('id-ID');
                    const esc = s => String(s ?? '').replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#039;'}[c]));
                    const status = esc(r.status === 'active' ? 'Aktif' : 'Nonaktif');
                    const lastLogin = r.last_login ? new Date(String(r.last_login).replace(' ', 'T') + '+07:00').toLocaleString('id-ID') : 'Belum pernah login';
                    const rows = (data.history || []).map(o => {
                        const inv = esc(o.trx_local);
                        const prod = esc(o.product_name || o.service_name || 'Produk');
                        const badge = '<span style="padding:3px 7px;border-radius:999px;font-size:10px;font-weight:800;background:#27272A;border:1px solid #3F3F46;">' + esc(o.status) + '</span>';
                        return '<tr style="border-top:1px solid #27272A"><td style="padding:9px"><a href="pay.php?trx=' + encodeURIComponent(o.trx_local) + '" target="_blank" rel="noopener" style="color:#5EEAD4;font-weight:800">#' + inv + '</a></td><td style="padding:9px">' + prod + '</td><td style="padding:9px;text-align:right">' + money(o.amount_pay) + '</td><td style="padding:9px;color:#A1A1AA">' + esc(o.created_at) + '</td><td style="padding:9px;text-align:center">' + badge + '</td></tr>';
                    }).join('');
                    panel.innerHTML = '<div style="padding:20px"><div style="display:flex;justify-content:space-between;align-items:center;border-bottom:1px solid #323236;padding-bottom:14px"><h3 style="margin:0;font-size:16px">Detail Reseller</h3><button type="button" onclick="closeResellerDetail()" style="background:#27272A;color:#E4E4E7;border:1px solid #3F3F46;border-radius:8px;padding:7px 12px;font-weight:800">Tutup</button></div>' +
                        '<div style="display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:10px;margin-top:16px">' +
                        [['Nama Lengkap / Konter', r.name], ['Username', '@' + r.username], ['WhatsApp', r.whatsapp], ['Tanggal Bergabung', r.created_at], ['Status Akun', status], ['Terakhir Login', lastLogin]].map(x => '<div style="background:#151517;border:1px solid #34343A;border-radius:9px;padding:11px"><div style="font-size:10px;color:#9A9AA4;text-transform:uppercase">' + x[0] + '</div><div style="font-weight:800;margin-top:4px">' + esc(x[1]) + '</div></div>').join('') +
                        '</div><div style="display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:10px;margin-top:12px"><div style="background:#0a2e2d;border:1px solid #0E9594;border-radius:9px;padding:12px"><div style="font-size:10px;color:#A7F3D0">Transaksi Berhasil Minggu Ini</div><strong style="font-size:20px;color:#5EEAD4">' + data.week_success + '</strong><div style="font-size:10px;color:#A1A1AA">' + esc(data.week_range) + '</div></div><div style="background:#0a2e2d;border:1px solid #0E9594;border-radius:9px;padding:12px"><div style="font-size:10px;color:#A7F3D0">Total Belanja Premku</div><strong style="font-size:16px;color:#5EEAD4">' + money(data.premku_total) + '</strong></div><div style="background:#0a2e2d;border:1px solid #0E9594;border-radius:9px;padding:12px"><div style="font-size:10px;color:#A7F3D0">Total Belanja Arbakti</div><strong style="font-size:16px;color:#5EEAD4">' + money(data.arbakti_total) + '</strong></div></div>' +
                        '<h4 style="margin:20px 0 8px;font-size:14px">Riwayat Pesanan</h4><div style="overflow:auto;max-height:320px;border:1px solid #323236;border-radius:9px"><table style="width:100%;font-size:11px;border-collapse:collapse"><thead style="background:#27272A"><tr><th style="padding:9px;text-align:left">ID</th><th style="padding:9px;text-align:left">Produk</th><th style="padding:9px;text-align:right">Nominal</th><th style="padding:9px;text-align:left">Waktu</th><th style="padding:9px">Status</th></tr></thead><tbody>' + (rows || '<tr><td colspan="5" style="padding:20px;text-align:center;color:#9A9AA4">Belum ada pesanan.</td></tr>') + '</tbody></table></div>' +
                        '<div style="margin-top:16px;border-top:1px solid #323236;padding-top:16px"><button type="button" onclick="window.open(\'riwayat.php?admin_view_reseller=' + id + '\', \'_blank\', \'noopener\')" style="width:100%;background:#0B7B7A;color:#FFFFFF;border:none;border-radius:8px;padding:12px;font-weight:800;font-size:13px;cursor:pointer"><i class="fa-solid fa-list"></i> Lihat Riwayat Reseller</button></div></div>';
                }).catch(err => { panel.innerHTML = '<div style="padding:24px;color:#FCA5A5">Gagal memuat detail: ' + err.message + '</div>'; });
        }
        window.closeResellerDetail = function () { if (resellerDetailModal) resellerDetailModal.style.display = 'none'; };

        window.openAdminInvoice = function (trxId, isArbakti, event) {
            if (event) event.stopPropagation();
            if (!trxId) return;
            // pay.php menerima trx lalu meneruskan transaksi Arbakti ke pay-arbakti.php dengan konteks lengkap.
            window.open('pay.php?trx=' + encodeURIComponent(trxId), '_blank', 'noopener');
        };

        })();
    </script>
</body>
</html>
