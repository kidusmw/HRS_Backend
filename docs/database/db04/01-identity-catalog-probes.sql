\set ON_ERROR_STOP on
\pset pager off
DO $$
BEGIN
    IF current_database() <> 'hrs_db04_ci'
       OR current_user <> 'hrs_db04_ci'
       OR current_setting('server_version_num')::integer NOT BETWEEN 160000 AND 169999
       OR to_regnamespace('db04_design') IS NOT NULL THEN
        RAISE EXCEPTION 'Refuse non-disposable or already initialized DB04 target';
    END IF;
END $$;
SELECT current_database(), current_user, version();
\ir 01-identity-catalog.sql

-- A negative case must fail at its named constraint and SQLSTATE, not merely
-- throw some error. Deferred foreign keys are forced before the oracle returns.
CREATE FUNCTION pg_temp.reject(label text, statement text, expected_state text, expected_constraint text)
RETURNS void LANGUAGE plpgsql AS $$
DECLARE actual_state text; actual_constraint text;
BEGIN
    BEGIN
        EXECUTE statement;
        SET CONSTRAINTS ALL IMMEDIATE;
    EXCEPTION WHEN OTHERS THEN
        GET STACKED DIAGNOSTICS actual_state = RETURNED_SQLSTATE,
            actual_constraint = CONSTRAINT_NAME;
    END;
    IF actual_state IS DISTINCT FROM expected_state OR
       (expected_constraint IS NOT NULL AND actual_constraint IS DISTINCT FROM expected_constraint) THEN
        RAISE EXCEPTION '% expected %/% got %/%', label, expected_state,
            expected_constraint, actual_state, actual_constraint;
    END IF;
    SET CONSTRAINTS ALL DEFERRED;
    RAISE NOTICE 'PASS negative % SQLSTATE=% constraint=%', label, actual_state, actual_constraint;
END $$;

BEGIN;
INSERT INTO db04_design.hotels(id,name,city,country,phone_e164,timezone) VALUES
 (10,'Hotel A','Addis Ababa','Ethiopia','+251911000010','Africa/Addis_Ababa'),
 (20,'Hotel B','Addis Ababa','Ethiopia','+251911000020','Africa/Addis_Ababa');
INSERT INTO db04_design.users(id,name,email,phone_e164,role,hotel_id,google_subject) VALUES
 (101,'Admin A','admin-a@example.test','+251911000101','admin',10,NULL),
 (102,'Manager A','manager-a@example.test',NULL,'manager',10,NULL),
 (103,'Reception A','reception-a@example.test',NULL,'receptionist',10,NULL),
 (104,'Admin B','admin-b@example.test',NULL,'admin',20,NULL),
 (105,'Manager B','manager-b@example.test',NULL,'manager',20,NULL),
 (106,'Client','  Client@Example.test  ',NULL,'client',NULL,'test-google-subject'),
 (107,'Platform','platform@example.test',NULL,'superadmin',NULL,NULL),
 (108,'Unassigned','unassigned@example.test',NULL,'admin',NULL,NULL);
UPDATE db04_design.hotels SET primary_admin_id=101 WHERE id=10;
UPDATE db04_design.hotels SET primary_admin_id=104 WHERE id=20;
UPDATE db04_design.users SET supervisor_id=102 WHERE id=103;
INSERT INTO db04_design.room_types(id,hotel_id,code,display_name) VALUES
 (201,10,'STD','Standard'),(202,20,'STD','Standard');
INSERT INTO db04_design.rooms(id,hotel_id,room_type_id,room_number,max_guests,current_rate_minor,housekeeping,serviceability) VALUES
 (301,10,201,'101',2,10001,'clean','operational'),
 (302,20,202,'101',2,10001,'dirty','maintenance');
COMMIT;
DO $$
BEGIN
 IF (SELECT count(*) FROM db04_design.users) <> 8
 OR (SELECT email_key FROM db04_design.users WHERE id=106) IS DISTINCT FROM 'client@example.test'
 OR (SELECT supervisor_id FROM db04_design.users WHERE id=103) IS DISTINCT FROM 102::bigint
 OR (SELECT primary_admin_id FROM db04_design.hotels WHERE id=10) IS DISTINCT FROM 101::bigint
 OR (SELECT count(*) FROM db04_design.rooms WHERE room_number='101') <> 2 THEN
   RAISE EXCEPTION 'positive persisted fixture mismatch';
 END IF;
 RAISE NOTICE 'PASS positive scoped fixtures, nullable edges and normalized email';
END $$;

BEGIN;
SELECT pg_temp.reject('cross-hotel supervisor',
 'UPDATE db04_design.users SET supervisor_id=105 WHERE id=103','23503','users_supervisor_fk');
SELECT pg_temp.reject('wrong supervisor role',
 'UPDATE db04_design.users SET supervisor_id=101 WHERE id=103','23503','users_supervisor_fk');
SELECT pg_temp.reject('self supervisor',
 'UPDATE db04_design.users SET supervisor_id=103 WHERE id=103','23514','users_supervisor_scope_ck');
SELECT pg_temp.reject('supervisor without hotel',
 'UPDATE db04_design.users SET hotel_id=NULL WHERE id=103','23514','users_supervisor_scope_ck');
SELECT pg_temp.reject('non-receptionist supervisor',
 'UPDATE db04_design.users SET supervisor_id=102 WHERE id=101','23514','users_supervisor_scope_ck');
SELECT pg_temp.reject('wrong primary admin role',
 'UPDATE db04_design.hotels SET primary_admin_id=102 WHERE id=10','23503','hotels_primary_admin_fk');
SELECT pg_temp.reject('cross-hotel primary admin',
 'UPDATE db04_design.hotels SET primary_admin_id=104 WHERE id=10 AND primary_admin_id=101', '23505','hotels_primary_admin_id_key');
-- Remove the other hotel's reference first so this probe cannot pass merely
-- because the primary-admin uniqueness constraint fires.
UPDATE db04_design.hotels SET primary_admin_id=NULL WHERE id=20;
SELECT pg_temp.reject('cross-hotel primary admin isolated FK',
 'UPDATE db04_design.hotels SET primary_admin_id=104 WHERE id=10','23503','hotels_primary_admin_fk');
UPDATE db04_design.hotels SET primary_admin_id=104 WHERE id=20;
SELECT pg_temp.reject('referenced manager role change',
 'UPDATE db04_design.users SET role=''admin'' WHERE id=102','23503','users_supervisor_fk');
SELECT pg_temp.reject('referenced admin hotel move',
 'UPDATE db04_design.users SET hotel_id=20 WHERE id=101','23503','hotels_primary_admin_fk');
SELECT pg_temp.reject('client assigned hotel',
 'UPDATE db04_design.users SET hotel_id=10 WHERE id=106','23514','users_platform_scope_ck');
SELECT pg_temp.reject('platform assigned hotel',
 'UPDATE db04_design.users SET hotel_id=10 WHERE id=107','23514','users_platform_scope_ck');
SELECT pg_temp.reject('retired active user',
 'UPDATE db04_design.users SET retired_at=clock_timestamp() WHERE id=108','23514','users_retired_inactive_ck');
SELECT pg_temp.reject('case and space email collision',
 'UPDATE db04_design.users SET email=''CLIENT@example.test'' WHERE id=108','23505','users_email_key_uq');
SELECT pg_temp.reject('phone collision',
 'UPDATE db04_design.users SET phone_e164=''+251911000101'' WHERE id=108','23505','users_phone_e164_key');
SELECT pg_temp.reject('invalid phone',
 'UPDATE db04_design.users SET phone_e164=''0911000101'' WHERE id=108','23514','users_phone_e164_check');
SELECT pg_temp.reject('provider subject collision',
 'UPDATE db04_design.users SET google_subject=''test-google-subject'' WHERE id=108','23505','users_google_subject_key');
SELECT pg_temp.reject('duplicate hotel phone',
 'UPDATE db04_design.hotels SET phone_e164=''+251911000020'' WHERE id=10','23505','hotels_phone_e164_key');
SELECT pg_temp.reject('cross-hotel room type',
 'UPDATE db04_design.rooms SET room_type_id=202 WHERE id=301','23503','rooms_tenant_type_fk');
SELECT pg_temp.reject('duplicate type code',
 'INSERT INTO db04_design.room_types(id,hotel_id,code,display_name) VALUES (203,10,''STD'',''Other'')','23505','room_types_tenant_code_uq');
SELECT pg_temp.reject('duplicate room number',
 'INSERT INTO db04_design.rooms(id,hotel_id,room_type_id,room_number,max_guests,current_rate_minor,housekeeping,serviceability) VALUES (303,10,201,''101'',1,100,''clean'',''operational'')','23505','rooms_tenant_number_uq');
SELECT pg_temp.reject('zero capacity',
 'UPDATE db04_design.rooms SET max_guests=0 WHERE id=301','23514','rooms_max_guests_check');
SELECT pg_temp.reject('zero rate',
 'UPDATE db04_design.rooms SET current_rate_minor=0 WHERE id=301','23514','rooms_current_rate_minor_check');
SELECT pg_temp.reject('foreign sale currency',
 'UPDATE db04_design.rooms SET currency=''USD'' WHERE id=301','23514','rooms_currency_check');
SELECT pg_temp.reject('invalid housekeeping',
 'UPDATE db04_design.rooms SET housekeeping=''occupied'' WHERE id=301','23514','rooms_housekeeping_check');
SELECT pg_temp.reject('invalid serviceability',
 'UPDATE db04_design.rooms SET serviceability=''clean'' WHERE id=301','23514','rooms_serviceability_check');
SELECT pg_temp.reject('negative id',
 'INSERT INTO db04_design.room_types(id,hotel_id,code,display_name) VALUES (-1,10,''NEG'',''Negative'')','23514','room_types_id_check');
SELECT pg_temp.reject('missing type',
 'UPDATE db04_design.rooms SET room_type_id=NULL WHERE id=301','23502',NULL);
SELECT pg_temp.reject('delete referenced type',
 'DELETE FROM db04_design.room_types WHERE id=201','23503','rooms_tenant_type_fk');
COMMIT;

-- Legitimate coordinated changes must work, not simply prohibit all changes.
BEGIN;
UPDATE db04_design.users SET supervisor_id=NULL WHERE id=103;
UPDATE db04_design.users SET hotel_id=20 WHERE id=102;
UPDATE db04_design.users SET hotel_id=20, supervisor_id=102 WHERE id=103;
UPDATE db04_design.hotels SET primary_admin_id=NULL WHERE id=10;
UPDATE db04_design.users SET hotel_id=NULL,active=false,retired_at=clock_timestamp() WHERE id=101;
COMMIT;
DO $$
BEGIN
 IF NOT EXISTS (SELECT 1 FROM db04_design.users WHERE id=103 AND hotel_id=20 AND supervisor_id=102)
 OR NOT EXISTS (SELECT 1 FROM db04_design.users WHERE id=101 AND NOT active AND retired_at IS NOT NULL)
 OR NOT EXISTS (SELECT 1 FROM db04_design.hotels WHERE id=10 AND primary_admin_id IS NULL) THEN
   RAISE EXCEPTION 'coordinated move or retirement postcondition failed';
 END IF;
 RAISE NOTICE 'PASS positive coordinated tenant move and retirement';
END $$;

SELECT setval(pg_get_serial_sequence('db04_design.users','id'),
 (SELECT max(id) FROM db04_design.users),true);
INSERT INTO db04_design.users(name,email,role) VALUES ('Generated','generated@example.test','client');
DO $$
BEGIN
 IF NOT EXISTS (SELECT 1 FROM db04_design.users WHERE email='generated@example.test' AND id>108)
 OR (SELECT count(*) FROM db04_design.rooms) <> 2
 OR (SELECT count(*) FROM db04_design.room_types) <> 2
 OR (SELECT count(*) FROM db04_design.users) <> 9
 OR (SELECT current_rate_minor FROM db04_design.rooms WHERE id=301) <> 10001
 OR (SELECT primary_admin_id FROM db04_design.hotels WHERE id=20) <> 104 THEN
   RAISE EXCEPTION 'sequence or negative-probe isolation postcondition failed';
 END IF;
 RAISE NOTICE 'PASS positive preserved IDs, reseed and negative-probe isolation';
END $$;
SELECT table_name,count(*) AS columns FROM information_schema.columns
 WHERE table_schema='db04_design' GROUP BY table_name ORDER BY table_name;
SELECT conrelid::regclass AS relation, conname, contype, condeferrable, condeferred, pg_get_constraintdef(oid)
 FROM pg_constraint WHERE connamespace='db04_design'::regnamespace ORDER BY conrelid::regclass::text,conname;
SELECT 'DB04_A_PASS' AS qualification_marker;
