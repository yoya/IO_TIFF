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

/*
 * synthetic test data (tests/data, made by tests/data/make.php)
 */
function checkThrows($name, $pattern, $func) {
    try {
        $func();
        check($name, "exception matching $pattern", 'no exception');
    } catch (Exception $e) {
        check($name, 1, preg_match($pattern, $e->getMessage()));
    }
}

// runs php with the same include_path; [exit status, stdout, stderr] (exit -1 on timeout)
function runPHP($args, $timeout = 60) {
    $cmd = array_merge([PHP_BINARY, '-d', 'include_path='.get_include_path(), '-d', 'error_reporting=E_ALL',
                        '-d', 'display_errors=stderr', '-d', 'log_errors=0'], $args);
    $proc = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, dirname(dirname(__FILE__)));
    stream_set_blocking($pipes[1], false);
    stream_set_blocking($pipes[2], false);
    $out = $err = '';
    $start = microtime(true);
    while (true) {
        $out .= stream_get_contents($pipes[1]);
        $err .= stream_get_contents($pipes[2]);
        $status = proc_get_status($proc);
        if (! $status['running']) {
            $out .= stream_get_contents($pipes[1]);
            $err .= stream_get_contents($pipes[2]);
            proc_close($proc);
            return [$status['exitcode'], $out, $err];
        }
        if (microtime(true) - $start > $timeout) {
            proc_terminate($proc, 9);
            proc_close($proc);
            return [-1, $out, $err."timeout"];
        }
        usleep(10000);
    }
}

$dataDir = dirname(__FILE__).'/data';
require_once $dataDir.'/make.php';

// the files are up to date (make.php writes the same bytes)
$madeFiles = makeFiles();
foreach ($madeFiles as $name => $bytes) {
    check("data $name is made by make.php", md5($bytes), md5_file("$dataDir/$name"));
}
$names = array_keys($madeFiles);
sort($names);
check("data files", $names, array_values(array_diff(array_map('basename', glob("$dataDir/*")), ['make.php'])));
$madeFiles = array_keys($madeFiles);

// parse: every field type and IFD of all-mm.tif / all-ii.tif
foreach (['MM' => 'all-mm.tif', 'II' => 'all-ii.tif'] as $bo => $file) {
    $data = file_get_contents("$dataDir/$file");
    $tiff = parseTIFF($data);
    $IFDs = $tiff->IFDs;
    check("$file byte order", ($bo === 'MM') ? 1 : 2, $tiff->byteOrder);
    check("$file version", 0x2A, $tiff->tiffVersion);
    check("$file IFDs", ['0th', 'SubIFD0', 'SubIFD0.next1', 'SubIFD1', 'Exif', 'Interoperability', 'GPSInfo', '1th', '2th'],
          array_keys($IFDs));
    $t = $IFDs['0th']->tagTable;
    $expect = [0x00FE => [4, 1, [0]], 0x0100 => [3, 1, [4]], 0x0101 => [4, 1, [3]], 0x0102 => [3, 3, [8, 8, 8]],
               0x0103 => [3, 1, [1]], 0x0106 => [3, 1, [2]], 0x010E => [2, 20, "synthetic all types\0"],
               0x010F => [2, 8, "IO_TIFF\0"], 0x0110 => [2, 2, "t\0"], 0x0115 => [3, 1, [3]], 0x0116 => [3, 1, [2]],
               0x0117 => [4, 2, [24, 12]], 0x011A => [5, 1, [[72, 1]]], 0x011B => [5, 1, [[300, 4]]],
               0x0128 => [3, 1, [2]], 0xC000 => [1, 3, [0, 127, 255]], 0xC001 => [1, 5, [1, 2, 3, 4, 5]],
               0xC002 => [6, 3, [-128, -1, 127]], 0xC003 => [7, 3, "a\0b"], 0xC004 => [8, 3, [-1, -32768, 32767]],
               0xC005 => [9, 2, [-2147483648, 2147483647]], 0xC006 => [10, 2, [[-1, 3], [5, -7]]],
               0xC007 => [11, 1, [1.5]], 0xC008 => [11, 2, [0.25, -2.0]], 0xC009 => [12, 1, [-0.125]],
               0xC00A => [13, 1, [0]], 0xC00B => [3, 2, [0xFFFF, 0]], 0xC00C => [4, 1, [0xFFFFFFFF]],
               0xC00D => [2, 1, "x"]];
    foreach ($expect as $tagNo => $e) {
        check(sprintf("$file 0th 0x%04X", $tagNo), $e, [$t[$tagNo]->type, $t[$tagNo]->count, $t[$tagNo]->data]);
    }
    check("$file 0th tags", 33, count($t));
    $tagNos = array_merge(array_keys($expect), [0x0111, 0x014A, 0x8769, 0x8825]);
    sort($tagNos);
    check("$file 0th tag order", $tagNos, array_keys($t));
    check("$file 0th inline value has no offset", [null, null, null], [$t[0xC000]->offset, $t[0xC003]->offset, $t[0xC007]->offset]);
    check("$file 0th SubIFDs", [13, 2, [$IFDs['SubIFD0']->baseOffset, $IFDs['SubIFD1']->baseOffset]],
          [$t[0x014A]->type, $t[0x014A]->count, $t[0x014A]->data]);
    check("$file 0th Exif / GPS pointers", [[null, $IFDs['Exif']->baseOffset], [null, $IFDs['GPSInfo']->baseOffset]],
          [[$t[0x8769]->data, $t[0x8769]->offset], [$t[0x8825]->data, $t[0x8825]->offset]]);
    // image data
    $stripData = function ($ifd) use ($tiff) {
        $list = [];
        foreach ($ifd->tagTable[0x0111]->data as $i => $offset) {
            $list []= substr($tiff->tiffData, $offset, $ifd->tagTable[0x0117]->data[$i]);
        }
        return $list;
    };
    check("$file 0th strips", strips(4, 3, 2, 0), $stripData($IFDs['0th']));
    check("$file SubIFD0", [[1], [2], [1], strips(2, 1, 1, 10)],
          [$IFDs['SubIFD0']->tagTable[0x00FE]->data, $IFDs['SubIFD0']->tagTable[0x0100]->data,
           $IFDs['SubIFD0']->tagTable[0x0101]->data, $stripData($IFDs['SubIFD0'])]);
    check("$file SubIFD0.next1", [0x00FE => [1], 0x0100 => [1]],
          array_map(function ($tag) { return $tag->data; }, $IFDs['SubIFD0.next1']->tagTable));
    check("$file SubIFD1", [[1], [2], strips(1, 2, 2, 11)],
          [$IFDs['SubIFD1']->tagTable[0x0100]->data, $IFDs['SubIFD1']->tagTable[0x0101]->data, $stripData($IFDs['SubIFD1'])]);
    $e = $IFDs['Exif']->tagTable;
    check("$file Exif", ["0232", "2026:11:28 12:34:56\0", [7, 7, "MAKER\0\1"], [4], [3], $IFDs['Interoperability']->baseOffset],
          [$e[0x9000]->data, $e[0x9003]->data, [$e[0x927C]->type, $e[0x927C]->count, $e[0x927C]->data],
           $e[0xA002]->data, $e[0xA003]->data, $e[0xA005]->offset]);
    check("$file Interoperability", ["R98\0", "0100"],
          [$IFDs['Interoperability']->tagTable[0x0001]->data, $IFDs['Interoperability']->tagTable[0x0002]->data]);
    $g = $IFDs['GPSInfo']->tagTable;
    check("$file GPSInfo", [[2, 3, 0, 0], "N\0", [[35, 1], [40, 1], [1234, 100]], [0], [[100, 1]]],
          [$g[0x0000]->data, $g[0x0001]->data, $g[0x0002]->data, $g[0x0005]->data, $g[0x0006]->data]);
    $t1 = $IFDs['1th']->tagTable;
    check("$file 1th JPEG thumbnail", [[6], [9], $thumb],
          [$t1[0x0103]->data, $t1[0x0202]->data, substr($data, $t1[0x0201]->data[0], $t1[0x0202]->data[0])]);
    $t2 = $IFDs['2th']->tagTable;
    check("$file 2th", [[3], [5], [18, 18, 9], strips(3, 5, 2, 2), [3, 40, range(0, 39)]],
          [$t2[0x0100]->data, $t2[0x0101]->data, $t2[0x0117]->data, $stripData($IFDs['2th']),
           [$t2[0xC010]->type, $t2[0xC010]->count, $t2[0xC010]->data]]);
    $aligned = true;
    foreach ($IFDs as $ifd) {
        $aligned = $aligned && ($ifd->baseOffset % 2 === 0);
    }
    check("$file IFDs word aligned", true, $aligned);
    // build(): the files are in build()'s layout, so the output is the same bytes
    check("$file build identical", md5($data), md5($tiff->build()));
}
check("MM and II same values", tagValues(parseTIFF(file_get_contents("$dataDir/all-mm.tif"))),
      tagValues(parseTIFF(file_get_contents("$dataDir/all-ii.tif"))));

// Exif and JPEG input
$exifTIFF = substr(file_get_contents("$dataDir/exif-ii.exif"), 6);
foreach (['exif-ii.exif', 'exif.jpg'] as $file) {
    $tiff = parseTIFF(file_get_contents("$dataDir/$file"));
    check("$file tiffData", md5($exifTIFF), md5($tiff->tiffData));
    check("$file IFDs", ['0th', 'Exif', 'GPSInfo'], array_keys($tiff->IFDs));
    check("$file values", ["Maker\0", [6], "0230", [1], [2, 2, 0, 0]],
          [$tiff->IFDs['0th']->tagTable[0x010F]->data, $tiff->IFDs['0th']->tagTable[0x0112]->data,
           $tiff->IFDs['Exif']->tagTable[0x9000]->data, $tiff->IFDs['Exif']->tagTable[0xA001]->data,
           $tiff->IFDs['GPSInfo']->tagTable[0x0000]->data]);
    check("$file build identical (TIFF part)", md5($exifTIFF), md5($tiff->build()));
}

// edit: change, add and remove
$tiff = parseTIFF(file_get_contents("$dataDir/exif-ii.exif"));
$tiff->IFDs['0th']->tagTable[0x0112]->data = [8];
$tiff->IFDs['0th']->tagTable[0x013B] = IO_TIFF_Tag::Factory(2, 0, null, "", 2);
$tiff->IFDs['0th']->tagTable[0x013B]->data = "Artist name\0";
$tiff->IFDs['Exif']->tagTable[0xA002] = IO_TIFF_Tag::Factory(4, 1, null, pack('V', 1234), 2);
unset($tiff->IFDs['Exif']->tagTable[0xA001]);
$tiff->addIFDRemoveList('GPSInfo');
$tiff2 = parseTIFF($tiff->build());
check("edit IFDs", ['0th', 'Exif'], array_keys($tiff2->IFDs));
check("edit 0th tags", [0x010F, 0x0112, 0x013B, 0x8769], array_keys($tiff2->IFDs['0th']->tagTable));
check("edit values", [[8], [2, 12, "Artist name\0"], [0x9000, 0xA002], [1234]],
      [$tiff2->IFDs['0th']->tagTable[0x0112]->data,
       [$tiff2->IFDs['0th']->tagTable[0x013B]->type, $tiff2->IFDs['0th']->tagTable[0x013B]->count,
        $tiff2->IFDs['0th']->tagTable[0x013B]->data],
       array_keys($tiff2->IFDs['Exif']->tagTable), $tiff2->IFDs['Exif']->tagTable[0xA002]->data]);
$tiff = parseTIFF(file_get_contents("$dataDir/all-ii.tif"));
$tiff->addIFDRemoveList('1th');
$tiff->addIFDRemoveList('SubIFD1');
$tiff->addIFDRemoveList('Interoperability');
$tiff2 = parseTIFF($tiff->build());
check("all-ii.tif remove IFDs", ['0th', 'SubIFD0', 'SubIFD0.next1', 'Exif', 'GPSInfo', '1th'], array_keys($tiff2->IFDs));
check("all-ii.tif remove IFDs values", [[1, [$tiff2->IFDs['SubIFD0']->baseOffset]], false, [3], strips(3, 5, 2, 2)[2]],
      [[$tiff2->IFDs['0th']->tagTable[0x014A]->count, $tiff2->IFDs['0th']->tagTable[0x014A]->data],
       isset($tiff2->IFDs['Exif']->tagTable[0xA005]), $tiff2->IFDs['1th']->tagTable[0x0100]->data,
       substr($tiff2->tiffData, $tiff2->IFDs['1th']->tagTable[0x0111]->data[2], 9)]);

// dump(): no warnings / notices with every option
$warnings = [];
set_error_handler(function ($errno, $errstr, $errfile, $errline) use (&$warnings) {
    $warnings []= "$errstr ($errfile:$errline)";
    return true;
});
$dumps = [];
foreach (array_diff($madeFiles, ['truncated.tif']) as $file) {
    foreach ([[], ['name' => true], ['hexdump' => true], ['omit' => true], ['name' => true, 'hexdump' => true, 'omit' => true]] as $opts) {
        list($out, $err) = dumpTIFF(parseTIFF(file_get_contents("$dataDir/$file")), $opts);
        $dumps[$file][json_encode($opts)] = $out;
        check("$file dump ".json_encode($opts), [null, 1], [$err, substr_count($out, "IFD:0th\n")]);
    }
}
restore_error_handler();
check("dump no warnings", [], $warnings);
$out = $dumps['all-mm.tif']['{"name":true}'];
foreach (["ByteOrder:MM:(BigEndian)\nTIFFVersion:0x002A\nIFD:0th\n",
          "0x0100(ImageWidth): Type:SHORT Count:1 Data: [0]4\n",
          "0xC000((Unknown)): Type:BYTE Count:3 Data: [0]0 [1]127 [2]255\n",
          "0xC002((Unknown)): Type:SBYTE Count:3 Data: [0]-128 [1]-1 [2]127\n",
          "0xC007((Unknown)): Type:FLOAT Count:1 Data: [0]1.5\n",
          "0xC00A((Unknown)): Type:IFD Count:1 Data: [0]0\n",
          "0xC00C((Unknown)): Type:LONG Count:1 Data: [0]4294967295\n",
          "0xA002(PixelXDimension): Type:LONG Count:1 Data: [0]4\n",
          "0x0000(GPSVersionID): Type:BYTE Count:4 Data: [0]2 [1]3 [2]0 [3]0\n"] as $line) {
    check("all-mm.tif dump has ".json_encode($line), 1, substr_count($out, $line));
}
check("all-mm.tif dump SRATIONAL", 1, preg_match('/^ +0xC006\(\(Unknown\)\): Type:SRATIONAL Count:2 Offset:\d+ Data: \[0\]-1\/3=-0\.333+\d* \[1\]5\/-7=-0\.714285\d*$/m', $out));
check("all-mm.tif dump IFD names", ['0th', 'SubIFD0', 'SubIFD0.next1', 'SubIFD1', 'Exif', 'Interoperability', 'GPSInfo', '1th', '2th'],
      preg_match_all('/^IFD:(.*)$/m', $out, $m) ? $m[1] : null);
check("all-ii.tif dump", 1, substr_count($dumps['all-ii.tif']['[]'], "ByteOrder:II(LittleEndian)\n"));
check("MM and II dump the same tags", preg_replace('/^ByteOrder.*\n/', '', $dumps['all-mm.tif']['[]']),
      preg_replace('/^ByteOrder.*\n/', '', $dumps['all-ii.tif']['[]']));
check("dump all values", 1, preg_match('/ \[16\]16 \[17\]17 .* \[39\]39$/m', $dumps['all-mm.tif']['[]']));
check("dump omit", 1, preg_match('/ \[16\]16 \.\.\. \[24\]24 .* \[39\]39$/m', $dumps['all-mm.tif']['{"omit":true}']));
$hex = $dumps['all-mm.tif']['{"hexdump":true}'];
check("dump hexdump header", 1, preg_match('/^0x00000000 +4d 4d 00 2a 00 00 00 08 /m', $hex));
check("dump hexdump image data at the end", 1, preg_match('/\(useless scape\)\n(.*\n)*\z/', $hex));

// broken input
checkThrows("truncated.tif", '/getData|getUI|getSHORT|</', function () use ($dataDir) {
    parseTIFF(file_get_contents("$dataDir/truncated.tif"));
});
$data = file_get_contents("$dataDir/all-ii.tif");
checkThrows("unknown head", '/^Unknown head 6 byte/', function () use ($data) { parseTIFF("XX".substr($data, 2)); });
checkThrows("empty input", '/^Unknown head 6 byte/', function () { parseTIFF(""); });
checkThrows("header only", '/./', function () use ($data) { parseTIFF(substr($data, 0, 6)); });
checkThrows("0th offset beyond the end", '/./', function () use ($data) {
    parseTIFF(substr_replace($data, pack('V', 0x7fffffff), 4, 4));
});
// an unknown field type (of the first entry): parse keeps the 4-byte value field, build refuses
$unknown = substr_replace($data, pack('v', 14), 8 + 2 + 2, 2);
$tiff = parseTIFF($unknown);
$tagNo = unpack('v', substr($data, 8 + 2, 2))[1];
$tag = $tiff->IFDs['0th']->tagTable[$tagNo];
check("unknown field type: parsed", [14, null, null, substr($data, 8 + 2 + 8, 4)],
      [$tag->type, $tag->offset, $tag->data, $tag->raw]);
check("unknown field type: other IFDs", array_keys(parseTIFF($data)->IFDs), array_keys($tiff->IFDs));
list($out, $err) = dumpTIFF($tiff, []);
check("unknown field type: dump", [null, 1], [$err, preg_match('/Type:\(Unknown:14\) Count:\d+ Raw:[0-9a-f]{8}$/m', $out)]);
check("unknown field type: build", sprintf('build: 0x%04X in IFD:0th has an unknown type 14 (not supported)', $tagNo), buildError($tiff));
checkThrows("entry count beyond the end", '/./', function () use ($data) {
    parseTIFF(substr_replace($data, pack('v', 0xFFFF), 8, 2));
});
checkThrows("value offset beyond the end", '/./', function () use ($data) { // BitsPerSample (4th entry)
    parseTIFF(substr_replace($data, pack('V', strlen($data)), 8 + 2 + 12 * 3 + 8, 4));
});
$tiff = parseTIFF(substr_replace($data, pack('V', strlen($data)), // next IFD offset of 0th beyond the end
                               8 + 2 + 12 * 33, 4));
check("next IFD offset beyond the end ends the chain", ['0th', 'SubIFD0', 'SubIFD0.next1', 'SubIFD1', 'Exif', 'Interoperability', 'GPSInfo'],
      array_keys($tiff->IFDs));
$jpeg = file_get_contents("$dataDir/exif.jpg");
checkThrows("JPEG without Exif", '/./', function () use ($jpeg) {
    parseTIFF(str_replace("Exif\0\0", "Exix\0\0", $jpeg));
});

// every truncation of the files: an exception or a result, no warnings, no hang
$code = <<<'CODE'
require_once 'IO/TIFF.php';
set_error_handler(function ($no, $str, $file, $line) { fwrite(STDERR, "WARNING: $str ($file:$line)\n"); return true; });
$data = file_get_contents($argv[1]);
$lastThrow = -1;
for ($len = 0 ; $len < strlen($data) ; $len++) {
    $tiff = new IO_TIFF();
    try {
        $tiff->parse(substr($data, 0, $len));
    } catch (Exception $e) {
        $lastThrow = $len;
        continue;
    }
    ob_start();
    $tiff->dump(['hexdump' => true, 'name' => true]);
    ob_end_clean();
    try {
        $tiff->build();
    } catch (Exception $e) {
    }
}
echo "lastThrow:$lastThrow\n";
CODE;
foreach (array_diff($madeFiles, ['truncated.tif']) as $file) {
    list($status, $out, $err) = runPHP(['-r', $code, "$dataDir/$file"]);
    check("$file truncations", [0, ''], [$status, $err]);
    check("$file truncations no warnings", 0, substr_count($out, "WARNING"));
    $lastThrow = preg_match('/lastThrow:(-?\d+)/', $out, $m) ? (int) $m[1] : null;
    if (substr($file, 0, 3) === 'all') {
        // cut before the 1th IFD: some IFD or value of 0th is missing
        $tiff = parseTIFF(file_get_contents("$dataDir/$file"));
        check("$file truncations before 1th throw", true, $tiff->IFDs['1th']->baseOffset - 1 <= $lastThrow);
    }
}

// sample/tiffdump.php
foreach (array_merge(array_diff($madeFiles, ['truncated.tif']), glob(dirname(__FILE__).'/../test/*')) as $file) {
    $path = (strpos($file, '/') === false) ? "$dataDir/$file" : $file;
    // the hexdump of the large tracked files (whole image data) takes long
    $optsList = (filesize($path) < 1000000) ? [[], ['-n'], ['-h'], ['-O'], ['-n', '-h', '-O']] : [['-n', '-O']];
    foreach ($optsList as $opts) {
        list($status, $out, $err) = runPHP(array_merge(['sample/tiffdump.php', '-f', $path], $opts));
        check("tiffdump ".basename($path)." ".implode(' ', $opts), [0, '', 1],
              [$status, $err, substr_count($out, "IFD:0th\n")]);
    }
}
list($status, $out, $err) = runPHP(['sample/tiffdump.php', '-f', "$dataDir/exif.jpg"]);
check("tiffdump JPEG", 0, strpos($out, "JPEG Format:\nExif Format:\nByteOrder:II(LittleEndian)\n"));
list($status, $out, $err) = runPHP(['sample/tiffdump.php']);
check("tiffdump usage", [1, ''], [$status, $out]);
list($status, $out, $err) = runPHP(['sample/tiffdump.php', '-f', "$dataDir/truncated.tif"]);
check("tiffdump truncated fails", true, $status > 0);

// TIFF 6.0 baseline tags that were missing from the name table
check("tag name FillOrder", "FillOrder", IO_TIFF_Tag::getTagName(0x010A));
check("tag name PageNumber", "PageNumber", IO_TIFF_Tag::getTagName(0x0129));
check("tag name NewSubfileType", "NewSubfileType", IO_TIFF_Tag::getTagName(0x00FE));
check("tag name Predictor", "Predictor", IO_TIFF_Tag::getTagName(0x013D));
check("tag name ColorMap", "ColorMap", IO_TIFF_Tag::getTagName(0x0140));
check("tag name TileOffsets", "TileOffsets", IO_TIFF_Tag::getTagName(0x0144));
check("tag name ExtraSamples", "ExtraSamples", IO_TIFF_Tag::getTagName(0x0152));
check("tag name SampleFormat", "SampleFormat", IO_TIFF_Tag::getTagName(0x0153));
check("tag name JPEGACTables", "JPEGACTables", IO_TIFF_Tag::getTagName(0x0209));

// Exif 3.0 UTF-8: count bytes including NUL, not characters.
foreach ([true, false] as $bigEndian) {
    $bo = $bigEndian ? 'MM' : 'II';
    $text = "猫\0";
    $image = parseTIFF(tiff($bigEndian, [[0x010E, 129, strlen($text), $text]]));
    $tag = $image->IFDs['0th']->tagTable[0x010E];
    check("$bo UTF-8 inline", [129, 4, $text], [$tag->type, $tag->count, $tag->data]);
    $tag->data = "日本語\0";
    $copy = parseTIFF($image->build());
    $tag = $copy->IFDs['0th']->tagTable[0x010E];
    check("$bo UTF-8 external", [129, 10, "日本語\0"], [$tag->type, $tag->count, $tag->data]);
    ob_start();
    $copy->dump();
    check("$bo UTF-8 dump", true, strpos(ob_get_clean(), 'Type:UTF-8 Count:10') !== false);
}

// tag names of Exif 2.31, 2.32, 3.0 and GPS 0x0015/0x0016
$names = [];
foreach ([0x9010, 0x9012, 0x9400, 0x9405, 0xA436, 0xA43C, 0xA460, 0xA462, 0x0015, 0x0016] as $tagNo) {
    $names []= IO_TIFF_Tag::getTagName($tagNo);
}
check("tag names Exif 2.31-3.0 and GPS", ['OffsetTime', 'OffsetTimeDigitized', 'Temperature', 'CameraElevationAngle',
      'ImageTitle', 'MetadataEditingSoftware', 'CompositeImage', 'SourceExposureTimesOfCompositeImage',
      'GPSDestLongitudeRef', 'GPSDestLongitude'], $names);

echo "passed: $passed, failed: $failed".PHP_EOL;
exit($failed ? 1 : 0);
