#!/usr/bin/env python3
"""R03 CI runner: synthetic fixtures only; three independent connections per race."""
import argparse
import json
import os
import secrets
import sys
import threading
import time
from datetime import datetime, timezone
from pathlib import Path

import psycopg
from psycopg.conninfo import conninfo_to_dict

def now():
    return datetime.now(timezone.utc).isoformat()

def main():
    parser=argparse.ArgumentParser()
    parser.add_argument("--target", choices=("neon",), required=True)
    parser.add_argument("--output", required=True)
    args=parser.parse_args()
    report={"target":args.target,"started_at":now(),"scenarios":[]}
    try:
        dsn=os.environ["STAYFINDER_DB00_R03_URL"]
        opt=conninfo_to_dict(dsn)
        assert opt.get("dbname")=="stayfinder_qualification"
        assert opt.get("user")=="stayfinder_r03_ci"
        if args.target=="local":
            assert opt.get("host")=="127.0.0.1" and opt.get("port")=="5432"
        else:
            assert opt.get("host")=="ep-calm-dust-bn2clllo.c-10.us-east-2.aws.neon.tech"
            assert opt.get("sslmode") in ("require","verify-ca","verify-full")
        def connect(auto=False):
            c=psycopg.connect(dsn,autocommit=auto,connect_timeout=10,application_name="stayfinder-r03-ci")
            if not auto:
                c.execute("SET TRANSACTION ISOLATION LEVEL READ COMMITTED")
                c.execute("SET LOCAL search_path=db00_r04,public")
                c.execute("SET LOCAL statement_timeout='15s'")
                c.execute("SET LOCAL idle_in_transaction_session_timeout='25s'")
            return c
        def q(c,s,*p): return c.execute(s,p)
        def val(c,s,*p): return q(c,s,*p).fetchone()[0]
        base=10**11+secrets.randbelow(8*10**11)
        report["fixture_base"]=base
        def hold(c,i,room,start="2027-06-01",end="2027-06-03"):
            q(c,"INSERT INTO reservations(id,hotel_id,room_id,check_in,check_out,status,hold_expires_at,total_minor,currency,allocation_id) VALUES(%s,1,%s,%s,%s,'held',clock_timestamp()+interval '1 hour',1000,'ETB',%s)",i,room,start,end,i)
            q(c,"INSERT INTO room_allocations(id,hotel_id,room_id,starts_on,ends_on,reservation_id) VALUES(%s,1,%s,%s,%s,%s)",i,room,start,end,i)
        def capture(c,i):
            q(c,"INSERT INTO payment_attempts VALUES(%s,1,%s,'chapa',%s,1000,'ETB','pending')",i,i,f"r03-attempt-{i}")
            q(c,"INSERT INTO payment_captures(id,payment_attempt_id,hotel_id,reservation_id,provider,provider_capture_reference,amount_minor,currency,captured_at) VALUES(%s,%s,1,%s,'chapa',%s,1000,'ETB',clock_timestamp())",i,i,i,f"r03-capture-{i}")
        def accept(c,i):
            q(c,"UPDATE reservations SET accepted_capture_id=%s,status='confirmed' WHERE id=%s",i,i)
            q(c,"UPDATE payment_captures SET accepted_at=clock_timestamp() WHERE id=%s",i)
        def refund(c,i,cap,amount):
            q(c,"INSERT INTO refunds(id,capture_id,currency,amount_minor,operation_key,state) VALUES(%s,%s,'ETB',%s,%s,'requested')",i,cap,amount,f"r03-refund-{i}")
        def checkin(c,i): q(c,"UPDATE reservations SET status='checked_in' WHERE id=%s",i)
        def race(name,first,second,expected,oracle):
            rec={"name":name,"expected":expected,"started_at":now()}
            a=b=m=t=None
            result={}
            try:
                a,b,m=connect(),connect(),connect(True)
                rec["proxy_backend_ids"]=[c.info.backend_pid for c in (a,b,m)]
                pa,pb,pm=[val(c,"SELECT pg_backend_pid()") for c in (a,b,m)]
                rec["backend_pids"]=[pa,pb,pm]
                assert len({pa,pb,pm})==3
                first(a)
                def contend():
                    result["started_at"]=now()
                    try:
                        second(b)
                        b.commit()
                        result["sqlstate"]="00000"
                    except psycopg.Error as e:
                        result["sqlstate"]=e.sqlstate or "NO_SQLSTATE"
                        b.rollback()
                    except Exception as e:
                        result["sqlstate"]=type(e).__name__
                        b.rollback()
                    finally:
                        result["finished_at"]=now()
                t=threading.Thread(target=contend,daemon=True)
                t.start()
                deadline=time.monotonic()+5
                blockers=[]
                while time.monotonic()<deadline and t.is_alive():
                    blockers=val(m,"SELECT pg_blocking_pids(%s)",pb)
                    if pa in blockers: break
                    time.sleep(.05)
                rec["observed_blockers"]=blockers
                rec["overlap_proven"]=pa in blockers
                a.commit()
                t.join(18)
                if t.is_alive():
                    b.cancel()
                    t.join(5)
                    raise RuntimeError("contender timeout")
                rec["contender"]=result
                rec["postcondition"]=oracle(m)
                rec["pass"]=bool(rec["overlap_proven"] and result.get("sqlstate")==expected and rec["postcondition"]["pass"])
            except Exception as e:
                rec["pass"]=False
                rec["error_type"]=type(e).__name__
                rec["sqlstate"]=getattr(e,"sqlstate",None)
            finally:
                if a is not None: a.close()
                if t is not None and t.is_alive() and b is not None:
                    b.cancel()
                    t.join(5)
                if b is not None: b.close()
                if m is not None: m.close()
                rec["finished_at"]=now()
                report["scenarios"].append(rec)
        with connect() as c:
            report["version"]=val(c,"SELECT version()")
            report["isolation"]=val(c,"SHOW transaction_isolation")
            assert report["isolation"]=="read committed"
            assert val(c,"SELECT count(*) FROM hotels WHERE id=1")==1
            for n in range(1,6): q(c,"INSERT INTO rooms(id,hotel_id) VALUES(%s,1)",base+n)
            for n,room in ((11,2),(12,3),(13,4)):
                hold(c,base+n,base+room)
                capture(c,base+n)
            for n,start,end in ((14,"2027-06-01","2027-06-03"),(15,"2027-06-03","2027-06-05")):
                hold(c,base+n,base+5,start,end)
                capture(c,base+n)
                accept(c,base+n)
        def booking(c):
            n=val(c,"SELECT count(*) FROM db00_r04.room_allocations WHERE room_id=%s",base+1)
            r=val(c,"SELECT count(*) FROM db00_r04.reservations WHERE id IN (%s,%s)",base+21,base+22)
            return {"allocations":n,"reservations":r,"pass":n==r==1}
        race("overlapping room allocation",lambda c:hold(c,base+21,base+1),lambda c:hold(c,base+22,base+1),"23P01",booking)
        def cap(c):
            n,total=q(c,"SELECT count(*),coalesce(sum(amount_minor),0) FROM db00_r04.refunds WHERE capture_id=%s AND state<>'failed'",base+11).fetchone()
            return {"refunds":n,"reserved_minor":int(total),"pass":n==1 and total==600}
        race("concurrent over-refund",lambda c:refund(c,base+31,base+11,600),lambda c:refund(c,base+32,base+11,600),"23514",cap)
        def settlement(c,n,expected,refunds):
            st,ac=q(c,"SELECT status,accepted_capture_id FROM db00_r04.reservations WHERE id=%s",base+n).fetchone()
            count=val(c,"SELECT count(*) FROM db00_r04.refunds WHERE capture_id=%s",base+n)
            return {"status":st,"accepted_capture_id":ac,"refunds":count,"pass":st==expected and count==refunds and ac==(base+n if expected=="confirmed" else None)}
        race("acceptance wins against full refund",lambda c:accept(c,base+12),lambda c:refund(c,base+33,base+12,1000),"23514",lambda c:settlement(c,12,"confirmed",0))
        race("refund reservation wins against acceptance",lambda c:refund(c,base+34,base+13,100),lambda c:accept(c,base+13),"23514",lambda c:settlement(c,13,"held",1))
        def occupancy(c):
            n=val(c,"SELECT count(*) FROM db00_r04.reservations WHERE room_id=%s AND status='checked_in'",base+5)
            return {"checked_in":n,"pass":n==1}
        race("concurrent physical occupancy",lambda c:checkin(c,base+14),lambda c:checkin(c,base+15),"23505",occupancy)
    except Exception as e:
        report["setup_error"]={"type":type(e).__name__,"sqlstate":getattr(e,"sqlstate",None)}
    report["finished_at"]=now()
    report["passed"]=len(report["scenarios"])==5 and all(s["pass"] for s in report["scenarios"]) and "setup_error" not in report
    Path(args.output).write_text(json.dumps(report,indent=2)+"\n")
    print(json.dumps(report,indent=2))
    return 0 if report["passed"] else 1

if __name__=="__main__":
    sys.exit(main())
