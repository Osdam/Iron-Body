#!/usr/bin/env python3
"""Escribe la enmienda A4-27 / L9-143 (IM-OC-1 (b), inscripción) en el árbol de la corrección.

    python3 escribir-enmienda.py <backend> <datos.json>

<datos.json> trae lo que solo se sabe al final: commits, pruebas, batería, revisión, riesgos y la hora del registro. Añade la
sección A4-27 al final del contrato del H5, la fila L9-143 detrás de L9-142 en el del H9, el manifiesto autorizado y el sello
(sumas de los tres documentos), con el mismo formato que A4-26. Falla si alguna ya existe.
"""
import hashlib
import json
import sys
from pathlib import Path

backend = Path(sys.argv[1])
datos = json.loads(Path(sys.argv[2]).read_text(encoding='utf-8'))
docs = backend / 'docs/ultron-studio'
h5 = docs / 'ULTRON_STUDIO_H5_CONTRACT.md'
h9 = docs / 'ULTRON_STUDIO_H9_CONTRACT.md'
inf = docs / 'plans/informes-h9'
manifiesto = inf / 'im-oc-1-inscripcion-1-manifiesto-autorizado.json'
sello = inf / 'im-oc-1-inscripcion-1-enmienda.sha256'
for p in (manifiesto, sello):
    assert not p.exists(), f'ya existe {p}'
t5 = h5.read_text(encoding='utf-8')
t9 = h9.read_text(encoding='utf-8')
assert '## Enmienda A4-27' not in t5 and '| L9-143 |' not in t9, 'la enmienda ya está escrita'

d = datos
filas = [
    ('A427-1', f"**Qué entra:** `fix/im-oc-1b-inscripcion` ({d['commits']}) sobre `fb653e44`, lo que sirve producción y era `origin/main`."),
    ('A427-2', f"**Ficheros de la zona del H9 (2):** `app/Services/Marketing/Ultron/{{ReferenceResolver,UltronCommitService}}.php`. Pruebas nuevas: `tests/Feature/Marketing/ImOc1InscripcionRespaldoTest.php` ({d['pruebas_feature']}) y `tests/Unit/Marketing/Ultron/ReferenceResolverPideEmpezarTest.php` ({d['pruebas_unit']}). Ninguna prueba existente cambia."),
    ('A427-3', '**Causa (turno 3 de la canaria #991, 02-12-2026 13:17 UTC, acción #9350, versión `5c6acd6c`, paquete `863bc1f6`):** «¿Cómo puedo inscribirme si es mi primera vez en Iron Body?»; el revisor aprobó (0,95, tercer intento), el borrador medía 237 con los enlaces de la app y no cupo en 200 tras dos reescrituras del servidor; la política lo descartó (`policy_length_exceeded`) y salió la ficha del gimnasio. Dos partes: (1) la rama de la política (`respaldoPorIntencion()`) daba la ficha a todo `general_info`, porque el proceso escrito de IM-OC-1 (b) solo estaba en el otro respaldo (`safeFallback()`); (2) ese reconocimiento exigía la regla estricta del resolutor (`COMO_EMPIEZO`), sin «cómo puedo…», «quiero registrarme» ni «quiero comenzar…», y su lista de intención no tenía «registrarse». Medido sobre `fb653e44`: con el borrador por encima del tope, 8 de 8 consultas de inscripción recibían la ficha (también «¿Cómo me inscribo?»); con el revisor en contra, 5 de 8.'),
    ('A427-4', '**Qué cambia, solo en turnos del Studio:** (a) `ReferenceResolver::pideEmpezarConOtraForma()` (constantes `PIDE_EMPEZAR`, `VERBO_DE_EMPEZAR` y `VERBO_DE_INSCRIBIRSE`): una forma de pedir o de querer y, justo detrás, el verbo de empezar (también con el pronombre delante), y otras formas de pedir la inscripción («¿qué necesito para inscribirme?», «¿cuál es el proceso de inscripción?», «¿puedo inscribirme hoy?»…), con la normalización del resolutor y la negación justo antes; (b) `ReferenceResolver::preguntaPorOtraCosa()` (constantes `OTRA_PREGUNTA` y `OTRO_TRAMITE`, y `PIDE_HUMANO`): precios, pagos a plazos, promociones, horarios, qué plan, otro trámite (cancelar, baja, reclamo, devolución), una lesión, la sesión o un código de la app, quien ya se inscribió, una clase, un grupo o un evento, o una persona; (c) `esComoEmpezar()`: con `HOW_TO_START`, como hasta ahora, y en la rama de la política además sin `preguntaPorOtraCosa()`; con `NONE` y `MORE_INFO`, la forma nueva, salvo si el entrante nombra un plan vendible (que conserva IM-OC-1 (a), como hoy); con el resto, no; `INTENCION_DE_EMPEZAR` suma registrarse (de uno mismo y en presente) y hacerse socio; (d) `respaldoPorIntencion()`: con `general_info`, a quien pregunta cómo empezar, el mismo texto aprobado (`paymentPendingReply()`), de usted, ajustado al tope y por el guard, antes que la ficha; si no pasa, o si la política exige un hecho (`policy_answer_without_fact`), la ficha, como hoy.'),
    ('A427-5', '**Qué NO cambia:** `resolve()` y `HOW_TO_START` (los leen también la estrategia y la inteligencia del cliente); el texto del proceso; el tope de 200 de «profesional · 200»; los prompts, el paquete `863bc1f6`, las reglas del Studio, la versión `5c6acd6c` en canario y su observación de 24 h; Legacy (sin versión del Studio, igual byte a byte); el camino normal (un borrador que cabe y aprueba sale tal cual); frenos, plazas, modo y General; n8n; Sofía Voice.'),
    ('A427-6', f"**Pruebas:** {d['pruebas']}"),
    ('A427-7', f"**Revisión independiente:** {d['revision']}"),
    ('A427-8', f"**Riesgo residual (documentado):** {d['riesgos']}"),
    ('A427-9', '**Despliegue:** por E.1 (`hotfix-backend.sh` `cc00d2df…`), solo el diff `fb653e44..main`, en ventana segura, con vigilancia a los 5 y a los 15 minutos y la sonda del canario antes y después (5c6acd6c en canario, paquete 863bc1f6, sus 3 turnos sellados, 0 frenos, evidencia sin otro fallo que las horas); vuelta atrás por E.1 a `fb653e44`. Kit: `_checkpoints/im-oc-1b-20261202/kit-despliegue/`. Sin pruebas reales con clientes ni en la #991.'),
    ('A427-10', '**No concede:** promover `5c6acd6c`, activar el General, ampliar canarios, cambiar c9.8, prompts, paquete, tope o controles, ni enviar mensajes de prueba.'),
]
seccion = (
    '\n## Enmienda A4-27 · IM-OC-1 (b): cómo empezar, dicho de otra forma y con el borrador por encima del tope (02-12-2026)\n\n'
    '**Identificador:** `IM-OC-1-INSCRIPCION-1`. **Estado:** `AUTHORIZED_INTEGRATION_AND_DEPLOY`. **Autoridad:** autorización expresa del '
    f"propietario del 02-12-2026 ({d['autorizacion_utc']} UTC) y su selección de alcance ({d['seleccion_utc']} UTC), con sus literales completos en el "
    '[registro autorizado](plans/informes-h9/im-oc-1-inscripcion-1-manifiesto-autorizado.json): «Claude, autorizo implementar y desplegar en '
    'producción el parche mínimo pendiente de IM-OC-1 mediante el procedimiento E.1.» y «Las dos partes (Recomendado)».\n\n'
    '| Registro | Alcance y condición |\n|---|---|\n'
    + ''.join(f'| {k} | {v} |\n' for k, v in filas)
    + '\n**Sello:** [sumas de los documentos](plans/informes-h9/im-oc-1-inscripcion-1-enmienda.sha256).\n'
)
h5.write_text(t5.rstrip('\n') + '\n' + seccion, encoding='utf-8')

fila9 = ('| L9-143 | Propietario, IM-OC-1 (b) inscripción (A4-27): «Claude, autorizo implementar y desplegar en producción el parche mínimo '
         f"pendiente de IM-OC-1 mediante el procedimiento E.1.» (02-12-2026, {d['autorizacion_utc']} UTC), con once requisitos (ampliar únicamente el "
         'reconocimiento de intención del respaldo de inscripción; conservar los pasos reales; el tope de 200 intacto; no tocar prompts, paquete, '
         'reglas del Studio, versión publicada ni controles operativos; pruebas de variantes y negativas; el comportamiento completo del respaldo; '
         'regresión y revisión independiente; E.1 con respaldo, commit, salud y vuelta atrás; verificación en solo lectura del canario; sin '
         'mensajes a clientes ni pruebas reales); y, ante el hallazgo de que la causa tenía dos partes (la rama de la política no consultaba el '
         f"reconocimiento), la selección «Las dos partes (Recomendado)» ({d['seleccion_utc']} UTC). |")
lineas = t9.split('\n')
i = next(n for n, l in enumerate(lineas) if l.startswith('| L9-142 |'))
lineas.insert(i + 1, fila9)
h9.write_text('\n'.join(lineas), encoding='utf-8')

m = {
    'schema': 'pt17-specific-amendment-authorized/1',
    'amendmentId': 'IM-OC-1-INSCRIPCION-1',
    'status': 'AUTHORIZED_INTEGRATION_AND_DEPLOY',
    'recordedAtUtc': d['registrado_utc'],
    'authorization': {
        'source': 'Mensaje expreso del propietario (texto pegado) y su selección de alcance en una pregunta del lead',
        'ownerApproved': True,
        'atUtc': d['autorizacion_utc_completa'],
        'verbatim': d['literal'],
        'scopeSelection': {'atUtc': d['seleccion_utc_completa'], 'question': d['pregunta'], 'answer': 'Las dos partes (Recomendado)', 'optionText': d['opcion']},
    },
    'integrated': {'base': 'fb653e440724bd69eb2d58e9bcc692d34d58460e', 'commits': d['commits']},
    'files': {
        'code': 'app/Services/Marketing/Ultron/ReferenceResolver.php y app/Services/Marketing/Ultron/UltronCommitService.php',
        'tests': f"tests/Feature/Marketing/ImOc1InscripcionRespaldoTest.php ({d['pruebas_feature']}) y tests/Unit/Marketing/Ultron/ReferenceResolverPideEmpezarTest.php ({d['pruebas_unit']}), nuevas",
    },
    'tests': d['pruebas'],
    'review': d['revision'],
    'risks': d['riesgos'],
    'deployKit': {'path': '_checkpoints/im-oc-1b-20261202/kit-despliegue/', 'via': 'E.1 hotfix-backend.sh (cc00d2df…)', 'rollbackTo': 'fb653e440724bd69eb2d58e9bcc692d34d58460e'},
    'notDispensed': ['Promover 5c6acd6c', 'Activar el modo General', 'Ampliar canarios', 'Cambiar c9.8, prompts, paquete, tope o controles', 'Mensajes de prueba a clientes o a la #991'],
}
manifiesto.write_text(json.dumps(m, ensure_ascii=False, indent=2) + '\n', encoding='utf-8')

def suma(p: Path) -> str:
    return hashlib.sha256(p.read_bytes()).hexdigest()

rel = lambda p: 'backend/' + str(p.relative_to(backend))
sello.write_text(''.join(f'{suma(p)}  {rel(p)}\n' for p in (h5, h9, manifiesto)), encoding='utf-8')
print('escrita: A4-27 en', h5.name, '· L9-143 en', h9.name, '·', manifiesto.name, '·', sello.name)
