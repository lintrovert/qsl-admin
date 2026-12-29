package main

import (
	"crypto/sha256"
	"os"
	process "os/exec"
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
func TestMigration(t *testing.T) {
	php := os.Getenv("QSL_ADMIN_PHP")
	if php == "" {
		t.Skip("设置 QSL_ADMIN_PHP 后验证 PHP 密文")
	}
	dir := t.TempDir()
	src := filepath.Join(dir, "php")
	dst := filepath.Join(dir, "新库")
	t.Setenv("QSL_ADMIN_DATA_DIR", src)
	t.Setenv("QSL_ADMIN_QRZ_USER", "")
	t.Setenv("QSL_ADMIN_QRZ_PASSWORD", "")
	cmd := process.Command(php, "../tests/php-fixture.php", "isolated")
	if out, e := cmd.CombinedOutput(); e != nil {
		t.Fatal(e, string(out))
	}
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
