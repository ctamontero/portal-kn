<?php

namespace App\Support\Qr;

/**
 * 2.39 · Código QR sin dependencias (modo byte UTF-8, corrección M, versiones 1 a 20: hasta 666 bytes).
 * Sirve para el QR de los comprobantes de pago electrónicos: en pantalla (SVG) y en el PDF (cuadritos).
 */
class QrCode
{
    /** Versión => [códigos de corrección por bloque, bloques grupo 1, datos por bloque g1, bloques grupo 2, datos por bloque g2] (nivel M). */
    private const BLOCKS = [
        1 => [10, 1, 16, 0, 0], 2 => [16, 1, 28, 0, 0], 3 => [26, 1, 44, 0, 0], 4 => [18, 2, 32, 0, 0], 5 => [24, 2, 43, 0, 0],
        6 => [16, 4, 27, 0, 0], 7 => [18, 4, 31, 0, 0], 8 => [22, 2, 38, 2, 39], 9 => [22, 3, 36, 2, 37], 10 => [26, 4, 43, 1, 44],
        11 => [30, 1, 50, 4, 51], 12 => [22, 6, 36, 2, 37], 13 => [22, 8, 37, 1, 38], 14 => [24, 4, 40, 5, 41], 15 => [24, 5, 41, 5, 42],
        16 => [28, 7, 45, 3, 46], 17 => [28, 10, 46, 1, 47], 18 => [26, 9, 43, 4, 44], 19 => [26, 3, 44, 11, 45], 20 => [26, 3, 41, 13, 42],
    ];

    private const ALIGN = [
        2 => [6, 18], 3 => [6, 22], 4 => [6, 26], 5 => [6, 30], 6 => [6, 34], 7 => [6, 22, 38], 8 => [6, 24, 42], 9 => [6, 26, 46],
        10 => [6, 28, 50], 11 => [6, 30, 54], 12 => [6, 32, 58], 13 => [6, 34, 62], 14 => [6, 26, 46, 66], 15 => [6, 26, 48, 70],
        16 => [6, 26, 50, 74], 17 => [6, 30, 54, 78], 18 => [6, 30, 56, 82], 19 => [6, 30, 58, 86], 20 => [6, 34, 62, 90],
    ];

    /** @var list<list<bool>> */
    private array $m = [];

    /** @var list<list<bool>> módulos reservados (patrones y formato) */
    private array $fixed = [];

    private int $size = 0;

    /** @return list<list<bool>> matriz de módulos (true = negro), sin zona de silencio */
    public static function matrix(string $text): array
    {
        return (new self)->encode($text);
    }

    /** SVG listo para incrustar en HTML (escala con su contenedor). */
    public static function svg(string $text, int $px = 160): string
    {
        $m = self::matrix($text);
        $n = count($m);
        $q = 4;
        $d = '';
        foreach ($m as $y => $row) {
            foreach ($row as $x => $on) {
                if ($on) {
                    $d .= 'M'.($x + $q).' '.($y + $q).'h1v1h-1z';
                }
            }
        }
        $t = $n + 2 * $q;

        return '<svg xmlns="http://www.w3.org/2000/svg" width="'.$px.'" height="'.$px.'" viewBox="0 0 '.$t.' '.$t.'" shape-rendering="crispEdges" role="img" aria-label="Código QR">'
            .'<rect width="100%" height="100%" fill="#fff"/><path d="'.$d.'" fill="#000"/></svg>';
    }

    /** @return list<list<bool>> */
    private function encode(string $text): array
    {
        $len = strlen($text);
        $version = null;
        foreach (self::BLOCKS as $v => [, $b1, $d1, $b2, $d2]) {
            $capacityBits = ($b1 * $d1 + $b2 * $d2) * 8;
            if (4 + ($v < 10 ? 8 : 16) + 8 * $len <= $capacityBits) {
                $version = $v;
                break;
            }
        }
        if ($version === null) {
            throw new \InvalidArgumentException('Texto demasiado largo para el código QR.');
        }
        [$ec, $b1, $d1, $b2, $d2] = self::BLOCKS[$version];
        $dataCodewords = $b1 * $d1 + $b2 * $d2;

        // Flujo de bits: modo byte (0100), longitud, datos, terminador y relleno
        $bits = '0100'.str_pad(decbin($len), $version < 10 ? 8 : 16, '0', STR_PAD_LEFT);
        for ($i = 0; $i < $len; $i++) {
            $bits .= str_pad(decbin(ord($text[$i])), 8, '0', STR_PAD_LEFT);
        }
        $bits .= str_repeat('0', min(4, $dataCodewords * 8 - strlen($bits)));
        $bits .= str_repeat('0', (8 - strlen($bits) % 8) % 8);
        $data = array_map('bindec', str_split($bits, 8));
        for ($pad = 0; count($data) < $dataCodewords; $pad ^= 1) {
            $data[] = $pad ? 0x11 : 0xEC;
        }

        // Bloques con su corrección Reed-Solomon, intercalados
        $blocks = [];
        $pos = 0;
        foreach ([[$b1, $d1], [$b2, $d2]] as [$count, $size]) {
            for ($i = 0; $i < $count; $i++) {
                $chunk = array_slice($data, $pos, $size);
                $pos += $size;
                $blocks[] = [$chunk, self::reedSolomon($chunk, $ec)];
            }
        }
        $final = [];
        for ($i = 0, $max = max($d1, $d2); $i < $max; $i++) {
            foreach ($blocks as [$d]) {
                if (isset($d[$i])) {
                    $final[] = $d[$i];
                }
            }
        }
        for ($i = 0; $i < $ec; $i++) {
            foreach ($blocks as [, $e]) {
                $final[] = $e[$i];
            }
        }
        $stream = '';
        foreach ($final as $cw) {
            $stream .= str_pad(decbin($cw), 8, '0', STR_PAD_LEFT);
        }
        $stream .= str_repeat('0', match (true) { $version === 1 => 0, $version <= 6 => 7, $version <= 13 => 0, default => 3 });

        $this->size = 17 + 4 * $version;
        $this->m = array_fill(0, $this->size, array_fill(0, $this->size, false));
        $this->fixed = $this->m;
        $this->placePatterns($version);
        $this->placeData($stream);

        // La máscara con menos penalización
        $best = null;
        $bestScore = PHP_INT_MAX;
        for ($mask = 0; $mask < 8; $mask++) {
            $candidate = $this->withMask($mask, $version);
            $score = self::penalty($candidate);
            if ($score < $bestScore) {
                [$best, $bestScore] = [$candidate, $score];
            }
        }

        return $best;
    }

    private function set(int $x, int $y, bool $on): void
    {
        $this->m[$y][$x] = $on;
        $this->fixed[$y][$x] = true;
    }

    private function placePatterns(int $version): void
    {
        $n = $this->size;
        foreach ([[0, 0], [$n - 7, 0], [0, $n - 7]] as [$fx, $fy]) {
            for ($dy = -1; $dy <= 7; $dy++) {
                for ($dx = -1; $dx <= 7; $dx++) {
                    $x = $fx + $dx;
                    $y = $fy + $dy;
                    if ($x < 0 || $y < 0 || $x >= $n || $y >= $n) {
                        continue;
                    }
                    $in = $dx >= 0 && $dx <= 6 && $dy >= 0 && $dy <= 6;
                    $on = $in && ($dx === 0 || $dx === 6 || $dy === 0 || $dy === 6 || ($dx >= 2 && $dx <= 4 && $dy >= 2 && $dy <= 4));
                    $this->set($x, $y, $on);
                }
            }
        }
        for ($i = 8; $i < $n - 8; $i++) {
            $this->set($i, 6, $i % 2 === 0);
            $this->set(6, $i, $i % 2 === 0);
        }
        $centers = self::ALIGN[$version] ?? [];
        $last = count($centers) - 1;
        foreach ($centers as $i => $cy) {
            foreach ($centers as $j => $cx) {
                if (($i === 0 && $j === 0) || ($i === 0 && $j === $last) || ($i === $last && $j === 0)) {
                    continue;   // se cruzaría con un patrón de posición
                }
                for ($dy = -2; $dy <= 2; $dy++) {
                    for ($dx = -2; $dx <= 2; $dx++) {
                        $this->set($cx + $dx, $cy + $dy, max(abs($dx), abs($dy)) !== 1);
                    }
                }
            }
        }
        $this->set(8, $n - 8, true);   // módulo oscuro
        // Reservar las zonas de formato (se escriben con la máscara)
        for ($i = 0; $i < 9; $i++) {
            $this->fixed[8][$i] = $this->fixed[$i][8] = true;
        }
        for ($i = 0; $i < 8; $i++) {
            $this->fixed[8][$n - 1 - $i] = $this->fixed[$n - 1 - $i][8] = true;
        }
        if ($version >= 7) {
            $info = self::bch($version, 0x1F25, 12);
            for ($i = 0; $i < 18; $i++) {
                $bit = (($info >> $i) & 1) === 1;
                $a = intdiv($i, 3);
                $b = $n - 11 + $i % 3;
                $this->set($a, $b, $bit);
                $this->set($b, $a, $bit);
            }
        }
    }

    private function placeData(string $stream): void
    {
        $n = $this->size;
        $i = 0;
        $len = strlen($stream);
        $up = true;
        for ($right = $n - 1; $right >= 1; $right -= 2) {
            if ($right === 6) {
                $right = 5;
            }
            for ($k = 0; $k < $n; $k++) {
                $y = $up ? $n - 1 - $k : $k;
                for ($c = 0; $c < 2; $c++) {
                    $x = $right - $c;
                    if ($this->fixed[$y][$x]) {
                        continue;
                    }
                    $this->m[$y][$x] = $i < $len && $stream[$i] === '1';
                    $i++;
                }
            }
            $up = ! $up;
        }
    }

    /** @return list<list<bool>> */
    private function withMask(int $mask, int $version): array
    {
        $n = $this->size;
        $m = $this->m;
        for ($y = 0; $y < $n; $y++) {
            for ($x = 0; $x < $n; $x++) {
                if ($this->fixed[$y][$x]) {
                    continue;
                }
                $flip = match ($mask) {
                    0 => ($x + $y) % 2 === 0,
                    1 => $y % 2 === 0,
                    2 => $x % 3 === 0,
                    3 => ($x + $y) % 3 === 0,
                    4 => (intdiv($y, 2) + intdiv($x, 3)) % 2 === 0,
                    5 => ($x * $y) % 2 + ($x * $y) % 3 === 0,
                    6 => (($x * $y) % 2 + ($x * $y) % 3) % 2 === 0,
                    default => (($x + $y) % 2 + ($x * $y) % 3) % 2 === 0,
                };
                if ($flip) {
                    $m[$y][$x] = ! $m[$y][$x];
                }
            }
        }
        // Formato: nivel M (00) + máscara, con su BCH y la máscara fija 101010000010010
        $format = (self::bch((0b00 << 3) | $mask, 0x537, 10)) ^ 0x5412;
        for ($i = 0; $i < 15; $i++) {
            $bit = (($format >> $i) & 1) === 1;
            // Copia 1, alrededor del patrón superior izquierdo
            if ($i < 6) {
                $m[$i][8] = $bit;
            } elseif ($i < 8) {
                $m[$i + 1][8] = $bit;
            } else {
                $m[8][14 - $i + ($i === 8 ? 1 : 0)] = $bit;
            }
            // Copia 2, repartida entre los otros dos patrones
            if ($i < 8) {
                $m[8][$n - 1 - $i] = $bit;
            } else {
                $m[$n - 15 + $i][8] = $bit;
            }
        }
        $m[$n - 8][8] = true;

        return $m;
    }

    /** Valor con su código BCH: (valor << grado) | resto. */
    private static function bch(int $value, int $poly, int $degree): int
    {
        $rem = $value << $degree;
        $top = self::bitLength($poly) - 1;
        for ($bit = self::bitLength($rem) - 1; $bit >= $top; $bit--) {
            if (($rem >> $bit) & 1) {
                $rem ^= $poly << ($bit - $top);
            }
        }

        return ($value << $degree) | $rem;
    }

    private static function bitLength(int $v): int
    {
        $n = 0;
        for (; $v > 0; $v >>= 1) {
            $n++;
        }

        return $n;
    }

    /** @param list<int> $data @return list<int> */
    private static function reedSolomon(array $data, int $degree): array
    {
        static $exp = null, $log = null;
        if ($exp === null) {
            $exp = array_fill(0, 512, 0);
            $log = array_fill(0, 256, 0);
            $x = 1;
            for ($i = 0; $i < 255; $i++) {
                $exp[$i] = $x;
                $log[$x] = $i;
                $x <<= 1;
                if ($x & 0x100) {
                    $x ^= 0x11D;
                }
            }
            for ($i = 255; $i < 512; $i++) {
                $exp[$i] = $exp[$i - 255];
            }
        }
        $mul = fn (int $a, int $b) => $a === 0 || $b === 0 ? 0 : $exp[$log[$a] + $log[$b]];
        // Polinomio generador
        $gen = [1];
        for ($i = 0; $i < $degree; $i++) {
            $next = array_fill(0, count($gen) + 1, 0);
            foreach ($gen as $j => $g) {
                $next[$j] ^= $g;
                $next[$j + 1] ^= $mul($g, $exp[$i]);
            }
            $gen = $next;
        }
        $res = array_fill(0, $degree, 0);
        foreach ($data as $byte) {
            $factor = $byte ^ array_shift($res);
            $res[] = 0;
            for ($j = 0; $j < $degree; $j++) {
                $res[$j] ^= $mul($gen[$j + 1], $factor);
            }
        }

        return $res;
    }

    /** Penalización de la norma (reglas 1 a 4) para elegir la máscara. */
    private static function penalty(array $m): int
    {
        $n = count($m);
        $score = 0;
        $dark = 0;
        for ($a = 0; $a < $n; $a++) {
            foreach ([true, false] as $rows) {
                $run = 1;
                $line = '';
                for ($b = 0; $b < $n; $b++) {
                    $v = $rows ? $m[$a][$b] : $m[$b][$a];
                    $line .= $v ? '1' : '0';
                    if ($b > 0 && $v === ($rows ? $m[$a][$b - 1] : $m[$b - 1][$a])) {
                        $run++;
                    } else {
                        if ($run >= 5) {
                            $score += $run - 2;
                        }
                        $run = 1;
                    }
                }
                if ($run >= 5) {
                    $score += $run - 2;
                }
                $score += 40 * (substr_count($line, '10111010000') + substr_count($line, '00001011101'));
            }
            for ($b = 0; $b < $n; $b++) {
                $dark += $m[$a][$b] ? 1 : 0;
                if ($a < $n - 1 && $b < $n - 1 && $m[$a][$b] === $m[$a][$b + 1] && $m[$a][$b] === $m[$a + 1][$b] && $m[$a][$b] === $m[$a + 1][$b + 1]) {
                    $score += 3;
                }
            }
        }
        $score += 10 * intdiv(abs($dark * 20 - $n * $n * 10), $n * $n);

        return $score;
    }
}
