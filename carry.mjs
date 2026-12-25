import { chromium, devices } from '@playwright/test'; import fs from 'fs'; import { execFileSync } from 'child_process';
const B='http://localhost:3960', MAIL='http://localhost:3961', run=Date.now().toString(36), PW='Walk-'+run+'-Pass-9x', CONFIRM=process.argv[2]==='confirm';
fs.mkdirSync('out',{recursive:true}); let failed=0;
const sql=q=>execFileSync('docker',['compose','exec','-T','postgres','psql','-U','whity','-d','whity_core','-Atc',q]).toString().trim();
// Nothing half made: every workspace has an active owner, every account an address and a place.
const halves=()=>sql(`SELECT (SELECT count(*) FROM tenants t WHERE t.name LIKE '%${run}%' AND NOT EXISTS (SELECT 1 FROM memberships m WHERE m.tenant_id=t.id AND m.status='active')),(SELECT count(*) FROM profiles p WHERE NOT EXISTS (SELECT 1 FROM profile_emails e WHERE e.profile_id=p.id)),(SELECT count(*) FROM profile_emails e WHERE e.email LIKE '%${run}%' AND NOT EXISTS (SELECT 1 FROM memberships m WHERE m.profile_id=e.profile_id))`);
const BEFORE=halves(); console.log('there before the walk (no owner|no address|no place):',BEFORE);
// This throwaway copy only: many sign-ups from one address are the walk itself.
const again=()=>sql("DELETE FROM shared_store WHERE store_key LIKE '%register%'");
const made=n=>Number(sql(`SELECT count(*) FROM tenants WHERE name='${n}'`));
const USERPW=/^INITIAL_USER_PASSWORD=(.*)$/m.exec(fs.readFileSync('.env','utf8'))[1];
const T={
 ar:{unreadable:'هذا الرابط ناقص أو قديم',expired:'وانتهت المدة',taken:'لهذا البريد حساب بالفعل',already:'ما بنيته مخصّص لمساحة عمل جديدة',drop:'انقطع الاتصال، فلا نعرف',applyDrop:'انقطع الاتصال قبل أن ينتهي',here:'محفوظ في هذا المتصفح',set:/أعدّه الآن/,name:'متجر',many:'جرت محاولات تسجيل كثيرة',home:'انتقل إلى الصفحة الرئيسية',no:'يتولى إعداد مساحة العمل هذه',again:/حاول/,wDemo:'ما بنيته في العرض التجريبي محفوظ',wDrop:'إن كانت مساحة عملك قد أُنشئت فستدخل',wOut:/.+/},
 en:{unreadable:'This link is incomplete or too old',expired:'that time has passed',taken:'This email already has an account',already:'What you built is for a new workspace',drop:'The connection dropped, so we',applyDrop:'The connection dropped before it finished',here:'kept in this browser',set:/^Set it up$/,name:'Shop',many:'Too many sign-ups were tried',home:'Go to the home page',no:'This workspace is set up by the people',again:/^Try again$/,wDemo:'What you built in the demo is waiting',wDrop:'if your workspace was already made',wOut:/.+/}};
const browser=await chromium.launch();
async function lang(l){
  const x=T[l], phone=l==='ar'; const lines=[]; let i=0;
  const ctx=async()=>{const c=await browser.newContext(phone?{...devices['iPhone 13'],defaultBrowserType:undefined,locale:'ar'}:{viewport:{width:1280,height:800},locale:'en'});const p=await c.newPage();p.setDefaultTimeout(20000);p.on('pageerror',e=>lines.push('  PAGEERROR '+e.message.slice(0,160)));return p};
  const link=(name,more={})=>B+'/register#setup='+Buffer.from(JSON.stringify({v:1,kind:'shop',name,theme:'desert',limit:40,lang:l,...more})).toString('base64url');
  const id=()=>`${l}${++i}-${run}`;
  const fill=async(p,email,name)=>{const n=p.locator('#tenantName');await n.waitFor();if(name!==undefined)await n.fill(name);await p.locator('#email').fill(email);await p.locator('#password').fill(PW)};
  const send=p=>p.locator('button[type=submit]').click();
  const left=p=>p.waitForURL(u=>!u.pathname.startsWith('/register'),{timeout:30000});
  const says=async(p,text)=>{await p.getByText(text).first().waitFor({state:'visible'});
    const over=await p.evaluate(()=>document.documentElement.scrollWidth-innerWidth), dir=await p.evaluate(()=>document.documentElement.dir);
    if(over>0)throw Error('sideways scroll '+over); if((dir==='rtl')!==(l==='ar'))throw Error('direction '+dir);
    lines.push('  said: '+(await p.getByText(text).first().innerText()).replace(/\s+/g,' ').slice(0,260))};
  const ready=async p=>{const d=p.locator('[role=dialog]').last();await d.getByTestId('demo-setup-note').waitFor();return d};
  const confirm=async p=>{await (await ready(p)).getByRole('button',{name:x.set}).click()};
  const signIn=async(p,email,pass=PW)=>{await p.goto(B+'/login');const pw=p.locator('#password');if(!await pw.isVisible({timeout:4000}).catch(()=>false)){await p.waitForTimeout(2500)}await p.locator('#email').fill(email);await pw.fill(pass);await p.locator('form button[type=submit]').click();await p.waitForURL(u=>!u.pathname.startsWith('/login'),{timeout:30000})};
  const test=async(name,f)=>{again();const p=await ctx();lines.push(`\n# ${name}`);try{await f(p);const h=halves();if(h!==BEFORE)throw Error('half made '+h);lines.push('  PASS')}catch(e){failed++;lines.push('  FAIL '+e.message.split('\n').slice(0,3).join(' ')+' at '+p.url())}
    await p.screenshot({path:`out/${CONFIRM?'confirm-':''}${l}-${name.replace(/\W+/g,'_')}.png`,fullPage:true}).catch(()=>{});await p.context().close()};
  const signUp=async(p,email,name)=>{await p.goto(link(name));await p.getByTestId('registration-demo').waitFor();await fill(p,email);await send(p)};

  if(CONFIRM){
    await test('confirm in the same browser',async p=>{const k=id(),name=`${x.name} ${k}`,email=`${k}@example.test`;await signUp(p,email,name);await says(p,x.here);
      let url;for(let n=0;n<30&&!url;n++){const s=await (await fetch(`${MAIL}/api/v1/search?query=${encodeURIComponent('to:'+email)}`)).json();for(const m of s.messages??[]){const b=await (await fetch(`${MAIL}/api/v1/message/${m.ID}`)).json();url??=/http:\/\/localhost:3960\/verify-email\?token=[^\s"<&)]+/.exec(b.Text+' '+b.HTML)?.[0]}if(!url)await new Promise(r=>setTimeout(r,1000))}
      if(!url)throw Error('no confirmation email');await p.goto(url);await p.waitForTimeout(2500);await signIn(p,email);await confirm(p);await p.waitForURL(u=>!u.pathname.startsWith('/setup'));if(made(name)!==1)throw Error('made '+made(name))});
    await test('link opened again before confirming',async p=>{const k=id(),name=`${x.name} ${k}`,email=`${k}@example.test`;await signUp(p,email,name);await says(p,x.here);await p.goto('about:blank');await signUp(p,email,name);await says(p,x.taken);if(made(name)!==1)throw Error('made '+made(name))});
  } else {
    await test('link cut short',async p=>{await p.goto(link('x').slice(0,-9));await says(p,x.unreadable)});
    await test('link of another version',async p=>{await p.goto(link('x',{v:2}));await says(p,x.unreadable)});
    await test('kept too long, then a normal sign-up',async p=>{const k=id(),name=`${x.name} ${k}`;await p.goto(link('x'));await p.getByTestId('registration-demo').waitFor();await p.evaluate(()=>{const s=JSON.parse(localStorage['whity.demoSetup']);s.at-=8*864e5;localStorage['whity.demoSetup']=JSON.stringify(s)});await p.goto(B+'/register');await says(p,x.expired);await fill(p,`${k}@example.test`,name);await send(p);await left(p);if(await p.getByTestId('demo-setup-note').count())throw Error('old setup offered')});
    await test('link opened in two tabs, both sent',async p=>{const k=id(),name=`${x.name} ${k}`,email=`${k}@example.test`;const q=await (await ctx());for(const t of [p,q]){await t.goto(link(name));await t.getByTestId('registration-demo').waitFor();await fill(t,email)}
      await send(p);await left(p);await send(q);await says(q,x.taken);if(made(name)!==1)throw Error('made '+made(name));await q.context().close()});
    await test('already has a set-up workspace',async p=>{const k=id(),name=`${x.name} ${k}`,email=`${k}@example.test`;await signUp(p,email,name);await left(p);await confirm(p);await p.waitForURL(u=>!u.pathname.startsWith('/setup'));
      await p.goto('about:blank');await p.goto(link(name));await says(p,x.already);if(made(name)!==1)throw Error('made '+made(name));
      lines.push('  then signed out, link again, other way in');await p.context().clearCookies();await p.goto('about:blank');await p.goto(link('x'));await p.getByTestId('registration-demo').waitFor();await signIn(p,email);await says(p,x.already)});
    await test('signs in with another address',async p=>{const a=id(),b=id();const q=await ctx();await signUp(q,`${b}@example.test`,`${x.name} ${b}`);await left(q);await confirm(q);await q.waitForURL(u=>!u.pathname.startsWith('/setup'));await q.context().close();
      await p.goto(link(`${x.name} ${a}`));await p.getByTestId('registration-demo').waitFor();await signIn(p,`${b}@example.test`);await says(p,x.already);
      lines.push('  then signs up with the first one');await p.context().clearCookies();await p.goto(B+'/register');await p.getByTestId('registration-demo').waitFor();await fill(p,`${a}@example.test`);await send(p);await left(p);await confirm(p);await p.waitForURL(u=>!u.pathname.startsWith('/setup'))});
    await test('sign-up answer lost, tried again',async p=>{const k=id(),name=`${x.name} ${k}`,email=`${k}@example.test`;let n=0;await p.route('**/api/v1/register',async r=>{if(n++===0){await r.fetch();await r.abort('connectionreset')}else await r.continue()});
      await signUp(p,email,name);await says(p,x.drop);await send(p);await says(p,x.taken);if(made(name)!==1)throw Error('made '+made(name));await signIn(p,email);await confirm(p);await p.waitForURL(u=>!u.pathname.startsWith('/setup'))});
    await test('sign-up never arrived, tried again',async p=>{const k=id(),name=`${x.name} ${k}`;let n=0;await p.route('**/api/v1/register',r=>n++===0?r.abort('internetdisconnected'):r.continue());await signUp(p,`${k}@example.test`,name);await says(p,x.drop);if(made(name)!==0)throw Error('made early');await send(p);await left(p);await ready(p);if(made(name)!==1)throw Error('made '+made(name))});
    await test('dropped while signing in after sign-up',async p=>{const k=id(),name=`${x.name} ${k}`,email=`${k}@example.test`;let n=0;await p.route('**/api/v1/login',r=>n++===0?r.abort('connectionreset'):r.continue());await signUp(p,email,name);await p.waitForURL('**/login');await signIn(p,email);await ready(p);if(made(name)!==1)throw Error('made '+made(name))});
    await test('dropped while setting up, done again',async p=>{const k=id(),name=`${x.name} ${k}`;let n=0;await p.route('**/templates/*/apply',async r=>{if(n++===0){await r.fetch();await r.abort('connectionreset')}else await r.continue()});await signUp(p,`${k}@example.test`,name);await left(p);await confirm(p);await says(p,x.applyDrop);await confirm(p);await p.waitForURL(u=>!u.pathname.startsWith('/setup'));const th=sql(`SELECT count(*) FROM tenant_settings s JOIN tenants t ON t.id=s.tenant_id WHERE t.name='${name}' AND s.value LIKE '%desert%'`);if(th!=='1')throw Error('look not saved '+th)});
    await test('dropped while setting up, page reloaded',async p=>{const k=id(),name=`${x.name} ${k}`;await p.route('**/templates/*/apply',async r=>{await r.fetch();await r.abort('connectionreset')});await signUp(p,`${k}@example.test`,name);await left(p);await confirm(p);await says(p,x.applyDrop);await p.reload();await p.getByTestId('demo-setup-notice').waitFor();lines.push('  said: '+await p.getByTestId('demo-setup-notice').innerText())});
    await test('too many sign-ups',async p=>{await p.route('**/api/v1/register',r=>r.fulfill({status:429,headers:{'Retry-After':'3100'},contentType:'application/json',body:'{"error":"Too many attempts. Try again in 52 minutes."}'}));await signUp(p,`${id()}@example.test`,x.name);await says(p,x.many)});
    await test('member without the right, no answer from the server',async p=>{let n=0,sent=0;await p.route('**/api/v1/workspace/templates',r=>n++<2?r.fulfill({status:503,contentType:'application/json',body:'{"error":"down"}'}):r.continue());p.on('request',r=>{if(r.url().includes('/apply'))sent++});
      await p.goto(link(x.name));await p.getByTestId('registration-demo').waitFor();await signIn(p,'user@example.com',USERPW);await p.waitForURL('**/setup/template');await p.getByRole('link',{name:x.home}).waitFor();await p.getByRole('button',{name:x.again}).first().click();await says(p,x.no);
      if(await p.getByRole('button',{name:x.set}).count()||sent)throw Error('setup offered');const s=await p.evaluate(async()=>(await fetch('/api/v1/workspace/templates/blank/apply',{method:'POST',headers:{'Content-Type':'application/json','X-Requested-With':'XMLHttpRequest'},body:'{}'})).status);if(s!==403)throw Error('server said '+s);lines.push('  server refuses the setup: 403');
      await p.getByRole('link',{name:x.home}).click();await p.waitForURL(u=>!u.pathname.startsWith('/setup'))});
    const welcome=async(p,email)=>{const token=execFileSync('docker',['compose','exec','-T','app','php','/dev/stdin',email],{input:fs.readFileSync('mint.php')}).toString().trim();await p.context().addCookies([{name:'workspace_setup_token',value:token,domain:'localhost',path:'/api',httpOnly:true}])};
    await test('welcome after an identity provider, answer lost, tried again',async p=>{const k=id(),name=`${x.name} ${k}`,email=`${k}@example.test`;let n=0;await p.route('**/api/v1/auth/sso/workspace',async r=>{if(r.request().method()==='POST'&&n++===0){await r.fetch();await r.abort('connectionreset')}else await r.continue()});
      await p.goto(link(name));await p.getByTestId('registration-demo').waitFor();await welcome(p,email);await p.goto(B+'/welcome');await says(p,x.wDemo);if(await p.locator('#workspace-name').inputValue()!==name)throw Error('name not filled in');
      await p.getByTestId('welcome-create-submit').click();await says(p,x.wDrop);await p.screenshot({path:`out/${l}-welcome.png`,fullPage:true});await p.getByTestId('welcome-create-submit').click();await p.waitForURL(u=>!u.pathname.startsWith('/welcome'));if(made(name)!==1)throw Error('made '+made(name));await confirm(p);await p.waitForURL(u=>!u.pathname.startsWith('/setup'))});
    await test('welcome timed out',async p=>{await p.goto(B+'/welcome');await p.getByTestId('welcome-expired').waitFor();lines.push('  said: '+(await p.locator('main,body').first().innerText()).replace(/\s+/g,' ').slice(0,200))});
  }
  fs.writeFileSync(`out/${CONFIRM?'confirm-':''}${l}.txt`,lines.join('\n'));return `\n===== ${l}\n`+lines.join('\n');
}
for(const l of ['ar','en'])console.log(await lang(l));
await browser.close(); console.log('\nFAILED',failed); process.exit(failed?1:0);
