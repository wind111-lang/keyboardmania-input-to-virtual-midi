<?php

declare(strict_types=1);

namespace KeyboardManiaInputToVirtualMidi\Windows;

use FFI;
use FFI\CData;
use RuntimeException;

/** Windows HID interface enumeration and one outstanding overlapped read. */
final class HidDevice
{
    public readonly FFI $hid;
    private readonly FFI $kernel;
    private readonly FFI $config;
    private int $handle = -1;
    private int $event = 0;
    private CData $overlapped;
    private CData $report;
    private bool $pending = false;
    public ?CData $descriptor = null;
    public readonly CData $caps;

    public function __construct()
    {
        $this->config = WindowsDll::load('cfgmgr32', <<<'C'
            uint32_t __stdcall CM_Get_Device_Interface_List_SizeW(uint32_t *size, void *guid, void *device, uint32_t flags);
            uint32_t __stdcall CM_Get_Device_Interface_ListW(void *guid, void *device, uint16_t *list, uint32_t size, uint32_t flags);
            C);
        $this->kernel = WindowsDll::load('kernel32', <<<'C'
            typedef struct { uintptr_t Internal, InternalHigh; uint32_t Offset, OffsetHigh; intptr_t hEvent; } OVERLAPPED;
            intptr_t __stdcall CreateFileW(uint16_t *path, uint32_t access, uint32_t sharing, void *security, uint32_t creation, uint32_t flags, intptr_t templateFile);
            intptr_t __stdcall CreateEventW(void *security, int manual, int initial, void *name);
            int __stdcall CloseHandle(intptr_t handle);
            int __stdcall ReadFile(intptr_t handle, void *buffer, uint32_t size, uint32_t *read, OVERLAPPED *op);
            uint32_t __stdcall WaitForSingleObject(intptr_t event, uint32_t timeout);
            int __stdcall GetOverlappedResult(intptr_t handle, OVERLAPPED *op, uint32_t *read, int wait);
            int __stdcall CancelIoEx(intptr_t handle, OVERLAPPED *op);
            uint32_t __stdcall GetLastError(void);
            C);
        $this->hid = WindowsDll::load('hid', <<<'C'
            typedef struct { uint32_t Size; uint16_t VendorID, ProductID, VersionNumber; } HIDD_ATTRIBUTES;
            typedef struct {
                uint16_t Usage, UsagePage, InputReportByteLength, OutputReportByteLength, FeatureReportByteLength;
                uint16_t Reserved[17], NumberLinkCollectionNodes, NumberInputButtonCaps, NumberInputValueCaps, NumberInputDataIndices;
                uint16_t OutputCounts[3], FeatureCounts[3];
            } HIDP_CAPS;
            /* Range and NotRange overlay the same eight USHORT fields. For a
               non-range item UsageMin and DataIndexMin hold its single values. */
            typedef struct {
                uint16_t UsagePage; uint8_t ReportID, IsAlias;
                uint16_t BitField, LinkCollection, LinkUsage, LinkUsagePage;
                uint8_t IsRange, IsStringRange, IsDesignatorRange, IsAbsolute;
                uint32_t Reserved[10];
                uint16_t UsageMin, UsageMax, StringRange[2], DesignatorRange[2], DataIndexMin, DataIndexMax;
            } HIDP_BUTTON_CAPS;
            typedef struct {
                uint16_t UsagePage; uint8_t ReportID, IsAlias;
                uint16_t BitField, LinkCollection, LinkUsage, LinkUsagePage;
                uint8_t IsRange, IsStringRange, IsDesignatorRange, IsAbsolute, HasNull, Reserved;
                uint16_t BitSize, ReportCount, Reserved2[5];
                uint32_t UnitsExp, Units; int32_t LogicalMin, LogicalMax, PhysicalMin, PhysicalMax;
                uint16_t UsageMin, UsageMax, StringRange[2], DesignatorRange[2], DataIndexMin, DataIndexMax;
            } HIDP_VALUE_CAPS;
            typedef struct { uint16_t DataIndex, Reserved; uint32_t RawValue; } HIDP_DATA;
            void __stdcall HidD_GetHidGuid(void *guid);
            uint8_t __stdcall HidD_GetAttributes(intptr_t handle, HIDD_ATTRIBUTES *attributes);
            uint8_t __stdcall HidD_GetManufacturerString(intptr_t handle, void *buffer, uint32_t length);
            uint8_t __stdcall HidD_GetPreparsedData(intptr_t handle, void **descriptor);
            uint8_t __stdcall HidD_FreePreparsedData(void *descriptor);
            uint8_t __stdcall HidD_GetInputReport(intptr_t handle, void *report, uint32_t length);
            int32_t __stdcall HidP_GetCaps(void *descriptor, HIDP_CAPS *caps);
            int32_t __stdcall HidP_GetButtonCaps(int type, HIDP_BUTTON_CAPS *caps, uint16_t *length, void *descriptor);
            int32_t __stdcall HidP_GetValueCaps(int type, HIDP_VALUE_CAPS *caps, uint16_t *length, void *descriptor);
            uint32_t __stdcall HidP_MaxDataListLength(int type, void *descriptor);
            int32_t __stdcall HidP_GetData(int type, HIDP_DATA *data, uint32_t *length, void *descriptor, void *report, uint32_t size);
            C);
        $this->caps = $this->hid->new('HIDP_CAPS');
    }

    public function open(?int $vendor, int $product): bool
    {
        $guid = $this->hid->new('uint32_t[4]');
        $this->hid->HidD_GetHidGuid($guid);
        $size = $this->hid->new('uint32_t[1]');
        do {
            $status = $this->config->CM_Get_Device_Interface_List_SizeW($size, $guid, null, 0);
            if ($status !== 0 || $size[0] < 1) {
                throw new RuntimeException("Cannot enumerate HID interfaces (CM error {$status}).");
            }
            $paths = $this->hid->new("uint16_t[{$size[0]}]");
            $status = $this->config->CM_Get_Device_Interface_ListW($guid, null, $paths, $size[0], 0);
        } while ($status === 0x1a); // CR_BUFFER_SMALL: devices changed during enumeration.
        if ($status !== 0) {
            throw new RuntimeException("Cannot list HID paths (CM error {$status}).");
        }

        for ($offset = 0; $offset < $size[0] && $paths[$offset] !== 0;) {
            $path = FFI::addr($paths[$offset]);
            while ($paths[$offset++] !== 0) {
                // Advance to the next path in the Windows MULTI_SZ.
            }
            $probe = $this->kernel->CreateFileW($path, 0, 3, null, 3, 0, 0);
            if ($probe === -1) {
                continue;
            }
            try {
                if (!$this->matches($probe, $vendor, $product)) {
                    continue;
                }
                $descriptor = $this->hid->new('void *');
                if (!$this->hid->HidD_GetPreparsedData($probe, FFI::addr($descriptor))) {
                    throw new RuntimeException('Cannot get the HID report descriptor.');
                }
                $this->descriptor = $descriptor;
                if ($this->hid->HidP_GetCaps($descriptor, FFI::addr($this->caps)) < 0) {
                    throw new RuntimeException('Cannot read the HID capabilities.');
                }
                if (!$this->caps->InputReportByteLength || !$this->caps->NumberInputButtonCaps) {
                    $this->close();
                    continue;
                }
            } finally {
                $this->kernel->CloseHandle($probe);
            }
            $this->handle = $this->kernel->CreateFileW($path, 0x80000000, 3, null, 3, 0x40000000, 0);
            if ($this->handle === -1) {
                throw new RuntimeException('Cannot open the matching HID device for reading (Windows error ' . $this->kernel->GetLastError() . ').');
            }
            $this->report = $this->hid->new("uint8_t[{$this->caps->InputReportByteLength}]");
            $this->event = $this->kernel->CreateEventW(null, 1, 0, null);
            if (!$this->event) {
                throw new RuntimeException('Cannot create HID read event.');
            }
            $this->overlapped = $this->kernel->new('OVERLAPPED');
            $this->overlapped->hEvent = $this->event;
            return true;
        }
        return false;
    }

    private function matches(int $handle, ?int $vendor, int $product): bool
    {
        $attrs = $this->hid->new('HIDD_ATTRIBUTES');
        $attrs->Size = FFI::sizeof($attrs);
        if (!$this->hid->HidD_GetAttributes($handle, FFI::addr($attrs)) || $attrs->ProductID !== $product) {
            return false;
        }
        if ($vendor !== null) {
            return $attrs->VendorID === $vendor;
        }
        $name = $this->hid->new('uint16_t[126]');
        return $this->hid->HidD_GetManufacturerString($handle, $name, FFI::sizeof($name))
            && strcasecmp(WindowsDll::wideString($name), 'KONAMI') === 0;
    }

    public function initialReport(int $reportId): ?CData
    {
        $this->report[0] = $reportId;
        return $this->hid->HidD_GetInputReport($this->handle, $this->report, FFI::sizeof($this->report))
            ? $this->report : null;
    }

    /** Returns null on timeout, false on disconnect, or the reusable report buffer. */
    public function read(): CData|false|null
    {
        $read = $this->hid->new('uint32_t[1]');
        $op = FFI::addr($this->overlapped);
        if (!$this->pending) {
            $ok = $this->kernel->ReadFile($this->handle, $this->report, FFI::sizeof($this->report), $read, $op);
            if ($ok) {
                return $read[0] === FFI::sizeof($this->report) ? $this->report : false;
            }
            if ($this->kernel->GetLastError() !== 997) { // ERROR_IO_PENDING
                return false;
            }
            $this->pending = true;
        }
        $wait = $this->kernel->WaitForSingleObject($this->event, 100);
        if ($wait === 258) { // WAIT_TIMEOUT
            return null;
        }
        if ($wait !== 0) {
            throw new RuntimeException("Cannot wait for HID input (status {$wait}).");
        }
        $this->pending = false;
        if (!$this->kernel->GetOverlappedResult($this->handle, $op, $read, 0)) {
            return false;
        }
        return $read[0] === FFI::sizeof($this->report) ? $this->report : false;
    }

    public function close(): void
    {
        if ($this->pending) {
            $op = FFI::addr($this->overlapped);
            $read = $this->hid->new('uint32_t[1]');
            $this->kernel->CancelIoEx($this->handle, $op);
            $this->kernel->GetOverlappedResult($this->handle, $op, $read, 1);
            $this->pending = false;
        }
        if ($this->descriptor !== null) {
            $this->hid->HidD_FreePreparsedData($this->descriptor);
            $this->descriptor = null;
        }
        if ($this->event) {
            $this->kernel->CloseHandle($this->event);
            $this->event = 0;
        }
        if ($this->handle !== -1) {
            $this->kernel->CloseHandle($this->handle);
            $this->handle = -1;
        }
    }
}
