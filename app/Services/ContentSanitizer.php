<?php

declare(strict_types=1);

/**
 * @author Laurent Dinclaux <laurent@gecka.nc>
 * @copyright 2026 Gecka
 * @license AGPL-3.0-or-later
 */

namespace App\Services;

use enshrined\svgSanitize\Sanitizer as SvgSanitizer;
use Illuminate\Support\Facades\Log;
use Sabberworm\CSS\CSSList\CSSList;
use Sabberworm\CSS\OutputFormat;
use Sabberworm\CSS\Parser as CssParser;
use Sabberworm\CSS\Property\AtRuleStatement;
use Sabberworm\CSS\Property\Charset;
use Sabberworm\CSS\Property\CSSNamespace;
use Sabberworm\CSS\RuleSet\DeclarationList;
use Sabberworm\CSS\Settings as CssSettings;
use Sabberworm\CSS\Value\CSSFunction;
use Sabberworm\CSS\Value\CSSString;
use Sabberworm\CSS\Value\RuleValueList;
use Sabberworm\CSS\Value\Size;
use Sabberworm\CSS\Value\URL;

/**
 * Content sanitization service for proxied resources.
 *
 * Applies type-specific sanitization rules to ensure proxied content
 * is safe. Handles SVG sanitization via the enshrined/svg-sanitize
 * library and CSS sanitization via sabberworm/php-css-parser AST parsing.
 *
 * @author Laurent Dinclaux <laurent@gecka.nc>
 * @copyright 2026 Gecka
 * @license AGPL-3.0-or-later
 */
class ContentSanitizer
{
    /** @var string|null Base URL of the proxy for rewriting CSS url() references */
    private ?string $proxyBaseUrl;

    /**
     * @param string|null $proxyBaseUrl Base URL for rewriting CSS url() references (e.g. "https://proxy.example.com").
     *                                  When set, external http/https URLs in CSS are rewritten to pass through the proxy.
     *                                  When null, external URLs are replaced with "about:invalid".
     */
    public function __construct(?string $proxyBaseUrl = null)
    {
        // Remove trailing slash
        $this->proxyBaseUrl = $proxyBaseUrl !== null ? rtrim($proxyBaseUrl, '/') : null;
    }

    /** @var array<int, string> CSS properties that allow code execution and must be blocked */
    private const array DANGEROUS_PROPERTIES = [
        'expression',
        'behavior',
        '-moz-binding',
    ];

    /** @var array<int, string> CSS value protocols that indicate malicious content */
    private const array DANGEROUS_PROTOCOLS = [
        'javascript:',
        'vbscript:',
    ];

    /** @var array<int, string> CSS functions whose quoted string arguments are URLs */
    private const array URL_STRING_FUNCTIONS = [
        'image-set',
        '-webkit-image-set',
        'image',
        'src',
    ];

    /** @var array<int, string> Resolution units the CSS parser does not recognise */
    private const array RESOLUTION_UNITS = ['x', 'dppx', 'dpi', 'dpcm'];

    /**
     * Sanitize content based on its MIME type.
     *
     * SVG and CSS content are actively sanitized; binary content types
     * (images, fonts, videos) are passed through unchanged.
     *
     * @param string $content     The raw content to sanitize
     * @param string $contentType The MIME type of the content
     * @return string|null The sanitized content, or null if sanitization failed
     */
    public function sanitize(string $content, string $contentType): ?string
    {
        return match ($contentType) {
            'image/svg+xml' => $this->sanitizeSvg($content),
            'text/css' => $this->sanitizeCss($content),
            default => $content,
        };
    }

    /**
     * Sanitize SVG content using the enshrined/svg-sanitize library.
     *
     * Removes remote references and minifies the output to prevent
     * external resource loading and reduce payload size, then runs the CSS
     * of <style> elements and style attributes through the CSS sanitizer.
     * A document the library cannot process, such as well-formed XML whose
     * root is not <svg>, is rejected.
     *
     * @param string $svgContent The raw SVG markup
     * @return string|null The sanitized SVG, or null if the content was rejected
     */
    private function sanitizeSvg(string $svgContent): ?string
    {
        $sanitizer = new SvgSanitizer();
        $sanitizer->removeRemoteReferences(true);
        $sanitizer->minify(true);

        try {
            $cleanSvg = $sanitizer->sanitize($svgContent);
        } catch (\Throwable $e) {
            Log::warning('SVG sanitizer failed, rejecting content', ['error' => $e->getMessage()]);
            return null;
        }

        if (!is_string($cleanSvg) || trim($cleanSvg) === '') {
            return null;
        }

        if (!str_contains($cleanSvg, 'style')) {
            return $cleanSvg;
        }

        return $this->sanitizeSvgStyles($cleanSvg);
    }

    /**
     * Run the CSS held by an SVG document through the CSS sanitizer.
     *
     * Covers <style> elements and style attributes. Their url() references are
     * not proxied: an SVG served as an image loads nothing, and inlined it
     * must load nothing either, so every reference other than a fragment or
     * a data: image becomes about:invalid. CSS the sanitizer rejects removes
     * the element or attribute that carried it.
     *
     * @param string $svg SVG markup already cleaned by the SVG library
     * @return string|null The SVG with sanitized styles, or null if it cannot be parsed again
     */
    private function sanitizeSvgStyles(string $svg): ?string
    {
        $document = new \DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $loaded = $document->loadXML($svg, LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        if (!$loaded) {
            return null;
        }

        $localCss = new self();
        $xpath = new \DOMXPath($document);

        foreach (iterator_to_array($xpath->query('//*[local-name()="style"]')) as $style) {
            $css = $localCss->sanitizeCss($style->textContent);
            if ($css === null) {
                $style->parentNode?->removeChild($style);
            } else {
                $style->textContent = $css;
            }
        }

        foreach (iterator_to_array($xpath->query('//@*[local-name()="style"]')) as $attribute) {
            $css = $localCss->sanitizeCss('x{' . $attribute->value . '}');
            $element = $attribute->ownerElement;
            if ($css === null || !preg_match('/^x\{([^{}]*)\}$/', $css, $match)) {
                $element?->removeAttributeNode($attribute);
            } else {
                $attribute->value = $match[1];
            }
        }

        $result = $document->saveXML();

        return $result === false ? null : $result;
    }

    /**
     * Sanitize CSS content using AST-based parsing.
     *
     * Parses the CSS into an abstract syntax tree using sabberworm/php-css-parser,
     * then walks the tree to remove dangerous constructs: @import rules, external
     * url() references, dangerous properties (expression, behavior, -moz-binding),
     * and script protocol values. Falls back to rejection on parse failure.
     *
     * @param string $cssContent The raw CSS content
     * @return string|null The sanitized CSS, or null if malicious content was detected
     */
    private function sanitizeCss(string $cssContent): ?string
    {
        // Remove null bytes before parsing
        $cssContent = str_replace("\0", '', $cssContent);

        // Reject obvious non-CSS content (HTML/script injection)
        if ($this->containsHtmlInjection($cssContent)) {
            Log::warning('CSS contains HTML injection attempt');
            return null;
        }

        // Parse CSS into AST
        try {
            $settings = CssSettings::create()->withLenientParsing(true);
            $parser = new CssParser($cssContent, $settings);
            $document = $parser->parse();
        } catch (\Exception $e) {
            Log::warning('CSS parse failed, rejecting content', ['error' => $e->getMessage()]);
            return null;
        }

        // Walk the AST and sanitize
        $rejected = $this->sanitizeCssList($document);
        if ($rejected) {
            return null;
        }

        return $document->render(OutputFormat::createCompact());
    }

    /**
     * Recursively sanitize a CSS list: the document, @media, @supports,
     * @keyframes and any other at-rule holding rules.
     *
     * Removes @import rules, sanitizes every declaration list (rule sets,
     * keyframe selectors, @font-face, @page) and drops any item of a type
     * not handled here, so a construct the walker does not know never
     * passes through unsanitized. Returns true if actively malicious content
     * was found and the entire stylesheet should be rejected.
     *
     * @param CSSList $list The CSS list to sanitize
     * @return bool True if the content should be rejected entirely
     */
    private function sanitizeCssList(CSSList $list): bool
    {
        $toRemove = [];

        foreach ($list->getContents() as $item) {
            if ($item instanceof CSSList) {
                if ($this->sanitizeCssList($item)) {
                    return true;
                }
            } elseif ($item instanceof DeclarationList) {
                if ($this->sanitizeDeclarations($item)) {
                    return true;
                }
            } elseif (!$item instanceof Charset && !$item instanceof CSSNamespace && !$item instanceof AtRuleStatement) {
                // @import, and any item type not listed above
                $toRemove[] = $item;
            }
        }

        foreach ($toRemove as $item) {
            $list->remove($item);
        }

        return false;
    }

    /**
     * Sanitize the declarations of a rule set, keyframe selector or at-rule.
     *
     * Removes declarations with dangerous property names and sanitizes url()
     * values in the remaining ones. Returns true if an actively malicious
     * value (javascript:, vbscript:, expression()) is detected.
     *
     * @param DeclarationList $declarations The declarations to sanitize
     * @return bool True if actively malicious content was found
     */
    private function sanitizeDeclarations(DeclarationList $declarations): bool
    {
        $toRemove = [];

        foreach ($declarations->getDeclarations() as $declaration) {
            $property = strtolower($declaration->getPropertyName());

            if (in_array($property, self::DANGEROUS_PROPERTIES, true)) {
                $toRemove[] = $declaration;
                continue;
            }

            $value = $declaration->getValue();
            if ($this->containsDangerousProtocol($value)) {
                Log::warning('Malicious CSS value detected', ['property' => $property]);
                return true;
            }

            $this->sanitizeValue($value);
        }

        foreach ($toRemove as $declaration) {
            $declarations->removeDeclaration($declaration);
        }

        return false;
    }

    /**
     * Check if a CSS value contains a dangerous protocol (javascript:, vbscript:).
     *
     * Recursively inspects value lists, functions, and URL objects.
     *
     * @param mixed $value The CSS value to inspect
     * @return bool True if a dangerous protocol was found
     */
    private function containsDangerousProtocol(mixed $value): bool
    {
        if ($value instanceof URL) {
            $urlString = $this->extractUrlString($value);
            foreach (self::DANGEROUS_PROTOCOLS as $protocol) {
                if (str_starts_with(strtolower(trim($urlString)), $protocol)) {
                    return true;
                }
            }
        }

        if ($value instanceof CSSFunction) {
            $name = strtolower($value->getName());
            if ($name === 'expression') {
                return true;
            }
            foreach ($value->getArguments() as $arg) {
                if ($this->containsDangerousProtocol($arg)) {
                    return true;
                }
            }
        }

        if ($value instanceof RuleValueList) {
            foreach ($value->getListComponents() as $component) {
                if ($this->containsDangerousProtocol($component)) {
                    return true;
                }
            }
        }

        if (is_string($value)) {
            $lower = strtolower(trim($value));
            foreach (self::DANGEROUS_PROTOCOLS as $protocol) {
                if (str_starts_with($lower, $protocol)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Sanitize url() values within a CSS value node.
     *
     * For external http/https URLs: rewrites them to pass through the proxy
     * (if a proxy base URL is configured) or replaces with "about:invalid".
     * Safe data URIs (data:image/*, data:font/*) and fragment references (#id)
     * are preserved unchanged. Inside the functions of URL_STRING_FUNCTIONS a
     * quoted string is a URL too and gets the same treatment.
     *
     * @param mixed $value          The CSS value to sanitize in-place
     * @param bool  $stringsAreUrls Whether a quoted string at this level is a URL
     * @return void
     */
    private function sanitizeValue(mixed $value, bool $stringsAreUrls = false): void
    {
        if ($value instanceof URL) {
            $urlString = $this->extractUrlString($value);
            if (!$this->isSafeUrl($urlString)) {
                $value->setURL(new CSSString($this->rewriteToProxyUrl($urlString) ?? 'about:invalid'));
            }
            return;
        }

        if ($stringsAreUrls && $value instanceof CSSString) {
            if (!$this->isSafeUrl($value->getString())) {
                $value->setString($this->rewriteToProxyUrl($value->getString()) ?? 'about:invalid');
            }
            return;
        }

        if ($value instanceof CSSFunction) {
            $stringsAreUrls = in_array(strtolower($value->getName()), self::URL_STRING_FUNCTIONS, true);
            foreach ($value->getArguments() as $arg) {
                $this->sanitizeValue($arg, $stringsAreUrls);
            }
            return;
        }

        if ($value instanceof RuleValueList) {
            $this->joinResolutionUnits($value);
            foreach ($value->getListComponents() as $component) {
                $this->sanitizeValue($component, $stringsAreUrls);
            }
        }
    }

    /**
     * Put back together a number and a resolution unit the parser split.
     *
     * The parser does not know the resolution units, so "2x" comes out as the
     * number 2 followed by the identifier "x", rendered "2 x", which breaks
     * image-set(). No CSS keyword is spelled like these units, so a unitless
     * number followed by one of them in a space-separated list is one value.
     *
     * @param RuleValueList $list The list to repair in place
     * @return void
     */
    private function joinResolutionUnits(RuleValueList $list): void
    {
        if ($list->getListSeparator() !== ' ') {
            return;
        }

        $components = $list->getListComponents();
        $joined = [];

        for ($i = 0, $count = count($components); $i < $count; $i++) {
            $component = $components[$i];
            $next = $components[$i + 1] ?? null;

            if ($component instanceof Size && $component->getUnit() === null
                && is_string($next) && in_array(strtolower($next), self::RESOLUTION_UNITS, true)
            ) {
                $joined[] = new Size($component->getSize(), strtolower($next));
                $i++;
                continue;
            }

            $joined[] = $component;
        }

        if (count($joined) !== count($components)) {
            $list->setListComponents($joined);
        }
    }

    /**
     * Rewrite an external URL to pass through the proxy.
     *
     * Only http://, https://, and protocol-relative (//) URLs are rewritten.
     * Returns null if the URL cannot be proxied (no base URL configured,
     * or the URL uses an unsupported scheme).
     *
     * @param string $url The external URL to rewrite
     * @return string|null The proxy URL, or null if not rewritable
     */
    private function rewriteToProxyUrl(string $url): ?string
    {
        if ($this->proxyBaseUrl === null) {
            return null;
        }

        $trimmed = trim($url);

        // Protocol-relative URL: prepend https:
        if (str_starts_with($trimmed, '//')) {
            $trimmed = 'https:' . $trimmed;
        }

        // Only proxy http/https URLs
        $lower = strtolower($trimmed);
        if (!str_starts_with($lower, 'http://') && !str_starts_with($lower, 'https://')) {
            return null;
        }

        $encoded = rtrim(strtr(base64_encode($trimmed), '+/', '-_'), '=');

        return $this->proxyBaseUrl . '/i/' . $encoded;
    }

    /**
     * Extract the URL string from a sabberworm URL value object.
     *
     * @param URL $url The URL value object
     * @return string The raw URL string
     */
    private function extractUrlString(URL $url): string
    {
        $inner = $url->getURL();

        if ($inner instanceof CSSString) {
            return $inner->getString();
        }

        return (string) $inner;
    }

    /**
     * Check if a URL value is safe to keep in sanitized CSS.
     *
     * Safe URLs are: data:image/* URIs, data:font/* URIs, and
     * fragment-only references (#id). Everything else is blocked.
     *
     * @param string $url The URL string to check
     * @return bool True if the URL is safe to preserve
     */
    private function isSafeUrl(string $url): bool
    {
        $url = trim($url);

        // Fragment-only references (#gradient, #filter, etc.)
        if (str_starts_with($url, '#')) {
            return true;
        }

        // data:image/* (safe embedded images)
        if (preg_match('/^data:image\//i', $url)) {
            return true;
        }

        // data:font/* and data:application/font-* (embedded fonts)
        if (preg_match('/^data:(?:font|application\/(?:font-|x-font-|vnd\.ms-))/i', $url)) {
            return true;
        }

        return false;
    }

    /**
     * Check if CSS content contains HTML injection attempts.
     *
     * Detects script tags and HTML comments that could break out
     * of a style context.
     *
     * @param string $content The raw CSS content to check
     * @return bool True if HTML injection was detected
     */
    private function containsHtmlInjection(string $content): bool
    {
        $patterns = [
            '/<\s*script/i',
            '/<\s*\/\s*script/i',
            '/<!--/',
            '/-->/',
        ];

        foreach ($patterns as $pattern) {
            if (preg_match($pattern, $content)) {
                return true;
            }
        }

        return false;
    }
}
