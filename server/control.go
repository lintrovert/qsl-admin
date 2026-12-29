package main

import (
	"context"
	"fmt"
	"os"
	"path/filepath"
	"regexp"
	"time"
)

var stopToken = regexp.MustCompile(`^[0-9a-f]{40}$`)

func requestStop(dir string) {
	active := filepath.Join(dir, "process.id")
	data, e := os.ReadFile(active)
	require(e == nil && stopToken.Match(data), "当前目录没有运行中的 73Desk 实例。")
	target := filepath.Join(dir, "stop."+string(data))
	replaceLocal(target, data)
	defer os.Remove(target)
	for range 100 {
		time.Sleep(150 * time.Millisecond)
		b, e := os.ReadFile(active)
		if os.IsNotExist(e) || string(b) != string(data) {
			fmt.Println("已停止本机 73Desk 服务。")
			return
		}
	}
	fail(500, "未收到停止确认，请检查进程。")
}

// 停止信号只适用于本次启动，既不暴露 HTTP 管理端口，也不能终止其他程序。
func (s *desk) localControl(stop context.CancelFunc) func() {
	id := random(20)
	active := filepath.Join(s.dir, "process.id")
	target := filepath.Join(s.dir, "stop."+id)
	replaceLocal(active, []byte(id))
	done := make(chan struct{})
	go func() {
		t := time.NewTicker(350 * time.Millisecond)
		defer t.Stop()
		for {
			select {
			case <-done:
				return
			case <-t.C:
				if b, e := os.ReadFile(target); e == nil && string(b) == id {
					stop()
					return
				}
			}
		}
	}()
	return func() {
		close(done)
		if b, e := os.ReadFile(active); e == nil && string(b) == id {
			_ = os.Remove(active)
		}
		_ = os.Remove(target)
	}
}
