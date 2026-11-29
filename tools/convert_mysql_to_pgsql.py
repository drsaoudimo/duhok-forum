#!/usr/bin/env python3
# -*- coding: utf-8 -*-
"""
Convert install/sql_tables.sql (MySQL) -> install/sql_tables_pgsql.sql (PostgreSQL).

Run:  python3 tools/convert_mysql_to_pgsql.py
The output file is committed to the repo; re-run only when the MySQL
schema changes.
"""
import re
import sys

SRC = "install/sql_tables.sql"
DST = "install/sql_tables_pgsql.sql"

# PostgreSQL fully-reserved keywords — cannot be bare column names.
# (MySQL allows them unquoted; PG rejects with SQLSTATE 42601.)
PG_RESERVED = set("""
all analyse analyze and any array as asc asymmetric authorization binary both case cast
check collate collation column concurrently constraint create cross current_catalog current_date
current_role current_schema current_time current_timestamp current_user default deferrable desc
distinct do else end except false fetch for foreign freeze from full grant group having ilike in
initially inner intersect into is isnull join lateral leading left like limit localtime localtimestamp
natural not notnull null offset on only or order outer over overlaps placing primary references
returning right select session_user similar some symmetric tablesample then to trailing true union
unique user using variadic verbose when where window with
""".split())


def quote_ident(name: str) -> str:
    """Quote an identifier if it is a PostgreSQL reserved keyword."""
    if name.lower() in PG_RESERVED:
        return '"%s"' % name
    return name


def convert_type(rest: str) -> str:
    """Convert the type part of a column definition (keeps NOT NULL/DEFAULT)."""
    # enum('a','b') -> VARCHAR(20)
    rest = re.sub(r"enum\s*\([^)]*\)", "VARCHAR(20)", rest, flags=re.I)
    # integer family
    rest = re.sub(r"\bint\s*\(\s*\d+\s*\)\s*UNSIGNED\b", "INTEGER", rest, flags=re.I)
    rest = re.sub(r"\bint\s*\(\s*\d+\s*\)", "INTEGER", rest, flags=re.I)
    rest = re.sub(r"\bmediumint\s*\(\s*\d+\s*\)", "INTEGER", rest, flags=re.I)
    rest = re.sub(r"\bbigint\s*\(\s*\d+\s*\)", "BIGINT", rest, flags=re.I)
    rest = re.sub(r"\bsmallint\s*\(\s*\d+\s*\)\s*UNSIGNED\b", "SMALLINT", rest, flags=re.I)
    rest = re.sub(r"\bsmallint\s*\(\s*\d+\s*\)", "SMALLINT", rest, flags=re.I)
    rest = re.sub(r"\btinyint\s*\(\s*\d+\s*\)\s*UNSIGNED\b", "SMALLINT", rest, flags=re.I)
    rest = re.sub(r"\btinyint\s*\(\s*\d+\s*\)", "SMALLINT", rest, flags=re.I)
    rest = re.sub(r"\bint\b", "INTEGER", rest, flags=re.I)
    # text family
    rest = re.sub(r"\bmediumtext\b", "TEXT", rest, flags=re.I)
    rest = re.sub(r"\blongtext\b", "TEXT", rest, flags=re.I)
    rest = re.sub(r"\btext\b", "TEXT", rest, flags=re.I)
    # numeric / temporal / binary
    rest = re.sub(r"\bdouble\b", "DOUBLE PRECISION", rest, flags=re.I)
    rest = re.sub(r"\bfloat\b", "REAL", rest, flags=re.I)
    rest = re.sub(r"\bdecimal\s*\(\s*(\d+\s*,\s*\d+)\s*\)", r"NUMERIC(\1)", rest, flags=re.I)
    rest = re.sub(r"\bdatetime\b", "TIMESTAMP", rest, flags=re.I)
    rest = re.sub(r"\btimestamp\b", "TIMESTAMP", rest, flags=re.I)
    rest = re.sub(r"\bmediumblob\b", "BYTEA", rest, flags=re.I)
    rest = re.sub(r"\blongblob\b", "BYTEA", rest, flags=re.I)
    rest = re.sub(r"\bblob\b", "BYTEA", rest, flags=re.I)
    rest = re.sub(r"\bvarbinary\s*\(\s*\d+\s*\)", "BYTEA", rest, flags=re.I)
    rest = re.sub(r"\bbinary\s*\(\s*\d+\s*\)", "BYTEA", rest, flags=re.I)
    # strip MySQL-only decorations
    rest = re.sub(r"\bUNSIGNED\b", "", rest, flags=re.I)
    rest = re.sub(r"\bZEROFILL\b", "", rest, flags=re.I)
    rest = re.sub(r"\bCHARACTER\s+SET\s+\w+", "", rest, flags=re.I)
    rest = re.sub(r"\bCOLLATE\s+\w+", "", rest, flags=re.I)
    rest = re.sub(r"\s+", " ", rest).strip()
    return rest


def main():
    with open(SRC, encoding="utf-8") as f:
        sql = f.read()

    # Tables whose id column is AUTO_INCREMENT in MySQL -> SERIAL in PG.
    # (detected before the ALTER collapse below removes MODIFY clauses;
    #  in the MySQL file ALTER and MODIFY are on separate lines)
    auto_tables = set(re.findall(
        r"ALTER\s+TABLE\s+(_prfx_\w+)\s*\n\s*MODIFY\s+id\b[^;]*AUTO_INCREMENT",
        sql, flags=re.I))

    # --- collapse multi-line ALTER TABLE blocks first ----------------
    # MySQL file style:
    #   ALTER TABLE _prfx_x
    #     ADD PRIMARY KEY (id),
    #     ADD KEY code (code);
    # -> ALTER TABLE _prfx_x ADD PRIMARY KEY (id);
    #    CREATE INDEX "idx__prfx_x_code" ON _prfx_x (code);
    # MODIFY id ... AUTO_INCREMENT clauses are dropped (SERIAL handles it).
    def _alter_repl(m):
        table = m.group(1)
        body = m.group(2)
        stmts = []
        for clause in body.split(","):
            clause = clause.strip().rstrip(";").strip()
            if not clause:
                continue
            km = re.match(r"ADD\s+PRIMARY\s+KEY\s*\(([^)]*)\)", clause, flags=re.I)
            if km:
                pk_cols = ", ".join(
                    quote_ident(c.strip().replace("`", ""))
                    for c in km.group(1).split(",") if c.strip())
                stmts.append("ALTER TABLE %s ADD PRIMARY KEY (%s);"
                             % (table, pk_cols))
                continue
            km = re.match(
                r"ADD\s+(?:UNIQUE\s+)?KEY\s+`?(\w+)`?\s*\((.*)\)\s*(?:USING\s+\w+)?\s*$",
                clause, flags=re.I)
            if km:
                # MySQL prefix indexes (col(10)) and USING BTREE are not PG syntax.
                cols = re.sub(r"(\w+)\s*\(\s*\d+\s*\)", r"\1", km.group(2))
                col_list = ", ".join(
                    quote_ident(c.strip().replace("`", ""))
                    for c in cols.split(",") if c.strip())
                stmts.append('CREATE INDEX "idx_%s_%s" ON %s (%s);'
                             % (table, km.group(1), table, col_list))
                continue
            if re.match(r"MODIFY\s+id\b", clause, flags=re.I):
                continue  # AUTO_INCREMENT -> SERIAL, handled in CREATE TABLE
            stmts.append("ALTER TABLE %s %s;" % (table, clause.replace("`", '"')))
        return "\n".join(stmts)

    sql = re.sub(
        r"ALTER\s+TABLE\s+(_prfx_\w+)\s*(.*?);",
        _alter_repl, sql, flags=re.I | re.S)


    # Single-line ALTER TABLE t ADD KEY ... USING BTREE; -> CREATE INDEX
    def _single_alter_key(m):
        table, name, cols = m.group(1), m.group(2), m.group(3)
        cols = re.sub(r"(\w+)\s*\(\s*\d+\s*\)", r"\1", cols)
        col_list = ", ".join(
            quote_ident(c.strip().replace("`", ""))
            for c in cols.split(",") if c.strip())
        return 'CREATE INDEX "idx_%s_%s" ON %s (%s);' % (table, name, table, col_list)

    sql = re.sub(
        r"ALTER\s+TABLE\s+(_prfx_\w+)\s+ADD\s+(?:UNIQUE\s+)?KEY\s+`?(\w+)`?\s*\(([^;]*?)\)\s*(?:USING\s+\w+)?\s*;",
        _single_alter_key, sql, flags=re.I)

    out_lines = []
    current_table = None
    in_create = False

    for raw in sql.splitlines():
        line = raw.rstrip("\n")
        stripped = line.strip()

        # --- CREATE TABLE header -------------------------------------
        m = re.match(r"CREATE\s+TABLE\s+(_prfx_\w+)\s*\(", stripped, flags=re.I)
        if m:
            current_table = m.group(1)
            in_create = True
            out_lines.append(line)
            continue

        # --- end of CREATE TABLE --------------------------------------
        if in_create and stripped.startswith(")"):
            in_create = False
            current_table = None
            out_lines.append(");")
            continue

        # --- column definitions inside CREATE TABLE -------------------
        if in_create and stripped and not stripped.startswith("--"):
            m = re.match(r"^(\s*)(`?)(\w+)\2\s+(.+)$", line)
            if m:
                indent, _bt, col, rest = m.groups()
                rest = convert_type(rest)
                if col == "id" and current_table in auto_tables:
                    rest = re.sub(r"^INTEGER\b", "SERIAL", rest)
                out_lines.append(f"{indent}{quote_ident(col)} {rest}")
                continue
            out_lines.append(line)
            continue


        # --- ALTER TABLE ... ADD PRIMARY KEY -> keep ------------------
        if re.match(r"ALTER\s+TABLE\s+_prfx_\w+\s+ADD\s+PRIMARY\s+KEY", stripped, flags=re.I):
            out_lines.append(line.replace("`", '"'))
            continue

        # --- anything else: drop MySQL table options, fix backticks --
        if stripped.startswith(") ENGINE") or "ENGINE=" in stripped:
            continue
        line = line.replace("`", '"')
        line = re.sub(r"\s*ENGINE\s*=\s*\w+", "", line, flags=re.I)
        line = re.sub(r"\s*DEFAULT\s+CHARSET\s*=\s*\w+", "", line, flags=re.I)
        out_lines.append(line)

    header = (
        "-- Duhok Forum 3.0 - PostgreSQL schema\n"
        "-- Generated by tools/convert_mysql_to_pgsql.py from sql_tables.sql\n"
        "-- Copyright 2026 Mohammed Saud - All Rights Reserved.\n"
        "-- Table prefix placeholder: _prfx_ (replaced at install time)\n\n"
    )
    with open(DST, "w", encoding="utf-8") as f:
        f.write(header + "\n".join(out_lines) + "\n")

    print(f"Wrote {DST} ({len(out_lines)} lines, "
          f"{len(auto_tables)} SERIAL tables)")


if __name__ == "__main__":
    main()
