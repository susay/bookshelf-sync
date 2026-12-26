-- Talks to the website (docs/API.md).
local http = require("socket.http")
local https = require("ssl.https")
local JSON = require("json")
local ltn12 = require("ltn12")
local logger = require("logger")
local socket = require("socket")
local socketutil = require("socketutil")
local url_parser = require("socket.url")

local Client = {}
Client.__index = Client

local CA = "data/ca-bundle.crt" -- comes with KOReader
local MAX_ANSWER = 8 * 1024 * 1024 -- bytes

function Client.new(url, key)
    return setmetatable({ url = url, key = key }, Client)
end

--- "example.com/ " -> "https://example.com"
function Client.clean_url(url)
    url = (url or ""):gsub("%s+", ""):gsub("[?#].*$", ""):gsub("/+$", "")
    if url == "" then return nil end
    if not url:match("^%a+://") then url = "https://" .. url end
    return url:match("^https?://[^/]+") and url or nil
end

local function host(url)
    return ((url:match("^%a+://([^/?#]+)") or ""):lower():gsub("^www%.", ""))
end

-- The key only follows a redirect within the same site (http -> https, with or without www).
local function next_url(from, to)
    if type(to) ~= "string" or not to:match("^https?://") then return nil end
    if host(from) ~= host(to) then return nil end
    if from:match("^https:") and not to:match("^https:") then return nil end
    return to
end

--- Is the certificate made out to this host? LuaSec only checks who signed it.
function Client.certificate_fits(extensions, name)
    name = name:lower()
    local names = type(extensions) == "table" and extensions["2.5.29.17"]
    if type(names) ~= "table" then return false end
    for _, ip in ipairs(names.iPAddress or {}) do
        if ip:lower() == name then return true end
    end
    if name:match("^[%d.]+$") or name:find(":", 1, true) then return false end
    for _, dns in ipairs(names.dNSName or {}) do
        dns = dns:lower()
        if dns == name then return true end
        -- "*.example.com" stands for exactly one label.
        local rest = dns:match("^%*(%.[^*]+%.[^*]+)$")
        if rest and name:match("^[^.]+(%..+)$") == rest then return true end
    end
    return false
end

-- Like https.request, plus the host name check before anything is sent.
local function https_request(request)
    request.verify = "peer"
    request.cafile = CA
    request.url = url_parser.build(url_parser.parse(request.url, { port = https.PORT }))
    local open = https.tcp(request)
    request.create = function()
        local conn = open()
        local connect = conn.connect
        function conn:connect(name, port)
            connect(self, name, port)
            local cert = self.sock:getpeercertificate()
            if not cert or not Client.certificate_fits(cert:extensions(), name) then
                self.sock:close()
                socket.try(nil, "certificate is for another host")
            end
            return 1
        end
        return conn
    end
    return http.request(request)
end

--- Returns the HTTP status and the decoded answer; nil if the site wasn't reached.
function Client:request(method, path, body)
    -- ?rest_route= works with every permalink setting.
    local target = self.url .. "/?rest_route=/bookshelf-sync/v1" .. path
    local payload = body and JSON.encode(body)
    for _ = 1, 3 do
        local sink = {}
        local request = {
            url = target,
            method = method,
            headers = {
                ["Accept"] = "application/json",
                ["Content-Type"] = payload and "application/json" or nil,
                ["Content-Length"] = payload and tostring(#payload) or nil,
                ["X-Bookshelf-Key"] = self.key,
            },
            source = payload and ltn12.source.string(payload) or nil,
            redirect = false,
        }
        local send = target:match("^https:") and https_request or http.request
        socketutil:set_timeout(10, 30)
        local store, size = socketutil.table_sink(sink), 0
        request.sink = function(chunk, err)
            size = size + (chunk and #chunk or 0)
            if size > MAX_ANSWER then return nil, "answer too large" end
            return store(chunk, err)
        end
        local ok, code, headers = pcall(function()
            return socket.skip(1, send(request))
        end)
        socketutil:reset_timeout()
        if not ok or type(code) ~= "number" then
            logger.warn("BookshelfSync:", method, path, "failed:", code)
            return nil
        end
        if code == 301 or code == 302 or code == 307 or code == 308 then
            local to = next_url(target, headers and headers.location)
            if not to then return code end
            target = to
            self.url = to:match("^(.-)/?%?") or self.url
        else
            local parsed, answer = pcall(JSON.decode, table.concat(sink), JSON.decode.simple)
            return code, parsed and answer or nil
        end
    end
end

return Client
