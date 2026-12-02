const test=require('node:test');
const assert=require('node:assert/strict');
const {JSDOM}=require('jsdom');
const fs=require('node:fs');
const path=require('node:path');

const script=fs.readFileSync(path.join(__dirname,'../assets/admin/journal-meta-box.js'),'utf8');

// The markup the PHP box draws, cut down to the parts the script reads.
function sourceRow(index){
  return `<fieldset data-lunara-jmb-source><legend>Source <span data-lunara-jmb-source-number></span></legend>
    <label for="lunara-jmb-source-${index}-source_url">Source URL</label>
    <input type="url" id="lunara-jmb-source-${index}-source_url" name="lunara_journal_fields[journal_source_items][${index}][source_url]" value="">
    <textarea id="lunara-jmb-source-${index}-source_excerpt" name="lunara_journal_fields[journal_source_items][${index}][source_excerpt]"></textarea>
    <button type="button" data-lunara-jmb-remove-source>Remove source</button></fieldset>`;
}
function boot({rows=1,maxRows=6,storage=null}={}){
  const tabs=['editorial','sources','validation'];
  const html=`<form><div class="lunara-jmb" data-lunara-jmb>
    <div role="tablist">${tabs.map(id=>`<button type="button" role="tab" data-lunara-jmb-tab="${id}">${id}</button>`).join('')}</div>
    ${tabs.map(id=>`<section role="tabpanel" data-lunara-jmb-panel="${id}">${id==='sources'?`
      <div data-lunara-jmb-sources data-max-rows="${maxRows}">
        <div data-lunara-jmb-source-rows>${Array.from({length:rows},(_,i)=>sourceRow(i)).join('')}</div>
        <button type="button" data-lunara-jmb-add-source>Add Source</button>
        <template data-lunara-jmb-source-template>${sourceRow('__INDEX__')}</template>
      </div>`:''}</section>`).join('')}
  </div></form>`;
  const dom=new JSDOM(html,{url:'https://example.com/wp-admin/post.php?post=42&action=edit',runScripts:'outside-only'});
  const w=dom.window;
  if(storage){w.sessionStorage.setItem('lunaraJournalMetaBoxTab',storage);}
  w.eval(script);
  const d=w.document;
  return {w,d,
    panel:id=>d.querySelector(`[data-lunara-jmb-panel="${id}"]`),
    tab:id=>d.querySelector(`[data-lunara-jmb-tab="${id}"]`),
    add:d.querySelector('[data-lunara-jmb-add-source]'),
    rows:()=>Array.from(d.querySelectorAll('[data-lunara-jmb-source-rows] [data-lunara-jmb-source]')),
    posted:()=>Array.from(new w.FormData(d.querySelector('form')).keys())};
}

test('tabs show one field group at a time and remember the choice',()=>{
  const box=boot();
  assert.ok(box.d.querySelector('[data-lunara-jmb]').classList.contains('is-enhanced'));
  assert.equal(box.panel('editorial').hidden,false);
  assert.equal(box.panel('sources').hidden,true);
  assert.equal(box.tab('editorial').getAttribute('aria-selected'),'true');
  box.tab('sources').click();
  assert.equal(box.panel('editorial').hidden,true);
  assert.equal(box.panel('sources').hidden,false);
  assert.equal(box.tab('sources').getAttribute('aria-selected'),'true');
  assert.equal(box.tab('editorial').getAttribute('tabindex'),'-1');
  assert.equal(box.w.sessionStorage.getItem('lunaraJournalMetaBoxTab'),'sources');
  box.tab('sources').dispatchEvent(new box.w.KeyboardEvent('keydown',{key:'ArrowRight',bubbles:true}));
  assert.equal(box.panel('validation').hidden,false,'arrow keys move between tabs');
  assert.equal(box.d.activeElement,box.tab('validation'));
});

test('the remembered tab opens after a save reloads the screen, and an unknown one is ignored',()=>{
  assert.equal(boot({storage:'validation'}).panel('validation').hidden,false);
  const box=boot({storage:'no-such-tab'});
  assert.equal(box.panel('editorial').hidden,false);
});

test('add source copies the template into a row with its own field names',()=>{
  const box=boot({rows:1});
  box.add.click();box.add.click();
  const rows=box.rows();
  assert.equal(rows.length,3);
  const names=box.posted().filter(name=>name.endsWith('[source_url]'));
  assert.equal(names.length,3,'every row posts its own source URL; the template posts nothing');
  assert.equal(new Set(names).size,3,'no two rows share a field name');
  assert.ok(names.every(name=>!name.includes('__INDEX__')));
  const added=rows[2];
  assert.equal(added.querySelector('label').getAttribute('for'),added.querySelector('input').id,'the copied label still points at its input');
  assert.deepEqual(rows.map(row=>row.querySelector('[data-lunara-jmb-source-number]').textContent),['1','2','3']);
  assert.equal(box.d.activeElement,added.querySelector('input'));
});

test('the editor stops at the row limit and frees a slot when a row is removed',()=>{
  const box=boot({rows:5,maxRows:6});
  assert.equal(box.add.disabled,false);
  box.add.click();
  assert.equal(box.rows().length,6);
  assert.equal(box.add.disabled,true);
  box.add.click();
  assert.equal(box.rows().length,6,'a seventh row is never added');
  box.rows()[0].querySelector('[data-lunara-jmb-remove-source]').click();
  assert.equal(box.rows().length,5);
  assert.equal(box.add.disabled,false);
  assert.deepEqual(box.rows().map(row=>row.querySelector('[data-lunara-jmb-source-number]').textContent),['1','2','3','4','5']);
  assert.equal(box.posted().filter(name=>name.endsWith('[source_url]')).length,5,'a removed row is not posted');
});

test('every row can be removed, and an entry that already holds more rows keeps its own limit',()=>{
  const empty=boot({rows:1});
  empty.rows()[0].querySelector('[data-lunara-jmb-remove-source]').click();
  assert.equal(empty.rows().length,0);
  assert.equal(empty.posted().filter(name=>name.includes('journal_source_items')).length,0);
  const full=boot({rows:8,maxRows:8});
  assert.equal(full.rows().length,8);
  assert.equal(full.add.disabled,true);
});
