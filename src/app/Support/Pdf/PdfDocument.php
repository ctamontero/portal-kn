<?php

namespace App\Support\Pdf;

/**
 * 2.16 · Generador PDF mínimo, sin dependencias (cartas y expedientes del portal). Fuentes estándar Helvetica
 * (normal, negrita, cursiva) con codificación WinAnsi (acentos y ñ), líneas, rectángulos, polilíneas y una imagen JPEG.
 * Coordenadas en puntos desde la esquina SUPERIOR izquierda (se convierten al sistema PDF al escribir).
 */
class PdfDocument
{
    private const WIDTHS = [
        'H' => [278, 278, 355, 556, 556, 889, 667, 191, 333, 333, 389, 584, 278, 333, 278, 278, 556, 556, 556, 556, 556, 556, 556, 556, 556, 556, 278, 278, 584, 584, 584, 556, 1015, 667, 667, 722, 722, 667, 611, 778, 722, 278, 500, 667, 556, 833, 722, 778, 667, 778, 722, 667, 611, 722, 667, 944, 667, 667, 611, 278, 278, 278, 469, 556, 333, 556, 556, 500, 556, 556, 278, 556, 556, 222, 222, 500, 222, 833, 556, 556, 556, 556, 333, 500, 278, 556, 500, 722, 500, 500, 500, 334, 260, 334, 584, 761, 556, 278, 222, 556, 333, 1000, 556, 556, 333, 1000, 667, 333, 1000, 278, 611, 278, 278, 222, 222, 333, 333, 350, 556, 1000, 333, 1000, 500, 333, 944, 278, 500, 667, 278, 333, 556, 556, 556, 556, 260, 556, 333, 737, 370, 556, 584, 333, 737, 333, 400, 584, 333, 333, 333, 556, 537, 278, 333, 333, 365, 556, 834, 834, 834, 611, 667, 667, 667, 667, 667, 667, 1000, 722, 667, 667, 667, 667, 278, 278, 278, 278, 722, 722, 778, 778, 778, 778, 778, 584, 778, 722, 722, 722, 722, 667, 667, 611, 556, 556, 556, 556, 556, 556, 889, 500, 556, 556, 556, 556, 278, 278, 278, 278, 556, 556, 556, 556, 556, 556, 556, 584, 611, 556, 556, 556, 556, 500, 556, 500],
        'B' => [278, 333, 474, 556, 556, 889, 722, 238, 333, 333, 389, 584, 278, 333, 278, 278, 556, 556, 556, 556, 556, 556, 556, 556, 556, 556, 333, 333, 584, 584, 584, 611, 975, 722, 722, 722, 722, 667, 611, 778, 722, 278, 556, 722, 611, 833, 722, 778, 667, 778, 722, 667, 611, 722, 667, 944, 667, 667, 611, 333, 278, 333, 584, 556, 333, 556, 611, 556, 611, 556, 333, 611, 611, 278, 278, 556, 278, 889, 611, 611, 611, 611, 389, 556, 333, 611, 556, 778, 556, 556, 500, 389, 280, 389, 584, 761, 556, 278, 278, 556, 500, 1000, 556, 556, 333, 1000, 667, 333, 1000, 278, 611, 278, 278, 278, 278, 500, 500, 350, 556, 1000, 333, 1000, 556, 333, 944, 278, 500, 667, 278, 333, 556, 556, 556, 556, 280, 556, 333, 737, 370, 556, 584, 333, 737, 333, 400, 584, 333, 333, 333, 611, 556, 278, 333, 333, 365, 556, 834, 834, 834, 611, 722, 722, 722, 722, 722, 722, 1000, 722, 667, 667, 667, 667, 278, 278, 278, 278, 722, 722, 778, 778, 778, 778, 778, 584, 778, 722, 722, 722, 722, 667, 667, 611, 556, 556, 556, 556, 556, 556, 889, 556, 556, 556, 556, 556, 278, 278, 278, 278, 611, 611, 611, 611, 611, 611, 611, 584, 611, 611, 611, 611, 611, 556, 611, 556],
        'I' => [278, 278, 355, 556, 556, 889, 667, 191, 333, 333, 389, 584, 278, 333, 278, 278, 556, 556, 556, 556, 556, 556, 556, 556, 556, 556, 278, 278, 584, 584, 584, 556, 1015, 667, 667, 722, 722, 667, 611, 778, 722, 278, 500, 667, 556, 833, 722, 778, 667, 778, 722, 667, 611, 722, 667, 944, 667, 667, 611, 278, 278, 278, 469, 556, 333, 556, 556, 500, 556, 556, 278, 556, 556, 222, 222, 500, 222, 833, 556, 556, 556, 556, 333, 500, 278, 556, 500, 722, 500, 500, 500, 334, 260, 334, 584, 761, 556, 278, 222, 556, 333, 1000, 556, 556, 333, 1000, 667, 333, 1000, 278, 611, 278, 278, 222, 222, 333, 333, 350, 556, 1000, 333, 1000, 500, 333, 944, 278, 500, 667, 278, 333, 556, 556, 556, 556, 260, 556, 333, 737, 370, 556, 584, 333, 737, 333, 400, 584, 333, 333, 333, 556, 537, 278, 333, 333, 365, 556, 834, 834, 834, 611, 667, 667, 667, 667, 667, 667, 1000, 722, 667, 667, 667, 667, 278, 278, 278, 278, 722, 722, 778, 778, 778, 778, 778, 584, 778, 722, 722, 722, 722, 667, 667, 611, 556, 556, 556, 556, 556, 556, 889, 500, 556, 556, 556, 556, 278, 278, 278, 278, 556, 556, 556, 556, 556, 556, 556, 584, 611, 556, 556, 556, 556, 500, 556, 500],
    ];

    private const FONTS = ['H' => 'Helvetica', 'B' => 'Helvetica-Bold', 'I' => 'Helvetica-Oblique'];

    /** @var list<array{w: float, h: float, ops: list<string>}> */
    private array $pages = [];

    private int $page = -1;

    private string $font = 'H';

    private float $size = 11;

    /** @var array<string, array{data: string, w: int, h: int}> */
    private array $images = [];

    public float $w = 595.28;

    public float $h = 841.89;

    public function __construct(private readonly string $title = '')
    {
    }

    public function addPage(bool $landscape = false): self
    {
        [$this->w, $this->h] = $landscape ? [841.89, 595.28] : [595.28, 841.89];
        $this->pages[] = ['w' => $this->w, 'h' => $this->h, 'ops' => []];
        $this->page = count($this->pages) - 1;

        return $this;
    }

    /** 2.52 · Volver a una hoja ya creada (p. ej. para numerar «hoja 1 de 3» al final). */
    public function page(int $index): self
    {
        if (isset($this->pages[$index])) {
            $this->page = $index;
            ['w' => $this->w, 'h' => $this->h] = $this->pages[$index];
        }

        return $this;
    }

    public function pageCount(): int
    {
        return count($this->pages);
    }

    public function font(string $style = 'H', float $size = 11): self
    {
        $this->font = isset(self::FONTS[$style]) ? $style : 'H';
        $this->size = $size;

        return $this;
    }

    public function color(int $r, int $g, int $b, bool $fill = true): self
    {
        $this->op(sprintf('%.3F %.3F %.3F %s', $r / 255, $g / 255, $b / 255, $fill ? 'rg' : 'RG'));

        return $this;
    }

    public function lineWidth(float $w): self
    {
        $this->op(sprintf('%.2F w', $w));

        return $this;
    }

    public function dash(?array $pattern = null): self
    {
        $this->op($pattern ? '['.implode(' ', $pattern).'] 0 d' : '[] 0 d');

        return $this;
    }

    /** Ancho del texto con la fuente actual (o la indicada). */
    public function width(string $text, ?string $style = null, ?float $size = null): float
    {
        $widths = self::WIDTHS[$style ?? $this->font];
        $sum = 0;
        foreach (str_split(self::encode($text)) as $ch) {
            $o = ord($ch);
            $sum += $o >= 32 ? $widths[$o - 32] : 0;
        }

        return $sum * ($size ?? $this->size) / 1000;
    }

    public function text(float $x, float $y, string $text, string $align = 'L'): self
    {
        if ($align !== 'L') {
            $x -= $align === 'R' ? $this->width($text) : $this->width($text) / 2;
        }
        $this->op(sprintf('BT /F%s %.2F Tf %.2F %.2F Td (%s) Tj ET', $this->font, $this->size, $x, $this->h - $y, self::escape(self::encode($text))));

        return $this;
    }

    /**
     * Párrafo ajustado al ancho. $y es la línea base de la primera línea; devuelve la línea base siguiente.
     * Las palabras entre **dobles asteriscos** van en negrita.
     */
    public function paragraph(float $x, float $y, float $width, string $text, float $leading = 1.45, bool $justify = false): float
    {
        $line = $this->size * $leading;
        foreach (preg_split('/\R/u', $text) as $para) {
            $words = [];
            $prevSpace = true;
            foreach (preg_split('/(\*\*[^*]+\*\*)/u', $para, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY) as $chunk) {
                $bold = str_starts_with($chunk, '**') && str_ends_with($chunk, '**');
                $chunk = $bold ? substr($chunk, 2, -2) : $chunk;
                $glue = ! $prevSpace && ! preg_match('/^\s/u', $chunk);   // «**Nombre**,» sin espacio antes de la coma
                foreach (preg_split('/\s+/u', $chunk, -1, PREG_SPLIT_NO_EMPTY) as $i => $w) {
                    $words[] = [$w, $bold ? 'B' : $this->font, 3 => $i === 0 && $glue && $words];
                }
                $prevSpace = (bool) preg_match('/\s$/u', $chunk);
            }
            if (! $words) {
                $y += $line;

                continue;
            }
            $space = $this->width(' ');
            $rows = [[]];
            $cur = 0;
            foreach ($words as $wd) {
                $ww = $this->width($wd[0], $wd[1]);
                $sep = $wd[3] ? 0 : $space;
                if ($rows[count($rows) - 1] && ! $wd[3] && $cur + $sep + $ww > $width) {
                    $rows[] = [];
                    $cur = 0;
                }
                $first = ! $rows[count($rows) - 1];
                $cur += ($first ? 0 : $sep) + $ww;
                $wd[3] = ! $first && $wd[3];
                $rows[count($rows) - 1][] = $wd + [2 => $ww];
            }
            $base = $this->font;
            foreach ($rows as $i => $row) {
                $total = array_sum(array_column($row, 2));
                $gaps = count(array_filter(array_slice($row, 1), fn ($w) => ! $w[3]));
                $gap = $justify && $i < count($rows) - 1 && $gaps > 0 ? ($width - $total) / $gaps : $space;
                $cx = $x;
                foreach ($row as $j => $wd) {
                    if ($j > 0 && ! $wd[3]) {
                        $cx += $gap;
                    }
                    $this->font = $wd[1];
                    $this->text($cx, $y, $wd[0]);
                    $cx += $wd[2];
                }
                $this->font = $base;
                $y += $line;
            }
        }

        return $y;
    }

    public function line(float $x1, float $y1, float $x2, float $y2): self
    {
        $this->op(sprintf('%.2F %.2F m %.2F %.2F l S', $x1, $this->h - $y1, $x2, $this->h - $y2));

        return $this;
    }

    /** @param  list<array{0: float, 1: float}>  $points */
    public function polyline(array $points, bool $close = false, bool $fill = false): self
    {
        if (count($points) < 2) {
            return $this;
        }
        $ops = sprintf('%.2F %.2F m', $points[0][0], $this->h - $points[0][1]);
        foreach (array_slice($points, 1) as $p) {
            $ops .= sprintf(' %.2F %.2F l', $p[0], $this->h - $p[1]);
        }
        $this->op($ops.($close ? ' h' : '').($fill ? ' B' : ' S'));

        return $this;
    }

    public function rect(float $x, float $y, float $w, float $h, string $style = 'S'): self
    {
        $this->op(sprintf('%.2F %.2F %.2F %.2F re %s', $x, $this->h - $y - $h, $w, $h, ['S' => 'S', 'F' => 'f', 'FD' => 'B'][$style] ?? 'S'));

        return $this;
    }

    public function circle(float $cx, float $cy, float $r, string $style = 'F'): self
    {
        $k = 0.5523 * $r;
        $y = $this->h - $cy;
        $this->op(sprintf('%.2F %.2F m %.2F %.2F %.2F %.2F %.2F %.2F c %.2F %.2F %.2F %.2F %.2F %.2F c %.2F %.2F %.2F %.2F %.2F %.2F c %.2F %.2F %.2F %.2F %.2F %.2F c %s',
            $cx + $r, $y, $cx + $r, $y + $k, $cx + $k, $y + $r, $cx, $y + $r, $cx - $k, $y + $r, $cx - $r, $y + $k, $cx - $r, $y,
            $cx - $r, $y - $k, $cx - $k, $y - $r, $cx, $y - $r, $cx + $k, $y - $r, $cx + $r, $y - $k, $cx + $r, $y, ['S' => 'S', 'F' => 'f', 'FD' => 'B'][$style] ?? 'f'));

        return $this;
    }

    /** Imagen JPEG (ancho en puntos; alto proporcional si no se da). */
    public function jpeg(string $path, float $x, float $y, float $w, ?float $h = null): self
    {
        if (! is_readable($path) || ! ($info = @getimagesize($path)) || $info[2] !== IMAGETYPE_JPEG) {
            return $this;
        }
        $key = 'Im'.(count($this->images) + 1);
        foreach ($this->images as $k => $img) {
            if ($img['path'] === $path) {
                $key = $k;
            }
        }
        $this->images[$key] ??= ['path' => $path, 'data' => file_get_contents($path), 'w' => $info[0], 'h' => $info[1], 'gray' => ($info['channels'] ?? 3) === 1];
        $h ??= $w * $info[1] / $info[0];
        $this->op(sprintf('q %.2F 0 0 %.2F %.2F %.2F cm /%s Do Q', $w, $h, $x, $this->h - $y - $h, $key));

        return $this;
    }

    public function output(): string
    {
        $objs = [];
        $n = 2;   // 1 = catálogo, 2 = páginas
        $fontIds = [];
        foreach (self::FONTS as $k => $name) {
            $fontIds[$k] = ++$n;
            $objs[$n] = "<< /Type /Font /Subtype /Type1 /BaseFont /{$name} /Encoding /WinAnsiEncoding >>";
        }
        $imageIds = [];
        foreach ($this->images as $k => $img) {
            $imageIds[$k] = ++$n;
            $objs[$n] = ['dict' => '<< /Type /XObject /Subtype /Image /Width '.$img['w'].' /Height '.$img['h'].' /ColorSpace /'.($img['gray'] ? 'DeviceGray' : 'DeviceRGB')
                .' /BitsPerComponent 8 /Filter /DCTDecode /Length '.strlen($img['data']).' >>', 'stream' => $img['data']];
        }
        $fontRes = implode(' ', array_map(fn ($k, $id) => "/F{$k} {$id} 0 R", array_keys($fontIds), $fontIds));
        $imgRes = implode(' ', array_map(fn ($k, $id) => "/{$k} {$id} 0 R", array_keys($imageIds), $imageIds));
        $kids = [];
        foreach ($this->pages as $p) {
            $content = implode("\n", $p['ops']);
            $cid = ++$n;
            $objs[$cid] = ['dict' => '<< /Length '.strlen($content).' >>', 'stream' => $content];
            $pid = ++$n;
            $kids[] = "{$pid} 0 R";
            $objs[$pid] = sprintf('<< /Type /Page /Parent 2 0 R /MediaBox [0 0 %.2F %.2F] /Contents %d 0 R /Resources << /Font << %s >>%s >> >>',
                $p['w'], $p['h'], $cid, $fontRes, $imgRes ? " /XObject << {$imgRes} >>" : '');
        }
        $objs[1] = '<< /Type /Catalog /Pages 2 0 R >>';
        $objs[2] = '<< /Type /Pages /Kids ['.implode(' ', $kids).'] /Count '.count($kids).' >>';
        $info = ++$n;
        $objs[$info] = '<< /Title ('.self::escape(self::encode($this->title)).') /Producer (Portal KN) /CreationDate (D:'.date('YmdHis').') >>';
        ksort($objs);

        $pdf = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n";
        $offsets = [];
        foreach ($objs as $id => $obj) {
            $offsets[$id] = strlen($pdf);
            $pdf .= "{$id} 0 obj\n".(is_array($obj) ? $obj['dict']."\nstream\n".$obj['stream']."\nendstream" : $obj)."\nendobj\n";
        }
        $xref = strlen($pdf);
        $pdf .= 'xref'."\n0 ".($n + 1)."\n0000000000 65535 f \n";
        for ($i = 1; $i <= $n; $i++) {
            $pdf .= sprintf("%010d 00000 n \n", $offsets[$i] ?? 0);
        }

        return $pdf."trailer\n<< /Size ".($n + 1)." /Root 1 0 R /Info {$info} 0 R >>\nstartxref\n{$xref}\n%%EOF\n";
    }

    private function op(string $op): void
    {
        if ($this->page < 0) {
            $this->addPage();
        }
        $this->pages[$this->page]['ops'][] = $op;
    }

    private static function encode(string $text): string
    {
        $text = strtr($text, ['–' => '-', '—' => '-', '“' => '"', '”' => '"', '‘' => "'", '’' => "'", '…' => '...', '·' => '·', '•' => '·', '✓' => 'v', '⚠' => '!']);
        $out = @iconv('UTF-8', 'Windows-1252//TRANSLIT', $text);

        return $out === false ? preg_replace('/[^\x20-\x7E]/', '?', $text) : $out;
    }

    private static function escape(string $s): string
    {
        return strtr($s, ['\\' => '\\\\', '(' => '\\(', ')' => '\\)', "\r" => '', "\n" => ' ']);
    }
}
