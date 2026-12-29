package main

import (
	"crypto/ed25519"
	"crypto/rand"
	"crypto/tls"
	"crypto/x509"
	"crypto/x509/pkix"
	"encoding/pem"
	"math/big"
	"os"
	"path/filepath"
	"testing"
	"time"

	"github.com/go-sql-driver/mysql"
)

func TestMySQLInstanceTLS(t *testing.T) {
	const endpoint = "data.example.invalid:22601"
	client := mysql.NewConfig()
	client.Addr = endpoint
	for _, k := range []string{"DESK_MYSQL_TLS_ENDPOINT", "DESK_MYSQL_CA_FILE", "DESK_MYSQL_CERT_SHA256"} {
		t.Setenv(k, "")
	}
	if configureMySQLTransport(client, true) != nil || client.TLSConfig != "true" || client.TLS != nil {
		t.Fatal("普通 MySQL 应保留标准主机名验证")
	}
	t.Setenv("DESK_MYSQL_TLS_ENDPOINT", endpoint)
	if configureMySQLTransport(client, true) == nil {
		t.Fatal("配置不完整时不允许自动降级")
	}
	now := time.Now()
	pub, key, err := ed25519.GenerateKey(rand.Reader)
	if err != nil {
		t.Fatal(err)
	}
	root := &x509.Certificate{SerialNumber: big.NewInt(1), Subject: pkix.Name{CommonName: "测试 CA"}, NotBefore: now.Add(-2 * time.Hour), NotAfter: now.Add(time.Hour), IsCA: true, BasicConstraintsValid: true, KeyUsage: x509.KeyUsageCertSign}
	ca, err := x509.CreateCertificate(rand.Reader, root, root, pub, key)
	if err != nil {
		t.Fatal(err)
	}
	file := filepath.Join(t.TempDir(), "cloud-ca.pem")
	if err = os.WriteFile(file, pem.EncodeToMemory(&pem.Block{Type: "CERTIFICATE", Bytes: ca}), 0600); err != nil {
		t.Fatal(err)
	}
	t.Setenv("DESK_MYSQL_CA_FILE", file)
	leafKey, _, err := ed25519.GenerateKey(rand.Reader)
	if err != nil {
		t.Fatal(err)
	}
	leaf := func(names []string, until time.Time) *x509.Certificate {
		template := &x509.Certificate{SerialNumber: big.NewInt(2), Subject: pkix.Name{CommonName: "云数据库实例"}, DNSNames: names, NotBefore: now.Add(-time.Hour), NotAfter: until, ExtKeyUsage: []x509.ExtKeyUsage{x509.ExtKeyUsageServerAuth}}
		data, e := x509.CreateCertificate(rand.Reader, template, root, leafKey, key)
		if e != nil {
			t.Fatal(e)
		}
		cert, e := x509.ParseCertificate(data)
		if e != nil {
			t.Fatal(e)
		}
		return cert
	}
	valid := leaf(nil, now.Add(time.Hour))
	t.Setenv("DESK_MYSQL_CERT_SHA256", digest(valid.Raw))
	if configureMySQLTransport(client, false) == nil {
		t.Fatal("受信端点不能使用明文")
	}
	if err = configureMySQLTransport(client, true); err != nil {
		t.Fatal(err)
	}
	if client.AllowFallbackToPlaintext || client.TLS == nil || client.TLS.VerifyConnection == nil || client.TLS.MinVersion < tls.VersionTLS12 {
		t.Fatal("受信端点必须验证实例并禁止回退")
	}
	check := func(cert *x509.Certificate) error {
		return client.TLS.VerifyConnection(tls.ConnectionState{PeerCertificates: []*x509.Certificate{cert}})
	}
	if err = check(valid); err != nil {
		t.Fatal(err)
	}
	if check(leaf(nil, now.Add(20*time.Minute))) == nil {
		t.Fatal("同一 CA 下另一张实例证书不能替代原证书")
	}
	for _, bad := range []*x509.Certificate{leaf(nil, now.Add(-time.Minute)), leaf([]string{"other.example.invalid"}, now.Add(time.Hour))} {
		t.Setenv("DESK_MYSQL_CERT_SHA256", digest(bad.Raw))
		if configureMySQLTransport(client, true) != nil || check(bad) == nil {
			t.Fatal("错误的域名或过期证书不应通过")
		}
	}
	otherPub, otherKey, err := ed25519.GenerateKey(rand.Reader)
	if err != nil {
		t.Fatal(err)
	}
	another, err := x509.CreateCertificate(rand.Reader, root, root, otherPub, otherKey)
	if err != nil {
		t.Fatal(err)
	}
	if err = os.WriteFile(file, pem.EncodeToMemory(&pem.Block{Type: "CERTIFICATE", Bytes: another}), 0600); err != nil {
		t.Fatal(err)
	}
	t.Setenv("DESK_MYSQL_CERT_SHA256", digest(valid.Raw))
	if configureMySQLTransport(client, true) != nil || check(valid) == nil {
		t.Fatal("指纹一致但不受信任时必须拒绝")
	}
	client.Addr = "other.example.invalid:3306"
	if configureMySQLTransport(client, true) != nil || client.TLS != nil || client.TLSConfig != "true" {
		t.Fatal("专用配置不能污染其他 MySQL 连接")
	}
}
