import assert from 'node:assert/strict'
import {emit,save,qa} from './run.mjs'
import {project} from './lead-edges.mjs'
import {signed} from './identities.mjs'

const {withWorkspace}=await qa('workspace')
const {asOperator,withOperators}=await qa('market-tools')
export async function follow(u,old,api){
  const t=u.t
  const user=await signed(api,u)
  const row=await user('inquiries',202,{...project(u),source:'pc.inquiry'})
  const link='inquiries/'+row.ref
  const setup=(_,env)=>Object.assign(env,{PC_INQUIRY_ADMIN_MARKETS:'test-a',PC_INQUIRY_FOLLOW_MARKETS:'test-a'})
  const log=[]
  await withWorkspace(t,(_,base)=>withOperators(t,base,old,async actors=>{
    const readonly=await asOperator(t,base,actors,'approver',async o=>{
      const info=await o.read(link)
      assert.equal(info.contact,undefined)
      assert.equal(info.facts,undefined)
      await o.post(link+'/followups',{version:info.version,status:'contacted',note:'blocked'},403)
      return info
    })
    await asOperator(t,base,actors,'localuser',async o=>{
      const item=await o.read(link)
      assert.equal(item.version,readonly.version)
      assert.equal(item.contact.email,u.email)
      assert.equal(item.history.length,0)
      const apply=async(status,stage,extra={})=>{
        const version=log.at(-1)?.version??item.version
        const ack=await o.post(link+'/followups',{version,status,stage,note:'QA internal '+log.length,...extra},200)
        assert.deepEqual([ack.seq,ack.version],[log.length+1,version+1])
        log.push(ack)
        assert.ok(ack.first_contact_at&&ack.first_contact_at===log[0].first_contact_at)
      }
      await apply('contacted','pending_vendor',{reply:'Synthetic reply'})
      await apply('contacted','quotable')
      await apply('contacted','quoted')
      await apply('closed','lost',{reason:'timing'})
      await apply('contacted','pending_vendor')
      await apply('contacted','quoted')
      await apply('won','won')
      assert.equal(await o.post(link+'/followups',{version:item.version,status:'closed',reason:'timing'},409),'VERSION_CONFLICT')
      const final=await o.read(link)
      assert.equal(final.history.length,7)
      assert.equal(final.status,'won')
      assert.equal(final.history[3].reason,'timing')
      assert.equal(final.history[4].from,'closed')
      assert.deepEqual(final.history.map(h=>h.seq),[1,2,3,4,5,6,7])
      assert.ok(log[2].first_quote_at&&log.slice(2).every(h=>h.first_quote_at===log[2].first_quote_at))
      const trail=final.history.map(({note,actor,owner,...entry})=>entry)
      save('enquiry-trail',{ref:row.ref,log,trail})
    })
  }),true,setup,'pc_follow')
  const view=await user(link)
  assert.equal(view.status,'won')
  assert.equal(view.reply,'Synthetic reply')
  assert.ok(!JSON.stringify(view).includes('QA internal'))
  emit('followup',{ref:row.ref,versions:log.map(x=>x.version),roleDenied:403,stale:409,closedThenReopened:true,
    first:log[0].first_contact_at,quote:log[2].first_quote_at,privateNotesVisible:false,final:view.status})
}
