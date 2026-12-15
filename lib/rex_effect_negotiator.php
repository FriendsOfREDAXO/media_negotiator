<?php

use FriendsOfRedaxo\MediaNegotiator\Helper;

class rex_effect_negotiator extends rex_effect_abstract
{

    public function getName(): string
    {
        return rex_i18n::msg('media_negotiator_effect_name');
    }

    public function execute(): void
    {
        try {
            // Skip non-raster formats that cannot be converted (SVG, GIF, ICO)
            $skipExtensions = ['svg', 'gif', 'ico'];
            $mediaPath = $this->media->getMediaPath() ?? '';
            $extension = strtolower(rex_file::extension($mediaPath));
            if (in_array($extension, $skipExtensions, true)) {
                return;
            }

            $possibleFormat = Helper::getRequestOutputFormat();

            // Optional: PNG-Grafiken verlustfrei lassen. AVIF/WebP mit Qualitätsstufe machen kleine
            // Schrift und feine Linien unscharf.
            if ($extension === 'png') {
                $pngMode = Helper::pngMode();
                if (Helper::PNG_KEEP === $pngMode) {
                    // Der Media Manager liefert die (ggf. verkleinerte) PNG verlustfrei
                    return;
                }
                if (Helper::PNG_WEBP_LOSSLESS === $pngMode) {
                    // Verlustfreies WebP ist meist ein gutes Drittel kleiner als PNG. Wer AVIF kann,
                    // kann auch WebP; ohne WebP-Unterstützung bleibt es bei PNG.
                    if (in_array($possibleFormat, ['avif', 'webp'], true) && Helper::webpPossible()) {
                        $this->convertWithFallback('webp', Helper::LOSSLESS, Helper::LOSSLESS);
                    }
                    return;
                }
            }

            // Downgrade AVIF to WebP only if neither GD nor other converters support it
            if ($possibleFormat === 'avif' && !Helper::avifPossible()) {
                $possibleFormat = Helper::webpPossible() ? 'webp' : 'default';
            }

            // Downgrade WebP to default only if no converter supports it at all
            if ($possibleFormat === 'webp' && !Helper::webpPossible()) {
                $possibleFormat = 'default';
            }

            if ($possibleFormat === 'avif') {
                $this->convertWithFallback('avif', Helper::getAvifQuality(), 60);
            } elseif ($possibleFormat === 'webp') {
                $this->convertWithFallback('webp', Helper::getWebpQuality(), 80);
            }
            // else: deliver original file unchanged
        } catch (\Throwable) {
            // Never fail the media request because of negotiator issues.
        }
    }

    private function convertWithFallback(string $targetFormat, int $quality, int $defaultQuality): void
    {
        // If AVIF cannot be decoded by GD, try WebP instead.
        if ($targetFormat === 'avif' && !function_exists('imageavif') && !Helper::avifPossible()) {
            $this->convertWithFallback('webp', Helper::getWebpQuality(), 80);
            return;
        }

        // Use current effect-chain output as source (not original file path),
        // so resize/crop/content_builder transformations are preserved.
        try {
            $sourceBlob = $this->losslessSource();
        } catch (\Throwable) {
            return;
        }

        if ($sourceBlob === '') {
            return;
        }

        // Converter order.
        // AVIF order is configurable in addon settings. In auto mode we keep
        // vips > gd > imagick, so vips is preferred whenever available.
        // WebP keeps vips > imagick > gd and only includes available converters.
        $converters = ($targetFormat === 'avif')
            ? Helper::getAvifConverterOrder()
            : Helper::getWebpConverterOrder();

        foreach ($converters as $converter) {
            $result = false;

            if ($converter === 'vips' && Helper::vipsPossible()) {
                try {
                    $result = Helper::vipsConvert($sourceBlob, $targetFormat, $quality);
                    if (is_string($result)) {
                        // Blob output - write to temp and set as source path
                        $this->setSourceFromBlob($result, $targetFormat);
                        return;
                    }
                } catch (\Throwable) {
                    // Continue to next converter
                }
            }

            if ($converter === 'gd') {
                try {
                    $result = Helper::gdConvert($sourceBlob, $targetFormat, $quality);
                    if (is_string($result)) {
                        // Blob output - write to temp and set as source path
                        $this->setSourceFromBlob($result, $targetFormat);
                        return;
                    }
                } catch (\Throwable) {
                    // Continue to next converter
                }
            }

            if ($converter === 'imagick' && class_exists('Imagick')) {
                try {
                    $result = Helper::imagickConvert($sourceBlob, $targetFormat, $quality);
                    if (is_string($result)) {
                        // Blob output - write to temp and set as source path
                        $this->setSourceFromBlob($result, $targetFormat);
                        return;
                    }
                } catch (\Throwable) {
                    // Continue to next converter
                }
            }
        }

        // All converters failed, keep original image
    }

    /**
     * Current effect-chain output without a second lossy generation.
     *
     * getSource() encodes a GD image in its original format, i.e. a resized
     * photo as JPEG with the media manager's jpg_quality (default 80). The
     * AVIF/WebP encoder then compressed that JPEG a second time. Measured on a
     * 1106 px photo at AVIF quality 60: about 1.8 dB PSNR lost at the same file
     * size, with both GD and Imagick. PNG is lossless; level 1 keeps the
     * encoding cheap, the blob only lives until the converter has read it.
     *
     * Without a preceding effect the media is not a GD image; getSource() then
     * returns the original file, which has been compressed only once.
     */
    private function losslessSource(): string
    {
        try {
            $image = $this->media->getImage();
        } catch (\BadMethodCallException) {
            return $this->media->getSource();
        }

        imagesavealpha($image, true);
        ob_start();
        imagepng($image, null, 1);
        return (string) ob_get_clean();
    }

    private function setSourceFromBlob(string $blob, string $format): void
    {
        // Write blob to temp file with correct format extension
        $tempFilename = uniqid('blob_', true) . '.' . $format;
        $tempPath = rex_path::addonCache('media_negotiator', $tempFilename);
        rex_file::put($tempPath, $blob);

        // The temp file is only needed until the media manager has written its cache file
        // and sent the response, both of which happen within this request.
        register_shutdown_function(static function () use ($tempPath): void {
            rex_file::delete($tempPath);
        });

        // Only replace the source. setMediaPath() would also overwrite the original media path,
        // which the media manager persists in its header cache and which other addons use to
        // build frontend URLs (they would point to the temp file).
        $this->media->setSourcePath($tempPath);
        $this->media->setFormat($format);

        // Keep the original name, only swap the extension (e.g. "header.png" -> "header.avif")
        $filename = pathinfo($this->media->getMediaFilename(), PATHINFO_FILENAME) . '.' . $format;
        $this->media->setMediaFilename($filename);

        // Set both Content-Type AND Content-Disposition headers
        $this->media->setHeader('Content-Type', 'image/' . $format);
        $this->media->setHeader('Content-Disposition', 'inline; filename="' . $filename . '";');
    }
}
