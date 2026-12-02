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
    ${tabs.map(id=>`<section role="tabpanel" data-lunara-jmb-panel="${id}">${id==='editorial'?`
      <input type="hidden" name="lunara_journal_fields[_shown][journal_kicker]" value="digest">
      <input type="text" id="lunara-jmb-journal_kicker" name="lunara_journal_fields[journal_kicker]" value="Trailer Watch">
      <p data-lunara-jmb-length="10" data-lunara-jmb-length-for="lunara-jmb-journal_kicker">Recommended length: up to 10 characters.</p>
      <input type="hidden" name="lunara_journal_fields[journal_bridge_locked]" value="0">
      <input type="checkbox" id="lunara-jmb-journal_bridge_locked" name="lunara_journal_fields[journal_bridge_locked]" value="1">
      <input type="hidden" name="lunara_journal_fields[_primary_section_shown]" value="3">
      <select id="lunara-jmb-journal_primary_section" name="lunara_journal_fields[journal_primary_section]"><option value="3" selected>News</option><option value="5">Signal</option></select>`:''}${id==='sources'?`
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
    posted:()=>Array.from(new w.FormData(d.querySelector('form')).keys()),
    // The controls the script marked as changed by the editor, as the form posts them.
    touched:()=>Array.from(new w.FormData(d.querySelector('form')).keys()).filter(name=>name.startsWith('lunara_journal_fields[_touched]')).map(name=>name.replace(/^lunara_journal_fields\[_touched\]\[(.+)\]$/,'$1')),
    type:(control,value)=>{control.value=value;control.dispatchEvent(new w.Event('input',{bubbles:true}));},
    choose:(control,value)=>{control.value=value;control.dispatchEvent(new w.Event('change',{bubbles:true}));}};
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
  assert.equal(empty.posted().filter(name=>name.startsWith('lunara_journal_fields[journal_source_items]')).length,0,'no row is posted');
  assert.deepEqual(empty.touched(),['journal_source_items'],'the empty list is posted as an edit, so the stored rows are removed');
  const full=boot({rows:8,maxRows:8});
  assert.equal(full.rows().length,8);
  assert.equal(full.add.disabled,true);
});

test('a form nobody edited marks no control as changed',()=>{
  const box=boot({rows:2});
  box.tab('sources').click();
  assert.deepEqual(box.touched(),[]);
});

test('a control the editor changed is marked, and stays marked when it is set back',()=>{
  const box=boot();
  const kicker=box.d.getElementById('lunara-jmb-journal_kicker');
  box.type(kicker,'Box Office');
  assert.deepEqual(box.touched(),['journal_kicker']);
  // Preview stores the new value. The editor then puts the old one back on the same page.
  box.type(kicker,'Trailer Watch');
  assert.deepEqual(box.touched(),['journal_kicker'],'the mark is posted once and survives the value going back');
  box.d.getElementById('lunara-jmb-journal_bridge_locked').click();
  box.d.getElementById('lunara-jmb-journal_bridge_locked').click();
  box.choose(box.d.getElementById('lunara-jmb-journal_primary_section'),'5');
  box.choose(box.d.getElementById('lunara-jmb-journal_primary_section'),'3');
  assert.deepEqual(box.touched().sort(),['journal_bridge_locked','journal_kicker','journal_primary_section']);
  assert.equal(new box.w.FormData(box.d.querySelector('form')).get('lunara_journal_fields[_touched][journal_kicker]'),'1');
});

test('typing in a source row, adding a row and removing a row each mark the source list',()=>{
  const typed=boot({rows:1});
  typed.type(typed.rows()[0].querySelector('textarea'),'A new excerpt');
  assert.deepEqual(typed.touched(),['journal_source_items']);
  const added=boot({rows:1});
  added.add.click();
  assert.deepEqual(added.touched(),['journal_source_items']);
  // Add a row, then remove it again: the list is back to what the page showed.
  added.rows()[1].querySelector('[data-lunara-jmb-remove-source]').click();
  assert.deepEqual(added.touched(),['journal_source_items']);
  const removed=boot({rows:2});
  removed.rows()[0].querySelector('[data-lunara-jmb-remove-source]').click();
  assert.deepEqual(removed.touched(),['journal_source_items']);
});

test('a recommended length is counted live and never blocks the post form',()=>{
  const box=boot();
  const kicker=box.d.getElementById('lunara-jmb-journal_kicker');
  const hint=box.d.querySelector('[data-lunara-jmb-length]');
  const count=hint.querySelector('[data-lunara-jmb-length-count]');
  assert.match(count.textContent,/13/,'the count shows the stored length on load');
  assert.ok(hint.classList.contains('is-over'),'a stored value over the recommended length is flagged');
  box.type(kicker,'Trailer Watc');
  assert.match(count.textContent,/12/);
  assert.ok(hint.classList.contains('is-over'));
  assert.equal(kicker.validity.valid,true,'an edited value that is still too long stays valid for the browser');
  assert.equal(box.d.querySelector('form').checkValidity(),true,'the browser has no reason to refuse the post form');
  assert.equal(kicker.hasAttribute('maxlength'),false);
  box.type(kicker,'Trailers');
  assert.match(count.textContent,/8/);
  assert.equal(hint.classList.contains('is-over'),false);
});
