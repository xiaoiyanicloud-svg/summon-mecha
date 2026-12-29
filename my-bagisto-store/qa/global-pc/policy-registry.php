<?php

declare(strict_types=1);

// 仅加载静态配置。不引导框架、建立连接或执行控制器。
if (PHP_SAPI !== 'cli') {
    exit(1);
}
$app = dirname(__DIR__, 2);
$base = $app.'/packages/Webkul/Admin/src/';
$map = require $app.'/config/admin_route_permissions.php';
$old = [
    'acl' => require $base.'Config/acl.php',
    'menu' => require $base.'Config/menu.php',
    'actions' => $map['route_permissions'],
];
$expected = [
    'acl' => [306, 'de4f82a1504f6f9ab7a69277284016ab3c7444923412d6b50f4f42212b865d58'],
    'menu' => [83, '6340546dafba6485b968e951a625e42191671431a78f0f0ba4471fe4df763c28'],
    'actions' => [72, 'a1999ca5a800f42b9ed0a12e9839c4c37c7c05ee1c1e3802825a6708f1e2a731'],
];
foreach ($old as $key => $entries) {
    if ($expected[$key] !== [count($entries), hash('sha256', json_encode($entries, JSON_THROW_ON_ERROR))]) {
        throw new RuntimeException('Domestic configuration changed: '.$key);
    }
}
$regionalRegistry = true;
$acl = require $base.'Config/acl.php';
$menu = require $base.'Config/menu.php';
$rules = $map['regional_routes'];
$routes = file_get_contents($base.'Routes/regional.php');
preg_match_all("~Route::(get|post|put|patch|delete)\\('([^']+)'.*?->name\\('([^']+)'\\);~s", $routes, $matches, PREG_SET_ORDER);
if (! $matches || count($matches) !== count($rules) || count($acl) !== count($rules)) {
    throw new RuntimeException('Incomplete route registry');
}
$checked = [];
foreach ($matches as [, $method, $path, $short]) {
    $route = 'admin.regional.'.$short;
    $signature = strtoupper($method).' '.$path;
    if (isset($checked[$signature]) || ! isset($acl[$route]) || ! is_string($acl[$route]) || $acl[$route] === ''
        || ($rules[$route] ?? []) !== [strtoupper($method), $path, $acl[$route]]) {
        throw new RuntimeException('Unregistered: '.$route);
    }
    $checked[$signature] = $acl[$route];
}
foreach ($menu as $key => $route) {
    if (! isset($acl[$route]) || $rules[$route][0] !== 'GET') {
        throw new RuntimeException('Invalid module: '.$key);
    }
}
echo json_encode(['domestic' => $expected, 'regional' => $checked, 'modules' => $menu], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT).PHP_EOL;
