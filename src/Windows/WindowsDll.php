<?php

declare(strict_types=1);

namespace KeyboardManiaInputToVirtualMidi\Windows;

use FFI;
use RuntimeException;

final class WindowsDll
{
    public static function load(string $name, string $declarations): FFI
    {
        if (!extension_loaded('ffi')) {
            throw new RuntimeException('Enable extension=ffi in the CLI php.ini.');
        }

        // Win64 has one native calling convention. PHP FFI accepts __stdcall on x86 only.
        if (PHP_INT_SIZE === 8) {
            $declarations = str_replace('__stdcall ', '', $declarations);
        }
        try {
            return FFI::cdef($declarations, getenv('SystemRoot') . '\\System32\\' . $name . '.dll');
        } catch (\FFI\Exception $error) {
            throw new RuntimeException("Cannot load {$name}: {$error->getMessage()}", previous: $error);
        }
    }

    public static function wideString(\FFI\CData $buffer): string
    {
        $length = 0;
        $capacity = intdiv(FFI::sizeof($buffer), 2);
        while ($length < $capacity && $buffer[$length] !== 0) {
            $length++;
        }
        $bytes = FFI::string(FFI::addr($buffer[0]), 2 * $length);
        $name = iconv('UTF-16LE', 'UTF-8', $bytes);
        if ($name === false) {
            throw new RuntimeException('Invalid UTF-16 device name.');
        }
        return $name;
    }
}
