<template>
  <view class="result-page">
    <NavBar title="订单结果" variant="clean" @back="goHome" />

    <scroll-view class="result-scroll" scroll-y="true" show-scrollbar="false">
      <!-- ===== 状态主视觉 ===== -->
      <view class="hero-card" :class="heroClass">
        <view class="hero-badge">
          <text class="hero-badge-icon">{{ heroIcon }}</text>
        </view>
        <text class="hero-title">{{ heroTitle }}</text>
        <text class="hero-desc">{{ heroDesc }}</text>
      </view>

      <!-- ===== 订单回执摘要 ===== -->
      <view class="card">
        <view class="card-head">
          <text class="card-title">订单摘要</text>
          <text class="copy-link" v-if="order.increment_id" @tap="copyText(order.increment_id, '订单号已复制')">复制单号</text>
        </view>

        <view class="info-row" v-if="order.increment_id">
          <text class="info-label">订单编号</text>
          <text class="info-value sm-mono">{{ order.increment_id }}</text>
        </view>
        <view class="info-row" v-if="order.created_at">
          <text class="info-label">下单时间</text>
          <text class="info-value">{{ order.created_at }}</text>
        </view>
        <view class="info-row" v-if="summaryName">
          <text class="info-label">商品清单</text>
          <text class="info-value">{{ summaryName }}</text>
        </view>
        <view class="info-row" v-if="summarySpecs">
          <text class="info-label">规格方案</text>
          <text class="info-value">{{ summarySpecs }}</text>
        </view>
        <view class="info-row" v-if="rentRangeText">
          <text class="info-label">租期时间</text>
          <text class="info-value">{{ rentRangeText }}</text>
        </view>
        <view class="info-row" v-if="order.buyer_remark">
          <text class="info-label">订单备注</text>
          <text class="info-value">{{ order.buyer_remark }}</text>
        </view>
        <view class="info-row" v-if="order.invoice_preference && order.invoice_preference.title">
          <text class="info-label">发票抬头</text>
          <text class="info-value">{{ order.invoice_preference.title }}{{ order.invoice_preference.tax_no ? '（' + order.invoice_preference.tax_no + '）' : '' }}</text>
        </view>

        <view class="divider" />

        <view class="info-row" v-if="order.sub_total != null">
          <text class="info-label">商品小计</text>
          <text class="info-value">¥{{ formatMoney(order.sub_total) }}</text>
        </view>
        <view class="info-row" v-if="Number(order.discount_amount || order.discount || 0) > 0">
          <text class="info-label">优惠折抵</text>
          <text class="info-value discount">-¥{{ formatMoney(order.discount_amount || order.discount) }}</text>
        </view>
        <view class="info-row total-row">
          <text class="info-label total-label">{{ isPaidOrProcessing ? '实付金额' : '本单应付' }}</text>
          <text class="total-price">¥{{ formatMoney(order.grand_total) }}</text>
        </view>
        <view class="info-row" v-if="Number(order.deposit_yuan || 0) > 0">
          <text class="info-label">参考押金</text>
          <text class="info-value deposit-hint">¥{{ formatMoney(order.deposit_yuan) }}（另行核验，不计入本单实付）</text>
        </view>
      </view>

      <!-- ===== 双通道付款区（待付款且非零元订单时展示） ===== -->
      <view class="card" v-if="!isPaidOrProcessing">
        <view class="card-head">
          <text class="card-title">选择付款方式</text>
          <text class="sync-tip" v-if="syncingPayment">同步支付结果中...</text>
        </view>

        <!-- 方式一：微信在线支付 -->
        <view class="pay-channel-box wx-box">
          <view class="channel-head">
            <text class="channel-title">方式一 · 微信在线支付</text>
            <text class="channel-tag" :class="wechatPayEnabled ? 'online' : 'pending'">
              {{ wechatPayEnabled ? '即时到账' : '开通中' }}
            </text>
          </view>
          <text class="channel-desc" v-if="wechatPayEnabled">
            通过微信官方 APIv3 JSAPI 安全收银台完成付款，到账后自动解锁履约发货或技能授权。
          </text>
          <text class="channel-desc" v-else>
            微信商户支付正在核验开通中，您可先通过下方「企业对公转账」完成付款并登记凭证。
          </text>
          <view
            v-if="wechatPayEnabled"
            class="wx-pay-btn"
            :class="{ disabled: paying }"
            @tap="payWithWechat"
          >
            {{ paying ? '正在调起微信支付...' : ('立即微信支付 ¥' + formatMoney(order.grand_total)) }}
          </view>
        </view>

        <!-- 方式二：企业对公转账 -->
        <view class="pay-channel-box corp-box" v-if="corporatePayEnabled">
          <view class="channel-head">
            <text class="channel-title">方式二 · 企业对公转账</text>
            <text class="channel-tag corp">财务核销</text>
          </view>

          <template v-if="corporateAccountReady">
            <view class="corp-info-list">
              <view class="corp-row">
                <text class="corp-label">收款户名</text>
                <text class="corp-val">{{ corporateAccount.account_name }}</text>
              </view>
              <view class="corp-row">
                <text class="corp-label">开户银行</text>
                <text class="corp-val">{{ corporateAccount.bank_name || '—' }}</text>
              </view>
              <view class="corp-row">
                <text class="corp-label">对公账号</text>
                <view class="corp-val-copy">
                  <text class="corp-val sm-mono">{{ corporateAccount.account_no }}</text>
                  <text class="copy-pill" @tap="copyText(corporateAccount.account_no, '对公账号已复制')">复制</text>
                </view>
              </view>
              <view class="corp-row" v-if="corporateAccount.tax_id">
                <text class="corp-label">企业税号</text>
                <text class="corp-val sm-mono">{{ corporateAccount.tax_id }}</text>
              </view>
              <view class="corp-row" v-if="corporateAccount.notice">
                <text class="corp-label">备注要求</text>
                <text class="corp-val">{{ corporateAccount.notice }}</text>
              </view>
            </view>
            <view class="corp-copy-all-btn" @tap="copyAllCorporateInfo">一键复制全部对公信息（含订单号）</view>
          </template>
          <text class="channel-desc" v-else>
            请联系交付顾问获取最新对公收款账户，转账时请备注订单号 {{ order.increment_id || orderId }}。
          </text>

          <!-- 已提交凭证状态 -->
          <view v-if="corporateNotice" class="voucher-done-box">
            <text class="voucher-done-title">已登记对公转账凭证 · 待财务核销</text>
            <text class="voucher-done-meta">付款户名：{{ corporateNotice.payer_name }}</text>
            <text class="voucher-done-meta">银行流水号：{{ corporateNotice.bank_reference }}</text>
            <text class="voucher-done-meta">转账金额：¥{{ formatMoney(corporateNotice.amount_yuan) }}</text>
          </view>

          <!-- 展开登记转账凭证表单 -->
          <template v-else>
            <view class="voucher-toggle" @tap="showVoucherForm = !showVoucherForm">
              <text class="voucher-toggle-text">{{ showVoucherForm ? '收起凭证登记表单 ▴' : '已转账？登记对公付款凭证 ▾' }}</text>
            </view>
            <view v-if="showVoucherForm" class="voucher-form">
              <view class="v-field">
                <text class="v-label">付款户名 *</text>
                <input class="v-input" v-model.trim="voucherForm.payer_name" placeholder="请输入打款企业或个人户名" maxlength="120" />
              </view>
              <view class="v-field">
                <text class="v-label">银行回单/流水号 *</text>
                <input class="v-input sm-mono" v-model.trim="voucherForm.bank_reference" placeholder="请输入转账回单号或流水号" maxlength="120" />
              </view>
              <view class="v-field">
                <text class="v-label">转账金额（元）*</text>
                <input class="v-input sm-mono" type="digit" v-model="voucherForm.amount_yuan" placeholder="需与订单应付一致" />
              </view>
              <view class="v-field">
                <text class="v-label">补充说明（选填）</text>
                <input class="v-input" v-model.trim="voucherForm.remark" placeholder="如打款时间、开票需求等" maxlength="500" />
              </view>
              <view class="voucher-submit-btn" :class="{ disabled: submittingVoucher }" @tap="submitVoucher">
                {{ submittingVoucher ? '提交中...' : '提交转账凭证' }}
              </view>
              <text class="voucher-honest-note">凭证提交后需由财务人工核销到账，核销前不会视为已支付或安排发货。</text>
            </view>
          </template>
        </view>
      </view>

      <!-- ===== 下一步导航按钮 ===== -->
      <view class="actions-wrap">
        <view class="action-btn primary" @tap="goOrderDetail">查看订单详情</view>
        <view class="action-btn secondary" @tap="contactAdvisor">联系交付顾问</view>
        <view class="action-btn ghost" @tap="goHome">返回首页</view>
      </view>
      <view style="height: 48rpx;" />
    </scroll-view>
  </view>
</template>

<script>
import NavBar from '@/components/NavBar.vue'
import { orderApi, paymentApi } from '@/utils/api'
import { initiateOrderPayment, hasConfiguredCorporateAccount } from '@/utils/payment'
import { CUSTOMER_KEY } from '@/utils/config'
import FEATURES from '@/utils/features'

export default {
  components: { NavBar },
  data() {
    return {
      features: FEATURES,
      orderId: 0,
      order: {},
      corporateAccount: null,
      corporateNotice: null,
      wechatPayEnabled: false,
      corporatePayEnabled: true,
      paying: false,
      syncingPayment: false,
      showVoucherForm: false,
      submittingVoucher: false,
      voucherForm: {
        payer_name: '',
        bank_reference: '',
        amount_yuan: '',
        remark: '',
      },
    }
  },
  computed: {
    isPaidOrProcessing() {
      const s = String(this.order.status || '')
      if (['processing', 'completed', 'closed'].includes(s)) return true
      if (this.order.payment_confirmed) return true
      if (this.order.order_id && this.order.grand_total != null && Number(this.order.grand_total) <= 0) return true
      return false
    },
    isVoucherPending() {
      return !!(this.corporateNotice || this.order.payment_reviewing)
    },
    heroClass() {
      if (this.isPaidOrProcessing) return 'paid'
      if (this.isVoucherPending) return 'reviewing'
      return 'locked'
    },
    heroIcon() {
      if (this.isPaidOrProcessing) return '✓'
      if (this.isVoucherPending) return '!'
      return '✓'
    },
    heroTitle() {
      if (this.isPaidOrProcessing) return '订单已生效 · 支付已完成'
      if (this.isVoucherPending) return '对公凭证已登记 · 待财务核销'
      return '下单成功 · 库存已锁定'
    },
    heroDesc() {
      if (this.isPaidOrProcessing) {
        return this.order.order_type === 'skill'
          ? '技能授权已开通，请前往「我的技能」指派设备并启用。'
          : '商户将尽快确认排期并安排履约交付，您可随时在订单详情追踪进度。'
      }
      if (this.isVoucherPending) {
        return '财务核销到账后将自动安排发货或开通授权，请勿重复付款。'
      }
      return this.wechatPayEnabled
        ? '请选择微信在线支付或企业对公转账完成付款。'
        : '请通过下方企业对公转账完成付款，并在转账后登记回单凭证。'
    },
    corporateAccountReady() {
      return hasConfiguredCorporateAccount(this.corporateAccount)
    },
    summaryName() {
      if (Array.isArray(this.order.items_summary) && this.order.items_summary.length) {
        return this.order.items_summary.map(it => `${it.name || '商品'} ×${it.qty || 1}`).join('、')
      }
      if (Array.isArray(this.order.items) && this.order.items.length) {
        return this.order.items.map(it => `${it.name || '商品'} ×${it.qty_ordered || 1}`).join('、')
      }
      return this.order.product_name || ''
    },
    summarySpecs() {
      const parts = []
      if (this.order.sku_name) parts.push(this.order.sku_name)
      if (this.order.plan_name) parts.push(this.order.plan_name)
      if (!parts.length && Array.isArray(this.order.items_summary) && this.order.items_summary[0]) {
        if (this.order.items_summary[0].sku_name) parts.push(this.order.items_summary[0].sku_name)
        if (this.order.items_summary[0].plan_name) parts.push(this.order.items_summary[0].plan_name)
      }
      return parts.join(' · ')
    },
    rentRangeText() {
      const start = this.order.start_date || (this.order.scene_rental && this.order.scene_rental.start_date) || (this.order.rental_info && this.order.rental_info.start_date) || ''
      const end = this.order.end_date || (this.order.scene_rental && this.order.scene_rental.end_date) || (this.order.rental_info && this.order.rental_info.end_date) || ''
      const days = this.order.rent_days || (this.order.scene_rental && this.order.scene_rental.rent_days) || (this.order.rental_info && this.order.rental_info.rent_days) || 0
      if (start && end) return `${start} ~ ${end}${days ? '（' + days + '天）' : ''}`
      if (days > 0 && this.order.order_type === 'rent') return `${days}天`
      return ''
    },
  },
  onLoad(options) {
    const id = Number(options && options.id) || 0
    this.orderId = id
    const snap = uni.getStorageSync('lastOrderResult')
    if (snap && (!id || Number(snap.order_id) === id)) {
      uni.removeStorageSync('lastOrderResult')
      this.applySnapshot(snap)
      if (!this.orderId && snap.order_id) this.orderId = Number(snap.order_id)
    }
    if (this.orderId) this.refreshOrderAndConfig()
  },
  methods: {
    applySnapshot(snap) {
      this.order = { ...this.order, ...snap }
      if (typeof snap.wechat_pay_enabled === 'boolean') this.wechatPayEnabled = snap.wechat_pay_enabled
      if (typeof snap.corporate_pay_enabled === 'boolean') this.corporatePayEnabled = snap.corporate_pay_enabled
      if (snap.grand_total != null && !this.voucherForm.amount_yuan) {
        this.voucherForm.amount_yuan = String(Number(snap.grand_total).toFixed(2))
      }
    },
    async refreshOrderAndConfig() {
      const [detailRes, cfgRes] = await Promise.all([
        orderApi.getOrderDetail(this.orderId).catch(() => null),
        paymentApi.config().catch(() => null),
      ])
      const cfg = (cfgRes && cfgRes.data) || null
      if (cfg) {
        this.wechatPayEnabled = !!cfg.wechat_pay_enabled
        this.corporatePayEnabled = cfg.corporate_pay_enabled !== false
        if (cfg.corporate_account) this.corporateAccount = cfg.corporate_account
      }
      const d = (detailRes && detailRes.data) || null
      if (d && d.id) {
        this.order = { ...this.order, ...d, order_id: d.id }
        if (typeof d.wechat_pay_enabled === 'boolean') this.wechatPayEnabled = d.wechat_pay_enabled
        if (typeof d.corporate_pay_enabled === 'boolean') this.corporatePayEnabled = d.corporate_pay_enabled
        if (d.corporate_account) this.corporateAccount = d.corporate_account
        if (d.corporate_payment_notice) this.corporateNotice = d.corporate_payment_notice
        if (d.grand_total != null) {
          this.voucherForm.amount_yuan = String(Number(d.grand_total).toFixed(2))
        }
      }
    },
    async payWithWechat() {
      if (this.paying || !this.orderId) return
      this.paying = true
      try {
        const customer = uni.getStorageSync(CUSTOMER_KEY) || null
        const result = await initiateOrderPayment(this.orderId, { features: this.features, customer })
        if (result.status === 'paid') {
          uni.showToast({ title: '支付已提交，正在同步状态', icon: 'none' })
          await this.pollPaidStatus()
          return
        }
        if (result.status === 'cancelled') {
          uni.showToast({ title: '已取消支付，可继续微信支付或改用对公付款', icon: 'none' })
          return
        }
        if (result.status === 'offline') {
          this.wechatPayEnabled = false
          uni.showToast({ title: '微信支付开通中，请使用下方对公转账', icon: 'none' })
          return
        }
        if (result.status === 'failed') {
          uni.showToast({ title: result.errMsg || '支付未完成，请重试', icon: 'none' })
        }
      } catch (e) {
        uni.showToast({ title: (e && e.message) || '发起支付失败', icon: 'none' })
      } finally {
        this.paying = false
      }
    },
    async pollPaidStatus() {
      this.syncingPayment = true
      try {
        for (let i = 0; i < 3; i++) {
          await this.refreshOrderAndConfig()
          if (this.isPaidOrProcessing) {
            uni.setStorageSync('orderNeedRefresh', Date.now())
            uni.showToast({ title: '支付已完成', icon: 'success' })
            return
          }
          await new Promise(resolve => setTimeout(resolve, 1000))
        }
      } finally {
        this.syncingPayment = false
      }
    },
    async submitVoucher() {
      if (this.submittingVoucher || !this.orderId) return
      const f = this.voucherForm
      if (!f.payer_name) { uni.showToast({ title: '请填写付款户名', icon: 'none' }); return }
      if (!f.bank_reference) { uni.showToast({ title: '请填写银行流水号或回单号', icon: 'none' }); return }
      const amount = Number(f.amount_yuan)
      if (!Number.isFinite(amount) || amount <= 0) { uni.showToast({ title: '请填写正确的转账金额', icon: 'none' }); return }

      this.submittingVoucher = true
      try {
        const res = await paymentApi.submitCorporateNotice(this.orderId, {
          payer_name: f.payer_name,
          bank_reference: f.bank_reference,
          amount_yuan: amount,
          remark: f.remark || null,
        })
        if (res && res.data) {
          this.corporateNotice = res.data
          this.showVoucherForm = false
        }
        uni.setStorageSync('orderNeedRefresh', Date.now())
        uni.showToast({ title: (res && res.message) || '凭证已登记', icon: 'success' })
        await this.refreshOrderAndConfig()
      } catch (e) {
        uni.showToast({ title: (e && e.message) || '凭证登记失败', icon: 'none' })
      } finally {
        this.submittingVoucher = false
      }
    },
    copyText(text, tip = '已复制') {
      if (!text) return
      uni.setClipboardData({
        data: String(text),
        success: () => uni.showToast({ title: tip, icon: 'none' }),
      })
    },
    copyAllCorporateInfo() {
      const a = this.corporateAccount || {}
      const lines = [
        `订单编号：${this.order.increment_id || this.orderId}`,
        `应付金额：¥${this.formatMoney(this.order.grand_total)}`,
        `收款户名：${a.account_name || ''}`,
        `开户银行：${a.bank_name || ''}`,
        `对公账号：${a.account_no || ''}`,
      ]
      if (a.tax_id) lines.push(`企业税号：${a.tax_id}`)
      lines.push(`转账备注：请注明订单号 ${this.order.increment_id || this.orderId}`)
      this.copyText(lines.join('\n'), '对公信息已全部复制')
    },
    formatMoney(value) {
      return Number(value || 0).toLocaleString('en-US', { minimumFractionDigits: 0, maximumFractionDigits: 2 })
    },
    goOrderDetail() {
      if (!this.orderId) {
        uni.switchTab({ url: '/pages/order/index' })
        return
      }
      uni.redirectTo({ url: `/pages/order/order-detail?id=${this.orderId}` })
    },
    contactAdvisor() {
      uni.setStorageSync('supportProductContext', {
        type: 'order',
        order_id: this.orderId,
        increment_id: String(this.order.increment_id || this.orderId || ''),
        name: this.summaryName || `订单 #${this.order.increment_id || this.orderId}`,
        price: String(this.order.grand_total || ''),
      })
      uni.navigateTo({ url: '/pages/mine/tickets?orderContext=1&category=payment' })
    },
    goHome() {
      uni.switchTab({ url: '/pages/home/index' })
    },
  },
}
</script>

<style scoped>
.result-page { min-height: 100vh; height: 100vh; background: #F4F7FB; display: flex; flex-direction: column; }
.result-scroll { flex: 1; min-height: 0; padding: 20rpx 24rpx 0; box-sizing: border-box; }
.hero-card { border-radius: 26rpx; padding: 40rpx 28rpx; margin-bottom: 20rpx; display: flex; flex-direction: column; align-items: center; text-align: center; color: #FFFFFF; background: linear-gradient(135deg, #102F6E 0%, #165DFF 100%); }
.hero-card.paid { background: linear-gradient(135deg, #047857 0%, #10B981 100%); }
.hero-card.reviewing { background: linear-gradient(135deg, #B45309 0%, #F59E0B 100%); }
.hero-badge { width: 88rpx; height: 88rpx; border-radius: 50%; background: rgba(255, 255, 255, 0.22); display: flex; align-items: center; justify-content: center; margin-bottom: 18rpx; }
.hero-badge-icon { font-size: 46rpx; font-weight: 700; color: #FFFFFF; }
.hero-title { font-size: 36rpx; font-weight: 700; margin-bottom: 10rpx; }
.hero-desc { font-size: 25rpx; opacity: 0.92; line-height: 1.5; }
.card { background: #FFFFFF; border-radius: 24rpx; padding: 24rpx; margin-bottom: 20rpx; border: 1rpx solid #E5EAF2; }
.card-head { display: flex; align-items: center; justify-content: space-between; margin-bottom: 16rpx; }
.card-title { font-size: 30rpx; font-weight: 700; color: #0F172A; }
.copy-link { font-size: 24rpx; color: #165DFF; font-weight: 600; }
.sync-tip { font-size: 22rpx; color: #165DFF; }
.info-row { display: flex; align-items: flex-start; justify-content: space-between; gap: 20rpx; padding: 10rpx 0; }
.info-label { font-size: 25rpx; color: #64748B; flex-shrink: 0; }
.info-value { font-size: 25rpx; color: #1E293B; font-weight: 500; text-align: right; word-break: break-all; }
.info-value.discount { color: #059669; font-weight: 600; }
.info-value.deposit-hint { color: #64748B; font-size: 22rpx; }
.divider { height: 1rpx; background: #F1F5F9; margin: 14rpx 0; }
.total-row { align-items: baseline; padding-top: 10rpx; }
.total-label { font-size: 28rpx; font-weight: 700; color: #0F172A; }
.total-price { font-size: 40rpx; font-weight: 700; color: #FF7820; }
.pay-channel-box { border-radius: 18rpx; padding: 22rpx; margin-bottom: 18rpx; }
.pay-channel-box:last-child { margin-bottom: 0; }
.wx-box { background: #F0FDF4; border: 1rpx solid #BBF7D0; }
.corp-box { background: #F8FAFC; border: 1rpx solid #E2E8F0; }
.channel-head { display: flex; align-items: center; justify-content: space-between; margin-bottom: 10rpx; }
.channel-title { font-size: 28rpx; font-weight: 700; color: #0F172A; }
.channel-tag { font-size: 21rpx; font-weight: 600; padding: 4rpx 14rpx; border-radius: 999rpx; }
.channel-tag.online { background: #DCFCE7; color: #047857; }
.channel-tag.pending { background: #FEF3C7; color: #B45309; }
.channel-tag.corp { background: #EEF4FF; color: #165DFF; }
.channel-desc { display: block; font-size: 24rpx; color: #475569; line-height: 1.5; margin-bottom: 14rpx; }
.wx-pay-btn { height: 84rpx; border-radius: 16rpx; background: #07C160; color: #FFFFFF; font-size: 29rpx; font-weight: 700; display: flex; align-items: center; justify-content: center; }
.wx-pay-btn.disabled { opacity: 0.6; }
.corp-info-list { background: #FFFFFF; border-radius: 14rpx; padding: 14rpx 18rpx; border: 1rpx solid #E2E8F0; margin-bottom: 14rpx; }
.corp-row { display: flex; align-items: flex-start; justify-content: space-between; gap: 16rpx; padding: 8rpx 0; }
.corp-label { font-size: 23rpx; color: #64748B; flex-shrink: 0; }
.corp-val { font-size: 24rpx; color: #0F172A; font-weight: 500; text-align: right; word-break: break-all; }
.corp-val-copy { display: flex; align-items: center; gap: 10rpx; }
.copy-pill { font-size: 20rpx; color: #165DFF; background: #EEF4FF; padding: 2rpx 12rpx; border-radius: 999rpx; flex-shrink: 0; }
.corp-copy-all-btn { height: 72rpx; border-radius: 14rpx; background: #EEF4FF; color: #165DFF; font-size: 25rpx; font-weight: 600; display: flex; align-items: center; justify-content: center; margin-bottom: 14rpx; }
.voucher-done-box { background: #FFFBEB; border: 1rpx solid #FDE68A; border-radius: 14rpx; padding: 18rpx; display: flex; flex-direction: column; gap: 6rpx; }
.voucher-done-title { font-size: 26rpx; font-weight: 700; color: #B45309; margin-bottom: 4rpx; }
.voucher-done-meta { font-size: 23rpx; color: #78350F; }
.voucher-toggle { padding: 14rpx 0 6rpx; text-align: center; }
.voucher-toggle-text { font-size: 25rpx; font-weight: 600; color: #165DFF; }
.voucher-form { margin-top: 12rpx; display: flex; flex-direction: column; gap: 14rpx; }
.v-field { display: flex; flex-direction: column; gap: 8rpx; }
.v-label { font-size: 23rpx; font-weight: 600; color: #334155; }
.v-input { height: 76rpx; padding: 0 20rpx; border-radius: 12rpx; background: #FFFFFF; border: 1rpx solid #CBD5E1; font-size: 26rpx; color: #0F172A; }
.voucher-submit-btn { height: 80rpx; border-radius: 14rpx; background: #165DFF; color: #FFFFFF; font-size: 28rpx; font-weight: 600; display: flex; align-items: center; justify-content: center; margin-top: 4rpx; }
.voucher-submit-btn.disabled { opacity: 0.6; }
.voucher-honest-note { font-size: 21rpx; color: #64748B; text-align: center; line-height: 1.4; }
.actions-wrap { display: flex; flex-direction: column; gap: 16rpx; padding: 4rpx 0 20rpx; }
.action-btn { height: 86rpx; border-radius: 18rpx; font-size: 28rpx; font-weight: 600; display: flex; align-items: center; justify-content: center; }
.action-btn.primary { background: #165DFF; color: #FFFFFF; }
.action-btn.secondary { background: #FFFFFF; color: #165DFF; border: 2rpx solid #BFDBFE; }
.action-btn.ghost { background: transparent; color: #64748B; }
</style>
