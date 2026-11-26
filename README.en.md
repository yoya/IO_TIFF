IO_TIFF
=======

日本語版: [README.md](README.md)

A library for parsing and dumping the TIFF structure (IFDs and tags).
It reads TIFF and the formats that contain TIFF: Exif (`Exif\0\0` followed by TIFF), JPEG (the Exif in APP1) and DNG.
It requires IO_Bit. Not limited in use, free to copy and modify under the MIT license.
Please contact me if it does not work in your environment or if you want new features.

# License

MIT License

# Install

```
% composer require yoya/io_tiff
```

It has not been released or registered on Packagist yet. Until then, use it from a git clone.

The `require_once` calls inside the library are resolved through include_path, so put the IO_TIFF and IO_Bit directories on include_path (see the examples below).

# Usage

- tiffdump.php (dump of the IFDs and tags)

```
% php -d include_path=vendor/yoya/io_tiff:vendor/yoya/io_bit vendor/yoya/io_tiff/sample/tiffdump.php
Usage: php tiffdump.php -f <tiff_file> [-n] [-h] [-v] [-O] [-U] 
ex) php tiffdump.php -f test.tiff -hnv 
```

  - `-n`: add tag names
  - `-h`: add a hex dump, including the gaps that belong to no IFD
  - `-O`: print values with many elements (StripOffsets and so on) in full instead of shortening them

- TIFF (DNG)

```
% php -d include_path=vendor/yoya/io_tiff:vendor/yoya/io_bit vendor/yoya/io_tiff/sample/tiffdump.php -n -f vendor/yoya/io_tiff/test/APC_0025.dng
ByteOrder:II(LittleEndian)
TIFFVersion:0x002A
IFD:0th
    BaseOffset:8 BaseSize:710
    ExtendOffset:722 ExtendSize:133698
    TagTable:(count=59)
        0x00FE((Unknown)): Type:LONG Count:1 Data: [0]1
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
% php -d include_path=vendor/yoya/io_tiff:vendor/yoya/io_bit vendor/yoya/io_tiff/sample/tiffdump.php -f vendor/yoya/io_tiff/test/IMG_0905.exif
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
% php -d include_path=vendor/yoya/io_tiff:vendor/yoya/io_bit vendor/yoya/io_tiff/sample/tiffdump.php -n -f vendor/yoya/io_tiff/test/IMG_0905.jpg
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
set_include_path('vendor/yoya/io_tiff'.PATH_SEPARATOR.'vendor/yoya/io_bit'.PATH_SEPARATOR.get_include_path());
require_once 'IO/TIFF.php';

$tiff = new IO_TIFF();
$tiff->parse(file_get_contents('vendor/yoya/io_tiff/test/IMG_1474.tiff'));  // TIFF, Exif, JPEG

$ifd0 = $tiff->IFDs['0th'];
echo $ifd0->tagTable[0x0100]->data[0], "x", $ifd0->tagTable[0x0101]->data[0], PHP_EOL;  // 1600x1200
echo IO_TIFF_Tag::getTagName(0x0103), PHP_EOL;  // Compression
```

# Design

| Class | Role |
|---|---|
| `IO_TIFF` | The whole TIFF. `parse()` detects the input kind, checks the header (byte order `MM`/`II`, version 0x2A), reads the IFDs and builds `IFDs` (IFD name → `IO_TIFF_IFD`). `dump()` |
| `IO_TIFF_IFD` | One IFD. It holds `tagTable` (tag ID → `IO_TIFF_Tag`), the position and size of the IFD itself (`baseOffset`, `baseSize`) and the range of the values stored outside the IFD (`extendOffset`, `extendSize`) |
| `IO_TIFF_Tag` | One tag. It holds the type (`type`), count (`count`), value position (`offset`) and value (`data`). The tag name table (`getTagName()`) is here too |
| `IO_TIFF_Bit` | Extends `IO_Bit`. Reads and writes SHORT / LONG / RATIONAL / FLOAT / DOUBLE and so on in the given byte order |

- Input: data starting with `II`/`MM` is TIFF, `Exif\0\0` is Exif, and `FF D8` is JPEG. For Exif and JPEG the TIFF part inside is taken out and read, and `tiffData` holds that TIFF part.
- `data` is the raw bytes for ASCII and UNDEFINED, and an array of values otherwise (RATIONAL is `[numerator, denominator]`).
- It reads IFD0 (0th), IFD1 (1th) and the Exif, GPS and Interoperability IFDs they point to (0x8769, 0x8825, 0xA005). `IFDs` is sorted by position.
  An IFD pointer that loops back to one of its parents throws an exception.
- All positions (`BaseOffset`, `Offset`, ...) count from the TIFF header (`MM`/`II`).
- It has the same structure as IO_Exif, plus the FLOAT and DOUBLE types, TIFF and JPEG input, shortened dumps and hex dumps.

# Known limitations

- `build()` is unfinished and throws an exception for any input.
- IFD2 and later (multi-page TIFF) and the IFDs that DNG's SubIFDs (0x014A) point to are not read.
- The types SBYTE (6), SSHORT (8) and IFD (13) throw an exception, and nothing can be read.
- `tiffdump.php` shows `-U` in its usage but does not accept it, and `-v` does not change the output.
- Composer autoload alone cannot load it (the `require_once` calls in the library use include_path).

# Test

```
% php tests/run.php
```

# Reference

- http://dsas.blog.klab.org/archives/52123322.html
- http://www.vieas.com/exif23.html
- https://partners.adobe.com/public/developer/en/tiff/TIFF6.pdf
