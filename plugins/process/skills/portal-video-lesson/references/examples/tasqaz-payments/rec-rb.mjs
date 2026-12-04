// Реестры, запись B — генеральный директор утверждает (s07). LESSON_DIR=…/registries node registries/rec-rb.mjs <дубль>
import { Rec, launch, sleep } from '../rec.mjs';

const take = process.argv[2];
const b = await launch();
const r = await Rec.start(b, `r${take}_gen`, 'rb-gen', { url: '/stream/' });
const p = r.page;
try {
await sleep(1500);
r.seg('s07');
const auto = p.locator('a:has-text("Автоматизация")').first();
await r.hl(auto, 1400); await sleep(300);
await r.click(auto, { after: 300 }); await r.idle(600);
await r.hl(p.locator('tr', { hasText: 'Утвердите реестр' }).first(), 2200);
await r.at(1);
await r.click(p.getByText('Приступить').first(), { after: 300 });
let f = await r.slider(/bizproc/, 'Элемент');
await r.click(f.getByText('Элемент', { exact: true }).first(), { after: 300 });
// карточка реестра поверх задания: ждём, пока прогрузится
const card = await r.slider(/reestry_platezhey\/type\/\d+\/details/, 'Платежи', 60000);
await sleep(1000);
await r.click(card.getByText('Платежи', { exact: true }).first(), { after: 300 });
await card.locator('.d16-registry__table').first().waitFor({ timeout: 20000 });
await sleep(800);
{ const th = await card.getByText('Комментарии согласующих', { exact: true }).first().boundingBox().catch(() => null);
  if (th) await r.hl({ x: th.x - 6, y: th.y - 6, w: Math.min(th.width + 200, 420), h: 190 }, 4000); }
await sleep(4000);
await r.click({ x: 221, y: 51 }, { after: 300 });               // закрыть карточку — назад к заданию
await sleep(1200);
f = r.frame();
await r.at(2);
const ok = f.getByText('Утвердить', { exact: true }).first();
await r.hl(ok, 1300); await sleep(600);
await r.click(ok, { after: 300 });
await sleep(2500);
await r.at(3, 0.2);
await r.at(4);
await r.endOf(4, 0.6);
} catch (e) { await r.shot('err'); console.error('FAIL', String(e.message).split(String.fromCharCode(10)).slice(0, 3).join(' | ')); }
await r.stop();
await b.close();
