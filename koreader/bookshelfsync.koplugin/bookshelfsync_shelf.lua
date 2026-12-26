--[[
The bookshelf on the device: the books as the site last sent them, plus a queue
of changes the site doesn't know yet. No user interface and no network here, so
it can be tested on its own (tests/shelf_test.lua).

state = {
    books = { {id=, title=, author=, status=, finished=, rating=, isbn=}, ... },
    queue = { {op="create"|"update"|"delete", id=, data=, sent=}, ... },
    synced = <time of the last successful sync>,
}
Books added offline carry a temporary id ("new-...") until the site gives them one.
]]

local Shelf = {}
Shelf.__index = Shelf

local function copy(t)
    local c = {}
    for k, v in pairs(t) do c[k] = v end
    return c
end

-- What the site sends is checked like any other outside data: the id becomes part
-- of an address, the rest is shown. Returns nil for anything that isn't a book.
local function checked(b)
    if type(b) ~= "table" then return nil end
    local id = type(b.id) == "number" and string.format("%d", b.id) or b.id
    if type(id) ~= "string" or #id > 64 or not id:match("^[%w_-]+$") then return nil end
    if type(b.title) ~= "string" or b.title == "" then return nil end
    local function text(v, max) return type(v) == "string" and v:gsub("%c", " "):sub(1, max) or "" end
    local rating = type(b.rating) == "number" and math.floor(b.rating) or 0
    local finished = text(b.finished, 10)
    return {
        id = id, title = text(b.title, 1200), author = text(b.author, 1200), isbn = text(b.isbn, 13),
        status = b.status == "read" and "read" or "to_read",
        finished = (finished:match("^%d%d%d%d$") or finished:match("^%d%d%d%d%-%d%d%-%d%d$")) and finished or "",
        rating = (rating >= 0 and rating <= 5) and rating or 0,
    }
end

function Shelf.new(state, save)
    state = state or {}
    state.books = state.books or {}
    state.queue = state.queue or {}
    return setmetatable({ state = state, save = save or function() end }, Shelf)
end

function Shelf:pending()
    return #self.state.queue
end

--- The books with the waiting changes applied. status: "to_read", "read" or nil for all.
function Shelf:list(status)
    local out, by_id = {}, {}
    for _, b in ipairs(self.state.books) do
        local c = copy(b)
        out[#out + 1], by_id[b.id] = c, c
    end
    for _, op in ipairs(self.state.queue) do
        if op.op == "create" then
            local c = copy(op.data)
            c.id = op.id
            out[#out + 1], by_id[op.id] = c, c
        elseif by_id[op.id] then
            if op.op == "delete" then
                by_id[op.id].deleted = true
            else
                for k, v in pairs(op.data) do by_id[op.id][k] = v end
            end
        end
    end
    local list = {}
    for _, b in ipairs(out) do
        if not b.deleted and (not status or b.status == status) then list[#list + 1] = b end
    end
    if status == "read" then -- latest first, unknown dates last
        for i, b in ipairs(list) do b.pos = i end
        table.sort(list, function(a, b)
            local x, y = a.finished or "", b.finished or ""
            if x ~= y then return x > y end
            return a.pos > b.pos
        end)
    end
    return list
end

local function queued(self, id, op)
    for i, o in ipairs(self.state.queue) do
        if o.id == id and o.op == op then return o, i end
    end
end

local counter = 0
local function temporary_id()
    counter = counter + 1
    return string.format("new-%x-%x-%x", os.time(), math.random(0, 0xffffff), counter)
end

function Shelf:add(book)
    local data = {
        title = book.title, author = book.author or "", status = book.status or "to_read",
        finished = book.finished or "", rating = book.rating or 0, isbn = book.isbn or "",
    }
    local id = temporary_id()
    table.insert(self.state.queue, { op = "create", id = id, data = data })
    self.save()
    return id
end

function Shelf:change(id, data)
    -- Fold into a waiting change, unless that one may already have reached the site.
    local o = queued(self, id, "create")
    if not o or o.sent then o = queued(self, id, "update") end
    if o and not o.sent then
        for k, v in pairs(data) do o.data[k] = v end
    else
        table.insert(self.state.queue, { op = "update", id = id, data = copy(data) })
    end
    self.save()
end

function Shelf:remove(id)
    local create = queued(self, id, "create")
    for i = #self.state.queue, 1, -1 do
        local o = self.state.queue[i]
        if o.id == id and not (o.op == "create" and o.sent) then table.remove(self.state.queue, i) end
    end
    if not create or create.sent then -- the site knows it, or might
        table.insert(self.state.queue, { op = "delete", id = id })
    end
    self.save()
end

--[[
Sends the waiting changes in order, then fetches all books.
request(method, path, body) returns the HTTP status (nil if the site wasn't
reached) and the decoded answer.
Returns true, or false and a reason: "offline", "denied" or "server".
Third value: messages of changes the site refused for good.
]]
function Shelf:sync(request)
    local refused = {}
    local function reason(status)
        if not status then return "offline" end
        return (status == 401 or status == 403) and "denied" or "server"
    end
    while self.state.queue[1] do
        local o = self.state.queue[1]
        o.sent = true
        self.save()
        local status, answer
        if o.op == "create" then
            local body = copy(o.data)
            body.client_id = o.id
            status, answer = request("POST", "/books", body)
        elseif o.op == "update" then
            status, answer = request("POST", "/books/" .. o.id, o.data)
        else
            status, answer = request("DELETE", "/books/" .. o.id)
        end
        if status and status >= 200 and status < 300 then
            table.remove(self.state.queue, 1)
            if o.op == "create" then
                local book = type(answer) == "table" and checked(answer.book)
                if not book then return false, "server", refused end
                for _, later in ipairs(self.state.queue) do
                    if later.id == o.id then later.id = book.id end
                end
                table.insert(self.state.books, book)
            end
        elseif status == 404 then
            table.remove(self.state.queue, 1) -- deleted on the site meanwhile
        elseif status == 400 then
            table.remove(self.state.queue, 1)
            table.insert(refused, (o.data and o.data.title or o.id) .. ": "
                .. tostring(type(answer) == "table" and answer.message or status))
        else
            return false, reason(status), refused
        end
        self.save()
    end
    local status, answer = request("GET", "/books")
    if status ~= 200 or type(answer) ~= "table" or type(answer.books) ~= "table" then
        return false, reason(status), refused
    end
    local books = {}
    for _, b in ipairs(answer.books) do books[#books + 1] = checked(b) end
    self.state.books = books
    self.state.synced = os.time()
    self.save()
    return true, nil, refused
end

-- --- finding the open book on the shelf ------------------------------------

local function words(text, lower)
    text = lower(text or ""):gsub("[%p%s]+", " ")
    local set, n = {}, 0
    for w in text:gmatch("%S+") do
        if #w > 2 then set[w], n = true, n + 1 end
    end
    return set, n
end

local function same_title(a, b, lower)
    local function norm(t) return (lower(t or ""):gsub("[%p%s]+", "")) end
    local function main(t) return norm((t or ""):match("^(.-)%s*[:%(]") or t) end
    if norm(a) == "" or norm(b) == "" then return false end
    return norm(a) == norm(b) or (main(a) ~= "" and main(a) == norm(b)) or (main(b) ~= "" and main(b) == norm(a))
end

--- Same title (a subtitle may be missing) and, where both are known, a shared author name.
function Shelf:find(title, author, lower)
    lower = lower or string.lower
    for _, b in ipairs(self:list()) do
        if same_title(b.title, title, lower) then
            local x, nx = words(b.author, lower)
            local y, ny = words(author, lower)
            if nx == 0 or ny == 0 then return b end
            for w in pairs(x) do
                if y[w] then return b end
            end
        end
    end
end

return Shelf
