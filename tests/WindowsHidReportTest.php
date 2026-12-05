<?php

declare(strict_types=1);

use KeyboardManiaInputToVirtualMidi\Contract\ControllerEventOutput;
use KeyboardManiaInputToVirtualMidi\Input\WindowsHidInput;

require __DIR__ . '/../vendor/autoload.php';

$output = new class implements ControllerEventOutput {
    public array $events = [];

    public function emit(array $payload): void
    {
        $this->events[] = $payload;
    }
};
$input = new WindowsHidInput(
    ['keys' => [0 => 'C4', 1 => 'D4'], 'axes' => [0 => 'volume']],
    $output, false, false, null, 16,
);
$apply = new ReflectionMethod($input, 'applyValues');
$keys = [
    2 => ['kind' => 'button', 'number' => 0, 'usage' => 1, 'signedBits' => 0],
    3 => ['kind' => 'button', 'number' => 1, 'usage' => 2, 'signedBits' => 0],
];
$wheel = [8 => ['kind' => 'axis', 'number' => 0, 'usage' => 48, 'signedBits' => 8]];

// The first key rests high. Off buttons are omitted by HidP_GetData.
// The wheel is on a separate report and must not release a held chord.
$apply->invoke($input, $keys, [2 => 1], 0);
$apply->invoke($input, $wheel, [8 => 0], 0);
$apply->invoke($input, $keys, [3 => 1], 1);
$apply->invoke($input, $keys, [3 => 1], 2);
$apply->invoke($input, $wheel, [8 => 255], 3);
$apply->invoke($input, $keys, [2 => 1, 3 => 1], 4);
$apply->invoke($input, $keys, [2 => 1], 5);

if (array_column($output->events, 'type') !== ['note_down', 'note_down', 'volume_change', 'note_up', 'note_up']
    || array_column($output->events, 'note') !== ['C4', 'D4', 'C4', 'D4']
    || $output->events[2]['volume'] !== 0) {
    throw new RuntimeException('Windows HID chord, signed axis, or report isolation regression.');
}
fwrite(STDOUT, "PASS: Windows HID report mapping.\n");
