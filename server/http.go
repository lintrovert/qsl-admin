package main

import (
	"database/sql"
	"encoding/json"
	"fmt"
	"github.com/gin-gonic/gin"
	"io"
	"io/fs"
	"log"
	"mime"
	"net"
	"net/http"
	"net/url"
	"os"
	"path"
	"strings"
	"sync"
	"time"
)

type desk struct {
	db           *sql.DB
	dir, address string
	demo         bool
	gate         sync.RWMutex
	mu           sync.Mutex
	sessions     map[string]*session
	done         chan struct{}
	client       *http.Client
	tls          transportState
	updates      updateState
	restart      chan bool
	switches     map[string]pendingSwitch
}
type session struct {
	ID, Revision, Until int64
	Role, Token, CSRF   string
}
type request struct {
	*gin.Context
	*desk
	User    M
	Session *session
	Data    M
}

func (s *desk) close() { close(s.done); s.stopTLS(); s.db.Close() }
func clientHTTP(timeout time.Duration) *http.Client {
	return &http.Client{Timeout: timeout, CheckRedirect: func(*http.Request, []*http.Request) error { return http.ErrUseLastResponse }}
}
func ipOf(r *http.Request) string { h, _, _ := net.SplitHostPort(r.RemoteAddr); return h }
func proxyOK(ip string) bool {
	if net.ParseIP(ip).IsLoopback() {
		return true
	}
	for _, p := range strings.Split(os.Getenv("QSL_ADMIN_TRUSTED_PROXIES"), ",") {
		if ip == strings.TrimSpace(p) && ip != "" {
			return true
		}
	}
	return false
}
func secure(r *http.Request) bool {
	return r.TLS != nil || proxyOK(ipOf(r)) && strings.EqualFold(r.Header.Get("X-Forwarded-Proto"), "https")
}
func direct(r *http.Request) bool {
	h := r.Host
	if host, _, err := net.SplitHostPort(h); err == nil {
		h = host
	}
	return (net.ParseIP(strings.Trim(h, "[]")).IsLoopback() || strings.EqualFold(h, "localhost")) && net.ParseIP(ipOf(r)).IsLoopback() && r.Header.Get("X-Forwarded-For") == "" && r.Header.Get("Forwarded") == "" && r.Header.Get("X-Forwarded-Proto") == ""
}
func (c *request) trusted() {
	if !secure(c.Request) && !direct(c.Request) {
		fail(403, "敏感操作仅允许本机回环或可信 HTTPS 入口。")
	}
}
func (c *request) uid() int64   { return num(c.User, "id") }
func (c *request) role() string { return str(c.User, "role") }
func (c *request) id() int64    { return bound(c.Param("id"), 1, 1<<53-1) }
func (c *request) real() {
	if c.demo {
		fail(403, "演示模式不保存凭据或连接外部服务。")
	}
}
func (c *request) limit(kind string, limit, seconds int) {
	addr := ipOf(c.Request)
	if f := c.GetHeader("X-Forwarded-For"); proxyOK(addr) && net.ParseIP(f) != nil {
		addr = f
	}
	k := digest([]byte(fmt.Sprintf("go:%s:%s:%d", kind, addr, c.uid())))
	t := now()
	n := transaction(c.db, func(q database) any {
		prev := one(q, "SELECT hits,until_ts FROM throttle WHERE bucket=?", k)
		n := 1
		end := t + int64(seconds)
		if num(prev, "until_ts") > t {
			n = int(num(prev, "hits")) + 1
			end = num(prev, "until_ts")
		}
		upsert(q, "throttle", "bucket", "hits,until_ts", k, n, end)
		return n
	}).(int)
	if n > limit {
		fail(429, "操作频繁，请稍后再试。")
	}
}
func (c *request) startSession(user M, role string) {
	token := random(32)
	sess := &session{ID: num(user, "id"), Revision: num(user, "revision"), Role: role, Token: token, CSRF: random(24), Until: now() + 12*3600}
	c.mu.Lock()
	if c.Session != nil {
		delete(c.sessions, c.Session.Token)
	}
	for k, s := range c.sessions {
		if s.Until <= now() {
			delete(c.sessions, k)
		}
	}
	c.sessions[token] = sess
	c.mu.Unlock()
	c.Session = sess
	c.setCookie(token, 12*3600)
}
func (c *request) setCookie(v string, age int) {
	http.SetCookie(c.Writer, &http.Cookie{Name: env("DESK_SESSION_NAME", "desk_go_"+edition), Value: v, Path: "/", MaxAge: age, HttpOnly: true, Secure: secure(c.Request), SameSite: http.SameSiteLaxMode})
}
func (c *request) resolve() {
	token, e := c.Cookie(env("DESK_SESSION_NAME", "desk_go_"+edition))
	if e != nil || token == "" {
		return
	}
	c.mu.Lock()
	s := c.sessions[token]
	c.mu.Unlock()
	if s == nil || s.Until <= now() {
		return
	}
	q := "SELECT id,username,display_name,role,revision FROM users WHERE enabled=1 AND id=? AND revision=?"
	if s.Role == "member" {
		q = "SELECT id,username,callsign, callsign AS display_name,'member' AS role,status,mime,reason,revision,recovery_email FROM members WHERE id=? AND revision=?"
	}
	if u := one(c.db, q, s.ID, s.Revision); u != nil && str(u, "role") == s.Role {
		c.User = u
		c.Session = s
	}
}
func (c *request) validateWrite() {
	if c.GetHeader("X-Desk-Request") != "1" {
		fail(403, "请求来源无法验证。")
	}
	if origin := c.GetHeader("Origin"); origin != "" {
		u, e := url.Parse(origin)
		if e != nil || !strings.EqualFold(u.Host, c.Request.Host) || !allowed(u.Scheme, "https", "http") || secure(c.Request) && u.Scheme != "https" {
			fail(403, "请从本站提交。")
		}
	}
	if c.Session != nil && c.GetHeader("X-CSRF-Token") != c.Session.CSRF {
		fail(403, "页面已过期，请刷新。")
	}
	ct, _, _ := mime.ParseMediaType(c.ContentType())
	if ct == "multipart/form-data" {
		c.Request.Body = http.MaxBytesReader(c.Writer, c.Request.Body, 26<<20)
		require(c.Request.ParseMultipartForm(1<<20) == nil, "上传未完成或文件过大。")
		for k, v := range c.Request.PostForm {
			if len(v) == 1 {
				c.Data[k] = v[0]
			}
		}
		return
	}
	if ct != "application/json" {
		fail(415, "需要 JSON 请求。")
	}
	c.Request.Body = http.MaxBytesReader(c.Writer, c.Request.Body, 1<<20)
	dec := json.NewDecoder(c.Request.Body)
	dec.UseNumber()
	require(dec.Decode(&c.Data) == nil && c.Data != nil && dec.Decode(new(any)) == io.EOF, "请求内容无效或超出限制。")
}

type action func(*request) any

func (s *desk) handle(r *gin.Engine, method, route, permission string, f action) {
	r.Handle(method, "/api/"+route, func(g *gin.Context) {
		if route == "database/switch" {
			s.gate.Lock()
			defer s.gate.Unlock()
		} else {
			s.gate.RLock()
			defer s.gate.RUnlock()
		}
		c := &request{Context: g, desk: s, Data: M{}}
		c.resolve()
		if permission != "" {
			if c.User == nil {
				fail(401, "请登录后继续。")
			}
			if !(permission == "all" || permission == c.role() || permission == "staff" && allowed(c.role(), "admin", "operator")) {
				fail(403, "当前账号无权执行此操作。")
			}
		}
		if method != "GET" {
			c.validateWrite()
			if c.Request.MultipartForm != nil {
				defer c.Request.MultipartForm.RemoveAll()
			}
		}
		res := f(c)
		if !c.Writer.Written() {
			c.JSON(200, M{"data": res})
		}
	})
}
func (s *desk) routes() http.Handler {
	gin.SetMode(gin.ReleaseMode)
	r := gin.New()
	r.RedirectTrailingSlash = false
	_ = r.SetTrustedProxies(nil)
	r.Use(func(g *gin.Context) {
		g.Header("Cache-Control", "no-store")
		g.Header("X-Content-Type-Options", "nosniff")
		g.Header("Referrer-Policy", "no-referrer")
		g.Header("X-Frame-Options", "DENY")
		g.Header("Content-Security-Policy", "default-src 'self'; script-src 'self'; style-src 'self' 'unsafe-inline'; img-src 'self' data: blob:; font-src 'self' data:; connect-src 'self'; frame-ancestors 'none'; object-src 'none'; base-uri 'self'; form-action 'self'")
		defer func() {
			if e := recover(); e != nil {
				p, ok := e.(problem)
				if !ok {
					log.Printf("73Desk %s %s %T", g.Request.Method, g.FullPath(), e)
					p = problem{500, "暂时无法处理，请检查服务状态。"}
				}
				if !g.Writer.Written() {
					g.AbortWithStatusJSON(p.Status, M{"error": p.Message})
				}
			}
		}()
		g.Next()
	})
	r.GET("/api/health", func(g *gin.Context) {
		info := M{"ok": true, "app": "73desk", "version": version, "display_version": "V." + version, "edition": edition}
		if nonce := os.Getenv(startupEnv); nonce != "" && g.GetHeader(startupHeader) == nonce && os.Getenv("DESK_SUPERVISED") == "1" {
			s.gate.RLock()
			defer s.gate.RUnlock()
			site := s.siteInfo()
			if yes(site, "configured") && !yes(site, "active") {
				g.Status(http.StatusServiceUnavailable)
				return
			}
			info["identity"] = buildStamp
		}
		g.JSON(200, info)
	})
	s.databaseRoutes(r)
	s.authRoutes(r)
	s.ledgerRoutes(r)
	s.memberRoutes(r)
	s.printRoutes(r)
	s.aiRoutes(r)
	s.scanRoutes(r)
	s.settingsRoutes(r)
	s.updateRoutes(r)
	// 路由由 Vue 的 hash 管理，部署在子目录时由反代去掉固定前缀。
	ui, _ := fs.Sub(files, "ui/dist")
	r.NoRoute(func(g *gin.Context) {
		if g.Request.Method != "GET" && g.Request.Method != "HEAD" {
			g.Status(404)
			return
		}
		name := strings.TrimPrefix(g.Request.URL.Path, "/")
		if name == "" {
			name = "index.html"
		}
		if name == "index.php" {
			// 旧书签只映射到允许的页面，不转发登录参数或写请求。
			bookmarks := map[string]string{"": "", "home": "home", "login": "", "member-login": "", "launch": "", "install": "", "scan": "scan", "scan-settings": "models", "site-settings": "settings", "cards": "cards", "labels": "labels", "agent": "agent", "requests": "requests", "accounts": "accounts", "updates": "updates", "mine": "mine", "apply": "apply", "stations": "stations", "reference": "reference", "mail-settings": "mail"}
			if page, ok := bookmarks[g.Query("view")]; ok {
				g.Header("Location", "./"+pick(page != "", "#"+page, ""))
				g.Status(302)
				return
			}
			g.Status(404)
			return
		}
		if !fs.ValidPath(name) || strings.HasPrefix(name, ".") {
			g.Status(404)
			return
		}
		b, e := fs.ReadFile(ui, name)
		if e != nil {
			g.Status(404)
			return
		}
		if strings.HasPrefix(name, "assets/") {
			g.Header("Cache-Control", "public,max-age=31536000,immutable")
		}
		ct := mime.TypeByExtension(path.Ext(name))
		if name == "manifest.webmanifest" {
			ct = "application/manifest+json"
		}
		if name == "index.html" {
			ct = "text/html; charset=utf-8"
		}
		g.Data(200, ct, b)
	})
	return r
}
