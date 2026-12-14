import io
p=r'C:\ArkPrem\web\admin_arbakti.php'
s=io.open(p,encoding='utf-8').read()
s=s.replace("            arb_cfg(true);\n            arb_pg_cfg(true);\n","            arb_cfg(true);\n")
s=s.replace("<?php endif; ?>\n</div><?php endif; ?>\n</div>","<?php endif; ?>\n</div>")
io.open(p,'w',encoding='utf-8',newline='').write(s)
print('fixed')
