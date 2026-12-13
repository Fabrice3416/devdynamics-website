#!/usr/bin/env python3
"""Reduit la police Tabler aux seules icones utilisees par le site.

    python3 tools/build-icons.py DOSSIER

DOSSIER contient tabler-icons.css, tabler-icons.woff2 et LICENSE, pris dans
https://cdn.jsdelivr.net/npm/@tabler/icons-webfont@3.49.0/ (dist/ et dist/fonts/).
Demande fonttools et brotli (pip install fonttools brotli).

A relancer quand une nouvelle icone « ti-... » apparait dans une page ou un
script : tests/design.php signale celles qui manquent. La police complete pese
507 Ko, de quoi ralentir la premiere visite sur une connexion lente.
"""
import glob
import hashlib
import io
import os
import re
import sys

from fontTools import subset
from fontTools.ttLib import TTFont

if len(sys.argv) != 2:
    sys.exit(__doc__)
source = sys.argv[1]
root = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))


def read(path):
    with open(path, encoding='utf-8') as f:
        return f.read()


files = []
for pattern in ('*.html', 'pages/*.html', 'js/*.js', 'js/pages/*.js', 'blog/*.php', 'api/utils/BlogLayout.php', 'tools/layout/*.html'):
    files += glob.glob(os.path.join(root, pattern))
used = sorted({name for path in files for name in re.findall(r'\bti-([a-z0-9-]+)', read(path))})

codes = dict(re.findall(r'\.ti-([a-z0-9-]+):before\s*\{\s*content:\s*"\\([0-9a-f]+)"', read(os.path.join(source, 'tabler-icons.css'))))
missing = [name for name in used if name not in codes]
if missing:
    sys.exit('Icones inconnues de Tabler : ' + ', '.join(missing))

font = TTFont(os.path.join(source, 'tabler-icons.woff2'))
options = subset.Options()
options.flavor = 'woff2'
options.layout_features = []
subsetter = subset.Subsetter(options)
subsetter.populate(unicodes=[int(codes[name], 16) for name in used])
subsetter.subset(font)
font.flavor = 'woff2'
buffer = io.BytesIO()
font.save(buffer)
data = buffer.getvalue()

os.makedirs(os.path.join(root, 'assets/fonts'), exist_ok=True)
with open(os.path.join(root, 'assets/fonts/icones.woff2'), 'wb') as f:
    f.write(data)
with open(os.path.join(root, 'assets/fonts/LICENSE-tabler.txt'), 'w', encoding='utf-8') as f:
    f.write(read(os.path.join(source, 'LICENSE')))

# L'empreinte change l'adresse de la police : le cache de 7 jours ne retient pas l'ancienne
digest = hashlib.sha256(data).hexdigest()[:10]
css = f'''/* Produit par tools/build-icons.py, ne pas modifier a la main.
   Icones Tabler 3.49.0 (https://tabler.io), licence MIT : assets/fonts/LICENSE-tabler.txt */
@font-face {{
  font-family: "tabler-icons";
  font-style: normal;
  font-weight: 400;
  font-display: block;
  src: url("../assets/fonts/icones.woff2?v={digest}") format("woff2");
}}
.ti {{
  font-family: "tabler-icons" !important;
  font-style: normal;
  font-weight: normal;
  font-variant: normal;
  text-transform: none;
  line-height: 1;
  -webkit-font-smoothing: antialiased;
  -moz-osx-font-smoothing: grayscale;
}}
'''
css += ''.join(f'.ti-{name}:before {{ content: "\\{codes[name]}"; }}\n' for name in used)
with open(os.path.join(root, 'css/icons.css'), 'w', encoding='utf-8') as f:
    f.write(css)
print(f'{len(used)} icones, {len(data)} octets')
