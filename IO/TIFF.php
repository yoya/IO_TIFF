<?php

/*
 * 2016/5/22- (c) yoya@awm.jp
 */

require_once dirname(__FILE__).'/TIFF/Bit.php';
require_once dirname(__FILE__).'/TIFF/Tag.php';
require_once dirname(__FILE__).'/TIFF/IFD.php';

class IO_TIFF {
    var $tiffData = null;
    var $byteOrder = null; // 1:Big Endian(MM), 2:LittleEndian(II)
    var $tiffVersion = null;
    var $IFDs = null;
    var $IFDRemoveList = array();
    function parse($tiffData) {
        $this->tiffData  = $tiffData;
        $bit = new IO_TIFF_Bit();
        // Head Binary Check
        $head2 = substr($tiffData, 0, 2);
        $head6 = substr($tiffData, 0, 6);
        if ($head2 === "II" || $head2 === "MM") { // TIFF format
            $bit->input($tiffData);
        } else if ($head6 === "Exif\0\0") { // Exif format
            $this->tiffData = $tiffData = substr($tiffData, 6);
            $bit->input($tiffData);
        } else if ($head2 === "\xff\xd8") { // JPEG format
            $jpegBit = new IO_Bit();
            $jpegBit->input($tiffData);
            $jpegBit->setOffset(2, 0); // skip SOI
            $found = false;
            while ($jpegBit->getUI8() == 0xff) { // chunk marker
                $marker2 = $jpegBit->getUI8();
                $len = $jpegBit->getUI16BE();
                list($segOffset, $dummy) = $jpegBit->getOffset();
                if ($marker2 === 0xe1) { // APP1
                    if ($jpegBit->getData(6) === "Exif\0\0") {
                        $found = true;
                        break;
                    }
                }
                $jpegBit->setOffset($segOffset + $len - 2, 0);
            }
            list($offset, $dummy) = $jpegBit->getOffset();
            if ($found === false) {
                throw new Exception("Wrong JPEG format. offset: $offset");
            }
            $this->tiffData = $tiffData = substr($tiffData, $offset, $len - 2 - 6);
            $bit->input($tiffData);
        } else {
            throw new Exception("Unknown head 6 byte: $head6");
            return false;
        }
        $byteOrderId = $bit->getData(2);
        switch ($byteOrderId) {
        case "MM": // Big Endian
            $this->byteOrder = 1;
            break;
        case "II": // Little Endian
            $this->byteOrder = 2;
            break;
        default:
            throw new Exception("Unknown byte order: $byteOrderId");
        }
        $bit->setByteOrder($this->byteOrder);
        $tiffVersion = $bit->getSHORT();
        if (($tiffVersion !== 0x002A) && // TIFF
            ($tiffVersion !== 0x01BC)) {  // JPEG XR
            throw new Exception("Unknown TIFF version:0x".dechex($tiffVersion));
        }
        $this->tiffVersion = $tiffVersion;
        $this->IFDs = array();
        // IFD chain: 0th, 1th, 2th, ... (multi-page TIFF)
        // stops at a next offset of 0, outside the data, or back to the chain
        $ifdOffset = $bit->getLONG();
        $chainOffsets = [];
        for ($i = 0 ; ($i === 0) || ((0 < $ifdOffset) && ($ifdOffset + 2 <= strlen($tiffData)) &&
                                     (! isset($chainOffsets[$ifdOffset]))) ; $i++) {
            $chainOffsets[$ifdOffset] = true;
            $ifdTable = IO_TIFF_IFD::Factory($bit, $ifdOffset, "{$i}th");
            $this->IFDs += $ifdTable;
            $ifdOffset = $bit->getLONG();
        }
        IO_TIFF_IFD::sortIFDsByBaseOffset($this->IFDs);
    }
    /*
     * Writes a TIFF: header, the IFDs in the parsed order each followed by
     * its out-of-line values, then the image data (strips, tiles, JPEG
     * thumbnail), with all offsets renumbered.
     * Throws for data it can not carry over.
     */
    function build() {
        switch ($this->byteOrder) {
        case 1:
            $byteOrderId = "MM";
            break;
        case 2:
            $byteOrderId = "II";
            break;
        default:
            throw new Exception("Unknown byte order: {$this->byteOrder}");
        }
        $IFDNameTable = IO_TIFF_IFD::getIFDNameTable();
        // tags with offsets to data => tags with their byte counts
        $dataTagTable = [0x0111 => 0x0117,  // StripOffsets
                         0x0144 => 0x0145,  // TileOffsets
                         0x0201 => 0x0202,  // JPEGInterchangeFormat
                         0xBCC0 => 0xBCC1,  // ImageOffset (JPEG XR)
                         0xBCC2 => 0xBCC3]; // AlphaOffset (JPEG XR)
        // tags with offsets to data that build() does not know the size of
        $unsupportedTagTable = [0x0120 => 'FreeOffsets',
                                0x0207 => 'JPEGQTables',
                                0x0208 => 'JPEGDCTables',
                                0x0209 => 'JPEGACTables'];
        $ifdNameByOffset = [];
        foreach ($this->IFDs as $ifdName => $ifd) {
            $ifdNameByOffset[$ifd->baseOffset] = $ifdName;
        }
        $srcSize = strlen($this->tiffData);
        /*
         * tags to write, and the IFDs / data that offset tags refer to
         */
        $tagTables = [];  // ifdName => [tagNo => tag (copy)]
        $refs = [];  // ifdName => [tagNo => ['ifd', [ifdName or null, ...]] or ['data', [bytes, ...]]]
        // IFD chain (0th, 1th, 2th, ...) without the removed ones
        $chainNames = [];
        foreach ($this->IFDs as $ifdName => $ifd) {
            if (preg_match('/^(\d+)th$/', $ifdName, $m)) {
                $chainNames[(int) $m[1]] = $ifdName;
            }
        }
        ksort($chainNames);
        if (isset($this->IFDRemoveList["0th"])) {
            throw new Exception("build: IFD:0th can not be removed");
        }
        $chainNames = array_values(array_diff($chainNames, array_keys($this->IFDRemoveList)));
        // the IFDs that are reachable from the chain and not removed
        $queue = $chainNames;
        while (count($queue) > 0) {
            $ifdName = array_shift($queue);
            if (isset($tagTables[$ifdName])) {
                continue;
            }
            $ifd = $this->IFDs[$ifdName];
            $tagTable = [];
            $refs[$ifdName] = [];
            foreach ($ifd->tagTable as $tagNo => $tag) {
                $tag = clone $tag;
                if (is_string($tag->data)) {
                    $tag->count = strlen($tag->data);
                } else if (is_array($tag->data)) {
                    $tag->count = count($tag->data);
                }
                $tagTable[$tagNo] = $tag;
            }
            ksort($tagTable);
            foreach ($tagTable as $tagNo => $tag) {
                $tagHex = sprintf("0x%04X", $tagNo);
                if ($tag->raw !== null) {
                    throw new Exception("build: $tagHex in IFD:$ifdName has an unknown type {$tag->type} (not supported)");
                }
                if (isset($IFDNameTable[$tagNo]) || ($tagNo === 0x014A) || ($tag->type === 13)) {
                    if (isset($IFDNameTable[$tagNo])) {
                        if ($tag->data !== null) {
                            throw new Exception("build: IFD pointer $tagHex in IFD:$ifdName has count {$tag->count}");
                        }
                        $offsets = [$tag->offset];
                    } else if (is_array($tag->data)) {
                        $offsets = $tag->data;
                    } else {
                        throw new Exception("build: IFD pointer $tagHex in IFD:$ifdName has type {$tag->type}");
                    }
                    $names = [];
                    foreach ($offsets as $offset) {
                        if ($offset == 0) {
                            $names []= null;
                        } else if (isset($ifdNameByOffset[$offset])) {
                            if (! isset($this->IFDRemoveList[$ifdNameByOffset[$offset]])) {
                                $names []= $ifdNameByOffset[$offset];
                                $queue []= $ifdNameByOffset[$offset];
                            }
                        } else {
                            throw new Exception("build: $tagHex in IFD:$ifdName points to an IFD at offset $offset that was not parsed");
                        }
                    }
                    if (count($names) === 0) { // all pointed IFDs are removed
                        unset($tagTable[$tagNo]);
                        continue;
                    }
                    $tag->count = count($names);
                    $refs[$ifdName][$tagNo] = ['ifd', $names];
                } else if (isset($dataTagTable[$tagNo])) {
                    $countTagNo = $dataTagTable[$tagNo];
                    if ((! is_array($tag->data)) || (! isset($tagTable[$countTagNo])) ||
                        (! is_array($tagTable[$countTagNo]->data)) ||
                        (count($tagTable[$countTagNo]->data) !== count($tag->data))) {
                        throw new Exception(sprintf("build: $tagHex in IFD:$ifdName needs 0x%04X with the same count", $countTagNo));
                    }
                    $dataList = [];
                    foreach ($tag->data as $i => $offset) {
                        $length = $tagTable[$countTagNo]->data[$i];
                        if ($srcSize < $offset + $length) {
                            throw new Exception("build: $tagHex in IFD:$ifdName refers beyond the end of data (offset:$offset length:$length)");
                        }
                        $dataList []= substr($this->tiffData, $offset, $length);
                    }
                    $refs[$ifdName][$tagNo] = ['data', $dataList];
                } else if (($tagNo === 0xC6F5) && is_array($tag->data)) { // ExtraCameraProfiles (DNG)
                    // each profile is a TIFF-like block ("IIRC"/"MMCR") with offsets
                    // relative to its own start, so it is copied as a whole
                    $dataList = [];
                    foreach ($tag->data as $offset) {
                        $profileData = substr($this->tiffData, $offset);
                        $profileHead = substr($profileData, 0, 4);
                        if ($profileHead === "MMCR") {
                            $profileByteOrder = 1;
                        } else if ($profileHead === "IIRC") {
                            $profileByteOrder = 2;
                        } else {
                            throw new Exception("build: $tagHex in IFD:$ifdName points to an unknown camera profile at offset $offset");
                        }
                        $profileBit = new IO_TIFF_Bit();
                        $profileBit->input($profileData);
                        $profileBit->setByteOrder($profileByteOrder);
                        $profileBit->setByteOffset(4);
                        $profileEnd = 8;
                        foreach (IO_TIFF_IFD::Factory($profileBit, $profileBit->getLONG(), "profile") as $profileIFD) {
                            $profileEnd = max($profileEnd, $profileIFD->baseOffset + $profileIFD->baseSize + 4,
                                              $profileIFD->extendOffset + $profileIFD->extendSize);
                        }
                        $dataList []= substr($profileData, 0, $profileEnd);
                    }
                    $refs[$ifdName][$tagNo] = ['data', $dataList];
                } else if (isset($unsupportedTagTable[$tagNo])) {
                    throw new Exception("build: $tagHex({$unsupportedTagTable[$tagNo]}) in IFD:$ifdName is not supported");
                }
            }
            for ($n = 1 ; isset($this->IFDs["$ifdName.next$n"]) ; $n++) { // SubIFD chain
                if (! isset($this->IFDRemoveList["$ifdName.next$n"])) {
                    $queue []= "$ifdName.next$n";
                }
            }
            $tagTables[$ifdName] = $tagTable;
        }
        $orderedTagTables = []; // in the parsed order
        foreach ($this->IFDs as $ifdName => $ifd) {
            if (isset($tagTables[$ifdName])) {
                $orderedTagTables[$ifdName] = $tagTables[$ifdName];
            }
        }
        $tagTables = $orderedTagTables;
        // next IFD of each IFD in the chains (0th, 1th, ... and SubIFD0, SubIFD0.next1, ...)
        $nextIFDNames = [];
        $chains = [$chainNames];
        foreach ($tagTables as $ifdName => $tagTable) {
            if (isset($this->IFDs["$ifdName.next1"])) {
                $chain = [$ifdName];
                for ($n = 1 ; isset($this->IFDs["$ifdName.next$n"]) ; $n++) {
                    $chain []= "$ifdName.next$n";
                }
                $chains []= $chain;
            }
        }
        foreach ($chains as $chain) {
            $prev = null;
            foreach ($chain as $ifdName) {
                if (isset($tagTables[$ifdName])) {
                    if ($prev !== null) {
                        $nextIFDNames[$prev] = $ifdName;
                    }
                    $prev = $ifdName;
                }
            }
        }
        /*
         * layout (again when a SHORT offset tag needs LONG)
         */
        do {
            $retry = false;
            $offset = 8;
            $ifdOffsets = [];
            $valueOffsets = [];
            foreach ($tagTables as $ifdName => $tagTable) {
                $offset += $offset % 2;
                $ifdOffsets[$ifdName] = $offset;
                $offset += 2 + 12 * count($tagTable) + 4;
                $valueOffsets[$ifdName] = [];
                foreach ($tagTable as $tagNo => $tag) {
                    if ($tag->data !== null) {
                        $size = IO_TIFF_Tag::getDataSize($tag->type, $tag->count);
                        if ($size > 4) {
                            $offset += $offset % 2;
                            $valueOffsets[$ifdName][$tagNo] = $offset;
                            $offset += $size;
                        }
                    }
                }
            }
            $dataOffsets = [];
            foreach ($refs as $ifdName => $ifdRefs) {
                foreach ($ifdRefs as $tagNo => $ref) {
                    if ($ref[0] === 'data') {
                        $dataOffsets[$ifdName][$tagNo] = [];
                        foreach ($ref[1] as $data) {
                            $offset += $offset % 2;
                            $dataOffsets[$ifdName][$tagNo] []= $offset;
                            $offset += strlen($data);
                        }
                        $tag = $tagTables[$ifdName][$tagNo];
                        if (($tag->type === 3) && (0xFFFF < max($dataOffsets[$ifdName][$tagNo]))) { // SHORT
                            $tag->type = 4; // LONG
                            $retry = true;
                        }
                    }
                }
            }
        } while ($retry);
        /*
         * write
         */
        $bit = new IO_TIFF_Bit();
        $bit->setByteOrder($this->byteOrder);
        $bit->putData($byteOrderId);
        $bit->putSHORT($this->tiffVersion);
        $bit->putLONG($ifdOffsets["0th"]);
        foreach ($tagTables as $ifdName => $tagTable) {
            foreach ($refs[$ifdName] as $tagNo => $ref) {
                $tag = $tagTable[$tagNo];
                if ($ref[0] === 'ifd') {
                    $values = [];
                    foreach ($ref[1] as $name) {
                        $values []= ($name === null) ? 0 : $ifdOffsets[$name];
                    }
                } else {
                    $values = $dataOffsets[$ifdName][$tagNo];
                }
                if ($tag->data === null) {
                    $tag->offset = $values[0];
                } else {
                    $tag->data = $values;
                }
            }
            $bit->alignNBytes(2);
            if ($bit->getByteOffset() !== $ifdOffsets[$ifdName]) {
                throw new Exception("build: internal error (IFD:$ifdName offset)");
            }
            $bit->putSHORT(count($tagTable));
            $values = [];
            foreach ($tagTable as $tagNo => $tag) {
                $bit->putSHORT($tagNo);
                $bit->putSHORT($tag->type);
                $bit->putLONG($tag->count);
                if ($tag->data === null) { // IFD pointer
                    $bit->putLONG($tag->offset);
                } else {
                    $data = $tag->buildData($this->byteOrder);
                    if (isset($valueOffsets[$ifdName][$tagNo])) {
                        $bit->putLONG($valueOffsets[$ifdName][$tagNo]);
                        $values[$tagNo] = $data;
                    } else {
                        $bit->putData(str_pad($data, 4, "\0"));
                    }
                }
            }
            $bit->putLONG(isset($nextIFDNames[$ifdName]) ? $ifdOffsets[$nextIFDNames[$ifdName]] : 0);
            foreach ($values as $tagNo => $data) {
                $bit->alignNBytes(2);
                if ($bit->getByteOffset() !== $valueOffsets[$ifdName][$tagNo]) {
                    throw new Exception("build: internal error (IFD:$ifdName value offset)");
                }
                $bit->putData($data);
            }
        }
        foreach ($refs as $ifdName => $ifdRefs) {
            foreach ($ifdRefs as $tagNo => $ref) {
                if ($ref[0] === 'data') {
                    foreach ($ref[1] as $i => $data) {
                        $bit->alignNBytes(2);
                        if ($bit->getByteOffset() !== $dataOffsets[$ifdName][$tagNo][$i]) {
                            throw new Exception("build: internal error (IFD:$ifdName data offset)");
                        }
                        $bit->putData($data);
                    }
                }
            }
        }
        return $bit->output();
    }
    function dump($opts = array()) {
        if (! empty($opts['hexdump'])) {
            $bitin = new IO_Bit();
            $bitin->input($this->tiffData);
        }
        echo "ByteOrder:";
        if ($this->byteOrder == 1) {
            echo "MM:(BigEndian)\n";
        } else {
            echo "II(LittleEndian)\n";
        }
        printf("TIFFVersion:0x%04X\n", $this->tiffVersion);
        if (! empty($opts['hexdump'])) {
            $bitin->hexdump(0, 8);
            $nextOffset = 8;
        }
        foreach ($this->IFDs as $ifdName => $offsetTable) {
            echo "IFD:$ifdName".PHP_EOL;
            $opts += ['indent' => 1];
            $offsetTable->dump($opts);
            if (! empty($opts['hexdump'])) {
                $baseOffset = $offsetTable->baseOffset;
                if ($nextOffset < $baseOffset) {
                    echo "(useless scape)".PHP_EOL;
                    $bitin->hexdump($nextOffset, $baseOffset - $nextOffset);
                }
                if (is_null($offsetTable->extendOffset)) { // no out-of-line value
                    $nextOffset = $offsetTable->baseOffset + $offsetTable->baseSize + 4;
                } else {
                    $nextOffset = $offsetTable->extendOffset + $offsetTable->extendSize;
                }
                $byteLength = $nextOffset - $offsetTable->baseOffset;
                $bitin->hexdump($offsetTable->baseOffset, $byteLength);
            }
        }
        if (! empty($opts['hexdump'])) {
            $tiffDataSize = strlen($this->tiffData);
            if ($nextOffset < $tiffDataSize) {
                echo "(useless scape)".PHP_EOL;
                $bitin->hexdump($nextOffset, $tiffDataSize - $nextOffset);
            }
        }
    }
    function addIFDRemoveList($ifdName) {
        assert(is_string($ifdName));
        $this->IFDRemoveList[$ifdName] = true;
    }
}
