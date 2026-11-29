# Evidencia histórica PT-17 c9

`pt17-borradores-reales-c9.json` copia los 53 borradores originales de los casos
244–261, contenidos en el snapshot local sellado
`storage/test-results/pt17-c9-medicion-real-20261125/lote-06-posterior.json`.
Su SHA-256 es
`7dd6d8506ecbdcf03d22b9431dd6f83736f28ca8075b3a386e820ea287fb420d`.
El sello histórico de la jornada tiene SHA-256
`0704ac346618abd6610b3dea1be621f04dda57ddb079effe0d7e41c854dfc3a2`.

Se conservan sin reparación los textos, la secuencia de intentos, las
comprobaciones del servidor, los críticos y la predicción final. Se incluyen
el catálogo de la lista y los enlaces públicos congelados para reproducir la
expansión oficial sin consultar una base de datos. No se incluyen credenciales,
cuentas, sesiones, cabeceras HTTP o datos de conversaciones productivas.

`textsSha256` firma el JSON compacto de las matrices de textos por caso, con
Unicode y barras sin escapar:
`3a82749da268a52fae10451c488cdcd53407ccd7fcf20ede2e108f6a6e46ec12`.

`casesSha256` protege además los escenarios, checks, críticos y predicciones
originales completos: `e4d93609439158b2be22aab7d6d88b2e4865818e52448ad2c3293702c5855aaf`.

La medición original terminó por orden del propietario tras seis lotes:
18 de 25 casos, con 15 principales y tres controles. El resultado de aceptación
es **FAIL**: cero primeros y cero finales válidos de los 15 principales
ejecutados, con denominador previsto de 20; aun completando perfectamente los
cinco principales restantes, no alcanzaría los umbrales. Los lotes 7–9 quedaron
cancelados. Un control produjo un final válido de 316 caracteres tras una
reescritura. Los otros 52 borradores exceden 320; 17 casos terminan en fallback
por longitud.

Rechazar esos textos mediante una nueva restricción formal no los transforma
en borradores válidos ni mide lo que generará el modelo. Las pruebas offline
conservan el FAIL y no conceden aprobación comercial ni autorización para otra
llamada pagada.
