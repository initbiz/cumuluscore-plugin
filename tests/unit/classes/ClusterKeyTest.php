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
            $this->assertSame(Storage::disk('cumulus'), ClusterKey::disk());
        } finally {
            $this->app['env'] = 'testing';
        }
    }

    public function testDiskConfigUsesConfiguredRoot()
    {
        Config::set('initbiz.cumuluscore::encryption.disk', ['driver' => 'local', 'root' => '/var/keys']);

        $this->assertEquals(['driver' => 'local', 'root' => '/var/keys'], ClusterKey::diskConfig());
    }

    public function testDiskConfigOfOtherDriverIsNotDetected()
    {
        $disk = ['driver' => 's3', 'bucket' => 'keys'];
        Config::set('initbiz.cumuluscore::encryption.disk', $disk);

        $this->assertEquals($disk, ClusterKey::diskConfig());
    }

    public function testFreshInstallationKeepsKeysOnDefaultDisk()
    {
        $this->useStorage(function (string $storage) {
            $this->assertEquals($storage . '/app/private', ClusterKey::diskConfig()['root']);
        });
    }

    public function testProjectUpgradedFromOctober3KeepsKeysInStorageApp()
    {
        // The new config of October 4 has the local disk in storage/app/private, the keys stayed in storage/app
        $this->useStorage(function (string $storage) {
            $this->putKey($storage . '/app');
            $this->assertEquals($storage . '/app', ClusterKey::diskConfig()['root']);
        });
    }

    public function testInstallationOnOctober4KeepsKeysOnDefaultDisk()
    {
        // Older versions of the plugin saved keys on the default disk, in storage/app/private on October 4
        $this->useStorage(function (string $storage) {
            $this->putKey($storage . '/app/private');
            $this->assertEquals($storage . '/app/private', ClusterKey::diskConfig()['root']);
        });
    }

    public function testKeysNotExtractedFromOldKeysFileAreFound()
    {
        $this->useStorage(function (string $storage) {
            file_put_contents($storage . '/app/cluster_keys', 'cluster-slug=abc');
            $this->assertEquals($storage . '/app', ClusterKey::diskConfig()['root']);
        });
    }

    public function testKeysInMoreThanOneDirectoryStopTheApplication()
    {
        // Choosing one directory would make keys from the other one unreadable
        $this->useStorage(function (string $storage) {
            $this->putKey($storage . '/app');
            $this->putKey($storage . '/app/private');

            $this->expectException(\RuntimeException::class);
            ClusterKey::diskConfig();
        });
    }

    public function testHiddenFilesAreNotKeys()
    {
        $this->useStorage(function (string $storage) {
            $this->putKey($storage . '/app');
            $keysDir = $storage . '/app/private/' . Config::get('initbiz.cumuluscore::encryption.keys_dir');
            mkdir($keysDir, 0700, true);
            touch($keysDir . '/.gitignore');

            $this->assertEquals($storage . '/app', ClusterKey::diskConfig()['root']);
        });
    }

    public function testDefaultDiskOtherThanLocalIsKept()
    {
        // Older versions kept keys on the default disk, wherever it was
        $this->useStorage(function (string $storage) {
            $this->putKey($storage . '/app');
            $s3 = ['driver' => 's3', 'bucket' => 'files'];
            Config::set('filesystems.disks.s3', $s3);
            Config::set('filesystems.default', 's3');

            $this->assertEquals($s3, ClusterKey::diskConfig());
        });
    }

    /**
     * Runs the callback with an empty storage directory and the default config of October 4
     */
    protected function useStorage(callable $callback): void
    {
        $original = storage_path();
        $storage = sys_get_temp_dir() . '/cumulus-storage-' . uniqid();
        mkdir($storage . '/app/private', 0777, true);

        $this->app->useStoragePath($storage);
        Config::set('filesystems.default', 'local');
        Config::set('filesystems.disks.local', ['driver' => 'local', 'root' => $storage . '/app/private']);

        try {
            $callback($storage);
        } finally {
            $this->app->useStoragePath($original);
            \File::deleteDirectory($storage);
        }
    }

    protected function putKey(string $root): void
    {
        $keysDir = $root . '/' . Config::get('initbiz.cumuluscore::encryption.keys_dir');
        @mkdir($keysDir, 0700, true);
        file_put_contents($keysDir . '/cluster-slug', 'abc');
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
