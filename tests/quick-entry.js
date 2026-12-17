// Run with node tests/quick-entry.js. Execute the actual keyboard handlers with no network.
const fs=require('node:fs'),vm=require('node:vm'),assert=require('node:assert/strict');
const js=fs.readFileSync(__dirname+'/../next/features/vendo-history/quick-entry.js','utf8');
const ctx={window:{afcVendoSales:{},addEventListener(){}},jQuery(){},Event};
vm.runInNewContext(js.replace('})(jQuery);',`
    busy=true; // Keep the queue local in the keyboard test.
    search={value:'',dispatchEvent(){},focus(){}};
    collectorInput={value:'Collector'};
    amountInput={value:'',focus(){}};
    orderTab='12/15/26';
    order=['One','Two','Three'].map((owner,i)=>({number:i+1,owner}));
    this.start=advance;
    this.enter=(value,ctrlKey=false)=>{
        amountInput.value=value;
        amountEnter({key:'Enter',ctrlKey,preventDefault(){}});
    };
    this.owner=()=>chosenOwner;
    this.items=queue;
}).call(this,jQuery);`),ctx);
ctx.start();
assert.equal(ctx.owner(),'One');
ctx.enter('-5');
assert.equal(ctx.owner(),'One');
ctx.enter('25');
assert.equal(ctx.owner(),'Two');
assert.equal(ctx.items[0].amount,'25');
ctx.enter('120',true);
assert.equal(ctx.items.length,1);
assert.equal(ctx.owner(),'Three');
ctx.enter('55');
assert.equal(ctx.owner(),'');
assert.equal(ctx.items.length,2);
assert.equal(ctx.items[1].number,3);
console.log('Advance, validation, skip and end of list passed');
