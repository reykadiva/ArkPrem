import io
p=r'C:\ArkPrem\web\sosmed.php'
s=io.open(p,encoding='utf-8').read()
old='<div class="svc-hero-art"><img src="assets/services/sosmed-booster.webp" alt="" width="520" height="693" fetchpriority="high" decoding="async"></div>'
new='<div class="svc-hero-art" data-no-media><img src="assets/services/sosmed-booster.webp" alt="" width="520" height="693" fetchpriority="high" decoding="async"></div>'
n=s.count(old); s=s.replace(old,new)
io.open(p,'w',encoding='utf-8',newline='').write(s)
print('sosmed art data-no-media', n)

p=r'C:\ArkPrem\web\botwa.php'
s=io.open(p,encoding='utf-8').read()
old='<img class="bp-hero-art" src="<?= htmlspecialchars($botwaArt) ?>" alt="" width="520" height="693" fetchpriority="high" decoding="async">'
new='<img class="bp-hero-art" data-no-media src="<?= htmlspecialchars($botwaArt) ?>" alt="" width="520" height="693" fetchpriority="high" decoding="async">'
n=s.count(old); s=s.replace(old,new)
io.open(p,'w',encoding='utf-8',newline='').write(s)
print('botwa art data-no-media', n)
