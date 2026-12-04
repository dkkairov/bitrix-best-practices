// Общее для скриптов урока: настройки урока (lesson.json), вход на стенд под тестовым пользователем.
// Пароли в код не попадают: стенд — из .env стенда (lesson.stand.env), учебные пользователи — из <LESSON_DIR>/.env.
import { readFileSync, existsSync } from 'node:fs';
import { createRequire } from 'node:module';
import { pathToFileURL } from 'node:url';

export const LESSON_DIR = (process.env.LESSON_DIR || '').split(String.fromCharCode(92)).join('/');
if (!LESSON_DIR) throw new Error('LESSON_DIR не задан: папка урока с lesson.json');
export const LESSON = JSON.parse(readFileSync(`${LESSON_DIR}/lesson.json`, 'utf8'));
export const BASE = (LESSON.stand?.url || 'http://localhost:8588').replace(/\/$/, '');

// Playwright: PLAYWRIGHT_MODULE (путь к index.mjs) или пакет из текущего проекта
async function playwright() {
  if (process.env.PLAYWRIGHT_MODULE) return import(pathToFileURL(process.env.PLAYWRIGHT_MODULE).href);
  const req = createRequire(`${process.cwd()}/`);
  return import(pathToFileURL(req.resolve('playwright')).href);
}

function readEnv(file) {
  if (!file || !existsSync(file)) return {};
  return Object.fromEntries(readFileSync(file, 'utf8').split(/\r?\n/).filter((l) => l.includes('=') && !l.startsWith('#'))
    .map((l) => [l.slice(0, l.indexOf('=')).trim(), l.slice(l.indexOf('=') + 1).trim().replace(/^"|"$/g, '')]));
}

export function env() {
  return { ...readEnv(LESSON.stand?.env), ...readEnv(`${LESSON_DIR}/../.env`), ...readEnv(`${LESSON_DIR}/.env`) };
}

export async function launch(opts = {}) {
  const { chromium } = await playwright();
  // на Windows без скачанного Chromium — системный Edge (channel msedge)
  return chromium.launch({ channel: LESSON.stand?.browser ?? 'msedge', headless: opts.headless ?? true });
}

/** Пароль по логину: администратор стенда, учебные пользователи урока (videoLogin), прочие тестовые. */
function passwordFor(login, e) {
  if (login === e.STAND_ADMIN_LOGIN) return e.STAND_ADMIN_PASSWORD;
  if (new RegExp(LESSON.videoLogin || '^[a-z]\\d+_').test(login) && e.VIDEO_USERS_PASSWORD) return e.VIDEO_USERS_PASSWORD;
  return e.STAND_TEST_PASSWORD;
}

/** Новый контекст 1920×1080 и вход под логином (форма входа коробки Битрикс24). */
export async function loginAs(browser, login, ctxOpts = {}) {
  const e = env();
  const ctx = await browser.newContext({ viewport: { width: 1920, height: 1080 }, locale: 'ru-RU', ...ctxOpts });
  const page = await ctx.newPage();
  await page.goto(BASE + '/auth/?login=yes');
  await page.fill('input[name="USER_LOGIN"]', login);
  await page.fill('input[name="USER_PASSWORD"]', passwordFor(login, e) || '');
  await Promise.all([
    page.waitForNavigation({ waitUntil: 'domcontentloaded' }).catch(() => {}),
    page.locator('input[type="submit"], button[type="submit"]').first().click(),
  ]);
  await page.waitForLoadState('networkidle', { timeout: 15000 }).catch(() => {});
  return { ctx, page };
}

export const sleep = (ms) => new Promise((r) => setTimeout(r, ms));
