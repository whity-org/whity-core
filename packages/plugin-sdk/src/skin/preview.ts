/**
 * The preview page: the key surfaces side by side in light, dark, Arabic and
 * phone width, from the same compiled values and the same skin.css as the app.
 * The components are drawn with the kit's `data-slot` names on a small base
 * sheet, so this shows a skin's choices without running the app; the app
 * itself is the last word.
 */
import { artCss, skinCss } from '#skin/css';
import { BASE_COLOURS } from '#skin/base.generated';
import { artIn, type Art, type ResolvedSkin } from '#skin/compile';
import type { SkinReport } from '#skin/validate';
import type { Bilingual } from '#skin/types';

const escape = (text: string) => text.replace(/[&<>"]/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' })[c] ?? c);
const FRAMES = [
  { id: 'light', name: 'Light', lang: 'en', dark: false, width: 1060 },
  { id: 'dark', name: 'Dark', lang: 'en', dark: true, width: 1060 },
  { id: 'arabic', name: 'Arabic', lang: 'ar', dark: false, width: 1060 },
  { id: 'phone', name: 'Phone', lang: 'en', dark: false, width: 390 },
] as const;

const BASE = `*{box-sizing:border-box;margin:0}html{font-size:16px}body{background:var(--background);color:var(--foreground);font:400 15px/1.5 var(--font-sans,system-ui)}
h1,h2,[data-slot=card-title]{font-family:var(--font-heading,var(--font-sans));font-weight:600;color:var(--heading,inherit);line-height:1.2}h1{font-size:28px}h2{font-size:20px}
[data-slot=button]{display:inline-flex;align-items:center;justify-content:center;height:var(--control-h,40px);padding:0 14px;border:1px solid transparent;border-radius:var(--wy-buttons-radius-control,var(--wy-radius-control,10px));font:500 15px var(--font-sans)}
[data-slot=button][data-variant=default]{background:var(--primary);color:var(--primary-foreground);box-shadow:var(--plane-primary-rest)}[data-slot=button][data-variant=outline]{background:var(--card);border-color:var(--input);color:var(--foreground)}
[data-slot=input]{width:100%;height:var(--control-h,40px);padding:0 10px;border:1px solid var(--input);border-radius:var(--wy-fields-radius-control,var(--wy-radius-control,10px));background:var(--card);color:inherit;font:inherit}
[data-slot=card],[data-slot=data-table]{background:var(--card);border:1px solid var(--border);border-radius:var(--wy-cards-radius-card,var(--wy-radius-card,12px))}[data-slot=card]{padding:16px;display:grid;gap:8px}[data-slot=data-table]{overflow:hidden}
table{width:100%;border-collapse:collapse}[data-slot=table-head]{background:var(--table-header);text-align:start;font-size:13px;font-weight:500;color:var(--muted-foreground);padding:8px 12px}[data-slot=table-cell]{padding:10px 12px;height:var(--row-h,48px)}[data-slot=table-row]+[data-slot=table-row]{border-top:1px solid var(--border)}
[data-slot=app-sidebar]{background:var(--sidebar);color:var(--sidebar-foreground);padding:16px 12px;display:grid;gap:2px;align-content:start;width:210px}[data-slot=kpi-strip]{display:grid;grid-template-columns:repeat(3,1fr);gap:12px;margin:0}[data-slot=kpi]{display:grid;gap:4px;padding:14px 16px;border:1px solid var(--border);border-radius:var(--wy-radius-card,12px);background:var(--card)}[data-slot=kpi] dd{margin:0;font-size:22px}[data-slot=kpi] dt{font-size:13px;color:var(--muted-foreground)}
[data-slot=stepper]{display:flex;flex-wrap:wrap;gap:16px;list-style:none;padding:0;margin:0}[data-slot=step]{display:flex;align-items:center;gap:8px}[data-slot=step-number]{display:grid;place-items:center;width:28px;height:28px;border-radius:99px;border:1.5px solid var(--input)}
[data-slot=app-sidebar-link]{display:flex;align-items:center;gap:10px;padding:8px;border-radius:8px;font-weight:500}[data-slot=app-sidebar-link][aria-current]{background:var(--sidebar-primary);color:var(--sidebar-primary-foreground)}
[data-slot=brand-bar]{padding:12px 20px 0}[data-slot=brand-bar-nav]{display:flex;margin-top:10px}[data-slot=brand-bar-link]{padding:10px 12px;font-weight:500}
.app{display:flex;border-bottom:1px solid var(--border)}.app[data-top]{flex-direction:column}.page{flex:1;min-width:0;padding:24px;display:grid;gap:18px;align-content:start}.row{display:flex;flex-wrap:wrap;gap:12px;align-items:center}.two{display:grid;grid-template-columns:1fr 1fr;gap:16px}.muted{color:var(--muted-foreground)}
[data-slot=skin-sign-in]{min-height:560px!important}[data-slot=skin-sign-in-form]>div{width:100%;max-width:380px;display:grid;gap:14px}[data-slot=empty-state]{display:grid;justify-items:center;gap:6px;padding:20px;text-align:center}.mail{max-width:460px;border:1px solid var(--border);background:var(--card)}.mail>b{display:block;background:var(--brand);color:var(--brand-foreground);padding:14px 18px;font-family:var(--font-heading)}.mail>div{padding:18px;display:grid;gap:12px}
@media(max-width:600px){.two{grid-template-columns:1fr}[data-slot=app-sidebar],[data-slot=brand-bar-nav]{display:none}.hide{display:none}}`;

const ICON = '<svg class="tabler-icon tabler-icon-home" data-icon="home" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M5 12H3l9-9 9 9h-2v7a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2z"/></svg>';

function surfaces(resolved: ResolvedSkin, ar: boolean, dark: boolean): string {
  const { payload, colours } = resolved;
  const say = (text: Bilingual | null) => escape((ar ? text?.ar : undefined) ?? text?.en ?? '');
  const t = (en: string, arabic: string) => (ar ? arabic : en);
  const brand = say(payload.brand.name ?? payload.name);
  const file = (a: Art | null) => {
    const files = artIn(a, ar ? 'ar' : 'en');
    return files && escape((dark ? files.dark : null) ?? files.light);
  };
  const shown = (src: string | null | undefined, height: number) => src ? `<img src="${src}" alt="${brand}" height="${height}">` : `<span data-slot="skin-wordmark" style="font:600 28px/1.2 var(--font-heading,var(--font-sans,system-ui))">${brand}</span>`;
  const files = artIn(payload.brand.logo, ar ? 'ar' : 'en');
  // A dark or brand-coloured menu shows the logo for dark ground.
  const logo = shown(files && escape((dark || payload.shell.tone !== 'page' ? files.dark : null) ?? files.light), 32);
  const alone = payload.brand.standalone ? shown(file(payload.brand.standalone), 44) : shown(file(payload.brand.logo), 32);
  const home = file(payload.art.home);
  const menu = payload.shell.menus.at(-1)?.items.flatMap((item) => (item.label ? [say(item.label)] : [])) ?? [];
  const items = menu.length > 0 ? menu : [t('Home', 'الرئيسية'), t('Contacts', 'جهات الاتصال'), t('Calendar', 'التقويم')];
  const link = (slot: string) => items.map((label, i) => `<a data-slot="${slot}"${i === 0 ? ' aria-current="page"' : ''}>${slot === 'app-sidebar-link' ? `<span data-slot="nav-icon">${ICON}</span>` : ''}${label}</a>`).join('');
  const top = payload.shell.layout === 'topbar';
  const rows = [['Rana Haddad', 'رنا حداد'], ['Omar Nasser', 'عمر ناصر'], ['Lina Saleh', 'لينا صالح']]
    .map(([en, arabic], i) => `<tr data-slot="table-row"><td data-slot="table-cell">${t(en, arabic)}</td><td data-slot="table-cell" dir="ltr" style="text-align:start">+962 79 000 00${i}0</td><td data-slot="table-cell" class="hide">${12 + i}/12/2026</td></tr>`)
    .join('');
  const artwork = file(payload.signIn.artwork);
  const art = artwork ? `<img data-slot="skin-sign-in-art" src="${artwork}" alt="">` : '';
  const wide = ['split', 'cover'].includes(payload.signIn.layout);
  const palette = ['primary', 'brand', 'tertiary', 'background', 'card', 'foreground', 'chart-1', 'chart-2', 'chart-3', 'chart-4', 'chart-5']
    .map((role) => `<span style="display:grid;gap:4px;font-size:13px"><i style="width:64px;height:40px;background:var(--${role},${colours.light[role]});border:1px solid var(--border)"></i>${role}</span>`)
    .join('');
  const nav = top ? `<header data-slot="brand-bar">${logo}<nav data-slot="brand-bar-nav">${link('brand-bar-link')}</nav></header>` : `<aside data-slot="app-sidebar"><div style="padding:4px 8px 14px">${logo}</div>${link('app-sidebar-link')}</aside>`;
  return `<div data-slot="skin-sign-in" data-layout="${payload.signIn.layout}">${wide ? `<aside data-slot="skin-sign-in-panel">${art}<div data-slot="skin-sign-in-words"><p data-slot="skin-sign-in-headline" style="font-family:var(--font-heading)">${say(payload.signIn.headline)}</p></div></aside>` : ''}<main data-slot="skin-sign-in-form"><div><div data-slot="skin-sign-in-brand">${alone}</div><h1>${t('Sign in', 'تسجيل الدخول')}</h1><input data-slot="input" placeholder="${t('Email address', 'البريد الإلكتروني')}"><button data-slot="button" data-variant="default">${t('Continue', 'متابعة')}</button></div></main></div>
<div class="app"${top ? ' data-top' : ''} data-shell-content>${nav}<main class="page"><div class="row"><h1 style="flex:1"><span data-slot="page-title">${items[1] ?? items[0]}<span data-slot="page-title-end" style="position:relative;display:inline-block"></span></span></h1>${payload.brand.loader ? '<span data-slot="spinner" role="status"><svg></svg></span>' : ''}${home ? `<img src="${home}" alt="" height="72">` : ''}</div><div class="row"><button data-slot="button" data-variant="default">${t('Main action', 'الإجراء الرئيسي')}</button><button data-slot="button" data-variant="outline">${t('Second action', 'إجراء ثانٍ')}</button><span style="flex:1;min-width:180px"><input data-slot="input" placeholder="${t('Search', 'بحث')}"></span></div>
<dl data-slot="kpi-strip">${[['12', 'New today', 'جديد اليوم'], ['1,250', 'This year', 'هذا العام'], ['84.8%', 'Answered', 'أُجيب عنها']].map(([value, en, arabic]) => `<div data-slot="kpi"><dt data-slot="kpi-label">${t(en, arabic)}</dt><dd data-slot="kpi-value"${value.length > 3 ? ' data-long' : ''} dir="ltr">${value}</dd></div>`).join('')}</dl><ol data-slot="stepper">${[['Details', 'التفاصيل'], ['People', 'الأشخاص'], ['Send', 'الإرسال']].map(([en, arabic], i) => `<li data-slot="step" data-state="${['done', 'current', 'next'][i]}"><span data-slot="step-number">${i + 1}</span><span data-slot="step-label">${t(en, arabic)}</span></li>`).join('')}</ol>
<div data-slot="data-table"><table data-slot="table"><thead data-slot="table-header"><tr><th data-slot="table-head">${t('Name', 'الاسم')}</th><th data-slot="table-head">${t('Phone', 'الهاتف')}</th><th data-slot="table-head" class="hide">${t('Added', 'أضيف')}</th></tr></thead><tbody data-slot="table-body">${rows}</tbody></table></div>
<div class="two"><section data-slot="card"><h2 data-slot="card-title">${t('A card title', 'عنوان البطاقة')}</h2><p class="text-muted-foreground">${t('Quiet text under the title, two lines at most.', 'نص هادئ تحت العنوان، سطران على الأكثر.')}</p></section><div data-slot="empty-state" role="status"><i></i><b style="font-weight:600">${t('Nothing here yet', 'لا شيء هنا بعد')}</b><span class="muted">${t('New ones appear here.', 'ستظهر العناصر الجديدة هنا.')}</span></div></div>
<div class="mail"><b>${brand}</b><div><p>${t('Your appointment is on Saturday at 10:00.', 'موعدك يوم السبت الساعة 10:00.')}</p><p><button data-slot="button" data-variant="default">${t('See the details', 'عرض التفاصيل')}</button></p></div></div><div class="row">${palette}</div></main></div>`;
}

export function previewPage(report: SkinReport, variantsCss: string): string {
  const reload = `<script>let f=0;const e=new EventSource('/changes');e.onmessage=()=>location.reload();e.onopen=()=>{if(f)location.reload()};e.onerror=()=>{f=1}</script>`;
  const colour = { error: '#b42318', warning: '#8a5a00', changed: '#0356a9' };
  const issues = report.issues.map((i) => `<li><b style="color:${colour[i.level]}">${i.level}</b> ${escape(i.message)} <span>${escape(i.fix)}</span></li>`).join('');
  // The kit measures a title's line for the mark under it (PageTitle); here the title is one short line.
  const measure = `<script>document.fonts.ready.then(()=>document.querySelectorAll('[data-slot=page-title]').forEach((e)=>e.style.setProperty('--title-line',e.offsetWidth+'px')))</script>`;
  let frames = '';
  const resolved = report.resolved;
  if (resolved) {
    const vars = (mode: 'light' | 'dark') => Object.entries(BASE_COLOURS[mode]).map(([k, v]) => `--${k}:${v};`).join('');
    const attributes = `data-skin="${escape(resolved.payload.id)}" ` + Object.entries(resolved.payload.attributes).map(([k, v]) => `data-skin-${k}="${v}"`).join(' ');
    // Paths in a skin are relative to its folder, which is the server's root here.
    const emptyArt = artCss('empty-art', resolved.payload.art.empty);
    const loader = artCss('loader', resolved.payload.brand.loader);
    const css = `:root{${vars('light')}--radius-card:var(--wy-radius-card,12px);--radius-dialog:var(--wy-radius-dialog,16px);--text-sm:15px;--text-lg:18px}.dark{${vars('dark')}}${skinCss(resolved)}${(emptyArt + loader).replaceAll('url("', 'url("/')}`;
    for (const frame of FRAMES) {
      const doc = `<!doctype html><html lang="${frame.lang}" dir="${frame.lang === 'ar' ? 'rtl' : 'ltr'}" class="${frame.dark ? 'dark' : ''}" ${attributes}${emptyArt ? ' data-skin-empty-art' : ''}${loader ? ' data-skin-loader' : ''}><base href="/"><style>${BASE}${css}${variantsCss}</style><body>${surfaces(resolved, frame.lang === 'ar', frame.dark === true)}${measure}</body></html>`;
      frames += `<section><h2>${frame.name}</h2><iframe title="${frame.name}" style="width:${frame.width}px" onload="this.style.height=this.contentDocument.documentElement.scrollHeight+2+'px'" srcdoc="${escape(doc)}"></iframe></section>`;
    }
  }
  return `<!doctype html><meta charset="utf-8"><title>${escape(resolved?.payload.name.en ?? 'Skin')} preview</title><style>body{font:15px/1.5 system-ui;margin:24px;background:#fafafa;color:#171717}h1{font-size:22px;margin:0 0 8px}h2{font-size:15px;margin:0 0 6px}ul{padding:0;list-style:none;max-width:90ch}li{margin:4px 0}li span{color:#555}.frames{display:flex;gap:24px;overflow-x:auto;padding:12px 0}iframe{height:1500px;border:1px solid #ccc;background:#fff}</style><h1>${escape(resolved?.payload.name.en ?? 'This skin can’t be shown yet')}</h1><ul>${issues || '<li>Nothing to fix.</li>'}</ul><div class="frames">${frames}</div>${reload}`;
}
