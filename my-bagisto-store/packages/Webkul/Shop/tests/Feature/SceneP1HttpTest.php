<?php

namespace Webkul\Shop\Tests\Feature;

use Illuminate\Support\Facades\DB;
use Tests\TestCase;
use Webkul\User\Models\Admin;

class SceneP1HttpTest extends TestCase
{
    public function test_guest_confirmed_revision_admin_assignment_and_visible_next_step(): void
    {
        $this->assertSame('summon_mecha_step10_test', DB::connection()->getDatabaseName());
        config(['scenes.requests_enabled' => true, 'scenes.quotes_enabled' => false]);
        $text = "上海展会两天，预算八千\n第二天改成两台";
        $draft = $this->postJson('/api/scene-workflow/ai-draft', ['original_text' => $text, 'suggestions' => ['category' => 'enterprise']])
            ->assertOk()->assertJsonPath('data.facts', [])->json('data');
        $suggestions = array_filter(array_column($draft['suggested_fields'], 'value', 'key'), fn ($v) => $v !== null);
        $this->assertSame(8000, $suggestions['budget_yuan']);
        $this->assertSame('第2天2台', $suggestions['daily_quantities']);
        $token = $this->postJson('/api/scene-workflow/access')->assertOk()->json('token');
        $headers = ['X-Scene-Access' => $token, 'Idempotency-Key' => 'p1-'.bin2hex(random_bytes(12))];
        $facts = ['city' => '上海', 'daily_quantities' => '第2天2台'];
        $payload = ['source' => 'ai', 'category' => 'enterprise', 'original_text' => $text, 'facts' => $facts,
            'ai_snapshot' => ['version' => $draft['version'], 'original_text' => $text, 'suggestions' => $suggestions,
                'confirmed_keys' => array_keys($facts), 'rejected_keys' => ['budget_yuan']],
            'contact' => ['name' => '隔离测试', 'phone' => '13800000000'], 'consent_version' => 'scene-contact-v1'];
        $id = $this->postJson('/api/scene-requests', $payload, $headers)->assertCreated()->json('data.id');
        $this->postJson('/api/scene-requests', $payload, $headers)->assertCreated()->assertJsonPath('data.id', $id);
        $this->getJson("/api/scene-requests/$id", $headers)->assertOk()->assertJsonPath('data.assigned', false)
            ->assertJsonMissingPath('data.facts.budget_yuan')->assertJsonPath('data.service_clock.status', 'not_committed');
        $admin = Admin::where('status', 1)->firstOrFail();
        $this->actingAs($admin, 'admin');
        $action = fn ($action) => route('admin.catalog.scene-workflow.request', [$id, $action]);
        $this->postJson($action('assign'), ['row_version' => 1, 'assignee_id' => $admin->id])->assertSuccessful();
        $response = ['row_version' => 2, 'candidate' => 'P1隔离开发者', 'role' => 'developer', 'mode' => 'own', 'decision' => 'declined',
            'reason' => '固件版本不兼容', 'alternative' => '更换候选', 'cost_minor' => 876543];
        $this->postJson($action('supply'), ['alternative' => ''] + $response)->assertStatus(422);
        $this->postJson($action('supply'), $response)->assertSuccessful();
        $this->postJson($action('supply'), $response)->assertStatus(409);
        $this->getJson("/api/scene-requests/$id", $headers)->assertOk()->assertJsonPath('data.assigned', true)
            ->assertJsonPath('data.next_step', '候选方未能承接，负责人将核实替代方案。')->assertDontSee('876543');
        $this->assertDatabaseHas('scene_operation_todos', ['request_id' => $id, 'kind' => 'supply_follow_up', 'state' => 'open', 'assignee_id' => $admin->id]);
        $this->assertSame(1, DB::table('scene_activities')->where('request_id', $id)->where('kind', 'supply')->count());
        $this->assertSame(1, DB::table('business_outbox')->where('aggregate_id', $id)->where('event_type', 'scene.request.supply')->count());
    }

    public function test_admin_request_page_renders_the_current_response_form(): void
    {
        $this->assertSame('summon_mecha_step10_test', DB::connection()->getDatabaseName());
        config(['scenes.requests_enabled' => true]);
        $token = bin2hex(random_bytes(32));
        DB::table('scene_guest_capabilities')->insert(['token_hash' => hash('sha256', $token), 'expires_at' => now('UTC')->addDay(), 'created_at' => now('UTC')]);
        $owner = new \Webkul\Shop\Services\Scenes\ScenePrincipal(null, hash('sha256', $token));
        $r = app(\Webkul\Shop\Services\Scenes\SceneRequestService::class)->create($owner, 'p1-'.bin2hex(random_bytes(12)), [
            'source' => 'ai', 'category' => 'enterprise', 'original_text' => '测试展会', 'facts' => ['city' => '上海'],
            'contact' => ['name' => '隔离测试', 'phone' => '13800000000'], 'consent_version' => 'scene-contact-v1',
        ]);
        $this->actingAs(Admin::where('status', 1)->firstOrFail(), 'admin')
            ->get(route('admin.catalog.scene-workflow.show', $r['id']))->assertOk()->assertSee('本版承接')->assertSee('实机编号');
    }
}
