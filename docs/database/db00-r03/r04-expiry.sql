-- R04: reject premature expiry; R02 catalog remains immutable.
BEGIN;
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
 IF OLD.status='held' AND NEW.status='expired' AND OLD.hold_expires_at>clock_timestamp() THEN
   RAISE EXCEPTION 'hold is not due for expiry' USING ERRCODE='23514';
 END IF;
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
COMMIT;
