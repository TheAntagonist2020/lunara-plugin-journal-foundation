const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const file = require('node:path').join(__dirname, '../assets/desk/desk-state.js');
test('the desk protects publish actions and draft-specific revisions', () => {
  assert.ok(fs.existsSync(file), 'Journal Desk state module must exist');
  const desk = require(file);
  const base = { title:'Draft', content:'<p>Original</p>', excerpt:'Summary', seo:'SEO', deck:'Deck' };
  assert.equal(desk.canPublish({dirty:true,valid:true,enabled:true,permitted:true,busy:false}), false);
  assert.equal(desk.canPublish({dirty:false,valid:false,enabled:true,permitted:true,busy:false}), false);
  assert.equal(desk.canPublish({dirty:false,valid:true,enabled:false,permitted:true,busy:false}), false);
  assert.equal(desk.canPublish({dirty:false,valid:true,enabled:true,permitted:true,busy:false}), true);
  assert.equal(desk.canPublish({dirty:false,awaitingReadback:true,valid:true,enabled:true,permitted:true,busy:false}), false);
  assert.equal(desk.isDirty(base, {...base, seo:'Revised SEO'}), true);
  assert.equal(desk.canApplyCandidate({draftId:10,input:base}, 11, base), false);
  assert.equal(desk.canApplyCandidate({draftId:10,input:base}, 10, {...base,title:'Changed'}), false);
  assert.equal(desk.canApplyCandidate({draftId:10,input:base}, 10, base), true);
  assert.equal(desk.safeUrl('javascript:alert(1)'), '');
  assert.equal(desk.safeUrl('https://example.com/story'), 'https://example.com/story');
  assert.equal(desk.safeUrl('//example.com/story'), '');
  assert.equal(desk.escapeHtml('<img onerror="x">'), '&lt;img onerror=&quot;x&quot;&gt;');
  const body = desk.saveBody(base, 'revision-1');
  assert.equal(body.expected_revision, 'revision-1');
  assert.equal(body.acf.journal_seo_description, 'SEO');
  assert.equal(Object.hasOwn(body, 'status'), false);
  assert.equal(desk.visibleDrafts([{id:1,journal_status:'rejected'},{id:2,journal_status:'draft'}]).length,1);
});

test('image replacement preserves writing and makes the draft unsaved', () => {
  const desk = require(file);
  const base = desk.fromWorkspace({title:'Draft', content:'<p>Unsaved writing</p>', featured_media:9, image:{url:'https://example.com/old.jpg'}, acf:{journal_image_credit:'Old credit',journal_image_alt:'Old alt'}});
  assert.equal(base.imageId,9);
  const next = desk.chooseImage(base,{id:15,url:'https://example.com/new.jpg',alt:'New alt'});
  assert.equal(next.content,'<p>Unsaved writing</p>');
  assert.equal(next.imageId,15);
  assert.equal(next.imageCredit,'');
  assert.equal(next.imageAlt,'New alt');
  assert.equal(desk.isDirty(base,next),true);
  assert.deepEqual(desk.chooseImage(next,{id:15,url:'https://example.com/new.jpg',alt:'Other'}),next);
  const body=desk.saveBody(next,'rev');
  assert.equal(body.featured_media,15);
  assert.equal(body.acf.journal_image_source_url,'https://example.com/new.jpg');
  assert.equal(body.acf.journal_image_credit,'');
  assert.equal(body.acf.journal_image_alt,'New alt');
  assert.equal(desk.isDirty(base,{...base,imageAlt:'Edited alt'}),true);
  assert.equal(desk.isDirty(base,{...base,imageCredit:'Edited credit'}),true);
});

test('per-slot framing and crop results track dirty state cleanly without leaking cache payloads', () => {
  const desk = require(file);
  const base = desk.fromWorkspace({
    title: 'Draft',
    content: '<p>Story</p>',
    featured_media: 9,
    image: { url: 'https://example.com/old.jpg', width: 1600, height: 900 },
    framing: { focal_x: 50, focal_y: 30, zoom: 100, fit: 'cover', slots: {}, crops: {} },
  });
  assert.equal(desk.isDirty(base, { ...base }), false);

  const cardEdit = desk.applyFramingUpdate(base, { focal_x: 20, focal_y: 70, zoom: 125, fit: 'contain' }, 'card');
  assert.equal(desk.isDirty(base, cardEdit), true);
  assert.equal(cardEdit.framing.focal_x, 50, 'Card slot override must not overwrite hero global focal point');
  assert.equal(desk.effectiveSlotFraming(cardEdit, 'card').focal_x, 20);
  assert.equal(desk.effectiveSlotFraming(cardEdit, 'card').fit, 'contain');

  const heroEdit = desk.applyFramingUpdate(cardEdit, { focal_x: 35, focal_y: 25, zoom: 140 }, 'journal_hero');
  assert.equal(heroEdit.framing.focal_x, 35, 'Hero slot edit must sync global focal_x');
  assert.equal(heroEdit.framing.zoom, 140);

  const afterCrop = desk.applyCropResult(heroEdit, {
    slot: 'journal_hero',
    crop: {
      url: 'https://example.com/crop-16x9.jpg',
      width: 1200,
      height: 675,
      source_width: 1600,
      source_height: 900,
      aspect: '16:9',
      focal_x: 35,
      focal_y: 25,
      zoom: 140,
      fit: 'cover',
    },
    crops: {
      '16:9': { url: 'https://example.com/crop-16x9.jpg', width: 1200, height: 675, source_width: 1600, source_height: 900, aspect: '16:9' },
    },
  }, 'journal_hero');
  assert.equal(afterCrop.framing.slots.journal_hero.crop_url, 'https://example.com/crop-16x9.jpg');
  assert.equal(afterCrop.framing.crops['16:9'].width, 1200);

  const savedPayload = desk.saveBody(afterCrop, 'rev-2');
  assert.equal(savedPayload.framing.focal_x, 35);
  assert.equal(savedPayload.framing.slots.card.fit, 'contain');
  assert.equal(Object.hasOwn(savedPayload.framing, 'crops'), false, 'saveBody must omit read-only attachment crops cache');

  const swapped = desk.chooseImage(afterCrop, { id: 15, url: 'https://example.com/new.jpg', width: 1000, height: 800, crops: {} });
  assert.deepEqual(swapped.framing.slots, {}, 'Picking a new image must clear prior post slot overrides');
  assert.equal(swapped.imageWidth, 1000);
});

