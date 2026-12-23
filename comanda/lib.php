<?php
// Comanda de Picando Tabla — núcleo (magic-link + lectura de pedidos/eventos).
// Adaptado del patrón probado del Panel de Fundador (Fanatia/Patológicos).
// Sin DB: pedidos en ../data/orders.jsonl y ../data/eventos.jsonl (los escribe order.php / evento.php);
// las cuentas y el estado de cada orden viven en comanda/data/ (gitignored, negado por .htaccess).
declare(strict_types=1);

date_default_timezone_set('America/Mexico_City');

// IMPORTANTE (2026-07-24): el estado de la comanda vive junto a los pedidos, en ../data/comanda/.
// El deploy por FTP SINCRONIZA la carpeta comanda/ y borra lo que no esta en el repo: cuando los
// datos vivian en comanda/data/ cada publicacion tiraba la contrasena y los estados de los pedidos.
// ../data/ sobrevive a los deploys (ahi ya vivian orders.jsonl y eventos.jsonl sin perderse).
const CMD_DATA   = __DIR__ . '/../data/comanda';
const CMD_ESTADO = __DIR__ . '/../data/comanda/estado.json';
const CMD_VIEJO  = __DIR__ . '/data';   // ruta anterior: solo para migrar lo que quede
const CMD_ORDERS  = __DIR__ . '/../data/orders.jsonl';
const CMD_EVENTOS = __DIR__ . '/../data/eventos.jsonl';

function cmd_cfg(): array {
    static $c = null;
    if ($c === null) $c = require __DIR__ . '/config.php';
    return $c;
}

function cmd_boot(): void {
    if (!is_dir(CMD_DATA)) {
        @mkdir(CMD_DATA, 0750, true);
        // Migracion de un solo paso desde la ruta vieja (si el deploy no la borro antes).
        foreach (['clave.txt', 'estado.json', 'accesos.log'] as $f) {
            if (is_file(CMD_VIEJO . '/' . $f) && !is_file(CMD_DATA . '/' . $f)) {
                @copy(CMD_VIEJO . '/' . $f, CMD_DATA . '/' . $f);
            }
        }
    }
    $h = CMD_DATA . '/.htaccess';
    if (!is_file($h)) @file_put_contents($h, "Require all denied\nDeny from all\n");
}

function cmd_session(): void {
    if (session_status() !== PHP_SESSION_ACTIVE) {
        @session_set_cookie_params(['lifetime' => 0, 'path' => '/comanda', 'secure' => true, 'httponly' => true, 'samesite' => 'Lax']);
        @session_start();
    }
}

// ---------- login con contraseña (una clave compartida por las cuentas de la allowlist) ----------
// La clave NUNCA vive en el repo (es público): su hash se guarda en comanda/data/clave.txt (runtime,
// denegado por web + gitignored). Si existe ../secrets/comanda-clave.txt en el server, ese hash MANDA
// (vía de rotación manual). El bootstrap (primer set) solo funciona mientras no exista ningún hash.
const CMD_CLAVE = __DIR__ . '/../data/comanda/clave.txt';

function cmd_is_allowed(string $email): bool {
    $email = strtolower(trim($email));
    return in_array($email, array_map('strtolower', cmd_cfg()['admins'] ?? []), true);
}
function cmd_pass_hash(): ?string {
    $ov = __DIR__ . '/../secrets/comanda-clave.txt';
    foreach ([$ov, CMD_CLAVE] as $f) {
        if (is_file($f)) {
            $h = trim((string) @file_get_contents($f));
            if ($h !== '') return $h;
        }
    }
    return cmd_pass_extra()[0] ?? null;
}
// Claves adicionales (David 2026-09-24: acceso propio sin cambiar la de Jessica). Solo hashes bcrypt, uno por línea,
// en picandotabla-private/comanda-claves.txt (fuera de public_html y del repo; lo coloca el instalador de un solo uso).
function cmd_pass_extra(): array {
    require_once __DIR__ . '/../pago/lib.php';
    $root = ptpg_private_root();
    $f = $root === false ? '' : $root . DIRECTORY_SEPARATOR . 'comanda-claves.txt';
    if ($f === '' || !is_file($f)) return [];
    $out = [];
    foreach (file($f, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $ln) {
        $ln = trim($ln);
        if (preg_match('/\A\$2y\$\d{2}\$[.\/A-Za-z0-9]{53}\z/', $ln) === 1) $out[] = $ln;
    }
    return $out;
}
function cmd_pass_set(string $raw): bool {
    if (strlen($raw) < 8) return false;
    cmd_boot();
    return @file_put_contents(CMD_CLAVE, password_hash($raw, PASSWORD_BCRYPT) . "\n", LOCK_EX) !== false;
}
function cmd_pass_check(string $raw, string $email = ''): bool {
    // Contraseña propia de ese correo (la que se pone con el vínculo de «restaurar»), si tiene una.
    $propia = $email !== '' ? (cmd_claves()[strtolower(trim($email))] ?? null) : null;
    if (is_string($propia) && password_verify($raw, $propia)) return true;
    foreach (array_unique(array_filter(array_merge([cmd_pass_hash()], cmd_pass_extra()))) as $h) {
        if (password_verify($raw, $h)) return true;
    }
    return false;
}

// Freno anti fuerza bruta POR IP (antes era global: un solo cliente equivocandose dejaba fuera
// a las dos duenas del negocio — paso el 2026-07-24 durante las pruebas). Se pausa esa IP tras
// 8 fallos en 10 min; el tope global es un respaldo muy alto contra un ataque distribuido.
function cmd_ip(): string {
    $ip = (string) ($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0');
    return substr(hash('sha256', $ip), 0, 12);   // no guardamos la IP en claro
}
function cmd_fallos(): array {
    $f = CMD_DATA . '/fallos.log';
    if (!is_file($f)) return [];
    $out = [];
    $corte = time() - 600;
    foreach (file($f, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $ln) {
        $p = explode(' ', $ln, 2);
        if ((int) $p[0] > $corte) $out[] = ['t' => (int) $p[0], 'ip' => $p[1] ?? ''];
    }
    return $out;
}
function cmd_throttled(): bool {
    $f = cmd_fallos();
    if (count($f) > 40) return true;                 // respaldo global
    $yo = cmd_ip();
    $n = 0;
    foreach ($f as $x) if ($x['ip'] === $yo) $n++;
    return $n > 8;
}
function cmd_fail(): void {
    cmd_boot();
    // Reescribimos solo lo vigente: el archivo no crece para siempre.
    $lines = array_map(function ($x) { return $x['t'] . ' ' . $x['ip']; }, cmd_fallos());
    $lines[] = time() . ' ' . cmd_ip();
    @file_put_contents(CMD_DATA . '/fallos.log', implode("\n", $lines) . "\n", LOCK_EX);
    usleep(400000);
}

function cmd_login(string $email): void {
    cmd_session();
    @session_regenerate_id(true);
    $_SESSION['cmd_email'] = strtolower(trim($email));
    cmd_boot();
    @file_put_contents(CMD_DATA . '/accesos.log', date('c') . ' login ' . strtolower(trim($email)) . "\n", FILE_APPEND | LOCK_EX);
}
function cmd_current(): ?string {
    cmd_session();
    $e = $_SESSION['cmd_email'] ?? '';
    return ($e && cmd_is_allowed($e)) ? $e : null;
}
function cmd_logout(): void { cmd_session(); $_SESSION = []; @session_destroy(); }

// Manda un texto por Telegram al chat asociado al correo ('default' = chat_id de secrets/telegram.json).
function cmd_send_telegram(string $email, string $text): bool {
    $f = __DIR__ . '/../secrets/telegram.json';
    if (!is_file($f)) return false;
    $s = json_decode((string) @file_get_contents($f), true);
    if (!is_array($s) || empty($s['bot_token'])) return false;
    $map = cmd_cfg()['telegram'] ?? [];
    $chat = $map[strtolower(trim($email))] ?? null;
    if ($chat === 'default') $chat = $s['chat_id'] ?? null;
    if (!$chat) return false;
    $url = 'https://api.telegram.org/bot' . $s['bot_token'] . '/sendMessage';
    $post = http_build_query(['chat_id' => (string) $chat, 'text' => substr($text, 0, 4090), 'disable_web_page_preview' => 'true']);
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $post, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 15]);
        curl_exec($ch);
        $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        return $code >= 200 && $code < 300;
    }
    $ctx = stream_context_create(['http' => ['method' => 'POST', 'header' => 'Content-Type: application/x-www-form-urlencoded', 'content' => $post, 'timeout' => 15]]);
    return @file_get_contents($url, false, $ctx) !== false;
}

function cmd_csrf(): string {
    cmd_session();
    if (empty($_SESSION['cmd_csrf'])) $_SESSION['cmd_csrf'] = bin2hex(random_bytes(16));
    return $_SESSION['cmd_csrf'];
}
function cmd_csrf_ok(?string $t): bool {
    cmd_session();
    return !empty($_SESSION['cmd_csrf']) && is_string($t) && hash_equals($_SESSION['cmd_csrf'], $t);
}

// ---------- pedidos + eventos + estado ----------
function cmd_jsonl(string $file): array {
    if (!is_file($file)) return [];
    $out = [];
    foreach (file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
        $r = json_decode($line, true);
        if (is_array($r)) $out[] = $r;
    }
    return $out;
}
// Clave estable de una orden: timestamp + nombre (suficiente para marcar estado sin DB).
function cmd_key(array $r): string { return substr(hash('sha256', ($r['at'] ?? '') . '|' . ($r['nombre'] ?? '')), 0, 16); }

function cmd_estados(): array {
    if (!is_file(CMD_ESTADO)) return [];
    $d = json_decode((string) @file_get_contents(CMD_ESTADO), true);
    return is_array($d) ? $d : [];
}
function cmd_set_estado(string $key, string $estado, string $por): void {
    cmd_boot();
    $all = cmd_estados();
    if ($estado === 'nueva') unset($all[$key]);
    else $all[$key] = ['estado' => $estado, 'por' => $por, 'at' => date('c')];
    @file_put_contents(CMD_ESTADO, json_encode($all, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT), LOCK_EX);
}

function cmd_esc(?string $s): string { return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8'); }

// Estado efectivo de una orden ('atendida' legado = 'confirmada').
function cmd_estado_de(array $estados, string $key): string {
    $e = $estados[$key]['estado'] ?? 'nueva';
    return $e === 'atendida' ? 'confirmada' : $e;
}

// Pedidos CONFIRMADOS y no entregados: la lista de compras de la semana.
// Un pago declarado permite preparar el pedido sin inventar un movimiento de caja.
function cmd_clase_pago(?array $pago, array $en, float $manual): string {
    $estado = $pago['estado'] ?? '';
    if ($estado === 'reembolsado') return 'reembolsado';
    if ($estado === 'pagado' || $manual > 0 || !empty($en['pago_declarado'])) return 'orden';
    return 'lead';
}
function cmd_manual_total(string $key): float {
    static $totales = null;
    if ($totales === null) {
        $totales = [];
        foreach (cmd_ingresos_manuales() as $i) {
            $k = $i['pedido'] ?? '';
            $totales[$k] = ($totales[$k] ?? 0) + (float) ($i['monto'] ?? 0);
        }
    }
    return $totales[$key] ?? 0.0;
}
// Ventas por fecha de alta, independientes de la lista operativa y del estado de entrega.
function cmd_ventas_mes(array $orders, string $mes, array $entregas, array $uniones): array {
    $mx = new DateTimeZone('America/Mexico_City');
    $inv = cmd_uniones_inversa($uniones);
    $grupos = [];
    foreach ($orders as $o) {
        $k = cmd_key($o);
        $principal = $inv[$o['folio'] ?? ''] ?? $k;
        $grupos[$principal][$k] = $o;
    }
    $centavos = 0; $ventas = 0;
    foreach ($grupos as $k => $grupo) {
        $base = $grupo[$k] ?? null;
        $fecha = $base['at'] ?? '';
        $manual = 0.0; $pagos = 0.0; $declarado = false; $pagado = false;
        foreach ($grupo as $id => $o) {
            $p = cmd_pago($o);
            if (($p['estado'] ?? '') === 'reembolsado') {
                if ($id === $k) continue 2;
                continue;
            }
            $manual += cmd_manual_total((string) $id);
            $declarado = $declarado || !empty($entregas[$id]['pago_declarado']);
            if (($p['estado'] ?? '') === 'pagado') {
                $pagado = true;
                $pagos += (float) ($p['cobro'] ?? $o['total'] ?? 0);
            }
            if (!$base && (!$fecha || ($o['at'] ?? '') < $fecha)) $fecha = $o['at'] ?? '';
        }
        if (!$fecha || (!$pagado && !$declarado && $manual <= 0)) continue;
        try { $periodo = (new DateTimeImmutable($fecha, $mx))->setTimezone($mx)->format('Y-m'); }
        catch (Throwable $e) { continue; }
        if ($periodo !== $mes) continue;
        $importe = max((float) ($base['total'] ?? 0), $pagos);
        if (!$base) $importe += $manual;
        if ($importe <= 0) continue;
        $centavos += (int) round($importe * 100);
        $ventas++;
    }
    return ['mes' => $mes, 'vendido' => $centavos / 100, 'ventas' => $ventas];
}

function cmd_confirmados(): array {
    $entregas = cmd_entregas();
    $uniones = cmd_uniones();
    $inv = cmd_uniones_inversa($uniones);
    $papelera = cmd_papelera();
    $estados = cmd_estados();
    $out = [];
    foreach (cmd_jsonl(CMD_ORDERS) as $o) {
        $k = cmd_key($o);
        if (isset($papelera['pedido:' . $k]) || isset($inv[$o['folio'] ?? ''])) continue;
        if (cmd_estado_de($estados, $k) === 'confirmada' && cmd_clase_pago(cmd_pago_unido($o, cmd_pago($o), $uniones), $entregas[$k] ?? [], cmd_manual_total($k)) === 'orden') $out[] = $o;
    }
    return $out;
}

// Pedido pagado en línea (pago/lib.php): el pedido privado con el estado del pago, por folio.
// null = el pedido no pasó por Mercado Pago (WhatsApp, manual).
function cmd_pago(array $o): ?array {
    $folio = (string) ($o['folio'] ?? '');
    // 'pago_libre' = la liga de monto libre de /pagar/ (presupuestos de WhatsApp): también pasa por Mercado Pago.
    if (!in_array($o['origen'] ?? '', ['pago_en_linea', 'pago_libre'], true) || preg_match('/\APT-\d{6}-[A-F0-9]{8}\z/', $folio) !== 1) return null;
    require_once __DIR__ . '/../pago/lib.php';
    return ptpg_leer_pedido($folio) ?? ['estado' => 'creado'];
}

// Etiqueta del pago para la tarjeta de la comanda: [clase css, texto].
function cmd_pago_pill(array $pago): array {
    $cobro = '$' . number_format((float) ($pago['cobro'] ?? 0), 0);
    $n = (int) ($pago['pagos'] ?? 1);
    $cobro .= $n > 1 ? ' (' . $n . ' pagos)' : '';
    switch ($pago['estado'] ?? 'creado') {
        case 'pagado':
            return ($pago['tipo'] ?? '') === 'anticipo'
                ? ['p-pagado', '💳 Anticipo pagado ' . $cobro . ' · resta $' . number_format((float) $pago['total'] - (float) $pago['cobro'], 0)]
                : ['p-pagado', '💳 Pagado ' . $cobro];
        case 'pendiente':   return ['p-confirmada', '⏳ Pago en proceso (OXXO/transferencia)'];
        case 'reembolsado': return ['p-sinpago', '↩ Reembolsado'];
        default:            return ['p-sinpago', 'Sin pagar · no completó el pago'];
    }
}

// Botón directo al WhatsApp del cliente: normaliza a 52XXXXXXXXXX y arma el wa.me con el mensaje listo.
function cmd_wa_link(array $o, ?array $pago = null): ?string {
    $tel = preg_replace('/\D+/', '', (string) ($o['whatsapp'] ?? ''));
    if (strlen($tel) === 10) $tel = '52' . $tel;
    if (strlen($tel) < 12) return null;
    $nom = trim((string) ($o['nombre'] ?? ''));
    $hola = '¡Hola' . ($nom !== '' ? ' ' . $nom : '') . '! Soy Jessica de Picando Tabla 🧀 ';
    $para = (($o['fecha'] ?? '') !== '' ? ' para el ' . $o['fecha'] : '');
    if ($pago !== null && ($pago['estado'] ?? '') === 'pagado') {
        $msg = $hola . 'Recibimos tu pago del pedido ' . ($o['folio'] ?? '') . $para . '. Te confirmo tu entrega: ¿a qué hora te queda mejor? ¡Gracias!';
    } elseif ($pago !== null) {
        $msg = $hola . 'Vi que tu pedido' . $para . ' se quedó sin pagar. ¿Te ayudo a completarlo? También puedes pagar por transferencia.';
    } else {
        $msg = $hola . 'Recibimos tu pedido por $' . number_format((float) ($o['total'] ?? 0), 0) . $para
             . '. Te comparto los datos para la transferencia y con eso queda apartada tu fecha. ¡Gracias!';
    }
    return 'https://wa.me/' . $tel . '?text=' . rawurlencode($msg);
}

// Próximo jueves (día de compras: víspera de las entregas de viernes/sábado).
function cmd_dia_compras(): DateTime {
    $d = new DateTime('thursday this week');
    if ($d < new DateTime('today')) $d->modify('+7 days');
    return $d;
}

// Texto en minúsculas / recortado sin partir acentos (mbstring no está en todos los PHP).
function cmd_minus(string $s): string {
    return function_exists('mb_strtolower') ? mb_strtolower($s, 'UTF-8')
        : strtr(strtolower($s), ['Á' => 'á', 'É' => 'é', 'Í' => 'í', 'Ó' => 'ó', 'Ú' => 'ú', 'Ñ' => 'ñ', 'Ü' => 'ü']);
}
function cmd_corta(string $s, int $n): string {
    if (function_exists('mb_substr')) return mb_substr($s, 0, $n, 'UTF-8');
    return preg_match('/\A.{0,' . $n . '}/us', $s, $m) === 1 ? $m[0] : substr($s, 0, $n);
}

// ---------- fechas de entrega (para el calendario) ----------
// La fecha de un pedido es texto libre ("viernes 18 de diciembre", "18/12", "2026-12-18", "viernes 31").
// Devuelve AAAA-MM-DD o null si no se entiende. Manda el dato exacto cuando existe: fecha_iso (registro
// manual) o la fecha del pedido privado de Mercado Pago.
function cmd_fecha_iso(array $o, ?array $pago = null): ?string {
    $valida = function ($s): bool {
        return is_string($s) && preg_match('/\A(\d{4})-(\d{2})-(\d{2})\z/', $s, $m) === 1 && checkdate((int) $m[2], (int) $m[3], (int) $m[1]);
    };
    foreach ([$o['fecha_iso'] ?? null, $pago['fecha'] ?? null] as $c) if ($valida($c)) return $c;
    $t = cmd_minus(trim((string) ($o['fecha'] ?? '')));
    if ($t === '') return null;
    try { $ref = new DateTimeImmutable(substr((string) ($o['at'] ?? ''), 0, 10) ?: 'today'); }
    catch (Throwable $e) { $ref = new DateTimeImmutable('today'); }
    $MES = ['ene' => 1, 'feb' => 2, 'mar' => 3, 'abr' => 4, 'may' => 5, 'jun' => 6, 'jul' => 7, 'ago' => 8, 'sep' => 9, 'set' => 9, 'oct' => 10, 'nov' => 11, 'dic' => 12];
    $y = null; $mo = null; $d = null;
    if (preg_match('/(\d{4})-(\d{1,2})-(\d{1,2})/', $t, $m)) {
        $y = (int) $m[1]; $mo = (int) $m[2]; $d = (int) $m[3];
    } elseif (preg_match('~(?<!\d)(\d{1,2})[/.](\d{1,2})(?:[/.](\d{2,4}))?(?!\d)~', $t, $m)) {
        $d = (int) $m[1]; $mo = (int) $m[2];
        if (!empty($m[3])) $y = (int) $m[3] + ((int) $m[3] < 100 ? 2000 : 0);
    } elseif (preg_match('/(?<!\d)(\d{1,2})\s*(?:de\s+)?(ene|feb|mar|abr|may|jun|jul|ago|sep|set|oct|nov|dic)[a-z]*\.?(?:\s*(?:de\s+|del\s+)?(\d{4}))?/u', $t, $m)) {
        $d = (int) $m[1]; $mo = $MES[$m[2]];
        if (!empty($m[3])) $y = (int) $m[3];
    } elseif (preg_match('/(?<![\w$])(\d{1,2})(?![\w:])/u', $t, $m)) {
        // Solo el número del día ("viernes 31"): el mes del pedido, o el siguiente si ese día ya pasó.
        $d = (int) $m[1]; $mo = (int) $ref->format('n'); $y = (int) $ref->format('Y');
        if ($d < (int) $ref->format('j')) { $mo++; if ($mo > 12) { $mo = 1; $y++; } }
    } else {
        // Solo el día de la semana ("el sábado"): el primero a partir del pedido.
        $SEM = ['lun' => 'monday', 'mar' => 'tuesday', 'mié' => 'wednesday', 'mie' => 'wednesday', 'jue' => 'thursday', 'vie' => 'friday', 'sáb' => 'saturday', 'sab' => 'saturday', 'dom' => 'sunday'];
        if (preg_match('/(lun|mar|mi[ée]|jue|vie|s[áa]b|dom)/u', $t, $m)) {
            $sig = $ref->modify($SEM[$m[1]] . ' this week');
            if ($sig < $ref) $sig = $sig->modify('+7 days');
            return $sig->format('Y-m-d');
        }
        return null;
    }
    if ($y === null) {
        $y = (int) $ref->format('Y');
        // Sin año: si la fecha quedó más de un mes atrás del pedido, es del año siguiente (pedido de dic para ene).
        if (checkdate($mo, $d, $y) && new DateTimeImmutable(sprintf('%04d-%02d-%02d', $y, $mo, $d)) < $ref->modify('-31 days')) $y++;
    }
    return checkdate($mo, $d, $y) ? sprintf('%04d-%02d-%02d', $y, $mo, $d) : null;
}

// ---------- registro de ingresos ----------
// El registro empieza con las ventas de diciembre de 2026 (David, 2026-12-13): lo anterior no se captura.
// Dos fuentes: (1) AUTOMÁTICO, los pagos aprobados de Mercado Pago (se derivan del pedido privado, no se
// guardan dos veces); (2) MANUAL, los cobros que se capturan aquí (transferencia, efectivo…), que viven en
// ../data/comanda/ingresos.json — junto a los pedidos, donde el deploy no borra.
const CMD_INGRESOS = __DIR__ . '/../data/comanda/ingresos.json';
const CMD_INGRESOS_DESDE = '2026-12-01';
const CMD_FORMAS = ['transferencia' => 'Transferencia', 'efectivo' => 'Efectivo', 'mercado_pago' => 'Mercado Pago',
                    'tarjeta' => 'Tarjeta o terminal', 'otro' => 'Otro'];

// $borrados = true devuelve solo lo que está en la papelera.
function cmd_ingresos_manuales(bool $borrados = false): array {
    if (!is_file(CMD_INGRESOS)) return [];
    $d = json_decode((string) @file_get_contents(CMD_INGRESOS), true);
    return is_array($d) ? array_values(array_filter($d, function ($r) use ($borrados) { return is_array($r) && !empty($r['borrado']) === $borrados; })) : [];
}

// Lee-modifica-escribe un JSON con candado: dos personas capturando a la vez no se pisan.
function cmd_json_editar(string $file, callable $fn): bool {
    cmd_boot();
    $h = @fopen($file, 'c+');
    if (!is_resource($h)) return false;
    flock($h, LOCK_EX);
    try {
        $actual = json_decode((string) stream_get_contents($h), true);
        $json = json_encode($fn(is_array($actual) ? $actual : []), JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_INVALID_UTF8_SUBSTITUTE);
        if ($json === false) return false;
        ftruncate($h, 0); rewind($h);
        return fwrite($h, $json . "\n") !== false;
    } finally {
        fflush($h); flock($h, LOCK_UN); fclose($h);
    }
}
function cmd_ingresos_editar(callable $fn): bool {
    return cmd_json_editar(CMD_INGRESOS, function (array $all) use ($fn) { return array_values($fn(array_values(array_filter($all, 'is_array')))); });
}

// Alta de un cobro. Devuelve '' si quedó registrado o el motivo por el que no.
function cmd_ingreso_add(array $in, string $por): string {
    $fecha = (string) ($in['fecha'] ?? '');
    if (preg_match('/\A(\d{4})-(\d{2})-(\d{2})\z/', $fecha, $m) !== 1 || !checkdate((int) $m[2], (int) $m[3], (int) $m[1])) return 'Elige la fecha del cobro.';
    if ($fecha < CMD_INGRESOS_DESDE) return 'El registro de ingresos empieza el 1 de diciembre de 2026.';
    if ($fecha > date('Y-m-d')) return 'La fecha del cobro no puede ser futura.';
    $monto = is_numeric($in['monto'] ?? null) ? round((float) $in['monto'], 2) : 0.0;
    if ($monto <= 0 || $monto > 1000000) return 'Escribe el monto cobrado.';
    $forma = (string) ($in['forma'] ?? '');
    if (!isset(CMD_FORMAS[$forma])) return 'Elige la forma de pago.';
    $quien = (string) ($in['quien'] ?? '');
    if (!in_array($quien, cmd_tenedores(), true)) return 'Elige quién recibió el dinero.';
    $txt = function ($k, $n) use ($in) { return cmd_corta(strip_tags(trim((string) ($in[$k] ?? ''))), $n); };
    $pedido = (string) ($in['pedido'] ?? '');
    $rec = [
        'id' => bin2hex(random_bytes(6)), 'fecha' => $fecha, 'monto' => $monto, 'forma' => $forma,
        'concepto' => $txt('concepto', 160), 'cliente' => $txt('cliente', 120), 'folio' => $txt('folio', 24),
        'pedido' => preg_match('/\A[a-f0-9]{16}\z/', $pedido) === 1 ? $pedido : '',
        'nota' => $txt('nota', 200), 'quien' => $quien, 'por' => $por, 'at' => date('c'),
    ];
    if ($rec['concepto'] === '' && $rec['cliente'] === '') return 'Escribe el concepto o el cliente.';
    return cmd_ingresos_editar(function (array $all) use ($rec) { $all[] = $rec; return $all; }) ? '' : 'No se pudo guardar. Inténtalo de nuevo.';
}

// Eliminar NO borra: marca el movimiento como borrado (papelera) y se puede restaurar.
function cmd_mov_papelera(string $file, string $id, bool $dentro, string $por): void {
    if (preg_match('/\A[a-f0-9]{12}\z/', $id) !== 1) return;
    cmd_json_editar($file, function (array $all) use ($id, $dentro, $por) {
        foreach ($all as $k => $r) {
            if (!is_array($r) || ($r['id'] ?? '') !== $id) continue;
            if ($dentro) { $all[$k]['borrado'] = date('c'); $all[$k]['borrado_por'] = $por; }
            else unset($all[$k]['borrado'], $all[$k]['borrado_por']);
        }
        return array_values($all);
    });
}
function cmd_ingreso_del(string $id, string $por = ''): void { cmd_mov_papelera(CMD_INGRESOS, $id, true, $por); }
function cmd_ingreso_restaurar(string $id): void { cmd_mov_papelera(CMD_INGRESOS, $id, false, ''); }

// Ingreso automático de un pedido pagado por Mercado Pago (null si no aplica o es anterior al registro).
// El monto es lo que pagó el cliente: la comisión de Mercado Pago se descuenta aparte, no aquí.
function cmd_ingreso_auto(array $o, ?array $pago): ?array {
    if ($pago === null || ($pago['estado'] ?? '') !== 'pagado') return null;
    $cuando = (string) ($pago['pagado_en'] ?? ($o['at'] ?? ''));
    try { $fecha = (new DateTime($cuando))->setTimezone(new DateTimeZone('America/Mexico_City'))->format('Y-m-d'); }
    catch (Throwable $e) { return null; }
    if ($fecha < CMD_INGRESOS_DESDE) return null;
    $primero = preg_replace('/\s*\(\$[\d,\.]+\)\s*$/', '', (string) (((array) ($o['items'] ?? []))[0] ?? 'Pedido'));
    return [
        'id' => 'mp-' . ($o['folio'] ?? ''), 'fecha' => $fecha, 'monto' => (float) ($pago['cobro'] ?? 0), 'forma' => 'mercado_pago',
        'concepto' => (($pago['tipo'] ?? '') === 'anticipo' ? 'Anticipo · ' : '') . $primero, 'cliente' => (string) ($o['nombre'] ?? ''),
        'folio' => (string) ($o['folio'] ?? ''), 'pedido' => cmd_key($o), 'nota' => '', 'quien' => CMD_MP, 'por' => 'Mercado Pago', 'auto' => true,
    ];
}

// ---------- pagos unidos en una sola orden ----------
// A veces un cliente paga UNA orden en varias ligas de /pagar/ (cada una crea su propio registro). «Unir» deja una
// orden principal y le cuelga esos pagos: en la comanda se ve UNA sola orden con la suma de sus pagos; el dinero
// de cada pago sigue entrando a Dinero por su cuenta (una sola vez) y nada se borra. Vive en uniones.json:
// clave de la orden principal => [folios de los pagos que se le unen].
const CMD_UNIONES = __DIR__ . '/../data/comanda/uniones.json';

function cmd_uniones(): array {
    if (!is_file(CMD_UNIONES)) return [];
    $d = json_decode((string) @file_get_contents(CMD_UNIONES), true);
    return is_array($d) ? $d : [];
}
// folio de un pago unido => clave de la orden principal
function cmd_uniones_inversa(array $uniones): array {
    $inv = [];
    foreach ($uniones as $principal => $folios) foreach ((array) $folios as $f) $inv[(string) $f] = (string) $principal;
    return $inv;
}
function cmd_union_set(string $principal, array $folios, string $por): bool {
    if (preg_match('/\A[a-f0-9]{16}\z/', $principal) !== 1) return false;
    $folios = array_values(array_unique(array_filter(array_map('strval', $folios), function ($f) { return preg_match('/\APT-\d{6}-[A-F0-9]{8}\z/', $f) === 1; })));
    return cmd_json_editar(CMD_UNIONES, function (array $all) use ($principal, $folios) {
        if ($folios) $all[$principal] = $folios; else unset($all[$principal]);
        return $all;
    });
}
// Pago de la orden principal = suma de sus propios pagos hechos y los que se le unieron. Solo para mostrar:
// el ingreso y la comisión de cada pago se cuentan con su registro original, no con éste.
function cmd_pago_unido(array $o, ?array $propio, ?array $uniones = null): ?array {
    $folios = ($uniones ?? cmd_uniones())[cmd_key($o)] ?? [];
    if (!$folios) return $propio;
    require_once __DIR__ . '/../pago/lib.php';
    $partes = ($propio !== null && ($propio['estado'] ?? '') === 'pagado') ? [$propio] : [];
    foreach ((array) $folios as $f) {
        $p = ptpg_leer_pedido((string) $f);
        if (is_array($p) && ($p['estado'] ?? '') === 'pagado') $partes[] = $p;
    }
    if (!$partes) return $propio;
    $cobro = 0.0; $neto = 0.0; $comi = 0.0; $netoOk = true; $ultimo = '';
    foreach ($partes as $p) {
        $cobro += (float) ($p['cobro'] ?? 0); $comi += is_numeric($p['comision'] ?? null) ? (float) $p['comision'] : 0.0;
        if (is_numeric($p['neto'] ?? null)) $neto += (float) $p['neto']; else $netoOk = false;
        if ((string) ($p['pagado_en'] ?? '') > $ultimo) $ultimo = (string) $p['pagado_en'];
    }
    $total = (float) ($o['total'] ?? 0);
    return ['estado' => 'pagado', 'tipo' => $cobro + 0.5 >= $total ? 'total' : 'anticipo', 'total' => $total, 'cobro' => round($cobro, 2),
            'neto' => $netoOk ? round($neto, 2) : null, 'comision' => round($comi, 2), 'pagado_en' => $ultimo,
            'metodo' => (string) ($partes[0]['metodo'] ?? ''), 'pagos' => count($partes)];
}

// ---------- entregas: horario y punto en el mapa ----------
// Por pedido (clave cmd_key): hora y ventana de entrega, dirección o referencia y el punto marcado en el mapa.
// Vive en ../data/comanda/entregas.json. La hora REAL de entrega no se captura aquí: es el momento en que
// el pedido se marca "entregada" (estado.json), y contra eso se mide la puntualidad.
const CMD_ENTREGAS = __DIR__ . '/../data/comanda/entregas.json';

function cmd_entregas(): array {
    if (!is_file(CMD_ENTREGAS)) return [];
    $d = json_decode((string) @file_get_contents(CMD_ENTREGAS), true);
    return is_array($d) ? $d : [];
}

// Guarda solo los campos que llegan (hora, hasta, direccion, lat+lng); lo demás del pedido se conserva.
function cmd_entrega_set(string $key, array $in, string $por): bool {
    if (preg_match('/\A[a-f0-9]{16}\z/', $key) !== 1) return false;
    $cambio = [];
    if (isset($in['pago_declarado'])) {
        if (!in_array((string) $in['pago_declarado'], ['0', '1'], true)) return false;
        $cambio['pago_declarado'] = (bool) $in['pago_declarado'];
        $cambio['pago_declarado_por'] = $por;
        $cambio['pago_declarado_at'] = date('c');
    }
    foreach (['hora', 'hasta'] as $k) {
        if (!array_key_exists($k, $in)) continue;
        $v = trim((string) $in[$k]);
        if ($v !== '' && preg_match('/\A([01]\d|2[0-3]):[0-5]\d\z/', $v) !== 1) return false;
        $cambio[$k] = $v;
    }
    // Texto libre del pedido: dirección, quién recibe, mensaje de la tarjeta e indicaciones para armarlo.
    foreach (['direccion' => 200, 'destinatario' => 120, 'tarjeta' => 800, 'indicaciones' => 800] as $k => $largo) {
        if (array_key_exists($k, $in)) $cambio[$k] = cmd_corta(trim(strip_tags(str_replace("\r", '', (string) $in[$k]))), $largo);
    }
    if (array_key_exists('lat', $in) && array_key_exists('lng', $in) && (string) $in['lat'] !== '' && (string) $in['lng'] !== '') {
        if (!is_numeric($in['lat']) || !is_numeric($in['lng'])) return false;
        $lat = round((float) $in['lat'], 6); $lng = round((float) $in['lng'], 6);
        if ($lat < -90 || $lat > 90 || $lng < -180 || $lng > 180) return false;
        $cambio['lat'] = $lat; $cambio['lng'] = $lng;
    }
    if (!empty($in['quitar_punto'])) { $cambio['lat'] = null; $cambio['lng'] = null; }
    if (!$cambio) return true;
    return cmd_json_editar(CMD_ENTREGAS, function (array $all) use ($key, $cambio, $por) {
        $r = array_merge(is_array($all[$key] ?? null) ? $all[$key] : [], $cambio, ['por' => $por, 'at' => date('c')]);
        if (($r['lat'] ?? null) === null) unset($r['lat'], $r['lng']);
        $all[$key] = $r;
        return $all;
    });
}

// ---------- dinero: quién lo tiene, gastos y cortes de caja ----------
// Cada ingreso dice quién RECIBIÓ el dinero y cada gasto quién lo PAGÓ. Con eso la comanda sabe cuánto
// dinero del negocio tiene cada quien. Un CORTE DE CAJA fija el saldo de una persona a una fecha
// ("al 13 de diciembre David tiene $3,000"): a partir de ahí solo cuentan los movimientos posteriores.
const CMD_GASTOS = __DIR__ . '/../data/comanda/gastos.json';
const CMD_CAJA   = __DIR__ . '/../data/comanda/caja.json';
const CMD_MP = 'Mercado Pago';   // la cuenta de Mercado Pago: ahí caen solos los pagos en línea
const CMD_CATEGORIAS = ['insumos' => 'Insumos (quesos, carnes, fruta)', 'empaque' => 'Empaque y tablas', 'envios' => 'Mensajería y envíos',
                        'vinos' => 'Vinos y bebidas', 'publicidad' => 'Publicidad', 'comisiones' => 'Comisiones y bancos',
                        'equipo' => 'Equipo y utensilios', 'otros' => 'Otros'];

// Personas que guardan dinero del negocio (config 'cajas'); los tenedores suman la cuenta de Mercado Pago.
function cmd_personas(): array {
    $p = array_values(array_filter(array_map('strval', (array) (cmd_cfg()['cajas'] ?? [])), 'strlen'));
    return $p ?: ['David', 'Jessica'];
}
function cmd_tenedores(): array { return array_merge(cmd_personas(), [CMD_MP]); }
// Nombre de quien tiene la sesión (config 'personas': correo => nombre); '' si no está mapeado.
function cmd_quien_soy(string $email): string {
    $n = (string) ((cmd_cfg()['personas'] ?? [])[strtolower(trim($email))] ?? '');
    return in_array($n, cmd_personas(), true) ? $n : '';
}

function cmd_gastos(bool $borrados = false): array {
    if (!is_file(CMD_GASTOS)) return [];
    $d = json_decode((string) @file_get_contents(CMD_GASTOS), true);
    return is_array($d) ? array_values(array_filter($d, function ($r) use ($borrados) { return is_array($r) && !empty($r['borrado']) === $borrados; })) : [];
}

// Alta de un gasto. Devuelve '' si quedó registrado o el motivo por el que no.
function cmd_gasto_add(array $in, string $por): string {
    $fecha = (string) ($in['fecha'] ?? '');
    if (preg_match('/\A(\d{4})-(\d{2})-(\d{2})\z/', $fecha, $m) !== 1 || !checkdate((int) $m[2], (int) $m[3], (int) $m[1])) return 'Elige la fecha del gasto.';
    if ($fecha < CMD_INGRESOS_DESDE) return 'El registro empieza el 1 de diciembre de 2026.';
    if ($fecha > date('Y-m-d')) return 'La fecha del gasto no puede ser futura.';
    $monto = is_numeric($in['monto'] ?? null) ? round((float) $in['monto'], 2) : 0.0;
    if ($monto <= 0 || $monto > 1000000) return 'Escribe el monto del gasto.';
    $cat = (string) ($in['categoria'] ?? '');
    if (!isset(CMD_CATEGORIAS[$cat])) return 'Elige la categoría.';
    $forma = (string) ($in['forma'] ?? '');
    if (!isset(CMD_FORMAS[$forma])) return 'Elige la forma de pago.';
    $quien = (string) ($in['quien'] ?? '');
    if (!in_array($quien, cmd_tenedores(), true)) return 'Elige quién pagó.';
    $txt = function ($k, $n) use ($in) { return cmd_corta(strip_tags(trim((string) ($in[$k] ?? ''))), $n); };
    if ($txt('concepto', 160) === '') return 'Escribe en qué se gastó.';
    // IVA incluido en el monto (lo que dice el ticket; 16 % = monto − monto / 1.16). Vacío = sin IVA.
    $iva = trim((string) ($in['iva'] ?? ''));
    if ($iva !== '' && (!is_numeric($iva) || (float) $iva < 0 || (float) $iva >= $monto)) return 'El IVA debe ser menor que el monto.';
    $rec = ['id' => bin2hex(random_bytes(6)), 'fecha' => $fecha, 'monto' => $monto, 'categoria' => $cat, 'forma' => $forma,
            'concepto' => $txt('concepto', 160), 'nota' => $txt('nota', 200), 'quien' => $quien, 'por' => $por, 'at' => date('c')];
    if ($iva !== '' && (float) $iva > 0) $rec['iva'] = round((float) $iva, 2);
    // Desde el puente: 'tienda' del ticket e 'idem' (la misma compra no se registra dos veces si el agente reintenta).
    if ($txt('tienda', 80) !== '') $rec['tienda'] = $txt('tienda', 80);
    $idem = preg_replace('/[^A-Za-z0-9._:-]/', '', $txt('idem', 80));
    if ($idem !== '') $rec['idem'] = $idem;
    $repetido = false;
    $ok = cmd_json_editar(CMD_GASTOS, function (array $all) use ($rec, $idem, &$repetido) {
        $all = array_values(array_filter($all, 'is_array'));
        foreach ($all as $g) if ($idem !== '' && ($g['idem'] ?? '') === $idem) { $repetido = true; return $all; }
        $all[] = $rec;
        return $all;
    });
    if ($repetido) return 'duplicado';
    return $ok ? '' : 'No se pudo guardar. Inténtalo de nuevo.';
}

// Corrige un gasto que registró el PUENTE (lo identifica su 'idem'). Los capturados a mano en la comanda no se
// tocan por esta vía. Solo cambia los campos que vienen y los valida como el alta. Devuelve '' o el motivo.
function cmd_gasto_corregir(string $idem, array $in, string $por): string {
    if ($idem === '') return 'Falta el idem del gasto.';
    $error = 'No hay un gasto del puente con ese idem.';
    cmd_json_editar(CMD_GASTOS, function (array $all) use ($idem, $in, $por, &$error) {
        foreach ($all as $k => $g) {
            if (!is_array($g) || ($g['idem'] ?? '') !== $idem || strpos((string) ($g['por'] ?? ''), 'puente:') !== 0) continue;
            $n = $g;
            if (array_key_exists('quien', $in)) { if (!in_array((string) $in['quien'], cmd_tenedores(), true)) { $error = 'Quién pagó no es válido.'; return $all; } $n['quien'] = (string) $in['quien']; }
            if (array_key_exists('forma', $in)) { if (!isset(CMD_FORMAS[(string) $in['forma']])) { $error = 'Forma de pago no válida.'; return $all; } $n['forma'] = (string) $in['forma']; }
            if (array_key_exists('categoria', $in)) { if (!isset(CMD_CATEGORIAS[(string) $in['categoria']])) { $error = 'Categoría no válida.'; return $all; } $n['categoria'] = (string) $in['categoria']; }
            if (array_key_exists('fecha', $in)) {
                $f = (string) $in['fecha'];
                if (preg_match('/\A(\d{4})-(\d{2})-(\d{2})\z/', $f, $m) !== 1 || !checkdate((int) $m[2], (int) $m[3], (int) $m[1]) || $f < CMD_INGRESOS_DESDE || $f > date('Y-m-d')) { $error = 'Fecha no válida.'; return $all; }
                $n['fecha'] = $f;
            }
            if (array_key_exists('monto', $in)) { $v = is_numeric($in['monto']) ? round((float) $in['monto'], 2) : 0.0; if ($v <= 0 || $v > 1000000) { $error = 'Monto no válido.'; return $all; } $n['monto'] = $v; }
            if (array_key_exists('iva', $in)) {
                $v = trim((string) $in['iva']);
                if ($v !== '' && (!is_numeric($v) || (float) $v < 0 || (float) $v >= (float) $n['monto'])) { $error = 'El IVA debe ser menor que el monto.'; return $all; }
                if ($v === '' || (float) $v == 0.0) unset($n['iva']); else $n['iva'] = round((float) $v, 2);
            }
            foreach (['concepto' => 160, 'nota' => 200, 'tienda' => 80] as $c => $largo) if (array_key_exists($c, $in)) $n[$c] = cmd_corta(strip_tags(trim((string) $in[$c])), $largo);
            $n['corregido'] = date('c'); $n['corregido_por'] = $por;
            $all[$k] = $n; $error = '';
            return $all;
        }
        return $all;
    });
    return $error;
}

function cmd_gasto_del(string $id, string $por = ''): void { cmd_mov_papelera(CMD_GASTOS, $id, true, $por); }
function cmd_gasto_restaurar(string $id): void { cmd_mov_papelera(CMD_GASTOS, $id, false, ''); }

function cmd_cortes(): array {
    if (!is_file(CMD_CAJA)) return [];
    $d = json_decode((string) @file_get_contents(CMD_CAJA), true);
    return is_array($d) ? $d : [];
}

// Corte de caja: "a esta fecha, esta persona tiene tanto". Devuelve '' o el motivo por el que no se guardó.
function cmd_corte_set(string $quien, $monto, string $fecha, string $por): string {
    if (!in_array($quien, cmd_tenedores(), true)) return 'Elige de quién es el corte.';
    if (!is_numeric($monto) || (float) $monto < 0 || (float) $monto > 10000000) return 'Escribe cuánto dinero tiene.';
    if (preg_match('/\A(\d{4})-(\d{2})-(\d{2})\z/', $fecha, $m) !== 1 || !checkdate((int) $m[2], (int) $m[3], (int) $m[1])) return 'Elige la fecha del corte.';
    if ($fecha > date('Y-m-d')) return 'La fecha del corte no puede ser futura.';
    $rec = ['monto' => round((float) $monto, 2), 'fecha' => $fecha, 'por' => $por, 'at' => date('c')];
    return cmd_json_editar(CMD_CAJA, function (array $all) use ($quien, $rec) { $all[$quien] = $rec; return $all; }) ? '' : 'No se pudo guardar. Inténtalo de nuevo.';
}

// Saldo de cada tenedor: su corte (o 0) + lo que recibió − lo que pagó DESPUÉS del corte.
// Un movimiento cuenta si su fecha es posterior a la del corte, o del mismo día pero capturado después.
function cmd_saldos(array $ingresos, array $gastos): array {
    $cortes = cmd_cortes();
    $out = [];
    foreach (cmd_tenedores() as $q) {
        $c = is_array($cortes[$q] ?? null) ? $cortes[$q] : null;
        $out[$q] = ['corte' => $c, 'entro' => 0.0, 'salio' => 0.0, 'saldo' => $c ? (float) ($c['monto'] ?? 0) : 0.0];
    }
    $cuenta = function (array $mov, ?array $c): bool {
        if ($c === null) return true;
        $f = (string) ($mov['fecha'] ?? '');
        return $f > (string) $c['fecha'] || ($f === (string) $c['fecha'] && (string) ($mov['at'] ?? '') > (string) ($c['at'] ?? ''));
    };
    foreach ([['entro', $ingresos, 1], ['salio', $gastos, -1]] as $par) {
        foreach ($par[1] as $mov) {
            $q = (string) ($mov['quien'] ?? '');
            if (!isset($out[$q]) || !$cuenta($mov, $out[$q]['corte'])) continue;
            $out[$q][$par[0]] += (float) ($mov['monto'] ?? 0);
            $out[$q]['saldo'] += $par[2] * (float) ($mov['monto'] ?? 0);
        }
    }
    return $out;
}

// ---------- leads de eventos (cotizaciones) ----------
// Cada solicitud de evento es un lead: nueva → cotizada (con monto) → ganada o perdida.
const CMD_LEADS = __DIR__ . '/../data/comanda/leads.json';
const CMD_LEAD_ESTADOS = ['nueva' => 'Nueva', 'cotizada' => 'Cotizada', 'ganada' => 'Ganada', 'perdida' => 'Perdida'];

function cmd_leads(): array {
    if (!is_file(CMD_LEADS)) return [];
    $d = json_decode((string) @file_get_contents(CMD_LEADS), true);
    return is_array($d) ? $d : [];
}

function cmd_lead_set(string $key, array $in, string $por): bool {
    if (preg_match('/\A[a-f0-9]{16}\z/', $key) !== 1) return false;
    $estado = (string) ($in['estado'] ?? '');
    if (!isset(CMD_LEAD_ESTADOS[$estado])) return false;
    $monto = trim((string) ($in['monto'] ?? ''));
    if ($monto !== '' && (!is_numeric($monto) || (float) $monto < 0 || (float) $monto > 10000000)) return false;
    $rec = ['estado' => $estado, 'monto' => $monto === '' ? null : round((float) $monto, 2),
            'nota' => cmd_corta(strip_tags(trim((string) ($in['nota'] ?? ''))), 200), 'por' => $por, 'at' => date('c')];
    return cmd_json_editar(CMD_LEADS, function (array $all) use ($key, $rec) { $all[$key] = $rec; return $all; });
}

// WhatsApp directo al contacto de una solicitud de evento.
function cmd_wa_evento(array $ev): ?string {
    $tel = preg_replace('/\D+/', '', (string) ($ev['telefono'] ?? ''));
    if (strlen($tel) === 10) $tel = '52' . $tel;
    if (strlen($tel) < 12) return null;
    $nom = trim((string) ($ev['nombre'] ?? ''));
    $que = trim((string) ($ev['evento'] ?? ''));
    $msg = '¡Hola' . ($nom !== '' ? ' ' . $nom : '') . '! Te escribimos de Picando Tabla 🧀 por tu solicitud'
         . ($que !== '' ? ' para tu ' . cmd_minus($que) : ' de evento') . '. ';
    return 'https://wa.me/' . $tel . '?text=' . rawurlencode($msg);
}

// ---------- papelera de pedidos y cotizaciones ----------
// Los pedidos (orders.jsonl) y las solicitudes de eventos (eventos.jsonl) los escribe el sitio: la comanda
// nunca los borra. "Eliminar" los anota aquí ("pedido:<clave>" / "evento:<clave>") y dejan de verse y de
// contar en todo el tablero; "Restaurar" quita la anotación y vuelven tal cual estaban.
const CMD_PAPELERA = __DIR__ . '/../data/comanda/papelera.json';

function cmd_papelera(): array {
    if (!is_file(CMD_PAPELERA)) return [];
    $d = json_decode((string) @file_get_contents(CMD_PAPELERA), true);
    return is_array($d) ? $d : [];
}

function cmd_papelera_set(string $tipo, string $key, bool $dentro, string $por): bool {
    if (!in_array($tipo, ['pedido', 'evento'], true) || preg_match('/\A[a-f0-9]{16}\z/', $key) !== 1) return false;
    return cmd_json_editar(CMD_PAPELERA, function (array $all) use ($tipo, $key, $dentro, $por) {
        if ($dentro) $all[$tipo . ':' . $key] = ['por' => $por, 'at' => date('c')];
        else unset($all[$tipo . ':' . $key]);
        return $all;
    });
}

// ---------- reconciliación con Mercado Pago ----------
// El sitio marca un pedido como pagado cuando llega el aviso de Mercado Pago (webhook) o cuando el cliente
// vuelve a la página de gracias. Si ninguna de las dos cosas pasa, el pedido se queda "sin pagar" aunque el
// dinero sí entró (12-dic-2026: PT-261213-37875F33, segunda tabla de la misma clienta, pago aprobado).
// Por eso la comanda no confía solo en el aviso: ella misma le pregunta a Mercado Pago.
const CMD_VERIFICADO = __DIR__ . '/../data/comanda/verificado.json';

// Busca en Mercado Pago el mejor pago de un folio y lo procesa por el mismo camino que el aviso
// (ptpg_procesar_pago: verifica el monto, marca el pedido y manda los avisos una sola vez).
// Devuelve el estado final del pedido, 'nada' si Mercado Pago no tiene pagos de ese folio, o 'error'.
function cmd_verificar_pago(string $folio): string {
    require_once __DIR__ . '/../pago/lib.php';
    if (preg_match(PTPG_FOLIO_RE, $folio) !== 1 || !ptpg_activo()) return 'error';
    list($status, $r) = ptpg_mp('GET', '/v1/payments/search?external_reference=' . rawurlencode($folio));
    if ($status < 200 || $status >= 300 || !is_array($r)) return 'error';
    $orden = ['pagado' => 4, 'reembolsado' => 3, 'pendiente' => 2, 'rechazado' => 1];
    $mejor = null; $rango = 0;
    foreach ((array) ($r['results'] ?? []) as $p) {
        if (!is_array($p) || (string) ($p['external_reference'] ?? '') !== $folio) continue;
        $e = $orden[ptpg_estado_mp((string) ($p['status'] ?? ''))] ?? 0;
        if ($e > $rango) { $rango = $e; $mejor = $p; }
    }
    if ($mejor === null) return 'nada';
    $res = ptpg_procesar_pago((string) $mejor['id']);
    return (string) ($res['pedido']['estado'] ?? 'error');
}

// Revisa los pedidos en línea que el sitio tiene sin pagar y devuelve los folios que resultaron pagados.
// Automática (al abrir la comanda): solo pedidos recientes, cada folio a lo más cada 15 minutos (cada 6 horas
// pasadas 48 h), pocos por carga y con tope de tiempo, para no frenar la comanda. $forzar ignora esas pausas.
function cmd_reconciliar(array $orders, bool $forzar = false, int $max = 3, int $dias = 10): array {
    require_once __DIR__ . '/../pago/lib.php';
    if (!ptpg_activo()) return [];
    $vistos = is_file(CMD_VERIFICADO) ? json_decode((string) @file_get_contents(CMD_VERIFICADO), true) : [];
    if (!is_array($vistos)) $vistos = [];
    $papelera = cmd_papelera();
    $ahora = time(); $inicio = microtime(true);
    $pagados = []; $revisados = [];
    foreach ($orders as $o) {
        $folio = (string) ($o['folio'] ?? '');
        if (!in_array($o['origen'] ?? '', ['pago_en_linea', 'pago_libre'], true) || preg_match(PTPG_FOLIO_RE, $folio) !== 1) continue;
        if (isset($papelera['pedido:' . cmd_key($o)])) continue;
        $edad = $ahora - (int) (strtotime((string) ($o['at'] ?? '')) ?: 0);
        if ($edad > $dias * 86400) continue;
        if (in_array((string) (ptpg_leer_pedido($folio)['estado'] ?? 'creado'), ['pagado', 'reembolsado'], true)) continue;
        if (!$forzar && $ahora - (int) ($vistos[$folio] ?? 0) < ($edad < 172800 ? 900 : 21600)) continue;
        if (count($revisados) >= $max || microtime(true) - $inicio > 8) break;
        $estado = cmd_verificar_pago($folio);
        if ($estado !== 'error') $revisados[$folio] = $ahora;
        if ($estado === 'pagado') $pagados[] = $folio;
    }
    if ($revisados) {
        cmd_json_editar(CMD_VERIFICADO, function (array $all) use ($revisados, $ahora) {
            foreach ($revisados as $f => $t) $all[$f] = $t;
            return array_filter($all, function ($t) use ($ahora) { return is_int($t) && $ahora - $t < 45 * 86400; });
        });
    }
    return $pagados;
}

// ---------- neto de comisión ----------
// Los pedidos pagados ANTES de que el sitio guardara el neto (13-dic-2026) no lo traen: se completa aquí
// consultando su pago en Mercado Pago, pocos por carga. Devuelve cuántos completó.
function cmd_completar_netos(array $orders, int $max = 6): int {
    require_once __DIR__ . '/../pago/lib.php';
    if (!ptpg_activo()) return 0;
    $n = 0; $inicio = microtime(true);
    foreach ($orders as $o) {
        $folio = (string) ($o['folio'] ?? '');
        if (preg_match(PTPG_FOLIO_RE, $folio) !== 1) continue;
        $p = ptpg_leer_pedido($folio);
        if ($p === null || ($p['estado'] ?? '') !== 'pagado' || array_key_exists('neto', $p) || preg_match(PTPG_PAGO_RE, (string) ($p['pago_id'] ?? '')) !== 1) continue;
        if ($n >= $max || microtime(true) - $inicio > 6) break;
        list($status, $pago) = ptpg_mp('GET', '/v1/payments/' . $p['pago_id']);
        if ($status < 200 || $status >= 300 || !is_array($pago) || (string) ($pago['external_reference'] ?? '') !== $folio) continue;
        ptpg_con_candado($folio, function () use ($folio, $pago) {
            $actual = ptpg_leer_pedido($folio);
            if ($actual === null) return null;
            $nuevo = ptpg_con_neto($actual, $pago);
            if (!isset($nuevo['neto'])) $nuevo['neto'] = null;   // Mercado Pago no lo dio: no se vuelve a preguntar en cada carga
            return ptpg_guardar_pedido($nuevo);
        });
        $n++;
    }
    return $n;
}

// La comisión de Mercado Pago de un pedido pagado, como gasto automático (null si no aplica o no se conoce).
function cmd_gasto_auto(array $o, ?array $pago): ?array {
    if ($pago === null || ($pago['estado'] ?? '') !== 'pagado' || !is_numeric($pago['comision'] ?? null) || (float) $pago['comision'] <= 0) return null;
    $cuando = (string) ($pago['pagado_en'] ?? ($o['at'] ?? ''));
    try { $fecha = (new DateTime($cuando))->setTimezone(new DateTimeZone('America/Mexico_City'))->format('Y-m-d'); }
    catch (Throwable $e) { return null; }
    if ($fecha < CMD_INGRESOS_DESDE) return null;
    return ['id' => 'mpc-' . ($o['folio'] ?? ''), 'fecha' => $fecha, 'monto' => (float) $pago['comision'], 'categoria' => 'comisiones', 'forma' => 'mercado_pago',
            'concepto' => 'Comisión de Mercado Pago', 'cliente' => (string) ($o['nombre'] ?? ''), 'folio' => (string) ($o['folio'] ?? ''),
            'nota' => '', 'quien' => CMD_MP, 'por' => 'Mercado Pago', 'auto' => true];
}

// ---------- restaurar contraseña por vínculo ----------
// «¿Olvidaste tu contraseña?»: a un correo de la lista se le manda un vínculo de un solo uso (1 hora) por
// Telegram (si tiene chat en config 'telegram') y por correo. Con él pone SU contraseña (claves.json), que no
// cambia la de los demás: la contraseña compartida y las claves extra siguen sirviendo.
const CMD_CLAVES = __DIR__ . '/../data/comanda/claves.json';   // correo => hash bcrypt
const CMD_RESET  = __DIR__ . '/../data/comanda/reset.json';    // sha256(token) => [email, exp, at]

function cmd_claves(): array {
    if (!is_file(CMD_CLAVES)) return [];
    $d = json_decode((string) @file_get_contents(CMD_CLAVES), true);
    return is_array($d) ? $d : [];
}

const CMD_RESET_HORAS = 24;

// Crea un vínculo de un solo uso para ese correo y lo devuelve (null si el correo no está en la lista).
function cmd_reset_crear(string $email): ?string {
    $email = strtolower(trim($email));
    if (!cmd_is_allowed($email)) return null;
    $token = bin2hex(random_bytes(24));
    $ahora = time();
    $ok = cmd_json_editar(CMD_RESET, function (array $all) use ($email, $token, $ahora) {
        foreach ($all as $h => $r) if (!is_array($r) || (int) ($r['exp'] ?? 0) < $ahora) unset($all[$h]);
        $all[hash('sha256', $token)] = ['email' => $email, 'exp' => $ahora + CMD_RESET_HORAS * 3600, 'at' => $ahora];
        return $all;
    });
    return $ok ? rtrim((string) (cmd_cfg()['base'] ?? 'https://picandotabla.com/comanda'), '/') . '/?restaurar=' . $token : null;
}

// «¿Olvidaste tu contraseña?»: manda el vínculo por Telegram y correo. No dice si el correo existe (misma
// respuesta siempre) y no manda más de uno cada 5 minutos al mismo correo.
function cmd_reset_pedir(string $email): void {
    $email = strtolower(trim($email));
    if (!cmd_is_allowed($email)) return;
    $previos = is_file(CMD_RESET) ? json_decode((string) @file_get_contents(CMD_RESET), true) : [];
    foreach (is_array($previos) ? $previos : [] as $r) {
        if (is_array($r) && ($r['email'] ?? '') === $email && time() - (int) ($r['at'] ?? 0) < 300) return;
    }
    $link = cmd_reset_crear($email);
    if ($link === null) return;
    $c = cmd_cfg();
    $texto = "Picando Tabla · comanda\n\nPara poner tu contraseña nueva abre este vínculo (sirve " . CMD_RESET_HORAS . " horas y una sola vez):\n" . $link
           . "\n\nSi no lo pediste, ignora este mensaje: tu contraseña no cambia.";
    $tg = cmd_send_telegram($email, $texto);
    $ml = @mail($email, 'Restaurar tu acceso a la comanda', $texto,
                'From: ' . (string) ($c['from'] ?? 'Picando Tabla <contacto@picandotabla.com>') . "\r\nContent-Type: text/plain; charset=UTF-8");
    @file_put_contents(CMD_DATA . '/accesos.log', date('c') . ' restaurar_pedido ' . $email . ' telegram=' . ($tg ? 1 : 0) . ' correo=' . ($ml ? 1 : 0) . "\n", FILE_APPEND | LOCK_EX);
}

// Correo dueño de un vínculo vigente, o null.
function cmd_reset_email(string $token): ?string {
    if (preg_match('/\A[a-f0-9]{48}\z/', $token) !== 1 || !is_file(CMD_RESET)) return null;
    $d = json_decode((string) @file_get_contents(CMD_RESET), true);
    $r = is_array($d) ? ($d[hash('sha256', $token)] ?? null) : null;
    if (!is_array($r) || (int) ($r['exp'] ?? 0) < time() || !cmd_is_allowed((string) ($r['email'] ?? ''))) return null;
    return (string) $r['email'];
}

// Usa el vínculo: guarda la contraseña propia de ese correo y lo invalida.
function cmd_reset_usar(string $token, string $nueva): bool {
    $email = cmd_reset_email($token);
    if ($email === null || strlen($nueva) < 8) return false;
    $ok = cmd_json_editar(CMD_CLAVES, function (array $all) use ($email, $nueva) { $all[$email] = password_hash($nueva, PASSWORD_BCRYPT); return $all; });
    if (!$ok) return false;
    cmd_json_editar(CMD_RESET, function (array $all) use ($token) { unset($all[hash('sha256', $token)]); return $all; });
    @file_put_contents(CMD_DATA . '/accesos.log', date('c') . ' restaurar_usado ' . $email . "\n", FILE_APPEND | LOCK_EX);
    return true;
}

// ---------- puente (API con llave para agentes: comanda/api.php) ----------
// config 'puentes' = nombre del agente => huella SHA-256 de su llave. La llave es aleatoria de 256 bits:
// su huella no permite adivinarla, por eso puede vivir en el repo; la llave solo la tiene el agente.
function cmd_puente_actor(string $llave): ?string {
    if (strlen($llave) < 32) return null;
    $h = hash('sha256', $llave);
    foreach ((array) (cmd_cfg()['puentes'] ?? []) as $actor => $huella) {
        if (is_string($huella) && strlen($huella) === 64 && hash_equals($huella, $h)) return (string) $actor;
    }
    return null;
}

function cmd_fecha_larga(string $iso): string {
    $d = DateTimeImmutable::createFromFormat('!Y-m-d', $iso);
    if ($d === false) return $iso;
    $dias = ['', 'lunes', 'martes', 'miércoles', 'jueves', 'viernes', 'sábado', 'domingo'];
    $meses = ['', 'enero', 'febrero', 'marzo', 'abril', 'mayo', 'junio', 'julio', 'agosto', 'septiembre', 'octubre', 'noviembre', 'diciembre'];
    return $dias[(int) $d->format('N')] . ' ' . (int) $d->format('j') . ' de ' . $meses[(int) $d->format('n')];
}

// Un pedido completo, como lo entrega el puente: datos del cliente, estado, pago, entrega e indicaciones.
function cmd_pedido_vista(array $o, array $estados, array $entregas): array {
    $key = cmd_key($o);
    $uniones = cmd_uniones();
    $pago = cmd_pago_unido($o, cmd_pago($o), $uniones);
    $en = is_array($entregas[$key] ?? null) ? $entregas[$key] : [];
    $s = function ($v): string { return is_scalar($v) ? (string) $v : ''; };
    return [
        'key' => $key, 'folio' => $s($o['folio'] ?? ''), 'recibido' => $s($o['at'] ?? ''),
        'nombre' => $s($o['nombre'] ?? ''), 'whatsapp' => $s($o['whatsapp'] ?? ''), 'zona' => $s($o['zona'] ?? ''),
        'items' => array_values(array_map($s, (array) ($o['items'] ?? []))), 'notas' => $s($o['notas'] ?? ''),
        'total' => (float) ($o['total'] ?? 0), 'iva_incluido' => cmd_iva_incluido((float) ($o['total'] ?? 0)),
        'origen' => $s($o['origen'] ?? '') ?: 'sitio web',
        'estado' => cmd_estado_de($estados, $key),
        'estado_por' => $s($estados[$key]['por'] ?? ''), 'estado_cuando' => $s($estados[$key]['at'] ?? ''),
        'fecha_escrita' => $s($o['fecha'] ?? ''), 'fecha_entrega' => cmd_fecha_iso($o, $pago),
        'clasificacion' => cmd_clase_pago($pago, $en, cmd_manual_total($key)),
        'pago_declarado' => !empty($en['pago_declarado']),
        'cobro_manual' => cmd_manual_total($key),
        'pago' => $pago === null ? null : [
            'estado' => $s($pago['estado'] ?? 'creado'), 'tipo' => $s($pago['tipo'] ?? ''), 'cobro' => (float) ($pago['cobro'] ?? 0),
            'neto' => is_numeric($pago['neto'] ?? null) ? (float) $pago['neto'] : null,
            'comision' => is_numeric($pago['comision'] ?? null) ? (float) $pago['comision'] : null,
            'pagado_en' => $s($pago['pagado_en'] ?? ''), 'metodo' => $s($pago['metodo'] ?? ''), 'pagos' => (int) ($pago['pagos'] ?? 1),
        ],
        'entrega' => [
            'hora' => $s($en['hora'] ?? ''), 'hasta' => $s($en['hasta'] ?? ''), 'destinatario' => $s($en['destinatario'] ?? ''),
            'direccion' => $s($en['direccion'] ?? ''), 'indicaciones' => $s($en['indicaciones'] ?? ''), 'tarjeta' => $s($en['tarjeta'] ?? ''),
            'lat' => isset($en['lat'], $en['lng']) ? (float) $en['lat'] : null, 'lng' => isset($en['lat'], $en['lng']) ? (float) $en['lng'] : null,
            'actualizado_por' => $s($en['por'] ?? ''), 'actualizado' => $s($en['at'] ?? ''),
        ],
        'unidos' => array_values((array) ($uniones[$key] ?? [])),
        'unido_a' => cmd_uniones_inversa($uniones)[(string) ($o['folio'] ?? '')] ?? '',
        'ver' => rtrim((string) (cmd_cfg()['base'] ?? 'https://picandotabla.com/comanda'), '/') . '/?pedido=' . $key,
    ];
}

// ---------- IVA de las ventas ----------
// Los precios de Picando Tabla ya incluyen IVA (lo que paga el cliente es el total). Tasa en config 'iva'
// (por omisión 16 %). El IVA de una venta es la parte incluida: monto − monto / (1 + tasa).
function cmd_iva_tasa(): float {
    $t = cmd_cfg()['iva'] ?? 0.16;
    return is_numeric($t) && (float) $t >= 0 && (float) $t < 1 ? (float) $t : 0.16;
}
function cmd_iva_incluido(float $monto): float {
    return round($monto - $monto / (1 + cmd_iva_tasa()), 2);
}
