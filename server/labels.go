package main

import (
	"fmt"
	"github.com/gin-gonic/gin"
	"strings"
)

func allocate(q database, call, date string, n int, batch int64) []string {
	slots := query(q, "SELECT serial,MAX(revision)+1 AS revision FROM label_issues WHERE peer_call=? AND card_date=? GROUP BY serial HAVING SUM(CASE WHEN state<>'released' THEN 1 ELSE 0 END)=0 ORDER BY serial LIMIT ?", call, date, n)
	last := count(q, "SELECT COALESCE(MAX(serial),0) FROM label_issues WHERE peer_call=? AND card_date=?", call, date)
	for len(slots) < n {
		last++
		slots = append(slots, M{"serial": last, "revision": 1})
	}
	codes := []string{}
	for i, v := range slots {
		serial, rev := num(v, "serial"), num(v, "revision")
		code := fmt.Sprintf("%s-%s-%04d", call, strings.ReplaceAll(date, "-", ""), serial)
		if rev > 1 {
			code += fmt.Sprintf("-R%d", rev)
		}
		var b, pos any
		if batch > 0 {
			b = batch
			pos = i + 1
		}
		exec(q, "INSERT INTO label_issues(peer_call,card_date,serial,revision,code,state,batch_id,position) VALUES(?,?,?,?,?,?,?,?)", call, date, serial, rev, code, pick(batch > 0, "reserved", "issued"), b, pos)
		codes = append(codes, code)
	}
	return codes
}

const batchSQL = "SELECT b.*,s.callsign AS station_call FROM label_batches b JOIN stations s ON s.id=b.station_id "

func labelBatch(q database, id int64) M {
	b := find(q, batchSQL+"WHERE b.id=?", id)
	// 核销后换号会作废原签，原行的 card_id 仍记录该批次实际使用的卡片。
	rows := query(q, "SELECT l.code,l.state,l.position,l.card_id,c.code AS active_code FROM label_issues l LEFT JOIN cards c ON l.card_id=c.id WHERE l.batch_id=? AND (l.state='reserved' OR l.card_id IS NOT NULL) ORDER BY l.position", id)
	b["items"] = rows
	b["stamp"] = digest([]byte(jsonText(rows)))
	return b
}
func printItems(q database, d M) M {
	b := num(d, "batch_id")
	k := str(d, "kind")
	require(allowed(k, "card", "address", "reserved"), "打印类型错误。")
	items := []M{}
	if k == "reserved" {
		rec := labelBatch(q, b)
		require(rec["used"] == nil, "本批次已核销。")
		for _, row := range list(rec["items"]) {
			items = append(items, M{"code": row["code"], "peer_call": rec["peer_call"], "station_call": rec["station_call"], "quantity": rec["cards_each"], "card_date": rec["card_date"], "direction": rec["direction"]})
		}
	} else {
		ids, _ := d["ids"].([]any)
		require(len(ids) > 0 && len(ids) <= 500, "请选中 1 到 500 条台账。")
		seen := map[int64]bool{}
		for _, v := range ids {
			id := number(v)
			require(id > 0 && !seen[id], "打印记录重复。")
			seen[id] = true
			item := card(q, id)
			if k == "address" {
				require(str(item, "address") != "" && str(item, "recipient") != "", "请先补齐收件人及地址。")
			}
			items = append(items, item)
		}
	}
	require(len(items) > 0, "暂无可打印标签。")
	return M{"items": items, "kind": k, "stamp": digest([]byte(k + jsonText(items)))}
}
func (s *desk) printRoutes(r *gin.Engine) {
	s.handle(r, "GET", "labels", "staff", func(c *request) any { return query(s.db, batchSQL+"ORDER BY b.id DESC") })
	s.handle(r, "GET", "labels/:id", "staff", func(c *request) any { return labelBatch(s.db, c.id()) })
	s.handle(r, "POST", "labels", "staff", func(c *request) any {
		d := c.Data
		token := key(d)
		return transaction(s.db, func(q database) any {
			if v := one(q, "SELECT id FROM label_batches WHERE request_key=? AND actor_id=?", token, c.uid()); v != nil {
				return labelBatch(q, num(v, "id"))
			}
			station := num(d, "station_id")
			st := activeStation(q, station)
			call := callsign(str(d, "peer_call"))
			require(call != str(st, "callsign"), "请核对对方呼号。")
			n := bound(d["quantity"], 1, 500)
			date := day(str(d, "card_date"))
			direction := str(d, "direction")
			cardState(direction)
			id := insert(q, "INSERT INTO label_batches(station_id,peer_call,card_date,direction,quantity,cards_each,notes,request_key,actor_id,created_at) VALUES(?,?,?,?,?,?,?,?,?,?)", station, call, date, direction, n, bound(d["cards_each"], 1, 9999), field(d, "notes", 500), token, c.uid(), ts())
			allocate(q, call, date, int(n), id)
			return labelBatch(q, id)
		})
	})
	s.handle(r, "POST", "labels/:id/settle", "staff", func(c *request) any {
		d := c.Data
		id := c.id()
		return transaction(s.db, func(q database) any {
			b := labelBatch(q, id)
			used := bound(d["used"], 0, num(b, "quantity"))
			if b["used"] != nil {
				conflict(num(b, "used") == used, "已按其他数量核销。")
				return b
			}
			rows := list(b["items"])
			conflict(str(d, "stamp") == str(b, "stamp") && int64(len(rows)) == num(b, "quantity"), "标签已经变化，请重新核对。")
			require(str(d, "used") != "", "请填写实际使用枚数。")
			for _, row := range rows[:used] {
				b["quantity"] = b["cards_each"]
				b["request_key"] = random(16)
				addCard(q, b, str(row, "code"), false)
			}
			exec(q, "UPDATE label_issues SET state='released' WHERE batch_id=? AND state='reserved'", id)
			change(q, "UPDATE label_batches SET used=?,closed_at=? WHERE id=? AND used IS NULL", used, ts(), id)
			return labelBatch(q, id)
		})
	})
	s.handle(r, "POST", "print/preview", "staff", func(c *request) any { return printItems(s.db, c.Data) })
	s.handle(r, "POST", "print/reissue", "staff", func(c *request) any {
		d := c.Data
		token := key(d)
		require(yes(d, "confirm"), "请先确认旧码作废。")
		return transaction(s.db, func(q database) any {
			if old := one(q, "SELECT id FROM label_reprints WHERE actor_id=? AND request_key=?", c.uid(), token); old != nil {
				return printItems(q, d)
			}
			job := printItems(q, d)
			conflict(str(job, "stamp") == str(d, "stamp"), "编号或记录已变化，请重新预览。")
			k := str(job, "kind")
			var b any
			if k == "reserved" {
				b = num(d, "batch_id")
			}
			rid := insert(q, "INSERT INTO label_reprints(request_key,actor_id,kind,batch_id) VALUES(?,?,?,?)", token, c.uid(), k, b)
			if k == "reserved" {
				rec := labelBatch(q, number(b))
				exec(q, "UPDATE label_issues SET state='retired' WHERE batch_id=? AND state='reserved'", b)
				allocate(q, str(rec, "peer_call"), str(rec, "card_date"), int(num(rec, "quantity")), number(b))
			} else {
				for _, row := range list(job["items"]) {
					id := num(row, "id")
					code := allocate(q, str(row, "peer_call"), str(row, "card_date"), 1, 0)[0]
					change(q, "UPDATE label_issues SET state='retired' WHERE code=? AND state='issued'", str(row, "code"))
					change(q, "UPDATE label_issues SET card_id=? WHERE code=?", id, code)
					change(q, "UPDATE cards SET code=?,version=version+1,updated_at=? WHERE id=?", code, ts(), id)
					exec(q, "INSERT INTO label_reprint_cards(reprint_id,card_id) VALUES(?,?)", rid, id)
				}
			}
			return printItems(q, d)
		})
	})
}
