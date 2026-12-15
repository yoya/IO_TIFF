IO_TIFF
=======

日本語版: [README.md](README.md)

A library for parsing, dumping and writing the TIFF structure (IFDs and tags).
It reads TIFF and the formats that contain TIFF: Exif (`Exif\0\0` followed by TIFF), JPEG (the Exif in APP1) and DNG. It also reads JPEG XR (the TIFF structure with version 0x01BC).
It requires IO_Bit. Not limited in use, free to copy and modify under the MIT license.
Please contact me if it does not work in your environment or if you want new features.

# License

MIT License

# Install

```
% composer require yoya/io_tiff
```

Load `vendor/autoload.php` and it is ready. Without Composer, put the IO_TIFF and IO_Bit directories on include_path.

# Usage

- tiffdump.php (dump of the IFDs and tags)

```
% php vendor/yoya/io_tiff/sample/tiffdump.php
Usage: php tiffdump.php -f <tiff_file> [-n] [-h] [-v] [-O] [-U] 
ex) php tiffdump.php -f test.tiff -hnv 
```

  - `-n`: add tag names
  - `-h`: add a hex dump, including the gaps that belong to no IFD
  - `-O`: print values with many elements (StripOffsets and so on) in full instead of shortening them

- TIFF (DNG)

```
% php vendor/yoya/io_tiff/sample/tiffdump.php -n -f vendor/yoya/io_tiff/test/APC_0025.dng
ByteOrder:II(LittleEndian)
TIFFVersion:0x002A
IFD:0th
    BaseOffset:8 BaseSize:710
    ExtendOffset:722 ExtendSize:133698
    TagTable:(count=59)
        0x00FE(NewSubfileType): Type:LONG Count:1 Data: [0]1
        0x0100(ImageWidth): Type:LONG Count:1 Data: [0]256
        0x0101(ImageLength): Type:LONG Count:1 Data: [0]192
        0x0102(BitsPerSample): Type:SHORT Count:3 Offset:722 Data: [0]8 [1]8 [2]8
        0x0103(Compression): Type:SHORT Count:1 Data: [0]1
        0x0106(PhotometricInterpretation): Type:SHORT Count:1 Data: [0]2
        0x010F(Make): Type:ASCII Count:6 Offset:728 Data:Apple
        0x0110(Model): Type:ASCII Count:14 Offset:734 Data:iPhone 7 Plus
(omit)
IFD:Exif
    BaseOffset:137970 BaseSize:302
    ExtendOffset:138276 ExtendSize:181
    TagTable:(count=25)
        0x829A(ExposureTime): Type:RATIONAL Count:1 Offset:138276 Data: [0]1/710=0.0014084507042254
(omit)
```

- Exif

```
% php vendor/yoya/io_tiff/sample/tiffdump.php -f vendor/yoya/io_tiff/test/IMG_0905.exif
Exif Format:
ByteOrder:MM:(BigEndian)
TIFFVersion:0x002A
IFD:0th
    BaseOffset:8 BaseSize:110
    ExtendOffset:122 ExtendSize:70
    TagTable:(count=9)
        0x010F: Type:ASCII Count:6 Offset:122 Data:Apple
        0x0110: Type:ASCII Count:14 Offset:128 Data:iPhone 6 Plus
        0x0112: Type:SHORT Count:1 Data: [0]1
        0x011A: Type:RATIONAL Count:1 Offset:142 Data: [0]72/1=72
        0x011B: Type:RATIONAL Count:1 Offset:150 Data: [0]72/1=72
        0x0128: Type:SHORT Count:1 Data: [0]2
        0x0131: Type:ASCII Count:13 Offset:158 Data:Photos 1.0.1
        0x0132: Type:ASCII Count:20 Offset:172 Data:2015:10:03 10:13:51
        0x8769: Type:LONG Count:1 Offset:192
IFD:Exif
    BaseOffset:192 BaseSize:110
    ExtendOffset:306 ExtendSize:40
    TagTable:(count=9)
        0x9000: Type:UNDEFINED Count:4 Data:0221
        0x9003: Type:ASCII Count:20 Offset:306 Data:2015:10:03 10:13:51
        0x9004: Type:ASCII Count:20 Offset:326 Data:2015:10:03 10:13:51
        0x9101: Type:UNDEFINED Count:4 Data:
        0xA000: Type:UNDEFINED Count:4 Data:0100
        0xA001: Type:SHORT Count:1 Data: [0]1
        0xA002: Type:LONG Count:1 Data: [0]640
        0xA003: Type:LONG Count:1 Data: [0]480
        0xA406: Type:SHORT Count:1 Data: [0]0
```

- JPEG (reads the Exif in APP1)

```
% php vendor/yoya/io_tiff/sample/tiffdump.php -n -f vendor/yoya/io_tiff/test/IMG_0905.jpg
JPEG Format:
Exif Format:
ByteOrder:MM:(BigEndian)
TIFFVersion:0x002A
IFD:0th
    BaseOffset:8 BaseSize:110
    ExtendOffset:122 ExtendSize:70
    TagTable:(count=9)
(omit)
```

- From PHP

```php
require 'vendor/autoload.php';

$tiff = new IO_TIFF();
$tiff->parse(file_get_contents('vendor/yoya/io_tiff/test/IMG_1474.tiff'));  // TIFF, Exif, JPEG

$ifd0 = $tiff->IFDs['0th'];
echo $ifd0->tagTable[0x0100]->data[0], "x", $ifd0->tagTable[0x0101]->data[0], PHP_EOL;  // 1600x1200
echo IO_TIFF_Tag::getTagName(0x0103), PHP_EOL;  // Compression

$ifd0->tagTable[0x0112]->data = [6];              // change Orientation
file_put_contents('out.tiff', $tiff->build());    // TIFF (also for Exif or JPEG input)
```

# Design

| Class | Role |
|---|---|
| `IO_TIFF` | The whole TIFF. `parse()` detects the input kind, checks the header (byte order `MM`/`II`, version 0x2A, or 0x01BC for JPEG XR), reads the IFDs and builds `IFDs` (IFD name → `IO_TIFF_IFD`). `dump()` / `build()` |
| `IO_TIFF_IFD` | One IFD. It holds `tagTable` (tag ID → `IO_TIFF_Tag`), the position and size of the IFD itself (`baseOffset`, `baseSize`) and the range of the values stored outside the IFD (`extendOffset`, `extendSize`) |
| `IO_TIFF_Tag` | One tag. It holds the type (`type`), count (`count`), value position (`offset`), value (`data`), and the value field of an unknown type (`raw`). The tag name table (`getTagName()`) is here too |
| `IO_TIFF_Bit` | Extends `IO_Bit`. Reads and writes the TIFF 6.0 types (BYTE to DOUBLE) in the given byte order |

- Input: data starting with `II`/`MM` is TIFF, `Exif\0\0` is Exif, and `FF D8` is JPEG. For Exif and JPEG the TIFF part inside is taken out and read, and `tiffData` holds that TIFF part.
- `data` is the raw bytes for ASCII and UNDEFINED, and an array of values otherwise (RATIONAL is `[numerator, denominator]`).
- It reads the IFD chain 0th, 1th, 2th, ... (multi-page), the Exif, GPS and Interoperability IFDs they point to (0x8769, 0x8825, 0xA005), and the IFDs of SubIFDs (0x014A).
  SubIFDs IFDs are named `SubIFD0`, `SubIFD1`, ... (prefixed with the parent name, as in `1th.SubIFD0`, when the parent is not 0th). IFDs chained after a SubIFD are `SubIFD0.next1`, `SubIFD0.next2`, ....
  Exif, GPS and Interoperability IFDs pointed to from other than 0th (the 2nd and later pages, SubIFDs) are prefixed with the page (or SubIFD) name, as in `1th.Exif` and `1th.Interoperability`. Those of 0th keep `Exif` and so on. `IFDs` is sorted by position.
  An IFD pointer that loops back to one of its parents throws an exception.
- All positions (`BaseOffset`, `Offset`, ...) count from the TIFF header (`MM`/`II`).
- `build()` writes a TIFF: the header (the parsed byte order and version), then the IFDs in the order of `IFDs`, each followed by its out-of-line values, then copies the data that the IFDs point to (strips, tiles, the JPEG thumbnail, JPEG XR image and alpha data) and DNG ExtraCameraProfiles, and renumbers the offsets.
  Tags are sorted by number and counts follow `data`, so a changed `data` is written. Values and IFDs are aligned to 2 bytes. A SHORT offset that no longer fits becomes LONG.
  IFDs named with `addIFDRemoveList('GPSInfo')` and so on are left out, together with the tags pointing to them and the IFDs only they point to (0th cannot be removed).
- It has the same structure as IO_Exif, plus the IFD type, SubIFDs, TIFF and JPEG input, shortened dumps and hex dumps, and writing image data.

# Known limitations

- The IFDs that IFD-type tags point to are not read (except SubIFDs).
- Supported field types include TIFF 6.0 types 1 to 12, IFD (13), and Exif 3.0 UTF-8 (129). UTF-8 retains the original bytes including the terminating NUL, without validation or conversion. A tag of any other type keeps its 4-byte value field as is in `raw`, since its size is unknown; `dump()` shows it as `Type:(Unknown:<type>)`, and `build()` throws an exception if such a tag is present.
- `build()` does not reproduce the input bytes; it lays the data out again (gaps disappear and offsets change).
  - MakerNote and the like move as raw bytes, so those holding offsets from the start of the file inside them end up with wrong offsets.
  - These cannot be written and throw an exception: a pointer to an IFD that was not read (such as an IFD-type tag), FreeOffsets, the old JPEG tables (JPEGQTables and so on), and offsets outside the data.
- `tiffdump.php` shows `-U` in its usage but does not accept it, and `-v` does not change the output.

# Test

```
% php tests/run.php
```

# Reference

- http://dsas.blog.klab.org/archives/52123322.html
- http://www.vieas.com/exif23.html
- https://download.osgeo.org/libtiff/doc/TIFF6.pdf
