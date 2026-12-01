<?php

namespace App\Services;

use DomainException;
use Illuminate\Http\UploadedFile;

class OrderItemPhotoProcessor
{
    private const MAX_FILE_BYTES = 5 * 1024 * 1024;

    private const MAX_PIXELS = 40000000;

    private const MAX_EDGE = 1600;

    private const THUMBNAIL_EDGE = 320;

    private const MIME_TYPES = [
        'image/jpeg' => IMAGETYPE_JPEG,
        'image/png' => IMAGETYPE_PNG,
        'image/webp' => IMAGETYPE_WEBP,
    ];

    /**
     * @return array{image: string, thumbnail: string, mime_type: string, size_bytes: int, width: int, height: int, original_name: string}
     */
    public function process(UploadedFile $file): array
    {
        if (! $file->isValid() || $file->getSize() > self::MAX_FILE_BYTES) {
            throw new DomainException('Setiap foto harus valid dan berukuran maksimal 5 MB.');
        }

        $path = $file->getRealPath();

        if ($path === false) {
            throw new DomainException('File foto tidak dapat dibaca.');
        }

        $extension = strtolower($file->getClientOriginalExtension());
        $extensionMatches = match ($extension) {
            'jpg', 'jpeg' => 'image/jpeg',
            'png' => 'image/png',
            'webp' => 'image/webp',
            default => null,
        };
        $finfo = new \finfo(FILEINFO_MIME_TYPE);
        $mimeType = $finfo->file($path);
        $imageInfo = @getimagesize($path);

        if (
            ! is_string($mimeType)
            || $extensionMatches !== $mimeType
            || ! isset(self::MIME_TYPES[$mimeType])
            || $imageInfo === false
            || ($imageInfo['mime'] ?? null) !== $mimeType
            || ($imageInfo[2] ?? null) !== self::MIME_TYPES[$mimeType]
        ) {
            throw new DomainException('Format foto harus JPEG, PNG, atau WebP yang valid.');
        }

        $width = (int) $imageInfo[0];
        $height = (int) $imageInfo[1];

        if ($width < 1 || $height < 1 || ($width * $height) > self::MAX_PIXELS) {
            throw new DomainException('Resolusi foto terlalu besar untuk diproses.');
        }

        if (! function_exists('imagewebp') || ! function_exists('imagecreatefromstring')) {
            throw new DomainException('Server belum mendukung pemrosesan foto WebP (GD).');
        }

        $source = @imagecreatefromstring(file_get_contents($path));

        if (! $source instanceof \GdImage) {
            throw new DomainException('Isi file bukan gambar yang dapat diproses.');
        }

        try {
            if ($mimeType === 'image/jpeg') {
                $this->applyExifOrientation($source, $path);
            }

            $sourceWidth = imagesx($source);
            $sourceHeight = imagesy($source);
            $scale = min(1, self::MAX_EDGE / max($sourceWidth, $sourceHeight));
            $targetWidth = max(1, (int) round($sourceWidth * $scale));
            $targetHeight = max(1, (int) round($sourceHeight * $scale));
            $normalized = $this->resize($source, $targetWidth, $targetHeight);

            try {
                $thumbnailScale = min(1, self::THUMBNAIL_EDGE / max($targetWidth, $targetHeight));
                $thumbnail = $this->resize(
                    $normalized,
                    max(1, (int) round($targetWidth * $thumbnailScale)),
                    max(1, (int) round($targetHeight * $thumbnailScale)),
                );

                try {
                    return [
                        'image' => $this->encodeWebp($normalized, 82),
                        'thumbnail' => $this->encodeWebp($thumbnail, 80),
                        'mime_type' => $mimeType,
                        'size_bytes' => (int) $file->getSize(),
                        'width' => $targetWidth,
                        'height' => $targetHeight,
                        'original_name' => mb_substr(basename($file->getClientOriginalName()), 0, 255),
                    ];
                } finally {
                    imagedestroy($thumbnail);
                }
            } finally {
                imagedestroy($normalized);
            }
        } finally {
            imagedestroy($source);
        }
    }

    private function resize(\GdImage $source, int $width, int $height): \GdImage
    {
        $target = imagecreatetruecolor($width, $height);
        imagealphablending($target, false);
        imagesavealpha($target, true);
        $transparent = imagecolorallocatealpha($target, 0, 0, 0, 127);
        imagefill($target, 0, 0, $transparent);

        if (! imagecopyresampled($target, $source, 0, 0, 0, 0, $width, $height, imagesx($source), imagesy($source))) {
            imagedestroy($target);

            throw new DomainException('Foto gagal diubah ukurannya.');
        }

        return $target;
    }

    private function encodeWebp(\GdImage $image, int $quality): string
    {
        ob_start();
        $encoded = imagewebp($image, null, $quality);
        $contents = ob_get_clean();

        if (! $encoded || ! is_string($contents) || $contents === '') {
            throw new DomainException('Foto gagal dikonversi ke WebP.');
        }

        return $contents;
    }

    private function applyExifOrientation(\GdImage &$image, string $path): void
    {
        if (! function_exists('exif_read_data')) {
            return;
        }

        $exif = @exif_read_data($path);
        $orientation = (int) ($exif['Orientation'] ?? 1);

        if (in_array($orientation, [2, 4, 5, 7], true)) {
            imageflip($image, in_array($orientation, [2, 5], true) ? IMG_FLIP_HORIZONTAL : IMG_FLIP_VERTICAL);
        }

        $angle = match ($orientation) {
            3, 4 => 180,
            5, 6 => -90,
            7, 8 => 90,
            default => 0,
        };

        if ($angle !== 0) {
            $rotated = imagerotate($image, $angle, 0);

            if ($rotated instanceof \GdImage) {
                imagedestroy($image);
                $image = $rotated;
            }
        }
    }
}
