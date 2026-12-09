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
        return Storage::disk(App::runningUnitTests() ? 'local' : Config::get('initbiz.cumuluscore::encryption.disk_name'));
    }

    /**
     * Name of the keys directory, relative to the disk root
     */
    public static function keysDirName(): string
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
