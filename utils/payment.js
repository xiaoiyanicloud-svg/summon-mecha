/**
 * 统一订单支付辅助工具（微信支付 APIv3 JSAPI + 对公转账降级）。
 *
 * 诚实原则：
 * - 当后端返回 params.mock 且 features.enableMockPay === false 时，绝不伪造支付成功，
 *   直接返回 { status: 'offline' } 引导用户进行对公转账与凭证登记。
 * - 真实微信支付仅在后端返回完整 APIv3 JSAPI 签名参数（package + paySign）时发起 uni.requestPayment。
 */
import { paymentApi } from './api'
import { wxLoginCode } from './auth'
import FEATURES from './features'

export async function initiateOrderPayment(orderId, {
  features = FEATURES,
  customer = null,
  autoAttachWxCode = true,
} = {}) {
  const body = {}
  // #ifdef MP-WEIXIN
  if (autoAttachWxCode && !(customer && customer.wechat_bound)) {
    const code = await wxLoginCode().catch(() => '')
    if (code) body.code = code
  }
  // #endif

  const res = await paymentApi.create(orderId, body)
  const data = (res && res.data) || {}
  const params = data.params || {}
  const outTradeNo = data.out_trade_no || ''
  const amount = data.amount != null ? data.amount : (params.amount != null ? params.amount : null)

  if (params.mock) {
    if (!features || !features.enableMockPay) {
      return { status: 'offline', outTradeNo, amount, data }
    }
    return { status: 'mock_ready', outTradeNo, amount, data }
  }

  if (params.package && params.paySign) {
    return new Promise((resolve) => {
      if (typeof uni === 'undefined' || typeof uni.requestPayment !== 'function') {
        resolve({ status: 'failed', errMsg: '当前终端不支持调起微信支付，请使用对公转账', outTradeNo, data })
        return
      }
      uni.requestPayment({
        provider: 'wxpay',
        timeStamp: String(params.timeStamp || ''),
        nonceStr: String(params.nonceStr || ''),
        package: String(params.package),
        signType: String(params.signType || 'RSA'),
        paySign: String(params.paySign),
        success: () => resolve({ status: 'paid', outTradeNo, data }),
        fail: (err) => {
          const errMsg = String((err && err.errMsg) || '')
          if (/cancel/i.test(errMsg)) {
            resolve({ status: 'cancelled', errMsg: '已取消支付', outTradeNo, data })
          } else {
            resolve({ status: 'failed', errMsg: errMsg || '支付未完成，请重试', outTradeNo, data })
          }
        },
      })
    })
  }

  return { status: 'created', outTradeNo, amount, data }
}

export function hasConfiguredCorporateAccount(account) {
  return Boolean(
    account
    && String(account.account_no || '').trim()
    && String(account.account_name || '').trim()
  )
}
