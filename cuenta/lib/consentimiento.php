<?php
/* El formulario del consentimiento informado: los campos, lo que se declara
   al firmar y las etiquetas con las que se enseña lo ya firmado.
   -------------------------------------------------------------------
   28-12: antes iba dentro de index.php, oculto, y lo recibía cualquiera que
   abriera /cuenta/ sin sesión. Ahora
   solo lo da api.php (acción ci_formulario) con la sesión iniciada.

   OJO con `etiquetas`: es lo que se firmó en su día con el consentimiento
   de entonces. No se actualiza a la identificación de ahora: cambiaría lo
   que dice una firma ya hecha. Lo del v3 va con claves nuevas,
   y al ponerlo se cambia ADR_CI_FORMULARIO_V (lib/db.php), que hasta
   entonces no deja quitar la pausa. */

/* Este fichero es código, no una página: 404 si se pide por URL (ver
   lib/arranque.php). */
if (!defined('ADR_DENTRO')) { http_response_code(404); exit; }

function adr_ci_formulario(): array {
    /* 14-12 (Adrián), `ci-resumen`: quien ya firmó antes con sus datos no los
       vuelve a escribir. Salen de SU copia firmada (rellenaDeAntes) y se le
       enseñan para que los revise; solo los cambia si algo ha cambiado. */
    $html = <<<'HTML'
    <h2 class="ci-t">Tus datos</h2>
    <div id="ci-resumen" hidden>
      <p class="apunte">Son los de tu firma anterior. Los necesita el centro para identificarte en tu historia clínica y van
      cifrados desde este dispositivo hasta el centro. Revísalos: si todo sigue igual, solo tienes que firmar abajo.</p>
      <dl class="ci-resumen" id="ci-resumen-l"></dl>
      <p><button class="boton suave" type="button" id="ci-cambiar">Ha cambiado algo: corregir mis datos</button></p>
    </div>
    <div id="ci-campos">
    <p class="apunte">Los necesita el centro para identificarte en tu historia clínica. Van
    cifrados desde este dispositivo hasta el centro: el servidor de esta web no los puede leer.
    Los campos con * son obligatorios.</p>
    <div class="ci-fila">
      <div class="campo"><label for="ci-nombre">Nombre *</label>
        <input type="text" id="ci-nombre" autocomplete="given-name" maxlength="60" required></div>
      <div class="campo"><label for="ci-apellidos">Apellidos *</label>
        <input type="text" id="ci-apellidos" autocomplete="family-name" maxlength="80" required></div>
    </div>
    <div class="ci-fila">
      <div class="campo"><label for="ci-doc-tipo">Documento *</label>
        <select id="ci-doc-tipo"><option value="DNI">DNI</option><option value="NIE">NIE</option>
        <option value="Pasaporte">Pasaporte</option></select></div>
      <div class="campo"><label for="ci-doc">Número *</label>
        <input type="text" id="ci-doc" autocomplete="off" maxlength="20" spellcheck="false"
               autocapitalize="characters" required aria-describedby="ci-doc-p">
        <p class="pista" id="ci-doc-p">Con la letra. Por ejemplo, 12345678Z.</p></div>
    </div>
    <div class="ci-fila">
      <div class="campo"><label for="ci-nac">Fecha de nacimiento *</label>
        <input type="date" id="ci-nac" autocomplete="bday" required></div>
      <div class="campo"><label for="ci-tel">Teléfono *</label>
        <input type="tel" id="ci-tel" autocomplete="tel" maxlength="20" required aria-describedby="ci-tel-p">
        <p class="pista" id="ci-tel-p">Por si se corta la videollamada.</p></div>
    </div>
    <h3 class="ci-st">Domicilio</h3>
    <div class="campo"><label for="ci-dir">Dirección *</label>
      <input type="text" id="ci-dir" autocomplete="street-address" maxlength="120" required
             placeholder="Calle, número, piso"></div>
    <div class="ci-fila ci-tres">
      <div class="campo"><label for="ci-cp">Código postal *</label>
        <input type="text" id="ci-cp" autocomplete="postal-code" inputmode="numeric" maxlength="5" required></div>
      <div class="campo"><label for="ci-loc">Localidad *</label>
        <input type="text" id="ci-loc" autocomplete="address-level2" maxlength="60" required></div>
      <div class="campo"><label for="ci-prov">Provincia *</label>
        <input type="text" id="ci-prov" autocomplete="address-level1" maxlength="40" required></div>
    </div>
    <p class="pista ci-pista">Este servicio es solo para personas que residen en España.</p>

    <h3 class="ci-st">Persona de contacto en una emergencia <span class="ci-op">(opcional)</span></h3>
    <p class="apunte">Solo se usaría si hubiera un riesgo grave para tu vida. Si pones a alguien,
    díselo.</p>
    <div class="ci-fila ci-tres">
      <div class="campo"><label for="ci-em-nombre">Nombre</label>
        <input type="text" id="ci-em-nombre" maxlength="80" autocomplete="off"></div>
      <div class="campo"><label for="ci-em-rel">Relación</label>
        <input type="text" id="ci-em-rel" maxlength="40" autocomplete="off" placeholder="Pareja, madre…"></div>
      <div class="campo"><label for="ci-em-tel">Teléfono</label>
        <input type="tel" id="ci-em-tel" maxlength="20" autocomplete="off"></div>
    </div>

    </div>
    <h3 class="ci-st">Al firmar, declaras que</h3>
    <ul class="ci-declara" id="ci-declara">
      <li data-k="atencion">Has leído este documento, has podido preguntar tus dudas y consientes la atención psicológica.</li>
      <li data-k="online">Sabes que las sesiones pueden ser por videollamada (Google Meet), en las condiciones que explica
      el documento, y que no puedes grabarlas por tu cuenta.</li>
      <li data-k="practicas">Sabes que te atiende Adrián Cuñat Andrés, psicólogo colegiado nº CM03836, cursando el Máster en
      Psicología General Sanitaria, en prácticas supervisadas en el centro sanitario Neurococos; que tu
      caso se revisa con un profesional colegiado del centro, sujeto a secreto profesional; y que puedes
      pedir que te atienda otro profesional del centro.</li>
      <li data-k="mayor_y_residente">Eres mayor de 18 años y resides en España.</li>
    </ul>
HTML;
    return [
        'html' => $html,
        /* En primera persona: es lo que viaja con la firma (casillas_texto).
           Dice lo mismo que la lista `ci-declara` de arriba: si cambia una,
           cambia la otra. */
        'declara' => [
            'atencion' => 'He leído este documento, he podido preguntar mis dudas y consiento la atención psicológica.',
            'online' => 'Sé que las sesiones pueden ser por videollamada (Google Meet), en las condiciones que explica el documento, y que no puedo grabarlas por mi cuenta.',
            'practicas' => 'Sé que me atiende Adrián Cuñat Andrés, psicólogo colegiado nº CM03836, cursando el Máster en Psicología General Sanitaria, en prácticas supervisadas en el centro sanitario Neurococos; que mi caso se revisa con un profesional colegiado del centro, sujeto a secreto profesional; y que puedo pedir que me atienda otro profesional del centro.',
            'mayor_y_residente' => 'Soy mayor de 18 años y resido en España.'
        ],
        'etiquetas' => [
            'atencion' => 'Consiento la atención psicológica.', 'online' => 'Sesiones por videollamada; no puedo grabarlas por mi cuenta.',
            'practicas' => 'Me atiende un psicólogo en prácticas supervisadas en Neurococos.', 'mayor_y_residente' => 'Soy mayor de 18 años y resido en España.',
            'resultados_anonimos' => 'Uso anónimo de mis puntuaciones', 'memoria_practicas' => 'Mi caso, anonimizado, en la memoria de prácticas'
        ],
        'menor' => 'Este servicio es para mayores de 18 años. Escríbeme a hola@adricamente.com y te digo a quién acudir.',
    ];
}
