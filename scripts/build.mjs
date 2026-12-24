/**
 * npm run build: builds the frontend without a moment in which the live site has none. Vite by itself
 * empties public/build first, so pages opened during the build fail ("Vite manifest not found").
 * Here it builds next to it; the new files go in beside the old ones, and the manifest, which
 * decides what pages load, is swapped last in one step. A failed build changes nothing.
 * Files of earlier builds stay a week, for pages still open on them.
 */
import { copyFileSync, existsSync, mkdirSync, readdirSync, renameSync, rmSync, statSync, unlinkSync, utimesSync } from 'node:fs';
import { join } from 'node:path';
import { build } from 'vite';

const LIVE = 'public/build';
const NEXT = 'public/build.next';
const KEEP_DAYS = 7;

await build({ build: { outDir: NEXT, emptyOutDir: true } });
if (!existsSync(join(NEXT, 'manifest.json'))) throw new Error('The build made no manifest.json: nothing changed.');

const now = new Date();
mkdirSync(join(LIVE, 'assets'), { recursive: true });
for (const file of readdirSync(join(NEXT, 'assets'))) {
    const from = join(NEXT, 'assets', file);
    const to = join(LIVE, 'assets', file);
    // Names carry a hash of the content: one that is there already is only marked as in use.
    if (existsSync(to) && statSync(to).size === statSync(from).size) utimesSync(to, now, now);
    else copyFileSync(from, to);
}
renameSync(join(NEXT, 'manifest.json'), join(LIVE, 'manifest.json'));
rmSync(NEXT, { recursive: true, force: true });

for (const file of readdirSync(join(LIVE, 'assets'))) {
    const path = join(LIVE, 'assets', file);
    if (now - statSync(path).mtime > KEEP_DAYS * 24 * 3600 * 1000) unlinkSync(path);
}
