package main

import (
	"archive/zip"
	"bytes"
	"crypto"

	"crypto/rsa"
	"crypto/sha256"
	"crypto/x509"
	"encoding/base64"
	"encoding/json"

	"fmt"
	"io"
	"os"
	"path/filepath"
	"regexp"
	"runtime"
	"strconv"
	"strings"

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

var versionRx = regexp.MustCompile(`^(0|[1-9][0-9]{0,6})\.(0|[1-9][0-9]{0,6})\.(0|[1-9][0-9]{0,6})\.(beta|release)$`)
var shaRx = regexp.MustCompile(`^[a-f0-9]{64}$`)

func checkVersion(ver, ch string) bool {
	m := versionRx.FindStringSubmatch(ver)
	return m != nil && m[4] == ch
}
func cmp(a, b string) int {
	parse := func(v string) []int {
		p := versionRx.FindStringSubmatch(v)
		require(p != nil, "版本格式有误。")
		parts := []int{}
		// 版本先比较三个数字。通道必须单独匹配，不能靠更换后缀升级。
		for i := 1; i <= 3; i++ {
			n, _ := strconv.Atoi(p[i])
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

// 发行标识身份、SPKI 和指纹随源码编译。启动和验签均只使用此公钥。
func sourcePublisher() *rsa.PublicKey {
	require(publisherEdition == edition, "发行标识与公钥归属不一致。")
	der, e := base64.StdEncoding.Strict().DecodeString(publisherSPKI)
	require(e == nil && digest(der) == publisherSHA256, "内置发布公钥指纹不符。")
	pk, e := x509.ParsePKIXPublicKey(der)
	key, ok := pk.(*rsa.PublicKey)
	require(e == nil && ok && key.N.BitLen() == 3072, "内置发布公钥无效。")
	return key
}

var releasePublisher = sourcePublisher()

func (s *desk) publisher() *rsa.PublicKey { return releasePublisher }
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
	require(num(m, "format") == 1 && m["app"] == "73desk" && m["domain"] == feedDomain && m["edition"] == edition && m["channel"] == ch && checkVersion(text(m["version"]), ch), "清单与本程序、发行标识或通道不匹配。")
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
		require(bytes.Contains(file, stampFor(platform, str(meta, "version"))), "程序版本、发行标识或平台不匹配。")
		if platform == hostPlatform {
			local = file
		}
	}
	require(len(local) > 0, "缺少本平台程序。")
	return local
}
func buildUpdateBundle(input, v string) []byte {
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
	return data.Bytes()
}

// 供更新中心审核。此路径既不接收签名私钥，也不产生可投递的 latest.json。
func prepareRelease(channel, notes, output, input string) {
	require(checkVersion(version, channel), "通道必须与构建版本一致。")
	note := validateNotes(strings.TrimSpace(string(readRegular(notes, 40000))))
	data := buildUpdateBundle(input, version)
	sha := digest(data)
	_ = unpack(data, M{"bytes": len(data), "sha256": sha, "version": version})
	spec := M{"app": "73desk", "domain": feedDomain, "edition": edition, "channel": channel, "version": version, "schema": schemaVersion, "notes": note}
	body, e := json.MarshalIndent(spec, "", "  ")
	must(e)
	body = append(body, '\n')
	must(os.Mkdir(output, 0700))
	writeFileNew(filepath.Join(output, sha+".73desk"), data)
	writeFileNew(filepath.Join(output, "spec.json"), body)
	writeFileNew(filepath.Join(output, "SHA256SUMS.txt"), []byte(sha+"  "+sha+".73desk\n"+digest(body)+"  spec.json\n"))
	fmt.Println("更新中心待审核包已生成", edition, version, len(data), sha)
}

func releaseCLI(args []string) {
	require(len(args) == 5 && args[0] == "prepare", "用法 73desk hota prepare 通道 说明文件 新输出目录 双平台程序目录。发布签名由更新中心处理。")
	prepareRelease(args[1], args[2], args[3], args[4])
}
