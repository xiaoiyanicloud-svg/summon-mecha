<template>
	<view v-if="visible" class="auth-mask" @tap="handleClose">
		<view class="auth-sheet" @tap.stop>
			<view class="auth-head">
				<view class="auth-head-text">
					<text class="auth-title">{{ displayTitle }}</text>
					<text v-if="subtitle" class="auth-subtitle">{{ subtitle }}</text>
				</view>
				<view class="auth-close" @tap="handleClose"><SmIcon name="close" :size="26" /></view>
			</view>

			<view v-if="authMode !== 'forgot'" class="mode-switch">
				<view class="mode-btn" :class="{ active: authMode === 'login' }" @tap="switchMode('login')">账号登录</view>
				<view class="mode-btn" :class="{ active: authMode === 'register' }" @tap="switchMode('register')">新用户注册</view>
			</view>

			<!-- 登录表单 -->
			<view v-if="authMode === 'login'" class="auth-body">
				<!-- #ifdef MP-WEIXIN -->
				<view class="wx-login-box">
					<view class="wx-login-btn" :class="{ disabled: wxLoggingIn }" @tap="submitWechatLogin">
						<text class="wx-login-btn-text">{{ wxLoggingIn ? '正在微信登录...' : '微信一键登录' }}</text>
					</view>
					<button
						class="wx-phone-btn"
						open-type="getPhoneNumber"
						:disabled="wxLoggingIn"
						@getphonenumber="onWechatPhoneLogin"
					>
						微信手机号快捷登录
					</button>
					<view class="wx-divider">
						<view class="wx-divider-line" />
						<text class="wx-divider-text">或使用邮箱密码登录</text>
						<view class="wx-divider-line" />
					</view>
				</view>
				<!-- #endif -->
				<view class="input-box">
					<SmIcon name="mail" :size="32" />
					<input class="auth-input" type="text" v-model="loginForm.email" placeholder="请输入注册邮箱" />
				</view>
				<view class="input-box">
					<SmIcon name="lock" :size="32" />
					<input class="auth-input" type="password" v-model="loginForm.password" placeholder="请输入登录密码" />
				</view>
				<view class="forgot-row">
					<text class="forgot-link" @tap="switchMode('forgot')">忘记密码？</text>
				</view>
			</view>

			<!-- 注册表单 -->
			<view v-else-if="authMode === 'register'" class="auth-body">
				<view class="input-box">
					<SmIcon name="user" :size="32" />
					<input class="auth-input" type="text" v-model="regForm.name" placeholder="真实姓名或企业联系人" maxlength="50" />
				</view>
				<view class="input-box">
					<SmIcon name="mail" :size="32" />
					<input class="auth-input" type="text" v-model="regForm.email" placeholder="常用邮箱（作为登录账号）" />
				</view>
				<view class="input-box">
					<SmIcon name="building" :size="32" />
					<input class="auth-input" type="text" v-model="regForm.company_name" placeholder="所属企业/机构（选填）" maxlength="120" />
				</view>
				<view class="input-box">
					<SmIcon name="lock" :size="32" />
					<input class="auth-input" type="password" v-model="regForm.password" placeholder="设置登录密码（至少 6 位）" />
				</view>
				<view class="input-box">
					<SmIcon name="lock" :size="32" />
					<input class="auth-input" type="password" v-model="regForm.confirmPassword" placeholder="再次确认密码" />
				</view>
			</view>

			<!-- 找回密码表单 -->
			<view v-else class="auth-body">
				<view class="code-row">
					<view class="input-box flex-1">
						<SmIcon name="mail" :size="32" />
						<input class="auth-input" type="text" v-model="forgotForm.email" placeholder="请输入注册邮箱" />
					</view>
					<view class="send-code-btn" :class="{ disabled: codeCooldown > 0 }" @tap="sendResetCode">
						{{ codeCooldown > 0 ? `${codeCooldown}s` : '获取验证码' }}
					</view>
				</view>
				<view class="input-box">
					<SmIcon name="key" :size="32" />
					<input class="auth-input sm-mono" type="number" v-model="forgotForm.code" placeholder="6 位邮箱重置验证码" maxlength="6" />
				</view>
				<view class="input-box">
					<SmIcon name="lock" :size="32" />
					<input class="auth-input" type="password" v-model="forgotForm.password" placeholder="设置新密码（至少 6 位）" />
				</view>
				<view class="input-box">
					<SmIcon name="lock" :size="32" />
					<input class="auth-input" type="password" v-model="forgotForm.password_confirmation" placeholder="再次确认新密码" />
				</view>
				<view class="forgot-row">
					<text class="forgot-link" @tap="switchMode('login')">‹ 返回密码登录</text>
				</view>
			</view>

			<!-- 协议勾选（加大点击区，减少误触） -->
			<view v-if="authMode !== 'forgot'" class="agree-row" @tap="agreedPolicy = !agreedPolicy">
				<view class="agree-box" :class="{ checked: agreedPolicy }">{{ agreedPolicy ? '✓' : '' }}</view>
				<text class="agree-text">
					我已阅读并同意
					<text class="policy-link" @tap.stop="openLegal('terms-of-use')">《用户服务协议》</text>
					与
					<text class="policy-link" @tap.stop="openLegal('privacy-policy')">《隐私政策》</text>
				</text>
			</view>

			<view class="auth-submit-btn" :class="{ disabled: submitting }" @tap="handleAuthSubmit">
				{{ submitText }}
			</view>
		</view>
	</view>
</template>

<script>
import SmIcon from '@/components/SmIcon.vue'
import { authApi } from '@/utils/api'
import { claimGuestSceneRequests } from '@/utils/scene-request'
import { performWechatLogin } from '@/utils/auth'
import { TOKEN_KEY, CUSTOMER_KEY } from '@/utils/config'
import { splitName } from '@/utils/address'

export default {
	name: 'AuthModal',
	components: { SmIcon },
	props: {
		visible: { type: Boolean, default: false },
		title: { type: String, default: '' },
		subtitle: { type: String, default: '' },
		initialMode: { type: String, default: 'login' },
	},
	emits: ['close', 'success'],
	data() {
		return {
			authMode: 'login',
			wxLoggingIn: false,
			submitting: false,
			agreedPolicy: false,
			codeCooldown: 0,
			cooldownTimer: null,
			loginForm: { email: '', password: '' },
			regForm: { name: '', email: '', company_name: '', password: '', confirmPassword: '' },
			forgotForm: { email: '', code: '', password: '', password_confirmation: '' },
		}
	},
	computed: {
		displayTitle() {
			if (this.authMode === 'register') return '注册新账户'
			if (this.authMode === 'forgot') return '找回登录密码'
			return this.title || '登录召唤机甲账户'
		},
		submitText() {
			if (this.submitting) return '处理中...'
			if (this.authMode === 'register') return '同意协议并注册'
			if (this.authMode === 'forgot') return '确认重置密码'
			return '立即登录'
		},
	},
	watch: {
		visible(val) {
			if (val) {
				this.authMode = ['login', 'register', 'forgot'].includes(this.initialMode) ? this.initialMode : 'login'
			}
		},
	},
	beforeUnmount() {
		if (this.cooldownTimer) {
			clearInterval(this.cooldownTimer)
			this.cooldownTimer = null
		}
	},
	methods: {
		handleClose() {
			this.$emit('close')
		},
		switchMode(mode) {
			this.authMode = mode
		},
		openLegal(slug) {
			uni.navigateTo({ url: `/pages/mine/legal?slug=${slug}` })
		},
		handleAuthSubmit() {
			if (this.submitting || this.wxLoggingIn) return
			if (this.authMode === 'forgot') {
				this.submitForgotReset()
				return
			}
			if (!this.agreedPolicy) {
				uni.showToast({ title: '请先阅读并勾选同意用户服务协议与隐私政策', icon: 'none' })
				return
			}
			if (this.authMode === 'login') this.submitLogin()
			else this.submitRegister()
		},
		submitLogin() {
			const email = String(this.loginForm.email || '').trim()
			const password = this.loginForm.password
			if (!email) { uni.showToast({ title: '请输入登录邮箱', icon: 'none' }); return }
			if (!password) { uni.showToast({ title: '请输入登录密码', icon: 'none' }); return }

			this.submitting = true
			authApi.login(email, password)
				.then((res) => {
					const d = (res && res.data) || {}
					if (!d.token) {
						uni.showToast({ title: '登录失败：未获取到会话凭证', icon: 'none' })
						return
					}
					this.finishAuth(d.token, d.customer || { email })
				})
				.catch((err) => {
					uni.showToast({ title: (err && err.message) || '登录失败', icon: 'none' })
				})
				.finally(() => {
					this.submitting = false
				})
		},
		submitRegister() {
			const f = this.regForm
			const name = String(f.name || '').trim()
			const email = String(f.email || '').trim()
			if (!name) { uni.showToast({ title: '请填写姓名或联系人', icon: 'none' }); return }
			if (!/^[\w.-]+@[\w-]+(\.[\w-]+)+$/.test(email)) { uni.showToast({ title: '请输入有效的邮箱地址', icon: 'none' }); return }
			if (!f.password || f.password.length < 6) { uni.showToast({ title: '登录密码至少 6 位', icon: 'none' }); return }
			if (f.password !== f.confirmPassword) { uni.showToast({ title: '两次输入的密码不一致', icon: 'none' }); return }

			const [first_name, last_name] = splitName(name)
			const payload = {
				first_name,
				last_name,
				email,
				password: f.password,
			}
			if (String(f.company_name || '').trim()) {
				payload.company_name = String(f.company_name).trim()
			}
			this.submitting = true
			authApi.register(payload)
				.then((res) => {
					const d = (res && res.data) || {}
					if (!d.token) {
						uni.showToast({ title: '注册成功，请使用邮箱登录', icon: 'none' })
						this.authMode = 'login'
						this.loginForm.email = email
						return
					}
					this.finishAuth(d.token, d.customer || { name, email })
				})
				.catch((err) => {
					uni.showToast({ title: (err && err.message) || '注册失败', icon: 'none' })
				})
				.finally(() => {
					this.submitting = false
				})
		},
		submitWechatLogin() {
			if (this.wxLoggingIn || this.submitting) return
			if (!this.agreedPolicy) {
				uni.showToast({ title: '请先阅读并勾选同意用户服务协议与隐私政策', icon: 'none' })
				return
			}
			this.wxLoggingIn = true
			performWechatLogin()
				.then(({ token, customer }) => {
					this.finishAuth(token, customer)
				})
				.catch((err) => {
					uni.showToast({ title: (err && err.message) || '微信登录失败，请尝试邮箱登录', icon: 'none' })
				})
				.finally(() => {
					this.wxLoggingIn = false
				})
		},
		onWechatPhoneLogin(e) {
			if (this.wxLoggingIn || this.submitting) return
			if (!this.agreedPolicy) {
				uni.showToast({ title: '请先阅读并勾选同意用户服务协议与隐私政策', icon: 'none' })
				return
			}
			const detail = (e && e.detail) || {}
			const phoneCode = detail.code || ''
			if (!phoneCode) {
				if (/deny/i.test(String(detail.errMsg || ''))) {
					uni.showToast({ title: '已取消手机号授权', icon: 'none' })
				} else {
					uni.showToast({ title: '未获取到手机号授权凭证，可点击「微信一键登录」', icon: 'none' })
				}
				return
			}
			this.wxLoggingIn = true
			performWechatLogin({ phoneCode })
				.then(({ token, customer }) => {
					this.finishAuth(token, customer)
				})
				.catch((err) => {
					uni.showToast({ title: (err && err.message) || '手机号快捷登录失败', icon: 'none' })
				})
				.finally(() => {
					this.wxLoggingIn = false
				})
		},
		finishAuth(token, customer) {
			uni.setStorageSync(TOKEN_KEY, token)
			uni.setStorageSync(CUSTOMER_KEY, customer)
			this.wxLoggingIn = false
			this.submitting = false
			this.loginForm = { email: '', password: '' }
			this.regForm = { name: '', email: '', company_name: '', password: '', confirmPassword: '' }
			claimGuestSceneRequests().catch(() => {})
			uni.showToast({ title: '欢迎回来', icon: 'success' })
			this.$emit('success', { token, customer })
			this.$emit('close')
		},
		sendResetCode() {
			if (this.codeCooldown > 0) return
			const email = String(this.forgotForm.email || '').trim()
			if (!/^[\w.-]+@[\w-]+(\.[\w-]+)+$/.test(email)) {
				uni.showToast({ title: '请先输入正确的注册邮箱', icon: 'none' })
				return
			}
			authApi.forgotPassword(email)
				.then((res) => {
					uni.showToast({ title: (res && res.message) || '若邮箱已注册，验证码已发出', icon: 'none' })
					this.codeCooldown = 60
					if (this.cooldownTimer) clearInterval(this.cooldownTimer)
					this.cooldownTimer = setInterval(() => {
						this.codeCooldown -= 1
						if (this.codeCooldown <= 0) {
							clearInterval(this.cooldownTimer)
							this.cooldownTimer = null
						}
					}, 1000)
				})
				.catch((err) => {
					uni.showToast({ title: (err && err.message) || '发送失败', icon: 'none' })
				})
		},
		submitForgotReset() {
			const f = this.forgotForm
			if (!f.email.trim() || !f.code.trim()) {
				uni.showToast({ title: '请填写邮箱与 6 位验证码', icon: 'none' })
				return
			}
			if (!f.password || f.password.length < 6) {
				uni.showToast({ title: '新密码至少 6 位', icon: 'none' })
				return
			}
			if (f.password !== f.password_confirmation) {
				uni.showToast({ title: '两次输入的新密码不一致', icon: 'none' })
				return
			}
			this.submitting = true
			authApi.resetPassword({
				email: f.email.trim(),
				code: f.code.trim(),
				password: f.password,
				password_confirmation: f.password_confirmation,
			})
				.then(() => {
					uni.showToast({ title: '密码已重置，请登录', icon: 'success' })
					this.loginForm.email = f.email.trim()
					this.forgotForm = { email: '', code: '', password: '', password_confirmation: '' }
					this.authMode = 'login'
				})
				.catch((err) => {
					uni.showToast({ title: (err && err.message) || '重置密码失败', icon: 'none' })
				})
				.finally(() => {
					this.submitting = false
				})
		},
	},
}
</script>

<style scoped>
/* z-index: 850 —— 严格高于页面详情(500)/规格地址弹层(600-650)/底栏(200)，
   严格低于 uni.showToast / uni.showModal(999)，避免任何校验提示被遮挡。 */
.auth-mask {
	position: fixed;
	top: 0;
	left: 0;
	right: 0;
	bottom: 0;
	background: rgba(15, 23, 42, 0.52);
	z-index: 850;
	display: flex;
	align-items: flex-end;
}
.auth-sheet {
	width: 100%;
	max-height: 88vh;
	overflow-y: auto;
	background: #FFFFFF;
	border-radius: 32rpx 32rpx 0 0;
	padding: 32rpx 32rpx calc(36rpx + env(safe-area-inset-bottom));
	box-sizing: border-box;
}
.auth-head {
	display: flex;
	justify-content: space-between;
	align-items: flex-start;
	margin-bottom: 24rpx;
}
.auth-head-text {
	flex: 1;
	min-width: 0;
	padding-right: 16rpx;
}
.auth-title {
	display: block;
	font-size: 34rpx;
	font-weight: 700;
	color: #0F172A;
}
.auth-subtitle {
	display: block;
	margin-top: 8rpx;
	font-size: 24rpx;
	color: #64748B;
	line-height: 1.45;
}
.auth-close {
	padding: 8rpx;
}
.mode-switch {
	display: flex;
	background: #F1F5F9;
	border-radius: 16rpx;
	padding: 6rpx;
	margin-bottom: 24rpx;
}
.mode-btn {
	flex: 1;
	height: 68rpx;
	border-radius: 12rpx;
	display: flex;
	align-items: center;
	justify-content: center;
	font-size: 27rpx;
	font-weight: 600;
	color: #475569;
}
.mode-btn.active {
	background: #FFFFFF;
	color: #165DFF;
	box-shadow: 0 2rpx 8rpx rgba(15, 23, 42, 0.06);
}
.auth-body {
	display: flex;
	flex-direction: column;
	gap: 18rpx;
}
.wx-login-box {
	display: flex;
	flex-direction: column;
	gap: 14rpx;
	margin-bottom: 6rpx;
}
.wx-login-btn {
	height: 88rpx;
	border-radius: 18rpx;
	background: #07C160;
	display: flex;
	align-items: center;
	justify-content: center;
}
.wx-login-btn.disabled {
	opacity: 0.6;
}
.wx-login-btn-text {
	font-size: 30rpx;
	font-weight: 600;
	color: #FFFFFF;
}
.wx-phone-btn {
	width: 100%;
	height: 78rpx;
	line-height: 78rpx;
	border-radius: 18rpx;
	background: #ECFDF5;
	color: #047857;
	font-size: 26rpx;
	font-weight: 600;
	border: 1rpx solid #A7F3D0;
	margin: 0;
	padding: 0;
}
.wx-phone-btn::after {
	border: none;
}
.wx-divider {
	display: flex;
	align-items: center;
	gap: 16rpx;
	margin: 10rpx 0 4rpx;
}
.wx-divider-line {
	flex: 1;
	height: 1rpx;
	background: #E2E8F0;
}
.wx-divider-text {
	font-size: 23rpx;
	color: #94A3B8;
	white-space: nowrap;
}
.code-row {
	display: flex;
	gap: 14rpx;
	align-items: center;
}
.flex-1 {
	flex: 1;
}
.input-box {
	height: 86rpx;
	padding: 0 24rpx;
	border-radius: 16rpx;
	background: #F8FAFC;
	border: 1rpx solid #E2E8F0;
	display: flex;
	align-items: center;
	gap: 16rpx;
}
.auth-input {
	flex: 1;
	font-size: 28rpx;
	color: #0F172A;
}
.send-code-btn {
	height: 86rpx;
	padding: 0 26rpx;
	border-radius: 16rpx;
	background: #EEF4FF;
	color: #165DFF;
	font-size: 25rpx;
	font-weight: 600;
	display: flex;
	align-items: center;
	justify-content: center;
	flex-shrink: 0;
}
.send-code-btn.disabled {
	opacity: 0.55;
}
.forgot-row {
	display: flex;
	justify-content: flex-end;
	padding: 4rpx 0;
}
.forgot-link {
	font-size: 25rpx;
	color: #165DFF;
	font-weight: 500;
}
.agree-row {
	display: flex;
	align-items: flex-start;
	gap: 14rpx;
	margin: 18rpx 0 4rpx;
	padding: 8rpx 0;
}
.agree-box {
	width: 36rpx;
	height: 36rpx;
	border-radius: 8rpx;
	border: 2rpx solid #CBD5E1;
	display: flex;
	align-items: center;
	justify-content: center;
	font-size: 22rpx;
	color: #FFFFFF;
	flex-shrink: 0;
	margin-top: 2rpx;
}
.agree-box.checked {
	background: #165DFF;
	border-color: #165DFF;
}
.agree-text {
	flex: 1;
	font-size: 24rpx;
	color: #64748B;
	line-height: 1.5;
}
.policy-link {
	color: #165DFF;
	font-weight: 500;
}
.auth-submit-btn {
	height: 92rpx;
	border-radius: 20rpx;
	background: #165DFF;
	color: #FFFFFF;
	font-size: 30rpx;
	font-weight: 600;
	display: flex;
	align-items: center;
	justify-content: center;
	margin-top: 20rpx;
}
.auth-submit-btn.disabled {
	opacity: 0.6;
}
</style>
