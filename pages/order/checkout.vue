<template>
  <view class="checkout-page">
    <!-- ===== 顶部导航 ===== -->
    <NavBar title="确认订单" variant="clean" />

    <scroll-view class="checkout-scroll" scroll-y="true" show-scrollbar="false">
      <!-- ===== 未登录强制提示条 ===== -->
      <view class="login-guard-banner" v-if="!loggedIn">
        <view class="login-guard-info">
          <text class="login-guard-title">下单前请先登录账户</text>
          <text class="login-guard-desc">支持微信一键登录，登录后将自动回到本页确认订单</text>
        </view>
        <view class="login-guard-btn" @tap="promptLogin">立即登录</view>
      </view>

      <!-- ===== 场景租用上下文提示 ===== -->
      <view class="scene-banner" v-if="isSceneOrder">
        <view class="scene-banner-head">
          <text class="scene-banner-tag">场景租用</text>
          <text class="scene-banner-title">{{ product.scene || '场景选型租用' }}</text>
        </view>
        <text class="scene-banner-desc">已按所选场景配置机型清单与租期，正式下单前服务端将再次核验目录价格与起租下限。</text>
      </view>

      <!-- ===== 多机合单商品清单（场景租用一次选多台） ===== -->
      <view class="info-card" v-if="multiItems.length">
        <view class="multi-item" v-for="(it, idx) in multiItems" :key="idx">
          <view class="multi-img" :style="{ backgroundColor: it.bg || '#F0F4FA' }">
            <image v-if="it.image" class="multi-img-img" :src="it.image" mode="aspectFill"></image>
            <SmIcon v-else-if="!it.icon || it.icon === '🤖'" name="empty-robot" size="48rpx" />
            <SmIcon v-else-if="it.icon === '🧩'" name="empty-accessory" size="48rpx" />
            <text v-else class="multi-icon">{{ it.icon }}</text>
          </view>
          <view class="multi-info">
            <text class="multi-name">{{ it.name }}</text>
            <text class="multi-scene">{{ it.scene || '机器租用' }}{{ it.min_rent_days > 1 ? (' · ' + it.min_rent_days + '天起租') : '' }}</text>
            <view class="multi-price-box">
              <text class="multi-price">¥{{ it.price }}</text>
              <text class="multi-unit">/天/台</text>
            </view>
          </view>
          <view class="multi-stepper">
            <view class="multi-step-btn" @tap="changeMultiItemQty(idx, -1)">−</view>
            <text class="multi-step-num">{{ it.qty || 1 }}</text>
            <view class="multi-step-btn" @tap="changeMultiItemQty(idx, 1)">＋</view>
          </view>
        </view>
        <view class="rent-info-row">
          <text class="rent-info-label">租金合计</text>
          <text class="rent-info-value">¥{{ formatMoney(productTotal) }}（共 {{ multiTotalQty }} 台 × {{ rentDays }} 天）</text>
        </view>
      </view>

      <!-- ===== 商品信息卡（单商品模式） ===== -->
      <view class="product-card" v-if="!multiItems.length">
        <view class="product-image" :style="{ backgroundColor: product.bg }">
          <image v-if="product.image" class="product-img" :src="product.image" mode="aspectFill"></image>
          <SmIcon v-else-if="!product.icon || product.icon === '🤖'" name="empty-robot" size="64rpx" />
          <SmIcon v-else-if="product.icon === '🧩'" name="empty-accessory" size="64rpx" />
          <text v-else class="product-icon">{{ product.icon }}</text>
        </view>
        <view class="product-info">
          <text class="product-name">{{ product.name }}</text>
          <text class="product-sub">{{ product.scene || (isSkillOrder ? '虚拟技能服务' : '商品购买') }}</text>
          <view class="product-spec-tags" v-if="product.skuName || product.planName">
            <text class="spec-pill" v-if="product.skuName">{{ product.skuName }}</text>
            <text class="spec-pill" v-if="product.planName">{{ product.planName }}</text>
          </view>
          <view class="product-price-row">
            <text class="product-price">¥{{ activeDisplayUnitPrice }}</text>
            <text class="product-unit" v-if="product.type === 'rent'">/天</text>
          </view>
        </view>
      </view>

      <!-- ===== 租用信息 & 租期选择（产品类型/天数/开始/结束日期）租用或多机显示 ===== -->
      <view class="info-card" v-if="product.type === 'rent' || multiItems.length">
        <view class="rent-info-row" v-if="!multiItems.length">
          <text class="rent-info-label">产品类型</text>
          <text class="rent-info-value">{{ productTypeLabel }}</text>
        </view>
        <view class="rent-info-row rent-days-row">
          <view class="rent-days-head">
            <text class="rent-info-label">租期天数{{ effectiveMinRentDays > 1 ? `（最低 ${effectiveMinRentDays} 天）` : '' }}{{ effectiveMaxRentDays < 3650 ? `（最长 ${effectiveMaxRentDays} 天）` : '' }}</text>
            <view class="checkout-day-stepper">
              <view class="multi-step-btn" @tap="adjustCheckoutRentDays(-1)">−</view>
              <text class="multi-step-num">{{ activeRentDays }}天</text>
              <view class="multi-step-btn" @tap="adjustCheckoutRentDays(1)">＋</view>
            </view>
          </view>
          <view class="rent-day-chips">
            <text
              class="day-chip"
              :class="{ active: activeRentDays === d, disabled: d < effectiveMinRentDays || d > effectiveMaxRentDays }"
              v-for="d in checkoutDayOptions"
              :key="d"
              @tap="selectCheckoutRentDays(d)"
            >{{ d }}天</text>
          </view>
        </view>
        <view class="rent-info-row">
          <text class="rent-info-label">起租日期</text>
          <view class="date-pill" @tap="openCheckoutDatePicker">
            <text>{{ product.startDate || '选择起租日期' }}</text>
            <text class="pv-arrow">▾</text>
          </view>
        </view>
        <view class="rent-info-row" v-if="product.startDate">
          <text class="rent-info-label">服务时间</text>
          <text class="rent-info-value">{{ product.startDate }} ~ {{ product.endDate || '—' }}</text>
        </view>
        <view class="rent-info-row" v-if="displayDepositYuan > 0">
          <text class="rent-info-label">参考押金</text>
          <text class="rent-info-value deposit-note">¥{{ formatMoney(displayDepositYuan) }}（另行协议核验，不计入本单应付）</text>
        </view>
      </view>

      <!-- ===== 数量选择（多机合单时每台各 1 件，不显示数量步进器） ===== -->
      <view class="qty-section" v-if="!multiItems.length && !isSkillOrder">
        <text class="qty-label">购买数量</text>
        <view class="stepper">
          <view class="step-btn" @tap="decreaseQty">−</view>
          <text class="step-num">{{ qty }}</text>
          <view class="step-btn" @tap="increaseQty">＋</view>
        </view>
      </view>

      <!-- ===== 虚拟技能交付确认（技能单免收货地址） ===== -->
      <view class="info-card" v-if="isSkillOrder">
        <view class="card-title-row">
          <text class="card-title">虚拟技能交付确认</text>
          <text class="skill-delivery-badge">无需收货地址</text>
        </view>
        <view class="rent-info-row">
          <text class="rent-info-label">交付方式</text>
          <text class="rent-info-value">在线授权交付</text>
        </view>
        <view class="rent-info-row">
          <text class="rent-info-label">目标设备</text>
          <text class="rent-info-value">{{ product.deviceId ? ('已选设备 #' + product.deviceId) : '下单后可在「我的技能」指派设备' }}</text>
        </view>
        <view class="form-item">
          <text class="form-label">联系人 <text class="required">*</text></text>
          <input class="form-input" type="text" v-model="form.name" placeholder="请输入联系人姓名" />
        </view>
        <view class="form-item">
          <text class="form-label">联系电话 <text class="required">*</text></text>
          <input class="form-input" type="number" v-model="form.phone" placeholder="用于接收交付通知" maxlength="11" />
        </view>
      </view>

      <!-- ===== 商务议价审批码（折叠收纳，避免干扰普通买家） ===== -->
      <view class="info-card compact-card" v-if="!multiItems.length && ['rent', 'buy'].includes(product.type) && !product.sceneId">
        <view class="collapsible-row" @tap="showApprovalInput = !showApprovalInput">
          <text class="collapsible-label">商务议价审批码（选填）</text>
          <text class="collapsible-val">{{ approvalRef ? approvalRef : (showApprovalInput ? '收起 ▴' : '填写 ▾') }}</text>
        </view>
        <view class="collapsible-body" v-if="showApprovalInput || approvalRef">
          <input class="coupon-input" v-model.trim="approvalRef" maxlength="80" placeholder="已有议价审批编号可在此填写" @blur="schedulePreview(0)" />
        </view>
      </view>

      <!-- ===== 收货信息（仅实物订单显示；与「我的-地址管理」互通） ===== -->
      <view class="info-card" v-if="!isSkillOrder">
        <view class="card-title-row">
          <text class="card-title">收货信息</text>
          <text class="card-manage" @tap="manageAddress">管理我的地址</text>
        </view>

        <!-- 我的地址：选择列表 -->
        <view class="addr-select-list" v-if="addressList.length">
          <view class="addr-select-item"
                v-for="addr in addressList"
                :key="addr.id"
                :class="{ active: selectedAddressId === addr.id }"
                @tap="selectAddress(addr)">
            <view class="addr-radio" :class="{ checked: selectedAddressId === addr.id }">
              <view class="addr-radio-dot" v-if="selectedAddressId === addr.id"></view>
            </view>
            <view class="addr-info">
              <view class="addr-top">
                <text class="addr-name">{{ addr.name }}</text>
                <text class="addr-phone">{{ addr.phone }}</text>
                <text class="addr-default" v-if="addr.isDefault">默认</text>
              </view>
              <text class="addr-detail">{{ fullAddress(addr) }}</text>
            </view>
            <view class="addr-edit" @tap.stop="editAddress(addr)">编辑</view>
          </view>
        </view>

        <!-- 空状态 -->
        <view class="addr-empty" v-else>
          <SmIcon name="empty-inbox" size="84rpx" />
          <text class="addr-empty-text">还没有收货地址，请先新增</text>
        </view>

        <view class="addr-action-row">
          <view class="btn-add-address flex-1" @tap="openAddForm">+ 新增收货地址</view>
          <!-- #ifdef MP-WEIXIN -->
          <view class="btn-wx-address" @tap="importWechatAddress">导入微信地址</view>
          <!-- #endif -->
        </view>

        <!-- 新增 / 编辑地址弹窗 -->
        <view class="addr-form-mask" v-if="showAddrForm" @tap="closeAddrForm">
          <view class="addr-form" @tap.stop>
            <view class="addr-form-header">
              <text class="addr-form-title">{{ editingAddrId === null ? '新增地址' : '编辑地址' }}</text>
              <text class="addr-form-close" @tap="closeAddrForm">✕</text>
            </view>
            <scroll-view class="addr-form-body" scroll-y="true" show-scrollbar="false">
              <!-- #ifdef MP-WEIXIN -->
              <picker mode="region" :value="[addrForm.province, addrForm.city, addrForm.district]" @change="onAddrRegionPick">
                <view class="region-picker-bar">
                  <text class="region-picker-text">{{ (addrForm.province || addrForm.city) ? [addrForm.province, addrForm.city, addrForm.district].filter(Boolean).join(' ') : '点击快速选择省市区' }}</text>
                  <text class="region-picker-arrow">选择 ›</text>
                </view>
              </picker>
              <!-- #endif -->
              <view class="preset-city-row">
                <text class="preset-city-chip" v-for="preset in quickCities" :key="preset.label" @tap="applyQuickCity(preset)">{{ preset.label }}</text>
              </view>
              <view class="addr-form-item">
                <text class="addr-form-label">收货人</text>
                <input class="addr-form-input" type="text" v-model="addrForm.name" placeholder="请输入姓名" />
              </view>
              <view class="addr-form-item">
                <text class="addr-form-label">手机号</text>
                <input class="addr-form-input" type="number" v-model="addrForm.phone" placeholder="请输入手机号" maxlength="11" />
              </view>
              <view class="addr-form-item">
                <text class="addr-form-label">省份</text>
                <input class="addr-form-input" type="text" v-model="addrForm.province" placeholder="如：北京市" />
              </view>
              <view class="addr-form-item">
                <text class="addr-form-label">城市</text>
                <input class="addr-form-input" type="text" v-model="addrForm.city" placeholder="如：北京市" />
              </view>
              <view class="addr-form-item">
                <text class="addr-form-label">区/县</text>
                <input class="addr-form-input" type="text" v-model="addrForm.district" placeholder="如：朝阳区" />
              </view>
              <view class="addr-form-item">
                <text class="addr-form-label">详细地址</text>
                <textarea class="addr-form-textarea" v-model="addrForm.detail" placeholder="街道、门牌号等" maxlength="100"></textarea>
              </view>
              <view class="addr-form-item addr-switch-item">
                <text class="addr-form-label">设为默认地址</text>
                <switch :checked="addrForm.isDefault" @change="onAddrSwitch" color="#4291F6" />
              </view>
            </scroll-view>
            <view class="addr-form-actions">
              <view class="addr-form-btn del" v-if="editingAddrId !== null" @tap="deleteAddr">删除</view>
              <view class="addr-form-btn cancel" @tap="closeAddrForm">取消</view>
              <view class="addr-form-btn save" @tap="saveAddr">保存</view>
            </view>
          </view>
        </view>
      </view>

      <!-- ===== B 端补充信息：发票抬头 & 订单备注 ===== -->
      <view class="info-card">
        <view class="b2b-row" v-if="features.enableInvoices && loggedIn" @tap="openInvoicePicker">
          <text class="b2b-label">发票抬头</text>
          <view class="b2b-value-wrap">
            <text class="b2b-value">{{ selectedInvoiceLabel }}</text>
            <text class="pv-arrow">›</text>
          </view>
        </view>
        <view class="remark-block">
          <text class="b2b-label">订单备注（选填）</text>
          <textarea
            class="remark-textarea"
            v-model="buyerRemark"
            maxlength="500"
            placeholder="如：需开专票、需货梯协助、期望到货时间或现场调试要求"
          />
          <view class="remark-tags">
            <text class="remark-tag" v-for="tag in remarkQuickTags" :key="tag" @tap="appendRemarkTag(tag)">+ {{ tag }}</text>
          </view>
        </view>
      </view>

      <!-- ===== 优惠码(仅技能单 · B-18) ===== -->
      <view class="summary-card" v-if="isSkillOrder">
        <view class="card-title">优惠码</view>
        <view class="coupon-row">
          <input
            class="coupon-input"
            v-model="couponCode"
            type="text"
            :disabled="submitting"
            placeholder="输入优惠码（可选）"
            placeholder-class="coupon-placeholder"
          />
          <view class="coupon-apply-btn" @tap="verifyCoupon">验证使用</view>
        </view>
        <view v-if="couponAppliedMsg" class="coupon-status" :class="couponAppliedValid ? 'valid' : 'invalid'">
          {{ couponAppliedMsg }}
        </view>
        <view v-else class="coupon-hint">点击「验证使用」可即时核验优惠折抵金额。</view>
      </view>

      <!-- ===== 订单摘要 ===== -->
      <view class="summary-card">
        <view class="card-title-row">
          <text class="card-title">订单摘要</text>
          <text class="preview-tag" v-if="previewLoading">核价中...</text>
          <text class="preview-tag ok" v-else-if="previewData">已同步实时核价</text>
        </view>
        <view class="summary-row">
          <text class="summary-label">商品金额</text>
          <text class="summary-value">¥{{ formatMoney(displaySubTotal) }}</text>
        </view>
        <view class="summary-row" v-if="displayDiscountAmount > 0">
          <text class="summary-label">优惠折抵</text>
          <text class="summary-value discount-val">-¥{{ formatMoney(displayDiscountAmount) }}</text>
        </view>
        <view class="summary-row">
          <text class="summary-label">运费</text>
          <text class="summary-value">以实际配送为准</text>
        </view>
        <view class="summary-row" v-if="paymentCapabilityText">
          <text class="summary-label">支持付款</text>
          <text class="summary-value pay-cap">{{ paymentCapabilityText }}</text>
        </view>
        <view class="summary-row total">
          <text class="summary-label">实付合计</text>
          <text class="summary-price">¥{{ formatMoney(payableTotal) }}</text>
        </view>
      </view>

      <view style="height: 40rpx;"></view>
    </scroll-view>

    <!-- ===== 提交订单 ===== -->
    <view class="submit-bar">
      <view class="submit-left">
        <text class="submit-total-label">应付</text>
        <text class="submit-total">¥{{ formatMoney(payableTotal) }}</text>
      </view>
      <view class="submit-btn" @tap="submitOrder" :class="{ disabled: submitting }">
        {{ submitLabel }}
      </view>
    </view>

    <!-- ===== 发票抬头选择弹窗 ===== -->
    <view class="addr-form-mask" v-if="showInvoicePicker" @tap="showInvoicePicker = false">
      <view class="checkout-date-modal invoice-modal" @tap.stop>
        <view class="addr-form-header">
          <text class="addr-form-title">选择发票抬头</text>
          <text class="addr-form-close" @tap="showInvoicePicker = false">✕</text>
        </view>
        <scroll-view class="invoice-list-scroll" scroll-y="true">
          <view class="invoice-pick-item" :class="{ active: selectedInvoiceHeaderId === null }" @tap="selectInvoiceHeader(null)">
            <text class="invoice-pick-title">暂不开票</text>
            <text class="invoice-pick-sub">后续可在订单详情补登开票抬头</text>
          </view>
          <view
            class="invoice-pick-item"
            v-for="hd in invoiceHeaders"
            :key="hd.id"
            :class="{ active: selectedInvoiceHeaderId === hd.id }"
            @tap="selectInvoiceHeader(hd)"
          >
            <text class="invoice-pick-title">{{ hd.title }}</text>
            <text class="invoice-pick-sub">{{ hd.type === 'company' ? ('企业' + (hd.tax_no ? ' · ' + hd.tax_no : '')) : '个人' }}</text>
          </view>
        </scroll-view>
        <view class="addr-form-actions">
          <view class="addr-form-btn cancel" @tap="goManageInvoices">管理抬头簿</view>
          <view class="addr-form-btn save" @tap="showInvoicePicker = false">确定</view>
        </view>
      </view>
    </view>

    <!-- ===== 起租日期选择弹窗 ===== -->
    <view class="addr-form-mask" v-if="showCheckoutDatePicker" @tap="showCheckoutDatePicker = false">
      <view class="checkout-date-modal" @tap.stop>
        <view class="addr-form-header">
          <text class="addr-form-title">选择起租日期</text>
          <text class="addr-form-close" @tap="showCheckoutDatePicker = false">✕</text>
        </view>
        <picker-view class="date-pv" :value="checkoutDateVal" @change="onCheckoutDateChange">
          <picker-view-column><view v-for="y in checkoutYearList" :key="y" class="checkout-pv-item">{{ y }}年</view></picker-view-column>
          <picker-view-column><view v-for="m in [1,2,3,4,5,6,7,8,9,10,11,12]" :key="m" class="checkout-pv-item">{{ m }}月</view></picker-view-column>
          <picker-view-column><view v-for="d in checkoutDayColumn()" :key="d" class="checkout-pv-item">{{ d }}日</view></picker-view-column>
        </picker-view>
        <view class="addr-form-actions">
          <view class="addr-form-btn save" @tap="showCheckoutDatePicker = false">确定</view>
        </view>
      </view>
    </view>

    <!-- ===== 当前页原地登录弹窗 ===== -->
    <AuthModal
      :visible="showAuthModal"
      title="登录后确认订单"
      subtitle="支持微信一键登录，登录后可直接继续提交订单"
      @close="showAuthModal = false"
      @success="onAuthSuccess"
    />
  </view>
</template>

<script>
import { sceneAccountScope, sceneCommandKey } from '@/utils/scene-request'
import { tobOrderApi, addressApi, invoiceApi, paymentApi } from '@/utils/api'
import { isLoggedIn } from '@/utils/auth'
import { serverToLocal, localToServerPayload } from '@/utils/address'
import { TOKEN_KEY } from '@/utils/config'
import FEATURES from '@/utils/features'
import NavBar from '@/components/NavBar.vue'
import SmIcon from '@/components/SmIcon.vue'
import AuthModal from '@/components/AuthModal.vue'

export default {
  components: { NavBar, SmIcon, AuthModal },
  data() {
    return {
      features: FEATURES,
      loggedIn: false,
      showAuthModal: false,
      checkoutUrlForReturn: '',
      product: {
        id: 0,
        name: '',
        price: '0',
        icon: '🤖',
        bg: '#F0F4FA',
        scene: '',
        type: 'buy',
        skuName: '',
        planName: '',
        sellableStock: null,
      },
      qty: 1,
      submitting: false,
      approvalRef: '',
      showApprovalInput: false,
      // B-18:技能单优惠码
      couponCode: '',
      couponAppliedMsg: '',
      couponAppliedValid: null,
      // 实时核价预览
      previewLoading: false,
      previewData: null,
      previewError: '',
      _previewTimer: null,
      _previewSeq: 0,
      // B 端备注与发票抬头
      buyerRemark: '',
      remarkQuickTags: ['需开专票', '需货梯协助', '需现场调试', '急单加急'],
      invoiceHeaders: [],
      selectedInvoiceHeaderId: null,
      showInvoicePicker: false,
      quickCities: [
        { label: '深圳', province: '广东省', city: '深圳市', district: '南山区' },
        { label: '杭州', province: '浙江省', city: '杭州市', district: '滨江区' },
        { label: '上海', province: '上海市', city: '上海市', district: '浦东新区' },
        { label: '北京', province: '北京市', city: '北京市', district: '海淀区' },
      ],
      // 多机合单(标准多机租用):items 非空时走多商品模式,全场共用租期
      multiItems: [],
      rentDays: 1,
      checkoutDayOptions: [1, 3, 7, 15, 30],
      showCheckoutDatePicker: false,
      checkoutYearList: [],
      checkoutDateVal: [0, 0, 0],
      form: {
        name: '',
        phone: '',
        city: '',
        address: '',
        email: '',
        postcode: '',
      },
      // ===== 地址管理（与「我的-地址管理」互通） =====
      addressList: [],
      selectedAddressId: null,
      showAddrForm: false,
      editingAddrId: null,
      addrForm: {
        name: '',
        phone: '',
        province: '',
        city: '',
        district: '',
        detail: '',
        isDefault: false,
      },
    }
  },

  computed: {
    activeRentDays() {
      if (this.multiItems.length) return Math.max(1, Number(this.rentDays) || 1)
      return Math.max(1, parseInt(this.product && this.product.rentPeriod, 10) || Number(this.rentDays) || 1)
    },
    effectiveMinRentDays() {
      if (this.multiItems.length) {
        return this.multiItems.reduce((mx, it) => Math.max(mx, Number(it.min_rent_days || it.minRentDays) || 1), 1)
      }
      return Math.max(1, Number(this.product && this.product.minRentDays) || 1)
    },
    effectiveMaxRentDays() {
      if (this.multiItems.length) {
        const caps = this.multiItems.map(it => Number(it.max_rent_days || it.maxRentDays) || 0).filter(d => d > 0)
        return caps.length ? Math.min(...caps) : 3650
      }
      const singleMax = Number(this.product && this.product.maxRentDays) || 0
      return singleMax > 0 ? singleMax : 3650
    },
    productTotal() {
      // 多机合单:Σ(每台日租价 × 台数) × 共用租期天数
      if (this.multiItems.length) {
        const perDay = this.multiItems.reduce(
          (sum, it) => sum + (parseFloat(String(it.price).replace(/,/g, '')) || 0) * Math.max(1, Number(it.qty) || 1),
          0
        )
        return perDay * this.rentDays
      }
      const price = parseFloat(String(this.product.price).replace(/,/g, '')) || 0
      // 单商品租用也要乘租期天数(机器页 rentPeriod 传「N天」,如 3天);未传则回退 rentDays / 1 天
      const days = this.product.type === 'rent' ? this.activeRentDays : 1
      return price * this.qty * days
    },
    activeDisplayUnitPrice() {
      if (this.previewData && Array.isArray(this.previewData.lines) && this.previewData.lines[0] && this.previewData.lines[0].unit_price != null) {
        return String(this.previewData.lines[0].unit_price)
      }
      return this.product.price
    },
    displaySubTotal() {
      if (this.previewData && this.previewData.sub_total != null) {
        return Number(this.previewData.sub_total)
      }
      return this.productTotal
    },
    displayDiscountAmount() {
      if (this.previewData && Number(this.previewData.discount_amount) > 0) {
        return Number(this.previewData.discount_amount)
      }
      return 0
    },
    payableTotal() {
      if (this.previewData && this.previewData.grand_total != null) {
        return Number(this.previewData.grand_total)
      }
      return this.productTotal
    },
    displayDepositYuan() {
      if (this.previewData && this.previewData.deposit_yuan != null) {
        return Number(this.previewData.deposit_yuan) || 0
      }
      return this.referenceDepositYuan
    },
    paymentCapabilityText() {
      if (!this.previewData) return ''
      const parts = []
      if (this.previewData.wechat_pay_enabled) parts.push('微信支付')
      if (this.previewData.corporate_pay_enabled !== false) parts.push('对公转账核销')
      return parts.join(' / ')
    },
    selectedInvoiceLabel() {
      if (!this.selectedInvoiceHeaderId) return '暂不开票'
      const hit = (this.invoiceHeaders || []).find(h => Number(h.id) === Number(this.selectedInvoiceHeaderId))
      return hit ? hit.title : '已选抬头'
    },
    multiTotalQty() {
      return this.multiItems.reduce((sum, it) => sum + Math.max(1, Number(it.qty) || 1), 0)
    },
    isSceneOrder() {
      return !!(this.product && this.product.from === 'scene' && (this.product.sceneId || this.product.scene))
    },
    referenceDepositYuan() {
      if (this.multiItems.length) {
        return this.multiItems.reduce(
          (sum, it) => sum + Math.max(0, Number(it.deposit_yuan || it.depositYuan) || 0) * Math.max(1, Number(it.qty) || 1),
          0
        )
      }
      return Math.max(0, Number(this.product.depositYuan) || 0) * (this.qty || 1)
    },
    productTypeLabel() {
      const map = { humanoid: '人形', quadruped: '四足', delivery: '配送', cleaning: '清洁', reception: '迎宾', inspection: '巡检', arm: '机械臂', companion: '陪伴' }
      return map[this.product.productType] || this.product.productType || '标准'
    },
    // B-18:仅技能单展示优惠码输入(券只对技能单开放,其余类型走议价流,后端也会拒)
    isSkillOrder() {
      return this.product && this.product.type === 'skill'
    },
    submitLabel() {
      if (this.submitting) return '提交中...'
      if (this.isSceneOrder) return '确认场景下单'
      // 真实下单:tob-order 落后台正式订单(租用含租期),措辞与行为一致
      return this.product.type === 'rent' ? '确认下单' : '提交订单'
    },
  },

  onLoad(options) {
    const q = options || {}
    const qs = Object.keys(q).map(k => `${encodeURIComponent(k)}=${encodeURIComponent(String(q[k] == null ? '' : q[k]))}`).join('&')
    this.checkoutUrlForReturn = qs ? `/pages/order/checkout?${qs}` : '/pages/order/checkout'
    if (q.scene_quote_id || q.quoteId) {
      uni.redirectTo({ url: '/pages/scene/confirm?quoteId=' + encodeURIComponent(q.scene_quote_id || q.quoteId) })
      return
    }
    const hasMachineOrderPayload = !!(q.productId || q.items || q.data)
    if (q.from === 'custom_plan' || (!hasMachineOrderPayload && (q.sceneId || q.scene_id || q.scene || q.from === 'scene' || q.type === 'plan'))) {
      uni.redirectTo({ url: '/pages/scene/request?source=scene' + (q.sceneId || q.scene_id ? '&sceneId=' + encodeURIComponent(q.sceneId || q.scene_id) : '') })
      return
    }
    this.product = {
      id: Number(q.productId) || 0,
      name: q.name ? decodeURIComponent(q.name) : '机器人',
      price: q.price ? decodeURIComponent(q.price) : '0',
      icon: q.icon ? decodeURIComponent(q.icon) : '🤖',
      bg: q.bg ? decodeURIComponent(q.bg) : '#F0F4FA',
      scene: q.scene ? decodeURIComponent(q.scene) : '',
      type: q.type || 'buy',
      skuId: Number(q.sku_id) || null, planId: Number(q.rental_plan_id) || null,
      skuName: q.sku_name ? decodeURIComponent(q.sku_name) : '',
      planName: q.plan_name ? decodeURIComponent(q.plan_name) : '',
      sku: q.sku ? decodeURIComponent(q.sku) : '',
      image: q.image ? decodeURIComponent(q.image) : '',
      from: q.from || '',
      sceneId: q.sceneId || q.scene_id || '',
      sceneRevisionId: Number(q.sceneRevisionId || q.scene_revision_id) || null,
      minRentDays: Math.max(1, Number(q.minRentDays || q.min_rent_days) || 1),
      maxRentDays: Math.max(0, Number(q.maxRentDays || q.max_rent_days) || 0),
      rentableStock: (q.rentableStock !== undefined && q.rentableStock !== '') ? Math.max(0, parseInt(q.rentableStock, 10) || 0) : null,
      sellableStock: (q.sellableStock !== undefined && q.sellableStock !== '') ? Math.max(0, parseInt(q.sellableStock, 10) || 0) : null,
      depositYuan: Math.max(0, Number(q.depositYuan || q.deposit_yuan) || 0),
      deviceId: q.deviceId ? Number(q.deviceId) || null : null,
    }
    if (q.qty) {
      const stockCap = this.product.type === 'rent' ? this.product.rentableStock : this.product.sellableStock
      const cap = stockCap !== null ? Math.min(99, Math.max(1, stockCap)) : 99
      this.qty = Math.max(1, Math.min(cap, Number(q.qty) || 1))
    }

    // 多机合单(标准租用):items=JSON 数组,全场共用租期(rent_days)
    if (q.items) {
      let rawItems = q.items
      try { rawItems = decodeURIComponent(rawItems) } catch (e) {}
      try {
        const parsed = JSON.parse(rawItems)
        this.multiItems = Array.isArray(parsed)
          ? parsed.map(it => ({
            ...it,
            qty: Math.max(1, Math.min(999, Number(it.qty) || 1)),
            min_rent_days: Math.max(1, Number(it.min_rent_days || it.minRentDays) || 1),
            max_rent_days: Math.max(0, Number(it.max_rent_days || it.maxRentDays) || 0),
            rentable_stock: (it.rentable_stock !== undefined && it.rentable_stock !== null && it.rentable_stock !== '')
              ? Math.max(0, parseInt(it.rentable_stock, 10) || 0)
              : null,
            deposit_yuan: Math.max(0, Number(it.deposit_yuan || it.depositYuan) || 0),
          }))
          : []
      } catch (e) { this.multiItems = [] }
      const minDays = this.multiItems.reduce((m, it) => Math.max(m, it.min_rent_days || 1), 1)
      const maxCaps = this.multiItems.map(it => it.max_rent_days || 0).filter(d => d > 0)
      const maxDays = maxCaps.length ? Math.min(...maxCaps) : 3650
      const initDays = Math.max(minDays, parseInt(q.rent_days, 10) || parseInt(q.rentPeriod, 10) || 1)
      this.rentDays = Math.min(maxDays, initDays)
      if (!q.type || q.type === 'buy') this.product.type = 'rent'
      if (!q.rentPeriod) this.product.rentPeriod = this.rentDays + '天'
    }

    // 租用信息（产品类型 + 租期 + 起止日期）
    this.product.productType = q.productType ? decodeURIComponent(q.productType) : ''
    const resolvedRentPeriod = q.rentPeriod
      ? decodeURIComponent(q.rentPeriod)
      : (this.multiItems.length ? `${this.rentDays}天` : (q.rent_days ? `${Math.max(this.product.minRentDays, parseInt(q.rent_days, 10) || 1)}天` : (this.product.type === 'rent' ? `${this.product.minRentDays}天` : '')))
    this.product.rentPeriod = resolvedRentPeriod
    if (!this.multiItems.length && this.product.type === 'rent') {
      const parsedSingleDays = Math.max(this.product.minRentDays, parseInt(resolvedRentPeriod, 10) || 1)
      this.rentDays = this.product.maxRentDays > 0 ? Math.min(this.product.maxRentDays, parsedSingleDays) : parsedSingleDays
      this.product.rentPeriod = `${this.rentDays}天`
    }
    this.product.startDate = q.startDate ? decodeURIComponent(q.startDate) : ''
    if (this.product.startDate) {
      const periodDays = parseInt(this.product.rentPeriod, 10) || this.rentDays || 0
      if (periodDays > 0) {
        this.product.endDate = this.addDays(this.product.startDate, periodDays)
      }
    }

    // ===== 再次下单：读取订单同步过来的数据（?data=<JSON> 或 reorderData 缓存） =====
    const reorderData = q.data ? this.safeParse(q.data) : (uni.getStorageSync('reorderData') || null)
    if (reorderData) {
      uni.removeStorageSync('reorderData')
      if (reorderData.productId) this.product.id = Number(reorderData.productId) || this.product.id
      this.product.name = reorderData.robotName || reorderData.name || this.product.name
      this.product.price = reorderData.amount || reorderData.rentPrice || reorderData.price || this.product.price
      this.product.scene = reorderData.scene || this.product.scene
      this.product.type = reorderData.type || this.product.type
      this.product.from = reorderData.from || this.product.from
      this.product.sceneId = reorderData.sceneId || this.product.sceneId
      this.product.sceneRevisionId = reorderData.sceneRevisionId || this.product.sceneRevisionId
      this.product.sku = reorderData.sku || this.product.sku
      if (reorderData.skuId != null) this.product.skuId = Number(reorderData.skuId) || null
      if (reorderData.skuName) this.product.skuName = reorderData.skuName
      if (reorderData.planId != null) this.product.planId = Number(reorderData.planId) || null
      if (reorderData.planName) this.product.planName = reorderData.planName
      this.product.image = reorderData.image || this.product.image
      this.product.productType = reorderData.productType || this.product.productType
      this.product.rentPeriod = reorderData.rentPeriod || this.product.rentPeriod
      if (reorderData.minRentDays != null) this.product.minRentDays = Math.max(1, Number(reorderData.minRentDays) || 1)
      if (reorderData.maxRentDays != null) this.product.maxRentDays = Math.max(0, Number(reorderData.maxRentDays) || 0)
      if (reorderData.depositYuan != null) this.product.depositYuan = Math.max(0, Number(reorderData.depositYuan) || 0)
      this.product.startDate = reorderData.startDate || this.product.startDate
      if (this.product.startDate && this.product.rentPeriod) {
        this.product.endDate = reorderData.endDate || this.addDays(this.product.startDate, parseInt(this.product.rentPeriod, 10) || 0)
      }
      if (Array.isArray(reorderData.items) && reorderData.items.length) {
        this.multiItems = reorderData.items.map(it => ({
          ...it,
          qty: Math.max(1, Math.min(999, Number(it.qty) || 1)),
          min_rent_days: Math.max(1, Number(it.min_rent_days || it.minRentDays) || 1),
          deposit_yuan: Math.max(0, Number(it.deposit_yuan || it.depositYuan) || 0),
        }))
        this.rentDays = Math.max(1, parseInt(reorderData.rentDays || reorderData.rent_days || this.product.rentPeriod, 10) || 1)
      } else if (this.product.type === 'rent') {
        const parsedDays = parseInt(reorderData.rentDays || reorderData.rent_days || this.product.rentPeriod, 10) || 1
        const boundedDays = Math.max(this.product.minRentDays || 1, parsedDays)
        this.rentDays = this.product.maxRentDays > 0 ? Math.min(this.product.maxRentDays, boundedDays) : boundedDays
        this.product.rentPeriod = `${this.rentDays}天`
      }
      if (reorderData.quantity) this.qty = Number(reorderData.quantity) || this.qty
    }

    // 若有账号且保存过地址，自动回填
    this.loggedIn = this.hasToken()
    this.tryPrefillFromLocal()
    if (this.loggedIn) this.loadInvoiceHeaders()
    this.schedulePreview(0)
  },

  onShow() {
    this.loggedIn = this.hasToken()
    const picked = uni.getStorageSync('checkoutSelectedAddress')
    if (picked) {
      uni.removeStorageSync('checkoutSelectedAddress')
      this.selectAddress(picked)
    } else if (this.loggedIn) {
      this.loadAddressList()
      this.loadInvoiceHeaders()
    }
  },

  methods: {
    promptLogin() {
      this.showAuthModal = true
    },
    onAuthSuccess() {
      this.showAuthModal = false
      this.loggedIn = true
      this.loadAddressList()
      this.loadInvoiceHeaders()
      this.schedulePreview(0)
    },
    todayStr() {
      const d = new Date()
      return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`
    },
    // ================ 实时服务端核价预览 ================
    buildOrderCalcPayload() {
      const isRentalOrder = this.multiItems.length > 0 || this.product.type === 'rent' || this.product.type === 'plan'
      const resolvedDays = this.multiItems.length
        ? Math.max(1, Number(this.rentDays) || 1)
        : (isRentalOrder ? Math.max(1, parseInt(this.product.rentPeriod, 10) || Number(this.rentDays) || 1) : 1)
      const resolvedStartDate = isRentalOrder ? (this.product.startDate || '') : ''
      const resolvedEndDate = (isRentalOrder && resolvedStartDate) ? this.addDays(resolvedStartDate, resolvedDays) : ''
      const payload = {
        product_id: this.product.id || 0,
        sku: this.product.sku || '',
        sku_id: this.product.skuId || null,
        rental_plan_id: this.product.planId || null,
        approval_ref: this.approvalRef || null,
        qty: this.qty,
        type: ['rent', 'plan', 'custom', 'skill', 'accessory'].includes(this.product.type) ? this.product.type : 'buy',
        from: this.product.from || '',
        scene_id: this.product.sceneId || null,
        scene_revision_id: this.product.sceneRevisionId || null,
        scene: this.product.scene || '',
        rent_days: resolvedDays,
        rentPeriod: isRentalOrder ? `${resolvedDays}天` : '',
        startDate: resolvedStartDate,
        endDate: resolvedEndDate,
      }
      if (this.isSkillOrder && this.couponCode.trim()) {
        payload.coupon_code = this.couponCode.trim()
      }
      if (this.multiItems.length) {
        payload.items = this.multiItems.map(it => ({
          product_id: it.product_id || it.bagistoId || it.id,
          sku_id: it.sku_id || null,
          rental_plan_id: it.rental_plan_id || null,
          qty: Math.max(1, Number(it.qty) || 1),
          price: parseFloat(String(it.price).replace(/,/g, '')) || 0,
          rent_days: this.rentDays,
        }))
        delete payload.product_id
        delete payload.sku
        delete payload.qty
      }
      return payload
    },
    schedulePreview(delay = 250) {
      if (this._previewTimer) clearTimeout(this._previewTimer)
      if (!tobOrderApi || typeof tobOrderApi.preview !== 'function') return
      if (!this.multiItems.length && !(Number(this.product.id) > 0)) return
      if (delay <= 0) {
        this.fetchPreview()
        return
      }
      this._previewTimer = setTimeout(() => { this.fetchPreview() }, delay)
    },
    async fetchPreview() {
      if (!tobOrderApi || typeof tobOrderApi.preview !== 'function') return
      if (!this.multiItems.length && !(Number(this.product.id) > 0)) return
      const seq = ++this._previewSeq
      this.previewLoading = true
      this.previewError = ''
      try {
        const res = await tobOrderApi.preview(this.buildOrderCalcPayload())
        if (seq !== this._previewSeq) return
        const d = (res && res.data) || null
        if (d) {
          this.previewData = d
          if (this.isSkillOrder && this.couponCode.trim()) {
            this.couponAppliedValid = d.coupon_valid === true
            this.couponAppliedMsg = d.coupon_valid === true
              ? `已折抵 -¥${this.formatMoney(d.discount_amount || 0)}`
              : (d.coupon_message || '优惠码无效')
          } else {
            this.couponAppliedValid = null
            this.couponAppliedMsg = ''
          }
        }
      } catch (e) {
        if (seq !== this._previewSeq) return
        this.previewError = (e && e.message) || ''
      } finally {
        if (seq === this._previewSeq) this.previewLoading = false
      }
    },
    async verifyCoupon() {
      if (!this.couponCode.trim()) {
        this.couponAppliedValid = false
        this.couponAppliedMsg = '请先输入优惠码'
        return
      }
      await this.fetchPreview()
    },
    // ================ B 端发票抬头与备注 ================
    loadInvoiceHeaders() {
      if (!this.hasToken() || typeof invoiceApi === 'undefined' || !invoiceApi.headers) return
      invoiceApi.headers()
        .then((res) => {
          const rows = (res && Array.isArray(res.data)) ? res.data : []
          this.invoiceHeaders = rows
        })
        .catch(() => {})
    },
    openInvoicePicker() {
      if (!this.invoiceHeaders.length) this.loadInvoiceHeaders()
      this.showInvoicePicker = true
    },
    selectInvoiceHeader(hd) {
      this.selectedInvoiceHeaderId = hd ? hd.id : null
      this.showInvoicePicker = false
    },
    goManageInvoices() {
      this.showInvoicePicker = false
      uni.navigateTo({ url: '/pages/mine/invoices' })
    },
    appendRemarkTag(tag) {
      const cur = String(this.buyerRemark || '').trim()
      if (cur.includes(tag)) return
      const next = cur ? `${cur}；${tag}` : tag
      this.buyerRemark = next.slice(0, 500)
    },
    // ================ 数量 & 租期 ================
    increaseQty() {
      const stockCap = this.product && (this.product.type === 'rent' ? this.product.rentableStock : this.product.sellableStock)
      const cap = (stockCap !== null && stockCap !== undefined)
        ? Math.min(99, stockCap)
        : 99
      if (this.qty >= cap) {
        uni.showToast({ title: cap <= 0 ? '当前暂无可用库存' : `当前最多可选 ${cap} 台`, icon: 'none' })
        return
      }
      this.qty += 1
      this.schedulePreview()
    },
    decreaseQty() {
      if (this.qty > 1) {
        this.qty -= 1
        this.schedulePreview()
      }
    },
    changeMultiItemQty(idx, delta) {
      const target = this.multiItems[idx]
      if (!target) return
      const cap = (target.rentable_stock !== null && target.rentable_stock !== undefined)
        ? Math.min(99, target.rentable_stock)
        : 99
      const next = (Number(target.qty) || 1) + delta
      if (next < 1) return
      if (next > cap) {
        uni.showToast({ title: cap <= 0 ? '该机型当前暂无可租库存' : `该机型当前最多可租 ${cap} 台`, icon: 'none' })
        return
      }
      this.multiItems.splice(idx, 1, { ...target, qty: next })
      this.schedulePreview()
    },
    syncCheckoutRentDays(days) {
      const d = Math.max(1, Number(days) || 1)
      this.rentDays = d
      this.product.rentPeriod = `${d}天`
      if (this.product.startDate) {
        this.product.endDate = this.addDays(this.product.startDate, d)
      }
      this.schedulePreview()
    },
    selectCheckoutRentDays(days) {
      const d = Math.max(1, Number(days) || 1)
      if (d < this.effectiveMinRentDays) {
        uni.showToast({ title: `最低起租 ${this.effectiveMinRentDays} 天`, icon: 'none' })
        return
      }
      if (d > this.effectiveMaxRentDays) {
        uni.showToast({ title: `最长可租 ${this.effectiveMaxRentDays} 天`, icon: 'none' })
        return
      }
      this.syncCheckoutRentDays(d)
    },
    adjustCheckoutRentDays(delta) {
      const next = this.activeRentDays + delta
      if (next < this.effectiveMinRentDays) {
        uni.showToast({ title: `最低起租 ${this.effectiveMinRentDays} 天`, icon: 'none' })
        return
      }
      if (next > this.effectiveMaxRentDays) {
        uni.showToast({ title: `最长可租 ${this.effectiveMaxRentDays} 天`, icon: 'none' })
        return
      }
      this.syncCheckoutRentDays(next)
    },
    openCheckoutDatePicker() {
      const now = new Date()
      const nowY = now.getFullYear()
      this.checkoutYearList = [nowY, nowY + 1, nowY + 2]
      const base = this.product.startDate || `${nowY}-${String(now.getMonth() + 1).padStart(2, '0')}-${String(now.getDate()).padStart(2, '0')}`
      const [yy, mm, dd] = String(base).split('-').map(Number)
      const yi = Math.max(0, this.checkoutYearList.indexOf(yy))
      this.checkoutDateVal = [yi, Math.max(0, (mm || 1) - 1), Math.max(0, (dd || 1) - 1)]
      if (!this.product.startDate) {
        this.product.startDate = base
        this.product.endDate = this.addDays(base, this.activeRentDays)
      }
      this.showCheckoutDatePicker = true
    },
    checkoutDayColumn() {
      const y = this.checkoutYearList[this.checkoutDateVal[0]] || new Date().getFullYear()
      const m = (this.checkoutDateVal[1] || 0) + 1
      const n = new Date(y, m, 0).getDate()
      const arr = []
      for (let i = 1; i <= n; i++) arr.push(i)
      return arr
    },
    onCheckoutDateChange(e) {
      const [yi, mi, di] = (e && e.detail && e.detail.value) || [0, 0, 0]
      const y = this.checkoutYearList[yi] || this.checkoutYearList[0]
      const m = mi + 1
      const maxDay = new Date(y, m, 0).getDate()
      const d = Math.min(di + 1, maxDay)
      const nextStart = `${y}-${String(m).padStart(2, '0')}-${String(d).padStart(2, '0')}`
      const today = this.todayStr()
      if (nextStart < today) {
        const now = new Date()
        this.checkoutDateVal = [0, now.getMonth(), now.getDate() - 1]
        this.product.startDate = today
        this.product.endDate = this.addDays(today, this.activeRentDays)
        uni.showToast({ title: '起租日期不能早于今日', icon: 'none' })
        return
      }
      this.checkoutDateVal = [yi, mi, d - 1]
      this.product.startDate = nextStart
      this.product.endDate = this.addDays(nextStart, this.activeRentDays)
      this.schedulePreview()
    },

    // ================ 回填 ================
    // 与「我的-地址管理」共用同一个本地存储 addressList，避免死数据
    tryPrefillFromLocal() {
      const customer = uni.getStorageSync('customer')
      if (customer && customer.email) {
        this.form.email = customer.email
      }
      this.loadAddressList()
    },

    // 读取「我的-地址管理」地址列表（兼容数组 / JSON字符串 两种存储形式）
    readAddressList() {
      const raw = uni.getStorageSync('addressList')
      if (Array.isArray(raw)) return raw
      if (typeof raw === 'string' && raw) {
        try { return JSON.parse(raw) } catch (e) { /* 忽略解析错误 */ }
      }
      return []
    },

    // 加载地址列表，自动选中默认（或第一条）地址
    // 已登录:走后台接口;游客:本地存储(双模式)
    loadAddressList() {
      const token = uni.getStorageSync('token')
      if (token) {
        addressApi.getAddresses()
          .then((res) => {
            const list = ((res && res.data) || []).map(a => serverToLocal(a))
            this.addressList = list
            this.selectAddress(list.find(a => a.isDefault) || list[0] || null)
          })
          .catch((e) => {
            // 双模式(登录走接口 / 游客走本地):接口失败时回退本地已存地址是**有意**的降级,
            // 但留 warn —— 否则"接口一直挂、用户一直用旧地址"没人能发现。
            console.warn('[checkout] 地址接口失败,回退本地地址', e)
            const list = this.readAddressList()
            this.addressList = list
            this.selectAddress(list.find(a => a.isDefault) || list[0] || null)
          })
        return
      }
      const list = this.readAddressList()
      this.addressList = list
      this.selectAddress(list.find(a => a.isDefault) || list[0] || null)
    },

    // 选中一个地址 → 回填到订单表单
    selectAddress(addr) {
      if (!addr) {
        this.selectedAddressId = null
        this.form.name = ''
        this.form.phone = ''
        this.form.city = ''
        this.form.address = ''
        return
      }
      this.selectedAddressId = addr.id
      this.form.name = addr.name || ''
      this.form.phone = addr.phone || ''
      const parts = [addr.province, addr.city, addr.district].filter(Boolean)
      this.form.city = [...new Set(parts)].join(' ') || ''
      this.form.address = addr.detail || ''
    },

    // 完整地址拼接（省 + 市 + 区 + 详细地址）
    fullAddress(addr) {
      const parts = [addr.province, addr.city, addr.district, addr.detail].filter(Boolean)
      return [...new Set(parts)].join(' ')
    },

    // ================ 收货地址 - 新增 / 编辑 / 删除（与「我的」地址管理互通） ================
    manageAddress() {
      uni.navigateTo({ url: '/pages/mine/address?select=1' })
    },
    onAddrRegionPick(e) {
      const val = (e && e.detail && e.detail.value) || []
      if (val.length >= 2) {
        this.addrForm.province = val[0] || ''
        this.addrForm.city = val[1] || ''
        this.addrForm.district = val[2] || ''
      }
    },
    applyQuickCity(preset) {
      this.addrForm.province = preset.province
      this.addrForm.city = preset.city
      this.addrForm.district = preset.district
    },
    importWechatAddress() {
      if (typeof uni.chooseAddress !== 'function') {
        uni.showToast({ title: '当前环境不支持微信地址导入', icon: 'none' })
        return
      }
      uni.chooseAddress({
        success: (res) => {
          const payload = {
            name: res.userName || '',
            phone: res.telNumber || '',
            province: res.provinceName || '',
            city: res.cityName || '',
            district: res.countyName || '',
            detail: res.detailInfo || '',
            isDefault: this.addressList.length === 0,
          }
          if (this.hasToken()) {
            const customer = uni.getStorageSync('customer') || {}
            const serverPayload = localToServerPayload(payload, customer.email || '')
            addressApi.createAddress(serverPayload)
              .then(() => {
                uni.showToast({ title: '已导入微信地址', icon: 'success' })
                this.loadAddressList()
              })
              .catch(() => {
                this.editingAddrId = null
                this.addrForm = payload
                this.showAddrForm = true
              })
            return
          }
          this.editingAddrId = null
          this.addrForm = payload
          this.showAddrForm = true
        },
        fail: (err) => {
          if (!/cancel/i.test(String((err && err.errMsg) || ''))) {
            uni.showToast({ title: '导入微信地址失败', icon: 'none' })
          }
        },
      })
    },
    openAddForm() {
      this.editingAddrId = null
      this.addrForm = { name: '', phone: '', province: '', city: '', district: '', detail: '', isDefault: false }
      this.showAddrForm = true
    },
    editAddress(addr) {
      this.editingAddrId = addr.id
      this.addrForm = { ...addr }
      this.showAddrForm = true
    },
    closeAddrForm() {
      this.showAddrForm = false
    },
    onAddrSwitch(e) {
      this.addrForm.isDefault = !!e.detail.value
    },
    saveAddr() {
      const f = this.addrForm
      if (!f.name.trim()) { uni.showToast({ title: '请输入收货人姓名', icon: 'none' }); return }
      if (!/^1\d{10}$/.test(f.phone.trim())) { uni.showToast({ title: '请输入正确的手机号', icon: 'none' }); return }
      if (!f.province.trim()) { uni.showToast({ title: '请输入省份', icon: 'none' }); return }
      if (!f.city.trim()) { uni.showToast({ title: '请输入城市', icon: 'none' }); return }
      if (!f.district.trim() && !(this.editingAddrId !== null && f.server)) { uni.showToast({ title: '请输入区/县', icon: 'none' }); return }
      if (!f.detail.trim()) { uni.showToast({ title: '请输入详细地址', icon: 'none' }); return }

      // 已登录:走后台接口(真实新增/更新)
      if (uni.getStorageSync(TOKEN_KEY)) {
        const customer = uni.getStorageSync('customer') || {}
        const payload = localToServerPayload({ ...f, name: f.name.trim(), phone: f.phone.trim() }, customer.email || '')
        const req = this.editingAddrId !== null
          ? addressApi.updateAddress(this.editingAddrId, payload)
          : addressApi.createAddress(payload)
        req
          .then(() => {
            uni.showToast({ title: '保存成功', icon: 'success' })
            this.showAddrForm = false
            this.editingAddrId = null
            this.loadAddressList()
          })
          .catch((err) => uni.showToast({ title: (err && err.message) || '保存失败', icon: 'none' }))
        return
      }

      // 游客:本地存储
      const payload = {
        name: f.name.trim(),
        phone: f.phone.trim(),
        province: f.province.trim(),
        city: f.city.trim(),
        district: f.district.trim(),
        detail: f.detail.trim(),
        isDefault: !!f.isDefault,
      }
      let list = this.readAddressList()
      if (payload.isDefault) {
        list = list.map(a => ({ ...a, isDefault: false }))
      }
      if (this.editingAddrId !== null) {
        list = list.map(a => (a.id === this.editingAddrId ? { ...a, ...payload } : a))
      } else {
        if (!list.length) payload.isDefault = true
        payload.id = Date.now() + Math.floor(Math.random() * 1000)
        list.unshift(payload)
      }
      uni.setStorageSync('addressList', list)
      this.addressList = list
      this.showAddrForm = false
      this.editingAddrId = null
      this.selectAddress(list.find(a => a.isDefault) || list[0] || null)
      uni.showToast({ title: '保存成功', icon: 'success' })
    },
    deleteAddr() {
      uni.showModal({
        title: '提示',
        content: '确认删除该地址吗？',
        success: (res) => {
          if (!res.confirm) return
          const id = this.editingAddrId
          if (uni.getStorageSync(TOKEN_KEY) && id && !String(id).startsWith('local_')) {
            addressApi.deleteAddress(id)
              .then(() => {
                this.showAddrForm = false
                this.editingAddrId = null
                uni.showToast({ title: '已删除', icon: 'success' })
                this.loadAddressList()
              })
              .catch((err) => uni.showToast({ title: (err && err.message) || '删除失败', icon: 'none' }))
            return
          }
          let list = this.readAddressList().filter(a => a.id !== id)
          if (!list.find(a => a.isDefault) && list.length) list[0].isDefault = true
          uni.setStorageSync('addressList', list)
          this.addressList = list
          this.showAddrForm = false
          this.editingAddrId = null
          this.selectAddress(list.find(a => a.isDefault) || list[0] || null)
          uni.showToast({ title: '已删除', icon: 'success' })
        }
      })
    },

    // 下单（含意向）成功后，把本次收货地址同步回「我的-地址管理」，保持两端一致
    syncAddressToMine() {
      // 已登录:地址已存后台,无需写本地(游客才走本地地址簿)
      if (uni.getStorageSync('token')) return
      const v = this.form
      if (!v.name.trim() || !v.phone.trim() || !v.city.trim()) return
      const list = this.readAddressList()
      const detail = v.address.trim()
      const exists = list.find(a => a.name === v.name.trim() && a.phone === v.phone.trim() && (a.detail || '') === detail)
      if (exists) return
      const parts = v.city.split(' ').filter(Boolean)
      list.unshift({
        id: Date.now() + Math.floor(Math.random() * 1000),
        name: v.name.trim(),
        phone: v.phone.trim(),
        province: parts[0] || '',
        city: parts[1] || parts[0] || '',
        district: parts[2] || '',
        detail,
        isDefault: list.length === 0,
      })
      uni.setStorageSync('addressList', list)
    },

    checkoutSubmissionSlot() {
      const scope = sceneAccountScope()
      if (this.multiItems.length) {
        const sig = this.multiItems
          .map(it => `${it.product_id || it.bagistoId || it.id}x${Math.max(1, Number(it.qty) || 1)}`)
          .join(',')
        return `checkout_pending_v2:${scope}:multi:${sig}:${this.rentDays}`
      }
      return `checkout_pending_v2:${scope}:${this.product.type || 'buy'}:${this.product.id || 0}:${this.product.skuId || 0}:${this.product.planId || 0}`
    },

    // ================ 提交订单（完整购买路径，强制登录） ================
    async submitOrder() {
      if (this.submitting) return

      // 全品类强制登录：直接在当前页弹出 AuthModal 原地登录
      if (!uni.getStorageSync(TOKEN_KEY)) {
        this.showAuthModal = true
        return
      }

      const v = this.form
      if (!v.name.trim()) { uni.showToast({ title: this.isSkillOrder ? '请输入联系人姓名' : '请输入收货人姓名', icon: 'none' }); return }
      if (!v.phone.trim() || !/^1\d{10}$/.test(v.phone.trim())) { uni.showToast({ title: '请输入正确的手机号', icon: 'none' }); return }
      if (!this.isSkillOrder) {
        if (!v.city.trim()) { uni.showToast({ title: '请输入所在城市', icon: 'none' }); return }
        if (!v.address.trim()) { uni.showToast({ title: '请输入详细地址', icon: 'none' }); return }
      }

      const isRentalOrder = this.multiItems.length > 0 || this.product.type === 'rent' || this.product.type === 'plan'
      const resolvedDays = this.multiItems.length
        ? Math.max(1, Number(this.rentDays) || 1)
        : (isRentalOrder ? Math.max(1, parseInt(this.product.rentPeriod, 10) || Number(this.rentDays) || 1) : 1)
      if (isRentalOrder) {
        if (resolvedDays < this.effectiveMinRentDays) {
          uni.showToast({ title: `所选机型最低起租 ${this.effectiveMinRentDays} 天`, icon: 'none' })
          return
        }
        if (resolvedDays > this.effectiveMaxRentDays) {
          uni.showToast({ title: `所选机型最长可租 ${this.effectiveMaxRentDays} 天`, icon: 'none' })
          return
        }
      }
      const resolvedStartDate = isRentalOrder ? (this.product.startDate || '') : ''
      const resolvedEndDate = (isRentalOrder && resolvedStartDate) ? this.addDays(resolvedStartDate, resolvedDays) : ''

      this.submitting = true
      uni.showLoading({ title: '提交订单中...', mask: true })

      // 租/买/配件/技能统一走 TOB 统一下单：直接创建真实后台订单
      try {
        const payload = {
          product_id: this.product.id || 0,
          sku: this.product.sku || '',
          sku_id: this.product.skuId || null, rental_plan_id: this.product.planId || null,
          approval_ref: this.approvalRef || null,
          confirm_price: true,
          name: v.name,
          product_name: this.product.name,
          price: parseFloat(String(this.product.price).replace(/,/g, '')) || 0,
          qty: this.qty,
          type: ['rent', 'plan', 'custom', 'skill', 'accessory'].includes(this.product.type) ? this.product.type : 'buy',
          from: this.product.from || '',
          scene_id: this.product.sceneId || null,
          scene_revision_id: this.product.sceneRevisionId || null,
          scene: this.product.scene || '',
          phone: v.phone,
          city: this.isSkillOrder ? (v.city.trim() || '线上交付') : v.city,
          address: this.isSkillOrder ? (v.address.trim() || '线上授权交付') : v.address,
          email: v.email || '',
          buyer_remark: this.buyerRemark.trim() || null,
          invoice_header_id: this.selectedInvoiceHeaderId || null,
          rent_days: resolvedDays,
          rentPeriod: isRentalOrder ? `${resolvedDays}天` : '',
          startDate: resolvedStartDate,
          endDate: resolvedEndDate,
        }
        if (this.isSkillOrder && this.couponCode.trim()) {
          payload.coupon_code = this.couponCode.trim()
        }
        if (this.isSkillOrder && this.product.deviceId) {
          payload.device_id = this.product.deviceId
        }
        if (this.multiItems.length) {
          payload.items = this.multiItems.map(it => ({
            product_id: it.product_id || it.bagistoId || it.id,
            sku_id: it.sku_id || null, rental_plan_id: it.rental_plan_id || null,
            qty: Math.max(1, Number(it.qty) || 1),
            price: parseFloat(String(it.price).replace(/,/g, '')) || 0,
            rent_days: this.rentDays,
          }))
          delete payload.product_id
          delete payload.sku
          delete payload.price
          delete payload.qty
        }
        // 按商品/配置/租期隔离提交号，避免切换商品复用旧 submission_key 触发 409 CONFLICT
        const slot = this.checkoutSubmissionSlot()
        payload.submission_key = uni.getStorageSync(slot) || sceneCommandKey()
        uni.setStorageSync(slot, payload.submission_key)
        let res
        try {
          res = await tobOrderApi.create(payload)
        } catch (e) {
          if (e.statusCode >= 400 && e.statusCode < 500) uni.removeStorageSync(slot)
          if (e.code === 'PRICE_CHANGED' && e.data) {
            const target = payload.items
              ? this.multiItems.find(it => Number(it.product_id || it.bagistoId || it.id) === Number(e.data.product_id))
              : this.product
            if (target) target.price = String(e.data.unit_price)
            this.previewData = null
            uni.hideLoading()
            this.submitting = false
            uni.showModal({ title: '价格已更新', content: e.message, showCancel: false })
            return
          }
          throw e
        }
        if (!res || res.success !== true || !res.order_id) throw new Error((res && res.message) || '服务端尚未确认创建订单，请重试')
        uni.removeStorageSync(slot)
        if (!this.isSkillOrder) this.syncAddressToMine()
        uni.hideLoading()
        this.submitting = false

        // 写入下单成功页即时快照，跳转至下单成功与双通道付款引导页
        uni.setStorageSync('lastOrderResult', {
          ...res,
          product_name: this.product.name,
          product_image: this.product.image || '',
          sku_name: this.product.skuName || '',
          plan_name: this.product.planName || '',
          start_date: resolvedStartDate,
          end_date: resolvedEndDate,
          rent_days: resolvedDays,
        })
        uni.setStorageSync('orderNeedRefresh', Date.now())
        uni.setStorageSync('orderStatus', 'pending')

        const resultUrl = '/pages/order/result?id=' + encodeURIComponent(String(res.order_id))
        if (typeof uni.redirectTo === 'function') {
          uni.redirectTo({
            url: resultUrl,
            fail: () => uni.switchTab({ url: '/pages/order/index' }),
          })
        } else {
          uni.switchTab({ url: '/pages/order/index' })
        }
      } catch (e) {
        uni.hideLoading(); this.submitting = false
        uni.showToast({ title: (e && e.message) || '订单未能提交，请重试', icon: 'none' })
      }
    },

    // v3.4:为订单发起支付。资质未就绪时后端返回 mock 网关参数 —— 如实提示,不伪造支付成功。
    // 资质就绪后网关返回微信参数,这里走 uni.requestPayment(wxpay)。
    async payOrder(orderId) {
      if (!orderId) return
      try {
        const res = await paymentApi.create(orderId)
        const params = (res && res.data && res.data.params) || {}
        if (params.mock) {
          if (!this.features.enableMockPay) {
            uni.showToast({ title: '在线支付审核中，请在订单页联系客服对公/扫码付款', icon: 'none' })
            return
          }
          const outTradeNo = (res && res.data && res.data.out_trade_no) || ''
          const amount = (res && res.data && res.data.amount) || this.productTotal
          if (outTradeNo) {
            await paymentApi.mockCallback({ out_trade_no: outTradeNo, mock_paid: 1, amount })
          }
          uni.showToast({ title: '模拟支付已完成（本地联调）', icon: 'none' })
          return
        }
        // 真实微信支付(资质就绪后生效)
        uni.requestPayment({
          provider: 'wxpay',
          timeStamp: params.timeStamp,
          nonceStr: params.nonceStr,
          package: params.package,
          signType: params.signType,
          paySign: params.paySign,
          success: () => uni.showToast({ title: '支付成功', icon: 'success' }),
          fail: () => uni.showToast({ title: '支付已取消', icon: 'none' }),
        })
      } catch (e) {
        uni.showToast({ title: (e && e.message) || '发起支付失败', icon: 'none' })
      }
    },
    // 从 storeAddress 返回的配送费率中挑选第一个可用方法（形如 flatrate_flatrate）
    // 注意：Bagisto 返回的 shippingMethods 是「按承运商编码为键的对象」(如 {flatrate:{rates:[...]}})，需转成数组再遍历
    pickShippingMethod(data) {
      const sm = data && data.shippingMethods
      if (!sm) return null
      const groups = Array.isArray(sm) ? sm : Object.values(sm)
      for (const g of groups) {
        const rates = Array.isArray(g) ? g : (g && g.rates)
        if (Array.isArray(rates)) {
          for (const r of rates) {
            if (r && r.method) return r.method
          }
        }
      }
      return null
    },

    // 从 storeShipping 返回的支付方式中挑选第一个（兼容纯数组 / {data:[...]} / {payment_methods:[...]} 三种结构）
    pickPayment(methods) {
      const list = Array.isArray(methods)
        ? methods
        : (methods
          ? (Array.isArray(methods.data) ? methods.data : (Array.isArray(methods.payment_methods) ? methods.payment_methods : []))
          : [])
      for (const p of list) {
        if (p && p.method) return p.method
      }
      return null
    },

    // ================ 工具 ================
    hasToken() {
      return !!uni.getStorageSync('token')
    },
    formatMoney(value) {
      return Number(value || 0).toLocaleString('en-US')
    },

    // ================ 工具 ================
    addDays(dateStr, days) {
      if (!dateStr) return ''
      const [yy, mm, dd] = String(dateStr).split('-').map(Number)
      const d = new Date(yy, (mm || 1) - 1, dd || 1)
      d.setDate(d.getDate() + (days || 0))
      return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`
    },

    safeParse(str) {
      if (!str) return null
      for (const s of [String(str), decodeURIComponent(String(str))]) {
        try { return JSON.parse(s) } catch (e) {}
      }
      return null
    },

    goBack() {
      uni.navigateBack({ fail: () => uni.switchTab({ url: '/pages/robot/index' }) })
    },
  },
}
</script>

<style scoped>
.checkout-page {
  height: 100vh;
  background: #f5f7fa;
  display: flex;
  flex-direction: column;
}

/* ===== 顶部导航 ===== */
.sub-nav {
  display: flex;
  align-items: center;
  background: #ffffff;
  padding: 88rpx 24rpx 20rpx;
  flex-shrink: 0;
  border-bottom: 1rpx solid #f1f5f9;
}
.nav-back {
  display: flex;
  align-items: center;
  gap: 4rpx;
  padding: 8rpx 16rpx 8rpx 8rpx;
}
.nav-back:active { background: #f1f5f9; }
.back-icon {
  font-size: 48rpx;
  font-weight: 300;
  color: #1A2A3A;
  line-height: 1;
}
.back-text {
  font-size: 28rpx;
  color: #1A2A3A;
  font-weight: 500;
}
.nav-title {
  flex: 1;
  text-align: center;
  font-size: 34rpx;
  font-weight: 700;
  color: #1A2A3A;
  letter-spacing: 2rpx;
}
.nav-placeholder { width: 130rpx; }

/* ===== 滚动区 ===== */
.checkout-scroll {
  flex: 1;
  min-height: 0;
  padding: 20rpx 24rpx 0;
  box-sizing: border-box;
}

/* ===== 商品卡 ===== */
.product-card {
  background: #ffffff;
  border-radius: 24rpx;
  padding: 20rpx;
  display: flex;
  align-items: center;
  margin-bottom: 20rpx;
  box-shadow: 0 4rpx 16rpx rgba(66, 145, 246, 0.06);
}
.product-image {
  width: 140rpx;
  height: 140rpx;
  border-radius: 16rpx;
  display: flex;
  align-items: center;
  justify-content: center;
  flex-shrink: 0;
  margin-right: 20rpx;
}
.product-icon { font-size: 72rpx; }
.product-img {
  width: 100%;
  height: 100%;
  border-radius: 16rpx;
  display: block;
  object-fit: cover;
}
.product-info { flex: 1; min-width: 0; }
.product-name {
  font-size: 30rpx;
  font-weight: 700;
  color: #1A2A3A;
}
.product-sub {
  font-size: 22rpx;
  color: #6B7A8A;
  margin-top: 6rpx;
  display: block;
}
.product-price-row {
  margin-top: 10rpx;
  display: flex;
  align-items: baseline;
}
.product-price {
  font-size: 34rpx;
  font-weight: 700;
  color: #FF7820;
}
.product-unit {
  font-size: 22rpx;
  color: #9CA3AF;
  margin-left: 4rpx;
}

/* ===== 数量 ===== */
.qty-section {
  background: #ffffff;
  border-radius: 24rpx;
  padding: 24rpx;
  display: flex;
  align-items: center;
  justify-content: space-between;
  margin-bottom: 20rpx;
}
.qty-label { font-size: 28rpx; font-weight: 600; color: #1A2A3A; }
.stepper { display: flex; align-items: center; gap: 12rpx; }
.step-btn {
  width: 60rpx;
  height: 60rpx;
  border-radius: 16rpx;
  background: #E8F4FD;
  color: #4291F6;
  font-size: 36rpx;
  display: flex;
  align-items: center;
  justify-content: center;
}
.step-btn:active { opacity: 0.7; }
.step-num {
  min-width: 64rpx;
  text-align: center;
  font-size: 32rpx;
  font-weight: 600;
  color: #1A2A3A;
}

/* ===== 租用信息 ===== */
.rent-info-row {
  display: flex;
  align-items: center;
  justify-content: space-between;
  padding: 14rpx 0;
  border-bottom: 1rpx solid #f1f5f9;
}
.rent-info-row:last-child { border-bottom: none; }
.rent-info-label { font-size: 24rpx; color: #6b7a8a; }
.rent-info-value { font-size: 24rpx; color: #1a2a3a; font-weight: 500; }

/* ===== 信息卡 ===== */
.info-card, .summary-card {
  background: #ffffff;
  border-radius: 24rpx;
  padding: 24rpx;
  margin-bottom: 20rpx;
  box-shadow: 0 4rpx 16rpx rgba(66, 145, 246, 0.06);
}
.card-title {
  font-size: 28rpx;
  font-weight: 700;
  color: #1A2A3A;
  margin-bottom: 8rpx;
}
.form-group { }
.form-item {
  display: flex;
  align-items: center;
  padding: 20rpx 0;
  border-bottom: 2rpx solid #f1f5f9;
}
.form-item:last-child { border-bottom: none; }
.form-label {
  width: 200rpx;
  font-size: 26rpx;
  color: #1A2A3A;
  flex-shrink: 0;
}
.required { color: #ef4444; }
.optional { color: #9aaab8; font-weight: 400; font-size: 22rpx; }
.form-input { flex: 1; font-size: 26rpx; color: #1A2A3A; }

/* ===== 收货地址 - 选择列表 ===== */
.card-title-row {
  display: flex;
  align-items: center;
  justify-content: space-between;
  margin-bottom: 8rpx;
}
.card-manage {
  font-size: 24rpx;
  color: #4291F6;
  font-weight: 500;
}
.addr-select-list {
  display: flex;
  flex-direction: column;
  gap: 16rpx;
}
.addr-select-item {
  display: flex;
  align-items: center;
  gap: 16rpx;
  background: #F8FAFD;
  border: 2rpx solid #EEF2F7;
  border-radius: 16rpx;
  padding: 18rpx 16rpx;
  transition: all 0.2s;
}
.addr-select-item.active {
  background: #E8F4FD;
  border-color: #4291F6;
}
.addr-radio {
  width: 36rpx;
  height: 36rpx;
  border-radius: 50%;
  border: 2rpx solid #C4D0DE;
  background: #ffffff;
  flex-shrink: 0;
  display: flex;
  align-items: center;
  justify-content: center;
  box-sizing: border-box;
}
.addr-radio.checked {
  border-color: #4291F6;
}
.addr-radio-dot {
  width: 18rpx;
  height: 18rpx;
  border-radius: 50%;
  background: #4291F6;
}
.addr-info {
  flex: 1;
  min-width: 0;
  display: flex;
  flex-direction: column;
}
.addr-top {
  display: flex;
  align-items: center;
  gap: 12rpx;
  margin-bottom: 4rpx;
}
.addr-name {
  font-size: 28rpx;
  font-weight: 600;
  color: #1A2A3A;
}
.addr-phone {
  font-size: 24rpx;
  color: #6B7A8A;
}
.addr-default {
  font-size: 18rpx;
  color: #4291F6;
  background: #E8F4FD;
  border: 1rpx solid #B3D5FF;
  padding: 2rpx 12rpx;
  border-radius: 12rpx;
  font-weight: 500;
}
.addr-detail {
  font-size: 22rpx;
  color: #4A5A6A;
  line-height: 1.4;
  display: -webkit-box;
  -webkit-line-clamp: 2;
  -webkit-box-orient: vertical;
  overflow: hidden;
}
.addr-edit {
  font-size: 22rpx;
  color: #4291F6;
  padding: 4rpx 16rpx;
  border-radius: 16rpx;
  background: #E8F4FD;
  flex-shrink: 0;
}
.addr-empty {
  display: flex;
  flex-direction: column;
  align-items: center;
  padding: 40rpx 0 20rpx;
}
.addr-empty-icon { font-size: 48rpx; }
.addr-empty-text {
  font-size: 24rpx;
  color: #9CA3AF;
  margin-top: 12rpx;
}
.btn-add-address {
  margin-top: 20rpx;
  background: #F0F7FD;
  border: 2rpx dashed #9CC7F5;
  border-radius: 16rpx;
  padding: 20rpx 0;
  text-align: center;
  color: #4291F6;
  font-size: 26rpx;
  font-weight: 500;
}
.btn-add-address:active {
  opacity: 0.7;
}

/* ===== 收货地址 - 新增/编辑弹窗 ===== */
.addr-form-mask {
  position: fixed;
  top: 0;
  left: 0;
  right: 0;
  bottom: 0;
  background: rgba(0, 0, 0, 0.5);
  z-index: 600;
  display: flex;
  align-items: center;
  justify-content: center;
}
.addr-form {
  width: 620rpx;
  max-height: 80vh;
  background: #ffffff;
  border-radius: 24rpx;
  overflow: hidden;
  display: flex;
  flex-direction: column;
}
.addr-form-header {
  display: flex;
  align-items: center;
  justify-content: space-between;
  padding: 24rpx 30rpx 16rpx;
  border-bottom: 1rpx solid #f1f5f9;
  flex-shrink: 0;
}
.addr-form-title {
  font-size: 32rpx;
  font-weight: 700;
  color: #1A2A3A;
}
.addr-form-close {
  font-size: 36rpx;
  color: #9CA3AF;
  padding: 4rpx 8rpx;
}
.addr-form-body {
  flex: 1;
  min-height: 0;
  padding: 0 30rpx;
  box-sizing: border-box;
}
.addr-form-item {
  display: flex;
  align-items: center;
  padding: 22rpx 0;
  border-bottom: 1rpx solid #f1f5f9;
}
.addr-form-item:last-child { border-bottom: none; }
.addr-form-label {
  width: 150rpx;
  font-size: 26rpx;
  color: #1A2A3A;
  font-weight: 500;
  flex-shrink: 0;
}
.addr-form-input {
  flex: 1;
  font-size: 26rpx;
  color: #1A2A3A;
}
.addr-form-textarea {
  flex: 1;
  height: 96rpx;
  font-size: 26rpx;
  color: #1A2A3A;
}
.addr-switch-item {
  justify-content: space-between;
}
.addr-switch-item .addr-form-label { width: auto; }
.addr-form-actions {
  display: flex;
  gap: 16rpx;
  padding: 20rpx 30rpx calc(20rpx + env(safe-area-inset-bottom));
  border-top: 1rpx solid #f1f5f9;
  flex-shrink: 0;
}
.addr-form-btn {
  flex: 1;
  padding: 22rpx 0;
  border-radius: 20rpx;
  text-align: center;
  font-size: 28rpx;
  font-weight: 600;
}
.addr-form-btn.cancel {
  background: #f1f5f9;
  color: #6B7A8A;
}
.addr-form-btn.save {
  background: #4291F6;
  color: #ffffff;
}
.addr-form-btn.del {
  background: #fee2e2;
  color: #ef4444;
  flex: 0 0 auto;
  padding: 22rpx 32rpx;
}
.addr-form-btn:active {
  opacity: 0.8;
}

/* ===== 订单摘要 ===== */
.summary-row {
  display: flex;
  justify-content: space-between;
  align-items: center;
  padding: 14rpx 0;
}
.summary-label { font-size: 24rpx; color: #6B7A8A; }
.summary-value { font-size: 24rpx; color: #1A2A3A; font-weight: 500; }
.summary-row.total { border-top: 2rpx solid #f1f5f9; margin-top: 6rpx; padding-top: 20rpx; }
.summary-price {
  font-size: 36rpx;
  font-weight: 700;
  color: #FF7820;
}

/* ===== 优惠码(技能单 · B-18) ===== */
.coupon-row {
  margin-top: 8rpx;
}
.coupon-input {
  height: 76rpx;
  padding: 0 24rpx;
  background: #F5F8FD;
  border: 2rpx solid #E2EAF7;
  border-radius: 16rpx;
  font-size: 26rpx;
  color: #1A2A3A;
}
.coupon-placeholder {
  color: #9AA8B8;
  font-size: 26rpx;
}
.coupon-hint {
  margin-top: 12rpx;
  font-size: 22rpx;
  color: #6B7A8A;
}

/* ===== 提交栏 ===== */
.submit-bar {
  flex-shrink: 0;
  background: #ffffff;
  padding: 20rpx 24rpx calc(20rpx + env(safe-area-inset-bottom));
  display: flex;
  align-items: center;
  justify-content: space-between;
  border-top: 2rpx solid #f1f5f9;
}
.submit-left { display: flex; align-items: baseline; gap: 8rpx; }
.submit-total-label { font-size: 24rpx; color: #6B7A8A; }
.submit-total {
  font-size: 40rpx;
  font-weight: 700;
  color: #FF7820;
}
.submit-btn {
  background: linear-gradient(135deg, #4291F6, #6EB5FF);
  color: #fff;
  padding: 24rpx 64rpx;
  border-radius: 48rpx;
  font-size: 30rpx;
  font-weight: 600;
  box-shadow: 0 6rpx 20rpx rgba(66, 145, 246, 0.3);
}
.submit-btn:active { opacity: 0.85; }
.submit-btn.disabled { opacity: 0.6; pointer-events: none; }

/* ===== 场景租用横幅 ===== */
.scene-banner {
  background: linear-gradient(135deg, #EEF4FF 0%, #F7FAFF 100%);
  border: 2rpx solid #C8DCFF;
  border-radius: 20rpx;
  padding: 20rpx 24rpx;
  margin-bottom: 20rpx;
}
.scene-banner-head {
  display: flex;
  align-items: center;
  gap: 12rpx;
  margin-bottom: 8rpx;
}
.scene-banner-tag {
  font-size: 20rpx;
  font-weight: 600;
  color: #165DFF;
  background: #DCE8FF;
  border-radius: 999rpx;
  padding: 4rpx 14rpx;
}
.scene-banner-title {
  font-size: 28rpx;
  font-weight: 700;
  color: #102F6E;
}
.scene-banner-desc {
  display: block;
  font-size: 22rpx;
  line-height: 1.5;
  color: #4A5A6A;
}

/* ===== 多机合单商品清单 ===== */
.multi-item { display: flex; align-items: center; gap: 16rpx; padding: 14rpx 0; border-bottom: 1px solid #F1F5F9; }
.multi-item:last-of-type { border-bottom: none; }
.multi-img { width: 88rpx; height: 88rpx; border-radius: 12rpx; display: flex; align-items: center; justify-content: center; flex-shrink: 0; overflow: hidden; }
.multi-img-img { width: 100%; height: 100%; }
.multi-icon { font-size: 44rpx; }
.multi-info { flex: 1; min-width: 0; display: flex; flex-direction: column; gap: 4rpx; }
.multi-name { font-size: 28rpx; font-weight: 600; color: #1F2937; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.multi-scene { font-size: 22rpx; color: #6B7280; }
.multi-price-box { display: flex; align-items: baseline; flex-shrink: 0; margin-top: 2rpx; }
.multi-price { font-size: 28rpx; font-weight: 700; color: #FF7820; }
.multi-unit { font-size: 20rpx; color: #6B7280; margin-left: 2rpx; }
.multi-stepper { display: flex; align-items: center; gap: 10rpx; flex-shrink: 0; }
.multi-step-btn { width: 48rpx; height: 48rpx; border-radius: 12rpx; background: #E8F4FD; color: #165DFF; font-size: 28rpx; font-weight: 700; display: flex; align-items: center; justify-content: center; }
.multi-step-num { min-width: 36rpx; text-align: center; font-size: 26rpx; font-weight: 600; color: #1A2A3A; }
.deposit-note { font-size: 22rpx; color: #64748B; }
.rent-day-chips { display: flex; gap: 12rpx; flex-wrap: wrap; }
.day-chip { font-size: 24rpx; color: #475569; background: #F1F5F9; border-radius: 24rpx; padding: 8rpx 22rpx; }
.day-chip.active { background: #165DFF; color: #fff; }
.day-chip.disabled { opacity: 0.4; }
.rent-days-row { flex-direction: column; align-items: stretch; gap: 14rpx; }
.rent-days-head { display: flex; align-items: center; justify-content: space-between; width: 100%; }
.checkout-day-stepper { display: flex; align-items: center; gap: 12rpx; }
.checkout-date-modal { width: 620rpx; background: #ffffff; border-radius: 24rpx; overflow: hidden; display: flex; flex-direction: column; }
.checkout-pv-item { height: 68rpx; line-height: 68rpx; text-align: center; font-size: 26rpx; color: #1A2A3A; }
.date-pill { display: inline-flex; align-items: center; gap: 4rpx; font-size: 26rpx; color: #165DFF; background: #EAF1FF; border-radius: 28rpx; padding: 8rpx 20rpx; }
.pv-arrow { color: #94A3B8; font-size: 22rpx; margin-left: 4rpx; }
.date-pv { height: 400rpx; background: #fff; border-radius: 16rpx; }
.login-guard-banner { display: flex; align-items: center; justify-content: space-between; gap: 16rpx; background: #EEF4FF; border: 2rpx solid #BFDBFE; border-radius: 20rpx; padding: 20rpx 24rpx; margin-bottom: 20rpx; }
.login-guard-info { flex: 1; min-width: 0; }
.login-guard-title { display: block; font-size: 28rpx; font-weight: 700; color: #102F6E; }
.login-guard-desc { display: block; font-size: 22rpx; color: #475569; margin-top: 4rpx; }
.login-guard-btn { flex-shrink: 0; padding: 12rpx 24rpx; border-radius: 999rpx; background: #165DFF; color: #FFFFFF; font-size: 24rpx; font-weight: 600; }
.product-spec-tags { display: flex; flex-wrap: wrap; gap: 8rpx; margin-top: 6rpx; }
.spec-pill { font-size: 20rpx; color: #165DFF; background: #EEF4FF; padding: 2rpx 12rpx; border-radius: 999rpx; }
.skill-delivery-badge { font-size: 22rpx; color: #059669; background: #ECFDF5; padding: 4rpx 14rpx; border-radius: 999rpx; font-weight: 600; }
.compact-card { padding: 20rpx 24rpx; }
.collapsible-row { display: flex; align-items: center; justify-content: space-between; }
.collapsible-label { font-size: 26rpx; font-weight: 600; color: #334155; }
.collapsible-val { font-size: 24rpx; color: #165DFF; }
.collapsible-body { margin-top: 14rpx; }
.addr-action-row { display: flex; gap: 16rpx; margin-top: 16rpx; align-items: center; }
.addr-action-row .btn-add-address { margin-top: 0; }
.flex-1 { flex: 1; }
.btn-wx-address { padding: 20rpx 22rpx; border-radius: 16rpx; background: #ECFDF5; border: 2rpx solid #A7F3D0; color: #047857; font-size: 24rpx; font-weight: 600; white-space: nowrap; }
.region-picker-bar { display: flex; align-items: center; justify-content: space-between; padding: 18rpx 20rpx; background: #F0F6FF; border: 1rpx solid #BFDBFE; border-radius: 14rpx; margin-bottom: 14rpx; }
.region-picker-text { font-size: 26rpx; color: #1E3A8A; }
.region-picker-arrow { font-size: 24rpx; color: #165DFF; font-weight: 600; }
.preset-city-row { display: flex; flex-wrap: wrap; gap: 10rpx; margin-bottom: 14rpx; }
.preset-city-chip { font-size: 22rpx; color: #1E40AF; background: #EEF4FF; padding: 6rpx 16rpx; border-radius: 999rpx; }
.b2b-row { display: flex; align-items: center; justify-content: space-between; padding-bottom: 20rpx; margin-bottom: 18rpx; border-bottom: 1rpx solid #F1F5F9; }
.b2b-label { font-size: 26rpx; font-weight: 600; color: #1A2A3A; }
.b2b-value-wrap { display: flex; align-items: center; gap: 6rpx; max-width: 65%; }
.b2b-value { font-size: 25rpx; color: #475569; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.remark-block { display: flex; flex-direction: column; gap: 12rpx; }
.remark-textarea { width: 100%; min-height: 120rpx; padding: 16rpx 20rpx; box-sizing: border-box; background: #F8FAFC; border: 1rpx solid #E2E8F0; border-radius: 14rpx; font-size: 25rpx; color: #1A2A3A; }
.remark-tags { display: flex; flex-wrap: wrap; gap: 10rpx; }
.remark-tag { font-size: 22rpx; color: #165DFF; background: #EEF4FF; padding: 6rpx 16rpx; border-radius: 999rpx; }
.coupon-apply-btn { flex-shrink: 0; padding: 0 24rpx; height: 72rpx; line-height: 72rpx; border-radius: 12rpx; background: #165DFF; color: #FFFFFF; font-size: 24rpx; font-weight: 600; margin-left: 12rpx; }
.coupon-status { font-size: 22rpx; margin-top: 10rpx; }
.coupon-status.valid { color: #059669; font-weight: 600; }
.coupon-status.invalid { color: #DC2626; }
.preview-tag { font-size: 20rpx; color: #64748B; background: #F1F5F9; padding: 4rpx 12rpx; border-radius: 999rpx; }
.preview-tag.ok { color: #059669; background: #ECFDF5; }
.discount-val { color: #059669 !important; font-weight: 600; }
.pay-cap { color: #165DFF !important; font-size: 23rpx; }
.invoice-modal { max-height: 70vh; }
.invoice-list-scroll { max-height: 460rpx; padding: 12rpx 24rpx; box-sizing: border-box; }
.invoice-pick-item { padding: 20rpx; border-radius: 16rpx; border: 2rpx solid #E2E8F0; background: #F8FAFC; margin-bottom: 14rpx; }
.invoice-pick-item.active { border-color: #165DFF; background: #EEF4FF; }
.invoice-pick-title { display: block; font-size: 27rpx; font-weight: 600; color: #0F172A; }
.invoice-pick-sub { display: block; font-size: 22rpx; color: #64748B; margin-top: 4rpx; }
</style>
