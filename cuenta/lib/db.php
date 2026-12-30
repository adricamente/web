<?php
/* ===================================================================
   La base de datos. SQLite, un fichero, fuera de la carpeta pública.
   -------------------------------------------------------------------
   SQLite y no MySQL por una razón concreta: aquí hay cinco pacientes,
   no cinco mil, y un fichero se copia, se cifra y se lleva a otro
   sitio con `cp`. Una base de datos que no sabes respaldar no está
   respaldada. Si algún día esto crece, el cambio es de una clase.

   Lo que hay dentro, y lo que NO hay dentro:

     pacientes   correo, sal, la privada ENVUELTA, el verificador de
                 la contraseña y la clave pública del navegador.
                 Ni un dato clínico.
     sobres      bloques cifrados que el servidor no puede abrir, en
                 las dos direcciones.
     fichas      papeles de un solo uso: activar cuenta, recuperar
                 contraseña. Guardados por su huella, no enteros.
     intentos    el freno, para que nadie pruebe contraseñas a mansalva.

   No hay tabla de respuestas, ni de puntuaciones, ni de sesiones
   clínicas. Eso vive en el Mac y no sube nunca.
   =================================================================== */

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


function adr_db(array $ADR): PDO {
    static $pdo = null;
    if ($pdo !== null) return $pdo;

    $ruta = $ADR['datos'];
    $dir = dirname($ruta);
    if (!is_dir($dir)) @mkdir($dir, 0700, true);

    $pdo = new PDO('sqlite:' . $ruta, null, null, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
    @chmod($ruta, 0600);

    /* WAL para que una lectura no bloquee una escritura, y claves
       foráneas de verdad, que SQLite no activa por su cuenta. */
    $pdo->exec('PRAGMA journal_mode = WAL');
    $pdo->exec('PRAGMA foreign_keys = ON');
    /* 10-12 (nota de Offline del 27-11): 4 segundos se quedaban cortos
       cuando la recogida del Mac escribe mucho a la vez («database is
       locked» → 500 en `publicar`). El Mac espera 25. */
    $pdo->exec('PRAGMA busy_timeout = 15000');

    $pdo->exec('
      CREATE TABLE IF NOT EXISTS pacientes (
        cod         TEXT PRIMARY KEY,
        correo      TEXT NOT NULL UNIQUE,
        sal         BLOB,
        envuelta    BLOB,
        verificador TEXT,
        publica     BLOB,
        publica_v   INTEGER NOT NULL DEFAULT 0,
        alta        TEXT NOT NULL,
        activado    TEXT,
        ultimo      TEXT
      )');

    /* direccion: 1 = del paciente al Mac, 2 = del Mac al paciente.
       `recogido` lo marca el Mac cuando se lo ha llevado; no se borra
       en el acto para que un fallo de red no pierda un cuestionario. */
    $pdo->exec('
      CREATE TABLE IF NOT EXISTS sobres (
        id         INTEGER PRIMARY KEY AUTOINCREMENT,
        cod        TEXT NOT NULL REFERENCES pacientes(cod),
        direccion  INTEGER NOT NULL,
        titulo     TEXT,
        cifrado    BLOB NOT NULL,
        para_v     INTEGER NOT NULL DEFAULT 0,
        creado     TEXT NOT NULL,
        recogido   TEXT
      )');
    $pdo->exec('CREATE INDEX IF NOT EXISTS i_sobres ON sobres(cod, direccion, recogido)');

    /* `clase` separa lo que el paciente ve en sitios distintos:

         sesion      la hoja de «lo que nos llevamos» de cada sesión
         documento   consentimiento, material, cosas que se guardan
         ejercicio   lo que ha entregado él
         conocido    su respuesta a «¿Cómo me conociste?» (03-11): no
                     es clínica y NO sale por `recoger`, que la mandaría
                     a la historia; el Mac la pide con `conocidos`

       Va en claro, y es lo ÚNICO que el servidor sabe de un sobre
       además de su tamaño. No es contenido clínico: es en qué estante
       lo pone. Sin esto todo cae en una lista sola y la persona tiene
       que leer doce títulos para encontrar el consentimiento. */
    foreach (['clase' => "TEXT NOT NULL DEFAULT 'documento'"] as $col => $tipo) {
        $hay = false;
        foreach ($pdo->query('PRAGMA table_info(sobres)')->fetchAll() as $c) {
            if ($c['name'] === $col) { $hay = true; break; }
        }
        if (!$hay) $pdo->exec("ALTER TABLE sobres ADD COLUMN $col $tipo");
    }

    /* Las tareas: lo que el paciente tiene PENDIENTE de hacer.
       -------------------------------------------------------------
       La plantilla —los ítems del cuestionario, las opciones y cuál es
       el ítem de riesgo— se guarda EN CLARO, y es correcto: el PHQ-9
       es el mismo para todo el mundo y está publicado. Lo que va
       sellado son las RESPUESTAS, que es lo único que dice algo de
       alguien.

       Confundir las dos cosas llevaría a cifrar la plantilla, que no
       protege nada, y a sentirse a salvo por ello. */
    $pdo->exec('
      CREATE TABLE IF NOT EXISTS tareas (
        id        INTEGER PRIMARY KEY AUTOINCREMENT,
        cod       TEXT NOT NULL REFERENCES pacientes(cod),
        titulo    TEXT NOT NULL,
        plantilla TEXT NOT NULL,
        creado    TEXT NOT NULL,
        caduca    TEXT,
        hecho     TEXT
      )');
    $pdo->exec('CREATE INDEX IF NOT EXISTS i_tareas ON tareas(cod, hecho)');

    /* --- Lo que se fue añadiendo después ---------------------------
       Columnas nuevas sobre tablas que ya tienen datos. Se añaden una a
       una comprobando si están, que es la forma de que actualizar el
       portal no sea nunca «borra la base de datos y empieza». */
    $columnas = [
        'sobres' => [
            /* Cuándo lo firmó el paciente. El servidor no sabe QUÉ
               firmó —va cifrado— pero sí que lo firmó y cuándo, que es
               justo lo que un consentimiento necesita poder demostrar. */
            'requiere_firma' => 'INTEGER NOT NULL DEFAULT 0',
            'firmado'        => 'TEXT',
            /* La copia firmada que se queda el paciente: un sobre sellado
               por SU navegador a SU clave, con el texto y la firma. Apunta
               al documento del que es copia. */
            'copia_de'       => 'INTEGER',
            /* 14-10: con qué formulario se firmó (1 = solo el nombre;
               2 = consentimiento con los datos de identificación, que van
               sellados al Mac) y la huella SHA-256 del texto firmado,
               que no dice nada del contenido. */
            'firma_v'        => 'INTEGER',
            'firma_huella'   => 'TEXT',
        ],
        'tareas' => [
            /* cuestionario | deber. El cuestionario lleva su plantilla
               en claro (el PHQ-9 es público). El deber lleva su texto
               CIFRADO: «registra tres domingos seguidos qué hiciste»
               sí dice algo de alguien. */
            'tipo'    => "TEXT NOT NULL DEFAULT 'cuestionario'",
            'cifrado' => 'BLOB',
            'para_v'  => 'INTEGER NOT NULL DEFAULT 0',
            /* De dónde salió: 'programada' si la materializó una
               recurrencia. Solo a ésas se les manda el recordatorio de
               las 48 horas: un CORE-10 de antes de la sesión que no se
               hizo a tiempo no se recuerda después. */
            'origen'    => 'TEXT',
            /* Cuándo se le recordó. Uno solo por tarea, nunca dos. */
            'recordada' => 'TEXT',
            /* Lo rellenado a medias de una herramienta, sellado a la
               clave del paciente (17-10), y con qué versión de clave. */
            'borrador'   => 'BLOB',
            'borrador_v' => 'INTEGER',
            /* 17-10, tarde: cómo se usa una herramienta.
                 una      → se rellena y se envía una vez (como siempre);
                 vivo     → un documento que se edita siempre (el plan de
                            seguridad): `borrador` es lo que tiene ahora;
                 registro → entradas sueltas (la tarjeta diaria), en
                            `entradas`. NULL = la de siempre según su id. */
            'modo'        => 'TEXT',
            'actualizado' => 'TEXT',
            /* 11-11: «Ya no la usa» (`archivar`, desde la consola). Una
               tarea archivada sale de la cuenta igual que una quitada
               (hecho = 'retirada', así que ninguna consulta de la cuenta
               ni del Mac la vuelve a ver), pero NO se borra nada: sus
               apuntes y lo que tenía escrito siguen en la fila, y en el
               Mac, que tiene su copia de cada uno. Se distingue de
               «quitada por error» por `archivada` (cuándo), y en
               `archivada_hecho` queda el `hecho` que tenía, para poder
               deshacerlo sin perder si estaba empezada. */
            'archivada'       => 'TEXT',
            'archivada_hecho' => 'TEXT',
            /* 11-11, noche: cuándo cambió Adrián la nota de una herramienta
               (`asignar` con `sustituye`). Una fecha, como `creado`: sirve
               para que una diaria que llevaba meses sin usarse vuelva a ser
               «de ahora» cuando él la cambia (ver inactiva() en index.php).
               No dice nada de lo que pone. */
            'cambiada'        => 'TEXT',
            /* 01-12 (Offline, decisión de Adrián): para qué objetivo es y
               cómo se usa.
                 objetivo → el id del objetivo («o4»), el mismo que va en
                            claro en la valoración de objetivos. El TÍTULO
                            del objetivo no está aquí: va sellado en «Mis
                            objetivos» y lo pone el navegador.
                 rol      → 'practica' (lo de esta semana) o 'consulta'
                            (para tener a mano). NULL = como antes: lo
                            decide el catálogo.
                 hasta    → solo en 'practica': el día de la sesión en que
                            se revisa (AAAA-MM-DD). Pasado ese día deja de
                            contar y la cuenta la enseña en «De semanas
                            anteriores», con lo escrito intacto.
               Ninguno dice nada de lo que pone: un id, una palabra y una
               fecha que el servidor ya tenía (la de la cita). */
            'objetivo'        => 'TEXT',
            'rol'             => 'TEXT',
            'hasta'           => 'TEXT',
            /* 19-12 (nota de Offline del 17-12): huella (crc32b) del
               `borrador` del que ya se le ha mandado copia al Mac. Si no
               coincide con la del borrador de ahora, la cuenta le manda una
               copia la próxima vez que se abra. No dice nada de lo escrito. */
            'borrador_mac'    => 'TEXT',
            /* 29-12: cuándo empezó un cuestionario que está a medias. A los
               ADR_DIAS_A_MEDIAS días, el borrador se borra. */
            'borrador_desde'  => 'TEXT',
        ],
        'pacientes' => [
            /* Cuándo se le avisó por última vez de que tiene algo
               pendiente. Sirve para no mandarle cuatro correos seguidos
               cuando se le asignan cuatro cosas en un minuto. */
            'ultimo_aviso' => 'TEXT',
            /* 29-12: desde cuándo valen sus sesiones (segundos). Se pone al
               cambiar o restablecer la contraseña; ver adr_sesion(). */
            'sesion_desde' => 'INTEGER',
            /* 30-12: su libreta («Para mi próxima sesión» y «Lo que me
               llevo»). Un solo bloque sellado a SU clave: ni el servidor ni
               Adrián la leen, y el Mac no la recibe. Aquí solo se ve su
               tamaño, redondeado, y cuántas veces se ha guardado (rev). */
            'libreta' => 'BLOB',
            'libreta_v' => 'INTEGER',
            'libreta_rev' => 'INTEGER',
            /* 30-12: tras la sesión y después del alta. Solo fechas y
               números: lo que contesta va en un mensaje sellado. */
            'sesion_opinada' => 'TEXT',      // inicio de la última sesión contestada o descartada
            'fin_terapia' => 'TEXT',         // AAAA-MM-DD, lo pone el Mac
            'seguimiento' => 'TEXT',         // si | no | null (sin contestar)
            'seguimiento_hecho' => 'INTEGER',   // último mes contestado o descartado: 1, 3, 6
            'seguimiento_avisado' => 'INTEGER',
            /* «portal-v1 2026-10-05T…»: la versión de la información de
               protección de datos que aceptó al activar, y cuándo. */
            'aviso_privacidad' => 'TEXT',
            /* 03-11: la tarjeta «¿Cómo me conociste?». Aquí solo hay
               CUÁNDO se cerró (contestada, «prefiero no decirlo» o el
               segundo «ahora no») y hasta qué día se aplazó. Lo que
               contesta va sellado al Mac en un sobre de clase
               «conocido»: el servidor no sabe qué ha marcado. */
            'conocido_cerrado' => 'TEXT',
            'conocido_luego'   => 'TEXT',
            /* 09-11: «¿Qué casi te frenó…?». Solo el DÍA en que la cerró
               (contestada o «Prefiero no decirlo»), para no volver a
               preguntar. Lo que contestó NO está unido a la cuenta: va a
               `frenos`, sin cod. Un día y no la hora: con la hora, el
               único freno que llegó a esa hora diría de quién es. */
            'freno_cerrado'    => 'TEXT',
            /* 03-11: el aviso «Tenla siempre a mano» (añadir la cuenta a
               la pantalla de inicio). En el servidor y no en el navegador
               porque en iPhone la app de la pantalla de inicio no comparte
               almacenamiento con Safari, y un aviso apagado en uno
               volvería a salir en el otro.
                 instalar_entradas  cuántas veces ha entrado desde que
                                    existe el aviso (empieza en 0 para
                                    todas, también las que ya existían);
                 instalar_estado    NULL = por enseñar; 'luego:N' = otra
                                    vez a partir de la entrada N; 'no' =
                                    no volver a mostrar; 'instalada';
                 instalar_no        1 = Adrián ha marcado en la consola
                                    «No sugerirle añadir la cuenta al
                                    móvil». Manda sobre todo lo demás. */
            'instalar_entradas' => 'INTEGER NOT NULL DEFAULT 0',
            'instalar_estado'   => 'TEXT',
            'instalar_no'       => 'INTEGER NOT NULL DEFAULT 0',
            /* 04-11: el consentimiento, antes que nada.
                 ci_exigido     1 = cuenta activada desde el 04-11: nada
                                que se rellene se abre hasta que haya un
                                consentimiento firmado (adr_ci_falta).
                                Las de antes, NULL: siguen como estaban.
                 ci_al_activar  «<sha256> <fecha>»: el portal le dejó el
                                consentimiento vigente al activar. El Mac
                                lo lee en `claves` y no publica el suyo. */
            'ci_exigido'    => 'INTEGER',
            'ci_al_activar' => 'TEXT',
            /* 28-12: «Invitar a mi pareja». Solo el DÍA en que lo mandó,
               para que haya una petición y no dos. A quién invitó va
               sellado al Mac: aquí no se sabe. */
            'pareja_invitada' => 'TEXT',
            /* 29-12: «¿Quién viene a la sesión?». `reserva_tercero` = 1 si
               Adrián marca a mano que quien reservó no es quien viene;
               `tercero_datos`, solo el DÍA en que mandó los datos. Quién es
               va sellado al Mac. */
            'reserva_tercero' => 'INTEGER',
            'tercero_datos' => 'TEXT',
        ],
    ];
    foreach ($columnas as $tabla => $cols) {
        $hay = [];
        foreach ($pdo->query("PRAGMA table_info($tabla)")->fetchAll() as $c) $hay[] = $c['name'];
        foreach ($cols as $col => $tipo) {
            if (!in_array($col, $hay, true)) $pdo->exec("ALTER TABLE $tabla ADD COLUMN $col $tipo");
        }
    }

    /* Las medidas que se repiten solas.
       -------------------------------------------------------------
       Ésta es la pieza que hace que medir ocurra de verdad. La
       evidencia sobre seguimiento de resultados es modesta —d≈0,15, y
       llega a 0,29 en quien va mal— pero toda esa evidencia asume que
       la medida SE TOMA. Un cuestionario que hay que acordarse de
       mandar cada dos semanas se manda tres veces y se deja.

       No hay tarea programada en el alojamiento, así que esto no se
       dispara solo: se materializa cuando el Mac sincroniza, que es
       varias veces al día. Un día de retraso en un cuestionario
       quincenal no cambia nada; depender de un cron que el alojamiento
       compartido no garantiza, sí. */
    $pdo->exec('
      CREATE TABLE IF NOT EXISTS recurrencias (
        id        INTEGER PRIMARY KEY AUTOINCREMENT,
        cod       TEXT NOT NULL REFERENCES pacientes(cod),
        titulo    TEXT NOT NULL,
        plantilla TEXT NOT NULL,
        cada_dias INTEGER NOT NULL,
        proxima   TEXT NOT NULL,
        creada    TEXT NOT NULL,
        activa    INTEGER NOT NULL DEFAULT 1
      )');
    $pdo->exec('CREATE INDEX IF NOT EXISTS i_recu ON recurrencias(activa, proxima)');

    /* Cuatro cosas sueltas. Ahora mismo una: la clave PÚBLICA del Mac,
       que es a la que el navegador sella los cuestionarios.

       La sube el propio Mac con `portal_mac.py conectar` en vez de ir
       en el fichero de configuración, y no es un capricho: obliga a
       que la clave que el portal usa salga DEL MISMO sitio donde está
       la privada. Copiarla a mano a un fichero es la clase de paso en
       el que se pega la clave de otro par y nadie se entera hasta que
       un cuestionario no se abre. */
        /* El registro de accesos: quién entra y qué hace el Mac, con su
       hora. No guarda contenidos ni IPs: dice que alguien entró, no qué
       leyó. Se conserva un año. */
    $pdo->exec('
      CREATE TABLE IF NOT EXISTS accesos (
        id     INTEGER PRIMARY KEY AUTOINCREMENT,
        cuando TEXT NOT NULL,
        quien  TEXT NOT NULL,
        que    TEXT NOT NULL,
        ok     INTEGER NOT NULL DEFAULT 1
      )');
    $pdo->exec('CREATE INDEX IF NOT EXISTS i_accesos ON accesos(quien, cuando)');

/* 09-11 (revisión legal): «¿Qué casi te frenó…?», SIN cuenta. Ni cod,
       ni fecha, ni un id que crezca: el id es aleatorio y la tabla es
       WITHOUT ROWID, así que el orden en disco tampoco dice cuál llegó
       antes (con un autoincremento, el freno n.º 7 se cruzaría con la
       séptima cuenta que lo cerró). El Mac lo recoge con `frenos`, lo
       suma al recuento y lo borra con `frenos_recogidos`. Lo que no se
       recoge se borra a los 30 días (adr_frenos_caducados, abajo). */
    $pdo->exec('
      CREATE TABLE IF NOT EXISTS frenos (
        id      TEXT PRIMARY KEY,
        cifrado BLOB NOT NULL
      ) WITHOUT ROWID');

$pdo->exec('
      CREATE TABLE IF NOT EXISTS ajustes (
        clave TEXT PRIMARY KEY,
        valor TEXT NOT NULL,
        puesto TEXT NOT NULL
      )');

    /* tipo: alta | reset. Se guarda la HUELLA del papel, no el papel:
       si alguien se lleva la base de datos, no puede usar los enlaces
       de recuperación que estén vivos en ese momento. */
    $pdo->exec('
      CREATE TABLE IF NOT EXISTS fichas (
        huella  TEXT PRIMARY KEY,
        cod     TEXT NOT NULL REFERENCES pacientes(cod),
        tipo    TEXT NOT NULL,
        caduca  INTEGER NOT NULL,
        usada   TEXT
      )');

    /* La cola de correos (09-10). El portal no manda correos: los deja
       aquí SELLADOS a la clave del Mac (destinatario, asunto, texto…) y
       el Mac los manda por el Gmail de hola@ en su siguiente pasada. En
       el servidor no queda ninguna credencial de correo, y si alguien
       se lleva la base de datos no se lleva ni a quién se escribió. */
    $pdo->exec('
      CREATE TABLE IF NOT EXISTS correos_cola (
        id         INTEGER PRIMARY KEY AUTOINCREMENT,
        cod        TEXT,
        tipo       TEXT NOT NULL,
        cifrado    BLOB NOT NULL,
        creado     TEXT NOT NULL,
        enviado    TEXT,
        message_id TEXT,
        intentos   INTEGER NOT NULL DEFAULT 0,
        error      TEXT
      )');
    $pdo->exec('CREATE INDEX IF NOT EXISTS i_cola ON correos_cola(enviado, creado)');

    /* Las entradas de una herramienta de registro (17-10). Cada una,
       sellada a la clave del PACIENTE (su copia, para verla y
       corregirla); la del Mac va en un sobre aparte. El servidor sabe de
       qué día es cada entrada, nunca lo que pone. `uid` lo pone el
       navegador: corregir una entrada es volver a mandar la misma. */
    $pdo->exec('
      CREATE TABLE IF NOT EXISTS entradas (
        id         INTEGER PRIMARY KEY AUTOINCREMENT,
        cod        TEXT NOT NULL,
        tarea      INTEGER NOT NULL,
        uid        TEXT NOT NULL,
        fecha      TEXT NOT NULL,
        cifrado    BLOB NOT NULL,
        para_v     INTEGER NOT NULL,
        creado     TEXT NOT NULL,
        modificado TEXT NOT NULL,
        borrada    INTEGER NOT NULL DEFAULT 0,
        UNIQUE (tarea, uid)
      )');
    $pdo->exec('CREATE INDEX IF NOT EXISTS i_entradas ON entradas(cod, tarea, fecha)');

    /* El recordatorio que el paciente se pone a sí mismo (17-10): a qué
       hora, para qué registro. Opcional, lo activa y lo quita él. */
    $pdo->exec('
      CREATE TABLE IF NOT EXISTS recordatorios (
        cod    TEXT NOT NULL,
        tarea  INTEGER NOT NULL,
        hora   TEXT NOT NULL,
        ultimo TEXT,
        PRIMARY KEY (cod, tarea)
      )');

    $pdo->exec('
      CREATE TABLE IF NOT EXISTS intentos (
        clave  TEXT NOT NULL,
        cuando INTEGER NOT NULL
      )');
    $pdo->exec('CREATE INDEX IF NOT EXISTS i_intentos ON intentos(clave, cuando)');

    return $pdo;
}

/** De qué versión son las declaraciones del formulario
 *  (lib/consentimiento.php). Desde el 29-12, las del v3. */
const ADR_CI_FORMULARIO_V = 'v3';

/** Las huellas de los textos definitivos del v3: sha256 => documento (las
 *  claves de `documentos` en lib/consentimiento.php). Las escribe
 *  `consentimientos_v3.py --huellas-php` y van en su propio parche: solo se
 *  firma un texto que esté aquí.
 *  30-12 (nota de Legal): fijados los de adultos y pareja, emitidos el
 *  30-12-2026. Los de adolescentes NO están: siguen en borrador hasta que
 *  conteste el abogado, y sin huella no se pueden firmar.
 *  TENER HUELLAS NO ENCIENDE NADA: manda la pausa de aquí abajo. */
const ADR_CI_HUELLAS = [
    '10107cd8fbf915396ef560689d1d4f33c4a752a642a62776194b98616fbc45e1' => 'individual_50',
    'ba221594898aa587f8ebb9bcd6128a330a8a312bfe7ccbaf7a506b38f47af2cf' => 'individual_40',
    '9e3b81516b7890867524b9d0946114de142817a7a608af1ffc05ed4abbe10369' => 'pareja',
];

/** La pausa del consentimiento (28-12, decisión de Adrián): nadie recibe ni
 *  firma ninguno hasta que el centro apruebe el v3. Es un interruptor en
 *  `ajustes`, que mueve el Mac (api.php: consentimiento_pausa). Sin nada
 *  guardado, está PUESTA: así vale desde que se publica, sin esperar a nadie.
 *  30-12: para quitarla hace falta además `texto` = 'v3', que solo se guarda
 *  al quitarla con las huellas puestas: así, publicar las huellas no puede
 *  encender nada por un ajuste guardado antes.
 *  `herramientas`: true = con la pausa se abren también las herramientas
 *  para rellenar y la valoración de objetivos, no solo los cuestionarios. */
function adr_ci_pausa(PDO $db): array {
    $f = $db->query("SELECT valor FROM ajustes WHERE clave = 'consentimiento_pausa'")->fetch();
    $x = $f ? json_decode((string)$f['valor'], true) : null;
    return ['activa' => !ADR_CI_HUELLAS || !is_array($x) || !empty($x['activa']) || ($x['texto'] ?? '') !== ADR_CI_FORMULARIO_V,
            'herramientas' => is_array($x) && !empty($x['herramientas'])];
}

function adr_hoy(): string {
    return (new DateTimeImmutable('now', new DateTimeZone('Europe/Madrid')))->format('Y-m-d');
}
function adr_ahora(): string {
    return (new DateTimeImmutable('now', new DateTimeZone('Europe/Madrid')))
        ->format('Y-m-d\TH:i:sP');
}

/**
 * El freno.
 *
 * La privada envuelta vive aquí, así que quien se lleve la base de
 * datos puede atacar la contraseña sin prisa y sin límite. Contra eso
 * defiende Argon2id, no esto. Esto defiende de lo otro: de que se
 * prueben contraseñas contra el portal vivo, que es más tonto y más
 * frecuente.
 *
 * Cuenta por clave —correo, o huella de quien llama— y no distingue
 * si la cuenta existe: frenar solo a los correos reales sería otra
 * forma de decir cuáles lo son.
 */
function adr_apunta(PDO $db, string $quien, string $que, bool $ok = true): void {
    $db->prepare('INSERT INTO accesos (cuando, quien, que, ok) VALUES (?,?,?,?)')
       ->execute([adr_ahora(), $quien, $que, $ok ? 1 : 0]);
    $db->exec("DELETE FROM accesos WHERE cuando < datetime('now', '-365 days')");
}

function adr_freno(PDO $db, string $clave, int $tope = 10, int $ventana = 900): bool {
    $t = time();
    /* Se limpia SOLO esta clave con su ventana, y lo demás a partir de
       un día. Antes se borraba todo lo más viejo que la ventana de
       quien llamara: un intento de entrada (15 minutos) se llevaba por
       delante el freno de una hora de las entregas, y el tope diario
       de las hojas no duraba un día sino una hora. */
    $db->prepare('DELETE FROM intentos WHERE clave = ? AND cuando < ?')->execute([$clave, $t - $ventana]);
    $db->prepare('DELETE FROM intentos WHERE cuando < ?')->execute([$t - 86400]);
    $q = $db->prepare('SELECT COUNT(*) c FROM intentos WHERE clave = ? AND cuando >= ?');
    $q->execute([$clave, $t - $ventana]);
    if ((int)$q->fetch()['c'] >= $tope) return false;
    $db->prepare('INSERT INTO intentos (clave, cuando) VALUES (?, ?)')->execute([$clave, $t]);
    return true;
}

function adr_freno_limpia(PDO $db, string $clave): void {
    $db->prepare('DELETE FROM intentos WHERE clave = ?')->execute([$clave]);
}

/* 09-11: los frenos que nadie ha recogido en 30 días, fuera. Las filas no
   llevan fecha (ver la tabla `frenos`): lo único que se apunta es el día
   en que la cola, vacía, recibió el primero (ajustes «frenos_desde»).
   Pasados 30 días desde ese día se borra la cola ENTERA, también lo que
   llegó después: se pierde algún freno, a cambio de no guardar cuándo
   llegó cada uno. Con el Mac recogiendo, la cola está casi siempre vacía. */
function adr_frenos_caducados(PDO $db): void {
    $d = $db->query("SELECT valor FROM ajustes WHERE clave = 'frenos_desde'")->fetch();
    if (!$d) return;
    $limite = (new DateTimeImmutable(adr_hoy(), new DateTimeZone('Europe/Madrid')))->modify('-30 days')->format('Y-m-d');
    $vacia = !$db->query('SELECT 1 FROM frenos LIMIT 1')->fetch();
    if ($vacia || $d['valor'] <= $limite) {
        $db->exec('DELETE FROM frenos');
        $db->exec("DELETE FROM ajustes WHERE clave = 'frenos_desde'");
    }
}

/** Un papel de un solo uso. Devuelve el papel; guarda su huella. */
function adr_ficha(PDO $db, string $cod, string $tipo, int $horas): string {
    $papel = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
    $db->prepare('INSERT INTO fichas (huella, cod, tipo, caduca) VALUES (?,?,?,?)')
       ->execute([hash('sha256', $papel), $cod, $tipo, time() + $horas * 3600]);
    return $papel;
}

/** Cómo está un papel, SIN gastarlo (04-11): 'vale', 'caducado',
 *  'usado' o 'no_existe'. Para que activar.php diga qué pasa ANTES de
 *  pedir dos contraseñas, y que un enlace caducado no se lea como «entra».
 *
 *  No dice nada de nadie: solo responde a quien tiene el papel (32 bytes
 *  al azar), y no devuelve ni el correo ni el código. Un alta cuya cuenta
 *  ya está activada cuenta como 'usado' aunque ESE papel no se gastara
 *  (el Mac pudo dar dos enlaces): con él se pondría otra llave encima y
 *  lo que ya tiene dejaría de abrirse.
 *  Tras la limpieza de los 7 días (adr_limpia_altas) el papel ya no está:
 *  sale 'no_existe', y el mensaje de la página lo tiene en cuenta. */
function adr_ficha_estado(PDO $db, string $papel, string $tipo): string {
    $q = $db->prepare('SELECT f.caduca, f.usada, p.activado FROM fichas f LEFT JOIN pacientes p ON p.cod = f.cod
                       WHERE f.huella = ? AND f.tipo = ?');
    $q->execute([hash('sha256', $papel), $tipo]);
    $f = $q->fetch();
    if (!$f) return 'no_existe';
    if ($f['usada'] !== null || ($tipo === 'alta' && $f['activado'] !== null)) return 'usado';
    if ((int)$f['caduca'] < time()) return 'caducado';
    return 'vale';
}

/** Gasta el papel. Devuelve el cod, o null. Un papel vale UNA vez. */
function adr_ficha_gasta(PDO $db, string $papel, string $tipo): ?string {
    $q = $db->prepare('SELECT cod, caduca, usada FROM fichas WHERE huella = ? AND tipo = ?');
    $q->execute([hash('sha256', $papel), $tipo]);
    $f = $q->fetch();
    if (!$f || $f['usada'] !== null || $f['caduca'] < time()) return null;
    $db->prepare('UPDATE fichas SET usada = ? WHERE huella = ?')
       ->execute([adr_ahora(), hash('sha256', $papel)]);
    return $f['cod'];
}
