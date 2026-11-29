<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * 机型库种子(v3.4 步骤 5)—— 数据来源 docs/device-model-seed.md。
 *
 * 口径(2026-11-27 起)：只保留当前主流、仍在售的机型；非主流/被新一代替代的老款从库中删除。
 *   2025 年前发布的机型只保留市场需求量大的（宇树 G1、Go2、众擎 PM01），B2 等项目制小众机型已下线。
 *   可交付(active)：宇树 G1/Go2/R1/H2、智元 A3-Ultra/X2、众擎 PM01/T800、优必选 Walker S2
 *   仅展示(display_only)：傅利叶 GR-3
 *
 * ⚠ compute_platform / firmware_versions 大量"未知"(厂商不公开)→ 留 null;
 *   兼容性校验逻辑必须能处理 null(见 CompatibilityService)。
 * ⚠ 幂等:按 model_code 存在则更新,不重复插入。
 */
class DeviceModelSeeder extends Seeder
{
    public function run(): void
    {
        // 2026-11-28 机型库补充：新增 2026 新品与高需求机型（As2 / U1 / Bumi / K1 / ET1），合计 15 款。
        // 已下线并从库中删除：agibot_a2、unitree_h1、unitree_b2、leju_kuavo4pro、
        // deeprobotics_x30、bd_spot、onex_neo、tesla_optimus、figure_02。
        // 回滚参考：backups/model-catalog-backup-20261127-210139.json。
        $rows = [
            ['unitree', 'unitree_g1', '宇树 G1', 'unitree', 23, 'ARM(Orin,EDU)', ['agent', 'manual'], null, 'active', 10],
            ['unitree', 'unitree_go2', '宇树 Go2', 'unitree', 12, 'ARM(Orin,EDU)', ['agent', 'manual'], null, 'active', 11],
            ['unitree', 'unitree_r1', '宇树 R1', 'unitree', null, 'vendor-confirmation-required', ['agent', 'manual'], null, 'active', 11],
            ['unitree', 'unitree_h2', '宇树 H2', 'unitree', 31, 'x86(i5+i7)/ARM(Thor)', ['manual'], null, 'active', 13],
            ['agibot', 'agibot_a3_ultra', '智元 远征A3-Ultra', 'agibot', 40, 'ARM(Orin)+x86', ['agent', 'manual'], null, 'active', 21],
            ['agibot', 'agibot_x2', '智元 灵犀X2', 'agibot', 30, 'ARM(RK3588/Orin NX)', ['manual'], null, 'active', 22],
            ['engineai', 'engineai_pm01', '众擎 PM01', 'engineai', 24, 'ARM(Orin NX)+x86(N97)', ['agent', 'manual'], null, 'active', 30],
            ['engineai', 'engineai_t800', '众擎 T800', 'engineai', null, 'ARM(AGX Orin)+x86', ['manual'], null, 'active', 31],
            ['fourier', 'fourier_gr3', '傅利叶 GR-3', null, 55, 'x86(Ryzen7)', ['manual'], null, 'display_only', 41],
            ['ubtech', 'ubtech_walker_s2', '优必选 Walker S2', null, 42, 'x86+ARM(Orin)', ['manual'], null, 'active', 42],
            ['unitree', 'unitree_as2', '宇树 As2', 'unitree', 12, 'ARM(厂商定制)', ['manual'], null, 'active', 12],
            ['ubtech', 'ubtech_u1', '优必选 U1', 'ubtech', 88, 'ARM(厂商定制)', ['manual'], null, 'active', 43],
            ['noetix', 'noetix_bumi', '松延动力 小布米 Bumi', 'noetix', 21, 'ARM(厂商定制)', ['manual'], null, 'active', 50],
            ['booster', 'booster_k1', '加速进化 Booster K1', 'booster', 22, 'ARM(Jetson Orin NX 117TOPS)', ['manual'], null, 'active', 51],
            ['galbot', 'galbot_et1', '银河星仔 Galbot ET1', 'galbot', 48, 'ARM(RK3588 + RDK X5)', ['manual'], null, 'active', 52],
        ];

        $now = now();

        foreach ($rows as $r) {
            [$brand, $code, $name, $vendor, $dof, $compute, $channels, $fw, $status, $sort] = $r;

            DB::table('device_model')->updateOrInsert(
                ['model_code' => $code],
                [
                    'brand'              => $brand,
                    'model_name'         => $name,
                    'vendor_code'        => $vendor,
                    'degrees_of_freedom' => $dof,
                    'compute_platform'   => $compute,
                    'comm_channels'      => json_encode($channels),
                    'firmware_versions'  => $fw ? json_encode($fw) : null,
                    'status'             => $status,
                    'sort_order'         => $sort,
                    'updated_at'         => $now,
                    'created_at'         => $now,
                ]
            );
        }
    }
}
