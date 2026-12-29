-- DB02-D: characterize actual PostgreSQL types and current legacy time semantics.
-- The future DB01 timestamptz policy is not installed by these probes.
BEGIN;
SET LOCAL TIME ZONE 'UTC';
DO $probe$
BEGIN
  IF (SELECT data_type FROM information_schema.columns WHERE table_schema='public' AND table_name='reservations' AND column_name='check_in') <> 'date' THEN
    RAISE EXCEPTION 'reservation check_in is not date';
  END IF;
  IF (SELECT data_type FROM information_schema.columns WHERE table_schema='public' AND table_name='reservation_intents' AND column_name='expires_at') <> 'timestamp without time zone' THEN
    RAISE EXCEPTION 'unexpected legacy expires_at timestamp type';
  END IF;
  IF (SELECT data_type FROM information_schema.columns WHERE table_schema='public' AND table_name='payments' AND column_name='meta') <> 'json' THEN
    RAISE EXCEPTION 'unexpected legacy payment metadata type';
  END IF;
  IF NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema='public' AND table_name='payments' AND column_name='amount' AND data_type='numeric' AND numeric_precision=10 AND numeric_scale=2) THEN
    RAISE EXCEPTION 'unexpected payment amount precision';
  END IF;
  RAISE NOTICE 'PASS D01: date, legacy timestamp, json and numeric(10,2) catalog types';
  IF (0.10::numeric(10,2) + 0.20::numeric(10,2)) <> 0.30::numeric OR 99999999.99::numeric(10,2) <> 99999999.99 THEN
    RAISE EXCEPTION 'decimal arithmetic mismatch';
  END IF;
  BEGIN
    PERFORM 100000000.00::numeric(10,2);
    RAISE EXCEPTION 'numeric overflow accepted';
  EXCEPTION WHEN numeric_value_out_of_range THEN
    RAISE NOTICE 'PASS D02: exact decimal arithmetic and overflow 22003';
  END;
  IF (DATE '2027-01-02' - DATE '2026-12-31') <> 2 THEN
    RAISE EXCEPTION 'date arithmetic mismatch';
  END IF;
  RAISE NOTICE 'PASS D03: calendar date subtraction across year';
END
$probe$;
CREATE TEMP TABLE db02_time_probe (calendar_date date, legacy_timestamp timestamp without time zone, instant timestamp with time zone) ON COMMIT DROP;
INSERT INTO db02_time_probe VALUES ('2026-12-28','2026-12-28 00:15:00','2026-12-28 00:15:00+00');
SET LOCAL TIME ZONE 'Africa/Addis_Ababa';
DO $probe$
BEGIN
  IF NOT EXISTS (SELECT 1 FROM db02_time_probe WHERE calendar_date=DATE '2026-12-28' AND legacy_timestamp=TIMESTAMP '2026-12-28 00:15:00' AND instant::timestamp=TIMESTAMP '2026-12-28 03:15:00' AND instant=TIMESTAMPTZ '2026-12-28 00:15:00+00') THEN
    RAISE EXCEPTION 'legacy wall-clock / instant characterization mismatch';
  END IF;
  RAISE NOTICE 'PASS D04: calendar date and legacy wall clock unchanged; timestamptz instant shifts display by +03';
END
$probe$;
ROLLBACK;
