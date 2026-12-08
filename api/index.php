<?php

// Ensure writable /tmp directories for Laravel on Vercel's read-only filesystem
foreach (['/tmp/views', '/tmp/cache'] as $dir) {
    if (! is_dir($dir)) {
        @mkdir($dir, 0777, true);
    }
}

require __DIR__.'/../public/index.php';
