import io
p=r'C:\ArkPrem\web\cron_arbakti.php'
s=io.open(p,encoding='utf-8').read()
i=s.find("// 1. Tagihan PENDING: cek ulang ke Arbakti")
j=s.find("// ------------------------------------------------------------\n// 2. Transaksi PROCESSING", i)
if i<0 or j<0:
    print('MISS cron block', i, j)
else:
    new="""// 1. Invoice QRIS ShopeePay yang masih pending: sinkron status
// ------------------------------------------------------------
$checked = 0;
$q = mysqli_query($conn, "SELECT trx_local FROM shopee_invoices
                          WHERE status='pending'
                            AND created_at >= (NOW() - INTERVAL 3 DAY)
                          ORDER BY id ASC LIMIT 40");
$pending = [];
if ($q) while ($r = mysqli_fetch_assoc($q)) $pending[] = $r;

foreach ($pending as $inv) {
    $trx = (string)$inv['trx_local'];
    $sync = shopee_sync_status($trx);
    $checked++;
    if (empty($sync['ok'])) {
        arb_cron_line('cek gagal ' . $trx . ' -> ' . $sync['error']);
        continue;
    }
    if ($sync['status'] === 'paid') {
        $fulfil = shopee_pay_invoice($trx);
        arb_cron_line('bayar terdeteksi ' . $trx . ' -> ' . ($fulfil['note'] ?? ''));
        if (empty($fulfil['ok'])) $failed++;
    } elseif (in_array($sync['status'], ['expired', 'cancelled'], true)) {
        $row = arb_trx_by_ref($trx);
        if ($row && $row['status'] === 'WAITING') {
            shopee_set_trx_status($trx, 'FAILED', 'Tagihan QRIS ' . $sync['status'] . ' sebelum dibayar.', strtoupper($sync['status']));
            arb_cron_line('tagihan ' . $sync['status'] . ' ' . $trx);
        }
    }
}

// ------------------------------------------------------------
"""
    s=s[:i]+new+s[j+len("// ------------------------------------------------------------\n"):]
    io.open(p,'w',encoding='utf-8',newline='').write(s)
    print('cron section 1 diganti')
