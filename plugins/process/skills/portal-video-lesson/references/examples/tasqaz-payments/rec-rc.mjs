// Реестры, запись C — казначей: уведомление, оплата платежей (s08), выгрузка (s09).
// Запускать до утверждения: ждёт всплывающее уведомление «…утверждён… передан на оплату».
// LESSON_DIR=…/registries node registries/rec-rc.mjs <дубль>
import { execFileSync } from 'node:child_process';
import { Rec, launch, sleep } from '../rec.mjs';

const take = process.argv[2];
const SB = 'C:/OSPanel/home/_sandbox/2026-12-04-tasqaz-payments-video';
const PO = `${SB}/registries/files/Платёжное поручение № 1204.pdf`;
const b = await launch();
const r = await Rec.start(b, `r${take}_tre`, 'rc-tre', { url: '/page/finansy/reestry_platezhey/' });
const p = r.page;
try {
await sleep(1500);
const toast = p.getByText('передан на оплату', { exact: false }).first();
if (!process.env.SKIP_TOAST) await toast.waitFor({ state: 'visible', timeout: 300000 });
await sleep(300);

r.seg('s08');
await r.hl(toast.locator('xpath=ancestor::div[contains(@class,"popup") or contains(@class,"notify") or contains(@class,"balloon")][1]'), 3500);
await sleep(3800);
const regCard = p.locator('.main-kanban-item:has-text("ЖК «Северный» — 10 декабря")').locator('.crm-kanban-item-title').first();
await r.click(regCard, { after: 300 });
let f = await r.slider(/reestry_platezhey\/type\/\d+\/details/, 'Платежи');
await r.click(f.getByText('Платежи', { exact: true }).first(), { after: 300 });
await f.locator('.d16-registry__table').first().waitFor({ timeout: 20000 });
await sleep(800);
await r.at(1);
await r.hl(f.locator('.d16-registry__table tbody').first(), 2500);
await sleep(1200);
// платёж — с доски «Платежи», колонка «На оплате» (ссылка из вкладки реестра в автобраузере прячет слайдеры)
await r.click({ x: 221, y: 51 }, { after: 300 }); await sleep(1200);
await r.click(p.locator('.main-buttons-item', { hasText: /^\s*Платежи\s*$/ }).first(), { after: 300 }); await r.idle(800);
await r.click(p.locator('.main-kanban-item:has-text("Бетон М300 — 2 партия")').locator('.crm-kanban-item-title').first(), { after: 300 });
const pay = await r.slider(/\/platezhi\/type\/\d+\/details/, 'Фактическая дата оплаты');
await sleep(800);
await r.move({ x: 600, y: 700 }); await r.wheel(1500, 14);
// блок «Казначей» — в правку
const treBlock = pay.locator('.ui-entity-editor-section', { hasText: 'Фактическая дата оплаты' }).first();
await r.click(treBlock.getByText(/^изменить$/i).first(), { after: 1200 });
const dateInput = pay.locator('input[name=UF_CRM_5_ACTUAL_PAY_DATE]');
await r.click(dateInput, { after: 300 }); await r.type('08.12.2026', 40);
await r.click(pay.getByText('Фактическая дата оплаты', { exact: true }).first(), { after: 300 });
const drop = pay.getByText('Вы можете просто перетащить файл сюда').filter({ visible: true }).first();
const [chooser] = await Promise.all([p.waitForEvent('filechooser', { timeout: 8000 }).catch(() => null), r.click(drop, { after: 200 })]);
if (chooser) await chooser.setFiles(PO);
await sleep(1800);
await r.click(pay.locator('button.ui-btn-success').first(), { after: 300 });
await sleep(2500);
await r.wheel(-1500, 14);
await r.click(pay.getByText('Оплачено', { exact: true }).first(), { after: 400 });
await sleep(2500);
await r.click({ x: 221, y: 51 }, { after: 300 });               // закрыть платёж
await sleep(1200);
await r.at(2);
// второй платёж казначей проводит так же — вне кадра, тем же путём (операция CRM с роботами)
execFileSync('bash', [`${SB}/off.sh`, 'ACTION=pay', `LOGIN=r${take}_tre`, `PAYMENT=${process.env.SECOND_PAYMENT || 'Аренда автокрана — ноябрь'}`,
  'FILE=/opt/www/upload/video_tmp/Платёжное поручение № 1204.pdf'], { stdio: 'inherit' });
await sleep(2500);
await r.click(p.locator('.main-buttons-item', { hasText: 'Реестры платежей' }).first(), { after: 300 }); await r.idle(800);
await r.click(p.locator('.main-kanban-item:has-text("ЖК «Северный» — 10 декабря")').locator('.crm-kanban-item-title').first(), { after: 300 });
f = await r.slider(/reestry_platezhey\/type\/\d+\/details/, 'Платежи');
await r.hl(f.getByText('Оплачено', { exact: true }).first(), 3000);
await r.at(3);
await r.click(f.getByText('Платежи', { exact: true }).first(), { after: 300 });
await f.locator('.d16-registry__table').first().waitFor({ timeout: 20000 });
await r.hl(f.locator('.d16-registry__table').first(), 3000);
await r.endOf(3, 0.6);

// s09 — выгрузка
r.seg('s09');
const exp = f.locator('[data-act=export]').first();
await r.click(exp, { after: 700 });
{ const eb = await exp.boundingBox().catch(() => null); if (eb) await r.hl({ x: eb.x, y: eb.y + eb.height + 2, w: 120, h: 80 }, 3500); }
await r.at(1);
await r.hl(f.locator('.d16-registry__table thead').first(), 3500);
await r.endOf(1, 0.8);
} catch (e) { await r.shot('err'); console.error('FAIL', String(e.message).split(String.fromCharCode(10)).slice(0, 3).join(' | ')); }
await r.stop();
await b.close();
