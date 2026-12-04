<?php

namespace Tests\Unit;

use App\Services\Presence\PresenceStore;
use App\Services\Presence\UserPresence;
use Illuminate\Support\Facades\DB;
use Mockery;
use Tests\TestCase;

class UserPresenceStatusTest extends TestCase
{
    public function test_first_active_user_is_a_boolean_true_in_search_results(): void
    {
        $query = Mockery::mock();
        DB::shouldReceive('table')->once()->with('users as u')->andReturn($query);
        $query->shouldReceive('whereIn')->once()->with('u.id', [101, 102])->andReturnSelf();
        $query->shouldReceive('whereNull')->once()->with('u.suspended_at')->andReturnSelf();
        $query->shouldReceive('whereNull')->once()->with('u.deactivated_at')->andReturnSelf();
        $query->shouldReceive('whereExists')->once()->andReturnSelf();
        $query->shouldReceive('pluck')->once()->with('u.id')->andReturn(collect([101]));

        $rows = (new UserPresence(Mockery::mock(PresenceStore::class)))->decorate([
            (object) ['user_id' => 101], (object) ['user_id' => 102],
        ]);

        $this->assertSame(true, $rows[0]->isActive);
        $this->assertSame(true, $rows[0]->isOnline);
        $this->assertSame(false, $rows[1]->isActive);
        $this->assertSame(false, $rows[1]->isOnline);
    }
}
