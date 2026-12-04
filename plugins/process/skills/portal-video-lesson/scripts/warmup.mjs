// Первый вход учебных пользователей: открыть страницы урока и закрыть приветствия и подсказки,
// чтобы их не было в записи (портал запоминает закрытие за пользователем).
//   LESSON_DIR=… node warmup.mjs r2_fin r2_gen r2_tre   — страницы из lesson.warmup
import { mkdirSync } from 'node:fs';
import { launch, loginAs, BASE, LESSON, LESSON_DIR, sleep } from './lib.mjs';

const logins = process.argv.slice(2);
const pages = LESSON.warmup || ['/stream/'];
mkdirSync(`${LESSON_DIR}/shots`, { recursive: true });
const b = await launch();
async function closeAll(page) {
  for (let i = 0; i < 4; i++) {
    const n = await page.evaluate(() => {
      const sels = ['.popup-window-close-icon', '.ui-tour-popup-close', '[class*="popup"] [class*="close"]', '[class*="promo"] [class*="close"]'];
      let c = 0;
      for (const s of sels) document.querySelectorAll(s).forEach((e) => { if (e.offsetParent) { e.click(); c++; } });
      return c;
    });
    if (!n) break; await sleep(800);
  }
}
for (const login of logins) {
  const { ctx, page } = await loginAs(b, login);
  for (const u of pages) {
    await page.goto(BASE + u, { waitUntil: 'domcontentloaded' });
    await page.waitForLoadState('networkidle', { timeout: 4000 }).catch(() => {});
    await sleep(3500); await closeAll(page); await sleep(1500); await closeAll(page);
  }
  await page.screenshot({ path: `${LESSON_DIR}/shots/warm-${login}.png` });
  await ctx.close(); console.log('warm', login, '→', `shots/warm-${login}.png`);
}
await b.close();
