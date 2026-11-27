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

// build(): TIFF laid out like libtiff (values and image data before each IFD, gaps)
// $ifds: [name => [[tag, type, count, raw value | ['ifd', name] | ['data', bytes]], ...]]
// '0th' is first, and 0th, 1th, 2th, ... (and X, X.next1, X.next2, ...) are linked in this order
function layoutTIFF($bigEndian, $ifds) {
    $s = function ($v) use ($bigEndian) { return pack($bigEndian ? 'n' : 'v', $v); };
    $l = function ($v) use ($bigEndian) { return pack($bigEndian ? 'N' : 'V', $v); };
    $out = ($bigEndian ? "MM" : "II").$s(0x2a)."\0\0\0\0";
    $patches = [[4, '0th']];
    $ifdOffsets = [];
    foreach ($ifds as $name => $entries) {
        $valueOffsets = [];
        foreach ($entries as $k => $entry) {
            $value = $entry[3];
            $bytes = is_array($value) ? (($value[0] === 'data') ? $value[1] :
                                         (($value[0] === 'ifds') ? str_repeat("\0", 4 * count($value[1])) : '')) : $value;
            if (strlen($bytes) > 4 || (is_array($value) && $value[0] === 'data')) {
                $out .= "GG";
                $valueOffsets[$k] = strlen($out);
                $out .= $bytes.((strlen($bytes) % 2) ? "G" : "");
            }
        }
        $ifdOffsets[$name] = strlen($out);
        $out .= $s(count($entries));
        foreach ($entries as $k => $entry) {
            list($tag, $type, $count, $value) = $entry;
            $out .= $s($tag).$s($type).$l($count);
            if (is_array($value) && ($value[0] === 'ifd')) {
                $patches []= [strlen($out), $value[1]];
                $out .= "\0\0\0\0";
            } else if (is_array($value) && ($value[0] === 'ifds')) { // 2 or more, out-of-line
                foreach ($value[1] as $i => $ifdName) {
                    $patches []= [$valueOffsets[$k] + 4 * $i, $ifdName];
                }
                $out .= $l($valueOffsets[$k]);
            } else if (isset($valueOffsets[$k])) {
                $out .= $l($valueOffsets[$k]);
            } else {
                $out .= str_pad($value, 4, "\0");
            }
        }
        if (preg_match('/^(\d+)th$/', $name, $m)) {
            $nextName = ($m[1] + 1).'th';
        } else if (preg_match('/^(.*)\.next(\d+)$/', $name, $m)) {
            $nextName = $m[1].'.next'.($m[2] + 1);
        } else {
            $nextName = "$name.next1";
        }
        if (isset($ifds[$nextName])) {
            $patches []= [strlen($out), $nextName];
        }
        $out .= "\0\0\0\0GGGG";
    }
    foreach ($patches as $patch) {
        $out = substr_replace($out, $l($ifdOffsets[$patch[1]]), $patch[0], 4);
    }
    return $out;
}

// tag values, without the offsets that build() renumbers
function tagValues($tiff) {
    $values = [];
    foreach ($tiff->IFDs as $name => $ifd) {
        foreach ($ifd->tagTable as $tagNo => $tag) {
            if (in_array($tagNo, [0x0111, 0x0144, 0x0201, 0x014A, 0xC6F5, 0x8769, 0x8825, 0xA005], true)) {
                $values[$name][$tagNo] = 'offset';
            } else {
                $values[$name][$tagNo] = [$tag->type, $tag->count, $tag->data];
            }
        }
    }
    return $values;
}

// image data referred to by offset / byte count tags
function imageData($tiff) {
    $list = [];
    foreach ($tiff->IFDs as $name => $ifd) {
        foreach ([0x0111 => 0x0117, 0x0144 => 0x0145, 0x0201 => 0x0202] as $offsetTag => $countTag) {
            if (isset($ifd->tagTable[$offsetTag])) {
                foreach ($ifd->tagTable[$offsetTag]->data as $i => $offset) {
                    $list[$name][$offsetTag][] = md5(substr($tiff->tiffData, $offset, $ifd->tagTable[$countTag]->data[$i]));
                }
            }
        }
    }
    return $list;
}

function dumpWithoutOffsets($tiff) {
    list($out, $err) = dumpTIFF($tiff, ['name' => true]);
    $out = preg_replace('/(BaseOffset|ExtendOffset|ExtendSize|Offset):\d*/', '$1:*', $out);
    return preg_replace('/^(\s+0x(0111|0144|0201|014A|C6F5)\(.*Data:).*$/m', '$1 *', $out);
}

function buildError($tiff) {
    try {
        $tiff->build();
    } catch (Exception $e) {
        return $e->getMessage();
    }
    return null;
}

foreach ([true, false] as $bigEndian) {
    $bo = $bigEndian ? 'MM' : 'II';
    $s = $bigEndian ? 'n' : 'v';
    $l = $bigEndian ? 'N' : 'V';
    $f = $bigEndian ? 'G' : 'g';
    $strip = str_repeat("\x01\x02\x03", 7);
    $thumb = "\xff\xd8thumbnail\xff\xd9";
    $data = layoutTIFF($bigEndian, [
        '0th' => [[0x0100, 3, 1, pack($s, 7)],
                  [0x010F, 2, 6, "Maker\0"],
                  [0x0111, 4, 1, ['data', $strip]],
                  [0x0117, 4, 1, pack($l, strlen($strip))],
                  [0x011A, 5, 1, pack($l.$l, 72, 1)],
                  [0x014A, 4, 1, ['ifd', 'SubIFD0']],
                  [0x8769, 4, 1, ['ifd', 'Exif']],
                  [0x8825, 4, 1, ['ifd', 'GPSInfo']],
                  [0xC000, 6, 3, "\x80\x01\xff"],
                  [0xC001, 8, 3, pack($s.$s.$s, 0x8000, 1, 0xffff)],
                  [0xC002, 11, 2, pack($f.$f, 1.5, -0.25)],
                  [0xC003, 12, 1, pack($bigEndian ? 'E' : 'e', 3.0e-5)],
                  [0xC004, 10, 2, pack($l.$l.$l.$l, 0xffffffff, 2, 5, 3)]],
        'SubIFD0' => [[0x0100, 4, 1, pack($l, 3)],
                      [0x0111, 3, 1, ['data', "subimage"]],
                      [0x0117, 3, 1, pack($s, 8)]],
        'Exif' => [[0x9000, 7, 4, "0230"],
                   [0x927C, 7, 9, "MakerNote"],
                   [0xA005, 4, 1, ['ifd', 'Interoperability']]],
        'Interoperability' => [[0x0001, 2, 4, "R98\0"]],
        'GPSInfo' => [[0x0002, 5, 3, pack($l.$l.$l.$l.$l.$l, 35, 1, 40, 1, 0, 1)]],
        '1th' => [[0x0103, 3, 1, pack($s, 6)],
                  [0x0201, 4, 1, ['data', $thumb]],
                  [0x0202, 4, 1, pack($l, strlen($thumb))]],
        ]);
    $tiff = parseTIFF($data);
    check("$bo build input IFDs", ['0th', 'SubIFD0', 'Exif', 'Interoperability', 'GPSInfo', '1th'], array_keys($tiff->IFDs));
    $out = $tiff->build();
    $tiff2 = parseTIFF($out);
    check("$bo build header", ($bigEndian ? "MM" : "II").pack($s, 0x2a).pack($l, 8), substr($out, 0, 8));
    check("$bo build IFDs", array_keys($tiff->IFDs), array_keys($tiff2->IFDs));
    check("$bo build tag values", tagValues($tiff), tagValues($tiff2));
    check("$bo build image data", imageData($tiff), imageData($tiff2));
    check("$bo build image data bytes", $thumb, substr($out, $tiff2->IFDs['1th']->tagTable[0x0201]->data[0], strlen($thumb)));
    check("$bo build dump", dumpWithoutOffsets($tiff), dumpWithoutOffsets($tiff2));
    check("$bo build again identical", bin2hex($out), bin2hex($tiff2->build()));
    check("$bo build smaller (no gaps)", true, strlen($out) < strlen($data));
    $aligned = true;
    foreach ($tiff2->IFDs as $ifd) {
        $aligned = $aligned && ($ifd->baseOffset % 2 === 0);
        foreach ($ifd->tagTable as $tag) {
            $aligned = $aligned && ($tag->offset === null || $tag->offset % 2 === 0);
        }
    }
    check("$bo build word aligned", true, $aligned);
    // changed values are written
    $tiff->IFDs['0th']->tagTable[0x010F]->data = "Another Maker\0";
    $tiff->IFDs['GPSInfo']->tagTable[0x0002]->data[1] = [41, 1];
    $tiff3 = parseTIFF($tiff->build());
    check("$bo build changed ASCII", [14, "Another Maker\0"],
          [$tiff3->IFDs['0th']->tagTable[0x010F]->count, $tiff3->IFDs['0th']->tagTable[0x010F]->data]);
    check("$bo build changed RATIONAL", [[35, 1], [41, 1], [0, 1]], $tiff3->IFDs['GPSInfo']->tagTable[0x0002]->data);
    check("$bo build changed, rest kept", tagValues($tiff2)['Exif'], tagValues($tiff3)['Exif']);
}

// build(): tracked sample files
foreach (glob(dirname(__FILE__).'/../test/*') as $file) {
    $tiff = new IO_TIFF();
    $tiff->parse(file_get_contents($file));
    $out = $tiff->build();
    $tiff2 = parseTIFF($out);
    $name = basename($file);
    check("$name build tag values", tagValues($tiff), tagValues($tiff2));
    check("$name build image data", imageData($tiff), imageData($tiff2));
    check("$name build dump", dumpWithoutOffsets($tiff), dumpWithoutOffsets($tiff2));
    check("$name build again identical", md5($out), md5($tiff2->build()));
}

// build(): DNG camera profile (ExtraCameraProfiles) is copied as a whole
$tiff = parseTIFF(file_get_contents(dirname(__FILE__).'/../test/APC_0025.dng'));
$tiff2 = parseTIFF($tiff->build());
check("DNG ExtraCameraProfiles", md5(substr($tiff->tiffData, $tiff->IFDs['0th']->tagTable[0xC6F5]->data[0], 240)),
      md5(substr($tiff2->tiffData, $tiff2->IFDs['0th']->tagTable[0xC6F5]->data[0], 240)));

// build(): SHORT StripOffsets that no longer fit become LONG
// (three strips sharing the same 40000 bytes; the copies end beyond 65535)
$data = layoutTIFF(false, ['0th' => [[0x0111, 3, 3, pack('vvv', 0, 0, 0)],
                                     [0x0117, 4, 3, pack('VVV', 40000, 40000, 40000)]]]);
$valueOffset = parseTIFF($data)->IFDs['0th']->tagTable[0x0111]->offset;
$data = substr_replace($data, pack('vvv', strlen($data), strlen($data), strlen($data)), $valueOffset, 6);
$data .= str_repeat("S", 40000);
$tiff = parseTIFF($data);
$tiff2 = parseTIFF($tiff->build());
check("build SHORT offsets to LONG", [4, 3], [$tiff2->IFDs['0th']->tagTable[0x0111]->type, $tiff2->IFDs['0th']->tagTable[0x0111]->count]);
check("build SHORT offsets to LONG data", imageData($tiff), imageData($tiff2));

// build(): data that can not be carried over is an error
check("build FreeOffsets", "build: 0x0120(FreeOffsets) in IFD:0th is not supported",
      buildError(parseTIFF(tiff(false, [[0x0120, 4, 1, pack('V', 8)], [0x0121, 4, 1, pack('V', 4)]]))));
check("build StripOffsets without StripByteCounts", "build: 0x0111 in IFD:0th needs 0x0117 with the same count",
      buildError(parseTIFF(tiff(false, [[0x0111, 4, 1, pack('V', 8)]]))));
check("build IFD type not parsed", "build: 0xC000 in IFD:0th points to an IFD at offset 100 that was not parsed",
      buildError(parseTIFF(tiff(false, [[0xC000, 13, 1, pack('V', 100)]]))));
check("build image data out of range", "build: 0x0111 in IFD:0th refers beyond the end of data (offset:8 length:1000)",
      buildError(parseTIFF(tiff(false, [[0x0111, 4, 1, pack('V', 8)], [0x0117, 4, 1, pack('V', 1000)]]))));
$data = layoutTIFF(false, ['0th' => [[0x014A, 4, 1, ['ifd', 'SubIFD0']]], 'SubIFD0' => [[0x0100, 4, 1, pack('V', 2)]]]);
$data .= pack('v', 0).pack('V', 0);
$data = substr_replace($data, pack('V', strlen($data) - 6), strpos($data, pack('vvVV', 0x0100, 4, 1, 2)) + 12, 4);
$tiff = parseTIFF($data);
check("SubIFD chain IFDs", ['0th', 'SubIFD0', 'SubIFD0.next1'], array_keys($tiff->IFDs));
$tiff2 = parseTIFF($tiff->build());
check("SubIFD chain build IFDs", ['0th', 'SubIFD0', 'SubIFD0.next1'], array_keys($tiff2->IFDs));
check("SubIFD chain build tag values", tagValues($tiff), tagValues($tiff2));
$tiff->addIFDRemoveList('SubIFD0.next1');
check("SubIFD chain remove", ['0th', 'SubIFD0'], array_keys(parseTIFF($tiff->build())->IFDs));
foreach ([true, false] as $bigEndian) {
    $bo = $bigEndian ? 'MM' : 'II';
    $tiff = parseTIFF(layoutTIFF($bigEndian, [
        '0th' => array_merge(page($bigEndian, 0), [[0x014A, 4, 1, ['ifd', 'SubIFD0']]]),
        'SubIFD0' => page($bigEndian, 10),
        'SubIFD0.next1' => page($bigEndian, 11),
        'SubIFD0.next2' => page($bigEndian, 12)]));
    $names = ['0th', 'SubIFD0', 'SubIFD0.next1', 'SubIFD0.next2'];
    check("$bo SubIFD chain x3 IFDs", $names, array_keys($tiff->IFDs));
    $out = $tiff->build();
    $tiff2 = parseTIFF($out);
    check("$bo SubIFD chain x3 build", [$names, tagValues($tiff), imageData($tiff), bin2hex($out)],
          [array_keys($tiff2->IFDs), tagValues($tiff2), imageData($tiff2), bin2hex($tiff2->build())]);
    $tiff->addIFDRemoveList('SubIFD0.next1');
    $tiff3 = parseTIFF($tiff->build());
    check("$bo SubIFD chain x3 remove middle", [['0th', 'SubIFD0', 'SubIFD0.next1'], [12]],
          [array_keys($tiff3->IFDs), $tiff3->IFDs['SubIFD0.next1']->tagTable[0x0100]->data]);
}

// multi-page TIFF (IFD chain 0th, 1th, 2th) with SubIFDs of each page
function page($bigEndian, $n) {
    $strip = str_repeat(chr(0x30 + $n % 10), 10 + $n);
    return [[0x0100, 3, 1, pack($bigEndian ? 'n' : 'v', $n)],
            [0x0111, 4, 1, ['data', $strip]],
            [0x0117, 4, 1, pack($bigEndian ? 'N' : 'V', strlen($strip))]];
}
foreach ([true, false] as $bigEndian) {
    $bo = $bigEndian ? 'MM' : 'II';
    $data = layoutTIFF($bigEndian, [
        '0th' => array_merge(page($bigEndian, 0), [[0x014A, 4, 1, ['ifd', 'SubIFD0']]]),
        'SubIFD0' => page($bigEndian, 10),
        '1th' => array_merge(page($bigEndian, 1), [[0x014A, 4, 2, ['ifds', ['1th.SubIFD0', '1th.SubIFD1']]]]),
        '1th.SubIFD0' => page($bigEndian, 11),
        '1th.SubIFD1' => page($bigEndian, 12),
        '2th' => array_merge(page($bigEndian, 2), [[0x014A, 4, 1, ['ifd', '2th.SubIFD0']]]),
        '2th.SubIFD0' => page($bigEndian, 13)]);
    $tiff = parseTIFF($data);
    $names = ['0th', 'SubIFD0', '1th', '1th.SubIFD0', '1th.SubIFD1', '2th', '2th.SubIFD0'];
    check("$bo 3 pages IFDs", $names, array_keys($tiff->IFDs));
    $out = $tiff->build();
    $tiff2 = parseTIFF($out);
    check("$bo 3 pages build IFDs", $names, array_keys($tiff2->IFDs));
    check("$bo 3 pages build tag values", tagValues($tiff), tagValues($tiff2));
    check("$bo 3 pages build image data", imageData($tiff), imageData($tiff2));
    check("$bo 3 pages build again identical", bin2hex($out), bin2hex($tiff2->build()));
    // IFDRemoveList: the IFD, the IFDs only it points to and the pointers are left out
    $tiff->addIFDRemoveList('1th');
    $tiff->addIFDRemoveList('2th.SubIFD0');
    $tiff3 = parseTIFF($tiff->build());
    check("$bo remove IFDs", ['0th', 'SubIFD0', '1th'], array_keys($tiff3->IFDs)); // old 2th is now 1th
    check("$bo remove IFDs page", [2], $tiff3->IFDs['1th']->tagTable[0x0100]->data);
    check("$bo remove IFDs pointer", false, isset($tiff3->IFDs['1th']->tagTable[0x014A]));
    check("$bo remove IFDs kept", tagValues($tiff)['SubIFD0'], tagValues($tiff3)['SubIFD0']);
}
$tiff = parseTIFF(layoutTIFF(false, ['0th' => [[0x014A, 4, 2, ['ifds', ['SubIFD0', 'SubIFD1']]]],
                                     'SubIFD0' => page(false, 10), 'SubIFD1' => page(false, 11)]));
$tiff->addIFDRemoveList('SubIFD0');
$tiff2 = parseTIFF($tiff->build());
check("remove one of SubIFDs", [['0th', 'SubIFD0'], 1, [11]],
      [array_keys($tiff2->IFDs), $tiff2->IFDs['0th']->tagTable[0x014A]->count, $tiff2->IFDs['SubIFD0']->tagTable[0x0100]->data]);
$tiff = parseTIFF(file_get_contents(dirname(__FILE__).'/../test/IMG_1474.jpg'));
$tiff->addIFDRemoveList('GPSInfo');
$tiff->addIFDRemoveList('NoSuchIFD');
$tiff2 = parseTIFF($tiff->build());
check("remove GPSInfo", [['0th', 'Exif'], false],
      [array_keys($tiff2->IFDs), isset($tiff2->IFDs['0th']->tagTable[0x8825])]);
$tiff->addIFDRemoveList('0th');
check("remove 0th", "build: IFD:0th can not be removed", buildError($tiff));

// 2-page TIFF whose 2nd page has Exif (with Interoperability) and GPSInfo IFDs
foreach ([true, false] as $bigEndian) {
    $bo = $bigEndian ? 'MM' : 'II';
    $s = $bigEndian ? 'n' : 'v';
    $data = layoutTIFF($bigEndian, [
        '0th' => array_merge(page($bigEndian, 0), [[0x8769, 4, 1, ['ifd', 'Exif']]]),
        'Exif' => [[0xA002, 3, 1, pack($s, 100)]],
        '1th' => array_merge(page($bigEndian, 1), [[0x8769, 4, 1, ['ifd', '1th.Exif']],
                                                    [0x8825, 4, 1, ['ifd', '1th.GPSInfo']]]),
        '1th.Exif' => [[0xA002, 3, 1, pack($s, 200)], [0xA005, 4, 1, ['ifd', '1th.Interoperability']]],
        '1th.Interoperability' => [[0x0001, 2, 4, "R98\0"]],
        '1th.GPSInfo' => [[0x0000, 1, 4, "\2\2\0\0"]]]);
    $tiff = parseTIFF($data);
    $names = ['0th', 'Exif', '1th', '1th.Exif', '1th.Interoperability', '1th.GPSInfo'];
    check("$bo page 2 Exif IFDs", $names, array_keys($tiff->IFDs));
    check("$bo page 2 Exif value", [[100], [200]],
          [$tiff->IFDs['Exif']->tagTable[0xA002]->data, $tiff->IFDs['1th.Exif']->tagTable[0xA002]->data]);
    $out = $tiff->build();
    $tiff2 = parseTIFF($out);
    check("$bo page 2 Exif build IFDs", $names, array_keys($tiff2->IFDs));
    check("$bo page 2 Exif build tag values", tagValues($tiff), tagValues($tiff2));
    check("$bo page 2 Exif build image data", imageData($tiff), imageData($tiff2));
    check("$bo page 2 Exif build again identical", bin2hex($out), bin2hex($tiff2->build()));
    $tiff->addIFDRemoveList('1th.Exif');
    check("$bo page 2 Exif removed", ['0th', 'Exif', '1th', '1th.GPSInfo'], array_keys(parseTIFF($tiff->build())->IFDs));
}

// JPEG XR (version 0x01BC) is parsed and built as is; other versions are rejected
foreach ([true, false] as $bigEndian) {
    $bo = $bigEndian ? 'MM' : 'II';
    $data = tiff($bigEndian, [[0x0100, 4, 1, pack($bigEndian ? 'N' : 'V', 640)]]);
    $jxr = substr_replace($data, pack($bigEndian ? 'n' : 'v', 0x01BC), 2, 2);
    $tiff = parseTIFF($jxr);
    check("$bo JPEG XR version", 0x01BC, $tiff->tiffVersion);
    check("$bo JPEG XR tag", [640], tagData($tiff, 0x0100));
    check("$bo JPEG XR build version", bin2hex(substr($jxr, 0, 4)), bin2hex(substr($tiff->build(), 0, 4)));
    $err = null;
    try {
        parseTIFF(substr_replace($data, pack($bigEndian ? 'n' : 'v', 0x002B), 2, 2));
    } catch (Exception $e) {
        $err = $e->getMessage();
    }
    check("$bo unknown version", 'Unknown TIFF version:0x2b', $err);
}

// the library loads its own files without include_path (Composer install)
$bitFile = stream_resolve_include_path('IO/Bit.php');
$code = 'set_include_path("/nonexistent"); require_once '.var_export($bitFile, true).';'
      . ' require_once '.var_export($root.'/IO/TIFF.php', true).'; echo class_exists("IO_TIFF") ? "ok" : "ng";';
$out = shell_exec(escapeshellarg(PHP_BINARY).' -d display_errors=stderr -r '.escapeshellarg($code).' 2>&1');
check('load without include_path', 'ok', $out);

echo "passed: $passed, failed: $failed".PHP_EOL;
exit($failed ? 1 : 0);
