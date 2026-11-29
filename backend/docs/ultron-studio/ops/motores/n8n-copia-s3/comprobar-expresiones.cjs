// SOLO LECTURA: pasa TODAS las expresiones «={{ … }}» de un flujo por el analizador de expresiones del propio n8n
// (el mismo que falló en producción), sin ejecutar el flujo ni llamar a nada. El flujo llega por la entrada estándar.
let s = ''; process.stdin.on('data', d => { s += d; }).on('end', () => {
  const fs = require('fs'), path = require('path');
  const base = '/usr/local/lib/node_modules/n8n/node_modules/n8n-workflow';
  let ext = null, donde = null;
  for (const rel of ['dist/cjs/extensions/expression-extension.js', 'dist/extensions/expression-extension.js', 'dist/cjs/Extensions/ExpressionExtension.js', 'dist/Extensions/ExpressionExtension.js']) {
    try { ext = require(path.join(base, rel)); donde = rel; break; } catch (e) { /* siguiente */ }
  }
  if (!ext) { try { ext = require(base); donde = '(raíz)'; } catch (e) { console.log('no encuentro n8n-workflow:', e.message.slice(0, 120)); return; } }
  const extendSyntax = ext.extendSyntax || (ext.ExpressionExtensions && ext.ExpressionExtensions.extendSyntax);
  if (typeof extendSyntax !== 'function') { console.log('no hay extendSyntax en', donde, '· exporta:', Object.keys(ext).slice(0, 20).join(',')); return; }
  const f = JSON.parse(s);
  const nodes = f.nodes || f.activeNodes;
  let total = 0; const malas = [];
  const visita = (nombre, tipo, ruta, v) => {
    if (typeof v === 'string') {
      if (!v.startsWith('=')) return;
      const re = /\{\{([\s\S]*?)\}\}(?!\})/g; let m;
      // Una expresión grande con llaves dentro: se toma de la primera «{{» a la última «}}», como hace n8n con un solo bloque.
      const i = v.indexOf('{{'), j = v.lastIndexOf('}}');
      if (i < 0 || j <= i) return;
      const bloque = v.slice(i, j + 2);
      total++;
      try { extendSyntax(bloque); } catch (e) { malas.push({ nombre, tipo, ruta, chars: bloque.length, error: String(e && e.message).slice(0, 120) }); }
    } else if (Array.isArray(v)) v.forEach((x, k) => visita(nombre, tipo, ruta + '[' + k + ']', x));
    else if (v && typeof v === 'object') for (const k of Object.keys(v)) visita(nombre, tipo, ruta + '.' + k, v[k]);
  };
  for (const n of nodes) visita(n.name, n.type.replace('n8n-nodes-base.', ''), 'parameters', n.parameters);
  console.log('analizador:', donde, '· expresiones revisadas:', total, '· con error de sintaxis:', malas.length);
  for (const x of malas) console.log('   ✗', x.nombre, '(' + x.tipo + ')', x.ruta, '·', x.chars, 'caracteres ·', x.error);
});
