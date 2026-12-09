<?php

declare(strict_types=1);

namespace Initbiz\CumulusCore\Updates;

use App;
use Config;
use Storage;
use Illuminate\Contracts\Filesystem\Filesystem;
use Initbiz\CumulusCore\Classes\ClusterKey;
use October\Rain\Database\Updates\Migration;

/**
 * Moves cluster keys to their own disk (encryption.disk_name in the plugin config).
 *
 * Older versions kept keys on the default disk, so they are in storage/app (October 3),
 * storage/app/private (October 4) or on another default disk, e.g. s3.
 */
class MoveClusterKeysToCumulusDisk extends Migration
{
    public function up()
    {
        // In tests the keys disk is the faked local disk, real keys must stay where they are
        if (!App::runningUnitTests()) {
            $this->moveKeys($this->oldDisks());
        }
    }

    public function down()
    {
    }

    /**
     * Old keys are deleted only after all of them are copied
     *
     * @param Filesystem[] $oldDisks
     */
    public function moveKeys(array $oldDisks): void
    {
        $keys = $this->readKeys($oldDisks);
        $disk = ClusterKey::disk();

        foreach ($keys as $path => $key) {
            if (!$disk->put($path, $key)) {
                throw new \RuntimeException("Couldn't copy cluster key $path, old keys are left untouched");
            }
            @chmod($disk->path($path), 0600);
        }
        @chmod($disk->path(ClusterKey::keysDirName()), 0700);

        foreach ($oldDisks as $oldDisk) {
            $oldDisk->deleteDirectory(ClusterKey::keysDirName());
            $oldDisk->delete($this->keysFile());
        }
    }

    /**
     * Keys of all old disks by path. A cluster with different keys in two places stops
     * the migration, because data encrypted with one of them couldn't be decrypted.
     *
     * @param Filesystem[] $oldDisks
     */
    protected function readKeys(array $oldDisks): array
    {
        $keys = [];

        foreach ($oldDisks as $oldDisk) {
            $paths = $oldDisk->files(ClusterKey::keysDirName());
            if ($oldDisk->exists($this->keysFile())) {
                $paths[] = $this->keysFile();
            }

            foreach ($paths as $path) {
                $key = $oldDisk->get($path);
                $knownKey = $keys[$path] ?? ClusterKey::disk()->get($path);

                if ($knownKey !== null && $knownKey !== $key) {
                    throw new \RuntimeException("Cluster key $path differs between disks, move keys manually");
                }

                $keys[$path] = $key;
            }
        }

        return $keys;
    }

    /**
     * The default disk and both storage directories, as projects upgraded to October 4
     * can have keys in storage/app while their default disk is storage/app/private
     *
     * @return Filesystem[]
     */
    protected function oldDisks(): array
    {
        $default = Config::get('filesystems.disks.' . Config::get('filesystems.default'));
        $keysDisk = Config::get('filesystems.disks.' . Config::get('initbiz.cumuluscore::encryption.disk_name'));

        $disks = [];
        $roots = [storage_path('app'), storage_path('app/private')];

        if ($default['driver'] === 'local') {
            $roots[] = $default['root'];
        } elseif ($default != $keysDisk) {
            $disks[] = Storage::disk();
        }

        foreach (array_unique(array_filter(array_map('realpath', $roots))) as $root) {
            if ($root !== realpath(ClusterKey::disk()->path(''))) {
                $disks[] = Storage::build(['driver' => 'local', 'root' => $root]);
            }
        }

        return $disks;
    }

    /**
     * Single file with all keys, used before the keys directory
     */
    protected function keysFile(): string
    {
        return Config::get('initbiz.cumuluscore::encryption.keys_file_path');
    }
}
