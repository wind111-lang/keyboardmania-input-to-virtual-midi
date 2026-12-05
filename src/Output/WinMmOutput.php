<?php

declare(strict_types=1);

namespace KeyboardManiaInputToVirtualMidi\Output;

use FFI;
use KeyboardManiaInputToVirtualMidi\Windows\WindowsDll;
use RuntimeException;

final class WinMmOutput extends MidiEventOutput
{
    private readonly FFI $ffi;
    private readonly int $handle;

    private static function bindings(): FFI
    {
        return WindowsDll::load('winmm', <<<'C'
            typedef struct {
                uint16_t wMid, wPid;
                uint32_t vDriverVersion;
                uint16_t szPname[32];
                uint16_t wTechnology, wVoices, wNotes, wChannelMask;
                uint32_t dwSupport;
            } MIDIOUTCAPSW;
            unsigned int __stdcall midiOutGetNumDevs(void);
            unsigned int __stdcall midiOutGetDevCapsW(uintptr_t id, MIDIOUTCAPSW *caps, unsigned int size);
            unsigned int __stdcall midiOutOpen(uintptr_t *handle, unsigned int id, uintptr_t callback, uintptr_t instance, unsigned int flags);
            unsigned int __stdcall midiOutShortMsg(uintptr_t handle, uint32_t message);
            unsigned int __stdcall midiOutReset(uintptr_t handle);
            unsigned int __stdcall midiOutClose(uintptr_t handle);
            C);
    }

    /** @return array<int, string> WinMM device ID => display name */
    public static function ports(): array
    {
        $ffi = self::bindings();
        $caps = $ffi->new('MIDIOUTCAPSW');
        $ports = [];
        $count = $ffi->midiOutGetNumDevs();
        for ($id = 0; $id < $count; $id++) {
            if ($ffi->midiOutGetDevCapsW($id, FFI::addr($caps), FFI::sizeof($caps)) === 0) {
                $ports[$id] = WindowsDll::wideString($caps->szPname);
            }
        }
        return $ports;
    }

    public function __construct(string $port, int $channel = 1, bool $debugEvents = false)
    {
        parent::__construct($channel, $debugEvents);
        $ports = self::ports();
        if (preg_match('/^#([0-9]+)$/D', $port, $match)) {
            $id = (int) $match[1];
        } else {
            $ids = array_keys($ports, $port, true);
            if (count($ids) > 1) {
                throw new RuntimeException("Multiple MIDI outputs named '{$port}'. Select a #ID from --list-midi-outputs.");
            }
            $id = $ids[0] ?? -1;
        }
        if (!isset($ports[$id])) {
            throw new RuntimeException("MIDI output '{$port}' unavailable. Create a loopback port and use --list-midi-outputs.");
        }
        $this->ffi = self::bindings();
        $handle = $this->ffi->new('uintptr_t[1]');
        $status = $this->ffi->midiOutOpen($handle, $id, 0, 0, 0);
        if ($status !== 0) {
            throw new RuntimeException("Cannot open MIDI output '{$ports[$id]}' (WinMM error {$status}).");
        }
        $this->handle = $handle[0];
        register_shutdown_function(function (): void {
            try {
                $this->panic();
            } catch (RuntimeException $error) {
                fwrite(STDERR, $error->getMessage() . "\n");
            } finally {
                $this->ffi->midiOutReset($this->handle);
                $this->ffi->midiOutClose($this->handle);
            }
        });
        fwrite(STDERR, "Opened MIDI output #{$id}: {$ports[$id]}\n");
    }

    protected function sendMessage(int $status, int $data1, int $data2): void
    {
        $result = $this->ffi->midiOutShortMsg($this->handle, $status | ($data1 << 8) | ($data2 << 16));
        if ($result !== 0) {
            throw new RuntimeException("MIDI send failed (WinMM error {$result}).");
        }
    }
}
