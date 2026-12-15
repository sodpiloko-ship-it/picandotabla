/* Canastas navideñas: panel lateral en las páginas de compra (David, 2026-12-15).
   Pestaña fija en el borde derecho; el panel se abre solo una vez por sesión y no tapa
   ningún diálogo abierto. Los niveles y precios viven aquí y en /canastas/index.html. */
(function () {
  if (window.__ptCanastas) return;
  window.__ptCanastas = true;
  if (/^\/canastas\//.test(location.pathname)) return;

  var WA = '525661317471';
  var NIVELES = [
    { k: 'esencial', n: 'Esencial', p: '$1,600', d: 'Un detalle gourmet bien elegido.' },
    { k: 'selecta', n: 'Selecta', p: '$4,400', d: 'Más variedad y mayor categoría.' },
    { k: 'gran-reserva', n: 'Gran Reserva', p: '$12,800', d: 'Nuestra curaduría de mayor nivel.' }
  ];
  var wa = function (texto) { return 'https://wa.me/' + WA + '?text=' + encodeURIComponent(texto); };
  var track = function (accion) {
    try { if (window.gtag) gtag('event', accion, { origen: 'panel_canastas' }); } catch (e) {}
  };

  var css = [
    '.ptc-tab{position:fixed;right:0;top:50%;transform:translateY(-50%);z-index:58;writing-mode:vertical-rl;display:flex;align-items:center;gap:8px;padding:16px 10px;border:0;border-radius:12px 0 0 12px;background:#7c2d3e;color:#fff;font:700 13px/1 "Work Sans",system-ui,sans-serif;letter-spacing:1.4px;text-transform:uppercase;cursor:pointer;box-shadow:-4px 6px 18px #26282a33}',
    '.ptc-tab:hover{background:#5e1f2e}.ptc-tab span{writing-mode:horizontal-tb;font-size:16px}',
    '.ptc-panel{position:fixed;top:0;right:0;z-index:72;width:min(380px,90vw);height:100%;overflow:auto;padding:30px 26px 26px;background:#fbfcfc;color:#26282a;font:15px/1.55 "Work Sans",system-ui,sans-serif;box-shadow:-18px 0 50px #26282a40;transform:translateX(105%);transition:transform .38s cubic-bezier(.2,.8,.2,1);visibility:hidden}',
    '.ptc-panel.on{transform:none;visibility:visible}',
    '.ptc-x{position:absolute;top:14px;right:14px;width:38px;height:38px;border:1px solid #d3d5d4;border-radius:50%;background:#fff;color:#26282a;font-size:20px;line-height:1;cursor:pointer}',
    '.ptc-eyebrow{color:#7c2d3e;font-size:11px;font-weight:700;letter-spacing:2px;text-transform:uppercase}',
    '.ptc-title{margin-top:10px;font:600 30px/1.1 "Lora",Georgia,serif;letter-spacing:-.5px}',
    '.ptc-sub{margin-top:10px;color:#55585a}',
    '.ptc-list{display:grid;gap:10px;margin:22px 0 0;padding:0;list-style:none}',
    '.ptc-list a{display:flex;align-items:center;justify-content:space-between;gap:14px;padding:15px 16px;border:1px solid #d3d5d4;border-radius:12px;background:#fff;color:#26282a;text-decoration:none;transition:border-color .15s}',
    '.ptc-list a:hover{border-color:#7c2d3e}.ptc-list b{display:block;font:600 18px/1.2 "Lora",Georgia,serif}.ptc-list small{display:block;margin-top:3px;color:#636769;font-size:13px}',
    '.ptc-list strong{flex:none;font:600 19px "Lora",Georgia,serif;color:#7c2d3e}',
    '.ptc-wa{display:flex;align-items:center;justify-content:center;gap:8px;min-height:50px;margin-top:20px;border-radius:999px;background:#26282a;color:#fff;font-weight:700;text-decoration:none}',
    '.ptc-wa:hover{background:#7c2d3e}',
    '.ptc-more{display:block;margin-top:14px;color:#7c2d3e;font-size:14px;font-weight:600;text-align:center}',
    '.ptc-note{margin-top:18px;color:#75797a;font-size:12.5px;text-align:center}',
    '@media(max-width:600px){.ptc-tab{padding:13px 8px;font-size:11px}.ptc-title{font-size:26px}}'
  ].join('');

  var style = document.createElement('style');
  style.textContent = css;
  document.head.appendChild(style);

  var tab = document.createElement('button');
  tab.type = 'button';
  tab.className = 'ptc-tab';
  tab.setAttribute('aria-controls', 'ptcPanel');
  tab.setAttribute('aria-expanded', 'false');
  tab.innerHTML = '<span aria-hidden="true">🎁</span>Canastas';

  var panel = document.createElement('aside');
  panel.className = 'ptc-panel';
  panel.id = 'ptcPanel';
  panel.setAttribute('aria-labelledby', 'ptcTitulo');
  panel.innerHTML =
    '<button type="button" class="ptc-x" aria-label="Cerrar">×</button>' +
    '<div class="ptc-eyebrow">Navidad · Canastas</div>' +
    '<div class="ptc-title" id="ptcTitulo">Canastas para regalar</div>' +
    '<p class="ptc-sub">Una curaduría de productos para regalar esta Navidad.</p>' +
    '<ul class="ptc-list">' +
    NIVELES.map(function (n) {
      return '<li><a href="/canastas/#' + n.k + '"><span><b>' + n.n + '</b><small>' + n.d + '</small></span><strong>' + n.p + '</strong></a></li>';
    }).join('') +
    '</ul>' +
    '<a class="ptc-wa" target="_blank" rel="noopener" href="' + wa('¡Hola! Me interesa una canasta navideña 🎁') + '">Pedir por WhatsApp</a>' +
    '<a class="ptc-more" href="/canastas/">Conocer las canastas →</a>' +
    '<p class="ptc-note">Precios en MXN · Entrega en CDMX y zona oriente</p>';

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
