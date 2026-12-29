/**
 * 召唤机甲前端功能总开关（无损封印 / 一键恢复）
 *
 * 原则：
 * - 不删除任何页面、组件或业务代码，仅控制入口显隐与转化流向；
 * - 任一模块需要恢复上线时，只需将对应开关改为 true（并同步打开后端 .env 对应开关）即可一键还原。
 */
const localSkillPurchase = import.meta.env?.VITE_LOCAL_SKILL_CHECKOUT === 'true'
	&& /^http:\/\/(?:127\.0\.0\.1|localhost)(?::\d+)?\/?$/.test(import.meta.env?.VITE_API_BASE_URL || '')

export const FEATURES = {
	// ======================== 当前保持开启（主营变现闭环） ========================
	// 供给端合作机主「商家后台 /merchant」入口（带 strict_membership 权限锁，普通买家不可进入）
	enableMerchantPortal: true,
	// 「我的收藏」（配合后端 ECOSYSTEM_FAVORITES_ENABLED=true）
	enableFavorites: true,
	// 租售与配件维保售后（保留租售售后，关闭技能买断售后）
	enableOrderAfterSales: true,
	// 发票与企业抬头簿（B端开票登记刚需）
	enableInvoices: true,

	// ======================== 当前无损封印（待资质/真机验证就绪后改 true 恢复） ========================
	// 1. 个人中心硬件驾驶舱（我的设备 / 我的技能 / 下发记录）
	enableDeviceCockpit: false,
	// 2. 物理安全事故上报入口（pages/mine/incidents）
	enableIncidents: false,
	// 3. 技能市场「兼容自检 / 20分钟试用 / 直接买断」（false 时改为引导提交技能定制/部署需求）
	enableSkillBuyAndTrial: false,
	get enableSkillPurchase() { return this.enableSkillBuyAndTrial || localSkillPurchase },
	// 4. 售后页「买断技能售后」页签
	enableSkillAfterSales: false,
	// 5. 生态中心「配件皮肤」页签（保持开启）
	enableAccessoryTab: true,
	// 6. 业务工作台里的「技能开发者后台 /dev」与扩展工作台卡片
	enableDevPortal: false,
	// 7. 个人中心「我的赛事」报名入口（赛事当前仅做公开只读展示）
	enableMyRegistrations: false,
	// 8. 严禁线上启用「模拟免付回调 mock_paid=1」（false 时未接通微信商户号将提示对公/联系客服付款）
	enableMockPay: false,
	// 9. G4 赛事/资讯搜索与内容收藏开关（与后端 ECOSYSTEM_SEARCH_ENABLED / ECOSYSTEM_FAVORITES_ENABLED 对齐）
	enableEcosystemSearch: false,
	enableEcosystemFavorites: false,
}

export default FEATURES
