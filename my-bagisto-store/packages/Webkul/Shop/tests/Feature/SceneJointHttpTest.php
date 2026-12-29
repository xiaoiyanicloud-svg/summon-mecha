<?php

namespace Webkul\Shop\Tests\Feature;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;
use Webkul\User\Models\Admin;

class SceneJointHttpTest extends TestCase
{
    public function test_admin_returns_only_selected_equipment_and_reviews_the_same_project(): void
    {
        $this->assertSame('summon_mecha_step10_test', DB::connection()->getDatabaseName());
        config(['scenes.requests_enabled' => true, 'scenes.project_actions_enabled' => true]);
        $tag = (string) Str::uuid();
        $token = bin2hex(random_bytes(32));
        DB::table('scene_guest_capabilities')->insert(['token_hash' => hash('sha256', $token), 'expires_at' => now('UTC')->addDay(), 'created_at' => now('UTC')]);
        $owner = new \Webkul\Shop\Services\Scenes\ScenePrincipal(null, hash('sha256', $token));
        $r = app(\Webkul\Shop\Services\Scenes\SceneRequestService::class)->create($owner, 'p1-'.bin2hex(random_bytes(12)), [
            'source' => 'ai', 'category' => 'enterprise', 'original_text' => '测试展会', 'facts' => ['city' => '上海'],
            'contact' => ['name' => '隔离测试', 'phone' => '13800000000'], 'consent_version' => 'scene-contact-v1',
        ]);
        $id = $r['id'];
        // 路由测试仅布置签收后的起点。完整报价、转单与履约由 --joint 使用业务服务创建。
        $hash = hash('sha256', $tag);
        $assessment = DB::table('scene_assessments')->insertGetId(['request_id' => $id, 'request_revision_no' => 1,
            'input_hash' => $hash, 'state' => 'feasible', 'checks' => '[]', 'candidate_snapshot' => '[]', 'created_by' => 1, 'created_at' => now()]);
        $quote = DB::table('scene_quotes')->insertGetId(['quote_no' => $tag, 'request_id' => $id, 'request_revision_no' => 1,
            'assessment_id' => $assessment, 'state' => 'accepted', 'version' => 1, 'currency' => 'CNY', 'subtotal_minor' => 100,
            'discount_minor' => 0, 'tax_minor' => 0, 'total_minor' => 100, 'deposit_minor' => 50, 'terms_snapshot' => '{}',
            'terms_hash' => $hash, 'content_hash' => $hash, 'schedule' => '{}', 'expires_at' => now()->addDay(), 'created_by' => 1]);
        $pid = DB::table('scene_projects')->insertGetId(['project_no' => $tag, 'request_id' => $id, 'quote_id' => $quote,
            'state' => 'accepted', 'snapshot' => '{}', 'created_at' => now(), 'updated_at' => now()]);
        $proof = DB::table('scene_attachments')->insertGetId(['request_id' => $id, 'storage_key' => $tag, 'sha256' => $hash, 'mime' => 'application/pdf',
            'size' => 128, 'state' => 'clean', 'expires_at' => now()->addDay(), 'created_at' => now(), 'updated_at' => now()]);
        foreach (['QA-A','QA-B'] as $sn) {
            $asset = DB::table('scene_resources')->insertGetId(['resource_no' => $sn, 'kind' => 'robot', 'external_reference' => $tag,
                'city' => '上海', 'timezone' => 'Asia/Shanghai', 'state' => 'ready']);
            $ids[] = $asset;
            DB::table('scene_reservations')->insert(['resource_id' => $asset, 'quote_id' => $quote, 'hold_group' => $tag, 'state' => 'confirmed',
                'service_starts_at' => now('UTC')->subDay(), 'service_ends_at' => now('UTC')->addHour(),
                'occupies_from' => now('UTC')->subDay(), 'occupies_until' => now('UTC')->addHours(2), 'hold_expires_at' => now('UTC')->addMinutes(10)]);
        }
        $this->actingAs(Admin::where('status', 1)->firstOrFail(), 'admin');
        $this->get(route('admin.catalog.scene-workflow.index'))->assertOk()->assertSee('按需求去重');
        $show = route('admin.catalog.scene-workflow.show', $id);
        $this->get($show)->assertOk()->assertSee('本次返库设备')->assertSee('其中退押金额')->assertSee('暂缓结算')->assertSee("QA-A #$ids[0]")->assertSee("QA-B #$ids[1]");
        $url = route('admin.catalog.scene-workflow.return', $pid);
        $data = ['occurred_at' => now('UTC')->toIso8601String(), 'parts_checked' => '1', 'appearance_checked' => '1',
            'damage_dispute' => '0', 'evidence_ids' => [$proof]];
        $this->postJson($url, ['row_version' => 1] + $data)->assertStatus(409);
        $this->postJson($url, ['row_version' => 1, 'resource_ids' => [(string) $ids[0]]] + $data)->assertOk()->assertJsonPath('data.returned', false);
        $this->get($show)->assertOk()->assertDontSee("QA-A #$ids[0]")->assertSee("QA-B #$ids[1]");
        $this->postJson($url, ['row_version' => 2, 'resource_ids' => [$ids[0]]] + $data)->assertStatus(409);
        $this->postJson($url, ['row_version' => 2, 'resource_ids' => [$ids[1]], 'damage_dispute' => 1] + $data)->assertOk()->assertJsonPath('data.returned', true);
        $this->assertDatabaseHas('scene_resources', ['id' => $ids[0], 'state' => 'ready']);
        $this->assertDatabaseHas('scene_resources', ['id' => $ids[1], 'state' => 'maintenance']);
        $cash = route('admin.catalog.scene-workflow.commercial', $pid);
        $record = ['kind' => 'payment_receipt', 'amount_minor' => 150, 'reference' => $tag, 'evidence_ids' => [$proof]];
        $receipt = $this->postJson($cash, ['row_version' => 3] + $record)->assertOk()->json('data.id');
        $this->postJson($cash, ['row_version' => 4, 'reference' => strtoupper($tag)] + $record)->assertStatus(409);
        $this->postJson(route('admin.catalog.scene-workflow.commercial-review', [$pid, $receipt]), ['row_version' => 4])->assertStatus(409);
        $this->assertDatabaseHas('scene_commercial_records', ['id' => $receipt, 'reviewed_at' => null]);
    }
}
