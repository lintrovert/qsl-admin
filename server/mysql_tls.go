package main

import (
	"crypto/sha256"
	"crypto/tls"
	"crypto/x509"
	"encoding/hex"
	"errors"
	"net"
	"os"
	"path/filepath"
	"strings"

	"github.com/go-sql-driver/mysql"
)

// 仅服务端可以绑定一个云实例的地址、受信 CA 和叶证书。网页不能指定信任源。
func configureMySQLTransport(c *mysql.Config, encrypted bool) error {
	endpoint := strings.TrimSpace(os.Getenv("DESK_MYSQL_TLS_ENDPOINT"))
	caPath := strings.TrimSpace(os.Getenv("DESK_MYSQL_CA_FILE"))
	pin := strings.ToLower(strings.ReplaceAll(strings.TrimSpace(os.Getenv("DESK_MYSQL_CERT_SHA256")), ":", ""))
	c.AllowFallbackToPlaintext = false
	c.TLS = nil
	c.TLSConfig = pick(encrypted, "true", "false")
	if endpoint == "" && caPath == "" && pin == "" {
		return nil
	}
	server, port, err := net.SplitHostPort(endpoint)
	if err != nil || server == "" || port == "" || !filepath.IsAbs(caPath) || !shaRx.MatchString(pin) {
		return errors.New("请完整配置 MySQL 专用地址、CA 证书绝对路径和叶证书 SHA-256。")
	}
	if !strings.EqualFold(endpoint, c.Addr) {
		return nil
	}
	if !encrypted {
		return errors.New("指定的云数据库必须使用加密连接。")
	}
	info, err := os.Lstat(caPath)
	if err != nil || !info.Mode().IsRegular() || info.Size() < 1 || info.Size() > 1<<20 {
		return errors.New("无法读取 MySQL 专用 CA 证书文件。")
	}
	pem, err := os.ReadFile(caPath)
	roots := x509.NewCertPool()
	if err != nil || !roots.AppendCertsFromPEM(pem) {
		return errors.New("MySQL 专用 CA 证书内容无效。")
	}
	expected, err := hex.DecodeString(pin)
	if err != nil || len(expected) != sha256.Size {
		return errors.New("MySQL 叶证书指纹格式不正确。")
	}
	c.TLSConfig = ""
	c.TLS = &tls.Config{
		ServerName: server, MinVersion: tls.VersionTLS12,
		// 部分云库签发的实例证书不含 SAN。用下方强制回调同时验证证书链、用途和实例身份。
		InsecureSkipVerify: true,
		VerifyConnection: func(state tls.ConnectionState) error {
			if len(state.PeerCertificates) == 0 {
				return errors.New("MySQL 未提供实例证书")
			}
			leaf := state.PeerCertificates[0]
			if sha256.Sum256(leaf.Raw) != [sha256.Size]byte(expected) {
				return errors.New("MySQL 实例证书指纹不匹配，请核对证书轮换")
			}
			intermediates := x509.NewCertPool()
			for _, issuer := range state.PeerCertificates[1:] {
				intermediates.AddCert(issuer)
			}
			opts := x509.VerifyOptions{Roots: roots, Intermediates: intermediates, KeyUsages: []x509.ExtKeyUsage{x509.ExtKeyUsageServerAuth}}
			if len(leaf.DNSNames) > 0 || len(leaf.IPAddresses) > 0 {
				opts.DNSName = server
			}
			_, err := leaf.Verify(opts)
			return err
		},
	}
	return nil
}
