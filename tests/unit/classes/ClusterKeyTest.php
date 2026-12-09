<?php

declare(strict_types=1);

namespace Initbiz\CumulusCore\Tests\Models;

use Config;
use Storage;
use Carbon\Carbon;
use Initbiz\CumulusCore\Classes\ClusterKey;
use Initbiz\CumulusCore\Tests\Classes\CumulusTestCase;
use Initbiz\CumulusCore\Classes\Exceptions\CannotOverwriteKeyException;

class ClusterKeyTest extends CumulusTestCase
{
    public function testPut()
    {
        $key = '3cc99ba0f00ab45b1526bc4c469495d6db07772659f964aa2c86c858a98932fe';
        ClusterKey::put('cluster-slug', $key);

        $content = ClusterKey::disk()->get(ClusterKey::keysPath('cluster-slug'));
        $this->assertEquals($content, $key);

        $key = '3cc99ba0f00ab45b1526bc4c469495d6db07772659f964aa2c86c858a98932fe';
        ClusterKey::put('cluster-slug-1', $key);

        $content = ClusterKey::disk()->get(ClusterKey::keysPath('cluster-slug-1'));
        $this->assertEquals($content, $key);

        $this->expectException(CannotOverwriteKeyException::class);
        ClusterKey::put('cluster-slug', $key);
    }

    public function testGet()
    {
        $key = '3cc99ba0f00ab45b1526bc4c469495d6db07772659f964aa2c86c858a98932fe';
        ClusterKey::put('cluster-slug', $key);

        $this->assertEquals($key, ClusterKey::get('cluster-slug'));

        $key2 = '4cc99ba0f00ab45b1526bc4c469495d6db07772659f964aa2c86c858a98932fe';
        ClusterKey::put('cluster-slug-2', $key2);

        $this->assertEquals($key, ClusterKey::get('cluster-slug'));
        $this->assertEquals($key2, ClusterKey::get('cluster-slug-2'));
        $this->assertEquals($key, ClusterKey::get('cluster-slug'));
    }

    public function testDelete()
    {
        $key = '3cc99ba0f00ab45b1526bc4c469495d6db07772659f964aa2c86c858a98932fe';
        ClusterKey::put('cluster-slug', $key);
        $key2 = '4cc99ba0f00ab45b1526bc4c469495d6db07772659f964aa2c86c858a98932fe';
        ClusterKey::put('cluster-slug-2', $key2);

        ClusterKey::delete('cluster-slug');

        $this->assertEquals($key2, ClusterKey::get('cluster-slug-2'));
        $this->assertEquals('', ClusterKey::get('cluster-slug'));
    }

    public function testSoftDelete()
    {
        $key = '3cc99ba0f00ab45b1526bc4c469495d6db07772659f964aa2c86c858a98932fe';
        ClusterKey::put('cluster-slug', $key);
        $key2 = '4cc99ba0f00ab45b1526bc4c469495d6db07772659f964aa2c86c858a98932fe';
        ClusterKey::put('cluster-slug-2', $key2);

        ClusterKey::softDelete('cluster-slug');

        $timestamp = Carbon::now()->format('Y-m-d-H-i');

        $this->assertEquals($key2, ClusterKey::get('cluster-slug-2'));
        $this->assertEquals($key, ClusterKey::get('cluster-slug-deleted-at-' . $timestamp));
    }

    public function testRestore()
    {
        $key = '3cc99ba0f00ab45b1526bc4c469495d6db07772659f964aa2c86c858a98932fe';
        ClusterKey::put('cluster-slug', $key);

        $timestamp = Carbon::now();
        ClusterKey::softDelete('cluster-slug', $timestamp);
        ClusterKey::restore('cluster-slug', $timestamp);

        $this->assertEquals($key, ClusterKey::get('cluster-slug'));
    }

    public function testCumulusDiskIsUsedOutsideTests()
    {
        $this->app['env'] = 'production';

        try {
            $this->assertSame(Storage::disk(Config::get('initbiz.cumuluscore::encryption.disk_name')), ClusterKey::disk());
        } finally {
            $this->app['env'] = 'testing';
        }
    }

    public function testFakingLocalDiskRemovesKeysOfPreviousTests()
    {
        // Test cases of projects and plugins fake only the local disk, so slugs repeated in tests must not collide
        ClusterKey::put('cluster-slug');

        Storage::fake('local');

        $this->assertEmpty(ClusterKey::get('cluster-slug'));
        ClusterKey::put('cluster-slug');
        $this->assertNotEmpty(ClusterKey::get('cluster-slug'));
    }

    public function testKeyIsReadableOnlyByOwner()
    {
        $key = '3cc99ba0f00ab45b1526bc4c469495d6db07772659f964aa2c86c858a98932fe';
        ClusterKey::put('cluster-slug', $key);

        $keyPath = ClusterKey::disk()->path(ClusterKey::keysPath('cluster-slug'));
        $this->assertEquals('0600', substr(sprintf('%o', fileperms($keyPath)), -4));
    }

    public function testKeysPath()
    {
        $this->assertEquals('cumulus/keys.testing', ClusterKey::keysPath());

        // Ensure backward compatibility works - the directory will be the same as key in your previous configuration
        Config::set('initbiz.cumuluscore::encryption.keys_file_path', 'other/directory/cluster_keys');
        $this->assertEquals('other/directory.testing', ClusterKey::keysPath());
    }
}
