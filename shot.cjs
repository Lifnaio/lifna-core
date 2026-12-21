const { chromium } = require('playwright');
(async () => {
  const [,, out, theme, width, ...paths] = process.argv;
  const b = await chromium.launch();
  const ctx = await b.newContext({ viewport: { width: +width, height: 900 }, colorScheme: theme });
  try { require('/tmp/shots/icons.js')(ctx); } catch (e) {}
  const p = await ctx.newPage();
  await p.goto('http://127.0.0.1:8130/login');
  await p.fill('input[name=email]', 'owner@demo.lifna.test');
  await p.fill('input[name=password]', 'demo-password-for-local-tests');
  await Promise.all([p.waitForNavigation(), p.click('button[type=submit]')]);
  let i = 0;
  for (const path of paths) {
    await p.goto('http://127.0.0.1:8130' + path);
    const h = await p.evaluate(() => document.documentElement.scrollHeight);
    await p.setViewportSize({ width: +width, height: Math.min(h, 4000) });
    await p.screenshot({ path: `${out}-${i++}.png` });
  }
  await b.close();
})();
