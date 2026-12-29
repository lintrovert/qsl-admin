package main

import (
	"crypto/rand"
	"crypto/sha256"
	"database/sql"
	"encoding/hex"
	"encoding/json"
	"fmt"
	"net/url"
	"os"
	"path/filepath"
	"regexp"
	"strconv"
	"strings"
	"time"
	"unicode/utf8"

	_ "modernc.org/sqlite"
)

type M map[string]any
type problem struct {
	Status  int
	Message string
}

func fail(status int, msg string) { panic(problem{status, msg}) }
func require(ok bool, msg string) {
	if !ok {
		fail(422, msg)
	}
}
func conflict(ok bool, msg string) {
	if !ok {
		fail(409, msg)
	}
}
func must(err error) {
	if err != nil {
		panic(err)
	}
}
func ts() string               { return time.Now().Format("2006-01-02 15:04:05") }
func today() string            { return time.Now().Format(time.DateOnly) }
func utcDay() string           { return time.Now().UTC().Format(time.DateOnly) }
func now() int64               { return time.Now().Unix() }
func random(n int) string      { return hex.EncodeToString(randomBytes(n)) }
func randomBytes(n int) []byte { v := make([]byte, n); _, err := rand.Read(v); must(err); return v }
func digest(src []byte) string { b := sha256.Sum256(src); return hex.EncodeToString(b[:]) }
func jsonText(v any) string    { out, e := json.Marshal(v); must(e); return string(out) }
func text(v any) string {
	switch t := v.(type) {
	case string:
		return t
	case []byte:
		return string(t)
	case float64:
		return strconv.FormatFloat(t, 'f', -1, 64)
	case nil:
		return ""
	}
	return fmt.Sprint(v)
}
func str(m M, k string) string { return strings.TrimSpace(text(m[k])) }
func number(v any) int64 {
	i, e := strconv.ParseInt(text(v), 10, 64)
	if e != nil {
		return 0
	}
	return i
}
func num(m M, k string) int64 { return number(m[k]) }
func truth(v any) bool        { return v == true || number(v) == 1 || text(v) == "true" }
func yes(m M, k string) bool  { return truth(m[k]) }
func pick(ok bool, a, b string) string {
	if ok {
		return a
	}
	return b
}
func first(v ...string) string {
	for _, s := range v {
		if s != "" {
			return s
		}
	}
	return ""
}
func fields(v any) M {
	switch x := v.(type) {
	case M:
		return x
	case map[string]any:
		return M(x)
	}
	return M{}
}
func list(v any) []M {
	if a, ok := v.([]M); ok {
		return a
	}
	a, _ := v.([]any)
	r := make([]M, 0, len(a))
	for _, item := range a {
		r = append(r, fields(item))
	}
	return r
}
func allowed(s string, candidates ...string) bool {
	for _, v := range candidates {
		if s == v {
			return true
		}
	}
	return false
}

var forbidden = regexp.MustCompile(`[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]`)

func field(m M, k string, max int) string {
	v, ok := m[k].(string)
	require(ok || m[k] == nil, "请输入有效文本。")
	v = strings.TrimSpace(strings.ReplaceAll(strings.ReplaceAll(v, "\r\n", "\n"), "\r", "\n"))
	require(utf8.ValidString(v) && utf8.RuneCountInString(v) <= max && !forbidden.MatchString(v), "请检查字段长度及格式。")
	return v
}
func need(m M, k string, max int) string {
	v := field(m, k, max)
	require(v != "", "请填写所有必填项。")
	return v
}
func bound(v any, a, b int64) int64 {
	i, err := strconv.ParseInt(text(v), 10, 64)
	require(err == nil && i >= a && i <= b, "数值超出允许范围。")
	return i
}
func validDay(v string) bool {
	_, e := time.Parse(time.DateOnly, v)
	return e == nil && !strings.HasPrefix(v, "0000")
}
func day(v string) string { require(validDay(v), "请填写有效日期。"); return v }
func optionalDay(v string) string {
	if v != "" {
		day(v)
	}
	return v
}

var requestPattern = regexp.MustCompile(`^[a-zA-Z0-9_-]{16,100}$`)

func key(m M) string {
	v := str(m, "request_key")
	require(requestPattern.MatchString(v), "提交凭据无效，请重新打开表单。")
	return v
}

type database interface {
	Exec(string, ...any) (sql.Result, error)
	Query(string, ...any) (*sql.Rows, error)
	QueryRow(string, ...any) *sql.Row
}

func exec(q database, stmt string, args ...any) sql.Result {
	res, e := q.Exec(bind(q, stmt), args...)
	must(e)
	return res
}
func change(q database, stmt string, args ...any) {
	n, e := exec(q, stmt, args...).RowsAffected()
	must(e)
	conflict(n == 1, "记录已变化或当前状态不允许操作，请刷新。")
}
func insert(q database, stmt string, args ...any) int64 {
	if kind(q) == "postgres" {
		return count(q, stmt+" RETURNING id", args...)
	}
	id, e := exec(q, stmt, args...).LastInsertId()
	must(e)
	return id
}
func query(q database, stmt string, args ...any) []M {
	r, e := q.Query(bind(q, stmt), args...)
	must(e)
	defer r.Close()
	names, e := r.Columns()
	must(e)
	out := []M{}
	for r.Next() {
		v := make([]any, len(names))
		p := make([]any, len(v))
		for i := range p {
			p[i] = &v[i]
		}
		must(r.Scan(p...))
		row := M{}
		for i, k := range names {
			if b, ok := v[i].([]byte); ok && k != "proof" && k != "bytes" {
				row[k] = string(b)
			} else {
				row[k] = v[i]
			}
		}
		out = append(out, row)
	}
	must(r.Err())
	return out
}
func one(q database, stmt string, args ...any) M {
	rows := query(q, stmt, args...)
	if len(rows) == 0 {
		return nil
	}
	return rows[0]
}
func find(q database, stmt string, args ...any) M {
	r := one(q, stmt, args...)
	if r == nil {
		fail(404, "未找到记录。")
	}
	return r
}
func count(q database, stmt string, args ...any) int64 {
	var n int64
	must(q.QueryRow(bind(q, stmt), args...).Scan(&n))
	return n
}
func transaction(db *sql.DB, fn func(database) any) any {
	tx, e := db.Begin()
	must(e)
	defer tx.Rollback()
	res := fn(&dbTx{tx, kind(db)})
	must(tx.Commit())
	return res
}
func setting(q database, k string) string {
	return str(one(q, "SELECT value FROM settings WHERE name=?", k), "value")
}
func save(q database, k, v string) { upsert(q, "settings", "name", "value", k, v) }
func config(q database, k string) M {
	var m M
	if s := setting(q, k); s != "" {
		must(json.Unmarshal([]byte(s), &m))
	}
	if m == nil {
		return M{}
	}
	return m
}
func openDB(path string, readOnly bool) *sql.DB {
	abs, e := filepath.Abs(path)
	must(e)
	p := filepath.ToSlash(abs)
	if !strings.HasPrefix(p, "/") {
		p = "/" + p
	}
	dsn := (&url.URL{Scheme: "file", Path: p}).String() + "?_pragma=busy_timeout(8000)&_pragma=foreign_keys(1)&_pragma=trusted_schema(0)"
	if readOnly {
		dsn += "&mode=ro"
	} else {
		dsn += "&_txlock=immediate"
	}
	db, e := sql.Open("sqlite", dsn)
	must(e)
	db.SetMaxOpenConns(1)
	must(db.Ping())
	return db
}
func initDB(db *sql.DB) {
	require(count(db, "PRAGMA user_version") <= schemaVersion, "该数据库来自更高版本，请使用对应程序。")
	exec(db, "PRAGMA journal_mode=WAL")
	transaction(db, func(q database) any {
		v := count(q, "PRAGMA user_version")
		for i, f := range []string{"schema.sql", "002-member-recovery.sql", "003-recovery-email.sql", "004-scan.sql", "005-workspace.sql"} {
			if int(v) > i {
				continue
			}
			b, e := files.ReadFile("sql/" + f)
			must(e)
			exec(q, string(b))
			if i == 0 {
				b, e = files.ReadFile("sql/print-schema.sql")
				must(e)
				exec(q, string(b))
			}
			exec(q, fmt.Sprintf("PRAGMA user_version=%d", i+1))
		}
		done := setting(q, "desk_edition")
		require(done == "" || done == edition, "数据目录属于另一个发行版，请使用独立目录。")
		if done == "" {
			save(q, "desk_edition", edition)
		}
		return nil
	})
}
func openDesk(dir string, demo bool) *desk {
	dir, err := filepath.Abs(dir)
	must(err)
	must(os.MkdirAll(dir, 0700))
	db := loadActiveDB(dir)
	s := &desk{db: db, dir: dir, demo: demo, sessions: map[string]*session{}, done: make(chan struct{})}
	s.client = clientHTTP(125 * time.Second)
	return s
}
