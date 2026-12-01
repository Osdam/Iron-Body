ironbody-2026-10-25_03-15-54.dump: OK
--
-- PostgreSQL database dump
--

\restrict kQyWhDv2hmkBZV4zl7Asprc4hoUfkLJeofwA5qBYbmHgAJcvVW7Mhfa9voa2We3

-- Dumped from database version 14.24 (Ubuntu 14.24-0ubuntu0.22.04.1)
-- Dumped by pg_dump version 14.24 (Ubuntu 14.24-0ubuntu0.22.04.1)

SET statement_timeout = 0;
SET lock_timeout = 0;
SET idle_in_transaction_session_timeout = 0;
SET client_encoding = 'UTF8';
SET standard_conforming_strings = on;
SELECT pg_catalog.set_config('search_path', '', false);
SET check_function_bodies = false;
SET xmloption = content;
SET client_min_messages = warning;
SET row_security = off;

--
-- Data for Name: plans; Type: TABLE DATA; Schema: public; Owner: iron
--

COPY public.plans (id, name, price, duration_days, benefits, access_classes, reservations_limit, access_locations, restrictions, active, created_at, updated_at, original_price, is_recommended, badge, sort_order, features, tier, tax_rate_id, price_includes_tax, unspsc_code, pricing_mode, billing_enabled, sellable, access_mode, entry_credits, access_days, access_windows, visible_in_app) FROM stdin;
2	Plan Semana	45000.00	7	"Acceso ilimitado al gimnasio", "Zona de pesas y maquinaria"	f	\N	\N	\N	t	2026-06-11 16:32:48	2026-10-07 23:05:10	\N	f	\N	1	{"iron_ia":false,"workouts":true,"custom_routines":false,"ranking":false,"classes":false,"progress":true,"nutrition":false}	lite	4	t	\N	legacy_inclusive	t	t	unlimited	\N	\N	\N	t
24	PLAN SEPTIEMBRE	1.00	2	Acceso al gimnasio durante la vigencia del plan	t	\N	\N	\N	t	2026-09-16 13:04:48	2026-10-07 23:57:21	\N	f	\N	0	{"iron_ia":true,"workouts":true,"custom_routines":true,"ranking":true,"classes":true,"progress":true,"nutrition":true}	lite	4	t	\N	legacy_inclusive	t	f	unlimited	\N	\N	\N	t
20	Comisión de personalizados	50000.00	30	["Acceso al gimnasio durante la vigencia del plan","Plan heredado del sistema anterior"]	t	\N	\N	\N	t	2026-09-01 04:56:25	2026-10-09 13:53:50	\N	f	\N	106	{"iron_ia":false,"workouts":true,"custom_routines":false,"ranking":false,"classes":false,"progress":true,"nutrition":false}	lite	4	t	\N	legacy_inclusive	t	f	unlimited	\N	\N	\N	t
25	PLAN DÍA	10000.00	1	Acceso al gimnasio durante la vigencia del plan	t	\N	\N	\N	t	2026-10-02 20:47:56	2026-10-15 20:37:27	\N	f	\N	0	\N	lite	4	t	\N	legacy_inclusive	t	t	entries	1	\N	\N	t
26	PLAN 8 DE OCTUBRE	1.00	32	Acceso al gimnasio durante la vigencia del plan, Acceso a rutinas asignadas en la app móvil	t	\N	\N	\N	f	2026-10-06 21:28:32	2026-10-15 20:37:30	\N	f	\N	0	\N	lite	4	t	\N	legacy_inclusive	t	t	unlimited	\N	\N	\N	t
27	PLAN 12 DÍAS	1.00	12	Acceso al gimnasio durante la vigencia del plan, Acceso a rutinas asignadas en la app móvil	t	\N	\N	\N	f	2026-10-07 16:09:17	2026-10-15 20:37:35	\N	f	\N	0	\N	lite	4	t	\N	legacy_inclusive	t	t	entries	12	\N	\N	t
31	App Review Premium (pruebas)	0.00	365	\N	t	\N	\N	\N	t	2026-10-20 17:10:59	2026-10-20 17:10:59	\N	f	\N	999	{"iron_ia":true,"workouts":true,"custom_routines":true,"ranking":true,"classes":true,"progress":true,"nutrition":true}	premium	\N	t	\N	legacy_inclusive	f	f	unlimited	\N	\N	\N	f
19	EVOLUCION IRONBODY X20	220000.00	20	["Acceso al gimnasio durante la vigencia del plan","Plan heredado del sistema anterior"]	t	\N	\N	\N	f	2026-09-01 04:56:25	2026-09-23 02:11:18	\N	f	\N	105	{"iron_ia":false,"workouts":true,"custom_routines":false,"ranking":false,"classes":false,"progress":true,"nutrition":false}	lite	4	t	\N	legacy_inclusive	t	t	unlimited	\N	\N	\N	t
17	MERRY CRHYSTMAS	0.00	30	["Acceso al gimnasio durante la vigencia del plan","Plan heredado del sistema anterior"]	t	\N	\N	\N	f	2026-09-01 04:56:25	2026-09-23 02:11:30	\N	f	\N	103	\N	lite	4	t	\N	legacy_inclusive	t	f	unlimited	\N	\N	\N	t
7	Anualidad	624000.00	365	["Acceso al gimnasio durante la vigencia del plan","Rutinas personalizadas","Seguimiento cada dos meses","Acceso avanzado a la app","Rutinas personalizadas en la app","IRON IA por texto, imagen y audio limitada","IRON IA coach para entrenamiento y nutrición","IRON IA para progreso y racha","Registro avanzado de nutrición","Historial parcial de evaluaciones","Acceso a eventos"]	t	\N	\N	\N	f	2026-06-11 16:32:48	2026-10-07 20:08:05	960000.00	f	\N	6	{"iron_ia":true,"workouts":true,"custom_routines":true,"ranking":true,"classes":true,"progress":true,"nutrition":true}	pro	4	t	\N	legacy_inclusive	t	t	unlimited	\N	\N	\N	t
4	Plan Mensual	80000.00	30	["Acceso ilimitado al gimnasio","Zona de pesas y maquinaria","Asesoría semi personalizada con entrenador de planta","Seguimiento en ejecución de ejercicios","Valoración inicial","Acceso básico completo a la app","Perfil de usuario","Visualización de plan activo","Historial de pagos y documentos","Rutinas generales básicas","Registro básico de IMC, peso y racha","Acceso a reels, stories y eventos generales","IRON IA limitada"]	t	\N	\N	\N	t	2026-06-11 16:32:48	2026-10-07 21:18:24	\N	f	\N	3	{"iron_ia":true,"workouts":true,"custom_routines":true,"ranking":true,"classes":true,"progress":true,"nutrition":true}	lite	4	t	\N	legacy_inclusive	t	t	unlimited	\N	\N	\N	t
3	Plan Valera	65000.00	30	["Acceso ilimitado al gimnasio","Zona de pesas y maquinaria","Asesoría semi personalizada con entrenador de planta","Seguimiento en ejecución de ejercicios","Valoración inicial","Acceso básico completo a la app","Perfil de usuario","Visualización de plan activo","Historial de pagos y documentos","Rutinas generales básicas","Registro básico de IMC, peso y racha","Acceso a reels, stories y eventos generales","IRON IA limitada"]	f	\N	\N	\N	t	2026-06-11 16:32:48	2026-10-15 00:29:30	\N	f	\N	2	{"iron_ia":false,"workouts":true,"custom_routines":true,"ranking":true,"classes":false,"progress":true,"nutrition":false}	lite	4	t	\N	legacy_inclusive	t	t	entries	15	\N	\N	t
28	PLAN 15 DIAS 22 DE SEPTIEMBRE	1.00	15	Acceso al gimnasio durante la vigencia del plan, Acceso a rutinas asignadas en la app móvil	t	\N	\N	\N	t	2026-10-07 16:25:26	2026-10-15 20:37:33	\N	f	\N	0	\N	lite	4	t	\N	legacy_inclusive	t	t	unlimited	\N	\N	\N	t
11	Evolution	1770000.00	365	["Acceso total al gimnasio","Acceso completo a IRONBODY WORKOUT","Sesiones funcionales por agenda","Entrenamiento intensivo y dinámico","Rutinas guiadas por entrenadores","Seguimiento continuo durante todo el proceso","Guía nutricional para mejorar resultados","Acceso completo a la app","IRON IA completa","IRON IA por texto, voz, audio, imagen y cámara","Análisis visual en vivo","IRON IA coach completo","Rutinas personalizadas","Seguimiento digital completo","Nutrición avanzada","Historial completo de progreso"]	t	\N	\N	\N	t	2026-06-11 16:32:48	2026-10-16 17:53:58	2160000.00	f	\N	10	{"iron_ia":true,"workouts":true,"custom_routines":true,"ranking":true,"classes":true,"progress":true,"nutrition":true}	premium	4	t	\N	legacy_inclusive	t	t	unlimited	\N	\N	\N	t
16	INGRESO EMPLEADOS	1.00	360	["Acceso al gimnasio durante la vigencia del plan","Plan heredado del sistema anterior"]	t	\N	\N	\N	t	2026-09-01 04:56:25	2026-10-16 21:22:00	\N	f	\N	102	{"iron_ia":true,"workouts":true,"custom_routines":true,"ranking":true,"classes":true,"progress":true,"nutrition":true}	lite	4	t	\N	legacy_inclusive	t	f	unlimited	\N	\N	\N	t
10	Prime	950000.00	180	["Acceso total al gimnasio","Acceso completo a IRONBODY WORKOUT","Sesiones funcionales por agenda","Entrenamiento intensivo y dinámico","Rutinas guiadas por entrenadores","Seguimiento continuo durante todo el proceso","Guía nutricional para mejorar resultados","Acceso completo a la app","IRON IA completa","IRON IA por texto, voz, audio, imagen y cámara","Análisis visual en vivo","IRON IA coach completo","Rutinas personalizadas","Seguimiento digital completo","Nutrición avanzada","Historial completo de progreso"]	t	\N	\N	\N	t	2026-06-11 16:32:48	2026-09-23 02:10:39	1080000.00	f	\N	9	\N	premium	4	t	\N	legacy_inclusive	t	t	unlimited	\N	\N	\N	t
5	Trimestre	210000.00	90	["Acceso al gimnasio durante la vigencia del plan","Rutinas personalizadas","Seguimiento cada dos meses","Acceso avanzado a la app","Rutinas personalizadas en la app","IRON IA por texto, imagen y audio limitada","IRON IA coach para entrenamiento y nutrición","IRON IA para progreso y racha","Registro avanzado de nutrición","Historial parcial de evaluaciones","Acceso a eventos"]	t	\N	\N	\N	t	2026-06-11 16:32:48	2026-09-23 02:10:50	240000.00	f	\N	4	{"iron_ia":true,"workouts":true,"custom_routines":true,"ranking":true,"classes":true,"progress":true,"nutrition":true}	pro	4	t	\N	legacy_inclusive	t	t	unlimited	\N	\N	\N	t
9	Pro	499000.00	90	["Acceso total al gimnasio","Acceso completo a IRONBODY WORKOUT","Sesiones funcionales por agenda","Entrenamiento intensivo y dinámico","Rutinas guiadas por entrenadores","Seguimiento continuo durante todo el proceso","Guía nutricional para mejorar resultados","Acceso completo a la app","IRON IA completa","IRON IA por texto, voz, audio, imagen y cámara","Análisis visual en vivo","IRON IA coach completo","Rutinas personalizadas","Seguimiento digital completo","Nutrición avanzada","Historial completo de progreso"]	t	\N	\N	\N	t	2026-06-11 16:32:48	2026-09-23 02:10:42	540000.00	f	\N	8	\N	premium	4	t	\N	legacy_inclusive	t	t	unlimited	\N	\N	\N	t
6	Semestre	390000.00	180	["Acceso al gimnasio durante la vigencia del plan","Rutinas personalizadas","Seguimiento cada dos meses","Acceso avanzado a la app","Rutinas personalizadas en la app","IRON IA por texto, imagen y audio limitada","IRON IA coach para entrenamiento y nutrición","IRON IA para progreso y racha","Registro avanzado de nutrición","Historial parcial de evaluaciones","Acceso a eventos"]	t	\N	\N	\N	t	2026-06-11 16:32:48	2026-09-23 02:10:45	480000.00	f	\N	5	{"iron_ia":true,"workouts":true,"custom_routines":true,"ranking":true,"classes":true,"progress":true,"nutrition":true}	pro	4	t	\N	legacy_inclusive	t	t	unlimited	\N	\N	\N	t
15	TOTAL ACCESS ESPECIAL	0.00	30	["Acceso al gimnasio durante la vigencia del plan","Plan heredado del sistema anterior"]	t	\N	\N	\N	f	2026-09-01 04:56:25	2026-09-23 02:11:45	\N	f	\N	101	\N	lite	4	t	\N	legacy_inclusive	t	f	unlimited	\N	\N	\N	t
14	PROMO X4	75000.00	30	["Acceso al gimnasio durante la vigencia del plan","Plan heredado del sistema anterior"]	t	\N	\N	\N	t	2026-09-01 04:56:25	2026-10-07 14:16:32	\N	f	\N	100	\N	lite	4	t	\N	legacy_inclusive	t	t	unlimited	\N	\N	\N	t
1	mensual	80000.00	30	Acceso al gimnasio durante la vigencia del plan, Reserva de clases grupales disponibles, Acceso a rutinas asignadas en la app móvil	t	\N	\N	\N	f	2026-06-09 02:27:47	2026-09-23 02:10:52	\N	f	\N	0	{"iron_ia":true,"workouts":true,"custom_routines":true,"ranking":true,"classes":true,"progress":true,"nutrition":true}	lite	4	t	\N	legacy_inclusive	t	t	unlimited	\N	\N	\N	t
8	Élite	180000.00	30	["Acceso total al gimnasio","Acceso completo a IRONBODY WORKOUT","Sesiones funcionales por agenda","Entrenamiento intensivo y dinámico","Rutinas guiadas por entrenadores","Seguimiento continuo durante todo el proceso","Guía nutricional para mejorar resultados","Acceso completo a la app","IRON IA completa","IRON IA por texto, voz, audio, imagen y cámara","Análisis visual en vivo","IRON IA coach completo","Rutinas personalizadas","Seguimiento digital completo","Nutrición avanzada","Historial completo de progreso"]	t	\N	\N	\N	t	2026-06-11 16:32:48	2026-10-08 23:20:43	270000.00	f	\N	7	{"iron_ia":true,"workouts":true,"custom_routines":true,"ranking":true,"classes":true,"progress":true,"nutrition":true}	premium	4	t	\N	legacy_inclusive	t	t	unlimited	\N	\N	\N	t
29	PLAN 21 DIAS DIANA	1.00	21	Acceso al gimnasio durante la vigencia del plan, Acceso a rutinas asignadas en la app móvil	t	\N	\N	\N	t	2026-10-07 16:50:52	2026-10-15 20:37:32	\N	f	\N	0	\N	lite	4	t	\N	legacy_inclusive	t	t	unlimited	\N	\N	\N	t
\.


--
-- PostgreSQL database dump complete
--

\unrestrict kQyWhDv2hmkBZV4zl7Asprc4hoUfkLJeofwA5qBYbmHgAJcvVW7Mhfa9voa2We3

