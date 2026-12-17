# Comanda de Picando Tabla — notas de operación

La comanda vive en **https://picandotabla.com/comanda** y es el **registro único de pedidos**:
los que entran por la web (home y `/orden`) llegan solos; los que se cierran por WhatsApp se
capturan con **“＋ Registrar pedido manual”**. Si un pedido no está aquí, no existe.

## Dónde viven los datos (y por qué ahí)

Todo el estado de producción está en **`public_html/data/`**, fuera del árbol que sincroniza el
deploy:

| Archivo | Qué guarda |
| --- | --- |
| `data/orders.jsonl` | los pedidos |
| `data/eventos.jsonl` | las solicitudes de la página de eventos |
| `data/comanda/clave.txt` | el **hash** de la contraseña (nunca la contraseña) |
| `data/comanda/estado.json` | nueva / confirmada / entregada de cada pedido |
| `data/comanda/fallos.log` | intentos fallidos de acceso (freno anti fuerza bruta) |
| `data/comanda/ingresos.json` | los cobros capturados a mano (transferencia, efectivo…) |
| `data/comanda/entregas.json` | hora pactada, dirección y punto del mapa de cada pedido |
| `data/comanda/gastos.json` | los gastos capturados |
| `data/comanda/caja.json` | cortes de caja: cuánto dinero tiene cada quien y a qué fecha |
| `data/comanda/leads.json` | estado y monto cotizado de cada solicitud de evento |
| `data/comanda/uniones.json` | pagos unidos a una orden principal (clave de la principal → folios de sus pagos) |
| `data/comanda/papelera.json` | pedidos y cotizaciones eliminados (se pueden restaurar) |
| `data/comanda/verificado.json` | cuándo se revisó cada folio contra Mercado Pago |
| `data/comanda/claves.json` | contraseña propia de cada correo (hash), puesta con el vínculo de restaurar |
| `data/comanda/reset.json` | vínculos de restaurar vigentes (solo su huella, vencen en 1 hora) |

⚠️ **Regla que costó un susto (2026-07-24):** el deploy por FTP *sincroniza y borra* lo que no
está en el repo dentro de las carpetas que toca. Cuando este estado vivía en `comanda/data/`,
cada publicación se llevaba la contraseña y los estados de los pedidos. Por eso vive en `data/`
y el workflow excluye `data/**`, `comanda/data/**` y `secrets/**`.
**No muevas datos de producción a una carpeta que el deploy sincroniza.**

## Las pestañas (rediseño del 2026-12-13, formato del tablero DINEROS)

El selector de mes de arriba manda sobre ventas, ingresos y calendario. Los pedidos sin entregar
se ven siempre, sea cual sea el mes.

- **Pedidos**: tabla (en celular, una ficha por pedido) con buscador, la lista de compras y lo
  que falta por entregar. El menú de filtros abre SIEMPRE en **Pagados** (pagado en línea o con
  su cobro completo registrado); le siguen **Pago sin terminar** (no completó el pago o está en
  proceso) y **Cotizaciones de eventos**, y después los estados de siempre.
- **Cotizaciones de eventos** (leads): cada solicitud de catering lleva estado (nueva → cotizada
  → ganada o perdida), monto cotizado y nota de seguimiento. Ya no hay pestaña «Eventos».
- **Eliminar y Papelera**: «Eliminar» en un pedido, una cotización, un ingreso o un gasto NO
  borra nada del servidor: lo manda a la pestaña **Papelera**, deja de verse y de contar, y desde
  ahí se restaura. El dinero ya cobrado por Mercado Pago sigue contando aunque su pedido se elimine.
- **Indicaciones del pedido**: en cada pedido, «Agregar indicaciones» guarda quién recibe, la
  dirección de entrega, las indicaciones para armarlo y el mensaje de la tarjeta. Se ven en la
  fila del pedido y en Entregas. Viven en `entregas.json`, junto al horario y el punto del mapa.
- **Calendario**: solo las entregas PAGADAS (en línea o con algún cobro registrado) del mes en su día (las solicitudes de eventos ya no se pintan aquí); tocar un día abre **Entregas** en esa fecha. La
  fecha se lee de lo que escribió el cliente (`cmd_fecha_iso` en `lib.php`); lo que no se entiende
  cae en «Sin fecha clara». El registro manual pide la fecha con selector (`fecha_iso`).
- **Entregas**: por pedido, hora y ventana pactadas, dirección y un punto en el mapa (se marca
  tocando el mapa; el pin se arrastra). Avisa de entregas sin hora o con 30 minutos o menos entre
  una y otra. La hora **real** es el momento en que se pulsa «Entregada»: contra eso se mide si
  llegó a tiempo (hasta el fin de la ventana, o 30 minutos después de la hora si no hay ventana).
  El mapa es Leaflet + OpenStreetMap; la búsqueda manda a OpenStreetMap solo el texto escrito.
- **Dinero**: ingresos y gastos desde **diciembre de 2026** (`CMD_INGRESOS_DESDE`). Los pagos
  aprobados de Mercado Pago entran solos (monto pagado por el cliente, sin descontar comisión); lo
  demás se captura en «Ventas por registrar» o como ingreso suelto. Venta = pedido confirmado,
  entregado o pagado en línea. Cada gasto lleva categoría, forma de pago y quién lo pagó.
- **IVA de las ventas**: los precios ya incluyen IVA (tasa en `config.php`, `iva` = 0.16). El IVA
  de una venta es monto − monto / 1.16 y se cuenta sobre lo **cobrado** en el mes (el IVA se causa
  al cobrar). Dinero lo muestra como **IVA por pagar** y el Resultado ya lo descuenta. Los gastos
  NO llevan IVA (David, 2026-12-15: «para simplificar»): no se resta IVA de compras. Cada pedido
  muestra su IVA y el puente lo da en `iva_incluido`.
- **Quién tiene el dinero**: cada ingreso dice quién lo recibió y cada gasto quién lo pagó
  (`cajas` y `personas` en `config.php`, más la cuenta de Mercado Pago). Un **corte de caja** fija
  el saldo de una persona a una fecha («al 13 de diciembre David tiene $3,000»); desde ahí solo
  cuentan los movimientos posteriores. Los traspasos entre personas aún no existen: se corrigen
  con un corte nuevo.

## Puente: cómo lee y escribe un agente (PATO, TOD, WhatsApp)

**Dónde vive el registro.** Todo está en el servidor del sitio, en `public_html/data/`: el pedido
en `orders.jsonl` (lo escribe el sitio y no se edita) y lo que se le anota después —quién recibe,
dirección, indicaciones, tarjeta, hora, punto del mapa— en `data/comanda/entregas.json`, por la
clave del pedido. No hay copia en ningún otro lado: la comanda web y el puente leen y escriben
esos mismos archivos con las mismas funciones (`lib.php`).

**El puente** es `comanda/api.php`. Cada agente tiene su llave; en `config.php` (`puentes`) solo
está la huella SHA-256 de cada una. Se manda en la cabecera `X-Comanda-Llave` (o
`Authorization: Bearer`). Las respuestas son JSON; los fallos de llave cuentan para el freno de
seguridad. Cada escritura queda en `data/comanda/puente.log` y en el pedido («actualizado por
puente:tod»).

| Llamada | Qué hace |
| --- | --- |
| `GET api.php?r=ping` | prueba la llave |
| `GET api.php?r=pedidos&q=texto&estado=&desde=AAAA-MM-DD&limite=50` | busca por nombre, WhatsApp, folio, producto o zona |
| `GET api.php?r=pedido&folio=PT-…` (o `&key=…`) | un pedido completo: cliente, productos, estado, pago, entrega, indicaciones, tarjeta y su vínculo a la ficha |
| `POST api.php?r=entrega` | anota en un pedido: `destinatario`, `direccion`, `indicaciones`, `tarjeta`, `hora`, `hasta` (solo cambia los campos que vienen) |
| `POST api.php?r=estado` | `estado`: `nueva`, `confirmada` o `entregada` |
| `POST api.php?r=gasto` | registra un gasto de un ticket: `fecha`, `monto`, `categoria` (insumos, empaque, envios, vinos, publicidad, comisiones, equipo, otros), `forma` (transferencia, efectivo, mercado_pago, tarjeta, otro), `quien` (David, Jessica, Mercado Pago), `concepto`, `nota`, `tienda`, `idem` |
| `POST api.php?r=gasto_corregir` | corrige, por su `idem`, un gasto que registró el puente (no los capturados a mano): `quien`, `forma`, `categoria`, `fecha`, `monto`, `concepto`, `nota`, `tienda` |
| `GET api.php?r=gastos&desde=&hasta=` | los gastos registrados (sin los de la papelera) y su total |
| `POST api.php?r=pedido` | registra un pedido cerrado por WhatsApp: `nombre`, `items[]`, `whatsapp`, `zona`, `fecha` (AAAA-MM-DD), `total`, `notas`, `confirmado`, `idem` (evita duplicar si se reintenta) |

Los `POST` llevan JSON y nombran el pedido con `folio` o `key`. El puente no borra ni edita nada,
y de dinero solo puede **agregar gastos** (tickets de compra) y corregir los que él mismo registró; cobros, cortes y correcciones
siguen siendo de la comanda web.

**Llaves.** `python -m pato_brain.picandotabla_comanda --nueva-llave tod` (en PATO) crea la llave
de un agente, la guarda en `secrets/picandotabla-comanda.json` y muestra su huella; la huella se
agrega a `puentes` en `config.php` y se publica. Para retirar un agente se borra su renglón.
El cliente de PATO es `pato_brain/picandotabla_comanda.py` (`--buscar`, `--ver`, `--anotar`).

**Ficha de una orden.** `comanda/?pedido=<clave>` (clic en cualquier pedido): pedido, cliente,
pago con lo que entró, entrega e indicaciones editables y estado. El puente devuelve ese vínculo
en el campo `ver`.

## Pagos: la comanda se reconcilia sola con Mercado Pago

Un pedido en línea se marca pagado cuando llega el aviso de Mercado Pago o cuando el cliente
vuelve a la página de gracias. El 12-dic-2026 ninguna de las dos cosas pasó con la segunda tabla
de una clienta (`PT-261213-37875F33`): Mercado Pago cobró $1,620 y la comanda la mostró «sin
pagar». Desde entonces la comanda no depende del aviso:

- **Al abrirse**, pregunta a Mercado Pago por los pedidos en línea recientes que el sitio tiene sin
  pagar (pocos por carga, cada folio a lo más cada 15 minutos) y marca los que sí están cobrados.
- **«Verificar pagos en Mercado Pago»** (arriba de los filtros) revisa a mano el último mes y medio.
- Al confirmarse un pago por esta vía salen los mismos correos que con el aviso normal: el de
  «pago confirmado» al negocio y el comprobante al cliente, una sola vez.

**Lo que entró, ya sin comisión.** Mercado Pago descuenta su comisión antes de depositar. Al
aprobarse un pago el sitio guarda el neto recibido y la comisión (`neto` y `comision` en el pedido
privado, tomados de `transaction_details.net_received_amount`). En la comanda cada pedido dice
«Entró $…» (lo cobrado menos la comisión) y la comisión entra sola a Dinero como gasto de
«Comisiones y bancos». A los pagos anteriores al 13-dic-2026 se les completa el dato al abrir la
comanda; mientras tanto dicen «comisión por confirmar».

Si vuelve a pasar seguido, revisar en el servidor `picandotabla-private/pagos/eventos.log` para
ver si los avisos de Mercado Pago están llegando (entradas `webhook`) o se rechazan (`firma_invalida`).

## Acceso

Entran solo los correos de la lista en `comanda/config.php` (Jessica, David y contacto@), con
una contraseña compartida. Se cambia desde la propia comanda, en **“Cambiar contraseña”**.

### Olvidé mi contraseña

En la pantalla de acceso, «¿Olvidaste tu contraseña?» manda al correo escrito (si está en la
lista) un vínculo de un solo uso que dura 24 horas, por Telegram (correos con chat en `telegram`
de `config.php`) y por correo. Con él esa persona pone **su propia** contraseña: no cambia la
compartida ni la de nadie más, y la compartida sigue sirviendo. No se manda más de un vínculo
cada 5 minutos por correo, y los pedidos cuentan para el freno de seguridad.

**Si el vínculo no le llega o no le abre:** quien sí tenga sesión entra a la comanda, abre
«Accesos: crear vínculo…» (abajo), elige el correo y pulsa «Crear vínculo». El vínculo aparece en
pantalla para copiarlo o mandarlo por WhatsApp; no depende del correo ni de Telegram.

### Si nadie puede entrar (contraseña perdida)

1. Entra a hPanel → Administrador de archivos → `public_html/data/comanda/`.
2. Borra **`clave.txt`** (y `fallos.log` si el acceso está frenado).
3. Vuelve a abrir `picandotabla.com/comanda`: como ya no hay contraseña, la primera que se
   registre queda como la nueva. Hazlo de inmediato para que nadie más la tome.

Alternativa sin borrar nada: sube a mano `public_html/secrets/comanda-clave.txt` con un hash
bcrypt; ese archivo **manda** sobre `clave.txt`.

### Freno de seguridad

Tras 8 intentos fallidos desde la misma conexión, esa conexión espera 10 minutos. No afecta a
las demás.

## Unir pagos de una misma orden (2026-12-17)

Si un cliente paga UNA orden en varias ligas de `/pagar/`, cada pago crea su propio registro. El puente lo resuelve con
`POST api.php?r=unir` `{folio|key: <orden principal>, unir: [folios de los pagos]}` (cliente: `picandotabla_comanda.unir`;
`unir: []` la deshace). La comanda muestra UNA orden con la suma («Pagado $2,100 (2 pagos)»); los pagos unidos dejan de
verse como filas aparte. El dinero no se mueve: cada pago sigue entrando a Dinero una sola vez con su registro original
(y su comisión). Nada se borra; el estado vive en `data/comanda/uniones.json`.
