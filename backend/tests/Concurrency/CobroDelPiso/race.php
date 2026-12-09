<?php

/**
 * Carreras REALES del cobro del piso contra PostgreSQL (ver README.md).
 *
 * Cada petición es un PROCESO aparte (worker.php) con su propia conexión. Para
 * que la carrera cuente, una conexión propia retiene `FOR UPDATE` sobre las
 * filas que diga el escenario (barrera) y solo las suelta cuando
 * pg_blocking_pids ve bloqueadas TODAS las peticiones (o vence el plazo). Las
 * peticiones salen escalonadas 40 ms.
 *
 * Qué compite y qué se espera NO está aquí: vive en escenarios/<nombre>.json
 * (cuerpos, filas de la barrera, consultas que vigilar, códigos esperados e
 * invariantes), y setup.php lo copia en el fichero preparado. Aquí solo está el
 * motor y la lista CERRADA de comprobaciones que un escenario puede pedir
 * (ver comprobar()).
 *
 * Dos modos:
 *  · carrera (por defecto): barrera y peticiones a la vez;
 *  · secuencial (`"mode": "sequential"`): pasos en orden —SQL en la base
 *    desechable o una petición con su código y sus filas esperados—, para lo
 *    que no es una carrera sino un fallo provocado (fallo_a_mitad).
 *
 * Reglas que valen en TODOS los escenarios: ningún proceso muere, ninguna
 * respuesta lleva SQL, y en una carrera ninguna responde 5xx.
 *
 * Uso: php race.php <ruta_backend> <preparado.json> <dbname>
 * Variables: PG_PORT (55432), RACE_DEADLINE (8 s), RACE_RUN (número de corrida,
 * para `alternate_order`).
 * Sale con 0 si se cumplen las invariantes, 1 si no, 2 si el escenario está mal
 * escrito o la base no es desechable, 3 si no hubo solapamiento y tampoco
 * violación (la carrera no cuenta).
 */
[$_, $appPath, $scenarioFile, $dbname] = $argv + [null, null, null, null];
$s = json_decode((string) file_get_contents((string) $scenarioFile), true);
$def = $s['definition'] ?? null;
if (! is_array($s) || ! is_array($def)) {
    fwrite(STDERR, "race: {$scenarioFile} no es un escenario preparado por setup.php\n");
    exit(2);
}
// La barrera, los disparadores y las consultas solo se hacen en una base desechable.
if (! preg_match('/^(ultron_studio_|subs_bea_)/', (string) $dbname)) {
    fwrite(STDERR, "race: base no permitida: {$dbname}\n");
    exit(2);
}

$pgPort = getenv('PG_PORT') ?: '55432';
$pdo = fn () => new PDO("pgsql:host=127.0.0.1;port={$pgPort};dbname={$dbname}", 'ironbody', '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$q = $pdo();
$tmp = dirname((string) $scenarioFile).'/race-'.$s['scenario'].'-'.getmypid();
@mkdir($tmp);

// ── Marcadores del escenario: {period}, {amount}, {shift}, {agreement:N}, {uuid:X} ──

$uuids = [];
$valor = function (string $marca) use ($s, &$uuids) {
    [$nombre, $arg] = array_pad(explode(':', $marca, 2), 2, null);

    return match ($nombre) {
        'period' => $s['period'],
        'amount' => $s['amount'],
        'shift' => (int) $s['shift_id'],
        'agreement' => (int) ($s['agreement_ids'][(int) $arg] ?? throw new RuntimeException("no hay acuerdo {$arg}")),
        // Una clave nueva por corrida; el mismo nombre es la misma clave.
        'uuid' => $uuids[(string) $arg] ??= (function (): string {
            $b = random_bytes(16);
            $b[6] = chr((ord($b[6]) & 0x0F) | 0x40);
            $b[8] = chr((ord($b[8]) & 0x3F) | 0x80);

            return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($b), 4));
        })(),
        default => throw new RuntimeException("marcador desconocido {{$marca}}"),
    };
};
$resolver = function (mixed $v) use (&$resolver, $valor): mixed {
    if (is_array($v)) {
        return array_map($resolver, $v);
    }
    if (! is_string($v)) {
        return $v;
    }
    // Un marcador solo conserva su tipo (los ids van como enteros).
    if (preg_match('/^\{([a-z_]+(?::[A-Za-z0-9_]+)?)\}$/', $v, $m) === 1) {
        return $valor($m[1]);
    }

    return preg_replace_callback('/\{([a-z_]+(?::[A-Za-z0-9_]+)?)\}/', fn ($m) => (string) $valor($m[1]), $v);
};

// ── Procesos ────────────────────────────────────────────────────────────────

$lanzar = function (int $i, array $r) use ($appPath, $tmp, $s): array {
    $jobFile = "{$tmp}/job-{$i}.json";
    $outFile = "{$tmp}/out-{$i}.json";
    file_put_contents($jobFile, json_encode($r + ['token' => $s['token']]));

    return [
        'proc' => proc_open([PHP_BINARY, __DIR__.'/worker.php', $appPath, $jobFile, $outFile], [1 => ['file', "{$tmp}/stdout-{$i}.txt", 'w'], 2 => ['file', "{$tmp}/stderr-{$i}.txt", 'w']], $pipes),
        'out' => $outFile,
        'request' => $r,
    ];
};
$recoger = function (array $p): array {
    proc_close($p['proc']);
    $res = json_decode((string) @file_get_contents($p['out']), true) ?? ['label' => $p['request']['label'], 'status' => -1, 'body' => null];

    return $res + ['agreement' => $p['request']['agreement'] ?? null];
};

$violations = [];
$responses = [];
$maxBlocked = 0;
$overlap = true;
$expectedBlocked = 0;
$barrierHeldMs = 0;
$pasos = [];

$totales = function () use ($q): array {
    $uno = fn (string $sql) => (int) $q->query($sql)->fetchColumn();

    return [
        'charges' => $uno('SELECT count(*) FROM trainer_commission_charges'),
        'receivables' => $uno('SELECT count(*) FROM receivables'),
        'payments' => $uno('SELECT count(*) FROM receivable_payments'),
        'splits' => $uno('SELECT count(*) FROM receivable_payment_splits'),
    ];
};

if (($def['mode'] ?? 'race') === 'sequential') {
    // ── Secuencial: un fallo provocado, paso a paso ──────────────────────────
    foreach ($def['steps'] ?? [] as $n => $paso) {
        $etiqueta = $paso['label'] ?? "paso-{$n}";
        if (isset($paso['sql'])) {
            foreach ((array) $paso['sql'] as $sql) {
                $q->exec($sql);
            }
            $pasos[] = "{$etiqueta}: SQL";

            continue;
        }

        $res = $recoger($lanzar($n, $resolver($paso['request'])));
        $responses[] = $res;
        $min = (int) ($paso['expect_status']['min'] ?? 200);
        $max = (int) ($paso['expect_status']['max'] ?? 299);
        if ($res['status'] < $min || $res['status'] > $max) {
            $violations[] = "{$etiqueta}: respondió {$res['status']} (se esperaba {$min}..{$max})";
        }
        if (isset($paso['expect_totals'])) {
            $hay = $totales();
            foreach ($paso['expect_totals'] as $tabla => $esperado) {
                if (($hay[$tabla] ?? null) !== (int) $esperado) {
                    $violations[] = "{$etiqueta}: {$tabla} = ".($hay[$tabla] ?? '?')." (esperado {$esperado})";
                }
            }
        }
        $pasos[] = sprintf('%s → %d %s', $etiqueta, $res['status'], $res['body']['message'] ?? '');
    }
} else {
    // ── Carrera: barrera, peticiones a la vez, y soltar cuando todas esperan ──
    $tabla = $def['barrier']['table'] ?? '';
    if (! in_array($tabla, ['trainer_commission_agreements', 'cash_shifts'], true)) {
        fwrite(STDERR, "race: barrera sobre una tabla no prevista: {$tabla}\n");
        exit(2);
    }
    $filas = array_map('intval', (array) $resolver($def['barrier']['ids'] ?? []));
    $requests = array_map($resolver, $def['requests'] ?? []);
    // Para recorrer las dos ramas de una carrera que depende de quién llegue
    // primero (cierre_concurrente): en las corridas pares sale antes la otra.
    if (($def['alternate_order'] ?? false) && ((int) (getenv('RACE_RUN') ?: 1)) % 2 === 0) {
        $requests = array_reverse($requests);
    }

    $barrier = $pdo();
    $watch = $pdo();
    $barrier->beginTransaction();
    $barrier->exec("SELECT id FROM {$tabla} WHERE id IN (".implode(',', $filas).') ORDER BY id FOR UPDATE');

    $procs = [];
    $startAt = microtime(true);
    foreach ($requests as $i => $r) {
        $procs[$i] = $lanzar($i, $r);
        usleep(40000); // escalón de 40 ms
    }

    $expectedBlocked = (int) ($def['expected_blocked'] ?? count($requests));
    $likeSql = implode(' OR ', array_map(fn ($l) => 'query ILIKE '.$watch->quote($l), $def['watch'] ?? []));
    $deadline = microtime(true) + (float) (getenv('RACE_DEADLINE') ?: 8);
    do {
        $n = (int) $watch->query("SELECT count(*) FROM pg_stat_activity WHERE datname = current_database() AND pid <> pg_backend_pid() AND cardinality(pg_blocking_pids(pid)) > 0 AND ({$likeSql})")->fetchColumn();
        $maxBlocked = max($maxBlocked, $n);
        if ($n >= $expectedBlocked) {
            break;
        }
        usleep(5000);
    } while (microtime(true) < $deadline);
    $barrierHeldMs = (int) round((microtime(true) - $startAt) * 1000);
    $barrier->commit();

    foreach ($procs as $i => $p) {
        $responses[$i] = $recoger($p);
    }
    $overlap = $maxBlocked >= $expectedBlocked;

    if (count(array_filter($responses, fn ($r) => $r['status'] >= 500)) > 0) {
        $violations[] = 'hubo respuestas 5xx';
    }
    $codigos = array_map(fn ($r) => $r['status'], $responses);
    sort($codigos);
    $permitidos = $def['expected_statuses'] ?? [];
    if (! in_array($codigos, $permitidos, true)) {
        $violations[] = 'se esperaba '.implode(' o ', array_map(fn ($c) => '['.implode(', ', $c).']', $permitidos))
            .'; hubo: '.implode(', ', $codigos);
    }
}

// ── Reglas de todos los escenarios ──────────────────────────────────────────

foreach ($responses as $r) {
    if ($r['status'] <= 0) {
        $violations[] = "{$r['label']}: el proceso murió (".($r['body']['exception'] ?? 'sin salida').')';
    }
    $cuerpo = json_encode($r['body'], JSON_UNESCAPED_UNICODE);
    foreach (['SQLSTATE', 'insert into', 'select * from', 'update "', 'Connection: pgsql'] as $rastro) {
        if (stripos((string) $cuerpo, $rastro) !== false) {
            $violations[] = "{$r['label']}: la respuesta lleva SQL («{$rastro}»)";
            break;
        }
    }
}

// ── Invariantes del escenario ───────────────────────────────────────────────

$porAcuerdo = function (int $acuerdo) use ($q, $s): array {
    $uno = fn (string $sql) => $q->query($sql)->fetchColumn();
    $periodo = $s['period'].'-01';
    $abonos = "FROM receivable_payments p JOIN trainer_commission_charges c ON c.receivable_id = p.receivable_id
        WHERE c.agreement_id = {$acuerdo} AND p.status = 'applied'";

    return [
        'live_charges' => (int) $uno("SELECT count(*) FROM trainer_commission_charges c JOIN receivables r ON r.id = c.receivable_id
            WHERE c.agreement_id = {$acuerdo} AND c.period = '{$periodo}' AND r.status <> 'cancelled'"),
        'charges' => (int) $uno("SELECT count(*) FROM trainer_commission_charges WHERE agreement_id = {$acuerdo}"),
        'applied_payments' => (int) $uno("SELECT count(*) {$abonos}"),
        'collected' => (float) $uno("SELECT coalesce(sum(p.amount), 0) {$abonos}"),
        'mixed_payments' => (int) $uno("SELECT count(*) {$abonos} AND p.method = 'mixed'"),
        'splits' => (int) $uno("SELECT count(*) FROM receivable_payment_splits sp JOIN receivable_payments p ON p.id = sp.receivable_payment_id
            JOIN trainer_commission_charges c ON c.receivable_id = p.receivable_id WHERE c.agreement_id = {$acuerdo} AND p.status = 'applied'"),
        'split_methods' => array_column($q->query("SELECT sp.method FROM receivable_payment_splits sp JOIN receivable_payments p ON p.id = sp.receivable_payment_id
            JOIN trainer_commission_charges c ON c.receivable_id = p.receivable_id WHERE c.agreement_id = {$acuerdo} AND p.status = 'applied' ORDER BY sp.id")->fetchAll(PDO::FETCH_ASSOC), 'method'),
    ];
};

/** La única respuesta con ese código (o null si hay cero o varias). */
$deCodigo = function (int $codigo) use (&$responses): ?array {
    $hay = array_values(array_filter($responses, fn ($r) => $r['status'] === $codigo));

    return count($hay) === 1 ? $hay[0] : null;
};

$resultado = null;
foreach ($resolver($def['checks'] ?? []) as $c) {
    switch ($c['check']) {
        // Lo que quedó escrito para un acuerdo: por índice o el de la petición que respondió `of_status`.
        case 'agreement_rows':
            if (isset($c['of_status'])) {
                $r = $deCodigo((int) $c['of_status']);
                if ($r === null || $r['agreement'] === null) {
                    $violations[] = "no hay una (y solo una) respuesta {$c['of_status']} con acuerdo";
                    break;
                }
                $indice = (int) $r['agreement'];
            } else {
                $indice = (int) $c['agreement'];
            }
            $acuerdo = (int) $s['agreement_ids'][$indice];
            $hay = $porAcuerdo($acuerdo);
            $quien = "acuerdo #{$acuerdo}";
            if (isset($c['live_charges'], $c['charges']) && ($hay['live_charges'] !== $c['live_charges'] || $hay['charges'] !== $c['charges'])) {
                $violations[] = "{$quien}: {$hay['live_charges']} cobros vigentes ({$hay['charges']} en total) del mismo mes (esperado {$c['live_charges']})";
            } elseif (isset($c['charges']) && $hay['charges'] !== $c['charges']) {
                $violations[] = "{$quien}: {$hay['charges']} cobros (esperado {$c['charges']})";
            }
            if (isset($c['applied_payments'])
                && ($hay['applied_payments'] !== $c['applied_payments'] || (isset($c['collected']) && abs($hay['collected'] - (float) $c['collected']) > 0.001))) {
                $violations[] = "{$quien}: {$hay['applied_payments']} abonos por {$hay['collected']} (esperado {$c['applied_payments']} por ".($c['collected'] ?? '?').'): se cobró dos veces el mismo mes';
            }
            if (isset($c['splits'])) {
                if ($hay['splits'] !== $c['splits']) {
                    $violations[] = "{$quien}: {$hay['splits']} partes (esperado {$c['splits']})";
                }
                if ($c['splits'] > 0 && $hay['mixed_payments'] !== $hay['applied_payments']) {
                    $violations[] = "{$quien}: el abono con partes no quedó como `mixed`";
                }
            }
            if (isset($c['split_methods']) && $hay['split_methods'] !== $c['split_methods']) {
                $violations[] = "{$quien}: partes en ".json_encode($hay['split_methods']).' (esperado '.json_encode($c['split_methods']).')';
            }
            break;

            // Las filas de toda la base (la desechable solo tiene lo de este escenario).
        case 'totals':
            $hay = $totales();
            foreach (['charges', 'receivables', 'payments', 'splits'] as $tabla) {
                if (isset($c[$tabla]) && $hay[$tabla] !== (int) $c[$tabla]) {
                    $violations[] = "{$tabla}: {$hay[$tabla]} en la base (esperado {$c[$tabla]})";
                }
            }
            break;

            // Una deuda sin cobro del mes es la deuda abierta que deja un cobro a medias.
        case 'no_orphan_receivables':
            $huerfanas = (int) $q->query('SELECT count(*) FROM receivables r WHERE NOT EXISTS (SELECT 1 FROM trainer_commission_charges c WHERE c.receivable_id = r.id)')->fetchColumn();
            if ($huerfanas !== 0) {
                $violations[] = "{$huerfanas} deudas sin cobro del mes: quedó una deuda a medias";
            }
            break;

            // El cuerpo de la respuesta que tuvo ese código.
        case 'response':
            $r = $deCodigo((int) $c['status']);
            if ($r === null) {
                $violations[] = "no hay una (y solo una) respuesta {$c['status']}";
                break;
            }
            foreach ($c['json'] ?? [] as $clave => $esperado) {
                if (($r['body'][$clave] ?? null) !== $esperado) {
                    $violations[] = "{$r['label']}: «{$clave}» = ".json_encode($r['body'][$clave] ?? null).' (esperado '.json_encode($esperado).')';
                }
            }
            if (isset($c['message_contains']) && ! str_contains((string) ($r['body']['message'] ?? ''), $c['message_contains'])) {
                $violations[] = "{$r['label']}: el mensaje no dice «{$c['message_contains']}»";
            }
            if (isset($c['only_keys'])) {
                $claves = array_keys((array) $r['body']);
                sort($claves);
                if ($claves !== $c['only_keys']) {
                    $violations[] = "{$r['label']}: trae ".json_encode($claves).' (solo '.json_encode($c['only_keys']).'): datos del recurso ajeno';
                }
            }
            if (isset($c['same_charge_as_status'])) {
                $otra = $deCodigo((int) $c['same_charge_as_status']);
                $a = $r['body']['charge']['id'] ?? null;
                $b = $otra['body']['charge']['id'] ?? null;
                if ($a === null || $a !== $b) {
                    $violations[] = "{$r['label']}: devuelve el cobro ".json_encode($a).' y no el original '.json_encode($b);
                }
            }
            break;

            // Cobro contra cierre: o el cobro entró y el cierre lo congeló entero, o no entró nada.
        case 'close_vs_charge':
            $porEtiqueta = array_column($responses, null, 'label');
            $cobro = $porEtiqueta[$c['charge_label']] ?? null;
            $cierre = $porEtiqueta[$c['close_label']] ?? null;
            $turno = $q->query('SELECT status, cash_sales_total, transfer_total, operations_count FROM cash_shifts WHERE id = '.(int) $s['shift_id'])->fetch(PDO::FETCH_ASSOC);
            if (($cierre['status'] ?? null) !== 200 || $turno['status'] !== 'closed') {
                $violations[] = 'el cierre no se completó: '.($cierre['status'] ?? '?').' y el turno quedó «'.$turno['status'].'»';
            }
            if (($cobro['status'] ?? null) === 201) {
                $resultado = 'el cobro entró primero (201) y el cierre lo congeló';
                $abonoTurno = (int) $q->query("SELECT count(*) FROM receivable_payments WHERE status = 'applied' AND cash_shift_id = ".(int) $s['shift_id'])->fetchColumn();
                $partes = $totales()['splits'];
                if (abs((float) $turno['cash_sales_total'] - (float) $c['cash']) > 0.001 || abs((float) $turno['transfer_total'] - (float) $c['transfer']) > 0.001
                    || (int) $turno['operations_count'] !== (int) $c['operations'] || $abonoTurno !== 1 || $partes !== (int) $c['splits']) {
                    $violations[] = "el cierre congeló efectivo {$turno['cash_sales_total']}, transferencia {$turno['transfer_total']} y {$turno['operations_count']} operaciones"
                        ." con {$abonoTurno} abonos y {$partes} partes (esperado {$c['cash']} + {$c['transfer']}, {$c['operations']} operación y {$c['splits']} partes)";
                }
            } elseif (($cobro['status'] ?? null) === 422) {
                $resultado = 'el cierre entró primero: 422 sin caja y nada escrito';
                if (stripos((string) ($cobro['body']['message'] ?? ''), 'caja') === false) {
                    $violations[] = 'el 422 del cobro no es «sin caja»: '.($cobro['body']['message'] ?? '');
                }
                $hay = $totales();
                if ($hay !== ['charges' => 0, 'receivables' => 0, 'payments' => 0, 'splits' => 0]) {
                    $violations[] = 'el cobro rechazado dejó filas: '.json_encode($hay);
                }
                if ((float) $turno['cash_sales_total'] !== 0.0 || (float) $turno['transfer_total'] !== 0.0) {
                    $violations[] = "el cierre congeló dinero que no entró: {$turno['cash_sales_total']} / {$turno['transfer_total']}";
                }
            } else {
                $violations[] = 'el cobro respondió '.($cobro['status'] ?? '?').' (esperado 201 o 422)';
            }
            break;

        default:
            fwrite(STDERR, "race: comprobación desconocida «{$c['check']}»\n");
            exit(2);
    }
}

$report = [
    'scenario' => $s['scenario'],
    'mode' => $def['mode'] ?? 'race',
    'run' => (int) (getenv('RACE_RUN') ?: 1),
    'requests' => count($responses),
    'max_blocked_seen' => $maxBlocked,
    'expected_blocked' => $expectedBlocked,
    'overlap' => $overlap,
    'barrier_held_ms' => $barrierHeldMs,
    'responses' => array_map(fn ($r) => sprintf('%s → %d %s', $r['label'], $r['status'], $r['body']['message'] ?? (($r['body']['idempotent_replay'] ?? false) ? '(réplica)' : '')), $responses),
    'steps' => $pasos,
    'outcome' => $resultado,
    'db' => $totales() + ['per_agreement' => array_map(fn ($id) => array_diff_key($porAcuerdo((int) $id), ['split_methods' => 1]), $s['agreement_ids'])],
    'violations' => $violations,
];
echo json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE)."\n";
exit($violations !== [] ? 1 : ($overlap ? 0 : 3));
