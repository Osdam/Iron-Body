# Las pruebas de la apertura, rehechas sobre `1a64ed08` (24-11-2026)

**Por qué.** Los parches del 12-11 (`../0001-T-3287769b.patch` y siguientes) ya no aplican sobre lo que sirve producción
(`1a64ed08`). `backend/tests/Feature/Telephony/Support/VoiceFixtures.php` cambió en `main` con PT-14 (`748f17ab` y
`90653164`). El runbook (paso 9) manda rehacerlas sobre la punta real, sin resolver a mano. El propietario lo autorizó
el 24-11: «solo pruebas, rama local, con revisión».

**Cómo [C].**
- Rama local `prep/voice-calls-open-tests-2411`, en el worktree `_worktrees/voz-apertura-pruebas-2411/Iron-Body`, que
  no se sube: `1a64ed08` + `2a26f703` (la apertura simulada; nunca se sube) + `0b9811ab` (T') + `4cfc20a1` (T2') +
  `04dc5de1` (T3').
- Los tres, con `git am -3`: la fusión a tres bandas de git, sin conflictos ni resolución a mano.

| Comprobación | Resultado |
|---|---|
| `git range-diff 3287769b^..33ba6299 HEAD~3..HEAD` | T cambia solo por contexto (la línea `use App\Models\Plan;` que añadió PT-14); T2 y T3, «=» |
| Ficheros fuera de `backend/tests/` | 0 |
| Sobre `1a64ed08`, con solo la línea abierta | Caen **69 casos, 35 métodos, 21 ficheros**, como el 11-11 y el 22-11; el grupo amplio (7 025 pruebas) no añade ninguna |
| Abierta y con los parches: `bateria-rapida.txt` | **OK (624 tests, 25 386 aserciones)** |
| Abierta y con los parches: el grupo amplio | **OK (7 035 tests, 410 547 aserciones, 625 omitidas)** |
| `integrations-cases-check.py` | RESULTADO: OK |
| No tautológicas: los parches con la constante CERRADA | Errors 10, Failures 69: caen 79, como el 11-11 y el 22-11 |

**Los parches de esta carpeta** salen de `git format-patch -3` sobre `04dc5de1`. Huellas sha256: `a3f15a7b5f128ff5…`,
`fb3963a7e2037397…` y `a81ca9b747db6dc4…`.

**Uso en el paso 9.4, que SUSTITUYE las órdenes del runbook** (`RUNBOOK_PRIMERA_LLAMADA.md:294-295`, que aún nombran
los commits viejos):
1. Antes, `git fetch`: si `origin/main` o producción ya no están en `1a64ed08`, se repite la medición.
2. Sobre el commit real de la apertura, `git cherry-pick 0b9811ab 4cfc20a1 04dc5de1`. Si la rama local no existe, `git am`
   de estos tres ficheros.
3. La comprobación es `git range-diff 2a26f703..04dc5de1 HEAD~3..HEAD`, que tiene que dar «=» en los tres. El
   `range-diff 3287769b^..33ba6299` del runbook daría «!» en T, solo por el contexto, y mandaría parar.
4. Después, las baterías del runbook.

**Revisión independiente (agente `reviewer`, 24-11): APROBADO CON CONDICIONES, sin bloqueantes.**
- T', T2' y T3' son las pruebas originales trasladadas.
- Rehizo la fusión aparte con `git merge-file` y salen 30 ficheros idénticos byte a byte.
- No hay aserciones relajadas ni `skip` nuevos, y las baterías y la prueba de que no son tautológicas salen iguales.
- Su condición es la de arriba: usar estos commits y este `range-diff` en el paso 9.4.
