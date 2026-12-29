package main

import (
	"github.com/gin-gonic/gin"
)

const reqSQL = "SELECT r.*,s.callsign AS station_call,m.callsign AS peer_call,m.username,m.status AS verified,m.mime,c.status AS card_state FROM requests r JOIN members m ON m.id=r.member_id JOIN stations s ON s.id=r.station_id LEFT JOIN cards c ON c.id=r.card_id "

func submitProof(q database, id int64, img []byte, mime string) {
	require(mime != "", "请上传本人的电台执照。")
	change(q, "UPDATE members SET proof=?,mime=?,status='pending',reason='' WHERE id=? AND (status='rejected' OR (status='pending' AND mime=''))", img, mime, id)
}

func (s *desk) memberRoutes(r *gin.Engine) {
	s.handle(r, "GET", "mine", "member", func(c *request) any {
		out := M{"requests": query(s.db, reqSQL+"WHERE r.member_id=? ORDER BY r.id DESC", c.uid()), "cards": []M{}}
		if str(c.User, "status") == "approved" {
			call := str(c.User, "callsign")
			items := []M{}
			rows := query(s.db, "SELECT c.id,c.card_date,c.peer_call,c.direction,c.quantity,c.qso_date,c.qso_time,c.band,c.mode,c.status,c.carrier,c.tracking,c.sent_date,c.code,s.callsign AS station_call FROM cards c JOIN stations s ON s.id=c.station_id WHERE c.peer_call LIKE ? ORDER BY c.id DESC", "%"+call+"%")
			for _, m := range rows {
				if homeCall(str(m, "peer_call")) == call {
					items = append(items, m)
				}
			}
			out["cards"] = items
		}
		return out
	})
	s.handle(r, "POST", "mine/proof", "member", func(c *request) any {
		c.limit("proof", 6, 3600)
		img, mime := proof(c)
		submitProof(s.db, c.uid(), img, mime)
		return true
	})
	s.handle(r, "POST", "requests", "member", func(c *request) any {
		d := c.Data
		receipt := key(d)
		img, mime := proof(c)
		return transaction(s.db, func(q database) any {
			if done := one(q, "SELECT id FROM requests WHERE member_id=? AND request_key=?", c.uid(), receipt); done != nil {
				return done["id"]
			}
			u := find(q, "SELECT status,mime FROM members WHERE id=?", c.uid())
			if str(u, "status") == "rejected" || (str(u, "status") == "pending" && str(u, "mime") == "") {
				submitProof(q, c.uid(), img, mime)
			}
			id := num(d, "station_id")
			activeStation(q, id)
			return insert(q, "INSERT INTO requests(member_id,station_id,qso_date,band,mode,quantity,recipient,address,postal,message,request_key,created_at) VALUES(?,?,?,?,?,?,?,?,?,?,?,?)", c.uid(), id, optionalDay(str(d, "qso_date")), field(d, "band", 32), field(d, "mode", 24), bound(d["quantity"], 1, 9999), need(d, "recipient", 80), need(d, "address", 360), field(d, "postal", 20), field(d, "message", 300), receipt, ts())
		})
	})
	s.handle(r, "POST", "requests/:id/cancel", "member", func(c *request) any {
		change(s.db, "UPDATE requests SET status='cancelled' WHERE id=? AND member_id=? AND status='pending'", c.id(), c.uid())
		return true
	})
	s.handle(r, "GET", "requests", "staff", func(c *request) any {
		filters := ""
		args := []any{}
		if v := c.Query("status"); v != "" {
			filters = "WHERE r.status=? "
			args = append(args, v)
		}
		return M{"items": query(s.db, reqSQL+filters+"ORDER BY r.id DESC", args...), "members": query(s.db, "SELECT id,username,callsign,mime,created_at FROM members WHERE status='pending' AND mime<>'' ORDER BY id")}
	})
	s.handle(r, "GET", "members/:id/proof", "staff", func(c *request) any {
		m := find(s.db, "SELECT proof,mime FROM members WHERE id=? AND mime<>''", c.id())
		typ := str(m, "mime")
		require(allowed(typ, "image/jpeg", "image/png", "application/pdf"), "资料类型异常。")
		c.Header("Content-Security-Policy", "sandbox; default-src 'none'")
		c.Header("Content-Disposition", "inline")
		c.Context.Data(200, typ, []byte(text(m["proof"])))
		return nil
	})
	s.handle(r, "POST", "members/:id/review", "staff", func(c *request) any {
		d := c.Data
		id := c.id()
		state := str(d, "decision")
		require(allowed(state, "approved", "rejected"), "请选择审核决定。")
		reason := field(d, "reason", 240)
		require(state != "rejected" || reason != "", "请填写退回原因。")
		return transaction(s.db, func(q database) any {
			m := find(q, "SELECT callsign FROM members WHERE id=? AND status='pending' AND mime<>''", id)
			if state == "approved" {
				conflict(one(q, "SELECT id FROM members WHERE callsign=? AND status='approved'", str(m, "callsign")) == nil, "该呼号已经关联核准账号。")
			}
			change(q, "UPDATE members SET status=?,reason=? WHERE id=? AND status='pending'", state, reason, id)
			return true
		})
	})
	s.handle(r, "GET", "requests/:id", "staff", func(c *request) any {
		m := find(s.db, reqSQL+"WHERE r.id=?", c.id())
		matches := []M{}
		if str(m, "status") == "pending" {
			for _, v := range query(s.db, cardSQL+"WHERE c.status='draft' AND c.station_id=? AND c.quantity=? AND NOT EXISTS(SELECT 1 FROM requests r WHERE r.card_id=c.id)", num(m, "station_id"), num(m, "quantity")) {
				if homeCall(str(v, "peer_call")) == str(m, "peer_call") {
					matches = append(matches, v)
				}
			}
		}
		return M{"item": m, "candidates": matches}
	})
	s.handle(r, "POST", "requests/:id/review", "staff", func(c *request) any {
		id := c.id()
		d := c.Data
		return transaction(s.db, func(q database) any {
			m := find(q, reqSQL+"WHERE r.id=?", id)
			if str(d, "decision") == "rejected" {
				change(q, "UPDATE requests SET status='rejected',reason=? WHERE id=? AND status='pending'", need(d, "reason", 240), id)
				return true
			}
			require(str(d, "decision") == "approved", "请选择审核决定。")
			if str(m, "status") == "approved" {
				return m["card_id"]
			}
			require(str(m, "verified") == "approved" && str(m, "status") == "pending", "请先核准呼号并检查申请状态。")
			target := num(d, "card_id")
			if target == 0 {
				m["direction"] = "out"
				m["card_date"] = today()
				m["request_key"] = random(16)
				target = addCard(q, m, "", false)
			} else {
				item := card(q, target)
				require(num(m, "station_id") == num(item, "station_id") && num(m, "quantity") == num(item, "quantity") && str(m, "peer_call") == homeCall(str(item, "peer_call")) && str(item, "status") == "draft" && one(q, "SELECT id FROM requests WHERE card_id=?", target) == nil, "此待寄记录与申请不匹配或已被关联。")
				change(q, "UPDATE cards SET recipient=?,address=?,postal=?,updated_at=?,version=version+1 WHERE id=? AND status='draft'", m["recipient"], m["address"], m["postal"], ts(), target)
			}
			change(q, "UPDATE requests SET status='approved',card_id=? WHERE id=? AND status='pending'", target, id)
			return target
		})
	})
}
