<template>
  <view class="scene-page">
    <NavBar title="提交服务需求" variant="clean" />
    <view v-if="draftState === 'awaiting_receipt'" class="body"><view class="notice">上次提交结果待确认。重试会使用原内容和原幂等键，避免重复建立需求。<button class="secondary" :disabled="submitting" @tap="retryPending">重试获取上次提交回执</button></view></view>
    <StateView v-if="loading || error" :loading="loading" :error="error" @retry="load" />
    <view v-else class="body">
      <view class="head-note">
        <text class="head-title">{{ sceneName || '定制与方案预约' }}</text>
        <text class="head-desc">请填写联系信息与需求，提交后可查看进度和首次联系安排。</text>
      </view>

      <view v-if="!capabilities.requests" class="notice">在线受理暂未开放，您可以将草稿保存在本机。</view>

      <!-- 标准移动端表单行：左标签 + 右输入 -->
      <view class="card form-list-card">
        <view class="form-row">
          <text class="row-label">联系人 <text class="req">*</text></text>
          <input class="row-input" v-model="form.contact.name" maxlength="100" placeholder="请输入您的称呼" placeholder-class="ph-style" />
        </view>
        <view class="form-row">
          <text class="row-label">联系电话 <text class="req">*</text></text>
          <input class="row-input" v-model="form.contact.phone" type="number" maxlength="25" placeholder="请输入 11 位手机号" placeholder-class="ph-style" />
        </view>
        <view class="form-row">
          <text class="row-label">微信号</text>
          <input class="row-input" v-model="form.contact.wechat" maxlength="100" placeholder="选填，便于发送报价单" placeholder-class="ph-style" />
        </view>
        <view class="form-row last">
          <text class="row-label">公司名称</text>
          <input class="row-input" v-model="form.contact.company" maxlength="255" placeholder="选填，企业或机构全称" placeholder-class="ph-style" />
        </view>
      </view>

      <view class="card demand-card">
        <view class="demand-head">
          <text class="demand-title">需求说明 <text class="req">*</text></text>
        </view>
        <text class="tag-hint">服务类型（可多选）</text>
        <view class="quick-tags">
          <view
            v-for="tag in quickTags"
            :key="tag"
            class="quick-tag"
            :class="{ on: selectedTags.includes(tag) }"
            @tap="toggleTag(tag)"
          >
            <text v-if="selectedTags.includes(tag)" class="tag-check">✓</text>
            <text>{{ tag }}</text>
          </view>
        </view>
        <textarea
          v-model="form.original_text"
          maxlength="20000"
          auto-height
          placeholder="请简述使用时间、城市或预期效果"
          placeholder-class="ph-style"
          class="description"
        />
      </view>

      <view v-if="source === 'ai'" class="card">
        <text class="section">AI 识别参数（可选确认）</text>
        <text class="muted">{{ aiNotice || '可直接提交，以下参数仅作参考。' }}</text>
        <button class="secondary" @tap="loadAiDraft(generation, scope)">按上方原文重新整理</button>
        <text v-for="question in questions" :key="question" class="muted">{{ question }}</text>
        <view v-for="field in aiFields"  :key="field.key" class="divider">
          <text>{{ field.label }}：{{ field.value === false ? "否" : field.value === true ? "是" : field.value }}</text>
          <button class="secondary" @tap="confirmAiField(field)">{{ aiSnapshot.confirmed_keys.includes(field.key) ? '已确认' : '确认填入' }}</button>
          <button class="secondary" @tap="rejectAiField(field)">{{ aiSnapshot.rejected_keys.includes(field.key) ? '已拒绝' : '拒绝建议' }}</button>
        </view>
      </view>

      <view class="optional-link-row" @tap="showOptionalAll = !showOptionalAll">
        <text class="optional-link-text">{{ showOptionalAll ? '收起场地与预算细节 ▴' : '补充场地、时间或预算细节（选填）▾' }}</text>
      </view>

      <view v-if="showOptionalAll" class="card optional-card">
        <text class="section" style="font-size:28rpx;margin-bottom:8rpx;">场地与工程细节（选填）</text>
        <SceneFactsForm :schema="schema" :facts="form.facts" @change="updateFacts" />
      </view>

      <text v-if="draftState === 'awaiting_receipt' && savedAt" class="muted" style="text-align:center;margin-top:12rpx;">上次提交结果待确认，可点击上方重试获取回执</text>
      <text v-if="draftState === 'awaiting_receipt'" class="link" style="text-align:center;" @tap="restorePending">恢复上次提交内容</text>

      <button v-if="draftState !== 'awaiting_receipt'" class="secondary" @tap="saveDraft">保存到本机</button>
      <view class="submit-wrap">
        <button class="primary cta-btn" :disabled="submitting || !capabilities.requests" @tap="submit">
          {{ submitting ? '正在提交…' : '提交需求' }}
        </button>
        <view class="consent-mini" @tap="consent = !consent">
          <text class="box-mini">{{ consent ? '☑' : '☐' }}</text>
          <text class="consent-txt">{{ capabilities.consent_text || '我同意平台为本次方案评估及交付联系我' }}</text>
        </view>
      </view>
    </view>
  </view>
</template>
<script>
import NavBar from '@/components/NavBar.vue'
import StateView from '@/components/StateView.vue'
import SceneFactsForm from '@/components/SceneFactsForm.vue'
import { normalizeSceneFacts } from '@/utils/scene-fields'
import { sceneApi, sceneWorkflowApi } from '@/utils/api'
import { CUSTOMER_KEY } from '@/utils/config'
import { sceneAccountScope, sceneLocalState, saveSceneDraft, sceneDraftPayload, submitSceneRequest } from '@/utils/scene-request'

const blank = () => ({ original_text: '', contact: { name: '', phone: '', company: '', wechat: '' }, facts: {} })
export default {
  components: { NavBar, StateView, SceneFactsForm },
  data() { return { aiSnapshot: null, questions: [], aiFields: [], aiNotice: '', sceneId: null, revisionId: null, category: 'enterprise', source: 'home', sceneName: '', schema: { fields: [] }, form: blank(), loading: false, error: '', submitting: false, consent: true, showOptionalAll: false, quickTags: ['语音/动作定制', '活动暖场租赁', '工程师驻场', '多台编队', '展厅讲解', '长期租赁'], selectedTags: [], savedAt: '', draftState: '', capabilities: {}, scope: '', generation: 0 } },
  onLoad(options) { this.sceneId = /^\d+$/.test(options.sceneId || '') ? Number(options.sceneId) : null; this.source = ['home','scene','robot','ai','ticket'].includes(options.source) ? options.source : 'home' },
  onShow() { if (this.scope !== sceneAccountScope()) { this.scope = sceneAccountScope(); this.form = blank(); this.aiSnapshot = null; this.aiFields = []; this.questions = []; this.aiNotice = ''; this.consent = true; const pending = sceneLocalState().pending.form; this.draftState = pending ? pending.state : ''; this.savedAt = pending ? pending.savedAt : ''; this.load() } },
  onUnload() { this.generation++ },
  methods: {
    back() { uni.navigateBack() }, mine() { uni.navigateTo({ url: '/pages/scene/requests' }) },
    prefillCustomerContact() {
      try {
        const c = uni.getStorageSync(CUSTOMER_KEY) || {}
        if (!this.form.contact.name && c.name) this.form.contact.name = String(c.name)
        if (!this.form.contact.phone && c.phone) this.form.contact.phone = String(c.phone)
      } catch (_) {}
    },
    toggleTag(tag) {
      const i = this.selectedTags.indexOf(tag)
      if (i >= 0) this.selectedTags.splice(i, 1)
      else this.selectedTags.push(tag)
    },
    composedText() {
      const text = String(this.form.original_text || '').trim()
      const tags = this.selectedTags.filter(t => !text.includes(t))
      if (!tags.length) return text
      const line = `服务类型：${tags.join('、')}`
      return text ? `${line}\n${text}` : line
    },
    async load() {
      const version = ++this.generation, scope = sceneAccountScope()
      this.loading = true; this.error = ''
      try {
        const caps = await sceneWorkflowApi.capabilities()
        let schema, info = null
        if (this.sceneId) { info = await sceneApi.getSceneDetail(this.sceneId); schema = info.requirement_schema }
        if (!schema) schema = (await sceneWorkflowApi.schema(info ? info.category : this.category)).data
        if (version !== this.generation || scope !== sceneAccountScope()) return
        if (!schema || !Array.isArray(schema.fields)) throw new Error('需求表单加载失败')
        this.capabilities = caps.data || {}; this.schema = schema
        if (info) { this.sceneName = info.name; this.revisionId = info.scene_revision_id || null; this.category = info.category }
        const local = sceneLocalState().pending.form
        if (local && (!local.payload.scene_id || Number(local.payload.scene_id) === this.sceneId) && (!local.payload.source || local.payload.source === this.source)) {
          this.form = { original_text: local.payload.original_text, contact: { ...local.payload.contact }, facts: { ...local.payload.facts } }
          this.savedAt = local.savedAt
          this.draftState = local.state
          if (Object.keys(this.form.facts).length) this.showOptionalAll = true
          if (local.payload.ai_snapshot) {
            this.aiSnapshot = { rejected_keys: [], ...local.payload.ai_snapshot }
            this.refreshFields()
          }
        }
        this.prefillCustomerContact()
        if (this.source === 'ai' && (!this.aiSnapshot || this.aiSnapshot.original_text !== this.form.original_text)) await this.loadAiDraft(version,scope)
      } catch (e) { if (version === this.generation && scope === sceneAccountScope()) this.error = e.message || '加载失败，请重试' }
      finally { if (version === this.generation && scope === sceneAccountScope()) this.loading = false }
    },
    booleanIndex(value) { return value === true || value === 1 ? 1 : (value === false || value === 0 ? 2 : 0) },
    setBoolean(key, event) { const i = Number(event.detail.value); this.form.facts[key] = i === 0 ? null : i === 1 },
    timeHint(key) { return key.endsWith('_at') ? '例：2026-11-01T10:00:00+08:00' : (key === 'timezone' ? '例：Asia/Shanghai' : '暂不明确可留空') },
    payload() {
      const facts = normalizeSceneFacts(this.schema, this.form.facts)
      return { ...sceneDraftPayload({ source: this.source, sceneId: this.sceneId, revisionId: this.revisionId, category: this.category, text: this.composedText(), facts, contact: this.form.contact }), ...(this.aiSnapshot ? {ai_snapshot:this.aiSnapshot} : {}) }
    },
    refreshFields() {
      const snap = this.aiSnapshot
      this.aiFields = this.schema.fields.filter(f => snap.suggestions[f.key] != null).map(f => ({ ...f, value: snap.suggestions[f.key] }))
      const missing = { starts_at: '具体哪天几点开始？', ends_at: '哪天几点结束？', sessions: '计划安排几场？', own_device: '是否自带设备？', acceptor: '由谁验收？' }
      this.questions = Object.keys(missing).filter(k => this.form.facts[k] == null && (snap.suggestions[k] == null || snap.rejected_keys.includes(k))).map(k => missing[k])
    },
    async loadAiDraft(version, scope) {
      const text = this.form.original_text
      try {
        const r = await sceneWorkflowApi.aiDraft(text, { category: this.category })
        if (version !== this.generation || scope !== sceneAccountScope() || text !== this.form.original_text) return
        const keys = new Set(this.schema.fields.map(f => f.key))
        const fields = (r.data.suggested_fields || []).filter(f => keys.has(f.key) && f.value != null)
        const suggestions = Object.fromEntries(fields.map(f => [f.key, f.value]))
        const old = this.aiSnapshot
        const keep = k => old.suggestions[k] === suggestions[k]
        this.aiSnapshot = { version: 'scene-ai-draft-v1', original_text: text, suggestions,
          confirmed_keys: old ? old.confirmed_keys.filter(keep) : [], rejected_keys: old ? old.rejected_keys.filter(keep) : [] }
        this.updateFacts(this.form.facts)
        this.aiNotice = r.data.notice
      } catch (e) { if (version === this.generation && scope === sceneAccountScope()) this.aiNotice = '草稿整理暂不可用，请继续人工填写，原文已保留。' }
    },
    updateFacts(facts) {
      this.form.facts = facts
      if (!this.aiSnapshot) return
      const snap = this.aiSnapshot
      snap.confirmed_keys = Object.keys(snap.suggestions).filter(k => String(facts[k]) === String(snap.suggestions[k]))
      snap.rejected_keys = snap.rejected_keys.filter(k => !snap.confirmed_keys.includes(k))
      this.refreshFields()
    },
    confirmAiField({ key, value }) {
      const snap = this.aiSnapshot
      snap.rejected_keys = snap.rejected_keys.filter(k => k !== key)
      if (!snap.confirmed_keys.includes(key)) snap.confirmed_keys.push(key)
      this.updateFacts({ ...this.form.facts, [key]: value })
      this.showOptionalAll = true
    },
    rejectAiField({ key }) {
      const snap = this.aiSnapshot
      if (!snap.rejected_keys.includes(key)) snap.rejected_keys.push(key)
      const facts = { ...this.form.facts }
      if (snap.confirmed_keys.includes(key)) delete facts[key]
      this.updateFacts(facts)
    },
    saveDraft() {
      try { const saved = saveSceneDraft('form', this.payload()); this.savedAt = saved.savedAt; this.draftState = saved.state; uni.showToast({ title: '草稿已保存到本机', icon: 'none' }) }
      catch (e) { uni.showToast({ title: e.message, icon: 'none' }) }
    },
    restorePending() { this.load() },
    async retryPending() {
      const draft = sceneLocalState().pending.form
      if (!draft || this.submitting) return
      const scope = sceneAccountScope(); this.submitting = true
      try { const receipt = await submitSceneRequest(draft.payload); if (scope === sceneAccountScope()) uni.redirectTo({ url: '/pages/scene/detail?id=' + receipt.id }) }
      catch (e) { if (scope === sceneAccountScope()) { const pending = sceneLocalState().pending.form; this.draftState = pending ? pending.state : ''; uni.showToast({ title: e.message || '提交结果仍待确认', icon: 'none' }) } }
      finally { this.submitting = false }
    },
    async submit() {
      if (this.submitting) return
      if (!this.consent) { uni.showToast({ title: '请先确认联系授权', icon: 'none' }); return }
      if (!this.composedText() || !this.form.contact.name.trim() || !/^\+?[0-9 -]{7,25}$/.test(this.form.contact.phone)) { uni.showToast({ title: '请填写需求、联系人及有效电话', icon: 'none' }); return }
      this.submitting = true
      const scope = sceneAccountScope()
      try {
        const receipt = await submitSceneRequest(this.payload())
        if (scope !== sceneAccountScope()) return
        uni.redirectTo({ url: '/pages/scene/detail?id=' + receipt.id })
      } catch (e) { if (scope === sceneAccountScope()) { const draft = sceneLocalState().pending.form; if (draft) { this.savedAt = draft.savedAt; this.draftState = draft.state }; uni.showToast({ title: e.message || '提交未确认，草稿已保留', icon: 'none' }) } }
      finally { this.submitting = false }
    }
  }
}
</script>
<style scoped>
@import './scene.css';
.head-note{padding:4rpx 6rpx 0}
.head-title{display:block;font-size:34rpx;font-weight:600;color:#111827;line-height:1.4}
.head-desc{display:block;font-size:24rpx;color:#6B7280;margin-top:6rpx;line-height:1.5}
.form-list-card{margin:20rpx 0 0;padding:4rpx 28rpx;border-radius:18rpx}
.form-row{display:flex;align-items:center;min-height:92rpx;border-bottom:1rpx solid #F1F5F9}
.form-row.last{border-bottom:0}
.row-label{width:170rpx;flex-shrink:0;font-size:27rpx;color:#1F2937;font-weight:500}
.req{color:#EF4444;margin-left:2rpx}
.row-input{flex:1;height:88rpx;line-height:88rpx;margin-top:0;padding:0;background:transparent;font-size:27rpx;color:#111827;text-align:left}
.ph-style{color:#9CA3AF;font-size:26rpx}
.demand-card{margin:20rpx 0 0;padding:24rpx 28rpx;border-radius:18rpx}
.demand-head{display:flex;justify-content:space-between;align-items:center;margin-bottom:8rpx}
.demand-title{font-size:27rpx;font-weight:600;color:#1F2937}
.tag-hint{display:block;font-size:22rpx;color:#9CA3AF;margin-bottom:14rpx}
.quick-tags{display:flex;flex-wrap:wrap;gap:16rpx;margin-bottom:20rpx}
.quick-tag{display:flex;align-items:center;justify-content:center;gap:6rpx;width:calc((100% - 32rpx) / 3);box-sizing:border-box;height:64rpx;font-size:24rpx;color:#374151;background:#F5F7FA;border:1rpx solid #F5F7FA;border-radius:12rpx}
.quick-tag.on{color:#165DFF;background:#EEF4FF;border-color:#165DFF;font-weight:500}
.tag-check{font-size:22rpx;font-weight:700}
.description{width:100%;min-height:176rpx;font-size:26rpx;line-height:1.65;color:#1F2937;box-sizing:border-box;margin-top:0;padding:18rpx 20rpx;background:#F8FAFC;border-radius:12rpx}
.optional-link-row{text-align:center;padding:20rpx 0 8rpx}
.optional-link-text{font-size:24rpx;color:#6B7280}
.optional-card{margin:8rpx 0 16rpx;padding:24rpx 28rpx;border-radius:18rpx}
.submit-wrap{margin-top:20rpx;padding-bottom:32rpx}
.cta-btn{width:100%;height:88rpx;line-height:88rpx;border-radius:16rpx;font-size:30rpx;font-weight:600;background:#165DFF;color:#fff}
.consent-mini{display:flex;align-items:flex-start;gap:10rpx;margin-top:18rpx;padding:0 6rpx}
.box-mini{font-size:28rpx;color:#165DFF;line-height:1.3;flex-shrink:0}
.consent-txt{font-size:22rpx;color:#6B7280;line-height:1.5}
.field{margin-top:20rpx}.picker{padding:20rpx;background:#f5f7fb;border-radius:12rpx;margin-top:12rpx}
</style>
