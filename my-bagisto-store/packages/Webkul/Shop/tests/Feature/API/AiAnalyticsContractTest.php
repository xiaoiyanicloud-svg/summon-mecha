<?php

/**
 * 埋点事件名契约：前端每发一个事件，后端白名单必须认识。
 *
 * 背景：`ai_human_service_click` 曾经只存在于前端，`config/ai_analytics.php`
 * 的白名单没有它 —— 结果整批 422、前端队列对同一批无限重试，控制台刷屏，
 * 连带把后面所有合法事件一起卡死。
 *
 * 这个测试把「前后端事件名漂移」挡在 CI 里，而不是等线上控制台发现问题。
 */
it('AI-EVENT · 前端所有 trackAiEvent 事件名都在后端白名单内', function () {
    $root = dirname(base_path());
    $allowed = (array) config('ai_analytics.allowed_events', []);

    $found = [];

    foreach (['pages', 'components', 'utils'] as $dir) {
        $path = $root.DIRECTORY_SEPARATOR.$dir;

        if (! is_dir($path)) {
            continue;
        }

        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS)
        );

        foreach ($iterator as $file) {
            if (! $file->isFile() || ! in_array($file->getExtension(), ['js', 'vue'], true)) {
                continue;
            }

            $content = (string) file_get_contents($file->getPathname());

            if (preg_match_all('/trackAiEvent\(\s*[\'"]([A-Za-z0-9_]+)[\'"]/', $content, $matches)) {
                foreach ($matches[1] as $name) {
                    $relative = str_replace($root.DIRECTORY_SEPARATOR, '', $file->getPathname());
                    $found[$name][$relative] = true;
                }
            }
        }
    }

    // 扫描本身要有效：一个调用都扫不到，说明路径或正则坏了，不能让它假绿。
    expect($found)->not->toBeEmpty();

    $unknown = array_values(array_diff(array_keys($found), $allowed));

    $this->assertSame([], $unknown, '前端埋点事件名不在后端白名单：'.implode('，', array_map(
        fn (string $name): string => $name.'（'.implode('、', array_keys($found[$name])).'）',
        $unknown,
    )));
});
