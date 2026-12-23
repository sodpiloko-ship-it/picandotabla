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
    $q = [];
    if ($mes !== date('Y-m')) $q['mes'] = $mes;
    $ficha = (string) ($_POST['vuelve'] ?? '');   // la acción salió de la ficha de un pedido: se regresa a ella
    if (preg_match('/\A[a-f0-9]{16}\z/', $ficha) === 1) $q['pedido'] = $ficha;
    header('Location: ./' . ($q ? '?' . http_build_query($q) : ''));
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
        } elseif (cmd_is_allowed($email) && cmd_pass_check($pass, $email)) {
            cmd_login($email);
            header('Location: ./'); exit;
        } else {
            cmd_fail();
            $msg = 'Correo o contraseña incorrectos.';
        }
    } elseif ($accion === 'olvide') {
        // Vínculo para restaurar la contraseña. La respuesta es la misma exista o no el correo.
        if (cmd_throttled()) {
            $msg = 'Demasiados intentos. Espera unos minutos e inténtalo de nuevo.';
        } else {
            cmd_fail();   // cuenta para el freno: nadie puede pedir vínculos sin límite
            cmd_reset_pedir((string) ($_POST['email'] ?? ''));
            $msg = 'Si ese correo tiene acceso a la comanda, le mandamos un vínculo para poner su contraseña nueva. Sirve 24 horas.';
        }
    } elseif ($accion === 'clave_nueva') {
        if (cmd_throttled()) {
            $msg = 'Demasiados intentos. Espera unos minutos e inténtalo de nuevo.';
        } elseif (cmd_reset_usar((string) ($_POST['token'] ?? ''), (string) ($_POST['nueva'] ?? ''))) {
            cmd_logout();
            cmd_session();
            $_SESSION['cmd_aviso'] = 'Contraseña nueva guardada. Ya puedes entrar con ella.';
            header('Location: ./'); exit;
        } else {
            cmd_fail();
            $msg = 'No se pudo: el vínculo ya venció o la contraseña tiene menos de 8 caracteres. Pide un vínculo nuevo.';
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
        $in = ['fecha' => $_POST['fecha'] ?? '', 'monto' => $_POST['monto'] ?? '', 'forma' => $_POST['forma'] ?? '', 'quien' => $_POST['quien'] ?? '',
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
        $in = array_intersect_key($_POST, array_flip(['hora', 'hasta', 'direccion', 'destinatario', 'tarjeta', 'indicaciones', 'lat', 'lng', 'quitar_punto']));
        $ok = cmd_entrega_set((string) ($_POST['key'] ?? ''), $in, $yo);
        if (!empty($_POST['ajax'])) {
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['ok' => $ok]);
            exit;
        }
        cmd_volver($mes, $ok ? 'Entrega guardada.' : 'No se guardó: revisa la hora (formato 24 h, por ejemplo 14:30).');
    } elseif ($accion === 'gasto' && $yo && cmd_csrf_ok($_POST['csrf'] ?? null)) {
        $error = cmd_gasto_add(array_intersect_key($_POST, array_flip(['fecha', 'monto', 'categoria', 'forma', 'quien', 'concepto', 'nota'])), $yo);
        cmd_volver($mes, $error === '' ? 'Gasto registrado.' : 'No se registró el gasto: ' . $error);
    } elseif ($accion === 'gasto_borrar' && $yo && cmd_csrf_ok($_POST['csrf'] ?? null)) {
        cmd_gasto_del((string) ($_POST['id'] ?? ''), $yo);
        cmd_volver($mes, 'Gasto en la papelera. Se puede restaurar desde ahí.');
    } elseif ($accion === 'corte' && $yo && cmd_csrf_ok($_POST['csrf'] ?? null)) {
        // Corte de caja: cuánto dinero del negocio tiene una persona a una fecha.
        $error = cmd_corte_set((string) ($_POST['quien'] ?? ''), $_POST['monto'] ?? '', (string) ($_POST['fecha'] ?? ''), $yo);
        cmd_volver($mes, $error === '' ? 'Corte de caja guardado.' : 'No se guardó el corte: ' . $error);
    } elseif ($accion === 'lead' && $yo && cmd_csrf_ok($_POST['csrf'] ?? null)) {
        $ok = cmd_lead_set((string) ($_POST['key'] ?? ''), array_intersect_key($_POST, array_flip(['estado', 'monto', 'nota'])), $yo);
        cmd_volver($mes, $ok ? 'Cotización guardada.' : 'No se guardó la cotización: revisa el monto.');
    } elseif ($accion === 'ingreso_borrar' && $yo && cmd_csrf_ok($_POST['csrf'] ?? null)) {
        cmd_ingreso_del((string) ($_POST['id'] ?? ''), $yo);
        cmd_volver($mes, 'Ingreso en la papelera. Se puede restaurar desde ahí.');
    } elseif ($accion === 'verificar' && $yo && cmd_csrf_ok($_POST['csrf'] ?? null)) {
        // Revisión a mano contra Mercado Pago de todo lo que el sitio tiene sin pagar (último mes y medio).
        $hallados = cmd_reconciliar(array_reverse(cmd_jsonl(CMD_ORDERS)), true, 20, 45);
        cmd_volver($mes, $hallados ? 'Mercado Pago confirmó el pago de ' . implode(', ', $hallados) . '. Ya aparece como pagado.'
                                   : 'Revisado con Mercado Pago: no hay pagos que el sitio no tuviera.');
    } elseif ($accion === 'vinculo' && $yo && cmd_csrf_ok($_POST['csrf'] ?? null)) {
        // Con sesión: crea el vínculo de contraseña de otra persona de la lista para mandárselo a mano.
        $para = strtolower(trim((string) ($_POST['para'] ?? '')));
        $link = cmd_reset_crear($para);
        cmd_session();
        if ($link !== null) {
            $_SESSION['cmd_vinculo'] = ['para' => $para, 'link' => $link];
            @file_put_contents(CMD_DATA . '/accesos.log', date('c') . ' vinculo_creado ' . $para . ' por ' . $yo . "\n", FILE_APPEND | LOCK_EX);
            cmd_volver($mes);
        }
        cmd_volver($mes, 'No se pudo crear el vínculo: ese correo no está en la lista de acceso.');
    } elseif ($accion === 'eliminar' && $yo && cmd_csrf_ok($_POST['csrf'] ?? null)) {
        // Pedido o cotización a la papelera: nada se borra del servidor, solo deja de verse y de contar.
        $tipo = (string) ($_POST['tipo'] ?? '');
        $ok = cmd_papelera_set($tipo, (string) ($_POST['key'] ?? ''), true, $yo);
        cmd_volver($mes, $ok ? ($tipo === 'evento' ? 'Cotización' : 'Pedido') . ' en la papelera. Se puede restaurar desde ahí.' : 'No se pudo eliminar.');
    } elseif ($accion === 'restaurar' && $yo && cmd_csrf_ok($_POST['csrf'] ?? null)) {
        $tipo = (string) ($_POST['tipo'] ?? '');
        $id = (string) ($_POST['id'] ?? '');
        if ($tipo === 'ingreso') cmd_ingreso_restaurar($id);
        elseif ($tipo === 'gasto') cmd_gasto_restaurar($id);
        else cmd_papelera_set($tipo, $id, false, $yo);
        cmd_volver($mes, 'Restaurado.');
    } elseif ($accion === 'salir' && $yo) {
        cmd_logout();
        header('Location: ./'); exit;
    }
}

function cmd_head(string $title, bool $mapa = false): void {
    // Formato del tablero DINEROS (Archivo + IBM Plex Mono, cajas de línea fina, etiquetas mono), con el vino de la marca.
    echo '<!doctype html><html lang="es"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
       . '<meta name="robots" content="noindex,nofollow"><meta name="referrer" content="no-referrer"><title>' . cmd_esc($title) . '</title>'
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
.peq.pos { color: var(--verde); } .peq.warn { color: var(--ambar); }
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
.kpis { display: grid; grid-template-columns: repeat(auto-fit, minmax(138px, 1fr)); gap: 0; background: var(--s1); border: 1px solid var(--line); border-radius: 3px; overflow: hidden; }
.kpi { background: var(--s1); border: 0; box-shadow: 1px 0 0 var(--line), 0 1px 0 var(--line); padding: 14px 16px 15px; text-align: left; width: 100%; }
button.kpi { cursor: pointer; }
button.kpi:hover { background: var(--s2); }
.kpi.activo { background: var(--s2); box-shadow: inset 0 2px 0 var(--vino), 1px 0 0 var(--line), 0 1px 0 var(--line); }
.kpi .v { font-size: 25px; font-weight: 600; letter-spacing: -.03em; margin-top: 6px; line-height: 1.15; }
.kpi .d { font-size: 12px; color: var(--mut); margin-top: 3px; }
.kpi.pos .v { color: var(--verde); } .kpi.neg .v { color: var(--vino-txt); } .kpi.warn .v { color: var(--ambar); }
.fila { display: grid; grid-template-columns: repeat(auto-fit, minmax(min(300px, 100%), 1fr)); gap: 20px; }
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
tr[data-ficha] { cursor: pointer; }
.enlace { color: var(--ink); text-decoration: underline; text-decoration-color: var(--vino); text-underline-offset: 4px; }
.enlace:hover { color: var(--vino-txt); }
.total-caja { border-top: 1px solid var(--line2); margin-top: 4px; padding-top: 12px; }
tr.total td { font-weight: 600; border-bottom: 0; color: var(--ink); border-top: 1px solid var(--line2); }
.monto { font-size: 15px; font-weight: 600; color: var(--ink); letter-spacing: -.02em; }
.monto.pos { color: var(--verde); }
.monto.neg { color: var(--vino-txt); }
.chip.borra { color: var(--vino-txt); border-color: color-mix(in srgb, var(--vino-txt) 45%, transparent); }
.chip.borra:hover { border-color: var(--vino-txt); color: var(--vino-txt); }
.b.rojo .p i { background: var(--vino-txt); }
.lead { padding: 14px 0; border-top: 1px solid var(--line); }
.lead:first-of-type { border-top: 0; padding-top: 0; }
.lead .barra { margin: 10px 0 8px; align-items: flex-end; }
.lead label.c.crece { flex: 1 1 200px; }
.lead .der .monto { display: block; }
.lead details.panel { margin-top: 8px; }
.nota.ind { border-left-color: var(--ambar); color: var(--body); }
.nota.ind .k { display: block; margin-bottom: 2px; }
details.ind-ed { margin-top: 8px; }
details.ind-ed .forma { margin-top: 10px; grid-template-columns: repeat(auto-fit, minmax(min(170px, 100%), 1fr)); }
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
.met { display: grid; grid-template-columns: repeat(auto-fit, minmax(min(240px, 100%), 1fr)); gap: 0 22px; font-size: 13px; margin-top: 10px; }
.met div { display: flex; justify-content: space-between; gap: 10px; border-bottom: 1px solid var(--line); padding: 5px 0; }
.met span:first-child { color: var(--mut); flex: none; }
.met span:last-child { text-align: right; color: var(--body); overflow-wrap: anywhere; }
/* Calendario */
.cal { display: grid; grid-template-columns: repeat(7, minmax(0, 1fr)); border: 1px solid var(--line); border-radius: 3px; overflow: hidden; background: var(--s1); }
.cal .dh { padding: 7px 8px; font-family: var(--mono); font-size: 10.5px; letter-spacing: .16em; text-transform: uppercase; color: var(--mut); box-shadow: 1px 0 0 var(--line), 0 1px 0 var(--line2); }
[data-ir] { cursor: pointer; }
.cal .d[data-ir]:hover, .renglon[data-ir]:hover { background: var(--s2); }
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
@media (min-width: 981px) { .caja.doble { grid-column: span 2; } }
@media (max-width: 980px) { .reparto { grid-template-columns: 1fr; } .caja.mapa { position: static; } #mapa { height: 52vh; } }
@media (max-width: 760px) {
  .cabecera { position: static; }
  .tabs { flex-wrap: nowrap; overflow-x: auto; max-width: 100%; gap: 18px; scrollbar-width: none; }
  .tab { white-space: nowrap; flex: none; }
  .kpis { grid-template-columns: repeat(2, 1fr); }
  .kpi { padding: 12px 12px 13px; min-width: 0; }
  .chip, .boton { white-space: normal; text-align: left; }
  .kpi .v { font-size: 20px; overflow-wrap: anywhere; }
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

// Vínculo de «restaurar contraseña»: pantalla propia, con o sin sesión abierta.
$tokenReset = (string) ($_GET['restaurar'] ?? ($_POST['token'] ?? ''));
if ($tokenReset !== '') {
    $de = cmd_reset_email($tokenReset);
    cmd_head('Contraseña nueva · ' . $c['brand']);
    echo '<div class="nav" style="justify-content:center;margin-top:8vh;border:0"><div class="marca-app">' . cmd_esc($c['brand']) . '</div></div>'
       . '<div class="caja entrar"><h2>Contraseña nueva</h2>';
    if ($msg) echo '<p class="caja aviso" style="margin-bottom:14px">' . cmd_esc($msg) . '</p>';
    if ($de === null) {
        echo '<p>Este vínculo ya venció o ya se usó.</p><div class="acc" style="margin-top:12px"><a class="chip" href="./">Pedir uno nuevo</a></div>';
    } else {
        echo '<p class="peq" style="margin-bottom:12px">Para ' . cmd_esc($de) . '. Será solo tuya: no cambia la de nadie más.</p>'
           . '<form method="post" action="./" style="display:flex;flex-direction:column;gap:12px"><input type="hidden" name="accion" value="clave_nueva">'
           . '<input type="hidden" name="token" value="' . cmd_esc($tokenReset) . '">'
           . '<input type="email" value="' . cmd_esc($de) . '" autocomplete="username" hidden>'
           . '<label class="c"><span>Contraseña nueva (mínimo 8)</span><input type="password" name="nueva" required minlength="8" autocomplete="new-password"></label>'
           . '<button class="boton" style="padding:11px">Guardar contraseña</button></form>';
    }
    echo '</div></main></body></html>';
    exit;
}

if (!$yo) {
    cmd_session();
    if ($msg === '' && !empty($_SESSION['cmd_aviso'])) { $msg = (string) $_SESSION['cmd_aviso']; unset($_SESSION['cmd_aviso']); }
    cmd_head('Comanda · ' . $c['brand']);
    echo '<div class="nav" style="justify-content:center;margin-top:8vh;border:0"><div class="marca-app">' . cmd_esc($c['brand']) . '</div></div>'
       . '<div class="caja entrar"><h2>Comanda de órdenes</h2>';
    if ($msg) echo '<p class="caja aviso" style="margin-bottom:14px">' . cmd_esc($msg) . '</p>';
    echo '<form method="post" style="display:flex;flex-direction:column;gap:12px"><input type="hidden" name="accion" value="login">'
       . '<label class="c"><span>Tu correo</span><input type="email" name="email" required placeholder="tucorreo@ejemplo.com" autocomplete="username"></label>'
       . '<label class="c"><span>Contraseña</span><input type="password" name="pass" required placeholder="Tu contraseña" autocomplete="current-password"></label>'
       . '<button class="boton" style="padding:11px">Entrar</button></form>'
       . '<details class="panel" style="margin-top:16px"><summary>¿Olvidaste tu contraseña?</summary>'
       . '<form method="post" style="display:flex;flex-direction:column;gap:12px;margin-top:12px"><input type="hidden" name="accion" value="olvide">'
       . '<label class="c"><span>Tu correo</span><input type="email" name="email" required placeholder="tucorreo@ejemplo.com" autocomplete="username"></label>'
       . '<button class="chip" style="padding:10px">Mandarme un vínculo</button>'
       . '<p class="peq">Te llega por Telegram o por correo y sirve 24 horas. Con él pones una contraseña solo tuya.</p></form></details>'
       . '</div></main></body></html>';
    exit;
}

// ---------- datos del tablero ----------
$MX = new DateTimeZone('America/Mexico_City');
$hoy = date('Y-m-d');
$estados = cmd_estados();
$orders  = array_reverse(cmd_jsonl(CMD_ORDERS));   // más reciente primero
$eventos = array_reverse(cmd_jsonl(CMD_EVENTOS));
// Antes de pintar: lo que el sitio tiene sin pagar se confirma con Mercado Pago (por si se perdió un aviso).
$confirmados = cmd_reconciliar($orders);
cmd_completar_netos($orders);   // neto de comisión de los pagos que aún no lo tienen guardado
$avisoPago = $confirmados ? 'Mercado Pago confirmó el pago de ' . implode(', ', $confirmados) . ': el sitio no había recibido el aviso y ya aparece como pagado.' : '';
// Papelera: lo eliminado se aparta aquí y no cuenta en ninguna vista.
$papelera = cmd_papelera();
$basura = ['pedido' => [], 'evento' => [], 'ingreso' => cmd_ingresos_manuales(true), 'gasto' => cmd_gastos(true)];
$eventos = array_values(array_filter($eventos, function ($ev) use ($papelera, &$basura) {
    if (!isset($papelera['evento:' . cmd_key($ev)])) return true;
    $basura['evento'][] = $ev;
    return false;
}));
$csrf = cmd_csrf();
cmd_session();
if ($msg === '' && !empty($_SESSION['cmd_aviso'])) { $msg = (string) $_SESSION['cmd_aviso']; unset($_SESSION['cmd_aviso']); }
if ($avisoPago !== '') $msg = trim($msg . ' ' . $avisoPago);

$ingresos = cmd_ingresos_manuales();
$gastosAuto = [];   // comisiones de Mercado Pago
$entregas = cmd_entregas();
// Pagos unidos a una orden principal: sus ingresos se cuentan por su cuenta, pero la fila es la de la principal.
$uniones = cmd_uniones(); $unionInv = cmd_uniones_inversa($uniones); $unidoA = [];   // clave del pago unido => clave de la principal
foreach ($orders as $o) { $pf = (string) ($o['folio'] ?? ''); if ($pf !== '' && isset($unionInv[$pf])) $unidoA[cmd_key($o)] = $unionInv[$pf]; }
$filas = [];
foreach ($orders as $o) {
    $key = cmd_key($o);
    $estado = cmd_estado_de($estados, $key);
    $pago = cmd_pago($o);
    $cod = $pago === null ? '' : (['pagado' => 'pagado', 'pendiente' => 'pendiente', 'reembolsado' => 'reembolsado'][$pago['estado'] ?? ''] ?? 'sinpagar');
    try { $at = (new DateTime((string) ($o['at'] ?? '')))->setTimezone($MX); } catch (Throwable $t) { $at = null; }
    $auto = cmd_ingreso_auto($o, $pago);
    if ($auto !== null) $ingresos[] = $auto;   // el dinero ya cobrado cuenta aunque el pedido se elimine
    $comi = cmd_gasto_auto($o, $pago);
    if ($comi !== null) $gastosAuto[] = $comi;
    if (isset($papelera['pedido:' . $key])) { $basura['pedido'][] = $o; continue; }
    if (isset($unidoA[$key])) continue;                    // pago unido a otra orden: no es una fila aparte
    $pago = cmd_pago_unido($o, $pago, $uniones);           // la principal muestra la suma de sus pagos
    $cod = $pago === null ? '' : (['pagado' => 'pagado', 'pendiente' => 'pendiente', 'reembolsado' => 'reembolsado'][$pago['estado'] ?? ''] ?? 'sinpagar');
    $filas[$key] = [
        'o' => $o, 'key' => $key, 'estado' => $estado, 'pago' => $pago, 'cod' => $cod,
        'dia' => $at ? $at->format('Y-m-d') : '', 'rhora' => $at ? $at->format('H:i') : '',
        'total' => (float) ($o['total'] ?? 0), 'entrega' => cmd_fecha_iso($o, $pago),
        // Venta = pedido confirmado, entregado o ya pagado en línea (un carrito sin pagar no es venta).
        'venta' => ($estado !== 'nueva' || $cod === 'pagado') && $cod !== 'reembolsado',
        'abandonado' => $cod === 'sinpagar' && $estado === 'nueva',
        'cobrado' => 0.0,
        // Comisión de Mercado Pago del pago en línea (null = pagado pero aún sin dato de comisión).
        'comision' => $cod === 'pagado' ? (is_numeric($pago['comision'] ?? null) ? (float) $pago['comision'] : null) : 0.0,
    ];
    // Horario pactado y punto del mapa; la hora real es cuando se marcó "entregada".
    $en = is_array($entregas[$key] ?? null) ? $entregas[$key] : [];
    $fi = &$filas[$key];
    $fi['declarado'] = !empty($en['pago_declarado']) && $cod !== 'reembolsado';
    $fi['hora'] = (string) ($en['hora'] ?? ''); $fi['hasta'] = (string) ($en['hasta'] ?? '');
    $fi['direccion'] = (string) ($en['direccion'] ?? '');
    $fi['destinatario'] = (string) ($en['destinatario'] ?? ''); $fi['tarjeta'] = (string) ($en['tarjeta'] ?? ''); $fi['indicaciones'] = (string) ($en['indicaciones'] ?? '');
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
    $p = $unidoA[$p] ?? $p;
    if ($p !== '' && isset($filas[$p])) $filas[$p]['cobrado'] += (float) ($i['monto'] ?? 0);
}

$cuenta = ['nueva' => 0, 'confirmada' => 0, 'entregada' => 0];
$entregadasMes = 0; $resumenVentas = cmd_ventas_mes($orders, $mes, $entregas, $uniones);
$vendido = $resumenVentas['vendido']; $ventasMes = $resumenVentas['ventas']; $porCobrar = 0.0; $pendientes = [];
foreach ($filas as $k => $f) {
    $clase = cmd_clase_pago($f['pago'], $entregas[$k] ?? [], $f['cobrado']);
    $f['lead'] = $clase === 'lead';
    $f['venta'] = $clase === 'orden';
    $f['abandonado'] = $f['lead'];
    $filas[$k] = $f;
    if ($f['lead']) {
        $filas[$k]['falta'] = $f['total'];
        continue;
    }
    $cuenta[$f['estado']] = ($cuenta[$f['estado']] ?? 0) + 1;
    $delMes = strncmp($f['dia'], $mes, 7) === 0;
    if ($delMes && $f['estado'] === 'entregada') $entregadasMes++;
    // Por cobrar: ventas desde que empezó el registro a las que les falta dinero por registrar.
    $falta = ($f['venta'] && $f['dia'] >= CMD_INGRESOS_DESDE) ? round($f['total'] - $f['cobrado'], 2) : 0.0;
    $filas[$k]['falta'] = max(0.0, $falta);
    if ($falta > 0 && !$f['declarado']) { $porCobrar += $falta; $pendientes[] = $k; }
}
$ingMes = array_values(array_filter($ingresos, function ($i) use ($mes) { return strncmp((string) ($i['fecha'] ?? ''), $mes, 7) === 0; }));
$cobradoMes = array_sum(array_map(function ($i) { return (float) ($i['monto'] ?? 0); }, $ingMes));
$evMes = array_values(array_filter($eventos, function ($ev) use ($mes) { return strncmp((string) ($ev['at'] ?? ''), $mes, 7) === 0; }));
$registroAbierto = $mes >= substr(CMD_INGRESOS_DESDE, 0, 7);

// Gastos, quién tiene el dinero y leads de eventos.
$gastos = array_merge(cmd_gastos(), $gastosAuto);
usort($gastos, function ($a, $b) { return strcmp((string) ($b['fecha'] ?? ''), (string) ($a['fecha'] ?? '')) ?: strcmp((string) ($b['at'] ?? ''), (string) ($a['at'] ?? '')); });
$gasMes = array_values(array_filter($gastos, function ($g) use ($mes) { return strncmp((string) ($g['fecha'] ?? ''), $mes, 7) === 0; }));
$gastadoMes = array_sum(array_map(function ($g) { return (float) ($g['monto'] ?? 0); }, $gasMes));
// IVA de las ventas: el que viene incluido en lo COBRADO en el mes (el IVA se causa al cobrar).
$ivaTasaTxt = rtrim(rtrim(number_format(cmd_iva_tasa() * 100, 2), '0'), '.') . ' %';
$ivaVentasMes = cmd_iva_incluido($cobradoMes);
$ivaPorPagar = $ivaVentasMes;                                       // sin restar IVA de gastos (David: para simplificar)
$resultadoMes = round($cobradoMes - $gastadoMes - $ivaPorPagar, 2);  // lo que le queda al negocio ya sin IVA
$saldos = cmd_saldos($ingresos, $gastos);
$soy = cmd_quien_soy($yo);
$leads = cmd_leads();
$leadFilas = []; $leadsAbiertos = 0; $cotizado = 0.0;
foreach ($eventos as $n0 => $ev) {
    $k = cmd_key($ev);
    $l = is_array($leads[$k] ?? null) ? $leads[$k] : [];
    $st = isset(CMD_LEAD_ESTADOS[$l['estado'] ?? '']) ? (string) $l['estado'] : 'nueva';
    $monto = isset($l['monto']) && is_numeric($l['monto']) ? (float) $l['monto'] : null;
    if ($st === 'nueva' || $st === 'cotizada') $leadsAbiertos++;
    if ($st === 'cotizada' && $monto !== null) $cotizado += $monto;
    $leadFilas[] = ['ev' => $ev, 'key' => $k, 'estado' => $st, 'monto' => $monto, 'nota' => (string) ($l['nota'] ?? ''), 'n' => $n0];
}
// Primero lo que sigue abierto (nuevas, cotizadas); dentro de cada grupo, lo más reciente arriba.
usort($leadFilas, function ($a, $b) {
    $r = ['nueva' => 0, 'cotizada' => 1, 'ganada' => 2, 'perdida' => 3];
    return ($r[$a['estado']] <=> $r[$b['estado']]) ?: ($a['n'] <=> $b['n']);
});

// Calendario del mes: entregas (por su fecha), eventos solicitados e ingresos por día.
$cal = [];
foreach ($filas as $f) {
    // El calendario solo lleva lo pagado (en línea o con algún cobro registrado): lo no pagado no es una entrega segura.
    if ($f['entrega'] === null || $f['abandonado'] || $f['cod'] === 'reembolsado' || !$f['venta']) continue;
    $cal[$f['entrega']]['entregas'][] = $f;
}
foreach ($cal as $iso => $dd) {
    if (!empty($dd['entregas'])) usort($cal[$iso]['entregas'], function ($a, $b) { return strcmp($a['hora'] !== '' ? $a['hora'] : '99', $b['hora'] !== '' ? $b['hora'] : '99'); });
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
// Ficha de una orden: ?pedido=<clave>. Si no existe (o está en la papelera) se muestra el tablero normal.
$detalle = $filas[(string) ($_GET['pedido'] ?? '')] ?? null;
if ($detalle) $oculto .= '<input type="hidden" name="vuelve" value="' . cmd_esc($detalle['key']) . '">';
$fichaUrl = function (string $key) use ($mes): string { return './?' . http_build_query(($mes !== date('Y-m') ? ['mes' => $mes] : []) + ['pedido' => $key]); };
$formas = '';
foreach (CMD_FORMAS as $v => $t) $formas .= '<option value="' . cmd_esc($v) . '">' . cmd_esc($t) . '</option>';
$quienOpts = function (string $sel): string {
    $h = $sel === '' ? '<option value="">Elige…</option>' : '';
    foreach (cmd_tenedores() as $q) $h .= '<option value="' . cmd_esc($q) . '"' . ($q === $sel ? ' selected' : '') . '>' . cmd_esc($q) . '</option>';
    return $h;
};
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
    <?php if ($detalle): ?><a class="chip" href="./<?= $mes !== date('Y-m') ? '?mes=' . cmd_esc($mes) : '' ?>">‹ Volver a pedidos</a><?php else: ?>
    <div class="tabs" role="tablist">
      <button class="tab" role="tab" type="button" data-vista="pedidos" aria-selected="true">Pedidos</button>
      <button class="tab" role="tab" type="button" data-vista="calendario" aria-selected="false">Calendario</button>
      <button class="tab" role="tab" type="button" data-vista="entregas" aria-selected="false">Entregas</button>
      <button class="tab" role="tab" type="button" data-vista="dinero" aria-selected="false">Dinero</button>
      <button class="tab" role="tab" type="button" data-vista="papelera" aria-selected="false">Papelera<?php $nBasura = array_sum(array_map('count', $basura)); echo $nBasura ? ' (' . $nBasura . ')' : ''; ?></button>
    </div>
    <?php endif; ?>
    <div class="der">
      <span class="k">Al <?= cmd_esc(cmd_f($hoy)) ?></span>
      <input id="fMes" type="month" value="<?= cmd_esc($mes) ?>" aria-label="Mes">
      <button class="chip" id="tema" type="button" aria-label="Cambiar entre tema claro y oscuro">Tema</button>
      <form method="post"><input type="hidden" name="accion" value="salir"><button class="chip" title="<?= cmd_esc($yo) ?>">Salir</button></form>
    </div>
  </nav>
</header>
<?php if ($msg): ?><div class="caja aviso" role="status"><?= cmd_esc($msg) ?></div><?php endif; ?>
<?php
$vinc = $_SESSION['cmd_vinculo'] ?? null; unset($_SESSION['cmd_vinculo']);
if (is_array($vinc)):
    $textoWa = 'Entra aquí para poner tu contraseña de la comanda de Picando Tabla (sirve ' . CMD_RESET_HORAS . ' horas y una sola vez): ' . $vinc['link'];
?>
<section class="caja aviso" role="status">
  <h2>Vínculo de acceso para <?= cmd_esc((string) $vinc['para']) ?></h2>
  <p class="peq" style="margin-bottom:10px">Sirve <?= CMD_RESET_HORAS ?> horas y una sola vez. Solo se muestra ahora: cópialo o mándalo por WhatsApp. Con él esa persona pone su propia contraseña.</p>
  <div class="barra">
    <input id="vincTxt" readonly value="<?= cmd_esc((string) $vinc['link']) ?>" style="flex:1 1 260px" onclick="this.select()" aria-label="Vínculo de acceso">
    <button class="chip" type="button" onclick="var i=document.getElementById('vincTxt');i.select();try{navigator.clipboard.writeText(i.value);this.textContent='Copiado'}catch(e){document.execCommand('copy');this.textContent='Copiado'}">Copiar</button>
    <a class="chip wa" target="_blank" rel="noopener" href="https://wa.me/?text=<?= cmd_esc(rawurlencode($textoWa)) ?>">Mandar por WhatsApp</a>
  </div>
</section>
<?php endif; ?>

<?php if ($detalle):
    // ============================ FICHA DE UNA ORDEN ============================
    $f = $detalle; $o = $f['o']; $pago = $f['pago']; $k = $f['key'];
    $pill = $pago !== null ? cmd_pago_pill($pago) : null;
    $entro = round($f['cobrado'] - (float) $f['comision'], 2);
    $cobros = array_values(array_filter($ingresos, function ($i) use ($k) { return (string) ($i['pedido'] ?? '') === $k; }));
    $wa = cmd_wa_link($o, $pago);
    $cuandoEstado = '';
    if (!empty($estados[$k]['at'])) {
        try { $ce = (new DateTime((string) $estados[$k]['at']))->setTimezone($MX); $cuandoEstado = cmd_f($ce->format('Y-m-d'), 'dia') . ' ' . $ce->format('H:i'); } catch (Throwable $t) {}
    }
    $volver = './' . ($mes !== date('Y-m') ? '?mes=' . $mes : '');
?>
<div class="titulo-sec">
  <h2><?= cmd_esc(($o['nombre'] ?? '') ?: 'Sin nombre') ?></h2>
  <span class="k"><?= cmd_esc(trim(($o['folio'] ?? '') . ' · ' . $origenTxt($o) . ' · recibido el ' . ($f['dia'] !== '' ? cmd_f($f['dia'], 'dia') : '—') . ' ' . $f['rhora'], ' ·')) ?></span>
</div>

<section class="kpis">
<?php
echo $kpi('Estado', ucfirst($f['estado']), $cuandoEstado !== '' ? 'Desde ' . $cuandoEstado : 'Sin confirmar todavía', ['nueva' => 'neg', 'confirmada' => 'warn', 'entregada' => 'pos'][$f['estado']] ?? '')
   . $kpi('Total', cmd_dinero($f['total']), $pl(count((array) ($o['items'] ?? [])), 'renglón', 'renglones'))
   . $kpi('Entró', cmd_dinero($entro), $f['comision'] === null ? 'Comisión por confirmar' : ($f['comision'] > 0 ? 'Ya sin comisión de ' . cmd_dinero($f['comision']) : ($f['cobrado'] > 0 ? 'Sin comisión' : 'Aún no se cobra')), $entro > 0 ? 'pos' : '')
   . $kpi('Falta cobrar', cmd_dinero($f['falta']), $f['falta'] > 0 ? 'Por registrar' : 'Nada pendiente', $f['falta'] > 0 ? 'warn' : '')
   . $kpi('Entrega', $f['entrega'] !== null ? cmd_f($f['entrega'], 'dia') : 'Sin fecha', $f['hora'] !== '' ? 'A las ' . $f['hora'] . ($f['hasta'] !== '' ? '–' . $f['hasta'] : '') : 'Sin hora pactada', $f['entrega'] === null ? 'warn' : '');
?>
</section>

<section class="fila">
  <div class="caja">
    <h2>Pedido</h2>
<?php
foreach ((array) ($o['items'] ?? []) as $it) {
    $precio = preg_match('/\((\$[\d,\.]+)\)\s*$/', (string) $it, $mm) ? $mm[1] : '';
    echo '<div class="renglon"><div>' . cmd_esc($sinPrecio($it)) . '</div><div class="der num">' . cmd_esc($precio) . '</div></div>';
}
echo '<div class="renglon total-caja"><div><b>Total</b></div><div class="der num"><b>' . cmd_dinero($f['total']) . '</b></div></div>';
if (!empty($o['notas'])) echo '<div class="nota" style="margin-top:12px"><span class="k" style="display:block;margin-bottom:2px">Lo que escribió el cliente</span>' . cmd_esc((string) $o['notas']) . '</div>';
?>
  </div>
  <div class="caja">
    <h2>Cliente</h2>
    <div class="renglon"><div>Nombre</div><div class="der"><b><?= cmd_esc(($o['nombre'] ?? '') ?: 'Sin nombre') ?></b></div></div>
    <div class="renglon"><div>WhatsApp</div><div class="der num"><?= cmd_esc(($o['whatsapp'] ?? '') ?: '—') ?></div></div>
    <div class="renglon"><div>Zona</div><div class="der"><?= cmd_esc(($o['zona'] ?? '') ?: '—') ?></div></div>
    <div class="renglon"><div>Fecha que pidió</div><div class="der"><?= cmd_esc(($o['fecha'] ?? '') ?: '—') ?></div></div>
    <div class="renglon"><div>Folio</div><div class="der num"><?= cmd_esc(($o['folio'] ?? '') ?: '—') ?></div></div>
    <div class="renglon"><div>Origen</div><div class="der"><?= cmd_esc($origenTxt($o)) ?></div></div>
    <?php if ($wa): ?><div class="acc" style="margin-top:12px"><a class="chip wa" target="_blank" rel="noopener" href="<?= cmd_esc($wa) ?>">Escribirle por WhatsApp</a></div><?php endif; ?>
  </div>
  <div class="caja">
    <h2>Pago</h2>
<?php
if ($pill) echo '<p style="margin-bottom:10px"><span class="et ' . cmd_esc($pill[0]) . '">' . cmd_esc(preg_replace('/^[^\p{L}\p{N}$]+/u', '', $pill[1])) . '</span></p>';
elseif ($f['declarado'] && $f['falta'] > 0) echo '<p>Pagado · pendiente de registrar en caja</p>';
elseif (!$cobros) echo '<p class="peq" style="margin-bottom:10px">Sin pago en línea. Se cobra por transferencia o efectivo.</p>';
if ($pago !== null && ($pago['estado'] ?? '') === 'pagado') {
    $cuandoPago = '';
    try { $cp = (new DateTime((string) ($pago['pagado_en'] ?? '')))->setTimezone($MX); $cuandoPago = cmd_f($cp->format('Y-m-d'), 'dia') . ' ' . $cp->format('H:i'); } catch (Throwable $t) {}
    echo '<div class="renglon"><div>Pagó en línea</div><div class="der num">' . cmd_dinero((float) ($pago['cobro'] ?? 0)) . '<span class="peq">' . cmd_esc($cuandoPago) . '</span></div></div>';
    if (!empty($pago['metodo'])) echo '<div class="renglon"><div>Método</div><div class="der">' . cmd_esc((string) $pago['metodo']) . '</div></div>';
    echo '<div class="renglon"><div>Comisión de Mercado Pago</div><div class="der num neg">' . ($f['comision'] === null ? 'por confirmar' : '−' . cmd_dinero((float) $f['comision'])) . '</div></div>';
}
foreach ($cobros as $i) {
    if (!empty($i['auto'])) continue;
    echo '<div class="renglon"><div>Cobro capturado<span class="peq">' . cmd_esc(cmd_f((string) $i['fecha'], 'dia') . ' · ' . (CMD_FORMAS[$i['forma'] ?? ''] ?? '') . (($i['quien'] ?? '') !== '' ? ' · lo recibió ' . $i['quien'] : '')) . '</span></div>'
       . '<div class="der num">' . cmd_dinero((float) $i['monto']) . '</div></div>';
}
echo '<div class="renglon total-caja"><div><b>Entró</b></div><div class="der num pos"><b>' . cmd_dinero($entro) . '</b></div></div>';
echo '<div class="renglon"><div>IVA de la venta (' . cmd_esc($ivaTasaTxt) . ')<span class="peq">Incluido en el precio: ' . cmd_dinero(cmd_iva_incluido($f['total'])) . ' del total'
   . ($f['cobrado'] > 0 && abs($f['cobrado'] - $f['total']) > 0.01 ? '; ' . cmd_dinero(cmd_iva_incluido($f['cobrado'])) . ' de lo cobrado' : '') . '</span></div>'
   . '<div class="der num">' . cmd_dinero(cmd_iva_incluido($f['cobrado'] > 0 ? $f['cobrado'] : $f['total'])) . '</div></div>';
if ($f['falta'] > 0) {
    echo '<form method="post" class="cobro" style="border-top:0;margin-top:6px"><input type="hidden" name="accion" value="ingreso">' . $oculto
       . '<input type="hidden" name="pedido" value="' . cmd_esc($k) . '">'
       . '<p class="peq warn" style="margin-bottom:6px">Falta registrar ' . cmd_dinero($f['falta']) . '</p>'
       . '<div class="barra"><input name="monto" type="number" step="0.01" min="1" required value="' . cmd_esc(rtrim(rtrim(number_format($f['falta'], 2, '.', ''), '0'), '.')) . '" aria-label="Monto cobrado">'
       . '<select name="forma" aria-label="Forma de pago">' . $formas . '</select>'
       . '<select name="quien" aria-label="Quién lo recibió">' . $quienOpts($soy) . '</select>'
       . '<input name="fecha" type="date" required value="' . cmd_esc($hoy) . '" min="' . CMD_INGRESOS_DESDE . '" max="' . cmd_esc($hoy) . '" aria-label="Fecha del cobro">'
       . '<button class="boton">Registrar cobro</button></div></form>';
}
?>
  </div>
</section>

<section class="fila">
  <div class="caja doble">
    <h2>Entrega e indicaciones</h2>
    <form method="post" class="forma" style="margin-top:0">
      <input type="hidden" name="accion" value="entrega"><?= $oculto ?><input type="hidden" name="key" value="<?= cmd_esc($k) ?>">
      <label class="c"><span>Quién recibe</span><input name="destinatario" maxlength="120" value="<?= cmd_esc($f['destinatario']) ?>"></label>
      <label class="c"><span>Hora</span><input type="time" name="hora" value="<?= cmd_esc($f['hora']) ?>"></label>
      <label class="c"><span>Hasta</span><input type="time" name="hasta" value="<?= cmd_esc($f['hasta']) ?>"></label>
      <label class="c ancho"><span>Dirección de entrega</span><input name="direccion" maxlength="200" value="<?= cmd_esc($f['direccion']) ?>"></label>
      <label class="c ancho"><span>Indicaciones para armar el pedido</span><textarea name="indicaciones" rows="5" maxlength="800"><?= cmd_esc($f['indicaciones']) ?></textarea></label>
      <label class="c ancho"><span>Mensaje de la tarjeta</span><textarea name="tarjeta" rows="5" maxlength="800"><?= cmd_esc($f['tarjeta']) ?></textarea></label>
      <div><button class="boton">Guardar</button></div>
    </form>
<?php
if ($f['lat'] !== null) echo '<div class="acc" style="margin-top:12px"><a class="chip" target="_blank" rel="noopener" href="https://www.google.com/maps/dir/?api=1&amp;destination=' . $f['lat'] . ',' . $f['lng'] . '">Cómo llegar al punto marcado</a></div>';
if ($f['estado'] === 'entregada' && $f['real'] !== '') {
    echo '<p class="peq" style="margin-top:12px">Entregada el ' . cmd_esc(cmd_f(substr($f['real'], 0, 10), 'dia')) . ' a las <b class="num">' . cmd_esc(substr($f['real'], 11)) . '</b> '
       . ($f['tarde'] === null ? '' : ($f['tarde'] === 0 ? '<span class="et p-pagado">A tiempo</span>' : '<span class="et nueva">' . (int) $f['tarde'] . ' min tarde</span>')) . '</p>';
}
?>
  </div>
  <div class="caja">
    <h2>Estado</h2>
    <p><span class="et <?= cmd_esc($f['estado']) ?>"><?= cmd_esc($f['estado']) ?></span></p>
    <p class="peq" style="margin:6px 0 14px"><?= $cuandoEstado !== '' ? 'Marcada por ' . cmd_esc((string) ($estados[$k]['por'] ?? '')) . ' el ' . cmd_esc($cuandoEstado) : 'Aún nadie la ha confirmado.' ?></p>
    <div class="acc">
<?php
foreach (['confirmada' => 'Confirmar', 'entregada' => 'Entregada', 'nueva' => 'Volver a nueva'] as $val => $lbl) {
    if ($val === $f['estado']) continue;
    echo '<form method="post"><input type="hidden" name="accion" value="estado">' . $oculto
       . '<input type="hidden" name="key" value="' . cmd_esc($k) . '"><input type="hidden" name="estado" value="' . cmd_esc($val) . '">'
       . '<button class="' . ($val === 'nueva' ? 'chip' : 'boton') . '">' . cmd_esc($lbl) . '</button></form>';
}
echo '<form method="post" onsubmit="return confirm(\'¿Mandar este pedido a la papelera? Se puede restaurar.\')"><input type="hidden" name="accion" value="eliminar">' . $oculto
   . '<input type="hidden" name="tipo" value="pedido"><input type="hidden" name="key" value="' . cmd_esc($k) . '"><button class="chip borra">Eliminar</button></form>';
?>
    </div>
  </div>
</section>
<?php else: ?>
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
   . $kpi('Entregas hoy', (string) count($cal[$hoy]['entregas'] ?? []), 'Programadas para ' . cmd_f($hoy, 'dia'), '', 'entregas')
   . $kpi('Vendido', cmd_dinero($vendido), $pl($ventasMes, 'venta', 'ventas') . ' del mes, incluidas las entregadas')
   . $kpi('Cobrado', cmd_dinero($cobradoMes), $registroAbierto ? $pl(count($ingMes), 'ingreso registrado', 'ingresos registrados') : 'El registro empieza en dic 2026', 'pos', 'dinero')
   . $kpi('Gastado', cmd_dinero($gastadoMes), $pl(count($gasMes), 'gasto registrado', 'gastos registrados'), $gastadoMes > 0 ? 'neg' : '', 'gasto')
   . $kpi('IVA por pagar', cmd_dinero($ivaPorPagar), $ivaTasaTxt . ' incluido en lo cobrado del mes', $ivaPorPagar > 0 ? 'warn' : '', 'dinero')
   . $kpi('Resultado', cmd_dinero($resultadoMes), 'Cobrado − gastado − IVA por pagar', $resultadoMes < 0 ? 'neg' : 'pos')
   . $kpi('Por cobrar', cmd_dinero($porCobrar), $pl(count($pendientes), 'venta sin cobro completo', 'ventas sin cobro completo'), $porCobrar > 0 ? 'warn' : '', 'porcobrar')
   . $kpi('Leads de eventos', (string) $leadsAbiertos, $cotizado > 0 ? 'Abiertos · ' . cmd_dinero($cotizado) . ' cotizado' : 'Abiertos, de ' . count($eventos) . ' solicitudes', $leadsAbiertos ? 'warn' : '', 'leads');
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
        if (!$f['venta'] || $f['estado'] !== 'confirmada') continue;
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
$porEntregar = array_filter($filas, function ($f) { return $f['venta'] && $f['estado'] === 'confirmada'; });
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
    <form method="post" class="acc" style="margin-bottom:12px">
      <input type="hidden" name="accion" value="verificar"><?= $oculto ?>
      <button class="chip" title="Pregunta a Mercado Pago por los pedidos que aquí salen sin pagar">Verificar pagos en Mercado Pago</button>
    </form>
    <div class="barra" style="margin-bottom:12px">
      <div class="chips" id="fEstado" role="group" aria-label="Filtro de pedidos">
        <button class="chip" type="button" data-estado="pagados" aria-pressed="true">Pagados</button>
        <button class="chip" type="button" data-estado="sinterminar" aria-pressed="false">Leads sin pago</button>
        <button class="chip" type="button" data-estado="eventos" aria-pressed="false">Cotizaciones de eventos</button>
        <button class="chip" type="button" data-estado="activos" aria-pressed="false">Activos</button>
        <button class="chip" type="button" data-estado="nueva" aria-pressed="false">Nuevas</button>
        <button class="chip" type="button" data-estado="confirmada" aria-pressed="false">Confirmadas</button>
        <button class="chip" type="button" data-estado="entregada" aria-pressed="false">Entregadas</button>
        <button class="chip" type="button" data-estado="falta" aria-pressed="false">Cobro por registrar</button>
        <button class="chip" type="button" data-estado="" aria-pressed="false">Todos</button>
      </div>
      <input id="fTexto" type="search" placeholder="Buscar cliente, producto, zona o folio">
    </div>
    <div id="listaLeads">
<?php
// Leads de eventos: cada solicitud de catering con su cotización (nueva → cotizada → ganada o perdida).
if (!$leadFilas) echo '<p class="vacio">Aún no hay solicitudes de eventos.</p>';
foreach ($leadFilas as $L) {
    $ev = $L['ev'];
    try { $fe = (new DateTime((string) ($ev['at'] ?? '')))->setTimezone($MX); $fe = cmd_f($fe->format('Y-m-d')) . ' · ' . $fe->format('H:i'); } catch (Throwable $t) { $fe = ''; }
    $resumen = implode(' · ', array_filter([(string) ($ev['evento'] ?? ''), !empty($ev['personas']) ? $ev['personas'] . ' personas' : '',
        (string) ($ev['fecha'] ?? ''), (string) ($ev['zona'] ?? '')], 'strlen'));
    $txt = cmd_minus(implode(' ', array_map(function ($v) { return is_array($v) ? implode(' ', $v) : (string) $v; }, $ev)));
    $clase = ['nueva' => 'nueva', 'cotizada' => 'confirmada', 'ganada' => 'entregada', 'perdida' => ''][$L['estado']];
    echo '<form method="post" class="lead" data-estado="' . cmd_esc($L['estado']) . '" data-txt="' . cmd_esc($txt) . '">'
       . $oculto . '<input type="hidden" name="key" value="' . cmd_esc($L['key']) . '"><input type="hidden" name="tipo" value="evento">'
       . '<div class="renglon"><div><b>' . cmd_esc($ev['nombre'] ?? 'Sin nombre') . '</b>'
       . '<span class="peq">' . cmd_esc($resumen) . '</span>'
       . (!empty($ev['folio']) ? '<span class="tipo">' . cmd_esc((string) $ev['folio']) . ' · recibida ' . cmd_esc($fe) . '</span>' : '<span class="tipo">recibida ' . cmd_esc($fe) . '</span>') . '</div>'
       . '<div class="der"><span class="et ' . $clase . '">' . cmd_esc(CMD_LEAD_ESTADOS[$L['estado']]) . '</span>'
       . ($L['monto'] !== null ? '<span class="monto num">' . cmd_dinero((float) $L['monto']) . '</span>' : '<span class="peq">Sin cotizar</span>') . '</div></div>'
       . '<details class="panel"><summary>Datos de la solicitud</summary><div class="met">';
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
    echo '</div></details><div class="barra">'
       . '<label class="c"><span>Estado</span><select name="estado">';
    foreach (CMD_LEAD_ESTADOS as $v => $t) echo '<option value="' . cmd_esc($v) . '"' . ($v === $L['estado'] ? ' selected' : '') . '>' . cmd_esc($t) . '</option>';
    echo '</select></label>'
       . '<label class="c"><span>Cotizado $</span><input name="monto" type="number" step="0.01" min="0" inputmode="decimal" value="' . ($L['monto'] !== null ? cmd_esc(rtrim(rtrim(number_format((float) $L['monto'], 2, '.', ''), '0'), '.')) : '') . '"></label>'
       . '<label class="c crece"><span>Nota de seguimiento</span><input name="nota" maxlength="200" value="' . cmd_esc($L['nota']) . '"></label>'
       . '</div><div class="acc"><button class="chip" name="accion" value="lead">Guardar</button>';
    $wa = cmd_wa_evento($ev);
    if ($wa) echo '<a class="chip wa" target="_blank" rel="noopener" href="' . cmd_esc($wa) . '">WhatsApp</a>';
    echo '<button class="chip borra" name="accion" value="eliminar" onclick="return confirm(\'¿Mandar esta cotización a la papelera? Se puede restaurar.\')">Eliminar</button>';
    echo '</div></form>';
}
?>
      <p class="vacio" id="sinLeads" hidden>No hay cotizaciones con esa búsqueda.</p>
    </div>
    <div class="tabla" id="tablaPedidos"><table class="apila">
      <thead><tr><th>Recibido</th><th>Cliente</th><th>Pedido</th><th>Entrega</th><th>Estado</th><th class="m">Monto</th><th>Acciones</th></tr></thead>
      <tbody id="filas">
<?php
$n = 0;
foreach ($filas as $f) {
    $activo = $f['estado'] !== 'entregada';
    if (!$f['lead'] && !$activo && strncmp($f['dia'], $mes, 7) !== 0) continue;   // lo entregado de otros meses se ve en su mes
    $n++;
    $o = $f['o']; $pago = $f['pago'];
    $pill = $pago !== null ? cmd_pago_pill($pago) : null;
    $txt = cmd_minus(implode(' ', [$o['nombre'] ?? '', $o['whatsapp'] ?? '', $o['zona'] ?? '', $o['folio'] ?? '', $o['fecha'] ?? '', implode(' ', (array) ($o['items'] ?? [])), $o['notas'] ?? '']));
    echo '<tr class="' . ($f['cod'] === 'pagado' ? 'pagado' : '') . '" data-ficha="' . cmd_esc($fichaUrl($f['key'])) . '" data-estado="' . cmd_esc($f['estado']) . '" data-pago="' . cmd_esc($f['cod']) . '" data-falta="' . ($f['falta'] > 0 ? '1' : '') . '" data-lead="' . ($f['lead'] ? '1' : '0') . '" data-pagado="' . ($f['declarado'] || ($f['cod'] === 'pagado' || ($f['venta'] && $f['falta'] <= 0 && $f['cobrado'] > 0)) ? '1' : '') . '" data-txt="' . cmd_esc($txt) . '">'
       . '<td><span class="fuerte">' . cmd_esc($f['dia'] !== '' ? cmd_f($f['dia']) : '—') . '</span> <span class="peq">' . cmd_esc($f['rhora']) . '</span>'
       . '<span class="tipo">' . cmd_esc($origenTxt($o)) . '</span></td>'
       . '<td><b><a class="enlace" href="' . cmd_esc($fichaUrl($f['key'])) . '">' . cmd_esc($o['nombre'] ?: 'Sin nombre') . '</a></b>'
       . (!empty($o['whatsapp']) ? '<span class="peq num">' . cmd_esc($o['whatsapp']) . '</span>' : '')
       . (!empty($o['zona']) ? '<span class="peq">' . cmd_esc($o['zona']) . '</span>' : '') . '</td>'
       . '<td>' . implode('<br>', array_map('cmd_esc', (array) ($o['items'] ?? [])))
       . (!empty($o['notas']) ? '<div class="nota">' . cmd_esc($o['notas']) . '</div>' : '')
       . (!empty($o['folio']) ? '<span class="tipo">' . cmd_esc($o['folio']) . '</span>' : '')
       . ($f['indicaciones'] !== '' ? '<div class="nota ind"><span class="k">Indicaciones</span>' . cmd_esc($f['indicaciones']) . '</div>' : '')
       . ($f['tarjeta'] !== '' ? '<div class="nota ind"><span class="k">Tarjeta</span>' . cmd_esc($f['tarjeta']) . '</div>' : '')
       . ($f['destinatario'] !== '' || $f['direccion'] !== '' ? '<div class="nota ind"><span class="k">Entregar a</span>' . cmd_esc(trim($f['destinatario'] . "\n" . $f['direccion'])) . '</div>' : '')
       . '<details class="panel ind-ed"><summary>' . ($f['indicaciones'] . $f['tarjeta'] . $f['destinatario'] . $f['direccion'] !== '' ? 'Editar indicaciones' : 'Agregar indicaciones') . '</summary>'
       . '<form method="post" class="forma"><input type="hidden" name="accion" value="entrega">' . $oculto . '<input type="hidden" name="key" value="' . cmd_esc($f['key']) . '">'
       . '<label class="c"><span>Quién recibe</span><input name="destinatario" maxlength="120" value="' . cmd_esc($f['destinatario']) . '"></label>'
       . '<label class="c"><span>Dirección de entrega</span><input name="direccion" maxlength="200" value="' . cmd_esc($f['direccion']) . '"></label>'
       . '<label class="c ancho"><span>Indicaciones para armar el pedido</span><textarea name="indicaciones" rows="3" maxlength="800">' . cmd_esc($f['indicaciones']) . '</textarea></label>'
       . '<label class="c ancho"><span>Mensaje de la tarjeta</span><textarea name="tarjeta" rows="3" maxlength="800">' . cmd_esc($f['tarjeta']) . '</textarea></label>'
       . '<div><button class="chip">Guardar indicaciones</button></div></form></details>'
       . '</td>'
       . '<td data-t="Entrega">' . ($f['entrega'] !== null ? '<span class="fuerte">' . cmd_esc(cmd_f($f['entrega'], 'dia')) . '</span>' : cmd_esc(($o['fecha'] ?? '') ?: '—'))
       . ($f['hora'] !== '' ? ' <span class="fuerte num">' . cmd_esc($f['hora'] . ($f['hasta'] !== '' ? '–' . $f['hasta'] : '')) . '</span>' : '')
       // Si la fecha se dedujo de un texto vago ("viernes 18", "el sábado"), se enseña lo que escribió el cliente.
       . ($f['entrega'] !== null && ($o['fecha'] ?? '') !== '' && empty($o['fecha_iso']) && $pago === null
          && preg_match('~\d{4}-\d|\d\s*[/.]\s*\d|\d\s*(de\s+)?(ene|feb|mar|abr|may|jun|jul|ago|sep|set|oct|nov|dic)~i', (string) $o['fecha']) !== 1
          ? '<span class="peq">«' . cmd_esc($o['fecha']) . '»</span>' : '') . '</td>'
       . '<td><span class="et ' . cmd_esc($f['estado']) . '">' . cmd_esc($f['estado']) . '</span>'
       . ($pill ? '<span class="et ' . cmd_esc($pill[0]) . '">' . cmd_esc(preg_replace('/^[^\p{L}\p{N}$]+/u', '', $pill[1])) . '</span>' : '')
       . ($f['falta'] > 0 && $f['cobrado'] > 0 ? '<span class="peq">Cobrado ' . cmd_dinero($f['cobrado']) . ' · falta ' . cmd_dinero($f['falta']) . '</span>' : '')
       . ($f['lead'] ? '<span class="et">Lead</span>' : '')
       . ($f['declarado'] && $f['falta'] > 0 ? '<span class="et p-pagado">Pagado · caja pendiente</span>' : '')
       . ($f['venta'] && $f['falta'] <= 0 && $f['dia'] >= CMD_INGRESOS_DESDE && $f['cod'] !== 'pagado' ? '<span class="et p-pagado">Cobrado</span>' : '') . '</td>'
       . '<td class="m num"><span class="monto">' . cmd_dinero($f['total']) . '</span>'
       // Lo que de verdad entró por este pedido: lo cobrado menos la comisión de Mercado Pago.
       . ($f['cobrado'] > 0 ? '<span class="peq pos">Entró ' . cmd_dinero(round($f['cobrado'] - (float) $f['comision'], 2)) . '</span>'
            . '<span class="peq">IVA ' . cmd_dinero(cmd_iva_incluido($f['cobrado'])) . '</span>'
            . ($f['comision'] === null ? '<span class="peq">comisión por confirmar</span>'
               : ($f['comision'] > 0 ? '<span class="peq">comisión −' . cmd_dinero($f['comision']) . '</span>' : '')) : '')
       . '</td>'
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
    echo '<form method="post" onsubmit="return confirm(\'¿Mandar este pedido a la papelera? Se puede restaurar.\')"><input type="hidden" name="accion" value="eliminar">' . $oculto
       . '<input type="hidden" name="tipo" value="pedido"><input type="hidden" name="key" value="' . cmd_esc($f['key']) . '">'
       . '<button class="chip borra">Eliminar</button></form>';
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
    <h2>Entregas de <?= cmd_esc(cmd_mes_txt($mes)) ?> · toca un día para ver sus entregas y horarios</h2>
    <div class="cal">
<?php
foreach (['Lun', 'Mar', 'Mié', 'Jue', 'Vie', 'Sáb', 'Dom'] as $dh) echo '<div class="dh">' . $dh . '</div>';
$d = $primero->modify('monday this week');
$fin = $primero->modify('last day of this month')->modify('sunday this week');
$compras = $dia->format('Y-m-d');
for (; $d <= $fin; $d = $d->modify('+1 day')) {
    $iso = $d->format('Y-m-d');
    $c0 = $cal[$iso] ?? [];
    $delMesCal = $d->format('Y-m') === $mes;
    echo '<div class="d' . (!$delMesCal ? ' fuera' : '') . ($iso === $hoy ? ' hoy' : '') . '"'
       . ($delMesCal ? ' data-ir="' . $iso . '" data-rot="' . cmd_esc(cmd_f($iso, 'dia')) . '" role="button" tabindex="0" aria-label="Ver las entregas del ' . cmd_esc(cmd_f($iso, 'larga')) . '"' : '') . '>'
       . '<div class="n"><b>' . (int) $d->format('j') . '</b>' . ($iso === $compras ? '<span class="compras">Compras</span>' : '') . '</div>';
    foreach ($c0['entregas'] ?? [] as $f) {
        $t = ($f['hora'] !== '' ? $f['hora'] . ' ' : '') . ($f['o']['nombre'] ?: 'Sin nombre') . ' · ' . cmd_dinero($f['total']);
        echo '<span class="ev-c ' . cmd_esc($f['estado']) . '" title="' . cmd_esc($t . ' · ' . $f['estado']) . '">' . cmd_esc($t) . '</span>';
    }
    if (!empty($c0['ingreso'])) echo '<div class="ing num">+' . cmd_dinero((float) $c0['ingreso']) . '</div>';
    echo '</div>';
}
?>
    </div>
    <div class="leyenda peq" style="margin-top:12px">
      <span><i class="nueva"></i>Por confirmar</span><span><i class="confirmada"></i>Confirmada</span><span><i class="entregada"></i>Entregada</span>
      <span class="pos">+$ ingreso registrado ese día</span>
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
        echo '<div class="renglon" data-ir="' . $iso . '" data-rot="' . cmd_esc(cmd_f($iso, 'dia')) . '" role="button" tabindex="0"><div><b>' . cmd_esc(cmd_f($iso, 'dia')) . ($f['hora'] !== '' ? ' ' . cmd_esc($f['hora']) : '') . ' · ' . cmd_esc($o['nombre'] ?: 'Sin nombre') . '</b>'
           . '<span class="peq">' . cmd_esc(implode(' · ', array_map($sinPrecio, (array) ($o['items'] ?? [])))) . '</span>'
           . (!empty($o['zona']) ? '<span class="peq">' . cmd_esc($o['zona']) . '</span>' : '') . '</div>'
           . '<div class="der"><span class="et ' . cmd_esc($f['estado']) . '">' . cmd_esc($f['estado']) . '</span><span class="peq num">' . cmd_dinero($f['total']) . '</span></div></div>';
    }
}
if (!$hay) echo '<p class="peq">Sin entregas con fecha en este mes.</p>';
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
      <p class="peq" id="sinRuta" hidden>No hay entregas programadas ese día.</p>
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
       . ($f['destinatario'] !== '' ? '<p class="peq" style="margin-top:6px">Recibe: <b>' . cmd_esc($f['destinatario']) . '</b></p>' : '')
       . ($f['indicaciones'] !== '' ? '<div class="nota ind"><span class="k">Indicaciones</span>' . cmd_esc($f['indicaciones']) . '</div>' : '')
       . ($f['tarjeta'] !== '' ? '<div class="nota ind"><span class="k">Tarjeta</span>' . cmd_esc($f['tarjeta']) . '</div>' : '')
       . '<div class="barra">'
       . '<label class="c"><span>Hora</span><input type="time" name="hora" value="' . cmd_esc($f['hora']) . '"></label>'
       . '<label class="c"><span>Hasta</span><input type="time" name="hasta" value="' . cmd_esc($f['hasta']) . '"></label>'
       . '<label class="c crece"><span>Dirección o referencia</span><input name="direccion" maxlength="200" value="' . cmd_esc($f['direccion']) . '"></label>'
       . '</div>';
    if ($f['estado'] === 'entregada' && $f['real'] !== '') {
        echo '<p class="peq" style="margin-bottom:8px">Entregada el ' . cmd_esc(cmd_f(substr($f['real'], 0, 10), 'dia')) . ' a las <b class="num">' . cmd_esc(substr($f['real'], 11)) . '</b> '
           . ($f['tarde'] === null ? '' : ($f['tarde'] === 0 ? '<span class="et p-pagado">A tiempo</span>' : '<span class="et nueva">' . (int) $f['tarde'] . ' min tarde</span>')) . '</p>';
    }
    echo '<div class="acc">'
       . '<button class="chip" name="accion" value="entrega">Guardar</button>'
       . '<a class="chip" href="' . cmd_esc($fichaUrl($k)) . '">Ver pedido</a>'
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

<!-- ============================ DINERO ============================ -->
<div class="vista" data-vista="dinero">
<?php if (!$registroAbierto): ?>
  <section class="caja"><h2>Registro de ingresos y gastos</h2><p>El registro empieza con las ventas de diciembre de 2026. Lo anterior no se captura aquí.</p>
    <div class="acc" style="margin-top:12px"><a class="chip" href="./?mes=<?= cmd_esc(substr(CMD_INGRESOS_DESDE, 0, 7)) ?>">Ir a diciembre de 2026</a></div></section>
<?php else: ?>
  <section class="fila">
    <div class="caja">
      <h2>Quién tiene el dinero</h2>
<?php
foreach ($saldos as $q => $s) {
    $co = $s['corte'];
    $det = $co ? 'Corte del ' . cmd_f((string) $co['fecha'], 'dia') . ': ' . cmd_dinero((float) $co['monto']) : 'Sin corte: suma desde el 1 de diciembre';
    if ($s['entro'] > 0 || $s['salio'] > 0) $det .= ' · después +' . cmd_dinero($s['entro']) . ' −' . cmd_dinero($s['salio']);
    echo '<div class="renglon"><div><b>' . cmd_esc($q) . '</b><span class="peq">' . cmd_esc($det) . '</span>'
       . ($q === CMD_MP ? '<span class="peq">Lo pagado en línea menos su comisión. No descuenta los retiros a tu banco.</span>' : '') . '</div>'
       . '<div class="der"><span class="monto num' . ($s['saldo'] < 0 ? ' neg' : '') . '">' . cmd_dinero($s['saldo']) . '</span></div></div>';
}
?>
      <details class="panel" style="margin-top:14px">
        <summary>Hacer corte de caja</summary>
        <form method="post" class="forma">
          <input type="hidden" name="accion" value="corte"><?= $oculto ?>
          <label class="c"><span>Quién</span><select name="quien"><?= $quienOpts($soy) ?></select></label>
          <label class="c"><span>Tiene $</span><input name="monto" type="number" step="0.01" min="0" required inputmode="decimal"></label>
          <label class="c"><span>Al día</span><input name="fecha" type="date" required value="<?= cmd_esc($hoy) ?>" max="<?= cmd_esc($hoy) ?>"></label>
          <div><button class="boton">Guardar corte</button></div>
        </form>
        <p class="peq" style="margin-top:10px">El corte fija cuánto dinero del negocio tiene esa persona ese día. Desde ahí solo se suman los cobros y se restan los gastos posteriores.</p>
      </details>
    </div>
    <div class="caja">
      <h2>Resultado de <?= cmd_esc(cmd_mes_txt($mes)) ?></h2>
      <div class="cifra num <?= $resultadoMes < 0 ? 'neg' : 'pos' ?>"><?= cmd_dinero($resultadoMes) ?></div>
      <div class="peq">Lo que le queda al negocio: cobrado − gastado − IVA por pagar</div>
      <div style="margin-top:14px">
        <div class="renglon"><div>Cobrado</div><div class="der num pos"><?= cmd_dinero($cobradoMes) ?></div></div>
        <div class="renglon"><div>Gastado</div><div class="der num neg">−<?= cmd_dinero($gastadoMes) ?></div></div>
        <div class="renglon"><div>IVA por pagar<span class="peq"><?= cmd_esc($ivaTasaTxt) ?> incluido en lo cobrado: los precios ya traen IVA</span></div><div class="der num warn">−<?= cmd_dinero($ivaPorPagar) ?></div></div>
        <div class="renglon total-caja"><div><b>Resultado</b></div><div class="der num"><b><?= cmd_dinero($resultadoMes) ?></b></div></div>
      </div>
      <div style="margin-top:14px">
        <div class="renglon"><div>Vendido en el mes <span class="peq">Incluye entregadas</span></div><div class="der num"><?= cmd_dinero($vendido) ?></div></div>
        <div class="renglon"><div>Por cobrar</div><div class="der num<?= $porCobrar > 0 ? ' warn' : '' ?>"><?= cmd_dinero($porCobrar) ?></div></div>
      </div>
      <h2 style="margin-top:18px">Gasto por categoría</h2>
      <div class="barras" style="margin-top:0">
<?php
$porCat = [];
foreach ($gasMes as $g) $porCat[(string) $g['categoria']] = ($porCat[(string) $g['categoria']] ?? 0) + (float) $g['monto'];
arsort($porCat);
foreach ($porCat as $ca => $mo) {
    echo '<div class="b rojo"><span class="n">' . cmd_esc(CMD_CATEGORIAS[$ca] ?? (string) $ca) . '</span><span class="p"><i style="width:' . ($gastadoMes > 0 ? round($mo / $gastadoMes * 100, 1) : 0) . '%"></i></span><span class="num">' . cmd_dinero($mo) . '</span></div>';
}
if (!$porCat) echo '<p class="peq">Aún no hay gastos registrados este mes.</p>';
?>
      </div>
    </div>
    <div class="caja" id="nuevoGasto">
      <h2>Registrar gasto</h2>
      <form method="post" class="forma" style="margin-top:0">
        <input type="hidden" name="accion" value="gasto"><?= $oculto ?>
        <label class="c ancho"><span>En qué se gastó</span><input name="concepto" required maxlength="160" placeholder="Ej. Quesos y carnes para pedidos del viernes"></label>
        <label class="c"><span>Monto $</span><input name="monto" type="number" step="0.01" min="1" required inputmode="decimal"></label>
        <label class="c"><span>Categoría</span><select name="categoria"><?php foreach (CMD_CATEGORIAS as $v => $t) echo '<option value="' . cmd_esc($v) . '">' . cmd_esc($t) . '</option>'; ?></select></label>
        <label class="c"><span>Quién pagó</span><select name="quien"><?= $quienOpts($soy) ?></select></label>
        <label class="c"><span>Forma de pago</span><select name="forma"><?= $formas ?></select></label>
        <label class="c"><span>Fecha</span><input name="fecha" type="date" required value="<?= cmd_esc($hoy) ?>" min="<?= CMD_INGRESOS_DESDE ?>" max="<?= cmd_esc($hoy) ?>"></label>
        <label class="c"><span>Nota</span><input name="nota" maxlength="200"></label>
        <div><button class="boton">Registrar gasto</button></div>
      </form>
    </div>
  </section>

  <section class="fila">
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
       . '<select name="quien" aria-label="Quién lo recibió">' . $quienOpts($soy) . '</select>'
       . '<input name="fecha" type="date" required value="' . cmd_esc($hoy) . '" min="' . CMD_INGRESOS_DESDE . '" max="' . cmd_esc($hoy) . '" aria-label="Fecha del cobro">'
       . '<button class="boton">Registrar cobro</button></div></form>';
}
?>
    </div>
    <div class="caja">
      <h2>Por día</h2>
      <div class="tabla"><table>
        <thead><tr><th>Día</th><th class="m">Entró</th><th class="m">Gastado</th><th class="m">Resultado</th></tr></thead>
        <tbody>
<?php
$porDia = [];
foreach ($ingMes as $i) $porDia[(string) $i['fecha']][0] = ($porDia[(string) $i['fecha']][0] ?? 0) + (float) $i['monto'];
foreach ($gasMes as $g) $porDia[(string) $g['fecha']][1] = ($porDia[(string) $g['fecha']][1] ?? 0) + (float) $g['monto'];
krsort($porDia);
foreach ($porDia as $fe => $v) {
    $en = (float) ($v[0] ?? 0); $ga = (float) ($v[1] ?? 0);
    echo '<tr><td>' . cmd_esc(cmd_f((string) $fe, 'dia')) . '</td><td class="m num pos">' . ($en ? cmd_dinero($en) : '—') . '</td><td class="m num neg">' . ($ga ? cmd_dinero($ga) : '—') . '</td>'
       . '<td class="m num ' . ($en - $ga < 0 ? 'neg' : '') . '">' . cmd_dinero($en - $ga) . '</td></tr>';
}
if (!$porDia) echo '<tr><td colspan="4" class="vacio">Sin movimientos en el mes.</td></tr>';
else echo '<tr class="total"><td>Total</td><td class="m num">' . cmd_dinero($cobradoMes) . '</td><td class="m num">' . cmd_dinero($gastadoMes) . '</td><td class="m num">' . cmd_dinero($cobradoMes - $gastadoMes) . '</td></tr>';
?>
        </tbody>
      </table></div>
      <h2 style="margin-top:18px">Cobrado por forma de pago</h2>
      <div class="barras" style="margin-top:0">
<?php
$porForma = [];
foreach ($ingMes as $i) $porForma[(string) $i['forma']] = ($porForma[(string) $i['forma']] ?? 0) + (float) $i['monto'];
arsort($porForma);
foreach ($porForma as $fo => $mo) {
    echo '<div class="b"><span class="n">' . cmd_esc(CMD_FORMAS[$fo] ?? (string) $fo) . '</span><span class="p"><i style="width:' . ($cobradoMes > 0 ? round($mo / $cobradoMes * 100, 1) : 0) . '%"></i></span><span class="num">' . cmd_dinero($mo) . '</span></div>';
}
if (!$porForma) echo '<p class="peq">Aún no hay ingresos registrados este mes.</p>';
?>
      </div>
    </div>
  </section>

  <section class="caja">
    <h2>Movimientos · <?= count($ingMes) + count($gasMes) ?></h2>
    <details class="panel" style="margin-bottom:14px">
      <summary>Registrar un ingreso que no viene de un pedido</summary>
      <form method="post" class="forma">
        <input type="hidden" name="accion" value="ingreso"><?= $oculto ?>
        <label class="c"><span>Concepto</span><input name="concepto" required placeholder="Ej. Anticipo de evento"></label>
        <label class="c"><span>Cliente</span><input name="cliente"></label>
        <label class="c"><span>Monto $</span><input name="monto" type="number" step="0.01" min="1" required inputmode="decimal"></label>
        <label class="c"><span>Forma de pago</span><select name="forma"><?= $formas ?></select></label>
        <label class="c"><span>Quién lo recibió</span><select name="quien"><?= $quienOpts($soy) ?></select></label>
        <label class="c"><span>Fecha del cobro</span><input name="fecha" type="date" required value="<?= cmd_esc($hoy) ?>" min="<?= CMD_INGRESOS_DESDE ?>" max="<?= cmd_esc($hoy) ?>"></label>
        <label class="c"><span>Nota</span><input name="nota"></label>
        <div><button class="boton">Registrar ingreso</button></div>
      </form>
    </details>
    <div class="chips" id="fMov" role="group" aria-label="Tipo de movimiento" style="margin-bottom:12px">
      <button class="chip" type="button" data-tipo="" aria-pressed="true">Todos</button>
      <button class="chip" type="button" data-tipo="ingreso" aria-pressed="false">Ingresos · <?= count($ingMes) ?></button>
      <button class="chip" type="button" data-tipo="gasto" aria-pressed="false">Gastos · <?= count($gasMes) ?></button>
    </div>
    <div class="tabla"><table class="apila">
      <thead><tr><th>Fecha</th><th>Concepto</th><th>Categoría</th><th>Forma de pago</th><th>Quién</th><th class="m">Monto</th><th></th></tr></thead>
      <tbody id="movs">
<?php
$movs = [];
foreach ($ingMes as $i) $movs[] = ['ingreso', $i];
foreach ($gasMes as $g) $movs[] = ['gasto', $g];
usort($movs, function ($a, $b) { return strcmp((string) $b[1]['fecha'], (string) $a[1]['fecha']) ?: strcmp((string) ($b[1]['at'] ?? ''), (string) ($a[1]['at'] ?? '')); });
foreach ($movs as $mv) {
    list($tipo, $i) = $mv;
    $auto = !empty($i['auto']);
    $cat = $tipo === 'gasto' ? (CMD_CATEGORIAS[$i['categoria'] ?? ''] ?? 'Gasto') : ((string) ($i['pedido'] ?? '') !== '' ? 'Venta' : 'Ingreso');
    echo '<tr data-tipo="' . $tipo . '"><td><span class="fuerte">' . cmd_esc(cmd_f((string) $i['fecha'], 'dia')) . '</span><span class="tipo">' . $tipo . '</span></td>'
       . '<td>' . cmd_esc(($i['concepto'] ?? '') !== '' ? (string) $i['concepto'] : 'Cobro')
       . (($i['cliente'] ?? '') !== '' ? '<span class="peq">' . cmd_esc((string) $i['cliente']) . '</span>' : '')
       . (!empty($i['nota']) ? '<span class="peq">' . cmd_esc((string) $i['nota']) . '</span>' : '')
       . (!empty($i['folio']) ? '<span class="tipo">' . cmd_esc((string) $i['folio']) . '</span>' : '') . '</td>'
       . '<td data-t="Categoría">' . cmd_esc($cat) . ($auto ? ' <span class="et p-pagado">Automático</span>' : '') . '</td>'
       . '<td data-t="Forma">' . cmd_esc(CMD_FORMAS[$i['forma'] ?? ''] ?? (string) ($i['forma'] ?? '')) . '</td>'
       . '<td data-t="' . ($tipo === 'gasto' ? 'Pagó' : 'Recibió') . '">' . cmd_esc(($i['quien'] ?? '') !== '' ? (string) $i['quien'] : 'Sin asignar') . '</td>'
       . '<td class="m num"><span class="monto ' . ($tipo === 'gasto' ? 'neg' : 'pos') . '">' . ($tipo === 'gasto' ? '−' : '') . cmd_dinero((float) $i['monto']) . '</span>' . '</td><td>';
    if (!$auto) {
        echo '<div class="acc"><form method="post" onsubmit="return confirm(\'¿Mandar este movimiento a la papelera? Se puede restaurar.\')"><input type="hidden" name="accion" value="' . ($tipo === 'gasto' ? 'gasto_borrar' : 'ingreso_borrar') . '">' . $oculto
           . '<input type="hidden" name="id" value="' . cmd_esc((string) ($i['id'] ?? '')) . '"><button class="chip borra">Eliminar</button></form></div>';
    }
    echo '</td></tr>';
}
if (!$movs) echo '<tr><td colspan="7" class="vacio">Sin movimientos registrados en ' . cmd_esc(cmd_mes_txt($mes)) . '.</td></tr>';
else echo '<tr class="total"><td colspan="5">Resultado del mes</td><td class="m num">' . cmd_dinero($cobradoMes - $gastadoMes) . '</td><td></td></tr>';
?>
      </tbody>
    </table></div>
  </section>
<?php endif; ?>
</div>

<!-- ============================ PAPELERA ============================ -->
<div class="vista" data-vista="papelera">
  <div class="titulo-sec"><h2>Papelera</h2><span class="k">Lo eliminado no se borra: se guarda aquí, deja de contar y se puede restaurar.</span></div>
<?php
$restaurar = function (string $tipo, string $id) use ($oculto): string {
    return '<form method="post"><input type="hidden" name="accion" value="restaurar">' . $oculto
         . '<input type="hidden" name="tipo" value="' . cmd_esc($tipo) . '"><input type="hidden" name="id" value="' . cmd_esc($id) . '">'
         . '<button class="chip">Restaurar</button></form>';
};
$cuando = function (string $iso): string {
    try { $d = (new DateTime($iso))->setTimezone(new DateTimeZone('America/Mexico_City')); return 'eliminado el ' . cmd_f($d->format('Y-m-d')) . ' a las ' . $d->format('H:i'); }
    catch (Throwable $t) { return 'eliminado'; }
};
if (!$nBasura) echo '<div class="caja vacio">La papelera está vacía.</div>';
if ($basura['pedido']) {
    echo '<section class="caja"><h2>Pedidos · ' . count($basura['pedido']) . '</h2>';
    foreach ($basura['pedido'] as $o) {
        $k = cmd_key($o); $p = $papelera['pedido:' . $k] ?? [];
        echo '<div class="renglon"><div><b>' . cmd_esc(($o['nombre'] ?? '') ?: 'Sin nombre') . '</b>'
           . '<span class="peq">' . cmd_esc(implode(' · ', array_map($sinPrecio, (array) ($o['items'] ?? [])))) . '</span>'
           . '<span class="tipo">' . cmd_esc(trim(($o['folio'] ?? '') . ' ' . $cuando((string) ($p['at'] ?? '')) . (!empty($p['por']) ? ' por ' . $p['por'] : ''))) . '</span></div>'
           . '<div class="der"><span class="monto num">' . cmd_dinero((float) ($o['total'] ?? 0)) . '</span><div class="acc" style="justify-content:flex-end;margin-top:6px">' . $restaurar('pedido', $k) . '</div></div></div>';
    }
    echo '</section>';
}
if ($basura['evento']) {
    echo '<section class="caja"><h2>Cotizaciones de eventos · ' . count($basura['evento']) . '</h2>';
    foreach ($basura['evento'] as $ev) {
        $k = cmd_key($ev); $p = $papelera['evento:' . $k] ?? [];
        echo '<div class="renglon"><div><b>' . cmd_esc($ev['nombre'] ?? 'Sin nombre') . '</b>'
           . '<span class="peq">' . cmd_esc(implode(' · ', array_filter([(string) ($ev['evento'] ?? ''), !empty($ev['personas']) ? $ev['personas'] . ' personas' : '', (string) ($ev['fecha'] ?? '')], 'strlen'))) . '</span>'
           . '<span class="tipo">' . cmd_esc(trim(($ev['folio'] ?? '') . ' ' . $cuando((string) ($p['at'] ?? '')) . (!empty($p['por']) ? ' por ' . $p['por'] : ''))) . '</span></div>'
           . '<div class="der"><div class="acc" style="justify-content:flex-end">' . $restaurar('evento', $k) . '</div></div></div>';
    }
    echo '</section>';
}
foreach (['ingreso' => 'Ingresos', 'gasto' => 'Gastos'] as $tipo => $titulo) {
    if (!$basura[$tipo]) continue;
    echo '<section class="caja"><h2>' . $titulo . ' · ' . count($basura[$tipo]) . '</h2>';
    foreach ($basura[$tipo] as $i) {
        echo '<div class="renglon"><div><b>' . cmd_esc(($i['concepto'] ?? '') !== '' ? (string) $i['concepto'] : 'Cobro') . '</b>'
           . '<span class="peq">' . cmd_esc(implode(' · ', array_filter([cmd_f((string) ($i['fecha'] ?? ''), 'dia'), (string) ($i['cliente'] ?? ''), (string) ($i['quien'] ?? '')], 'strlen'))) . '</span>'
           . '<span class="tipo">' . cmd_esc($cuando((string) ($i['borrado'] ?? '')) . (!empty($i['borrado_por']) ? ' por ' . $i['borrado_por'] : '')) . '</span></div>'
           . '<div class="der"><span class="monto num ' . ($tipo === 'gasto' ? 'neg' : 'pos') . '">' . ($tipo === 'gasto' ? '−' : '') . cmd_dinero((float) ($i['monto'] ?? 0)) . '</span>'
           . '<div class="acc" style="justify-content:flex-end;margin-top:6px">' . $restaurar($tipo, (string) ($i['id'] ?? '')) . '</div></div></div>';
    }
    echo '</section>';
}
?>
</div>

<?php endif; ?>
<details class="caja panel">
  <summary>Accesos: crear vínculo para que alguien ponga su contraseña</summary>
  <form method="post" class="forma" style="max-width:720px">
    <input type="hidden" name="accion" value="vinculo"><?= $oculto ?>
    <label class="c"><span>Para quién</span><select name="para"><?php foreach ((array) ($c['admins'] ?? []) as $ad) echo '<option value="' . cmd_esc((string) $ad) . '">' . cmd_esc((string) $ad) . '</option>'; ?></select></label>
    <div><button class="boton">Crear vínculo</button></div>
  </form>
  <p class="peq" style="margin-top:10px">El vínculo aparece arriba para copiarlo o mandarlo por WhatsApp. Sirve <?= CMD_RESET_HORAS ?> horas y una sola vez; la contraseña que ponga será solo suya.</p>
</details>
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
<?php if ($detalle): ?>
<script>
(function () {
  var raiz = document.documentElement, bt = document.getElementById('tema');
  function rotulo() { bt.textContent = raiz.dataset.tema === 'claro' ? 'Oscuro' : 'Claro'; }
  bt.addEventListener('click', function () {
    raiz.dataset.tema = raiz.dataset.tema === 'claro' ? 'oscuro' : 'claro';
    try { localStorage.setItem('pt-tema', raiz.dataset.tema); } catch (e) {}
    rotulo();
  });
  rotulo();
  // Al volver al tablero se conserva lo que se estaba viendo.
  try { sessionStorage.setItem('pt-volver', '1'); } catch (e) {}
  document.getElementById('fMes').addEventListener('change', function () { if (this.value) location.href = './?mes=' + encodeURIComponent(this.value); });
})();
</script>
<?php else: ?>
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

  // Al abrir la comanda el filtro es SIEMPRE «Pagados». Lo que se estaba viendo solo se conserva al volver
  // de una acción propia (marcar un estado, registrar un cobro, cambiar de mes).
  var S = { vista: 'pedidos', estado: 'pagados', texto: '', mov: '' };
  try {
    if (sessionStorage.getItem('pt-volver') === '1') {
      var g = JSON.parse(sessionStorage.getItem('pt-comanda') || '{}');
      for (var k in S) if (typeof g[k] === 'string') S[k] = g[k];
    }
    sessionStorage.removeItem('pt-volver');
  } catch (e) {}
  function guarda() { try { sessionStorage.setItem('pt-comanda', JSON.stringify(S)); } catch (e) {} }
  function volvere() { try { sessionStorage.setItem('pt-volver', '1'); } catch (e) {} }
  document.addEventListener('submit', function (ev) { if (!ev.defaultPrevented) volvere(); });
  document.addEventListener('click', function (ev) { if (ev.target.closest('.titulo-sec a.chip')) volvere(); });

  var vistas = [].slice.call(document.querySelectorAll('.vista'));
  var tabs = [].slice.call(document.querySelectorAll('.tab'));
  function vista(v) {
    if (!vistas.some(function (el) { return el.dataset.vista === v; })) v = 'pedidos';
    S.vista = v;
    vistas.forEach(function (el) { el.hidden = el.dataset.vista !== v; });
    tabs.forEach(function (t) { t.setAttribute('aria-selected', String(t.dataset.vista === v)); });
    guarda(); kpis();
  }
  tabs.forEach(function (t) { t.addEventListener('click', function () { vista(t.dataset.vista); }); });

  var filas = [].slice.call(document.querySelectorAll('#filas tr[data-estado]'));
  var leads = [].slice.call(document.querySelectorAll('#listaLeads .lead'));
  var chips = [].slice.call(document.querySelectorAll('#fEstado .chip'));
  var ROTULO = {}; chips.forEach(function (c) { ROTULO[c.dataset.estado] = c.textContent; });
  // Qué pedidos entran en cada filtro. Pagado = pagado en línea o con su cobro completo ya registrado.
  function entra(tr, filtro) {
    var e = tr.dataset.estado, p = tr.dataset.pago;
    if (filtro === 'sinterminar') return tr.dataset.lead === '1';
    if (tr.dataset.lead === '1') return false;
    if (filtro === 'pagados') return tr.dataset.pagado === '1';

    if (filtro === 'activos') return e !== 'entregada';
    if (filtro === 'falta') return tr.dataset.falta === '1';
    return !filtro || e === filtro;
  }
  function pintar() {
    if (!ROTULO.hasOwnProperty(S.estado)) S.estado = 'pagados';
    var t = S.texto.trim().toLowerCase(), n = 0, enLeads = S.estado === 'eventos';
    var busca = function (el) { return !t || el.dataset.txt.indexOf(t) !== -1; };
    filas.forEach(function (tr) { var ok = !enLeads && entra(tr, S.estado) && busca(tr); tr.hidden = !ok; if (ok) n++; });
    var nl = 0;
    leads.forEach(function (l) { var ok = busca(l); l.hidden = !ok; if (ok) nl++; });
    $('tablaPedidos').hidden = enLeads; $('listaLeads').hidden = !enLeads;
    $('sinFilas').hidden = n > 0; $('sinLeads').hidden = nl > 0 || !leads.length;
    $('tituloPedidos').textContent = enLeads ? 'Cotizaciones de eventos · ' + nl : (S.estado === 'sinterminar' ? 'Leads sin pago · ' : 'Pedidos · ') + n;
    chips.forEach(function (c) {
      var f = c.dataset.estado;
      var cuantos = f === 'eventos' ? leads.filter(busca).length : filas.filter(function (tr) { return entra(tr, f) && busca(tr); }).length;
      c.textContent = ROTULO[f] + ' · ' + cuantos;
      c.setAttribute('aria-pressed', String(f === S.estado));
    });
    if ($('fTexto').value !== S.texto) $('fTexto').value = S.texto;
    guarda(); kpis();
  }
  function kpis() {
    [].forEach.call(document.querySelectorAll('#kpis [data-ver]'), function (b) {
      var v = b.dataset.ver, enPedidos = S.vista === 'pedidos';
      b.classList.toggle('activo', (enPedidos && (v === S.estado || (v === 'leads' && S.estado === 'eventos'))) || S.vista === v);
    });
  }
  chips.forEach(function (c) { c.addEventListener('click', function () { S.estado = c.dataset.estado; pintar(); }); });
  $('fTexto').addEventListener('input', function () { S.texto = this.value; pintar(); });
  $('kpis').addEventListener('click', function (ev) {
    var b = ev.target.closest('[data-ver]'); if (!b) return;
    var v = b.dataset.ver, a = null;
    if (v === 'dinero' || v === 'entregas') { vista(v); return; }
    if (v === 'porcobrar' || v === 'gasto') { vista('dinero'); a = $(v === 'gasto' ? 'nuevoGasto' : 'porRegistrar'); if (a) a.scrollIntoView({ block: 'start' }); return; }
    S.texto = ''; S.estado = v === 'leads' ? 'eventos' : v;
    vista('pedidos'); pintar();
    $('secPedidos').scrollIntoView({ block: 'start' });
  });
  // "Registrar cobro" en un pedido abre Dinero justo en su renglón.
  document.addEventListener('click', function (ev) {
    var a = ev.target.closest('[data-cobrar]'); if (!a) return;
    ev.preventDefault(); vista('dinero');
    var f = $('cobro-' + a.dataset.cobrar);
    if (f) { f.scrollIntoView({ block: 'center' }); var i = f.querySelector('[name=monto]'); if (i) i.focus({ preventScroll: true }); }
  });
  // Movimientos: todos, solo ingresos o solo gastos.
  var movChips = [].slice.call(document.querySelectorAll('#fMov .chip'));
  function pintarMovs() {
    [].forEach.call(document.querySelectorAll('#movs tr[data-tipo]'), function (tr) { tr.hidden = !!S.mov && tr.dataset.tipo !== S.mov; });
    movChips.forEach(function (c) { c.setAttribute('aria-pressed', String(c.dataset.tipo === S.mov)); });
    guarda();
  }
  movChips.forEach(function (c) { c.addEventListener('click', function () { S.mov = c.dataset.tipo; pintarMovs(); }); });
  pintarMovs();
  // ---------- Entregas: horarios y mapa ----------
  var rutas = [].slice.call(document.querySelectorAll('.ruta'));
  var diaChips = [].slice.call(document.querySelectorAll('#fDia .chip'));
  var mapa = null, capa = null, marcando = null, dia = $('fDia').dataset.defecto, diaRot = '';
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
    $('tituloRuta').textContent = 'Horarios · ' + (diaRot ? diaRot + ' · ' : '') + n + (n === 1 ? ' entrega' : ' entregas');
    $('sinRuta').hidden = n > 0 || !rutas.length;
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
  diaChips.forEach(function (c) { c.addEventListener('click', function () { dia = c.dataset.dia; diaRot = ''; marcar(null); pintarRuta(true); }); });
  // Desde el calendario: tocar un día (o un renglón de la agenda) abre Entregas en esa fecha.
  function irA(el) { dia = el.dataset.ir; diaRot = el.dataset.rot || ''; marcar(null); vista('entregas'); pintarRuta(true); window.scrollTo(0, 0); }
  document.addEventListener('click', function (ev) { var el = ev.target.closest('[data-ir]'); if (el) irA(el); });
  document.addEventListener('keydown', function (ev) {
    if ((ev.key === 'Enter' || ev.key === ' ') && ev.target.matches && ev.target.matches('[data-ir]')) { ev.preventDefault(); irA(ev.target); }
  });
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

  $('fMes').addEventListener('change', function () { if (this.value) { volvere(); location.href = './?mes=' + encodeURIComponent(this.value); } });
  // Clic en una orden (fuera de sus botones y campos) abre su ficha.
  $('filas').addEventListener('click', function (ev) {
    if (ev.target.closest('a, button, input, select, textarea, summary, label, form, details')) return;
    var tr = ev.target.closest('tr[data-ficha]');
    if (tr) { volvere(); location.href = tr.dataset.ficha; }
  });
  vista(S.vista); pintar();
})();
</script>
<?php endif; ?>
</body></html>
