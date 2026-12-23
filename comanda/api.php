<?php
// Puente de la comanda — API con llave para los agentes de David (PATO, TOD) y la integración de WhatsApp.
// La comanda web es para personas; este puente es para que un agente lea un pedido y le anote lo que el
// cliente dijo por WhatsApp (quién recibe, dirección, indicaciones, tarjeta, hora), cambie su estado o
// registre un pedido cerrado por chat. Lo que escribe es EXACTAMENTE lo mismo que guarda la comanda web
// (mismos archivos en ../data/, mismas funciones de lib.php): no hay un segundo registro que sincronizar.
//
// Llave: cabecera  X-Comanda-Llave: <llave>  (o Authorization: Bearer <llave>). En config.php ('puentes')
// solo vive la huella SHA-256 de cada llave, que no sirve para entrar; la llave nunca está en el repo.
// También registra gastos (tickets de compra), sin editar ni borrar los que ya existen.
// Contrato completo: comanda/LEEME.md, sección «Puente».
declare(strict_types=1);
require __DIR__ . '/lib.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, private, max-age=0');
header('X-Robots-Tag: noindex, nofollow, noarchive');
header('X-Content-Type-Options: nosniff');

function api_out(int $code, array $d): void {
    http_response_code($code);
    echo json_encode($d, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

if (cmd_throttled()) api_out(429, ['ok' => false, 'error' => 'Demasiados intentos. Espera unos minutos.']);
$llave = trim((string) ($_SERVER['HTTP_X_COMANDA_LLAVE'] ?? ''));
if ($llave === '' && preg_match('/\ABearer\s+(\S+)\z/i', (string) ($_SERVER['HTTP_AUTHORIZATION'] ?? ($_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '')), $m) === 1) $llave = $m[1];
$actor = cmd_puente_actor($llave);
if ($actor === null) {
    cmd_fail();
    api_out(401, ['ok' => false, 'error' => 'Llave inválida.']);
}
$por = 'puente:' . $actor;
$ruta = (string) ($_GET['r'] ?? 'ping');
$metodo = (string) ($_SERVER['REQUEST_METHOD'] ?? 'GET');
$in = [];
if ($metodo === 'POST') {
    $in = json_decode((string) file_get_contents('php://input'), true);
    if (!is_array($in)) api_out(400, ['ok' => false, 'error' => 'El cuerpo debe ser JSON.']);
}
$bitacora = function (string $que, string $ref, bool $ok) use ($por, $ruta): void {
    cmd_boot();
    @file_put_contents(CMD_DATA . '/puente.log', date('c') . ' ' . $por . ' ' . $ruta . ' ' . $que . ' ' . $ref . ' ' . ($ok ? 'ok' : 'falla') . "\n", FILE_APPEND | LOCK_EX);
};

// Lo que está en la papelera no existe para el puente.
$papelera = cmd_papelera();
$orders = array_values(array_filter(cmd_jsonl(CMD_ORDERS), function ($o) use ($papelera) { return !isset($papelera['pedido:' . cmd_key($o)]); }));
// Un pedido se nombra por su clave (key) o por su folio.
$buscar = function (array $d) use ($orders): ?array {
    $key = (string) ($d['key'] ?? ''); $folio = (string) ($d['folio'] ?? '');
    if ($key === '' && $folio === '') return null;
    foreach ($orders as $o) {
        if (($key !== '' && cmd_key($o) === $key) || ($folio !== '' && (string) ($o['folio'] ?? '') === $folio)) return $o;
    }
    return null;
};

if ($ruta === 'ping') {
    api_out(200, ['ok' => true, 'actor' => $actor, 'hora' => date('c'), 'pedidos' => count($orders)]);
}

if ($ruta === 'ventas_mes' && $metodo === 'GET') {
    $mes = (string) ($_GET['mes'] ?? date('Y-m'));
    if (!preg_match('/^[0-9]{4}-(0[1-9]|1[0-2])$/D', $mes)) api_out(400, ['ok' => false, 'error' => 'Mes no valido']);
    api_out(200, ['ok' => true] + cmd_ventas_mes(cmd_jsonl(CMD_ORDERS), $mes, cmd_entregas(), cmd_uniones()));
}

if ($ruta === 'pedidos' && $metodo === 'GET') {
    // ?q=texto (nombre, WhatsApp, folio, producto, zona) · ?estado=nueva|confirmada|entregada · ?desde=AAAA-MM-DD · ?limite=50
    $estados = cmd_estados(); $entregas = cmd_entregas();
    $q = cmd_minus(trim((string) ($_GET['q'] ?? '')));
    $estado = (string) ($_GET['estado'] ?? '');
    $desde = (string) ($_GET['desde'] ?? '');
    $limite = max(1, min(200, (int) ($_GET['limite'] ?? 50)));
    $out = [];
    foreach (array_reverse($orders) as $o) {
        if ($desde !== '' && substr((string) ($o['at'] ?? ''), 0, 10) < $desde) continue;
        $v = cmd_pedido_vista($o, $estados, $entregas);
        if ($estado !== '' && $v['estado'] !== $estado) continue;
        if ($q !== '') {
            $texto = cmd_minus(implode(' ', [$v['nombre'], $v['whatsapp'], $v['folio'], $v['zona'], implode(' ', $v['items']), $v['entrega']['destinatario']]));
            if (strpos($texto, $q) === false && strpos(preg_replace('/\D+/', '', $texto), preg_replace('/\D+/', '', $q) ?: "\0") === false) continue;
        }
        $out[] = $v;
        if (count($out) >= $limite) break;
    }
    api_out(200, ['ok' => true, 'pedidos' => $out]);
}

if ($ruta === 'pedido' && $metodo === 'GET') {
    $o = $buscar($_GET);
    if ($o === null) api_out(404, ['ok' => false, 'error' => 'No hay un pedido con esa clave o folio.']);
    api_out(200, ['ok' => true, 'pedido' => cmd_pedido_vista($o, cmd_estados(), cmd_entregas())]);
}

if ($ruta === 'entrega' && $metodo === 'POST') {
    // Anota en el pedido lo que dijo el cliente. Solo cambia los campos que vienen.
    $o = $buscar($in);
    if ($o === null) api_out(404, ['ok' => false, 'error' => 'No hay un pedido con esa clave o folio.']);
    $campos = array_intersect_key($in, array_flip(['hora', 'hasta', 'direccion', 'destinatario', 'tarjeta', 'indicaciones', 'lat', 'lng', 'pago_declarado']));
    if (!$campos) api_out(400, ['ok' => false, 'error' => 'No viene ningún campo que guardar.']);
    foreach ($campos as $k => $v) if (!is_scalar($v)) api_out(400, ['ok' => false, 'error' => 'El campo ' . $k . ' debe ser texto o número.']);
    $ok = cmd_entrega_set(cmd_key($o), $campos, $por);
    $bitacora('entrega', cmd_key($o), $ok);
    if (!$ok) api_out(400, ['ok' => false, 'error' => 'No se guardó: revisa la hora (HH:MM, 24 h) y las coordenadas.']);
    api_out(200, ['ok' => true, 'pedido' => cmd_pedido_vista($o, cmd_estados(), cmd_entregas())]);
}

if ($ruta === 'estado' && $metodo === 'POST') {
    $o = $buscar($in);
    if ($o === null) api_out(404, ['ok' => false, 'error' => 'No hay un pedido con esa clave o folio.']);
    $estado = (string) ($in['estado'] ?? '');
    if (!in_array($estado, ['nueva', 'confirmada', 'entregada'], true)) api_out(400, ['ok' => false, 'error' => 'Estado inválido: nueva, confirmada o entregada.']);
    cmd_set_estado(cmd_key($o), $estado, $por);
    $bitacora('estado:' . $estado, cmd_key($o), true);
    api_out(200, ['ok' => true, 'pedido' => cmd_pedido_vista($o, cmd_estados(), cmd_entregas())]);
}

if ($ruta === 'pedido' && $metodo === 'POST') {
    // Pedido cerrado por WhatsApp. 'idem' (opcional) evita duplicarlo si el agente reintenta.
    $items = [];
    foreach ((array) ($in['items'] ?? []) as $it) {
        $it = is_scalar($it) ? cmd_corta(strip_tags(trim((string) $it)), 120) : '';
        if ($it !== '') $items[] = $it;
    }
    $nombre = is_scalar($in['nombre'] ?? null) ? cmd_corta(strip_tags(trim((string) $in['nombre'])), 120) : '';
    if (!$items || $nombre === '') api_out(400, ['ok' => false, 'error' => 'Faltan el nombre o los productos (items).']);
    $idem = is_scalar($in['idem'] ?? null) ? cmd_corta(preg_replace('/[^A-Za-z0-9._:-]/', '', (string) $in['idem']), 80) : '';
    if ($idem !== '') {
        foreach ($orders as $o) {
            if (($o['idem'] ?? '') === $idem) api_out(200, ['ok' => true, 'duplicado' => true, 'pedido' => cmd_pedido_vista($o, cmd_estados(), cmd_entregas())]);
        }
    }
    $txt = function (string $k, int $n) use ($in): string { return is_scalar($in[$k] ?? null) ? cmd_corta(strip_tags(trim((string) $in[$k])), $n) : ''; };
    $iso = cmd_fecha_iso(['fecha_iso' => $txt('fecha', 60)]);
    $rec = ['at' => date('c'), 'nombre' => $nombre, 'whatsapp' => $txt('whatsapp', 40), 'zona' => $txt('zona', 80),
            'fecha' => $iso !== null ? cmd_fecha_larga($iso) : $txt('fecha', 60),
            'total' => is_numeric($in['total'] ?? null) ? (float) $in['total'] : 0, 'items' => $items, 'notas' => $txt('notas', 600),
            'origen' => 'WhatsApp (' . $actor . ')'];
    if ($iso !== null) $rec['fecha_iso'] = $iso;
    if ($idem !== '') $rec['idem'] = $idem;
    $json = json_encode($rec, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    @mkdir(dirname(CMD_ORDERS), 0755, true);
    $ok = $json !== false && @file_put_contents(CMD_ORDERS, $json . PHP_EOL, FILE_APPEND | LOCK_EX) !== false;
    if ($ok && !empty($in['confirmado'])) cmd_set_estado(cmd_key($rec), 'confirmada', $por);
    $campos = array_filter(array_intersect_key($in, array_flip(['hora', 'hasta', 'direccion', 'destinatario', 'tarjeta', 'indicaciones'])), 'is_scalar');
    if ($ok && $campos) cmd_entrega_set(cmd_key($rec), $campos, $por);
    $bitacora('pedido_nuevo', cmd_key($rec), $ok);
    if (!$ok) api_out(500, ['ok' => false, 'error' => 'No se pudo guardar el pedido.']);
    api_out(201, ['ok' => true, 'pedido' => cmd_pedido_vista($rec, cmd_estados(), cmd_entregas())]);
}

if ($ruta === 'unir' && $metodo === 'POST') {
    // Une pagos a una orden principal: {key|folio: principal, unir: [folios de pagos]}; unir: [] la deshace.
    // En la comanda se ve UNA orden con la suma de sus pagos. No borra ni mueve dinero: cada pago sigue entrando
    // a Dinero una sola vez con su registro original.
    $o = $buscar($in);
    if ($o === null) api_out(404, ['ok' => false, 'error' => 'No hay una orden principal con esa clave o folio.']);
    $folios = array_values(array_unique(array_map('strval', array_filter((array) ($in['unir'] ?? []), 'is_scalar'))));
    $uniones = cmd_uniones(); $inv = cmd_uniones_inversa($uniones); $kp = cmd_key($o);
    if (in_array((string) ($o['folio'] ?? ''), array_keys($inv), true)) api_out(400, ['ok' => false, 'error' => 'Esa orden ya está unida a otra: usa la principal.']);
    foreach ($folios as $f) {
        $x = null; foreach ($orders as $c) if ((string) ($c['folio'] ?? '') === $f) { $x = $c; break; }
        if ($x === null) api_out(404, ['ok' => false, 'error' => 'No existe el folio ' . $f . '.']);
        if (cmd_key($x) === $kp) api_out(400, ['ok' => false, 'error' => 'Una orden no se une a sí misma.']);
        if (isset($uniones[cmd_key($x)])) api_out(400, ['ok' => false, 'error' => $f . ' ya es principal de otras uniones.']);
        if (isset($inv[$f]) && $inv[$f] !== $kp) api_out(400, ['ok' => false, 'error' => $f . ' ya está unido a otra orden.']);
    }
    $ok = cmd_union_set($kp, $folios, $por);
    $bitacora('unir', $kp, $ok);
    if (!$ok) api_out(400, ['ok' => false, 'error' => 'No se guardó la unión (revisa los folios PT-AAMMDD-XXXXXXXX).']);
    api_out(200, ['ok' => true, 'pedido' => cmd_pedido_vista($o, cmd_estados(), cmd_entregas())]);
}

if ($ruta === 'gasto' && $metodo === 'POST') {
    // Gasto de un ticket de compra. Campos: fecha (AAAA-MM-DD), monto, categoria, forma, quien, concepto, nota,
    // tienda, idem. Mismas reglas que el formulario de Dinero; no edita ni borra gastos ya registrados.
    $campos = array_intersect_key($in, array_flip(['fecha', 'monto', 'categoria', 'forma', 'quien', 'concepto', 'nota', 'tienda', 'idem']));
    foreach ($campos as $k => $v) if (!is_scalar($v)) api_out(400, ['ok' => false, 'error' => 'El campo ' . $k . ' debe ser texto o número.']);
    $error = cmd_gasto_add($campos, $por);
    $bitacora('gasto', (string) ($campos['idem'] ?? ''), $error === '' || $error === 'duplicado');
    if ($error === 'duplicado') api_out(200, ['ok' => true, 'duplicado' => true]);
    if ($error !== '') api_out(400, ['ok' => false, 'error' => $error,
        'categorias' => array_keys(CMD_CATEGORIAS), 'formas' => array_keys(CMD_FORMAS), 'quien' => cmd_tenedores()]);
    api_out(201, ['ok' => true]);
}

if ($ruta === 'gasto_corregir' && $metodo === 'POST') {
    // Corrige un gasto que registró el puente, por su idem (quién pagó, forma, categoría, fecha, monto, textos).
    $campos = array_intersect_key($in, array_flip(['quien', 'forma', 'categoria', 'fecha', 'monto', 'concepto', 'nota', 'tienda']));
    foreach ($campos as $k => $v) if (!is_scalar($v)) api_out(400, ['ok' => false, 'error' => 'El campo ' . $k . ' debe ser texto o número.']);
    if (!$campos) api_out(400, ['ok' => false, 'error' => 'No viene ningún campo que corregir.']);
    $idem = is_scalar($in['idem'] ?? null) ? (string) $in['idem'] : '';
    $error = cmd_gasto_corregir($idem, $campos, $por);
    $bitacora('gasto_corregir', $idem, $error === '');
    if ($error !== '') api_out($error === 'No hay un gasto del puente con ese idem.' ? 404 : 400, ['ok' => false, 'error' => $error]);
    api_out(200, ['ok' => true]);
}

if ($ruta === 'gastos' && $metodo === 'GET') {
    // ?desde=AAAA-MM-DD · ?hasta=AAAA-MM-DD (sin los que están en la papelera)
    $desde = (string) ($_GET['desde'] ?? ''); $hasta = (string) ($_GET['hasta'] ?? '');
    $out = array_values(array_filter(cmd_gastos(), function ($g) use ($desde, $hasta) {
        $f = (string) ($g['fecha'] ?? '');
        return ($desde === '' || $f >= $desde) && ($hasta === '' || $f <= $hasta);
    }));
    api_out(200, ['ok' => true, 'gastos' => $out, 'total' => round(array_sum(array_map(function ($g) { return (float) ($g['monto'] ?? 0); }, $out)), 2)]);
}

api_out(404, ['ok' => false, 'error' => 'Ruta desconocida. Rutas: ping, pedidos, pedido, entrega, estado, gasto, gasto_corregir, gastos.']);
