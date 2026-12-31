package main

import (
	"context"
	"crypto/x509"
	"encoding/json"
	"io"
	"mime"
	"net/http"
	"os"
	"path/filepath"
	"strings"
	"sync"
	"time"

	"github.com/gin-gonic/gin"
)

type updateState struct {
	mu sync.Mutex
}

func (s *desk) updateDir() string { return filepath.Join(s.dir, "hota-go", edition) }

// 只向管理员返回可信公钥的 SPKI 摘要和各项状态，不返回文件路径、凭据或密钥原文。
type updateAccess struct {
	fingerprint string
	supervised  bool
	ready       bool
}

func (s *desk) updateAccess() updateAccess {
	a := updateAccess{supervised: os.Getenv("DESK_SUPERVISED") == "1"}
	if !s.demo {
		if key := s.publisher(); key != nil {
			if der, err := x509.MarshalPKIXPublicKey(key); err == nil {
				a.fingerprint = digest(der)
			}
		}
	}
	a.ready = !s.demo && a.supervised && a.fingerprint != ""
	return a
}
func (s *desk) updatesReady() bool { return s.updateAccess().ready }
func (s *desk) updatePrefs() M {
	p := config(s.db, "desk_updates")
	if !allowed(str(p, "channel"), "beta", "release") {
		p["channel"] = "release"
	}
	if !allowed(str(p, "policy"), "manual", "notify", "auto") {
		p["policy"] = "manual"
	}
	// 默认接受更新。关闭后停止后台检查、接收通知和安装。
	if _, saved := p["accept_updates"]; !saved {
		p["accept_updates"] = true
	}
	// 界面不再提供的功能不沿用旧提示。
	if strings.Contains(str(p, "message"), "对接") {
		delete(p, "message")
	}
	// 升级自旧版时只保留当前协议可解析的候选和进度，避免旧清单阻断登录。
	ch := str(p, "channel")
	if latest := fields(p["latest"]); len(latest) != 0 && !checkVersion(str(latest, "version"), ch) {
		for _, key := range []string{"latest", "raw", "downloaded", "skip", "later", "checked", "failed"} {
			delete(p, key)
		}
		if str(p, "queue") != "revert" {
			delete(p, "queue")
		}
		p["message"] = "请重新检查更新。"
	}
	highest := fields(p["highest"])
	for channel, value := range highest {
		if !checkVersion(str(fields(value), "version"), channel) {
			delete(highest, channel)
		}
	}
	return p
}
func (s *desk) notice() string {
	p := s.updatePrefs()
	m := fields(p["latest"])
	if yes(p, "accept_updates") && str(m, "version") != "" && cmp(str(m, "version"), version) > 0 && num(m, "expires") > now() && str(m, "sha256") != str(p, "skip") && num(p, "later") <= now() {
		return str(m, "version")
	}
	return ""
}
func (s *desk) updatesView() M {
	p := s.updatePrefs()
	delete(p, "raw")
	p["version"] = version
	p["display_version"] = "V." + version
	p["edition"] = edition
	p["domain"] = feedDomain
	access := s.updateAccess()
	p["ready"] = access.ready
	p["supervised"] = access.supervised
	p["publisher_fingerprint"] = access.fingerprint
	p["publisher_source"] = "builtin"
	p["push_ready"] = access.ready && yes(p, "accept_updates") && yes(p, "accept_push")
	p["app"] = "73desk"
	p["schema"] = schemaVersion
	p["url"] = s.baseURL()
	p["result"] = s.slotInfo()
	x := fields(p["latest"])
	p["available"] = str(x, "version") != "" && cmp(str(x, "version"), version) > 0 && num(x, "expires") > now()
	p["can_revert"] = yes(fields(p["result"]), "can_revert")
	return p
}

const badUpdate = "更新文件未通过安全校验，没有安装。请稍后重新检查。"

// 校验细节对管理员没有帮助，统一为可以理解的提示。校验规则不变。
func verified[T any](fn func() T) T {
	defer func() {
		if recover() != nil {
			fail(422, badUpdate)
		}
	}()
	return fn()
}
func (s *desk) verifyUpdate(raw []byte, ch string) M {
	return verified(func() M { return s.verifyEnvelope(raw, ch, true) })
}
func (s *desk) accept(p M, raw []byte, isPush bool) bool {
	ch := str(p, "channel")
	m := s.verifyUpdate(raw, ch)
	if isPush && cmp(str(m, "version"), version) <= 0 {
		return false
	}
	highest := fields(p["highest"])
	old := fields(highest[ch])
	if len(old) > 0 {
		delta := cmp(str(m, "version"), str(old, "version"))
		same := str(m, "sha256") == str(old, "sha256")
		if isPush && delta == 0 && same {
			return false
		}
		require(delta >= 0 && num(m, "published") >= num(old, "published") && ((delta == 0) == same), badUpdate)
	}
	if str(old, "sha256") != str(m, "sha256") {
		p["skip"] = ""
		p["later"] = 0
		p["failed"] = ""
		p["downloaded"] = ""
	}
	highest[ch] = M{"version": m["version"], "sha256": m["sha256"], "published": m["published"]}
	p["highest"] = highest
	p["latest"] = m
	p["raw"] = string(raw)
	p["checked"] = now()
	p["message"] = pick(cmp(str(m, "version"), version) > 0, "发现可用更新。", "已是该通道最新版本。")
	return true
}
func (s *desk) fetch(ch, file string, limit int64) []byte {
	require(s.updatesReady(), "在线更新没有启用，请用 73Desk 主程序启动后重试。")
	require(file == "latest.json" || (strings.HasSuffix(file, ".73desk") && shaRx.MatchString(strings.TrimSuffix(file, ".73desk"))), badUpdate)
	timeout := 2 * time.Minute
	if file == "latest.json" {
		timeout = 15 * time.Second
	}
	ctx, cancel := context.WithTimeout(context.Background(), timeout)
	defer cancel()
	req, e := http.NewRequestWithContext(ctx, http.MethodGet, feed(ch)+file, nil)
	must(e)
	req.Header.Set("User-Agent", "73Desk-HOTA/1")
	req.Header.Set("Accept-Encoding", "identity")
	req.Header.Set("Cache-Control", "no-cache")
	resp, e := s.client.Do(req)
	require(e == nil, "暂时无法连接更新服务，请检查网络后重试。")
	defer resp.Body.Close()
	require(resp.StatusCode != http.StatusNotFound, "当前通道暂时没有可用的更新。")
	require(resp.StatusCode == 200 && resp.ContentLength <= limit, "更新服务暂时不可用，请稍后重试。")
	return readLimit(resp.Body, limit)
}

// 领到推送、下载到缓存都不代表发行方仍在提供该版本。安装前按签名字节再次核对。
func (s *desk) confirmPublication(p M, target string) M {
	ch := str(p, "channel")
	approved := []byte(text(p["raw"]))
	meta := s.verifyUpdate(approved, ch)
	require(target == str(meta, "sha256") && cmp(str(meta, "version"), version) > 0, "版本已变化，请重新检查更新。")
	current := s.fetch(ch, "latest.json", 65536)
	s.verifyUpdate(current, ch)
	a, b := signedObject(approved, "payload signature"), signedObject(current, "payload signature")
	require(a["payload"] == b["payload"] && a["signature"] == b["signature"], "更新内容已变化，请重新检查后再安装。")
	return meta
}
func (s *desk) download(p M, m M) {
	hash := str(m, "sha256")
	dir := s.updateDir()
	must(os.MkdirAll(dir, 0700))
	name := filepath.Join(dir, hash+".73desk")
	if fileExists(name) {
		_ = verified(func() []byte { return unpack(readRegular(name, maxUpdate), m) })
	} else {
		b := s.fetch(str(p, "channel"), hash+".73desk", maxUpdate)
		_ = verified(func() []byte { return unpack(b, m) })
		writeFileNew(name, b)
	}
	replaceLocal(filepath.Join(dir, hash+".json"), []byte(text(p["raw"])))
	p["downloaded"] = hash
	p["message"] = "更新已下载，可以安装。"
}
func (s *desk) runUpdate(scheduled bool) {
	s.gate.RLock()
	defer s.gate.RUnlock()
	s.updates.mu.Lock()
	defer s.updates.mu.Unlock()
	if !s.updatesReady() {
		return
	}
	p := s.updatePrefs()
	target := str(p, "queue")
	if target != "revert" && !yes(p, "accept_updates") {
		return
	}
	if scheduled && target == "" && (str(p, "policy") == "manual" || num(p, "checked") > now()-21600) {
		return
	}
	defer func() {
		if e := recover(); e != nil {
			p["queue"] = ""
			p["failed"] = target
			p["checked"] = now()
			p["message"] = "更新失败，仍使用当前版本。"
			if x, ok := e.(problem); ok {
				p["message"] = x.Message
			}
			save(s.db, "desk_updates", jsonText(p))
		}
	}()
	if target == "" {
		s.accept(p, s.fetch(str(p, "channel"), "latest.json", 65536), false)
		save(s.db, "desk_updates", jsonText(p))
		m := fields(p["latest"])
		if str(p, "policy") != "auto" || num(p, "later") > now() || cmp(str(m, "version"), version) <= 0 || allowed(str(m, "sha256"), str(p, "failed"), str(p, "skip")) {
			return
		}
		target = str(m, "sha256")
	}
	if target != "revert" {
		m := s.confirmPublication(p, target)
		s.download(p, m)
		s.verifyUpdate([]byte(text(p["raw"])), str(p, "channel"))
		p["skip"] = target
	}
	must(os.MkdirAll(s.updateDir(), 0700))
	if kind(s.db) == "sqlite" {
		exec(s.db, "VACUUM INTO ?", filepath.Join(s.updateDir(), "before-"+random(8)+".sqlite"))
	}
	p["queue"] = ""
	p["message"] = "正在安装，站点将短暂重启。"
	save(s.db, "desk_updates", jsonText(p))
	replaceLocal(filepath.Join(s.updateDir(), "requested"), []byte(target))
	time.Sleep(400 * time.Millisecond)
	select {
	case s.restart <- true:
	default:
	}
}
func (s *desk) maintenance() {
	tick := time.NewTicker(time.Minute)
	defer tick.Stop()
	for {
		select {
		case <-s.done:
			return
		case <-tick.C:
			func() {
				defer func() { _ = recover() }()
				s.gate.RLock()
				func() {
					defer s.gate.RUnlock()
					exec(s.db, "DELETE FROM capture_batches WHERE expires<=?", now())
					exec(s.db, "DELETE FROM scan_batches WHERE expires<=?", now())
					exec(s.db, "DELETE FROM throttle WHERE until_ts<=?", now())
				}()
				s.runUpdate(true)
			}()
		}
	}
}
func (s *desk) receivePush(c *gin.Context) {
	c.Header("Content-Type", "application/json; charset=utf-8")
	s.gate.RLock()
	defer s.gate.RUnlock()
	if !s.updates.mu.TryLock() {
		c.Status(403)
		return
	}
	defer s.updates.mu.Unlock()
	p := s.updatePrefs()
	if !yes(p, "accept_updates") || !yes(p, "accept_push") || !s.updatesReady() {
		c.Status(404)
		return
	}
	if c.Request.Method != "POST" {
		c.Header("Allow", "POST")
		c.Status(405)
		return
	}
	typ, _, e := mime.ParseMediaType(c.GetHeader("Content-Type"))
	if e != nil || typ != "application/json" {
		c.Status(415)
		return
	}
	raw, e := io.ReadAll(io.LimitReader(c.Request.Body, 65537))
	if e != nil || len(raw) < 1 || len(raw) > 65536 {
		c.Status(400)
		return
	}
	defer func() {
		if recover() != nil {
			c.Status(403)
		}
	}()
	if str(p, "queue") != "" {
		c.Status(403)
		return
	}
	if s.accept(p, raw, true) {
		auto := str(p, "policy") == "auto"
		if auto {
			p["queue"] = str(fields(p["latest"]), "sha256")
		}
		save(s.db, "desk_updates", jsonText(p))
		if auto {
			go s.runUpdate(true)
		}
	}
	c.Status(204)
}
func (s *desk) updateRoutes(r *gin.Engine) {
	r.Any(updatePath, s.receivePush)
	s.handle(r, "GET", "updates", "admin", func(c *request) any { return s.updatesView() })
	s.handle(r, "POST", "updates", "admin", func(c *request) any {
		c.real()
		d := c.Data
		task := str(d, "task")
		if !s.updates.mu.TryLock() {
			fail(409, "正在执行其他更新任务。")
		}
		defer s.updates.mu.Unlock()
		p := s.updatePrefs()
		conflict(str(p, "queue") == "" || task == "cancel", "请先取消或等待执行中的更新。")
		if task != "settings" && task != "cancel" {
			require(s.updatesReady(), "在线更新没有启用，请用 73Desk 主程序启动后重试。")
		}
		if allowed(task, "check", "download", "upgrade") {
			require(yes(p, "accept_updates"), "请先开启「接受更新」并保存。")
		}
		switch task {
		case "settings":
			ch, policy := str(d, "channel"), str(d, "policy")
			require(allowed(ch, "release", "beta") && allowed(policy, "auto", "notify", "manual"), "通道或更新方式无效。")
			require(policy != "auto" || !yes(d, "accept_updates") || yes(d, "consent"), "请先同意自动安装新版本。")
			if ch != str(p, "channel") {
				for _, k := range []string{"latest", "raw", "downloaded", "skip", "later", "checked"} {
					delete(p, k)
				}
			}
			p["channel"] = ch
			p["policy"] = policy
			// 通知只提示新版本，是否自动安装由更新方式决定。
			p["accept_updates"] = yes(d, "accept_updates")
			p["accept_push"] = yes(d, "accept_updates")
			p["message"] = "设置已保存。"
		case "check":
			c.limit("hota", 12, 600)
			s.accept(p, s.fetch(str(p, "channel"), "latest.json", 65536), false)
		case "cancel":
			p["queue"] = ""
			p["later"] = now() + 86400
		case "revert":
			require(yes(d, "confirm") && yes(s.slotInfo(), "can_revert"), "请核对可回退版本。")
			p["queue"] = "revert"
		case "download", "upgrade", "skip", "later":
			m := s.verifyUpdate([]byte(text(p["raw"])), str(p, "channel"))
			require(str(d, "sha256") == str(m, "sha256") && cmp(str(m, "version"), version) > 0, "版本已变化，请重新检查。")
			switch task {
			case "download":
				s.download(p, m)
			case "upgrade":
				require(yes(d, "confirm"), "请先确认升级。")
				p["queue"] = m["sha256"]
			case "skip":
				p["skip"] = m["sha256"]
			case "later":
				p["later"] = now() + 86400
			}
		default:
			fail(422, "未知更新操作。")
		}
		save(s.db, "desk_updates", jsonText(p))
		if str(p, "queue") != "" {
			go s.runUpdate(true)
		}
		return s.updatesView()
	})
}
func replaceLocal(p string, b []byte) {
	f := p + ".tmp-" + random(8)
	writeFileNew(f, b)
	defer os.Remove(f)
	must(os.Rename(f, p))
}
func (s *desk) slotInfo() M {
	b, e := os.ReadFile(filepath.Join(s.updateDir(), "slot.json"))
	var state M
	if e != nil || json.Unmarshal(b, &state) != nil {
		return M{}
	}
	return M{"can_revert": yes(state, "can_revert"), "message": str(state, "message"), "changed": num(state, "changed"), "notes": strings.TrimSpace(str(state, "notes"))}
}
