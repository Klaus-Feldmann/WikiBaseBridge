local wikibase = {}
local php
local source

function wikibase.setupInterface()
    wikibase.setupInterface = nil
    php = mw_interface
    mw_interface = nil
    source = require('mw.wbb')
    mw.wikibase = wikibase
    package.loaded['mw.wikibase'] = wikibase
end

-- Only confirmed misses are nil; unavailable data raises the native localized error.
local function read(get, ...)
    local ok, value = pcall(get, ...)
    if ok then return value end
    return nil
end

function wikibase.isValidEntityId(id) return source.isValidEntityId(id) end
function wikibase.getEntityIdForCurrentPage() return source.getEntityIdForCurrentPage() end
function wikibase.getEntityIdForTitle(title, site)
    if type(title) == 'string' then return source.getEntityIdForTitle(title, site) end
end
function wikibase.getGlobalSiteId() return source.getGlobalSiteId() end

-- Wikibase EntityAccessor trims PHP trim()'s default ASCII characters before
-- parsing IDs for entities, existence checks and statement retrieval.
-- Keep isValidEntityId and mw.wbb strict; only adapt the compatible entry points.
local function trimEntityId(id)
    if type(id) ~= 'string' then return id end
    return (id:gsub('^[ \t\n\r\v%z]+', ''):gsub('[ \t\n\r\v%z]+$', ''))
end

local function getRawEntity(id)
    id = id or wikibase.getEntityIdForCurrentPage()
    if not wikibase.isValidEntityId(id) then return nil end
    return source.getEntity(id)
end

local function term(entity, field, language, withFallback)
    local values = entity[field] or (field == 'labels' and (entity.lemmas or entity.representations or entity.glosses)) or {}
    language = language or mw.language.getContentLanguage().code
    local entry = values[language]
    if entry then
        return entry.value
    end
    if withFallback then
        for _, code in ipairs(mw.language.getFallbacksFor(language)) do
            if values[code] then
                return values[code].value
            end
        end
        return values.mul and values.mul.value or nil
    end
end

-- The local site is a virtual view only. Raw pairs()/next() still enumerate exactly the real Wikidata links.
local function localLink(entity)
    local name = source.getLocalTitle(entity.id)
    if not name then return nil end
    local link = entity.sitelinks and rawget(entity.sitelinks, source.getSourceSiteId())
    local inherited = {}
    for i, badge in ipairs(link and link.badges or {}) do inherited[i] = badge end
    return { site = wikibase.getGlobalSiteId(), title = name, badges = inherited }
end

local function sitelink(entity, site)
    if not site or site == wikibase.getGlobalSiteId() then return source.getLocalTitle(entity.id) end
    local link = entity.sitelinks and entity.sitelinks[site]
    return link and link.title or nil
end

local function badges(entity, site)
    site = site or wikibase.getGlobalSiteId()
    local link = site == wikibase.getGlobalSiteId() and localLink(entity) or entity.sitelinks and entity.sitelinks[site]
    return link and link.badges or {}
end

function wikibase.resolvePropertyId(property) return source.resolvePropertyId(property) end

local function statements(entity, property)
    local id = wikibase.resolvePropertyId(property)
    return entity.claims and entity.claims[id] or {}
end

local function bestStatements(entity, property)
    local preferred, normal = {}, {}
    for _, statement in ipairs(statements(entity, property)) do
        if statement.rank == 'preferred' then
            preferred[#preferred + 1] = statement
        elseif statement.rank == 'normal' or statement.rank == nil then
            normal[#normal + 1] = statement
        end
    end
    return #preferred > 0 and preferred or normal
end

local claimRanks = {
    RANK_TRUTH = 3,
    RANK_PREFERRED = 2,
    RANK_NORMAL = 1,
    RANK_DEPRECATED = 0,
}
local rankByName = {
    preferred = claimRanks.RANK_PREFERRED,
    normal = claimRanks.RANK_NORMAL,
    deprecated = claimRanks.RANK_DEPRECATED,
}
wikibase.entity = { claimRanks = claimRanks }

local function formatPropertyValues(entity, property, acceptableRanks)
    local id = wikibase.resolvePropertyId(property)
    if not id then
        return { label = property }
    end

    local accepted = {}
    for _, rank in ipairs(acceptableRanks or { claimRanks.RANK_TRUTH }) do
        accepted[rank] = true
    end
    local best = {}
    if accepted[claimRanks.RANK_TRUTH] then
        for _, statement in ipairs(bestStatements(entity, id)) do
            best[statement] = true
        end
    end

    local values = {}
    for _, statement in ipairs(statements(entity, id)) do
        local snak = statement.mainsnak
        if snak and (best[statement] or accepted[rankByName[statement.rank or 'normal']]) then
            local data = snak.datavalue
            local value
            if snak.snaktype == 'value' and data and data.type == 'string' then
                -- URLs and external identifiers remain text in this API.
                value = data.value
            elseif snak.snaktype == 'somevalue' or snak.snaktype == 'novalue' then
                value = source.renderSnak(snak)
            else
                value = source.renderSnak(snak)
            end
            if type(value) == 'string' and value ~= '' then
                values[#values + 1] = mw.text.nowiki(value)
            end
        end
    end

    local label = property == id and read(wikibase.getLabel, id) or property
    local separator = #values > 1 and mw.message.new('comma-separator'):inContentLanguage():plain() or ''
    return { value = table.concat(values, separator), label = label }
end

local entityMethods = {
    getId = function(self) return self.id end,
    getType = function(self) return self.type or (self.id:find('-F',1,true) and 'form' or self.id:find('-S',1,true) and 'sense') end,
    getLabel = function(self, language) return term(self, 'labels', language, true) end,
    getDescription = function(self, language) return term(self, 'descriptions', language, true) end,
    getSitelink = sitelink,
    getBadges = badges,
    getAllStatements = statements,
    getBestStatements = bestStatements,
    formatPropertyValues = formatPropertyValues,
}

function wikibase.getEntity(id)
    local entity = getRawEntity(trimEntityId(id))
    if not entity then return nil end
    if entity.sitelinks then
        setmetatable(entity.sitelinks, { __index = function(t, key)
            if key == wikibase.getGlobalSiteId() then return localLink(entity) end
        end })
    end
    return setmetatable(entity, { __index = entityMethods })
end

function wikibase.entityExists(id)
    id = trimEntityId(id)
    return wikibase.isValidEntityId(id) and getRawEntity(id) ~= nil
end

function wikibase.getLabel(id)
    local entity = getRawEntity(id)
    return entity and term(entity, 'labels', nil, true) or nil
end

function wikibase.getLabelByLang(id, language)
    local entity = getRawEntity(id)
    return entity and term(entity, 'labels', language, false) or nil
end

function wikibase.getDescription(id)
    local entity = getRawEntity(id)
    return entity and term(entity, 'descriptions', nil, true) or nil
end

function wikibase.getDescriptionByLang(id, language)
    local entity = getRawEntity(id)
    return entity and term(entity, 'descriptions', language, false) or nil
end

function wikibase.getSitelink(id, site)
    local entity = getRawEntity(id)
    return entity and sitelink(entity, site) or nil
end

function wikibase.getBadges(id, site)
    local entity = getRawEntity(id)
    return entity and badges(entity, site) or {}
end

function wikibase.getAllStatements(id, property)
    local entity = getRawEntity(trimEntityId(id))
    return entity and statements(entity, property) or {}
end

function wikibase.getBestStatements(id, property)
    local entity = getRawEntity(trimEntityId(id))
    return entity and bestStatements(entity, property) or {}
end

function wikibase.renderSnak(snak)
    return mw.text.nowiki(source.renderSnak(snak))
end

wikibase.label = wikibase.getLabel
wikibase.description = wikibase.getDescription
wikibase.sitelink = wikibase.getSitelink

return wikibase
