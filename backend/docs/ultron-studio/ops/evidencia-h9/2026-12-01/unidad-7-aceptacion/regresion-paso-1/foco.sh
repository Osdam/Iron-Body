export LC_ALL=C
lq() { ( cd /tmp && sudo -u postgres env PGOPTIONS='-c default_transaction_read_only=on -c statement_timeout=20000' psql -X -Atq -d ironbody -c "$1" 2>&1 | head -8 ); }
echo "── $(date -u '+%H:%M:%S') UTC · solo lectura · foco de la conversación #991 tras el turno"
echo "pending_reference: $(lq "select coalesce(memory::jsonb->'pending_reference', 'null'::jsonb)::text from marketing_conversations where id = 991")"
echo "last_agent_offer: $(lq "select coalesce(jsonb_build_object('kind', memory::jsonb->'last_agent_offer'->'kind', 'plan_id', memory::jsonb->'last_agent_offer'->'plan_id'), 'null'::jsonb)::text from marketing_conversations where id = 991")"
echo "pending_confirmation: $(lq "select coalesce(jsonb_build_object('kind', memory::jsonb->'pending_confirmation'->'kind'), 'null'::jsonb)::text from marketing_conversations where id = 991")"
echo "last_recommendation: $(lq "select coalesce(memory::jsonb->'last_recommendation', 'null'::jsonb)::text from marketing_conversations where id = 991")"
echo "commercial_commitment: $(lq "select coalesce(memory::jsonb->'commercial_commitment', 'null'::jsonb)::text from marketing_conversations where id = 991")"
echo "diario del turno (acción 9244): plan_id $(lq "select coalesce(metadata::jsonb->'commercial_delivery_context'->>'plan_id', 'null') from marketing_ai_actions where id = 9244") · resolución $(lq "select coalesce((metadata::jsonb->'commercial_delivery_context'->'resolution')::text, 'null') from marketing_ai_actions where id = 9244" | cut -c1-160)"
echo "propuesta del modelo: recommended_plan_id $(lq "select coalesce(metadata::jsonb->>'recommended_plan_id', metadata::jsonb->'proposal'->>'recommended_plan_id', 'null') from marketing_ai_actions where id = 9244")"
echo "hechos entregados: $(lq "select coalesce((memory::jsonb->'facts_delivered')::text, '[]') from marketing_conversations where id = 991" | cut -c1-200)"
echo "horario del CRM (elemento 20 de la base de conocimiento): $(lq "select left(content, 60) || ' · activo ' || is_active from marketing_knowledge_items where id = 20")"
