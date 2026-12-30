<?php

declare(strict_types=1);

namespace Webkul\Shop\Services\Pc\Projects;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Webkul\Shop\Services\Catalog\MasterPayload as Shape;
use Webkul\Shop\Services\Market\PartnerRules;
use Webkul\Shop\Services\Pc\PrivateProof;
use Webkul\Shop\Services\Region\RegionalFailure as Guard;
use Webkul\Shop\Services\Region\RegionalModules;
use Webkul\Shop\Services\Region\RegionalResources;
use Webkul\Shop\Services\Scenes\SceneCommercialService;

final class ProjectEvidence
{
    /** 区域进程只打开本区持有的原件。扫描件通过索引复用，不另存一份失去撤销关联的副本。 */
    public static function path(object $row): string
    {
        Guard::check(Shape::uuid($row->storage_key), 404, 'NOT_FOUND');
        $name = 'scene-'.$row->storage_key;
        if (RegionalModules::installed('pc.project_actions')) {
            $binding = DB::table('pc_project_proofs')->where('attachment_id', $row->id)->first();
            if ($binding) {
                $entry = DB::table('project_market_terms as t')->join('scene_projects as p', 'p.id', '=', 't.project_id')
                    ->where(['t.market_id' => $binding->market_id, 'p.id' => $binding->project_id, 'p.request_id' => $row->request_id])
                    ->first(['t.ref']);
                $doc = DB::table('pc_private_attachments')->where(['id' => $binding->upload_id, 'market_id' => $binding->market_id,
                    'purpose' => $binding->purpose, 'owner_type' => 'project', 'owner_ref' => $entry?->ref,
                    'scan_state' => 'clean', 'digest' => $binding->digest])->whereNull('revoked_at')
                    ->where('expires_at', '>', now('UTC'))->sharedLock()->first();
                Guard::check($entry && $doc && $doc->digest === $row->sha256 && $doc->bytes === $row->size
                    && preg_match('/^proof-[0-9a-f]{64}$/D', $doc->object_key), 409, 'EVIDENCE_INVALID');
                $name = $doc->object_key;
            }
        }
        $path = app(RegionalResources::class)->path('files').DIRECTORY_SEPARATOR.$name;
        Guard::check(! is_link($path) && realpath($path) === $path && is_file($path)
            && hash_equals($row->sha256, hash_file('sha256', $path)), 409, 'EVIDENCE_INVALID');
        return $path;
    }

    public static function attach(Request $request, object $m, object $p, string $ref, string $purpose, mixed $refs): array
    {
        Shape::valid(is_array($refs) && array_is_list($refs) && count($refs) <= 8);
        $ids = [];
        foreach ($refs as $proof) {
            Shape::valid(Shape::uuid($proof) && ! isset($ids[$proof]));
            PrivateProof::checked($request, $proof, $purpose, $ref);
            $file = DB::table('pc_private_attachments')->where(['market_id' => $m->id, 'ref' => $proof, 'owner_ref' => $ref,
                'purpose' => $purpose, 'scan_state' => 'clean'])->whereNull('revoked_at')->where('expires_at', '>', now('UTC'))
                ->lockForUpdate()->sole();
            Guard::check(! DB::table('pc_project_proofs')->where('upload_id', $file->id)->lockForUpdate()->first(),
                409, 'EVIDENCE_USED');
            $now = now('UTC');
            $id = DB::table('scene_attachments')->insertGetId(['request_id' => $p->request_id, 'storage_key' => (string) Str::uuid(),
                'sha256' => $file->digest, 'size' => $file->bytes, 'mime' => $file->media_type, 'state' => 'clean',
                'expires_at' => $file->expires_at, 'created_at' => $now, 'updated_at' => $now]);
            DB::table('pc_project_proofs')->insert(['project_id' => $p->id, 'market_id' => $m->id,
                'attachment_id' => $id, 'upload_id' => $file->id, 'purpose' => $purpose, 'digest' => $file->digest, 'created_at' => $now]);
            self::path(DB::table('scene_attachments')->where('id', $id)->sole());
            $ids[$proof] = $id;
        }
        return array_values($ids);
    }

    public static function approved(object $m, object $p, object $terms, string $kind, string $ref): array
    {
        $entry = json_decode((string) getenv('PC_PROJECT_REPORTS', true), true, 16)[$m->code][$ref] ?? null;
        Guard::check(is_array($entry) && ($entry['project_ref'] ?? null) === $terms->ref
            && ($entry['region'] ?? null) === $m->runtime_region && ($entry['kind'] ?? null) === $kind
            && ($entry['currency'] ?? null) === $terms->currency && ($entry['exponent'] ?? null) === $terms->exponent
            && ($entry['terms_hash'] ?? '') === $terms->terms_hash && is_int($entry['attachment_id'] ?? null)
            && is_array($entry['data'] ?? null) && PartnerRules::date($entry['valid_until'] ?? null) > PartnerRules::now(),
            409, 'EVIDENCE_INVALID');
        Guard::check(! DB::table('pc_project_proofs')->where('attachment_id', $entry['attachment_id'])->exists(),
            409, 'EVIDENCE_INVALID');
        $proof = app(SceneCommercialService::class)->evidence($p->request_id, [$entry['attachment_id']]);
        Guard::check(($entry['sha256'] ?? null) === $proof[0]['sha256'], 409, 'EVIDENCE_INVALID');
        return $entry;
    }
}
