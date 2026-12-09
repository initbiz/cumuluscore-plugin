<?php

declare(strict_types=1);

namespace Initbiz\CumulusCore\Tests\Unit\EventHandlers;

use Schema;
use Carbon\Carbon;
use RainLab\User\Models\User;
use Initbiz\CumulusCore\Tests\Classes\CumulusTestCase;

class RainlabUserHandlerTest extends CumulusTestCase
{
    public function testActivatedScopeAfterUpgradeToRainlabUser3()
    {
        // Projects upgraded from RainLab.User 1 keep the is_activated column, which isn't filled anymore
        Schema::table('users', function ($table) {
            $table->boolean('is_activated')->default(false);
        });

        $user = new User();
        $user->first_name = 'test';
        $user->email = 'test@test.test';
        $user->password = 'test12345';
        $user->password_confirmation = 'test12345';
        $user->activated_at = Carbon::now();
        $user->save();

        $this->assertEquals(1, User::activated()->count());
    }
}
