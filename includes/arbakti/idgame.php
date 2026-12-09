<?php
/**
 * ====================================================================
 * ArkPrem - ARBAKTI: validasi ID game
 * ====================================================================
 * Butuh cakupan 'idgame' pada kunci. Kalau kunci belum punya cakupan
 * itu, fungsi ini balik ok=false dan halaman tetap bisa lanjut tanpa
 * validasi (fail-open), bukan menggagalkan pesanan pembeli.
 *
 * Jalur endpoint bisa diubah dari panel: setting arbakti_idgame_path.
 * ====================================================================
 */

if (!function_exists('arb_idgame_path')) {
    function arb_idgame_path() {
        $path = trim((string)ark_setting('arbakti_idgame_path', '/api/v1/idgame/check'));
        return $path !== '' ? $path : '/api/v1/idgame/check';
    }
}

if (!function_exists('arb_idgame_enabled')) {
    function arb_idgame_enabled() {
        return arb_ready() && ark_setting('arbakti_idgame', '0') === '1';
    }
}

if (!function_exists('arb_idgame_check')) {
    /**
     * @param string $sku    SKU produk top up
     * @param string $target ID tujuan, mis. "12345678" atau "12345678|1234"
     * @return array{ok:bool,valid:bool,name:string,error:string,raw:mixed}
     */
    function arb_idgame_check($sku, $target) {
        $out = ['ok' => false, 'valid' => false, 'name' => '', 'error' => '', 'raw' => null];
        if (!arb_ready()) {
            $out['error'] = 'Arbakti belum aktif.';
            return $out;
        }
        $sku = trim((string)$sku);
        $target = trim((string)$target);
        if ($sku === '' || $target === '') {
            $out['error'] = 'SKU dan ID tujuan wajib diisi.';
            return $out;
        }

        $body = ['sku' => $sku, 'target' => $target];
        if (strpos($target, '|') !== false) {
            $parts = explode('|', $target, 2);
            $body['target'] = trim($parts[0]);
            $body['zone'] = trim($parts[1]);
        }

        $r = arb_post(arb_idgame_path(), $body);
        $out['raw'] = $r['data'];
        if (!$r['ok']) {
            $out['error'] = $r['error'] ?: 'Validasi ID gagal.';
            return $out;
        }

        $d = is_array($r['data']['data'] ?? null) ? $r['data']['data'] : (is_array($r['data']) ? $r['data'] : []);
        $name = trim((string)($d['name'] ?? $d['username'] ?? $d['nickname'] ?? ''));
        $valid = null;
        foreach (['valid', 'is_valid', 'found', 'exists'] as $flag) {
            if (array_key_exists($flag, $d)) { $valid = (bool)$d[$flag]; break; }
        }
        if ($valid === null) $valid = $name !== '';

        $out['ok'] = true;
        $out['valid'] = $valid;
        $out['name'] = $name;
        if (!$valid) $out['error'] = (string)($d['message'] ?? $d['msg'] ?? 'ID tidak ditemukan.');
        return $out;
    }
}

if (!function_exists('arb_idgame_gate')) {
    /**
     * Dipakai halaman order: hanya menolak kalau Arbakti menjawab jelas
     * bahwa ID salah. Kalau endpoint belum tersedia, pesanan diteruskan.
     */
    function arb_idgame_gate($sku, $target) {
        if (!arb_idgame_enabled()) {
            return ['pass' => true, 'checked' => false, 'name' => '', 'error' => ''];
        }
        $res = arb_idgame_check($sku, $target);
        if (!$res['ok']) {
            return ['pass' => true, 'checked' => false, 'name' => '', 'error' => $res['error']];
        }
        return ['pass' => $res['valid'], 'checked' => true, 'name' => $res['name'], 'error' => $res['error']];
    }
}
