<?php

declare(strict_types=1);

// Stub upstream for the /typical route: a fixed small JSON answer. Optional delay: ?sleep=MS.
// Start: php -S 127.0.0.1:8790 bench/e2e/stub-upstream.php
if (isset($_GET['sleep'])) {
    usleep((int) $_GET['sleep'] * 1000);
}
if (isset($_GET['status'])) {
    http_response_code((int) $_GET['status']);
}
header('Content-Type: application/json');
echo '{"ok":true,"items":[1,2,3]}';
