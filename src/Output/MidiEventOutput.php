<?php

declare(strict_types=1);

namespace KeyboardManiaInputToVirtualMidi\Output;

use KeyboardManiaInputToVirtualMidi\Contract\ControllerEventOutput;
use RuntimeException;

abstract class MidiEventOutput implements ControllerEventOutput
{
    private const int MIDI_NOTE_OFF = 0x80;
    private const int MIDI_NOTE_ON = 0x90;
    private const int MIDI_CONTROL_CHANGE = 0xB0;
    private const int MIDI_ALL_NOTES_OFF = 123;

    private readonly int $midiChannel;

    /**
     * @var array<int, true>
     */
    private array $activeNotes = [];

    /**
     * @var array<string, true>
     */
    private array $reportedInvalidNotes = [];

    public function __construct(int $channel, private readonly bool $debugEvents)
    {
        if ($channel < 1 || $channel > 16) {
            throw new RuntimeException('MIDI channel must be between 1 and 16.');
        }

        $this->midiChannel = $channel - 1;
    }

    public function emit(array $payload): void
    {
        if ($this->debugEvents) {
            $this->dumpEvent($payload);
        }

        $type = $payload['type'] ?? null;

        if ($type !== 'note_down' && $type !== 'note_up') {
            return;
        }

        $noteName = (string) ($payload['note'] ?? '');
        $noteNumber = $this->noteNameToMidiNumber($noteName);

        if ($noteNumber === null) {
            $this->reportInvalidNote($noteName);
            return;
        }

        if ($type === 'note_down') {
            $velocity = $this->clampSevenBit((int) ($payload['volume'] ?? 100));
            $this->sendNoteOn($noteNumber, max(1, $velocity));
            return;
        }

        $this->sendNoteOff($noteNumber);
    }

    public function panic(): void
    {
        foreach (array_keys($this->activeNotes) as $noteNumber) {
            $this->sendMessage(
                self::MIDI_NOTE_OFF | $this->midiChannel,
                $noteNumber,
                0,
            );
        }

        $this->activeNotes = [];
        $this->sendMessage(
            self::MIDI_CONTROL_CHANGE | $this->midiChannel,
            self::MIDI_ALL_NOTES_OFF,
            0,
        );
    }

    private function sendNoteOn(int $noteNumber, int $velocity): void
    {
        $this->activeNotes[$noteNumber] = true;
        $this->sendMessage(
            self::MIDI_NOTE_ON | $this->midiChannel,
            $noteNumber,
            $velocity,
        );
    }

    private function sendNoteOff(int $noteNumber): void
    {
        unset($this->activeNotes[$noteNumber]);
        $this->sendMessage(
            self::MIDI_NOTE_OFF | $this->midiChannel,
            $noteNumber,
            0,
        );
    }

    abstract protected function sendMessage(int $status, int $data1, int $data2): void;

    private function noteNameToMidiNumber(string $noteName): ?int
    {
        if (!preg_match('/^([A-Ga-g])([#b]?)(-?\d+)$/', $noteName, $matches)) {
            return null;
        }

        $base = match (strtoupper($matches[1])) {
            'C' => 0,
            'D' => 2,
            'E' => 4,
            'F' => 5,
            'G' => 7,
            'A' => 9,
            'B' => 11,
            default => null,
        };

        if ($base === null) {
            return null;
        }
        $accidental = match ($matches[2]) {
            '#' => 1,
            'b' => -1,
            default => 0,
        };
        $octave = (int) $matches[3];
        $noteNumber = (($octave + 1) * 12) + $base + $accidental;

        if ($noteNumber < 0 || $noteNumber > 127) {
            return null;
        }

        return $noteNumber;
    }

    protected function clampSevenBit(int $value): int
    {
        if ($value < 0) {
            return 0;
        }

        if ($value > 127) {
            return 127;
        }

        return $value;
    }

    private function reportInvalidNote(string $noteName): void
    {
        if (isset($this->reportedInvalidNotes[$noteName])) {
            return;
        }

        $this->reportedInvalidNotes[$noteName] = true;
        fwrite(STDERR, "Ignoring invalid MIDI note name: {$noteName}\n");
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function dumpEvent(array $payload): void
    {
        $json = json_encode($payload, flags: JSON_UNESCAPED_SLASHES);

        if ($json === false) {
            return;
        }

        fwrite(STDOUT, $json . "\n");
    }
}
