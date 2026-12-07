<?php

declare(strict_types=1);

/**
 * @author Laurent Dinclaux <laurent@gecka.nc>
 * @copyright 2026 Gecka
 * @license AGPL-3.0-or-later
 */

namespace App\Services;

use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;

/**
 * Renders an SVG document to PNG with rsvg-convert (librsvg).
 *
 * The document goes to the binary on its standard input and the PNG comes
 * back on its standard output, so nothing is written to disk. librsvg loads
 * no resource over the network and refuses file references from a document
 * that has no base path, which is the case of standard input.
 *
 * The image keeps the size the root element declares in its attributes. A
 * document larger than the configured maximum, or one that declares no
 * usable size, is scaled to fit a square of that maximum. librsvg allocates
 * the whole surface, and a few bytes of SVG can ask for gigabytes of it, so
 * it is never left to pick the size of the output itself.
 *
 * @author Laurent Dinclaux <laurent@gecka.nc>
 * @copyright 2026 Gecka
 * @license AGPL-3.0-or-later
 */
class SvgRasterizer
{
    private const PNG_SIGNATURE = "\x89PNG\r\n\x1A\n";

    /** CSS pixels per unit, at the 96 dpi librsvg renders with */
    private const UNITS = [
        '' => 1.0,
        'px' => 1.0,
        'pt' => 96 / 72,
        'pc' => 16.0,
        'in' => 96.0,
        'cm' => 96 / 2.54,
        'mm' => 96 / 25.4,
    ];

    /**
     * @param string $binary       Name or path of the rsvg-convert binary
     * @param int    $maxDimension Largest width or height of the PNG, in pixels
     * @param int    $timeout      Seconds the conversion may run
     * @param int    $maxOutput    Largest PNG accepted, in bytes
     */
    public function __construct(
        private string $binary,
        private int $maxDimension,
        private int $timeout,
        private int $maxOutput,
    ) {}

    /**
     * Render an SVG document to PNG.
     *
     * @param string $svg The SVG document
     * @return string|null The PNG, or null when the conversion failed
     */
    public function rasterize(string $svg): ?string
    {
        $size = $this->intrinsicSize($svg);
        $fits = $size !== null && max($size) <= $this->maxDimension;

        // The box is always given: librsvg also takes the size from CSS
        // (a style attribute or a rule on the root), which is not read here.
        $command = [
            $this->binary,
            '--format=png',
            '--width=' . ($fits ? (int) ceil($size[0]) : $this->maxDimension),
            '--height=' . ($fits ? (int) ceil($size[1]) : $this->maxDimension),
            '--keep-aspect-ratio',
        ];

        try {
            $result = Process::timeout($this->timeout)->input($svg)->run($command);
        } catch (\Throwable $e) {
            Log::warning('[SvgRasterizer] rsvg-convert did not run', [
                'binary' => $this->binary,
                'exception_class' => $e::class,
                'reason' => $e->getMessage(),
            ]);

            return null;
        }

        if (!$result->successful()) {
            Log::warning('[SvgRasterizer] rsvg-convert failed', [
                'exit_code' => $result->exitCode(),
                'stderr' => mb_strimwidth(trim($result->errorOutput()), 0, 300, '...'),
            ]);

            return null;
        }

        $png = $result->output();

        if (!str_starts_with($png, self::PNG_SIGNATURE)) {
            Log::warning('[SvgRasterizer] rsvg-convert did not return a PNG');

            return null;
        }

        if (strlen($png) > $this->maxOutput) {
            Log::warning('[SvgRasterizer] PNG too large', [
                'size' => strlen($png),
                'max' => $this->maxOutput,
            ]);

            return null;
        }

        return $png;
    }

    /**
     * Size in pixels the document declares on its root element.
     *
     * Follows what librsvg does with it: an absolute width and height are
     * taken as they are, a missing or relative one comes from the viewBox,
     * scaled to the other when that one is absolute.
     *
     * @param string $svg The SVG document
     * @return array{0: float, 1: float}|null Width and height, or null when the root declares neither
     */
    public function intrinsicSize(string $svg): ?array
    {
        $document = new \DOMDocument();

        if (!@$document->loadXML($svg, LIBXML_NONET) || $document->documentElement === null) {
            return null;
        }

        $root = $document->documentElement;
        $width = $this->pixels($root->getAttribute('width'));
        $height = $this->pixels($root->getAttribute('height'));

        if ($width !== null && $height !== null) {
            return [$width, $height];
        }

        $box = preg_split('/[\s,]+/', trim($root->getAttribute('viewBox')));
        if ($box === false || count($box) !== 4 || !is_numeric($box[2]) || !is_numeric($box[3])) {
            return null;
        }

        $boxWidth = (float) $box[2];
        $boxHeight = (float) $box[3];
        if ($boxWidth <= 0 || $boxHeight <= 0) {
            return null;
        }

        return match (true) {
            $width !== null => [$width, $width * $boxHeight / $boxWidth],
            $height !== null => [$height * $boxWidth / $boxHeight, $height],
            default => [$boxWidth, $boxHeight],
        };
    }

    /**
     * Convert an absolute SVG length to pixels.
     *
     * @param string $length The attribute value, such as "24", "10cm" or "100%"
     * @return float|null The length in pixels, or null for an empty, relative or non-positive one
     */
    private function pixels(string $length): ?float
    {
        if (preg_match('/^\s*([0-9]*\.?[0-9]+(?:e[+-]?[0-9]+)?)\s*([a-z]*)\s*$/i', $length, $matches) !== 1) {
            return null;
        }

        $factor = self::UNITS[strtolower($matches[2])] ?? null;
        $pixels = (float) $matches[1] * ($factor ?? 0.0);

        return $pixels > 0 ? $pixels : null;
    }
}
