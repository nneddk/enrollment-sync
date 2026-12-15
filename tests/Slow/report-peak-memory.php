<?php

/**
 * Loaded with `php -d auto_prepend_file=...` by the memory tests: when the script ends, writes its
 * peak memory to stderr. It is the real peak (memory_get_peak_usage(true)), the figure that
 * memory_limit is checked against.
 */

declare(strict_types=1);

register_shutdown_function(static function (): void {
    fwrite(STDERR, 'peak_memory_bytes=' . memory_get_peak_usage(true) . "\n");
});
