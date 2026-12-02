import {build} from 'esbuild';
import {mkdir, readFile, writeFile} from 'node:fs/promises';
// Сборка нужна разработчику; на WordPress-хосте Node.js не запускается.
// Самодостаточный HTML содержит SDK/CSS локально, чтобы iframe не обращался к CDN.
const result = await build({entryPoints:['card.js'], bundle:true, write:false, format:'esm', minify:true, legalComments:'inline', metafile:true});
// Защищаем границу HTML-script при встраивании результата сборки.
const script = result.outputFiles[0].text.replaceAll('</script', '<\\/script');
const css = await readFile('card.css', 'utf8');
const html = `<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>RowanWeb Agent Catalog</title><style>${css}</style></head><body><main><header>RowanWeb <span>Agent Catalog</span></header><section id="content"><h1>Find your next dataset</h1><p>Ask your assistant to search the catalogue.</p></section><p id="status" role="status" aria-live="polite"></p></main><script type="module">${script}</script></body></html>`;
await mkdir('../assets/mcp', {recursive:true});
await writeFile('../assets/mcp/card.html', html);
// Bundle all applicable package licences alongside the generated resource.
const names = new Set();
for (const input of Object.keys(result.metafile.inputs)) {
  const match = input.match(/node_modules\/((?:@[^/]+\/)?[^/]+)/); if (match) names.add(match[1]);
}
let notices = 'RowanWeb Agent Catalog — bundled MCP Apps UI\n\n';
for (const name of names) {
  let found = false;
  for (const file of ['LICENSE', 'LICENSE.md', 'LICENSE.txt', 'license']) {
    try { notices += `\n--- ${name} ---\n${await readFile(`node_modules/${name}/${file}`, 'utf8')}\n`; found=true; break; } catch {}
  }
  if (!found) throw new Error(`Missing licence for ${name}`);
}
await writeFile('../assets/mcp/THIRD-PARTY-NOTICES.txt', notices);
console.log(`Built card.html (${Buffer.byteLength(html)} bytes), ${names.size} dependency licences.`);
