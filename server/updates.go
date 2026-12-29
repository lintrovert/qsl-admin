package main

import (
	"encoding/json"
	"github.com/gin-gonic/gin"
	"io"
	"mime"

	"os"
	"path/filepath"
	"strings"
	"sync"
	"time"
)

type updateState struct {
	mu sync.Mutex
}

func (s *desk) updateDir() string { return filepath.Join(s.dir, "hota-go", edition) }
func (s *desk) updatePrefs() M {
	p := config(s.db, "desk_updates")
	if !allowed(str(p, "channel"), "beta", "release") {
		p["channel"] = "release"
	}
	if !allowed(str(p, "policy"), "manual", "notify", "auto") {
		p["policy"] = "manual"
	}
	return p
}
func (s *desk) notice() string {
	p := s.updatePrefs()
	m := fields(p["latest"])
	if str(m, "version") != "" && cmp(str(m, "version"), version) > 0 && num(m, "expires") > now() && str(m, "sha256") != str(p, "skip") && num(p, "later") <= now() {
		return str(m, "version")
	}
	return ""
}
func (s *desk) updatesView() M {
	p := s.updatePrefs()
	delete(p, "raw")
	p["version"] = version
	p["edition"] = edition
	p["domain"] = feedDomain
	p["ready"] = !s.demo && s.publisher() != nil && os.Getenv("DESK_SUPERVISED") == "1"
	p["url"] = s.baseURL()
	p["result"] = s.slotInfo()
	x := fields(p["latest"])
	p["available"] = str(x, "version") != "" && cmp(str(x, "version"), version) > 0 && num(x, "expires") > now()
	p["can_revert"] = yes(fields(p["result"]), "can_revert")
	return p
}
func (s *desk) accept(p M, raw []byte, isPush bool) bool {
	ch := str(p, "channel")
	m := s.verifyEnvelope(raw, ch, true)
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
		require(delta >= 0 && num(m, "published") >= num(old, "published") && ((delta == 0) == same), "版本或发布时间倒退，或同版本换包。")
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
	require(!s.demo && s.publisher() != nil, "未配置信任公钥。")
	resp, e := s.client.Get(feed(ch) + file)
	require(e == nil, "连接固定更新源失败。")
	defer resp.Body.Close()
	require(resp.StatusCode == 200, "更新源暂不可用或尚未发布。")
	return readLimit(resp.Body, limit)
}
func (s *desk) download(p M, m M) {
	hash := str(m, "sha256")
	dir := s.updateDir()
	must(os.MkdirAll(dir, 0700))
	name := filepath.Join(dir, hash+".73desk")
	if fileExists(name) {
		_ = unpack(readRegular(name, maxUpdate), m)
	} else {
		b := s.fetch(str(p, "channel"), hash+".73desk", maxUpdate)
		_ = unpack(b, m)
		writeFileNew(name, b)
	}
	replaceLocal(filepath.Join(dir, hash+".json"), []byte(text(p["raw"])))
	p["downloaded"] = hash
	p["message"] = "程序包已下载并验证。"
}
func (s *desk) runUpdate(scheduled bool) {
	s.gate.RLock()
	defer s.gate.RUnlock()
	s.updates.mu.Lock()
	defer s.updates.mu.Unlock()
	if s.demo || s.publisher() == nil || os.Getenv("DESK_SUPERVISED") != "1" {
		return
	}
	p := s.updatePrefs()
	target := str(p, "queue")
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
		m := s.verifyEnvelope([]byte(text(p["raw"])), str(p, "channel"), true)
		require(target == str(m, "sha256") && cmp(str(m, "version"), version) > 0, "候选版本已变更。")
		s.download(p, m)
		p["skip"] = target
	}
	must(os.MkdirAll(s.updateDir(), 0700))
	if kind(s.db) == "sqlite" {
		exec(s.db, "VACUUM INTO ?", filepath.Join(s.updateDir(), "before-"+random(8)+".sqlite"))
	}
	p["queue"] = ""
	p["message"] = "已校验并提交切换。"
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
	if s.demo || !yes(p, "accept_push") || s.publisher() == nil || os.Getenv("DESK_SUPERVISED") != "1" {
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
			require(yes(s.updatesView(), "ready"), "请先安装对应发行版公钥并重启服务。")
		}
		switch task {
		case "settings":
			ch, policy := str(d, "channel"), str(d, "policy")
			require(allowed(ch, "release", "beta") && allowed(policy, "auto", "notify", "manual"), "通道或更新方式无效。")
			require(policy != "auto" || yes(d, "consent"), "请授权自动安装签名版本。")
			if ch != str(p, "channel") {
				for _, k := range []string{"latest", "raw", "downloaded", "skip", "later", "checked"} {
					delete(p, k)
				}
			}
			p["channel"] = ch
			p["policy"] = policy
			p["accept_push"] = yes(d, "accept_push")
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
			m := s.verifyEnvelope([]byte(text(p["raw"])), str(p, "channel"), true)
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
