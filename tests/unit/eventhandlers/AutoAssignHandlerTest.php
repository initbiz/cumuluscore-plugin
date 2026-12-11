<?php

declare(strict_types=1);

namespace Initbiz\CumulusCore\Tests\Unit\EventHandlers;

use Db;
use Event;
use RainLab\User\Models\User;
use RainLab\User\Models\UserGroup;
use Initbiz\CumulusCore\Models\AutoAssignSettings;
use Initbiz\CumulusCore\Tests\Classes\CumulusTestCase;

class AutoAssignHandlerTest extends CumulusTestCase
{
    public function testAutoAssignToGroupTheUserIsAlreadyIn()
    {
        $group = UserGroup::where('code', 'registered')->first();
        if (!$group) {
            $group = new UserGroup();
            $group->name = 'Registered';
            $group->code = 'registered';
            $group->save();
        }

        AutoAssignSettings::set('enable_auto_assign_user_to_group', '1');
        AutoAssignSettings::set('group_to_auto_assign_user', 'registered');

        $user = new User();
        $user->first_name = 'test';
        $user->last_name = 'test';
        $user->email = 'test@test.test';
        $user->password = 'test12345';
        $user->password_confirmation = 'test12345';
        $user->save();

        // RainLab.User 3 puts users in the group on its own, users of older versions aren't in it yet
        if (!$user->groups()->where('id', $group->id)->exists()) {
            $user->groups()->add($group);
        }

        Db::beginTransaction();
        Event::fire('rainlab.user.register', [$user, []]);

        $this->assertEquals(1, $user->groups()->where('id', $group->id)->count());
    }
}
