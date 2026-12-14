import io
# topup
p=r'C:\ArkPrem\web\topup-order.php'
s=io.open(p,encoding='utf-8').read()
old="""$bill = arb_create_bill($trx, $price, [
    'name' => $is_reseller ? (string)($reseller['name'] ?? 'Reseller') : 'Customer ' . $web_name,
    'phone' => $target_wa,
], $product_name . ' \u00e2\u2020\u2019 ' . $target, 'QRIS', '');
"""
if old not in s:
    i=s.find('$bill = arb_create_bill(')
    j=s.find('if (empty($bill', i)
    old=s[i:j]
new="$bill = shopee_create_invoice($trx, $price, $product_name . ' - ' . $target);\n\n"
s=s[:i]+new+s[j:]
if 'includes/shopee.php' not in s:
    s=s.replace("require __DIR__ . '/includes/arbakti/init.php';","require __DIR__ . '/includes/arbakti/init.php';\nrequire_once __DIR__ . '/includes/shopee.php';",1)
io.open(p,'w',encoding='utf-8',newline='').write(s)
print('topup ok')

p=r'C:\ArkPrem\web\sosmed-order.php'
s=io.open(p,encoding='utf-8').read()
i=s.find('$bill = arb_create_bill(')
j=s.find('if (empty($bill', i)
s=s[:i]+"$bill = shopee_create_invoice($trx, $price, $productName);\n\n"+s[j:]
if 'includes/shopee.php' not in s:
    s=s.replace("require __DIR__ . '/includes/arbakti/init.php';","require __DIR__ . '/includes/arbakti/init.php';\nrequire_once __DIR__ . '/includes/shopee.php';",1)
io.open(p,'w',encoding='utf-8',newline='').write(s)
print('sosmed ok')
