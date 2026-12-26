#!/usr/bin/env python3
"""Tests the REST interface of a running test site (never use a live one).

    BOOKSHELF_URL=http://localhost:8088 BOOKSHELF_CODE=<code> tests/api_test.py
"""
import json, os, urllib.error, urllib.request

URL = os.environ["BOOKSHELF_URL"].rstrip("/") + "/?rest_route=/bookshelf-sync/v1"
key = None

def call(method, path, body=None, k=True):
    req = urllib.request.Request(URL + path, method=method,
                                 data=None if body is None else json.dumps(body).encode())
    req.add_header("Content-Type", "application/json")
    if k and key:
        req.add_header("X-Bookshelf-Key", k if isinstance(k, str) else key)
    try:
        with urllib.request.urlopen(req) as r:
            return r.status, json.load(r)
    except urllib.error.HTTPError as e:
        return e.code, json.load(e)

def check(name, ok, got=""):
    print("ok  " if ok else "FAIL", name, "" if ok else got)
    if not ok:
        raise SystemExit(1)

r = call("GET", "/books"); check("no key: refused", r[0] in (401, 403), r)
r = call("POST", "/pair", {"code": "AAAA-AAAA"}); check("wrong code: refused", r[0] == 403, r)
code = os.environ["BOOKSHELF_CODE"]
r = call("POST", "/pair", {"code": code.lower(), "name": "Test"}); check("pair", r[0] == 200 and len(r[1]["key"]) == 64, r)
key = r[1]["key"]
r = call("POST", "/pair", {"code": code}); check("code works once", r[0] == 403, r)
r = call("GET", "/books", k="0" * 64); check("wrong key: refused", r[0] in (401, 403), r)
before = len(call("GET", "/books")[1]["books"])
new = {"client_id": "t-" + os.urandom(6).hex(), "title": 'Süß & "scharf" \\ <b>x</b> 5 < 6', "author": "Éva O'Neil"}
r = call("POST", "/books", new); check("create", r[0] == 201 and r[1]["book"]["status"] == "to_read", r)
book = r[1]["book"]; check("title kept", 'Süß & "scharf" \\' in book["title"] and "<b>" not in book["title"], book)
r2 = call("POST", "/books", new); check("repeated create adds nothing", r2[1]["book"]["id"] == book["id"], r2)
check("one more book", len(call("GET", "/books")[1]["books"]) == before + 1)
p = "/books/" + book["id"]
r = call("POST", p, {"status": "read", "rating": 4, "finished": "2026-12-26"})
check("update", r[1]["book"]["rating"] == 4 and r[1]["book"]["title"] == book["title"], r)
for bad in ({"rating": 9}, {"status": "x"}, {"finished": "2026-02-30"}, {"title": " "}):
    r = call("POST", p, bad); check(f"refused: {bad}", r[0] == 400, r)
r = call("POST", p, {"finished": "2025"}); check("year only", r[1]["book"]["finished"] == "2025", r)
r = call("POST", "/books/1", {"title": "x"}); check("other posts are out of reach", r[0] == 404, r)
r = call("DELETE", p); check("delete", r[0] == 200, r)
r = call("DELETE", p); check("delete again: 404", r[0] == 404, r)
r = call("POST", "/books", {"title": "x" * 20000}); check("oversized request: 413", r[0] == 413, r)
r = call("POST", "/books", {"title": "x", "id": "1", "post_type": "post", "post_status": "draft"})
check("unknown fields are ignored", r[0] == 201 and r[1]["book"]["id"] != "1", r); call("DELETE", "/books/" + r[1]["book"]["id"])
r = call("GET", "/books/1%27%20OR%201=1"); check("odd ids match nothing", r[0] == 404, r)
r = call("DELETE", "/device"); check("disconnect", r[0] == 200, r)
r = call("GET", "/books"); check("key is dead afterwards", r[0] in (401, 403), r)
print("all passed")
