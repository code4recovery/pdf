<?php

/**
 * A feed on a private address, for PrivateAddressTest. Logs each request it receives;
 * `/redirect` sends the visitor on to `/feed`.
 */
file_put_contents(getenv('FEED_LOG'), $_SERVER['REQUEST_URI'] . PHP_EOL, FILE_APPEND);

if ($_SERVER['REQUEST_URI'] === '/redirect') {
    header('Location: /feed', true, 302);

    return;
}

header('Content-Type: application/json');
echo '[{"slug":"a","name":"Private","day":1,"time":"19:00","address":"1 Main St","types":["O"]}]';
