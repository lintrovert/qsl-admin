package main

import (
	"fmt"
	"os"
	"path/filepath"
	"strings"
	"testing"
)

func TestEarlierVersionsAndRestart(t *testing.T) {
	for v := 1; v <= 4; v++ {
		t.Run(fmt.Sprintf("PHPv%d", v), func(t *testing.T) {
			tmp := t.TempDir()
			src := filepath.Join(tmp, "src")
			out := filepath.Join(tmp, "out")
			must(os.MkdirAll(src, 0700))
			db := openDB(filepath.Join(src, "manager.sqlite"), false)
			paths := []string{"schema.sql", "print-schema.sql", "002-member-recovery.sql", "003-recovery-email.sql", "004-scan.sql"}
			for _, name := range paths[:v+1] {
				raw, e := files.ReadFile("sql/" + name)
				must(e)
				exec(db, string(raw))
			}
			exec(db, fmt.Sprintf("PRAGMA user_version=%d", v))
			exec(db, "INSERT INTO users(username,display_name,role,password_hash) VALUES('staff','测试员','admin','fixture')")
			exec(db, "INSERT INTO stations(callsign,created_at) VALUES('TEST1A',?)", ts())
			exec(db, "INSERT INTO members(username,callsign,created_at,password_hash,status,proof,mime) VALUES('member','TEST2B',?,'fixture','approved',?,'image/png')", ts(), []byte{1, 2, 3, 0, 255})
			exec(db, "INSERT INTO cards(station_id,peer_call,direction,card_date,status,code,created_at,updated_at,request_key) VALUES(1,'TEST2B','in','2026-11-21','received','TEST2B-20261121-0001',?,?,?)", ts(), ts(), random(16))
			exec(db, "INSERT INTO label_issues(peer_call,card_date,serial,revision,code,state,card_id) VALUES('TEST2B','2026-11-21',1,1,'TEST2B-20261121-0001','issued',1)")
			must(db.Close())
			migrate(src, out)
			for range 3 {
				s := openDesk(out, false)
				if str(card(s.db, 1), "code") != "TEST2B-20261121-0001" || count(s.db, "SELECT count(*) FROM label_issues") != 1 || count(s.db, "SELECT length(proof) FROM members WHERE id=1") != 5 {
					t.Fatal("重复启动改变了旧记录")
				}
				s.close()
			}
		})
	}
}
func TestExportAndNoSensitiveFields(t *testing.T) {
	s := testDesk(t)
	s.seedDemo()
	a := siteTest(t, s)
	a.login("demo", "73Desk-demo!", "admin")
	exec(s.db, "UPDATE cards SET address='SECRET addr',recipient='SECRET recipient',notes='SECRET notes'")
	b := string(a.get("export?station_id=1&direction=in&from=2000-01-01").([]byte))
	n := count(s.db, "SELECT count(*) FROM cards WHERE station_id=1 AND direction='in'")
	if int64(strings.Count(b, "\n")) != n+1 || strings.Contains(b, "SECRET") {
		t.Fatal("导出范围有误")
	}
}
