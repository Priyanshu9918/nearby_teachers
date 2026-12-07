<!doctype html><html><head><meta charset=utf8><meta name=viewport content="width=device-width,initial-scale=1,viewport-fit=cover"><style>:root{color-scheme:light;box-sizing:border-box;padding-top:env(safe-area-inset-top,0px);padding-bottom:env(safe-area-inset-bottom,0px)}html{scroll-padding-top:env(safe-area-inset-top,0px)}body{margin:0;padding:0;font:14px -apple-system,BlinkMacSystemFont,sans-serif;background:#fff;color:#000}img{max-width:100%}[hidden]:not([hidden=until-found i]){display:none!important}</style></head><body>
<title>Nearby Teacher Website Pages</title>
<meta name="claude:viewport-fit-sides" content="cover">
<link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Baloo+2:wght@700;800&family=Noto+Sans:wght@400;600;700&display=swap">
<style>
/* Layout: a page list on the left, the chosen page live on the right; on phones the list becomes a dropdown. */
:root {
  --bg: #F7F9FC; --panel: #FFFFFF; --line: #E1E6F0; --ink: #1C2233; --muted: #5A6478;
  --red: #2C57BE; --red-soft: #E6EDFB; --stage: #EDE5DA;
  --disp: 'Baloo 2', system-ui, sans-serif; --body: 'Noto Sans', system-ui, -apple-system, 'Segoe UI', sans-serif;
}
@media (prefers-color-scheme: dark) { :root:not([data-theme="light"]) {
  --bg: #1A1714; --panel: #234AA3; --line: #2A3550; --ink: #EEF2FA; --muted: #A9B6D0;
  --red: #4A72D1; --red-soft: #234AA3; --stage: #12100E; color-scheme: dark } }
:root[data-theme="dark"] {
  --bg: #1A1714; --panel: #234AA3; --line: #2A3550; --ink: #EEF2FA; --muted: #A9B6D0;
  --red: #4A72D1; --red-soft: #234AA3; --stage: #12100E; color-scheme: dark }
html, body { height: 100%; }
body { background: var(--bg); color: var(--ink); font: 14px/1.45 var(--body); display: flex; flex-direction: column; }
header { display: flex; flex-wrap: wrap; align-items: center; gap: 12px 20px; padding-block: 12px;
  padding-left: max(16px, env(safe-area-inset-left, 0px)); padding-right: max(16px, env(safe-area-inset-right, 0px));
  border-bottom: 1px solid var(--line); background: var(--panel); }
header img { height: 40px; width: auto; }
.brand { display: flex; align-items: center; gap: 10px; margin-right: auto; min-width: 0; }
.brand h1 { margin: 0; font: 800 22px/1 var(--disp); text-wrap: balance; }
.brand p { margin: 2px 0 0; font-size: 12px; color: var(--muted); }
.seg { display: inline-flex; border: 1px solid var(--line); border-radius: 999px; padding: 3px; background: var(--bg); }
.seg button { border: 0; background: transparent; color: var(--muted); font: 600 13px var(--body); padding: 6px 14px; border-radius: 999px; cursor: pointer; }
.seg button[aria-pressed="true"] { background: var(--red); color: #fff; }
.seg button:focus-visible, .list a:focus-visible, .open:focus-visible, select:focus-visible { outline: 2px solid var(--red); outline-offset: 2px; }
main { flex: 1; display: grid; grid-template-columns: 250px minmax(0, 1fr); min-height: 0; }
nav { border-right: 1px solid var(--line); overflow-y: auto; padding: 14px 10px 24px max(10px, env(safe-area-inset-left, 0px)); background: var(--panel); }
.group { font-size: 11px; font-weight: 700; letter-spacing: .08em; text-transform: uppercase; color: var(--muted); padding: 14px 10px 6px; }
.group:first-child { padding-top: 0; }
.list a { display: flex; gap: 8px; padding: 7px 10px; border-radius: 8px; color: var(--ink); text-decoration: none; font-size: 13.5px; }
.list a span { color: var(--muted); font-variant-numeric: tabular-nums; min-width: 1.6em; }
.list a:hover { background: var(--bg); }
.list a[aria-current="page"] { background: var(--red-soft); color: var(--red); font-weight: 700; }
.list a[aria-current="page"] span { color: var(--red); }
.pick { display: none; }
section { display: flex; flex-direction: column; min-width: 0; min-height: 0; background: var(--stage); }
.bar { display: flex; align-items: center; justify-content: space-between; gap: 12px; padding-block: 8px; padding-left: 16px; padding-right: max(16px, env(safe-area-inset-right, 0px)); font-size: 13px; color: var(--muted); }
.bar b { color: var(--ink); }
.open { color: var(--red); font-weight: 600; text-decoration: none; white-space: nowrap; }
.stage { flex: 1; min-height: 0; display: flex; justify-content: center; padding: 0 16px 16px; }
iframe { border: 0; background: #fff; width: 100%; height: 100%; border-radius: 8px; box-shadow: 0 1px 3px rgba(0,0,0,.12); }
.phone iframe { width: 390px; max-width: 100%; border: 8px solid #1C2233; border-radius: 28px; }
@media (max-width: 760px) {
  body { height: auto; }
  main { grid-template-columns: 1fr; }
  nav { display: none; }
  .pick { display: block; padding-block: 10px 0; padding-left: max(16px, env(safe-area-inset-left, 0px)); padding-right: max(16px, env(safe-area-inset-right, 0px)); background: var(--stage); }
  .pick select { width: 100%; padding: 10px; font: 600 14px var(--body); border-radius: 10px; border: 1px solid var(--line); background: var(--panel); color: var(--ink); }
  .stage { height: 78vh; flex: none; }
  .size { display: none; }
}
@media (prefers-reduced-motion: no-preference) { .list a { transition: background .15s; } }
</style>

<header>
  <div class="brand">
    <img src="{{ asset('client-website-preview/brand/logo.png') }}" alt="">
    <div><h1>Nearby Teacher website</h1><p>All 8 pages · English · sample teachers · teachers.britishschooloflanguages.com</p></div>
  </div>
  <div class="seg size" role="group" aria-label="Screen size">
    <button id="size-pc" type="button" aria-pressed="true">Computer</button>
    <button id="size-phone" type="button" aria-pressed="false">Phone</button>
  </div>
</header>

<main>
  <nav aria-label="Website pages"><div id="list" class="list"></div><a class="navlink" href="{{ route('website.directory') }}">Teacher directory</a></nav>
  <section>
    <div class="pick"><label for="picker" hidden>Page</label><select id="picker"></select></div>
    <div class="bar"><span id="now"></span><a id="open" class="open" href="{{ url('/') }}">Open this page alone ↗</a></div>
    <div class="stage" id="stage"><iframe id="frame" title="Website page" src="home.html"></iframe></div>
  </section>
</main>

<script>
const PAGES = [
  ['Main', [['home', 'Home page'], ['become-a-teacher', 'Become a teacher']]],
  ['Information', [['about', 'About'], ['how-it-works', 'How it works'], ['faq', 'FAQ'], ['safety', 'Safety'], ['contact', 'Contact'], ['privacy-policy', 'Privacy policy']]],
];
const ALL = PAGES.flatMap(([, items]) => items);
let page = 'home', lang = 'en';
const $ = (id) => document.getElementById(id);
const url = () => (lang === 'hi' ? 'hindi/' : '') + page + '.html';

// Page list (sidebar) and dropdown (phones)
let n = 0;
$('list').innerHTML = PAGES.map(([g, items]) => `<div class="group">${g}</div>` +
  items.map(([id, name]) => `<a href="#${id}" data-id="${id}"><span>${++n}</span>${name}</a>`).join('')).join('');
n = 0;
$('picker').innerHTML = PAGES.map(([g, items]) => `<optgroup label="${g}">` +
  items.map(([id, name]) => `<option value="${id}">${++n}. ${name}</option>`).join('') + '</optgroup>').join('');

function show() {
  const i = ALL.findIndex(([id]) => id === page);
  const name = ALL[i] ? ALL[i][1] : '';
  $('frame').src = url();
  $('open').href = url();
  $('now').innerHTML = `Page ${i + 1} of ${ALL.length} · <b>${name}</b>` + (lang === 'hi' ? ' · Hindi' : '');
  $('picker').value = page;
  document.querySelectorAll('.list a').forEach((a) => a.toggleAttribute('aria-current', a.dataset.id === page));
  document.querySelectorAll('.list a').forEach((a) => { if (a.dataset.id === page) a.setAttribute('aria-current', 'page'); });
}
function fromHash() {
  const h = location.hash.slice(1);
  page = ALL.some(([id]) => id === h) ? h : 'home';
  show();
}
$('picker').addEventListener('change', (e) => { location.hash = e.target.value; });
function setSeg(onId, offId) { $(onId).setAttribute('aria-pressed', 'true'); $(offId).setAttribute('aria-pressed', 'false'); }
$('size-pc').onclick = () => { $('stage').classList.remove('phone'); setSeg('size-pc', 'size-phone'); };
$('size-phone').onclick = () => { $('stage').classList.add('phone'); setSeg('size-phone', 'size-pc'); };
window.addEventListener('hashchange', fromHash);
fromHash();
</script>

</body></html>