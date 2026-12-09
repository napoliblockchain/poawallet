// Synthetic IndexedDB writes and source guard; no browser wallet data or network.
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const root = process.env.NAPAY_TEST_APP_ROOT || path.resolve(__dirname, '../..');
let checks = 0;
function check(value, label) { if (!value) throw new Error(`FAIL: ${label}`); checks++; }
const paths = [
  'views/restore/_js.php', 'views/wizard/_js.php', 'views/send/send_js.php',
  'views/wallet/index_js.php', 'views/users/manage-pin_js.php',
  'web/src/js/idb-utility.js', 'web/service-worker.js',
];
for (const file of paths) {
  check(!/\bconsole\s*\.\s*(log|debug|info|warn|error|trace)\s*\(/.test(fs.readFileSync(path.join(root, file), 'utf8')), `no sensitive console calls in ${file}`);
}
const rows = new Map();
const captured = [];
const db = {
  transaction(table) {
    return {
      objectStore() { return { put(data) { rows.set(table, structuredClone(data)); }, getAll() { return Promise.resolve(rows.get(table) ? [rows.get(table)] : []); } }; },
      complete: Promise.resolve(),
    };
  },
};
const context = { idb: { open: () => Promise.resolve(db) }, console: Object.fromEntries(['log', 'debug', 'info', 'warn', 'error', 'trace'].map(name => [name, (...args) => captured.push(args)])) };
vm.createContext(context);
vm.runInContext(fs.readFileSync(path.join(root, 'web/src/js/idb-utility.js'), 'utf8'), context);
(async () => {
  const seed = { id: 1, seed: 'SYNTHETIC-SEED-CANARY', cryptedkey: 'SYNTHETIC-KEY-CANARY' };
  await context.writeData('mseed', seed);
  const read = await context.readAllData('mseed');
  check(JSON.stringify(read) === JSON.stringify([seed]), 'IndexedDB write/read behavior is preserved');
  check(captured.length === 0, 'synthetic secret-bearing storage operations emit no console payload');
  const worker = fs.readFileSync(path.join(root, 'web/service-worker.js'), 'utf8');
  check(worker.includes("importScripts('src/js/idb-utility.js?v=027')"), 'service worker import bypasses stale sensitive utility code');
  check(worker.includes('poawallet-static-028') && worker.includes('poawallet-dynamic-028'), 'PWA caches are versioned for the security update');
  if (process.argv[2]) {
    const baselineLogs = [];
    const control = { ...context, console: { log: (...args) => baselineLogs.push(args) } };
    vm.createContext(control);
    vm.runInContext(fs.readFileSync(process.argv[2], 'utf8'), control);
    await control.writeData('mseed', seed);
    check(baselineLogs.some(args => JSON.stringify(args).includes(seed.seed)), 'baseline IndexedDB code demonstrably logs the synthetic seed');
  }
  console.log(`PASS ${checks} browser logging privacy checks`);
})().catch(error => { console.error(error.message); process.exitCode = 1; });
