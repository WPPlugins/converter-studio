// Builds the browser engine into dist/: admin.js, image-worker.js, media.js, the four encoder .wasm
// files and the third-party licence texts. Run from the plugin folder: npm ci && npm run build
// The output is bundled but not minified, so it stays readable.
import { build } from 'esbuild';
import { copyFile, mkdir, readdir, rm } from 'node:fs/promises';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';

const root = join(dirname(fileURLToPath(import.meta.url)), '..');
const dist = join(root, 'dist');
const modules = join(root, 'node_modules');

await rm(dist, { recursive: true, force: true });
await mkdir(join(dist, 'licenses'), { recursive: true });

await build({
  entryPoints: {
    admin: join(root, 'src/admin.js'),
    'image-worker': join(root, 'src/image-worker.js'),
    media: join(root, 'src/media.js'),
  },
  outdir: dist,
  bundle: true,
  format: 'iife',
  platform: 'browser',
  target: ['chrome110', 'firefox115', 'safari16.4', 'edge110'],
  minify: false,
  legalComments: 'inline',
  charset: 'utf8',
  // The emscripten glue builds its .wasm URL from import.meta.url at start-up (an IIFE has none). The
  // plugin hands it the compiled module instead, so any valid URL will do.
  define: { 'import.meta.url': 'self.location.href' },
  logLevel: 'info',
});

const copies = [
  ['@jsquash/avif/codec/enc/avif_enc.wasm', 'avif_enc.wasm'],
  ['@jsquash/webp/codec/enc/webp_enc.wasm', 'webp_enc.wasm'],
  ['@jsquash/jpeg/codec/enc/mozjpeg_enc.wasm', 'mozjpeg_enc.wasm'],
  ['@jsquash/oxipng/codec/pkg/squoosh_oxipng_bg.wasm', 'squoosh_oxipng_bg.wasm'],
  ['@jsquash/avif/LICENSE', 'licenses/jsquash-avif-LICENSE.txt'],
  ['@jsquash/webp/LICENSE', 'licenses/jsquash-webp-LICENSE.txt'],
  ['@jsquash/jpeg/LICENSE', 'licenses/jsquash-jpeg-LICENSE.txt'],
  ['@jsquash/oxipng/LICENSE', 'licenses/jsquash-oxipng-LICENSE.txt'],
  // MozJPEG (libjpeg-turbo's IJG, BSD and zlib licences), compiled into mozjpeg_enc.wasm.
  ['@jsquash/jpeg/codec/LICENSE.codec.md', 'licenses/mozjpeg-LICENSE.txt'],
  // OxiPNG's MIT licence, compiled into squoosh_oxipng_bg.wasm.
  ['@jsquash/oxipng/codec/LICENSE.codec.md', 'licenses/oxipng-LICENSE.txt'],
  ['mediabunny/LICENSE', 'licenses/mediabunny-LICENSE.txt'],
  // libwebp's BSD licence, compiled into webp_enc.wasm.
  ['@jsquash/webp/codec/LICENSE.codec.md', 'licenses/libwebp-LICENSE.txt'],
];
for (const [from, to] of copies) {
  await copyFile(join(modules, from), join(dist, to));
}
// libavif, libaom (in avif_enc.wasm) and libwebp's patent grant: the packages do not ship these texts,
// so they are kept in third-party-licenses/ (see its README.txt for their sources).
const thirdParty = join(root, 'third-party-licenses');
for (const name of await readdir(thirdParty)) {
  if (name.endsWith('.txt') && name !== 'README.txt') {
    await copyFile(join(thirdParty, name), join(dist, 'licenses', name));
  }
}
console.log('dist/ ready');
