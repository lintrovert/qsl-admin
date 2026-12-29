package main

import (
	"golang.org/x/text/width"
	"regexp"
	"strconv"
	"strings"
)

var freqRx = regexp.MustCompile(`^[0-9]{1,10}(\.[0-9]{1,9})?$`)
var bandRx = regexp.MustCompile(`^([0-9]{1,6}(\.[0-9]{1,4})?) *(m|cm|mm|km)$`)
var modeRx = regexp.MustCompile(`^[A-Z0-9][A-Z0-9 +./()-]{0,23}$`)
var reportRx = regexp.MustCompile(`^([1-5][1-9N][1-9N]?(\+[0-9]{0,2})?|R?[+-][0-9]{1,2})( ?DB)?$`)
var timeRx = regexp.MustCompile(`^([01][0-9]|2[0-3]):?([0-5][0-9])( ?(UTC|Z))?$`)

func freqValue(s string) string {
	s = strings.TrimSpace(strings.TrimSuffix(strings.ToUpper(s), "MHZ"))
	n, e := strconv.ParseFloat(s, 64)
	if e != nil || !freqRx.MatchString(s) || n <= 0 {
		return ""
	}
	return strconv.FormatFloat(n, 'f', -1, 64)
}
func frequency(v string) string {
	n := freqValue(v)
	require(n != "", "请按 MHz 填写正数频率。")
	return n
}
func bandValue(v string) string {
	m := bandRx.FindStringSubmatch(strings.ToLower(v))
	if m == nil {
		return ""
	}
	n := freqValue(m[1])
	if n == "" {
		return ""
	}
	return n + m[3]
}
func similar(a, b M) bool {
	for _, k := range []string{"qso_time", "mode"} {
		if str(a, k) != "" && str(b, k) != "" && str(a, k) != strings.ToUpper(str(b, k)) {
			return false
		}
	}
	band := bandValue(str(b, "band"))
	if str(a, "band") != "" && band != "" && str(a, "band") != band {
		return false
	}
	f := freqValue(str(b, "frequency"))
	if f == "" && strings.HasSuffix(strings.ToUpper(str(b, "band")), "MHZ") {
		f = freqValue(str(b, "band"))
	}
	return str(a, "frequency") == "" || f == "" || str(a, "frequency") == f
}
func cleanScan(q database, row M, editing int64) M {
	v := M{}
	for _, k := range append([]string{"peer_call"}, qsoKeys...) {
		v[k] = strings.ToUpper(width.Fold.String(field(row, k, 64)))
	}
	id := num(row, "station_id")
	st := one(q, "SELECT callsign FROM stations WHERE id=? AND (active=1 OR id=(SELECT station_id FROM cards WHERE id=?))", id, editing)
	require(st != nil, "请为选中的通联选择托管台站。")
	v["station_id"] = id
	v["station_call"] = st["callsign"]
	v["peer_call"] = callsign(str(v, "peer_call"))
	require(str(v, "peer_call") != str(st, "callsign"), "本方和对方呼号不能相同。")
	require(day(str(v, "qso_date")) <= utcDay(), "通联日期不能晚于 UTC 今天。")
	if t := str(v, "qso_time"); t != "" {
		m := timeRx.FindStringSubmatch(t)
		require(m != nil, "请检查通联时间。")
		v["qso_time"] = m[1] + ":" + m[2]
	}
	if x := str(v, "frequency"); x != "" {
		v["frequency"] = frequency(x)
	}
	if band := str(v, "band"); band != "" {
		b := bandValue(band)
		require(b != "", "波段需包含单位，例如 20m。")
		v["band"] = b
	}
	require(str(v, "frequency") != "" || str(v, "band") != "", "请提供频率或波段。")
	mode := str(v, "mode")
	require(modeRx.MatchString(mode) && letters.MatchString(mode) && !allowed(mode, "UNKNOWN", "N/A", "NULL"), "请核对模式。")
	for _, k := range []string{"rst_sent", "rst_received"} {
		require(str(v, k) == "" || reportRx.MatchString(str(v, k)), "请检查信号报告，示例为 59、599 或 -12。")
	}
	require(allowed(str(v, "reply"), "", "TNX", "PLS"), "请检查回卡意愿。")
	duplicates := []string{}
	sql := "SELECT c.code,c.qso_time,c.mode,c.frequency,c.band FROM cards c WHERE c.station_id=? AND c.peer_call=? AND c.qso_date=? AND c.direction='in' AND c.id<>? UNION ALL SELECT c.code,x.qso_time,x.mode,x.frequency,x.band FROM cards c JOIN card_qsos x ON c.id=x.card_id WHERE c.station_id=? AND c.peer_call=? AND x.qso_date=? AND c.direction='in' AND c.id<>? ORDER BY code"
	for _, match := range query(q, sql, id, v["peer_call"], v["qso_date"], editing, id, v["peer_call"], v["qso_date"], editing) {
		if similar(v, match) {
			duplicates = append(duplicates, str(match, "code"))
		}
	}
	v["duplicates"] = duplicates
	return v
}
func validateEdited(q database, prev M, rows []M, ok bool) {
	seen := map[string]bool{}
	for i, x := range rows {
		x["station_id"] = prev["station_id"]
		x["peer_call"] = prev["peer_call"]
		row := cleanScan(q, x, num(prev, "id"))
		require(str(row, "qso_date") <= str(prev, "card_date"), "通联日期不能晚于收卡登记日期。")
		require(ok || len(row["duplicates"].([]string)) == 0, "存在疑似重复通联，请先确认。")
		k := jsonText(qsoFields(row))
		require(!seen[k], "同一卡片的通联不能重复。")
		seen[k] = true
		rows[i] = row
	}
}
func previewScan(q database, draft M) M {
	cardDate := day(str(draft, "card_date"))
	require(cardDate <= today(), "收卡登记日期不能晚于今天。")
	chosen := []M{}
	prev := []M{}
	problems := 0
	for i, item := range list(draft["items"]) {
		selected := []M{}
		for _, row := range list(item["rows"]) {
			if !yes(row, "selected") {
				continue
			}
			v := cleanScan(q, row, 0)
			require(str(v, "qso_date") <= cardDate, "收卡登记日期不能早于通联日期。")
			if len(selected) > 0 {
				require(num(selected[0], "station_id") == num(v, "station_id") && str(selected[0], "peer_call") == str(v, "peer_call"), "同一实体卡的本方与对方呼号必须一致。")
			}
			for _, prior := range prev {
				if num(prior, "station_id") == num(v, "station_id") && str(prior, "peer_call") == str(v, "peer_call") && str(prior, "qso_date") == str(v, "qso_date") && similar(v, prior) {
					require(str(prior, "qso_time") != str(v, "qso_time") || str(prior, "mode") != str(v, "mode") || str(prior, "frequency") != str(v, "frequency") || str(prior, "band") != str(v, "band"), "本批存在完全相同的通联，请只选一条。")
					v["duplicates"] = append(v["duplicates"].([]string), "本批其他通联")
				}
			}
			if len(v["duplicates"].([]string)) > 0 {
				problems++
			}
			prev = append(prev, v)
			selected = append(selected, v)
		}
		if len(selected) > 0 {
			chosen = append(chosen, M{"position": i + 1, "rows": selected, "station_id": selected[0]["station_id"], "peer_call": selected[0]["peer_call"], "notes": field(item, "notes", 500)})
		}
	}
	require(len(chosen) > 0, "请至少选择一条通联。")
	return M{"cards": chosen, "qsos": len(prev), "warnings": problems, "card_date": draft["card_date"]}
}
