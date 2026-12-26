-- luajit tests/shelf_test.lua   (from the repository's root)
package.path = "koreader/bookshelfsync.koplugin/?.lua;" .. package.path
local Shelf = require("bookshelfsync_shelf")

local function site() -- a tiny stand-in for the website
    local s = { books = {}, n = 0, log = {}, seen = {} }
    function s.request(m, p, body)
        s.log[#s.log + 1] = m .. " " .. p
        if s.down then return nil end
        if s.deny then return 403, {} end
        local lose = s.lose_answer
        s.lose_answer = nil
        local function reply(...) if lose then return nil end return ... end
        local id = p:match("^/books/(.+)$")
        if m == "GET" then
            local l = {}
            for i = 1, s.n do if s.books[tostring(i)] then l[#l + 1] = s.books[tostring(i)] end end
            return reply(200, { books = l })
        elseif m == "DELETE" then
            if not s.books[id] then return reply(404, {}) end
            s.books[id] = nil
            return reply(200, {})
        elseif id then
            if not s.books[id] then return reply(404, {}) end
            for k, v in pairs(body) do s.books[id][k] = v end
            return reply(200, { book = s.books[id] })
        end
        if body.title == "bad" then return reply(400, { message = "no" }) end
        if not s.seen[body.client_id] then
            s.n = s.n + 1
            local b = { id = tostring(s.n) }
            for k, v in pairs(body) do if k ~= "client_id" then b[k] = v end end
            s.books[b.id], s.seen[body.client_id] = b, b.id
        end
        return reply(201, { book = s.books[s.seen[body.client_id]] })
    end
    return s
end
local function count(t) local n = 0 for _ in pairs(t) do n = n + 1 end return n end

-- offline: add, change, then sync as one request
local w, s = site(), Shelf.new()
local id = s:add{ title = "Walden", author = "Henry David Thoreau" }
s:change(id, { status = "read", rating = 5, finished = "2026-01-10" })
assert(s:pending() == 1 and #s:list("read") == 1 and #s:list("to_read") == 0)
w.down = true
local ok, why = s:sync(w.request)
assert(not ok and why == "offline" and s:pending() == 1)
w.down = false
assert(s:sync(w.request) and s:pending() == 0 and w.books["1"].rating == 5)

-- lost answer: no double book, and later changes reach the right one
id = s:add{ title = "Der Circle", author = "Dave Eggers" }
w.lose_answer = true
assert(not s:sync(w.request))
s:change(id, { status = "read" })
assert(s:list("read")[1].title and #s:list() == 2)
assert(s:sync(w.request) and count(w.books) == 2 and w.books["2"].status == "read")

-- added, sent with a lost answer, then deleted: gone on the site too
id = s:add{ title = "X" }
w.lose_answer = true
s:sync(w.request)
s:remove(id)
assert(#s:list() == 2 and s:sync(w.request) and count(w.books) == 2)

-- added and deleted before any sync: nothing is sent
id = s:add{ title = "Y" }
s:remove(id)
assert(s:pending() == 0)

-- deleted on the site while changed here: the rest still goes through
w.books["1"] = nil
s:change("1", { rating = 3 })
s:add{ title = "Z" }
assert(s:sync(w.request) and #s:list() == 2)

-- refused for good: reported, does not block
s:add{ title = "bad" }
s:add{ title = "good" }
local done, _, refused = s:sync(w.request)
assert(done and #refused == 1 and #s:list() == 3)

-- key revoked: nothing gets lost
w.deny = true
s:add{ title = "kept" }
ok, why = s:sync(w.request)
assert(not ok and why == "denied" and s:pending() == 1)

-- finding the open book
local f = Shelf.new{ books = {
    { id = "1", title = "Geflochtenes Süßgras: Die Weisheit der Pflanzen", author = "Robin Wall Kimmerer", status = "to_read" },
    { id = "2", title = "Unsichtbar", author = "Paul Auster", status = "to_read" },
} }
assert(f:find("Geflochtenes Süßgras", "Kimmerer, Robin Wall").id == "1")
assert(f:find("unsichtbar", "Auster, Paul").id == "2")
assert(not f:find("Unsichtbar", "Sarah Jones"))
assert(f:find("Unsichtbar", "").id == "2")
assert(not f:find("", "Paul Auster"))
-- nonsense from the site is dropped, not trusted
local h = Shelf.new()
assert(h:sync(function() return 200, { books = {
    { id = "../../wp/v2/users", title = "x" }, { id = "3", title = {} }, "x", { title = "no id" },
    { id = 4, title = "A\nB", author = 7, rating = 99, finished = "soon", status = "?" },
} } end))
assert(#h:list() == 1)
local b = h:list()[1]
assert(b.id == "4" and b.title == "A B" and b.author == "" and b.rating == 0 and b.finished == "" and b.status == "to_read")
print("shelf: all passed")
