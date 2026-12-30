<?php
/* ===================================================================
   La puerta. Todo lo que el navegador y el Mac le piden al servidor.
   -------------------------------------------------------------------
   Regla que no se rompe: aquí no entra ni sale un dato clínico en
   claro. Lo que viaja son bloques que este servidor no puede abrir.
   Si algún día alguien añade un endpoint que reciba una puntuación,
   ha roto el diseño entero, no una función.
   =================================================================== */

declare(strict_types=1);

/* La llave que abre lib/. Ver el comentario de lib/arranque.php. */
const ADR_DENTRO = true;
require __DIR__ . '/lib/arranque.php';

/* Un fallo interno nunca más mudo (13-10: «correo_google» dio un 500 sin
   cuerpo y no había forma de saber qué era). Siempre JSON; al Mac,
   además, qué ha fallado y dónde (nunca datos: el mensaje del error y
   la línea). Al navegador, solo «error interno». */
function adr_fallo_interno(string $tipo, string $msg, string $fichero, int $linea): void {
    static $hecho = false;
    if ($hecho) return;   // la excepción y el apagado no lo cuentan dos veces
    $hecho = true;
    /* 10-12 (nota del 27-11): cada fallo lleva un identificador (`ref`),
       el mismo en la respuesta, en el registro del servidor y en la tabla
       `fallos`, que el Mac puede leer con la acción `fallos`. Sin datos:
       la acción, el tipo, el mensaje del error y la línea. */
    $ref = bin2hex(random_bytes(4));
    $accion = preg_replace('/[^a-z_]/', '', (string)($_GET['a'] ?? ''));
    /* La base ocupada no es un fallo del código: 503 y «reintentar». Lo
       que fallaba no ha quedado a medias (va en una transacción). */
    /* Sin datos en lo que se guarda (clínico-legal 10-12): fuera correos,
       lo que va entre comillas, números largos y rutas. */
    $msg = preg_replace(['/[^\s@]+@[^\s@]+/', '/\'[^\']*\'|"[^"]*"/', '/\d{5,}/', '#(/[^\s/:]+){2,}/?#'], ['[correo]', '[…]', '[n]', '[ruta]'], $msg);
    error_log("adr [$ref] $accion: $tipo: $msg en " . basename($fichero) . ":$linea");
    $ocupada = stripos($msg, 'database is locked') !== false || stripos($msg, 'database is busy') !== false;
    try {
        if (isset($GLOBALS['db']) && $GLOBALS['db'] instanceof PDO) {
            $d = $GLOBALS['db'];
            if ($d->inTransaction()) $d->rollBack();
            // Si la base estaba ocupada, apuntarlo no espera otros 15 s.
            if ($ocupada) $d->exec('PRAGMA busy_timeout = 3000');
            $d->exec('CREATE TABLE IF NOT EXISTS fallos (id INTEGER PRIMARY KEY, ref TEXT, cuando TEXT, accion TEXT, tipo TEXT, detalle TEXT, donde TEXT)');
            $d->prepare('INSERT INTO fallos (ref, cuando, accion, tipo, detalle, donde) VALUES (?,?,?,?,?,?)')
              ->execute([$ref, date('c'), $accion, $tipo, mb_substr($msg, 0, 300), basename($fichero) . ':' . $linea]);
            $d->exec('DELETE FROM fallos WHERE id NOT IN (SELECT id FROM fallos ORDER BY id DESC LIMIT 200)');
        }
    } catch (Throwable $e) {}
    if (!headers_sent()) {
        http_response_code($ocupada ? 503 : 500);
        header('Content-Type: application/json; charset=utf-8');
    }
    $mac = ($_SERVER['HTTP_X_ADR_MAC'] ?? '') !== '' && isset($GLOBALS['ADR'])
        && !empty($GLOBALS['ADR']['mac']) && hash_equals((string)$GLOBALS['ADR']['mac'], (string)$_SERVER['HTTP_X_ADR_MAC']);
    echo json_encode(['error' => $ocupada ? 'El servidor está ocupado. Vuelve a intentarlo en un minuto.' : 'Algo ha fallado en el servidor. Si se repite, dímelo con esta referencia: ' . $ref . '.', 'ref' => $ref]
        + ($ocupada ? ['reintentar' => true] : [])
        + ($mac ? ['tipo' => $tipo, 'detalle' => mb_substr($msg, 0, 300), 'donde' => basename($fichero) . ':' . $linea, 'accion' => $accion] : []),
        JSON_UNESCAPED_UNICODE);
}
set_exception_handler(function (Throwable $e) {
    adr_fallo_interno(get_class($e), $e->getMessage(), $e->getFile(), $e->getLine());
});
register_shutdown_function(function () {
    $e = error_get_last();
    if ($e && in_array($e['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR], true)) {
        adr_fallo_interno('fatal', $e['message'], $e['file'], $e['line']);
    }
});

$db = adr_db($ADR);

/** Avisa por correo de que hay algo pendiente, como mucho una vez cada
 *  N horas. Sin esto, asignar un cuestionario es hablarle a una pared:
 *  el paciente no entra «por si acaso».
 *  17-10: eran 20 horas y se tragaba avisos de verdad (mandar algo por la
 *  tarde cuando ya hubo un aviso por la mañana no avisaba). Ahora 2 horas:
 *  tres cosas mandadas seguidas siguen siendo UN correo. */
function adr_avisa(PDO $db, array $ADR, string $cod, int $horas = 2): bool {
    $q = $db->prepare('SELECT correo, ultimo_aviso FROM pacientes
                       WHERE cod = ? AND activado IS NOT NULL');
    $q->execute([$cod]);
    $p = $q->fetch();
    if (!$p) return false;
    if ($p['ultimo_aviso'] && strtotime($p['ultimo_aviso']) > time() - $horas * 3600) return false;
    require_once __DIR__ . '/lib/correo.php';
    /* Solo cuenta como avisado si el correo ha salido de verdad: si no,
       la próxima vez se vuelve a intentar en vez de darlo por hecho. */
    $r = adr_correo_aviso($ADR, $p['correo'], $cod);
    /* En la cola cuenta como avisado: lo manda el Mac en su pasada. Si
       no, cada pasada encolaría otro igual. */
    if (!$r['enviado'] && ($r['error'] ?? '') !== 'en_cola') return false;
    $db->prepare('UPDATE pacientes SET ultimo_aviso = ? WHERE cod = ?')
       ->execute([adr_ahora(), $cod]);
    return true;
}

/** El recordatorio de las 48 horas.
 *
 *  Una medida programada que sigue sin contestar a las 48 horas recibe
 *  UN recordatorio, con el mismo texto neutro del aviso: ni el
 *  instrumento ni nada clínico. Uno solo por tarea; si a los cuatro
 *  días sigue igual, es Adrián quien escribe, no una máquina (el Mac lo
 *  saca de `pendientes`). Se llama en cada pasada del Mac. */
function adr_recuerda(PDO $db, array $ADR): int {
    $q = $db->query("SELECT DISTINCT t.cod FROM tareas t
                     JOIN pacientes p ON p.cod = t.cod AND p.activado IS NOT NULL
                     WHERE t.hecho IS NULL AND t.recordada IS NULL
                       AND t.origen = 'programada'
                       AND t.creado < datetime('now', '-48 hours')");
    $n = 0;
    foreach ($q->fetchAll() as $r) {
        /* Si el aviso de las 6 horas no deja mandarlo ahora, no se marca:
           se intenta en la pasada siguiente. */
        if (!adr_avisa($db, $ADR, $r['cod'])) continue;
        $db->prepare("UPDATE tareas SET recordada = ?
                      WHERE cod = ? AND hecho IS NULL AND recordada IS NULL
                        AND origen = 'programada'")
           ->execute([adr_ahora(), $r['cod']]);
        $n++;
    }
    return $n;
}

/** 29-12: un cuestionario a medias dura 2 días desde la primera respuesta (lo
 *  dice la pantalla y privacidad.html, «Cuánto tiempo»): pregunta por los
 *  últimos días, y dos mitades de semanas distintas no valen. El borrador va
 *  sellado a la clave de su persona: aquí no se lee, solo se borra. Lo de las
 *  herramientas no caduca: eso es suyo. */
const ADR_DIAS_A_MEDIAS = 2;
function adr_limpia_a_medias(PDO $db): int {
    $q = $db->prepare("UPDATE tareas SET borrador = NULL, borrador_v = NULL, borrador_desde = NULL
                       WHERE borrador_desde IS NOT NULL AND borrador_desde < ?");
    $q->execute([gmdate('Y-m-d\TH:i:s\Z', time() - ADR_DIAS_A_MEDIAS * 86400)]);
    return $q->rowCount();
}

/** Las altas que nadie activó, fuera.
 *
 *  La informativa genera una cuenta por si la persona sigue. Si no
 *  sigue, en el servidor se queda su correo y nada más, pero se queda.
 *  Cuando ya no le queda ningún enlace de activación vivo (caducan a
 *  los 7 días), la fila se borra con todo lo suyo: minimización, no
 *  limpieza estética. Si después hay cita, el Mac la vuelve a dar de
 *  alta con el mismo código y no se nota. 'hoja' no es una persona. */
function adr_limpia_altas(PDO $db): int {
    $q = $db->prepare("SELECT cod FROM pacientes p
                       WHERE p.activado IS NULL AND p.cod <> 'hoja'
                         AND NOT EXISTS (SELECT 1 FROM fichas f
                                         WHERE f.cod = p.cod AND f.tipo = 'alta'
                                           AND f.usada IS NULL AND f.caduca >= ?)");
    $q->execute([time()]);
    $n = 0;
    foreach ($q->fetchAll() as $r) {
        $db->beginTransaction();
        /* 04-11: desde que el Mac deja cuestionarios ANTES de activar,
           una invitación que caduca se lleva también sus tareas. Y todo
           lo demás que pueda llevar su código, aunque sin haber entrado
           nunca no debería tenerlo: entradas, recordatorios y correos
           en cola. Las citas (pagos) no: son del cobro, no de la cuenta. */
        foreach (['fichas', 'tareas', 'recurrencias', 'sobres', 'entradas', 'recordatorios', 'correos_cola'] as $t) {
            $db->prepare("DELETE FROM $t WHERE cod = ?")->execute([$r['cod']]);
        }
        /* Los frenos llevan el código al final («firma:<cod>»). Se
           compara el final exacto: con LIKE, el «_» de un código
           base64url sería un comodín. */
        $db->prepare("DELETE FROM intentos WHERE length(clave) > length(?) AND substr(clave, -length(?) - 1) = ':' || ?")
           ->execute([$r['cod'], $r['cod'], $r['cod']]);
        $db->prepare('DELETE FROM accesos WHERE quien = ?')->execute([$r['cod']]);
        $db->prepare('DELETE FROM pacientes WHERE cod = ? AND activado IS NULL')->execute([$r['cod']]);
        $db->commit();
        $n++;
    }
    return $n;
}

/* --- El consentimiento, antes que nada (04-11) -------------------------
   Lo pide Offline: quien activa la cuenta y ve el consentimiento cinco
   minutos después ya se ha ido. Así que el Mac sube aquí el texto
   VIGENTE (`consentimiento_vigente`, es el mismo para todos y no dice
   nada de nadie), y el portal se lo deja al activar, sellado a su
   clave como si lo hubiera publicado el Mac: mismo título, mismo
   sobre ({texto}), y la firma sale por el camino de siempre, con la
   huella del texto exacto. El texto no lo escribe el portal: si el Mac
   no lo ha subido, o la huella no cuadra, no se deja nada y se sigue
   como antes (lo publica el Mac al ver la cuenta activada).
   29-12: con el v3 no hay UN texto para todos (son seis, según quién
   firma) y el portal no sabe cuál toca: lo publica siempre el Mac. */
function adr_ci_vigente(PDO $db): ?array {
    if (ADR_CI_FORMULARIO_V !== 'v2') return null;
    $f = $db->query("SELECT valor FROM ajustes WHERE clave = 'consentimiento_vigente'")->fetch();
    $x = $f ? json_decode((string)$f['valor'], true) : null;
    if (!is_array($x) || !is_string($x['texto'] ?? null) || !is_string($x['titulo'] ?? null)
        || !hash_equals((string)($x['sha256'] ?? ''), hash('sha256', $x['texto']))) return null;
    return $x;
}
/* Exactamente lo que sella el Mac en acc_publicar: {"texto": …}. */
function adr_sella_ci(array $ci, string $publica): string {
    return sodium_crypto_box_seal(json_encode(['texto' => $ci['texto']], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $publica);
}
/** ¿Le falta el consentimiento para poder rellenar algo?
 *
 *  Solo en las cuentas activadas desde el 04-11 (`ci_exigido`): a las de
 *  antes no se les cierra de golpe lo que ya usaban (su consentimiento
 *  puede estar firmado en papel sin que conste aquí). Vale cualquier
 *  consentimiento firmado de la cuenta, también el que el Mac publica
 *  como firmado en papel. `id`: el que tiene por firmar, si ya está. */
function adr_ci_falta(PDO $db, string $cod): array {
    $pausa = adr_ci_pausa($db);
    $nada = ['falta' => false, 'id' => null, 'titulo' => null, 'pausa' => $pausa['activa'], 'cierra' => false];
    if (!adr_ci_sin_firma($db, $cod)) return $nada;
    /* 28-12: en pausa no se le pide firmar. `cierra`: lo que no es un
       cuestionario sigue esperando (ver adr_ci_cierra). */
    if ($pausa['activa']) return ['cierra' => !$pausa['herramientas']] + $nada;
    $p = $db->prepare('SELECT publica_v FROM pacientes WHERE cod = ?');
    $p->execute([$cod]);
    $f = $p->fetch();
    $q = $db->prepare("SELECT id, titulo FROM sobres WHERE cod = ? AND direccion = 2 AND requiere_firma = 1
                       AND firmado IS NULL AND titulo LIKE '%onsentimiento%' AND para_v = ?
                       ORDER BY id DESC LIMIT 1");
    $q->execute([$cod, (int)$f['publica_v']]);
    $s = $q->fetch();
    return ['falta' => true, 'id' => $s ? (int)$s['id'] : null, 'titulo' => $s ? $s['titulo'] : null] + $nada;
}
/** ¿Es una cuenta de las que lo exigen y no hay ninguno firmado? Con o sin
 *  pausa. De esto depende también que vea los resúmenes de sesión (28-12). */
function adr_ci_sin_firma(PDO $db, string $cod): bool {
    $p = $db->prepare('SELECT ci_exigido FROM pacientes WHERE cod = ?');
    $p->execute([$cod]);
    $f = $p->fetch();
    if (!$f || !(int)$f['ci_exigido']) return false;
    $q = $db->prepare("SELECT 1 FROM sobres WHERE cod = ? AND direccion = 2 AND firmado IS NOT NULL
                       AND titulo LIKE '%onsentimiento%' LIMIT 1");
    $q->execute([$cod]);
    return !$q->fetch();
}
/** Lo que está en su cuenta pero no se le enseña (28-12): el resumen de una
 *  sesión, sin consentimiento firmado; y, en pausa, un consentimiento por
 *  firmar que se mandó antes. No se borra nada: al firmar, o al acabar la
 *  pausa, vuelve a salir solo. */
function adr_ci_oculta(array $s, bool $sin_firma, bool $pausa): bool {
    if (($s['clase'] ?? '') === 'sesion') return $sin_firma;
    return $pausa && (int)($s['requiere_firma'] ?? 0) && empty($s['firmado'])
        && preg_match('/consentimiento/iu', (string)($s['titulo'] ?? '')) === 1;
}
/** ¿Esta tarea espera? Sin pausa, todo lo que se rellena; en pausa, todo
 *  menos los cuestionarios. */
function adr_ci_cierra(array $ci, array $t): bool {
    if (!adr_rellenable($t)) return false;
    if ($ci['falta']) return true;
    return $ci['cierra'] && !in_array($t['tipo'] ?? 'cuestionario', ['cuestionario', 'cuestionario_personal'], true);
}
/** Lo que se rellena: un cuestionario, valorar los objetivos o una
 *  herramienta para rellenar. Lo que no: un deber (se marca hecho), lo
 *  que es para leer y el plan de seguridad, que tiene que poder
 *  abrirse siempre (riesgo). */
function adr_rellenable(array $t): bool {
    $tipo = $t['tipo'] ?? 'cuestionario';
    if ($tipo === 'deber') return false;
    if ($tipo !== 'herramienta') return true;
    if (adr_es_lectura($t)) return false;
    $def = json_decode((string)($t['plantilla'] ?? ''), true);
    return !(is_array($def) && (!empty($def['riesgo']) || ($def['id'] ?? '') === 'plan-seguridad'));
}
/* Corta aquí, con el mismo error en todas las puertas, lo que no se
   puede rellenar todavía. */
function adr_ci_corta(PDO $db, string $cod, array $t): void {
    $ci = adr_ci_falta($db, $cod);
    if (adr_ci_cierra($ci, $t)) {
        if ($ci['pausa']) adr_json(['error' => 'todavia_no', 'mensaje' => 'Esto todavía no está disponible en tu cuenta.'], 403);
        adr_json(['error' => 'primero_consentimiento',
                  'mensaje' => 'Primero, el consentimiento: léelo y fírmalo, y después podrás rellenar esto.'], 403);
    }
}

/* --- Después del alta (30-12) ------------------------------------------
   Al mes, a los tres y a los seis de `fin_terapia`, SOLO si la persona ha
   dicho que sí en su cuenta. Cada pregunta está 30 días y se va; si vuelve a
   tener una sesión por delante, no se pregunta. */
const ADR_SEGUIMIENTO = [1, 3, 6];
function adr_seguimiento_toca(PDO $db, array $p): ?int {
    if (empty($p['fin_terapia']) || ($p['seguimiento'] ?? '') !== 'si') return null;
    $hoy = adr_hoy();
    foreach (array_reverse(ADR_SEGUIMIENTO) as $m) {
        $f = new DateTimeImmutable($p['fin_terapia']);
        /* 31 de agosto + 1 mes es 30 de septiembre, no 1 de octubre. */
        $t = $f->modify('first day of this month')->modify("+$m months");
        $t = $t->setDate((int)$t->format('Y'), (int)$t->format('m'), min((int)$f->format('d'), (int)$t->format('t')));
        if ($hoy < $t->format('Y-m-d') || $hoy >= $t->modify('+30 days')->format('Y-m-d')) continue;
        if ((int)($p['seguimiento_hecho'] ?? 0) >= $m) return null;
        require_once __DIR__ . '/lib/pagos.php';
        adr_pagos_tabla($db);
        $q = $db->prepare("SELECT 1 FROM citas WHERE cod = ? AND estado = 'activa' AND COALESCE(servicio, '') <> 'tercero' AND inicio >= ?");
        $q->execute([$p['cod'], date('c')]);
        return $q->fetch() ? null : $m;
    }
    return null;
}
/** El aviso, uno por pregunta, con el texto neutro de siempre. */
function adr_seguimientos(PDO $db, array $ADR): void {
    foreach ($db->query("SELECT cod, fin_terapia, seguimiento, seguimiento_hecho, seguimiento_avisado FROM pacientes
                         WHERE seguimiento = 'si' AND fin_terapia IS NOT NULL AND activado IS NOT NULL")->fetchAll() as $p) {
        $m = adr_seguimiento_toca($db, $p);
        if (!$m || (int)($p['seguimiento_avisado'] ?? 0) >= $m) continue;
        if (adr_avisa($db, $ADR, $p['cod'])) {
            $db->prepare('UPDATE pacientes SET seguimiento_avisado = ? WHERE cod = ?')->execute([$m, $p['cod']]);
        }
    }
}

/** Materializa las medidas periódicas que ya tocan.
 *
 *  No hay tarea programada en el alojamiento compartido, así que esto
 *  se llama cuando el Mac sincroniza. Un día de retraso en algo
 *  quincenal no cambia nada; depender de un cron que el alojamiento no
 *  garantiza, sí. */
function adr_vencen(PDO $db, array $ADR): int {
    adr_seguimientos($db, $ADR);   /* 30-12 */
    $q = $db->query("SELECT * FROM recurrencias
                     WHERE activa = 1 AND proxima <= date('now')");
    $n = 0;
    foreach ($q->fetchAll() as $r) {
        /* Si la anterior sigue sin hacerse, NO se manda otra. Tres
           cuestionarios pendientes del mismo instrumento no miden mejor:
           agobian y se abandonan los tres. */
        $y = $db->prepare("SELECT 1 FROM tareas WHERE cod = ? AND titulo = ? AND hecho IS NULL
                             AND (caduca IS NULL OR caduca = '' OR substr(caduca, 1, 10) >= ?)");
        $y->execute([$r['cod'], $r['titulo'], adr_hoy()]);
        if (!$y->fetch()) {
            $db->prepare("INSERT INTO tareas (cod, titulo, plantilla, creado, tipo, origen)
                          VALUES (?,?,?,?,'cuestionario','programada')")
               ->execute([$r['cod'], $r['titulo'], $r['plantilla'], adr_ahora()]);
            adr_avisa($db, $ADR, $r['cod']);
            $n++;
        }
        $db->prepare("UPDATE recurrencias SET proxima = date(proxima, ?) WHERE id = ?")
           ->execute(['+' . (int)$r['cada_dias'] . ' days', $r['id']]);
    }
    return $n;
}
/* --- Plantillas retiradas -------------------------------------------
   El «CORE-10» que llevaba el portal NO era el CORE-10: sus ítems 4 a
   10 no son los del instrumento y el de riesgo apuntaba a otra
   pregunta. Se escribió sin fuente, que es justo lo que no se hace.
   Se reconoce por su bandera, que solo tenía esa versión.

   Aquí se cortan las recurrencias que lo siguen mandando y se retiran
   las entregas pendientes. No se borra nada: se marcan. */
/* Cada marca es un trozo de texto que solo tiene esa plantilla:
     · la bandera del CORE-10 falso;
     · un ítem del WSAS parafraseado de la misma sesión (dominios y
       escala bien, redacción sin fuente). */
const ADR_RETIRADAS = ['"core10_item9_autolesion"', 'Las aficiones que hago yo solo'];
function adr_retirada(string $plantilla_json): bool {
    foreach (ADR_RETIRADAS as $b) {
        if (strpos($plantilla_json, $b) !== false) return true;
    }
    return false;
}
function adr_retira(PDO $db): void {
    foreach (ADR_RETIRADAS as $b) {
        $como = '%' . $b . '%';
        $db->prepare('UPDATE recurrencias SET activa = 0 WHERE activa = 1 AND plantilla LIKE ?')
           ->execute([$como]);
        $db->prepare("UPDATE tareas SET hecho = 'retirada' WHERE hecho IS NULL AND plantilla LIKE ?")
           ->execute([$como]);
    }
}
adr_retira($db);

/* --- `asignar` con `sustituye` (11-11) -------------------------------
   Para cambiar «Lo que acordamos» de una herramienta que ya tiene, sin
   mandarle otra: antes, la única forma era asignarla de nuevo, y así salían
   dos «caja para bajar la intensidad» en la misma cuenta, una con los
   apuntes y otra con la nota buena.

   `sustituye` es el id de la tarea (un número) o su título exacto. Tiene
   que ser una herramienta de esa cuenta, sin quitar ni archivar, y la
   MISMA herramienta (mismo id del catálogo): cambiar una cosa por otra
   distinta sí es mandarle algo nuevo, y eso avisa. Con varias del mismo
   título, la más reciente, que es la que ve arriba.
   Devuelve la fila, o null si no se ha pedido sustituir nada. */
function adr_sustituida(PDO $db, string $cod, array $in, string $herr): ?array {
    if (!array_key_exists('sustituye', $in)) return null;
    $s = $in['sustituye'];
    $porId = is_int($s) || (is_string($s) && preg_match('/^\d{1,12}$/', $s));
    $titulo = trim(preg_replace('/\s+/u', ' ', (string)$s));
    if ($titulo === '') adr_json(['error' => 'sustituye vacío'], 400);
    $q = $db->prepare("SELECT * FROM tareas WHERE cod = ? AND tipo = 'herramienta'
                       AND (hecho IS NULL OR hecho <> 'retirada') AND " . ($porId ? 'id = ?' : 'titulo = ?') . "
                       ORDER BY id DESC LIMIT 1");
    $q->execute([$cod, $porId ? (int)$s : mb_substr($titulo, 0, 80, 'UTF-8')]);
    $t = $q->fetch();
    if (!$t) adr_json(['error' => 'no_encuentro_la_que_sustituye',
                       'mensaje' => 'No tiene en su cuenta ninguna herramienta con ese id o ese título.'], 404);
    if (adr_herr_id($t) !== $herr) {
        adr_json(['error' => 'otra_herramienta', 'mensaje' => 'La que quieres sustituir es otra herramienta («'
                  . adr_herr_id($t) . '»). Sustituir solo cambia la nota de la misma.'], 409);
    }
    return $t;
}

/* --- «Tenla siempre a mano» (03-11) ----------------------------------
   El aviso para añadir la cuenta a la pantalla de inicio del móvil. Sale
   la primera vez que entra; con «Ahora no», una vez más, dos entradas
   después (la tercera, si lo vio en la primera), y luego nunca. Nunca con
   «No volver a mostrar», con la app ya instalada, desde un ordenador, o si
   Adrián lo ha apagado para esa persona (`instalar_no`, desde la consola).

   Lo que llega aquí es solo lo que pulsó. Qué teléfono y qué navegador usa
   no sale del dispositivo. */
function adr_instalar_toca(array $f): array {
    $sugerir = !(int)($f['instalar_no'] ?? 0);
    $e = $f['instalar_estado'] ?? null;
    $toca = $sugerir && ($e === null
        || (preg_match('/^luego:(\d+)$/', (string)$e, $m) && (int)$f['instalar_entradas'] >= (int)$m[1]));
    return ['sugerir' => $sugerir, 'mostrar' => $toca,
            'ultima' => $e !== null && str_starts_with((string)$e, 'luego:'),
            'instalada' => $e === 'instalada'];
}

$a  = $_GET['a'] ?? '';
$in = adr_entrada();

/* Un verificador de mentira, con el mismo coste que uno de verdad.
   Sirve para que «este correo no existe» tarde lo mismo que «esta
   contraseña no es», que si no el reloj cuenta lo que la respuesta
   calla.

   Y tiene que ser un hash VÁLIDO, no uno inventado: password_verify()
   con un hash mal formado vuelve enseguida, que es justo lo que se
   quería evitar. Éste está generado de verdad, con los mismos
   parámetros, sobre una contraseña aleatoria que nadie conoce ni
   necesita conocer. */
const ADR_SOMBRA = '$argon2id$v=19$m=65536,t=4,p=1$TEJQYmppQXlTQVhjN2JHTg'
                 . '$RP3OLKQyBAojzMUGMWQfp2yJ+VUxJxN7f8vEL1wA/IM';

require __DIR__ . '/lib/sesion.php';
require_once __DIR__ . '/lib/correo.php';
require_once __DIR__ . '/lib/herramientas.php';

/* Todo lo que hace el Mac queda apuntado (acción y hora). */
/* Todo lo que el Mac CAMBIA queda apuntado. Lo que solo mira (recoger
   cada 5 minutos, las claves, el panel) no: con el recolector de fondo
   eran unas 1.500 filas al día que no decían nada y tapaban lo que sí. */
const ADR_RUTINA = ['recoger', 'recogido', 'claves', 'panel_mac', 'registro',
                    'firmas', 'pendientes', 'estado', 'por_reenviar', 'estado_pagos', 'estado_correo',
                    'correos_pendientes', 'conocidos', 'frenos'];
if (adr_es_el_mac($ADR) && $a !== '' && !in_array($a, ADR_RUTINA, true)) {
    adr_apunta($db, 'mac', $a);
}

/* Súbela con cada parche que toque el portal. */
const ADR_VERSION = '2026-12-30c';
const ADR_ACCIONES_NUEVAS = ['sesion_opinada', 'fin_terapia', 'seguimiento', 'seguimiento_hecho', 'panel_mac:fin', 'libreta', 'guardar_libreta', 'cambiar_clave', 'cuenta:sin_conexion', 'cuestionario:a_medias', 'plan:para_leer', 'cuestionario:ayuda_al_enviar', 'historial:atras', 'firma:documento_ue', 'datos_tercero', 'reserva_tercero', 'cerrar_cuenta_vacia', 'pagos:tercero_50', 'estado_pagos:servicio', 'invitar_pareja', 'firma:v3', 'retirar_permiso', 'publicar:permisos', 'publicar:sustituye_firma', 'consentimiento_pausa:bloqueo_huellas', 'ci_formulario', 'consentimiento_pausa', 'sesion:oculta_sin_firma', 'progreso:sin_corte', 'herramientas:seccion_plantilla', 'guardar_borrador:mac', 'pagos:pareja_60', 'crear_pago:servicio', 'embudo', 'cal:embudo', 'tarea:borrador_al_mac', 'orden:alta', 'firma:datos_de_antes', 'textos:pgs_ue', 'pagos:importe_50', 'pagos:eventos_defecto', 'pagos:importe_60', 'pagos:empezo_antes_1212', 'acceso', 'entrar:acceso', 'fallos', 'publicar:ref', 'publicar:503', 'publicar:id', 'cuestionario_personal', 'mios:cuestionario_personal', 'mios:audios', 'credito', 'credito_quitar', 'pagos:importe_2027', 'pagos:aviso_15', 'pagos:cal_uid', 'cal:resultado', 'citas:fin', 'asignar:objetivo', 'reasignar', 'mios:objetivo', 'mios:semanas_anteriores', 'mios:anteriores', 'herramientas:no_cuentan', 'tareas:cambiada', 'catalogo:grupo', 'mensaje:id', 'conocido:21', 'asignar:sustituye', 'archivar', 'unir', 'cuenta_de', 'publicar:orden',
                             'precargar', 'version', 'conocido', 'conocidos', 'freno', 'frenos', 'frenos_recogidos',
                             'instalar', 'instalar_no',
                             'consentimiento_vigente', 'ficha', 'biblioteca', 'interes', 'catalogo:temas'];

/* 11-11, noche: el tipo de cada herramienta, para agruparlas en la cuenta («Calma y
   momentos difíciles · 4»). Lo dice el catálogo en `grupo`; mientras el
   catálogo no lo traiga, esta tabla provisional (la misma que la consola,
   GRUPO_PROVISIONAL en consola.py). Los nombres son de andar por casa a
   propósito: lo ve el paciente, y no lleva ninguna categoría clínica. */
const ADR_GRUPOS_HERR = ['calma', 'pensamientos', 'emociones', 'afrontar', 'dia', 'descanso', 'rumbo', 'otras'];
const ADR_GRUPO_PROVISIONAL = [
    'respirar-aterrizar' => 'calma', 'bajar-intensidad' => 'calma', 'cortar-atracon' => 'calma', 'diario-panico' => 'calma',
    'autorregistro' => 'pensamientos', 'reestructuracion' => 'pensamientos', 'guia-modelo-cognitivo' => 'pensamientos',
    'posponer-preocupacion' => 'pensamientos', 'pu-8-1' => 'pensamientos', 'pu-8-2' => 'pensamientos',
    'rueda-emociones' => 'emociones', 'pu-5-1' => 'emociones', 'pu-6-1' => 'emociones', 'pu-7-1' => 'emociones',
    'pu-9-1' => 'emociones', 'pu-9-2' => 'emociones',
    'experimento-conductual' => 'afrontar', 'pu-10-1' => 'afrontar', 'pu-10-2' => 'afrontar', 'pu-11-1' => 'afrontar',
    'pu-11-2' => 'afrontar', 'conversacion-dificil' => 'afrontar',
    'activacion-conductual' => 'dia', 'planificar-semana' => 'dia', 'tarjeta-diaria' => 'dia', 'tarjeta-corta' => 'dia',
    'reparto-merito' => 'dia', 'dejar-que-cuente' => 'dia',
    'tarde-y-sueno' => 'descanso', 'dormir-mejor' => 'descanso',
    'valores' => 'rumbo', 'pu-3-5' => 'rumbo', 'pu-4-1' => 'rumbo', 'pu-4-2' => 'rumbo', 'pu-13-1' => 'rumbo', 'pu-13-2' => 'rumbo',
];

switch ($a) {

/* --- La sal ---------------------------------------------------------
   SIEMPRE contesta, exista o no la cuenta. Ver el comentario largo en
   arranque.php: decir «ese correo no existe» aquí es decir quién está
   en tratamiento. */
case 'sal': {
    $correo = adr_correo_normal((string)($in['correo'] ?? ''));
    if ($correo === '' || !filter_var($correo, FILTER_VALIDATE_EMAIL)) {
        adr_json(['sal' => adr_b64(adr_sal_falsa('-', $ADR['secreto']))]);
    }
    if (!adr_freno($db, 'sal:' . adr_huella(), 60)) adr_json(['error' => 'despacio'], 429);

    $q = $db->prepare('SELECT sal FROM pacientes WHERE correo = ? AND activado IS NOT NULL');
    $q->execute([$correo]);
    $f = $q->fetch();
    $sal = ($f && $f['sal']) ? $f['sal'] : adr_sal_falsa($correo, $ADR['secreto']);
    adr_json(['sal' => adr_b64($sal)]);
}

/* --- Entrar -------------------------------------------------------- */
case 'entrar': {
    $correo = adr_correo_normal((string)($in['correo'] ?? ''));
    $auth   = (string)($in['auth'] ?? '');
    if (!adr_freno($db, 'ent:' . $correo) || !adr_freno($db, 'ent:' . adr_huella(), 30)) {
        adr_json(['error' => 'demasiados intentos'], 429);
    }
    $q = $db->prepare('SELECT cod, envuelta, verificador FROM pacientes
                       WHERE correo = ? AND activado IS NOT NULL');
    $q->execute([$correo]);
    $f = $q->fetch();

    /* Si no hay cuenta se verifica igual contra la sombra, para que
       tarde lo mismo. Y el mensaje de error es el MISMO en los dos
       casos: «no hemos podido entrar». */
    $bien = $f
        ? password_verify($auth, $f['verificador'])
        : (password_verify($auth, ADR_SOMBRA) && false);

    if (!$bien) {
        if ($f) adr_apunta($db, $f['cod'], 'entrada fallida', false);
        adr_json(['error' => 'no hemos podido entrar'], 401);
    }
    adr_apunta($db, $f['cod'], 'entrada');
    /* 10-12 (nota de Offline del 20-11): si entra con su enlace personal
       (`acceso`), se gasta y se le lleva a donde dice (la firma). Solo si
       el enlace es de ESTA cuenta, no ha caducado y no se ha usado. */
    $ir = null;
    if (($t = (string)($in['acceso'] ?? '')) !== '' && preg_match('/^[A-Za-z0-9_-]{30,64}$/', $t)) {
        $q = $db->prepare('SELECT * FROM enlaces_acceso WHERE hash = ?');
        try { $q->execute([hash('sha256', $t)]); $ea = $q->fetch(); } catch (Throwable $e) { $ea = null; }
        if ($ea && $ea['cod'] === $f['cod'] && $ea['usado'] === null && strtotime((string)$ea['caduca']) > time()) {
            $db->prepare('UPDATE enlaces_acceso SET usado = ? WHERE hash = ?')->execute([adr_ahora(), $ea['hash']]);
            adr_apunta($db, $f['cod'], 'entró con un enlace de acceso');
            $ir = $ea['ir'];
        }
    }

    adr_freno_limpia($db, 'ent:' . $correo);
    /* instalar_entradas: para «Ahora no» del aviso de la pantalla de
       inicio, que vuelve dos entradas después (ver `instalar`). */
    $db->prepare('UPDATE pacientes SET ultimo = ?, instalar_entradas = instalar_entradas + 1 WHERE cod = ?')
       ->execute([adr_ahora(), $f['cod']]);
    adr_sesion_pon($f['cod'], $ADR['secreto']);
    adr_json(['ok' => true, 'envuelta' => adr_b64($f['envuelta'])] + ($ir ? ['ir' => $ir] : []));
}

/* --- Activar (primera vez) y restablecer -----------------------------
   Los dos hacen lo mismo: el navegador ya ha generado una pareja de
   claves nueva y una privada envuelta, y aquí solo se guardan.

   La diferencia entre activar y restablecer es de significado, no de
   código: al restablecer, la pareja es NUEVA, así que lo que el Mac
   ya había mandado deja de poder leerse. Por eso `publica_v` sube:
   es la señal de que el Mac tiene que reenviar. Sin ese número, el
   paciente entraría y vería sus documentos en gris para siempre sin
   que nadie se enterase. */
case 'activar':
case 'reset': {
    if (!adr_freno($db, 'act:' . adr_huella(), 20)) adr_json(['error' => 'despacio'], 429);

    /* Al activar, la información de protección de datos se tiene que
       haber visto (la casilla). Se comprueba ANTES de gastar el enlace:
       si no, un fallo aquí dejaría a la persona sin enlace válido. */
    if ($a === 'activar' && ($in['aviso'] ?? '') !== ADR_AVISO_V) {
        adr_json(['error' => 'falta aceptar la información de protección de datos'], 400);
    }
    /* 04-11: al activar, por qué no vale, con un código para cada caso
       (activar.php dice una cosa distinta en cada uno). El de la
       contraseña nueva sigue con su error de siempre, con el motivo al
       lado. */
    $tipo_f = $a === 'activar' ? 'alta' : 'reset';
    $estado = adr_ficha_estado($db, (string)($in['papel'] ?? ''), $tipo_f);
    if ($estado !== 'vale') {
        adr_json($a === 'activar' ? ['error' => 'enlace_' . $estado]
                                  : ['error' => 'ese enlace ya no vale', 'motivo' => $estado], 400);
    }
    $cod = adr_ficha_gasta($db, (string)($in['papel'] ?? ''), $tipo_f);
    if ($cod === null) adr_json(['error' => $a === 'activar' ? 'enlace_usado' : 'ese enlace ya no vale'], 400);

    $sal      = adr_deb64($in['sal'] ?? null, 16);
    $envuelta = adr_deb64($in['envuelta'] ?? null);
    $publica  = adr_deb64($in['publica'] ?? null, 32);
    $auth     = (string)($in['auth'] ?? '');
    if (!$sal || !$envuelta || !$publica || strlen($auth) < 20) {
        adr_json(['error' => 'faltan datos'], 400);
    }

    $db->prepare('UPDATE pacientes SET sal = ?, envuelta = ?, publica = ?,
                    publica_v = publica_v + 1, verificador = ?, activado = ?, sesion_desde = ?
                  WHERE cod = ?')
       ->execute([$sal, $envuelta, $publica,
                  password_hash($auth, PASSWORD_ARGON2ID), adr_ahora(), time(), $cod]);

    /* Al restablecer, lo que el Mac ya había dejado no se puede abrir
       con la clave nueva. Se marca para que el panel lo diga en vez
       de enseñar documentos que no abren, y para que el Mac sepa qué
       reenviar. No se borra: el Mac tiene el original, pero borrar
       aquí sería decidir por él. */
    if ($a === 'reset') {
        $db->prepare('UPDATE sobres SET recogido = NULL WHERE cod = ? AND direccion = 2')
           ->execute([$cod]);
    }

    if ($a === 'activar') {
        /* Qué versión de la información leyó, y cuándo: lo que hay que
           poder enseñar si alguien lo pregunta. */
        $db->prepare('UPDATE pacientes SET aviso_privacidad = ?, ci_exigido = 1 WHERE cod = ?')
           ->execute([ADR_AVISO_V . ' ' . adr_ahora(), $cod]);
        /* 04-11: el consentimiento vigente, ya, sin esperar al Mac (ver
           adr_ci_vigente). Solo si no tiene ninguno: al activar nunca lo
           tiene (`publicar` exige cuenta activa), pero no se duplica nada
           por si acaso. Si algo falla, la cuenta se activa igual y el Mac
           publica el suyo como siempre. */
        try {
            $ci = adr_ci_pausa($db)['activa'] ? null : adr_ci_vigente($db);
            $ya = $db->prepare("SELECT 1 FROM sobres WHERE cod = ? AND direccion = 2 AND titulo LIKE '%onsentimiento%' LIMIT 1");
            $ya->execute([$cod]);
            if ($ci && !$ya->fetch()) {
                $v = $db->prepare('SELECT publica_v FROM pacientes WHERE cod = ?');
                $v->execute([$cod]);
                $ahora = adr_ahora();
                $db->beginTransaction();
                $db->prepare("INSERT INTO sobres (cod, direccion, titulo, cifrado, para_v, creado, clase, requiere_firma)
                              VALUES (?,2,?,?,?,?,'documento',1)")
                   ->execute([$cod, $ci['titulo'], adr_sella_ci($ci, $publica), (int)$v->fetch()['publica_v'], $ahora]);
                $db->prepare('UPDATE pacientes SET ci_al_activar = ? WHERE cod = ?')
                   ->execute([$ci['sha256'] . ' ' . $ahora, $cod]);
                $db->commit();
            }
        } catch (Throwable $e) {
            if ($db->inTransaction()) $db->rollBack();
            adr_apunta($db, $cod, 'consentimiento al activar: no se ha podido dejar', false);
        }
    }
    /* Contraseña nueva con el consentimiento del portal aún sin firmar:
       el sobre viejo ya no lo abre su clave nueva. Se vuelve a sellar
       aquí mismo con el vigente, que el portal tiene, en vez de dejarlo
       «actualizando» (y lo demás cerrado) hasta que pase el Mac. */
    if ($a === 'reset') {
        $ci = adr_ci_vigente($db);
        $m = $db->prepare('SELECT ci_al_activar, publica_v FROM pacientes WHERE cod = ?');
        $m->execute([$cod]);
        $pm = $m->fetch();
        if ($ci && $pm && $pm['ci_al_activar']) {
            $db->prepare("UPDATE sobres SET cifrado = ?, para_v = ? WHERE cod = ? AND direccion = 2 AND requiere_firma = 1
                            AND firmado IS NULL AND titulo = ?")
               ->execute([adr_sella_ci($ci, $publica), (int)$pm['publica_v'], $cod, $ci['titulo']]);
        }
    }
    adr_apunta($db, $cod, $a === 'activar' ? 'activación de la cuenta' : 'contraseña nueva');
    adr_sesion_pon($cod, $ADR['secreto']);
    adr_json(['ok' => true]);
}

/* --- He olvidado la contraseña ---------------------------------------
   Contesta lo mismo exista o no la cuenta. Lo que cambia es si sale
   un correo, y eso no se ve desde fuera. */
/* ¿Vale este enlace? Sin gastarlo (04-11). Lo pregunta activar.php al
   abrirse, antes de pedir la contraseña. Mismo freno que activar: no
   sirve para ir probando papeles. */
case 'ficha': {
    if (!adr_freno($db, 'fic:' . adr_huella(), 30)) adr_json(['error' => 'despacio'], 429);
    $tipo = ($in['tipo'] ?? 'alta') === 'reset' ? 'reset' : 'alta';
    adr_json(['estado' => adr_ficha_estado($db, (string)($in['papel'] ?? ''), $tipo)]);
}

case 'olvide': {
    $correo = adr_correo_normal((string)($in['correo'] ?? ''));
    if (!adr_freno($db, 'olv:' . $correo, 5, 3600) || !adr_freno($db, 'olv:' . adr_huella(), 20)) {
        adr_json(['ok' => true]);   // ni siquiera el freno se nota
    }
    $q = $db->prepare('SELECT cod FROM pacientes WHERE correo = ? AND activado IS NOT NULL');
    $q->execute([$correo]);
    if ($f = $q->fetch()) {
        require_once __DIR__ . '/lib/correo.php';
        /* Lo manda el Mac en su pasada (5 minutos, o lo que tarde en
           despertarse): el enlace vale 24 horas y no 2, para no llegar ya
           caducado. */
        $horas = 24;
        $papel = adr_ficha($db, $f['cod'], 'reset', $horas);
        adr_correo_reset($ADR, $correo, $ADR['sitio'] . '/clave.php?p=' . $papel, $horas);
    }
    adr_json(['ok' => true]);
}

/* --- Cambiar la contraseña desde dentro (29-12) ------------------------
   Sabe la de ahora y ha entrado: NO es un restablecimiento. Su llave es la
   misma, solo cambia lo que la envuelve, así que `publica` y `publica_v` no
   se tocan y todo lo que tenía se sigue abriendo. Antes «Cambiar la
   contraseña» llevaba a «la he olvidado» y le cerraba sus documentos.
   Dos pasos con la misma puerta: con solo `actual`, comprueba y devuelve la
   envuelta (el navegador la abre y prueba la nueva antes de mandar nada);
   con lo demás, la guarda. */
case 'cambiar_clave': {
    $cod = adr_sesion($ADR['secreto']);
    if (!$cod) adr_json(['error' => 'entra primero'], 401);
    if (!adr_freno($db, 'camb:' . $cod, 12, 900)) adr_json(['error' => 'demasiados intentos'], 429);
    $q = $db->prepare('SELECT correo, envuelta, verificador FROM pacientes WHERE cod = ? AND activado IS NOT NULL');
    $q->execute([$cod]);
    $f = $q->fetch();
    if (!$f || !password_verify((string)($in['actual'] ?? ''), $f['verificador'])) {
        adr_apunta($db, $cod, 'cambio de contraseña fallido', false);
        adr_json(['error' => 'la de ahora no es'], 403);
    }
    if (!isset($in['auth'])) adr_json(['ok' => true, 'envuelta' => adr_b64($f['envuelta'])]);
    $sal      = adr_deb64($in['sal'] ?? null, 16);
    $envuelta = adr_deb64($in['envuelta'] ?? null);
    $auth     = (string)$in['auth'];
    if (!$sal || !$envuelta || strlen($envuelta) !== strlen($f['envuelta']) || strlen($auth) < 20) {
        adr_json(['error' => 'faltan datos'], 400);
    }
    /* Las tres juntas o ninguna. Y solo si nadie la ha cambiado entre medias. */
    $u = $db->prepare('UPDATE pacientes SET sal = ?, envuelta = ?, verificador = ?, sesion_desde = ? WHERE cod = ? AND verificador = ?');
    $u->execute([$sal, $envuelta, password_hash($auth, PASSWORD_ARGON2ID), time(), $cod, $f['verificador']]);
    if ($u->rowCount() !== 1) adr_json(['error' => 'ha cambiado entre medias'], 409);
    adr_apunta($db, $cod, 'contraseña cambiada');
    /* Esta pestaña sigue; las demás, fuera. */
    adr_sesion_pon($cod, $ADR['secreto']);
    /* Ya está cambiada: si el correo falla, no se dice que ha ido mal. */
    try { require_once __DIR__ . '/lib/correo.php'; adr_correo_cambiada($ADR, $f['correo']); } catch (Throwable $e) {}
    adr_json(['ok' => true]);
}

case 'salir': {
    setcookie('adr_s', '', ['expires' => 1, 'path' => '/', 'secure' => adr_es_https(),
                            'httponly' => true, 'samesite' => 'Strict']);
    adr_json(['ok' => true]);
}

/* --- Lo que el paciente ve y manda ----------------------------------- */

case 'mios': {
    $cod = adr_sesion($ADR['secreto']);
    if (!$cod) adr_json(['error' => 'entra primero'], 401);
    /* La copia firmada no sale como fila propia: va colgada del documento
       que firmó (copia_id), que es donde la persona la va a buscar. */
    $q = $db->prepare("SELECT s.id, s.titulo, s.creado, s.para_v, s.clase, s.requiere_firma, s.firmado, s.firma_v,
                              (SELECT c.id FROM sobres c WHERE c.copia_de = s.id AND c.cod = s.cod
                                 AND c.direccion = 2 ORDER BY c.id DESC LIMIT 1) AS copia_id,
                              (SELECT c.para_v FROM sobres c WHERE c.copia_de = s.id AND c.cod = s.cod
                                 AND c.direccion = 2 ORDER BY c.id DESC LIMIT 1) AS copia_v
                       FROM sobres s
                       WHERE s.cod = ? AND s.direccion = 2
                         AND s.clase NOT IN ('progreso','mensaje','agenda','copia','historial','objetivos','pago','orden','cuestionario_personal','permisos')
                       ORDER BY s.creado DESC, s.id DESC LIMIT 200");
    $q->execute([$cod]);

    /* El progreso va aparte: no es una fila de una lista, es una
       gráfica en su propia caja. */
    $g = $db->prepare("SELECT id, para_v FROM sobres
                       WHERE cod = ? AND direccion = 2 AND clase = 'progreso'
                       ORDER BY id DESC LIMIT 1");
    $g->execute([$cod]);
    $grafica = $g->fetch() ?: null;
    /* La próxima sesión: la publica el Mac sellada (día, hora, enlace de
       la videollamada). Como el progreso, una y la última. */
    $ag = $db->prepare("SELECT id, para_v FROM sobres
                        WHERE cod = ? AND direccion = 2 AND clase = 'agenda'
                        ORDER BY id DESC LIMIT 1");
    $ag->execute([$cod]);
    $agenda = $ag->fetch() ?: null;
    /* Lo que hizo antes de tener cuenta (en papel, por correo…): una
       lista que publica el Mac, sellada y sin puntuaciones. Una y la
       última, como el progreso. Se mezcla en «Hechas» (Mis tareas). */
    $hi = $db->prepare("SELECT id, para_v FROM sobres
                        WHERE cod = ? AND direccion = 2 AND clase = 'historial'
                        ORDER BY id DESC LIMIT 1");
    $hi->execute([$cod]);
    $historial = $hi->fetch() ?: null;
    /* 10-12: las frases de su cuestionario personal, igual. */
    $cp = $db->prepare("SELECT id, para_v FROM sobres
                        WHERE cod = ? AND direccion = 2 AND clase = 'cuestionario_personal'
                        ORDER BY id DESC LIMIT 1");
    $cp->execute([$cod]);
    $cpersonal = $cp->fetch() ?: null;
    /* «Mis objetivos»: uno y el último, sellado, sin aviso. */
    $ob = $db->prepare("SELECT id, para_v FROM sobres
                        WHERE cod = ? AND direccion = 2 AND clase = 'objetivos'
                        ORDER BY id DESC LIMIT 1");
    $ob->execute([$cod]);
    $objetivos = $ob->fetch() ?: null;
    /* 11-11: el orden de su cuenta (ver «orden» en `publicar`). */
    $or = $db->prepare("SELECT id, para_v FROM sobres
                        WHERE cod = ? AND direccion = 2 AND clase = 'orden'
                        ORDER BY id DESC LIMIT 1");
    $or->execute([$cod]);
    $orden = $or->fetch() ?: null;
    /* Sus justificantes de pago. El servidor sabe CUÁNDO subió uno, no
       qué hay dentro: el justificante va sellado al Mac. Para que ella
       vea a qué sesión corresponde cada uno, se guarda además una copia
       mínima sellada a SU clave (sin el fichero), como en los mensajes. */
    $ju = $db->prepare("SELECT s.id, s.creado,
                               (SELECT c.id FROM sobres c WHERE c.copia_de = s.id AND c.cod = s.cod
                                  AND c.clase = 'copia' ORDER BY c.id DESC LIMIT 1) AS copia_id,
                               (SELECT c.para_v FROM sobres c WHERE c.copia_de = s.id AND c.cod = s.cod
                                  AND c.clase = 'copia' ORDER BY c.id DESC LIMIT 1) AS copia_v
                        FROM sobres s
                        WHERE s.cod = ? AND s.direccion = 1 AND s.clase = 'justificante'
                        ORDER BY s.id DESC LIMIT 24");
    $ju->execute([$cod]);
    /* Se devuelve también su propia clave pública: crypto_box_seal_open
       la necesita, y el navegador no la tiene guardada en ningún sitio
       —lo que guarda es la privada envuelta—. No es un secreto: es
       pública, y sale de la misma cuenta que acaba de autenticarse. */
    $p = $db->prepare('SELECT publica, publica_v, conocido_cerrado, conocido_luego, freno_cerrado,
                              instalar_entradas, instalar_estado, instalar_no FROM pacientes WHERE cod = ?');
    $p->execute([$cod]);
    $f = $p->fetch();
    /* Y lo que tiene pendiente. Va aquí y no en otra llamada porque
       el panel las enseña juntas: dos peticiones para pintar una
       pantalla es una pantalla que se dibuja a trozos. */
    /* Lo caducado no sale: ni se puede hacer a tiempo ni debe quedarse
       en el contador para siempre. «antes del 10» incluye el día 10. */
    $t = $db->prepare("SELECT id, titulo, creado, caduca, tipo, para_v, plantilla, modo, hecho, actualizado, cambiada, origen, cifrado, objetivo, rol, hasta FROM tareas
                       WHERE cod = ? AND hecho IS NULL
                         AND (caduca IS NULL OR caduca = '' OR substr(caduca, 1, 10) >= ?)
                       ORDER BY id");
    $t->execute([$cod, adr_hoy()]);
    /* Cuántas preguntas tiene cada cuestionario, para decirle cuánto
       le va a llevar («2 min»). La plantilla no sale entera aquí. */
    $tareas = [];
    foreach ($t->fetchAll() as $x) {
        $pl = json_decode((string)$x['plantilla'], true);
        $x['preguntas'] = ($x['tipo'] === 'cuestionario' && is_array($pl)) ? count($pl['items'] ?? []) : null;
        /* 04-11: el nombre que ve el paciente («Tu estado de ánimo») en vez
           del técnico («PHQ-9»), si la plantilla lo trae. Solo para
           pintar: el título de la tarea sigue siendo el de siempre. */
        $x['titulo_paciente'] = ($x['tipo'] === 'cuestionario' && is_string($pl['titulo_paciente'] ?? null))
            ? mb_substr($pl['titulo_paciente'], 0, 80) : null;
        $x['modo'] = adr_modo_fila($x);
        $x['herr_id'] = $x['tipo'] === 'herramienta' ? adr_herr_id($x) : null;
        /* Lo que es para consultar (la rueda, una guía) no cuenta como
           pendiente (25-10; 30-10: cualquier lectura, también por id). */
        $x['lectura'] = adr_es_lectura($x);
        $x['rellenable'] = adr_rellenable($x);
        /* 11-11: una huella del sobre de la herramienta (no de lo que dice),
           para que la cuenta sepa si la nota ha cambiado (`sustituye`) sin
           volver a abrirla cada vez. */
        $x['cif'] = $x['cifrado'] !== null ? hash('crc32b', $x['cifrado']) : null;
        /* 19-12: lo que diga su plantilla de dónde va (manda sobre el catálogo). */
        $x['seccion'] = $x['tipo'] === 'herramienta' ? adr_seccion_plantilla($x) : null;
        $x['frecuencia'] = $x['tipo'] === 'herramienta' ? adr_frecuencia_plantilla($x) : null;
        unset($x['plantilla'], $x['cifrado']);
        $tareas[] = array_merge($x, adr_objetivo_de($x));
    }
    /* 17-10: las herramientas que viven después de empezarlas (un
       documento que se edita siempre, un registro de entradas), con lo
       justo para pintar la lista: cuántas entradas, de qué días, y su
       recordatorio si se lo ha puesto. */
    $vv = $db->prepare("SELECT id, titulo, creado, caduca, tipo, para_v, plantilla, modo, hecho, actualizado, cambiada, origen, cifrado, objetivo, rol, hasta FROM tareas
                        WHERE cod = ? AND tipo = 'herramienta' AND hecho IS NOT NULL AND hecho <> 'retirada'
                        ORDER BY id");
    $vv->execute([$cod]);
    $recs = $db->prepare('SELECT tarea, hora FROM recordatorios WHERE cod = ?');
    $recs->execute([$cod]);
    $rec = array_column($recs->fetchAll(), 'hora', 'tarea');
    $vivas = [];
    foreach ($vv->fetchAll() as $x) {
        $x['modo'] = adr_modo_fila($x);
        $x['herr_id'] = adr_herr_id($x);
        $x['lectura'] = adr_es_lectura($x);
        $x['rellenable'] = adr_rellenable($x);
        $x['cif'] = $x['cifrado'] !== null ? hash('crc32b', $x['cifrado']) : null;
        $x['seccion'] = adr_seccion_plantilla($x);
        $x['frecuencia'] = adr_frecuencia_plantilla($x);
        unset($x['plantilla'], $x['cifrado']);
        if ($x['modo'] === 'una') continue;
        $vivas[] = array_merge($x, adr_objetivo_de($x));
    }
    $marca_h = function (array &$x) use ($db, $rec) {
        if (($x['tipo'] ?? '') !== 'herramienta') return;
        $x['recordar'] = $rec[$x['id']] ?? null;
        if ($x['modo'] === 'registro') {
            $e = $db->prepare("SELECT COUNT(*) AS n, MAX(fecha) AS ultima FROM entradas WHERE tarea = ? AND borrada = 0");
            $e->execute([$x['id']]);
            $f = $e->fetch();
            $x['entradas'] = (int)$f['n']; $x['ultima'] = $f['ultima'];
            $h = $db->prepare("SELECT 1 FROM entradas WHERE tarea = ? AND borrada = 0 AND fecha = ?");
            $h->execute([$x['id'], adr_hoy()]);
            $x['hoy'] = (bool)$h->fetch();
            /* 11-11: la semana en curso (de lunes a hoy): qué días tienen
               apunte y cuántos apuntes hay, para los puntos L-D y el «3
               esta semana». Fechas, que el servidor ya tenía. */
            $lunes = adr_madrid(adr_hoy())->modify('-' . ((int)adr_madrid(adr_hoy())->format('N') - 1) . ' days')->format('Y-m-d');
            $s = $db->prepare("SELECT fecha, COUNT(*) AS n FROM entradas WHERE tarea = ? AND borrada = 0 AND fecha >= ?
                               GROUP BY fecha ORDER BY fecha");
            $s->execute([$x['id'], $lunes]);
            $sem = $s->fetchAll();
            $x['semana'] = array_column($sem, 'fecha');
            $x['semana_n'] = array_sum(array_map('intval', array_column($sem, 'n')));
        }
    };
    foreach ($tareas as &$x) $marca_h($x);
    unset($x);
    foreach ($vivas as &$x) $marca_h($x);
    unset($x);
    /* Y lo que ya ha hecho: qué y cuándo, sin puntuación (la puntuación
       vive en la gráfica). Sin esto, lo que entrega cae en un pozo. */
    $h = $db->prepare("SELECT titulo, tipo, hecho, plantilla, modo FROM tareas
                       WHERE cod = ? AND hecho IS NOT NULL AND hecho <> 'retirada'
                       ORDER BY hecho DESC LIMIT 80");
    $h->execute([$cod]);
    /* Lo vivo y los registros no «se completan»: siguen en su apartado de «Mi espacio». */
    $hechas = array_slice(array_values(array_map(fn($x) => ['titulo' => $x['titulo'], 'tipo' => $x['tipo'], 'hecho' => $x['hecho'],
            'titulo_paciente' => (function ($pl) { $pl = json_decode((string)$pl, true);
                return is_array($pl) && is_string($pl['titulo_paciente'] ?? null) ? mb_substr($pl['titulo_paciente'], 0, 80) : null; })($x['plantilla'])],
        array_filter($h->fetchAll(), fn($x) => adr_modo_fila($x) === 'una'))), 0, 40);

    /* Los mensajes, en su propio hilo y en las dos direcciones. */
    $ms = $db->prepare("SELECT s.id, s.direccion, s.para_v, s.creado,
                               (SELECT c.id FROM sobres c WHERE c.copia_de = s.id AND c.cod = s.cod
                                  AND c.clase = 'copia' ORDER BY c.id DESC LIMIT 1) AS copia_id,
                               (SELECT c.para_v FROM sobres c WHERE c.copia_de = s.id AND c.cod = s.cod
                                  AND c.clase = 'copia' ORDER BY c.id DESC LIMIT 1) AS copia_v
                        FROM sobres s
                        WHERE s.cod = ? AND s.clase = 'mensaje'
                        ORDER BY s.id DESC LIMIT 60");
    $ms->execute([$cod]);

    /* Y la pública del Mac, que es a la que el navegador sella lo que
       entrega. Es pública: va aquí y no en una petición aparte. */
    $m = $db->query("SELECT valor FROM ajustes WHERE clave = 'mac_publica'")->fetch();

    /* Y su propio código de cuenta. No es un secreto —es suyo y ya está
       autenticado— y hace falta para meterlo DENTRO del sobre sellado:
       el servidor sabe de quién es cada entrega, pero el Mac que lo
       descifra no, y sin el código no sabría en qué historia archivarlo.

       Con esto los dos caminos son idénticos: la hoja suelta de /h/ lo
       saca del fragmento de la URL, y la cuenta de aquí. El Mac abre
       los dos igual. */
    adr_json(['v' => (int)$f['publica_v'], 'publica' => adr_b64($f['publica']),
              'cod' => $cod,
              'mac_publica' => $m ? $m['valor'] : null,
              /* 04-11: si le falta el consentimiento, lo que se rellena
                 sale cerrado («Primero, el consentimiento») y el
                 consentimiento, el primero. El servidor lo corta igual
                 (adr_ci_corta): esto es para que lo vea. */
              'consentimiento' => adr_ci_falta($db, $cod),
              /* 29-12: cómo quedan sus permisos del v3 si ha retirado alguno. */
              'permisos' => (function () use ($db, $cod) {
                  $q = $db->prepare("SELECT id, para_v FROM sobres WHERE cod = ? AND direccion = 2 AND clase = 'permisos' ORDER BY id DESC LIMIT 1");
                  $q->execute([$cod]);
                  return $q->fetch() ?: null;
              })(),
              /* 04-11: la biblioteca «Para cuando lo necesites» (lo que el
                 catálogo marca `abierta`), con la tarea que ya tenga de cada
                 una: `asignada` = se la mandó Adrián (entonces sale donde
                 ya la tiene, no aquí); si no, la de la biblioteca, si la
                 ha abierto alguna vez. */
              'biblioteca' => (function () use ($ADR, $db, $cod) {
                  $bib = adr_biblioteca($ADR);
                  if (!$bib) return [];
                  $q = $db->prepare("SELECT id, plantilla, origen FROM tareas WHERE cod = ? AND tipo = 'herramienta'
                                     AND (hecho IS NULL OR hecho <> 'retirada') ORDER BY id");
                  $q->execute([$cod]);
                  $suyas = [];
                  foreach ($q->fetchAll() as $t) {
                      $h = adr_herr_id($t);
                      if (!$h || !isset($bib[$h])) continue;
                      $asig = ($t['origen'] ?? '') !== 'biblioteca';
                      if (!isset($suyas[$h]) || $asig) $suyas[$h] = ['tarea' => (int)$t['id'], 'asignada' => $asig];
                  }
                  $out = [];
                  foreach ($bib as $id => $d) {
                      $out[] = ['id' => $id, 'titulo' => mb_substr((string)($d['titulo'] ?? $id), 0, 80),
                                'para_que' => is_string($d['para_que'] ?? null) ? mb_substr($d['para_que'], 0, 240) : null,
                                'lectura' => ($d['tipo'] ?? '') === 'lectura' || in_array($id, ADR_SIEMPRE_A_MANO, true),
                                'tarea' => $suyas[$id]['tarea'] ?? null, 'asignada' => $suyas[$id]['asignada'] ?? false];
                  }
                  return $out;
              })(),
              /* 04-11: «Me interesaría trabajar…»: el catálogo de temas,
                 tal cual lo pinta la cuenta (texto público). */
              'temas' => (function () use ($ADR) {
                  $c = adr_catalogo($ADR, 'temas');
                  if (!is_array($c) || !is_array($c['temas'] ?? null)) return null;
                  $t = fn($x, $n) => is_string($x) ? mb_substr($x, 0, $n) : '';
                  return ['titulo' => $t($c['titulo'] ?? 'Me interesaría trabajar…', 80), 'explicacion' => $t($c['explicacion'] ?? '', 600),
                          'aviso' => $t($c['aviso'] ?? '', 400), 'tras_enviar' => $t($c['tras_enviar'] ?? 'Gracias.', 300),
                          'max_texto' => max(50, min(2000, (int)($c['max_texto'] ?? 500))),
                          'temas' => array_values(array_map(fn($x) => ['id' => (string)$x['id'], 'titulo' => $t($x['titulo'], 80),
                                                                       'descripcion' => $t($x['descripcion'] ?? '', 200)],
                              array_filter($c['temas'], fn($x) => is_array($x) && preg_match('/^[a-z0-9_-]{1,40}$/', (string)($x['id'] ?? ''))
                                                                  && is_string($x['titulo'] ?? null))))];
              })(),
              'titulos_paciente' => adr_titulos_paciente($ADR),
              /* La tarjeta «¿Cómo me conociste?» (03-11). No es una tarea:
                 no está en `tareas`, así que no cuenta en el globo, ni en
                 la víspera, ni en los recordatorios, ni en antes_sesion.
                 04-11: hasta contestarla, siempre. Quien la aplazó con el
                 «Ahora no» de antes la vuelve a ver ya (`conocido_luego`
                 se queda, pero ya no cuenta). */
              'conocido' => ['mostrar' => $f['conocido_cerrado'] === null],
              /* 09-11: «¿Qué casi te frenó…?», su propia tarjeta, también
                 a quien ya contestó la de arriba. */
              'freno' => ['mostrar' => $f['freno_cerrado'] === null],
              /* El aviso de la pantalla de inicio (03-11). El servidor
                 solo dice si TOCA; si este dispositivo lo admite, si es un
                 móvil y si ya está instalada lo mira el navegador, y no se
                 manda. `sugerir` = false: Adrián lo ha apagado para esta
                 persona, y entonces tampoco sale en Ajustes. */
              'instalar' => adr_instalar_toca($f),
              'progreso' => $grafica ? ['id' => (int)$grafica['id'],
                                        'para_v' => (int)$grafica['para_v']] : null,
              'agenda' => $agenda ? ['id' => (int)$agenda['id'],
                                     'para_v' => (int)$agenda['para_v']] : null,
              'historial' => $historial ? ['id' => (int)$historial['id'],
                                           'para_v' => (int)$historial['para_v']] : null,
              'objetivos' => $objetivos ? ['id' => (int)$objetivos['id'],
                                           'para_v' => (int)$objetivos['para_v']] : null,
              'orden' => $orden ? ['id' => (int)$orden['id'], 'para_v' => (int)$orden['para_v']] : null,
              'cuestionario_personal' => $cpersonal ? ['id' => (int)$cpersonal['id'], 'para_v' => (int)$cpersonal['para_v']] : null,
              /* 10-12: los audios guiados que hay (`audio.id` de la
                 herramienta → su fichero en audios/). Genéricos. */
              'audios' => (function () {
                  $out = [];
                  foreach (glob(__DIR__ . '/audios/*.{m4a,mp3}', GLOB_BRACE) ?: [] as $f) {
                      $n = basename($f);
                      $id = preg_replace('/\.(m4a|mp3)$/', '', $n);
                      if (preg_match('/^[a-z0-9-]{1,80}$/', $id) && (!isset($out[$id]) || str_ends_with($n, '.m4a'))) $out[$id] = $n;
                  }
                  return (object)$out;
              })(),
              /* 11-11: en qué apartado va cada herramienta (`seccion`) y cada
                 cuánto se usa (`frecuencia`), con su «para qué», tal como lo
                 dice el catálogo, que es texto público: todas, también las de
                 la biblioteca que aún no ha abierto (son unos 3 kB). */
              'catalogo_tareas' => (function () use ($ADR) {
                  $out = [];
                  foreach (adr_catalogo($ADR, 'herramientas') ?? [] as $d) {
                      if (!is_array($d) || !is_string($d['id'] ?? null)) continue;
                      $sec = in_array($d['seccion'] ?? null, ['herramientas', 'tareas'], true) ? $d['seccion'] : null;
                      $fr = in_array($d['frecuencia'] ?? null, ['siempre_a_mano', 'cuando_lo_necesites', 'diaria',
                                                               'cada_vez_que_ocurra', 'una_vez'], true) ? $d['frecuencia'] : null;
                      $out[$d['id']] = ['seccion' => $sec, 'frecuencia' => $fr,
                          'para_que' => is_string($d['para_que'] ?? null) ? mb_substr($d['para_que'], 0, 240) : null,
                          'grupo' => in_array($d['grupo'] ?? null, ADR_GRUPOS_HERR, true) ? $d['grupo']
                                     : (ADR_GRUPO_PROVISIONAL[$d['id']] ?? 'otras')];
                  }
                  return (object)$out;
              })(),
              'justificantes' => $ju->fetchAll(),
              'despues' => (function () use ($db, $cod) {
                  $q = $db->prepare('SELECT cod, sesion_opinada, fin_terapia, seguimiento, seguimiento_hecho FROM pacientes WHERE cod = ?');
                  $q->execute([$cod]);
                  $p = $q->fetch();
                  return ['opinada' => $p['sesion_opinada'], 'fin' => $p['fin_terapia'], 'quiere' => $p['seguimiento'],
                          'toca' => adr_seguimiento_toca($db, $p)];
              })(),
              'libreta' => (function () use ($db, $cod) {
                  $q = $db->prepare('SELECT libreta IS NOT NULL AS hay, libreta_v, libreta_rev FROM pacientes WHERE cod = ?');
                  $q->execute([$cod]);
                  $l = $q->fetch();
                  return ['hay' => (bool)$l['hay'], 'v' => (int)$l['libreta_v'], 'rev' => (int)$l['libreta_rev']];
              })(),
              'invitar_pareja' => (function () use ($db, $cod) {
                  require_once __DIR__ . '/lib/pagos.php';
                  adr_pagos_tabla($db);
                  return adr_pareja_invita($db, $cod);
              })(),
              'datos_tercero' => adr_tercero_datos($db, $cod),
              'pagos' => (function () use ($db, $ADR, $cod) {
                  /* Sus citas de pago (de los últimos 90 días y los próximos 60),
                     con el enlace para pagarlas. Sin datos clínicos: fecha,
                     importe y si está pagada. */
                  require_once __DIR__ . '/lib/pagos.php';
                  adr_pagos_tabla($db);
                  $q = $db->prepare("SELECT inicio, fin, importe, pagado_en, token, reembolsado, servicio FROM citas
                                     WHERE cod = ? AND estado = 'activa' AND inicio >= ? AND inicio <= ?
                                     ORDER BY inicio");
                  $q->execute([$cod, date('c', time() - 90 * 86400), date('c', time() + 60 * 86400)]);
                  return array_map(fn($c) => ['inicio' => $c['inicio'], 'fin' => adr_cita_fin($c), 'importe' => (int)$c['importe'],
                      'pagado' => $c['pagado_en'] !== null, 'reembolsado' => (bool)$c['reembolsado'],
                      'sin_pregunta' => in_array($c['servicio'] ?? null, ['tercero', 'pareja'], true),
                      'url_pago' => $c['pagado_en'] === null ? adr_pagos_url($ADR, $c['token']) : null], $q->fetchAll());
              })(),
              'documentos' => (function () use ($q, $db, $cod) {
                  /* Un documento para firmar sin firmar con clave vieja que ya
                     tiene su gemelo con la clave nueva no se enseña: sobra. */
                  $v = (int)($db->query('SELECT publica_v FROM pacientes WHERE cod = ' . $db->quote($cod))->fetch()['publica_v'] ?? 0);
                  $filas = $q->fetchAll();
                  $sf = adr_ci_sin_firma($db, $cod);
                  $pa = adr_ci_pausa($db)['activa'];
                  $filas = array_filter($filas, fn($f) => !adr_ci_oculta($f, $sf, $pa));
                  $nuevos = [];
                  foreach ($filas as $f) if ((int)$f['requiere_firma'] && (int)$f['para_v'] === $v) $nuevos[$f['titulo']] = true;
                  return array_values(array_filter($filas, fn($f) => !((int)$f['requiere_firma'] && !$f['firmado']
                      && (int)$f['para_v'] !== $v && isset($nuevos[$f['titulo']]))));
              })(), 'tareas' => $tareas, 'herramientas_vivas' => $vivas,
              'hechas' => $hechas,
              /* 12-11: «Tareas anteriores»: lo archivado, para que lo relea
                 (solo lectura). Título, fechas y cuántos apuntes: lo que el
                 servidor ya tenía; lo escrito sigue sellado a su clave. */
              'anteriores' => (function () use ($db, $cod) {
                  $q = $db->prepare("SELECT t.id, t.titulo, t.tipo, t.plantilla, t.modo, t.para_v, t.creado, t.archivada, t.cifrado, t.objetivo,
                                            (SELECT COUNT(*) FROM entradas e WHERE e.tarea = t.id AND e.borrada = 0) AS apuntes
                                     FROM tareas t WHERE t.cod = ? AND t.tipo = 'herramienta' AND t.archivada IS NOT NULL
                                     ORDER BY t.archivada DESC LIMIT 60");
                  $q->execute([$cod]);
                  return array_map(fn($x) => ['id' => (int)$x['id'], 'titulo' => $x['titulo'], 'modo' => adr_modo_fila($x),
                      'herr_id' => adr_herr_id($x), 'para_v' => (int)$x['para_v'], 'creado' => $x['creado'],
                      'archivada' => $x['archivada'], 'apuntes' => (int)$x['apuntes'], 'objetivo' => $x['objetivo'],
                      'cif' => $x['cifrado'] !== null ? hash('crc32b', $x['cifrado']) : null], $q->fetchAll());
              })(),
              'mensajes' => array_reverse($ms->fetchAll())]);
}

case 'abrir': {
    $cod = adr_sesion($ADR['secreto']);
    if (!$cod) adr_json(['error' => 'entra primero'], 401);
    $q = $db->prepare('SELECT cifrado, para_v, clase, titulo, requiere_firma, firmado FROM sobres WHERE id = ? AND cod = ? AND direccion = 2');
    $q->execute([(int)($_GET['id'] ?? 0), $cod]);
    $f = $q->fetch();
    if (!$f || adr_ci_oculta($f, adr_ci_sin_firma($db, $cod), adr_ci_pausa($db)['activa'])) adr_json(['error' => 'no existe'], 404);
    adr_json(['cifrado' => adr_b64($f['cifrado']), 'para_v' => (int)$f['para_v']]);
}

case 'subir': {
    $cod = adr_sesion($ADR['secreto']);
    if (!$cod) adr_json(['error' => 'entra primero'], 401);
    $cifrado = adr_deb64($in['cifrado'] ?? null);
    /* Tope de tamaño: un cuestionario sellado son ~500 bytes. 64 kB es
       generosísimo y a la vez impide que esto sea un disco duro. */
    if (!$cifrado || strlen($cifrado) > 65536) adr_json(['error' => 'sobre no válido'], 400);
    if (!adr_freno($db, 'sub:' . $cod, 40, 3600)) adr_json(['error' => 'despacio'], 429);
    $db->prepare('INSERT INTO sobres (cod, direccion, cifrado, creado) VALUES (?,1,?,?)')
       ->execute([$cod, $cifrado, adr_ahora()]);
    adr_json(['ok' => true]);
}

/* --- El justificante de pago ----------------------------------------
   Una foto o un PDF de la transferencia, sellado en su navegador a la
   clave del Mac: el servidor guarda algo que no puede abrir, como todo
   lo demás. Va aparte de `subir` por el tamaño: un cuestionario son
   500 bytes y una foto, aunque el navegador la reduzca antes, puede
   llegar a un par de megas; un PDF escaneado, a más.

   La copia que acompaña es mínima —a qué sesión es, cómo se llamaba el
   fichero, cuándo— y va sellada a SU clave, para que en su cuenta vea
   «enviado el…» sin que el servidor sepa de qué sesión se trata. */
case 'justificante': {
    $cod = adr_sesion($ADR['secreto']);
    if (!$cod) adr_json(['error' => 'entra primero'], 401);
    $cifrado = adr_deb64($in['cifrado'] ?? null);
    if (!$cifrado) adr_json(['error' => 'justificante no válido'], 400);
    /* 15 MB de archivo son unos 20 MB sellados (va en base64 dentro). */
    if (strlen($cifrado) > 21 * 1024 * 1024) {
        adr_json(['error' => 'el archivo es demasiado grande (máximo 15 MB)'], 413);
    }
    $copia = !empty($in['copia']) ? adr_deb64($in['copia']) : null;
    if ($copia !== null && (!$copia || strlen($copia) > 4096)) adr_json(['error' => 'copia no válida'], 400);
    if (!adr_freno($db, 'just:' . $cod, 12, 86400)) adr_json(['error' => 'despacio'], 429);
    $db->prepare("INSERT INTO sobres (cod, direccion, cifrado, creado, clase)
                  VALUES (?,1,?,?,'justificante')")
       ->execute([$cod, $cifrado, adr_ahora()]);
    $jid = (int)$db->lastInsertId();
    if ($copia) {
        $v = $db->prepare('SELECT publica_v FROM pacientes WHERE cod = ?');
        $v->execute([$cod]);
        $db->prepare("INSERT INTO sobres (cod, direccion, titulo, cifrado, para_v, creado, clase, copia_de)
                      VALUES (?,2,'Mi justificante',?,?,?,'copia',?)")
           ->execute([$cod, $copia, (int)$v->fetch()['publica_v'], adr_ahora(), $jid]);
    }
    adr_apunta($db, $cod, 'justificante de pago');
    adr_json(['ok' => true]);
}

/* --- Mensajes y firmas, del lado del paciente ------------------------ */

/* Escribirle a Adrián. El mensaje va sellado a la clave del Mac, igual
   que un cuestionario: el servidor transporta y no lee.

   Y la pantalla dice lo que esto NO es. Un canal de mensajes dentro de
   una consulta es la cosa que más fácil se confunde con un timbre de
   urgencias, y la confusión aquí no se paga con una queja. */
case 'escribir': {
    $cod = adr_sesion($ADR['secreto']);
    if (!$cod) adr_json(['error' => 'entra primero'], 401);
    $cifrado = adr_deb64($in['cifrado'] ?? null);
    /* Con archivo adjunto (17-10): hasta 15 MB de archivo, unos 21 MB sellados. */
    $adj = !empty($in['adjunto']);
    if (!$cifrado || strlen($cifrado) > ($adj ? 21 * 1024 * 1024 : 65536)) {
        adr_json(['error' => $adj ? 'el archivo es demasiado grande (máximo 15 MB)' : 'mensaje no válido'], $adj ? 413 : 400);
    }
    if (!adr_freno($db, 'msg:' . $cod, 30, 3600)) adr_json(['error' => 'despacio'], 429);
    if ($adj && !adr_freno($db, 'adj:' . $cod, 20, 86400)) adr_json(['error' => 'demasiados archivos hoy'], 429);
    /* La copia para releerlo, sellada en su navegador a SU clave. Va
       colgada del mensaje (copia_de) y se borra con él. */
    $copia = !empty($in['copia']) ? adr_deb64($in['copia']) : null;
    if ($copia !== null && (!$copia || strlen($copia) > 65536)) adr_json(['error' => 'copia no válida'], 400);
    $db->prepare("INSERT INTO sobres (cod, direccion, cifrado, creado, clase)
                  VALUES (?,1,?,?,'mensaje')")
       ->execute([$cod, $cifrado, adr_ahora()]);
    $mid = (int)$db->lastInsertId();
    if ($copia) {
        $v = $db->prepare('SELECT publica_v FROM pacientes WHERE cod = ?');
        $v->execute([$cod]);
        $db->prepare("INSERT INTO sobres (cod, direccion, titulo, cifrado, para_v, creado, clase, copia_de)
                      VALUES (?,2,'Mi mensaje',?,?,?,'copia',?)")
           ->execute([$cod, $copia, (int)$v->fetch()['publica_v'], adr_ahora(), $mid]);
    }
    adr_apunta($db, $cod, $adj ? 'mensaje con archivo' : 'mensaje');
    /* A Adrián le llega un correo (17-10: si alguien escribe, puede ser
       algo). Sin contenido: el servidor no lo puede leer. Como mucho uno
       cada 10 minutos por cuenta. */
    require_once __DIR__ . '/lib/correo.php';
    if (adr_freno($db, 'avisoadr:' . $cod, 1, 600)) {
        $a = (string)((adr_google_cred($ADR) ?: [])['remite'] ?? ($ADR['remite'] ?? 'hola@adricamente.com'));
        $t = "Te han escrito en el portal" . ($adj ? ", con un archivo adjunto" : "") . ".\n\nCuenta: $cod\n"
           . "Hora: " . (new DateTimeImmutable('now', new DateTimeZone('Europe/Madrid')))->format('d/m/Y H:i') . "\n\n"
           . "Ábrelo en la consola (Hoy → Mensajes). Por seguridad, el correo no lleva el contenido.\n";
        adr_manda($ADR, $a, 'Mensaje nuevo en el portal' . ($adj ? ' (con archivo)' : ''), $t,
                  adr_correo_marco('Mensaje nuevo', adr_correo_t('Te han escrito en el portal')
                      . adr_correo_p(nl2br(htmlspecialchars($t))), 'Ábrelo en la consola.', true), 'aviso_adrian');
    }
    adr_json(['ok' => true]);
}

/* Firmar un documento.
   -------------------------------------------------------------------
   El servidor no sabe QUÉ se ha firmado —va cifrado— pero sí que se
   firmó y cuándo. Eso es exactamente lo que un consentimiento
   informado necesita poder demostrar, y lo único que puede guardar sin
   romper la promesa.

   Y se guarda además un sobre sellado con lo que el paciente teclea
   como firma, para que el Mac tenga la prueba completa. */
/* Antes de firmar el consentimiento, la contraseña otra vez: se
   comprueba como al entrar y se devuelve un permiso de diez minutos para
   firmar, más lo que el servidor ve en ese momento (su hora, la IP y el
   navegador), que el navegador mete DENTRO del sobre sellado al Mac. */
case 'confirmar_firma': {
    $cod = adr_sesion($ADR['secreto']);
    if (!$cod) adr_json(['error' => 'entra primero'], 401);
    if (!adr_freno($db, 'firma:' . $cod, 10, 900)) adr_json(['error' => 'demasiados intentos'], 429);
    $q = $db->prepare('SELECT envuelta, verificador FROM pacientes WHERE cod = ? AND activado IS NOT NULL');
    $q->execute([$cod]);
    $f = $q->fetch();
    if (!$f || !password_verify((string)($in['auth'] ?? ''), $f['verificador'])) {
        adr_apunta($db, $cod, 'contraseña mal al firmar', false);
        adr_json(['error' => 'la contraseña no es correcta'], 401);
    }
    $hasta = time() + 600;
    $ip = trim(explode(',', (string)($_SERVER['HTTP_X_FORWARDED_FOR'] ?? $_SERVER['REMOTE_ADDR'] ?? ''))[0]);
    adr_json(['ok' => true, 'envuelta' => adr_b64($f['envuelta']),
              'permiso' => $hasta . '.' . hash_hmac('sha256', "firma:$cod|$hasta", $ADR['secreto']),
              'servidor' => ['hora' => adr_ahora(), 'ip' => mb_substr($ip, 0, 45),
                             'navegador' => mb_substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 200)]]);
}

case 'ci_formulario': {
    /* 28-12: el formulario del consentimiento y sus textos, solo con la
       sesión iniciada. Ver lib/consentimiento.php. */
    if (!adr_sesion($ADR['secreto'])) adr_json(['error' => 'entra primero'], 401);
    require_once __DIR__ . '/lib/consentimiento.php';
    adr_json(adr_ci_formulario($ADR));
}

case 'firmar': {
    $cod = adr_sesion($ADR['secreto']);
    if (!$cod) adr_json(['error' => 'entra primero'], 401);
    $id = (int)($in['id'] ?? 0);
    $cifrado = adr_deb64($in['cifrado'] ?? null);
    if (!$cifrado) adr_json(['error' => 'falta la firma'], 400);
    /* La copia para el paciente, sellada en su navegador a su clave: el
       texto que firmó, su nombre, la hora y la huella. El servidor
       guarda otro bloque que no puede leer. */
    $copia = !empty($in['copia']) ? adr_deb64($in['copia']) : null;
    if ($copia !== null && (!$copia || strlen($copia) > 512 * 1024)) adr_json(['error' => 'copia no válida'], 400);
    /* 1 = solo el nombre; 2 = con datos y la casilla antigua («no se
       graban», que contradecía el apartado 4); 3 = la buena (14-10);
       4 = el v3, con sus dos casillas (29-12). */
    $version = in_array((int)($in['version'] ?? 1), [1, 4], true) ? (int)$in['version'] : 1;
    $huella = preg_match('/^[0-9a-f]{64}$/', (string)($in['huella'] ?? '')) ? (string)$in['huella'] : null;

    $q = $db->prepare("SELECT titulo, requiere_firma, firmado, firma_v FROM sobres
                       WHERE id = ? AND cod = ? AND direccion = 2");
    $q->execute([$id, $cod]);
    $f = $q->fetch();
    if (!$f || !(int)$f['requiere_firma']) adr_json(['error' => 'ese documento no se firma'], 400);
    $es_ci = (bool)preg_match('/consentimiento/iu', (string)$f['titulo']);
    /* El consentimiento solo se firma con el formulario completo y la
       contraseña recién comprobada. */
    if ($es_ci) {
        /* 28-12: en pausa no se firma, tampoco desde una página que se
           quedó abierta con el de antes. */
        if (adr_ci_pausa($db)['activa']) adr_json(['error' => 'Este documento se está actualizando: de momento no hay que firmarlo. Te avisaré cuando esté.'], 409);
        if ($version !== 4) adr_json(['error' => 'Actualiza la página (hemos cambiado el formulario) y vuelve a firmar.'], 409);
    }
    /* El v3: solo un texto de los definitivos, y con la contraseña. Todos
       llevan el mismo título, también el aviso a los padres. */
    if ($version === 4) {
        if (adr_ci_pausa($db)['activa']) adr_json(['error' => 'Este documento se está actualizando: de momento no hay que firmarlo. Te avisaré cuando esté.'], 409);
        if ($huella === null || !isset(ADR_CI_HUELLAS[$huella])) adr_json(['error' => 'Este documento no es el vigente: no lo firmes. Te mando el nuevo.'], 409);
        [$hasta, $mac] = array_pad(explode('.', (string)($in['permiso'] ?? ''), 2), 2, '');
        if ((int)$hasta < time() || !hash_equals(hash_hmac('sha256', "firma:$cod|" . (int)$hasta, $ADR['secreto']), $mac)) {
            adr_json(['error' => 'Vuelve a escribir tu contraseña y firma otra vez.'], 403);
        }
    }
    /* 29-12: lo firmado, firmado está. Antes se podía volver a firmar para
       completar los datos (firma_v < 2); con el v3 firman el nuevo. */
    if ($f['firmado']) adr_json(['error' => 'ya estaba firmado'], 409);

    $db->beginTransaction();
    try {
        $db->prepare('UPDATE sobres SET firmado = ?, firma_v = ?, firma_huella = ? WHERE id = ?')
           /* La huella del v3 NO se guarda en claro: hay una por documento, y
              diría quién va en pareja, quién es menor y quién es su padre o
              su madre. La tienen el sobre sellado, la copia y el correo. */
           ->execute([adr_ahora(), $version, $version === 4 ? null : $huella, $id]);
        $db->prepare("INSERT INTO sobres (cod, direccion, titulo, cifrado, creado, clase)
                      VALUES (?,1,?,?,?,'firma')")
           ->execute([$cod, 'Firma del documento ' . $id, $cifrado, adr_ahora()]);
        if ($copia) {
            $v = $db->prepare('SELECT publica_v FROM pacientes WHERE cod = ?');
            $v->execute([$cod]);
            $db->prepare("INSERT INTO sobres (cod, direccion, titulo, cifrado, para_v, creado, clase, copia_de)
                          VALUES (?,2,?,?,?,?,'copia',?)")
               ->execute([$cod, 'Copia firmada', $copia, (int)$v->fetch()['publica_v'], adr_ahora(), $id]);
        }
        $db->commit();
    } catch (Throwable $e) {
        $db->rollBack();
        adr_json(['error' => 'no se ha podido guardar'], 500);
    }
    /* El acuse por correo: un registro independiente y con fecha (queda
       en Gmail). Sin título ni nada clínico, como todos los del portal. */
    if ($es_ci || $version === 4) {
        require_once __DIR__ . '/lib/correo.php';
        $c = $db->prepare('SELECT correo FROM pacientes WHERE cod = ?');
        $c->execute([$cod]);
        if ($a = ($c->fetch()['correo'] ?? null)) {
            $cuando = (new DateTimeImmutable('now', new DateTimeZone('Europe/Madrid')))->format('d/m/Y \a \l\a\s H:i');
            $t = "Has firmado un documento en tu cuenta de adricamente el $cuando.\n\n"
               . ($huella ? "Huella del texto firmado (SHA-256): $huella\n\n" : '')
               . "Tienes la copia firmada en tu cuenta, en «Documentos»: " . $ADR['sitio'] . "\n\n"
               . "Si no has sido tú, contesta a este correo cuanto antes.\n";
            $hh = adr_correo_t('Documento firmado')
                . adr_correo_p('Has firmado un documento en tu cuenta de adricamente el <strong>' . $cuando . '</strong>.')
                . adr_correo_p('Tienes la copia firmada en tu cuenta, en «Documentos».')
                . adr_correo_boton($ADR['sitio'], 'Ver mi copia firmada')
                . ($huella ? adr_correo_p('Huella del texto firmado (SHA-256):<br><span style="word-break:break-all">' . $huella . '</span>', true) : '')
                . adr_correo_p('Si no has sido tú, contesta a este correo cuanto antes.');
            adr_manda($ADR, $a, 'Has firmado un documento en tu cuenta', $t,
                adr_correo_marco('Has firmado un documento', $hh, 'Firmado el ' . $cuando . '. Tienes la copia en tu cuenta.', true),
                'firma', $cod);
        }
    }
    adr_json(['ok' => true, 'firmado' => adr_ahora(), 'version' => $version]);
}

/* Retirar un permiso del v3 (29-12; RGPD, art. 7.3: tan fácil como darlo).
   Al Mac, sellado: cuál, de qué firma y cuándo. A su cuenta, sellado a SU
   clave, cómo quedan (uno y el último, clase «permisos»). El servidor sabe
   que ha cambiado algo, no qué. La firma no se toca, no se avisa a nadie más
   y vale también en pausa: retirar no espera. No pide la contraseña:
   marcar la casilla tampoco la pedía por separado. */
case 'retirar_permiso': {
    $cod = adr_sesion($ADR['secreto']);
    if (!$cod) adr_json(['error' => 'entra primero'], 401);
    $cifrado = adr_deb64($in['cifrado'] ?? null);
    $copia = adr_deb64($in['copia'] ?? null);
    if (!$cifrado || !$copia || strlen($cifrado) > 8192 || strlen($copia) > 8192) adr_json(['error' => 'no válido'], 400);
    if (!adr_freno($db, 'permiso:' . $cod, 20, 86400)) adr_json(['error' => 'despacio'], 429);
    $q = $db->prepare('SELECT 1 FROM sobres WHERE id = ? AND cod = ? AND direccion = 2 AND firmado IS NOT NULL AND firma_v = 4');
    $q->execute([(int)($in['firma'] ?? 0), $cod]);
    if (!$q->fetch()) adr_json(['error' => 'ese documento no está firmado'], 404);
    $db->beginTransaction();
    try {
        $db->prepare("INSERT INTO sobres (cod, direccion, cifrado, creado, clase) VALUES (?,1,?,?,'permiso')")
           ->execute([$cod, $cifrado, adr_ahora()]);
        $v = $db->prepare('SELECT publica_v FROM pacientes WHERE cod = ?');
        $v->execute([$cod]);
        $db->prepare("DELETE FROM sobres WHERE cod = ? AND direccion = 2 AND clase = 'permisos'")->execute([$cod]);
        $db->prepare("INSERT INTO sobres (cod, direccion, titulo, cifrado, para_v, creado, clase) VALUES (?,2,'Permisos',?,?,?,'permisos')")
           ->execute([$cod, $copia, (int)$v->fetch()['publica_v'], adr_ahora()]);
        $db->commit();
    } catch (Throwable $e) {
        $db->rollBack();
        adr_json(['error' => 'no se ha podido guardar'], 500);
    }
    adr_json(['ok' => true, 'hora' => adr_ahora()]);
}

/* Abrir una herramienta de la biblioteca (04-11). Si ya la tiene (se la
   mandó Adrián o ya la abrió), esa. Si no, se le crea su tarea en ese
   momento, sin aviso y ya «empezada» (`hecho` = ahora, como un documento
   vivo que se ha guardado): así no cuenta como pendiente en ningún sitio
   (globo, `pendientes`, víspera, recordatorios) y lo que apunte va por
   el camino de siempre, con su tarea. `origen: 'biblioteca'`. */
case 'biblioteca': {
    $cod = adr_sesion($ADR['secreto']);
    if (!$cod) adr_json(['error' => 'entra primero'], 401);
    if (!adr_freno($db, 'bib:' . $cod, 30, 3600)) adr_json(['error' => 'despacio'], 429);
    $id = (string)($in['id'] ?? '');
    $bib = adr_biblioteca($ADR);
    if (!isset($bib[$id])) adr_json(['error' => 'esa herramienta no está en la biblioteca'], 404);
    $q = $db->prepare("SELECT id, plantilla FROM tareas WHERE cod = ? AND tipo = 'herramienta'
                       AND (hecho IS NULL OR hecho <> 'retirada') ORDER BY id DESC");
    $q->execute([$cod]);
    foreach ($q->fetchAll() as $t) if (adr_herr_id($t) === $id) adr_json(['ok' => true, 'id' => (int)$t['id'], 'nueva' => false]);
    $def = $bib[$id];
    $ahora = adr_ahora();
    $db->prepare("INSERT INTO tareas (cod, titulo, plantilla, creado, tipo, modo, hecho, origen)
                  VALUES (?,?,?,?,'herramienta',?,?,'biblioteca')")
       ->execute([$cod, mb_substr((string)($def['titulo'] ?? $id), 0, 80, 'UTF-8'), json_encode($def, JSON_UNESCAPED_UNICODE),
                  $ahora, adr_modo_para($def), $ahora]);
    adr_json(['ok' => true, 'id' => (int)$db->lastInsertId(), 'nueva' => true]);
}

/* «Me interesaría trabajar…» (04-11): un tema, sellado al Mac, como un
   mensaje. Sin correo a nadie: el Mac avisa a Adrián y lo archiva para
   la próxima sesión (va por `recoger`, clase «interes»). Tres al día. */
case 'interes': {
    $cod = adr_sesion($ADR['secreto']);
    if (!$cod) adr_json(['error' => 'entra primero'], 401);
    $cif = adr_deb64($in['cifrado'] ?? null);
    if (!$cif || strlen($cif) > 16384) adr_json(['error' => 'no válido'], 400);
    if (!adr_freno($db, 'interes:' . $cod, 3, 86400)) adr_json(['error' => 'tres_al_dia'], 429);
    $db->prepare("INSERT INTO sobres (cod, direccion, titulo, cifrado, creado, clase) VALUES (?,1,'Me interesaría trabajar',?,?,'interes')")
       ->execute([$cod, $cif, adr_ahora()]);
    adr_json(['ok' => true]);
}

/* Tras la sesión y después del alta (30-12). Aquí solo queda que ya está
   contestada (o que no quiere): la respuesta va por `escribir`. */
case 'sesion_opinada': {
    $cod = adr_sesion($ADR['secreto']);
    if (!$cod) adr_json(['error' => 'entra primero'], 401);
    $i = (string)($in['inicio'] ?? '');
    if (!preg_match('/^\d{4}-\d{2}-\d{2}T[\d:+Z.\-]{5,20}$/', $i)) adr_json(['error' => 'fecha no válida'], 400);
    $db->prepare('UPDATE pacientes SET sesion_opinada = ? WHERE cod = ?')->execute([$i, $cod]);
    adr_json(['ok' => true]);
}
case 'seguimiento': {
    $cod = adr_sesion($ADR['secreto']);
    if (!$cod) adr_json(['error' => 'entra primero'], 401);
    $db->prepare('UPDATE pacientes SET seguimiento = ? WHERE cod = ? AND fin_terapia IS NOT NULL')
       ->execute([($in['quiere'] ?? null) === true ? 'si' : 'no', $cod]);
    adr_apunta($db, $cod, ($in['quiere'] ?? null) === true ? 'seguimiento: sí' : 'seguimiento: no');
    adr_json(['ok' => true]);
}
case 'seguimiento_hecho': {
    $cod = adr_sesion($ADR['secreto']);
    if (!$cod) adr_json(['error' => 'entra primero'], 401);
    $m = (int)($in['mes'] ?? 0);
    if (!in_array($m, ADR_SEGUIMIENTO, true)) adr_json(['error' => 'mes no válido'], 400);
    $db->prepare('UPDATE pacientes SET seguimiento_hecho = MAX(COALESCE(seguimiento_hecho, 0), ?) WHERE cod = ?')->execute([$m, $cod]);
    adr_json(['ok' => true]);
}
/* Lo marca Adrián desde la consola. No pide nada a la persona ni avisa: la
   próxima vez que entre, la cuenta le ofrece el seguimiento. `fecha` vacía lo
   deshace (lo parado no se vuelve a poner solo). */
case 'fin_terapia': {
    if (!adr_es_el_mac($ADR)) adr_json(['error' => 'no'], 403);
    $cod = (string)($in['cod'] ?? ''); $f = (string)($in['fecha'] ?? '');
    if ($f !== '' && (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $f, $x) || !checkdate((int)$x[2], (int)$x[3], (int)$x[1]) || $f > adr_hoy())) {
        adr_json(['error' => 'fecha no válida'], 400);
    }
    $q = $db->prepare('SELECT 1 FROM pacientes WHERE cod = ? AND activado IS NOT NULL');
    $q->execute([$cod]);
    if (!$q->fetch()) adr_json(['error' => 'ese paciente no tiene cuenta activa'], 404);
    $db->prepare('UPDATE pacientes SET fin_terapia = ?, seguimiento = NULL, seguimiento_hecho = NULL, seguimiento_avisado = NULL WHERE cod = ?')
       ->execute([$f === '' ? null : $f, $cod]);
    $paradas = [];
    if ($f !== '' && !empty($in['parar'])) {
        $q = $db->prepare('SELECT titulo FROM recurrencias WHERE cod = ? AND activa = 1');
        $q->execute([$cod]);
        $paradas = $q->fetchAll(PDO::FETCH_COLUMN);
        $db->prepare('UPDATE recurrencias SET activa = 0 WHERE cod = ?')->execute([$cod]);
        $db->prepare('DELETE FROM recordatorios WHERE cod = ?')->execute([$cod]);
    }
    adr_json(['ok' => true, 'paradas' => $paradas]);
}

/* Su libreta (30-12). Solo suya: no hay acción del Mac que la lea, no sale
   en `recoger` ni avisa a nadie. Lo que decide mandar va como un mensaje
   normal (`escribir`). `rev` evita que un móvil pise lo escrito en otro: si
   no es la última, 409 y el navegador vuelve a leer antes de guardar. */
case 'libreta': {
    $cod = adr_sesion($ADR['secreto']);
    if (!$cod) adr_json(['error' => 'entra primero'], 401);
    $q = $db->prepare('SELECT libreta, libreta_v, libreta_rev FROM pacientes WHERE cod = ?');
    $q->execute([$cod]);
    $l = $q->fetch();
    adr_json(['cifrado' => $l['libreta'] !== null ? adr_b64($l['libreta']) : null,
              'v' => (int)$l['libreta_v'], 'rev' => (int)$l['libreta_rev']]);
}
case 'guardar_libreta': {
    $cod = adr_sesion($ADR['secreto']);
    if (!$cod) adr_json(['error' => 'entra primero'], 401);
    if (!adr_freno($db, 'lib:' . $cod, 200, 3600)) adr_json(['error' => 'despacio'], 429);
    $rev = (int)($in['rev'] ?? 0);
    /* Vacía: se borra de verdad, no se guarda un bloque sin nada. */
    $borra = ($in['vacia'] ?? false) === true;
    $cif = $borra ? null : adr_deb64($in['cifrado'] ?? null);
    if (!$borra && (!$cif || strlen($cif) > 262144)) adr_json(['error' => 'no cabe'], 413);
    $q = $db->prepare('UPDATE pacientes SET libreta = ?, libreta_v = publica_v, libreta_rev = COALESCE(libreta_rev, 0) + 1
                       WHERE cod = ? AND COALESCE(libreta_rev, 0) = ?');
    $q->bindValue(1, $cif, $cif === null ? PDO::PARAM_NULL : PDO::PARAM_LOB);
    $q->bindValue(2, $cod); $q->bindValue(3, $rev, PDO::PARAM_INT);
    $q->execute();
    if ($q->rowCount() !== 1) adr_json(['error' => 'ha cambiado'], 409);
    adr_json(['ok' => true, 'rev' => $rev + 1]);
}

/* «Invitar a mi pareja» (28-12, nota de Offline): los datos de la otra
   persona, sellados al Mac. Aquí no se ve de quién son ni se dice nunca si
   ese correo ya tiene cuenta: eso lo mira el Mac, que avisa a Adrián, y sin
   su clic no se crea nada ni se escribe a nadie. Funciona sin consentimiento
   firmado. Una sola: el día y el sobre van juntos o nada. */
case 'invitar_pareja': {
    $cod = adr_sesion($ADR['secreto']);
    if (!$cod) adr_json(['error' => 'entra primero'], 401);
    $cif = adr_deb64($in['cifrado'] ?? null);
    if (!$cif || strlen($cif) > 8192) adr_json(['error' => 'no válido'], 400);
    require_once __DIR__ . '/lib/pagos.php';
    adr_pagos_tabla($db);
    $puede = adr_pareja_invita($db, $cod);
    if (!$puede) adr_json(['error' => 'no disponible'], 403);
    $db->beginTransaction();
    try {
        $q = $db->prepare('UPDATE pacientes SET pareja_invitada = ? WHERE cod = ? AND pareja_invitada IS NULL');
        $q->execute([adr_hoy(), $cod]);
        $toca = $q->rowCount() === 1;
        if ($toca) $db->prepare("INSERT INTO sobres (cod, direccion, cifrado, creado, clase) VALUES (?,1,?,?,'invitacion')")
                      ->execute([$cod, $cif, adr_ahora()]);
        $db->commit();
    } catch (Throwable $e) { $db->rollBack(); throw $e; }
    if (!$toca) adr_json(['error' => 'ya_enviada'], 409);
    adr_json(['ok' => true, 'dia' => adr_hoy()]);
}

/* «¿Quién viene a la sesión?» (29-12): quien reserva para otra persona dice
   quién es y quién más firma. Sellado al Mac y siempre del mismo tamaño: el
   servidor no sabe quién viene, su edad ni si firma uno o firman dos. No
   se crea nada ni se escribe a nadie sin Adrián. */
case 'datos_tercero': {
    $cod = adr_sesion($ADR['secreto']);
    if (!$cod) adr_json(['error' => 'entra primero'], 401);
    $cif = adr_deb64($in['cifrado'] ?? null);
    if (!$cif || strlen($cif) > 8192) adr_json(['error' => 'no válido'], 400);
    require_once __DIR__ . '/lib/pagos.php';
    adr_pagos_tabla($db);
    if (!adr_tercero_datos($db, $cod)) adr_json(['error' => 'no disponible'], 403);
    $db->beginTransaction();
    try {
        $q = $db->prepare('UPDATE pacientes SET tercero_datos = ? WHERE cod = ? AND tercero_datos IS NULL');
        $q->execute([adr_hoy(), $cod]);
        $toca = $q->rowCount() === 1;
        if ($toca) $db->prepare("INSERT INTO sobres (cod, direccion, cifrado, creado, clase) VALUES (?,1,?,?,'invitacion')")
                      ->execute([$cod, $cif, adr_ahora()]);
        $db->commit();
    } catch (Throwable $e) { $db->rollBack(); throw $e; }
    if (!$toca) adr_json(['error' => 'ya_enviada'], 409);
    adr_json(['ok' => true, 'dia' => adr_hoy()]);
}

/* El Mac: quien reservó por el enlace normal no es quien viene (`si`), o se
   quita la marca. `otra_vez`: que pueda volver a mandar los datos. No toca
   sus citas ni sus cobros y no le llega ningún correo. */
case 'reserva_tercero': {
    if (!adr_es_el_mac($ADR)) adr_json(['error' => 'no'], 403);
    $q = $db->prepare('UPDATE pacientes SET reserva_tercero = ?' . (!empty($in['otra_vez']) ? ', tercero_datos = NULL' : '') . ' WHERE cod = ?');
    $q->execute([!empty($in['si']) ? 1 : null, (string)($in['cod'] ?? '')]);
    if (!$q->rowCount()) adr_json(['error' => 'no existe esa cuenta'], 404);
    adr_json(['ok' => true, 'si' => !empty($in['si'])]);
}

/* El Mac: cerrar una cuenta que se creó y sigue VACÍA (29-12): alguien a
   quien se escribió por una cita de otra persona y se opone. Solo si nunca
   tuvo nada: ni publicado, ni mandado por ella, ni tareas, ni firmas, ni
   cobros. Con cualquier cosa, 409 y no se toca: eso se decide a mano. Pide
   el código dos veces, para que no se cierre otra por un descuido. */
case 'cerrar_cuenta_vacia': {
    if (!adr_es_el_mac($ADR)) adr_json(['error' => 'no'], 403);
    $cod = (string)($in['cod'] ?? '');
    if ($cod === '' || $cod === 'hoja' || $cod !== (string)($in['confirmo'] ?? '')) adr_json(['error' => 'falta confirmar qué cuenta'], 400);
    require_once __DIR__ . '/lib/pagos.php';
    adr_pagos_tabla($db);
    $q = $db->prepare('SELECT 1 FROM pacientes WHERE cod = ?');
    $q->execute([$cod]);
    if (!$q->fetch()) adr_json(['ok' => true, 'ya' => true]);
    $db->beginTransaction();
    try {
        foreach (['sobres', 'tareas', 'entradas', 'citas'] as $t) {
            $q = $db->prepare("SELECT 1 FROM $t WHERE cod = ? LIMIT 1");
            $q->execute([$cod]);
            if ($q->fetch()) { $db->rollBack(); adr_json(['error' => 'esa cuenta no está vacía: no se ha tocado', 'tiene' => $t], 409); }
        }
        $q = $db->prepare('SELECT 1 FROM pacientes WHERE cod = ? AND libreta IS NOT NULL');
        $q->execute([$cod]);
        if ($q->fetch()) { $db->rollBack(); adr_json(['error' => 'esa cuenta no está vacía: no se ha tocado', 'tiene' => 'libreta'], 409); }
        foreach (['fichas', 'recurrencias', 'recordatorios', 'correos_cola'] as $t) $db->prepare("DELETE FROM $t WHERE cod = ?")->execute([$cod]);
        $db->prepare("DELETE FROM intentos WHERE length(clave) > length(?) AND substr(clave, -length(?) - 1) = ':' || ?")->execute([$cod, $cod, $cod]);
        $db->prepare('DELETE FROM accesos WHERE quien = ?')->execute([$cod]);
        $db->prepare('DELETE FROM pacientes WHERE cod = ?')->execute([$cod]);
        $db->commit();
    } catch (Throwable $e) { if ($db->inTransaction()) $db->rollBack(); throw $e; }
    adr_json(['ok' => true]);
}

/* Marcar un deber como hecho. Sin nota: la nota, si la hay, se manda
   como mensaje, que ya va sellado. */
case 'hecho': {
    $cod = adr_sesion($ADR['secreto']);
    if (!$cod) adr_json(['error' => 'entra primero'], 401);
    $q = $db->prepare("SELECT tipo, hecho, plantilla FROM tareas WHERE id = ? AND cod = ?");
    $q->execute([(int)($in['id'] ?? 0), $cod]);
    $t = $q->fetch();
    /* Se marca a mano lo que no se entrega: un deber, o una herramienta
       que es solo para leer. Una herramienta para rellenar se cierra
       entregándola, no con un clic. */
    $es_lectura = $t && $t['tipo'] === 'herramienta'
        && ((json_decode((string)$t['plantilla'], true)['tipo'] ?? '') === 'lectura');
    if (!$t || ($t['tipo'] !== 'deber' && !$es_lectura)) adr_json(['error' => 'no existe'], 404);
    if ($t['hecho']) adr_json(['error' => 'ya estaba'], 409);
    $db->prepare('UPDATE tareas SET hecho = ? WHERE id = ? AND cod = ?')
       ->execute([adr_ahora(), (int)$in['id'], $cod]);
    adr_json(['ok' => true]);
}

/* «Tenla siempre a mano»: lo que pulsó. Ver adr_instalar_toca(), arriba. */
case 'instalar': {
    $cod = adr_sesion($ADR['secreto']);
    if (!$cod) adr_json(['error' => 'entra primero'], 401);
    $acc = (string)($in['accion'] ?? '');
    if (!in_array($acc, ['luego', 'no', 'instalada'], true)) adr_json(['error' => 'acción no válida'], 400);
    if (!adr_freno($db, 'instalar:' . $cod, 20, 3600)) adr_json(['error' => 'despacio'], 429);
    $q = $db->prepare('SELECT instalar_entradas, instalar_estado FROM pacientes WHERE cod = ? AND activado IS NOT NULL');
    $q->execute([$cod]);
    $f = $q->fetch();
    if (!$f) adr_json(['error' => 'no existe'], 404);
    $e = $f['instalar_estado'];
    if ($acc === 'instalada') $nuevo = 'instalada';
    elseif ($acc === 'no') $nuevo = ($e === 'instalada') ? 'instalada' : 'no';
    /* El primer «Ahora no» aplaza dos entradas; el segundo cierra. */
    elseif ($e === null) $nuevo = 'luego:' . ((int)$f['instalar_entradas'] + 2);
    else $nuevo = ($e === 'instalada') ? 'instalada' : 'no';
    $db->prepare('UPDATE pacientes SET instalar_estado = ? WHERE cod = ?')->execute([$nuevo, $cod]);
    adr_json(['ok' => true, 'otra_vez' => str_starts_with($nuevo, 'luego:')]);
}

/* La casilla de la consola «No sugerirle añadir la cuenta al móvil». Hay
   casos en los que un icono en el móvil no es buena idea (quién más mira
   ese teléfono), y eso lo sabe Adrián, no el navegador. */
case 'instalar_no': {
    if (!adr_es_el_mac($ADR)) adr_json(['error' => 'no'], 403);
    $cod = (string)($in['cod'] ?? '');
    $u = $db->prepare('UPDATE pacientes SET instalar_no = ? WHERE cod = ?');
    $u->execute([!empty($in['no']) ? 1 : 0, $cod]);
    if (!$u->rowCount()) adr_json(['error' => 'no existe'], 404);
    adr_json(['ok' => true, 'cod' => $cod, 'no' => !empty($in['no'])]);
}

/* --- «¿Cómo me conociste?» (03-11) -------------------------------------
   Una tarjeta del panel, no una tarea: sale a toda cuenta activa (también
   a las que se den de alta después) sin que nadie la asigne y sin
   correo. Se cierra contestando, con «Prefiero no decirlo» o con el
   segundo «Ahora no».

   «Ahora no» la aplaza 30 días UNA vez. Volver a preguntar cada semana a
   alguien que está en terapia por una estadística de captación sería
   exactamente lo que no tiene que ser esta cuenta.

   Lo marcado va sellado a la clave del Mac, como un mensaje.

   11-11: 21 opciones, mismo sobre (`pregunta: conocido-v2`). Sus claves,
   en el orden de la tarjeta: instagram, tiktok, conocido, google, ia,
   google_ia, youtube, facebook, linkedin, doctoralia, directorio, web,
   profesional, universidad, grupo, neurococos, newsletter, medios, evento,
   otro y no_dice. Las escribe index.php y las cuenta el Mac: tienen que
   ser las mismas en los dos sitios, y el apartado f) de privacidad.html
   las nombra solo de ejemplo. Este servidor no puede comprobarlas: van
   dentro del sobre sellado. Lo que anuncia es que la tarjeta las tiene
   (`conocido:21` en `version`). */
case 'conocido': {
    $cod = adr_sesion($ADR['secreto']);
    if (!$cod) adr_json(['error' => 'entra primero'], 401);
    $acc = (string)($in['accion'] ?? '');
    /* 04-11: sin «Ahora no» ni «Prefiero no decirlo» sin sobre:
       «Prefiero no decirlo» es una opción de la lista y llega como canal
       `no_dice` dentro del sobre, como cualquier respuesta. Opcional
       (revisión legal del 09-11): decir el canal no hace falta. */
    if ($acc !== 'enviar') adr_json(['error' => 'acción no válida: se contesta con «enviar» (también «Prefiero no decirlo»)'], 400);
    if (!adr_freno($db, 'conocido:' . $cod, 10, 3600)) adr_json(['error' => 'despacio'], 429);
    $q = $db->prepare('SELECT conocido_cerrado, conocido_luego FROM pacientes WHERE cod = ? AND activado IS NOT NULL');
    $q->execute([$cod]);
    $f = $q->fetch();
    if (!$f) adr_json(['error' => 'no existe'], 404);
    /* Dos pestañas, o un doble toque: la segunda vez no se guarda nada
       (ni un segundo sobre). */
    if ($f['conocido_cerrado'] !== null) adr_json(['ok' => true, 'ya' => true, 'otra_vez' => false]);
    $cierra = $db->prepare('UPDATE pacientes SET conocido_cerrado = ? WHERE cod = ?');
    if ($acc === 'enviar') {
        /* Veintiuna casillas con sus rótulos y un «otro» de 120 caracteres
           no llegan a 3 kB sellados; 8 kB es margen, no invitación. */
        $cifrado = adr_deb64($in['cifrado'] ?? null);
        if (!$cifrado || strlen($cifrado) > 8192) adr_json(['error' => 'respuesta no válida'], 400);
        $db->beginTransaction();
        try {
            $db->prepare("INSERT INTO sobres (cod, direccion, titulo, cifrado, creado, clase)
                          VALUES (?,1,'Cómo me conociste',?,?,'conocido')")
               ->execute([$cod, $cifrado, adr_ahora()]);
            $cierra->execute([adr_ahora(), $cod]);
            $db->commit();
        } catch (Throwable $e) {
            $db->rollBack();
            adr_json(['error' => 'no se ha podido guardar'], 500);
        }
        adr_json(['ok' => true, 'otra_vez' => false]);
    }
    adr_json(['error' => 'acción no válida'], 400);
}

/* Lo que el Mac recoge de «¿Cómo me conociste?». Sin `cod` en claro, a
   propósito: las respuestas de antes del 04-11 (tarde) son anónimas y así
   se quedan. Las de ahora llevan `cod_web` DENTRO del sobre sellado
   (`identificada: true`): de quién es lo sabe el Mac al abrirlo, no esta
   lista. Se confirma con `recogido`, como cualquier sobre, y se purga a
   los mismos 30 días. */
case 'conocidos': {
    if (!adr_es_el_mac($ADR)) adr_json(['error' => 'no'], 403);
    $q = $db->query("SELECT id, cifrado, creado FROM sobres
                     WHERE direccion = 1 AND clase = 'conocido' AND recogido IS NULL
                     ORDER BY id LIMIT 500");
    adr_json(['sobres' => array_map(fn($s) => ['id' => (int)$s['id'], 'dia' => substr((string)$s['creado'], 0, 10),
                                              'cifrado' => adr_b64($s['cifrado'])], $q->fetchAll()),
              /* Para el porcentaje de respuesta, sin nombres. */
              'cuentas_activas' => (int)$db->query("SELECT COUNT(*) FROM pacientes
                  WHERE activado IS NOT NULL AND cod <> 'hoja'")->fetchColumn(),
              'cerradas' => (int)$db->query("SELECT COUNT(*) FROM pacientes
                  WHERE conocido_cerrado IS NOT NULL AND cod <> 'hoja'")->fetchColumn()]);
}

/* --- «¿Qué casi te frenó…?» (09-11, revisión legal) -----------------
   La respuesta NO se une a la cuenta. Lo único que se guarda de la cuenta
   es el día en que la cerró (freno_cerrado), para no volver a preguntar.
   Lo marcado va sellado al Mac y entra en `frenos` sin cod, sin fecha y
   con un id aleatorio (ver la tabla en lib/db.php). Sin adr_freno(): su
   «freno:cod» con la hora en `intentos` sería justo el cruce que se
   quiere evitar, y no hace falta, porque solo se puede cerrar una vez.
   «Prefiero no decirlo» (no_decir) cierra sin guardar nada más. */
case 'freno': {
    $cod = adr_sesion($ADR['secreto']);
    if (!$cod) adr_json(['error' => 'entra primero'], 401);
    $acc = (string)($in['accion'] ?? '');
    if (!in_array($acc, ['enviar', 'no_decir'], true)) adr_json(['error' => 'acción no válida: «enviar» o «no_decir»'], 400);
    $q = $db->prepare('SELECT freno_cerrado FROM pacientes WHERE cod = ? AND activado IS NOT NULL');
    $q->execute([$cod]);
    $f = $q->fetch();
    if (!$f) adr_json(['error' => 'no existe'], 404);
    if ($f['freno_cerrado'] !== null) adr_json(['ok' => true, 'ya' => true]);
    $cifrado = null;
    if ($acc === 'enviar') {
        /* Nueve casillas sin texto: unos 250 bytes sellados. */
        $cifrado = adr_deb64($in['cifrado'] ?? null);
        if (!$cifrado || strlen($cifrado) > 2048) adr_json(['error' => 'respuesta no válida'], 400);
    }
    adr_frenos_caducados($db);
    $db->beginTransaction();
    try {
        if ($cifrado !== null) {
            $db->prepare('INSERT INTO frenos (id, cifrado) VALUES (?, ?)')->execute([bin2hex(random_bytes(16)), $cifrado]);
            $db->prepare("INSERT OR IGNORE INTO ajustes (clave, valor, puesto) VALUES ('frenos_desde', ?, ?)")
               ->execute([adr_hoy(), adr_hoy()]);
        }
        $db->prepare('UPDATE pacientes SET freno_cerrado = ? WHERE cod = ?')->execute([adr_hoy(), $cod]);
        $db->commit();
    } catch (Throwable $e) {
        $db->rollBack();
        adr_json(['error' => 'no se ha podido guardar'], 500);
    }
    adr_json(['ok' => true]);
}

/* Lo que el Mac recoge del freno: id (aleatorio) y sobre. Nada más: ni
   fecha, ni cuenta, ni cuántas cuentas lo han cerrado. */
case 'frenos': {
    if (!adr_es_el_mac($ADR)) adr_json(['error' => 'no'], 403);
    adr_frenos_caducados($db);
    $q = $db->query('SELECT id, cifrado FROM frenos ORDER BY id LIMIT 500');
    adr_json(['frenos' => array_map(fn($x) => ['id' => (string)$x['id'], 'cifrado' => adr_b64($x['cifrado'])], $q->fetchAll())]);
}

/* El Mac ya los ha sumado: se BORRAN en el acto. No hay margen de días
   como en `recogido`: lo sumado vive en el recuento, y el sobre no lo
   necesita nadie más. */
case 'frenos_recogidos': {
    if (!adr_es_el_mac($ADR)) adr_json(['error' => 'no'], 403);
    $ids = array_values(array_filter(array_map('strval', (array)($in['ids'] ?? [])), fn($x) => preg_match('/^[0-9a-f]{32}$/', $x)));
    $n = 0;
    if ($ids) {
        $marcas = implode(',', array_fill(0, count($ids), '?'));
        $b = $db->prepare("DELETE FROM frenos WHERE id IN ($marcas)");
        $b->execute($ids);
        $n = $b->rowCount();
    }
    adr_frenos_caducados($db);
    adr_json(['ok' => true, 'borrados' => $n]);
}

/* --- Lo que hace el Mac ---------------------------------------------- */

case 'recoger': {
    if (!adr_es_el_mac($ADR)) adr_json(['error' => 'no'], 403);
    /* Cada vez que el Mac pasa por aquí se materializan las medidas que
       ya tocaban. Es el sustituto honesto de un cron que este
       alojamiento no garantiza. */
    adr_vencen($db, $ADR);
    adr_recuerda($db, $ADR);
    adr_limpia_altas($db);
    adr_limpia_a_medias($db);
    /* 17-10: los recordatorios que se ponen los pacientes y el correo de
       la mañana a Adrián. Si fallan, la recogida sigue. */
    try { adr_recordatorios($db, $ADR); adr_resumen_dia($db, $ADR); } catch (Throwable $e) {}
    try { require_once __DIR__ . '/lib/pagos.php'; adr_visperas($db, $ADR); } catch (Throwable $e) {}
    try { adr_pagos_tabla($db); adr_avisos_pago($db, $ADR); } catch (Throwable $e) {}   /* 10-12 */
    /* Con los justificantes (fotos y PDF de varios megas) cincuenta
       sobres pueden ser cientos de megas en una sola respuesta. Se corta
       por tamaño: lo que no quepa sale en la pasada siguiente, cinco
       minutos después. Siempre sale al menos uno. */
    /* «conocido» no sale por aquí: todo lo de esta lista va a la ingesta
       clínica, y cómo te conoció alguien no es historia clínica (ni es
       del centro). Lo pide el Mac aparte, con `conocidos`. */
    $q = $db->query("SELECT id, cod, cifrado, creado, clase FROM sobres
                     WHERE direccion = 1 AND recogido IS NULL AND clase <> 'conocido' ORDER BY id LIMIT 50");
    $out = []; $bytes = 0;
    foreach ($q->fetchAll() as $s) {
        $bytes += strlen($s['cifrado']);
        if ($out && $bytes > 20 * 1024 * 1024) break;
        $out[] = ['id' => (int)$s['id'], 'cod' => $s['cod'], 'clase' => $s['clase'],
                  'creado' => $s['creado'], 'cifrado' => adr_b64($s['cifrado'])];
    }
    adr_json(['sobres' => $out]);
}

case 'recogido': {
    if (!adr_es_el_mac($ADR)) adr_json(['error' => 'no'], 403);
    $ids = array_values(array_filter(array_map('intval', (array)($in['ids'] ?? []))));
    if ($ids) {
        $marcas = implode(',', array_fill(0, count($ids), '?'));
        $db->prepare("UPDATE sobres SET recogido = ? WHERE id IN ($marcas) AND direccion = 1")
           ->execute([adr_ahora(), ...$ids]);
    }

    /* Y aquí se borra lo que el Mac ya se llevó hace tiempo.
       -------------------------------------------------------------------
       Ojo al orden: esto va DESPUÉS de la lista vacía, no antes. La
       primera versión salía por la puerta de atrás cuando no había nada
       que marcar —`if (!$ids) adr_json(...)`— y entonces un Mac que
       sincroniza a diario sin recoger nada nuevo no purgaba NUNCA. El
       plazo de conservación existía en el código y no ocurría en la
       base de datos. Lo encontró la prueba.

       Esto faltaba, y no es una optimización: es minimización de datos.
       Un cuestionario recogido ya vive en el Mac, que es su sitio. La
       copia cifrada del servidor deja de tener función el día que se
       recoge, y a partir de ahí solo es un montón que crece.

       «Está cifrado» no es una respuesta a «por qué lo sigues
       guardando». Lo es a «qué pasa si te lo roban», que es otra
       pregunta. Un tratamiento de datos de salud necesita un plazo
       escrito, y el plazo es éste.

       No se borra en el acto sino pasados unos días a propósito: un
       disco que se estropea el martes por la tarde no puede llevarse
       por delante lo que se recogió el martes por la mañana. El margen
       es la ventana para darse cuenta.

       Los documentos que van HACIA el paciente (direccion = 2) no se
       tocan: ésos son su copia y su derecho a tenerla. */
    $dias = max(1, (int)($ADR['dias_sobres'] ?? 30));
    $db->prepare("DELETE FROM sobres
                  WHERE direccion = 1 AND recogido IS NOT NULL
                    AND recogido < datetime('now', ?)")
       ->execute(['-' . $dias . ' days']);
    /* Y las copias de releer de los mensajes que se acaban de purgar:
       una copia sin su mensaje no la enseña nadie y solo ocupa. Las de
       los documentos firmados cuelgan de un sobre hacia el paciente,
       que no se purga, así que no les toca. */
    $db->exec("DELETE FROM sobres WHERE clase = 'copia' AND copia_de IS NOT NULL
               AND copia_de NOT IN (SELECT id FROM sobres)");

    adr_json(['ok' => true, 'marcados' => count($ids)]);
}

/* Las claves públicas vigentes, con su versión. El Mac mira esto para
   saber a qué clave sellar y a quién le ha cambiado desde la última
   vez — que es justo quien necesita que le reenvíen. */
case 'claves': {
    if (!adr_es_el_mac($ADR)) adr_json(['error' => 'no'], 403);
    $q = $db->query('SELECT cod, publica, publica_v, activado, ci_al_activar FROM pacientes
                     WHERE activado IS NOT NULL');
    $out = [];
    foreach ($q->fetchAll() as $p) {
        /* `ci_al_activar` (04-11): «<sha256> <fecha>» si el portal le dejó
           el consentimiento al activar. Con eso, el Mac no publica el suyo. */
        $out[] = ['cod' => $p['cod'], 'v' => (int)$p['publica_v'],
                  'publica' => adr_b64($p['publica']), 'ci_al_activar' => $p['ci_al_activar']];
    }
    adr_json(['claves' => $out]);
}

case 'publicar': {
    if (!adr_es_el_mac($ADR)) adr_json(['error' => 'no'], 403);
    $cod = (string)($in['cod'] ?? '');
    $cifrado = adr_deb64($in['cifrado'] ?? null);
    $para_v = (int)($in['para_v'] ?? 0);
    /* 8 MB: cabe un PDF de unos 6 (va en base64 dentro del sobre). Un
       documento de texto no pasa de unas decenas de kilobytes. */
    if (!$cifrado || strlen($cifrado) > 8 * 1024 * 1024) adr_json(['error' => 'sobre no válido o demasiado grande'], 400);

    /* El título se ve en la lista SIN abrir nada, así que es lo único
       que el servidor puede leer de un documento. Por eso lo escribe
       el Mac a mano y no sale del contenido: «Sesión 4» sí,
       «Reestructuración del episodio depresivo» no. Se recorta y se
       le quitan los saltos, que si no la lista se rompe. */
    $titulo = trim(preg_replace('/\s+/u', ' ', (string)($in['titulo'] ?? '')));
    $titulo = mb_substr($titulo, 0, 80, 'UTF-8');

    $q = $db->prepare('SELECT publica_v FROM pacientes WHERE cod = ? AND activado IS NOT NULL');
    $q->execute([$cod]);
    $p = $q->fetch();
    if (!$p) adr_json(['error' => 'ese paciente no tiene cuenta activa'], 404);

    /* Si el Mac sella contra una clave vieja, el paciente no podría
       abrirlo y no habría ningún error: vería un documento en gris.
       Así que se comprueba aquí, que es donde se sabe. */
    if ($para_v !== (int)$p['publica_v']) {
        adr_json(['error' => 'clave caducada', 'v_actual' => (int)$p['publica_v']], 409);
    }

    $clase = (string)($in['clase'] ?? 'documento');
    /* La copia firmada, vuelta a sellar por el Mac tras un cambio de
       contraseña (la original la selló el navegador del paciente con su
       clave vieja). Va colgada del documento firmado y no avisa. */
    if ($clase === 'copia') {
        $de = (int)($in['copia_de'] ?? 0);
        $q = $db->prepare('SELECT id FROM sobres WHERE id = ? AND cod = ? AND direccion = 2 AND firmado IS NOT NULL');
        $q->execute([$de, $cod]);
        if (!$q->fetch()) adr_json(['error' => 'copia_de no es un documento firmado de esa cuenta'], 404);
        $db->prepare("DELETE FROM sobres WHERE cod = ? AND direccion = 2 AND clase = 'copia' AND copia_de = ?")->execute([$cod, $de]);
        $db->prepare("INSERT INTO sobres (cod, direccion, titulo, cifrado, para_v, creado, clase, copia_de)
                      VALUES (?,2,'Copia firmada',?,?,?,'copia',?)")->execute([$cod, $cifrado, $para_v, adr_ahora(), $de]);
        adr_json(['ok' => true, 'copia_de' => $de]);
    }
    /* 11-11: «orden», cómo se ordena SU cuenta (qué tarea es para leer y de
       qué sesión es cada una). Lo sabe el Mac (`.tareas_para_leer.json`) y
       no el servidor: va sellado a su clave, y lo aplica su navegador al
       pintar. Uno y el último, como el progreso, y sin aviso. */
    /* 10-12: «cuestionario_personal», las frases de su cuestionario personal
       (nota de Offline del 24-11): uno y el último, sellado, sin aviso. */
    /* 29-12: «permisos», cómo quedan los del v3 cuando el cambio no lo hace en
       su cuenta (se lo dice a Adrián, o hay que volver a sellarlo tras
       cambiar la contraseña). Igual: uno y el último, sin aviso. */
    if (!in_array($clase, ['sesion', 'documento', 'progreso', 'agenda', 'historial', 'objetivos', 'pago', 'orden', 'cuestionario_personal', 'permisos'], true)) $clase = 'documento';

    /* Lo de antes del portal (pacientes que llevan meses): el Mac lo
       publica con `atrasado` y la fecha en que pasó de verdad. Así sale
       ordenado donde le toca y NO avisa: diecinueve correos de golpe a
       quien acaba de activar la cuenta serían diecinueve sustos.
       `firmado` (AAAA-MM-DD) es para el consentimiento firmado en papel:
       sale en «Documentos» como firmado, igual que si lo hubiera firmado
       aquí, y no se le pide firmarlo otra vez. */
    $atrasado = !empty($in['atrasado']);
    $fecha = (string)($in['fecha'] ?? '');
    $creado = ($atrasado && preg_match('/^\d{4}-\d{2}-\d{2}$/', $fecha)) ? $fecha . 'T12:00:00' : adr_ahora();
    $firmado = (string)($in['firmado'] ?? '');
    $firmado = preg_match('/^\d{4}-\d{2}-\d{2}$/', $firmado) ? $firmado . 'T12:00:00' : null;
    /* 28-12: en pausa no entra ningún consentimiento por firmar, venga de
       donde venga. Uno ya firmado en papel, sí: es un registro. */
    if (!empty($in['requiere_firma']) && !$firmado && preg_match('/consentimiento/iu', $titulo) && adr_ci_pausa($db)['activa']) {
        adr_json(['error' => 'consentimiento en pausa', 'pausa' => true], 409);
    }
    /* Y el resumen de una sesión, sin consentimiento firmado, se guarda
       pero ni se enseña ni se avisa. */
    $oculto = $clase === 'sesion' && adr_ci_sin_firma($db, $cod);

    /* Sustituir un resumen o documento ya publicado por su versión
       corregida: se borra el anterior (mismo título, misma clase, sin
       firma de por medio), el nuevo queda en su misma fecha y NO avisa,
       que no es nada nuevo. Si no hay ninguno que sustituir, error: no
       se publica un duplicado sin querer. */
    $sustituye = trim(preg_replace('/\s+/u', ' ', (string)($in['sustituye'] ?? '')));
    $sustituidos = 0;
    /* 10-12 (nota del 27-11): borrar lo viejo e insertar lo nuevo, juntos o
       nada. Antes, un fallo entre medias (la base ocupada) dejaba la cuenta
       sin el documento viejo y sin el nuevo. */
    $db->exec('BEGIN IMMEDIATE');
    if ($sustituye !== '') {
        if (!in_array($clase, ['sesion', 'documento'], true)) { $db->exec('ROLLBACK'); adr_json(['error' => 'solo se sustituyen sesiones o documentos'], 400); }
        /* También un documento para firmar que aún NO se ha firmado (15-10:
           tras un cambio de contraseña el Mac vuelve a sellar el
           consentimiento pendiente). Lo firmado no se sustituye nunca. */
        $v = $db->prepare("SELECT id, creado FROM sobres WHERE cod = ? AND direccion = 2 AND titulo = ?
                           AND clase IN ('sesion','documento') AND firmado IS NULL
                           ORDER BY creado ASC");
        $v->execute([$cod, mb_substr($sustituye, 0, 80, 'UTF-8')]);
        $viejos = $v->fetchAll();
        if (!$viejos) { $db->exec('ROLLBACK'); adr_json(['error' => 'no encuentro ningún documento publicado con ese título para sustituir'], 404); }
        /* 29-12: un consentimiento nuevo que retira el que quedó sin firmar SÍ
           es nuevo: con su fecha de hoy y, si se pide (`avisar`), con aviso. */
        if (empty($in['requiere_firma']) || ($in['avisar'] ?? null) !== true) {
            $creado = $viejos[0]['creado'];
            $atrasado = true;
        }
        foreach ($viejos as $x) {
            $db->prepare('DELETE FROM sobres WHERE copia_de = ? AND cod = ?')->execute([$x['id'], $cod]);
            $db->prepare('DELETE FROM sobres WHERE id = ?')->execute([$x['id']]);
            $sustituidos++;
        }
    }

    /* El progreso es UNO y el último. No es un documento que se
       colecciona: es una foto de cómo va, y tener cinco fotos viejas en
       la lista no ayuda a nadie. Se borra el anterior al publicar el
       nuevo — y se borra de verdad, porque el contenido que sustituye
       es el mismo dato desactualizado. */
    /* La agenda igual: la próxima sesión es una sola. */
    if (in_array($clase, ['progreso', 'agenda', 'historial', 'objetivos', 'pago', 'orden', 'cuestionario_personal', 'permisos'], true)) {
        $db->prepare("DELETE FROM sobres WHERE cod = ? AND direccion = 2 AND clase = ?")
           ->execute([$cod, $clase]);
    }

    /* Un documento para firmar con el mismo título que otro sin firmar
       sellado con una clave ANTERIOR: el viejo ya no lo puede abrir
       nadie y solo confunde («volviendo» al lado del nuevo). Fuera. */
    if (!empty($in['requiere_firma']) && $sustituye === '') {
        $db->prepare('DELETE FROM sobres WHERE cod = ? AND direccion = 2 AND titulo = ? AND requiere_firma = 1
                      AND firmado IS NULL AND para_v <> ?')->execute([$cod, $titulo, $para_v]);
    }
    $db->prepare('INSERT INTO sobres (cod, direccion, titulo, cifrado, para_v, creado, clase,
                                    requiere_firma, firmado)
                  VALUES (?,2,?,?,?,?,?,?,?)')
       ->execute([$cod, $titulo, $cifrado, $para_v, $creado, $clase,
                  (int)(!empty($in['requiere_firma']) && !$firmado), $firmado]);
    $nuevo_id = (int)$db->lastInsertId();
    $db->exec('COMMIT');
    /* La gráfica no se avisa: se republica cada vez que él recoge algo
       y avisaría cada dos por tres de algo que el paciente no ha
       pedido. Lo demás sí. */
    if (!in_array($clase, ['progreso', 'agenda', 'historial', 'objetivos', 'pago', 'orden', 'cuestionario_personal', 'permisos'], true) && !$atrasado
        && !$oculto && (($in['avisar'] ?? true) !== false)) adr_avisa($db, $ADR, $cod);
    adr_json(['ok' => true, 'sustituidos' => $sustituidos, 'id' => $nuevo_id] + ($oculto ? ['oculto' => 'sin_consentimiento'] : []));
}

/* Adrián le escribe al paciente. Sellado a la clave del paciente, con
   su versión: si ha cambiado la contraseña, el portal lo rechaza en vez
   de dejarle un mensaje que no puede abrir. */
case 'mensaje': {
    if (!adr_es_el_mac($ADR)) adr_json(['error' => 'no'], 403);
    $cod = (string)($in['cod'] ?? '');
    $cifrado = adr_deb64($in['cifrado'] ?? null);
    $para_v = (int)($in['para_v'] ?? 0);
    if (!$cifrado || strlen($cifrado) > 65536) adr_json(['error' => 'mensaje no válido'], 400);
    $q = $db->prepare('SELECT publica_v FROM pacientes WHERE cod = ? AND activado IS NOT NULL');
    $q->execute([$cod]);
    $p = $q->fetch();
    if (!$p) adr_json(['error' => 'ese paciente no tiene cuenta activa'], 404);
    if ($para_v !== (int)$p['publica_v']) {
        adr_json(['error' => 'clave caducada', 'v_actual' => (int)$p['publica_v']], 409);
    }
    $db->prepare("INSERT INTO sobres (cod, direccion, cifrado, para_v, creado, clase)
                  VALUES (?,2,?,?,?,'mensaje')")
       ->execute([$cod, $cifrado, $para_v, adr_ahora()]);
    /* 11-11: el id, para que la copia que guarda el Mac (la conversación de
       la ficha) sepa a qué sobre corresponde. No dice nada más. */
    $id = (int)$db->lastInsertId();
    adr_avisa($db, $ADR, $cod);
    adr_json(['ok' => true, 'id' => $id]);
}

/* Un deber: texto CIFRADO con lo que hay que hacer. «Registra tres
   domingos seguidos qué hiciste» dice algo de alguien, así que va
   sellado como todo lo demás. */
case 'deber': {
    if (!adr_es_el_mac($ADR)) adr_json(['error' => 'no'], 403);
    $cod = (string)($in['cod'] ?? '');
    $cifrado = adr_deb64($in['cifrado'] ?? null);
    $para_v = (int)($in['para_v'] ?? 0);
    $titulo = mb_substr(trim(preg_replace('/\s+/u', ' ', (string)($in['titulo'] ?? 'Tarea'))), 0, 80, 'UTF-8');
    if (!$cifrado) adr_json(['error' => 'falta el contenido'], 400);
    $q = $db->prepare('SELECT publica_v FROM pacientes WHERE cod = ? AND activado IS NOT NULL');
    $q->execute([$cod]);
    $p = $q->fetch();
    if (!$p) adr_json(['error' => 'ese paciente no tiene cuenta activa'], 404);
    if ($para_v !== (int)$p['publica_v']) {
        adr_json(['error' => 'clave caducada', 'v_actual' => (int)$p['publica_v']], 409);
    }
    $db->prepare("INSERT INTO tareas (cod, titulo, plantilla, creado, caduca, tipo, cifrado, para_v)
                  VALUES (?,?,'',?,?,'deber',?,?)")
       ->execute([$cod, $titulo ?: 'Tarea', adr_ahora(), $in['caduca'] ?? null, $cifrado, $para_v]);
    adr_avisa($db, $ADR, $cod);
    adr_json(['ok' => true, 'id' => (int)$db->lastInsertId()]);
}

/* Programar una medida para que se repita sola. */
case 'programar': {
    if (!adr_es_el_mac($ADR)) adr_json(['error' => 'no'], 403);
    $cod = (string)($in['cod'] ?? '');
    $cada = max(1, min(365, (int)($in['cada_dias'] ?? 14)));
    $plantilla = $in['plantilla'] ?? null;
    if (!is_array($plantilla) || empty($plantilla['items'])) {
        adr_json(['error' => 'la plantilla no tiene items'], 400);
    }
    if (adr_retirada(json_encode($plantilla, JSON_UNESCAPED_UNICODE))) {
        adr_json(['error' => 'esa plantilla está retirada: no es el instrumento que dice ser'], 409);
    }
    $titulo = mb_substr((string)($in['titulo'] ?? ($plantilla['instrumento'] ?? 'Cuestionario')), 0, 80, 'UTF-8');
    $q = $db->prepare('SELECT 1 FROM pacientes WHERE cod = ? AND activado IS NOT NULL');
    $q->execute([$cod]);
    if (!$q->fetch()) adr_json(['error' => 'ese paciente no tiene cuenta activa'], 404);

    /* Una recurrencia por instrumento y paciente. Dos iguales mandarían
       el mismo cuestionario dos veces cada quincena. */
    $db->prepare('DELETE FROM recurrencias WHERE cod = ? AND titulo = ?')->execute([$cod, $titulo]);
    $db->prepare("INSERT INTO recurrencias (cod, titulo, plantilla, cada_dias, proxima, creada)
                  VALUES (?,?,?,?,date('now'),?)")
       ->execute([$cod, $titulo, json_encode($plantilla, JSON_UNESCAPED_UNICODE), $cada, adr_ahora()]);
    adr_vencen($db, $ADR);
    adr_json(['ok' => true]);
}

case 'desprogramar': {
    if (!adr_es_el_mac($ADR)) adr_json(['error' => 'no'], 403);
    $db->prepare('UPDATE recurrencias SET activa = 0 WHERE cod = ? AND titulo = ?')
       ->execute([(string)($in['cod'] ?? ''), (string)($in['titulo'] ?? '')]);
    adr_json(['ok' => true]);
}

/* Dar de alta a alguien: crea la fila y devuelve el enlace de
   activación. Lo manda el Mac, no una página: aquí no hay registro
   abierto y no lo va a haber. Quien entra, entra porque Adrián lo ha
   dado de alta. */
case 'alta': {
    if (!adr_es_el_mac($ADR)) adr_json(['error' => 'no'], 403);
    $cod = (string)($in['cod'] ?? '');
    $correo = adr_correo_normal((string)($in['correo'] ?? ''));
    /* base64url: letras, cifras, guion y guion BAJO.
       -------------------------------------------------------------------
       El patrón de antes era `[a-z0-9-]{3,24}` y habría rechazado en
       silencio la mitad de los códigos que genera el sistema clínico,
       porque su invitación opaca es base64url y ahí el `_` es una
       letra más. No habría fallado con «carácter no válido»: habría
       fallado con «cod no válido» en un alta suelta, cada varias
       altas, sin patrón aparente. */
    if (!preg_match('/^[A-Za-z0-9_-]{3,64}$/', $cod) || $cod === 'hoja'
        || !filter_var($correo, FILTER_VALIDATE_EMAIL)) {
        adr_json(['error' => 'cod o correo no válidos'], 400);
    }

    /* Aquí NO sale ningún correo, y es a propósito: el enlace lo da
       Adrián en persona. Lo que sí se comprueba antes de crear nada:

       · Ese código ya tiene cuenta ACTIVADA. Un enlace de alta nuevo
         serviría para ponerle otra contraseña y otra clave encima, y
         todo lo que el Mac le hubiera mandado dejaría de abrirse. No.
       · Ese correo ya es de OTRA cuenta (el correo es único). Antes
         esto acababa en un error 500 por la clave foránea de la ficha.
         Ahora se dice, con el código que ya tiene, para que el Mac
         vincule esa en vez de crear otra. */
    $q = $db->prepare('SELECT cod, correo, activado FROM pacientes WHERE cod = ? OR correo = ?');
    $q->execute([$cod, $correo]);
    $propia = null;
    foreach ($q->fetchAll() as $f) {
        if ($f['cod'] === $cod) { $propia = $f; continue; }
        adr_json(['error' => 'ese correo ya tiene cuenta', 'cod' => $f['cod'],
                  'activada' => $f['activado'] !== null], 409);
    }
    if ($propia && $propia['activado'] !== null) {
        adr_json(['error' => 'esa cuenta ya está activada', 'activada' => true], 409);
    }
    if (!$propia) {
        $db->prepare('INSERT INTO pacientes (cod, correo, alta) VALUES (?,?,?)')
           ->execute([$cod, $correo, adr_ahora()]);
    } elseif ($propia['correo'] !== $correo) {
        /* Sin activar todavía: se corrige el correo, que es lo único que hay. */
        $db->prepare('UPDATE pacientes SET correo = ? WHERE cod = ? AND activado IS NULL')
           ->execute([$correo, $cod]);
    }
    /* Ficha nueva siempre, también si la anterior había caducado: el
       enlace que devuelve es válido 7 días desde ahora. */
    $papel = adr_ficha($db, $cod, 'alta', 24 * 7);
    $enlace = $ADR['sitio'] . '/activar.php?p=' . $papel;
    /* El portal NO manda la bienvenida (09-10): la manda el Mac por el
       Gmail de hola@ con este enlace. Si alguien pide `enviar`, se le
       contesta que no ha salido, para que nadie lo dé por enviado. */
    adr_json(['ok' => true, 'enlace' => $enlace,
              'enviado' => !empty($in['enviar']) ? false : null,
              'error' => !empty($in['enviar']) ? 'el_portal_no_envia' : null,
              'caduca' => date('c', time() + 24 * 7 * 3600)]);
}

/* Un enlace para poner contraseña nueva, para que Adrián se lo dé en
   mano (WhatsApp) a quien ya activó su cuenta y no puede entrar. Es el
   mismo papel que «He olvidado mi contraseña», pero no depende de que
   el correo llegue. Vale 72 horas y una sola vez. */
case 'enlace_clave': {
    if (!adr_es_el_mac($ADR)) adr_json(['error' => 'no'], 403);
    $cod = (string)($in['cod'] ?? '');
    $q = $db->prepare('SELECT cod FROM pacientes WHERE cod = ? AND activado IS NOT NULL');
    $q->execute([$cod]);
    if (!$q->fetch()) adr_json(['error' => 'esa cuenta no está activada: usa su enlace de activación'], 404);
    $horas = 72;
    $papel = adr_ficha($db, $cod, 'reset', $horas);
    adr_apunta($db, 'mac', 'enlace_clave');
    adr_json(['ok' => true, 'enlace' => $ADR['sitio'] . '/clave.php?p=' . $papel,
              'caduca' => date('c', time() + $horas * 3600)]);
}

/* Cerrar en la cuenta lo que se ha hecho en sesión.
   -------------------------------------------------------------------
   Adrián le lee el PHQ-9 en la sesión y apunta sus respuestas en la
   consola: la medida va directa al Mac, sin pasar por aquí. Lo único
   que hace falta aquí es que el PHQ-9 que tenía pendiente en su cuenta
   deje de estarlo — si no, lo rellenaría otra vez esa noche. Queda como
   hecho, con la fecha de hoy, en «Hechas». */
case 'cerrar_tarea': {
    if (!adr_es_el_mac($ADR)) adr_json(['error' => 'no'], 403);
    $cod = (string)($in['cod'] ?? '');
    $titulo = trim((string)($in['titulo'] ?? ''));
    if ($cod === '' || $titulo === '') adr_json(['error' => 'faltan cod o titulo'], 400);
    $q = $db->prepare("UPDATE tareas SET hecho = ? WHERE cod = ? AND titulo = ? AND hecho IS NULL
                       AND tipo = 'cuestionario'");
    $q->execute([adr_ahora(), $cod, $titulo]);
    adr_json(['ok' => true, 'cerradas' => $q->rowCount()]);
}


/* Los títulos de lo que ya tiene publicado (sesiones y documentos), para
   elegir cuál sustituye una versión mejorada. Títulos y fechas: lo que
   el servidor ya ve en claro, nada más. */
case 'publicados': {
    if (!adr_es_el_mac($ADR)) adr_json(['error' => 'no'], 403);
    $q = $db->prepare("SELECT titulo, clase, creado FROM sobres WHERE cod = ? AND direccion = 2
                       AND clase IN ('sesion','documento') AND requiere_firma = 0 AND firmado IS NULL
                       ORDER BY creado DESC LIMIT 200");
    $q->execute([(string)($in['cod'] ?? '')]);
    adr_json(['publicados' => $q->fetchAll()]);
}

/* Los consentimientos firmados y con qué formulario (firma_v: 4 = v3).
   29-12: ya no hay «completar los datos» de los que firmaron solo con el
   nombre: firman el v3. `faltan_datos` y `avisar` se quedan en la
   respuesta, siempre a cero, para no romper la consola instalada. */
case 'consentimientos': {
    if (!adr_es_el_mac($ADR)) adr_json(['error' => 'no'], 403);
    require_once __DIR__ . '/lib/correo.php';
    $q = $db->query("SELECT s.cod, s.titulo, s.creado, s.firmado, COALESCE(s.firma_v, CASE WHEN s.firmado IS NULL THEN NULL ELSE 1 END) AS firma_v,
                            p.correo
                     FROM sobres s JOIN pacientes p ON p.cod = s.cod
                     WHERE s.direccion = 2 AND s.requiere_firma = 1 AND s.titulo LIKE '%onsentimiento%'
                       AND p.activado IS NOT NULL
                     ORDER BY s.cod, s.creado DESC");
    $filas = []; $avisados = 0;
    foreach ($q->fetchAll() as $f) {
        $falta = false;
        $f['motivo'] = $falta ? 'datos' : null;
        if ($falta && !empty($in['avisar']) && !adr_ci_pausa($db)['activa'] && adr_freno($db, 'aviso_ci:' . $f['cod'], 1, 86400)) {
            $r = adr_correo_aviso($ADR, (string)$f['correo'], (string)$f['cod']);
            if ($r['enviado'] || ($r['error'] ?? '') === 'en_cola') $avisados++;
        }
        unset($f['correo']);
        $f['faltan_datos'] = $falta;
        $filas[] = $f;
    }
    adr_json(['consentimientos' => $filas, 'faltan_datos' => count(array_filter($filas, fn($x) => $x['faltan_datos'])),
              'avisados' => $avisados]);
}

/* Anular una prueba pendiente (Adrián decide que ya no hace falta).
   Desaparece de sus «Tareas». Solo lo que aún no ha hecho. */
/* Quitar de su cuenta algo pendiente que se mandó por error (17-10).
   Cualquier tipo, solo si sigue sin hacer, y no se borra: queda como
   «retirada» (no sale ni en pendientes ni en «Hechas»). */
case 'quitar_tarea': {
    if (!adr_es_el_mac($ADR)) adr_json(['error' => 'no'], 403);
    /* 11-11: y nunca si tiene apuntes, aunque alguno se haya quedado sin
       marcar como empezado: lo que ha escrito no se quita, se archiva. */
    $q = $db->prepare("UPDATE tareas SET hecho = 'retirada' WHERE id = ? AND cod = ? AND hecho IS NULL
                       AND NOT EXISTS (SELECT 1 FROM entradas e WHERE e.tarea = tareas.id AND e.borrada = 0)");
    $q->execute([(int)($in['id'] ?? 0), (string)($in['cod'] ?? '')]);
    $n = $q->rowCount();
    $motivo = null;
    if (!$n) {
        $v = $db->prepare("SELECT hecho FROM tareas WHERE id = ? AND cod = ?");
        $v->execute([(int)($in['id'] ?? 0), (string)($in['cod'] ?? '')]);
        $f = $v->fetch();
        $motivo = !$f ? 'no_existe' : ($f['hecho'] === 'retirada' ? 'ya_quitada' : 'tiene_apuntes');
    }
    adr_json(['ok' => true, 'quitadas' => $n, 'motivo' => $motivo]);
}

/* «Ya no la usa» (11-11). Sale de su cuenta como si se hubiera quitado,
   pero sirve también para lo que ya tiene apuntes o algo escrito, que
   `quitar_tarea` no toca: no se borra nada (ver `archivada` en lib/db.php).
   El caso: una tarjeta diaria vieja, con apuntes, que ha sustituido otra
   más corta. {cod, id}, y {deshacer: true} para devolverla tal como
   estaba. No avisa a nadie. */
case 'archivar': {
    if (!adr_es_el_mac($ADR)) adr_json(['error' => 'no'], 403);
    $id = (int)($in['id'] ?? 0);
    $cod = (string)($in['cod'] ?? '');
    if (!empty($in['deshacer'])) {
        $q = $db->prepare("UPDATE tareas SET hecho = archivada_hecho, archivada = NULL, archivada_hecho = NULL
                           WHERE id = ? AND cod = ? AND hecho = 'retirada' AND archivada IS NOT NULL");
        $q->execute([$id, $cod]);
        adr_json(['ok' => true, 'devueltas' => $q->rowCount()]);
    }
    $q = $db->prepare("UPDATE tareas SET archivada_hecho = hecho, archivada = ?, hecho = 'retirada'
                       WHERE id = ? AND cod = ? AND (hecho IS NULL OR hecho <> 'retirada')");
    $q->execute([adr_ahora(), $id, $cod]);
    adr_json(['ok' => true, 'archivadas' => $q->rowCount()]);
}

/* Cambiar el objetivo, el rol o el «hasta» de algo ya asignado (01-12).
   {cod, id, objetivo?, rol?, hasta?}: solo cambia lo que venga (null lo
   quita). Lo escrito, los apuntes, la nota sellada y su recordatorio no
   se tocan: son las mismas filas. Pasar a «consulta» quita el «hasta»;
   pasar a «practica» sin fecha le da 7 días. No avisa a nadie. */
case 'reasignar': {
    if (!adr_es_el_mac($ADR)) adr_json(['error' => 'no'], 403);
    $cod = (string)($in['cod'] ?? '');
    $id = (int)($in['id'] ?? $in['id_tarea'] ?? 0);
    $nuevo = adr_lee_objetivo($in);
    if (isset($nuevo['error'])) adr_json(['error' => $nuevo['error']], 400);
    if (!$nuevo) adr_json(['error' => 'no viene nada que cambiar (objetivo, rol o hasta)'], 400);
    $q = $db->prepare("SELECT * FROM tareas WHERE id = ? AND cod = ?");
    $q->execute([$id, $cod]);
    $t = $q->fetch();
    if (!$t) adr_json(['error' => 'no existe'], 404);
    if ($t['tipo'] !== 'herramienta') adr_json(['error' => 'objetivo y rol solo van en herramientas'], 409);
    if ($t['hecho'] === 'retirada') adr_json(['error' => 'está quitada o archivada: devuélvela antes'], 409);
    $f = adr_objetivo_final($t, $nuevo);
    if (isset($f['error'])) adr_json(['error' => $f['error']], 400);
    if ($f['rol'] === 'practica' && $f['hasta'] === null)
        $f['hasta'] = adr_madrid()->modify('+' . ADR_DIAS_PRACTICA . ' days')->format('Y-m-d');
    $db->prepare('UPDATE tareas SET objetivo = ?, rol = ?, hasta = ? WHERE id = ?')
       ->execute([$f['objetivo'], $f['rol'], $f['hasta'], $id]);
    adr_json(['ok' => true, 'id' => $id] + adr_objetivo_de($f + ['creado' => $t['creado']]));
}

/* Unir dos copias de la misma herramienta (11-11): la consola lo ofrece
   cuando una cuenta tiene dos veces la misma. {cod, de, en}: los apuntes
   de `de` pasan a `en`, y lo escrito y el recordatorio también si `en` no
   tiene los suyos (no se mezclan dos documentos: el servidor no puede
   abrirlos, y elegir por ella no le toca). Después `de` queda archivada,
   así que nada se borra. Todo va sellado igual que estaba: aquí solo se
   cambia de qué tarea cuelga cada cosa. */
case 'unir': {
    if (!adr_es_el_mac($ADR)) adr_json(['error' => 'no'], 403);
    $cod = (string)($in['cod'] ?? '');
    $q = $db->prepare("SELECT * FROM tareas WHERE id = ? AND cod = ? AND tipo = 'herramienta'
                       AND (hecho IS NULL OR hecho <> 'retirada')");
    $q->execute([(int)($in['de'] ?? 0), $cod]); $de = $q->fetch();
    $q->execute([(int)($in['en'] ?? 0), $cod]); $en = $q->fetch();
    if (!$de || !$en || (int)$de['id'] === (int)$en['id']) adr_json(['error' => 'hacen falta dos herramientas distintas de esa cuenta'], 404);
    if (adr_herr_id($de) !== adr_herr_id($en)) adr_json(['error' => 'no son la misma herramienta'], 409);
    /* 01-12: lo de practicar esta semana y lo de consultar son dos cosas,
       aunque sea la misma herramienta: unidas, al pasar la semana la de
       consultar se iría con ella a «De semanas anteriores». */
    if ((($de['rol'] ?? null) === 'practica') !== (($en['rol'] ?? null) === 'practica')) {
        adr_json(['error' => 'una es para practicar esta semana y la otra no: no se unen'], 409);
    }
    if ((int)$de['para_v'] !== (int)$en['para_v'] && $de['borrador'] !== null && $en['borrador'] === null) {
        adr_json(['error' => 'lo escrito está cerrado con otra clave: reséllalo antes de unir'], 409);
    }
    $ahora = adr_ahora();
    $db->beginTransaction();
    $m = $db->prepare('UPDATE entradas SET tarea = ? WHERE tarea = ? AND cod = ?
                       AND uid NOT IN (SELECT uid FROM entradas WHERE tarea = ?)');
    $m->execute([(int)$en['id'], (int)$de['id'], $cod, (int)$en['id']]);
    $movidas = $m->rowCount();
    $escrito = false;
    if ($en['borrador'] === null && $de['borrador'] !== null) {
        $db->prepare('UPDATE tareas SET borrador = ?, borrador_v = ?, actualizado = COALESCE(?, actualizado) WHERE id = ?')
           ->execute([$de['borrador'], $de['borrador_v'], $de['actualizado'], (int)$en['id']]);
        $escrito = true;
    }
    $db->prepare('INSERT OR IGNORE INTO recordatorios (cod, tarea, hora, ultimo)
                  SELECT cod, ?, hora, ultimo FROM recordatorios WHERE cod = ? AND tarea = ?')
       ->execute([(int)$en['id'], $cod, (int)$de['id']]);
    $db->prepare('DELETE FROM recordatorios WHERE cod = ? AND tarea = ?')->execute([$cod, (int)$de['id']]);
    /* Si la que se queda no estaba empezada y la otra sí, ahora lo está:
       si no, una herramienta con apuntes saldría «por empezar». */
    if ($en['hecho'] === null && ($movidas || $escrito)) {
        $db->prepare('UPDATE tareas SET hecho = ?, actualizado = COALESCE(actualizado, ?) WHERE id = ?')
           ->execute([$de['hecho'] ?? $ahora, $de['actualizado'] ?? $ahora, (int)$en['id']]);
    }
    /* 01-12: la que se queda hereda el objetivo y el uso si no los trae
       (p. ej. el Mac manda la versión nueva sin objetivo y Adrián lo había
       puesto en la vieja desde la consola). Lo que trae, se respeta. */
    $hereda = [];
    if (($en['objetivo'] ?? null) === null && ($de['objetivo'] ?? null) !== null) $hereda['objetivo'] = $de['objetivo'];
    if (($en['rol'] ?? null) === null && ($de['rol'] ?? null) !== null) {
        $hereda['rol'] = $de['rol'];
        if ($de['rol'] === 'practica') $hereda['hasta'] = $de['hasta'];
    }
    if ($hereda) {
        $db->prepare('UPDATE tareas SET ' . implode(', ', array_map(fn($k) => "$k = ?", array_keys($hereda))) . ' WHERE id = ?')
           ->execute(array_merge(array_values($hereda), [(int)$en['id']]));
    }
    $db->prepare("UPDATE tareas SET archivada_hecho = hecho, archivada = ?, hecho = 'retirada' WHERE id = ?")
       ->execute([$ahora, (int)$de['id']]);
    $db->commit();
    adr_json(['ok' => true, 'apuntes_movidos' => $movidas, 'escrito_movido' => $escrito, 'archivada' => (int)$de['id'],
              'heredado' => array_keys($hereda)]);
}

/* Todo lo que tiene una cuenta, para la consola (11-11): lo pendiente, lo
   empezado y lo archivado, con lo justo para pintarlo en los mismos tres
   apartados que ve la persona. Lo que el servidor ya sabe y nada más:
   títulos, id de herramienta, fechas y cuántos apuntes; nada de lo que
   pone ninguno. `pendientes` sigue igual para quien ya lo usa. */
case 'cuenta_de': {
    if (!adr_es_el_mac($ADR)) adr_json(['error' => 'no'], 403);
    $cod = (string)($in['cod'] ?? '');
    $q = $db->prepare("SELECT t.id, t.titulo, t.tipo, t.plantilla, t.modo, t.creado, t.caduca, t.hecho, t.actualizado, t.cambiada,
                              t.origen, t.archivada, t.objetivo, t.rol, t.hasta, t.borrador IS NOT NULL AS con_escrito,
                              (SELECT COUNT(*) FROM entradas e WHERE e.tarea = t.id AND e.borrada = 0) AS apuntes,
                              (SELECT MAX(fecha) FROM entradas e WHERE e.tarea = t.id AND e.borrada = 0) AS ultimo_apunte
                       FROM tareas t WHERE t.cod = ? AND (t.hecho IS NULL OR t.hecho <> 'retirada' OR t.archivada IS NOT NULL)
                       ORDER BY t.id");
    $q->execute([$cod]);
    $out = [];
    foreach ($q->fetchAll() as $t) {
        $modo = adr_modo_fila($t);
        /* Lo de una vez ya entregado no está «en su cuenta»: está en lo recibido. */
        if ($t['archivada'] === null && $modo === 'una' && $t['hecho'] !== null) continue;
        $out[] = ['id' => (int)$t['id'], 'titulo' => $t['titulo'], 'tipo' => $t['tipo'] ?: 'cuestionario',
                  'herramienta' => $t['tipo'] === 'herramienta' ? adr_herr_id($t) : null,
                  'lectura' => adr_es_lectura($t), 'modo' => $modo, 'creado' => $t['creado'], 'caduca' => $t['caduca'],
                  'empezada' => $t['hecho'] !== null && $t['hecho'] !== 'retirada', 'actualizado' => $t['actualizado'],
                  'cambiada' => $t['cambiada'],
                  'origen' => $t['origen'], 'archivada' => $t['archivada'], 'con_escrito' => (bool)$t['con_escrito'],
                  'apuntes' => (int)$t['apuntes'], 'ultimo_apunte' => $t['ultimo_apunte'],
                  /* 01-12: para qué objetivo, cómo se usa y hasta cuándo, y si
                     ya ha pasado su semana. Y si cuenta como «para hacer»
                     (lo de consultar y lo de semanas pasadas, no). */
                  'consulta' => adr_es_consulta($t)] + adr_objetivo_de($t);
    }
    adr_json(['tareas' => $out]);
}

case 'anular_tarea': {
    if (!adr_es_el_mac($ADR)) adr_json(['error' => 'no'], 403);
    $cod = (string)($in['cod'] ?? '');
    $titulo = trim((string)($in['titulo'] ?? ''));
    if ($cod === '' || $titulo === '') adr_json(['error' => 'faltan cod o titulo'], 400);
    $q = $db->prepare("DELETE FROM tareas WHERE cod = ? AND titulo = ? AND hecho IS NULL
                       AND tipo = 'cuestionario'");
    $q->execute([$cod, $titulo]);
    adr_json(['ok' => true, 'anuladas' => $q->rowCount()]);
}

/* Todo lo que la consola del Mac necesita para pintar su pantalla, en
   una sola llamada.
   -------------------------------------------------------------------
   Una consola que pide cinco cosas para dibujarse se dibuja a trozos y
   parece rota en una conexión mala. Y aquí no sale ni un dato clínico:
   quién tiene cuenta, si la ha activado, con qué versión de clave, y
   CUÁNTOS sobres y tareas hay pendientes. Cuántos, no qué. */
case 'panel_mac': {
    if (!adr_es_el_mac($ADR)) adr_json(['error' => 'no'], 403);

    /* 'hoja' es el buzón de las hojas sueltas, no un paciente. */
    $ps = $db->query("SELECT cod, correo, alta, activado, publica_v, ultimo, aviso_privacidad, ultimo_aviso,
                             instalar_estado, instalar_no, fin_terapia, seguimiento, seguimiento_hecho
                      FROM pacientes WHERE cod <> 'hoja' ORDER BY alta")->fetchAll();
    $pend = [];
    /* Sin «conocido»: `recoger` no los devuelve, y un «1 por recoger»
       que no baja nunca parece un sobre atascado. Van en su cuenta aparte. */
    foreach ($db->query("SELECT cod, COUNT(*) n FROM sobres
                         WHERE direccion = 1 AND recogido IS NULL AND clase <> 'conocido'
                         GROUP BY cod")->fetchAll() as $r) $pend[$r['cod']] = (int)$r['n'];
    $tar = []; $desde = [];
    /* 12-11: lo de «Mis herramientas» no está «sin hacer» (adr_es_consulta). */
    foreach ($db->query('SELECT cod, tipo, plantilla, creado, rol, hasta FROM tareas WHERE hecho IS NULL')->fetchAll() as $r) {
        if (adr_es_consulta($r)) continue;
        $tar[$r['cod']] = ($tar[$r['cod']] ?? 0) + 1;
        if (!isset($desde[$r['cod']]) || $r['creado'] < $desde[$r['cod']]) $desde[$r['cod']] = $r['creado'];
    }
    $viejos = [];
    foreach ($db->query('SELECT s.cod, COUNT(*) n FROM sobres s
                         JOIN pacientes p ON p.cod = s.cod
                         WHERE s.direccion = 2 AND s.para_v <> p.publica_v
                           AND s.clase NOT IN (\'herramienta\', \'copia\')
                         GROUP BY s.cod')->fetchAll() as $r) $viejos[$r['cod']] = (int)$r['n'];

    /* Lo que tiene publicado cada cuenta en las dos cajas que no son
       lista (gráfica y próxima sesión), con su versión de clave: si no
       coincide con la de la cuenta, el paciente no puede abrirlo. */
    $caja = [];
    foreach ($db->query("SELECT cod, clase, MAX(id) id FROM sobres
                         WHERE direccion = 2 AND clase IN ('progreso','agenda')
                         GROUP BY cod, clase")->fetchAll() as $r) {
        $x = $db->prepare('SELECT id, para_v, creado FROM sobres WHERE id = ?');
        $x->execute([$r['id']]);
        $caja[$r['cod']][$r['clase']] = $x->fetch();
    }
    $out = [];
    foreach ($ps as $p) {
        $out[] = [
            'cod' => $p['cod'], 'correo' => $p['correo'],
            'alta' => $p['alta'], 'activado' => $p['activado'],
            'v' => (int)$p['publica_v'], 'ultimo' => $p['ultimo'],
            'por_recoger' => $pend[$p['cod']] ?? 0,
            'tareas' => $tar[$p['cod']] ?? 0,
            /* Desde cuándo tiene algo sin hacer: lo más antiguo. */
            'tareas_desde' => $desde[$p['cod']] ?? null,
            'aviso_privacidad' => $p['aviso_privacidad'],
            'ultimo_aviso' => $p['ultimo_aviso'],
            'progreso' => $caja[$p['cod']]['progreso'] ?? null,
            'agenda' => $caja[$p['cod']]['agenda'] ?? null,
            /* Cuántos documentos suyos quedaron sellados a una clave
               anterior. Es lo que hay que reenviar después de que
               alguien restablezca la contraseña, y si no se enseña en
               algún sitio no se entera nadie. */
            'por_reenviar' => $viejos[$p['cod']] ?? 0,
            /* El aviso de la pantalla de inicio: qué pulsó (null, luego:N,
               no, instalada) y si está apagado desde la consola. */
            'instalar_estado' => $p['instalar_estado'],
            'instalar_no' => (bool)(int)$p['instalar_no'],
            /* 30-12: después del alta. */
            'fin' => $p['fin_terapia'], 'seguimiento' => $p['seguimiento'],
            'seguimiento_hecho' => (int)$p['seguimiento_hecho'],
        ];
    }
    $m = $db->query("SELECT valor FROM ajustes WHERE clave = 'mac_publica'")->fetch();
    adr_json(['pacientes' => $out, 'mac_publica' => $m ? $m['valor'] : null,
              'conocidos_por_recoger' => (int)$db->query("SELECT COUNT(*) FROM sobres
                  WHERE direccion = 1 AND clase = 'conocido' AND recogido IS NULL")->fetchColumn()]);
}

/* Los documentos de un paciente que hay que volver a sellar, con su
   texto NO: solo el id y el título. El texto está cifrado a una clave
   que ya nadie tiene — por eso hay que reenviarlo desde el original
   del Mac. */
case 'por_reenviar': {
    if (!adr_es_el_mac($ADR)) adr_json(['error' => 'no'], 403);
    $q = $db->prepare("SELECT s.id, s.titulo, s.clase, s.creado, s.para_v
                       FROM sobres s JOIN pacientes p ON p.cod = s.cod
                       WHERE s.cod = ? AND s.direccion = 2 AND s.para_v <> p.publica_v
                         AND s.clase NOT IN ('herramienta', 'copia', 'permisos') AND s.firmado IS NULL
                       ORDER BY s.id");
    $cod_r = (string)($_GET['cod'] ?? '');
    /* Un documento para firmar sin firmar, con clave vieja, que ya tiene
       su gemelo con la clave nueva: sobra (se reenvió) y se quita. */
    $db->prepare("DELETE FROM sobres WHERE id IN (
                    SELECT s.id FROM sobres s JOIN pacientes p ON p.cod = s.cod
                    WHERE s.cod = ? AND s.direccion = 2 AND s.requiere_firma = 1 AND s.firmado IS NULL
                      AND s.para_v <> p.publica_v
                      AND EXISTS (SELECT 1 FROM sobres n WHERE n.cod = s.cod AND n.direccion = 2 AND n.titulo = s.titulo
                                  AND n.requiere_firma = 1 AND n.para_v = p.publica_v))")->execute([$cod_r]);
    $q->execute([$cod_r]);
    $sobres = $q->fetchAll();
    /* 28-12: en pausa, el consentimiento por firmar no se vuelve a sellar
       (`publicar` lo rechazaría en cada pasada). Al acabar, vuelve aquí. */
    if (adr_ci_pausa($db)['activa']) {
        $sobres = array_values(array_filter($sobres, fn($s) => $s['clase'] === 'sesion' || !preg_match('/consentimiento/iu', (string)$s['titulo'])));
    }
    /* Lo firmado no se vuelve a mandar para firmar: lo que hay que volver
       a sellar es su COPIA firmada (clase 'copia', copia_de = id). */
    $copias = $db->prepare("SELECT s.id, s.titulo, s.firmado, s.firma_huella, s.firma_v FROM sobres s JOIN pacientes p ON p.cod = s.cod
                            WHERE s.cod = ? AND s.direccion = 2 AND s.firmado IS NOT NULL AND s.requiere_firma = 1
                              AND NOT EXISTS (SELECT 1 FROM sobres c WHERE c.copia_de = s.id AND c.cod = s.cod
                                              AND c.clase = 'copia' AND c.para_v = p.publica_v)
                              AND s.para_v <> p.publica_v");
    $copias->execute([$cod_r]);
    /* Las herramientas selladas (17-10) que siguen pendientes con la
       clave anterior: hay que volver a sellarlas (resellar_tarea). */
    $ts = $db->prepare("SELECT t.id, t.titulo, t.plantilla, t.tipo, t.modo, t.hecho, t.cifrado IS NOT NULL AS sellada,
                               t.borrador IS NOT NULL AS con_contenido
                        FROM tareas t JOIN pacientes p ON p.cod = t.cod
                        WHERE t.cod = ? AND t.tipo = 'herramienta' AND (t.hecho IS NULL OR t.hecho <> 'retirada')
                          AND ((t.cifrado IS NOT NULL AND t.para_v <> p.publica_v)
                               OR (t.borrador IS NOT NULL AND t.borrador_v <> p.publica_v)
                               OR EXISTS (SELECT 1 FROM entradas e WHERE e.tarea = t.id AND e.borrada = 0
                                          AND e.para_v <> p.publica_v))");
    $ts->execute([$cod_r]);
    /* 17-10: también los documentos vivos y los registros. `modo` dice
       qué hay que rehacer: la definición (si iba sellada), lo que tenía
       escrito (`con_contenido`: resellar_tarea con `borrador`) y sus
       entradas (`resellar_entradas`). */
    $tareas_r = [];
    foreach ($ts->fetchAll() as $t) {
        $modo = adr_modo_fila($t);
        if ($modo === 'una' && $t['hecho'] !== null) continue;
        $e = $db->prepare('SELECT e.uid, e.fecha FROM entradas e JOIN pacientes p ON p.cod = e.cod
                           WHERE e.tarea = ? AND e.borrada = 0 AND e.para_v <> p.publica_v');
        $e->execute([$t['id']]);
        $tareas_r[] = ['id' => (int)$t['id'], 'titulo' => $t['titulo'], 'herramienta' => adr_herr_id($t),
                       'modo' => $modo, 'sellada' => (bool)$t['sellada'], 'con_contenido' => (bool)$t['con_contenido'],
                       'entradas' => $e->fetchAll()];
    }
    /* 29-12: `permisos`: retiró alguno y lo tiene con la clave anterior. Hay
       que volver a publicar la clase «permisos». Aparte, para que un Mac que
       aún no la conozca no la trate como un documento. */
    $pm = $db->prepare("SELECT COUNT(*) FROM sobres s JOIN pacientes p ON p.cod = s.cod
                        WHERE s.cod = ? AND s.direccion = 2 AND s.clase = 'permisos' AND s.para_v <> p.publica_v");
    $pm->execute([$cod_r]);
    adr_json(['sobres' => $sobres, 'copias' => $copias->fetchAll(), 'tareas' => $tareas_r, 'permisos' => (int)$pm->fetchColumn() > 0]);
}

/* El Mac deja aquí su clave PÚBLICA. La sube él, no se copia a mano a
   un fichero de configuración: así la clave que usa el portal sale
   forzosamente del mismo sitio donde está la privada. Pegar a mano la
   pública de otro par no da ningún error — simplemente los
   cuestionarios dejan de poder abrirse, y se descubre tarde. */
case 'mac_publica': {
    if (!adr_es_el_mac($ADR)) adr_json(['error' => 'no'], 403);
    $pub = adr_deb64($in['publica'] ?? null, 32);
    if (!$pub) adr_json(['error' => 'eso no es una X25519 de 32 bytes'], 400);
    $db->prepare('INSERT INTO ajustes (clave, valor, puesto) VALUES (?,?,?)
                  ON CONFLICT(clave) DO UPDATE SET valor = excluded.valor,
                                                   puesto = excluded.puesto')
       ->execute(['mac_publica', adr_b64($pub), adr_ahora()]);
    adr_json(['ok' => true]);
}

/* La pausa del consentimiento (28-12; ver adr_ci_pausa en lib/db.php).
   Sin nada, dice cómo está. {activa: true|false} la pone o la quita;
   {herramientas: true|false} abre o cierra, con la pausa puesta, las
   herramientas para rellenar y la valoración de objetivos. Los recuentos
   son números, sin códigos: cuántas cuentas activas no tienen ninguno
   firmado y cuántos por firmar hay escondidos. Al quitarla no se manda
   nada solo: el Mac publica el nuevo (con `sustituye` si había uno viejo). */
case 'consentimiento_pausa': {
    if (!adr_es_el_mac($ADR)) adr_json(['error' => 'no'], 403);
    $p = adr_ci_pausa($db);
    $toca = array_intersect_key($in, ['activa' => 1, 'herramientas' => 1]);
    foreach ($toca as $k => $v) {
        if (!is_bool($v)) adr_json(['error' => $k . ': true o false'], 400);
        /* Ver ADR_CI_HUELLAS: hasta el texto definitivo, no se quita. */
        if ($k === 'activa' && !$v && !ADR_CI_HUELLAS)
            adr_json(['error' => 'no se puede quitar la pausa: faltan las huellas del texto definitivo del v3',
                      'pausa' => true, 'formulario' => ADR_CI_FORMULARIO_V, 'huellas' => 0], 409);
        $p[$k] = $v;
    }
    if ($toca) {
        if (!$p['activa']) $p['texto'] = ADR_CI_FORMULARIO_V;   /* ver adr_ci_pausa */
        $db->prepare('INSERT INTO ajustes (clave, valor, puesto) VALUES (?,?,?)
                      ON CONFLICT(clave) DO UPDATE SET valor = excluded.valor, puesto = excluded.puesto')
           ->execute(['consentimiento_pausa', json_encode($p), adr_ahora()]);
        adr_apunta($db, 'mac', 'consentimiento: pausa ' . ($p['activa'] ? 'puesta' : 'quitada') . ($p['herramientas'] ? ', herramientas abiertas' : ''));
    }
    $sin = 0;
    foreach ($db->query('SELECT cod FROM pacientes WHERE activado IS NOT NULL AND ci_exigido = 1')->fetchAll() as $r)
        if (adr_ci_sin_firma($db, $r['cod'])) $sin++;
    $por = (int)$db->query("SELECT COUNT(*) n FROM sobres WHERE direccion = 2 AND requiere_firma = 1 AND firmado IS NULL
                            AND titulo LIKE '%onsentimiento%'")->fetch()['n'];
    adr_json(['ok' => true] + $p + ['formulario' => ADR_CI_FORMULARIO_V, 'huellas' => count(ADR_CI_HUELLAS), 'cuentas_sin_firma' => $sin, 'por_firmar_ocultos' => $p['activa'] ? $por : 0, 'por_firmar' => $por]);
}

/* El texto vigente del consentimiento (04-11), para dejarlo al activar.
   Lo sube el Mac desde el mismo fichero del que lo lee «Cargar el
   consentimiento v2», con su huella: si la huella no es la del texto
   que llega, no se guarda (una coma distinta y el sistema clínico no
   reconocería la firma). Idempotente: subir el mismo no cambia nada, así
   que el Mac puede mandarlo en cada pasada y un cambio de versión llega
   en la siguiente. {quitar: true} lo borra y se vuelve a lo de antes.
   Sin `texto`, dice cuál tiene (para comprobar). */
case 'consentimiento_vigente': {
    if (!adr_es_el_mac($ADR)) adr_json(['error' => 'no'], 403);
    if (!empty($in['quitar'])) {
        $db->exec("DELETE FROM ajustes WHERE clave = 'consentimiento_vigente'");
        adr_json(['ok' => true, 'vigente' => null]);
    }
    if (!array_key_exists('texto', $in)) {
        $ci = adr_ci_vigente($db);
        adr_json(['vigente' => $ci ? ['titulo' => $ci['titulo'], 'sha256' => $ci['sha256'], 'puesto' => $ci['puesto'] ?? null] : null]);
    }
    if (ADR_CI_FORMULARIO_V !== 'v2') adr_json(['error' => 'con el v3 no hay un texto para todos: publica a cada persona el suyo'], 409);
    $texto = (string)$in['texto'];
    $titulo = trim(preg_replace('/\s+/u', ' ', (string)($in['titulo'] ?? '')));
    $sha = strtolower((string)($in['sha256'] ?? ''));
    if ($texto === '' || strlen($texto) > 200 * 1024 || !mb_check_encoding($texto, 'UTF-8')) adr_json(['error' => 'texto no válido'], 400);
    /* El título tiene que decir «consentimiento»: es lo que hace que la
       cuenta pida los datos y la contraseña al firmar, y que `firmar` lo
       trate como tal. */
    if (!preg_match('/consentimiento/iu', $titulo) || mb_strlen($titulo) > 80) adr_json(['error' => 'el título tiene que decir «consentimiento» (80 caracteres como mucho)'], 400);
    if (!preg_match('/^[0-9a-f]{64}$/', $sha) || !hash_equals($sha, hash('sha256', $texto))) {
        adr_json(['error' => 'la huella no es la de este texto', 'calculada' => hash('sha256', $texto)], 400);
    }
    $antes = adr_ci_vigente($db);
    if ($antes && $antes['sha256'] === $sha && $antes['titulo'] === $titulo) adr_json(['ok' => true, 'cambiado' => false, 'sha256' => $sha]);
    $db->prepare('INSERT INTO ajustes (clave, valor, puesto) VALUES (?,?,?)
                  ON CONFLICT(clave) DO UPDATE SET valor = excluded.valor, puesto = excluded.puesto')
       ->execute(['consentimiento_vigente',
                  json_encode(['titulo' => $titulo, 'texto' => $texto, 'sha256' => $sha, 'puesto' => adr_ahora()], JSON_UNESCAPED_UNICODE),
                  adr_ahora()]);
    adr_apunta($db, 'mac', 'consentimiento vigente: ' . substr($sha, 0, 12));
    adr_json(['ok' => true, 'cambiado' => true, 'sha256' => $sha]);
}

/* --- Las tareas ------------------------------------------------------ */

/* El Mac asigna un cuestionario. La plantilla viaja y se guarda EN
   CLARO: el PHQ-9 es público y el mismo para todo el mundo. Lo que se
   sella son las respuestas. */
case 'asignar': {
    /* `avisar: false`: el Mac ya le manda su propio recordatorio de la
       víspera (desde hola@, con la hora y «tienes algo en tu cuenta»).
       Sin esto, el CORE-10 previo a la sesión llegaba con dos correos
       el mismo día. Por defecto se sigue avisando. */
    if (!adr_es_el_mac($ADR)) adr_json(['error' => 'no'], 403);
    $cod = (string)($in['cod'] ?? '');
    $titulo = trim(preg_replace('/\s+/u', ' ', (string)($in['titulo'] ?? '')));
    $plantilla = $in['plantilla'] ?? null;

    /* 04-11: un CUESTIONARIO se puede dejar antes de que active la
       cuenta. Su plantilla es pública y va en claro; lo que se sella es
       la respuesta, a la clave del Mac, así que no hace falta la suya. Lo
       que va sellado a SU clave (una herramienta) o dice algo de ella
       (los objetivos) sigue esperando a la activación. El aviso por
       correo no sale (adr_avisa solo avisa a cuentas activas): la
       invitación ya la manda el Mac. Si la invitación caduca sin
       activar, adr_limpia_altas se lleva también estas tareas. */
    $q = $db->prepare('SELECT activado FROM pacientes WHERE cod = ?');
    $q->execute([$cod]);
    $pac = $q->fetch();
    $es_cuestionario = !in_array($in['tipo'] ?? '', ['herramienta', 'objetivos', 'cuestionario_personal'], true);
    if (!$pac || ($pac['activado'] === null && ($cod === 'hoja' || !$es_cuestionario))) {
        adr_json(['error' => 'ese paciente no tiene cuenta activa',
                  'sin_activar' => $pac && $pac['activado'] === null], 404);
    }

    if (array_key_exists('sustituye', $in) && ($in['tipo'] ?? '') !== 'herramienta') {
        adr_json(['error' => 'sustituye solo vale para herramientas'], 400);
    }

    /* 01-12: objetivo, rol y hasta, OPCIONALES y solo en herramientas (ver
       `objetivo` en lib/db.php). En otro tipo se aceptan y no se guardan:
       la respuesta dice cuáles en `ignorados`. Mal formados, 400 con el
       porqué: un id o una fecha rotos no se arreglan solos. */
    $obj_in = adr_lee_objetivo($in);
    if (isset($obj_in['error'])) adr_json(['error' => $obj_in['error']], 400);
    $obj_ign = ($in['tipo'] ?? '') === 'herramienta' ? [] : array_keys($obj_in);
    if ($obj_ign) $obj_in = [];
    $obj_sql = function (array $antes) use ($obj_in): array {
        $f = adr_objetivo_final($antes, $obj_in);
        if (isset($f['error'])) adr_json(['error' => $f['error']], 400);
        /* Lo de practicar sin fecha: 7 días (ver adr_practica_hasta). */
        if ($f['rol'] === 'practica' && $f['hasta'] === null)
            $f['hasta'] = adr_madrid()->modify('+' . ADR_DIAS_PRACTICA . ' days')->format('Y-m-d');
        return $f;
    };
    /* ¿Se avisa por correo? Lo de consultar, no (12-11); lo de practicar,
       sí, aunque el catálogo lo tenga por herramienta de consulta. */
    $avisa_herr = function (array $def, array $f) use ($in): bool {
        if (($in['avisar'] ?? true) === false) return false;
        return !adr_es_consulta(['tipo' => 'herramienta', 'plantilla' => json_encode($def)] + $f);
    };

    /* Una HERRAMIENTA (plan de seguridad, autorregistro, guía) no es un
       cuestionario: no tiene ítems ni opciones, tiene bloques y campos.
       La valida a fondo la consola; aquí lo justo para no guardar algo
       que el navegador no pueda pintar. */
    if (($in['tipo'] ?? '') === 'herramienta' && !empty($in['cifrado'])) {
        /* 17-10: la herramienta SELLADA a la clave del paciente. Las tareas
           para casa llevan «Lo que acordamos en sesión», y eso dice algo de
           alguien: no puede guardarse en claro. En claro solo queda un
           resguardo sin contenido (id, título y tipo) para la lista. */
        $cif = adr_deb64($in['cifrado']);
        if (!$cif || strlen($cif) > 1024 * 1024) adr_json(['error' => 'herramienta sellada no válida'], 400);
        $pv = $db->prepare('SELECT publica_v FROM pacientes WHERE cod = ?');
        $pv->execute([$cod]);
        if ((int)($in['para_v'] ?? -1) !== (int)$pv->fetch()['publica_v']) adr_json(['error' => 'clave caducada'], 409);
        $res = is_array($plantilla) ? $plantilla : [];
        if (!preg_match('/^[a-z0-9-]{2,60}$/', (string)($res['id'] ?? ''))
            || !in_array($res['tipo'] ?? '', ['rellenable', 'lectura'], true)) {
            adr_json(['error' => 'falta el resguardo de la herramienta (id y tipo)'], 400);
        }
        $modo = adr_modo_para($res, $in['modo'] ?? null);
        $sec = in_array($res['seccion'] ?? null, ADR_SECCIONES, true) ? $res['seccion'] : null;
        $fre = in_array($res['frecuencia'] ?? null, ADR_FRECUENCIAS, true) ? $res['frecuencia'] : null;
        $res = ['id' => $res['id'], 'tipo' => $res['tipo'], 'titulo' => mb_substr((string)($res['titulo'] ?? ''), 0, 80),
                'riesgo' => !empty($res['riesgo']), 'sellada' => true, 'modo' => $modo]
             /* 19-12: dónde va y cada cuánto (ver adr_seccion_plantilla). */
             + array_filter(['seccion' => $sec, 'frecuencia' => $fre]);
        if ($sus = adr_sustituida($db, $cod, $in, $res['id'])) {
            /* Lo que ya tenía (apuntes, lo escrito, su modo, cuándo se
               mandó) se queda; cambia solo la definición sellada, que es
               donde va «Lo que acordamos». Sin correo: no es nada nuevo. */
            $res['modo'] = adr_modo_fila($sus);
            /* 11-11, noche: y cuándo se cambió (`cambiada`): una herramienta
               que él cambia vuelve a ser «de ahora» aunque llevara meses
               sin usarse. */
            $f = $obj_in ? $obj_sql($sus) : $sus;
            $db->prepare('UPDATE tareas SET titulo = ?, plantilla = ?, cifrado = ?, para_v = ?, cambiada = ?,
                                            objetivo = ?, rol = ?, hasta = ? WHERE id = ?')
               ->execute([mb_substr($titulo ?: (string)$sus['titulo'], 0, 80, 'UTF-8'), json_encode($res, JSON_UNESCAPED_UNICODE),
                          $cif, (int)$in['para_v'], adr_ahora(), $f['objetivo'] ?? null, $f['rol'] ?? null, $f['hasta'] ?? null,
                          (int)$sus['id']]);
            adr_json(['ok' => true, 'id' => (int)$sus['id'], 'sellada' => true, 'sustituida' => (int)$sus['id'],
                      'ignorados' => $obj_ign] + adr_objetivo_de($f + ['creado' => $sus['creado'] ?? null]));
        }
        $f = $obj_sql([]);
        $db->prepare("INSERT INTO tareas (cod, titulo, plantilla, creado, caduca, tipo, cifrado, para_v, modo, objetivo, rol, hasta)
                      VALUES (?,?,?,?,?,'herramienta',?,?,?,?,?,?)")
           ->execute([$cod, mb_substr($titulo ?: 'Herramienta', 0, 80, 'UTF-8'), json_encode($res, JSON_UNESCAPED_UNICODE),
                      adr_ahora(), $in['caduca'] ?? null, $cif, (int)$in['para_v'], $modo, $f['objetivo'], $f['rol'], $f['hasta']]);
        $id = (int)$db->lastInsertId();
        /* 12-11: una herramienta para consultar no es «algo en tu cuenta» que
           haya que hacer: no manda el correo. */
        if ($avisa_herr($res, $f)) adr_avisa($db, $ADR, $cod);
        adr_json(['ok' => true, 'id' => $id, 'sellada' => true] + adr_objetivo_de($f));
    }
    if (($in['tipo'] ?? '') === 'herramienta') {
        if (!is_array($plantilla) || empty($plantilla['bloques']) || !is_array($plantilla['bloques'])
            || !preg_match('/^[a-z0-9-]{2,60}$/', (string)($plantilla['id'] ?? ''))
            || !in_array($plantilla['tipo'] ?? '', ['rellenable', 'lectura'], true)) {
            adr_json(['error' => 'la herramienta no tiene una forma válida'], 400);
        }
        if ($sus = adr_sustituida($db, $cod, $in, (string)$plantilla['id'])) {
            $f = $obj_in ? $obj_sql($sus) : $sus;
            $db->prepare('UPDATE tareas SET titulo = ?, plantilla = ?, cambiada = ?, objetivo = ?, rol = ?, hasta = ? WHERE id = ?')
               ->execute([mb_substr($titulo ?: (string)$sus['titulo'], 0, 80, 'UTF-8'),
                          json_encode($plantilla, JSON_UNESCAPED_UNICODE), adr_ahora(),
                          $f['objetivo'] ?? null, $f['rol'] ?? null, $f['hasta'] ?? null, (int)$sus['id']]);
            adr_json(['ok' => true, 'id' => (int)$sus['id'], 'sustituida' => (int)$sus['id'],
                      'ignorados' => $obj_ign] + adr_objetivo_de($f + ['creado' => $sus['creado'] ?? null]));
        }
        $f = $obj_sql([]);
        $db->prepare("INSERT INTO tareas (cod, titulo, plantilla, creado, caduca, tipo, modo, objetivo, rol, hasta)
                      VALUES (?,?,?,?,?,'herramienta',?,?,?,?)")
           ->execute([$cod, mb_substr($titulo ?: 'Herramienta', 0, 80, 'UTF-8'),
                      json_encode($plantilla, JSON_UNESCAPED_UNICODE),
                      adr_ahora(), $in['caduca'] ?? null, adr_modo_para($plantilla, $in['modo'] ?? null),
                      $f['objetivo'], $f['rol'], $f['hasta']]);
        $id = (int)$db->lastInsertId();
        if ($avisa_herr($plantilla, $f)) adr_avisa($db, $ADR, $cod);
        adr_json(['ok' => true, 'id' => $id] + adr_objetivo_de($f));
    }

    /* La valoración de objetivos («¿cuánto has avanzado hacia cada uno?»,
       de 0 a 10). En claro solo van los identificadores (o1, o2…): los
       títulos de los objetivos dicen algo de alguien y viajan sellados
       en el documento «objetivos», que la cuenta abre con su llave. */
    if (($in['tipo'] ?? '') === 'objetivos') {
        $ids = is_array($plantilla) ? ($plantilla['ids'] ?? null) : null;
        if (!is_array($ids) || !$ids || count($ids) > 12
            || array_filter($ids, fn($x) => !is_string($x) || !preg_match('/^[A-Za-z0-9_-]{1,24}$/', $x))) {
            adr_json(['error' => 'la valoración necesita «ids» de los objetivos'], 400);
        }
        $db->prepare("INSERT INTO tareas (cod, titulo, plantilla, creado, caduca, tipo)
                      VALUES (?,?,?,?,?,'objetivos')")
           ->execute([$cod, mb_substr($titulo ?: '¿Cuánto has avanzado?', 0, 80, 'UTF-8'),
                      json_encode(['ids' => array_values($ids)]), adr_ahora(), $in['caduca'] ?? null]);
        $id = (int)$db->lastInsertId();
        if (($in['avisar'] ?? true) !== false) adr_avisa($db, $ADR, $cod);
        adr_json(['ok' => true, 'id' => $id, 'ignorados' => $obj_ign]);
    }

    /* 10-12 (nota del 24-11): el cuestionario personal (formato Personal
       Questionnaire). Como la valoración de objetivos: en claro solo los
       ids (p1…p10); las frases, con sus palabras, van selladas en el
       documento «cuestionario_personal». */
    if (($in['tipo'] ?? '') === 'cuestionario_personal') {
        $ids = is_array($plantilla) ? ($plantilla['ids'] ?? null) : null;
        if (!is_array($ids) || !$ids || count($ids) > 10 || count(array_unique($ids)) !== count($ids)
            || array_filter($ids, fn($x) => !is_string($x) || !preg_match('/^p(10|[1-9])$/', $x))) {
            adr_json(['error' => 'el cuestionario personal necesita «ids» de p1 a p10 (de 1 a 10, sin repetir)'], 400);
        }
        $db->prepare("INSERT INTO tareas (cod, titulo, plantilla, creado, caduca, tipo)
                      VALUES (?,?,?,?,?,'cuestionario_personal')")
           ->execute([$cod, mb_substr($titulo ?: 'Tu cuestionario personal', 0, 80, 'UTF-8'),
                      json_encode(['ids' => array_values($ids)]), adr_ahora(), $in['caduca'] ?? null]);
        $id = (int)$db->lastInsertId();
        if (($in['avisar'] ?? true) !== false) adr_avisa($db, $ADR, $cod);
        adr_json(['ok' => true, 'id' => $id, 'ignorados' => $obj_ign]);
    }

    /* Se valida la forma aquí, no en el navegador. Una plantilla sin
       `items` pinta una pantalla vacía, y una con el bloque `riesgo`
       apuntando al ítem que no es vigila la pregunta equivocada — y
       eso no falla con un error, falla en silencio. */
    if (!is_array($plantilla) || empty($plantilla['items']) || empty($plantilla['opciones'])) {
        adr_json(['error' => 'la plantilla no tiene items u opciones'], 400);
    }
    if (adr_retirada(json_encode($plantilla, JSON_UNESCAPED_UNICODE))) {
        adr_json(['error' => 'esa plantilla está retirada: no es el instrumento que dice ser'], 409);
    }
    /* Respuestas distintas por ítem (AUDIT): tantas listas como ítems.
       Una de menos desplaza todas las respuestas un ítem. */
    $pi = $plantilla['opciones_por_item'] ?? null;
    if ($pi !== null && (!is_array($pi) || count($pi) !== count($plantilla['items']))) {
        adr_json(['error' => 'opciones_por_item no cuadra con los items'], 400);
    }
    $r = $plantilla['riesgo'] ?? null;
    if ($r !== null) {
        if (!isset($r['item'], $r['umbral'], $r['bandera'])
            || (int)$r['item'] < 1 || (int)$r['item'] > count($plantilla['items'])) {
            adr_json(['error' => 'el bloque riesgo apunta fuera de los items'], 400);
        }
    }

    $db->prepare('INSERT INTO tareas (cod, titulo, plantilla, creado, caduca)
                  VALUES (?,?,?,?,?)')
       ->execute([$cod, mb_substr($titulo ?: 'Cuestionario', 0, 80, 'UTF-8'),
                  json_encode($plantilla, JSON_UNESCAPED_UNICODE),
                  adr_ahora(), $in['caduca'] ?? null]);
    $id = (int)$db->lastInsertId();
    if (($in['avisar'] ?? true) !== false) adr_avisa($db, $ADR, $cod);
    adr_json(['ok' => true, 'id' => $id, 'ignorados' => $obj_ign]);
}

/* El paciente pide la plantilla de UNA tarea suya. */
case 'tarea': {
    $cod = adr_sesion($ADR['secreto']);
    if (!$cod) adr_json(['error' => 'entra primero'], 401);
    adr_limpia_a_medias($db);
    $q = $db->prepare('SELECT id, titulo, plantilla, hecho, tipo, cifrado, para_v, borrador, borrador_v, borrador_mac, modo, actualizado, archivada
                       FROM tareas WHERE id = ? AND cod = ?');
    $q->execute([(int)($_GET['id'] ?? 0), $cod]);
    $t = $q->fetch();
    if (!$t) adr_json(['error' => 'no existe'], 404);
    $modo = adr_modo_fila($t);
    /* 12-11: una tarea archivada se puede ABRIR para leer lo que escribió
       («Tareas anteriores»): lo mismo que ya tenía, sellado a su clave. Las
       acciones que escriben siguen rechazando lo retirado. */
    if ($t['archivada'] !== null && $t['tipo'] === 'herramienta') {
        adr_json(['id' => (int)$t['id'], 'titulo' => $t['titulo'], 'tipo' => 'herramienta', 'archivada' => $t['archivada'],
                  'plantilla' => json_decode($t['plantilla'], true),
                  'cifrado' => $t['cifrado'] ? adr_b64($t['cifrado']) : null, 'para_v' => (int)$t['para_v'], 'modo' => $modo,
                  'actualizado' => $t['actualizado'],
                  'borrador' => $t['borrador'] ? adr_b64($t['borrador']) : null, 'borrador_v' => (int)($t['borrador_v'] ?? 0)]);
    }
    adr_ci_corta($db, $cod, $t);
    /* Un documento vivo o un registro se siguen abriendo después de
       empezarlos: es su gracia. Lo de una vez, no. */
    if ($t['hecho'] === 'retirada' || ($t['hecho'] !== null && $modo === 'una')) adr_json(['error' => 'ya la habías entregado'], 409);

    /* Un deber lleva su texto CIFRADO; un cuestionario, su plantilla en
       claro. No es incoherencia: el PHQ-9 es público y el mismo para
       todo el mundo, y «registra tres domingos seguidos qué hiciste»
       dice algo de alguien. Se cifra lo que dice algo. */
    if ($t['tipo'] === 'deber') {
        adr_json(['id' => (int)$t['id'], 'titulo' => $t['titulo'], 'tipo' => 'deber',
                  'cifrado' => adr_b64($t['cifrado']), 'para_v' => (int)$t['para_v']]);
    }
    adr_json(['id' => (int)$t['id'], 'titulo' => $t['titulo'],
              'tipo' => in_array($t['tipo'], ['herramienta', 'objetivos', 'cuestionario_personal'], true) ? $t['tipo'] : 'cuestionario',
              'plantilla' => json_decode($t['plantilla'], true),
              /* La herramienta sellada y lo que lleve guardado a medias
                 (sellado a SU clave): el servidor no lee ninguno de los dos. */
              'cifrado' => $t['tipo'] === 'herramienta' && $t['cifrado'] ? adr_b64($t['cifrado']) : null,
              'para_v' => (int)$t['para_v'], 'modo' => $modo, 'empezada' => $t['hecho'] !== null,
              'actualizado' => $t['actualizado'],
              'borrador' => $t['borrador'] ? adr_b64($t['borrador']) : null, 'borrador_v' => (int)($t['borrador_v'] ?? 0),
              /* 19-12: si el Mac ya tiene copia de ESTE borrador (ver guardar_borrador). */
              'borrador_al_mac' => $t['borrador'] ? hash('crc32b', $t['borrador']) === (string)$t['borrador_mac'] : null]);
}

/* Guardar a medias una herramienta (tareas de la semana: un día cada
   noche). Va sellado a la clave del propio paciente: el servidor no lo
   lee, y así sigue desde cualquier dispositivo. */
case 'guardar_borrador': {
    $cod = adr_sesion($ADR['secreto']);
    if (!$cod) adr_json(['error' => 'entra primero'], 401);
    $cif = adr_deb64($in['cifrado'] ?? null);
    if (!$cif || strlen($cif) > 512 * 1024) adr_json(['error' => 'borrador no válido'], 400);
    if (!adr_freno($db, 'borr:' . $cod, 120, 3600)) adr_json(['error' => 'despacio'], 429);
    /* 19-12 (nota de Offline del 17-12, decisión de Adrián): en una
       herramienta de una vez, lo guardado a medias va ADEMÁS sellado al
       Mac (`mac`), para que Adrián lo vea antes de que la envíe. Es un
       sobre de clase «ejercicio» como el de un documento vivo, marcado
       `borrador: true` por dentro (el servidor no lo lee). No cierra la
       tarea ni avisa a nadie. Sin `mac`, como siempre. */
    $mac = array_key_exists('mac', $in) ? adr_deb64($in['mac']) : null;
    if (array_key_exists('mac', $in) && (!$mac || strlen($mac) > 512 * 1024)) adr_json(['error' => 'borrador no válido'], 400);
    $tq = $db->prepare('SELECT tipo, plantilla, titulo, modo FROM tareas WHERE id = ? AND cod = ?');
    $tq->execute([(int)($in['id'] ?? 0), $cod]);
    $tt = $tq->fetch();
    if ($tt) adr_ci_corta($db, $cod, $tt);
    if ($mac && (!$tt || $tt['tipo'] !== 'herramienta' || adr_modo_fila($tt) !== 'una')) $mac = null;
    $v = $db->prepare('SELECT publica_v FROM pacientes WHERE cod = ?');
    $v->execute([$cod]);
    $pv = (int)$v->fetch()['publica_v'];
    $ahora = adr_ahora();
    $db->beginTransaction();
    $q = $db->prepare('UPDATE tareas SET borrador = ?, borrador_v = ?, borrador_mac = ? WHERE id = ? AND cod = ? AND hecho IS NULL');
    $q->execute([$cif, $pv, $mac ? hash('crc32b', $cif) : null, (int)($in['id'] ?? 0), $cod]);
    if (!$q->rowCount()) { $db->rollBack(); adr_json(['error' => 'no existe'], 404); }
    if (!in_array($tt['tipo'], ['herramienta', 'deber'], true))
        $db->prepare('UPDATE tareas SET borrador_desde = COALESCE(borrador_desde, ?) WHERE id = ? AND cod = ?')
           ->execute([gmdate('Y-m-d\TH:i:s\Z'), (int)($in['id'] ?? 0), $cod]);
    if ($mac) {
        $db->prepare("INSERT INTO sobres (cod, direccion, titulo, cifrado, creado, clase) VALUES (?,1,?,?,?,'ejercicio')")
           ->execute([$cod, $tt['titulo'], $mac, $ahora]);
    }
    $db->commit();
    adr_json(['ok' => true, 'guardado' => $ahora, 'al_mac' => (bool)$mac]);
}

/* Y la entrega. El sobre y la marca de hecho van en la MISMA
   transacción: si se guardara el sobre y fallara la marca, la persona
   volvería a ver la tarea pendiente y la contestaría dos veces; al
   revés, se perdería lo que acaba de escribir. */
/* --- Herramientas vivas y registros (17-10, tarde) ------------------- */

/* Un documento vivo (o la parte fija de un registro) se guarda: lo que
   tiene ahora, sellado a SU clave (lo vuelve a abrir y lo sigue
   cambiando), y una versión sellada al Mac, que así guarda el historial
   de versiones. Nada de «enviar»: guardar ES enviar. */
case 'guardar_vivo': {
    $cod = adr_sesion($ADR['secreto']);
    if (!$cod) adr_json(['error' => 'entra primero'], 401);
    $id = (int)($in['id'] ?? 0);
    $mac = adr_deb64($in['cifrado'] ?? null);
    $mio = adr_deb64($in['copia'] ?? null);
    if (!$mac || !$mio || strlen($mac) > 512 * 1024 || strlen($mio) > 512 * 1024) adr_json(['error' => 'no válido'], 400);
    if (!adr_freno($db, 'viv:' . $cod, 120, 3600)) adr_json(['error' => 'despacio'], 429);
    $q = $db->prepare('SELECT * FROM tareas WHERE id = ? AND cod = ?');
    $q->execute([$id, $cod]);
    $t = $q->fetch();
    if (!$t || $t['hecho'] === 'retirada' || adr_modo_fila($t) === 'una') adr_json(['error' => 'no existe'], 404);
    adr_ci_corta($db, $cod, $t);
    $v = $db->prepare('SELECT publica_v FROM pacientes WHERE cod = ?');
    $v->execute([$cod]);
    $pv = (int)$v->fetch()['publica_v'];
    $ahora = adr_ahora();
    $db->beginTransaction();
    $db->prepare("INSERT INTO sobres (cod, direccion, titulo, cifrado, creado, clase) VALUES (?,1,?,?,?,'ejercicio')")
       ->execute([$cod, $t['titulo'], $mac, $ahora]);
    $db->prepare('UPDATE tareas SET borrador = ?, borrador_v = ?, actualizado = ?, hecho = COALESCE(hecho, ?) WHERE id = ?')
       ->execute([$mio, $pv, $ahora, $ahora, $id]);
    $db->commit();
    adr_json(['ok' => true, 'guardado' => $ahora]);
}

/* Una entrada de un registro: nueva o corregida (mismo `uid`), o
   quitada (`borrar`). Siempre con su sobre al Mac, que se entera de la
   corrección o de que se ha quitado. */
case 'entrada': {
    $cod = adr_sesion($ADR['secreto']);
    if (!$cod) adr_json(['error' => 'entra primero'], 401);
    $id = (int)($in['id'] ?? 0);
    $uid = (string)($in['uid'] ?? '');
    $fecha = (string)($in['fecha'] ?? '');
    $mac = adr_deb64($in['cifrado'] ?? null);
    $mio = adr_deb64($in['copia'] ?? null);
    $borrar = !empty($in['borrar']);
    if (!preg_match('/^[A-Za-z0-9_-]{8,40}$/', $uid) || !$mac || strlen($mac) > 256 * 1024
        || (!$borrar && (!$mio || strlen($mio) > 256 * 1024))) adr_json(['error' => 'no válido'], 400);
    $hoy = adr_hoy();
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $fecha) || $fecha > $hoy
        || $fecha < adr_madrid()->modify('-62 days')->format('Y-m-d')) adr_json(['error' => 'esa fecha no vale'], 400);
    if (!adr_freno($db, 'entr:' . $cod, 200, 3600)) adr_json(['error' => 'despacio'], 429);
    $q = $db->prepare('SELECT * FROM tareas WHERE id = ? AND cod = ?');
    $q->execute([$id, $cod]);
    $t = $q->fetch();
    if (!$t || $t['hecho'] === 'retirada' || adr_modo_fila($t) !== 'registro') adr_json(['error' => 'no existe'], 404);
    adr_ci_corta($db, $cod, $t);
    $v = $db->prepare('SELECT publica_v FROM pacientes WHERE cod = ?');
    $v->execute([$cod]);
    $pv = (int)$v->fetch()['publica_v'];
    $ahora = adr_ahora();
    $db->beginTransaction();
    $db->prepare("INSERT INTO sobres (cod, direccion, titulo, cifrado, creado, clase) VALUES (?,1,?,?,?,'ejercicio')")
       ->execute([$cod, $t['titulo'], $mac, $ahora]);
    if ($borrar) {
        $db->prepare('UPDATE entradas SET borrada = 1, modificado = ? WHERE tarea = ? AND uid = ? AND cod = ?')
           ->execute([$ahora, $id, $uid, $cod]);
    } else {
        $db->prepare('INSERT INTO entradas (cod, tarea, uid, fecha, cifrado, para_v, creado, modificado)
                      VALUES (?,?,?,?,?,?,?,?)
                      ON CONFLICT(tarea, uid) DO UPDATE SET fecha = excluded.fecha, cifrado = excluded.cifrado,
                        para_v = excluded.para_v, modificado = excluded.modificado, borrada = 0')
           ->execute([$cod, $id, $uid, $fecha, $mio, $pv, $ahora, $ahora]);
        $db->prepare('UPDATE tareas SET actualizado = ?, hecho = COALESCE(hecho, ?) WHERE id = ?')
           ->execute([$ahora, $ahora, $id]);
    }
    $db->commit();
    adr_json(['ok' => true]);
}

case 'entradas': {
    $cod = adr_sesion($ADR['secreto']);
    if (!$cod) adr_json(['error' => 'entra primero'], 401);
    $q = $db->prepare('SELECT uid, fecha, cifrado, para_v, creado, modificado FROM entradas
                       WHERE tarea = ? AND cod = ? AND borrada = 0 ORDER BY fecha DESC, creado DESC LIMIT 500');
    $q->execute([(int)($_GET['id'] ?? 0), $cod]);
    adr_json(['entradas' => array_map(fn($e) => ['uid' => $e['uid'], 'fecha' => $e['fecha'],
        'cifrado' => adr_b64($e['cifrado']), 'para_v' => (int)$e['para_v'],
        'creado' => $e['creado'], 'modificado' => $e['modificado']], $q->fetchAll())]);
}

/* Su recordatorio: la hora («21:00») o nada para quitarlo. */
case 'recordatorio': {
    $cod = adr_sesion($ADR['secreto']);
    if (!$cod) adr_json(['error' => 'entra primero'], 401);
    $id = (int)($in['id'] ?? 0);
    $hora = (string)($in['hora'] ?? '');
    $q = $db->prepare('SELECT tipo, plantilla, rol, hasta, creado FROM tareas WHERE id = ? AND cod = ?');
    $q->execute([$id, $cod]);
    $t = $q->fetch();
    if (!$t) adr_json(['error' => 'no existe'], 404);
    /* Lo que es para consultar no tiene apunte diario que recordar (30-10). */
    /* 12-11: ni una herramienta de «Mis herramientas» (adr_es_consulta). */
    if ($hora !== '' && adr_es_consulta($t)) adr_json(['error' => 'esto es para consultar: no lleva recordatorio'], 400);
    if ($hora === '') {
        $db->prepare('DELETE FROM recordatorios WHERE cod = ? AND tarea = ?')->execute([$cod, $id]);
        adr_json(['ok' => true, 'hora' => null]);
    }
    if (!preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $hora)) adr_json(['error' => 'hora no válida'], 400);
    /* Si la pone para una hora que ya ha pasado hoy, empieza mañana. */
    $ultimo = $hora <= adr_madrid()->format('H:i') ? adr_hoy() : null;
    $db->prepare('INSERT INTO recordatorios (cod, tarea, hora, ultimo) VALUES (?,?,?,?)
                  ON CONFLICT(cod, tarea) DO UPDATE SET hora = excluded.hora, ultimo = excluded.ultimo')
       ->execute([$cod, $id, $hora, $ultimo]);
    adr_json(['ok' => true, 'hora' => $hora]);
}

/* Para el Mac: «Antes de la sesión» de las citas entre dos momentos
   (por defecto, hoy y mañana). */
case 'antes_sesion': {
    if (!adr_es_el_mac($ADR)) adr_json(['error' => 'no'], 403);
    $hoy = adr_madrid()->setTime(0, 0);
    try {
        $desde = isset($in['desde']) ? adr_madrid((string)$in['desde']) : $hoy;
        $hasta = isset($in['hasta']) ? adr_madrid((string)$in['hasta']) : $hoy->modify('+1 day')->setTime(23, 59, 59);
    } catch (Throwable $e) { adr_json(['error' => 'fechas no válidas'], 400); }
    adr_json(['citas' => adr_antes_sesion($db, $desde, $hasta)]);
}

/* Para el Mac: mandar YA el correo de la mañana (para probarlo). */
case 'resumen_dia': {
    if (!adr_es_el_mac($ADR)) adr_json(['error' => 'no'], 403);
    adr_json(adr_resumen_dia($db, $ADR, true) ?? ['citas' => 0]);
}

/* El latido: lo mismo que hace cada pasada del Mac con los
   recordatorios y el correo de la mañana, para que un cron del
   alojamiento (si lo hay) lo dispare aunque el Mac esté apagado. No
   devuelve nada que diga nada. */
case 'latido': {
    if (!adr_freno($db, 'latido', 30, 600)) adr_json(['ok' => true]);
    /* 17-10, noche: también las medidas periódicas que ya tocan, el
       recordatorio de las 48 horas y la limpieza de altas sin activar.
       Antes solo pasaban cuando el Mac recogía; con el cron, aunque el Mac
       esté apagado. Nada de esto lee contenido: no necesita la clave. */
    try { adr_vencen($db, $ADR); adr_recuerda($db, $ADR); adr_limpia_altas($db); adr_limpia_a_medias($db); } catch (Throwable $e) {}
    try { adr_frenos_caducados($db); } catch (Throwable $e) {}   /* 09-11 */
    try { adr_recordatorios($db, $ADR); adr_resumen_dia($db, $ADR); } catch (Throwable $e) {}
    try { require_once __DIR__ . '/lib/pagos.php'; adr_visperas($db, $ADR); } catch (Throwable $e) {}
    try { adr_pagos_tabla($db); adr_avisos_pago($db, $ADR); } catch (Throwable $e) {}   /* 10-12 */
    adr_json(['ok' => true]);
}

/* Tras un cambio de contraseña, el Mac vuelve a sellar las entradas de
   un registro a la clave nueva (las tiene todas: le llegó cada una). */
case 'resellar_entradas': {
    if (!adr_es_el_mac($ADR)) adr_json(['error' => 'no'], 403);
    $id = (int)($in['tarea'] ?? 0);
    $q = $db->prepare("SELECT t.cod, p.publica_v FROM tareas t JOIN pacientes p ON p.cod = t.cod WHERE t.id = ?");
    $q->execute([$id]);
    $f = $q->fetch();
    if (!$f) adr_json(['error' => 'no existe'], 404);
    if ((int)($in['para_v'] ?? -1) !== (int)$f['publica_v']) adr_json(['error' => 'clave caducada'], 409);
    $n = 0;
    foreach ((array)($in['entradas'] ?? []) as $e) {
        $c = adr_deb64($e['cifrado'] ?? null);
        if (!$c || strlen($c) > 256 * 1024) continue;
        $u = $db->prepare('UPDATE entradas SET cifrado = ?, para_v = ? WHERE tarea = ? AND uid = ?');
        $u->execute([$c, (int)$in['para_v'], $id, (string)($e['uid'] ?? '')]);
        $n += $u->rowCount();
    }
    adr_json(['ok' => true, 'reselladas' => $n]);
}

case 'entregar': {
    $cod = adr_sesion($ADR['secreto']);
    if (!$cod) adr_json(['error' => 'entra primero'], 401);
    $id = (int)($in['id'] ?? 0);
    $cifrado = adr_deb64($in['cifrado'] ?? null);
    if (!$cifrado || strlen($cifrado) > 65536) adr_json(['error' => 'sobre no válido'], 400);
    if (!adr_freno($db, 'ent:' . $cod, 60, 3600)) adr_json(['error' => 'despacio'], 429);

    $q = $db->prepare('SELECT titulo, hecho, tipo, plantilla FROM tareas WHERE id = ? AND cod = ?');
    $q->execute([$id, $cod]);
    $t = $q->fetch();
    if (!$t) adr_json(['error' => 'no existe'], 404);
    if ($t['hecho'] !== null) adr_json(['error' => 'ya la habías entregado'], 409);
    adr_ci_corta($db, $cod, $t);

    $copia = null; $copia_v = null;
    if (!empty($in['copia'])) {
        $copia = adr_deb64($in['copia']);
        if (!$copia || strlen($copia) > 65536) adr_json(['error' => 'copia no válida'], 400);
        $p = $db->prepare('SELECT publica_v FROM pacientes WHERE cod = ?');
        $p->execute([$cod]);
        $copia_v = (int)$p->fetch()['publica_v'];
    }

    $db->beginTransaction();
    try {
        $db->prepare('INSERT INTO sobres (cod, direccion, titulo, cifrado, creado, clase)
                      VALUES (?,1,?,?,?,\'ejercicio\')')
           ->execute([$cod, $t['titulo'], $cifrado, adr_ahora()]);
        $db->prepare('UPDATE tareas SET hecho = ? WHERE id = ? AND cod = ?')
           ->execute([adr_ahora(), $id, $cod]);
        /* 29-12: lo que llevara a medias de un cuestionario, fuera: ya lo ha enviado. */
        if (!in_array($t['tipo'], ['herramienta', 'deber'], true))
            $db->prepare('UPDATE tareas SET borrador = NULL, borrador_v = NULL, borrador_desde = NULL WHERE id = ? AND cod = ?')->execute([$id, $cod]);
        /* La copia propia de una herramienta: lo que ha escrito, sellado
           en su navegador a SU clave. Así su plan de seguridad sigue en
           «Mis herramientas» después de enviarlo, que es justo cuando
           hace falta. El servidor guarda otro bloque que no puede leer. */
        if ($copia) {
            $db->prepare("INSERT INTO sobres (cod, direccion, titulo, cifrado, para_v, creado, clase)
                          VALUES (?,2,?,?,?,?,'herramienta')")
               ->execute([$cod, $t['titulo'], $copia, $copia_v, adr_ahora()]);
        }
        $db->commit();
    } catch (Throwable $e) {
        $db->rollBack();
        adr_json(['error' => 'no se ha podido guardar'], 500);
    }
    adr_json(['ok' => true]);
}

/* --- Catálogos -------------------------------------------------------
   El sistema clínico sube aquí su catálogo cada vez que lo exporta.

   Lo que hace el servidor con él es poco, y a propósito: comprueba que
   ha llegado entero (sha256), lo guarda fuera de la carpeta pública y
   dice si las hojas sueltas de /h/ siguen al día. NO lo valida ni lo
   «aplica»: eso lo hace la consola del Mac con el mismo importador de
   siempre, que es donde viven las plantillas. Un segundo validador en
   PHP sería una segunda copia de las mismas reglas, y dos copias acaban
   diciendo cosas distintas. */
case 'catalogo': {
    if (!adr_es_el_mac($ADR)) adr_json(['error' => 'no'], 403);
    $tipo = (string)($in['tipo'] ?? '');
    $contenido = (string)($in['contenido'] ?? '');
    $sha = strtolower((string)($in['sha256'] ?? ''));
    if (!in_array($tipo, ['instrumentos', 'herramientas', 'temas'], true)) adr_json(['error' => 'tipo no válido'], 400);
    if ($contenido === '' || strlen($contenido) > 2 * 1024 * 1024) adr_json(['error' => 'contenido vacío o demasiado grande'], 400);
    if (!hash_equals(hash('sha256', $contenido), $sha)) adr_json(['error' => 'la sha256 no coincide: no ha llegado entero'], 400);
    $lista = json_decode($contenido, true);
    if ($tipo === 'temas') {
        /* 04-11: «Me interesaría trabajar…». Es un OBJETO, no una lista:
           los textos de la pantalla y los temas. Se comprueba lo que la
           cuenta pinta; un tema sin id o sin título no se podría elegir. */
        if (!is_array($lista) || array_is_list($lista) || !is_array($lista['temas'] ?? null) || !$lista['temas']
            || !is_string($lista['explicacion'] ?? null) || !is_string($lista['aviso'] ?? null)) {
            adr_json(['error' => 'temas: hace falta un objeto con explicacion, aviso y temas'], 400);
        }
        foreach ($lista['temas'] as $t) {
            if (!is_array($t) || !preg_match('/^[a-z0-9_-]{1,40}$/', (string)($t['id'] ?? '')) || !is_string($t['titulo'] ?? null)) {
                adr_json(['error' => 'cada tema necesita «id» y «titulo»'], 400);
            }
        }
    } else {
        if (!is_array($lista) || !array_is_list($lista) || !$lista) adr_json(['error' => 'no es una lista JSON'], 400);
        $clave = $tipo === 'instrumentos' ? 'instrumento' : 'id';
        foreach ($lista as $d) {
            if (!is_array($d) || !is_string($d[$clave] ?? null)) adr_json(['error' => "cada entrada necesita «{$clave}»"], 400);
        }
    }

    $dir = dirname($ADR['datos']) . '/catalogos';
    if (!is_dir($dir)) mkdir($dir, 0700, true);
    file_put_contents("$dir/$tipo.json", $contenido, LOCK_EX);
    $db->prepare('INSERT INTO ajustes (clave, valor, puesto) VALUES (?,?,?)
                  ON CONFLICT(clave) DO UPDATE SET valor = excluded.valor, puesto = excluded.puesto')
       ->execute(["catalogo_$tipo", $sha, adr_ahora()]);

    /* ¿Las hojas de /h/ dicen lo mismo que el catálogo? Se compara el
       texto (cabecera, ítems, opciones) y el bloque de riesgo con lo que
       lleva cada hoja dentro. Si no coincide se dice, y se rehacen en el
       siguiente despliegue: una hoja pública no se reescribe desde aquí,
       porque lleva dentro la clave del Mac y no debe depender de nada
       que llegue por la red. */
    $hojas = [];
    if ($tipo === 'instrumentos') {
        $por = [];
        foreach ($lista as $d) $por[$d['instrumento']] = $d;
        foreach (['phq9' => 'PHQ-9', 'gad7' => 'GAD-7'] as $f => $nombre) {
            $html = @file_get_contents(ADR_RAIZ . "/../h/$f.html");
            if (!$html || !preg_match('/const PLANTILLA = (\{.*\});/', $html, $m) || !isset($por[$nombre])) {
                $hojas[$f] = 'sin_comparar';
                continue;
            }
            $h = json_decode($m[1], true);
            $c = $por[$nombre];
            $ops = array_map(fn($o) => [(int)$o[0], (string)$o[1]], $c['opciones'] ?? []);
            $hops = array_map(fn($o) => [(int)$o[0], (string)$o[1]], $h['opciones'] ?? []);
            $igual = ($h['items'] ?? null) === ($c['items'] ?? null) && $hops === $ops
                && ($h['riesgo'] ?? null) == ($c['riesgo'] ?? null)
                && ($h['version_items'] ?? null) === ($c['version_items'] ?? null);
            $hojas[$f] = $igual ? 'al_dia' : 'desfasada';
        }
    }
    adr_json(['ok' => true, 'sha256' => $sha, 'hojas' => $hojas]);
}

/* Las plantillas vigentes, desde la consola, después de importar.
   Las medidas programadas y los cuestionarios aún sin contestar llevan
   una COPIA de la plantilla de cuando se mandaron. Sin esto, cambiar un
   texto en el catálogo no cambiaba lo que siguen recibiendo: una
   recurrencia de hace un mes seguía mandando la redacción vieja.
   Solo se tocan las pendientes con el mismo número de ítems, para no
   descuadrar lo que alguien tenga a medias. */
case 'refrescar_plantillas': {
    if (!adr_es_el_mac($ADR)) adr_json(['error' => 'no'], 403);
    $ps = $in['plantillas'] ?? [];
    if (!is_array($ps)) adr_json(['error' => 'plantillas no válidas'], 400);
    $rec = 0; $tar = 0;
    foreach ($ps as $titulo => $p) {
        if (!is_array($p) || empty($p['items']) || empty($p['opciones'])) continue;
        $j = json_encode($p, JSON_UNESCAPED_UNICODE);
        if (adr_retirada($j)) continue;
        $u = $db->prepare('UPDATE recurrencias SET plantilla = ? WHERE titulo = ? AND activa = 1 AND plantilla <> ?');
        $u->execute([$j, (string)$titulo, $j]);
        $rec += $u->rowCount();
        $q = $db->prepare("SELECT id, plantilla FROM tareas
                           WHERE titulo = ? AND hecho IS NULL AND tipo = 'cuestionario'");
        $q->execute([(string)$titulo]);
        foreach ($q->fetchAll() as $t) {
            $vieja = json_decode((string)$t['plantilla'], true);
            if ($t['plantilla'] === $j || count($vieja['items'] ?? []) !== count($p['items'])) continue;
            $db->prepare('UPDATE tareas SET plantilla = ? WHERE id = ?')->execute([$j, $t['id']]);
            $tar++;
        }
    }
    adr_json(['ok' => true, 'recurrencias' => $rec, 'pendientes' => $tar]);
}

/* El paciente ve sus propios accesos: si alguien ha entrado sin que él
   lo sepa, aquí se ve. */
case 'accesos': {
    $cod = adr_sesion($ADR['secreto']);
    if (!$cod) adr_json(['error' => 'entra primero'], 401);
    $q = $db->prepare('SELECT cuando, que, ok FROM accesos WHERE quien = ? ORDER BY id DESC LIMIT 15');
    $q->execute([$cod]);
    adr_json(['accesos' => $q->fetchAll()]);
}

/* Y el Mac, el registro entero (sin el ruido de sus propias recogidas). */
case 'registro': {
    if (!adr_es_el_mac($ADR)) adr_json(['error' => 'no'], 403);
    $q = $db->query("SELECT cuando, quien, que, ok FROM accesos
                     WHERE NOT (quien = 'mac' AND que IN ('recoger','recogido','panel_mac','claves','registro'))
                     ORDER BY id DESC LIMIT 300");
    adr_json(['accesos' => $q->fetchAll()]);
}

/* Qué documentos para firmar tiene cada uno y si los ha firmado. */
case 'firmas': {
    if (!adr_es_el_mac($ADR)) adr_json(['error' => 'no'], 403);
    $q = $db->query('SELECT id, cod, titulo, creado, firmado, firma_v, firma_huella FROM sobres
                     WHERE direccion = 2 AND requiere_firma = 1 ORDER BY id');
    adr_json(['firmas' => $q->fetchAll()]);
}

/* Lo pendiente, tarea a tarea, con su fecha. Para que el Mac le diga a
   Adrián quién lleva cuatro días sin contestar y le escriba él. El
   título es lo que ya está en claro en el servidor («PHQ-9»). */
case 'pendientes': {
    if (!adr_es_el_mac($ADR)) adr_json(['error' => 'no'], 403);
    /* 04-11: también lo de las cuentas aún sin activar (los cuestionarios
       que el Mac deja antes), con `activada: false`, para que el Mac vea
       que han llegado y no las cuente como «lleva días sin contestar». */
    $q = $db->query("SELECT t.cod, t.id, t.titulo, t.tipo, t.origen, t.creado, t.recordada, t.plantilla,
                            t.objetivo, t.rol, t.hasta,
                            (p.activado IS NOT NULL) AS activada
                     FROM tareas t JOIN pacientes p ON p.cod = t.cod
                     WHERE t.hecho IS NULL AND p.cod <> 'hoja'
                     ORDER BY t.cod, t.creado");
    /* 12-11: sin lo de «Mis herramientas»: no es algo «sin contestar». */
    adr_json(['pendientes' => array_values(array_map(function ($f) { $f['activada'] = (bool)$f['activada']; unset($f['plantilla']);
            return array_merge($f, adr_objetivo_de($f)); },
        array_filter($q->fetchAll(), fn($f) => !adr_es_consulta($f))))]);
}

/* El estado de la instalación, para que el Mac pueda comprobarlo sin
   que nadie abra el panel de Hostinger. Ningún secreto: si hay clave
   de Brevo, no cuál es. */
/* La cola de correos, para el Mac: lo pendiente, sellado a su clave.
   El Mac lo abre, lo manda por el Gmail de hola@ y contesta con
   `correo_enviado`. Lo enviado se borra a los 30 días y lo que lleve
   7 días sin poder salir, también (y queda en el registro del Mac). */
case 'correos_pendientes':
case 'cola_correo': {
    if (!adr_es_el_mac($ADR)) adr_json(['error' => 'no'], 403);
    $db->exec("DELETE FROM correos_cola WHERE (enviado IS NOT NULL AND enviado < datetime('now','-30 days'))
               OR (enviado IS NULL AND creado < datetime('now','-7 days'))");
    $q = $db->query('SELECT id, cod, tipo, cifrado, creado, intentos FROM correos_cola
                     WHERE enviado IS NULL ORDER BY id LIMIT 50');
    $out = [];
    foreach ($q->fetchAll() as $f) {
        $out[] = ['id' => (int)$f['id'], 'cod' => $f['cod'], 'tipo' => $f['tipo'], 'creado' => $f['creado'],
                  'intentos' => (int)$f['intentos'], 'cifrado' => adr_b64($f['cifrado'])];
    }
    adr_json(['correos' => $out]);
}

case 'correo_fallido':
case 'correo_enviado': {
    if (!adr_es_el_mac($ADR)) adr_json(['error' => 'no'], 403);
    $id = (int)($in['id'] ?? 0);
    $mid = $a === 'correo_enviado' ? trim((string)($in['message_id'] ?? '')) : '';
    if ($mid !== '') {
        $db->prepare('UPDATE correos_cola SET enviado = ?, message_id = ?, error = NULL WHERE id = ?')
           ->execute([adr_ahora(), mb_substr($mid, 0, 200), $id]);
        require_once __DIR__ . '/lib/correo.php';
        adr_correo_apunta($ADR, ['enviado' => true, 'message_id' => $mid, 'error' => null]);
    } else {
        $err = mb_substr((string)($in['error'] ?? 'sin message_id'), 0, 300);
        $db->prepare('UPDATE correos_cola SET intentos = intentos + 1, error = ? WHERE id = ?')
           ->execute([$err, $id]);
        require_once __DIR__ . '/lib/correo.php';
        adr_correo_apunta($ADR, ['enviado' => false, 'message_id' => null, 'error' => 'gmail'], 0, $err);
    }
    adr_json(['ok' => true]);
}

/* ¿Salen los correos del portal? Lo que pregunta el Mac cada hora. */
/* --- El cobro con Stripe (14-10) ----------------------------------- */

/* Cal.com avisa de una reserva, un cambio de hora o una cancelación.
   Firma: X-Cal-Signature-256 = HMAC-SHA256 (hex) del cuerpo con el
   secreto que se puso al dar de alta el webhook. Solo el tipo de cita
   de pago (por su slug); la informativa, nunca. */
case 'cal_webhook': {
    require_once __DIR__ . '/lib/pagos.php';
    adr_pagos_tabla($db);
    $cfg = adr_pagos_cfg($ADR);
    $crudo = (string)file_get_contents('php://input');
    if (!$cfg || empty($cfg['cal_secreto'])) { adr_pagos_apunta_error($ADR, 'cal_sin_configurar'); adr_json(['error' => 'sin configurar'], 503); }
    $firma = strtolower(trim((string)($_SERVER['HTTP_X_CAL_SIGNATURE_256'] ?? '')));
    if ($firma === '' || !hash_equals(hash_hmac('sha256', $crudo, $cfg['cal_secreto']), $firma)) {
        adr_pagos_apunta_error($ADR, 'cal_firma', 'la firma del webhook de Cal.com no casa');
        adr_json(['error' => 'firma'], 401);
    }
    $j = json_decode($crudo, true) ?: [];
    $ev = (string)($j['triggerEvent'] ?? '');
    $p = $j['payload'] ?? [];
    $slug = (string)($p['type'] ?? ($p['eventType']['slug'] ?? ''));
    /* Registro de lo que llega (15-10: una cita salía un día distinto
       del de Cal.com). Solo lo que hace falta para entenderlo: evento,
       uids, hora, tipo y (10-12) qué se hizo con él. Sin nombres ni
       correos. Se guardan los 300 últimos. */
    $db->exec('CREATE TABLE IF NOT EXISTS cal_eventos (id INTEGER PRIMARY KEY, llegado TEXT, evento TEXT, slug TEXT,
               uid TEXT, uid_anterior TEXT, inicio TEXT, inicio_anterior TEXT)');
    if (!in_array('resultado', array_column($db->query('PRAGMA table_info(cal_eventos)')->fetchAll(), 'name'), true)) {
        $db->exec('ALTER TABLE cal_eventos ADD COLUMN resultado TEXT');
    }
    $viejo = (string)($p['rescheduleUid'] ?? ($p['fromReschedule'] ?? ($p['originalRescheduledBooking']['uid'] ?? '')));
    $db->prepare('INSERT INTO cal_eventos (llegado, evento, slug, uid, uid_anterior, inicio, inicio_anterior, resultado) VALUES (?,?,?,?,?,?,?,?)')
       ->execute([adr_ahora(), $ev, $slug, (string)($p['uid'] ?? ''), $viejo,
                  (string)($p['startTime'] ?? ''), (string)($p['rescheduleStartTime'] ?? ''), 'recibido (sin terminar)']);
    $ev_id = (int)$db->lastInsertId();
    $db->exec('DELETE FROM cal_eventos WHERE id NOT IN (SELECT id FROM cal_eventos ORDER BY id DESC LIMIT 300)');
    /* 19-12 (nota de Web del 19-12, «datos del embudo»): un CONTADOR por
       semana, tipo de cita y origen (utm_source, utm_medium y utm_content,
       si Cal.com los manda), de todas las reservas, también la informativa.
       Solo números: ni uid, ni hora, ni correo. Si no trae UTM, «-». Los
       valores, recortados a letras, cifras, - y _ (los enlaces de la web
       nunca llevan el tema). */
    if (in_array($ev, ['BOOKING_CREATED', 'BOOKING_CANCELLED', 'BOOKING_RESCHEDULED'], true)) {
        try {
            $utm = function (string $k) use ($p): string {
                foreach ([$p['tracking'][$k] ?? null, $p['metadata'][$k] ?? null, $p['responses'][$k]['value'] ?? null,
                          $p['responses'][$k] ?? null] as $v) {
                    if (is_string($v) && ($v = substr(preg_replace('/[^a-z0-9_-]/', '', strtolower($v)), 0, 40)) !== '') return $v;
                }
                return '-';
            };
            $db->exec('CREATE TABLE IF NOT EXISTS embudo (semana TEXT NOT NULL, evento TEXT NOT NULL, slug TEXT NOT NULL,
                       utm_source TEXT NOT NULL, utm_medium TEXT NOT NULL, utm_content TEXT NOT NULL, n INTEGER NOT NULL,
                       PRIMARY KEY (semana, evento, slug, utm_source, utm_medium, utm_content))');
            $db->prepare('INSERT INTO embudo VALUES (?,?,?,?,?,?,1) ON CONFLICT DO UPDATE SET n = n + 1')
               ->execute([adr_madrid()->format('o-\\WW'), $ev, substr(preg_replace('/[^A-Za-z0-9_-]/', '', $slug), 0, 80) ?: '-',
                          $utm('utm_source'), $utm('utm_medium'), $utm('utm_content')]);
        } catch (Throwable $e) { error_log('adr embudo: ' . $e->getMessage()); }
    }
    /* 10-12: cada respuesta deja dicho qué se hizo. Si algo falla por
       dentro, la fila se queda en «recibido (sin terminar)» y la respuesta
       es un 500, así que Cal.com lo reintenta. */
    $sale = function (array $r, string $res) use ($db, $ev_id): never {
        $db->prepare('UPDATE cal_eventos SET resultado = ? WHERE id = ?')->execute([mb_substr($res, 0, 200), $ev_id]);
        adr_json($r);
    };
    if ($ev === 'PING') $sale(['ok' => true, 'ping' => true], 'ping');
    if (!adr_slug_de_pago($cfg, $slug)) $sale(['ok' => true, 'ignorada' => 'otro tipo de cita'], 'ignorada: el evento «' . $slug . '» no es de pago');
    $uid = (string)($p['uid'] ?? '');
    if ($uid === '') $sale(['ok' => true, 'ignorada' => 'sin uid'], 'ignorada: sin uid');
    $inicio = !empty($p['startTime']) ? adr_inicio_madrid((string)$p['startTime']) : null;
    /* 04-12: el fin real del evento (sesiones de 50 minutos). Si no viene,
       adr_cita_fin pone inicio + 50. */
    $fin = $inicio ? adr_cita_fin(['inicio' => $inicio, 'fin' => adr_fin_de((string)($p['endTime'] ?? ''))]) : null;
    $correo = adr_correo_normal((string)($p['attendees'][0]['email'] ?? ''));
    if ($ev === 'BOOKING_CANCELLED') {
        $q = $db->prepare("UPDATE citas SET estado = 'cancelada', anulada_por = 'cal', avisar_desde = NULL WHERE uid = ? OR cal_uid = ?");
        $q->execute([$uid, $uid]);
        $sale(['ok' => true, 'cancelada' => $uid], $q->rowCount() ? 'cancelada' : 'cancelada: no había cobro de esa reserva');
    }
    $nueva_por = null;
    if ($ev === 'BOOKING_RESCHEDULED') {
        $ant = adr_cita_de_uid($db, $viejo);
        $ya = adr_cita_de_uid($db, $uid);
        /* 10-12 (nota del 29-11): «reprogramar» una sesión que YA HA
           PASADO no es cambiarla de día: es reservar la siguiente (así lo
           hace Adrián al acabar la sesión). Antes el cobro de la sesión
           pasada, a menudo ya pagado, se iba a la cita nueva: la cita nueva
           salía pagada y la pasada se quedaba sin cobro. Ahora la pasada se
           queda como está y la nueva es una reserva nueva. */
        if ($viejo !== '' && $ant && strtotime(adr_cita_fin($ant)) < time()) {
            $nueva_por = 'reprogramada desde una sesión ya pasada: reserva nueva';
        } elseif ($viejo !== '' && $ant && $ant['uid'] !== ($ya['uid'] ?? null)) {
            if (!$ya) {
                /* El pago o el enlace se conservan: la misma fila pasa a la
                   hora nueva (y al uid nuevo, o a cubrirlo si no era suyo). */
                $col = $ant['uid'] === $viejo ? 'uid' : 'cal_uid';
                $db->prepare("UPDATE citas SET $col = ?, inicio = COALESCE(?, inicio), fin = COALESCE(?, fin), estado = 'activa', anulada_por = NULL WHERE uid = ?")
                   ->execute([$uid, $inicio, $fin, $ant['uid']]);
            }
            $sale(['ok' => true, 'cambiada' => $uid], 'cambiada de hora');
        } elseif ($ya && $inicio) {
            /* Cal.com a veces reprograma conservando el mismo uid: entonces
               lo que cambia es solo la hora de esa misma fila. */
            $db->prepare("UPDATE citas SET inicio = ?, fin = ?, estado = 'activa', anulada_por = NULL WHERE uid = ?")->execute([$inicio, $fin, $ya['uid']]);
            $sale(['ok' => true, 'cambiada' => $uid, 'misma' => true], 'cambiada de hora (mismo uid)');
        } else {
            $nueva_por = 'reprogramada sin la anterior: reserva nueva';
        }
    }
    if (!in_array($ev, ['BOOKING_CREATED', 'BOOKING_RESCHEDULED'], true)) $sale(['ok' => true, 'ignorada' => $ev], 'ignorada: ' . $ev);
    if (!$inicio || !filter_var($correo, FILTER_VALIDATE_EMAIL)) {
        adr_pagos_apunta_error($ADR, 'cal_datos', 'reserva sin hora o sin correo del invitado');
        $sale(['ok' => true, 'ignorada' => 'sin hora o sin correo'], 'ignorada: sin hora o sin correo del invitado');
    }
    $q = $db->prepare('SELECT cod FROM pacientes WHERE correo = ?');
    $q->execute([$correo]);
    $cod = ($q->fetch()['cod'] ?? null);
    /* Ya la tenía (Cal.com repite el aviso): nada más. */
    if ($ex = adr_cita_de_uid($db, $uid)) $sale(['ok' => true, 'cita' => $ex['uid'], 'ya' => true], 'repetida: ya estaba');
    /* 10-12 (nota del 29-11, punto 3): si el Mac ya creó el cobro de esa
       misma persona a esa misma hora (porque el aviso tardó), es ESE
       cobro: no se crea otro. Queda unido a esta reserva. */
    if ($mac = adr_cita_misma($db, $cod, $correo, $inicio)) {
        $db->prepare('UPDATE citas SET cal_uid = COALESCE(cal_uid, ?) WHERE uid = ?')->execute([$uid, $mac['uid']]);
        $sale(['ok' => true, 'cita' => $mac['uid'], 'ya' => true], 'unida al cobro que ya había a esa hora (' . $mac['origen'] . ')');
    }
    [$importe, $aviso_imp] = adr_importe_para($db, $cfg, $inicio, $cod, $correo, $slug);
    $cita = adr_cita_crea($db, $uid, $cod, $correo, $inicio, $importe, 'cal',
                          (string)($p['attendees'][0]['name'] ?? '') ?: null, $fin,
                          adr_servicio_de($cfg, $slug));
    if ($aviso_imp) $db->prepare('UPDATE citas SET aviso_importe = ? WHERE uid = ?')->execute([$aviso_imp, $uid]);
    if (empty($cita['lugar']) && ($lugar = adr_cita_lugar($p))) {
        $db->prepare('UPDATE citas SET lugar = ? WHERE uid = ?')->execute([$lugar, $uid]);
        $cita['lugar'] = $lugar;
    }
    /* 10-12 (nota del 24-11): si tiene una sesión pagada a cuenta, esa la
       cubre: ni enlace de pago ni «Falta el pago». */
    if ($cod && ($pago = adr_aplica_credito($db, $cod, $cita))) {
        $sale(['ok' => true, 'cita' => $uid, 'cubierta' => $pago['uid'], 'avisado' => null], ($nueva_por ? $nueva_por . '; ' : '') . 'cubierta con su crédito');
    }
    /* 10-12 (nota del 18-11): el correo de pago no sale al momento, sino a
       los 15 minutos, y solo si el cobro sigue pendiente (le da tiempo al
       Mac a pasar un pago o a decir «no se cobra»). Lo mandan el cron y
       `estado_pagos`. */
    if (!$cita['avisado'] && $cita['pagado_en'] === null) {
        $db->prepare('UPDATE citas SET avisar_desde = ? WHERE uid = ?')
           ->execute([date('c', time() + ADR_AVISO_ESPERA_MIN * 60), $uid]);
    }
    $sale(['ok' => true, 'cita' => $uid, 'importe' => $importe, 'avisado' => null, 'aviso_en' => ADR_AVISO_ESPERA_MIN],
          ($nueva_por ? $nueva_por . '; ' : '') . 'cobro creado (' . $importe . ' €), correo a los ' . ADR_AVISO_ESPERA_MIN . ' min'
          . ($aviso_imp ? '; importe para revisar' : ''));
}

/* Stripe avisa de un pago o de una devolución. Firma comprobada con el
   secreto del webhook; si no casa, no se toca nada y queda apuntado. */
case 'stripe_webhook': {
    require_once __DIR__ . '/lib/pagos.php';
    adr_pagos_tabla($db);
    $cfg = adr_pagos_cfg($ADR);
    $crudo = (string)file_get_contents('php://input');
    if (!$cfg || empty($cfg['stripe_webhook'])) { adr_pagos_apunta_error($ADR, 'stripe_sin_configurar'); adr_json(['error' => 'sin configurar'], 503); }
    if (!adr_stripe_firma_ok((string)($_SERVER['HTTP_STRIPE_SIGNATURE'] ?? ''), $crudo, $cfg['stripe_webhook'])) {
        adr_pagos_apunta_error($ADR, 'stripe_firma', 'la firma del webhook de Stripe no casa');
        adr_json(['error' => 'firma'], 400);
    }
    $e = json_decode($crudo, true) ?: [];
    $o = $e['data']['object'] ?? [];
    $tipo = (string)($e['type'] ?? '');
    if (in_array($tipo, ['checkout.session.completed', 'checkout.session.async_payment_succeeded'], true)) {
        if (($o['payment_status'] ?? '') === 'paid') {
            $uid = (string)($o['metadata']['reserva_uid'] ?? ($o['client_reference_id'] ?? ''));
            if ($uid !== '') {
                $pi = (string)($o['payment_intent'] ?? $o['id'] ?? '');
                adr_cita_pagada($db, $uid, $pi, date('c', (int)($e['created'] ?? time())));
                /* La comisión, para cuadrar el mes con la directora. Si Stripe
                   no la da (permisos de la clave), queda vacía. */
                $fee = adr_stripe_comision($ADR, $pi);
                if ($fee !== null) $db->prepare('UPDATE citas SET comision = ? WHERE uid = ?')->execute([$fee, $uid]);
            }
        }
    } elseif ($tipo === 'charge.refunded') {
        $pi = (string)($o['payment_intent'] ?? '');
        if ($pi !== '') $db->prepare('UPDATE citas SET reembolsado = ? WHERE pago_ref = ?')
                           ->execute([!empty($o['refunded']) ? 1 : 0, $pi]);
    }
    adr_json(['ok' => true]);
}

/* El Mac: sus citas de pago, para Cobros, recordatorios y WhatsApp. */
case 'estado_pagos': {
    if (!adr_es_el_mac($ADR)) adr_json(['error' => 'no'], 403);
    require_once __DIR__ . '/lib/pagos.php';
    adr_pagos_tabla($db);
    $cfg = adr_pagos_cfg($ADR);
    /* 10-12: los correos de pago que esperaban sus 15 minutos (el Mac pasa
       cada 5; el cron, cada 15). */
    try { adr_avisos_pago($db, $ADR); } catch (Throwable $e) {}
    $q = $db->prepare("SELECT * FROM citas WHERE inicio >= ? AND inicio <= ? AND estado != 'prueba' ORDER BY inicio");
    $q->execute([date('c', time() - 90 * 86400), date('c', time() + 60 * 86400)]);
    $out = [];
    foreach ($q->fetchAll() as $c) {
        $vivo = $c['estado'] === 'activa' && $c['pagado_en'] === null;
        $out[] = ['cod' => $c['cod'], 'uid' => $c['uid'], 'inicio' => $c['inicio'], 'fin' => adr_cita_fin($c), 'importe' => (int)$c['importe'],
                  'pagado_en' => $c['pagado_en'], 'url_pago' => $vivo ? adr_pagos_url($ADR, $c['token']) : null,
                  'reembolsado' => (bool)$c['reembolsado'], 'cancelada' => $c['estado'] !== 'activa',
                  'stripe_id' => $c['pago_ref'] ?: null,
                  'comision' => $c['comision'] !== null ? (float)$c['comision'] : null,
                  'avisado' => $c['avisado'], 'vispera' => $c['vispera'] ?? null, 'correo' => $c['correo'], 'nombre' => $c['nombre'] ?? null,
                  'origen' => $c['origen'], 'servicio' => $c['servicio'] ?? null,
                  /* 10-12 */
                  'cal_uid' => $c['cal_uid'] ?? null, 'avisar_desde' => $c['avisar_desde'] ?? null,
                  'anulada_por' => $c['anulada_por'] ?? null, 'aviso_importe' => $c['aviso_importe'] ?? null];
    }
    $er = $db->query("SELECT valor FROM ajustes WHERE clave = 'pagos_ultimo_error'")->fetch();
    adr_json(['pagos' => $out, 'configurado' => (bool)($cfg['stripe_clave'] ?? null),
              'creditos' => $db->query('SELECT cod, uid_pago, hasta, creado FROM creditos ORDER BY creado')->fetchAll(),
              'modo' => str_contains((string)($cfg['stripe_clave'] ?? ''), '_test_') ? 'prueba' : (($cfg['stripe_clave'] ?? null) ? 'real' : null),
              'ultimo_error' => $er ? json_decode($er['valor'], true) : null]);
}

/* El Mac: enlace de pago para una sesión que no pasó por Cal.com (o de
   antes del cambio). Idempotente: la misma cita, el mismo enlace. */
case 'crear_pago': {
    if (!adr_es_el_mac($ADR)) adr_json(['error' => 'no'], 403);
    require_once __DIR__ . '/lib/pagos.php';
    adr_pagos_tabla($db);
    /* Con cuenta (cod) o, para quien no la tiene, solo con su correo. Con
       {avisar: true} le manda el mismo correo que al reservar en Cal.com
       (con el botón de pago); sin él, solo devuelve el enlace, para
       mandarlo por WhatsApp. */
    $cod = trim((string)($in['cod'] ?? '')) ?: null;
    $inicio = (string)($in['inicio'] ?? '');
    if (strtotime($inicio) === false || $inicio === '') adr_json(['error' => 'falta la fecha y la hora de la sesión'], 400);
    $correo = null;
    if ($cod) {
        $q = $db->prepare('SELECT correo FROM pacientes WHERE cod = ?');
        $q->execute([$cod]);
        $correo = $q->fetch()['correo'] ?? null;
    }
    $correo = $correo ?: adr_correo_normal((string)($in['correo'] ?? ''));
    if (!filter_var($correo, FILTER_VALIDATE_EMAIL)) adr_json(['error' => 'esa cuenta no existe y no me has dado su correo'], 404);
    $inicio = adr_inicio_madrid($inicio);
    $uid = 'mac-' . substr(hash('sha256', ($cod ?: $correo) . '|' . $inicio), 0, 24);
    $cfg = adr_pagos_cfg($ADR) ?: [];
    $nombre = trim((string)($in['nombre'] ?? '')) ?: null;
    /* 04-12: `fin` opcional (ISO); sin él, inicio + 50 minutos. */
    $finIn = adr_fin_de(is_string($in['fin'] ?? null) ? $in['fin'] : null);
    /* 10-12 (nota del 29-11, punto 3): si ya hay un cobro activo de esa
       persona a esa hora (lo creó el webhook de Cal.com), es ese: no se
       crea otro. Se devuelve ese uid. */
    $misma = adr_cita_misma($db, $cod, $correo, $inicio, $uid);
    if ($misma) $uid = $misma['uid'];
    /* 10-12: sin `importe`, el que toca por la fecha de la cita (30 € hasta
       el 3-01-2027; desde el 4-01, 40 € o 50 €). */
    /* 19-12: `servicio: "pareja"` (opcional): 60 € si no viene `importe`.
       29-12: `servicio: "tercero"`, 50 €. */
    $serv = in_array($in['servicio'] ?? null, ['pareja', 'tercero'], true) ? $in['servicio'] : null;
    $importe = isset($in['importe']) ? max(1, (int)$in['importe'])
             : ($serv ? adr_importe_para($db, $cfg, $inicio, $cod, $correo, $serv === 'pareja' ? ADR_EVENTO_PAREJA : ADR_EVENTO_TERCERO)[0] : adr_importe_para($db, $cfg, $inicio, $cod, $correo)[0]);
    $cita = adr_cita_crea($db, $uid, $cod, $correo, $inicio, $importe, 'mac', $nombre, $finIn, $serv);
    if ($finIn !== null && ($f = adr_cita_fin(['inicio' => $inicio, 'fin' => $finIn])) !== ($cita['fin'] ?? null)) {
        /* La misma cita, pedida otra vez con otro fin: manda el nuevo. */
        $db->prepare('UPDATE citas SET fin = ? WHERE uid = ?')->execute([$f, $uid]);
        $cita['fin'] = $f;
    }
    if (!empty($in['lugar']) && in_array($in['lugar'], ['online', 'presencial'], true) && empty($cita['lugar'])) {
        $db->prepare('UPDATE citas SET lugar = ? WHERE uid = ?')->execute([$in['lugar'], $uid]);
        $cita['lugar'] = $in['lugar'];
    }
    if ($cita['estado'] !== 'activa') {
        $db->prepare("UPDATE citas SET estado = 'activa', anulada_por = NULL WHERE uid = ?")->execute([$uid]);
        $cita['estado'] = 'activa';
    }
    $aviso = null;
    if (!empty($in['avisar']) && $cita['pagado_en'] === null) {
        /* El Mac lo pide: sale ya (y no otra vez a los 15 minutos). */
        $db->prepare('UPDATE citas SET avisar_desde = NULL WHERE uid = ?')->execute([$uid]);
        $r = adr_cita_avisa($ADR, $db, $cita);
        $aviso = ($r['enviado'] || ($r['error'] ?? '') === 'en_cola') ? 'enviado' : ($r['error'] ?? 'no ha salido');
    }
    adr_json(['ok' => true, 'uid' => $uid, 'url_pago' => $cita['pagado_en'] === null ? adr_pagos_url($ADR, $cita['token']) : null,
              'pagado_en' => $cita['pagado_en'], 'correo' => $correo, 'aviso' => $aviso, 'importe' => (int)$cita['importe'],
              'ya_estaba' => (bool)$misma,
              'modo' => str_contains((string)($cfg['stripe_clave'] ?? ''), '_live_') ? 'real' : 'prueba']);
}

/* Unir una cita de pago a una cuenta (15-10): Adrián reservó con un
   correo mal escrito y la fila quedó sin cuenta. Idempotente; si ya es de
   otra cuenta, no. Al unirla, el correo de pago va (una vez) al correo de
   la cuenta, si no está pagada. */
case 'vincular_pago': {
    if (!adr_es_el_mac($ADR)) adr_json(['error' => 'no'], 403);
    require_once __DIR__ . '/lib/pagos.php';
    adr_pagos_tabla($db);
    $uid = (string)($in['uid'] ?? '');
    $cod = (string)($in['cod'] ?? '');
    $q = $db->prepare('SELECT * FROM citas WHERE uid = ?');
    $q->execute([$uid]);
    $cita = $q->fetch();
    if (!$cita) adr_json(['error' => 'no existe esa cita'], 404);
    $q = $db->prepare('SELECT correo FROM pacientes WHERE cod = ?');
    $q->execute([$cod]);
    $correo = $q->fetch()['correo'] ?? null;
    if (!$correo) adr_json(['error' => 'no existe esa cuenta'], 404);
    if ($cita['cod'] !== null && $cita['cod'] !== $cod) adr_json(['error' => 'esa cita ya es de otra cuenta', 'cod' => $cita['cod']], 409);
    if ($cita['cod'] === $cod) adr_json(['ok' => true, 'ya' => true, 'reenviado' => false]);
    $antes = $cita['correo'];
    $db->prepare('UPDATE citas SET cod = ?, correo = ?, cliente = NULL WHERE uid = ?')->execute([$cod, $correo, $uid]);
    $cita['cod'] = $cod; $cita['correo'] = $correo;
    $re = false;
    if ($cita['pagado_en'] === null && $cita['estado'] === 'activa' && strcasecmp($antes, $correo) !== 0
        && strtotime($cita['inicio']) > time()) {
        $r = adr_cita_avisa($ADR, $db, $cita);
        $re = $r['enviado'] || ($r['error'] ?? '') === 'en_cola';
    }
    adr_json(['ok' => true, 'ya' => false, 'reenviado' => $re]);
}

/* Volver a sellar una herramienta pendiente tras un cambio de contraseña.
   Conserva la tarea (mismo id). Lo guardado a medias, sellado con la
   clave vieja, ya no se puede abrir: se quita. */
/* 21-10: pasar a la cuenta lo que una persona hizo en papel o en PDF, para
   que siga en la cuenta con todo guardado. Solo el Mac, y sellado a la
   clave del paciente (el portal no ve nada): `borrador` = {campos,
   guardado} y cada entrada de un registro = {fecha, fila, guardado}. Busca
   la herramienta por su id en la cuenta de esa persona; si no la tiene,
   contesta `no_asignada` y el Mac la asigna primero. */
case 'precargar': {
    if (!adr_es_el_mac($ADR)) adr_json(['error' => 'no'], 403);
    $cod = (string)($in['cod'] ?? '');
    $hid = (string)($in['herramienta'] ?? '');
    $q = $db->prepare("SELECT t.*, p.publica_v AS pv FROM tareas t JOIN pacientes p ON p.cod = t.cod
                       WHERE t.cod = ? AND t.tipo = 'herramienta' AND json_extract(t.plantilla, '$.id') = ?
                         AND (t.hecho IS NULL OR t.hecho <> 'retirada')
                       ORDER BY t.id DESC LIMIT 1");
    $q->execute([$cod, $hid]);
    $t = $q->fetch();
    if (!$t) adr_json(['error' => 'no_asignada'], 404);
    if ((int)($in['para_v'] ?? -1) !== (int)$t['pv']) adr_json(['error' => 'clave caducada'], 409);
    $modo = adr_modo_fila($t);
    if ($modo === 'una' && $t['hecho'] !== null) adr_json(['error' => 'esa ya la había entregado'], 409);
    $bor = isset($in['borrador']) ? adr_deb64($in['borrador']) : null;
    if (isset($in['borrador']) && (!$bor || strlen($bor) > 512 * 1024)) adr_json(['error' => 'borrador no válido'], 400);
    $ents = (array)($in['entradas'] ?? []);
    if ($ents && $modo !== 'registro') adr_json(['error' => 'esa herramienta no es un registro'], 400);
    $hoy = adr_hoy();
    $ahora = adr_ahora();
    $db->beginTransaction();
    $n = 0;
    foreach ($ents as $e) {
        $uid = (string)($e['uid'] ?? '');
        $fecha = (string)($e['fecha'] ?? '');
        $c = adr_deb64($e['cifrado'] ?? null);
        if (!preg_match('/^[A-Za-z0-9_-]{8,40}$/', $uid) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $fecha)
            || $fecha > $hoy || !$c || strlen($c) > 256 * 1024) {
            $db->rollBack();
            adr_json(['error' => 'entrada no válida: ' . $fecha], 400);
        }
        $db->prepare('INSERT INTO entradas (cod, tarea, uid, fecha, cifrado, para_v, creado, modificado)
                      VALUES (?,?,?,?,?,?,?,?)
                      ON CONFLICT(tarea, uid) DO UPDATE SET fecha = excluded.fecha, cifrado = excluded.cifrado,
                        para_v = excluded.para_v, modificado = excluded.modificado, borrada = 0')
           ->execute([$cod, (int)$t['id'], $uid, $fecha, $c, (int)$t['pv'], $ahora, $ahora]);
        $n++;
    }
    if ($bor) {
        $db->prepare('UPDATE tareas SET borrador = ?, borrador_v = ? WHERE id = ?')
           ->execute([$bor, (int)$t['pv'], (int)$t['id']]);
    }
    if ($modo !== 'una' && ($bor || $n)) {
        $db->prepare('UPDATE tareas SET actualizado = ?, hecho = COALESCE(hecho, ?) WHERE id = ?')
           ->execute([$ahora, $ahora, (int)$t['id']]);
    }
    $db->commit();
    adr_json(['ok' => true, 'tarea' => (int)$t['id'], 'modo' => $modo, 'entradas' => $n, 'borrador' => (bool)$bor]);
}

case 'resellar_tarea': {
    if (!adr_es_el_mac($ADR)) adr_json(['error' => 'no'], 403);
    $cif = isset($in['cifrado']) ? adr_deb64($in['cifrado']) : null;
    if (isset($in['cifrado']) && (!$cif || strlen($cif) > 1024 * 1024)) adr_json(['error' => 'sobre no válido'], 400);
    /* 17-10: un documento vivo o un registro también, aunque ya esté
       empezado; y con `borrador` (lo que tenía escrito, sellado a la
       clave nueva) para que no lo pierda. */
    $q = $db->prepare("SELECT t.*, p.publica_v AS pv FROM tareas t JOIN pacientes p ON p.cod = t.cod
                       WHERE t.id = ? AND t.tipo = 'herramienta' AND (t.hecho IS NULL OR t.hecho <> 'retirada')");
    $q->execute([(int)($in['id'] ?? 0)]);
    $f = $q->fetch();
    if (!$f || ($f['hecho'] !== null && adr_modo_fila($f) === 'una')) adr_json(['error' => 'no existe o ya está hecha'], 404);
    if ((int)($in['para_v'] ?? -1) !== (int)$f['pv']) adr_json(['error' => 'clave caducada'], 409);
    if (!$cif && $f['cifrado'] !== null) adr_json(['error' => 'falta la definición sellada'], 400);
    $bor = isset($in['borrador']) ? adr_deb64($in['borrador']) : null;
    $db->prepare('UPDATE tareas SET cifrado = COALESCE(?, cifrado), para_v = ?, borrador = ?, borrador_v = ? WHERE id = ?')
       ->execute([$cif, (int)$in['para_v'], $bor, $bor ? (int)$in['para_v'] : null, (int)$in['id']]);
    adr_json(['ok' => true]);
}

/* El Mac ha mandado SU aviso a esta cuenta: que el portal lo cuente para
   no mandar otro «tienes algo» en las próximas 2 horas. */
case 'aviso_enviado': {
    if (!adr_es_el_mac($ADR)) adr_json(['error' => 'no'], 403);
    $q = $db->prepare('UPDATE pacientes SET ultimo_aviso = ? WHERE cod = ?');
    $q->execute([adr_ahora(), (string)($in['cod'] ?? '')]);
    adr_json(['ok' => (bool)$q->rowCount()]);
}

/* Corregir la hora de una cita de pago (si Cal.com no avisó del cambio). */
/* El Mac ya ha mandado el recordatorio de la víspera de esta cita: que el
   portal no mande otro. */
case 'vispera_enviada': {
    if (!adr_es_el_mac($ADR)) adr_json(['error' => 'no'], 403);
    require_once __DIR__ . '/lib/pagos.php';
    adr_pagos_tabla($db);
    $q = $db->prepare("UPDATE citas SET vispera = COALESCE(vispera, ?) WHERE uid = ?");
    $q->execute(['mac:' . date('c'), (string)($in['uid'] ?? '')]);
    adr_json(['ok' => true, 'marcadas' => $q->rowCount()]);
}

case 'mover_pago': {
    if (!adr_es_el_mac($ADR)) adr_json(['error' => 'no'], 403);
    require_once __DIR__ . '/lib/pagos.php';
    adr_pagos_tabla($db);
    $inicio = (string)($in['inicio'] ?? '');
    if ($inicio === '' || strtotime($inicio) === false) adr_json(['error' => 'falta la hora nueva'], 400);
    /* 10-12: con `cal_uid` (la reserva de Cal.com de la cita nueva), la
       fila queda unida a esa reserva: si la cambian de hora o la cancelan
       en Cal.com, le pasa a esta fila. Y su fin, a la hora nueva. */
    $ini = adr_inicio_madrid($inicio);
    $cu = trim((string)($in['cal_uid'] ?? ''));
    $q = $db->prepare('UPDATE citas SET inicio = ?, fin = ?, cal_uid = COALESCE(?, cal_uid), avisar_desde = NULL WHERE uid = ?');
    $q->execute([$ini, adr_cita_fin(['inicio' => $ini]), $cu !== '' ? $cu : null, (string)($in['uid'] ?? '')]);
    adr_json(['ok' => (bool)$q->rowCount(), 'movidas' => $q->rowCount()]);
}

/* Enlace personal para entrar a firmar (10-12, nota del 20-11). Solo para
   cuentas YA activadas (las otras tienen su enlace de `alta`). No salta la
   contraseña, y no puede: la llave privada se abre con ella en su
   navegador, y sin llave no se lee ni se firma el consentimiento sellado.
   Lo que hace: abre la pantalla de entrada diciendo para qué es y, al
   entrar con ESA cuenta, va directo a la firma (o a la cuenta, si ya
   firmó). Un solo uso, 7 días; al pedir otro, el anterior deja de valer.
   El servidor guarda solo el hash del enlace. */
case 'acceso': {
    if (!adr_es_el_mac($ADR)) adr_json(['error' => 'no'], 403);
    $cod = (string)($in['cod'] ?? '');
    $ir = (string)($in['ir'] ?? 'consentimiento');
    if (!in_array($ir, ['consentimiento', 'cuenta'], true)) adr_json(['error' => 'ir: «consentimiento» o «cuenta»'], 400);
    if ($ir === 'consentimiento' && adr_ci_pausa($db)['activa']) adr_json(['error' => 'consentimiento en pausa', 'pausa' => true], 409);
    $q = $db->prepare('SELECT activado FROM pacientes WHERE cod = ?');
    $q->execute([$cod]);
    $p = $q->fetch();
    if (!$p) adr_json(['error' => 'no existe esa cuenta'], 404);
    if ($p['activado'] === null) adr_json(['error' => 'esa cuenta no está activada: para ella está su enlace de activación (alta)'], 409);
    $db->exec('CREATE TABLE IF NOT EXISTS enlaces_acceso (hash TEXT PRIMARY KEY, cod TEXT NOT NULL, ir TEXT NOT NULL,
               creado TEXT NOT NULL, caduca TEXT NOT NULL, usado TEXT)');
    $db->prepare('DELETE FROM enlaces_acceso WHERE cod = ? OR caduca < ?')->execute([$cod, date('c', time() - 30 * 86400)]);
    $t = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
    $caduca = date('c', time() + 7 * 86400);
    $db->prepare('INSERT INTO enlaces_acceso (hash, cod, ir, creado, caduca) VALUES (?,?,?,?,?)')
       ->execute([hash('sha256', $t), $cod, $ir, adr_ahora(), $caduca]);
    adr_json(['enlace' => rtrim($ADR['sitio'], '/') . '/?acceso=' . $t, 'caduca' => $caduca, 'ir' => $ir]);
}

/* 10-12: los últimos fallos internos (con su `ref`), para que el Mac
   pueda ver qué pasó sin entrar en Hostinger. Sin datos de pacientes. */
case 'fallos': {
    if (!adr_es_el_mac($ADR)) adr_json(['error' => 'no'], 403);
    $db->exec('CREATE TABLE IF NOT EXISTS fallos (id INTEGER PRIMARY KEY, ref TEXT, cuando TEXT, accion TEXT, tipo TEXT, detalle TEXT, donde TEXT)');
    $r = trim((string)($in['ref'] ?? ''));
    $q = $r !== '' ? $db->prepare('SELECT ref, cuando, accion, tipo, detalle, donde FROM fallos WHERE ref = ?')
                   : $db->prepare('SELECT ref, cuando, accion, tipo, detalle, donde FROM fallos ORDER BY id DESC LIMIT 50');
    $q->execute($r !== '' ? [$r] : []);
    adr_json(['fallos' => $q->fetchAll()]);
}

/* 19-12: el contador del embudo (ver cal_webhook), para el informe semanal
   del Mac. Solo recuentos. `desde` (AAAA-Www) opcional. */
case 'embudo': {
    if (!adr_es_el_mac($ADR)) adr_json(['error' => 'no'], 403);
    $db->exec('CREATE TABLE IF NOT EXISTS embudo (semana TEXT NOT NULL, evento TEXT NOT NULL, slug TEXT NOT NULL,
               utm_source TEXT NOT NULL, utm_medium TEXT NOT NULL, utm_content TEXT NOT NULL, n INTEGER NOT NULL,
               PRIMARY KEY (semana, evento, slug, utm_source, utm_medium, utm_content))');
    $q = $db->prepare('SELECT * FROM embudo WHERE semana >= ? ORDER BY semana, evento, slug, n DESC');
    $q->execute([(string)($in['desde'] ?? '')]);
    adr_json(['semana_es' => 'la semana ISO en que llegó el aviso de Cal.com (hora de Madrid), no la de la cita',
              'filas' => array_map(fn($r) => array_merge($r, ['n' => (int)$r['n']]), $q->fetchAll())]);
}

/* Lo que ha llegado de Cal.com (para entender un desajuste). */
case 'eventos_cal': {
    if (!adr_es_el_mac($ADR)) adr_json(['error' => 'no'], 403);
    $db->exec('CREATE TABLE IF NOT EXISTS cal_eventos (id INTEGER PRIMARY KEY, llegado TEXT, evento TEXT, slug TEXT,
               uid TEXT, uid_anterior TEXT, inicio TEXT, inicio_anterior TEXT)');
    $u = (string)($in['uid'] ?? '');
    $q = $u !== '' ? $db->prepare('SELECT * FROM cal_eventos WHERE uid = ? OR uid_anterior = ? ORDER BY id DESC LIMIT 50')
                   : $db->prepare('SELECT * FROM cal_eventos ORDER BY id DESC LIMIT 100');
    $q->execute($u !== '' ? [$u, $u] : []);
    adr_json(['eventos' => $q->fetchAll()]);
}

/* Anular una cita de pago (Adrián la quita: no se cobra). */
case 'anular_pago': {
    if (!adr_es_el_mac($ADR)) adr_json(['error' => 'no'], 403);
    require_once __DIR__ . '/lib/pagos.php';
    adr_pagos_tabla($db);
    /* 10-12: `anulada_por = 'mac'` («no se cobra»): su enlace dirá «No
       tienes que pagar esta sesión», no «se canceló». Y su correo de pago,
       si aún no había salido, ya no sale. */
    $q = $db->prepare("UPDATE citas SET estado = 'cancelada', anulada_por = 'mac', avisar_desde = NULL WHERE uid = ? AND pagado_en IS NULL");
    $q->execute([(string)($in['uid'] ?? '')]);
    adr_json(['ok' => true, 'anuladas' => $q->rowCount()]);
}

/* Una sesión pagada que pasa a la siguiente (10-12, nota del 24-11).
   {cod, uid_pago, hasta?}: el Mac la pone al marcar una falta como «no se
   cobra». Al reservar la siguiente (hasta `hasta`, AAAA-MM-DD), el pago la
   cubre: ni enlace ni «Falta el pago». Si ya había reservado y el correo
   aún no había salido, se aplica ahora. */
case 'credito': {
    if (!adr_es_el_mac($ADR)) adr_json(['error' => 'no'], 403);
    require_once __DIR__ . '/lib/pagos.php';
    adr_pagos_tabla($db);
    $cod = (string)($in['cod'] ?? '');
    $up = (string)($in['uid_pago'] ?? '');
    $hasta = $in['hasta'] ?? null;
    if ($hasta !== null && $hasta !== '') {
        $d = is_string($hasta) ? DateTimeImmutable::createFromFormat('!Y-m-d', $hasta) : false;
        if (!$d || $d->format('Y-m-d') !== $hasta) adr_json(['error' => 'hasta no válido: AAAA-MM-DD'], 400);
    } else $hasta = null;
    $q = $db->prepare('SELECT correo FROM pacientes WHERE cod = ?');
    $q->execute([$cod]);
    $correo = $q->fetch()['correo'] ?? null;
    if (!$correo) adr_json(['error' => 'no existe esa cuenta'], 404);
    $q = $db->prepare('SELECT * FROM citas WHERE uid = ?');
    $q->execute([$up]);
    $pago = $q->fetch();
    if (!$pago) adr_json(['error' => 'no existe ese cobro'], 404);
    if ($pago['pagado_en'] === null || (int)$pago['reembolsado'] === 1) adr_json(['error' => 'ese cobro no está pagado (o se devolvió)'], 409);
    if ($pago['cod'] !== null && $pago['cod'] !== $cod && strcasecmp((string)$pago['correo'], $correo) !== 0) {
        adr_json(['error' => 'ese cobro es de otra persona'], 409);
    }
    $db->prepare('INSERT OR REPLACE INTO creditos (cod, uid_pago, hasta, creado) VALUES (?,?,?,?)')->execute([$cod, $up, $hasta, date('c')]);
    /* ¿Ya ha reservado la siguiente en Cal.com y su correo de pago está
       aún en la espera de 15 minutos? Entonces se aplica ya. (Un cobro que
       el Mac creó a mano no: ese lo decide el Mac.) */
    $q = $db->prepare("SELECT * FROM citas WHERE (cod = ? OR correo = ?) AND estado = 'activa' AND pagado_en IS NULL AND avisado IS NULL
                       AND avisar_desde IS NOT NULL AND uid != ? AND inicio > ? ORDER BY inicio LIMIT 1");
    $q->execute([$cod, $correo, $up, date('c')]);
    $aplicado = null;
    if ($sig = $q->fetch()) { $r = adr_aplica_credito($db, $cod, $sig); $aplicado = $r ? ($sig['cal_uid'] ?: $sig['uid']) : null; }
    adr_json(['ok' => true, 'cod' => $cod, 'uid_pago' => $up, 'hasta' => $hasta, 'aplicado' => $aplicado]);
}

case 'credito_quitar': {
    if (!adr_es_el_mac($ADR)) adr_json(['error' => 'no'], 403);
    require_once __DIR__ . '/lib/pagos.php';
    adr_pagos_tabla($db);
    $q = $db->prepare('DELETE FROM creditos WHERE cod = ?');
    $q->execute([(string)($in['cod'] ?? '')]);
    adr_json(['ok' => true, 'quitado' => (bool)$q->rowCount()]);
}

/* El Mac: poner o ver la configuración de pagos. Las claves se guardan
   cifradas y nunca se devuelven: solo si están puestas. La clave de
   Stripe tiene que ser RESTRINGIDA (rk_…), nunca la secreta completa. */
case 'config_pagos': {
    if (!adr_es_el_mac($ADR)) adr_json(['error' => 'no'], 403);
    require_once __DIR__ . '/lib/pagos.php';
    adr_pagos_tabla($db);
    $cfg = adr_pagos_cfg($ADR) ?: ['importe' => 30];
    $nuevo = $cfg;
    foreach (['stripe_clave', 'stripe_webhook', 'cal_secreto', 'slug', 'precio'] as $k) {
        if (isset($in[$k]) && trim((string)$in[$k]) !== '') $nuevo[$k] = trim((string)$in[$k]);
    }
    if (isset($in['importe'])) $nuevo['importe'] = max(1, (int)$in['importe']);
    /* 10-12: los eventos de Cal.com que se cobran, con su importe desde el
       4-01-2027 ({"slug": 40, …}). `null` o {} los quita. */
    if (array_key_exists('eventos', $in)) {
        $evs = $in['eventos'] ?? [];
        if (!is_array($evs)) adr_json(['error' => 'eventos: un objeto {slug: importe}'], 400);
        $limpio = [];
        foreach ($evs as $sl => $im) {
            if (!is_string($sl) || !preg_match('/^[A-Za-z0-9_-]{1,80}$/', $sl) || !is_numeric($im) || (int)$im < 1 || (int)$im > 500) {
                adr_json(['error' => 'eventos: cada slug (letras, números, - y _) con un importe en euros de 1 a 500'], 400);
            }
            $limpio[$sl] = (int)$im;
        }
        if ($limpio) $nuevo['eventos'] = $limpio; else unset($nuevo['eventos']);
    }
    /* 19-12: qué eventos son de pareja, además de ADR_EVENTO_PAREJA
       (["slug", …]; [] los quita). Tienen que estar también en `eventos`. */
    if (array_key_exists('pareja', $in)) {
        $pa = $in['pareja'] ?? [];
        if (!is_array($pa) || array_filter($pa, fn($x) => !is_string($x) || !preg_match('/^[A-Za-z0-9_-]{1,80}$/', $x))) {
            adr_json(['error' => 'pareja: una lista de slugs (letras, números, - y _)'], 400);
        }
        if ($pa) $nuevo['pareja'] = array_values(array_unique($pa)); else unset($nuevo['pareja']);
    }
    if (!empty($in['stripe_clave'])) {
        if (!preg_match('/^rk_(test|live)_[A-Za-z0-9]+$/', $nuevo['stripe_clave'])) {
            adr_json(['error' => 'la clave de Stripe tiene que ser una clave RESTRINGIDA (empieza por rk_test_ o rk_live_), nunca la secreta completa'], 400);
        }
    }
    if (!empty($in['stripe_webhook']) && !str_starts_with($nuevo['stripe_webhook'], 'whsec_')) {
        adr_json(['error' => 'el secreto del webhook de Stripe empieza por whsec_'], 400);
    }
    /* Clave nueva (sobre todo, de prueba a real): lo que se creó con la
       anterior no existe con la nueva. Fuera el precio y los clientes de
       Stripe guardados y las sesiones de pago abiertas (un enlace viejo
       llevaría a la página de pago de prueba). Y al pasar de prueba a
       real, lo «pagado» en prueba no es dinero: esas citas quedan como
       'prueba' y desaparecen de Cobros y de la cuenta del paciente. */
    $antes = (string)($cfg['stripe_clave'] ?? '');
    if (!empty($in['stripe_clave']) && $nuevo['stripe_clave'] !== $antes) {
        unset($nuevo['precio']);
        $db->exec('UPDATE citas SET cliente = NULL');
        $db->exec('UPDATE citas SET checkout_id = NULL, checkout_url = NULL, checkout_caduca = NULL WHERE pagado_en IS NULL');
        if (str_contains($antes, '_test_') && str_contains($nuevo['stripe_clave'], '_live_')) {
            $db->exec("UPDATE citas SET estado = 'prueba' WHERE pagado_en IS NOT NULL");
            adr_apunta($db, 'mac', 'pagos: de prueba a real');
        }
    }
    if ($nuevo !== $cfg) {
        adr_pagos_guarda($ADR, $nuevo);
        // Que la caché estática no devuelva la de antes en esta misma petición.
        $cfg = $nuevo;
    }
    $prueba = null;
    if (!empty($in['stripe_clave']) || !empty($in['probar'])) {
        // Se comprueba la clave contra Stripe, permiso por permiso (sin crear nada).
        require_once __DIR__ . '/lib/pagos.php';
        $perm = adr_stripe_permisos($ADR);
        $prueba = ['ok' => $perm['clave_valida'] && !$perm['faltan'] && !$perm['detalle'],
                   'clave_valida' => $perm['clave_valida'], 'faltan' => $perm['faltan'],
                   'detalle' => !$perm['clave_valida'] ? $perm['detalle']
                       : ($perm['faltan'] ? 'a la clave le faltan permisos: ' . implode(', ', $perm['faltan']) : $perm['detalle'])];
    }
    if (!empty($nuevo['stripe_clave'])) {
        /* Con Stripe, fuera los datos bancarios que se publicaban a cada cuenta. */
        $db->exec("DELETE FROM sobres WHERE clase = 'pago'");
    }
    $precio_err = null;
    if ($prueba && $prueba['clave_valida'] && !array_intersect(['Products (Escritura)', 'Prices (Escritura)'], $prueba['faltan']) && empty($cfg['precio'])) {
        /* El producto y el precio los crea el servidor (lookup_key «sesion_individual»). */
        [$pid, $precio_err] = adr_stripe_precio($ADR, (int)($cfg['importe'] ?? 30));
        if ($pid) { $cfg['precio'] = $pid; adr_pagos_guarda($ADR, $cfg); }
    }
    $base = rtrim($ADR['sitio'], '/');
    adr_json(['ok' => true, 'configurado' => !empty($cfg['stripe_clave']),
              'modo' => str_contains((string)($cfg['stripe_clave'] ?? ''), '_test_') ? 'prueba' : (!empty($cfg['stripe_clave']) ? 'real' : null),
              'slug' => $cfg['slug'] ?? null, 'importe' => (int)($cfg['importe'] ?? 30), 'precio' => $cfg['precio'] ?? null,
              'eventos' => (object)adr_eventos($cfg), 'eventos_defecto' => (object)ADR_EVENTOS_DEFECTO, 'pareja' => adr_eventos_pareja($cfg), 'cambio_precio' => ADR_PRECIO_CAMBIO,
              'tiene' => ['stripe_clave' => !empty($cfg['stripe_clave']), 'stripe_webhook' => !empty($cfg['stripe_webhook']),
                          'cal_secreto' => !empty($cfg['cal_secreto'])],
              'webhooks' => ['cal' => $base . '/api.php?a=cal_webhook', 'stripe' => $base . '/api.php?a=stripe_webhook'],
              'prueba_clave' => $prueba, 'precio_error' => $precio_err,
              'ultimo_error' => (function () use ($db) { $e = $db->query("SELECT valor FROM ajustes WHERE clave = 'pagos_ultimo_error'")->fetch();
                                                          return $e ? json_decode($e['valor'], true) : null; })()]);
}

case 'estado_correo': {
    if (!adr_es_el_mac($ADR)) adr_json(['error' => 'no'], 403);
    require_once __DIR__ . '/lib/correo.php';
    $ok = adr_correo_lee($ADR, 'correo_ultimo_ok');
    $er = adr_correo_lee($ADR, 'correo_ultimo_error');
    $c = $db->query("SELECT COUNT(*) n, MIN(creado) m FROM correos_cola WHERE enviado IS NULL")->fetch();
    $tiene_mac = (bool)$db->query("SELECT 1 FROM ajustes WHERE clave = 'mac_publica'")->fetch();
    $google = adr_google_cred($ADR);
    /* Con Google, el portal manda al momento y la cola es solo el plan B
       (lo que Gmail no aceptó). Funciona si el último intento salió bien
       y no hay nada atascado en la cola. Sin Google, como antes: la cola
       la vacía el Mac cada 5 minutos. */
    $atascada = (int)$c['n'] > 0 && strtotime($c['m']) < time() - 1800;
    $cuando = fn($x) => (float)($x['ts'] ?? strtotime($x['fecha'] ?? '') ?: 0);
    $ultimo_falla = $er && (!$ok || $cuando($er) > $cuando($ok));
    adr_json(['ok' => true, 'modo' => $google ? 'google' : 'cola', 'envia_el_portal' => (bool)$google,
              'remite' => $google['remite'] ?? null,
              'configurado' => $google ? true : $tiene_mac,
              'operativo' => $google ? (!$ultimo_falla && !$atascada) : ($tiene_mac && !$atascada),
              'cola' => ['pendientes' => (int)$c['n'], 'mas_antiguo' => $c['m']],
              'ultimo_ok' => $ok, 'ultimo_error' => $er]);
}

/* El Mac le da al portal la credencial de Google de hola@ (solo
   gmail.send) para que «he olvidado mi contraseña» y los avisos salgan al
   momento, sin depender de que el Mac esté encendido. Se comprueba
   pidiendo un token antes de guardarla, y se guarda cifrada.
   {client_id, client_secret, refresh_token, remite} o {quitar: true}. */
case 'correo_google': {
    if (!adr_es_el_mac($ADR)) adr_json(['error' => 'no'], 403);
    require_once __DIR__ . '/lib/correo.php';
    if (!empty($in['quitar'])) {
        adr_google_guarda($ADR, null);
        adr_apunta($db, 'mac', 'correo_google_quitado');
        adr_json(['ok' => true, 'modo' => 'cola']);
    }
    $cred = ['client_id' => (string)($in['client_id'] ?? ''), 'client_secret' => (string)($in['client_secret'] ?? ''),
             'refresh_token' => (string)($in['refresh_token'] ?? ''),
             'remite' => adr_correo_normal((string)($in['remite'] ?? ($ADR['remite'] ?? 'hola@adricamente.com')))];
    if (!$cred['client_id'] || !$cred['refresh_token'] || !filter_var($cred['remite'], FILTER_VALIDATE_EMAIL)) {
        adr_json(['error' => 'faltan client_id, refresh_token o remite'], 400);
    }
    if (!function_exists('openssl_encrypt')) adr_json(['error' => 'el PHP del servidor no tiene openssl: no puedo guardarla cifrada'], 500);
    $t = adr_google_token($ADR, $cred, true);
    if (empty($t['token'])) {
        adr_json(['error' => ($t['codigo'] ?? 0) === 0
                      ? 'el servidor no ha podido conectar con Google (' . ($t['detalle'] ?? '') . ')'
                      : 'Google no ha aceptado la credencial', 'detalle' => $t], ($t['codigo'] ?? 0) === 0 ? 502 : 400);
    }
    adr_google_guarda($ADR, $cred);
    adr_apunta($db, 'mac', 'correo_google_puesto');
    adr_json(['ok' => true, 'modo' => 'google', 'remite' => $cred['remite']]);
}

/* Un correo de prueba, para comprobar de verdad que sale (con su id de
   Gmail). Solo el Mac, y a la dirección que diga. */
case 'probar_correo': {
    if (!adr_es_el_mac($ADR)) adr_json(['error' => 'no'], 403);
    require_once __DIR__ . '/lib/correo.php';
    $a = adr_correo_normal((string)($in['a'] ?? ''));
    if (!filter_var($a, FILTER_VALIDATE_EMAIL)) adr_json(['error' => 'correo no válido'], 400);
    if (adr_via($ADR) !== 'google') adr_json(['error' => 'el portal no tiene Google configurado', 'modo' => adr_via($ADR)], 409);
    $r = adr_google_envia($ADR, $a, 'Prueba del portal de adricamente',
        "Esto es una prueba: si lo lees, los correos del portal salen bien.\n",
        adr_correo_marco('Prueba del portal', adr_correo_t('Correo de prueba')
            . adr_correo_p('Esto es una prueba: si lo lees, los correos del portal salen bien.'), 'Los correos del portal salen bien.', true));
    adr_correo_apunta($ADR, $r, (int)($r['codigo'] ?? 0), (string)($r['detalle'] ?? ''));
    adr_json($r, $r['enviado'] ? 200 : 502);
}

case 'estado': {
    if (!adr_es_el_mac($ADR)) adr_json(['error' => 'no'], 403);
    require_once __DIR__ . '/lib/correo.php';
    adr_json(['ok' => true,
              'correo' => adr_via($ADR),
              /* Lo que el portal necesita del PHP del alojamiento, para que
                 un fallo se vea aquí y no como un 500. */
              'extensiones' => ['sodium' => function_exists('sodium_crypto_box_seal'),
                                'openssl' => function_exists('openssl_encrypt'),
                                'curl' => function_exists('curl_init'),
                                'allow_url_fopen' => (bool)ini_get('allow_url_fopen')],
              'remite' => $ADR['remite'] ?? null,
              'php' => PHP_VERSION,
              'pacientes' => (int)$db->query("SELECT COUNT(*) FROM pacientes WHERE cod <> 'hoja'")->fetchColumn(),
              'activados' => (int)$db->query("SELECT COUNT(*) FROM pacientes WHERE activado IS NOT NULL AND cod <> 'hoja'")->fetchColumn()]);
}

/* 25-10: qué versión del portal está publicada, sin ningún dato. Sirve
   para comprobar desde fuera que un parche ha llegado (el 21-10 el Mac
   llamó a `precargar` y no sabíamos si el servidor ya la tenía). */
case 'version':
    adr_json(['version' => ADR_VERSION, 'acciones' => ADR_ACCIONES_NUEVAS]);

default:
    /* Una acción que no existe se distingue de un «no» de permisos. */
    adr_json(['error' => 'accion_desconocida', 'accion' => substr((string)$a, 0, 40)], 404);
}
