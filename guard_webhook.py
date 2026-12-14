import io
p=r'C:\ArkPrem\web\webhook.php'
s=io.open(p,encoding='utf-8').read()
old="""    $inv = $tid !== '' ? shopee_invoice_by_tid($tid) : null;
    if (!$inv) {"""
new="""    $inv = $tid !== '' ? shopee_invoice_by_tid($tid) : null;
    if ($inv) {
        // QRIS ShopeePay hanya untuk transaksi Arbakti (Top Up & Sosmed).
        $trxRow = arb_trx_by_ref((string)$inv['trx_local']);
        if (!$trxRow || empty($trxRow['arb_source'])) {
            arb_log('webhook', 'shopee: transaksi bukan Arbakti', ['trx' => $inv['trx_local']]);
            http_response_code(400);
            echo json_encode(['ok' => false, 'error' => 'not_arbakti']);
            exit;
        }
    }
    if (!$inv) {"""
if old in s:
    s=s.replace(old,new,1); io.open(p,'w',encoding='utf-8',newline='').write(s); print('guard webhook ok')
else: print('MISS guard')
