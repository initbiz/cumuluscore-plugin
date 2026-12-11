<?php

declare(strict_types=1);

namespace Initbiz\CumulusCore\Tests\Unit\EventHandlers;

use Carbon\Carbon;
use RainLab\User\Models\User;
use Initbiz\CumulusCore\Tests\Classes\CumulusTestCase;

class RainlabUserHandlerTest extends CumulusTestCase
{
    public function testActivatedScopeWithRainlabUser3()
    {
        $activated = $this->createUser('activated@test.test');
        $activated->activated_at = Carbon::now();
        $activated->save();

        $this->createUser('inactive@test.test');

        $this->assertEquals(['activated@test.test'], User::activated()->pluck('email')->all());
    }

    protected function createUser(string $email): User
    {
        $user = new User();
        $user->first_name = 'test';
        $user->email = $email;
        $user->password = 'test12345';
        $user->password_confirmation = 'test12345';
        $user->save();

        return $user;
    }
}
