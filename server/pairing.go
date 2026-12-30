package main

import (
	"bytes"
	"context"
	"encoding/json"
	"io"
	"net/http"
	"net/url"
	"regexp"
	"strings"
	"time"
)

// 与更新中心的一次性对接。Key 只随本次请求发往内置域名，站点令牌加密保存，只用于读取更新源。
const siteLinkName = "hota_site"
const hubAddress = "https://" + feedDomain

var pairKeyRx = regexp.MustCompile(`^npcpair_[A-Za-z0-9_-]{16,120}$`)
var siteTokenRx = regexp.MustCompile(`^npcsite_[A-Za-z0-9_-]{16,120}$`)

// 凭据缺失或无法解密时按未对接处理，管理员可以直接重新对接。
func (s *desk) siteLink() (link M) {
	defer func() {
		if recover() != nil {
			link = M{}
		}
	}()
	link = secretConfig(s.db, s.dir, siteLinkName)
	if !siteTokenRx.MatchString(str(link, "token")) || str(link, "edition") != edition {
		return M{}
	}
	return link
}

// 令牌只适用于对接时的通道。
func (s *desk) siteToken(ch string) string {
	link := s.siteLink()
	if str(link, "channel") != ch {
		return ""
	}
	return str(link, "token")
}
func (s *desk) pairingView(p M) {
	link := s.siteLink()
	p["hub"] = hubAddress
	p["paired"] = len(link) > 0
	if len(link) > 0 {
		p["paired_channel"] = str(link, "channel")
		p["paired_site"] = str(link, "site")
		p["paired_at"] = num(link, "paired")
	}
}
func switchChannel(p M, ch string) {
	if ch != str(p, "channel") {
		for _, k := range []string{"latest", "raw", "downloaded", "skip", "later", "checked"} {
			delete(p, k)
		}
	}
	p["channel"] = ch
}

type pairResult struct {
	Format      int    `json:"format"`
	App         string `json:"app"`
	Edition     string `json:"edition"`
	Channel     string `json:"channel"`
	Platform    string `json:"platform"`
	Domain      string `json:"domain"`
	Site        string `json:"site"`
	Token       string `json:"token"`
	Fingerprint string `json:"fingerprint"`
}

func (s *desk) requestPairing(key string) pairResult {
	ctx, cancel := context.WithTimeout(context.Background(), 10*time.Second)
	defer cancel()
	// 双平台同包，platform 固定为空。
	body := jsonText(M{"key": key, "app": "73desk", "edition": edition, "platform": ""})
	req, e := http.NewRequestWithContext(ctx, http.MethodPost, hubAddress+"/api/hota/pair", strings.NewReader(body))
	must(e)
	req.Header.Set("Content-Type", "application/json")
	req.Header.Set("Accept", "application/json")
	req.Header.Set("User-Agent", "73Desk-HOTA/1")
	const lost = "未能从更新中心取得结果，原设置未变。如果更新中心已显示对接完成，请刷新对接后使用新 Key。"
	resp, e := s.client.Do(req)
	require(e == nil, lost)
	defer resp.Body.Close()
	raw, e := io.ReadAll(io.LimitReader(resp.Body, 16385))
	require(e == nil && len(raw) <= 16384, lost)
	if resp.StatusCode != http.StatusOK {
		var reply struct {
			Error struct {
				Code string `json:"code"`
			} `json:"error"`
		}
		_ = json.Unmarshal(raw, &reply)
		// 只按约定的状态和代码给出本地提示，不转述远端内容。
		switch code := reply.Error.Code; {
		case resp.StatusCode == 404 && code == "invalid_key":
			fail(422, "对接 Key 无效、已使用或已过期，请在更新中心刷新对接。")
		case resp.StatusCode == 409 && code == "scope_mismatch":
			fail(409, "此 Key 不属于本程序或本发行版。Key 仍然有效，可用于正确的站点。")
		case resp.StatusCode == 429:
			fail(429, "尝试次数过多，请稍等一分钟再试。")
		case resp.StatusCode == 503 && code == "unavailable":
			fail(503, "更新中心暂时无法保存，Key 仍然有效，请稍后重试。")
		case resp.StatusCode == 400 && code == "invalid_request":
			fail(422, "更新中心未接受对接请求，请核对 Key 和程序版本。")
		case resp.StatusCode == 404 || resp.StatusCode == 405:
			fail(503, "更新中心暂不支持对接，请稍后再试。")
		}
		fail(503, "更新中心暂不可用，原设置未变。")
	}
	var r pairResult
	d := json.NewDecoder(bytes.NewReader(raw))
	valid := d.Decode(&r) == nil && d.Decode(new(any)) == io.EOF
	require(valid && r.Format == 1 && r.App == "73desk" && r.Edition == edition && r.Platform == "" && r.Domain == feedDomain &&
		allowed(r.Channel, "release", "beta") && siteTokenRx.MatchString(r.Token),
		"更新中心返回的对接范围与本站不符，已放弃，原设置未变。请在更新中心核对后刷新对接。")
	require(r.Fingerprint == s.updateAccess().fingerprint, "更新中心的验签公钥与本程序内置指纹不符，已放弃，原设置未变。请核对程序来源后刷新对接。")
	if u, e := url.Parse(r.Site); e != nil || u.Scheme != "https" || u.Host == "" || u.User != nil || len(r.Site) > 2048 {
		r.Site = ""
	}
	return r
}

// 调用方须持有更新锁。凭据与偏好在同一事务内替换，任何失败都保留原有设置。
func (s *desk) pair(p, d M) {
	address := strings.TrimSuffix(strings.TrimSpace(text(d["hub"])), "/")
	require(address == hubAddress, "更新中心地址须为 "+hubAddress+"。")
	key := strings.TrimSpace(text(d["key"]))
	require(pairKeyRx.MatchString(key), "请填写更新中心生成的完整对接 Key。")
	// Key 只能用一次，先确认本机密钥文件可用再发出请求。
	cipherFor(s.dir, siteLinkName, true)
	r := s.requestPairing(key)
	defer func() {
		if recover() != nil {
			fail(500, "Key 已使用，但本站未能保存对接结果，原设置未变。请在更新中心刷新对接后使用新 Key。")
		}
	}()
	switchChannel(p, r.Channel)
	p["accept_push"] = true
	p["message"] = "对接成功，已开启接收推送。"
	transaction(s.db, func(q database) any {
		sealConfig(q, s.dir, siteLinkName, M{"token": r.Token, "edition": edition, "channel": r.Channel, "site": r.Site, "paired": now()})
		require(str(secretConfig(q, s.dir, siteLinkName), "token") == r.Token, "对接凭据回读不符。")
		save(q, "desk_updates", jsonText(p))
		return nil
	})
}
