<?php
/*
 * regression tests (no dependency)
 * usage: php tests/run.php
 *   IO_Bit is loaded from vendor/ (composer install) or include_path.
 */

$root = dirname(dirname(__FILE__));
if (is_readable($root.'/vendor/autoload.php')) {
    require_once $root.'/vendor/autoload.php';
}
set_include_path($root.PATH_SEPARATOR.get_include_path());
require_once 'IO/TIFF.php';

$failed = 0;
$passed = 0;

function check($name, $expect, $actual) {
    global $failed, $passed;
    if ($expect === $actual) {
        $passed++;
        return;
    }
    $failed++;
    echo "FAIL: $name".PHP_EOL;
    echo "  expect: ".var_export($expect, true).PHP_EOL;
    echo "  actual: ".var_export($actual, true).PHP_EOL;
}

// TIFF with one IFD at $ifdOffset (a gap of 'G' before it)
// $entries: [[tag, type, count, raw value bytes (in the byte order)], ...]
function tiff($bigEndian, $entries, $ifdOffset = 8) {
    $s = function ($v) use ($bigEndian) { return pack($bigEndian ? 'n' : 'v', $v); };
    $l = function ($v) use ($bigEndian) { return pack($bigEndian ? 'N' : 'V', $v); };
    $head = ($bigEndian ? "MM" : "II").$s(0x2a).$l($ifdOffset).str_repeat("G", $ifdOffset - 8);
    $extOffset = $ifdOffset + 2 + 12 * count($entries) + 4;
    $ext = '';
    $ifd = $s(count($entries));
    foreach ($entries as $entry) {
        list($tag, $type, $count, $value) = $entry;
        $ifd .= $s($tag).$s($type).$l($count);
        if (strlen($value) <= 4) {
            $ifd .= str_pad($value, 4, "\0");
        } else {
            $ifd .= $l($extOffset + strlen($ext));
            $ext .= $value;
        }
    }
    $ifd .= $l(0);
    return $head.$ifd.$ext;
}

function parseTIFF($data) {
    $tiff = new IO_TIFF();
    $tiff->parse($data);
    return $tiff;
}

function tagData($tiff, $tagNo) {
    return $tiff->IFDs['0th']->tagTable[$tagNo]->data;
}

// T1: tag values must be decoded in the TIFF byte order (FLOAT/DOUBLE too)
$floatLE = pack('g', 1.5);
$doubleLE = pack('e', -2.25);
$tiff = parseTIFF(tiff(true, [[0x0100, 4, 1, pack('N', 640)],
                              [0x011A, 5, 1, pack('NN', 72, 1)],
                              [0xC000, 11, 1, strrev($floatLE)],
                              [0xC001, 12, 1, strrev($doubleLE)]]));
check('MM LONG', [640], tagData($tiff, 0x0100));
check('MM RATIONAL', [[72, 1]], tagData($tiff, 0x011A));
check('MM FLOAT', [1.5], tagData($tiff, 0xC000));
check('MM DOUBLE', [-2.25], tagData($tiff, 0xC001));
$tiff = parseTIFF(tiff(false, [[0x0100, 4, 1, pack('V', 640)],
                               [0xC000, 11, 1, $floatLE],
                               [0xC001, 12, 1, $doubleLE]]));
check('II LONG', [640], tagData($tiff, 0x0100));
check('II FLOAT', [1.5], tagData($tiff, 0xC000));
check('II DOUBLE', [-2.25], tagData($tiff, 0xC001));

// T2: SHORT values are 16-bit
$tiff = parseTIFF(tiff(true, [[0x0112, 3, 1, pack('n', 0x0102)],
                              [0x0102, 3, 3, pack('nnn', 8, 8, 8)]]));
check('MM SHORT', [0x0102], tagData($tiff, 0x0112));
check('MM SHORT x3', [8, 8, 8], tagData($tiff, 0x0102));
$tiff = parseTIFF(tiff(false, [[0x0112, 3, 1, pack('v', 0x0102)],
                               [0x0102, 3, 3, pack('vvv', 8, 8, 8)]]));
check('II SHORT', [0x0102], tagData($tiff, 0x0112));
check('II SHORT x3', [8, 8, 8], tagData($tiff, 0x0102));

function dumpTIFF($tiff, $opts) {
    ob_start();
    try {
        $tiff->dump($opts);
        $err = null;
    } catch (Throwable $e) {
        $err = get_class($e).': '.$e->getMessage();
    }
    return [ob_get_clean(), $err];
}

// T3: hexdump with a gap before the IFD
list($out, $err) = dumpTIFF(parseTIFF(tiff(false, [[0x010F, 2, 6, "Apple\0"]], 16)),
                            ['hexdump' => true]);
check('hexdump gap no error', null, $err);
check('hexdump gap bytes', 1, preg_match('/^\(useless scape\)\n.*\n0x00000000 +47 47 47 47 47 47 47 47 /m', $out));

// T4: hexdump of an IFD without out-of-line values
$data = tiff(false, [[0x0112, 3, 1, "\1\0"]]);
list($out, $err) = dumpTIFF(parseTIFF($data), ['hexdump' => true]);
check('hexdump inline-only IFD no error', null, $err);
check('hexdump inline-only IFD no useless space', false, strpos($out, "(useless scape)"));
check('hexdump inline-only IFD bytes', 1,
      preg_match('/^0x00000000 +01 00 12 01 03 00 01 00 *\n0x00000010  00 00 01 00 00 00 00 00  00 00 +\n/m', $out));

// T5: Exif input ("Exif\0\0" + TIFF) keeps only the TIFF part in tiffData
$data = tiff(true, [[0x0112, 3, 1, "\0\1"]]);
$tiff = new IO_TIFF();
$tiff->parse("Exif\0\0".$data);
check('Exif input tiffData', bin2hex($data), bin2hex($tiff->tiffData));
check('Exif input no dynamic property', ['tiffData', 'byteOrder', 'tiffVersion', 'IFDs', 'IFDRemoveList'],
      array_keys(get_object_vars($tiff)));

// T6: JPEG input, Exif APP1 after another APP1 (XMP)
function seg($marker, $data) {
    return "\xff".chr($marker).pack('n', strlen($data) + 2).$data;
}
$data = tiff(true, [[0x0112, 3, 1, "\0\1"]]);
$exifSeg = seg(0xE1, "Exif\0\0".$data);
$xmpSeg = seg(0xE1, "http://ns.adobe.com/xap/1.0/\0<x:xmpmeta/>");
foreach (['Exif APP1 only' => "\xff\xd8".$exifSeg."\xff\xd9",
          'XMP APP1 before Exif APP1' => "\xff\xd8".$xmpSeg.$exifSeg."\xff\xd9"] as $label => $jpeg) {
    $tiff = new IO_TIFF();
    try {
        $tiff->parse($jpeg);
        check("JPEG input: $label", [1], tagData($tiff, 0x0112));
        check("JPEG input tiffData: $label", bin2hex($data), bin2hex($tiff->tiffData));
    } catch (Exception $e) {
        check("JPEG input: $label", null, $e->getMessage());
    }
}

// T7: a sub-IFD pointer back to an ancestor IFD must not recurse forever
$err = null;
try {
    parseTIFF(tiff(false, [[0x8769, 4, 1, pack('V', 8)]])); // Exif IFD -> IFD0
} catch (Exception $e) {
    $err = $e->getMessage();
}
check('IFD loop', 'IFD loop: Exif at offset 8', $err);

// T8: dump of a RATIONAL with denominator 0 must not throw
list($out, $err) = dumpTIFF(parseTIFF(tiff(true, [[0x9204, 10, 1, pack('NN', 0, 0)],
                                                  [0x011A, 5, 1, pack('NN', 72, 1)]])), []);
check('dump RATIONAL 0/0 no error', null, $err);
check('dump RATIONAL 0/0', 1, substr_count($out, " Data: [0]0/0\n"));
check('dump RATIONAL 72/1', 1, substr_count($out, " Data: [0]72/1=72\n"));

// T9: parse() must not raise a deprecation ("self" in callables)
$deprecated = [];
set_error_handler(function ($errno, $errstr) use (&$deprecated) {
    $deprecated []= $errstr;
    return true;
}, E_DEPRECATED);
parseTIFF(tiff(true, [[0x0112, 3, 1, pack('n', 1)]]));
restore_error_handler();
check('parse without deprecation', [], $deprecated);

// T10: addIFDRemoveList() must update the property
$tiff = new IO_TIFF();
$tiff->addIFDRemoveList('GPSInfo');
check('addIFDRemoveList', ['GPSInfo' => true], $tiff->IFDRemoveList);

// TIFF 6.0 field types 6-13, in both byte orders
foreach ([true, false] as $bigEndian) {
    $bo = $bigEndian ? 'MM' : 'II';
    $s = $bigEndian ? 'n' : 'v';
    $l = $bigEndian ? 'N' : 'V';
    $f = $bigEndian ? 'G' : 'g';
    $d = $bigEndian ? 'E' : 'e';
    $tiff = parseTIFF(tiff($bigEndian, [[0xC000, 6, 2, "\x80\x7f"],
                                        [0xC001, 7, 5, "a\0b\xffc"],
                                        [0xC002, 8, 2, pack($s.$s, 0xfffe, 0x7fff)],
                                        [0xC003, 9, 1, pack($l, 0xfffffffd)],
                                        [0xC004, 10, 1, pack($l.$l, 0xffffffff, 3)],
                                        [0xC005, 11, 2, pack($f.$f, 0.5, -4)],
                                        [0xC006, 12, 1, pack($d, 1.0e100)],
                                        [0xC007, 13, 1, pack($l, 1234)]]));
    check("$bo SBYTE", [-128, 127], tagData($tiff, 0xC000));
    check("$bo UNDEFINED", "a\0b\xffc", tagData($tiff, 0xC001));
    check("$bo SSHORT", [-2, 32767], tagData($tiff, 0xC002));
    check("$bo SLONG", [-3], tagData($tiff, 0xC003));
    check("$bo SRATIONAL", [[-1, 3]], tagData($tiff, 0xC004));
    check("$bo FLOAT x2", [0.5, -4.0], tagData($tiff, 0xC005));
    check("$bo DOUBLE", [1.0e100], tagData($tiff, 0xC006));
    check("$bo IFD", [1234], tagData($tiff, 0xC007));
    list($out, $err) = dumpTIFF($tiff, []);
    check("$bo dump types", [null, 1, 1, 1],
          [$err, substr_count($out, "0xC000: Type:SBYTE Count:2 Data: [0]-128 [1]127\n"),
           substr_count($out, "0xC002: Type:SSHORT Count:2 Data: [0]-2 [1]32767\n"),
           substr_count($out, "0xC007: Type:IFD Count:1 Data: [0]1234\n")]);
}

// SubIFDs (0x014A) are followed, as LONG or IFD type, inline or not
foreach ([[4, 1], [13, 2]] as $typeCount) {
    list($type, $count) = $typeCount;
    $data = tiff(false, [[0x0100, 4, 1, pack('V', 1)],
                         [0x014A, $type, $count, ($count === 1) ? pack('V', 0) : pack('VV', 0, 0)]]);
    $subOffset = strlen($data);
    $data .= pack('v', 1).pack('vvVV', 0x0100, 4, 1, 2).pack('V', 0);
    $value = ($count === 1) ? pack('V', $subOffset) : pack('VV', $subOffset, $subOffset + 18);
    $data .= pack('v', 1).pack('vvVV', 0x0100, 4, 1, 3).pack('V', 0);
    if ($count === 1) {
        $data = substr_replace($data, $value, 8 + 2 + 12 + 8, 4);
    } else {
        $data = substr_replace($data, $value, 8 + 2 + 12 * 2 + 4, 8);
    }
    $tiff = parseTIFF($data);
    $names = ($count === 1) ? ['0th', 'SubIFD0'] : ['0th', 'SubIFD0', 'SubIFD1'];
    check("SubIFDs type $type count $count", $names, array_keys($tiff->IFDs));
    check("SubIFDs type $type count $count value", [2], $tiff->IFDs['SubIFD0']->tagTable[0x0100]->data);
}

// the library loads its own files without include_path (Composer install)
$bitFile = stream_resolve_include_path('IO/Bit.php');
$code = 'set_include_path("/nonexistent"); require_once '.var_export($bitFile, true).';'
      . ' require_once '.var_export($root.'/IO/TIFF.php', true).'; echo class_exists("IO_TIFF") ? "ok" : "ng";';
$out = shell_exec(escapeshellarg(PHP_BINARY).' -d display_errors=stderr -r '.escapeshellarg($code).' 2>&1');
check('load without include_path', 'ok', $out);

echo "passed: $passed, failed: $failed".PHP_EOL;
exit($failed ? 1 : 0);
