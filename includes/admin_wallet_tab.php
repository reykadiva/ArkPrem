<?php
/** Admin wallet/deposit tools. All wallet queries run only on the active wallet tab. */
if ((string)($_GET['tab'] ?? '') !== 'wallet' || empty($_SESSION['admin_logged']) || !isset($conn)) return;
require_once __DIR__ . '/wallet.php';

$waEsc = static function ($v): string { return htmlspecialchars((string)$v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); };
$waCsrf = (string)($_SESSION['admin_csrf'] ?? '');
$waAdjustToken = (string)($_SESSION['admin_wallet_adjust_token'] ?? '');
if ($waAdjustToken === '') {
    $waAdjustToken = bin2hex(random_bytes(24));
    $_SESSION['admin_wallet_adjust_token'] = $waAdjustToken;
}
$waSubOptions = ['deposit'=>'Deposit','mutations'=>'Mutasi Saldo','resellers'=>'Saldo Reseller'];
$waSub = (string)($_GET['wallet_sub'] ?? 'deposit');
if (!isset($waSubOptions[$waSub])) $waSub = 'deposit';
$waRangeOptions = ['all'=>'Semua waktu','today'=>'Hari ini','7d'=>'7 hari','30d'=>'30 hari'];
$waRange = (string)($_GET['range'] ?? 'all');
if (!isset($waRangeOptions[$waRange])) $waRange = 'all';
$waSearch = trim((string)($_GET['q'] ?? ''));
if (mb_strlen($waSearch) > 80) $waSearch = mb_substr($waSearch,0,80);
$waStatusOptions = $waSub==='deposit' ? ['pending','paid','expired','failed'] : ($waSub==='mutations' ? ['deposit','order_debit','refund','admin_credit','admin_debit'] : ['active','inactive']);
$waStatus = (string)($_GET['status'] ?? 'all');
if ($waStatus !== 'all' && !in_array($waStatus, $waStatusOptions, true)) $waStatus = 'all';
$waPage = max(1,(int)($_GET['page'] ?? 1));
$waPerPage = 25;

$waQuery = static function(string $sql,string $types='',array $params=[]) use ($conn): array {
    $out=['ok'=>false,'rows'=>[],'error'=>''];
    try {
        $stmt=$conn->prepare($sql);
        if (!$stmt) { $out['error']=(string)$conn->error; error_log('admin_wallet prepare: '.$out['error']); return $out; }
        if ($types!=='' && count($params)>0) {
            if (strlen($types)!==count($params)) { $stmt->close(); $out['error']='parameter mismatch'; error_log('admin_wallet bind type mismatch'); return $out; }
            $refs=[]; foreach($params as $i=>$v) $refs[$i]=&$params[$i];
            if (!$stmt->bind_param($types,...$refs)) { $out['error']=(string)$stmt->error; error_log('admin_wallet bind: '.$out['error']); $stmt->close(); return $out; }
        } elseif (($types==='') !== (count($params)===0)) { $stmt->close(); $out['error']='parameter mismatch'; return $out; }
        if (!$stmt->execute()) { $out['error']=(string)$stmt->error; error_log('admin_wallet execute: '.$out['error']); $stmt->close(); return $out; }
        $res=$stmt->get_result(); if ($res) { while($r=$res->fetch_assoc()) $out['rows'][]=$r; $res->free(); }
        $stmt->close(); $out['ok']=true;
    } catch(Throwable $e) { $out['error']=$e->getMessage(); error_log('admin_wallet query: '.$out['error']); }
    return $out;
};

$waReady = ark_wallet_schema_ready($conn);
$waBalanceReady = $waReady;
$waMissing = !$waReady;
$waError = '';
if (!isset($alert) || !is_array($alert)) $alert = null;
$waStats = ['balance'=>0.0,'pending_count'=>0,'today_gross'=>0.0,'today_net'=>0.0];
$waRows=[]; $waResellers=[]; $waCount=0; $waPages=1;

if ($waReady && $waBalanceReady) {
    $sum=$waQuery('SELECT COALESCE(SUM(balance),0) AS total FROM resellers');
    if ($sum['ok']) $waStats['balance']=(float)($sum['rows'][0]['total'] ?? 0); else $waError=$sum['error'];
    $stats=$waQuery("SELECT SUM(CASE WHEN status='pending' THEN 1 ELSE 0 END) AS pending_count, SUM(CASE WHEN status='paid' AND DATE(paid_at)=CURDATE() THEN total_pay ELSE 0 END) AS today_gross, SUM(CASE WHEN status='paid' AND DATE(paid_at)=CURDATE() THEN amount ELSE 0 END) AS today_net FROM reseller_deposits");
    if ($stats['ok']) {
        $waStats['pending_count']=(int)($stats['rows'][0]['pending_count'] ?? 0);
        $waStats['today_gross']=(float)($stats['rows'][0]['today_gross'] ?? 0);
        $waStats['today_net']=(float)($stats['rows'][0]['today_net'] ?? 0);
    } else { $waError=$waError ?: $stats['error']; }

    $where=[]; $types=''; $params=[];
    $createdColumn=$waSub==='deposit'?'d.created_at':($waSub==='mutations'?'m.created_at':'resellers.created_at');
    $dateFrom=null;
    if ($waRange==='today') $dateFrom=date('Y-m-d 00:00:00');
    elseif ($waRange==='7d') $dateFrom=date('Y-m-d H:i:s',strtotime('-7 days'));
    elseif ($waRange==='30d') $dateFrom=date('Y-m-d H:i:s',strtotime('-30 days'));
    if ($dateFrom!==null) { $where[]=$createdColumn.' >= ?'; $types.='s'; $params[]=$dateFrom; }
    if ($waSearch!=='') {
        $like='%'.str_replace(['\\','%','_'],['\\\\','\\%','\\_'],$waSearch).'%';
        if ($waSub==='deposit') { $where[]='(d.invoice_code LIKE ? OR d.provider_ref LIKE ? OR r.username LIKE ? OR r.name LIKE ?)'; $types.='ssss'; $params[]=$like; $params[]=$like; $params[]=$like; $params[]=$like; }
        elseif ($waSub==='mutations') { $where[]='(m.ref_id LIKE ? OR m.ref_type LIKE ? OR m.note LIKE ? OR r.username LIKE ? OR r.name LIKE ?)'; $types.='sssss'; $params[]=$like; $params[]=$like; $params[]=$like; $params[]=$like; $params[]=$like; }
        else { $where[]='(username LIKE ? OR resellers.name LIKE ?)'; $types.='ss'; $params[]=$like; $params[]=$like; }
    }
    if ($waStatus!=='all') {
        if ($waSub==='deposit' && in_array($waStatus,['pending','paid','expired','failed'],true)) { $where[]='d.status=?'; $types.='s'; $params[]=$waStatus; }
        if ($waSub==='mutations' && in_array($waStatus,['deposit','order_debit','refund','admin_credit','admin_debit'],true)) { $where[]='m.type=?'; $types.='s'; $params[]=$waStatus; }
        if ($waSub==='resellers' && in_array($waStatus,['active','inactive'],true)) { $where[]='resellers.status=?'; $types.='s'; $params[]=$waStatus; }
    }
    $whereSql=$where?' WHERE '.implode(' AND ',$where):'';
    $select=$waSub==='deposit'?'d.*,r.username,r.name':($waSub==='mutations'?'m.*,r.username,r.name':'id,name,username,status,balance,created_at');
    $from=$waSub==='deposit'?'reseller_deposits d JOIN resellers r ON r.id=d.reseller_id':($waSub==='mutations'?'wallet_mutations m JOIN resellers r ON r.id=m.reseller_id':'resellers');
    $countFrom = $waSub==='resellers' ? 'resellers' : ($waSub==='deposit' ? 'reseller_deposits d JOIN resellers r ON r.id=d.reseller_id' : 'wallet_mutations m JOIN resellers r ON r.id=m.reseller_id');
    $cnt=$waQuery("SELECT COUNT(*) AS c FROM {$countFrom}{$whereSql}",$types,$params);
    if (!$cnt['ok']) { $waError=$cnt['error']; $waMissing=(stripos($waError,"doesn't exist")!==false || stripos($waError,'Unknown table')!==false); }
    else {
        $waCount=(int)($cnt['rows'][0]['c']??0); $waPages=max(1,(int)ceil($waCount/$waPerPage)); $waPage=min($waPage,$waPages); $offset=($waPage-1)*$waPerPage;
        $order=$waSub==='resellers'?'resellers.id DESC':(($waSub==='deposit'?'d':'m').'.id DESC');
        $query=$waQuery("SELECT {$select} FROM {$from}{$whereSql} ORDER BY {$order} LIMIT ? OFFSET ?",$types.'ii',array_merge($params,[$waPerPage,$offset]));
        if ($query['ok']) $waRows=$query['rows']; else { $waError=$query['error']; $waMissing=(stripos($waError,"doesn't exist")!==false || stripos($waError,'Unknown table')!==false); error_log('admin_wallet rows failed: '.$waError); }
    }
    $res=$waQuery('SELECT id,name,username,status,balance FROM resellers ORDER BY username ASC');
    if ($res['ok']) $waResellers=$res['rows'];
    else { $waError=$res['error']; error_log('admin_wallet reseller dropdown: '.$waError); }
} else { $waMissing=true; }

$waMoney=static function($v):string{return 'Rp '.number_format((float)$v,0,',','.');};
$waWhen=static function($v):string { if(!$v)return '—';try{return (new DateTimeImmutable((string)$v,new DateTimeZone('Asia/Jakarta')))->format('d M Y, H:i').' WIB';}catch(Throwable $e){return (string)$v;} };
$waMutationLabels=['deposit'=>'Deposit QRIS','order_debit'=>'Pembayaran Order','refund'=>'Refund Order','admin_credit'=>'Koreksi Tambah','admin_debit'=>'Koreksi Kurang'];
$waMutationLabel=static function($type) use ($waMutationLabels):string { $type=(string)$type; return isset($waMutationLabels[$type]) ? $waMutationLabels[$type].' ('.$type.')' : $type; };
$waBase=['tab'=>'wallet','wallet_sub'=>$waSub,'range'=>$waRange]; if($waSearch!=='')$waBase['q']=$waSearch;if($waStatus!=='all')$waBase['status']=$waStatus;
$waPageUrl=static function(int $page) use ($waBase):string { return 'admin.php?'.http_build_query(array_merge($waBase,['page'=>max(1,$page)])); };
?>
<div id="wallet" class="tab-content hidden" role="tabpanel" aria-labelledby="tab-wallet">
    <?php if (!empty($alert) && is_array($alert)): ?><div role="status" class="mb-4 p-3 text-xs font-bold <?= ($alert['type']??'')==='success'?'bg-[#10312A] border border-[#115E59] text-[#99F6E4]':'bg-[#3A1B1B] border border-[#7F2C22] text-[#FCA5A5]' ?>"><?= $waEsc((string)($alert['text']??'')) ?></div><?php endif; ?>
    <section class="bg-[#1E1E20] border border-[#323236] p-4 sm:p-6">
        <div class="flex items-start justify-between gap-3 flex-wrap mb-4"><div><h2 class="text-lg font-bold border-b-2 border-[#323236] pb-2">Deposit Reseller</h2><p class="text-[11px] text-[#A1A1AA] mt-2">Pemantauan saldo kewajiban, deposit QRIS ShopeePay, serta mutasi akun reseller.</p></div></div>
        <div class="flex gap-2 overflow-x-auto no-scrollbar pb-1 mb-4" role="tablist" aria-label="Jenis wallet">
            <?php foreach($waSubOptions as $key=>$label): ?><a href="admin.php?tab=wallet&amp;wallet_sub=<?= $waEsc($key) ?>" role="tab" aria-selected="<?= $waSub===$key?'true':'false' ?>" class="shrink-0 whitespace-nowrap px-3 py-2 text-xs font-bold border <?= $waSub===$key?'bg-[#0B7B7A] text-white border-[#0B7B7A]':'bg-[#27272A] text-[#D4D4D8] border-[#323236]' ?>" style="border-radius:10px;"><?= $waEsc($label) ?></a><?php endforeach; ?>
        </div>
                <?php if($waMissing): ?><div class="mb-4 p-4 text-xs font-semibold" style="background:#3F3512;border:1px solid #713F12;color:#FDE68A;border-radius:12px;">Fitur saldo belum tersedia. Minta skrip migrasi saldo Fase 1A/2A kepada admin untuk dipasang pada database ini, lalu muat ulang halaman.</div>
        <?php elseif($waError!==''): ?><div class="mb-4 p-4 text-xs font-semibold" style="background:#3A1B1B;border:1px solid #7F2C22;color:#FF9B86;border-radius:12px;">Data saldo belum dapat dimuat. Detail teknis dicatat di server.</div><?php endif; ?>
        <div class="grid grid-cols-1 sm:grid-cols-3 gap-3 mb-4">
            <div class="bg-[#151517] border border-[#323236] rounded-xl p-4"><div class="text-[10px] font-bold uppercase text-[#A1A1AA]">Total Saldo Kewajiban Reseller</div><div class="text-xl font-extrabold text-[#5EEAD4] mt-1"><?= $waEsc($waMoney($waStats['balance'])) ?></div></div>
            <div class="bg-[#151517] border border-[#323236] rounded-xl p-4"><div class="text-[10px] font-bold uppercase text-[#A1A1AA]">Deposit Pending</div><div class="text-xl font-extrabold mt-1"><?= (int)$waStats['pending_count'] ?></div></div>
            <div class="bg-[#151517] border border-[#323236] rounded-xl p-4"><div class="text-[10px] font-bold uppercase text-[#A1A1AA]">Deposit Masuk Hari Ini</div><div class="text-sm font-extrabold mt-1">Gross <?= $waEsc($waMoney($waStats['today_gross'])) ?></div><div class="text-[11px] text-[#A1A1AA] mt-1">Saldo bersih <?= $waEsc($waMoney($waStats['today_net'])) ?></div></div>
        </div>
        <form method="get" action="admin.php" class="mb-4 flex flex-col sm:flex-row gap-2"><input type="hidden" name="tab" value="wallet"><input type="hidden" name="wallet_sub" value="<?= $waEsc($waSub) ?>"><select name="range" class="px-3 py-2 text-xs"><option value="all" <?= $waRange==='all'?'selected':'' ?>>Semua waktu</option><option value="today" <?= $waRange==='today'?'selected':'' ?>>Hari ini</option><option value="7d" <?= $waRange==='7d'?'selected':'' ?>>7 hari</option><option value="30d" <?= $waRange==='30d'?'selected':'' ?>>30 hari</option></select><input name="q" value="<?= $waEsc($waSearch) ?>" maxlength="80" placeholder="Cari invoice, ref, catatan, reseller..." class="px-3 py-2 text-xs flex-1 min-w-0"><select name="status" class="px-3 py-2 text-xs"><option value="all">Semua status/jenis</option><?php foreach(($waSub==='deposit'?['pending','paid','expired','failed']:($waSub==='mutations'?['deposit','order_debit','refund','admin_credit','admin_debit']:['active','inactive'])) as $st): ?><option value="<?= $waEsc($st) ?>" <?= $waStatus===$st?'selected':'' ?>><?= $waEsc($waSub==='mutations' ? $waMutationLabel($st) : $st) ?></option><?php endforeach; ?></select><button class="bg-[#0B7B7A] text-white text-xs font-bold px-4 py-2" type="submit">Terapkan</button></form>
        <?php if($waSub==='deposit'): ?>
        <div class="overflow-x-auto border border-[#323236] rounded-xl"><table class="w-full text-xs" style="min-width:1050px;border-collapse:collapse"><thead class="bg-[#27272A] text-[#D4D4D8]"><tr><?php foreach(['Waktu','Reseller','Invoice','Provider Ref','Nominal Deposit','Biaya','Total Bayar','Status'] as $i=>$h): ?><th style="padding:10px 12px;text-align:<?= in_array($i,[4,5,6],true)?'right':'left' ?>;white-space:nowrap;"> <?= $waEsc($h) ?> </th><?php endforeach; ?></tr></thead><tbody>
            <?php foreach($waRows as $r): $depositDetail=['title'=>'Detail Deposit QRIS','fields'=>[['label'=>'Invoice','value'=>(string)$r['invoice_code']],['label'=>'Reseller','value'=>'@'.(string)($r['username']??'')],['label'=>'Provider Ref','value'=>(string)$r['provider_ref']],['label'=>'Nominal Deposit','value'=>$waMoney($r['amount'])],['label'=>'Biaya Layanan QRIS','value'=>$waMoney($r['fee'])],['label'=>'Total Dibayar','value'=>$waMoney($r['total_pay'])],['label'=>'Status','value'=>(string)$r['status']],['label'=>'Dibuat','value'=>$waWhen($r['created_at']??'')],['label'=>'Dibayar','value'=>$waWhen($r['paid_at']??'')]],'blocks'=>[]]; ?><tr class="border-t border-[#323236]"><td style="padding:10px 12px"><?= $waEsc($waWhen($r['created_at']??'')) ?></td><td style="padding:10px 12px"><?= $waEsc('@'.(string)($r['username']??'')) ?></td><td style="padding:10px 12px;font-family:ui-monospace,monospace"><?= $waEsc((string)$r['invoice_code']) ?></td><td style="padding:10px 12px"><?= $waEsc((string)$r['provider_ref']) ?></td><td style="padding:10px 12px;text-align:right"><?= $waEsc($waMoney($r['amount'])) ?></td><td style="padding:10px 12px;text-align:right"><?= $waEsc($waMoney($r['fee'])) ?></td><td style="padding:10px 12px;text-align:right"><?= $waEsc($waMoney($r['total_pay'])) ?></td><td style="padding:10px 12px;text-align:center"><button type="button" class="wa-detail-btn wallet-status <?= $waEsc((string)$r['status']) ?>" data-detail="<?= $waEsc(json_encode($depositDetail,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES)) ?>"><?= $waEsc((string)$r['status']) ?></button></td></tr><?php endforeach; ?>
            <?php if(!$waRows): ?><tr><td colspan="8" class="text-center text-[#9A9AA3] py-6">Belum ada deposit.</td></tr><?php endif; ?></tbody></table></div>
        <?php elseif($waSub==='mutations'): ?>
        <div class="overflow-x-auto border border-[#323236] rounded-xl"><table class="w-full text-xs" style="min-width:1000px;border-collapse:collapse"><thead class="bg-[#27272A] text-[#D4D4D8]"><tr><th style="padding:10px 12px;text-align:left">Waktu</th><th style="padding:10px 12px;text-align:left">Reseller</th><th style="padding:10px 12px;text-align:left">Jenis</th><th style="padding:10px 12px;text-align:left">Referensi</th><th style="padding:10px 12px;text-align:left">Catatan</th><th style="padding:10px 12px;text-align:right">Jumlah</th><th style="padding:10px 12px;text-align:right">Saldo Sebelum</th><th style="padding:10px 12px;text-align:right">Saldo Sesudah</th></tr></thead><tbody>
            <?php foreach($waRows as $r): $mutationDetail=['title'=>'Detail Mutasi Saldo','fields'=>[['label'=>'Reseller','value'=>'@'.(string)($r['username']??'')],['label'=>'Jenis','value'=>$waMutationLabel($r['type'])],['label'=>'Jumlah','value'=>$waMoney($r['amount'])],['label'=>'Saldo Sebelum','value'=>$waMoney($r['balance_before'])],['label'=>'Saldo Sesudah','value'=>$waMoney($r['balance_after'])],['label'=>'Referensi','value'=>(string)$r['ref_type'].' / '.(string)$r['ref_id']],['label'=>'Waktu','value'=>$waWhen($r['created_at']??'')]],'blocks'=>[['label'=>'Catatan','text'=>(string)($r['note']??'')]]]; ?><tr class="border-t border-[#323236]"><td style="padding:10px 12px"><?= $waEsc($waWhen($r['created_at']??'')) ?></td><td style="padding:10px 12px"><?= $waEsc('@'.(string)($r['username']??'')) ?></td><td style="padding:10px 12px"><button type="button" class="wa-detail-btn wallet-status" data-detail="<?= $waEsc(json_encode($mutationDetail,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES)) ?>"><?= $waEsc($waMutationLabel($r['type'])) ?></button></td><td style="padding:10px 12px"><?= $waEsc((string)$r['ref_type'].' / '.(string)$r['ref_id']) ?></td><td style="padding:10px 12px;white-space:normal;max-width:260px"><?= $waEsc((string)$r['note']) ?></td><td style="padding:10px 12px;text-align:right"><?= $waEsc($waMoney($r['amount'])) ?></td><td style="padding:10px 12px;text-align:right"><?= $waEsc($waMoney($r['balance_before'])) ?></td><td style="padding:10px 12px;text-align:right"><?= $waEsc($waMoney($r['balance_after'])) ?></td></tr><?php endforeach; ?>
            <?php if(!$waRows): ?><tr><td colspan="8" class="text-center text-[#9A9AA3] py-6">Belum ada mutasi.</td></tr><?php endif; ?></tbody></table></div>
        <?php else: ?>
        <div class="grid grid-cols-1 lg:grid-cols-[minmax(0,1.3fr)_minmax(280px,.7fr)] gap-4">
            <div class="overflow-x-auto border border-[#323236] rounded-xl"><table class="w-full text-xs" style="min-width:650px;border-collapse:collapse"><thead class="bg-[#27272A] text-[#D4D4D8]"><tr><th style="padding:10px 12px;text-align:left">Reseller</th><th style="padding:10px 12px;text-align:left">Username</th><th style="padding:10px 12px;text-align:left">Status</th><th style="padding:10px 12px;text-align:right">Saldo</th><th style="padding:10px 12px;text-align:center">Aksi</th></tr></thead><tbody><?php foreach($waRows as $r): $resellerDetail=['title'=>'Detail Saldo Reseller','fields'=>[['label'=>'Reseller','value'=>(string)$r['name']],['label'=>'Username','value'=>'@'.(string)$r['username']],['label'=>'Status','value'=>(string)$r['status']],['label'=>'Saldo Deposit Belanja','value'=>$waMoney($r['balance'])]]]; ?><tr class="border-t border-[#323236]"><td style="padding:10px 12px"><button type="button" class="wa-detail-btn wallet-status" data-detail="<?= $waEsc(json_encode($resellerDetail,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES)) ?>"><?= $waEsc((string)$r['name']) ?></button></td><td style="padding:10px 12px"><?= $waEsc('@'.(string)$r['username']) ?></td><td style="padding:10px 12px"><?= $waEsc((string)$r['status']) ?></td><td style="padding:10px 12px;text-align:right;font-weight:800"><?= $waEsc($waMoney($r['balance'])) ?></td><td style="padding:10px 12px;text-align:center"><button type="button" class="wa-edit-btn bg-[#27272A] border border-[#3F3F46] px-3 py-1.5 font-bold" data-id="<?= (int)$r['id'] ?>" data-name="<?= $waEsc($r['name']) ?>" <?= $waSub!=='resellers'?'disabled':'' ?>>Koreksi</button></td></tr><?php endforeach; ?><?php if(!$waRows): ?><tr><td colspan="5" class="text-center text-[#9A9AA3] py-6">Belum ada reseller.</td></tr><?php endif; ?></tbody></table></div>
            <form method="post" class="bg-[#151517] border border-[#323236] rounded-xl p-4 space-y-3" id="walletAdjustForm"><h3 class="font-bold">Koreksi Saldo Manual</h3><input type="hidden" name="csrf" value="<?= $waEsc($waCsrf) ?>"><input type="hidden" name="wallet_adjust_balance" value="1"><input type="hidden" name="wallet_adjust_token" value="<?= $waEsc($waAdjustToken) ?>"><label class="block text-[11px] text-[#A1A1AA]">Reseller<select name="reseller_id" id="waResellerId" required class="block w-full mt-1 px-3 py-2"><?php foreach($waResellers as $r): ?><option value="<?= (int)$r['id'] ?>"><?= $waEsc((string)$r['name'].' (@'.(string)$r['username'].')') ?></option><?php endforeach; ?></select></label><label class="block text-[11px] text-[#A1A1AA]">Jenis<select name="direction" required class="block w-full mt-1 px-3 py-2"><option value="credit">Tambah saldo</option><option value="debit">Kurangi saldo</option></select></label><label class="block text-[11px] text-[#A1A1AA]">Nominal<input name="amount" type="number" min="1" step="0.01" required class="block w-full mt-1 px-3 py-2" placeholder="Nominal rupiah"></label><label class="block text-[11px] text-[#A1A1AA]">Alasan wajib<input name="reason" maxlength="400" required class="block w-full mt-1 px-3 py-2" placeholder="Jelaskan alasan koreksi"></label><button class="w-full bg-[#0B7B7A] hover:bg-[#096A69] text-white font-bold px-4 py-2.5" type="submit">Simpan Koreksi</button><p class="text-[10px] text-[#9A9AA3]">Semua koreksi tersimpan sebagai mutasi audit dan tidak dapat membuat saldo minus.</p></form>
        </div>
        <?php endif; ?>
                <?php if($waCount>0): ?><div class="flex items-center justify-between gap-2 mt-4 text-xs"><span class="text-[#A1A1AA]">Halaman <?= (int)$waPage ?> dari <?= (int)$waPages ?> · <?= (int)$waCount ?> baris</span><div class="flex gap-2"><?php if($waPage>1): ?><a class="px-3 py-2 border border-[#323236]" href="<?= $waEsc($waPageUrl($waPage-1)) ?>">Sebelumnya</a><?php endif; ?><?php if($waPage<$waPages): ?><a class="px-3 py-2 border border-[#323236]" href="<?= $waEsc($waPageUrl($waPage+1)) ?>">Berikutnya</a><?php endif; ?></div></div><?php endif; ?>
    </section>
</div>
<script>
(function(){
 if(window.__arkWalletAdminInit)return;window.__arkWalletAdminInit=true;
 document.addEventListener('click',function(e){var b=e.target.closest('.wa-edit-btn');if(!b)return;var sel=document.getElementById('waResellerId');if(sel)sel.value=b.dataset.id;var f=document.getElementById('walletAdjustForm');if(f)f.scrollIntoView({behavior:'smooth',block:'center'});});
})();
</script>
<div id="waDetailModal" style="display:none;position:fixed;inset:0;z-index:9998;background:rgba(0,0,0,.82);padding:16px;align-items:center;justify-content:center">
    <div style="background:#1E1E20;border:1px solid #323236;border-radius:14px;width:min(760px,100%);max-height:88vh;overflow:auto;color:#E4E4E7;padding:18px" role="dialog" aria-modal="true" aria-labelledby="waDetailTitle">
        <div class="flex items-center justify-between gap-3 border-b border-[#323236] pb-3"><div><h3 id="waDetailTitle" class="font-extrabold">Detail Wallet</h3><div id="waDetailSub" class="text-[10px] text-[#9A9AA3] mt-1"></div></div><button type="button" id="waDetailClose" class="bg-[#27272A] border border-[#3F3F46] px-3 py-2 text-xs font-bold">Tutup</button></div>
        <div id="waDetailBody" class="mt-4"></div>
    </div>
</div>
<script>
(function(){
 if(window.__arkWalletDetailsInit)return;window.__arkWalletDetailsInit=true;
 var modal=document.getElementById('waDetailModal'),body=document.getElementById('waDetailBody'),title=document.getElementById('waDetailTitle'),sub=document.getElementById('waDetailSub');
 function close(){if(modal)modal.style.display='none';}
 document.addEventListener('click',function(e){var b=e.target.closest('.wa-detail-btn');if(!b||!modal)return;var d;try{d=JSON.parse(b.getAttribute('data-detail')||'{}');}catch(x){return;}title.textContent=d.title||'Detail Wallet';sub.textContent=d.subtitle||'';body.innerHTML='';(d.fields||[]).forEach(function(f){var row=document.createElement('div');row.style.cssText='display:grid;grid-template-columns:minmax(120px, .7fr) minmax(0,1.3fr);gap:10px;padding:8px 0;border-bottom:1px solid #2E3036;font-size:12px';var k=document.createElement('strong');k.textContent=f.label||'';k.style.color='#9A9AA3';var v=document.createElement('span');v.textContent=f.value||'—';v.style.cssText='overflow-wrap:anywhere;white-space:pre-wrap';row.appendChild(k);row.appendChild(v);body.appendChild(row);});(d.blocks||[]).forEach(function(block){var h=document.createElement('div');h.textContent=block.label||'Detail';h.style.cssText='margin-top:12px;font-size:10px;font-weight:800;color:#9A9AA3;text-transform:uppercase';var pre=document.createElement('pre');pre.textContent=block.text||'';pre.style.cssText='white-space:pre-wrap;overflow-wrap:anywhere;background:#121212;border:1px solid #323236;padding:10px;border-radius:8px;font-size:11px';body.appendChild(h);body.appendChild(pre);});modal.style.display='flex';});
 document.getElementById('waDetailClose')?.addEventListener('click',close);modal?.addEventListener('click',function(e){if(e.target===modal)close();});document.addEventListener('keydown',function(e){if(e.key==='Escape')close();});
})();
</script>
<?php
// `$waQuery` and its data queries above are gated by tab=wallet; do not move them outside this partial.
?>
