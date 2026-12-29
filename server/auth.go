package main

import (
	"fmt"
	"github.com/gin-gonic/gin"
	"golang.org/x/crypto/bcrypt"
	"net/http"
	"regexp"
	"strings"
	"unicode/utf8"
)

var usernameRx = regexp.MustCompile(`^[A-Za-z0-9_.-]{3,32}$`)

func username(m M) string {
	u := need(m, "username", 32)
	require(usernameRx.MatchString(u), "登录名为 3 至 32 位字母、数字、点、横线或下划线。")
	return u
}
func newPassword(v any) string {
	pw, ok := v.(string)
	require(ok && utf8.RuneCountInString(pw) >= 10 && len(pw) <= 72 && !strings.ContainsRune(pw, 0), "密码至少 10 个字符，最多 72 字节。")
	hash, e := bcrypt.GenerateFromPassword([]byte(pw), bcrypt.DefaultCost)
	must(e)
	return string(hash)
}
func matches(hash string, v any) bool {
	pw, ok := v.(string)
	return ok && len(pw) <= 72 && len(pw) > 0 && bcrypt.CompareHashAndPassword([]byte(hash), []byte(pw)) == nil
}
func confirmPassword(c *request) {
	table := pick(c.role() == "member", "members", "users")
	row := find(c.db, "SELECT password_hash FROM "+table+" WHERE id=?", c.uid())
	if !matches(str(row, "password_hash"), c.Data["current_password"]) {
		fail(403, "当前密码不正确。")
	}
}
func loginRows(q database, username string) []M {
	return query(q, "SELECT id,revision,password_hash,role,enabled FROM users WHERE lower(username)=lower(?) UNION ALL SELECT id,revision,password_hash,'member' AS role,1 AS enabled FROM members WHERE lower(username)=lower(?)", username, username)
}
func addUser(q database, m M, role string) int64 {
	u := username(m)
	label := need(m, "display_name", 60)
	conflict(len(loginRows(q, u)) == 0, "该登录名已存在。")
	return insert(q, "INSERT INTO users(username,display_name,password_hash,role) VALUES(?,?,?,?)", u, label, newPassword(m["password"]), role)
}
func proof(c *request) ([]byte, string) {
	if c.Request.MultipartForm == nil || len(c.Request.MultipartForm.File["proof"]) == 0 {
		return nil, ""
	}
	f, _, e := c.Request.FormFile("proof")
	require(e == nil, "读取执照失败。")
	defer f.Close()
	b := readLimit(f, 6<<20)
	mime := http.DetectContentType(b)
	require(allowed(mime, "application/pdf", "image/jpeg", "image/png"), "仅接受 6 MB 以内的 JPG、PNG 或 PDF 执照。")
	return b, mime
}
func (s *desk) authRoutes(r *gin.Engine) {
	s.handle(r, "GET", "me", "", func(c *request) any {
		setup := count(s.db, "SELECT count(*) FROM users") == 0
		out := M{"user": c.User, "setup": setup, "local": direct(c.Request), "demo": s.demo, "version": version, "display_version": "V." + version, "edition": edition, "url": s.baseURL()}
		if c.Session != nil {
			out["csrf"] = c.Session.CSRF
		}
		if c.role() == "admin" {
			out["update"] = s.notice()
		}
		return out
	})
	s.handle(r, "POST", "setup", "", func(c *request) any {
		if !direct(c.Request) {
			fail(403, "请在服务器本机初始化。")
		}
		u := transaction(s.db, func(q database) any {
			conflict(count(q, "SELECT count(*) FROM users") == 0, "系统已初始化。")
			id := addUser(q, c.Data, "admin")
			return find(q, "SELECT id,revision FROM users WHERE id=?", id)
		}).(M)
		c.startSession(u, "admin")
		return true
	})
	s.handle(r, "POST", "login", "", func(c *request) any {
		c.limit("login", 20, 600)
		// 只按数据库中的凭据和角色授权。旧库同名时，必须恰好匹配一个身份。
		var u M
		for _, candidate := range loginRows(s.db, need(c.Data, "username", 32)) {
			if !matches(str(candidate, "password_hash"), c.Data["password"]) {
				continue
			}
			if u != nil {
				fail(409, "原有账号重名且密码相同，请先用个人账号恢复码设置不同密码。")
			}
			u = candidate
		}
		if u == nil || !yes(u, "enabled") {
			fail(401, "账号或密码错误，或账号已停用。")
		}
		c.startSession(u, str(u, "role"))
		return true
	})
	s.handle(r, "POST", "logout", "", func(c *request) any {
		if c.Session != nil {
			s.mu.Lock()
			delete(s.sessions, c.Session.Token)
			s.mu.Unlock()
		}
		c.setCookie("", -1)
		return true
	})
	s.handle(r, "POST", "register", "", func(c *request) any {
		c.limit("register", 6, 3600)
		d := c.Data
		name := username(d)
		call := homeCall(callsign(str(d, "callsign")))
		pw := newPassword(d["password"])
		b, mime := proof(c)
		id := transaction(s.db, func(q database) any {
			require(count(q, "SELECT count(*) FROM users") > 0, "请先完成站点初始化。")
			conflict(len(loginRows(q, name)) == 0, "该登录名已被使用。")
			return insert(q, "INSERT INTO members(username,password_hash,callsign,created_at,proof,mime) VALUES(?,?,?,?,?,?)", name, pw, call, ts(), b, mime)
		}).(int64)
		c.startSession(M{"id": id, "revision": 1}, "member")
		return true
	})
	s.handle(r, "GET", "accounts", "admin", func(c *request) any {
		return M{"staff": query(s.db, "SELECT id,username,display_name,role,enabled FROM users ORDER BY id"), "members": query(s.db, "SELECT id,username,callsign,status,mime,created_at FROM members ORDER BY id DESC")}
	})
	s.handle(r, "POST", "accounts", "admin", func(c *request) any {
		return transaction(s.db, func(q database) any { return addUser(q, c.Data, "operator") })
	})
	s.handle(r, "POST", "accounts/:id/toggle", "admin", func(c *request) any {
		change(s.db, "UPDATE users SET enabled=?,revision=revision+1 WHERE id=? AND role='operator'", flagInt(yes(c.Data, "enabled")), c.id())
		return true
	})
	s.handle(r, "POST", "password", "all", func(c *request) any {
		c.limit("password", 6, 600)
		confirmPassword(c)
		p := newPassword(c.Data["password"])
		table := pick(c.role() == "member", "members", "users")
		transaction(s.db, func(q database) any {
			change(q, "UPDATE "+table+" SET password_hash=?,revision=revision+1 WHERE id=? AND revision=?", p, c.uid(), c.Session.Revision)
			if table == "members" {
				revokeCodes(q, c.uid())
			}
			return true
		})
		c.setCookie("", -1)
		return true
	})
	s.handle(r, "POST", "recovery/issue", "all", func(c *request) any {
		c.limit("recovery-issue", 6, 600)
		confirmPassword(c)
		id := c.uid()
		lifetime := int64(90 * 86400)
		if c.role() != "member" {
			if c.role() != "admin" {
				fail(403, "仅管理员可协助恢复。")
			}
			id = bound(c.Data["member_id"], 1, 1<<53-1)
			require(yes(c.Data, "verified") && one(s.db, "SELECT id FROM members WHERE id=? AND status='approved' AND mime<>''", id) != nil, "请核实已核准用户的执照与本人身份。")
			lifetime = 900
		}
		raw := strings.ToUpper(random(16))
		parts := []string{}
		for i := 0; i < len(raw); i += 4 {
			parts = append(parts, raw[i:i+4])
		}
		upsert(s.db, "member_recovery", "member_id", "token_hash,expires_at", id, digest([]byte(raw)), now()+lifetime)
		return M{"code": strings.Join(parts, "-"), "expires": now() + lifetime}
	})
	s.handle(r, "POST", "recovery/reset", "", func(c *request) any {
		c.limit("reset", 8, 900)
		d := c.Data
		code := strings.ToUpper(strings.ReplaceAll(strings.ReplaceAll(need(d, "code", 80), "-", ""), " ", ""))
		hash := digest([]byte(code))
		pw := newPassword(d["password"])
		return transaction(s.db, func(q database) any {
			u := one(q, "SELECT id,revision FROM members WHERE lower(username)=lower(?)", need(d, "username", 32))
			id := num(u, "id")
			backup := one(q, "SELECT member_id FROM member_recovery WHERE member_id=? AND token_hash=? AND expires_at>?", id, hash, now())
			mail := one(q, "SELECT member_id FROM member_mail_challenges WHERE member_id=? AND token_hash=? AND expires_at>? AND purpose='reset' AND revision=?", id, hash, now(), num(u, "revision"))
			require(u != nil && (backup != nil || mail != nil), "登录名或恢复码无效，或已过期。")
			change(q, "UPDATE members SET password_hash=?,revision=revision+1 WHERE id=? AND revision=?", pw, id, num(u, "revision"))
			revokeCodes(q, id)
			return true
		})
	})
}
func revokeCodes(q database, id int64) {
	exec(q, "DELETE FROM member_recovery WHERE member_id=?", id)
	exec(q, "DELETE FROM member_mail_challenges WHERE member_id=?", id)
}
func (s *desk) seedDemo() {
	pw := newPassword("73Desk-demo!")
	exec(s.db, "INSERT INTO users(username,display_name,password_hash,role) VALUES('demo','电台管理员',?,'admin')", pw)
	exec(s.db, "INSERT INTO members(username,callsign,password_hash,status,created_at) VALUES('member','TEST3B',?,'approved',?)", pw, ts())
	for i, call := range []string{"TEST1A", "TEST2B", "TEST4C"} {
		exec(s.db, "INSERT INTO stations(callsign,name,created_at) VALUES(?,?,?)", call, []string{"北岸电台", "城市俱乐部", "山顶便携台"}[i], ts())
	}
	transaction(s.db, func(q database) any {
		for i := 0; i < 54; i++ {
			demoCard(q, i)
		}
		for i := 0; i < 3; i++ {
			exec(q, "INSERT INTO requests(member_id,station_id,quantity,recipient,address,request_key,created_at) VALUES(1,?,1,?,?,?,?)", i+1, "演示用户", fmt.Sprintf("测试路 %d 号", i+1), random(16), ts())
		}
		return nil
	})
}
