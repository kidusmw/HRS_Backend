\set ON_ERROR_STOP on
\pset pager off
\ir 01-identity-catalog-probes.sql
\ir 02-reservation-inventory.sql
CREATE FUNCTION pg_temp.prepare(p_id bigint,p_room bigint,p_start integer,p_nights integer,p_guest integer DEFAULT 1,p_incomplete boolean DEFAULT false)
RETURNS void LANGUAGE plpgsql AS $$
DECLARE d date; e date; r db04_design.rooms%ROWTYPE; a bigint;
BEGIN
 SELECT * INTO STRICT r FROM db04_design.rooms WHERE id=p_room;
 d:=(clock_timestamp() AT TIME ZONE 'Africa/Addis_Ababa')::date+p_start; e:=d+p_nights;
 a:=p_id+10000;
 INSERT INTO db04_design.reservations(id,hotel_id,room_id,booked_room_type_id,customer_id,created_by_actor_id,source,
  check_in_date,check_out_date,guest_count,timezone_snapshot,check_in_time_snapshot,check_out_time_snapshot,
  scheduled_check_in_at,scheduled_check_out_at,no_show_at,total_minor,rate_revision,policy_revision,status,allocation_id)
 VALUES(p_id,r.hotel_id,r.id,r.room_type_id,106,106,'web',
  d,e,p_guest,'Africa/Addis_Ababa','14:00','12:00',(d+time '14:00') AT TIME ZONE 'Africa/Addis_Ababa',
  (e+time '12:00') AT TIME ZONE 'Africa/Addis_Ababa',((d+1)+time '12:00') AT TIME ZONE 'Africa/Addis_Ababa',
  r.current_rate_minor*greatest(p_nights,1),r.rate_revision,1,'preparing',a);
 INSERT INTO db04_design.reservation_guest_snapshots(reservation_id,guest_name) VALUES(p_id,'Synthetic guest');
 IF NOT p_incomplete THEN
  INSERT INTO db04_design.quote_nights SELECT p_id,d+i,r.current_rate_minor FROM generate_series(0,p_nights-1) i;
 END IF;
 INSERT INTO db04_design.room_allocations(id,hotel_id,room_id,start_date,end_date,reservation_id)
 VALUES(a,r.hotel_id,r.id,d,e,p_id);
END $$;
UPDATE db04_design.rooms SET housekeeping='clean',serviceability='operational' WHERE id=302;
BEGIN;
SELECT pg_temp.prepare(1001,301,0,1);
SELECT pg_temp.reject('B same-transaction activation','SELECT db04_design.activate_hold(1001)','23514','reservation_activation_guard');
SELECT pg_sleep(0.15);
COMMIT;
SELECT (db04_design.activate_hold(1001)).expires_at;
DO $$
DECLARE r db04_design.reservations%ROWTYPE;
BEGIN
 SELECT * INTO STRICT r FROM db04_design.reservations WHERE id=1001;
 IF r.status<>'held' OR r.hold_start_at<r.prepared_at+interval '0.15 seconds'
 OR r.expires_at-r.hold_start_at<>interval '15 minutes' THEN RAISE EXCEPTION 'hold activation timing'; END IF;
 PERFORM pg_sleep(0.05);
 IF (db04_design.activate_hold(1001)).expires_at IS DISTINCT FROM r.expires_at THEN RAISE EXCEPTION 'replay extended deadline'; END IF;
 IF db04_design.expire_claim(1001) THEN RAISE EXCEPTION 'premature expiry'; END IF;
 RAISE NOTICE 'PASS B positive post-commit activation, delayed prepare and replay';
END $$;
BEGIN;
SELECT pg_temp.prepare(1002,301,1,1);
SELECT pg_temp.prepare(1003,302,0,1);
COMMIT;
DO $$ BEGIN
 IF (SELECT count(*) FROM db04_design.room_allocations)<>3 THEN RAISE EXCEPTION 'adjacent or distinct room missing'; END IF;
 RAISE NOTICE 'PASS B positive half-open adjacent and distinct room';
END $$;
BEGIN;
SELECT pg_temp.reject('B overlapping reservation','SELECT pg_temp.prepare(1004,301,0,2)','23P01','allocation_no_overlap');
SELECT pg_temp.reject('B zero nights','SELECT pg_temp.prepare(1005,301,3,0)','23514','reservation_horizon_guard');
SELECT pg_temp.reject('B 31 nights','SELECT pg_temp.prepare(1005,301,3,31)','23514','reservation_horizon_guard');
SELECT pg_temp.reject('B 366 day arrival','SELECT pg_temp.prepare(1005,301,366,1)','23514','reservation_horizon_guard');
SELECT pg_temp.reject('B past arrival','SELECT pg_temp.prepare(1005,301,-1,1)','23514','reservation_horizon_guard');
SELECT pg_temp.reject('B capacity','SELECT pg_temp.prepare(1005,301,3,1,99)','23514','reservation_catalog_guard');
SELECT pg_temp.reject('B missing quote','SELECT pg_temp.prepare(1005,301,3,1,1,true)','23514','reservation_quote_complete');
SELECT pg_temp.reject('B premature expiry',
 'UPDATE db04_design.reservations SET status=''expired'',terminal_reason=''early'' WHERE id=1001','23514','reservation_expiry_guard');
SELECT pg_temp.reject('B deadline mutation',
 'UPDATE db04_design.reservations SET status=''cancelled'',terminal_reason=''x'',expires_at=expires_at+interval ''1 hour'' WHERE id=1001','23514','reservation_deadline_guard');
SELECT pg_temp.reject('B quote total mutation',
 'UPDATE db04_design.reservations SET status=''cancelled'',terminal_reason=''x'',total_minor=1 WHERE id=1001','23514','reservation_immutable_guard');
SELECT pg_temp.reject('B quote night mutation','UPDATE db04_design.quote_nights SET amount_minor=1 WHERE reservation_id=1001','23514','quote_immutable_guard');
SELECT pg_temp.reject('B quote night deletion','DELETE FROM db04_design.quote_nights WHERE reservation_id=1001','23514','quote_immutable_guard');
SELECT pg_temp.reject('B no owner',
 'INSERT INTO db04_design.room_allocations(id,hotel_id,room_id,start_date,end_date) SELECT 12000,10,301,check_in_date+5,check_in_date+6 FROM db04_design.reservations WHERE id=1001','23514','allocation_owner_xor_ck');
SELECT pg_temp.reject('B both owners',
 'INSERT INTO db04_design.room_allocations(id,hotel_id,room_id,start_date,end_date,reservation_id,maintenance_id) SELECT 12000,10,301,check_in_date+5,check_in_date+6,1005,1 FROM db04_design.reservations WHERE id=1001','23514','allocation_owner_xor_ck');
SELECT pg_temp.reject('B orphan claim',
 'INSERT INTO db04_design.room_allocations(id,hotel_id,room_id,start_date,end_date,reservation_id) SELECT 12000,10,301,check_in_date+5,check_in_date+6,1005 FROM db04_design.reservations WHERE id=1001','23503','allocation_reservation_fk');
SELECT pg_temp.reject('B missing reciprocal claim','DELETE FROM db04_design.room_allocations WHERE reservation_id=1001','23503','reservation_allocation_fk');
SELECT pg_temp.reject('B invalid claim dates','UPDATE db04_design.room_allocations SET end_date=end_date+1,start_date=start_date+4 WHERE reservation_id=1001','23514','allocation_dates_ck');
SELECT pg_temp.reject('B mismatched claim dates','UPDATE db04_design.room_allocations SET start_date=start_date+5,end_date=end_date+5 WHERE reservation_id=1001','23503','allocation_reservation_fk');
SELECT pg_temp.reject('B fake settlement','UPDATE db04_design.reservations SET status=''confirmed'',accepted_capture_id=123 WHERE id=1001','23514','reservation_settlement_gate');
SELECT pg_temp.reject('B history delete','DELETE FROM db04_design.reservations WHERE id=1001','23514','reservation_history_guard');
COMMIT;
BEGIN;
INSERT INTO db04_design.maintenance_blocks(id,hotel_id,room_id,start_date,end_date,allocation_id,reason,actor_id)
 SELECT 1,10,301,check_in_date+3,check_in_date+4,13000,'Synthetic block',106 FROM db04_design.reservations WHERE id=1001;
INSERT INTO db04_design.room_allocations(id,hotel_id,room_id,start_date,end_date,maintenance_id)
 SELECT allocation_id,hotel_id,room_id,start_date,end_date,id FROM db04_design.maintenance_blocks WHERE id=1;
COMMIT;
BEGIN;
SELECT pg_temp.reject('B maintenance overlap','SELECT pg_temp.prepare(1005,301,3,1)','23P01','allocation_no_overlap');
SELECT pg_temp.reject('B missing maintenance claim','DELETE FROM db04_design.room_allocations WHERE maintenance_id=1','23503','maintenance_allocation_fk');
COMMIT;
BEGIN;
UPDATE db04_design.reservations SET status='cancelled',terminal_reason='test' WHERE id=1001;
COMMIT;
DO $$ BEGIN
 IF EXISTS(SELECT 1 FROM db04_design.room_allocations WHERE reservation_id=1001)
 OR NOT EXISTS(SELECT 1 FROM db04_design.reservations WHERE id=1001 AND status='cancelled' AND terminal_at IS NOT NULL)
 THEN RAISE EXCEPTION 'terminal release'; END IF;
 RAISE NOTICE 'PASS B positive atomic terminal release';
END $$;
BEGIN;
SELECT pg_temp.reject('B terminal reopen','UPDATE db04_design.reservations SET status=''held'' WHERE id=1001','23514','reservation_terminal_guard');
SELECT pg_temp.prepare(1006,301,0,1);
COMMIT;
-- Disposable fixture only: temporarily replace financial gate in transaction
-- that rolls back. It is not settlement evidence or a production grant.
BEGIN;
CREATE OR REPLACE FUNCTION db04_design.require_settlement(p_reservation bigint,p_capture bigint)
RETURNS void LANGUAGE plpgsql SET search_path=pg_catalog,db04_design AS $$
BEGIN IF p_capture IS NULL THEN RAISE EXCEPTION 'test capture required'; END IF; END $$;
SELECT (db04_design.activate_hold(1006)).status;
UPDATE db04_design.reservations SET status='confirmed',accepted_capture_id=2006 WHERE id=1006;
UPDATE db04_design.reservations SET status='checked_in' WHERE id=1006;
DO $$ BEGIN
 IF NOT EXISTS(SELECT 1 FROM pg_indexes WHERE schemaname='db04_design' AND indexname='one_checked_in_per_room'
 AND indexdef LIKE '%UNIQUE%' AND indexdef LIKE '%checked_in%') THEN RAISE EXCEPTION 'occupancy index missing'; END IF;
 IF NOT EXISTS(SELECT 1 FROM db04_design.reservations WHERE id=1006 AND status='checked_in' AND actual_check_in_at IS NOT NULL)
 THEN RAISE EXCEPTION 'arrival fixture'; END IF;
END $$;
UPDATE db04_design.reservations SET status='checked_out',terminal_reason='test' WHERE id=1006;
DO $$ BEGIN
 IF EXISTS(SELECT 1 FROM db04_design.room_allocations WHERE reservation_id=1006)
 OR (SELECT housekeeping FROM db04_design.rooms WHERE id=301)<>'dirty' THEN RAISE EXCEPTION 'departure fixture'; END IF;
 RAISE NOTICE 'PASS B positive structural occupancy and departure fixture (not settlement)';
END $$;
ROLLBACK;
SELECT (db04_design.activate_hold(1006)).status;
BEGIN;
SELECT pg_temp.reject('B restored fail-closed settlement',
 'UPDATE db04_design.reservations SET status=''confirmed'',accepted_capture_id=2006 WHERE id=1006','23514','reservation_settlement_gate');
COMMIT;
SELECT 'DB04_B_PASS' AS qualification_marker;
