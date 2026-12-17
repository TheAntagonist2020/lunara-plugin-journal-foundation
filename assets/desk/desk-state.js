(function (root, factory) {
  const api = factory();
  if (typeof module === 'object' && module.exports) module.exports = api;
  else root.LunaraDeskState = api;
})(typeof globalThis !== 'undefined' ? globalThis : this, function () {
  'use strict';
  const fields = ['title', 'content', 'excerpt', 'seo', 'deck', 'imageId', 'imageCredit', 'imageAlt', 'imageSource'];
  const ALLOWED_SLOTS = ['hero_banner', 'card', 'journal_hero', 'context_shot', 'visual_evidence', 'thematic_echo', 'featured', 'mobile_portrait'];
  const ASPECT_MAP = {'16:9':'16:9','16-9':'16:9','16x9':'16:9','4:3':'4:3','4-3':'4:3','4x3':'4:3','3:4':'3:4','3-4':'3:4','3x4':'3:4','2:3':'2:3','2-3':'2:3','2x3':'2:3','1:1':'1:1','1-1':'1:1','1x1':'1:1','custom':'custom'};

  function escapeHtml(value) {
    return String(value == null ? '' : value).replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
  }
  function safeUrl(value) {
    try { const url = new URL(String(value)); return ['http:', 'https:'].includes(url.protocol) && !url.username && !url.password ? url.href : ''; }
    catch (_) { return ''; }
  }
  function clampInt(value, min, max, fallback) {
    if (value === null || value === undefined || value === '') return fallback;
    const n = Number(value);
    if (!Number.isFinite(n)) return fallback;
    return Math.max(min, Math.min(max, Math.round(n)));
  }
  function normalizeFit(value) {
    const v = String(value == null ? '' : value).trim().toLowerCase();
    return v === 'contain' || v === 'full' ? 'contain' : 'cover';
  }
  function normalizeAspect(value, fallback) {
    const key = String(value == null ? '' : value).trim().toLowerCase();
    return ASPECT_MAP[key] || fallback || '16:9';
  }
  function defaultAspectForSlot(slot) {
    if (slot === 'card' || slot === 'context_shot' || slot === 'visual_evidence') return '4:3';
    if (slot === 'mobile_portrait') return '3:4';
    if (slot === 'thematic_echo') return '2:3';
    return '16:9';
  }
  function normalizeCropRect(rect) {
    if (!rect || typeof rect !== 'object') return undefined;
    const x = Number(rect.x), y = Number(rect.y), w = Number(rect.w), h = Number(rect.h);
    if (![x, y, w, h].every(Number.isFinite) || w < 1 || h < 1) return undefined;
    return {x:Math.max(0, Math.round(x)), y:Math.max(0, Math.round(y)), w:Math.max(1, Math.round(w)), h:Math.max(1, Math.round(h))};
  }
  function normalizeCropRecord(crop) {
    if (!crop || typeof crop !== 'object') return null;
    const url = safeUrl(crop.url || '');
    const srcW = Math.max(0, Number(crop.source_width) || 0);
    const srcH = Math.max(0, Number(crop.source_height) || 0);
    let width = Math.max(0, Number(crop.width) || 0);
    let height = Math.max(0, Number(crop.height) || 0);
    if (srcW > 0 && width > srcW) width = srcW;
    if (srcH > 0 && height > srcH) height = srcH;
    if (!url || width < 1 || height < 1) return null;
    const out = {
      url, width, height, source_width:srcW, source_height:srcH,
      aspect:normalizeAspect(crop.aspect, '16:9'),
      slot:ALLOWED_SLOTS.includes(crop.slot) ? crop.slot : '',
      focal_x:clampInt(crop.focal_x, 0, 100, 50),
      focal_y:clampInt(crop.focal_y, 0, 100, 30),
      zoom:clampInt(crop.zoom, 100, 160, 100),
      fit:normalizeFit(crop.fit),
    };
    const rect = normalizeCropRect(crop.crop_rect);
    if (rect) out.crop_rect = rect;
    return out;
  }
  function normalizeCrops(raw) {
    const out = {};
    if (!raw || typeof raw !== 'object' || Array.isArray(raw)) return out;
    Object.keys(raw).forEach(k => {
      const key = ASPECT_MAP[String(k).toLowerCase()] || (ALLOWED_SLOTS.includes(k) ? k : '');
      if (!key) return;
      const rec = normalizeCropRecord(raw[k]);
      if (rec) out[key] = rec;
    });
    return out;
  }
  function normalizeSlotEntry(entry, slot) {
    const src = entry && typeof entry === 'object' ? entry : {};
    const out = {
      focal_x:clampInt(src.focal_x, 0, 100, 50),
      focal_y:clampInt(src.focal_y, 0, 100, 30),
      zoom:clampInt(src.zoom, 100, 160, 100),
      fit:normalizeFit(src.fit),
      aspect:normalizeAspect(src.aspect, defaultAspectForSlot(slot)),
    };
    if (Number(src.attachment_id) > 0) out.attachment_id = Number(src.attachment_id);
    const rect = normalizeCropRect(src.crop_rect);
    if (rect) out.crop_rect = rect;
    const cropUrl = safeUrl(src.crop_url || '');
    if (cropUrl) {
      out.crop_url = cropUrl;
      out.crop_width = Math.max(0, Number(src.crop_width) || 0);
      out.crop_height = Math.max(0, Number(src.crop_height) || 0);
    }
    return out;
  }
  function normalizeSlots(raw) {
    const out = {};
    if (!raw || typeof raw !== 'object' || Array.isArray(raw)) return out;
    Object.keys(raw).forEach(slot => {
      if (ALLOWED_SLOTS.includes(slot) && raw[slot] && typeof raw[slot] === 'object') {
        out[slot] = normalizeSlotEntry(raw[slot], slot);
      }
    });
    return out;
  }
  function normalizeFraming(raw) {
    const src = raw && typeof raw === 'object' ? raw : {};
    return {
      focal_x:clampInt(src.focal_x, 0, 100, 50),
      focal_y:clampInt(src.focal_y, 0, 100, 30),
      zoom:clampInt(src.zoom, 100, 160, 100),
      fit:normalizeFit(src.fit),
      slots:normalizeSlots(src.slots),
      crops:normalizeCrops(src.crops),
    };
  }
  function serializeFraming(raw) {
    const f = normalizeFraming(raw);
    return {focal_x:f.focal_x, focal_y:f.focal_y, zoom:f.zoom, fit:f.fit, slots:f.slots};
  }
  function stableStringify(val) {
    if (Array.isArray(val)) return '[' + val.map(stableStringify).join(',') + ']';
    if (val && typeof val === 'object') {
      return '{' + Object.keys(val).sort().map(k => JSON.stringify(k) + ':' + stableStringify(val[k])).join(',') + '}';
    }
    return JSON.stringify(val);
  }
  function framingEquals(a, b) {
    if (!a && !b) return true;
    return stableStringify(serializeFraming(a)) === stableStringify(serializeFraming(b));
  }
  function effectiveSlotFraming(draft, slot) {
    const f = normalizeFraming(draft && draft.framing);
    const s = ALLOWED_SLOTS.includes(slot) ? slot : 'journal_hero';
    if (f.slots && f.slots[s]) return {...f.slots[s]};
    return {focal_x:f.focal_x, focal_y:f.focal_y, zoom:f.zoom, fit:f.fit, aspect:defaultAspectForSlot(s)};
  }
  function applyFramingUpdate(draft, patch, slot) {
    const base = draft || {};
    const f = normalizeFraming(base.framing);
    const s = ALLOWED_SLOTS.includes(slot) ? slot : 'journal_hero';
    const current = effectiveSlotFraming(base, s);
    const nextSlot = normalizeSlotEntry({...current, ...(patch || {}), ...(Number(base.imageId) > 0 ? {attachment_id:Number(base.imageId)} : {})}, s);
    const nextSlots = {...f.slots, [s]:nextSlot};
    const syncGlobal = !slot || s === 'journal_hero' || s === 'hero_banner';
    const nextFraming = {
      focal_x:syncGlobal ? nextSlot.focal_x : f.focal_x,
      focal_y:syncGlobal ? nextSlot.focal_y : f.focal_y,
      zoom:syncGlobal ? nextSlot.zoom : f.zoom,
      fit:syncGlobal ? nextSlot.fit : f.fit,
      slots:nextSlots,
      crops:f.crops,
    };
    return {...base, framing:nextFraming};
  }
  function applyCropResult(draft, response, slot) {
    const base = draft || {};
    const f = normalizeFraming(base.framing);
    const res = response && typeof response === 'object' ? response : {};
    const targetSlot = ALLOWED_SLOTS.includes(res.slot) ? res.slot : (ALLOWED_SLOTS.includes(slot) ? slot : 'journal_hero');
    const mergedCrops = {...f.crops, ...normalizeCrops(res.crops)};
    const crop = normalizeCropRecord(res.crop);
    if (crop) {
      mergedCrops[crop.aspect || targetSlot] = crop;
    }
    const current = effectiveSlotFraming(base, targetSlot);
    const updatedSlot = normalizeSlotEntry({
      ...current,
      ...(crop ? {
        focal_x:crop.focal_x,
        focal_y:crop.focal_y,
        zoom:crop.zoom,
        fit:crop.fit,
        aspect:crop.aspect,
        crop_url:crop.url,
        crop_width:crop.width,
        crop_height:crop.height,
        ...(crop.crop_rect ? {crop_rect:crop.crop_rect} : {}),
      } : {}),
      ...(Number(base.imageId) > 0 ? {attachment_id:Number(base.imageId)} : {}),
    }, targetSlot);
    const syncGlobal = targetSlot === 'journal_hero' || targetSlot === 'hero_banner';
    return {
      ...base,
      framing:{
        focal_x:syncGlobal ? updatedSlot.focal_x : f.focal_x,
        focal_y:syncGlobal ? updatedSlot.focal_y : f.focal_y,
        zoom:syncGlobal ? updatedSlot.zoom : f.zoom,
        fit:syncGlobal ? updatedSlot.fit : f.fit,
        slots:{...f.slots, [targetSlot]:updatedSlot},
        crops:mergedCrops,
      },
    };
  }
  function isDirty(a, b) {
    return fields.some(key => String(a && a[key] || '') !== String(b && b[key] || '')) || !framingEquals(a && a.framing, b && b.framing);
  }
  function canPublish(state) { return Boolean(!state.dirty && !state.awaitingReadback && state.valid && state.enabled && state.permitted && !state.busy); }
  function canApplyCandidate(candidate, draftId, draft) { return Boolean(candidate && candidate.draftId === draftId && !isDirty(candidate.input, draft)); }
  function fromWorkspace(workspace) {
    const acf = workspace.acf || {};
    const img = workspace.image || {};
    const rawFraming = workspace.framing || img.framing || {};
    const framing = normalizeFraming({...rawFraming, crops:rawFraming.crops || img.crops || {}});
    return {
      title:workspace.title || '', content:workspace.content || '', excerpt:workspace.excerpt || '',
      seo:acf.journal_seo_description || '', deck:acf.journal_deck || '',
      imageId:Number(workspace.featured_media)||0, imageUrl:safeUrl(img.url),
      imageWidth:Number(img.width)||0, imageHeight:Number(img.height)||0,
      imageSource:acf.journal_image_source_url || '', imageCredit:acf.journal_image_credit || '',
      imageAlt:acf.journal_image_alt || img.alt_text || '',
      framing,
    };
  }
  function saveBody(draft, revision) {
    return {
      expected_revision:revision, title:draft.title, content:draft.content, excerpt:draft.excerpt,
      ...(draft.imageId?{featured_media:draft.imageId}:{}),
      ...(draft.framing?{framing:serializeFraming(draft.framing)}:{}),
      acf:{journal_seo_description:draft.seo, journal_deck:draft.deck, journal_image_credit:draft.imageCredit||'', journal_image_alt:draft.imageAlt||'', journal_image_source_url:draft.imageSource||''},
    };
  }
  function chooseImage(draft, image) {
    if (draft.imageId === image.id) return {...draft};
    const imgFraming = image && image.framing && image.framing.has_custom ? image.framing : {};
    const framing = normalizeFraming({
      focal_x:imgFraming.focal_x !== undefined ? imgFraming.focal_x : 50,
      focal_y:imgFraming.focal_y !== undefined ? imgFraming.focal_y : 30,
      zoom:imgFraming.zoom !== undefined ? imgFraming.zoom : 100,
      fit:imgFraming.fit !== undefined ? imgFraming.fit : 'cover',
      slots:{},
      crops:image && image.crops ? image.crops : {},
    });
    return {
      ...draft,
      imageId:image.id, imageUrl:safeUrl(image.url),
      imageWidth:Number(image.width)||0, imageHeight:Number(image.height)||0,
      imageSource:safeUrl(image.url), imageCredit:'', imageAlt:image.alt||'',
      framing,
    };
  }
  function visibleDrafts(drafts) { return (drafts || []).filter(draft => draft.journal_status !== 'rejected'); }
  function voiceFlags(content, headline, banned) {
    const text = String(content || '').replace(/<[^>]*>/g, ' ');
    const flags = [];
    const phrases = [...new Set([...(banned || []), 'that matters because', 'this matters because', 'that uncertainty is the point', 'for context', 'notably'])];
    const found = phrases.filter(phrase => phrase && text.toLowerCase().includes(String(phrase).toLowerCase())).slice(0,5);
    if (found.length) flags.push('Check familiar phrasing: ' + found.map(p => '“' + p + '”').join(', ') + '.');
    if (/\b(new power play|fighting its own fan base|changes everything|game.chang|unprecedented)\b/i.test(headline || '')) flags.push('Check that the headline’s claim is supported by the reporting.');
    if (!/<a\s[^>]*href=/i.test(content || '')) flags.push('Check source attribution in the article. The source list below is kept separately.');
    return flags;
  }
  // Pitches (Lunara Dispatch 3.3.0 pitch gate): the Desk's decision state.
  function pendingPitches(pitches) { return (pitches || []).filter(p => p && p.status === 'pending'); }
  function togglePitchCall(calls, id, call) {
    const next = {...calls};
    if (next[id] === call) delete next[id]; else if (call === 'write' || call === 'pass') next[id] = call;
    return next;
  }
  function passRemaining(pending, calls) {
    const next = {...calls};
    pending.forEach(p => { if (!next[p.id]) next[p.id] = 'pass'; });
    return next;
  }
  function pitchCallCount(calls) { return Object.keys(calls || {}).length; }
  function pitchDecisionBody(pending, calls, angles) {
    const open = new Set(pending.map(p => p.id));
    const write = [], pass = [], notes = {};
    Object.keys(calls || {}).forEach(id => {
      if (!open.has(id)) return;
      if (calls[id] === 'write') { write.push(id); const note = String(angles && angles[id] || '').trim(); if (note) notes[id] = note.slice(0, 600); }
      else if (calls[id] === 'pass') pass.push(id);
    });
    return {write, pass, angles: notes};
  }
  function scheduleIso(value, now) {
    const match = /^(\d{4})-(\d{2})-(\d{2})T(\d{2}):(\d{2})$/.exec(String(value || ''));
    if (!match) return '';
    const date = new Date(value);
    if (!Number.isFinite(date.getTime()) || date.getFullYear() !== Number(match[1]) || date.getMonth() + 1 !== Number(match[2]) || date.getDate() !== Number(match[3]) || date.getHours() !== Number(match[4]) || date.getMinutes() !== Number(match[5]) || date.getTime() <= (now === undefined ? Date.now() : now)) return '';
    return date.toISOString();
  }
  function storyDecisionBody(story, call, angle) {
    if (!story || !story.id || story.covered || story.status !== 'pending' || !['write', 'pass'].includes(call)) return null;
    const id = String(story.id), note = String(angle || '').trim().slice(0,600);
    return {write:call === 'write' ? [id] : [], pass:call === 'pass' ? [id] : [], angles:call === 'write' && note ? {[id]:note} : {}};
  }
  return {
    normalizeFraming, serializeFraming, framingEquals, effectiveSlotFraming, applyFramingUpdate, applyCropResult,
    scheduleIso, storyDecisionBody, pendingPitches, togglePitchCall, passRemaining, pitchCallCount, pitchDecisionBody,
    chooseImage, escapeHtml, safeUrl, isDirty, canPublish, canApplyCandidate, fromWorkspace, saveBody, visibleDrafts, voiceFlags
  };
});
