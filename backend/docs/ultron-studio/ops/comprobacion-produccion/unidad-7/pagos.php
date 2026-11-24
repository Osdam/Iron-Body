<?php

// SOLO LECTURA. Pagos, precios, Wompi y Factus en producción, para comparar antes y después de la UNIDAD 5.
// Solo banderas, recuentos, estados y horas. Ningún importe por persona, nombre, documento ni secreto.
// Uso: cd /var/www/api/backend && sudo -u www-data php < u5-pagos.php

require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Support\Facades\DB;

DB::statement('SET default_transaction_read_only = on');
DB::statement("SET statement_timeout = '20s'");
$b = static fn ($v): string => $v === null ? 'null' : var_export($v, true);
$lee = static function (string $t, callable $f): void {
    try {
        $v = $f();
    } catch (Throwable $e) {
        $v = 'NO SE PUDO LEER ('.class_basename($e).': '.mb_substr(preg_replace('/\s+/', ' ', $e->getMessage()), 0, 160).')';
    }
    echo $t.': '.(is_string($v) ? $v : json_encode($v, JSON_UNESCAPED_UNICODE))."\n";
};
echo gmdate('Y-m-d H:i:s')." UTC\n";
echo 'billing.pricing.v2_enabled = '.$b(config('billing.pricing.v2_enabled'))."\n";
echo 'billing.pricing.tax_on_top = '.$b(config('billing.pricing.tax_on_top'))."\n";
echo 'billing.tax_decision_confirmed = '.$b(config('billing.tax_decision_confirmed')).' · billing.reconciliation_guard.enabled = '.$b(config('billing.reconciliation_guard.enabled'))."\n";
$f = base_path('app/Http/Controllers/Api/PaymentController.php');
echo 'PaymentController.php desplegado: sha256 '.substr(hash_file('sha256', $f), 0, 16).'… · lleva la salida temprana de PT-16: '.(str_contains((string) file_get_contents($f), "if (config('billing.pricing.v2_enabled', false)) {\n            return;") ? 'sí' : 'no')."\n";
$lee('planes por modo de precio', fn () => collect(DB::select('select coalesce(pricing_mode, $$sin modo$$) as m, count(*) as n from plans group by 1 order by 2 desc'))->map(fn ($r) => "{$r->m}={$r->n}")->implode(' · '));
$lee('suma de precios de todos los planes (para ver que ninguno cambia)', fn () => (string) DB::selectOne('select count(*) || $$ planes · suma $$ || coalesce(sum(price), 0) || $$ · huella $$ || substr(md5(string_agg(id || $$:$$ || price, $$,$$ order by id)), 1, 12) as v from plans')->v);
$lee('tasas de impuesto', fn () => collect(DB::select('select code, rate, active from tax_rates order by id'))->map(fn ($r) => "{$r->code}={$r->rate}".($r->active ? '' : ' (inactiva)'))->implode(' · '));
$lee('cobros registrados hoy (día de Bogotá) y el último', fn () => (string) DB::selectOne("select count(*) || $$ · el último a las $$ || coalesce(to_char(max(created_at), 'HH24:MI:SS'), '-') || $$ UTC$$ as v from payments where created_at >= '2026-11-23 05:00:00'")->v);
$lee('cobros de hoy por estado', fn () => collect(DB::select("select coalesce(status, 'null') as s, count(*) as n from payments where created_at >= '2026-11-23 05:00:00' group by 1 order by 2 desc"))->map(fn ($r) => "{$r->s}={$r->n}")->implode(' · '));
$lee('facturas electrónicas por estado', fn () => collect(DB::select('select status, count(*) as n from electronic_invoices group by 1 order by 2 desc'))->map(fn ($r) => "{$r->status}={$r->n}")->implode(' · '));
$lee('última factura electrónica creada y último registro de Factus', fn () => substr((string) DB::selectOne('select max(created_at) as u from electronic_invoices')->u, 0, 19).' · '.substr((string) DB::selectOne('select max(created_at) as u from electronic_invoice_logs')->u, 0, 19));
$lee('rutas registradas', fn () => count(app('router')->getRoutes()).' · de Wompi '.count(array_filter(iterator_to_array(app('router')->getRoutes()), fn ($r) => stripos($r->uri(), 'wompi') !== false)).' · de pagos '.count(array_filter(iterator_to_array(app('router')->getRoutes()), fn ($r) => preg_match('#(^|/)payments(/|$)#', $r->uri()))).' · de facturación '.count(array_filter(iterator_to_array(app('router')->getRoutes()), fn ($r) => preg_match('/factus|invoice|billing/i', $r->uri()))));
$lee('trabajos en espera y fallidos de hoy', fn () => (int) DB::selectOne('select count(*) as n from jobs')->n.' · '.(int) DB::selectOne("select count(*) as n from failed_jobs where failed_at >= '2026-11-23 05:00:00'")->n);
echo "FIN (solo lectura)\n";
