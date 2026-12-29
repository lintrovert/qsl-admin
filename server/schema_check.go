package main

import (
	"database/sql"
	"fmt"
	"strconv"
	"strings"
)

// integrity_check 和 foreign_key_check 不会发现整张表、列或唯一索引丢失。
// 以本程序随附的 SQL 作为基准，校验业务实际依赖的结构。
func verifySchema(db *sql.DB) {
	ref := schemaTemplate()
	defer ref.Close()
	for _, t := range tables {
		want := query(ref, "SELECT name,type,\"notnull\",pk FROM pragma_table_info(?) ORDER BY cid", t)
		require(len(want) > 0, "程序缺少表定义。")
		if kind(db) != "sqlite" {
			names := make([]string, len(want))
			for i, v := range want {
				names[i] = str(v, "name")
			}
			rows, e := db.Query("SELECT " + strings.Join(names, ",") + " FROM " + t + " WHERE 1=0")
			require(e == nil, "目标库缺少必要表或字段，请核对 "+t+"。")
			must(rows.Close())
			continue
		}
		actual := map[string]M{}
		for _, v := range query(db, "SELECT name,type,\"notnull\",pk FROM pragma_table_info(?) ORDER BY cid", t) {
			actual[str(v, "name")] = v
		}
		require(len(actual) > 0, "数据库缺少必要表 "+t+"，请核对原始备份。")
		for _, v := range want {
			k := str(v, "name")
			a := actual[k]
			require(a != nil && strings.EqualFold(str(a, "type"), str(v, "type")) && num(a, "pk") == num(v, "pk") && num(a, "notnull") == num(v, "notnull"), "数据库字段不完整或约束异常，请检查 "+t+"."+k+"。")
		}
		const refs = `SELECT "from","table","to",on_update,on_delete FROM pragma_foreign_key_list(?) ORDER BY "from","table","to"`
		require(jsonText(query(db, refs, t)) == jsonText(query(ref, refs, t)), "外键定义不一致，请检查 "+t+"。")
		present := uniqueConstraints(db, t)
		for key, name := range uniqueConstraints(ref, t) {
			require(present[key] != "", "缺少或更改了唯一约束 "+name+"，请核对原始备份。")
		}
	}
	if kind(db) != "sqlite" {
		require(setting(db, "desk_schema") == strconv.Itoa(schemaVersion), "业务库的结构版本不匹配。")
	}
}
func uniqueConstraints(q database, t string) map[string]string {
	constraints := map[string]string{}
	for _, item := range query(q, `SELECT name,partial FROM pragma_index_list(?) WHERE "unique"=1 AND origin != 'pk'`, t) {
		name := str(item, "name")
		columns := query(q, "SELECT name, coll FROM pragma_index_xinfo(?) WHERE key=1 ORDER BY seqno", name)
		predicate := ""
		if yes(item, "partial") {
			stmt := str(find(q, "SELECT sql FROM sqlite_master WHERE type='index' AND name=?", name), "sql")
			words := strings.Fields(stmt)
			for i, word := range words {
				if strings.EqualFold(word, "WHERE") {
					predicate = strings.Join(words[i+1:], " ")
					break
				}
			}
		}
		constraints[jsonText(columns)+"|"+predicate] = name
	}
	return constraints
}
func checkCredentials(db *sql.DB, dir string) []string {
	var names []string
	for _, k := range encryptedNames() {
		if setting(db, k) == "" {
			continue
		}
		c := secretConfig(db, dir, k)
		require(len(c) > 0, "迁移后的服务配置为空。")
		if _, ok := providers[k]; ok {
			require(str(c, "key") != "", "模型凭据不完整。")
		}
		names = append(names, k)
	}
	// 只检查已经保存并启用的路由，不调用模型，也不将旧版已停用的计费方案自动转入新服务。
	routes := config(db, "ai_routes")
	for _, role := range []string{"agent", "scan"} {
		id := str(routes, role)
		if id == "" {
			continue
		}
		if _, ok := providers[id]; ok {
			require(setting(db, id) != "", fmt.Sprintf("已启用的 %s 服务缺少对应凭据，请恢复配套数据库。", role))
			_ = targetFor(db, dir, id, role, nil)
		}
	}
	_ = config(db, "desk_updates")
	return names
}
