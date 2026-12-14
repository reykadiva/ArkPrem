import io
p=r'C:\ArkPrem\web\botwa.php'
s=io.open(p,encoding='utf-8').read()
s=s.replace('object-fit: cover; object-position: right center; }','object-fit: cover; object-position: right 28%; }',1)
io.open(p,'w',encoding='utf-8',newline='').write(s)
print('botwa object-position 28%')
