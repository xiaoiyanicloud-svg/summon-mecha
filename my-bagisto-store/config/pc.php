<?php

return [
    // 只有独立区域进程读取。本开关不改变原手机与国内后台的启动条件。
    'region_enabled' => env('PC_REGION_ENABLED', false),
    'region'         => env('PC_REGION'),
    'role'           => env('PC_PROCESS_ROLE'),
    'release'        => env('PC_RELEASE'),
    'events_enabled' => env('PC_EVENTS_ENABLED', false),
    'events_accept'  => env('PC_EVENTS_ACCEPT', false),
    'resource_root'  => env('PC_RESOURCE_ROOT'),
    'download_host'  => env('PC_DOWNLOAD_HOST'),
];
