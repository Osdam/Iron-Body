#!/usr/bin/env python3
"""Avance de ULTRON STUDIO FULL (cierre V2): un solo cálculo, repetible, sin sumar de cabeza.

Uso: python3 -I avance.py            imprime la tabla y el global
     python3 -I avance.py --json     lo mismo, en JSON

Cómo se calcula (no cambia entre informes; solo cambian las ETAPAS de cada función):
  - Los PESOS por apartado son los del cierre V2 (suman 100) y no se tocan.
  - Los apartados 1 a 3 están cerrados (100 %). El apartado 4 lleva sus propios bloques A–E (ver BLOQUES_4).
  - Los apartados 5 a 14 parten de una BASE (lo que ya existía y funcionaba antes de la directiva definitiva del
    21-11-2026, estimado entonces) y reparten lo que falta entre sus FUNCIONES pendientes, cada una con su peso.
  - Cada función avanza por ETAPAS con un valor fijo:
        0,00  sin empezar
        0,40  IMPLEMENTADA y probada en local, con su revisión de seguridad si la exige (parcial: una fracción de 0,40)
        0,50  INTEGRADA: fusionada, batería completa y revisión final sin bloqueantes
        0,70  DESPLEGADA en producción y verificada allí
        1,00  ACEPTADA: prueba real satisfactoria (o el criterio operativo de la función)
    Una función que no es código (una decisión, una lectura, un trámite) vale 1,00 cuando está hecha y 0,00 si no.
  - Avance del apartado = base + (1 − base) × Σ(peso de la función × valor de su etapa).
  - Lectura TÉCNICA: en el código, lo ganado hasta 0,50 (implementar e integrar), más los entregables técnicos que
    no son código (un diseño, un análisis). Lectura OPERATIVA: en el código, lo ganado de 0,50 a 1,00 (desplegar,
    verificar y probar en real), más los hechos operativos (una acción del propietario, una verificación en
    producción). Las dos suman el avance; no son dos escalas distintas.

Para actualizar: cambiar SOLO el valor de la etapa de la función que avanzó (y su nota), nunca los pesos ni las bases.
"""
import json
import sys

PESOS = {1: 2, 2: 1, 3: 8, 4: 18, 5: 6, 6: 9, 7: 8, 8: 10, 9: 6, 10: 7, 11: 7, 12: 6, 13: 4, 14: 8}
NOMBRES = {
    1: "Recuperar el estado", 2: "Coordinación", 3: "Laboratorio de aceptación y canario",
    4: "Studio gobierna WhatsApp", 5: "Laboratorio de texto frente al motor real",
    6: "Sofía, ElevenLabs y publicación de voz", 7: "Twilio Voice", 8: "Automatización H9",
    9: "Bandeja asistida", 10: "Consentimientos, quejas y cuatro ojos", 11: "Meta Ads y plantillas",
    12: "Pagos, membresías y eventos", 13: "Credenciales e infraestructura", 14: "Pruebas finales y certificación",
}

# Apartado 4: bloques (suman 100) y lo hecho de cada uno. D lleva sus pasos: servidor 3, n8n 3, versión 3 y
# laboratorio 2, aprobación/veredicto/reversión/publicación 0,25 cada una, tercera prueba real 3.
BLOQUES_4 = [
    ("A · Primeros bloqueantes", 22, 22.0),
    ("B · Trato de usted, textos de respaldo y lista fija", 14, 14.0),
    ("C · Regenerar antes de sustituir", 40, 40.0),
    # D: la tercera prueba real no se superó y la cuarta (22-11) tampoco: D siguió en 9,0. La QUINTA (29-11-2026) sí: tres turnos reales
    # del modelo, A1 a A8 cumplidos, en una conversación canaria en blanco con la versión d11d7485 (compilador 9, revisión .8).
    # Entran los 3 puntos de la prueba real. Acta: ops/evidencia-h9/2026-11-29/02-pt17-quinta-prueba-real.md
    ("D · Despliegue, n8n S2, versión 3, publicación y tercera prueba real", 12, 12.0),
    # E no tenía reparto interno; desde el 22-11 sus tres partes valen 4 cada una: frases prohibidas en real (0),
    # ampliación por etapas (0) y las dos condiciones previas, H4-11 y el cubo de H4-13. Esas dos son la unidad 7: integradas
    # (PT-15, 22-11: 0,50 × 4 = 2,0), desplegadas en dos pasos el 01-12-2026 (fb7d5a8d y eafe5ab1) y ACEPTADAS por el
    # propietario ese día a las 04:22 UTC (1,00 × 4 = 4,0). Acta: ops/evidencia-h9/2026-12-01/01-unidad-7-aceptacion.md
    # La ampliación por etapas es el Centro de Operaciones (plazas canarias, modos, cuatro ojos, freno absoluto y la pantalla
    # Operación): integrado en main el 01-12-2026 (A4-20), desplegado ese día en dos pasos (9b011038 y 290d5007) con el CRM
    # 0e8b18f, simulacro de freno AU-5 en real, y ACEPTADO por el propietario a las 20:44 UTC (1,00 × 4 = 4,0; A4-21).
    # Acta: ops/evidencia-h9/2026-12-01/02-centro-operaciones-aceptacion.md. Queda del bloque E: las frases prohibidas vistas
    # en una prueba real (4).
    ("E · Frases prohibidas en real, ampliación por etapas, pendientes H4-11 y H4-13", 12, 8.0),
]

# (apartado): base, [(función, peso, valor de la etapa, nota, tipo)]
# tipo: c = código (pasa por las etapas) · t = entregable técnico que no es código (cuenta entero como técnico)
#       o = hecho operativo (una acción del propietario, una verificación en producción o una prueba real)
APARTADOS = {
    5: (0.25, [
        ("Diseño del recorrido del motor en el laboratorio", 10, 1.00, "hecho (arq-lab)", "t"),
        ("Backend: prompts compilados, enrutador, comprobación, contexto, ejecución y puerta", 55, 0.70, "desplegado y verificado en producción el 23-11 (unidad 2, 9c2325a1) y usado en real: la línea base (20 ejecuciones) reproduce el fallo de la cuarta prueba con su misma causa. No sube a 1,00: el juez del laboratorio lee los marcadores de la lista sin expandir (da «no cumple» también a una lista válida; la medición se leyó del detalle del motor) y la puerta de publicar con lab_source=engine no se ha ejercitado", "c"),
        ("CRM: lanzar y ver una ejecución del motor", 15, 1.00, "aceptada en uso real: publicada el 23-11 (CRM 744dfc2), y esa noche el propietario creó el escenario E-001 y lanzó y vio 20 ejecuciones del recorrido del motor desde la pantalla", "c"),
        ("Una ejecución real del motor con una versión, desplegada", 20, 1.00, "hecha: la línea base de la versión 3, 20 ejecuciones reales en producción lanzadas por el propietario (22-11 por la noche; evidencia 05 del 23-11): 1 válida escrita por el modelo, 18 al respaldo y 1 sin resultado", "o"),
    ]),
    6: (0.50, [
        ("Perfil de voz revisión 3 aprobado por otra cuenta", 10, 1.00, "aprobada el 24-11 a las 15:52 UTC por la cuenta 38 («QA ULTRON - Revisor»), que no la creó (la creó y la envió la 32); evidencia 2026-11-24/07", "o"),
        ("Veredicto del laboratorio hablado", 10, 1.00, "«aprobado» el 24-11 a las 16:12 UTC por la cuenta 38 sobre la sesión d2294e47 (la abrió la 27; la versión es de la 32), con la huella 2474d9e8821e de la publicación; evidencia 2026-11-24/08", "o"),
        ("Publicación de la voz en canario", 25, 0.70, "publicada el 24-11 a las 16:17 UTC (agente 6, 2474d9e8821e, cadena canary:ok) y verificada; smoke 4a 48 OK · 1 FALLO (expectativa anterior a E20) · 5 omitidos; falta la decisión del propietario sobre ese FALLO y sobre la regla «ni puesto a la venta» (publicó la 27), y la llamada real; evidencia 2026-11-24/08", "o"),
        ("Sofía dice los beneficios de los planes (datos del CRM en la llamada)", 20, 0.70, "desplegado y verificado en producción el 23-11 (unidad 6, 1a64ed08), con el gobierno de esos textos de PT-14: la llave plans.commercial_text la tienen solo las 4 cuentas activas de Super Admin y la regla se comprobó con el código desplegado; falta oírlo en una llamada real", "c"),
        ("Guarda de voz ampliada para contactos reales", 15, 0.32, "léxico ampliado y nombre del plan por la guarda (C-1 i y ii), revisado por seguridad; quedan huecos y frenos falsos por calibrar", "c"),
        ("Instrucciones del Studio aplicadas a la voz, vistas en una llamada real", 20, 0.00, "", "o"),
    ]),
    7: (0.30, [
        ("Origen de las salientes: el número empresarial compartido (código, mandos, seguridad)", 25, 0.70, "desplegado y verificado en producción: el código, el 23-11 (unidad 6, 1a64ed08); los mandos y la identidad compartida, con A0 el 24-11 (ADMITIDA por el servidor a las 06:02 UTC, evidencia 2026-11-24/01); falta la llamada canaria real", "c"),
        ("Clave restringida, importación en ElevenLabs y piezas de la fase 2", 15, 0.70, "cargadas y verificadas en producción con A0 el 24-11: clave de Laravel restringida (4 permisos; h8-twilio-check «APTA · cuenta principal») e importación solo saliente sin agente, hecha con el Auth Token principal por decisión del propietario (Enmienda 22; su salida es la fila de reimportar y rotar, que sigue a 0)", "o"),
        ("Apertura de la constante de llamadas y su despliegue", 15, 0.70, "desplegada y verificada en producción con A1 el 24-11 (dad258f5, 4a COMPLETADO; pruebas rehechas y revisadas, b0105991; evidencia 2026-11-24/05); falta la llamada canaria real", "c"),
        ("Robustez de la llamada: plazo del job y salida de la que no llegó a iniciarse", 15, 0.70, "desplegado y verificado en producción el 23-11 (unidad 6, 1a64ed08): la migración cambió solo el disparador de voice_calls; falta la prueba con una llamada real", "c"),
        ("Primera llamada real satisfactoria", 25, 0.00, "no antes del lunes 23-11", "o"),
        ("Entrantes: necesidad de enrutamiento documentada", 5, 1.00, "documentado; no resuelto por diseño", "t"),
    ]),
    8: (0.50, [
        ("Clasificador de respuestas", 30, 0.70, "desplegado y verificado en producción el 22-11 (lote 2, fddd3450); apagado: falta la prueba real", "c"),
        ("Sombra con estrategias reales (observación de siete días)", 35, 0.00, "exige dos personas vinculadas", "o"),
        ("WhatsApp automático en canario real", 25, 0.00, "exige plantilla aprobada por Meta", "o"),
        ("Voz por estrategia en canario real", 10, 0.00, "depende del apartado 7", "o"),
    ]),
    9: (0.60, [
        ("Seguridad R3 de la bandeja (R3-1 a R3-3, F-1 a F-3, m-1 y m-2)", 60, 0.70, "desplegado y verificado en producción el 22-11 (lote 1, 45b53023)", "c"),
        ("CRM: los once motivos y el aviso del reclamo", 15, 0.70, "publicado y verificado desde fuera el 22-11 (CRM a9e7e7a); falta verlo con una sesión real", "c"),
        ("Decisión D-3 (frenos ajenos)", 5, 0.00, "decisión del propietario", "o"),
        ("Modo asistido en vivo con una prueba real", 20, 0.00, "exige estrategias publicadas", "o"),
    ]),
    10: (0.35, [
        ("Libro de autorizaciones, lector y rutas", 30, 0.70, "desplegado y verificado en producción el 23-11 (unidad 4, 3caa1ba9): la migración creó solo la tabla prevista y registrar o confirmar responde 409 mientras no haya texto legal; falta la prueba real", "c"),
        ("CRM: pantalla de autorizaciones de contacto", 10, 0.40, "implementada, probada y con su revisión final aprobada tras cerrar el bloqueante del identificador del socio (PT-07, PT-10 y PT-18, 22-11); va dentro del CRM publicado el 23-11 (744dfc2), pero la pestaña no aparece hasta que el servidor conozca sus llaves (unidad 4): no sube hasta entonces", "c"),
        ("Texto legal, fuentes e identidad de socios sin prospecto", 10, 0.00, "decisión del propietario y su asesoría", "o"),
        ("Quejas presenciales y descarte de una queja mal detectada", 15, 0.70, "desplegado y verificado en producción el 23-11 (unidad 4, 3caa1ba9): solo Super Admin tiene las llaves y la regla de 30 días se comprobó con el código desplegado, sin registrar ninguna queja real; falta la prueba real", "c"),
        ("Cuatro ojos por regla", 20, 0.70, "desplegado y verificado en producción el 22-11 (lote 2, fddd3450); apagado: falta la prueba real", "c"),
        ("Dos personas reales vinculadas", 15, 0.00, "acción del propietario", "o"),
    ]),
    11: (0.45, [
        ("Permisos de Meta verificados en producción", 10, 1.00, "sonda ok el 22-11", "o"),
        ("Primeras plantillas redactadas y validadas", 15, 0.40, "cinco, contra el validador real", "t"),
        ("El validador exige la línea de baja en el texto", 5, 0.70, "desplegado y verificado en producción el 23-11 (unidad 4, 3caa1ba9): va en el mismo despliegue; hoy no hay plantillas; falta la prueba real", "c"),
        ("Primera plantilla enviada y aprobada por Meta", 35, 0.00, "exige dos personas vinculadas", "o"),
        ("Canario real con una plantilla aprobada", 35, 0.00, "", "o"),
    ]),
    12: (0.45, [
        ("Análisis de los tres asuntos, contrastado con producción", 20, 1.00, "0 pagos aprobados sin activar", "t"),
        ("Aviso automático de pago aprobado sin membresía", 40, 0.70, "desplegado y verificado en producción el 22-11 (lote 2, fddd3450); apagado: falta la prueba real", "c"),
        ("Corrección del cobro manual con IVA adicional", 25, 0.70, "desplegado y verificado en producción el 23-11 (unidad 5, 1a45a9a2): el fichero desplegado es el del commit, Pricing V2 sigue apagado y los precios, las tasas y las facturas no cambiaron; falta la prueba real con Pricing V2, que depende de que el propietario lo encienda", "c"),
        ("Decisión sobre el activador de membresías", 15, 0.00, "recomendado no tocar; lo decide el propietario", "o"),
    ]),
    13: (0.40, [
        ("Rotar la clave de ElevenLabs", 35, 0.00, "acción del propietario", "o"),
        ("Copias históricas del entorno: revisadas y limpiadas", 25, 0.40, "revisadas; la limpieza pide autorización", "c"),
        ("Rol Administrativo y cuentas Super Admin: revisados y ajustados", 20, 0.40, "revisados; el ajuste pide autorización", "c"),
        ("Reimportar el número en ElevenLabs con clave restringida y rotar el token maestro", 20, 0.00, "", "o"),
    ]),
    14: (0.00, [
        ("Batería completa sobre la integración final", 15, 1.00, "hecha el 23-11 sobre integracion/final con todo dentro, PT-14 y PT-19 incluidos (4e53f04a): 19 781 pruebas; el único fallo es la puerta de diff, que pasa sola al subir (PT-11)", "t"),
        ("Recorridos de extremo a extremo simulados sobre la integración", 25, 1.00, "hechos el 22-11 (PT-12): WhatsApp, automatización, gobierno y seguridad demostrados en simulado; voz parcial (el audio y el corte por duración solo los demuestra una llamada real)", "t"),
        ("Pruebas canarias reales de los cinco recorridos", 45, 0.00, "", "o"),
        ("Matriz final de aceptación", 15, 0.00, "es la aceptación con las pruebas reales; el documento técnico (PT-13, MATRIZ_ACEPTACION_TECNICA.md) existe desde el 22-11 y no mueve este valor", "o"),
    ]),
}


def avance_4():
    assert sum(p for _, p, _ in BLOQUES_4) == 100
    return sum(h for _, _, h in BLOQUES_4) / 100.0


def lecturas(valor, tipo="c"):
    """Cuánto de una función es técnico y cuánto operativo. El código reparte por etapas (técnico hasta 0,50)."""
    if tipo == "t":
        return valor, 0.0
    if tipo == "o":
        return 0.0, valor
    return min(valor, 0.5), max(valor - 0.5, 0.0)


def calcular():
    assert sum(PESOS.values()) == 100
    filas = []
    for n in sorted(PESOS):
        if n in (1, 2, 3):
            a, t, o, base = 1.0, None, None, None
        elif n == 4:
            a, t, o, base = avance_4(), None, None, None
        else:
            base, funciones = APARTADOS[n]
            assert sum(f[1] for f in funciones) == 100, n
            tec = sum(f[1] / 100.0 * lecturas(f[2], f[4])[0] for f in funciones)
            ope = sum(f[1] / 100.0 * lecturas(f[2], f[4])[1] for f in funciones)
            a = base + (1 - base) * (tec + ope)
            t, o = (1 - base) * tec, (1 - base) * ope
        filas.append({"apartado": n, "nombre": NOMBRES[n], "peso": PESOS[n], "avance": a, "base": base, "tecnico": t, "operativo": o})
    return filas, sum(f["peso"] * f["avance"] for f in filas)


def main():
    filas, total = calcular()
    if "--json" in sys.argv:
        print(json.dumps({"global": round(total, 2), "apartados": filas}, ensure_ascii=False, indent=1))
        return
    print("Apartado                                        Peso  Avance   (base · técnico ganado · operativo ganado)")
    for f in filas:
        extra = "" if f["base"] is None else "   (%2.0f %% · +%.1f · +%.1f)" % (f["base"] * 100, f["tecnico"] * 100, f["operativo"] * 100)
        print("%2d %-44s %4d  %5.1f %%%s" % (f["apartado"], f["nombre"][:44], f["peso"], f["avance"] * 100, extra))
    print("GLOBAL: %.1f %%   (exacto: %.2f)" % (total, total))
    print()
    for n in sorted(APARTADOS):
        base, funciones = APARTADOS[n]
        print("Apartado %d · %s" % (n, NOMBRES[n]))
        for nombre, peso, valor, nota, tipo in funciones:
            print("   %3d  %.2f  %s  %s%s" % (peso, valor, {"c": "código   ", "t": "técnico  ", "o": "operativo"}[tipo], nombre, (" — " + nota) if nota else ""))


if __name__ == "__main__":
    main()
