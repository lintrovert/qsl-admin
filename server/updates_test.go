package main

import (
	"archive/zip"
	"bytes"
	"crypto"
	"crypto/rand"
	"crypto/rsa"
	"crypto/sha256"
	"crypto/x509"
	"encoding/json"
	"encoding/pem"
	"io"
	"net/http"
	"net/http/httptest"
	"path/filepath"
	"strings"
	"testing"
)

type transportFunc func(*http.Request) (*http.Response, error)

func (f transportFunc) RoundTrip(r *http.Request) (*http.Response, error) { return f(r) }
func fixtureResponse(data []byte) *http.Response {
	return &http.Response{StatusCode: 200, Body: io.NopCloser(bytes.NewReader(data)), Header: make(http.Header)}
}
func testKey(t *testing.T, s *desk) *rsa.PrivateKey {
	t.Helper()
	k, e := rsa.GenerateKey(rand.Reader, 2048)
	must(e)
	pub, e := x509.MarshalPKIXPublicKey(&k.PublicKey)
	must(e)
	f := filepath.Join(s.dir, "hota-publisher.pub")
	writeFileNew(f, pem.EncodeToMemory(&pem.Block{Type: "PUBLIC KEY", Bytes: pub}))
	if s.publisher() == nil || s.publisher().N.Cmp(k.N) == 0 {
		t.Fatal("不能从目录自动信任密钥")
	}
	// 仅测试进程使用临时公钥；正式程序没有密钥写入口。
	previous := releasePublisher
	releasePublisher = &k.PublicKey
	t.Cleanup(func() { releasePublisher = previous })
	t.Setenv("DESK_SUPERVISED", "1")
	return k
}
func testSign(k *rsa.PrivateKey, m M) []byte {
	b, e := json.MarshalIndent(m, "", "  ")
	must(e)
	h := sha256.Sum256(b)
	sig, e := rsa.SignPKCS1v15(rand.Reader, k, crypto.SHA256, h[:])
	must(e)
	return []byte(jsonText(M{"payload": b, "signature": sig}))
}
func TestNPCTeamSoleOrigin(t *testing.T) {
	s := testDesk(t)
	r := s.routes()
	k := testKey(t, s)
	send := func(method, url, media string, content []byte, want int) {
		t.Helper()
		req := httptest.NewRequest(method, url, bytes.NewReader(content))
		req.Header.Set("Content-Type", media)
		w := httptest.NewRecorder()
		r.ServeHTTP(w, req)
		if w.Code != want || len(w.Result().Cookies()) > 0 {
			t.Fatalf("%s %s want %d got %d", method, url, want, w.Code)
		}
	}
	post := func(raw []byte, code int) {
		t.Helper()
		send("POST", "/api/hota/push", "application/json; charset=utf-8", raw, code)
	}
	for _, channel := range []string{"release", "beta"} {
		v := pick(channel == "release", "2.1.0.release", "2.1.0.beta")
		dir := "https://otahelp.npcteam.com/73desk/v1/" + edition + "/" + channel + "/"
		if feed(channel) != dir {
			t.Fatal("源路径错误")
		}
		buf := new(bytes.Buffer)
		z := zip.NewWriter(buf)
		for _, p := range []string{"linux-amd64", "windows-amd64"} {
			w, e := z.Create(platformExe(p))
			must(e)
			_, e = w.Write(stampFor(p, v))
			must(e)
		}
		must(z.Close())
		pkg := buf.Bytes()
		hash := digest(pkg)
		m := M{"format": 1, "app": "73desk", "edition": edition, "channel": channel, "domain": "otahelp.npcteam.com", "schema": 5, "published": now() - 120, "expires": now() + 1800, "notes": "原始字节 ✓\n版本发布", "version": v, "sha256": hash, "bytes": len(pkg)}
		signed := testSign(k, m)
		save(s.db, "desk_updates", jsonText(M{"policy": "manual", "channel": channel}))
		post(signed, 404)
		save(s.db, "desk_updates", jsonText(M{"policy": "manual", "channel": channel, "accept_push": true}))
		send("POST", "/index.php?view=hota-push", "application/json", signed, 404)
		send("GET", updatePath, "application/json", nil, 405)
		send("POST", updatePath, "text/plain", signed, 415)
		post(nil, 400)
		post(make([]byte, 65537), 400)
		for _, edits := range []M{{"app": "postmark-ledger", "domain": "otahelp.npcteam.com"}, {"domain": "wrong.example.invalid"}, {"channel": "unknown"}, {"edition": "other"}, {"schema": 4}, {"url": "https://wrong.example.invalid/"}, {"version": "2.0-rc1"}, {"expires": now() - 1}, {"version": v + " "}, {"bytes": maxUpdate + 1}, {"format": 2}, {"sha256": "invalid"}, {"published": now() + 360}} {
			bad := M{}
			for key, value := range m {
				bad[key] = value
			}
			for key, value := range edits {
				bad[key] = value
			}
			post(testSign(k, bad), 403)
		}
		post(append([]byte(`{"payload":"ignored",`), signed[1:]...), 403)
		var w M
		must(json.Unmarshal(signed, &w))
		w["payload"] = text(w["payload"]) + "\n"
		post([]byte(jsonText(w)), 403)
		if str(s.updatePrefs(), "raw") != "" {
			t.Fatal("无效投递改变了配置")
		}
		post(signed, 204)
		post(signed, 204)
		post(append(bytes.Clone(signed), bytes.Repeat([]byte(" "), 65536-len(signed))...), 204)
		p := s.updatePrefs()
		if text(p["raw"]) != string(signed) || str(p, "queue") != "" || s.notice() != v {
			t.Fatalf("手动更新语义不正确 %s rawEqual=%v queue=%q notice=%q expected=%q checked=%v metadata=%v", channel, text(p["raw"]) == string(signed), str(p, "queue"), s.notice(), v, p["checked"], p["latest"])
		}
		m["sha256"] = strings.Repeat("b", 64)
		post(testSign(k, m), 403)
		s.client.Transport = transportFunc(func(r *http.Request) (*http.Response, error) {
			if r.Method != "GET" || r.Header.Get("Authorization") != "" ||
				r.Header.Get("Accept-Encoding") != "identity" || r.Header.Get("Cache-Control") != "no-cache" {
				t.Fatal("下载请求的凭据或缓存策略错误")
			}
			switch r.URL.String() {
			case dir + "latest.json":
				return fixtureResponse(signed), nil
			case dir + hash + ".73desk":
				return fixtureResponse(pkg), nil
			}
			t.Fatal("请求了错误的更新源")
			return nil, nil
		})
		if !s.accept(p, s.fetch(channel, "latest.json", 65536), false) {
			t.Fatal("主动检查失败")
		}
		s.confirmPublication(p, hash)
		s.download(p, fields(p["latest"]))
		if str(p, "downloaded") != hash {
			t.Fatal("下载未确认")
		}
		expectError(t, func() { unpack([]byte("invalid"), fields(p["latest"])) })
		m["sha256"] = hash
		m["notes"] = "同一包被重新签发，不能代替原确认"
		changed := testSign(k, m)
		s.client.Transport = transportFunc(func(r *http.Request) (*http.Response, error) { return fixtureResponse(changed), nil })
		expectError(t, func() { s.confirmPublication(p, hash) })
		p["queue"] = hash
		save(s.db, "desk_updates", jsonText(p))
		s.runUpdate(true)
		if fileExists(filepath.Join(s.updateDir(), "requested")) || str(s.updatePrefs(), "failed") != hash {
			t.Fatal("清单变化未能阻止缓存安装")
		}
	}
	if !s.updatesReady() {
		t.Fatal("公开更新不应要求额外配置")
	}
}
func TestHOTARecovery(t *testing.T) {
	s := testDesk(t)
	_ = testKey(t, s)
	if _, v, _, ok := s.prepareProgram("", false); !ok || v != version {
		t.Fatal("无法选择基础版本")
	}
	if _, _, _, ok := s.prepareProgram(strings.Repeat("a", 64), true); ok {
		t.Fatal("异常版本不应启动")
	}
	if cmp("2.0.3.release", "2.0.3.beta") != 0 || cmp("2.0.10.beta", "2.0.2.beta") <= 0 {
		t.Fatal("版本排序有误")
	}
}
