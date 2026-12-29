<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Webkul\Shop\Services\Region\Deployment;
use Webkul\Shop\Services\Region\RegionRuntime;

return new class extends Migration
{
    public function up(): void
    {
        Deployment::require(app(RegionRuntime::class)->role === 'deploy');
        $owner = DB::selectOne('SELECT CURRENT_USER() AS account')->account;
        Deployment::require((bool) preg_match('/^[A-Za-z0-9_-]+@[A-Za-z0-9.-]+$/D', $owner));
        Schema::create('region_identity', static function (Blueprint $table) {
            $table->unsignedInteger('id')->primary();
            $table->enum('region', ['CN', 'INTL']);
            $table->uuid('instance_tag');
            $table->string('environment', 64);
            $table->string('schema_rev', 64);
            $table->dateTime('verified_at', 6)->nullable();
        });
        // 国内旧程序可能仍有本库广泛的写权。触发器限定实际登录者，不使用触发器的 DEFINER 身份。
        $login = DB::connection()->getPdo()->quote($owner);
        foreach (['INSERT', 'UPDATE', 'DELETE'] as $event) {
            $guard = $event === 'DELETE' ? 'TRUE' : "BINARY USER() <> BINARY $login OR NEW.id <> 1
                OR NEW.region NOT IN ('CN','INTL')";
            DB::unprepared("CREATE TRIGGER pc_identity_{$event} BEFORE {$event} ON region_identity
                FOR EACH ROW BEGIN IF {$guard} THEN
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='REGION_IDENTITY_PROTECTED';
                END IF; END");
        }

        Schema::create('business_markets', static function (Blueprint $table) {
            $table->id();
            $table->uuid('ref')->unique();
            $table->string('code', 32)->unique();
            $table->json('label_i18n');
            $table->char('country', 2);
            $table->unsignedInteger('channel_id');
            $table->foreign('channel_id')->references('id')->on('channels')->restrictOnDelete();
            $table->char('currency', 3);
            $table->unsignedInteger('exponent');
            $table->string('timezone', 64);
            $table->uuid('seller_org_ref')->nullable();
            $table->string('status', 32)->default('draft');
            $table->unsignedBigInteger('policy_rev')->default(1);
            $table->unsignedBigInteger('row_version')->default(1);
            $table->timestamps(6);
            $table->index(['status', 'country']);
        });

        Schema::create('service_areas', static function (Blueprint $table) {
            $table->id();
            $table->uuid('ref')->unique();
            $table->foreignId('market_id')->constrained('business_markets')->restrictOnDelete();
            $table->string('area_code', 80);
            $table->string('subdivision', 80)->nullable();
            $table->string('city_code', 80)->nullable();
            $table->json('label_i18n');
            $table->string('timezone', 64);
            $table->enum('mode', ['onsite', 'remote', 'shipping']);
            $table->dateTime('valid_from', 6);
            $table->dateTime('valid_to', 6)->nullable();
            $table->string('status', 32)->default('draft');
            $table->unsignedBigInteger('row_version')->default(1);
            $table->timestamps(6);
            $table->unique(['market_id', 'area_code', 'mode']);
            $table->index(['market_id', 'status', 'city_code']);
        });

        Schema::create('market_features', static function (Blueprint $table) {
            $table->id();
            $table->foreignId('market_id')->constrained('business_markets')->restrictOnDelete();
            $table->string('area_key', 80);
            $table->string('entry', 32);
            $table->string('flow', 32);
            $table->string('feature', 96);
            $table->json('value');
            $table->boolean('enabled')->default(false);
            $table->dateTime('effective_at', 6);
            $table->dateTime('expires_at', 6)->nullable();
            $table->unsignedInteger('changed_by');
            $table->foreign('changed_by')->references('id')->on('admins')->restrictOnDelete();
            $table->unsignedBigInteger('row_version')->default(1);
            $table->timestamps(6);
            $table->unique(['market_id', 'area_key', 'entry', 'flow', 'feature'], 'pc_market_feature_scope');
        });
    }

    public function down(): void
    {
        throw new LogicException('保留区域归属和经营数据。请摘除新增入口并退回兼容程序。');
    }
};
