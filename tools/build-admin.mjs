import { build } from 'esbuild';
import { fileURLToPath } from 'node:url';

await build({
  absWorkingDir: fileURLToPath(new URL('..', import.meta.url)),
  entryPoints: { admin: 'ui/admin/index.tsx' },
  bundle: true,
  platform: 'browser',
  format: 'iife',
  target: ['es2022'],
  outdir: 'build',
  minify: true,
  legalComments: 'inline',
  logLevel: 'info',
});
