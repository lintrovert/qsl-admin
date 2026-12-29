package main

import (
	"context"
	"embed"
	"errors"
	"flag"
	"fmt"
	"io/fs"
	"log"
	"net"
	"net/http"
	"os"
	"os/signal"
	"path/filepath"
	"strings"
	"time"
	_ "time/tzdata"
)

const version = "1.0.0-beta.3"
const schemaVersion = 5
const brand = "73Desk · 电波有信"

//go:embed all:ui sql/*
var files embed.FS

func main() {
	time.Local, _ = time.LoadLocation("Asia/Shanghai")
	defer func() {
		if v := recover(); v != nil {
			if e, ok := v.(problem); ok {
				log.Print(e.Message)
			} else {
				log.Print("启动或迁移失败，请检查数据目录、文件权限与数据库完整性。")
			}
			os.Exit(1)
		}
	}()
	if len(os.Args) > 1 && os.Args[1] == "hota" {
		releaseCLI(os.Args[2:])
		return
	}
	base := env("DESK_DATA_DIR", filepath.Join("var", "desk-go", edition))
	data := flag.String("data", base, "新版独立数据目录")
	address := flag.String("addr", "127.0.0.1:"+env("QSL_ADMIN_PORT", "8093"), "HTTP 监听地址")
	source := flag.String("migrate-from", "", "只读导入 PHP 数据目录到不存在的新目录，校验后退出")
	check := flag.Bool("check", false, "只读检查新版数据库、设置与密钥后退出")
	demo := flag.Bool("demo", false, "仅回环地址的合成演示，退出后清理")
	stopOnly := flag.Bool("stop", false, "停止指定数据目录的本地服务")
	info := flag.Bool("version", false, "输出发行版和版本")
	flag.Parse()
	if *info {
		fmt.Println(buildStamp)
		return
	}
	if *stopOnly {
		require(*source == "" && !*demo && !*check, "停止命令不能与其他操作并用。")
		requestStop(*data)
		return
	}
	if *source != "" {
		require(!*demo && !*check, "迁移参数不能与演示或检查并用。")
		migrate(*source, *data)
		return
	}
	if *check {
		verifyDirectory(*data, true)
		return
	}
	if *demo {
		host, _, e := net.SplitHostPort(*address)
		require(e == nil && net.ParseIP(host).IsLoopback(), "演示仅允许回环地址。")
		d, e := os.MkdirTemp("", "desk-demo-")
		must(e)
		defer os.RemoveAll(d)
		*data = d
	}
	require(hasUI(), "请先构建 Vue 前端，再编译 73Desk。")
	if !*demo && supervise(*data, *address) {
		return
	}
	s := openDesk(*data, *demo)
	defer s.close()
	s.restart = make(chan bool, 1)
	if *demo {
		s.seedDemo()
	}
	ln, err := net.Listen("tcp", *address)
	require(err == nil, "HTTP 监听失败，请检查地址与端口占用。")
	s.address = ln.Addr().String()
	handler := s.routes()
	srv := &http.Server{Handler: handler, ReadHeaderTimeout: 10 * time.Second, ReadTimeout: 100 * time.Second, IdleTimeout: 90 * time.Second, MaxHeaderBytes: 64 << 10}
	ctx, cancel := signal.NotifyContext(context.Background(), os.Interrupt)
	defer cancel()
	end := s.localControl(cancel)
	defer end()
	drained := make(chan struct{})
	go func() {
		defer close(drained)
		select {
		case <-ctx.Done():
		case <-s.restart:
		}
		stop, c := context.WithTimeout(context.Background(), 10*time.Second)
		defer c()
		_ = srv.Shutdown(stop)
	}()
	log.Printf("%s %s (%s)  http://%s/", brand, version, edition, s.address)
	if !s.demo {
		s.startServices(handler)
	}
	if err = srv.Serve(ln); !errors.Is(err, http.ErrServerClosed) {
		must(err)
	}
	<-drained
}
func hasUI() bool { _, err := fs.Stat(files, "ui/dist/index.html"); return err == nil }
func env(key, fallback string) string {
	if v := strings.TrimSpace(os.Getenv(key)); v != "" {
		return v
	}
	return fallback
}
