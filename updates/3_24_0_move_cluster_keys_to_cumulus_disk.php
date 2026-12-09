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
 * Before 3.24 keys were kept on the default disk: storage/app on October 3, storage/app/private
 * on October 4 (or e.g. s3). Moves them to the cumulus disk, which is the same on both versions.
 */
class MoveClusterKeysToCumulusDisk extends Migration
{
    public function up()
    {
        // Tests keep keys on the faked local disk, keys of the installation must stay untouched
        if (!App::runningUnitTests()) {
            $this->moveKeys($this->oldDisks(), Storage::disk('cumulus'));
        }
    }

    public function down()
    {
    }

    /**
     * Copies keys of all disks and deletes the old ones only when all are copied.
     * A key that differs between disks stops the migration, as one of them would be lost.
     */
    public function moveKeys(array $disks, Filesystem $target): void
    {
        $keys = [];
        foreach ($disks as $disk) {
            foreach ($this->keyPaths($disk) as $path) {
                $key = $disk->get($path);
                if (($keys[$path] ?? $target->get($path) ?? $key) !== $key) {
                    throw new \RuntimeException("Cluster key $path differs between disks, move keys manually");
                }
                $keys[$path] = $key;
            }
        }

        foreach ($keys as $path => $key) {
            if (!$target->put($path, $key)) {
                throw new \RuntimeException("Cluster key $path couldn't be copied, old keys are left untouched");
            }
            @chmod($target->path($path), 0600);
        }
        @chmod($target->path(ClusterKey::keysDirName()), 0700);

        foreach ($disks as $disk) {
            $disk->deleteDirectory(ClusterKey::keysDirName());
            $disk->delete(Config::get('initbiz.cumuluscore::encryption.keys_file_path'));
        }
    }

    /**
     * Disks where older versions could keep keys, without the cumulus disk
     */
    protected function oldDisks(): array
    {
        $default = Config::get('filesystems.disks.' . Config::get('filesystems.default'));
        $roots = [storage_path('app'), storage_path('app/private')];
        $disks = [];

        if ($default['driver'] === 'local') {
            $roots[] = $default['root'];
        } elseif ($default != Config::get('filesystems.disks.cumulus')) {
            $disks[] = Storage::disk();
        }

        $target = realpath(Storage::disk('cumulus')->path(''));
        foreach (array_unique(array_filter(array_map('realpath', $roots))) as $root) {
            if ($root !== $target) {
                $disks[] = Storage::build(['driver' => 'local', 'root' => $root]);
            }
        }

        return $disks;
    }

    /**
     * Files in the keys directory and the keys file of versions before it
     */
    protected function keyPaths(Filesystem $disk): array
    {
        $keysFile = Config::get('initbiz.cumuluscore::encryption.keys_file_path');
        $paths = $disk->files(ClusterKey::keysDirName());

        return array_unique($disk->exists($keysFile) ? [...$paths, $keysFile] : $paths);
    }
}
