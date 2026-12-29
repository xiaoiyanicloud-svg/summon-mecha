<template>
	<!--
	  统一导航栏 —— 收敛原先散落在 12+ 页面里、逐字雷同的 `.nav-bar`。

	  ⚠ 设计取舍（有意为之,别"顺手统一"掉）:

	  1. **不合并视觉皮肤**。原页面出现 3 类皮肤,差异是真实存在的,不是笔误:
	     - `default`(9 页,高度 88rpx 白底):about / agent-setup / deploy /
	       incident-detail / incidents / legal / notifications / tickets / ticket-detail
	     - `safe`(devices / skills):顶部 `calc(80rpx + env(safe-area-inset-top))`,
	       刘海屏下导航栏不会被状态栏压住。**删掉这段 padding 就是真事故**,
	       所以两页保留自己的皮肤。
	     - `pill`(order-detail):返回键是 72rpx 圆形浅底按钮,标题 flex:1 居中。
	     - `sticky`(jineng):sticky 吸顶、px 单位、带 border-bottom。
	     - `frost`(rmfangan):半透明 + backdrop-blur 磨砂底、左侧带"返回"文字。
	   把它们强行合成一种皮肤 = 一次无截图为证的视觉回归。故按 variant 透出。

	  2. **返回行为已统一**:14 个页面原本都只是 `uni.navigateBack`。组件默认即此,
	     页面无需再定义 `goBack`。个别页面的**空状态"返回"按钮**仍调用各自的
	     `goBack`(那是页面级交互,不是导航栏),故这些页保留 goBack 方法。

	  3. **右侧用插槽**:jineng 的分享、rmfangan 的装饰图标是页面自己的内容,
	     `#right` 插槽交还给页面(插槽命中的是父作用域样式,所以分享图标样式留在页面里)。

	  用法:
	    <nav-bar title="我的技能" />
	    <nav-bar :title="docTitle" variant="safe" />
	    <nav-bar title="技能详情" variant="sticky"><template #right>…</template></nav-bar>
	-->
	<view class="nav-bar" :class="'nav-variant-' + variant" :style="safeBarStyle">
		<view class="nav-back" @click="onBack">
			<view v-if="variant === 'clean' || variant === 'default'" class="back-chevron"></view>
			<text v-else class="back-icon">‹</text>
			<text v-if="backText" class="back-text">{{ backText }}</text>
		</view>
		<text class="nav-title">{{ title }}</text>
		<view class="nav-right">
			<slot name="right" />
		</view>
	</view>
</template>

<script>
/**
 * 统一导航栏（uni-app Options API）。
 *
 * - 自动适配手机状态栏与安全区（statusBarHeight + safe-area-inset-top），防止刘海屏与小程序胶囊遮挡；
 * - 返回键默认 `uni.navigateBack({ delta: 1 })`；当页面栈只有 1 层（刷新/外链直达）时回退至「我的」Tab。
 */
export default {
	name: 'NavBar',
	props: {
		// 居中标题。留空则不显示（如 rmfangan 无标题）
		title: { type: String, default: '' },
		// 视觉皮肤：default | safe | pill | sticky | frost
		variant: { type: String, default: 'default' },
		// 返回键旁的文字（仅 rmfangan 用："返回"）
		backText: { type: String, default: '' },
		// 无历史栈时的兜底 Tab 路径
		fallbackTab: { type: String, default: '/pages/mine/index' },
	},
	data() {
		let statusBarPx = 0
		try {
			const sys = typeof uni !== 'undefined' && uni.getSystemInfoSync ? uni.getSystemInfoSync() : null
			if (sys && Number(sys.statusBarHeight) > 0) {
				statusBarPx = Number(sys.statusBarHeight)
			}
		} catch (_) {}
		// 小程序右上角胶囊（··· ◎）：导航栏高度与胶囊垂直居中对齐，右侧让出胶囊宽度，避免内容被胶囊/灵动岛遮挡
		let capsule = null
		// #ifdef MP
		try {
			const rect = uni.getMenuButtonBoundingClientRect && uni.getMenuButtonBoundingClientRect()
			const sys = uni.getSystemInfoSync ? uni.getSystemInfoSync() : null
			if (rect && rect.height > 0 && sys) {
				const topEdge = Math.max(statusBarPx, rect.top - 6)
				const gap = Math.max(8, rect.top - topEdge)
				capsule = {
					topEdge,
					barHeight: Math.max(48, rect.height + gap * 2),
					rightSpace: Math.max(0, (sys.windowWidth || sys.screenWidth) - rect.left),
				}
			}
		} catch (_) {}
		// #endif
		return {
			statusBarPx,
			capsule,
		}
	},
	computed: {
		safeBarStyle() {
			if (this.variant !== 'default' && this.variant !== 'clean') return {}
			if (this.capsule) {
				return {
					paddingTop: `${this.capsule.topEdge}px`,
					paddingRight: `${this.capsule.rightSpace + 10}px`,
					height: `${this.capsule.topEdge + this.capsule.barHeight}px`,
					minHeight: `${this.capsule.topEdge + this.capsule.barHeight}px`,
				}
			}
			const topPad = this.statusBarPx > 0 ? this.statusBarPx + 6 : 16
			return {
				paddingTop: `${topPad}px`,
				height: `calc(96rpx + ${topPad}px)`,
				minHeight: `calc(96rpx + ${topPad}px)`,
			}
		},
	},
	methods: {
		onBack() {
			const handled = !!(this.$attrs && this.$attrs.onBack)
			this.$emit('back')
			if (!handled) {
				const pages = typeof getCurrentPages === 'function' ? getCurrentPages() : []
				if (Array.isArray(pages) && pages.length <= 1) {
					const target = String(this.fallbackTab || '/pages/mine/index')
					const clean = target.split('?')[0]
					const tabPages = ['/pages/home/index', '/pages/robot/index', '/pages/ai/index', '/pages/order/index', '/pages/mine/index']
					if (tabPages.includes(clean)) {
						uni.switchTab({ url: clean })
					} else {
						uni.redirectTo({
							url: target,
							fail: () => uni.switchTab({ url: '/pages/mine/index' }),
						})
					}
					return
				}
				uni.navigateBack({ delta: 1 })
			}
		},
	},
}
</script>

<style scoped>
/* ===== 结构（所有皮肤共用） ===== */
.nav-bar {
	display: flex;
	align-items: center;
	justify-content: space-between;
	box-sizing: border-box;
	position: relative;
	z-index: 20;
}
.nav-title {
	font-weight: 600;
	color: #0F172A;
}

/* ===== default：与页面底色融为一体的标准导航栏（自动兼容安全区 + 胶囊 + 圆形线性返回键） ===== */
.nav-variant-default {
	min-height: calc(116rpx + env(safe-area-inset-top));
	padding: calc(16rpx + env(safe-area-inset-top)) 24rpx 12rpx;
	background: #F4F6FA;
	position: sticky;
	top: 0;
}
.nav-variant-default .nav-back {
	width: 64rpx;
	height: 64rpx;
	display: flex;
	align-items: center;
	justify-content: center;
	border-radius: 50%;
	background: #FFFFFF;
	box-shadow: 0 2rpx 8rpx rgba(15, 23, 42, 0.06);
	flex-shrink: 0;
}
.nav-variant-default .nav-back:active { background: #EEF2F7; }
.nav-variant-default .back-chevron {
	width: 18rpx;
	height: 18rpx;
	border-left: 4rpx solid #1F2937;
	border-bottom: 4rpx solid #1F2937;
	transform: translateX(3rpx) rotate(45deg);
	border-radius: 2rpx;
}
.nav-variant-default .nav-title {
	flex: 1;
	text-align: center;
	font-size: 32rpx;
	font-weight: 600;
	color: #111827;
	overflow: hidden;
	text-overflow: ellipsis;
	white-space: nowrap;
}
.nav-variant-default .nav-right {
	min-width: 64rpx;
	height: 64rpx;
	display: flex;
	align-items: center;
	justify-content: flex-end;
	flex-shrink: 0;
}

/* ===== clean：与页面背景融为一体的轻量导航（无白条割裂，线性返回箭头） ===== */
.nav-variant-clean {
	min-height: calc(116rpx + env(safe-area-inset-top));
	padding: calc(16rpx + env(safe-area-inset-top)) 24rpx 12rpx;
	background: #F4F6FA;
	position: sticky;
	top: 0;
}
.nav-variant-clean .nav-back {
	width: 64rpx;
	height: 64rpx;
	display: flex;
	align-items: center;
	justify-content: center;
	border-radius: 50%;
	background: #FFFFFF;
	box-shadow: 0 2rpx 8rpx rgba(15, 23, 42, 0.06);
	flex-shrink: 0;
}
.nav-variant-clean .nav-back:active { background: #EEF2F7; }
.nav-variant-clean .back-chevron {
	width: 18rpx;
	height: 18rpx;
	border-left: 4rpx solid #1F2937;
	border-bottom: 4rpx solid #1F2937;
	transform: translateX(3rpx) rotate(45deg);
	border-radius: 2rpx;
}
.nav-variant-clean .nav-title {
	flex: 1;
	text-align: center;
	font-size: 32rpx;
	font-weight: 600;
	color: #111827;
	overflow: hidden;
	text-overflow: ellipsis;
	white-space: nowrap;
}
.nav-variant-clean .nav-right {
	width: 64rpx;
	height: 64rpx;
	display: flex;
	align-items: center;
	justify-content: center;
	flex-shrink: 0;
}

/* ===== safe：顶到安全区下方（刘海屏不被状态栏压住） ===== */
.nav-variant-safe {
	padding: calc(24rpx + env(safe-area-inset-top)) 28rpx 20rpx;
	background: #FFFFFF;
	border-bottom: 1rpx solid #EEF2F7;
}
.nav-variant-safe .nav-back {
	min-width: 80rpx;
	height: 64rpx;
	display: flex;
	align-items: center;
}
.nav-variant-safe .back-icon { font-size: 46rpx; color: #0F172A; line-height: 1; }
.nav-variant-safe .nav-title {
	flex: 1;
	text-align: center;
	font-size: 33rpx;
	font-weight: 600;
	color: #0F172A;
	overflow: hidden;
	text-overflow: ellipsis;
	white-space: nowrap;
}
.nav-variant-safe .nav-right {
	min-width: 80rpx;
	height: 64rpx;
	display: flex;
	align-items: center;
	justify-content: flex-end;
}

/* ===== pill：圆形浅底返回键（order-detail） ===== */
.nav-variant-pill {
	padding: 88rpx 24rpx 20rpx;
	background-color: #ffffff;
	border-bottom: 1rpx solid #f1f5f9;
	flex-shrink: 0;
}
.nav-variant-pill .nav-back {
	width: 72rpx;
	height: 72rpx;
	display: flex;
	align-items: center;
	justify-content: center;
	border-radius: 50%;
	background: #f8faff;
}
.nav-variant-pill .nav-back:active { background: #e8edf3; }
.nav-variant-pill .back-icon { font-size: 48rpx; font-weight: 300; color: #1e293b; }
.nav-variant-pill .nav-title { flex: 1; text-align: center; font-size: 34rpx; font-weight: 600; color: #1e293b; }
.nav-variant-pill .nav-right { width: 72rpx; }

/* ===== sticky：吸顶（jineng，原样式用 px） ===== */
/* 顶部留 18px（原 12px）：返回键原来贴着页面最上沿，视觉上太顶；
   再加安全区，刘海屏/小程序状态栏下不会被压住。 */
.nav-variant-sticky {
	padding: calc(18px + env(safe-area-inset-top)) 20px 12px;
	background-color: #ffffff;
	position: sticky;
	top: 0;
	z-index: 10;
	border-bottom: 1px solid #eee;
}
.nav-variant-sticky .nav-back { width: 60px; font-size: 28px; color: #333; text-align: left; }
.nav-variant-sticky .back-icon { font-weight: 300; }
.nav-variant-sticky .nav-title { font-size: 18px; font-weight: 600; color: #222; }
.nav-variant-sticky .nav-right { width: 60px; font-size: 28px; color: #333; text-align: right; }

/* ===== frost：半透明磨砂底 + 左侧"返回"文字（rmfangan） ===== */
.nav-variant-frost {
	flex-shrink: 0;
	height: 88rpx;
	padding: 0 20rpx;
	background: rgba(255, 255, 255, 0.9);
	backdrop-filter: blur(10rpx);
	box-shadow: 0 2rpx 12rpx rgba(15, 23, 42, 0.04);
}
.nav-variant-frost .nav-back { width: 76rpx; display: flex; align-items: center; }
/* 原 rmfangan 里 .nav-back 规则无对应元素（死规则），返回箭头实际走默认字号；
   此处按现状保留，不做"修正"。 */
.nav-variant-frost .back-icon { font-weight: 300; color: #0F172A; }
.nav-variant-frost .back-text { font-size: 26rpx; color: #334155; margin-left: 4rpx; }
.nav-variant-frost .nav-title { flex: 1; text-align: center; font-size: 32rpx; font-weight: 600; color: #0F172A; overflow: hidden; white-space: nowrap; text-overflow: ellipsis; }
.nav-variant-frost .nav-right { width: 76rpx; display: flex; align-items: center; justify-content: flex-end; }
</style>
