<?php

declare(strict_types=1);

namespace Initbiz\CumulusCore\Tests\Unit\Updates;

use File;
use Storage;
use Illuminate\Contracts\Filesystem\Filesystem;
use Initbiz\CumulusCore\Tests\Classes\CumulusTestCase;
use Initbiz\CumulusCore\Updates\MoveClusterKeysToCumulusDisk;

class MoveClusterKeysToCumulusDiskTest extends CumulusTestCase
{
    protected string $dir;

    public function setUp(): void
    {
        parent::setUp();
        require_once plugins_path('initbiz/cumuluscore/updates/3_24_0_move_cluster_keys_to_cumulus_disk.php');
        $this->dir = sys_get_temp_dir() . '/cumulus-keys-' . uniqid();
    }

    public function tearDown(): void
    {
        File::deleteDirectory($this->dir);
        parent::tearDown();
    }

    public function testKeysOfOctober3AndOctober4AreMoved()
    {
        $october3 = $this->disk('app');
        $october4 = $this->disk('app/private-old');
        $target = $this->disk('target');
        $october3->put('cumulus/keys/first', 'abc');
        $october3->put('cumulus/keys/first-deleted-at-2024-01-01-10-00', 'old');
        $october4->put('cumulus/keys/second', 'def');

        (new MoveClusterKeysToCumulusDisk())->moveKeys([$october3, $october4], $target);

        $this->assertEquals('abc', $target->get('cumulus/keys/first'));
        $this->assertEquals('old', $target->get('cumulus/keys/first-deleted-at-2024-01-01-10-00'));
        $this->assertEquals('def', $target->get('cumulus/keys/second'));
        $this->assertFalse($october3->exists('cumulus/keys'));
        $this->assertFalse($october4->exists('cumulus/keys'));
        $this->assertEquals('0600', substr(sprintf('%o', fileperms($target->path('cumulus/keys/first'))), -4));
        $this->assertEquals('0700', substr(sprintf('%o', fileperms($target->path('cumulus/keys'))), -4));
    }

    public function testKeysFileOfOldVersionsIsMoved()
    {
        $old = $this->disk('app');
        $target = $this->disk('target');
        $old->put('cluster_keys', "first=abc\n");

        (new MoveClusterKeysToCumulusDisk())->moveKeys([$old], $target);

        $this->assertEquals("first=abc\n", $target->get('cluster_keys'));
        $this->assertFalse($old->exists('cluster_keys'));
    }

    public function testSameKeyInTwoDirectoriesIsMovedOnce()
    {
        $first = $this->disk('app');
        $second = $this->disk('app/private-old');
        $target = $this->disk('target');
        $first->put('cumulus/keys/first', 'abc');
        $second->put('cumulus/keys/first', 'abc');

        (new MoveClusterKeysToCumulusDisk())->moveKeys([$first, $second], $target);

        $this->assertEquals('abc', $target->get('cumulus/keys/first'));
        $this->assertFalse($second->exists('cumulus/keys/first'));
    }

    public function testDifferentKeysOfOneClusterStopTheMigration()
    {
        // Moving either of them would make data encrypted with the other one unreadable
        $first = $this->disk('app');
        $second = $this->disk('app/private-old');
        $target = $this->disk('target');
        $first->put('cumulus/keys/first', 'abc');
        $second->put('cumulus/keys/first', 'def');

        try {
            (new MoveClusterKeysToCumulusDisk())->moveKeys([$first, $second], $target);
            $this->fail('The migration should stop');
        } catch (\RuntimeException $e) {
            $this->assertEquals('abc', $first->get('cumulus/keys/first'));
            $this->assertEquals('def', $second->get('cumulus/keys/first'));
            $this->assertFalse($target->exists('cumulus/keys/first'));
        }
    }

    public function testKeyAlreadyOnTargetDifferentThanOldOneStopsTheMigration()
    {
        $old = $this->disk('app');
        $target = $this->disk('target');
        $old->put('cumulus/keys/first', 'abc');
        $target->put('cumulus/keys/first', 'def');

        $this->expectException(\RuntimeException::class);
        (new MoveClusterKeysToCumulusDisk())->moveKeys([$old], $target);
    }

    public function testNothingHappensWithoutKeys()
    {
        $target = $this->disk('target');

        (new MoveClusterKeysToCumulusDisk())->moveKeys([$this->disk('app')], $target);

        $this->assertFalse($target->exists('cumulus/keys'));
    }

    protected function disk(string $root): Filesystem
    {
        return Storage::build(['driver' => 'local', 'root' => $this->dir . '/' . $root]);
    }
}
