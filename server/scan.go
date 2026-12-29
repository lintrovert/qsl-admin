package main

import (
	"encoding/json"
	"fmt"
	"github.com/gin-gonic/gin"
)

func batchOf(q database, c *request) M {
	return find(q, "SELECT * FROM capture_batches WHERE id=? AND actor_id=? AND expires>?", c.Param("id"), c.uid(), now())
}
func openDraft(b M) M {
	var draft M
	must(json.Unmarshal([]byte(str(b, "draft")), &draft))
	draft["id"] = b["id"]
	draft["revision"] = b["revision"]
	draft["expires"] = b["expires"]
	if str(b, "result") != "" {
		var ids []int64
		must(json.Unmarshal([]byte(str(b, "result")), &ids))
		draft["result"] = ids
	}
	return draft
}
func ensureDraft(b M, c *request) {
	conflict(str(b, "result") == "" && num(b, "revision") == num(c.Data, "revision") && num(b, "busy_until") <= now(), "批次正在识别、已更改或已入账，请重新打开。")
}
func editedDraft(b M, d M) M {
	orig := openDraft(b)
	items := list(orig["items"])
	posted := list(d["items"])
	require(len(items) == len(posted) && len(items) > 0, "卡片数量已更改。")
	for i, x := range posted {
		rows := list(x["rows"])
		require(len(rows) > 0 && len(rows) <= 8, "每卡请保留 1 到 8 条通联。")
		items[i]["rows"] = rows
		items[i]["notes"] = field(x, "notes", 500)
	}
	return M{"items": items, "card_date": day(str(d, "card_date"))}
}
func (s *desk) scanRoutes(r *gin.Engine) {
	s.handle(r, "GET", "scans", "staff", func(c *request) any {
		exec(s.db, "DELETE FROM capture_batches WHERE expires<=?", now())
		const mine = "SELECT id,created_at,expires,revision,result FROM capture_batches WHERE actor_id=? AND expires>? AND "
		instant := now()
		drafts := query(s.db, mine+"result='' ORDER BY created_at DESC,id", c.uid(), instant)
		receipts := query(s.db, mine+"result<>'' ORDER BY created_at DESC,id LIMIT 5", c.uid(), instant)
		return append(drafts, receipts...)
	})
	s.handle(r, "POST", "scans", "staff", func(c *request) any {
		c.limit("upload", 20, 600)
		photos := [][]byte{}
		sides := 1
		if yes(c.Data, "sample") {
			photos = append(photos, samplePhoto())
		} else {
			require(c.Request.MultipartForm != nil, "请选择图片。")
			images := c.Request.MultipartForm.File["photos"]
			if yes(c.Data, "duplex") {
				sides = 2
			}
			require(len(images) > 0 && len(images)%sides == 0 && len(images) <= 8*sides, "最多 8 张实体卡，双面须按正反顺序成对上传。")
			total := 0
			for _, part := range images {
				require(part.Size <= 6<<20, "单幅图片最大 6 MB。")
				f, e := part.Open()
				must(e)
				img, n := normalizePhoto(f)
				f.Close()
				total += n
				require(total <= 24<<20, "每批图片合计不得超过 24 MB。")
				photos = append(photos, img)
			}
		}
		id := random(16)
		items := []M{}
		for i := 0; i < len(photos); i += sides {
			item := M{"photo": i, "sides": sides, "rows": []M{{"selected": false}}}
			if yes(c.Data, "sample") {
				item["sample"] = true
			}
			items = append(items, item)
		}
		return transaction(s.db, func(q database) any {
			exec(q, "DELETE FROM capture_batches WHERE expires<=?", now())
			require(count(q, "SELECT count(*) FROM capture_batches WHERE actor_id=? AND result=''", c.uid()) < 5, "每人最多保留五批，请先处理或丢弃草稿。")
			draft := M{"items": items, "card_date": today()}
			exec(q, "INSERT INTO capture_batches(id,actor_id,expires,draft,created_at) VALUES(?,?,?,?,?)", id, c.uid(), now()+3600, jsonText(draft), ts())
			for i, data := range photos {
				exec(q, "INSERT INTO capture_photos(batch,photo,bytes) VALUES(?,?,?)", id, i, data)
			}
			return M{"id": id}
		})
	})
	s.handle(r, "GET", "scans/:id", "staff", func(c *request) any { return openDraft(batchOf(s.db, c)) })
	s.handle(r, "GET", "scans/:id/photos/:n", "staff", func(c *request) any {
		b := batchOf(s.db, c)
		m := find(s.db, "SELECT bytes FROM capture_photos WHERE batch=? AND photo=?", b["id"], bound(c.Param("n"), 0, 15))
		c.DataImage(m["bytes"])
		return nil
	})
	s.handle(r, "DELETE", "scans/:id", "staff", func(c *request) any {
		change(s.db, "DELETE FROM capture_batches WHERE id=? AND actor_id=? AND result='' AND busy_until<=?", c.Param("id"), c.uid(), now())
		return true
	})
	s.handle(r, "POST", "scans/:id/read", "staff", readScan)
	for _, task := range []string{"save", "preview"} {
		s.handle(r, "POST", "scans/:id/"+task, "staff", func(c *request) any {
			return transaction(s.db, func(q database) any {
				b := batchOf(q, c)
				ensureDraft(b, c)
				draft := editedDraft(b, c.Data)
				candidate := ""
				out := M{"revision": num(b, "revision") + 1}
				if task == "preview" {
					preview := previewScan(q, draft)
					candidate = jsonText(preview)
					out["preview"] = preview
					out["token"] = digest([]byte(str(b, "id") + candidate + fmt.Sprint(out["revision"])))
				}
				change(q, "UPDATE capture_batches SET draft=?,preview=?,revision=revision+1 WHERE id=? AND revision=?", jsonText(draft), candidate, b["id"], b["revision"])
				return out
			})
		})
	}
	s.handle(r, "POST", "scans/:id/commit", "staff", func(c *request) any {
		d := c.Data
		require(yes(d, "confirm"), "请确认入账。")
		return transaction(s.db, func(q database) any {
			b := batchOf(q, c)
			if str(b, "result") != "" {
				return openDraft(b)["result"]
			}
			ensureDraft(b, c)
			conflict(str(b, "preview") != "" && str(d, "token") != "", "请先预览本次入账明细，再确认。")
			draft := openDraft(b)
			if one(q, "SELECT id FROM users WHERE id=? AND revision=? AND enabled=1", c.uid(), c.Session.Revision) == nil {
				fail(403, "账号权限已变化，请重新登录。")
			}
			preview := previewScan(q, draft)
			token := digest([]byte(str(b, "id") + jsonText(preview) + fmt.Sprint(b["revision"])))
			conflict(str(d, "token") == token && jsonText(preview) == str(b, "preview"), "通联或重复情况已变化，请重新检查。")
			require(num(preview, "warnings") == 0 || yes(d, "duplicates_ok"), "请核对疑似重复通联。")
			ids := []int64{}
			for _, item := range list(preview["cards"]) {
				item["direction"] = "in"
				item["card_date"] = preview["card_date"]
				item["quantity"] = 1
				item["request_key"] = "scan-" + str(b, "id") + "-" + str(item, "position")
				item["qsos"] = item["rows"]
				ids = append(ids, addCard(q, item, "", true))
			}
			exec(q, "DELETE FROM capture_photos WHERE batch=?", b["id"])
			change(q, "UPDATE capture_batches SET result=?,draft='{}',preview='',expires=?,revision=revision+1 WHERE id=? AND result='' AND revision=?", jsonText(ids), now()+3600, b["id"], b["revision"])
			return ids
		})
	})
}
func (c *request) DataImage(v any) { c.Context.Data(200, "image/jpeg", []byte(text(v))) }
func readScan(c *request) any {
	s := c.desk
	d := c.Data
	c.limit("read", 80, 600)
	b := batchOf(s.db, c)
	ensureDraft(b, c)
	draft := editedDraft(b, d)
	items := list(draft["items"])
	i := bound(d["position"], 1, int64(len(items))) - 1
	item := items[i]
	simple := yes(item, "sample")
	var a aiTarget
	if !simple {
		a = s.activeAI("scan")
		require(yes(d, "consent") && a.id != "" && str(d, "model_revision") == a.revision, "请核对模型并重新授权本次识别。")
	}
	until := now() + 165
	change(s.db, "UPDATE capture_batches SET busy_until=? WHERE id=? AND revision=? AND result='' AND busy_until<=?", until, b["id"], b["revision"], now())
	defer exec(s.db, "UPDATE capture_batches SET busy_until=0 WHERE id=? AND revision=? AND busy_until=?", b["id"], b["revision"], until)
	photos := [][]byte{}
	for x := int64(0); x < num(item, "sides"); x++ {
		pic := find(s.db, "SELECT bytes FROM capture_photos WHERE batch=? AND photo=?", b["id"], num(item, "photo")+x)
		photos = append(photos, []byte(text(pic["bytes"])))
	}
	rows := sampleRows()
	if !simple {
		rows = s.recognize(c.Request.Context(), a, photos)
	}
	if !simple {
		conflict(s.activeAI("scan").revision == a.revision, "识别时模型配置已变化，请刷新。")
	}
	for _, row := range rows {
		row["selected"] = false
		matchStation(s.db, row)
	}
	item["read"] = true
	item["rows"] = rows
	draft["items"] = items
	change(s.db, "UPDATE capture_batches SET busy_until=0,revision=revision+1,draft=?,preview='' WHERE id=? AND revision=? AND busy_until=? AND expires>?", jsonText(draft), b["id"], b["revision"], until, now())
	return openDraft(batchOf(s.db, c))
}
