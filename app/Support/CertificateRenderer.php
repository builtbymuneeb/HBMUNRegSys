<?php

namespace App\Support;

use App\Models\Certificate;
use App\Models\CertificateTemplate;
use GdImage;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/**
 * Draws a name onto a certificate design and saves it as a JPEG or a one-page PDF.
 *
 * Uses only GD, so nothing new needs installing on the server. Finished PDFs are kept
 * in storage and reused until the name or the design changes.
 */
class CertificateRenderer
{
    /** A4 landscape, in PDF points. */
    private const PAGE_WIDTH = 841.89;

    private const PAGE_HEIGHT = 595.28;

    /** How far above the line a name may reach, in multiples of the chosen name size. */
    private const MAX_ASCENT = 1.9;

    /** Bump when drawing changes, so stored PDFs are made again. */
    private const VERSION = 2;

    public function pdf(Certificate $certificate): string
    {
        $template = $certificate->template;
        $path = 'certificates/'.$certificate->id.'-'.substr(md5(self::VERSION.'|'.$certificate->name.'|'.$template->version()), 0, 12).'.pdf';
        $disk = Storage::disk('local');

        if ($disk->exists($path)) {
            return (string) $disk->get($path);
        }

        // Older copies of this certificate (before a name fix) are no longer needed.
        foreach ($disk->files('certificates') as $old) {
            if (str_starts_with(basename($old), $certificate->id.'-')) {
                $disk->delete($old);
            }
        }

        $pdf = self::wrapJpeg($this->jpeg($template, $certificate->name, 92));
        $disk->put($path, $pdf);

        return $pdf;
    }

    /**
     * The design with the name drawn on, as JPEG bytes. A width scales it down for previews.
     */
    public function jpeg(CertificateTemplate $template, string $name, int $quality = 88, ?int $width = null): string
    {
        $image = $this->draw($template, $name);

        if ($width !== null && $width < imagesx($image)) {
            $scaled = imagescale($image, $width, -1, IMG_BICUBIC);
            $image = $scaled;
        }

        ob_start();
        imagejpeg($image, null, $quality);

        return (string) ob_get_clean();
    }

    private function draw(CertificateTemplate $template, string $name): GdImage
    {
        if (! $template->isReady()) {
            throw new RuntimeException('The certificate design or font hasn’t been uploaded yet.');
        }

        $disk = Storage::disk('local');
        $image = @imagecreatefromstring((string) $disk->get($template->image_path));

        if (! $image instanceof GdImage) {
            throw new RuntimeException('The certificate design couldn’t be read.');
        }

        // Flatten onto white so transparent PNGs don't turn black in the JPEG.
        $width = imagesx($image);
        $height = imagesy($image);
        $canvas = imagecreatetruecolor($width, $height);
        imagefill($canvas, 0, 0, imagecolorallocate($canvas, 255, 255, 255));
        imagecopy($canvas, $image, 0, 0, 0, 0, $width, $height);
        imagealphablending($canvas, true);

        $font = $disk->path($template->font_path);
        $size = $template->name_size * $height;
        $maxWidth = $template->name_max_width * $width;

        // Shrink long names until they fit the space on the line.
        $textWidth = $this->textWidth($font, $size, $name);
        if ($textWidth > $maxWidth) {
            $size *= $maxWidth / $textWidth;
            $textWidth = $this->textWidth($font, $size, $name);
        }

        // Script fonts have capitals with tall swashes; shrink a name whose tallest letter
        // would reach higher than the line above could allow.
        $maxAscent = self::MAX_ASCENT * $template->name_size * $height;
        $box = imagettfbbox($size, 0, $font, $name);
        $ascent = -min($box[5], $box[7]);
        if ($ascent > $maxAscent) {
            $size *= $maxAscent / $ascent;
            $textWidth = $this->textWidth($font, $size, $name);
            $box = imagettfbbox($size, 0, $font, $name);
        }

        $x =(int) round($template->name_x * $width - $textWidth / 2 - $box[0]);
        $y = (int) round($template->name_y * $height);

        [$r, $g, $b] = sscanf(ltrim($template->name_color, '#'), '%02x%02x%02x');
        imagettftext($canvas, $size, 0, $x, $y, imagecolorallocate($canvas, $r ?? 255, $g ?? 255, $b ?? 255), $font, $name);

        return $canvas;
    }

    private function textWidth(string $font, float $size, string $text): float
    {
        $box = imagettfbbox($size, 0, $font, $text);

        return (float) (max($box[2], $box[4]) - min($box[0], $box[6]));
    }

    /**
     * A one-page A4 landscape PDF showing the JPEG edge to edge.
     */
    public static function wrapJpeg(string $jpeg): string
    {
        [$width, $height] = getimagesizefromstring($jpeg) ?: throw new RuntimeException('Not a JPEG.');

        // Fill the page, cropping evenly if the design isn't exactly A4.
        $scale = max(self::PAGE_WIDTH / $width, self::PAGE_HEIGHT / $height);
        $drawWidth = $width * $scale;
        $drawHeight = $height * $scale;
        $offsetX = (self::PAGE_WIDTH - $drawWidth) / 2;
        $offsetY = (self::PAGE_HEIGHT - $drawHeight) / 2;

        $content = sprintf('q %.2F 0 0 %.2F %.2F %.2F cm /Im1 Do Q', $drawWidth, $drawHeight, $offsetX, $offsetY);

        $objects = [
            '<< /Type /Catalog /Pages 2 0 R >>',
            '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
            sprintf('<< /Type /Page /Parent 2 0 R /MediaBox [0 0 %.2F %.2F] /Resources << /XObject << /Im1 4 0 R >> >> /Contents 5 0 R >>', self::PAGE_WIDTH, self::PAGE_HEIGHT),
            "<< /Type /XObject /Subtype /Image /Width {$width} /Height {$height} /ColorSpace /DeviceRGB /BitsPerComponent 8 /Filter /DCTDecode /Length ".strlen($jpeg)." >>\nstream\n{$jpeg}\nendstream",
            '<< /Length '.strlen($content)." >>\nstream\n{$content}\nendstream",
        ];

        $pdf = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n";
        $offsets = [];

        foreach ($objects as $index => $object) {
            $offsets[] = strlen($pdf);
            $pdf .= ($index + 1)." 0 obj\n{$object}\nendobj\n";
        }

        $xref = strlen($pdf);
        $pdf .= 'xref'."\n0 ".(count($objects) + 1)."\n0000000000 65535 f \n";
        foreach ($offsets as $offset) {
            $pdf .= sprintf("%010d 00000 n \n", $offset);
        }

        return $pdf.'trailer'."\n<< /Size ".(count($objects) + 1)." /Root 1 0 R >>\nstartxref\n{$xref}\n%%EOF\n";
    }
}
