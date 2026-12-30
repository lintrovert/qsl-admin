package main

import (
	"bytes"
	"encoding/json"
	"errors"
	"io"
	"log"
	"net/http"
	"net/http/httptest"
	"os"
	"path/filepath"
	"strings"
	"testing"
)

const fakePairKey = "npcpair_synthetic-key-0123456789abcdef"

func pairReply(token, channel string) M {
	return M{"format": 1, "app": "73desk", "edition": edition, "channel": channel, "platform": "", "domain": feedDomain,
		"site": "https://radio.example.invalid/desk/", "token": token, "fingerprint": publisherSHA256}
}

// 通过真实路由登录并提交，更新中心由本机函数模拟，不访问网络。
type pairFixture struct {
	t      *testing.T
	s      *desk
	h      http.Handler
	cookie string
	csrf   string
	seen   bytes.Buffer
}

func newPairFixture(t *testing.T) *pairFixture {
	t.Helper()
	t.Setenv("DESK_SUPERVISED", "1")
	s := testDesk(t)
	f := &pairFixture{t: t, s: s, h: s.routes()}
	log.SetOutput(&f.seen)
	t.Cleanup(func() { log.SetOutput(os.Stderr) })
	s.client.Transport = transportFunc(func(*http.Request) (*http.Response, error) { return nil, errors.New("不应发出请求") })
	return f
}
func (f *pairFixture) send(method, route string, body M, want int, edit func(*http.Request)) M {
	f.t.Helper()
	req := httptest.NewRequest(method, "http://127.0.0.1/api/"+route, strings.NewReader(jsonText(body)))
	req.RemoteAddr = "127.0.0.1:50000"
	req.Header.Set("Content-Type", "application/json")
	req.Header.Set("X-Desk-Request", "1")
	req.Header.Set("X-CSRF-Token", f.csrf)
	req.Header.Set("Cookie", f.cookie)
	if edit != nil {
		edit(req)
	}
	w := httptest.NewRecorder()
	f.h.ServeHTTP(w, req)
	f.seen.Write(w.Body.Bytes())
	if w.Code != want {
		f.t.Fatalf("%s %s 应为 %d，实际 %d %s", method, route, want, w.Code, w.Body.String())
	}
	for _, c := range w.Result().Cookies() {
		f.cookie = c.Name + "=" + c.Value
	}
	var m M
	must(json.Unmarshal(w.Body.Bytes(), &m))
	if d := fields(m["data"]); str(d, "csrf") != "" {
		f.csrf = str(d, "csrf")
	}
	return m
}
func (f *pairFixture) login() {
	f.t.Helper()
	f.send("POST", "setup", M{"username": "pairing", "password": "synthetic-pairing-73", "display_name": "对接测试"}, 200, nil)
	f.send("GET", "me", nil, 200, nil)
}
func (f *pairFixture) reply(status int, body any, check func(*http.Request, []byte)) {
	f.s.client.Transport = transportFunc(func(r *http.Request) (*http.Response, error) {
		var raw []byte
		if r.Body != nil {
			b, e := io.ReadAll(r.Body)
			must(e)
			raw = b
		}
		if check != nil {
			check(r, raw)
		}
		out, ok := body.([]byte)
		if !ok {
			out = []byte(jsonText(body))
		}
		res := fixtureResponse(out)
		res.StatusCode = status
		return res, nil
	})
}
func (f *pairFixture) pair(want int) M {
	f.t.Helper()
	exec(f.s.db, "DELETE FROM throttle")
	return f.send("POST", "updates", M{"task": "pair", "hub": "https://otahelp.npcteam.com/", "key": fakePairKey}, want, nil)
}
func (f *pairFixture) stored() string {
	return setting(f.s.db, siteLinkName) + "|" + setting(f.s.db, "desk_updates")
}

func TestPairing(t *testing.T) {
	f := newPairFixture(t)
	f.login()
	first := "npcsite_" + random(32)
	save(f.s.db, "desk_updates", jsonText(M{"channel": "release", "policy": "notify", "skip": "x", "checked": now()}))
	if v := f.s.updatesView(); yes(v, "paired") || str(v, "hub") != "https://otahelp.npcteam.com" {
		t.Fatal("初始状态应为未对接，并给出默认地址")
	}
	calls := 0
	f.reply(200, pairReply(first, "beta"), func(r *http.Request, raw []byte) {
		calls++
		var in map[string]any
		must(json.Unmarshal(raw, &in))
		if r.Method != "POST" || r.URL.String() != "https://otahelp.npcteam.com/api/hota/pair" || r.Header.Get("Content-Type") != "application/json" ||
			r.Header.Get("Authorization") != "" || r.Header.Get("Cookie") != "" ||
			len(in) != 4 || in["key"] != fakePairKey || in["app"] != "73desk" || in["edition"] != edition || in["platform"] != "" {
			t.Fatal("对接请求与约定不符")
		}
		if limit, ok := r.Context().Deadline(); !ok || limit.Unix() > now()+11 {
			t.Fatal("对接请求缺少超时")
		}
	})
	v := fields(f.pair(200)["data"])
	if calls != 1 || !yes(v, "paired") || str(v, "paired_channel") != "beta" || str(v, "channel") != "beta" || !yes(v, "accept_push") || !yes(v, "ready") || !yes(v, "push_ready") ||
		str(v, "policy") != "notify" || str(v, "skip") != "" || str(v, "paired_site") != "https://radio.example.invalid/desk/" || num(v, "paired_at") == 0 {
		t.Fatal("对接结果未正确应用")
	}
	if f.s.siteToken("beta") != first || f.s.siteToken("release") != "" {
		t.Fatal("令牌应只用于对接的通道")
	}

	// 令牌只随更新源 GET 发送。404 提示对接可能失效，但不清除凭据。
	f.reply(404, M{}, func(r *http.Request, _ []byte) {
		if r.Method != "GET" || r.URL.String() != feed("beta")+"latest.json" || r.Header.Get("Authorization") != "Bearer "+first {
			t.Fatal("更新源请求未正确使用站点令牌")
		}
	})
	if m := f.send("POST", "updates", M{"task": "check"}, 422, nil); !strings.Contains(str(m, "error"), "对接已失效") {
		t.Fatal("缺少失效提示")
	}

	// 远端拒绝、结果不符、网络中断时均保留原有凭据和偏好。
	before := f.stored()
	secret := "npcsite_" + random(32)
	mutate := func(k string, value any) M { m := pairReply(secret, "beta"); m[k] = value; return m }
	remote := func(code string) M { return M{"error": M{"code": code, "message": "远端原文 " + secret}} }
	for _, x := range []struct {
		status int
		body   any
		want   int
		text   string
	}{
		{404, remote("invalid_key"), 422, "刷新对接"},
		{404, []byte("not found"), 503, "暂不支持对接"},
		{409, remote("scope_mismatch"), 409, "Key 仍然有效"},
		{400, remote("invalid_request"), 422, "未接受"},
		{429, remote("rate_limited"), 429, "稍等"},
		{503, remote("unavailable"), 503, "Key 仍然有效"},
		{302, []byte(""), 503, "暂不可用"},
		{500, []byte("<html>"), 503, "暂不可用"},
		{200, []byte("{"), 422, "范围与本站不符"},
		{200, append([]byte(jsonText(pairReply(secret, "beta"))), '1'), 422, "范围与本站不符"},
		{200, bytes.Repeat([]byte(" "), 16385), 422, "未能"},
		{200, mutate("format", 2), 422, "范围与本站不符"},
		{200, mutate("app", "postmark-ledger"), 422, "范围与本站不符"},
		{200, mutate("edition", "other"), 422, "范围与本站不符"},
		{200, mutate("platform", hostPlatform), 422, "范围与本站不符"},
		{200, mutate("domain", "wrong.example.invalid"), 422, "范围与本站不符"},
		{200, mutate("channel", "nightly"), 422, "范围与本站不符"},
		{200, mutate("token", "bad token"), 422, "范围与本站不符"},
		{200, mutate("fingerprint", strings.Repeat("0", 64)), 422, "指纹"},
		{200, mutate("fingerprint", ""), 422, "指纹"},
	} {
		f.reply(x.status, x.body, nil)
		if m := f.pair(x.want); !strings.Contains(str(m, "error"), x.text) || f.stored() != before {
			t.Fatalf("%d %s 未正确处理或改动了原设置", x.status, x.text)
		}
	}
	f.s.client.Transport = transportFunc(func(*http.Request) (*http.Response, error) { return nil, errors.New("连接中断 " + secret) })
	f.pair(422)

	// 本机保存失败时整体回滚，并提示刷新对接。
	exec(f.s.db, "CREATE TRIGGER pair_fail BEFORE UPDATE ON settings WHEN NEW.name='desk_updates' BEGIN SELECT RAISE(ABORT,'synthetic'); END")
	f.reply(200, pairReply(secret, "release"), nil)
	if m := f.pair(500); !strings.Contains(str(m, "error"), "刷新对接") || f.stored() != before || f.s.siteToken("beta") != first {
		t.Fatal("保存失败未回滚")
	}
	exec(f.s.db, "DROP TRIGGER pair_fail")

	// 地址、Key、来源和身份不符合要求时不发出请求。
	f.s.client.Transport = transportFunc(func(*http.Request) (*http.Response, error) { t.Fatal("不应连接更新中心"); return nil, nil })
	for _, address := range []string{"", "http://otahelp.npcteam.com", "https://otahelp.npcteam.com.example.invalid", "https://otahelp.npcteam.com:8443", "https://user@otahelp.npcteam.com", "https://otahelp.npcteam.com/other"} {
		exec(f.s.db, "DELETE FROM throttle")
		f.send("POST", "updates", M{"task": "pair", "hub": address, "key": fakePairKey}, 422, nil)
	}
	for _, key := range []string{"", "npcpair_", "npcsite_0123456789abcdef0123", fakePairKey + "\n1", fakePairKey + strings.Repeat("a", 128)} {
		exec(f.s.db, "DELETE FROM throttle")
		f.send("POST", "updates", M{"task": "pair", "hub": hubAddress, "key": key}, 422, nil)
	}
	attempt := M{"task": "pair", "hub": hubAddress, "key": fakePairKey}
	f.send("POST", "updates", attempt, 403, func(r *http.Request) { r.Header.Set("X-CSRF-Token", "wrong") })
	f.send("POST", "updates", attempt, 403, func(r *http.Request) { r.Header.Set("Origin", "https://other.example.invalid") })
	f.send("POST", "updates", attempt, 401, func(r *http.Request) { r.Header.Del("Cookie") })
	f.send("POST", "updates", attempt, 403, func(r *http.Request) { r.RemoteAddr = "192.0.2.10:50000" })
	if f.stored() != before {
		t.Fatal("被拒绝的请求改动了设置")
	}

	// 重新对接替换令牌。
	second := "npcsite_" + random(32)
	f.reply(200, pairReply(second, "beta"), nil)
	f.pair(200)
	if f.s.siteToken("beta") != second {
		t.Fatal("重新对接未替换令牌")
	}

	// Key 和令牌不出现在接口、日志、数据库明文和其他接口中。
	for _, route := range []string{"updates", "me", "connections", "health", "database"} {
		f.send("GET", route, nil, 200, nil)
	}
	for _, row := range query(f.s.db, "SELECT name,value FROM settings") {
		f.seen.WriteString(str(row, "value"))
	}
	for _, value := range []string{fakePairKey, first, second, secret, "npcsite_", "npcpair_"} {
		if strings.Contains(f.seen.String(), value) {
			t.Fatal("凭据出现在接口、日志或数据库明文中")
		}
	}

	// 密钥文件丢失后视为未对接，可以直接重新对接。
	must(os.Remove(filepath.Join(f.s.dir, siteLinkName+".key")))
	if yes(f.s.updatesView(), "paired") || f.s.siteToken("beta") != "" {
		t.Fatal("无法解密的凭据不应视为有效")
	}
	f.reply(200, pairReply(first, "beta"), nil)
	if !yes(fields(f.pair(200)["data"]), "paired") {
		t.Fatal("密钥丢失后无法恢复对接")
	}
}
