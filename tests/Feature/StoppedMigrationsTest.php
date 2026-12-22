<?php

namespace Iquesters\Notifications\Tests\Feature;

use Illuminate\Support\Facades\DB;
use Iquesters\Foundation\Testing\StopsMigrations;
use Iquesters\Notifications\Tests\TestCase;

/** The data conversions of 22 Dec run again after they stopped halfway: nothing lost, nothing twice. */
class StoppedMigrationsTest extends TestCase
{
    use StopsMigrations;

    public function test_message_variables(): void
    {
        $migration = $this->migration('2026_12_22_000001_notification_variables_to_metas');
        $migration->down();
        $variables = ['name' => 'Asha', 'event' => ['title' => 'Meet']];
        $log = $this->oldRow('notification_logs', ['variables' => json_encode($variables)]);

        $this->stopAndRunAgain($migration, '/drop.*`variables`/');
        $this->assertSame(['event.title' => 'Meet', 'name' => 'Asha'], DB::table('notification_log_metas')->where('ref_parent', $log)->orderBy('meta_key')->pluck('meta_value', 'meta_key')->all());
        $this->assertSame(0, DB::table('notification_log_metas')->whereNull('created_by')->count());

        $this->stopAndRunAgain($migration, '/^update `notification_logs`/', 'down');
        $this->assertEquals($variables, json_decode(DB::table('notification_logs')->where('id', $log)->value('variables'), true));
        $migration->up();
    }

    private function migration(string $name): object
    {
        return require __DIR__."/../../database/migrations/{$name}.php";
    }
}
