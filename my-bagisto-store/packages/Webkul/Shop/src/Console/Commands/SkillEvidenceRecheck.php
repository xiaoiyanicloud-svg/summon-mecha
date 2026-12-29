<?php

namespace Webkul\Shop\Console\Commands;

use Illuminate\Console\Command;
use Webkul\Shop\Models\SkillCompatibilityEvidence as Evidence;

class SkillEvidenceRecheck extends Command
{
    protected $signature = 'skills:evidence-recheck';
    protected $description = '只读列出缺少来源、设备或有效复核的安装匹配记录（JSON Lines）';

    public function handle(): int
    {
        $count = 0;
        foreach (Evidence::where('source', 'device')->where('evidence_type', 'install')
            ->where('result', 'match')->lazyById(200) as $e) {
            $reasons = [];
            if (! $e->device_did) {
                $reasons[] = 'missing_did';
            }
            if (! in_array($e->test_context['origin'] ?? null, ['developer', 'internal'], true) || ! $e->verified_by) {
                $reasons[] = 'unknown_origin';
            }
            if (! $e->independent_review) {
                $reasons[] = 'not_reviewed';
            } elseif (($e->independent_review['expires_at'] ?? 0) <= now()->timestamp) {
                $reasons[] = 'expired_review';
            }
            if ($reasons) {
                $count++;
                $this->line(json_encode(['id' => $e->id, 'version_id' => $e->skill_version_id, 'reasons' => $reasons], JSON_THROW_ON_ERROR));
            }
        }
        $this->line(json_encode(['recheck_count' => $count], JSON_THROW_ON_ERROR));

        return self::SUCCESS;
    }
}
