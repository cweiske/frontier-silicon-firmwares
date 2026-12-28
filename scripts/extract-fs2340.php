#!/usr/bin/env php
<?php
/**
 * Decode Frontier Smart FS2340 (Venice X) "enco" firmware (.isu.bin / .sap.bin).
 *
 * PHP port of enco_extract.py (see issue #98
 * https://github.com/cweiske/frontier-silicon-firmwares/issues/98 ).
 *
 * Format: after "enco" comes a table of 5 x u32 records
 *   (id, offset, comp_size, next_id, uncomp_size); offset is 0x12000 too high.
 * Each block: 0x63, deflate stream, CRC-16/GENIBUS of the stream (big endian).
 * The deflate stream is normal RFC 1951, but bits are read MSB first, and so
 * is every multi-bit field. Blocks are chained by id; each chain is written out.
 *
 * Usage:
 *   ./extract-fs2340.php FIRMWARE.isu.bin OUTDIR
 */

//length base / extra bits, distance base / extra bits, code-length order
const LB = [3, 4, 5, 6, 7, 8, 9, 10, 11, 13, 15, 17, 19, 23, 27, 31, 35, 43, 51, 59, 67, 83, 99, 115, 131, 163, 195, 227, 258];
const LE = [0, 0, 0, 0, 0, 0, 0, 0, 1, 1, 1, 1, 2, 2, 2, 2, 3, 3, 3, 3, 4, 4, 4, 4, 5, 5, 5, 5, 0];
const DB = [1, 2, 3, 4, 5, 7, 9, 13, 17, 25, 33, 49, 65, 97, 129, 193, 257, 385, 513, 769, 1025, 1537, 2049, 3073, 4097, 6145, 8193, 12289, 16385, 24577];
const DE = [0, 0, 0, 0, 1, 1, 2, 2, 3, 3, 4, 4, 5, 5, 6, 6, 7, 7, 8, 8, 9, 9, 10, 10, 11, 11, 12, 12, 13, 13];
const ORDER = [16, 17, 18, 0, 8, 7, 9, 6, 10, 5, 11, 4, 12, 3, 13, 2, 14, 1, 15];

exit(main($argv));

function main(array $argv): int
{
    if (count($argv) < 3) {
        fwrite(STDERR, "Usage: extract-fs2340.php FIRMWARE.isu.bin OUTDIR\n");
        return 1;
    }
    $path   = $argv[1];
    $outdir = $argv[2];

    $fw = @file_get_contents($path);
    if ($fw === false) {
        fwrite(STDERR, "Cannot read $path\n");
        return 1;
    }

    $enco = strpos($fw, 'enco');
    if ($enco === false) {
        fwrite(STDERR, "No \"enco\" marker found in $path\n");
        return 2;
    }
    $base = $enco - 0x80; //start of the .sap.bin part

    //read the record table: id, offset, comp_size, next_id, uncomp_size
    $recs = [];
    $i    = $base + 0x90;
    while (true) {
        $r = array_values(unpack('V5', substr($fw, $i, 20)));
        //r[0]=id r[1]=offset r[2]=comp_size r[3]=next_id r[4]=uncomp_size
        if ($r[0] === 0 || !($r[2] < 0x10000) || !(0 < $r[4] && $r[4] <= 0x5000)) {
            break;
        }
        $recs[$r[0]] = $r;
        $i += 20;
    }

    //decompress each block and verify marker + CRC + uncompressed size
    $blocks = [];
    foreach ($recs as $r) {
        [$id, $off, $cs, $nxt, $us] = $r;
        $o      = $base + $off - 0x12000;
        $stream = substr($fw, $o + 1, $cs - 1);

        $crc    = crc16Genibus($stream);
        $marker = ord($fw[$o]);
        $trail  = substr($fw, $o + $cs, 2);
        if ($marker !== 0x63 || $trail !== pack('n', $crc)) {
            fwrite(STDERR, sprintf("Block 0x%x: bad marker or CRC\n", $id));
            return 3;
        }

        $data = inflate($stream);
        if (strlen($data) !== $us) {
            fwrite(STDERR, sprintf("Block 0x%x: size %d != expected %d\n", $id, strlen($data), $us));
            return 3;
        }
        $blocks[$id] = $data;
    }

    if (!is_dir($outdir) && !mkdir($outdir, 0755, true) && !is_dir($outdir)) {
        fwrite(STDERR, "Cannot create $outdir\n");
        return 1;
    }

    //a chain head is an id that is not the "next" of any record
    $nexts = [];
    foreach ($recs as $r) {
        $nexts[$r[3]] = true;
    }
    $n = 0;
    foreach (array_keys($recs) as $head) {
        if (isset($nexts[$head])) {
            continue;
        }
        $data = '';
        $cur  = $head;
        while (isset($recs[$cur])) {
            $data .= $blocks[$cur];
            $cur = $recs[$cur][3];
        }
        $name = sprintf('%s/chain%d_id%08x.bin', $outdir, $n, $head);
        file_put_contents($name, $data);
        echo "$name: " . strlen($data) . " bytes\n";
        $n++;
    }

    return 0;
}

/**
 * CRC-16/GENIBUS over $data (poly 0x1021, init 0xFFFF, xorout 0xFFFF).
 * Equivalent to Python's binascii.crc_hqx(data, 0xFFFF) ^ 0xFFFF.
 */
function crc16Genibus(string $data): int
{
    $crc = 0xFFFF;
    $len = strlen($data);
    for ($i = 0; $i < $len; $i++) {
        $crc ^= ord($data[$i]) << 8;
        for ($b = 0; $b < 8; $b++) {
            $crc = ($crc & 0x8000)
                ? (($crc << 1) ^ 0x1021) & 0xFFFF
                : ($crc << 1) & 0xFFFF;
        }
    }
    return $crc ^ 0xFFFF;
}

/**
 * MSB-first bit reader over a byte string. Reads past the end return 0 bits
 * (the Python version pads with two zero bytes).
 */
class Bits
{
    private string $data;
    private int $bitlen;
    public int $pos = 0;

    public function __construct(string $data)
    {
        $this->data   = $data;
        $this->bitlen = strlen($data) * 8;
    }

    /** Read $k bits MSB-first and advance. */
    public function get(int $k): int
    {
        $v = $this->peek($k);
        $this->pos += $k;
        return $v;
    }

    /** Read $k bits MSB-first without advancing. */
    public function peek(int $k): int
    {
        $v   = 0;
        $pos = $this->pos;
        for ($j = 0; $j < $k; $j++) {
            $v <<= 1;
            if ($pos < $this->bitlen) {
                $byte = ord($this->data[$pos >> 3]);
                $bit  = ($byte >> (7 - ($pos & 7))) & 1;
                $v |= $bit;
            }
            $pos++;
        }
        return $v;
    }
}

/**
 * Build a canonical Huffman decode table from a list of code lengths.
 * Returns [symbols, sizes] indexed by the next 15 bits (0..32767).
 */
function buildTable(array $lengths): array
{
    $sym  = array_fill(0, 1 << 15, 0);
    $size = array_fill(0, 1 << 15, 0);
    $code = 0;
    for ($len = 1; $len <= 15; $len++) {
        foreach ($lengths as $s => $l) {
            if ($l === $len) {
                $start = $code << (15 - $len);
                $end   = ($code + 1) << (15 - $len);
                for ($x = $start; $x < $end; $x++) {
                    $sym[$x]  = $s;
                    $size[$x] = $len;
                }
                $code++;
            }
        }
        $code <<= 1;
    }
    return [$sym, $size];
}

/** Decode one symbol from the bit stream using a table from buildTable(). */
function decodeSym(Bits $b, array $table): int
{
    [$sym, $size] = $table;
    $idx = $b->peek(15);
    $b->pos += $size[$idx];
    return $sym[$idx];
}

/**
 * Inflate a raw DEFLATE stream that is encoded MSB-first (RFC 1951 with the
 * bit order reversed, as used by the FS2340 firmware).
 */
function inflate(string $data): string
{
    static $fixed = null;
    if ($fixed === null) {
        $litLen = array_merge(
            array_fill(0, 144, 8),
            array_fill(0, 112, 9),
            array_fill(0, 24, 7),
            array_fill(0, 8, 8)
        );
        $fixed = [buildTable($litLen), buildTable(array_fill(0, 30, 5))];
    }

    $b   = new Bits($data);
    $out = '';
    while (true) {
        $final = $b->get(1);
        $btype = $b->get(2);

        if ($btype === 0) {
            //stored
            $b->pos = ($b->pos + 7) & ~7;
            $n = $b->get(16);
            $b->get(16);
            $byteOff = intdiv($b->pos, 8);
            $out    .= substr($data, $byteOff, $n);
            $b->pos += 8 * $n;
            if ($final) {
                return $out;
            }
            continue;
        }

        if ($btype === 1) {
            [$lt, $dt] = $fixed;
        } else {
            //dynamic Huffman
            $nlit  = $b->get(5) + 257;
            $ndist = $b->get(5) + 1;
            $ncl   = $b->get(4) + 4;
            $cl    = array_fill(0, 19, 0);
            for ($i = 0; $i < $ncl; $i++) {
                $cl[ORDER[$i]] = $b->get(3);
            }
            $ct   = buildTable($cl);
            $lens = [];
            while (count($lens) < $nlit + $ndist) {
                $s = decodeSym($b, $ct);
                if ($s < 16) {
                    $lens[] = $s;
                } elseif ($s === 16) {
                    $rep  = 3 + $b->get(2);
                    $prev = $lens[count($lens) - 1];
                    for ($r = 0; $r < $rep; $r++) {
                        $lens[] = $prev;
                    }
                } elseif ($s === 17) {
                    $rep = 3 + $b->get(3);
                    for ($r = 0; $r < $rep; $r++) {
                        $lens[] = 0;
                    }
                } else {
                    $rep = 11 + $b->get(7);
                    for ($r = 0; $r < $rep; $r++) {
                        $lens[] = 0;
                    }
                }
            }
            $lt = buildTable(array_slice($lens, 0, $nlit));
            $dt = buildTable(array_slice($lens, $nlit));
        }

        while (($s = decodeSym($b, $lt)) !== 256) {
            if ($s < 256) {
                $out .= chr($s);
                continue;
            }
            $n = LB[$s - 257] + $b->get(LE[$s - 257]);
            $d = decodeSym($b, $dt);
            $d = DB[$d] + $b->get(DE[$d]);
            //copy $n bytes from $d back; overlapping copies are intentional
            $outLen = strlen($out);
            for ($c = 0; $c < $n; $c++) {
                $out .= $out[$outLen - $d + $c];
            }
        }

        if ($final) {
            return $out;
        }
    }
}
