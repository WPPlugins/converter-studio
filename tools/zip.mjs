// Packs the plugin for WordPress.org: dist/converter-studio.zip with one top-level folder,
// converter-studio/. The JavaScript sources and these build scripts go in too (guideline 4: the
// human-readable source of everything bundled); node_modules and test files stay out.
import { zipSync } from 'fflate';
import { readdir, readFile, stat, writeFile } from 'node:fs/promises';
import { dirname, join, relative, sep } from 'node:path';
import { fileURLToPath } from 'node:url';

const root = join(dirname(fileURLToPath(import.meta.url)), '..');
const out = join(root, 'dist', 'converter-studio.zip');
// The free plugin starts no programs on the server: video there comes with Converter Studio Pro
// (../converter-studio-pro, not for WordPress.org). The package is refused if its PHP calls one.
const programCall =
  /(?<![\w$>:])(proc_open|shell_exec|passthru|popen|pcntl_exec|exec|system)\s*\(|`[^`\n]*`/;

// Only these, from this folder: the owner's notes next to the plugins (../SUBMISSION-REPLY-*.md) never reach
// the package.
const include = [
  'converter-studio.php',
  'uninstall.php',
  'readme.txt',
  'license.txt',
  'package.json',
  'package-lock.json',
  'includes',
  'assets',
  'src',
  'tools',
  'dist',
  'third-party-licenses',
];

async function walk(path, files) {
  const info = await stat(path);
  if (info.isDirectory()) {
    for (const name of (await readdir(path)).sort()) await walk(join(path, name), files);
    return;
  }
  if (path === out || path.endsWith('.DS_Store')) return;
  if (path.endsWith('.php')) {
    const code = (await readFile(path, 'utf8')).replace(/\/\*[\s\S]*?\*\/|\/\/.*$|#.*$/gm, '');
    const found = code.match(programCall);
    if (found)
      throw new Error(
        `${relative(root, path)} starts a program (${found[0]}): not for WordPress.org.`,
      );
  }
  files[`converter-studio/${relative(root, path).split(sep).join('/')}`] = [
    new Uint8Array(await readFile(path)),
    { mtime: new Date('2026-11-20T00:00:00Z') },
  ];
}

const files = {};
for (const item of include) await walk(join(root, item), files);
const zip = zipSync(files, { level: 9 });
await writeFile(out, zip);
console.log(
  `${relative(root, out)}: ${Object.keys(files).length} files, ${(zip.length / 1048576).toFixed(2)} MB`,
);
if (zip.length > 10 * 1048576) {
  console.error('Larger than the 10 MB WordPress.org limit.');
  process.exit(1);
}
