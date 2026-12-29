package main

import (
	"archive/zip"
	"bytes"
	"crypto"
	"crypto/rand"
	"crypto/rsa"
	"crypto/sha256"
	"crypto/x509"
	"encoding/base64"
	"encoding/json"
	"encoding/pem"
	"fmt"
	"io"
	"os"
	"path/filepath"
	"regexp"
	"runtime"
	"strconv"
	"strings"
	"time"
	"unicode"
	"unicode/utf8"
)

const feedDomain = "otahelp.npcteam.com"
const maxUpdate = 64 << 20
const hostPlatform = runtime.GOOS + "-" + runtime.GOARCH
const buildStamp = "73desk-go/v1/" + edition + "/" + version + "/" + hostPlatform + "/end"
const updatePath = "/api/hota/push"

func feed(ch string) string {
	require(ch == "release" || ch == "beta", "请选择更新通道。")
	return "https://" + feedDomain + "/73desk/v1/" + edition + "/" + ch + "/"
}

var versionRx = regexp.MustCompile(`^(0|[1-9][0-9]{0,6})\.(0|[1-9][0-9]{0,6})\.(0|[1-9][0-9]{0,6})(?:-beta\.([1-9][0-9]{0,6}))?$`)
var shaRx = regexp.MustCompile(`^[a-f0-9]{64}$`)

func checkVersion(ver, ch string) bool {
	m := versionRx.FindStringSubmatch(ver)
	return m != nil && (ch == "beta" && m[4] != "" || ch == "release" && m[4] == "")
}
func cmp(a, b string) int {
	parse := func(v string) []int {
		p := versionRx.FindStringSubmatch(v)
		require(p != nil, "版本格式有误。")
		parts := []int{}
		for i := 1; i <= 4; i++ {
			n, _ := strconv.Atoi(p[i])
			if i == 4 && n == 0 {
				n = 10000000
			}
			parts = append(parts, n)
		}
		return parts
	}
	aa, bb := parse(a), parse(b)
	for i, n := range aa {
		if n < bb[i] {
			return -1
		}
		if n > bb[i] {
			return 1
		}
	}
	return 0
}
func (s *desk) publisher() *rsa.PublicKey {
	name := strings.TrimSpace(os.Getenv("QSL_ADMIN_HOTA_PUBLIC_KEY"))
	if !filepath.IsAbs(name) {
		return nil
	}
	info, err := os.Lstat(name)
	if err != nil || !info.Mode().IsRegular() || info.Size() > 16384 {
		return nil
	}
	data, e := os.ReadFile(name)
	if e != nil {
		return nil
	}
	block, rest := pem.Decode(data)
	if block == nil || block.Type != "PUBLIC KEY" || len(bytes.TrimSpace(rest)) != 0 {
		return nil
	}
	pk, e := x509.ParsePKIXPublicKey(block.Bytes)
	key, ok := pk.(*rsa.PublicKey)
	if e != nil || !ok || key.N.BitLen() < 2048 || key.N.BitLen() > 8192 {
		return nil
	}
	return key
}
func signedObject(raw []byte, keys string) M {
	msg := "签名清单格式无效。"
	require(len(raw) > 0 && len(raw) <= 65536 && utf8.Valid(raw), msg)
	d := json.NewDecoder(bytes.NewReader(raw))
	d.UseNumber()
	tok, e := d.Token()
	require(e == nil && tok == json.Delim('{'), msg)
	fields := strings.Fields(keys)
	out := M{}
	for d.More() {
		tok, e = d.Token()
		k, ok := tok.(string)
		require(e == nil && ok && allowed(k, fields...) && out[k] == nil, msg)
		val, e := d.Token()
		require(e == nil, msg)
		if allowed(k, "schema", "format", "published", "expires", "bytes") {
			n, ok := val.(json.Number)
			require(ok, msg)
			i, e := n.Int64()
			require(e == nil && i > 0, msg)
			out[k] = i
		} else {
			v, ok := val.(string)
			require(ok && v != "", msg)
			out[k] = v
		}
	}
	tok, e = d.Token()
	require(e == nil && tok == json.Delim('}') && len(out) == len(fields) && d.Decode(new(any)) == io.EOF, msg)
	return out
}
func (s *desk) verifyEnvelope(raw []byte, ch string, fresh bool) M {
	key := s.publisher()
	require(key != nil, "请先安装受信任的 RSA 发布公钥。")
	wrap := signedObject(raw, "payload signature")
	decode := func(v any) []byte {
		b, e := base64.StdEncoding.Strict().DecodeString(text(v))
		require(e == nil && base64.StdEncoding.EncodeToString(b) == v, "签名编码无效。")
		return b
	}
	sig, payload := decode(wrap["signature"]), decode(wrap["payload"])
	hash := sha256.Sum256(payload)
	require(rsa.VerifyPKCS1v15(key, crypto.SHA256, hash[:], sig) == nil, "清单签名校验失败。")
	m := signedObject(payload, "format app domain edition schema version channel published expires notes bytes sha256")
	require(num(m, "format") == 1 && m["app"] == "73desk" && m["domain"] == feedDomain && m["edition"] == edition && m["channel"] == ch && checkVersion(text(m["version"]), ch), "清单与本程序、发行版或通道不匹配。")
	require(num(m, "schema") == schemaVersion && num(m, "bytes") <= maxUpdate && shaRx.MatchString(text(m["sha256"])), "安装包或数据库版本不兼容。")
	require(num(m, "published") <= now()+300 && num(m, "expires") > num(m, "published") && (!fresh || num(m, "expires") > now()), "清单未生效或已过期。")
	validateNotes(text(m["notes"]))
	return m
}
func validateNotes(notes string) string {
	require(utf8.ValidString(notes) && strings.TrimSpace(notes) != "" && utf8.RuneCountInString(notes) <= 6000 &&
		strings.IndexFunc(notes, func(r rune) bool { return unicode.IsControl(r) && r != '\r' && r != '\n' && r != '\t' }) < 0, "请填写 1 至 6000 字的纯文本更新日志。")
	return strings.TrimSpace(notes)
}
func platformExe(platform string) string {
	require(allowed(platform, "windows-amd64", "linux-amd64"), "不支持该平台。")
	return platform + "/73desk" + pick(platform == "windows-amd64", ".exe", "")
}
func stampFor(platform, v string) []byte {
	return []byte("73desk-go/v1/" + edition + "/" + v + "/" + platform + "/end")
}
func unpack(pkg []byte, meta M) []byte {
	require(int64(len(pkg)) == num(meta, "bytes") && digest(pkg) == str(meta, "sha256"), "程序包摘要或大小不符。")
	archive, e := zip.NewReader(bytes.NewReader(pkg), int64(len(pkg)))
	require(e == nil && len(archive.File) == 2, "请使用 Go 版双平台更新包。")
	seen := map[string]bool{}
	var local []byte
	for _, entry := range archive.File {
		platform := strings.Split(entry.Name, "/")[0]
		require(!seen[platform] && entry.Name == platformExe(platform) && entry.Mode().IsRegular() && entry.UncompressedSize64 <= 96<<20, "程序包文件不符合发行规范。")
		seen[platform] = true
		f, e := entry.Open()
		must(e)
		file := readLimit(f, 96<<20)
		f.Close()
		require(bytes.Contains(file, stampFor(platform, str(meta, "version"))), "程序版本、发行版或平台不匹配。")
		if platform == hostPlatform {
			local = file
		}
	}
	require(len(local) > 0, "缺少本平台程序。")
	return local
}
func releaseCLI(args []string) {
	if len(args) == 2 && args[0] == "keys" {
		dir := args[1]
		require(!fileExists(dir), "请使用全新的离线密钥目录。")
		must(os.MkdirAll(dir, 0700))
		private, e := rsa.GenerateKey(rand.Reader, 3072)
		must(e)
		priv, e := x509.MarshalPKCS8PrivateKey(private)
		must(e)
		pub, e := x509.MarshalPKIXPublicKey(&private.PublicKey)
		must(e)
		writeFileNew(filepath.Join(dir, "publisher.pem"), pem.EncodeToMemory(&pem.Block{Type: "PRIVATE KEY", Bytes: priv}))
		writeFileNew(filepath.Join(dir, "hota-publisher.pub"), pem.EncodeToMemory(&pem.Block{Type: "PUBLIC KEY", Bytes: pub}))
		fmt.Println("仅向站点分发 hota-publisher.pub，离线保管 publisher.pem。")
		return
	}
	require(len(args) == 7 && args[0] == "pack", "用法 73desk hota keys 离线目录 或 hota pack 通道 版本 说明文件 私钥 输出目录 双平台程序目录")
	ch, v, notes, keyFile, output, input := args[1], args[2], args[3], args[4], args[5], args[6]
	require(checkVersion(v, ch) && v == version, "请使用与版本和通道一致的发布程序。")
	keyFile, e := filepath.Abs(keyFile)
	must(e)
	for _, p := range []string{input, output} {
		root, e := filepath.Abs(p)
		must(e)
		rel, e := filepath.Rel(root, keyFile)
		require(e != nil || !filepath.IsLocal(rel), "私钥不能放入程序目录或发布目录。")
	}
	note := validateNotes(strings.TrimSpace(string(readRegular(notes, 40000))))
	block, _ := pem.Decode(readRegular(keyFile, 16384))
	require(block != nil && block.Type == "PRIVATE KEY", "请选择 PKCS#8 私钥。")
	p, e := x509.ParsePKCS8PrivateKey(block.Bytes)
	k, ok := p.(*rsa.PrivateKey)
	require(e == nil && ok && k.N.BitLen() >= 2048 && k.N.BitLen() <= 8192, "请选择受支持的 RSA 密钥。")
	var data bytes.Buffer
	z := zip.NewWriter(&data)
	for _, platform := range []string{"windows-amd64", "linux-amd64"} {
		file := platformExe(platform)
		raw := readRegular(filepath.Join(input, filepath.FromSlash(file)), 96<<20)
		require(bytes.Contains(raw, stampFor(platform, v)), "目标程序版本不符。")
		w, e := z.Create(file)
		must(e)
		_, e = w.Write(raw)
		must(e)
	}
	must(z.Close())
	require(data.Len() <= maxUpdate, "安装包超过 64 MiB。")
	sha := digest(data.Bytes())
	published := time.Now().Unix()
	meta := M{"format": 1, "app": "73desk", "domain": feedDomain, "edition": edition, "schema": schemaVersion, "channel": ch, "version": v, "notes": note, "sha256": sha, "bytes": data.Len(), "published": published, "expires": published + 90*86400}
	_ = unpack(data.Bytes(), meta)
	payload := []byte(jsonText(meta))
	hash := sha256.Sum256(payload)
	signature, e := rsa.SignPKCS1v15(rand.Reader, k, crypto.SHA256, hash[:])
	must(e)
	out := filepath.Join(output, "73desk", "v1", edition, ch)
	must(os.MkdirAll(out, 0755))
	writeFileNew(filepath.Join(out, sha+".73desk"), data.Bytes())
	writeFileNew(filepath.Join(out, "latest.json"), []byte(jsonText(M{"payload": payload, "signature": signature})))
	fmt.Println("签名完成", edition, v, "请先上传程序包，再发布和推送同一份 latest.json。")
}
