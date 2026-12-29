<?php
/* ===================================================================
   El cobro con Stripe (14-10).
   -------------------------------------------------------------------
   Adrián reserva cada cita en Cal.com. Cal.com avisa al portal
   (webhook), el portal crea la cita con su enlace de pago y le manda
   al paciente, al momento, «sesión reservada · pagar la sesión». El
   enlace no caduca: al abrirlo se crea (o se reutiliza) una sesión de
   pago de Stripe, que sí caduca a las 24 horas. Stripe avisa al
   portal cuando se paga (webhook, con firma) y el Mac lo lee en
   `estado_pagos`.

   Lo que el servidor sabe de una cita: el correo, la fecha y la hora,
   el importe y si está pagada. Nada clínico. A Stripe solo va el
   correo y {cod_web, reserva_uid, inicio}: nunca el código clínico.

   Las tres claves (la restringida de Stripe, el secreto del webhook de
   Stripe y el del webhook de Cal.com) las pone Adrián desde la consola
   y se guardan cifradas con openssl (Hostinger no tiene sodium).
   =================================================================== */
if (!defined('ADR_DENTRO')) { http_response_code(404); exit; }
require_once __DIR__ . '/correo.php';

function adr_pagos_tabla(PDO $db): void {
    $db->exec('
      CREATE TABLE IF NOT EXISTS citas (
        uid          TEXT PRIMARY KEY,
        cod          TEXT,
        correo       TEXT NOT NULL,
        inicio       TEXT NOT NULL,
        importe      INTEGER NOT NULL,
        estado       TEXT NOT NULL DEFAULT \'activa\',
        token        TEXT NOT NULL UNIQUE,
        checkout_id  TEXT,
        checkout_url TEXT,
        checkout_caduca INTEGER,
        pagado_en    TEXT,
        pago_ref     TEXT,
        reembolsado  INTEGER NOT NULL DEFAULT 0,
        origen       TEXT NOT NULL,
        creado       TEXT NOT NULL,
        avisado      TEXT
      )');
    $db->exec('CREATE INDEX IF NOT EXISTS i_citas_cod ON citas(cod, inicio)');
    /* 14-10, tarde: el nombre del invitado (para el cliente de Stripe: la
       directora ve quién pagó), el cliente de Stripe y la comisión. */
    $hay = array_column($db->query('PRAGMA table_info(citas)')->fetchAll(), 'name');
    /* 17-10: `vispera` = cuándo salió el recordatorio de la víspera (lo
       mande el portal o, si el Mac lo mandó antes, lo que él diga). */
    /* 04-12: `fin` = cuándo acaba la sesión, el endTime que manda Cal.com
       (o inicio + ADR_SESION_MIN si no lo hay). */
    /* 10-12 (notas de Offline del 18-11, 24-11, 29-11 y 10-12):
         cal_uid        → la reserva de Cal.com que cubre esta fila cuando
                          no es la suya (un pago movido a otra cita, o un
                          cobro que creó antes el Mac);
         avisar_desde   → el correo de pago no sale al reservar sino desde
                          esta hora (15 minutos después), y solo si sigue
                          pendiente;
         anulada_por    → 'cal' (cancelada en Cal.com), 'mac' («no se
                          cobra») o 'credito' (la cubre un pago anterior):
                          para que pagar.php diga lo que de verdad pasa;
         aviso_importe  → el importe necesita que lo mire Adrián (alguien
                          nuevo en el evento de pacientes).
       19-12 (nota de Web del 19-12, terapia de pareja):
         servicio       → 'pareja' (evento de pareja, 60 min, 60 €),
                          'tercero' (29-12: reserva alguien que no es quien
                          viene; 50 min, 50 €) o NULL
                          (sesión individual, como siempre). Solo cambia lo
                          que dicen el correo y Stripe, y que el crédito de
                          una sesión individual no cubra una de pareja. */
    foreach (['nombre' => 'TEXT', 'cliente' => 'TEXT', 'comision' => 'REAL', 'lugar' => 'TEXT', 'vispera' => 'TEXT',
              'fin' => 'TEXT', 'cal_uid' => 'TEXT', 'avisar_desde' => 'TEXT', 'anulada_por' => 'TEXT',
              'aviso_importe' => 'TEXT', 'servicio' => 'TEXT'] as $col => $tipo) {
        if (!in_array($col, $hay, true)) $db->exec("ALTER TABLE citas ADD COLUMN $col $tipo");
    }
    $db->exec('CREATE INDEX IF NOT EXISTS i_citas_cal_uid ON citas(cal_uid)');
    /* Una sesión pagada que pasa a la siguiente (24-11): la pone el Mac al
       marcar una falta como «no se cobra». Una por cuenta. */
    $db->exec('CREATE TABLE IF NOT EXISTS creditos (cod TEXT PRIMARY KEY, uid_pago TEXT NOT NULL, hasta TEXT, creado TEXT NOT NULL)');
}

/* --- Importe por fecha y por evento ---------------------------------------
   10-12, cambiado el 11-12 y el 14-12 (decisiones de Adrián, notas de Web
   del 11-12 y del 14-12): citas hasta el domingo 3-01-2027: 30 €. Desde el
   lunes 4-01-2027 (sesión de 50 minutos): 50 € todo el que empieza ahora
   (fue 60 € del 11 al 14-12; nadie llegó a pagar 60), y 40 € solo quien
   YA HABÍA EMPEZADO ANTES DEL 12-12-2026. Cuenta la fecha de la cita.
   En Cal.com: un evento público (50 €) y otro oculto para pacientes
   (40 €); el importe sale del EVENTO reservado, nunca del campo `price`
   del aviso de Cal.com (sigue en 30 € y no se lee). Los dos eventos van
   por defecto (12-12: sin ellos en `eventos`, el aviso se ignoraba y la
   reserva se quedaba sin cobro); lo que se ponga en la consola manda.
   Si el importe del evento no casa con lo que ve el servidor, no se
   cambia solo: se apunta en `aviso_importe` para que lo mire Adrián. */
const ADR_PRECIO_CAMBIO = '2027-01-04';
const ADR_IMPORTE_ANTES = 30;
const ADR_IMPORTE_PACIENTE = 40;
const ADR_IMPORTE_NUEVO = 50;
/* El precio de «quien empieza» del 11 al 14-12. Solo para pasarlo a 50 una
   vez (adr_precio_50): no se usa para cobrar. */
const ADR_IMPORTE_NUEVO_ANTES = 60;
const ADR_EMPEZO_ANTES = '2026-12-12';
/* 19-12 (Adrián, nota de Web del 19-12): terapia de pareja, 60 minutos,
   60 €, con las dos personas; reserva una. El evento de pago de Cal.com
   tiene que llamarse así (o ponerse en la consola, «Evento de pareja»). El
   importe es el del evento, también antes del 4-01, y no lleva los avisos
   de 40/50 € de la sesión individual. */
const ADR_IMPORTE_PAREJA = 60;
const ADR_EVENTO_PAREJA = 'terapia-pareja-60';
const ADR_SESION_PAREJA_MIN = 60;
/* 29-12 (encargo de Legal): un evento oculto para quien reserva para otra
   persona (padre, madre o tutor). 50 minutos y 50 €, siempre. Fuera de su
   propia cuenta se llama «Sesión de 50 minutos» y nada más: ni Stripe, ni
   los correos, ni el recibo dicen para quién es. */
const ADR_IMPORTE_TERCERO = 50;
const ADR_EVENTO_TERCERO = 'sesion-50-min';
const ADR_EVENTOS_DEFECTO = ['sesion-pacientes' => ADR_IMPORTE_PACIENTE, 'sesion-individual-50' => ADR_IMPORTE_NUEVO,
                             ADR_EVENTO_PAREJA => ADR_IMPORTE_PAREJA, ADR_EVENTO_TERCERO => ADR_IMPORTE_TERCERO];

/** «Invitar a mi pareja» (28-12, nota de Offline): null = no se enseña;
 *  ['dia' => null] = puede invitar; ['dia' => 'AAAA-MM-DD'] = ya lo mandó.
 *  Solo en la cuenta de quien tiene por delante una sesión de pareja en pie:
 *  es un dato que el cobro ya tenía, no se guarda ninguno nuevo. Lo mandado
 *  se enseña 30 días y luego la tarjeta desaparece. */
function adr_pareja_invita(PDO $db, string $cod): ?array {
    $q = $db->prepare("SELECT 1 FROM citas WHERE cod = ? AND servicio = 'pareja' AND estado = 'activa'
                       AND substr(inicio, 1, 10) >= ? LIMIT 1");
    $q->execute([$cod, adr_hoy()]);
    if (!$q->fetch()) return null;
    $q = $db->prepare('SELECT pareja_invitada d FROM pacientes WHERE cod = ?');
    $q->execute([$cod]);
    $d = $q->fetch()['d'] ?? null;
    if ($d === null) return ['dia' => null];
    $limite = (new DateTimeImmutable(adr_hoy(), new DateTimeZone('Europe/Madrid')))->modify('-30 days')->format('Y-m-d');
    return $d >= $limite ? ['dia' => $d] : null;
}

/** «¿Quién viene a la sesión?» (29-12): igual que la de pareja. Sale a quien
 *  tiene por delante una sesión del evento de terceros, o a quien Adrián ha
 *  marcado a mano (reservó por el enlace normal). */
function adr_tercero_datos(PDO $db, string $cod): ?array {
    $q = $db->prepare('SELECT reserva_tercero m, tercero_datos d FROM pacientes WHERE cod = ?');
    $q->execute([$cod]);
    $p = $q->fetch();
    if (!$p) return null;
    if (!$p['m']) {
        $q = $db->prepare("SELECT 1 FROM citas WHERE cod = ? AND servicio = 'tercero' AND estado = 'activa'
                           AND substr(inicio, 1, 10) >= ? LIMIT 1");
        $q->execute([$cod, adr_hoy()]);
        if (!$q->fetch()) return null;
    }
    if ($p['d'] === null) return ['dia' => null];
    $limite = (new DateTimeImmutable(adr_hoy(), new DateTimeZone('Europe/Madrid')))->modify('-30 days')->format('Y-m-d');
    return $p['d'] >= $limite ? ['dia' => $p['d']] : null;
}

/** El servicio que marca un evento: 'pareja', 'tercero' o null. */
function adr_servicio_de(array $cfg, ?string $slug): ?string {
    return adr_es_pareja($cfg, $slug) ? 'pareja' : ($slug === ADR_EVENTO_TERCERO ? 'tercero' : null);
}

/** Los slugs de pareja: el de por defecto y los que diga la consola. */
function adr_eventos_pareja(array $cfg): array {
    $p = is_array($cfg['pareja'] ?? null) ? array_values(array_filter($cfg['pareja'], 'is_string')) : [];
    return array_values(array_unique(array_merge([ADR_EVENTO_PAREJA], $p)));
}
function adr_es_pareja(array $cfg, ?string $slug): bool {
    return $slug !== null && in_array($slug, adr_eventos_pareja($cfg), true);
}
/** «Sesión de pareja», «Sesión de 50 minutos» o «Sesión individual», y sus minutos. */
function adr_cita_nombre(array $cita): string {
    return match ($cita['servicio'] ?? null) {
        'pareja' => 'Sesión de pareja', 'tercero' => 'Sesión de 50 minutos', default => 'Sesión individual' };
}
/** Lo mismo, con los minutos si el nombre no los dice ya. */
function adr_cita_nombre_min(array $cita): string {
    return adr_cita_nombre($cita) . (($cita['servicio'] ?? null) === 'tercero' ? '' : ' · ' . adr_cita_minutos($cita) . ' minutos');
}
function adr_cita_minutos(array $cita): int {
    return ($cita['servicio'] ?? null) === 'pareja' ? ADR_SESION_PAREJA_MIN : ADR_SESION_MIN;
}
const ADR_AVISO_ESPERA_MIN = 15;

/** Los eventos de pago {slug: importe}: los de por defecto y, encima, los
 *  de la configuración. */
function adr_eventos(array $cfg): array {
    $ev = is_array($cfg['eventos'] ?? null) ? $cfg['eventos'] : [];
    return array_map('intval', $ev + ADR_EVENTOS_DEFECTO);
}

/** ¿Había empezado antes del 12-12-2026? Su cuenta se dio de alta antes,
 *  o tiene una cita (por cuenta o por correo) de antes o reservada antes.
 *  El servidor no ve las medias horas gratis (no son de pago): quien solo
 *  reservó la informativa antes del 12-12 no consta aquí. El Mac lo sabe
 *  mejor (`importe_para`); esto es lo que ve el servidor. */
function adr_empezo_antes(PDO $db, ?string $cod, string $correo): bool {
    $c = ADR_EMPEZO_ANTES;
    if ($cod) {
        $q = $db->prepare("SELECT 1 FROM pacientes WHERE cod = ? AND substr(alta, 1, 10) < ?");
        $q->execute([$cod, $c]);
        if ($q->fetch()) return true;
    }
    $q = $db->prepare("SELECT 1 FROM pacientes WHERE correo = ? AND substr(alta, 1, 10) < ?");
    $q->execute([$correo, $c]);
    if ($q->fetch()) return true;
    $q = $db->prepare("SELECT 1 FROM citas WHERE (correo = ? OR (? IS NOT NULL AND cod = ?))
                       AND (substr(inicio, 1, 10) < ? OR substr(creado, 1, 10) < ?) AND estado != 'prueba' LIMIT 1");
    $q->execute([$correo, $cod, $cod, $c, $c]);
    return (bool)$q->fetch();
}

/** [importe, aviso|null] para una cita. `slug` = el evento de Cal.com
 *  (null si la crea el Mac). */
function adr_importe_para(PDO $db, array $cfg, string $inicio, ?string $cod, string $correo, ?string $slug = null): array {
    $ev = adr_eventos($cfg);
    /* 19-12: pareja, el importe de su evento, sea la fecha que sea. */
    if (adr_es_pareja($cfg, $slug)) return [(int)($ev[$slug] ?? ADR_IMPORTE_PAREJA), null];
    if ($slug === ADR_EVENTO_TERCERO) return [(int)($ev[$slug] ?? ADR_IMPORTE_TERCERO), null];
    if (substr(adr_inicio_madrid($inicio), 0, 10) < ADR_PRECIO_CAMBIO) return [(int)($cfg['importe'] ?? ADR_IMPORTE_ANTES), null];
    $antes = adr_empezo_antes($db, $cod, $correo);
    if ($slug !== null && isset($ev[$slug])) {
        $imp = $ev[$slug];
        $aviso = null;
        if ($imp < ADR_IMPORTE_NUEVO && !$antes) {
            $aviso = 'reservó el evento de pacientes (' . $imp . ' €) y el portal no ve que empezara antes del 12-12-2026: '
                   . 'mira si es nuevo (' . ADR_IMPORTE_NUEVO . ' €) o si reservó su media hora antes del 12-12 (' . $imp . ' €)';
        } elseif ($imp >= ADR_IMPORTE_NUEVO && $antes) {
            $aviso = 'reservó el evento público (' . $imp . ' €), pero empezó antes del 12-12-2026: le tocan '
                   . ADR_IMPORTE_PACIENTE . ' € (mira si cambiar el importe)';
        }
        return [$imp, $aviso];
    }
    return [$antes ? ADR_IMPORTE_PACIENTE : ADR_IMPORTE_NUEVO, null];
}

/** ¿Es de un evento de pago? El de siempre (`slug`) o uno de los eventos. */
function adr_slug_de_pago(array $cfg, string $slug): bool {
    if ($slug === '') return false;
    if (!empty($cfg['slug']) && $slug === $cfg['slug']) return true;
    return isset(adr_eventos($cfg)[$slug]);
}

/** La fila de una reserva de Cal.com: la suya (uid) o la que la cubre
 *  (cal_uid). Si hay varias, la activa primero. */
function adr_cita_de_uid(PDO $db, string $uid): ?array {
    if ($uid === '') return null;
    $q = $db->prepare("SELECT * FROM citas WHERE uid = ? OR cal_uid = ? ORDER BY (estado = 'activa') DESC, (uid = ?) DESC LIMIT 1");
    $q->execute([$uid, $uid, $uid]);
    return $q->fetch() ?: null;
}

/** Otra fila activa para la misma persona y la misma hora (la creó el
 *  Mac antes de que llegara Cal.com, o al revés). */
function adr_cita_misma(PDO $db, ?string $cod, string $correo, string $inicio, string $excepto = ''): ?array {
    $q = $db->prepare("SELECT * FROM citas WHERE estado = 'activa' AND inicio = ? AND uid != ?
                       AND (correo = ? OR (? IS NOT NULL AND cod = ?)) ORDER BY (pagado_en IS NOT NULL) DESC, creado LIMIT 1");
    $q->execute([adr_inicio_madrid($inicio), $excepto, $correo, $cod, $cod]);
    return $q->fetch() ?: null;
}

/** Cubrir una cita con un pago anterior (crédito): la fila PAGADA pasa a
 *  la hora de la cita nueva y la cubre (cal_uid); el cobro nuevo, si lo
 *  había, se anula como 'credito'. Devuelve la fila pagada o null. */
function adr_aplica_credito(PDO $db, string $cod, array $nueva): ?array {
    $q = $db->prepare('SELECT * FROM creditos WHERE cod = ?');
    $q->execute([$cod]);
    $cr = $q->fetch();
    if (!$cr) return null;
    if (!empty($cr['hasta']) && substr((string)$nueva['inicio'], 0, 10) > $cr['hasta']) return null;
    $q = $db->prepare("SELECT * FROM citas WHERE uid = ? AND pagado_en IS NOT NULL AND reembolsado = 0");
    $q->execute([$cr['uid_pago']]);
    $pago = $q->fetch();
    if (!$pago) return null;
    /* 19-12: una sesión individual pagada no cubre una de pareja, ni al revés. */
    if (($pago['servicio'] ?? null) !== ($nueva['servicio'] ?? null)) return null;
    $cubre = $nueva['cal_uid'] ?? null ?: (($nueva['origen'] ?? '') === 'cal' ? $nueva['uid'] : null);
    $db->prepare("UPDATE citas SET inicio = ?, fin = ?, cal_uid = ?, estado = 'activa', anulada_por = NULL WHERE uid = ?")
       ->execute([$nueva['inicio'], adr_cita_fin($nueva), $cubre, $pago['uid']]);
    if (!empty($nueva['uid']) && $nueva['uid'] !== $pago['uid']) {
        $db->prepare("UPDATE citas SET estado = 'cancelada', anulada_por = 'credito', avisar_desde = NULL
                      WHERE uid = ? AND pagado_en IS NULL")->execute([$nueva['uid']]);
    }
    $db->prepare('DELETE FROM creditos WHERE cod = ?')->execute([$cod]);
    $q = $db->prepare('SELECT * FROM citas WHERE uid = ?');
    $q->execute([$pago['uid']]);
    return $q->fetch() ?: null;
}

/** Los correos de pago que esperaban (15 minutos después de reservar): los
 *  que siguen pendientes de verdad. Se llama desde el cron (`latido`) y
 *  desde `estado_pagos` (el Mac, cada 5 minutos). Devuelve cuántos salen. */
function adr_avisos_pago(PDO $db, array $ADR): int {
    $n = 0;
    $q = $db->query("SELECT * FROM citas WHERE avisar_desde IS NOT NULL AND avisado IS NULL");
    foreach ($q->fetchAll() as $c) {
        if (strtotime((string)$c['avisar_desde']) > time()) continue;
        $quita = fn() => $db->prepare('UPDATE citas SET avisar_desde = NULL WHERE uid = ?')->execute([$c['uid']]);
        /* Ya no hace falta: pagada, anulada, cancelada, o cubierta por un
           pago movido a la misma hora. (Una cita ya pasada sí se avisa, como
           antes al reservar: si no está pagada, hay que pagarla.) */
        if ($c['estado'] !== 'activa' || $c['pagado_en'] !== null) { $quita(); continue; }
        $otra = adr_cita_misma($db, $c['cod'], (string)$c['correo'], (string)$c['inicio'], (string)$c['uid']);
        if ($otra && $otra['pagado_en'] !== null) { $quita(); continue; }
        $r = adr_cita_avisa($ADR, $db, $c);
        if ($r['enviado'] || ($r['error'] ?? '') === 'en_cola') { $quita(); $n++; }
    }
    return $n;
}

/** La configuración de pagos: {stripe_clave, stripe_webhook, cal_secreto,
 *  slug, precio?, importe} descifrada, o null. */
function adr_pagos_cfg(array $ADR): ?array {
    if (array_key_exists('adr_pagos_cfg', $GLOBALS)) return $GLOBALS['adr_pagos_cfg'];
    $f = adr_db($ADR)->query("SELECT valor FROM ajustes WHERE clave = 'pagos_cfg'")->fetch();
    $claro = $f ? adr_descifra_ajuste($ADR, (string)$f['valor']) : null;
    $GLOBALS['adr_pagos_cfg'] = ($claro ? json_decode($claro, true) : null);
    adr_precio_50($ADR);
    return $GLOBALS['adr_pagos_cfg'];
}

/** 14-12: de 60 a 50 €, una sola vez (marca `precio_50_1412` en `ajustes`).
 *  - En la configuración: un evento a 60 € pasa a 50. Hasta la consola
 *    9331224a el campo del evento público mandaba siempre 60, así que un 60
 *    ahí no es una decisión de Adrián: es lo único que la consola sabía
 *    poner. Lo que se ponga después en la consola manda, también un 60.
 *  - Los cobros de 2027 sin pagar que se crearon a 60 € pasan a 50, y su
 *    página de pago de Stripe (que se creó con 60) se cierra: al abrir el
 *    enlace se crea otra con 50.
 *  - Si alguno ya se pagó a 60, no se toca: se apunta como último problema
 *    de pagos para que Adrián devuelva la diferencia. */
function adr_precio_50(array $ADR): void {
    static $dentro = false;
    if ($dentro) return;
    $dentro = true;
    try {
        $db = adr_db($ADR);
        if ($db->query("SELECT 1 FROM ajustes WHERE clave = 'precio_50_1412'")->fetch()) return;
        adr_pagos_tabla($db);
        $cfg = $GLOBALS['adr_pagos_cfg'] ?? null;
        $evs_cambiados = 0;
        if (is_array($cfg) && is_array($cfg['eventos'] ?? null)) {
            foreach ($cfg['eventos'] as $sl => $im) {
                /* 19-12: el de pareja es 60 € de verdad: no se toca. */
                if ((int)$im === ADR_IMPORTE_NUEVO_ANTES && !adr_es_pareja($cfg, (string)$sl)) { $cfg['eventos'][$sl] = ADR_IMPORTE_NUEVO; $evs_cambiados++; }
            }
            if ($evs_cambiados) adr_pagos_guarda($ADR, $cfg);
        }
        $desde = ADR_PRECIO_CAMBIO;
        $viejo = ADR_IMPORTE_NUEVO_ANTES;
        /* 19-12: solo los creados antes del 15-12 (los de 60 € de entonces) y
           nunca uno de pareja. */
        $q = $db->prepare("SELECT uid, checkout_id, checkout_caduca FROM citas WHERE importe = ? AND pagado_en IS NULL
                           AND estado = 'activa' AND substr(inicio, 1, 10) >= ? AND substr(creado, 1, 10) < '2026-12-15'
                           AND servicio IS NULL");
        $q->execute([$viejo, $desde]);
        $pend = $q->fetchAll();
        foreach ($pend as $c) {
            if (!empty($c['checkout_id']) && (int)$c['checkout_caduca'] > time() && !empty($cfg['stripe_clave'])) {
                adr_stripe($ADR, 'POST', '/v1/checkout/sessions/' . $c['checkout_id'] . '/expire');
            }
            $db->prepare("UPDATE citas SET importe = ?, checkout_id = NULL, checkout_url = NULL, checkout_caduca = NULL,
                          aviso_importe = REPLACE(aviso_importe, '($viejo €)', '(' || ? || ' €)') WHERE uid = ?")
               ->execute([ADR_IMPORTE_NUEVO, ADR_IMPORTE_NUEVO, $c['uid']]);
        }
        $q = $db->prepare("SELECT COUNT(*) FROM citas WHERE importe = ? AND pagado_en IS NOT NULL
                           AND estado = 'activa' AND substr(inicio, 1, 10) >= ? AND substr(creado, 1, 10) < '2026-12-15'
                           AND servicio IS NULL");
        $q->execute([$viejo, $desde]);
        $pagados = (int)$q->fetchColumn();
        if ($pagados) {
            adr_pagos_apunta_error($ADR, 'precio_50', $pagados . ' cobro(s) de 2027 ya pagado(s) a 60 €: el precio es 50 €, '
                . 'devuelve 10 € a cada uno desde Stripe (en Cobros salen con 60 €)');
        }
        $db->prepare("INSERT OR IGNORE INTO ajustes (clave, valor, puesto) VALUES ('precio_50_1412', ?, ?)")
           ->execute([json_encode(['eventos' => $evs_cambiados, 'pendientes' => count($pend), 'pagados_a_60' => $pagados]), date('c')]);
        if ($evs_cambiados || $pend) {
            adr_apunta($db, 'mac', 'pagos: de 60 a 50 € (' . $evs_cambiados . ' evento(s), ' . count($pend) . ' cobro(s) pendiente(s))');
        }
    } catch (Throwable $e) {
        error_log('adr precio_50: ' . $e->getMessage());
    } finally {
        $dentro = false;
    }
}

function adr_pagos_guarda(array $ADR, array $cfg): void {
    $GLOBALS['adr_pagos_cfg'] = $cfg;
    adr_db($ADR)->prepare("INSERT INTO ajustes (clave, valor, puesto) VALUES ('pagos_cfg', ?, ?)
                           ON CONFLICT(clave) DO UPDATE SET valor = excluded.valor, puesto = excluded.puesto")
        ->execute([adr_cifra_ajuste($ADR, json_encode($cfg)), date('c')]);
}

function adr_pagos_apunta_error(array $ADR, string $que, string $detalle = ''): void {
    error_log("adr pagos: $que $detalle");
    adr_db($ADR)->prepare("INSERT INTO ajustes (clave, valor, puesto) VALUES ('pagos_ultimo_error', ?, ?)
                           ON CONFLICT(clave) DO UPDATE SET valor = excluded.valor, puesto = excluded.puesto")
        ->execute([json_encode(['fecha' => date('c'), 'error' => $que, 'detalle' => mb_substr($detalle, 0, 300)],
                               JSON_UNESCAPED_UNICODE), date('c')]);
}

function adr_pagos_url(array $ADR, string $token): string {
    return rtrim($ADR['sitio'], '/') . '/pagar.php?t=' . $token;
}

function adr_pagos_token(): string {
    return rtrim(strtr(base64_encode(random_bytes(24)), '+/', '-_'), '=');
}

/** «miércoles 22 de octubre» y «18:00», en hora de Madrid. */
function adr_dia_hora(string $iso): array {
    $d = new DateTime($iso);
    $d->setTimezone(new DateTimeZone('Europe/Madrid'));
    $dias = ['domingo', 'lunes', 'martes', 'miércoles', 'jueves', 'viernes', 'sábado'];
    $meses = ['enero', 'febrero', 'marzo', 'abril', 'mayo', 'junio', 'julio', 'agosto',
              'septiembre', 'octubre', 'noviembre', 'diciembre'];
    return [$dias[(int)$d->format('w')] . ' ' . (int)$d->format('j') . ' de ' . $meses[(int)$d->format('n') - 1],
            $d->format('H:i')];
}

/* 04-12: las sesiones duran 50 minutos (decisión de Adrián). Es lo que
   dicen los correos y lo que se usa cuando una cita no trae su hora de
   fin. Si Cal.com manda el fin del evento, manda el fin. */
const ADR_SESION_MIN = 50;

/** Cuándo acaba la cita (ISO, hora de Madrid): su `fin` si es creíble
 *  (de 15 minutos a 3 horas después del inicio), o inicio + 50 minutos. */
function adr_cita_fin(array $cita): string {
    $ini = strtotime((string)($cita['inicio'] ?? ''));
    $fin = !empty($cita['fin']) ? strtotime((string)$cita['fin']) : false;
    if ($ini !== false && $fin !== false && $fin - $ini >= 15 * 60 && $fin - $ini <= 180 * 60) return adr_inicio_madrid((string)$cita['fin']);
    return adr_inicio_madrid(date('c', ($ini ?: time()) + adr_cita_minutos($cita) * 60));
}

/** El fin que trae una petición (endTime de Cal.com o `fin` del Mac), ya
 *  en hora de Madrid, o null si no viene o no se entiende. */
function adr_fin_de(?string $iso): ?string {
    $iso = trim((string)$iso);
    if ($iso === '' || strtotime($iso) === false) return null;
    return adr_inicio_madrid($iso);
}

function adr_inicio_madrid(string $iso): string {
    $d = new DateTime($iso);
    $d->setTimezone(new DateTimeZone('Europe/Madrid'));
    return $d->format('c');
}

/** Crea la cita (o devuelve la que ya hay con ese uid). */
function adr_cita_crea(PDO $db, string $uid, ?string $cod, string $correo, string $inicio, int $importe,
                       string $origen, ?string $nombre = null, ?string $fin = null, ?string $servicio = null): array {
    $q = $db->prepare('SELECT * FROM citas WHERE uid = ?');
    $q->execute([$uid]);
    if ($f = $q->fetch()) return $f;
    $servicio = in_array($servicio, ['pareja', 'tercero'], true) ? $servicio : null;
    $db->prepare('INSERT INTO citas (uid, cod, correo, inicio, importe, token, origen, creado, nombre, fin, servicio)
                  VALUES (?,?,?,?,?,?,?,?,?,?,?)')
       ->execute([$uid, $cod, $correo, $inicio, $importe, adr_pagos_token(), $origen, date('c'),
                  $nombre !== null ? mb_substr(trim($nombre), 0, 80) : null,
                  adr_cita_fin(['inicio' => $inicio, 'fin' => $fin, 'servicio' => $servicio]), $servicio]);
    $q->execute([$uid]);
    return $q->fetch();
}

/** Llamada a la API de Stripe (formulario). */
function adr_stripe(array $ADR, string $metodo, string $ruta, array $campos = []): array {
    $cfg = adr_pagos_cfg($ADR);
    if (!$cfg || empty($cfg['stripe_clave'])) return [0, ['error' => ['message' => 'sin clave de Stripe']]];
    $base = $ADR['stripe_api'] ?? 'https://api.stripe.com';
    $url = $base . $ruta . ($metodo === 'GET' && $campos ? '?' . http_build_query($campos) : '');
    $h = curl_init($url);
    curl_setopt_array($h, [CURLOPT_CUSTOMREQUEST => $metodo, CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $cfg['stripe_clave'], 'Stripe-Version: 2024-06-20'],
        CURLOPT_CONNECTTIMEOUT => 8, CURLOPT_TIMEOUT => 20]);
    if ($metodo === 'POST') curl_setopt($h, CURLOPT_POSTFIELDS, http_build_query($campos));
    $r = curl_exec($h);
    $c = (int)curl_getinfo($h, CURLINFO_HTTP_CODE);
    $e = curl_error($h);
    curl_close($h);
    return [$c, $r === false ? ['error' => ['message' => $e]] : (json_decode((string)$r, true) ?: [])];
}

/** El precio «Sesión individual» (30 €, pago único) por su lookup_key.
 *  Si no existe, lo crea (y el producto, o reutiliza uno con ese nombre).
 *  Idempotente. Devuelve [price_id, error]. */
function adr_stripe_precio(array $ADR, int $importe = 30): array {
    [$c, $j] = adr_stripe($ADR, 'GET', '/v1/prices', ['lookup_keys' => ['sesion_individual'], 'active' => 'true', 'limit' => 1]);
    if ($c === 200 && !empty($j['data'][0]['id'])) return [$j['data'][0]['id'], null];
    if ($c !== 200) return [null, $j['error']['message'] ?? ('HTTP ' . $c)];
    $prod = null;
    [$c, $j] = adr_stripe($ADR, 'GET', '/v1/products', ['active' => 'true', 'limit' => 100]);
    foreach (($c === 200 ? ($j['data'] ?? []) : []) as $p) {
        if (trim((string)($p['name'] ?? '')) === 'Sesión individual') { $prod = $p['id']; break; }
    }
    if (!$prod) {
        [$c, $j] = adr_stripe($ADR, 'POST', '/v1/products', ['name' => 'Sesión individual']);
        if ($c !== 200 || empty($j['id'])) return [null, $j['error']['message'] ?? ('HTTP ' . $c)];
        $prod = $j['id'];
    }
    [$c, $j] = adr_stripe($ADR, 'POST', '/v1/prices', ['product' => $prod, 'currency' => 'eur',
        'unit_amount' => $importe * 100, 'lookup_key' => 'sesion_individual', 'transfer_lookup_key' => 'true']);
    if ($c !== 200 || empty($j['id'])) return [null, $j['error']['message'] ?? ('HTTP ' . $c)];
    return [$j['id'], null];
}

/** Qué permisos le faltan a la clave restringida. Se pregunta a Stripe
 *  con peticiones que no crean ni cambian nada: una sesión de pago sin
 *  artículos, o actualizar un objeto que no existe. Si la clave tiene el
 *  permiso, Stripe contesta 400 o 404 (petición mala); si no, 403
 *  «does not have the required permissions». Devuelve la lista de lo
 *  que falta, en palabras del panel de Stripe. */
function adr_stripe_permisos(array $ADR): array {
    $pruebas = [
        ['Checkout Sessions (Escritura)', 'POST', '/v1/checkout/sessions', ['mode' => 'payment']],
        ['Customers (Escritura)', 'POST', '/v1/customers/cus_adr_prueba_permisos', ['name' => 'x']],
        ['Products (Escritura)', 'POST', '/v1/products/prod_adr_prueba_permisos', ['name' => 'x']],
        ['Prices (Escritura)', 'POST', '/v1/prices/price_adr_prueba_permisos', ['nickname' => 'x']],
        ['PaymentIntents (Lectura)', 'GET', '/v1/payment_intents', ['limit' => 1]],
        ['Charges (Lectura)', 'GET', '/v1/charges', ['limit' => 1]],
        ['Balance (Lectura)', 'GET', '/v1/balance_transactions', ['limit' => 1]],
    ];
    $faltan = []; $raro = null;
    foreach ($pruebas as [$nombre, $metodo, $ruta, $campos]) {
        [$c, $j] = adr_stripe($ADR, $metodo, $ruta, $campos);
        $m = (string)($j['error']['message'] ?? '');
        if ($c === 403 || stripos($m, 'required permissions') !== false) $faltan[] = $nombre;
        elseif ($c === 401) return ['clave_valida' => false, 'faltan' => [], 'detalle' => $m ?: 'Stripe no acepta la clave'];
        elseif ($c === 0 && !$raro) $raro = $m ?: 'sin respuesta de Stripe';
    }
    return ['clave_valida' => true, 'faltan' => $faltan, 'detalle' => $raro];
}

/** El cliente de Stripe con el nombre y el correo del invitado: la
 *  directora ve quién pagó, sin ningún código. Se reutiliza por correo. */
function adr_stripe_cliente(array $ADR, PDO $db, array $cita): ?string {
    if (!empty($cita['cliente'])) return $cita['cliente'];
    [$c, $j] = adr_stripe($ADR, 'GET', '/v1/customers', ['email' => $cita['correo'], 'limit' => 1]);
    $id = ($c === 200 && !empty($j['data'][0]['id'])) ? $j['data'][0]['id'] : null;
    if ($id && !empty($cita['nombre']) && empty($j['data'][0]['name'])) {
        adr_stripe($ADR, 'POST', '/v1/customers/' . $id, ['name' => $cita['nombre']]);
    }
    if (!$id) {
        [$c, $j] = adr_stripe($ADR, 'POST', '/v1/customers', array_filter(['email' => $cita['correo'],
            'name' => $cita['nombre'] ?? null]));
        $id = ($c === 200 && !empty($j['id'])) ? $j['id'] : null;
    }
    if ($id) $db->prepare('UPDATE citas SET cliente = ? WHERE uid = ?')->execute([$id, $cita['uid']]);
    return $id;
}

/** «Sesión individual · 15/10/2026 18:00», en hora de Madrid. */
function adr_cita_descripcion(array $cita): string {
    $d = new DateTime($cita['inicio']);
    $d->setTimezone(new DateTimeZone('Europe/Madrid'));
    return adr_cita_nombre($cita) . ' · ' . $d->format('d/m/Y H:i');
}

/** La comisión de Stripe de un pago (en €), de su balance transaction. */
function adr_stripe_comision(array $ADR, string $pi): ?float {
    if (!str_starts_with($pi, 'pi_')) return null;
    [$c, $j] = adr_stripe($ADR, 'GET', '/v1/payment_intents/' . $pi, ['expand' => ['latest_charge.balance_transaction']]);
    $fee = $j['latest_charge']['balance_transaction']['fee'] ?? null;
    return ($c === 200 && $fee !== null) ? round($fee / 100, 2) : null;
}

/** La sesión de pago de Stripe de una cita: la que hay si sigue viva, o
 *  una nueva. Un pago = una cita: nunca se juntan sesiones. Devuelve
 *  [url, error]. */
function adr_cita_checkout(array $ADR, PDO $db, array $cita): array {
    if ($cita['checkout_url'] && (int)$cita['checkout_caduca'] > time() + 300) return [$cita['checkout_url'], null];
    $cfg = adr_pagos_cfg($ADR) ?: [];
    $vuelta = adr_pagos_url($ADR, $cita['token']);
    $meta = ['cod_web' => (string)($cita['cod'] ?? ''), 'reserva_uid' => $cita['uid'], 'inicio' => $cita['inicio']];
    $desc = adr_cita_descripcion($cita);
    $campos = ['mode' => 'payment', 'locale' => 'es',
               'success_url' => $vuelta . '&ok={CHECKOUT_SESSION_ID}', 'cancel_url' => $vuelta,
               'expires_at' => time() + 23 * 3600, 'metadata' => $meta,
               'payment_intent_data' => ['metadata' => $meta, 'description' => $desc],
               'client_reference_id' => $cita['uid'],
               /* Solo tarjeta: Apple Pay y Google Pay van dentro. Fuera Klarna
                  (pagar a plazos una sesión de terapia no) y los métodos de
                  otros países que Stripe enseña por defecto. */
               'payment_method_types' => ['card']];
    $cliente = adr_stripe_cliente($ADR, $db, $cita);
    if ($cliente) $campos['customer'] = $cliente; else $campos['customer_email'] = $cita['correo'];
    $precio = $cfg['precio'] ?? null;
    if (!$precio && (int)$cita['importe'] === (int)($cfg['importe'] ?? 30)) {
        [$precio, $e] = adr_stripe_precio($ADR, (int)($cfg['importe'] ?? 30));
        if ($precio) { $cfg['precio'] = $precio; adr_pagos_guarda($ADR, $cfg); }
    }
    if ($precio && (int)$cita['importe'] === (int)($cfg['importe'] ?? 30) && ($cita['servicio'] ?? null) === null) {
        $campos['line_items'] = [['price' => $precio, 'quantity' => 1]];
    } else {
        $campos['line_items'] = [['quantity' => 1, 'price_data' => ['currency' => 'eur',
            'unit_amount' => (int)$cita['importe'] * 100, 'product_data' => ['name' => adr_cita_nombre($cita)]]]];
    }
    [$c, $j] = adr_stripe($ADR, 'POST', '/v1/checkout/sessions', $campos);
    if ($c !== 200 || empty($j['url'])) {
        $m = $j['error']['message'] ?? ('HTTP ' . $c);
        adr_pagos_apunta_error($ADR, 'stripe_checkout', $m);
        return [null, $m];
    }
    /* Si Stripe deja crear el pago, el último problema ya no está vigente. */
    $db->exec("DELETE FROM ajustes WHERE clave = 'pagos_ultimo_error'");
    $db->prepare('UPDATE citas SET checkout_id = ?, checkout_url = ?, checkout_caduca = ? WHERE uid = ?')
       ->execute([$j['id'], $j['url'], (int)($j['expires_at'] ?? time() + 23 * 3600), $cita['uid']]);
    return [$j['url'], null];
}

function adr_cita_pagada(PDO $db, string $uid, string $ref, ?string $cuando = null): void {
    $db->exec("DELETE FROM ajustes WHERE clave = 'pagos_ultimo_error'");
    $db->prepare('UPDATE citas SET pagado_en = COALESCE(pagado_en, ?), pago_ref = COALESCE(pago_ref, ?) WHERE uid = ?')
       ->execute([$cuando ?: date('c'), $ref, $uid]);
}

/** «online» o «presencial», de lo que manda Cal.com en la reserva. */
function adr_cita_lugar(array $p): ?string {
    $l = strtolower(is_string($p['location'] ?? null) ? $p['location'] : '');
    if (!empty($p['videoCallData']['url']) || preg_match('/meet|video|zoom|daily|integrations:|https?:/', $l)) return 'online';
    return $l !== '' ? 'presencial' : null;
}

/** El correo de «tu sesión está reservada · falta el pago», al momento.
 *  Tiene que parecer lo que es: un correo de una consulta de verdad. Con
 *  el detalle de la cita, quién atiende, por qué Stripe, qué pasa si hay
 *  que cambiarla y a quién escribir. */
function adr_cita_avisa(array $ADR, PDO $db, array $cita): array {
    [$dia, $hora] = adr_dia_hora($cita['inicio']);
    $anio = (new DateTime($cita['inicio']))->setTimezone(new DateTimeZone('Europe/Madrid'))->format('Y');
    $url = adr_pagos_url($ADR, $cita['token']);
    $imp = (int)$cita['importe'];
    $pila = trim(explode(' ', trim((string)($cita['nombre'] ?? '')))[0] ?? '');
    $pila = $pila !== '' ? mb_convert_case(mb_strtolower($pila), MB_CASE_TITLE) : '';
    $lugar = match ($cita['lugar'] ?? null) {
        'online' => 'Videollamada (Google Meet). El enlace está en la invitación de calendario.',
        'presencial' => 'Presencial, en el centro sanitario Neurococos (Gandia).',
        default => null,
    };
    $h = fn($x) => htmlspecialchars((string)$x, ENT_QUOTES);
    $fila = fn($k, $v) => '<tr><td style="padding:9px 0;color:#6C6963;width:92px;vertical-align:top;border-top:1px solid #EEECE7">' . $k
        . '</td><td style="padding:9px 0;vertical-align:top;border-top:1px solid #EEECE7;font-weight:600">' . $v . '</td></tr>';
    /* «Pago pendiente» lo primero (15-10): al lado de la confirmación de
       Cal.com, este es el correo del PAGO, y en el móvil el final del
       asunto se corta. */
    $asunto = 'Pago pendiente · sesión del ' . $dia . ' a las ' . $hora;

    $html = '<p style="margin:0 0 14px;font-size:22px;line-height:1.25;font-weight:700;color:#173F58">Falta el pago de tu sesión</p>'
        . '<p style="margin:0 0 18px">' . ($pila !== '' ? 'Hola, ' . $h($pila) . ':<br>' : '')
        . 'Tu sesión está reservada. Para dejarla confirmada solo falta el pago: puedes hacerlo ahora o en cualquier momento antes de la sesión.</p>'
        . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="font-size:15.5px;line-height:1.4">'
        . $fila('Sesión', adr_cita_nombre_min($cita))
        . $fila('Fecha', $h(mb_strtoupper(mb_substr($dia, 0, 1)) . mb_substr($dia, 1)) . ' de ' . $anio)
        . $fila('Hora', $hora . ' <span style="font-weight:400;color:#6C6963">(hora peninsular)</span>')
        . ($lugar ? $fila('Dónde', $h($lugar)) : '')
        . $fila('Importe', $imp . ',00 € <span style="font-weight:400;color:#6C6963">(exento de IVA)</span>')
        . '</table>'
        . adr_correo_boton($url, 'Pagar ' . $imp . ' €')
        . '<p style="margin:0 0 20px;font-size:14px;color:#6C6963">Con tarjeta, Apple Pay o Google Pay, en la página de pago de Stripe. '
        . 'Nadie aquí ve los datos de tu tarjeta. El recibo te llega por correo.</p>'
        . '<p style="margin:0 0 6px;font-weight:700">Si necesitas cambiarla o cancelarla</p>'
        . '<p style="margin:0 0 18px">Hazlo desde el correo de confirmación de la reserva, o contesta a este correo. '
        . 'Hasta 24 horas antes, sin coste (si ya habías pagado, se te devuelve). Con menos de 24 horas, o si no te presentas, la sesión se cobra, salvo causa justificada.</p>'
        . '<p style="margin:0 0 18px">Si ya la has pagado, no tienes que hacer nada más. Si no has reservado tú esta sesión, contesta a este correo y lo miro.</p>'
        . '<p style="margin:0">Un saludo,</p>'
        . '<p style="margin:4px 0 0"><strong>Adrián Cuñat Andrés</strong><br>'
        . '<span style="color:#6C6963;font-size:14.5px">Psicólogo colegiado nº CM03836<br>'
        . '<a href="mailto:hola@adricamente.com" style="color:#1F5474">hola@adricamente.com</a> · '
        . '<a href="https://adricamente.com" style="color:#1F5474">adricamente.com</a></span></p>';

    $texto = ($pila !== '' ? "Hola, $pila:\n\n" : '')
        . "Falta el pago de tu sesión. Tu sesión está reservada; para dejarla confirmada solo falta el pago: puedes hacerlo ahora o en cualquier momento antes de la sesión.\n\n"
        . "Sesión: " . adr_cita_nombre_min($cita) . "\n"
        . "Fecha: $dia de $anio\nHora: $hora (hora peninsular)\n"
        . ($lugar ? "Dónde: $lugar\n" : '')
        . "Importe: $imp,00 € (exento de IVA)\n\n"
        . "Pagar $imp € (tarjeta, Apple Pay o Google Pay, en la página de pago segura de Stripe):\n$url\n\n"
        . "Si necesitas cambiarla o cancelarla, hazlo desde el correo de confirmación de la reserva o contesta a este correo. "
        . "Hasta 24 horas antes, sin coste (si ya habías pagado, se te devuelve). Con menos de 24 horas, o si no te presentas, la sesión se cobra, salvo causa justificada.\n\n"
        . "Si ya la has pagado, no tienes que hacer nada más.\n\n"
        . "Un saludo,\nAdrián Cuñat Andrés\nPsicólogo colegiado nº CM03836\nhola@adricamente.com · adricamente.com\n\n"
        . "--\nAdrián Cuñat Andrés, psicólogo colegiado nº CM03836, centro sanitario Neurococos (Gandia). "
        . "Los pagos y las facturas son de Clínica Neurococos. Este correo no es un canal de urgencias: si estás en peligro, llama al 024 o al 112 (fuera de España, al 112).\n";

    $r = adr_manda($ADR, $cita['correo'], $asunto, $texto,
                   adr_correo_marco($asunto, $html, 'Tu sesión está reservada. Puedes pagarla con tarjeta, Apple Pay o Google Pay.'),
                   'cita', $cita['cod'], 'Adrián Cuñat · adricamente');
    if ($r['enviado'] || ($r['error'] ?? '') === 'en_cola') {
        $db->prepare('UPDATE citas SET avisado = ? WHERE uid = ?')->execute([date('c'), $cita['uid']]);
    }
    return $r;
}

/* --- El recordatorio de la víspera, desde el portal (17-10) ---------------
   Antes lo mandaba el Mac, y con el Mac cerrado no salía. Ahora lo manda
   el portal la tarde anterior (de 18:00 a 23:00), con el cron cada 15
   minutos: uno por cita, con la hora, dónde, si falta el pago (y el botón
   para pagar) y si tiene algo en su cuenta para antes (cuántas cosas, no
   cuáles). Nada clínico. Si el Mac ya lo había mandado (`vispera_enviada`),
   no sale otro. */
const ADR_VISPERA_DESDE = '2026-10-19';   // el primer día que lo manda el portal

function adr_visperas(PDO $db, array $ADR, ?DateTimeImmutable $ahora = null): int {
    adr_pagos_tabla($db);
    $tz = new DateTimeZone('Europe/Madrid');
    $ahora = $ahora ? $ahora->setTimezone($tz) : new DateTimeImmutable('now', $tz);
    $hoy = $ahora->format('Y-m-d');
    if ($hoy < ADR_VISPERA_DESDE || (int)$ahora->format('G') < 18 || (int)$ahora->format('G') >= 23) return 0;
    $manana = $ahora->modify('+1 day')->format('Y-m-d');
    $q = $db->prepare("SELECT * FROM citas WHERE estado = 'activa' AND vispera IS NULL AND inicio >= ? AND inicio <= ?");
    $q->execute([$hoy, $manana . 'T99']);
    $n = 0;
    foreach ($q->fetchAll() as $c) {
        try { $ini = (new DateTimeImmutable($c['inicio']))->setTimezone($tz); } catch (Throwable $e) { continue; }
        if ($ini->format('Y-m-d') !== $manana) continue;
        /* Reservada hace un rato: la confirmación de Cal.com y el correo de
           pago acaban de llegar; otro más sobra. */
        if (strtotime((string)$c['creado']) > time() - 6 * 3600) {
            $db->prepare('UPDATE citas SET vispera = ? WHERE uid = ?')->execute(['omitido:reciente', $c['uid']]);
            continue;
        }
        $r = adr_cita_vispera($ADR, $db, $c);
        if (!empty($r['enviado']) || ($r['error'] ?? '') === 'en_cola') $n++;
    }
    return $n;
}

function adr_cita_vispera(array $ADR, PDO $db, array $cita): array {
    [$dia, $hora] = adr_dia_hora($cita['inicio']);
    $pila = trim(explode(' ', trim((string)($cita['nombre'] ?? '')))[0] ?? '');
    $pila = $pila !== '' ? mb_convert_case(mb_strtolower($pila), MB_CASE_TITLE) : '';
    $lugar = match ($cita['lugar'] ?? null) {
        'online' => 'Videollamada (Google Meet). El enlace está en la invitación de calendario.',
        'presencial' => 'Presencial, en el centro sanitario Neurococos (Gandia).',
        default => null,
    };
    $pagada = $cita['pagado_en'] !== null;
    $url = $pagada ? null : adr_pagos_url($ADR, $cita['token']);
    $imp = (int)$cita['importe'];
    /* Lo que tiene pendiente en su cuenta: cuántas cosas, nunca cuáles.
       Lo que es para consultar (la rueda, una guía) no es «una cosa»
       pendiente (30-10): se filtra en PHP y no con json_extract porque
       el SQLite del alojamiento no tiene por qué traer JSON1. */
    $pend = 0;
    if ($cita['cod']) {
        require_once __DIR__ . '/herramientas.php';
        $t = $db->prepare("SELECT t.tipo, t.plantilla, t.rol, t.hasta, t.creado FROM tareas t JOIN pacientes p ON p.cod = t.cod AND p.activado IS NOT NULL
                           WHERE t.cod = ? AND t.hecho IS NULL AND (t.caduca IS NULL OR t.caduca = '' OR substr(t.caduca, 1, 10) >= ?)");
        $t->execute([$cita['cod'], (new DateTime('now', new DateTimeZone('Europe/Madrid')))->format('Y-m-d')]);
        /* 12-11: ni una herramienta de «Mis herramientas» (adr_es_consulta). */
        $pend = count(array_filter($t->fetchAll(), fn($x) => !adr_es_consulta($x)));
    }
    $h = fn($x) => htmlspecialchars((string)$x, ENT_QUOTES);
    $fila = fn($k, $v) => '<tr><td style="padding:9px 0;color:#6C6963;width:92px;vertical-align:top;border-top:1px solid #EEECE7">' . $k
        . '</td><td style="padding:9px 0;vertical-align:top;border-top:1px solid #EEECE7;font-weight:600">' . $v . '</td></tr>';
    $asunto = 'Recordatorio · tu sesión de mañana a las ' . $hora;
    $cuenta = rtrim($ADR['sitio'], '/');
    $algo = $pend === 1 ? 'una cosa' : "$pend cosas";

    $html = '<p style="margin:0 0 14px;font-size:22px;line-height:1.25;font-weight:700;color:#173F58">Mañana tienes sesión</p>'
        . '<p style="margin:0 0 18px">' . ($pila !== '' ? 'Hola, ' . $h($pila) . ':<br>' : '') . 'Te recuerdo tu sesión de mañana.</p>'
        . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="font-size:15.5px;line-height:1.4">'
        . $fila('Fecha', $h(mb_strtoupper(mb_substr($dia, 0, 1)) . mb_substr($dia, 1)))
        . $fila('Hora', $hora . ' <span style="font-weight:400;color:#6C6963">(hora peninsular)</span>')
        . ($lugar ? $fila('Dónde', $h($lugar)) : '')
        . $fila('Pago', $pagada ? 'Pagada ✓' : 'Pendiente · ' . $imp . ',00 €')
        . '</table>'
        . ($pagada ? '' : adr_correo_boton($url, 'Pagar ' . $imp . ' €')
            . '<p style="margin:0 0 18px;font-size:14px;color:#6C6963">Con tarjeta, Apple Pay o Google Pay. Si ya la has pagado, no hagas caso a esto.</p>')
        . ($pend ? '<p style="margin:18px 0 6px;font-weight:700">Para antes de la sesión</p>'
            . '<p style="margin:0 0 12px">Tienes ' . $algo . ' en tu cuenta. Te lleva unos minutos y así la aprovechamos mejor.</p>'
            . ($pagada ? adr_correo_boton($cuenta, 'Entrar en mi cuenta')
                       : '<p style="margin:0 0 18px"><a href="' . $h($cuenta) . '" style="color:#1F5474;font-weight:700">Entrar en mi cuenta</a></p>') : '')
        . '<p style="margin:18px 0 18px">Si al final no puedes, avísame cuanto antes contestando a este correo. '
        . 'Con menos de 24 horas, o si no te presentas, la sesión se cobra, salvo causa justificada.</p>'
        . '<p style="margin:0">Un saludo,</p>'
        . '<p style="margin:4px 0 0"><strong>Adrián Cuñat Andrés</strong><br>'
        . '<span style="color:#6C6963;font-size:14.5px">Psicólogo colegiado nº CM03836<br>'
        . '<a href="mailto:hola@adricamente.com" style="color:#1F5474">hola@adricamente.com</a> · '
        . '<a href="https://adricamente.com" style="color:#1F5474">adricamente.com</a></span></p>';

    $texto = ($pila !== '' ? "Hola, $pila:\n\n" : '') . "Te recuerdo tu sesión de mañana.\n\n"
        . "Fecha: $dia\nHora: $hora (hora peninsular)\n" . ($lugar ? "Dónde: $lugar\n" : '')
        . 'Pago: ' . ($pagada ? "pagada\n" : "pendiente ($imp,00 €)\n")
        . ($pagada ? '' : "\nPagar $imp € (tarjeta, Apple Pay o Google Pay):\n$url\n")
        . ($pend ? "\nPara antes de la sesión: tienes $algo en tu cuenta. Te lleva unos minutos.\n$cuenta\n" : '')
        . "\nSi al final no puedes, avísame cuanto antes contestando a este correo. Con menos de 24 horas, o si no te presentas, la sesión se cobra, salvo causa justificada.\n\n"
        . "Un saludo,\nAdrián Cuñat Andrés\nPsicólogo colegiado nº CM03836\nhola@adricamente.com · adricamente.com\n\n"
        . "--\nAdrián Cuñat Andrés, psicólogo colegiado nº CM03836, centro sanitario Neurococos (Gandia). "
        . "Este correo no es un canal de urgencias: si estás en peligro, llama al 024 o al 112 (fuera de España, al 112).\n";

    $r = adr_manda($ADR, $cita['correo'], $asunto, $texto,
                   adr_correo_marco($asunto, $html, 'Mañana a las ' . $hora . '. ' . ($pagada ? 'Ya está pagada.' : 'Falta el pago.')),
                   'vispera', $cita['cod'], 'Adrián Cuñat · adricamente');
    if (!empty($r['enviado']) || ($r['error'] ?? '') === 'en_cola') {
        $db->prepare('UPDATE citas SET vispera = ? WHERE uid = ?')->execute([date('c'), $cita['uid']]);
        /* Ya le ha llegado «tienes algo en tu cuenta»: que el aviso suelto no repita. */
        if ($pend && $cita['cod']) $db->prepare('UPDATE pacientes SET ultimo_aviso = ? WHERE cod = ?')->execute([adr_ahora(), $cita['cod']]);
    }
    return $r;
}

/** Si no se puede abrir el pago, Adrián se entera al momento por correo,
 *  con el motivo que da Stripe (nada clínico: ni nombre ni correo del
 *  paciente). Como mucho uno cada media hora. */
function adr_pagos_alerta(array $ADR, PDO $db, string $motivo): void {
    if (!adr_freno($db, 'alerta_pago', 1, 1800)) return;
    $a = (string)((adr_google_cred($ADR) ?: [])['remite'] ?? ($ADR['remite'] ?? 'hola@adricamente.com'));
    $t = "Un paciente ha abierto su enlace de pago y Stripe no ha dejado crear el pago.\n\n"
       . "Motivo que da Stripe:\n$motivo\n\n"
       . "Lo más habitual: a la clave restringida le falta un permiso (en Stripe, Desarrolladores → Claves de API → la clave → Editar). "
       . "Necesita, en Escritura: Checkout Sessions, Customers, Products y Prices; en Lectura: PaymentIntents, Charges y Balance. "
       . "Al guardar, la clave no cambia: no hay que volver a pegarla. En la consola, «Comprobar permisos» dice si falta alguno.\n\n"
       . "Lo verás también en la consola, en «Cobro con Stripe».\n";
    adr_manda($ADR, $a, 'Aviso del portal: un pago no se ha podido abrir', $t,
              adr_correo_marco('Un pago no se ha podido abrir', adr_correo_t('Un pago no se ha podido abrir')
                  . adr_correo_p(nl2br(htmlspecialchars($t))), 'Stripe no ha dejado crear el pago: ' . mb_substr($motivo, 0, 80), true),
              'alerta');
}

/** Firma de Stripe: «t=…,v1=…», HMAC-SHA256 de «t.cuerpo», 5 minutos. */
function adr_stripe_firma_ok(string $cabecera, string $cuerpo, string $secreto, int $tolerancia = 300): bool {
    $t = null; $v1 = [];
    foreach (explode(',', $cabecera) as $p) {
        [$k, $v] = array_pad(explode('=', trim($p), 2), 2, '');
        if ($k === 't') $t = (int)$v;
        if ($k === 'v1') $v1[] = $v;
    }
    if (!$t || !$v1 || abs(time() - $t) > $tolerancia) return false;
    $esperado = hash_hmac('sha256', $t . '.' . $cuerpo, $secreto);
    foreach ($v1 as $v) if (hash_equals($esperado, $v)) return true;
    return false;
}
