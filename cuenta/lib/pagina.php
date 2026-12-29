<?php
/* El armazón de las páginas del portal. Una función, no una
   plantilla: hay cuatro pantallas y media, y un motor de plantillas
   aquí sería más código del que ahorra. */

/* Este fichero es código, no una página. Sale 404 si alguien lo pide
   por URL.
   -------------------------------------------------------------------
   Y no sobra por tener `Require all denied` en lib/.htaccess: se probó
   contra el servidor de verdad y LiteSpeed NO lo estaba aplicando —
   /lib/arranque.php contestaba 503, que es PHP ejecutándose, no el
   servidor negando el paso. Una defensa que depende de que el
   alojamiento respete una directiva es una defensa que se cae el día
   que cambian de alojamiento, y no avisa. Ésta está dentro del propio
   fichero y viaja con él. */
if (!defined('ADR_DENTRO')) { http_response_code(404); exit; }


/**
 * @param string $titulo   Lo que va en la pestaña. NUNCA nada clínico:
 *                         una pestaña abierta en un portátil
 *                         compartido no tiene por qué contar que
 *                         alguien está en terapia.
 * @param bool   $dentro   Si hay que pintar la barra de navegación.
 */
function adr_pagina(string $titulo, string $cuerpo, string $guion = '',
                    bool $dentro = false, string $aqui = ''): never {
    adr_cabeceras();
    header('Content-Type: text/html; charset=utf-8');
    $nav = '';
    if ($dentro) {
        $enlaces = ['index.php' => 'Inicio', 'clave.php' => 'Contraseña',
                    'salir.php' => 'Salir'];
        foreach ($enlaces as $u => $t) {
            $act = ($u === $aqui) ? ' aria-current="page"' : '';
            $nav .= '<a href="' . $u . '"' . $act . '>' . $t . '</a>';
        }
        $nav = '<header class="barra"><div class="dentro">'
             . '<a class="marca" href="index.php#inicio">adricamente</a>'
             . '<nav aria-label="Tu cuenta">' . $nav . '</nav></div></header>';
    } else {
        $nav = '<header class="barra"><div class="dentro">'
             . '<a class="marca" href="index.php#inicio">adricamente</a></div></header>';
    }
    echo '<!doctype html>
<html lang="es">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title>', htmlspecialchars($titulo), '</title>
<link rel="manifest" href="manifest.webmanifest">
<link rel="apple-touch-icon" href="apple-touch-icon.png">
<meta name="theme-color" content="#FFFFFF">
<meta name="mobile-web-app-capable" content="yes">
<meta name="apple-mobile-web-app-capable" content="yes">
<meta name="apple-mobile-web-app-title" content="adricamente">
<meta name="apple-mobile-web-app-status-bar-style" content="default">
<link rel="preload" href="fuentes/source-sans-3-latin-400-normal.woff2" as="font" type="font/woff2" crossorigin>
<link rel="preload" href="fuentes/archivo-latin-800-normal.woff2" as="font" type="font/woff2" crossorigin>
<link rel="stylesheet" href="portal.css?v=', @filemtime(__DIR__ . '/../portal.css'), '">
</head>
<body>
<a class="saltar" href="#principal">Saltar al contenido</a>
', $nav, '
<main id="principal">', $cuerpo, '</main>
', $guion, '
<script src="ver-clave.js?v=', @filemtime(__DIR__ . '/../ver-clave.js'), '"></script>
</body>
</html>';
    exit;
}

/** libsodium, en dos guiones clásicos y por separado.
 *
 *  Por separado porque concatenados chocan: los dos ficheros
 *  minificados declaran los mismos identificadores de una letra y el
 *  navegador se para con «Identifier 'A' has already been declared».
 *  Eso costó un rato en /h/ y no se vuelve a pagar.
 *
 *  Y son la versión SUMO, no la normal, que es lo que gasta el
 *  megabyte de más. El motivo se encontró probando, no leyendo: la
 *  compilación estándar trae crypto_box_seal —que es todo lo que
 *  necesitan las hojas de /h/— pero NO trae crypto_pwhash ni
 *  crypto_kdf, o sea ni Argon2id ni la derivación de subclaves, que
 *  son justo las dos piezas sobre las que se sostiene este portal.
 *
 *  Y no fallaba con «esto no existe»: `crypto_pwhash_SALTBYTES` salía
 *  `undefined`, se lo tragaba randombytes_buf y reventaba tres
 *  llamadas más abajo con «length cannot be null or undefined». Por
 *  eso /h/ se queda con la normal, que pesa la mitad, y aquí va la
 *  sumo. No es el mismo fichero con otro nombre.
 */
function adr_sodio(): string {
    return '<script src="sodio-sumo.js"></script>'
         . '<script src="sodio-sumo-env.js"></script>';
}
