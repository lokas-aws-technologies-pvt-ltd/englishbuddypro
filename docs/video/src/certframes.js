const { chromium } = require('playwright');
(async () => {
  const b = await chromium.launch(); const p = await b.newPage({ viewport: { width: 794, height: 1123 }, deviceScaleFactor: 1.4 });
  await p.goto('file://' + __dirname + '/cert.html'); await p.waitForTimeout(300);
  for (const n of [0,1,2,3,4,5,6,7,8,9,10,11,12,13,14,15,16,17,18,19,20,21,22]) {
    await p.evaluate(n => fillStars(n), n);
    await p.locator('.page').screenshot({ path: `cert_${String(n).padStart(2,'0')}.png` });
  }
  await b.close();
})();
