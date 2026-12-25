// Checks every script the board serves, without running it.
//
// 1. It parses: app.js imports all modules up front, so one syntax error would
//    stop every enhancement on every page. The modules are checked as ES
//    modules, the service worker as a classic script.
// 2. Its types hold: TypeScript reads the JSDoc comments and reports, for
//    example, an element that may be missing or an answer of the server used
//    as something it is not. It only checks; the scripts are served as they are.
//
// Run: node tests/Browser/check-scripts.mjs (once `npm ci` has run in tests/Browser)
import { execFileSync } from 'node:child_process';
import { copyFileSync, existsSync, mkdtempSync, readdirSync, rmSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { basename, dirname, join, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

const root = resolve(dirname(fileURLToPath(import.meta.url)), '../..');
const modules = [
  ...['app.js', 'frame.js', 'setup.js'].map((f) => join(root, 'public/assets/js', f)),
  ...readdirSync(join(root, 'public/assets/js/modules')).filter((f) => f.endsWith('.js')).map((f) => join(root, 'public/assets/js/modules', f)),
];
const classic = ['sw.js', 'comments.js'].map((f) => join(root, 'resources/js', f));

// node --check decides between script and module by the file extension, so each file is checked as a copy named for its kind.
const scratch = mkdtempSync(join(tmpdir(), 'inferno-scripts-'));
let failed = 0;
try {
  for (const [files, extension] of [[modules, '.mjs'], [classic, '.cjs']]) {
    for (const file of files) {
      const copy = join(scratch, basename(file, '.js') + extension);
      copyFileSync(file, copy);
      try {
        execFileSync(process.execPath, ['--check', copy], { stdio: 'pipe' });
      } catch (error) {
        failed++;
        console.error(`${file.slice(root.length + 1)}:\n${String(error.stderr).replaceAll(copy, file)}`);
      }
    }
  }
} finally {
  rmSync(scratch, { recursive: true, force: true });
}
console.log(failed === 0 ? `${modules.length + classic.length} scripts parse.` : `${failed} script(s) do not parse.`);

const compiler = join(root, 'tests/Browser/node_modules/typescript/bin/tsc');
if (!existsSync(compiler)) {
  console.error('The types were not checked: run `npm ci --ignore-scripts` in tests/Browser first.');
  process.exit(1);
}
for (const project of ['jsconfig.json', 'resources/js/jsconfig.json']) {
  try {
    execFileSync(process.execPath, [compiler, '--project', join(root, project)], { stdio: 'inherit', cwd: root });
    console.log(`${project}: no type errors.`);
  } catch {
    failed++;
  }
}
process.exit(failed === 0 ? 0 : 1);
