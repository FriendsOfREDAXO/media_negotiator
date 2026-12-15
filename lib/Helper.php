<?php

namespace FriendsOfRedaxo\MediaNegotiator;

use rex;
use rex_version;
use Imagick;
use rex_config;

class Helper
{

    /**
     * @param list<string> $requestedTypes Raw types from Accept header, may include quality values like "image/webp;q=0.9"
     */
    public static function getOutputFormat(array $requestedTypes): string
    {
        // Strip quality values (e.g. "image/webp;q=0.9" → "image/webp") and normalize
        $types = array_map(static function (string $type): string {
            return strtolower(trim(explode(';', $type)[0]));
        }, $requestedTypes);

        // Only act on explicit image format declarations.
        // Wildcards like */* or image/* must NOT be treated as format support –
        // e.g. Safari < 16.4 sends */* for all requests and does NOT declare AVIF.
        // Safari >= 16.4 fixed the Accept header (see Safari 16.4 release notes): image
        // requests now include image/avif,image/webp; document requests still only carry text/html.
        // Firefox 132+ sends */* for page requests but image/avif,image/webp for <img> tags.
        $requestsAvif = in_array('image/avif', $types, true);
        $requestsWebp = in_array('image/webp', $types, true);

        $preferred = self::getPreferredFormat();

        if ($preferred !== 'webp' && $requestsAvif && self::avifPossible() && !self::avifDisabled()) {
            return 'avif';
        }
        // A browser declaring image/avif is modern enough to also handle WebP.
        // When preferred=webp: serve WebP even if browser requested AVIF.
        if (($requestsWebp || $requestsAvif) && self::webpPossible()) {
            return 'webp';
        }
        return 'default';
    }

    /**
     * Detect browser image format support purely from the User-Agent string,
     * without considering server-side capabilities.
     * Returns ['avif' => bool, 'webp' => bool].
     *
     * @return array{avif: bool, webp: bool}
     */
    public static function getBrowserFormatSupport(string $userAgent): array
    {
        $avif = false;
        $webp = false;

        if ($userAgent === '') {
            return ['avif' => $avif, 'webp' => $webp];
        }

        // Must check Safari before Chrome/Chromium – Chrome UA also contains "Safari/"
        if (str_contains($userAgent, 'Safari/') && !str_contains($userAgent, 'Chrome')) {
            if (preg_match('/Version\/(\d+)\.(\d+)/', $userAgent, $m)) {
                $major = (int) $m[1];
                $minor = (int) $m[2];
                $avif  = $major > 16 || ($major === 16 && $minor >= 4);
                $webp  = $major >= 14;
            }
            return ['avif' => $avif, 'webp' => $webp];
        }

        if (preg_match('/Chrome\/(\d+)/', $userAgent, $m)) {
            $version = (int) $m[1];
            $avif    = $version >= 85;
            $webp    = $version >= 32;
            return ['avif' => $avif, 'webp' => $webp];
        }

        if (preg_match('/Firefox\/(\d+)/', $userAgent, $m)) {
            $version = (int) $m[1];
            $avif    = $version >= 93;
            $webp    = $version >= 65;
            return ['avif' => $avif, 'webp' => $webp];
        }

        return ['avif' => $avif, 'webp' => $webp];
    }

    /**
     * Detect the best supported image format from the User-Agent string.
     * Used as fallback when the Accept header does not carry explicit format declarations.
     *
     * Notable case: Safari 16.0–16.3 supports AVIF (on macOS Ventura) but did NOT send
     * image/avif in its Accept header. This was fixed in Safari 16.4 (see release notes:
     * "Fixed the accept header to correctly indicate AVIF support"). From 16.4+, image
     * (subresource) requests include image/avif – but document/HTML requests still do not.
     * The UA fallback is therefore still needed whenever the server only sees the page request.
     */
    public static function getOutputFormatFromUserAgent(string $userAgent): string
    {
        if ($userAgent === '') {
            return 'default';
        }

        // Must check Safari before Chrome/Chromium – Chrome UA also contains "Safari/"
        if (str_contains($userAgent, 'Safari/') && !str_contains($userAgent, 'Chrome')) {
            if (preg_match('/Version\/(\d+)\.(\d+)/', $userAgent, $m)) {
                $major = (int) $m[1];
                $minor = (int) $m[2];
                $preferred = self::getPreferredFormat();
                // AVIF support since Safari 16.4
                if ($preferred !== 'webp' && ($major > 16 || ($major === 16 && $minor >= 4)) && self::avifPossible() && !self::avifDisabled()) {
                    return 'avif';
                }
                // WebP support since Safari 14 (macOS Big Sur / iOS 14)
                if ($major >= 14 && self::webpPossible()) {
                    return 'webp';
                }
            }
            return 'default';
        }

        // Chrome, Edge, Opera and other Chromium-based browsers
        if (preg_match('/Chrome\/(\d+)/', $userAgent, $m)) {
            $version = (int) $m[1];
            $preferred = self::getPreferredFormat();
            if ($preferred !== 'webp' && $version >= 85 && self::avifPossible() && !self::avifDisabled()) {
                return 'avif';
            }
            if ($version >= 32 && self::webpPossible()) {
                return 'webp';
            }
            return 'default';
        }

        // Firefox
        if (preg_match('/Firefox\/(\d+)/', $userAgent, $m)) {
            $version = (int) $m[1];
            $preferred = self::getPreferredFormat();
            if ($preferred !== 'webp' && $version >= 93 && self::avifPossible() && !self::avifDisabled()) {
                return 'avif';
            }
            if ($version >= 65 && self::webpPossible()) {
                return 'webp';
            }
            return 'default';
        }

        return 'default';
    }

    private static ?bool $uaFallbackCache = null;
    private static ?string $preferredFormatCache = null;
    private static ?string $avifConverterPreferenceCache = null;
    private static ?int $webpQualityCache = null;
    private static ?int $avifQualityCache = null;
    private static ?bool $avifDisabledCache = null;
    private static ?bool $webpPossibleCache = null;
    private static ?bool $avifPossibleCache = null;
    private static ?bool $vipsPossibleCache = null;
    /** @var array<string, mixed>|null */
    private static ?array $gdInfoCache = null;
    /** Resolved output format for the current request (keyed by Accept header). */
    private static ?string $resolvedFormatCache = null;
    private static ?string $resolvedFormatCacheKey = null;

    public static function uaFallbackEnabled(): bool
    {
        if (null === self::$uaFallbackCache) {
            self::$uaFallbackCache = (bool) rex_config::get('media_negotiator', 'ua_fallback', false);
        }
        return self::$uaFallbackCache;
    }

    /**
     * Returns the configured preferred output format: 'avif' (default) or 'webp'.
     * 'avif' means AVIF › WebP › original; 'webp' means WebP › original (AVIF skipped).
     */
    public static function getPreferredFormat(): string
    {
        if (null === self::$preferredFormatCache) {
            $val = (string) rex_config::get('media_negotiator', 'preferred_format', 'avif');
            self::$preferredFormatCache = in_array($val, ['avif', 'webp'], true) ? $val : 'avif';
        }
        return self::$preferredFormatCache;
    }

    /**
     * Returns the configured AVIF converter preference.
     *
     * - auto: prefer vips when available, otherwise fallback to gd/imagick
     * - vips|gd|imagick: explicit first choice with fallback to the others
     */
    public static function getAvifConverterPreference(): string
    {
        if (null === self::$avifConverterPreferenceCache) {
            $val = (string) rex_config::get('media_negotiator', 'avif_converter_preference', 'auto');
            self::$avifConverterPreferenceCache = in_array($val, ['auto', 'vips', 'gd', 'imagick'], true)
                ? $val
                : 'auto';
        }

        return self::$avifConverterPreferenceCache;
    }

    /**
     * Returns available AVIF converters in execution order.
     *
     * Order rules:
     * - Base fallback order: vips, gd, imagick
     * - Explicit preference: selected converter is moved to first position
     * - auto: keeps the base order (thus vips first whenever available),
     *   unless force_imagick is set, which moves imagick to the front
     *
     * @return list<string>
     */
    public static function getAvifConverterOrder(): array
    {
        $available = [];

        if (self::vipsPossible()) {
            $available[] = 'vips';
        }
        if (function_exists('imageavif') && self::gdSupportsAvif()) {
            $available[] = 'gd';
        }
        if (class_exists(Imagick::class) && in_array('AVIF', self::getImagickFormats(), true)) {
            $available[] = 'imagick';
        }

        if ([] === $available) {
            return [];
        }

        $baseOrder = ['vips', 'gd', 'imagick'];
        $order = [];
        foreach ($baseOrder as $candidate) {
            if (in_array($candidate, $available, true)) {
                $order[] = $candidate;
            }
        }

        $preference = self::getAvifConverterPreference();
        if ($preference === 'auto' && self::getForceImagick()) {
            $preference = 'imagick';
        }

        return self::moveConverterToFront($order, $preference);
    }

    public static function getEffectiveAvifConverter(): string
    {
        $order = self::getAvifConverterOrder();
        return $order[0] ?? 'none';
    }

    /**
     * Returns available WebP converters in execution order
     * (vips, imagick, gd; imagick first when force_imagick is set).
     *
     * @return list<string>
     */
    public static function getWebpConverterOrder(): array
    {
        $available = [];

        if (self::vipsPossible()) {
            $available[] = 'vips';
        }
        if (class_exists(Imagick::class) && in_array('WEBP', self::getImagickFormats(), true)) {
            $available[] = 'imagick';
        }
        if (function_exists('imagewebp') && self::gdSupportsWebp()) {
            $available[] = 'gd';
        }

        if ([] === $available) {
            return [];
        }

        $baseOrder = ['vips', 'imagick', 'gd'];
        $order = [];
        foreach ($baseOrder as $candidate) {
            if (in_array($candidate, $available, true)) {
                $order[] = $candidate;
            }
        }

        return self::getForceImagick() ? self::moveConverterToFront($order, 'imagick') : $order;
    }

    /**
     * @param list<string> $order
     * @return list<string>
     */
    private static function moveConverterToFront(array $order, string $converter): array
    {
        if (!in_array($converter, $order, true)) {
            return $order;
        }

        $order = array_values(array_filter($order, static fn (string $c): bool => $c !== $converter));
        array_unshift($order, $converter);

        return $order;
    }

    public static function getEffectiveWebpConverter(): string
    {
        $order = self::getWebpConverterOrder();
        return $order[0] ?? 'none';
    }

    public static function getWebpQuality(): int
    {
        if (null === self::$webpQualityCache) {
            self::$webpQualityCache = (int) rex_config::get('media_negotiator', 'webp_quality', 80);
        }
        return self::$webpQualityCache;
    }

    public static function getAvifQuality(): int
    {
        if (null === self::$avifQualityCache) {
            self::$avifQualityCache = (int) rex_config::get('media_negotiator', 'avif_quality', 60);
        }
        return self::$avifQualityCache;
    }

    /** PNG wie Fotos in AVIF/WebP umwandeln (Standard). */
    public const PNG_CONVERT = 0;
    /** PNG unverändert als PNG ausliefern (verkleinert, verlustfrei). */
    public const PNG_KEEP = 1;
    /** PNG als verlustfreies WebP ausliefern. */
    public const PNG_WEBP_LOSSLESS = 2;

    /**
     * Qualitätswert für verlustfreies WebP. Entspricht GDs IMG_WEBP_LOSSLESS;
     * vipsConvert() und imagickConvert() schalten damit ebenfalls auf lossless.
     */
    public const LOSSLESS = 101;

    private static ?int $pngModeCache = null;

    /**
     * Wie PNG-Quellen ausgeliefert werden (Einstellung png_lossless):
     * PNG_CONVERT, PNG_KEEP oder PNG_WEBP_LOSSLESS.
     */
    public static function pngMode(): int
    {
        if (null === self::$pngModeCache) {
            $mode = (int) rex_config::get('media_negotiator', 'png_lossless', self::PNG_CONVERT);
            self::$pngModeCache = in_array($mode, [self::PNG_KEEP, self::PNG_WEBP_LOSSLESS], true) ? $mode : self::PNG_CONVERT;
        }
        return self::$pngModeCache;
    }

    /**
     * PNG-Quellen nicht in AVIF/WebP umwandeln, sondern verlustfrei als PNG ausliefern.
     */
    public static function pngLossless(): bool
    {
        return self::PNG_KEEP === self::pngMode();
    }

    public static function avifDisabled(): bool
    {
        if (null === self::$avifDisabledCache) {
            self::$avifDisabledCache = (bool) rex_config::get('media_negotiator', 'disable_avif', false);
        }
        return self::$avifDisabledCache;
    }

    /** @var list<string>|null */
    private static ?array $imagickFormatsCache = null;

    private static bool $imagickLimitsApplied = false;

    /**
     * Formats ImageMagick can write, cached across requests.
     *
     * The negotiator needs this list on every media request for an AVIF/WebP
     * client, also for cache hits: the effective AVIF converter is part of the
     * cache path (see boot.php). Querying it means creating an Imagick object
     * per request. The list only changes with the Imagick extension or the
     * ImageMagick library, so it is stored in the addon cache under a key made
     * of both versions; an update of either rebuilds it automatically.
     *
     * @return list<string>
     */
    private static function getImagickFormats(): array
    {
        if (!class_exists(\Imagick::class)) {
            return [];
        }
        if (null !== self::$imagickFormatsCache) {
            return self::$imagickFormatsCache;
        }

        $key = (string) phpversion('imagick') . '|' . \Imagick::getVersion()['versionString'];
        $file = \rex_path::addonCache('media_negotiator', 'imagick_formats.json');
        $cached = \rex_file::getCache($file, []);
        if (($cached['key'] ?? null) === $key && is_array($cached['formats'] ?? null)) {
            return self::$imagickFormatsCache = array_values(array_map('strval', $cached['formats']));
        }

        $imagick = self::newImagick();
        try {
            $formats = $imagick->queryFormats();
        } finally {
            $imagick->clear();
            $imagick->destroy();
        }
        \rex_file::putCache($file, ['key' => $key, 'formats' => $formats]);
        return self::$imagickFormatsCache = $formats;
    }

    /**
     * Configured maximum number of ImageMagick threads (0 = ImageMagick default).
     */
    public static function getImagickThreadLimit(): int
    {
        return max(0, (int) rex_config::get('media_negotiator', 'imagick_thread_limit', 1));
    }

    /**
     * Configured ImageMagick memory limit in MB (0 = ImageMagick default).
     * Above it the pixel cache is memory-mapped: slower, but a large image no
     * longer takes hundreds of MB per Apache worker.
     */
    public static function getImagickMemoryLimit(): int
    {
        return max(0, (int) rex_config::get('media_negotiator', 'imagick_memory_limit', 256));
    }

    /**
     * Configured ImageMagick memory-map limit in MB (0 = ImageMagick default).
     * Above it the pixel cache goes to disk.
     */
    public static function getImagickMapLimit(): int
    {
        return max(0, (int) rex_config::get('media_negotiator', 'imagick_map_limit', 512));
    }

    /**
     * New Imagick object with thread and memory limits applied.
     *
     * ImageMagick built with OpenMP starts a thread pool for every conversion.
     * Under mod_php (prefork) the worker processes are forked, and OpenMP is
     * not fork-safe: workers can hang forever after a conversion, and the
     * converted image never reaches the cache, so the next request starts
     * over. max_execution_time does not help, PHP only checks it between
     * opcodes, not inside the library. With one thread ImageMagick uses no
     * OpenMP pool. Limits set in the server environment (MAGICK_THREAD_LIMIT,
     * MAGICK_MEMORY_LIMIT, MAGICK_MAP_LIMIT) take precedence.
     */
    public static function newImagick(?string $file = null): \Imagick
    {
        if (!self::$imagickLimitsApplied) {
            self::$imagickLimitsApplied = true;
            $limits = [
                'THREAD' => self::getImagickThreadLimit(),
                'MEMORY' => self::getImagickMemoryLimit() * 1024 * 1024,
                'MAP' => self::getImagickMapLimit() * 1024 * 1024,
            ];
            foreach ($limits as $type => $limit) {
                $constant = \Imagick::class . '::RESOURCETYPE_' . $type;
                if ($limit <= 0 || false !== getenv('MAGICK_' . $type . '_LIMIT') || !defined($constant)) {
                    continue;
                }
                try {
                    \Imagick::setResourceLimit((int) constant($constant), $limit);
                } catch (\Throwable) {
                    // Resource not supported by this ImageMagick version: keep its default
                }
            }
        }

        return null === $file ? new \Imagick() : new \Imagick($file);
    }

    public static function webpPossible(): bool
    {
        if (null !== self::$webpPossibleCache) {
            return self::$webpPossibleCache;
        }
        $imagickFormats = self::getImagickFormats();
        $viaGd      = function_exists('imagewebp') && self::gdSupportsWebp();
        $viaImagick = in_array('WEBP', $imagickFormats, true);
        // libvips always supports WebP when the extension is available
        $viaVips    = self::vipsPossible();
        self::$webpPossibleCache = $viaGd || $viaImagick || $viaVips;
        return self::$webpPossibleCache;
    }

    public static function avifPossible(): bool
    {
        if (null !== self::$avifPossibleCache) {
            return self::$avifPossibleCache;
        }
        if (!\rex_version::compare(\rex::getVersion(), '5.15.0', '>=')) {
            self::$avifPossibleCache = false;
            return false;
        }
        $imagickFormats = self::getImagickFormats();
        $viaGd      = function_exists('imageavif') && self::gdSupportsAvif();
        $viaImagick = in_array('AVIF', $imagickFormats, true);
        // libvips >= 8.9 supports AVIF via libheif
        $viaVips    = self::vipsPossible();
        self::$avifPossibleCache = $viaGd || $viaImagick || $viaVips;
        return self::$avifPossibleCache;
    }

    /**
     * Returns true when the PHP vips extension is available.
     * libvips is significantly faster and uses much less memory than Imagick.
     */
    public static function vipsPossible(): bool
    {
        if (null !== self::$vipsPossibleCache) {
            return self::$vipsPossibleCache;
        }
        self::$vipsPossibleCache = function_exists('vips_image_new_from_buffer');
        return self::$vipsPossibleCache;
    }

    /**
     * Returns true when Imagick is forced via config (regardless of vips availability).
     */
    public static function getForceImagick(): bool
    {
        return (bool) rex_config::get('media_negotiator', 'force_imagick', false);
    }

    public static function gdSupportsWebp(): bool
    {
        $gdInfo = self::getGdInfo();
        return isset($gdInfo['WebP Support']) && $gdInfo['WebP Support'];
    }

    public static function gdSupportsAvif(): bool
    {
        $gdInfo = self::getGdInfo();
        return isset($gdInfo['AVIF Support']) && $gdInfo['AVIF Support'];
    }

    /** @return array<string, mixed> */
    private static function getGdInfo(): array
    {
        if (null === self::$gdInfoCache) {
            self::$gdInfoCache = function_exists('gd_info') ? gd_info() : [];
        }
        return self::$gdInfoCache;
    }

    /**
     * Returns the resolved output format for the current HTTP request.
     * Result is cached for the lifetime of the request so boot.php and the
     * effect class share the same computation.
     */
    public static function getRequestOutputFormat(): string
    {
        $acceptHeader = rex_server('HTTP_ACCEPT', 'string', '');

        if (self::$resolvedFormatCacheKey === $acceptHeader && null !== self::$resolvedFormatCache) {
            return self::$resolvedFormatCache;
        }

        $types = explode(',', $acceptHeader);
        $format = self::getOutputFormat($types);

        if ($format === 'default' && self::uaFallbackEnabled()) {
            $userAgent = rex_server('HTTP_USER_AGENT', 'string', '');
            $format = self::getOutputFormatFromUserAgent($userAgent);
        }

        self::$resolvedFormatCacheKey = $acceptHeader;
        self::$resolvedFormatCache = $format;
        return $format;
    }

    /**
     * Convert a raw image blob via libvips to target format blob (not GdImage).
     * libvips is faster and uses far less memory than Imagick.
     * Returns false when vips is unavailable or conversion fails.
     */
    public static function vipsConvert(string $blob, string $targetFormat, int $quality = -1): string|false
    {
        if (!self::vipsPossible()) {
            return false;
        }

        $result = vips_image_new_from_buffer($blob, '');
        if (!is_array($result) || isset($result['error']) || !isset($result['out'])) {
            return false;
        }

        $options = [];
        if (self::LOSSLESS === $quality && 'webp' === $targetFormat) {
            $options['lossless'] = true;
        } elseif ($quality >= 0) {
            $options['Q'] = min(100, $quality);
        }

        // heifsave_buffer only registers the ".heic"/".heif" suffixes, so ".avif" fails
        // as a buffer format. AVIF is HEIF with AV1 compression.
        $suffix = '.' . $targetFormat;
        if ($targetFormat === 'avif') {
            $suffix = '.heif';
            $options['compression'] = 'av1';
        }

        $out = vips_image_write_to_buffer($result['out'], $suffix, $options);
        if (!is_array($out) || isset($out['error']) || !isset($out['buffer'])) {
            return false;
        }

        return is_string($out['buffer']) ? $out['buffer'] : false;
    }

    /**
     * Convert an image blob to sRGB colour space via libvips ICC transform.
     * Returns a GdImage on success, false when vips is unavailable, has no
     * embedded ICC profile, or the transform fails.
     *
     * @param string $srgbProfilePath Absolute path to the sRGB ICC profile file.
     */
    public static function vipsSrgbConvert(string $blob, string $srgbProfilePath): \GdImage|false
    {
        if (!self::vipsPossible()) {
            return false;
        }

        $result = vips_image_new_from_buffer($blob, '');
        if (!is_array($result) || isset($result['error']) || !isset($result['out'])) {
            return false;
        }

        $image = $result['out'];

        // Apply EXIF orientation (equivalent to Imagick::autoOrient)
        $rotated = vips_call('autorot', $image);
        if (is_array($rotated) && !isset($rotated['error']) && isset($rotated['out'])) {
            $image = $rotated['out'];
        }

        // Check for embedded ICC profile
        $iccCheck = vips_call('get', $image, 'icc-profile-data');
        $hasIcc = is_array($iccCheck) && !isset($iccCheck['error']) && isset($iccCheck['out']);

        $hasAlphaResult = vips_call('hasalpha', $image);
        $hasAlpha = is_array($hasAlphaResult) && !isset($hasAlphaResult['error']) && !empty($hasAlphaResult['out']);

        if (!$hasIcc) {
            // No profile to convert – but we still return the autorotated image.
            // Prefer JPEG to mirror the Imagick path and avoid PNG gamma shifts.
            $out = vips_image_write_to_buffer(
                $image,
                $hasAlpha ? '.png' : '.jpg',
                $hasAlpha ? ['strip' => true] : ['Q' => 100, 'strip' => true],
            );
            if (!is_array($out) || isset($out['error']) || !isset($out['buffer'])) {
                return false;
            }
            return imagecreatefromstring($out['buffer']);
        }

        // Transform to sRGB using the embedded source profile.
        // intent: 0 = perceptual (matches Imagick default)
        $transformed = vips_call('icc_transform', $image, $srgbProfilePath, [
            'embedded' => true,
            'intent'   => 0,
        ]);
        if (!is_array($transformed) || isset($transformed['error']) || !isset($transformed['out'])) {
            return false;
        }

        // Strip all metadata before handing pixels to GD. For opaque images prefer
        // JPEG here to mirror the Imagick path more closely and avoid PNG gamma shifts.
        $out = vips_image_write_to_buffer(
            $transformed['out'],
            $hasAlpha ? '.png' : '.jpg',
            $hasAlpha ? ['strip' => true] : ['Q' => 100, 'strip' => true],
        );
        if (!is_array($out) || isset($out['error']) || !isset($out['buffer'])) {
            return false;
        }

        return imagecreatefromstring($out['buffer']);
    }

    /**
     * When $quality >= 0 the Imagick compression quality is applied before re-encoding.
     */
    /**
     * Convert image blob via Imagick to target format blob (not GdImage).
     * Returns the converted blob directly without trying to decode with GD.
     * Returns false when Imagick is unavailable or conversion fails.
     */
    public static function imagickConvert(string $blob, string $targetFormat, int $quality = -1): string|false
    {
        if (!class_exists(\Imagick::class)) {
            return false;
        }

        $imagick = self::newImagick();
        try {
            $imagick->readImageBlob($blob);
            $imagick->setImageFormat($targetFormat);
            if (self::LOSSLESS === $quality && 'webp' === $targetFormat) {
                $imagick->setOption('webp:lossless', 'true');
            } elseif ($quality >= 0) {
                $quality = min(100, $quality);
                // ImageMagick's HEIC/AVIF coder reads the quality from the wand
                // options (setCompressionQuality), not from the image. With only
                // setImageCompressionQuality() every AVIF was written at the
                // coder default of 50, whatever was configured. The WebP coder
                // reads both, so setting both is safe for every format.
                $imagick->setCompressionQuality($quality);
                $imagick->setImageCompressionQuality($quality);
            }
            return $imagick->getImageBlob();
        } finally {
            $imagick->clear();
            $imagick->destroy();
        }
    }

    /**
     * Convert an image blob to AVIF/WebP using GD.
     *
     * GD is a valuable third converter next to vips and Imagick:
     *
     *  - On servers that only ship GD (no vips, no Imagick) it is currently the
     *    only way to produce AVIF/WebP at all – previously nothing converted.
     *  - For AVIF it is tried before Imagick. Imagick used to ignore the
     *    compression quality (every level yielded the same, heavily
     *    over-compressed file); see imagickConvert() for the cause and fix.
     *
     * @param string $blob         Raw image data (already resized by the effect chain)
     * @param string $targetFormat 'avif' or 'webp'
     * @param int    $quality      0–100, or -1 for the encoder default
     */
    public static function gdConvert(string $blob, string $targetFormat, int $quality = -1): string|false
    {
        if ('avif' === $targetFormat && (!function_exists('imageavif') || !self::gdSupportsAvif())) {
            return false;
        }
        if ('webp' === $targetFormat && !function_exists('imagewebp')) {
            return false;
        }
        if (!in_array($targetFormat, ['avif', 'webp'], true)) {
            return false;
        }
        // Verlustfreies WebP kann GD erst mit IMG_WEBP_LOSSLESS (PHP 8.1, libgd 2.2.5)
        if (self::LOSSLESS === $quality && ('webp' !== $targetFormat || !defined('IMG_WEBP_LOSSLESS'))) {
            return false;
        }

        $img = @imagecreatefromstring($blob);
        if (false === $img) {
            return false;
        }

        try {
            imagepalettetotruecolor($img);
            imagealphablending($img, false);
            imagesavealpha($img, true);

            ob_start();
            if ('avif' === $targetFormat) {
                $ok = imageavif($img, null, $quality >= 0 ? min(100, $quality) : -1);
            } else {
                $ok = imagewebp($img, null, $quality >= 0 ? $quality : -1);
            }
            $out = ob_get_clean();

            return ($ok && is_string($out) && '' !== $out) ? $out : false;
        } finally {
            unset($img); // imagedestroy() ist seit PHP 8.0 wirkungslos und ab 8.5 deprecated
        }
    }
}
