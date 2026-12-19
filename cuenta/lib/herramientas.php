<?php
if (!defined('ADR_DENTRO')) { http_response_code(404); exit; }
/* Herramientas que viven (17-10, tarde).
   ---------------------------------------------------------------------
   Hasta hoy, una herramienta se rellenaba y se enviaba UNA vez, y lo
   enviado quedaba de solo lectura. Eso vale para una ficha de una
   sesión, no para cómo se usan de verdad:

     · el plan de seguridad crece con la terapia (una persona nueva a la
       que llamar, una estrategia que ya no sirve): es un documento VIVO,
       que se edita siempre y se tiene a un toque;
     · la tarjeta diaria, el autorregistro o el diario de pánico son
       REGISTROS: una entrada cada día (o cada vez que pasa algo), con lo
       anterior plegado por semanas.

   Y a Adrián no le sirve un aviso por cada entrada: le sirve saber,
   antes de cada sesión, qué se ha hecho. Eso es `adr_antes_sesion`,
   que alimenta la consola y el correo de la mañana.

   El servidor sigue sin leer nada: sabe qué herramienta es (el título y
   el id, como antes), de qué día es una entrada y cuándo se cambió un
   documento. Lo escrito va sellado. */

/* El modo por defecto de cada herramienta del catálogo. El catálogo
   puede traer su propio `modo`, que manda; esto cubre lo que ya estaba
   asignado y el catálogo de hoy. */
const ADR_MODOS = [
    'plan-seguridad' => 'vivo', 'pu-4-1' => 'vivo', 'pu-4-2' => 'vivo', 'pu-9-1' => 'vivo',
    'pu-11-1' => 'vivo', 'pu-13-2' => 'vivo',
    'tarjeta-diaria' => 'registro', 'autorregistro' => 'registro', 'reestructuracion' => 'registro',
    'diario-panico' => 'registro', 'reparto-merito' => 'registro', 'tarde-y-sueno' => 'registro',
    'dormir-mejor' => 'registro', 'pu-3-5' => 'registro', 'pu-5-1' => 'registro', 'pu-6-1' => 'registro',
    'pu-7-1' => 'registro', 'pu-8-1' => 'registro', 'pu-8-2' => 'registro', 'pu-9-2' => 'registro',
    'pu-10-2' => 'registro', 'pu-11-2' => 'registro',
];

function adr_modo_valido($m): ?string {
    return in_array($m, ['una', 'vivo', 'registro'], true) ? $m : null;
}

/* Lo que es para consultar (30-10). Hasta el 29-10 una lectura (una guía)
   era «de una vez»: salía pendiente hasta pulsar «Ya lo he leído», contaba
   en el globo, en la víspera y en «Antes de la sesión». Adrián: «la rueda
   no se rellena; es para que la conozcan. Es una herramienta, no una
   tarea». Desde hoy TODA herramienta de `tipo: "lectura"` es «vivo»
   (siempre a mano, en «Mis herramientas» desde el 11-11) y no cuenta como pendiente en
   ningún sitio. Vale también para lo ya asignado: se decide al leer la
   fila, no al guardarla.
   ADR_SIEMPRE_A_MANO cubre la rueda por su id aunque una asignación vieja
   no dijera bien su tipo (26-10). */
const ADR_SIEMPRE_A_MANO = ['rueda-emociones'];

/** ¿Es para consultar? Mira la plantilla guardada: la definición entera
 *  si va en claro, o el resguardo (id y tipo) si va sellada. */
function adr_es_lectura(array $t): bool {
    if (($t['tipo'] ?? '') !== 'herramienta') return false;
    $def = json_decode((string)($t['plantilla'] ?? ''), true);
    if (!is_array($def)) return false;
    return ($def['tipo'] ?? '') === 'lectura' || in_array((string)($def['id'] ?? ''), ADR_SIEMPRE_A_MANO, true);
}

/** El modo de una herramienta: el que diga el catálogo o, si no, el de
 *  siempre para ese id. Lo de lectura, siempre «vivo». */
function adr_modo_para(?array $def, $pedido = null): string {
    if (in_array((string)($def['id'] ?? ''), ADR_SIEMPRE_A_MANO, true)) return 'vivo';
    if (($def['tipo'] ?? '') === 'lectura') return 'vivo';
    return adr_modo_valido($pedido) ?? adr_modo_valido($def['modo'] ?? null)
        ?? (ADR_MODOS[(string)($def['id'] ?? '')] ?? 'una');
}

/** El modo de una fila de `tareas`, también de las de antes del 17-10 y
 *  de las lecturas guardadas como «una» antes del 30-10. */
function adr_modo_fila(array $t): string {
    if (($t['tipo'] ?? '') !== 'herramienta') return 'una';
    if (adr_es_lectura($t)) return 'vivo';
    if ($m = adr_modo_valido($t['modo'] ?? null)) return $m;
    $def = json_decode((string)($t['plantilla'] ?? ''), true);
    return adr_modo_para(is_array($def) ? $def : null);
}

/* 19-12: `seccion` y `frecuencia` de la plantilla de una fila (la
   completa, si va en claro; el resguardo, si va sellada), o null si no lo
   dice o no es un valor conocido. Son palabras de una lista cerrada: no
   dicen nada de nadie. */
const ADR_SECCIONES = ['herramientas', 'tareas'];
const ADR_FRECUENCIAS = ['siempre_a_mano', 'cuando_lo_necesites', 'diaria', 'cada_vez_que_ocurra', 'una_vez'];
function adr_seccion_plantilla(array $t): ?string {
    $def = json_decode((string)($t['plantilla'] ?? ''), true);
    $s = is_array($def) ? ($def['seccion'] ?? null) : null;
    return in_array($s, ADR_SECCIONES, true) ? $s : null;
}
function adr_frecuencia_plantilla(array $t): ?string {
    $def = json_decode((string)($t['plantilla'] ?? ''), true);
    $f = is_array($def) ? ($def['frecuencia'] ?? null) : null;
    return in_array($f, ADR_FRECUENCIAS, true) ? $f : null;
}

function adr_herr_id(array $t): ?string {
    $def = json_decode((string)($t['plantilla'] ?? ''), true);
    return is_array($def) && isset($def['id']) ? (string)$def['id'] : null;
}

/* 12-11 (Adrián): las herramientas son para consultar, no deberes. Una
   herramienta de «Mis herramientas» (`seccion: herramientas` del
   catálogo), el plan de seguridad o una lectura no cuenta como pendiente
   en ningún sitio: ni en el número de cosas por hacer de la víspera, ni en
   «Antes de la sesión» como «Falta», ni en `pendientes` ni en `panel_mac`
   (lo que la consola llama «lleva días sin contestar»), ni manda «Tienes
   algo en tu cuenta» al asignarla, ni recordatorios. Se sigue abriendo y
   escribiendo en ella como siempre. Se decide al leer la fila, con el
   catálogo de ahora: vale también para lo ya asignado. */
function adr_ids_consulta(): array {
    static $ids = null;
    if ($ids !== null) return $ids;
    $ids = [];
    $A = $GLOBALS['ADR'] ?? null;
    foreach ((is_array($A) ? (adr_catalogo($A, 'herramientas') ?? []) : []) as $d) {
        if (is_array($d) && ($d['seccion'] ?? null) === 'herramientas' && is_string($d['id'] ?? null)) $ids[] = $d['id'];
    }
    return $ids;
}
function adr_es_consulta(array $t): bool {
    if (($t['tipo'] ?? '') !== 'herramienta') return false;
    /* 01-12: si el Mac dice el rol, manda el rol. Lo de practicar es tarea
       hasta su sesión; después ya no está pendiente de nada (se queda en
       «De semanas anteriores» con lo que escribió). */
    $rol = $t['rol'] ?? null;
    if ($rol === 'consulta') return true;
    if ($rol === 'practica') return adr_practica_pasada($t);
    if (adr_es_lectura($t)) return true;
    /* 19-12 (nota de Offline del 14-12): lo que diga la plantilla que llegó
       con la asignación manda sobre el catálogo. Así lo que se manda en la
       sesión de cierre (`seccion: herramientas`) no cuenta como pendiente
       aunque el catálogo tenga ese id por tarea. */
    $sec = adr_seccion_plantilla($t);
    if ($sec !== null) return $sec === 'herramientas';
    $id = adr_herr_id($t);
    return $id === 'plan-seguridad' || ($id !== null && in_array($id, adr_ids_consulta(), true));
}

/* --- Objetivo, rol y «hasta» (01-12) ----------------------------------
   Lo de practicar vale hasta el día de su sesión, incluido: ese día se
   revisa. Al día siguiente pasa sola a «De semanas anteriores». Sin
   `hasta` (no debería pasar: el Mac pone la próxima cita o +7 días), se
   le dan 7 días desde que se mandó, para que nada se quede abierto para
   siempre. */
const ADR_ROLES = ['practica', 'consulta'];
const ADR_DIAS_PRACTICA = 7;

function adr_practica_hasta(array $t): ?string {
    if (($t['rol'] ?? null) !== 'practica') return null;
    $h = substr((string)($t['hasta'] ?? ''), 0, 10);
    if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $h)) return $h;
    try { return adr_madrid((string)($t['creado'] ?? 'now'))->modify('+' . ADR_DIAS_PRACTICA . ' days')->format('Y-m-d'); }
    catch (Throwable $e) { return null; }
}

function adr_practica_pasada(array $t): bool {
    $h = adr_practica_hasta($t);
    return $h !== null && $h < adr_hoy();
}

/** Lee y valida objetivo, rol y hasta de una petición del Mac. Devuelve
 *  solo las claves que vienen (para no pisar lo que ya tenía al cambiar
 *  una), o un error en llano. `null` en una clave = quitarlo. */
function adr_lee_objetivo(array $in): array {
    $out = [];
    if (array_key_exists('objetivo', $in)) {
        $o = $in['objetivo'];
        if ($o === null || $o === '') $out['objetivo'] = null;
        elseif (is_string($o) && preg_match('/^[A-Za-z0-9_-]{1,24}$/', $o)) $out['objetivo'] = $o;
        else return ['error' => 'objetivo no válido: el id tal como va en «Mis objetivos» (o1, o2…)'];
    }
    if (array_key_exists('rol', $in)) {
        $r = $in['rol'];
        if ($r === null || $r === '') $out['rol'] = null;
        elseif (in_array($r, ADR_ROLES, true)) $out['rol'] = $r;
        else return ['error' => 'rol no válido: «practica» o «consulta»'];
    }
    if (array_key_exists('hasta', $in)) {
        $h = $in['hasta'];
        if ($h === null || $h === '') $out['hasta'] = null;
        else {
            $d = is_string($h) ? DateTimeImmutable::createFromFormat('!Y-m-d', $h) : false;
            if (!$d || $d->format('Y-m-d') !== $h) return ['error' => 'hasta no válido: una fecha AAAA-MM-DD'];
            $out['hasta'] = $h;
        }
    }
    return $out;
}

/** Comprueba la combinación ya completa (lo nuevo sobre lo que tenía):
 *  `hasta` solo con `practica`. Al pasar a consulta, `hasta` se quita. */
function adr_objetivo_final(array $antes, array $nuevo): array {
    $f = array_merge(['objetivo' => $antes['objetivo'] ?? null, 'rol' => $antes['rol'] ?? null,
                      'hasta' => $antes['hasta'] ?? null], $nuevo);
    if ($f['rol'] !== 'practica') {
        if (array_key_exists('hasta', $nuevo) && $nuevo['hasta'] !== null) return ['error' => 'hasta solo vale con rol «practica»'];
        $f['hasta'] = null;
    }
    return $f;
}

/** Lo que sale en los listados (cuenta, consola, pendientes). */
function adr_objetivo_de(array $t): array {
    $rol = in_array($t['rol'] ?? null, ADR_ROLES, true) ? $t['rol'] : null;
    return ['objetivo' => $t['objetivo'] ?? null, 'rol' => $rol,
            'hasta' => $rol === 'practica' ? adr_practica_hasta($t) : null,
            'semana_pasada' => $rol === 'practica' && adr_practica_pasada($t)];
}

/** Madrid, siempre: «hoy» es el de Adrián y sus pacientes. */
function adr_madrid(string $cuando = 'now'): DateTimeImmutable {
    return new DateTimeImmutable($cuando, new DateTimeZone('Europe/Madrid'));
}

/* --- El recordatorio que se pone el paciente ---------------------------
   Discreto: no dice qué registro ni de qué va (un correo se lee en una
   pantalla bloqueada). Uno al día como mucho, solo si ese día aún no ha
   apuntado nada, y solo en las tres horas siguientes a la hora que
   eligió: si el servidor no ha tenido ninguna pasada en ese rato, mejor
   no mandarlo a las tres de la mañana. */
function adr_recordatorios(PDO $db, array $ADR): int {
    $ahora = adr_madrid();
    $hoy = $ahora->format('Y-m-d');
    $hm = $ahora->format('H:i');
    $q = $db->prepare("SELECT r.cod, r.tarea, r.hora, p.correo, t.tipo, t.plantilla, t.rol, t.hasta, t.creado FROM recordatorios r
                       JOIN pacientes p ON p.cod = r.cod AND p.activado IS NOT NULL
                       JOIN tareas t ON t.id = r.tarea AND t.cod = r.cod
                       WHERE (r.ultimo IS NULL OR r.ultimo < ?) AND r.hora <= ?
                         AND (t.hecho IS NULL OR t.hecho <> 'retirada')");
    $q->execute([$hoy, $hm]);
    $n = 0;
    foreach ($q->fetchAll() as $r) {
        /* Lo que es para consultar no tiene «apunte de hoy» (30-10; 12-11:
           tampoco una herramienta de «Mis herramientas»). La cuenta no
           ofrece recordatorio para eso; esto es la red. */
        if (adr_es_consulta($r)) continue;
        $limite = adr_madrid($hoy . 'T' . $r['hora'] . ':00')->modify('+3 hours');
        $ya = $db->prepare('SELECT 1 FROM entradas WHERE tarea = ? AND fecha = ? AND borrada = 0');
        $ya->execute([$r['tarea'], $hoy]);
        $marca = $db->prepare('UPDATE recordatorios SET ultimo = ? WHERE cod = ? AND tarea = ?');
        if ($ya->fetch() || $ahora > $limite) { $marca->execute([$hoy, $r['cod'], $r['tarea']]); continue; }
        if (!$r['correo']) continue;
        $texto = "Es la hora que elegiste para tu apunte de hoy. Te lleva un minuto.\n\n"
               . $ADR['sitio'] . "\n\n"
               . "Si hoy no puedes, no pasa nada: mañana sigue ahí. Lo quitas o cambias la hora en tu cuenta.\n";
        $html = adr_correo_t('Tu apunte de hoy')
              . adr_correo_p('Es la hora que elegiste para tu apunte de hoy. Te lleva un minuto.')
              . adr_correo_boton($ADR['sitio'], 'Abrir mi cuenta')
              . adr_correo_p('Si hoy no puedes, no pasa nada: mañana sigue ahí. Lo quitas o cambias la hora en tu cuenta.', true);
        $res = adr_manda($ADR, $r['correo'], 'Un recordatorio de tu cuenta', $texto,
            adr_correo_marco('Un recordatorio de tu cuenta', $html, 'Es la hora que elegiste para tu apunte de hoy.', true),
            'recordatorio', $r['cod']);
        if (!empty($res['enviado']) || ($res['error'] ?? '') === 'en_cola') {
            $marca->execute([$hoy, $r['cod'], $r['tarea']]);
            $n++;
        }
    }
    return $n;
}

/* --- Antes de la sesión ------------------------------------------------
   Para cada cita entre $desde y $hasta: si está pagada y, de su cuenta,
   lo que ha hecho DESDE LA SESIÓN ANTERIOR (o los últimos 7 días si no
   hay anterior) y lo que sigue pendiente. Títulos, fechas y recuentos:
   lo que el servidor ya ve. Las puntuaciones las pone la consola, que
   es quien las tiene. */
function adr_antes_sesion(PDO $db, DateTimeImmutable $desde, DateTimeImmutable $hasta): array {
    require_once __DIR__ . '/pagos.php';
    adr_pagos_tabla($db);
    $q = $db->prepare("SELECT uid, cod, inicio, pagado_en, nombre, lugar FROM citas
                       WHERE estado = 'activa' AND inicio >= ? AND inicio <= ?");
    $q->execute([$desde->modify('-1 day')->format('Y-m-d'), $hasta->modify('+1 day')->format('Y-m-d') . 'T99']);
    $out = [];
    foreach ($q->fetchAll() as $c) {
        try { $ini = adr_madrid($c['inicio'])->setTimezone(new DateTimeZone('Europe/Madrid')); }
        catch (Throwable $e) { continue; }
        if ($ini < $desde || $ini > $hasta) continue;
        $fila = ['uid' => $c['uid'], 'cod' => $c['cod'], 'inicio' => $ini->format('c'),
                 'hora' => $ini->format('H:i'), 'pagada' => $c['pagado_en'] !== null,
                 'nombre' => $c['nombre'], 'lugar' => $c['lugar'], 'cuenta' => null];
        if ($c['cod']) $fila['cuenta'] = adr_actividad($db, (string)$c['cod'], $ini);
        $out[] = $fila;
    }
    usort($out, fn($a, $b) => strcmp($a['inicio'], $b['inicio']));
    return $out;
}

/** Lo hecho y lo pendiente de una cuenta, desde la sesión anterior a $cita. */
function adr_actividad(PDO $db, string $cod, DateTimeImmutable $cita): array {
    /* La sesión anterior: la última cita activa de esta cuenta antes de ésta. */
    $p = $db->prepare("SELECT inicio FROM citas WHERE cod = ? AND estado = 'activa' AND inicio < ?
                       ORDER BY inicio DESC LIMIT 5");
    $p->execute([$cod, $cita->format('Y-m-d\TH:i')]);
    $desde = null;
    foreach ($p->fetchAll() as $x) {
        try { $t = adr_madrid($x['inicio']); } catch (Throwable $e) { continue; }
        if ($t < $cita->modify('-1 hour')) { $desde = $t; break; }
    }
    $anterior = $desde ? $desde->format('c') : null;
    if (!$desde || $desde < $cita->modify('-60 days')) $desde = $cita->modify('-7 days')->setTime(23, 59, 59);
    /* Los días del periodo: del siguiente a la sesión anterior al de esta
       (incluido: lo apuntado esa mañana cuenta). «5 de 7 días». */
    $d0 = $desde->modify('+1 day')->format('Y-m-d');
    $d1 = $cita->format('Y-m-d');
    $dias = max(1, (int)$desde->setTime(0, 0)->diff($cita->setTime(0, 0))->days);

    $t = $db->prepare("SELECT id, titulo, tipo, plantilla, modo, creado, caduca, hecho, actualizado, objetivo, rol, hasta
                       FROM tareas WHERE cod = ? AND (hecho IS NULL OR hecho <> 'retirada')");
    $t->execute([$cod]);
    $pendientes = []; $pruebas = []; $herr = []; $registros = []; $vivos = [];
    foreach ($t->fetchAll() as $x) {
        /* Lo de consultar (la rueda, una guía) ni está pendiente ni «se
           actualiza»: no sale aquí ni en el «faltan N» de la mañana (30-10). */
        if (adr_es_lectura($x)) continue;
        $modo = adr_modo_fila($x);
        /* 12-11: una herramienta de «Mis herramientas» nunca «falta» ni sale
           «aún sin rellenar» o «0 de 7 días»: solo lo que ha hecho con ella. */
        $consulta = adr_es_consulta($x);
        $caducada = $x['caduca'] && substr((string)$x['caduca'], 0, 10) < adr_hoy();
        if ($x['hecho'] === null) {
            if (!$caducada && !$consulta) $pendientes[] = ['titulo' => $x['titulo'], 'tipo' => $x['tipo'], 'modo' => $modo,
                                                           'desde' => $x['creado']] + adr_objetivo_de($x);
            if ($modo === 'una') continue;
        }
        if ($modo === 'registro') {
            $e = $db->prepare("SELECT DISTINCT fecha FROM entradas WHERE tarea = ? AND borrada = 0
                               AND fecha >= ? AND fecha <= ? ORDER BY fecha");
            $e->execute([$x['id'], $d0, $d1]);
            $f = array_column($e->fetchAll(), 'fecha');
            $n = $db->prepare("SELECT COUNT(*) AS n FROM entradas WHERE tarea = ? AND borrada = 0 AND fecha >= ? AND fecha <= ?");
            $n->execute([$x['id'], $d0, $d1]);
            if ($consulta && !$f) continue;
            $registros[] = ['titulo' => $x['titulo'], 'dias' => count($f), 'de' => $dias, 'fechas' => $f,
                            'entradas' => (int)$n->fetch()['n'], 'consulta' => $consulta] + adr_objetivo_de($x);
        } elseif ($modo === 'vivo') {
            $cambiado = $x['actualizado'] !== null && $x['actualizado'] >= $desde->format('c');
            if ($consulta && !$cambiado) continue;
            $vivos[] = ['titulo' => $x['titulo'], 'actualizado' => $x['actualizado'],
                        'cambiado' => $cambiado, 'consulta' => $consulta] + adr_objetivo_de($x);
        } elseif ($x['hecho'] !== null && $x['hecho'] >= $desde->format('c')) {
            if ($x['tipo'] === 'herramienta') $herr[] = ['titulo' => $x['titulo'], 'hecho' => $x['hecho']];
            else $pruebas[] = ['titulo' => $x['titulo'], 'hecho' => $x['hecho']];
        }
    }
    return ['desde' => $desde->format('c'), 'sesion_anterior' => $anterior, 'dias' => $dias,
            'pendientes' => $pendientes, 'pruebas' => $pruebas, 'herramientas' => $herr,
            'registros' => $registros, 'vivos' => $vivos];
}

/* --- El correo de la mañana a Adrián ------------------------------------
   Uno al día, a partir de las 7:00, solo si hay sesiones. Sin nombres
   (se lee en una pantalla bloqueada) y sin nada clínico: la hora, si
   está pagada y cuánto falta. El detalle, en la consola. */
function adr_resumen_dia(PDO $db, array $ADR, bool $forzar = false): ?array {
    $ahora = adr_madrid();
    $hoy = $ahora->format('Y-m-d');
    if (!$forzar && (int)$ahora->format('G') < 7) return null;
    $ya = $db->query("SELECT valor FROM ajustes WHERE clave = 'resumen_dia'")->fetch();
    if (!$forzar && $ya && $ya['valor'] === $hoy) return null;
    $marca = function () use ($db, $hoy) {
        $db->prepare("INSERT INTO ajustes (clave, valor, puesto) VALUES ('resumen_dia', ?, ?)
                      ON CONFLICT(clave) DO UPDATE SET valor = excluded.valor, puesto = excluded.puesto")
           ->execute([$hoy, adr_ahora()]);
    };
    $citas = adr_antes_sesion($db, $ahora->setTime(0, 0), $ahora->setTime(23, 59, 59));
    if (!$citas) { $marca(); return ['citas' => 0]; }

    $lineas = []; $html = '';
    foreach ($citas as $c) {
        $partes = [$c['pagada'] ? 'pagada' : 'sin pagar con tarjeta'];
        $a = $c['cuenta'];
        if (!$a) {
            $partes[] = 'sin cuenta vinculada';
        } else {
            $hechas = count($a['pruebas']) + count($a['herramientas']);
            $falta = count($a['pendientes']);
            if ($hechas) $partes[] = $hechas === 1 ? '1 cosa hecha' : "$hechas cosas hechas";
            if ($a['registros']) {
                $d = array_map(fn($r) => $r['dias'], $a['registros']);
                $partes[] = count($d) === 1 ? "registro {$d[0]} de {$a['dias']} días"
                    : count($d) . ' registros (' . implode(', ', array_slice($d, 0, -1)) . ' y ' . end($d) . " de {$a['dias']} días)";
            }
            foreach ($a['vivos'] as $v) if ($v['cambiado']) { $partes[] = 'ha actualizado un documento'; break; }
            $partes[] = $falta ? ($falta === 1 ? 'falta 1' : "faltan $falta") : 'nada pendiente';
        }
        $l = $c['hora'] . ' · ' . implode(' · ', $partes);
        $lineas[] = $l;
        $html .= '<li style="margin:0 0 8px">' . htmlspecialchars($l) . '</li>';
    }
    $n = count($citas);
    $asunto = $n === 1 ? 'Tu sesión de hoy' : "Tus $n sesiones de hoy";
    $texto = "Hoy tienes $n " . ($n === 1 ? 'sesión' : 'sesiones') . ":\n\n" . implode("\n", $lineas)
           . "\n\nEl detalle (quién, qué pruebas y cómo han salido) está en la consola, en Hoy → «Antes de la sesión».\n";
    $cuerpo = adr_correo_t($asunto)
            . '<ul style="padding-left:18px;margin:0 0 16px">' . $html . '</ul>'
            . adr_correo_p('El detalle (quién, qué pruebas y cómo han salido) está en la consola, en Hoy → «Antes de la sesión».', true);
    $a = (string)((adr_google_cred($ADR) ?: [])['remite'] ?? ($ADR['remite'] ?? 'hola@adricamente.com'));
    $r = adr_manda($ADR, $a, $asunto, $texto, adr_correo_marco($asunto, $cuerpo, $lineas[0], true), 'resumen_adrian');
    if (!empty($r['enviado']) || ($r['error'] ?? '') === 'en_cola') $marca();
    return ['citas' => $n, 'enviado' => !empty($r['enviado']), 'lineas' => $lineas];
}

/* --- Lo que sale de los catálogos para la cuenta (04-11) ---------------
   Los catálogos los sube el Mac (`catalogo`) a datos/catalogos/. Son texto
   público, sin datos de nadie. Si un catálogo no está, o no se lee, lo que
   depende de él no sale: la cuenta sigue como antes. */
function adr_catalogo(array $ADR, string $tipo) {
    static $cache = [];
    if (array_key_exists($tipo, $cache)) return $cache[$tipo];
    $f = dirname($ADR['datos']) . '/catalogos/' . basename($tipo) . '.json';
    $x = is_file($f) ? json_decode((string)file_get_contents($f), true) : null;
    return $cache[$tipo] = is_array($x) ? $x : null;
}

/** La biblioteca «Para cuando lo necesites»: las herramientas que el
 *  catálogo marca con `abierta: true`, por id. Por si el catálogo se
 *  equivoca, aquí no entra nunca el plan de seguridad ni nada con
 *  `riesgo`, ni una de «una vez» que no sea para leer: abrirla desde la
 *  biblioteca la daría por entregada. */
function adr_biblioteca(array $ADR): array {
    $out = [];
    foreach (adr_catalogo($ADR, 'herramientas') ?? [] as $d) {
        if (!is_array($d) || ($d['abierta'] ?? false) !== true || !is_string($d['id'] ?? null)) continue;
        if ($d['id'] === 'plan-seguridad' || !empty($d['riesgo']) || empty($d['bloques'])) continue;
        if (!in_array($d['tipo'] ?? '', ['rellenable', 'lectura'], true)) continue;
        if (($d['tipo'] ?? '') !== 'lectura' && adr_modo_para($d) === 'una') continue;
        $out[$d['id']] = $d;
    }
    return $out;
}

/** Para «Tu evolución»: el nombre que ve el paciente de cada prueba
 *  (`titulo_paciente`), por su nombre técnico. Solo presentación. */
function adr_titulos_paciente(array $ADR): array {
    $out = [];
    foreach (adr_catalogo($ADR, 'instrumentos') ?? [] as $d) {
        if (is_array($d) && is_string($d['instrumento'] ?? null) && is_string($d['titulo_paciente'] ?? null)) {
            $out[$d['instrumento']] = mb_substr($d['titulo_paciente'], 0, 80);
        }
    }
    return $out;
}
