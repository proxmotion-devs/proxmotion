<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Snapshots of who did what to which record (docs/adr/0067 §5.1), so an
 * entry stays readable after the user, role, token or server changes or is
 * deleted. Placement ids carry no foreign keys: they survive deletions.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('audit_logs', function (Blueprint $table) {
            $table->string('actor_uuid', 36)->nullable()->index();
            $table->string('actor_name', 191)->nullable();
            $table->string('actor_email', 191)->nullable();
            $table->string('actor_role', 191)->nullable();
            $table->string('source', 16)->nullable()->index();
            $table->string('user_agent', 255)->nullable();
            $table->string('result', 16)->nullable()->index();
            $table->string('result_message', 255)->nullable();
            $table->string('subject_uuid', 36)->nullable()->index();
            $table->string('subject_label', 255)->nullable();
            $table->unsignedInteger('subject_vmid')->nullable()->index();
            $table->json('subject_addresses')->nullable();
            $table->unsignedBigInteger('location_id')->nullable()->index();
            $table->unsignedBigInteger('cluster_id')->nullable()->index();
            $table->unsignedBigInteger('node_id')->nullable()->index();
            $table->unsignedBigInteger('task_id')->nullable()->index();
            $table->unsignedBigInteger('billing_system_id')->nullable()->index();
        });

        $this->backfill();
    }

    public function down(): void
    {
        Schema::table('audit_logs', function (Blueprint $table) {
            foreach (['actor_uuid', 'source', 'result', 'subject_uuid', 'subject_vmid', 'location_id', 'cluster_id', 'node_id', 'task_id', 'billing_system_id'] as $column) {
                $table->dropIndex([$column]);
            }
        });

        Schema::table('audit_logs', function (Blueprint $table) {
            $table->dropColumn([
                'actor_uuid', 'actor_name', 'actor_email', 'actor_role', 'source', 'user_agent', 'result',
                'result_message', 'subject_uuid', 'subject_label', 'subject_vmid', 'subject_addresses',
                'location_id', 'cluster_id', 'node_id', 'task_id', 'billing_system_id',
            ]);
        });
    }

    /**
     * Only from reliable data (§5.4): the actor where the user still exists,
     * the subject's uuid and label where the subject still exists. Anything
     * else stays null and is shown as unknown.
     */
    private function backfill(): void
    {
        DB::table('users')->select(['id', 'uuid', 'name', 'email'])->orderBy('id')->chunkById(500, function ($users): void {
            foreach ($users as $user) {
                DB::table('audit_logs')->where('user_id', $user->id)->update([
                    'actor_uuid' => $user->uuid,
                    'actor_name' => $user->name,
                    'actor_email' => $user->email,
                ]);
            }
        });

        DB::table('api_tokens')->select(['id', 'uuid', 'name', 'billing_system_id'])->orderBy('id')->chunkById(500, function ($tokens): void {
            foreach ($tokens as $token) {
                DB::table('audit_logs')->where('api_token_id', $token->id)->update([
                    'actor_uuid' => $token->uuid,
                    'actor_name' => $token->name,
                    'billing_system_id' => $token->billing_system_id,
                ]);
            }
        });

        $subjects = [
            'App\\Models\\Server' => ['servers', 'hostname'],
            'App\\Models\\Node' => ['nodes', 'name'],
            'App\\Models\\Cluster' => ['clusters', 'name'],
            'App\\Models\\Location' => ['locations', 'name'],
            'App\\Models\\User' => ['users', 'name'],
            'App\\Models\\Package' => ['packages', 'name'],
            'App\\Models\\IpPool' => ['ip_pools', 'name'],
            'App\\Models\\BillingSystem' => ['billing_systems', 'name'],
            'App\\Models\\OsTemplate' => ['os_templates', 'name'],
        ];

        foreach ($subjects as $type => [$table, $label]) {
            DB::table($table)->select(['id', 'uuid', $label])->orderBy('id')->chunkById(500, function ($rows) use ($type, $label): void {
                foreach ($rows as $row) {
                    DB::table('audit_logs')->where('subject_type', $type)->where('subject_id', $row->id)->update([
                        'subject_uuid' => $row->uuid,
                        'subject_label' => $row->{$label},
                    ]);
                }
            });
        }
    }
};
