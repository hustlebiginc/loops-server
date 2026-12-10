<?php

return [
    'ffmpeg' => [
        'binaries' => env('FFMPEG_BINARIES', 'ffmpeg'),

        'threads' => env('FFMPEG_THREADS', 12),   // set to false to omit the default -threads option
    ],

    'ffprobe' => [
        'binaries' => env('FFPROBE_BINARIES', 'ffprobe'),
    ],

    // Both binaries must report the same FFmpeg release, 9.0 or later.
    'verify_version' => env('FFMPEG_VERIFY_VERSION', true),

    // Raw input/output options must be on the package's allow list.
    'restrict_options' => true,

    'timeout' => env('FFMPEG_TIMEOUT', 3600),

    'idle_timeout' => null,

    'queue' => [
        'connection' => null,
        'queue' => null,
        'tries' => 1,
        'backoff' => 0,
        'timeout' => null,
    ],

    'enable_events' => env('FFMPEG_ENABLE_EVENTS', true),

    'redact_credentials' => env('FFMPEG_REDACT_CREDENTIALS', false),

    'temporary_files_root' => env('FFMPEG_TEMPORARY_FILES_ROOT', sys_get_temp_dir()),
];
