package main

import (
	"context"
	"database/sql"
	"fmt"
	"github.com/go-sql-driver/mysql"
	"github.com/lib/pq"
	"net"
	"net/url"
	"os"
	"path/filepath"
	"regexp"
	"strconv"
	"strings"
	"time"
)

type dbTx struct {
	*sql.Tx
	engine string
}

func kind(q database) string {
	if tx, ok := q.(*dbTx); ok {
		return tx.engine
	}
	if db, ok := q.(*sql.DB); ok {
		switch db.Driver().(type) {
		case *pq.Driver:
			return "postgres"
		case *mysql.MySQLDriver:
			return "mysql"
		}
	}
	return "sqlite"
}

// 平台 SQL 只在参数位置使用问号，匹配通配符始终走参数绑定。
func bind(q database, stmt string) string {
	if kind(q) != "postgres" {
		return stmt
	}
	i := 0
	var b strings.Builder
	for _, c := range stmt {
		if c == '?' {
			i++
			b.WriteByte('$')
			b.WriteString(strconv.Itoa(i))
		} else {
			b.WriteRune(c)
		}
	}
	return b.String()
}
func placeholders(n int) string {
	require(n > 0, "未选择项目。")
	return strings.TrimSuffix(strings.Repeat("?,", n), ",")
}
func upsert(q database, table, keys, cols string, args ...any) {
	items := strings.Split(cols, ",")
	prefix := " ON CONFLICT(" + keys + ") DO UPDATE SET "
	for i, k := range items {
		if kind(q) == "mysql" {
			prefix = " ON DUPLICATE KEY UPDATE "
			items[i] = k + "=VALUES(" + k + ")"
		} else {
			items[i] = k + "=excluded." + k
		}
	}
	exec(q, "INSERT INTO "+table+"("+keys+","+cols+") VALUES("+placeholders(len(args))+")"+prefix+strings.Join(items, ","), args...)
}

var requestName = regexp.MustCompile(`^[a-zA-Z0-9_-]{1,64}$`)

func fileExists(p string) bool { _, e := os.Lstat(p); return e == nil }
func connection(dir string) M {
	p := filepath.Join(dir, "database.bin")
	if !fileExists(p) {
		return M{"driver": "sqlite", "file": "manager.sqlite"}
	}
	sealed := readRegular(p, 64<<10)
	return openProfile(dir, sealed)
}
func localFile(dir string, m M) string {
	f := str(m, "file")
	require(filepath.Base(f) == f && strings.HasSuffix(f, ".sqlite"), "数据文件名无效。")
	return filepath.Join(dir, f)
}
func checkActiveDB(dir string) *sql.DB {
	m := connection(dir)
	if str(m, "driver") != "sqlite" {
		return remoteDB(m)
	}
	db := openDB(localFile(dir, m), true)
	sqliteOK(db)
	require(count(db, "PRAGMA user_version") == schemaVersion, "数据库结构版本不匹配。")
	return db
}
func loadActiveDB(dir string) *sql.DB {
	cfg := connection(dir)
	if str(cfg, "driver") != "sqlite" {
		db := remoteDB(cfg)
		require(setting(db, "desk_edition") == edition && setting(db, "desk_schema") == strconv.Itoa(schemaVersion), "数据库结构或发行版不匹配。")
		return db
	}
	p := localFile(dir, cfg)
	if fileExists(p) {
		r := openDB(p, true)
		v := count(r, "PRAGMA user_version")
		r.Close()
		require(v >= 5, "此目录包含 PHP 数据。请先使用 -migrate-from 将其迁入另一个新目录。")
	} else {
		require(!fileExists(filepath.Join(dir, "database.bin")), "当前数据库文件缺失，已阻止创建空库。")
	}
	db := openDB(p, false)
	initDB(db)
	return db
}
func checkConnection(m M) M {
	driver := str(m, "driver")
	if driver == "sqlite" {
		return M{"driver": "sqlite", "file": "desk-" + random(8) + ".sqlite"}
	}
	require(allowed(driver, "mysql", "postgres"), "请选择支持的数据库。")
	host := need(m, "host", 253)
	require(net.ParseIP(host) != nil || regexp.MustCompile(`^[a-zA-Z0-9][a-zA-Z0-9.-]{0,252}$`).MatchString(host), "数据库地址应为单独的域名或 IP。")
	name, user := need(m, "database", 63), need(m, "username", 96)
	require(requestName.MatchString(name) && regexp.MustCompile(`^[a-zA-Z0-9_.@-]+$`).MatchString(user), "数据库名称或账号格式有误。")
	password, _ := m["password"].(string)
	require(len(password) > 0 && len(password) <= 1024 && !strings.ContainsRune(password, 0), "请填写数据库密码。")
	return M{"driver": driver, "host": host, "port": bound(m["port"], 1, 65535), "database": name, "username": user, "password": password, "tls": yes(m, "tls")}
}
func remoteDB(m M) *sql.DB {
	driver := str(m, "driver")
	host := net.JoinHostPort(str(m, "host"), str(m, "port"))
	var db *sql.DB
	var e error
	switch driver {
	case "mysql":
		c := mysql.NewConfig()
		c.Net = "tcp"
		c.Addr = host
		c.User = str(m, "username")
		c.Passwd = text(m["password"])
		c.DBName = str(m, "database")
		c.Timeout = 6 * time.Second
		c.ReadTimeout = 60 * time.Second
		c.WriteTimeout = 60 * time.Second
		c.ClientFoundRows = true
		if err := configureMySQLTransport(c, yes(m, "tls")); err != nil {
			fail(422, err.Error())
		}
		require(c.Apply(mysql.Charset("utf8mb4", "")) == nil, "无法配置 MySQL 字符集。")
		connector, err := mysql.NewConnector(c)
		require(err == nil, "无法配置 MySQL 驱动。")
		db = sql.OpenDB(connector)
	case "postgres":
		u := url.URL{Scheme: "postgres", Host: host, Path: "/" + str(m, "database"), User: url.UserPassword(str(m, "username"), text(m["password"]))}
		u.RawQuery = url.Values{"sslmode": {pick(yes(m, "tls"), "verify-full", "disable")}, "connect_timeout": {"6"}, "client_encoding": {"UTF8"}}.Encode()
		db, e = sql.Open(driver, u.String())
	default:
		fail(422, "未知数据库驱动。")
	}
	require(e == nil, "无法加载数据库驱动。")
	db.SetMaxOpenConns(1)
	ctx, cancel := context.WithTimeout(context.Background(), 8*time.Second)
	defer cancel()
	if db.PingContext(ctx) != nil {
		db.Close()
		fail(422, "连接失败，请核对地址、权限、TLS 证书及账号。")
	}
	return db
}
func emptyTarget(db *sql.DB) bool {
	switch kind(db) {
	case "postgres":
		return count(db, "SELECT count(*) FROM information_schema.tables WHERE table_schema=current_schema()") == 0
	case "mysql":
		return count(db, "SELECT count(*) FROM information_schema.tables WHERE table_schema=database()") == 0
	default:
		return count(db, "SELECT count(*) FROM sqlite_master WHERE type='table'") == 0
	}
}

var tables = []string{"users", "stations", "members", "cards", "requests", "settings", "throttle", "label_batches", "label_issues", "label_reprints", "label_reprint_cards", "member_recovery", "member_mail_challenges", "card_qsos", "scan_batches", "scan_images", "capture_batches", "capture_photos", "desk_actions"}

// SQLite 定义作为唯一列清单。数据库差异集中在主键、二进制、默认值和部分唯一索引。
func schemaTemplate() *sql.DB {
	db, e := sql.Open("sqlite", ":memory:")
	must(e)
	db.SetMaxOpenConns(1)
	initDB(db)
	return db
}

type definition struct {
	name    string
	columns []string
	order   []string
	ddl     string
	auto    bool
	indices []string
}

func tableSpecs(db *sql.DB, driver string) []definition {
	out := []definition{}
	for _, t := range tables {
		d := definition{name: t}
		parts := []string{}
		pk := map[int]string{}
		for _, col := range query(db, "PRAGMA table_info("+t+")") {
			k := str(col, "name")
			d.columns = append(d.columns, k)
			ty := str(col, "type")
			order := int(num(col, "pk"))
			if order > 0 {
				pk[order] = k
			}
			var typ string
			switch ty {
			case "INTEGER":
				typ = "BIGINT"
				if k == "id" && order == 1 {
					d.auto = true
					typ = pick(driver == "mysql", "BIGINT AUTO_INCREMENT", "BIGINT GENERATED BY DEFAULT AS IDENTITY")
				}
			case "BLOB":
				typ = pick(driver == "mysql", "LONGBLOB", "BYTEA")
			default:
				typ = "TEXT"
				if driver == "mysql" {
					typ = "VARCHAR(191)"
					if allowed(k, "value", "draft", "result", "preview") {
						typ = "LONGTEXT"
					} else if allowed(k, "notes", "recipient", "address", "reason", "message", "recovery_email") {
						typ = "VARCHAR(600)"
					}
				}
			}
			if yes(col, "notnull") {
				typ += " NOT NULL"
			}
			if col["dflt_value"] != nil {
				value := str(col, "dflt_value")
				if driver == "mysql" && strings.HasPrefix(typ, "LONGTEXT") {
					value = "(" + value + ")"
				}
				typ += " DEFAULT " + value
			}
			parts = append(parts, k+" "+typ)
		}
		for i := 1; i <= len(pk); i++ {
			d.order = append(d.order, pk[i])
		}
		if len(d.order) > 0 {
			parts = append(parts, "PRIMARY KEY("+strings.Join(d.order, ",")+")")
		}
		for _, fk := range query(db, "PRAGMA foreign_key_list("+t+")") {
			clause := fmt.Sprintf("FOREIGN KEY(%s) REFERENCES %s(%s)", str(fk, "from"), str(fk, "table"), str(fk, "to"))
			if str(fk, "on_delete") == "CASCADE" {
				clause += " ON DELETE CASCADE"
			}
			parts = append(parts, clause)
		}
		for i, idx := range query(db, "PRAGMA index_list("+t+")") {
			if str(idx, "origin") == "pk" {
				continue
			}
			name := str(idx, "name")
			columns := []string{}
			for _, x := range query(db, "PRAGMA index_info("+name+")") {
				columns = append(columns, str(x, "name"))
			}
			clause := ""
			if yes(idx, "partial") {
				expr := map[string]string{"verified_call": "status='approved'", "label_serial_in_use": "state<>'released'", "label_batch_positions": "state IN ('reserved','issued')"}[name]
				require(expr != "", "未配置索引转换。")
				if driver == "mysql" {
					guard := "only_" + name
					parts = append(parts, guard+" TINYINT GENERATED ALWAYS AS (CASE WHEN "+expr+" THEN 1 ELSE NULL END) STORED")
					columns = append(columns, guard)
				} else {
					clause = " WHERE " + expr
				}
			}
			d.indices = append(d.indices, fmt.Sprintf("CREATE %sINDEX %s_i%d ON %s(%s)%s", pick(yes(idx, "unique"), "UNIQUE ", ""), t, i, t, strings.Join(columns, ","), clause))
		}
		d.ddl = "CREATE TABLE " + t + "(" + strings.Join(parts, ",") + ")"
		if driver == "mysql" {
			d.ddl += " ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin"
		}
		out = append(out, d)
	}
	return out
}
