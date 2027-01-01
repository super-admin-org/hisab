<?php

namespace SuperAdmin\Admin\Hisab;

use BaconQrCode\Common\ErrorCorrectionLevel;
use BaconQrCode\Encoder\Encoder;

/** A QR code as a picture that a browser and the PDF writer both show. */
final class Qr
{
    public static function image(string $text): string
    {
        $matrix = Encoder::encode($text, ErrorCorrectionLevel::M())->getMatrix();
        $path = '';
        for ($y = 0; $y < $matrix->getHeight(); $y++) {
            for ($x = 0; $x < $matrix->getWidth(); $x++) {
                if ($matrix->get($x, $y) !== 1) {
                    continue;
                }
                // Neighbours as one bar: with gaps between the squares some scanners fail.
                $from = $x;
                while ($x + 1 < $matrix->getWidth() && $matrix->get($x + 1, $y) === 1) {
                    $x++;
                }
                $width = $x - $from + 1;
                $path .= 'M'.($from + 4).' '.($y + 4)."h{$width}v1h-{$width}z";
            }
        }
        // Four empty squares on every side belong to the code.
        $size = $matrix->getWidth() + 8;
        $svg = "<svg xmlns=\"http://www.w3.org/2000/svg\" width=\"{$size}\" height=\"{$size}\" viewBox=\"0 0 {$size} {$size}\" shape-rendering=\"crispEdges\">"
            ."<rect width=\"{$size}\" height=\"{$size}\" fill=\"#ffffff\"/><path d=\"{$path}\" fill=\"#000000\"/></svg>";

        return 'data:image/svg+xml;base64,'.base64_encode($svg);
    }
}
