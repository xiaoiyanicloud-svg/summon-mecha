<template>
	<view class="mine-page">
		<!-- 第 1 层：身份与消息顶栏（科技蓝白自上而下渐变） -->
		<view class="hero-header" :style="headerSafeStyle">
			<view class="top-utility-row">
				<view class="top-actions">
					<view class="icon-btn" @tap="goPage('/pages/mine/notifications', true)">
						<SmIcon name="notify" :size="36" />
						<text v-if="counts.unread_notifications > 0" class="dot-badge sm-mono">
							{{ counts.unread_notifications > 99 ? '99+' : counts.unread_notifications }}
						</text>
					</view>
					<view class="icon-btn" @tap="goPage('/pages/mine/settings', false)">
						<SmIcon name="settings" :size="36" />
					</view>
				</view>
			</view>

			<view class="profile-row" @tap="onTapProfile">
				<image class="avatar" src="/static/default-avatar.png" mode="aspectFill" />
				<view class="profile-main">
					<view class="name-line">
						<text class="user-name">{{ isLoggedIn ? (customer.name || '召唤机甲用户') : '登录 / 注册账户' }}</text>
						<text v-if="isLoggedIn" class="edit-pill">编辑资料 ›</text>
					</view>
					<text v-if="userSubText" class="user-sub">{{ userSubText }}</text>
					<view v-if="isLoggedIn && identities.length" class="identity-badges">
						<text v-for="idItem in identities" :key="idItem.key" class="id-chip">{{ idItem.label }}</text>
					</view>
					<!-- #ifdef MP-WEIXIN -->
					<view v-if="isLoggedIn && !customer.wechat_bound" class="wx-bind-row">
						<text class="wx-bind-pill" @tap.stop="bindCurrentWechat">{{ wxBinding ? '绑定中...' : '绑定微信 · 支持微信支付 ›' }}</text>
					</view>
					<!-- #endif -->
				</view>
			</view>
		</view>

		<!-- 第 2 层：核心资产驾驶舱（仅在启用设备驾驶舱时显示，避免孤立单列卡片） -->
		<view class="cockpit-card" v-if="features.enableDeviceCockpit">
			<view class="cockpit-item" @tap="goPage('/pages/mine/devices', true)">
				<text class="cp-num sm-mono">{{ isLoggedIn ? counts.devices_total : '—' }}</text>
				<text class="cp-label">我的设备</text>
			</view>
			<view class="cp-divider" />
			<view class="cockpit-item" @tap="goPage('/pages/mine/skills', true)">
				<text class="cp-num sm-mono">{{ isLoggedIn ? counts.active_skills : '—' }}</text>
				<text class="cp-label">我的技能</text>
			</view>
			<view class="cp-divider" />
			<view class="cockpit-item" @tap="goPage('/pages/mine/deploy', true)">
				<text class="cp-num sm-mono">{{ isLoggedIn ? counts.running_deploy_tasks : '—' }}</text>
				<text class="cp-label">下发记录</text>
			</view>
			<view class="cp-divider" v-if="features.enableInvoices" />
			<view class="cockpit-item" v-if="features.enableInvoices" @tap="goPage('/pages/mine/invoices', true)">
				<text class="cp-num sm-mono">{{ isLoggedIn ? counts.invoices_total : '—' }}</text>
				<text class="cp-label">发票与抬头</text>
			</view>
		</view>

		<view class="body-wrap" :class="{ 'no-cockpit': !features.enableDeviceCockpit }">
			<!-- 第 3 层：订单履约与售后 -->
			<view class="panel-card">
				<view class="panel-head">
					<text class="panel-title">我的订单</text>
					<view class="panel-more" @tap="goOrderTab('all')">
						<text class="more-text">全部订单</text>
						<SmIcon name="chevron-right" :size="22" />
					</view>
				</view>
				<view class="order-row">
					<view class="order-cell" @tap="goOrderTab('pending')">
						<view class="order-icon-wrap">
							<SmIcon name="order-pending" :size="46" />
							<text v-if="orderCounts.pending > 0" class="cell-badge sm-mono">{{ orderCounts.pending }}</text>
						</view>
						<text class="order-label">待付款</text>
					</view>
					<view class="order-cell" @tap="goOrderTab('processing')">
						<view class="order-icon-wrap">
							<SmIcon name="order-shipping" :size="46" />
							<text v-if="orderCounts.processing > 0" class="cell-badge sm-mono">{{ orderCounts.processing }}</text>
						</view>
						<text class="order-label">履约中</text>
					</view>
					<view class="order-cell" @tap="goOrderTab('completed')">
						<view class="order-icon-wrap">
							<SmIcon name="order-done" :size="46" />
						</view>
						<text class="order-label">已完成</text>
					</view>
					<view class="order-cell" @tap="goPage('/pages/mine/after-sales', true)">
						<view class="order-icon-wrap">
							<SmIcon name="after-sales" :size="46" />
							<text v-if="counts.open_after_sales > 0" class="cell-badge warn sm-mono">{{ counts.open_after_sales }}</text>
						</view>
						<text class="order-label">售后</text>
					</view>
					<view class="order-cell" @tap="goPage('/pages/scene/requests', false)">
						<view class="order-icon-wrap">
							<SmIcon name="custom" :size="46" />
							<text v-if="counts.scene_requests > 0" class="cell-badge subtle sm-mono">{{ counts.scene_requests }}</text>
						</view>
						<text class="order-label">场景定制</text>
					</view>
				</view>
			</view>

			<!-- 第 4 层：常用服务宫格 -->
			<view class="panel-card">
				<view class="panel-head">
					<text class="panel-title">常用服务</text>
				</view>
				<view class="tool-grid">
					<view class="tool-item" @tap="goPage('/pages/mine/address', false)">
						<view class="tool-icon"><SmIcon name="location" :size="46" /></view>
						<text class="tool-label">收货地址</text>
					</view>
					<view class="tool-item" v-if="features.enableFavorites" @tap="goPage('/pages/ecosystem/my-favorites?tab=product', false)">
						<view class="tool-icon"><SmIcon name="favorite" :size="46" /></view>
						<text class="tool-label">我的收藏</text>
					</view>
					<view class="tool-item" v-if="!features.enableDeviceCockpit && features.enableInvoices" @tap="goPage('/pages/mine/invoices', true)">
						<view class="tool-icon">
							<SmIcon name="invoice" :size="46" />
							<text v-if="counts.invoices_total > 0" class="cell-badge subtle sm-mono">{{ counts.invoices_total }}</text>
						</view>
						<text class="tool-label">发票抬头</text>
					</view>
					<view class="tool-item" v-if="features.enableMyRegistrations" @tap="goPage('/pages/ecosystem/my-registrations', true)">
						<view class="tool-icon"><SmIcon name="event" :size="46" /></view>
						<text class="tool-label">我的赛事</text>
					</view>
					<view class="tool-item" @tap="goPage('/pages/mine/tickets', true)">
						<view class="tool-icon">
							<SmIcon name="service" :size="46" />
							<text v-if="counts.open_tickets > 0" class="cell-badge sm-mono">{{ counts.open_tickets }}</text>
						</view>
						<text class="tool-label">客服工单</text>
					</view>
					<view class="tool-item" v-if="features.enableIncidents" @tap="goPage('/pages/mine/incidents', true)">
						<view class="tool-icon"><SmIcon name="shield-lock" :size="46" /></view>
						<text class="tool-label">事故上报</text>
					</view>
					<view class="tool-item" @tap="goPage('/pages/mine/notifications', true)">
						<view class="tool-icon">
							<SmIcon name="notify" :size="46" />
							<text v-if="counts.unread_notifications > 0" class="cell-badge sm-mono">{{ counts.unread_notifications }}</text>
						</view>
						<text class="tool-label">消息通知</text>
					</view>
					<view class="tool-item" @tap="goPage('/pages/mine/legal?slug=terms-of-use', false)">
						<view class="tool-icon"><SmIcon name="doc-text" :size="46" /></view>
						<text class="tool-label">服务条款</text>
					</view>
					<view class="tool-item" @tap="goPage('/pages/mine/settings', false)">
						<view class="tool-icon"><SmIcon name="settings" :size="46" /></view>
						<text class="tool-label">账户设置</text>
					</view>
				</view>
			</view>

			<!-- 第 5 层：企业服务 -->
			<view class="panel-card">
				<view class="panel-head">
					<text class="panel-title">企业服务</text>
				</view>

				<view class="tob-main-card" @tap="goPage('/pages/mine/portal-hub', true)">
					<view class="tob-main-left">
						<view class="tob-main-icon"><SmIcon name="hub-portal" :size="44" /></view>
						<view class="tob-main-info">
							<view class="tob-title-line">
								<text class="tob-main-title">{{ features.enableDevPortal ? '商家/开发者工作台' : '商家工作台（供给端）' }}</text>
								<text v-if="hasBusinessRole" class="tob-active-tag">已开通</text>
							</view>
						</view>
					</view>
					<view class="tob-enter-pill">
						<text class="tob-enter-text">工作台</text>
						<text class="tob-enter-arrow">›</text>
					</view>
				</view>

				<view class="tob-sub-grid">
					<view class="tob-sub-card" @tap="goPage('/pages/mine/supplier', false)">
						<view class="tob-sub-icon"><SmIcon name="hub-supplier" :size="38" /></view>
						<view class="tob-sub-info">
							<text class="tob-sub-title">供应商入驻</text>
						</view>
					</view>
					<view class="tob-sub-card" @tap="goPage('/pages/mine/cooperate', false)">
						<view class="tob-sub-icon"><SmIcon name="hub-coop" :size="38" /></view>
						<view class="tob-sub-info">
							<text class="tob-sub-title">商务合作</text>
						</view>
					</view>
				</view>
			</view>

			<view style="height: 150rpx;"></view>
		</view>

		<!-- 底部主导航 -->
		<CustomTabBar currentPage="/pages/mine/index" />

		<!-- 登录 / 注册 / 找回密码弹窗（统一复用 AuthModal 组件） -->
		<AuthModal
			:visible="showAuthModal"
			@close="showAuthModal = false"
			@success="onAuthModalSuccess"
		/>
	</view>
</template>

<script>
import CustomTabBar from '@/components/CustomTabBar.vue'
import SmIcon from '@/components/SmIcon.vue'
import AuthModal from '@/components/AuthModal.vue'
import { authApi } from '@/utils/api'
import { claimGuestSceneRequests } from '@/utils/scene-request'
import { wxLoginCode, POST_LOGIN_REDIRECT_KEY, OPEN_AUTH_MODAL_KEY } from '@/utils/auth'
import { TOKEN_KEY, CUSTOMER_KEY } from '@/utils/config'
import FEATURES from '@/utils/features'

const EMPTY_COUNTS = () => ({
	devices_total: 0,
	devices_online: 0,
	active_skills: 0,
	running_deploy_tasks: 0,
	invoices_total: 0,
	unread_notifications: 0,
	open_after_sales: 0,
	open_tickets: 0,
	scene_requests: 0,
	order_counts: { all: 0, pending: 0, processing: 0, completed: 0, canceled: 0 },
})

export default {
	components: { CustomTabBar, SmIcon, AuthModal },
	data() {
		let statusBarPx = 0
		let capsuleBottomPx = 0
		try {
			const sys = typeof uni !== 'undefined' && uni.getSystemInfoSync ? uni.getSystemInfoSync() : null
			if (sys && Number(sys.statusBarHeight) > 0) statusBarPx = Number(sys.statusBarHeight)
		} catch (_) {}
		// #ifdef MP
		try {
			const rect = uni.getMenuButtonBoundingClientRect && uni.getMenuButtonBoundingClientRect()
			if (rect && rect.bottom > 0) capsuleBottomPx = Number(rect.bottom)
		} catch (_) {}
		// #endif
		return {
			features: FEATURES,
			statusBarPx,
			capsuleBottomPx,
			isLoggedIn: false,
			customer: {},
			identities: [],
			counts: EMPTY_COUNTS(),
			pendingJumpUrl: '',
			showAuthModal: false,
			wxBinding: false,
		}
	},
	computed: {
		headerSafeStyle() {
			const topPx = Math.max(this.statusBarPx > 0 ? this.statusBarPx + 14 : 0, this.capsuleBottomPx > 0 ? this.capsuleBottomPx + 8 : 0)
			if (topPx > 0) {
				return { paddingTop: `${topPx}px` }
			}
			return {}
		},
		maskedPhone() {
			const p = String((this.customer && this.customer.phone) || '').trim()
			if (!p) return ''
			return p.replace(/^(\d{3})\d{4}(\d{4})$/, '$1****$2')
		},
		orderCounts() {
			return (this.counts && this.counts.order_counts) || { pending: 0, processing: 0, completed: 0 }
		},
		hasBusinessRole() {
			return this.identities.some(i => i.key === 'merchant' || i.key === 'developer' || i.key === 'supplier')
		},
		userSubText() {
			if (!this.isLoggedIn) return '登录后查看订单与设备'
			return this.customer.company_name || this.maskedPhone || ''
		},
	},
	onLoad(q) {
		if (q && q.page) {
			const map = {
				address: '/pages/mine/address',
				invoice: '/pages/mine/invoices',
				cooperate: '/pages/mine/cooperate',
				supplier: '/pages/mine/supplier',
				settings: '/pages/mine/settings',
			}
			if (map[q.page]) {
				setTimeout(() => uni.navigateTo({ url: map[q.page] }), 60)
			}
		}
	},
	onShow() {
		this.syncSessionState()
		const redirect = uni.getStorageSync(POST_LOGIN_REDIRECT_KEY)
		if (redirect) {
			uni.removeStorageSync(POST_LOGIN_REDIRECT_KEY)
			this.pendingJumpUrl = String(redirect)
		}
		const openModal = uni.getStorageSync(OPEN_AUTH_MODAL_KEY)
		if (openModal) {
			uni.removeStorageSync(OPEN_AUTH_MODAL_KEY)
			if (!this.isLoggedIn) {
				this.showAuthModal = true
			}
		}
	},
	methods: {
		syncSessionState() {
			const token = uni.getStorageSync(TOKEN_KEY)
			if (!token) {
				this.isLoggedIn = false
				this.customer = {}
				this.identities = []
				this.counts = EMPTY_COUNTS()
				return
			}
			this.isLoggedIn = true
			const cached = uni.getStorageSync(CUSTOMER_KEY) || {}
			this.customer = cached
			this.identities = Array.isArray(cached.identities) ? cached.identities : []
			this.fetchOverview()
		},
		fetchOverview() {
			authApi.overview()
				.then((res) => {
					const d = (res && res.data) || {}
					if (d.customer) {
						this.customer = { ...this.customer, ...d.customer }
						uni.setStorageSync(CUSTOMER_KEY, this.customer)
					}
					if (Array.isArray(d.identities)) {
						this.identities = d.identities
					}
					if (d.counts) {
						this.counts = { ...EMPTY_COUNTS(), ...d.counts }
					}
				})
				.catch((err) => {
					if (err && err.statusCode === 401) {
						this.isLoggedIn = false
						this.customer = {}
						this.identities = []
						this.counts = EMPTY_COUNTS()
					}
				})
		},
		onTapProfile() {
			if (this.isLoggedIn) {
				uni.navigateTo({ url: '/pages/mine/profile' })
			} else {
				this.pendingJumpUrl = ''
				this.showAuthModal = true
			}
		},
		goPage(url, requireAuth = false) {
			if (requireAuth && !this.isLoggedIn) {
				this.pendingJumpUrl = url
				this.showAuthModal = true
				return
			}
			uni.navigateTo({ url })
		},
		goOrderTab(status) {
			uni.setStorageSync('orderStatus', status)
			uni.switchTab({ url: '/pages/order/index' })
		},
		onAuthModalSuccess({ token, customer }) {
			this.applyAuthSuccess(token, customer)
		},
		bindCurrentWechat() {
			if (this.wxBinding) return
			this.wxBinding = true
			wxLoginCode()
				.then((code) => authApi.wechatBind(code))
				.then((res) => {
					const updated = (res && res.data && res.data.customer) || { ...this.customer, wechat_bound: true }
					this.customer = { ...this.customer, ...updated, wechat_bound: true }
					uni.setStorageSync(CUSTOMER_KEY, this.customer)
					uni.showToast({ title: '微信绑定成功', icon: 'success' })
				})
				.catch((err) => {
					uni.showToast({ title: (err && err.message) || '绑定微信失败', icon: 'none' })
				})
				.finally(() => {
					this.wxBinding = false
				})
		},
		applyAuthSuccess(token, customer) {
			uni.setStorageSync(TOKEN_KEY, token)
			uni.setStorageSync(CUSTOMER_KEY, customer)
			this.showAuthModal = false
			this.syncSessionState()
			claimGuestSceneRequests().catch(() => {})
			if (this.pendingJumpUrl) {
				const target = this.pendingJumpUrl
				this.pendingJumpUrl = ''
				const tabPaths = ['/pages/home/index', '/pages/robot/index', '/pages/ai/index', '/pages/order/index', '/pages/mine/index']
				const purePath = String(target).split('?')[0]
				setTimeout(() => {
					if (tabPaths.includes(purePath)) uni.switchTab({ url: purePath })
					else uni.navigateTo({ url: target })
				}, 250)
			}
		},
	},
}
</script>

<style scoped>
.mine-page { min-height: 100vh; background: #F4F7FB; }
.hero-header {
	padding: calc(28rpx + env(safe-area-inset-top)) 32rpx 88rpx;
	background: linear-gradient(180deg, #3F89F8 0%, #8FC3FF 42%, #ECF5FF 76%, #FFFFFF 90%, #F4F7FB 100%);
	color: #0F172A;
}
.top-utility-row { display: flex; align-items: center; justify-content: flex-end; margin-bottom: 16rpx; }
.top-actions { display: flex; align-items: center; gap: 18rpx; }
.icon-btn {
	width: 68rpx;
	height: 68rpx;
	border-radius: 50%;
	background: rgba(255, 255, 255, 0.82);
	border: 1rpx solid rgba(255, 255, 255, 0.92);
	box-shadow: 0 4rpx 12rpx rgba(22, 93, 255, 0.08);
	display: flex;
	align-items: center;
	justify-content: center;
	position: relative;
}
.dot-badge {
	position: absolute;
	top: -6rpx;
	right: -6rpx;
	min-width: 32rpx;
	height: 32rpx;
	padding: 0 8rpx;
	border-radius: 999rpx;
	background: #EF4444;
	color: #FFFFFF;
	font-size: 20rpx;
	font-weight: 700;
	display: flex;
	align-items: center;
	justify-content: center;
}
.profile-row { display: flex; align-items: center; gap: 24rpx; }
.avatar {
	width: 116rpx;
	height: 116rpx;
	border-radius: 50%;
	background: #FFFFFF;
	border: 4rpx solid #FFFFFF;
	box-shadow: 0 6rpx 18rpx rgba(22, 93, 255, 0.12);
	flex-shrink: 0;
}
.profile-main { flex: 1; min-width: 0; display: flex; flex-direction: column; gap: 8rpx; }
.name-line { display: flex; align-items: center; gap: 16rpx; }
.user-name { font-size: 36rpx; font-weight: 700; color: #0F172A; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.edit-pill { font-size: 22rpx; font-weight: 500; color: #165DFF; background: rgba(255, 255, 255, 0.82); border: 1rpx solid rgba(22, 93, 255, 0.18); padding: 4rpx 16rpx; border-radius: 999rpx; flex-shrink: 0; }
.user-sub { font-size: 24rpx; color: #475569; line-height: 1.45; }
.identity-badges { display: flex; flex-wrap: wrap; gap: 10rpx; margin-top: 6rpx; }
.id-chip {
	font-size: 21rpx;
	font-weight: 600;
	color: #165DFF;
	background: rgba(255, 255, 255, 0.88);
	border: 1rpx solid rgba(22, 93, 255, 0.16);
	padding: 3rpx 16rpx;
	border-radius: 999rpx;
}

.cockpit-card {
	margin: -54rpx 28rpx 22rpx;
	background: #FFFFFF;
	border-radius: 24rpx;
	padding: 28rpx 12rpx;
	display: flex;
	align-items: center;
	box-shadow: 0 10rpx 28rpx rgba(15, 23, 42, 0.06);
	border: 1rpx solid #E5EAF2;
	position: relative;
	z-index: 5;
}
.cockpit-item { flex: 1; display: flex; flex-direction: column; align-items: center; gap: 4rpx; }
.cp-num { font-size: 38rpx; font-weight: 700; color: #0F172A; line-height: 1.2; }
.cp-label { font-size: 25rpx; font-weight: 600; color: #334155; margin-top: 4rpx; }
.cp-divider { width: 1rpx; height: 64rpx; background: #EDF2F7; }

.body-wrap { padding: 0 28rpx; }
.body-wrap.no-cockpit { margin-top: -54rpx; position: relative; z-index: 5; }
.panel-card { background: #FFFFFF; border-radius: 24rpx; padding: 28rpx; margin-bottom: 22rpx; border: 1rpx solid #E5EAF2; }
.panel-head { display: flex; align-items: center; justify-content: space-between; margin-bottom: 24rpx; }
.panel-title { font-size: 30rpx; font-weight: 600; color: #0F172A; }
.panel-more { display: flex; align-items: center; gap: 6rpx; }
.more-text { font-size: 25rpx; color: #64748B; }

.order-row { display: grid; grid-template-columns: repeat(5, 1fr); gap: 8rpx; }
.order-cell { display: flex; flex-direction: column; align-items: center; gap: 12rpx; padding: 8rpx 0; }
.order-icon-wrap { position: relative; width: 64rpx; height: 64rpx; display: flex; align-items: center; justify-content: center; }
.order-label { font-size: 24rpx; color: #334155; font-weight: 500; }
.cell-badge {
	position: absolute;
	top: -6rpx;
	right: -10rpx;
	min-width: 30rpx;
	height: 30rpx;
	padding: 0 8rpx;
	border-radius: 999rpx;
	background: #2979FF;
	color: #FFFFFF;
	font-size: 20rpx;
	font-weight: 700;
	display: flex;
	align-items: center;
	justify-content: center;
}
.cell-badge.warn { background: #D97706; }
.cell-badge.subtle { background: #475569; }

.tob-main-card {
	padding: 24rpx;
	border-radius: 20rpx;
	background: #F8FAFD;
	border: 1rpx solid #E2ECF8;
	display: flex;
	align-items: center;
	justify-content: space-between;
	gap: 16rpx;
	margin-bottom: 18rpx;
}
.tob-main-left { display: flex; align-items: center; gap: 18rpx; flex: 1; min-width: 0; }
.tob-main-icon { width: 72rpx; height: 72rpx; border-radius: 18rpx; background: #EAF3FF; border: 1rpx solid #D6E7FF; display: flex; align-items: center; justify-content: center; flex-shrink: 0; }
.tob-main-info { flex: 1; min-width: 0; }
.tob-title-line { display: flex; align-items: center; gap: 10rpx; flex-wrap: nowrap; }
.tob-main-title { font-size: 28rpx; font-weight: 600; color: #0F172A; white-space: nowrap; }
.tob-active-tag { font-size: 21rpx; font-weight: 600; color: #059669; background: #ECFDF5; padding: 3rpx 12rpx; border-radius: 999rpx; white-space: nowrap; flex-shrink: 0; }
.tob-enter-pill { display: flex; align-items: center; gap: 6rpx; padding: 12rpx 22rpx; border-radius: 999rpx; background: #2979FF; color: #FFFFFF; flex-shrink: 0; }
.tob-enter-text { font-size: 24rpx; font-weight: 600; color: #FFFFFF; white-space: nowrap; }
.tob-enter-arrow { font-size: 26rpx; font-weight: 600; color: #FFFFFF; line-height: 1; }

.tob-sub-grid { display: grid; grid-template-columns: repeat(2, 1fr); gap: 16rpx; }
.tob-sub-card { padding: 20rpx 22rpx; border-radius: 18rpx; background: #F8FAFD; border: 1rpx solid #E8EEF6; display: flex; align-items: center; gap: 16rpx; }
.tob-sub-icon { width: 60rpx; height: 60rpx; border-radius: 14rpx; background: #EAF3FF; border: 1rpx solid #DCEAFF; display: flex; align-items: center; justify-content: center; flex-shrink: 0; }
.tob-sub-info { flex: 1; min-width: 0; display: flex; flex-direction: column; gap: 4rpx; }
.tob-sub-title { font-size: 27rpx; font-weight: 600; color: #0F172A; white-space: nowrap; }

.tool-grid { display: grid; grid-template-columns: repeat(4, 1fr); row-gap: 28rpx; column-gap: 12rpx; }
.tool-item { display: flex; flex-direction: column; align-items: center; gap: 12rpx; padding: 4rpx 0; }
.tool-icon { width: 60rpx; height: 60rpx; display: flex; align-items: center; justify-content: center; position: relative; }
.tool-label { font-size: 24rpx; color: #334155; font-weight: 500; }

.wx-bind-row { margin-top: 6rpx; }
.wx-bind-pill { display: inline-flex; align-items: center; font-size: 22rpx; font-weight: 600; color: #059669; background: rgba(236, 253, 245, 0.94); border: 1rpx solid rgba(5, 150, 105, 0.25); padding: 4rpx 16rpx; border-radius: 999rpx; }
</style>
