<?php
/*
 * generates the synthetic test data in this directory (TIFF 6.0 / Exif 2.3)
 * usage: php tests/data/make.php
 *   every run writes the same bytes. No library code is used.
 *   tests/run.php includes this file and compares makeFiles() with the files.
 *
 * layout of the TIFF files: header, then each IFD followed by its
 * out-of-line values (tag order, word aligned), then the image data
 * (strips, JPEG thumbnail) in the order given by 'data'.
 */

$dir = dirname(__FILE__);

// value bytes of a field
function fieldBytes($bigEndian, $type, $values) {
    if (is_string($values)) { // ASCII, UNDEFINED
        return $values;
    }
    $fmt = [1 => 'C', 3 => $bigEndian ? 'n' : 'v', 4 => $bigEndian ? 'N' : 'V',
            6 => 'c', 8 => $bigEndian ? 'n' : 'v', 9 => $bigEndian ? 'N' : 'V',
            11 => $bigEndian ? 'G' : 'g', 12 => $bigEndian ? 'E' : 'e', 13 => $bigEndian ? 'N' : 'V'];
    $l = $bigEndian ? 'N' : 'V';
    $out = '';
    foreach ($values as $v) {
        if ($type === 5 || $type === 10) { // RATIONAL, SRATIONAL: [numerator, denominator]
            $out .= pack($l, $v[0] & 0xffffffff).pack($l, $v[1] & 0xffffffff);
        } else if ($type === 8) {
            $out .= pack($fmt[8], $v & 0xffff);
        } else if ($type === 9) {
            $out .= pack($fmt[9], $v & 0xffffffff);
        } else {
            $out .= pack($fmt[$type], $v);
        }
    }
    return $out;
}

/*
 * $ifds: [name => ['next' => name or null, 'tags' => [[tag, type, values], ...]]]
 *   values: array / string, or ['ifd', name] (one IFD offset, LONG),
 *   ['ifds', [name, ...]] (IFD offsets), ['data', [bytes, ...]] (offsets to image data)
 * $dataOrder: IFD names, the order of the image data at the end
 */
function makeTIFF($bigEndian, $version, $ifds, $dataOrder) {
    $s = $bigEndian ? 'n' : 'v';
    $l = $bigEndian ? 'N' : 'V';
    $count = function ($tag) {
        list($tagNo, $type, $values) = $tag;
        if (is_string($values)) {
            return strlen($values);
        }
        if (isset($values[0]) && is_string($values[0])) {
            return ($values[0] === 'ifd') ? 1 : count($values[1]);
        }
        return count($values);
    };
    $size = function ($tag) use ($count) {
        $unit = [1 => 1, 2 => 1, 3 => 2, 4 => 4, 5 => 8, 6 => 1, 7 => 1,
                 8 => 2, 9 => 4, 10 => 8, 11 => 4, 12 => 8, 13 => 4];
        return $unit[$tag[1]] * $count($tag);
    };
    // layout
    $offset = 8;
    $ifdOffsets = [];
    $valueOffsets = [];
    foreach ($ifds as $name => $ifd) {
        $offset += $offset % 2;
        $ifdOffsets[$name] = $offset;
        $offset += 2 + 12 * count($ifd['tags']) + 4;
        foreach ($ifd['tags'] as $k => $tag) {
            if ($size($tag) > 4) {
                $offset += $offset % 2;
                $valueOffsets[$name][$k] = $offset;
                $offset += $size($tag);
            }
        }
    }
    $dataOffsets = [];
    foreach ($dataOrder as $name) {
        foreach ($ifds[$name]['tags'] as $k => $tag) {
            if (is_array($tag[2]) && isset($tag[2][0]) && $tag[2][0] === 'data') {
                foreach ($tag[2][1] as $bytes) {
                    $offset += $offset % 2;
                    $dataOffsets[$name][$k][] = $offset;
                    $offset += strlen($bytes);
                }
            }
        }
    }
    // write
    $out = ($bigEndian ? "MM" : "II").pack($s, $version).pack($l, $ifdOffsets[array_keys($ifds)[0]]);
    $pad = function () use (&$out) {
        if (strlen($out) % 2) {
            $out .= "\0";
        }
    };
    foreach ($ifds as $name => $ifd) {
        $pad();
        $out .= pack($s, count($ifd['tags']));
        $values = [];
        foreach ($ifd['tags'] as $k => $tag) {
            list($tagNo, $type, $v) = $tag;
            if (is_array($v) && isset($v[0]) && $v[0] === 'ifd') {
                $v = [$ifdOffsets[$v[1]]];
            } else if (is_array($v) && isset($v[0]) && $v[0] === 'ifds') {
                $v = array_map(function ($n) use ($ifdOffsets) { return $ifdOffsets[$n]; }, $v[1]);
            } else if (is_array($v) && isset($v[0]) && $v[0] === 'data') {
                $v = $dataOffsets[$name][$k];
            }
            $bytes = fieldBytes($bigEndian, $type, $v);
            $out .= pack($s, $tagNo).pack($s, $type).pack($l, $count($tag));
            if (isset($valueOffsets[$name][$k])) {
                $out .= pack($l, $valueOffsets[$name][$k]);
                $values[] = $bytes;
            } else {
                $out .= str_pad($bytes, 4, "\0");
            }
        }
        $out .= pack($l, ($ifd['next'] === null) ? 0 : $ifdOffsets[$ifd['next']]);
        foreach ($values as $bytes) {
            $pad();
            $out .= $bytes;
        }
    }
    foreach ($dataOrder as $name) {
        foreach ($ifds[$name]['tags'] as $k => $tag) {
            if (is_array($tag[2]) && isset($tag[2][0]) && $tag[2][0] === 'data') {
                foreach ($tag[2][1] as $bytes) {
                    $pad();
                    $out .= $bytes;
                }
            }
        }
    }
    if (strlen($out) !== $offset) {
        throw new Exception("layout error");
    }
    return $out;
}

// strips of an RGB 8bit image, width x height, rowsPerStrip
function strips($width, $height, $rowsPerStrip, $seed) {
    $list = [];
    for ($y = 0 ; $y < $height ; $y += $rowsPerStrip) {
        $rows = min($rowsPerStrip, $height - $y);
        $bytes = '';
        for ($i = 0 ; $i < $width * $rows * 3 ; $i++) {
            $bytes .= chr(($seed * 31 + $y * 7 + $i) & 0xff);
        }
        $list[] = $bytes;
    }
    return $list;
}

function rgbTags($width, $height, $rowsPerStrip, $seed, $subfileType) {
    $strips = strips($width, $height, $rowsPerStrip, $seed);
    return [[0x00FE, 4, [$subfileType]],             // NewSubfileType
            [0x0100, 3, [$width]],                   // ImageWidth
            [0x0101, 4, [$height]],                  // ImageLength
            [0x0102, 3, [8, 8, 8]],                  // BitsPerSample (out-of-line, 6 bytes)
            [0x0103, 3, [1]],                        // Compression: none
            [0x0106, 3, [2]],                        // PhotometricInterpretation: RGB
            [0x0111, 4, ['data', $strips]],          // StripOffsets
            [0x0115, 3, [3]],                        // SamplesPerPixel
            [0x0116, 3, [$rowsPerStrip]],            // RowsPerStrip
            [0x0117, 4, array_map('strlen', $strips)]]; // StripByteCounts
}

/*
 * all.tif (MM / II): 3 pages (0th, 1th with a JPEG thumbnail, 2th),
 * SubIFDs (IFD type, 2 of them, SubIFD0 followed by SubIFD0.next1),
 * Exif (with Interoperability) and GPS IFDs, every field type 1-13
 */
$thumb = "\xff\xd8\xff\xd9thumb"; // 9 bytes, odd

function jpegSegment($marker, $payload) {
    return "\xff".chr($marker).pack('n', strlen($payload) + 2).$payload;
}

function allTIFF($bigEndian) {
    global $thumb;
    $tags0 = rgbTags(4, 3, 2, 0, 0);
    array_splice($tags0, 6, 0, [[0x010E, 2, "synthetic all types\0"], // ImageDescription (20)
                                [0x010F, 2, "IO_TIFF\0"],             // Make (8)
                                [0x0110, 2, "t\0"]]);                 // Model (2, inline)
    $tags0 = array_merge($tags0, [
        [0x011A, 5, [[72, 1]]],                        // XResolution
        [0x011B, 5, [[300, 4]]],                       // YResolution
        [0x0128, 3, [2]],                              // ResolutionUnit: inch
        [0x014A, 13, ['ifds', ['SubIFD0', 'SubIFD1']]], // SubIFDs (IFD type, out-of-line)
        [0x8769, 4, ['ifd', 'Exif']],
        [0x8825, 4, ['ifd', 'GPSInfo']],
        [0xC000, 1, [0, 127, 255]],                    // BYTE x3 (inline)
        [0xC001, 1, [1, 2, 3, 4, 5]],                  // BYTE x5 (out-of-line, odd)
        [0xC002, 6, [-128, -1, 127]],                  // SBYTE
        [0xC003, 7, "a\0b"],                           // UNDEFINED (inline)
        [0xC004, 8, [-1, -32768, 32767]],              // SSHORT (out-of-line)
        [0xC005, 9, [-2147483648, 2147483647]],        // SLONG
        [0xC006, 10, [[-1, 3], [5, -7]]],              // SRATIONAL
        [0xC007, 11, [1.5]],                           // FLOAT (inline)
        [0xC008, 11, [0.25, -2.0]],                    // FLOAT x2
        [0xC009, 12, [-0.125]],                        // DOUBLE
        [0xC00A, 13, [0]],                             // IFD (null pointer)
        [0xC00B, 3, [0xFFFF, 0]],                      // SHORT x2 (inline, 4 bytes)
        [0xC00C, 4, [0xFFFFFFFF]],                     // LONG max
        [0xC00D, 2, "x"],                              // ASCII without NUL
        ]);
    $tags1 = [[0x00FE, 4, [1]],
              [0x0100, 3, [2]],
              [0x0101, 3, [2]],
              [0x0103, 3, [6]],                        // Compression: JPEG
              [0x0201, 4, ['data', [$thumb]]],         // JPEGInterchangeFormat
              [0x0202, 4, [strlen($thumb)]]];          // JPEGInterchangeFormatLength
    $ifds = [
        '0th' => ['next' => '1th', 'tags' => $tags0],
        'SubIFD0' => ['next' => 'SubIFD0.next1', 'tags' => rgbTags(2, 1, 1, 10, 1)],
        'SubIFD0.next1' => ['next' => null, 'tags' => [[0x00FE, 4, [1]], [0x0100, 3, [1]]]],
        'SubIFD1' => ['next' => null, 'tags' => rgbTags(1, 2, 2, 11, 1)],
        'Exif' => ['next' => null, 'tags' => [
            [0x9000, 7, "0232"],                       // ExifVersion
            [0x9003, 2, "2026:11:28 12:34:56\0"],      // DateTimeOriginal
            [0x927C, 7, "MAKER\0\1"],                  // MakerNote (7, odd)
            [0xA002, 4, [4]],                          // PixelXDimension
            [0xA003, 4, [3]],                          // PixelYDimension
            [0xA005, 4, ['ifd', 'Interoperability']]]],
        'Interoperability' => ['next' => null, 'tags' => [
            [0x0001, 2, "R98\0"],                      // InteroperabilityIndex
            [0x0002, 7, "0100"]]],                     // InteroperabilityVersion
        'GPSInfo' => ['next' => null, 'tags' => [
            [0x0000, 1, [2, 3, 0, 0]],                 // GPSVersionID
            [0x0001, 2, "N\0"],                        // GPSLatitudeRef
            [0x0002, 5, [[35, 1], [40, 1], [1234, 100]]], // GPSLatitude
            [0x0005, 1, [0]],                          // GPSAltitudeRef
            [0x0006, 5, [[100, 1]]]]],                 // GPSAltitude
        '1th' => ['next' => '2th', 'tags' => $tags1],
        '2th' => ['next' => null, 'tags' => array_merge(rgbTags(3, 5, 2, 2, 2),
                                                        [[0xC010, 3, range(0, 39)]])], // 40 values (dump omits)
        ];
    return makeTIFF($bigEndian, 0x2A, $ifds, ['0th', '1th', '2th', 'SubIFD0', 'SubIFD1']);
}

function makeFiles() {
    $files = [];
    $files['all-mm.tif'] = allTIFF(true);
    $files['all-ii.tif'] = allTIFF(false);

    // Exif (APP1 payload): "Exif\0\0" + TIFF (II) with Exif and GPS IFDs
    $exifTIFF = makeTIFF(false, 0x2A, [
        '0th' => ['next' => null, 'tags' => [
            [0x010F, 2, "Maker\0"],
            [0x0112, 3, [6]],                              // Orientation
            [0x8769, 4, ['ifd', 'Exif']],
            [0x8825, 4, ['ifd', 'GPSInfo']]]],
        'Exif' => ['next' => null, 'tags' => [[0x9000, 7, "0230"], [0xA001, 3, [1]]]],
        'GPSInfo' => ['next' => null, 'tags' => [[0x0000, 1, [2, 2, 0, 0]]]],
        ], []);
    $files['exif-ii.exif'] = "Exif\0\0".$exifTIFF;

    // JPEG: SOI, APP0 (JFIF), APP1 (XMP), APP1 (Exif), DQT, SOS, EOI
    $files['exif.jpg'] = "\xff\xd8"
        .jpegSegment(0xE0, "JFIF\0\x01\x02\0\0\x01\0\x01\0\0")
        .jpegSegment(0xE1, "http://ns.adobe.com/xap/1.0/\0<x:xmpmeta/>")
        .jpegSegment(0xE1, "Exif\0\0".$exifTIFF)
        .jpegSegment(0xDB, "\0".str_repeat("\x01", 64))
        .jpegSegment(0xDA, "\x01\x01\x00\x00\x3f\x00")."\x00\x00"
        ."\xff\xd9";

    // truncated in the middle of the IFD entries of 0th
    $files['truncated.tif'] = substr($files['all-mm.tif'], 0, 8 + 2 + 12 * 3 + 5);

    return $files;
}

if (realpath($_SERVER['SCRIPT_FILENAME']) === realpath(__FILE__)) {
    foreach (makeFiles() as $name => $data) {
        file_put_contents("$dir/$name", $data);
    }
}
