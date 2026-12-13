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

⚠️ **Regla que costó un susto (2026-07-24):** el deploy por FTP *sincroniza y borra* lo que no
está en el repo dentro de las carpetas que toca. Cuando este estado vivía en `comanda/data/`,
cada publicación se llevaba la contraseña y los estados de los pedidos. Por eso vive en `data/`
y el workflow excluye `data/**`, `comanda/data/**` y `secrets/**`.
**No muevas datos de producción a una carpeta que el deploy sincroniza.**

## Las pestañas (rediseño del 2026-12-13, formato del tablero DINEROS)

El selector de mes de arriba manda sobre ventas, ingresos y calendario. Los pedidos sin entregar
se ven siempre, sea cual sea el mes.

- **Pedidos**: la lista de siempre, ahora en tabla (en celular, una ficha por pedido), con filtros
  por estado y pago, buscador, la lista de compras y lo que falta por entregar.
- **Calendario**: las entregas del mes en su día. La fecha se lee de lo que escribió el cliente
  (`cmd_fecha_iso` en `lib.php`); lo que no se entiende cae en «Sin fecha clara». El registro
  manual ya pide la fecha con selector y la guarda exacta (`fecha_iso`).
- **Entregas**: por pedido, hora y ventana pactadas, dirección y un punto en el mapa (se marca
  tocando el mapa; el pin se arrastra). Avisa de entregas sin hora o con 30 minutos o menos entre
  una y otra. La hora **real** es el momento en que se pulsa «Entregada»: contra eso se mide si
  llegó a tiempo (hasta el fin de la ventana, o 30 minutos después de la hora si no hay ventana).
  El mapa es Leaflet + OpenStreetMap; la búsqueda manda a OpenStreetMap solo el texto escrito.
- **Ingresos**: el registro empieza con las ventas de **diciembre de 2026**
  (`CMD_INGRESOS_DESDE`). Los pagos aprobados de Mercado Pago entran solos (monto pagado por el
  cliente, sin descontar comisión); lo demás se captura en «Ventas por registrar» o como ingreso
  suelto. Venta = pedido confirmado, entregado o pagado en línea.
- **Eventos**: las solicitudes de catering, sin cambios de fondo.

## Acceso

Entran solo los correos de la lista en `comanda/config.php` (Jessica, David y contacto@), con
una contraseña compartida. Se cambia desde la propia comanda, en **“Cambiar contraseña”**.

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
