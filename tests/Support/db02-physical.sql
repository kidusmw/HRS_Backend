-- DB02-C: verify existing physical constraints, not future DB01 allocator.
-- Run only from guarded disposable migration harness; rollback every probe.
BEGIN;
INSERT INTO users(name,email,password,phone_number,google_subject) VALUES
 ('DB02 A','db02-a@example.test','synthetic',NULL,NULL),
 ('DB02 B','db02-b@example.test','synthetic',NULL,NULL),
 ('DB02 C','db02-c@example.test','synthetic','251700000091','db02-subject');
DO $probe$
DECLARE
  constraint_hit text;
  column_hit text;
  hotel_id_probe bigint;
  room_id_probe bigint;
BEGIN
  IF (SELECT count(*) FROM users WHERE email IN ('db02-a@example.test','db02-b@example.test') AND phone_number IS NULL AND google_subject IS NULL) <> 2 THEN
    RAISE EXCEPTION 'nullable unique OAuth identities not retained';
  END IF;
  RAISE NOTICE 'PASS C01: multiple nullable phone and Google subject values';
  BEGIN
    INSERT INTO users(name,email,password,phone_number) VALUES ('duplicate','db02-d@example.test','synthetic','251700000091');
    RAISE EXCEPTION 'duplicate user phone accepted';
  EXCEPTION WHEN unique_violation THEN
    GET STACKED DIAGNOSTICS constraint_hit = CONSTRAINT_NAME;
    IF constraint_hit <> 'users_phone_number_unique' THEN RAISE; END IF;
    RAISE NOTICE 'PASS C02: exact phone unique constraint 23505';
  END;
  BEGIN
    INSERT INTO users(name,email,password,google_subject) VALUES ('duplicate','db02-e@example.test','synthetic','db02-subject');
    RAISE EXCEPTION 'duplicate Google subject accepted';
  EXCEPTION WHEN unique_violation THEN
    GET STACKED DIAGNOSTICS constraint_hit = CONSTRAINT_NAME;
    IF constraint_hit <> 'users_google_subject_unique' THEN RAISE; END IF;
    RAISE NOTICE 'PASS C03: exact Google subject unique constraint 23505';
  END;
  BEGIN
    INSERT INTO users(name,email,password,phone_number) VALUES ('long','db02-f@example.test','synthetic','123456789012345678901');
    RAISE EXCEPTION 'oversized phone accepted';
  EXCEPTION WHEN string_data_right_truncation THEN
    RAISE NOTICE 'PASS C04: varchar(20) rejects oversized phone 22001';
  END;
  BEGIN
    INSERT INTO users(name,email,password,role) VALUES ('bad role','db02-g@example.test','synthetic','invalid_role');
    RAISE EXCEPTION 'invalid role accepted';
  EXCEPTION WHEN check_violation THEN
    GET STACKED DIAGNOSTICS constraint_hit = CONSTRAINT_NAME;
    IF constraint_hit <> 'users_role_check' THEN RAISE; END IF;
    RAISE NOTICE 'PASS C05: role check 23514';
  END;
  BEGIN
    INSERT INTO rooms(hotel_id,price) VALUES (9223372036854775807,100.00);
    RAISE EXCEPTION 'orphan room accepted';
  EXCEPTION WHEN foreign_key_violation THEN
    GET STACKED DIAGNOSTICS constraint_hit = CONSTRAINT_NAME;
    IF constraint_hit <> 'rooms_hotel_id_foreign' THEN RAISE; END IF;
    RAISE NOTICE 'PASS C06: exact room-hotel FK 23503';
  END;
  INSERT INTO hotels(name,city,country,phone) VALUES ('DB02 Physical','Fixture','ET','251700000098') RETURNING id INTO hotel_id_probe;
  INSERT INTO rooms(hotel_id,price) VALUES (hotel_id_probe,123.45) RETURNING id INTO room_id_probe;
  BEGIN
    INSERT INTO hotel_images(hotel_id,image_url,is_active) VALUES (9223372036854775807,'synthetic.png',false);
    RAISE EXCEPTION 'orphan hotel media accepted';
  EXCEPTION WHEN foreign_key_violation THEN
    GET STACKED DIAGNOSTICS constraint_hit = CONSTRAINT_NAME;
    IF constraint_hit <> 'hotel_images_hotel_id_foreign' THEN RAISE; END IF;
    RAISE NOTICE 'PASS C07: exact media-hotel FK 23503';
  END;
  INSERT INTO room_images(room_id,image_url,is_active) VALUES (room_id_probe,'synthetic.png',false);
  IF NOT EXISTS (SELECT 1 FROM rooms WHERE id=room_id_probe AND price=123.45) OR NOT EXISTS (SELECT 1 FROM room_images WHERE room_id=room_id_probe AND is_active IS FALSE) THEN
    RAISE EXCEPTION 'decimal or boolean roundtrip failed';
  END IF;
  RAISE NOTICE 'PASS C08: decimal price and native boolean roundtrip';
END
$probe$;
ROLLBACK;
