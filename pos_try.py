import io
p=r'C:\ArkPrem\web\assets\css\app.css'
s=io.open(p,encoding='utf-8').read()
s=s.replace('.svc-hero-art img { width: 100%; height: 100%; object-fit: cover; object-position: right center; display: block; }',
            '.svc-hero-art img { width: 100%; height: 100%; object-fit: cover; object-position: right 26%; display: block; }',1)
s=s.replace('  .svc-hero { min-height: 176px; max-height: 230px; }','  .svc-hero { min-height: 190px; max-height: 250px; }',1)
io.open(p,'w',encoding='utf-8',newline='').write(s)
print('object-position sosmed 26%')
