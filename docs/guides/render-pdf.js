const { chromium } = require('playwright');
(async () => { const b = await chromium.launch(); const p = await b.newPage({ viewport:{width:794,height:1123} });
 await p.goto('file://'+process.argv[2]); await p.waitForTimeout(600);
 await p.addStyleTag({content:'body{background:#fff!important;padding:0!important}.sheet{max-width:none!important}'});
 await p.pdf({path:process.argv[3],format:'A4',printBackground:true,margin:{top:'8mm',bottom:'8mm',left:'8mm',right:'8mm'}});
 await b.close(); })();
