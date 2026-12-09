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
        // Tests keep keys on the faked local disk, real keys of the installation must stay untouched
        if (App::runningUnitTests()) {
            return;
        }

        $this->moveKeys($this->oldDisks(), Storage::disk('cumulus'));
    }

    public function down()
    {
        // Keys stay on the cumulus disk, the configured place for them
    }

    /**
     * Copies all keys first and deletes the old ones only when every key is on the new disk.
     * A key that's different on two disks stops the migration: one of them would be lost.
     *
     * @param Filesystem[] $sources
     */
    public function moveKeys(array $sources, Filesystem $target): void
    {
        $keys = [];
        foreach ($sources as $source) {
            foreach ($this->keyPaths($source) as $path) {
                $content = $source->get($path);
                $other = $keys[$path] ?? ($target->exists($path) ? $target->get($path) : null);

                if ($other !== null && $other !== $content) {
                    throw new \RuntimeException('Cluster key ' . $path . ' differs between directories, move keys manually');
                }

                $keys[$path] = $content;
            }
        }

        if (empty($keys)) {
            return;
        }

        $keysDir = ClusterKey::keysDirName();
        $this->makeDirectory($target, $keysDir);

        foreach ($keys as $path => $content) {
            $target->put($path, $content);
            if ($target->get($path) !== $content) {
                throw new \RuntimeException('Cluster key ' . $path . ' could not be copied, old keys are left untouched');
            }
            $this->chmod($target, $path, 0600);
        }

        foreach ($sources as $source) {
            $source->delete($this->keyPaths($source));
            if (empty($source->allFiles($keysDir))) {
                $source->deleteDirectory($keysDir);
            }
        }
    }

    /**
     * Disks where older versions could keep keys, without the cumulus disk itself
     *
     * @return Filesystem[]
     */
    protected function oldDisks(): array
    {
        $default = Config::get('filesystems.disks.' . Config::get('filesystems.default'), []);
        $target = Config::get('filesystems.disks.cumulus');

        $disks = [];
        // A default disk other than local is the cumulus disk itself when the project configured it so
        if (($default['driver'] ?? null) !== 'local' && $default != $target) {
            $disks[] = Storage::disk();
        }

        $roots = [$default['root'] ?? null, storage_path('app/private'), storage_path('app')];
        $targetRoot = ($target['driver'] ?? null) === 'local' ? realpath($target['root']) : null;

        foreach (array_unique(array_filter(array_map(fn ($root) => $root ? realpath($root) : false, $roots))) as $root) {
            if ($root !== $targetRoot) {
                $disks[] = Storage::build(['driver' => 'local', 'root' => $root]);
            }
        }

        return $disks;
    }

    /**
     * Files in the keys directory and the keys file of versions before the directory
     */
    protected function keyPaths(Filesystem $disk): array
    {
        $paths = $disk->files(ClusterKey::keysDirName());

        $keysFile = Config::get('initbiz.cumuluscore::encryption.keys_file_path');
        if ($disk->exists($keysFile)) {
            $paths[] = $keysFile;
        }

        return array_values(array_unique($paths));
    }

    protected function makeDirectory(Filesystem $disk, string $dir): void
    {
        if (!$disk->exists($dir)) {
            $disk->makeDirectory($dir);
            $this->chmod($disk, $dir, 0700);
        }
    }

    protected function chmod(Filesystem $disk, string $path, int $permissions): void
    {
        try {
            @chmod($disk->path($path), $permissions);
        } catch (\Throwable $th) {
            // Disks other than local have no file permissions
        }
    }
}
