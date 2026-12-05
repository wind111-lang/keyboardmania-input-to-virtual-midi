<?php

declare(strict_types=1);

namespace KeyboardManiaInputToVirtualMidi\Input;

use FFI;
use FFI\CData;
use KeyboardManiaInputToVirtualMidi\Contract\ControllerEventOutput;
use KeyboardManiaInputToVirtualMidi\Mapping\ControllerEventMapper;
use KeyboardManiaInputToVirtualMidi\Output\JsonEventOutput;
use KeyboardManiaInputToVirtualMidi\Windows\HidDevice;
use RuntimeException;

/**
 * @phpstan-type Element array{kind: 'button'|'axis', number: int, usage: int, signedBits: int}
 * @phpstan-type Layout array<int, array<int, Element>>
 */
final class WindowsHidInput
{
    private readonly ?ControllerEventMapper $mapper;
    private readonly ?JsonEventOutput $dump;
    /** @var array<int, array<string, int|bool>> */
    private array $buttons = [];
    /** @var array<int, array<string, int|bool>> */
    private array $axes = [];

    /** @param array<string, mixed> $config */
    public function __construct(
        array $config,
        ?ControllerEventOutput $output,
        bool $dumpRawHid,
        private readonly bool $snapshots,
        private readonly ?int $vendorId,
        private readonly int $productId,
    ) {
        $this->mapper = $output === null ? null : new ControllerEventMapper($config, $output);
        $this->dump = $dumpRawHid ? new JsonEventOutput() : null;
    }

    public function run(): never
    {
        $device = new HidDevice();
        fwrite(STDERR, "Press Ctrl+C to stop. Waiting for the KeyboardMania controller...\n");
        while (true) {
            try {
                if (!$device->open($this->vendorId, $this->productId)) {
                    sleep(1);
                    continue;
                }
                fwrite(STDERR, "Reading KeyboardMania HID input. Release keys during initial calibration.\n");
                $this->poll($device);
            } finally {
                $device->close();
            }
            foreach ($this->buttons as $button => $state) {
                if ($state['value'] === 1) {
                    $this->mapper?->handleButton($button, 0, $this->now());
                }
            }
            $this->mapper?->reset();
            $this->buttons = $this->axes = [];
            fwrite(STDERR, "HID input stopped. Waiting for device to return...\n");
            sleep(1);
        }
    }

    /** @return Layout Elements keyed by report ID and HID data index. */
    private function layout(HidDevice $device): array
    {
        $layout = [];
        $extra = [];
        $nextButton = 0;
        foreach (['button', 'axis'] as $kind) {
            $isButton = $kind === 'button';
            $count = $isButton ? $device->caps->NumberInputButtonCaps : $device->caps->NumberInputValueCaps;
            if (!$count) {
                continue;
            }
            $type = $isButton ? 'HIDP_BUTTON_CAPS' : 'HIDP_VALUE_CAPS';
            $caps = $device->hid->new("{$type}[{$count}]");
            $length = $device->hid->new('uint16_t[1]');
            $length[0] = $count;
            $status = $isButton
                ? $device->hid->HidP_GetButtonCaps(0, $caps, $length, $device->descriptor)
                : $device->hid->HidP_GetValueCaps(0, $caps, $length, $device->descriptor);
            if ($status < 0) {
                throw new RuntimeException("Cannot read HID {$kind} capabilities.");
            }
            for ($i = 0; $i < $length[0]; $i++) {
                $cap = $caps[$i];
                if ($cap->IsAlias || $cap->UsagePage !== ($isButton ? 9 : 1)) {
                    continue;
                }
                $last = $cap->IsRange ? $cap->DataIndexMax : $cap->DataIndexMin;
                for ($index = $cap->DataIndexMin; $index <= $last; $index++) {
                    $usage = $cap->UsageMin + $index - $cap->DataIndexMin;
                    if (!$isButton && !in_array($usage, [0x30, 0x31], true)) {
                        continue;
                    }
                    $number = $isButton ? $usage - 1 : $usage - 0x30;
                    $signedBits = !$isButton && $cap->LogicalMin < 0 ? $cap->BitSize : 0;
                    $layout[$cap->ReportID][$index] = compact('kind', 'number', 'usage', 'signedBits');
                    if ($isButton && ($usage < 1 || $usage > 32)) {
                        $extra[$index] = $cap->ReportID;
                    } elseif ($isButton) {
                        $nextButton = max($nextButton, $number + 1);
                    }
                }
            }
        }
        ksort($extra);
        foreach ($extra as $index => $reportId) {
            $layout[$reportId][$index]['number'] = $nextButton++;
        }
        if ($layout === []) {
            throw new RuntimeException('The HID collection exposes no supported input controls.');
        }
        return $layout;
    }

    private function poll(HidDevice $device): void
    {
        $layout = $this->layout($device);
        $capacity = $device->hid->HidP_MaxDataListLength(0, $device->descriptor);
        if ($capacity < 1) {
            throw new RuntimeException('HID report has no input data.');
        }
        $data = $device->hid->new("HIDP_DATA[{$capacity}]");
        foreach (array_keys($layout) as $id) {
            $report = $device->initialReport($id);
            if ($report !== null) {
                $this->decode($device, $layout, $report, $data);
            }
        }
        $nextSnapshot = $this->now() + 1000;
        while (($report = $device->read()) !== false) {
            if ($report !== null) {
                $this->decode($device, $layout, $report, $data);
            }
            $now = $this->now();
            if ($this->snapshots && $now >= $nextSnapshot) {
                $this->dump?->emit(['type' => 'hid_snapshot', 'buttons' => array_values($this->buttons),
                    'axes' => array_values($this->axes), 'time_ms' => $now]);
                $nextSnapshot = $now + 1000;
            }
        }
    }

    /** @param Layout $layout */
    private function decode(HidDevice $device, array $layout, CData $report, CData $data): void
    {
        $elements = $layout[$report[0]] ?? [];
        if ($elements === []) {
            return;
        }
        $length = $device->hid->new('uint32_t[1]');
        $length[0] = intdiv(FFI::sizeof($data), FFI::sizeof($data[0]));
        if ($device->hid->HidP_GetData(0, $data, $length, $device->descriptor, $report, FFI::sizeof($report)) < 0) {
            throw new RuntimeException('Cannot decode HID input report.');
        }
        $values = [];
        for ($i = 0; $i < $length[0]; $i++) {
            $values[$data[$i]->DataIndex] = $data[$i]->RawValue;
        }
        $this->applyValues($elements, $values, $this->now());
    }

    /**
     * @param array<int, Element> $elements Controls belonging to the current report ID.
     * @param array<int, int> $values HID data index => raw value.
     */
    private function applyValues(array $elements, array $values, int $now): void
    {
        foreach ($elements as $index => $element) {
            $kind = $element['kind'];
            $number = $element['number'];
            $raw = $values[$index] ?? 0; // HidP_GetData omits buttons that are off.
            if ($kind === 'button') {
                $raw &= 0xff; // HIDP_DATA.On is a BOOLEAN inside the RawValue union.
                $previous = $this->buttons[$number] ?? null;
                $activeLow = $previous['active_low'] ?? ($raw === 1);
                $value = (int) (($raw !== 0) !== $activeLow);
                $state = ['button' => $number, 'active_low' => $activeLow];
            } else {
                $previous = $this->axes[$number] ?? null;
                $bits = $element['signedBits'];
                if ($bits > 0 && $bits <= 32 && ($raw & (1 << ($bits - 1)))) {
                    $raw -= 1 << $bits;
                }
                $value = ($raw <=> 0) * 32767;
                $state = ['axis' => $number];
            }
            if ($previous !== null && $previous['raw_value'] === $raw) {
                continue;
            }
            $state += ['usage' => $element['usage'], 'raw_value' => $raw, 'value' => $value];
            $phase = $previous === null ? 'initial' : 'change';
            $this->dump?->emit(['type' => "hid_{$kind}_{$phase}", 'time_ms' => $now] + $state);
            if ($kind === 'button') {
                $this->buttons[$number] = $state;
                if ($previous !== null) {
                    $this->mapper?->handleButton($number, $value, $now);
                }
            } else {
                $this->axes[$number] = $state;
                if ($previous !== null && $previous['value'] !== $value) {
                    $this->mapper?->handleAxis($number, $value, $now);
                }
            }
        }
    }

    private function now(): int
    {
        return (int) round(hrtime(true) / 1_000_000);
    }
}
