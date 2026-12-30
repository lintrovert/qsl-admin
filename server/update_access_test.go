package main

import (
	"bytes"
	"crypto/rand"
	"crypto/rsa"
	"crypto/x509"
	"encoding/json"
	"encoding/pem"
	"os"
	"path/filepath"
	"strings"
	"testing"
)

func TestDottedReleaseVersions(t *testing.T) {
	for _, channel := range []string{"beta", "release"} {
		if !checkVersion("0.1.4."+channel, channel) {
			t.Fatal("有效的点分版本被拒绝")
		}
		for _, invalid := range []string{"V.0.1.4.beta", "0.1.4-beta.1", "0.1.4.beta.1", "0.1.4", "0.1.04.beta", "0.1.4.release.1", "0.1.4.BETA", "0.1.4." + pick(channel == "beta", "release", "beta")} {
			if checkVersion(invalid, channel) {
				t.Fatalf("错误接受 %q 到 %s", invalid, channel)
			}
		}
	}
	if cmp("0.1.4.beta", "0.1.3.beta") <= 0 || cmp("0.1.10.release", "0.1.9.beta") <= 0 || cmp("0.1.4.release", "0.1.4.beta") != 0 {
		t.Fatal("修订号应按前三个数字比较，不因切换通道自动提高")
	}
}

func TestLegacyOfferDoesNotBlockLogin(t *testing.T) {
	s := testDesk(t)
	save(s.db, "desk_updates", jsonText(M{
		"channel": "beta", "policy": "manual", "accept_push": true,
		"latest": M{"version": "1.0.0-beta.3", "expires": now() + 60}, "raw": "obsolete", "queue": "obsolete",
		"highest": M{"beta": M{"version": "1.0.0-beta.3"}, "release": M{"version": "0.1.5.release"}},
	}))
	p := s.updatePrefs()
	if p["latest"] != nil || p["raw"] != nil || p["queue"] != nil || s.notice() != "" || yes(s.updatesView(), "available") {
		t.Fatal("旧格式候选不应继续展示或执行")
	}
	if str(p, "channel") != "beta" || !yes(p, "accept_push") || str(p, "policy") != "manual" ||
		fields(p["highest"])["beta"] != nil || fields(p["highest"])["release"] == nil {
		t.Fatal("不能损坏其他通道的记录或已授权的接收偏好")
	}
}

func TestUpdateAccessStatus(t *testing.T) {
	s := testDesk(t)
	t.Setenv("DESK_SUPERVISED", "")
	// 缺失、空值、攻击者替换的文件都不应改变编译时信任。
	original := s.publisher()
	if original == nil || original.N.BitLen() != 3072 || publisherEdition != edition {
		t.Fatal("缺少对应发行版公钥")
	}
	der, err := x509.MarshalPKIXPublicKey(original)
	must(err)
	if digest(der) != publisherSHA256 {
		t.Fatal("公钥指纹不符")
	}
	k, err := rsa.GenerateKey(rand.Reader, 2048)
	must(err)
	other, err := x509.MarshalPKIXPublicKey(&k.PublicKey)
	must(err)
	f := filepath.Join(s.dir, "hota-publisher.pub")
	writeFileNew(f, pem.EncodeToMemory(&pem.Block{Type: "PUBLIC KEY", Bytes: other}))
	t.Setenv("QSL_ADMIN_HOTA_PUBLIC_KEY", "")
	must(os.Unsetenv("QSL_ADMIN_HOTA_PUBLIC_KEY"))
	if s.publisher() != original {
		t.Fatal("未配置变量时信任改变")
	}
	for _, path := range []string{"", f, filepath.Join(s.dir, "missing.pub")} {
		t.Setenv("QSL_ADMIN_HOTA_PUBLIC_KEY", path)
		v := s.updatesView()
		if s.publisher() != original || str(v, "publisher_fingerprint") != publisherSHA256 || str(v, "publisher_source") != "builtin" || yes(v, "ready") || yes(v, "push_ready") || yes(v, "supervised") {
			t.Fatal("环境或本地文件不应更改信任根")
		}
	}
	t.Setenv("DESK_SUPERVISED", "1")
	if !s.updatesReady() {
		t.Fatal("托管启动后应就绪")
	}
	v := s.updatesView()
	if !yes(v, "ready") || yes(v, "push_ready") || str(v, "policy") != "manual" || str(v, "channel") != "release" {
		t.Fatal("就绪状态不等于接收或安装授权")
	}
	save(s.db, "desk_updates", jsonText(M{"channel": "beta", "accept_push": true, "policy": "manual"}))
	v = s.updatesView()
	if !yes(v, "push_ready") || num(v, "schema") != schemaVersion || str(v, "app") != "73desk" || str(v, "policy") != "manual" {
		t.Fatal("接收状态错误")
	}
	body := jsonText(v)
	for _, forbidden := range []string{publisherSPKI, "npcsite_", "PRIVATE KEY", "hota-publisher.pub"} {
		if strings.Contains(body, forbidden) {
			t.Fatal("不应回显凭据或公钥内容")
		}
	}
	candidate := M{"app": "73desk", "domain": feedDomain, "format": 1, "edition": edition, "channel": "beta", "version": "9.9.9.beta", "schema": schemaVersion, "published": now(), "expires": now() + 3600, "sha256": digest([]byte("sample")), "bytes": 6, "notes": "本地模拟"}
	expectError(t, func() { s.verifyEnvelope(testSign(k, candidate), "beta", true) })
	expectError(t, func() { releaseCLI([]string{"keys", filepath.Join(s.dir, "keys")}) })
	expectError(t, func() { releaseCLI([]string{"pack", "beta", version, "notes", "key", "out", "in"}) })
}
func TestPrepareUnsignedRelease(t *testing.T) {
	ch := "release"
	if strings.HasSuffix(version, ".beta") {
		ch = "beta"
	}
	root := t.TempDir()
	src := filepath.Join(root, "build")
	out := filepath.Join(root, "check")
	note := filepath.Join(root, "notes.txt")
	writeFileNew(note, []byte("更新诊断\n双平台校验\n"))
	for _, platform := range []string{"windows-amd64", "linux-amd64"} {
		name := filepath.Join(src, filepath.FromSlash(platformExe(platform)))
		must(os.MkdirAll(filepath.Dir(name), 0700))
		writeFileNew(name, stampFor(platform, version))
	}
	prepareRelease(ch, note, out, src)
	entries, err := os.ReadDir(out)
	must(err)
	if len(entries) != 3 || fileExists(filepath.Join(out, "latest.json")) {
		t.Fatal("准备流程只能生成程序包、元数据和摘要")
	}
	var spec M
	must(json.Unmarshal(readRegular(filepath.Join(out, "spec.json"), 4096), &spec))
	if len(spec) != 7 || str(spec, "app") != "73desk" || str(spec, "edition") != edition || str(spec, "version") != version || str(spec, "channel") != ch || str(spec, "domain") != feedDomain || num(spec, "schema") != schemaVersion || str(spec, "notes") != "更新诊断\n双平台校验" {
		t.Fatal("待审核字段不完整")
	}
	payloads, err := filepath.Glob(filepath.Join(out, "*.73desk"))
	must(err)
	if len(payloads) != 1 {
		t.Fatal("缺少程序包")
	}
	data := readRegular(payloads[0], 1<<20)
	if filepath.Base(payloads[0]) != digest(data)+".73desk" {
		t.Fatal("包名与实测摘要不符")
	}
	content := unpack(data, M{"bytes": len(data), "sha256": digest(data), "version": version})
	if !bytes.Equal(content, stampFor(hostPlatform, version)) {
		t.Fatal("准备包无法回读")
	}
	expectError(t, func() { prepareRelease(pick(ch == "beta", "release", "beta"), note, filepath.Join(root, "other"), src) })
	must(os.WriteFile(filepath.Join(src, filepath.FromSlash(platformExe("linux-amd64"))), []byte("wrong edition"), 0600))
	expectError(t, func() { prepareRelease(ch, note, filepath.Join(root, "mixed"), src) })
}
