// Accessibility crawl: opens every screen of a demo database, presses every button that opens something (dialog, menu,
// tab) and checks each state in both themes: axe (WCAG 2.0-2.2 A/AA), text contrast, square corners.
// Writing API calls are blocked, except the SQL Server run, which creates and drops its own database "ldb_a11y".
// Slow (10-20 minutes per engine), so it is run by hand. See docs/WCAG-HANDOFF.md.
//   ENG=mariadb|mysql|pgsql|sqlite|sqlsrv [W=workers] [B=http://host/] node tests/a11y/crawl.mjs
import { chromium } from '@playwright/test';
import Axe from '@axe-core/playwright';
const E=process.env.ENG; const B=process.env.B||(E==='sqlsrv'?'http://localhost:8098/':'https://ldb.ddev.site/');
const LOGIN={sqlsrv:{driver:'sqlsrv',preset:'mssql',user:'sa',password:'Ldb_Passw0rd!'},mariadb:{driver:'mysql',preset:'mariadb',user:'root',password:'root'},mysql:{driver:'mysql',preset:'mysql',user:'root',password:'root'},pgsql:{driver:'pgsql',preset:'pgsql',user:'postgres',password:'postgres'},sqlite:{driver:'sqlite',file:'/var/www/html/var/sqlite/demo.sqlite',password:'sqlite'}}[E];
const own=E==='sqlsrv'; const db=own?'ldb_a11y':E==='sqlite'?'main':'ldb_demo'; const seg=own?`${db}@dbo`:E==='pgsql'?`${db}@public`:db; const T='orders',D=`db/${seg}`;
const WRITE=/(save|drop|create|rename|kill|set|delete|insert|update|apply|copy|move|truncate|import|maint|optimi|logout|grant|revoke|commit|change|alter|write|disable|enable|confirm|reset)/i;
const SAFE=/preview|setup|settings|dataset/i;
const res=new Map(),seen=new Set(); let checked=0;
const add=(where,k)=>{if(!res.has(k))res.set(k,new Set());res.get(k).add(where)};
const probe=()=>{const cv=document.createElement('canvas');cv.width=cv.height=1;const g=cv.getContext('2d',{willReadFrequently:true});const out=[];
 const over=(c,b)=>{g.fillStyle=`rgb(${b.join()})`;g.fillRect(0,0,1,1);g.fillStyle=c;g.fillRect(0,0,1,1);return [...g.getImageData(0,0,1,1).data].slice(0,3)};
 const L=c=>{const v=c.map(x=>x/255).map(x=>x<=.04045?x/12.92:((x+.055)/1.055)**2.4);return .2126*v[0]+.7152*v[1]+.0722*v[2]};
 const w=document.createTreeWalker(document.body,NodeFilter.SHOW_TEXT);
 while(w.nextNode()){const t=w.currentNode;if(!t.data.trim())continue;const e=t.parentElement;if(!e.checkVisibility({opacityProperty:true,visibilityProperty:true})||e.closest('style,script,option,.sr-only,svg,:disabled,[aria-disabled=true]'))continue;let op=1;const st=[];for(let x=e;x;x=x.parentElement){const c=getComputedStyle(x);st.push(c.backgroundColor);op*=+c.opacity}
  const b=st.reverse().reduce((b,c)=>over(c,b),[255,255,255]);const cs=getComputedStyle(e);if(cs.color==='rgba(0, 0, 0, 0)')continue;let f=over(cs.color,b);f=f.map((v,i)=>v*op+b[i]*(1-op));const [x,y]=[L(f),L(b)].sort((p,q)=>q-p);const r=(x+.05)/(y+.05);if(r<4.5)out.push(`LOWCONTRAST ${r.toFixed(1)} ${e.tagName}.${String(e.className).slice(0,60)} "${t.data.trim().slice(0,20)}"`)}
 for(const e of document.querySelectorAll('body *')){if(!e.getClientRects().length)continue;for(const p of [null,'::before','::after']){const s=getComputedStyle(e,p);if(p&&s.content==='none')continue;if(['TopLeft','TopRight','BottomLeft','BottomRight'].some(k=>!/^0(px|%)?( 0(px|%)?)?$/.test(s[`border${k}Radius`]))){out.push('RADIUS '+e.tagName+'.'+String(e.className).slice(0,50));break}}}
 return [...new Set(out)]};
async function check(p,where){checked++;for(const th of ['light','dark']){await p.evaluate(t=>document.documentElement.setAttribute('data-theme',t),th);await p.waitForTimeout(250);
 const a=await new Axe({page:p}).options({runOnly:{type:'tag',values:['wcag2a','wcag2aa','wcag21a','wcag21aa','wcag22aa']},rules:{'label-content-name-mismatch':{enabled:true}}}).analyze();
 for(const v of a.violations)for(const n of v.nodes.slice(0,3))add(`${where} ${th}`,`${v.id} ${n.html.slice(0,170)} :: ${(n.any[0]?.message||n.all[0]?.message||n.none[0]?.message||'').slice(0,120)}`);
 for(const x of await p.evaluate(probe))add(`${where} ${th}`,x);}
}
const br=await chromium.launch();
const cx0=await br.newContext({ignoreHTTPSErrors:true});
async function login(cx){const st=await(await cx.request.post(B+'api.php?action=auth.status',{data:{}})).json();const j=await(await cx.request.post(B+'api.php?action=auth.login',{headers:{'X-CSRF-Token':st.data.csrf},data:LOGIN})).json();if(!j.ok)throw Error(JSON.stringify(j));return{c:j.data.conn,h:{'X-CSRF-Token':j.data.csrf}}}
if(own){const {c,h}=await login(cx0);const api=async(a,d)=>{const j=await(await cx0.request.post(B+'api.php?action='+a,{headers:h,data:{conn:c,...d}})).json();if(!j.ok)throw Error(a+JSON.stringify(j.error));return j.data};
 await api('db.drop',{name:db}).catch(()=>{});await api('db.create',{name:db});for(const q of ["CREATE TABLE customers (id INT PRIMARY KEY, name NVARCHAR(50) NOT NULL)","CREATE TABLE orders (id INT IDENTITY PRIMARY KEY, customer_id INT NULL REFERENCES customers(id), status VARCHAR(20) DEFAULT 'new', total DECIMAL(12,2), note NVARCHAR(MAX))","INSERT INTO customers VALUES (1,'Ann'),(2,'Bob')","INSERT INTO orders (customer_id,total,note) VALUES (1,1.5,NULL),(2,2,'y')","CREATE PROCEDURE p1 @a INT AS BEGIN SELECT @a AS a; END","CREATE TRIGGER trg1 ON orders AFTER UPDATE AS BEGIN SET NOCOUNT ON; END"]){const r=await api('sql.execute',{db,schema:'dbo',sql:q});if(r.results[0].error)throw Error(r.results[0].error)}}
const R=['','server/variables','server/status','server/processes','server/users','server/monitor','server/collations','server/charsets','server/engines',`sql?db=${db}`,'security','import',`import?db=${db}`,`export?db=${db}`,D,...['erd','search','create','settings','diff','insights','routine?new=procedure','routine?new=function','trigger?new=1','event?new=1'].map(x=>`${D}/${x}`),...['browse','structure','sql','search','insert','ddl','stats','ops'].map(x=>`${D}/t/${T}/${x}`)];
const jobs=[...R]; let fail=[];
async function worker(){const cx=await br.newContext({ignoreHTTPSErrors:true,viewport:{width:1360,height:850},locale:'en-US',reducedMotion:'reduce'});const{c}=await login(cx);const p=await cx.newPage();p.setDefaultTimeout(4000);
 await cx.route('**/api.php?action=*',r=>{const a=r.request().url().split('action=')[1];return WRITE.test(a)&&!SAFE.test(a)?r.fulfill({status:400,json:{ok:false,error:{code:'db_error',message:'blocked by the test '+a}}}):r.continue()});
 p.on('dialog',d=>(d.type()==='beforeunload'?d.accept():d.dismiss()).catch(()=>{}));
 const open=async r=>{await p.goto('about:blank').catch(()=>p.waitForTimeout(500)).then(()=>p.goto('about:blank').catch(()=>{}));await p.goto(`${B}#/c/${c}/${r}`.replace(/\/$/,''));await p.locator('#main > *').first().waitFor();await p.waitForLoadState('networkidle').catch(()=>{});await p.waitForTimeout(300)};
 const top=()=>p.evaluate(()=>{const d=[...document.querySelectorAll('dialog[open]')].pop();const m=document.querySelector('[role=menu]');return m?'menu:'+(m.getAttribute('aria-label')||''):d?'dialog:'+(d.querySelector('h2')?.textContent||''):''});
 while(jobs.length){const r=jobs.shift();try{await open(r);await check(p,r||'server');
  const sel='main button:visible:not([disabled]), main summary:visible, header button:visible, dialog[open] button:visible:not([disabled])';
  const labels=await p.locator(sel).evaluateAll(es=>es.map(e=>(e.getAttribute('aria-label')||e.textContent||'').trim().replace(/\s+/g,' ')));
  for(let i=0;i<labels.length;i++){const key=(r.split('?')[0])+'|'+labels[i].replace(/\d+|(?<= )\S*_\S*/g,'#');if(seen.has(key)||/^(Log out|Switch connection.*)$/.test(labels[i])&&seen.has('hdr'+labels[i])||/^Log out$/.test(labels[i]))continue;seen.add(key);seen.add('hdr'+labels[i]);
   try{const b=p.locator(sel).nth(i);if(!(await b.count()))continue;const url=p.url();await b.click({timeout:2500});await p.waitForTimeout(350);
    const t=await top();const toast=(await p.locator('.animate-toast').allInnerTexts()).join('/').replace(/\s+/g,' ').slice(0,60);const tag=`${r} > ${labels[i].slice(0,40)}${t?` [${t}]`:''}${toast?` {toast ${toast}}`:''}`;
    await check(p,tag);
    if(t.startsWith('menu')){const items=await p.getByRole('menuitem').count();for(let k=0;k<items;k++){const lab=(await p.getByRole('menuitem').nth(k).innerText().catch(()=>'')).trim();const kk='mi|'+r.split('?')[0]+'|'+lab;if(!lab||seen.has(kk)||/isconnect/.test(lab))continue;seen.add(kk);
      await p.getByRole('menuitem').nth(k).click().catch(()=>{});await p.waitForTimeout(400);const t2=await top();if(t2.startsWith('dialog'))await check(p,`${tag} > ${lab} [${t2}]`);
      await open(r);await p.locator(sel).nth(i).click();await p.waitForTimeout(250);if(!(await top()).startsWith('menu'))break;}}
    await open(r);
   }catch(e){fail.push(`${r} > ${labels[i]}: ${e.message.split('\n')[0].slice(0,90)}`);await open(r)}
  }
 }catch(e){fail.push(r+': '+e.message.split('\n')[0].slice(0,120))}}
 await cx.close()}
await Promise.all(Array.from({length:+(process.env.W||4)},worker));
if(own){const {c,h}=await login(cx0);await cx0.request.post(B+'api.php?action=db.drop',{headers:h,data:{conn:c,name:db}})}
await br.close();
console.log(`${E}: ${checked} states checked in two themes; not opened: ${fail.length}`);for(const f of fail.slice(0,40))console.log('  -',f);
for(const[k,v]of res)console.log(`${k}\n    on ${v.size}: ${[...v].slice(0,3).join(' | ')}`);
