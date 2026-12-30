<?php
/* El portal, entero, en una sola página.
   -------------------------------------------------------------------
   Y esto no es pereza de no hacer cuatro ficheros: es la decisión que
   mantiene la promesa.

   La clave privada del paciente se recupera al entrar y vive EN
   MEMORIA. Si el portal fueran cuatro páginas, al pasar de una a otra
   el navegador tira el contexto entero y la clave se pierde — así que
   habría que guardarla en sessionStorage, o sea escribirla en el
   disco de un aparato que a veces no es solo suyo. Una sola página no
   navega, cambia de vista, y la clave no se escribe en ningún sitio.

   La consecuencia de eso se nota al recargar: la sesión del servidor
   sigue abierta, pero la llave ya no está en memoria y hay que
   escribir la contraseña otra vez. La primera versión no lo explicaba
   y parecía que te echaba. Ahora lo dice, y además el panel tiene un
   botón de actualizar para que recargar no haga falta casi nunca.

   Aquí NO hay «crear cuenta», y tampoco es un olvido. Quien entra,
   entra porque Adrián lo ha dado de alta. Un registro abierto en un
   portal de salud es una lista de correos de gente en tratamiento
   esperando a que alguien la pruebe.
   ------------------------------------------------------------------- */
declare(strict_types=1);

/* La llave que abre lib/. Ver el comentario de lib/arranque.php. */
const ADR_DENTRO = true;

/* Si falta la configuración, la portada es la pantalla de
   instalación. Se mira antes de cargar nada, porque arranque.php se
   para en seco —y con razón— cuando no hay secreto. */
$_hay = false;
foreach ([dirname(__DIR__) . '/adr-config.php', dirname(__DIR__, 2) . '/adr-config.php'] as $c) {
    if (is_file($c)) { $_hay = true; break; }
}
if (!$_hay) { require __DIR__ . '/lib/instalacion.php'; exit; }

require __DIR__ . '/lib/arranque.php';
require __DIR__ . '/lib/sesion.php';
require __DIR__ . '/lib/pagina.php';

/* ¿Hay sesión viva? Entonces esto no es «entrar», es «seguir». La
   galleta demuestra que este navegador ya se autenticó, así que se
   puede rellenar el correo sin contárselo a nadie que no lo supiera
   ya. Lo que no se puede rellenar es la contraseña: no está aquí, no
   está en el servidor, y ése es justo el punto. */
$sigue = null;
if ($cod = adr_sesion($ADR['secreto'])) {
    $q = adr_db($ADR)->prepare('SELECT correo FROM pacientes WHERE cod = ?');
    $q->execute([$cod]);
    $f = $q->fetch();
    if ($f) $sigue = $f['correo'];
}
$correo_puesto = $sigue ? htmlspecialchars($sigue, ENT_QUOTES) : '';
/* 10-12: enlace personal para entrar a firmar (`acceso`). No rellena el
   correo (eso solo con la sesión de arriba): dice para qué es y, al
   entrar, la lleva a la firma. Si ha caducado o ya se usó, lo dice. */
$aviso_acceso = '';
$t_acceso = (string)($_GET['acceso'] ?? '');
if ($t_acceso !== '' && preg_match('/^[A-Za-z0-9_-]{30,64}$/', $t_acceso)) {
    $ea = null;
    try {
        $q = adr_db($ADR)->prepare('SELECT ir, caduca, usado FROM enlaces_acceso WHERE hash = ?');
        $q->execute([hash('sha256', $t_acceso)]);
        $ea = $q->fetch();
    } catch (Throwable $e) {}
    $aviso_acceso = ($ea && $ea['usado'] === null && strtotime((string)$ea['caduca']) > time())
        ? '<div class="nota info"><p><strong>Entra con tu correo y tu contraseña.</strong> '
          . ($ea['ir'] === 'consentimiento' && !adr_ci_pausa(adr_db($ADR))['activa'] ? 'Después se abre tu consentimiento informado. Léelo con calma; si algo no está claro, lo hablamos antes de que firmes.' : 'Después se abre tu cuenta.') . '</p></div>'
        : '<div class="nota info"><p>Este enlace ya se usó o ha caducado. Puedes entrar igual con tu correo y tu contraseña.</p></div>';
}
/* 29-12 (auditoría): quien acaba de crear la cuenta llega aquí con
   ?nueva=1 y no ha recargado nada: «tu sesión sigue abierta» le sonaba a
   error. Se le dice lo que pasa. */
$nueva = (string)($_GET['nueva'] ?? '');
$aviso_sigue = !$sigue ? '' : ($nueva === '2' ? '
    <div class="nota bien">
      <p><strong>Contraseña cambiada.</strong> Entra con la nueva: así compruebas
      hoy que la recuerdas.</p>
    </div>' : (isset($_GET['cerrada']) ? '
    <div class="nota info">
      <p><strong>Tu cuenta se ha bloqueado sola,</strong> por seguridad, tras 15 minutos
      sin usarla. Escribe tu contraseña para volver.</p>
    </div>' : ($nueva === '1' ? '
    <div class="nota bien">
      <p><strong>Tu cuenta ya está creada.</strong> Entra con la contraseña que
      acabas de elegir: así compruebas hoy que la recuerdas.</p>
    </div>' : '
    <div class="nota ojo">
      <p><strong>Tu sesión sigue abierta.</strong> Escribe otra vez tu
      contraseña: tu llave no se guarda en este dispositivo, así que al
      recargar hay que volver a construirla. Es a propósito — si se
      guardara, quien cogiera este móvil entraría sin saberla.</p>
    </div>')));

$cuerpo = <<<HTML
<!-- Las vistas. Solo una visible cada vez; el guion las cambia sin
     navegar, que es lo que mantiene la clave en memoria. -->

<section id="v-entrar" class="vista">
  <div class="centrado">
    <h1>Entrar</h1>
    <p class="apunte">Tu cuenta de adricamente: lo que tienes pendiente,
    lo que nos llevamos de cada sesión y tus documentos.</p>

    {$aviso_sigue}
    {$aviso_acceso}

    <div class="nota mal" id="mal" hidden role="alert"><p id="mal-t"></p></div>

    <form id="f-entrar">
      <div class="campo">
        <label for="correo">Tu correo</label>
        <input type="email" id="correo" required autocomplete="username"
               autocapitalize="off" spellcheck="false" value="{$correo_puesto}">
      </div>
      <div class="campo">
        <label for="clave">Tu contraseña</label>
        <input type="password" id="clave" required autocomplete="current-password">
      </div>
      <p><button class="boton ancho" id="b-entrar" type="submit">Entrar</button></p>
      <p class="apunte" id="estado" role="status"></p>
    </form>

    <p class="apunte"><a href="clave.php?olvide=1">No me acuerdo de mi contraseña</a></p>
    <!-- 04-11: quien llega aquí sin cuenta todavía. Aquí no se crea:
         se crea con el enlace de un solo uso de la invitación. -->
    <p class="apunte" id="invitacion">¿Aún no tienes cuenta y te ha llegado una
    invitación? Usa el enlace de ese correo para crearla.</p>

    <div class="caja plana" style="margin-top:22px">
      <p class="apunte" style="margin:0">Tu contraseña no sale de este
      dispositivo. Se usa aquí mismo para abrir lo que te he mandado, y
      lo que viaja al servidor no sirve para leerlo.</p>
    </div>
  </div>
</section>
HTML;

$cuerpo .= <<<'HTML'
<!-- La ayuda urgente, siempre a mano en cualquier pantalla de la
     cuenta. Si tiene plan de seguridad enviado, el plan va delante. -->
<p class="plan-fijo" id="plan-fijo" hidden>
  <button type="button" id="b-plan" hidden>Mi plan de seguridad</button>
  <span class="urgente"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M5 4h4l2 5-2.5 1.5a11 11 0 0 0 5 5L15 13l5 2v4a2 2 0 0 1-2 2A16 16 0 0 1 3 6a2 2 0 0 1 2-2"/></svg>¿En peligro? <a href="tel:024">024</a> (España) o <a href="tel:112">112</a></span>
</p>

<!-- 29-12 (auditoría): «Volver», también arriba. Con la pantalla de una
     herramienta abierta no hay pestañas, y su «Volver» quedaba detrás del
     último campo: en el plan de seguridad, ocho pantallas de móvil más
     abajo. Uno para todas: pulsa el de la pantalla que esté abierta. -->
<p class="volver-arriba" id="volver-arriba" hidden><button class="enlace-boton" type="button" id="b-volver-arriba">← Volver</button></p>

<!-- «Hoy», de arriba abajo en el orden en que se usa: lo que toca hoy,
     la próxima sesión, una línea si hay un resumen nuevo, y las tarjetas
     que llevan a los tres apartados de «Mi espacio» y a la evolución; al
     final, pagos y ajustes. Móvil primero: en una pantalla de 390 px, lo
     de arriba es lo que se ve. -->
<!-- 29-12 (segunda vuelta): sin conexión, un mensaje no se enviaba y la
     pantalla no decía nada. Lo enciende y lo apaga api(). -->
<div class="tira" id="sin-red" role="status" hidden></div>
<!-- Dos minutos antes de cerrarse sola. Tocar cualquier cosa ya la apaga;
     el botón es para que se sepa. -->
<div class="tira" id="se-cierra" role="alert" hidden></div>

<section id="v-panel" class="vista" hidden>
  <!-- Cuatro pestañas, una a la vez, como una aplicación: Hoy, Mi
       espacio (#tareas), Evolución y Mensajes. No son páginas distintas (una
       página nueva tiraría la llave de la memoria): son pestañas, con
       su dirección propia (#tareas…), así que el botón de atrás del
       móvil funciona entre ellas. En el móvil van abajo; en el
       ordenador, arriba. -->
  <nav class="pestanas" id="pestanas" aria-label="Apartados de tu cuenta">
    <a href="#inicio" data-p="inicio"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M3 11l9-7 9 7v9a1 1 0 0 1-1 1h-5v-6H9v6H4a1 1 0 0 1-1-1z"/></svg><span>Hoy</span></a>
    <a href="#tareas" data-p="tareas"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M9 6h11M9 12h11M9 18h11M4 6l1 1 2-2M4 12l1 1 2-2M4 18l1 1 2-2"/></svg><span>Mi espacio</span><b class="globo" id="globo-tareas" hidden></b></a>
    <a href="#evolucion" data-p="evolucion"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 19h16M5 15l4-4 3 3 6-7"/></svg><span>Evolución</span></a>
    <a href="#mensajes" data-p="mensajes"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 5h16v11H8l-4 4z"/></svg><span>Mensajes</span></a>
  </nav>

  <div class="nota info" id="reenviando" role="status" hidden>
    <p><strong>Actualizando tus documentos</strong> tras el cambio de contraseña. En unos
    minutos vuelven a estar aquí. No se ha perdido nada.</p>
  </div>
  <div class="nota bien" id="recibido" role="status" hidden>
    <p><strong>Gracias.</strong> Lo veremos juntos en la próxima sesión.</p>
  </div>
  <!-- 29-12 (decisión de Adrián; nota de Offline): si en el cuestionario
       marcó la pregunta de riesgo, la ayuda sale AQUÍ, ya enviado, y no
       mientras contesta: allí podía sesgar lo que quedaba. En vez del
       «Gracias» de arriba, y hasta que la cierre. -->
  <div class="auxilio" id="recibido-ayuda" tabindex="-1" hidden>
    <p><strong>Gracias por contestarlo. Ya me ha llegado.</strong> Has marcado algo importante
    y lo voy a leer, pero esto no es un canal de urgencias: puede que no sea hoy.</p>
    <p><strong>Si ahora mismo estás en peligro, llama al <a href="tel:024">024</a></strong>
    (atención a la conducta suicida, 24 horas, gratuito) <strong>o al <a href="tel:112">112</a></strong>
    (fuera de España, al 112). Si puedes, díselo a alguien que tengas cerca.</p>
    <p class="ra-botones"><button class="boton suave" type="button" id="ra-plan" hidden>Abrir mi plan de seguridad</button>
    <button class="enlace-boton" type="button" id="ra-cerrar">Cerrar este aviso</button></p>
  </div>

  <!-- ============================ INICIO ============================ -->
  <div class="pestana" id="p-inicio" data-p="inicio">
    <h1 id="hola">Hoy</h1>

    <!-- 29-12: la bienvenida, solo la primera vez que entra (?nueva=1). -->
    <section class="caja bienvenida" id="c-bienvenida" aria-labelledby="t-bienvenida" hidden>
      <h2 id="t-bienvenida">Esta es tu cuenta</h2>
      <p id="bv-que">Aquí tienes cuándo es tu próxima sesión, lo que acordemos para hacer entre una y otra y lo que nos llevemos de cada una.</p>
      <p id="bv-luego">Empieza por «Lo que toca hoy», si hay algo. Lo demás no corre prisa.</p>
      <p><button class="enlace-boton" type="button" id="bv-cerrar">Entendido</button></p>
    </section>

    <!-- Lo primero: el consentimiento (04-11). Sale mientras falte (solo
         en cuentas activadas desde el 04-11; ver adr_ci_falta) y, hasta
         que esté firmado, lo que se rellena espera: cuestionarios,
         valoraciones y herramientas, menos el plan de seguridad y lo que
         es para leer. Arriba del todo, antes de «Tenla siempre a mano». -->
    <section class="caja ci-primero" id="c-ci" aria-labelledby="t-ci" hidden>
      <h2 id="t-ci">Lo primero: tu consentimiento</h2>
      <p id="ci-texto">Antes de empezar, lee el consentimiento informado y fírmalo aquí mismo. Son unos minutos. Después podrás rellenar lo que te he dejado.</p>
      <p><button class="boton" type="button" id="ci-abrir">Leer y firmar</button></p>
    </section>

    <!-- 30-12: después del alta. La marca Adrián; el seguimiento, solo si
         la persona dice que sí. -->
    <section class="caja" id="c-fin" aria-labelledby="t-fin" hidden>
      <h2 id="t-fin">Has terminado la terapia</h2>
      <p id="fin-texto">Tu cuenta sigue aquí, con lo que trabajamos y tu libreta.</p>
      <p class="cn-botones"><button class="boton suave" type="button" id="fin-plan" hidden>Mi plan si vuelve lo de antes</button>
      <button class="enlace-boton" type="button" id="fin-libreta">Mi libreta</button></p>
      <div id="fin-pide" hidden>
        <p><strong>¿Quieres que te pregunte cómo estás?</strong> Al mes, a los tres y a los seis meses. Son dos preguntas, y te aviso con un correo que no dice de qué se trata. Lo leo yo y queda en tu historia. Puedes cambiar de idea cuando quieras. <a href="https://adricamente.com/privacidad.html#cuenta" target="_blank" rel="noopener">Qué pasa con tus datos</a></p>
        <p class="cn-botones"><button class="boton" type="button" id="fin-si">Sí, pregúntame</button>
        <button class="enlace-boton" type="button" id="fin-no">No, gracias</button></p>
      </div>
      <p class="apunte" id="fin-dice" hidden><span id="fin-dice-t"></span> <button class="enlace-boton" type="button" id="fin-cambia"></button></p>
      <p class="apunte" id="fin-estado" role="status"></p>
    </section>
    <section class="caja" id="c-pregunta" aria-labelledby="t-pregunta" hidden>
      <h2 id="t-pregunta"></h2>
      <p class="apunte" id="pr-que"></p>
      <p class="cn-botones"><button class="boton suave" type="button" id="pr-abrir">Contestar</button>
      <button class="enlace-boton" type="button" id="pr-no">Esta vez no</button></p>
    </section>

    <!-- La próxima sesión. La publica el Mac (clase «agenda»): día, hora
         y el enlace de la videollamada, que se activa 10 minutos antes. -->
    <div class="tarjeta-sesion" id="c-agenda" hidden>
      <p class="etiqueta">Tu próxima sesión</p>
      <p class="cuando" id="ag-cuando"></p>
      <p class="hora" id="ag-hora"></p>
      <p class="botones">
        <a class="boton" id="ag-entrar" target="_blank" rel="noopener">Entrar a la videollamada</a>
        <button class="enlace-boton" type="button" id="ag-tema">Apuntar para la sesión</button>
        <button class="enlace-boton" type="button" id="ag-cal">Añadir al calendario</button>
        <a class="enlace-boton" id="ag-cambiar" target="_blank" rel="noopener" hidden>Cambiar o cancelar</a>
      </p>
      <p class="apunte" id="ag-nota"></p>
    </div>


    <!-- «Invitar a mi pareja» (28-12). Solo si reservó una sesión de pareja
         (lo dice el servidor por el cobro) y sin esperar al consentimiento.
         Los datos van sellados al Mac; sin el visto bueno de Adrián no se
         escribe a nadie. -->
    <section class="caja" id="c-pareja" aria-labelledby="t-pareja" hidden>
      <h2 id="t-pareja">Invitar a mi pareja</h2>
      <div id="pa-antes">
        <p>Cada persona tiene su propia cuenta y solo entra en la suya. Dame los datos de tu pareja y los
        reviso. Si todo está bien, le llegará un correo con su enlace para crearla. Si lo prefiere, puede
        escribirme directamente a hola@adricamente.com.</p>
        <p><button class="boton" type="button" id="pa-abrir" aria-expanded="false" aria-controls="f-pareja">Invitar a mi pareja</button></p>
        <form id="f-pareja" hidden novalidate>
          <p class="apunte">Van cifrados hasta mi ordenador. Solo los uso para preparar su cuenta y mandarle el
          enlace. Le diré que me los ha dado quien le avisó.</p>
          <div class="campo"><label for="pa-nombre">Su nombre y apellidos</label>
            <input type="text" id="pa-nombre" maxlength="140" autocomplete="off" required></div>
          <div class="campo"><label for="pa-correo">Su correo</label>
            <input type="email" id="pa-correo" maxlength="160" autocomplete="off" autocapitalize="off" spellcheck="false" required aria-describedby="pa-correo-p">
            <p class="pista" id="pa-correo-p">Uno que solo lea tu pareja: con él entrará en su cuenta.</p></div>
          <div class="campo"><label class="opcion"><input type="checkbox" id="pa-sabe" required> Se lo he dicho y le parece bien que te dé sus datos</label></div>
          <p><button class="boton" type="submit" id="pa-enviar">Enviar</button>
          <button class="enlace-boton" type="button" id="pa-no">Ahora no</button></p>
        </form>
      </div>
      <p class="apunte" id="pa-estado" role="status"></p>
      <div class="nota bien" id="pa-hecho" tabindex="-1" hidden><p id="pa-hecho-t"></p></div>
    </section>

    <!-- «¿Quién viene a la sesión?» (29-12). Solo a quien reservó para otra
         persona (el evento, o la marca de Adrián). Como la de pareja: sellado
         al Mac, y sin su visto bueno no se crea nada ni se escribe a nadie. -->
    <section class="caja" id="c-tercero" aria-labelledby="t-tercero" hidden>
      <h2 id="t-tercero">¿Quién viene a la sesión?</h2>
      <div id="te-antes">
        <p>Has reservado para tu hijo, tu hija o alguien a quien tutelas. Dime quién es y quién más tiene que
        firmar. Con esto no le escribo a nadie: lo reviso y lo hablo antes contigo.</p>
        <p><button class="boton" type="button" id="te-abrir" aria-expanded="false" aria-controls="f-tercero">Dar los datos</button></p>
        <form id="f-tercero" hidden novalidate>
          <p class="apunte">Van cifrados hasta mi ordenador. Solo los uso para preparar su ficha y los papeles que
          hay que firmar. Cuéntale a quien viene que me das sus datos y enséñale
          <a href="https://adricamente.com/privacidad.html#cuenta" target="_blank" rel="noopener">qué hago con ellos</a>.</p>
          <h3>El o la adolescente</h3>
          <div class="campo"><label for="te-nombre">Nombre y apellidos</label>
            <input type="text" id="te-nombre" maxlength="140" autocomplete="off" required></div>
          <div class="campo"><label for="te-nace">Fecha de nacimiento</label>
            <input type="date" id="te-nace" autocomplete="off" required></div>
          <fieldset class="campo" id="te-quien"><legend>Quién firma contigo</legend>
            <label class="opcion"><input type="radio" name="te-firma" value="dos" id="te-dos"> El otro progenitor o tutor</label>
            <label class="opcion"><input type="radio" name="te-firma" value="solo" id="te-solo"> Firmo solo yo, por ley o tutela</label>
          </fieldset>
          <div id="te-otro" hidden>
            <div class="campo"><label for="te-o-nombre">Su nombre y apellidos</label>
              <input type="text" id="te-o-nombre" maxlength="140" autocomplete="off"></div>
            <div class="campo"><label for="te-o-correo">Su correo</label>
              <input type="email" id="te-o-correo" maxlength="160" autocomplete="off" autocapitalize="off" spellcheck="false" aria-describedby="te-o-p">
              <p class="pista" id="te-o-p">Uno que solo lea esa persona. Cuando le escriba, le diré que me ha dado sus datos quien reservó la sesión.</p></div>
          </div>
          <p class="pista" id="te-solo-p" hidden>Antes de empezar tendré que ver el documento que lo acredita.</p>
          <p class="apunte">Si hay algo que deba saber antes de escribir a esa persona, no pongas aquí sus datos:
          escríbeme en Mensajes y lo hablamos. Si hay peligro ahora, llama al 112. Violencia de género: 016.</p>
          <p><button class="boton" type="submit" id="te-enviar">Enviar</button>
          <button class="enlace-boton" type="button" id="te-no">Ahora no</button></p>
        </form>
      </div>
      <p class="apunte" id="te-estado" role="status"></p>
      <div class="nota bien" id="te-hecho" tabindex="-1" hidden><p id="te-hecho-t"></p></div>
    </section>

    <button class="tarjeta-ir aviso-pago" type="button" id="ir-pago" hidden>
      <span class="t">Sesión sin pagar</span>
      <span class="resumen" id="ir-pago-txt"></span>
      <svg class="flecha" viewBox="0 0 24 24" aria-hidden="true"><path d="M9 6l6 6-6 6"/></svg>
    </button>

    <!-- 11-11: «Hoy», como mucho tres cosas: lo que toca hoy (el
         cuestionario de antes de la sesión, el apunte del día), la próxima
         cita (la tarjeta de arriba) y el plan de seguridad si lo tiene. Lo
         demás, en los tres apartados de «Mi espacio», con su tarjeta. -->
    <section class="caja hoy" id="c-hoy" aria-labelledby="t-hoy" hidden>
      <h2 id="t-hoy">Lo que toca hoy</h2>
      <ul class="hoy-lista" id="hoy-lista"></ul>
    </section>
    <p class="aviso-linea" id="aviso-nuevo" hidden><a href="#lo-que-vimos" id="aviso-nuevo-a"></a></p>

    <!-- 29-12 (auditoría, Adrián): las dos preguntas y «Tenla siempre a mano»
         van DEBAJO de la próxima sesión y de lo que toca hoy. El primer día
         la sesión quedaba a más de dos pantallas de móvil, detrás de ellas. -->
    <!-- «¿Cómo me conociste?» (03-11). Una tarjeta del panel, no una
         tarea: no cuenta en el globo ni en ningún correo. Destacada,
         y ahí hasta contestarla: sin «Ahora no». Opcional
         (revisión legal del 09-11, privacidad f): decir el canal no hace
         falta, «Prefiero no decirlo» es una opción más de la lista (la
         última, exclusiva) y se envía como `no_dice`. No bloquea nada del panel (la línea del 024/112 y el
         plan de seguridad siguen encima). Va después del consentimiento
         (que la esconde mientras falte); «Tenla siempre a mano» espera
         a la visita siguiente.
         El título ya hace la pregunta; la leyenda del grupo la repite
         solo para el lector de pantalla. -->
    <section class="caja conocido" id="c-conocido" aria-labelledby="t-conocido" hidden>
      <h2 id="t-conocido"><svg class="cn-ico" viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="M12 21s-6.5-5.6-6.5-11a6.5 6.5 0 0 1 13 0C18.5 15.4 12 21 12 21z"/><circle cx="12" cy="10" r="2.4"/></svg>¿Cómo me conociste?</h2>
      <!-- 04-11 (tarde): la respuesta va unida a su cuenta, y se dice ANTES
           de contestar. «Ficha» es la administrativa, no la historia
           clínica: el texto no puede dar a entender lo contrario. -->
      <p class="apunte" id="cn-para">Me sirve para saber por dónde llega la gente. <strong>Lo apunto en tu ficha, con tu nombre.</strong>
        No tiene nada que ver con tu tratamiento ni va a tu historia clínica. Es opcional.
        <a href="https://adricamente.com/privacidad.html#conocido" target="_blank" rel="noopener">Cómo lo trato</a></p>
      <form id="f-conocido" novalidate>
        <fieldset>
          <legend><span class="oculto-visual">¿Cómo me conociste? </span>Marca todas las que encajen.</legend>
          <!-- 11-11 (Adrián): 21 opciones, una lista PLANA de botones del mismo
               tamaño, todos a la vista (dos columnas en el móvil, tres en el
               ordenador), sin grupos ni logotipos, en un orden fijo de más a
               menos probable, igual para todos. «Otro: ¿cuál?» y «Prefiero no
               decirlo», siempre al final. Misma pregunta (conocido-v2): las
               claves de siempre no cambian, solo algunos rótulos, y hay seis
               nuevas (linkedin, directorio, universidad, grupo, medios,
               evento). Las claves (`value`) las cuenta el Mac: la lista de
               aquí y la suya tienen que ser la misma. El servidor no la
               comprueba, porque no la ve: va dentro del sobre sellado. -->
          <div class="cn-opciones cn-chips">
            <label class="opcion cn-chip"><input type="checkbox" name="cn" value="instagram"> Instagram</label>
            <label class="opcion cn-chip"><input type="checkbox" name="cn" value="tiktok"> TikTok</label>
            <label class="opcion cn-chip"><input type="checkbox" name="cn" value="conocido"> Me lo recomendó alguien (amigo, familiar, compañero…)</label>
            <label class="opcion cn-chip"><input type="checkbox" name="cn" value="google"> Busqué en Google</label>
            <label class="opcion cn-chip"><input type="checkbox" name="cn" value="ia"> Le pregunté a ChatGPT u otra IA</label>
            <label class="opcion cn-chip"><input type="checkbox" name="cn" value="google_ia"> Me lo recomendó el modo IA de Google</label>
            <label class="opcion cn-chip"><input type="checkbox" name="cn" value="youtube"> YouTube</label>
            <label class="opcion cn-chip"><input type="checkbox" name="cn" value="facebook"> Facebook</label>
            <label class="opcion cn-chip"><input type="checkbox" name="cn" value="linkedin"> LinkedIn</label>
            <label class="opcion cn-chip"><input type="checkbox" name="cn" value="doctoralia"> Doctoralia</label>
            <label class="opcion cn-chip"><input type="checkbox" name="cn" value="directorio"> Otro directorio de psicólogos</label>
            <label class="opcion cn-chip"><input type="checkbox" name="cn" value="web"> Tu web (adricamente.com)</label>
            <label class="opcion cn-chip"><input type="checkbox" name="cn" value="profesional"> Mi médico, otro psicólogo u otro profesional</label>
            <label class="opcion cn-chip"><input type="checkbox" name="cn" value="universidad"> Mi universidad, máster o colegio profesional</label>
            <label class="opcion cn-chip"><input type="checkbox" name="cn" value="grupo"> Un grupo de WhatsApp, Telegram o un foro</label>
            <label class="opcion cn-chip"><input type="checkbox" name="cn" value="neurococos"> Neurococos</label>
            <label class="opcion cn-chip"><input type="checkbox" name="cn" value="newsletter"> Tu newsletter</label>
            <label class="opcion cn-chip"><input type="checkbox" name="cn" value="medios"> Pódcast, radio, prensa o tele</label>
            <label class="opcion cn-chip"><input type="checkbox" name="cn" value="evento"> Una charla, taller o evento</label>
            <label class="opcion cn-chip"><input type="checkbox" name="cn" value="otro" id="cn-otro"> Otro: ¿cuál?</label>
            <!-- Debajo de «Otro», solo con «Otro» marcado, y entonces obligatorio:
                 un «Otro» sin texto no dice nada. La pregunta sigue siendo
                 opcional: «Prefiero no decirlo» no pide nada. -->
            <div class="cn-otro-caja" id="cn-otro-caja" hidden>
              <label for="cn-otro-t">Cuéntame dónde, en pocas palabras</label>
              <input type="text" id="cn-otro-t" maxlength="120" autocomplete="off">
            </div>
            <label class="opcion cn-chip cn-nodice"><input type="checkbox" name="cn" value="no_dice" id="cn-nodice"> Prefiero no decirlo</label>
          </div>
        </fieldset>
        <p class="cn-botones">
          <button class="boton" type="submit" id="cn-enviar">Enviar</button>
        </p>
      </form>
      <p class="apunte cn-estado" id="cn-estado" role="alert"></p>
      <div class="nota bien" id="cn-gracias" tabindex="-1" hidden><p id="cn-gracias-t"></p></div>
    </section>

    <!-- «¿Qué casi te frenó…?» (09-11). Su propia tarjeta, debajo, y su
         propio «Enviar» (revisión legal: cada pregunta, su consentimiento y
         su «Prefiero no decirlo»). Llega SIN cuenta: la acción `freno` de
         api.php la guarda en la tabla `frenos` sin cod y sin fecha, y el
         servidor solo apunta que esta cuenta ya contestó (freno_cerrado,
         el día). Por eso no tiene «Otro» con texto: un texto libre podría
         decir quién es. Opcional como la de arriba: se queda hasta que se
         contesta, y «Prefiero no decirlo» la cierra sin mandar nada. A
         una columna en el móvil: los rótulos son frases. -->
    <section class="caja conocido freno" id="c-freno" aria-labelledby="t-freno" hidden>
      <h2 id="t-freno"><svg class="cn-ico" viewBox="0 0 24 24" aria-hidden="true" focusable="false"><circle cx="12" cy="12" r="9"/><path d="M9.6 9.3a2.5 2.5 0 1 1 3.4 2.3c-.7.3-1 .8-1 1.5v.6"/><circle cx="12" cy="17" r=".6"/></svg>¿Qué casi te frenó para pedir la primera sesión?</h2>
      <p class="apunte" id="fr-para">Me sirve para saber qué hace dudar a la gente antes de pedir cita. <strong>Llega sin tu nombre ni tu cuenta:</strong>
        se suma a un recuento y se descarta, así que ni yo sé qué has contestado. Es opcional: si no quieres decirlo, marca «Prefiero no decirlo».
        <a href="https://adricamente.com/privacidad.html#conocido" target="_blank" rel="noopener">Cómo lo trato</a></p>
      <form id="f-freno" novalidate>
        <fieldset>
          <legend><span class="oculto-visual">¿Qué casi te frenó para pedir la primera sesión? </span>Puedes marcar varias.</legend>
          <div class="cn-opciones cn-opciones--frases">
            <label class="opcion"><input type="checkbox" name="fr" value="precio"> El precio</label>
            <label class="opcion"><input type="checkbox" name="fr" value="para_tanto"> No sabía si lo mío era para tanto</label>
            <label class="opcion"><input type="checkbox" name="fr" value="miedo"> Miedo o vergüenza</label>
            <label class="opcion"><input type="checkbox" name="fr" value="online"> Desconfianza de la terapia online</label>
            <label class="opcion"><input type="checkbox" name="fr" value="practicas"> No conocerme de antes</label>
            <label class="opcion"><input type="checkbox" name="fr" value="horario"> El horario</label>
            <label class="opcion"><input type="checkbox" name="fr" value="otro"> Otro</label>
            <label class="opcion cn-nodice"><input type="checkbox" name="fr" value="nada" id="fr-nada"> Nada, lo tenía claro</label>
            <label class="opcion cn-ancha"><input type="checkbox" name="fr" value="no_dice" id="fr-nodice"> Prefiero no decirlo</label>
          </div>
        </fieldset>
        <p class="cn-botones">
          <button class="boton" type="submit" id="fr-enviar">Enviar</button>
        </p>
      </form>
      <p class="apunte cn-estado" id="fr-estado" role="alert"></p>
      <div class="nota bien" id="fr-gracias" tabindex="-1" hidden><p id="fr-gracias-t"></p></div>
    </section>

    <!-- «Tenla siempre a mano» (03-11): añadir la cuenta a la pantalla de
         inicio del móvil. Compacto: dos líneas y
         el paso exacto para ESTE teléfono y ESTE navegador (lo rellena
         pintaInstalar). Cuándo sale lo decide el servidor (ver
         adr_instalar_toca en api.php); si cabe en este dispositivo, el
         navegador, sin mandar nada. Una cosa cada vez (04-11): espera a
         que esté firmado el consentimiento, y en una visita en la que
         ha salido «¿Cómo me conociste?» (aunque se conteste), a la
         siguiente. -->
    <section class="caja instalar" id="c-instalar" aria-labelledby="t-instalar" hidden>
      <h2 id="t-instalar">Tenla siempre a mano</h2>
      <div id="in-cuerpo"></div>
      <p class="cn-botones" id="in-botones">
        <button class="enlace-boton" type="button" data-in="luego">Ahora no</button>
        <button class="enlace-boton" type="button" data-in="no">No volver a mostrar</button>
      </p>
      <div class="nota bien" id="in-hecho" tabindex="-1" hidden><p id="in-hecho-t"></p></div>
      <p class="apunte cn-estado" id="in-estado" role="status"></p>
    </section>

    <a class="tarjeta-ir" href="#mis-tareas" id="ir-tareas">
      <span class="t">Mis tareas</span>
      <span class="resumen" id="resumen" role="status"></span>
      <svg class="flecha" viewBox="0 0 24 24" aria-hidden="true"><path d="M9 6l6 6-6 6"/></svg>
    </a>
    <a class="tarjeta-ir" href="#mis-herramientas" id="ir-herramientas">
      <span class="t">Mis herramientas</span>
      <span class="resumen" id="resumen-herr">Lo que tienes siempre a mano.</span>
      <svg class="flecha" viewBox="0 0 24 24" aria-hidden="true"><path d="M9 6l6 6-6 6"/></svg>
    </a>
    <a class="tarjeta-ir" href="#lo-que-vimos" id="ir-vimos">
      <span class="t">Lo que vimos en sesión</span>
      <span class="resumen" id="resumen-vimos">Los resúmenes de cada sesión y tus documentos.</span>
      <svg class="flecha" viewBox="0 0 24 24" aria-hidden="true"><path d="M9 6l6 6-6 6"/></svg>
    </a>

    <a class="tarjeta-ir" href="#evolucion" id="ir-evolucion">
      <span class="t">Tu evolución</span>
      <span class="resumen" id="resumen-evolucion">Aquí verás cómo vas cuando hayas rellenado tus cuestionarios.</span>
      <svg class="flecha" viewBox="0 0 24 24" aria-hidden="true"><path d="M9 6l6 6-6 6"/></svg>
    </a>


    <!-- Pagos (14-10): cada sesión de pago con su botón «Pagar la sesión»
         (Stripe: tarjeta, Apple Pay, Google Pay) o «Pagada ✓». El enlace
         es el mismo que le llega por correo; no hay datos bancarios aquí. -->
    <section class="caja bloque pago" id="c-pago" aria-labelledby="t-pago" hidden>
      <h2 id="t-pago">Pagos</h2>
      <p id="pago-estado" class="apunte">Con tarjeta, Apple Pay o Google Pay. El recibo te llega por correo.</p>
      <div id="pago-lista"></div>
    </section>

    <details class="caja" id="c-accesos">
      <!-- 11-11: con su h2 dentro: lo trabajado y los documentos se fueron a
           «Mi espacio», y sin él el «Añadir a la pantalla de inicio» (h3)
           colgaba directamente del h1. -->
      <summary><h2 class="sum-h">Ajustes y seguridad</h2></summary>
      <p class="apunte">Las últimas entradas en tu cuenta. Si ves una que no
      reconoces, cambia la contraseña y escríbeme cuanto antes. Al cambiarla se cierran las
      demás sesiones.</p>
      <ul id="accesos" class="accesos"></ul>
      <p style="margin-top:14px"><button class="enlace-boton" type="button" id="b-cambiar" aria-expanded="false" aria-controls="f-cambiar">Cambiar la contraseña</button></p>
      <form id="f-cambiar" class="cambiar" hidden novalidate>
        <p class="apunte">Todo lo que tienes aquí se queda como está.</p>
        <input type="email" id="cc-correo" autocomplete="username" hidden aria-hidden="true" tabindex="-1">
        <div class="campo"><label for="cc-actual">La contraseña de ahora</label>
          <input type="password" id="cc-actual" autocomplete="current-password"></div>
        <div class="campo"><label for="cc-1">La nueva</label>
          <input type="password" id="cc-1" autocomplete="new-password" aria-describedby="cc-pista">
          <p class="pista" id="cc-pista">Diez caracteres como mínimo. Tres palabras que no vayan juntas en ninguna frase valen más que una palabra con símbolos.</p></div>
        <div class="campo"><label for="cc-2">La nueva, otra vez</label>
          <input type="password" id="cc-2" autocomplete="new-password"></div>
        <p><button class="boton" id="cc-ok" type="submit">Cambiarla</button></p>
        <p class="apunte">¿No recuerdas la de ahora? <a href="clave.php?olvide=1">Pide un enlace para poner otra</a>.</p>
      </form>
      <p class="apunte" id="cc-estado" role="status"></p>
      <!-- La misma explicación que el aviso de arriba, siempre aquí, para
           quien lo cerró. No sale si Adrián lo ha apagado para esta
           persona. -->
      <div class="aj-instalar" id="aj-instalar" hidden>
        <h3>Añadir a la pantalla de inicio</h3>
        <div id="aj-instalar-cuerpo"></div>
      </div>
    </details>
  </div>

  <!-- ========================== MI ESPACIO ========================== -->
  <!-- 11-11: tres apartados, porque mezclados en una lista eran cuatro cosas
       distintas con la misma cara de «pendiente»:
         Mis tareas         lo que pide hacer algo (y solo eso cuenta);
         Mis herramientas   lo que se tiene a mano, sin estado ni «pendiente»;
         Lo que vimos       los resúmenes, los documentos y los recordatorios
                            de lo acordado, para leer.
       Qué va en cada uno lo dice el catálogo (`seccion` y `frecuencia`) y,
       para lo que solo sabe el Mac (qué tarea es para leer, de qué sesión
       es), el «orden» sellado a su clave: lo aplica este navegador. La
       pestaña conserva su dirección (#tareas). -->
  <div class="pestana" id="p-tareas" data-p="tareas" hidden>
    <h1>Mi espacio</h1>
    <section class="caja bloque apartado" id="c-tareas" aria-labelledby="t-tareas">
      <h2 tabindex="-1" id="t-tareas">Mis tareas <span class="cuenta" id="cuenta-tareas"></span></h2>
      <!-- 12-11: un texto fijo bajo cada título (Adrián): qué es cada
           apartado y, aquí, que son pocas a propósito. -->
      <p class="apunte bajo-titulo">Lo que acordamos hasta la próxima sesión. Como mucho dos cosas: mejor poco y hecho que mucho y a medias. Si una semana no puedes, no pasa nada: lo hablamos en la sesión.</p>
      <p class="apunte" id="resumen-tareas"></p>
      <div id="tareas"></div>
      <!-- 01-12: lo de practicar de semanas que ya pasaron: plegado, sin
           contar, con lo que escribió (se sigue abriendo). -->
      <details class="plegable" id="c-semanas-ant" data-plegable="semanas-ant" hidden>
        <summary><span id="t-semanas-ant">De semanas anteriores</span></summary>
        <p class="apunte">Lo que acordamos otras semanas y lo que escribiste. Ya no cuenta como pendiente: puedes abrirlo y seguir cuando quieras.</p>
        <div id="semanas-ant"></div>
      </details>
      <!-- Lo hecho, plegado y abajo: nunca la lista entera arriba. -->
      <details class="plegable" id="c-hechas" data-plegable="hechas">
        <summary><span id="t-hechas">Hechas</span></summary>
        <div id="hechas"></div>
      </details>
      <!-- 12-11: lo archivado, para releerlo: cerrado, sin contar y sin
           nada que hacer (solo «Ver lo que escribí»). -->
      <details class="plegable" id="c-anteriores" data-plegable="anteriores" hidden>
        <summary><span id="t-anteriores">Tareas anteriores</span></summary>
        <p class="apunte">Las que ya no tienes pautadas, con lo que escribiste. Solo para releer.</p>
        <div id="anteriores"></div>
      </details>
    </section>

    <!-- Herramientas: lo que se rellena o se lee y se GUARDA (plan de
         seguridad, la caja para bajar la intensidad, la rueda). No son
         pruebas ni tareas: no tienen estado, no puntúan y no se «completan».
         El plan de seguridad, el primero, con el 024 y el 112 a la vista. -->
    <section class="caja bloque apartado" id="c-herramientas" aria-labelledby="t-herr">
      <h2 tabindex="-1" id="t-herr">Mis herramientas</h2>
      <p class="apunte bajo-titulo">Para consultar cuando las necesites. No son deberes: no hay que entregarlas ni marcarlas como hechas.</p>
      <div id="herr-zona">
        <div id="herramientas"></div>
        <!-- 04-11: «Para cuando lo necesites»: las pocas herramientas que el
             catálogo marca `abierta`, para cualquier cuenta y sin asignarlas.
             Las que ya te mandé salen arriba, no aquí otra vez. Plegada. -->
        <details class="plegable" id="c-biblioteca" data-plegable="biblioteca" hidden>
          <summary><span id="t-bib">Para cuando lo necesites</span></summary>
          <p class="apunte">Herramientas que puedes abrir cuando quieras, sin esperar a que te las mande. Lo que apuntes me llega igual.</p>
          <div id="biblioteca"></div>
        </details>
      </div>
    </section>

    <section class="caja bloque apartado" id="c-sesion" aria-labelledby="t-sesiones">
      <h2 tabindex="-1" id="t-sesiones">Lo que vimos en sesión</h2>
      <p class="apunte bajo-titulo">Recordatorios de lo que hablamos. Solo para leer.</p>
      <div id="vimos-zona">
        <div id="sesiones" class="sesiones"></div>
        <h3 class="sub-apartado" id="t-docs">Documentos</h3>
        <div id="documentos"></div>
        <!-- 29-12: lo que autorizó en el v3, para retirarlo cuando quiera. -->
        <div id="mis-permisos" hidden>
          <h3 class="sub-apartado" id="t-permisos" tabindex="-1">Mis permisos</h3>
          <div id="mis-permisos-l"></div>
          <p class="apunte" id="mis-permisos-e" role="status"></p>
        </div>
      </div>
    </section>

    <!-- 04-11: «Me interesaría trabajar…»: dice un tema y lo hablamos en
         la próxima sesión. Lo que se manda lo decido yo. -->
    <!-- 30-12: la libreta. «Me interesaría trabajar…» vive ahora con ella:
         eran dos puertas para lo mismo, qué llevar a la próxima sesión. -->
    <section class="caja bloque" id="c-libreta" aria-labelledby="t-libreta">
      <h2 id="t-libreta">Mi libreta</h2>
      <p class="apunte" id="lb-resumen">Para apuntar lo que no quieras olvidar. Yo no puedo leerla.</p>
      <p class="cn-botones"><button class="boton suave" type="button" id="b-libreta">Abrir mi libreta</button>
      <button class="enlace-boton" type="button" id="b-temas" hidden>Elegir un tema de una lista</button></p>
    </section>
  </div>

  <!-- =========================== EVOLUCIÓN ========================== -->
  <div class="pestana" id="p-evolucion" data-p="evolucion" hidden>
    <h1>Tu evolución</h1>
    <p class="apunte">Lo que dicen tus cuestionarios con el tiempo. Cada
    gráfica es uno, con su escala; no se comparan entre sí.</p>
    <!-- Mis objetivos: los que elegimos juntos, con su línea de 0 a 10
         (lo que tú valoras cada semana) y lo que ha ido cambiando. Lo
         publica el Mac, sellado («objetivos»); sin él no se enseña. -->
    <section class="caja bloque" id="c-objetivos" aria-labelledby="t-obj" hidden>
      <h2 id="t-obj">Mis objetivos</h2>
      <p class="foco" id="ob-foco" hidden></p>
      <div id="objetivos"></div>
    </section>
    <section class="caja bloque" id="c-progreso" aria-label="Tus gráficas">
      <div id="progreso"></div>
    </section>
  </div>

  <!-- =========================== MENSAJES =========================== -->
  <div class="pestana" id="p-mensajes" data-p="mensajes" hidden>
    <h1>Mensajes</h1>
    <section class="caja bloque" id="c-mensajes" aria-label="Escribirme">
      <!-- 11-11: la conversación, en su ventana (lo último abajo, junto a
           donde se escribe), con su propio scroll para no empujar el cuadro
           de escribir fuera de la pantalla cuando hay muchos. -->
      <div id="hilo" class="hilo" role="log" aria-label="Nuestra conversación"></div>
      <div class="campo escribir">
        <label for="m-texto">Lo que quieras contarme</label>
        <!-- 30-12 (decisión de Adrián): fijo, igual para todos y siempre a la
             vista. No cambia con lo que se escribe, por si alguien mira la
             pantalla. Ni «escribiendo…» ni «leído» (11-11). -->
        <p class="pista" id="m-pista"><strong>Los mensajes no se leen al momento y no son para urgencias.</strong>
        Contesto en horario de consulta. Llama al <a href="tel:112">112</a> si estás en peligro (también fuera de España);
        <a href="tel:024">024</a> si piensas en hacerte daño; <a href="tel:016">016</a> si hay violencia contra una mujer (puede quedar en las llamadas del móvil: bórrala).</p>
        <textarea id="m-texto" rows="4" aria-describedby="m-pista"></textarea>
      </div>
      <div class="adjuntar">
        <label class="boton suave" for="m-archivo">Adjuntar un archivo</label>
        <input type="file" id="m-archivo" accept="image/*,application/pdf,.doc,.docx,.txt">
        <span class="apunte" id="m-archivo-nombre">Foto, PDF o documento, hasta 15 MB. Va cifrado.</span>
      </div>
      <p><button class="boton" id="m-enviar" type="button">Enviar</button>
      <span class="apunte" id="m-estado" role="status"></span></p>
    </section>
  </div>

  <!-- Actualizar y salir, en todos los apartados: alguien en un
       portátil compartido tiene que poder cerrar su cuenta desde donde
       esté. -->
  <p class="pie-panel">
    <button class="enlace-boton" id="refrescar" type="button">Actualizar</button>
    <span class="apunte" id="panel-estado" role="status"></span>
    <a class="salir" href="salir.php">Salir de mi cuenta</a>
  </p>
</section>

<section id="v-doc" class="vista" hidden>
  <p class="etiqueta" id="doc-clase">Documento</p>
  <h1 id="doc-titulo">…</h1>
  <div class="caja doc-caja"><div id="doc-cuerpo"></div>
    <div class="doc-firma" id="doc-firma" hidden>
      <div id="doc-firma-d" hidden></div>
      <div id="doc-firma-t"></div>
      <p class="apunte" id="doc-firma-h"></p>
    </div>
  </div>
  <!-- 30-12: solo en los resúmenes de sesión. Va a su libreta. -->
  <form class="caja plana" id="f-llevo" hidden novalidate>
    <div class="campo"><label for="ll-texto">¿Con qué te quedas de esta sesión?</label>
      <p class="pista" id="ll-pista">En tus palabras; con una frase basta. Va a tu libreta y yo no puedo leerlo.
  Lo que apuntes aquí no me llega y no recibo ningún aviso, tampoco si estás mal.
  Llama al <a href="tel:112">112</a> si estás en peligro (también fuera de España);
  <a href="tel:024">024</a> si piensas en hacerte daño; <a href="tel:016">016</a> si hay violencia contra una mujer (puede quedar en las llamadas del móvil: bórrala).</p>
      <textarea id="ll-texto" rows="2" maxlength="2000" autocomplete="off" aria-describedby="ll-pista"></textarea></div>
    <p class="cn-botones"><button class="boton suave" type="submit" id="ll-guardar">Guardar en mi libreta</button>
    <span class="apunte" id="ll-estado" role="status"></span></p>
  </form>
  <p><button class="boton suave" id="doc-imprimir" type="button" hidden>Guardar o imprimir una copia</button></p>
  <p><button class="enlace-boton" id="doc-volver" type="button">← Volver</button></p>
</section>

<section id="v-valorar" class="vista" hidden>
  <p class="etiqueta">Tus objetivos</p>
  <h1 id="vo-titulo">¿Cuánto has avanzado?</h1>
  <p class="apunte">Para cada objetivo, de 0 (nada todavía) a 10 (conseguido). No hay
  respuestas buenas ni malas: es tu valoración de esta semana.</p>
  <div class="caja"><div id="vo-items"></div></div>
  <p>
    <button class="boton" id="vo-enviar" type="button">Enviar</button>
    <button class="enlace-boton" id="vo-volver" type="button">← Volver</button>
    <span class="apunte" id="vo-estado" role="status"></span>
  </p>
</section>

<!-- 10-12: el cuestionario personal (nota de Offline del 24-11). Sus
     frases, con sus palabras, van selladas; aquí se abren con su llave. -->
<section id="v-personal" class="vista" hidden>
  <p class="etiqueta">Antes de la sesión</p>
  <h1 id="cp-titulo">Tu cuestionario personal</h1>
  <p class="apunte" id="cp-enunciado"></p>
  <div id="cp-items"></div>
  <p>
    <button class="boton" id="cp-enviar" type="button">Enviar</button>
    <button class="enlace-boton" id="cp-volver" type="button">← Volver</button>
  </p>
  <p class="apunte" id="cp-estado" role="status"></p>
</section>

<section id="v-deber" class="vista" hidden>
  <p class="etiqueta">Tarea</p>
  <h1 id="d-titulo">…</h1>
  <div class="caja"><div id="d-cuerpo"></div></div>
  <p>
    <button class="boton" id="d-hecho" type="button">Marcar como hecha</button>
    <button class="enlace-boton" id="d-volver" type="button">← Volver</button>
  </p>
</section>

<section id="v-firmar" class="vista" hidden>
  <p class="etiqueta">Documento para firmar</p>
  <h1 id="s-titulo">…</h1>
  <div class="caja"><div id="s-cuerpo"></div></div>

  <!-- Los campos no van en la página: se piden al servidor con la sesión
       iniciada, al ir a firmar (ver traeCI). -->
  <form class="caja ci" id="s-datos" hidden novalidate autocomplete="on"></form>

  <div class="caja">
    <h2 class="ci-t" id="s-firma-t">Firma</h2>
    <!-- 29-12: lo que ha marcado arriba, a la vista justo antes de firmar. -->
    <div class="s-marcado" id="s-marcado" hidden>
      <p id="s-marcado-t"><strong>Lo que has marcado</strong></p>
      <ul id="s-marcado-l" aria-labelledby="s-marcado-t"></ul>
      <p><button class="enlace-boton" type="button" id="s-marcado-ir">Cambiarlo</button></p>
    </div>
    <p id="s-dudas" hidden>No hace falta que firmes nada. Me llega un mensaje tuyo que dice «Quiero hablar contigo antes de empezar», y se queda en tus Mensajes.</p>
    <div id="s-pide">
    <p class="apunte" id="s-firma-a">Para firmarlo, escribe tu nombre y apellidos tal
    como aparecen en tu DNI. Queda registrada la fecha y la hora.</p>
    <div class="campo">
      <label for="s-nombre">Nombre y apellidos</label>
      <input type="text" id="s-nombre" autocomplete="name">
    </div>
    <div class="campo" id="s-clave-c" hidden>
      <label for="s-clave">Tu contraseña de esta cuenta</label>
      <input type="password" id="s-clave" autocomplete="current-password">
      <p class="pista">Para confirmar que eres tú quien firma.</p>
    </div>
    </div>
    <p><button class="boton" id="s-firmar" type="button">Firmar</button>
    <button class="enlace-boton" id="s-volver" type="button">← Volver</button></p>
    <p class="apunte" id="s-estado" role="status" aria-live="polite"></p>
  </div>
</section>

<section id="v-tarea" class="vista" hidden>
  <p class="etiqueta">Cuestionario</p>
  <h1 id="t-titulo">…</h1>
  <!-- 04-11: para qué te lo pido, en una o dos frases (`para_que`, del
       catálogo), y luego la consigna de siempre. El título es el que ve
       el paciente (`titulo_paciente`); el técnico, pequeño, al final. -->
  <p class="para-que" id="t-para" hidden></p>
  <!-- El enunciado (20-10). Iba en gris, como un apunte, y una persona
       nos contó que se lo saltó en sus tres primeros cuestionarios: leyó
       el título y fue directa a la pregunta 1, que era lo primero en
       negrita. Lo que dice cómo contestar (el periodo, la escala) tiene
       que ser lo más visible después del título, no lo menos. -->
  <div class="enunciado" id="t-enunciado" hidden>
    <p class="enunciado-t">Antes de empezar, lee esto</p>
    <p id="t-instrucciones" hidden></p>
    <p id="t-cabecera" hidden></p>
  </div>
  <p class="apunte" id="t-pista" hidden></p>
  <p class="sin-malas" id="t-sinmal">No hay respuestas buenas ni malas: marca lo que más se parezca a cómo estás.</p>

  <div class="progreso-barra" role="progressbar" aria-label="Preguntas contestadas"
       aria-valuemin="0" aria-valuemax="1" aria-valuenow="0" id="t-barra">
    <i style="width:0%" id="t-barra-i"></i>
  </div>
  <p class="apunte" id="t-cuenta"></p>

  <form id="t-form">
    <div id="t-items"></div>
    <div id="t-extra"></div>
    <p style="margin-top:22px">
      <button class="boton" id="t-enviar" type="submit">Enviar</button>
      <button class="enlace-boton" id="t-luego" type="button">Seguir en otro momento</button>
    </p>
    <!-- 29-12: si deja alguna en blanco, se pregunta UNA vez. Dejarla en
         blanco vale: solo se comprueba que fue a propósito. -->
    <div class="nota info t-huecos" id="t-huecos" tabindex="-1" hidden>
      <p id="t-huecos-t"></p>
      <p class="ra-botones"><button class="boton suave" type="button" id="t-huecos-ir">Ir a la pregunta</button>
      <button class="boton suave" type="button" id="t-huecos-si">Enviar así</button></p>
    </div>
    <p class="apunte" id="t-estado" role="status"></p>
    <!-- El aviso de derechos que exige la licencia de algunos
         instrumentos (el CORE-10: CC BY-NC-ND). Lo trae la plantilla;
         sin él, ese cuestionario no se puede usar. -->
    <p class="apunte tecnico" id="t-tecnico" hidden></p>
    <p class="apunte copyright" id="t-copyright" hidden></p>
  </form>
</section>

<!-- «Me interesaría trabajar…» (04-11). Un tema de la lista (uno), una
     caja de texto (obligatoria con «Otra cosa») y el aviso de que esto no
     es para urgencias, a la vista. Sale sellado al Mac; sin correo. -->
<section id="v-interes" class="vista" hidden>
  <p class="etiqueta">Para la próxima sesión</p>
  <h1 id="i-titulo">Me interesaría trabajar…</h1>
  <p id="i-explicacion"></p>
  <p class="apunte">Lo leo en mi horario de consulta, no al momento. Si lo envías con poco tiempo, lo vemos en la sesión.</p>
  <div class="auxilio"><p id="i-aviso"></p></div>
  <form id="i-form" novalidate>
    <fieldset class="i-temas">
      <legend>Elige un tema</legend>
      <div id="i-temas"></div>
    </fieldset>
    <div class="campo">
      <label for="i-texto" id="i-texto-l">Si quieres, cuéntamelo en pocas palabras (opcional)</label>
      <textarea id="i-texto" rows="4" maxlength="500" autocomplete="off"></textarea>
    </div>
    <p class="cn-botones">
      <button class="boton" type="submit" id="i-enviar">Enviar</button>
      <button class="enlace-boton" type="button" id="i-volver">← Volver</button>
    </p>
    <p class="apunte" id="i-estado" role="status"></p>
  </form>
  <div class="nota bien" id="i-hecho" tabindex="-1" hidden><p id="i-hecho-t"></p>
    <p><button class="enlace-boton" type="button" id="i-volver2">← Volver</button></p></div>
</section>

<!-- 30-12: dos preguntas cortas, tras una sesión o después del alta. Lo que
     contesta sale como un mensaje normal, sellado al Mac. -->
<section id="v-preguntas" class="vista" hidden>
  <p class="etiqueta" id="pg-et"></p>
  <h1 id="pg-t"></h1>
  <p id="pg-intro"></p>
  <form id="pg-form" novalidate>
    <div id="pg-items"></div>
    <div class="campo"><label for="pg-libre" id="pg-libre-l"></label>
      <textarea id="pg-libre" rows="3" maxlength="2000" autocomplete="off" aria-describedby="pg-pie"></textarea></div>
    <p id="pg-hablar-p" hidden><label class="lb-marca"><input type="checkbox" id="pg-hablar"><span>Me gustaría que habláramos.</span></label></p>
    <p class="apunte" id="pg-pie"><strong>Los mensajes no se leen al momento y no son para urgencias.</strong>
      Llama al <a href="tel:112">112</a> si estás en peligro (también fuera de España);
      <a href="tel:024">024</a> si piensas en hacerte daño; <a href="tel:016">016</a> si hay violencia contra una mujer (puede quedar en las llamadas del móvil: bórrala).</p>
    <p class="cn-botones"><button class="boton" type="submit" id="pg-enviar">Enviar</button>
    <span class="apunte" id="pg-estado" role="status"></span></p>
  </form>
  <!-- Después de contestar tras el alta, igual para todas las respuestas. El
       plazo lo decide Adrián; mientras, el fin de terapia está apagado. -->
  <div class="auxilio" id="pg-gracias" role="status" tabindex="-1" hidden>
    <p><strong>Gracias por contestarme.</strong> No lo leo al momento. Si me has dicho que estás muy mal o que quieres que hablemos,
    te contesto, como muy tarde, el siguiente día laborable.</p>
    <p>Llama al <a href="tel:112">112</a> si estás en peligro (también fuera de España);
    <a href="tel:024">024</a> si piensas en hacerte daño; <a href="tel:016">016</a> si hay violencia contra una mujer (puede quedar en las llamadas del móvil: bórrala).</p>
  </div>
  <p><button class="enlace-boton" type="button" id="pg-volver">← Volver</button></p>
</section>

<!-- Mi libreta (30-12). Un bloque sellado a su propia clave: nadie más lo
     abre. Lo que marca y manda sale como un mensaje normal. -->
<section id="v-libreta" class="vista" hidden>
  <p class="etiqueta">Para ti</p>
  <h1>Mi libreta</h1>
  <p>Apunta lo que no quieras olvidar. <strong>Yo no puedo leerla.</strong> Antes de la sesión,
  marca lo que quieras contarme y mándamelo; lo demás se queda aquí. Puede verla quien tenga
  tu contraseña o tu móvil con la cuenta abierta.</p>
  <p class="nota info" id="lb-fijo">Lo que apuntes aquí no me llega y no recibo ningún aviso, tampoco si estás mal.
  Llama al <a href="tel:112">112</a> si estás en peligro (también fuera de España);
  <a href="tel:024">024</a> si piensas en hacerte daño; <a href="tel:016">016</a> si hay violencia contra una mujer (puede quedar en las llamadas del móvil: bórrala).</p>
  <div class="nota ojo" id="lb-cerrada" hidden><p>Lo que tenías apuntado se cerró con tu contraseña anterior y ya no se
  puede abrir. Lo próximo que guardes empieza una libreta nueva.</p></div>
  <form id="lb-form" novalidate>
    <div class="campo">
      <label for="lb-texto" id="lb-texto-l">Para la próxima sesión</label>
      <div class="lb-ideas" id="lb-ideas" role="group" aria-label="Si no sabes por dónde empezar"></div>
      <textarea id="lb-texto" rows="3" maxlength="2000" autocomplete="off"></textarea>
    </div>
    <p class="cn-botones"><button class="boton" type="submit" id="lb-guardar">Guardar</button>
    <button class="enlace-boton" type="button" id="lb-dejar" hidden>Dejarlo como estaba</button>
    <span class="apunte" id="lb-estado" role="status"></span></p>
  </form>
  <section aria-labelledby="lb-h1">
    <h2 id="lb-h1">Lo que tengo apuntado</h2>
    <ul class="lb-lista" id="lb-notas"></ul>
    <div id="lb-manda" hidden>
      <p><button class="boton" type="button" id="lb-mandar" disabled>Marca lo que quieras enviarme</button></p>
      <p class="apunte">Me llega como un mensaje. Lo leo en mi horario de consulta, no al momento. Si lo envías con poco tiempo, lo vemos en la sesión.</p>
    </div>
    <p class="apunte" id="lb-m-estado" role="status"></p>
  </section>
  <section aria-labelledby="lb-h2" id="lb-llevo" hidden>
    <h2 id="lb-h2">Lo que me llevo</h2>
    <p class="apunte">Lo que has escrito tras leer cada resumen.</p>
    <ul class="lb-lista" id="lb-llevos"></ul>
  </section>
  <p class="cn-botones" id="lb-copia" hidden><button class="enlace-boton" type="button" id="lb-copiar">Copiar todo</button>
  <span class="apunte" id="lb-c-estado" role="status"></span></p>
  <p><button class="enlace-boton" type="button" id="lb-volver">← Volver</button></p>
</section>

<section id="v-herr" class="vista" hidden>
  <p class="etiqueta" id="h-etiqueta">Herramienta</p>
  <h1 id="h-titulo">…</h1>
  <p class="apunte" id="h-subtitulo"></p>
  <!-- 04-11: las herramientas con `ayuda: "respiracion-guiada"` (respirar,
       bajar la intensidad, el diario de crisis) abren encima el círculo de
       adricamente.com/herramientas/respiracion/. No guarda ni envía nada. -->
  <p class="h-ayuda" id="h-ayuda" hidden><button class="boton suave" type="button" id="b-respira">Respirar conmigo</button></p>
  <!-- 10-12: el audio guiado (si el portal tiene el archivo) y la cuenta
       atrás del temporizador, que se queda arriba al bajar por la ficha. -->
  <p class="h-ayuda" id="h-audio" hidden></p>
  <div class="temporizador" id="h-temp" hidden></div>
  <!-- Con riesgo (el plan de seguridad), el 024 y el 112 van arriba y
       abajo de TODA la pantalla, y también en el PDF. -->
  <div class="auxilio h-riesgo" hidden>
    <p><strong>Si ahora mismo no puedes mantenerte a salvo, llama al
    024</strong> (atención a la conducta suicida, 24 horas, gratuito)
    <strong>o al 112</strong>, o ve a urgencias. Fuera de España, al 112.</p>
  </div>
  <form id="h-form" autocomplete="off">
    <div id="h-cuerpo"></div>
    <p style="margin-top:22px" id="h-botones">
      <button class="boton" id="h-enviar" type="submit">Enviar</button>
      <button class="boton suave" id="h-guardar" type="button" hidden>Guardar y seguir otro día</button>
      <button class="boton suave" id="h-leido" type="button" hidden>Ya lo he leído</button>
      <button class="boton suave" id="h-pdf" type="button">Descargar en PDF</button>
      <button class="boton suave" id="h-todo" type="button" hidden>Todo en PDF</button>
      <button class="enlace-boton" id="h-volver" type="button">← Volver</button>
    </p>
    <p class="apunte" id="h-estado" role="status"></p>
    <!-- Dónde está ya lo escrito (04-11): «sin guardar todavía», «en tu
         cuenta». Cambia como mucho una vez por minuto: no se anuncia en
         cada tecla. -->
    <p class="apunte guardado-h" id="h-guardado" aria-live="polite"></p>
  </form>
  <div class="auxilio h-riesgo" hidden>
    <p><strong>024</strong> · atención a la conducta suicida, 24 horas,
    gratuito, solo en España. <strong>112</strong> · emergencias, también en el resto de la Unión Europea.</p>
  </div>
</section>

<!-- 29-12: el aviso de los permisos (encargo de Legal). Los dos botones,
     iguales, y ninguno marcado de entrada: el foco va al texto. -->
<dialog id="permisos-dialogo" class="rueda-dialogo permisos-dialogo" role="alertdialog" aria-labelledby="pd-t" aria-describedby="pd-x">
  <h2 id="pd-t" tabindex="-1"></h2>
  <p id="pd-x"></p>
  <div class="pd-botones">
    <button class="boton suave" type="button" id="pd-si"></button>
    <button class="boton suave" type="button" id="pd-no"></button>
  </div>
</dialog>

<!-- La rueda de las emociones, a mano desde cualquier casilla donde se
     escribe una emoción (25-10). «Usar» pone la palabra en esa casilla. -->
<dialog id="rueda-dialogo" class="rueda-dialogo" aria-labelledby="rd-t">
  <div class="rd-cab">
    <h2 id="rd-t">La rueda de las emociones</h2>
    <button class="enlace-boton" type="button" id="rd-cerrar">Cerrar</button>
  </div>
  <div id="rd-cuerpo"></div>
</dialog>

<!-- Respirar conmigo (04-11): el mismo círculo y el mismo 5-4-3-2-1 que la
     página pública de respiración, encima de la herramienta. Nada se
     guarda ni se envía; al cerrarlo se vuelve donde se estaba. -->
<dialog id="respira-dialogo" class="rueda-dialogo respira-dialogo" aria-labelledby="rs-t">
  <div class="rd-cab">
    <h2 id="rs-t">Respirar conmigo</h2>
    <button class="enlace-boton" type="button" id="rs-cerrar">Cerrar</button>
  </div>
  <p class="apunte">Suelta el aire más largo de lo que lo tomas. Elige una y sigue el círculo con la vista: dos minutos bastan.</p>
  <div class="respira" id="respira">
    <div class="respira-modos" role="group" aria-label="Elige cómo respirar">
      <button type="button" data-modo="lenta" aria-pressed="true">Respiración lenta (4 y 6)</button>
      <button type="button" data-modo="suspiro" aria-pressed="false">Suspiro cíclico</button>
    </div>
    <div class="respira-circulo" aria-hidden="true"></div>
    <p class="respira-fase" aria-live="polite">Cuando quieras</p>
    <p class="respira-cuenta">Dos minutos bastan para empezar.</p>
    <div class="respira-acciones"><button type="button" class="principal" id="rs-boton">Empezar</button></div>
  </div>
  <p class="apunte">Si al respirar te mareas o te pones más nerviosa o nervioso, para y ánclate en lo que tienes delante:</p>
  <div class="anclaje" id="anclaje" aria-live="polite">
    <p class="an-n"></p>
    <h3 class="an-t" tabindex="-1"></h3>
    <p class="an-d"></p>
    <div class="acciones">
      <button type="button" data-a="ant">Anterior</button>
      <button type="button" class="principal" data-a="sig">Siguiente</button>
    </div>
  </div>
</dialog>

<!-- Lo que se imprime: una copia estática, con lo escrito como texto.
     Las casillas de un formulario se imprimen mal (se cortan, salen
     vacías en algunos navegadores); esto no. -->
<div id="h-imprimir" class="solo-impresion" aria-hidden="true"></div>
HTML;

$guion = adr_sodio() . <<<'HTML'
<script type="module">
import { listo, entrarConServidor, abrirDelMac, sellarHaciaElMac, vigilarSesion, olvidarPrivada, cambiarContrasena }
  from './cripto.js';

/* --- Lo que se queda aquí dentro y no sale ---------------------------
   `privada` es la clave del paciente. No se escribe en localStorage ni
   en sessionStorage ni en una cookie: vive en esta variable mientras
   la pestaña esté abierta y se borra al salir, al cerrarla y tras un
   rato sin tocar nada.

   Dicho lo que es, sin venderlo de más: no es una garantía fuerte.
   JavaScript puede haber dejado copias que no controlamos, y quien
   tenga el aparato desbloqueado tiene problemas mayores que éste.
   Reduce la ventana; no la cierra. */
let privada = null;
let POR_TIEMPO = false;   // 29-12: se está cerrando por no tocar nada
let miPublica = null;
let miV = null;
let macPublica = null;
let miCod = null;
let miCorreo = null;   /* para volver a pedir la contraseña al firmar el consentimiento */
let DOCS = [];        /* los documentos de la última vuelta del panel */

const $ = (id) => document.getElementById(id);
const VISTAS = ['v-entrar', 'v-panel', 'v-doc', 'v-tarea', 'v-deber', 'v-firmar', 'v-herr', 'v-valorar', 'v-interes', 'v-personal', 'v-libreta', 'v-preguntas'];
let PLAN = null;   // id de su plan de seguridad enviado, si tiene
let HERR_FILAS = {};      // id de tarea → su fila del panel (modo, recordatorio…)
let PLAN_TAREA = null;    // su plan de seguridad vivo, si lo tiene
/* 04-11: el consentimiento pendiente, {falta, id, titulo} (CI, sin P,
   es la lista de casillas del formulario). Con falta, lo que se rellena espera al
   consentimiento (el servidor lo corta igual: adr_ci_corta). */
let CIP = { falta: false, id: null, titulo: null, pausa: false, cierra: false };
/* 28-12: lo que espera. Sin firma, todo lo que se rellena; con el
   consentimiento en pausa, todo menos los cuestionarios. El servidor lo
   corta igual (adr_ci_cierra). */
const cerradaCI = (t) => !!t.rellenable && (CIP.falta
  || (!!CIP.cierra && !['cuestionario', 'cuestionario_personal'].includes(t.tipo)));
/* --- El «atrás» del móvil dentro de una pantalla (29-12, auditoría) -------
   Abrir una herramienta, un cuestionario o un documento no cambia la
   dirección, así que «atrás» no hacía nada la primera vez y a la segunda
   salía de la página: la llave se borra y hay que volver a entrar. Ahora,
   al abrir una se apunta un paso en el historial, y «atrás» hace lo mismo
   que su botón «Volver». Al volver con el botón, ese paso se quita. */
const VOLVER = { 'v-doc': 'doc-volver', 'v-tarea': 't-luego', 'v-deber': 'd-volver', 'v-firmar': 's-volver', 'v-herr': 'h-volver',
                 'v-valorar': 'vo-volver', 'v-interes': 'i-volver', 'v-personal': 'cp-volver', 'v-libreta': 'lb-volver', 'v-preguntas': 'pg-volver' };
let DENTRO = false;       // hay un paso apuntado por una pantalla abierta
let SOLTANDO = false;     // el paso se está quitando desde aquí: no es la persona
let A_INICIO = false;     // el logo: al soltarlo, a «Hoy»
/* La altura la pone `ver` (arriba del todo). Si la pusiera el navegador al
   quitar el paso, tras enviar un cuestionario la ayuda del 024 quedaba
   fuera de la pantalla: se vio en la captura, no en la prueba. */
try { history.scrollRestoration = 'manual'; } catch (_) {}
function ver(cual) {
  if (VOLVER[cual] && !DENTRO) { DENTRO = true; history.pushState({ dentro: true }, '', location.href); }
  else if (!VOLVER[cual] && DENTRO) { DENTRO = false; SOLTANDO = true; history.back(); }
  VISTAS.forEach(v => { $(v).hidden = (v !== cual); });
  /* La ayuda urgente está en todas las pantallas de la cuenta; el
     botón del plan, solo si hay plan. */
  $('plan-fijo').hidden = (cual === 'v-entrar');
  $('volver-arriba').hidden = !VOLVER[cual];
  $('b-plan').hidden = !(PLAN || PLAN_TAREA);
  window.scrollTo(0, 0);
}
function falla(t) { $('mal-t').textContent = t; $('mal').hidden = false; }

/* --- Los cuatro apartados ----------------------------------------------
   Pestañas con dirección propia (#inicio, #tareas, #evolucion,
   #mensajes). Cambiar de una a otra no recarga nada —la llave sigue en
   memoria— y el «atrás» del móvil vuelve a la anterior. */
const PESTANAS = ['inicio', 'tareas', 'evolucion', 'mensajes'];
/* 11-11: las tarjetas de «Hoy» llevan a un apartado de «Mi espacio»
   (#mis-herramientas…): se abre la pestaña y se baja hasta él. */
const APARTADOS = { 'mis-tareas': 'c-tareas', 'mis-herramientas': 'c-herramientas', 'lo-que-vimos': 'c-sesion' };
function pestana(p) {
  if (APARTADOS[p]) {
    const destino = APARTADOS[p];
    pestana('tareas');
    requestAnimationFrame(() => { const x = $(destino); if (x) { x.scrollIntoView({ block: 'start' }); x.querySelector('h2').focus({ preventScroll: true }); } });
    return;
  }
  if (!PESTANAS.includes(p)) p = 'inicio';
  document.querySelectorAll('.pestana').forEach(x => { x.hidden = (x.dataset.p !== p); });
  document.querySelectorAll('#pestanas a').forEach(a => {
    if (a.dataset.p === p) a.setAttribute('aria-current', 'page');
    else a.removeAttribute('aria-current');
  });
  /* 11-11: lo que se pintó con la pestaña escondida no se pudo medir: las
     ventanas de «Mi espacio», y la conversación, que se abre en lo último. */
  requestAnimationFrame(() => {
    if (typeof VENTANAS !== 'undefined') VENTANAS.forEach(z => altoVentana(z));
    if (p === 'mensajes') hiloAlFinal();
  });
}
const pulsaVolver = () => { const v = VISTAS.find(x => VOLVER[x] && !$(x).hidden); if (v) $(VOLVER[v]).click(); else panel(); };
$('b-volver-arriba').addEventListener('click', pulsaVolver);
window.addEventListener('popstate', () => {
  if (SOLTANDO) {
    SOLTANDO = false;
    if (A_INICIO) { A_INICIO = false; history.replaceState(null, '', '#inicio'); pestana('inicio'); }
    return;
  }
  if (!DENTRO) return;
  /* Una ventana encima (la rueda, respirar, el aviso de los permisos):
     «atrás» cierra la ventana y se queda donde estaba. */
  const dlg = document.querySelector('dialog[open]');
  if (dlg) { history.pushState({ dentro: true }, '', location.href); dlg.close(); return; }
  DENTRO = false;
  pulsaVolver();
});
window.addEventListener('hashchange', () => {
  if ($('v-panel').hidden) return;
  const h = location.hash.slice(1);
  if (!APARTADOS[h]) window.scrollTo(0, 0);
  pestana(h);
});

async function api(a, d) {
  const o = d ? { method: 'POST', headers: { 'content-type': 'application/json' },
                  body: JSON.stringify(d) }
              : { method: 'GET' };
  let r;
  try { r = await fetch('api.php?a=' + a, o); }
  catch (_) { avisaRed('Sin conexión.'); throw new Error('SIN_RED'); }
  const j = await r.json().catch(() => ({}));
  if (r.status < 500) avisaRed(null);
  return { ok: r.ok, estado: r.status, j };
}
/* Una tira fija mientras no haya conexión. No dice «no se ha guardado»
   porque no se sabe: la respuesta pudo perderse a la vuelta. */
function avisaRed(que) {
  const t = $('sin-red');
  if (!que) { t.hidden = true; return; }
  t.hidden = false;
  t.innerHTML = '<p><strong></strong> Puede que lo último no se haya guardado ni enviado. No cierres esta página: vuelve a intentarlo en un momento.</p>';
  t.querySelector('strong').textContent = que;
}
window.addEventListener('online', () => avisaRed(null));
/* Lo que no recogía nadie: la tira ya lo ha dicho. */
window.addEventListener('unhandledrejection', (ev) => { if (ev.reason && ev.reason.message === 'SIN_RED') ev.preventDefault(); });

/* --- Entrar ---------------------------------------------------------- */
$('f-entrar').addEventListener('submit', async (ev) => {
  ev.preventDefault();
  $('mal').hidden = true;
  $('b-entrar').disabled = true;
  const correo = $('correo').value.trim();
  const clave = $('clave').value;

  try {
    await listo();

    /* La sal. El servidor SIEMPRE devuelve una, exista la cuenta o no:
       si contestara «ese correo no existe» estaría diciendo quién está
       en tratamiento. Cuando no existe es una sal falsa pero estable, y
       esto falla más abajo igual que una contraseña mala. Desde aquí no
       se distingue, que es justo el objetivo. */
    const s = await api('sal', { correo });
    if (!s.j.sal) throw new Error(s.estado === 429 ? 'ESPERA' : 'SIN_RED');

    /* Argon2id tarda: en un móvil de gama baja, medio segundo largo. Un
       botón que no dice nada durante medio segundo se pulsa otra vez. */
    $('estado').textContent = 'Comprobando…';

    /* Derivar, preguntar al servidor y desenvolver, en una llamada. La
       clave de envoltura no sale del módulo entre medias: tenerla aquí
       al lado de la de autenticación sería juntar lo que el servidor
       guarda con lo que abre el sobre, que es la trampa que este
       diseño existe para evitar. */
    /* 10-12: con su enlace personal (`?acceso=…`), el servidor dice a
       dónde ir después de entrar (la firma). */
    const acceso = new URLSearchParams(location.search).get('acceso') || '';
    let irA = null;
    privada = await entrarConServidor(clave, s.j.sal, async (auth) => {
      const e = await api('entrar', acceso ? { correo, auth, acceso } : { correo, auth });
      if (!e.ok) throw new Error(e.estado === 429 ? 'ESPERA' : e.estado >= 500 ? 'SIN_RED' : 'no');
      irA = e.j.ir || null;
      return e.j.envuelta;
    });

    $('clave').value = '';
    miCorreo = correo;

    /* vigilarSesion() borra la clave al salir, al cerrar la pestaña y
       tras un rato sin tocar nada. Recibe un GETTER, y el getter solo
       se llama en el momento de borrar — así que sirve también de
       aviso de que se ha borrado. Se aprovecha para recargar: una
       pantalla que sigue enseñando el panel con la clave ya borrada
       está mintiendo, y el siguiente clic fallaría sin explicación. */
    vigilarSesion(() => {
      const p = privada;
      privada = null;
      if (p) setTimeout(() => { if (POR_TIEMPO) location.replace('index.php?cerrada=1' + location.hash); else location.reload(); }, 0);
      return p;
    }, 15, (cerca) => {
      POR_TIEMPO = cerca;
      const t = $('se-cierra'); t.hidden = !cerca;
      if (!cerca) return;
      t.innerHTML = '<p><strong>¿Sigues ahí?</strong> Por seguridad, tu cuenta se bloquea en 2 minutos. Lo que no hayas enviado o guardado se perderá.</p><p><button class="boton" type="button">Sigo aquí</button></p>';
    });

    await panel();
    /* Recién activada (activar.php manda aquí con ?nueva=1): lo primero
       que ve es el consentimiento, no un panel con cosas cerradas. Se
       quita la marca de la dirección para que recargar no lo repita. */
    if (new URLSearchParams(location.search).get('nueva') === '1' || irA === 'consentimiento') {
      if (new URLSearchParams(location.search).get('nueva') === '1') {
        /* Sin el consentimiento firmado, resúmenes y herramientas están cerrados:
           no se le promete lo que no va a ver (clínico-legal, 29-12). */
        if (CIP.falta || CIP.cierra) {
          $('bv-que').textContent = 'Aquí tienes cuándo es tu próxima sesión y los cuestionarios que te mande. Lo demás se abrirá más adelante.';
          $('bv-luego').textContent = 'Empieza por «Lo que toca hoy», si hay algo.';
        }
        $('c-bienvenida').hidden = false;
      }
      try { history.replaceState(null, '', location.pathname + location.hash); } catch (_) {}
      if (CIP.falta && CIP.id) await abrirFirma(CIP.id, CIP.titulo);
    } else if (acceso || location.search) {
      try { history.replaceState(null, '', location.pathname + location.hash); } catch (_) {}
    }

  } catch (e) {
    const m = String((e && e.message) || e);
    if (m === 'ENVOLTURA_NO_ABRE') {
      /* Es raro llegar aquí: el servidor ya dijo que la contraseña era
         buena. Si además falla la envoltura, no es culpa suya, y
         mandarla a «revisa tu contraseña» sería mandarla a arreglar lo
         que no está roto. */
      falla('Has entrado, pero no hemos podido abrir tu llave. Escríbeme y lo miro: no es culpa tuya y no has perdido nada.');
    } else if (m === 'SIN_RED') {
      falla('No hay conexión, o la web no responde ahora mismo. Tu contraseña no tiene nada que ver: inténtalo otra vez en un momento.');
    } else if (m === 'ESPERA') {
      /* 29-12: con el freno puesto, la contraseña BUENA recibía «revisa la
         contraseña», y acababa pidiendo otra que no necesitaba. */
      falla('Demasiados intentos seguidos. Espera 15 minutos y prueba otra vez: por seguridad, hasta entonces no se puede entrar ni con la contraseña buena. Si estás en peligro, no esperes: llama al 024 o al 112 (fuera de España, al 112).');
    } else {
      falla('No hemos podido entrar. Revisa el correo y la contraseña.');
    }
  } finally {
    $('estado').textContent = '';
    $('b-entrar').disabled = false;
  }
});

/* --- El panel, en tres estantes --------------------------------------- */
/* Las fechas, como se dicen: «6 oct», y el año solo si no es este.
   «06/10/2026» en un sitio y «6 oct» en la gráfica de al lado eran dos
   idiomas para lo mismo. */
function fecha(iso) {
  const p = (iso || '').slice(0, 10).split('-').map(Number);
  if (p.length !== 3 || !p[0] || !p[1] || !p[2]) return iso || '';
  const M = ['ene', 'feb', 'mar', 'abr', 'may', 'jun', 'jul', 'ago', 'sept', 'oct', 'nov', 'dic'];
  return p[2] + ' ' + M[p[1] - 1] + (p[0] !== new Date().getFullYear() ? ' ' + p[0] : '');
}
function hora(iso) { const m = /T(\d{2}:\d{2})/.exec(iso || ''); return m ? m[1] : ''; }
function vacio(txt) {
  const d = document.createElement('div');
  d.className = 'vacio';
  const p = document.createElement('p');
  p.textContent = txt;
  d.appendChild(p);
  return d;
}
function fila(titulo, pie) {
  const f = document.createElement('div');
  f.className = 'fila';
  const t = document.createElement('div');
  t.className = 'texto';
  const s = document.createElement('strong');
  s.textContent = titulo;
  t.appendChild(s);
  if (pie) { const p = document.createElement('p'); p.textContent = pie; t.appendChild(p); }
  f.appendChild(t);
  return f;
}

async function panel() {
  /* Se piden los datos ANTES de cambiar de vista. Al revés —que es
     como estaba— el panel aparece un instante con el contenido de la
     vez anterior y luego se redibuja: se ve el parpadeo, y peor, un
     dedo rápido puede pulsar un botón que ya no existe. */
  $('panel-estado').textContent = '';
  const r = await api('mios');
  /* Sin sesión, a entrar. Si lo que falla es el servidor, no se recarga: se
     llevaría lo que tuviera escrito y le pediría la contraseña para nada. */
  if (!r.ok) {
    if (r.estado < 500) { location.reload(); return; }
    avisaRed('La web no responde ahora mismo.'); throw new Error('SIN_RED');
  }
  ver('v-panel');
  pestana(location.hash.slice(1));
  miPublica = r.j.publica || null;
  macPublica = r.j.mac_publica || null;
  miCod = r.j.cod || null;
  miV = r.j.v;
  CIP = r.j.consentimiento || { falta: false, id: null, titulo: null, pausa: false, cierra: false };
  TITULOS = r.j.titulos_paciente || {};
  pintaCI();
  pintaAgenda(r.j.agenda, r.j.v);
  pintaPagos(r.j.pagos || []);
  pintaPareja(r.j.invitar_pareja);
  pintaTercero(r.j.datos_tercero);
  pintaProgreso(r.j.progreso, r.j.v);
  pintaPermisos(r.j.documentos || [], r.j.permisos || null);
  leeLibreta(r.j.libreta || null).then(pintaLibretaFuera, () => {});
  pintaDespues(r.j.despues || null, r.j.pagos || [], todasLasTareas(r.j));
  /* Primero el consentimiento, luego «¿Cómo me conociste?», luego el
     aviso de instalar: uno cada vez, en ese orden. Mientras falte el
     consentimiento, ninguna otra pregunta. */
  pintaConocido(CIP.falta ? null : r.j.conocido);
  pintaFreno(CIP.falta ? null : r.j.freno);
  pintaInstalar(r.j.instalar);

  /* Lo caducado no se enseña ni se cuenta: un número que no baja
     solo genera culpa. El servidor ya no lo manda; esto es la red. */
  const hoy = new Date().toLocaleDateString('sv', {timeZone: 'Europe/Madrid'});
  const todas = (r.j.tareas || []).filter(t => !t.caduca || String(t.caduca).slice(0, 10) >= hoy);
  const docs = r.j.documentos || [];
  const vivas = r.j.herramientas_vivas || [];
  DOCS = docs;
  SECC = r.j.catalogo_tareas || {};
  /* 01-12: «Mis objetivos» se abre aquí, a la vez que el orden: hacen falta
     sus títulos para agrupar las herramientas y para el «Para: …» de lo de
     esta semana. Se abre una vez y se pinta con lo mismo. */
  const [ordenAbierto, objAbiertos] = await Promise.all([abreOrden(r.j.orden, r.j.v), abreObjetivos(r.j.objetivos, r.j.v)]);
  ORDEN = ordenAbierto;
  CP_META = r.j.cuestionario_personal || null; CP_V = r.j.v;
  AUDIOS = r.j.audios || {};
  OBJ_LISTA = objAbiertos && Array.isArray(objAbiertos.objetivos) ? objAbiertos.objetivos.filter(o => o && o.id && o.titulo) : [];
  HERR_FILAS = {};
  todas.concat(vivas).forEach(t => { HERR_FILAS[t.id] = t; });
  /* El plan de seguridad: el vivo si lo tiene; si no, el que mandó antes. */
  const planT = todas.concat(vivas).filter(t => t.herr_id === 'plan-seguridad').sort((a, b) => b.id - a.id)[0];
  PLAN_TAREA = planT ? planT.id : null;
  if (PLAN_TAREA) { PLAN = null; $('b-plan').hidden = false; }
  else buscaPlan(docs.filter(d => d.clase === 'herramienta'), r.j.v);

  /* Cada herramienta, a su apartado; las repetidas, juntas (una tarjeta). */
  const herrs = todas.filter(t => t.tipo === 'herramienta').concat(vivas)
    .filter(t => t.origen !== 'biblioteca');
  /* 12-11: lo hecho a medida (una `tarea-libre`, o lo que no está en el
     catálogo) se abre ANTES de repartir: si no trae nada que rellenar es un
     recordatorio para leer; si trae campos, una tarea (ver apartadoDe).
     Suelen ser pocas, y la definición queda en memoria para la nota de la
     tarjeta. */
  await Promise.all(herrs.filter(t => !ORDEN[t.id] && (t.herr_id === 'tarea-libre' || !SECC[t.herr_id])).map(defDe));
  const grupos = agrupa(herrs);
  const deTareas = grupos.filter(g => g.ap === 'tareas');
  /* 01-12: lo de practicar esta semana (rol «practica» con su sesión por
     delante) y lo de semanas pasadas (con lo que escribió, sin contar). */
  const deSemana = grupos.filter(g => g.ap === 'semana');
  const dePasadas = grupos.filter(g => g.ap === 'pasadas');
  const deHerr = grupos.filter(g => g.ap === 'herramientas');
  const deLeer = grupos.filter(g => g.ap === 'leer');

  /* Lo que hay que firmar, el consentimiento el primero (04-11). */
  const porFirmar = docs.filter(d => Number(d.requiere_firma) && Number(d.para_v) === Number(r.j.v) && !d.firmado);
  porFirmar.sort((a, b) => Number(esConsentimiento(b.titulo)) - Number(esConsentimiento(a.titulo)));
  const otras = todas.filter(t => t.tipo !== 'herramienta');
  /* El contador: SOLO lo que pide algo hoy. Un cuestionario sin hacer, lo
     que hay que firmar, un deber, lo de «una vez» sin hacer y la diaria
     sin el apunte de hoy. Lo de «cada vez que ocurra» nunca: no hay nada
     que completar. */
  /* 11-11, noche: una diaria que lleva más de 8 semanas sin usarse
     (inactiva) ya no cuenta para hoy. */
  /* 28-12: con el consentimiento en pausa, lo que aún no se puede abrir no
     cuenta: sería pedirle algo que no puede hacer. */
  const espera = (t) => !!CIP.pausa && cerradaCI(t);
  const n = porFirmar.length + otras.filter(t => !espera(t)).length
    + deTareas.concat(deSemana).filter(g => !espera(g.t)).filter(g => g.fr === 'una_vez' || (g.fr === 'diaria' && !g.hoy && !g.inactiva)).length
    + (CIP.falta && !CIP.id ? 1 : 0);
  $('globo-tareas').hidden = !n;
  $('globo-tareas').textContent = n ? String(n) : '';
  $('cuenta-tareas').textContent = n ? '· ' + n + ' para hoy' : '';
  $('resumen').textContent = n ? (n === 1 ? 'Una cosa para hoy.' : n + ' cosas para hoy.') : 'Nada para hoy.';
  /* 12-11: el texto fijo de debajo del título ya dice qué es esto; aquí
     solo se dice algo cuando no hay nada. */
  $('resumen-tareas').textContent = (n || otras.length + deTareas.length + deSemana.length || ALTA) ? '' : 'Cuando te mande algo, aparecerá aquí.';
  $('resumen-tareas').hidden = !$('resumen-tareas').textContent;
  /* 19-12: con el alta ya no hay «hasta la próxima sesión». */
  document.querySelector('#c-tareas .bajo-titulo').hidden = ALTA;

  const ct = $('tareas'); ct.innerHTML = '';
  if (CIP.falta && !CIP.id) {
    const f = fila('Consentimiento informado', 'Te llega aquí en unos minutos para leerlo y firmarlo. Lo demás espera hasta entonces.');
    f.classList.add('firmar', 'primero');
    ct.appendChild(f);
  }
  /* 01-12: «Esta semana», arriba: lo que practica hasta la próxima sesión,
     cada cosa con su objetivo. Lo demás («Además») sigue como estaba. */
  if (pintaSemana(ct, deSemana) && (porFirmar.length || otras.length || deTareas.length))
    ct.appendChild(el('h3', 'sub-apartado semana-h', 'Además'));
  porFirmar.forEach(d => {
    const primero = CIP.falta && esConsentimiento(d.titulo);
    const f = fila(d.titulo || 'Documento', primero ? 'Lo primero: léelo y fírmalo. Después podrás rellenar lo demás.' : 'Para leer y firmar');
    f.classList.add('firmar');
    if (primero) f.classList.add('primero');
    const b = document.createElement('button');
    b.className = 'boton'; b.type = 'button'; b.textContent = 'Leer y firmar';
    b.addEventListener('click', () => abrirFirma(d.id, d.titulo));
    f.appendChild(b);
    ct.appendChild(f);
  });
  /* Los cuestionarios, arriba del todo, con lo que llevan. */
  otras.sort((a, b) => Number(b.tipo === 'cuestionario') - Number(a.tipo === 'cuestionario'));
  otras.forEach(t => {
    const esDeber = (t.tipo === 'deber');
    const esValorar = (t.tipo === 'objetivos');
    const esPersonal = (t.tipo === 'cuestionario_personal');
    const pie = [t.preguntas ? minutos(t.preguntas) : null,
                 t.caduca ? 'antes del ' + fecha(t.caduca) : null].filter(Boolean).join(' · ');
    const f = fila(t.titulo_paciente || t.titulo, pie || null);
    f.dataset.buscar = t.titulo_paciente || t.titulo;
    if (cerradaCI(t)) { f.appendChild(esperaCI()); ct.appendChild(f); return; }
    const b = document.createElement('button');
    b.className = 'boton'; b.type = 'button';
    b.textContent = esDeber ? 'Ver' : esValorar ? 'Valorar' : 'Rellenar';
    b.addEventListener('click', () => esDeber ? abrirDeber(t) : esValorar ? abrirValorar(t) : esPersonal ? abrirPersonal(t) : abrirTarea(t.id));
    f.appendChild(b);
    ct.appendChild(f);
  });
  /* Las herramientas que se hacen: primero lo de hoy y lo de una vez. */
  const pesoFr = { diaria: 0, una_vez: 1, cada_vez_que_ocurra: 2 };
  /* 11-11, noche: con muchas, arriba lo de ahora y lo demás por tipo (porTipos).
     Lo que cuenta para hoy va siempre arriba: si se plegara, el globo
     diría «3 para hoy» y no se verían. */
  porTipos(ct, deTareas.sort((a, b) => (pesoFr[a.fr] ?? 3) - (pesoFr[b.fr] ?? 3)).map(g => ({
    f: filaTarea(g), tipo: grupoDe(g.t), rec: recienteDe(g.ts), inactiva: g.inactiva,
    cuenta: g.fr === 'una_vez' || (g.fr === 'diaria' && !g.hoy && !g.inactiva) })),
    'tareas', 5);
  if (!ct.children.length) ct.appendChild(vacio(ALTA
    ? 'No tienes nada pendiente. Todo lo que has ido usando está en «Mis herramientas»: es tuyo y puedes seguir usándolo cuando quieras.'
    : 'Cuando te mande algo que hacer, aparecerá aquí.'));

  pintaHerramientas(deHerr, docs.filter(d => d.clase === 'herramienta'), r.j.v);
  pintaBiblioteca(r.j.biblioteca || [], vivas);
  pintaTemas(r.j.temas);
  pintaPasadas(dePasadas);
  pintaHechas(r.j.hechas || [], r.j.historial, r.j.v);
  pintaAnteriores(r.j.anteriores || []);
  pintaObjetivos(r.j.objetivos, r.j.v, objAbiertos);
  const viejos = pintaVimos(docs, deLeer, r.j.v);
  $('reenviando').hidden = (viejos === 0);
  pintaHoy(otras, deTareas.concat(deSemana), porFirmar);
  ponBuscador('tareas', $('tareas'), 'Mis tareas');
  ponBuscador('herr', $('herr-zona'), 'Mis herramientas');
  ponBuscador('vimos', $('vimos-zona'), 'Lo que vimos en sesión');
  ponChips('tareas', $('tareas'), 'Mis tareas');
  ponChips('herr', $('herr-zona'), 'Mis herramientas');
  completaNotas(grupos);
  pintaHilo(r.j.mensajes || [], r.j.v);
}

/* --- Los tres apartados (11-11) ------------------------------------------
   Qué va en cada uno:
     1. lo que el Mac dice en el «orden» sellado (leer, o su apartado);
     2. si no, lo que dice el catálogo (`seccion` y `frecuencia`);
     3. si el catálogo no lo dice (uno viejo): lo vivo y lo de leer, a
        herramientas; lo demás, a tareas, «cada vez que ocurra». Y lo que
        es para leer y no está en el catálogo, a «Lo que vimos».
   Las repetidas (mismo id de herramienta) son UNA tarjeta: la más reciente
   manda (su nota es la de arriba) y los apuntes de todas se ven juntos.
   «Mi tarea de esta semana» (tarea-libre) no se junta: cada una es una
   tarea distinta con el mismo molde. */
let SECC = {}, ORDEN = {}, ALTA = false;
/* 19-12 (nota de Offline del 14-12, decisión de Adrián): con el alta
   («alta»: true en el orden, sellado a su clave: el servidor no lo sabe,
   salvo que Adrián marque el fin en la consola, `fin_terapia`, 30-12),
   todo lo que tiene pasa a «Mis herramientas» y se queda: nada pendiente,
   nada «sin hacer», y puede seguir abriendo y escribiendo en todo. */
async function abreOrden(meta, v) {
  ALTA = false;
  if (!meta || Number(meta.para_v) !== Number(v)) return {};
  try {
    const r = await api('abrir&id=' + encodeURIComponent(meta.id));
    const d = r.ok && r.j.cifrado ? abrirDelMac(r.j.cifrado, miPublica, privada) : null;
    ALTA = !!(d && d.alta === true);
    return d && d.tareas && typeof d.tareas === 'object' ? d.tareas : {};
  } catch (_) { return {}; }
}
const FRECUENCIAS = ['siempre_a_mano', 'cuando_lo_necesites', 'diaria', 'cada_vez_que_ocurra', 'una_vez'];
function apartadoDe(t) {
  const o = ORDEN[t.id] || {};
  /* 19-12: con el alta, todo es suyo y a mano (lo de leer sigue en «Lo que vimos»). */
  if (ALTA) return o.leer === true ? { ap: 'leer', fr: null } : { ap: 'herramientas', fr: null };
  /* 01-12: si el Mac dice el rol, manda el rol (sobre el orden y el
     catálogo): «consulta», a «Mis herramientas»; «practica», a «Esta
     semana» hasta su sesión y después a «De semanas anteriores». */
  if (t.rol === 'consulta') return { ap: 'herramientas', fr: null };
  if (t.rol === 'practica') return { ap: t.semana_pasada ? 'pasadas' : 'semana', fr: frDeTarea(t, o, deLaPlantilla(t, SECC[t.herr_id] || null)) };
  if (o.leer === true) return { ap: 'leer', fr: null };
  /* 12-11, la regla de reserva: mientras el Mac no diga qué es para leer
     (o si no lo dice de esta), un recordatorio de sesión —una `tarea-libre`
     o una herramienta hecha a medida SIN nada que rellenar, solo la nota
     de lo acordado— va a «Lo que vimos» como para leer y nunca cuenta para
     hoy. Una `tarea-libre` CON campos («Mi tarea de esta semana») sigue
     siendo una tarea de «una vez», como dice el catálogo. Una definición
     que no se ha podido abrir no se da por «sin campos»: sigue siendo tarea. */
  if (!ORDEN[t.id] && t.tipo === 'herramienta' && t.herr_id !== 'plan-seguridad' && !t.lectura
      && (t.herr_id === 'tarea-libre' || !SECC[t.herr_id]) && sinCampos(DEFS.get(claveDef(t)))) return { ap: 'leer', fr: null };
  /* 19-12 (nota de Offline del 14-12): lo que diga la plantilla que llegó
     con la asignación (`seccion`, `frecuencia`) manda sobre el catálogo: lo
     que se manda en el cierre va a «Mis herramientas» aunque el catálogo
     tenga ese id por tarea. */
  const c = deLaPlantilla(t, SECC[t.herr_id] || null);
  let ap = ['tareas', 'herramientas'].includes(o.seccion) ? o.seccion : (c && c.seccion) || null;
  let fr = FRECUENCIAS.includes(o.frecuencia) ? o.frecuencia : (c && c.frecuencia) || null;
  if (!ap) {
    /* Una lectura que el catálogo no conoce (hecha a medida) es para leer;
       sin catálogo en el servidor, no se sabe, y va a herramientas. */
    if (t.lectura && !c && Object.keys(SECC).length && t.herr_id !== RUEDA_ID) return { ap: 'leer', fr: null };
    ap = (t.modo === 'vivo' || t.lectura) ? 'herramientas' : 'tareas';
  }
  if (ap === 'tareas') fr = frDeTarea(t, o, c);
  return { ap, fr };
}
function deLaPlantilla(t, c) {
  const s = ['tareas', 'herramientas'].includes(t.seccion) ? t.seccion : null;
  const f = FRECUENCIAS.includes(t.frecuencia) ? t.frecuencia : null;
  if (!s && !f) return c;
  return Object.assign({}, c || {}, s ? { seccion: s } : {}, f ? { frecuencia: f } : {});
}
/* Cada cuánto se hace una tarea: lo que diga el orden o el catálogo, si
   cuadra con cómo se usa (`modo`); si no, «una vez» o «cada vez que ocurra». */
function frDeTarea(t, o, c) {
  let fr = FRECUENCIAS.includes(o.frecuencia) ? o.frecuencia : (c && c.frecuencia) || null;
  if (!['diaria', 'cada_vez_que_ocurra', 'una_vez'].includes(fr)) fr = t.modo === 'una' ? 'una_vez' : 'cada_vez_que_ocurra';
  /* Una «diaria» que no es un registro no tiene «apunte de hoy»: se hace una vez. */
  if (fr === 'diaria' && t.modo !== 'registro') fr = t.modo === 'una' ? 'una_vez' : 'cada_vez_que_ocurra';
  if (fr === 'una_vez' && t.modo !== 'una') fr = 'cada_vez_que_ocurra';
  return fr;
}
function agrupa(lista) {
  const por = new Map();
  lista.slice().sort((a, b) => b.id - a.id).forEach(t => {
    /* 01-12: lo de practicar no se junta con nada: cada una es la tarea de
       una semana, aunque sea la misma herramienta que tiene para consultar. */
    const k = t.herr_id && t.herr_id !== 'tarea-libre' && t.rol !== 'practica' ? 'h:' + t.herr_id : 't:' + t.id;
    if (!por.has(k)) por.set(k, []);
    por.get(k).push(t);
  });
  return [...por.values()].map(ts => {
    const t = ts[0];
    const { ap, fr } = apartadoDe(t);
    return { t, ts, ids: ts.map(x => x.id), otras: ts.slice(1).map(x => x.id), ap, fr,
             inactiva: ap === 'semana' || ap === 'pasadas' ? false : inactiva(t, ts, fr),
             objetivo: ts.map(x => x.objetivo).find(Boolean) || null,
             titulo: t.titulo, para_que: (SECC[t.herr_id] || {}).para_que || null,
             hoy: ts.some(x => x.hoy), semana: [...new Set(ts.flatMap(x => x.semana || []))].sort(),
             semana_n: ts.reduce((s, x) => s + (x.semana_n || 0), 0) };
  });
}
/* Los puntos de la semana, de lunes a domingo: lleno el día con apunte.
   El texto, para quien no ve los puntos, dice qué días, no cuántos faltan. */
const DIAS_INI = ['L', 'M', 'X', 'J', 'V', 'S', 'D'];
const DIAS_NOM = ['lunes', 'martes', 'miércoles', 'jueves', 'viernes', 'sábado', 'domingo'];
function puntosSemana(fechas) {
  const s = el('span', 'semana-puntos');
  const lun = lunesDe(hoyISO()), hechos = [];
  for (let i = 0; i < 7; i++) {
    const f = sumaDias(lun, i);
    const p = el('i', 'p' + (fechas.includes(f) ? ' si' : '') + (f === hoyISO() ? ' hoy' : ''), DIAS_INI[i]);
    p.setAttribute('aria-hidden', 'true');
    s.appendChild(p);
    if (fechas.includes(f)) hechos.push(DIAS_NOM[i]);
  }
  s.appendChild(el('span', 'solo-lector', hechos.length
    ? 'Esta semana has apuntado el ' + (hechos.length > 1 ? hechos.slice(0, -1).join(', ') + ' y el ' + hechos[hechos.length - 1] : hechos[0]) + '.'
    : 'Esta semana aún no hay apuntes.'));
  return s;
}
function filaTarea(g) {
  const t = g.t;
  let pie = null, txt = 'Abrir';
  /* Inactiva: sin «Hoy: cuando puedas» ni círculo por rellenar, y sin
     ninguna marca de «abandonada»: está ahí por si quiere retomarla. */
  if (g.inactiva) {
    const f = fila(g.titulo, 'Para cuando quieras retomarla');
    f.classList.add('fr-cada-vez-que-ocurra');
    f.dataset.buscar = [g.titulo, g.para_que].filter(Boolean).join(' ');
    f.dataset.grupo = g.ids.join(',');
    if (cerradaCI(t)) { f.appendChild(esperaCI()); return f; }
    f.appendChild(boton(g.fr === 'diaria' ? 'Apuntar' : 'Añadir apunte', '', () => abrirHerramienta(t.id, g.otras)));
    return f;
  }
  if (g.fr === 'diaria') { pie = g.hoy ? 'Hoy: ✓ hecho' : 'Hoy: cuando puedas'; txt = g.hoy ? 'Ver' : 'Apuntar'; }
  else if (g.fr === 'cada_vez_que_ocurra') {
    pie = g.semana_n ? (g.semana_n === 1 ? '1 apunte esta semana' : g.semana_n + ' apuntes esta semana') : 'Cuando te pase, apúntalo aquí';
    txt = 'Añadir apunte';
  } else pie = t.caduca ? 'Cuando puedas, antes del ' + fecha(t.caduca)
    : t.rol === 'practica' && t.hasta ? 'Cuando puedas, antes de la sesión del ' + fecha(t.hasta) : 'Cuando puedas';
  const f = fila(g.titulo, pie);
  f.classList.add('fr-' + g.fr.replace(/_/g, '-'));
  if (g.fr === 'diaria' && g.hoy) f.classList.add('hecha-hoy');
  f.dataset.buscar = [g.titulo, g.para_que].filter(Boolean).join(' ');
  f.dataset.grupo = g.ids.join(',');
  if (g.fr === 'diaria') f.querySelector('.texto').appendChild(puntosSemana(g.semana));
  if (cerradaCI(t)) { f.appendChild(esperaCI()); return f; }
  const b = document.createElement('button');
  b.className = 'boton'; b.type = 'button'; b.textContent = txt;
  b.addEventListener('click', () => abrirHerramienta(t.id, g.otras));
  f.appendChild(b);
  return f;
}

/* --- Por tipo (11-11, noche) -------------------------------------------------------
   Con más de 8 tarjetas en un apartado (un paciente que lleva dos años
   puede tener 30), la lista se ordena así:
     arriba, lo de ahora: lo que cuenta para hoy y lo que se le mandó o ha
       usado (un apunte, un cambio) en las últimas 5 semanas, como mucho 5
       en «Mis tareas» y 4 en «Mis herramientas», lo más reciente primero;
     debajo, lo demás, en un plegable por tipo con su contador
       («Calma y momentos difíciles · 4»).
   El tipo lo dice el catálogo (`grupo`; mientras no lo traiga, la tabla
   provisional de api.php). Los nombres de los tipos son de andar por casa:
   ninguna etiqueta clínica. Con 8 o menos, la lista de siempre. */
const GRUPOS_HERR = [['calma', 'Calma y momentos difíciles'], ['pensamientos', 'Pensamientos'], ['emociones', 'Emociones'],
  ['afrontar', 'Afrontar lo que cuesta'], ['dia', 'Día a día'], ['descanso', 'Descanso'], ['rumbo', 'Lo que me importa'],
  ['otras', 'Otras']];
const NOMBRE_GRUPO = Object.fromEntries(GRUPOS_HERR);
const UMBRAL_TIPOS = 8, DIAS_AHORA = 35;
function grupoDe(t) { const g = (SECC[t.herr_id] || {}).grupo; return NOMBRE_GRUPO[g] ? g : 'otras'; }
/* El último movimiento: cuándo se mandó, se cambió (Adrián o ella) o se
   apuntó algo. */
function recienteDe(ts) {
  return ts.flatMap(x => [x.creado, x.actualizado, x.cambiada, x.ultima]).filter(Boolean)
    .map(s => String(s).slice(0, 10)).sort().pop() || '';
}
/* 11-11, noche (Adrián): una diaria o de «cada vez que ocurra» sin apuntes
   ni cambios en más de 8 semanas es inactiva: deja de contar para hoy y
   para el globo, sale de lo de ahora y va a su grupo por tipo. Se calcula
   siempre con las fechas, sin guardar nada: en cuanto apunta algo, o
   Adrián se la vuelve a mandar o la cambia, vuelve sola. El plan de
   seguridad y lo que es para leer, nunca. */
const SEMANAS_INACTIVA = 8;
function inactiva(t, ts, fr) {
  if (!['diaria', 'cada_vez_que_ocurra'].includes(fr) || t.herr_id === 'plan-seguridad' || t.lectura) return false;
  const r = recienteDe(ts);
  return !!r && r < sumaDias(hoyISO(), -7 * SEMANAS_INACTIVA);
}
function porTipos(zona, items, clave, maxAhora) {
  items.forEach(x => { x.f.dataset.tipo = x.tipo; });
  /* Con 8 o menos, la lista de siempre; las inactivas, aun así, a su grupo. */
  if (items.length <= UMBRAL_TIPOS && !items.some(x => x.inactiva)) { items.forEach(x => zona.appendChild(x.f)); return; }
  const desde = sumaDias(hoyISO(), -DIAS_AHORA);
  const fijas = items.filter(x => x.cuenta);
  const recientes = items.filter(x => !x.cuenta && !x.inactiva && (items.length <= UMBRAL_TIPOS || x.rec >= desde))
    .sort((a, b) => b.rec.localeCompare(a.rec));
  const ahora = fijas.concat(items.length <= UMBRAL_TIPOS ? recientes : recientes.slice(0, Math.max(0, maxAhora - fijas.length)));
  ahora.forEach(x => zona.appendChild(x.f));
  const resto = items.filter(x => !ahora.includes(x));
  if (!resto.length) return;
  zona.appendChild(el('h3', 'sub-apartado por-tipo', ahora.length ? 'Lo demás, por tipo' : 'Por tipo'));
  GRUPOS_HERR.forEach(([k, nombre]) => {
    const xs = resto.filter(x => x.tipo === k).sort((a, b) => b.rec.localeCompare(a.rec));
    if (!xs.length) return;
    const d = el('details', 'plegable grupo-tipo'); d.dataset.plegable = clave + '-tipo-' + k; d.dataset.tipo = k;
    const s = el('summary'); s.append(el('span', null, nombre), el('span', 'gs-n', '· ' + xs.length)); d.appendChild(s);
    const cuerpo = el('div', 'gs-cuerpo'); xs.forEach(x => cuerpo.appendChild(x.f)); d.appendChild(cuerpo);
    zona.appendChild(d);
  });
}
/* Los chips de tipo, junto al buscador: «Todos» y uno por tipo que haya.
   Lo que no tiene tipo (el plan de seguridad, los cuestionarios, lo que
   hay que firmar) no se esconde nunca. El elegido vive en memoria. */
function ponChips(clave, zona, nombre) {
  const b = BUSCA[clave];
  if (b && b.chips) { b.chips.remove(); b.chips = null; }
  const presentes = new Set([...zona.querySelectorAll('[data-buscar][data-tipo]')].map(x => x.dataset.tipo));
  if (!b || !zona.querySelector('details.grupo-tipo') || presentes.size < 2) {
    zona.querySelectorAll('[data-fuera]').forEach(x => { delete x.dataset.fuera; });
    if (b) { b.tipo = 'todos'; b.filtra(); }
    return;
  }
  if (!b.tipo || (b.tipo !== 'todos' && !presentes.has(b.tipo))) b.tipo = 'todos';
  const g = el('div', 'filtros'); g.setAttribute('role', 'group'); g.setAttribute('aria-label', 'Filtrar ' + nombre.charAt(0).toLowerCase() + nombre.slice(1) + ' por tipo');
  const aplica = () => {
    zona.querySelectorAll('[data-buscar]').forEach(x => {
      if (b.tipo !== 'todos' && x.dataset.tipo && x.dataset.tipo !== b.tipo) x.dataset.fuera = '1'; else delete x.dataset.fuera;
    });
    g.querySelectorAll('.filtro').forEach(o => o.setAttribute('aria-pressed', String(o.dataset.v === b.tipo)));
    b.filtra();
  };
  [['todos', 'Todos']].concat(GRUPOS_HERR.filter(([k]) => presentes.has(k))).forEach(([k, n]) => {
    const c = el('button', 'filtro', n); c.type = 'button'; c.dataset.v = k;
    c.addEventListener('click', () => { b.tipo = k; aplica(); });
    g.appendChild(c);
  });
  b.caja.insertBefore(g, b.cuenta); b.chips = g;
  aplica();
}

$('bv-cerrar').addEventListener('click', () => { $('c-bienvenida').hidden = true; $('hola').tabIndex = -1; $('hola').focus({ preventScroll: true }); });

/* «Lo que toca hoy», en el inicio. 29-12 (auditoría): lo MISMO que cuentan
   el globo y «Mis tareas · 3 para hoy» (antes salía solo el primer
   cuestionario y el primer apunte: 2 aquí y 3 al lado). El plan de seguridad
   ya no se repite: está siempre arriba, en todas las pantallas. */
const HOY_TOPE = 3;   // como mucho tres cosas (11-11); el resto, a un toque
function pintaHoy(otras, deTareas, porFirmar) {
  const ul = $('hoy-lista'); ul.innerHTML = '';
  const li = (texto, accion, rotulo) => {
    const x = el('li', 'hoy-cosa');
    x.appendChild(el('span', 'hoy-t', texto));
    const b = boton(rotulo, 'suave', accion);
    x.appendChild(b); ul.appendChild(x);
  };
  const cosas = [];
  (porFirmar || []).forEach(d => cosas.push(['Para leer y firmar: ' + (d.titulo || 'Documento'), () => abrirFirma(d.id, d.titulo), 'Abrir']));
  otras.filter(t => !cerradaCI(t)).forEach(t => {
    const n = t.titulo_paciente || t.titulo;
    if (t.tipo === 'deber') cosas.push(['Tarea: ' + n, () => abrirDeber(t), 'Ver']);
    else if (t.tipo === 'objetivos') cosas.push([n, () => abrirValorar(t), 'Valorar']);
    else if (t.tipo === 'cuestionario_personal') cosas.push(['Antes de tu sesión: ' + n, () => abrirPersonal(t), 'Rellenar']);
    else cosas.push(['Antes de tu sesión: ' + n + (t.preguntas ? ' (' + minutos(t.preguntas) + ')' : ''), () => abrirTarea(t.id), 'Rellenar']);
  });
  deTareas.filter(g => !cerradaCI(g.t) && !g.inactiva).forEach(g => {
    if (g.fr === 'diaria' && !g.hoy) cosas.push(['Tu apunte de hoy: ' + g.titulo, () => abrirHerramienta(g.t.id, g.otras), 'Apuntar']);
    else if (g.fr === 'una_vez') cosas.push(['Antes de tu sesión: ' + g.titulo, () => abrirHerramienta(g.t.id, g.otras), 'Abrir']);
  });
  cosas.slice(0, HOY_TOPE).forEach(x => li(x[0], x[1], x[2]));
  if (cosas.length > HOY_TOPE) {
    const x = el('li', 'hoy-cosa hoy-nada'), a = el('a', null, 'Y ' + (cosas.length - HOY_TOPE) + ' más en «Mis tareas»');
    a.href = '#mis-tareas'; x.appendChild(a); ul.appendChild(x);
  }
  $('c-hoy').hidden = !ul.children.length;
}

/* --- Objetivos, «Esta semana» y «De semanas anteriores» (01-12) ----------
   Cada herramienta o tarea puede venir con el id de un objetivo («o4»). El
   título del objetivo no lo sabe el servidor: va sellado en «Mis objetivos»
   y se pone aquí. Si ese documento no se puede abrir (o el id no está),
   simplemente no se dice: la herramienta va a «Otras herramientas» y la
   tarea sale sin su «Para: …». */
let OBJ_LISTA = [];
function tituloObjetivo(id) { const o = id && OBJ_LISTA.find(x => x.id === id); return o ? o.titulo : null; }
/* En el orden de «Mis objetivos»: primero los que están en marcha. */
function objetivosEnOrden() {
  const act = (o) => (o.estado || 'activo') === 'activo';
  return OBJ_LISTA.filter(act).concat(OBJ_LISTA.filter(o => !act(o)));
}
function lineaObjetivo(t, conHasta) {
  const tit = tituloObjetivo(t.objetivo);
  const partes = [tit ? 'Para: ' + tit : null, conHasta && t.hasta ? 'para la sesión del ' + fecha(t.hasta) : null].filter(Boolean);
  if (!partes.length) return null;
  const s = partes.join(' · ');
  return el('p', 'para-objetivo', s.charAt(0).toUpperCase() + s.slice(1));
}
/* «Esta semana»: lo de practicar hasta la próxima sesión (una o dos), cada
   una con su objetivo. Devuelve si ha pintado algo. */
function pintaSemana(ct, gs) {
  if (!gs.length) return false;
  const caja = el('div', 'ob-grupo semana');
  /* 03-12, decisión de Adrián: «Hasta la próxima sesión» para todos (con
     los quincenales, «Esta semana» no cuadraba con una fecha a 14 días). */
  caja.appendChild(el('h3', 'sub-apartado semana-h', 'Hasta la próxima sesión'));
  gs.sort((a, b) => String(a.t.hasta || '').localeCompare(String(b.t.hasta || '')) || a.t.id - b.t.id).forEach(g => {
    const f = filaTarea(g);
    f.classList.add('de-semana');
    /* Lo de una vez ya dice «antes de la sesión del …» en su línea; lo demás,
       aquí. Sin «hasta el…»: sonaba a plazo de entrega (clínico-legal, 01-12). */
    const p = lineaObjetivo(g.t, g.fr !== 'una_vez');
    if (p) { f.querySelector('.texto').appendChild(p); f.dataset.buscar += ' ' + p.textContent; }
    caja.appendChild(f);
  });
  ct.appendChild(caja);
  return true;
}
/* «De semanas anteriores»: lo de practicar cuya sesión ya pasó. Plegado, sin
   contar en nada, y se sigue abriendo con lo que escribió: no se borra ni
   se cierra nada. */
function pintaPasadas(gs) {
  const c = $('semanas-ant'); c.innerHTML = '';
  $('c-semanas-ant').hidden = !gs.length;
  $('t-semanas-ant').textContent = 'De semanas anteriores · ' + gs.length;
  gs.sort((a, b) => String(b.t.hasta || '').localeCompare(String(a.t.hasta || '')) || b.t.id - a.t.id).forEach(g => {
    const t = g.t;
    const f = fila(g.titulo, null);
    f.classList.add('anterior');
    const p = lineaObjetivo(t, true);
    if (p) f.querySelector('.texto').appendChild(p);
    if (cerradaCI(t)) { f.appendChild(esperaCI()); c.appendChild(f); return; }
    const b = boton('Abrir', 'suave', () => abrirHerramienta(t.id, []));
    b.setAttribute('aria-label', 'Abrir ' + g.titulo);
    f.appendChild(b);
    c.appendChild(f);
  });
  aplicaPlegables();
}

/* «Mis herramientas»: título y para qué sirve. Sin estado. */
function pintaHerramientas(grupos, copias, v) {
  const c = $('herramientas'); c.innerHTML = '';
  /* Las copias enviadas de algo que ahora vive (el plan de seguridad
     de antes del 17-10) no salen aparte: están dentro. */
  const vivos = new Set(grupos.flatMap(g => g.ts).filter(t => t.modo !== 'una').map(t => t.titulo));
  copias = copias.filter(d => !vivos.has(d.titulo));
  /* El plan de seguridad, el primero, y fuera de los grupos: siempre a la
     vista, filtre lo que filtre. */
  grupos.sort((a, b) => Number(b.t.herr_id === 'plan-seguridad') - Number(a.t.herr_id === 'plan-seguridad'));
  const items = [];
  grupos.forEach(g => {
    const t = g.t;
    const f = fila(g.titulo, g.para_que || (t.lectura ? 'Para consultar cuando quieras' : null));
    f.dataset.buscar = [g.titulo, g.para_que].filter(Boolean).join(' ');
    f.dataset.grupo = g.ids.join(',');
    if (t.herr_id === 'plan-seguridad') {
      f.classList.add('plan');
      const p = el('p', 'plan-urgente');
      p.append('Si estás en peligro ahora: ');
      const a1 = el('a', null, '024'); a1.href = 'tel:024';
      const a2 = el('a', null, '112'); a2.href = 'tel:112';
      p.append(a1, ' o ', a2, ' (fuera de España, al 112).');
      f.querySelector('.texto').appendChild(p);
    }
    const it = { f, tipo: t.herr_id === 'plan-seguridad' ? null : grupoDe(t), rec: recienteDe(g.ts), cuenta: false, obj: g.objetivo };
    items.push(it);
    if (cerradaCI(t)) { f.appendChild(esperaCI()); return; }
    const b = document.createElement('button');
    b.className = 'boton'; b.type = 'button'; b.textContent = 'Abrir';
    b.addEventListener('click', () => abrirHerramienta(t.id, g.otras));
    f.appendChild(b);
  });
  copias.forEach(d => {
    const f = fila(d.titulo || 'Herramienta', 'La que me enviaste el ' + fecha(d.creado));
    f.dataset.buscar = d.titulo || '';
    if (Number(d.para_v) !== Number(v)) {
      /* Se cerró con la llave de la contraseña anterior. Esta copia no
         se puede reabrir; el Mac tiene la suya y me la puedes pedir. */
      const e = document.createElement('span');
      e.className = 'sello caduca'; e.textContent = 'pídemela';
      e.title = 'Se guardó con tu contraseña anterior. Escríbeme y te la vuelvo a mandar.';
      f.appendChild(e);
    } else {
      const b = document.createElement('button');
      b.className = 'boton suave'; b.type = 'button'; b.textContent = 'Abrir';
      b.addEventListener('click', () => abrirCopia(d.id));
      f.appendChild(b);
    }
    items.push({ f, tipo: 'otras', rec: String(d.creado || '').slice(0, 10), cuenta: false });
  });
  items.filter(x => !x.tipo).forEach(x => c.appendChild(x.f));
  /* 01-12: con objetivos, una lista por objetivo (en el orden de «Mis
     objetivos», con su título encima) y, al final, «Otras herramientas»
     para las que no tienen o cuyo objetivo no se conoce. Sin ninguna con
     objetivo, como estaba. */
  const ids = new Set(OBJ_LISTA.map(o => o.id));
  const conObj = items.filter(x => x.tipo && x.obj && ids.has(x.obj));
  if (!conObj.length) porTipos(c, items.filter(x => x.tipo), 'herr', 4);
  else {
    objetivosEnOrden().forEach(o => {
      const xs = conObj.filter(x => x.obj === o.id).sort((a, b) => b.rec.localeCompare(a.rec));
      if (!xs.length) return;
      const s = el('div', 'ob-grupo');
      s.appendChild(el('h3', 'sub-apartado ob-h', o.titulo));
      xs.forEach(x => s.appendChild(x.f));
      c.appendChild(s);
    });
    const resto = items.filter(x => x.tipo && !conObj.includes(x));
    if (resto.length) {
      const s = el('div', 'ob-grupo');
      s.appendChild(el('h3', 'sub-apartado ob-h', 'Otras herramientas'));
      porTipos(s, resto, 'herr', 4);
      c.appendChild(s);
    }
  }
  if (!c.children.length) c.appendChild(vacio('Cuando te deje una herramienta, la tendrás aquí siempre a mano.'));
  const nh = grupos.length;
  $('resumen-herr').textContent = nh ? (nh === 1 ? 'Una, siempre a mano.' : nh + ', siempre a mano.') : 'Lo que tienes siempre a mano.';
}

/* La frase de cada tarjeta, cuando el catálogo no trae «para qué»: la
   primera línea de «Lo que acordamos» (o el subtítulo). Va sellada a su
   clave, así que se abre aquí, después de pintar, y se guarda en memoria
   mientras dure la visita. En las repetidas, la de la más reciente:
   «Lo último que acordamos: …». */
/* La definición abierta de una herramienta, en memoria mientras dure la
   visita. `cif` es una huella del sobre (cambia si el Mac cambia la nota
   con `sustituye`), no de lo que dice. null si no se ha podido abrir. */
const DEFS = new Map(), SELLADAS = new Set();
const claveDef = (t) => t.id + '@' + t.para_v + '@' + (t.cif || '');
async function defDe(t) {
  const k = claveDef(t);
  if (DEFS.has(k)) return DEFS.get(k);
  let def = null;
  try {
    const r = await api('tarea&id=' + encodeURIComponent(t.id));
    if (r.ok && r.j.cifrado && Number(r.j.para_v) === Number(miV)) { def = abrirDelMac(r.j.cifrado, miPublica, privada) || null; if (def) SELLADAS.add(k); }
    else if (r.ok && r.j.plantilla && Array.isArray(r.j.plantilla.bloques)) def = r.j.plantilla;
  } catch (_) {}
  DEFS.set(k, def);
  return def;
}
/* Sin nada que rellenar: todos sus bloques son de leer. Una definición que
   no se ha podido abrir no se da por «sin campos». */
function sinCampos(def) {
  if (!def || !Array.isArray(def.bloques)) return false;
  return def.tipo === 'lectura' || def.bloques.every(b => BLOQUES_LEER.includes(b.t) || b.t === 'fuente');
}
const NOTAS = new Map();
async function notaDe(t) {
  const k = claveDef(t);
  if (NOTAS.has(k)) return NOTAS.get(k);
  let out = null;
  try {
    /* La nota, solo de las selladas (como antes): lo que no va sellado
       trae su «para qué» del catálogo. */
    const def = await defDe(t);
    if (def && SELLADAS.has(k)) {
      const ac = (def.bloques || []).find(esAcordadoB);
      const linea = ac ? String(ac.texto || '').split(/\n|(?<=[.!?])\s+/).map(s => s.trim()).find(Boolean) : null;
      out = { acordado: linea ? recorta(linea, 140) : null, subtitulo: def.subtitulo ? recorta(def.subtitulo, 140) : null };
    }
  } catch (_) {}
  NOTAS.set(k, out);
  return out;
}
/* Diez segundos por pregunta: «1 min» y no «unos 1 min». */
function minutos(preguntas) { const m = Math.round(preguntas * 10 / 60); return m <= 1 ? '1 min' : 'unos ' + m + ' min'; }
function recorta(s, n) { s = String(s).trim(); return s.length > n ? s.slice(0, n - 1).trimEnd() + '…' : s; }
async function completaNotas(grupos) {
  for (const g of grupos) {
    if (g.ap === 'leer') continue;
    const repetida = g.ts.length > 1;
    if (g.para_que && !repetida) continue;
    const n = await notaDe(g.t);
    if (!n) continue;
    const texto = n.acordado ? (repetida ? 'Lo último que acordamos: ' : '') + n.acordado : (!g.para_que ? n.subtitulo : null);
    if (!texto) continue;
    document.querySelectorAll('.fila[data-grupo="' + g.ids.join(',') + '"]').forEach(f => {
      const tx = f.querySelector('.texto');
      let p = tx.querySelector('p.nota-acordada');
      if (!p) { p = el('p', 'nota-acordada'); tx.insertBefore(p, tx.querySelector('strong').nextSibling); }
      p.textContent = texto;
      f.dataset.buscar = [g.titulo, g.para_que, texto].filter(Boolean).join(' ');
    });
  }
  ['tareas', 'herr'].forEach(k => { const b = BUSCA[k]; if (b) b.filtra(); });
}

/* «Lo que vimos en sesión»: los resúmenes, del más nuevo al más antiguo,
   cada uno con los recordatorios de esa sesión; el último abierto y los
   demás plegados. De qué sesión es un recordatorio lo dice el «orden» del
   Mac (`sesion`); si no lo dice, va con el resumen de fecha igual o justo
   anterior (ver MARGEN_RESUMEN) y, si no hay ninguno, en «Recordatorios»,
   al final. */
function numSesion(titulo) { const m = /sesi[oó]n\s*(?:n\.?º\s*)?(\d+)/i.exec(String(titulo || '')); return m ? Number(m[1]) : null; }
/* 12-11: de qué sesión es un recordatorio cuando el Mac no lo dice: la del
   resumen con fecha igual o justo anterior a cuando se mandó, con dos días
   de margen (el resumen sale al día siguiente de la sesión, y lo acordado
   se manda ese mismo día) y como mucho 5 semanas atrás; si no hay, a
   «Recordatorios», al final. */
const MARGEN_RESUMEN = 2, MAX_DIAS_SESION = 35;
function pintaVimos(docs, leer, v) {
  let viejos = 0;
  const cs = $('sesiones'); cs.innerHTML = '';
  const ses = docs.filter(d => d.clase === 'sesion').sort((a, b) => String(b.creado).localeCompare(String(a.creado)));
  const grupos = ses.map(s => ({ s, n: numSesion(s.titulo), fecha: s.creado, leer: [] }));
  const otros = [];
  const dias = (a, b) => Math.abs(deISO(String(a).slice(0, 10)) - deISO(String(b).slice(0, 10))) / 864e5;
  leer.forEach(g => {
    const o = ORDEN[g.t.id] || {};
    let dest = null;
    if (Number.isInteger(o.sesion)) {
      dest = grupos.find(x => x.n === o.sesion);
      if (!dest) {
        dest = { s: null, n: o.sesion, fecha: /^\d{4}-\d{2}-\d{2}/.test(String(o.fecha_sesion || '')) ? o.fecha_sesion : g.t.creado, leer: [] };
        grupos.push(dest);
      }
    } else if (g.t.creado) {
      const cuando = String(g.t.creado).slice(0, 10), tope = sumaDias(cuando, MARGEN_RESUMEN), desde = sumaDias(cuando, -MAX_DIAS_SESION);
      dest = grupos.filter(x => x.s && String(x.fecha).slice(0, 10) <= tope && String(x.fecha).slice(0, 10) >= desde)
        .sort((a, b) => String(b.fecha).localeCompare(String(a.fecha)) || (b.n || 0) - (a.n || 0))[0] || null;
    }
    (dest ? dest.leer : otros).push(g);
  });
  /* Del más nuevo al más viejo; el mismo día, por número de sesión (10
     después de 9, que comparando textos iría detrás de 1). */
  grupos.sort((a, b) => String(b.fecha).slice(0, 10).localeCompare(String(a.fecha).slice(0, 10)) || (b.n ?? -1) - (a.n ?? -1));
  const filaLeer = (g) => {
    const f = fila(g.titulo, 'Para leer');
    f.dataset.buscar = g.titulo;
    const b = boton('Leer', '', () => abrirParaLeer(g.t.id));
    f.appendChild(b);
    return f;
  };
  const filaResumen = (d) => {
    const copiaOk = d.firmado && d.copia_id && Number(d.copia_v) === Number(v);
    /* El título de la sesión ya está en el grupo: aquí, qué es. */
    const f = fila('Resumen de la sesión', 'Lo que nos llevamos · ' + fecha(d.creado));
    f.dataset.buscar = (d.titulo || '') + ' resumen';
    if (Number(d.para_v) !== Number(v) && !copiaOk) {
      viejos++;
      const e = el('span', 'sello', 'actualizando');
      e.title = 'Tras el cambio de contraseña, en unos minutos vuelve a estar aquí.';
      f.appendChild(e);
    } else f.appendChild(boton('Leer', '', () => abrir(d.id, d.titulo, 'sesion', d)));
    return f;
  };
  const dets = [];
  grupos.forEach((x, i) => {
    const det = el('details', 'grupo-sesion');
    det.dataset.plegable = 'sesion-' + (x.s ? x.s.id : 'n' + x.n);
    det.open = i === 0;
    const sm = el('summary');
    sm.appendChild(el('span', 'gs-fecha', fecha(x.fecha)));
    sm.appendChild(el('span', 'gs-t', x.s ? (x.s.titulo || 'Sesión') : 'Sesión ' + x.n));
    if (x.leer.length) sm.appendChild(el('span', 'gs-n', x.leer.length === 1 ? '1 recordatorio' : x.leer.length + ' recordatorios'));
    det.appendChild(sm);
    const cuerpo = el('div', 'gs-cuerpo');
    if (x.s) cuerpo.appendChild(filaResumen(x.s));
    x.leer.forEach(g => cuerpo.appendChild(filaLeer(g)));
    det.appendChild(cuerpo);
    dets.push([x, det]);
  });
  /* 11-11, noche: con más de 8 sesiones (dos años son unas 50), por trimestres,
     plegados, el último abierto y dentro su última sesión abierta. El
     buscador abre el trimestre y la sesión que coincidan. */
  if (dets.length > UMBRAL_TIPOS) {
    const TRIM = ['Enero a marzo', 'Abril a junio', 'Julio a septiembre', 'Octubre a diciembre'];
    const trims = new Map();
    dets.forEach(([x, det]) => {
      const f = String(x.fecha || '').slice(0, 10), y = f.slice(0, 4), q = Math.floor((Number(f.slice(5, 7)) - 1) / 3);
      const k = /^\d{4}$/.test(y) && q >= 0 ? y + '-' + (q + 1) : 'sin-fecha';
      if (!trims.has(k)) trims.set(k, { et: k === 'sin-fecha' ? 'Sin fecha' : TRIM[q] + ' de ' + y, ds: [] });
      trims.get(k).ds.push(det);
    });
    [...trims.entries()].forEach(([k, t], i) => {
      const d = el('details', 'plegable grupo-trim'); d.dataset.plegable = 'trim-' + k; d.open = i === 0;
      const s = el('summary'); s.append(el('span', null, t.et), el('span', 'gs-n', '· ' + t.ds.length + (t.ds.length === 1 ? ' sesión' : ' sesiones')));
      d.appendChild(s); t.ds.forEach(x => d.appendChild(x)); cs.appendChild(d);
    });
  } else dets.forEach(([, det]) => cs.appendChild(det));
  if (otros.length) {
    const det = el('details', 'grupo-sesion');
    det.dataset.plegable = 'sesion-otros'; det.open = !grupos.length;
    const sm = el('summary'); sm.appendChild(el('span', 'gs-t', 'Recordatorios')); det.appendChild(sm);
    const cuerpo = el('div', 'gs-cuerpo');
    otros.forEach(g => cuerpo.appendChild(filaLeer(g)));
    det.appendChild(cuerpo); cs.appendChild(det);
  }
  if (!cs.children.length) cs.appendChild(vacio('Aquí irá apareciendo lo que nos llevamos de cada sesión.'));

  /* Los documentos, como antes. */
  const c = $('documentos'); c.innerHTML = '';
  const mios = docs.filter(d => (d.clase || 'documento') === 'documento');
  if (!mios.length) c.appendChild(vacio('Todavía no hay documentos. Cuando te mande alguno, aparece aquí.'));
  mios.forEach(d => {
    /* Firmado con la copia ya vuelta a sellar: se abre por la copia
       aunque el documento original tenga la clave vieja. */
    const copiaOk = d.firmado && d.copia_id && Number(d.copia_v) === Number(v);
    const caduco = Number(d.para_v) !== Number(v) && !copiaOk;
    if (caduco) viejos++;
    const f = fila(d.titulo || 'Documento', fecha(d.creado));
    f.dataset.buscar = d.titulo || 'Documento';
    if (caduco) {
      /* Un botón que no abre es peor que no tener botón: la persona
         piensa que está roto y que ha perdido algo. Lo firmado sigue
         constando como firmado, con su fecha. */
      if (d.firmado) {
        const ok = document.createElement('span');
        ok.className = 'sello ok'; ok.textContent = 'firmado el ' + fecha(d.firmado);
        const pie = f.querySelector('.texto p');
        if (pie) pie.append(' ', ok); else f.appendChild(ok);
      }
      const e = document.createElement('span');
      e.className = 'sello'; e.textContent = 'actualizando';
      e.title = 'Tras el cambio de contraseña, en unos minutos vuelve a estar aquí.';
      f.appendChild(e);
    } else if (Number(d.requiere_firma) && !d.firmado) {
      const e = document.createElement('span');
      e.className = 'sello ojo'; e.textContent = 'sin firmar';
      f.appendChild(e);
      const b = document.createElement('button');
      b.className = 'boton'; b.type = 'button'; b.textContent = 'Leer y firmar';
      b.addEventListener('click', () => abrirFirma(d.id, d.titulo));
      f.appendChild(b);
    } else {
      if (d.firmado) {
        const e = document.createElement('span');
        e.className = 'sello ok'; e.textContent = 'firmado';
        e.title = 'Firmado el ' + fecha(d.firmado);
        /* Junto a la fecha, no entre el título y el botón: en un móvil
           empujaba «Abrir» a otra línea y cada fila salía distinta. */
        const pie = f.querySelector('.texto p');
        if (pie) pie.append(' ', e); else f.appendChild(e);
      }
      const b = document.createElement('button');
      b.className = 'boton suave'; b.type = 'button'; b.textContent = 'Abrir';
      b.addEventListener('click', () => abrir(d.id, d.titulo, 'documento', d));
      f.appendChild(b);
    }
    c.appendChild(f);
  });
  const nr = ses.length, nd = mios.length;
  $('resumen-vimos').textContent = (nr || nd)
    ? [nr ? (nr === 1 ? '1 resumen' : nr + ' resúmenes') : null, nd ? (nd === 1 ? '1 documento' : nd + ' documentos') : null,
       leer.length ? (leer.length === 1 ? '1 recordatorio' : leer.length + ' recordatorios') : null].filter(Boolean).join(', ') + '.'
    : 'Los resúmenes de cada sesión y tus documentos.';
  /* Una línea, no una lista, cuando hay un resumen nuevo (de los últimos
     cuatro días). */
  const nuevo = ses[0] && dias(ses[0].creado, hoyISO()) <= 4 && Number(ses[0].para_v) === Number(v) ? ses[0] : null;
  $('aviso-nuevo').hidden = !nuevo;
  if (nuevo) $('aviso-nuevo-a').textContent = 'Tienes un resumen nuevo: ' + (nuevo.titulo || 'tu última sesión') + ' (' + fecha(nuevo.creado) + ').';
  aplicaPlegables();
  return viejos;
}

/* Un recordatorio de lo acordado se lee, no se rellena: solo lo que se
   lee de su ficha (lo acordado, las notas, el texto), sin casillas. */
const BLOQUES_LEER = ['nota', 'texto', 'lista', 'advertencia', 'titulo', 'tabla_lectura'];
async function abrirParaLeer(id) {
  const r = await api('tarea&id=' + encodeURIComponent(id));
  if (!r.ok || r.j.tipo !== 'herramienta') { await panel(); return; }
  let def = r.j.plantilla || {};
  if (r.j.cifrado) {
    let abierta = null;
    if (Number(r.j.para_v) === Number(miV)) { try { abierta = abrirDelMac(r.j.cifrado, miPublica, privada); } catch (_) {} }
    if (!abierta) { $('panel-estado').textContent = 'Se está actualizando. En unos minutos lo tienes.'; return; }
    def = abierta;
  }
  if (r.j.titulo) def = Object.assign({}, def, { titulo: r.j.titulo });
  const leer = Object.assign({}, def, { tipo: 'lectura', bloques: (def.bloques || []).filter(b => BLOQUES_LEER.includes(b.t)) });
  HERR = { tarea: null, def: leer, soloLeer: true };
  montaHerramienta(leer, {}, true, 'Para leer');
}

/* --- Los plegables recuerdan si estaban abiertos -------------------------
   Solo eso, y solo en esta pestaña del navegador (sessionStorage): ni un
   título ni nada de lo que pone. Si el almacenamiento no está, se pliegan
   y despliegan igual; solo no se recuerda. */
function aplicaPlegables() {
  document.querySelectorAll('#v-panel details[data-plegable]').forEach(d => {
    let x = null;
    try { x = sessionStorage.getItem('adr.plegable.' + d.dataset.plegable); } catch (_) {}
    if (x === '1') d.open = true; else if (x === '0') d.open = false;
    if (!d.dataset.oye) {
      d.dataset.oye = '1';
      d.addEventListener('toggle', () => {
        if (d.dataset.buscando) return;
        try { sessionStorage.setItem('adr.plegable.' + d.dataset.plegable, d.open ? '1' : '0'); } catch (_) {}
      });
    }
  });
}

/* --- Listas largas: ventana con scroll y buscador ------------------------
   Con más de 6 cosas, la lista va en una ventana de altura fija con su
   propio scroll y, encima, un buscador: título, para qué sirve y nota, sin
   distinguir tildes ni mayúsculas, mientras se escribe, con «×» para
   limpiar y «3 de 12». Con 6 o menos, ni ventana ni buscador: una lista
   corta se lee entera. Lo escrito se queda al repintar (Actualizar). */
const BUSCA = {};
const sinTildes = (s) => String(s || '').normalize('NFD').replace(/[̀-ͯ]/g, '').toLowerCase();
function ponBuscador(clave, zona, nombre) {
  const items = [...zona.querySelectorAll('[data-buscar]')];
  let b = BUSCA[clave];
  /* 29-12 (auditoría): hasta 10, la lista entera, sin buscador ni ventana. */
  if (items.length <= 10) {
    if (b) { b.caja.remove(); delete BUSCA[clave]; }
    zona.classList.remove('con-ventana'); zona.removeAttribute('tabindex'); zona.removeAttribute('role'); zona.removeAttribute('aria-label');
    zona.style.removeProperty('--alto-ventana'); VENTANAS.delete(zona);
    items.forEach(x => { x.hidden = false; });
    return;
  }
  if (!b) {
    const caja = el('div', 'buscador');
    const id = 'bus-' + clave;
    const lab = el('label', null, 'Buscar en ' + nombre.charAt(0).toLowerCase() + nombre.slice(1)); lab.htmlFor = id;
    const fila = el('div', 'buscador-fila');
    const inp = document.createElement('input'); inp.type = 'search'; inp.id = id; inp.autocomplete = 'off';
    inp.setAttribute('enterkeyhint', 'search');
    const x = el('button', 'buscador-x', '×'); x.type = 'button'; x.setAttribute('aria-label', 'Borrar la búsqueda'); x.hidden = true;
    const cuenta = el('span', 'buscador-cuenta'); cuenta.setAttribute('role', 'status');
    fila.append(inp, x);
    caja.append(lab, fila, cuenta);
    zona.parentNode.insertBefore(caja, zona);
    b = BUSCA[clave] = { caja, inp, x, cuenta, zona };
    inp.addEventListener('input', () => b.filtra());
    x.addEventListener('click', () => { inp.value = ''; b.filtra(); inp.focus(); });
  }
  /* Lo que se acaba de pintar manda: si había una búsqueda a medias, el
     estado «de antes» de cada grupo se vuelve a tomar del repintado. */
  zona.querySelectorAll('details[data-buscando]').forEach(d => { delete d.dataset.buscando; });
  zona.classList.add('con-ventana');
  VENTANAS.add(zona);
  /* Con su propio nombre: el del apartado ya lo lleva la sección. */
  zona.tabIndex = 0; zona.setAttribute('role', 'region'); zona.setAttribute('aria-label', 'Lista: ' + nombre);
  b.filtra = () => {
    const q = sinTildes(b.inp.value).trim();
    const todos = [...zona.querySelectorAll('[data-buscar]')];
    let n = 0;
    /* 11-11, noche: lo que esconde un chip de tipo (`data-fuera`) cuenta como
       escondido para el buscador, y al revés. */
    todos.forEach(it => { const si = !it.dataset.fuera && (!q || sinTildes(it.dataset.buscar).includes(q)); it.hidden = !si; if (si) n++; });
    const filtrando = !!q || todos.some(x => x.dataset.fuera);
    /* Un grupo (una sesión, la biblioteca, un tipo) se abre si tiene algo
       que coincide y se esconde si no tiene nada; sin buscar, como estaba.
       Con un chip solo, se abre el grupo de ese tipo. */
    zona.querySelectorAll('details').forEach(d => {
      const hay = [...d.querySelectorAll('[data-buscar]')];
      if (!hay.length) return;
      if (filtrando) {
        if (!d.dataset.buscando) { d.dataset.buscando = '1'; d.dataset.antes = d.open ? '1' : '0'; d.dataset.oculto = d.hidden ? '1' : '0'; }
        d.hidden = !hay.some(x => !x.hidden);
        if (q || d.classList.contains('grupo-tipo')) d.open = !d.hidden;
      } else if (d.dataset.buscando) {
        d.hidden = d.dataset.oculto === '1'; d.open = d.dataset.antes === '1';
        delete d.dataset.buscando;
      }
    });
    b.x.hidden = !b.inp.value;
    b.cuenta.textContent = filtrando ? (n ? n + ' de ' + todos.length : (q ? 'Nada con «' + b.inp.value.trim() + '»' : 'Nada de ese tipo'))
      : todos.length + ' en total';
    zona.querySelectorAll('h3.por-tipo').forEach(h => { h.hidden = !!q && ![...zona.querySelectorAll('details.grupo-tipo')].some(d => !d.hidden); });
    /* 01-12: un objetivo (o «Esta semana») sin nada que coincida, fuera entero. */
    zona.querySelectorAll('.ob-grupo').forEach(s => { s.hidden = filtrando && ![...s.querySelectorAll('[data-buscar]')].some(x => !x.hidden); });
    altoVentana(zona);
  };
  b.filtra();
}

/* 11-11, 2.ª vuelta: la ventana, de unas cinco filas y media (la media fila
   cortada ya dice que hay más), medidas con las filas que se ven: en el
   móvil son más altas y la ventana crece con ellas, hasta el 60 % de la
   pantalla. Abajo, un degradado mientras quede algo por ver (portal.css).
   Se vuelve a medir al filtrar, al girar el móvil y al cambiar de pestaña
   (escondida no mide nada). */
const VENTANAS = new Set();
function altoVentana(zona) {
  if (!zona.classList.contains('con-ventana') || zona.offsetParent === null) return;
  const altos = [...zona.querySelectorAll('[data-buscar]')].filter(x => !x.hidden && x.offsetParent !== null)
    .slice(0, 9).map(x => x.getBoundingClientRect().height).filter(h => h > 8).sort((a, b) => a - b);
  if (!altos.length) return;
  /* 5,7 y no 5,5: con 5,5 el degradado tapaba casi entera la media fila. */
  const alto = altos[Math.floor(altos.length / 2)] * 5.7 + 2;
  zona.style.setProperty('--alto-ventana', Math.round(Math.min(Math.max(alto, 200), window.innerHeight * 0.6)) + 'px');
}
let T_VENTANA = null;
window.addEventListener('resize', () => {
  clearTimeout(T_VENTANA);
  T_VENTANA = setTimeout(() => VENTANAS.forEach(z => document.body.contains(z) ? altoVentana(z) : VENTANAS.delete(z)), 150);
});

/* Lo completado: qué y cuándo, sin puntuación. La puntuación está en
   «Tu evolución»; aquí se ve que lo que mandas llega a algún sitio. */
/* Lo de antes de la cuenta: si llevaba meses viniendo, el Mac publica
   la lista de lo que hizo en papel o por correo (clase «historial»,
   sellada, sin puntuaciones) y aquí se mezcla con lo hecho en la
   cuenta, por fecha. Como si la cuenta hubiera existido desde el
   primer día. Formato: {completado: [{fecha, titulo, via?, tipo?}]},
   con tipo «firma» para lo firmado. */
async function pintaHechas(hs, meta, v) {
  const c = $('hechas');
  let todo = hs.map(h => ({ titulo: h.titulo_paciente || h.titulo, fecha: h.hecho, firma: false }));
  if (meta && Number(meta.para_v) === Number(v)) {
    try {
      const r = await api('abrir&id=' + encodeURIComponent(meta.id));
      const d = r.ok && r.j.cifrado ? abrirDelMac(r.j.cifrado, miPublica, privada) : null;
      (d && Array.isArray(d.completado) ? d.completado : []).forEach(x => {
        if (x && typeof x.titulo === 'string' && /^\d{4}-\d{2}-\d{2}/.test(String(x.fecha || ''))) {
          todo.push({ titulo: x.titulo.slice(0, 80), fecha: String(x.fecha), firma: x.tipo === 'firma' });
        }
      });
    } catch (_) {}
  }
  todo.sort((a, b) => String(b.fecha).localeCompare(String(a.fecha)));
  c.innerHTML = '';
  /* 11-11: plegado, abajo de «Mis tareas», con cuántas hay. */
  const lista = todo.slice(0, 40);
  $('t-hechas').textContent = 'Hechas · ' + lista.length;
  $('c-hechas').hidden = !lista.length;
  lista.forEach(h => c.appendChild(
    fila(h.titulo, (h.firma ? 'Firmado el ' : 'Hecho el ') + fecha(h.fecha))));
  aplicaPlegables();
}

/* --- Tareas anteriores (12-11) ------------------------------------------
   Lo que Adrián (o el Mac, al dejar como mucho dos) ha archivado: antes
   desaparecía de la cuenta, y con ello lo que había escrito. Aquí se
   relee: plegado, sin contar, sin «Apuntar» ni «Enviar». Lo escrito sigue
   sellado a su clave: se abre en este navegador, como siempre. */
function esConsultaId(id) {
  return id === 'plan-seguridad' || id === RUEDA_ID || ((SECC[id] || {}).seccion === 'herramientas');
}
function pintaAnteriores(xs) {
  const c = $('anteriores'); c.innerHTML = '';
  $('c-anteriores').hidden = !xs.length;
  $('t-anteriores').textContent = 'Tareas anteriores · ' + xs.length;
  xs.forEach(t => {
    const f = fila(t.titulo, 'Archivada el ' + fecha(t.archivada) + (t.apuntes ? ' · ' + t.apuntes + (t.apuntes === 1 ? ' apunte' : ' apuntes') : ''));
    f.classList.add('anterior');
    const b = boton('Ver lo que escribí', 'suave', () => abrirAnterior(t));
    b.setAttribute('aria-label', 'Ver lo que escribí en ' + t.titulo);
    f.appendChild(b);
    c.appendChild(f);
  });
  aplicaPlegables();
}
async function abrirAnterior(t) {
  const r = await api('tarea&id=' + encodeURIComponent(t.id));
  if (!r.ok || !r.j.archivada) { await panel(); return; }
  let def = r.j.plantilla || {};
  if (r.j.cifrado) {
    let d = null;
    if (Number(r.j.para_v) === Number(miV)) { try { d = abrirDelMac(r.j.cifrado, miPublica, privada); } catch (_) {} }
    if (!d) { $('panel-estado').textContent = 'Esta tarea se está actualizando tras el cambio de contraseña. En unos minutos la tienes.'; return; }
    def = d;
  }
  if (r.j.titulo) def = Object.assign({}, def, { titulo: r.j.titulo });
  let valores = {};
  if (r.j.borrador && Number(r.j.borrador_v) === Number(miV)) {
    try { const g = abrirDelMac(r.j.borrador, miPublica, privada); valores = (g && (g.campos || g)) || {}; } catch (_) {}
  }
  HERR = { tarea: null, def, soloLeer: true, valores };
  montaHerramienta(def, valores, true, 'Tarea anterior · archivada el ' + fecha(r.j.archivada));
  /* Los apuntes de un registro, en una tabla de solo lectura. */
  if (r.j.modo === 'registro') {
    const x = await api('entradas&id=' + encodeURIComponent(t.id));
    const ents = [];
    ((x.ok && x.j.entradas) || []).forEach(e => {
      if (Number(e.para_v) !== Number(miV)) return;
      try { const d = abrirDelMac(e.cifrado, miPublica, privada); ents.push({ fecha: e.fecha, fila: (d && d.fila) || {} }); } catch (_) {}
    });
    /* Las columnas de todas sus tablas que tengan algo escrito, con su rótulo. */
    const todas = [].concat(...(def.bloques || []).filter(b => b.t === 'tabla').map(b => b.columnas || [])).filter(k => k && k.id);
    const vistas = new Set();
    const cols = todas.filter(k => !vistas.has(k.id) && vistas.add(k.id) && ents.some(e => e.fila[k.id] != null && e.fila[k.id] !== ''));
    const sec = el('section', 'anterior-apuntes');
    sec.appendChild(el('h2', 'titulo-h', ents.length ? 'Lo que apuntaste · ' + ents.length : 'Sin apuntes'));
    if (ents.length) {
      const v = el('div', 'tabla-ventana'); v.tabIndex = 0; v.setAttribute('role', 'region'); v.setAttribute('aria-label', 'Lo que apuntaste');
      const tabla = el('table', 'tabla-medidas');
      const th = el('thead'), tr0 = el('tr'); tr0.appendChild(el('th', null, 'Fecha'));
      cols.forEach(k => tr0.appendChild(el('th', null, k.rotulo || k.id))); th.appendChild(tr0);
      const bo = el('tbody');
      ents.forEach(e => {
        const tr = el('tr'); tr.appendChild(el('td', null, fecha(e.fecha)));
        cols.forEach(k => tr.appendChild(el('td', null, e.fila[k.id] == null ? '' : String(e.fila[k.id]))));
        bo.appendChild(tr);
      });
      tabla.append(th, bo); v.appendChild(tabla); sec.appendChild(v);
    }
    $('h-cuerpo').appendChild(sec);
  }
}

/* --- Mis objetivos -----------------------------------------------------
   El Mac publica {actualizado, foco_actual, objetivos: [{id, titulo,
   para_que, como_sabremos, estado, desde, valoraciones: [{fecha, valor}],
   historial: [{fecha, texto}]}]}. Los activos, abiertos y con su línea
   de 0 a 10; los demás (conseguido, en pausa, sustituido), plegados y
   con su historia. Nada se borra: así se ven los cambios de foco. Sin
   etiquetas de «bien» o «mal». */
let OBJETIVOS = null;
const ESTADO_OB = { conseguido: 'Conseguido', en_pausa: 'En pausa', sustituido: 'Lo cambiamos por otro' };
async function abreObjetivos(meta, v) {
  if (!meta || Number(meta.para_v) !== Number(v)) return null;
  try {
    const r = await api('abrir&id=' + encodeURIComponent(meta.id));
    return r.ok && r.j.cifrado ? abrirDelMac(r.j.cifrado, miPublica, privada) : null;
  } catch (_) { return null; }
}
async function pintaObjetivos(meta, v, abierto) {
  const caja = $('c-objetivos'), c = $('objetivos');
  OBJETIVOS = null;
  if (!meta || Number(meta.para_v) !== Number(v)) { caja.hidden = true; return; }
  const d = abierto !== undefined ? abierto : await abreObjetivos(meta, v);
  const obs = d && Array.isArray(d.objetivos) ? d.objetivos.filter(o => o && o.id && o.titulo) : [];
  if (!obs.length) { caja.hidden = true; return; }
  OBJETIVOS = obs;
  c.innerHTML = '';
  $('ob-foco').hidden = !d.foco_actual;
  $('ob-foco').textContent = d.foco_actual ? 'Ahora estamos con: ' + d.foco_actual : '';
  const linea = (o) => {
    const vs = (o.valoraciones || []).filter(x => x && x.valor != null);
    const w = document.createElement('div'); w.className = 'ob-linea';
    w.appendChild(chispa({ puntos: vs.map(x => ({ valor: Number(x.valor) })), minimo: 0, maximo: 10 }));
    const u = vs[vs.length - 1];
    const t = document.createElement('span'); t.className = 'apunte';
    t.textContent = u ? 'Última: ' + u.valor + ' de 10 (' + fecha(u.fecha) + ')' : 'Todavía sin valorar';
    w.appendChild(t);
    return w;
  };
  const historia = (o) => {
    const ul = document.createElement('ul'); ul.className = 'ob-historia';
    (o.historial || []).forEach(h => { const li = document.createElement('li'); li.textContent = fecha(h.fecha) + ' · ' + h.texto; ul.appendChild(li); });
    return ul;
  };
  obs.filter(o => (o.estado || 'activo') === 'activo').forEach(o => {
    const a = document.createElement('article'); a.className = 'objetivo';
    const h = document.createElement('h3'); h.textContent = o.titulo; a.appendChild(h);
    if (o.para_que) { const p = document.createElement('p'); p.innerHTML = '<strong>Para qué:</strong> '; p.append(o.para_que); a.appendChild(p); }
    if (o.como_sabremos) { const p = document.createElement('p'); p.innerHTML = '<strong>Cómo lo sabremos:</strong> '; p.append(o.como_sabremos); a.appendChild(p); }
    a.appendChild(linea(o));
    if ((o.historial || []).length) a.appendChild(historia(o));
    c.appendChild(a);
  });
  const otros = obs.filter(o => (o.estado || 'activo') !== 'activo');
  /* 27-10: sin ninguno en marcha (todos conseguidos, en pausa…), el bloque
     se ve igual, con lo hecho plegado debajo. */
  if (!obs.some(o => (o.estado || 'activo') === 'activo'))
    c.appendChild(el('p', 'apunte', 'Ahora mismo no hay objetivos en marcha. Los anteriores, aquí debajo.'));
  if (otros.length) {
    const det = document.createElement('details'); det.className = 'ob-otros';
    const sm = document.createElement('summary'); sm.textContent = 'Otros objetivos (' + otros.length + ')'; det.appendChild(sm);
    otros.forEach(o => {
      const a = document.createElement('article'); a.className = 'objetivo plegado';
      const h = document.createElement('h3'); h.textContent = o.titulo + ' · ' + (ESTADO_OB[o.estado] || o.estado); a.appendChild(h);
      a.appendChild(linea(o));
      if ((o.historial || []).length) a.appendChild(historia(o));
      det.appendChild(a);
    });
    c.appendChild(det);
  }
  caja.hidden = false;
}

/* La valoración de la semana: un deslizador de 0 a 10 por objetivo. Los
   títulos salen del documento sellado; la tarea solo trae los ids. */
let VALORAR = null;
async function abrirValorar(t) {
  VALORAR = t;
  $('vo-titulo').textContent = t.titulo || '¿Cuánto has avanzado?';
  $('vo-estado').textContent = '';
  const c = $('vo-items'); c.innerHTML = 'Abriendo…';
  ver('v-valorar');
  const r = await api('tarea&id=' + encodeURIComponent(t.id));
  if (!r.ok) { c.textContent = 'No se ha podido traer.'; return; }
  const ids = (r.j.plantilla && r.j.plantilla.ids) || [];
  const por = {}; (OBJETIVOS || []).forEach(o => { por[o.id] = o; });
  c.innerHTML = '';
  ids.forEach(id => {
    const o = por[id];
    if (!o) return;
    const f = document.createElement('div'); f.className = 'campo valorar';
    const lb = document.createElement('label'); lb.setAttribute('for', 'vo-' + id); lb.textContent = o.titulo;
    const fila = document.createElement('div'); fila.className = 'deslizador';
    const inp = document.createElement('input'); inp.type = 'range'; inp.min = '0'; inp.max = '10'; inp.step = '1';
    inp.id = 'vo-' + id; inp.dataset.id = id;
    const prev = (o.valoraciones || []).filter(x => x && x.valor != null).pop();
    inp.value = prev ? String(prev.valor) : '5';
    const out = document.createElement('output'); out.htmlFor = inp.id; out.textContent = inp.value;
    inp.setAttribute('aria-valuetext', inp.value + ' de 10');
    inp.addEventListener('input', () => { out.textContent = inp.value; inp.setAttribute('aria-valuetext', inp.value + ' de 10'); inp.dataset.tocado = '1'; });
    fila.append(inp, out); f.append(lb, fila); c.appendChild(f);
  });
  if (!c.children.length) c.textContent = 'Todavía no tengo tus objetivos en esta cuenta. Lo vemos en sesión.';
}
$('vo-volver').addEventListener('click', panel);
$('vo-enviar').addEventListener('click', async () => {
  const valores = {};
  document.querySelectorAll('#vo-items input[type=range]').forEach(i => { valores[i.dataset.id] = Number(i.value); });
  if (!Object.keys(valores).length) { await panel(); return; }
  $('vo-enviar').disabled = true;
  try {
    const sobre = { v: 1, tipo: 'objetivos_valoracion', valores, completado_en: ahoraLocal(),
                    tarea: VALORAR.id, cod_web: miCod, origen: 'cuenta' };
    const r = await api('entregar', { id: VALORAR.id, cifrado: sellarHaciaElMac(sobre, macPublica) });
    if (!r.ok) { $('vo-estado').textContent = 'No se ha podido enviar. Inténtalo otra vez.'; return; }
    await panel();
    $('recibido').hidden = false; setTimeout(() => { $('recibido').hidden = true; }, 12000);
  } finally { $('vo-enviar').disabled = false; }
});

/* --- El cuestionario personal (10-12, nota del 24-11) -------------------
   Formato Personal Questionnaire: de 3 a 10 frases suyas, cada una de 1 a
   7 («¿cuánto te ha molestado en la última semana?»). Las frases y las
   anclas vienen del documento sellado; la tarea solo trae los ids. Cada
   frase es un grupo de 7 opciones con su número y su ancla ENTERA (en el
   móvil, una debajo de otra). Al enviar, «Gracias, lo vemos en sesión»: ni
   puntuación ni etiquetas de bien o mal. */
let CP_META = null, CP_V = null, CP_TAREA = null, CP_DOC = null;
const CP_ANCLAS = ['Nada', 'Muy poco', 'Un poco', 'Moderadamente', 'Bastante', 'Muchísimo', 'Lo máximo posible'];
async function abrirPersonal(t) {
  CP_TAREA = t; CP_DOC = null;
  $('cp-titulo').textContent = t.titulo_paciente || t.titulo || 'Tu cuestionario personal';
  $('cp-estado').textContent = ''; $('cp-enunciado').textContent = '';
  const c = $('cp-items'); c.textContent = 'Abriendo…';
  $('cp-enviar').hidden = true;
  ver('v-personal');
  const [r, d] = await Promise.all([api('tarea&id=' + encodeURIComponent(t.id)), abreObjetivos(CP_META, CP_V)]);
  const ids = (r.ok && r.j.plantilla && r.j.plantilla.ids) || [];
  const items = d && Array.isArray(d.items) ? d.items.filter(x => x && ids.includes(x.id) && x.texto) : [];
  c.innerHTML = '';
  if (!items.length) { c.appendChild(el('p', 'nota info', 'Todavía no tengo tus frases en esta cuenta. Lo vemos en sesión.')); return; }
  CP_DOC = d;
  const esc = d.escala || {}, min = Number(esc.min) || 1, max = Number(esc.max) || 7;
  const anclas = Array.isArray(esc.anclas) && esc.anclas.length === max - min + 1 ? esc.anclas : (max - min === 6 ? CP_ANCLAS : null);
  $('cp-enunciado').textContent = d.enunciado || 'En la última semana, ¿cuánto te ha molestado cada una de estas cosas?';
  items.sort((a, b) => ids.indexOf(a.id) - ids.indexOf(b.id)).forEach((it, k) => {
    const fs = document.createElement('fieldset'); fs.className = 'caja cp-item'; fs.dataset.id = it.id;
    const lg = document.createElement('legend'); lg.textContent = it.texto; fs.appendChild(lg);
    const ops = el('div', 'cp-ops');
    for (let v = min; v <= max; v++) {
      const lab = document.createElement('label'); lab.className = 'cp-op';
      const inp = document.createElement('input'); inp.type = 'radio'; inp.name = 'cp-' + it.id; inp.value = String(v);
      inp.addEventListener('change', () => { fs.classList.remove('falta'); });
      lab.append(inp, el('span', 'cp-n', String(v)), el('span', 'cp-a', anclas ? anclas[v - min] : ''));
      ops.appendChild(lab);
    }
    fs.appendChild(ops); c.appendChild(fs);
  });
  $('cp-enviar').hidden = false;
}
$('cp-volver').addEventListener('click', panel);
$('cp-enviar').addEventListener('click', async () => {
  const valores = {}, faltan = [];
  document.querySelectorAll('#cp-items .cp-item').forEach(fs => {
    const s = fs.querySelector('input:checked');
    if (s) valores[fs.dataset.id] = Number(s.value); else { faltan.push(fs); fs.classList.add('falta'); }
  });
  if (faltan.length) {
    $('cp-estado').textContent = faltan.length === 1 ? 'Te falta una frase por contestar.' : 'Te faltan ' + faltan.length + ' frases por contestar.';
    faltan[0].scrollIntoView({ block: 'center' }); faltan[0].querySelector('input').focus({ preventScroll: true });
    return;
  }
  $('cp-enviar').disabled = true;
  try {
    const sobre = { v: 1, tipo: 'cuestionario_personal', valores, completado_en: ahoraLocal(),
                    tarea: CP_TAREA.id, cod_web: miCod, origen: 'cuenta' };
    const r = await api('entregar', { id: CP_TAREA.id, cifrado: sellarHaciaElMac(sobre, macPublica) });
    if (!r.ok) { $('cp-estado').textContent = 'No se ha podido enviar. Inténtalo otra vez: lo marcado sigue aquí.'; return; }
    const c = $('cp-items'); c.innerHTML = '';
    c.appendChild(el('p', 'nota bien', 'Gracias. No lo leo en el momento: lo vemos en la próxima sesión. Si ahora mismo estás en peligro, llama al 024 o al 112 (fuera de España, al 112).'));
    $('cp-enviar').hidden = true; $('cp-enunciado').textContent = '';
  } finally { $('cp-enviar').disabled = false; }
});

/* --- «Invitar a mi pareja» (28-12) -------------------------------------
   `d`: null = no se enseña; {dia: null} = puede; {dia} = ya lo mandó. Lo
   que se está escribiendo no se toca al actualizar. */
function pintaPareja(d) {
  $('c-pareja').hidden = !d;
  if (!d) return;
  $('pa-antes').hidden = !!d.dia;
  $('pa-hecho').hidden = !d.dia;
  if (d.dia) $('pa-hecho-t').textContent = 'Ya tengo los datos de tu pareja (' + fecha(d.dia) + '). Los reviso y, si todo '
    + 'está bien, le llegará un correo con su enlace. Si hay que corregir algo, escríbeme en Mensajes.';
}
function abrePareja(si) {
  $('f-pareja').hidden = !si;
  $('pa-abrir').parentElement.hidden = si;
  $('pa-abrir').setAttribute('aria-expanded', String(si));
  (si ? $('pa-nombre') : $('pa-abrir')).focus();
}
function limpiaPareja() {
  document.querySelectorAll('#f-pareja [aria-invalid]').forEach(e => e.removeAttribute('aria-invalid'));
  document.querySelectorAll('#f-pareja .ci-mal').forEach(e => e.remove());
  $('pa-estado').textContent = '';
}
$('pa-abrir').addEventListener('click', () => abrePareja(true));
$('pa-no').addEventListener('click', () => { $('f-pareja').reset(); limpiaPareja(); abrePareja(false); });
$('f-pareja').addEventListener('submit', async (ev) => {
  ev.preventDefault();
  limpiaPareja();
  const nombre = $('pa-nombre').value.trim().replace(/\s+/g, ' ');
  const correo = $('pa-correo').value.trim().toLowerCase();
  const malos = [];
  if (nombre.length < 5 || !nombre.includes(' ')) malos.push(marcaMal('pa-nombre', 'Escribe su nombre y sus apellidos.'));
  if (!/^[^\s@]+@[^\s@]+\.[^\s@]{2,}$/.test(correo)) malos.push(marcaMal('pa-correo', 'Revisa su correo.'));
  else if (correo === String(miCorreo || '').toLowerCase()) malos.push(marcaMal('pa-correo', 'Ese es tu correo. Hace falta el suyo.'));
  if (!$('pa-sabe').checked) {
    malos.push(marcaMal('pa-sabe', 'Háblalo antes con tu pareja y marca la casilla.'));
    const o = $('pa-sabe').parentElement;
    o.after(o.querySelector('.ci-mal'));   // debajo, no al lado
  }
  if (malos.length) { $('pa-estado').textContent = 'Revisa lo que está marcado en rojo.'; $(malos[0]).focus(); return; }
  $('pa-enviar').disabled = true;
  try {
    /* Sin móvil (revisión clínico-legal del 28-12): se lo da ella en su cuenta. */
    const cifrado = sellarHaciaElMac({ v: 1, tipo: 'invitacion_pareja', nombre, correo, telefono: '',
                                       escrito_en: ahoraLocal(), origen: 'cuenta' }, macPublica);
    const r = await api('invitar_pareja', { cifrado });
    if (!r.ok && r.j.error !== 'ya_enviada') { $('pa-estado').textContent = 'No se ha podido enviar. Inténtalo otra vez.'; return; }
    $('f-pareja').reset();
    if (!r.ok) { await panel(); return; }
    pintaPareja({ dia: r.j.dia });
    $('pa-hecho-t').textContent = 'Hecho. Lo reviso y, si todo está bien, le llegará un correo con su enlace.';
    $('pa-hecho').focus();
  } catch (_) {
    $('pa-estado').textContent = 'No se ha podido enviar. Inténtalo otra vez.';
  } finally { $('pa-enviar').disabled = false; }
});

/* --- «¿Quién viene a la sesión?» (29-12) --------------------------------
   Lo mismo que la de pareja, para quien reserva por un adolescente. */
function pintaTercero(d) {
  $('c-tercero').hidden = !d;
  if (!d) return;
  $('te-antes').hidden = !!d.dia;
  $('te-hecho').hidden = !d.dia;
  if (d.dia) $('te-hecho-t').textContent = 'Ya tengo los datos (' + fecha(d.dia) + '). Los reviso y te digo cómo '
    + 'seguimos. Si hay que corregir algo, escríbeme en Mensajes.';
}
function abreTercero(si) {
  $('f-tercero').hidden = !si;
  $('te-abrir').parentElement.hidden = si;
  $('te-abrir').setAttribute('aria-expanded', String(si));
  (si ? $('te-nombre') : $('te-abrir')).focus();
}
function limpiaTercero() {
  document.querySelectorAll('#f-tercero [aria-invalid]').forEach(e => e.removeAttribute('aria-invalid'));
  document.querySelectorAll('#f-tercero .ci-mal').forEach(e => e.remove());
  $('te-estado').textContent = '';
}
function firmaTercero() {
  $('te-otro').hidden = !$('te-dos').checked;
  $('te-solo-p').hidden = !$('te-solo').checked;
}
$('te-abrir').addEventListener('click', () => abreTercero(true));
$('te-no').addEventListener('click', () => { $('f-tercero').reset(); limpiaTercero(); firmaTercero(); abreTercero(false); });
['te-dos', 'te-solo'].forEach(i => $(i).addEventListener('change', firmaTercero));
$('f-tercero').addEventListener('submit', async (ev) => {
  ev.preventDefault();
  limpiaTercero();
  const limpio = i => $(i).value.trim().replace(/\s+/g, ' ');
  const nombre = limpio('te-nombre'), nacimiento = $('te-nace').value, anos = edad(nacimiento);
  const dos = $('te-dos').checked, otro = limpio('te-o-nombre'), correo = $('te-o-correo').value.trim().toLowerCase();
  const malos = [];
  if (nombre.length < 5 || !nombre.includes(' ')) malos.push(marcaMal('te-nombre', 'Escribe su nombre y sus apellidos.'));
  if (!(anos >= 0)) malos.push(marcaMal('te-nace', 'Pon su fecha de nacimiento.'));
  else if (anos < 12) malos.push(marcaMal('te-nace', 'Atiendo a partir de los 12 años. Si es un error, corrige la fecha.'));
  else if (anos > 17) malos.push(marcaMal('te-nace', 'Con 18 años o más reserva y firma por su cuenta. Si es un error, corrige la fecha.'));
  if (!dos && !$('te-solo').checked) {
    malos.push(marcaMal('te-dos', 'Elige una de las dos.'));
    const m = document.querySelector('#te-quien .ci-mal'); if (m) $('te-quien').appendChild(m);
  }
  if (dos) {
    if (otro.length < 5 || !otro.includes(' ')) malos.push(marcaMal('te-o-nombre', 'Escribe su nombre y sus apellidos.'));
    if (!/^[^\s@]+@[^\s@]+\.[^\s@]{2,}$/.test(correo)) malos.push(marcaMal('te-o-correo', 'Revisa su correo.'));
    else if (correo === String(miCorreo || '').toLowerCase()) malos.push(marcaMal('te-o-correo', 'Ese es tu correo. Hace falta el suyo.'));
  }
  if (malos.length) { $('te-estado').textContent = 'Revisa lo que está marcado en rojo.'; $(malos[0]).focus(); return; }
  $('te-enviar').disabled = true;
  try {
    /* Siempre del mismo tamaño: por el sobre no se sabe si firma uno o dos. */
    const cifrado = sellarHaciaElMac(conRelleno({ v: 1, tipo: 'reserva_adolescente', nombre, nacimiento, firma_solo: !dos,
      otro: dos ? { nombre: otro, correo } : null, escrito_en: ahoraLocal(), origen: 'cuenta' }, 2048), macPublica);
    const r = await api('datos_tercero', { cifrado });
    if (!r.ok && r.j.error !== 'ya_enviada') { $('te-estado').textContent = 'No se ha podido enviar. Inténtalo otra vez.'; return; }
    $('f-tercero').reset(); firmaTercero();
    if (!r.ok) { await panel(); return; }
    pintaTercero({ dia: r.j.dia });
    $('te-hecho-t').textContent = 'Hecho. Lo reviso y te digo cómo seguimos.';
    $('te-hecho').focus();
  } catch (_) {
    $('te-estado').textContent = 'No se ha podido enviar. Inténtalo otra vez.';
  } finally { $('te-enviar').disabled = false; }
});

/* --- Pagos ------------------------------------------------------------
   Del servidor: [{inicio, importe, pagado, reembolsado, url_pago}]. Cada
   sesión con su botón «Pagar la sesión» (va a Stripe; no pide entrar) o
   «Pagada ✓». Si una sesión de las próximas 48 horas sigue sin pagar,
   aviso arriba con el mismo botón. */
function fechaSesion(iso) {
  const t = new Date(iso);
  const hora = t.toLocaleTimeString('es-ES', { hour: '2-digit', minute: '2-digit', timeZone: 'Europe/Madrid' });
  return DIAS[t.getDay()] + ' ' + t.getDate() + ' de ' + MESES_L[t.getMonth()] + ', ' + hora;
}
function pintaPagos(lista) {
  const caja = $('c-pago'), c = $('pago-lista'), ir = $('ir-pago');
  c.innerHTML = ''; ir.hidden = true; ir.onclick = null;
  const ahora = Date.now();
  /* Lo que importa: lo pendiente (de la más cercana a la más lejana) y lo pagado reciente. */
  const pend = lista.filter(p => !p.pagado && p.url_pago);
  const pag = lista.filter(p => p.pagado).slice(-4).reverse();
  caja.hidden = !(pend.length || pag.length);
  pend.concat(pag).forEach(p => {
    const f = document.createElement('div'); f.className = 'fila pago-fila';
    const t = document.createElement('div'); t.className = 'texto';
    const n = document.createElement('strong'); n.textContent = 'Sesión del ' + fechaSesion(p.inicio);
    const q = document.createElement('p'); q.className = 'apunte'; q.textContent = p.importe + ' €' + (p.reembolsado ? ' · devuelto' : '');
    t.append(n, q); f.appendChild(t);
    if (p.pagado) {
      const e = document.createElement('span'); e.className = 'sello ok'; e.textContent = p.reembolsado ? 'Devuelta' : 'Pagada ✓';
      f.appendChild(e);
    } else {
      const a = document.createElement('button'); a.type = 'button'; a.className = 'boton'; a.textContent = 'Pagar la sesión';
      a.addEventListener('click', () => { location.href = p.url_pago; });
      f.appendChild(a);
    }
    c.appendChild(f);
  });
  /* Hasta que acaba la sesión (su `fin`, o 50 minutos), no una hora. */
  const cerca = pend.find(p => {
    const ini = new Date(p.inicio).getTime();
    return ini - ahora < 48 * 3600e3 && finSesion(ini, p.fin) > ahora;
  });
  if (cerca) {
    $('ir-pago-txt').textContent = 'De tu sesión del ' + fechaSesion(cerca.inicio) + '. Págala en un minuto.';
    ir.hidden = false;
    ir.onclick = () => { location.href = cerca.url_pago; };
    caja.classList.add('falta');
  } else caja.classList.remove('falta');
}

/* --- La próxima sesión ------------------------------------------------
   La publica el Mac sellada: {proxima: ISO, meet: url, cambiar?: url,
   nombre?: «Marta», fin?: ISO}. El botón de la videollamada se enciende
   10 minutos antes y se apaga cuando acaba la sesión: en `fin` si el Mac
   lo manda y, si no, a los 50 minutos (04-12: las sesiones duran 50).
   Solo se aceptan enlaces https: lo que se pinta como botón no puede ser
   otra cosa. */
/* Cuándo acaba una sesión que empieza en `ini` (ms): su `fin` si es
   creíble (de 15 minutos a 3 horas después) o, si no, 50 minutos. */
function finSesion(ini, fin) {
  const SESION_MIN = 50, f = fin ? new Date(fin).getTime() : NaN;
  return (!isNaN(f) && f - ini >= 15 * 60000 && f - ini <= 180 * 60000) ? f : ini + SESION_MIN * 60000;
}
const DIAS = ['domingo', 'lunes', 'martes', 'miércoles', 'jueves', 'viernes', 'sábado'];
const MESES_L = ['enero', 'febrero', 'marzo', 'abril', 'mayo', 'junio', 'julio',
                 'agosto', 'septiembre', 'octubre', 'noviembre', 'diciembre'];
let AGENDA = null, RELOJ_AG = null;
function esHttps(u) { try { return new URL(u).protocol === 'https:'; } catch (_) { return false; } }
/* 29-12: la sesión, al calendario del móvil. El título no dice de qué es: un
   calendario se comparte y sale en la pantalla bloqueada. */
function alCalendario(ini, fin, meet) {
  const z = (d) => d.toISOString().replace(/[-:]|\.\d{3}/g, '');
  const l = ['BEGIN:VCALENDAR', 'VERSION:2.0', 'PRODID:-//cuenta//ES', 'BEGIN:VEVENT',
             'UID:' + z(ini) + '@cuenta', 'DTSTAMP:' + z(new Date()), 'DTSTART:' + z(ini), 'DTEND:' + z(fin),
             'SUMMARY:Videollamada'].concat(esHttps(meet) ? ['LOCATION:' + meet] : [], ['END:VEVENT', 'END:VCALENDAR', '']);
  const u = URL.createObjectURL(new Blob([l.join('\r\n')], { type: 'text/calendar;charset=utf-8' }));
  const a = document.createElement('a'); a.href = u; a.download = 'videollamada.ics';
  document.body.appendChild(a); a.click(); a.remove();
  setTimeout(() => URL.revokeObjectURL(u), 4000);
}
async function pintaAgenda(meta, v) {
  const caja = $('c-agenda');
  if (RELOJ_AG) { clearInterval(RELOJ_AG); RELOJ_AG = null; }
  AGENDA = null;
  caja.hidden = true;
  $('hola').textContent = 'Hoy';
  if (!meta || Number(meta.para_v) !== Number(v)) return;
  const r = await api('abrir&id=' + encodeURIComponent(meta.id));
  if (!r.ok || !r.j.cifrado) return;
  let d;
  try { d = abrirDelMac(r.j.cifrado, miPublica, privada); } catch (_) { return; }
  if (d && typeof d.nombre === 'string' && d.nombre.trim()) {
    $('hola').textContent = 'Hola, ' + d.nombre.trim().split(/\s+/)[0];
  }
  const t = d && d.proxima ? new Date(d.proxima) : null;
  if (!t || isNaN(t)) return;
  const acaba = finSesion(t.getTime(), d.fin);
  if (acaba < Date.now()) return;
  AGENDA = d;
  /* El día, en grande; la hora, debajo. «jueves» con mayúscula porque
     abre la línea. */
  const diaS = DIAS[t.getDay()];
  $('ag-cuando').textContent = diaS.charAt(0).toUpperCase() + diaS.slice(1) + ' ' + t.getDate() + ' de ' + MESES_L[t.getMonth()];
  $('ag-hora').textContent = 'A las ' + String(t.getHours()).padStart(2, '0') + ':' +
    String(t.getMinutes()).padStart(2, '0') + ', por videollamada.';
  $('ag-cal').onclick = () => alCalendario(t, new Date(acaba), d.meet);
  const cambiar = $('ag-cambiar');
  cambiar.hidden = !esHttps(d.cambiar);
  if (!cambiar.hidden) cambiar.href = d.cambiar;
  const reloj = () => {
    const ahora = Date.now(), abre = t.getTime() - 10 * 60000, cierra = acaba;
    const b = $('ag-entrar');
    const listo = esHttps(d.meet) && ahora >= abre && ahora <= cierra;
    if (listo) { b.href = d.meet; b.removeAttribute('aria-disabled'); b.classList.remove('apagado'); }
    else { b.removeAttribute('href'); b.setAttribute('aria-disabled', 'true'); b.classList.add('apagado'); }
    $('ag-nota').textContent = listo ? 'Ya puedes entrar. Te espero.'
      : (ahora < abre ? 'El botón se activa 10 minutos antes.' : '');
  };
  reloj();
  RELOJ_AG = setInterval(reloj, 30000);
  caja.hidden = false;
}

/* --- Los mensajes ----------------------------------------------------
   Como una conversación: en orden, lo último abajo, junto a donde se
   escribe; lo de Adrián a la izquierda y lo tuyo a la derecha.

   Lo que escribe la persona va sellado a la clave del Mac, y eso su
   navegador no lo puede volver a abrir. Por eso, al enviar, se sella
   además una copia a SU clave (como la del consentimiento firmado): el
   servidor guarda dos bloques que no puede leer, y ella puede releer
   lo que escribió. Los mensajes de antes de esta copia salen como
   «enviado», sin texto. */
async function abreMio(m, v) {
  if (!m.copia_id || Number(m.copia_v) !== Number(v)) return null;
  const r = await api('abrir&id=' + encodeURIComponent(m.copia_id));
  if (!r.ok || !r.j.cifrado) return null;
  try { const x = abrirDelMac(r.j.cifrado, miPublica, privada);
        if (!x) return null;
        return { texto: x.texto || '', adjunto: x.adjunto || null, tamano: x.adjunto_tamano || null }; }
  catch (_) { return null; }
}
function tamanoLegible(n) {
  if (!n || isNaN(n)) return '';
  return n < 1024 * 1024 ? Math.max(1, Math.round(n / 1024)) + ' kB' : (n / 1048576).toFixed(1).replace('.', ',') + ' MB';
}
const DIA_HILO = (iso) => { const t = new Date(iso); return isNaN(t) ? '' : t.toLocaleDateString('es-ES', { weekday: 'long', day: 'numeric', month: 'long', timeZone: 'Europe/Madrid' }); };
async function pintaHilo(ms, v) {
  const caja = $('hilo');
  caja.innerHTML = '';
  if (!ms.length) {
    caja.appendChild(vacio('Todavía no hay mensajes. Lo que me escribas aquí lo leo en mi horario de consulta.'));
    return;
  }
  /* El servidor ya los da en orden (del primero al último). Un rótulo
     por día, para no repetir la fecha en cada burbuja. */
  let dia = '';
  for (const m of ms) {
    const dd = DIA_HILO(m.creado);
    if (dd && dd !== dia) { dia = dd; caja.appendChild(el('p', 'dia-hilo', dd)); }
    const mio = Number(m.direccion) === 1;
    const d = document.createElement('div');
    d.className = 'burbuja' + (mio ? ' mia' : '');
    const quien = document.createElement('p');
    quien.className = 'quien';
    quien.textContent = mio ? 'Tú' : 'Adrián';
    const cuerpo = document.createElement('p');
    cuerpo.className = 'cuerpo';
    let adj = null;
    if (mio) {
      const t = await abreMio(m, v);
      if (t && (t.texto || t.adjunto)) {
        cuerpo.textContent = t.texto;
        if (!t.texto) cuerpo.hidden = true;
        if (t.adjunto) adj = el('p', 'adjunto', '📎 ' + t.adjunto + (t.tamano ? ' · ' + tamanoLegible(t.tamano) : ''));
      } else {
        cuerpo.textContent = m.copia_id
          ? 'Mensaje enviado. Se guardó con tu contraseña anterior y ya no se puede releer aquí.'
          : 'Mensaje enviado. Este no se guardó para releerlo aquí.';
        d.classList.add('cerrada');
      }
    } else if (Number(m.para_v) !== Number(v)) {
      cuerpo.textContent = 'Este mensaje está cerrado con una llave anterior. Te lo reenvío.';
      d.classList.add('cerrada');
    } else {
      const r = await api('abrir&id=' + encodeURIComponent(m.id));
      try { const x = abrirDelMac(r.j.cifrado, miPublica, privada);
            cuerpo.textContent = (typeof x === 'string') ? x : (x.texto || ''); }
      catch (_) { cuerpo.textContent = 'No se ha podido abrir.'; d.classList.add('cerrada'); }
    }
    const f = document.createElement('p');
    f.className = 'cuando';
    f.textContent = hora(m.creado) || fecha(m.creado);
    d.append(quien, cuerpo);
    if (adj) d.appendChild(adj);
    d.appendChild(f);
    caja.appendChild(d);
  }
  hiloAlFinal();
}
/* Como un chat: se abre en lo último, sin animación. Si la ventana tiene
   scroll, tiene que poder enfocarse para moverla con el teclado. */
function hiloAlFinal() {
  const caja = $('hilo');
  if (!caja || caja.offsetParent === null) return;
  if (caja.scrollHeight > caja.clientHeight + 4) caja.tabIndex = 0; else caja.removeAttribute('tabindex');
  caja.style.scrollBehavior = 'auto'; caja.scrollTop = caja.scrollHeight; caja.style.scrollBehavior = '';
}

/* 30-12 (decisión de Adrián): aquí ya no se mira si lo escrito suena a riesgo.
   La pantalla no puede cambiar según lo que alguien escribe. Lo miran el Mac al
   recibirlo y la consola, con la lista de `src/portal/riesgo_frases.json`. */

/* Adjuntar un archivo al mensaje (17-10). Va sellado a la clave del Mac
   como el texto: el servidor transporta y no lee. Las fotos se reducen
   antes (una foto de móvil son 4 MB y para leerla sobran 2000 píxeles). */
async function reducirFoto(f) {
  const bm = await createImageBitmap(f);
  const k = Math.min(1, 2000 / Math.max(bm.width, bm.height));
  const cv = document.createElement('canvas');
  cv.width = Math.round(bm.width * k); cv.height = Math.round(bm.height * k);
  cv.getContext('2d').drawImage(bm, 0, 0, cv.width, cv.height);
  return await new Promise((ok, mal) => cv.toBlob(b => b ? ok(b) : mal(new Error('no')), 'image/jpeg', 0.85));
}
function aBase64(blob) {
  return new Promise((ok, mal) => {
    const r = new FileReader();
    r.onload = () => ok(String(r.result).split(',')[1] || '');
    r.onerror = () => mal(new Error('No he podido leer el archivo.'));
    r.readAsDataURL(blob);
  });
}
$('m-archivo').addEventListener('change', () => {
  const f = $('m-archivo').files && $('m-archivo').files[0];
  $('m-archivo-nombre').textContent = f ? '📎 ' + f.name : 'Foto, PDF o documento, hasta 15 MB. Va cifrado.';
});
/* Encima sigue diciendo «Lo voy a leer», y si no ha salido no es verdad. */
const NO_SALE = 'No se ha podido enviar: no lo he recibido. Lo que has escrito sigue aquí, inténtalo otra vez.';
$('m-enviar').addEventListener('click', async () => {
  const texto = $('m-texto').value.trim();
  const f = $('m-archivo').files && $('m-archivo').files[0];
  if (!texto && !f) return;
  $('m-enviar').disabled = true;
  $('m-estado').textContent = f ? 'Preparando el archivo…' : '';
  let enviado = false;
  try {
    let adjunto = null;
    if (f) {
      let blob = f, mime = f.type || 'application/octet-stream', nombre = (f.name || 'archivo').slice(0, 100);
      if (/^image\//.test(mime) && !/hei[cf]/i.test(mime)) {
        try { blob = await reducirFoto(f); mime = 'image/jpeg'; nombre = nombre.replace(/\.[^.]+$/, '') + '.jpg'; } catch (_) { blob = f; }
      }
      if (blob.size > 15 * 1024 * 1024) { $('m-estado').textContent = 'El archivo pasa de 15 MB. Prueba con una foto o una captura.'; return; }
      adjunto = { nombre, mime, tamano: blob.size, datos: await aBase64(blob) };
      $('m-estado').textContent = 'Enviando…';
    }
    const escrito_en = ahoraLocal();
    const cifrado = sellarHaciaElMac(Object.assign({ v: 1, tipo: 'mensaje', texto,
                                       escrito_en, origen: 'cuenta', cod_web: miCod },
                                       adjunto ? { adjuntos: [adjunto] } : {}),
                                     macPublica);
    /* Y una copia a su propia clave, para poder releerlo (del archivo,
       solo el nombre). */
    const copia = sellarHaciaElMac({ v: 1, tipo: 'mi_mensaje', texto, escrito_en,
                                     adjunto: adjunto ? adjunto.nombre : null,
                                     adjunto_tamano: adjunto ? adjunto.tamano : null }, miPublica);
    const r = await api('escribir', { cifrado, copia, adjunto: !!adjunto });
    if (!r.ok) {
      $('m-estado').textContent = r.j.error === 'despacio' ? 'No he recibido este último mensaje: has enviado muchos seguidos. Lo escrito sigue aquí; espera un poco y vuelve a enviarlo.'
        : r.j.error === 'demasiados archivos hoy' ? 'Has mandado muchos archivos hoy. Prueba mañana, o mándalo sin archivo.'
        : NO_SALE;
      return;
    }
    enviado = true;
    $('m-texto').value = '';
    $('m-archivo').value = '';
    $('m-archivo-nombre').textContent = 'Foto, PDF o documento, hasta 15 MB. Va cifrado.';
    $('m-estado').textContent = 'Enviado. Lo leeré en mi horario de consulta.';
    await panel();
  } catch (_) {
    if (!enviado) $('m-estado').textContent = NO_SALE;
  } finally { $('m-enviar').disabled = false; }
});

/* --- Los deberes ------------------------------------------------------ */
let DEBER = null;
async function abrirDeber(t) {
  DEBER = t;
  $('d-titulo').textContent = t.titulo;
  $('d-cuerpo').textContent = 'Abriendo…';
  ver('v-deber');
  const r = await api('tarea&id=' + encodeURIComponent(t.id));
  if (!r.ok) { $('d-cuerpo').textContent = 'No se ha podido traer.'; return; }
  try {
    const x = abrirDelMac(r.j.cifrado, miPublica, privada);
    pintaTexto($('d-cuerpo'), (typeof x === 'string') ? x : (x.texto || ''));
  } catch (_) {
    $('d-cuerpo').textContent = 'Esta tarea está cerrada con una llave anterior a tu ' +
      'contraseña actual. Te la vuelvo a mandar.';
  }
}
$('d-volver').addEventListener('click', panel);
$('d-hecho').addEventListener('click', async () => {
  $('d-hecho').disabled = true;
  try { await api('hecho', { id: DEBER.id }); await panel(); }
  finally { $('d-hecho').disabled = false; }
});

/* --- Firmar ----------------------------------------------------------
   Dos maneras. Un documento cualquiera se firma con el nombre, como
   siempre. El CONSENTIMIENTO (v3, 29-12, encargo de Legal) pide además los
   datos de identificación, los dos permisos y la contraseña otra vez. Todo
   va sellado al Mac: el servidor no ve ni el DNI, ni la dirección, ni qué
   documento es, ni qué se ha marcado.

   Qué documento es (individual, pareja, adolescente…) viene DENTRO del
   sobre que manda el Mac, junto al texto: {texto, consentimiento:{version,
   documento, clave, firmante, emitido, permisos_texto}}. Con la clave, el
   formulario enseña los campos que tocan (lib/consentimiento.php). Las
   casillas salen del propio texto. Si la huella del texto no es una de las
   definitivas, no se puede firmar. */
let FIRMA = null;
const esConsentimiento = (titulo) => /consentimiento/i.test(String(titulo || ''));
/* firma_v: 1 = solo el nombre; 2 y 3 = el v2, con datos; 4 = el v3. */
const FIRMA_V = 4;
const PERMISOS = ['grabacion_audio', 'permitir_claude'];
/* Sellar no esconde cuánto ocupa lo de dentro, y cada documento ocupa
   distinto: con `relleno`, todas las firmas y todas las copias miden igual y
   el servidor no puede saber por el tamaño cuál es cuál (29-12). */
function conRelleno(o, tam) {
  const largo = (x) => new TextEncoder().encode(JSON.stringify(x)).length;
  const y = Object.assign({}, o, { relleno: '' });
  y.relleno = 'x'.repeat((tam - largo(y) % tam) % tam);
  return y;
}

/* Las dos primeras cifras del código postal → provincia. */
const PROVINCIAS = ['Álava','Albacete','Alicante','Almería','Ávila','Badajoz','Illes Balears','Barcelona','Burgos',
  'Cáceres','Cádiz','Castellón','Ciudad Real','Córdoba','A Coruña','Cuenca','Girona','Granada','Guadalajara',
  'Gipuzkoa','Huelva','Huesca','Jaén','León','Lleida','La Rioja','Lugo','Madrid','Málaga','Murcia','Navarra',
  'Ourense','Asturias','Palencia','Las Palmas','Pontevedra','Salamanca','Santa Cruz de Tenerife','Cantabria',
  'Segovia','Sevilla','Soria','Tarragona','Teruel','Toledo','Valencia','Valladolid','Bizkaia','Zamora',
  'Zaragoza','Ceuta','Melilla'];

let CIF = null;   // {html, documentos, huellas, avisos, permisos, retirar, etiquetas}
let CIF_PIDE = null;

/* 28-12: el formulario, las declaraciones y las etiquetas de lo firmado los
   da el servidor solo con la sesión iniciada (acción ci_formulario): la
   página se la baja cualquiera, y estos textos son para quien firma.
   Devuelve null si no se han podido traer; la próxima vez se vuelve a pedir. */
function traeCI() {
  if (CIF) return Promise.resolve(CIF);
  if (!CIF_PIDE) CIF_PIDE = api('ci_formulario').then(r => {
    if (!r.ok || !r.j.html || !r.j.documentos || !r.j.etiquetas) return null;
    /* HTML nuestro y fijo (lib/consentimiento.php), sin nada de nadie. */
    $('s-datos').innerHTML = r.j.html;
    CIF = r.j;
    montaCI();
    return CIF;
  }).catch(() => null).finally(() => { CIF_PIDE = null; });
  return CIF_PIDE;
}

function documentoValido(tipo, n) {
  const L = 'TRWAGMYFPDXBNJZSQVHLCKE';
  if (tipo === 'DNI') { const m = /^(\d{8})([A-Z])$/.exec(n); return !!m && L[Number(m[1]) % 23] === m[2]; }
  if (tipo === 'NIE') { const m = /^([XYZ])(\d{7})([A-Z])$/.exec(n);
    return !!m && L[Number('XYZ'.indexOf(m[1]) + m[2]) % 23] === m[3]; }
  return /^[A-Z0-9]{5,20}$/.test(n);
}
const sinMarcas = (t) => String(t || '').normalize('NFD').replace(/[̀-ͯ]/g, '').toLowerCase().replace(/[^a-zñ ]/g, ' ').replace(/\s+/g, ' ').trim();
function edad(iso) {
  const n = new Date(iso + 'T12:00:00'), h = new Date();
  let e = h.getFullYear() - n.getFullYear();
  if (h.getMonth() < n.getMonth() || (h.getMonth() === n.getMonth() && h.getDate() < n.getDate())) e--;
  return e;
}
function marcaMal(id, msg) {
  const e = $(id);
  e.setAttribute('aria-invalid', 'true');
  let p = e.parentElement.querySelector('.ci-mal');
  if (!p) { p = document.createElement('p'); p.className = 'ci-mal'; e.parentElement.appendChild(p); }
  p.textContent = msg;
  /* Que el lector de pantalla lea el fallo al llegar al campo. */
  p.id = id + '-mal';
  if (e.dataset.desc === undefined) e.dataset.desc = e.getAttribute('aria-describedby') || '';
  e.setAttribute('aria-describedby', (e.dataset.desc + ' ' + p.id).trim());
  return id;
}
function limpiaMal() {
  document.querySelectorAll('#s-datos [aria-invalid]').forEach(e => {
    e.removeAttribute('aria-invalid');
    if (e.dataset.desc) e.setAttribute('aria-describedby', e.dataset.desc); else e.removeAttribute('aria-describedby');
  });
  document.querySelectorAll('#s-datos .ci-mal').forEach(e => e.remove());
}


/* --- El texto del v3, pintado -----------------------------------------
   Igual que pintaTexto (la cadena que se firma no se toca y todo va con
   textContent), con lo que trae este: **negrita**, «## » y «### », y las
   casillas EN SU SITIO, con las palabras del documento.
   `marcas` null = para firmar (casillas de verdad, sin marcar);
   {permisos, quiere} = ya firmado (☑ y ☐, con «sí» o «no» escrito). */
const sinNegrita = (t) => String(t).replace(/\*\*/g, '').trim();
function conNegrita(e, t) {
  String(t).split('**').forEach((x, i) => {
    if (!x) return;
    if (i % 2) { const b = document.createElement('strong'); b.textContent = x; e.append(b); }
    else e.append(x);
  });
  return e;
}
function pintaV3(caja, texto, ci, marcas) {
  caja.replaceChildren();
  caja.classList.add('texto-largo', 'texto-v3');
  let n = 0, lista = null, grupo = null, rotulo = null, previa = false;
  const pon = (tag, t, clase) => { const e = document.createElement(tag); if (clase) e.className = clase; conNegrita(e, t); caja.append(e); return e; };
  const enGrupo = (rol) => {
    if (!grupo) {
      grupo = document.createElement('div');
      grupo.className = 'v3-grupo'; grupo.setAttribute('role', rol);
      if (rotulo) grupo.setAttribute('aria-labelledby', rotulo);
      caja.append(grupo);
    }
    return grupo;
  };
  const opcion = (tipo, id, nombre, valor, t) => {
    const l = document.createElement('label'); l.className = 'opcion v3-op'; l.htmlFor = id;
    const i = document.createElement('input'); i.type = tipo; i.id = id; i.value = valor; if (nombre) i.name = nombre;
    const x = document.createElement('span'); conNegrita(x, t);
    l.append(i, x); return l;
  };
  const dicho = (si, t) => {
    const p = document.createElement('p'); p.className = 'v3-dicho';
    p.append(si ? '☑ ' : '☐ '); conNegrita(p, t);
    const b = document.createElement('strong'); b.textContent = si ? ' Sí.' : ' No.'; p.append(b);
    return p;
  };
  String(texto).replace(/\r\n?/g, '\n').split('\n').forEach(l => {
    const t = l.trim();
    if (!t) { lista = null; grupo = null; previa = false; return; }
    if (n === 0) { pon('h2', t, 'doc-t'); n = 1; previa = true; return; }
    if (n === 1) { n = 2; if (previa) { pon('p', t, 'doc-sub'); return; } }
    if (/^#{2,3}\s/.test(t)) { lista = grupo = null; pon(t.startsWith('###') ? 'h4' : 'h3', t.replace(/^#+\s*/, '')); return; }
    if (t.startsWith('- ')) {
      grupo = null;
      if (!lista) { lista = document.createElement('ul'); lista.className = 'apartados v3-puntos'; caja.append(lista); }
      const li = document.createElement('li'); conNegrita(li, t.slice(2)); lista.append(li); return;
    }
    lista = null;
    if (t.startsWith('[ ] ')) {
      const k = PERMISOS.find(p => (ci.permisos_texto || {})[p] === sinNegrita(t.slice(4)));
      enGrupo('group').append(marcas ? dicho(!!(marcas.permisos || {})[k], t.slice(4)) : opcion('checkbox', 'pe-' + k, null, k, t.slice(4)));
      return;
    }
    if (t.startsWith('( ) ')) {
      const si = /^sí$/i.test(sinNegrita(t.slice(4)));
      enGrupo(marcas ? 'group' : 'radiogroup').append(marcas ? dicho(marcas.quiere === si, t.slice(4)) : opcion('radio', 'qu-' + (si ? 'si' : 'no'), 'qu', si ? 'si' : 'no', t.slice(4)));
      return;
    }
    grupo = null;
    const p = pon('p', t);
    if (/^\*\*[^*]+\*\*$/.test(t)) { p.id = rotulo = 'v3-r' + caja.children.length + (marcas ? 'f' : ''); p.classList.add('v3-rotulo'); }
  });
}

/* ¿Es uno de los definitivos, y dice lo que tiene que decir? Devuelve su
   formulario o null. Las casillas se buscan por su texto exacto. */
function defV3(d, h) {
  const ci = d && d.consentimiento;
  if (!ci || ci.version !== 'v3' || !CIF) return null;
  const def = CIF.documentos[ci.clave];
  if (!def || def.firmante !== ci.firmante || CIF.huellas[h] !== ci.clave) return null;
  const lineas = String(d.texto).split('\n').filter(l => l.startsWith('[ ] ')).map(l => sinNegrita(l.slice(4)));
  const pt = ci.permisos_texto || {};
  if (def.permisos === false) return lineas.length ? null : def;
  return lineas.length === 2 && PERMISOS.every((k, i) => pt[k] && pt[k] === lineas[i]) ? def : null;
}

/* --- El formulario ----------------------------------------------------- */
const pide = (b) => !!FIRMA && !!FIRMA.def && FIRMA.def.bloques.includes(b);
const cifras = (t) => (String(t).match(/\d/g) || []).length;
/* De España, 9 cifras; de fuera, con prefijo. */
const telefonoMal = (t) => !/^[+\d\s().-]+$/.test(t) || cifras(t) < (/^(\+|00)/.test(t) ? 8 : 9);
const fechaMal = (f) => !/^\d{4}-\d{2}-\d{2}$/.test(f) || edad(f) > 110 || edad(f) < 0;
const fueraDe = (f, [min, max]) => edad(f) < min || (max !== null && edad(f) > max);

/* Lee y comprueba el formulario. Devuelve {datos, patria, casillas}
   o null (y deja marcado lo que falla, con el foco en el primero). */
function leeDatos() {
  limpiaMal();
  const def = FIRMA.def;
  const v = (id) => $(id).value.trim();
  const malos = [];
  const mal = (id, msg) => malos.push(marcaMal(id, msg));
  if (v('ci-nombre').length < 2) mal('ci-nombre', 'Escribe tu nombre.');
  if (v('ci-apellidos').length < 2) mal('ci-apellidos', 'Escribe tus apellidos.');
  const datos = { nombre: v('ci-nombre'), apellidos: v('ci-apellidos') };
  if (pide('documento')) {
    const tipo = $('ci-doc-tipo').value, num = v('ci-doc').toUpperCase().replace(/[\s.-]/g, '');
    if (!documentoValido(tipo, num)) mal('ci-doc', tipo === 'Pasaporte' ? 'Revisa el número del pasaporte.'
      : tipo === 'Documento de la UE' ? 'Revisa el número: entre 5 y 20 letras o números.' : 'Revisa el número: la letra no cuadra con los números.');
    Object.assign(datos, { documento_tipo: tipo, documento_numero: num });
  }
  if (pide('nacimiento')) {
    const nac = $('ci-nac').value;
    if (fechaMal(nac)) mal('ci-nac', 'Pon tu fecha de nacimiento.');
    else if (fueraDe(nac, def.edad)) mal('ci-nac', def.edad_mal);
    datos.fecha_nacimiento = nac;
  }
  if (pide('telefono')) {
    if (telefonoMal(v('ci-tel'))) mal('ci-tel', 'Revisa el teléfono. Si no es de España, con el prefijo.');
    datos.telefono = v('ci-tel');
  }
  if (pide('domicilio')) {
    const pais = $('ci-pais').value, es = pais === 'España', cp = v('ci-cp').toUpperCase();
    if (v('ci-dir').length < 5) mal('ci-dir', 'Escribe la calle y el número.');
    if (es ? !/^(0[1-9]|[1-4]\d|5[0-2])\d{3}$/.test(cp) : !/^[A-Z0-9][A-Z0-9 -]{1,9}$/.test(cp))
      mal('ci-cp', es ? 'Un código postal de España, de 5 cifras.' : 'Revisa el código postal.');
    if (v('ci-loc').length < 2) mal('ci-loc', 'Escribe la localidad.');
    if (es && v('ci-prov').length < 2) mal('ci-prov', 'Escribe la provincia.');
    datos.domicilio = { direccion: v('ci-dir'), codigo_postal: cp, localidad: v('ci-loc'), provincia: v('ci-prov') || null, pais };
  }
  datos.correo = miCorreo || null;
  if (pide('emergencia')) {
    const em = { nombre: v('ci-em-nombre'), relacion: v('ci-em-rel'), telefono: v('ci-em-tel') };
    const hay = em.nombre || em.relacion || em.telefono;
    if (hay && (!em.nombre || telefonoMal(em.telefono)))
      mal(em.nombre ? 'ci-em-tel' : 'ci-em-nombre', 'Si pones a alguien, con su nombre y su teléfono.');
    datos.contacto_emergencia = hay ? em : null;
  }
  if (pide('confianza')) {
    if (v('ci-ad-nombre').length < 2) mal('ci-ad-nombre', 'Escribe su nombre.');
    if (telefonoMal(v('ci-ad-tel'))) mal('ci-ad-tel', 'Revisa su teléfono.');
    datos.adulto_confianza = { nombre: v('ci-ad-nombre'), telefono: v('ci-ad-tel') };
  }
  if (pide('menor')) {
    if (v('ci-me-nombre').length < 5 || !v('ci-me-nombre').includes(' ')) mal('ci-me-nombre', 'Escribe su nombre y sus apellidos.');
    datos.adolescente = { nombre: v('ci-me-nombre') };
    if (pide('menor_nacimiento')) {
      const nac = $('ci-me-nac').value;
      if (fechaMal(nac)) mal('ci-me-nac', 'Pon su fecha de nacimiento.');
      else if (fueraDe(nac, def.edad_menor)) mal('ci-me-nac', def.edad_mal);
      datos.adolescente.fecha_nacimiento = nac;
    }
  }
  let patria = null;
  if (pide('patria')) {
    patria = (document.querySelector('[name="ci-patria"]:checked') || {}).value || null;
    if (!patria) { mal('ci-patria', 'Elige una de las dos.'); }
  }
  if (malos.length) {
    const e = $(malos[0]);
    (e.matches('fieldset') ? e.querySelector('input') : e).focus();
    return null;
  }
  const casillas = {};
  Object.keys(def.declara).forEach(k => { casillas[k] = true; });
  return { datos, patria, casillas };
}

/* ¿Vale lo que hay, sin dejar nada marcado ni mover el foco? */
function leeDatosSinMarcar() {
  const f = document.activeElement;
  const d = leeDatos();
  limpiaMal();
  if (f && f.focus) f.focus();
  return d;
}

/* Si ya firmó antes con datos (otra versión, otro documento), se le
   rellenan desde SU copia firmada, que solo abre su llave. */
async function rellenaDeAntes() {
  for (const d of DOCS) {
    if (!d.copia_id || Number(d.copia_v) !== Number(miV)) continue;
    try {
      const r = await api('abrir&id=' + encodeURIComponent(d.copia_id));
      const c = r.ok && r.j.cifrado ? abrirDelMac(r.j.cifrado, miPublica, privada) : null;
      const x = c && c.firma && c.firma.datos;
      if (!x) continue;
      const pon = (id, val) => { if (val && !$(id).value) $(id).value = val; };
      const dm = x.domicilio || {}, e = x.contacto_emergencia || {}, a = x.adulto_confianza || {}, m = x.adolescente || {};
      if (dm.pais && Array.from($('ci-pais').options).some(o => o.value === dm.pais)) { $('ci-pais').value = dm.pais; alCambiarPais(); }
      if (x.documento_tipo) $('ci-doc-tipo').value = x.documento_tipo;
      [['ci-nombre', x.nombre], ['ci-apellidos', x.apellidos], ['ci-doc', x.documento_numero], ['ci-nac', x.fecha_nacimiento],
       ['ci-tel', x.telefono], ['ci-dir', dm.direccion], ['ci-cp', dm.codigo_postal], ['ci-loc', dm.localidad], ['ci-prov', dm.provincia],
       ['ci-em-nombre', e.nombre], ['ci-em-rel', e.relacion], ['ci-em-tel', e.telefono],
       ['ci-ad-nombre', a.nombre], ['ci-ad-tel', a.telefono], ['ci-me-nombre', m.nombre], ['ci-me-nac', m.fecha_nacimiento]
      ].forEach(([id, val]) => pon(id, val));
      return true;
    } catch (_) { /* una copia con una llave anterior: se sigue buscando */ }
  }
  return false;
}

/* Los datos de quien firma, como filas: el resumen y la copia firmada. */
function filasDatos(x) {
  const dm = x.domicilio, em = x.contacto_emergencia, ad = x.adulto_confianza, me = x.adolescente;
  const dia = (f) => String(f || '').split('-').reverse().join('/');
  return [['Nombre y apellidos', (x.nombre || '') + ' ' + (x.apellidos || '')],
    x.documento_numero && [x.documento_tipo || 'Documento', x.documento_numero],
    x.fecha_nacimiento && ['Fecha de nacimiento', dia(x.fecha_nacimiento)],
    dm && ['Domicilio', [dm.direccion, [dm.codigo_postal, dm.localidad].filter(Boolean).join(' '), dm.provincia,
                         dm.pais && dm.pais !== 'España' ? dm.pais : null].filter(Boolean).join(', ')],
    x.telefono && ['Teléfono', x.telefono], x.correo && ['Correo electrónico', x.correo],
    em !== undefined && ['Contacto en una emergencia', em ? em.nombre + (em.relacion ? ' (' + em.relacion + ')' : '') + ' · ' + em.telefono : 'No indicado'],
    ad && ['Adulto de confianza', ad.nombre + ' · ' + ad.telefono],
    me && ['El o la adolescente', me.nombre + (me.fecha_nacimiento ? ' · ' + dia(me.fecha_nacimiento) : '')]
  ].filter(Boolean);
}
function datosAbiertos(abiertos) {
  $('ci-campos').hidden = !abiertos;
  $('ci-resumen').hidden = abiertos;
}
function alCambiarPais() {
  const es = $('ci-pais').value === 'España';
  $('ci-prov-e').textContent = es ? 'Provincia *' : 'Región o provincia';
  if (es) $('ci-prov').setAttribute('required', ''); else $('ci-prov').removeAttribute('required');
}
/* Lo que se engancha a los campos, cuando ya están (traeCI). */
function montaCI() {
  $('ci-cambiar').addEventListener('click', () => { datosAbiertos(true); $('ci-nombre').focus(); });
  $('ci-pais').addEventListener('change', alCambiarPais);
  $('ci-cp').addEventListener('input', () => {
    const cp = $('ci-cp').value.trim();
    const n = Number(cp.slice(0, 2));
    if ($('ci-pais').value === 'España' && /^\d{5}$/.test(cp) && n >= 1 && n <= 52) $('ci-prov').value = PROVINCIAS[n - 1];
  });
  $('ci-doc-tipo').addEventListener('change', () => {
    $('ci-doc-p').textContent = { DNI: 'Con la letra. Por ejemplo, 12345678Z.', NIE: 'Con las dos letras. Por ejemplo, X1234567L.',
                                  Pasaporte: 'El de tu país, si no tienes DNI ni NIE.',
                                  'Documento de la UE': 'El documento nacional de identidad de tu país. Para España, elige DNI o NIE.' }[$('ci-doc-tipo').value];
  });
  $('ci-patria').addEventListener('change', (ev) => {
    if (ev.target.name !== 'ci-patria') return;   // el archivo también está aquí dentro
    const solo = ev.target.value === 'solo';
    $('ci-acredita-c').hidden = !solo;
    $('ci-patria-p').textContent = solo
      ? 'Lo reviso contigo antes de empezar. Desde esta cuenta no se avisa a nadie más.'
      : 'La otra persona firma su hoja en su propia cuenta. Empezamos cuando estén vuestras dos firmas y la hoja del o la adolescente.';
  });
  ['ci-nombre', 'ci-apellidos'].forEach(id => $(id).addEventListener('input', () => {
    if (!FIRMA || !FIRMA.def || FIRMA.nombreTocado) return;
    $('s-nombre').value = ($('ci-nombre').value.trim() + ' ' + $('ci-apellidos').value.trim()).trim();
  }));
}
$('s-nombre').addEventListener('input', () => { if (FIRMA) FIRMA.nombreTocado = true; });

/* El formulario del documento que toca: sus campos y sus declaraciones. */
function preparaFormulario(def) {
  $('s-datos').reset(); limpiaMal(); datosAbiertos(true); alCambiarPais();
  $('ci-patria-p').textContent = ''; $('ci-acredita-c').hidden = true;
  document.querySelectorAll('#s-datos [data-b]').forEach(e => { e.hidden = !def.bloques.includes(e.dataset.b); });
  $('ci-em-t').textContent = def.emergencia_t || 'Solo se usaría si hubiera un riesgo grave. Si pones a alguien, díselo.';
  $('ci-declara').replaceChildren(...Object.values(def.declara).map(t => el('li', null, t)));
}

/* --- Lo que ha marcado ------------------------------------------------- */
const conPermisos = () => !!FIRMA && !!FIRMA.def && FIRMA.def.permisos !== false;
const marcado = () => { const o = {}; PERMISOS.forEach(k => { o[k] = !!($('pe-' + k) || {}).checked; }); return o; };
const quiere = () => (document.querySelector('[name="qu"]:checked') || {}).value || null;
function pintaMarcado() {
  const q = !!FIRMA && !!FIRMA.def && !!FIRMA.def.quiere;
  $('s-marcado').hidden = !conPermisos();
  if (!conPermisos()) return;
  const m = marcado(), li = PERMISOS.map(k => el('li', null, CIF.permisos[k] + ': ' + (m[k] ? 'sí' : 'no') + '.'));
  if (q) li.unshift(el('li', null, 'Empezar la terapia: ' + ({ si: 'sí', no: 'no, o tengo dudas' }[quiere()] || 'sin contestar') + '.'));
  $('s-marcado-l').replaceChildren(...li);
  /* «No, o tengo dudas»: no se firma. Se lo digo a Adrián y se habla. */
  const no = q && quiere() === 'no';
  $('s-pide').hidden = no;
  $('s-datos').hidden = no;
  $('s-firmar').textContent = no ? 'Quiero hablarlo antes' : 'Firmar';
  $('s-dudas').hidden = !no;
}
$('s-cuerpo').addEventListener('change', () => { $('s-estado').textContent = ''; pintaMarcado(); });
$('s-marcado-ir').addEventListener('click', () => { const e = document.querySelector('#s-cuerpo input'); if (e) { e.scrollIntoView({ block: 'center' }); e.focus({ preventScroll: true }); } });

/* El aviso (Legal, 29-12): qué falta, o null si no falta nada. */
function faltaPermiso(m) {
  if (m.grabacion_audio) return m.permitir_claude ? null : 'falta_ia';
  return m.permitir_claude ? 'solo_ia' : 'ninguna';
}
function avisaPermisos(cual) {
  const a = CIF.avisos, d = $('permisos-dialogo');
  $('pd-t').textContent = a.titulo;
  $('pd-x').textContent = (cual === 'solo_ia' ? a.solo_ia : a.empieza[cual] + ' ' + a.sigue[FIRMA.def.aviso]) + ' ' + a.pregunta;
  $('pd-si').textContent = a.si; $('pd-no').textContent = a.no;
  return new Promise(res => {
    let v = false;
    const si = () => { v = true; d.close(); }, no = () => d.close();
    $('pd-si').addEventListener('click', si); $('pd-no').addEventListener('click', no);
    d.addEventListener('close', () => { $('pd-si').removeEventListener('click', si); $('pd-no').removeEventListener('click', no); res(v); }, { once: true });
    d.showModal(); $('pd-t').focus();
  });
}

async function abrirFirma(id, titulo) {
  const esta = FIRMA = { id, titulo, texto: null, def: null, ci: null, nombreTocado: false, avisado: null };
  $('s-firmar').disabled = true;
  $('s-firmar').textContent = 'Firmar';
  $('s-titulo').textContent = titulo || 'Documento';
  $('s-cuerpo').textContent = 'Abriendo…';
  $('s-cuerpo').classList.remove('texto-v3');
  $('s-estado').textContent = '';
  $('s-nombre').value = '';
  $('s-clave').value = '';
  $('s-datos').hidden = true;   // se enseña cuando ha llegado (traeCI)
  $('s-marcado').hidden = true;
  $('s-pide').hidden = false;
  $('s-dudas').hidden = true;
  $('s-clave-c').hidden = true;
  $('s-firma-a').textContent = 'Para firmarlo, escribe tu nombre y apellidos tal como aparecen en tu DNI. Queda registrada la fecha y la hora.';
  ver('v-firmar');
  const r = await api('abrir&id=' + encodeURIComponent(id));
  if (FIRMA !== esta) return;   // mientras llegaba, abrió otro
  if (!r.ok || !r.j.cifrado) { $('s-cuerpo').textContent = 'No se ha podido traer.'; return; }
  let d;
  try { d = abrirDelMac(r.j.cifrado, miPublica, privada); } catch (_) { $('s-cuerpo').textContent = 'No se ha podido abrir.'; return; }
  const texto = (typeof d === 'string') ? d : (d.texto || '');
  if (!(d && d.consentimiento) && !esConsentimiento(titulo)) {
    esta.texto = texto;
    /* Se PINTA estructurado; FIRMA.texto, que es lo que se firma y se
       hashea, se queda exactamente como llegó. */
    pintaTexto($('s-cuerpo'), texto);
    /* Solo se puede firmar lo que se ha podido leer. */
    $('s-firmar').disabled = !texto;
    return;
  }
  const ci = await traeCI();
  if (FIRMA !== esta) return;
  if (!ci) { $('s-cuerpo').textContent = 'No se ha podido cargar el formulario y no se ha firmado nada. Vuelve atrás e inténtalo otra vez. Si sigue igual, escríbeme a hola@adricamente.com.'; return; }
  const def = defV3(d, await huellaDe(texto));
  if (FIRMA !== esta) return;
  if (!def) {
    $('s-cuerpo').textContent = 'Este documento ya no es el vigente, así que no hay que firmarlo. Te mando el nuevo a tu cuenta. No tienes que hacer nada.';
    return;
  }
  esta.texto = texto; esta.def = def; esta.ci = d.consentimiento;
  pintaV3($('s-cuerpo'), texto, d.consentimiento, null);
  preparaFormulario(def);
  $('s-datos').hidden = false;
  $('s-clave-c').hidden = false;
  $('s-firma-a').textContent = (def.permisos === false ? '' : 'Al firmar confirmas lo que has marcado y las declaraciones de arriba. ')
    + 'Escribe tu nombre y apellidos como en tu documento de identidad y tu contraseña. Quedan registradas la fecha, la hora, tu dirección IP y el navegador, como prueba de la firma. Te llega un correo de confirmación.';
  if (def.permisos === false) $('s-titulo').textContent = texto.split('\n')[0];   // en la lista, todos se llaman igual
  pintaMarcado();
  $('s-firmar').disabled = false;
  if (await rellenaDeAntes() && FIRMA === esta) {
    if (!esta.nombreTocado) $('s-nombre').value = ($('ci-nombre').value.trim() + ' ' + $('ci-apellidos').value.trim()).trim();
    /* Ya los dio: se le enseñan en limpio y no tiene que escribirlos. Solo
       si no falta ninguno de los de este documento. */
    const patria = document.querySelector('[name="ci-patria"]');
    if (pide('patria')) patria.checked = true;            // solo para poder leer el resto
    const x = leeDatosSinMarcar();
    if (pide('patria')) patria.checked = false;
    if (x) {
      const l = $('ci-resumen-l'); l.textContent = '';
      filasDatos(x.datos).forEach(([k, t]) => { l.appendChild(el('dt', null, k)); l.appendChild(el('dd', null, t)); });
      datosAbiertos(false);
    }
  }
}
$('s-volver').addEventListener('click', panel);

/* La hoja del adolescente con «No, o tengo dudas» (Legal, punto 7): no se
   firma nada; le llega a Adrián como un mensaje suyo, sellado. El mensaje no
   dice lo que marcó: se queda en su hilo, y quizá alguien más mire su cuenta.
   Eso va en `consentimiento`, que solo lee el Mac. */
async function diceQueNo() {
  if (FIRMA.dicho) { $('s-estado').textContent = 'Ya me ha llegado. Lo hablamos tú y yo.'; return; }
  $('s-firmar').disabled = true;
  try {
    const texto = 'Quiero hablar contigo antes de empezar.', escrito_en = ahoraLocal();
    const { version, documento, clave, firmante } = FIRMA.ci;
    const cifrado = sellarHaciaElMac({ v: 1, tipo: 'mensaje', texto, escrito_en, origen: 'cuenta', cod_web: miCod,
                                       firmante: { rol: firmante, unico: false }, consentimiento: { version, documento, clave, empezar: false, sobre: FIRMA.id } }, macPublica);
    const copia = sellarHaciaElMac({ v: 1, tipo: 'mi_mensaje', texto, escrito_en }, miPublica);
    const r = await api('escribir', { cifrado, copia });
    if (!r.ok) { $('s-estado').textContent = 'No se ha podido enviar. Inténtalo otra vez.'; return; }
    FIRMA.dicho = true;
    $('s-estado').textContent = 'Me ha llegado y no has firmado nada. Antes de empezar lo hablamos tú y yo.';
  } finally { $('s-firmar').disabled = false; }
}

async function mandaAcredita(f) {
  try {
    let blob = f, mime = f.type || 'application/octet-stream', nombre = (f.name || 'documento').slice(0, 100);
    if (/^image\//.test(mime) && !/hei[cf]/i.test(mime)) {
      try { blob = await reducirFoto(f); mime = 'image/jpeg'; nombre = nombre.replace(/\.[^.]+$/, '') + '.jpg'; } catch (_) { blob = f; }
    }
    if (blob.size > 15 * 1024 * 1024) return false;
    const texto = 'Documento que acredita que firmo solo yo el consentimiento.', escrito_en = ahoraLocal();
    const { version, documento, clave, firmante } = FIRMA.ci;
    const r = await api('escribir', { adjunto: true,
      cifrado: sellarHaciaElMac({ v: 1, tipo: 'mensaje', texto, escrito_en, origen: 'cuenta', cod_web: miCod,
                                  adjuntos: [{ nombre, mime, tamano: blob.size, datos: await aBase64(blob) }],
                                  firmante: { rol: firmante, unico: true }, consentimiento: { version, documento, clave, acredita: true, sobre: FIRMA.id } }, macPublica),
      copia: sellarHaciaElMac({ v: 1, tipo: 'mi_mensaje', texto, escrito_en, adjunto: nombre, adjunto_tamano: blob.size }, miPublica) });
    return r.ok;
  } catch (_) { return false; }
}

$('s-firmar').addEventListener('click', async () => {
  if (!FIRMA || !FIRMA.texto) return;
  const nombre = $('s-nombre').value.trim().replace(/\s+/g, ' ');
  const def = FIRMA.def;
  let extra = null, permisos = null;
  if (def) {
    if (def.quiere) {
      if (!quiere()) { $('s-estado').textContent = 'Contesta antes si quieres empezar la terapia.'; $('s-marcado-ir').click(); return; }
      if (quiere() === 'no') { await diceQueNo(); return; }
    }
    /* Si algo de lo de antes ya no vale (p. ej., un teléfono que se quedó
       corto), se abren los campos para que lo vea marcado. */
    if ($('ci-campos').hidden && !leeDatosSinMarcar()) datosAbiertos(true);
    extra = leeDatos();
    if (!extra) { $('s-estado').textContent = 'Revisa lo que está marcado en rojo.'; return; }
    if (sinMarcas(nombre) !== sinMarcas(extra.datos.nombre + ' ' + extra.datos.apellidos)) {
      $('s-estado').textContent = 'La firma tiene que ser tu nombre y tus apellidos, igual que arriba.';
      $('s-nombre').focus(); return;
    }
    if (!$('s-clave').value) { $('s-estado').textContent = 'Escribe tu contraseña para confirmar que eres tú.'; $('s-clave').focus(); return; }
    if (conPermisos()) {
      permisos = marcado();
      const falta = faltaPermiso(permisos);
      /* Una sola vez por documento: si vuelve a pulsar, firma lo que haya. */
      if (falta && !FIRMA.avisado) {
        const esta = FIRMA;
        esta.avisado = falta;
        if (!await avisaPermisos(falta)) {
          const e = $('pe-' + PERMISOS.find(k => !permisos[k]));
          e.scrollIntoView({ block: 'center' }); e.focus({ preventScroll: true });
          return;
        }
        if (FIRMA !== esta) return;
      }
    }
  } else if (nombre.length < 5) {
    $('s-estado').textContent = 'Escribe tu nombre y apellidos completos.';
    return;
  }
  $('s-firmar').disabled = true;
  try {
    /* La huella del texto EXACTO que tenía delante: así la firma dice
       qué se firmó, no solo cuándo. */
    const h = await huellaDe(FIRMA.texto);
    /* El consentimiento: la contraseña otra vez. El servidor la comprueba
       como al entrar y devuelve un permiso de diez minutos para esta
       firma, con su hora, la IP y el navegador que ve, que van DENTRO
       del sobre sellado. */
    let servidor = null, permiso = null;
    if (def) {
      $('s-estado').textContent = 'Comprobando…';
      try {
        const s = await api('sal', { correo: miCorreo });
        const otra = await entrarConServidor($('s-clave').value, s.j.sal, async (auth) => {
          const c = await api('confirmar_firma', { auth });
          if (!c.ok) throw new Error(c.j.error || 'no');
          servidor = c.j.servidor; permiso = c.j.permiso;
          return c.j.envuelta;
        });
        olvidarPrivada(otra);
      } catch (e) {
        $('s-estado').textContent = e && e.message === 'SIN_RED' ? 'No hay conexión. No has firmado nada: inténtalo otra vez.' : 'La contraseña no es correcta.';
        $('s-clave').focus(); return;
      } finally { $('s-clave').value = ''; }
    }
    const firmado_en = ahoraLocal();
    const firma = { nombre, firmado_en, documento_sha256: h };
    /* La firma va sellada al Mac: él tiene la prueba completa de qué
       se firmó, con qué datos y cuándo. El servidor solo apunta que se
       firmó y la hora. Lo que decía cada casilla y cada declaración va tal
       cual: la prueba es lo que leyó, no lo que pone hoy en el código.
       `casillas`: las declaraciones (las hace la propia firma, todas a true)
       y los dos permisos, `grabacion_audio` y `permitir_claude`, con lo que
       marcó de verdad. Formato cerrado con Offline el 29-12. */
    if (def) Object.assign(firma, {
      datos: extra.datos, casillas: Object.assign({}, extra.casillas, permisos || {}),
      casillas_texto: Object.assign({}, def.declara, permisos ? FIRMA.ci.permisos_texto : {}), casillas_modo: 'declaracion_firmada',
      permisos_aviso: FIRMA.avisado, firmante: { rol: FIRMA.ci.firmante, unico: extra.patria === 'solo' }, patria_texto: extra.patria ? document.querySelector('[name="ci-patria"]:checked').parentElement.textContent.trim() : null }, def.quiere ? { empezar: true } : {}, FIRMA.ci.para ? { para: FIRMA.ci.para } : {});
    const ci = def ? { version: FIRMA.ci.version, documento: FIRMA.ci.documento, clave: FIRMA.ci.clave, emitido: FIRMA.ci.emitido } : null;
    const tam = (o, n) => def ? conRelleno(o, n) : o;
    const cifrado = sellarHaciaElMac(tam(Object.assign({ v: def ? 3 : 1, tipo: 'firma', documento: FIRMA.id,
                                       titulo: FIRMA.titulo, origen: 'cuenta', cod_web: miCod }, firma,
                                     def ? { consentimiento: ci, verificacion: 'contraseña', servidor } : {}), 8192),
                                     macPublica);
    /* Y su copia: el texto, su firma y sus datos, sellados a SU clave.
       Se queda en «Documentos», legible y para imprimir. */
    const copia = sellarHaciaElMac(tam(Object.assign({ v: 1, tipo: 'copia_firmada', titulo: FIRMA.titulo, texto: FIRMA.texto, firma },
                                     def ? { consentimiento: FIRMA.ci } : {}), 32768), miPublica);
    const r = await api('firmar', { id: FIRMA.id, cifrado, copia, huella: h, version: def ? FIRMA_V : 1, permiso });
    if (!r.ok) { $('s-estado').textContent = r.j.error || 'No se ha podido firmar.'; return; }
    /* Quien firma solo puede adjuntar lo que lo acredita (Legal, 29-12). Va
       como un mensaje con archivo, sellado, que el Mac ya sabe guardar. Si
       falla, la firma ya está hecha: se le dice cómo mandarlo. */
    let nota = '';
    const doc = extra && extra.patria === 'solo' ? $('ci-acredita').files[0] : null;
    if (doc) nota = await mandaAcredita(doc) ? ' Y he recibido tu documento.' : ' El documento no se ha podido enviar: mándamelo en Mensajes, con «Adjuntar un archivo».';
    await panel();
    $('panel-estado').textContent = def ? 'Firmado. Te llega un correo de confirmación.' + nota : 'Firmado. Gracias.';
  } finally { $('s-firmar').disabled = false; }
});

/* --- Mis permisos (29-12) ----------------------------------------------
   Lo que autorizó en el último v3 que firmó, y un botón para retirar cada
   cosa (RGPD, art. 7.3). El estado de partida sale de su copia firmada; lo
   que cambió después, del sobre «permisos» (uno y el último, sellado a su
   clave; lo escribe esta página o el Mac si se lo dice a Adrián). */
let PERMS = [];                  // [{doc, clave, ci, sha, estado: {permiso: {valor, desde, retirado}}}]
const PERM_COPIAS = new Map();   // copia_id -> lo de dentro (no cambia)
const abreSobre = async (id) => {
  const r = await api('abrir&id=' + encodeURIComponent(id));
  if (!r.ok) throw new Error('no');
  return abrirDelMac(r.j.cifrado, miPublica, privada);
};
/* La misma persona puede tener más de uno en vigor (individual y pareja, o
   lo suyo y lo de su hija): el último de cada terapia. */
const terapiaDe = (clave) => String(clave).replace(/_(40|50)$/, '');
async function permisosDe(docs, meta) {
  const firmados = docs.filter(d => d.firmado && Number(d.firma_v) === FIRMA_V)
    .sort((a, b) => String(b.firmado).localeCompare(String(a.firmado)) || b.id - a.id);
  if (!firmados.length) return [];
  if (firmados.some(d => !d.copia_id || Number(d.copia_v) !== Number(miV)) || (meta && Number(meta.para_v) !== Number(miV))) throw new Error('espera');
  const cambios = (meta ? (await abreSobre(meta.id)).firmas : null) || {};
  const out = [], ya = new Set();
  for (const d of firmados) {
    if (!PERM_COPIAS.has(d.copia_id)) PERM_COPIAS.set(d.copia_id, await abreSobre(d.copia_id));
    const c = PERM_COPIAS.get(d.copia_id), f = c.firma || {}, t = terapiaDe(c.consentimiento.clave);
    if (typeof (f.casillas || {}).grabacion_audio !== 'boolean' || ya.has(t)) continue;   // el aviso a los padres no lleva permisos
    ya.add(t);
    const estado = {};
    PERMISOS.forEach(k => {
      const x = (cambios[d.id] || {})[k];
      estado[k] = x && x.valor === false ? { valor: false, desde: x.desde, retirado: true }
        : { valor: f.casillas[k] === true, desde: f.firmado_en, retirado: false };
    });
    out.push({ doc: Number(d.id), clave: c.consentimiento.clave, ci: c.consentimiento, sha: f.documento_sha256, quien: f.firmante, estado });
  }
  return out;
}
let PERM_VEZ = 0;
async function pintaPermisos(docs, meta) {
  let ps = null;
  const vez = ++PERM_VEZ;
  try { ps = await permisosDe(docs, meta); if (ps.length && !await traeCI()) ps = null; } catch (_) { ps = null; }
  if (vez !== PERM_VEZ) return;   // ya hay otra vuelta del panel
  PERMS = ps || [];
  $('mis-permisos').hidden = !!ps && !ps.length;
  const l = $('mis-permisos-l'); l.replaceChildren();
  if (!ps) { l.append(el('p', 'apunte', 'Actualizando. En unos minutos vuelve a estar aquí. Si quieres retirar un permiso ya, escríbeme en Mensajes.')); return; }
  ps.forEach(p => {
    const varios = !!(CIF.documentos[p.clave] || {}).varios;
    if (ps.length > 1) l.append(el('h4', 'permiso-de', CIF.nombres[p.clave] || ''));
    PERMISOS.forEach(k => {
      const x = p.estado[k];
      const pie = x.valor ? 'Autorizado el ' + fecha(x.desde) + (k === 'permitir_claude' && !p.estado.grabacion_audio.valor ? '. Sin grabación no se usa' : '')
        : (x.retirado ? 'Retirado el ' : 'No autorizado en tu firma del ') + fecha(x.desde);
      const f = fila(CIF.permisos[k], pie + '.');
      l.append(f);
      if (!x.valor) return;
      const b = el('button', 'boton suave', 'Retirar'); b.type = 'button'; b.dataset.permiso = k; b.dataset.clave = p.clave;
      b.setAttribute('aria-label', 'Retirar el permiso: ' + CIF.permisos[k] + (ps.length > 1 ? ' (' + CIF.nombres[p.clave] + ')' : ''));
      f.append(b);
      b.addEventListener('click', () => {
        if ($('rp-caja')) $('rp-caja').remove();
        const c = el('div', 'nota info'); c.id = 'rp-caja';
        c.append(el('p', null, CIF.retirar[k] + ' ' + CIF.retirar.igual));
        if (varios) c.append(el('p', null, CIF.retirar.varios));
        const si = el('button', 'boton', 'Sí, retirar'), no = el('button', 'enlace-boton', 'No'), q = el('p');
        si.type = no.type = 'button'; q.append(si, ' ', no); c.append(q);
        f.after(c); si.focus();
        no.addEventListener('click', () => { c.remove(); b.focus(); });
        si.addEventListener('click', () => retiraPermiso(p, k, si));
      });
    });
  });
  if (ps.some(p => PERMISOS.some(k => !p.estado[k].valor))) l.append(el('p', 'apunte', CIF.retirar.volver));
}
async function retiraPermiso(p, k, boton) {
  boton.disabled = true;
  const e = $('mis-permisos-e'); e.textContent = '';
  const en = ahoraLocal();
  /* Lo retirado de todos sus documentos: el sobre «permisos» es uno. */
  const firmas = {};
  PERMS.forEach(q => PERMISOS.forEach(z => { const x = q.estado[z]; if (x.retirado) (firmas[q.doc] = firmas[q.doc] || {})[z] = { valor: false, desde: x.desde }; }));
  (firmas[p.doc] = firmas[p.doc] || {})[k] = { valor: false, desde: en };
  const { version, documento, clave } = p.ci;
  try {
    const r = await api('retirar_permiso', { firma: p.doc,
      cifrado: sellarHaciaElMac(conRelleno({ v: 1, tipo: 'permiso', permiso: k, valor: false, cambiado_en: en, firma: p.doc, documento_sha256: p.sha,
                                  consentimiento: { version, documento, clave }, firmante: p.quien, ...(p.ci.para ? { para: p.ci.para } : {}), origen: 'cuenta', cod_web: miCod }, 2048), macPublica),
      copia: sellarHaciaElMac(conRelleno({ v: 1, tipo: 'permisos', firmas }, 2048), miPublica) });
    if (!r.ok) throw new Error('no');
    await panel();
    $('mis-permisos-e').textContent = 'Permiso retirado. Queda apuntado con la fecha y la hora.';
    $('t-permisos').focus();
  } catch (_) {
    boton.disabled = false;
    e.textContent = 'No se ha podido retirar. Inténtalo otra vez o escríbeme en Mensajes.';
  }
}

/* Hora local con el desfase escrito, no UTC: «las once de la noche» y
   «las nueve de la mañana» dicen cosas distintas de una persona, y
   convertir a UTC las confunde según el mes. */
function ahoraLocal() {
  const d = new Date(), dd = (n) => (n < 10 ? '0' : '') + n;
  let off = -d.getTimezoneOffset();
  const signo = off >= 0 ? '+' : '-';
  off = Math.abs(off);
  return d.getFullYear() + '-' + dd(d.getMonth() + 1) + '-' + dd(d.getDate()) +
    'T' + dd(d.getHours()) + ':' + dd(d.getMinutes()) + ':' + dd(d.getSeconds()) +
    signo + dd(Math.floor(off / 60)) + ':' + dd(off % 60);
}

/* --- «Tenla siempre a mano» (03-11) ------------------------------------
   Añadir la cuenta a la pantalla de inicio. Qué teléfono y qué navegador
   son se mira aquí, con el userAgent, y no se manda a ningún sitio: al
   servidor solo le llega lo que pulsa («ahora no», «no volver a
   mostrar», «instalada»), para no repetírselo.

   Los pasos de cada navegador, comprobados el 03-11:
     · Chrome: el botón de instalar (`beforeinstallprompt`) solo llega con
       un service worker con `fetch` (developer.chrome.com/blog/
       update-install-criteria). Por eso existe sw.js, que no guarda nada.
     · Safari en iOS 26: «···» → Compartir → Añadir a pantalla de inicio,
       con «Abrir como app web» (macrumors.com, how-to). Antes de iOS 26,
       el botón Compartir de la barra.
     · Chrome en iPhone (iOS 16.4 o posterior): Compartir, en la barra de
       direcciones → Añadir a pantalla de inicio. Otros navegadores de
       iPhone «probablemente» en Compartir: si no, que lo abra en Safari.
     · Firefox en Android: menú ⋮ → Añadir a pantalla de inicio
       (support.mozilla.org). Samsung Internet: menú ≡ → Añadir página a
       → Pantalla de inicio. */
let BIP = null;          /* el beforeinstallprompt guardado, si llega */
let INSTALAR = null;     /* lo que dijo el servidor en la última vuelta */
let CN_PENDIENTE = false; /* «¿Cómo me conociste?» a la vista, sin contestar */
let FR_PENDIENTE = false; /* «¿Qué casi te frenó…?» a la vista, sin contestar (09-11) */
let CN_VISTO = false;     /* ha salido alguna de las dos en esta visita: este aviso espera a la siguiente */
let IN_CERRADO = false;  /* lo ha cerrado en esta visita */

window.addEventListener('beforeinstallprompt', (e) => {
  /* Sin esto Chrome pone su propia barrita abajo, encima de las pestañas. */
  e.preventDefault();
  BIP = e;
  if (INSTALAR) pintaInstalar(INSTALAR);
});
window.addEventListener('appinstalled', () => { BIP = null; apuntaInstalada(); });
if ('serviceWorker' in navigator) {
  try { navigator.serviceWorker.register('sw.js').catch(() => {}); } catch (_) {}
}

function enLaApp() {
  try {
    return ['standalone', 'fullscreen', 'minimal-ui'].some(m => matchMedia('(display-mode: ' + m + ')').matches)
      || navigator.standalone === true;
  } catch (_) { return navigator.standalone === true; }
}
function dispositivo() {
  const ua = navigator.userAgent || '';
  /* El iPad con iPadOS se presenta como un Mac: se distingue por la pantalla táctil. */
  const ipad = /Macintosh/.test(ua) && (navigator.maxTouchPoints || 0) > 1;
  const ios = /iPhone|iPad|iPod/.test(ua) || ipad;
  const android = !ios && /Android/.test(ua);
  let nav = 'otro';
  if (/Instagram|FBAN|FBAV|FB_IAB|Line\/|GSA\//.test(ua)) nav = 'dentro';
  else if (ios) {
    if (/CriOS/.test(ua)) nav = 'chrome';
    else if (/FxiOS|EdgiOS|OPiOS|DuckDuckGo|YaBrowser/.test(ua)) nav = 'otro';
    else if (/Safari/.test(ua)) nav = 'safari';
  } else if (android) {
    if (/SamsungBrowser/.test(ua)) nav = 'samsung';
    else if (/Firefox/.test(ua)) nav = 'firefox';
    else if (/EdgA|OPR|Opera|YaBrowser/.test(ua)) nav = 'otro';
    else if (/Chrome/.test(ua)) nav = 'chrome';
  }
  const v = /OS (\d+)_(\d+)/.exec(ua);
  const sv = /Version\/(\d+)/.exec(ua);
  return { ios, android, nav, ios_v: v ? Number(v[1]) + Number(v[2]) / 100 : null,
           safari_v: sv ? Number(sv[1]) : null };
}
/* Los dibujos de los botones que hay que tocar. Propios, a trazo, del
   color del texto; con el nombre escrito al lado, que es lo que se lee. */
const IN_ICONO = {
  compartir: '<svg class="ico-in" viewBox="0 0 24 24" aria-hidden="true"><path d="M12 3.5v11M8 7.5l4-4 4 4M8.5 10.5H6v10h12v-10h-2.5" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/></svg>',
  puntos: '<svg class="ico-in" viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="5" r="1.9"/><circle cx="12" cy="12" r="1.9"/><circle cx="12" cy="19" r="1.9"/></svg>',
  mas: '<svg class="ico-in" viewBox="0 0 24 24" aria-hidden="true"><circle cx="5" cy="12" r="1.9"/><circle cx="12" cy="12" r="1.9"/><circle cx="19" cy="12" r="1.9"/></svg>',
  menu: '<svg class="ico-in" viewBox="0 0 24 24" aria-hidden="true"><path d="M4 7h16M4 12h16M4 17h16" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"/></svg>',
};
const IN_CLAVE = '<p class="apunte">Al abrirla desde ahí te pedirá tu contraseña, como siempre: tu llave no se guarda en el móvil.</p>';
const IN_OTROS = '<p class="apunte">Si otras personas usan tu móvil, quizá prefieras no añadirla: puedes entrar siempre desde el navegador.</p>';

/* El texto para este dispositivo. Devuelve HTML hecho aquí, con texto
   fijo: no lleva nada que venga de fuera. `boton`: el de un toque. */
function pasosInstalar(d) {
  const pasos = (lis) => '<ol class="in-pasos">' + lis.map(x => '<li>' + x + '</li>').join('') + '</ol>';
  const intro = '<p>Ponla en la pantalla de inicio de tu móvil y ábrela como una app, de un toque.</p>';
  if (enLaApp()) return { html: '<p>Ya la tienes en la pantalla de inicio: estás dentro de ella.</p>' };
  if (d.nav === 'dentro') return { html: intro + '<p>Ahora estás dentro de otra app. Abre esta página en '
    + (d.ios ? 'Safari' : 'Chrome') + ' (en el menú de esta app suele poner «Abrir en el navegador») y hazlo desde ahí.</p>' };
  if (d.android && BIP) return { html: intro, boton: true };
  if (d.android) {
    const p = d.nav === 'chrome' ? pasos(['Toca el menú ' + IN_ICONO.puntos + ' (arriba a la derecha).',
                                          'Elige <b>Añadir a pantalla de inicio</b> o <b>Instalar aplicación</b>.'])
      : d.nav === 'firefox' ? pasos(['Toca el menú ' + IN_ICONO.puntos + '.', 'Elige <b>Añadir a pantalla de inicio</b>.'])
      : d.nav === 'samsung' ? pasos(['Toca el menú ' + IN_ICONO.menu + ' (abajo a la derecha).',
                                     'Elige <b>Añadir página a</b> y luego <b>Pantalla de inicio</b>.'])
      : pasos(['Abre el menú del navegador.', 'Busca <b>Añadir a pantalla de inicio</b> o <b>Instalar</b>.'])
        + '<p class="apunte">Si no aparece, abre esta página en Chrome y hazlo desde ahí.</p>';
    return { html: intro + p };
  }
  if (d.ios) {
    const fin = '<b>Añadir a pantalla de inicio</b> y luego <b>Añadir</b>.';
    let p;
    if (d.nav === 'safari' && (d.safari_v || 0) >= 26) {
      p = pasos(['Toca ' + IN_ICONO.mas + ' (junto a la barra de direcciones) y luego <b>Compartir</b> ' + IN_ICONO.compartir + '.',
                 'Baja y elige ' + fin, 'Deja activada la opción <b>Abrir como app web</b>.']);
    } else if (d.nav === 'safari') {
      p = pasos(['Toca <b>Compartir</b> ' + IN_ICONO.compartir + ' (el cuadrado con la flecha).', 'Baja y elige ' + fin]);
    } else if (d.nav === 'chrome' && (d.ios_v || 0) >= 16.4) {
      p = pasos(['Toca <b>Compartir</b> ' + IN_ICONO.compartir + ', en la barra de direcciones.', 'Baja y elige ' + fin]);
    } else {
      p = pasos(['Busca <b>Compartir</b> ' + IN_ICONO.compartir + ' en tu navegador.', 'Elige ' + fin])
        + '<p class="apunte">Si no aparece, abre esta página en <b>Safari</b> y hazlo desde ahí.</p>';
    }
    return { html: intro + p };
  }
  /* Ordenador: el aviso no sale; en Ajustes, cómo hacerlo en el móvil. */
  return { html: '<p>Desde el ordenador no hace falta. En el móvil, entra en tu cuenta y:</p>'
    + '<ul class="in-pasos"><li><b>iPhone</b>, con Safari: <b>Compartir</b> ' + IN_ICONO.compartir
    + ' → <b>Añadir a pantalla de inicio</b> (en iOS 26, primero ' + IN_ICONO.mas + ').</li>'
    + '<li><b>Android</b>, con Chrome: menú ' + IN_ICONO.puntos + ' → <b>Añadir a pantalla de inicio</b>.</li></ul>' };
}

function pintaInstalar(s) {
  INSTALAR = s || null;
  const d = dispositivo();
  const sugerir = !!(s && s.sugerir);
  /* Dentro de la app instalada: que el servidor lo sepa una vez, para no
     volver a sugerírselo cuando entre desde el navegador. */
  if (s && enLaApp() && !s.instalada) { s.instalada = true; api('instalar', { accion: 'instalada' }); }
  /* Ajustes: siempre que no esté apagado para esta persona. */
  $('aj-instalar').hidden = !sugerir;
  if (sugerir) {
    const a = pasosInstalar(d);
    $('aj-instalar-cuerpo').innerHTML = a.html;
    if (a.boton) $('aj-instalar-cuerpo').appendChild(botonInstalar());
  }
  const caja = $('c-instalar');
  const toca = sugerir && s.mostrar && !s.instalada && (d.ios || d.android) && !enLaApp() && !IN_CERRADO
    && !CN_PENDIENTE && !FR_PENDIENTE && !CN_VISTO && !CIP.falta;
  if (!toca) { if (!IN_CERRADO) caja.hidden = true; return; }
  const a = pasosInstalar(d);
  $('in-cuerpo').innerHTML = a.html + (d.ios ? IN_CLAVE : '') + IN_OTROS;
  if (a.boton) $('in-cuerpo').insertBefore(botonInstalar(), $('in-cuerpo').children[1] || null);
  $('in-botones').hidden = false;
  $('in-hecho').hidden = true;
  caja.hidden = false;
}
function botonInstalar() {
  const p = document.createElement('p');
  p.className = 'in-boton';
  const b = document.createElement('button');
  b.type = 'button'; b.className = 'boton'; b.textContent = 'Añadir a mi pantalla de inicio';
  b.addEventListener('click', async () => {
    if (!BIP) return;
    const e = BIP; BIP = null;   /* prompt() solo vale una vez */
    try {
      await e.prompt();
      const r = await e.userChoice;
      if (r && r.outcome === 'accepted') { apuntaInstalada(); return; }
    } catch (_) {}
    /* Si dice que no, o falla: los pasos del menú, por si cambia de idea. */
    if (INSTALAR) pintaInstalar(INSTALAR);
  });
  p.appendChild(b);
  return p;
}
function inMensaje(t) {
  $('in-cuerpo').innerHTML = '';
  $('in-botones').hidden = true;
  $('in-hecho-t').textContent = t;
  $('in-hecho').hidden = false;
  $('in-hecho').focus();
}
async function apuntaInstalada() {
  if (INSTALAR) INSTALAR.instalada = true;
  try { await api('instalar', { accion: 'instalada' }); } catch (_) {}
  if (!$('c-instalar').hidden) { IN_CERRADO = true; inMensaje('Hecho. Ya la tienes en la pantalla de inicio.'); }
}
document.querySelectorAll('#c-instalar [data-in]').forEach(b => b.addEventListener('click', async () => {
  const est = $('in-estado');
  const botones = [...document.querySelectorAll('#c-instalar button')];
  botones.forEach(x => { x.disabled = true; });
  try {
    const r = await api('instalar', { accion: b.dataset.in });
    if (!r.ok) { est.textContent = 'No se ha podido guardar. Inténtalo otra vez.'; return; }
    est.textContent = '';
    IN_CERRADO = true;
    if (INSTALAR) INSTALAR.mostrar = false;
    inMensaje(r.j.otra_vez
      ? 'Vale. Te lo recuerdo una sola vez más, otro día. También está en «Ajustes y seguridad».'
      : 'Vale, no te lo vuelvo a mostrar. Si un día lo quieres, está en «Ajustes y seguridad».');
  } finally { botones.forEach(x => { x.disabled = false; }); }
}));

/* --- «¿Cómo me conociste?» (03-11) ------------------------------------
   Ver el comentario de `conocido` en api.php. Aquí: se pinta si el
   servidor dice que toca y hay clave del Mac a la que sellar (sin ella
   no hay a dónde mandarlo, y una pregunta que no se puede contestar no
   se hace). Si ya estaba a la vista, actualizar el panel no la cierra
   ni borra lo marcado. */
/* --- El consentimiento, lo primero (04-11) ----------------------------- */
function pintaCI() {
  const caja = $('c-ci');
  caja.hidden = !CIP.falta;
  if (!CIP.falta) return;
  $('ci-texto').textContent = CIP.id
    ? 'Antes de empezar, lee el consentimiento informado y fírmalo aquí mismo. Son unos minutos. Después podrás rellenar lo que te he dejado.'
    : 'Antes de empezar hace falta tu consentimiento informado. Te llega aquí en unos minutos para leerlo y firmarlo; lo demás espera hasta entonces.';
  $('ci-abrir').hidden = !CIP.id;
}
$('ci-abrir').addEventListener('click', () => { if (CIP.id) abrirFirma(CIP.id, CIP.titulo); });
/* En lugar del botón, lo que dice por qué no se abre todavía. Un botón
   apagado no explica nada y el lector de pantalla lo salta. */
function esperaCI() {
  const e = document.createElement('span');
  e.className = 'sello espera'; e.textContent = CIP.pausa ? 'Todavía no disponible' : 'Primero, el consentimiento';
  return e;
}

function pintaConocido(c) {
  const caja = $('c-conocido');
  CN_PENDIENTE = !!(c && c.mostrar && macPublica);
  /* Si ha salido en esta visita, «Tenla siempre a mano» espera a la
     siguiente aunque se conteste ya: una pregunta por visita. */
  if (CN_PENDIENTE) CN_VISTO = true;
  if (!CN_PENDIENTE) { if ($('cn-gracias').hidden) caja.hidden = true; return; }
  if (!caja.hidden) return;
  $('f-conocido').reset();
  cnOtroCaja(false);
  $('f-conocido').hidden = false;
  $('cn-para').hidden = false;
  $('cn-gracias').hidden = true;
  $('cn-estado').textContent = '';
  caja.hidden = false;
}
/* «¿Qué casi te frenó…?» (09-11): lo mismo, con su propia tarjeta. Sale
   aunque «¿Cómo me conociste?» ya esté contestada (quien la contestó antes
   del 09-11 solo ve esta). */
function pintaFreno(c) {
  const caja = $('c-freno');
  FR_PENDIENTE = !!(c && c.mostrar && macPublica);
  if (FR_PENDIENTE) CN_VISTO = true;
  if (!FR_PENDIENTE) { if ($('fr-gracias').hidden) caja.hidden = true; return; }
  if (!caja.hidden) return;
  $('f-freno').reset();
  $('f-freno').hidden = false;
  $('fr-para').hidden = false;
  $('fr-gracias').hidden = true;
  $('fr-estado').textContent = '';
  caja.hidden = false;
}
/* Las respuestas exclusivas: «Prefiero no decirlo» en las dos preguntas
   y, en la del freno, también «Nada, lo tenía claro». Marcar una quita
   las demás de su pregunta (y vacía el «Otro» de conocido); marcar otra
   la quita a ella. */
[['f-conocido', 'cn', ['no_dice'], 'cn-estado'], ['f-freno', 'fr', ['nada', 'no_dice'], 'fr-estado']].forEach(([form, nombre, excl, estado]) => {
  $(form).addEventListener('change', (ev) => {
    const t = ev.target;
    if (t && t.name === nombre && t.checked) {
      const del = document.querySelectorAll('#' + form + ' input[name=' + nombre + ']');
      if (excl.includes(t.value)) {
        del.forEach(x => { if (x !== t) x.checked = false; });
        if (nombre === 'cn') $('cn-otro-t').value = '';
      } else del.forEach(x => { if (excl.includes(x.value)) x.checked = false; });
    }
    if (nombre === 'cn') cnOtroCaja(t && t.id === 'cn-otro' && t.checked);
    $(estado).textContent = '';
  });
});
/* 11-11: el cuadro de «Otro» aparece debajo al marcarlo (y se le da el
   foco, para escribir sin buscarlo) y se esconde al desmarcarlo. */
function cnOtroCaja(enfoca) {
  const si = $('cn-otro').checked;
  $('cn-otro-caja').hidden = !si;
  if (si) $('cn-otro-t').setAttribute('aria-required', 'true'); else $('cn-otro-t').removeAttribute('aria-required');
  if (si && enfoca) $('cn-otro-t').focus();
}
$('f-conocido').addEventListener('submit', (ev) => { ev.preventDefault(); cnEnviar(); });
$('f-freno').addEventListener('submit', (ev) => { ev.preventDefault(); frEnviar(); });

async function cnEnviar() {
  const est = $('cn-estado');
  const marcadas = [...document.querySelectorAll('#f-conocido input[name=cn]:checked')];
  const otro = $('cn-otro-t').value.trim().slice(0, 120);
  /* «Enviar» se puede pulsar siempre (un botón apagado no se encuentra
     con el teclado ni explica nada): si no hay nada marcado, se dice
     (role=alert) y el foco va a la primera opción. */
  if (!marcadas.length) {
    est.textContent = 'Marca al menos una opción. Si prefieres no decirlo, marca «Prefiero no decirlo».';
    $('f-conocido').querySelector('input[name=cn]').focus();
    return;
  }
  if ($('cn-otro').checked && !otro) {
    est.textContent = 'Cuéntame en «Otro» dónde fue, en pocas palabras, o desmárcalo.';
    $('cn-otro-t').focus();
    return;
  }
  /* Las claves (`canales`) son fijas para que el Mac pueda contar; los
     rótulos van al lado para que se lea sin tabla de traducción.
     `pregunta`: conocido-v2 desde el 04-11 (rótulos cortos, «Prefiero no
     decirlo» como opción, canal `no_dice`, que cuenta como respuesta, y
     sin «Ahora no»): los recuentos de la v1 y de la v2 no se mezclan sin
     darse cuenta. Desde el 04-11 (tarde), con `identificada: true` y
     `cod_web`: el Mac la apunta en la ficha de esa persona (la tarjeta
     lo dice antes de contestar, y privacidad.html, apartado f). El
     código va DENTRO del sobre sellado: el servidor no lo lee. Sin hora.
     El freno NO va aquí (revisión legal del 09-11): ver frEnviar. */
  const cifrado = sellarHaciaElMac({
    v: 1, tipo: 'conocido', pregunta: 'conocido-v2', identificada: true, cod_web: miCod, origen: 'cuenta',
    canales: marcadas.map(x => x.value),
    rotulos: marcadas.map(x => x.value === 'otro' ? 'Otro' : x.parentNode.textContent.trim()),
    /* 11-11: el «otro» solo con su casilla marcada (si la desmarcó, lo
       escrito se queda en el cuadro escondido y no viaja). */
    otro: $('cn-otro').checked ? otro : null,
    dia: new Date().toLocaleDateString('sv', { timeZone: 'Europe/Madrid' }),
  }, macPublica);
  $('cn-enviar').disabled = true;
  est.textContent = '';
  try {
    const r = await api('conocido', { accion: 'enviar', cifrado });
    if (!r.ok) { est.textContent = 'No se ha podido guardar. Inténtalo otra vez.'; return; }
    $('f-conocido').hidden = true;
    $('cn-para').hidden = true;
    $('cn-gracias-t').textContent = marcadas.some(x => x.value === 'no_dice')
      ? 'Gracias. No te lo vuelvo a preguntar.'
      : 'Gracias. Me ha llegado cifrado, como todo lo de tu cuenta. No te lo vuelvo a preguntar.';
    $('cn-gracias').hidden = false;
    $('cn-gracias').focus();
    CN_PENDIENTE = false;
  } catch (e) {
    /* 09-11: sin red, fetch lanza y antes no se decía nada (y quedaba un
       error suelto en la consola). Lo mismo que un !r.ok. */
    est.textContent = 'No se ha podido guardar. Inténtalo otra vez.';
  } finally { $('cn-enviar').disabled = false; }
}

/* El freno (09-11, revisión legal). Lo que va en el sobre: las claves
   marcadas y el trimestre, que es lo único que el Mac necesita para el
   recuento (por trimestre). Nada más: ni cod_web, ni el día, ni rótulos,
   ni texto. «Prefiero no decirlo» no manda sobre: ha dicho que no, y un
   sobre «no quiso» sería mandar algo igual; solo cierra la pregunta. */
async function frEnviar() {
  const est = $('fr-estado');
  const marcadas = [...document.querySelectorAll('#f-freno input[name=fr]:checked')];
  if (!marcadas.length) {
    est.textContent = 'Marca al menos una opción. Si prefieres no decirlo, marca «Prefiero no decirlo».';
    $('f-freno').querySelector('input[name=fr]').focus();
    return;
  }
  const noDice = marcadas.some(x => x.value === 'no_dice');
  let cuerpo = { accion: 'no_decir' };
  if (!noDice) {
    const hoy = new Date().toLocaleDateString('sv', { timeZone: 'Europe/Madrid' });
    const trimestre = hoy.slice(0, 4) + '-T' + (Math.floor((+hoy.slice(5, 7) - 1) / 3) + 1);
    cuerpo = { accion: 'enviar', cifrado: sellarHaciaElMac({
      v: 1, tipo: 'freno', pregunta: 'freno-v1', trimestre,
      motivos: marcadas.map(x => x.value),
    }, macPublica) };
  }
  $('fr-enviar').disabled = true;
  est.textContent = '';
  try {
    const r = await api('freno', cuerpo);
    if (!r.ok) { est.textContent = 'No se ha podido guardar. Inténtalo otra vez.'; return; }
    $('f-freno').hidden = true;
    $('fr-para').hidden = true;
    $('fr-gracias-t').textContent = noDice
      ? 'Gracias. No te lo vuelvo a preguntar.'
      : 'Gracias. Me ha llegado sin tu nombre: solo cuenta en el recuento. No te lo vuelvo a preguntar.';
    $('fr-gracias').hidden = false;
    $('fr-gracias').focus();
    FR_PENDIENTE = false;
  } catch (e) {
    est.textContent = 'No se ha podido guardar. Inténtalo otra vez.';
  } finally { $('fr-enviar').disabled = false; }
}

/* Actualizar SIN recargar. Recargar tiraría la clave de memoria y
   obligaría a escribir la contraseña otra vez — que es correcto, pero
   no por querer ver si ha llegado algo. */
$('refrescar').addEventListener('click', async () => {
  $('panel-estado').textContent = 'Mirando…';
  try { await panel(); $('panel-estado').textContent = 'Al día.'; }
  catch (_) { $('panel-estado').textContent = 'No se ha podido actualizar.'; }
});

async function abrir(id, titulo, clase, doc) {
  $('doc-clase').textContent = (clase === 'sesion') ? 'Sesión' : 'Documento';
  $('doc-titulo').textContent = titulo || 'Documento';
  $('doc-cuerpo').textContent = 'Abriendo…';
  $('doc-firma').hidden = true;
  $('doc-imprimir').hidden = true;
  $('f-llevo').hidden = true;
  ver('v-doc');
  /* Un documento firmado se abre por su copia firmada, si la hay: el
     mismo texto, y debajo quién firmó, cuándo y la huella. */
  const usaCopia = doc && doc.copia_id && Number(doc.copia_v) === Number(miV);
  const [r, ci] = await Promise.all([
    api('abrir&id=' + encodeURIComponent(usaCopia ? doc.copia_id : id)),
    usaCopia && (esConsentimiento(titulo) || Number(doc.firma_v) === FIRMA_V) ? traeCI() : null]);
  if (!r.ok || !r.j.cifrado) { $('doc-cuerpo').textContent = 'No se ha podido traer.'; return; }
  try {
    const d = abrirDelMac(r.j.cifrado, miPublica, privada);
    if (d && typeof d.pdf === 'string') { pintaPdf(d); return; }
    /* Se pinta como TEXTO, nunca como HTML. Lo que hay dentro lo ha
       escrito el Mac, pero «viene de mi propio sistema» es exactamente
       la frase con la que entran los agujeros. */
    const texto = (typeof d === 'string') ? d : (d.texto || JSON.stringify(d, null, 1));
    /* El v3, con sus casillas como las dejó. */
    if (d && d.consentimiento && d.firma) pintaV3($('doc-cuerpo'), texto, d.consentimiento, { permisos: d.firma.casillas, quiere: d.firma.empezar });
    else { $('doc-cuerpo').classList.remove('texto-v3'); (clase === 'sesion' ? pintaSesion : pintaTexto)($('doc-cuerpo'), texto); }
    if (clase === 'sesion') abreLlevo(titulo || 'Sesión');
    if (doc && doc.firmado) {
      const f = (usaCopia && d.firma) || {};
      const cuando = f.firmado_en || doc.firmado;
      const x = f.datos;
      $('doc-firma-t').replaceChildren();
      /* Como en papel: los datos de quien firma en una tabla, lo que
         marcó, y la firma en su recuadro con la fecha y la hora. */
      const caja = $('doc-firma-d');
      caja.replaceChildren();
      caja.hidden = !x;
      const nuevo = (tag, txt, cls) => { const e = document.createElement(tag); if (txt != null) e.textContent = txt; if (cls) e.className = cls; return e; };
      if (x) {
        caja.appendChild(nuevo('h3', 'Datos de la persona firmante', 'firma-st'));
        const t = nuevo('table', null, 'firma-datos');
        filasDatos(x).forEach(([k, v]) => { const tr = nuevo('tr'); tr.append(nuevo('th', k), nuevo('td', v || '—')); t.appendChild(tr); });
        caja.appendChild(t);
        if (f.patria_texto) caja.appendChild(nuevo('p', f.patria_texto + '.', 'firma-et'));
        const ETQ = (ci && ci.etiquetas) || {};
        const sinEtq = 'No se ha podido mostrar esta línea. Tu firma sigue guardada. Vuelve a abrir el documento.';
        const decl = f.casillas_modo === 'declaracion_firmada';
        if (decl) caja.appendChild(nuevo('p', 'Al firmar declaró que:', 'firma-et'));
        const ul = nuevo('ul', null, 'firma-casillas');
        /* Los permisos del v3 ya salen en el texto, con su sí o su no. */
        Object.entries(f.casillas || {}).filter(([k]) => !PERMISOS.includes(k)).forEach(([k, v]) => ul.appendChild(nuevo('li', decl ? '• ' + ((f.casillas_texto || {})[k] || ETQ[k] || (ci ? k : sinEtq))
                                                                                             : (v ? '☑ ' : '☐ ') + (ETQ[k] || (ci ? k : sinEtq)))));
        Object.entries(f.opcionales || {}).forEach(([k, v]) => ul.appendChild(nuevo('li', (v ? '☑ ' : '☐ ') + (ETQ[k] || (ci ? k : sinEtq)) + (v ? ': sí' : ': no'))));
        caja.appendChild(ul);
      }
      const recuadro = nuevo('div', null, 'firma-recuadro');
      recuadro.appendChild(nuevo('p', 'Firmado electrónicamente por', 'firma-et'));
      recuadro.appendChild(nuevo('p', f.nombre || '—', 'firma-nombre'));
      recuadro.appendChild(nuevo('p', 'Firmado' + (f.nombre ? ' por ' + f.nombre : '') + ' el ' + fecha(cuando) + ' a las ' +
        String(cuando).slice(11, 16) + '.' + (x && x.documento_numero ? ' ' + x.documento_tipo + ': ' + x.documento_numero + '.' : '')));
      /* 29-12: si después retiró algo, se dice aquí también. */
      const pm = PERMS.find(q => q.doc === Number(doc.id)), quitados = pm ? PERMISOS.filter(k => pm.estado[k].retirado) : [];
      quitados.forEach(k => recuadro.appendChild(nuevo('p', 'Permiso retirado el ' + fecha(pm.estado[k].desde) + ': ' + CIF.permisos[k].toLowerCase() + '.')));
      $('doc-firma-t').appendChild(recuadro);
      $('doc-firma-h').textContent = 'Huella del texto firmado (SHA-256): ' +
        (f.documento_sha256 || await huellaDe(texto));
      $('doc-firma').hidden = false;
      $('doc-imprimir').hidden = false;
    }
  } catch (_) {
    $('doc-cuerpo').textContent =
      'Este documento está cerrado con una llave anterior a tu contraseña actual. ' +
      'Lo vuelvo a mandar y reaparece aquí; no se ha perdido.';
  }
}
async function huellaDe(texto) {
  const bytes = new TextEncoder().encode(texto);
  return Array.from(new Uint8Array(await crypto.subtle.digest('SHA-256', bytes)))
    .map(b => b.toString(16).padStart(2, '0')).join('');
}
/* La copia firmada, en papel o en PDF: lo que se imprime es la vista
   del documento y nada más (ni el panel, ni los botones). */
$('doc-imprimir').addEventListener('click', () => {
  document.body.classList.add('imprime-doc');
  window.print();
  setTimeout(() => document.body.classList.remove('imprime-doc'), 500);
});

/* --- Un texto largo, legible -----------------------------------------
   El consentimiento llega con su estructura en saltos de línea —título,
   secciones numeradas, apartados a), b)— y pintado tal cual en un
   bloque, HTML junta todos los saltos y sale un solo párrafo de dos
   pantallas. Esto lo parte en piezas SOLO para verlo: la cadena no se
   toca, y la huella de la firma se calcula sobre ella, no sobre lo
   pintado. Todo con textContent: nada de lo que llega se pega como HTML. */
/* 29-12: un resumen de sesión son apartados cortos («Lo que vimos», «Para
   esta semana»). Con pintaTexto solo el primero salía como título, su texto
   en gris, y el resto se pegaba al párrafo. Título es una línea corta, tras
   un hueco, sin punto final y con texto justo debajo. */
function pintaSesion(caja, texto) {
  const L = String(texto).replace(/\r\n?/g, '\n').split('\n').map(l => l.trim());
  const esT = (i) => L[i] && L[i].length <= 60 && (i === 0 || !L[i - 1]) && !!L[i + 1] && !/[.!?…:;,]$/.test(L[i]) && !/^([-•]|\d+\.|[a-z]\)|#)/.test(L[i]);
  if (!L.some((_, i) => esT(i))) { pintaTexto(caja, texto); return; }
  caja.replaceChildren(); caja.classList.add('texto-largo');
  let p = null, ul = null;
  L.forEach((t, i) => {
    if (!t) { p = ul = null; return; }
    if (esT(i) || /^#{1,3}\s/.test(t)) { caja.append(el('h2', 'doc-t', t.replace(/^#+\s*/, ''))); p = ul = null; return; }
    if (/^([-•]|\d+\.)\s/.test(t)) { if (!ul) { ul = el('ul', 'apartados'); caja.append(ul); } ul.append(el('li', null, t.replace(/^[-•]\s/, ''))); p = null; return; }
    if (p) p.textContent += '\n' + t; else { p = el('p', null, t); caja.append(p); ul = null; }
  });
}
function pintaTexto(caja, texto) {
  caja.replaceChildren();
  caja.classList.add('texto-largo');
  const lineas = String(texto).replace(/\r\n?/g, '\n').split('\n');
  let previaVacia = true, cabecera = 0, lista = null, parrafo = null;
  const cierra = () => { lista = null; parrafo = null; };
  const nuevo = (tag, txt, clase) => {
    const e = document.createElement(tag);
    e.textContent = txt;
    if (clase) e.className = clase;
    caja.append(e);
    return e;
  };
  lineas.forEach(l => {
    const t = l.trim();
    if (!t) { previaVacia = true; cierra(); return; }
    if (cabecera < 2 && !caja.querySelector('h3,p')) {
      /* Las dos primeras líneas: título y subtítulo. */
      nuevo(cabecera === 0 ? 'h2' : 'p', t, cabecera === 0 ? 'doc-t' : 'doc-sub');
      cabecera++; previaVacia = false; return;
    }
    if (/^#{1,3}\s/.test(t)) { nuevo('h3', t.replace(/^#+\s*/, '')); cierra(); previaVacia = false; return; }
    if ((previaVacia && /^\d+\.\s/.test(t)) || /^Cláusula de protección de datos/i.test(t)) {
      nuevo('h3', t); cierra(); previaVacia = false; return;
    }
    if (/^([a-z]\)|[-•]|\d+\.)\s/.test(t)) {
      if (!lista) lista = nuevo('ul', '', 'apartados');
      const li = document.createElement('li');
      li.textContent = t.replace(/^[-•]\s/, '');
      lista.append(li);
      parrafo = null; previaVacia = false; return;
    }
    if (parrafo && !previaVacia) { parrafo.textContent += '\n' + t; }
    else { lista = null; parrafo = nuevo('p', t); }
    previaVacia = false;
  });
  /* El último párrafo —en el consentimiento, «La persona firmante
     consiente…»— destacado: es lo que se firma. */
  const ps = caja.querySelectorAll(':scope > p:not(.doc-sub)');
  if (ps.length > 2) ps[ps.length - 1].classList.add('destacado');
}

/* Un PDF sellado (una herramienta, un resumen ya maquetado). Se abre
   aquí mismo, en el navegador: los bytes se descifran en memoria y se
   ofrecen como un enlace local (blob:), que no sale a ningún sitio.
   27-10: una paciente lo guardó y luego no pudo volver a abrirlo. Desde
   hoy el PDF se entrega como un fichero normal y completo: siempre con
   «.pdf» al final, sin contraseña (el Mac no publica PDFs con clave) y
   sin soltar el enlace al volver atrás, que era lo que dejaba muerta la
   pestaña o la copia guardada. Cada botón crea su propio enlace; solo se
   sueltan todos al cerrar la página o al salir de la cuenta. */
let PDF_ACTUAL = null;
const URLS_PDF = [];
function urlPdf() {
  const u = URL.createObjectURL(new Blob([PDF_ACTUAL.bytes], { type: 'application/pdf' }));
  URLS_PDF.push(u);
  return u;
}
function sueltaPdfs() {
  while (URLS_PDF.length) { try { URL.revokeObjectURL(URLS_PDF.pop()); } catch (e) {} }
  PDF_ACTUAL = null;
}
addEventListener('pagehide', ev => { if (!ev.persisted) sueltaPdfs(); });
function nombrePdf(n) {
  let s = String(n || '').replace(/[\\/:*?"<>|\u0000-\u001f]/g, '').replace(/\s+/g, ' ').trim();
  s = s.replace(/\.pdf$/i, '').slice(0, 90).trim() || 'documento';
  return s + '.pdf';
}
function pintaPdf(d) {
  const bin = atob(d.pdf), bytes = new Uint8Array(bin.length);
  for (let i = 0; i < bin.length; i++) bytes[i] = bin.charCodeAt(i);
  PDF_ACTUAL = { bytes, nombre: nombrePdf(d.nombre) };
  const caja = $('doc-cuerpo');
  caja.replaceChildren();
  const p = document.createElement('p');
  p.textContent = 'Es un PDF. Se abre en tu dispositivo, sin pasar por ningún otro sitio. '
    + 'Si lo guardas, es tuyo: se abre siempre, sin contraseña y sin conexión.';
  const abrirA = document.createElement('a');
  abrirA.className = 'boton'; abrirA.href = '#'; abrirA.rel = 'noopener';
  abrirA.textContent = 'Abrir el PDF';
  abrirA.addEventListener('click', ev => {
    ev.preventDefault();
    if (!PDF_ACTUAL) return;
    const u = urlPdf();
    const w = window.open(u, '_blank', 'noopener');
    if (!w) location.href = u;   // si el navegador bloquea la pestaña nueva
  });
  const bajar = document.createElement('a');
  bajar.className = 'enlace-boton'; bajar.href = '#';
  bajar.textContent = 'Guardarlo';
  bajar.addEventListener('click', async ev => {
    ev.preventDefault();
    if (!PDF_ACTUAL) return;
    /* En el móvil, el menú de compartir guarda el fichero de verdad
       («Guardar en Archivos», Drive, correo…). En el ordenador, una
       descarga normal. */
    const tactil = matchMedia('(pointer: coarse)').matches;
    try {
      const f = new File([PDF_ACTUAL.bytes], PDF_ACTUAL.nombre, { type: 'application/pdf' });
      if (tactil && navigator.canShare && navigator.canShare({ files: [f] })) {
        await navigator.share({ files: [f], title: PDF_ACTUAL.nombre });
        return;
      }
    } catch (e) {
      if (e && e.name === 'AbortError') return;   // cerró el menú: nada que hacer
    }
    const a = document.createElement('a');
    a.href = urlPdf(); a.download = PDF_ACTUAL.nombre; a.rel = 'noopener';
    document.body.append(a); a.click(); a.remove();
  });
  const fila = document.createElement('p');
  fila.append(abrirA, ' ', bajar);
  caja.append(p, fila);
  /* Si algún día llega un PDF con clave (no debería: el Mac los rechaza),
     que la paciente no se quede atascada sin saber por qué. */
  const cola = new TextDecoder('latin1').decode(bytes.subarray(Math.max(0, bytes.length - 4096)))
    + new TextDecoder('latin1').decode(bytes.subarray(0, Math.min(bytes.length, 4096)));
  if (/\/Encrypt\b/.test(cola)) {
    const ojo = document.createElement('p');
    ojo.className = 'apunte';
    ojo.textContent = 'Este PDF ha llegado protegido y puede pedirte una contraseña. No es culpa tuya: '
      + 'avísame por la cuenta y te lo vuelvo a mandar sin ella.';
    caja.append(ojo);
  }
}
/* El logo de arriba lleva a Inicio (17-10), desde cualquier pantalla y
   sin recargar: recargar obligaría a volver a poner la contraseña,
   porque la llave solo vive en la memoria de esta pestaña. */
document.querySelectorAll('.barra .marca').forEach(m => m.addEventListener('click', ev => {
  ev.preventDefault();
  if (!privada || $('v-entrar').hidden === false) return;
  /* Dentro de una pantalla, su paso del historial se suelta primero (ver
     `ver`): cambiar la dirección antes la dejaría en la de abajo. */
  if (DENTRO) A_INICIO = true;
  else if (location.hash !== '#inicio') history.replaceState(null, '', '#inicio');
  panel();
}));
$('doc-volver').addEventListener('click', () => {
  panel();
});

/* --- La gráfica -------------------------------------------------------
   La dibuja el navegador con lo que el Mac ha sellado. El servidor
   transporta un bloque que no puede leer: no sabe ni qué instrumento es
   ni qué puntuación tiene nadie.

   Decisiones, y cada una con su motivo:

   · UNA serie por gráfica, nunca dos instrumentos en los mismos ejes.
     Tienen escalas distintas y superponerlos es el error de gráfica más
     común que hay.
   · El eje empieza en el MÍNIMO DE LA ESCALA (0 casi siempre; 10 en
     el Rosenberg, 28 en el DERS-28), nunca en el mínimo de los datos.
     Recortarlo a los datos haría que dos puntos parecidos se vieran
     como un desplome o un milagro, y esto lo mira alguien que está mal.
   · Etiqueta en el primero y el último, y nada más. Un número encima de
     cada punto convierte la gráfica en una tabla fea.
   · Las cifras van también en texto debajo: para quien la lea con un
     lector de pantalla, para quien no distinga la línea, y porque los
     números exactos importan.
   · Y la frase de debajo NO RESTA: usa el cambio fiable del
     instrumento. Decir «has bajado dos» como si fuera un logro es
     prometer algo que el cuestionario no sostiene, y obliga a explicar
     un retroceso falso la semana que sube dos. */

const MESES = ['', 'ene', 'feb', 'mar', 'abr', 'may', 'jun',
               'jul', 'ago', 'sep', 'oct', 'nov', 'dic'];
/* Las cifras en castellano: 48 y no 48.0; 2,3 y no 2.3. El
   WHO-5 llega reescalado (48.0) y la media del DES-II con decimales. */
function cifra(v) {
  const n = Number(v);
  if (!Number.isFinite(n)) return String(v);
  return Number.isInteger(n) ? String(n)
    : n.toLocaleString('es-ES', { maximumFractionDigits: 1 });
}
function dia(iso) {
  const p = (iso || '').slice(0, 10).split('-');
  return p.length === 3 ? (Number(p[2]) + ' ' + MESES[Number(p[1])]) : iso;
}

function svgSerie(m, ancho) {
  const NS = 'http://www.w3.org/2000/svg';
  const pts = m.puntos || [];
  if (!pts.length) return null;
  /* El lienzo mide lo que mide la caja en pantalla, no 640 fijos: con
     640 encogidos a un móvil de 360, los rótulos salían a 5 px y no se
     leían. Así un 11 del SVG es un 11 de verdad. */
  const An = Math.max(280, Math.min(640, Math.round(ancho || 640))), Al = 170,
        izq = 30, der = 72, arr = 20, aba = 30;
  const w = An - izq - der, h = Al - arr - aba, maxv = m.maximo || 27;
  /* El DERS-28 va de 28 a 140 y el Rosenberg de 10 a 40. Dibujarlos
     desde 0 aplasta la línea arriba y deja media gráfica vacía. */
  const minv = m.minimo || 0, rango = (maxv - minv) || 1;
  /* Con una sola medida, el punto va en medio: pegado a la derecha
     parecía el final de una línea que no se ve. */
  const x = (i) => izq + (pts.length === 1 ? w / 2 : w * i / (pts.length - 1));
  const y = (v) => arr + h - ((v - minv) / rango) * h;

  const svg = document.createElementNS(NS, 'svg');
  svg.setAttribute('viewBox', '0 0 ' + An + ' ' + Al);
  svg.setAttribute('width', '100%');
  svg.setAttribute('role', 'img');
  svg.setAttribute('aria-label', m.instrumento + ': ' +
    pts.map(p => dia(p.fecha) + ' ' + cifra(p.valor)).join(', '));

  const linea = (x1, y1, x2, y2, color, ancho, guion) => {
    const l = document.createElementNS(NS, 'line');
    l.setAttribute('x1', x1); l.setAttribute('y1', y1);
    l.setAttribute('x2', x2); l.setAttribute('y2', y2);
    l.setAttribute('stroke', color); l.setAttribute('stroke-width', ancho);
    if (guion) l.setAttribute('stroke-dasharray', guion);
    return l;
  };
  const texto = (tx, ty, t, tam, color, anclaje, peso) => {
    const e = document.createElementNS(NS, 'text');
    e.setAttribute('x', tx); e.setAttribute('y', ty);
    e.setAttribute('font-size', tam); e.setAttribute('fill', color);
    if (anclaje) e.setAttribute('text-anchor', anclaje);
    if (peso) e.setAttribute('font-weight', peso);
    e.textContent = t;
    return e;
  };

  /* La zona amarilla: la primera medida, más y menos lo que el propio
     cuestionario puede variar por ruido (su cambio fiable). Si el último
     punto cae dentro, todavía no se puede decir que haya cambiado; si
     sale, sí. Se ve sin leer el párrafo. */
  if (pts.length > 1 && m.cambio_fiable != null && Number(m.cambio_fiable) > 0) {
    const a0 = Number(m._a0 != null ? m._a0 : pts[0].valor), cf = Number(m.cambio_fiable);
    const arriba = y(Math.min(maxv, a0 + cf)), abajo = y(Math.max(minv, a0 - cf));
    const z = document.createElementNS(NS, 'rect');
    z.setAttribute('x', izq); z.setAttribute('y', arriba.toFixed(1));
    z.setAttribute('width', w); z.setAttribute('height', Math.max(0, abajo - arriba).toFixed(1));
    z.setAttribute('fill', 'rgba(247,223,114,.5)'); z.setAttribute('class', 'zona-ruido');
    svg.appendChild(z);
  }
  svg.appendChild(linea(izq, arr + h, izq + w, arr + h, '#CECCC6', 1));
  svg.appendChild(texto(izq - 8, y(minv) + 4, cifra(minv), 12, '#6C6963', 'end'));
  svg.appendChild(texto(izq - 8, y(maxv) + 4, cifra(maxv), 12, '#6C6963', 'end'));

  /* 28-12: el corte no se dibuja ni se nombra (clínico-legal, 18-11): una
     raya que separa «por encima» y «por debajo» se lee como un diagnóstico.
     El Mac puede seguir mandando `corte`: aquí no se usa. */

  const d = pts.map((p, i) => (i ? 'L' : 'M') + x(i).toFixed(1) + ' ' + y(p.valor).toFixed(1)).join(' ');
  const path = document.createElementNS(NS, 'path');
  path.setAttribute('d', d); path.setAttribute('fill', 'none');
  path.setAttribute('stroke', '#1F5474'); path.setAttribute('stroke-width', '2');
  path.setAttribute('stroke-linecap', 'round');
  path.setAttribute('stroke-linejoin', 'round');
  svg.appendChild(path);

  pts.forEach((p, i) => {
    const c = document.createElementNS(NS, 'circle');
    c.setAttribute('cx', x(i).toFixed(1)); c.setAttribute('cy', y(p.valor).toFixed(1));
    c.setAttribute('r', '4.5'); c.setAttribute('fill', '#1F5474');
    /* Anillo blanco para que el punto no se pegue a la línea. */
    c.setAttribute('stroke', '#FFFFFF'); c.setAttribute('stroke-width', '2');
    svg.appendChild(c);
    /* Con muchas medidas, la fecha solo en la primera y la última: en
       un móvil no caben doce fechas sin pisarse. */
    if (pts.length <= 5 || i === 0 || i === pts.length - 1) {
      svg.appendChild(texto(x(i).toFixed(1), Al - 10, dia(p.fecha), 12, '#6C6963',
                            pts.length === 1 ? 'middle' : (i === 0 ? 'start' : (i === pts.length - 1 ? 'end' : 'middle'))));
    }
  });
  [...new Set([0, pts.length - 1])].forEach(i => {
    const p = pts[i], cy = y(p.valor);
    svg.appendChild(texto(x(i).toFixed(1), (cy > arr + 22 ? cy - 12 : cy + 19).toFixed(1),
                          cifra(p.valor), 14, '#25231F', 'middle', '700'));
  });
  return svg;
}

function lectura(m) {
  const pts = m.puntos || [];
  if (pts.length < 2) {
    return 'Aún no hay suficientes medidas para ver una tendencia. Esta primera ' +
           'sirve como punto de partida.';
  }
  const a = cifra(pts[0].valor), z = cifra(pts[pts.length - 1].valor);
  const A = Number(pts[0].valor), Z = Number(pts[pts.length - 1].valor);
  /* En casi todos, bajar es mejorar. En el Rosenberg o el WHO-5 es al
     revés, y leerlos con la misma frase le diría a alguien que ha
     empeorado justo la semana que mejora. */
  const alReves = m.direccion === 'mas_es_mejor';
  const dif = alReves ? Z - A : A - Z;
  const cf = m.cambio_fiable;
  if (cf == null) {
    return 'De ' + a + ' a ' + z + '. Lo que dice una sola medida es poco; ' +
           'lo que importa es hacia dónde va la línea.';
  }
  if (Math.abs(dif) < cf) {
    return 'De ' + a + ' a ' + z + '. Es un cambio más pequeño que lo que este ' +
           'cuestionario puede medir con seguridad (hacen falta ' + cf + ' puntos), ' +
           'así que de momento se lee como «parecido», ni mejor ni peor.';
  }
  const cuanto = cifra(Math.abs(dif)) + ' puntos ' + (Z < A ? 'menos' : 'más');
  if (dif > 0) {
    return 'De ' + a + ' a ' + z + ': ' + cuanto + ', y eso ya pasa de lo ' +
           'que el cuestionario puede confundir con ruido (' + cf + ' puntos). ' +
           /* Con pregunta de riesgo, solo el hecho (ver lecturaCorta). */
           (CON_PREGUNTA_RIESGO.test(m.instrumento || '') ? 'Es un cambio real. Lo vemos en sesión.' : 'Es un cambio real, y en la buena dirección.');
  }
  return 'De ' + a + ' a ' + z + ': ' + cuanto + ', y es más de lo ' +
         'que se explica por el propio cuestionario (' + cf + ' puntos). Lo hablamos.';
}

/* El cambio desde la primera medida, en palabras y sin juzgar: «5 puntos
   menos que en junio». Si es mejor o peor lo dice `lectura`, con el
   cambio fiable delante; aquí solo el hecho. */
function desdeElPrincipio(m) {
  const pts = m.puntos || [];
  if (pts.length < 2) return 'Primera medida: ' + dia(pts[0] && pts[0].fecha) + '.';
  const a = Number(pts[0].valor), z = Number(pts[pts.length - 1].valor);
  const mes = MESES_L[Number((pts[0].fecha || '').slice(5, 7)) - 1] || 'la primera';
  if (a === z) return 'Igual que en ' + mes + '.';
  return cifra(Math.abs(z - a)) + ' puntos ' + (z < a ? 'menos' : 'más') + ' que en ' + mes + '.';
}

/* 29-12 (auditoría): lo mismo que la lectura de abajo, en una línea, para la
   tarjeta: arriba solo había «14 sobre 40», sin decir si eso es mejor. Las
   mismas reglas: sin cambio fiable, o con menos de dos medidas, no se dice nada. */
const CON_PREGUNTA_RIESGO = /^(PHQ-9|CORE-10|CORE-OM|MADRS|CAPE-42|FSCRS|MSI-BPD|Plutchik|C-SSRS)/i;
function lecturaCorta(m) {
  const pts = m.puntos || [], cf = Number(m.cambio_fiable);
  if (pts.length < 2 || m.cambio_fiable == null || !(cf > 0)) return null;
  const A = Number(pts[0].valor), Z = Number(pts[pts.length - 1].valor);
  const dif = m.direccion === 'mas_es_mejor' ? Z - A : A - Z;
  if (Math.abs(dif) < cf) return 'Parecido a cuando empezamos';
  if (dif < 0) return (Z > A ? 'Más alto' : 'Más bajo') + ' que cuando empezamos: lo vemos en sesión';
  /* Con pregunta de riesgo, «mejor» podría salir la semana en que la ha
     marcado, y aquí eso no se sabe (la serie no lo trae): solo el hecho.
     clínico-legal, 29-12. */
  return CON_PREGUNTA_RIESGO.test(m.instrumento || '') ? desdeElPrincipio(m) : 'Mejor que cuando empezamos';
}
/* Qué mide cada uno, en dos palabras, para la cabecera de su tarjeta.
   Los que no estén aquí salen solo con su nombre. */
const QUE_MIDE = {
  'PHQ-9': 'Estado de ánimo', 'GAD-7': 'Ansiedad', 'CORE-10': 'Malestar general',
  'CORE-10 (F)': 'Malestar general', 'WHO-5': 'Bienestar', 'Rosenberg': 'Autoestima',
  'WSAS': 'Cómo afecta a tu día a día', 'AUDIT': 'Consumo de alcohol', 'PSS': 'Estrés',
  'ISI': 'Sueño', 'DERS-28': 'Regulación emocional', 'PCL-5': 'Estrés postraumático',
};
/* La línea pequeña de cada cuestionario en el inicio: solo la forma,
   sin ejes; los números están al lado y en su hoja. */
function chispa(m) {
  const NS = 'http://www.w3.org/2000/svg';
  const pts = (m.puntos || []).filter(p => p && p.valor != null && p.valor !== '');
  const svg = document.createElementNS(NS, 'svg');
  svg.setAttribute('viewBox', '0 0 100 26'); svg.setAttribute('preserveAspectRatio', 'none');
  svg.setAttribute('aria-hidden', 'true'); svg.setAttribute('class', 'chispa');
  if (!pts.length) return svg;
  const minv = m.minimo || 0, maxv = m.maximo || 27, r = (maxv - minv) || 1;
  const xy = pts.map((p, i) => [pts.length === 1 ? 50 : 4 + 92 * i / (pts.length - 1),
                                23 - (Number(p.valor) - minv) / r * 20]);
  const l = document.createElementNS(NS, 'polyline');
  l.setAttribute('points', xy.map(q => q[0].toFixed(1) + ',' + q[1].toFixed(1)).join(' '));
  l.setAttribute('fill', 'none'); l.setAttribute('stroke', '#1F5474'); l.setAttribute('stroke-width', '2');
  l.setAttribute('vector-effect', 'non-scaling-stroke');
  svg.appendChild(l);
  const u = xy[xy.length - 1], c = document.createElementNS(NS, 'circle');
  c.setAttribute('cx', u[0]); c.setAttribute('cy', u[1]); c.setAttribute('r', '2.6'); c.setAttribute('fill', '#1F5474');
  svg.appendChild(c);
  return svg;
}
function ultimaDe(m) {
  const pts = (m.puntos || []).filter(p => p && p.valor != null && p.valor !== '');
  return pts.length ? pts[pts.length - 1] : null;
}

async function pintaProgreso(meta, v) {
  SERIES = null;
  const dentro = $('progreso');
  const resumenEv = $('resumen-evolucion');
  resumenEv.textContent = 'Aquí verás cómo vas cuando hayas rellenado tus cuestionarios.';
  /* Nunca en blanco: sin gráfica todavía, se dice qué va a haber. */
  if (!meta) {
    dentro.replaceChildren(vacio('Aquí verás tu evolución cuando hayas rellenado tus cuestionarios.'));
    return;
  }
  dentro.textContent = 'Abriendo…';

  if (Number(meta.para_v) !== Number(v)) {
    dentro.textContent = 'Tu gráfica está cerrada con una llave anterior a tu ' +
      'contraseña actual. La vuelvo a mandar y reaparece aquí.';
    return;
  }
  const r = await api('abrir&id=' + encodeURIComponent(meta.id));
  if (!r.ok || !r.j.cifrado) {
    dentro.textContent = 'No se ha podido traer tu gráfica. Prueba con «Actualizar» y, si sigue, avísame.';
    return;
  }
  let d;
  try { d = abrirDelMac(r.j.cifrado, miPublica, privada); }
  catch (_) { dentro.textContent = 'No se ha podido abrir tu gráfica. Avísame y lo miro.'; return; }

  /* Lo que llega es {series: [...]}; si alguna vez llega la lista sola,
     se acepta igual en vez de quedarse en blanco. */
  const series = Array.isArray(d) ? d : ((d && d.series) || []);
  SERIES = series;
  dibujaSeries();
}

/* Se dibujan aparte para poder redibujarlas al girar el móvil o cambiar
   el ancho de la ventana: el lienzo se ajusta al ancho real. */
let SERIES = null, RESIZE = null;
/* 04-11: cada gráfica con el nombre que ve el paciente («Tu estado de
   ánimo»), si el catálogo lo trae; el técnico, debajo. */
let TITULOS = {};
const nombrePrueba = (m) => TITULOS[m.instrumento] || m.instrumento || 'Cuestionario';
window.addEventListener('resize', () => {
  clearTimeout(RESIZE);
  RESIZE = setTimeout(() => { if (SERIES && !$('v-panel').hidden) dibujaSeries(); }, 250);
});
/* 11-11, noche: «Tu evolución», ordenada para quien lleva dos años y tiene
   decenas de medidas. Se le enseña lo mismo que antes —nombre, qué mide,
   hacia dónde es mejor, la última cifra con su escala y su fecha, la línea,
   la zona de ruido, todas sus medidas y la lectura—,
   solo que en otro orden:
     arriba, una tarjeta por cuestionario: la última cifra, su fecha, cuánto
       ha cambiado respecto a la anterior (dicho como hecho, sin juzgar: si
       es mejor o peor lo dice la lectura, con el cambio fiable delante) y
       la línea pequeña;
     el periodo de las gráficas (3 meses, 6 meses, 1 año, todo; «todo» de
       entrada, como antes, y sin guardarlo en ningún sitio);
     debajo, el detalle de cada uno, plegado, con su gráfica y sus medidas
       en una tabla con scroll propio.
   La lectura y «desde el principio» se calculan siempre con la serie
   entera: el periodo cambia lo que se dibuja, no lo que se dice. */
let PERIODO = 'todo';
const PERIODOS = [['3m', '3 meses', 91], ['6m', '6 meses', 183], ['1a', '1 año', 365], ['todo', 'Todo', null]];
let DETALLES = [];
const validos = (m) => (m.puntos || []).filter(p => p && p.valor != null && p.valor !== '');
function enPeriodo(pts) {
  const d = (PERIODOS.find(x => x[0] === PERIODO) || [])[2];
  if (!d) return pts;
  const desde = sumaDias(hoyISO(), -d);
  return pts.filter(p => String(p.fecha || '').slice(0, 10) >= desde);
}
function frenteAnterior(pts) {
  if (pts.length < 2) return 'Tu primera medida';
  const a = pts[pts.length - 2], A = Number(a.valor), Z = Number(pts[pts.length - 1].valor);
  if (A === Z) return 'Igual que la anterior (' + dia(a.fecha) + ')';
  const d = Math.abs(Z - A);
  return cifra(d) + (d === 1 ? ' punto ' : ' puntos ') + (Z < A ? 'menos' : 'más') + ' que la anterior (' + dia(a.fecha) + ')';
}
const slugPrueba = (m) => sinTildes(m.instrumento || 'x').replace(/[^a-z0-9]+/g, '-');
function dibujaSeries() {
  const dentro = $('progreso');
  const resumenEv = $('resumen-evolucion');
  const series = SERIES || [];
  dentro.innerHTML = '';
  DETALLES = [];
  /* En el inicio, una línea: la última medida de cada uno, dicha de
     forma que no se pueda leer «GAD-72»: «GAD-7: 2 sobre 21». */
  const lineas = series.map(m => { const u = ultimaDe(m);
    return u ? nombrePrueba(m) + ': ' + cifra(u.valor) + ' sobre ' + cifra(m.maximo || 27) : null; })
    .filter(Boolean);
  if (lineas.length) {
    const minis = document.createElement('span');
    minis.className = 'minis';
    series.forEach(m => { const u = ultimaDe(m); if (!u) return;
      const e = document.createElement('span'); e.className = 'mini';
      const n = document.createElement('span'); n.className = 'n'; n.textContent = nombrePrueba(m);
      const v = document.createElement('span'); v.className = 'v'; v.textContent = cifra(u.valor);
      const de = document.createElement('small'); de.textContent = 'de ' + cifra(m.maximo || 27);
      v.appendChild(de); e.append(n, v, chispa(m)); minis.appendChild(e); });
    resumenEv.replaceChildren(minis);
    resumenEv.setAttribute('aria-label', 'Última medida: ' + lineas.join('; '));
  }
  if (!series.length) {
    dentro.appendChild(vacio('Todavía no hay medidas que dibujar. Aparecerán cuando rellenes tus cuestionarios.'));
    return;
  }
  dentro.appendChild(el('h2', 'ev-h', 'Tus cuestionarios'));
  /* Las tarjetas: pulsar una abre su detalle y baja hasta él. */
  const tarjetas = el('div', 'ev-tarjetas');
  dentro.appendChild(tarjetas);
  /* El periodo, solo si hay algo más viejo que tres meses. */
  const viejo = series.some(m => { const p = validos(m)[0]; return p && String(p.fecha).slice(0, 10) < sumaDias(hoyISO(), -91); });
  if (viejo) {
    const g = el('div', 'filtros periodo'); g.setAttribute('role', 'group'); g.setAttribute('aria-label', 'Periodo de las gráficas');
    g.appendChild(el('span', 'periodo-t', 'Gráficas de:'));
    PERIODOS.forEach(([k, t]) => {
      const b = el('button', 'filtro', t); b.type = 'button'; b.dataset.v = k; b.setAttribute('aria-pressed', String(k === PERIODO));
      b.addEventListener('click', () => {
        PERIODO = k;
        g.querySelectorAll('.filtro').forEach(o => o.setAttribute('aria-pressed', String(o.dataset.v === k)));
        DETALLES.forEach(x => pintaGrafica(x.caja, x.m));
      });
      g.appendChild(b);
    });
    dentro.appendChild(g);
  }
  series.forEach(m => {
    const pts = validos(m), u = pts[pts.length - 1];
    const det = el('details', 'plegable ev-detalle'); det.dataset.plegable = 'ev-' + slugPrueba(m); det.id = 'ev-' + slugPrueba(m);
    /* La tarjeta. */
    const t = el('button', 'ev-tarjeta'); t.type = 'button';
    t.appendChild(el('span', 'ev-n', nombrePrueba(m)));
    t.appendChild(el('span', 'ev-f', [nombrePrueba(m) === m.instrumento ? QUE_MIDE[m.instrumento] : null,
      m.direccion === 'mas_es_mejor' ? 'más alto es mejor' : m.direccion === 'menos_es_mejor' ? 'más bajo es mejor' : null].filter(Boolean).join(' · ')));
    if (u) {
      const v = el('span', 'ev-v', cifra(u.valor)); v.appendChild(el('small', null, ' sobre ' + cifra(m.maximo || 27)));
      t.append(v, el('span', 'ev-f', 'Última, ' + dia(u.fecha)), el('span', 'ev-c', frenteAnterior(pts)));
      const lc = lecturaCorta(Object.assign({}, m, { puntos: pts })); if (lc) t.appendChild(el('span', 'ev-l', lc));
      t.appendChild(chispa(m));
    } else t.appendChild(el('span', 'ev-f', 'Sin medidas todavía'));
    /* Sin aria-label: el nombre del botón es lo que pone (la línea va
       aria-hidden), y así dice lo mismo para quien lo ve y quien lo oye. */
    t.addEventListener('click', () => { det.open = true; det.scrollIntoView({ block: 'start' }); det.querySelector('summary').focus({ preventScroll: true }); });
    tarjetas.appendChild(t);
    /* El detalle, plegado. */
    const sm = el('summary');
    sm.append(el('h3', 'g-nombre', nombrePrueba(m)), el('span', 'gs-n', '· ' + pts.length + (pts.length === 1 ? ' medida' : ' medidas')));
    det.appendChild(sm);
    const fig = document.createElement('figure');
    fig.className = 'grafica';
    try {
      const mm = Object.assign({}, m, { puntos: pts });
      const cab = document.createElement('figcaption');
      const sub = document.createElement('p');
      sub.className = 'g-sub';
      sub.textContent = [nombrePrueba(m) !== m.instrumento ? m.instrumento : null, QUE_MIDE[m.instrumento],
        m.direccion === 'mas_es_mejor' ? 'aquí, más alto es mejor' : 'aquí, más bajo es mejor']
        .filter(Boolean).join(' · ');
      cab.appendChild(sub);
      if (u) {
        const ultimo = document.createElement('p');
        ultimo.className = 'g-ultimo';
        const n = document.createElement('strong'); n.textContent = cifra(u.valor);
        const de = document.createElement('span');
        de.textContent = ' sobre ' + cifra(m.maximo || 27) + ' · última medida, ' + dia(u.fecha);
        ultimo.append(n, de);
        cab.appendChild(ultimo);
      }
      fig.appendChild(cab);
      if (!pts.length) {
        fig.appendChild(vacio('Sin medidas todavía.'));
      } else {
        /* Con una sola medida no hay «cambio» que contar: lo dice la
           lectura de abajo. */
        if (pts.length > 1) fig.appendChild(el('p', 'g-cambio', desdeElPrincipio(mm)));
        const caja = el('div', 'ev-graf');
        fig.appendChild(caja);
        DETALLES.push({ caja, m: mm });
        pintaGrafica(caja, mm);
        const l = document.createElement('p');
        l.className = 'apunte';
        l.textContent = lectura(mm);
        fig.appendChild(l);
      }
    } catch (e) {
      /* Una serie que no se puede dibujar no se lleva por delante a las
         demás, y no se queda en blanco: lo dice. */
      fig.replaceChildren(vacio('No se ha podido dibujar esta gráfica. Avísame y lo miro.'));
      console.error('progreso', e);
    }
    det.appendChild(fig);
    dentro.appendChild(det);
  });

  const nota = document.createElement('p');
  nota.className = 'apunte';
  nota.textContent = 'Un cuestionario mide una parte de lo que te pasa, no todo, ' +
    'y no es una nota ni un diagnóstico. Está aquí porque ver la línea entre los ' +
    'dos ayuda a decidir qué hacemos a continuación.';
  dentro.appendChild(nota);
  aplicaPlegables();
}
/* La gráfica del periodo elegido, su leyenda y la tabla de sus medidas. La
   zona de ruido se mide siempre desde la primera medida de todas (`_a0`),
   como la lectura: si no, cambiaría de sitio al cambiar de periodo. */
function pintaGrafica(caja, m) {
  caja.innerHTML = '';
  const pts = enPeriodo(m.puntos);
  if (!pts.length) {
    const u = m.puntos[m.puntos.length - 1];
    caja.appendChild(el('p', 'apunte', 'Ninguna medida en este periodo. La última es del ' + dia(u.fecha) + '.'));
    return;
  }
  const g = svgSerie(Object.assign({}, m, { puntos: pts, _a0: m.puntos[0].valor }), $('v-panel').clientWidth - 82);
  if (g) caja.appendChild(g);
  /* La leyenda, solo de lo que está dibujado. */
  const ley = [];
  if (pts.length > 1 && m.cambio_fiable != null && Number(m.cambio_fiable) > 0)
    ley.push(['ruido', 'Zona en la que un cambio aún puede ser ruido del cuestionario']);
  if (g && ley.length) {
    const le = document.createElement('p'); le.className = 'g-leyenda';
    ley.forEach(([c, t]) => { const sp = document.createElement('span'); const i = document.createElement('i');
      i.className = c; sp.append(i, t); le.appendChild(sp); });
    caja.appendChild(le);
  }
  /* Todas sus medidas del periodo, de la más nueva a la más vieja, en una
     ventana con scroll propio. La escala, siempre: un 12 no dice nada sin
     saber si es de 27 o de 140. */
  const v = el('div', 'tabla-ventana'); v.tabIndex = 0; v.setAttribute('role', 'region');
  v.setAttribute('aria-label', 'Medidas de ' + nombrePrueba(m));
  const tb = el('table', 'tabla-medidas');
  const th = el('thead'); const tr0 = el('tr'); tr0.append(el('th', null, 'Fecha'), el('th', null, 'Cifra')); th.appendChild(tr0);
  const bo = el('tbody');
  pts.slice().reverse().forEach(p => { const tr = el('tr'); tr.append(el('td', null, dia(p.fecha) + ' ' + String(p.fecha).slice(0, 4)), el('td', null, cifra(p.valor))); bo.appendChild(tr); });
  tb.append(th, bo); v.appendChild(tb); caja.appendChild(v);
  caja.appendChild(el('p', 'apunte g-cifras', 'Escala de ' + cifra(m.minimo || 0) + ' a ' + cifra(m.maximo || 27)
    + ' · ' + pts.length + (pts.length === 1 ? ' medida' : ' medidas')
    + (pts.length < m.puntos.length ? ' en este periodo, de ' + m.puntos.length : '') + '.'));
}

/* --- Rellenar un cuestionario ----------------------------------------
   Esta vista no sabe nada de ningún instrumento. Los ítems, las
   opciones y el bloque `riesgo {item, umbral, bandera}` vienen de la
   plantilla que sirve el servidor. Por eso el CORE-10 o cualquier
   instrumento nuevo entran añadiendo una plantilla, sin tocar esto. */
let TAREA = null;

async function abrirTarea(id) {
  const r = await api('tarea&id=' + encodeURIComponent(id));
  if (!r.ok) { await panel(); return; }
  TAREA = r.j;
  const P = TAREA.plantilla;
  /* 04-11: el nombre que ve el paciente y para qué es. El técnico, al
     final y pequeño, por transparencia; nunca como título. */
  const tp = (typeof P.titulo_paciente === 'string' && P.titulo_paciente.trim()) ? P.titulo_paciente.trim() : '';
  $('t-titulo').textContent = tp || TAREA.titulo;
  $('t-para').textContent = typeof P.para_que === 'string' ? P.para_que : '';
  $('t-para').hidden = !$('t-para').textContent.trim();
  const tec = P.instrumento || TAREA.titulo;
  $('t-tecnico').textContent = tp && tec ? 'Nombre técnico de este cuestionario: ' + tec + '.' : '';
  $('t-tecnico').hidden = !(tp && tec);
  /* Las instrucciones del instrumento (cuando las trae) y la frase que
     encabeza los ítems. Una cabecera de una o dos palabras («Ítem») es
     el rótulo de una columna del papel, no una frase: no se enseña. Y
     si el primer bloque la repite, tampoco. */
  $('t-instrucciones').hidden = !P.instrucciones;
  $('t-instrucciones').textContent = P.instrucciones || '';
  /* El aviso de copyright, con su enlace pulsable. Se monta con nodos y
     no con innerHTML: viene del catálogo, y lo que viene de fuera no se
     pega como HTML. */
  const cp = $('t-copyright');
  cp.replaceChildren();
  cp.hidden = !P.aviso_copyright;
  String(P.aviso_copyright || '').split(/(https:\/\/[^\s]+)/).forEach((trozo, i) => {
    if (!trozo) return;
    if (i % 2) {
      const a = document.createElement('a');
      a.href = trozo; a.textContent = trozo; a.target = '_blank'; a.rel = 'noopener';
      cp.append(a);
    } else cp.append(document.createTextNode(trozo));
  });
  const cab = (P.cabecera || '').trim();
  const repetida = P.bloques && P.bloques[0] && P.bloques[0].titulo === cab;
  /* 21-10: una cabecera que es solo el nombre de la prueba («Cuestionario
     de Preocupación PSWQ-11») no es una consigna: no ocupa su sitio. */
  const esTitulo = (P.instrumento && cab.includes(P.instrumento)) || cab === TAREA.titulo;
  const cabVale = cab.split(/\s+/).length >= 3 && !repetida && !esTitulo;
  $('t-cabecera').textContent = cabVale ? cab : '';
  $('t-cabecera').hidden = !cabVale;
  $('t-enunciado').hidden = !(cabVale || P.instrucciones);
  $('t-pista').textContent = 'Si alguna no sabes contestarla, déjala en blanco y ya está.';
  $('t-pista').hidden = !$('t-enunciado').hidden;
  $('t-form').hidden = false;
  $('t-huecos').hidden = true;
  $('t-estado').textContent = 'Se guarda solo en tu cuenta, cifrado: puedes salir y seguir durante los 2 días siguientes a empezarlo. No me llega hasta que pulses «Enviar».';

  const cont = $('t-items'); cont.innerHTML = '';
  const inicioBloque = {};
  (P.bloques || []).forEach(b => { inicioBloque[Math.min(...b.items)] = b.titulo; });
  const NUM = new Set(P.items_numericos || []);
  const OPC = new Set(P.items_opcionales || []);
  const COND = P.items_condicionales || {};
  P.items.forEach((texto, i) => {
    const n = i + 1;
    if (inicioBloque[n]) {
      /* Un bloque puede traer una explicación larga con ejemplos (DOCS):
         la primera línea es el título; el resto va debajo, entero y con
         sus saltos. Sin ella, las preguntas de ese bloque no se
         entienden. */
      const [primera, ...resto] = String(inicioBloque[n]).split('\n');
      const h = document.createElement('h2');
      h.className = 'bloque-titulo';
      h.textContent = primera;
      cont.appendChild(h);
      if (resto.join('').trim()) {
        const d = document.createElement('p');
        d.className = 'bloque-texto';
        d.textContent = resto.join('\n').trim();
        cont.appendChild(d);
      }
    }
    /* Cada siete preguntas, el enunciado otra vez, en pequeño: en un
       cuestionario largo, a la pregunta quince ya no se ve el de arriba. */
    if (cabVale && !(P.bloques || []).length && n > 1 && (n - 1) % 7 === 0 && cab.length <= 220) {
      const rc = document.createElement('p');
      rc.className = 'recuerda';
      rc.textContent = cab;
      cont.appendChild(rc);
    }
    /* Rótulos que van antes de un ítem (ITQ: 7, 10 y 16). */
    if (P.secciones && P.secciones[String(n)]) {
      const h = document.createElement('p');
      h.className = 'seccion-titulo';
      h.textContent = P.secciones[String(n)];
      cont.appendChild(h);
    }
    const caja = document.createElement('div');
    caja.className = 'item';
    /* «En caso afirmativo…»: solo se pregunta si la anterior lo abre. */
    if (COND[String(n)]) {
      caja.dataset.cond = COND[String(n)].item + ':' + COND[String(n)].valor;
      caja.hidden = true;
    }
    const fs = document.createElement('fieldset');
    const lg = document.createElement('legend');
    ponTextoItem(lg, n + '. ' + texto + (OPC.has(n) ? ' (opcional)' : ''));
    fs.appendChild(lg);
    const ops = document.createElement('div');
    ops.className = 'opciones';
    if (NUM.has(n)) {
      /* Respuesta abierta: un número entero (¿cuántas veces?). */
      const inp = document.createElement('input');
      inp.type = 'number'; inp.min = '0'; inp.step = '1'; inp.inputMode = 'numeric';
      inp.name = 'i' + n; inp.className = 'numero';
      inp.setAttribute('aria-label', 'Número de veces');
      ops.appendChild(inp);
      fs.appendChild(ops); caja.appendChild(fs); cont.appendChild(caja);
      return;
    }
    /* AUDIT, OASIS, ODSIS: cada pregunta tiene sus propias respuestas.
       Si el ítem trae las suyas, mandan; si no, las comunes. */
    const suyas = (P.opciones_por_item && P.opciones_por_item[i]) || P.opciones;
    suyas.forEach(o => {
      const lb = document.createElement('label');
      lb.className = 'opcion';
      const inp = document.createElement('input');
      inp.type = 'radio'; inp.name = 'i' + n; inp.value = String(o[0]);
      const sp = document.createElement('span');
      sp.textContent = o[1];
      lb.appendChild(inp); lb.appendChild(sp);
      ops.appendChild(lb);
    });
    fs.appendChild(ops);
    caja.appendChild(fs);
    cont.appendChild(caja);
  });
  /* Lo que acompaña y NO puntúa: la pregunta de dificultad del PHQ-9,
     la experiencia de referencia del PCL-5. Va en el sobre en `extra`,
     nunca en `respuestas`, y no cuenta en la barra. */
  const ex = $('t-extra'); ex.innerHTML = '';
  const X = P.extra || {};
  if (X.pregunta_funcional) {
    const caja = document.createElement('div');
    caja.className = 'item';
    const fs = document.createElement('fieldset');
    const lg = document.createElement('legend');
    lg.textContent = X.pregunta_funcional.texto;
    fs.appendChild(lg);
    const ops = document.createElement('div');
    ops.className = 'opciones';
    X.pregunta_funcional.opciones.forEach((t, k) => {
      const lb = document.createElement('label');
      lb.className = 'opcion';
      const inp = document.createElement('input');
      inp.type = 'radio'; inp.name = 'pf'; inp.value = String(k);
      const sp = document.createElement('span'); sp.textContent = t;
      lb.appendChild(inp); lb.appendChild(sp); ops.appendChild(lb);
    });
    fs.appendChild(ops); caja.appendChild(fs); ex.appendChild(caja);
  }
  if (X.experiencia_referencia) {
    const caja = document.createElement('div');
    caja.className = 'campo';
    const lb = document.createElement('label');
    lb.setAttribute('for', 't-er'); lb.textContent = X.experiencia_referencia.texto;
    const ta = document.createElement('textarea');
    ta.id = 't-er'; ta.rows = 3; ta.maxLength = 1000;
    caja.appendChild(lb); caja.appendChild(ta); ex.appendChild(caja);
  }

  $('t-barra').setAttribute('aria-valuemax', String(P.items.length));
  traeAMedias();
  recuperar();
  repintar();
  ver('v-tarea');
}

/* Un ítem condicional está cerrado si la pregunta que lo abre no tiene
   la respuesta que lo abre. Cerrado no se pregunta, no falta y no va
   en el sobre. */
function cerrado(n) {
  const c = (TAREA.plantilla.items_condicionales || {})[String(n)];
  if (!c) return false;
  const m = document.querySelector('input[name=i' + c.item + ']:checked');
  return !(m && Number(m.value) === Number(c.valor));
}
function respuestas() {
  const out = [];
  for (let n = 1; n <= TAREA.plantilla.items.length; n++) {
    if (cerrado(n)) continue;
    const m = document.querySelector('input[name=i' + n + ']:checked');
    if (m) { out.push({ item: n, valor: Number(m.value) }); continue; }
    const num = document.querySelector('input.numero[name=i' + n + ']');
    if (num && num.value !== '' && Number(num.value) >= 0) out.push({ item: n, valor: Math.round(Number(num.value)) });
  }
  return out;
}
function noContestados() {
  const hechas = new Set(respuestas().map(r => r.item));
  const opc = new Set(TAREA.plantilla.items_opcionales || []);
  const out = [];
  for (let n = 1; n <= TAREA.plantilla.items.length; n++) {
    if (!hechas.has(n) && !cerrado(n) && !opc.has(n)) out.push(n);
  }
  return out;
}
function noAplica() {
  const out = [];
  for (let n = 1; n <= TAREA.plantilla.items.length; n++) if (cerrado(n)) out.push(n);
  return out;
}
function bloqueRiesgo() {
  const r = TAREA.plantilla.riesgo;
  if (!r) return null;
  const m = document.querySelector('input[name=i' + r.item + ']:checked');
  if (!m) return null;
  const v = Number(m.value);
  return { item: r.item, valor: v, umbral: r.umbral,
           superado: v >= r.umbral, bandera: r.bandera };
}

function repintar() {
  /* Abrir o cerrar lo condicional según lo que se va contestando. */
  document.querySelectorAll('#t-items .item[data-cond]').forEach(c => {
    const n = Number(c.querySelector('[name]').name.slice(1));
    c.hidden = cerrado(n);
  });
  const hechas = respuestas().length;
  const total = hechas + noContestados().length;
  $('t-barra').setAttribute('aria-valuenow', String(hechas));
  $('t-barra').setAttribute('aria-valuemax', String(total));
  $('t-barra-i').style.width = (hechas / total * 100) + '%';
  $('t-cuenta').textContent = hechas + ' de ' + total + ' contestadas';

  /* 29-12 (Adrián): aquí no pasa nada que dependa de lo que se contesta. La
     ayuda (024, 112) sale al enviar: ver #recibido-ayuda. La señal le llega
     a Adrián dentro del sobre, cifrada, como todo lo demás. */
}

/* Lo contestado a medias. En la memoria de esta página y, desde el 29-12
   (auditoría), también en su cuenta, sellado a SU clave (guardar_borrador,
   el mismo de las herramientas): el servidor guarda un bloque que no puede
   leer, y así «Seguir en otro momento» es verdad. En el navegador sigue sin
   quedarse nada (11-11, Adrián). Al Mac tampoco va: hasta que no pulsa
   «Enviar» no lo ha mandado, y la pantalla lo dice.
   Dura 2 días desde la primera respuesta (ADR_DIAS_A_MEDIAS, en api.php): estos
   cuestionarios preguntan por los últimos días, y media respuesta de hace una
   semana no se junta con otra media de hoy. Al vencer o al enviar, lo borra el
   servidor (privacidad.html, «Cuánto tiempo»). */
function laClave() { return 'adr.parcial.' + TAREA.id; }
function extraAMedias() {
  const pf = document.querySelector('input[name=pf]:checked'), er = $('t-er');
  return { pf: pf ? pf.value : null, er: er ? er.value : null };
}
function guardar() {
  ponLocal(laClave(), respuestas()); ponLocal(laClave() + '.x', extraAMedias());
  programaSubida(TAREA.id, { cuestionario: true, respuestas: respuestas(), extra: extraAMedias(), guardado: new Date().toISOString() });
}
function traeAMedias() {
  if (leeLocal(laClave()) || !TAREA.borrador || Number(TAREA.borrador_v) !== Number(miV)) return;
  try {
    const x = abrirDelMac(TAREA.borrador, miPublica, privada);
    if (!x || !Array.isArray(x.respuestas)) return;
    ponLocal(laClave(), x.respuestas); ponLocal(laClave() + '.x', x.extra || {});
  } catch (_) {}
}
function recuperar() {
  try {
    const s = leeLocal(laClave());
    if (!s) return;
    s.forEach(r => {
      const el = document.querySelector(
        'input[name=i' + r.item + '][value="' + r.valor + '"]');
      if (el) { el.checked = true; return; }
      const num = document.querySelector('input.numero[name=i' + r.item + ']');
      if (num) num.value = String(r.valor);
    });
    const x = leeLocal(laClave() + '.x') || {};
    const pf = x.pf != null && document.querySelector('input[name=pf][value="' + Number(x.pf) + '"]'); if (pf) pf.checked = true;
    if (x.er && $('t-er')) $('t-er').value = x.er;
  } catch (_) {}
}

/* 19-12 (DIAMOND-SRS, ítems 29 y 30): un ítem que lleva dentro una lista
   «a) … b) … c) …» (tres letras o más) se pinta con cada letra en su línea.
   Es el mismo texto, en el mismo orden: solo cambia el salto de línea, que
   en el móvil hacía de la lista un bloque difícil de leer. */
function ponTextoItem(lg, texto) {
  const trozos = String(texto).split(/(?:^|\s)(?=[a-z]\)\s)/);
  if (trozos.length < 4) { lg.textContent = texto; return; }
  lg.textContent = trozos[0];
  trozos.slice(1).forEach(t => lg.appendChild(el('span', 'item-lista', t.trim())));
}
$('t-items').addEventListener('change', () => { guardar(); repintar(); });
$('t-items').addEventListener('input', (ev) => { if (ev.target.classList.contains('numero')) { guardar(); repintar(); } });
$('t-extra').addEventListener('input', () => guardar());
$('t-luego').addEventListener('click', async () => {
  /* Solo si ha tocado algo: abrir y salir no guarda un borrador vacío. */
  if (SUBIDA.pendiente) await subeBorrador();
  await panel();
});
/* Los huecos (29-12). */
let HUECOS_VISTO = null;
function preguntaHuecos(faltan) {
  const total = respuestas().length + faltan.length;
  $('t-huecos-t').textContent = faltan.length === 1 ? 'Has dejado en blanco la pregunta ' + faltan[0] + '. Si es a propósito, no pasa nada.'
    : faltan.length === total ? 'No has contestado ninguna pregunta todavía.'
    : 'Has dejado en blanco ' + faltan.length + ' preguntas: ' + (faltan.length > 12 ? faltan.slice(0, 12).join(', ') + '…' : faltan.slice(0, -1).join(', ') + ' y ' + faltan[faltan.length - 1]) + '. Si es a propósito, no pasa nada.';
  $('t-huecos-ir').textContent = faltan.length === 1 ? 'Ir a la pregunta ' + faltan[0] : 'Ir a la primera';
  $('t-huecos-si').hidden = faltan.length === total;
  $('t-huecos-ir').onclick = () => {
    const x = document.querySelector('[name=i' + faltan[0] + ']'); $('t-huecos').hidden = true;
    if (x) { x.closest('.item').scrollIntoView({ block: 'center' }); x.focus({ preventScroll: true }); }
  };
  $('t-huecos-si').onclick = () => { HUECOS_VISTO = TAREA.id; $('t-huecos').hidden = true; $('t-form').requestSubmit(); };
  $('t-huecos').hidden = false; $('t-huecos').focus(); $('t-huecos').scrollIntoView({ block: 'nearest' });
}

$('t-form').addEventListener('submit', async (ev) => {
  ev.preventDefault();
  const P = TAREA.plantilla;
  /* Hay pruebas que solo se pueden corregir enteras (el DES-II es una
     media; el PSST, un algoritmo). Ahí no se deja enviar con huecos, y
     se dice cuáles faltan. */
  const faltan = noContestados();
  if (P.obligatorio && faltan.length) {
    $('t-estado').textContent = 'En este cuestionario hacen falta todas las respuestas. ' +
      'Te falta' + (faltan.length > 1 ? 'n las preguntas ' : ' la pregunta ') + faltan.join(', ') + '.';
    const primera = document.querySelector('input[name=i' + faltan[0] + ']');
    if (primera) primera.closest('.item').scrollIntoView({ block: 'center' });
    return;
  }
  if (faltan.length && HUECOS_VISTO !== TAREA.id) { preguntaHuecos(faltan); return; }
  HUECOS_VISTO = null;
  cancelaSubida();
  $('t-enviar').disabled = true;
  const momento = ahoraLocal();

  const sobre = {
    v: 1,
    tipo: 'instrumento_estandarizado',
    instrumento: P.instrumento || TAREA.titulo,
    version_items: P.version_items || null,
    completado_en: momento,
    respuestas: respuestas(),
    no_contestados: noContestados(),
    no_aplica: noAplica(),
    riesgo: bloqueRiesgo(),
    tarea: TAREA.id,
    /* El código va DENTRO del sobre. El servidor sabe de quién es esta
       entrega, pero el Mac que la descifra no — y sin esto no sabría en
       qué historia archivarla. Es lo mismo que hace la hoja suelta de
       /h/ con el fragmento de la URL: un solo formato de sobre para los
       dos caminos. */
    cod_web: miCod,
    origen: 'cuenta',
  };
  if (P.extra) {
    const pf = document.querySelector('input[name=pf]:checked');
    const er = $('t-er');
    sobre.extra = {
      pregunta_funcional: pf ? Number(pf.value) : null,
      experiencia_referencia: er && er.value.trim() ? er.value.trim() : null,
    };
  }

  try {
    /* Sellado a la clave del Mac. El servidor transporta un bloque que
       no puede abrir: lo que guarda es ruido para él. */
    const cifrado = sellarHaciaElMac(sobre, macPublica);
    const r = await api('entregar', { id: TAREA.id, cifrado });
    if (!r.ok) { noEnviado(sobre); return; }
    borraLocal(laClave()); borraLocal(laClave() + '.x');
    $('t-form').hidden = true;
    $('t-estado').textContent = '';
    await panel();
    $('panel-estado').textContent = 'Enviado. Gracias.';
    /* Arriba, donde se ve: que lo que acaba de hacer ha llegado. */
    if (sobre.riesgo && sobre.riesgo.superado) { ensenaAyuda(); return; }
    $('recibido').hidden = false;
    setTimeout(() => { $('recibido').hidden = true; }, 12000);
  } catch (_) { noEnviado(sobre);
  } finally {
    $('t-enviar').disabled = false;
  }
});

/* Si no sale (sin conexión, o el servidor no contesta), se dice; y si marcó la
   pregunta de riesgo, con el teléfono: no puede depender de que se envíe. */
function noEnviado(sobre) {
  $('t-estado').textContent = 'No se ha podido enviar. Inténtalo otra vez.' + (sobre.riesgo && sobre.riesgo.superado
    ? ' Si ahora mismo estás en peligro, llama al 024 o al 112 (fuera de España, al 112).' : '');
}
/* La ayuda después de enviar (29-12). El foco va a ella: es lo que hay que
   leer, y un lector de pantalla la dice entera. */
function ensenaAyuda() {
  $('recibido').hidden = true;
  $('ra-plan').hidden = $('b-plan').hidden;
  $('recibido-ayuda').hidden = false;
  $('recibido-ayuda').focus({ preventScroll: true });
}
$('ra-plan').addEventListener('click', () => $('b-plan').click());
$('ra-cerrar').addEventListener('click', () => { $('recibido-ayuda').hidden = true; $('hola').tabIndex = -1; $('hola').focus({ preventScroll: true }); });

/* La pública del Mac llega dentro de `mios`, que ya se pide para
   pintar el panel. Una petición menos, y no hay forma de estar en la
   pantalla de un cuestionario sin haber pasado por el panel. */

/* --- Herramientas ------------------------------------------------------
   Plan de seguridad, autorregistros, hojas de trabajo, guías. Las
   define el sistema clínico como BLOQUES y CAMPOS; esto solo las pinta.
   Los `id` de los campos son el contrato con el Mac: se calculan aquí
   exactamente igual que en la consola, que comprueba que cuadran antes
   de mandar nada.

   Lo que se envía va sellado al Mac. Y una copia sellada a TU clave se
   queda en «Mis herramientas»: un plan de seguridad que desaparece al
   enviarlo no sirve el día que hace falta. */
let HERR = null;   // {tarea, def, soloLeer}
let OTRAS = [];    // las copias más antiguas de la herramienta abierta (11-11)

/* --- «Para cuando lo necesites» (04-11) ---------------------------------
   Las herramientas `abierta` del catálogo. La primera vez que se abre una,
   el servidor le crea su tarea (api.php: biblioteca) y desde ahí es una
   herramienta más: lo que apunta va con `desde_biblioteca: true`. */
let BIB_TAREAS = new Set();
function pintaBiblioteca(lista, vivas) {
  const c = $('biblioteca'); c.innerHTML = '';
  const suyas = lista.filter(b => !b.asignada);
  BIB_TAREAS = new Set(suyas.filter(b => b.tarea).map(b => b.tarea));
  $('c-biblioteca').hidden = !suyas.length;
  $('t-bib').textContent = 'Para cuando lo necesites · ' + suyas.length;
  suyas.forEach(b => {
    /* 11-11: sin «último apunte»: en «Mis herramientas» nada lleva estado. */
    const f = fila(b.titulo, b.para_que || null);
    f.dataset.buscar = [b.titulo, b.para_que].filter(Boolean).join(' ');
    if ((CIP.falta || CIP.cierra) && !b.lectura) { f.appendChild(esperaCI()); c.appendChild(f); return; }
    const bt = document.createElement('button');
    bt.className = 'boton'; bt.type = 'button'; bt.textContent = 'Abrir';
    bt.addEventListener('click', async () => {
      bt.disabled = true;
      try {
        let id = b.tarea;
        if (!id) {
          const r = await api('biblioteca', { id: b.id });
          if (!r.ok) { $('panel-estado').textContent = 'No se ha podido abrir. Inténtalo otra vez.'; return; }
          id = r.j.id;
          await panel();
        }
        await abrirHerramienta(id);
      } finally { bt.disabled = false; }
    });
    f.appendChild(bt); c.appendChild(f);
  });
}
/* Lo que se manda desde una herramienta de la biblioteca lo dice dentro. */
function conBiblioteca(sobre) { if (HERR && BIB_TAREAS.has(HERR.tarea)) sobre.desde_biblioteca = true; return sobre; }

/* --- Tras la sesión y después del alta (30-12) ----------------------------
   Preguntas propias, no las de una escala publicada. La consola lee la
   primera línea y las respuestas: PREFIJO_* y los textos de `p` no se cambian
   sin cambiarla a ella (OPINION en consola.py). */
const PREFIJO_SESION = 'Sobre la sesión del ', PREFIJO_FIN = 'Cómo estoy, ';
const GRADO = ['Nada', 'Poco', 'Algo', 'Bastante', 'Mucho'], ESTADO = ['Muy mal', 'Mal', 'Regular', 'Bien', 'Muy bien'];
const MESES_FIN = { 1: 'un mes después', 3: 'tres meses después', 6: 'seis meses después' };
let PREG = null, FIN_PLAN = null;
const todasLasTareas = (j) => [].concat(j.tareas || [], j.herramientas_vivas || [], j.hechas || []);
function diaSesion(iso) { return new Date(iso).toLocaleDateString('es-ES', { timeZone: 'Europe/Madrid', weekday: 'long', day: 'numeric', month: 'long' }).replace(',', ''); }
function pintaDespues(d, pagos, tareas) {
  $('c-fin').hidden = $('c-pregunta').hidden = true; PREG = null;
  if (!d || CIP.falta) return;
  if (d.fin) {
    const plan = tareas.find(t => /^Mi plan si vuelve lo de antes|^Módulo 8 · Plan de mantenimiento/.test(t.titulo || ''));
    FIN_PLAN = plan ? plan.id : null; $('fin-plan').hidden = !plan;
    $('fin-pide').hidden = !!d.quiere; $('fin-dice').hidden = !d.quiere; $('fin-estado').textContent = '';
    $('fin-dice-t').textContent = d.quiere === 'si' ? 'Te preguntaré cómo estás al mes, a los tres y a los seis.' : 'No te preguntaré cómo estás. Puedes escribirme cuando quieras.';
    $('fin-cambia').textContent = d.quiere === 'si' ? 'Prefiero que no' : 'Sí, pregúntame'; $('fin-cambia').dataset.a = d.quiere === 'si' ? 'no' : 'si';
    $('c-fin').hidden = false;
  }
  if (d.toca) {
    const c = MESES_FIN[d.toca];
    PREG = { clave: 'fin' + d.toca, et: 'Después de la terapia', t: '¿Cómo estás, ' + c + '?', que: 'Dos preguntas cortas.',
      intro: 'Es voluntario. Si las cosas han vuelto a torcerse, también me sirve saberlo. Queda en tu historia.',
      cab: PREFIJO_FIN + c + ':', p: [['¿Cómo has estado este último mes?', ESTADO], ['¿Te sirve lo que trabajamos?', GRADO]],
      libre: '¿Algo que quieras contarme? (si quieres)', rot: 'Además: ', hablar: true, hecho: () => api('seguimiento_hecho', { mes: d.toca }) };
  } else {
    /* La última que ya ha terminado, durante 4 días. La de otra persona
       (quien reserva por un menor) no: no estuvo. La de pareja tampoco: la cita
       cuelga de una sola cuenta y se preguntaría solo a quien reservó. */
    const ya = pagos.filter(x => !x.sin_pregunta && !x.reembolsado && new Date(x.fin || x.inicio) < new Date() && Date.now() - new Date(x.inicio) < 4 * 864e5).pop();
    if (!ya || (d.opinada && new Date(d.opinada) >= new Date(ya.inicio))) return;
    const dia = diaSesion(ya.inicio);
    PREG = { clave: ya.inicio, et: 'Tu última sesión', t: '¿Cómo te fue la sesión del ' + dia.split(' ')[0] + '?', que: 'Dos preguntas cortas. Me ayudan a ajustar lo que hacemos.',
      intro: 'Es voluntario. Dime lo que piensas, también si algo no te encajó: no me molesta y me ayuda a cambiarlo. Queda en tu historia.',
      cab: PREFIJO_SESION + dia + ':', p: [['¿Sentiste que te entendía?', GRADO], ['¿Hablamos de lo que a ti te importaba?', GRADO]],
      libre: '¿Qué cambiarías? (si quieres)', rot: 'Cambiaría: ', hablar: false, hecho: () => api('sesion_opinada', { inicio: ya.inicio }) };
  }
  $('t-pregunta').textContent = PREG.t; $('pr-que').textContent = PREG.que; $('pr-abrir').hidden = $('pr-no').hidden = false; $('c-pregunta').hidden = false;
}
const pgElige = (n) => (document.querySelector('input[name="pg-' + n + '"]:checked') || {}).value || '';
$('pr-abrir').addEventListener('click', () => {
  if (!PREG) return;
  const c = $('pg-items');
  if (c.dataset.de !== PREG.clave) {
    c.dataset.de = PREG.clave; c.replaceChildren(); $('pg-libre').value = ''; $('pg-hablar').checked = false;
    PREG.p.forEach(([q, ops], n) => {
      const f = el('fieldset', 'pg-grupo'); f.appendChild(el('legend', null, q));
      const g = el('div', 'pg-ops');
      ops.forEach(o => { const l = el('label', 'pg-op'), i = el('input'); i.type = 'radio'; i.name = 'pg-' + n; i.value = o; l.append(i, el('span', null, o)); g.appendChild(l); });
      f.appendChild(g); c.appendChild(f);
    });
  }
  $('pg-et').textContent = PREG.et; $('pg-t').textContent = PREG.t; $('pg-intro').textContent = PREG.intro;
  $('pg-form').hidden = false; $('pg-gracias').hidden = true;
  $('pg-libre-l').textContent = PREG.libre; $('pg-hablar-p').hidden = !PREG.hablar; $('pg-estado').textContent = '';
  ver('v-preguntas');
});
$('pr-no').addEventListener('click', async () => {
  const p = PREG; if (!p) return;
  try { if ((await p.hecho()).ok) $('c-pregunta').hidden = true; } catch (_) {}
});
$('pg-volver').addEventListener('click', panel);
$('pg-libre').addEventListener('input', () => { $('pg-estado').textContent = ''; });
$('pg-form').addEventListener('submit', async (ev) => {
  ev.preventDefault();
  const p = PREG, est = $('pg-estado'), libre = $('pg-libre').value.trim(); if (!p) return;
  const L = p.p.map(([q], n) => pgElige(n) ? '· ' + q + ' ' + pgElige(n) : null);
  if (libre) L.push('· ' + p.rot + libre);
  if (p.hablar && $('pg-hablar').checked) L.push('· Me gustaría que habláramos.');
  const van = L.filter(Boolean);
  if (!van.length) { est.textContent = 'Contesta al menos una, o vuelve atrás.'; return; }
  const texto = p.cab + '\n\n' + van.join('\n');
  $('pg-enviar').disabled = true; est.textContent = 'Enviando…';
  let enviado = false;
  try {
    const escrito_en = ahoraLocal();
    const r = await api('escribir', { cifrado: sellarHaciaElMac({ v: 1, tipo: 'mensaje', texto, escrito_en, origen: 'cuenta', cod_web: miCod }, macPublica),
      copia: sellarHaciaElMac({ v: 1, tipo: 'mi_mensaje', texto, escrito_en }, miPublica) });
    if (!r.ok) throw new Error('no');
    enviado = true; $('pg-items').dataset.de = '';
    await p.hecho();
  } catch (_) { if (!enviado) est.textContent = NO_SALE; }
  finally { $('pg-enviar').disabled = false; }
  if (!enviado) return;
  /* Tras el alta, la misma despedida conteste lo que conteste. */
  if (p.hablar) { $('pg-form').hidden = true; $('pg-gracias').hidden = false; $('pg-gracias').focus(); return; }
  await panel();
  $('t-pregunta').textContent = 'Enviado. Gracias.'; $('pr-que').textContent = 'Lo tienes en «Mensajes».'; $('pr-abrir').hidden = $('pr-no').hidden = true; $('c-pregunta').hidden = false;
});
async function finQuiere(q) {
  try { const r = await api('seguimiento', { quiere: q }); if (!r.ok) throw new Error('no'); await panel(); }
  catch (_) { $('fin-estado').textContent = 'No se ha podido guardar. Inténtalo otra vez.'; }
}
$('fin-si').addEventListener('click', () => finQuiere(true));
$('fin-no').addEventListener('click', () => finQuiere(false));
$('fin-cambia').addEventListener('click', () => finQuiere($('fin-cambia').dataset.a === 'si'));
$('fin-libreta').addEventListener('click', () => abreLibreta());
$('fin-plan').addEventListener('click', () => { if (FIN_PLAN) abrirHerramienta(FIN_PLAN); });

/* --- Mi libreta (30-12) ---------------------------------------------------
   {v:1, notas:[{id, clase:'nota'|'llevo', texto, en, sesion?}]}, entera en un
   bloque sellado a SU clave y con relleno, para que el tamaño no diga cuánto
   ha escrito. Cada cambio se aplica sobre lo último que haya en el servidor. */
let LIB = { notas: [], rev: 0, cerrada: false };
let LB_EDITA = null;
const PARA_SESION = 'Para la próxima sesión:';   // la consola lo busca: no cambiar sin ella
const LB_IDEAS = ['Me ha costado…', 'Me ha ido mejor…', 'Una duda de la última sesión…', 'Me cuesta hablar de…'];
async function leeLibreta(meta) {
  if (!meta || !meta.hay) { LIB = { notas: [], rev: meta ? meta.rev : 0, cerrada: false, leida: true }; return; }
  if (Number(meta.v) !== Number(miV)) { LIB = { notas: [], rev: meta.rev, cerrada: true }; return; }
  if (meta.rev === LIB.rev && !LIB.cerrada && LIB.leida) return;
  await traeLibreta();
}
async function traeLibreta() {
  const r = await api('libreta');
  if (!r.ok) throw new Error('no');
  /* Una respuesta vieja que llega tarde no deshace lo ya guardado. */
  if (LIB.leida && Number(r.j.rev) < LIB.rev) return;
  const l = { notas: [], rev: Number(r.j.rev) || 0, cerrada: false, leida: true };
  if (r.j.cifrado) {
    if (Number(r.j.v) !== Number(miV)) l.cerrada = true;
    else { const d = abrirDelMac(r.j.cifrado, miPublica, privada); l.notas = ((d && d.notas) || []).filter(n => n && n.id && typeof n.texto === 'string'); }
  }
  LIB = l;
}
/* `fn` recibe una copia de las notas y devuelve las nuevas. Si otro móvil ha
   guardado entre medias, se lee lo suyo y se aplica encima: no se pisa. */
async function cambiaLibreta(fn) {
  for (let i = 0; i < 3; i++) {
    const notas = fn(LIB.notas.map(n => Object.assign({}, n)));
    const r = await api('guardar_libreta', notas.length
      ? { rev: LIB.rev, cifrado: sellarHaciaElMac(conRelleno({ v: 1, notas }, 4096), miPublica) } : { rev: LIB.rev, vacia: true });
    if (r.ok) { LIB = { notas, rev: r.j.rev, cerrada: false, leida: true }; pintaLibretaFuera(); return true; }
    if (r.estado === 413) throw new Error('LLENA');
    if (r.estado !== 409) return false;
    await traeLibreta();
  }
  return false;
}
const lbNotas = () => LIB.notas.filter(n => n.clase !== 'llevo');
const lbNueva = () => Array.from(crypto.getRandomValues(new Uint8Array(8)), x => x.toString(16).padStart(2, '0')).join('');
function pintaLibretaFuera() {
  const n = lbNotas().length;
  $('lb-resumen').textContent = n ? 'Tienes ' + n + (n === 1 ? ' cosa apuntada' : ' cosas apuntadas') + ' para la próxima sesión. Yo no puedo leerlo.'
    : 'Para apuntar lo que no quieras olvidar. Yo no puedo leerla.';
  $('ag-tema').textContent = n ? 'Mi libreta: ' + n + (n === 1 ? ' cosa apuntada' : ' cosas apuntadas') : 'Apuntar para la sesión';
}
function lbMarcadas() { return [...document.querySelectorAll('#lb-notas input:checked')].map(i => i.value); }
function lbCuenta() {
  const n = lbMarcadas().length;
  $('lb-mandar').disabled = !n;
  $('lb-mandar').textContent = n ? 'Enviar ' + (n === 1 ? 'lo marcado' : 'las ' + n + ' marcadas') : 'Marca lo que quieras enviarme';
}
function pintaLibreta(marcadas) {
  $('lb-cerrada').hidden = !LIB.cerrada;
  const fila = (n) => {
    const li = el('li', 'lb-nota'), id = 'lb-' + n.id;
    if (n.clase === 'llevo') { li.appendChild(el('p', 'lb-de', n.sesion || 'Sesión')); li.appendChild(el('p', 'lb-t', n.texto)); }
    else {
      const l = el('label', 'lb-marca'), c = el('input'); c.type = 'checkbox'; c.value = n.id; c.id = id; c.checked = (marcadas || []).includes(n.id);
      c.addEventListener('change', lbCuenta);
      l.append(c, el('span', 'lb-t', n.texto)); li.appendChild(l);
    }
    const p = el('p', 'lb-pie'); p.appendChild(el('span', 'apunte', fecha(n.en)));
    const corto = n.texto.slice(0, 40);
    const b1 = el('button', 'enlace-boton', 'Cambiar'); b1.type = 'button'; b1.setAttribute('aria-label', 'Cambiar: ' + corto);
    b1.addEventListener('click', () => { LB_EDITA = n.id; $('lb-texto').value = n.texto; $('lb-guardar').textContent = 'Guardar el cambio'; $('lb-dejar').hidden = false; $('lb-texto-l').textContent = 'Cambiar lo apuntado'; $('lb-ideas').hidden = true; $('lb-estado').textContent = ''; $('lb-texto').focus(); });
    const b2 = el('button', 'enlace-boton', 'Borrar'); b2.type = 'button'; b2.setAttribute('aria-label', 'Borrar: ' + corto);
    b2.addEventListener('click', () => lbBorra(n));
    p.append(b1, b2); li.appendChild(p);
    return li;
  };
  const a = lbNotas(), b = LIB.notas.filter(n => n.clase === 'llevo');
  $('lb-notas').replaceChildren(...a.map(fila));
  if (!a.length) $('lb-notas').appendChild(el('li', 'apunte', 'Todavía nada.'));
  $('lb-manda').hidden = !a.length;
  $('lb-llevos').replaceChildren(...b.slice().reverse().map(fila));
  $('lb-llevo').hidden = !b.length;
  $('lb-copia').hidden = !LIB.notas.length;
  lbCuenta();
}
function lbLimpia() { LB_EDITA = null; $('lb-texto').value = ''; $('lb-guardar').textContent = 'Guardar'; $('lb-dejar').hidden = true; $('lb-texto-l').textContent = 'Para la próxima sesión'; $('lb-ideas').hidden = false; }
function lbError(e) { return e && e.message === 'LLENA' ? 'Tu libreta está llena. Borra algo que ya no necesites.' : 'No se ha podido guardar. Lo que has escrito sigue aquí: inténtalo otra vez.'; }
async function lbBorra(n) {
  const est = $('lb-m-estado'); est.textContent = '';
  try {
    const m = lbMarcadas().filter(x => x !== n.id);
    if (!await cambiaLibreta(x => x.filter(y => y.id !== n.id))) throw new Error('no');
    if (LB_EDITA === n.id) lbLimpia();
    pintaLibreta(m);
    est.textContent = 'Borrada. ';
    const d = el('button', 'enlace-boton', 'Deshacer'); d.type = 'button';
    d.addEventListener('click', async () => { try { if (await cambiaLibreta(x => x.some(y => y.id === n.id) ? x : x.concat(n))) { pintaLibreta(m); est.textContent = 'Vuelve a estar en tu libreta.'; } } catch (_) { est.textContent = 'No se ha podido recuperar. Inténtalo otra vez.'; est.appendChild(d); } });
    est.appendChild(d); d.focus();
  } catch (_) { est.textContent = 'No se ha podido borrar. Inténtalo otra vez.'; }
}
function abreLibreta() {
  if (!$('lb-ideas').children.length) LB_IDEAS.forEach(t => { const b = el('button', 'lb-idea', t); b.type = 'button';
    b.addEventListener('click', () => { const c = $('lb-texto'); if (!c.value.trim() || LB_IDEAS.some(x => c.value === x.replace('…', ' '))) c.value = t.replace('…', ' '); c.focus(); c.setSelectionRange(c.value.length, c.value.length); });
    $('lb-ideas').appendChild(b); });
  $('lb-estado').textContent = ''; $('lb-m-estado').textContent = ''; $('lb-c-estado').textContent = '';
  pintaLibreta([]);
  ver('v-libreta');
  /* Lo último, por si apuntó algo en otro móvil. */
  traeLibreta().then(() => { const m = lbMarcadas(); pintaLibreta(m); pintaLibretaFuera(); }, () => {});
}
$('lb-copiar').addEventListener('click', async () => {
  const t = LIB.notas.map(n => (n.sesion ? n.sesion + '\n' : '') + fecha(n.en) + '\n' + n.texto).join('\n\n');
  try { await navigator.clipboard.writeText(t); $('lb-c-estado').textContent = 'Copiado. Pégalo donde quieras guardarlo.'; }
  catch (_) { $('lb-c-estado').textContent = 'No se ha podido copiar en este navegador. Selecciónalo a mano.'; }
});
$('b-libreta').addEventListener('click', abreLibreta);
$('ag-tema').addEventListener('click', abreLibreta);
$('lb-volver').addEventListener('click', panel);
$('lb-dejar').addEventListener('click', lbLimpia);
$('lb-texto').addEventListener('input', () => { $('lb-estado').textContent = ''; });
$('lb-form').addEventListener('submit', async (ev) => {
  ev.preventDefault();
  const texto = $('lb-texto').value.trim(), est = $('lb-estado'), edita = LB_EDITA;
  if (!texto) { est.textContent = 'Escribe algo antes de guardar.'; $('lb-texto').focus(); return; }
  $('lb-guardar').disabled = true; est.textContent = '';
  try {
    const m = lbMarcadas();
    const n = { id: lbNueva(), clase: 'nota', texto, en: ahoraLocal() };
    if (!await cambiaLibreta(x => edita && x.some(y => y.id === edita) ? x.map(y => y.id === edita ? Object.assign(y, { texto }) : y) : x.some(y => y.id === n.id) ? x : x.concat(n))) throw new Error('no');
    lbLimpia();
    pintaLibreta(m); est.textContent = 'Guardado en tu libreta. No me ha llegado.';
  } catch (e) { est.textContent = lbError(e); }
  finally { $('lb-guardar').disabled = false; }
});
$('lb-mandar').addEventListener('click', async () => {
  const ids = lbMarcadas(), van = LIB.notas.filter(n => ids.includes(n.id)), est = $('lb-m-estado');
  if (!van.length) return;
  const texto = PARA_SESION + '\n\n' + van.map(n => '· ' + n.texto).join('\n\n');
  if (texto.length > 12000) { est.textContent = 'Es mucho para un solo mensaje. Marca menos cosas.'; return; }
  $('lb-mandar').disabled = true; est.textContent = 'Enviando…';
  let enviado = false;
  try {
    const escrito_en = ahoraLocal();
    const r = await api('escribir', { cifrado: sellarHaciaElMac({ v: 1, tipo: 'mensaje', texto, escrito_en, origen: 'cuenta', cod_web: miCod }, macPublica),
      copia: sellarHaciaElMac({ v: 1, tipo: 'mi_mensaje', texto, escrito_en }, miPublica) });
    if (!r.ok) throw new Error('no');
    enviado = true;
    if (!await cambiaLibreta(x => x.filter(y => !ids.includes(y.id)))) throw new Error('no');
    pintaLibreta([]);
    est.textContent = 'Enviado. Lo leeré en mi horario de consulta. Lo tienes en «Mensajes».';
  } catch (_) {
    est.textContent = enviado ? 'Me ha llegado, pero no se ha podido quitar de tu libreta. No hace falta que lo mandes otra vez.'
      : 'No se ha podido enviar: no lo he recibido. Sigue en tu libreta, inténtalo otra vez.';
  } finally { lbCuenta(); }
});
/* «Lo que me llevo»: una por sesión, desde el resumen. */
let LLEVO = null;
$('ll-texto').addEventListener('input', () => { $('ll-estado').textContent = ''; });
function abreLlevo(sesion) {
  const ya = LIB.notas.find(n => n.clase === 'llevo' && n.sesion === sesion);
  LLEVO = { sesion };
  $('ll-texto').value = ya ? ya.texto : ''; $('ll-estado').textContent = '';
  $('ll-guardar').textContent = ya ? 'Guardar el cambio' : 'Guardar en mi libreta';
  $('f-llevo').hidden = false;
}
$('f-llevo').addEventListener('submit', async (ev) => {
  ev.preventDefault();
  const texto = $('ll-texto').value.trim(), est = $('ll-estado'), s = LLEVO;
  if (!s || !texto) { est.textContent = 'Escribe algo antes de guardar.'; $('ll-texto').focus(); return; }
  $('ll-guardar').disabled = true; est.textContent = '';
  try {
    const n = { id: lbNueva(), clase: 'llevo', sesion: s.sesion, texto, en: ahoraLocal() };
    if (!await cambiaLibreta(x => { const y = x.find(z => z.clase === 'llevo' && z.sesion === s.sesion); if (y) { y.texto = texto; return x; } return x.concat(n); })) throw new Error('no');
    est.textContent = 'Guardado en tu libreta. No me ha llegado.'; $('ll-guardar').textContent = 'Guardar el cambio';
  } catch (e) { est.textContent = lbError(e); }
  finally { $('ll-guardar').disabled = false; }
});

/* --- «Me interesaría trabajar…» (04-11) --------------------------------- */
let TEMAS = null;
function pintaTemas(t) {
  TEMAS = t && Array.isArray(t.temas) && t.temas.length ? t : null;
  $('b-temas').hidden = !TEMAS;
}
function textoObligatorio() { const m = document.querySelector('#i-temas input:checked'); return !!m && m.value === 'otro'; }
function pintaTextoInteres() {
  const obl = textoObligatorio();
  $('i-texto-l').textContent = obl ? 'Cuéntamelo en pocas palabras' : 'Si quieres, cuéntamelo en pocas palabras (opcional)';
  if (obl) $('i-texto').setAttribute('aria-required', 'true'); else $('i-texto').removeAttribute('aria-required');
}
$('b-temas').addEventListener('click', () => {
  if (!TEMAS) return;
  $('i-titulo').textContent = TEMAS.titulo || 'Me interesaría trabajar…';
  $('i-explicacion').textContent = TEMAS.explicacion || '';
  $('i-aviso').textContent = TEMAS.aviso || 'Esto no es para urgencias. Si estás en peligro, llama al 024 o al 112 (fuera de España, al 112).';
  const c = $('i-temas'); c.innerHTML = '';
  TEMAS.temas.forEach(x => {
    const lab = document.createElement('label'); lab.className = 'opcion i-tema';
    const r = document.createElement('input'); r.type = 'radio'; r.name = 'tema'; r.value = x.id;
    const t = document.createElement('span'); t.className = 'i-tema-t';
    const st = document.createElement('strong'); st.textContent = x.titulo;
    t.appendChild(st);
    if (x.descripcion) { const d = document.createElement('span'); d.className = 'i-tema-d'; d.textContent = x.descripcion; t.appendChild(d); }
    lab.append(r, t); c.appendChild(lab);
  });
  $('i-texto').value = ''; $('i-texto').maxLength = TEMAS.max_texto || 500;
  $('i-estado').textContent = '';
  $('i-form').hidden = false; $('i-hecho').hidden = true;
  pintaTextoInteres();
  ver('v-interes');
});
$('i-temas').addEventListener('change', () => { $('i-estado').textContent = ''; pintaTextoInteres(); });
$('i-volver').addEventListener('click', panel);
$('i-volver2').addEventListener('click', panel);
$('i-form').addEventListener('submit', async (ev) => {
  ev.preventDefault();
  const m = document.querySelector('#i-temas input:checked');
  const texto = $('i-texto').value.trim().slice(0, (TEMAS && TEMAS.max_texto) || 500);
  if (!m) { $('i-estado').textContent = 'Elige un tema.'; document.querySelector('#i-temas input').focus(); return; }
  if (m.value === 'otro' && !texto) { $('i-estado').textContent = 'Con «Otra cosa», cuéntamelo en pocas palabras.'; $('i-texto').focus(); return; }
  $('i-enviar').disabled = true;
  try {
    /* La forma acordada con el Mac, y su cod_web como todo lo de la cuenta. */
    const sobre = { tipo: 'interes', tema: m.value, texto: texto || null, escrito_en: ahoraLocal(),
                    origen: 'cuenta', cod_web: miCod };
    const r = await api('interes', { cifrado: sellarHaciaElMac(sobre, macPublica) });
    if (!r.ok) {
      $('i-estado').textContent = r.j.error === 'tres_al_dia'
        ? 'Por hoy ya me has mandado tres. Mañana puedes mandar otro, o cuéntamelo en la sesión.'
        : 'No se ha podido enviar. Inténtalo otra vez.';
      return;
    }
    $('i-form').hidden = true;
    $('i-hecho-t').textContent = (TEMAS && TEMAS.tras_enviar) || 'Gracias. Lo hablamos en la próxima sesión.';
    $('i-hecho').hidden = false; $('i-hecho').focus();
  } finally { $('i-enviar').disabled = false; }
});

/* Los id de campo de una tabla: `{tabla}.{fila}.{columna}`. Las filas
   fijas van primero (1, 2…) y las libres siguen la numeración. */
function idsTabla(b) {
  const fijas = b.fijas || [], filas = [];
  fijas.forEach((fila, i) => filas.push({ n: i + 1, fija: fila }));
  for (let i = 0; i < (b.filas || 0); i++) filas.push({ n: fijas.length + i + 1, fija: null });
  return filas;
}

function el(tag, clase, texto) {
  const e = document.createElement(tag);
  if (clase) e.className = clase;
  if (texto != null) e.textContent = texto;
  return e;
}
/* «1) Pies en el suelo. 2) Coge aire… 3) …» dentro de un párrafo
   (04-11): en el catálogo, cuatro herramientas cuentan así sus pasos, y
   seis pasos en un bloque de texto corrido se leen como un muro. Solo si
   van seguidos desde el 1 y son tres o más: un «2)» suelto en una frase
   no parte nada. El texto no cambia, solo se reparte: lo de antes del
   1), en su párrafo; cada paso, en su línea. */
function pasosEnLinea(s) {
  s = String(s || '');
  const pos = []; let desde = 0;
  for (let k = 1; k <= 20; k++) {
    const re = new RegExp('(^|\\s)' + k + '\\)\\s', 'g'); re.lastIndex = desde;
    const m = re.exec(s); if (!m) break;
    pos.push({ i: m.index + m[1].length, fin: re.lastIndex }); desde = re.lastIndex;
  }
  if (pos.length < 3) return null;
  return { antes: s.slice(0, pos[0].i).replace(/\s+$/, ''),
           pasos: pos.map((p, j) => s.slice(p.fin, j + 1 < pos.length ? pos[j + 1].i : s.length).trim()) };
}
function listaPasos(items) {
  const ol = el('ol', 'pasos-l');
  items.forEach(t => ol.appendChild(el('li', null, t)));
  return ol;
}
function parrafo(b, clase) {
  const d = pasosEnLinea(b.texto);
  const p = el('p', d ? null : clase);
  if (b.negrita) p.appendChild(el('strong', null, b.negrita));
  p.appendChild(document.createTextNode(d ? d.antes : (b.texto || '')));
  if (!d) return p;
  const caja = el('div', (clase ? clase + ' ' : '') + 'con-pasos');
  if (p.textContent.trim()) caja.appendChild(p);
  caja.appendChild(listaPasos(d.pasos));
  return caja;
}

/* --- Cómo se rellena cada casilla (04-11) ------------------------------
   El catálogo trae pistas en columnas, campos y apartados (`entrada:
   escala | opciones | numero | fecha | lista`). Cambian cómo se pinta,
   no lo que se guarda: el valor sigue siendo el mismo texto que antes
   («4», «sí», «A, levantarme», «04-11-2026», líneas unidas por \n), y el
   Mac lo lee igual. Sin pista, la casilla de siempre; y en lo asignado
   antes de las pistas se deduce del rótulo («(0-5)», «(sí/no)»), como ya
   hacía el registro. Si lo guardado no cabe en el control (texto libre
   donde ahora hay botones), sale la casilla de texto con lo escrito:
   nunca se esconde ni se pierde nada. */
let NUM_ID = 0;
function idNuevo(p) { NUM_ID += 1; return 'hx-' + p + NUM_ID; }
function corto(r) { return String(r || '').replace(/\s*\([^)]*\)\s*$/, ''); }
function pista(c) {
  if (!c) return null;
  const n = (x, d) => (x === undefined || x === null || x === '' || isNaN(+x)) ? d : +x;
  if (c.entrada === 'escala') {
    const min = n(c.min, 0), max = n(c.max, 10), paso = n(c.paso, 1) || 1;
    return (max > min && paso > 0 && (max - min) / paso <= 200) ? { tipo: 'escala', min, max, paso } : null;
  }
  if (c.entrada === 'opciones') {
    return (Array.isArray(c.opciones) && c.opciones.length && c.opciones.length <= 12)
      ? { tipo: 'opciones', opciones: c.opciones.map(String), multiple: !!c.multiple } : null;
  }
  if (['numero', 'fecha', 'hora', 'lista'].includes(c.entrada)) return { tipo: c.entrada };
  if (c.entrada) return null;
  const r = String(c.rotulo || '');
  const m = /\((\d+)\s*[-–]\s*(\d+)\)\s*$/.exec(r);
  if (m && +m[2] > +m[1] && +m[2] - +m[1] <= 10) return { tipo: 'escala', min: +m[1], max: +m[2], paso: 1 };
  if (/\(sí\/no\)\s*$/i.test(r)) return { tipo: 'opciones', opciones: ['sí', 'no'], multiple: false };
  return null;
}
/* 0-5 y 0-10, botones: un número es un toque. Lo que va más allá de 10
   (los porcentajes, 0-100 de 10 en 10), deslizador con el número al
   lado, como pide el catálogo: once botones «0 10 20 … 100» ocupaban dos
   filas en el móvil y se leían como una escala de 0 a 10. */
function sonBotones(p) { return (p.max - p.min) <= 10 && (p.max - p.min) / p.paso <= 10; }
function pasosDe(p) {
  const out = [];
  for (let k = 0; p.min + k * p.paso <= p.max + 1e-9; k++) out.push(String(Math.round((p.min + k * p.paso) * 1000) / 1000));
  return out;
}
function cabe(p, v) {
  v = String(v == null ? '' : v).trim();
  if (!v || !p) return true;
  if (p.tipo === 'escala') {
    const x = Number(v.replace(',', '.'));
    return isFinite(x) && x >= p.min && x <= p.max && (!sonBotones(p) || pasosDe(p).includes(String(x)));
  }
  if (p.tipo === 'opciones') {
    const ops = p.opciones.map(o => o.toLowerCase());
    return (p.multiple ? v.split(/\s*,\s*/) : [v]).every(x => ops.includes(x.toLowerCase()));
  }
  if (p.tipo === 'fecha') return /^\d{2}-\d{2}-\d{4}$/.test(v);
  if (p.tipo === 'hora') return /^\d{1,2}:\d{2}$/.test(v);
  return true;
}
/* Los botones y el deslizador cambian un campo oculto: se avisa con un
   «input» que sube, como si se hubiera escrito, para que el borrador se
   guarde igual que con el teclado. */
function marcaCambio(h) { h.dispatchEvent(new Event('input', { bubbles: true })); }
/* Las líneas de una lista crecen con lo escrito. Al pintar aún no están
   en la página y no tienen alto: se ajustan al montarla, una vez. */
function ajustaAltos(raiz) {
  requestAnimationFrame(() => (raiz || document).querySelectorAll('.lista-h textarea').forEach(t => {
    t.style.height = 'auto'; t.style.height = t.scrollHeight + 'px';
  }));
}
function cajaTexto(clave, id, valor, multilinea, lineas, aria) {
  const c = multilinea ? document.createElement('textarea') : document.createElement('input');
  if (multilinea) c.rows = lineas || 3; else c.type = 'text';
  c.dataset[clave] = id;
  c.value = valor || '';
  c.maxLength = multilinea ? 4000 : 300;
  if (aria) c.setAttribute('aria-label', aria);
  return c;
}

/* Un control con su rótulo. `o`: clave ('campo' o 'col'), id, valor,
   rotulo; `por`, el id de un encabezado que ya lo nombra (un apartado). */
function control(p, o) {
  const v = String(o.valor == null ? '' : o.valor);
  if (p && !cabe(p, v)) p = null;
  const oculto = (val) => { const h = document.createElement('input'); h.type = 'hidden'; h.dataset[o.clave] = o.id; h.value = val; return h; };
  const rotulo = () => { const s = el('span', 'rotulo', o.rotulo); s.id = idNuevo('r'); return s; };
  if (!p || p.tipo === 'numero') {
    const lab = el('label', 'campo-h');
    if (!o.por) lab.appendChild(el('span', 'rotulo', o.rotulo));
    const c = cajaTexto(o.clave, o.id, v, !p && o.multilinea, o.lineas, o.por ? o.rotulo : null);
    if (p) { c.inputMode = 'decimal'; c.maxLength = 40; c.classList.add('corto'); }
    lab.appendChild(c);
    return lab;
  }
  /* `entrada: "hora"` (04-11, preparado: aún no viene en el catálogo).
     El selector de hora ya da «23:40», que es lo que se guarda: no hace
     falta campo oculto. Lo escrito antes a mano («sobre las 11») no cabe
     y sale en su casilla de texto (cabe()). */
  if (p.tipo === 'hora') {
    const lab = el('label', 'campo-h ctl-hora');
    if (!o.por) lab.appendChild(el('span', 'rotulo', o.rotulo));
    const d = document.createElement('input'); d.type = 'time';
    d.dataset[o.clave] = o.id;
    if (o.por) d.setAttribute('aria-label', o.rotulo);
    d.value = v ? v.padStart(5, '0') : '';
    lab.appendChild(d);
    return lab;
  }
  if (p.tipo === 'fecha') {
    const lab = el('label', 'campo-h ctl-fecha');
    if (!o.por) lab.appendChild(el('span', 'rotulo', o.rotulo));
    const h = oculto(v);
    const d = document.createElement('input'); d.type = 'date';
    if (o.por) d.setAttribute('aria-label', o.rotulo);
    d.value = v ? v.split('-').reverse().join('-') : '';
    d.addEventListener('change', () => { h.value = d.value ? d.value.split('-').reverse().join('-') : ''; marcaCambio(h); });
    lab.append(d, h);
    return lab;
  }
  const caja = el('div', 'campo-h ctl-' + (p.tipo === 'lista' ? 'lista' : p.tipo === 'opciones' ? 'opciones' : (sonBotones(p) ? 'escala' : 'deslizador')));
  let nombra = o.por;
  if (!nombra) { const r = rotulo(); caja.appendChild(r); nombra = r.id; }
  const h = oculto(v);
  if (p.tipo === 'escala' && !sonBotones(p)) {
    const fila = el('div', 'deslizador');
    const r = document.createElement('input'); r.type = 'range';
    r.min = String(p.min); r.max = String(p.max); r.step = String(p.paso); r.id = idNuevo('d');
    r.setAttribute('aria-labelledby', nombra);
    /* El número, grande y a la vista. El deslizador ya lo dice al lector
       de pantalla: el `output` no lo repite. */
    const out = el('output', 'valor-num'); out.setAttribute('for', r.id); out.setAttribute('aria-hidden', 'true');
    const quitar = el('button', 'enlace-boton', 'Quitar'); quitar.type = 'button';
    quitar.setAttribute('aria-label', 'Quitar el número de ' + corto(o.rotulo));
    const pon = (val) => {
      h.value = val; caja.classList.toggle('sin-valor', val === ''); quitar.hidden = val === '';
      out.textContent = val === '' ? '—' : val;
      r.value = val === '' ? String(p.min) : val;
      if (val === '') r.setAttribute('aria-valuetext', 'sin marcar'); else r.removeAttribute('aria-valuetext');
    };
    r.addEventListener('input', (ev) => { ev.stopPropagation(); pon(r.value); marcaCambio(h); });
    /* Sin marcar, el pulgar está en el mínimo: pulsar ahí (o Inicio) no
       cambia el valor y no salta «input». Esto marca ese mínimo. */
    const marcaSiVacio = () => { if (h.value === '') { pon(r.value); marcaCambio(h); } };
    r.addEventListener('pointerup', marcaSiVacio);
    r.addEventListener('keyup', (ev) => { if (/^(Arrow|Home|End|Page)/.test(ev.key)) marcaSiVacio(); });
    quitar.addEventListener('click', () => { pon(''); marcaCambio(h); r.focus(); });
    /* Marcas debajo (04-11): una raya por paso, si son veinte o menos, y
       el número en el principio, la mitad y el final. Sin marcas, «60»
       en una barra lisa no se sabía dónde caía. Decorativas: el
       deslizador ya dice su valor y sus extremos al lector de pantalla. */
    const n = Math.round((p.max - p.min) / p.paso);
    const ext = el('div', 'deslizador-ext'); ext.setAttribute('aria-hidden', 'true');
    if (n <= 20) { ext.classList.add('con-rayas'); ext.style.setProperty('--pasos', String(n)); }
    const mitad = p.min + Math.round(n / 2) * p.paso;
    [[p.min, 0], [mitad, (mitad - p.min) / (p.max - p.min)], [p.max, 1]].forEach(([x, t], k) => {
      if (k === 1 && (n < 2 || n % 2)) return;
      const s = el('span', null, String(Math.round(x * 1000) / 1000)); s.style.left = (t * 100) + '%'; ext.appendChild(s);
    });
    const col = el('div', 'deslizador-pista'); col.append(r, ext);
    fila.append(col, out, quitar);
    caja.append(fila, h);
    pon(v.trim() === '' ? '' : String(Number(v.replace(',', '.'))));
    return caja;
  }
  if (p.tipo === 'lista') {
    caja.setAttribute('role', 'group'); caja.setAttribute('aria-labelledby', nombra);
    const nombre = corto(o.rotulo).replace(/^\d+\s*[.·]\s*/, '');
    const ol = el('ol', 'lista-h');
    const junta = () => { h.value = [...ol.querySelectorAll('textarea')].map(t => t.value.replace(/\s+/g, ' ').trim()).filter(Boolean).join('\n'); };
    const renum = () => ol.querySelectorAll('li').forEach((li, i) => {
      li.querySelector('textarea').setAttribute('aria-label', nombre + ', línea ' + (i + 1));
      li.querySelector('button').setAttribute('aria-label', 'Quitar la línea ' + (i + 1));
    });
    const alto = (t) => { if (t.isConnected) { t.style.height = 'auto'; t.style.height = t.scrollHeight + 'px'; } };
    const linea = (texto) => {
      const li = el('li');
      const t = document.createElement('textarea'); t.rows = Math.min(5, Math.max(1, Math.ceil(texto.length / 34))); t.value = texto; t.maxLength = 1000;
      /* Una línea es una cosa: Intro abre la siguiente, y lo pegado con
         saltos se reparte en líneas. */
      t.addEventListener('input', () => {
        if (/\n/.test(t.value)) {
          const trozos = t.value.split(/\n+/);
          t.value = trozos.shift();
          let ant = li;
          trozos.filter(x => x.trim()).forEach(x => { const n = linea(x); ant.after(n); ant = n; });
          renum();
        }
        junta(); alto(t);
      });
      t.addEventListener('keydown', (ev) => {
        if (ev.key === 'Enter' && !ev.shiftKey && !ev.isComposing) {
          ev.preventDefault();
          const n = linea(''); li.after(n); renum(); n.querySelector('textarea').focus();
        } else if (ev.key === 'Backspace' && !t.value && ol.children.length > 1) {
          ev.preventDefault();
          const otra = li.previousElementSibling || li.nextElementSibling;
          li.remove(); renum(); junta(); marcaCambio(h); otra.querySelector('textarea').focus();
        }
      });
      const q = el('button', 'lista-quitar', 'Quitar'); q.type = 'button';
      q.addEventListener('click', () => {
        const otra = li.nextElementSibling || li.previousElementSibling;
        if (ol.children.length > 1) li.remove(); else li.querySelector('textarea').value = '';
        renum(); junta(); marcaCambio(h);
        (otra ? otra.querySelector('textarea') : ol.querySelector('textarea')).focus();
      });
      li.append(t, q);
      return li;
    };
    const lineas = v.split('\n').map(x => x.trim()).filter(Boolean);
    (lineas.length ? lineas : ['']).forEach(x => ol.appendChild(linea(x)));
    renum();
    const mas = el('button', 'enlace-boton lista-mas', '+ Añadir otra'); mas.type = 'button';
    mas.addEventListener('click', () => { const n = linea(''); ol.appendChild(n); renum(); n.querySelector('textarea').focus(); });
    caja.append(ol, mas, h);
    return caja;
  }
  /* Escala corta u opciones: botones grandes, pulsado = aria-pressed. Otra
     pulsación en el mismo lo desmarca. */
  caja.setAttribute('role', 'group'); caja.setAttribute('aria-labelledby', nombra);
  const ops = p.tipo === 'escala' ? pasosDe(p) : p.opciones;
  const multiple = p.tipo === 'opciones' && p.multiple;
  const fila = el('div', 'reg-chips' + (p.tipo === 'escala' ? ' escala' + (ops.length > 6 ? ' muchos' : '') : ''));
  if (p.tipo === 'escala') fila.style.setProperty('--n', String(ops.length));
  const marcados = () => (multiple ? h.value.split(/\s*,\s*/) : [h.value]).filter(Boolean).map(x => x.toLowerCase());
  const pinta = () => fila.querySelectorAll('.reg-chip').forEach(x => x.setAttribute('aria-pressed', String(marcados().includes(x.dataset.op))));
  ops.forEach(op => {
    const bt = el('button', 'reg-chip', op); bt.type = 'button'; bt.dataset.op = op.toLowerCase();
    bt.addEventListener('click', () => {
      const lo = op.toLowerCase();
      if (multiple) { const s = new Set(marcados()); if (s.has(lo)) s.delete(lo); else s.add(lo); h.value = ops.filter(x => s.has(x.toLowerCase())).join(', '); }
      else h.value = h.value.toLowerCase() === lo ? '' : op;
      pinta(); marcaCambio(h);
    });
    fila.appendChild(bt);
  });
  pinta();
  if (multiple) caja.appendChild(el('p', 'apunte ctl-nota', 'Puedes marcar varias.'));
  caja.append(fila, h);
  return caja;
}

/* Iconos sobrios, de trazo, siempre decorativos: el texto de al lado dice
   lo mismo. */
function icono(nombre) {
  const NS = 'http://www.w3.org/2000/svg';
  const s = document.createElementNS(NS, 'svg');
  s.setAttribute('viewBox', '0 0 24 24'); s.setAttribute('class', 'ico');
  s.setAttribute('aria-hidden', 'true'); s.setAttribute('focusable', 'false');
  const D = {
    info: ['M12 21a9 9 0 1 0 0-18 9 9 0 0 0 0 18z', 'M12 11v5', 'M12 7.6v.4'],
    aviso: ['M12 3.5 2.8 19.5h18.4z', 'M12 10v4', 'M12 16.8v.4'],
    libro: ['M5 4.5h11a3 3 0 0 1 3 3v12H8a3 3 0 0 1-3-3z', 'M5 16.5a3 3 0 0 1 3-3h11'],
    acuerdo: ['M12 21a9 9 0 1 0 0-18 9 9 0 0 0 0 18z', 'M8 12.5l2.6 2.6L16.2 9.4'],
  }[nombre] || [];
  D.forEach(d => { const p = document.createElementNS(NS, 'path'); p.setAttribute('d', d); s.appendChild(p); });
  return s;
}
function conIcono(nodo, nombre) { nodo.classList.add('con-ico'); nodo.prepend(icono(nombre)); return nodo; }
/* «1. Mis señales» → el número en su círculo. El espacio queda en el
   texto para que el lector diga «1 Mis señales», no «1Mis». */
function rotuloNumerado(tag, clase, texto, id) {
  const h = el(tag, clase);
  if (id) h.id = id;
  const m = /^(\d+)\s*[.·]\s*(.+)$/.exec(String(texto || ''));
  if (m) { h.classList.add('paso'); h.append(el('span', 'paso-n', m[1]), document.createTextNode(' ' + m[2])); }
  else h.textContent = texto || '';
  return h;
}

/* Una tabla de una ficha como fichas (04-11): una por fila. Una tabla
   con botones o deslizadores, o con cinco columnas o más, no cabe en una
   pantalla: en el móvil se cortaba y en el escritorio quedaban casillas
   de dos dedos. Los id son los de siempre: `{tabla}.{fila}.{columna}`. */
function fichas(b, valores) {
  const env = el('div', 'tabla-h fichas'); env.dataset.tabla = b.id;
  /* El ejemplo, plegado: se abre si hace falta y no empuja las fichas
     media pantalla hacia abajo cada vez. */
  if (b.ejemplo) {
    const e = el('details', 'ficha ejemplo');
    e.appendChild(el('summary', 'ficha-t', 'Ver un ejemplo'));
    const dl = el('dl');
    b.columnas.forEach((c, j) => { if (b.ejemplo[j]) dl.append(el('dt', null, corto(c.rotulo)), el('dd', null, b.ejemplo[j])); });
    e.appendChild(dl); env.appendChild(e);
  }
  /* Las filas libres vacías, menos la primera, se esconden: seis fichas
     en blanco seguidas eran tres pantallas de casillas. Siguen en la
     página (`hidden`), así que lo que se guarda tiene las mismas claves
     de siempre; «+ Añadir otra fila» las va enseñando (ponFilasExtra). */
  const llena = (n) => b.columnas.some(c => String(valores[b.id + '.' + n + '.' + c.id] || '').trim());
  const filas = idsTabla(b);
  const ultimaLlena = filas.reduce((m, x) => (!x.fija && llena(x.n) ? x.n : m), 0);
  let vacias = 1 + ((typeof HERR !== 'undefined' && HERR && HERR.verFilas && HERR.verFilas[b.id]) || 0);
  filas.forEach(({ n, fija }) => {
    const fs = el('fieldset', 'ficha');
    if (!fija && n > ultimaLlena) { if (vacias <= 0) fs.hidden = true; vacias--; }
    /* `fila` en el catálogo («Crisis», «Pico») nombra las filas libres:
       «Crisis 2» dice más que «Fila 2». Sin él, «Fila». */
    const nombre = (fija && fija[0] != null) ? String(fija[0]) : (b.fila ? String(b.fila) : 'Fila') + ' ' + n;
    fs.appendChild(el('legend', null, nombre));
    const dentro = el('div', 'ficha-campos');
    b.columnas.forEach((c, j) => {
      if (fija && fija[j] != null) {
        if (j > 0) { const d = el('div', 'campo-h ficha-fija'); d.append(el('span', 'rotulo', c.rotulo), el('p', null, String(fija[j]))); dentro.appendChild(d); }
        return;
      }
      const id = b.id + '.' + n + '.' + c.id;
      dentro.appendChild(control(pista(c), { clave: 'campo', id, valor: valores[id] || '', rotulo: c.rotulo, multilinea: true, lineas: 2 }));
    });
    fs.appendChild(dentro); env.appendChild(fs);
  });
  return env;
}

/* Cuántos apartados llevan algo (04-11). Solo en lo que tiene tres o
   más: en una ficha de dos casillas, un contador es ruido. */
function ponProgreso(raiz) {
  const secs = [...raiz.querySelectorAll('.seccion-h')].filter(s => s.querySelector('[data-campo]'));
  if (secs.length < 3) return;
  const caja = el('div', 'progreso-h');
  const t = el('p', 'progreso-t'); t.setAttribute('aria-live', 'polite');
  const barra = el('div', 'progreso-barra'); barra.setAttribute('aria-hidden', 'true');
  const i = el('i'); barra.appendChild(i);
  caja.append(t, barra);
  const cuenta = () => {
    let n = 0;
    secs.forEach(s => {
      const lleno = [...s.querySelectorAll('[data-campo]')].some(c => String(c.value || '').trim());
      s.classList.toggle('hecha', lleno);
      if (lleno) n++;
    });
    const txt = 'Llevas ' + n + ' de ' + secs.length + ' apartados';
    if (t.textContent !== txt) t.textContent = txt;
    i.style.width = Math.round(100 * n / secs.length) + '%';
  };
  raiz.addEventListener('input', cuenta);
  cuenta();
  raiz.prepend(caja);
}

/* Un valor ya enviado, para leerlo: el número en su pastilla con el
   tono de la semana y «de 10» al lado; las opciones, en negrita; una
   lista, con viñetas; nada, una raya («sin respuesta» para el lector). */
function valorLeido(p, v) {
  const s = String(v == null ? '' : v).trim();
  if (!s) { const d = el('div', 'valor sin-resp'); d.append(el('span', null, '—'), el('span', 'oculto-visual', 'sin respuesta')); return d; }
  if (p && p.tipo === 'lista') {
    const ul = el('ul', 'valor valor-lista');
    s.split('\n').filter(x => x.trim()).forEach(x => ul.appendChild(el('li', null, x)));
    return ul;
  }
  const t = tonoDe(p, s);
  if (t !== null) {
    const d = el('div', 'valor valor-esc');
    d.append(el('span', 'v-num n' + t, s), el('span', 'de', 'de ' + p.max));
    return d;
  }
  if (p && p.tipo === 'opciones') { const d = el('div', 'valor'); d.appendChild(el('span', 'v-op', s)); return d; }
  return el('div', 'valor leido', s);
}

/* Pinta los bloques. modo 'form' = casillas; modo 'texto' = lo escrito,
   como texto (para leer una copia enviada y para imprimir: ahí van las
   tablas de papel de siempre, sin botones). */
function pintaBloques(def, valores, modo, desactivar) {
  /* modo 'copia' (04-11): lo ya enviado, en pantalla. Como 'texto', pero
     para leer y no para imprimir: los números con su tono y «de 10», lo
     vacío como una raya en vez de una caja en blanco, y fuera las filas
     de tabla que no tienen nada. */
  const copia = modo === 'copia';
  const raiz = el('div', 'herr' + (def.apaisado ? ' apaisado' : '') + (copia ? ' copia' : ''));
  const form = modo === 'form';
  const casilla = (id, rotulo, multilinea, lineas, bloqueada, p) => {
    const v = valores[id] || '';
    if (copia) return valorLeido(p, v);
    if (!form) {
      if (p && p.tipo === 'lista' && v.trim()) {
        const ul = el('ul', 'valor valor-lista');
        v.split('\n').filter(x => x.trim()).forEach(x => ul.appendChild(el('li', null, x)));
        return ul;
      }
      const d = el('div', 'valor' + (multilinea ? ' multi' : ''), v);
      if (multilinea) d.style.minHeight = (1.6 * (lineas || 2)) + 'em';
      return d;
    }
    const c = cajaTexto('campo', id, v, multilinea, lineas, rotulo);
    if (desactivar || bloqueada) c.disabled = true;
    return c;
  };
  const vivo = (p) => form && !desactivar && p;
  /* «Lo que acordamos en sesión» va el primero y destacado: es lo que
     más se lee (tareas para casa, 14-10). */
  const esAcordado = (b) => b.t === 'nota' && /^\s*lo que acordamos/i.test(b.negrita || '');
  /* El nivel de los rótulos (30-10). La pantalla tiene su h1 (el título de
     la herramienta): sin bloques «titulo» (h2), un apartado en h3 salta un
     nivel, y axe lo marca (heading-order). h3 solo debajo de un «titulo». */
  let nivel = 'h2';
  /* Cada apartado (y cada texto con título) abre una sección: lo que
     cuenta el progreso, y lo que se marca como hecho. */
  let destino = raiz;
  const seccion = () => { destino = el('div', 'seccion-h'); raiz.appendChild(destino); };
  const bloques = (def.bloques || []).filter(esAcordado).concat((def.bloques || []).filter(b => !esAcordado(b)));
  bloques.forEach(b => {
    if (esAcordado(b)) {
      raiz.appendChild(conIcono(parrafo(b, 'acordado-h'), 'acuerdo'));
    } else if (b.t === 'campos') {
      const fila = el('div', 'campos-fila');
      b.campos.forEach(k => {
        /* `solo_papel` (04-11): «Nombre», «Semana del», «Fecha» de la
           cabecera de papel. En la cuenta no se enseñan (cada apunte ya
           lleva su fecha y la cuenta sabe quién es); en el PDF, sí. Al
           rellenar va oculto con lo que ya tuviera, para que al Mac le
           siga llegando igual y no se pise; en la copia enviada, nada. */
        if (k.solo_papel === true && (form || copia)) {
          if (form) {
            const h = document.createElement('input'); h.type = 'hidden';
            h.dataset.campo = k.id; h.value = valores[k.id] || '';
            raiz.appendChild(h);
          }
          return;
        }
        const p = pista(k);
        let caja;
        if (vivo(p)) caja = control(p, { clave: 'campo', id: k.id, valor: valores[k.id] || '', rotulo: k.rotulo });
        else {
          caja = el('label', 'campo-h');
          caja.appendChild(el('span', 'rotulo', k.rotulo));
          caja.appendChild(casilla(k.id, k.rotulo, false, 0, false, p));
        }
        const ancho = (p && p.tipo === 'escala') ? Math.max(k.ancho || 6, 14) : (k.ancho || 6);
        caja.style.flex = ancho + ' 1 ' + Math.max(8, ancho * 1.6) + 'rem';
        fila.appendChild(caja);
      });
      if (fila.children.length) destino.appendChild(fila);
    } else if (b.t === 'nota') {
      destino.appendChild(conIcono(parrafo(b, 'nota-h'), 'info'));
    } else if (b.t === 'advertencia') {
      const d = el('div', 'auxilio con-ico'); d.append(icono('aviso'), parrafo(b)); destino.appendChild(d);
    } else if (b.t === 'texto') {
      if (b.titulo) { seccion(); destino.appendChild(rotuloNumerado(nivel, 'apartado-h', b.titulo)); }
      if (b.texto || b.negrita) destino.appendChild(parrafo(b));
    } else if (b.t === 'titulo') {
      const h = el('h2', 'titulo-h' + (b.salto ? ' salto' : ''), b.texto);
      raiz.appendChild(h); nivel = 'h3'; destino = raiz;
      if (b.sub) raiz.appendChild(el('p', 'apunte', b.sub));
    } else if (b.t === 'apartado') {
      seccion();
      const hid = idNuevo('a');
      destino.appendChild(rotuloNumerado(nivel, 'apartado-h', b.titulo, hid));
      if (b.ayuda) destino.appendChild(el('p', 'apunte', b.ayuda));
      if (b.id) {
        const p = pista(b);
        if (vivo(p)) destino.appendChild(control(p, { clave: 'campo', id: b.id, valor: valores[b.id] || '', rotulo: b.titulo, por: hid, multilinea: true, lineas: b.lineas }));
        else destino.appendChild(casilla(b.id, b.titulo, true, b.lineas, false, p));
      }
    } else if (b.t === 'lista') {
      if (b.titulo) destino.appendChild(el(nivel, 'apartado-h', b.titulo));
      /* Una lista que es un orden («Cómo usarla», «Lo primero, siempre…»)
         va con sus números; una que es un montón de cosas (los
         compromisos del plan), con viñetas. `pasos: true | false` en el
         catálogo lo dice; sin él, se deduce del título. */
      const esPasos = b.pasos === true || (b.pasos !== false && /^(c[oó]mo\b|lo primero|pasos?\b|paso a paso)/i.test(String(b.titulo || '').trim()));
      if (esPasos) destino.appendChild(listaPasos(b.items || []));
      else {
        const ul = el('ul', 'lista-l');
        (b.items || []).forEach(t => ul.appendChild(el('li', null, t)));
        destino.appendChild(ul);
      }
    } else if (b.t === 'tabla' || b.t === 'tabla_lectura') {
      const lectura = b.t === 'tabla_lectura';
      if (b.titulo) destino.appendChild(el(nivel, 'apartado-h', b.titulo));
      if (!lectura && form && !desactivar && b.id) {
        const fx = colsFijas(b);
        const entran = b.columnas.filter((c, j) => !fx.includes(j));
        if (entran.length >= 5 || entran.some(c => pista(c))) { destino.appendChild(fichas(b, valores)); return; }
      }
      const envoltura = el('div', 'tabla-h' + (lectura ? ' lectura' : ''));
      if (!lectura && b.id) envoltura.dataset.tabla = b.id;
      const tab = el('table');
      const thead = el('thead'), trh = el('tr');
      const cols = lectura ? b.columnas.map(c => ({ rotulo: c[0], ancho: c[1] })) : b.columnas;
      /* Una cabecera sin rótulo (la columna de los nombres de fila en las
         fichas PU) se queda vacía a la vista, pero el lector de pantalla
         necesita algo que decir al cruzar la celda (axe: empty-table-header). */
      cols.forEach((c, j) => {
        const th = el('th', null, c.rotulo); th.scope = 'col'; th.style.width = (c.ancho || 4) + 'em';
        if (!String(c.rotulo || '').trim()) th.appendChild(el('span', 'oculto-visual', j === 0 ? 'Apartado' : 'Columna ' + (j + 1)));
        trh.appendChild(th);
      });
      thead.appendChild(trh); tab.appendChild(thead);
      const tb = el('tbody');
      if (lectura) {
        (b.filas || []).forEach(f => {
          const tr = el('tr');
          f.forEach((x, j) => { const td = el('td', j === 0 ? 'primera' : null, x); td.dataset.rotulo = cols[j].rotulo; tr.appendChild(td); });
          tb.appendChild(tr);
        });
      } else {
        if (b.ejemplo && !copia) {
          const tr = el('tr', 'ejemplo');
          b.ejemplo.forEach((x, i) => {
            const td = el('td', null, (i === 0 ? 'Ejemplo: ' : '') + x);
            td.dataset.rotulo = b.columnas[i].rotulo; tr.appendChild(td);
          });
          tb.appendChild(tr);
        }
        idsTabla(b).forEach(({ n, fija }) => {
          if (copia && !b.columnas.some((c, j) => !(fija && fija[j] != null) && String(valores[b.id + '.' + n + '.' + c.id] || '').trim())) return;
          const tr = el('tr');
          b.columnas.forEach((c, j) => {
            const td = el('td');
            td.dataset.rotulo = c.rotulo;
            if (fija && fija[j] != null) td.textContent = fija[j];
            /* En una fila fija (un día, una cosa acordada), la casilla dice
               de cuál es: «Qué me llevo» a secas se repite en cada fila. */
            else td.appendChild(casilla(b.id + '.' + n + '.' + c.id,
              c.rotulo + (fija && fija[0] != null && j > 0 ? ' · ' + fija[0] : ''), (b.alto || 0) > 1.2, 2, false, pista(c)));
            tr.appendChild(td);
          });
          tb.appendChild(tr);
        });
      }
      if (copia && !tb.children.length) { destino.appendChild(el('p', 'apunte', 'Nada escrito aquí.')); return; }
      tab.appendChild(tb); envoltura.appendChild(tab); destino.appendChild(envoltura);
    } else if (b.t === 'firma') {
      const fila = el('div', 'firma-h');
      [['paciente', 'Paciente'], ['profesional', 'Psicólogo']].forEach(([w, nombre]) => {
        const col = el('div', 'firma-col');
        col.appendChild(el(nivel, 'apartado-h', nombre));
        [['nombre', 'Nombre'], ['fecha', 'Fecha'], ['firma', 'Firma']].forEach(([q, r]) => {
          const caja = el('label', 'campo-h');
          caja.appendChild(el('span', 'rotulo', r));
          /* Lo del psicólogo no lo rellena el paciente: lo firmo yo. */
          caja.appendChild(casilla('firma.' + q + '.' + w, r + ' (' + nombre + ')', false, 0, w === 'profesional'));
          col.appendChild(caja);
        });
        fila.appendChild(col);
      });
      destino.appendChild(fila);
    } else if (b.t === 'fuente') {
      raiz.appendChild(conIcono(el('p', 'fuente-h', b.texto), 'libro'));
    }
  });
  if (form && !desactivar) ponProgreso(raiz);
  return raiz;
}

function camposDelForm() {
  const out = {};
  if (HERR.modo !== 'registro') (HERR.def.campos || []).forEach(c => { out[c.id] = ''; });
  document.querySelectorAll('#h-cuerpo [data-campo]').forEach(c => { out[c.dataset.campo] = c.value; });
  return out;
}
function claveHerr() { return 'adr.herr.' + HERR.tarea; }

function montaHerramienta(def, valores, soloLeer, etiqueta) {
  $('h-etiqueta').textContent = etiqueta;
  $('h-titulo').textContent = def.titulo;
  $('h-ayuda').hidden = def.ayuda !== 'respiracion-guiada';
  $('h-subtitulo').textContent = def.subtitulo || '';
  document.querySelectorAll('.h-riesgo').forEach(x => { x.hidden = !def.riesgo; });
  const cuerpo = $('h-cuerpo'); cuerpo.innerHTML = '';
  const pintado = pintaBloques(def, valores, soloLeer ? 'copia' : 'form', false);
  if (def.rueda) {
    /* La rueda interactiva; los bloques, como versión en texto debajo.
       `rueda: 'web'` = la asignación no traía los datos: los de rueda.js.
       Si rueda.js no carga, queda el texto desplegado: se lee entera. */
    const zona = el('div', 'rueda-zona'); cuerpo.appendChild(zona);
    const d = el('details', 'rueda-mas'); d.appendChild(el('summary', null, 'La rueda en texto'));
    d.appendChild(pintado);
    if ((def.bloques || []).length) cuerpo.appendChild(d);
    cargaRueda().then(() => {
      const D = typeof def.rueda === 'object' ? def.rueda : window.RUEDA_DATOS;
      if (!D || !D.familias) throw new Error('sin datos');
      montaRueda(zona, D, null);
    }).catch(() => { zona.remove(); d.open = true; });
  } else {
    cuerpo.appendChild(pintado);
    if (!soloLeer) ponAyudaRueda(def, cuerpo);
    /* 10-12: «Ordenar por lo que cuesta», encima de su tabla. */
    if (!soloLeer && def.ordenar) {
      const b = (def.bloques || []).find(x => x.t === 'tabla' && (x.columnas || []).some(c => c.id === def.ordenar));
      const bo = b && botonOrdenar(def, b);
      const ancla = b && (cuerpo.querySelector('[data-tabla="' + b.id + '"]') || cuerpo.querySelector('[data-campo^="' + b.id + '."]'));
      const sitio = ancla && (ancla.closest('.fichas-h, .tabla-h') || ancla.closest('.campo-h') || ancla);
      if (bo && sitio) sitio.parentNode.insertBefore(bo, sitio);
    }
  }
  const lectura = def.tipo === 'lectura';
  $('h-enviar').textContent = 'Enviar';
  /* El PDF imprime los bloques: una rueda sin bloques (solo el resguardo) no tendría nada que imprimir. */
  $('h-pdf').textContent = 'Descargar en PDF'; $('h-pdf').hidden = !!def.rueda && !(def.bloques || []).length; $('h-todo').hidden = true;
  $('h-enviar').hidden = soloLeer || lectura;
  $('h-guardar').hidden = soloLeer || lectura || !HERR || !HERR.tarea;
  $('h-leido').hidden = !(lectura && !soloLeer) || !!def.rueda || (HERR && HERR.modo === 'vivo');
  $('h-estado').textContent = (soloLeer || lectura) ? '' :
    'Puedes rellenarla poco a poco: se guarda sola mientras escribes, cifrada en tu cuenta, y la retomas desde cualquier sitio. Cuando esté completa, «Enviar».';
  $('h-guardado').textContent = '';
  ver('v-herr');
  ajustaAltos(cuerpo);
}

/* `otras`: las copias más antiguas de la misma herramienta (11-11). Se
   abre la más reciente (su nota manda); de las otras se traen sus apuntes
   y, si la reciente aún no tiene nada escrito, lo que escribió en ellas. */
async function abrirHerramienta(id, otras) {
  OTRAS = (otras || []).filter(x => x !== id);
  const r = await api('tarea&id=' + encodeURIComponent(id));
  if (!r.ok || r.j.tipo !== 'herramienta') { await panel(); return; }
  /* Sellada (17-10): la definición viaja cifrada a SU clave. */
  let def = r.j.plantilla;
  const esRueda = ((r.j.plantilla || {}).id || '') === RUEDA_ID;
  if (r.j.cifrado) {
    let abierta = null;
    if (Number(r.j.para_v) === Number(miV)) { try { abierta = abrirDelMac(r.j.cifrado, miPublica, privada); } catch (_) {} }
    /* La rueda es la misma para todo el mundo y está en la web: si su
       sobre no se abre (clave cambiada, sobre roto), se enseña igual con
       el resguardo y los datos públicos, sin esperar a que se reselle. */
    if (!abierta && !esRueda) {
      $('panel-estado').textContent = Number(r.j.para_v) !== Number(miV)
        ? 'Esta tarea se está actualizando tras el cambio de contraseña. En unos minutos la tienes.'
        : 'No se ha podido abrir esta tarea. Te la vuelvo a mandar.';
      return;
    }
    def = abierta || Object.assign({}, def, { bloques: [] });
  }
  /* 30-10: la rueda se pinta por su id. Una asignación cuya definición no
     trae la clave `rueda` (la del 25-10 si salió de un catálogo anterior,
     o una sellada que ya no se abre) solo pintaba el texto. Los datos, los
     de rueda.js: los mismos que /herramientas/rueda-de-las-emociones/. */
  if (esRueda || def.id === RUEDA_ID) def = Object.assign({}, def, { id: RUEDA_ID, tipo: 'lectura', rueda: def.rueda || 'web' });
  /* 29-10: la tarea a medida lleva su propio título (el acordado), que
     es el de la fila; el de la plantilla puede ser el genérico. */
  if (def.id === 'tarea-libre' && r.j.titulo) def = Object.assign({}, def, { titulo: r.j.titulo });
  /* 10-12: pistas nuevas (y las provisionales por id), temporizador y audio. */
  def = completaDef(def);
  paraTemporizador();
  ponAudio(def);
  /* 17-10: lo que vive (un documento que se edita siempre, un registro). */
  if (r.j.modo === 'vivo' || r.j.modo === 'registro') { await abrirViva(r, def); return; }
  HERR = { tarea: r.j.id, def, soloLeer: false, modo: 'una' };
  UNA_ID.set(r.j.id, def.id);
  /* Lo guardado a medias: lo más reciente entre lo escrito en esta página
     (en memoria) y lo guardado en la cuenta (sellado a su clave). */
  let local = null, remoto = null;
  local = leeLocal(claveHerr());
  if (r.j.borrador && Number(r.j.borrador_v) === Number(miV)) {
    try { remoto = abrirDelMac(r.j.borrador, miPublica, privada); } catch (_) {}
  }
  const campos = (x) => x ? (x.campos || x) : null;
  const cuando = (x) => (x && x.guardado) || '';
  const elegido = (remoto && (!local || cuando(remoto) > cuando(local))) ? remoto : local;
  montaUna(campos(elegido) || {});
  /* 19-12: lo que ya tenía guardado a medias y el Mac aún no ha visto, una vez. */
  if (remoto && r.j.borrador_al_mac === false && conAlgo(campos(remoto))) {
    const x = { campos: campos(remoto), guardado: remoto.guardado || new Date().toISOString() };
    guardaBorrador(r.j.id, x).catch(() => {});
  }
}

/* 10-12: la de una vez también lleva «+ Añadir otra fila». Sin él, una
   tabla en fichas (la escalera: diez peldaños) solo enseñaba el primero. */
function montaUna(valores) {
  montaHerramienta(HERR.def, valores, false, 'Herramienta');
  ponFilasExtra($('h-cuerpo'), HERR.def, montaUna);
}

async function abrirCopia(id) {
  const r = await api('abrir&id=' + encodeURIComponent(id));
  if (!r.ok || !r.j.cifrado) return;
  let d;
  try { d = abrirDelMac(r.j.cifrado, miPublica, privada); } catch (_) { return; }
  HERR = { tarea: null, def: d.def, soloLeer: true, valores: d.campos || {} };
  montaHerramienta(d.def, d.campos || {}, true,
    'Enviada el ' + fecha(d.completado_en));
}

/* --- Que no se pierda lo escrito (04-11; 11-11, noche) ---------------------
   · De una vez: en cada cambio, a la memoria de esta página; y a los pocos
     segundos, sellado a SU clave, a la cuenta (guardar_borrador), sin
     pulsar nada. Así sigue al salir y volver, y desde otro móvil. Como
     mucho una subida cada 45 s (80 por hora): el portal frena los
     borradores a 120 por hora, y así siempre le queda margen a «Guardar
     y seguir otro día».
   · Vivo: a la memoria en cada cambio. A la cuenta va al pulsar
     «Guardar», porque guardar ahí es mandarle a Adrián una versión, y
     una versión por tecla no le sirve a nadie.
   · Registro: el apunte que se está escribiendo y «Lo demás de la
     ficha», a la memoria; el apunte llega a la cuenta al guardarlo.
   11-11, noche (Adrián): nada de esto se guarda ya en el navegador
   (localStorage). Al salir hay que volver a poner la contraseña, así que
   lo guardado en el dispositivo no se podía usar sin ella y solo se
   quedaba ahí, en un móvil que puede ser compartido. Lo escrito a medias
   vive en MEMORIA mientras la página está abierta; al cerrarla o salir,
   se pierde lo que no se guardó en la cuenta. */
const MEMORIA = new Map();
/* Lo que dejaron en el navegador las versiones anteriores, fuera al cargar. */
try { Object.keys(localStorage).filter(k => /^adr\.(parcial|herr)\./.test(k)).forEach(k => localStorage.removeItem(k)); } catch (_) {}
const SUBIDA = { pendiente: null, reloj: null, ultima: 0 };
function horaCorta() { return new Date().toLocaleTimeString('es-ES', { hour: '2-digit', minute: '2-digit', timeZone: 'Europe/Madrid' }); }
function avisoGuardado(t) { const x = t + ' · ' + horaCorta(); if ($('h-guardado').textContent !== x) $('h-guardado').textContent = x; }
function leeLocal(k) { try { return JSON.parse(MEMORIA.get(k) || 'null'); } catch (_) { return null; } }
function ponLocal(k, x) { MEMORIA.set(k, JSON.stringify(x)); return true; }
function borraLocal(k) { MEMORIA.delete(k); }
function programaSubida(tarea, x) {
  /* Lo que se sube es lo de ESTE momento y a ESTA tarea: si cuando salta
     el reloj ya está en otra herramienta, no se mezcla. */
  SUBIDA.pendiente = { tarea, x };
  clearTimeout(SUBIDA.reloj);
  SUBIDA.reloj = setTimeout(subeBorrador, Math.max(6000, 45000 - (Date.now() - SUBIDA.ultima)));
}
function cancelaSubida() { clearTimeout(SUBIDA.reloj); SUBIDA.pendiente = null; }
/* 19-12 (nota de Offline del 17-12, decisión de Adrián): en una herramienta
   de una vez, cada vez que se guarda en su cuenta va también una copia
   sellada a la clave del Mac, para que Adrián vea lo que lleva escrito antes
   de que lo envíe. No la entrega ni avisa a nadie. Solo si ha cambiado
   desde la última copia (en esta visita) y si hay algo escrito. */
const AL_MAC = new Map(), UNA_ID = new Map();
function conAlgo(v) {
  if (v === null || v === undefined || v === false) return false;
  if (typeof v === 'object') return Object.values(v).some(conAlgo);
  return String(v).trim() !== '';
}
async function guardaBorrador(tarea, x) {
  const cuerpo = { id: tarea, cifrado: sellarHaciaElMac(x, miPublica) };
  const huella = JSON.stringify(x.campos || {});
  if (UNA_ID.has(tarea) && macPublica && conAlgo(x.campos) && AL_MAC.get(tarea) !== huella) {
    cuerpo.mac = sellarHaciaElMac({ herramienta: UNA_ID.get(tarea), modo: 'vivo', parte: 'documento', borrador: true,
                                    campos: x.campos || {}, tarea, origen: 'cuenta', cod_web: miCod,
                                    completado_en: ahoraLocal() }, macPublica);
  }
  const r = await api('guardar_borrador', cuerpo);
  if (r.ok && cuerpo.mac) AL_MAC.set(tarea, huella);
  return r;
}
async function subeBorrador() {
  const p = SUBIDA.pendiente;
  clearTimeout(SUBIDA.reloj); SUBIDA.pendiente = null;
  if (!p || !miPublica) return;
  SUBIDA.ultima = Date.now();
  const r = await guardaBorrador(p.tarea, p.x);
  if (HERR && HERR.tarea === p.tarea && !HERR.soloLeer) {
    if (r.ok) avisoGuardado('Guardado en tu cuenta');
    else if (r.j.error === 'despacio') programaSubida(p.tarea, p.x);
  }
}
document.addEventListener('visibilitychange', () => { if (document.hidden && SUBIDA.pendiente) subeBorrador(); });
$('h-cuerpo').addEventListener('input', (ev) => {
  if (!HERR || HERR.soloLeer || !HERR.tarea) return;
  if (HERR.modo === 'registro' && !HERR.sinTabla) { guardaLocalRegistro(ev.target); return; }
  const x = { campos: camposDelForm(), guardado: new Date().toISOString() };
  const ok = ponLocal(claveHerr(), x);
  if (HERR.modo === 'vivo' || HERR.sinTabla) { if (ok) avisoGuardado('Sin guardar todavía: pulsa «Guardar» para que llegue a tu cuenta'); return; }
  if (ok) avisoGuardado('Se guarda en tu cuenta en unos segundos');
  programaSubida(HERR.tarea, x);
});
$('h-guardar').addEventListener('click', async () => {
  if (!HERR || HERR.soloLeer || !HERR.tarea) return;
  cancelaSubida();
  $('h-guardar').disabled = true;
  try {
    const x = { campos: camposDelForm(), guardado: new Date().toISOString() };
    ponLocal(claveHerr(), x);
    const r = await guardaBorrador(HERR.tarea, x);
    if (!r.ok) { $('h-estado').textContent = 'No se ha podido guardar en tu cuenta. Lo escrito sigue aquí mientras no cierres esta página: inténtalo otra vez.'; return; }
    await panel();
    $('panel-estado').textContent = 'Guardada. La retomas cuando quieras desde «Tareas».';
  } finally { $('h-guardar').disabled = false; }
});

$('h-form').addEventListener('submit', async (ev) => {
  ev.preventDefault();
  if (!HERR || HERR.soloLeer || HERR.leyendo || (HERR.modo === 'registro' && !HERR.sinTabla)) return;
  $('h-enviar').disabled = true;
  /* Un registro sin tabla (Examinar un pensamiento, la flecha
     descendente) se pinta y se guarda como un documento vivo. Antes del
     04-11 este botón no hacía nada en ellos: se salía aquí arriba. */
  if (HERR.modo === 'vivo' || HERR.sinTabla) {
    try {
      const x = await guardarVivo();
      if (!x) { $('h-estado').textContent = 'No se ha podido guardar. Inténtalo otra vez.'; return; }
      if (HERR.def.id === 'plan-seguridad' && planEscrito(x.campos)) montaPlan(x.campos, x.guardado);
      else montaVivo(x.campos, x.guardado);
      $('h-estado').textContent = '✓ Guardado. Puedes volver a cambiarlo cuando quieras.';
    } finally { $('h-enviar').disabled = false; }
    return;
  }
  cancelaSubida();
  try {
    const campos = camposDelForm();
    const momento = ahoraLocal();
    /* El sobre, exactamente con la forma acordada con el sistema
       clínico: sin `instrumento` ni `respuestas`. */
    const sobre = conBiblioteca({ herramienta: HERR.def.id, tarea: HERR.tarea, campos, completado_en: momento,
                    origen: 'cuenta', cod_web: miCod });
    const cifrado = sellarHaciaElMac(sobre, macPublica);
    const copia = sellarHaciaElMac({ def: HERR.def, campos, completado_en: momento }, miPublica);
    const r = await api('entregar', { id: HERR.tarea, cifrado, copia });
    if (!r.ok) { $('h-estado').textContent = 'No se ha podido enviar. Inténtalo otra vez.'; return; }
    borraLocal(claveHerr());
    const def = HERR.def;
    HERR = { tarea: null, def, soloLeer: true, valores: campos };
    montaHerramienta(def, campos, true, 'Enviada');
    $('h-estado').textContent = 'Enviada. Te queda una copia en «Mis herramientas». ' +
      'Si quieres tenerla también en papel o en el móvil, descárgala en PDF.';
  } finally {
    $('h-enviar').disabled = false;
  }
});

$('h-leido').addEventListener('click', async () => {
  if (!HERR || !HERR.tarea) return;
  await api('hecho', { id: HERR.tarea });
  await panel();
});

/* PDF: se imprime una copia estática con lo escrito, y el navegador la
   guarda como PDF («Guardar como PDF» en el diálogo de imprimir). Sin
   librerías de fuera, que esta página no carga ninguna. */
$('h-pdf').addEventListener('click', () => {
  if (!HERR) return;
  /* Un registro sin tabla (Examinar un pensamiento, la flecha
     descendente) se rellena como un documento vivo y se imprime como él:
     por el camino de las semanas no hay semana que imprimir, y fallaba
     (HERR.entradas no existe) sin que saliera nada. */
  if (HERR.modo === 'registro' && !HERR.sinTabla) { imprimeHojas([hojaSemana(lunesDe(hoyISO()))]); return; }
  const valores = HERR.soloLeer || HERR.leyendo ? (HERR.valores || {}) : camposDelForm();
  const cont = $('h-imprimir'); cont.innerHTML = '';
  /* Hijo directo de <body>, para que al imprimir se pueda esconder todo
     lo demás sin esconderla a ella. */
  if (cont.parentNode !== document.body) document.body.appendChild(cont);
  cont.appendChild(el('h1', null, HERR.def.titulo));
  if (HERR.def.subtitulo) cont.appendChild(el('p', 'apunte', HERR.def.subtitulo));
  if (HERR.def.riesgo) {
    const a = el('div', 'auxilio');
    a.appendChild(el('p', null, 'Si no puedes mantenerte a salvo: 024 (24 horas, gratuito) o 112. Fuera de España, al 112.'));
    cont.appendChild(a);
  }
  cont.appendChild(pintaBloques(HERR.def, valores, 'texto', true));
  let estilo = document.getElementById('h-pagina');
  if (!estilo) { estilo = document.createElement('style'); estilo.id = 'h-pagina'; document.head.appendChild(estilo); }
  estilo.textContent = '@page { size: A4 ' + (HERR.def.apaisado ? 'landscape' : 'portrait') + '; margin: 14mm; }';
  window.print();
});


/* =====================================================================
   Herramientas que viven (17-10, tarde)
   ---------------------------------------------------------------------
   · VIVO («Siempre a mano»): un documento que se edita siempre (el plan
     de seguridad). Guardar es enviar: lo que tiene ahora queda sellado a
     SU clave y cada versión llega sellada al Mac. Las tablas crecen
     («+ Añadir otra fila»: una persona más a la que llamar).
   · REGISTRO: entradas sueltas, una por día (la tarjeta diaria) o una
     por vez que pasa algo (el autorregistro). La tabla de la ficha de
     papel se convierte en un formulario corto; lo anterior se pliega por
     semanas; y el PDF de una semana es la ficha de papel rellena.
   ===================================================================== */
const DIAS_L = ['lunes', 'martes', 'miércoles', 'jueves', 'viernes', 'sábado', 'domingo'];
const CABECERA = ['nombre', 'semana', 'fecha'];

function hoyISO() { return new Date().toLocaleDateString('sv', { timeZone: 'Europe/Madrid' }); }
function deISO(s) { const [y, m, d] = String(s).slice(0, 10).split('-').map(Number); return new Date(y, m - 1, d, 12); }
function aISO(d) { return d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0') + '-' + String(d.getDate()).padStart(2, '0'); }
function sumaDias(s, n) { const d = deISO(s); d.setDate(d.getDate() + n); return aISO(d); }
function diaSemana(s) { return (deISO(s).getDay() + 6) % 7; }          // 0 = lunes
function lunesDe(s) { return sumaDias(s, -diaSemana(s)); }
function diaLargo(s) {
  const d = deISO(s);
  const t = DIAS_L[diaSemana(s)] + ' ' + d.getDate() + ' de ' + d.toLocaleDateString('es-ES', { month: 'long' });
  return s === hoyISO() ? 'Hoy, ' + t : (s === sumaDias(hoyISO(), -1) ? 'Ayer, ' + t : t.charAt(0).toUpperCase() + t.slice(1));
}
function uidNuevo() { const a = new Uint8Array(12); crypto.getRandomValues(a); return Array.from(a, b => b.toString(16).padStart(2, '0')).join(''); }
/* --- La rueda de las emociones (25-10) -------------------------------- */
const RUEDA_ID = 'rueda-emociones';
let RUEDA_CARGA = null;
function cargaRueda() {
  if (window.RUEDA_DATOS) return Promise.resolve();
  if (!RUEDA_CARGA) RUEDA_CARGA = new Promise((ok, mal) => {
    /* Relativa a propósito: el portal vive en la raíz de cuenta. (con o
       sin barra final la página es «/»), igual que portal.css y cripto.js.
       Un fallo de carga se puede reintentar: no se queda la promesa rota. */
    const sc = document.createElement('script'); sc.src = 'rueda.js?v=3'; sc.onload = ok;
    sc.onerror = () => { RUEDA_CARGA = null; sc.remove(); mal(new Error('rueda.js')); };
    document.head.appendChild(sc);
  });
  return RUEDA_CARGA;
}
/* La rueda con su ficha. `usar(palabra)`, si viene, pone el botón «Usar». */
function montaRueda(cont, D, usar) {
  cont.innerHTML = '';
  const caja = el('div', 'rueda-caja');
  const svg = document.createElementNS('http://www.w3.org/2000/svg', 'svg');
  svg.setAttribute('class', 'rueda'); svg.setAttribute('role', 'group');
  svg.setAttribute('aria-label', 'Rueda de las emociones: ocho familias en el centro y, hacia fuera, sus palabras de suave a intensa');
  caja.appendChild(svg); cont.appendChild(caja);
  cont.appendChild(el('p', 'apunte rueda-ley', 'En el centro, la familia. Hacia fuera, cada vez más intensa. Con teclado: Tab para entrar en la rueda y flechas para moverte por ella.'));
  const fams = el('ul', 'rueda-familias'); fams.setAttribute('aria-label', 'Las ocho familias'); cont.appendChild(fams);
  const ficha = el('section', 'caja rueda-ficha'); ficha.setAttribute('aria-live', 'polite');
  /* En la pantalla de la herramienta va debajo del h1; en el diálogo,
     debajo de su h2. Un nivel más en cada sitio (heading-order). */
  const hN = cont.closest('dialog') ? 'h3' : 'h2';
  ficha.appendChild(el(hN, null, 'Elige una emoción'));
  ficha.appendChild(el('p', 'nivel', 'Empieza por la familia que más se parece a lo que sientes.'));
  cont.appendChild(ficha);
  const muestra = (f, pal, k, desdeRueda) => {
    ficha.style.setProperty('--fam', f.color);
    ficha.innerHTML = '';
    const h = el(hN, null, pal ? pal.palabra : f.nombre); h.tabIndex = -1; ficha.appendChild(h);
    ficha.appendChild(el('p', 'nivel', pal ? f.nombre + ' · intensidad ' + D.niveles[k] : 'Familia de emociones'));
    const dl = el('dl');
    const fila = (a, b) => { dl.appendChild(el('dt', null, a)); dl.appendChild(el('dd', null, b)); };
    if (pal) fila('Qué es', pal.que_es);
    fila('Te avisa de', f.avisa); fila('En el cuerpo', f.cuerpo); fila('Te empuja a', f.impulso);
    ficha.appendChild(dl);
    if (pal && usar) ficha.appendChild(boton('Usar «' + pal.palabra + '»', '', () => usar(pal.palabra)));
    const w = el('div', 'rueda-palabras');
    f.niveles.forEach((nv, j) => {
      w.appendChild(el('p', null, (j === 0 ? 'Palabras de esta familia · ' : '') + D.niveles[j]));
      const ul = el('ul');
      nv.forEach(p => {
        const b = el('button', null, p.palabra); b.type = 'button';
        if (pal && p.palabra === pal.palabra) b.setAttribute('aria-current', 'true');
        b.addEventListener('click', () => { muestra(f, p, j); ficha.querySelector(hN).focus(); });
        const l = el('li'); l.appendChild(b); ul.appendChild(l);
      });
      w.appendChild(ul);
    });
    ficha.appendChild(w);
    /* Desde la rueda, bajar a la explicación si no se ve entera. */
    if (desdeRueda) {
      const r = ficha.getBoundingClientRect();
      if (r.top < 60 || r.bottom > innerHeight) ficha.scrollIntoView({ behavior: matchMedia('(prefers-reduced-motion: reduce)').matches ? 'auto' : 'smooth', block: 'start' });
    }
  };
  window.pintaRueda(svg, D, muestra);
  D.familias.forEach(f => {
    const b = el('button', null, f.nombre); b.type = 'button'; b.style.setProperty('--fam', f.color);
    b.setAttribute('aria-pressed', 'false');
    b.addEventListener('click', () => {
      fams.querySelectorAll('button').forEach(x => x.setAttribute('aria-pressed', String(x === b)));
      muestra(f, null, null, true);
    });
    const l = el('li'); l.appendChild(b); fams.appendChild(l);
  });
  const mas = (titulo, lista) => {
    const d = el('details', 'rueda-mas'); d.appendChild(el('summary', null, titulo));
    const ul = el('ul');
    lista.forEach(x => { const li = el('li'); if (x.palabra) { li.appendChild(el('strong', null, x.palabra)); li.append(': ' + x.que_es); } else li.textContent = x; ul.appendChild(li); });
    d.appendChild(ul); cont.appendChild(d);
  };
  mas('Cómo usarla', D.como_usarla || []);
  mas('Mezclas frecuentes', D.mezclas || []);
  mas('Palabras que parecen emociones pero son otra cosa', D.no_son_emociones || []);
}
/* La rueda en un diálogo, desde una casilla. */
async function abreRuedaPara(campo) {
  try { await cargaRueda(); } catch (_) { return; }
  const dlg = $('rueda-dialogo');
  montaRueda($('rd-cuerpo'), window.RUEDA_DATOS, (palabra) => {
    const v = campo.value.replace(/\s+$/, '');
    campo.value = (v ? v.replace(/,$/, '') + ', ' : '') + palabra + ' ';
    campo.dispatchEvent(new Event('input', { bubbles: true }));
    dlg.close();
    campo.focus();
    try { campo.setSelectionRange(campo.value.length, campo.value.length); } catch (_) {}
  });
  dlg.showModal();
}
$('rd-cerrar').addEventListener('click', () => $('rueda-dialogo').close());

/* --- Respirar conmigo (04-11) -------------------------------------------
   El mismo guion que herramientas/respiracion/ de la web (dos modos y el
   5-4-3-2-1), metido en un diálogo. Al cerrarlo se para y el foco vuelve
   al botón que lo abrió. */
(function () {
  const dlg = $('respira-dialogo');
  const MODOS = {
    lenta: [['Toma aire', 4, 1], ['Suéltalo despacio', 6, 0.45]],
    suspiro: [['Toma aire por la nariz', 2, 0.85], ['Un poco más', 1, 1], ['Suéltalo largo, por la boca', 6, 0.45]],
  };
  let modo = 'lenta', reloj = null, fin = 0;
  const circ = dlg.querySelector('.respira-circulo'), fase = dlg.querySelector('.respira-fase'),
        cuenta = dlg.querySelector('.respira-cuenta'), boton = $('rs-boton');
  function para() {
    clearTimeout(reloj); reloj = null;
    circ.style.transitionDuration = '1s';
    circ.style.setProperty('--escala', '.45');
    fase.textContent = 'Cuando quieras';
    cuenta.textContent = 'Dos minutos bastan para empezar.';
    boton.textContent = 'Empezar';
  }
  function empieza() {
    fin = Date.now() + 120000; boton.textContent = 'Parar';
    let i = 0;
    (function paso() {
      const ps = MODOS[modo], p = ps[i % ps.length];
      circ.style.transitionDuration = p[1] + 's';
      circ.style.setProperty('--escala', String(p[2]));
      fase.textContent = p[0];
      const quedan = Math.max(0, Math.round((fin - Date.now()) / 1000));
      cuenta.textContent = quedan > 0 ? 'Quedan ' + Math.floor(quedan / 60) + ':' + String(quedan % 60).padStart(2, '0') : 'Ya está. Puedes seguir si quieres.';
      i++;
      if (Date.now() >= fin && i % ps.length === 0) { para(); fase.textContent = 'Bien hecho'; cuenta.textContent = 'Fíjate en cómo está el cuerpo ahora, sin juzgarlo.'; return; }
      reloj = setTimeout(paso, p[1] * 1000);
    })();
  }
  dlg.querySelectorAll('[data-modo]').forEach(b => b.addEventListener('click', () => {
    modo = b.dataset.modo;
    dlg.querySelectorAll('[data-modo]').forEach(x => x.setAttribute('aria-pressed', String(x === b)));
    if (reloj) { para(); empieza(); }
  }));
  boton.addEventListener('click', () => { if (reloj) para(); else empieza(); });
  const PASOS = [
    ['5', 'Cinco cosas que ves', 'Nómbralas en voz baja, con detalle: «una taza azul con el asa rota».'],
    ['4', 'Cuatro cosas que puedes tocar', 'Tócalas de verdad: la tela del pantalón, el borde de la mesa, el suelo bajo los pies.'],
    ['3', 'Tres cosas que oyes', 'Las de cerca y las de lejos: un coche, la nevera, tu propia respiración.'],
    ['2', 'Dos cosas que hueles', 'Si no hueles nada, acércate algo: la manga, el café, el jabón de las manos.'],
    ['1', 'Una cosa que saboreas', 'O un sorbo de agua, despacio. Y ahora mira cómo estás.'],
  ];
  let k = 0;
  const anc = $('anclaje'), n = anc.querySelector('.an-n'), t = anc.querySelector('.an-t'), d = anc.querySelector('.an-d');
  const ant = anc.querySelector('[data-a=ant]'), sig = anc.querySelector('[data-a=sig]');
  function pinta() {
    n.textContent = PASOS[k][0]; t.textContent = PASOS[k][1]; d.textContent = PASOS[k][2];
    ant.disabled = k === 0; sig.textContent = k === PASOS.length - 1 ? 'Volver a empezar' : 'Siguiente';
  }
  ant.addEventListener('click', () => { if (k > 0) { k--; pinta(); } });
  sig.addEventListener('click', () => { k = k === PASOS.length - 1 ? 0 : k + 1; pinta(); t.focus(); });
  let desde = null;
  $('b-respira').addEventListener('click', () => { desde = document.activeElement; k = 0; pinta(); para(); dlg.showModal(); });
  $('rs-cerrar').addEventListener('click', () => dlg.close());
  dlg.addEventListener('click', (ev) => { if (ev.target === dlg) dlg.close(); });
  dlg.addEventListener('close', () => { para(); if (desde && desde.focus) desde.focus(); });
  pinta(); para();
})();
$('rueda-dialogo').addEventListener('click', (ev) => { if (ev.target === $('rueda-dialogo')) $('rueda-dialogo').close(); });
/* Junto a cada casilla con «ayuda: rueda-emociones» (o «ayuda_campo» en
   un apartado), un botón que abre la rueda. Vale para cualquier
   herramienta, tenga o no la rueda asignada. */
function ponAyudaRueda(def, raiz) {
  const ids = new Set(), cols = new Set();
  (def.bloques || []).forEach(b => {
    (b.campos || []).forEach(c => { if (c && c.ayuda === 'rueda-emociones') ids.add(c.id); });
    (b.columnas || []).forEach(c => { if (c && c.ayuda === 'rueda-emociones') cols.add(c.id); });
    if (b.t === 'apartado' && b.ayuda_campo === 'rueda-emociones' && b.id) ids.add(b.id);
  });
  if (!ids.size && !cols.size) return;
  raiz.querySelectorAll('input[data-campo], textarea[data-campo], input[data-col], textarea[data-col]').forEach(c => {
    if (c.type === 'hidden' || c.disabled) return;
    const k = c.dataset.campo || '';
    const col = c.dataset.col || (k.split('.').length === 3 ? k.split('.')[2] : null);
    if (!(ids.has(k) || (col && cols.has(col)))) return;
    const b = el('button', 'rueda-ayuda', 'Rueda de las emociones'); b.type = 'button';
    b.setAttribute('aria-label', 'Abrir la rueda de las emociones para esta casilla');
    b.addEventListener('click', (ev) => { ev.preventDefault(); abreRuedaPara(c); });
    c.insertAdjacentElement('afterend', b);
  });
}

function boton(texto, clase, accion) {
  const b = document.createElement('button');
  b.type = 'button'; b.className = clase === 'enlace-boton' ? 'enlace-boton' : ('boton' + (clase ? ' ' + clase : ''));
  b.textContent = texto; b.addEventListener('click', accion);
  return b;
}
function esAcordadoB(b) { return b.t === 'nota' && /^\s*lo que acordamos/i.test(b.negrita || ''); }
function esCabecera(b) { return b.t === 'campos' && (b.campos || []).every(k => CABECERA.includes(k.id) || k.solo_papel === true); }
/* Lo que se rellena en la cuenta: sin los campos solo de papel. */
function tieneCamposCuenta(bloques) {
  return bloques.some(b => b.t === 'campos' ? (b.campos || []).some(k => k.solo_papel !== true) : tieneCampos([b]));
}
function tieneCampos(bloques) { return bloques.some(b => b.t === 'campos' || (b.t === 'apartado' && b.id) || b.t === 'tabla' || b.t === 'firma'); }
function tablaPrincipal(def) { return (def.bloques || []).find(b => b.t === 'tabla') || null; }
function colsFijas(b) {
  const f = b.fijas || [];
  if (!f.length) return [];
  return b.columnas.map((c, j) => j).filter(j => f.every(r => r && r[j] != null && r[j] !== ''));
}
function colsEntrada(b) { const fx = colsFijas(b); return b.columnas.filter((c, j) => !fx.includes(j)); }
function esDiario(b) { return !!b && (b.fijas || []).length === 7; }

/* Más filas en las tablas si lo guardado tiene más. */
function ampliaDef(def, valores) {
  const d = JSON.parse(JSON.stringify(def));
  (d.bloques || []).forEach(b => {
    if (b.t !== 'tabla') return;
    const pre = b.id + '.'; let max = 0;
    Object.keys(valores || {}).forEach(k => {
      if (k.startsWith(pre) && valores[k]) { const n = parseInt(k.slice(pre.length), 10); if (n > max) max = n; }
    });
    b.filas = Math.max(b.filas || 0, max - (b.fijas || []).length);
  });
  return d;
}

/* «+ Añadir otra fila» debajo de cada tabla rellenable. */
function ponFilasExtra(raiz, defDeTablas, rehacer) {
  raiz.querySelectorAll('.tabla-h[data-tabla]').forEach(t => {
    const b = (defDeTablas.bloques || []).find(x => x.t === 'tabla' && x.id === t.dataset.tabla);
    if (!b) return;
    const bt = boton('+ Añadir otra fila', 'enlace-boton', () => {
      /* Primero, las fichas vacías que ya estaban (escondidas). */
      HERR.verFilas = HERR.verFilas || {};
      HERR.verFilas[b.id] = (HERR.verFilas[b.id] || 0) + 1;
      const oculta = t.querySelector('.ficha[hidden]');
      if (oculta) {
        oculta.hidden = false;
        const c = oculta.querySelector('textarea, input:not([type=hidden]), button');
        if (c) c.focus();
        return;
      }
      const v = camposDelForm(); const y = window.scrollY;
      b.filas = (b.filas || 0) + 1;
      rehacer(v);
      window.scrollTo(0, y);
    });
    bt.classList.add('mas-fila');
    t.after(bt);
  });
}

/* La copia que mandó antes del 17-10 (cuando se enviaba una vez): de ahí
   sale lo que ya tenía escrito, para que no empiece de cero. */
async function copiaAntigua(titulo) {
  const d = (DOCS || []).find(x => x.clase === 'herramienta' && x.titulo === titulo && Number(x.para_v) === Number(miV));
  if (!d) return null;
  const r = await api('abrir&id=' + encodeURIComponent(d.id));
  if (!r.ok || !r.j.cifrado) return null;
  try { const c = abrirDelMac(r.j.cifrado, miPublica, privada); return { campos: c.campos || {}, guardado: c.completado_en || '' }; }
  catch (_) { return null; }
}

async function abrirViva(r, def) {
  HERR = { tarea: r.j.id, def, soloLeer: false, modo: r.j.modo, recordar: (HERR_FILAS[r.j.id] || {}).recordar || null,
           otras: OTRAS.slice() };
  let guardado = null;
  if (r.j.borrador) {
    if (Number(r.j.borrador_v) !== Number(miV)) {
      $('panel-estado').textContent = 'Esta herramienta se está actualizando tras el cambio de contraseña. En unos minutos la tienes, con todo lo que habías escrito.';
      HERR = null; return;
    }
    try { guardado = abrirDelMac(r.j.borrador, miPublica, privada); } catch (_) {}
  }
  if (!guardado && r.j.empezada === false) guardado = null;
  /* Repetida: lo escrito en la copia anterior, si en ésta aún no hay nada. */
  for (const o of HERR.otras) {
    if (guardado) break;
    const x = await api('tarea&id=' + encodeURIComponent(o));
    if (x.ok && x.j.borrador && Number(x.j.borrador_v) === Number(miV)) {
      try { guardado = abrirDelMac(x.j.borrador, miPublica, privada); } catch (_) {}
    }
  }
  if (!guardado) guardado = await copiaAntigua(r.j.titulo);
  let valores = (guardado && (guardado.campos || {})) || {};
  if (def.tipo === 'lectura') {
    /* Para consultar (la rueda): sin guardar ni enviar nada. */
    montaHerramienta(def, {}, false, 'Siempre a mano');
    $('h-estado').textContent = '';
    return;
  }
  if (HERR.modo === 'vivo') {
    const local = leeLocal(claveHerr());
    const deLocal = !!(local && (!guardado || (local.guardado || '') > (guardado.guardado || '')));
    if (deLocal) valores = local.campos || {};
    if (def.id === 'plan-seguridad' && !deLocal && planEscrito(valores)) montaPlan(valores, r.j.actualizado);
    else montaVivo(valores, r.j.actualizado);
  } else {
    HERR.resto = valores;
    HERR.restoGuardado = (guardado && guardado.guardado) || '';
    HERR.actualizado = r.j.actualizado || null;
    await montaRegistro();
  }
}

/* --- El plan de seguridad, para leer (29-12, auditoría) ------------------
   Ya escrito, se abre para USARLO: los pasos en orden, solo lo que puso, y
   cada teléfono con su botón de llamar. Antes se abría como un formulario de
   33 casillas en ocho pantallas de móvil, que es lo último que hace falta en
   una crisis. Para cambiarlo, «Cambiar mi plan»: el formulario de siempre.
   No se guarda nada al abrirlo. Los pasos salen del catálogo (los bloques de
   antes del compromiso); si un día cambian, aquí también. */
const PLAN_NO_CUENTA = /^(nombre|fecha|revisado|firma\..*)$/;
function planEscrito(v) { return Object.keys(v || {}).some(k => !PLAN_NO_CUENTA.test(k) && String(v[k] || '').trim()); }
/* El primer teléfono de un texto («600 000 000, de 9 a 14» → 600000000). Sin
   prefijo, uno de España: nueve cifras justas, para que «600 000 000 9-14 h»
   no acabe marcando de más. Con «+» o «00», hasta 15 (con +34, nueve). Si no
   se reconoce, no hay botón: se lee el número y ya está. */
function telefonoDe(t) {
  const x = String(t || ''), corto = /^\s*(024|112)\b/.exec(x); if (corto) return corto[1];
  const sep = '[ .()/-]{0,2}', nueve = '[6-9](?:' + sep + '\\d){8}';
  const m = new RegExp('(?:\\+|00)34' + sep + nueve).exec(x) || new RegExp('(?:\\+|00)(?!34)\\d(?:' + sep + '\\d){7,13}').exec(x)
    || new RegExp('(?<![\\d+])' + nueve).exec(x);
  return m ? m[0].replace(/[^\d+]/g, '') : null;
}
function montaPlan(valores, cuando) {
  HERR.def = ampliaDef(HERR.def, valores); HERR.leyendo = true; HERR.actualizado = cuando || HERR.actualizado || null;
  const def = HERR.def, c = $('h-cuerpo'); c.innerHTML = '';
  $('h-etiqueta').textContent = 'Siempre a mano'; $('h-titulo').textContent = def.titulo;
  $('h-subtitulo').textContent = 'Empieza por el primer paso. Si no basta o no puedes hacerlo, pasa al siguiente.';
  $('h-ayuda').hidden = true;
  document.querySelectorAll('.h-riesgo').forEach(x => { x.hidden = false; });
  const raiz = el('div', 'herr plan-leer');
  const fin = def.bloques.findIndex(b => b.t === 'titulo');
  const pasos = fin < 0 ? def.bloques : def.bloques.slice(0, fin);
  let sec = null, n = 0;
  const cierra = () => { if (sec && sec.dataset.algo) { n++; raiz.appendChild(sec); } sec = null; };
  const persona = (quien, tel) => {
    const f = el('div', 'pl-persona'), t = el('div', 'pl-quien');
    t.appendChild(el('strong', null, quien || tel));
    if (quien && tel) t.appendChild(el('span', null, tel));
    f.appendChild(t);
    const num = telefonoDe(tel) || telefonoDe(quien);
    if (num) { const a = el('a', 'boton', 'Llamar'); a.href = 'tel:' + num; a.setAttribute('aria-label', 'Llamar: ' + (quien || num)); f.appendChild(a); }
    return f;
  };
  pasos.forEach(b => {
    if (b.t === 'apartado') {
      cierra();
      sec = el('section', 'pl-paso'); sec.appendChild(rotuloNumerado('h2', 'apartado-h', b.titulo));
      const v = b.id ? String(valores[b.id] || '').trim() : '';
      /* El paso 6 pregunta también CON QUÉ podría hacerse daño: esa lista no se
         enseña en plena crisis (clínico-legal, 29-12). Lo escrito, en el
         documento entero, plegado. */
      if (v && b.id === 'entorno') { sec.dataset.algo = '1'; sec.appendChild(el('p', 'pl-texto', 'Aléjate de lo que acordamos apartar, o pide a alguien que lo guarde. Si no puedes, llama al 024 o al 112.')); }
      else if (v) { sec.dataset.algo = '1'; const ul = el('ul', 'pl-lista'); v.split('\n').filter(x => x.trim()).forEach(x => ul.appendChild(el('li', null, x))); sec.appendChild(ul); }
    } else if (b.t === 'tabla' && sec) {
      idsTabla(b).forEach(({ n: k, fija }) => {
        const x = b.columnas.map((col, j) => (fija && fija[j] != null) ? String(fija[j]) : String(valores[b.id + '.' + k + '.' + col.id] || '').trim());
        const suyo = b.columnas.some((col, j) => !(fija && fija[j] != null) && x[j]);
        /* Una fila fija sin rellenar (el teléfono de Adrián, el hospital) no se
           enseña a medias; el 024 y el 112 van completos y salen siempre. */
        if (!suyo && !(fija && fija.every(z => z != null))) return;
        sec.dataset.algo = '1'; sec.appendChild(persona(x[0].replace(/:\s*$/, ''), x[1]));
      });
    }
  });
  cierra();
  const cn = ['nombre', 'relacion', 'telefono'].map(k => String(valores['contacto.' + k] || '').trim());
  if (cn[0] || cn[2]) {
    const s2 = el('section', 'pl-paso'); s2.appendChild(el('h2', 'apartado-h', 'Persona a la que acordamos que yo podría avisar'));
    s2.appendChild(persona([cn[0], cn[1] && '(' + cn[1] + ')'].filter(Boolean).join(' '), cn[2])); raiz.appendChild(s2);
  }
  const p = el('p', 'pl-cambiar');
  p.appendChild(boton('Cambiar mi plan', 'suave', () => { HERR.leyendo = false; montaVivo(valores, HERR.actualizado); }));
  raiz.appendChild(p);
  const d = el('details', 'plegable'); d.appendChild(el('summary', null, 'El documento entero, con el compromiso'));
  d.appendChild(pintaBloques(def, valores, 'copia', false)); raiz.appendChild(d);
  c.appendChild(raiz);
  $('h-enviar').hidden = true; $('h-guardar').hidden = true; $('h-leido').hidden = true; $('h-todo').hidden = true;
  $('h-pdf').hidden = false; $('h-pdf').textContent = 'Descargar en PDF';
  HERR.valores = valores;
  $('h-estado').textContent = HERR.actualizado ? 'Guardado el ' + fecha(HERR.actualizado) + '.' : ''; $('h-guardado').textContent = '';
  ver('v-herr');
  HERR.visto = HERR.actualizado; HERR.base = JSON.stringify(camposDelForm());
  vigila();
}

/* --- Vivo ------------------------------------------------------------- */
function montaVivo(valores, cuando) {
  HERR.def = ampliaDef(HERR.def, valores);
  HERR.actualizado = cuando || HERR.actualizado || null;
  montaHerramienta(HERR.def, valores, false, 'Siempre a mano');
  $('h-enviar').textContent = 'Guardar';
  $('h-guardar').hidden = true;
  $('h-estado').textContent = HERR.actualizado
    ? 'Guardado el ' + fecha(HERR.actualizado) + ' a las ' + hora(HERR.actualizado) + '. Puedes cambiarlo siempre que quieras: al guardar, Adrián tiene la versión nueva.'
    : 'Rellénalo con calma. Lo podrás cambiar siempre que quieras: añadir a alguien, quitar lo que ya no sirve…';
  ponFilasExtra($('h-cuerpo'), HERR.def, (v) => montaVivo(v, HERR.actualizado));
  HERR.visto = HERR.actualizado;
  HERR.base = JSON.stringify(camposDelForm());
  vigila();
}

/* --- Lo que cambia Adrián en sesión, a la vista (26-10) ------------------
   Mientras tiene abierto un documento vivo o un registro, la cuenta mira
   cada 25 segundos si ha cambiado por otro lado (Adrián lo ha editado con
   ella en la sesión). Si no ha tocado nada, se carga solo; si tiene algo
   sin guardar, se le pregunta. Nunca se pisa nada en silencio. */
let VIGIA = null;
function firmaEntradas(lista) { return lista.map(e => e.uid + '@' + (e.modificado || e.creado || '')).sort().join('|'); }
function vigila() {
  if (VIGIA) clearInterval(VIGIA);
  VIGIA = setInterval(() => { compruebaCambios().catch(() => {}); }, 25000);
}
async function compruebaCambios() {
  if (!HERR || !HERR.tarea || $('v-herr').hidden || document.hidden) { if (!HERR || $('v-herr').hidden) { clearInterval(VIGIA); VIGIA = null; } return; }
  if ((HERR.modo === 'vivo' || HERR.sinTabla) && HERR.def.tipo !== 'lectura') {
    const r = await api('tarea&id=' + encodeURIComponent(HERR.tarea));
    if (!r.ok || !r.j.actualizado || r.j.actualizado === HERR.visto || !r.j.borrador) return;
    if (Number(r.j.borrador_v) !== Number(miV)) return;
    let nuevo = null;
    try { nuevo = abrirDelMac(r.j.borrador, miPublica, privada); } catch (_) { return; }
    const cuando = r.j.actualizado;
    const carga = () => { (HERR.leyendo ? montaPlan : montaVivo)((nuevo && nuevo.campos) || {}, cuando); $('h-estado').textContent = 'Adrián ha actualizado este documento: ya tienes su versión.'; };
    if (JSON.stringify(camposDelForm()) === HERR.base) { carga(); return; }
    HERR.visto = cuando;
    const av = el('div', 'nota info'); av.setAttribute('role', 'alert');
    av.appendChild(el('p', null, 'Adrián ha actualizado este documento. ¿Cargar su versión o mantener la tuya?'));
    const bs = el('p');
    bs.append(boton('Cargar su versión', '', () => { av.remove(); carga(); }), ' ',
              boton('Mantener la mía', 'suave', () => { av.remove(); }));
    av.appendChild(bs);
    $('h-cuerpo').prepend(av);
  } else if (HERR.modo === 'registro') {
    const f = firmaEntradas(await entradasDe());
    if (f === HERR.firmaEntradas) return;
    if (document.getElementById('reg-fecha')) {
      HERR.firmaEntradas = f;
      const est = document.getElementById('reg-estado');
      if (est) est.textContent = 'Adrián ha añadido o corregido apuntes. Los verás al guardar o cancelar.';
      return;
    }
    await montaRegistro('Adrián ha actualizado tus apuntes.');
  }
}

async function guardarVivo() {
  const campos = camposDelForm();
  const momento = ahoraLocal();
  const sobre = conBiblioteca({ herramienta: HERR.def.id, tarea: HERR.tarea, modo: HERR.modo, parte: HERR.modo === 'registro' ? 'resto' : 'documento',
                  campos, completado_en: momento, origen: 'cuenta', cod_web: miCod });
  const copia = { campos, guardado: new Date().toISOString() };
  const r = await api('guardar_vivo', { id: HERR.tarea, cifrado: sellarHaciaElMac(sobre, macPublica),
                                       copia: sellarHaciaElMac(copia, miPublica) });
  if (!r.ok) return null;
  borraLocal(claveHerr());
  return { guardado: r.j.guardado, campos };
}

/* --- Registro ---------------------------------------------------------- */
async function montaRegistro(msg) {
  HERR.principal = tablaPrincipal(HERR.def);
  if (!HERR.principal) {
    HERR.sinTabla = true;
    let v = HERR.resto || {};
    const local = leeLocal(claveHerr());
    if (local && (local.guardado || '') > (HERR.restoGuardado || '')) v = local.campos || {};
    montaVivo(v, HERR.actualizado);
    return;
  }
  const crudas = await entradasDe();
  const ents = []; let viejas = 0;
  crudas.forEach(e => {
    if (Number(e.para_v) !== Number(miV)) { viejas++; return; }
    try {
      const c = abrirDelMac(e.cifrado, miPublica, privada);
      ents.push({ uid: e.uid, fecha: e.fecha, fila: c.fila || {}, creado: e.creado, tarea: e.tarea });
    } catch (_) { viejas++; }
  });
  HERR.entradas = ents; HERR.viejas = viejas;
  HERR.firmaEntradas = firmaEntradas(crudas);
  pintaRegistro(msg);
  vigila();
}

/* Los apuntes de la herramienta abierta y de sus copias anteriores, cada
   uno con la tarea de la que cuelga: corregir o quitar un apunte viejo va
   a SU tarea; lo nuevo, a la más reciente. */
async function entradasDe() {
  const out = [];
  for (const id of [HERR.tarea].concat(HERR.otras || [])) {
    const r = await api('entradas&id=' + encodeURIComponent(id));
    ((r.ok && r.j.entradas) || []).forEach(e => out.push(Object.assign({}, e, { tarea: id })));
  }
  return out;
}

function partesRegistro() {
  const def = HERR.def, b = HERR.principal;
  const i = def.bloques.indexOf(b);
  const antes = def.bloques.slice(0, i).filter(x => !esCabecera(x));
  const despues = def.bloques.slice(i + 1).filter(x => x.t !== 'fuente');
  /* 04-11: si lo de después de los apuntes solo tiene campos de papel, no
     es «Lo demás de la ficha» (una sección con nada que rellenar y un
     «Guardar» que no guarda nada): va con «Cómo se rellena». */
  const camposDespues = tieneCamposCuenta(despues);
  const sinPapel = (x) => !(x.t === 'campos' && (x.campos || []).every(k => k.solo_papel === true));
  return {
    acordado: antes.filter(esAcordadoB),
    como: antes.filter(x => !esAcordadoB(x) && !tieneCamposCuenta([x]) && sinPapel(x))
      .concat(camposDespues ? [] : despues.filter(sinPapel)),
    resto: antes.filter(x => tieneCamposCuenta([x])).concat(camposDespues ? despues : []),
    fuente: def.bloques.filter(x => x.t === 'fuente'),
  };
}

/* --- La semana, a la vista (04-11) --------------------------------------
   Antes: una tira de siete días con ✓ y una tarjeta por apunte con las
   dos primeras columnas en texto. Ahora una tabla de verdad: una fila
   por día (o por apunte, si no es diario), una columna por cosa que se
   apunta, hoy marcado, y en el móvil cada fila es una tarjeta con lo
   rellenado. Los números llevan dentro su valor y un fondo de claro a
   oscuro: el color ayuda, pero no es lo único que lo dice (se lee en
   escala de grises). La misma paleta neutra en todas las columnas,
   también en las de riesgo: en la cuenta del paciente no hay rojo de
   alarma. */
const DIAS_C = ['lun', 'mar', 'mié', 'jue', 'vie', 'sáb', 'dom'];
function diaCorto(f) {
  const base = DIAS_C[diaSemana(f)] + ' ' + deISO(f).getDate();
  return f === hoyISO() ? 'Hoy · ' + base : (f === sumaDias(hoyISO(), -1) ? 'Ayer · ' + base : base);
}
/* Cinco tonos fijos (portal.css, .n0-.n4) en vez de un degradado: con
   un degradado continuo hay un tramo en el que ni el texto oscuro ni el
   blanco llegan a 4,5:1. */
function tonoDe(p, v) {
  const s = String(v == null ? '' : v).trim(), n = Number(s.replace(',', '.'));
  if (!p || p.tipo !== 'escala' || s === '' || !isFinite(n)) return null;
  const t = (n - p.min) / (p.max - p.min);
  return t <= 0 ? 0 : Math.min(4, Math.ceil(t * 4));
}
function celdaValor(col, v) {
  const p = pista(col), s = String(v == null ? '' : v).trim();
  const td = el('td');
  td.dataset.rotulo = corto(col.rotulo);
  if (!s) { td.className = 'vacia'; td.appendChild(el('span', 'nada', '—')); return td; }
  const t = tonoDe(p, s);
  if (t !== null) { td.className = 'num'; td.appendChild(el('span', 'v-num n' + t, s)); }
  else if (p && ['opciones', 'numero', 'fecha', 'hora'].includes(p.tipo)) { td.className = 'corta'; td.appendChild(el('span', 'v-op', s)); }
  else { td.className = 'txt'; td.appendChild(el('span', 'v-txt', s.length > 120 ? s.slice(0, 118) + '…' : s)); }
  return td;
}
/* Qué columnas van sueltas en la tabla de la semana. Con cuatro o menos,
   todas. Con más, sueltas las cortas (números, opciones, fechas: lo que
   se compara de un día a otro) y lo escrito junto en una última columna
   «Lo que escribiste»: diez columnas no caben en 720 px y la tabla se
   iba de lado, con el texto cortado. Si el catálogo dice cuáles
   (`resumen_semana`), mandan esas. */
function columnasSemana(def, cols) {
  const pedidas = Array.isArray(def.resumen_semana) ? def.resumen_semana : null;
  let sueltas;
  if (pedidas) sueltas = cols.filter(c => pedidas.includes(c.id));
  else if (cols.length <= 4) sueltas = cols;
  else sueltas = cols.filter(c => { const p = pista(c); return p && p.tipo !== 'lista'; });
  const juntas = cols.filter(c => !sueltas.includes(c));
  return { sueltas, juntas };
}
function celdaJunta(juntas, fila) {
  const td = el('td', 'txt junta');
  td.dataset.rotulo = 'Lo que escribiste';
  const con = juntas.map(c => [corto(c.rotulo), String(fila[c.id] == null ? '' : fila[c.id]).trim()]).filter(x => x[1]);
  if (!con.length) { td.className = 'vacia junta'; td.appendChild(el('span', 'nada', '—')); return td; }
  con.forEach(([r, v]) => {
    const p = el('p', 'v-par');
    p.append(el('strong', null, r + ': '), el('span', 'v-txt', v.length > 160 ? v.slice(0, 158) + '…' : v));
    td.appendChild(p);
  });
  return td;
}
/* La eficiencia del sueño (04-11, «Dormir mejor» v2), con la fórmula del
   diario de sueño de la web: horas que crees que dormiste ÷ (de acostarte
   a levantarte). Sale en la semana si la herramienta tiene las tres
   columnas; si falta un dato o no se entiende («sobre las 12»), no se
   calcula. Es su dato, sin colores ni «bien» o «mal», y no se envía. */
function minutosDeHora(v) {
  const m = /^\s*(\d{1,2})(?:\s*[:.h'’]\s*(\d{2}))?\s*h?\s*$/i.exec(String(v || ''));
  if (!m || +m[1] > 24 || (m[2] && +m[2] > 59)) return null;
  return (+m[1] % 24) * 60 + (m[2] ? +m[2] : 0);
}
function horasDormidas(v) {
  const s = String(v || '').trim().toLowerCase();
  let m = /^(\d{1,2})(?:[.,](\d+))?\s*(?:h|horas?)?$/.exec(s);
  if (m) { const x = Number(m[1] + '.' + (m[2] || '0')); return x <= 24 ? x : null; }
  m = /^(\d{1,2})\s*(?:h|horas?|:)\s*(\d{1,2})\s*(?:m|min|minutos)?$/.exec(s);
  if (m && +m[2] < 60) { const x = +m[1] + +m[2] / 60; return x <= 24 ? x : null; }
  return null;
}
function conEficiencia(cols) {
  const ids = new Set(cols.map(c => c.id));
  return ids.has('acostarme') && ids.has('levantarme') && ids.has('dormido');
}
function eficiencia(fila) {
  const a = minutosDeHora(fila.acostarme), l = minutosDeHora(fila.levantarme), h = horasDormidas(fila.dormido);
  if (a === null || l === null || h === null) return null;
  const cama = (l - a + 1440) % 1440;
  if (!cama) return null;
  const e = Math.round(100 * h * 60 / cama);
  return e >= 0 && e <= 100 ? e : null;   // más horas dormidas que en la cama: no cuadra, no se inventa
}
function tablaSemana(l, es) {
  const b = HERR.principal, diario = esDiario(b), hoy = hoyISO();
  const { sueltas, juntas } = columnasSemana(HERR.def, colsEntrada(b));
  const cols = sueltas;
  const efi = conEficiencia(colsEntrada(b));
  const ncols = sueltas.length + (juntas.length ? 1 : 0) + (efi ? 1 : 0);
  let filas = diario
    ? Array.from({ length: 7 }, (_, k) => sumaDias(l, k)).map(f => ({ f, e: es.find(x => x.fecha === f) || null }))
    : es.slice().sort((a, x) => (a.fecha < x.fecha ? -1 : a.fecha > x.fecha ? 1 : (a.creado < x.creado ? -1 : 1))).map(e => ({ f: e.fecha, e }));
  /* 10-12 (nota del 03-12): «Mis mínimos», hoy la primera fila de esta semana. */
  if (diario && HERR.def.hoy_arriba && l === lunesDe(hoy)) filas = filas.filter(x => x.f === hoy).concat(filas.filter(x => x.f !== hoy));
  const env = el('div', 'reg-tabla');
  const t = el('table', 'reg-tabla-t');
  t.appendChild(el('caption', 'oculto-visual', (l === lunesDe(hoy) ? 'Esta semana' : 'Semana del ' + fecha(l)) +
    ', ' + (diario ? 'un día por fila' : 'un apunte por fila') + '. Pulsa el día para apuntarlo o corregirlo.'));
  const th0 = el('thead'), trh = el('tr');
  const thd = el('th', null, 'Día'); thd.scope = 'col'; trh.appendChild(thd);
  cols.forEach(c => { const th = el('th', null, corto(c.rotulo)); th.scope = 'col'; trh.appendChild(th); });
  if (efi) { const th = el('th', null, 'Eficiencia del sueño'); th.scope = 'col'; trh.appendChild(th); }
  if (juntas.length) { const th = el('th', 'th-junta', 'Lo que escribiste'); th.scope = 'col'; trh.appendChild(th); }
  th0.appendChild(trh); t.appendChild(th0);
  const tb = el('tbody');
  filas.forEach(({ f, e }) => {
    const tr = el('tr', [f === hoy ? 'hoy' : '', e ? '' : 'sin', f > hoy ? 'futuro' : ''].filter(Boolean).join(' '));
    if (f === hoy) tr.setAttribute('aria-current', 'date');
    const th = el('th'); th.scope = 'row';
    const bt = el('button', 'reg-dia' + (e ? ' hecho reg-entrada' : '') + (f === hoy ? ' hoy' : ''));
    bt.type = 'button';
    bt.append(el('span', 'reg-dia-n', diaCorto(f)),
              el('span', 'reg-dia-e', e ? '✓' : (f > hoy ? '' : '+')),
              el('span', 'oculto-visual', e ? ', apuntado: ver o corregir' : (f > hoy ? ', aún no ha llegado' : ', sin apuntar: apuntar')));
    if (f > hoy) bt.disabled = true;
    else bt.addEventListener('click', () => editaEntrada(e || { fecha: f, otroDia: f !== hoy }));
    th.appendChild(bt); tr.appendChild(th);
    if (e) {
      cols.forEach(c => tr.appendChild(celdaValor(c, e.fila[c.id])));
      if (efi) {
        const x = eficiencia(e.fila || {});
        const td = el('td', x === null ? 'vacia' : 'corta'); td.dataset.rotulo = 'Eficiencia del sueño';
        td.appendChild(x === null ? el('span', 'nada', '—') : el('span', 'v-op', x + ' %'));
        tr.appendChild(td);
      }
      if (juntas.length) tr.appendChild(celdaJunta(juntas, e.fila));
    } else { const td = el('td', 'sin-nada', f > hoy ? '' : 'Sin apuntar'); td.colSpan = Math.max(1, ncols); tr.appendChild(td); }
    tb.appendChild(tr);
  });
  t.appendChild(tb); env.appendChild(t);
  if (efi) env.appendChild(el('p', 'apunte reg-efi', 'Eficiencia del sueño: qué parte del tiempo en la cama pasaste dormida o dormido (las horas que crees que dormiste entre las que van de acostarte a levantarte). Si falta un dato, no se calcula.'));
  return env;
}

/* Cómo van sus números (04-11): una línea pequeña por columna con
   números, si hay tres días o más en las últimas cuatro semanas. Sin
   librerías: un SVG. Sin «mejor» ni «peor» ni colores de semáforo: son
   sus datos, sin puntuar. El lector de pantalla oye los números. */
function graficasRegistro() {
  const b = HERR.principal;
  const cols = colsEntrada(b).filter(c => { const p = pista(c); return p && (p.tipo === 'escala' || p.tipo === 'numero'); });
  if (!cols.length) return null;
  const desde = sumaDias(hoyISO(), -27);
  const ents = HERR.entradas.filter(e => e.fecha >= desde)
    .sort((a, x) => (a.fecha < x.fecha ? -1 : a.fecha > x.fecha ? 1 : (a.creado < x.creado ? -1 : 1)));
  const caja = el('div', 'reg-graficas');
  const NS = 'http://www.w3.org/2000/svg';
  const W = 240, H = 64, M = 7;
  cols.forEach(c => {
    const p = pista(c);
    const pts = ents.map(e => { const s = String(e.fila[c.id] || '').trim(); return { f: e.fecha, s, v: Number(s.replace(',', '.')) }; })
      .filter(x => x.s !== '' && isFinite(x.v));
    if (new Set(pts.map(x => x.f)).size < 3) return;
    const min = p.tipo === 'escala' ? p.min : 0;
    const max = p.tipo === 'escala' ? p.max : Math.max(1, ...pts.map(x => x.v));
    const t0 = deISO(pts[0].f).getTime(), t1 = deISO(pts[pts.length - 1].f).getTime();
    const X = (x, i) => t1 > t0 ? M + (deISO(x.f).getTime() - t0) / (t1 - t0) * (W - 2 * M) : M + i * (W - 2 * M) / Math.max(1, pts.length - 1);
    const Y = (v) => H - M - (Math.min(max, Math.max(min, v)) - min) / (max - min) * (H - 2 * M);
    const svg = document.createElementNS(NS, 'svg');
    svg.setAttribute('viewBox', '0 0 ' + W + ' ' + H); svg.setAttribute('class', 'reg-linea');
    svg.setAttribute('role', 'img');
    svg.setAttribute('aria-label', corto(c.rotulo) + ', de ' + min + ' a ' + max + ': ' +
      pts.slice(-14).map(x => DIAS_C[diaSemana(x.f)] + ' ' + deISO(x.f).getDate() + ', ' + x.s).join('; '));
    const linea = (y, clase) => { const l = document.createElementNS(NS, 'line'); l.setAttribute('x1', M); l.setAttribute('x2', W - M); l.setAttribute('y1', y); l.setAttribute('y2', y); l.setAttribute('class', clase); svg.appendChild(l); };
    linea(Y(min), 'eje'); linea(Y(max), 'eje tenue');
    const pl = document.createElementNS(NS, 'polyline');
    pl.setAttribute('points', pts.map((x, i) => X(x, i).toFixed(1) + ',' + Y(x.v).toFixed(1)).join(' '));
    pl.setAttribute('class', 'serie'); svg.appendChild(pl);
    pts.forEach((x, i) => { const k = document.createElementNS(NS, 'circle'); k.setAttribute('cx', X(x, i).toFixed(1)); k.setAttribute('cy', Y(x.v).toFixed(1)); k.setAttribute('r', '3.2'); svg.appendChild(k); });
    const fig = el('figure', 'reg-grafica');
    const cap = el('figcaption');
    cap.append(el('strong', null, corto(c.rotulo)), el('span', null, 'último: ' + pts[pts.length - 1].s));
    const ejes = el('div', 'reg-grafica-ejes'); ejes.setAttribute('aria-hidden', 'true');
    ejes.append(el('span', null, fecha(pts[0].f)), el('span', null, min + '–' + max), el('span', null, fecha(pts[pts.length - 1].f)));
    fig.append(cap, svg, ejes);
    caja.appendChild(fig);
  });
  return caja.children.length ? caja : null;
}

/* El apunte a medias y «Lo demás de la ficha», en la memoria de esta página. */
function claveApunte() { return claveHerr() + '.apunte'; }
function claveResto() { return claveHerr() + '.resto'; }
function filaDelEditor() {
  const fila = {};
  document.querySelectorAll('#h-cuerpo .reg-editor [data-col]').forEach(i => { fila[i.dataset.col] = i.value; });
  return fila;
}
function guardaLocalRegistro(t) {
  if (!t || !t.closest) return;
  if (t.closest('.reg-resto')) {
    const campos = {};
    document.querySelectorAll('#h-cuerpo .reg-resto [data-campo]').forEach(c => { campos[c.dataset.campo] = c.value; });
    if (ponLocal(claveResto(), { campos, guardado: new Date().toISOString() })) {
      const est = document.querySelector('.reg-resto .reg-resto-estado');
      if (est) est.textContent = 'Sin guardar todavía · ' + horaCorta() + '. Pulsa «Guardar» para que llegue a tu cuenta.';
    }
  } else if (t.closest('.reg-editor') && HERR.editando) {
    const fi = $('reg-fecha');
    if (ponLocal(claveApunte(), { uid: HERR.editando.uid, fecha: fi ? fi.value : hoyISO(), fila: filaDelEditor(),
                                  base: HERR.editando.base, guardado: new Date().toISOString() })) {
      avisoGuardado('A medias: pulsa «Guardar» para apuntarlo');
    }
  }
}
function aMedias() {
  const d = leeLocal(claveApunte());
  if (!d || !d.fila || !Object.values(d.fila).some(v => String(v || '').trim())) return null;
  if (JSON.stringify(d.fila) === d.base) return null;
  return d;
}

/* Lo ya rellenado, de un vistazo, arriba (04-11): «Esta semana: 3 de 7
   días» y una tira de siete casillas. La tira es decorativa: la frase
   dice lo mismo, y la dice el lector de pantalla. */
function resumenRegistro(diario, hoy) {
  const l = lunesDe(hoy), d7 = sumaDias(l, 6);
  const es = HERR.entradas.filter(e => e.fecha >= l && e.fecha <= d7);
  const dias = new Set(es.map(e => e.fecha));
  const caja = el('div', 'reg-resumen');
  const ult = HERR.entradas.reduce((m, e) => (e.fecha > m ? e.fecha : m), '');
  const cuando = !ult ? '' : ult === hoy ? 'hoy' : ult === sumaDias(hoy, -1) ? 'ayer' : diaLargo(ult).toLowerCase();
  const t = el('p', 'reg-resumen-t');
  t.appendChild(el('strong', null, 'Esta semana: ' + (diario
    ? dias.size + ' de 7 días apuntados'
    : (es.length === 1 ? '1 apunte' : es.length + ' apuntes'))));
  if (cuando) t.appendChild(el('span', 'reg-resumen-u', 'Último: ' + cuando));
  else t.appendChild(el('span', 'reg-resumen-u', 'Aún no hay ninguno'));
  caja.appendChild(t);
  if (diario) {
    const tira = el('ol', 'reg-tira7'); tira.setAttribute('aria-hidden', 'true');
    for (let k = 0; k < 7; k++) {
      const f = sumaDias(l, k);
      const li = el('li', [dias.has(f) ? 'si' : '', f === hoy ? 'hoy' : '', f > hoy ? 'futuro' : ''].filter(Boolean).join(' '));
      li.append(el('span', null, 'LMXJVSD'[k]), el('b', null, dias.has(f) ? '✓' : String(deISO(f).getDate())));
      tira.appendChild(li);
    }
    caja.appendChild(tira);
  }
  return caja;
}

function cajaRecordatorio() {
  const d = el('div', 'reg-aviso');
  const pinta = (editando) => {
    d.innerHTML = '';
    if (HERR.recordar && !editando) {
      d.appendChild(el('p', null, '🔔 Te lo recuerdo por correo cada día a las ' + HERR.recordar + ', solo si aún no lo has apuntado.'));
      const p = el('p', 'reg-aviso-b');
      p.append(boton('Cambiar la hora', 'enlace-boton', () => pinta(true)), ' · ',
               boton('Quitar el recordatorio', 'enlace-boton', () => pon('')));
      d.appendChild(p);
      return;
    }
    d.appendChild(el('p', null, '¿Quieres que te lo recuerde? Un correo discreto cada día a la hora que elijas, solo si aún no lo has apuntado.'));
    const f = el('p', 'reg-aviso-b');
    const h = document.createElement('input'); h.type = 'time'; h.value = HERR.recordar || '21:00'; h.id = 'reg-hora';
    h.setAttribute('aria-label', 'Hora del recordatorio');
    f.append(h, ' ', boton(HERR.recordar ? 'Guardar' : 'Recordármelo', 'suave', () => pon(h.value)));
    if (editando) f.append(' ', boton('Cancelar', 'enlace-boton', () => pinta(false)));
    d.appendChild(f);
  };
  const pon = async (hora) => {
    const r = await api('recordatorio', { id: HERR.tarea, hora });
    if (!r.ok) { d.appendChild(el('p', 'apunte', 'No se ha podido guardar. Inténtalo otra vez.')); return; }
    HERR.recordar = r.j.hora;
    if (HERR_FILAS[HERR.tarea]) HERR_FILAS[HERR.tarea].recordar = r.j.hora;
    pinta(false);
  };
  pinta(false);
  return d;
}

function pintaRegistro(msg) {
  const def = HERR.def, b = HERR.principal, diario = esDiario(b);
  const P = partesRegistro();
  HERR.editando = null;
  $('h-etiqueta').textContent = 'Registro';
  $('h-titulo').textContent = def.titulo;
  $('h-ayuda').hidden = def.ayuda !== 'respiracion-guiada';
  $('h-subtitulo').textContent = def.subtitulo || '';
  document.querySelectorAll('.h-riesgo').forEach(x => { x.hidden = !def.riesgo; });
  $('h-enviar').hidden = true; $('h-guardar').hidden = true; $('h-leido').hidden = true;
  $('h-pdf').hidden = false; $('h-pdf').textContent = 'Descargar esta semana en PDF';
  $('h-todo').hidden = !HERR.entradas.length;
  $('h-estado').textContent = ''; $('h-guardado').textContent = '';
  const c = $('h-cuerpo'); c.innerHTML = '';
  const raiz = el('div', 'herr registro');
  if (P.acordado.length) raiz.appendChild(pintaBloques(Object.assign({}, def, { bloques: P.acordado }), {}, 'texto', true));
  /* 10-12 (nota del 18-11): «Para qué sirve», a la vista al abrir; plegado
     cuando ya hay algún apunte. Sale de «Cómo se rellena». */
  const esPara = (x) => /^\s*para qué sirve/i.test(x.negrita || '');
  const para = P.como.filter(esPara);
  P.como = P.como.filter(x => !esPara(x));
  if (para.length) {
    const d = document.createElement('details'); d.className = 'reg-como reg-para'; d.open = !HERR.entradas.length;
    const s = document.createElement('summary'); s.textContent = 'Para qué sirve';
    d.append(s, pintaBloques(Object.assign({}, def, { bloques: para.map(x => Object.assign({}, x, { negrita: '' })) }), {}, 'texto', true));
    raiz.appendChild(d);
  }
  /* 10-12 (nota del 02-12): en «Mi rato», lo primero es el rato. */
  if (HERR.rato) pintaRato(raiz);

  /* Hoy */
  const hoy = hoyISO();
  const caja = el('div', 'reg-hoy');
  /* 10-12: «Apuntar» en un toque (una línea) y «Empezar mi rato». */
  const rapido = def.rapido && !HERR.rato ? cajaRapido(def, b) : null;
  if (rapido) caja.appendChild(rapido);
  if (def.temporizador && !HERR.rato) {
    const t = def.temporizador;
    const n = def.rapido ? pendientesRato(def, b).length : 0;
    const bt = boton(t.rotulo || 'Empezar mi rato', 'suave reg-rato-b', () => empiezaTemporizador(t, () => {
      if (def.rapido) { HERR.rato = { hechas: 0, saltadas: [] }; pintaRegistro(); const h = $('rato-t'); if (h) h.focus(); }
    }));
    caja.appendChild(bt);
    if (def.rapido) caja.appendChild(el('p', 'apunte reg-rato-n', n ? (n === 1 ? 'Tienes una apuntada para tu rato.' : 'Tienes ' + n + ' apuntadas para tu rato.') : 'Aún no tienes ninguna apuntada para tu rato.'));
  }
  const deHoy = HERR.entradas.filter(e => e.fecha === hoy);
  if (msg) caja.appendChild(el('p', 'reg-msg', msg));
  caja.appendChild(resumenRegistro(diario, hoy));
  if (diario && deHoy.length) {
    caja.appendChild(el('p', 'reg-hecho', '✓ Hoy ya lo has apuntado'));
    caja.appendChild(boton('Ver o corregir lo de hoy', 'suave', () => editaEntrada(deHoy[0])));
  } else {
    /* 29-12: con «Apuntar» en un toque arriba, este no es otro botón azul igual. */
    caja.appendChild(boton(rapido ? 'Apuntar con todo el detalle' : diario ? '+ Apuntar hoy' : '+ Añadir un apunte', rapido ? 'enlace-boton' : '', () => editaEntrada({ fecha: hoy })));
  }
  caja.appendChild(boton(diario ? 'Apuntar otro día' : 'Es de otro día', 'enlace-boton',
    () => editaEntrada({ fecha: sumaDias(hoy, -1), otroDia: true })));
  raiz.appendChild(caja);

  /* Lo que dejó a medias (cerró, se fue la cobertura, salió de la cuenta). */
  const med = aMedias();
  if (med) {
    const m = el('div', 'reg-medias nota info');
    m.appendChild(el('p', null, 'Tienes un apunte a medias, sin guardar: ' + diaLargo(med.fecha).toLowerCase() + '.'));
    const bs = el('p', 'reg-botones');
    let seguro = false;
    const tira = boton('Descartarlo', 'enlace-boton', () => {
      if (!seguro) { seguro = true; tira.textContent = '¿Seguro? Pulsa otra vez para descartarlo'; return; }
      borraLocal(claveApunte()); m.remove();
    });
    bs.append(boton('Seguir con él', '', () => {
      const e = med.uid ? HERR.entradas.find(x => x.uid === med.uid) : null;
      editaEntrada(Object.assign({}, e || { fecha: med.fecha }, { medias: true, otroDia: med.fecha !== hoy }));
    }), tira);
    m.appendChild(bs);
    raiz.appendChild(m);
  }
  /* 12-11: lo de «Mis herramientas» no lleva recordatorio: no es un deber. */
  if (!esConsultaId(HERR.def && HERR.def.id)) raiz.appendChild(cajaRecordatorio());

  if (HERR.viejas) raiz.appendChild(el('p', 'nota info', HERR.viejas + (HERR.viejas === 1 ? ' apunte anterior' : ' apuntes anteriores') +
    ' al cambio de contraseña se están actualizando. No se ha perdido nada.'));

  /* Cómo se rellena: abierto mientras no haya ningún apunte. */
  if (P.como.length) {
    const d = document.createElement('details'); d.className = 'reg-como'; d.open = !HERR.entradas.length;
    const s = document.createElement('summary'); s.textContent = 'Cómo se rellena';
    d.append(s, pintaBloques(Object.assign({}, def, { bloques: P.como }), {}, 'texto', true));
    raiz.appendChild(d);
  }

  /* Por semanas: la de ahora abierta, las demás plegadas. */
  const porSemana = {};
  HERR.entradas.forEach(e => { (porSemana[lunesDe(e.fecha)] = porSemana[lunesDe(e.fecha)] || []).push(e); });
  const esta = lunesDe(hoy);
  porSemana[esta] = porSemana[esta] || [];
  raiz.appendChild(el('h2', 'titulo-h', 'Tus apuntes'));
  Object.keys(porSemana).sort().reverse().forEach(l => {
    const es = porSemana[l];
    const dias = new Set(es.map(e => e.fecha)).size;
    const d = document.createElement('details'); d.className = 'reg-semana'; d.open = (l === esta);
    const s = document.createElement('summary');
    s.append(el('strong', null, l === esta ? 'Esta semana' : 'Semana del ' + fecha(l) + ' al ' + fecha(sumaDias(l, 6))),
             el('span', null, diario ? dias + ' de 7 días' : es.length + (es.length === 1 ? ' apunte' : ' apuntes')));
    d.appendChild(s);
    if (diario || es.length) d.appendChild(tablaSemana(l, es));
    else d.appendChild(el('p', 'apunte', 'Aún nada esta semana.'));
    if (es.length) d.appendChild(boton('Esta semana en PDF', 'enlace-boton', () => imprimeHojas([hojaSemana(l)])));
    raiz.appendChild(d);
  });
  /* Las líneas, después de la semana: lo primero que se busca es qué
     falta por apuntar; cómo van los números, después. */
  const gr = graficasRegistro();
  if (gr) {
    const hg = el('h3', 'reg-graficas-t', 'Tus números, las últimas cuatro semanas'); hg.id = 'reg-graficas-t'; hg.tabIndex = -1;
    raiz.append(hg, gr);
    /* Arriba, junto a «Esta semana: 3 de 7», el camino a las líneas: lo
       primero es qué falta por apuntar, pero que se vea que están. */
    const rs = raiz.querySelector('.reg-resumen');
    if (rs) {
      const a = el('a', 'reg-resumen-ir', 'Ver cómo van tus números'); a.href = '#reg-graficas-t';
      a.addEventListener('click', (ev) => { ev.preventDefault(); hg.scrollIntoView({ block: 'start' }); hg.focus({ preventScroll: true }); });
      rs.appendChild(a);
    }
  }

  /* Lo de la ficha que no es un apunte («Esta semana usé mi plan…»,
     «Mi frase»): se guarda como un documento vivo. Lo escrito sin
     guardar, de esta página (en memoria), si es más nuevo que lo de la cuenta. */
  if (P.resto.length) {
    const sec = el('section', 'reg-resto');
    sec.setAttribute('aria-labelledby', 'reg-resto-t');
    const hr = el('h2', 'titulo-h', 'Lo demás de la ficha'); hr.id = 'reg-resto-t';
    sec.appendChild(hr);
    let vr = HERR.resto || {};
    const local = leeLocal(claveResto());
    if (local && (local.guardado || '') > (HERR.restoGuardado || '')) vr = Object.assign({}, vr, local.campos || {});
    const dr = ampliaDef(Object.assign({}, def, { bloques: P.resto }), vr);
    sec.appendChild(pintaBloques(dr, vr, 'form', false));
    ponAyudaRueda(dr, sec);
    const est = el('p', 'apunte reg-resto-estado'); est.setAttribute('role', 'status');
    const g = boton('Guardar', 'suave', async () => {
      g.disabled = true;
      try {
        const x = await guardarVivo();
        if (!x) { est.textContent = 'No se ha podido guardar. Inténtalo otra vez.'; return; }
        HERR.resto = x.campos; HERR.restoGuardado = new Date().toISOString();
        borraLocal(claveResto());
        est.textContent = 'Guardado.';
      } finally { g.disabled = false; }
    });
    sec.append(g, est);
    raiz.appendChild(sec);
    ponFilasExtra(sec, def, (v) => { HERR.resto = v; pintaRegistro(); });
  }
  if (P.fuente.length) raiz.appendChild(pintaBloques(Object.assign({}, def, { bloques: P.fuente }), {}, 'texto', true));
  c.appendChild(raiz);
  ver('v-herr');
  ajustaAltos(c);
}

/* =====================================================================
   10-12 · Lo de las notas de Offline del 18-11, 02-12 y 03-12
   ---------------------------------------------------------------------
   Pistas nuevas que puede traer el catálogo (y, mientras Offline las
   añade, las mismas por id de herramienta en PISTAS_PROV; lo que traiga el
   catálogo manda siempre):
     · columna `entrada: "momento"`: «Cuándo», se rellena sola con el día y
       la hora (de Madrid) al apuntar; se puede corregir.
     · herramienta `rapido: "<col>"`: el botón grande «Apuntar» de arriba
       abre solo esa casilla («Me preocupa…»).
     · herramienta `temporizador: {minutos, rotulo, al_acabar}` (ya viene):
       cuenta atrás que no guarda nada; y con `rapido`, el modo «Mi rato»:
       una a una las que aún no tienen `rato.pendiente`.
     · columna `depende: {de, rotulos: {valor: rótulo}}`: solo sale si la
       columna `de` tiene uno de esos valores, con ese rótulo.
     · columna `hecho: true`: un botón «✓ Hecho» que escribe «✓».
     · herramienta `hoy_arriba: true` (registro diario): hoy, la primera
       fila de esta semana.
     · herramienta `ordenar: "<col>"` (tabla de una vez): «Ordenar por lo que
       cuesta», de menos a más.
     · herramienta `audio: {id, titulo, duracion_s}` (ya viene): «Escuchar»,
       solo si el portal tiene `audios/<id>.m4a` o `.mp3`.
   ===================================================================== */
const PISTAS_PROV = {
  'posponer-preocupacion': {
    rapido: 'apuntadas', rato: { pendiente: 'tiene_solucion' },
    columnas: {
      dia: { entrada: 'momento' },
      primer_paso: { depende: { de: 'tiene_solucion', rotulos: {
        'Tiene solución': 'Primer paso y cuándo',
        'Es un «¿y si…?»': 'A qué vuelvo ahora' },
        /* clínico-legal 10-12: la hipotética no se rebate (Dugas y
           Robichaud, 2007): se deja sin resolver y se vuelve a lo de ahora. */
        ayudas: { 'Es un «¿y si…?»': 'No hace falta contestarla ni convencerte de que no pasará: la dejas sin resolver.' } } },
    },
  },
  'minimos-diarios': { hoy_arriba: true, columnas: { dormir: { hecho: true }, moverme: { hecho: true }, comer: { hecho: true }, contacto: { hecho: true } } },
  'escalera-salidas': { ordenar: 'cuesta' },
};
function completaDef(def) {
  if (!def) return def;
  const d = JSON.parse(JSON.stringify(def));
  /* 29-12 (auditoría): la cabecera de papel («Nombre», «Fecha», «Semana
     del»), fuera de la pantalla también donde el catálogo no lo dice: la
     cuenta sabe quién es y qué día se guardó. Es el `solo_papel` de los
     registros: en el PDF sigue, y lo que ya tuviera escrito no se pierde.
     Solo la primera fila de casillas, si es una cabecera. */
  const cb = (d.bloques || []).find(b => b.t === 'campos');
  if (cb && (cb.campos || []).some(k => k.id === 'nombre') && (cb.campos || []).every(k => CABECERA.concat('revisado').includes(k.id) || k.solo_papel === true))
    cb.campos.forEach(k => { if (CABECERA.includes(k.id)) k.solo_papel = true; });
  const pv = PISTAS_PROV[def.id];
  if (!pv) return d;
  ['rapido', 'rato', 'hoy_arriba', 'ordenar'].forEach(k => { if (d[k] === undefined && pv[k] !== undefined) d[k] = pv[k]; });
  (d.bloques || []).forEach(b => (b.columnas || []).forEach(c => {
    const x = c && c.id && (pv.columnas || {})[c.id];
    if (x) Object.keys(x).forEach(k => { if (c[k] === undefined) c[k] = x[k]; });
  }));
  return d;
}
function colMomento(b) { return b ? (b.columnas || []).find(c => c.entrada === 'momento') || null : null; }
function ahoraMomento() {
  const d = new Date();
  const f = d.toLocaleDateString('es-ES', { timeZone: 'Europe/Madrid', day: 'numeric', month: 'numeric' });
  const h = d.toLocaleTimeString('es-ES', { timeZone: 'Europe/Madrid', hour: '2-digit', minute: '2-digit' });
  return f + ' ' + h;
}
/* Lo de un apunte que ya no está en la herramienta (una versión anterior):
   se enseña para leer y se conserva al guardar. */
function extrasDe(fila, b) {
  const ids = new Set((b.columnas || []).map(c => c.id));
  const out = {};
  Object.keys(fila || {}).forEach(k => { if (!ids.has(k) && String(fila[k] || '').trim()) out[k] = fila[k]; });
  return out;
}
function cajaExtras(ex) {
  const ks = Object.keys(ex);
  if (!ks.length) return null;
  const d = el('details', 'reg-extras');
  d.appendChild(el('summary', null, 'De la versión anterior de esta herramienta'));
  d.appendChild(el('p', 'apunte', 'Lo escribiste con la ficha de antes. Se conserva tal cual.'));
  const dl = el('dl');
  const nombre = (k) => k.replace(/_/g, ' ').replace(/^./, x => x.toUpperCase());
  ks.forEach(k => { dl.appendChild(el('dt', null, nombre(k))); dl.appendChild(el('dd', null, String(ex[k]))); });
  d.appendChild(dl);
  return d;
}
/* Las columnas que dependen de otra: se esconden o cambian de rótulo
   según lo elegido. `raiz`, donde están los controles (con data-col). */
function aplicaDepende(raiz, cols) {
  const val = (id) => { const x = raiz.querySelector('[data-col="' + id + '"]'); return x ? String(x.value || '') : ''; };
  cols.filter(c => c.depende && c.depende.de).forEach(c => {
    const ctl = raiz.querySelector('[data-col="' + c.id + '"]');
    const caja = ctl && ctl.closest('.campo-h');
    if (!caja) return;
    const rot = (c.depende.rotulos || {})[val(c.depende.de)];
    caja.hidden = !rot && !String(ctl.value || '').trim();
    const r = caja.querySelector('.rotulo');
    if (r && rot) r.textContent = rot;
    const ay = (c.depende.ayudas || {})[val(c.depende.de)] || '';
    let pa = caja.querySelector('.ayuda-dep');
    if (ay && !pa) { pa = el('p', 'h-ayuda ayuda-dep'); pa.id = 'ayd-' + c.id; if (r) r.after(pa); else caja.prepend(pa); }
    if (pa) { pa.textContent = ay; pa.hidden = !ay; }
    if (ay) ctl.setAttribute('aria-describedby', 'ayd-' + c.id); else ctl.removeAttribute('aria-describedby');
    if (ctl.tagName !== 'INPUT' || ctl.type !== 'hidden') ctl.setAttribute('aria-label', rot || corto(c.rotulo));
  });
}
function conDepende(raiz, cols) {
  if (!cols.some(c => c.depende)) return;
  aplicaDepende(raiz, cols);
  raiz.addEventListener('input', () => aplicaDepende(raiz, cols));
}
/* «✓ Hecho» junto a las casillas que se marcan con un ✓. */
function conHecho(raiz, cols) {
  cols.filter(c => c.hecho).forEach(c => {
    const ctl = raiz.querySelector('[data-col="' + c.id + '"]');
    if (!ctl || ctl.type === 'hidden') return;
    /* Se deshace con otro toque (clínico-legal 10-12: un ✓ por error). */
    const b = boton('✓ Hecho', 'suave reg-hecho-b', () => {
      const ya = String(ctl.value || '').trim() === '✓';
      ctl.value = ya ? '' : '✓'; marcaCambio(ctl); estado(); b.focus();
    });
    const estado = () => b.setAttribute('aria-pressed', String(String(ctl.value || '').trim() === '✓'));
    b.setAttribute('aria-label', 'Hecho: ' + corto(c.rotulo));
    ctl.addEventListener('input', estado); estado();
    ctl.insertAdjacentElement('afterend', b);
  });
}

/* --- El temporizador (nota del 18-11) -------------------------------------
   Una cuenta atrás de `minutos`, en una barra que se queda arriba al bajar
   por la ficha. Al acabar, una vibración y un tono suaves y el texto de
   `al_acabar`; no bloquea nada y no guarda nada. Se puede parar. Va por la
   hora de llegada, no por ticks: si el móvil duerme la pestaña, al volver
   marca bien lo que queda. */
const TEMP = { fin: 0, int: null };
function paraTemporizador() {
  if (TEMP.int) clearInterval(TEMP.int);
  TEMP.int = null; TEMP.fin = 0;
  const b = $('h-temp'); if (b) { b.hidden = true; b.innerHTML = ''; }
}
function tono() {
  try { if (navigator.vibrate) navigator.vibrate([180, 120, 180]); } catch (_) {}
  try {
    const C = window.AudioContext || window.webkitAudioContext; if (!C) return;
    const a = new C(), o = a.createOscillator(), g = a.createGain();
    o.type = 'sine'; o.frequency.value = 660; g.gain.value = 0.0001;
    o.connect(g); g.connect(a.destination); o.start();
    g.gain.exponentialRampToValueAtTime(0.12, a.currentTime + 0.05);
    g.gain.exponentialRampToValueAtTime(0.0001, a.currentTime + 1.2);
    o.stop(a.currentTime + 1.3);
  } catch (_) {}
}
function empiezaTemporizador(t, alEmpezar) {
  paraTemporizador();
  const min = Math.max(1, Math.min(120, Number(t.minutos) || 15));
  TEMP.fin = Date.now() + min * 60000;
  const b = $('h-temp'); b.hidden = false; b.innerHTML = '';
  const reloj = el('p', 'temp-reloj'); reloj.setAttribute('role', 'timer'); reloj.setAttribute('aria-live', 'off');
  const dice = el('p', 'temp-dice'); dice.setAttribute('role', 'status');
  const parar = boton('Parar', 'suave', () => { paraTemporizador(); });
  b.append(reloj, parar, dice);
  const pinta = () => {
    const q = Math.max(0, TEMP.fin - Date.now());
    const m = Math.floor(q / 60000), s = Math.floor(q / 1000) % 60;
    reloj.textContent = 'Tu rato: ' + m + ':' + String(s).padStart(2, '0');
    reloj.setAttribute('aria-label', 'Quedan ' + m + ' minutos y ' + s + ' segundos');
    if (q > 0) return;
    clearInterval(TEMP.int); TEMP.int = null;
    reloj.textContent = 'Tu rato: 0:00';
    dice.textContent = t.al_acabar || 'Se acabó tu rato. Lo que quede, para el de mañana. Cierra aquí y vuelve a lo que estabas haciendo.';
    parar.textContent = 'Cerrar';
    b.classList.add('acabado');
    tono();
  };
  b.classList.remove('acabado');
  pinta(); TEMP.int = setInterval(pinta, 1000);
  dice.textContent = 'Empieza tu rato de ' + min + ' minutos. Puedes pararlo cuando quieras.';
  if (alEmpezar) alEmpezar();
}

/* --- El audio guiado (nota del 18-11) -------------------------------------
   Solo si el portal tiene el archivo (`audios` en `mios`). Se carga al
   pulsar, no antes (preload none). */
let AUDIOS = {};
function ponAudio(def) {
  const c = $('h-audio'); if (!c) return;
  c.innerHTML = ''; c.hidden = true;
  const a = def && def.audio, f = a && a.id && AUDIOS[a.id];
  if (!f) return;
  const dur = Number(a.duracion_s) || 0;
  const txt = 'Escuchar' + (a.titulo ? ': ' + a.titulo : '') + (dur ? ' (' + (dur >= 60 ? Math.floor(dur / 60) + ' min ' : '') + (dur % 60 ? dur % 60 + ' s' : '') + ')' : '');
  const b = boton(txt.replace(/\s+\)/, ')'), 'suave', () => {
    const au = document.createElement('audio'); au.controls = true; au.preload = 'none'; au.src = 'audios/' + f;
    au.setAttribute('aria-label', a.titulo || 'Audio guiado');
    b.replaceWith(au); au.play().catch(() => {});
  });
  c.append(b, el('span', 'apunte', ' Si en algún momento te sienta mal, páralo.')); c.hidden = false;
}

/* --- «Apuntar» en un toque y «Mi rato» (nota del 02-12) ------------------- */
async function guardaFila(fecha, fila, uid, tarea) {
  uid = uid || uidNuevo(); tarea = tarea || HERR.tarea;
  const copia = { fecha, fila, guardado: new Date().toISOString() };
  const r = await api('entrada', { id: tarea, uid, fecha,
    cifrado: sellarHaciaElMac(sobreEntrada(uid, fecha, fila, false, tarea), macPublica),
    copia: sellarHaciaElMac(copia, miPublica) });
  if (!r.ok) return { ok: false, error: r.j.error };
  const prev = HERR.entradas.find(x => x.uid === uid);
  HERR.entradas = HERR.entradas.filter(x => x.uid !== uid).concat([{ uid, fecha, fila, creado: (prev && prev.creado) || new Date().toISOString(), tarea }]);
  return { ok: true, uid };
}
function cajaRapido(def, b) {
  const col = (b.columnas || []).find(c => c.id === def.rapido);
  if (!col) return null;
  const caja = el('div', 'reg-rapido');
  const abre = boton('Apuntar', 'reg-rapido-b', () => { abre.hidden = true; form.hidden = false; inp.focus(); });
  const form = el('div', 'reg-rapido-f'); form.hidden = true;
  const lab = el('label', 'campo-h');
  lab.appendChild(el('span', 'rotulo', corto(col.rotulo)));
  const inp = document.createElement('input'); inp.type = 'text'; inp.maxLength = 300; inp.autocomplete = 'off';
  lab.appendChild(inp);
  const est = el('p', 'apunte'); est.setAttribute('role', 'status');
  const g = boton('Guardar', '', async () => {
    const t = inp.value.trim();
    if (!t) { est.textContent = 'Escribe en pocas palabras qué te preocupa.'; inp.focus(); return; }
    g.disabled = true;
    try {
      const fila = { [col.id]: t };
      const m = colMomento(b); if (m) fila[m.id] = ahoraMomento();
      const r = await guardaFila(hoyISO(), fila);
      if (!r.ok) { est.textContent = r.error === 'despacio' ? 'Demasiados seguidos: espera un poco. Lo escrito sigue aquí.' : 'No se ha podido guardar. Inténtalo otra vez: lo escrito sigue aquí.'; return; }
      pintaRegistro('✓ Apuntada. Ahora no: a tu rato.');
    } finally { g.disabled = false; }
  });
  const x = boton('Cancelar', 'enlace-boton', () => { inp.value = ''; form.hidden = true; abre.hidden = false; est.textContent = ''; });
  inp.addEventListener('keydown', (ev) => { if (ev.key === 'Enter') { ev.preventDefault(); g.click(); } });
  const bs = el('p', 'reg-botones'); bs.append(g, x);
  form.append(lab, bs, est);
  caja.append(abre, form);
  return caja;
}
function colsRato(def, b) {
  const m = colMomento(b);
  return colsEntrada(b).filter(c => c.id !== def.rapido && (!m || c.id !== m.id));
}
function pendientesRato(def, b) {
  const pc = (def.rato && def.rato.pendiente) || (colsRato(def, b).filter(c => (pista(c) || {}).tipo === 'opciones').pop() || {}).id;
  return HERR.entradas.filter(e => pc && !String((e.fila || {})[pc] || '').trim())
    .sort((a, x) => (a.fecha < x.fecha ? -1 : a.fecha > x.fecha ? 1 : (a.creado < x.creado ? -1 : 1)));
}
/* «Mi rato»: una a una, las que aún no tienen respuesta, con lo que se
   decide en el rato. «Guardar y siguiente», «Saltar» o «Terminar». */
function pintaRato(raiz) {
  const def = HERR.def, b = HERR.principal;
  const pend = pendientesRato(def, b).filter(e => !(HERR.rato.saltadas || []).includes(e.uid));
  const caja = el('section', 'reg-rato caja'); caja.setAttribute('aria-labelledby', 'rato-t');
  const h = el('h2', 'titulo-h', 'Tu rato'); h.id = 'rato-t'; h.tabIndex = -1; caja.appendChild(h);
  if (!pend.length) {
    caja.appendChild(el('p', null, (HERR.rato.hechas ? 'Ya está: has pasado por todas.' : 'No tienes ninguna apuntada pendiente.')
      + (TEMP.fin > Date.now() ? ' Cierra aquí y vuelve a lo que estabas haciendo, aunque quede tiempo.' : ' Cierra aquí y vuelve a lo que estabas haciendo.')));
    caja.appendChild(boton('Terminar mi rato', 'suave', () => { HERR.rato = null; pintaRegistro(); }));
    raiz.appendChild(caja); return;
  }
  const e = pend[0];
  const col = (b.columnas || []).find(c => c.id === def.rapido), m = colMomento(b);
  caja.appendChild(el('p', 'apunte', (pend.length === 1 ? 'Te queda una.' : 'Te quedan ' + pend.length + '.') + (m && e.fila[m.id] ? ' Apuntada: ' + e.fila[m.id] + '.' : '')));
  if (col) caja.appendChild(el('blockquote', 'rato-que', String(e.fila[col.id] || '')));
  const f = el('div', 'reg-editor rato-campos');
  const cols = colsRato(def, b);
  cols.forEach(c => f.appendChild(control(pista(c), { clave: 'col', id: c.id, valor: e.fila[c.id] || '', rotulo: c.rotulo, multilinea: (c.ancho || 4) >= 6, lineas: 2 })));
  caja.appendChild(f);
  conDepende(f, cols);
  const ex = cajaExtras(extrasDe(e.fila, b)); if (ex) caja.appendChild(ex);
  const est = el('p', 'apunte'); est.setAttribute('role', 'status');
  const bs = el('p', 'reg-botones');
  const g = boton('Guardar y siguiente', '', async () => {
    const nueva = Object.assign({}, e.fila);
    f.querySelectorAll('[data-col]').forEach(i => { nueva[i.dataset.col] = i.value; });
    g.disabled = true;
    try {
      const r = await guardaFila(e.fecha, nueva, e.uid, e.tarea);
      if (!r.ok) { est.textContent = 'No se ha podido guardar. Inténtalo otra vez: lo marcado sigue aquí.'; return; }
      HERR.rato.hechas = (HERR.rato.hechas || 0) + 1;
      pintaRegistro();
    } finally { g.disabled = false; }
  });
  const s = boton('Saltar esta', 'suave', () => { (HERR.rato.saltadas = HERR.rato.saltadas || []).push(e.uid); pintaRegistro(); });
  const t = boton('Terminar mi rato', 'enlace-boton', () => { HERR.rato = null; pintaRegistro(); });
  bs.append(g, s, t);
  caja.append(bs, est);
  raiz.appendChild(caja);
}

/* --- «Ordenar por lo que cuesta» (nota del 03-12) ------------------------- */
function botonOrdenar(def, b) {
  const c = (b.columnas || []).find(x => x.id === def.ordenar);
  if (!c) return null;
  const caja = el('p', 'reg-ordenar');
  const est = el('span', 'apunte'); est.setAttribute('role', 'status');
  const bt = boton('Ordenar por ' + corto(c.rotulo).toLowerCase() + ', de menos a más', 'suave', () => {
    const v = camposDelForm();
    const libres = idsTabla(b).filter(x => !x.fija).map(x => x.n);
    const filas = libres.map(n => { const o = {}; b.columnas.forEach(k => { o[k.id] = v[b.id + '.' + n + '.' + k.id] || ''; }); return o; });
    const num = (o) => { const x = Number(String(o[c.id] || '').replace(',', '.')); return String(o[c.id] || '').trim() !== '' && isFinite(x) ? x : Infinity; };
    const llena = (o) => b.columnas.some(k => String(o[k.id] || '').trim());
    const orden = filas.map((o, i) => ({ o, i })).sort((a, x) => (llena(x.o) - llena(a.o)) || (num(a.o) - num(x.o)) || (a.i - x.i)).map(z => z.o);
    libres.forEach((n, j) => b.columnas.forEach(k => { v[b.id + '.' + n + '.' + k.id] = orden[j][k.id]; }));
    if (HERR.modo === 'vivo') montaVivo(v, HERR.actualizado); else montaUna(v);
    const prim = document.querySelector('#h-cuerpo [data-campo]'); if (prim) marcaCambio(prim);
    const nb = document.querySelector('#h-cuerpo .reg-ordenar button'); if (nb) nb.focus();
    const ne = document.querySelector('#h-cuerpo .reg-ordenar .apunte'); if (ne) ne.textContent = 'Ordenado: arriba, lo que menos cuesta.';
  });
  caja.append(bt, est);
  return caja;
}

function editaEntrada(e) {
  const b = HERR.principal, diario = esDiario(b), cols = colsEntrada(b);
  /* Un día, un apunte: si ese día ya tiene, se abre ése. */
  if (!e.uid && diario) { const ex = HERR.entradas.find(x => x.fecha === e.fecha); if (ex) e = Object.assign({}, ex, { otroDia: e.otroDia, medias: e.medias }); }
  const hoy = hoyISO(), ayer = sumaDias(hoy, -1);
  /* Lo que dejó a medias en esta página para este mismo apunte. */
  const d = leeLocal(claveApunte());
  const suyo = d && (e.medias || (e.uid ? d.uid === e.uid : (!d.uid && d.fecha === (e.fecha || hoy))));
  const fila = suyo ? (d.fila || {}) : (e.fila || {});
  HERR.editando = { uid: e.uid || null, base: JSON.stringify(e.fila || {}) };
  $('h-pdf').hidden = true; $('h-todo').hidden = true; $('h-guardado').textContent = '';
  const c = $('h-cuerpo'); c.innerHTML = '';
  const f = el('div', 'herr reg-editor');
  f.appendChild(el('h2', 'titulo-h', e.uid ? 'Corregir un apunte' : (diario ? 'Apuntar el día' : 'Nuevo apunte')));
  if (suyo) f.appendChild(el('p', 'nota info', 'Aquí está lo que dejaste a medias hace un momento. Revísalo y pulsa «Guardar».'));
  /* De qué día es (04-11): «Hoy · Ayer · Otro día» a un toque. Se
     rellena a menudo al día siguiente, y antes eso era buscar un enlace
     y un calendario. */
  const cuando = el('div', 'reg-cuando'); cuando.setAttribute('role', 'group'); cuando.setAttribute('aria-label', 'De qué día es');
  const lf = el('label', 'campo-h reg-otro');
  lf.appendChild(el('span', 'rotulo', 'Día'));
  const fi = document.createElement('input'); fi.type = 'date'; fi.id = 'reg-fecha';
  fi.max = hoy; fi.min = sumaDias(hoy, -60); fi.value = (suyo && d.fecha) || e.fecha || hoy;
  lf.appendChild(fi);
  const bHoy = boton('Hoy', 'reg-chip', () => ponFecha(hoy, false));
  const bAyer = boton('Ayer', 'reg-chip', () => ponFecha(ayer, false));
  const bOtro = boton('Otro día', 'reg-chip', () => { lf.hidden = false; marca(); fi.focus(); });
  [bHoy, bAyer, bOtro].forEach(x => { x.className = 'reg-chip'; });
  const marca = () => {
    const otro = !lf.hidden || (fi.value !== hoy && fi.value !== ayer);
    bHoy.setAttribute('aria-pressed', String(!otro && fi.value === hoy));
    bAyer.setAttribute('aria-pressed', String(!otro && fi.value === ayer));
    bOtro.setAttribute('aria-pressed', String(otro));
  };
  const alCambiar = () => {
    if (!fi.value) return;
    f.querySelector('.reg-dia-t').textContent = diaLargo(fi.value);
    marca();
    if (diario && !e.uid) { const ex = HERR.entradas.find(x => x.fecha === fi.value); if (ex) { editaEntrada(Object.assign({}, ex, { otroDia: true })); return; } }
    marcaCambio(fi);
  };
  const ponFecha = (v, otro) => { fi.value = v; lf.hidden = !otro; alCambiar(); };
  fi.addEventListener('change', alCambiar);
  lf.hidden = !(fi.value !== hoy && fi.value !== ayer);
  const chips = el('div', 'reg-cuando-b'); chips.append(bHoy, bAyer, bOtro);
  cuando.appendChild(chips);
  f.appendChild(el('p', 'reg-dia-t', diaLargo(fi.value)));
  f.append(cuando, lf);
  marca();
  if (b.ejemplo) {
    const fx = colsFijas(b);
    const ej = b.columnas.map((col, j) => fx.includes(j) || !b.ejemplo[j] ? null : corto(col.rotulo) + ': ' + b.ejemplo[j]).filter(Boolean);
    /* Plegado, como en las fichas: se mira una vez y luego estorba. */
    if (ej.length) {
      const d = el('details', 'reg-ejemplo');
      d.appendChild(el('summary', null, 'Ver un ejemplo'));
      const ul = el('ul'); ej.forEach(x => ul.appendChild(el('li', null, x)));
      d.appendChild(ul); f.appendChild(d);
    }
  }
  cols.forEach(col => {
    const largo = (b.alto || 0) > 1.2 || (col.ancho || 4) >= 8 || col.rotulo.length > 40;
    /* 10-12: «Cuándo», relleno solo al apuntar uno nuevo (se puede corregir). */
    const valor = fila[col.id] || (col.entrada === 'momento' && !e.uid ? ahoraMomento() : '');
    f.appendChild(control(pista(col), { clave: 'col', id: col.id, valor, rotulo: col.rotulo, multilinea: largo, lineas: 3 }));
  });
  /* 10-12: columnas que dependen de otra, «✓ Hecho» y lo de la versión anterior. */
  conDepende(f, cols);
  conHecho(f, cols);
  const ex = cajaExtras(extrasDe(e.fila || {}, b));
  if (ex) f.appendChild(ex);
  ponAyudaRueda(HERR.def, f);
  const est = el('p', 'apunte'); est.id = 'reg-estado'; est.setAttribute('role', 'status');
  const bs = el('p', 'reg-botones');
  const g = boton('Guardar', '', async () => { g.disabled = true; try { await guardaEntrada(e); } finally { g.disabled = false; } });
  bs.appendChild(g);
  if (e.uid) {
    let seguro = false;
    const q = boton('Quitar este apunte', 'suave', async () => {
      if (!seguro) { seguro = true; q.textContent = '¿Seguro? Pulsa otra vez para quitarlo'; return; }
      await quitaEntrada(e);
    });
    bs.appendChild(q);
  }
  /* Cancelar con algo escrito pregunta antes de tirarlo: un toque sin
     querer no se lleva lo escrito. «← Volver» no lo tira: se queda a
     medias en este dispositivo. */
  let tirar = false;
  const x = boton('Cancelar', 'enlace-boton', () => {
    const cambiado = JSON.stringify(filaDelEditor()) !== HERR.editando.base && Object.values(filaDelEditor()).some(v => String(v).trim());
    if (cambiado && !tirar) { tirar = true; x.textContent = '¿Descartar lo escrito? Pulsa otra vez'; return; }
    borraLocal(claveApunte());
    pintaRegistro();
  });
  bs.appendChild(x);
  f.append(bs, est);
  c.appendChild(f);
  window.scrollTo(0, 0);
}

function sobreEntrada(uid, fecha, fila, borrada, tarea) {
  const b = HERR.principal;
  const n = esDiario(b) ? diaSemana(fecha) + 1 : 1;
  const campos = {};
  Object.keys(fila || {}).forEach(k => { campos[b.id + '.' + n + '.' + k] = fila[k]; });
  return conBiblioteca({ herramienta: HERR.def.id, tarea: tarea || HERR.tarea, modo: 'registro', entrada: { uid, fecha, borrada: !!borrada },
           tabla: b.id, fila: fila || {}, campos, semana: lunesDe(fecha),
           completado_en: ahoraLocal(), origen: 'cuenta', cod_web: miCod });
}

async function guardaEntrada(e) {
  const est = $('reg-estado');
  const fecha = $('reg-fecha').value;
  if (!fecha || fecha > hoyISO()) { est.textContent = 'Elige un día de hoy hacia atrás.'; return; }
  const fila = filaDelEditor();
  if (!Object.values(fila).some(v => v.trim())) { est.textContent = 'Escribe algo antes de guardar.'; return; }
  /* 10-12: lo de la versión anterior de la herramienta, se conserva. */
  const viejo = e.uid ? (HERR.entradas.find(x => x.uid === e.uid) || {}).fila : null;
  Object.assign(fila, Object.assign(extrasDe(viejo || e.fila || {}, HERR.principal), filaDelEditor()));
  let uid = e.uid, tarea = e.tarea || HERR.tarea;
  if (!uid && esDiario(HERR.principal)) { const ex = HERR.entradas.find(x => x.fecha === fecha); if (ex) { uid = ex.uid; tarea = ex.tarea || tarea; } }
  uid = uid || uidNuevo();
  const copia = { fecha, fila, guardado: new Date().toISOString() };
  const r = await api('entrada', { id: tarea, uid, fecha,
    cifrado: sellarHaciaElMac(sobreEntrada(uid, fecha, fila, false, tarea), macPublica),
    copia: sellarHaciaElMac(copia, miPublica) });
  if (!r.ok) { est.textContent = r.j.error === 'despacio' ? 'Demasiados cambios seguidos: espera un poco. Lo escrito sigue aquí.' : 'No se ha podido guardar. Inténtalo otra vez: lo escrito sigue aquí.'; return; }
  borraLocal(claveApunte());
  HERR.entradas = HERR.entradas.filter(x => x.uid !== uid).concat([{ uid, fecha, fila, creado: new Date().toISOString(), tarea }]);
  pintaRegistro(fecha === hoyISO() ? '✓ Guardado. Lo de hoy, apuntado.' : '✓ Guardado: ' + diaLargo(fecha).toLowerCase() + '.');
}

async function quitaEntrada(e) {
  const r = await api('entrada', { id: e.tarea || HERR.tarea, uid: e.uid, fecha: e.fecha, borrar: true,
    cifrado: sellarHaciaElMac(sobreEntrada(e.uid, e.fecha, null, true, e.tarea), macPublica) });
  if (!r.ok) { $('reg-estado').textContent = 'No se ha podido quitar. Inténtalo otra vez.'; return; }
  borraLocal(claveApunte());
  HERR.entradas = HERR.entradas.filter(x => x.uid !== e.uid);
  pintaRegistro('Apunte quitado.');
}

/* --- PDF ----------------------------------------------------------------
   Una semana de un registro = la ficha de papel rellena con sus apuntes. */
function hojaSemana(l) {
  const def = HERR.def, b = HERR.principal;
  const es = HERR.entradas.filter(e => lunesDe(e.fecha) === l).sort((a, x) => (a.fecha > x.fecha ? 1 : -1));
  const valores = Object.assign({}, HERR.resto || {});
  valores.semana = fecha(l);
  const primera = colsEntrada(b)[0];
  es.forEach((e, i) => {
    const n = esDiario(b) ? diaSemana(e.fecha) + 1 : i + 1;
    Object.keys(e.fila).forEach(k => { valores[b.id + '.' + n + '.' + k] = e.fila[k]; });
    /* En una tabla sin días, que se sepa de qué día es cada fila. */
    if (!esDiario(b) && primera && !e.fila[primera.id]) valores[b.id + '.' + n + '.' + primera.id] = diaLargo(e.fecha);
  });
  return { def: ampliaDef(def, valores), valores,
           sub: 'Semana del ' + fecha(l) + ' al ' + fecha(sumaDias(l, 6)) };
}

function imprimeHojas(hojas) {
  if (!hojas.length) return;
  const cont = $('h-imprimir'); cont.innerHTML = '';
  if (cont.parentNode !== document.body) document.body.appendChild(cont);
  hojas.forEach((h, i) => {
    const s = el('div', 'hoja' + (i ? ' salto' : ''));
    s.appendChild(el('h1', null, h.def.titulo));
    if (h.sub || h.def.subtitulo) s.appendChild(el('p', 'apunte', h.sub || h.def.subtitulo));
    if (h.def.riesgo) {
      const a = el('div', 'auxilio');
      a.appendChild(el('p', null, 'Si no puedes mantenerte a salvo: 024 (24 horas, gratuito) o 112. Fuera de España, al 112.'));
      s.appendChild(a);
    }
    s.appendChild(pintaBloques(h.def, h.valores, 'texto', true));
    cont.appendChild(s);
  });
  let estilo = document.getElementById('h-pagina');
  if (!estilo) { estilo = document.createElement('style'); estilo.id = 'h-pagina'; document.head.appendChild(estilo); }
  estilo.textContent = '@page { size: A4 ' + (hojas[0].def.apaisado ? 'landscape' : 'portrait') + '; margin: 14mm; }';
  window.print();
}
$('h-todo').addEventListener('click', () => {
  if (!HERR || HERR.modo !== 'registro') return;
  const semanas = [...new Set(HERR.entradas.map(e => lunesDe(e.fecha)))].sort();
  imprimeHojas(semanas.map(hojaSemana));
});

$('h-volver').addEventListener('click', () => { if (SUBIDA.pendiente) subeBorrador(); paraTemporizador(); if (HERR) HERR.rato = null; panel(); });

/* El plan de seguridad: se busca entre sus copias enviadas (se abren
   aquí, con su clave) la más reciente que sea de riesgo. */
function buscaPlan(copias, v) {
  PLAN = null;
  for (const d of copias) {               // vienen de la más nueva a la más vieja
    if (Number(d.para_v) !== Number(v)) continue;
    api('abrir&id=' + encodeURIComponent(d.id)).then(r => {
      if (PLAN || !r.ok || !r.j.cifrado) return;
      try {
        const c = abrirDelMac(r.j.cifrado, miPublica, privada);
        if (c.def && (c.def.id === 'plan-seguridad' || (c.def.riesgo && c.def.id !== 'tarjeta-diaria')) && !PLAN) { PLAN = d.id; $('b-plan').hidden = false; }
      } catch (_) {}
    });
  }
  $('b-plan').hidden = true;
}
$('b-plan').addEventListener('click', () => { if (PLAN_TAREA) abrirHerramienta(PLAN_TAREA); else if (PLAN) abrirCopia(PLAN); });

/* --- Cambiar la contraseña sin perder nada (29-12) ----------------------- */
$('b-cambiar').addEventListener('click', () => {
  const f = $('f-cambiar'), abre = f.hidden;
  f.hidden = !abre; $('b-cambiar').setAttribute('aria-expanded', String(abre)); $('cc-estado').textContent = '';
  if (abre) { $('cc-correo').value = miCorreo || ''; $('cc-actual').focus(); }
});
$('f-cambiar').addEventListener('submit', async (ev) => {
  ev.preventDefault();
  const actual = $('cc-actual').value, n1 = $('cc-1').value, est = $('cc-estado');
  const no = (t, c) => { est.textContent = t; $(c).focus(); };
  if (!actual) return no('Falta la contraseña de ahora.', 'cc-actual');
  if (n1.length < 10) return no('La nueva necesita al menos diez caracteres.', 'cc-1');
  if (n1 !== $('cc-2').value) return no('Las dos nuevas no son la misma.', 'cc-2');
  if (n1 === actual) return no('La nueva es igual que la de ahora.', 'cc-1');
  $('cc-ok').disabled = true; est.textContent = 'Cambiándola…';
  let mandada = false;
  try {
    const s = await api('sal', { correo: miCorreo });
    if (!s.j.sal) throw new Error('SIN_RED');
    let authViejo = null;
    const llave = await entrarConServidor(actual, s.j.sal, async (auth) => {
      const r = await api('cambiar_clave', { actual: auth });
      if (!r.ok) throw new Error(r.estado === 429 ? 'ESPERA' : r.estado === 403 ? 'NO_ES' : 'SIN_RED');
      authViejo = auth; return r.j.envuelta;
    });
    const n = await cambiarContrasena(llave, n1);
    /* Antes de mandarla: ¿la nueva abre de verdad la misma llave? Si no,
       no se toca nada. Guardar una que no abre sería dejarla fuera. */
    const prueba = await entrarConServidor(n1, n.sal, async () => n.privadaEnvuelta);
    const igual = prueba.length === llave.length && prueba.every((x, i) => x === llave[i]);
    olvidarPrivada(prueba); olvidarPrivada(llave);
    if (!igual) throw new Error('NO_ABRE');
    mandada = true;
    const r = await api('cambiar_clave', { actual: authViejo, sal: n.sal, auth: n.auth, envuelta: n.privadaEnvuelta });
    if (!r.ok) { if (r.estado !== 409 && r.estado < 500) mandada = false; throw new Error('no'); }
    $('f-cambiar').reset(); $('f-cambiar').hidden = true; $('b-cambiar').setAttribute('aria-expanded', 'false');
    est.textContent = 'Contraseña cambiada. La próxima vez, entra con la nueva.';
    $('b-cambiar').focus();
  } catch (e) {
    const m = e && e.message;
    est.textContent = mandada ? 'No sé si se ha llegado a guardar. La próxima vez prueba con la nueva y, si no entra, con la de antes.'
      : m === 'NO_ES' ? 'La contraseña de ahora no es esa. No se ha cambiado nada.'
      : m === 'ESPERA' ? 'Demasiados intentos seguidos. Espera 15 minutos. No se ha cambiado nada.'
      : 'No se ha podido cambiar: sigue valiendo la de ahora. Inténtalo otra vez.';
  } finally { $('cc-ok').disabled = false; }
});
$('c-accesos').addEventListener('toggle', async () => {
  if (!$('c-accesos').open) return;
  const r = await api('accesos');
  const ul = $('accesos'); ul.innerHTML = '';
  ((r.j && r.j.accesos) || []).forEach(a => {
    const li = document.createElement('li');
    li.textContent = fecha(a.cuando) + ', ' + hora(a.cuando) + ' · ' + a.que;
    if (!Number(a.ok)) li.className = 'fallo';
    ul.appendChild(li);
  });
  if (!ul.children.length) ul.appendChild(Object.assign(document.createElement('li'), { textContent: 'Nada todavía.' }));
});
</script>
HTML;

adr_pagina('Entrar | adricamente', $cuerpo, $guion);
