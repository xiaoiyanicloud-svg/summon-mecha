<template>
	<view class="order-detail-page">
		<!-- 导航栏 -->
		<nav-bar title="订单详情" variant="pill" />

		<!-- 加载 / 故障:加载中转圈;拉取失败走「取不到」,而不是伪造成「订单不存在」 -->
		<state-view
			v-if="loading || loadError"
			:loading="loading"
			:error="loadError"
			compact
			btn-color="#2563eb"
			@retry="retryLoad"
		/>

		<!-- 订单内容 -->
		<view v-else-if="order" class="scroll-content">
			<!-- 头部：机器人信息 + 状态 -->
			<view class="card header-card">
				<view class="robot-row">
					<view class="robot-avatar" :style="{ backgroundColor: order.bg }">
						<image v-if="order.image" class="robot-avatar-img" :src="order.image" mode="aspectFill" />
						<SmIcon v-else-if="!order.icon || order.icon === '🤖'" name="empty-robot" size="50rpx" />
						<SmIcon v-else-if="order.icon === '🧩'" name="empty-accessory" size="50rpx" />
						<text v-else class="robot-icon">{{ order.icon }}</text>
					</view>
					<view class="robot-info">
						<text class="robot-name">{{ order.name }}</text>
						<text class="order-spec-line" v-if="order.skuName || order.planName">{{ [order.skuName, order.planName].filter(Boolean).join(' · ') }}</text>
						<text class="order-id">订单号：{{ order.orderNo }}</text>
					</view>
				</view>
				<view class="status-tag" :class="order.statusClass">
					{{ order.statusText }}
				</view>
			</view>

			<!-- 订单信息 -->
			<view class="card info-card">
				<view class="info-row">
					<text class="label">订单类型</text>
					<text class="value type-badge" :class="order.typeClass">{{ order.typeText }}</text>
				</view>
				<view class="info-row" v-if="order.scene">
					<text class="label">使用场景</text>
					<text class="value">{{ order.scene }}</text>
				</view>
				<view class="info-row" v-if="order.type === 'rent' || (order.type === 'plan' && (order.sceneRental || order.startDate || order.duration))">
					<text class="label">租期</text>
					<text class="value">{{ order.startDate || order.duration || '待确认' }} {{ order.startDate && order.endDate ? '至 ' + order.endDate : '' }}</text>
				</view>
				<view class="info-row">
					<text class="label">{{ (order.type === 'rent' || order.sceneRental) ? '租赁台数' : '数量' }}</text>
					<text class="value">{{ order.quantity }} 台</text>
				</view>
				<view class="info-row" v-if="order.createdAt">
					<text class="label">下单时间</text>
					<text class="value">{{ order.createdAt }}</text>
				</view>
				<view class="info-row" v-if="order.buyerRemark">
					<text class="label">订单备注</text>
					<text class="value addr-val">{{ order.buyerRemark }}</text>
				</view>
				<view class="info-row" v-if="order.invoicePreference && order.invoicePreference.title">
					<text class="label">发票抬头</text>
					<text class="value addr-val">{{ order.invoicePreference.title }}{{ order.invoicePreference.tax_no ? '（' + order.invoicePreference.tax_no + '）' : '' }}</text>
				</view>
				<view class="info-row" v-if="order.couponCode">
					<text class="label">使用优惠码</text>
					<text class="value">{{ order.couponCode }}</text>
				</view>
			</view>

			<!-- 对公转账凭证状态卡 -->
			<view class="card corp-notice-card" v-if="order.corporatePaymentNotice">
				<text class="section-subtitle">对公转账凭证</text>
				<view class="info-row">
					<text class="label">核销状态</text>
					<text class="value corp-status-text">{{ order.corporatePaymentNotice.status === 'verified' ? '已核销' : (order.corporatePaymentNotice.status === 'rejected' ? '已驳回' : '待财务核销') }}</text>
				</view>
				<view class="info-row">
					<text class="label">付款户名</text>
					<text class="value">{{ order.corporatePaymentNotice.payer_name }}</text>
				</view>
				<view class="info-row">
					<text class="label">银行流水号</text>
					<text class="value sn-code">{{ order.corporatePaymentNotice.bank_reference }}</text>
				</view>
				<view class="info-row">
					<text class="label">转账金额</text>
					<text class="value">¥{{ order.corporatePaymentNotice.amount_yuan }}</text>
				</view>
			</view>

			<!-- 多商品明细（多机合单展示每款台数与单价） -->
			<view class="card items-card" v-if="order.itemsList && order.itemsList.length > 1">
				<text class="section-subtitle">机型清单（共 {{ order.itemsList.length }} 款）</text>
				<view class="detail-item-row" v-for="(line, idx) in order.itemsList" :key="line.id || idx">
					<view class="detail-item-left">
						<text class="detail-item-name">{{ line.name }}</text>
						<text class="detail-item-sub" v-if="line.skuName || line.planName">{{ [line.skuName, line.planName].filter(Boolean).join(' · ') }}</text>
						<text class="detail-item-sub" v-if="line.dailyPrice > 0">¥{{ line.dailyPrice }}/天/台 × {{ line.rentDays || 1 }}天</text>
					</view>
					<view class="detail-item-right">
						<text class="detail-item-qty">× {{ line.qty }} 台</text>
						<text class="detail-item-total">¥{{ line.total }}</text>
					</view>
				</view>
			</view>

			<!-- 收货信息 -->
			<view class="card info-card" v-if="order.shippingAddress && (order.shippingAddress.name || order.shippingAddress.fullAddress)">
				<text class="section-subtitle">收货信息</text>
				<view class="info-row" v-if="order.shippingAddress.name || order.shippingAddress.phone">
					<text class="label">联系人</text>
					<text class="value">{{ order.shippingAddress.name }} {{ order.shippingAddress.phone }}</text>
				</view>
				<view class="info-row" v-if="order.shippingAddress.fullAddress">
					<text class="label">收货地址</text>
					<text class="value addr-val">{{ order.shippingAddress.fullAddress }}</text>
				</view>
			</view>

			<!-- 商户履约与物流单号 -->
			<view class="card info-card" v-if="order.fulfillment && (order.fulfillment.statusLabel || order.fulfillment.trackingNo || order.fulfillment.deviceSn || order.fulfillment.contractNo)">
				<text class="section-subtitle">履约与交付</text>
				<view class="info-row" v-if="order.fulfillment.statusLabel">
					<text class="label">履约状态</text>
					<text class="value">{{ order.fulfillment.statusLabel }}</text>
				</view>
				<view class="info-row" v-if="order.fulfillment.carrier || order.fulfillment.trackingNo">
					<text class="label">物流单号</text>
					<text class="value">{{ [order.fulfillment.carrier, order.fulfillment.trackingNo].filter(Boolean).join(' · ') }}</text>
				</view>
				<view class="info-row" v-if="order.fulfillment.deviceSn">
					<text class="label">交付设备SN</text>
					<text class="value sn-code">{{ order.fulfillment.deviceSn }}</text>
				</view>
				<view class="info-row" v-if="order.fulfillment.contractNo">
					<text class="label">租赁协议号</text>
					<text class="value">{{ order.fulfillment.contractNo }}</text>
				</view>
			</view>

			<!-- 费用明细 -->
			<view class="card fee-card">
				<view class="fee-row" v-if="order.rentPrice">
					<text class="label">租金合计</text>
					<text class="value">¥{{ order.rentPrice }}</text>
				</view>
				<view class="fee-row" v-else-if="order.goodsAmount">
					<text class="label">商品金额</text>
					<text class="value">¥{{ order.goodsAmount }}</text>
				</view>
				<view class="fee-row" v-if="order.deposit">
					<text class="label">参考押金</text>
					<text class="value">¥{{ order.deposit }}（不计入本单实付）</text>
				</view>
				<view class="fee-row" v-if="order.freight">
					<text class="label">运费</text>
					<text class="value">¥{{ order.freight || '0' }}</text>
				</view>
				<view class="fee-row discount" v-if="order.discount">
					<text class="label">优惠</text>
					<text class="value">-¥{{ order.discount || '0' }}</text>
				</view>
				<view class="fee-row total">
					<text class="label">{{ order.paymentConfirmed ? '已核实收款' : '订单金额' }}</text>
					<text class="value price">¥{{ order.actualAmount || '0' }}</text>
				</view>
			</view>

			<!-- 履约时间轴（真实订单暂无履约数据时隐藏,不伪造进度） -->
			<view class="card timeline-card" v-if="order.timeline && order.timeline.length">
				<text class="card-title">履约进度</text>
				<view v-for="line in order.lines" :key="line.order_no">
					<view class="fee-row" v-for="unit in line.devices" :key="unit.serial">
						<text>{{ line.order_no }} · {{ unit.serial }}</text>
						<text>{{ unit.inspection_result ? '已验机' : unit.returned_at ? '已归还待验机' : line.handed_over_at ? '已交接' : '已分配' }}</text>
					</view>
				</view>
				<view class="timeline">
					<view class="timeline-item" v-for="(item, idx) in order.timeline" :key="idx">
						<view class="timeline-dot" :class="{ done: item.done }"></view>
						<view class="timeline-content">
							<text class="timeline-title">{{ item.title }}</text>
							<text class="timeline-time">{{ item.time }}</text>
						</view>
						<view class="timeline-line" v-if="!item.isLast"></view>
					</view>
				</view>
			</view>

			<!-- 设备信息：只有技能单才有交付设备的概念。此前这块对所有订单都显示、且值恒为「—」 -->
			<view class="card device-card" v-if="order.deviceInfoVisible">
				<view class="device-row">
					<text class="label">设备SN码</text>
					<text class="value sn-code">{{ order.snCode || '待指派' }}</text>
				</view>
				<view class="device-row">
					<text class="label">交付方式</text>
					<text class="value">{{ order.deliveryMethod || '—' }}</text>
				</view>
				<!-- 下单只是开通授权,真正启用要去「我的技能」绑设备、下技能包 -->
				<view class="device-row">
					<text class="label">技能状态</text>
					<text class="value">{{ skillStatusText }}</text>
				</view>
				<view v-if="(features.enableDeviceCockpit || features.enableSkillPurchase) && order.skillUsable" class="go-skills" @click="goSkills">去使用这个技能 ›</view>
				<view v-else class="go-skills" @click="contactService">联系客服协助技能交付 ›</view>
			</view>

			<view style="height: 180rpx;"></view>
		</view>

		<!-- 空状态 -->
		<view v-else class="empty-state">
			<SmIcon name="empty-inbox" size="88rpx" />
			<text class="empty-title">订单不存在</text>
			<view class="empty-btn" @click="goBack">返回</view>
		</view>

		<!-- 底部操作按钮（根据状态动态渲染） -->
		<view class="bottom-actions" v-if="order">
			<template v-if="order.status === 'pending'">
				<view v-if="!order.paymentReviewing" class="btn-outline" @click="cancelOrder">取消订单</view>
				<view v-if="order.wechatPayEnabled && order.corporatePayEnabled && !order.paymentReviewing" class="btn-outline" @click="openCorporateModal">对公付款</view>
				<view class="btn-primary" @click="payOrder">{{ order.paymentReviewing ? '到账待复核' : order.wechatPayEnabled ? '微信支付' : (order.paymentMode === 'offline' ? '对公付款' : '立即付款') }}</view>
			</template>
			<template v-else-if="order.status === 'confirm'">
				<view v-if="order.fulfillment && ['shipped', 'in_use'].includes(order.fulfillment.status)" class="btn-outline" @click="extendRent">续租</view>
				<view v-if="order.fulfillment && ['shipped', 'in_use'].includes(order.fulfillment.status)" class="btn-outline" @click="applyReturn">申请归还</view>
				<view v-if="order.type !== 'skill'" class="btn-outline" @click="goOrderAfterSale">申请售后</view>
				<view v-if="order.type === 'skill' && order.skillUsable && (features.enableDeviceCockpit || features.enableSkillPurchase)" class="btn-primary" @click="goSkills">去使用</view>
				<view v-else class="btn-primary" @click="contactService">联系客服</view>
			</template>
			<template v-else-if="order.status === 'active'">
				<view class="btn-outline" @click="extendRent">续租</view>
				<view class="btn-outline" @click="applyReturn">申请归还</view>
				<view class="btn-outline" @click="goOrderAfterSale">售后维保</view>
				<view class="btn-primary" @click="contactService">联系服务商</view>
			</template>
			<template v-else-if="order.status === 'completed'">
				<view class="btn-outline" @click="applyInvoice">开票登记</view>
				<view v-if="order.type !== 'skill'" class="btn-outline" @click="goOrderAfterSale">申请售后</view>
				<view class="btn-outline" @click="evaluate">评价</view>
				<view class="btn-primary" @click="reorder">再次下单</view>
			</template>
			<template v-else-if="order.status === 'cancelled'">
				<view class="btn-outline" @click="contactService">联系客服</view>
				<view class="btn-primary" @click="reorder">再次下单</view>
			</template>
		</view>

		<!-- 对公付款与转账凭证登记弹窗 -->
		<view class="corp-modal-mask" v-if="showCorporateModal && order" @tap="showCorporateModal = false">
			<view class="corp-modal" @tap.stop>
				<view class="corp-modal-head">
					<text class="corp-modal-title">对公转账付款</text>
					<text class="corp-modal-close" @tap="showCorporateModal = false">✕</text>
				</view>
				<scroll-view class="corp-modal-body" scroll-y="true">
					<view v-if="corpAccountReady" class="corp-info-card">
						<view class="info-row"><text class="label">收款户名</text><text class="value">{{ order.corporateAccount.account_name }}</text></view>
						<view class="info-row"><text class="label">开户银行</text><text class="value">{{ order.corporateAccount.bank_name || '—' }}</text></view>
						<view class="info-row"><text class="label">对公账号</text><text class="value sn-code">{{ order.corporateAccount.account_no }}</text></view>
						<view class="info-row" v-if="order.corporateAccount.tax_id"><text class="label">企业税号</text><text class="value sn-code">{{ order.corporateAccount.tax_id }}</text></view>
						<view class="corp-copy-btn" @tap="copyCorporateInfo">一键复制全部对公信息（含订单号）</view>
					</view>
					<view v-else class="corp-empty-tip">请联系交付客服核对最新对公收款账户，转账请备注订单号 {{ order.orderNo }}。</view>

					<view class="corp-form" v-if="!order.corporatePaymentNotice">
						<text class="section-subtitle">登记转账回单凭证</text>
						<input class="corp-input" v-model.trim="corpForm.payer_name" placeholder="付款户名（必填）" maxlength="120" />
						<input class="corp-input" v-model.trim="corpForm.bank_reference" placeholder="银行流水号/回单号（必填）" maxlength="120" />
						<input class="corp-input" type="digit" v-model="corpForm.amount_yuan" placeholder="转账金额（需与应付一致）" />
						<input class="corp-input" v-model.trim="corpForm.remark" placeholder="补充说明（选填）" maxlength="500" />
						<view class="corp-submit-btn" :class="{ disabled: corpSubmitting }" @tap="submitCorporateNotice">
							{{ corpSubmitting ? '提交中...' : '提交凭证（待财务核销）' }}
						</view>
					</view>
					<view v-else class="corp-empty-tip">已登记流水号 {{ order.corporatePaymentNotice.bank_reference }}，请等待财务核销。</view>
				</scroll-view>
			</view>
		</view>
	</view>
</template>

<script>
import { orderApi, ticketApi, invoiceApi, reviewApi, paymentApi } from '@/utils/api'
import { initiateOrderPayment, hasConfiguredCorporateAccount } from '@/utils/payment'
import { normalizeCatalogImageUrl, isRealProductImage } from '@/utils/product-catalog'
import { BASE_URL, TOKEN_KEY, CUSTOMER_KEY } from '@/utils/config'
import FEATURES from '@/utils/features'
import StateView from '@/components/StateView.vue'
import NavBar from '@/components/NavBar.vue'
import SmIcon from '@/components/SmIcon.vue'
	export default {
		components: { StateView, NavBar, SmIcon },
		data() {
			return {
				features: FEATURES,
				order: null,
				orderId: null,
				loading: true,
				loadError: '',
				_autoPayOnLoad: false,
				_autoPayTriggered: false,
				showCorporateModal: false,
				corpSubmitting: false,
				corpForm: {
					payer_name: '',
					bank_reference: '',
					amount_yuan: '',
					remark: '',
				},
			}
		},
		onLoad(options) {
			const opts = options || {}
			const id = parseInt(opts.id)
			this.orderId = id || null
			this._autoPayOnLoad = String(opts.pay || '') === '1'
			this._autoPayTriggered = false
			if (id) {
				this.loadOrder(id)
			} else {
				this.loading = false
				this.order = null
			}
		},
		computed: {
			corpAccountReady() {
				return typeof hasConfiguredCorporateAccount === 'function'
					&& this.order
					&& hasConfiguredCorporateAccount(this.order.corporateAccount)
			},
			// 技能单的状态文案。后端 formatOrder 在 items[].skill_status 上给了授权状态,
			// 这里转成人话 —— 「已开通」是「已授权」,不等于「已能使用」(还要绑设备)。
			skillStatusText() {
				const map = {
					payment_pending: '待核实收款 · 暂不能交付',
					blocked: '当前授权不可用 · 请核实设备或联系售后',
					pending_bind: '已开通 · 待指派设备',
					granted: '已开通 · 可用',
					active: '已安装',
					expired: '已过期',
					revoked: '已撤销',
				}
				const s = this.order && this.order.skillStatus
				return map[s] || (s || '—')
			},
		},
		methods: {
			async loadOrder(id) {
				this.loading = true
				this.loadError = ''
				let cached = null
				// 优先读取列表页同步数据作首屏快速展示，同时继续向服务端拉取最新完整详情（地址/履约时间轴/状态）
				const synced = uni.getStorageSync('orderDetailData')
				if (synced && (id == null || Number(synced.id) === Number(id))) {
					if (this.routeSceneOrder(synced)) { this.loading = false; return }
					uni.removeStorageSync('orderDetailData')
					cached = synced
				} else {
					const orderList = uni.getStorageSync('orderList') || []
					const found = orderList.find(item => Number(item.id) === Number(id))
					if (found) {
						if (this.routeSceneOrder(found)) { this.loading = false; return }
						cached = found
					}
				}
				if (cached) {
					this.order = this.normalizeOrder(cached)
					this.loading = false
				}

				if (id != null && !isNaN(Number(id))) {
					const token = uni.getStorageSync(TOKEN_KEY)
					try {
						let detail = null
						if (token && !(cached && cached.isGuest)) {
							try {
								const res = await orderApi.getOrderDetail(id)
								detail = (res && res.data) || null
							} catch (innerErr) {
								// 登录态下查看登录前用 X-Guest-Key 创建的游客单时，兜底查游客接口
								const gRes = await orderApi.getGuestOrders({ id })
								detail = (gRes && (gRes.detail || (Array.isArray(gRes.data) && gRes.data[0]))) || null
								if (!detail) throw innerErr
							}
						} else {
							const gRes = await orderApi.getGuestOrders({ id })
							detail = (gRes && (gRes.detail || (Array.isArray(gRes.data) && gRes.data[0]))) || null
						}
						if (detail && detail.id) {
							if (this.routeSceneOrder(detail)) { this.loading = false; return }
							this.order = this.normalizeOrder(this.mapApiDetail(detail))
							this.loading = false
							if (this._autoPayOnLoad && !this._autoPayTriggered && this.order.status === 'pending') {
								this._autoPayTriggered = true
								this.payOrder()
							}
							return
						}
					} catch (e) {
						if (!this.order) {
							this.loadError = (e && e.message) || '加载失败'
						}
					}
				}

				if (!this.order) {
					this.order = null
				}
				this.loading = false
			},

			// 错误态「重试」:清掉错误标记,按记住的 id 重拉
			retryLoad() {
				if (!this.orderId) { this.loadError = ''; return }
				this.loadOrder(this.orderId)
			},

			// 后台订单详情 → 展示字段(只映射接口真实存在的数据,mock 专属字段不伪造)
			mapApiDetail(d) {
				const item = (d.items && d.items[0]) || {}
				const rawImgObj = item.base_image
				const rawImgStr = typeof rawImgObj === 'string'
					? rawImgObj
					: (rawImgObj && (rawImgObj.medium_image_url || rawImgObj.large_image_url || rawImgObj.original_image_url || rawImgObj.url)) || ''
				const normalizedImg = normalizeCatalogImageUrl(rawImgStr, BASE_URL)
				const image = isRealProductImage(normalizedImg) ? normalizedImg : ''
				const sr = (d.scene_rental && typeof d.scene_rental === 'object')
					? d.scene_rental
					: ((d.rental_info && typeof d.rental_info === 'object') ? d.rental_info : null)
				const itemNames = (Array.isArray(d.items) ? d.items : []).map((it) => {
					const n = (it && it.name) || ''
					const a = n.split(' · ')
					return (a.length > 1 ? a.slice(1).join(' · ') : n).replace(/【[^】]*】|[（(][^）)]*[）)]/g, '').trim()
				}).filter(Boolean)
				const cleanTitle = itemNames.join('、') || item.name || '订单'
				const firstRaw = (item && item.name) || ''
				const scene = (sr && sr.scene_name) || (firstRaw.split(' · ').length > 1 ? firstRaw.split(' · ')[0] : '')
				const rangeMatch = firstRaw.match(/[（(](\d{4}-\d{2}-\d{2})~(\d{4}-\d{2}-\d{2})[）)]/)
				const daysMatch = firstRaw.match(/[（(](?:租期)?(\d+)天[）)]/)
				const rentDays = (sr && Number(sr.rent_days)) || (daysMatch ? Number(daysMatch[1]) : 0)
				const itemsList = (Array.isArray(d.items) ? d.items : []).map((it) => {
					const n = (it && it.name) || ''
					const a = n.split(' · ')
					const cleanName = (a.length > 1 ? a.slice(1).join(' · ') : n).replace(/【[^】]*】|[（(][^）)]*[）)]/g, '').trim()
					const meta = (it && it.additional && (it.additional.scene_rental || it.additional.rental)) || {}
					return {
						id: it.id || it.product_id,
						name: cleanName || n || '机器',
						skuId: it.sku_id || null,
						skuName: it.sku_name || '',
						planId: it.plan_id || null,
						planName: it.plan_name || '',
						qty: Math.max(1, Number(it.qty_ordered) || 1),
						dailyPrice: Number(meta.unit_daily_rent_yuan || meta.daily_price || 0),
						rentDays: Number(meta.rent_days || rentDays || 1),
						total: Number(it.total != null ? it.total : ((Number(it.price) || 0) * Math.max(1, Number(it.qty_ordered) || 1))),
					}
				})
				const addr = d.shipping_address && typeof d.shipping_address === 'object' ? d.shipping_address : null
				const shippingAddress = addr ? {
					name: [addr.first_name, addr.last_name].filter(Boolean).join(' ').trim(),
					phone: addr.phone || '',
					fullAddress: [addr.state, addr.city, addr.address || addr.address1].filter(Boolean).join(' ').trim(),
				} : null
				const f = d.fulfillment && typeof d.fulfillment === 'object' ? d.fulfillment : null
				const fulfillmentStatusLabels = {
					partial: '部分履约', inspected: '已验机待完结',
					pending_shipment: '待商户发货',
					shipped: '已发货',
					in_use: '租赁履约中',
					returning: '归还途中',
					returned: '已归还待验机',
					returned_inspecting: '归还验机中',
					completed: '履约已完结',
					cancelled: '已取消',
				}
				const fulfillment = f ? {
					status: f.status || '',
					statusLabel: fulfillmentStatusLabels[f.status] || f.status || '',
					carrier: f.carrier || '',
					trackingNo: f.tracking_no || '',
					deviceSn: f.device_sn || '',
					contractNo: f.contract_no || '',
				} : null
				const statusMap = {
					pending: ['待付款', 'pending'],
					pending_payment: ['待付款', 'pending'],
					processing: ['待确认', 'confirm'],
					completed: ['已完成', 'completed'],
					closed: ['已完成', 'completed'],
					canceled: ['已取消', 'cancelled'],
					fraud: ['已取消', 'cancelled'],
				}
				let [statusText, status] = d.order_type === 'custom'
					? ['已完成', 'completed']
					: (statusMap[d.status] || ['服务中', 'active'])
				const fStatus = fulfillment && fulfillment.status
				if (d.order_type !== 'custom' && d.status === 'processing' && fStatus) {
					if (['partial', 'inspected'].includes(fStatus)) {
						status = 'active'
						statusText = fStatus === 'partial' ? '部分履约' : '已验机待完结'
					} else if (fStatus === 'shipped') {
						status = 'active'
						statusText = '已发货 · 服务中'
					} else if (fStatus === 'in_use') {
						status = 'active'
						statusText = '服务中'
					} else if (['returning', 'returned', 'returned_inspecting'].includes(fStatus)) {
						status = 'active'
						statusText = '归还待验机'
					} else if (fStatus === 'pending_shipment') {
						status = 'confirm'
						statusText = '待发货'
					} else if (fStatus === 'completed') {
						status = 'completed'
						statusText = '已完成'
					} else if (fStatus === 'cancelled') {
						status = 'cancelled'
						statusText = '已取消'
					}
				}
				const pair = [statusText, status]
				const typeLabels = { rent: '租赁', buy: '购买', plan: '方案', custom: '定制', skill: '技能', accessory: '配件' }
				return {
					id: d.id,
					isGuest: !!d.is_guest,
					paymentMode: d.payment_mode,
					wechatPayEnabled: !!d.wechat_pay_enabled,
					corporatePayEnabled: d.corporate_pay_enabled !== false,
					corporateAccount: d.corporate_account || null,
					corporatePaymentNotice: d.corporate_payment_notice || null,
					buyerRemark: d.buyer_remark || '',
					invoicePreference: d.invoice_preference || null,
					couponCode: d.coupon_code || '',
					paymentConfirmed: !!d.payment_confirmed,
					lines: d.fulfillment_lines || [],
					paymentReviewing: !!d.payment_reviewing,
					createdAt: d.created_at || '',
					orderNo: d.increment_id || `SO${d.id}`,
					name: cleanTitle,
					image,
					skuName: item.sku_name || '',
					planName: item.plan_name || '',
					icon: '🤖',
					bg: '#F0F4FA',
					type: d.order_type || 'buy',
					typeText: typeLabels[d.order_type] || '购买',
					typeClass: d.order_type || 'buy',
					scene: scene || '',
					duration: rentDays > 0 ? `${rentDays}天` : '',
					rentDays,
					startDate: (sr && sr.start_date) || (rangeMatch ? rangeMatch[1] : ''),
					endDate: (sr && sr.end_date) || (rangeMatch ? rangeMatch[2] : ''),
					rentPrice: ['rent', 'plan'].includes(d.order_type)
						? (d.sub_total != null ? String(d.sub_total) : (d.grand_total != null ? String(d.grand_total) : ''))
						: '',
					goodsAmount: !['rent', 'plan'].includes(d.order_type)
						? (d.sub_total != null ? String(d.sub_total) : (d.grand_total != null ? String(d.grand_total) : ''))
						: '',
					deposit: d.deposit_yuan || ((sr && Number(sr.deposit_yuan) > 0) ? String(sr.deposit_yuan) : ''),
					freight: (Number(d.shipping_amount) > 0) ? String(d.shipping_amount) : '',
					discount: (Number(d.discount_amount) > 0) ? String(d.discount_amount) : '',
					sceneRental: sr,
					rawItems: Array.isArray(d.items) ? d.items : [],
					itemsList,
					shippingAddress,
					fulfillment,
					quantity: d.total_qty_ordered != null ? d.total_qty_ordered : (item.qty_ordered || 1),
					actualAmount: d.grand_total != null ? String(d.grand_total) : '0',
					status: pair[1],
					statusText: pair[0],
					statusClass: pair[1],
					timeline: Array.isArray(d.timeline) ? d.timeline : [],
					// 技能单才有交付设备的概念。后端 formatOrder 在技能单上返回 sn_code / delivery_method，
					// 非技能单为 null —— 这时整块设备卡片不该出现（此前它对所有订单都显示、值恒为「—」）。
					deviceInfoVisible: d.order_type === 'skill',
					snCode: d.sn_code || '',
					deliveryMethod: d.delivery_method || '',
					skillStatus: item.skill_status || '',
					skillUsable: !!item.license_key,
					// B-20:评价要落在商品上 —— 后端订单条目的 product_id(没有就不能评价)
					productId: item.product_id != null ? item.product_id : null,
					productName: item.name || '',
				}
			},

			// 补齐详情页字段：缺失时回退到订单已有字段，避免显示为空
			normalizeOrder(order) {
				if (!order.actualAmount) order.actualAmount = order.amount || '0'
				return { ...order }
			},

			goBack() { uni.navigateBack() },
			routeSceneOrder(order) {
				const context = order.sceneWorkflow || order.scene_workflow
				if (!context) return false
				this.order = null
				if (context.project_id) uni.redirectTo({url:'/pages/scene/project?id='+context.project_id})
				else this.loadError = '场景订单关联待复核，请联系服务人员。'
				return true
			},

			// 技能单的「开通」落点在「我的技能」页(绑设备 + 下技能包)
			goSkills() {
				if (!this.features.enableDeviceCockpit && !this.features.enableSkillPurchase) {
					this.contactService()
					return
				}
				uni.navigateTo({ url: '/pages/mine/skills' })
			},

			// ===== 按钮交互 =====
			openCorporateModal() {
				if (!this.order) return
				this.corpForm.amount_yuan = String(Number(String(this.order.actualAmount || 0).replace(/,/g, '')).toFixed(2))
				this.showCorporateModal = true
			},
			copyCorporateInfo() {
				const a = (this.order && this.order.corporateAccount) || {}
				const lines = [
					`订单编号：${this.order.orderNo}`,
					`应付金额：¥${this.order.actualAmount}`,
					`收款户名：${a.account_name || ''}`,
					`开户银行：${a.bank_name || ''}`,
					`对公账号：${a.account_no || ''}`,
				]
				if (a.tax_id) lines.push(`企业税号：${a.tax_id}`)
				lines.push(`转账备注：请注明订单号 ${this.order.orderNo}`)
				uni.setClipboardData({
					data: lines.join('\n'),
					success: () => uni.showToast({ title: '对公信息已复制', icon: 'none' }),
				})
			},
			async submitCorporateNotice() {
				if (this.corpSubmitting || !this.order || !this.order.id) return
				const f = this.corpForm
				if (!f.payer_name) { uni.showToast({ title: '请填写付款户名', icon: 'none' }); return }
				if (!f.bank_reference) { uni.showToast({ title: '请填写银行流水号', icon: 'none' }); return }
				const amount = Number(f.amount_yuan)
				if (!Number.isFinite(amount) || amount <= 0) { uni.showToast({ title: '请填写正确的转账金额', icon: 'none' }); return }
				this.corpSubmitting = true
				try {
					const res = await paymentApi.submitCorporateNotice(this.order.id, {
						payer_name: f.payer_name,
						bank_reference: f.bank_reference,
						amount_yuan: amount,
						remark: f.remark || null,
					})
					this.showCorporateModal = false
					uni.setStorageSync('orderNeedRefresh', Date.now())
					uni.showToast({ title: (res && res.message) || '凭证已登记', icon: 'success' })
					await this.loadOrder(this.order.id)
				} catch (e) {
					uni.showToast({ title: (e && e.message) || '登记凭证失败', icon: 'none' })
				} finally {
					this.corpSubmitting = false
				}
			},
			async payOrder() {
				if (this.order && (this.order.paymentReviewing || this.order.paymentMode === 'scene' ||
					(this.order.paymentMode === 'offline' && !this.order.wechatPayEnabled && !this.features.enableMockPay))) {
					if (!this.order.paymentReviewing && this.order.paymentMode === 'offline' && this.corpAccountReady) {
						this.openCorporateModal()
						return
					}
					const content = this.order.paymentReviewing ? '已登记收款凭证，请等待复核，切勿重复付款。'
						: this.order.paymentMode === 'scene' ? '请在交付项目中核对商务约定和款项记录。'
						: '订单 ' + this.order.orderNo + ' 应付 ¥' + this.order.actualAmount + '。请联系客服核对对公账户和押金，转账备注订单号。财务核销后安排发货。'
					uni.showModal({ title: '付款说明', content, confirmText: '联系客服',
						success: r => { if (r.confirm) this.contactService() } })
					return
				}
				const id = this.order && this.order.id
				if (!id) return
				if (!uni.getStorageSync(TOKEN_KEY)) {
					uni.showModal({
						title: '请先登录',
						content: '支付订单需要先登录账户，是否前往登录？',
						confirmText: '去登录',
						success: (r) => { if (r.confirm) uni.switchTab({ url: '/pages/mine/index' }) },
					})
					return
				}
				try {
					const customer = uni.getStorageSync(CUSTOMER_KEY) || null
					const result = await initiateOrderPayment(id, { features: this.features, customer })
					if (result.status === 'paid') {
						uni.setStorageSync('orderNeedRefresh', Date.now())
						uni.showToast({ title: '支付成功', icon: 'success' })
						await this.loadOrder(id)
						return
					}
					if (result.status === 'cancelled') {
						uni.showToast({ title: '已取消支付', icon: 'none' })
						return
					}
					if (result.status === 'failed') {
						uni.showToast({ title: result.errMsg || '支付未完成，请重试', icon: 'none' })
						return
					}
					if (result.status === 'offline') {
						if (this.corpAccountReady) {
							this.openCorporateModal()
							return
						}
						uni.showModal({
							title: '对公转账 / 客服确认付款',
							content: `当前订单（${result.outTradeNo}，金额 ¥${result.amount || this.order.actualAmount}）已锁单。因在线微信商户号资质仍在核验中，请联系交付客服获取对公账号完成支付核销。`,
							confirmText: '联系客服',
							cancelText: '稍后再付',
							success: (m) => { if (m.confirm) this.contactService() },
						})
						return
					}
					if (result.status === 'mock_ready' && result.outTradeNo) {
						uni.showModal({
							title: '沙箱模拟支付确认',
							content: `当前为联调模拟支付环境（真实微信商户号待配置），单号 ${result.outTradeNo}，应付 ¥${result.amount || this.order.actualAmount}。是否模拟支付回调？`,
							confirmText: '确认模拟付款',
							success: async (m) => {
								if (!m.confirm) return
								try {
									await paymentApi.mockCallback({
										out_trade_no: result.outTradeNo,
										mock_paid: 1,
										amount: result.amount,
									})
									uni.setStorageSync('orderNeedRefresh', Date.now())
									uni.showToast({ title: '支付已完成', icon: 'success' })
									await this.loadOrder(id)
								} catch (cbErr) {
									uni.showToast({ title: (cbErr && cbErr.message) || '回调处理失败', icon: 'none' })
								}
							},
						})
						return
					}
					uni.showToast({ title: '支付单已创建，请按终端提示完成付款', icon: 'none' })
				} catch (e) {
					uni.showToast({ title: (e && e.message) || '创建支付单失败', icon: 'none' })
				}
			},

			goOrderAfterSale() {
				const id = this.order && this.order.id
				if (!id) return
				uni.navigateTo({ url: `/pages/mine/after-sales?orderId=${id}` })
			},

			// 真实自助取消:仅本人待处理订单(后端校验),成功后刷新状态
			cancelOrder() {
				if (!this.order || this.order.status !== 'pending' || this.order.paymentReviewing) return
				const id = this.order && this.order.id
				if (!id) return
				uni.showModal({
					title: '取消订单',
					content: '确认取消该订单吗？',
					success: (res) => {
						if (!res.confirm) return
						// 游客单（含登录后查看登录前游客单）走游客取消接口；登录名下订单走本人取消
						const req = (!uni.getStorageSync(TOKEN_KEY) || (this.order && this.order.isGuest))
							? orderApi.cancelGuestOrder(id)
							: orderApi.cancelOrder(id)
						req
							.then((r) => {
								if (!r || r.success !== true) throw new Error((r && r.message) || '未确认取消，请刷新订单')
								uni.showToast({ title: r.message || '订单已取消', icon: 'success' })
								uni.setStorageSync('orderNeedRefresh', true)
								// 本地同步状态 + 更新缓存列表
								if (this.order) {
									this.order.status = 'cancelled'
									this.order.statusText = '已取消'
									this.order.statusClass = 'cancelled'
								}
								const cachedList = uni.getStorageSync('orderList')
								if (Array.isArray(cachedList)) {
									uni.setStorageSync('orderList', cachedList.map(o => Number(o.id) === Number(id)
										? { ...o, status: 'cancelled', statusText: '已取消', statusClass: 'cancelled' }
										: o))
								}
							})
							.catch((err) => uni.showToast({ title: (err && err.message) || '取消失败', icon: 'none' }))
					}
				})
			},
			// B-20:续租/归还此前只 toast「已提交」不调后端 —— 是假动作。
			// 平台当前**没有**独立的续租/归还后端(租期生命周期未落地),但有一条真实且可追溯的
			// 人工通道:客服工单(M3「人工通道闭环」)。这里落到工单,用户能在「我的工单」追进度。
			// ⚠ 措辞不假装"续租/归还已办成" —— 只说"申请已提交为工单"。
			extendRent() {
				this.openServiceTicket({
					title: '续租申请',
					placeholder: '请说明希望续租的时长',
					tag: '续租申请',
				})
			},
			applyReturn() {
				this.openServiceTicket({
					title: '归还申请',
					placeholder: '请说明归还原因与期望时间',
					tag: '归还申请',
				})
			},
			reportRepair() {
				// B-20:此前这里直接 toast「报修提交成功」——**不调任何后端**,是假动作。
				// 现在落到真实客服工单(category=device),用户能在「我的工单」里追进度。
				if (!uni.getStorageSync(TOKEN_KEY)) {
					uni.showModal({
						title: '一键报修',
						content: '报修会生成客服工单，需要先登录。前往「我的」登录？',
						confirmText: '去登录',
						success: (r) => { if (r.confirm) uni.switchTab({ url: '/pages/mine/index' }) },
					})
					return
				}

				uni.showModal({
					title: '一键报修',
					editable: true,
					placeholderText: '请描述故障现象（必填）',
					success: async (r) => {
						if (!r.confirm) return
						const desc = (r.content || '').trim()
						if (!desc) { uni.showToast({ title: '请描述故障现象', icon: 'none' }); return }

						const orderNo = (this.order && this.order.orderNo) || ''
						const orderName = (this.order && this.order.name) || ''
						try {
							await ticketApi.create({
								category: 'device',
								content: `【一键报修】订单 ${orderNo}${orderName ? ' · ' + orderName : ''}\n故障描述：${desc}`,
							})
							uni.showModal({
								title: '报修已提交',
								content: '客服会在「我的工单」里回复你。',
								confirmText: '查看工单',
								cancelText: '知道了',
								success: (m) => { if (m.confirm) uni.navigateTo({ url: '/pages/mine/tickets' }) },
							})
						} catch (e) {
							uni.showToast({ title: (e && e.message) || '报修提交失败', icon: 'none' })
						}
					},
				})
			},
			// B-20:平台当前**没有**电子合同能力(无模板/在线签署/存证)。在此之前它只 toast
			// 「查看电子合同」假装能看 —— 现在如实说明,并给一个真实出口(客服工单)。
			// 别为它造一份"看起来像合同"的空壳:空壳比"没有"更坏。
			viewContract() {
				uni.showModal({
					title: '电子合同',
					content: '该订单暂无电子合同。平台尚未接入电子合同（在线签署 / 存证）能力，如需书面协议请联系客服。',
					confirmText: '联系客服',
					cancelText: '知道了',
					success: (r) => { if (r.confirm) this.contactService() },
				})
			},
			contactService() {
				this.openServiceTicket({
					title: '联系服务商',
					placeholder: '请描述你遇到的问题',
					tag: '联系服务商',
				})
			},

			// B-20:开发票接 B-15 的 /api/invoices(真实后端,只到"登记"为止)。
			// 分两步收集抬头类型 / 抬头 / 税号(企业必填),与企业票口径一致。
			applyInvoice() {
				const orderId = this.order && this.order.id
				if (!orderId) { uni.showToast({ title: '暂不可开票', icon: 'none' }); return }
				if (!this.ensureLoggedIn('开发票')) return
				uni.navigateTo({ url: `/pages/mine/invoices?orderId=${encodeURIComponent(orderId)}` })
			},
			promptInvoiceTitle(type) {
				uni.showModal({
					title: type === 'company' ? '企业抬头' : '发票抬头',
					editable: true,
					placeholderText: '请输入发票抬头',
					success: (r) => {
						if (!r.confirm) return
						const title = (r.content || '').trim()
						if (!title) { uni.showToast({ title: '请填写发票抬头', icon: 'none' }); return }
						if (type === 'company') this.promptInvoiceTaxNo(title)
						else this.submitInvoice('personal', title, null)
					},
				})
			},
			promptInvoiceTaxNo(title) {
				uni.showModal({
					title: '纳税人识别号',
					editable: true,
					placeholderText: '请输入企业税号',
					success: (r) => {
						if (!r.confirm) return
						const taxNo = (r.content || '').trim()
						if (!taxNo) { uni.showToast({ title: '企业抬头请填写税号', icon: 'none' }); return }
						this.submitInvoice('company', title, taxNo)
					},
				})
			},
			async submitInvoice(type, title, taxNo) {
				try {
					const res = await invoiceApi.apply({
						order_id: this.order.id,
						type,
						title,
						tax_no: type === 'company' ? taxNo : null,
					})
					uni.showToast({ title: (res && res.message) || '已提交', icon: 'success' })
				} catch (e) {
					uni.showToast({ title: (e && e.message) || '提交失败', icon: 'none' })
				}
			},

			// B-20:评价接原生 ProductReview 接口(与技能详情页同一套)。此前只 toast「评价页面」。
			evaluate() {
				const productId = this.order && this.order.productId
				if (!productId) { uni.showToast({ title: '该订单暂不支持评价', icon: 'none' }); return }
				if (!this.ensureLoggedIn('评价')) return

				uni.showActionSheet({
					itemList: ['5 星 · 非常满意', '4 星 · 满意', '3 星 · 一般', '2 星 · 不满意', '1 星 · 很差'],
					success: (r) => this.promptReview(productId, 5 - r.tapIndex),
				})
			},
			promptReview(productId, rating) {
				uni.showModal({
					title: '写评价',
					editable: true,
					placeholderText: '说说这台机器 / 这个技能用起来怎么样',
					success: async (r) => {
						if (!r.confirm) return
						const comment = (r.content || '').trim()
						if (!comment) { uni.showToast({ title: '请填写评价内容', icon: 'none' }); return }
						try {
							await reviewApi.create(productId, { title: comment.slice(0, 40), comment, rating })
							uni.showToast({ title: '评价已提交', icon: 'success' })
						} catch (e) {
							uni.showToast({ title: (e && e.message) || '提交失败', icon: 'none' })
						}
					},
				})
			},

			// 需要登录才可写的动作统一用它挡一道(项目没有独立登录页,登录在「我的」里)。
			// @return boolean —— 已登录返回 true,未登录返回 false(并已弹去登录)
			ensureLoggedIn(actionLabel) {
				if (uni.getStorageSync(TOKEN_KEY)) return true
				uni.showModal({
					title: actionLabel,
					content: `该操作需要先登录。前往「我的」登录？`,
					confirmText: '去登录',
					success: (r) => { if (r.confirm) uni.switchTab({ url: '/pages/mine/index' }) },
				})
				return false
			},

			// 续租 / 归还 / 联系服务商共用:生成一条真实客服工单(不假装动作已办成)。
			// 平台没有独立的续租/归还后端,工单是当前唯一真实且可追溯的人工通道。
			openServiceTicket({ title, placeholder, tag }) {
				if (!this.ensureLoggedIn(title)) return

				uni.showModal({
					title,
					editable: true,
					placeholderText: placeholder,
					success: async (r) => {
						if (!r.confirm) return
						const desc = (r.content || '').trim()
						if (!desc) { uni.showToast({ title: '请填写内容', icon: 'none' }); return }

						const orderNo = (this.order && this.order.orderNo) || ''
						const orderName = (this.order && this.order.name) || ''
						try {
							await ticketApi.create({
								category: 'other',
								content: `【${tag}】订单 ${orderNo}${orderName ? ' · ' + orderName : ''}\n${desc}`,
							})
							uni.showModal({
								title: '已提交',
								content: '客服会在「我的工单」里回复你。',
								confirmText: '查看工单',
								cancelText: '知道了',
								success: (m) => { if (m.confirm) uni.navigateTo({ url: '/pages/mine/tickets' }) },
							})
						} catch (e) {
							uni.showToast({ title: (e && e.message) || '提交失败', icon: 'none' })
						}
					},
				})
			},
			reorder() {
				if (this.order && this.order.type === 'skill' && this.order.productId) {
					uni.navigateTo({ url: `/pages/home/jineng?skillId=${this.order.productId}&productId=${this.order.productId}` })
					return
				}
				const sr = this.order.sceneRental
				if ((sr && sr.scene_id && Array.isArray(this.order.rawItems) && this.order.rawItems.length) || ((this.order.type === 'rent' || this.order.type === 'plan') && Array.isArray(this.order.rawItems) && this.order.rawItems.length > 1)) {
					const rentDays = Math.max(1, Number((sr && sr.rent_days) || this.order.rentDays) || 1)
					const mappedItems = this.order.rawItems.map((it) => {
						const itemSr = (it && it.additional && (it.additional.scene_rental || it.additional.rental)) || {}
						const unitDaily = Number(itemSr.daily_price || itemSr.unit_daily_rent_yuan) || Math.round((Number(it.price) || 0) / rentDays)
						const cleanName = String((it && it.name) || '机器人').split(' · ').pop().replace(/【[^】]*】|[（(][^）)]*[）)]/g, '').trim()
						return {
							id: it.product_id,
							product_id: it.product_id,
							name: cleanName || '机器人',
							price: unitDaily,
							qty: Math.max(1, Number(it.qty_ordered) || 1),
							scene: this.order.scene || (sr && sr.scene_name) || '机器租用',
							min_rent_days: Math.max(1, Number(itemSr.min_rent_days) || 1),
							max_rent_days: Math.max(0, Number(itemSr.max_rent_days) || 0),
							deposit_yuan: Math.max(0, Number(itemSr.deposit_yuan) || 0),
						}
					}).filter(it => it.product_id)
					if (mappedItems.length) {
						const params = {
							robotName: this.order.name,
							productId: mappedItems[0].product_id,
							scene: this.order.scene || (sr && sr.scene_name) || '',
							from: (sr && sr.scene_id) ? 'scene' : '',
							sceneId: (sr && sr.scene_id) || '',
							sceneRevisionId: (sr && sr.scene_revision_id) || null,
							quantity: this.order.quantity,
							rentDays,
							rentPeriod: `${rentDays}天`,
							startDate: this.order.startDate || (sr && sr.start_date) || '',
							endDate: this.order.endDate || (sr && sr.end_date) || '',
							amount: mappedItems[0].price,
							type: 'rent',
							items: mappedItems,
						}
						uni.navigateTo({ url: `/pages/order/checkout?data=${encodeURIComponent(JSON.stringify(params))}` })
						return
					}
				}
				const firstRaw = (Array.isArray(this.order.rawItems) && this.order.rawItems[0]) || {}
				const params = {
					productId: this.order.productId || '',
					skuId: firstRaw.sku_id || null,
					skuName: firstRaw.sku_name || this.order.skuName || '',
					planId: firstRaw.plan_id || null,
					planName: firstRaw.plan_name || this.order.planName || '',
					robotName: this.order.name,
					scene: this.order.scene,
					quantity: this.order.quantity,
					startDate: this.order.startDate,
					endDate: this.order.endDate,
					rentPrice: this.order.rentPrice,
					deposit: this.order.deposit,
					amount: this.order.actualAmount,
					type: this.order.type,
					rentPeriod: this.order.duration || '',
					productType: this.order.productType || '',
				}
				uni.navigateTo({
					url: `/pages/order/checkout?data=${encodeURIComponent(JSON.stringify(params))}`,
					fail: () => {
						uni.setStorageSync('reorderData', params)
						uni.showModal({
							title: '再次下单',
							content: `将根据「${this.order.name}」的订单信息为您生成新订单，请前往AI方案页确认。`,
							confirmText: '去AI方案',
							success: (res) => {
								if (res.confirm) {
									uni.switchTab({ url: '/pages/ai/index' })
								}
							}
						})
					}
				})
			}
		}
	}
</script>

<style scoped>
	.order-detail-page {
		background-color: #f5f7fa;
		min-height: 100vh;
		display: flex;
		flex-direction: column;
		font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, Helvetica, Arial, sans-serif;
	}
	.loading-state {
		flex: 1;
		display: flex;
		justify-content: center;
		align-items: center;
	}
	.loading-text {
		font-size: 28rpx;
		color: #94a3b8;
	}

	.scroll-content {
		flex: 1;
		padding: 20rpx 24rpx 0;
		box-sizing: border-box;
		overflow-y: auto;
	}

	.card {
		background: #ffffff;
		border-radius: 24rpx;
		padding: 24rpx 20rpx;
		margin-bottom: 20rpx;
		box-shadow: 0 2rpx 12rpx rgba(0,0,0,0.04);
	}
	.header-card {
		display: flex;
		justify-content: space-between;
		align-items: center;
	}
	.robot-row {
		display: flex;
		align-items: center;
		gap: 16rpx;
	}
	.robot-avatar {
		width: 80rpx;
		height: 80rpx;
		border-radius: 20rpx;
		display: flex;
		align-items: center;
		justify-content: center;
	}
	.robot-icon { font-size: 40rpx; }
	.robot-info {
		display: flex;
		flex-direction: column;
		gap: 4rpx;
	}
	.robot-name {
		font-size: 28rpx;
		font-weight: 600;
		color: #1e293b;
	}
	.order-id {
		font-size: 20rpx;
		color: #94a3b8;
	}
	.status-tag {
		padding: 6rpx 20rpx;
		border-radius: 30rpx;
		font-size: 22rpx;
		font-weight: 500;
	}
	.status-tag.pending { background: #fef3c7; color: #d97706; }
	.status-tag.confirm { background: #dbeafe; color: #2563eb; }
	.status-tag.active { background: #d1fae5; color: #059669; }
	.status-tag.completed { background: #e8f0fe; color: #64748b; }

	.info-row {
		display: flex;
		justify-content: space-between;
		padding: 12rpx 0;
		border-bottom: 1rpx solid #f1f5f9;
	}
	.info-row:last-child { border-bottom: none; }
	.info-row .label {
		font-size: 24rpx;
		color: #94a3b8;
	}
	.info-row .value {
		font-size: 24rpx;
		color: #1e293b;
		font-weight: 500;
	}
	.type-badge {
		padding: 2rpx 16rpx;
		border-radius: 20rpx;
		font-size: 20rpx;
		font-weight: 500;
	}
	.type-badge.rent { background: #dbeafe; color: #2563eb; }
	.type-badge.buy { background: #d1fae5; color: #059669; }
	.type-badge.plan { background: #fef3c7; color: #d97706; }
	.type-badge.custom { background: #ede9fe; color: #7c3aed; }

	.fee-row {
		display: flex;
		justify-content: space-between;
		padding: 10rpx 0;
		border-bottom: 1rpx solid #f1f5f9;
	}
	.fee-row:last-child { border-bottom: none; }
	.fee-row .label {
		font-size: 24rpx;
		color: #94a3b8;
	}
	.fee-row .value {
		font-size: 24rpx;
		color: #1e293b;
	}
	.fee-row.discount .value { color: #ef4444; }
	.fee-row.total {
		padding-top: 16rpx;
		border-top: 2rpx solid #e8edf3;
	}
	.fee-row.total .label {
		font-size: 28rpx;
		font-weight: 600;
		color: #1e293b;
	}
	.fee-row.total .value.price {
		font-size: 32rpx;
		font-weight: 700;
		color: #4291F6;
	}

	.timeline-card .card-title {
		font-size: 26rpx;
		font-weight: 600;
		color: #1e293b;
		margin-bottom: 16rpx;
		display: block;
	}
	.timeline { padding-left: 4rpx; }
	.timeline-item {
		position: relative;
		padding-left: 40rpx;
		padding-bottom: 28rpx;
	}
	.timeline-item:last-child { padding-bottom: 0; }
	.timeline-dot {
		position: absolute;
		left: 0;
		top: 6rpx;
		width: 20rpx;
		height: 20rpx;
		border-radius: 50%;
		background: #d1d5db;
		border: 3rpx solid #e8edf3;
	}
	.timeline-dot.done {
		background: #4291F6;
		border-color: #4291F6;
	}
	.timeline-line {
		position: absolute;
		left: 9rpx;
		top: 32rpx;
		width: 2rpx;
		height: calc(100% - 28rpx);
		background: #e8edf3;
	}
	.timeline-item:last-child .timeline-line { display: none; }
	.timeline-content {
		display: flex;
		flex-direction: column;
		gap: 4rpx;
	}
	.timeline-title {
		font-size: 24rpx;
		color: #1e293b;
		font-weight: 500;
	}
	.timeline-time {
		font-size: 20rpx;
		color: #94a3b8;
	}

	.device-row {
		display: flex;
		justify-content: space-between;
		padding: 12rpx 0;
		border-bottom: 1rpx solid #f1f5f9;
	}
	.device-row:last-child { border-bottom: none; }
	.device-row .label {
		font-size: 24rpx;
		color: #94a3b8;
	}
	.device-row .value {
		font-size: 24rpx;
		color: #1e293b;
		font-weight: 500;
	}
	/* 「去使用这个技能」入口接在最后一个 device-row 之后,那条 :last-child 去边框的规则
	   就失效了(最后一个子元素变成了 .go-skills)。用 nth-last-child(2) 把上边框补回来,
	   避免和 .go-skills 的 border-top 叠成双线 */
	.device-card .device-row:nth-last-child(2) { border-bottom: none; }
	.go-skills {
		margin-top: 18rpx;
		padding-top: 18rpx;
		border-top: 1rpx solid #f1f5f9;
		font-size: 26rpx;
		color: #165DFF;
		text-align: right;
	}
	.go-skills:active { opacity: 0.6; }
	.sn-code {
		font-family: 'Courier New', monospace;
		letter-spacing: 2rpx;
	}

	.bottom-actions {
		position: fixed;
		bottom: 0;
		left: 0;
		right: 0;
		background: #ffffff;
		padding: 20rpx 24rpx;
		display: flex;
		gap: 16rpx;
		box-shadow: 0 -4rpx 16rpx rgba(0,0,0,0.04);
		z-index: 10;
		flex-wrap: wrap;
		justify-content: flex-end;
	}
	.bottom-actions .btn-outline,
	.bottom-actions .btn-primary {
		padding: 16rpx 28rpx;
		border-radius: 40rpx;
		font-size: 24rpx;
		font-weight: 500;
		text-align: center;
		cursor: pointer;
		flex-shrink: 0;
		min-width: 120rpx;
	}
	.bottom-actions .btn-outline:active,
	.bottom-actions .btn-primary:active { opacity: 0.7; }
	.bottom-actions .btn-outline {
		background: #f8faff;
		color: #1e293b;
		border: 1rpx solid #e8f0fe;
	}
	.bottom-actions .btn-primary {
		background: #4291F6;
		color: #ffffff;
		border: 1rpx solid #4291F6;
	}

	.empty-state {
		flex: 1;
		display: flex;
		flex-direction: column;
		align-items: center;
		justify-content: center;
	}
	.empty-icon { font-size: 80rpx; }
	.empty-title {
		font-size: 32rpx;
		color: #1e293b;
		margin-top: 16rpx;
	}
	.empty-btn {
		margin-top: 24rpx;
		padding: 12rpx 40rpx;
		border-radius: 40rpx;
		background: #4291F6;
		color: #fff;
		font-size: 26rpx;
	}
	.section-subtitle {
		display: block;
		font-size: 26rpx;
		font-weight: 600;
		color: #1e293b;
		margin-bottom: 12rpx;
	}
	.detail-item-row {
		display: flex;
		align-items: center;
		justify-content: space-between;
		padding: 12rpx 0;
		border-bottom: 1rpx solid #f1f5f9;
		gap: 16rpx;
	}
	.detail-item-row:last-child { border-bottom: none; }
	.detail-item-left {
		flex: 1;
		min-width: 0;
		display: flex;
		flex-direction: column;
		gap: 4rpx;
	}
	.detail-item-name {
		font-size: 25rpx;
		font-weight: 600;
		color: #1e293b;
	}
	.detail-item-sub {
		font-size: 21rpx;
		color: #64748b;
	}
	.detail-item-right {
		display: flex;
		flex-direction: column;
		align-items: flex-end;
		gap: 4rpx;
		flex-shrink: 0;
	}
	.detail-item-qty {
		font-size: 22rpx;
		color: #64748b;
	}
	.detail-item-total {
		font-size: 25rpx;
		font-weight: 600;
		color: #2563eb;
	}
	.addr-val {
		text-align: right;
		max-width: 460rpx;
	}
	.robot-avatar {
		overflow: hidden;
	}
	.robot-avatar-img {
		width: 100%;
		height: 100%;
		display: block;
		border-radius: 20rpx;
	}
	.order-spec-line {
		font-size: 22rpx;
		color: #165DFF;
	}
	.corp-status-text {
		color: #B45309;
		font-weight: 600;
	}
	.corp-modal-mask { position: fixed; inset: 0; background: rgba(15, 23, 42, 0.5); z-index: 300; display: flex; align-items: flex-end; }
	.corp-modal { width: 100%; max-height: 80vh; background: #FFFFFF; border-radius: 28rpx 28rpx 0 0; padding: 28rpx 28rpx calc(28rpx + env(safe-area-inset-bottom)); box-sizing: border-box; display: flex; flex-direction: column; }
	.corp-modal-head { display: flex; align-items: center; justify-content: space-between; margin-bottom: 18rpx; }
	.corp-modal-title { font-size: 32rpx; font-weight: 700; color: #0F172A; }
	.corp-modal-close { font-size: 34rpx; color: #94A3B8; padding: 6rpx; }
	.corp-modal-body { max-height: 62vh; }
	.corp-info-card { background: #F8FAFC; border: 1rpx solid #E2E8F0; border-radius: 16rpx; padding: 18rpx; margin-bottom: 20rpx; }
	.corp-copy-btn { margin-top: 14rpx; height: 70rpx; border-radius: 14rpx; background: #EEF4FF; color: #165DFF; font-size: 24rpx; font-weight: 600; display: flex; align-items: center; justify-content: center; }
	.corp-empty-tip { font-size: 25rpx; color: #64748B; background: #F8FAFC; border-radius: 14rpx; padding: 18rpx; margin-bottom: 18rpx; line-height: 1.5; }
	.corp-form { display: flex; flex-direction: column; gap: 14rpx; }
	.corp-input { height: 76rpx; padding: 0 20rpx; border-radius: 12rpx; background: #F8FAFC; border: 1rpx solid #CBD5E1; font-size: 26rpx; color: #0F172A; }
	.corp-submit-btn { height: 80rpx; border-radius: 14rpx; background: #165DFF; color: #FFFFFF; font-size: 28rpx; font-weight: 600; display: flex; align-items: center; justify-content: center; margin-top: 6rpx; }
	.corp-submit-btn.disabled { opacity: 0.6; }
</style>
