import { chromium, devices } from '@playwright/test'; import fs from 'fs'; import { read } from './read.mjs';
// An owner sets up a shop and invites two people; each of them walks their own first ten minutes, in Arabic on a phone.
const B='http://localhost:3960', MAIL='http://localhost:3961', run=Date.now().toString(36), PW='Walk-'+run+'-Pass-9x';
fs.mkdirSync('out',{recursive:true});
const browser=await chromium.launch();
async function person(tag){
  const lines=[],say=(...a)=>lines.push(a.join(' ')); let n=0,bad=[];
  const c=await browser.newContext({...devices['iPhone 13'],defaultBrowserType:undefined,locale:'ar'}); const p=await c.newPage(); p.setDefaultTimeout(15000);
  p.on('response',r=>{if(r.status()>=400&&r.url().includes('/api/'))bad.push(r.request().method()+' '+r.url().replace(B,'').replace(/token=[^&]+/,'token=…')+' '+r.status())}); p.on('pageerror',e=>bad.push('PAGEERROR '+e.message.slice(0,160)));
  const look=async name=>{await p.waitForLoadState('networkidle',{timeout:8000}).catch(()=>{});await p.waitForTimeout(700);const r=await p.evaluate(read);n++;
    say(`\n## ${n} ${name} ${p.url().replace(B,'').replace(/token=[^&]+/,'token=…')} dir=${r.dir} over=${r.over}`);if(bad.length)say('BAD',[...new Set(bad)].join(' ; '));bad=[];say('ENGLISH',JSON.stringify(r.english));say('TEXT',r.text);say('ACTIONS',r.actions.join(' ¦ '));
    await p.screenshot({path:`out/${tag}-${String(n).padStart(2,'0')}-${name.replace(/\W+/g,'_')}.png`,fullPage:true});return r};
  const step=async(name,f)=>{try{await f()}catch(e){say(`\n!! ${name} FAILED ${e.message.split('\n').slice(0,3).join(' ')}`);await look(name+'-failed').catch(()=>{})}};
  const done=async()=>{fs.writeFileSync(`out/${tag}.txt`,lines.join('\n'));await c.close();console.log(`=== ${tag}\n`+lines.filter(l=>/^\n(##|!!)|^BAD|^ENGLISH|^MAIL/.test(l)).join('\n'))};
  return {p,look,step,say,done};
}
const o=await person('inviter');
await o.step('owner',async()=>{const {p}=o;
  await p.goto(B+'/register');await p.locator('#tenantName').fill('متجر الدعوة '+run.slice(-4));await p.locator('#email').fill(`boss-${run}@example.test`);await p.locator('#displayName').fill('ليلى المثال');await p.locator('#password').fill(PW);await p.locator('button[type=submit]').click();
  await p.waitForURL(u=>!u.pathname.startsWith('/register'),{timeout:30000});await p.waitForTimeout(2500);
  await p.goto(B+'/money');await p.waitForTimeout(2500);await p.goto(B+'/chat');await o.look('owner chat');await p.goto(B+'/admin/users');await o.look('owner people')});
const invite=(who,role)=>o.p.evaluate(async([email,role])=>{const r=await fetch('/api/v1/invitations',{method:'POST',credentials:'include',headers:{'Content-Type':'application/json','X-Requested-With':'XMLHttpRequest'},body:JSON.stringify({email,...(role?{role}:{})})});return r.status+' '+(await r.text()).replace(/token[^,]*/g,'token…').slice(0,300)},[who,role]);
const guests=[];
for(const [tag,role] of [['member',null],['accountant','Accountant']]){const email=`${tag}-${run}@example.test`;o.say('INVITE',tag,await invite(email,role).catch(e=>e.message));guests.push([tag,email])}
await o.done();
async function guest([tag,email]){
  const g=await person('invited-'+tag),{p,look,step,say}=g;
  await step('mail',async()=>{let url,m;for(let i=0;i<40&&!url;i++){const s=await (await fetch(`${MAIL}/api/v1/search?query=${encodeURIComponent('to:'+email)}`)).json();for(const x of s.messages??[]){m=await (await fetch(`${MAIL}/api/v1/message/${x.ID}`)).json();url=/http:\/\/localhost:3960\/accept-invitation\?[^\s"<)]+/.exec(m.Text+' '+m.HTML)?.[0]?.replaceAll('&amp;','&')}if(!url)await new Promise(r=>setTimeout(r,1000))}
    if(!url)throw Error('no invitation email');say('MAIL',m.Subject,'|',m.Text.replace(/https?:\S+/g,'…').replace(/\s+/g,' ').slice(0,500));await p.goto(url);await look('invitation')});
  await step('accept',async()=>{await p.locator('#password').fill(PW);await p.locator('#confirmPassword').fill(PW);await p.locator('button[type=submit]').click();await p.getByTestId('accept-invitation-accepted').waitFor();await look('accepted');await p.locator('[data-testid=accept-invitation-accepted] a').click();await p.locator('#email').waitFor();await look('sign in')});
  await step('sign in',async()=>{await p.locator('#email').fill(email);await p.locator('#password').fill(PW);await p.locator('button[type=submit]').click();await p.waitForURL(u=>!u.pathname.startsWith('/login'),{timeout:30000});await look('first page')});
  await step('home',async()=>{await p.goto(B+'/dashboard');await look('home')});
  let links=[];const add=async()=>{links.push(...await p.evaluate(()=>[...document.querySelectorAll('a[href^="/"]')].filter(e=>e.checkVisibility()).map(e=>e.getAttribute('href'))))};
  await step('create sheet',async()=>{await add();await p.getByRole('button',{name:'إنشاء'}).last().click();await p.waitForTimeout(1200);await add();await look('create')});
  await step('more',async()=>{await p.goto(B+'/more');await look('more');await add()});
  await step('settings',async()=>{await p.goto(B+'/settings');await look('settings');await add()});
  for(const l of [...new Set(links)].filter(l=>!['/dashboard','/more','/settings'].includes(l)))await step(l,async()=>{await p.goto(B+l);await look(l)});
  await step('chat message',async()=>{await p.goto(B+'/chat');await p.locator('a[href^="/chat/"],[data-testid^="chat-row"]').first().click();await look('first channel')});
  await g.done();
}
await Promise.allSettled(guests.map(guest));
await browser.close();
