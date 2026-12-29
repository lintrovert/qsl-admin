package main

import (
	"database/sql"
	"fmt"
	"github.com/go-sql-driver/mysql"
	"net"
	"os"
	process "os/exec"
	"path/filepath"
	"runtime"
	"strings"
	"testing"
	"time"
)

func tempPort(t *testing.T) string {
	t.Helper()
	ln, e := net.Listen("tcp4", "127.0.0.1:0")
	must(e)
	defer ln.Close()
	return fmt.Sprint(ln.Addr().(*net.TCPAddr).Port)
}

// 可选的本机兼容性测试。只接受二进制目录，用随机回环端口和新建的数据目录。
func TestTemporaryServers(t *testing.T) {
	if runtime.GOOS != "windows" {
		t.Skip("本机集成测试使用 Windows 便携数据库程序")
	}
	for _, driver := range []string{"mysql", "postgres"} {
		t.Run(driver, func(t *testing.T) {
			base := os.Getenv("DESK_TEST_" + strings.ToUpper(driver) + "_BIN")
			if base == "" {
				t.Skip("未提供可选测试组件的 bin 目录")
			}
			if !filepath.IsAbs(base) {
				t.Fatal("需要测试工具绝对路径")
			}
			root := t.TempDir()
			// Windows 的 initdb 会把程序目录写入引导 SQL。在非 ASCII 工作区改用一次性工具副本。
			if driver == "postgres" && strings.IndexFunc(base, func(r rune) bool { return r > 127 }) >= 0 {
				portable := filepath.Join(root, "pgsql")
				require(fileExists(filepath.Join(base, "initdb.exe")) && fileExists(filepath.Join(base, "postgres.exe")) && fileExists(filepath.Join(base, "..", "share", "postgres.bki")), "请选择独立 PostgreSQL 工具目录。")
				must(os.CopyFS(portable, os.DirFS(filepath.Dir(base))))
				base = filepath.Join(portable, "bin")
			}
			data := filepath.Join(root, "fixture")
			port := tempPort(t)
			pw := "pQSL" + random(18)
			user, dbname := "deskuser", "postgres"
			cmd := func(name string, args ...string) *process.Cmd {
				x := process.Command(filepath.Join(base, name+".exe"), args...)
				x.Dir = root
				x.Env = append(os.Environ(), "PGDATA="+data, "PGHOST=127.0.0.1", "PGPORT="+port, "MYSQL_HOME="+root)
				return x
			}
			var init, start *process.Cmd
			if driver == "mysql" {
				user = "root"
				dbname = "desk_test_" + random(5)
				init = cmd("mysql_install_db", "--port="+port, "--datadir="+data, "--password="+pw)
				start = cmd("mysqld", "--no-defaults", "--datadir="+data, "--basedir="+filepath.Dir(base), "--port="+port, "--bind-address=127.0.0.1", "--skip-name-resolve", "--max-allowed-packet=64M", "--innodb-flush-log-at-trx-commit=2", "--console")
			} else {
				pwd := filepath.Join(root, "auth")
				writeFileNew(pwd, []byte(pw+"\n"))
				init = cmd("initdb", "-D", data, "-E", "UTF8", "--locale=C", "--username="+user, "--auth=scram-sha-256", "--pwfile="+pwd)
				start = cmd("postgres", "-D", data, "-h", "127.0.0.1", "-p", port, "-F")
			}
			if log, e := init.CombinedOutput(); e != nil {
				t.Fatalf("初始化失败 %v %s", e, strings.ReplaceAll(string(log), pw, "***"))
			}
			log, e := os.Create(filepath.Join(root, "test.log"))
			must(e)
			defer log.Close()
			start.Stdout = log
			start.Stderr = log
			must(start.Start())
			defer func() {
				if driver == "postgres" && fileExists(filepath.Join(base, "pg_ctl.exe")) {
					_ = cmd("pg_ctl", "-D", data, "-m", "fast", "-w", "stop").Run()
				}
				_ = start.Process.Kill()
				_ = start.Wait()
			}()
			addr := "127.0.0.1:" + port
			started := false
			for range 100 {
				sock, e := net.DialTimeout("tcp4", addr, 100*time.Millisecond)
				if e == nil {
					sock.Close()
					started = true
					break
				}
				time.Sleep(100 * time.Millisecond)
			}
			if !started {
				data, _ := os.ReadFile(log.Name())
				t.Fatalf("服务启动失败 %s", strings.ReplaceAll(string(data), pw, "***"))
			}
			if driver == "mysql" {
				c := mysql.NewConfig()
				c.Net = "tcp"
				c.Addr = addr
				c.User = user
				c.Passwd = pw
				db, e := sql.Open("mysql", c.FormatDSN())
				must(e)
				defer db.Close()
				exec(db, "CREATE DATABASE "+dbname+" DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_bin")
			}
			src := testDesk(t)
			src.seedDemo()
			sealConfig(src.db, src.dir, "bailian", M{"key": "fixture", "enabled": true})
			cfg := checkConnection(M{"driver": driver, "host": "127.0.0.1", "port": port, "database": dbname, "username": user, "password": pw, "tls": false})
			dst := remoteDB(cfg)
			defer dst.Close()
			if kind(dst) != driver {
				t.Fatal("驱动识别失败")
			}
			transfer(src.db, dst)
			if count(dst, "SELECT count(*) FROM cards") != 54 {
				t.Fatal("账目不完整")
			}
			expectError(t, func() { transfer(src.db, dst) })
			src.db.Close()
			src.db = dst
			a := siteTest(t, src)
			a.login("demo", "73Desk-demo!", "admin")
			a.get("overview")
			a.get("cards?q=TEST3B")
			a.post("stations", M{"callsign": "TEST7Y", "name": "数据库联调"})
			card := fields(a.post("cards", M{"station_id": 4, "peer_call": "TEST8Y", "card_date": today(), "quantity": 1, "request_key": random(16), "direction": "in"}))
			if num(card, "id") != 55 {
				t.Fatal("数据库主键未正确延续")
			}
			a.post("models/bailian/save", M{"scan_enabled": true})
			if src.activeAI("scan").key != "fixture" {
				t.Fatal("凭据丢失")
			}
			a.post("scans", M{"sample": true})
			back := openDB(filepath.Join(root, "back.sqlite"), false)
			defer back.Close()
			transfer(dst, back)
			if count(back, "SELECT count(*) FROM cards") != 55 || count(back, "SELECT count(*) FROM capture_photos") != 1 {
				t.Fatal("回迁数据不完整")
			}
		})
	}
}
