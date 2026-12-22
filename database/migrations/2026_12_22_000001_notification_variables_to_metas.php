<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Iquesters\Foundation\Database\SchemaHardening;
use Iquesters\Foundation\Support\Author;

/**
 * No JSON in notification_logs (team rule): a message's variables (name => value, as its
 * template filled them in, secrets hidden) → notification_log_metas, one row a variable; each
 * kind of message has other variables. Every message is converted; down() puts the JSON back.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('notification_log_metas')) {
            Schema::create('notification_log_metas', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('ref_parent');
                $table->string('meta_key', 191);
                $table->text('meta_value')->nullable();
                $table->string('status', 16)->default('active');
                $table->unsignedBigInteger('created_by')->nullable();
                $table->unsignedBigInteger('updated_by')->nullable();
                $table->timestamps();

                $table->unique(['ref_parent', 'meta_key']);
                $table->foreign('ref_parent')->references('id')->on('notification_logs')->cascadeOnDelete();
            });
        }
        if (! Schema::hasColumn('notification_logs', 'variables')) {
            return;
        }
        DB::table('notification_logs')->whereNotNull('variables')->orderBy('id')->chunkById(500, function ($logs) {
            foreach ($logs as $log) {
                $this->convert($log);
            }
        });
        Schema::table('notification_logs', fn (Blueprint $table) => $table->dropColumn('variables'));
    }

    public function convert(object $log): void
    {
        $variables = json_decode((string) $log->variables, true);
        $now = now();
        $rows = [];
        foreach (Arr::dot(is_array($variables) ? $variables : []) as $key => $value) {
            if ($value !== null && $value !== [] && ! is_object($value)) {
                $rows[] = ['ref_parent' => $log->id, 'meta_key' => mb_substr((string) $key, 0, 191), 'meta_value' => is_bool($value) ? ($value ? '1' : '0') : (string) $value,
                    'status' => 'active', 'created_at' => $now, 'updated_at' => $now, ...Author::system()];
            }
        }
        // Again after a stop halfway: its variables once.
        DB::table('notification_log_metas')->where('ref_parent', $log->id)->delete();
        if ($rows) {
            DB::table('notification_log_metas')->insert($rows);
        }
    }

    /** Can run again after it stopped halfway: the new columns and tables go only when the JSON is complete. */
    public function down(): void
    {
        if (! Schema::hasTable('notification_log_metas')) {
            return;
        }
        SchemaHardening::addColumns('notification_logs', fn (Blueprint $table) => $table->json('variables')->nullable()->after('ref_id'));
        foreach (DB::table('notification_log_metas')->where('status', 'active')->orderBy('ref_parent')->get()->groupBy('ref_parent') as $id => $rows) {
            DB::table('notification_logs')->where('id', $id)->update(['variables' => json_encode(Arr::undot($rows->pluck('meta_value', 'meta_key')->all()), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)]);
        }
        Schema::dropIfExists('notification_log_metas');
    }
};
