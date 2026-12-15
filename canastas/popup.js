/* Canastas navideñas / regalo de fin de año: panel lateral en las páginas de compra (David, 2026-12-15).
   Pestaña fija en el borde derecho; el panel se abre solo una vez por sesión y no tapa
   ningún diálogo abierto. Los niveles y precios viven aquí y en /canastas/index.html. */
(function () {
  if (window.__ptCanastas) return;
  window.__ptCanastas = true;
  if (/^\/canastas\//.test(location.pathname)) return;

  var WA = '525661317471';
  var NIVELES = [
    { k: 'esencial', n: 'Esencial', p: '$1,850', d: 'Un detalle gourmet bien elegido.' },
    { k: 'selecta', n: 'Selecta', p: '$4,400', d: 'Más variedad y mayor categoría.' },
    { k: 'gran-reserva', n: 'Gran Reserva', p: '$12,800', d: 'Nuestra curaduría de mayor nivel.' }
  ];
  var wa = function (texto) { return 'https://wa.me/' + WA + '?text=' + encodeURIComponent(texto); };
  var track = function (accion) {
    try { if (window.gtag) gtag('event', accion, { origen: 'panel_canastas' }); } catch (e) {}
  };

  var css = [
    '.ptc-tab{position:fixed;right:0;top:50%;transform:translateY(-50%);z-index:58;writing-mode:vertical-rl;display:flex;align-items:center;gap:8px;padding:16px 10px;border:0;border-left:3px solid #c9a44a;border-radius:12px 0 0 12px;background:#1d4433;color:#fff;font:700 13px/1 "Work Sans",system-ui,sans-serif;letter-spacing:1.4px;text-transform:uppercase;cursor:pointer;box-shadow:-4px 6px 18px #26282a40}',
    '.ptc-tab:hover{background:#7c2d3e}.ptc-tab span{writing-mode:horizontal-tb;font-size:16px}',
    '.ptc-panel{position:fixed;top:0;right:0;z-index:72;width:min(390px,90vw);height:100%;overflow:auto;background:#fbf8f2;color:#26282a;font:15px/1.55 "Work Sans",system-ui,sans-serif;box-shadow:-18px 0 50px #26282a55;transform:translateX(105%);transition:transform .38s cubic-bezier(.2,.8,.2,1);visibility:hidden}',
    '.ptc-panel.on{transform:none;visibility:visible}',
    '.ptc-head{position:relative;overflow:hidden;padding:34px 92px 30px 26px;color:#fff;background-color:#1d4433;background-image:radial-gradient(circle,#e8c98acc 1px,transparent 1.6px),radial-gradient(circle,#ffffff66 1px,transparent 1.6px),radial-gradient(circle at 100% 0,#7c2d3e 0,transparent 60%);background-size:36px 36px,23px 23px,100% 100%;background-position:0 0,12px 14px,0 0}',
    '.ptc-head:before{content:"";position:absolute;top:0;bottom:0;right:54px;width:12px;background:linear-gradient(90deg,#b08a35,#e8c98a 50%,#b08a35)}',
    '.ptc-head:after{content:"";position:absolute;left:0;right:0;bottom:22px;height:10px;background:linear-gradient(#b08a35,#e8c98a 50%,#b08a35);opacity:.9}',
    '.ptc-bow{position:absolute;right:42px;bottom:12px;width:36px;height:30px;z-index:1}',
    '.ptc-bow:before,.ptc-bow:after{content:"";position:absolute;top:4px;width:17px;height:20px;border:4px solid #e8c98a;border-radius:50% 50% 50% 0;background:#c9a44a33}',
    '.ptc-bow:before{left:-2px;transform:rotate(-30deg)}.ptc-bow:after{right:-2px;transform:scaleX(-1) rotate(-30deg)}',
    '.ptc-x{position:absolute;top:14px;right:14px;z-index:2;width:36px;height:36px;border:1px solid #ffffff66;border-radius:50%;background:#12301f;color:#fff;font-size:20px;line-height:1;cursor:pointer}',
    '.ptc-eyebrow{color:#e8c98a;font-size:11px;font-weight:700;letter-spacing:2px;text-transform:uppercase}',
    '.ptc-title{margin-top:10px;font:600 29px/1.1 "Lora",Georgia,serif;letter-spacing:-.4px}',
    '.ptc-sub{position:relative;z-index:1;margin:12px 0 18px;color:#e6efe9;font-size:14.5px}',
    '.ptc-body{padding:22px 24px 26px}',
    '.ptc-list{display:grid;gap:10px;margin:0;padding:0;list-style:none}',
    '.ptc-list a{display:flex;align-items:center;justify-content:space-between;gap:14px;padding:15px 16px;border:1px solid #e2d8c6;border-left:4px solid #1d4433;border-radius:12px;background:#fff;color:#26282a;text-decoration:none;transition:border-color .15s}',
    '.ptc-list li:nth-child(2) a{border-left-color:#7c2d3e}.ptc-list li:nth-child(3) a{border-left-color:#c9a44a}',
    '.ptc-list a:hover{border-color:#c9a44a}.ptc-list b{display:block;font:600 18px/1.2 "Lora",Georgia,serif}.ptc-list small{display:block;margin-top:3px;color:#636769;font-size:13px}',
    '.ptc-list strong{flex:none;font:600 19px "Lora",Georgia,serif;color:#7c2d3e}',
    '.ptc-wa{display:flex;align-items:center;justify-content:center;gap:8px;min-height:50px;margin-top:20px;border-radius:999px;background:#7c2d3e;color:#fff;font-weight:700;text-decoration:none;box-shadow:0 0 0 3px #fbf8f2,0 0 0 4px #c9a44a}',
    '.ptc-wa:hover{background:#1d4433}',
    '.ptc-more{display:block;margin-top:16px;color:#1d4433;font-size:14px;font-weight:600;text-align:center}',
    '.ptc-note{margin-top:16px;color:#75797a;font-size:12.5px;text-align:center}',
    '@media(max-width:600px){.ptc-tab{padding:13px 8px;font-size:11px}.ptc-title{font-size:25px}.ptc-head{padding-right:80px}}'
  ].join('');

  var style = document.createElement('style');
  style.textContent = css;
  document.head.appendChild(style);

  var tab = document.createElement('button');
  tab.type = 'button';
  tab.className = 'ptc-tab';
  tab.setAttribute('aria-controls', 'ptcPanel');
  tab.setAttribute('aria-expanded', 'false');
  tab.innerHTML = '<span aria-hidden="true">🎁</span>Regalos de fin de año';

  var panel = document.createElement('aside');
  panel.className = 'ptc-panel';
  panel.id = 'ptcPanel';
  panel.setAttribute('aria-labelledby', 'ptcTitulo');
  panel.innerHTML =
    '<button type="button" class="ptc-x" aria-label="Cerrar">×</button>' +
    '<div class="ptc-head"><span class="ptc-bow" aria-hidden="true"></span>' +
    '<div class="ptc-eyebrow">✦ Navidad y fin de año</div>' +
    '<div class="ptc-title" id="ptcTitulo">El regalo de fin de año</div>' +
    '<p class="ptc-sub">Canastas con una curaduría de productos gourmet para cerrar el año con un buen detalle.</p></div>' +
    '<div class="ptc-body"><ul class="ptc-list">' +
    NIVELES.map(function (n) {
      return '<li><a href="/canastas/#' + n.k + '"><span><b>' + n.n + '</b><small>' + n.d + '</small></span><strong>' + n.p + '</strong></a></li>';
    }).join('') +
    '</ul>' +
    '<a class="ptc-wa" target="_blank" rel="noopener" href="' + wa('¡Hola! Me interesa una canasta de regalo de fin de año 🎁') + '">🎁 Pedir mi regalo por WhatsApp</a>' +
    '<a class="ptc-more" href="/canastas/">Ver las canastas de fin de año →</a>' +
    '<p class="ptc-note">Precios en MXN · Envío incluido en CDMX y zona oriente</p></div>';

  function abrir(origen) {
    panel.classList.add('on');
    tab.setAttribute('aria-expanded', 'true');
    track(origen === 'auto' ? 'canastas_panel_auto' : 'canastas_panel_abrir');
  }
  function cerrar() {
    panel.classList.remove('on');
    tab.setAttribute('aria-expanded', 'false');
  }

  tab.addEventListener('click', function () { panel.classList.contains('on') ? cerrar() : abrir('tab'); });
  panel.querySelector('.ptc-x').addEventListener('click', cerrar);
  panel.querySelector('.ptc-wa').addEventListener('click', function () { track('canastas_whatsapp'); });
  document.addEventListener('keydown', function (e) { if (e.key === 'Escape') cerrar(); });

  function montar() {
    document.body.appendChild(tab);
    document.body.appendChild(panel);
    var visto = false;
    try { visto = sessionStorage.getItem('ptc-visto') === '1'; } catch (e) {}
    if (visto) return;
    setTimeout(function () {
      if (document.querySelector('dialog[open]') || panel.classList.contains('on')) return;
      try { sessionStorage.setItem('ptc-visto', '1'); } catch (e) {}
      abrir('auto');
    }, 6000);
  }
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', montar);
  else montar();
})();
