-- R02 live Neon catalog reconstruction; qualification only, not a Laravel migration.
BEGIN;
CREATE EXTENSION IF NOT EXISTS btree_gist;
CREATE SCHEMA db00_r02;
SET LOCAL search_path=db00_r02,public;
CREATE TABLE db00_r02.financial_recovery (capture_id bigint NOT NULL, created_at timestamp with time zone DEFAULT now() NOT NULL, next_attempt_at timestamp with time zone DEFAULT now() NOT NULL, attempts integer DEFAULT 0 NOT NULL);

CREATE TABLE db00_r02.hotels (id bigint NOT NULL);

CREATE TABLE db00_r02.maintenance_blocks (id bigint NOT NULL, hotel_id bigint NOT NULL, room_id bigint NOT NULL, starts_on date NOT NULL, ends_on date NOT NULL, active boolean NOT NULL, allocation_id bigint);

CREATE TABLE db00_r02.payment_attempts (id bigint NOT NULL, hotel_id bigint NOT NULL, reservation_id bigint NOT NULL, provider text NOT NULL, provider_reference text NOT NULL, requested_minor bigint NOT NULL, currency text NOT NULL, initiation_state text NOT NULL);

CREATE TABLE db00_r02.payment_captures (id bigint NOT NULL, payment_attempt_id bigint NOT NULL, hotel_id bigint NOT NULL, reservation_id bigint NOT NULL, provider text NOT NULL, provider_capture_reference text NOT NULL, amount_minor bigint NOT NULL, currency text NOT NULL, captured_at timestamp with time zone NOT NULL, accepted_at timestamp with time zone, accepted_reservation_id bigint GENERATED ALWAYS AS (
CASE
    WHEN (accepted_at IS NOT NULL) THEN reservation_id
    ELSE NULL::bigint
END) STORED);

CREATE TABLE db00_r02.provider_refund_observations (id bigint NOT NULL, capture_id bigint NOT NULL, provider text NOT NULL, provider_refund_reference text NOT NULL, amount_minor bigint NOT NULL, currency text NOT NULL, observed_at timestamp with time zone DEFAULT now() NOT NULL);

CREATE TABLE db00_r02.refunds (id bigint NOT NULL, capture_id bigint NOT NULL, currency text NOT NULL, amount_minor bigint NOT NULL, operation_key text NOT NULL, state text NOT NULL, outcome_reference text, resolved_at timestamp with time zone, provider text NOT NULL);

CREATE TABLE db00_r02.reservations (id bigint NOT NULL, hotel_id bigint NOT NULL, room_id bigint NOT NULL, check_in date NOT NULL, check_out date NOT NULL, status text NOT NULL, hold_expires_at timestamp with time zone, total_minor bigint NOT NULL, currency text NOT NULL, allocation_id bigint, accepted_capture_id bigint);

CREATE TABLE db00_r02.room_allocations (id bigint NOT NULL, hotel_id bigint NOT NULL, room_id bigint NOT NULL, starts_on date NOT NULL, ends_on date NOT NULL, reservation_id bigint, maintenance_id bigint);

CREATE TABLE db00_r02.rooms (id bigint NOT NULL, hotel_id bigint NOT NULL);

ALTER TABLE db00_r02.payment_captures ADD CONSTRAINT capture_provider_pair UNIQUE (id, provider);

ALTER TABLE db00_r02.financial_recovery ADD CONSTRAINT financial_recovery_attempts_check CHECK (attempts >= 0);

ALTER TABLE db00_r02.financial_recovery ADD CONSTRAINT financial_recovery_pkey PRIMARY KEY (capture_id);

ALTER TABLE db00_r02.hotels ADD CONSTRAINT hotels_pkey PRIMARY KEY (id);

ALTER TABLE db00_r02.maintenance_blocks ADD CONSTRAINT maintenance_blocks_allocation_id_key UNIQUE (allocation_id);

ALTER TABLE db00_r02.maintenance_blocks ADD CONSTRAINT maintenance_blocks_check CHECK (ends_on > starts_on);

ALTER TABLE db00_r02.maintenance_blocks ADD CONSTRAINT maintenance_blocks_check1 CHECK (active = (allocation_id IS NOT NULL));

ALTER TABLE db00_r02.maintenance_blocks ADD CONSTRAINT maintenance_blocks_id_hotel_id_room_id_starts_on_ends_on_al_key UNIQUE (id, hotel_id, room_id, starts_on, ends_on, allocation_id);

ALTER TABLE db00_r02.maintenance_blocks ADD CONSTRAINT maintenance_blocks_pkey PRIMARY KEY (id);

ALTER TABLE db00_r02.payment_attempts ADD CONSTRAINT payment_attempts_currency_check CHECK (currency ~ '^[A-Z]{3}$'::text);

ALTER TABLE db00_r02.payment_attempts ADD CONSTRAINT payment_attempts_id_hotel_id_reservation_id_provider_key UNIQUE (id, hotel_id, reservation_id, provider);

ALTER TABLE db00_r02.payment_attempts ADD CONSTRAINT payment_attempts_initiation_state_check CHECK (initiation_state = ANY (ARRAY['initiated'::text, 'pending'::text, 'unknown'::text, 'failed'::text]));

ALTER TABLE db00_r02.payment_attempts ADD CONSTRAINT payment_attempts_pkey PRIMARY KEY (id);

ALTER TABLE db00_r02.payment_attempts ADD CONSTRAINT payment_attempts_provider_check CHECK (provider = ANY (ARRAY['chapa'::text, 'cash'::text, 'bank_transfer'::text]));

ALTER TABLE db00_r02.payment_attempts ADD CONSTRAINT payment_attempts_provider_provider_reference_key UNIQUE (provider, provider_reference);

ALTER TABLE db00_r02.payment_attempts ADD CONSTRAINT payment_attempts_requested_minor_check CHECK (requested_minor > 0);

ALTER TABLE db00_r02.payment_captures ADD CONSTRAINT payment_captures_amount_minor_check CHECK (amount_minor > 0);

ALTER TABLE db00_r02.payment_captures ADD CONSTRAINT payment_captures_currency_check CHECK (currency ~ '^[A-Z]{3}$'::text);

ALTER TABLE db00_r02.payment_captures ADD CONSTRAINT payment_captures_id_accepted_reservation_id_key UNIQUE (id, accepted_reservation_id);

ALTER TABLE db00_r02.payment_captures ADD CONSTRAINT payment_captures_id_currency_key UNIQUE (id, currency);

ALTER TABLE db00_r02.payment_captures ADD CONSTRAINT payment_captures_pkey PRIMARY KEY (id);

ALTER TABLE db00_r02.payment_captures ADD CONSTRAINT payment_captures_provider_provider_capture_reference_key UNIQUE (provider, provider_capture_reference);

ALTER TABLE db00_r02.provider_refund_observations ADD CONSTRAINT provider_refund_observations_amount_minor_check CHECK (amount_minor > 0);

ALTER TABLE db00_r02.provider_refund_observations ADD CONSTRAINT provider_refund_observations_pkey PRIMARY KEY (id);

ALTER TABLE db00_r02.provider_refund_observations ADD CONSTRAINT provider_refund_observations_provider_provider_refund_refer_key UNIQUE (provider, provider_refund_reference);

ALTER TABLE db00_r02.provider_refund_observations ADD CONSTRAINT provider_refund_observations_provider_refund_reference_check CHECK (length(btrim(provider_refund_reference)) > 0);

ALTER TABLE db00_r02.refunds ADD CONSTRAINT refunds_amount_minor_check CHECK (amount_minor > 0);

ALTER TABLE db00_r02.refunds ADD CONSTRAINT refunds_check CHECK ((outcome_reference IS NULL) = (resolved_at IS NULL));

ALTER TABLE db00_r02.refunds ADD CONSTRAINT refunds_check1 CHECK ((state = ANY (ARRAY['succeeded'::text, 'failed'::text])) = (outcome_reference IS NOT NULL));

ALTER TABLE db00_r02.refunds ADD CONSTRAINT refunds_operation_key_key UNIQUE (operation_key);

ALTER TABLE db00_r02.refunds ADD CONSTRAINT refunds_pkey PRIMARY KEY (id);

ALTER TABLE db00_r02.refunds ADD CONSTRAINT refunds_state_check CHECK (state = ANY (ARRAY['requested'::text, 'submitting'::text, 'unknown'::text, 'succeeded'::text, 'failed'::text]));

ALTER TABLE db00_r02.reservations ADD CONSTRAINT reservations_accepted_capture_id_key UNIQUE (accepted_capture_id);

ALTER TABLE db00_r02.reservations ADD CONSTRAINT reservations_allocation_id_key UNIQUE (allocation_id);

ALTER TABLE db00_r02.reservations ADD CONSTRAINT reservations_check CHECK (check_out > check_in);

ALTER TABLE db00_r02.reservations ADD CONSTRAINT reservations_check1 CHECK (status <> 'held'::text OR hold_expires_at IS NOT NULL);

ALTER TABLE db00_r02.reservations ADD CONSTRAINT reservations_check2 CHECK ((allocation_id IS NOT NULL) = (status = ANY (ARRAY['held'::text, 'confirmed'::text, 'checked_in'::text])));

ALTER TABLE db00_r02.reservations ADD CONSTRAINT reservations_check3 CHECK (status = 'cancelled'::text OR (accepted_capture_id IS NOT NULL) = (status = ANY (ARRAY['confirmed'::text, 'checked_in'::text, 'checked_out'::text, 'no_show'::text])));

ALTER TABLE db00_r02.reservations ADD CONSTRAINT reservations_currency_check CHECK (currency ~ '^[A-Z]{3}$'::text);

ALTER TABLE db00_r02.reservations ADD CONSTRAINT reservations_hotel_id_id_key UNIQUE (hotel_id, id);

ALTER TABLE db00_r02.reservations ADD CONSTRAINT reservations_id_accepted_capture_id_key UNIQUE (id, accepted_capture_id);

ALTER TABLE db00_r02.reservations ADD CONSTRAINT reservations_id_hotel_id_room_id_check_in_check_out_allocat_key UNIQUE (id, hotel_id, room_id, check_in, check_out, allocation_id);

ALTER TABLE db00_r02.reservations ADD CONSTRAINT reservations_id_total_minor_currency_key UNIQUE (id, total_minor, currency);

ALTER TABLE db00_r02.reservations ADD CONSTRAINT reservations_pkey PRIMARY KEY (id);

ALTER TABLE db00_r02.reservations ADD CONSTRAINT reservations_status_check CHECK (status = ANY (ARRAY['held'::text, 'confirmed'::text, 'checked_in'::text, 'checked_out'::text, 'expired'::text, 'cancelled'::text, 'no_show'::text]));

ALTER TABLE db00_r02.reservations ADD CONSTRAINT reservations_total_minor_check CHECK (total_minor > 0);

ALTER TABLE db00_r02.room_allocations ADD CONSTRAINT room_allocations_check CHECK (ends_on > starts_on);

ALTER TABLE db00_r02.room_allocations ADD CONSTRAINT room_allocations_check1 CHECK (num_nonnulls(reservation_id, maintenance_id) = 1);

ALTER TABLE db00_r02.room_allocations ADD CONSTRAINT room_allocations_id_maintenance_id_key UNIQUE (id, maintenance_id);

ALTER TABLE db00_r02.room_allocations ADD CONSTRAINT room_allocations_id_reservation_id_key UNIQUE (id, reservation_id);

ALTER TABLE db00_r02.room_allocations ADD CONSTRAINT room_allocations_maintenance_id_key UNIQUE (maintenance_id);

ALTER TABLE db00_r02.room_allocations ADD CONSTRAINT room_allocations_pkey PRIMARY KEY (id);

ALTER TABLE db00_r02.room_allocations ADD CONSTRAINT room_allocations_reservation_id_key UNIQUE (reservation_id);

ALTER TABLE db00_r02.room_allocations ADD CONSTRAINT room_allocations_room_id_daterange_excl EXCLUDE USING gist (room_id WITH =, daterange(starts_on, ends_on, '[)'::text) WITH &&);

ALTER TABLE db00_r02.rooms ADD CONSTRAINT rooms_hotel_id_id_key UNIQUE (hotel_id, id);

ALTER TABLE db00_r02.rooms ADD CONSTRAINT rooms_pkey PRIMARY KEY (id);

ALTER TABLE db00_r02.financial_recovery ADD CONSTRAINT financial_recovery_capture_id_fkey FOREIGN KEY (capture_id) REFERENCES db00_r02.payment_captures(id);

ALTER TABLE db00_r02.maintenance_blocks ADD CONSTRAINT maintenance_allocation_fk FOREIGN KEY (allocation_id, id) REFERENCES db00_r02.room_allocations(id, maintenance_id) DEFERRABLE INITIALLY DEFERRED;

ALTER TABLE db00_r02.maintenance_blocks ADD CONSTRAINT maintenance_blocks_hotel_id_room_id_fkey FOREIGN KEY (hotel_id, room_id) REFERENCES db00_r02.rooms(hotel_id, id);

ALTER TABLE db00_r02.payment_attempts ADD CONSTRAINT payment_attempts_hotel_id_reservation_id_fkey FOREIGN KEY (hotel_id, reservation_id) REFERENCES db00_r02.reservations(hotel_id, id);

ALTER TABLE db00_r02.payment_captures ADD CONSTRAINT payment_captures_accepted_reservation_id_amount_minor_curr_fkey FOREIGN KEY (accepted_reservation_id, amount_minor, currency) REFERENCES db00_r02.reservations(id, total_minor, currency) DEFERRABLE INITIALLY DEFERRED;

ALTER TABLE db00_r02.payment_captures ADD CONSTRAINT payment_captures_accepted_reservation_id_id_fkey FOREIGN KEY (accepted_reservation_id, id) REFERENCES db00_r02.reservations(id, accepted_capture_id) DEFERRABLE INITIALLY DEFERRED;

ALTER TABLE db00_r02.payment_captures ADD CONSTRAINT payment_captures_payment_attempt_id_hotel_id_reservation_i_fkey FOREIGN KEY (payment_attempt_id, hotel_id, reservation_id, provider) REFERENCES db00_r02.payment_attempts(id, hotel_id, reservation_id, provider);

ALTER TABLE db00_r02.provider_refund_observations ADD CONSTRAINT provider_refund_observations_capture_id_currency_fkey FOREIGN KEY (capture_id, currency) REFERENCES db00_r02.payment_captures(id, currency);

ALTER TABLE db00_r02.provider_refund_observations ADD CONSTRAINT provider_refund_observations_capture_id_provider_fkey FOREIGN KEY (capture_id, provider) REFERENCES db00_r02.payment_captures(id, provider);

ALTER TABLE db00_r02.refunds ADD CONSTRAINT refund_provider_fk FOREIGN KEY (capture_id, provider) REFERENCES db00_r02.payment_captures(id, provider);

ALTER TABLE db00_r02.refunds ADD CONSTRAINT refunds_capture_id_currency_fkey FOREIGN KEY (capture_id, currency) REFERENCES db00_r02.payment_captures(id, currency);

ALTER TABLE db00_r02.reservations ADD CONSTRAINT reservation_allocation_fk FOREIGN KEY (allocation_id, id) REFERENCES db00_r02.room_allocations(id, reservation_id) DEFERRABLE INITIALLY DEFERRED;

ALTER TABLE db00_r02.reservations ADD CONSTRAINT reservation_settlement_fk FOREIGN KEY (accepted_capture_id, id) REFERENCES db00_r02.payment_captures(id, accepted_reservation_id) DEFERRABLE INITIALLY DEFERRED;

ALTER TABLE db00_r02.reservations ADD CONSTRAINT reservations_hotel_id_room_id_fkey FOREIGN KEY (hotel_id, room_id) REFERENCES db00_r02.rooms(hotel_id, id);

ALTER TABLE db00_r02.room_allocations ADD CONSTRAINT room_allocations_hotel_id_room_id_fkey FOREIGN KEY (hotel_id, room_id) REFERENCES db00_r02.rooms(hotel_id, id);

ALTER TABLE db00_r02.room_allocations ADD CONSTRAINT room_allocations_maintenance_id_hotel_id_room_id_starts_on_fkey FOREIGN KEY (maintenance_id, hotel_id, room_id, starts_on, ends_on, id) REFERENCES db00_r02.maintenance_blocks(id, hotel_id, room_id, starts_on, ends_on, allocation_id) DEFERRABLE INITIALLY DEFERRED;

ALTER TABLE db00_r02.room_allocations ADD CONSTRAINT room_allocations_reservation_id_hotel_id_room_id_starts_on_fkey FOREIGN KEY (reservation_id, hotel_id, room_id, starts_on, ends_on, id) REFERENCES db00_r02.reservations(id, hotel_id, room_id, check_in, check_out, allocation_id) DEFERRABLE INITIALLY DEFERRED;

ALTER TABLE db00_r02.rooms ADD CONSTRAINT rooms_hotel_id_fkey FOREIGN KEY (hotel_id) REFERENCES db00_r02.hotels(id);

CREATE INDEX payment_captures_payment_attempt_id_idx ON db00_r02.payment_captures USING btree (payment_attempt_id);

CREATE UNIQUE INDEX payment_captures_reservation_id_idx ON db00_r02.payment_captures USING btree (reservation_id) WHERE (accepted_at IS NOT NULL);

CREATE UNIQUE INDEX refund_provider_reference_unique ON db00_r02.refunds USING btree (provider, outcome_reference) WHERE (state = 'succeeded'::text);

CREATE INDEX refunds_capture_id_idx ON db00_r02.refunds USING btree (capture_id);

CREATE UNIQUE INDEX reservations_room_id_idx ON db00_r02.reservations USING btree (room_id) WHERE (status = 'checked_in'::text);

CREATE VIEW db00_r02.unaccepted_capture_balances AS  SELECT c.id AS capture_id,
    c.reservation_id,
    c.amount_minor,
    c.currency,
    c.amount_minor::numeric - COALESCE(sum(r.amount_minor) FILTER (WHERE r.state = 'succeeded'::text), 0::numeric) AS outstanding_minor
   FROM db00_r02.payment_captures c
     LEFT JOIN db00_r02.refunds r ON r.capture_id = c.id
  WHERE c.accepted_at IS NULL
  GROUP BY c.id;;

CREATE VIEW db00_r02.unreconciled_refund_observations AS  SELECT o.id,
    o.capture_id,
    o.provider,
    o.provider_refund_reference,
    o.amount_minor,
    o.currency,
    o.observed_at,
    c.reservation_id,
    r.status AS booking_status
   FROM db00_r02.provider_refund_observations o
     JOIN db00_r02.payment_captures c ON c.id = o.capture_id
     JOIN db00_r02.reservations r ON r.id = c.reservation_id
  WHERE NOT (EXISTS ( SELECT 1
           FROM db00_r02.refunds f
          WHERE f.capture_id = o.capture_id AND f.provider = o.provider AND f.outcome_reference = o.provider_refund_reference AND f.amount_minor = o.amount_minor AND f.currency = o.currency AND f.state = 'succeeded'::text));;

CREATE OR REPLACE FUNCTION db00_r02.enqueue_capture()
 RETURNS trigger
 LANGUAGE plpgsql
 SET search_path TO 'db00_r02', 'pg_catalog', 'public'
AS $function$ BEGIN INSERT INTO financial_recovery(capture_id) VALUES(NEW.id); RETURN NEW; END $function$
;

CREATE OR REPLACE FUNCTION db00_r02.forbid_observation_change()
 RETURNS trigger
 LANGUAGE plpgsql
 SET search_path TO 'db00_r02', 'pg_catalog', 'public'
AS $function$ BEGIN RAISE EXCEPTION 'provider refund observation immutable' USING ERRCODE='23514'; END $function$
;

CREATE OR REPLACE FUNCTION db00_r02.forbid_truncate()
 RETURNS trigger
 LANGUAGE plpgsql
 SET search_path TO 'db00_r02', 'pg_catalog', 'public'
AS $function$ BEGIN RAISE EXCEPTION 'financial history truncation forbidden' USING ERRCODE='23514'; END $function$
;

CREATE OR REPLACE FUNCTION db00_r02.guard_observation_lock()
 RETURNS trigger
 LANGUAGE plpgsql
 SET search_path TO 'db00_r02', 'pg_catalog', 'public'
AS $function$
DECLARE rid bigint;
BEGIN
 SELECT reservation_id INTO rid FROM payment_captures WHERE id=NEW.capture_id;
 IF NOT FOUND THEN RAISE EXCEPTION 'capture required' USING ERRCODE='23503'; END IF;
 PERFORM 1 FROM reservations WHERE id=rid FOR UPDATE;
 PERFORM 1 FROM payment_captures WHERE id=NEW.capture_id FOR UPDATE;
 RETURN NEW;
END $function$
;

CREATE OR REPLACE FUNCTION db00_r02.guard_refund_settlement()
 RETURNS trigger
 LANGUAGE plpgsql
 SET search_path TO 'db00_r02', 'pg_catalog', 'public'
AS $function$
DECLARE rid bigint; pr text; cap bigint; accepted timestamptz; st text; aid bigint; used numeric;
BEGIN
 SELECT reservation_id INTO rid FROM payment_captures WHERE id=NEW.capture_id;
 IF NOT FOUND THEN RAISE EXCEPTION 'verified capture required' USING ERRCODE='23503'; END IF;
 SELECT status,accepted_capture_id INTO st,aid FROM reservations WHERE id=rid FOR UPDATE;
 SELECT provider,amount_minor,accepted_at INTO pr,cap,accepted FROM payment_captures WHERE id=NEW.capture_id FOR UPDATE;
 IF NEW.provider IS NOT NULL AND NEW.provider<>pr THEN RAISE EXCEPTION 'refund provider mismatch' USING ERRCODE='23503'; END IF;
 NEW.provider:=pr;
 IF TG_OP='UPDATE' AND NEW.provider IS DISTINCT FROM OLD.provider THEN RAISE EXCEPTION 'refund provider immutable' USING ERRCODE='23514'; END IF;
 IF NEW.state='succeeded' AND length(btrim(NEW.outcome_reference))=0 THEN RAISE EXCEPTION 'provider refund reference required' USING ERRCODE='23514'; END IF;
 IF aid=NEW.capture_id AND st IN ('confirmed','checked_in') AND NEW.state<>'failed' THEN
   SELECT coalesce(sum(amount_minor),0) INTO used FROM refunds WHERE capture_id=NEW.capture_id AND id<>NEW.id AND state<>'failed';
   IF used+NEW.amount_minor>=cap THEN RAISE EXCEPTION 'full refund requires a non-active booking; preserve unsolicited provider evidence separately' USING ERRCODE='23514'; END IF;
 END IF;
 RETURN NEW;
END $function$
;

CREATE OR REPLACE FUNCTION db00_r02.guard_reservation_lifecycle()
 RETURNS trigger
 LANGUAGE plpgsql
 SET search_path TO 'db00_r02', 'pg_catalog', 'public'
AS $function$
DECLARE cap bigint;
BEGIN
 IF TG_OP='INSERT' THEN
   IF NEW.status<>'held' OR NEW.accepted_capture_id IS NOT NULL THEN RAISE EXCEPTION 'initial state must be held' USING ERRCODE='23514'; END IF;
   RETURN NEW;
 END IF;
 IF ROW(NEW.id,NEW.hotel_id,NEW.check_in,NEW.check_out,NEW.hold_expires_at) IS DISTINCT FROM ROW(OLD.id,OLD.hotel_id,OLD.check_in,OLD.check_out,OLD.hold_expires_at) THEN
   RAISE EXCEPTION 'booking identity/dates/expiry immutable without approved amendment' USING ERRCODE='23514';
 END IF;
 IF OLD.status<>NEW.status AND NOT (
   OLD.status='held' AND NEW.status IN ('confirmed','expired','cancelled') OR
   OLD.status='confirmed' AND NEW.status IN ('checked_in','cancelled','no_show') OR
   OLD.status='checked_in' AND NEW.status='checked_out'
 ) THEN RAISE EXCEPTION 'illegal booking transition' USING ERRCODE='23514'; END IF;
 IF OLD.accepted_capture_id IS DISTINCT FROM NEW.accepted_capture_id AND NOT (OLD.status='held' AND NEW.status='confirmed' AND OLD.accepted_capture_id IS NULL AND NEW.accepted_capture_id IS NOT NULL) THEN
   RAISE EXCEPTION 'settlement identity immutable' USING ERRCODE='23514';
 END IF;
 IF OLD.status='held' AND NEW.status='confirmed' THEN
   IF OLD.hold_expires_at<=clock_timestamp() THEN RAISE EXCEPTION 'expired hold cannot confirm' USING ERRCODE='23514'; END IF;
   SELECT id INTO cap FROM payment_captures WHERE id=NEW.accepted_capture_id AND reservation_id=NEW.id FOR UPDATE;
   IF NOT FOUND THEN RAISE EXCEPTION 'capture required before confirmation' USING ERRCODE='23503'; END IF;
   IF EXISTS(SELECT 1 FROM refunds WHERE capture_id=cap AND state<>'failed') OR EXISTS(SELECT 1 FROM provider_refund_observations WHERE capture_id=cap) THEN
     RAISE EXCEPTION 'capture subject to refund cannot settle a new booking' USING ERRCODE='23514';
   END IF;
 END IF;
 IF OLD.status='confirmed' AND NEW.status='checked_in' AND EXISTS(SELECT 1 FROM unreconciled_refund_observations WHERE reservation_id=NEW.id) THEN
   RAISE EXCEPTION 'unreconciled external refund requires resolution before check-in' USING ERRCODE='23514';
 END IF;
 RETURN NEW;
END $function$
;

CREATE OR REPLACE FUNCTION db00_r02.immutable_capture()
 RETURNS trigger
 LANGUAGE plpgsql
 SET search_path TO 'db00_r02', 'pg_catalog', 'public'
AS $function$
BEGIN
 IF TG_OP = 'DELETE' THEN RAISE EXCEPTION 'capture deletion forbidden' USING ERRCODE='23514'; END IF;
 IF ROW(NEW.id,NEW.payment_attempt_id,NEW.hotel_id,NEW.reservation_id,NEW.provider,NEW.provider_capture_reference,NEW.amount_minor,NEW.currency,NEW.captured_at)
 IS DISTINCT FROM ROW(OLD.id,OLD.payment_attempt_id,OLD.hotel_id,OLD.reservation_id,OLD.provider,OLD.provider_capture_reference,OLD.amount_minor,OLD.currency,OLD.captured_at)
 OR (OLD.accepted_at IS NOT NULL AND NEW.accepted_at IS DISTINCT FROM OLD.accepted_at)
 THEN RAISE EXCEPTION 'capture evidence/acceptance immutable' USING ERRCODE='23514'; END IF;
 RETURN NEW;
END $function$
;

CREATE OR REPLACE FUNCTION db00_r02.protect_attempt_identity()
 RETURNS trigger
 LANGUAGE plpgsql
 SET search_path TO 'db00_r02', 'pg_catalog', 'public'
AS $function$
BEGIN
 IF ROW(NEW.id,NEW.hotel_id,NEW.reservation_id,NEW.provider,NEW.provider_reference,NEW.requested_minor,NEW.currency)
 IS DISTINCT FROM ROW(OLD.id,OLD.hotel_id,OLD.reservation_id,OLD.provider,OLD.provider_reference,OLD.requested_minor,OLD.currency)
 THEN RAISE EXCEPTION 'attempt identity immutable' USING ERRCODE='23514'; END IF;
 RETURN NEW;
END $function$
;

CREATE OR REPLACE FUNCTION db00_r02.protect_quote()
 RETURNS trigger
 LANGUAGE plpgsql
 SET search_path TO 'db00_r02', 'pg_catalog', 'public'
AS $function$
BEGIN
 IF ROW(NEW.total_minor,NEW.currency) IS DISTINCT FROM ROW(OLD.total_minor,OLD.currency)
 THEN RAISE EXCEPTION 'quote amendment requires an explicit future model' USING ERRCODE='23514'; END IF;
 RETURN NEW;
END $function$
;

CREATE OR REPLACE FUNCTION db00_r02.protect_refunds()
 RETURNS trigger
 LANGUAGE plpgsql
 SET search_path TO 'db00_r02', 'pg_catalog', 'public'
AS $function$
DECLARE cap bigint; used numeric;
BEGIN
 IF TG_OP = 'DELETE' THEN RAISE EXCEPTION 'refund deletion forbidden' USING ERRCODE='23514'; END IF;
 IF TG_OP = 'UPDATE' THEN
 IF ROW(NEW.id,NEW.capture_id,NEW.currency,NEW.amount_minor,NEW.operation_key) IS DISTINCT FROM ROW(OLD.id,OLD.capture_id,OLD.currency,OLD.amount_minor,OLD.operation_key)
 OR (OLD.state IN ('succeeded','failed') AND NEW IS DISTINCT FROM OLD)
 THEN RAISE EXCEPTION 'refund evidence immutable' USING ERRCODE='23514'; END IF;
 IF OLD.state='unknown' AND NEW.state NOT IN ('unknown','succeeded','failed') OR OLD.state='submitting' AND NEW.state NOT IN ('submitting','unknown','succeeded','failed')
 THEN RAISE EXCEPTION 'refund state regression' USING ERRCODE='23514'; END IF;
 END IF;
 SELECT amount_minor INTO cap FROM payment_captures WHERE id=NEW.capture_id FOR UPDATE;
 IF NOT FOUND THEN RAISE EXCEPTION 'verified capture required' USING ERRCODE='23503'; END IF;
 SELECT coalesce(sum(amount_minor),0) INTO used FROM refunds WHERE capture_id=NEW.capture_id AND id<>NEW.id AND state<>'failed';
 IF NEW.state<>'failed' AND used+NEW.amount_minor>cap THEN RAISE EXCEPTION 'refund exceeds remaining capture capacity' USING ERRCODE='23514'; END IF;
 RETURN NEW;
END $function$
;

CREATE TRIGGER a_refund_settlement BEFORE INSERT OR UPDATE ON db00_r02.refunds FOR EACH ROW EXECUTE FUNCTION db00_r02.guard_refund_settlement();

CREATE TRIGGER attempt_identity BEFORE UPDATE ON db00_r02.payment_attempts FOR EACH ROW EXECUTE FUNCTION db00_r02.protect_attempt_identity();

CREATE TRIGGER booking_lifecycle BEFORE INSERT OR UPDATE ON db00_r02.reservations FOR EACH ROW EXECUTE FUNCTION db00_r02.guard_reservation_lifecycle();

CREATE TRIGGER capture_immutable BEFORE DELETE OR UPDATE ON db00_r02.payment_captures FOR EACH ROW EXECUTE FUNCTION db00_r02.immutable_capture();

CREATE TRIGGER captures_no_truncate BEFORE TRUNCATE ON db00_r02.payment_captures FOR EACH STATEMENT EXECUTE FUNCTION db00_r02.forbid_truncate();

CREATE TRIGGER observation_immutable BEFORE DELETE OR UPDATE ON db00_r02.provider_refund_observations FOR EACH ROW EXECUTE FUNCTION db00_r02.forbid_observation_change();

CREATE TRIGGER observation_lock BEFORE INSERT ON db00_r02.provider_refund_observations FOR EACH ROW EXECUTE FUNCTION db00_r02.guard_observation_lock();

CREATE TRIGGER observations_no_truncate BEFORE TRUNCATE ON db00_r02.provider_refund_observations FOR EACH STATEMENT EXECUTE FUNCTION db00_r02.forbid_truncate();

CREATE TRIGGER quote_immutable BEFORE UPDATE ON db00_r02.reservations FOR EACH ROW EXECUTE FUNCTION db00_r02.protect_quote();

CREATE TRIGGER recovery_on_capture AFTER INSERT ON db00_r02.payment_captures FOR EACH ROW EXECUTE FUNCTION db00_r02.enqueue_capture();

CREATE TRIGGER refund_guard BEFORE INSERT OR DELETE OR UPDATE ON db00_r02.refunds FOR EACH ROW EXECUTE FUNCTION db00_r02.protect_refunds();

CREATE TRIGGER refunds_no_truncate BEFORE TRUNCATE ON db00_r02.refunds FOR EACH STATEMENT EXECUTE FUNCTION db00_r02.forbid_truncate();
INSERT INTO db00_r02.hotels VALUES(1),(2);
COMMIT;
