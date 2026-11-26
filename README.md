IO_TIFF
=======

English version: [README.en.md](README.en.md)

TIFF の構造 (IFD とタグ) を解釈・ダンプする為のライブラリです。
TIFF と、TIFF を中に持つ Exif (`Exif\0\0` + TIFF)・JPEG (APP1 の Exif)・DNG を読めます。
IO_Bit が必要です。利用に制限はかけません。コピーも改変もご自由にどうぞ。MIT ライセンスにしました。
自分の環境だと動かないとか、機能が欲しいとかいった要望があれば連絡下さい。

# License

MIT License

# Install

```
% composer require yoya/io_tiff
```

まだリリースしておらず、Packagist にも登録していないので、それまでは git clone して使います。

ライブラリ内の `require_once` は include_path で解決するので、IO_TIFF と IO_Bit のディレクトリを include_path に入れて使います (下の例を参照)。

# Usage

- tiffdump.php (IFD とタグのダンプ)

```
% php -d include_path=vendor/yoya/io_tiff:vendor/yoya/io_bit vendor/yoya/io_tiff/sample/tiffdump.php
Usage: php tiffdump.php -f <tiff_file> [-n] [-h] [-v] [-O] [-U] 
ex) php tiffdump.php -f test.tiff -hnv 
```

  - `-n`: タグ名を付ける
  - `-h`: 16 進ダンプを付ける。どの IFD にも属さない隙間も示す
  - `-O`: 要素の多い値 (StripOffsets など) を省略せずに全部出す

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

- JPEG (APP1 の Exif を読む)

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

- PHP から使う

```php
set_include_path('vendor/yoya/io_tiff'.PATH_SEPARATOR.'vendor/yoya/io_bit'.PATH_SEPARATOR.get_include_path());
require_once 'IO/TIFF.php';

$tiff = new IO_TIFF();
$tiff->parse(file_get_contents('vendor/yoya/io_tiff/test/IMG_1474.tiff'));  // TIFF, Exif, JPEG

$ifd0 = $tiff->IFDs['0th'];
echo $ifd0->tagTable[0x0100]->data[0], "x", $ifd0->tagTable[0x0101]->data[0], PHP_EOL;  // 1600x1200
echo IO_TIFF_Tag::getTagName(0x0103), PHP_EOL;  // Compression
```

# 設計概要

| クラス | 役割 |
|---|---|
| `IO_TIFF` | TIFF 全体。`parse()` で入力の種類を見分け、ヘッダ (バイトオーダー `MM`/`II`、バージョン 0x2A) を確かめ、IFD を読んで `IFDs` (IFD 名 → `IO_TIFF_IFD`) を作る。`dump()` |
| `IO_TIFF_IFD` | IFD 1 個。`tagTable` (タグ ID → `IO_TIFF_Tag`) と、IFD 本体の位置・大きさ (`baseOffset`, `baseSize`)、IFD の外に置かれた値の範囲 (`extendOffset`, `extendSize`) を持つ |
| `IO_TIFF_Tag` | タグ 1 個。型 (`type`)、個数 (`count`)、値の位置 (`offset`)、値 (`data`) を持つ。タグ名の表 (`getTagName()`) もここ |
| `IO_TIFF_Bit` | `IO_Bit` の拡張。バイトオーダーに従って SHORT / LONG / RATIONAL / FLOAT / DOUBLE などを読み書きする |

- 入力: 先頭が `II`/`MM` なら TIFF、`Exif\0\0` なら Exif、`FF D8` なら JPEG とみなす。Exif と JPEG は中の TIFF 部分を取り出して読み、`tiffData` にはその TIFF 部分が入る。
- `data` は、ASCII と UNDEFINED ならバイト列のまま、それ以外は値の配列 (RATIONAL は `[分子, 分母]`)。
- IFD0 (0th)、IFD1 (1th) と、そこから指される Exif・GPS・Interoperability の IFD (0x8769, 0x8825, 0xA005) を読む。`IFDs` は位置の順に並ぶ。
  IFD のポインタが自分の親を指してループしていると例外を投げる。
- 位置 (`BaseOffset`, `Offset` など) は、どれも TIFF ヘッダ (`MM`/`II`) からの位置。
- IO_Exif と同じ作りで、FLOAT・DOUBLE 型、TIFF・JPEG 入力、ダンプの省略と 16 進ダンプが加わっている。

# 既知の制限

- `build()` は未完成で、どの入力でも例外になる。
- IFD2 以降 (複数ページの TIFF) と、DNG の SubIFDs (0x014A) が指す IFD は読まない。
- 型 SBYTE (6)、SSHORT (8)、IFD (13) があると例外になり、全体を読めない。
- `tiffdump.php` の `-U` は使い方に出るが受け付けず、`-v` は出力を変えない。
- Composer の autoload だけでは読み込めない (ライブラリ内の `require_once` が include_path を使う)。

# Test

```
% php tests/run.php
```

# Reference

- http://dsas.blog.klab.org/archives/52123322.html
- http://www.vieas.com/exif23.html
- https://partners.adobe.com/public/developer/en/tiff/TIFF6.pdf
