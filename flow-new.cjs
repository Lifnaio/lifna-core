const { chromium } = require('playwright');
(async () => {
  const b = await chromium.launch();
  const ctx = await b.newContext({ viewport: { width: 1440, height: 900 } });
  try { require('/tmp/shots/icons.js')(ctx); } catch (e) {}
  const p = await ctx.newPage();
  const shot = async (n) => { const h = await p.evaluate(() => document.documentElement.scrollHeight); await p.setViewportSize({ width: 1440, height: Math.min(h, 3000) }); await p.screenshot({ path: `/tmp/usage/new-${n}.png` }); await p.setViewportSize({ width: 1440, height: 900 }); };
  await p.goto('http://127.0.0.1:8130/login');
  await p.fill('input[name=email]', 'new@demo.lifna.test');
  await p.fill('input[name=password]', 'demo-password-for-local-tests');
  await Promise.all([p.waitForNavigation(), p.click('button[type=submit]')]);
  console.log('after login', p.url());
  await p.goto('http://127.0.0.1:8130/sites/create'); await shot(1);
  await p.click('a[href*="servers/create"]'); await p.waitForLoadState(); console.log('server form', p.url());
  await p.click('[data-provider-option="manual"]'); await shot(2);
  await Promise.all([p.waitForNavigation(), p.click('form[data-server-order] button[type=submit]')]);
  console.log('after add', p.url()); await shot(3);
  await p.goto('http://127.0.0.1:8130/sites/create');
  await p.fill('#name', 'Heron Yoga Studio'); await shot(4);
  await Promise.all([p.waitForNavigation(), p.click('form[data-create-site-form] button[type=submit]')]);
  console.log('after create', p.url()); await p.waitForTimeout(2500); await p.reload(); await shot(5);
  await b.close();
})();
