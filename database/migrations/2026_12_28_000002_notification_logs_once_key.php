<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** A message to everyone, once for each address: the database takes its key only once (Jobs\SendToEveryoneJob). */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('notification_logs', 'once_key')) {
            Schema::table('notification_logs', fn (Blueprint $table) => $table->string('once_key', 64)->nullable());
        }
        if (! Schema::hasIndex('notification_logs', ['once_key'], 'unique')) {
            Schema::table('notification_logs', fn (Blueprint $table) => $table->unique('once_key'));
        }
    }

    public function down(): void
    {
        if (Schema::hasIndex('notification_logs', ['once_key'], 'unique')) {
            Schema::table('notification_logs', fn (Blueprint $table) => $table->dropUnique(['once_key']));
        }
        if (Schema::hasColumn('notification_logs', 'once_key')) {
            Schema::table('notification_logs', fn (Blueprint $table) => $table->dropColumn('once_key'));
        }
    }
};
