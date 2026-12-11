<?php
/**
 * ArkPrem - cek ID akun game untuk form top up.
 *
 * Dipanggil topup.php sambil pembeli mengetik ID (dan memilih server). Hanya
 * membaca, tidak menyimpan apa pun, dan hanya menerima SKU yang benar-benar
 * dijual. Semua pesan yang keluar sudah kalimat baku, tidak pernah teks mentah
 * dari API.
 *
 * Jawaban state:
 *   valid       nama akun ketemu dan bersih
 *   invalid     ID, Zone, atau server ditolak server game
 *   need        server / zone belum dipilih
 *   busy        kuota cek Arbakti sedang habis, form boleh lanjut
 *   unavailable cek ID tidak tersedia untuk game ini, form boleh lanjut
 *   error       permintaan tidak sah atau modul cek sedang bermasalah
 */

require __DIR__ . '/config.php';
require __DIR__ . '/core.php';
require __DIR__ . '/ratelimit.php';
require __DIR__ . '/includes/arbakti/init.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
header('X-Robots-Tag: noindex');

const IDCEK_INVALID = 'ID tidak ditemukan, periksa lagi datanya.';
const IDCEK_NEED = 'Silakan pilih server terlebih dahulu.';
const IDCEK_BROKEN = 'Gagal mengecek ID, silakan coba beberapa saat lagi.';
const IDCEK_BUSY = 'Pengecekan nickname otomatis sedang sibuk. Pastikan ID dan Zone/Server tujuan sudah benar sebelum membayar.';

function idcek_reply(array $body, $code = 200) {
    http_response_code((int)$code);
    echo json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    idcek_reply(['state' => 'error', 'message' => IDCEK_BROKEN], 405);
}
// Tiap cek memanggil API Arbakti yang dibatasi 10 kali per menit, jadi satu IP
// dijaga di bawah itu. Hasil yang sudah pasti juga disimpan di arbakti_cache.
if (!ark_rl_hit('topup-cek', 20, 60)) {
    idcek_reply(['state' => 'busy', 'message' => IDCEK_BUSY], 200);
}

$sku = trim((string)($_POST['sku'] ?? ''));
$id = trim((string)($_POST['target'] ?? ''));
$zone = trim((string)($_POST['zone'] ?? ''));

if ($sku === '' || $id === '') {
    idcek_reply(['state' => 'error', 'message' => 'ID akun belum diisi.'], 400);
}
if (mb_strlen($id) > 40 || mb_strlen($zone) > 32) {
    idcek_reply(['state' => 'error', 'message' => 'ID terlalu panjang.'], 400);
}
if (!arb_ready()) {
    idcek_reply(['state' => 'unavailable']);
}

$s = mysqli_real_escape_string($conn, $sku);
$q = mysqli_query($conn, "SELECT brand, name FROM arbakti_products WHERE source='topup' AND ext_id='$s' AND status=1 LIMIT 1");
$product = $q ? mysqli_fetch_assoc($q) : null;
if (!$product) {
    idcek_reply(['state' => 'error', 'message' => 'Produk tidak ditemukan.'], 404);
}

$brand = (string)($product['brand'] ?? '');
$name = (string)($product['name'] ?? '');
$spec = arb_idgame_spec($sku, $brand, $name);
if (empty($spec['available'])) {
    idcek_reply(['state' => 'unavailable']);
}
if (!empty($spec['has_zone']) && $zone === '') {
    idcek_reply(['state' => 'need', 'message' => IDCEK_NEED]);
}

$res = arb_idgame_check($sku, $zone !== '' ? $id . ' ' . $zone : $id, $brand, $name);

if (empty($res['ok'])) {
    // Cakupan, kuota, atau jaringan Arbakti belum siap. Halaman order juga
    // melewatkan pengecekan pada kondisi ini, jadi form dibiarkan lanjut.
    arb_log('idgame', 'cek form dilewati ' . $sku, ['error' => (string)$res['error'], 'busy' => !empty($res['busy'])]);
    if (!empty($res['busy'])) {
        idcek_reply(['state' => 'busy', 'message' => IDCEK_BUSY]);
    }
    idcek_reply(['state' => 'error', 'message' => IDCEK_BROKEN]);
}
if (!empty($res['valid'])) {
    $nick = arb_idgame_clean_nick((string)($res['name'] ?? ''));
    if ($nick !== '') {
        idcek_reply(['state' => 'valid', 'name' => $nick, 'slug' => (string)$spec['slug']]);
    }
}
idcek_reply(['state' => 'invalid', 'message' => IDCEK_INVALID]);
