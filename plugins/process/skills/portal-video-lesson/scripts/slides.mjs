// Запись слайдов урока: LESSON_DIR=… node slides.mjs s01 s02 … → raw/slide-<id>.webm + .json (формат как у Rec).
// Слайды — <LESSON_DIR>/slides.html (шаблон — assets/slides.html): элементы data-at=<номер фразы> появляются по озвучке.
import { readFileSync, writeFileSync, mkdirSync, renameSync, existsSync } from 'node:fs';
import { launch, LESSON_DIR as ROOT } from './lib.mjs';

const T = JSON.parse(readFileSync(`${ROOT}/audio/timings.json`, 'utf8'));
const b = await launch();
for (const id of process.argv.slice(2)) {
  const starts = T[id].sentences.map((s) => s.start);
  const name = `slide-${id}`; mkdirSync(`${ROOT}/raw/${name}`, { recursive: true });
  const ctx = await b.newContext({ viewport: { width: 1920, height: 1080 }, recordVideo: { dir: `${ROOT}/raw/${name}`, size: { width: 1920, height: 1080 } } });
  const t0 = Date.now(); const page = await ctx.newPage();
  await page.goto(`file:///${ROOT}/slides.html?scene=${id}&t=${encodeURIComponent(JSON.stringify(starts))}`);
  await page.waitForTimeout(800);
  const start = (Date.now() - t0) / 1000; await page.evaluate(() => window.go());
  await page.waitForTimeout((T[id].duration + 1.2) * 1000);
  const end = (Date.now() - t0) / 1000;
  const v = page.video(); await ctx.close(); const p = await v.path();
  const out = `${ROOT}/raw/${name}.webm`; if (existsSync(out)) renameSync(out, out + '.' + Date.now() + '.bak'); renameSync(p, out);
  writeFileSync(`${ROOT}/raw/${name}.json`, JSON.stringify([{ scene: id, from: 0, start, end, audioOffset: 0 }]));
  console.log('saved', name, start.toFixed(2), end.toFixed(2));
}
await b.close();
