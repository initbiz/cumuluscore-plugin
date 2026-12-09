<?php

declare(strict_types=1);

return [
    'encryption' => [

        /*
        |--------------------------------------------------------------------------
        | Cluster keys directory
        |--------------------------------------------------------------------------
        |
        | Directory that's going to store cluster keys
        |
        */
        'keys_dir' => 'cumulus/keys',

        /*
        |--------------------------------------------------------------------------
        | Cluster keys disk
        |--------------------------------------------------------------------------
        |
        | Disk with keys_dir, registered as filesystems.disks.cumulus, unless the
        | project defines that disk in config/filesystems.php itself.
        |
        | A local disk without root keeps keys where they already are, for backward
        | compatibility (see ClusterKey::detectDiskConfig). Other drivers (e.g. s3)
        | take their options from here: override this file in the project's
        | config/initbiz/cumuluscore/config.php.
        |
        */
        'disk' => [
            'driver' => env('CUMULUS_KEYS_DRIVER', 'local'),
            'root' => env('CUMULUS_KEYS_ROOT'),
        ],

        /*
        |--------------------------------------------------------------------------
        | Cipher
        |--------------------------------------------------------------------------
        |
        | Cipher that's going to be used to encrypt data and generate keys
        |
        */
        'cipher' => 'AES-256-CBC',

        /*
        |--------------------------------------------------------------------------
        | Cluster keys file path
        |--------------------------------------------------------------------------
        |
        | Relative path to the storage - left here only for backward compatibility
        |
        */
        'keys_file_path' => 'cluster_keys',
    ]
];
