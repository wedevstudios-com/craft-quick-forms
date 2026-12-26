/*
 * The committed builder bundle is what its source builds to, so nobody ships an old one.
 */
import assert from 'node:assert/strict';
import { mkdtempSync, readFileSync, readdirSync, rmSync } from 'node:fs';
import { tmpdir } from 'node:os';
import path from 'node:path';
import { test } from 'node:test';
import { fileURLToPath } from 'node:url';
import { build } from 'vite';

const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../..');
const committed = path.join(root, 'src/web/assets/builder/dist');

test('the committed builder bundle matches its source', async () => {
  const fresh = mkdtempSync(path.join(tmpdir(), 'qf-builder-'));
  try {
    await build({
      configFile: path.join(root, 'builder/vite.config.mjs'),
      logLevel: 'silent',
      build: { outDir: fresh, emptyOutDir: true },
    });
    assert.deepEqual(readdirSync(fresh).sort(), readdirSync(committed).sort());
    for (const file of readdirSync(fresh)) {
      assert.equal(
        readFileSync(path.join(committed, file), 'utf8'),
        readFileSync(path.join(fresh, file), 'utf8'),
        `${file} is out of date: run npm run build`,
      );
    }
  } finally {
    rmSync(fresh, { recursive: true, force: true });
  }
});
