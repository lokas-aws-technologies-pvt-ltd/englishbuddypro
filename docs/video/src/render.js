const { chromium } = require('playwright');
(async () => {
  const b = await chromium.launch(); const p = await b.newPage({ viewport: { width: 1080, height: 1920 }, deviceScaleFactor: 1 });
  await p.goto('file://' + __dirname + '/slides.html'); await p.waitForTimeout(400);
  for (let i = 1; i <= 10; i++) {
    await p.evaluate(i => show('s' + i), i); await p.waitForTimeout(150);
    const over = await p.evaluate(i => { const s = document.getElementById('s' + i); return [...s.querySelectorAll('*')].filter(e => { const r = e.getBoundingClientRect(); return r.right > 1081 || r.bottom > 1921 || r.left < -1; }).length; }, i);
    if (over) console.log('overflow in', i, over);
    await p.screenshot({ path: `slide${String(i).padStart(2,'0')}.png` });
  }
  for (let n = 0; n <= 22; n++) {
    await p.evaluate(n => show('s10', 'cert_' + String(n).padStart(2,'0') + '.png'), n); await p.waitForTimeout(120);
    await p.screenshot({ path: `s10_${String(n).padStart(2,'0')}.png` });
  }
  await b.close();
})();
