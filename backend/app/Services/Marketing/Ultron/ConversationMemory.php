<?php

namespace App\Services\Marketing\Ultron;

/**
 * Lo que ULTRON recuerda de una conversación, como ESTADO y no como prosa.
 *
 * Cada campo responde a una pregunta que el modelo no puede contestar leyendo
 * diez mensajes crudos: ¿qué precio ya di? ¿qué beneficios ya conté? ¿qué le
 * ofrecí en mi última frase, para saber a qué dice «sí»? Es un objeto de
 * valor: se carga del JSON de la conversación, se muta con métodos con nombre
 * y se vuelve a guardar entero. Nunca guarda datos de Meta ni teléfonos.
 */
final class ConversationMemory
{
    public const VERSION = 1;

    /** Cuántas entradas conserva cada lista antes de olvidar las más viejas. */
    private const MAX_ITEMS = 40;

    /** @var array<string,mixed> */
    private array $d;

    /** @param array<string,mixed>|null $data */
    private const LISTAS = ['facts_delivered', 'benefits_delivered', 'prices_delivered', 'plans_discussed', 'classes_discussed', 'objections_seen', 'questions_answered'];

    private function __construct(?array $data)
    {
        // Un JSON parcial o corrupto (una lista en null, un objeto donde iba
        // una lista) no puede tumbar decide con un TypeError: se sanea por clave.
        $blank = self::blank();
        $clean = [];
        foreach ($blank as $k => $default) {
            $v = is_array($data) && array_key_exists($k, $data) ? $data[$k] : $default;
            if (in_array($k, self::LISTAS, true)) {
                $clean[$k] = is_array($v) ? array_values($v) : [];
            } elseif (is_array($default) || $default === null) {
                $clean[$k] = is_array($v) ? $v : null;
            } else {
                $clean[$k] = $v;
            }
        }
        $this->d = $clean;
        $this->d['version'] = self::VERSION;
    }

    /** @param array<string,mixed>|null $data */
    public static function fromArray(?array $data): self
    {
        return new self($data);
    }

    public static function empty(): self
    {
        return new self(null);
    }

    /** @return array<string,mixed> */
    public static function blank(): array
    {
        return [
            'version' => self::VERSION,
            'facts_delivered' => [],        // [{key, at, message_id}]
            'benefits_delivered' => [],     // [{plan_id, benefit, at}]
            'prices_delivered' => [],       // [{plan_id, at, message_id}]
            'plans_discussed' => [],        // [plan_id]
            'classes_discussed' => [],      // [string]
            'objections_seen' => [],        // [{type, at}]
            'questions_answered' => [],     // [{key, at}]
            'last_agent_question' => null,  // {text, at, message_id}
            'last_agent_offer' => null,     // {kind, plan_id, text, at}
            // La solicitud de día de cortesía viva, para no volver a pedir la
            // fecha que la persona ya dio y para no prometer una confirmación
            // que no existe. El valor es SIEMPRE un array: bajo un default
            // null, un escalar se pierde al releer.
            'courtesy_request' => null,     // {status, appointment_id, scheduled_at, date, time, at}
            'last_user_question' => null,   // {text, at, message_id}
            'unresolved_question' => null,  // {text, at, message_id}
            'pending_reference' => null,    // {type, kind|plan_id, at}; tras una lista de varios planes: {type: list, plan_ids, at}
            'pending_confirmation' => null, // {question, kind, at}
            'commercial_commitment' => null, // {plan_id, at}
            'last_recommendation' => null,  // {plan_ids, at}
            'last_reference_resolution' => null, // {type, ...} del último turno
            'payment_context' => null,      // lo llena el motor de pagos
            'app_context' => null,          // lo llena el bloque de la app
            /*
             * Si ya saludamos, y si la bienvenida ya se dio.
             *
             * Iba SÓLO en el prompt —«no repitas el saludo si la conversación
             * ya empezó»— y una prueba física lo desmintió: el segundo turno
             * volvió a abrir con «Buenas tardes». Una instrucción sin estado
             * detrás es una sugerencia. Esto es un hecho del CRM.
             */
            'greeted' => null,              // {at, message_id}
            'initial_welcome_delivered' => null, // {at, message_id}
            /*
             * Planes que la persona ya rechazó, para no volver a insistir con
             * el mismo cuando pide «otro» o dice que está caro.
             */
            'plans_rejected' => [],         // [plan_id]
            /*
             * EL OBJETIVO QUE LA CONVERSACIÓN TIENE ENTRE MANOS.
             *
             * Nació de una prueba física: se ofreció el día de cortesía, la
             * persona dio «mañana en la noche», y el turno siguiente vendió un
             * plan. No había nada que consultar: la herramienta se pidió sin
             * hora, la autoridad la rechazó, el rechazo no dejó rastro y la
             * oferta viva se pisó con la siguiente pregunta del agente. Una
             * conversación que no recuerda qué estaba haciendo no puede
             * retomarlo después de una pregunta incidental.
             *
             * `kind`: courtesy_request (los demás vendrán cuando hagan falta).
             * `status`: collecting (faltan datos) | requested (registrada).
             * `data`: lo que ya se sabe (date, time) para no volver a pedirlo.
             */
            'active_goal' => null,          // {kind, status, since, data}
            'updated_at' => null,
        ];
    }

    /** @return array<string,mixed> */
    public function toArray(): array
    {
        return $this->d;
    }

    public function get(string $key): mixed
    {
        return $this->d[$key] ?? null;
    }

    // ── Consultas ─────────────────────────────────────────────────────────────

    public function priceDeliveredFor(int $planId): bool
    {
        foreach ($this->d['prices_delivered'] as $p) {
            if ((int) ($p['plan_id'] ?? 0) === $planId) {
                return true;
            }
        }

        return false;
    }

    /** @return string[] */
    public function benefitsDeliveredFor(int $planId): array
    {
        $out = [];
        foreach ($this->d['benefits_delivered'] as $b) {
            if ((int) ($b['plan_id'] ?? 0) === $planId) {
                $out[] = (string) $b['benefit'];
            }
        }

        return array_values(array_unique($out));
    }

    public function factDelivered(string $key): bool
    {
        foreach ($this->d['facts_delivered'] as $f) {
            if (($f['key'] ?? null) === $key) {
                return true;
            }
        }

        return false;
    }

    /** @return int[] */
    public function plansDiscussed(): array
    {
        return array_values(array_map('intval', $this->d['plans_discussed']));
    }

    /** El plan del que se viene hablando: la última recomendación, o el último discutido. Tras una lista de varios, ninguno ({@see self::severalPlansListed()}). */
    public function pendingPlanId(): ?int
    {
        if ($this->listInFocus() !== null) {
            return null;
        }
        $rec = $this->d['last_recommendation']['plan_ids'] ?? null;
        if (is_array($rec) && $rec !== []) {
            return (int) $rec[0];
        }
        $disc = $this->plansDiscussed();

        return $disc === [] ? null : (int) end($disc);
    }

    // ── Mutaciones (todas devuelven $this) ───────────────────────────────────

    public function deliverPrice(int $planId, string $at, int $messageId): self
    {
        if (! $this->priceDeliveredFor($planId)) {
            $this->push('prices_delivered', ['plan_id' => $planId, 'at' => $at, 'message_id' => $messageId]);
        }

        return $this->discussPlan($planId);
    }

    public function deliverBenefit(int $planId, string $benefit, string $at): self
    {
        if (! in_array($benefit, $this->benefitsDeliveredFor($planId), true)) {
            $this->push('benefits_delivered', ['plan_id' => $planId, 'benefit' => $benefit, 'at' => $at]);
        }

        return $this->discussPlan($planId);
    }

    public function deliverFact(string $key, string $at, int $messageId): self
    {
        if (! $this->factDelivered($key)) {
            $this->push('facts_delivered', ['key' => $key, 'at' => $at, 'message_id' => $messageId]);
        }

        return $this;
    }

    public function discussPlan(int $planId): self
    {
        if (! in_array($planId, $this->plansDiscussed(), true)) {
            $this->d['plans_discussed'][] = $planId;
            $this->d['plans_discussed'] = array_slice($this->d['plans_discussed'], -self::MAX_ITEMS);
        }

        return $this;
    }

    public function discussClass(string $name): self
    {
        if (! in_array($name, $this->d['classes_discussed'], true)) {
            $this->d['classes_discussed'][] = $name;
        }

        return $this;
    }

    public function seeObjection(string $type, string $at): self
    {
        return $this->push('objections_seen', ['type' => $type, 'at' => $at]);
    }

    public function answerQuestion(string $key, string $at): self
    {
        return $this->push('questions_answered', ['key' => $key, 'at' => $at]);
    }

    /** @param int[] $planIds */
    public function recommend(array $planIds, string $at): self
    {
        $ids = array_values(array_unique(array_map('intval', $planIds)));
        if ($ids !== []) {
            $this->d['last_recommendation'] = ['plan_ids' => $ids, 'at' => $at];
            foreach ($ids as $id) {
                $this->discussPlan($id);
            }
        }

        return $this;
    }

    public function commitTo(?int $planId, string $at): self
    {
        $this->d['commercial_commitment'] = $planId === null ? null : ['plan_id' => $planId, 'at' => $at];

        return $this;
    }

    /** La última pregunta del agente y, si era una oferta, qué ofrecía. */
    /** Queda constancia de que ya se saludó y de que la bienvenida ya salió. */
    public function greeted(string $at, int $messageId, bool $conBienvenida): self
    {
        $this->d['greeted'] ??= ['at' => $at, 'message_id' => $messageId];

        if ($conBienvenida) {
            $this->d['initial_welcome_delivered'] ??= ['at' => $at, 'message_id' => $messageId];
        }

        return $this;
    }

    /** La persona dijo que no a este plan: no se le vuelve a ofrecer el mismo. */
    /** @return array{kind:string,status:string,since:?string,data:array<string,mixed>}|null */
    public function activeGoal(): ?array
    {
        $g = $this->d['active_goal'] ?? null;
        if (! is_array($g) || ! isset($g['kind'], $g['status'])) {
            return null;
        }

        return [
            'kind' => (string) $g['kind'],
            'status' => (string) $g['status'],
            'since' => isset($g['since']) ? (string) $g['since'] : null,
            'data' => is_array($g['data'] ?? null) ? $g['data'] : [],
        ];
    }

    public function hasActiveGoal(string $kind, ?string $status = null): bool
    {
        $g = $this->activeGoal();

        return $g !== null && $g['kind'] === $kind && ($status === null || $g['status'] === $status);
    }

    /** @param  array<string,mixed>  $data */
    public function setActiveGoal(string $kind, string $status, array $data, string $at): self
    {
        $previo = $this->activeGoal();
        // Cambiar de estado no reinicia el reloj: «desde» es desde que empezó
        // el objetivo, no desde el último dato que se supo.
        $since = ($previo !== null && $previo['kind'] === $kind) ? ($previo['since'] ?? $at) : $at;
        $this->d['active_goal'] = [
            'kind' => $kind,
            'status' => $status,
            'since' => $since,
            'data' => array_filter($data, static fn ($v) => $v !== null && $v !== ''),
        ];

        return $this;
    }

    public function clearActiveGoal(): self
    {
        $this->d['active_goal'] = null;

        return $this;
    }

    public function rejectPlan(int $planId): self
    {
        $this->d['plans_rejected'] = array_values(array_unique(
            array_merge((array) ($this->d['plans_rejected'] ?? []), [$planId]),
        ));

        return $this;
    }

    /** @return int[] */
    public function rejectedPlans(): array
    {
        return array_map('intval', (array) ($this->d['plans_rejected'] ?? []));
    }

    public function agentAsked(?string $question, ?string $offerKind, ?int $planId, string $at, int $messageId): self
    {
        // Con una lista en pie, este turno solo cambia el foco si es de UN plan: el plan del turno ($planId, que quien
        // llama pide a pendingPlanId() y con la lista es null). Si no, la lista sigue y lo que pregunte u ofrezca este
        // turno no queda atado a ningún plan ({@see self::severalPlansListed()}).
        $list = $this->listInFocus();
        if ($planId !== null) {
            $this->singleOut($planId);
            $list = null;
        }
        $this->d['last_agent_question'] = $question === null ? null
            : ['text' => $question, 'at' => $at, 'message_id' => $messageId];

        if ($offerKind !== null) {
            $this->d['last_agent_offer'] = ['kind' => $offerKind, 'plan_id' => $planId, 'text' => $question, 'at' => $at];
            $this->d['pending_reference'] = ['type' => 'offer', 'kind' => $offerKind, 'plan_id' => $planId, 'at' => $at];
            $this->d['pending_confirmation'] = ['question' => $question, 'kind' => $offerKind, 'at' => $at];
        } else {
            // La última pregunta del agente sustituye a la anterior: una oferta
            // que ya no es la última frase no puede seguir cobrando un «dale».
            $this->d['last_agent_offer'] = null;
            $this->d['pending_confirmation'] = null;
            $plan = $this->pendingPlanId();
            $this->d['pending_reference'] = $plan === null ? null : ['type' => 'plan', 'plan_id' => $plan, 'at' => $at];
        }
        if ($list !== null) {
            $this->d['pending_reference'] = $list;
        }

        return $this;
    }

    /** Una oferta aceptada o rechazada deja de estar pendiente. */
    public function offerResolved(): self
    {
        $this->d['last_agent_offer'] = null;
        $this->d['pending_confirmation'] = null;

        return $this;
    }

    /**
     * UN PLAN SOLO SE ELIGE, SE CONFIRMA O SE IMPONE CON UNA INTENCIÓN INEQUÍVOCA: la persona lo nombra o pregunta por
     * él, el agente habla de uno solo o lo recomienda, o el agente ofrece algo sobre UN plan.
     *
     * Una respuesta que presenta VARIOS planes (la lista del modelo o la lista fija) no deja ninguno en foco: la
     * regla general ({@see self::agentAsked()}) dejaría el último tratado, que tras una lista es solo el último que se
     * nombró, y un «sí», un «ese» o un «no gracias» sueltos lo elegían o lo rechazaban. Queda la lista como lo
     * pendiente, {@see self::pendingPlanId()} da null y la oferta viva, la de este turno o la que el último recurso
     * conservó, sigue viva sin plan. La pone una lista o un texto que nombra varios planes
     * ({@see ConversationMemoryService::recordSentTurn()}). Dura hasta que alguien singulariza uno: el agente en su
     * turno ({@see self::agentAsked()}, {@see self::singleOut()}) o la persona al nombrarlo
     * ({@see self::referenceResolved()}); los turnos que no nombran ninguno no la terminan.
     *
     * @param  int[]  $planIds  los planes que nombró la lista
     */
    public function severalPlansListed(array $planIds, string $at): self
    {
        if (is_array($this->d['last_agent_offer'] ?? null)) {
            $this->d['last_agent_offer']['plan_id'] = null;
        }
        $this->d['pending_reference'] = ['type' => 'list', 'plan_ids' => array_values(array_map('intval', $planIds)), 'at' => $at];

        return $this;
    }

    /** ¿Sigue en pie una lista de varios planes ({@see self::severalPlansListed()})? */
    public function hasListInFocus(): bool
    {
        return $this->listInFocus() !== null;
    }

    /** Alguien singularizó un plan entre varios: la lista, si la había, termina y ese plan pasa a ser el último tratado. */
    public function singleOut(int $planId): self
    {
        $this->d['pending_reference'] = null;
        $this->d['plans_discussed'] = array_slice([...array_values(array_diff($this->plansDiscussed(), [$planId])), $planId], -self::MAX_ITEMS);

        return $this;
    }

    /** @return array<string,mixed>|null la lista de varios planes que sigue en pie, si la hay */
    private function listInFocus(): ?array
    {
        $ref = $this->d['pending_reference'] ?? null;

        return is_array($ref) && ($ref['type'] ?? null) === 'list' ? $ref : null;
    }

    public function userAsked(?string $question, string $at, int $messageId): self
    {
        $this->d['last_user_question'] = $question === null ? null
            : ['source' => 'lead_verbatim', 'text' => $question, 'at' => $at, 'message_id' => $messageId];

        return $this;
    }

    /** @param array<string,mixed>|null $resolution */
    public function referenceResolved(?array $resolution): self
    {
        $this->d['last_reference_resolution'] = $resolution;
        // Con la lista en pie el resolutor solo da un plan que la persona señaló (por su nombre o por su orden): si no
        // lo rechaza, lo singulariza.
        $planId = $resolution['plan_id'] ?? null;
        if ($this->listInFocus() !== null && is_int($planId) && ($resolution['type'] ?? null) !== ReferenceResolver::DECLINE_OFFER) {
            $this->singleOut($planId);
        }

        return $this;
    }

    public function touch(string $at): self
    {
        $this->d['updated_at'] = $at;

        return $this;
    }

    /** @param array<string,mixed> $row */
    private function push(string $list, array $row): self
    {
        $this->d[$list][] = $row;
        $this->d[$list] = array_slice($this->d[$list], -self::MAX_ITEMS);

        return $this;
    }
}
