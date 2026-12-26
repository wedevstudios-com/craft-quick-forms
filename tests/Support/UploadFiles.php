<?php

namespace wedevstudios\quickforms\tests\Support;

use Craft;
use craft\helpers\FileHelper;
use wedevstudios\quickforms\models\IncomingFile;

/**
 * Files for upload tests, made as they're needed: real images, a photo with a GPS position, documents, and files
 * that pretend to be something else.
 */
final class UploadFiles
{
    /** A position the test photo was "taken" at: 51° 30′ N. */
    public const LATITUDE = [[51, 1], [30, 1], [0, 1]];

    /**
     * A file as PHP would hold it after a post, with the name and type the browser gave.
     */
    public static function incoming(string $name, string $contents, string $declaredType = '', int $error = UPLOAD_ERR_OK): IncomingFile
    {
        $path = self::write($contents);

        return new IncomingFile($name, $path, $declaredType, strlen($contents), $error);
    }

    public static function write(string $contents, string $extension = 'tmp'): string
    {
        $folder = Craft::$app->getPath()->getTempPath() . '/qf-test-uploads';
        FileHelper::createDirectory($folder);
        $path = $folder . '/' . bin2hex(random_bytes(8)) . ".$extension";
        file_put_contents($path, $contents);

        return $path;
    }

    public static function png(int $width = 40, int $height = 30): string
    {
        $image = imagecreatetruecolor($width, $height);
        imagefill($image, 0, 0, (int)imagecolorallocate($image, 200, 60, 40));
        ob_start();
        imagepng($image);

        return (string)ob_get_clean();
    }

    public static function gif(): string
    {
        $image = imagecreatetruecolor(20, 10);
        ob_start();
        imagegif($image);

        return (string)ob_get_clean();
    }

    /**
     * A JPEG photo, 60 wide and 20 high, whose EXIF data says where it was taken and that it's on its side
     * (orientation 6: turn it clockwise to show it).
     */
    public static function jpegWithGps(): string
    {
        $image = imagecreatetruecolor(60, 20);
        imagefill($image, 0, 0, (int)imagecolorallocate($image, 40, 90, 160));
        ob_start();
        imagejpeg($image, null, 90);
        $jpeg = (string)ob_get_clean();

        // A little-endian TIFF block: IFD0 (orientation, pointer to the GPS IFD), then the GPS IFD (latitude).
        $entry = static fn(int $tag, int $type, int $count, string $value): string => pack('vvV', $tag, $type, $count) . str_pad($value, 4, "\0");
        $gpsOffset = 8 + 2 + 2 * 12 + 4;
        $dataOffset = $gpsOffset + 2 + 2 * 12 + 4;
        $tiff = "II\x2A\x00" . pack('V', 8)
            . pack('v', 2) . $entry(0x0112, 3, 1, pack('v', 6)) . $entry(0x8825, 4, 1, pack('V', $gpsOffset)) . pack('V', 0)
            . pack('v', 2) . $entry(0x0001, 2, 2, "N\0") . $entry(0x0002, 5, 3, pack('V', $dataOffset)) . pack('V', 0);
        foreach (self::LATITUDE as [$numerator, $denominator]) {
            $tiff .= pack('VV', $numerator, $denominator);
        }
        $app1 = "Exif\0\0" . $tiff;

        return "\xFF\xD8\xFF\xE1" . pack('n', strlen($app1) + 2) . $app1 . substr($jpeg, 2);
    }

    /** A small PDF with one empty page. */
    public static function pdf(string $text = 'Receipt'): string
    {
        $objects = [
            '<< /Type /Catalog /Pages 2 0 R >>',
            '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
            '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 200 200] /Contents 4 0 R >>',
            '<< /Length ' . strlen($stream = "BT /F1 12 Tf 20 100 Td ($text) Tj ET") . " >>\nstream\n$stream\nendstream",
        ];
        $pdf = "%PDF-1.4\n";
        $offsets = [];
        foreach ($objects as $i => $object) {
            $offsets[] = strlen($pdf);
            $pdf .= ($i + 1) . " 0 obj\n$object\nendobj\n";
        }
        $xref = strlen($pdf);
        $pdf .= "xref\n0 " . (count($objects) + 1) . "\n0000000000 65535 f \n";
        foreach ($offsets as $offset) {
            $pdf .= sprintf("%010d 00000 n \n", $offset);
        }

        return $pdf . "trailer\n<< /Size " . (count($objects) + 1) . " /Root 1 0 R >>\nstartxref\n$xref\n%%EOF\n";
    }

    /** An SVG image with a script in it. */
    public static function svgWithScript(): string
    {
        return '<?xml version="1.0"?><svg xmlns="http://www.w3.org/2000/svg" width="10" height="10"><script>alert(document.cookie)</script><rect width="10" height="10" fill="red" onload="alert(1)"/></svg>';
    }

    /** The EICAR test file, which every virus scanner reports, and which harms nothing. */
    public static function eicar(): string
    {
        return 'X5O!P%@AP[4\\PZX54(P^)7CC)7}$EICAR-STANDARD-ANTIVIRUS-TEST-FILE!$H+H*';
    }
}
