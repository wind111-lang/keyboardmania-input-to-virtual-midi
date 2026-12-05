<?php

declare(strict_types=1);

use KeyboardManiaInputToVirtualMidi\Application\ConsoleApplication;

require __DIR__ . '/vendor/autoload.php';

if (PHP_OS_FAMILY === 'Windows') {
    sapi_windows_set_ctrl_handler(static function (int $event): void {
        if ($event === PHP_WINDOWS_EVENT_CTRL_C || $event === PHP_WINDOWS_EVENT_CTRL_BREAK) {
            exit(130); // Run MIDI shutdown handlers before terminating.
        }
    });
}

exit((new ConsoleApplication(__DIR__))->run($_SERVER['argv']));
