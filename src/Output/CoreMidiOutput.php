<?php

declare(strict_types=1);

namespace KeyboardManiaInputToVirtualMidi\Output;

use FFI;
use FFI\Exception as FfiException;
use RuntimeException;

final class CoreMidiOutput extends MidiEventOutput
{
    private const int CF_STRING_ENCODING_UTF8 = 0x08000100;
    private readonly FFI $ffi;

    private int $source = 0;

    /**
     * @var list<mixed>
     */
    private array $retainedCoreFoundationValues = [];

    public function __construct(
        private readonly string $sourceName,
        int $channel = 1,
        bool $debugEvents = false,
    ) {
        if (PHP_OS_FAMILY !== 'Darwin') {
            throw new RuntimeException('CoreMIDI output is only available on macOS.');
        }

        parent::__construct($channel, $debugEvents);
        $this->ffi = $this->createFfi();
        $this->createVirtualSource();

        register_shutdown_function($this->panic(...));

        fwrite(STDERR, "Created CoreMIDI source: {$this->sourceName}\n");
    }

    public function __destruct()
    {
        if ($this->retainedCoreFoundationValues !== []) {
            $this->retainedCoreFoundationValues = [];
        }
    }

    private function createFfi(): FFI
    {
        if (!extension_loaded('FFI')) {
            throw new RuntimeException('PHP FFI extension is required for CoreMIDI output.');
        }

        $cdef = <<<'CDEF'
typedef const struct __CFString * CFStringRef;
typedef unsigned int MIDIClientRef;
typedef unsigned int MIDIEndpointRef;
typedef int OSStatus;
typedef unsigned long long MIDITimeStamp;
typedef unsigned int UInt32;
typedef unsigned short UInt16;
typedef unsigned char Byte;
typedef struct MIDIPacket {
    MIDITimeStamp timeStamp;
    UInt16 length;
    Byte data[256];
} MIDIPacket;
typedef struct MIDIPacketList {
    UInt32 numPackets;
    MIDIPacket packet[1];
} MIDIPacketList;
CFStringRef CFStringCreateWithCString(const void *alloc, const char *cStr, unsigned int encoding);
OSStatus MIDIClientCreate(CFStringRef name, void *notifyProc, void *notifyRefCon, MIDIClientRef *outClient);
OSStatus MIDISourceCreate(MIDIClientRef client, CFStringRef name, MIDIEndpointRef *outSrc);
MIDIPacket *MIDIPacketListInit(MIDIPacketList *pktlist);
MIDIPacket *MIDIPacketListAdd(MIDIPacketList *pktlist, unsigned long listSize, MIDIPacket *curPacket, MIDITimeStamp time, unsigned long nData, const Byte *data);
OSStatus MIDIReceived(MIDIEndpointRef src, const MIDIPacketList *pktlist);
CDEF;

        try {
            return FFI::cdef($cdef, '/System/Library/Frameworks/CoreMIDI.framework/CoreMIDI');
        } catch (FfiException $exception) {
            throw new RuntimeException(
                "Failed to load CoreMIDI through PHP FFI: {$exception->getMessage()}",
                previous: $exception,
            );
        }
    }

    private function createVirtualSource(): void
    {
        $name = $this->ffi->CFStringCreateWithCString(
            null,
            $this->sourceName,
            self::CF_STRING_ENCODING_UTF8,
        );
        $client = $this->ffi->new('MIDIClientRef[1]');
        $source = $this->ffi->new('MIDIEndpointRef[1]');

        $clientStatus = $this->ffi->MIDIClientCreate($name, null, null, $client);

        if ($clientStatus !== 0) {
            throw new RuntimeException(
                sprintf('Failed to create CoreMIDI client: 0x%08x', $clientStatus),
            );
        }

        $sourceStatus = $this->ffi->MIDISourceCreate($client[0], $name, $source);

        if ($sourceStatus !== 0) {
            throw new RuntimeException(
                sprintf('Failed to create CoreMIDI source: 0x%08x', $sourceStatus),
            );
        }

        $this->source = $source[0];
        $this->retainedCoreFoundationValues = [$name, $client, $source];
    }

    protected function sendMessage(int $status, int $data1, int $data2): void
    {
        if ($this->source === 0) {
            return;
        }

        $packetList = $this->ffi->new('MIDIPacketList');
        $packet = $this->ffi->MIDIPacketListInit(FFI::addr($packetList));
        $data = $this->ffi->new('Byte[3]');
        $data[0] = $status & 0xFF;
        $data[1] = $this->clampSevenBit($data1);
        $data[2] = $this->clampSevenBit($data2);

        $packet = $this->ffi->MIDIPacketListAdd(
            FFI::addr($packetList),
            FFI::sizeof($packetList),
            $packet,
            0,
            3,
            $data,
        );

        if ($packet === null) {
            throw new RuntimeException('Failed to build MIDI packet.');
        }

        $status = $this->ffi->MIDIReceived($this->source, FFI::addr($packetList));

        if ($status !== 0) {
            throw new RuntimeException(sprintf('Failed to publish MIDI event: 0x%08x', $status));
        }
    }
}
