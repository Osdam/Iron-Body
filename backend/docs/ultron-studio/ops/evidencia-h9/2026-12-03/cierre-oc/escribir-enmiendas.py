#!/usr/bin/env python3
"""Escribe las enmiendas del cierre del Centro de Operaciones (03-12-2026) en el árbol de integración.

    python3 -I escribir-enmiendas.py <backend> <datos.json> monitor|voz

monitor: la sección A4-28 al final del contrato del H5, la fila L9-144 detrás de L9-143 en el del H9, el manifiesto
         autorizado y el sello (sumas de los tres documentos), con el formato de A4-27 (IM-OC-1 (b)).
voz:     la Enmienda 23 al final del contrato del H8 (formato de las enmiendas 20 y 21), su manifiesto autorizado y su
         sello (sumas del contrato y del manifiesto) en plans/informes-h8/.
Los literales del propietario salen de ../literal-autorizacion.txt (secciones [1], [2] y [3]). Falla si algo ya existe.
"""
import hashlib
import json
import re
import sys
from pathlib import Path

backend = Path(sys.argv[1])
d = json.loads(Path(sys.argv[2]).read_text(encoding='utf-8'))
que = sys.argv[3]
assert que in ('monitor', 'voz')
docs = backend / 'docs/ultron-studio'
lit = (Path(__file__).parent / 'literal-autorizacion.txt').read_text(encoding='utf-8')
partes = re.split(r'\n=+\n\[(\d)\][^\n]*\n=+\n', lit)
secc = {partes[i]: partes[i + 1].strip('\n') for i in range(1, len(partes), 2)}
assert set(secc) == {'1', '2', '3'}, 'no encuentro las tres secciones del literal'
FRASE = ('AUTORIZO avanzar con el despliegue controlado de las dos correcciones previamente preparadas y verificadas, '
         'sujeto a la aprobación formal de sus enmiendas y a los controles de despliegue')
assert FRASE in secc['2']
P1 = 'Apruebo las dos (Recomendado)'
P2 = 'Excluir solo ese ERROR (Recomendado)'
assert P1 in secc['3'] and P2 in secc['3']
BASE = '22f655d5bba80e422f612a7d14419a222e4fd587'
KIT = '_checkpoints/oc-cierre-20261203/kit-despliegue/'


def suma(p: Path) -> str:
    return hashlib.sha256(p.read_bytes()).hexdigest()


def rel(p: Path) -> str:
    return 'backend/' + str(p.relative_to(backend))


def autorizacion(extra: dict) -> dict:
    return {
        'source': 'Mensajes expresos del propietario (texto pegado) y sus respuestas a las preguntas del lead',
        'ownerApproved': True,
        'atUtc': d['autorizacion_utc_completa'],
        'verbatim': secc['2'],
        'context': {'atUtc': d['contexto_utc_completa'], 'verbatim': secc['1']},
        'formalApproval': {'atUtc': d['seleccion_utc_completa'], 'answers': secc['3']},
        **extra,
    }


if que == 'monitor':
    h5 = docs / 'ULTRON_STUDIO_H5_CONTRACT.md'
    h9 = docs / 'ULTRON_STUDIO_H9_CONTRACT.md'
    inf = docs / 'plans/informes-h9'
    manifiesto = inf / 'monitor-deriva-general-1-manifiesto-autorizado.json'
    sello = inf / 'monitor-deriva-general-1-enmienda.sha256'
    for p in (manifiesto, sello):
        assert not p.exists(), f'ya existe {p}'
    t5 = h5.read_text(encoding='utf-8')
    t9 = h9.read_text(encoding='utf-8')
    assert '## Enmienda A4-28' not in t5 and '| L9-144 |' not in t9, 'la enmienda ya está escrita'
    filas = [
        ('A428-1', f"**Qué entra:** `fix/monitor-deriva-general` ({d['commit_monitor']}) sobre `22f655d5`, que es lo que sirve producción y es `origin/main`. Se integra en `main` y se despliega junto con la Enmienda 23 del H8 (la voz), cada una en su commit."),
        ('A428-2', '**Ficheros:** uno de aplicación, fuera de la zona del H9: `app/Console/Commands/UltronStudio/MonitorCommand.php`. Prueba ampliada: `tests/Feature/UltronStudio/UltronStudioMonitorDriftAndFailuresH7Test.php`, con 8 pruebas nuevas. Ninguna prueba existente cambia. La puerta de diff del H9 (`OutreachIsolationTest.php:160-165`) no incluye el comando y sigue en verde.'),
        ('A428-3', '**Causa.** El General se aprobó el 03-12-2026 a las 15:42:25 UTC (aprobación `6bebb588`). Desde entonces el motor lee `governance.canaryOnly = false` (`StudioEngineReadings.php:199-204`: `! UltronScope::generalActive()`, que es `scope = general` con `general_activated_at`, `UltronScope.php:395-398`). La versión publicada `5c6acd6c` declara `true`. La deriva del servicio es `[{"param":"governance.canaryOnly","declared":true,"engine":false}]`: la documentada del General (RUNBOOK_MODO_GENERAL §1). El monitor (`ultron-studio:monitor`, a :00 y :30) la trataba como cualquier deriva: imprimía «publication: NO CUADRA (drift)», salía con 1 (el programador dejó un `production.ERROR` en cada pasada desde las 16:00:17 UTC) y abría el #11 `publication_drift` (alto). Con eso `no_serious_incidents` queda en rojo y la lista previa en 10/11. La pausa no lo arregla: `mode off` solo pone `paused` y conserva `scope = general` y `general_activated_at` (`OperationsState.php:131-135`).'),
        ('A428-4', '**Qué cambia (solo en el monitor):** la comprobación `publication` da la deriva por cuadrada cuando se cumplen dos condiciones. (1) Es exactamente esa entrada, sola. (2) El General sigue en vigor al decidir, con el criterio del motor releído por su lector: `governance.canaryOnly` disponible y `false`. La pausa y el freno no retiran el General; bajar a Canarios, a mano o por la guarda, sí. Entonces sale con 0 y lo deja escrito: la nota «deriva esperada del General: governance.canaryOnly» en texto, `expectedDrift` en JSON y `expected_drift` en la línea `ultron_studio.monitor` del registro. `driftParams` sigue nombrando la deriva.'),
        ('A428-5', '**Qué NO cambia:** `StudioPublications::drift()` y `state()`. Las puertas de publicar y promover (`publishRefusal`, `promoteGated`, `promoteStateRefusal`, `promoteEvidenceRefusal`): con el General, publicar sigue dando 409 `engine_value_mismatch` y promover sigue parado por la deriva. `StudioCanaryEvidence` y `GeneralReadiness`. `publication-check`, que sigue saliendo con 1: es la verdad entera para quien opere. Las demás comprobaciones del monitor, el motor, n8n, el modo, el freno y la versión `5c6acd6c`. El monitor sigue sin cerrar incidentes: el #11 se resuelve con nota.'),
        ('A428-6', '**Sigue alarmando (falla cerrado):** (a) cualquier otro parámetro en la deriva, aunque venga junto al de `canaryOnly`; la evidencia lleva la deriva entera. (b) La deriva de `canaryOnly` sin el General en vigor: una versión que declara `false` con el motor en Canarios, o una bajada a Canarios entre la lectura de la deriva y la confirmación. (c) Una lectura caída (`engine: null`), también si al confirmar el General vuelve a leerse en vigor, y una confirmación que no se puede leer.'),
        ('A428-7', f"**Pruebas.** `UltronStudioMonitorDriftAndFailuresH7Test` 12/12 (8 nuevas), en SQLite y en PostgreSQL 14. Sobre `22f655d5` (comprobado por el lead con una copia de la prueba) fallan 8 de 12: las 2 del caso corregido por el código de salida (1 en vez de 0, el fallo de producción reproducido con el General activo y en pausa) y las 6 que fijan lo que sigue alarmando, solo en su última aserción (`expectedDrift`, el campo nuevo; la alarma ya pasaba). Seis mutantes del arreglo, todos muertos. Suites relacionadas: monitor 34/34; publicación, promoción y deriva (19 ficheros) 645, con 46 omitidas que ya lo estaban (solo PostgreSQL); `UltronOperationsApiTest` 21/21, `UltronOperationsApprovalsTest` 19/19, `UltronGeneralModeEndToEndTest` 9/9. {d['bateria']} {d['guardas']}"),
        ('A428-8', f"**Revisión independiente:** {d['revision_monitor']}"),
        ('A428-9', '**Riesgo residual (documentado):** (1) la excepción vive en el monitor y no en `publication-check`: quien lo ejecute a mano con el General verá «NO cuadra», que es cierto (es lo que bloquea publicar y promover). La prueba de paridad del monitor no cubre el General; la divergencia queda fijada en la prueba nueva. (2) Solo cuando la deriva es exactamente la del General, el monitor relee una vez más la fila de ajustes por pasada; es la misma consulta que hace el motor en cada turno. (3) Con el General en vigor, la deriva de `canaryOnly` deja de alertar por el monitor. Un General activado **por la API** lo delata el Centro de Operaciones (cuatro ojos, auditoría y eventos); uno escrito directamente en `marketing_agent_settings` no deja evento y, desde esta enmienda, tampoco lo delata el monitor: solo se ve en los paneles (`MarketingAgentSwitch.php:252/275`). Lo señaló la revisión independiente (O-1); quien puede escribir directamente en la base ya puede saltarse cualquier control. (4) El #11 sigue abierto hasta que se resuelva con nota.'),
        ('A428-10', f"**Despliegue:** por E.1 (`hotfix-backend.sh` `cc00d2df…`) con el kit `{KIT}`, junto con la Enmienda 23 del H8. Lista permitida: el `git diff --name-only 22f655d5..N` completo; sin migraciones, rutas ni configuración. Arranque y plazo de :02 a :22 o de :32 a :52 y fuera de las oleadas de 18:30, 19:00 y 20:00 UTC. **Vía E.1 aprobada por el propietario (P2):** en la comprobación previa de «0 errores desde las 17:44:19 UTC» (la pausa) no cuentan solo las líneas con la firma exacta del ERROR del monitor, que se cuentan aparte; cualquier otro ERROR para; la ventana de `hotfix-backend.sh` sigue estricta. Antes y después, en solo lectura: `php artisan ultron-studio:monitor --check=publication --dry-run` (antes «NO CUADRA» y 1; después «OK · deriva esperada del General: governance.canaryOnly» y 0). Prueba de la corrección: la primera pasada programada después del despliegue sin ERROR ni ocurrencia nueva en el #11. Después, el #11 se resuelve con nota y se comprueba la lista previa en 11/11. Vuelta atrás por E.1 a `22f655d5`."),
        ('A428-11', '**No concede:** reanudar el General, cambiar la versión `5c6acd6c`, publicar o promover, tocar las puertas, la evidencia del canario ni la lista previa, ni cerrar el #11 sin nota.'),
    ]
    seccion = (
        '\n## Enmienda A4-28 · El monitor del H7 y la deriva esperada del General (03-12-2026)\n\n'
        '**Identificador:** `MONITOR-DERIVA-GENERAL-1`. **Estado:** `AUTHORIZED_INTEGRATION_AND_DEPLOY`. **Autoridad:** autorización expresa del '
        f"propietario del 03-12-2026 ({d['autorizacion_utc']} UTC) y su aprobación formal de esta enmienda y de la vía E.1 ({d['seleccion_utc']} UTC), con sus "
        'literales completos en el [registro autorizado](plans/informes-h9/monitor-deriva-general-1-manifiesto-autorizado.json): '
        f"«{FRASE}», «{P1}» y «{P2}».\n\n"
        '| Registro | Alcance y condición |\n|---|---|\n'
        + ''.join(f'| {k} | {v} |\n' for k, v in filas)
        + '\n**Sello:** [sumas de los documentos](plans/informes-h9/monitor-deriva-general-1-enmienda.sha256).\n'
    )
    h5.write_text(t5.rstrip('\n') + '\n' + seccion, encoding='utf-8')
    fila9 = (f"| L9-144 | Propietario, el monitor del H7 y la deriva esperada del General (A4-28): «{FRASE}» (03-12-2026, {d['autorizacion_utc']} UTC); "
             f"aprobación formal «{P1}» y vía E.1 «{P2}» ({d['seleccion_utc']} UTC). Literales completos en `monitor-deriva-general-1-manifiesto-autorizado.json` |")
    lineas = t9.split('\n')
    i = next(n for n, l in enumerate(lineas) if l.startswith('| L9-143 |'))
    lineas.insert(i + 1, fila9)
    h9.write_text('\n'.join(lineas), encoding='utf-8')
    m = {
        'schema': 'pt17-specific-amendment-authorized/1',
        'amendmentId': 'MONITOR-DERIVA-GENERAL-1',
        'status': 'AUTHORIZED_INTEGRATION_AND_DEPLOY',
        'recordedAtUtc': d['registrado_utc'],
        'authorization': autorizacion({'e1Path': P2}),
        'integrated': {'base': BASE, 'commits': d['commit_monitor']},
        'files': {'code': 'app/Console/Commands/UltronStudio/MonitorCommand.php',
                  'tests': 'tests/Feature/UltronStudio/UltronStudioMonitorDriftAndFailuresH7Test.php (12; 8 nuevas)'},
        'tests': d['bateria'] + ' ' + d['guardas'],
        'review': d['revision_monitor'],
        'deployKit': {'path': KIT, 'via': 'E.1 hotfix-backend.sh (cc00d2df…)', 'rollbackTo': BASE},
        'notDispensed': ['Reanudar el General', 'Cambiar la versión 5c6acd6c', 'Publicar o promover', 'Tocar las puertas, la evidencia del canario o la lista previa', 'Cerrar el #11 sin nota'],
    }
    manifiesto.write_text(json.dumps(m, ensure_ascii=False, indent=2) + '\n', encoding='utf-8')
    sello.write_text(''.join(f'{suma(p)}  {rel(p)}\n' for p in (h5, h9, manifiesto)), encoding='utf-8')
    print('escrita: A4-28 en', h5.name, '· L9-144 en', h9.name, '·', manifiesto.name, '·', sello.name)
else:
    h8 = docs / 'ULTRON_STUDIO_H8_CONTRACT.md'
    inf = docs / 'plans/informes-h8'
    manifiesto = inf / 'voz-amd-canario-1-manifiesto-autorizado.json'
    sello = inf / 'voz-amd-canario-1-enmienda.sha256'
    for p in (manifiesto, sello):
        assert not p.exists(), f'ya existe {p}'
    t8 = h8.read_text(encoding='utf-8')
    assert '## Enmienda 23' not in t8 and '## Enmienda 22' not in t8, 'la enmienda ya está escrita o existe la 22'
    filas = [
        ('E23-1', 'D8-12 y [P-10]: la saliente al **registro canario** va sin detección de contestador. *Enmienda del 03-12-2026 por decisión expresa del propietario*',
         '**Qué cambia en la petición.** Si la fila sellada dice `target_source = canary_registry` (`VoiceCallContext::SOURCE_CANARY_REGISTRY`), la petición **omite** `telephony_call_config.twilio_machine_detection`. No se manda ni `null` ni un valor `disable`: según la referencia de ElevenLabs (`POST /v1/convai/twilio/outbound-call`, consultada el 03-12-2026) `mode` solo admite `enable` o `detect_message_end`, y la detección se apaga así: «Omit or set to null to disable it». **Qué no cambia:** el resto del cuerpo (`call_recording_enabled = false`, `twilio_call_recording_enabled = false`, `ringing_timeout_secs` [P-10] y `conversation_initiation_client_data`, con `user_id = call_ref` y las cuatro variables). Cualquier otro destino sigue llevando la detección igual que antes. **Cómo se construye:** `OutboundCallRequest::$canaryRegistry`, booleano, `false` por defecto; lo pone `PlaceOutboundVoiceCall::request()` con el origen sellado (el mismo que decide de dónde se descifra el número) y lo lee `ElevenLabsCallStarter::requestBody()`, el único sitio que construye la clave. **Criterio: el destino sellado, no quién pide la llamada.** Entra también la saliente de una estrategia (V9) cuyo destino es un canario de voz activo (la parte canaria en alcance `canary`); hoy no puede salir, porque `OutreachSendGate::SENDS_ENABLED_IN_CODE = false`. `target_source` lo escribe solo el servidor al crear la fila, es inmutable y la regla `vc_target_chk` exige `canary_number_uuid`; si el canario no se resuelve, la petición es nula y la llamada se cancela sin red.'),
        ('E23-2', 'E1-8 no cambia como regla',
         'El compilador y la especificación del agente siguen admitiendo solo `hang_up` (`VoiceAgentSpec::VOICEMAIL_POLICIES` y `StudioVoiceCompiler::VOICEMAIL_POLICIES`). No hay política de buzón nueva ni cambia ninguna huella de agente ni `compiler-cases.json`. La petición al canario sigue diciendo `voicemailPolicy = hang_up`, pero sin detección esa política no llega a dispararse.'),
        ('E23-3', 'El efecto que se acepta',
         '**En el canario, si contesta un buzón, la llamada ya no se cuelga sola.** Sofía habla (el aviso de IA y el saludo) hasta que el otro lado cuelga, el agente usa `end_call` o se agota `max_duration_seconds` del perfil: 300 s en la publicación vigente. El buzón puede grabar el aviso. **El gasto sigue acotado (protección 12):** la reserva de cada llamada se calcula con la duración máxima (`VoiceCostGuard::reserveMicros()`) y cuenta dentro del cupo y del presupuesto del día; `voice.limits.per_call_max_seconds` vale 300 en producción (comprobado el 03-12-2026, 19:26 UTC), igual que el perfil. Sin detección, Twilio tampoco retiene la llamada a la espera de un veredicto.'),
        ('E23-4', 'Lo que no cambia',
         'La ruta y los hosts; `ElevenLabsCallStarter` como único fichero que nombra la ruta (guarda SEC8 de `VoiceIsolationTest`); la grabación apagada [P-7], el timbre y las variables; los conjuntos cerrados (buzón, orígenes y motivos); la puerta, la política y las cerraduras del job (DF-G9); `CALLS_ENABLED_IN_CODE`, los frenos, el cupo, la frecuencia y la reserva; el fixture `outbound-gate-cases.json` y `sec_gate.py` (no afirman ningún valor de la detección); el simulador del banco; la puerta de diff del H9.'),
        ('E23-5', 'Pruebas y revisión',
         f"`ElevenLabsCallStarterTest::test_el_registro_canario_va_sin_deteccion_de_contestador_y_el_resto_del_cuerpo_no_cambia` (el cuerpo puro) y `PlaceOutboundVoiceCallRecheckTest::test_con_todo_en_regla_el_canario_sale_sin_deteccion_de_contestador_y_otro_destino_con_ella` (el job y el iniciador de verdad; solo se finge la red). Sobre `22f655d5` las dos fallan (comprobado por el lead con copias); con el cambio, 33/33 en los dos ficheros. Suites de voz y telefonía y 158 guardas estáticas en verde (agente). {d['bateria']} {d['guardas']} **Revisión independiente:** {d['revision_voz']} Commit: {d['commit_voz']}."),
        ('E23-6', 'Despliegue, verificación y vuelta atrás',
         f"Solo código, tres ficheros de `app/`, sin migraciones, configuración ni variables nuevas, por E.1 junto con la enmienda A4-28 (kit `{KIT}`). Tras desplegar, `queue:restart`: el worker `ironbody-voice` carga el job, y se comprueba que arrancó después del despliegue. Verificación sin llamar: `ElevenLabsCallStarter::requestBody()` con el código servido construye la petición del canario sin la clave y la de otro destino con ella (sonda sin red). **Por orden del propietario, el 03-12-2026 no se llama ni se sueltan los frenos de la voz por esta enmienda;** la prueba real es AUT-VOZ-3D (04-12-2026), en la que se comprueba en Twilio que la llamada salió sin detección. Si el silencio se repite, la detección queda descartada como causa y el diagnóstico pasa a la integración entre Twilio y ElevenLabs. **Vuelta atrás:** E.1 a `22f655d5`; el canario vuelve a pedir la detección."),
    ]
    seccion = (
        '\n## Enmienda 23 (03-12-2026, por decisión expresa del propietario): la saliente al registro canario, sin detección de contestador\n\n'
        f"**Por decisión expresa del propietario del 03-12-2026**: autorización del despliegue controlado ({d['autorizacion_utc']} UTC, «{FRASE}») y aprobación formal "
        f"de esta enmienda ({d['seleccion_utc']} UTC, «{P1}»); sus literales completos están en `plans/informes-h8/voz-amd-canario-1-manifiesto-autorizado.json`. "
        'El número 22 no se usa: los protocolos AUT-VOZ-3B, 3C y 3D citan «E22-8» y «E22-11» con otro sentido.\n\n'
        '**Qué pasó en la llamada canaria del 03-12-2026:** se contestó (SIP 200 OK, PCMU) pero el propietario no oyó nada; la detección de contestador de Twilio dio '
        '`answered_by: unknown` e Insights marcó silencio; a los 10 s el teléfono cortó con «Error en la llamada». Desde `4ae91fda` toda saliente pedía '
        '`twilio_machine_detection = {mode: enable, actions: [{action: hang_up, answered_by: [fax, machine_start]}]}`, y con la detección síncrona Twilio retiene la '
        'llamada hasta tener el veredicto («Twilio blocks the call. The call resumes when the AMD service completes answering machine detection»). La detección es '
        '**la sospecha principal, no una causa demostrada**.\n\n'
        '**Qué enmienda:** D8-12 en el punto «Petición a ElevenLabs» (hasta hoy: «`twilio_machine_detection` según [P-10]»), la aplicación de [P-10] al registro '
        'canario y E1-8 («el buzón solo admite `hang_up`») solo en cómo se aplica a la petición saliente. `CALLS_ENABLED_IN_CODE` no cambia.\n\n'
        '| Id | Qué | Decisión / hecho |\n|---|---|---|\n'
        + ''.join(f'| {a} | {b} | {c} |\n' for a, b, c in filas)
        + '\n**Sello:** [sumas de los documentos](plans/informes-h8/voz-amd-canario-1-enmienda.sha256).\n'
    )
    h8.write_text(t8.rstrip('\n') + '\n' + seccion, encoding='utf-8')
    m = {
        'schema': 'pt17-specific-amendment-authorized/1',
        'amendmentId': 'VOZ-AMD-CANARIO-1',
        'contract': 'ULTRON_STUDIO_H8_CONTRACT.md · Enmienda 23',
        'status': 'AUTHORIZED_INTEGRATION_AND_DEPLOY',
        'recordedAtUtc': d['registrado_utc'],
        'authorization': autorizacion({}),
        'integrated': {'base': BASE, 'commits': d['commit_voz']},
        'files': {'code': 'app/Jobs/Voice/PlaceOutboundVoiceCall.php, app/Services/Voice/Dto/OutboundCallRequest.php y app/Services/Voice/ElevenLabs/ElevenLabsCallStarter.php',
                  'tests': 'tests/Unit/Voice/ElevenLabsCallStarterTest.php y tests/Feature/Telephony/PlaceOutboundVoiceCallRecheckTest.php (una prueba nueva en cada uno)'},
        'tests': d['bateria'] + ' ' + d['guardas'],
        'review': d['revision_voz'],
        'deployKit': {'path': KIT, 'via': 'E.1 hotfix-backend.sh (cc00d2df…)', 'rollbackTo': BASE},
        'notDispensed': ['Llamar el 03-12-2026', 'Soltar frenos de voz por esta enmienda', 'Encender las salientes o el cupo', 'Cambiar CALLS_ENABLED_IN_CODE, el perfil, el agente o la publicación de voz'],
    }
    manifiesto.write_text(json.dumps(m, ensure_ascii=False, indent=2) + '\n', encoding='utf-8')
    sello.write_text(''.join(f'{suma(p)}  {rel(p)}\n' for p in (h8, manifiesto)), encoding='utf-8')
    print('escrita: Enmienda 23 en', h8.name, '·', manifiesto.name, '·', sello.name)
