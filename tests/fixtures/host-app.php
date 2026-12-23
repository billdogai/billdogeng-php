<?php

/** A host app, run as its own process by EventDeliveryTest: `php|php-cgi host-app.php`. */

declare(strict_types=1);

spl_autoload_register(static function (string $class): void {
    require __DIR__ . '/../../src/' . substr($class, strlen('BillDogEng\\')) . '.php';
});

$client = new BillDogEng\BillDogEng('bd_test_x', json_decode((string) getenv('BD_OPTIONS'), true));
$events = (int) getenv('BD_EVENTS');
for ($i = 0; $i < $events; $i++) {
    $client->capture('user-1', "event-{$i}");
}

switch (getenv('BD_END')) {
    case 'fork':
        $pid = pcntl_fork();
        if ($pid === 0) {
            $client->capture('user-1', 'child');
            exit(0);
        }
        pcntl_waitpid($pid, $status);
        break;
    case 'fatal':
        undefined_function();
        break;
    case 'dropped':
        // A long-running worker that lets go of the client, and is then killed.
        $client = null;
        gc_collect_cycles();
        posix_kill(getmypid(), SIGKILL);
        break;
    case 'identify':
        $client->identify('user-1', [], ['setOnce' => ['plan' => 'pro']]);
        break;
}
echo 'page done';
