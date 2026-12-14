<?php
/* Pagar una sesión: el enlace del correo, del WhatsApp o del panel.
   -------------------------------------------------------------------
   No pide entrar: el enlace es largo, opaco, de una sola cita, y no dice
   nada de quién es. Al abrirlo se crea (o se reutiliza, si sigue viva)
   la sesión de pago de Stripe y se va allí. Así el enlace no caduca
   aunque la sesión de Stripe dure 24 horas. */
declare(strict_types=1);

const ADR_DENTRO = true;
require __DIR__ . '/lib/arranque.php';
require __DIR__ . '/lib/pagina.php';
require __DIR__ . '/lib/pagos.php';

$db = adr_db($ADR);
adr_pagos_tabla($db);
/* 14-12: antes de leer la cita, que la configuración se cargue (y, la
   primera vez, que los cobros de 2027 a 60 € pasen a 50: adr_precio_50). */
adr_pagos_cfg($ADR);

/* Si la cita es de alguien con cuenta, un botón para entrar en ella
   (si ya tiene la sesión abierta, entra directo; si no, le pide la
   contraseña). A quien no tiene cuenta no se le ofrece. */
$GLOBALS['pagar_cuenta'] = false;
function pagar_pagina(string $titulo, string $texto, int $codigo = 200): never {
    http_response_code($codigo);
    $boton = $GLOBALS['pagar_cuenta'] ? '<p><a class="boton" href="index.php">Ir a mi cuenta</a></p>' : '';
    adr_pagina('Pago | adricamente',
        '<div class="centrado"><h1>' . htmlspecialchars($titulo) . '</h1><p>' . $texto . '</p>' . $boton
        /* 10-12, clínico-legal: quién cobra, también aquí (no solo en el correo). */
        . '<p class="apunte">Adrián Cuñat Andrés · Psicólogo colegiado nº CM03836 · Pagos y facturas: Clínica Neurococos · '
        . '<a href="mailto:hola@adricamente.com">hola@adricamente.com</a></p></div>');
}

$t = (string)($_GET['t'] ?? '');
if (!preg_match('/^[A-Za-z0-9_-]{20,64}$/', $t) || !adr_freno($db, 'pagar:' . adr_huella(), 60, 3600)) {
    pagar_pagina('Este enlace no es válido', 'Revisa que lo hayas copiado entero, o escríbeme y te mando otro.', 404);
}
$q = $db->prepare('SELECT * FROM citas WHERE token = ?');
$q->execute([$t]);
$cita = $q->fetch();
if (!$cita) pagar_pagina('Este enlace no es válido', 'Revisa que lo hayas copiado entero, o escríbeme y te mando otro.', 404);
[$dia, $hora] = adr_dia_hora($cita['inicio']);
if (!empty($cita['cod'])) {
    $q = $db->prepare('SELECT 1 FROM pacientes WHERE cod = ? AND activado IS NOT NULL');
    $q->execute([$cita['cod']]);
    $GLOBALS['pagar_cuenta'] = (bool)$q->fetch();
}

/* Vuelta desde Stripe: se comprueba allí mismo, sin esperar al webhook. */
$ok = (string)($_GET['ok'] ?? '');
if ($ok !== '' && $cita['pagado_en'] === null && preg_match('/^cs_[A-Za-z0-9_]+$/', $ok) && $ok === $cita['checkout_id']) {
    [$c, $j] = adr_stripe($ADR, 'GET', '/v1/checkout/sessions/' . $ok);
    if ($c === 200 && ($j['payment_status'] ?? '') === 'paid') {
        $pi = (string)($j['payment_intent'] ?? $ok);
        adr_cita_pagada($db, $cita['uid'], $pi);
        $fee = adr_stripe_comision($ADR, $pi);
        if ($fee !== null) $db->prepare('UPDATE citas SET comision = ? WHERE uid = ?')->execute([$fee, $cita['uid']]);
        $cita['pagado_en'] = date('c');
    }
}

if ($cita['pagado_en'] !== null) {
    pagar_pagina('Pago recibido. ¡Gracias!',
        'Tu sesión del ' . htmlspecialchars($dia) . ' a las ' . $hora . ' queda confirmada. Stripe te manda el recibo por correo.');
}
if ($cita['estado'] !== 'activa') {
    /* 10-12 (nota de Offline del 18-11): decir lo que de verdad ha pasado.
       «Se canceló» asustaba a quien tenía la sesión en pie y ya pagada. */
    /* Orden (clínico-legal, 10-12): lo cancelado en Cal.com, primero; una
       cita cancelada nunca dice «sigue en pie», aunque tuviera un pago. */
    $motivo = $cita['anulada_por'] ?? null;
    if ($motivo === 'cal') {
        pagar_pagina('Esta cita ya no está activa', 'Se canceló o se cambió de hora. Si ya la habías pagado, escribe a '
            . '<a href="mailto:hola@adricamente.com">hola@adricamente.com</a> y te digo qué pasa con el pago.');
    }
    $cubre = adr_cita_misma($db, $cita['cod'], (string)$cita['correo'], (string)$cita['inicio'], (string)$cita['uid']);
    if ($cubre && $cubre['pagado_en'] !== null) {
        pagar_pagina('Esta sesión ya está pagada',
            'Tu sesión del ' . htmlspecialchars($dia) . ' a las ' . $hora . ' sigue en pie. Se usó el pago de una sesión anterior. No tienes que hacer nada.');
    }
    if ($motivo === 'mac') {
        pagar_pagina('No tienes que pagar esta sesión', 'No tienes que hacer nada. Si tienes cualquier duda, escribe a <a href="mailto:hola@adricamente.com">hola@adricamente.com</a>.');
    }
    pagar_pagina('Esta cita ya no está activa', 'Se canceló o se cambió de hora. Si crees que es un error, escribe a <a href="mailto:hola@adricamente.com">hola@adricamente.com</a>.');
}
if ($ok !== '') {
    pagar_pagina('Estamos confirmando el pago', 'En unos segundos quedará marcado y Stripe te mandará el recibo. Puedes cerrar esta página.');
}
/* Mientras el cobro está en modo PRUEBA, un paciente de verdad no tiene
   que acabar en la página de pago de prueba (su tarjeta no vale ahí y
   parece un timo). Se le dice que no tiene que hacer nada; el mismo
   enlace valdrá en cuanto se ponga la clave real. Para probar, Adrián
   sigue con «?prueba=1». */
$cfgp = adr_pagos_cfg($ADR) ?: [];
if (str_contains((string)($cfgp['stripe_clave'] ?? ''), '_test_') && ($_GET['prueba'] ?? '') !== '1') {
    pagar_pagina('El pago con tarjeta se abre en unos días',
        'Tu sesión del ' . htmlspecialchars($dia) . ' a las ' . $hora . ' está reservada. Ahora mismo no tienes que hacer nada: '
        . 'cuando el pago esté listo, este mismo enlace te llevará a pagar. Si tienes cualquier duda, escribe a '
        . '<a href="mailto:hola@adricamente.com">hola@adricamente.com</a>.'
        . '<br><br><a class="apunte" href="pagar.php?t=' . htmlspecialchars($t, ENT_QUOTES) . '&amp;prueba=1">Solo para pruebas: continuar al pago de prueba</a>');
}
[$url, $err] = adr_cita_checkout($ADR, $db, $cita);
if (!$url) {
    adr_pagos_alerta($ADR, $db, (string)$err);
    pagar_pagina('No hemos podido abrir la página de pago',
        'Tu sesión del ' . htmlspecialchars($dia) . ' a las ' . $hora . ' sigue reservada: no pierdes la cita. '
        . 'Me acaba de llegar un aviso y lo estoy mirando. Prueba de nuevo con este mismo enlace dentro de un rato; '
        . 'si prefieres, contesta al correo de la reserva o escribe a <a href="mailto:hola@adricamente.com">hola@adricamente.com</a>.', 503);
}
header('Location: ' . $url, true, 303);
exit;
