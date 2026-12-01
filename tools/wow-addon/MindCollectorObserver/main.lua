-- MindCollector Auction House, formerly Observer (WoW: Forever, interface 16001).
--
-- Remembers what you look at for a while: any tooltip held up for DB.minDwell seconds (items, spells,
-- talents, currencies, quests, players), and any item you open in the auction house. For each look it
-- stores where you were, the auction price it last saw, how many you had, and a guess at why you
-- were looking, built from your professions and the Forever recipe data in Data.lua. When it later
-- sees a new price for something you looked at, or you take a talent you were reading, it tells you
-- what changed since.
--
-- Prices come only from what the auction house shows you (browse lists, item pages) and from a full
-- scan you start with /mco scan while the auction house is open. Nothing is searched behind your back.
--
-- /mco            the window
-- /mco scan       full auction house scan (auction house open; the server allows one every 15 min)
-- /mco why <text> say why you looked at the last thing; the guess stays, your answer is kept beside it
-- /mco min <sec>  how long a tooltip must stay up to count as a look (default 2.5)
-- /mco items      ask the game for every weapon and armour piece, for the website's gear page (Gear.lua)

local _, ns = ...
local DB
local PREFIX = "|cffd4af37MindCollector|r "
local DAY = 86400

local PROF_NAMES = { [164] = "Blacksmithing", [165] = "Leatherworking", [171] = "Alchemy", [185] = "Cooking",
    [197] = "Tailoring", [202] = "Engineering", [333] = "Enchanting", [129] = "First Aid" }
-- Forever's per-profession child skill lines, in case GetProfessionInfo returns those
local CHILD_SKILL = { [2937] = 171, [2938] = 164, [2939] = 185, [2940] = 333, [2941] = 202, [2942] = 129,
    [2945] = 165, [2948] = 197 }

local function say(msg) DEFAULT_CHAT_FRAME:AddMessage(PREFIX .. msg) end

local function money(c)
    if not c then return "?" end
    c = math.floor(c + 0.5)
    local g, s, cp = math.floor(c / 10000), math.floor(c / 100) % 100, c % 100
    if g > 0 then return string.format("%dg %ds", g, s) end
    if s > 0 then return string.format("%ds %dc", s, cp) end
    return cp .. "c"
end

local function dayOf(t) return date("%Y-%m-%d", t) end
local function shortDate(t) return date("%d %b", t) end

local function initDB()
    MindCollectorObserverDB = MindCollectorObserverDB or {}
    DB = MindCollectorObserverDB
    ns.DB = DB
    -- prices pooled from every player who shares their scans, written by the app (Market.lua)
    ns.pool = type(MindCollectorObserverMarket) == "table" and MindCollectorObserverMarket or nil
    DB.version = 1
    DB.minDwell = DB.minDwell or 2.5
    DB.minChange = DB.minChange or 0.10
    DB.subjects = DB.subjects or {}   -- ["item:2840"] = {kind, id, name, first, last, looks, secs, events = {...}, notes = {...}}
    DB.prices = DB.prices or {}       -- [itemID] = { {d = "2026-11-09", t, min, q, src}, ... } for things you looked at
    DB.lastScan = DB.lastScan or nil  -- {t, n, prices = {[itemID] = {min, q}}}
    DB.prevScan = DB.prevScan or nil
    DB.told = DB.told or {}           -- [subjectKey] = time we last reported a change
    -- /ask was removed on 2026-11-27 (Chriso: the built-in features cover it); its questions go too.
    DB.asks = nil
    -- The Gear tab's first try took stats with weights typed in a box; they're picked in order now (DB.gearOrder).
    DB.gearStats = nil
    -- 0.6.39 gave every suffix version on the auction house the key "1" (Gear.lua's bonusKey), so
    -- those prices and the name and stats kept for them were one version's, or a mix: drop them.
    for key in pairs(DB.variants or {}) do
        if key:match(":%d$") then DB.variants[key] = nil end
    end
    local scans = { DB.lastScan or false, DB.prevScan or false }
    for _, e in pairs(DB.otherScans or {}) do scans[#scans + 1] = e end
    for _, sc in ipairs(scans) do
        for _, a in pairs(sc and sc.prices or {}) do
            if type(a) == "table" and type(a.v) == "table" then
                for key in pairs(a.v) do
                    if key:match("^%d$") then a.v[key] = nil end
                end
                if next(a.v) == nil then a.v = nil end
            end
        end
    end
    for _, a in pairs(DB.lastScan and DB.lastScan.prices or {}) do
        if type(a) == "table" and type(a.v) == "table" then a.v = ns.packVariants(a.v) end
    end
    -- The scan before last and the goblin house's, packed into strings from 27 Nov (ns.packScan): the
    -- ones saved as tables before are packed here.
    if DB.prevScan and DB.prevScan.prices then
        local ok, packed = pcall(ns.packScan, DB.prevScan)
        if ok then DB.prevScan = packed end
    end
    for house, e in pairs(DB.otherScans or {}) do
        if e.prices then
            local ok, packed = pcall(ns.packScan, e)
            if ok then DB.otherScans[house] = packed end
        end
    end
    -- The item sweep (/mco items, Gear.lua) once the app has sent it (27 Nov): the website keeps every
    -- item, so only the counts stay. The list took 7.7 MB of game memory and nothing here reads it
    -- again. The app says what it sent in Market.lua, as "build:when the sweep finished".
    local s = DB.items
    if s and s.done and s.got and ns.pool and ns.pool.itemsSent == (s.build .. ":" .. s.done) then
        local got, gone = 0, 0
        for _ in pairs(s.got) do got = got + 1 end
        for _ in pairs(s.gone or {}) do gone = gone + 1 end
        s.got, s.gone, s.none, s.gotN, s.goneN = nil, nil, nil, got, gone
    end
    -- Only items are kept since 2026-11-10: players, spells, talents and the rest were noise.
    for key, s in pairs(DB.subjects) do
        if s.kind ~= "item" then DB.subjects[key] = nil end
    end
end

-- ---------------------------------------------------------------- your professions

local function myProfessions()
    local out = {}
    local list = { GetProfessions() }
    for i = 1, select("#", GetProfessions()) do
        local idx = list[i]
        if idx then
            local name, _, rank, maxRank, _, _, skillLine = GetProfessionInfo(idx)
            if skillLine then
                local id = CHILD_SKILL[skillLine] or skillLine
                out[id] = { name = name or PROF_NAMES[id], rank = rank or 0, max = maxRank }
            end
        end
    end
    return out
end

-- ---------------------------------------------------------------- what each character can make (1 Dec)
-- Chriso: "track what recipes we know on each character so that when we are on bank alts we can see what
-- our mains are able to craft". DB.chars[name] = {profs = {[pid] = {name, rank, max}}, known = {[pid] =
-- "spell,spell,..."}, at}: one string of recipe spell ids per profession, a few hundred bytes. Checked
-- against Data.lua's recipes for this character's professions at login, when a skill changes, when a
-- recipe is learned and when a profession window opens: a few hundred lookups, nothing on a timer.
-- Which call says "learned" without the profession window open isn't known for Forever, so a recipe
-- counts when either says so, and a check only adds: a recipe isn't unlearned, and a check made before
-- the game has the profession's data can't wipe what an earlier one found. A profession dropped goes.
local function charName() return UnitName("player") or "?" end

local function recipeLearned(spell)
    local ok, known = pcall(C_SpellBook.IsSpellKnown, spell)
    if ok and known then return true end
    if IsPlayerSpell then
        ok, known = pcall(IsPlayerSpell, spell)
        if ok and known then return true end
    end
    if C_TradeSkillUI and C_TradeSkillUI.GetRecipeInfo then
        local ok2, info = pcall(C_TradeSkillUI.GetRecipeInfo, spell)
        if ok2 and info and info.learned then return true end
    end
    return false
end

-- this character's known recipe spells as a set, from the saved strings (ui.lua reads others' the same way)
local function knownSet(packed)
    local set = {}
    for id in (packed or ""):gmatch("%d+") do set[tonumber(id)] = true end
    return set
end
ns.knownSet = knownSet

local function saveCharacter()
    if not DB then return end
    DB.chars = DB.chars or {}
    local me = charName()
    local c = DB.chars[me] or {}
    local profs, known = {}, {}
    for pid, p in pairs(myProfessions()) do
        profs[pid] = { name = p.name, rank = p.rank, max = p.max }
        local set = knownSet(c.known and c.known[pid])
        for _, r in ipairs(ns.recipes and ns.recipes[pid] or {}) do
            if not set[r[1]] and recipeLearned(r[1]) then set[r[1]] = true end
        end
        local ids = {}
        for id in pairs(set) do ids[#ids + 1] = id end
        table.sort(ids)
        known[pid] = table.concat(ids, ",")
    end
    c.profs, c.known, c.at = profs, known, time()
    c.class = select(2, UnitClass("player"))
    DB.chars[me] = c
    ns.charsChanged = (ns.charsChanged or 0) + 1
end
ns.charName = charName

-- one check at a time, a moment after the last thing that asked (skill-ups come in runs)
local charQueued
local function queueCharacter(delay)
    if charQueued then return end
    charQueued = true
    C_Timer.After(delay or 2, function()
        charQueued = false
        saveCharacter()
        if ns.refresh then ns.refresh() end
    end)
end

-- Your professions as they are now, kept for the Professions tab and the desktop app.
local function saveProfessions()
    if not DB then return end
    local out = {}
    for id, p in pairs(myProfessions()) do out[id] = { name = p.name, rank = p.rank, max = p.max } end
    DB.profs, DB.profsAt = out, time()
    queueCharacter()
    if ns.refresh then ns.refresh() end
end
ns.myProfessions = myProfessions

-- ---------------------------------------------------------------- prices

-- Prices seen this session for every item the auction house showed, looked at or not (not saved).
local seen = {}

-- The newest price we have from any source: your looked-at history, this session, or the last full scan.
local function latestPrice(itemID, maxAge)
    local best
    local h = DB.prices[itemID]
    if h and h[#h] then best = h[#h] end
    local s = seen[itemID]
    if s and (not best or s.t > best.t) then best = s end
    local sc = DB.lastScan and DB.lastScan.prices[itemID]
    if sc and (not best or DB.lastScan.t > best.t) then best = { t = DB.lastScan.t, min = sc[1], q = sc[2], src = "scan" } end
    -- everyone's scans, pooled by the app (Market.lua), when one is newer than anything of yours
    local pl = ns.pool and ns.pool.items and ns.pool.items[itemID]
    if pl and (not best or pl[1] > best.t) then best = { t = pl[1], min = pl[2], q = pl[3], src = "pool" } end
    if best and (not maxAge or time() - best.t <= maxAge) then return best end
    return nil
end

local function firstPriceSince(itemID, since)
    for _, p in ipairs(DB.prices[itemID] or {}) do
        if p.t >= since then return p end
    end
end

local checkChange -- defined below

local function notePrice(itemID, minPrice, qty, src, quiet)
    if not itemID or not minPrice or minPrice <= 0 then return end
    if src ~= "scan" then seen[itemID] = { t = time(), min = minPrice, q = qty, src = src } end
    if not DB.subjects["item:" .. itemID] and not (DB.tracked and DB.tracked[itemID]) then
        -- only keep a history for things you have looked at or track; the full scan keeps everything else
        return
    end
    -- A tracked item keeps every reading, not one a day: whether listings fall between two scans an
    -- hour apart is the thing worth seeing (2026-11-10, 59 then 76 listed got folded into one day).
    if DB.tracked and DB.tracked[itemID] then
        DB.track = DB.track or {}
        local t = DB.track[itemID] or {}
        DB.track[itemID] = t
        local prev = t[#t]
        if not (prev and time() - prev.t < 120 and prev.min == minPrice and prev.q == qty) then
            table.insert(t, { t = time(), min = minPrice, q = qty, src = src })
            if #t > 300 then table.remove(t, 1) end
        end
    end
    local h = DB.prices[itemID]
    if not h then h = {}; DB.prices[itemID] = h end
    local d, last = dayOf(time()), h[#h]
    if last and last.d == d then
        last.t, last.min, last.q, last.src = time(), minPrice, qty, src
    else
        table.insert(h, { d = d, t = time(), min = minPrice, q = qty, src = src })
        if #h > 120 then table.remove(h, 1) end
    end
    if not quiet then checkChange("item:" .. itemID) end
end

-- ---------------------------------------------------------------- the guess

local function itemGuess(id, ctx, ev)
    local profs = myProfessions()
    local rec = ns.recipeItems[id]
    if rec then
        local skill, need = rec[1], rec[2]
        local mine = profs[skill]
        local pname = PROF_NAMES[skill] or "a profession"
        if mine then
            if mine.rank >= need then
                return string.format("thinking of learning it (%s %d, it needs %d)", pname, mine.rank, need)
            end
            return string.format("a recipe for later (it needs %s %d, you have %d)", pname, need, mine.rank)
        end
        return "a recipe to resell (you don't have " .. pname .. ")"
    end
    local r = ns.reagents[id]
    if r then
        for skill, spans in pairs(r.p) do
            local mine = profs[skill]
            if mine then
                for _, sp in ipairs(spans) do
                    if mine.rank >= sp[1] - 10 and mine.rank < sp[2] then
                        return string.format("for levelling %s (you're %d)", mine.name or PROF_NAMES[skill], mine.rank)
                    end
                end
            end
        end
        for skill, spans in pairs(r.p) do
            local mine = profs[skill]
            if mine and mine.rank < spans[1][1] then
                return string.format("for %s later (it's used from %d, you're %d)", mine.name or PROF_NAMES[skill], spans[1][1], mine.rank)
            end
        end
    end
    if ctx == "profession" then return "planning a craft" end
    if (ctx == "auction" or ctx == "vendor") and ev.n and ev.n > 0 then
        return "maybe selling (you have " .. ev.n .. ")"
    end
    local _, _, _, equipLoc, _, classID = C_Item.GetItemInfoInstant(id)
    if equipLoc and equipLoc ~= "" and equipLoc ~= "INVTYPE_NON_EQUIP_IGNORE" then
        return "weighing it as gear"
    end
    if r and r.u then return "watching the price (used at 60 in " .. r.u[1] .. ")" end
    if r then return "watching the price of a crafting material" end
    if classID == 0 then return "stocking up on a consumable" end
    if ctx == "auction" then return "checking the price" end
    return "reading about it"
end

local function guess(c, ev)
    if c.kind == "item" then return itemGuess(c.id, c.ctx, ev) end
    if c.kind == "talent" then
        local x = c.extra or {}
        if (x.rank or 0) == 0 then return "weighing this talent (you don't have it)" end
        if x.max and x.rank < x.max then return "thinking about another point here" end
        return "re-reading a talent you have"
    end
    if c.kind == "spell" then return "checking what a spell does" end
    if c.kind == "player" then return "sizing up a player" end
    if c.kind == "object" and c.ctx == "world" then return "out gathering" end
    return "reading about it"
end

-- ---------------------------------------------------------------- recording a look

local function record(c, dwell)
    local t = time()
    local s = DB.subjects[c.key]
    if not s then
        s = { kind = c.kind, id = c.id, name = c.name, first = t, looks = 0, secs = 0, events = {} }
        DB.subjects[c.key] = s
        local p = c.kind == "item" and seen[c.id]
        if p then notePrice(c.id, p.min, p.q, p.src, true) end -- start its history with what the AH just showed
    end
    s.name = c.name or s.name
    if c.kind == "player" and c.extra then s.class, s.level = c.extra.class, c.extra.level end
    s.last = t
    s.secs = s.secs + dwell
    local last = s.events[#s.events]
    if last and t - last.t < 120 and last.ctx == c.ctx then
        last.s = last.s + math.floor(dwell + 0.5)  -- the same look, the mouse just came back
        DB.lastKey = c.key
        if ns.refresh then ns.refresh() end
        return
    end
    s.looks = s.looks + 1
    local ev = { t = t, s = math.floor(dwell + 0.5), ctx = c.ctx, ch = UnitName("player") }
    if c.kind == "item" then
        local p = latestPrice(c.id, 6 * 3600)
        if p then ev.p, ev.q = p.min, p.q end
        ev.n = C_Item.GetItemCount(c.id, true)
    elseif c.kind == "talent" and c.extra then
        ev.rank, ev.max = c.extra.rank, c.extra.max
        if (c.extra.rank or 0) > 0 then s.hadIt = true end
    end
    ev.g = guess(c, ev)
    table.insert(s.events, ev)
    if #s.events > 30 then table.remove(s.events, 1) end
    DB.lastKey = c.key
    if ns.refresh then ns.refresh() end
end

-- One subject per tooltip at a time; a look ends when the tooltip hides or shows something else.
local tracking = {}

local function finish(tooltip, at)
    local c = tracking[tooltip]
    if not c then return end
    tracking[tooltip] = nil
    local dwell = (at or GetTime()) - c.start
    if dwell >= DB.minDwell or c.force then record(c, dwell) end
end

-- Some frames hide and re-show the tooltip while you hover (bag buttons refreshing), so a hide only
-- ends the look if the same thing hasn't come back within 0.4 seconds.
local function hidden(tooltip)
    local c = tracking[tooltip]
    if not c then return end
    local at = GetTime()
    c.hiddenAt = at
    C_Timer.After(0.4, function()
        if tracking[tooltip] == c and c.hiddenAt == at then finish(tooltip, at) end
    end)
end

local function begin(tooltip, kind, id, name, ctx, extra, force)
    if not id then return end
    local key = kind .. ":" .. tostring(id)
    local c = tracking[tooltip]
    if c and c.key == key then c.hiddenAt = nil return end
    if c then finish(tooltip, c.hiddenAt) end
    tracking[tooltip] = { key = key, kind = kind, id = id, name = name, ctx = ctx, extra = extra, start = GetTime(), force = force }
end

-- Where the tooltip's owner sits: walk up its frames and match the ones we know.
local CONTEXTS = {
    { "^AuctionHouseFrame", "auction" }, { "^MerchantFrame", "vendor" }, { "^Professions", "profession" },
    { "^TradeSkill", "profession" }, { "TalentsFrame", "talents" }, { "SpellBook", "spellbook" },
    { "^PlayerSpellsFrame", "talents" }, { "^CharacterFrame", "character" }, { "^PaperDoll", "character" },
    { "^ContainerFrame", "bags" }, { "^BankFrame", "bank" }, { "^LootFrame", "loot" }, { "^Quest", "quests" },
    { "^WorldMapFrame", "map" }, { "Mail", "mail" }, { "^TradeFrame", "trade" }, { "ActionButton", "action bar" },
    { "^MultiBar", "action bar" }, { "^ChatFrame", "chat" },
}

local function contextOf(tooltip)
    if tooltip == ItemRefTooltip then return "chat link" end
    local f, depth = tooltip:GetOwner(), 0
    local dn
    if f and f.GetDebugName then
        local ok, name = pcall(f.GetDebugName, f)
        if ok and type(name) == "string" then dn = name end
    end
    -- Talents and the spellbook share PlayerSpellsFrame; their unnamed children only show in the debug path
    if dn and dn:find("TalentsFrame") then return "talents" end
    if dn and dn:find("SpellBook") then return "spellbook" end
    while f and depth < 15 do
        local n = f.GetName and f:GetName()
        if n then
            for _, m in ipairs(CONTEXTS) do
                if n:find(m[1]) then return m[2] end
            end
        end
        f = f.GetParent and f:GetParent()
        depth = depth + 1
    end
    if dn then
        for _, m in ipairs(CONTEXTS) do
            if dn:find((m[1]:gsub("^%^", ""))) then return m[2] end
        end
    end
    return "world"
end

local function onTooltip(tooltip, data)
    if tooltip ~= GameTooltip and tooltip ~= ItemRefTooltip then return end
    -- Items only, checked first (2026-11-12): this runs for every tooltip of every kind, and spell,
    -- buff and unit tooltips refresh constantly while hovered, so nothing else is worked out for them.
    if not data or data.type ~= Enum.TooltipDataType.Item then return end
    if ns.owns and ns.owns(tooltip:GetOwner()) then return end -- the addon's own window
    local T = Enum.TooltipDataType
    local ctx = contextOf(tooltip)
    local firstLine = data.lines and data.lines[1] and data.lines[1].leftText
    if data.type == T.Item then
        local id = data.id
        if not id then return end
        begin(tooltip, "item", id, C_Item.GetItemNameByID(id) or firstLine, ctx)
    end
    -- Since 2026-11-10 only items are recorded (Chriso: focus on items and professions).
end

local function onTalentTooltip(_, button)
    local spellID = button and button.GetSpellID and button:GetSpellID()
    if not spellID then return end
    local ok, info = pcall(function() return button.nodeInfo or (button.GetNodeInfo and button:GetNodeInfo()) end)
    info = ok and info or nil
    local extra = info and { rank = info.currentRank or info.ranksPurchased or 0, max = info.maxRanks } or nil
    begin(GameTooltip, "talent", spellID, C_Spell.GetSpellName(spellID), "talents", extra)
end

-- ---------------------------------------------------------------- telling you what changed

-- %.0f, not %d: a joke listing (9,999,999g against 11s) is a move of billions of percent, past WoW's %d
local function pctText(p)
    if p >= 0 then return string.format("|cff40d060up %.0f%%|r", p * 100) end
    return string.format("|cffe05050down %.0f%%|r", -p * 100)
end

-- The look this change is measured from: your most recent look at least a day old.
local function referenceLook(s, itemID)
    for i = #s.events, 1, -1 do
        local e = s.events[i]
        if time() - e.t >= DAY then
            local p = e.p
            if not p then
                local fp = firstPriceSince(itemID, e.t)
                if fp and fp.t - e.t <= 2 * DAY then p = fp.min end
            end
            if p then return e, p end
        end
    end
end

checkChange = function(key, quiet)
    local s = DB.subjects[key]
    if not s or s.kind ~= "item" then return end
    local e, then_ = referenceLook(s, s.id)
    local cur = latestPrice(s.id, 6 * 3600)
    if not e or not cur then return end
    local p = (cur.min - then_) / then_
    if math.abs(p) < DB.minChange then return end
    local told = DB.told[key]
    if told and dayOf(told) == dayOf(time()) then return end
    DB.told[key] = time()
    local days = math.max(1, math.floor((time() - e.t) / DAY + 0.5))
    local note = string.format("%s when you looked on %s, %s now: %s in %d day%s", money(then_), shortDate(e.t),
        money(cur.min), pctText(p), days, days == 1 and "" or "s")
    s.notes = s.notes or {}
    table.insert(s.notes, { t = time(), text = note })
    if #s.notes > 10 then table.remove(s.notes, 1) end
    if not quiet then
        say(string.format("%s: %s. You were probably %s.", s.name or ("item " .. s.id), note, e.why or e.g or "looking"))
    end
    return true
end

local function checkTalents(quiet)
    local found = 0
    for _, s in pairs(DB.subjects) do
        local ok, known = false, false
        if s.kind == "talent" and not s.hadIt and not s.takenAt then ok, known = pcall(C_SpellBook.IsSpellKnown, s.id) end
        if ok and known then
            s.takenAt = time()
            if dayOf(s.first) ~= dayOf(time()) then
                found = found + 1
                local note = string.format("taken on %s; you first read it on %s (%d look%s, %ds)", shortDate(time()),
                    shortDate(s.first), s.looks, s.looks == 1 and "" or "s", math.floor(s.secs + 0.5))
                s.notes = s.notes or {}
                table.insert(s.notes, { t = time(), text = note })
                if not quiet then say(string.format("%s: %s.", s.name or "a talent", note)) end
            end
        end
    end
    return found
end

-- ---------------------------------------------------------------- auction house

local ahOpenedItem -- the item page you opened, recorded as a look even without a tooltip

-- Which auction house is open (2026-11-12, Chriso): your faction's, or a goblin one in Booty Bay,
-- Gadgetzan or Everlook that belongs to neither and has its own listings. Its prices must not mix
-- with your faction's, here or in everyone's pooled prices. The auction API doesn't say, so: the
-- goblin towns, or an auctioneer of neither faction, mean the neutral house. Set when one opens.
-- That includes Auctioneer Quickcoin at the Azeroth Commerce Authority camp outside the Crossroads
-- (Three Corners for Alliance): Wowhead's guide calls his a neutral house linked to the others, a
-- player's sale mail came from the Blackwater (goblin) house, and his scan on 12 Nov held 16,567
-- auctions against the Horde house's 205,329. Checked after briefly treating him as Horde: he isn't.
local NEUTRAL_TOWNS = { ["Booty Bay"] = true, ["Gadgetzan"] = true, ["Everlook"] = true }
local ahHouse
local function houseFaction()
    if NEUTRAL_TOWNS[GetSubZoneText() or ""] or NEUTRAL_TOWNS[GetMinimapZoneText() or ""] then return "Neutral" end
    local f = UnitExists("npc") and UnitFactionGroup("npc") or nil
    if f == "Horde" or f == "Alliance" then return f end
    if UnitExists("npc") then return "Neutral" end
    return UnitFactionGroup("player")
end
local function atOwnHouse() return not ahHouse or ahHouse == UnitFactionGroup("player") end

local function onBrowse(results)
    if not atOwnHouse() then return end
    for _, r in ipairs(results or C_AuctionHouse.GetBrowseResults() or {}) do
        if r.itemKey then notePrice(r.itemKey.itemID, r.minPrice, r.totalQuantity, "browse") end
    end
end

local function openedItem(itemID)
    if ahOpenedItem ~= itemID then
        ahOpenedItem = itemID
        local c = { key = "item:" .. itemID, kind = "item", id = itemID, name = C_Item.GetItemNameByID(itemID), ctx = "auction" }
        record(c, 0)
    end
end

local function onCommodity(itemID)
    if not itemID then return end
    openedItem(itemID)
    local info = C_AuctionHouse.GetCommoditySearchResultInfo(itemID, 1)
    if info and atOwnHouse() then notePrice(itemID, info.unitPrice, C_AuctionHouse.GetCommoditySearchResultsQuantity(itemID), "item page") end
end

local function onItemSearch(itemKey)
    if not itemKey or not itemKey.itemID then return end
    openedItem(itemKey.itemID)
    local info = C_AuctionHouse.GetItemSearchResultInfo(itemKey, 1)
    if info and info.buyoutAmount and atOwnHouse() then
        notePrice(itemKey.itemID, info.buyoutAmount, C_AuctionHouse.GetItemSearchResultsQuantity(itemKey), "item page")
    end
end

local scanPending, scanTimer
local scanHouse -- the auction house the running scan reads

-- Where a full scan is, for the window's footer: nil when none is running.
local function scanStatus(text)
    ns.scanStatus = text
    if ns.refresh then ns.refresh() end
end

-- The four time-left bands (under 30m, 30m-2h, 2-12h, over 12h) as {shortest, longest} seconds, keyed
-- by the raw value a scan reads. The API's enum counts from 0; the old auction API counted from 1. A full
-- scan always holds some of the shortest and the longest, so a 0 or a 4 among the values settles which.
local bands
local function bandTimes()
    local base = bands[0] and 0 or (bands[4] and 1 or 0)
    local fallback = { { 0, 1800 }, { 1800, 7200 }, { 7200, 43200 }, { 43200, 172800 } }
    local E = Enum and Enum.AuctionHouseTimeLeftBand or {}
    local names = { "Short", "Medium", "Long", "VeryLong" }
    local out = {}
    for k = 0, 3 do
        local lo, hi = fallback[k + 1][1], fallback[k + 1][2]
        local ok, a, b = pcall(C_AuctionHouse.GetTimeLeftBandInfo, E[names[k + 1]] or k)
        if ok and a and b and b > 0 then lo, hi = a, b end
        out[k + base] = { lo, hi }
    end
    return out
end

-- Every scan of your own house, kept small (2026-11-12, Chriso: are prices higher in Aussie night
-- hours than at US peak?). lastScan and prevScan hold only two, so a pattern by time of day needs
-- these: when, how many auctions, and per item the cheapest price and how many listed, as one
-- string ";id:price:count;..." (a Lua string loads far faster than a table of thousands, ~80 KB a
-- scan). Up to HISTORY_MAX scans over HISTORY_DAYS days; a scan within 15 minutes of the last one
-- replaces it, so scanning twice in a row doesn't count that hour twice.
-- HISTORY_BYTES caps the whole (14 Nov): a scan of the Horde house is ~100 KB, and the saved file is
-- read by the app at every change and by WoW at every login, so 90 of them was too much to carry.
local HISTORY_MAX, HISTORY_DAYS, HISTORY_BYTES = 90, 30, 6 * 1024 * 1024
local function historyBytes()
    local n = 0
    for _, h in ipairs(DB.history) do n = n + #(h.s or "") end
    return n
end
local function keepScan(entry)
    local parts = { "" }
    for id, a in pairs(entry.prices or {}) do
        -- %.0f, not %d: WoW's %d stops at 2^31 copper (214,748g), and on 13 Nov a listing at 9,999,999g
        -- (item 18401) was up; an error here lost the whole scan
        if a[1] and a[2] then
            -- ";id:min:count", then the depth tiers when there are any (15 Nov): ":p10:p50:p200",
            -- an empty field for a tier past what was listed
            local d = a.d or {}
            table.insert(parts, string.format("%d:%.0f:%.0f", id, a[1], a[2])
                .. (d[1] and string.format(":%.0f:%s:%s", d[1], d[2] and string.format("%.0f", d[2]) or "", d[3] and string.format("%.0f", d[3]) or "") or ""))
        end
    end
    table.insert(parts, "")
    local h = { t = entry.t, n = entry.n, s = table.concat(parts, ";") }
    if not DB.history then
        -- the first time: the two scans already kept start it off
        DB.history = {}
        for _, old in ipairs({ DB.prevScan or false, DB.lastScan or false }) do
            if old and old.t and old.prices and old.t < entry.t then keepScan(old) end
        end
    end
    local last = DB.history[#DB.history]
    if last and entry.t - last.t < 15 * 60 then DB.history[#DB.history] = h else table.insert(DB.history, h) end
    while #DB.history > HISTORY_MAX
        or (#DB.history > 1 and (DB.history[1].t < entry.t - HISTORY_DAYS * 86400 or historyBytes() > HISTORY_BYTES)) do
        table.remove(DB.history, 1)
    end
end

-- A whole scan as one string (27 Nov): per item ";id:min:listed:tl:d:v", tl the listings by time left
-- "band=count,...", d the depth "p10,p50,p200" (a tier not reached left empty), v the suffix versions
-- "bonus=min/count|...". The scan before last and the goblin house's scan are kept this way. As tables
-- of tables they took 3.1 MB and 1.1 MB of game memory, about five times their text; a string costs
-- its length. The same data: only the auction house's own item names are left out, and the newest
-- scan stays a table, since every price lookup reads it.
local function whole(x) return string.format("%.0f", x) end

-- An item's suffix versions in a scan, "bonus=min/count|...", one string (27 Nov). As a table each version
-- was its own small table: about 15,000 in one scan once they were kept apart, 2.6 MB of game memory.
-- A scan builds them as a table while it reads (Gear.lua gearVariant) and packs them in finishScan.
function ns.packVariants(v)
    if type(v) ~= "table" then return v end
    local out = {}
    for bonus, x in pairs(v) do out[#out + 1] = bonus .. "=" .. whole(x[1]) .. "/" .. whole(x[2]) end
    return #out > 0 and table.concat(out, "|") or nil
end

-- Each suffix version of an item in a scan, packed or not: for bonus, min, count in ns.eachVariant(a.v).
function ns.eachVariant(v)
    if type(v) == "table" then
        local k
        return function()
            local x
            k, x = next(v, k)
            if k == nil then return nil end
            return k, x[1], x[2]
        end
    end
    local it = (type(v) == "string" and v or ""):gmatch("([%d.]+)=(%d+)/(%d+)")
    return function()
        local bonus, m, n = it()
        if not bonus then return nil end
        return bonus, tonumber(m), tonumber(n)
    end
end

function ns.packScan(entry)
    if not entry or not entry.prices then return entry end
    local parts = { "" }
    for id, a in pairs(entry.prices) do
        if type(id) == "number" and type(a) == "table" and a[1] and a[2] then
            local tl, v = {}, {}
            for band, q in pairs(a.tl or {}) do tl[#tl + 1] = band .. "=" .. whole(q) end
            for bonus, m, n in ns.eachVariant(a.v) do v[#v + 1] = bonus .. "=" .. whole(m) .. "/" .. whole(n) end
            local d = a.d
            local ds = d and d[1] and (whole(d[1]) .. "," .. (d[2] and whole(d[2]) or "") .. "," .. (d[3] and whole(d[3]) or "")) or ""
            parts[#parts + 1] = id .. ":" .. whole(a[1]) .. ":" .. whole(a[2]) .. ":" .. table.concat(tl, ",") .. ":" .. ds .. ":" .. table.concat(v, "|")
        end
    end
    parts[#parts + 1] = ""
    local out = {}
    for k, x in pairs(entry) do if k ~= "prices" then out[k] = x end end
    out.packed = table.concat(parts, ";")
    return out
end

-- One item of a packed scan back as the table a scan keeps: { min, listed, tl = {}, d = {}, v = "..." }.
local function unpackItem(rec)
    local id, min, q, tl, d, v = rec:match("^(%d+):(%d+):(%d+):([^:]*):([^:]*):(.*)$")
    if not id then return nil end
    local a = { tonumber(min), tonumber(q) }
    if tl ~= "" then
        a.tl = {}
        for band, n in tl:gmatch("(%d+)=(%d+)") do a.tl[tonumber(band)] = tonumber(n) end
    end
    if d ~= "" then
        local p1, p2, p3 = d:match("^(%d*),(%d*),(%d*)$")
        a.d = { tonumber(p1), tonumber(p2), tonumber(p3) }
    end
    if v ~= "" then a.v = v end
    return tonumber(id), a
end

-- One item's prices from a scan, packed or not, without unpacking the rest.
function ns.scanPrice(entry, id)
    if not entry then return nil end
    if entry.prices then return entry.prices[id] end
    local s = entry.packed
    local at = s and s:find(";" .. id .. ":", 1, true)
    if not at then return nil end
    local _, a = unpackItem(s:match("^;([^;]*)", at))
    return a
end

-- The scan before last as a table, for the Market's lists, which walk every item. Unpacked once and
-- kept until ns.forgetPrevScan (the window drops it when it closes or you leave the Market).
local prevCache
function ns.prevScan()
    local p = DB.prevScan
    if not p or p.prices then return p end
    if prevCache and prevCache.src == p then return prevCache.scan end
    local scan = {}
    for k, x in pairs(p) do if k ~= "packed" then scan[k] = x end end
    scan.prices = {}
    for rec in (p.packed or ""):gmatch(";([^;]+)") do
        local id, a = unpackItem(rec)
        if id then scan.prices[id] = a end
    end
    prevCache = { src = p, scan = scan }
    return scan
end
function ns.forgetPrevScan() prevCache = nil end

-- The depth tiers: the price of the Nth cheapest unit, for these N. "Cheapest listing" is often one
-- unit at a silly price; what a stack can be sold under is the price further down the ladder.
local DEPTH_TIERS = { 10, 50, 200 }

-- An item's depth from its units-at-each-price: {price of the 10th unit, of the 50th, of the 200th},
-- nil past what's listed. The map itself is dropped: thousands of items' price lists would not be
-- worth saving.
local function depthOf(a)
    local prices = {}
    for p in pairs(a.pc) do table.insert(prices, p) end
    table.sort(prices)
    local d, seen, tier = {}, 0, 1
    for _, p in ipairs(prices) do
        seen = seen + a.pc[p]
        while DEPTH_TIERS[tier] and seen >= DEPTH_TIERS[tier] do
            d[tier] = p
            tier = tier + 1
        end
        if not DEPTH_TIERS[tier] then break end
    end
    a.pc = nil
    return d[1] and d or nil
end

local function finishScan(agg, n)
    scanStatus(nil)
    for _, a in pairs(agg) do
        if a.tl and not next(a.tl) then a.tl = nil end
        if a.pc then a.d = depthOf(a) end
    end
    -- each suffix version packed into one string (gearVariantsAfterScan reads the links it kept, not these)
    for _, a in pairs(agg) do
        if a.v then a.v = ns.packVariants(a.v) end
    end
    if ns.gearVariantsAfterScan then pcall(ns.gearVariantsAfterScan) end
    -- Where it was scanned, so the app can pool it with other players' scans of the same market
    -- (2026-11-12): realm, region, the auction house's faction (`faction`: Horde, Alliance or Neutral)
    -- and yours (`side`). Forever is one realm per region, and Horde, Alliance and the goblin towns
    -- each have their own auction house (Chriso), so in practice a market is region and house.
    local okRegion, region = pcall(GetCurrentRegionName)
    local mine = UnitFactionGroup("player")
    local house = scanHouse or mine
    -- The first realm name that isn't empty, kept only as a note: the website's market is region and
    -- auction house, since Forever has no realms (2026-11-26). From 22 Nov the game answers "" to both
    -- calls (and 0 to GetRealmID), and the old `GetNormalizedRealmName() or GetRealmName()` kept that
    -- "" (true in Lua). nil when neither has a name.
    local realm
    for _, fn in ipairs({ GetNormalizedRealmName or false, GetRealmName or false }) do
        local ok, name = false, nil
        if fn then ok, name = pcall(fn) end
        name = ok and type(name) == "string" and name:gsub("%s", "") or ""
        if not realm and name ~= "" then realm = name end
    end
    local entry = { t = time(), n = n, prices = agg, bands = next(bands) and bandTimes() or nil,
        realm = realm,
        region = okRegion and region or nil, faction = house, side = mine,
        where = (GetSubZoneText() ~= "" and GetSubZoneText() .. ", " or "") .. (GetZoneText() or "") }
    if house ~= mine then
        -- a neutral house: kept apart, never your last scan or a price in your history, but still
        -- shared, as its own market
        DB.otherScans = DB.otherScans or {}
        local okPack, packed = pcall(ns.packScan, entry)
        DB.otherScans[house] = okPack and packed or entry
        say(string.format("scanned the %s auction house: %d auctions. Kept apart from your faction's prices.", house == "Neutral" and "neutral (goblin)" or house, n))
        if ns.refresh then ns.refresh() end
        return
    end
    -- the history is extra: if it ever fails, the scan still counts
    local okKeep, keepErr = pcall(keepScan, entry)
    if not okKeep then say("couldn't add this scan to the price history: " .. tostring(keepErr)) end
    local okPack, packed = pcall(ns.packScan, DB.lastScan)
    DB.prevScan = okPack and packed or DB.lastScan
    if ns.forgetPrevScan then ns.forgetPrevScan() end
    DB.lastScan = entry
    local moved, items = 0, 0
    for id, a in pairs(agg) do
        items = items + 1
        if DB.subjects["item:" .. id] or (DB.tracked and DB.tracked[id]) then
            notePrice(id, a[1], a[2], "scan", true)
            if checkChange("item:" .. id, true) then moved = moved + 1 end
        end
    end
    entry.items = items -- counted once here, not by the window's footer at every redraw
    say(string.format("scanned %d auctions, %d items. %d thing%s you looked at moved since; /mco to see. WoW saves it for the app at your next /reload.",
        n, items, moved, moved == 1 and "" or "s"))
    if ns.refresh then ns.refresh() end
end

local function readScan()
    local n = C_AuctionHouse.GetNumReplicateItems()
    local agg, i = {}, 0
    bands = {}
    local ticker
    ticker = C_Timer.NewTicker(0.01, function()
        local stop = math.min(i + 2000, n)
        while i < stop do
            local name, _, count, _, _, _, _, _, _, buyout, _, _, _, _, _, _, itemID = C_AuctionHouse.GetReplicateItemInfo(i)
            if itemID and buyout and buyout > 0 and count and count > 0 then
                local unit = buyout / count
                local a = agg[itemID]
                if not a then
                    a = { unit, count, name, tl = {}, pc = {} } -- the name too, so the app can show items you never hovered
                    agg[itemID] = a
                else
                    if unit < a[1] then a[1] = unit end
                    a[2] = a[2] + count
                end
                -- how many units sit at each price, for the depth worked out in finishScan (15 Nov)
                a.pc[unit] = (a.pc[unit] or 0) + count
                -- a weapon or armour piece's suffix versions, each with its own price (Gear.lua, 26 Nov)
                if ns.gearVariant then ns.gearVariant(a, i, itemID, unit, count) end
                -- How long each listing has left, so the next scan can tell expiry from selling (2026-11-11).
                -- Kept as the raw value: whether the game counts bands from 0 or 1 is settled in finishScan.
                local band = C_AuctionHouse.GetReplicateItemTimeLeft and C_AuctionHouse.GetReplicateItemTimeLeft(i)
                if band then
                    a.tl[band] = (a.tl[band] or 0) + count
                    bands[band] = (bands[band] or 0) + 1
                end
            end
            i = i + 1
        end
        if i >= n then
            ticker:Cancel()
            finishScan(agg, n)
        end
    end)
end

-- The list can still be arriving when its event fires: read it once the count holds still for a second.
local waiting
local function waitForScan()
    if waiting then return end
    waiting = true
    local last = -1
    local function check()
        if not scanPending then waiting = false return end
        local n = C_AuctionHouse.GetNumReplicateItems() or 0
        if n > 0 and n == last then
            waiting, scanPending = false, false
            say(string.format("reading %d auctions...", n))
            scanStatus(string.format("Reading %d auctions...", n))
            readScan()
            return
        end
        last = n
        scanStatus(n > 0 and string.format("Auctions arriving: %d so far...", n) or "Waiting for the auction house...")
        C_Timer.After(1, check)
    end
    C_Timer.After(1, check)
end

local function scan()
    if not (AuctionHouseFrame and AuctionHouseFrame:IsShown()) then
        say("open the auction house first.")
        return
    end
    scanPending = true
    scanHouse = ahHouse or houseFaction()
    local ok, err = pcall(C_AuctionHouse.ReplicateItems)
    if not ok then
        scanPending = false
        scanStatus(nil)
        say("the full scan isn't allowed here: " .. tostring(err))
        return
    end
    say("scanning the whole auction house; this takes a few seconds.")
    scanStatus("Asked the auction house for everything...")
    if scanTimer then scanTimer:Cancel() end
    scanTimer = C_Timer.NewTimer(90, function()
        if scanPending and (C_AuctionHouse.GetNumReplicateItems() or 0) == 0 then
            scanPending = false
            scanStatus(nil)
            say("no scan came back. The server allows one full scan every 15 minutes; if it has been longer, Forever may not allow it at all.")
        end
    end)
end

-- ---------------------------------------------------------------- trainers and vendors (2026-11-10)
-- The client data doesn't say what skill a trainer recipe needs or where anything is taught or sold;
-- Blizzard's servers do. So the addon writes down what you see: every recipe a profession trainer
-- offers (skill, level, cost, the trainer and where they stand), and every recipe a vendor sells, with
-- the vendor's price of reagents like vials.

local function whereAmI()
    local mapID = C_Map.GetBestMapForUnit("player")
    local pos = mapID and C_Map.GetPlayerMapPosition(mapID, "player")
    local x, y
    if pos then x, y = pos:GetXY() end
    return { zone = GetZoneText(), sub = GetSubZoneText(), mapID = mapID,
        x = x and math.floor(x * 1000 + 0.5) / 10, y = y and math.floor(y * 1000 + 0.5) / 10 }
end

-- Reads only what the trainer window lists, and never touches its filters: switching a filter fires
-- TRAINER_UPDATE, which read again and switched again, and on 2026-11-10 that froze the game at a
-- trainer. One read at a time, at most one waiting.
local readingTrainer, trainerQueued = false, false
local function readTrainer()
    trainerQueued = false
    if readingTrainer or not (DB and IsTradeskillTrainer and IsTradeskillTrainer()) then return end
    readingTrainer = true
    local here = whereAmI()
    local who = UnitName("npc") or "a trainer"
    local key = who .. "@" .. (here.zone or "?")
    DB.trainerSeen = DB.trainerSeen or {}
    DB.trainers = DB.trainers or {}
    DB.trainerSeen[key] = { name = who, zone = here.zone, sub = here.sub, mapID = here.mapID, x = here.x, y = here.y, t = time() }
    local n = 0
    for i = 1, (GetNumTrainerServices() or 0) do
        local name, kind, _, reqLevel = GetTrainerServiceInfo(i)
        if name and kind ~= "header" then
            local _, rank = GetTrainerServiceSkillReq(i)
            local cost = GetTrainerServiceCost(i)
            local k = name:lower()
            local rec = DB.trainers[k] or { at = {} }
            rec.skill, rec.level, rec.cost, rec.t = rank, reqLevel, cost, time()
            rec.at[key] = true
            DB.trainers[k] = rec
            n = n + 1
        end
    end
    readingTrainer = false
    if n > 0 and not DB.trainerSeen[key].told then
        DB.trainerSeen[key].told = true
        say(string.format("noted %d recipes %s teaches, with the skill and level each needs.", n, who))
    end
    if ns.refresh then ns.refresh() end
end

local function readVendor()
    if not DB then return end
    DB.vendors = DB.vendors or {}
    DB.vendorPrices = DB.vendorPrices or {}
    local here, who, found = nil, UnitName("npc") or "a vendor", 0
    for i = 1, (GetMerchantNumItems() or 0) do
        local link = GetMerchantItemLink(i)
        local id = link and C_Item.GetItemInfoInstant(link)
        local info = C_MerchantFrame and C_MerchantFrame.GetItemInfo and C_MerchantFrame.GetItemInfo(i)
        if id and info then
            if ns.recipeItems and ns.recipeItems[id] then
                here = here or whereAmI()
                DB.vendors[id] = { by = who, zone = here.zone, sub = here.sub, mapID = here.mapID, x = here.x, y = here.y,
                    price = info.price, limited = (info.numAvailable or -1) >= 0 and info.numAvailable or nil,
                    currency = info.hasExtendedCost or nil, t = time() }
                found = found + 1
            elseif ns.vendor and ns.vendor[id] and info.price and info.price > 0 and not info.hasExtendedCost then
                DB.vendorPrices[id] = math.floor(info.price / math.max(info.stackCount or 1, 1) + 0.5)
            end
        end
    end
    -- the whole list, for the gear page: price, honor or marks, stock, reputation (Gear.lua, 26 Nov)
    if ns.gearVendorList then pcall(ns.gearVendorList, here or whereAmI(), who) end
    if found > 0 and ns.refresh then ns.refresh() end
end

-- ---------------------------------------------------------------- the ledger (2026-11-10)
-- What you make, what you spend and what you earn. It only listens: hooks run after the game's own
-- call and events are read, nothing is changed, so it can't feed back on itself.
--   craft     a recipe cast that finished (UNIT_SPELLCAST_SUCCEEDED), with its reagents' value then
--   ahbuy     an auction house purchase, at the price you confirmed
--   ahsale    gold from a sale taken at the mailbox, matched to its invoice (item, count, after the cut)
--   vbuy      a vendor purchase;  vsell  gold from selling to a vendor (the item isn't known)
-- Entry: {t, k, i = itemID or 0, n = item name, q = count, c = copper (+ in, - out), v = reagent value}

local function ledger(entry)
    if not DB then return end
    DB.ledger = DB.ledger or {}
    entry.t = entry.t or time()
    table.insert(DB.ledger, entry)
    while #DB.ledger > 3000 do table.remove(DB.ledger, 1) end
    if ns.refresh then ns.refresh() end
end
ns.ledger = ledger

-- recipe spell -> {profession, recipe}, built once
local recipeBySpell
local function recipeFor(spell)
    if not recipeBySpell then
        recipeBySpell = {}
        for pid, list in pairs(ns.recipes or {}) do
            for _, r in ipairs(list) do recipeBySpell[r[1]] = { pid, r } end
        end
    end
    return recipeBySpell[spell]
end

local function reagentValue(r)
    local total = 0
    for i = 1, #r[8], 2 do
        local id = r[8][i]
        local p = latestPrice(id)
        local v = (DB.vendorPrices and DB.vendorPrices[id]) or (ns.vendor and ns.vendor[id])
        local price = (p and v and math.min(p.min, v)) or (p and p.min) or v
        if not price then return nil end
        total = total + price * r[8][i + 1]
    end
    return math.floor(total + 0.5)
end

local function onCast(unit, _, spell)
    if unit ~= "player" or not spell then return end
    local hit = recipeFor(spell)
    if not hit then return end
    local r = hit[2]
    ledger({ k = "craft", i = r[7], n = r[2], q = 1, c = 0, v = reagentValue(r), p = hit[1] })
end

-- auction house purchases: the quote comes with COMMODITY_PRICE_UPDATED, the purchase with its success event
local pendingCommodity, pendingBid
local function hookAuctionHouse()
    if not C_AuctionHouse then return end
    if C_AuctionHouse.StartCommoditiesPurchase then
        hooksecurefunc(C_AuctionHouse, "StartCommoditiesPurchase", function(itemID, quantity)
            pendingCommodity = { i = itemID, q = quantity }
        end)
    end
    -- A single auction (a recipe, gear): Blizzard's buyout waits for AUCTION_HOUSE_PURCHASE_COMPLETED
    -- with the auction's id; ITEM_PURCHASED never came for one (2026-11-18: 33 purchases in Chriso's
    -- ledger, all stackable, none of the recipes he bought to flip). The item is read here, while the
    -- auction is still in the search results. A bid under the buyout isn't a purchase yet.
    if C_AuctionHouse.PlaceBid then
        hooksecurefunc(C_AuctionHouse, "PlaceBid", function(auctionID, amount)
            local info = C_AuctionHouse.GetAuctionInfoByID and C_AuctionHouse.GetAuctionInfoByID(auctionID)
            local key = (info and info.itemKey) or (AuctionHouseFrame and AuctionHouseFrame.ItemBuyFrame and AuctionHouseFrame.ItemBuyFrame.itemKey)
            local buyout = info and info.buyoutAmount
            pendingBid = { id = auctionID, c = amount, i = key and key.itemID, bid = buyout and amount < buyout or nil }
        end)
    end
end

-- the mailbox: a snapshot of sale invoices, so gold arriving can be matched to what sold
local mailOpen, merchantOpen, ahOpen, invoices = false, false, false, {}
-- Only adds: if the inbox refreshes before the gold lands in your bags, the invoice must still be
-- here to match it. An invoice leaves the list when its gold is matched, or when the mailbox closes.
local function snapshotMail(fresh)
    if fresh then invoices = {} end
    local have = {}
    for _, inv in ipairs(invoices) do have[inv.key] = (have[inv.key] or 0) + 1 end
    local seen = {}
    for i = 1, (GetInboxNumItems and GetInboxNumItems() or 0) do
        local _, _, _, subject, money = GetInboxHeaderInfo(i)
        if money and money > 0 then
            local kind, itemName, _, _, buyout, _, cut, _, _, _, count = GetInboxInvoiceInfo(i)
            if kind == "seller" then
                local key = (itemName or subject or "?") .. ":" .. money .. ":" .. (count or 0)
                seen[key] = (seen[key] or 0) + 1
                if seen[key] > (have[key] or 0) then
                    table.insert(invoices, { key = key, money = money, n = itemName or subject, q = count, gross = buyout, cut = cut })
                end
            end
        end
    end
end

-- Expired and cancelled auctions come back as mail with the item attached ("Auction expired: X",
-- "Auction cancelled: X"). Written down as you take the item, so each mail counts once, and the
-- ledger can say what share of what you post sells and how fast (ui.lua, listingStats; 15 Nov).
local function subjectPattern(global, fallback)
    local s = type(global) == "string" and global or fallback
    local escaped = s:gsub("([%^%$%(%)%%%.%[%]%*%+%-%?])", "%%%1")
    return "^" .. escaped:gsub("%%%%s", "(.+)") .. "$"
end
local EXPIRED_SUBJECT = subjectPattern(AUCTION_EXPIRED_MAIL_SUBJECT, "Auction expired: %s")
local CANCELLED_SUBJECT = subjectPattern(AUCTION_REMOVED_MAIL_SUBJECT, "Auction cancelled: %s")
local mailTaken = {}
local function mailReturned(index)
    if not (DB and GetInboxHeaderInfo) then return end
    local _, _, _, subject, _, _, daysLeft, itemCount = GetInboxHeaderInfo(index)
    if not subject then return end
    local kind = subject:match(EXPIRED_SUBJECT) and "expired" or subject:match(CANCELLED_SUBJECT) and "cancelled"
    if not kind then return end
    -- the same mail, asked for twice in quick succession (a retry, or two hooks for one take)
    local key = string.format("%s|%s|%.4f", subject, tostring(itemCount), daysLeft or 0)
    if mailTaken[key] and GetTime() - mailTaken[key] < 5 then return end
    mailTaken[key] = GetTime()
    local name, id, q = nil, 0, 0
    for slot = 1, (tonumber(ATTACHMENTS_MAX_RECEIVE) or 16) do
        local n, itemID, _, count = GetInboxItem(index, slot)
        if n then name, id, q = n, itemID or id, q + (count or 1) end
    end
    if q == 0 then return end
    ledger({ k = kind, i = id, n = name or subject:match(EXPIRED_SUBJECT) or subject:match(CANCELLED_SUBJECT), q = q, c = 0 })
end
if TakeInboxItem then hooksecurefunc("TakeInboxItem", function(index) mailReturned(index) end) end
if AutoLootMailItem then hooksecurefunc("AutoLootMailItem", function(index) mailReturned(index) end) end

local lastMoney
local function onMoney()
    local now = GetMoney()
    local delta = lastMoney and (now - lastMoney) or 0
    lastMoney = now
    if delta == 0 or not DB then return end
    if mailOpen and delta > 0 then
        for idx, inv in ipairs(invoices) do
            if inv.money == delta then
                table.remove(invoices, idx)
                ledger({ k = "ahsale", i = 0, n = inv.n, q = inv.q or 1, c = delta, gross = inv.gross, cut = inv.cut })
                return
            end
        end
    elseif merchantOpen and delta > 0 then
        ledger({ k = "vsell", i = 0, n = "Sold to a vendor", q = 1, c = delta })
    end
end

if BuyMerchantItem then
    hooksecurefunc("BuyMerchantItem", function(index, quantity)
        local link = GetMerchantItemLink(index)
        local id = link and C_Item.GetItemInfoInstant(link)
        local info = C_MerchantFrame and C_MerchantFrame.GetItemInfo and C_MerchantFrame.GetItemInfo(index)
        if not (id and info and info.price) or info.hasExtendedCost then return end
        local stack = math.max(info.stackCount or 1, 1)
        local q = quantity or stack
        ledger({ k = "vbuy", i = id, n = info.name or C_Item.GetItemNameByID(id), q = q, c = -math.floor(info.price * q / stack + 0.5) })
    end)
end

-- ---------------------------------------------------------------- tracking an item (2026-11-10)
-- A tracked item keeps its cheapest price and how many are listed at every scan and every time the
-- auction house shows it, so you can see whether listings get bought up and the price holds.

function ns.isTracked(id) return DB and DB.tracked and DB.tracked[id] ~= nil end

function ns.toggleTrack(id)
    if not (DB and id) then return end
    DB.tracked = DB.tracked or {}
    if DB.tracked[id] then
        DB.tracked[id] = nil
        say((C_Item.GetItemNameByID(id) or "that item") .. ": no longer tracked.")
    else
        DB.tracked[id] = time()
        -- it shows in the Tracked tab from now on, looked at or not
        local key = "item:" .. id
        if not DB.subjects[key] then
            DB.subjects[key] = { kind = "item", id = id, name = C_Item.GetItemNameByID(id) or (ns.itemNames and ns.itemNames[id]),
                first = time(), last = time(), looks = 0, secs = 0, events = {} }
        end
        local p = seen[id] or (DB.lastScan and DB.lastScan.prices[id] and { min = DB.lastScan.prices[id][1], q = DB.lastScan.prices[id][2], src = "scan" })
        if p then notePrice(id, p.min, p.q, p.src, true) end
        say((C_Item.GetItemNameByID(id) or "that item") .. ": tracking its price and listings at every scan from now on.")
    end
    if ns.refresh then ns.refresh() end
end

-- What you post on the auction house, so the ledger can show posted against sold.
local pendingPost
local function postHook(kind)
    return function(item, _, quantity, a, b)
        local ok, id = pcall(C_Item.GetItemID, item)
        if not ok or not id then return end
        local unit = kind == "commodity" and a or (b and quantity and quantity > 0 and math.floor(b / quantity)) or a
        pendingPost = { i = id, q = quantity or 1, unit = unit }
    end
end
local function hookPosting()
    if not C_AuctionHouse then return end
    for _, f in ipairs({ "PostCommodity", "ConfirmPostCommodity" }) do
        if C_AuctionHouse[f] then hooksecurefunc(C_AuctionHouse, f, postHook("commodity")) end
    end
    for _, f in ipairs({ "PostItem", "ConfirmPostItem" }) do
        if C_AuctionHouse[f] then hooksecurefunc(C_AuctionHouse, f, postHook("item")) end
    end
end

-- ---------------------------------------------------------------- what you hold (14 Nov, the Holdings tab)
-- Each character's bags, bank and gold, by item (Chriso: what we own in bulk, what we paid, how the
-- price has moved, like a stock app). Bags are walked when the game says they changed, throttled to
-- once a second and a half. The bank is read only while it's open: its counts are what
-- GetItemCount(id, true) says over the bags, for every item known here (bags, bank last time, the
-- ledger, tracked) plus whatever the bank's own bags hold. The data is account-wide, so the tab adds
-- characters up. Nothing is priced here: ui.lua does that from the ledger and the scans.

local bankOpen, holdQueued = false, false

local function bagCounts()
    local out = {}
    local last = NUM_TOTAL_EQUIPPED_BAG_SLOTS or NUM_BAG_SLOTS or 4
    for bag = 0, last do
        local n = (C_Container and C_Container.GetContainerNumSlots and C_Container.GetContainerNumSlots(bag))
            or (GetContainerNumSlots and GetContainerNumSlots(bag)) or 0
        for slot = 1, n do
            local id, count
            if C_Container and C_Container.GetContainerItemInfo then
                local info = C_Container.GetContainerItemInfo(bag, slot)
                if info then id, count = info.itemID, info.stackCount end
            elseif GetContainerItemInfo then
                local _, c, _, _, _, _, _, _, _, itemID = GetContainerItemInfo(bag, slot)
                id, count = itemID, c
            end
            if id then out[id] = (out[id] or 0) + (count or 1) end
        end
    end
    return out
end

-- Every item in the bank's own bags, while it's open: the bag ids differ between clients, so each
-- likely one is tried and a wrong one simply has no slots.
local function bankItems(into)
    if not (C_Container and C_Container.GetContainerNumSlots) then return end
    local ids = { -1 }
    local base = NUM_TOTAL_EQUIPPED_BAG_SLOTS or NUM_BAG_SLOTS or 4
    for i = 1, (NUM_BANKBAGSLOTS or 7) do table.insert(ids, base + i) end
    if Enum and Enum.BagIndex then
        for k, v in pairs(Enum.BagIndex) do
            if type(k) == "string" and type(v) == "number" and k:find("Bank") then table.insert(ids, v) end
        end
    end
    for _, bag in ipairs(ids) do
        local ok, n = pcall(C_Container.GetContainerNumSlots, bag)
        for slot = 1, (ok and n or 0) do
            local ok2, info = pcall(C_Container.GetContainerItemInfo, bag, slot)
            if ok2 and info and info.itemID then into[info.itemID] = true end
        end
    end
end

-- What's in this character's mailbox, while it's open (1 Dec, Cbags: Holdings wasn't showing
-- everything, and a bank alt's mail never counted). Every attachment and the gold on each mail; a COD
-- mail isn't yours until paid, so it's left out. The inbox shows 50 at most: `more` is how many wait
-- behind them, said on the Holdings page.
local function readMailbox(mine)
    local items, gold = {}, 0
    local shown, total = 0, 0
    if GetInboxNumItems then shown, total = GetInboxNumItems() end
    for i = 1, shown or 0 do
        local _, _, _, _, money, cod, _, itemCount = GetInboxHeaderInfo(i)
        if not cod or cod == 0 then
            gold = gold + (money or 0)
            if itemCount and itemCount > 0 then
                for a = 1, (tonumber(ATTACHMENTS_MAX_RECEIVE) or 16) do
                    local _, id, _, count = GetInboxItem(i, a)
                    if id then items[id] = (items[id] or 0) + (count or 1) end
                end
            end
        end
    end
    mine.mail, mine.mailGold, mine.mailAt = items, gold, time()
    mine.mailMore = math.max(0, (total or 0) - (shown or 0))
end

local function recordHoldings()
    holdQueued = false
    if not DB then return end
    DB.holdings = DB.holdings or {}
    local me = UnitName("player")
    if not me then return end
    local mine = DB.holdings[me] or {}
    DB.holdings[me] = mine
    -- The bags walk only finds which items there are; the counts are the game's own (GetItemCount
    -- without the bank), so it can't matter which bag ids are the bank's in this client (1 Dec: Forever's
    -- bank bags start at 5, which the walk could also read as a bag of yours while the bank was open,
    -- and those items went missing from both once it closed).
    local found = bagCounts()
    local bags = {}
    for id in pairs(found) do
        local n = C_Item.GetItemCount(id) or 0
        if n > 0 then bags[id] = n end
    end
    mine.bags = bags
    if bankOpen then
        local known = {}
        for id in pairs(found) do known[id] = true end
        for id in pairs(mine.bank or {}) do known[id] = true end
        for id in pairs(DB.tracked or {}) do known[id] = true end
        for _, e in ipairs(DB.ledger or {}) do if e.i and e.i > 0 then known[e.i] = true end end
        bankItems(known)
        local bank = {}
        for id in pairs(known) do
            local inBank = (C_Item.GetItemCount(id, true) or 0) - (C_Item.GetItemCount(id) or 0)
            if inBank > 0 then bank[id] = inBank end
        end
        mine.bank, mine.bankAt = bank, time()
    end
    if mailOpen then readMailbox(mine) end
    mine.t, mine.gold = time(), GetMoney()
    if ns.refresh then ns.refresh() end
end

-- Mail to one of your own characters counts in theirs the moment it's sent, so it doesn't vanish from
-- Holdings until they open their mailbox (which then reads it afresh). Only characters this addon has
-- seen on this account; anyone else is a sale or a gift, gone from yours.
local pendingSend
if SendMail then
    hooksecurefunc("SendMail", function(to)
        pendingSend = nil
        if type(to) ~= "string" or to == "" or not (DB and DB.holdings) then return end
        local name = to:gsub("%-.*$", ""):lower()
        local who
        for char in pairs(DB.holdings) do if char:lower() == name then who = char end end
        if not who or who == UnitName("player") then return end
        local items = {}
        for i = 1, (tonumber(ATTACHMENTS_MAX_SEND) or 12) do
            local _, id, _, count = GetSendMailItem(i)
            if id then items[id] = (items[id] or 0) + (count or 1) end
        end
        pendingSend = { who = who, items = items, gold = GetSendMailMoney and GetSendMailMoney() or 0,
            cod = GetSendMailCOD and GetSendMailCOD() or 0 }
    end)
end

local function mailSent()
    local p = pendingSend
    pendingSend = nil
    if not p or p.cod > 0 then return end
    local h = DB.holdings[p.who]
    if not h then return end
    h.mail = h.mail or {}
    for id, c in pairs(p.items) do h.mail[id] = (h.mail[id] or 0) + c end
    h.mailGold = (h.mailGold or 0) + p.gold
    if ns.refresh then ns.refresh() end
end

local function queueHoldings()
    if holdQueued then return end
    holdQueued = true
    C_Timer.After(1.5, recordHoldings)
end

-- ---------------------------------------------------------------- shared with ui.lua

ns.latestPrice, ns.money, ns.pctText, ns.shortDate, ns.scan, ns.say = latestPrice, money, pctText, shortDate, scan, say
ns.PROF_NAMES = PROF_NAMES
local function toggle() if ns.toggle then ns.toggle() end end
local function refresh() if ns.refresh then ns.refresh() end end

-- ---------------------------------------------------------------- events and commands

local ev = CreateFrame("Frame")
ev:RegisterEvent("PLAYER_LOGIN")
ev:RegisterEvent("PLAYER_LOGOUT")
ev:RegisterEvent("AUCTION_HOUSE_SHOW")
ev:RegisterEvent("AUCTION_HOUSE_CLOSED")
ev:RegisterEvent("AUCTION_HOUSE_BROWSE_RESULTS_UPDATED")
ev:RegisterEvent("AUCTION_HOUSE_BROWSE_RESULTS_ADDED")
ev:RegisterEvent("COMMODITY_SEARCH_RESULTS_UPDATED")
ev:RegisterEvent("ITEM_SEARCH_RESULTS_UPDATED")
ev:RegisterEvent("REPLICATE_ITEM_LIST_UPDATE")
ev:RegisterEvent("SKILL_LINES_CHANGED")
ev:RegisterUnitEvent("UNIT_SPELLCAST_SUCCEEDED", "player") -- your casts only: crafts for the ledger
ev:RegisterEvent("COMMODITY_PRICE_UPDATED")
ev:RegisterEvent("COMMODITY_PURCHASE_SUCCEEDED")
ev:RegisterEvent("ITEM_PURCHASED")
ev:RegisterEvent("AUCTION_HOUSE_PURCHASE_COMPLETED")
ev:RegisterEvent("MAIL_SHOW")
ev:RegisterEvent("MAIL_INBOX_UPDATE")
ev:RegisterEvent("MAIL_CLOSED")
ev:RegisterEvent("MAIL_SEND_SUCCESS")
ev:RegisterEvent("MAIL_FAILED")
ev:RegisterEvent("MERCHANT_CLOSED")
ev:RegisterEvent("PLAYER_MONEY")
ev:RegisterEvent("AUCTION_HOUSE_AUCTION_CREATED")
ev:RegisterEvent("TRAINER_SHOW")
ev:RegisterEvent("TRAINER_UPDATE")
ev:RegisterEvent("MERCHANT_SHOW")
ev:RegisterEvent("MERCHANT_UPDATE")
ev:RegisterEvent("BAG_UPDATE_DELAYED")
ev:RegisterEvent("BANKFRAME_OPENED")
ev:RegisterEvent("BANKFRAME_CLOSED")
ev:RegisterEvent("NEW_RECIPE_LEARNED")
ev:RegisterEvent("TRADE_SKILL_SHOW")
ev:RegisterEvent("TRADE_SKILL_LIST_UPDATE")

local talentCheckQueued
ev:SetScript("OnEvent", function(_, event, ...)
    if event == "PLAYER_LOGIN" then
        initDB()
        TooltipDataProcessor.AddTooltipPostCall(TooltipDataProcessor.AllTypes, onTooltip)
        GameTooltip:HookScript("OnHide", function() hidden(GameTooltip) end)
        ItemRefTooltip:HookScript("OnHide", function() hidden(ItemRefTooltip) end)
        if ns.makeMinimapButton then ns.makeMinimapButton() end
        hookAuctionHouse()
        hookPosting()
        lastMoney = GetMoney()
        C_Timer.After(5, saveProfessions)
        C_Timer.After(6, queueHoldings)
    elseif event == "PLAYER_LOGOUT" then
        for _, tip in ipairs({ GameTooltip, ItemRefTooltip }) do
            local c = tracking[tip]
            finish(tip, c and c.hiddenAt)
        end
    elseif event == "AUCTION_HOUSE_SHOW" then
        ahOpenedItem = nil
        ahHouse = houseFaction()
        if ahHouse ~= UnitFactionGroup("player") then say("this is the " .. (ahHouse == "Neutral" and "neutral (goblin)" or ahHouse) .. " auction house: its prices are kept apart from yours.") end
    elseif event == "AUCTION_HOUSE_CLOSED" then
        ahOpenedItem = nil
    elseif event == "AUCTION_HOUSE_BROWSE_RESULTS_UPDATED" then
        onBrowse()
    elseif event == "AUCTION_HOUSE_BROWSE_RESULTS_ADDED" then
        onBrowse((...))
    elseif event == "COMMODITY_SEARCH_RESULTS_UPDATED" then
        onCommodity((...))
    elseif event == "ITEM_SEARCH_RESULTS_UPDATED" then
        onItemSearch((...))
    elseif event == "REPLICATE_ITEM_LIST_UPDATE" then
        if scanPending then waitForScan() end
    elseif event == "UNIT_SPELLCAST_SUCCEEDED" then
        onCast(...)
    elseif event == "COMMODITY_PRICE_UPDATED" then
        local _, total = ...
        if pendingCommodity then pendingCommodity.c = total end
    elseif event == "COMMODITY_PURCHASE_SUCCEEDED" then
        local c = pendingCommodity
        if c and c.c then ledger({ k = "ahbuy", i = c.i, n = C_Item.GetItemNameByID(c.i) or ("item " .. c.i), q = c.q, c = -c.c }) end
        pendingCommodity = nil
    elseif event == "AUCTION_HOUSE_PURCHASE_COMPLETED" or event == "ITEM_PURCHASED" then
        -- whichever comes first records it; the other finds nothing pending
        local b = pendingBid
        local arg = ...
        local itemID = event == "ITEM_PURCHASED" and arg or (b and b.i)
        local matches = b and (event == "ITEM_PURCHASED" or arg == b.id)
        if matches and itemID and not b.bid then
            ledger({ k = "ahbuy", i = itemID, n = C_Item.GetItemNameByID(itemID) or ("item " .. itemID), q = 1, c = -b.c })
        end
        if matches then pendingBid = nil end
    elseif event == "MAIL_SHOW" then
        mailOpen = true
        snapshotMail(true)
        queueHoldings()
    elseif event == "MAIL_INBOX_UPDATE" then
        if mailOpen then snapshotMail() queueHoldings() end
    elseif event == "MAIL_SEND_SUCCESS" then
        mailSent()
    elseif event == "MAIL_FAILED" then
        pendingSend = nil
    elseif event == "MAIL_CLOSED" then
        mailOpen = false
        invoices = {}
    elseif event == "PLAYER_MONEY" then
        onMoney()
        local mine = DB and DB.holdings and DB.holdings[UnitName("player") or ""]
        if mine then mine.gold = GetMoney() end
    elseif event == "BAG_UPDATE_DELAYED" then
        queueHoldings()
    elseif event == "BANKFRAME_OPENED" then
        bankOpen = true
        queueHoldings()
    elseif event == "BANKFRAME_CLOSED" then
        bankOpen = false
    elseif event == "AUCTION_HOUSE_AUCTION_CREATED" then
        local p = pendingPost
        pendingPost = nil
        if p then ledger({ k = "post", i = p.i, n = C_Item.GetItemNameByID(p.i) or ("item " .. p.i), q = p.q, c = 0, unit = p.unit }) end
    elseif event == "SKILL_LINES_CHANGED" then
        if DB then saveProfessions() end
    elseif event == "NEW_RECIPE_LEARNED" or event == "TRADE_SKILL_SHOW" or event == "TRADE_SKILL_LIST_UPDATE" then
        -- a profession window has the game's full list for it: a second look, after it fills
        if DB then queueCharacter(1) end
    elseif event == "TRAINER_SHOW" or event == "TRAINER_UPDATE" then
        -- the list fills a moment after the window opens; UPDATE comes often, so one read waits at a time
        if not trainerQueued then
            trainerQueued = true
            C_Timer.After(0.5, readTrainer)
        end
    elseif event == "MERCHANT_SHOW" or event == "MERCHANT_UPDATE" then
        merchantOpen = true
        C_Timer.After(0.2, readVendor)
    elseif event == "MERCHANT_CLOSED" then
        merchantOpen = false
    end
end)

-- /mco mem (27 Nov): what each part of the addon's data takes in game memory. The game's own number
-- (47 MB on 27 Nov) was well above what the saved file suggested, so each part is measured here: its
-- tables by copying them and seeing how much the copy takes, its text by adding up its strings (a
-- copy shares those). The copies are dropped after. Takes a second or so.
local function memoryReport()
    local function copyOf(v, depth)
        if type(v) ~= "table" or depth > 12 then return v end -- the data is never this deep: a loop
        local c = {}
        for k, x in pairs(v) do c[k] = copyOf(x, depth + 1) end
        return c
    end
    local function textOf(v, seen)
        if type(v) == "string" then
            if seen[v] then return 0 end
            seen[v] = true
            return #v + 25
        end
        if type(v) ~= "table" or seen[v] then return 0 end
        seen[v] = true
        local n = 0
        for k, x in pairs(v) do n = n + textOf(k, seen) + textOf(x, seen) end
        return n
    end
    local function measure(v)
        collectgarbage("collect")
        local before = collectgarbage("count")
        local c = copyOf(v, 0)
        local tables = collectgarbage("count") - before
        c = nil
        return tables * 1024 + textOf(v, {})
    end
    local parts = {}
    for k, v in pairs(DB) do
        if type(v) == "table" then parts[#parts + 1] = { "saved " .. tostring(k), measure(v) } end
    end
    if ns.pool then parts[#parts + 1] = { "everyone's prices (Market.lua)", measure(ns.pool) } end
    local data = 0
    for k, v in pairs(ns) do
        if type(v) == "table" and k ~= "DB" and k ~= "pool" and not v.GetObjectType then data = data + measure(v) end
    end
    parts[#parts + 1] = { "recipes, reagents and the rest (Data.lua)", data }
    collectgarbage("collect")
    UpdateAddOnMemoryUsage()
    local total = GetAddOnMemoryUsage("MindCollectorObserver") * 1024
    table.sort(parts, function(a, b) return a[2] > b[2] end)
    local counted = 0
    for _, p in ipairs(parts) do counted = counted + p[2] end
    say(string.format("memory: %.1f MB in all (the game's count, after clearing).", total / 1048576))
    for i, p in ipairs(parts) do
        if i <= 10 and p[2] >= 51200 then say(string.format("   %.1f MB  %s", p[2] / 1048576, p[1])) end
    end
    say(string.format("   %.1f MB  the rest: the window, code, and what the game hands the addon", math.max(0, total - counted) / 1048576))
end

SLASH_MINDCOLLECTOROBSERVER1 = "/mco"
SlashCmdList.MINDCOLLECTOROBSERVER = function(msg)
    local cmd, rest = (msg or ""):match("^%s*(%S*)%s*(.-)%s*$")
    cmd = cmd:lower()
    if cmd == "" then
        toggle()
    elseif cmd == "scan" then
        scan()
    elseif cmd == "why" then
        local s = DB.lastKey and DB.subjects[DB.lastKey]
        local e = s and s.events[#s.events]
        if not e or rest == "" then say("usage: /mco why <why you were looking at the last thing>") return end
        e.why = rest
        say(string.format("noted for %s: %s (the guess was: %s)", s.name or DB.lastKey, rest, e.g or "none"))
        refresh()
    elseif cmd == "clear" then
        if ns.clearPins then ns.clearPins() end
        say("map points cleared.")
    elseif cmd == "min" then
        local v = tonumber(rest)
        if v and v >= 0.5 then DB.minDwell = v say("a look now needs " .. v .. "s.") else say("usage: /mco min 2.5") end
    elseif cmd == "items" then
        if ns.itemSweep then ns.itemSweep(rest) end
    elseif cmd == "mem" then
        memoryReport()
    elseif cmd == "tip" then
        DB.tipOff = not DB.tipOff
        say("item tooltips " .. (DB.tipOff and "no longer show" or "now show") .. " auction house prices.")
    elseif cmd == "known" then
        -- what each character is recorded as knowing (1 Dec): checked now for this one
        saveCharacter()
        local names = {}
        for name in pairs(DB.chars or {}) do names[#names + 1] = name end
        table.sort(names)
        if #names == 0 then say("no characters recorded yet.") end
        for _, name in ipairs(names) do
            local c = DB.chars[name]
            local bits = {}
            for pid, p in pairs(c.profs or {}) do
                local n = select(2, (c.known and c.known[pid] or ""):gsub("%d+", ""))
                local of = ns.recipes and ns.recipes[pid] and #ns.recipes[pid]
                bits[#bits + 1] = string.format("%s %d: %d%s known", p.name or PROF_NAMES[pid] or pid, p.rank or 0, n, of and (" of " .. of) or "")
            end
            table.sort(bits)
            say(string.format("%s (%s): %s", name, c.at and shortDate(c.at) or "?", #bits > 0 and table.concat(bits, ", ") or "no professions"))
        end
        refresh()
    else
        say("/mco (window), /mco scan, /mco items (read every weapon and armour from the game, once a patch), /mco tip (prices on item tooltips on/off), /mco known (each character's recipes), /mco mem (memory used), /mco why <text>, /mco min <seconds>, /mco clear (map points)")
    end
end
