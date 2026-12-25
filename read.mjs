// What a person sees or hears on the page, with the English left in it.
export const read=()=>{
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
