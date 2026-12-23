// Regenerates partials/icons.php from the lucide-react package inside the
// design demo. Run from the demo root (DARA-main) with:
//   node C:/Users/acer/ZCodeProject/dara-app/tools/gen-icons.mjs
// Add more icon names to NAMES as needed.
import fs from 'node:fs';

const NAMES = [
  'map-pin', 'phone', 'mail', 'clock-3', 'calendar-days', 'arrow-right',
  'arrow-up-right', 'check', 'chevron-right', 'menu', 'user-round', 'search',
  'x', 'truck', 'package-check', 'shopping-bag', 'sliders-horizontal', 'alert-circle',
];
const OUT = 'C:/Users/acer/ZCodeProject/dara-app/partials/icons.php';

let out = `<?php
// Inline SVG icons extracted from lucide-react v1.31.0 (ISC license).
// Regenerate with tools/gen-icons.mjs if you need more.

`;

for (const name of NAMES) {
  const src = fs.readFileSync(`node_modules/lucide-react/dist/esm/icons/${name}.mjs`, 'utf8');
  const m = src.match(/const __iconNode = (\[[\s\S]*?\]);\nconst /);
  if (!m) { console.error('FAIL ' + name); continue; }
  const node = eval(m[1]);
  const kids = node.map(([tag, attrs]) => {
    const a = Object.entries(attrs)
      .filter(([k]) => k !== 'key')
      .map(([k, v]) => `${k}="${v}"`).join(' ');
    return `<${tag} ${a}/>`;
  }).join('');
  const fn = 'icon_' + name.replace(/-/g, '_');
  out += `function ${fn}(int $size = 20): string\n{\n`;
  out += `    return '<svg xmlns="http://www.w3.org/2000/svg" width="' . $size . '" height="' . $size . '" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">${kids}</svg>';\n}\n\n`;
}

fs.writeFileSync(OUT, out);
console.log(`written ${NAMES.length} icons -> ${OUT}`);
