import { chromium, devices } from '@playwright/test'; import fs from 'fs';
const B='http://localhost:3960', run=Date.now().toString(36), PW='Walk-'+run+'-Pass-9x';
fs.mkdirSync('out',{recursive:true});
const N={shop:'متجر المثال',office:'مكتب المثال',bakery:'مخبز المثال'}, TH={shop:'citrus',office:'ink',bakery:'desert'};
const browser=await chromium.launch();
// What a person sees or hears on the page, with the English left in it.
const read=()=>{
  const seen=e=>e.checkVisibility({checkOpacity:true,checkVisibilityCSS:true});
  const t=[],w=document.createTreeWalker(document.body,NodeFilter.SHOW_TEXT);
  while(w.nextNode()){const e=w.currentNode.parentElement,s=w.currentNode.data.trim();if(s&&e&&!e.closest('script,style,noscript')&&seen(e))t.push(s)}
  for(const e of document.querySelectorAll('[aria-label],[placeholder],[title],[alt]'))if(seen(e))for(const a of ['aria-label','placeholder','title','alt'])if(e.getAttribute(a))t.push(`{${a}} ${e.getAttribute(a)}`);
  const strip=s=>s.replace(/^\{[a-z-]+\} /,'').replace(/\S+@\S+|https?:\S+|Whity|iPhone|iPad|Safari|Android|PDF|CSV|Excel|QR|USD|JOD/g,'');
  return {dir:document.documentElement.dir,over:document.documentElement.scrollWidth-innerWidth,
    english:[...new Set(t.filter(s=>/[A-Za-z]{2,}/.test(strip(s))))].slice(0,60),
    text:t.filter(s=>!s.startsWith('{')).join(' | ').slice(0,1800),
    actions:[...document.querySelectorAll('button,a[href],[role=tab],[role=switch],input,select,textarea')].filter(seen).map(e=>`${e.tagName.toLowerCase()}${e.id?'#'+e.id:''}${e.disabled?'(off)':''}:${(e.innerText||e.getAttribute('aria-label')||e.placeholder||e.name||'').trim().replace(/\s+/g,' ').slice(0,60)}${e.getAttribute('href')?' -> '+e.getAttribute('href'):''}`).slice(0,70)};
};
async function one(kind){
  const lines=[],say=(...a)=>lines.push(a.join(' ')); let n=0;
  const c=await browser.newContext({...devices['iPhone 13'],defaultBrowserType:undefined,locale:'ar'}); const p=await c.newPage(); p.setDefaultTimeout(15000);
  let bad=[]; p.on('response',r=>{if(r.status()>=400&&r.url().includes('/api/'))bad.push(r.request().method()+' '+r.url().replace(B,'')+' '+r.status())}); p.on('pageerror',e=>bad.push('PAGEERROR '+e.message.slice(0,160)));
  const look=async(name)=>{await p.waitForLoadState('networkidle',{timeout:8000}).catch(()=>{});await p.waitForTimeout(700);const r=await p.evaluate(read);n++;
    say(`\n## ${n} ${name} ${p.url().replace(B,'')} dir=${r.dir} over=${r.over}`);if(bad.length)say('BAD',[...new Set(bad)].join(' ; '));bad=[];say('ENGLISH',JSON.stringify(r.english));say('TEXT',r.text);say('ACTIONS',r.actions.join(' ¦ '));await p.screenshot({path:`out/${kind}-${String(n).padStart(2,'0')}-${name.replace(/\W+/g,'_')}.png`,fullPage:true});return r};
  const step=async(name,f)=>{try{await f()}catch(e){say(`\n!! ${name} FAILED ${e.message.split('\n').slice(0,3).join(' ')}`);await look(name+'-failed').catch(()=>{})}};
  const o={v:1,kind,name:`${N[kind]} ${run.slice(-4)}`,theme:TH[kind],lang:'ar'}; if(kind!=='office')o.limit=40;
  await step('signup',async()=>{
    await p.goto(B+'/register#setup='+Buffer.from(JSON.stringify(o)).toString('base64url'));await p.getByTestId('registration-demo').waitFor();await look('register');
    await p.locator('input[type=email]').fill(`${kind}-${run}@example.test`);await p.locator('#displayName').fill('ليلى المثال');await p.locator('input[type=password]').first().fill(PW);await p.locator('button[type=submit]').click();
    await p.waitForURL(u=>!u.pathname.startsWith('/register'),{timeout:30000});await look('after signup');});
  await step('setup',async()=>{
    const d=p.locator('[role=dialog]').last();await d.waitFor({timeout:8000});
    await d.locator('button').filter({hasText:/جهّز|إعداد|أعد|ابدأ|هيّئ/}).last().click();
    await p.waitForURL(u=>!u.pathname.startsWith('/setup/template'),{timeout:30000});await look('after setup');});
  await step('home',async()=>{await p.goto(B+'/dashboard');await look('home');const d=p.getByTestId('app-switch');if(await d.count()){await p.keyboard.press('Escape');await look('home closed')}});
  await step('more',async()=>{await p.goto(B+'/more');await look('more')});
  const dlg=()=>p.locator('[role=dialog]').last();
  const btn=(re,root=p)=>root.locator('button:visible,a:visible').filter({hasText:re});
  const pick=async(id)=>{await p.locator('#'+id).click();await look('pick '+id);await p.locator('[role=option]:visible,[cmdk-item]:visible').first().click()};
  const contact=()=>step('contact',async()=>{await p.goto(B+'/contacts');await btn(/جهة اتصال جديدة/).first().click();await dlg().waitFor();await look('contact form');
    await dlg().locator('input[type=text]:visible,input:not([type]):visible').first().fill('زبون المثال');await btn(/^(حفظ|احفظ|إضافة|أضف|إنشاء|أنشئ)/,dlg()).last().click();await p.waitForTimeout(2500);await look('contact saved')});
  if(kind==='shop'){
    await step('invoice without customers',async()=>{await p.goto(B+'/money/invoices/new');await look('invoice empty')});
    await contact();
    await step('invoice',async()=>{await p.goto(B+'/money/invoices/new');await pick('invoice-customer');await p.locator('#invoice-line-i1-description').fill('هدية المثال');await p.locator('#invoice-line-i1-quantity').fill('2');await p.locator('#invoice-line-i1-price').fill('15');await btn(/احفظ المسودة/).click();await p.waitForURL(/invoices\/\d+/);await look('invoice draft');
      await btn(/^أصد/).first().click();await p.waitForTimeout(1500);await look('invoice issue');if(await dlg().count())await btn(/أصد|إصدار/,dlg()).last().click();await p.waitForTimeout(2500);await look('invoice issued')});
  }
  if(kind==='bakery')await step('item',async()=>{await p.goto(B+'/inventory');await btn(/صنف جديد/).first().click();await p.waitForTimeout(1500);await look('item form');
    await dlg().locator('input:visible').first().fill('طحين المثال');await btn(/^(حفظ|احفظ|إضافة|أضف|إنشاء|أنشئ)/,dlg()).last().click();await p.waitForTimeout(2500);await look('item saved')});
  if(kind==='bakery'){await step('place',async()=>{await p.goto(B+'/inventory');await btn(/^المزيد$/).first().click();await p.waitForTimeout(600);await look('stock more');await p.locator('[role=menuitem]:visible,[role=menuitemradio]:visible,[role=option]:visible').filter({hasText:/المواقع|الأماكن/}).first().click();await p.waitForTimeout(1500);await look('places');
    await btn(/موقع جديد/).first().click();await p.waitForTimeout(800);await look('place form');await dlg().locator('input:visible').first().fill('المطبخ');await btn(/^(حفظ|احفظ|إضافة|أضف|إنشاء|أنشئ)/,dlg()).last().click();await p.waitForTimeout(2000);await look('place saved')});
   await step('stock',async()=>{await p.goto(B+'/inventory/items/1');await look('item again');await p.getByTestId('item-adjust').click();await p.waitForTimeout(1000);await look('stock form')});
   await step('booking',async()=>{await p.goto(B+'/calendar/services');await look('services');await btn(/خدمة/).first().click();await p.waitForTimeout(1200);await look('service form')})}
  if(kind==='office'){await contact();await step('quote',async()=>{await p.goto(B+'/sales/quotes/new');await pick('quote-customer');await p.locator('#quote-line-l1-description').fill('استشارة المثال');await p.locator('#quote-line-l1-quantity').fill('1');await p.locator('#quote-line-l1-price').fill('200');await btn(/حفظ المسودة/).click();await p.waitForURL(/quotes\/\d+/);await look('quote draft');
    await btn(/إرسال|أرسل/).first().click();await p.waitForTimeout(1500);await look('quote send');await btn(/أنشئ الرابط/,dlg()).last().click();await p.waitForTimeout(2500);await look('quote sent')})}
  await step('create sheet',async()=>{await p.goto(B+'/dashboard');await p.getByRole('button',{name:'إنشاء'}).last().click();await p.waitForTimeout(1200);await look('create')});
  for(const l of ['/chat','/settings','/admin/roles','/admin/x/calendar-commission','/settings/signed-in','/admin/mcp-tools'])await step(l,async()=>{await p.goto(B+l);await look(l)});
  fs.writeFileSync(`out/${kind}.txt`,lines.join('\n')); await c.close(); return lines.filter(l=>/^\n(##|!!)|^BAD|^ENGLISH/.test(l)).join('\n');
}
for(const r of await Promise.allSettled(Object.keys(N).map(one)))console.log(r.value??r.reason);
await browser.close();
