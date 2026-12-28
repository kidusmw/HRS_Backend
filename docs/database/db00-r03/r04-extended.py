#!/usr/bin/env python3
"""Local, synthetic R04 qualification. Never run against Neon or production."""
import argparse
import hashlib
import json
import os
import threading
import time
from pathlib import Path
import psycopg
from psycopg.conninfo import conninfo_to_dict

def main():
    p=argparse.ArgumentParser()
    p.add_argument("--output", required=True)
    p.add_argument("--restore", action="store_true")
    args=p.parse_args()
    dsn=os.environ["STAYFINDER_DB00_R03_URL"]
    opt=conninfo_to_dict(dsn)
    assert opt.get("host")=="127.0.0.1" and opt.get("port")=="5432" and opt.get("dbname")=="stayfinder_qualification"
    report={"mode":"restore" if args.restore else "extended","scenarios":[]}
    def connect(auto=False,db="stayfinder_qualification"):
        c=psycopg.connect(dsn,dbname=db,autocommit=auto,connect_timeout=5)
        if not auto:
            c.execute("SET TRANSACTION ISOLATION LEVEL READ COMMITTED")
            c.execute("SET LOCAL search_path=db00_r02,public")
            c.execute("SET LOCAL statement_timeout='15s'")
            c.execute("SET LOCAL idle_in_transaction_session_timeout='25s'")
        return c
    def q(c,s,*v): return c.execute(s,v)
    def val(c,s,*v): return q(c,s,*v).fetchone()[0]
    def add(name,passed,**evidence):
        report["scenarios"].append({"name":name,"pass":bool(passed),**evidence})
    def reject(name,sql,expected):
        with connect() as c:
            state="00000"
            try: q(c,sql); c.commit()
            except psycopg.Error as e: state=e.sqlstate; c.rollback()
        add(name,state==expected,sqlstate=state,expected=expected)
    def hold(c,i,room,expiry="1 hour"):
        q(c,"INSERT INTO reservations(id,hotel_id,room_id,check_in,check_out,status,hold_expires_at,total_minor,currency,allocation_id) VALUES(%s,1,%s,'2027-07-01','2027-07-03','held',clock_timestamp()+%s::interval,1000,'ETB',%s)",i,room,expiry,i)
        q(c,"INSERT INTO room_allocations(id,hotel_id,room_id,starts_on,ends_on,reservation_id) VALUES(%s,1,%s,'2027-07-01','2027-07-03',%s)",i,room,i)
    def capture(c,i):
        q(c,"INSERT INTO payment_attempts VALUES(%s,1,%s,'chapa',%s,1000,'ETB','pending')",i,i,f"extended-attempt-{i}")
        q(c,"INSERT INTO payment_captures(id,payment_attempt_id,hotel_id,reservation_id,provider,provider_capture_reference,amount_minor,currency,captured_at) VALUES(%s,%s,1,%s,'chapa',%s,1000,'ETB',clock_timestamp())",i,i,i,f"extended-capture-{i}")
    def accept(c,i):
        q(c,"UPDATE reservations SET accepted_capture_id=%s,status='confirmed' WHERE id=%s",i,i)
        q(c,"UPDATE payment_captures SET accepted_at=clock_timestamp() WHERE id=%s",i)
    def expire(c,i):
        row=q(c,"SELECT id FROM reservations WHERE id=%s FOR UPDATE",i).fetchone()
        assert row
        count=q(c,"UPDATE reservations SET status='expired',allocation_id=NULL WHERE id=%s AND status='held' AND hold_expires_at<=clock_timestamp()",i).rowcount
        if count: q(c,"DELETE FROM room_allocations WHERE reservation_id=%s",i)
        return count
    def booking_state(c,i):
        st,ac=q(c,"SELECT status,accepted_capture_id FROM db00_r02.reservations WHERE id=%s",i).fetchone()
        return {"status":st,"accepted_capture_id":ac,"claims":val(c,"SELECT count(*) FROM db00_r02.room_allocations WHERE reservation_id=%s",i),"capture_count":val(c,"SELECT count(*) FROM db00_r02.payment_captures WHERE reservation_id=%s",i),"recovery_count":val(c,"SELECT count(*) FROM db00_r02.financial_recovery WHERE capture_id=%s",i)}
    def race(name,first,second,expected,oracle):
        a,b,m=connect(),connect(),connect(True)
        t=None; out={}
        try:
            pids=[c.info.backend_pid for c in (a,b,m)]
            assert len(set(pids))==3
            first(a)
            def run():
                try: out["value"]=second(b); b.commit(); out["state"]="00000"
                except psycopg.Error as e: out["state"]=e.sqlstate; b.rollback()
                except Exception as e: out["state"]=type(e).__name__; b.rollback()
            t=threading.Thread(target=run,daemon=True); t.start()
            deadline=time.monotonic()+5; blockers=[]
            while time.monotonic()<deadline and t.is_alive():
                blockers=val(m,"SELECT pg_blocking_pids(%s)",pids[1])
                if pids[0] in blockers: break
                time.sleep(.05)
            a.commit(); t.join(18)
            if t.is_alive(): b.cancel(); t.join(5); raise RuntimeError("contender timeout")
            post=oracle(m)
            add(name,pids[0] in blockers and out.get("state")==expected and post["pass"],pids=pids,blockers=blockers,contender=out,expected=expected,postcondition=post)
        finally:
            a.close()
            if t is not None and t.is_alive(): b.cancel(); t.join(5)
            b.close(); m.close()
    try:
        if args.restore:
            with connect(True) as a, connect(True,"stayfinder_restore") as b:
                tables=[r[0] for r in q(a,"SELECT tablename FROM pg_tables WHERE schemaname='db00_r02' ORDER BY 1")]
                assert len(tables)==10
                from psycopg import sql
                def snapshot(c):
                    data={}
                    for t in tables:
                        query=sql.SQL("SELECT count(*),md5(coalesce(string_agg(row_to_json(x)::text, E'\\n' ORDER BY row_to_json(x)::text),'')) FROM {} x").format(sql.Identifier("db00_r02",t))
                        data[t]=list(c.execute(query).fetchone())
                    data["money"]=[str(x) for x in q(c,"SELECT (SELECT coalesce(sum(amount_minor),0) FROM db00_r02.payment_captures),(SELECT coalesce(sum(amount_minor),0) FROM db00_r02.refunds WHERE state='succeeded')").fetchone()]
                    data["schema_objects"]=[val(c,"SELECT count(*) FROM pg_constraint WHERE connamespace='db00_r02'::regnamespace"),val(c,"SELECT count(*) FROM pg_trigger WHERE NOT tgisinternal AND tgrelid IN (SELECT oid FROM pg_class WHERE relnamespace='db00_r02'::regnamespace)")]
                    return data
                aa,bb=snapshot(a),snapshot(b)
                add("dump restore counts, row digests, money and constraint counts",aa==bb,source=aa,restored=bb)
                state="00000"
                try: q(b,"UPDATE db00_r02.payment_captures SET amount_minor=2 WHERE id=101")
                except psycopg.Error as e: state=e.sqlstate
                add("restored capture immutability",state=="23514",sqlstate=state)
                state="00000"
                try: q(b,"UPDATE db00_r02.reservations SET status='expired',allocation_id=NULL WHERE id=105")
                except psycopg.Error as e: state=e.sqlstate
                s=booking_state(b,105)
                add("restored early-expiry guard",state=="23514" and s["status"]=="held" and s["claims"]==1,sqlstate=state,postcondition=s)
        else:
            with connect() as c:
                report["version"]=val(c,"SELECT version()")
                for i in range(101,113): q(c,"INSERT INTO rooms VALUES(%s,1)",i)
                for i,expiry in ((101,"-1 minute"),(102,"1 hour"),(103,"1 hour"),(104,"1 hour"),(105,"1 hour")):
                    hold(c,i,i,expiry); capture(c,i)
                q(c,"CREATE TABLE db00_r02.r03_deadlock_probe (id integer PRIMARY KEY, value integer NOT NULL)")
                q(c,"INSERT INTO db00_r02.r03_deadlock_probe VALUES(1,0),(2,0)")
            def expired(m):
                s=booking_state(m,101); s["pass"]=s=={"status":"expired","accepted_capture_id":None,"claims":0,"capture_count":1,"recovery_count":1}; return s
            race("expiry wins, late capture retained",lambda c:expire(c,101),lambda c:accept(c,101),"23514",expired)
            def confirmed(m):
                s=booking_state(m,102); s["pass"]=s=={"status":"confirmed","accepted_capture_id":102,"claims":1,"capture_count":1,"recovery_count":1}; return s
            race("acceptance wins, expiry command no-op",lambda c:accept(c,102),lambda c:expire(c,102),"00000",confirmed)
            # Force two lock holders to request each other's row.
            a,b,m=connect(),connect(),connect(True)
            outcomes={}; threads=[]
            try:
                pids=[c.info.backend_pid for c in (a,b,m)]
                q(a,"UPDATE r03_deadlock_probe SET value=value+1 WHERE id=1")
                q(b,"UPDATE r03_deadlock_probe SET value=value+1 WHERE id=2")
                barrier=threading.Barrier(2)
                def conflict(c,label,row):
                    try:
                        barrier.wait(timeout=5)
                        q(c,"UPDATE r03_deadlock_probe SET value=value+1 WHERE id=%s",row)
                        c.commit(); outcomes[label]="00000"
                    except psycopg.Error as e: outcomes[label]=e.sqlstate; c.rollback()
                    except Exception as e: outcomes[label]=type(e).__name__; c.rollback()
                threads=[threading.Thread(target=conflict,args=(a,"a",2),daemon=True),threading.Thread(target=conflict,args=(b,"b",1),daemon=True)]
                for t in threads:t.start()
                for t in threads:t.join(18)
                assert not any(t.is_alive() for t in threads)
                before=[r[0] for r in q(m,"SELECT value FROM db00_r02.r03_deadlock_probe ORDER BY id")]
                add("deadlock victim rolls back whole transaction",len(set(pids))==3 and sorted(outcomes.values())==["00000","40P01"] and before==[1,1],pids=pids,outcomes=outcomes,values=before)
                with connect() as retry:
                    q(retry,"UPDATE r03_deadlock_probe SET value=value+1 WHERE id=1")
                    q(retry,"UPDATE r03_deadlock_probe SET value=value+1 WHERE id=2")
                after=[r[0] for r in q(m,"SELECT value FROM db00_r02.r03_deadlock_probe ORDER BY id")]
                add("bounded retry replays victim in canonical order",after==[2,2],values=after)
            finally:
                for c in (a,b,m):c.close()
            # Capture is already committed; simulate failed fulfillment after first write.
            with connect() as c:
                q(c,"UPDATE reservations SET status='confirmed',accepted_capture_id=103 WHERE id=103")
                c.rollback()
            with connect(True) as m:
                s=booking_state(m,103)
                balance=val(m,"SELECT outstanding_minor FROM db00_r02.unaccepted_capture_balances WHERE capture_id=103")
                add("failed fulfillment preserves committed capture and work",s["status"]=="held" and s["capture_count"]==1 and s["recovery_count"]==1 and balance==1000,postcondition=s,outstanding_minor=str(balance))
            # Canonical refund on cancelled booking: complete real state changes.
            with connect() as c:
                accept(c,104)
                q(c,"UPDATE reservations SET status='cancelled',allocation_id=NULL WHERE id=104")
                q(c,"DELETE FROM room_allocations WHERE reservation_id=104")
                q(c,"INSERT INTO refunds(id,capture_id,currency,amount_minor,operation_key,state) VALUES(104,104,'ETB',1000,'extended-refund-104','requested')")
                q(c,"UPDATE refunds SET state='succeeded',outcome_reference='extended-provider-104',resolved_at=clock_timestamp() WHERE id=104")
            with connect(True) as m:
                s=booking_state(m,104)
                amount=val(m,"SELECT amount_minor FROM db00_r02.refunds WHERE id=104 AND state='succeeded'")
                add("cancel release then full refund",s["status"]=="cancelled" and s["claims"]==0 and amount==1000,postcondition=s,refund_minor=amount)
            reject("capture deletion denied","DELETE FROM payment_captures WHERE id=104","23514")
            reject("successful refund deletion denied","DELETE FROM refunds WHERE id=104","23514")
            # Example restricted role, deliberately not a complete production privilege policy.
            with connect() as c:
                q(c,"CREATE ROLE db00_r03_app NOLOGIN NOSUPERUSER NOCREATEDB NOCREATEROLE NOREPLICATION")
                q(c,"REVOKE ALL ON SCHEMA db00_r02 FROM PUBLIC")
                q(c,"GRANT USAGE ON SCHEMA db00_r02 TO db00_r03_app")
                q(c,"GRANT SELECT ON ALL TABLES IN SCHEMA db00_r02 TO db00_r03_app")
                q(c,"GRANT UPDATE(status) ON reservations TO db00_r03_app")
            for name,sql in (("app cannot alter financial table","ALTER TABLE payment_captures DISABLE TRIGGER USER"),("app cannot truncate captures","TRUNCATE payment_captures"),("app cannot mutate capture amount","UPDATE payment_captures SET amount_minor=1 WHERE id=101"),("app cannot delete refund","DELETE FROM refunds WHERE id=104")):
                with connect() as c:
                    q(c,"SET LOCAL ROLE db00_r03_app")
                    assert val(c,"SELECT count(*) FROM payment_captures")>=5
                    try: q(c,sql); state="00000"
                    except psycopg.Error as e: state=e.sqlstate
                    c.rollback()
                    add(name,state=="42501",sqlstate=state)
            # R04: same direct bypass as R03-C-G01, now rejected by database.
            with connect() as c:
                state="00000"
                try:
                    q(c,"UPDATE reservations SET status='expired',allocation_id=NULL WHERE id=105")
                    q(c,"DELETE FROM room_allocations WHERE reservation_id=105")
                    q(c,"SET CONSTRAINTS ALL IMMEDIATE")
                except psycopg.Error as e: state=e.sqlstate
                c.rollback()
            with connect(True) as m:
                s=booking_state(m,105)
                add("R03-C-G01 early expiry rejected and claim retained",state=="23514" and s["status"]=="held" and s["claims"]==1,sqlstate=state,postcondition=s)
            with connect() as c:
                hold(c,106,106,"-1 minute")
                hold(c,107,107,"1 hour")
            with connect() as c:
                q(c,"UPDATE reservations SET status='expired',allocation_id=NULL WHERE id=106")
                q(c,"DELETE FROM room_allocations WHERE reservation_id=106")
                q(c,"UPDATE reservations SET status='cancelled',allocation_id=NULL WHERE id=107")
                q(c,"DELETE FROM room_allocations WHERE reservation_id=107")
            with connect(True) as m:
                s=booking_state(m,106)
                add("due direct expiry releases claim",s["status"]=="expired" and s["claims"]==0,postcondition=s)
                s=booking_state(m,107)
                add("legitimate early cancellation releases claim",s["status"]=="cancelled" and s["claims"]==0,postcondition=s)
            # The transaction begins before expiry, but the transition happens after it.
            # This distinguishes clock_timestamp() from transaction-stable now().
            with connect() as c: hold(c,108,108,"3 seconds")
            with connect() as c:
                before=val(c,"SELECT transaction_timestamp()<hold_expires_at FROM reservations WHERE id=108")
                q(c,"SELECT pg_sleep(greatest(0,extract(epoch FROM hold_expires_at-clock_timestamp())+0.1)) FROM reservations WHERE id=108")
                q(c,"UPDATE reservations SET status='expired',allocation_id=NULL WHERE id=108")
                q(c,"DELETE FROM room_allocations WHERE reservation_id=108")
            with connect(True) as m:
                s=booking_state(m,108)
                add("wall clock expiry in transaction begun before deadline",before and s["status"]=="expired" and s["claims"]==0,transaction_started_before_deadline=before,postcondition=s)
            # Keep restore scope equivalent to the original ten-table prototype.
            with connect() as c:
                q(c,"ALTER TABLE r03_deadlock_probe SET SCHEMA public")
    except Exception as e:
        report["error"]={"type":type(e).__name__,"sqlstate":getattr(e,"sqlstate",None),"detail":str(e)[:500]}
    expected=3 if args.restore else 16
    report["passed"]=len(report["scenarios"])==expected and all(s["pass"] for s in report["scenarios"]) and "error" not in report
    Path(args.output).write_text(json.dumps(report,indent=2)+"\n")
    print(json.dumps(report,indent=2))
    return 0 if report["passed"] else 1
if __name__=="__main__":
    raise SystemExit(main())
