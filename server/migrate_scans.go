package main

import (
	"database/sql"
	"encoding/json"
	"strconv"
	"strings"
	"time"
)

// PHP 数字数组在缺少中间一项时会序列化为对象。保留原始下标，避免把校对内容归给另一张卡。
func indexedEdits(raw any) map[int]any {
	out := map[int]any{}
	switch v := raw.(type) {
	case nil:
	case []any:
		for i, item := range v {
			out[i] = item
		}
	case map[string]any:
		for k, item := range v {
			i, e := strconv.Atoi(k)
			require(e == nil && i >= 0 && i < 8 && strconv.Itoa(i) == k, "旧识卡草稿行号异常。")
			out[i] = item
		}
	default:
		fail(422, "旧识卡草稿数据格式异常。")
	}
	require(len(out) <= 8, "旧识卡草稿超出数量上限。")
	return out
}
func restoredRows(q database, original []M, edited any, hasEdit bool) ([]M, bool) {
	rows := []M{}
	if hasEdit {
		edits := indexedEdits(edited)
		for i := 0; i < 8; i++ {
			if val, ok := edits[i]; ok {
				row := fields(val)
				require(len(row) > 0, "旧草稿中的通联为空。")
				if i < len(original) {
					if str(row, "station_call") == "" {
						row["station_call"] = original[i]["station_call"]
					}
					if row["uncertain"] == nil {
						row["uncertain"] = original[i]["uncertain"]
					}
				}
				rows = append(rows, row)
			}
		}
	} else {
		rows = original
	}
	require(len(rows) <= 8, "旧草稿的单卡通联超出上限。")
	read := len(original) > 0
	clean := []M{}
	for _, row := range rows {
		// 不继承勾选、旧预览、模型会话标识或发送授权。已有手工校对的卡片跳过批量识别。
		x := M{"selected": false, "uncertain": row["uncertain"]}
		for _, k := range append([]string{"station_call", "peer_call"}, qsoKeys...) {
			x[k] = str(row, k)
			if x[k] != "" {
				read = true
			}
		}
		if id := num(row, "station_id"); id > 0 {
			st := one(q, "SELECT callsign,active FROM stations WHERE id=?", id)
			if st != nil {
				x["station_call"] = st["callsign"]
				if yes(st, "active") {
					x["station_id"] = id
				}
			}
			read = true
		} else if !hasEdit {
			matchStation(q, x)
		}
		clean = append(clean, x)
	}
	if len(clean) == 0 {
		clean = append(clean, M{"selected": false})
	}
	return clean, read
}
func restoreDraft(q database, b M) string {
	const broken = "旧版识卡批次不完整，请先在原版核对该批次。"
	var draft M
	require(json.Unmarshal([]byte(str(b, "draft")), &draft) == nil, broken)
	items := list(draft["items"])
	require(len(items) > 0 && len(items) <= 8, broken)
	edits := indexedEdits(draft["edits"])
	for idx := range edits {
		require(idx < len(items), broken)
	}
	photoCount := 0
	for i, item := range items {
		photos, ok := item["photos"].([]any)
		require(ok && (len(photos) == 1 || len(photos) == 2), broken)
		start := photoCount
		for _, photo := range photos {
			require(text(photo) == strconv.Itoa(photoCount), broken)
			photoCount++
		}
		original, ok := item["rows"].([]any)
		require(ok && len(original) <= 8, broken)
		for _, v := range original {
			require(len(fields(v)) > 0, broken)
		}
		edit, ok := edits[i]
		rows, read := restoredRows(q, list(original), edit, ok)
		items[i] = M{"rows": rows, "photo": start, "sides": len(photos), "read": read}
	}
	meta := query(q, "SELECT photo,length(bytes) AS size FROM scan_images WHERE batch=? ORDER BY photo", b["id"])
	require(len(meta) == photoCount, broken)
	for i, img := range meta {
		require(num(img, "photo") == int64(i) && num(img, "size") > 0, broken)
	}
	return jsonText(M{"items": items, "card_date": str(draft, "card_date")})
}
func migrateScans(db *sql.DB) {
	transaction(db, func(q database) any {
		instant := now()
		for _, b := range query(q, "SELECT * FROM scan_batches WHERE expires>? ORDER BY id", instant) {
			id := str(b, "id")
			require(requestPattern.MatchString(id), "旧版识卡批次编号无效。")
			require(num(b, "reading_until") <= instant, "仍有识卡请求在处理中，请等待原批次结束后重试。")
			result := str(b, "result")
			draft := "{}"
			if result == "" {
				draft = restoreDraft(q, b)
			} else {
				var ids []int64
				require(json.Unmarshal([]byte(result), &ids) == nil && len(ids) > 0 && len(ids) <= 8, "旧批次入账记录无效。")
				for _, cardID := range ids {
					require(one(q, "SELECT id FROM cards WHERE id=?", cardID) != nil, "旧识卡批次关联的台账不存在。")
				}
			}
			// 原版上传或完成入账后保留一小时。迁移沿用原过期时间。
			created := time.Unix(num(b, "expires")-3600, 0).Format("2006-01-02 15:04:05")
			exec(q, "INSERT INTO capture_batches(id,actor_id,expires,revision,draft,result,created_at) VALUES(?,?,?,?,?,?,?)", id, b["actor_id"], b["expires"], num(b, "version")+1, draft, result, created)
			if result == "" {
				exec(q, "INSERT INTO capture_photos(batch,photo,bytes) SELECT batch,photo,bytes FROM scan_images WHERE batch=?", id)
			}
		}
		// 仅清理新库中的旧格式缓存，外键级联删除旧图像。过期批次不恢复。
		exec(q, "DELETE FROM scan_batches")
		return nil
	})
}
func matchStation(q database, row M) {
	call := strings.ToUpper(str(row, "station_call"))
	row["station_call"] = call
	if call == "" || strings.Contains(call, "/") || strings.Contains(jsonText(row["uncertain"]), "station_call") {
		return
	}
	if st := one(q, "SELECT id FROM stations WHERE callsign=? AND active=1", call); st != nil {
		row["station_id"] = st["id"]
	}
}
