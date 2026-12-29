package main

import (
	"crypto/sha256"
	"database/sql"
	"encoding/hex"
	"encoding/json"
	"fmt"
	"os"
	"path/filepath"
	"strings"

	"github.com/gin-gonic/gin"
)

type pendingSwitch struct {
	owner   string
	expires int64
	cfg     M
}

func openProfile(dir string, b []byte) M {
	g := cipherFor(dir, "connection", false)
	require(len(b) > 28, "数据库配置损坏。")
	msg, e := g.Open(nil, b[:12], b[12:], []byte("73desk:"+edition))
	require(e == nil, "数据库配置解密失败。")
	var m M
	must(json.Unmarshal(msg, &m))
	return m
}
func persistProfile(dir string, m M) {
	box := cipherFor(dir, "connection", true)
	nonce := randomBytes(box.NonceSize())
	b := box.Seal(nonce, nonce, []byte(jsonText(m)), []byte("73desk:"+edition))
	require(str(openProfile(dir, b), "driver") == str(m, "driver"), "保存校验失败。")
	tmp := filepath.Join(dir, ".db-"+random(10))
	writeFileNew(tmp, b)
	defer os.Remove(tmp)
	must(os.Rename(tmp, filepath.Join(dir, "database.bin")))
}
func maskedDB(m M) M {
	a := M{}
	for _, k := range []string{"driver", "host", "port", "database", "username", "tls", "file"} {
		if v, ok := m[k]; ok {
			a[k] = v
		}
	}
	return a
}
func tableCounts(db database) M {
	m := M{}
	for _, t := range tables {
		m[t] = count(db, "SELECT COUNT(*) FROM "+t)
	}
	return m
}

// 主键有序、带长度与 NULL 标记的逐行摘要既用于迁移，也用于回读。二进制字段不转码。
func walkRows(q database, d definition, emit func([]any)) string {
	stmt := "SELECT " + strings.Join(d.columns, ",") + " FROM " + d.name
	if len(d.order) > 0 {
		stmt += " ORDER BY " + strings.Join(d.order, ",")
	}
	rows, e := q.Query(stmt)
	must(e)
	defer rows.Close()
	h := sha256.New()
	for rows.Next() {
		data := make([]any, len(d.columns))
		targets := make([]any, len(data))
		for i := range data {
			targets[i] = &data[i]
		}
		must(rows.Scan(targets...))
		for i, v := range data {
			if v == nil {
				fmt.Fprint(h, "n")
				continue
			}
			k := d.columns[i]
			if b, ok := v.([]byte); ok && k != "proof" && k != "bytes" {
				data[i] = string(b)
			}
			raw := text(data[i])
			fmt.Fprintf(h, "v%d:", len(raw))
			h.Write([]byte(raw))
		}
		if emit != nil {
			emit(data)
		}
	}
	must(rows.Err())
	return hex.EncodeToString(h.Sum(nil))
}
func transfer(from, to *sql.DB) {
	require(emptyTarget(to), "目标库非空，已停止迁移。")
	verifySchema(from)
	tpl := schemaTemplate()
	defer tpl.Close()
	specs := tableSpecs(tpl, kind(to))
	if kind(to) == "sqlite" {
		initDB(to)
	} else {
		for _, d := range specs {
			exec(to, d.ddl)
			for _, idx := range d.indices {
				exec(to, idx)
			}
		}
	}
	// 当前服务已经阻止新的业务请求，读取事务为整次迁移提供同一快照。
	transaction(from, func(source database) any {
		return transaction(to, func(dest database) any {
			if kind(dest) == "sqlite" {
				exec(dest, "DELETE FROM settings")
			}
			for _, d := range specs {
				stmt := "INSERT INTO " + d.name + "(" + strings.Join(d.columns, ",") + ") VALUES(" + placeholders(len(d.columns)) + ")"
				expected := walkRows(source, d, func(row []any) { exec(dest, stmt, row...) })
				require(walkRows(dest, d, nil) == expected, "迁移回读校验未通过，已保留原库。")
				if kind(dest) == "postgres" && d.auto {
					exec(dest, fmt.Sprintf("SELECT setval(pg_get_serial_sequence('%s','id'), COALESCE(MAX(id),1), MAX(id) IS NOT NULL) FROM %s", d.name, d.name))
				}
			}
			save(dest, "desk_schema", fmt.Sprint(schemaVersion))
			return nil
		})
	})
	if kind(to) == "sqlite" {
		sqliteOK(to)
	}
}
func (s *desk) databaseRoutes(r *gin.Engine) {
	// 未初始化时只对服务器直连开放，已有首位管理员后立即收紧权限。
	allowedAdmin := func(c *request) {
		c.real()
		c.trusted()
		if count(c.db, "SELECT count(*) FROM users") == 0 {
			if !direct(c.Request) {
				fail(403, "首次配置请从服务器本机访问。")
			}
			return
		}
		if c.role() != "admin" {
			fail(403, "只有管理员能管理数据源。")
		}
	}
	s.handle(r, "GET", "database", "", func(c *request) any {
		allowedAdmin(c)
		return M{"current": maskedDB(connection(s.dir)), "counts": tableCounts(s.db)}
	})
	s.handle(r, "POST", "database/test", "", func(c *request) any {
		allowedAdmin(c)
		c.limit("db", 10, 600)
		cfg := checkConnection(c.Data)
		if str(cfg, "driver") != "sqlite" {
			dst := remoteDB(cfg)
			defer dst.Close()
			require(emptyTarget(dst), "已连接，但目标库内存在数据表。请选择专用空库。")
		}
		id := random(20)
		s.mu.Lock()
		if s.switches == nil {
			s.switches = map[string]pendingSwitch{}
		}
		for k, v := range s.switches {
			if v.expires < now() || v.owner == owner(c) {
				delete(s.switches, k)
			}
		}
		s.switches[id] = pendingSwitch{owner(c), now() + 600, cfg}
		s.mu.Unlock()
		return M{"ticket": id, "target": maskedDB(cfg), "counts": tableCounts(s.db)}
	})
	s.handle(r, "POST", "database/switch", "", func(c *request) any {
		allowedAdmin(c)
		c.limit("db-apply", 5, 600)
		if c.User != nil {
			confirmPassword(c)
		}
		require(yes(c.Data, "confirm"), "请确认迁移并切换。")
		id := str(c.Data, "ticket")
		s.mu.Lock()
		v, ok := s.switches[id]
		if ok && v.owner == owner(c) {
			delete(s.switches, id)
		}
		s.mu.Unlock()
		conflict(ok && v.expires > now() && v.owner == owner(c), "预检已失效，请重新测试连接。")
		var to *sql.DB
		if str(v.cfg, "driver") == "sqlite" {
			f := localFile(s.dir, v.cfg)
			require(!fileExists(f), "目标数据库已存在。")
			to = openDB(f, false)
		} else {
			to = remoteDB(v.cfg)
		}
		switched := false
		defer func() {
			if !switched {
				to.Close()
			}
		}()
		checkCredentials(s.db, s.dir)
		transfer(s.db, to)
		verifySchema(to)
		checkCredentials(to, s.dir)
		result := M{"current": maskedDB(v.cfg), "counts": tableCounts(to)}
		persistProfile(s.dir, v.cfg)
		old := s.db
		s.db = to
		switched = true
		// 切换前由其他会话生成的预检不能授权迁移另一份源库。
		s.mu.Lock()
		s.switches = nil
		s.mu.Unlock()
		old.Close()
		return result
	})
}
func owner(c *request) string {
	if c.Session != nil {
		return c.Session.Token
	}
	return ipOf(c.Request)
}
