// Реестры, запись A — финансовый директор: где реестры (s03), создание (s04), платежи (s05), на утверждение (s06).
// LESSON_DIR=…/registries node registries/rec-ra.mjs <дубль>
import { Rec, launch, sleep } from '../rec.mjs';

const take = process.argv[2];
const b = await launch();
const r = await Rec.start(b, `r${take}_fin`, 'ra-fin', { url: '/stream/' });
const p = r.page;
try {
await sleep(1500);

// s03 — где реестры
r.seg('s03');
await r.at(0, 0.2);
await r.click(p.locator('a:has-text("Финансы")').first(), { after: 300 });
await r.idle(500);
const tab = p.locator('.main-buttons-item:has-text("Реестры платежей")').first();
await r.hl(tab, 1400); await sleep(300);
await r.click(tab, { after: 300 }); await r.idle(800);
await r.at(1, 0.2);
await r.hl({ x: 262, y: 186, w: 1588, h: 32 }, 2600);
await r.at(2, 0.2);
await r.move({ x: 1050, y: 380 });
await r.endOf(2, 0.4);

// s04 — создать реестр
r.seg('s04');
await r.click(p.getByText('Создать', { exact: true }).first(), { after: 200 });
await sleep(2500);
let f = r.frame();
await f.locator('input[name=TITLE]').waitFor({ timeout: 20000 });
await r.at(1, 0.1);
await r.click(f.locator('input[name=TITLE]'), { after: 150 });
await r.type('ЖК «Северный» — 10 декабря', 45);
await r.click(f.getByText('выбрать').first(), { after: 700 });
await r.type('Север', 160); await sleep(1600);
const proj = f.getByText('ЖК «Северный»', { exact: true }).first();
for (let i = 0; i < 3 && !(await proj.isVisible().catch(() => false)); i++) { await p.keyboard.press('Backspace'); await sleep(350); await r.type('р', 120); await sleep(1600); }
await r.click(proj, { after: 300 });
await sleep(900);   // форма сдвигается после выбора проекта — координаты берём заново
const dateIn = f.locator('input[name=UF_CRM_7_PLANNED_PAY_DATE]');
await r.click(dateIn, { after: 300 }); await r.type('10.12.2026', 40);
if ((await dateIn.inputValue().catch(() => '')) !== '10.12.2026') await dateIn.fill('10.12.2026');
await r.click(f.getByText(/^Плановая дата оплаты/).first(), { after: 200 });
await r.at(2, 0.1);
await r.hl(f.getByText(/^Проект/).first().locator('xpath=..'), 2200);
await r.at(3, 0.1);
await r.click(f.locator('button.ui-btn-success').first(), { after: 300 });
await sleep(3500); f = r.frame();
await r.hl(f.getByText('Новые', { exact: true }).first(), 2000);
await r.endOf(3, 0.4);

// s05 — добавить платежи
r.seg('s05');
await r.click(f.getByText('Платежи', { exact: true }).first(), { after: 300 });
await sleep(2500);
const pick = f.locator('[data-act=pick]').first();
await r.click(pick, { after: 300 });
await sleep(1800);
await r.at(1, 0.1);
await r.hl(f.locator('[data-role=picker]').first(), 4200);
await r.at(2, 0.1);
for (const t of ['Бетон М300 — 2 партия', 'Аренда автокрана — ноябрь']) {
  await r.click(f.locator('[data-role=picker] tr', { hasText: t }).locator('input[type=checkbox]').first(), { after: 300 });
}
await r.click(f.locator('[data-act=add-selected]').first(), { after: 300 });
await sleep(2500);
await r.at(3, 0.1);
await r.hl(f.locator('.d16-registry__totals').first(), 3000);
await r.at(4, 0.1);
await r.hl(f.locator('[data-act=remove]').first(), 2500);
await r.endOf(4, 0.4);

// s06 — на утверждение
r.seg('s06');
await r.click(f.getByText('Утверждение', { exact: true }).first(), { after: 400 });
await sleep(4500);
await r.at(1, 0.1);
// карточку перечитываем — БП уже перевёл платежи и заблокировал состав
await f.evaluate(() => window.location.reload()); await sleep(1500);
f = await r.slider(/reestry_platezhey\/type\/\d+\/details/, 'Платежи');
await r.click(f.getByText('Платежи', { exact: true }).first(), { after: 300 });
await f.locator('.d16-registry__note').first().waitFor({ timeout: 15000 }).catch(() => {});
await sleep(2500);
await r.hl(f.locator('.d16-registry__note').first(), 3000);
await r.at(2, 0.1);
await r.hl(f.locator('.d16-registry__table td:last-child').first(), 2500);
await r.endOf(2, 0.8);
} catch (e) { await r.shot('err'); console.error('FAIL', String(e.message).split(String.fromCharCode(10)).slice(0, 3).join(' | ')); }
await r.stop();
await b.close();
