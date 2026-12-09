<?php

declare(strict_types=1);

namespace Initbiz\CumulusCore\Classes;

use App;
use Config;
use Storage;
use Carbon\Carbon;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Encryption\Encrypter;
use Initbiz\CumulusCore\Classes\Exceptions\CannotRestoreKeyException;
use Initbiz\CumulusCore\Classes\Exceptions\CannotOverwriteKeyException;

/**
 * Helper class to store and obtain cluster keys
 */
class ClusterKey
{
    /**
     * Append the cluster key to the keys file
     * The file will be created if not already present
     *
     * @param string $clusterSlug
     * @param string $key
     * @return void
     */
    public static function put(string $clusterSlug, ?string $key = null): void
    {
        $currentKey = self::get($clusterSlug);

        if (!empty($currentKey)) {
            throw new CannotOverwriteKeyException();
        }

        if (is_null($key)) {
            $cipher = Config::get('initbiz.cumuluscore::encryption.cipher');
            $key = bin2hex(Encrypter::generateKey($cipher));
        }

        $keyPath = self::keysPath($clusterSlug);
        self::disk()->put($keyPath, $key);

        try {
            $chmodSucceeded = chmod(self::disk()->path($keyPath), 0600);
            if (!$chmodSucceeded) {
                throw new \Exception("Chmod returned false - it didn't work");
            }
        } catch (\Throwable $th) {
            trace_log('Problems with setting chmod on clusters keys directory - set permissions manually');
        }
    }

    /**
     * Get the key of the cluster
     *
     * @param string $clusterSlug
     * @return string cluster's key
     */
    public static function get(string $clusterSlug)
    {
        $keyPath = self::keysPath($clusterSlug);
        return self::disk()->get($keyPath);
    }

    /**
     * Mark the key of the cluster as deleted
     *
     * @param string $clusterSlug
     * @return void
     */
    public static function softDelete(string $clusterSlug, ?Carbon $timestamp = null)
    {
        $key = self::get($clusterSlug);

        if (empty($key)) {
            return;
        }

        if (is_null($timestamp)) {
            $timestamp = Carbon::now();
        }

        $withTimestamp = $clusterSlug . '-deleted-at-' . $timestamp->format('Y-m-d-H-i');
        self::disk()->move(self::keysPath($clusterSlug), self::keysPath($withTimestamp));
    }

    /**
     * Restore the key for the cluster
     *
     * @param string $clusterSlug
     * @param Carbon $timestamp
     * @return void
     */
    public static function restore(string $clusterSlug, Carbon $timestamp)
    {
        $withTimestamp = $clusterSlug . '-deleted-at-' . $timestamp->format('Y-m-d-H-i');

        $key = self::get($withTimestamp);
        if (empty($key)) {
            throw new CannotRestoreKeyException("Couldn't find key to restore: " . $withTimestamp);
        }

        $key = self::get($clusterSlug);
        if (!empty($key)) {
            throw new CannotRestoreKeyException("Key name already taken when restoring key: " . $withTimestamp);
        }

        self::disk()->move(self::keysPath($withTimestamp), self::keysPath($clusterSlug));
    }

    /**
     * Delete the key of the cluster
     *
     * @param string $clusterSlug
     * @return bool status - if deleting was successful
     */
    public static function delete(string $clusterSlug)
    {
        $keyPath = self::keysPath($clusterSlug);
        return self::disk()->delete($keyPath);
    }

    /**
     * Get the key in binary format
     *
     * @param string $clusterSlug
     * @return string|false
     */
    public static function getBin(string $clusterSlug)
    {
        return hex2bin(self::get($clusterSlug));
    }

    /**
     * The disk with cluster keys, registered by the plugin from its config.
     * Tests keep keys on the local disk, because test cases of projects and plugins fake only
     * that disk to start every test without keys.
     */
    public static function disk(): Filesystem
    {
        return Storage::disk(App::runningUnitTests() ? 'local' : 'cumulus');
    }

    /**
     * Config of the cumulus disk: from the plugin config, with the root detected when it's not set
     */
    public static function diskConfig(): array
    {
        $disk = Config::get('initbiz.cumuluscore::encryption.disk', []);

        if (($disk['driver'] ?? 'local') === 'local' && empty($disk['root'])) {
            return self::detectDiskConfig();
        }

        return $disk;
    }

    /**
     * Finds the disk on which keys already are, for backward compatibility.
     *
     * Versions before 3.24 kept keys on the default disk (Storage::put), so where they are depends
     * on the October version the project ran when the keys were created:
     *
     * 1. the default disk - the place older versions of this plugin used on this installation,
     *    e.g. storage/app/private on October 4 with its default config;
     * 2. storage/app/private - the root of the local disk in the default config of October 4,
     *    checked even if the project's config differs;
     * 3. storage/app - the root of the local disk on October 3. A project upgraded to October 4
     *    with the new config has its local disk in storage/app/private, but its keys stay here.
     *
     * A new key must never be generated next to the existing ones in another directory, because
     * data encrypted with the old key couldn't be read anymore. So keys in more than one directory
     * stop the application until the project sets CUMULUS_KEYS_ROOT, and so does a directory
     * that can't be read. Without keys anywhere (a fresh installation) the default disk is used.
     * A default disk other than local (e.g. s3) is where older versions kept keys, so it stays.
     */
    protected static function detectDiskConfig(): array
    {
        $default = Config::get('filesystems.disks.' . Config::get('filesystems.default'), []);

        if (($default['driver'] ?? null) !== 'local') {
            return $default;
        }

        $roots = array_unique([
            rtrim($default['root'], '/'),
            storage_path('app/private'),
            storage_path('app'),
        ]);

        $withKeys = array_values(array_filter($roots, fn ($root) => self::hasKeys($root)));

        if (count($withKeys) > 1) {
            throw new \RuntimeException(
                'Cluster keys found in more than one directory: ' . implode(', ', $withKeys)
                . '. Move them to one directory and set it in CUMULUS_KEYS_ROOT.'
            );
        }

        // Only the root of the default disk: its other options, such as serve, could expose the keys over HTTP
        return ['driver' => 'local', 'root' => $withKeys[0] ?? $default['root']];
    }

    protected static function hasKeys(string $root): bool
    {
        $keysDir = $root . '/' . self::keysDirName();

        if (is_dir($keysDir) && !is_readable($keysDir)) {
            throw new \RuntimeException('Cluster keys directory ' . $keysDir . ' cannot be read. Set CUMULUS_KEYS_ROOT.');
        }

        // Hidden files, such as .gitignore, are not keys
        if (!empty(glob($keysDir . '/*'))) {
            return true;
        }

        // Keys of old versions, not yet extracted to the keys directory
        return is_file($root . '/' . Config::get('initbiz.cumuluscore::encryption.keys_file_path'));
    }

    /**
     * Name of the keys directory, relative to the disk root
     */
    protected static function keysDirName(): string
    {
        $keysDir = Config::get('initbiz.cumuluscore::encryption.keys_dir');

        // Checking the file for backward compatibility
        $keysFile = Config::get('initbiz.cumuluscore::encryption.keys_file_path');
        if ($keysFile !== 'cluster_keys') {
            $parts = explode('/', $keysFile);
            if (count($parts) > 1) {
                array_pop($parts);
                $keysDir = implode('/', $parts);
            }
        }

        return $keysDir;
    }

    /**
     * Get path there keys are stored
     *
     * @param string $file to append to the path if provided
     * @return string
     */
    public static function keysPath(string $file = ''): string
    {
        $keysDir = self::keysDirName();

        if (App::runningUnitTests()) {
            $keysDir .= '.testing';
        }

        // Create the keys dir if it doesn't exist
        // ensure that the directory is only readable and writable by the user who
        // runs the command - probably the webserver user

        if (!self::disk()->exists($keysDir)) {
            self::disk()->makeDirectory($keysDir);
            try {
                $chmodSucceeded = chmod(self::disk()->path($keysDir), 0700);
                if (!$chmodSucceeded) {
                    throw new \Exception("Chmod returned false - it didn't work");
                }
            } catch (\Throwable $th) {
                trace_log('Problems with setting chmod on clusters keys directory - set permissions manually');
            }
        }

        if (!empty($file)) {
            $file = ltrim($file, '/');
            $keysDir .= '/' . $file;
        }

        return $keysDir;
    }
}
