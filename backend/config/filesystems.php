<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Default Filesystem Disk
    |--------------------------------------------------------------------------
    |
    | Here you may specify the default filesystem disk that should be used
    | by the framework. The "local" disk, as well as a variety of cloud
    | based disks are available to your application for file storage.
    |
    */

    'default' => env('FILESYSTEM_DISK', 'local'),

    /*
    |--------------------------------------------------------------------------
    | Patients' Files
    |--------------------------------------------------------------------------
    |
    | The disk AttachmentService keeps patients' files on: "local"
    | (storage/app/private/attachments) or "s3" (the same paths as keys in the
    | bucket, so the two can be synced either way with vetpal:sync-attachments
    | and switching back is one line). Whichever it is, files are only ever
    | served by the logged-in API, never by a public address of their own.
    |
    */

    'attachments' => env('ATTACHMENTS_DISK', 'local'),

    /*
    |--------------------------------------------------------------------------
    | Filesystem Disks
    |--------------------------------------------------------------------------
    |
    | Below you may configure as many filesystem disks as necessary, and you
    | may even configure multiple disks for the same driver. Examples for
    | most supported storage drivers are configured here for reference.
    |
    | Supported drivers: "local", "ftp", "sftp", "s3"
    |
    */

    'disks' => [

        'local' => [
            'driver' => 'local',
            'root' => storage_path('app/private'),
            // Laravel's own GET|PUT /storage/{path} routes, which 'serve' => true
            // registers for a local disk, are not wanted here: this disk is where
            // patients' files are kept, and a file of theirs is only ever read
            // through the logged-in API (App\Support\SendsFiles) — by the clinic
            // that holds it or by the animal's owner where a vet shared it. Those
            // routes answer to a signature instead, which no part of VetPal mints
            // and which carries neither of those two answers with it, so what
            // they are is an address of their own for the bytes — the one thing
            // the attachments are built never to have, on S3 and on the disk
            // alike. The PUT is the worse half: it writes what it is given.
            'serve' => false,
            'throw' => false,
            'report' => false,
        ],

        'public' => [
            'driver' => 'local',
            'root' => storage_path('app/public'),
            'url' => env('APP_URL').'/storage',
            'visibility' => 'public',
            'throw' => false,
            'report' => false,
        ],

        's3' => [
            'driver' => 's3',
            'key' => env('AWS_ACCESS_KEY_ID'),
            'secret' => env('AWS_SECRET_ACCESS_KEY'),
            'region' => env('AWS_DEFAULT_REGION'),
            'bucket' => env('AWS_BUCKET'),
            'url' => env('AWS_URL'),
            'endpoint' => env('AWS_ENDPOINT'),
            'use_path_style_endpoint' => env('AWS_USE_PATH_STYLE_ENDPOINT', false),
            // Over the network a write can fail for reasons a local one can't
            // (credentials, the bucket, the network itself). Say so instead of
            // returning false: a quietly lost upload would leave the clinic a
            // row pointing at a file that was never written.
            'throw' => true,
            'report' => false,
        ],

    ],

    /*
    |--------------------------------------------------------------------------
    | Symbolic Links
    |--------------------------------------------------------------------------
    |
    | Here you may configure the symbolic links that will be created when the
    | `storage:link` Artisan command is executed. The array keys should be
    | the locations of the links and the values should be their targets.
    |
    */

    'links' => [
        public_path('storage') => storage_path('app/public'),
    ],

];
