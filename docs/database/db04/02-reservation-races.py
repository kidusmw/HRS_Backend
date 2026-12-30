#!/usr/bin/env python3
"""DB04-B independent-session qualification. ONLY fixed disposable loopback service."""
import json
import time
import threading
from pathlib import Path
import psycopg

ROOT = Path(__file__).resolve().parent
OUT = Path("build/db04/concurrency.json")
REPORT = {"scenarios": [], "passed": False}
DSN = "host=127.0.0.1 port=5432 dbname=hrs_db04_ci user=hrs_db04_ci password=ci-only-disposable sslmode=disable"

def connect(auto=False):
    c = psycopg.connect(DSN, autocommit=auto, connect_timeout=5,
                        options="-c statement_timeout=20000 -c idle_in_transaction_session_timeout=25000")
    assert c.execute("SELECT current_database(), current_user, current_setting('server_version_num')::int/10000").fetchone() == ("hrs_db04_ci","hrs_db04_ci",16)
    if not auto:
        c.execute("SET TRANSACTION ISOLATION LEVEL READ COMMITTED")
    return c

def val(c, sql, args=()):
    return c.execute(sql, args).fetchone()[0]

def require(condition, message):
    if not condition:
        raise AssertionError(message)

def setup():
    with connect() as c:
        require(val(c,"SELECT count(*) FROM db04_design.reservations") >= 4, "B fixture missing")
        # Clone the existing sequential prepare helper into a test-only schema.
        src = (ROOT/"02-reservation-inventory-probes.sql").read_text()
        helper = src[src.index("CREATE FUNCTION pg_temp.prepare("):src.index("UPDATE db04_design.rooms SET housekeeping")]
        helper = helper.replace("pg_temp.prepare", "db04_test.prepare")
        helper = helper.replace("p_incomplete boolean DEFAULT false)", "p_incomplete boolean DEFAULT false,p_source text DEFAULT 'web')")
        helper = helper.replace("r.room_type_id,106,106,'web',","r.room_type_id,CASE WHEN p_source='web' THEN 106 END,CASE WHEN p_source='web' THEN 106 ELSE 103 END,p_source,")
        require("p_source text DEFAULT 'web'" in helper and "CASE WHEN p_source='web'" in helper,"fixture helper drift")
        c.execute("CREATE SCHEMA db04_test")
        c.execute(helper)
        for i in range(401,414):
            c.execute("""INSERT INTO db04_design.rooms(id,hotel_id,room_type_id,room_number,max_guests,current_rate_minor,housekeeping,serviceability)
                         VALUES(%s,10,201,%s,2,10001,'clean','operational')""",(i,str(i)))
        # Synthetic authorized receptionist for walk-in-shaped preparation.
        c.execute("UPDATE db04_design.users SET hotel_id=10,supervisor_id=NULL WHERE id=103")

def prepare(c,i,room,start=0,source="web"):
    c.execute("SELECT db04_test.prepare(%s,%s,%s,1,1,false,%s)",(i,room,start,source))
def activate(c,i):
    return val(c,"SELECT (db04_design.activate_hold(%s)).expires_at",(i,))
def expiry(c,i):
    return val(c,"SELECT db04_design.expire_claim(%s)",(i,))
def lockroom(c,i):
    c.execute("SELECT id FROM db04_design.rooms WHERE id=%s FOR UPDATE",(i,))
def state(c,i):
    return c.execute("SELECT status,hold_start_at,expires_at,allocation_id FROM db04_design.reservations WHERE id=%s",(i,)).fetchone()
def count_claims(c,room):
    return val(c,"SELECT count(*) FROM db04_design.room_allocations WHERE room_id=%s",(room,))
def expect_error(c,fn,sqlstate,constraint):
    try:
        with c.transaction():
            fn()
            c.execute("SET CONSTRAINTS ALL IMMEDIATE")
    except psycopg.Error as e:
        require((e.sqlstate,e.diag.constraint_name)==(sqlstate,constraint),f"unexpected {e.sqlstate}/{e.diag.constraint_name}")
        return
    raise AssertionError("expected rejection did not occur")

def race(name,first,second,expected,oracle,*,rollback=False,after_block=None,expected_constraint=None):
    rec={"name":name,"expected":expected,"first_rollback":rollback}
    result={}
    a=b=m=t=None
    REPORT["scenarios"].append(rec)
    try:
        a,b,m=connect(),connect(),connect(True)
        pa,pb,pm=[val(c,"SELECT pg_backend_pid()") for c in (a,b,m)]
        require(len({pa,pb,pm})==3,"not independent connections")
        rec["backend_pids"]=[pa,pb,pm]
        rec["isolation"]=[val(c,"SHOW transaction_isolation") for c in (a,b)]
        require(rec["isolation"]==["read committed"]*2,"wrong isolation")
        first(a)
        def contender():
            try:
                result["value"]=second(b)
                b.commit()
                result["sqlstate"]="00000"
            except psycopg.Error as e:
                result.update(sqlstate=e.sqlstate,constraint=e.diag.constraint_name)
                b.rollback()
            except Exception as e:
                result["error"]=repr(e)
                b.rollback()
        t=threading.Thread(target=contender,daemon=True)
        t.start()
        until=time.monotonic()+5
        blockers=[]
        while time.monotonic()<until and t.is_alive():
            blockers=val(m,"SELECT pg_blocking_pids(%s)",(pb,))
            if pa in blockers:
                break
            time.sleep(.025)
        rec["observed_blockers"]=blockers
        require(pa in blockers,"no proven blocking")
        if after_block:
            after_block(m)
        a.rollback() if rollback else a.commit()
        t.join(23)
        require(not t.is_alive(),"contender timeout")
        rec["contender"]=result
        require(result.get("sqlstate")==expected, f"wrong contender result {result}")
        if expected_constraint:
            require(result.get("constraint")==expected_constraint,"wrong constraint")
        rec["postcondition"]=oracle(m,result)
        require(rec["postcondition"]["pass"],"persisted oracle failed")
        rec["pass"]=True
    except Exception as e:
        rec["pass"]=False
        rec["error"]=repr(e)
        raise
    finally:
        if a is not None: a.close()
        if t is not None and t.is_alive() and b is not None:
            b.cancel()
            t.join(5)
        if b is not None: b.close()
        if m is not None: m.close()

def booking_oracle(room,winner,loser):
    def oracle(c,res):
        rows=c.execute("SELECT id,source,status FROM db04_design.reservations WHERE id IN (%s,%s) ORDER BY id",(winner,loser)).fetchall()
        claims=count_claims(c,room)
        return {"rows":rows,"claims":claims,"pass":len(rows)==1 and rows[0][0]==winner and claims==1}
    return oracle

def maintenance(c,i,room):
    lockroom(c,room)
    c.execute("""INSERT INTO db04_design.maintenance_blocks(id,hotel_id,room_id,start_date,end_date,allocation_id,reason,actor_id)
        SELECT %s,10,%s,d,d+1,%s,'test block',103 FROM (SELECT (clock_timestamp() AT TIME ZONE 'Africa/Addis_Ababa')::date d) x""",(i,room,i+10000))
    c.execute("""INSERT INTO db04_design.room_allocations(id,hotel_id,room_id,start_date,end_date,maintenance_id)
        SELECT allocation_id,hotel_id,room_id,start_date,end_date,id FROM db04_design.maintenance_blocks WHERE id=%s""",(i,))

def wait_due(c,i,field):
    require(field in ("expires_at","preparation_expires_at"),"invalid deadline")
    c.execute("SELECT pg_sleep(greatest(0,extract(epoch FROM "+field+"-clock_timestamp()))::double precision+0.10) FROM db04_design.reservations WHERE id=%s",(i,))
    require(val(c,"SELECT clock_timestamp()>="+field+" FROM db04_design.reservations WHERE id=%s",(i,)),"clock not due")

def run():
    setup()
    with connect(True) as c:
        REPORT["version"]=val(c,"SELECT version()")
    race("exact: web vs web",lambda c:prepare(c,2001,401),lambda c:prepare(c,2002,401),"23P01",
         booking_oracle(401,2001,2002),expected_constraint="allocation_no_overlap")
    race("exact: web vs walk-in-shaped preparation",lambda c:prepare(c,2011,402),lambda c:prepare(c,2012,402,source="walk_in"),"23P01",
         booking_oracle(402,2011,2012),expected_constraint="allocation_no_overlap")
    race("exact: rollback permits contender",lambda c:prepare(c,2021,403),lambda c:prepare(c,2022,403),"00000",
         booking_oracle(403,2022,2021),rollback=True)
    race("exact: maintenance wins",lambda c:maintenance(c,2031,404),lambda c:prepare(c,2032,404),"23P01",
         lambda c,r:{"pass":count_claims(c,404)==1 and val(c,"SELECT count(*) FROM db04_design.room_allocations WHERE maintenance_id=2031")==1 and state(c,2032) is None},
         expected_constraint="allocation_no_overlap")
    race("exact: reservation wins over maintenance",lambda c:prepare(c,2041,405),lambda c:maintenance(c,2042,405),"23P01",
         lambda c,r:{"pass":count_claims(c,405)==1 and state(c,2041)[0]=="preparing" and val(c,"SELECT count(*) FROM db04_design.maintenance_blocks WHERE id=2042")==0},
         expected_constraint="allocation_no_overlap")
    with connect() as c: prepare(c,2051,406)
    first_deadline={}
    def first_activate(c):
        first_deadline["value"]=activate(c,2051)
    def same_deadline(c,r):
        s=state(c,2051)
        return {"deadline":str(s[2]),"pass":s[0]=="held" and s[2]==first_deadline["value"]==r["value"] and (s[2]-s[1]).total_seconds()==900 and count_claims(c,406)==1}
    race("exact: concurrent activation replay",first_activate,lambda c:activate(c,2051),"00000",same_deadline)
    race("exact: expiry contender before active deadline",lambda c:lockroom(c,406),lambda c:expiry(c,2051),"00000",
         lambda c,r:{"pass":r["value"] is False and state(c,2051)[0]=="held" and count_claims(c,406)==1})

    # Real elapsed wall clock with shortened durations in this disposable
    # process only. Derive function text from exact source, check two substitutions.
    with connect() as c:
        ddl=(ROOT/"02-reservation-inventory.sql").read_text()
        guard=ddl[ddl.index("CREATE FUNCTION db04_design.reservation_guard()"):ddl.index("CREATE TRIGGER reservation_guard")]
        require(guard.count("t+interval '2 minutes'")==1 and guard.count("NEW.duration_seconds:=900;")==1,"timing source drift")
        guard=guard.replace("CREATE FUNCTION","CREATE OR REPLACE FUNCTION",1).replace("t+interval '2 minutes'","t+interval '8 seconds'").replace("NEW.duration_seconds:=900;","NEW.duration_seconds:=6;")
        c.execute(guard)
        prepare(c,2061,407)
        prepare(c,2071,408)
    REPORT["accelerated_variant"]={"preparation_seconds":8,"hold_seconds":6,"only_function_constants_changed":True}
    # Activation starts before deadline but waits on room lock across it.
    race("accelerated: activation waits beyond preparation expiry",lambda c:lockroom(c,407),lambda c:activate(c,2061),"23514",
         lambda c,r:{"pass":state(c,2061)[0]=="preparing" and state(c,2061)[2] is None and count_claims(c,407)==1},
         after_block=lambda m:wait_due(m,2061,"preparation_expires_at"),expected_constraint="reservation_activation_guard")
    with connect() as c:
        require(expiry(c,2061) is True,"abandoned preparation not released")
        require(expiry(c,2061) is False,"second expiry not idempotent")
        prepare(c,2062,407)
    with connect(True) as c:
        REPORT["scenarios"].append({"name":"accelerated: abandoned preparation released and reused","pass":state(c,2061)[0]=="expired" and state(c,2062)[0]=="preparing" and count_claims(c,407)==1})
    # Fresh fixture, since previous timing tests may have exhausted 2071.
    with connect() as c: prepare(c,2081,409)
    with connect() as c:
        deadline=activate(c,2081)
        require((state(c,2081)[2]-state(c,2081)[1]).total_seconds()==6,"short variant not installed")
    with connect(True) as c: wait_due(c,2081,"expires_at")
    with connect() as c:
        expect_error(c,lambda:prepare(c,2082,409),"23P01","allocation_no_overlap")
        require(state(c,2081)[2]==deadline,"deadline changed")
    def release_due(c):
        require(expiry(c,2081) is True,"due expiry failed")
    race("accelerated: due active hold released before competing reuse",release_due,lambda c:prepare(c,2082,409),"00000",
         lambda c,r:{"pass":state(c,2081)[0]=="expired" and state(c,2081)[3] is None and state(c,2082)[0]=="preparing" and count_claims(c,409)==1})
    with connect() as c: prepare(c,2091,410)
    with connect() as c: old=activate(c,2091)
    with connect(True) as c: wait_due(c,2091,"expires_at")
    with connect() as c:
        replay=activate(c,2091)
        require(replay==old and val(c,"SELECT clock_timestamp()>=%s",(old,)),"late replay reset")
        require(expiry(c,2091),"due cleanup failed")
    REPORT["scenarios"].append({"name":"accelerated: delayed response/replay does not extend elapsed deadline","pass":True})
    # Restore exact source function before exit, no fixture override survives.
    with connect() as c:
        ddl=(ROOT/"02-reservation-inventory.sql").read_text()
        guard=ddl[ddl.index("CREATE FUNCTION db04_design.reservation_guard()"):ddl.index("CREATE TRIGGER reservation_guard")]
        c.execute(guard.replace("CREATE FUNCTION","CREATE OR REPLACE FUNCTION",1))
        require("NEW.duration_seconds:=900;" in val(c,"SELECT pg_get_functiondef('db04_design.reservation_guard()'::regprocedure)"),"exact guard not restored")
    REPORT["exact_guard_restored"]=True

try:
    run()
    REPORT["passed"]=len(REPORT["scenarios"])==11 and all(x.get("pass") for x in REPORT["scenarios"])
except Exception as e:
    REPORT["error"]=repr(e)
finally:
    OUT.parent.mkdir(parents=True,exist_ok=True)
    OUT.write_text(json.dumps(REPORT,indent=2,default=str)+"\n")
    print(OUT.read_text())
if not REPORT["passed"]:
    raise SystemExit(1)
print("DB04_B_RACES_PASS 11/11")
