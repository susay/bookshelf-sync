--[[
Bookshelf Sync: the reading list and the finished books of your own website, in
KOReader. The lists are kept on the device and can be used without Wi-Fi.
]]

local ButtonDialog = require("ui/widget/buttondialog")
local ConfirmBox = require("ui/widget/confirmbox")
local DateTimeWidget = require("ui/widget/datetimewidget")
local DataStorage = require("datastorage")
local Device = require("device")
local Dispatcher = require("dispatcher")
local InfoMessage = require("ui/widget/infomessage")
local LuaSettings = require("luasettings")
local Menu = require("ui/widget/menu")
local MultiInputDialog = require("ui/widget/multiinputdialog")
local NetworkMgr = require("ui/network/manager")
local UIManager = require("ui/uimanager")
local WidgetContainer = require("ui/widget/container/widgetcontainer")
local T = require("ffi/util").template

local Client = require("bookshelfsync_client")
local Shelf = require("bookshelfsync_shelf")
local _ = require("bookshelfsync_l10n")

local has_utf8, Utf8Proc = pcall(require, "ffi/utf8proc")
local function lower(text)
    return has_utf8 and Utf8Proc.lowercase and Utf8Proc.lowercase(text) or text:lower()
end

local AUTO_SYNC_AFTER = 10 * 60 -- opening a list syncs first if the last time was longer ago

local BookshelfSync = WidgetContainer:extend{
    name = "bookshelfsync",
    is_doc_only = false,
}

-- One shelf for the file browser's and the reader's instance of the plugin.
local settings, shelf

local function load()
    if settings then return end
    settings = LuaSettings:open(DataStorage:getSettingsDir() .. "/bookshelfsync.lua")
    shelf = Shelf.new(settings:readSetting("shelf", {}), function() settings:flush() end)
end

local function message(text, timeout)
    UIManager:show(InfoMessage:new{ text = text, timeout = timeout })
end

local function stars(n)
    return n and n > 0 and (("★"):rep(n) .. ("☆"):rep(5 - n)) or ""
end

function BookshelfSync:init()
    load()
    Dispatcher:registerAction("bookshelfsync_reading_list", {
        category = "none", event = "ShowReadingList", title = _("Bookshelf") .. ": " .. _("Reading list"), general = true,
    })
    self.ui.menu:registerToMainMenu(self)
end

-- --- menu --------------------------------------------------------------------

function BookshelfSync:addToMainMenu(menu_items)
    menu_items.bookshelfsync = {
        text = _("Bookshelf"),
        sorting_hint = "tools",
        sub_item_table_func = function() return self:menu() end,
    }
end

function BookshelfSync:menu()
    local open_book = self.ui.document ~= nil
    local items = {
        {
            text = T(_("Reading list (%1)"), #shelf:list("to_read")),
            callback = function() self:showList("to_read") end,
        },
        {
            text = T(_("Finished books (%1)"), #shelf:list("read")),
            callback = function() self:showList("read") end,
        },
        {
            text = _("Add a book"),
            separator = not open_book,
            callback = function() self:editBook(nil, "to_read") end,
        },
    }
    if open_book then
        table.insert(items, {
            text = _("Open book: put on the reading list"),
            callback = function() self:addOpenBook() end,
        })
        table.insert(items, {
            text = _("Open book: mark as finished"),
            separator = true,
            callback = function() self:finishOpenBook() end,
        })
    end
    table.insert(items, {
        text_func = function()
            local n = shelf:pending()
            return n > 0 and T(_("Synchronize now (%1 waiting)"), n) or _("Synchronize now")
        end,
        keep_menu_open = true,
        callback = function(touchmenu)
            self:syncNow(function() if touchmenu then touchmenu:updateItems() end end)
        end,
    })
    table.insert(items, {
        text = _("Settings"),
        sub_item_table = {
            {
                text_func = function()
                    local url = settings:readSetting("url")
                    return url and T(_("Connected to %1"), url:gsub("^https?://", "")) or _("Connect to your site")
                end,
                keep_menu_open = true,
                callback = function(touchmenu) self:connect(touchmenu) end,
            },
            {
                text = _("Ask when a book is finished"),
                checked_func = function() return settings:nilOrTrue("ask_at_end") end,
                callback = function() settings:flipNilOrTrue("ask_at_end"); settings:flush() end,
            },
            {
                text = _("Disconnect"),
                enabled_func = function() return settings:has("key") end,
                keep_menu_open = true,
                callback = function(touchmenu) self:disconnect(touchmenu) end,
            },
        },
    })
    return items
end

function BookshelfSync:onShowReadingList()
    self:showList("to_read")
    return true
end

-- --- connecting ----------------------------------------------------------------

function BookshelfSync:connect(touchmenu)
    local dialog
    local function go(url, code)
        local info = InfoMessage:new{ text = _("Connecting…") }
        UIManager:show(info)
        UIManager:forceRePaint()
        local client = Client.new(url)
        local status, answer = client:request("POST", "/pair", { code = code, name = Device.model or "KOReader" })
        UIManager:close(info)
        if status == 200 and type(answer) == "table" and answer.key then
            UIManager:close(dialog)
            if settings:readSetting("url") and settings:readSetting("url") ~= client.url then
                shelf.state.books = {} -- another site; changes that wait are kept
            end
            settings:saveSetting("url", client.url)
            settings:saveSetting("key", answer.key)
            settings:flush()
            if touchmenu then touchmenu:updateItems() end
            self:sync(_("Connected."))
        elseif status == 403 and type(answer) == "table" and answer.code == "bookshelf_sync_bad_code" then
            message(_("The code is wrong or has expired. Create a new one."))
        elseif status then
            message(_("Bookshelf Sync wasn't found at this address. Is the plugin active there?"))
        else
            message(_("Your site wasn't reached. Please check the address and the Wi-Fi."))
        end
    end
    dialog = MultiInputDialog:new{
        title = _("Connect to your site"),
        fields = {
            { description = _("Address of your site"), text = settings:readSetting("url") or "", hint = "example.com" },
            { description = _("Code from the plugin's page (Tools › Bookshelf Sync)"), hint = "ABCD-EFGH" },
        },
        buttons = {{
            { text = _("Cancel"), id = "close", callback = function() UIManager:close(dialog) end },
            {
                text = _("Connect"),
                is_enter_default = true,
                callback = function()
                    local fields = dialog:getFields()
                    local url = Client.clean_url(fields[1])
                    if not url or fields[2] == "" then return end
                    local function online() NetworkMgr:runWhenOnline(function() go(url, fields[2]) end) end
                    if url:match("^http:") then
                        UIManager:show(ConfirmBox:new{
                            text = _("This address isn't encrypted (http). Others on the same network could read along. Connect anyway?"),
                            ok_text = _("Connect"),
                            ok_callback = online,
                        })
                    else
                        online()
                    end
                end,
            },
        }},
    }
    UIManager:show(dialog)
    dialog:onShowKeyboard()
end

function BookshelfSync:disconnect(touchmenu)
    local text = _("Disconnect? The books on this device are removed, those on your site stay.")
    if shelf:pending() > 0 then
        text = text .. "\n\n" .. T(_("%1 changes haven't reached your site yet and would be lost."), shelf:pending())
    end
    UIManager:show(ConfirmBox:new{
        text = text,
        ok_text = _("Disconnect"),
        ok_callback = function()
            if NetworkMgr:isConnected() then -- otherwise it can be revoked on the site
                Client.new(settings:readSetting("url"), settings:readSetting("key")):request("DELETE", "/device")
            end
            settings:delSetting("key")
            settings:delSetting("url")
            shelf.state.books, shelf.state.queue, shelf.state.synced = {}, {}, nil
            settings:flush()
            if touchmenu then touchmenu:updateItems() end
        end,
    })
end

-- --- synchronizing ---------------------------------------------------------------

--- done_text: what to say when all went well (nil: nothing). quiet: say nothing about failures.
function BookshelfSync:sync(done_text, quiet)
    if not settings:has("key") then return false end
    local info
    if not quiet then
        info = InfoMessage:new{ text = _("Synchronizing…") }
        UIManager:show(info)
        UIManager:forceRePaint()
    end
    local client = Client.new(settings:readSetting("url"), settings:readSetting("key"))
    local ok, why, refused = shelf:sync(function(...) return client:request(...) end)
    if info then UIManager:close(info) end
    if refused and #refused > 0 then
        message(_("Your site refused these changes:") .. "\n" .. table.concat(refused, "\n"))
    elseif ok then
        if done_text then message(done_text, 2) end
    elseif why == "denied" then
        message(_("Your site refused the key of this device. Please connect again."))
    elseif not quiet then
        message(why == "offline" and _("Your site wasn't reached. Changes are kept and sent later.")
            or _("Your site answered with an error. Changes are kept and sent later."))
    end
    return ok
end

function BookshelfSync:syncNow(after)
    if not settings:has("key") then
        message(_("Please connect to your site first (Settings)."))
        return
    end
    NetworkMgr:runWhenOnline(function()
        self:sync(_("Up to date."))
        if after then after() end
    end)
end

--- After a change: send it if there is Wi-Fi anyway, never switch it on for that.
function BookshelfSync:changed()
    UIManager:nextTick(function()
        if settings:has("key") and NetworkMgr:isConnected() then self:sync(nil, true) end
        self:refreshList()
    end)
end

function BookshelfSync:onNetworkConnected()
    if shelf:pending() > 0 then
        UIManager:scheduleIn(2, function()
            if shelf:pending() > 0 and NetworkMgr:isConnected() then
                self:sync(nil, true)
                self:refreshList()
            end
        end)
    end
end

-- --- the lists ---------------------------------------------------------------------

function BookshelfSync:listItems(status)
    local items = {}
    for _i, book in ipairs(shelf:list(status)) do
        local text = book.title
        if book.author ~= "" then text = text .. " – " .. book.author end
        local side = status == "read" and (stars(book.rating) .. "  " .. (book.finished or ""):sub(1, 4)) or nil
        items[#items + 1] = { text = text, mandatory = side, book = book }
    end
    if #items == 0 then
        items[1] = { text = _("Nothing here yet. Tap + to add a book."), dim = true }
    end
    return items
end

function BookshelfSync:showList(status)
    if settings:has("key") and NetworkMgr:isConnected()
            and os.time() - (shelf.state.synced or 0) > AUTO_SYNC_AFTER then
        self:sync()
    elseif not settings:has("key") and #shelf:list() == 0 then
        message(_("Please connect to your site first (Settings)."))
        return
    end
    local menu
    menu = Menu:new{
        title = status == "read" and _("Finished books") or _("Reading list"),
        item_table = self:listItems(status),
        is_borderless = true,
        is_popout = false,
        covers_fullscreen = true,
        title_bar_left_icon = "plus",
        onLeftButtonTap = function() self:editBook(nil, status) end,
        onMenuSelect = function(_menu, item)
            if item.book then self:showBook(item.book) end
            return true
        end,
        close_callback = function()
            UIManager:close(menu)
            self.list = nil
        end,
    }
    self.list = { menu = menu, status = status }
    UIManager:show(menu)
end

function BookshelfSync:refreshList()
    if self.list then
        -- itemnumber -1: stay on the page
        self.list.menu:switchItemTable(nil, self:listItems(self.list.status), -1)
    end
end

function BookshelfSync:showBook(book)
    local dialog
    local function button(text, action)
        return { text = text, callback = function() UIManager:close(dialog); action() end }
    end
    local buttons
    if book.status == "read" then
        buttons = {
            { button(_("Change rating or date"), function() self:finish(book) end) },
            { button(_("Back to the reading list"), function()
                shelf:change(book.id, { status = "to_read", finished = "", rating = 0 })
                self:changed()
            end) },
        }
    else
        buttons = { { button(_("Finished"), function() self:finish(book) end) } }
    end
    table.insert(buttons, {
        button(_("Delete"), function()
            UIManager:show(ConfirmBox:new{
                text = T(_("Delete “%1” from your bookshelf?"), book.title),
                ok_text = _("Delete"),
                ok_callback = function() shelf:remove(book.id); self:changed() end,
            })
        end),
        button(_("Edit"), function() self:editBook(book) end),
    })
    local title = book.title .. (book.author ~= "" and "\n" .. book.author or "")
    if book.status == "read" then
        title = title .. "\n" .. stars(book.rating) .. "  " .. (book.finished ~= "" and book.finished or "")
    end
    dialog = ButtonDialog:new{ title = title, title_align = "center", buttons = buttons }
    UIManager:show(dialog)
end

--- book: the one to edit, or nil to add one to the list `status`.
function BookshelfSync:editBook(book, status)
    local dialog
    dialog = MultiInputDialog:new{
        title = book and _("Edit") or _("Add a book"),
        fields = {
            { description = _("Title"), text = book and book.title or "" },
            { description = _("Author"), text = book and book.author or "" },
        },
        buttons = {{
            { text = _("Cancel"), id = "close", callback = function() UIManager:close(dialog) end },
            {
                text = _("Save"),
                is_enter_default = true,
                callback = function()
                    local fields = dialog:getFields()
                    local title = fields[1]:gsub("^%s+", ""):gsub("%s+$", "")
                    if title == "" then return end
                    UIManager:close(dialog)
                    if book then
                        shelf:change(book.id, { title = title, author = fields[2] })
                        self:changed()
                    elseif status == "read" then
                        self:finish({ title = title, author = fields[2] })
                    else
                        shelf:add{ title = title, author = fields[2], status = "to_read" }
                        self:changed()
                    end
                end,
            },
        }},
    }
    UIManager:show(dialog)
    dialog:onShowKeyboard()
end

--- Asks for the rating and, if wanted, another date, then puts the book among the
--- finished ones. book.id is nil for one that isn't on the shelf yet.
function BookshelfSync:finish(book, done_text, date)
    date = date or (book.status == "read" and book.finished) or os.date("%Y-%m-%d")
    local dialog
    local function rate(n)
        UIManager:close(dialog)
        local data = { status = "read", finished = date, rating = n }
        if book.id then
            shelf:change(book.id, data)
        else
            data.title, data.author, data.isbn = book.title, book.author, book.isbn
            shelf:add(data)
        end
        if done_text then message(done_text, 2) end
        self:changed()
    end
    local row = {}
    for n = 1, 5 do
        row[n] = { text = n .. " ★", callback = function() rate(n) end }
    end
    dialog = ButtonDialog:new{
        title = T(_("How did you like “%1”?"), book.title),
        title_align = "center",
        buttons = {
            row,
            {{ text = _("No rating"), callback = function() rate(0) end }},
            {{
                text = T(_("Finished on: %1"), date ~= "" and date or _("unknown")),
                callback = function()
                    UIManager:close(dialog)
                    local y, m, d = date:match("^(%d+)-(%d+)-(%d+)$")
                    local now = os.date("*t")
                    UIManager:show(DateTimeWidget:new{
                        year = tonumber(y or date) or now.year,
                        month = tonumber(m) or now.month,
                        day = tonumber(d) or now.day,
                        title_text = _("Finished on"),
                        ok_text = _("Set"),
                        callback = function(t)
                            self:finish(book, done_text, string.format("%04d-%02d-%02d", t.year, t.month, t.day))
                        end,
                    })
                end,
            }},
        },
    }
    UIManager:show(dialog)
end

-- --- the open book -------------------------------------------------------------------

function BookshelfSync:openBook()
    local props = self.ui.doc_props or {}
    local title = props.display_title or props.title or ""
    local author = (props.authors or ""):gsub("%s*\n%s*", ", ")
    local isbn = (props.identifiers or ""):lower():match("isbn:?%s*([%dx-]+)")
    return { title = title, author = author, isbn = isbn and isbn:gsub("-", ""):upper() or "" }
end

function BookshelfSync:addOpenBook()
    local book = self:openBook()
    local known = shelf:find(book.title, book.author, lower)
    if known then
        message(known.status == "read" and _("Already among your finished books.") or _("Already on your reading list."))
        return
    end
    book.status = "to_read"
    shelf:add(book)
    message(_("Put on the reading list."), 2)
    self:changed()
end

function BookshelfSync:finishOpenBook()
    local book = self:openBook()
    self:finish(shelf:find(book.title, book.author, lower) or book, _("Put on the shelf."))
end

function BookshelfSync:onEndOfBook()
    if not settings:has("key") or not settings:nilOrTrue("ask_at_end") then return end
    local doc_settings = self.ui.doc_settings
    if doc_settings:isTrue("bookshelfsync_asked") then return end
    local book = self:openBook()
    local known = shelf:find(book.title, book.author, lower)
    if known and known.status == "read" then return end
    -- After KOReader's own end-of-book window, so that this one lies on top.
    UIManager:scheduleIn(0.5, function()
        if not self.ui.document then return end
        doc_settings:saveSetting("bookshelfsync_asked", true) -- once per book
        UIManager:show(ConfirmBox:new{
            text = T(_("Put “%1” on your bookshelf as finished?"), known and known.title or book.title),
            ok_text = _("Finished"),
            cancel_text = _("Not now"),
            ok_callback = function() self:finish(known or book, _("Put on the shelf.")) end,
        })
    end)
end

function BookshelfSync:onFlushSettings()
    if settings then settings:flush() end
end

return BookshelfSync
