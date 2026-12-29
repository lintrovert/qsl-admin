package main

import (
	"bytes"
	"context"
	"encoding/base64"
	"encoding/json"
	"net"

	"os"
	process "os/exec"
	"path/filepath"
	"strings"
	"time"
)

// 启动器只运行原程序或公钥重新验签过的同版程序。状态文件永远不能提供可执行路径。
func (s *desk) prepareProgram(hash string, fresh bool) (file, v, notes string, valid bool) {
	defer func() {
		if recover() != nil {
			valid = false
		}
	}()
	if hash == "" {
		exe, e := os.Executable()
		must(e)
		return exe, version, "", true
	}
	require(shaRx.MatchString(hash), "无效安装标识。")
	dir := s.updateDir()
	raw := readRegular(filepath.Join(dir, hash+".json"), 65536)
	env := signedObject(raw, "payload signature")
	p, e := base64.StdEncoding.DecodeString(str(env, "payload"))
	must(e)
	var x M
	must(json.Unmarshal(p, &x))
	meta := s.verifyEnvelope(raw, str(x, "channel"), fresh)
	require(str(meta, "sha256") == hash, "包标识不匹配。")
	bin := unpack(readRegular(filepath.Join(dir, hash+".73desk"), maxUpdate), meta)
	target := filepath.Join(dir, "versions", hash)
	must(os.MkdirAll(target, 0700))
	file = filepath.Join(target, filepath.Base(platformExe(hostPlatform)))
	if !fileExists(file) {
		writeFileNew(file, bin)
		must(os.Chmod(file, 0700))
	}
	require(bytes.Equal(readRegular(file, 96<<20), bin), "程序与签名内容不一致。")
	ctx, cancel := context.WithTimeout(context.Background(), 20*time.Second)
	defer cancel()
	id, e := process.CommandContext(ctx, file, "-version").Output()
	must(e)
	require(strings.TrimSpace(string(id)) == string(stampFor(hostPlatform, str(meta, "version"))), "程序身份不一致。")
	must(process.CommandContext(ctx, file, "-check", "-data", s.dir).Run())
	return file, str(meta, "version"), str(meta, "notes"), true
}
func healthOK(addr, v string) bool {
	host, port, e := net.SplitHostPort(addr)
	if e != nil {
		return false
	}
	if host == "" || host == "0.0.0.0" || host == "::" {
		host = "127.0.0.1"
	}
	client := clientHTTP(900 * time.Millisecond)
	url := "http://" + net.JoinHostPort(host, port) + "/api/health"
	for n := 0; n < 2; n++ {
		res, e := client.Get(url)
		if e != nil {
			return false
		}
		var m M
		e = json.NewDecoder(res.Body).Decode(&m)
		res.Body.Close()
		if e != nil || res.StatusCode != 200 || m["app"] != "73desk" || m["edition"] != edition || m["version"] != v {
			return false
		}
		time.Sleep(140 * time.Millisecond)
	}
	return true
}
func (s *desk) launch(file, addr, v string) (success bool, exit error) {
	cmd := process.Command(file, "-data", s.dir, "-addr", addr)
	cmd.Env = append(os.Environ(), "DESK_SUPERVISED=1")
	cmd.Stdin = os.Stdin
	cmd.Stdout = os.Stdout
	cmd.Stderr = os.Stderr
	if e := cmd.Start(); e != nil {
		return false, e
	}
	ended := make(chan error, 1)
	go func() { ended <- cmd.Wait() }()
	timer := time.NewTimer(24 * time.Second)
	defer timer.Stop()
	stable := false
	for {
		select {
		case err := <-ended:
			return stable, err
		case <-timer.C:
			_ = cmd.Process.Kill()
			return false, <-ended
		case <-time.After(280 * time.Millisecond):
			if healthOK(addr, v) {
				stable = true
				timer.Stop()
				return true, <-ended
			}
		}
	}
}
func supervise(dir, addr string) bool {
	if os.Getenv("DESK_SUPERVISED") == "1" {
		return false
	}
	dir, e := filepath.Abs(dir)
	must(e)
	s := &desk{dir: dir}
	slot := filepath.Join(s.updateDir(), "slot.json")
	req := filepath.Join(s.updateDir(), "requested")
	if s.publisher() == nil {
		require(!fileExists(slot), "请恢复发布公钥后再启动已切换版本。")
		return false
	}
	require(!strings.HasSuffix(addr, ":0"), "启用更新时请指定固定 HTTP 端口。")
	check, e := net.Listen("tcp", addr)
	require(e == nil, "HTTP 端口已被占用。")
	check.Close()
	must(os.MkdirAll(s.updateDir(), 0700))
	state := M{}
	if fileExists(slot) {
		must(json.Unmarshal(readRegular(slot, 100000), &state))
	}
	rollback := func() {
		state = M{"current": str(state, "previous"), "notes": str(state, "prior_notes"), "message": "新版启动或校验失败，已回滚。", "changed": now()}
		replaceLocal(slot, []byte(jsonText(state)))
	}
	for {
		target := str(state, "current")
		file, v, _, ok := s.prepareProgram(target, false)
		if !ok {
			if target != "" && yes(state, "can_revert") {
				rollback()
				continue
			}
			fail(500, "活动版本无法验证，请从受信备份恢复。")
		}
		healthy, err := s.launch(file, addr, v)
		if !healthy {
			if target != "" && yes(state, "can_revert") {
				rollback()
				continue
			}
			fail(500, "站点未能通过启动检查。")
		}
		if err != nil || !fileExists(req) {
			return true
		}
		next := strings.TrimSpace(string(readRegular(req, 90)))
		must(os.Remove(req))
		revert := next == "revert"
		if revert {
			require(yes(state, "can_revert"), "没有可回退版本。")
			next = str(state, "previous")
		}
		_, nextVersion, notes, valid := s.prepareProgram(next, !revert)
		if !valid || (!revert && cmp(nextVersion, v) <= 0) {
			state["message"] = "版本校验失败，已保留原程序。"
			state["changed"] = now()
		} else {
			state = M{"current": next, "previous": target, "can_revert": true, "prior_notes": str(state, "notes"), "notes": notes, "message": pick(revert, "已回退至 ", "已升级至 ") + nextVersion, "changed": now()}
		}
		replaceLocal(slot, []byte(jsonText(state)))
	}
}
