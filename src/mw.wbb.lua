local p = {}
local cache = {}
local php

function p.setupInterface()
    p.setupInterface = nil
    php = mw_interface
    mw_interface = nil
    mw.wbb = p
    package.loaded['mw.wbb'] = p
end

local function unwrap(result)
    if not result.ok then error(result.message, 3) end
    return result.value
end

local function copy(value)
    if type(value) ~= 'table' then return value end
    local result = {}
    for key, item in pairs(value) do result[key] = copy(item) end
    return result
end

function p.isValidEntityId(id)
    if type(id) ~= 'string' then return false end
    local root, child = id:match('^(L[1-9]%d*)%-[FS]([1-9]%d*)$')
    if root then return #root <= 17 and #child <= 16 end
    return #id <= 17 and id:match('^[QPL][1-9]%d*$') ~= nil
end

function p.getEntityIdForCurrentPage() return unwrap(php.currentId()) end
function p.getEntityIdForTitle(title, site) return unwrap(php.titleId(title, site)) end
function p.getGlobalSiteId() return php.localSite() end
function p.getSourceSiteId() return php.sourceSite() end
function p.getLocalTitle(id) return unwrap(php.localTitle(id)) end

function p.getEntity(id)
    if id == nil or id == '' then id = p.getEntityIdForCurrentPage() end
    if id == nil then return nil end
    if not p.isValidEntityId(id) then error('Invalid Wikidata entity ID: ' .. tostring(id), 2) end
    if cache[id] ~= nil then return cache[id] ~= false and copy(cache[id]) or nil end
    local entity = unwrap(php.entity(id))
    if not entity then cache[id] = false; return nil end
    cache[id] = copy(entity)
    cache[entity.id] = cache[id]
    return copy(entity)
end

function p.entityExists(id) return p.getEntity(id) ~= nil end
function p.resolvePropertyId(property)
    if p.isValidEntityId(property) and property:sub(1,1) == 'P' then return property end
    return nil
end

local function term(id, field, language)
    local entity = p.getEntity(id)
    local values = entity and entity[field]
    if field == 'labels' and entity and not values then
        values = entity.lemmas or entity.representations or entity.glosses
    end
    local entry = values and values[language]
    return type(entry) == 'table' and entry.value or nil
end
function p.getLabelByLang(id, language) return term(id, 'labels', language) end
function p.getDescriptionByLang(id, language) return term(id, 'descriptions', language) end
function p.getLabel(id) return p.getLabelByLang(id, mw.language.getContentLanguage().code) end
p.label = p.getLabel
function p.getDescription(id) return p.getDescriptionByLang(id, mw.language.getContentLanguage().code) end
function p.getSitelink(id, site)
    local entity = p.getEntity(id)
    if not entity then return nil end
    if not site or site == p.getGlobalSiteId() then return p.getLocalTitle(entity.id) end
    local link = entity.sitelinks and entity.sitelinks[site]
    return link and link.title or nil
end
p.sitelink = p.getSitelink
function p.renderSnak(snak) return unwrap(php.renderSnak(snak)) end
return p
