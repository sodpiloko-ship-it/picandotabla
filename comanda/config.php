<?php
// Comanda de Picando Tabla — configuración.
// Solo correos de la allowlist pueden pedir el magic-link (David + Jessica).
return [
    'brand'  => 'Picando Tabla',
    'emoji'  => '🧀',
    'accent' => '#7c2d3e',
    'base'   => 'https://picandotabla.com/comanda',
    'from'   => 'Picando Tabla <contacto@picandotabla.com>',
    'admins' => [
        'sodpiloko@gmail.com',
        'jesicka623@gmail.com',
        'contacto@picandotabla.com',
    ],
    // IVA de las ventas: los precios lo traen incluido. Tasa (0.16 = 16 %).
    'iva' => 0.16,
    // Quién guarda dinero del negocio (registro de ingresos y gastos) y a quién corresponde cada correo.
    'cajas' => ['David', 'Jessica'],
    'personas' => [
        'sodpiloko@gmail.com'       => 'David',
        'jesicka623@gmail.com'      => 'Jessica',
        'contacto@picandotabla.com' => 'Jessica',
    ],
    // Puente (comanda/api.php): agente => huella SHA-256 de su llave. La huella no sirve para entrar; la llave
    // vive solo con el agente. Se crean con: python -m pato_brain.picandotabla_comanda --nueva-llave <agente>
    'puentes' => [
        'pato' => '53c4444bdc8ebee6b8178ae94f42e232ec5787b2184ba243dbb2c33e1bf4b4b9',
    ],
    // Respaldo del magic-link por Telegram: correo -> chat_id ('default' = el chat_id de secrets/telegram.json).
    'telegram' => [
        'sodpiloko@gmail.com'  => 'default',
        'jesicka623@gmail.com' => '5483734975',
    ],
];
