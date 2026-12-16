// Renders certificate.html to a PNG preview and an A4 PDF in this folder.
// Run from anywhere: node docs/certificate/render.js   (needs Playwright + Chromium)
const { chromium } = require('playwright');
const path = require('path');
(async () => {
  const D = __dirname + path.sep;
  const b = await chromium.launch();
  const p = await b.newPage({ viewport: { width: 794, height: 1123 }, deviceScaleFactor: 2 });
  await p.goto('file://' + D + 'certificate.html'); await p.waitForTimeout(300);
  await p.locator('.page').screenshot({ path: D + 'certificate-preview.png' });
  const fits = await p.evaluate(() => { const pg = document.querySelector('.page'); return [pg.scrollHeight <= pg.clientHeight + 1, pg.scrollWidth <= pg.clientWidth + 1]; });
  console.log('fits page', fits);
  await p.pdf({ path: D + 'English-Buddy-Effort-Certificate.pdf', width: '210mm', height: '297mm', printBackground: true, pageRanges: '1' });
  await b.close();
})();
