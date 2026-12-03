<?php

/**
 * Shrinks an image file so it fits inside a box, keeping its proportions.
 *
 *   $image = new Pt_Commons_ImageResize($path);
 *   $image->resizeImage(300, 300);
 *   $image->saveImage($path);
 *
 * An image already inside the box is never enlarged, and saving it to its own
 * path leaves the file untouched. Reads and writes JPG, PNG, GIF and WebP with
 * GD. PNG, GIF and WebP keep their transparency.
 */
final class Pt_Commons_ImageResize
{
    private GdImage $image;
    private ?GdImage $resized = null;
    private int $type;

    public function __construct(private string $fileName)
    {
        $info = is_file($fileName) ? getimagesize($fileName) : false;
        $image = match ($info[2] ?? null) {
            IMAGETYPE_JPEG => imagecreatefromjpeg($fileName),
            IMAGETYPE_PNG => imagecreatefrompng($fileName),
            IMAGETYPE_GIF => imagecreatefromgif($fileName),
            IMAGETYPE_WEBP => imagecreatefromwebp($fileName),
            default => false,
        };
        if ($image === false) {
            throw new InvalidArgumentException('Not a readable JPG, PNG, GIF or WebP image: ' . basename($fileName));
        }
        // A GIF loads as a palette image, whose transparent colour resampling
        // would lose. As true colour, that colour becomes alpha.
        imagepalettetotruecolor($image);
        $this->image = $image;
        $this->type = (int) $info[2];
    }

    /** Shrinks the image to fit inside $maxWidth by $maxHeight pixels. */
    public function resizeImage(int $maxWidth, int $maxHeight): void
    {
        $width = imagesx($this->image);
        $height = imagesy($this->image);
        $scale = min($maxWidth / $width, $maxHeight / $height);
        if ($scale >= 1) {
            $this->resized = null;
            return;
        }

        $newWidth = max(1, (int) round($width * $scale));
        $newHeight = max(1, (int) round($height * $scale));
        $resized = imagecreatetruecolor($newWidth, $newHeight);
        if ($this->type !== IMAGETYPE_JPEG) {
            imagealphablending($resized, false);
            imagesavealpha($resized, true);
            imagefill($resized, 0, 0, imagecolorallocatealpha($resized, 0, 0, 0, 127));
        }
        imagecopyresampled($resized, $this->image, 0, 0, 0, 0, $newWidth, $newHeight, $width, $height);
        $this->resized = $resized;
    }

    /** Writes the image in its original format. $quality runs from 0 to 100. */
    public function saveImage(string $savePath, int $quality = 100): void
    {
        if ($this->resized === null) {
            if ($savePath !== $this->fileName) {
                copy($this->fileName, $savePath);
            }
            return;
        }

        $quality = max(0, min(100, $quality));
        $saved = match ($this->type) {
            IMAGETYPE_JPEG => imagejpeg($this->resized, $savePath, $quality),
            IMAGETYPE_PNG => imagepng($this->resized, $savePath, 9 - (int) round($quality / 100 * 9)),
            IMAGETYPE_GIF => $this->saveGif($savePath),
            IMAGETYPE_WEBP => imagewebp($this->resized, $savePath, $quality),
            default => false,
        };
        if ($saved === false) {
            throw new RuntimeException('Could not save the resized image: ' . basename($savePath));
        }
    }

    /**
     * GIF has one transparent colour and no alpha channel. Mostly see-through
     * pixels are painted in a key colour before the palette conversion, which
     * drops alpha, and that colour is then marked transparent.
     */
    private function saveGif(string $savePath): bool
    {
        $gif = $this->resized;
        if ($gif === null) {
            return false;
        }
        $key = imagecolorallocate($gif, 255, 0, 255);
        $hasTransparency = false;
        for ($x = 0, $width = imagesx($gif); $x < $width; $x++) {
            for ($y = 0, $height = imagesy($gif); $y < $height; $y++) {
                if ((imagecolorat($gif, $x, $y) >> 24) >= 64) {
                    imagesetpixel($gif, $x, $y, (int) $key);
                    $hasTransparency = true;
                }
            }
        }
        imagetruecolortopalette($gif, false, 255);
        if ($hasTransparency) {
            // The conversion can shift the key colour slightly, so take the nearest entry.
            imagecolortransparent($gif, imagecolorclosest($gif, 255, 0, 255));
        }
        return imagegif($gif, $savePath);
    }
}
