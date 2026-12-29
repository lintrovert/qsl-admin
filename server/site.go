package main

import (
	"context"
	"crypto/tls"
	"crypto/x509"
	"fmt"
	"github.com/gin-gonic/gin"
	"golang.org/x/crypto/acme/autocert"
	"io"
	"log"
	"net"
	"net/http"
	"net/url"
	"path/filepath"
	"regexp"
	"strings"
	"sync"
	"time"
)

type transportState struct {
	mu                sync.Mutex
	handler           http.Handler
	public, challenge net.Listener
	active            string
	expires           int64
	busy              bool
	issue             string
}

var hostNameRx = regexp.MustCompile(`^([a-zA-Z0-9]([a-zA-Z0-9-]{0,61}[a-zA-Z0-9])?\.)*[a-zA-Z0-9]([a-zA-Z0-9-]{0,61}[a-zA-Z0-9])?$`)

func safeHost(host string) bool {
	return len(host) <= 253 && (net.ParseIP(host) != nil || hostNameRx.MatchString(host))
}
func siteAddress(scheme, address string) string {
	if address == "" {
		return ""
	}
	require(allowed(scheme, "http", "https") && !strings.ContainsAny(address, "?#@\\ \t\n\r"), "请填写域名或 IP，可带端口和部署目录。")
	if net.ParseIP(address) != nil && strings.Contains(address, ":") {
		address = "[" + address + "]"
	}
	if !strings.Contains(address, "://") {
		address = scheme + "://" + address
	}
	u, e := url.Parse(address)
	require(e == nil && u.Host != "" && u.User == nil && u.Scheme == scheme && safeHost(u.Hostname()) && !strings.HasSuffix(u.Host, ":"), "地址无效或协议不一致。")
	if u.Port() != "" {
		bound(u.Port(), 1, 65535)
	}
	parts := strings.Split(u.Path, "/")
	for _, p := range parts {
		require(p != "." && p != ".." && !strings.ContainsAny(p, "\\?#@") && !forbidden.MatchString(p), "不支持该部署路径。")
	}
	u.Host = strings.ToLower(u.Host)
	u.Path = strings.TrimSuffix(strings.TrimRight(u.Path, "/"), "/index.php") + "/"
	u.RawPath = ""
	return u.String()
}
func (s *desk) baseURL() string {
	s.tls.mu.Lock()
	current := s.tls.active
	s.tls.mu.Unlock()
	if current != "" {
		return current
	}
	return setting(s.db, "site_url")
}
func (s *desk) siteInfo() M {
	stored := setting(s.db, "site_url")
	state := &s.tls
	state.mu.Lock()
	defer state.mu.Unlock()
	return M{"stored": stored, "url": first(state.active, stored), "locked": state.active != "" || state.busy, "busy": state.busy, "active": state.active != "", "issue": state.issue, "expires": state.expires, "configured": setting(s.db, "site_tls") != ""}
}
func prepareTLS(base string, d M) M {
	require(base != "", "请先保存系统的站点地址。")
	u, e := url.Parse(base)
	must(e)
	host := u.Hostname()
	kind := str(d, "mode")
	require(allowed(kind, "upload", "auto"), "请选择证书方式。")
	cfg := M{"mode": kind, "host": host, "path": u.EscapedPath(), "port": 443}
	if kind == "upload" {
		port := bound(d["port"], 1, 65535)
		require(port != 80, "请选择独立的 HTTPS 端口。")
		cfg["port"] = port
		cfg["chain"] = need(d, "chain", 128<<10)
		cfg["key"] = need(d, "key", 128<<10)
	} else {
		require(net.ParseIP(host) == nil && strings.Contains(host, ".") && !regexp.MustCompile(`\.(local|localhost|internal|test|invalid|example|lan)$`).MatchString(host), "自动签发需要可公开验证的域名。")
		cfg["email"] = field(d, "email", 254)
		if str(cfg, "email") != "" {
			mailAddress(str(cfg, "email"))
		}
	}
	u.Scheme = "https"
	u.Host = net.JoinHostPort(host, str(cfg, "port"))
	if num(cfg, "port") == 443 {
		u.Host = strings.TrimSuffix(u.Host, ":443")
	}
	cfg["url"] = u.String()
	return cfg
}
func verifyChain(m M) tls.Certificate {
	pair, err := tls.X509KeyPair([]byte(str(m, "chain")), []byte(str(m, "key")))
	require(err == nil, "证书或私钥无效，请检查 PEM 和密钥配对。")
	var prev *x509.Certificate
	for _, raw := range pair.Certificate {
		cert, e := x509.ParseCertificate(raw)
		require(e == nil && time.Now().After(cert.NotBefore) && time.Now().Before(cert.NotAfter), "证书尚未生效或已过期。")
		if prev == nil {
			require(cert.VerifyHostname(strings.Trim(str(m, "host"), "[]")) == nil, "证书未包含站点域名或 IP。")
			pair.Leaf = cert
		} else {
			require(prev.CheckSignatureFrom(cert) == nil, "证书链顺序或签名不正确。")
		}
		prev = cert
	}
	return pair
}
func (s *desk) stopTLS() {
	st := &s.tls
	st.mu.Lock()
	defer st.mu.Unlock()
	if st.public != nil {
		st.public.Close()
		st.public = nil
	}
	if st.challenge != nil {
		st.challenge.Close()
		st.challenge = nil
	}
	st.busy = false
	st.expires = 0
	st.active = ""
	st.issue = ""
}
func (s *desk) enableTLS(m M, persist bool) {
	st := &s.tls
	st.mu.Lock()
	if st.busy || st.public != nil {
		st.mu.Unlock()
		fail(409, "内置 SSL 正在运行。")
	}
	st.busy = true
	st.mu.Unlock()
	complete := false
	defer func() {
		if !complete {
			s.stopTLS()
		}
	}()
	host := strings.Trim(str(m, "host"), "[]")
	port := str(m, "port")
	prefix := str(m, "path")
	if prefix == "" {
		prefix = "/"
	}
	u, err := url.Parse(str(m, "url"))
	require(err == nil && u.Scheme == "https" && u.Hostname() == host && safeHost(host), "证书地址无效。")
	cfg := &tls.Config{MinVersion: tls.VersionTLS12}
	clientCfg := &tls.Config{MinVersion: tls.VersionTLS12, ServerName: host}
	if str(m, "mode") == "upload" {
		pair := verifyChain(m)
		cfg.Certificates = []tls.Certificate{pair}
		roots := x509.NewCertPool()
		roots.AddCert(pair.Leaf)
		clientCfg.RootCAs = roots
	} else {
		require(str(m, "mode") == "auto" && port == "443", "证书方式不支持。")
		manager := &autocert.Manager{Prompt: autocert.AcceptTOS, Cache: autocert.DirCache(filepath.Join(s.dir, "certificates", "go")), Email: str(m, "email"), HostPolicy: autocert.HostWhitelist(host)}
		cfg = manager.TLSConfig()
		cfg.MinVersion = tls.VersionTLS12
		challenge, e := net.Listen("tcp", ":80")
		require(e == nil, "80 端口已被占用。")
		st.mu.Lock()
		st.challenge = challenge
		st.mu.Unlock()
		srv := &http.Server{Handler: manager.HTTPHandler(nil), ReadHeaderTimeout: 10 * time.Second}
		go srv.Serve(challenge)
	}
	ip := ""
	testhost := "127.0.0.1"
	if net.ParseIP(host).IsLoopback() {
		ip = host
		testhost = host
	}
	ln, e := net.Listen("tcp", net.JoinHostPort(ip, port))
	require(e == nil, "HTTPS 端口已被占用或没有监听权限。")
	st.mu.Lock()
	st.public = ln
	st.mu.Unlock()
	var h http.Handler = st.handler
	if prefix != "/" {
		h = http.StripPrefix(strings.TrimSuffix(u.Path, "/"), h)
	}
	server := &http.Server{Handler: h, ReadHeaderTimeout: 10 * time.Second, IdleTimeout: 90 * time.Second, ErrorLog: log.New(io.Discard, "", 0)}
	go server.Serve(tls.NewListener(ln, cfg))
	target := net.JoinHostPort(testhost, port)
	transport := &http.Transport{TLSClientConfig: clientCfg, TLSHandshakeTimeout: 95 * time.Second, DialContext: func(ctx context.Context, network, addr string) (net.Conn, error) {
		return new(net.Dialer).DialContext(ctx, "tcp", target)
	}}
	defer transport.CloseIdleConnections()
	probe := &http.Client{Timeout: 100 * time.Second, Transport: transport}
	res, e := probe.Get(str(m, "url") + "api/health")
	require(e == nil, "证书签发或 HTTPS 自检失败，请核对端口、证书和 DNS。")
	defer res.Body.Close()
	require(res.StatusCode == 200 && res.TLS != nil && len(res.TLS.PeerCertificates) > 0, "HTTPS 服务自检未通过。")
	notAfter := res.TLS.PeerCertificates[0].NotAfter
	if persist {
		sealConfig(s.db, s.dir, "site_tls", m)
	}
	st.mu.Lock()
	st.active = str(m, "url")
	st.busy = false
	st.expires = notAfter.Unix()
	st.issue = ""
	st.mu.Unlock()
	complete = true
	if str(m, "mode") == "upload" {
		go func() {
			select {
			case <-s.done:
				return
			case <-time.After(time.Until(notAfter)):
				st.mu.Lock()
				if st.public == ln {
					ln.Close()
					st.public = nil
					st.active = ""
					st.issue = "证书已过期，当前使用原站点地址。"
				}
				st.mu.Unlock()
			}
		}()
	}
}
func (s *desk) startServices(h http.Handler) {
	s.tls.handler = h
	if setting(s.db, "site_tls") != "" {
		go func() {
			s.gate.RLock()
			defer s.gate.RUnlock()
			defer func() {
				if recover() != nil {
					s.tls.mu.Lock()
					s.tls.issue = "内置 SSL 启动失败，已保留原访问地址，请核对证书和端口。"
					s.tls.mu.Unlock()
				}
			}()
			s.enableTLS(secretConfig(s.db, s.dir, "site_tls"), false)
		}()
	}
	go s.maintenance()
}
func (s *desk) settingsRoutes(r *gin.Engine) {
	s.handle(r, "GET", "site", "admin", func(c *request) any { return s.siteInfo() })
	s.handle(r, "POST", "site", "admin", func(c *request) any {
		value := siteAddress(str(c.Data, "scheme"), field(c.Data, "address", 1024))
		func() {
			st := &s.tls
			st.mu.Lock()
			defer st.mu.Unlock()
			conflict(!st.busy && st.active == "", "请先关闭内置 SSL，再修改协议或地址。")
			save(s.db, "site_url", value)
		}()
		return s.siteInfo()
	})
	s.handle(r, "POST", "site/tls", "admin", func(c *request) any {
		c.real()
		c.trusted()
		d := c.Data
		if str(d, "action") == "disable" {
			require(yes(d, "confirm"), "请先确认关闭内置 SSL。")
			require(!yes(s.siteInfo(), "busy"), "证书正在申请中。")
			exec(s.db, "DELETE FROM settings WHERE name='site_tls'")
			s.stopTLS()
		} else {
			require(yes(d, "confirm"), "请确认启用内置 SSL。")
			cfg := prepareTLS(setting(s.db, "site_url"), d)
			s.enableTLS(cfg, true)
		}
		return s.siteInfo()
	})
	s.connectionRoutes(r)
}

func serverName(host string, port int64) string { return net.JoinHostPort(host, fmt.Sprint(port)) }
