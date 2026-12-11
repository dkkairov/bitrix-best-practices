// Движок записи сцен: курсор, подсветка кликов и элементов, синхронизация с озвучкой (audio/timings.json).
// Видео пишет Playwright (recordVideo, 1920×1080); метки сегментов — raw/<имя>.json, монтаж режет по ним.
// Маскировка кадра (названия, тестовый мусор, промо) — из lesson.json: mask, junk, hide, hideSelectors.
import { readFileSync, writeFileSync, mkdirSync, renameSync, existsSync } from 'node:fs';
import { launch, loginAs, BASE, LESSON, LESSON_DIR, sleep } from './lib.mjs';

export { BASE, launch, sleep, LESSON, LESSON_DIR };
const ROOT = LESSON_DIR;
export const T = existsSync(`${ROOT}/audio/timings.json`) ? JSON.parse(readFileSync(`${ROOT}/audio/timings.json`, 'utf8')) : {};
if (process.env.FAKE_T) {
  // репетиция без озвучки: длительность фразы — по числу знаков
  for (const s of JSON.parse(readFileSync(`${ROOT}/narration.json`, 'utf8')).scenes) {
    if (T[s.id]) continue;
    let t = 0; T[s.id] = { sentences: s.text.map((text) => { const L = text.length * 0.065; const r = { text, start: t, end: t + L }; t += L + 0.45; return r; }) };
  }
}

const CFG = {
  mask: LESSON.mask || [],                                   // [[было, стало], …] — видимые названия без вендора и стенда
  junk: LESSON.junk || '^TEST ',                             // элементы селекторов (старый bx-finder), которые скрыть
  junkAny: LESSON.junkAny || '',                             // те же списки, совпадение в любом месте (настоящие данные клиента на стенде)
  hide: LESSON.hide || 'мобильном приложении|стали удобнее|Добавьте описание для стадии',   // промо-попапы по тексту
  hideSelectors: LESSON.hideSelectors || ['.crm-tracking-entity-details-banner'],
  chatAllow: LESSON.chatAllow || '',                         // мессенджер: какие чаты списка оставить (учебные роли), остальные скрыть
};

// Скрипт во всех фреймах (и в слайдерах): маскировка названий, скрытие мусора и промо.
const INIT = `(() => {
  const CFG = ${JSON.stringify(CFG)};
  const JUNK = new RegExp(CFG.junk), HIDE = new RegExp(CFG.hide), ANY = CFG.junkAny ? new RegExp(CFG.junkAny, 'i') : null;
  const CHAT = CFG.chatAllow ? new RegExp(CFG.chatAllow) : null;
  const firsts = CFG.mask.map(([a]) => a);
  const fix = (root) => {
    if (firsts.length) {
      const w = document.createTreeWalker(root, NodeFilter.SHOW_TEXT);
      let n; while ((n = w.nextNode())) {
        let v = n.nodeValue; if (!v || !firsts.some((a) => v.includes(a))) continue;
        for (const [a, b] of CFG.mask) v = v.split(a).join(b);
        // та же строка — не писать: запись даёт мутацию characterData → fix → снова запись (вечный цикл, страница
        // виснет); так бывает, если замена содержит исходную строку или проверка шире замен
        if (v !== n.nodeValue) n.nodeValue = v;
      }
      let t = document.title; for (const [a, b] of CFG.mask) t = t.split(a).join(b); if (t !== document.title) document.title = t;
    }
    document.querySelectorAll('.bx-finder-box-item-t7').forEach((el) => { if (JUNK.test((el.textContent || '').trim())) el.style.display = 'none'; });
    // новые списки: ui-selector (проект, привязки) и выпадающий поиск компании в карточке — строки прошлых дублей и
    // настоящие объекты клиента, импортированные на стенд (junkAny)
    document.querySelectorAll('.ui-selector-item-box, .ui-dropdown-item').forEach((el) => {
      const t = (el.textContent || '').trim();
      if (JUNK.test(t) || (ANY && ANY.test(t))) el.setAttribute('data-vhide', '1');
    });
    // мессенджер: в списке чатов — только учебные роли; сотрудники стенда с обычными именами в кадр не попадают
    if (CHAT) document.querySelectorAll('.bx-im-list-recent-item__wrap').forEach((el) => {
      const t = ((el.querySelector('.bx-im-chat-title__text') || {}).textContent || '').trim();
      if (t && !CHAT.test(t)) el.setAttribute('data-vhide', '1');
    });
    // промо и баннеры: помечаем атрибутом, прячет CSS с !important — портал показывает их inline-стилем, тоже с !important,
    // поэтому кроме display ещё visibility/opacity
    CFG.hideSelectors.forEach((sel) => document.querySelectorAll(sel).forEach((el) => el.setAttribute('data-vhide', '1')));
    document.querySelectorAll('.popup-window, [class*="promo"], [class*="Promo"], [class*="spotlight"], [class*="ui-tour"]').forEach((el) => {
      if (el.hasAttribute('data-vhide') || !HIDE.test(el.textContent || '')) return;
      let top = el;   // вместе с обёрткой, пока в ней только эта подсказка
      for (let a = el.parentElement; a && a !== document.body; a = a.parentElement) { if ((a.textContent || '').length < 900) top = a; else break; }
      top.setAttribute('data-vhide', '1');
    });
  };
  const start = () => {
    const hs = document.createElement('style');
    hs.textContent = '[data-vhide]{display:none!important;visibility:hidden!important;opacity:0!important;pointer-events:none!important}';
    (document.head || document.documentElement).appendChild(hs);
    fix(document.body);
    new MutationObserver(() => fix(document.body)).observe(document.body, { subtree: true, childList: true, characterData: true });
  };
  if (document.body) start(); else document.addEventListener('DOMContentLoaded', start);
  if (window !== window.top) return;
  // курсор, «клик» и подсветка — только в верхнем фрейме, поверх слайдеров
  const css = \`#__cur{position:fixed;left:0;top:0;width:30px;height:30px;z-index:2147483647;pointer-events:none;transform:translate(-3px,-2px);transition:transform .08s}
  #__cur.down{transform:translate(-3px,-2px) scale(.85)}
  .__ring{position:fixed;z-index:2147483646;pointer-events:none;border-radius:50%;border:4px solid #ffb703;width:16px;height:16px;margin:-8px 0 0 -8px;animation:__r .6s ease-out forwards;background:rgba(255,183,3,.25)}
  @keyframes __r{to{width:70px;height:70px;margin:-35px 0 0 -35px;opacity:0}}
  .__hl{position:fixed;z-index:2147483645;pointer-events:none;border:4px solid #ffb703;border-radius:10px;box-shadow:0 0 0 6px rgba(255,183,3,.25),0 0 30px rgba(255,183,3,.6);opacity:0;transition:opacity .35s}
  .__note{position:fixed;z-index:2147483646;pointer-events:none;background:#1f2937;color:#fff;font:600 26px/1.35 Segoe UI,Arial;padding:18px 26px;border-radius:14px;box-shadow:0 10px 40px rgba(0,0,0,.45);opacity:0;transition:opacity .35s;max-width:900px;border-left:8px solid #ffb703}\`;
  const add = () => {
    const st = document.createElement('style'); st.textContent = css; document.head.appendChild(st);
    const c = document.createElement('div'); c.id = '__cur';
    c.innerHTML = '<svg width="30" height="30" viewBox="0 0 24 24"><path d="M4 2l15 11-6.5 1.2L16 21l-3 1.4-3.6-6.8L4 20z" fill="#fff" stroke="#111" stroke-width="1.4" stroke-linejoin="round"/></svg>';
    c.style.left = '960px'; c.style.top = '600px';
    document.body.appendChild(c);
  };
  if (document.body) add(); else document.addEventListener('DOMContentLoaded', add);
  window.__curMove = (x, y) => { const c = document.getElementById('__cur'); if (c) { c.style.left = x + 'px'; c.style.top = y + 'px'; } };
  window.__curClick = (x, y) => { const r = document.createElement('div'); r.className = '__ring'; r.style.left = x + 'px'; r.style.top = y + 'px'; document.body.appendChild(r); setTimeout(() => r.remove(), 700);
    const c = document.getElementById('__cur'); if (c) { c.classList.add('down'); setTimeout(() => c.classList.remove('down'), 160); } };
  window.__hl = (x, y, w, h, ms) => { const d = document.createElement('div'); d.className = '__hl'; Object.assign(d.style, {left: (x-8)+'px', top: (y-8)+'px', width: (w+16)+'px', height: (h+16)+'px'});
    document.body.appendChild(d); requestAnimationFrame(() => d.style.opacity = 1); setTimeout(() => { d.style.opacity = 0; setTimeout(() => d.remove(), 400); }, ms); };
  window.__note = (text, x, y, ms) => { const d = document.createElement('div'); d.className = '__note'; d.textContent = text; Object.assign(d.style, {left: x+'px', top: y+'px'});
    document.body.appendChild(d); requestAnimationFrame(() => d.style.opacity = 1); setTimeout(() => { d.style.opacity = 0; setTimeout(() => d.remove(), 400); }, ms); };
})();`;

export class Rec {
  /**
   * Записать сцену целиком: вход, запись, fn(r), при сбое — скриншот shots/fail-<name>-err.png, видео сохраняется всегда.
   *   await Rec.run('r2_fin', 'ra-fin', { url: '/stream/' }, async (r) => { r.seg('s03'); … });
   */
  static async run(login, name, opts, fn) {
    const b = await launch();
    const r = await Rec.start(b, login, name, opts);
    let ok = true;
    try { await fn(r, r.page); } catch (e) { ok = false; await r.shot('err'); console.error('FAIL', String(e.message).split(String.fromCharCode(10)).slice(0, 3).join(' | ')); }
    await r.stop(); await b.close();
    if (!ok) process.exitCode = 1;
  }

  static async start(browser, login, name, { url } = {}) {
    // вход — вне записи, в запись идёт только сессия
    const { ctx: lctx } = await loginAs(browser, login);
    const state = await lctx.storageState(); await lctx.close();
    mkdirSync(`${ROOT}/raw/${name}`, { recursive: true });
    const ctx = await browser.newContext({
      viewport: { width: 1920, height: 1080 }, locale: 'ru-RU', storageState: state,
      recordVideo: { dir: `${ROOT}/raw/${name}`, size: { width: 1920, height: 1080 } },
    });
    await ctx.addInitScript(INIT);
    const t0 = Date.now();
    const page = await ctx.newPage();
    page.on('dialog', async (d) => { r.lastDialog = d.message(); await d.accept(); });
    const r = new Rec(ctx, page, name, t0);
    if (url) { await page.goto(BASE + url, { waitUntil: 'domcontentloaded' }); await r.idle(); }
    return r;
  }

  constructor(ctx, page, name, t0) {
    Object.assign(this, { ctx, page, name, t0, x: 960, y: 600, segs: [], cur: null });
  }

  async idle(ms = 1500) { await this.page.waitForLoadState('domcontentloaded', { timeout: 15000 }).catch(() => {}); await this.page.waitForLoadState('networkidle', { timeout: 2500 }).catch(() => {}); await sleep(ms); }

  /** Начать сегмент сцены sceneId: дальше at(k) ждёт начала k-й фразы озвучки. */
  seg(sceneId, fromSentence = 0) {
    const now = Date.now();
    if (this.cur) this.cur.end = (now - this.t0) / 1000;
    const base = T[sceneId].sentences[fromSentence].start;
    this.cur = { scene: sceneId, from: fromSentence, start: (now - this.t0) / 1000, audioOffset: base, wall: now, marks: { [fromSentence]: 0 } };
    this.segs.push(this.cur);
  }

  /** Ждать начала фразы k; фактический момент — метка: монтаж ставит фразу туда (голос ждёт действие). */
  async at(k, extra = 0) {
    const s = T[this.cur.scene].sentences[k];
    const target = this.cur.wall + (s.start - this.cur.audioOffset + extra) * 1000;
    const wait = target - Date.now(); if (wait > 0) await sleep(wait);
    // предыдущая фраза должна успеть прозвучать: сдвиг копится, если действие опоздало
    const prev = this.cur.marks[k - 1];
    const prevEnd = prev !== undefined ? prev + (T[this.cur.scene].sentences[k - 1].end - T[this.cur.scene].sentences[k - 1].start) + 0.35 : 0;
    let t = (Date.now() - this.cur.wall) / 1000;
    if (t < prevEnd) { await sleep((prevEnd - t) * 1000); t = prevEnd; }
    this.cur.marks[k] = t;
  }

  /** Дождаться конца озвучки сегмента (до фразы toSentence включительно) + хвост. */
  async endOf(k, tail = 0.6) {
    const s = T[this.cur.scene].sentences[k];
    const m = this.cur.marks[k] ?? (s.start - this.cur.audioOffset);
    const target = this.cur.wall + (m + (s.end - s.start) + tail) * 1000;
    const wait = target - Date.now(); if (wait > 0) await sleep(wait);
  }

  frame() { const fs = this.page.frames().filter((f) => f.url().includes('IFRAME=Y')); return fs[fs.length - 1]; }

  /** Дождаться слайдера, чей URL подходит под re, и признака готовности (текст или селектор) внутри. */
  async slider(re, ready, timeout = 40000) {
    const t0 = Date.now(); let f = null;
    while (!f && Date.now() - t0 < timeout) {
      f = this.page.frames().filter((x) => x.url().includes('IFRAME=Y') && re.test(x.url())).pop() || null;
      if (!f) await sleep(300);
    }
    if (!f) throw new Error('нет слайдера ' + re);
    // слайдер выезжает анимацией: ждём, пока рамка встанет на место и перестанет двигаться
    const fe = await f.frameElement(); let prev = null;
    for (let i = 0; i < 60; i++) {
      const bb = await fe.boundingBox().catch(() => null);
      if (bb && bb.y < 40 && prev && Math.abs(bb.x - prev.x) < 1 && Math.abs(bb.y - prev.y) < 1) break;
      prev = bb; await sleep(150);
    }
    if (ready) {
      const loc = ready.startsWith('css=') ? f.locator(ready.slice(4)) : f.getByText(ready, { exact: true });
      await loc.first().waitFor({ state: 'visible', timeout: Math.max(5000, timeout - (Date.now() - t0)) });
    }
    await sleep(500);
    return f;
  }

  async box(target, timeout = 10000) {
    if (target && typeof target.x === 'number' && !target.boundingBox) return { x: target.x, y: target.y, width: target.w || 0, height: target.h || 0 };
    await target.scrollIntoViewIfNeeded({ timeout }).catch(() => {});
    const b = await target.boundingBox({ timeout });
    if (!b) throw new Error('нет bbox у цели');
    return b;
  }

  async move(target, { dur } = {}) {
    const b = await this.box(target);
    const tx = b.x + (b.width ? Math.min(b.width / 2, 120) : 0), ty = b.y + (b.height ? b.height / 2 : 0);
    const dist = Math.hypot(tx - this.x, ty - this.y);
    const ms = dur ?? Math.min(900, Math.max(280, dist * 0.7));
    const n = Math.max(8, Math.round(ms / 16));
    const sx = this.x, sy = this.y;
    for (let i = 1; i <= n; i++) {
      const t = i / n, e = t < 0.5 ? 4 * t * t * t : 1 - Math.pow(-2 * t + 2, 3) / 2;
      const x = sx + (tx - sx) * e, y = sy + (ty - sy) * e;
      await this.page.mouse.move(x, y);
      await this.page.evaluate(([a, c]) => window.__curMove && window.__curMove(a, c), [x, y]);
    }
    this.x = tx; this.y = ty;
    return { x: tx, y: ty };
  }

  /** el: true — клик по самому элементу (многострочные ссылки: центр рамки попадает между строк). */
  async click(target, { pause = 250, after = 600, el = false } = {}) {
    const p = await this.move(target);
    await sleep(pause);
    await this.page.evaluate(([a, c]) => window.__curClick && window.__curClick(a, c), [p.x, p.y]);
    if (el && target.click) await target.click(); else await this.page.mouse.click(p.x, p.y);
    await sleep(after);
  }

  async type(text, delay = 55) { await this.page.keyboard.type(text, { delay }); }

  /** Подсветка — косметика: промах не роняет запись, а пишется в журнал. */
  async hl(target, ms = 1800) {
    try {
      const b = await this.box(target, 3000);
      await this.page.evaluate(([x, y, w, h, m]) => window.__hl && window.__hl(x, y, w, h, m), [b.x, b.y, b.width, b.height, ms]);
    } catch (e) { console.log('hl miss:', String(e.message).split('\n')[0]); }
  }

  async shot(tag) { mkdirSync(`${ROOT}/shots`, { recursive: true }); await this.page.screenshot({ path: `${ROOT}/shots/fail-${this.name}-${tag}.png` }).catch(() => {}); }

  async note(text, x, y, ms = 3500) { await this.page.evaluate(([t, a, b, m]) => window.__note && window.__note(t, a, b, m), [text, x, y, ms]); }

  async wheel(dy, steps = 12) { for (let i = 0; i < steps; i++) { await this.page.mouse.wheel(0, dy / steps); await sleep(25); } await sleep(300); }

  async stop() {
    if (this.cur && !this.cur.end) this.cur.end = (Date.now() - this.t0) / 1000;
    const video = this.page.video();
    await this.ctx.close();
    const p = await video.path();
    const out = `${ROOT}/raw/${this.name}.webm`;
    if (existsSync(out)) renameSync(out, `${out}.${Date.now()}.bak`);
    renameSync(p, out);
    writeFileSync(`${ROOT}/raw/${this.name}.json`, JSON.stringify(this.segs.map(({ wall, ...s }) => s), null, 1));
    console.log('saved', out, JSON.stringify(this.segs.map((s) => [s.scene, s.from, s.start.toFixed(2), s.end?.toFixed(2)])));
  }
}
