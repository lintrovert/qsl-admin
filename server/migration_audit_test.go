package main

import (
	"bytes"
	"context"
	"crypto/sha256"
	"mime/multipart"
	"net/http"
	"net/http/httptest"
	"os"
	"path/filepath"
	"strings"
	"testing"
	"time"
)

func TestRefuseIncompletePHPBackup(t *testing.T) {
	for name, stmt := range map[string]string{
		"table":     "DROP TABLE label_reprint_cards",
		"column":    "ALTER TABLE cards DROP COLUMN reply",
		"unique":    "DROP INDEX label_serial_in_use",
		"predicate": "DROP INDEX label_batch_positions; CREATE UNIQUE INDEX label_batch_positions ON label_issues(batch_id,position) WHERE state='reserved'",
		"route":     `DELETE FROM settings WHERE name='bailian';INSERT INTO settings(name,value) VALUES('ai_routes','{"agent":"","scan":"bailian"}')`,
		"photo":     `INSERT INTO scan_batches(id,actor_id,expires,draft) VALUES('11111111111111111111111111111111',1,4102444800,'{"items":[{"photos":[0],"rows":[]}]}')`,
		"reading":   `INSERT INTO scan_batches(id,actor_id,expires,reading_until,draft) VALUES('33333333333333333333333333333333',1,4102444800,4102444800,'{}')`,
		"receipt":   `INSERT INTO scan_batches(id,actor_id,expires,draft,result) VALUES('22222222222222222222222222222222',1,4102444800,'{}','[888]')`,
	} {
		t.Run(name, func(t *testing.T) {
			dir := t.TempDir()
			src, dest := filepath.Join(dir, "old"), filepath.Join(dir, "new")
			legacyFixture(src)
			file := filepath.Join(src, "manager.sqlite")
			db := openDB(file, false)
			exec(db, stmt)
			must(db.Close())
			before := sha256.Sum256(readRegular(file, 5<<20))
			expectError(t, func() { migrate(src, dest) })
			if before != sha256.Sum256(readRegular(file, 5<<20)) || fileExists(dest) {
				t.Fatal("失败时修改了原库或激活了新库")
			}
			entries, e := os.ReadDir(dir)
			must(e)
			if len(entries) != 1 {
				t.Fatal("失败时留下了临时副本")
			}
		})
	}
}
func TestMigrateInFlightCardsAndReceipts(t *testing.T) {
	dir := t.TempDir()
	src, dst := filepath.Join(dir, "v4"), filepath.Join(dir, "v5")
	legacyFixture(src)
	db := openDB(filepath.Join(src, "manager.sqlite"), false)
	draftID := strings.Repeat("a", 32)
	receiptID := strings.Repeat("b", 32)
	expiredID := strings.Repeat("c", 32)
	expiry := now() + 900
	image := samplePhoto()
	edited := M{"selected": true, "station_id": "1", "peer_call": "TEST6D/P", "qso_date": "2025-11-20", "qso_time": "18:15", "band": "20m", "mode": "FT8", "rst_received": "+04"}
	original := M{"peer_call": "TEST6D", "station_call": "TEST1A", "rst_received": "-04", "uncertain": []string{"rst_received"}}
	draft := M{"items": []M{
		{"photos": []int{0, 1}, "rows": []M{original}, "conversation": "do-not-copy"},
		{"photos": []int{2, 3}, "rows": []M{original}},
	}, "card_date": "2025-11-21", "edits": M{"1": M{"0": edited}}, "review": []any{edited}}
	exec(db, "INSERT INTO scan_batches(id,actor_id,expires,version,draft) VALUES(?,1,?,4,?)", draftID, expiry, jsonText(draft))
	exec(db, "INSERT INTO scan_batches(id,actor_id,expires,draft,result) VALUES(?,1,?,'{}','[1]')", receiptID, expiry)
	exec(db, "INSERT INTO scan_batches(id,actor_id,expires,draft) VALUES(?,1,?,'{}')", expiredID, now()-60)
	for i := 0; i < 4; i++ {
		exec(db, "INSERT INTO scan_images(batch,photo,bytes) VALUES(?,?,?)", draftID, i, image)
	}
	exec(db, "INSERT INTO scan_images(batch,photo,bytes) VALUES(?,0,?)", expiredID, image)
	exec(db, "INSERT INTO settings(name,value) VALUES(?,?)", "hota_state_"+edition, jsonText(M{"channel": "beta", "policy": "notify", "accept_push": true, "queue": "old-queue", "envelope": "do-not-copy"}))
	must(db.Close())
	migrate(src, dst)
	s := openDesk(dst, false)
	defer s.close()
	if count(s.db, "SELECT count(*) FROM scan_images") != 0 || count(s.db, "SELECT count(*) FROM capture_photos") != 4 || count(s.db, "SELECT count(*) FROM capture_batches") != 2 {
		t.Fatal("旧批次清理或恢复数量错误")
	}
	if str(s.updatePrefs(), "policy") != "notify" || !yes(s.updatePrefs(), "accept_push") || str(s.updatePrefs(), "channel") != "beta" || str(s.updatePrefs(), "queue") != "" || str(s.updatePrefs(), "envelope") != "" {
		t.Fatal("不应继承旧程序安装任务")
	}
	a := siteTest(t, s)
	a.login("tester", "migrate-demo-73", "admin")
	a.post("accounts", M{"username": "second", "password": "second-demo!", "display_name": "另一个账号"})
	other := siteTest(t, s)
	other.login("second", "second-demo!", "operator")
	other.send("GET", "scans/"+draftID+"/photos/1", nil, 404)
	route := "scans/" + draftID
	b := fields(a.get(route))
	items := list(b["items"])
	old := list(items[0]["rows"])[0]
	row := list(items[1]["rows"])[0]
	if num(b, "expires") != expiry || num(b, "revision") != 5 || !bytes.Equal(a.get(route+"/photos/3").([]byte), image) || num(items[1], "photo") != 2 || num(items[0], "sides") != 2 {
		t.Fatal("卡面顺序、保留时间或版次变化")
	}
	if str(old, "peer_call") != "TEST6D" || str(row, "peer_call") != "TEST6D/P" || str(row, "rst_received") != "+04" || num(row, "station_id") != 1 || yes(row, "selected") || strings.Contains(jsonText(b), "do-not-copy") {
		t.Fatal("校对结果覆盖了其他卡，或保留了旧授权")
	}
	a.send("POST", route+"/commit", M{"revision": 5, "confirm": true}, 409)
	a.send("POST", route+"/preview", b, 422)
	row["selected"] = true
	b["card_date"] = "2025-11-19"
	a.send("POST", route+"/preview", b, 422)
	b["card_date"] = time.Now().AddDate(0, 0, 2).Format(time.DateOnly)
	a.send("POST", route+"/preview", b, 422)
	b["card_date"] = "2025-11-21"
	offer := fields(a.post(route+"/preview", b))
	submit := M{"revision": offer["revision"], "confirm": true, "token": offer["token"]}
	a.post(route+"/commit", submit)
	a.post(route+"/commit", submit)
	if count(s.db, "SELECT count(*) FROM cards") != 2 || count(s.db, "SELECT count(*) FROM capture_photos") != 0 {
		t.Fatal("迁移后重复入账或卡面未清理")
	}
	if str(fields(a.get("scans/"+receiptID)), "result") != "[1]" {
		t.Fatal("已完成批次的入口丢失")
	}
}
func TestResubmitProofAfterMigration(t *testing.T) {
	s := testDesk(t)
	s.seedDemo()
	m := siteTest(t, s)
	m.login("member", "73Desk-demo!", "member")
	submit := func(c *webTest, want int) {
		body := new(bytes.Buffer)
		w := multipart.NewWriter(body)
		f, e := w.CreateFormFile("proof", "test.pdf")
		must(e)
		_, e = f.Write([]byte("%PDF-1.7\n% mock\n%%EOF"))
		must(e)
		must(w.Close())
		req := httptest.NewRequest("POST", "http://127.0.0.1/api/mine/proof", body)
		req.Header.Set("Content-Type", w.FormDataContentType())
		req.Header.Set("X-Desk-Request", "1")
		req.Header.Set("X-CSRF-Token", c.csrf)
		req.AddCookie(c.cookie)
		res := httptest.NewRecorder()
		c.router.ServeHTTP(res, req)
		if res.Code != want {
			t.Fatalf("补交执照 expected %d, got %d", want, res.Code)
		}
	}
	before := count(s.db, "SELECT count(*) FROM requests")
	submit(m, 409)
	// 早期核准账号不一定有执照附件，不能强制这些账号改写已核准资料。
	id := number(m.post("requests", M{"station_id": 1, "quantity": 1, "recipient": "合成测试", "address": "示例路", "request_key": random(16)}))
	if id <= 0 {
		t.Fatal("已核准的老账号未能提交申请")
	}
	before++
	exec(s.db, "UPDATE members SET status='rejected',reason='补交资料',mime='image/jpeg',proof=? WHERE id=1", []byte("old"))
	submit(m, 200)
	submit(m, 409)
	admin := siteTest(t, s)
	admin.login("demo", "73Desk-demo!", "admin")
	submit(admin, 403)
	u := fields(fields(m.get("me"))["user"])
	if str(u, "status") != "pending" || str(u, "reason") != "" || str(u, "mime") != "application/pdf" || count(s.db, "SELECT count(*) FROM requests") != before {
		t.Fatal("补交应只替换本人资料并重新排队")
	}
	admin.post("members/1/review", M{"decision": "approved"})
	submit(m, 409)
}

func TestCommittedWALIncluded(t *testing.T) {
	d := t.TempDir()
	src, dst := filepath.Join(d, "old"), filepath.Join(d, "new")
	legacyFixture(src)
	db := openDB(filepath.Join(src, "manager.sqlite"), false)
	defer db.Close()
	exec(db, "PRAGMA journal_mode=WAL")
	exec(db, "PRAGMA wal_autocheckpoint=0")
	exec(db, "UPDATE cards SET notes='已提交至 WAL' WHERE id=1")
	migrate(src, dst)
	s := openDesk(dst, false)
	defer s.close()
	if str(card(s.db, 1), "notes") != "已提交至 WAL" {
		t.Fatal("迁移遗漏已提交的 WAL 数据")
	}
	expectError(t, func() { migrate(src, filepath.Join(src, "certificates", "invalid")) })
}

func TestCheckRejectsMissingConstraints(t *testing.T) {
	s := testDesk(t)
	verifyDirectory(s.dir, false)
	exec(s.db, "DROP INDEX verified_call")
	expectError(t, func() { verifyDirectory(s.dir, false) })
	out := openDB(filepath.Join(t.TempDir(), "target.sqlite"), false)
	defer out.Close()
	expectError(t, func() { transfer(s.db, out) })
	if !emptyTarget(out) {
		t.Fatal("源库结构异常不应在目标库建表")
	}
}
func TestOldLabelBatchAfterRenumber(t *testing.T) {
	s := testDesk(t)
	s.seedDemo()
	a := siteTest(t, s)
	a.login("demo", "73Desk-demo!", "admin")
	b := fields(a.post("labels", M{"station_id": 1, "peer_call": "TEST9DX", "direction": "out", "quantity": 4, "cards_each": 1, "card_date": "2025-11-21", "request_key": random(16)}))
	b = fields(a.post("labels/1/settle", M{"used": 3, "stamp": b["stamp"]}))
	id := num(list(b["items"])[0], "card_id")
	job := M{"kind": "card", "ids": []any{id}}
	job["stamp"] = fields(a.post("print/preview", job))["stamp"]
	job["confirm"] = true
	job["request_key"] = random(16)
	a.post("print/reissue", job)
	rows := list(fields(a.get("labels/1"))["items"])
	if len(rows) != 3 || num(rows[0], "card_id") != id || str(rows[0], "active_code") == str(rows[0], "code") {
		t.Fatal("换号后失去已核销卡片的来源记录")
	}
}
func TestMigratedModelHeaders(t *testing.T) {
	s := testDesk(t)
	for _, id := range []string{"mimo", "bailian", "deepseek"} {
		a := targetFor(s.db, s.dir, id, "agent", M{"key": "fixture-api"})
		s.client.Transport = transportFunc(func(r *http.Request) (*http.Response, error) {
			if r.URL.String() != providers[id].endpoint {
				t.Fatal("服务商地址错误")
			}
			if id == "mimo" {
				if r.Header.Get("api-key") != "fixture-api" || r.Header.Get("Authorization") != "" {
					t.Fatal("MiMo 应使用原 api-key 头")
				}
			} else if r.Header.Get("Authorization") != "Bearer fixture-api" || r.Header.Get("api-key") != "" {
				t.Fatal("其他模型应继续使用原认证头")
			}
			return fixtureResponse([]byte(`{"choices":[{"message":{"content":"OK"}}]}`)), nil
		})
		s.callAI(context.Background(), a, []M{{"role": "user", "content": "OK"}}, "")
	}
}
