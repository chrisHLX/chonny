-- The MindCollector Observer window: tabs by kind, a list on the left, the selected thing's details
-- on the right, and a box to say why you were looking. Black and gold, like the site.

local _, ns = ...

local GOLD = { 0.83, 0.69, 0.22 }
local GOLD_HEX = "ffd4af37"
-- The window: 1120x640 by default since 15 Nov (920x540 before, and the details' 274px wrapped every
-- reading onto three lines), resizable from its corner between MIN_W x MIN_H and the screen. The list
-- takes LIST_SHARE of the width, the details the rest; layout() works LIST_W and BODY_W out from the
-- frame's size and is called whenever it changes. Size, position and the open tab are kept in DB.win.
local W, H, MIN_W, MIN_H, ROW_H, LIST_SHARE = 1120, 640, 920, 540, 38, 0.56
local LIST_W = math.floor(W * LIST_SHARE)
local BODY_W = W - LIST_W - 76 -- the details' scrolling text, inside its scroll bar
local FOOT_H = 62 -- below the list and details: the list's note line, then the buttons and the footer

local frame, list, detail, search
local tab, selectedKey, query = "item", nil, ""
local rows, histLines = {}, {}
-- The Gear tab's stat column sits left of its list (27 Nov), so on that tab the list starts SIDE_W + 8 further right.
local SIDE_W = 170
local function sideW() return tab == "gear" and (SIDE_W + 8) or 0 end
local function rowW() return LIST_W - sideW() - 30 end
local moversCache -- the Market's walk over every scanned item, kept between redraws (see movers)
local allCache -- the same for "Show all": every item in the newest scan, A to Z (see everythingRows)
local MARKET_PAGE = 300 -- rows on one page of the Market; the pager steps through the rest
local mktPage = 1

-- Items and professions only since 2026-11-10 (Chriso): talents, spells, players and the rest were noise.
local TABS = {
    { key = "item", label = "Tracked" },
    { key = "prof", label = "Professions" },
    { key = "movers", label = "Market" },
    { key = "hold", label = "Holdings" },
    { key = "ledger", label = "Ledger" },
    { key = "gear", label = "Gear" },
}
local selProf -- the profession open in the Professions tab

-- Where Wowhead's Forever data has been read (Data.lua ns.wh), its exact numbers replace the client
-- data's estimates: the skill a recipe is learned at, its colours, the trainer's fee, how many a craft
-- makes, and how it's obtained (2 drop, 4 quest, 5 vendor, 6 trainer).
for _, list in pairs(ns.recipes or {}) do
    for _, r in ipairs(list) do
        -- how many one craft makes, from the game data (field 12, 2026-11-12): Fire Oil 2, ammo 200
        if r[12] and r[12] > 1 then r.yield = r[12] end
        local w = ns.wh and ns.wh[r[1]]
        if w then
            if w[1] > 0 and w[1] < 9999 then r[3], r[9] = w[1], 1 end
            if w[3] > 0 then r[4] = w[3] end
            if w[5] > 0 then r[5] = w[5] end
            if w[4] > 0 then r.green = w[4] end
            r.fee, r.src = w[7], w[6]
            r.yield = (w[8] + w[9]) / 2
        end
    end
end

-- What each item goes into: every recipe, in any profession, that takes it as a reagent. Feeds the
-- "Used in" sections under an item's details (2026-11-11, Chriso: what a consumable can be used in).
local USES = {}
for pid, rl in pairs(ns.recipes or {}) do
    for idx, r in ipairs(rl) do
        for i = 1, #r[8], 2 do
            local id = r[8][i]
            USES[id] = USES[id] or {}
            table.insert(USES[id], { pid = pid, idx = idx, r = r, n = r[8][i + 1] })
        end
    end
end

-- ---------------------------------------------------------------- small helpers

local function when(t)
    if not t then return "" end
    local d = time() - t
    if d < 90 then return "just now" end
    if d < 3600 then return math.floor(d / 60) .. " min ago" end
    if date("%Y-%m-%d", t) == date("%Y-%m-%d") then return "today " .. date("%H:%M", t) end
    if date("%Y-%m-%d", t) == date("%Y-%m-%d", time() - 86400) then return "yesterday " .. date("%H:%M", t) end
    if d < 7 * 86400 then return math.floor(d / 86400 + 0.5) .. " days ago" end
    return date("%d %b", t)
end

local function color(hex, s) return "|c" .. hex .. s .. "|r" end
local function grey(s) return color("ff9a9a9a", s) end

-- Your note on an item (DB.notes[id] = {text, t}), from the Notes box on its page.
local function noteOf(id)
    local n = id and ns.DB and ns.DB.notes and ns.DB.notes[id]
    return n and n.text
end

-- 220004 -> 220,004
local function commas(n)
    local s = tostring(math.floor((tonumber(n) or 0) + 0.5))
    while true do
        local t, k = s:gsub("^(-?%d+)(%d%d%d)", "%1,%2")
        s = t
        if k == 0 then break end
    end
    return s
end

-- "15 Nov compared with 14 Nov"; with the time when both scans fall on the same day, which read as
-- "12 Nov compared with 12 Nov" before (Chriso's screenshot, 15 Nov).
local function scanPairLabel(a, b)
    local sameDay = date("%Y-%m-%d", a) == date("%Y-%m-%d", b)
    local fmt = sameDay and "%d %b %H:%M" or "%d %b"
    return string.format("%s compared with %s", date(fmt, a), date(fmt, b))
end

-- An item's name. The game knows it only once it has loaded the item, and a full scan holds thousands
-- it never has, so their names came back empty (Chriso's screenshot, 2026-11-12). This asks the game
-- to load the item and redraws the window when names arrive; until then the scan's own name,
-- Data.lua's, or "item N". Only call it for what's on screen: each unknown id is one request.
local pendingNames, nameRedraw = {}, false
local function itemName(id, known)
    local n = C_Item.GetItemNameByID(id)
    if n and n ~= "" then return n end
    if known and known ~= "" then return known end
    if not pendingNames[id] and C_Item.RequestLoadItemDataByID then
        pendingNames[id] = true
        pcall(C_Item.RequestLoadItemDataByID, id)
    end
    return (ns.itemNames and ns.itemNames[id]) or ("item " .. id)
end
local nameEvents = CreateFrame("Frame")
nameEvents:RegisterEvent("GET_ITEM_INFO_RECEIVED")
nameEvents:SetScript("OnEvent", function(_, _, id)
    if not (id and pendingNames[id]) then return end
    pendingNames[id] = nil
    moversCache, allCache = nil, nil -- a name arrived: the Market's rows and the search over them are built again
    -- kept in the scan too, so the app and later sessions have it
    local sc = ns.DB and ns.DB.lastScan and ns.DB.lastScan.prices and ns.DB.lastScan.prices[id]
    if sc and (not sc[3] or sc[3] == "") then sc[3] = C_Item.GetItemNameByID(id) end
    if not nameRedraw and frame and frame:IsShown() then
        nameRedraw = true
        C_Timer.After(0.5, function()
            nameRedraw = false
            if frame and frame:IsShown() and ns.refresh then ns.refresh() end
        end)
    end
end)

local function nameColor(s)
    if s.kind == "item" then
        local q = C_Item.GetItemQualityByID(s.id)
        if q then
            local _, _, _, hex = C_Item.GetItemQualityColor(q)
            if hex then return hex end
        end
        return "ffffffff"
    end
    if s.kind == "player" then
        local class = s.class or (s.name and s.name:match("%(%d+ (%u+)%)"))
        local c = class and RAID_CLASS_COLORS and RAID_CLASS_COLORS[class]
        if c and c.colorStr then return c.colorStr end
    end
    if s.kind == "talent" then return GOLD_HEX end
    return "ffffffff"
end

local function iconOf(kind, id)
    if kind == "item" then return C_Item.GetItemIconByID(id) end
    if kind == "talent" or kind == "spell" then return C_Spell.GetSpellTexture(id) end
    if kind == "player" then return "Interface\\Icons\\Achievement_Character_Human_Male" end
    return "Interface\\Icons\\INV_Misc_QuestionMark"
end

local function displayName(s)
    local n = s.name or (s.kind == "item" and itemName(s.id)) or (s.kind .. " " .. tostring(s.id))
    if s.kind == "player" then n = n:gsub(" %(.*%)$", "") end
    return n
end

-- price the first time you looked with a price, and the newest one we have
local function priceTrail(s)
    if s.kind ~= "item" then return end
    local first
    for _, e in ipairs(s.events) do
        if e.p then first = e break end
    end
    return first, ns.latestPrice(s.id)
end

local function changeText(was, now)
    if not (was and now) or was <= 0 then return "" end
    local p = (now - was) / was
    if math.abs(p) < 0.005 then return grey("no change") end
    return ns.pctText(p)
end

-- ---------------------------------------------------------------- an item's price over time

-- Every reading of an item's cheapest price and how many are listed, oldest first (13 Nov, Chriso:
-- "$4 at 12pm, $6 at 2pm, $3 at 8pm" — the Market compares only the last two scans, so up, down and
-- up again shows as the last move alone). From every full scan kept (DB.history, 30 days, whether or
-- not you tracked it then) and, for a tracked item, each time the auction house showed it (DB.track).
local function priceHistory(id)
    local out = {}
    local needle = ";" .. id .. ":"
    for _, h in ipairs(ns.DB.history or {}) do
        local at = h.s and h.s:find(needle, 1, true)
        if at then
            local price, q = h.s:match("^;%d+:(%d+):(%d+)", at)
            if price then table.insert(out, { t = h.t, min = tonumber(price), q = tonumber(q), scan = true }) end
        end
    end
    local function nearScan(t)
        for _, x in ipairs(out) do if x.scan and math.abs(x.t - t) < 300 then return true end end
        return false
    end
    for _, r in ipairs((ns.DB.track and ns.DB.track[id]) or {}) do
        if r.min and not nearScan(r.t) then table.insert(out, { t = r.t, min = r.min, q = r.q, scan = r.src == "scan" }) end
    end
    table.sort(out, function(a, b) return a.t < b.t end)
    return out
end

-- The readings as lines for an item's page, newest first, each with its change from the one before.
local historyLinesOwn
-- The item's prices day by day from everyone's scans, kept for good on the website (27 Nov, Chriso: the
-- price history is what the addon is for later on). The app brings them for the items you track or
-- have looked at, in Market.lua: ";yyyymmdd:cheapest:usual:listed:readings;...", oldest first.
-- Among the days, what Blizzard said that touches the item (16 Dec, docs/context.md): a recipe that uses
-- it changed, the item itself, a raid opening. Market.lua's events[id] = { "yyyymmdd text", ... }, oldest
-- first, from Blizzard's own posts; Blizzard's date is the date. Shown beside the prices, never as why.
local BLUE_HEX = "ff4fa3ff"
local function websiteHistoryLines(id, lines, most)
    local s = ns.pool and ns.pool.history and ns.pool.history[id]
    local said = ns.pool and ns.pool.events and ns.pool.events[id]
    local days, events = {}, {}
    if type(s) == "string" then
        for d, low, usual, listed in s:gmatch(";(%d+):(%d+):(%d+):(%d+):%d+") do
            days[#days + 1] = { d = d, low = tonumber(low), usual = tonumber(usual), listed = tonumber(listed) }
        end
    end
    if type(said) == "table" then
        for _, e in ipairs(said) do
            local d, text = tostring(e):match("^(%d%d%d%d%d%d%d%d) (.+)$")
            if d then events[#events + 1] = { d = d, text = text } end
        end
    end
    if #days == 0 and #events == 0 then return end
    local months = { "Jan", "Feb", "Mar", "Apr", "May", "Jun", "Jul", "Aug", "Sep", "Oct", "Nov", "Dec" }
    local function day(d) return tonumber(d:sub(7, 8)) .. " " .. (months[tonumber(d:sub(5, 6))] or "?") .. " " .. d:sub(1, 4) end
    local e = #events
    -- Blizzard's lines dated on or after `from`, newest first, each once.
    local function blizzard(from)
        while e >= 1 and events[e].d >= from do
            table.insert(lines, color(BLUE_HEX, day(events[e].d) .. "  Blizzard: " .. events[e].text))
            e = e - 1
        end
    end
    table.insert(lines, "")
    table.insert(lines, color(GOLD_HEX, string.format("Day by day, everyone's scans (%d day%s)", #days, #days == 1 and "" or "s"))
        .. grey("  kept for good on the website") .. (#events > 0 and color(BLUE_HEX, "  ·  Blizzard's changes in blue") or ""))
    local last = math.max(1, #days - (most or 30) + 1)
    for i = #days, last, -1 do
        local x = days[i]
        blizzard(x.d)
        table.insert(lines, table.concat({ day(x.d), "cheapest " .. ns.money(x.low), "usual " .. ns.money(x.usual), x.listed .. " listed" }, "  ·  "))
    end
    -- With every day shown, the changes from before the first scan follow; otherwise they wait with the older days.
    if #days <= (most or 30) then blizzard("0") end
    if #days > (most or 30) then table.insert(lines, grey(string.format("and %d older day%s", #days - (most or 30), #days - (most or 30) == 1 and "" or "s"))) end
end

local function historyLines(id, lines, most)
    historyLinesOwn(id, lines, most)
    websiteHistoryLines(id, lines)
end

historyLinesOwn = function(id, lines, most)
    local h = priceHistory(id)
    if #h == 0 then return end
    table.insert(lines, "")
    table.insert(lines, color(GOLD_HEX, string.format("Every reading (%d): the cheapest price, how many listed, and the change", #h)))
    if #h > 1 then
        local lo, hi = h[1], h[1]
        for _, x in ipairs(h) do
            if x.min < lo.min then lo = x end
            if x.min > hi.min then hi = x end
        end
        table.insert(lines, grey(string.format("lowest %s on %s  ·  highest %s on %s", ns.money(lo.min), date("%d %b %H:%M", lo.t),
            ns.money(hi.min), date("%d %b %H:%M", hi.t))))
    end
    for i = #h, math.max(1, #h - (most or 40) + 1), -1 do
        local x, before = h[i], h[i - 1]
        local bits = { date("%d %b %H:%M", x.t), ns.money(x.min), (x.q or "?") .. " listed" }
        if before then
            local change = changeText(before.min, x.min)
            if change ~= "" then table.insert(bits, change) end
            if x.q and before.q then
                if x.q < before.q and x.min >= before.min then table.insert(bits, grey("fewer listed, price held"))
                elseif x.q > before.q and x.min <= before.min then table.insert(bits, grey("more listed, price no higher")) end
            end
        end
        if not x.scan then table.insert(bits, grey("seen at the auction house")) end
        table.insert(lines, table.concat(bits, "  ·  "))
    end
    if #h > (most or 40) then table.insert(lines, grey(string.format("and %d older", #h - (most or 40)))) end
end

-- ---------------------------------------------------------------- prices by time of day (14 Nov)
-- Chriso's question of 12 Nov: are prices higher in Aussie evening hours than at US peak, twelve
-- hours later? Six four-hour blocks of the player's own clock. For one item, the typical (median)
-- cheapest price and listings in each block it has readings in. For the whole house, each scan's
-- level is the median over its items of price / that item's usual (median) price across every scan
-- kept, and a block's level is the mean of its scans'. Usual, not a fixed day, so a joke listing or
-- one item's swing can't move it much.

local BLOCKS = 6
local function blockOf(t) return math.floor(tonumber(date("%H", t)) / 4) + 1 end
local function blockLabel(i) return string.format("%02d:00-%02d:00", (i - 1) * 4, i * 4) end

local function median(list)
    table.sort(list)
    local n = #list
    if n == 0 then return nil end
    return n % 2 == 1 and list[(n + 1) / 2] or (list[n / 2] + list[n / 2 + 1]) / 2
end

local function daysSpanned(from, to) return math.max(1, math.floor((to - from) / 86400 + 0.5)) end

-- One item's readings by block, as lines for its page.
local function timeOfDayLines(id, lines)
    local h = priceHistory(id)
    if #h == 0 then return end
    local blocks, used = {}, 0
    for _, x in ipairs(h) do
        local b = blockOf(x.t)
        if not blocks[b] then blocks[b] = { prices = {}, listed = {} }; used = used + 1 end
        table.insert(blocks[b].prices, x.min)
        if x.q then table.insert(blocks[b].listed, x.q) end
    end
    table.insert(lines, "")
    if used < 2 then
        table.insert(lines, color(GOLD_HEX, "By time of day") .. grey(string.format("  needs readings at different hours: %d so far, all %s",
            #h, blockLabel(blockOf(h[1].t)))))
        return
    end
    local lo, hi
    for i = 1, BLOCKS do
        local b = blocks[i]
        if b then
            b.price, b.q, b.n = median(b.prices), median(b.listed), #b.prices
            if not lo or b.price < blocks[lo].price then lo = i end
            if not hi or b.price > blocks[hi].price then hi = i end
        end
    end
    table.insert(lines, color(GOLD_HEX, "By time of day") .. grey(string.format("  your clock, %d reading%s over %d day%s",
        #h, #h == 1 and "" or "s", daysSpanned(h[1].t, h[#h].t), daysSpanned(h[1].t, h[#h].t) == 1 and "" or "s")))
    for i = 1, BLOCKS do
        local b = blocks[i]
        if b then
            local bits = { blockLabel(i), "typical " .. ns.money(b.price) }
            if b.q then table.insert(bits, string.format("~%d listed", b.q)) end
            table.insert(bits, b.n .. (b.n == 1 and " reading" or " readings"))
            if i == hi and hi ~= lo then table.insert(bits, color("ff40d060", "dearest")) end
            if i == lo and hi ~= lo then table.insert(bits, color("ffe05050", "cheapest")) end
            table.insert(lines, table.concat(bits, "  ·  "))
        end
    end
end

-- The whole house by block, from every scan kept. Walks each scan's price string once per new scan.
local todCache
local function marketTimeOfDay()
    local hist = ns.DB.history or {}
    if #hist < 2 then return nil end
    local key = #hist .. ":" .. (hist[#hist].t or 0)
    if todCache and todCache.key == key then return todCache end
    local per, scans = {}, {}
    for si, h in ipairs(hist) do
        local map = {}
        for id, price in (h.s or ""):gmatch(";(%d+):(%d+):%d+") do
            id, price = tonumber(id), tonumber(price)
            map[id] = price
            per[id] = per[id] or {}
            table.insert(per[id], price)
        end
        scans[si] = map
    end
    local usual, items = {}, 0
    for id, list in pairs(per) do
        if #list >= 2 then usual[id] = median(list); items = items + 1 end
    end
    local blocks, used = {}, 0
    for si, h in ipairs(hist) do
        local ratios = {}
        for id, p in pairs(scans[si]) do
            local u = usual[id]
            if u and u > 0 then table.insert(ratios, p / u) end
        end
        local level = median(ratios)
        if level then
            local b = blockOf(h.t)
            if not blocks[b] then blocks[b] = { sum = 0, n = 0 }; used = used + 1 end
            blocks[b].sum, blocks[b].n = blocks[b].sum + level, blocks[b].n + 1
        end
    end
    todCache = { key = key, blocks = blocks, used = used, scans = #hist, items = items, from = hist[1].t, to = hist[#hist].t }
    return todCache
end

local function marketTimeOfDayLines(lines)
    local m = marketTimeOfDay()
    table.insert(lines, "")
    if not m then
        table.insert(lines, color(GOLD_HEX, "Prices by time of day") .. grey("  needs two full scans at different hours. Scan when you log on and again before bed, and this fills in."))
        return
    end
    if m.used < 2 then
        table.insert(lines, color(GOLD_HEX, "Prices by time of day") .. grey(string.format("  %d scan%s so far, all %s. Scan at another time of day and this fills in.",
            m.scans, m.scans == 1 and "" or "s", blockLabel(blockOf(m.from)))))
        return
    end
    table.insert(lines, color(GOLD_HEX, "Prices by time of day") .. grey(string.format("  your clock, %d scans over %d day%s, %d items",
        m.scans, daysSpanned(m.from, m.to), daysSpanned(m.from, m.to) == 1 and "" or "s", m.items)))
    table.insert(lines, grey("Against each item's usual price across every scan: above means the house as a whole was dearer then."))
    if m.scans < 6 then table.insert(lines, grey("Early days: with two scans each is as far from usual as the other, whatever happened. It settles as scans build up.")) end
    for i = 1, BLOCKS do
        local b = m.blocks[i]
        if b then
            local pct = (b.sum / b.n - 1) * 100
            local level = math.abs(pct) < 0.5 and grey("about usual")
                or pct > 0 and color("ff40d060", string.format("%.1f%% above usual", pct))
                or color("ffe05050", string.format("%.1f%% below usual", -pct))
            table.insert(lines, string.format("%s  ·  %s  ·  %d scan%s", blockLabel(i), level, b.n, b.n == 1 and "" or "s"))
        end
    end
end

local function matches(name)
    if query == "" then return true end
    return name and name:lower():find(query, 1, true)
end

-- ---------------------------------------------------------------- data for each tab

-- The Tracked tab (13 Nov, Chriso): the items you chose to track, from Market, Professions or an
-- item's page, newest first, not every item you held the mouse over. What you look at is still
-- recorded, for the app's "Looked at" tab and for Ask.
local function trackedItems()
    local out = {}
    for id, since in pairs(ns.DB.tracked or {}) do
        local key = "item:" .. id
        local s = ns.DB.subjects[key]
        if not s then   -- tracked before tracking made its row: made now, so its page opens
            s = { kind = "item", id = id, name = C_Item.GetItemNameByID(id) or (ns.itemNames and ns.itemNames[id]),
                first = since, last = since, looks = 0, secs = 0, events = {} }
            ns.DB.subjects[key] = s
        end
        if matches(s.name or itemName(id)) then table.insert(out, { key = key, s = s, since = since }) end
    end
    table.sort(out, function(a, b) return (a.since or 0) > (b.since or 0) end)
    return out
end

local function movers()
    local a, b = ns.DB.lastScan, ns.prevScan()
    if not (a and b) then return {}, nil end
    -- The walk over every scanned item (thousands, a name lookup each) is kept between redraws (14 Nov):
    -- a redraw came with every tooltip and every scan tick, and this walk ran each time. It only
    -- changes with a new scan, the search text, or a name arriving (the event above clears it).
    local cacheKey = (a.t or 0) .. ":" .. (b.t or 0) .. ":" .. query
    local out
    if moversCache and moversCache.key == cacheKey then
        out = moversCache.rows
    else
        out = {}
        for id, v in pairs(a.prices) do
            local old = b.prices[id]
            if old and old[1] > 0 and v[2] >= 5 then
                local name = C_Item.GetItemNameByID(id)
                if not name or name == "" then name = (v[3] ~= "" and v[3]) or (ns.itemNames and ns.itemNames[id]) end
                if matches(name or "") then
                    -- at least how many sold: fewer listed at a held price, past what could have run out
                    -- (12 Nov: Chriso's older scan had no time-left data, so Selling showed nothing at all.
                    -- Without it, the whole drop counts, said as "sold or ran out", not as sales.)
                    local sold, unsure = 0, false
                    local drop = old[2] - v[2]
                    if drop > 0 and v[1] >= old[1] then
                        if b.bands and old.tl then
                            local could = 0
                            for band, q in pairs(old.tl) do
                                local t = b.bands[band]
                                if not t or t[1] < a.t - b.t then could = could + q end
                            end
                            sold = math.max(0, drop - could)
                        end
                        -- Nothing proven (scans a day apart: every listing could have run out, which left
                        -- Selling empty on 12 Nov): the drop still shows, said as "sold or ran out".
                        if sold == 0 then sold, unsure = drop, true end
                    end
                    table.insert(out, { id = id, name = name, was = old[1], now = v[1], q = v[2], oq = old[2],
                        p = (v[1] - old[1]) / old[1], sold = sold, unsure = unsure })
                end
            end
        end
    moversCache = { key = cacheKey, rows = out }
    end
    -- the Sort menu (DB.marketSort): what each keeps, and its order
    local mode = ns.DB.marketSort or "move"
    local keep = {
        up = function(m) return m.p > 0 end,
        down = function(m) return m.p < 0 end,
        selling = function(m) return m.sold > 0 end,
        flood = function(m) return m.q > m.oq and m.now <= m.was end,
    }
    local key = {
        move = function(m) return math.abs(m.p) end,
        up = function(m) return m.p end,
        down = function(m) return -m.p end,
        selling = function(m) return (m.unsure and 0 or 1e9) + m.sold end,   -- proven sales first
        flood = function(m) return m.q - m.oq end,
        listed = function(m) return m.q end,
        gold = function(m) return m.now * m.q end,
    }
    local everything = out
    if keep[mode] then
        local kept = {}
        for _, m in ipairs(out) do if keep[mode](m) then table.insert(kept, m) end end
        out = kept
    end
    local k = key[mode] or key.move
    table.sort(out, function(x, y) return k(x) > k(y) end)
    return out, scanPairLabel(a.t, b.t), everything
end

-- "Show all" (20 Nov, Chriso: "if you want to see everything"): every item in the newest scan, however
-- few are listed and whether or not the scan before had it, A to Z. Needs one scan, not two. Kept
-- between redraws like the movers, since it walks every scanned item.
local function everythingRows()
    local a, b = ns.DB.lastScan, ns.prevScan()
    if not (a and a.prices) then return {} end
    local cacheKey = (a.t or 0) .. ":" .. (b and b.t or 0) .. ":" .. query
    if allCache and allCache.key == cacheKey then return allCache.rows end
    local out = {}
    for id, v in pairs(a.prices) do
        local name = C_Item.GetItemNameByID(id)
        if not name or name == "" then name = (v[3] ~= "" and v[3]) or (ns.itemNames and ns.itemNames[id]) end
        if matches(name or "") then
            local old = b and b.prices and b.prices[id]
            local was = old and old[1] > 0 and old[1] or nil
            table.insert(out, { id = id, name = name, sortName = (name or ""):lower(), now = v[1], q = v[2],
                was = was, oq = old and old[2], p = was and (v[1] - was) / was or 0, sold = 0, new = b ~= nil and old == nil })
        end
    end
    -- named items A to Z, then the ones whose names haven't arrived yet
    table.sort(out, function(x, y)
        if (x.sortName == "") ~= (y.sortName == "") then return x.sortName ~= "" end
        if x.sortName ~= y.sortName then return x.sortName < y.sortName end
        return x.id < y.id
    end)
    allCache = { key = cacheKey, rows = out }
    return out
end

local function counts()
    local c = { item = 0 }
    for _ in pairs(ns.DB.tracked or {}) do c.item = c.item + 1 end
    return c
end

-- ---------------------------------------------------------------- the ledger

local LEDGER_KIND = { craft = "made", post = "posted on the auction house", ahbuy = "bought at the auction house", ahsale = "sold at the auction house",
    vbuy = "bought from a vendor", vsell = "sold to a vendor", expired = "came back unsold", cancelled = "cancelled" }

local function signedMoney(c)
    if c == 0 then return "0" end
    return (c > 0 and color("ff40d060", "+" .. ns.money(c))) or color("ffe05050", "-" .. ns.money(-c))
end

-- Totals since a time: crafts, spent (negative copper), earned (positive copper).
local function ledgerTotals(since)
    local t = { made = 0, spent = 0, earned = 0, value = 0 }
    for _, e in ipairs(ns.DB.ledger or {}) do
        if e.t >= since then
            if e.k == "craft" then t.made = t.made + (e.q or 1); t.value = t.value + (e.v or 0)
            elseif e.c < 0 then t.spent = t.spent - e.c
            else t.earned = t.earned + e.c end
        end
    end
    return t
end

-- Per item: made, bought, sold, and the money each way, newest activity first.
local function ledgerItems()
    local by, order = {}, {}
    for _, e in ipairs(ns.DB.ledger or {}) do
        local key = e.n or ("item " .. (e.i or 0))
        local x = by[key]
        if not x then
            x = { name = key, i = e.i, made = 0, value = 0, bought = 0, spent = 0, sold = 0, earned = 0, posted = 0, expired = 0, last = 0, entries = {} }
            by[key] = x
            table.insert(order, x)
        end
        if (e.i or 0) > 0 then x.i = e.i end
        if e.k == "craft" then x.made = x.made + (e.q or 1); x.value = x.value + (e.v or 0)
        elseif e.k == "post" then x.posted = x.posted + (e.q or 1)
        elseif e.k == "expired" then x.expired = x.expired + (e.q or 1)
        elseif e.k == "ahbuy" or e.k == "vbuy" then x.bought = x.bought + (e.q or 1); x.spent = x.spent - e.c
        elseif e.k == "ahsale" or e.k == "vsell" then x.sold = x.sold + (e.q or 1); x.earned = x.earned + e.c end
        x.last = math.max(x.last, e.t)
        table.insert(x.entries, e)
    end
    table.sort(order, function(a, b) return a.last > b.last end)
    return order, by
end

local function startOfToday()
    local d = date("*t")
    d.hour, d.min, d.sec = 0, 0, 0
    return time(d)
end

-- ---------------------------------------------------------------- professions

local PROF_ICONS = {
    [171] = "Interface\\Icons\\Trade_Alchemy", [164] = "Interface\\Icons\\Trade_BlackSmithing",
    [333] = "Interface\\Icons\\Trade_Engraving", [202] = "Interface\\Icons\\Trade_Engineering",
    [165] = "Interface\\Icons\\Trade_LeatherWorking", [197] = "Interface\\Icons\\Trade_Tailoring",
    [185] = "Interface\\Icons\\INV_Misc_Food_15", [129] = "Interface\\Icons\\Spell_Holy_SealOfSacrifice",
    [182] = "Interface\\Icons\\Trade_Herbalism", [186] = "Interface\\Icons\\Trade_Mining",
    [393] = "Interface\\Icons\\INV_Misc_Pelt_Wolf_01", [356] = "Interface\\Icons\\Trade_Fishing",
}

-- The colour a recipe shows at your skill, and the chance it gives a point (the game's own rule:
-- orange always, then falling to nothing as it goes from yellow to grey).
local function skillColor(r, rank)
    local yellow, grey = r[4], r[5]
    if rank < yellow then return "ffff8040", 1, "orange" end
    if rank >= grey then return "ff808080", 0, "grey" end
    local chance = (grey - rank) / math.max(grey - yellow, 1)
    if rank < (r.green or (yellow + grey) / 2) then return "ffffff00", chance, "yellow" end
    return "ff40c040", chance, "green"
end


-- An item's price: the newest the auction house showed (any age), else what a vendor sells it for.
local function unitPrice(id)
    local p = ns.latestPrice(id)
    local v = (ns.DB.vendorPrices and ns.DB.vendorPrices[id]) or (ns.vendor and ns.vendor[id])
    if v and (not p or v <= p.min) then return v, "vendor" end
    if p then return p.min, "auction", p.t end
end

-- Which profession's recipe makes an item, if any: {pid, recipe}. Built once.
local craftedByIndex
local function craftedBy(item)
    if not craftedByIndex then
        craftedByIndex = {}
        for pid, rl in pairs(ns.recipes or {}) do
            for _, r in ipairs(rl) do
                if r[7] > 0 and not craftedByIndex[r[7]] then craftedByIndex[r[7]] = { pid, r } end
            end
        end
    end
    return craftedByIndex[item]
end

-- How a recipe item is got, every profession (2026-11-15, Chriso: "tells you if its like a drop off a
-- mob or if its from a vendor"): Data.lua's ns.recipeFrom, from Wowhead's recipe listings. Sources are
-- Wowhead's codes; the name is the one place the listing gives (a mob, vendor, quest, object, zone).
-- "drops from Northspring Roguefeather, Feralas", "sold by Lokhtos Darkbargainer, Blackrock Depths",
-- "quest: The Origins of Smithing (Blacksmithing)", then any other way: ", or sold by a vendor".
local FROM_WORDS = { ["1"] = "made by a profession", ["2"] = "drops", ["3"] = "PvP", ["4"] = "a quest", ["5"] = "sold by a vendor",
    ["11"] = "a world event", ["12"] = "an achievement", ["16"] = "fished", ["21"] = "pickpocketed" }
local fromCache = {}
local function recipeFrom(item)
    if fromCache[item] ~= nil then return fromCache[item] or nil end
    local f = ns.recipeFrom and ns.recipeFrom[item]
    if not f then fromCache[item] = false return nil end
    local codes, has = {}, {}
    for c in f[1]:gmatch("%d+") do table.insert(codes, c) has[c] = true end
    local name, place, t = f[2], f[3], f[4]
    local at = place ~= "" and (", " .. place) or ""
    local main, used
    if name ~= "" and t == 1 then
        if has["2"] then main, used = "drops from " .. name .. at, "2"
        elseif has["5"] then main, used = "sold by " .. name .. at, "5"
        elseif has["21"] then main, used = "pickpocketed from " .. name .. at, "21"
        else main = "from " .. name .. at end
    elseif name ~= "" and t == 5 then
        main, used = "quest: " .. name .. (place ~= "" and (" (" .. place .. ")") or ""), "4"
    elseif name ~= "" and (t == 2 or t == 3) then
        main = "found in " .. name .. at
        used = has["2"] and "2" or nil
    elseif name ~= "" and t == 7 then
        main, used = (has["16"] and "fished in " or "from ") .. name, has["16"] and "16" or nil
    elseif has["1"] then
        local by = craftedBy(item)
        main, used = "made with " .. (by and ns.PROF_NAMES[by[1]] or "a profession"), "1"
    end
    local rest = {}
    for _, c in ipairs(codes) do
        if c ~= used and FROM_WORDS[c] then table.insert(rest, FROM_WORDS[c]) end
    end
    if not main then
        main = table.remove(rest, 1)
        if main and place ~= "" then main = main .. " in " .. place end
    end
    local text = main and (main .. (#rest > 0 and (", or " .. table.concat(rest, ", or ")) or "")) or nil
    fromCache[item] = text or false
    return text
end

-- Where a recipe comes from, from what you've seen: the trainer (skill, level, cost, where they
-- stand) or the vendor selling its recipe item. Returns a short text for the list, lines for the
-- details, and a map point when a place is known.
local function sourceOf(r, profName)
    local lines, point, short = {}, nil, nil
    local t = ns.DB.trainers and ns.DB.trainers[r[2]:lower()]
    if t then
        short = string.format("trainer: %s %d, level %d", profName or "skill", t.skill or 0, t.level or 0)
        table.insert(lines, string.format("Trainer: needs %s %d and level %d%s", profName or "skill", t.skill or 0, t.level or 0,
            (t.cost and t.cost > 0) and (", costs " .. ns.money(t.cost)) or ""))
        for key in pairs(t.at or {}) do
            local w = ns.DB.trainerSeen and ns.DB.trainerSeen[key]
            if w then
                table.insert(lines, grey(string.format("  %s, %s%s%s", w.name or "?", w.zone or "?",
                    (w.sub and w.sub ~= "" and w.sub ~= w.zone) and (", " .. w.sub) or "", w.x and string.format(" (%.0f, %.0f)", w.x, w.y) or "")))
                if w.x and not point then point = { zone = w.zone, x = w.x, y = w.y, label = (w.name or "Trainer") .. " (trainer)" } end
            end
        end
    end
    if not t and r.src and r.src:find("6") then
        short = string.format("trainer: %s %d", profName or "skill", r[3])
        table.insert(lines, string.format("Trainer: learn at %s %d%s", profName or "skill", r[3], (r.fee and r.fee > 0) and (", costs " .. ns.money(r.fee)) or ""))
        table.insert(lines, grey("  Any trainer of your profession who teaches that level. Open one and its name and spot are saved here."))
    end
    local known = r[10] and r[10] > 0 and ns.recipeSources and ns.recipeSources[r[10]]
    if known then
        local mine = UnitFactionGroup("player") == "Alliance" and 3 or 4
        local friendly, other = {}, {}
        for _, v in ipairs(known.v or {}) do
            local stock = (v[5] and v[5] > 0) and string.format(", %d at a time", v[5]) or ""
            local text = string.format("  %s, %s, %s%s", v[1], v[2] ~= "" and v[2] or "?", ns.money(v[6] or 0), stock)
            if (v[mine] or 0) >= 0 then table.insert(friendly, text) else table.insert(other, text) end
        end
        table.insert(lines, string.format("Recipe item: %s, needs %s %d", itemName(r[10]), profName or "skill", r[3]))
        if #friendly > 0 then
            short = short or ("recipe: vendor in " .. (known.v[1] and known.v[1][2] or "?"))
            table.insert(lines, "Sold by:")
            for _, l in ipairs(friendly) do table.insert(lines, grey(l)) end
        end
        if #other > 0 then
            table.insert(lines, "Sold to the other faction only by:")
            for _, l in ipairs(other) do table.insert(lines, grey(l)) end
        end
        if known.d and #known.d > 0 then
            short = short or "recipe: drops"
            table.insert(lines, string.format("Drops from%s:", (known.nd or 0) > #known.d and string.format(" (best of %d)", known.nd) or ""))
            for _, d in ipairs(known.d) do
                table.insert(lines, grey(string.format("  %s, %s, %s%%%s", d[1], d[2] ~= "" and d[2] or "?", d[3], (d[4] and d[4] > 0 and d[4] < 9999) and (", level " .. d[4]) or "")))
            end
        end
        if known.q and #known.q > 0 then
            short = short or "recipe: quest"
            table.insert(lines, "Quest reward: " .. table.concat(known.q, ", "))
        end
        -- Never nothing (2026-11-12): Recipe: Goblin Rocket Fuel has no vendor, drop or quest on Wowhead,
        -- and the empty answer broke the Professions list for Chriso at Alchemy 225.
        if not short and #other > 0 then short = "recipe: other faction's vendor only" end
        if not short then
            local by = craftedBy(r[10])
            if by then
                short = "recipe: made by " .. (ns.PROF_NAMES[by[1]] or "a profession")
                table.insert(lines, string.format("Made by %s: %s, learned at %d", ns.PROF_NAMES[by[1]] or "a profession", by[2][2], by[2][3]))
                table.insert(lines, grey("  Ask someone with it, or look for it on the auction house."))
            else
                short = "recipe: source unknown"
                table.insert(lines, grey("  Wowhead lists no vendor, drop or quest for it yet: ask, or look on the auction house."))
            end
        end
        if #lines > 0 and not (ns.DB.vendors and ns.DB.vendors[r[10]]) then return short, lines, point end
    elseif r.src and not t and (r.src:find("5") or r.src:find("2") or r.src:find("4")) then
        local how = {}
        if r.src:find("5") then table.insert(how, "sold by a vendor") end
        if r.src:find("2") then table.insert(how, "drops") end
        if r.src:find("4") then table.insert(how, "a quest reward") end
        if #how > 0 then
            local from = r[10] and r[10] > 0 and recipeFrom(r[10])
            table.insert(lines, (r[10] and r[10] > 0) and string.format("Recipe item: %s, needs %s %d", itemName(r[10]), profName or "skill", r[3])
                or string.format("Recipe: needs %s %d", profName or "skill", r[3]))
            if from then
                table.insert(lines, "  " .. from:gsub("^%l", string.upper))
                if from:find("sold by") then table.insert(lines, grey("  Open the vendor once and its spot shows here, with Show on map.")) end
                return short or ("recipe: " .. from), lines, point
            end
            table.insert(lines, grey("  Wowhead says it's " .. table.concat(how, " or ") .. "; ask where, or open the vendor when you find it."))
            return short or ("recipe: " .. how[1]), lines, point
        end
    end
    if r[6] == 1 and r[10] and r[10] > 0 then
        local item = r[10]
        local v = ns.DB.vendors and ns.DB.vendors[item]
        local itemLine = string.format("Recipe item: %s, needs %s %d", itemName(item), profName or "skill", r[3])
        if v then
            short = short or ("recipe: sold in " .. (v.zone or "?"))
            if not known then table.insert(lines, itemLine) end
            table.insert(lines, "You've seen it at:")
            table.insert(lines, grey(string.format("  sold by %s, %s%s%s, %s%s", v.by or "?", v.zone or "?",
                (v.sub and v.sub ~= "" and v.sub ~= v.zone) and (", " .. v.sub) or "", v.x and string.format(" (%.0f, %.0f)", v.x, v.y) or "",
                v.currency and "for a currency" or ns.money(v.price or 0), v.limited and string.format(", limited (%d left when seen)", v.limited) or "")))
            if v.x and not point then point = { zone = v.zone, x = v.x, y = v.y, label = (v.by or "Vendor") .. " (" .. itemName(item) .. ")" } end
        else
            local from = recipeFrom(item)
            table.insert(lines, itemLine)
            if from then
                short = short or ("recipe: " .. from)
                table.insert(lines, "  " .. from:gsub("^%l", string.upper))
                if from:find("sold by") then table.insert(lines, grey("  Open the vendor once and its spot shows here, with Show on map.")) end
            else
                short = short or "recipe item"
                table.insert(lines, grey("  Not seen at a vendor yet: it may drop, come from a quest, or be sold for Merchant's Favor."))
            end
        end
    elseif not t and r.src == "" then
        short = "source unknown"
        table.insert(lines, grey("Wowhead doesn't list how to get this one yet. It may be new to Forever: ask, or open a trainer or vendor that has it."))
    elseif not t and not (r.src and r.src:find("6")) then
        short = "trainer"
        table.insert(lines, string.format("Trainer: needs %s %s%d", profName or "skill", r[9] == 1 and "" or "about ", r[3]))
        table.insert(lines, grey("  Open your profession trainer once and the exact skill, level and cost show here."))
    end
    return short, lines, point
end

-- Which recipe of a profession makes an item (Blackmouth Oil from Oily Blackmouth, a bar from ore).
local makers = {}
local function makerOf(pid, item)
    local m = makers[pid]
    if not m then
        m = {}
        for _, r in ipairs(ns.recipes and ns.recipes[pid] or {}) do
            if r[7] > 0 and not m[r[7]] then m[r[7]] = r end
        end
        makers[pid] = m
    end
    return m[item]
end

local function buyCost(r)
    local total = 0
    for i = 1, #r[8], 2 do
        local p = unitPrice(r[8][i])
        if not p then return nil end
        total = total + p * r[8][i + 1]
    end
    -- per item made: a craft that makes 2 (Fire Oil) costs half each
    return total / (r.yield or 1)
end

-- Your professions and skill, read at most once a second: recipeCost asks for every reagent.
local profsNow, profsAt = {}, 0
local function myProfs()
    if GetTime() - profsAt > 1 then
        profsNow, profsAt = ns.myProfessions and ns.myProfessions() or {}, GetTime()
    end
    return profsNow
end

-- What a recipe costs to make: each reagent bought, or made yourself when you can and that's cheaper
-- (one step down: the oil from the fish, not the fish). made[item] = that cost, when it was used.
-- "Yourself" is any of your professions at the skill it needs (2026-11-12): a Blacksmith who mines
-- can smelt their own bars.
local function recipeCost(r, pid, rank)
    local total, missing, made = 0, 0, {}
    for i = 1, #r[8], 2 do
        local id, n = r[8][i], r[8][i + 1]
        local p = unitPrice(id)
        local c
        for opid, op in pairs(myProfs()) do
            local m = makerOf(opid, id)
            local mc = m and m[3] <= (op.rank or 0) and buyCost(m)
            if mc and (not c or mc < c) then c = mc end
        end
        if c and (not p or c < p) then
            made[id] = c
            p = c
        end
        if p then total = total + p * n else missing = missing + 1 end
    end
    return total, missing, made
end

local AH_CUT = 0.05 -- the auction house keeps 5% of a sale

-- An item's usual price (2026-11-26): the median of its cheapest listing, from whichever has more
-- readings: everyone's scans over the last 7 days (Market.lua's 13th and 14th fields, the site's
-- Crafting Profits sum) or your own scans kept. Three readings at least, or there is no usual price:
-- the pool held two readings of Elixir of the Mongoose that week, 82s and 1g 50s, after scans were
-- refused for five days. Returns the price, how many readings, and "pool" or "yours". Your own is
-- cached per item until the next scan, since priceHistory walks every scan's string.
local USUAL_MIN = 3
local USUAL_DAYS = 7
local usualCache = {}
local function usualPrice(id)
    local hist = ns.DB.history or {}
    local key = #hist .. ":" .. (hist[#hist] and hist[#hist].t or 0)
    local c = usualCache[id]
    if not (c and c.key == key) then
        -- the 7 days up to your newest scan, as the pool's run to the market's newest (2026-12-14: all
        -- 30 days kept gave Elixir of Greater Agility a usual of 24s, from November's prices, at 48s)
        local prices, since = {}, (hist[#hist] and hist[#hist].t or time()) - USUAL_DAYS * 86400
        for _, x in ipairs(priceHistory(id)) do if x.scan and x.t >= since then table.insert(prices, x.min) end end
        c = { key = key, usual = #prices >= USUAL_MIN and median(prices) or nil, n = #prices }
        usualCache[id] = c
    end
    local pl = ns.pool and ns.pool.items and ns.pool.items[id]
    local poolN = pl and pl[13] and pl[13] > 0 and pl[14] or 0
    if poolN >= USUAL_MIN and poolN >= c.n then return pl[13], poolN, "pool" end
    return c.usual, c.n, c.usual and "yours"
end

-- What the thing you make sells for after the cut, or nil when it has no price: the cheapest listing
-- now, like the reagents, so the margin is what you'd make crafting and selling it right now
-- (2026-12-14, Chriso: "the number you see is what you think the margin is if you made and sold it
-- right now"; the usual price is for holding, and stays beside it in sellsText). This undoes the
-- 2026-11-26 choice of the usual price, made after one dear hour of Elixir of the Mongoose showed
-- 76s a craft: the "usually" beside the price now flags an hour like that instead.
-- Returns the value, the newest reading and the usual price.
local function sellValue(r)
    if r[7] == 0 then return nil end
    local p = ns.latestPrice(r[7])
    local usual = usualPrice(r[7])
    return p and p.min * (1 - AH_CUT) * (r.yield or 1), p, usual
end

-- The price now, with the week's usual beside it when it's 10% or more away: "76s now, usually 40s
-- (90% over)". Just "usually 40s" when there is no reading now.
local function sellsText(p, usual)
    if p and p.min then
        local vs = usual and (p.min - usual) / usual
        return ns.money(p.min) .. " now" .. (vs and math.abs(vs) >= 0.1
            and string.format(", usually %s (%.0f%% %s)", ns.money(usual), math.abs(vs) * 100, vs > 0 and "over" or "under")
            or (usual and "" or ", no usual price yet"))
    end
    return usual and ("usually " .. ns.money(usual) .. ", none listed now") or "no price yet"
end

-- ---------------------------------------------------------------- what a recipe item teaches (15 Nov)
-- Chriso: a recipe in your bags or on the auction house shows its reagents in the tooltip, but not
-- what they cost, so it can't be judged without opening Professions. These lines give each reagent's
-- price now, the total, what the product sells for, and the profit after the cut; on the recipe
-- item's tooltip and its page in the window.

-- recipe item id -> {pid, recipe}, built once from Data.lua
local recipeByItemIndex
local function recipeTaughtBy(item)
    if not recipeByItemIndex then
        recipeByItemIndex = {}
        for pid, rl in pairs(ns.recipes or {}) do
            for _, r in ipairs(rl) do
                if r[10] and r[10] > 0 and not recipeByItemIndex[r[10]] then recipeByItemIndex[r[10]] = { pid, r } end
            end
        end
    end
    local hit = recipeByItemIndex[item]
    if hit then return hit[1], hit[2] end
end

-- The lines for a recipe: one per reagent (count, name, price each, and the line's cost), then the
-- total, the product's price and the profit. `short` keeps it to what a tooltip can carry.
local function recipeCostLines(pid, r, short)
    local out = {}
    local mine = ns.myProfessions and ns.myProfessions()[pid]
    local total, missing, made = recipeCost(r, pid, mine and mine.rank or 0)
    local oldest
    for i = 1, #r[8], 2 do
        local id, n = r[8][i], r[8][i + 1]
        local p, src, t = unitPrice(id)
        if made[id] then p, src = made[id], "make" end
        if t and (not oldest or t < oldest) then oldest = t end
        local priceText = p and (ns.money(p * n) .. grey(n > 1 and ("  (" .. ns.money(p) .. " each" .. (src == "vendor" and ", vendor" or src == "make" and ", make it" or "") .. ")")
            or (src == "vendor" and "  (vendor)" or src == "make" and "  (make it)" or ""))) or grey("no price yet")
        table.insert(out, string.format("  %d x %s  ·  ", n, itemName(id)) .. priceText)
    end
    local yield = (r.yield or 1) > 1 and (" (makes " .. r.yield .. ")") or ""
    table.insert(out, color(GOLD_HEX, "Mats cost about " .. ns.money(total)) .. (missing > 0 and grey(string.format("  (%d price%s unknown)", missing, missing == 1 and "" or "s")) or "")
        .. (oldest and grey("  · prices " .. when(oldest)) or ""))
    if r[7] > 0 then
        local net, p, usual = sellValue(r)
        if net then
            local line = itemName(r[7]) .. yield .. " sells " .. sellsText(p, usual) .. (p and p.q and (", " .. commas(p.q) .. " listed") or "")
            if missing == 0 then
                local profit = net - total
                line = line .. "  ·  " .. (profit >= 0 and color("ff40d060", "+" .. ns.money(profit) .. " a craft after the cut")
                    or color("ffe05050", "loses " .. ns.money(-profit) .. " a craft after the cut"))
            end
            table.insert(out, line)
        elseif not short then
            table.insert(out, grey(itemName(r[7]) .. yield .. ": no auction price yet"))
        end
    end
    if not short then
        local need = ns.PROF_NAMES[pid] or "skill"
        table.insert(out, grey(mine and string.format("Needs %s %d; you have %d", need, r[3], mine.rank or 0)
            or string.format("Needs %s %d; not one of your professions", need, r[3])))
    end
    return out
end

-- What you last paid for an item and last sold it for, per unit, from the ledger. One pass builds both,
-- and only when the ledger has changed (its length and newest line), so a tooltip is a table lookup,
-- not a walk of up to 3,000 lines each time it's drawn (2026-11-18). Sales are kept by name too: an
-- auction invoice carries no item id.
local ledgerIdx, ledgerKey
local function ledgerIndex()
    local L = ns.DB.ledger or {}
    local last = L[#L]
    local key = #L .. ":" .. (last and last.t or 0) .. ":" .. (last and last.k or "")
    if key ~= ledgerKey then
        local sale, buy = {}, {}
        for i = 1, #L do
            local e = L[i]
            local q = e.q or 0
            if q > 0 then
                if e.k == "ahsale" then
                    local v = { (e.gross or e.c) / q, e.t }
                    if e.i and e.i > 0 then sale[e.i] = v end
                    if e.n then sale[e.n] = v end
                elseif (e.k == "ahbuy" or e.k == "vbuy") and e.i and e.i > 0 and e.c then
                    buy[e.i] = { -e.c / q, e.t, e.k == "vbuy" and "vendor" or "auction" }
                end
            end
        end
        ledgerIdx, ledgerKey = { sale = sale, buy = buy }, key
    end
    return ledgerIdx
end

local function lastSale(id)
    local x = ledgerIndex()
    local v = x.sale[id] or x.sale[C_Item.GetItemNameByID(id) or false]
    if v then return v[1], v[2] end
end

-- What you last paid for it: price each, when, and "auction" or "vendor".
local function lastBuy(id)
    local v = ledgerIndex().buy[id]
    if v then return v[1], v[2], v[3] end
end

-- One line for a tooltip or an item's page: what you paid and what you sold at, the latest of each.
local function tradeLine(id)
    local bits = {}
    local paid, pt, where = lastBuy(id)
    if paid then table.insert(bits, "you paid " .. ns.money(paid) .. " each" .. (where == "vendor" and " at a vendor" or "") .. ", " .. date("%d %b", pt)) end
    local sold, st = lastSale(id)
    if sold then table.insert(bits, "sold at " .. ns.money(sold) .. " each, " .. date("%d %b", st)) end
    if #bits > 0 then return table.concat(bits, "  ·  ") end
end

-- On a recipe item's page in the window: what it teaches and what that costs to make now.
-- How a recipe is learned, in one line: the recipe item's source, or a trainer (15 Nov).
local function learnedText(r)
    if r[10] and r[10] > 0 then return "recipe " .. (recipeFrom(r[10]) or "item, source unknown") end
    return "from a trainer"
end

-- Something a profession makes (the potion, not its recipe): which one, and how its recipe is got.
local function madeByText(id)
    local by = craftedBy(id)
    if not by then return nil end
    return string.format("Made with %s %d, %s", ns.PROF_NAMES[by[1]] or "a profession", by[2][3], learnedText(by[2]))
end

-- Where an herb grows (20 Nov, Chriso: "what zones and how rare and what level"): Data.lua's ns.herbs,
-- from Wowhead's Forever herb nodes: {skill, spots, rarity, {{zone, spots}}, {{bonus node, skill, pct}},
-- main}. "Spots" are the spawn points on Wowhead's map; rarity ranks the herbs by them.
local HERB_RARITY = { "one of the rarest herbs", "rarer than most herbs", "commoner than most herbs", "one of the most common herbs" }
local function herbPct(p) return p > 0 and (p .. "%") or "under 1%" end

-- One line for a tooltip: "Herbalism 150  ·  Stranglethorn Vale, Swamp of Sorrows, Wetlands".
local function herbLine(id)
    local h = ns.herbs and ns.herbs[id]
    if not h then return nil end
    if h[6] then
        local names = {}
        for i = 1, math.min(#h[4], 3) do table.insert(names, h[4][i][1]) end
        return string.format("Herbalism %d  ·  %s%s", h[1], #names > 0 and table.concat(names, ", ") or "where it grows isn't known",
            #h[4] > 3 and string.format(" +%d more", #h[4] - 3) or "")
    end
    local from = {}
    for i = 1, math.min(#h[5], 3) do table.insert(from, h[5][i][1]) end
    return string.format("A bonus from picking %s", table.concat(from, ", "))
end

-- The item page's "Where it grows": the skill, how rare, every zone with its spots, and the other
-- herbs' nodes it also comes from.
local function herbLines(id, lines)
    local h = ns.herbs and ns.herbs[id]
    if not h then return end
    table.insert(lines, "")
    table.insert(lines, color(GOLD_HEX, "Where it grows"))
    if h[6] then
        table.insert(lines, string.format("Herbalism %d to pick  ·  %s spots on Wowhead's map, %s", h[1], commas(h[2]), HERB_RARITY[h[3]] or "how rare isn't known"))
        for i = 1, math.min(#h[4], 10) do
            table.insert(lines, "   " .. h[4][i][1] .. "  " .. grey(commas(h[4][i][2]) .. " spot" .. (h[4][i][2] == 1 and "" or "s")))
        end
        if #h[4] > 10 then table.insert(lines, grey(string.format("   and %d more places", #h[4] - 10))) end
        if #h[5] > 0 then
            local also = {}
            for _, o in ipairs(h[5]) do table.insert(also, string.format("%s %s", o[1], herbPct(o[3]))) end
            table.insert(lines, grey("Also a bonus from picking " .. table.concat(also, ", ")))
        end
    else
        table.insert(lines, "Not a plant of its own: picking these sometimes gives it, as often as Wowhead saw:")
        for _, o in ipairs(h[5]) do
            table.insert(lines, "   " .. o[1] .. "  " .. grey(string.format("Herbalism %d, %s of picks", o[2], herbPct(o[3]))))
        end
        if #h[4] > 0 then
            local names = {}
            for i = 1, math.min(#h[4], 5) do table.insert(names, h[4][i][1]) end
            table.insert(lines, grey("They grow most in " .. table.concat(names, ", ")))
        end
    end
end

-- Herbalism's page in Professions: every herb by the skill it needs, the ones you can pick now and the
-- next few, each with where it grows most.
local function herbalismLines(rank, lines)
    if not ns.herbs then return false end
    local list = {}
    for id, h in pairs(ns.herbs) do if h[6] then table.insert(list, { id = id, h = h }) end end
    if #list == 0 then return false end
    table.sort(list, function(a, b) if a.h[1] ~= b.h[1] then return a.h[1] < b.h[1] end return a.id < b.id end)
    local function line(x, col)
        local names = {}
        for i = 1, math.min(#x.h[4], 3) do table.insert(names, x.h[4][i][1]) end
        return color(col, string.format("%d  %s", x.h[1], itemName(x.id))) .. "  " .. grey(table.concat(names, ", "))
    end
    table.insert(lines, color(GOLD_HEX, "What you can pick now") .. grey("  (the skill it needs, then where it grows most)"))
    local any = false
    for i = #list, 1, -1 do
        local x = list[i]
        if x.h[1] <= rank then table.insert(lines, line(x, "ff40c040")); any = true end
    end
    if not any then table.insert(lines, grey("Nothing yet.")) end
    local soon = 0
    for _, x in ipairs(list) do
        if x.h[1] > rank and soon < 6 then
            if soon == 0 then table.insert(lines, ""); table.insert(lines, color(GOLD_HEX, "Next")) end
            soon = soon + 1
            table.insert(lines, line(x, "ffff8040"))
        end
    end
    table.insert(lines, "")
    table.insert(lines, grey("Pick any herb to see every zone it grows in and how rare it is. From Wowhead's Forever map."))
    return true
end

local function teachesLines(id, lines)
    local pid, r = recipeTaughtBy(id)
    if not pid then
        local made = madeByText(id)
        if made then
            table.insert(lines, "")
            table.insert(lines, made)
        end
        return
    end
    table.insert(lines, "")
    table.insert(lines, color(GOLD_HEX, "Teaches ") .. r[2])
    local from = recipeFrom(id)
    if from then table.insert(lines, "This recipe: " .. from) end
    for _, l in ipairs(recipeCostLines(pid, r)) do table.insert(lines, l) end
end

local function sortBySelling() return ns.DB and ns.DB.profSort == "sell" end
-- Most profit (2026-11-10, Chriso: "things that dont level us up too but make profit"): every recipe at
-- or under your skill, whatever its colour, by what one craft earns after the auction house's cut.
local function sortByProfit() return ns.DB and ns.DB.profSort == "profit" end
local NEXT_SORT = { make = "sell", sell = "profit", profit = "make" }

local function reagentText(r)
    local bits = {}
    for i = 1, #r[8], 2 do table.insert(bits, r[8][i + 1] .. " " .. itemName(r[8][i])) end
    return table.concat(bits, ", ")
end

local function knownRecipe(spell)
    if not (C_TradeSkillUI and C_TradeSkillUI.GetRecipeInfo) then return nil end
    local ok, info = pcall(C_TradeSkillUI.GetRecipeInfo, spell)
    if ok and info then return info.learned end
end

-- a profession's name, for one not in PROF_NAMES (Mining's smelting)
local function profName(pid, fallback)
    return (ns.PROF_NAMES and ns.PROF_NAMES[pid]) or fallback or (pid == 186 and "Mining") or ("profession " .. pid)
end

-- Which of your characters know each recipe (1 Dec, DB.chars from main.lua), by recipe spell: rebuilt
-- only when a character's list changes, so a row asks a table, not the game.
local knownIdx, knownIdxAt = {}, -1
local function knownBy(spell)
    if knownIdxAt ~= (ns.charsChanged or 0) then
        knownIdx, knownIdxAt = {}, ns.charsChanged or 0
        for name, c in pairs(ns.DB.chars or {}) do
            for _, packed in pairs(c.known or {}) do
                for id in packed:gmatch("%d+") do
                    id = tonumber(id)
                    knownIdx[id] = knownIdx[id] or {}
                    table.insert(knownIdx[id], name)
                end
            end
        end
        for _, names in pairs(knownIdx) do table.sort(names) end
    end
    return knownIdx[spell]
end

-- "you know this", "Crypto knows this", "you and Crypto know this", "Crypto and Figle know this", or nil
-- when none of your recorded characters has it (1 Dec, Chriso: "how am i supposed to know what the thing
-- means": it read "known by Crypto", and a recipe nobody knew showed only where to learn it, in the same
-- place, so the two looked alike)
-- one table, not three locals: the list-drawing function is at Lua 5.1's limit of 60 upvalues
local recipeWho = {}
local function andList(t)
    if #t <= 1 then return t[1] or "" end
    return table.concat(t, ", ", 1, #t - 1) .. " and " .. t[#t]
end
local function knownText(spell)
    local me = ns.charName and ns.charName()
    local mine, others = knownRecipe(spell) == true, {}
    for _, name in ipairs(knownBy(spell) or {}) do
        if name == me then mine = true else others[#others + 1] = name end
    end
    if mine then table.insert(others, 1, "you") end
    if #others == 0 then return nil end
    local who = andList(others)
    return color("ff40d060", who .. ((#others == 1 and not mine) and " knows this" or " know this"))
end
recipeWho.andList = andList

-- the row's word on a recipe none of your characters know: said, then where it's learned
function recipeWho.notKnown(source)
    return grey("none of yours know it") .. "  ·  " .. (source or "source unknown")
end

-- Whose recipes are recorded: every character the addon has seen on this account (Holdings and
-- DB.chars), and for each whether its professions have been read since the 1 Dec update.
function recipeWho.status()
    local seen, names = {}, {}
    for name in pairs(ns.DB.holdings or {}) do if not seen[name] then seen[name] = true table.insert(names, name) end end
    for name in pairs(ns.DB.chars or {}) do if not seen[name] then seen[name] = true table.insert(names, name) end end
    table.sort(names)
    local done, missing = {}, {}
    for _, name in ipairs(names) do
        local c = ns.DB.chars and ns.DB.chars[name]
        if not c then
            table.insert(missing, name)
        else
            local profs = {}
            for pid, pr in pairs(c.profs or {}) do
                local k = 0
                for _ in ((c.known and c.known[pid]) or ""):gmatch("%d+") do k = k + 1 end
                table.insert(profs, string.format("%s %d known", profName(pid, pr.name), k))
            end
            table.sort(profs)
            table.insert(done, name .. (#profs > 0 and (" (" .. table.concat(profs, ", ") .. ")") or " (no professions)"))
        end
    end
    return done, missing
end


-- The recipes that give a point at your skill, cheapest per point first; and the ones a little above it.
local function recipesFor(pid, rank)
    local now, soon = {}, {}
    for idx, r in ipairs(ns.recipes and ns.recipes[pid] or {}) do
        if matches(r[2]) then
            local _, chance = skillColor(r, rank)
            if r[3] <= rank and chance > 0 then
                local cost, missing, made = recipeCost(r, pid, rank)
                local sell = sellValue(r)
                local perPoint = missing == 0 and cost / chance or nil
                table.insert(now, { idx = idx, r = r, chance = chance, cost = cost, missing = missing, made = made, sell = sell,
                    perPoint = perPoint, netPerPoint = perPoint and sell and (cost - sell) / chance or nil })
            elseif r[3] > rank and r[3] <= rank + 30 then
                table.insert(soon, { idx = idx, r = r })
            end
        end
    end
    local selling = sortBySelling()
    local function key(x) return selling and (x.netPerPoint or x.perPoint) or x.perPoint end
    table.sort(now, function(a, b)
        local ka, kb = key(a), key(b)
        if (ka ~= nil) ~= (kb ~= nil) then return ka ~= nil end
        if ka and kb and ka ~= kb then return ka < kb end
        return a.chance > b.chance
    end)
    table.sort(soon, function(a, b) return a.r[3] < b.r[3] end)
    return now, soon
end

-- Every recipe you have the skill for that makes something, most profit per craft first. Profit is the
-- product's cheapest listing now (sellValue) after the 5% cut, less the reagents; nil when a price is missing.
local function profitsFor(pid, rank)
    local out = {}
    for idx, r in ipairs(ns.recipes and ns.recipes[pid] or {}) do
        if r[7] > 0 and r[3] <= rank and matches(r[2]) then
            local cost, missing, made = recipeCost(r, pid, rank)
            local sell, p, usual = sellValue(r)
            table.insert(out, { idx = idx, r = r, cost = cost, missing = missing, made = made, sell = sell, p = p, usual = usual,
                profit = missing == 0 and sell and sell - cost or nil })
        end
    end
    table.sort(out, function(a, b)
        if (a.profit ~= nil) ~= (b.profit ~= nil) then return a.profit ~= nil end
        if a.profit and b.profit and a.profit ~= b.profit then return a.profit > b.profit end
        return a.r[2] < b.r[2]
    end)
    return out
end

-- The two readings to compare for an item: your last two full scans, or the pooled pair (everyone's
-- scans, Market.lua) when that's newer. Returns now {min, listed}, was {min, listed}, the seconds
-- between them, and how much of "was" sat in each time-left band as {{shortest seconds, listed}, ...}
-- (nil when not recorded).
local POOL_BANDS = { 0, 1800, 7200, 43200 } -- the pool's four bands, shortest first: where each starts
local function readingPair(id)
    local a, b = ns.DB.lastScan, ns.DB.prevScan
    local now, was = a and a.prices[id], b and ns.scanPrice(b, id)
    local pl = ns.pool and ns.pool.items and ns.pool.items[id]
    if pl and pl[4] and pl[4] > 0 and (not (now and was) or pl[1] > a.t) then
        local bands
        if pl[7] then bands = {} for k = 1, 4 do table.insert(bands, { POOL_BANDS[k], pl[6 + k] or 0 }) end end
        return { pl[2], pl[3] }, { pl[5], pl[6] }, pl[1] - pl[4], bands, true
    end
    if not (now and was) then return nil end
    local bands
    if b.bands and was.tl then
        bands = {}
        for band, q in pairs(was.tl) do table.insert(bands, { b.bands[band] and b.bands[band][1] or 0, q }) end
    end
    return now, was, a.t - b.t, bands, false
end

-- How an item's listings moved between the last two scans: whether it is actually selling.
local function listingTrend(id)
    local now, was, gap, bands, pooled = readingPair(id)
    if not now then return nil end
    local text = string.format("listed %d > %d", was[2], now[2]) .. (pooled and " (all players)" or "")
    -- under a 10% change in listings is noise: a few posted or bought between scans says nothing
    if math.abs(now[2] - was[2]) < math.max(was[2], 1) * 0.1 then return grey(text) end
    if now[2] < was[2] and now[1] >= was[1] then
        -- Fewer listed at the same price is selling only past what could simply have run out: listings
        -- in the earlier scan whose time-left band starts before the gap between the scans may have
        -- expired (Chriso's Rage Potions did, 2026-11-11). New posts in between hide more, so "at least".
        local drop = was[2] - now[2]
        if not bands then return grey(text .. ", price held: sold or ran out") end
        local could = 0
        for _, bq in ipairs(bands) do if bq[1] < gap then could = could + bq[2] end end
        if drop > could then
            return color("ff40d060", string.format("%s, price held: at least %d sold", text, drop - could))
        end
        return grey(string.format("%s, but %d could have run out: can't tell", text, could))
    end
    if now[2] > was[2] and now[1] <= was[1] then return grey(text .. ", price no higher: not much selling") end
    return grey(text)
end

local function button(b, label, fn)
    b:SetText(label)
    b:SetWidth(b:GetFontString():GetStringWidth() + 24)
    b:SetScript("OnClick", fn)
    b:Show()
end

local function recipeMaking(id)
    for pid, list in pairs(ns.recipes or {}) do
        for _, r in ipairs(list) do if r[7] == id then return pid, r end end
    end
end

local function trackButtons(id)
    if not id then return end
    button(detail.b1, ns.isTracked(id) and "Stop tracking" or "Track", function() ns.toggleTrack(id) end)
end

local function professionsSorted()
    local out = {}
    for id, p in pairs(ns.myProfessions and ns.myProfessions() or {}) do table.insert(out, { id = id, p = p }) end
    table.sort(out, function(a, b) return (a.p.name or "") < (b.p.name or "") end)
    return out
end

-- ---------------------------------------------------------------- holdings (14 Nov)
-- What you hold across characters (DB.holdings, main.lua), what you paid for it, and where the price
-- is now, like a stock app's positions (Chriso). Paid is the average per unit from the ledger: bought
-- at the price confirmed, crafted at the reagents' value then. Units from before the ledger began
-- (10 Nov), or crafted with a reagent unpriced, have no cost: the row says how many are known and
-- never guesses the rest. Worth is at the cheapest listing after the 5% cut, which a large lot sold
-- at once won't hold.

local HOLD_MIN = 5 -- fewer than this, with no cost known, is pocket change, not a holding

-- Per item id: units bought or made with a cost, what they cost in all, and units sold since. Sales
-- carry no item id (the invoice names it), so entries are matched by name as the ledger does.
local function costBasis()
    local byName, byId = {}, {}
    for _, e in ipairs(ns.DB.ledger or {}) do
        local key = e.n or ("item " .. (e.i or 0))
        local x = byName[key]
        if not x then x = { units = 0, paid = 0, sold = 0 }; byName[key] = x end
        if (e.i or 0) > 0 then byId[e.i] = x end
        if e.k == "ahbuy" or e.k == "vbuy" then
            x.units, x.paid = x.units + (e.q or 1), x.paid - (e.c or 0)
        elseif e.k == "craft" then
            if e.v then x.units, x.paid = x.units + (e.q or 1), x.paid + e.v end
        elseif e.k == "ahsale" or e.k == "vsell" then
            x.sold = x.sold + (e.q or 1)
        end
    end
    return byId
end

-- Your own listings since the ledger began, per item id (15 Nov): units posted, sold, back unsold
-- (expired), cancelled and still up; the share sold of what's resolved; and the typical hours from
-- post to sale, each sale set against the oldest post still unmatched. Sales carry no item id, so
-- entries are matched by name as the ledger does. One walk of the ledger for every item.
local function listingStats()
    local byName, byId = {}, {}
    for _, e in ipairs(ns.DB.ledger or {}) do
        local key = e.n or ("item " .. (e.i or 0))
        local x = byName[key]
        if not x then x = { posted = 0, sold = 0, expired = 0, cancelled = 0, posts = {}, sales = {} }; byName[key] = x end
        if (e.i or 0) > 0 then byId[e.i] = x end
        if e.k == "post" then x.posted = x.posted + (e.q or 1); table.insert(x.posts, { t = e.t, q = e.q or 1 })
        elseif e.k == "ahsale" then x.sold = x.sold + (e.q or 1); table.insert(x.sales, { t = e.t, q = e.q or 1 })
        elseif e.k == "expired" then x.expired = x.expired + (e.q or 1)
        elseif e.k == "cancelled" then x.cancelled = x.cancelled + (e.q or 1) end
    end
    for _, x in pairs(byName) do
        if x.posted + x.sold + x.expired > 0 then
            x.any = true
            x.up = math.max(0, x.posted - x.sold - x.expired - x.cancelled)
            local resolved = x.sold + x.expired
            x.rate = resolved > 0 and x.sold / resolved or nil
            local hours, pi, left = {}, 1, x.posts[1] and x.posts[1].q or 0
            for _, s in ipairs(x.sales) do
                local need = s.q
                while need > 0 and x.posts[pi] do
                    if left <= 0 then
                        pi = pi + 1
                        left = x.posts[pi] and x.posts[pi].q or 0
                    else
                        local take = math.min(need, left)
                        need, left = need - take, left - take
                        if s.t >= x.posts[pi].t then table.insert(hours, (s.t - x.posts[pi].t) / 3600) end
                    end
                end
            end
            x.hours = #hours > 0 and median(hours) or nil
        end
    end
    return byId
end

local function hoursText(h)
    if h < 1 then return "an hour" end
    if h < 48 then return string.format("%.0f hours", h) end
    return string.format("%.1f days", h / 24)
end

-- "Your listings  120 posted · 95 sold (79%) · 25 came back unsold · 10 still up", for an item's page.
local function listingLines(id, lines, stats)
    local t = (stats or listingStats())[id]
    if not (t and t.any) then return end
    table.insert(lines, "")
    local bits = { commas(t.posted) .. " posted" }
    if t.rate then table.insert(bits, string.format("%s sold (%.0f%%)", commas(t.sold), t.rate * 100))
    elseif t.sold > 0 then table.insert(bits, commas(t.sold) .. " sold") end
    if t.expired > 0 then table.insert(bits, commas(t.expired) .. " came back unsold") end
    if t.cancelled > 0 then table.insert(bits, commas(t.cancelled) .. " cancelled") end
    if t.up > 0 then table.insert(bits, commas(t.up) .. " still up") end
    table.insert(lines, color(GOLD_HEX, "Your listings") .. "  " .. table.concat(bits, "  ·  "))
    if t.hours then table.insert(lines, grey("usually sells within about " .. hoursText(t.hours) .. " of posting")) end
end

-- The positions, most worth first, and the totals: worth (items with a price), paid (units with a
-- cost), gold (every character, mail included), and how many characters have been seen. Worth is the
-- cheapest listing in the scans (1 Dec, Chriso: no depth pricing, just the cheapest listed).
local function holdings()
    local totals, chars = {}, 0
    for char, h in pairs(ns.DB.holdings or {}) do
        chars = chars + 1
        for _, part in ipairs({ { "bags", h.bags }, { "bank", h.bank }, { "mail", h.mail } }) do
            for id, c in pairs(part[2] or {}) do
                local t = totals[id]
                if not t then t = { n = 0, by = {} }; totals[id] = t end
                t.n = t.n + c
                t.by[char] = t.by[char] or { bags = 0, bank = 0, mail = 0 }
                t.by[char][part[1]] = t.by[char][part[1]] + c
            end
        end
    end
    local basis, stats, out = costBasis(), listingStats(), {}
    local sum = { worth = 0, paid = 0, gold = 0, chars = chars, items = 0 }
    for id, t in pairs(totals) do
        local b = basis[id]
        local known = b and math.max(0, math.min(t.n, b.units - b.sold)) or 0
        local avg = b and b.units > 0 and b.paid / b.units or nil
        -- anything with a price counts however few you hold (1 Dec, Cbags: under five didn't show)
        local p = ns.latestPrice(id)
        if t.n >= HOLD_MIN or known > 0 or (p and p.min) then
            sum.items = sum.items + 1
            if matches(itemName(id)) then
                local worth = p and p.min and p.min * t.n * (1 - AH_CUT) or nil
                local paid = avg and known > 0 and avg * known or nil
                if worth then sum.worth = sum.worth + worth end
                if paid then sum.paid = sum.paid + paid end
                table.insert(out, { id = id, n = t.n, by = t.by, known = known, avg = avg, paid = paid,
                    now = p and p.min, listed = p and p.q, at = p and p.t, worth = worth, st = stats[id] })
            end
        end
    end
    for _, h in pairs(ns.DB.holdings or {}) do sum.gold = sum.gold + (h.gold or 0) + (h.mailGold or 0) end
    table.sort(out, function(a, b)
        if (a.worth ~= nil) ~= (b.worth ~= nil) then return a.worth ~= nil end
        if a.worth and b.worth and a.worth ~= b.worth then return a.worth > b.worth end
        return a.n > b.n
    end)
    return out, sum
end

-- ---------------------------------------------------------------- frame pieces

local function backdrop(f, bg, border)
    f:SetBackdrop({ bgFile = "Interface\\Buttons\\WHITE8x8", edgeFile = "Interface\\Buttons\\WHITE8x8", edgeSize = 1 })
    f:SetBackdropColor(unpack(bg or { 0.05, 0.05, 0.05, 0.96 }))
    f:SetBackdropBorderColor(unpack(border or { GOLD[1], GOLD[2], GOLD[3], 0.6 }))
end

local function text(parent, font, r, g, b)
    local fs = parent:CreateFontString(nil, "OVERLAY", font or "GameFontHighlightSmall")
    if r then fs:SetTextColor(r, g, b) end
    fs:SetJustifyH("LEFT")
    return fs
end

local refresh, redraw

local function makeRow(i)
    local r = CreateFrame("Button", nil, list.child, "BackdropTemplate")
    r:SetSize(rowW(), ROW_H)
    backdrop(r, { 0.08, 0.08, 0.08, 0.9 }, { 0, 0, 0, 0 })
    r.icon = r:CreateTexture(nil, "ARTWORK")
    r.icon:SetSize(28, 28)
    r.icon:SetPoint("LEFT", 5, 0)
    r.icon:SetTexCoord(0.07, 0.93, 0.07, 0.93)
    r.name = text(r, "GameFontNormal")
    r.name:SetPoint("TOPLEFT", r.icon, "TOPRIGHT", 8, -1)
    r.name:SetPoint("RIGHT", r, "RIGHT", -170, 0)
    r.name:SetWordWrap(false)
    r.sub = text(r, "GameFontHighlightSmall", 0.6, 0.6, 0.6)
    r.sub:SetPoint("BOTTOMLEFT", r.icon, "BOTTOMRIGHT", 8, 1)
    r.sub:SetPoint("RIGHT", r, "RIGHT", -8, 0)
    r.sub:SetWordWrap(false)
    r.value = text(r, "GameFontHighlightSmall")
    r.value:SetJustifyH("RIGHT")
    r.value:SetPoint("TOPRIGHT", r, "TOPRIGHT", -8, -5)
    r.value:SetWidth(165)
    -- the game's own tooltip for the row's item, or the recipe's spell when it makes no item (14 Nov)
    r:SetScript("OnEnter", function(self)
        if self.key ~= selectedKey then self:SetBackdropColor(0.14, 0.12, 0.06, 0.95) end
        if self.itemID or self.spellID then
            GameTooltip:SetOwner(self, "ANCHOR_NONE")
            GameTooltip:SetPoint("TOPRIGHT", self, "TOPLEFT", -4, 0)
            if self.itemID then GameTooltip:SetItemByID(self.itemID) else GameTooltip:SetSpellByID(self.spellID) end
            GameTooltip:Show()
        end
    end)
    r:SetScript("OnLeave", function(self)
        if self.key ~= selectedKey then self:SetBackdropColor(0.08, 0.08, 0.08, 0.9) end
        GameTooltip:Hide()
    end)
    r:RegisterForClicks("LeftButtonUp")
    r:SetScript("OnClick", function(self)
        if IsShiftKeyDown() and self.itemID then
            local _, link = C_Item.GetItemInfo(self.itemID)
            if link then ChatEdit_InsertLink(link) end
            return
        end
        -- a heading that opens and closes what's under it (Your other characters, Every recipe: 1 Dec)
        if self.toggle then
            self.toggle()
            refresh()
            return
        end
        -- the Used at 60 section: its heading opens and closes it, a profession's heading opens that group
        if self.key == "e60" or (self.key and self.key:match("^e60:")) then
            ns.DB.e60Open = ns.DB.e60Open or {}
            local k = self.key == "e60" and "all" or tonumber(self.key:match("^e60:(%d+)$"))
            ns.DB.e60Open[k] = not self.open
            refresh()
            return
        end
        if self.key and self.key:match("^sortmode:") then
            ns.DB.profSort = NEXT_SORT[ns.DB.profSort] or "sell"
            refresh()
            return
        end
        selectedKey = self.key
        local pid = self.key and self.key:match("^prof:(%d+)$")
        if pid then selProf = (selProf == tonumber(pid)) and nil or tonumber(pid) end
        refresh()
    end)
    rows[i] = r
    return r
end

local function fillRow(r, key, icon, name, nameHex, value, sub, itemID, spellID)
    r.key, r.itemID, r.spellID, r.toggle = key, itemID, spellID, nil
    r.icon:SetTexture(icon or "Interface\\Icons\\INV_Misc_QuestionMark")
    r.name:SetText(color(nameHex or "ffffffff", name or "?"))
    r.value:SetText(value or "")
    r.sub:SetText(sub or "")
    if key == selectedKey then
        r:SetBackdropColor(0.2, 0.16, 0.05, 1)
        r:SetBackdropBorderColor(GOLD[1], GOLD[2], GOLD[3], 0.9)
    else
        r:SetBackdropColor(0.08, 0.08, 0.08, 0.9)
        r:SetBackdropBorderColor(0, 0, 0, 0)
    end
    r:Show()
end

-- ---------------------------------------------------------------- the list

local function subLine(s)
    -- A tracked item's row says what a tracker wants (15 Nov, Chriso's screenshots: "probably for
    -- levelling Alchemy · auction · 1 look, 0s" was noise here): how many are listed, when that was
    -- read, since when it's tracked, and the looks last. The guess stays on the item's page.
    if s.kind == "item" and ns.isTracked and ns.isTracked(s.id) then
        local bits = { color(GOLD_HEX, "tracking") }
        if noteOf(s.id) then table.insert(bits, color(GOLD_HEX, "note")) end
        local p = ns.latestPrice(s.id)
        if p and p.q then table.insert(bits, commas(p.q) .. " listed " .. when(p.t)) end
        local since = ns.DB.tracked and ns.DB.tracked[s.id]
        if since then table.insert(bits, "since " .. date("%d %b", since)) end
        if (s.looks or 0) > 0 then table.insert(bits, string.format("%d look%s", s.looks, s.looks == 1 and "" or "s")) end
        return table.concat(bits, "  ·  ")
    end
    local e = s.events[#s.events] or {}
    local why = e.why and ("you said: " .. e.why) or ("probably " .. (e.g or "looking"))
    local bits = { why, e.ctx or "?" }
    if s.kind == "player" and s.level then bits[2] = "level " .. s.level .. " " .. (s.class or ""):lower() .. ", " .. bits[2] end
    table.insert(bits, string.format("%d look%s, %ds", s.looks, s.looks == 1 and "" or "s", math.floor(s.secs + 0.5)))
    table.insert(bits, when(s.last))
    if s.kind == "item" and ns.isTracked and ns.isTracked(s.id) then table.insert(bits, 1, color(GOLD_HEX, "tracking")) end
    return table.concat(bits, "  ·  ")
end

local function valueText(s)
    if s.kind == "item" then
        -- The last move: the reading before against the newest (13 Nov: an item tracked from Market,
        -- never hovered, had no "price when first looked" and so showed no change at all).
        local h = priceHistory(s.id)
        if #h >= 2 then
            local was, now = h[#h - 1].min, h[#h].min
            if math.abs(now - was) < 1 then return ns.money(now) .. "  " .. grey("no change") end
            return ns.money(was) .. " > " .. ns.money(now) .. "  " .. changeText(was, now)
        end
        local first, cur = priceTrail(s)
        if first and cur then
            if math.abs(cur.min - first.p) < 1 then return ns.money(cur.min) end
            return ns.money(first.p) .. " > " .. ns.money(cur.min) .. "  " .. changeText(first.p, cur.min)
        end
        if cur then return ns.money(cur.min) end
        return grey("no price yet")
    end
    if s.kind == "talent" then
        if s.takenAt then return color("ff40d060", "taken " .. ns.shortDate(s.takenAt)) end
        if s.hadIt then return grey("you have it") end
        return grey("not taken")
    end
    return ""
end

-- ---------------------------------------------------------------- the Market tab's filter

-- Categories for the Market list (2026-11-12, Chriso: "see only material/consumables ... categories
-- to break things into"), by the item's class from the client's own data (GetItemInfoInstant needs no
-- cache). A category with items in it also offers its subclasses (Herb, Cloth, Potion, Elixir...),
-- named as the game names them. The choice is kept in DB.marketCat and DB.marketSub.
local MARKET_CATS = {
    { key = "all", label = "All" },
    { key = "mats", label = "Materials", classes = { [7] = true, [5] = true } }, -- trade goods, reagents
    { key = "cons", label = "Consumables", classes = { [0] = true } },
    { key = "gear", label = "Gear", classes = { [2] = true, [4] = true } },     -- weapons, armour
    { key = "recipes", label = "Recipes", classes = { [9] = true } },
    { key = "bags", label = "Bags", classes = { [1] = true } },
    { key = "other", label = "Other" },
}
local catCache = {}
local function marketCat(id)
    local c = catCache[id]
    if c then return c[1], c[2] end
    local _, _, subType, _, _, classID = C_Item.GetItemInfoInstant(id)
    local key = "other"
    for _, cat in ipairs(MARKET_CATS) do
        if cat.classes and classID and cat.classes[classID] then key = cat.key break end
    end
    catCache[id] = { key, subType ~= "" and subType or nil }
    return key, catCache[id][2]
end

-- The moves in the chosen category and subclass, and the counts the chips show.
-- The categories and kinds count every move, before the sort's filter: counted after it, a sort that
-- kept nothing hid every category (12 Nov, "All 0" and nothing to pick).
local function filterMarket(all, everything)
    local sel, sub = ns.DB.marketCat or "all", ns.DB.marketSub
    local cats, subs, out = { all = #(everything or all) }, {}, {}
    for _, m in ipairs(everything or all) do
        local key, st = marketCat(m.id)
        cats[key] = (cats[key] or 0) + 1
        if st and sel ~= "all" and key == sel then subs[st] = (subs[st] or 0) + 1 end
    end
    for _, m in ipairs(all) do
        local key, st = marketCat(m.id)
        if (sel == "all" or key == sel) and (not sub or st == sub) then table.insert(out, m) end
    end
    return out, cats, subs
end

local function placeList(top)
    list:ClearAllPoints()
    list:SetPoint("TOPLEFT", 12 + sideW(), top)
    list:SetPoint("BOTTOMLEFT", 12 + sideW(), FOOT_H)
    list:SetWidth(LIST_W - sideW())
    list.child:SetWidth(rowW())
    for _, r in ipairs(rows) do r:SetWidth(rowW()) end
end

-- The Market's sorts (DB.marketSort), each a different question about where prices are going.
local MARKET_SORTS = {
    { value = "all", label = "Show all (A to Z)" },
    { value = "move", label = "Biggest change" },
    { value = "up", label = "Rising most" },
    { value = "down", label = "Falling most" },
    { value = "selling", label = "Selling (fewer listed, price held)" },
    { value = "flood", label = "Flooding (more listed, price no higher)" },
    { value = "listed", label = "Most listed" },
    { value = "gold", label = "Most gold on sale" },
}

-- One small popup list, shared by the Kind and Sort buttons.
local menu
local function openMenu(anchor, options, current, onPick)
    if not menu then
        menu = CreateFrame("Frame", nil, frame, "BackdropTemplate")
        backdrop(menu, { 0.05, 0.05, 0.05, 0.98 }, { GOLD[1], GOLD[2], GOLD[3], 0.6 })
        menu:SetFrameStrata("DIALOG")
        menu:EnableMouse(true)
        menu.buttons = {}
    end
    if menu:IsShown() and menu.anchor == anchor then menu:Hide() return end
    menu.anchor = anchor
    local width = 0
    for i, o in ipairs(options) do
        local b = menu.buttons[i]
        if not b then
            b = CreateFrame("Button", nil, menu)
            b:SetHeight(18)
            b.fs = text(b, "GameFontHighlightSmall")
            b.fs:SetPoint("LEFT", 8, 0)
            local hl = b:CreateTexture(nil, "HIGHLIGHT")
            hl:SetAllPoints()
            hl:SetColorTexture(1, 1, 1, 0.08)
            menu.buttons[i] = b
        end
        b.fs:SetText(o.value == current and color(GOLD_HEX, o.label) or o.label)
        width = math.max(width, b.fs:GetStringWidth())
        b:SetScript("OnClick", function() menu:Hide() onPick(o.value) end)
        b:ClearAllPoints()
        b:SetPoint("TOPLEFT", 4, -4 - (i - 1) * 18)
        b:Show()
    end
    for i = #options + 1, #menu.buttons do menu.buttons[i]:Hide() end
    for i = 1, #options do menu.buttons[i]:SetWidth(width + 16) end
    menu:SetSize(width + 24, #options * 18 + 8)
    menu:ClearAllPoints()
    menu:SetPoint("TOPLEFT", anchor, "BOTTOMLEFT", 0, -2)
    menu:Show()
end

local function dropButton(bar, name)
    local b = CreateFrame("Button", nil, bar, "BackdropTemplate")
    backdrop(b, { 0.08, 0.08, 0.08, 1 }, { GOLD[1], GOLD[2], GOLD[3], 0.35 })
    b:SetHeight(20)
    b.label = text(b, "GameFontHighlightSmall")
    b.label:SetPoint("LEFT", 8, 0)
    b.arrow = b:CreateTexture(nil, "ARTWORK")
    b.arrow:SetTexture("Interface\\Buttons\\Arrow-Down-Up")
    b.arrow:SetSize(12, 12)
    b.arrow:SetPoint("RIGHT", -4, -2)
    bar[name] = b
    return b
end

local function marketChip(i)
    local b = frame.mktBar.chips[i]
    if b then return b end
    b = CreateFrame("Button", nil, frame.mktBar, "BackdropTemplate")
    backdrop(b, { 0.08, 0.08, 0.08, 1 }, { 0.3, 0.3, 0.3, 0.6 })
    b:SetHeight(20)
    b.label = text(b, "GameFontHighlightSmall")
    b.label:SetPoint("CENTER")
    b:SetScript("OnClick", function(self)
        ns.DB.marketCat, ns.DB.marketSub = self.value, nil
        mktPage = 1
        list.scroll:SetVerticalScroll(0)
        refresh()
    end)
    frame.mktBar.chips[i] = b
    return b
end

-- Lays the bar out over the list: the categories on the first line, then a Kind menu (the chosen
-- category's kinds, as the game names them) and a Sort menu; moves the list down under it.
local function pagerButton(bar, name, label, step)
    local b = CreateFrame("Button", nil, bar, "BackdropTemplate")
    backdrop(b, { 0.08, 0.08, 0.08, 1 }, { GOLD[1], GOLD[2], GOLD[3], 0.35 })
    b:SetSize(22, 20)
    b.label = text(b, "GameFontHighlightSmall")
    b.label:SetPoint("CENTER")
    b.label:SetText(label)
    b:SetScript("OnClick", function()
        mktPage = mktPage + step
        list.scroll:SetVerticalScroll(0)
        refresh()
    end)
    bar[name] = b
    return b
end

local function drawMarketBar(cats, subs, total)
    local bar = frame.mktBar
    local sel, sub = ns.DB.marketCat or "all", ns.DB.marketSub
    local x, y, n = 0, 0, 0
    for _, c in ipairs(MARKET_CATS) do
        if c.key == "all" or (cats[c.key] or 0) > 0 or c.key == sel then
            n = n + 1
            local b = marketChip(n)
            b.level, b.value = 1, c.key
            local label = c.label .. grey(" " .. (cats[c.key] or 0))
            b.label:SetText(c.key == sel and color(GOLD_HEX, c.label) .. grey(" " .. (cats[c.key] or 0)) or label)
            b:SetWidth(b.label:GetStringWidth() + 12)
            b:SetBackdropBorderColor(GOLD[1], GOLD[2], GOLD[3], c.key == sel and 0.9 or 0.15)
            if x + b:GetWidth() > LIST_W then x, y = 0, y - 24 end
            b:ClearAllPoints()
            b:SetPoint("TOPLEFT", x, y)
            b:Show()
            x = x + b:GetWidth() + 4
        end
    end
    for i = n + 1, #bar.chips do bar.chips[i]:Hide() end

    -- second line: Kind (when a category is chosen) and Sort
    y = y - 24
    x = 0
    local kind = bar.kind or dropButton(bar, "kind")
    if sel ~= "all" and next(subs) then
        local names = {}
        for st in pairs(subs) do table.insert(names, st) end
        table.sort(names, function(a, b) if subs[a] ~= subs[b] then return subs[a] > subs[b] end return a < b end)
        local options = { { value = false, label = "Every kind" } }
        for _, st in ipairs(names) do table.insert(options, { value = st, label = st .. "  " .. subs[st] }) end
        kind.label:SetText(grey("Kind: ") .. (sub or "Every kind"))
        kind:SetWidth(kind.label:GetStringWidth() + 28)
        kind:SetScript("OnClick", function(self)
            openMenu(self, options, sub or false, function(v)
                ns.DB.marketSub = v or nil
                mktPage = 1
                list.scroll:SetVerticalScroll(0)
                refresh()
            end)
        end)
        kind:ClearAllPoints()
        kind:SetPoint("TOPLEFT", x, y)
        kind:Show()
        x = x + kind:GetWidth() + 6
    else
        kind:Hide()
    end
    local sort = bar.sort or dropButton(bar, "sort")
    local mode = ns.DB.marketSort or "move"
    local current = MARKET_SORTS[1].label
    for _, o in ipairs(MARKET_SORTS) do if o.value == mode then current = o.label end end
    sort.label:SetText(grey("Sort: ") .. current)
    sort:SetWidth(sort.label:GetStringWidth() + 28)
    sort:SetScript("OnClick", function(self)
        openMenu(self, MARKET_SORTS, mode, function(v)
            ns.DB.marketSort = v
            mktPage = 1
            list.scroll:SetVerticalScroll(0)
            refresh()
        end)
    end)
    sort:ClearAllPoints()
    sort:SetPoint("TOPLEFT", x, y)
    sort:Show()
    x = x + sort:GetWidth() + 6

    -- pages of MARKET_PAGE rows: "301-600 of 5,432" with a button each way
    local pages = math.max(1, math.ceil((total or 0) / MARKET_PAGE))
    local prev = bar.prev or pagerButton(bar, "prev", "<", -1)
    local nextB = bar.nextB or pagerButton(bar, "nextB", ">", 1)
    if not bar.pageText then bar.pageText = text(bar, "GameFontHighlightSmall") end
    if pages > 1 then
        local first = (mktPage - 1) * MARKET_PAGE + 1
        bar.pageText:SetText(grey(string.format("%s-%s of %s", commas(first), commas(math.min(total, mktPage * MARKET_PAGE)), commas(total))))
        prev:ClearAllPoints()
        prev:SetPoint("TOPLEFT", x, y)
        bar.pageText:ClearAllPoints()
        bar.pageText:SetPoint("LEFT", prev, "RIGHT", 6, 0)
        nextB:ClearAllPoints()
        nextB:SetPoint("LEFT", bar.pageText, "RIGHT", 6, 0)
        prev:SetEnabled(mktPage > 1)
        prev:SetAlpha(mktPage > 1 and 1 or 0.35)
        nextB:SetEnabled(mktPage < pages)
        nextB:SetAlpha(mktPage < pages and 1 or 0.35)
        prev:Show(); nextB:Show(); bar.pageText:Show()
    else
        prev:Hide(); nextB:Hide(); bar.pageText:Hide()
    end

    local height = -y + 22
    bar:SetHeight(height)
    bar:Show()
    placeList(-72 - height - 4)
end

-- The Gear tab (27 Nov): an item's quality colour, and what it changes against yours, green up, red down.
local function qualityHex(q)
    local c = ITEM_QUALITY_COLORS and ITEM_QUALITY_COLORS[q or 1]
    return c and c.hex and c.hex:gsub("^|c", "") or "ffffffff"
end
local function diffText(values, mine, order, most)
    local out = {}
    for i, d in ipairs(ns.gearDiff(values, mine and mine.values, order)) do
        if most and i > most then break end
        out[#out + 1] = color(d[2] and "ff40d060" or "ffe05050", d[1])
    end
    return table.concat(out, "  ")
end

-- The Gear tab's stat column: the picked stats in order, each with up, down and x, then every other
-- stat to add. Rows are made once and reused.
local function sideRow(i)
    local side = frame.gearSide
    local r = side.rows[i]
    if r then return r end
    r = CreateFrame("Button", nil, side)
    r:SetSize(SIDE_W - 12, 18)
    r:SetHighlightTexture("Interface\\Buttons\\UI-Listbox-Highlight2", "ADD")
    r.label = text(r, "GameFontHighlightSmall")
    r.label:SetPoint("LEFT", 4, 0)
    r.label:SetPoint("RIGHT", -52, 0)
    r.label:SetWordWrap(false)
    local function small(tex, x)
        local b = CreateFrame("Button", nil, r)
        b:SetSize(16, 16)
        b:SetPoint("RIGHT", x, 0)
        if tex then
            b:SetNormalTexture(tex .. "-Up")
            b:SetPushedTexture(tex .. "-Down")
            b:SetHighlightTexture("Interface\\Buttons\\ButtonHilight-Square", "ADD")
        end
        return b
    end
    r.up = small("Interface\\ChatFrame\\UI-ChatIcon-ScrollUp", -36)
    r.down = small("Interface\\ChatFrame\\UI-ChatIcon-ScrollDown", -18)
    r.del = small(nil, -1)
    r.del.x = text(r.del, "GameFontNormal", 0.85, 0.35, 0.35)
    r.del.x:SetPoint("CENTER", 0, 1)
    r.del.x:SetText("x")
    r.up:SetScript("OnClick", function() ns.gearMove(r.stat, -1); refresh() end)
    r.down:SetScript("OnClick", function() ns.gearMove(r.stat, 1); refresh() end)
    r.del:SetScript("OnClick", function() ns.gearRemove(r.stat); refresh() end)
    r:SetScript("OnClick", function() if not r.picked then ns.gearAdd(r.stat); refresh() end end)
    side.rows[i] = r
    return r
end

local function drawGearSide()
    local side = frame.gearSide
    local order = ns.gearOrder()
    local y = -32
    local n = 0
    local function put(stat, label, picked, i)
        n = n + 1
        local r = sideRow(n)
        r.stat, r.picked = stat, picked
        r.label:SetText(label)
        r.up:SetShown(picked and i > 1)
        r.down:SetShown(picked and i < #order)
        r.del:SetShown(picked)
        r:ClearAllPoints()
        r:SetPoint("TOPLEFT", 6, y)
        r:Show()
        y = y - 18
    end
    local picked = {}
    for i, k in ipairs(order) do
        picked[k] = true
        put(k, color(GOLD_HEX, i .. ".") .. " " .. ns.GEAR_STAT_BY_KEY[k][2], true, i)
    end
    side.none:SetShown(#order == 0)
    if #order == 0 then
        side.none:ClearAllPoints()
        side.none:SetPoint("TOPLEFT", 10, y - 2)
        y = y - 18
    end
    y = y - 8
    side.addTitle:ClearAllPoints()
    side.addTitle:SetPoint("TOPLEFT", 10, y)
    y = y - 18
    for _, st in ipairs(ns.GEAR_STATS) do
        if not picked[st[1]] then put(st[1], grey("+ " .. st[2]), false, 0) end
    end
    for i = n + 1, #side.rows do side.rows[i]:Hide() end
end

local function drawList()
    if tab ~= "movers" and frame.mktBar:IsShown() then
        frame.mktBar:Hide()
        if menu then menu:Hide() end
        placeList(-72)
    end
    local n, y = 0, -2
    local function place(r)
        r:ClearAllPoints()
        r:SetPoint("TOPLEFT", 2, y)
        y = y - ROW_H - 3
    end
    local side = tab == "gear"
    if frame.gearSide:IsShown() ~= side then
        frame.gearSide:SetShown(side)
        placeList(-72)
    end
    if tab == "gear" then
        drawGearSide()
        local G = ns.gearView()
        if #G.order == 0 then
            list.note:SetText("Add the stats you want on the left, most wanted first.")
        else
            local priced = 0
            for _, sl in ipairs(G.slots) do if #sl.list > 0 then priced = priced + 1 end end
            list.note:SetText(G.loading > 0 and string.format("Loading %d items from the game; this fills in as they arrive.", G.loading)
                or (priced == 0 and "Nothing on the auction house for you yet: a scan, or everyone's prices after a /reload, fills this in." or ""))
            for _, sl in ipairs(G.slots) do
                local best, mine = sl.list[1], sl.mine
                local wear = "yours: " .. ((mine and not mine.empty) and (mine.name or "something") or "nothing")
                local value, sub
                if best and best.better then
                    value = diffText(best.values, mine, G.order, 3)
                    sub = color(qualityHex(best.q), best.name) .. "  ·  " .. ns.money(best.price) .. "  ·  " .. wear
                elseif best then
                    value = grey("nothing better")
                    sub = wear
                else
                    value, sub = grey("none on the AH"), wear
                end
                n = n + 1
                local r = rows[n] or makeRow(n)
                local up = best and best.better and best
                local icon = (up and up.icon) or (mine and mine.link and C_Item.GetItemIconByID(mine.link)) or "Interface\\Icons\\INV_Misc_QuestionMark"
                fillRow(r, "gear:" .. sl.name, icon, sl.name, GOLD_HEX, value, sub, up and up.id)
                place(r)
            end
        end
    elseif tab == "prof" then
        local profs = professionsSorted()
        list.note:SetText(#profs == 0 and "This character has no professions. Who knows what, your other characters and every recipe are below." or "")
        for _, pr in ipairs(profs) do
            local pid, p = pr.id, pr.p
            local hasRecipes = ns.recipes and ns.recipes[pid]
            -- worked out once per profession per redraw (each walks every recipe and reagent)
            local now, soon = {}, {}
            if hasRecipes then now, soon = recipesFor(pid, p.rank) end
            local profits = hasRecipes and sortByProfit() and profitsFor(pid, p.rank) or nil
            local cheapest = now[1] and now[1].perPoint
            n = n + 1
            local r = rows[n] or makeRow(n)
            local sub = not hasRecipes and "a gathering skill: no recipes"
                or (#now .. " recipe" .. (#now == 1 and "" or "s") .. " give a point now" .. (cheapest and ("  ·  cheapest about " .. ns.money(cheapest) .. " a point") or ""))
            if profits then
                local earning = 0
                for _, x in ipairs(profits) do if x.profit and x.profit > 0 then earning = earning + 1 end end
                sub = earning .. " recipe" .. (earning == 1 and "" or "s") .. " make a profit"
                    .. (earning > 0 and ("  ·  best about " .. ns.money(profits[1].profit) .. " a craft") or "")
            end
            fillRow(r, "prof:" .. pid, PROF_ICONS[pid] or "Interface\\Icons\\INV_Misc_QuestionMark", p.name or "?", GOLD_HEX,
                (p.rank or 0) .. " / " .. (p.max or "?"), sub)
            place(r)
            if selProf == pid and hasRecipes then
                n = n + 1
                local sw = rows[n] or makeRow(n)
                fillRow(sw, "sortmode:" .. pid, "Interface\\Icons\\INV_Misc_Coin_02",
                    "   " .. (sortByProfit() and "Most profit" or sortBySelling() and "Cheapest after selling what you make" or "Cheapest to make"), GOLD_HEX,
                    grey("click to switch"), sortByProfit()
                        and "   everything you can make, points or not: what one craft earns at the price now, after the 5% cut"
                        or sortBySelling()
                        and "   less what the product sells for on the auction house, after its 5% cut; click for most profit"
                        or "   the reagents' cost per skill point; click to count what you'd sell the products for")
                place(sw)
                if profits then
                    for i = 1, math.min(#profits, 60) do
                        local x = profits[i]
                        local hex = skillColor(x.r, p.rank)
                        local value
                        if x.profit then
                            value = x.profit > 0 and color("ff40d060", "+" .. ns.money(x.profit) .. " a craft")
                                or ("loses " .. ns.money(-x.profit) .. " a craft")
                        else
                            value = grey(x.missing > 0 and (x.missing .. " price" .. (x.missing == 1 and "" or "s") .. " unknown") or "no auction price")
                        end
                        local bits = { knownText(x.r[1]) or recipeWho.notKnown(sourceOf(x.r, p.name)) }
                        if x.p or x.usual then
                            table.insert(bits, "sells " .. sellsText(x.p, x.usual) .. ((x.r.yield or 1) > 1 and (" (makes " .. x.r.yield .. ")") or "")
                                .. (x.p and x.p.q and (", " .. x.p.q .. " listed") or ""))
                        end
                        local trend = listingTrend(x.r[7])
                        if trend then table.insert(bits, trend) end
                        n = n + 1
                        local rr = rows[n] or makeRow(n)
                        fillRow(rr, "recipe:" .. pid .. ":" .. x.idx, C_Item.GetItemIconByID(x.r[7]) or C_Spell.GetSpellTexture(x.r[1]),
                            "   " .. x.r[2], hex, value, "   " .. table.concat(bits, "  ·  "), x.r[7] > 0 and x.r[7] or nil, x.r[1])
                        place(rr)
                    end
                end
                for i = 1, sortByProfit() and 0 or math.min(#now, 60) do
                    local x = now[i]
                    local hex = skillColor(x.r, p.rank)
                    local value
                    if sortBySelling() and x.netPerPoint then
                        value = x.netPerPoint <= 0 and color("ff40d060", "earns " .. ns.money(-x.netPerPoint) .. " a point")
                            or (ns.money(x.netPerPoint) .. " a point")
                    else
                        value = x.perPoint and ("about " .. ns.money(x.perPoint) .. " a point")
                            or (x.missing > 0 and grey(x.missing .. " price" .. (x.missing == 1 and "" or "s") .. " unknown") or "")
                    end
                    local how = knownText(x.r[1]) or recipeWho.notKnown(sourceOf(x.r, p.name))
                    if x.sell then how = how .. "  ·  sells " .. ns.money(x.sell / (1 - AH_CUT) / (x.r.yield or 1)) .. ((x.r.yield or 1) > 1 and (" (makes " .. x.r.yield .. ")") or "") end
                    if next(x.made) then how = how .. "  ·  makes its own " .. (function()
                        local t = {} for id in pairs(x.made) do table.insert(t, itemName(id)) end return table.concat(t, ", ") end)() end
                    n = n + 1
                    local rr = rows[n] or makeRow(n)
                    fillRow(rr, "recipe:" .. pid .. ":" .. x.idx, (x.r[7] > 0 and C_Item.GetItemIconByID(x.r[7])) or C_Spell.GetSpellTexture(x.r[1]),
                        "   " .. x.r[2], hex, value, "   " .. reagentText(x.r) .. "  ·  " .. how, x.r[7] > 0 and x.r[7] or nil, x.r[1])
                    place(rr)
                end
                if #soon > 0 and not sortByProfit() then
                    n = n + 1
                    local rr = rows[n] or makeRow(n)
                    local names = {}
                    for i = 1, math.min(#soon, 6) do table.insert(names, soon[i].r[2] .. " (" .. soon[i].r[3] .. ")") end
                    fillRow(rr, "soon:" .. pid, "Interface\\Icons\\INV_Misc_Book_09", "   Coming up", "ffaaaaaa", "",
                        "   " .. table.concat(names, ", "))
                    place(rr)
                end
            end
        end
        -- Your other characters (1 Dec, Chriso: "when we are on bank alts we can see what our mains are
        -- able to craft"): each one's professions as last seen on them (DB.chars, main.lua), and under a
        -- profession every recipe that character knows, most profit first, with its reagents. Closed
        -- until clicked; a search opens the ones with a match.
        local me = ns.charName and ns.charName()
        do
            local done, missing = recipeWho.status()
            n = n + 1
            local w = rows[n] or makeRow(n)
            fillRow(w, "whoknows", "Interface\\Icons\\INV_Misc_Book_08", "Who knows what", GOLD_HEX,
                #missing > 0 and color("ffff8040", #missing .. " not recorded yet") or color("ff40d060", "all recorded"),
                #missing > 0 and ("log in on " .. recipeWho.andList(missing) .. " and open their professions, then their recipes show")
                    or table.concat(done, "; "))
            w.toggle = function() end
            place(w)
        end
        ns.DB.charsOpen = ns.DB.charsOpen or {}
        local alts = {}
        for name, c in pairs(ns.DB.chars or {}) do
            if name ~= me then
                for pid, p in pairs(c.profs or {}) do
                    if ns.recipes and ns.recipes[pid] then
                        table.insert(alts, { name = name, pid = pid, p = p, at = c.at, set = ns.knownSet(c.known and c.known[pid]) })
                    end
                end
            end
        end
        table.sort(alts, function(a, b)
            if a.name ~= b.name then return a.name < b.name end
            return profName(a.pid, a.p.name) < profName(b.pid, b.p.name)
        end)
        if #alts > 0 then
            local open = ns.DB.charsOpen.all ~= false
            n = n + 1
            local h = rows[n] or makeRow(n)
            fillRow(h, "chars", "Interface\\Icons\\INV_Misc_GroupNeedMore", "Your other characters", GOLD_HEX,
                grey(open and "click to close" or "click to open"), "what each one can make, as it was when you last played them")
            h.toggle = function() ns.DB.charsOpen.all = not open end
            place(h)
            for _, a in ipairs(open and alts or {}) do
                local k = a.name .. ":" .. a.pid
                local items, count = {}, 0
                for idx, r in ipairs(ns.recipes[a.pid]) do
                    if a.set[r[1]] then
                        count = count + 1
                        if matches(r[2]) then table.insert(items, { idx = idx, r = r }) end
                    end
                end
                local aOpen = ns.DB.charsOpen[k] == true or (query ~= "" and #items > 0)
                if query == "" or #items > 0 then
                    n = n + 1
                    local ph = rows[n] or makeRow(n)
                    fillRow(ph, "char:" .. k, PROF_ICONS[a.pid] or "Interface\\Icons\\INV_Misc_QuestionMark",
                        "   " .. a.name .. "  ·  " .. profName(a.pid, a.p.name), GOLD_HEX, (a.p.rank or 0) .. " / " .. (a.p.max or "?"),
                        "   " .. (count > 0 and (count .. " recipe" .. (count == 1 and "" or "s") .. " known") or ("none seen yet: open the profession on " .. a.name))
                        .. (a.at and ("  ·  as of " .. ns.shortDate(a.at)) or "") .. "  ·  " .. (aOpen and "click to close" or "click to open"))
                    ph.toggle = function() ns.DB.charsOpen[k] = not aOpen end
                    place(ph)
                    if aOpen then
                        local rank = a.p.rank or 0
                        for _, x in ipairs(items) do
                            x.cost, x.missing = recipeCost(x.r, a.pid, rank)
                            x.net = sellValue(x.r)
                            x.profit = x.missing == 0 and x.net and x.net - x.cost or nil
                        end
                        table.sort(items, function(x, y)
                            if (x.profit ~= nil) ~= (y.profit ~= nil) then return x.profit ~= nil end
                            if x.profit and y.profit and x.profit ~= y.profit then return x.profit > y.profit end
                            return x.r[2] < y.r[2]
                        end)
                        for _, x in ipairs(items) do
                            local r2 = x.r
                            local value = x.profit and (x.profit >= 0 and color("ff40d060", "+" .. ns.money(x.profit) .. " a craft")
                                or ("loses " .. ns.money(-x.profit))) or (x.missing == 0 and ("mats " .. ns.money(x.cost)) or grey("prices unknown"))
                            local sub = reagentText(r2) .. (x.missing == 0 and ("  ·  mats " .. ns.money(x.cost)) or "")
                            n = n + 1
                            local rr = rows[n] or makeRow(n)
                            fillRow(rr, "recipe:" .. a.pid .. ":" .. x.idx, (r2[7] > 0 and C_Item.GetItemIconByID(r2[7])) or C_Spell.GetSpellTexture(r2[1]),
                                "      " .. r2[2], skillColor(r2, rank), value, "      " .. sub, r2[7] > 0 and r2[7] or nil, r2[1])
                            place(rr)
                        end
                    end
                end
            end
        end
        -- Used at 60 (15 Nov, Chriso: "the max level consumables from professions"): every recipe whose
        -- product the game data marks as used at 60 (Data.lua field 11, observer_data.py used_at_60) and
        -- is a consumable, plus enchants, in every profession, whatever your skill. The list above only
        -- reaches your skill, so these never showed. Grouped by profession, yours first and open.
        local mine, groups, order = ns.myProfessions and ns.myProfessions() or {}, {}, {}
        for pid, rl in pairs(ns.recipes or {}) do
            for idx, r in ipairs(rl) do
                if r[11] == 1 and matches(r[2]) then
                    -- worked out once per recipe: the item class never changes
                    if r.cons == nil then r.cons = r[7] == 0 or select(6, C_Item.GetItemInfoInstant(r[7])) == 0 end
                    if r.cons then
                        if not groups[pid] then groups[pid] = {}; table.insert(order, pid) end
                        table.insert(groups[pid], { idx = idx, r = r })
                    end
                end
            end
        end
        table.sort(order, function(a, b)
            if (mine[a] ~= nil) ~= (mine[b] ~= nil) then return mine[a] ~= nil end
            return (ns.PROF_NAMES[a] or "") < (ns.PROF_NAMES[b] or "")
        end)
        local total = 0
        for _, pid in ipairs(order) do total = total + #groups[pid] end
        if total > 0 then
            local open = not (ns.DB.e60Open and ns.DB.e60Open.all == false)
            n = n + 1
            local r = rows[n] or makeRow(n)
            fillRow(r, "e60", "Interface\\Icons\\INV_Potion_97", "Used at 60", GOLD_HEX, grey(open and "click to close" or "click to open"),
                string.format("%d consumables and enchants used at max level, in %d profession%s, whatever your skill", total, #order, #order == 1 and "" or "s"))
            r.open = open
            place(r)
            for _, pid in ipairs(open and order or {}) do
                local my = mine[pid]
                local gOpen = ns.DB.e60Open and ns.DB.e60Open[pid]
                if gOpen == nil then gOpen = my ~= nil end
                n = n + 1
                local h = rows[n] or makeRow(n)
                fillRow(h, "e60:" .. pid, PROF_ICONS[pid] or "Interface\\Icons\\INV_Misc_QuestionMark", "   " .. (ns.PROF_NAMES[pid] or "?"), GOLD_HEX,
                    #groups[pid] .. " recipes", "   " .. (my and ("you have it, " .. (my.rank or 0)) or "this character doesn't have it") .. "  ·  " .. (gOpen and "click to close" or "click to open"))
                h.open = gOpen
                place(h)
                if gOpen then
                    local rank = my and my.rank or 0
                    local items = groups[pid]
                    for _, x in ipairs(items) do
                        x.cost, x.missing = recipeCost(x.r, pid, rank)
                        x.net, x.p, x.usual = sellValue(x.r)
                        x.profit = x.missing == 0 and x.net and x.net - x.cost or nil
                    end
                    -- most profit first; those without a price after, by the skill they need
                    table.sort(items, function(a, b)
                        if (a.profit ~= nil) ~= (b.profit ~= nil) then return a.profit ~= nil end
                        if a.profit and b.profit and a.profit ~= b.profit then return a.profit > b.profit end
                        return a.r[3] > b.r[3]
                    end)
                    for _, x in ipairs(items) do
                        local r2 = x.r
                        local hex = my and (r2[3] > rank and "ffff8040" or skillColor(r2, rank)) or "ffffffff"
                        local value = x.profit and (x.profit >= 0 and color("ff40d060", "+" .. ns.money(x.profit) .. " a craft")
                            or ("loses " .. ns.money(-x.profit))) or (x.missing == 0 and ("costs " .. ns.money(x.cost)) or grey("prices unknown"))
                        local bits = { (my and r2[3] > rank) and color("ffff8040", "needs " .. r2[3]) or ("from " .. r2[3]) }
                        table.insert(bits, knownText(r2[1]) or recipeWho.notKnown(r2[10] and r2[10] > 0
                            and (recipeFrom(r2[10]) or "recipe item, source unknown") or "trainer"))
                        if x.missing == 0 then table.insert(bits, "mats " .. ns.money(x.cost)) end
                        if x.p or x.usual then table.insert(bits, "sells " .. sellsText(x.p, x.usual) .. (x.p and x.p.q and (", " .. commas(x.p.q) .. " listed") or "")) end
                        n = n + 1
                        local rr = rows[n] or makeRow(n)
                        fillRow(rr, "recipe:" .. pid .. ":" .. x.idx, (r2[7] > 0 and C_Item.GetItemIconByID(r2[7])) or C_Spell.GetSpellTexture(r2[1]),
                            "      " .. r2[2], hex, value, "      " .. table.concat(bits, "  ·  "), r2[7] > 0 and r2[7] or nil, r2[1])
                        place(rr)
                    end
                end
            end
        end
        -- Every recipe (1 Dec, Chriso: "add all recipes to the professions tab ... on my bank account ... I
        -- cant see what I need for a particular low level recipe"): all of Data.lua's recipes, by profession
        -- and then the game's four skill brackets, each closed until clicked, with the reagents on the row.
        -- A search opens whatever matches. Data.lua is in memory anyway: this costs only the rows drawn.
        local BRACKETS = { { 1, 74, "Apprentice, 1 to 74" }, { 75, 149, "Journeyman, 75 to 149" },
            { 150, 224, "Expert, 150 to 224" }, { 225, 100000, "Artisan, 225 and up" } }
        ns.DB.everyOpen = ns.DB.everyOpen or {}
        local searching = query ~= ""
        local every, everyTotal = {}, 0
        for pid, rl in pairs(ns.recipes or {}) do
            local c = 0
            for _, r in ipairs(rl) do if matches(r[2]) then c = c + 1 end end
            if c > 0 then table.insert(every, { pid = pid, n = c }) everyTotal = everyTotal + c end
        end
        table.sort(every, function(a, b) return profName(a.pid) < profName(b.pid) end)
        if everyTotal > 0 then
            local open = ns.DB.everyOpen.all == true or searching
            n = n + 1
            local h = rows[n] or makeRow(n)
            fillRow(h, "every", "Interface\\Icons\\INV_Misc_Book_11", "Every recipe", GOLD_HEX, grey(open and "click to close" or "click to open"),
                searching and string.format("%s recipe%s match your search", commas(everyTotal), everyTotal == 1 and "" or "s")
                or string.format("all %s recipes in %d professions and what each needs, for any character", commas(everyTotal), #every))
            h.toggle = function() ns.DB.everyOpen.all = not open end
            place(h)
            for _, g in ipairs(open and every or {}) do
                local pid = g.pid
                local my = mine[pid]
                local rank = my and my.rank or 0
                local pOpen = ns.DB.everyOpen[pid] == true or searching
                n = n + 1
                local ph = rows[n] or makeRow(n)
                fillRow(ph, "every:" .. pid, PROF_ICONS[pid] or "Interface\\Icons\\INV_Misc_QuestionMark", "   " .. profName(pid), GOLD_HEX,
                    g.n .. " recipe" .. (g.n == 1 and "" or "s"),
                    "   " .. (my and ("you have it, " .. rank) or "this character doesn't have it") .. "  ·  " .. (pOpen and "click to close" or "click to open"))
                ph.toggle = function() ns.DB.everyOpen[pid] = not pOpen end
                place(ph)
                for bi, b in ipairs(pOpen and BRACKETS or {}) do
                    local items = {}
                    for idx, r in ipairs(ns.recipes[pid]) do
                        if r[3] >= b[1] and r[3] <= b[2] and matches(r[2]) then table.insert(items, { idx = idx, r = r }) end
                    end
                    if #items > 0 then
                        local bk = pid .. ":" .. bi
                        local bOpen = ns.DB.everyOpen[bk] == true or searching
                        n = n + 1
                        local bh = rows[n] or makeRow(n)
                        fillRow(bh, "every:" .. bk, "Interface\\Icons\\INV_Misc_Book_09", "      " .. b[3], "ffcccccc",
                            #items .. " recipe" .. (#items == 1 and "" or "s"), "      " .. (bOpen and "click to close" or "click to open"))
                        bh.toggle = function() ns.DB.everyOpen[bk] = not bOpen end
                        place(bh)
                        if bOpen then
                            table.sort(items, function(x, y)
                                if x.r[3] ~= y.r[3] then return x.r[3] < y.r[3] end
                                return x.r[2] < y.r[2]
                            end)
                            for _, x in ipairs(items) do
                                local r2 = x.r
                                local cost, missing = recipeCost(r2, pid, rank)
                                local hex = my and (r2[3] > rank and "ffaaaaaa" or skillColor(r2, rank)) or "ffffffff"
                                local bits = { "from " .. r2[3], reagentText(r2) }
                                table.insert(bits, knownText(r2[1]) or recipeWho.notKnown(r2[10] and r2[10] > 0
                                    and (recipeFrom(r2[10]) or "recipe item, source unknown") or "trainer"))
                                n = n + 1
                                local rr = rows[n] or makeRow(n)
                                fillRow(rr, "recipe:" .. pid .. ":" .. x.idx, (r2[7] > 0 and C_Item.GetItemIconByID(r2[7])) or C_Spell.GetSpellTexture(r2[1]),
                                    "         " .. r2[2], hex, missing == 0 and ("mats " .. ns.money(cost)) or grey("prices unknown"),
                                    "         " .. table.concat(bits, "  ·  "), r2[7] > 0 and r2[7] or nil, r2[1])
                                place(rr)
                            end
                        end
                    end
                end
            end
        end
    elseif tab == "hold" then
        local hs, sum = holdings()
        list.note:SetText(sum.chars == 0 and "Nothing recorded yet: it fills in a moment after you log in, and the bank when you open it."
            or (#hs == 0 and query == "" and string.format("Nothing held yet with a price: scan the auction house. Items with no price show from %d up.", HOLD_MIN)) or "")
        n = n + 1
        local r = rows[n] or makeRow(n)
        local bits = {}
        if sum.paid > 0 then table.insert(bits, "paid " .. ns.money(sum.paid) .. " for the units with a known cost") end
        if sum.gold > 0 then table.insert(bits, "gold " .. ns.money(sum.gold) .. (sum.chars > 1 and (" on " .. sum.chars .. " characters") or "")) end
        fillRow(r, "holdsum", "Interface\\Icons\\INV_Misc_Coin_02", "Everything you hold", GOLD_HEX,
            sum.worth > 0 and ("worth about " .. ns.money(sum.worth)) or grey("no prices yet: scan the auction house"),
            table.concat(bits, "  ·  "))
        place(r)
        for i = 1, math.min(#hs, 200) do
            local x = hs[i]
            n = n + 1
            r = rows[n] or makeRow(n)
            local value = x.worth and (ns.money(x.worth) .. (x.avg and x.now and ("  " .. changeText(x.avg, x.now)) or "")) or grey("no price yet")
            -- four things at a glance; how many have a known cost, and which characters hold it, are
            -- on the item's page (a longer row was cut off at the window's width, 15 Nov)
            local sub = { commas(x.n) .. " held" }
            if x.avg then table.insert(sub, "paid ~" .. ns.money(x.avg) .. (x.known < x.n and " (some)" or "")) end
            if x.now then table.insert(sub, "cheapest " .. ns.money(x.now)) end
            if x.st and x.st.rate then table.insert(sub, string.format("%.0f%% of what you post sells", x.st.rate * 100)) end
            fillRow(r, "hold:" .. x.id, C_Item.GetItemIconByID(x.id), itemName(x.id), nameColor({ kind = "item", id = x.id }),
                value, table.concat(sub, "  ·  "), x.id)
            place(r)
        end
    elseif tab == "ledger" then
        local periods = { { "Today", startOfToday() }, { "Last 7 days", time() - 7 * 86400 }, { "All time", 0 } }
        list.note:SetText(#(ns.DB.ledger or {}) == 0
            and "Nothing yet. Craft something, buy or sell at the auction house, or collect a sale from the mailbox." or "")
        for _, pd in ipairs(periods) do
            local t = ledgerTotals(pd[2])
            n = n + 1
            local r = rows[n] or makeRow(n)
            fillRow(r, "lsum:" .. pd[1], "Interface\\Icons\\INV_Misc_Coin_01", pd[1], GOLD_HEX, "net " .. signedMoney(t.earned - t.spent),
                string.format("made %d  ·  spent %s  ·  earned %s", t.made, ns.money(t.spent), ns.money(t.earned)))
            place(r)
        end
        local items = ledgerItems()
        for i = 1, math.min(#items, 200) do
            local x = items[i]
            if matches(x.name) then
                local bits = {}
                if x.made > 0 then table.insert(bits, "made " .. x.made) end
                if x.bought > 0 then table.insert(bits, string.format("bought %d for %s", x.bought, ns.money(x.spent))) end
                if x.posted > 0 then table.insert(bits, "posted " .. x.posted) end
                if x.sold > 0 then table.insert(bits, string.format("sold %d for %s", x.sold, ns.money(x.earned))) end
                if x.expired > 0 then table.insert(bits, x.expired .. " came back unsold") end
                table.insert(bits, when(x.last))
                n = n + 1
                local r = rows[n] or makeRow(n)
                fillRow(r, "ledger:" .. x.name, (x.i and x.i > 0) and C_Item.GetItemIconByID(x.i) or "Interface\\Icons\\INV_Misc_Bag_10",
                    x.name, (x.i and x.i > 0) and nameColor({ kind = "item", id = x.i }) or "ffffffff",
                    (x.earned - x.spent ~= 0) and signedMoney(x.earned - x.spent) or "", table.concat(bits, "  ·  "), (x.i and x.i > 0) and x.i or nil)
                place(r)
            end
        end
    elseif tab == "movers" then
        local mode = ns.DB.marketSort or "move"
        local showAll = mode == "all"
        local all, label, everything
        if showAll then all = everythingRows(); everything = all
        else all, label, everything = movers() end
        local ms, cats, subs = filterMarket(all, everything)
        local pages = math.max(1, math.ceil(#ms / MARKET_PAGE))
        if mktPage > pages then mktPage = pages end
        if mktPage < 1 then mktPage = 1 end
        drawMarketBar(cats, subs, #ms)
        local last = ns.DB.lastScan
        local shown = #ms == 0 and #(everything or {}) > 0 and "Nothing here for this sort and category. "
            or (ns.DB.marketCat or "all") ~= "all" and string.format("%s of %s %s. ", commas(#ms), commas(#all), showAll and "items" or "moves") or ""
        if showAll then
            list.note:SetText(last and (shown .. string.format("Everything in your last scan (%s), A to Z: %s items", when(last.t), commas(#all)))
                or "No full scan yet: open the auction house and click Scan (or /mco scan).")
        else
            list.note:SetText(label and (shown .. "Whole auction house, " .. label .. ", at least 5 listed")
                or (last and string.format("One full scan so far (%s, %s auctions). Scan again another day and the biggest moves show here, or Sort: Show all lists everything now.", when(last.t), commas(last.n or 0)))
                or "No full scan yet: open the auction house and click Scan (or /mco scan). Two scans on different days show the moves.")
        end
        for i = (mktPage - 1) * MARKET_PAGE + 1, math.min(#ms, mktPage * MARKET_PAGE) do
            local m = ms[i]
            n = n + 1
            local r = rows[n] or makeRow(n)
            local key = "mover:" .. m.id
            local bits = {}
            if ns.isTracked(m.id) then table.insert(bits, color(GOLD_HEX, "tracked")) end
            if m.oq then table.insert(bits, string.format("listed %d > %d", m.oq, m.q))
            else table.insert(bits, string.format("%d listed", m.q)) end
            if m.new then table.insert(bits, grey("not in the scan before")) end
            if m.sold > 0 then
                table.insert(bits, m.unsure and grey(m.sold .. " fewer: sold or ran out") or color("ff40d060", "at least " .. m.sold .. " sold"))
            end
            if mode == "gold" then table.insert(bits, ns.money(m.now * m.q) .. " on sale") end
            fillRow(r, key, C_Item.GetItemIconByID(m.id), itemName(m.id, m.name),
                nameColor({ kind = "item", id = m.id }),
                m.was and (ns.money(m.was) .. " > " .. ns.money(m.now) .. "  " .. changeText(m.was, m.now)) or ns.money(m.now),
                table.concat(bits, "  ·  "), m.id)
            place(r)
        end
    else
        local ss = trackedItems()
        list.note:SetText(#ss == 0 and "Nothing tracked yet. Pick an item in Market or Professions and press Track on the right, and it shows here." or "")
        for i = 1, math.min(#ss, 400) do
            local key, s = ss[i].key, ss[i].s
            n = n + 1
            local r = rows[n] or makeRow(n)
            fillRow(r, key, iconOf(s.kind, s.id), displayName(s), nameColor(s), valueText(s), subLine(s),
                s.kind == "item" and s.id or nil)
            place(r)
        end
    end
    for i = n + 1, #rows do rows[i]:Hide() end
    list.child:SetHeight(math.max(-y, 10))
end

-- ---------------------------------------------------------------- the details

-- ---------------------------------------------------------------- what an item is used in

-- One section per profession that uses the item, yours first: a header that opens and closes (which
-- are open is kept in DB.usesOpen; yours start open), and under it each recipe with how many it takes,
-- the skill it's learned and goes grey at, what the craft sells for, and whether it's used at 60.
-- Clicking a recipe opens it in the Professions tab.
local useHeads, useLines = {}, {}
local gearLines = {} -- the Gear tab's items in a slot's details, each with the game's tooltip (drawGearRows)

local function openRecipe(pid, idx)
    tab = "prof"
    if ns.myProfessions and ns.myProfessions()[pid] then selProf = pid end
    selectedKey = "recipe:" .. pid .. ":" .. idx
    refresh()
end

local function useHead(i)
    local h = useHeads[i]
    if h then return h end
    h = CreateFrame("Button", nil, detail.inner, "BackdropTemplate")
    backdrop(h, { 0.1, 0.1, 0.1, 1 }, { 0.3, 0.3, 0.3, 0.6 })
    h:SetSize(BODY_W, 22)
    h.sign = h:CreateTexture(nil, "ARTWORK")
    h.sign:SetSize(14, 14)
    h.sign:SetPoint("LEFT", 4, 0)
    h.icon = h:CreateTexture(nil, "ARTWORK")
    h.icon:SetSize(16, 16)
    h.icon:SetPoint("LEFT", h.sign, "RIGHT", 4, 0)
    h.icon:SetTexCoord(0.07, 0.93, 0.07, 0.93)
    h.label = text(h, "GameFontNormalSmall")
    h.label:SetPoint("LEFT", h.icon, "RIGHT", 6, 0)
    h.value = text(h, "GameFontHighlightSmall", 0.6, 0.6, 0.6)
    h.value:SetPoint("RIGHT", -6, 0)
    h:SetScript("OnClick", function(self)
        ns.DB.usesOpen = ns.DB.usesOpen or {}
        ns.DB.usesOpen[self.pid] = not self.open
        refresh()
    end)
    useHeads[i] = h
    return h
end

local function useLine(i)
    local b = useLines[i]
    if b then return b end
    b = CreateFrame("Button", nil, detail.inner)
    b:SetWidth(BODY_W)
    b.fs = text(b, "GameFontHighlightSmall", 0.9, 0.9, 0.9)
    b.fs:SetPoint("TOPLEFT", 24, -2)
    b.fs:SetWidth(BODY_W - 28)
    b.fs:SetSpacing(1)
    local hl = b:CreateTexture(nil, "HIGHLIGHT")
    hl:SetAllPoints()
    hl:SetColorTexture(1, 1, 1, 0.06)
    b:SetScript("OnClick", function(self) if self.pid then openRecipe(self.pid, self.idx) end end)
    useLines[i] = b
    return b
end

-- One recipe under a section: its name in your skill colour, then the facts in grey.
local function useText(u, mine)
    local r = u.r
    local hex, _, word = "ffffffff", nil, nil
    if mine then hex, _, word = skillColor(r, mine.rank) end
    local name = r[7] > 0 and itemName(r[7]) or r[2]
    local first = color(hex, name) .. grey("  ·  takes " .. u.n)
    local facts = { string.format("learn at %d, grey at %d", r[3], r[5]) }
    if r[11] == 1 then table.insert(facts, 1, color(GOLD_HEX, "used at 60") .. "|cff9a9a9a") end
    if mine then
        table.insert(facts, r[3] > mine.rank and ("you need " .. r[3]) or (word == "grey" and "no points for you" or (word .. " for you")))
    end
    if r[7] > 0 then
        local p, usual = ns.latestPrice(r[7]), usualPrice(r[7])
        if p or usual then table.insert(facts, "sells " .. sellsText(p, usual) .. ((r.yield or 1) > 1 and (" (makes " .. r.yield .. ")") or "") .. (p and p.q and (", " .. p.q .. " listed") or "")) end
    else
        table.insert(facts, "an enchant")
    end
    return first .. "\n" .. grey(table.concat(facts, "  ·  "))
end

-- A quest that asks for the item (Data.lua ns.quests, from Wowhead): whether you can take it (your
-- faction and class), its name in the game's level colour, then level, where, and who it's for.
local SIDE = { [1] = "Alliance", [2] = "Horde" }
local function questFacts(qid)
    local q = ns.quests and ns.quests[qid]
    if not q then return nil end
    local name, level, req, side, mask, where = q[1], q[2], q[3], q[4], q[5], q[6]
    local classes, mine = {}, false
    local _, _, myClass = UnitClass("player")
    if mask and mask > 0 then
        for cid = 1, 13 do
            if bit.band(mask, 2 ^ (cid - 1)) ~= 0 then
                if cid == myClass then mine = true end
                local info = C_CreatureInfo and C_CreatureInfo.GetClassInfo(cid)
                if info then table.insert(classes, info.className) end
            end
        end
    end
    local forClass = not (mask and mask > 0) or mine or #classes > 3
    local forSide = not SIDE[side] or SIDE[side] == UnitFactionGroup("player")
    return { qid = qid, name = name, level = level, req = req, where = where, ok = forClass and forSide,
        side = SIDE[side], classes = (#classes > 0 and #classes <= 3) and classes or nil }
end

local function questText(f)
    local hex = "ff808080"
    if f.ok then
        local c = GetQuestDifficultyColor and GetQuestDifficultyColor(f.level)
        hex = c and string.format("ff%02x%02x%02x", c.r * 255, c.g * 255, c.b * 255) or "ffffffff"
    end
    local facts = { string.format("level %d%s", f.level, f.req > 0 and (", from " .. f.req) or "") }
    if f.where ~= "" then table.insert(facts, f.where) end
    if f.side then table.insert(facts, f.side .. " only") end
    if f.classes then table.insert(facts, table.concat(f.classes, ", ") .. " only") end
    return color(hex, f.name) .. "\n" .. grey(table.concat(facts, "  ·  "))
end

-- Lays the sections out from y down inside the details; returns the y below them.
local function drawUses(id, label, y)
    local nh, nl = 0, 0
    if id and id > 0 then
        local by, order = {}, {}
        for _, u in ipairs(USES[id] or {}) do
            if not by[u.pid] then by[u.pid] = {}; table.insert(order, u.pid) end
            table.insert(by[u.pid], u)
        end
        local mine = ns.myProfessions and ns.myProfessions() or {}
        table.sort(order, function(a, b)
            if (mine[a] ~= nil) ~= (mine[b] ~= nil) then return mine[a] ~= nil end
            if #by[a] ~= #by[b] then return #by[a] > #by[b] end
            return (ns.PROF_NAMES[a] or "") < (ns.PROF_NAMES[b] or "")
        end)
        local total = #(USES[id] or {})
        -- the quests that ask for it, ones you can take first, then by level
        local quests = {}
        for _, qid in ipairs(ns.questUses and ns.questUses[id] or {}) do
            local f = questFacts(qid)
            if f then table.insert(quests, f) end
        end
        table.sort(quests, function(a, b)
            if a.ok ~= b.ok then return a.ok end
            if a.level ~= b.level then return a.level < b.level end
            return a.name < b.name
        end)
        if #quests > 0 then
            -- after your own professions, before the rest
            local at = 1
            while order[at] and mine[order[at]] do at = at + 1 end
            table.insert(order, at, "quests")
        end
        local bits = {}
        if total > 0 then table.insert(bits, string.format("%d recipe%s, %d profession%s", total, total == 1 and "" or "s",
            #order - (#quests > 0 and 1 or 0), #order - (#quests > 0 and 1 or 0) == 1 and "" or "s")) end
        if #quests > 0 then table.insert(bits, #quests .. " quest" .. (#quests == 1 and "" or "s")) end
        detail.usesTitle:ClearAllPoints()
        detail.usesTitle:SetPoint("TOPLEFT", 0, y)
        detail.usesTitle:SetText(color(GOLD_HEX, label or "Used in") .. "  "
            .. grey(#bits == 0 and "no Forever recipe or quest takes it" or table.concat(bits, ", ")))
        detail.usesTitle:SetWidth(BODY_W)
        detail.usesTitle:Show()
        y = y - detail.usesTitle:GetStringHeight() - 6
        for _, pid in ipairs(order) do
            local isQuests = pid == "quests"
            local my = not isQuests and mine[pid]
            local open = ns.DB.usesOpen and ns.DB.usesOpen[pid]
            if open == nil then open = isQuests or my ~= nil end
            nh = nh + 1
            local h = useHead(nh)
            h.pid, h.open = pid, open
            h.sign:SetTexture(open and "Interface\\Buttons\\UI-MinusButton-Up" or "Interface\\Buttons\\UI-PlusButton-Up")
            if isQuests then
                local yours = 0
                for _, f in ipairs(quests) do if f.ok then yours = yours + 1 end end
                h.icon:SetTexture("Interface\\GossipFrame\\AvailableQuestIcon")
                h.label:SetText(color(GOLD_HEX, "Quests") .. grey(yours < #quests and ("  " .. yours .. " you can take") or ""))
                h.value:SetText(#quests .. " quest" .. (#quests == 1 and "" or "s"))
            else
                h.icon:SetTexture(PROF_ICONS[pid] or "Interface\\Icons\\INV_Misc_QuestionMark")
                h.label:SetText(color(GOLD_HEX, ns.PROF_NAMES[pid] or "?") .. (my and grey("  yours, " .. my.rank) or ""))
                h.value:SetText(#by[pid] .. " recipe" .. (#by[pid] == 1 and "" or "s"))
            end
            h:ClearAllPoints()
            h:SetPoint("TOPLEFT", 0, y)
            h:Show()
            y = y - 24
            if open then
                for _, u in ipairs(isQuests and quests or by[pid]) do
                    nl = nl + 1
                    local b = useLine(nl)
                    if isQuests then
                        b.pid, b.idx = nil, nil -- nothing to open: a quest isn't in the window
                        b.fs:SetText(questText(u))
                    else
                        b.pid, b.idx = u.pid, u.idx
                        b.fs:SetText(useText(u, my))
                    end
                    b:SetHeight(b.fs:GetStringHeight() + 6)
                    b:ClearAllPoints()
                    b:SetPoint("TOPLEFT", 0, y)
                    b:Show()
                    y = y - b:GetHeight()
                end
                y = y - 4
            end
        end
        y = y - 8
    else
        detail.usesTitle:Hide()
    end
    for i = nh + 1, #useHeads do useHeads[i]:Hide() end
    for i = nl + 1, #useLines do useLines[i]:Hide() end
    return y
end

-- usesOf: an item id to show the "Used in" sections for (label overrides their heading).
local drawGearRows
local function setDetail(icon, title, titleHex, lines, history, canWhy, why, usesOf, usesLabel, gear)
    detail.icon:SetTexture(icon or "Interface\\Icons\\INV_Misc_QuestionMark")
    detail.title:SetText(color(titleHex or "ffffffff", title or ""))
    detail.facts:SetText(table.concat(lines or {}, "\n"))
    -- the body starts under the title, however many lines it took (a long title drew over the body's
    -- first lines, 15 Nov)
    local top = 12 + math.max(44, detail.title:GetStringHeight() + 8) + 10
    detail.body:ClearAllPoints()
    detail.body:SetPoint("TOPLEFT", 12, -top)
    detail.body:SetPoint("BOTTOMRIGHT", -30, 100)
    local y = -(detail.facts:GetStringHeight() + 14)
    y = drawUses(usesOf, usesLabel, y)
    y = drawGearRows(gear, y)
    detail.histTitle:ClearAllPoints()
    detail.histTitle:SetPoint("TOPLEFT", 0, y)
    detail.histTitle:SetShown(history and #history > 0)
    if history and #history > 0 then y = y - 18 end
    for i = 1, 12 do
        local fs = histLines[i]
        if not fs then
            fs = text(detail.inner, "GameFontHighlightSmall", 0.8, 0.8, 0.8)
            fs:SetWidth(BODY_W)
            histLines[i] = fs
        end
        local h = history and history[i]
        if h then
            fs:ClearAllPoints()
            fs:SetPoint("TOPLEFT", 0, y)
            fs:SetText(h)
            fs:Show()
            y = y - fs:GetStringHeight() - 3
        else
            fs:Hide()
        end
    end
    detail.inner:SetHeight(math.max(-y, 10))
    -- back to the top for something new; kept when the same thing redraws (a section opening)
    if detail.shown ~= selectedKey then detail.body:SetVerticalScroll(0) end
    detail.shown = selectedKey
    -- canWhy is now the item id whose note the box edits (15 Nov), or false for no box
    local noteId = type(canWhy) == "number" and canWhy > 0 and canWhy or nil
    if detail.noteId ~= noteId and detail.why:HasFocus() then detail.why:ClearFocus() end
    detail.noteId = noteId
    detail.whyLabel:SetShown(noteId ~= nil)
    detail.why:SetShown(noteId ~= nil)
    detail.save:SetShown(noteId ~= nil)
    if noteId and not detail.why:HasFocus() then detail.why:SetText(noteOf(noteId) or "") end
end

-- One item in a slot's details (27 Nov, Chriso: hovering only showed the first): its icon, two lines,
-- and the game's tooltip on hover, from the item's own link so a suffix version shows its stats.
-- Shift-click puts the link in chat.
local function gearLine(i)
    local b = gearLines[i]
    if b then return b end
    b = CreateFrame("Button", nil, detail.inner)
    b:SetWidth(BODY_W)
    b.icon = b:CreateTexture(nil, "ARTWORK")
    b.icon:SetSize(18, 18)
    b.icon:SetPoint("TOPLEFT", 2, -2)
    b.icon:SetTexCoord(0.07, 0.93, 0.07, 0.93)
    b.fs = text(b, "GameFontHighlightSmall", 0.9, 0.9, 0.9)
    b.fs:SetPoint("TOPLEFT", 24, -2)
    b.fs:SetWidth(BODY_W - 28)
    b.fs:SetSpacing(2)
    local hl = b:CreateTexture(nil, "HIGHLIGHT")
    hl:SetAllPoints()
    hl:SetColorTexture(1, 1, 1, 0.06)
    b:SetScript("OnEnter", function(self)
        GameTooltip:SetOwner(self, "ANCHOR_NONE")
        GameTooltip:SetPoint("TOPRIGHT", self, "TOPLEFT", -4, 0)
        local h = self.link and self.link:match("|H(item:[^|]+)|h")
        if h then GameTooltip:SetHyperlink(h) else GameTooltip:SetItemByID(self.itemID) end
        GameTooltip:Show()
    end)
    b:SetScript("OnLeave", function() GameTooltip:Hide() end)
    b:SetScript("OnClick", function(self)
        if not IsShiftKeyDown() then return end
        local link = self.link or select(2, C_Item.GetItemInfo(self.itemID))
        if link then ChatEdit_InsertLink(link) end
    end)
    gearLines[i] = b
    return b
end

-- gear = { list, mine, order }: up to 15 rows from y down; returns where the next thing goes.
drawGearRows = function(gear, y)
    local n = 0
    for i = 1, gear and math.min(#gear.list, 15) or 0 do
        local x = gear.list[i]
        n = n + 1
        local b = gearLine(n)
        b.itemID, b.link = x.id, x.link
        b.icon:SetTexture(x.icon or "Interface\\Icons\\INV_Misc_QuestionMark")
        local d = diffText(x.values, gear.mine, gear.order)
        b.fs:SetText(color(qualityHex(x.q), x.name) .. "  "
            .. (x.better and color("ff40d060", "better") or grey("not better"))
            .. grey("  ·  level " .. x.req .. "  ·  " .. ns.money(x.price) .. "  ·  " .. when(x.when)) .. "\n"
            .. ns.gearValuesText(x.values, gear.order) .. (d ~= "" and ("     " .. d) or ""))
        b:SetHeight(b.fs:GetStringHeight() + 6)
        b:ClearAllPoints()
        b:SetPoint("TOPLEFT", 0, y)
        b:Show()
        y = y - b:GetHeight() - 2
    end
    for i = n + 1, #gearLines do gearLines[i]:Hide() end
    return y
end

-- The Gear tab's details (27 Nov): a slot's items on the auction house against yours, or how it works.
local function drawGear()
    local G = ns.gearView()
    local order = G.order
    local slotName = selectedKey and selectedKey:match("^gear:(.+)$")
    local sl
    for _, x in ipairs(G.slots) do if x.name == slotName then sl = x end end
    local how = grey("How it ranks: gear must have your first stat. Gear with all your stats comes first, then gear "
        .. "missing one, and so on, keeping your higher stats. After that, the most of your first stat, then of your second.")
    if sl and #order > 0 then
        local mine = sl.mine
        local yours = ns.gearValuesText(mine.values, order)
        local lines = {
            "You wear: " .. (mine.empty and grey("nothing") or ((mine.name or "?") .. "  " .. grey(yours ~= "" and yours or "none of your stats"))),
            "",
        }
        if #sl.list == 0 then
            table.insert(lines, grey("Nothing for this slot on the auction house with your first stat that you can use at your level."))
        else
            local better = 0
            for _, x in ipairs(sl.list) do if x.better then better = better + 1 end end
            table.insert(lines, color(GOLD_HEX, "On the auction house, best first") .. grey("  ·  " .. (better == 0 and "none beat yours"
                or (better .. " beat" .. (better == 1 and "s" or "") .. " yours")) .. "  ·  hover one for its tooltip"))
        end
        table.insert(lines, 3, how)
        table.insert(lines, 4, "")
        setDetail((sl.list[1] and sl.list[1].icon) or "Interface\\Icons\\INV_Chest_Chain", slotName, GOLD_HEX, lines, nil, false,
            nil, nil, nil, { list = sl.list, mine = mine, order = order })
        return
    end
    local names = {}
    for _, k in ipairs(order) do names[#names + 1] = ns.GEAR_STAT_BY_KEY[k][2] end
    setDetail("Interface\\Icons\\INV_Chest_Chain", "Gear", GOLD_HEX, {
        #order > 0 and ("Your stats, most wanted first: " .. table.concat(names, ", ")) or "Add the stats you want from the list on the left.",
        "",
        grey("Put them in order with the arrows, most wanted at the top, and take one out with the x. One stat on its own works too."),
        "",
        how,
        "",
        grey("Each slot shows the best on the auction house that this character can use at its level, and what it adds or loses "
            .. "against what you wear. Click a slot to see the top 15. Hit and crit count as the % the tooltip shows."),
        "",
        grey("Prices are from your last scan, or everyone's after a /reload. The Gear Finder on the website looks further: vendors, crafting and every item in the game."),
    }, nil, false)
end

local function drawDetail()
    detail.b1:Hide(); detail.b2:Hide()
    detail.whyLabel:SetText(color(GOLD_HEX, "Notes") .. grey("  yours, on this item; shown on its tooltip too"))
    detail.save:SetText(GetTime() < (detail.savedUntil or 0) and "Saved" or "Save")
    if tab == "gear" then return drawGear() end
    if tab == "ledger" and selectedKey and selectedKey:match("^lsum:") then
        local which = selectedKey:match("^lsum:(.+)$")
        local since = which == "Today" and startOfToday() or which == "Last 7 days" and (time() - 7 * 86400) or 0
        local t = ledgerTotals(since)
        setDetail("Interface\\Icons\\INV_Misc_Coin_01", which, GOLD_HEX, {
            string.format("Made %d things, with reagents worth about %s when you made them", t.made, ns.money(t.value)),
            "Spent " .. ns.money(t.spent) .. " (auction house and vendors)",
            "Earned " .. ns.money(t.earned) .. " (auction sales after the cut, and vendor sales)",
            "",
            "Net: " .. signedMoney(t.earned - t.spent),
            "",
            grey("Auction sales count when you take the gold at the mailbox. Vendor sales show as one line each, since the game doesn't say which item the gold was for."),
        }, nil, false)
        return
    end
    if tab == "ledger" and selectedKey and selectedKey:match("^ledger:") then
        local _, by = ledgerItems()
        local x = by[selectedKey:match("^ledger:(.+)$")]
        if not x then selectedKey = nil return drawDetail() end
        local lines = {}
        if x.made > 0 then table.insert(lines, string.format("Made %d, reagents worth about %s (%s each)", x.made, ns.money(x.value), ns.money(x.value / x.made))) end
        if x.bought > 0 then table.insert(lines, string.format("Bought %d for %s (%s each)", x.bought, ns.money(x.spent), ns.money(x.spent / x.bought))) end
        if x.posted > 0 then table.insert(lines, string.format("Posted %d on the auction house, %d sold so far", x.posted, x.sold)) end
        if x.sold > 0 then table.insert(lines, string.format("Sold %d for %s after the cut (%s each)", x.sold, ns.money(x.earned), ns.money(x.earned / x.sold))) end
        if x.made > 0 and x.sold > 0 and x.value > 0 then
            local each = x.earned / x.sold - x.value / x.made
            table.insert(lines, "")
            table.insert(lines, (each >= 0 and color("ff40d060", "About " .. ns.money(each) .. " profit on each one sold"))
                or color("ffe05050", "About " .. ns.money(-each) .. " lost on each one sold"))
        end
        local hist = {}
        for i = #x.entries, math.max(1, #x.entries - 11), -1 do
            local e = x.entries[i]
            table.insert(hist, string.format("%s  ·  %s %d%s", date("%d %b %H:%M", e.t), LEDGER_KIND[e.k] or e.k, e.q or 1,
                e.c ~= 0 and ("  ·  " .. signedMoney(e.c)) or (e.v and ("  ·  reagents " .. ns.money(e.v)) or "")))
        end
        setDetail((x.i and x.i > 0) and C_Item.GetItemIconByID(x.i) or "Interface\\Icons\\INV_Misc_Bag_10", x.name,
            (x.i and x.i > 0) and nameColor({ kind = "item", id = x.i }) or "ffffffff", lines, hist, (x.i and x.i > 0) and x.i or false, nil, x.i)
        if x.i and x.i > 0 then trackButtons(x.i) end
        return
    end
    if not selectedKey then
        local hint = tab == "prof" and { grey("Click a profession to see the recipes that give a point at your skill, cheapest per point first."), "",
                grey("Your other characters: what each one knows, as it was when you last played them. Log in on each crafter once, and open their professions, to fill it."), "",
                grey("Used at 60: the consumables and enchants every profession makes for max level, whatever your skill, most profit first."), "",
                grey("Every recipe, at the bottom: all of them, by profession and skill, with what each needs. Type in the search box to find one."), "",
                grey("A full auction house scan (Market tab, or /mco scan) prices every reagent at once.") }
            or tab == "movers" and { grey("The biggest price moves on the whole auction house between your last two full scans.") }
            or tab == "ledger" and { grey("What you made, bought and sold. Click a line for its details; click an item to see what each one cost and earned.") }
            or tab == "hold" and { grey("What you hold across your characters: bags, and the bank as of your last visit on each."), "",
                 grey("Paid is the average from the ledger, for what you bought or made since 10 Nov; the rest is said to be unknown, never guessed."), "",
                 grey("Worth is at the cheapest listing after the 5% cut. A large lot sold at once won't hold that price.") }
            or { grey("The items you track. Each keeps its cheapest price and how many are listed at every scan."), "",
                 grey("To add one, pick it in Market or Professions and press Track on the right."), "",
                 grey("Shift-click an item to link it in chat.") }
        if tab == "movers" then marketTimeOfDayLines(hint) end
        setDetail("Interface\\Icons\\INV_Misc_Spyglass_03", "Pick something on the left", GOLD_HEX, hint, nil, false)
        return
    end
    local profID = selectedKey:match("^prof:(%d+)$")
    local rpid, ridx = selectedKey:match("^recipe:(%d+):(%d+)$")
    if profID or rpid then
        local pid = tonumber(profID or rpid)
        local mine = ns.myProfessions and ns.myProfessions()[pid]
        local rank = mine and mine.rank or 0
        if profID then
            local now = ns.recipes and ns.recipes[pid] and recipesFor(pid, rank) or nil
            local lines = { grey("Profession"), "", string.format("Skill %d of %s", rank, mine and mine.max or "?"), "" }
            if not now and pid == 182 and herbalismLines(rank, lines) then
                -- Herbalism: the herbs by skill, in place of recipes
            elseif not now then
                table.insert(lines, "A gathering skill, so there are no recipes to list. Track what you gather from Market to see its price at every scan.")
            else
                table.insert(lines, #now .. " recipes give a point at your skill. They're listed cheapest per point first, from the prices you've seen.")
                table.insert(lines, "")
                table.insert(lines, "The switch at the top of the list also sorts by Most profit: everything you can make, points or not, by what one craft earns.")
                table.insert(lines, "")
                table.insert(lines, grey("Orange always gives a point, yellow usually, green sometimes. Reagents are priced at the auction house's cheapest listing now, or the vendor's for vials, thread and spices; what you make at its cheapest listing now too, so each margin is what crafting and selling it right now would make. Its usual price this week shows beside it when the two are 10% or more apart."))
            end
            setDetail(PROF_ICONS[pid], mine and mine.name or "?", GOLD_HEX, lines, nil, false)
            return
        end
        local r = ns.recipes and ns.recipes[pid] and ns.recipes[pid][tonumber(ridx)]
        if not r then selectedKey = nil return drawDetail() end
        local hex, chance, word = skillColor(r, rank)
        local cost, missing, made = recipeCost(r, pid, rank)
        local lines = {
            grey((ns.PROF_NAMES[pid] or "Recipe") .. ", " .. (mine and (word .. " at your " .. rank) or "not one of your professions")),
            "",
            not mine and string.format("Learned at %s %d", ns.PROF_NAMES[pid] or "skill", r[3])
                or chance >= 1 and "Gives a point every time" or chance > 0 and string.format("Gives a point about %d%% of the time", math.floor(chance * 100 + 0.5)) or "Gives no more points",
            string.format("Turns yellow at %d, green at %d, grey at %d", r[4], math.floor((r[4] + r[5]) / 2), r[5]),
            "",
        }
        -- which of your characters can make it (1 Dec), with their skill as last seen on them
        local who, me = {}, ns.charName and ns.charName()
        if knownRecipe(r[1]) == true then who[me or "you"] = true end
        for _, name in ipairs(knownBy(r[1]) or {}) do who[name] = true end
        local names = {}
        for name in pairs(who) do
            local c = ns.DB.chars and ns.DB.chars[name]
            local p = c and c.profs and c.profs[pid]
            table.insert(names, (name == me and "you" or name) .. (p and name ~= me and (" (" .. (p.rank or 0) .. ")") or ""))
        end
        table.sort(names)
        if #names > 0 then
            table.insert(lines, color("ff40d060", "Known by " .. table.concat(names, ", ")))
            table.insert(lines, "")
        end
        local _, sourceLines, point = sourceOf(r, mine and mine.name or ns.PROF_NAMES[pid])
        for _, l in ipairs(sourceLines) do table.insert(lines, l) end
        table.insert(lines, "")
        for i = 1, #r[8], 2 do
            local id, cnt = r[8][i], r[8][i + 1]
            local p, src, t = unitPrice(id)
            local have = C_Item.GetItemCount(id, true) or 0
            local priceText = p and (ns.money(p) .. " each (" .. (src == "vendor" and "vendor" or ("auction, " .. when(t))) .. ")") or grey("no price yet")
            if made[id] then
                priceText = color("ff40d060", "make it yourself: " .. ns.money(made[id]) .. " each") .. grey(p and ("  (buying: " .. ns.money(p) .. ")") or "")
            end
            table.insert(lines, string.format("%d x %s  ·  %s%s", cnt, itemName(id), priceText, have > 0 and ("  ·  you have " .. have) or ""))
        end
        table.insert(lines, "")
        table.insert(lines, "Cost to make: " .. ns.money(cost) .. (missing > 0 and grey("  (" .. missing .. " reagent price" .. (missing == 1 and "" or "s") .. " unknown)") or ""))
        if missing == 0 and chance > 0 then table.insert(lines, color(GOLD_HEX, "About " .. ns.money(cost / chance) .. " per skill point")) end
        if r[7] > 0 then
            local net, p, usual = sellValue(r)
            local made = (r.yield or 1) > 1 and (r.yield .. " ") or ""
            table.insert(lines, "Makes " .. made .. itemName(r[7]) .. (net and string.format("; each sells %s (%s listed)", sellsText(p, usual), p and p.q or "?") or ", with no auction price yet"))
            if net and missing == 0 then
                local profit = net - cost
                table.insert(lines, profit > 0
                    and color("ff40d060", "Each craft sold earns about " .. ns.money(profit) .. " after the 5% cut")
                    or ("Each craft sold loses about " .. ns.money(-profit) .. " after the 5% cut"))
            end
            local trend = listingTrend(r[7])
            if trend then table.insert(lines, "Between your last two scans: " .. trend) end
            if net and missing == 0 and chance > 0 then
                local per = (cost - net) / chance
                table.insert(lines, per <= 0
                    and color("ff40d060", "Sold after the 5% cut, each point earns about " .. ns.money(-per))
                    or ("Sold after the 5% cut, each point costs about " .. ns.money(per)))
                if p and p.q and p.q > 200 then table.insert(lines, grey("Lots are listed already, so it may sell slowly or for less.")) end
            end
        end
        setDetail((r[7] > 0 and C_Item.GetItemIconByID(r[7])) or C_Spell.GetSpellTexture(r[1]), r[2], hex, lines, nil, r[7] > 0 and r[7] or false, nil,
            r[7], r[7] > 0 and (itemName(r[7]) .. " is used in") or nil)
        if point then
            button(detail.b1, "Show on map", function()
                ns.showPins({ q = r[2], pins = { point } })
                ns.openMapFor({ pins = { point } })
            end)
        end
        if r[7] > 0 then
            button(detail.b2, ns.isTracked(r[7]) and "Stop tracking it" or "Track what it makes", function() ns.toggleTrack(r[7]) end)
        end
        return
    end
    if selectedKey:match("^soon:") then selectedKey = nil return drawDetail() end
    if selectedKey == "holdsum" then
        local _, sum = holdings()
        local lines = {
            sum.worth > 0 and ("Worth about " .. ns.money(sum.worth) .. " at the cheapest listings, after the 5% cut") or grey("No prices yet: a full scan prices everything at once."),
            sum.paid > 0 and ("Paid " .. ns.money(sum.paid) .. " for the units with a known cost") or grey("No costs known yet: they come from what you buy and make from now on."),
            (sum.worth > 0 and sum.paid > 0) and ("Difference: " .. signedMoney(sum.worth - sum.paid) .. grey("  (worth less paid, over the units with a known cost)")) or "",
            "",
        }
        local names = {}
        for char in pairs(ns.DB.holdings or {}) do table.insert(names, char) end
        table.sort(names)
        for _, char in ipairs(names) do
            local h = ns.DB.holdings[char]
            local nb, nk, nm = 0, 0, 0
            for _, c in pairs(h.bags or {}) do nb = nb + c end
            for _, c in pairs(h.bank or {}) do nk = nk + c end
            for _, c in pairs(h.mail or {}) do nm = nm + c end
            local gold = (h.gold or 0) + (h.mailGold or 0)
            table.insert(lines, string.format("%s  ·  %s  ·  %d in bags%s%s", char, ns.money(gold), nb,
                h.bankAt and string.format(", %d in the bank (%s)", nk, when(h.bankAt)) or ", bank not seen yet",
                h.mailAt and string.format(", %d in the mail (%s)", nm, when(h.mailAt))
                    or (nm > 0 and string.format(", %d sent by mail", nm) or ", mailbox not seen yet")))
            if (h.mailMore or 0) > 0 then
                table.insert(lines, grey(string.format("  %d more mails wait behind the 50 the mailbox shows: take some and open it again to count them", h.mailMore)))
            end
        end
        table.insert(lines, "")
        table.insert(lines, grey(string.format("Counted: bags, bank and mailbox on every character you've logged in with this addon. Anything with a price counts; without one, from %d up or bought or made since the ledger began. Bags update as they change, the bank and mailbox when you open them, and mail to your own characters as you send it. Worth is the cheapest listing after the 5%% cut.", HOLD_MIN)))
        setDetail("Interface\\Icons\\INV_Misc_Coin_02", "Everything you hold", GOLD_HEX, lines, nil, false)
        return
    end
    local holdID = selectedKey:match("^hold:(%d+)$")
    if holdID then
        local id = tonumber(holdID)
        local hs = holdings()
        local x
        for _, h in ipairs(hs) do if h.id == id then x = h break end end
        if not x then selectedKey = nil return drawDetail() end
        local lines = { grey("Holding"), "", string.format("Held: %d", x.n) }
        for char, c in pairs(x.by) do
            local h = ns.DB.holdings[char]
            table.insert(lines, grey(string.format("  %s: %d in bags%s%s", char, c.bags,
                c.bank > 0 and string.format(", %d in the bank (as of %s)", c.bank, when(h and h.bankAt)) or "",
                c.mail > 0 and string.format(", %d in the mail%s", c.mail, h and h.mailAt and (" (as of " .. when(h.mailAt) .. ")") or "") or "")))
        end
        table.insert(lines, "")
        if x.avg then
            table.insert(lines, "Paid: about " .. ns.money(x.avg) .. " each" .. (x.known < x.n
                and string.format(", known for %d of the %d (the rest were here before the ledger, or made with a reagent unpriced)", x.known, x.n) or ""))
        else
            table.insert(lines, grey("Paid: unknown. These were here before the ledger began, or came another way."))
        end
        if x.now then
            table.insert(lines, "Cheapest listing: " .. ns.money(x.now) .. (x.listed and ("  (" .. commas(x.listed) .. " listed, " .. when(x.at) .. ")") or ""))
            if x.avg then table.insert(lines, "Since you paid: " .. changeText(x.avg, x.now)) end
            table.insert(lines, "Worth about " .. ns.money(x.worth) .. " at the cheapest listing after the 5% cut")
            if x.paid and x.known == x.n then table.insert(lines, "Difference: " .. signedMoney(x.worth - x.paid)) end
        else
            table.insert(lines, grey("No price yet: open it in the auction house, or scan."))
        end
        teachesLines(id, lines)
        herbLines(id, lines)
        listingLines(id, lines)
        timeOfDayLines(id, lines)
        historyLines(id, lines)
        setDetail(C_Item.GetItemIconByID(id), itemName(id), nameColor({ kind = "item", id = id }), lines, nil, id, nil, id)
        trackButtons(id)
        return
    end
    local moverID = selectedKey:match("^mover:(%d+)$")
    if moverID then
        local id = tonumber(moverID)
        local v = ns.DB.lastScan and ns.DB.lastScan.prices[id]
        local o = ns.scanPrice(ns.DB.prevScan, id)
        local s = ns.DB.subjects["item:" .. id]
        local lines = {}
        if v then table.insert(lines, "Now: " .. ns.money(v[1]) .. "  (" .. v[2] .. " listed)") end
        if o then table.insert(lines, "Before: " .. ns.money(o[1]) .. "  (" .. o[2] .. " listed)") end
        if v and o then table.insert(lines, "Change: " .. changeText(o[1], v[1])) end
        local trade = tradeLine(id)
        if trade then table.insert(lines, (trade:gsub("^%l", string.upper))) end
        teachesLines(id, lines)
        herbLines(id, lines)
        listingLines(id, lines)
        timeOfDayLines(id, lines)
        historyLines(id, lines)
        if s and (s.looks or 0) > 0 then
            table.insert(lines, "")
            table.insert(lines, color(GOLD_HEX, "You looked at this " .. s.looks .. " times, last " .. when(s.last) .. "."))
        end
        setDetail(C_Item.GetItemIconByID(id), itemName(id, v and v[3]),
            nameColor({ kind = "item", id = id }), lines, nil, id, nil, id)
        trackButtons(id)
        return
    end
    local s = ns.DB.subjects[selectedKey]
    if not s then selectedKey = nil return drawDetail() end
    local e = s.events[#s.events] or {}
    local since = s.kind == "item" and ns.DB.tracked and ns.DB.tracked[s.id]
    local lines = { grey(s.kind == "item" and (since and "Tracked item" or "Item") or s.kind:gsub("^%l", string.upper)), "" }
    if since then table.insert(lines, "Tracking since " .. date("%d %b %H:%M", since)) end
    if (s.looks or 0) > 0 then
        table.insert(lines, "First looked: " .. date("%d %b %H:%M", s.first))
        table.insert(lines, "Last looked: " .. when(s.last))
        table.insert(lines, string.format("Looked %d time%s, %d seconds in all", s.looks, s.looks == 1 and "" or "s", math.floor(s.secs + 0.5)))
    end
    if s.kind == "item" then
        local first, cur = priceTrail(s)
        table.insert(lines, "")
        if first then table.insert(lines, "Price when you first looked: " .. ns.money(first.p) .. "  (" .. ns.shortDate(first.t) .. ")") end
        if cur then
            table.insert(lines, "Latest price: " .. ns.money(cur.min) .. (cur.q and ("  (" .. cur.q .. " listed, " .. when(cur.t) .. ")") or ""))
        else
            table.insert(lines, grey("No price yet: open it in the auction house."))
        end
        if first and cur then table.insert(lines, "Change: " .. changeText(first.p, cur.min)) end
        local have = C_Item.GetItemCount(s.id, true)
        if have and have > 0 then table.insert(lines, "You have " .. have) end
        local trade = tradeLine(s.id)
        if trade then table.insert(lines, (trade:gsub("^%l", string.upper))) end
        teachesLines(s.id, lines)
        herbLines(s.id, lines)
        listingLines(s.id, lines)
        timeOfDayLines(s.id, lines)
        historyLines(s.id, lines)
    elseif s.kind == "talent" then
        table.insert(lines, "")
        table.insert(lines, s.takenAt and color("ff40d060", "Taken " .. ns.shortDate(s.takenAt))
            or (s.hadIt and "You had it when you looked" or "Not taken"))
    end
    table.insert(lines, "")
    table.insert(lines, color(GOLD_HEX, "Probably: ") .. (e.g or "?"))
    if s.notes and #s.notes > 0 then
        table.insert(lines, "")
        for i = #s.notes, math.max(1, #s.notes - 2), -1 do table.insert(lines, color(GOLD_HEX, s.notes[i].text)) end
    end
    local hist = {}
    for i = #s.events, math.max(1, #s.events - 11), -1 do
        local ev = s.events[i]
        local bits = { date("%d %b %H:%M", ev.t), ev.ctx or "?" }
        if ev.s and ev.s > 0 then table.insert(bits, ev.s .. "s") end
        if ev.p then table.insert(bits, ns.money(ev.p)) end
        if ev.n and ev.n > 0 then table.insert(bits, "had " .. ev.n) end
        if ev.why then table.insert(bits, color(GOLD_HEX, "you: " .. ev.why)) end
        table.insert(hist, table.concat(bits, "  ·  "))
    end
    setDetail(iconOf(s.kind, s.id), displayName(s), nameColor(s), lines, hist, s.kind == "item" and s.id or false, nil, s.kind == "item" and s.id or nil)
    if s.kind == "item" then trackButtons(s.id) end
end

redraw = function()
    if not (frame and frame:IsShown() and ns.DB) then return end
    local c = counts()
    for _, b in ipairs(frame.tabs) do
        local label = b.def.label .. (c[b.def.key] and ("  " .. c[b.def.key]) or "")
        b.label:SetText(b.def.key == tab and color(GOLD_HEX, label) or label)
        b:SetBackdropBorderColor(GOLD[1], GOLD[2], GOLD[3], b.def.key == tab and 0.9 or 0.15)
    end
    -- Each part draws on its own: an error in one is said in chat once (file and line, to pass on)
    -- and the rest still draws, instead of a blank panel (2026-11-12).
    for _, part in ipairs({ { "the list", drawList }, { "the details", drawDetail } }) do
        local ok, err = pcall(part[2])
        if not ok then
            err = tostring(err)
            ns.shownErrors = ns.shownErrors or {}
            if not ns.shownErrors[err] then
                ns.shownErrors[err] = true
                if ns.say then ns.say("the window couldn't draw " .. part[1] .. ": " .. err) end
            end
        end
    end
    -- the footer: a scan in progress, else when the last one was
    local last = ns.DB.lastScan
    local pool = ns.pool
    -- with shared prices loaded, the footer says whose scans they are instead of the 15-minute rule
    local tail = (pool and pool.t) and string.format(" Shared prices: %d player%s, newest %s.",
        pool.players or 0, (pool.players or 0) == 1 and "" or "s", when(pool.t)) or " The server allows one every 15 minutes."
    frame.foot:SetText(ns.scanStatus and color(GOLD_HEX, "Scanning: " .. ns.scanStatus)
        or last and string.format("Last full scan %s: %s auctions, %s items." .. tail,
            when(last.t), commas(last.n or 0), commas(last.items or (function() local c = 0 for _ in pairs(last.prices or {}) do c = c + 1 end return c end)()))
        or (pool and pool.t) and ("No full scan of yours yet." .. tail)
        or "No full scan yet. With the auction house open, Scan reads every listing at once.")
    if frame.scanBtn then
        frame.scanBtn:SetEnabled(not ns.scanStatus)
        frame.scanBtn:SetText(ns.scanStatus and "Scanning..." or "Scan auction house")
    end
end

-- Every event asks for a redraw (a look, a price, a scan tick, a ledger line), and a redraw walks
-- the open tab's data. Asked-for redraws are gathered into one a few frames later (14 Nov), and none
-- happens while the window is hidden; opening it draws at once (OnShow).
local redrawQueued = false
refresh = function()
    if redrawQueued or not (frame and frame:IsShown() and ns.DB) then return end
    redrawQueued = true
    C_Timer.After(0.05, function()
        redrawQueued = false
        redraw()
    end)
end

-- ---------------------------------------------------------------- building the window

-- Everything whose width follows the window's: called at creation and whenever it is resized.
local function layout()
    local w = frame:GetWidth()
    LIST_W = math.floor(w * LIST_SHARE)
    BODY_W = w - LIST_W - 76
    list:SetWidth(LIST_W - sideW())
    list.child:SetWidth(rowW())
    list.note:SetWidth(LIST_W)
    frame.mktBar:SetWidth(LIST_W)
    for _, r in ipairs(rows) do r:SetWidth(rowW()) end
    detail:ClearAllPoints()
    detail:SetPoint("TOPLEFT", frame, "TOPLEFT", 12 + LIST_W + 10, -72)
    detail:SetPoint("BOTTOMRIGHT", -12, FOOT_H)
    detail.inner:SetWidth(BODY_W)
    detail.facts:SetWidth(BODY_W)
    detail.usesTitle:SetWidth(BODY_W)
    for _, h in ipairs(useHeads) do h:SetWidth(BODY_W) end
    for _, b in ipairs(useLines) do b:SetWidth(BODY_W); b.fs:SetWidth(BODY_W - 28) end
    for _, fs in ipairs(histLines) do fs:SetWidth(BODY_W) end
    for _, b in ipairs(gearLines) do b:SetWidth(BODY_W); b.fs:SetWidth(BODY_W - 28) end
end

-- The tabs' working memory (27 Nov). The Market keeps a row for every scanned item, twice (its movers
-- and "Show all"), plus the scan before last unpacked; the Gear tab what the game said of every item it
-- ranked. Kept all session, that was most of the 47 MB the game reported for the addon with its saved
-- data at about 27. Now only the open tab keeps its own, and closing the window drops them all; coming
-- back builds them again. `keep` is the tab whose lists stay.
local function forgetTabs(keep)
    if keep ~= "movers" then
        moversCache, allCache, catCache = nil, nil, {}
        if ns.forgetPrevScan then ns.forgetPrevScan() end
    end
    if keep ~= "gear" and ns.gearForget then ns.gearForget() end
end

local function saveWindow()
    ns.DB.win = { w = frame:GetWidth(), h = frame:GetHeight(), left = frame:GetLeft(), bottom = frame:GetBottom(), tab = tab }
end

local function makeWindow()
    frame = CreateFrame("Frame", "MindCollectorObserverFrame", UIParent, "BackdropTemplate")
    -- the saved size and place, kept on the screen: a bad save (the first resize doubled the window
    -- and pushed it off the left edge, 15 Nov) must not come back at the next reload
    local win = ns.DB.win
    local sw, sh = UIParent:GetWidth(), UIParent:GetHeight()
    local w = math.min(math.max(win and win.w or W, MIN_W), sw - 20)
    local h = math.min(math.max(win and win.h or H, MIN_H), sh - 20)
    frame:SetSize(w, h)
    if win and win.left and win.bottom then
        local left = math.max(0, math.min(win.left, sw - w))
        local bottom = math.max(0, math.min(win.bottom, sh - h))
        frame:SetPoint("TOPLEFT", UIParent, "BOTTOMLEFT", left, bottom + h)
    else
        frame:SetPoint("CENTER")
    end
    if win and win.tab then for _, def in ipairs(TABS) do if def.key == win.tab then tab = win.tab end end end
    backdrop(frame, { 0.03, 0.03, 0.03, 0.97 }, { GOLD[1], GOLD[2], GOLD[3], 0.8 })
    frame:SetMovable(true)
    frame:SetResizable(true)
    if frame.SetResizeBounds then frame:SetResizeBounds(MIN_W, MIN_H) elseif frame.SetMinResize then frame:SetMinResize(MIN_W, MIN_H) end
    frame:EnableMouse(true)
    frame:RegisterForDrag("LeftButton")
    frame:SetScript("OnDragStart", frame.StartMoving)
    frame:SetScript("OnDragStop", function(self) self:StopMovingOrSizing(); saveWindow() end)
    frame:SetFrameStrata("HIGH")
    frame:SetClampedToScreen(true)
    table.insert(UISpecialFrames, "MindCollectorObserverFrame")

    -- the resize grip, bottom right; the layout follows the drag, the lists redraw when it ends
    local grip = CreateFrame("Button", nil, frame)
    grip:SetSize(16, 16)
    grip:SetPoint("BOTTOMRIGHT", -3, 3)
    grip:SetNormalTexture("Interface\\ChatFrame\\UI-ChatIM-SizeGrabber-Up")
    grip:SetHighlightTexture("Interface\\ChatFrame\\UI-ChatIM-SizeGrabber-Highlight")
    grip:SetPushedTexture("Interface\\ChatFrame\\UI-ChatIM-SizeGrabber-Down")
    grip:SetScript("OnMouseDown", function()
        -- Sizing keeps the frame's anchor still. Anchored at its centre (how it opens the first time)
        -- the window grew both ways at once, twice the drag, off the left of the screen (15 Nov). So
        -- the top-left corner is made the anchor first, and the size is capped at the screen.
        local left, top = frame:GetLeft(), frame:GetTop()
        frame:ClearAllPoints()
        frame:SetPoint("TOPLEFT", UIParent, "BOTTOMLEFT", left, top)
        local maxW, maxH = UIParent:GetWidth() - left - 4, top - 4
        if frame.SetResizeBounds then frame:SetResizeBounds(MIN_W, MIN_H, math.max(MIN_W, maxW), math.max(MIN_H, maxH))
        elseif frame.SetMaxResize then frame:SetMaxResize(math.max(MIN_W, maxW), math.max(MIN_H, maxH)) end
        frame:StartSizing("BOTTOMRIGHT")
    end)
    grip:SetScript("OnMouseUp", function() frame:StopMovingOrSizing(); saveWindow(); layout(); redraw() end)
    frame:SetScript("OnSizeChanged", function() if list and detail then layout() end end)

    local title = text(frame, "GameFontNormalLarge")
    title:SetPoint("TOPLEFT", 14, -12)
    title:SetText(color(GOLD_HEX, "MindCollector") .. " Auction House")
    -- The X hides the window itself (22 Nov). The template's own click goes through HideUIPanel, which
    -- does nothing for an addon in combat (Forever's UIParentPanelManager.lua, CheckProtectedFunctionsAllowed),
    -- so Cbags' X did nothing. Hiding our own frame is allowed in combat; Escape already did this.
    local close = CreateFrame("Button", nil, frame, "UIPanelCloseButton")
    close:SetPoint("TOPRIGHT", -2, -2)
    close:SetScript("OnClick", function() frame:Hide() end)

    -- tabs
    frame.tabs = {}
    local x = 12
    for _, def in ipairs(TABS) do
        local b = CreateFrame("Button", nil, frame, "BackdropTemplate")
        backdrop(b, { 0.08, 0.08, 0.08, 1 })
        b.def = def
        b.label = text(b, "GameFontHighlight")
        b.label:SetPoint("CENTER")
        b:SetHeight(24)
        b:SetPoint("TOPLEFT", x, -40)
        b:SetScript("OnClick", function()
            tab = def.key
            forgetTabs(tab)
            selectedKey = nil
            list.scroll:SetVerticalScroll(0)
            saveWindow()
            refresh()
        end)
        b.label:SetText(def.label .. "  000")
        b:SetWidth(b.label:GetStringWidth() + 22)
        x = x + b:GetWidth() + 6
        table.insert(frame.tabs, b)
    end

    -- search
    search = CreateFrame("EditBox", nil, frame, "BackdropTemplate")
    backdrop(search, { 0.08, 0.08, 0.08, 1 }, { 0.4, 0.4, 0.4, 0.6 })
    search:SetSize(170, 24)
    search:SetPoint("TOPRIGHT", -14, -40)
    search:SetFontObject(ChatFontNormal)
    search:SetTextInsets(8, 8, 0, 0)
    search:SetAutoFocus(false)
    search.hint = text(search, "GameFontHighlightSmall", 0.5, 0.5, 0.5)
    search.hint:SetPoint("LEFT", 8, 0)
    search.hint:SetText("Search")
    search:SetScript("OnTextChanged", function(self)
        query = self:GetText():lower()
        mktPage = 1
        self.hint:SetShown(query == "")
        refresh()
    end)
    -- Escape clears the search first, then leaves it
    search:SetScript("OnEscapePressed", function(self) if self:GetText() ~= "" then self:SetText("") else self:ClearFocus() end end)
    search:SetScript("OnEnterPressed", function(self) self:ClearFocus() end)

    -- list
    list = CreateFrame("Frame", nil, frame, "BackdropTemplate")
    backdrop(list, { 0.02, 0.02, 0.02, 1 }, { 0.25, 0.25, 0.25, 0.6 })
    list:SetPoint("TOPLEFT", 12, -72)
    list:SetPoint("BOTTOMLEFT", 12, FOOT_H)
    list:SetWidth(LIST_W)
    list.scroll = CreateFrame("ScrollFrame", nil, list, "UIPanelScrollFrameTemplate")
    list.scroll:SetPoint("TOPLEFT", 4, -4)
    list.scroll:SetPoint("BOTTOMRIGHT", -26, 4)
    list.child = CreateFrame("Frame", nil, list.scroll)
    list.child:SetSize(LIST_W - 30, 10)
    list.scroll:SetScrollChild(list.child)
    -- the note has its own line between the list and the buttons: it used to hang 16px under the list
    -- and the Scan button ran through it (Chriso's screenshots, 15 Nov)
    list.note = text(frame, "GameFontHighlightSmall", 0.6, 0.6, 0.6)
    list.note:SetPoint("BOTTOMLEFT", frame, "BOTTOMLEFT", 18, 44)
    list.note:SetWordWrap(false)
    frame.mktBar = CreateFrame("Frame", nil, frame)
    frame.mktBar:SetPoint("TOPLEFT", 12, -72)
    frame.mktBar:SetSize(LIST_W, 24)
    frame.mktBar.chips = {}
    frame.mktBar:Hide()
    list.note:SetWidth(LIST_W)
    -- the Gear tab's stat column (drawGearSide), shown on that tab only
    local side = CreateFrame("Frame", nil, frame, "BackdropTemplate")
    backdrop(side, { 0.02, 0.02, 0.02, 1 }, { 0.25, 0.25, 0.25, 0.6 })
    side:SetPoint("TOPLEFT", 12, -72)
    side:SetPoint("BOTTOMLEFT", 12, FOOT_H)
    side:SetWidth(SIDE_W)
    side.title = text(side, "GameFontNormal")
    side.title:SetPoint("TOPLEFT", 10, -9)
    side.title:SetText(color(GOLD_HEX, "Your stats, in order"))
    side.none = text(side, "GameFontHighlightSmall", 0.6, 0.6, 0.6)
    side.none:SetText("None yet: add one below.")
    side.addTitle = text(side, "GameFontNormalSmall")
    side.addTitle:SetText(color(GOLD_HEX, "Add a stat"))
    side.rows = {}
    side:Hide()
    frame.gearSide = side

    -- details
    detail = CreateFrame("Frame", nil, frame, "BackdropTemplate")
    backdrop(detail, { 0.06, 0.06, 0.06, 1 }, { 0.25, 0.25, 0.25, 0.6 })
    detail:SetPoint("TOPLEFT", frame, "TOPLEFT", 12 + LIST_W + 10, -72)
    detail:SetPoint("BOTTOMRIGHT", -12, FOOT_H)
    detail.icon = detail:CreateTexture(nil, "ARTWORK")
    detail.icon:SetSize(44, 44)
    detail.icon:SetPoint("TOPLEFT", 12, -12)
    detail.icon:SetTexCoord(0.07, 0.93, 0.07, 0.93)
    detail.title = text(detail, "GameFontNormalLarge")
    detail.title:SetPoint("TOPLEFT", detail.icon, "TOPRIGHT", 10, -4)
    detail.title:SetPoint("RIGHT", -10, 0)
    detail.title:SetWordWrap(true)
    detail.title:SetMaxLines(3) -- a long title: three lines, the body under them (setDetail)
    detail.body = CreateFrame("ScrollFrame", nil, detail, "UIPanelScrollFrameTemplate")
    detail.body:SetPoint("TOPLEFT", 12, -66)
    detail.body:SetPoint("BOTTOMRIGHT", -30, 100) -- clear of the buttons and the why box
    detail.inner = CreateFrame("Frame", nil, detail.body)
    detail.inner:SetSize(BODY_W, 10)
    detail.body:SetScrollChild(detail.inner)
    detail.facts = text(detail.inner, "GameFontHighlightSmall", 0.9, 0.9, 0.9)
    detail.facts:SetPoint("TOPLEFT", 0, 0)
    detail.facts:SetWidth(BODY_W)
    detail.facts:SetSpacing(2)
    detail.usesTitle = text(detail.inner, "GameFontNormal")
    detail.histTitle = text(detail.inner, "GameFontNormal")
    detail.histTitle:SetText(color(GOLD_HEX, "Each look"))
    detail.whyLabel = text(detail, "GameFontNormal")
    detail.whyLabel:SetPoint("BOTTOMLEFT", 12, 40)
    detail.whyLabel:SetText(color(GOLD_HEX, "Notes"))
    detail.why = CreateFrame("EditBox", nil, detail, "BackdropTemplate")
    backdrop(detail.why, { 0.1, 0.1, 0.1, 1 }, { 0.4, 0.4, 0.4, 0.6 })
    detail.why:SetPoint("BOTTOMLEFT", 12, 10)
    detail.why:SetPoint("BOTTOMRIGHT", -80, 10)
    detail.why:SetHeight(24)
    detail.why:SetFontObject(ChatFontNormal)
    detail.why:SetTextInsets(8, 8, 0, 0)
    detail.why:SetAutoFocus(false)
    detail.why:SetMaxLetters(250)
    local function saveWhy()
        -- A note on the item (15 Nov). The "why were you looking" box wrote onto your last look at the
        -- item, and an item tracked from Market and never hovered has none, so Save did nothing.
        local id = detail.noteId
        if not id then return end
        local v = detail.why:GetText():gsub("^%s+", ""):gsub("%s+$", "")
        ns.DB.notes = ns.DB.notes or {}
        ns.DB.notes[id] = v ~= "" and { text = v, t = time() } or nil
        detail.why:ClearFocus()
        detail.savedUntil = GetTime() + 1.5
        C_Timer.After(1.6, refresh)
        refresh()
    end
    detail.why:SetScript("OnEnterPressed", saveWhy)
    detail.why:SetScript("OnEscapePressed", function(self) self:ClearFocus() end)
    detail.save = CreateFrame("Button", nil, detail, "UIPanelButtonTemplate")
    detail.save:SetSize(62, 24)
    detail.save:SetPoint("BOTTOMRIGHT", -10, 10)
    detail.save:SetText("Save")
    detail.save:SetScript("OnClick", saveWhy)

    detail.b1 = CreateFrame("Button", nil, detail, "UIPanelButtonTemplate")
    detail.b1:SetSize(110, 24)
    detail.b1:SetPoint("BOTTOMLEFT", 12, 70)
    detail.b1:Hide()
    detail.b2 = CreateFrame("Button", nil, detail, "UIPanelButtonTemplate")
    detail.b2:SetSize(110, 24)
    detail.b2:SetPoint("LEFT", detail.b1, "RIGHT", 8, 0)
    detail.b2:Hide()

    -- footer
    local scanBtn = CreateFrame("Button", nil, frame, "UIPanelButtonTemplate")
    scanBtn:SetSize(150, 24)
    scanBtn:SetPoint("BOTTOMLEFT", 12, 12)
    scanBtn:SetText("Scan auction house")
    scanBtn:SetScript("OnClick", function() ns.scan() end)
    frame.scanBtn = scanBtn
    -- Reload (14 Nov): WoW writes the addon's data only at a reload, so scans and questions reach the
    -- app then, and answers and everyone's prices load then. A button, since /reload was easy to forget.
    local reloadBtn = CreateFrame("Button", nil, frame, "UIPanelButtonTemplate")
    reloadBtn:SetSize(70, 24)
    reloadBtn:SetPoint("LEFT", scanBtn, "RIGHT", 6, 0)
    reloadBtn:SetText("Reload")
    reloadBtn:SetScript("OnClick", function() ReloadUI() end)
    reloadBtn:SetScript("OnEnter", function(self)
        GameTooltip:SetOwner(self, "ANCHOR_TOP")
        GameTooltip:SetText("Reload the UI")
        GameTooltip:AddLine("WoW saves this addon's data only at a reload: your scans and questions reach the MindCollector app then, and its answers and everyone's prices load.", 1, 1, 1, true)
        GameTooltip:Show()
    end)
    reloadBtn:SetScript("OnLeave", function() GameTooltip:Hide() end)
    local foot = text(frame, "GameFontHighlightSmall", 0.55, 0.55, 0.55)
    foot:SetPoint("LEFT", reloadBtn, "RIGHT", 12, 0)
    foot:SetPoint("RIGHT", frame, "RIGHT", -14, 0)
    foot:SetText("A look is a tooltip held for " .. (ns.DB and ns.DB.minDwell or 2.5) ..
        "s or an item opened in the auction house. The reasons are guesses; tell it the real one and it keeps both.")
    frame.foot = foot

    layout() -- the saved size may not be the default
    frame:SetScript("OnShow", redraw)
    frame:SetScript("OnHide", function() forgetTabs(nil) end)
end

function ns.toggle()
    if not ns.DB then return end
    if not frame then makeWindow() end
    frame:SetShown(not frame:IsShown())
end

ns.refresh = refresh

-- Tooltips the window itself shows are not looks.
function ns.owns(f)
    while f do
        if f == frame or f == ns.minimapButton then return true end
        f = f.GetParent and f:GetParent()
    end
    return false
end

-- ---------------------------------------------------------------- prices on every item tooltip (15 Nov)
-- Chriso: "when you hover an item it tells you what it last sold at in the AH". A scan sees listings,
-- not sales, so the tooltip gives the nearest things: the cheapest listing at the last scan and how
-- many were listed, the usual price over your scans and where the price sits against it, and
-- what you last sold it for yourself. Three lines at most; /mco tip turns it off.

local function tooltipLines(id)
    local out = {}
    local note = noteOf(id)
    if note then table.insert(out, color(GOLD_HEX, "Note: ") .. note) end
    local p = ns.latestPrice(id)
    if p then
        local bits = { (p.src == "pool" and "cheapest listed (all players) " or "cheapest listed ") .. ns.money(p.min) }
        if p.q then table.insert(bits, commas(p.q) .. " listed") end
        table.insert(bits, when(p.t))
        table.insert(out, color(GOLD_HEX, "AH  ") .. table.concat(bits, "  ·  "))
    end
    local usual, n, from = usualPrice(id)
    if usual then
        local bits = {}
        if usual then
            local vs = p and p.min and (p.min - usual) / usual
            local against = vs and math.abs(vs) >= 0.05 and string.format(", now %.0f%% %s", math.abs(vs) * 100, vs > 0 and "over" or "under") or ""
            table.insert(bits, from == "pool" and string.format("usual %s over %d readings this week%s", ns.money(usual), n, against)
                or string.format("usual %s over %d scans this week%s", ns.money(usual), n, against))
        end
        table.insert(out, grey(table.concat(bits, "  ·  ")))
    end
    local trade = tradeLine(id)
    if trade then table.insert(out, grey((trade:gsub("^%l", string.upper)))) end
    local herb = herbLine(id)
    if herb then table.insert(out, color(GOLD_HEX, "Grows  ") .. herb) end
    -- a recipe: what its reagents cost now, and what the craft earns
    local pid, r = recipeTaughtBy(id)
    if pid then
        table.insert(out, color(GOLD_HEX, "Teaches ") .. r[2])
        local from = recipeFrom(id)
        if from then table.insert(out, grey((from:gsub("^%l", string.upper)))) end
        for _, l in ipairs(recipeCostLines(pid, r, true)) do table.insert(out, l) end
    else
        local made = madeByText(id)
        if made then table.insert(out, grey(made)) end
    end
    return out
end

local function onItemTooltip(tooltip, data)
    if not ns.DB or ns.DB.tipOff then return end
    if tooltip ~= GameTooltip and tooltip ~= ItemRefTooltip then return end
    if not data or data.type ~= Enum.TooltipDataType.Item or not data.id then return end
    local lines = tooltipLines(data.id)
    for _, l in ipairs(lines) do tooltip:AddLine(l, 0.9, 0.9, 0.9, true) end -- wrapped: a note can be long
    if #lines > 0 then tooltip:Show() end
end
if TooltipDataProcessor and TooltipDataProcessor.AddTooltipPostCall and Enum and Enum.TooltipDataType then
    TooltipDataProcessor.AddTooltipPostCall(Enum.TooltipDataType.Item, onItemTooltip)
end

-- ---------------------------------------------------------------- minimap button

function ns.makeMinimapButton()
    if ns.minimapButton or not Minimap then return end
    local b = CreateFrame("Button", "MindCollectorObserverMinimapButton", Minimap)
    b:SetSize(31, 31)
    b:SetFrameStrata("MEDIUM")
    b:SetFrameLevel(8)
    local icon = b:CreateTexture(nil, "BACKGROUND")
    icon:SetTexture("Interface\\Icons\\INV_Misc_Spyglass_03")
    icon:SetSize(20, 20)
    icon:SetPoint("CENTER", 0, 1)
    local border = b:CreateTexture(nil, "OVERLAY")
    border:SetTexture("Interface\\Minimap\\MiniMap-TrackingBorder")
    border:SetSize(53, 53)
    border:SetPoint("TOPLEFT")
    b:SetHighlightTexture("Interface\\Minimap\\UI-Minimap-ZoomButton-Highlight")

    local function place()
        local a = math.rad(ns.DB.minimapAngle or 210)
        local r = (Minimap:GetWidth() / 2) + 5
        b:ClearAllPoints()
        b:SetPoint("CENTER", Minimap, "CENTER", math.cos(a) * r, math.sin(a) * r)
    end
    place()
    b:RegisterForDrag("LeftButton")
    b:SetScript("OnDragStart", function(self)
        self:SetScript("OnUpdate", function()
            local mx, my = Minimap:GetCenter()
            local cx, cy = GetCursorPosition()
            local s = Minimap:GetEffectiveScale()
            ns.DB.minimapAngle = math.deg(math.atan2(cy / s - my, cx / s - mx))
            place()
        end)
    end)
    b:SetScript("OnDragStop", function(self) self:SetScript("OnUpdate", nil) end)
    b:SetScript("OnClick", function() ns.toggle() end)
    b:SetScript("OnEnter", function(self)
        GameTooltip:SetOwner(self, "ANCHOR_LEFT")
        GameTooltip:SetText("MindCollector Auction House")
        GameTooltip:AddLine("Click to open. Drag to move.", 1, 1, 1)
        GameTooltip:Show()
    end)
    b:SetScript("OnLeave", function() GameTooltip:Hide() end)
    ns.minimapButton = b
end
