package main

import (
	"bytes"
	"encoding/json"
	"fmt"
	"io"
	"mime/multipart"
	"net/http"
	"net/http/httptest"
	"strings"
	"testing"
)

type webTest struct {
	t      *testing.T
	router http.Handler
	cookie *http.Cookie
	csrf   string
}

func siteTest(t *testing.T, s *desk) *webTest { return &webTest{t: t, router: s.routes()} }
func (w *webTest) send(method, path string, data any, want int) any {
	w.t.Helper()
	mime := "application/json"
	raw := []byte(jsonText(data))
	if photos, ok := data.([][]byte); ok {
		body := new(bytes.Buffer)
		mw := multipart.NewWriter(body)
		must(mw.WriteField("duplex", "1"))
		for i, b := range photos {
			file, e := mw.CreateFormFile("photos", fmt.Sprintf("photo-%d.jpg", i))
			must(e)
			_, e = file.Write(b)
			must(e)
		}
		mw.Close()
		mime = mw.FormDataContentType()
		raw = body.Bytes()
	}
	req := httptest.NewRequest(method, "http://127.0.0.1/api/"+path, bytes.NewReader(raw))
	req.RemoteAddr = "127.0.0.1:12899"
	req.Header.Set("Origin", "http://127.0.0.1")
	req.Header.Set("Content-Type", mime)
	req.Header.Set("X-Desk-Request", "1")
	req.Header.Set("X-CSRF-Token", w.csrf)
	if w.cookie != nil {
		req.AddCookie(w.cookie)
	}
	out := httptest.NewRecorder()
	w.router.ServeHTTP(out, req)
	for _, token := range out.Result().Cookies() {
		w.cookie = token
	}
	if out.Code != want {
		w.t.Fatalf("%s %s expected %d got %d %s", method, path, want, out.Code, out.Body.String())
	}
	if !strings.HasPrefix(out.Header().Get("Content-Type"), "application/json") {
		return out.Body.Bytes()
	}
	var result M
	must(json.Unmarshal(out.Body.Bytes(), &result))
	if path == "me" {
		w.csrf = str(fields(result["data"]), "csrf")
	}
	return result["data"]
}
func (w *webTest) get(p string) any         { w.t.Helper(); return w.send("GET", p, nil, 200) }
func (w *webTest) post(p string, b any) any { w.t.Helper(); return w.send("POST", p, b, 200) }
func (w *webTest) login(name, password, role string) {
	w.t.Helper()
	w.post("login", M{"username": name, "password": password, "role": "admin", "type": "staff"})
	me := fields(w.get("me"))
	if str(fields(me["user"]), "role") != role || w.csrf == "" {
		w.t.Fatalf("%s 登录权限错误", role)
	}
}
func TestOneLoginAndPermissions(t *testing.T) {
	s := testDesk(t)
	s.seedDemo()
	a := siteTest(t, s)
	a.login("DEMO", "73Desk-demo!", "admin")
	member := siteTest(t, s)
	member.login("member", "73Desk-demo!", "member")
	for _, r := range []string{"accounts", "cards", "models", "updates", "scans", "database"} {
		member.send("GET", r, nil, 403)
	}
	member.get("mine")
	m := M{"username": "operator", "password": "demo-password!", "display_name": "测试员"}
	a.post("accounts", m)
	agent := siteTest(t, s)
	agent.login("operator", "demo-password!", "operator")
	agent.get("cards")
	agent.send("GET", "accounts", nil, 403)
	agent.csrf = "invalid"
	agent.send("POST", "stations", M{"callsign": "TEST4X"}, 403)
	a.post("accounts/2/toggle", M{"enabled": false})
	agent.send("GET", "overview", nil, 401)
	for _, name := range []string{"demo", "OPERATOR", "member"} {
		fresh := siteTest(t, s)
		fresh.send("POST", "register", M{"username": name, "password": "test-73desk-pass", "callsign": "TEST8A"}, 409)
	}
	a.send("POST", "accounts", M{"username": "Member", "password": "demo-password!", "display_name": "测试员"}, 409)
	old := newPassword("migrated-secret")
	exec(s.db, "INSERT INTO members(username,callsign,password_hash,created_at) VALUES(?,?,?,?)", "demo", "TEST8X", old, ts())
	oldMember := siteTest(t, s)
	oldMember.login("demo", "migrated-secret", "member")
	oldStaff := siteTest(t, s)
	oldStaff.login("demo", "73Desk-demo!", "admin")
	exec(s.db, "UPDATE members SET password_hash=? WHERE callsign='TEST8X'", newPassword("73Desk-demo!"))
	siteTest(t, s).send("POST", "login", M{"username": "demo", "password": "73Desk-demo!"}, 409)
	code := str(fields(member.post("recovery/issue", M{"current_password": "73Desk-demo!"})), "code")
	recovery := M{"username": "member", "code": code, "password": "new-password-01"}
	siteTest(t, s).post("recovery/reset", recovery)
	siteTest(t, s).send("POST", "recovery/reset", recovery, 422)
	member.send("GET", "mine", nil, 401)
	siteTest(t, s).login("member", "new-password-01", "member")
}
func TestOriginalLabelFlow(t *testing.T) {
	s := testDesk(t)
	s.seedDemo()
	a := siteTest(t, s)
	a.login("demo", "73Desk-demo!", "admin")
	item := M{"station_id": 1, "peer_call": "TEST9DX/P", "direction": "out", "quantity": 50, "cards_each": 2, "card_date": "2026-12-20", "request_key": random(16)}
	b := fields(a.post("labels", item))
	if len(list(b["items"])) != 50 {
		t.Fatal("预留数量异常")
	}
	payload := M{"used": "error", "stamp": b["stamp"]}
	a.send("POST", "labels/1/settle", payload, 422)
	payload["used"] = 35
	a.post("labels/1/settle", payload)
	a.post("labels/1/settle", payload)
	if count(s.db, "SELECT count(*) FROM cards WHERE peer_call='TEST9DX/P'") != 35 {
		t.Fatal("重复入账")
	}
	item["request_key"] = random(16)
	item["quantity"] = 1
	row := fields(a.post("cards", item))
	if str(row, "code") != "TEST9DX/P-20261220-0036-R2" {
		t.Fatal("释放标签没有更新版次")
	}
	print := M{"kind": "card", "ids": []any{row["id"]}}
	print["stamp"] = fields(a.post("print/preview", print))["stamp"]
	print["confirm"] = true
	print["request_key"] = random(16)
	a.post("print/reissue", print)
	a.post("print/reissue", print)
	if count(s.db, "SELECT count(*) FROM label_reprints") != 1 || str(find(s.db, "SELECT state FROM label_issues WHERE code=?", row["code"]), "state") != "retired" {
		t.Fatal("换号重放")
	}
}
func TestScanAndAIPrivacy(t *testing.T) {
	s := testDesk(t)
	s.seedDemo()
	a := siteTest(t, s)
	a.login("demo", "73Desk-demo!", "admin")
	a.post("accounts", M{"username": "second", "password": "demo-password!", "display_name": "另一个操作员"})
	other := siteTest(t, s)
	other.login("second", "demo-password!", "operator")
	calls := 0
	s.client.Transport = transportFunc(func(r *http.Request) (*http.Response, error) {
		calls++
		if r.URL.String() != dashEndpoint || r.Header.Get("Authorization") != "Bearer example-credential" {
			t.Fatal("选错服务或凭据")
		}
		b, e := io.ReadAll(r.Body)
		must(e)
		if bytes.Contains(b, []byte("photo-0.jpg")) || bytes.Contains(b, []byte("岸边电台")) || bytes.Count(b, []byte("data:image/jpeg;base64,")) != 2 {
			t.Fatal("模型请求负载异常")
		}
		msg := jsonText(M{"qsos": sampleRows()})
		return fixtureResponse([]byte(jsonText(M{"choices": []M{{"message": M{"content": msg}}}}))), nil
	})
	a.post("models/bailian/save", M{"key": "example-credential", "scan_enabled": true})
	if strings.Contains(jsonText(a.get("models")), "example-credential") {
		t.Fatal("配置回显密钥")
	}
	status := fields(fields(a.get("ai/status"))["scan"])
	pic := samplePhoto()
	a.send("POST", "scans", [][]byte{pic}, 422)
	id := str(fields(a.post("scans", [][]byte{pic, pic})), "id")
	path := "scans/" + id
	other.send("GET", path+"/photos/0", nil, 404)
	body := fields(a.get(path))
	body["position"] = 1
	body["model_revision"] = status["revision"]
	a.send("POST", path+"/read", body, 422)
	body["consent"] = true
	body["model_revision"] = "stale"
	a.send("POST", path+"/read", body, 422)
	if calls != 0 {
		t.Fatal("未授权即发出请求")
	}
	body["model_revision"] = status["revision"]
	result := fields(a.post(path+"/read", body))
	if calls != 1 {
		t.Fatal("模型重复调用")
	}
	a.send("POST", path+"/preview", result, 422)
	rows := list(list(result["items"])[0]["rows"])
	for _, r := range rows {
		r["selected"] = true
	}
	preview := fields(a.post(path+"/preview", result))
	submit := M{"revision": preview["revision"], "token": preview["token"], "confirm": true}
	exec(s.db, "UPDATE stations SET active=0 WHERE id=1")
	a.send("POST", path+"/commit", submit, 422)
	exec(s.db, "UPDATE stations SET active=1 WHERE id=1")
	before := count(s.db, "SELECT count(*) FROM cards")
	a.post(path+"/commit", submit)
	a.post(path+"/commit", submit)
	if count(s.db, "SELECT count(*) FROM cards") != before+1 || count(s.db, "SELECT count(*) FROM card_qsos") != 1 || count(s.db, "SELECT count(*) FROM capture_photos") != 0 {
		t.Fatal("多通联、确认重放或卡面清理错误")
	}
	id = str(fields(a.post("scans", M{"sample": true})), "id")
	path = "scans/" + id
	body = fields(a.get(path))
	body["position"] = 1
	result = fields(a.post(path+"/read", body))
	list(list(result["items"])[0]["rows"])[0]["selected"] = true
	preview = fields(a.post(path+"/preview", result))
	submit = M{"revision": preview["revision"], "token": preview["token"], "confirm": true}
	a.send("POST", path+"/commit", submit, 422)
	if calls != 1 {
		t.Fatal("合成样卡发到外部")
	}
}
func TestSwitchSQLiteAndRestart(t *testing.T) {
	s := testDesk(t)
	s.seedDemo()
	a := siteTest(t, s)
	a.login("demo", "73Desk-demo!", "admin")
	second := siteTest(t, s)
	second.login("demo", "73Desk-demo!", "admin")
	stale := fields(second.post("database/test", M{"driver": "sqlite"}))
	pre := fields(a.post("database/test", M{"driver": "sqlite"}))
	sw := M{"ticket": pre["ticket"], "confirm": true, "current_password": "wrong"}
	a.send("POST", "database/switch", sw, 403)
	sw["current_password"] = "73Desk-demo!"
	a.post("database/switch", sw)
	a.send("POST", "database/switch", sw, 409)
	second.send("POST", "database/switch", M{"ticket": stale["ticket"], "confirm": true, "current_password": "73Desk-demo!"}, 409)
	a.post("stations", M{"callsign": "TEST9W"})
	verifyDirectory(s.dir, false)
	if str(connection(s.dir), "file") == "manager.sqlite" {
		t.Fatal("新数据文件未启用")
	}
	db := checkActiveDB(s.dir)
	defer db.Close()
	if count(db, "SELECT count(*) FROM stations") != 4 {
		t.Fatal("切换未持久化")
	}
}
