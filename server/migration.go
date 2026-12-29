package main

import (
	"bytes"
	"crypto/aes"
	"crypto/cipher"
	"database/sql"
	"encoding/base64"
	"encoding/json"
	"fmt"
	"io"
	"os"
	"path/filepath"
	"sort"
	"strings"
)

// 沿用原站点的 AES-256-GCM 封装。QRZ 是较早的无附加认证数据格式。
func keyFile(name string) string {
	if name == "qrz_com" {
		return "directory.key"
	}
	require(name == "connection" || allowed(name, encryptedNames()...), "未知服务配置。")
	return name + ".key"
}
func encryptedNames() []string {
	ids := []string{"bailian", "deepseek", "mimo", "smtp", "qrz_com", "site_tls"}
	return append(ids, extraSecrets...)
}
func aad(name string) []byte {
	if name == "qrz_com" {
		return nil
	}
	return []byte("qsl-admin:" + name)
}
func cipherFor(dir, name string, create bool) cipher.AEAD {
	f := filepath.Join(dir, keyFile(name))
	if _, err := os.Lstat(f); os.IsNotExist(err) && create {
		writeFileNew(f, randomBytes(32))
	}
	b := readRegular(f, 32)
	require(len(b) == 32, "服务密钥不完整，请恢复原密钥文件。")
	block, e := aes.NewCipher(b)
	must(e)
	g, e := cipher.NewGCM(block)
	must(e)
	return g
}
func secretConfig(q database, dir, name string) M {
	raw := setting(q, name)
	if raw == "" {
		return M{}
	}
	g := cipherFor(dir, name, false)
	b, e := base64.StdEncoding.DecodeString(raw)
	require(e == nil && len(b) > 28, "接口配置损坏，请恢复配套的数据库和密钥。")
	msg, e := g.Open(nil, b[:12], append(bytes.Clone(b[28:]), b[12:28]...), aad(name))
	require(e == nil, "接口配置校验失败，请恢复配套的数据库和密钥。")
	var v M
	require(json.Unmarshal(msg, &v) == nil && v != nil, "接口配置内容无效。")
	return v
}
func sealConfig(q database, dir, name string, m M) {
	g := cipherFor(dir, name, true)
	nonce := randomBytes(12)
	box := g.Seal(nil, nonce, []byte(jsonText(m)), aad(name))
	n := len(box) - 16
	raw := append(append(nonce, box[n:]...), box[:n]...)
	save(q, name, base64.StdEncoding.EncodeToString(raw))
}
func readRegular(path string, max int64) []byte {
	st, e := os.Lstat(path)
	require(e == nil && st.Mode().IsRegular() && st.Size() <= max, "必要的配置文件不完整或类型不支持，请检查数据目录。")
	b, e := os.ReadFile(path)
	must(e)
	return b
}
func writeFileNew(path string, data []byte) {
	f, e := os.OpenFile(path, os.O_CREATE|os.O_WRONLY|os.O_EXCL, 0600)
	must(e)
	defer f.Close()
	n, e := f.Write(data)
	must(e)
	require(n == len(data), "写入不完整。")
	must(f.Sync())
}
func sqliteOK(db *sql.DB) {
	var result string
	must(db.QueryRow("PRAGMA integrity_check").Scan(&result))
	require(result == "ok" && len(query(db, "PRAGMA foreign_key_check")) == 0, "数据库完整性或外键校验未通过。")
}
func verifyDirectory(dir string, report bool) {
	r := checkActiveDB(dir)
	defer r.Close()
	require(setting(r, "desk_edition") == edition, "数据库版本或发行版不匹配。")
	names := []string{}
	for _, k := range encryptedNames() {
		if setting(r, k) != "" {
			c := secretConfig(r, dir, k)
			require(len(c) > 0, "迁移后的服务配置为空。")
			if _, ok := providers[k]; ok {
				require(str(c, "key") != "", "模型凭据不完整。")
			}
			names = append(names, k)
		}
	}
	for _, k := range []string{"ai_routes", "desk_updates", "desk_tls"} {
		_ = config(r, k)
	}
	if report {
		sort.Strings(names)
		fmt.Printf("结构 v%d · %s · 完整性、外键与加密校验通过\n", schemaVersion, edition)
		for _, t := range []string{"users", "members", "stations", "cards", "card_qsos", "requests", "label_batches", "label_issues", "label_reprints", "settings"} {
			fmt.Printf("%s=%d ", t, count(r, "SELECT count(*) FROM "+t))
		}
		fmt.Println("\n已核对接口配置", strings.Join(names, "、"))
	}
}
func copySecretFile(source, target string) {
	b := readRegular(source, 16<<20)
	must(os.MkdirAll(filepath.Dir(target), 0700))
	writeFileNew(target, b)
}
func migrate(src, dest string) {
	src, e := filepath.Abs(src)
	must(e)
	dest, e = filepath.Abs(dest)
	must(e)
	require(!strings.EqualFold(src, dest), "必须使用独立目录。")
	_, e = os.Lstat(dest)
	require(os.IsNotExist(e), "目标目录已存在，请指定未使用的新目录。")
	infile := filepath.Join(src, "manager.sqlite")
	st, e := os.Lstat(infile)
	require(e == nil && st.Mode().IsRegular(), "未找到 PHP 版 manager.sqlite。")
	r := openDB(infile, true)
	defer r.Close()
	v := count(r, "PRAGMA user_version")
	require(v >= 1 && v <= 4, "迁移只接受 v1 至 v4 的 73Desk SQLite 库。")
	sqliteOK(r)
	must(os.MkdirAll(filepath.Dir(dest), 0700))
	temp, e := os.MkdirTemp(filepath.Dir(dest), ".desk-import-")
	must(e)
	defer os.RemoveAll(temp)
	// VACUUM INTO 获取包含已提交 WAL 数据的一致快照，从不对旧数据库执行 DDL。
	dbfile := filepath.Join(temp, "manager.sqlite")
	exec(r, "VACUUM INTO ?", dbfile)
	must(os.Chmod(dbfile, 0600))
	func() {
		db := openDB(dbfile, false)
		defer db.Close()
		sqliteOK(db)
		for _, row := range query(r, "SELECT name FROM sqlite_master WHERE type='table' AND name NOT LIKE 'sqlite_%'") {
			t := str(row, "name")
			quoted := "\"" + strings.ReplaceAll(t, "\"", "\"\"") + "\""
			require(count(r, "SELECT count(*) FROM "+quoted) == count(db, "SELECT count(*) FROM "+quoted), "原库在迁移期间有变化，请停止写入后重试。")
		}
		for _, item := range query(r, "SELECT name,value FROM settings") {
			name := str(item, "name")
			require(setting(db, name) == str(item, "value"), "设置已变化，请重新迁移。")
			if allowed(name, encryptedNames()...) {
				copySecretFile(filepath.Join(src, keyFile(name)), filepath.Join(temp, keyFile(name)))
			}
			if !allowed(name, encryptedNames()...) && requestName.MatchString(name) && fileExists(filepath.Join(src, name+".key")) {
				fail(422, "数据包含其他发行版的凭据，请使用对应发行版迁移工具。")
			}
		}

		certs := filepath.Join(src, "certificates")
		if _, err := os.Lstat(certs); err == nil {
			must(filepath.WalkDir(certs, func(p string, d os.DirEntry, e error) error {
				if e != nil {
					return e
				}
				if d.IsDir() {
					return nil
				}
				rel, e := filepath.Rel(src, p)
				if e != nil {
					return e
				}
				if !filepath.IsLocal(rel) || d.Type()&os.ModeSymlink != 0 {
					return fmt.Errorf("证书路径异常")
				}
				copySecretFile(p, filepath.Join(temp, rel))
				return nil
			}))
		}
		initDB(db)
		// 只继承更新偏好。PHP 已下载的软件、任务和运行指针不适用于新程序。
		old := config(db, "hota_state_"+edition)
		if len(old) > 0 {
			save(db, "desk_updates", jsonText(M{"channel": str(old, "channel"), "policy": str(old, "policy"), "accept_push": yes(old, "accept_push")}))
		}
		exec(db, "PRAGMA wal_checkpoint(TRUNCATE)")
	}()
	verifyDirectory(temp, true)
	_, e = os.Lstat(dest)
	require(os.IsNotExist(e), "目标目录已出现，迁移已中止。")
	must(os.Rename(temp, dest))
	fmt.Println("独立副本迁移完成。旧版数据库和登录凭据保持原样。")
}
func readLimit(reader io.Reader, n int64) []byte {
	b, e := io.ReadAll(io.LimitReader(reader, n+1))
	require(e == nil && int64(len(b)) <= n, "文件或服务响应超出限制。")
	return b
}
