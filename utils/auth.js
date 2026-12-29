/**
 * 统一登录态守卫与微信小程序一键登录辅助工具。
 *
 * - 强制登录链路：未登录进入下单页或点击立即下单时，记住目标跳转 URL 并切换至「我的」自动弹登录面板。
 * - 登录成功后由 pages/mine/index.vue 读取 POST_LOGIN_REDIRECT_KEY 并自动跳回原结算页。
 */
import { authApi } from './api'
import { claimGuestSceneRequests } from './scene-request'
import { TOKEN_KEY, CUSTOMER_KEY } from './config'

export const POST_LOGIN_REDIRECT_KEY = 'postLoginRedirect'
export const OPEN_AUTH_MODAL_KEY = 'openAuthModal'

export function isLoggedIn() {
  return !!uni.getStorageSync(TOKEN_KEY)
}

export function goMineLogin(redirectUrl = '') {
  uni.setStorageSync(OPEN_AUTH_MODAL_KEY, '1')
  if (redirectUrl) {
    uni.setStorageSync(POST_LOGIN_REDIRECT_KEY, String(redirectUrl))
  }
  uni.switchTab({ url: '/pages/mine/index' })
}

export function requireLogin({
  redirectUrl = '',
  title = '请先登录',
  content = '下单前需要先登录账户，登录后将自动回到当前页面。',
  showModal = true,
} = {}) {
  if (isLoggedIn()) return true
  if (!showModal) {
    goMineLogin(redirectUrl)
    return false
  }
  uni.showModal({
    title,
    content,
    confirmText: '去登录',
    cancelText: '暂不',
    success: (r) => {
      if (r && r.confirm) goMineLogin(redirectUrl)
    },
  })
  return false
}

export function wxLoginCode() {
  return new Promise((resolve, reject) => {
    if (typeof uni === 'undefined' || typeof uni.login !== 'function') {
      reject(new Error('当前环境不支持微信登录'))
      return
    }
    uni.login({
      provider: 'weixin',
      success: (res) => {
        if (res && res.code) {
          resolve(res.code)
          return
        }
        reject(new Error((res && res.errMsg) || '未能获取微信登录凭证，请重试'))
      },
      fail: (err) => {
        reject(new Error((err && err.errMsg) || '微信登录调用失败，请重试'))
      },
    })
  })
}

export async function performWechatLogin({ phoneCode = '', nickname = '' } = {}) {
  const code = await wxLoginCode()
  const payload = { code }
  if (phoneCode) payload.phone_code = phoneCode
  if (nickname) payload.nickname = nickname

  const res = await authApi.wechatLogin(payload)
  const data = (res && res.data) || {}
  if (!data.token) {
    throw new Error((res && res.message) || '微信登录失败：未获取到会话凭证')
  }

  uni.setStorageSync(TOKEN_KEY, data.token)
  uni.setStorageSync(CUSTOMER_KEY, data.customer || {})
  claimGuestSceneRequests().catch(() => {})

  return {
    token: data.token,
    customer: data.customer || {},
    isNewUser: !!data.is_new_user,
  }
}
