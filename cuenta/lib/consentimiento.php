<?php
/* El formulario del consentimiento informado (v3): los campos, lo que se
   declara al firmar, el aviso y las etiquetas con las que se enseña lo ya
   firmado.
   -------------------------------------------------------------------
   28-12: antes iba dentro de index.php, oculto, y lo recibía cualquiera que
   abriera /cuenta/ sin sesión. Ahora
   solo lo da api.php (acción ci_formulario) con la sesión iniciada.

   29-12 (encargo de Legal): el del v3. EL TEXTO QUE SE FIRMA NO ESTÁ AQUÍ:
   lo monta el Mac con los .md de Legal (consentimientos_v3.py) y llega
   sellado a cada persona, con qué documento es dentro del sobre. El
   servidor no sabe cuál le ha tocado a quién. Las dos casillas (grabar y
   usar inteligencia artificial) tampoco están aquí: salen del propio texto,
   para que lo que se marca sea, letra por letra, lo que dice el documento.

   OJO con `etiquetas`: es lo que se firmó en su día con el consentimiento
   de entonces. No se actualiza a la identificación de ahora: cambiaría lo
   que dice una firma ya hecha. Lo del v3 va con claves nuevas. */

/* Este fichero es código, no una página: 404 si se pide por URL (ver
   lib/arranque.php). */
if (!defined('ADR_DENTRO')) { http_response_code(404); exit; }

/** Las edades. Se pueden cambiar en adr-config.php con `ci_edades` (las
 *  mismas claves) sin tocar el código. */
const ADR_CI_EDADES = ['minima' => 12, 'sola' => 16, 'adulta' => 18];

/** España y los otros 26. Se atiende a quien vive en la Unión Europea. */
const ADR_CI_PAISES = ['España', 'Alemania', 'Austria', 'Bélgica', 'Bulgaria', 'Chequia', 'Chipre', 'Croacia', 'Dinamarca',
    'Eslovaquia', 'Eslovenia', 'Estonia', 'Finlandia', 'Francia', 'Grecia', 'Hungría', 'Irlanda', 'Italia', 'Letonia',
    'Lituania', 'Luxemburgo', 'Malta', 'Países Bajos', 'Polonia', 'Portugal', 'Rumanía', 'Suecia'];

function adr_ci_formulario(array $ADR = []): array {
    $e = ADR_CI_EDADES;
    foreach ((array)($ADR['ci_edades'] ?? []) as $k => $v) if (isset($e[$k]) && is_int($v)) $e[$k] = $v;
    $paises = implode('', array_map(fn($p) => '<option value="' . $p . '">' . $p . '</option>', ADR_CI_PAISES));

    /* Cada bloque (data-b) se enseña solo si el documento lo pide (`bloques`).
       14-12 (Adrián), `ci-resumen`: quien ya firmó antes con sus datos no los
       vuelve a escribir. Salen de SU copia firmada (rellenaDeAntes) y se le
       enseñan para que los revise; solo los cambia si algo ha cambiado. */
    $html = <<<HTML
    <h2 class="ci-t">Tus datos</h2>
    <div id="ci-resumen" hidden>
      <p class="apunte">Son los de tu firma anterior. Los necesita el centro para identificarte en la historia clínica y van
      cifrados desde este dispositivo hasta el centro. Revísalos: si todo sigue igual, no tienes que volver a escribirlos.</p>
      <dl class="ci-resumen" id="ci-resumen-l"></dl>
      <p><button class="boton suave" type="button" id="ci-cambiar">Ha cambiado algo: corregir mis datos</button></p>
    </div>
    <div id="ci-campos">
    <p class="apunte">Los necesita el centro para la historia clínica. Van
    cifrados desde este dispositivo hasta el centro: el servidor de esta web no los puede leer.
    Los campos con * son obligatorios.</p>
    <div class="ci-fila">
      <div class="campo"><label for="ci-nombre">Nombre *</label>
        <input type="text" id="ci-nombre" autocomplete="given-name" maxlength="60" required></div>
      <div class="campo"><label for="ci-apellidos">Apellidos *</label>
        <input type="text" id="ci-apellidos" autocomplete="family-name" maxlength="80" required></div>
    </div>
    <div class="ci-fila" data-b="documento">
      <div class="campo"><label for="ci-doc-tipo">Documento *</label>
        <select id="ci-doc-tipo"><option value="DNI">DNI</option><option value="NIE">NIE</option>
        <option value="Pasaporte">Pasaporte</option><option value="Documento de la UE">Documento de otro país de la UE</option></select></div>
      <div class="campo"><label for="ci-doc">Número *</label>
        <input type="text" id="ci-doc" autocomplete="off" maxlength="20" spellcheck="false"
               autocapitalize="characters" required aria-describedby="ci-doc-p">
        <p class="pista" id="ci-doc-p">Con la letra. Por ejemplo, 12345678Z.</p></div>
    </div>
    <div class="ci-fila">
      <div class="campo" data-b="nacimiento"><label for="ci-nac">Fecha de nacimiento *</label>
        <input type="date" id="ci-nac" autocomplete="bday" required></div>
      <div class="campo" data-b="telefono"><label for="ci-tel">Teléfono *</label>
        <input type="tel" id="ci-tel" autocomplete="tel" maxlength="20" required aria-describedby="ci-tel-p">
        <p class="pista" id="ci-tel-p">Si no es de España, con el prefijo. Por ejemplo, +351.</p></div>
    </div>
    <div data-b="domicilio">
    <h3 class="ci-st">Domicilio</h3>
    <div class="campo"><label for="ci-pais">País *</label>
      <select id="ci-pais" autocomplete="country-name" aria-describedby="ci-pais-p">$paises</select>
      <p class="pista" id="ci-pais-p">Atiendo a personas que viven en España o en otro país de la Unión Europea.</p></div>
    <div class="campo"><label for="ci-dir">Dirección *</label>
      <input type="text" id="ci-dir" autocomplete="street-address" maxlength="120" required
             placeholder="Calle, número, piso"></div>
    <div class="ci-fila ci-tres">
      <div class="campo"><label for="ci-cp">Código postal *</label>
        <input type="text" id="ci-cp" autocomplete="postal-code" maxlength="10" required></div>
      <div class="campo"><label for="ci-loc">Localidad *</label>
        <input type="text" id="ci-loc" autocomplete="address-level2" maxlength="60" required></div>
      <div class="campo"><label for="ci-prov" id="ci-prov-e">Provincia *</label>
        <input type="text" id="ci-prov" autocomplete="address-level1" maxlength="40"></div>
    </div>
    </div>

    <div data-b="emergencia">
    <h3 class="ci-st">Persona de contacto en una emergencia <span class="ci-op">(opcional)</span></h3>
    <p class="apunte" id="ci-em-t">Solo se usaría si hubiera un riesgo grave. Si pones a alguien, díselo.</p>
    <div class="ci-fila ci-tres">
      <div class="campo"><label for="ci-em-nombre">Nombre</label>
        <input type="text" id="ci-em-nombre" maxlength="80" autocomplete="off"></div>
      <div class="campo"><label for="ci-em-rel">Relación</label>
        <input type="text" id="ci-em-rel" maxlength="40" autocomplete="off" placeholder="Madre, amigo…"></div>
      <div class="campo"><label for="ci-em-tel">Teléfono</label>
        <input type="tel" id="ci-em-tel" maxlength="20" autocomplete="off"></div>
    </div>
    </div>

    <div data-b="confianza">
    <h3 class="ci-st">Un adulto de confianza</h3>
    <p class="apunte">Alguien a quien se pueda llamar si pasa algo durante una sesión. Díselo.</p>
    <div class="ci-fila">
      <div class="campo"><label for="ci-ad-nombre">Su nombre *</label>
        <input type="text" id="ci-ad-nombre" maxlength="80" autocomplete="off" required></div>
      <div class="campo"><label for="ci-ad-tel">Su teléfono *</label>
        <input type="tel" id="ci-ad-tel" maxlength="20" autocomplete="off" required></div>
    </div>
    </div>

    <div data-b="menor">
    <h3 class="ci-st">El o la adolescente</h3>
    <div class="ci-fila">
      <div class="campo"><label for="ci-me-nombre">Su nombre y apellidos *</label>
        <input type="text" id="ci-me-nombre" maxlength="140" autocomplete="off" required></div>
      <div class="campo" data-b="menor_nacimiento"><label for="ci-me-nac">Su fecha de nacimiento *</label>
        <input type="date" id="ci-me-nac" autocomplete="off" required></div>
    </div>
    </div>
    </div>

    <fieldset class="ci-grupo" data-b="patria" id="ci-patria">
      <legend class="ci-st">¿Quién firma? *</legend>
      <label class="opcion"><input type="radio" name="ci-patria" value="ambos"> <span>Los dos tenemos la patria potestad</span></label>
      <label class="opcion"><input type="radio" name="ci-patria" value="solo"> <span>Firmo solo yo, por ley o tutela (lo acredito)</span></label>
      <p class="apunte" id="ci-patria-p" role="status"></p>
      <div class="campo" id="ci-acredita-c" hidden><label for="ci-acredita">El documento que lo acredita <span class="ci-op">(si lo tienes a mano)</span></label>
        <input type="file" id="ci-acredita" accept="image/*,application/pdf" aria-describedby="ci-acredita-p">
        <p class="pista" id="ci-acredita-p">Foto o PDF, hasta 15 MB. Manda solo la parte que lo acredita y tapa lo demás. Va cifrado: solo lo abro yo. También puedes mandármelo después, en Mensajes.</p></div>
    </fieldset>

    <h3 class="ci-st">Al firmar, declaro que</h3>
    <ul class="ci-declara" id="ci-declara"></ul>
HTML;

    /* En primera persona: es lo que se lee y lo que viaja con la firma
       (casillas_texto). Una sola lista para las dos cosas. */
    $leido = 'He leído este documento y su anexo sobre los datos, y he podido preguntar mis dudas.';
    $ue = 'en España o en otro país de la Unión Europea';
    $adulta = "Soy mayor de {$e['adulta']} años y vivo $ue.";
    $doce = $e['sola'] - 1;
    $dieciseis = $e['adulta'] - 1;
    $tramo2 = $e['sola'] === $dieciseis ? "{$e['sola']} años" : "de {$e['sola']} a $dieciseis años";

    $paciente = ['firmante' => 'paciente', 'bloques' => ['documento', 'nacimiento', 'telefono', 'domicilio', 'emergencia'],
                 'edad' => [$e['adulta'], null], 'edad_mal' => "Este documento es para mayores de {$e['adulta']} años. Escríbeme a hola@adricamente.com y te mando el tuyo.",
                 'declara' => ['v3_leido' => $leido, 'v3_consiento' => 'Doy mi consentimiento para esta terapia.', 'v3_edad_residencia' => $adulta],
                 'aviso' => 'propio'];
    $documentos = [
        'individual_50' => $paciente,
        'individual_40' => $paciente,
        'pareja' => ['varios' => true, 'aviso' => 'pareja', 'emergencia_t' => 'Que no sea tu pareja. Solo se usaría si hubiera un riesgo grave. Si pones a alguien, díselo.'] + $paciente,
        'menor_12_15_progenitor' => ['varios' => true, 'firmante' => 'progenitor', 'bloques' => ['documento', 'telefono', 'menor', 'menor_nacimiento', 'patria'],
            'edad_menor' => [$e['minima'], $doce], 'edad_mal' => "Este documento es para adolescentes de {$e['minima']} a $doce años. Escríbeme a hola@adricamente.com y te mando el que toca.",
            'declara' => ['v3_leido' => $leido, 'v3_consiento_menor' => 'Doy mi consentimiento para esta terapia, como progenitor o tutor.',
                          'v3_menor_edad_residencia' => "El o la adolescente tiene de {$e['minima']} a $doce años y vive $ue."],
            'aviso' => 'menor'],
        'menor_12_15_adolescente' => ['varios' => true, 'firmante' => 'adolescente', 'bloques' => ['telefono', 'domicilio', 'confianza'], 'quiere' => true,
            'declara' => ['v3_leido_hoja' => 'He leído esta hoja y he podido preguntar mis dudas.', 'v3_quiero' => 'Quiero empezar la terapia.'],
            'aviso' => 'propio'],
        'menor_16_17' => ['firmante' => 'adolescente', 'bloques' => ['documento', 'nacimiento', 'telefono', 'domicilio', 'confianza'],
            'edad' => [$e['sola'], $dieciseis], 'edad_mal' => "Este documento es para quien tiene $tramo2. Escríbeme a hola@adricamente.com y te mando el tuyo.",
            'declara' => ['v3_leido' => $leido, 'v3_consiento' => 'Doy mi consentimiento para esta terapia.',
                          'v3_edad_residencia' => 'Tengo ' . $tramo2 . " y vivo $ue."],
            'aviso' => 'propio'],
        'menor_16_17_aviso' => ['firmante' => 'progenitor', 'bloques' => ['documento', 'menor'], 'permisos' => false,
            'declara' => ['v3_aviso_recibido' => 'He recibido este aviso y estoy conforme con el pago.'], 'aviso' => null],
    ];

    return [
        'html' => $html,
        'documentos' => $documentos,
        /* Qué huella es de qué documento: sin la suya, no se firma (ver
           ADR_CI_HUELLAS en lib/db.php; hoy, adultos y pareja). */
        'huellas' => (object)ADR_CI_HUELLAS,
        /* El aviso de Legal (29-12). Sale una vez, al pulsar «Firmar». Es
           neutro: los dos botones iguales y sin decir que sea mejor el sí. */
        'avisos' => [
            'titulo' => 'Antes de firmar',
            'empieza' => ['ninguna' => 'No has autorizado la grabación ni el uso de inteligencia artificial.',
                          'falta_ia' => 'No has autorizado el uso de inteligencia artificial.'],
            'sigue' => ['propio' => 'Tu terapia, el precio y tu cuenta siguen igual; tu resumen será más breve y lo haré a mano.',
                        'pareja' => 'Vuestra terapia, el precio y vuestras cuentas siguen igual; el resumen será más breve y lo haré a mano.',
                        'menor' => 'La terapia, el precio y su cuenta siguen igual; su resumen será más breve y lo haré a mano.'],
            /* 29-12 (textos nuevos): la segunda casilla ya no habla solo de las
               grabaciones, así que el motivo es el que da el documento. */
            'solo_ia' => 'La segunda casilla solo se aplica con la primera. Sin la grabación, no se usará la inteligencia artificial.',
            'pregunta' => '¿Quieres seguir así?',
            'si' => 'Seguir así', 'no' => 'Volver a las casillas',
        ],
        /* Los permisos, con nombre corto, para «Mis permisos» y la copia. */
        'permisos' => ['grabacion_audio' => 'Grabar el audio de las sesiones', 'permitir_claude' => 'Usar inteligencia artificial'],
        'retirar' => [
            'grabacion_audio' => 'Tu decisión vale desde ahora. En cuanto me llega, no grabo más sesiones ni uso inteligencia artificial. El audio y la transcripción que queden no los uso: se bloquean y se destruyen como dice el anexo. Los textos que ya pasé a la inteligencia artificial se guardan el plazo que dice el anexo.',
            'permitir_claude' => 'Tu decisión vale desde ahora. En cuanto me llega, no paso a la inteligencia artificial más textos de las sesiones, de mis notas ni de la cuenta. Los que ya pasé se guardan el plazo que dice el anexo.',
            'igual' => 'El resumen será más breve y lo haré a mano. Las notas y los resúmenes ya hechos no cambian. La terapia, el precio y la cuenta siguen igual.',
            /* Donde firma más de una persona (Legal, 29-12, punto 6). */
            'varios' => 'No le digo a nadie quién lo ha retirado, aunque se podría imaginar. Si eso te preocupa, dímelo antes a solas.',
            'volver' => 'Si cambias de idea y quieres autorizarlo, escríbeme en Mensajes y te mando otra vez el documento.',
        ],
        /* Para distinguirlos en «Mis permisos» si ha firmado más de uno. */
        'nombres' => ['individual_50' => 'Terapia individual', 'individual_40' => 'Terapia individual', 'pareja' => 'Terapia de pareja',
            'menor_12_15_progenitor' => 'Terapia de tu hijo, tu hija o la persona a quien tutelas', 'menor_12_15_adolescente' => 'Tu terapia', 'menor_16_17' => 'Tu terapia'],
        /* Lo firmado con el v2, tal como era. No se toca. */
        'etiquetas' => [
            'atencion' => 'Consiento la atención psicológica.', 'online' => 'Sesiones por videollamada; no puedo grabarlas por mi cuenta.',
            'practicas' => 'Me atiende un psicólogo en prácticas supervisadas en Neurococos.', 'mayor_y_residente' => 'Soy mayor de 18 años y resido en España.',
            'resultados_anonimos' => 'Uso anónimo de mis puntuaciones', 'memoria_practicas' => 'Mi caso, anonimizado, en la memoria de prácticas'
        ],
    ];
}
