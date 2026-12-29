package main

import (
	"bufio"
	"crypto/ecdsa"
	"crypto/elliptic"
	"crypto/rand"
	"crypto/x509"
	"crypto/x509/pkix"
	"encoding/pem"
	"fmt"
	"io"
	"math/big"
	"net"
	"strings"
	"testing"
	"time"
)

func localPEM(host string) (string, string) {
	key, e := ecdsa.GenerateKey(elliptic.P256(), rand.Reader)
	must(e)
	cert := &x509.Certificate{SerialNumber: big.NewInt(1), Subject: pkix.Name{CommonName: host}, NotBefore: time.Now().Add(-time.Hour), NotAfter: time.Now().Add(time.Hour), IPAddresses: []net.IP{net.ParseIP(host)}, KeyUsage: x509.KeyUsageDigitalSignature, ExtKeyUsage: []x509.ExtKeyUsage{x509.ExtKeyUsageServerAuth}}
	raw, e := x509.CreateCertificate(rand.Reader, cert, cert, key.Public(), key)
	must(e)
	priv, e := x509.MarshalPKCS8PrivateKey(key)
	must(e)
	return string(pem.EncodeToMemory(&pem.Block{Type: "CERTIFICATE", Bytes: raw})), string(pem.EncodeToMemory(&pem.Block{Type: "PRIVATE KEY", Bytes: priv}))
}
func TestSiteAndCertificate(t *testing.T) {
	s := testDesk(t)
	s.seedDemo()
	a := siteTest(t, s)
	s.tls.handler = a.router
	a.login("demo", "73Desk-demo!", "admin")
	if s.baseURL() != "" {
		t.Fatal("未配置时地址应为空")
	}
	original := M{"scheme": "http", "address": "127.0.0.1:8093/desk/"}
	a.post("site", original)
	port := tempPort(t)
	cert, k := localPEM("127.0.0.1")
	params := M{"mode": "upload", "confirm": true, "port": port, "chain": cert, "key": k}
	info := fields(a.post("site/tls", params))
	if !yes(info, "locked") || s.baseURL() != "https://127.0.0.1:"+port+"/desk/" {
		t.Fatal("握手后未锁定 HTTPS")
	}
	a.send("POST", "site", original, 409)
	a.post("site/tls", M{"action": "disable", "confirm": true})
	if s.baseURL() != "http://127.0.0.1:8093/desk/" {
		t.Fatal("关闭 SSL 未恢复原设置")
	}
	taken, e := net.Listen("tcp4", "127.0.0.1:0")
	must(e)
	defer taken.Close()
	params["port"] = taken.Addr().(*net.TCPAddr).Port
	a.send("POST", "site/tls", params, 422)
	if yes(s.siteInfo(), "locked") {
		t.Fatal("端口冲突未恢复")
	}
	cert, k = localPEM("127.0.0.2")
	params["chain"] = cert
	params["key"] = k
	params["port"] = port
	a.send("POST", "site/tls", params, 422)
	if yes(s.siteInfo(), "locked") {
		t.Fatal("域名错误未释放设置")
	}
	a.post("site", M{"scheme": "https", "address": "radio.example.invalid/sub"})
	if s.baseURL() != "https://radio.example.invalid/sub/" || yes(s.siteInfo(), "active") {
		t.Fatal("外部反代方式不符")
	}
	a.post("site", M{"scheme": "https", "address": ""})
	if s.baseURL() != "" {
		t.Fatal("留空未恢复")
	}
}
func TestMailAndRecovery(t *testing.T) {
	s := testDesk(t)
	s.seedDemo()
	a := siteTest(t, s)
	a.login("demo", "73Desk-demo!", "admin")
	hook, e := net.Listen("tcp4", "127.0.0.1:0")
	must(e)
	defer hook.Close()
	inbox := make(chan string, 1)
	go func() {
		conn, e := hook.Accept()
		if e != nil {
			return
		}
		defer conn.Close()
		conn.SetDeadline(time.Now().Add(10 * time.Second))
		rd := bufio.NewReader(conn)
		fmt.Fprint(conn, "220 mail.test ESMTP\r\n")
		for {
			line, e := rd.ReadString('\n')
			if e != nil {
				return
			}
			if strings.HasPrefix(line, "DATA") {
				fmt.Fprint(conn, "354 enter data\r\n")
				var b strings.Builder
				for {
					line, e = rd.ReadString('\n')
					if e != nil {
						return
					}
					if line == ".\r\n" {
						break
					}
					b.WriteString(line)
				}
				inbox <- b.String()
			} else if strings.HasPrefix(line, "QUIT") {
				io.WriteString(conn, "221 bye\r\n")
				return
			}
			fmt.Fprint(conn, "250 OK\r\n")
		}
	}()
	a.post("connections/smtp", M{"host": "127.0.0.1", "port": hook.Addr().(*net.TCPAddr).Port, "encryption": "none", "auth": false, "enabled": true, "from_address": "desk@example.invalid"})
	m := siteTest(t, s)
	m.login("member", "73Desk-demo!", "member")
	m.post("email/request", M{"current_password": "73Desk-demo!", "email": "test@example.invalid"})
	body := <-inbox
	code := ""
	for _, line := range strings.Split(body, "\r\n") {
		if len(line) == 39 && strings.Count(line, "-") == 7 {
			code = line
		}
	}
	if code == "" || !strings.Contains(body, "To: test@example.invalid") {
		t.Fatal("测试邮件内容不符")
	}
	m.post("email/confirm", M{"code": code})
	m.send("POST", "email/confirm", M{"code": code}, 422)
	if str(fields(fields(m.get("me"))["user"]), "recovery_email") != "test@example.invalid" {
		t.Fatal("绑定邮箱失败")
	}
}
