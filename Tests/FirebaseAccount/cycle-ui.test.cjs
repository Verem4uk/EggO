const {test}=require('node:test');
const assert=require('node:assert/strict');
const fs=require('node:fs'),path=require('node:path'),vm=require('node:vm');
function setup(storage=new Map()){
 const elements=new Map(),locks=[],events=[];
 const make=()=>{const handlers={};const el={open:false,disabled:false,hidden:false,append(){},setAttribute(k,v){this[k]=v},addEventListener(k,f){handlers[k]=f},showModal(){this.open=true},close(){this.open=false},async click(){if(!this.disabled)await handlers.click?.()},async cancel(){await handlers.cancel?.({preventDefault(){}})}};
 Object.defineProperty(el,'id',{get(){return this.identifier},set(v){this.identifier=v;elements.set(v,this)}});return el;};
 let state={ready:true,uid:'alice',completedLevel:6,cycle:0,access:{permanent:true}},subscriber,fail=false;
 const ctx={console,document:{createElement:make,getElementById:()=>null,body:make()},sessionStorage:{getItem:k=>storage.get(k),setItem:(k,v)=>storage.set(k,v)},EGGO_PAYMENTS_CONFIG:{environment:'sandbox'}};
 ctx.window=ctx;
 ctx.EggoAccount={getLanguage:()=> 'ru',getState:()=>state,subscribe(fn){subscriber=fn;fn(state)},syncModal(){locks.push(ctx.EggoCycle?.isOpen()||false)},async resetProgress(){if(fail)return false;state={...state,completedLevel:0,cycle:state.cycle+1};subscriber(state);return true;}};
 ctx.EggoAnalytics={track:(name,fields)=>events.push({name,fields})};
 vm.runInNewContext(fs.readFileSync(path.join(__dirname,'../../Assets/WebGLTemplates/EggOAccount/cycle-ui.js'),'utf8'),ctx);
 return {ui:ctx.EggoCycle,el:n=>elements.get('eggo-cycle-'+n),locks,events,state:()=>state,emit(value){state={...state,...value};subscriber(state)},fail(value){fail=value}};
}
test('celebration waits for native animation callback, appears once per cycle, and keeps completed levels on Later',async()=>{
 const storage=new Map(),app=setup(storage);
 assert.equal(app.ui.showCelebration(),false);
 assert.equal(app.el('icon').src,undefined);
 app.emit({completedLevel:7});assert.equal(app.ui.isOpen(),false);
 assert.equal(app.ui.showCelebration(),true);assert.equal(app.locks.at(-1),true);
 assert.equal(app.el('icon').src,'cycle-assets/level7.png');
 await app.el('close').click();assert.equal(app.state().completedLevel,7);
 assert.equal(app.locks.at(-1),false);assert.equal(app.ui.showCelebration(),false);
 const reloaded=setup(storage);reloaded.emit({completedLevel:7});assert.equal(reloaded.ui.showCelebration(),false);
 assert.equal(app.ui.showReset(),true);
 assert.equal(app.el('icon').src,'cycle-assets/restart.png');
 await app.el('reset').click();assert.equal(app.state().completedLevel,0);assert.equal(app.state().access.permanent,true);assert.equal(app.ui.isOpen(),false);
 assert.equal(app.ui.showReset(),false);
 app.emit({completedLevel:7});assert.equal(app.ui.showCelebration(),true);
});
test('reset failure leaves map completed; dialog follows language and closes when account or cycle changes',async()=>{
 const app=setup();app.emit({completedLevel:7});app.ui.showReset();app.fail(true);
 await app.el('reset').click();assert.equal(app.state().completedLevel,7);assert.ok(app.el('status').textContent.includes('Не удалось'));
 for(const [index,lang] of [[0,'en'],[1,'pl'],[2,'ru']]){app.ui.setLanguage(index);assert.equal(app.el('dialog').lang,lang);}
 app.emit({uid:'bob',completedLevel:0});assert.equal(app.ui.isOpen(),false);assert.equal(app.locks.at(-1),false);
});
