<?php
/**
 * ArkPrem - data cek pesanan (dipakai halaman cek_pesanan.php).
 *
 * Dua jalur:
 *   action=local  daftar kode invoice dari localStorage perangkat ini
 *   action=search pencarian manual memakai nomor WhatsApp atau kode invoice
 *
 * Hasil selalu disensor sebagian demi privasi pembeli.
 */

require __DIR__ . '/config.php';
require __DIR__ . '/core.php';
require __DIR__ . '/ratelimit.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
header('X-Robots-Tag: noindex');

function cp_reply(array $body, $code = 200) {
    http_response_code((int)$code);
    echo json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    cp_reply(['ok' => false, 'message' => 'Metode tidak didukung.'], 405);
}
if (!ark_rl_hit('cek-pesanan', 30, 60)) {
    cp_reply(['ok' => false, 'message' => 'Terlalu banyak permintaan. Tunggu sebentar lalu coba lagi.'], 429);
}

$action = (string)($_POST['action'] ?? '');
$role = ark_role();
$is_reseller = $role === 'reseller';
$reseller = $is_reseller ? ark_reseller() : null;
$scope = $is_reseller ? '1=1' : "reseller_id IS NULL";

function cp_rows($sql) {
    global $conn;
    $out = [];
    $q = mysqli_query($conn, $sql);
    if (!$q) return $out;
    while ($r = mysqli_fetch_assoc($q)) {
        $st = ark_trx_status((string)($r['status'] ?? ''), (string)($r['supplier_status'] ?? ''));
        $target = trim((string)($r['arb_target'] ?? ''));
        if ($target === '') $target = trim((string)($r['package_name'] ?? ''));
        $out[] = [
            'trx' => (string)($r['trx_local'] ?? ''),
            'product' => (string)($r['product_name'] ?? 'Pesanan'),
            'pay' => $st['pay'],
            'pay_tone' => $st['pay_tone'],
            'process' => $st['process'],
            'process_tone' => $st['process_tone'],
            'amount' => (int)round((float)($r['amount_pay'] ?? 0)),
            'created' => (string)($r['created_at'] ?? ''),
            'target' => ark_target_mask($target),
            'wa' => ark_wa_mask((string)($r['target_wa'] ?? '')),
            'link' => 'pay.php?trx=' . rawurlencode((string)($r['trx_local'] ?? '')),
        ];
    }
    return $out;
}

if ($action === 'local') {
    $raw = (string)($_POST['trx'] ?? '');
    $list = [];
    foreach (explode(',', $raw) as $one) {
        $one = trim($one);
        if ($one !== '' && preg_match('/^[A-Za-z0-9\-]{4,40}$/', $one)) $list[] = $one;
        if (count($list) >= 20) break;
    }
    if (!$list) cp_reply(['ok' => true, 'rows' => []]);
    $in = [];
    foreach ($list as $t) $in[] = "'" . mysqli_real_escape_string($conn, $t) . "'";
    $rows = cp_rows("SELECT * FROM transactions WHERE trx_local IN (" . implode(',', $in) . ") AND $scope ORDER BY id DESC LIMIT 20");
    cp_reply(['ok' => true, 'rows' => $rows]);
}

if ($action === 'search') {
    $invoice = trim((string)($_POST['invoice'] ?? ''));
    $wa = ark_wa_normalize((string)($_POST['wa'] ?? ''));

    if ($invoice !== '') {
        if (!preg_match('/^[A-Za-z0-9\-]{4,40}$/', $invoice)) {
            cp_reply(['ok' => false, 'message' => 'Kode invoice tidak valid.'], 400);
        }
        $inv = mysqli_real_escape_string($conn, $invoice);
        $rows = cp_rows("SELECT * FROM transactions WHERE trx_local='$inv' AND $scope LIMIT 1");
        if (!$rows) cp_reply(['ok' => true, 'rows' => []]);
        cp_reply(['ok' => true, 'rows' => $rows]);
    }

    if ($wa === '') {
        cp_reply(['ok' => false, 'message' => 'Isi nomor WhatsApp atau kode invoice lebih dulu.'], 400);
    }
    $w = mysqli_real_escape_string($conn, $wa);
    $rows = cp_rows("SELECT * FROM transactions WHERE target_wa='$w' AND $scope ORDER BY id DESC LIMIT 20");
    cp_reply(['ok' => true, 'rows' => $rows]);
}

cp_reply(['ok' => false, 'message' => 'Aksi tidak dikenal.'], 400);
