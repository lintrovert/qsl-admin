package main

import (
	"crypto/sha256"
	"encoding/json"
	"os"
	"path/filepath"
	"strings"
	"testing"
)

func testDesk(t *testing.T) *desk {
	t.Helper()
	t.Setenv("QSL_ADMIN_HOTA_PUBLIC_KEY", "")
	t.Setenv("QSL_ADMIN_SCAN_ENDPOINT", "")
	t.Setenv("QSL_ADMIN_SCAN_MODEL", "")
	t.Setenv("QSL_ADMIN_SCAN_ENABLED", "0")
	t.Setenv("QSL_ADMIN_SCAN_API_KEY", "")
	dir := filepath.Join(t.TempDir(), "test")
	s := openDesk(dir, false)
	t.Cleanup(s.close)
	return s
}
func expectError(t *testing.T, fn func()) {
	t.Helper()
	defer func() {
		if e := recover(); e == nil {
			t.Error("未拒绝无效操作")
		} else if _, ok := e.(problem); !ok {
			panic(e)
		}
	}()
	fn()
}
func TestTransfer(t *testing.T) {
	s := testDesk(t)
	s.seedDemo()
	q := s.db
	sealConfig(q, s.dir, "bailian", M{"key": "fixture", "enabled": true})
	exec(q, "UPDATE members SET proof=?,mime='image/jpeg' WHERE id=1", []byte{0, 1, 2, 99, 251, 255})
	dst := openDB(filepath.Join(s.dir, "next.sqlite"), false)
	defer dst.Close()
	transfer(q, dst)
	if count(dst, "SELECT COUNT(*) FROM cards") != 54 || count(dst, "SELECT count(*) FROM label_issues") != 54 || !matches(str(find(dst, "SELECT password_hash FROM users WHERE id=1"), "password_hash"), "73Desk-demo!") {
		t.Error("数据或密码校验未通过")
	}
	if str(secretConfig(dst, s.dir, "bailian"), "key") != "fixture" {
		t.Error("配置遗失")
	}
	expectError(t, func() { transfer(q, dst) })
	for _, driver := range []string{"mysql", "postgres"} {
		specs := tableSpecs(q, driver)
		if len(specs) != len(tables) || !strings.Contains(specs[0].ddl, "PRIMARY KEY(id)") {
			t.Fatal("建表计划缺失")
		}
		for _, s := range specs {
			if len(s.order) == 0 {
				t.Fatal(s.name + " 缺少主键")
			}
		}
	}
}

// 密文和密码哈希由 legacy/php 分支用合成账号生成。测试不需要 PHP 或外部站点。
func legacyFixture(dir string) {
	must(os.MkdirAll(dir, 0700))
	var fixture map[string]string
	raw, err := os.ReadFile(filepath.Join("testdata", "php-v4.json"))
	must(err)
	must(json.Unmarshal(raw, &fixture))
	for _, name := range []string{"bailian", "smtp", "directory"} {
		k := sha256.Sum256([]byte("73Desk synthetic migration fixture / " + name))
		writeFileNew(filepath.Join(dir, name+".key"), k[:])
	}
	db := openDB(filepath.Join(dir, "manager.sqlite"), false)
	defer db.Close()
	for _, name := range []string{"schema.sql", "print-schema.sql", "002-member-recovery.sql", "003-recovery-email.sql", "004-scan.sql"} {
		sql, err := files.ReadFile("sql/" + name)
		must(err)
		exec(db, string(sql))
	}
	exec(db, "PRAGMA user_version=4")
	exec(db, "INSERT INTO users(username,display_name,password_hash,role) VALUES('tester','迁移测试员',?,'admin')", fixture["password_hash"])
	exec(db, "INSERT INTO stations(callsign,name,created_at) VALUES('TEST1A','测试台',?)", ts())
	exec(db, "INSERT INTO cards(station_id,peer_call,direction,card_date,qso_date,quantity,status,code,created_at,updated_at,request_key) VALUES(1,'TEST3B','in','2025-11-21','2025-11-21',2,'received','TEST3B-20251121-0001',?,?,?)", ts(), ts(), random(16))
	exec(db, "INSERT INTO label_issues(peer_call,card_date,serial,revision,code,state) VALUES('TEST3B','2025-11-21',1,1,'TEST3B-20251121-0001','issued')")
	exec(db, "INSERT INTO card_qsos(card_id,qso_date,mode) VALUES(1,'2025-11-21','CW')")
	for _, name := range []string{"bailian", "smtp", "qrz_com"} {
		save(db, name, fixture[name])
	}
	save(db, "site_url", "https://radio.example.invalid/desk/")
}
func TestMigration(t *testing.T) {
	dir := t.TempDir()
	src := filepath.Join(dir, "php")
	dst := filepath.Join(dir, "新库")
	t.Setenv("QSL_ADMIN_DATA_DIR", src)
	t.Setenv("QSL_ADMIN_QRZ_USER", "")
	t.Setenv("QSL_ADMIN_QRZ_PASSWORD", "")
	t.Setenv("QSL_ADMIN_SCAN_ENDPOINT", "")
	t.Setenv("QSL_ADMIN_SCAN_MODEL", "")
	legacyFixture(src)
	db := filepath.Join(src, "manager.sqlite")
	hash := sha256.Sum256(readRegular(db, 5<<20))
	migrate(src, dst)
	expectError(t, func() { migrate(src, dst) })
	if sha256.Sum256(readRegular(db, 5<<20)) != hash {
		t.Fatal("原库被改写")
	}
	s := openDesk(dst, false)
	defer s.close()
	user := find(s.db, "SELECT password_hash FROM users WHERE id=1")
	if !matches(str(user, "password_hash"), "migrate-demo-73") || matches(str(user, "password_hash"), "invalid") {
		t.Fatal("旧版登录校验错误")
	}
	row := card(s.db, 1)
	if str(row, "code") != "TEST3B-20251121-0001" || len(list(row["qsos"])) != 2 || count(s.db, "SELECT count(*) FROM label_issues") != 1 {
		t.Fatal("旧通联、编号或标签丢失")
	}
	if s.activeAI("scan").key != "synthetic-unit-credential" || str(s.directory(), "pass") != "synthetic-directory" || str(s.smtpProfile(), "password") != "synthetic-mail" || s.baseURL() != "https://radio.example.invalid/desk/" {
		t.Fatal("接口迁移错误")
	}
	must(os.Rename(filepath.Join(src, "bailian.key"), filepath.Join(src, "missing")))
	bad := filepath.Join(dir, "missing-copy")
	expectError(t, func() { migrate(src, bad) })
	if fileExists(bad) {
		t.Fatal("不完整迁移不应发布")
	}
}
