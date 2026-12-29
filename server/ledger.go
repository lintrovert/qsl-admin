package main

import (
	"encoding/csv"
	"fmt"
	"github.com/gin-gonic/gin"
	"regexp"
	"strings"
	"time"
)

var callRx = regexp.MustCompile(`^[A-Z0-9]+(/[A-Z0-9]+)*$`)
var letters = regexp.MustCompile(`[A-Z]`)
var digits = regexp.MustCompile(`[0-9]`)

func validCall(s string) bool {
	return len(s) >= 2 && len(s) <= 32 && letters.MatchString(s) && digits.MatchString(s) && callRx.MatchString(s)
}
func callsign(v string) string {
	s := strings.ToUpper(strings.TrimSpace(v))
	require(validCall(s), "呼号应包含字母和数字，可使用斜线。")
	return s
}
func homeCall(s string) string {
	parts := []string{}
	for _, p := range strings.Split(s, "/") {
		if len(p) >= 3 && digits.MatchString(p) && letters.MatchString(p[len(p)-1:]) {
			parts = append(parts, p)
		}
	}
	if len(parts) == 1 {
		return parts[0]
	}
	return s
}
func flagInt(ok bool) int {
	if ok {
		return 1
	}
	return 0
}
func activeStation(q database, id int64) M {
	st := one(q, "SELECT * FROM stations WHERE id=? AND active=1", id)
	require(st != nil, "请选择正在托管的台站。")
	return st
}

const cardSQL = "SELECT c.*,s.callsign AS station_call,s.name AS station_name FROM cards c JOIN stations s ON s.id=c.station_id "

func card(q database, id int64) M {
	m := find(q, cardSQL+"WHERE c.id=?", id)
	m["qsos"] = append([]M{qsoFields(m)}, query(q, "SELECT * FROM card_qsos WHERE card_id=? ORDER BY id", id)...)
	return m
}
func cardState(direction string) string {
	require(allowed(direction, "in", "out"), "请选择收卡或发卡。")
	return pick(direction == "in", "received", "draft")
}

var qsoKeys = []string{"qso_date", "qso_time", "frequency", "band", "mode", "rst_sent", "rst_received", "reply"}

func qsoFields(m M) M {
	row := M{}
	for _, k := range qsoKeys {
		row[k] = str(m, k)
	}
	return row
}
func basicQSO(m M) M {
	x := M{}
	for _, k := range qsoKeys {
		x[k] = field(m, k, 32)
	}
	optionalDay(str(x, "qso_date"))
	if str(x, "qso_time") != "" {
		_, e := time.Parse("15:04", str(x, "qso_time"))
		require(e == nil, "请用 UTC 24 小时制填写时间。")
	}
	if str(x, "frequency") != "" {
		x["frequency"] = frequency(str(x, "frequency"))
	}
	require(allowed(str(x, "reply"), "", "TNX", "PLS"), "回卡意愿无效。")
	x["mode"] = strings.ToUpper(field(m, "mode", 24))
	return x
}
func storeQSOs(q database, id int64, rows []M) {
	require(len(rows) > 0 && len(rows) <= 8, "每张实体卡只支持 1 至 8 条通联。")
	exec(q, "DELETE FROM card_qsos WHERE card_id=?", id)
	for i, row := range rows {
		x := basicQSO(row)
		if i == 0 {
			exec(q, "UPDATE cards SET qso_date=?,qso_time=?,frequency=?,band=?,mode=?,rst_sent=?,rst_received=?,reply=? WHERE id=?", x["qso_date"], x["qso_time"], x["frequency"], x["band"], x["mode"], x["rst_sent"], x["rst_received"], x["reply"], id)
		} else {
			exec(q, "INSERT INTO card_qsos(card_id,qso_date,qso_time,frequency,band,mode,rst_sent,rst_received,reply) VALUES(?,?,?,?,?,?,?,?,?)", id, x["qso_date"], x["qso_time"], x["frequency"], x["band"], x["mode"], x["rst_sent"], x["rst_received"], x["reply"])
		}
	}
}
func addCard(q database, m M, reserved string, scanned bool) int64 {
	idempotent := key(m)
	if row := one(q, "SELECT id FROM cards WHERE request_key=?", idempotent); row != nil {
		return num(row, "id")
	}
	station := num(m, "station_id")
	st := activeStation(q, station)
	call := callsign(str(m, "peer_call"))
	require(call != str(st, "callsign"), "本方和对方呼号不能相同。")
	date := day(str(m, "card_date"))
	direction := str(m, "direction")
	status := cardState(direction)
	code := reserved
	if code == "" {
		code = allocate(q, call, date, 1, 0)[0]
	}
	id := insert(q, "INSERT INTO cards(station_id,peer_call,direction,card_date,quantity,recipient,address,postal,notes,status,code,created_at,updated_at,request_key,scan_imported) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)", station, call, direction, date, bound(m["quantity"], 1, 9999), field(m, "recipient", 80), field(m, "address", 360), field(m, "postal", 20), field(m, "notes", 500), status, code, ts(), ts(), idempotent, flagInt(scanned))
	change(q, "UPDATE label_issues SET state='issued',card_id=? WHERE code=? AND state=?", id, code, pick(reserved != "", "reserved", "issued"))
	rows := list(m["qsos"])
	if len(rows) == 0 {
		rows = []M{m}
	}
	storeQSOs(q, id, rows)
	return id
}
func demoCard(q database, i int) {
	date := time.Now().AddDate(0, 0, -((i*17 + i/8*13) % 24)).Format(time.DateOnly)
	sent := i%5 == 0 || i%4 == 1
	peer := []string{"TEST3B", "JA1QSL", "DL2RAD", "VK3QSO", "K1DX", "G4ABC", "B1TEST", "F6WAV", "ZS6CQ"}[i%9]
	m := M{"peer_call": peer, "station_id": i%3 + 1, "card_date": date, "qso_date": date, "quantity": 1 + i%4, "request_key": random(16), "band": []string{"20m", "40m", "15m", "10m"}[i%4], "mode": []string{"FT8", "CW", "SSB", "FT4"}[i%4], "direction": pick(sent, "out", "in")}
	id := addCard(q, m, "", false)
	if sent && i%4 > 0 {
		exec(q, "UPDATE cards SET status=?,sent_date=?,carrier='模拟邮递' WHERE id=?", pick(i%2 == 0, "sent", "delivered"), date, id)
	}
}
func ledgerFilter(c *request) (string, []any) {
	where := " WHERE 1=1"
	args := []any{}
	for _, f := range []string{"station_id", "direction", "status", "mode"} {
		if v := c.Query(f); v != "" {
			where += " AND c." + f + "=?"
			args = append(args, v)
		}
	}
	if v := c.Query("from"); v != "" {
		where += " AND c.card_date>=?"
		args = append(args, day(v))
	}
	if v := c.Query("to"); v != "" {
		where += " AND c.card_date<=?"
		args = append(args, day(v))
	}
	if v := strings.ToUpper(strings.TrimSpace(c.Query("q"))); v != "" {
		require(len(v) < 130, "检索词过长。")
		v = "%" + strings.NewReplacer("*", "%", "?", "_").Replace(v) + "%"
		where += " AND (c.peer_call LIKE ? OR UPPER(c.tracking) LIKE ? OR c.code LIKE ? OR s.callsign LIKE ? OR UPPER(c.recipient) LIKE ?)"
		args = append(args, v, v, v, v, v)
	}
	return where, args
}
func overview(c *request) any {
	db := c.db
	totals := one(db, "SELECT count(*) AS records,COALESCE(SUM(quantity),0) AS total,COALESCE(SUM(CASE WHEN direction='in' THEN quantity ELSE 0 END),0) AS received,COALESCE(SUM(CASE WHEN status IN ('sent','delivered') THEN quantity ELSE 0 END),0) AS sent,COALESCE(SUM(CASE WHEN status='draft' THEN quantity ELSE 0 END),0) AS pending FROM cards")
	totals["requests"] = count(db, "SELECT count(*) FROM requests WHERE status='pending'")
	totals["licenses"] = count(db, "SELECT count(*) FROM members WHERE status='pending' AND mime<>''")
	totals["labels"] = count(db, "SELECT count(*) FROM label_batches WHERE used IS NULL")
	totals["stations"] = count(db, "SELECT count(*) FROM stations WHERE active=1")
	rows := query(db, "SELECT card_date,direction,sum(quantity) AS n FROM cards WHERE card_date>=? AND card_date<=? GROUP BY card_date,direction ORDER BY card_date", time.Now().AddDate(0, 0, -29).Format(time.DateOnly), today())
	return M{"totals": totals, "daily": rows, "recent": query(db, cardSQL+"ORDER BY c.id DESC LIMIT 6"), "today": today()}
}
func (s *desk) ledgerRoutes(r *gin.Engine) {
	s.handle(r, "GET", "overview", "staff", overview)
	s.handle(r, "GET", "stations", "all", func(c *request) any {
		if c.role() == "member" {
			return query(s.db, "SELECT id,callsign,name,active FROM stations WHERE active=1 ORDER BY callsign")
		}
		return query(s.db, "SELECT s.*,(SELECT count(*) FROM cards c WHERE c.station_id=s.id) AS records FROM stations s ORDER BY active DESC,callsign")
	})
	s.handle(r, "POST", "stations", "staff", func(c *request) any {
		d := c.Data
		call := callsign(str(d, "callsign"))
		return transaction(s.db, func(q database) any {
			conflict(one(q, "SELECT id FROM stations WHERE callsign=?", call) == nil, "此呼号已经登记。")
			return insert(q, "INSERT INTO stations(callsign,name,notes,created_at) VALUES(?,?,?,?)", call, field(d, "name", 80), field(d, "notes", 500), ts())
		})
	})
	s.handle(r, "PATCH", "stations/:id", "staff", func(c *request) any {
		d := c.Data
		change(s.db, "UPDATE stations SET name=?,notes=?,active=? WHERE id=?", field(d, "name", 80), field(d, "notes", 500), flagInt(yes(d, "active")), c.id())
		return true
	})
	s.handle(r, "GET", "cards", "staff", func(c *request) any {
		where, args := ledgerFilter(c)
		total := count(s.db, "SELECT count(*) FROM cards c JOIN stations s ON s.id=c.station_id"+where, args...)
		page := bound(c.DefaultQuery("page", "1"), 1, 1000000)
		size := bound(c.DefaultQuery("size", "15"), 1, 100)
		rows := query(s.db, cardSQL+where+" ORDER BY c.id DESC LIMIT ? OFFSET ?", append(args, size, (page-1)*size)...)
		result := M{"total": total, "items": rows}
		if total == 0 {
			v := str(one(s.db, "SELECT state FROM label_issues WHERE code=?", strings.ToUpper(strings.TrimSpace(c.Query("q")))), "state")
			if v == "reserved" {
				result["hint"] = "此标签尚未核销，请核对预打印批次。"
			} else if v != "" {
				result["hint"] = "编号已作废，请核对当前标签。"
			}
		}
		return result
	})
	s.handle(r, "GET", "export", "staff", func(c *request) any {
		where, args := ledgerFilter(c)
		rows, e := s.db.Query(bind(s.db, "SELECT s.callsign,c.peer_call,c.card_date,c.direction,c.quantity,c.status FROM cards c JOIN stations s ON s.id=c.station_id"+where+" ORDER BY c.id DESC"), args...)
		must(e)
		defer rows.Close()
		c.Header("Content-Type", "text/csv; charset=utf-8")
		c.Header("Content-Disposition", "attachment; filename=73Desk-"+today()+".csv")
		_, _ = c.Writer.Write([]byte{239, 187, 191})
		w := csv.NewWriter(c.Writer)
		defer w.Flush()
		must(w.Write([]string{"托管台站", "对方呼号", "登记日期", "方向", "张数", "状态"}))
		for rows.Next() {
			var a, b, d, f, x string
			var n int64
			must(rows.Scan(&a, &b, &d, &f, &n, &x))
			must(w.Write([]string{a, b, d, pick(f == "in", "收卡", "发卡"), fmt.Sprint(n), map[string]string{"received": "已收卡", "draft": "待寄", "sent": "已寄出", "delivered": "已签收"}[x]}))
		}
		must(rows.Err())
		return nil
	})
	s.handle(r, "GET", "cards/:id", "staff", func(c *request) any { return card(s.db, c.id()) })
	s.handle(r, "POST", "cards", "staff", func(c *request) any {
		return transaction(s.db, func(q database) any { id := addCard(q, c.Data, "", false); return card(q, id) })
	})
	s.handle(r, "PATCH", "cards/:id", "staff", func(c *request) any {
		d := c.Data
		id := c.id()
		return transaction(s.db, func(q database) any {
			prev := card(q, id)
			change(q, "UPDATE cards SET recipient=?,address=?,postal=?,notes=?,updated_at=?,version=version+1 WHERE id=? AND version=? AND status IN ('received','draft')", field(d, "recipient", 80), field(d, "address", 360), field(d, "postal", 20), field(d, "notes", 500), ts(), id, num(d, "version"))
			if rows := list(d["qsos"]); len(rows) > 0 {
				if yes(prev, "scan_imported") {
					validateEdited(q, prev, rows, yes(d, "duplicates_ok"))
				}
				storeQSOs(q, id, rows)
			}
			return card(q, id)
		})
	})
	s.handle(r, "POST", "cards/:id/send", "staff", func(c *request) any {
		d := c.Data
		date := day(str(d, "sent_date"))
		require(date <= today(), "寄出日期不能晚于今天。")
		change(s.db, "UPDATE cards SET status='sent',carrier=?,tracking=?,sent_date=?,version=version+1,updated_at=? WHERE id=? AND status='draft' AND version=?", need(d, "carrier", 60), field(d, "tracking", 100), date, ts(), c.id(), num(d, "version"))
		return true
	})
	s.handle(r, "POST", "cards/:id/sign", "all", func(c *request) any {
		return transaction(s.db, func(q database) any {
			id := c.id()
			if c.role() == "member" {
				item := card(q, id)
				if str(c.User, "status") != "approved" || homeCall(str(item, "peer_call")) != str(c.User, "callsign") {
					fail(403, "只能确认本人呼号对应的卡片。")
				}
			}
			change(q, "UPDATE cards SET status='delivered',version=version+1,updated_at=? WHERE id=? AND status='sent'", ts(), id)
			return true
		})
	})
}
