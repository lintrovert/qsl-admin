package main

import (
	"crypto/tls"
	"encoding/xml"
	"github.com/gin-gonic/gin"
	"log"
	"mime"
	"net"
	"net/http"
	"net/mail"
	"net/smtp"
	"net/url"
	"os"
	"strings"
	"time"
)

func mailAddress(v string) string {
	a, e := mail.ParseAddress(v)
	require(e == nil && a.Address == v && !strings.ContainsAny(v, "\r\n"), "邮箱格式不正确。")
	return v
}
func safeHeader(s string) string {
	require(!strings.ContainsAny(s, "\n\r\x00"), "请检查输入格式。")
	return s
}
func (s *desk) smtpProfile() M {
	cfg := secretConfig(s.db, s.dir, "smtp")
	if len(cfg) > 0 {
		return cfg
	}
	return M{"enabled": false, "host": "", "port": 587, "encryption": "tls", "auth": true, "username": "", "from_address": "", "from_name": brand, "reply_to": "", "timeout": 10}
}
func (s *desk) sendMail(to, subject, body string) {
	require(!s.demo, "演示环境不发送邮件。")
	cfg := s.smtpProfile()
	require(yes(cfg, "enabled"), "邮件服务未启用。")
	host := str(cfg, "host")
	target := serverName(host, num(cfg, "port"))
	cfgTLS := &tls.Config{ServerName: host, MinVersion: tls.VersionTLS12}
	timeout := time.Duration(max(2, min(30, num(cfg, "timeout")))) * time.Second
	errMsg := "SMTP 连接、认证或发送失败，请核对设置。"
	sock, e := net.DialTimeout("tcp", target, timeout)
	require(e == nil, errMsg)
	defer sock.Close()
	_ = sock.SetDeadline(time.Now().Add(timeout))
	mode := str(cfg, "encryption")
	if mode == "ssl" {
		sock = tls.Client(sock, cfgTLS)
	}
	client, e := smtp.NewClient(sock, host)
	require(e == nil, errMsg)
	defer client.Close()
	if mode == "tls" {
		require(client.StartTLS(cfgTLS) == nil, errMsg)
	}
	if yes(cfg, "auth") {
		require(mode != "none", "认证发信需要 TLS。")
		require(client.Auth(smtp.PlainAuth("", str(cfg, "username"), text(cfg["password"]), host)) == nil, errMsg)
	}
	from := mailAddress(str(cfg, "from_address"))
	mailAddress(to)
	require(client.Mail(from) == nil && client.Rcpt(to) == nil, errMsg)
	out, e := client.Data()
	require(e == nil, errMsg)
	header := (&mail.Address{Name: safeHeader(str(cfg, "from_name")), Address: from}).String()
	msg := "From: " + header + "\r\nTo: " + to + "\r\nSubject: " + mime.BEncoding.Encode("utf-8", subject) + "\r\nDate: " + time.Now().Format(time.RFC1123Z) + "\r\nMIME-Version: 1.0\r\nContent-Type: text/plain; charset=UTF-8\r\n"
	if r := str(cfg, "reply_to"); r != "" {
		msg += "Reply-To: " + mailAddress(r) + "\r\n"
	}
	_, e = out.Write([]byte(msg + "\r\n" + body + "\r\n"))
	require(e == nil && out.Close() == nil, errMsg)
	_ = client.Quit()
}
func (s *desk) challenge(u M, purpose, addr string) {
	id := num(u, "id")
	revision := num(u, "revision")
	prior := one(s.db, "SELECT issued_at FROM member_mail_challenges WHERE member_id=? AND purpose=?", id, purpose)
	require(num(prior, "issued_at")+60 <= now(), "请一分钟后再申请。")
	code := strings.ToUpper(random(16))
	pretty := []string{}
	for i := 0; i < len(code); i += 4 {
		pretty = append(pretty, code[i:i+4])
	}
	s.sendMail(addr, brand+" · "+pick(purpose == "bind", "验证邮箱", "找回密码"), "一次性验证码\n\n"+strings.Join(pretty, "-")+"\n\n15 分钟内有效。如非本人申请，请忽略。")
	transaction(s.db, func(q database) any {
		cur := find(q, "SELECT recovery_email FROM members WHERE id=? AND revision=?", id, revision)
		conflict(purpose != "reset" || str(cur, "recovery_email") == addr, "邮箱已变更。")
		upsert(q, "member_mail_challenges", "member_id,purpose", "address,token_hash,revision,issued_at,expires_at", id, purpose, addr, digest([]byte(code)), revision, now(), now()+900)
		return nil
	})
}

type qrzReply struct {
	XMLName  xml.Name `xml:"QRZDatabase"`
	Key      string   `xml:"Session>Key"`
	Error    string   `xml:"Session>Error"`
	Call     string   `xml:"Callsign>call"`
	Aliases  string   `xml:"Callsign>aliases"`
	First    string   `xml:"Callsign>fname"`
	Last     string   `xml:"Callsign>name"`
	Address  string   `xml:"Callsign>addr1"`
	Address2 string   `xml:"Callsign>addr2"`
	State    string   `xml:"Callsign>state"`
	Country  string   `xml:"Callsign>country"`
	Postal   string   `xml:"Callsign>zip"`
	Manager  string   `xml:"Callsign>qslmgr"`
}

func (s *desk) qrz(args url.Values) qrzReply {
	addr := "https://xmldata.qrz.com/xml/current/?" + strings.ReplaceAll(args.Encode(), "&", ";")
	req, e := http.NewRequest("GET", addr, nil)
	must(e)
	req.Header.Set("User-Agent", "73Desk/1.0")
	resp, e := s.client.Do(req)
	require(e == nil, "QRZ.COM 连接失败。")
	defer resp.Body.Close()
	var result qrzReply
	require(resp.StatusCode == 200 && xml.Unmarshal(readLimit(resp.Body, 1<<20), &result) == nil && result.Error == "", "目录未提供该记录，请检查账号权限或手动填写。")
	return result
}
func (s *desk) directory() M {
	if u, p := os.Getenv("QSL_ADMIN_QRZ_USER"), os.Getenv("QSL_ADMIN_QRZ_PASSWORD"); u != "" && p != "" && !s.demo {
		return M{"user": u, "pass": p, "env": true}
	}
	return secretConfig(s.db, s.dir, "qrz_com")
}
func (s *desk) connectionRoutes(r *gin.Engine) {
	s.handle(r, "GET", "connections", "admin", func(c *request) any {
		m := s.smtpProfile()
		m["saved"] = str(m, "password") != ""
		delete(m, "password")
		cfg := s.directory()
		return M{"smtp": m, "qrz": M{"username": str(cfg, "user"), "saved": str(cfg, "pass") != "", "env": yes(cfg, "env")}}
	})
	s.handle(r, "POST", "connections/:type", "admin", func(c *request) any {
		c.trusted()
		c.real()
		d := c.Data
		switch c.Param("type") {
		case "smtp":
			host := need(d, "host", 253)
			mode := str(d, "encryption")
			auth := yes(d, "auth")
			require(safeHost(host) && allowed(mode, "ssl", "tls", "none"), "请检查主机和 TLS 方式。")
			if mode == "none" {
				require(!auth && (host == "localhost" || net.ParseIP(host).IsLoopback()), "明文仅允许本机免认证测试。")
			}
			cfg := M{"enabled": yes(d, "enabled"), "host": host, "port": bound(d["port"], 1, 65535), "encryption": mode, "auth": auth, "username": field(d, "username", 254), "from_name": safeHeader(first(field(d, "from_name", 120), brand)), "from_address": mailAddress(need(d, "from_address", 254)), "reply_to": field(d, "reply_to", 254), "timeout": 10}
			if yes(d, "auth") {
				pw := safeHeader(text(d["password"]))
				if pw == "" {
					old := s.smtpProfile()
					for _, k := range []string{"host", "port", "username", "encryption"} {
						require(str(cfg, k) == str(old, k), "修改发信服务器或账号时需要重新填写授权码。")
					}
					pw = text(old["password"])
				}
				require(len(pw) > 0 && len(pw) <= 2048 && str(cfg, "username") != "", "请填写认证账号和授权码。")
				cfg["password"] = pw
			}
			if x := str(cfg, "reply_to"); x != "" {
				mailAddress(x)
			}
			sealConfig(s.db, s.dir, "smtp", cfg)
		case "test":
			c.limit("smtp-test", 5, 600)
			s.sendMail(mailAddress(need(d, "to", 254)), brand+" · 连接测试", "这是管理员发起的 SMTP 发信测试。")
		case "qrz":
			prev := s.directory()
			require(!yes(prev, "env"), "此账号由环境变量管理。")
			user := need(d, "username", 80)
			password := text(d["password"])
			if password == "" && str(prev, "user") == user {
				password = text(prev["pass"])
			}
			require(password != "" && len(password) <= 200, "请输入 QRZ.COM 密码。")
			sealConfig(s.db, s.dir, "qrz_com", M{"user": user, "pass": password})
		default:
			fail(404, "未知设置。")
		}
		return true
	})
	s.handle(r, "POST", "qrz", "staff", func(c *request) any {
		c.real()
		c.limit("qrz", 60, 600)
		call := callsign(str(c.Data, "callsign"))
		cfg := s.directory()
		require(str(cfg, "user") != "", "请先配置 QRZ.COM 查询服务。")
		login := s.qrz(url.Values{"username": {str(cfg, "user")}, "password": {text(cfg["pass"])}, "agent": {"73Desk-1.0"}})
		require(login.Key != "", "目录登录失败。")
		x := s.qrz(url.Values{"s": {login.Key}, "callsign": {call}})
		aliases := strings.FieldsFunc(strings.ToUpper(x.Aliases), func(r rune) bool { return strings.ContainsRune(",; ", r) })
		require((strings.ToUpper(x.Call) == call || allowed(call, aliases...)) && x.Address != "", "未找到匹配的详细地址。")
		return M{"recipient": first(strings.TrimSpace(x.First+" "+x.Last), call), "address": strings.TrimSpace(strings.Join([]string{x.Address, x.Address2, x.State, x.Country}, "\n")), "postal": x.Postal, "manager": x.Manager}
	})
	s.handle(r, "POST", "email/request", "member", func(c *request) any {
		c.limit("bind", 5, 600)
		confirmPassword(c)
		s.challenge(c.User, "bind", mailAddress(need(c.Data, "email", 254)))
		return true
	})
	s.handle(r, "POST", "email/confirm", "member", func(c *request) any {
		c.limit("bind-confirm", 12, 600)
		code := strings.ToUpper(strings.NewReplacer("-", "", " ", "").Replace(need(c.Data, "code", 80)))
		return transaction(s.db, func(q database) any {
			item := one(q, "SELECT address FROM member_mail_challenges WHERE member_id=? AND purpose='bind' AND revision=? AND token_hash=? AND expires_at>?", c.uid(), c.Session.Revision, digest([]byte(code)), now())
			require(item != nil, "验证码错误或已失效。")
			change(q, "UPDATE members SET recovery_email=? WHERE id=? AND revision=?", item["address"], c.uid(), c.Session.Revision)
			exec(q, "DELETE FROM member_mail_challenges WHERE member_id=?", c.uid())
			return true
		})
	})
	s.handle(r, "POST", "recovery/mail", "", func(c *request) any {
		c.limit("reset-mail", 5, 900)
		addr := mailAddress(need(c.Data, "email", 254))
		u := one(s.db, "SELECT id,revision,recovery_email FROM members WHERE lower(username)=lower(?)", need(c.Data, "username", 32))
		if u != nil && str(u, "recovery_email") == addr {
			func() {
				defer func() {
					if e := recover(); e != nil {
						log.Printf("73Desk 找回邮件发送失败 %T", e)
					}
				}()
				s.challenge(u, "reset", addr)
			}()
		}
		return true
	})
}
