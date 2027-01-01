<?php

namespace App\Domain\Orders\Documents;

use App\Support\Pdf\PdfDocument;

/**
 * 2.52 · Base de los documentos para clientes con la imagen de la empresa: logo de Soluciones Liven, azul marino,
 * azul y rojo de la marca. Trabaja con un arreglo de datos ya armado (ServiceDocuments::viewModel), sin consultar la base.
 */
abstract class BrandedPdf
{
    public const NAVY = [7, 26, 66];

    public const BLUE = [23, 61, 145];

    public const RED = [227, 6, 19];

    public const SKY = [0, 141, 212];

    public const INK = [19, 33, 61];

    public const MUTED = [93, 107, 133];

    public const SOFT = [243, 246, 251];

    public const LINE = [214, 222, 235];

    protected const L = 42;

    protected const R = 553.28;

    protected PdfDocument $pdf;

    protected array $d;

    /** @return array{name: string, pdf: string} */
    abstract public function make(array $d): array;

    protected function start(array $d, string $title): void
    {
        $this->d = $d;
        $this->pdf = new PdfDocument($title.' '.($d['number'] ?? ''));
    }

    protected function c(array $rgb, bool $fill = true): PdfDocument
    {
        return $this->pdf->color($rgb[0], $rgb[1], $rgb[2], $fill);
    }

    /** Encabezado de la primera hoja: logo, datos de la empresa, título y número. Devuelve la y siguiente. */
    protected function header(string $title, string $subtitle, array $chips = []): float
    {
        $pdf = $this->pdf;
        $pdf->addPage();
        $co = $this->d['company'];
        $this->c(self::NAVY)->rect(0, 0, $pdf->w, 6, 'F');
        $this->c(self::RED)->rect(0, 6, $pdf->w, 2.2, 'F');
        $logo = $this->d['logo'] ?? null;
        if ($logo && is_file($logo)) {
            $pdf->jpeg($logo, self::L, 22, 128);
        }
        $y = 34;
        $pdf->font('B', 10.5);
        $this->c(self::NAVY)->text(self::R, $y, (string) $co['legal_name'], 'R');
        $pdf->font('H', 8.3);
        $this->c(self::MUTED);
        foreach (array_filter([
            trim(($co['brand'] ? 'Marca comercial '.$co['brand'] : '').($co['rnc'] ? ' · RNC '.$co['rnc'] : '')),
            $co['address'],
            trim(implode(' · ', array_filter([$co['phone'] ? 'Tel. '.$co['phone'] : null, $co['whatsapp'] ? 'WhatsApp '.$co['whatsapp'] : null]))),
            $co['email'],
        ]) as $line) {
            $y += 11;
            $pdf->text(self::R, $y, (string) $line, 'R');
        }
        $y = max($y, 74) + 18;
        $this->c(self::LINE, false)->lineWidth(0.8)->line(self::L, $y, self::R, $y);
        $y += 26;
        $pdf->font('B', 17);
        $this->c(self::NAVY);
        $y = $pdf->paragraph(self::L, $y, 360, $title, 1.15) - 6;
        $pdf->font('H', 9.5);
        $this->c(self::MUTED)->text(self::L, $y + 4, $subtitle);
        // fichas a la derecha (número, fecha…)
        $cy = $y - 30 - (count($chips) > 2 ? 12 : 0);
        foreach ($chips as [$k, $v]) {
            $pdf->font('H', 7.5);
            $this->c(self::MUTED)->text(self::R, $cy, mb_strtoupper($k), 'R');
            $pdf->font('B', 10);
            $this->c(self::BLUE)->text(self::R, $cy + 12, (string) $v, 'R');
            $cy += 26;
        }
        $this->c(self::INK);

        return max($y + 22, $cy + 2);
    }

    /** Título de sección: barra roja corta y texto azul marino, con línea. */
    protected function section(float $y, string $title): float
    {
        $y = $this->ensure($y, 60);
        $this->c(self::RED)->rect(self::L, $y - 10, 3.5, 13, 'F');
        $this->pdf->font('B', 11);
        $this->c(self::NAVY)->text(self::L + 10, $y, $title);
        $this->c(self::LINE, false)->lineWidth(0.6)->line(self::L, $y + 6, self::R, $y + 6);
        $this->c(self::INK);

        return $y + 22;
    }

    protected function para(float $y, string $text, float $size = 9.3, bool $justify = true, array $color = self::INK, string $style = 'H'): float
    {
        $y = $this->ensure($y, $size * 3);
        $this->pdf->font($style, $size);
        $this->c($color);

        return $this->paragraphPaged(self::L, $y, self::R - self::L, $text, $size, $justify);
    }

    /** Párrafo que sigue en la hoja siguiente si no cabe. */
    protected function paragraphPaged(float $x, float $y, float $w, string $text, float $size, bool $justify = true): float
    {
        foreach (preg_split('/\R/u', $text) as $p) {
            foreach ($this->wrap($p, $w, $size) as $i => $chunk) {
                $y = $this->ensure($y, $size * 1.5);
                $y = $this->pdf->paragraph($x, $y, $w, $chunk, 1.42, $justify);
            }
        }

        return $y;
    }

    /**
     * Parte un párrafo en trozos de ~6 líneas para poder pasar de hoja entre trozos.
     *
     * @return list<string>
     */
    private function wrap(string $p, float $w, float $size): array
    {
        $words = preg_split('/\s+/u', trim($p), -1, PREG_SPLIT_NO_EMPTY);
        if (! $words) {
            return [''];
        }
        $out = [];
        $cur = '';
        $lines = 0;
        $lineW = 0;
        foreach ($words as $word) {
            $ww = $this->pdf->width(str_replace('**', '', $word).' ', 'H', $size);
            if ($lineW + $ww > $w) {
                $lines++;
                $lineW = 0;
                if ($lines >= 6 && substr_count($cur, '**') % 2 === 0) {
                    $out[] = trim($cur);
                    $cur = '';
                    $lines = 0;
                }
            }
            $lineW += $ww;
            $cur .= $word.' ';
        }
        $out[] = trim($cur);

        return $out;
    }

    /** Cuántas líneas ocupa un texto en un ancho (sin negritas). */
    protected function lineCount(string $text, float $w, string $style, float $size): int
    {
        $n = 0;
        foreach (preg_split('/\R/u', $text) as $p) {
            $lineW = 0;
            $n++;
            foreach (preg_split('/\s+/u', trim(str_replace('**', '', $p)), -1, PREG_SPLIT_NO_EMPTY) as $word) {
                $ww = $this->pdf->width($word, $style, $size);
                $sp = $this->pdf->width(' ', $style, $size);
                if ($lineW > 0 && $lineW + $sp + $ww > $w) {
                    $n++;
                    $lineW = $ww;
                } else {
                    $lineW += ($lineW > 0 ? $sp : 0) + $ww;
                }
            }
        }

        return max(1, $n);
    }

    /**
     * Tabla con encabezado azul marino y filas alternas.
     *
     * @param  list<float>  $widths  proporciones de cada columna
     * @param  list<string>|null  $head
     * @param  list<list<string>>  $rows
     */
    protected function table(float $y, array $widths, ?array $head, array $rows, float $size = 8.8, array $boldCols = [0]): float
    {
        $pdf = $this->pdf;
        $total = self::R - self::L;
        $sum = array_sum($widths);
        $ws = array_map(fn ($w) => $total * $w / $sum, $widths);
        $pad = 5;
        $lead = $size * 1.35;
        $drawHead = function (float $y) use ($head, $ws, $pad, $size, $pdf) {
            if (! $head) {
                return $y;
            }
            $this->c(self::NAVY)->rect(self::L, $y, self::R - self::L, $size + 10, 'F');
            $x = self::L;
            $pdf->font('B', $size - 0.4);
            foreach ($head as $i => $h) {
                $this->c([255, 255, 255])->text($x + $pad, $y + $size + 3.5, (string) $h);
                $x += $ws[$i];
            }

            return $y + $size + 10;
        };
        $y = $this->ensure($y, 40);
        $y = $drawHead($y);
        foreach ($rows as $r => $row) {
            $hLines = 1;
            foreach ($row as $i => $cell) {
                $hLines = max($hLines, $this->lineCount((string) $cell, $ws[$i] - 2 * $pad, in_array($i, $boldCols, true) ? 'B' : 'H', $size));
            }
            $rowH = $hLines * $lead + 7;
            if ($y + $rowH > $pdf->h - 56) {
                $pdf->addPage();
                $y = $drawHead(54);
            }
            if ($r % 2 === 1) {
                $this->c(self::SOFT)->rect(self::L, $y, self::R - self::L, $rowH, 'F');
            }
            $x = self::L;
            foreach ($row as $i => $cell) {
                $pdf->font(in_array($i, $boldCols, true) ? 'B' : 'H', $size);
                $this->c(in_array($i, $boldCols, true) ? self::NAVY : self::INK);
                $pdf->paragraph($x + $pad, $y + $size + 2.5, $ws[$i] - 2 * $pad, (string) $cell, 1.35);
                $x += $ws[$i];
            }
            $y += $rowH;
            $this->c(self::LINE, false)->lineWidth(0.4)->line(self::L, $y, self::R, $y);
        }
        $this->c(self::INK);

        return $y + 12;
    }

    /** Firma (imagen JPEG o PNG convertida) sobre una línea, con nombre y leyenda. */
    protected function signature(float $x, float $y, ?string $path, string $name, string $caption, float $w = 220): void
    {
        $pdf = $this->pdf;
        $img = $path ? self::jpegOf($path) : null;
        if ($img && ($info = @getimagesize($img))) {
            $h = min(64, ($w - 30) * $info[1] / $info[0]);
            $iw = $h * $info[0] / $info[1];
            $pdf->jpeg($img, $x + 6, $y + 66 - $h, $iw, $h);
        }
        $this->c(self::INK, false)->lineWidth(0.7)->line($x, $y + 70, $x + $w, $y + 70);
        $pdf->font('B', 9.3);
        $this->c(self::INK)->text($x, $y + 83, $name !== '' ? $name : ' ');
        $pdf->font('H', 8);
        $this->c(self::MUTED)->text($x, $y + 95, $caption);
    }

    /** El generador solo dibuja JPEG: la firma en PNG se pasa a JPEG con fondo blanco. */
    public static function jpegOf(string $path): ?string
    {
        if (! is_readable($path) || ! ($info = @getimagesize($path))) {
            return null;
        }
        if ($info[2] === IMAGETYPE_JPEG) {
            return $path;
        }
        if ($info[2] !== IMAGETYPE_PNG || ! function_exists('imagecreatefrompng')) {
            return null;
        }
        $out = sys_get_temp_dir().'/kn-sig-'.md5($path.filemtime($path)).'.jpg';
        if (! is_file($out)) {
            $src = @imagecreatefrompng($path);
            if (! $src) {
                return null;
            }
            $bg = imagecreatetruecolor(imagesx($src), imagesy($src));
            imagefill($bg, 0, 0, imagecolorallocate($bg, 255, 255, 255));
            imagecopy($bg, $src, 0, 0, 0, 0, imagesx($src), imagesy($src));
            imagejpeg($bg, $out, 92);
        }

        return $out;
    }

    protected function ensure(float $y, float $need): float
    {
        if ($y + $need > $this->pdf->h - 56) {
            $this->pdf->addPage();

            return 58;
        }

        return $y;
    }

    /** Pie de cada hoja: línea roja, marca y «hoja X de N». */
    protected function footer(string $label): void
    {
        $pdf = $this->pdf;
        $n = $pdf->pageCount();
        for ($i = 0; $i < $n; $i++) {
            $pdf->page($i);
            $this->c(self::RED, false)->lineWidth(1)->line(self::L, $pdf->h - 40, self::R, $pdf->h - 40);
            $pdf->font('H', 7.5);
            $this->c(self::MUTED)->text(self::L, $pdf->h - 28, $label);
            $this->c(self::MUTED)->text(self::R, $pdf->h - 28, 'Hoja '.($i + 1).' de '.$n, 'R');
            if ($i > 0) {
                $this->c(self::NAVY)->rect(0, 0, $pdf->w, 4, 'F');
                $pdf->font('B', 8);
                $this->c(self::NAVY)->text(self::L, 30, (string) ($this->d['company']['brand'] ?: $this->d['company']['legal_name']));
                $pdf->font('H', 8);
                $this->c(self::MUTED)->text(self::R, 30, trim(($this->d['doc_title'] ?? '').' · '.($this->d['number'] ?? '')), 'R');
            }
        }
    }

    public static function money(float|int|string|null $v): string
    {
        return $v === null || $v === '' ? '—' : 'RD$'.number_format((float) $v, 2);
    }
}
