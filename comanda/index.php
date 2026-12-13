<?php
// Comanda de Picando Tabla — pedidos, calendario de entregas, registro de ingresos y solicitudes de eventos.
// Sin sesión: pide correo + contraseña. Con sesión: el tablero del mes (formato del tablero DINEROS de David).
declare(strict_types=1);
require __DIR__ . '/lib.php';

$c = cmd_cfg();
$yo = cmd_current();
$msg = '';

// Mes que se está viendo (ventas, ingresos y calendario). Los pedidos sin entregar se ven siempre.
$mes = (string) ($_POST['mes'] ?? ($_GET['mes'] ?? ''));
if (preg_match('/\A\d{4}-(0[1-9]|1[0-2])\z/', $mes) !== 1) $mes = date('Y-m');

function cmd_volver(string $mes, string $aviso = ''): void {
    if ($aviso !== '') { cmd_session(); $_SESSION['cmd_aviso'] = $aviso; }
    header('Location: ./' . ($mes !== date('Y-m') ? '?mes=' . $mes : ''));
    exit;
}

const CMD_MESES = ['', 'enero', 'febrero', 'marzo', 'abril', 'mayo', 'junio', 'julio', 'agosto', 'septiembre', 'octubre', 'noviembre', 'diciembre'];
const CMD_DIAS = ['', 'lunes', 'martes', 'miércoles', 'jueves', 'viernes', 'sábado', 'domingo'];
function cmd_f(string $iso, string $forma = 'corta'): string {
    $d = DateTimeImmutable::createFromFormat('!Y-m-d', substr($iso, 0, 10));
    if ($d === false) return $iso;
    $dia = CMD_DIAS[(int) $d->format('N')]; $n = (int) $d->format('j'); $m = CMD_MESES[(int) $d->format('n')];
    if ($forma === 'larga') return $dia . ' ' . $n . ' de ' . $m;
    if ($forma === 'dia') return ['', 'lun', 'mar', 'mié', 'jue', 'vie', 'sáb', 'dom'][(int) $d->format('N')] . ' ' . $n . ' ' . substr($m, 0, 3);
    return $n . ' ' . substr($m, 0, 3);
}
function cmd_mes_txt(string $mes): string { return CMD_MESES[(int) substr($mes, 5, 2)] . ' de ' . substr($mes, 0, 4); }
function cmd_dinero(float $v): string { return ($v < 0 ? '−' : '') . '$' . number_format(abs($v), fmod($v, 1.0) === 0.0 ? 0 : 2); }

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $accion = (string) ($_POST['accion'] ?? '');
    if ($accion === 'login') {
        $email = strtolower(trim((string) ($_POST['email'] ?? '')));
        $pass  = (string) ($_POST['pass'] ?? '');
        if (cmd_throttled()) {
            $msg = 'Demasiados intentos. Espera unos minutos e inténtalo de nuevo.';
        } elseif (cmd_is_allowed($email) && cmd_pass_check($pass)) {
            cmd_login($email);
            header('Location: ./'); exit;
        } else {
            cmd_fail();
            $msg = 'Correo o contraseña incorrectos.';
        }
    } elseif ($accion === 'setpass') {
        // Bootstrap (solo mientras NO exista clave) o cambio de clave con sesión + clave actual.
        $nueva = (string) ($_POST['nueva'] ?? '');
        if (cmd_pass_hash() === null) {
            $msg = cmd_pass_set($nueva) ? 'Contraseña creada. Ya puedes entrar.' : 'La contraseña debe tener al menos 8 caracteres.';
        } elseif ($yo && cmd_csrf_ok($_POST['csrf'] ?? null) && cmd_pass_check((string) ($_POST['actual'] ?? ''))) {
            $msg = cmd_pass_set($nueva) ? 'Contraseña actualizada.' : 'La nueva debe tener al menos 8 caracteres.';
        } else {
            cmd_fail();
            http_response_code(403);
            $msg = 'No autorizado.';
        }
    } elseif ($accion === 'estado' && $yo && cmd_csrf_ok($_POST['csrf'] ?? null)) {
        $key = (string) ($_POST['key'] ?? '');
        $estado = (string) ($_POST['estado'] ?? '');
        if ($key !== '' && in_array($estado, ['nueva', 'confirmada', 'entregada'], true)) {
            cmd_set_estado($key, $estado, $yo);
        }
        cmd_volver($mes);
    } elseif ($accion === 'manual' && $yo && cmd_csrf_ok($_POST['csrf'] ?? null)) {
        // Pedido cerrado por WhatsApp u otra vía: se registra a mano para que la comanda tenga TODO.
        $items = [];
        foreach (preg_split('/\r?\n/', (string) ($_POST['items'] ?? '')) as $ln) {
            $ln = cmd_corta(strip_tags(trim($ln)), 120);
            if ($ln !== '') $items[] = $ln;
        }
        if (count($items)) {
            // La fecha llega del selector (AAAA-MM-DD): se guarda legible y exacta para el calendario.
            $fecha = cmd_corta(strip_tags(trim((string) ($_POST['fecha'] ?? ''))), 60);
            $iso = cmd_fecha_iso(['fecha_iso' => $fecha]);
            $rec = [
                'at' => date('c'),
                'nombre' => cmd_corta(strip_tags(trim((string) ($_POST['nombre'] ?? ''))), 120),
                'whatsapp' => cmd_corta(strip_tags(trim((string) ($_POST['whatsapp'] ?? ''))), 40),
                'zona' => cmd_corta(strip_tags(trim((string) ($_POST['zona'] ?? ''))), 80),
                'fecha' => $iso !== null ? cmd_f($iso, 'larga') : $fecha,
                'total' => is_numeric($_POST['total'] ?? null) ? (float) $_POST['total'] : 0,
                'items' => $items,
                'origen' => 'manual (' . $yo . ')',
            ];
            if ($iso !== null) $rec['fecha_iso'] = $iso;
            @mkdir(dirname(CMD_ORDERS), 0755, true);
            $json = json_encode($rec, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
            if ($json !== false) {
                @file_put_contents(CMD_ORDERS, $json . PHP_EOL, FILE_APPEND | LOCK_EX);
                cmd_set_estado(cmd_key($rec), 'confirmada', $yo); // lo registrado a mano ya está confirmado
            }
            cmd_volver($mes, 'Pedido registrado: quedó confirmado.');
        }
        cmd_volver($mes, 'No se registró: escribe al menos un producto.');
    } elseif ($accion === 'ingreso' && $yo && cmd_csrf_ok($_POST['csrf'] ?? null)) {
        // Cobro recibido. Si viene ligado a un pedido, cliente/concepto/folio salen del pedido, no del formulario.
        $in = ['fecha' => $_POST['fecha'] ?? '', 'monto' => $_POST['monto'] ?? '', 'forma' => $_POST['forma'] ?? '',
               'concepto' => $_POST['concepto'] ?? '', 'cliente' => $_POST['cliente'] ?? '', 'nota' => $_POST['nota'] ?? ''];
        $pedido = (string) ($_POST['pedido'] ?? '');
        $error = '';
        if ($pedido !== '') {
            $error = 'Ese pedido ya no está en la comanda.';
            foreach (cmd_jsonl(CMD_ORDERS) as $o) {
                if (cmd_key($o) !== $pedido) continue;
                $in['pedido'] = $pedido;
                $in['cliente'] = (string) ($o['nombre'] ?? '');
                $in['concepto'] = preg_replace('/\s*\(\$[\d,\.]+\)\s*$/', '', (string) (((array) ($o['items'] ?? []))[0] ?? 'Pedido'));
                $in['folio'] = (string) ($o['folio'] ?? '');
                $error = '';
                break;
            }
        }
        if ($error === '') $error = cmd_ingreso_add($in, $yo);
        cmd_volver($mes, $error === '' ? 'Ingreso registrado.' : 'No se registró el ingreso: ' . $error);
    } elseif ($accion === 'entrega' && $yo && cmd_csrf_ok($_POST['csrf'] ?? null)) {
        // Horario, dirección y punto del mapa de un pedido. Solo se tocan los campos que llegan.
        $in = array_intersect_key($_POST, array_flip(['hora', 'hasta', 'direccion', 'lat', 'lng', 'quitar_punto']));
        $ok = cmd_entrega_set((string) ($_POST['key'] ?? ''), $in, $yo);
        if (!empty($_POST['ajax'])) {
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['ok' => $ok]);
            exit;
        }
        cmd_volver($mes, $ok ? 'Entrega guardada.' : 'No se guardó: revisa la hora (formato 24 h, por ejemplo 14:30).');
    } elseif ($accion === 'ingreso_borrar' && $yo && cmd_csrf_ok($_POST['csrf'] ?? null)) {
        cmd_ingreso_del((string) ($_POST['id'] ?? ''));
        cmd_volver($mes, 'Ingreso quitado del registro.');
    } elseif ($accion === 'salir' && $yo) {
        cmd_logout();
        header('Location: ./'); exit;
    }
}

function cmd_head(string $title, bool $mapa = false): void {
    // Formato del tablero DINEROS (Archivo + IBM Plex Mono, cajas de línea fina, etiquetas mono), con el vino de la marca.
    echo '<!doctype html><html lang="es"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
       . '<meta name="robots" content="noindex,nofollow"><title>' . cmd_esc($title) . '</title>'
       . '<link rel="preconnect" href="https://fonts.googleapis.com"><link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>'
       . '<link href="https://fonts.googleapis.com/css2?family=Archivo:wght@400;500;600;700&family=IBM+Plex+Mono:wght@400;500&display=swap" rel="stylesheet">'
       . ($mapa ? '<link rel="stylesheet" href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css" integrity="sha256-p4NxAoJBhIIN+hmNHrzRCf9tD/miZyoHS5obTRR9BMY=" crossorigin="">'
                . '<script defer src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js" integrity="sha256-20nQCchB9co0qIjJZRGuk2/Z9VM+kNiyxNV1lvTlZBo=" crossorigin=""></script>' : '')
       . '<script>try{document.documentElement.dataset.tema=localStorage.getItem("pt-tema")||"oscuro"}catch(e){document.documentElement.dataset.tema="oscuro"}</script>'
       . '<style>' . <<<'CSS'
:root {
  --bg: #0e0e0d; --s1: #151413; --s2: #1b1a18; --s3: #232220; --line: #2a2926; --line2: #3a3835;
  --ink: #f2f0eb; --body: #c6c1b8; --mut: #9a958d; --mut2: #7d786f;
  --vino: #a3344b; --vino-h: #8a2a3e; --vino-txt: #ee8598; --vino-soft: #2a1519;
  --verde: #9fdcb4; --verde-soft: #13241a; --ambar: #e3bb5c; --ambar-soft: #2b2412; --wa: #4fdc8b;
  --sans: Archivo, "Segoe UI", Helvetica, Arial, sans-serif; --mono: "IBM Plex Mono", Consolas, monospace;
  color-scheme: dark;
}
:root[data-tema="claro"] {
  --bg: #efeee7; --s1: #f8f7f2; --s2: #eceae2; --s3: #dedbd1; --line: #d8d5ca; --line2: #b9b5a9;
  --ink: #141312; --body: #3a3733; --mut: #6b665f; --mut2: #8d8880;
  --vino: #7c2d3e; --vino-h: #63222f; --vino-txt: #7c2d3e; --vino-soft: #f5e4e8;
  --verde: #2a6044; --verde-soft: #dfece4; --ambar: #8a6100; --ambar-soft: #f5ebcd; --wa: #107a41;
  color-scheme: light;
}
* { box-sizing: border-box; }
[hidden] { display: none !important; }
body { margin: 0; background: var(--bg); color: var(--ink); font: 14px/1.5 var(--sans); -webkit-font-smoothing: antialiased; min-height: 100vh; }
::selection { background: var(--vino); color: #fff; }
h1, h2, h3, p { margin: 0; }
h1, h2, h3 { font-weight: 600; letter-spacing: -.02em; }
button, input, select, textarea { font: inherit; color: inherit; }
a { color: inherit; }
.num { font-variant-numeric: tabular-nums; }
.pos { color: var(--verde); } .neg { color: var(--vino-txt); } .warn { color: var(--ambar); }
.k, .caja h2, th, .kpi .t, label.c > span { font-family: var(--mono); font-size: 10.5px; font-weight: 400; letter-spacing: .16em; text-transform: uppercase; color: var(--mut); }
.peq { font-size: 12.5px; color: var(--mut); }
.tablero { padding: 0 clamp(14px, 3vw, 36px) 48px; max-width: 1480px; margin: 0 auto; display: flex; flex-direction: column; gap: 20px; }
.vista { display: flex; flex-direction: column; gap: 20px; }
.cabecera { position: sticky; top: 0; z-index: 10; background: color-mix(in srgb, var(--bg) 94%, transparent); backdrop-filter: blur(8px); margin-bottom: -8px; }
.nav { display: flex; align-items: center; gap: 10px 22px; flex-wrap: wrap; border-bottom: 1px solid var(--line); padding: 14px 0 12px; }
.marca-app { font-weight: 700; font-size: 17px; letter-spacing: .02em; text-transform: uppercase; color: var(--vino-txt); }
.tabs { display: flex; gap: 20px; flex-wrap: wrap; }
.tab { border: 0; background: none; padding: 6px 0; cursor: pointer; font-family: var(--mono); font-size: 11.5px; letter-spacing: .16em; text-transform: uppercase; color: var(--mut); border-bottom: 2px solid transparent; }
.tab:hover { color: var(--ink); }
.tab[aria-selected="true"] { color: var(--ink); border-bottom-color: var(--vino); }
.nav .der { margin-left: auto; display: flex; gap: 10px; align-items: center; flex-wrap: wrap; }
.nav form { display: contents; }
input, select, textarea { background: var(--s1); border: 1px solid var(--line2); border-radius: 3px; padding: 7px 10px; color: var(--ink); max-width: 100%; }
textarea { width: 100%; resize: vertical; }
:is(input, select, textarea, button, a, summary):focus-visible { outline: 2px solid var(--vino-txt); outline-offset: 2px; }
.barra { display: flex; flex-wrap: wrap; gap: 8px; align-items: center; }
.barra input[type="search"] { flex: 1 1 200px; min-width: 140px; }
.chips { display: flex; flex-wrap: wrap; gap: 6px; }
.chip, .boton { border: 1px solid var(--line2); background: transparent; border-radius: 3px; padding: 6px 12px; cursor: pointer; display: inline-block; text-decoration: none;
  font-family: var(--mono); font-size: 11px; letter-spacing: .12em; text-transform: uppercase; color: var(--body); white-space: nowrap; }
.chip:hover { border-color: var(--ink); color: var(--ink); }
.chip[aria-pressed="true"], .boton { background: var(--vino); border-color: var(--vino); color: #fff; }
.boton:hover { background: var(--vino-h); border-color: var(--vino-h); }
.chip.wa { color: var(--wa); border-color: color-mix(in srgb, var(--wa) 45%, transparent); }
.chip.wa:hover { border-color: var(--wa); color: var(--wa); }
.kpis { display: grid; grid-template-columns: repeat(auto-fit, minmax(150px, 1fr)); gap: 0; background: var(--s1); border: 1px solid var(--line); border-radius: 3px; overflow: hidden; }
.kpi { background: var(--s1); border: 0; box-shadow: 1px 0 0 var(--line), 0 1px 0 var(--line); padding: 14px 16px 15px; text-align: left; width: 100%; }
button.kpi { cursor: pointer; }
button.kpi:hover { background: var(--s2); }
.kpi.activo { background: var(--s2); box-shadow: inset 0 2px 0 var(--vino), 1px 0 0 var(--line), 0 1px 0 var(--line); }
.kpi .v { font-size: 25px; font-weight: 600; letter-spacing: -.03em; margin-top: 6px; line-height: 1.15; }
.kpi .d { font-size: 12px; color: var(--mut); margin-top: 3px; }
.kpi.pos .v { color: var(--verde); } .kpi.neg .v { color: var(--vino-txt); } .kpi.warn .v { color: var(--ambar); }
.fila { display: grid; grid-template-columns: repeat(auto-fit, minmax(300px, 1fr)); gap: 20px; }
.caja { background: var(--s1); border: 1px solid var(--line); border-radius: 3px; padding: 16px 18px; min-width: 0; }
.caja h2 { margin-bottom: 12px; }
.cifra { font-size: 30px; font-weight: 600; letter-spacing: -.035em; line-height: 1.1; }
.renglon { display: flex; justify-content: space-between; gap: 12px; padding: 9px 0; border-top: 1px solid var(--line); align-items: flex-start; }
.renglon:first-of-type { border-top: 0; padding-top: 0; }
.renglon b { font-weight: 600; }
.renglon > :first-child { flex: 1 1 0; min-width: 0; }
.renglon .der { text-align: right; flex: none; max-width: 58%; }
.renglon .peq { display: block; }
.barras { display: flex; flex-direction: column; gap: 9px; margin-top: 14px; }
.b { display: grid; grid-template-columns: minmax(90px, 38%) 1fr auto; gap: 10px; align-items: center; font-size: 13px; }
.b .n { overflow: hidden; text-overflow: ellipsis; white-space: nowrap; color: var(--body); }
.b .p { height: 6px; background: var(--s3); overflow: hidden; }
.b .p i { display: block; height: 100%; background: var(--verde); min-width: 2px; }
.tabla { overflow-x: auto; }
table { border-collapse: collapse; width: 100%; font-size: 13px; }
th { text-align: left; padding: 7px 10px; border-bottom: 1px solid var(--line2); white-space: nowrap; }
td { padding: 10px; border-bottom: 1px solid var(--line); vertical-align: top; color: var(--body); }
tbody tr:hover td { background: var(--s2); }
td.m, th.m { text-align: right; white-space: nowrap; }
td .peq, td .tipo { display: block; }
td b, td .fuerte { color: var(--ink); font-weight: 500; }
tr.pagado td:first-child { box-shadow: inset 2px 0 0 var(--verde); }
tr.total td { font-weight: 600; border-bottom: 0; color: var(--ink); border-top: 1px solid var(--line2); }
.monto { font-size: 15px; font-weight: 600; color: var(--ink); letter-spacing: -.02em; }
.monto.pos { color: var(--verde); }
.nota { border-left: 2px solid var(--line2); padding-left: 9px; margin-top: 6px; font-size: 12.5px; color: var(--mut); white-space: pre-line; }
.et { display: inline-block; border-radius: 2px; padding: 2px 7px; font-family: var(--mono); font-size: 10px; letter-spacing: .1em; text-transform: uppercase; border: 1px solid var(--line2); color: var(--mut); margin: 0 3px 3px 0; }
.et.nueva { color: var(--vino-txt); border-color: color-mix(in srgb, var(--vino-txt) 50%, transparent); background: var(--vino-soft); }
.et.confirmada, .et.p-confirmada { color: var(--ambar); border-color: color-mix(in srgb, var(--ambar) 45%, transparent); background: var(--ambar-soft); }
.et.entregada, .et.p-pagado { color: var(--verde); border-color: color-mix(in srgb, var(--verde) 40%, transparent); background: var(--verde-soft); }
.tipo { font-family: var(--mono); font-size: 10px; text-transform: uppercase; letter-spacing: .1em; color: var(--mut2); }
.vacio { color: var(--mut); padding: 18px 8px; text-align: center; }
.acc { display: flex; flex-wrap: wrap; gap: 6px; }
.acc form { display: contents; }
.aviso { border-color: var(--vino); color: var(--ink); }
.titulo-sec { display: flex; align-items: baseline; gap: 12px; flex-wrap: wrap; margin: 6px 0 -6px; }
.titulo-sec h2 { font-size: 20px; }
.titulo-sec h2::first-letter { text-transform: uppercase; }
.titulo-sec .der { margin-left: auto; display: flex; gap: 6px; }
details.panel > summary { cursor: pointer; list-style: none; display: flex; align-items: center; gap: 10px; font-family: var(--mono); font-size: 10.5px; letter-spacing: .16em; text-transform: uppercase; color: var(--mut); }
details.panel > summary::-webkit-details-marker { display: none; }
details.panel > summary::before { content: '+'; display: inline-grid; place-items: center; width: 18px; height: 18px; border: 1px solid var(--line2); border-radius: 2px; color: var(--ink); font-size: 13px; letter-spacing: 0; }
details.panel[open] > summary::before { content: '−'; }
details.panel > summary:hover { color: var(--ink); }
.forma { display: grid; grid-template-columns: repeat(auto-fit, minmax(190px, 1fr)); gap: 12px; margin-top: 14px; align-items: end; }
.forma .ancho { grid-column: 1 / -1; }
label.c { display: flex; flex-direction: column; gap: 5px; min-width: 0; }
label.c > :is(input, select, textarea) { width: 100%; }
.cobro { padding: 12px 0; border-top: 1px solid var(--line); }
.cobro:first-of-type { border-top: 0; padding-top: 0; }
.cobro .barra { margin-top: 8px; }
.cobro input[type="number"] { width: 110px; }
.cobro:target { outline: 2px solid var(--vino-txt); outline-offset: 6px; }
.met { display: grid; grid-template-columns: repeat(auto-fit, minmax(240px, 1fr)); gap: 0 22px; font-size: 13px; margin-top: 10px; }
.met div { display: flex; justify-content: space-between; gap: 10px; border-bottom: 1px solid var(--line); padding: 5px 0; }
.met span:first-child { color: var(--mut); flex: none; }
.met span:last-child { text-align: right; color: var(--body); overflow-wrap: anywhere; }
/* Calendario */
.cal { display: grid; grid-template-columns: repeat(7, minmax(0, 1fr)); border: 1px solid var(--line); border-radius: 3px; overflow: hidden; background: var(--s1); }
.cal .dh { padding: 7px 8px; font-family: var(--mono); font-size: 10.5px; letter-spacing: .16em; text-transform: uppercase; color: var(--mut); box-shadow: 1px 0 0 var(--line), 0 1px 0 var(--line2); }
.cal .d { min-height: 108px; padding: 6px 7px 8px; box-shadow: 1px 0 0 var(--line), 0 1px 0 var(--line); min-width: 0; display: flex; flex-direction: column; gap: 3px; }
.cal .d.fuera { background: var(--bg); }
.cal .d.fuera > * { opacity: .45; }
.cal .n { font-family: var(--mono); font-size: 11.5px; color: var(--mut); display: flex; justify-content: space-between; align-items: center; gap: 4px; }
.cal .n b { font-weight: 500; display: inline-grid; place-items: center; min-width: 22px; height: 22px; border-radius: 2px; }
.cal .d.hoy .n b { background: var(--vino); color: #fff; }
.cal .n .compras { color: var(--ambar); letter-spacing: .1em; text-transform: uppercase; font-size: 9.5px; }
.ev-c { display: block; font-size: 11.5px; line-height: 1.35; padding: 2px 6px; border-left: 2px solid var(--mut2); background: var(--s2); color: var(--body); white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.ev-c.confirmada { border-left-color: var(--ambar); }
.ev-c.entregada { border-left-color: var(--verde); color: var(--mut); }
.ev-c.nueva { border-left-color: var(--vino-txt); }
.ev-c.evento { border-left-style: dashed; border-left-color: var(--ink); background: transparent; }
.cal .ing { margin-top: auto; font-family: var(--mono); font-size: 10.5px; color: var(--verde); text-align: right; }
.leyenda { display: flex; flex-wrap: wrap; gap: 4px 14px; }
.leyenda span { display: inline-flex; align-items: center; gap: 6px; }
.leyenda i { width: 3px; height: 12px; background: var(--mut2); }
.leyenda i.confirmada { background: var(--ambar); } .leyenda i.entregada { background: var(--verde); } .leyenda i.nueva { background: var(--vino-txt); } .leyenda i.evento { background: var(--ink); }
.entrar { max-width: 420px; margin: 0 auto; width: 100%; }
/* Entregas: mapa y horarios */
.reparto { display: grid; grid-template-columns: minmax(0, 1.35fr) minmax(320px, 1fr); gap: 20px; align-items: start; }
#mapa { height: min(68vh, 640px); min-height: 340px; border: 1px solid var(--line); border-radius: 3px; background: var(--s2); z-index: 0; }
.caja.mapa { position: sticky; top: 76px; }
.marcando #mapa { cursor: crosshair; outline: 2px solid var(--vino-txt); outline-offset: 2px; }
:root:not([data-tema="claro"]) .leaflet-tile-pane { filter: invert(1) hue-rotate(180deg) brightness(.92) contrast(.9) saturate(.7); }
.leaflet-container { font: 12px/1.4 var(--sans); background: var(--s2); }
.pin { display: grid; place-items: center; width: 26px; height: 26px; border-radius: 50% 50% 50% 2px; transform: rotate(-45deg); background: var(--mut2); color: #fff; border: 2px solid #fff; box-shadow: 0 1px 4px rgb(0 0 0 / .5); }
.pin b { transform: rotate(45deg); font: 600 12px/1 var(--sans); }
.pin.nueva { background: #a3344b; } .pin.confirmada { background: #b78318; } .pin.entregada { background: #2a6044; }
.pin.sel { outline: 3px solid var(--vino-txt); outline-offset: 2px; }
.pin-n { display: inline-grid; place-items: center; min-width: 20px; height: 20px; padding: 0 5px; border-radius: 2px; background: var(--s3); font: 500 11px/1 var(--mono); color: var(--ink); margin-right: 6px; }
.ruta { padding: 14px 0; border-top: 1px solid var(--line); }
.ruta:first-of-type { border-top: 0; padding-top: 0; }
.ruta.sel { box-shadow: inset 3px 0 0 var(--vino-txt); padding-left: 12px; }
.ruta .barra { margin: 8px 0; align-items: flex-end; }
.ruta label.c.crece { flex: 1 1 170px; }
.ruta input[type="time"] { width: 112px; }
.guardado { font-family: var(--mono); font-size: 10.5px; letter-spacing: .1em; text-transform: uppercase; color: var(--verde); align-self: center; }
.guardado.mal { color: var(--vino-txt); }
.pista-mapa { margin-bottom: 10px; }
.pista-mapa.on { color: var(--vino-txt); }
@media (max-width: 980px) { .reparto { grid-template-columns: 1fr; } .caja.mapa { position: static; } #mapa { height: 52vh; } }
@media (max-width: 760px) {
  .cabecera { position: static; }
  .kpis { grid-template-columns: repeat(2, 1fr); }
  .kpi .v { font-size: 21px; }
  /* La tabla de pedidos se apila: una ficha por pedido, con los botones a la mano. */
  table.apila thead { display: none; }
  table.apila, table.apila tbody, table.apila tr, table.apila td { display: block; width: 100%; }
  table.apila tr { padding: 12px 0; border-bottom: 1px solid var(--line2); }
  table.apila tr:hover td { background: none; }
  table.apila td { border: 0; padding: 3px 0; text-align: left; }
  table.apila td.m { text-align: left; }
  table.apila td[data-t]::before { content: attr(data-t) ' · '; font-family: var(--mono); font-size: 10px; letter-spacing: .12em; text-transform: uppercase; color: var(--mut2); }
  table.apila tr.pagado { box-shadow: inset 2px 0 0 var(--verde); padding-left: 10px; }
  table.apila tr.pagado td:first-child { box-shadow: none; }
  table.apila .acc { margin-top: 6px; }
  table.apila .chip { padding: 9px 13px; }
  .cal .d { min-height: 62px; padding: 4px; }
  .cal .dh { padding: 6px 4px; letter-spacing: .06em; text-align: center; }
  .ev-c { height: 5px; padding: 0; font-size: 0; border-left-width: 0; background: var(--mut2); }
  .ev-c.confirmada { background: var(--ambar); } .ev-c.entregada { background: var(--verde); } .ev-c.nueva { background: var(--vino-txt); }
  .ev-c.evento { background: transparent; border: 1px dashed var(--ink); }
  .cal .n .compras { font-size: 0; } .cal .n .compras::after { content: '🛒'; font-size: 11px; }
  .cal .ing { font-size: 9px; letter-spacing: -.02em; }
}
@media (prefers-reduced-motion: no-preference) { .kpi, .chip, .tab, .boton { transition: background .12s, border-color .12s, color .12s; } }
CSS
       . '</style></head><body><main class="tablero">';
}

if (!$yo) {
    cmd_head('Comanda · ' . $c['brand']);
    echo '<div class="nav" style="justify-content:center;margin-top:8vh;border:0"><div class="marca-app">' . cmd_esc($c['brand']) . '</div></div>'
       . '<div class="caja entrar"><h2>Comanda de órdenes</h2>';
    if ($msg) echo '<p class="caja aviso" style="margin-bottom:14px">' . cmd_esc($msg) . '</p>';
    echo '<form method="post" style="display:flex;flex-direction:column;gap:12px"><input type="hidden" name="accion" value="login">'
       . '<label class="c"><span>Tu correo</span><input type="email" name="email" required placeholder="tucorreo@ejemplo.com" autocomplete="username"></label>'
       . '<label class="c"><span>Contraseña</span><input type="password" name="pass" required placeholder="Tu contraseña" autocomplete="current-password"></label>'
       . '<button class="boton" style="padding:11px">Entrar</button></form>'
       . '</div></main></body></html>';
    exit;
}

// ---------- datos del tablero ----------
$MX = new DateTimeZone('America/Mexico_City');
$hoy = date('Y-m-d');
$estados = cmd_estados();
$orders  = array_reverse(cmd_jsonl(CMD_ORDERS));   // más reciente primero
$eventos = array_reverse(cmd_jsonl(CMD_EVENTOS));
$csrf = cmd_csrf();
cmd_session();
if ($msg === '' && !empty($_SESSION['cmd_aviso'])) { $msg = (string) $_SESSION['cmd_aviso']; unset($_SESSION['cmd_aviso']); }

$ingresos = cmd_ingresos_manuales();
$entregas = cmd_entregas();
$filas = [];
foreach ($orders as $o) {
    $key = cmd_key($o);
    $estado = cmd_estado_de($estados, $key);
    $pago = cmd_pago($o);
    $cod = $pago === null ? '' : (['pagado' => 'pagado', 'pendiente' => 'pendiente', 'reembolsado' => 'reembolsado'][$pago['estado'] ?? ''] ?? 'sinpagar');
    try { $at = (new DateTime((string) ($o['at'] ?? '')))->setTimezone($MX); } catch (Throwable $t) { $at = null; }
    $auto = cmd_ingreso_auto($o, $pago);
    if ($auto !== null) $ingresos[] = $auto;
    $filas[$key] = [
        'o' => $o, 'key' => $key, 'estado' => $estado, 'pago' => $pago, 'cod' => $cod,
        'dia' => $at ? $at->format('Y-m-d') : '', 'hora' => $at ? $at->format('H:i') : '',
        'total' => (float) ($o['total'] ?? 0), 'entrega' => cmd_fecha_iso($o, $pago),
        // Venta = pedido confirmado, entregado o ya pagado en línea (un carrito sin pagar no es venta).
        'venta' => ($estado !== 'nueva' || $cod === 'pagado') && $cod !== 'reembolsado',
        'abandonado' => $cod === 'sinpagar' && $estado === 'nueva',
        'cobrado' => 0.0,
    ];
    // Horario pactado y punto del mapa; la hora real es cuando se marcó "entregada".
    $en = is_array($entregas[$key] ?? null) ? $entregas[$key] : [];
    $fi = &$filas[$key];
    $fi['hora'] = (string) ($en['hora'] ?? ''); $fi['hasta'] = (string) ($en['hasta'] ?? '');
    $fi['direccion'] = (string) ($en['direccion'] ?? '');
    $fi['lat'] = isset($en['lat'], $en['lng']) ? (float) $en['lat'] : null;
    $fi['lng'] = isset($en['lat'], $en['lng']) ? (float) $en['lng'] : null;
    $fi['real'] = ''; $fi['tarde'] = null;
    if ($estado === 'entregada' && !empty($estados[$key]['at'])) {
        try {
            $real = (new DateTime((string) $estados[$key]['at']))->setTimezone($MX);
            $fi['real'] = $real->format('Y-m-d H:i');
            if ($fi['hora'] !== '' && $fi['entrega'] !== null && $real->format('Y-m-d') === $fi['entrega']) {
                // A tiempo = antes del fin de la ventana; sin ventana, hasta 30 min después de la hora.
                $limite = $fi['hasta'] !== '' ? new DateTime($fi['entrega'] . ' ' . $fi['hasta'], $MX) : (new DateTime($fi['entrega'] . ' ' . $fi['hora'], $MX))->modify('+30 minutes');
                $fi['tarde'] = max(0, (int) ceil(($real->getTimestamp() - $limite->getTimestamp()) / 60));
            }
        } catch (Throwable $t) {}
    }
    unset($fi);
}
usort($ingresos, function ($a, $b) { return strcmp((string) ($b['fecha'] ?? ''), (string) ($a['fecha'] ?? '')) ?: strcmp((string) ($b['at'] ?? ''), (string) ($a['at'] ?? '')); });
foreach ($ingresos as $i) {
    $p = (string) ($i['pedido'] ?? '');
    if ($p !== '' && isset($filas[$p])) $filas[$p]['cobrado'] += (float) ($i['monto'] ?? 0);
}

$cuenta = ['nueva' => 0, 'confirmada' => 0, 'entregada' => 0];
$entregadasMes = 0; $vendido = 0.0; $ventasMes = 0; $porCobrar = 0.0; $pendientes = [];
foreach ($filas as $k => $f) {
    $cuenta[$f['estado']] = ($cuenta[$f['estado']] ?? 0) + 1;
    $delMes = strncmp($f['dia'], $mes, 7) === 0;
    if ($delMes && $f['estado'] === 'entregada') $entregadasMes++;
    if ($delMes && $f['venta']) { $vendido += $f['total']; $ventasMes++; }
    // Por cobrar: ventas desde que empezó el registro a las que les falta dinero por registrar.
    $falta = ($f['venta'] && $f['dia'] >= CMD_INGRESOS_DESDE) ? round($f['total'] - $f['cobrado'], 2) : 0.0;
    $filas[$k]['falta'] = max(0.0, $falta);
    if ($falta > 0) { $porCobrar += $falta; $pendientes[] = $k; }
}
$ingMes = array_values(array_filter($ingresos, function ($i) use ($mes) { return strncmp((string) ($i['fecha'] ?? ''), $mes, 7) === 0; }));
$cobradoMes = array_sum(array_map(function ($i) { return (float) ($i['monto'] ?? 0); }, $ingMes));
$evMes = array_values(array_filter($eventos, function ($ev) use ($mes) { return strncmp((string) ($ev['at'] ?? ''), $mes, 7) === 0; }));
$registroAbierto = $mes >= substr(CMD_INGRESOS_DESDE, 0, 7);

// Calendario del mes: entregas (por su fecha), eventos solicitados e ingresos por día.
$cal = [];
foreach ($filas as $f) {
    if ($f['entrega'] === null || $f['abandonado'] || $f['cod'] === 'reembolsado') continue;
    $cal[$f['entrega']]['entregas'][] = $f;
}
foreach ($cal as $iso => $dd) {
    if (!empty($dd['entregas'])) usort($cal[$iso]['entregas'], function ($a, $b) { return strcmp($a['hora'] !== '' ? $a['hora'] : '99', $b['hora'] !== '' ? $b['hora'] : '99'); });
}
foreach ($eventos as $ev) {
    $iso = cmd_fecha_iso(['fecha' => $ev['fecha'] ?? '', 'at' => $ev['at'] ?? '']);
    if ($iso !== null) $cal[$iso]['eventos'][] = $ev;
}
foreach ($ingresos as $i) $cal[(string) $i['fecha']]['ingreso'] = ($cal[(string) $i['fecha']]['ingreso'] ?? 0) + (float) $i['monto'];
$sinFecha = array_filter($filas, function ($f) { return $f['entrega'] === null && !$f['abandonado'] && $f['estado'] !== 'entregada' && $f['cod'] !== 'reembolsado'; });

$primero = new DateTimeImmutable($mes . '-01');
$mesAnt = $primero->modify('-1 month')->format('Y-m');
$mesSig = $primero->modify('+1 month')->format('Y-m');
$dia = cmd_dia_compras();
$diaTxt = cmd_f($dia->format('Y-m-d'), 'larga');
$gcal = 'https://calendar.google.com/calendar/render?action=TEMPLATE'
      . '&text=' . rawurlencode('Compras Picando Tabla (' . $cuenta['confirmada'] . ' pedidos)')
      . '&dates=' . $dia->format('Ymd') . 'T090000/' . $dia->format('Ymd') . 'T110000'
      . '&ctz=America/Mexico_City'
      . '&details=' . rawurlencode('Lista completa en https://picandotabla.com/comanda/');

$oculto = '<input type="hidden" name="csrf" value="' . cmd_esc($csrf) . '"><input type="hidden" name="mes" value="' . cmd_esc($mes) . '">';
$formas = '';
foreach (CMD_FORMAS as $v => $t) $formas .= '<option value="' . cmd_esc($v) . '">' . cmd_esc($t) . '</option>';
$kpi = function (string $t, string $v, string $d, string $cls = '', string $ver = ''): string {
    $dentro = '<div class="t">' . cmd_esc($t) . '</div><div class="v num">' . cmd_esc($v) . '</div><div class="d">' . cmd_esc($d) . '</div>';
    return $ver !== '' ? '<button type="button" class="kpi ' . $cls . '" data-ver="' . cmd_esc($ver) . '">' . $dentro . '</button>' : '<div class="kpi ' . $cls . '">' . $dentro . '</div>';
};
$pl = function (int $n, string $s, string $p): string { return $n . ' ' . ($n === 1 ? $s : $p); };
$origenTxt = function (array $o): string {
    $or = (string) ($o['origen'] ?? '');
    if ($or === 'pago_en_linea') return 'pago en línea';
    if ($or === 'pago_libre') return 'liga de pago';
    return $or !== '' ? $or : 'sitio web';
};
$sinPrecio = function ($it): string { return (string) preg_replace('/\s*\(\$[\d,\.]+\)\s*$/', '', (string) $it); };

cmd_head('Comanda · ' . $c['brand'], true);
?>
<header class="cabecera">
  <nav class="nav">
    <div class="marca-app"><?= cmd_esc($c['brand']) ?></div>
    <div class="tabs" role="tablist">
      <button class="tab" role="tab" type="button" data-vista="pedidos" aria-selected="true">Pedidos</button>
      <button class="tab" role="tab" type="button" data-vista="calendario" aria-selected="false">Calendario</button>
      <button class="tab" role="tab" type="button" data-vista="entregas" aria-selected="false">Entregas</button>
      <button class="tab" role="tab" type="button" data-vista="ingresos" aria-selected="false">Ingresos</button>
      <button class="tab" role="tab" type="button" data-vista="eventos" aria-selected="false">Eventos<?= count($eventos) ? ' (' . count($eventos) . ')' : '' ?></button>
    </div>
    <div class="der">
      <span class="k">Al <?= cmd_esc(cmd_f($hoy)) ?></span>
      <input id="fMes" type="month" value="<?= cmd_esc($mes) ?>" aria-label="Mes">
      <button class="chip" id="tema" type="button" aria-label="Cambiar entre tema claro y oscuro">Tema</button>
      <form method="post"><input type="hidden" name="accion" value="salir"><button class="chip" title="<?= cmd_esc($yo) ?>">Salir</button></form>
    </div>
  </nav>
</header>
<?php if ($msg): ?><div class="caja aviso" role="status"><?= cmd_esc($msg) ?></div><?php endif; ?>

<div class="titulo-sec">
  <h2><?= cmd_esc(cmd_mes_txt($mes)) ?></h2>
  <span class="k">Ventas, ingresos y calendario del mes. Los pedidos sin entregar se ven siempre.</span>
  <span class="der">
    <a class="chip" href="./?mes=<?= cmd_esc($mesAnt) ?>" aria-label="Mes anterior">‹ <?= cmd_esc(substr(CMD_MESES[(int) substr($mesAnt, 5, 2)], 0, 3)) ?></a>
    <?php if ($mes !== date('Y-m')): ?><a class="chip" href="./">Hoy</a><?php endif; ?>
    <a class="chip" href="./?mes=<?= cmd_esc($mesSig) ?>" aria-label="Mes siguiente"><?= cmd_esc(substr(CMD_MESES[(int) substr($mesSig, 5, 2)], 0, 3)) ?> ›</a>
  </span>
</div>

<section class="kpis" id="kpis">
<?php
echo $kpi('Nuevas', (string) $cuenta['nueva'], 'Por confirmar', $cuenta['nueva'] ? 'neg' : '', 'nueva')
   . $kpi('Confirmadas', (string) $cuenta['confirmada'], 'Por comprar y entregar', $cuenta['confirmada'] ? 'warn' : '', 'confirmada')
   . $kpi('Entregadas', (string) $entregadasMes, 'Pedidos del mes ya entregados', '', 'entregada')
   . $kpi('Vendido', cmd_dinero($vendido), $pl($ventasMes, 'venta', 'ventas') . ' del mes (confirmadas o pagadas)')
   . $kpi('Cobrado', cmd_dinero($cobradoMes), $registroAbierto ? $pl(count($ingMes), 'ingreso registrado', 'ingresos registrados') : 'El registro empieza en dic 2026', 'pos', 'ingresos')
   . $kpi('Por cobrar', cmd_dinero($porCobrar), $pl(count($pendientes), 'venta sin cobro completo', 'ventas sin cobro completo'), $porCobrar > 0 ? 'warn' : '', 'porcobrar')
   . $kpi('Entregas hoy', (string) count($cal[$hoy]['entregas'] ?? []), 'Programadas para ' . cmd_f($hoy, 'dia'), '', 'entregas')
   . $kpi('Eventos', (string) count($evMes), 'Solicitudes de catering del mes', '', 'eventos');
?>
</section>

<!-- ============================ PEDIDOS ============================ -->
<div class="vista" data-vista="pedidos">
  <section class="fila">
    <div class="caja">
      <h2>Día de compras · <?= cmd_esc($diaTxt) ?></h2>
<?php
if ($cuenta['confirmada']) {
    $agg = [];
    foreach ($filas as $f) {
        if ($f['estado'] !== 'confirmada') continue;
        foreach ((array) ($f['o']['items'] ?? []) as $it) {
            $nm = preg_replace('/^\d+x\s*/', '', $sinPrecio($it));
            $agg[$nm] = ($agg[$nm] ?? 0) + (preg_match('/^(\d+)x/', (string) $it, $m) ? (int) $m[1] : 1);
        }
    }
    foreach ($agg as $nm => $qty) echo '<div class="renglon"><div>' . cmd_esc((string) $nm) . '</div><div class="der num"><b>' . (int) $qty . '×</b></div></div>';
} else {
    echo '<p class="peq">Confirma pedidos y aquí se arma sola la lista de compras de la semana.</p>';
}
?>
      <div class="acc" style="margin-top:14px">
        <a class="chip" href="agenda.php">Agendar (.ics)</a>
        <a class="chip" target="_blank" rel="noopener" href="<?= cmd_esc($gcal) ?>">Google Calendar</a>
      </div>
    </div>
    <div class="caja">
      <h2>Por entregar · <?= (int) $cuenta['confirmada'] ?></h2>
<?php
$porEntregar = array_filter($filas, function ($f) { return $f['estado'] === 'confirmada'; });
uasort($porEntregar, function ($a, $b) { return strcmp($a['entrega'] ?? '9999', $b['entrega'] ?? '9999'); });
if (!$porEntregar) echo '<p class="peq">No hay pedidos confirmados pendientes de entrega.</p>';
foreach ($porEntregar as $f) {
    $o = $f['o'];
    echo '<div class="renglon"><div><b>' . cmd_esc($o['nombre'] ?: 'Sin nombre') . '</b>'
       . '<span class="peq">' . cmd_esc($sinPrecio(((array) ($o['items'] ?? []))[0] ?? '')) . (!empty($o['zona']) ? ' · ' . cmd_esc($o['zona']) : '') . '</span></div>'
       . '<div class="der"><span class="' . ($f['entrega'] !== null && $f['entrega'] < $hoy ? 'neg' : '') . '">' . cmd_esc($f['entrega'] !== null ? cmd_f($f['entrega'], 'dia') : (($o['fecha'] ?? '') ?: 'Sin fecha')) . '</span>'
       . '<span class="peq num">' . cmd_dinero($f['total']) . ($f['falta'] > 0 ? ' · falta ' . cmd_dinero($f['falta']) : '') . '</span></div></div>';
}
?>
    </div>
  </section>

  <section class="caja" id="secPedidos">
    <h2 id="tituloPedidos">Pedidos</h2>
    <details class="panel" style="margin-bottom:14px">
      <summary>Registrar pedido manual (cerrado por WhatsApp)</summary>
      <form method="post" class="forma">
        <input type="hidden" name="accion" value="manual"><?= $oculto ?>
        <label class="c"><span>Cliente</span><input name="nombre" required placeholder="Nombre"></label>
        <label class="c"><span>WhatsApp</span><input name="whatsapp" inputmode="tel" placeholder="10 dígitos"></label>
        <label class="c"><span>Zona o colonia</span><input name="zona"></label>
        <label class="c"><span>Día de entrega</span><input name="fecha" type="date" min="<?= cmd_esc($hoy) ?>"></label>
        <label class="c ancho"><span>Productos, uno por línea</span><textarea name="items" rows="3" required placeholder="1x Tabla de la anfitriona&#10;1x Mensajería CDMX"></textarea></label>
        <label class="c"><span>Total $</span><input name="total" type="number" step="1" min="0" inputmode="numeric"></label>
        <div><button class="boton">Registrar (queda confirmado)</button></div>
      </form>
    </details>
    <div class="barra" style="margin-bottom:12px">
      <div class="chips" id="fEstado" role="group" aria-label="Estado del pedido">
        <button class="chip" type="button" data-estado="activos" aria-pressed="true">Activos</button>
        <button class="chip" type="button" data-estado="nueva" aria-pressed="false">Nuevas</button>
        <button class="chip" type="button" data-estado="confirmada" aria-pressed="false">Confirmadas</button>
        <button class="chip" type="button" data-estado="entregada" aria-pressed="false">Entregadas</button>
        <button class="chip" type="button" data-estado="" aria-pressed="false">Todos</button>
      </div>
      <select id="fPago" aria-label="Pago">
        <option value="">Cualquier pago</option>
        <option value="pagado">Pagado en línea</option>
        <option value="pendiente">Pago en proceso</option>
        <option value="sinpagar">No completó el pago</option>
        <option value="reembolsado">Reembolsado</option>
        <option value="falta">Con cobro por registrar</option>
      </select>
      <input id="fTexto" type="search" placeholder="Buscar cliente, producto, zona o folio">
    </div>
    <div class="tabla"><table class="apila">
      <thead><tr><th>Recibido</th><th>Cliente</th><th>Pedido</th><th>Entrega</th><th>Estado</th><th class="m">Monto</th><th>Acciones</th></tr></thead>
      <tbody id="filas">
<?php
$n = 0;
foreach ($filas as $f) {
    $activo = $f['estado'] !== 'entregada';
    if (!$activo && strncmp($f['dia'], $mes, 7) !== 0) continue;   // lo entregado de otros meses se ve en su mes
    $n++;
    $o = $f['o']; $pago = $f['pago'];
    $pill = $pago !== null ? cmd_pago_pill($pago) : null;
    $txt = cmd_minus(implode(' ', [$o['nombre'] ?? '', $o['whatsapp'] ?? '', $o['zona'] ?? '', $o['folio'] ?? '', $o['fecha'] ?? '', implode(' ', (array) ($o['items'] ?? [])), $o['notas'] ?? '']));
    echo '<tr class="' . ($f['cod'] === 'pagado' ? 'pagado' : '') . '" data-estado="' . cmd_esc($f['estado']) . '" data-pago="' . cmd_esc($f['cod']) . '" data-falta="' . ($f['falta'] > 0 ? '1' : '') . '" data-txt="' . cmd_esc($txt) . '">'
       . '<td><span class="fuerte">' . cmd_esc($f['dia'] !== '' ? cmd_f($f['dia']) : '—') . '</span> <span class="peq">' . cmd_esc($f['hora']) . '</span>'
       . '<span class="tipo">' . cmd_esc($origenTxt($o)) . '</span></td>'
       . '<td><b>' . cmd_esc($o['nombre'] ?: 'Sin nombre') . '</b>'
       . (!empty($o['whatsapp']) ? '<span class="peq num">' . cmd_esc($o['whatsapp']) . '</span>' : '')
       . (!empty($o['zona']) ? '<span class="peq">' . cmd_esc($o['zona']) . '</span>' : '') . '</td>'
       . '<td>' . implode('<br>', array_map('cmd_esc', (array) ($o['items'] ?? [])))
       . (!empty($o['notas']) ? '<div class="nota">' . cmd_esc($o['notas']) . '</div>' : '')
       . (!empty($o['folio']) ? '<span class="tipo">' . cmd_esc($o['folio']) . '</span>' : '') . '</td>'
       . '<td data-t="Entrega">' . ($f['entrega'] !== null ? '<span class="fuerte">' . cmd_esc(cmd_f($f['entrega'], 'dia')) . '</span>' : cmd_esc(($o['fecha'] ?? '') ?: '—'))
       . ($f['hora'] !== '' ? ' <span class="fuerte num">' . cmd_esc($f['hora'] . ($f['hasta'] !== '' ? '–' . $f['hasta'] : '')) . '</span>' : '')
       // Si la fecha se dedujo de un texto vago ("viernes 18", "el sábado"), se enseña lo que escribió el cliente.
       . ($f['entrega'] !== null && ($o['fecha'] ?? '') !== '' && empty($o['fecha_iso']) && $pago === null
          && preg_match('~\d{4}-\d|\d\s*[/.]\s*\d|\d\s*(de\s+)?(ene|feb|mar|abr|may|jun|jul|ago|sep|set|oct|nov|dic)~i', (string) $o['fecha']) !== 1
          ? '<span class="peq">«' . cmd_esc($o['fecha']) . '»</span>' : '') . '</td>'
       . '<td><span class="et ' . cmd_esc($f['estado']) . '">' . cmd_esc($f['estado']) . '</span>'
       . ($pill ? '<span class="et ' . cmd_esc($pill[0]) . '">' . cmd_esc(preg_replace('/^[^\p{L}\p{N}$]+/u', '', $pill[1])) . '</span>' : '')
       . ($f['falta'] > 0 && $f['cobrado'] > 0 ? '<span class="peq">Cobrado ' . cmd_dinero($f['cobrado']) . ' · falta ' . cmd_dinero($f['falta']) . '</span>' : '')
       . ($f['venta'] && $f['falta'] <= 0 && $f['dia'] >= CMD_INGRESOS_DESDE && $f['cod'] !== 'pagado' ? '<span class="et p-pagado">Cobrado</span>' : '') . '</td>'
       . '<td class="m num"><span class="monto">' . cmd_dinero($f['total']) . '</span></td>'
       . '<td><div class="acc">';
    $wa = cmd_wa_link($o, $pago);
    if ($wa) echo '<a class="chip wa" target="_blank" rel="noopener" href="' . cmd_esc($wa) . '">WhatsApp</a>';
    if ($f['falta'] > 0) echo '<a class="chip" data-cobrar="' . cmd_esc($f['key']) . '" href="#cobro-' . cmd_esc($f['key']) . '">Registrar cobro</a>';
    foreach (['confirmada' => 'Confirmar', 'entregada' => 'Entregada', 'nueva' => 'Volver a nueva'] as $val => $lbl) {
        if ($val === $f['estado']) continue;
        echo '<form method="post"><input type="hidden" name="accion" value="estado">' . $oculto
           . '<input type="hidden" name="key" value="' . cmd_esc($f['key']) . '">'
           . '<input type="hidden" name="estado" value="' . cmd_esc($val) . '">'
           . '<button class="chip">' . cmd_esc($lbl) . '</button></form>';
    }
    echo '</div></td></tr>';
}
?>
        <tr id="sinFilas"<?= $n ? ' hidden' : '' ?>><td colspan="7" class="vacio">No hay pedidos con ese filtro. Cada pedido del sitio aparece aquí y además llega por correo.</td></tr>
      </tbody>
    </table></div>
  </section>
</div>

<!-- ============================ CALENDARIO ============================ -->
<div class="vista" data-vista="calendario">
  <section class="caja">
    <h2>Entregas de <?= cmd_esc(cmd_mes_txt($mes)) ?></h2>
    <div class="cal">
<?php
foreach (['Lun', 'Mar', 'Mié', 'Jue', 'Vie', 'Sáb', 'Dom'] as $dh) echo '<div class="dh">' . $dh . '</div>';
$d = $primero->modify('monday this week');
$fin = $primero->modify('last day of this month')->modify('sunday this week');
$compras = $dia->format('Y-m-d');
for (; $d <= $fin; $d = $d->modify('+1 day')) {
    $iso = $d->format('Y-m-d');
    $c0 = $cal[$iso] ?? [];
    echo '<div class="d' . ($d->format('Y-m') !== $mes ? ' fuera' : '') . ($iso === $hoy ? ' hoy' : '') . '">'
       . '<div class="n"><b>' . (int) $d->format('j') . '</b>' . ($iso === $compras ? '<span class="compras">Compras</span>' : '') . '</div>';
    foreach ($c0['entregas'] ?? [] as $f) {
        $t = ($f['hora'] !== '' ? $f['hora'] . ' ' : '') . ($f['o']['nombre'] ?: 'Sin nombre') . ' · ' . cmd_dinero($f['total']);
        echo '<span class="ev-c ' . cmd_esc($f['estado']) . '" title="' . cmd_esc($t . ' · ' . $f['estado']) . '">' . cmd_esc($t) . '</span>';
    }
    foreach ($c0['eventos'] ?? [] as $ev) {
        $t = 'Evento · ' . ($ev['nombre'] ?? 'Sin nombre') . (!empty($ev['personas']) ? ' · ' . $ev['personas'] . ' pers.' : '');
        echo '<span class="ev-c evento" title="' . cmd_esc($t . ' (solicitud, sin cerrar)') . '">' . cmd_esc($t) . '</span>';
    }
    if (!empty($c0['ingreso'])) echo '<div class="ing num">+' . cmd_dinero((float) $c0['ingreso']) . '</div>';
    echo '</div>';
}
?>
    </div>
    <div class="leyenda peq" style="margin-top:12px">
      <span><i class="nueva"></i>Por confirmar</span><span><i class="confirmada"></i>Confirmada</span><span><i class="entregada"></i>Entregada</span>
      <span><i class="evento"></i>Solicitud de evento</span><span class="pos">+$ ingreso registrado ese día</span>
    </div>
  </section>
  <section class="fila">
    <div class="caja">
      <h2>Agenda del mes</h2>
<?php
$hay = false;
for ($d = $primero; $d->format('Y-m') === $mes; $d = $d->modify('+1 day')) {
    $iso = $d->format('Y-m-d');
    foreach ($cal[$iso]['entregas'] ?? [] as $f) {
        $hay = true; $o = $f['o'];
        echo '<div class="renglon"><div><b>' . cmd_esc(cmd_f($iso, 'dia')) . ($f['hora'] !== '' ? ' ' . cmd_esc($f['hora']) : '') . ' · ' . cmd_esc($o['nombre'] ?: 'Sin nombre') . '</b>'
           . '<span class="peq">' . cmd_esc(implode(' · ', array_map($sinPrecio, (array) ($o['items'] ?? [])))) . '</span>'
           . (!empty($o['zona']) ? '<span class="peq">' . cmd_esc($o['zona']) . '</span>' : '') . '</div>'
           . '<div class="der"><span class="et ' . cmd_esc($f['estado']) . '">' . cmd_esc($f['estado']) . '</span><span class="peq num">' . cmd_dinero($f['total']) . '</span></div></div>';
    }
    foreach ($cal[$iso]['eventos'] ?? [] as $ev) {
        $hay = true;
        echo '<div class="renglon"><div><b>' . cmd_esc(cmd_f($iso, 'dia')) . ' · ' . cmd_esc($ev['nombre'] ?? 'Sin nombre') . '</b>'
           . '<span class="peq">' . cmd_esc(implode(' · ', array_filter([(string) ($ev['evento'] ?? ''), !empty($ev['personas']) ? $ev['personas'] . ' personas' : '', (string) ($ev['zona'] ?? '')]))) . '</span></div>'
           . '<div class="der"><span class="et">Solicitud de evento</span><span class="peq">' . cmd_esc((string) ($ev['folio'] ?? '')) . '</span></div></div>';
    }
}
if (!$hay) echo '<p class="peq">Sin entregas ni eventos con fecha en este mes.</p>';
?>
    </div>
    <div class="caja">
      <h2>Sin fecha clara · <?= count($sinFecha) ?></h2>
<?php
if (!$sinFecha) echo '<p class="peq">Todos los pedidos activos tienen fecha de entrega.</p>';
foreach ($sinFecha as $f) {
    $o = $f['o'];
    echo '<div class="renglon"><div><b>' . cmd_esc($o['nombre'] ?: 'Sin nombre') . '</b>'
       . '<span class="peq">' . cmd_esc($sinPrecio(((array) ($o['items'] ?? []))[0] ?? '')) . '</span>'
       . '<span class="peq">Fecha escrita: ' . cmd_esc(($o['fecha'] ?? '') !== '' ? '«' . $o['fecha'] . '»' : 'ninguna') . '</span></div>'
       . '<div class="der"><span class="et ' . cmd_esc($f['estado']) . '">' . cmd_esc($f['estado']) . '</span><span class="peq num">' . cmd_dinero($f['total']) . '</span></div></div>';
}
?>
      <p class="peq" style="margin-top:12px">La fecha se lee de lo que escribió el cliente. Si no se entiende, el pedido cae aquí: confírmala por WhatsApp.</p>
    </div>
  </section>
</div>

<!-- ============================ ENTREGAS ============================ -->
<?php
$ruta = array_filter($filas, function ($f) use ($mes) {
    return !$f['abandonado'] && $f['cod'] !== 'reembolsado' && ($f['estado'] !== 'entregada' || ($f['entrega'] !== null && strncmp($f['entrega'], $mes, 7) === 0));
});
uasort($ruta, function ($a, $b) {
    return strcmp(($a['entrega'] ?? '9999-99-99') . ($a['hora'] !== '' ? $a['hora'] : '99:99'), ($b['entrega'] ?? '9999-99-99') . ($b['hora'] !== '' ? $b['hora'] : '99:99'));
});
$diasRuta = []; $rutaSinFecha = 0;
foreach ($ruta as $f) { if ($f['entrega'] === null) $rutaSinFecha++; else $diasRuta[$f['entrega']][] = $f; }
ksort($diasRuta);
$diaDef = 'todas';
foreach (array_keys($diasRuta) as $dd) { if ($dd >= $hoy) { $diaDef = $dd; break; } }
// Avisos de horario por día: entregas sin hora y entregas con 30 min o menos entre una y otra.
$avisos = [];
foreach ($diasRuta as $dd => $lista) {
    $sinHora = 0; $prev = null;
    foreach ($lista as $f) {
        if ($f['estado'] === 'entregada') continue;
        if ($f['hora'] === '') { $sinHora++; continue; }
        $min = (int) substr($f['hora'], 0, 2) * 60 + (int) substr($f['hora'], 3, 2);
        if ($prev !== null && $min - $prev[0] <= 30) {
            $avisos[$dd][] = 'Muy juntas: ' . ($prev[1] ?: 'Sin nombre') . ' (' . $prev[2] . ') y ' . (($f['o']['nombre'] ?? '') ?: 'Sin nombre') . ' (' . $f['hora'] . ').';
        }
        $prev = [$min, (string) ($f['o']['nombre'] ?? ''), $f['hora']];
    }
    if ($sinHora) $avisos[$dd][] = $pl($sinHora, 'entrega sin hora pactada', 'entregas sin hora pactada') . '.';
}
?>
<div class="vista" data-vista="entregas">
  <div class="chips" id="fDia" role="group" aria-label="Día de entrega" data-defecto="<?= cmd_esc($diaDef) ?>">
    <button class="chip" type="button" data-dia="todas" aria-pressed="false">Todas · <?= count($ruta) ?></button>
<?php
foreach ($diasRuta as $dd => $lista) {
    echo '<button class="chip" type="button" data-dia="' . cmd_esc($dd) . '" aria-pressed="false">' . ($dd === $hoy ? 'Hoy · ' : '') . cmd_esc(cmd_f($dd, 'dia')) . ' · ' . count($lista) . '</button>';
}
if ($rutaSinFecha) echo '<button class="chip" type="button" data-dia="sinfecha" aria-pressed="false">Sin fecha · ' . $rutaSinFecha . '</button>';
?>
  </div>
  <section class="reparto">
    <div class="caja mapa" id="cajaMapa">
      <h2>Mapa de entregas</h2>
      <p class="peq pista-mapa" id="pistaMapa">Elige «Marcar en el mapa» en una entrega y toca el punto exacto. Los pines se pueden arrastrar.</p>
      <form class="barra" id="buscaMapa" style="margin-bottom:10px">
        <input type="search" id="qMapa" placeholder="Buscar colonia o calle" aria-label="Buscar colonia o calle en el mapa">
        <button class="chip">Buscar</button>
      </form>
      <div id="mapa"></div>
      <p class="peq" style="margin-top:8px">El mapa y la búsqueda vienen de OpenStreetMap: al buscar se le envía solo el texto que escribas.</p>
    </div>
    <div class="caja">
      <h2 id="tituloRuta">Horarios</h2>
<?php
foreach ($avisos as $dd => $lista) foreach ($lista as $a) echo '<p class="peq warn aviso-dia" data-dia="' . cmd_esc($dd) . '" style="margin-bottom:8px">' . cmd_esc(cmd_f($dd, 'dia') . ' · ' . $a) . '</p>';
if (!$ruta) echo '<p class="peq">No hay entregas pendientes. Los pedidos confirmados aparecen aquí para ponerles hora y punto.</p>';
foreach ($ruta as $f) {
    $o = $f['o']; $k = $f['key'];
    $wa = cmd_wa_link($o, $f['pago']);
    $punto = $f['lat'] !== null;
    echo '<form method="post" class="ruta" data-key="' . cmd_esc($k) . '" data-dia="' . cmd_esc((string) ($f['entrega'] ?? '')) . '" data-estado="' . cmd_esc($f['estado']) . '"'
       . ' data-nombre="' . cmd_esc($o['nombre'] ?: 'Sin nombre') . '" data-zona="' . cmd_esc(trim(($f['direccion'] !== '' ? $f['direccion'] : (string) ($o['zona'] ?? '')))) . '"'
       . ' data-lat="' . ($punto ? $f['lat'] : '') . '" data-lng="' . ($punto ? $f['lng'] : '') . '">' . $oculto
       . '<input type="hidden" name="key" value="' . cmd_esc($k) . '"><input type="hidden" name="estado" value="entregada">'
       . '<input type="hidden" name="lat" value="' . ($punto ? $f['lat'] : '') . '"><input type="hidden" name="lng" value="' . ($punto ? $f['lng'] : '') . '">'
       . '<div class="renglon"><div><b><span class="pin-n">·</span>' . cmd_esc($o['nombre'] ?: 'Sin nombre') . '</b>'
       . '<span class="peq">' . cmd_esc($sinPrecio(((array) ($o['items'] ?? []))[0] ?? '')) . (!empty($o['zona']) ? ' · ' . cmd_esc($o['zona']) : '') . '</span>'
       . '<span class="peq">' . ($f['entrega'] !== null ? cmd_esc(cmd_f($f['entrega'], 'larga')) : 'Fecha escrita: ' . cmd_esc(($o['fecha'] ?? '') !== '' ? '«' . $o['fecha'] . '»' : 'ninguna')) . '</span></div>'
       . '<div class="der"><span class="et ' . cmd_esc($f['estado']) . '">' . cmd_esc($f['estado']) . '</span><span class="peq num">' . cmd_dinero($f['total']) . '</span></div></div>'
       . '<div class="barra">'
       . '<label class="c"><span>Hora</span><input type="time" name="hora" value="' . cmd_esc($f['hora']) . '"></label>'
       . '<label class="c"><span>Hasta</span><input type="time" name="hasta" value="' . cmd_esc($f['hasta']) . '"></label>'
       . '<label class="c crece"><span>Dirección o referencia</span><input name="direccion" maxlength="160" value="' . cmd_esc($f['direccion']) . '"></label>'
       . '</div>';
    if ($f['estado'] === 'entregada' && $f['real'] !== '') {
        echo '<p class="peq" style="margin-bottom:8px">Entregada el ' . cmd_esc(cmd_f(substr($f['real'], 0, 10), 'dia')) . ' a las <b class="num">' . cmd_esc(substr($f['real'], 11)) . '</b> '
           . ($f['tarde'] === null ? '' : ($f['tarde'] === 0 ? '<span class="et p-pagado">A tiempo</span>' : '<span class="et nueva">' . (int) $f['tarde'] . ' min tarde</span>')) . '</p>';
    }
    echo '<div class="acc">'
       . '<button class="chip" name="accion" value="entrega">Guardar</button>'
       . '<button class="chip" type="button" data-marcar>' . ($punto ? 'Mover punto' : 'Marcar en el mapa') . '</button>'
       . '<a class="chip" data-llegar target="_blank" rel="noopener"' . ($punto ? ' href="https://www.google.com/maps/dir/?api=1&amp;destination=' . $f['lat'] . ',' . $f['lng'] . '"' : ' hidden') . '>Cómo llegar</a>'
       . ($wa ? '<a class="chip wa" target="_blank" rel="noopener" href="' . cmd_esc($wa) . '">WhatsApp</a>' : '')
       . ($f['estado'] !== 'entregada' ? '<button class="boton" name="accion" value="estado">Entregada</button>' : '')
       . '<span class="guardado" role="status"></span></div></form>';
}
?>
    </div>
  </section>
</div>

<!-- ============================ INGRESOS ============================ -->
<div class="vista" data-vista="ingresos">
<?php if (!$registroAbierto): ?>
  <section class="caja"><h2>Registro de ingresos</h2><p>El registro empieza con las ventas de diciembre de 2026. Lo anterior no se captura aquí.</p>
    <div class="acc" style="margin-top:12px"><a class="chip" href="./?mes=<?= cmd_esc(substr(CMD_INGRESOS_DESDE, 0, 7)) ?>">Ir a diciembre de 2026</a></div></section>
<?php else: ?>
  <section class="fila">
    <div class="caja">
      <h2>Cobrado en <?= cmd_esc(cmd_mes_txt($mes)) ?></h2>
      <div class="cifra num pos"><?= cmd_dinero($cobradoMes) ?></div>
      <div class="peq">Vendido <?= cmd_dinero($vendido) ?> · por cobrar <?= cmd_dinero($porCobrar) ?></div>
      <div class="barras">
<?php
$porForma = [];
foreach ($ingMes as $i) $porForma[(string) $i['forma']] = ($porForma[(string) $i['forma']] ?? 0) + (float) $i['monto'];
arsort($porForma);
foreach ($porForma as $fo => $mo) {
    echo '<div class="b"><span class="n">' . cmd_esc(CMD_FORMAS[$fo] ?? $fo) . '</span><span class="p"><i style="width:' . ($cobradoMes > 0 ? round($mo / $cobradoMes * 100, 1) : 0) . '%"></i></span><span class="num">' . cmd_dinero($mo) . '</span></div>';
}
if (!$porForma) echo '<p class="peq">Aún no hay ingresos registrados este mes.</p>';
?>
      </div>
      <p class="peq" style="margin-top:12px">Mercado Pago entra solo y cuenta lo que pagó el cliente; su comisión se descuenta aparte.</p>
    </div>
    <div class="caja">
      <h2>Por día</h2>
      <div class="tabla"><table>
        <thead><tr><th>Día</th><th class="m">Cobros</th><th class="m">Ingreso</th></tr></thead>
        <tbody>
<?php
$porDia = [];
foreach ($ingMes as $i) { $porDia[(string) $i['fecha']][0] = ($porDia[(string) $i['fecha']][0] ?? 0) + 1; $porDia[(string) $i['fecha']][1] = ($porDia[(string) $i['fecha']][1] ?? 0) + (float) $i['monto']; }
krsort($porDia);
foreach ($porDia as $fe => $v) echo '<tr><td>' . cmd_esc(cmd_f($fe, 'dia')) . '</td><td class="m num">' . (int) $v[0] . '</td><td class="m num pos">' . cmd_dinero($v[1]) . '</td></tr>';
if (!$porDia) echo '<tr><td colspan="3" class="vacio">Sin ingresos en el mes.</td></tr>';
else echo '<tr class="total"><td>Total</td><td class="m num">' . count($ingMes) . '</td><td class="m num">' . cmd_dinero($cobradoMes) . '</td></tr>';
?>
        </tbody>
      </table></div>
    </div>
    <div class="caja" id="porRegistrar">
      <h2>Ventas por registrar · <?= count($pendientes) ?></h2>
<?php
if (!$pendientes) echo '<p class="peq">Todas las ventas desde el 1 de diciembre tienen su cobro registrado.</p>';
foreach ($pendientes as $k) {
    $f = $filas[$k]; $o = $f['o'];
    echo '<form method="post" class="cobro" id="cobro-' . cmd_esc($k) . '"><input type="hidden" name="accion" value="ingreso">' . $oculto
       . '<input type="hidden" name="pedido" value="' . cmd_esc($k) . '">'
       . '<div class="renglon"><div><b>' . cmd_esc($o['nombre'] ?: 'Sin nombre') . '</b>'
       . '<span class="peq">' . cmd_esc($sinPrecio(((array) ($o['items'] ?? []))[0] ?? '')) . ' · vendido el ' . cmd_esc(cmd_f($f['dia'])) . '</span></div>'
       . '<div class="der num"><b>' . cmd_dinero($f['total']) . '</b><span class="peq">' . ($f['cobrado'] > 0 ? 'cobrado ' . cmd_dinero($f['cobrado']) . ' · ' : '') . 'falta ' . cmd_dinero($f['falta']) . '</span></div></div>'
       . '<div class="barra"><input name="monto" type="number" step="0.01" min="1" required value="' . cmd_esc(rtrim(rtrim(number_format($f['falta'], 2, '.', ''), '0'), '.')) . '" aria-label="Monto cobrado">'
       . '<select name="forma" aria-label="Forma de pago">' . $formas . '</select>'
       . '<input name="fecha" type="date" required value="' . cmd_esc($hoy) . '" min="' . CMD_INGRESOS_DESDE . '" max="' . cmd_esc($hoy) . '" aria-label="Fecha del cobro">'
       . '<button class="boton">Registrar cobro</button></div></form>';
}
?>
    </div>
  </section>

  <section class="caja">
    <h2>Movimientos · <?= count($ingMes) ?></h2>
    <details class="panel" style="margin-bottom:14px">
      <summary>Registrar un ingreso que no viene de un pedido</summary>
      <form method="post" class="forma">
        <input type="hidden" name="accion" value="ingreso"><?= $oculto ?>
        <label class="c"><span>Concepto</span><input name="concepto" required placeholder="Ej. Anticipo de evento"></label>
        <label class="c"><span>Cliente</span><input name="cliente"></label>
        <label class="c"><span>Monto $</span><input name="monto" type="number" step="0.01" min="1" required inputmode="decimal"></label>
        <label class="c"><span>Forma de pago</span><select name="forma"><?= $formas ?></select></label>
        <label class="c"><span>Fecha del cobro</span><input name="fecha" type="date" required value="<?= cmd_esc($hoy) ?>" min="<?= CMD_INGRESOS_DESDE ?>" max="<?= cmd_esc($hoy) ?>"></label>
        <label class="c"><span>Nota</span><input name="nota"></label>
        <div><button class="boton">Registrar ingreso</button></div>
      </form>
    </details>
    <div class="tabla"><table class="apila">
      <thead><tr><th>Fecha</th><th>Concepto</th><th>Cliente</th><th>Forma de pago</th><th>Origen</th><th class="m">Monto</th><th></th></tr></thead>
      <tbody>
<?php
foreach ($ingMes as $i) {
    $auto = !empty($i['auto']);
    echo '<tr><td><span class="fuerte">' . cmd_esc(cmd_f((string) $i['fecha'], 'dia')) . '</span></td>'
       . '<td>' . cmd_esc(($i['concepto'] ?? '') !== '' ? $i['concepto'] : 'Cobro')
       . (!empty($i['nota']) ? '<span class="peq">' . cmd_esc($i['nota']) . '</span>' : '')
       . (!empty($i['folio']) ? '<span class="tipo">' . cmd_esc($i['folio']) . '</span>' : '') . '</td>'
       . '<td data-t="Cliente">' . cmd_esc(($i['cliente'] ?? '') !== '' ? $i['cliente'] : '—') . '</td>'
       . '<td data-t="Forma">' . cmd_esc(CMD_FORMAS[$i['forma']] ?? (string) $i['forma']) . '</td>'
       . '<td><span class="et' . ($auto ? ' p-pagado' : '') . '">' . ($auto ? 'Automático' : 'Capturado') . '</span>'
       . (!empty($i['pedido']) && !$auto ? '<span class="tipo">de un pedido</span>' : '') . '</td>'
       . '<td class="m num"><span class="monto pos">' . cmd_dinero((float) $i['monto']) . '</span></td><td>';
    if (!$auto) {
        echo '<div class="acc"><form method="post" onsubmit="return confirm(\'¿Quitar este ingreso del registro?\')"><input type="hidden" name="accion" value="ingreso_borrar">' . $oculto
           . '<input type="hidden" name="id" value="' . cmd_esc((string) ($i['id'] ?? '')) . '"><button class="chip">Quitar</button></form></div>';
    }
    echo '</td></tr>';
}
if (!$ingMes) echo '<tr><td colspan="7" class="vacio">Sin ingresos registrados en ' . cmd_esc(cmd_mes_txt($mes)) . '.</td></tr>';
else echo '<tr class="total"><td colspan="5">Total del mes</td><td class="m num">' . cmd_dinero($cobradoMes) . '</td><td></td></tr>';
?>
      </tbody>
    </table></div>
  </section>
<?php endif; ?>
</div>

<!-- ============================ EVENTOS ============================ -->
<div class="vista" data-vista="eventos">
  <div class="titulo-sec"><h2>Solicitudes de eventos</h2><span class="k"><?= count($eventos) ?> en total · <?= count($evMes) ?> este mes</span></div>
<?php
if (!count($eventos)) echo '<div class="caja vacio">Aún no hay solicitudes de eventos.</div>';
foreach ($eventos as $ev) {
    try { $fe = (new DateTime((string) ($ev['at'] ?? '')))->setTimezone($MX); $fe = cmd_f($fe->format('Y-m-d')) . ' ' . $fe->format('Y') . ' · ' . $fe->format('H:i'); } catch (Throwable $t) { $fe = ''; }
    echo '<section class="caja"><div class="renglon"><div><b>' . cmd_esc($ev['nombre'] ?? 'Sin nombre') . '</b>'
       . (!empty($ev['folio']) ? '<span class="tipo">' . cmd_esc($ev['folio']) . '</span>' : '') . '</div>'
       . '<div class="der"><span class="k">Recibida ' . cmd_esc($fe) . '</span></div></div><div class="met">';
    foreach (['reemplaza' => 'Corrige la solicitud', 'evento' => 'Tipo', 'empresa' => 'Empresa', 'personas' => 'Personas', 'fecha' => 'Fecha del evento',
              'fecha_flexible' => 'Fecha flexible', 'zona' => 'Zona', 'momento' => 'Momento', 'presentacion' => 'Presentación',
              'formato' => 'Busca', 'presupuesto_tipo' => 'Tipo de presupuesto', 'presupuesto' => 'Presupuesto',
              'presupuesto_cubre' => 'El presupuesto cubre', 'telefono' => 'Teléfono', 'correo' => 'Correo',
              'servicios' => 'Le interesa', 'vinos' => 'Vinos', 'restricciones' => 'Restricciones alimentarias',
              'detalles' => 'Detalles'] as $k => $lbl) {
        $v = $ev[$k] ?? '';
        if (is_array($v)) $v = implode(', ', $v);
        if ((string) $v !== '') echo '<div><span>' . cmd_esc($lbl) . '</span><span>' . cmd_esc((string) $v) . '</span></div>';
    }
    echo '</div></section>';
}
?>
</div>

<details class="caja panel">
  <summary>Cambiar contraseña</summary>
  <form method="post" class="forma" style="max-width:720px">
    <input type="hidden" name="accion" value="setpass"><?= $oculto ?>
    <label class="c"><span>Contraseña actual</span><input type="password" name="actual" required autocomplete="current-password"></label>
    <label class="c"><span>Nueva (mínimo 8)</span><input type="password" name="nueva" required minlength="8" autocomplete="new-password"></label>
    <div><button class="boton">Actualizar (aplica a todas las cuentas)</button></div>
  </form>
</details>
<p class="peq" style="text-align:center">Comanda de <?= cmd_esc($c['brand']) ?> · <?= cmd_esc($yo) ?> · los pedidos se guardan solo en este servidor.</p>
</main>
<script>
(function () {
  var $ = function (id) { return document.getElementById(id); };
  var raiz = document.documentElement;
  // Tema claro u oscuro, recordado en este dispositivo.
  var bt = $('tema');
  function rotulo() { bt.textContent = raiz.dataset.tema === 'claro' ? 'Oscuro' : 'Claro'; }
  bt.addEventListener('click', function () {
    raiz.dataset.tema = raiz.dataset.tema === 'claro' ? 'oscuro' : 'claro';
    try { localStorage.setItem('pt-tema', raiz.dataset.tema); } catch (e) {}
    rotulo();
  });
  rotulo();

  // Lo que se estaba viendo sobrevive a marcar un estado o registrar un cobro.
  var S = { vista: 'pedidos', estado: 'activos', pago: '', texto: '' };
  try { var g = JSON.parse(sessionStorage.getItem('pt-comanda') || '{}'); for (var k in S) if (typeof g[k] === 'string') S[k] = g[k]; } catch (e) {}
  function guarda() { try { sessionStorage.setItem('pt-comanda', JSON.stringify(S)); } catch (e) {} }

  var vistas = [].slice.call(document.querySelectorAll('.vista'));
  var tabs = [].slice.call(document.querySelectorAll('.tab'));
  function vista(v) {
    if (!vistas.some(function (el) { return el.dataset.vista === v; })) v = 'pedidos';
    S.vista = v;
    vistas.forEach(function (el) { el.hidden = el.dataset.vista !== v; });
    tabs.forEach(function (t) { t.setAttribute('aria-selected', String(t.dataset.vista === v)); });
    guarda(); kpis();
    if (v === 'entregas' && typeof abreMapa === 'function') abreMapa();
  }
  tabs.forEach(function (t) { t.addEventListener('click', function () { vista(t.dataset.vista); }); });

  var filas = [].slice.call(document.querySelectorAll('#filas tr[data-estado]'));
  var chips = [].slice.call(document.querySelectorAll('#fEstado .chip'));
  function pintar() {
    var t = S.texto.trim().toLowerCase(), n = 0;
    filas.forEach(function (tr) {
      var e = tr.dataset.estado;
      var ok = (!S.estado || (S.estado === 'activos' ? e !== 'entregada' : e === S.estado)) &&
        (!S.pago || (S.pago === 'falta' ? tr.dataset.falta === '1' : tr.dataset.pago === S.pago)) &&
        (!t || tr.dataset.txt.indexOf(t) !== -1);
      tr.hidden = !ok; if (ok) n++;
    });
    $('sinFilas').hidden = n > 0;
    $('tituloPedidos').textContent = 'Pedidos · ' + n;
    chips.forEach(function (c) { c.setAttribute('aria-pressed', String(c.dataset.estado === S.estado)); });
    $('fPago').value = S.pago; if ($('fTexto').value !== S.texto) $('fTexto').value = S.texto;
    guarda(); kpis();
  }
  function kpis() {
    [].forEach.call(document.querySelectorAll('#kpis [data-ver]'), function (b) {
      var v = b.dataset.ver;
      b.classList.toggle('activo', (S.vista === 'pedidos' && (v === S.estado || (v === 'porcobrar' && S.pago === 'falta'))) || (S.vista === v));
    });
  }
  chips.forEach(function (c) { c.addEventListener('click', function () { S.estado = c.dataset.estado; pintar(); }); });
  $('fPago').addEventListener('change', function () { S.pago = this.value; if (S.pago) S.estado = ''; pintar(); });
  $('fTexto').addEventListener('input', function () { S.texto = this.value; pintar(); });
  $('kpis').addEventListener('click', function (ev) {
    var b = ev.target.closest('[data-ver]'); if (!b) return;
    var v = b.dataset.ver;
    if (v === 'ingresos' || v === 'eventos' || v === 'entregas') { vista(v); return; }
    if (v === 'porcobrar') { vista('ingresos'); var p = $('porRegistrar'); if (p) p.scrollIntoView({ block: 'start' }); return; }
    S.pago = ''; S.texto = ''; S.estado = (S.estado === v && S.vista === 'pedidos') ? 'activos' : v;
    vista('pedidos'); pintar();
    $('secPedidos').scrollIntoView({ block: 'start' });
  });
  // "Registrar cobro" en un pedido abre Ingresos justo en su renglón.
  document.addEventListener('click', function (ev) {
    var a = ev.target.closest('[data-cobrar]'); if (!a) return;
    ev.preventDefault(); vista('ingresos');
    var f = $('cobro-' + a.dataset.cobrar);
    if (f) { f.scrollIntoView({ block: 'center' }); var i = f.querySelector('[name=monto]'); if (i) i.focus({ preventScroll: true }); }
  });
  // ---------- Entregas: horarios y mapa ----------
  var rutas = [].slice.call(document.querySelectorAll('.ruta'));
  var diaChips = [].slice.call(document.querySelectorAll('#fDia .chip'));
  var mapa = null, capa = null, marcando = null, dia = $('fDia').dataset.defecto;
  var PISTA = $('pistaMapa').textContent;
  function nota(r, t, mal) { var g = r.querySelector('.guardado'); g.textContent = t; g.classList.toggle('mal', !!mal); }
  function guardar(r, extra) {
    var fd = new FormData(r); fd.set('accion', 'entrega'); fd.set('ajax', '1');
    for (var k in (extra || {})) fd.set(k, extra[k]);
    nota(r, 'Guardando…');
    return fetch('./', { method: 'POST', body: fd, credentials: 'same-origin' })
      .then(function (x) { return x.json(); })
      .then(function (j) { nota(r, j.ok ? 'Guardado' : 'No se guardó: revisa la hora', !j.ok); return j.ok; })
      .catch(function () { nota(r, 'No se guardó: recarga la página', true); return false; });
  }
  function pintarRuta(ajustar) {
    var n = 0;
    rutas.forEach(function (r) {
      var d = r.dataset.dia;
      r.hidden = !(dia === 'todas' || (dia === 'sinfecha' ? d === '' : d === dia));
      if (!r.hidden) r.querySelector('.pin-n').textContent = String(++n);
    });
    diaChips.forEach(function (c) { c.setAttribute('aria-pressed', String(c.dataset.dia === dia)); });
    [].forEach.call(document.querySelectorAll('.aviso-dia'), function (a) { a.hidden = !(dia === 'todas' || a.dataset.dia === dia); });
    $('tituloRuta').textContent = 'Horarios · ' + n + (n === 1 ? ' entrega' : ' entregas');
    pines(ajustar);
  }
  function abreMapa() {
    if (!window.L) return;   // Leaflet llega diferido: se reintenta al terminar de cargar
    if (!mapa) {
      mapa = L.map('mapa').setView([19.39, -99.17], 11);   // Ciudad de México
      L.tileLayer('https://tile.openstreetmap.org/{z}/{x}/{y}.png', { maxZoom: 19, attribution: '&copy; OpenStreetMap' }).addTo(mapa);
      capa = L.layerGroup().addTo(mapa);
      mapa.on('click', function (e) { if (marcando) punto(marcando, e.latlng.lat, e.latlng.lng); });
      pines(true);
    }
    mapa.invalidateSize();
  }
  function pines(ajustar) {
    if (!mapa) return;
    capa.clearLayers();
    var todos = [];
    rutas.forEach(function (r) {
      if (r.hidden || r.dataset.lat === '') return;
      var ll = [parseFloat(r.dataset.lat), parseFloat(r.dataset.lng)];
      var m = L.marker(ll, { draggable: true, icon: L.divIcon({ className: '', iconSize: [26, 26], iconAnchor: [13, 31],
        html: '<div class="pin ' + r.dataset.estado + (marcando === r ? ' sel' : '') + '"><b>' + r.querySelector('.pin-n').textContent + '</b></div>' }) });
      var t = document.createElement('span');
      t.textContent = r.dataset.nombre + (r.querySelector('[name=hora]').value ? ' · ' + r.querySelector('[name=hora]').value : '');
      m.bindTooltip(t, { direction: 'top', offset: [0, -32] });
      m.on('dragend', function () { var p = m.getLatLng(); punto(r, p.lat, p.lng); });
      m.on('click', function () { elegir(r); r.scrollIntoView({ block: 'nearest' }); });
      m.addTo(capa); todos.push(ll);
    });
    if (ajustar && todos.length) mapa.fitBounds(todos, { padding: [40, 40], maxZoom: 15 });
  }
  function elegir(r) { rutas.forEach(function (x) { x.classList.toggle('sel', x === r); }); }
  function marcar(r) {
    marcando = r; elegir(r);
    $('cajaMapa').classList.toggle('marcando', !!r);
    $('pistaMapa').classList.toggle('on', !!r);
    $('pistaMapa').textContent = r ? 'Toca el mapa en el punto donde se entrega a ' + r.dataset.nombre + '.' : PISTA;
    if (r) {
      if (r.dataset.zona) $('qMapa').value = r.dataset.zona;
      if (r.dataset.lat !== '' && mapa) mapa.setView([parseFloat(r.dataset.lat), parseFloat(r.dataset.lng)], Math.max(mapa.getZoom(), 14));
      if (window.matchMedia('(max-width: 980px)').matches) $('cajaMapa').scrollIntoView({ block: 'start' });
    }
    pines(false);
  }
  function punto(r, lat, lng) {
    lat = lat.toFixed(6); lng = lng.toFixed(6);
    r.querySelector('[name=lat]').value = lat; r.querySelector('[name=lng]').value = lng;
    r.dataset.lat = lat; r.dataset.lng = lng;
    var a = r.querySelector('[data-llegar]'); a.href = 'https://www.google.com/maps/dir/?api=1&destination=' + lat + ',' + lng; a.hidden = false;
    r.querySelector('[data-marcar]').textContent = 'Mover punto';
    marcar(null); guardar(r);
  }
  rutas.forEach(function (r) {
    r.addEventListener('change', function (ev) { if (/^(hora|hasta|direccion)$/.test(ev.target.name)) guardar(r).then(function () { pines(false); }); });
    r.addEventListener('submit', function (ev) {
      if (ev.submitter && ev.submitter.value === 'estado') return;   // "Entregada" sí recarga: sella la hora real
      ev.preventDefault(); guardar(r);
    });
    r.querySelector('[data-marcar]').addEventListener('click', function () { marcar(marcando === r ? null : r); });
  });
  diaChips.forEach(function (c) { c.addEventListener('click', function () { dia = c.dataset.dia; marcar(null); pintarRuta(true); }); });
  $('buscaMapa').addEventListener('submit', function (ev) {
    ev.preventDefault();
    var q = $('qMapa').value.trim(); if (!q || !mapa) return;
    fetch('https://nominatim.openstreetmap.org/search?format=json&limit=1&countrycodes=mx&viewbox=-99.45,19.65,-98.85,19.0&q=' + encodeURIComponent(q))
      .then(function (x) { return x.json(); })
      .then(function (j) {
        if (j && j[0]) mapa.setView([parseFloat(j[0].lat), parseFloat(j[0].lon)], 15);
        else if (!marcando) { $('pistaMapa').textContent = 'No encontré ese lugar. Prueba con la colonia y la alcaldía.'; }
      }).catch(function () {});
  });
  window.addEventListener('load', function () {
    if (!window.L) { $('mapa').textContent = 'No se pudo cargar el mapa. Los horarios se guardan igual.'; $('mapa').className = 'vacio'; return; }
    if (S.vista === 'entregas') abreMapa();
  });
  pintarRuta(false);

  $('fMes').addEventListener('change', function () { if (this.value) location.href = './?mes=' + encodeURIComponent(this.value); });
  vista(S.vista); pintar();
})();
</script>
</body></html>
