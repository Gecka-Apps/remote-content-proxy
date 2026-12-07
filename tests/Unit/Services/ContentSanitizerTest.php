<?php

declare(strict_types=1);

use App\Services\ContentSanitizer;

beforeEach(function (): void {
    $this->proxyBaseUrl = 'https://proxy.example.com';
    $this->sanitizer = new ContentSanitizer();
    $this->sanitizerWithProxy = new ContentSanitizer(proxyBaseUrl: $this->proxyBaseUrl);
});

// --- Passthrough (binary content) ---

test('binary content passes through', function (): void {
    $binary = random_bytes(100);
    $result = $this->sanitizer->sanitize($binary, 'image/png');
    expect($result)->toBe($binary);
});

test('font content passes through', function (): void {
    $font = 'wOFF' . random_bytes(50);
    $result = $this->sanitizer->sanitize($font, 'font/woff');
    expect($result)->toBe($font);
});

test('video content passes through', function (): void {
    $video = random_bytes(200);
    $result = $this->sanitizer->sanitize($video, 'video/mp4');
    expect($result)->toBe($video);
});

// --- SVG sanitization ---

test('sanitizes valid svg', function (): void {
    $svg = '<svg xmlns="http://www.w3.org/2000/svg"><rect width="100" height="100"/></svg>';
    $result = $this->sanitizer->sanitize($svg, 'image/svg+xml');
    expect($result)->not->toBeNull();
    expect($result)->toContain('<svg');
    expect($result)->toContain('rect');
});

test('svg removes script tags', function (): void {
    $svg = '<svg xmlns="http://www.w3.org/2000/svg"><script>alert("xss")</script><rect width="100" height="100"/></svg>';
    $result = $this->sanitizer->sanitize($svg, 'image/svg+xml');
    expect($result)->not->toBeNull();
    expect($result)->not->toContain('script');
});

test('rejects empty svg', function (): void {
    $result = $this->sanitizer->sanitize('', 'image/svg+xml');
    expect($result)->toBeNull();
});

test('svg rejects a document whose root is not svg', function (string $xml): void {
    expect($this->sanitizer->sanitize($xml, 'image/svg+xml'))->toBeNull();
})->with([
    'html root' => '<?xml version="1.0"?><html><body/></html>',
    'bare element' => '<foo/>',
    'svg in a foreign namespace' => '<svg xmlns="http://example.com/x"><rect/></svg>',
]);

test('svg removes remote references', function (string $svg): void {
    $result = $this->sanitizer->sanitize($svg, 'image/svg+xml');
    expect($result)->not->toBeNull();
    expect($result)->toContain('<svg');
    expect($result)->not->toContain('evil.test');
})->with([
    'image href' => '<svg xmlns="http://www.w3.org/2000/svg"><image href="https://evil.test/a.png"/></svg>',
    'image xlink:href' => '<svg xmlns="http://www.w3.org/2000/svg" xmlns:xlink="http://www.w3.org/1999/xlink">'
        . '<image xlink:href="https://evil.test/a.png"/></svg>',
    'protocol-relative href' => '<svg xmlns="http://www.w3.org/2000/svg"><image href="//evil.test/a.png"/></svg>',
    'pattern href' => '<svg xmlns="http://www.w3.org/2000/svg"><pattern href="https://evil.test/p.svg#p"/></svg>',
    'style element import' => '<svg xmlns="http://www.w3.org/2000/svg">'
        . '<style>@import "https://evil.test/a.css"; rect{fill:red}</style><rect/></svg>',
    'style element url' => '<svg xmlns="http://www.w3.org/2000/svg">'
        . '<style>rect{fill:url(https://evil.test/a.png)}</style><rect/></svg>',
    'style element image-set' => '<svg xmlns="http://www.w3.org/2000/svg">'
        . '<style>rect{background:image-set("https://evil.test/a.png" 1x)}</style><rect/></svg>',
    'style attribute' => '<svg xmlns="http://www.w3.org/2000/svg">'
        . '<rect style="fill:red;background:url(https://evil.test/a.png)"/></svg>',
    'presentation attributes' => '<svg xmlns="http://www.w3.org/2000/svg">'
        . '<rect filter="url(https://evil.test/f.svg#f)" fill="url(https://evil.test/f.svg#g)"/></svg>',
    'link' => '<svg xmlns="http://www.w3.org/2000/svg"><a href="https://evil.test/"><rect/></a></svg>',
]);

test('svg runs style elements through the css sanitizer', function (): void {
    $svg = '<svg xmlns="http://www.w3.org/2000/svg"><style>rect{fill:red;behavior:url(x.htc);background:url(/x.png)}</style><rect/></svg>';
    $result = $this->sanitizerWithProxy->sanitize($svg, 'image/svg+xml');
    expect($result)->toContain('<style>')->toContain('fill:red');
    expect($result)->not->toContain('behavior')->not->toContain('/x.png')->not->toContain($this->proxyBaseUrl);
});

test('svg drops a style element the css sanitizer rejects', function (): void {
    $svg = '<svg xmlns="http://www.w3.org/2000/svg"><style>rect{width:expression(alert(1))}</style><rect/></svg>';
    $result = $this->sanitizer->sanitize($svg, 'image/svg+xml');
    expect($result)->toContain('<rect')->not->toContain('<style')->not->toContain('expression');
});

test('svg runs style attributes through the css sanitizer', function (): void {
    $svg = '<svg xmlns="http://www.w3.org/2000/svg"><rect style="fill:red;behavior:url(x.htc);mask:url(/m.svg#m)"/></svg>';
    $result = $this->sanitizer->sanitize($svg, 'image/svg+xml');
    expect($result)->toContain('style="fill:red;')->not->toContain('behavior')->not->toContain('/m.svg');
});

test('svg drops a style attribute that breaks out of its declarations', function (): void {
    $svg = '<svg xmlns="http://www.w3.org/2000/svg"><rect style="fill:red} rect{fill:blue"/></svg>';
    $result = $this->sanitizer->sanitize($svg, 'image/svg+xml');
    expect($result)->toContain('<rect')->not->toContain('style=');
});

test('svg keeps local references', function (): void {
    $svg = '<svg xmlns="http://www.w3.org/2000/svg"><defs><linearGradient id="g"/></defs>'
        . '<rect fill="url(#g)"/></svg>';
    $result = $this->sanitizer->sanitize($svg, 'image/svg+xml');
    expect($result)->toContain('fill="url(#g)"');
});

// --- CSS basic sanitization ---

test('valid css passes', function (): void {
    $css = 'body { color: red; } .header { font-size: 14px; }';
    $result = $this->sanitizer->sanitize($css, 'text/css');
    expect($result)->not->toBeNull();
    expect($result)->toContain('color:red');
    expect($result)->toContain('font-size:14px');
});

test('css rejects javascript expression', function (): void {
    $css = 'body { width: expression(alert(1)); }';
    $result = $this->sanitizer->sanitize($css, 'text/css');
    expect($result)->toBeNull();
});

test('css rejects javascript protocol quoted', function (): void {
    $css = 'body { background: url("javascript:alert(1)"); }';
    $result = $this->sanitizer->sanitize($css, 'text/css');
    expect($result)->toBeNull();
});

test('css sanitizes javascript protocol unquoted', function (): void {
    $css = 'body { background: url(javascript:alert(1)); }';
    $result = $this->sanitizer->sanitize($css, 'text/css');
    expect($result)->not->toBeNull();
    expect($result)->not->toContain('javascript');
});

test('css strips behavior property', function (): void {
    $css = 'body { behavior: url(malicious.htc); color: red; }';
    $result = $this->sanitizer->sanitize($css, 'text/css');
    expect($result)->not->toBeNull();
    expect($result)->not->toContain('behavior');
    expect($result)->toContain('color:red');
});

test('css strips moz binding property', function (): void {
    $css = 'body { -moz-binding: url(evil.xml#exploit); color: blue; }';
    $result = $this->sanitizer->sanitize($css, 'text/css');
    expect($result)->not->toBeNull();
    expect($result)->not->toContain('-moz-binding');
    expect($result)->toContain('color:blue');
});

test('css rejects data uri html', function (): void {
    $css = '@import url(data: text/html,<script>alert(1)</script>);';
    $result = $this->sanitizer->sanitize($css, 'text/css');
    expect($result)->toBeNull();
});

test('css rejects script tags', function (): void {
    $css = '</style><script>alert(1)</script><style>';
    $result = $this->sanitizer->sanitize($css, 'text/css');
    expect($result)->toBeNull();
});

test('css strips null bytes', function (): void {
    $css = "body { color: red; }\0";
    $result = $this->sanitizer->sanitize($css, 'text/css');
    expect($result)->not->toBeNull();
    expect($result)->not->toContain("\0");
});

test('css rejects vbscript protocol', function (): void {
    $css = 'body { background: url(vbscript:exec); }';
    $result = $this->sanitizer->sanitize($css, 'text/css');
    expect($result)->toBeNull();
});

// --- CSS @import removal ---

test('css removes import rules', function (): void {
    $css = '@import url("https://evil.com/tracker.css"); body { color: red; }';
    $result = $this->sanitizer->sanitize($css, 'text/css');
    expect($result)->not->toBeNull();
    expect($result)->not->toContain('@import');
    expect($result)->toContain('color:red');
});

test('css removes import with string', function (): void {
    $css = "@import 'https://evil.com/track.css'; body { color: red; }";
    $result = $this->sanitizer->sanitize($css, 'text/css');
    expect($result)->not->toBeNull();
    expect($result)->not->toContain('evil.com');
});

// --- CSS url() without proxy rewriting (about:invalid fallback) ---

test('css replaces external url with about invalid', function (): void {
    $css = 'body { background: url("https://evil.com/pixel.png"); }';
    $result = $this->sanitizer->sanitize($css, 'text/css');
    expect($result)->not->toBeNull();
    expect($result)->not->toContain('evil.com');
    expect($result)->toContain('about:invalid');
});

test('css replaces protocol relative url without proxy', function (): void {
    $css = 'body { background: url("//evil.com/pixel.png"); }';
    $result = $this->sanitizer->sanitize($css, 'text/css');
    expect($result)->not->toBeNull();
    expect($result)->not->toContain('evil.com');
    expect($result)->toContain('about:invalid');
});

test('css replaces absolute path url without proxy', function (): void {
    $css = 'body { background: url("/images/bg.png"); }';
    $result = $this->sanitizer->sanitize($css, 'text/css');
    expect($result)->not->toBeNull();
    expect($result)->not->toContain('/images/bg.png');
    expect($result)->toContain('about:invalid');
});

test('css replaces relative path url without proxy', function (): void {
    $css = 'body { background: url("images/bg.png"); }';
    $result = $this->sanitizer->sanitize($css, 'text/css');
    expect($result)->not->toBeNull();
    expect($result)->not->toContain('images/bg.png');
    expect($result)->toContain('about:invalid');
});

// --- CSS url() with proxy rewriting ---

test('css rewrites https url to proxy', function (): void {
    $originalUrl = 'https://cdn.example.com/bg.png';
    $css = "body { background: url(\"{$originalUrl}\"); }";
    $result = $this->sanitizerWithProxy->sanitize($css, 'text/css');
    expect($result)->not->toBeNull();
    expect($result)->not->toContain('cdn.example.com');
    $expectedEncoded = base64url($originalUrl);
    expect($result)->toContain($this->proxyBaseUrl . '/i/' . $expectedEncoded);
});

test('css rewrites http url to proxy', function (): void {
    $originalUrl = 'http://images.example.com/photo.jpg';
    $css = "body { background: url(\"{$originalUrl}\"); }";
    $result = $this->sanitizerWithProxy->sanitize($css, 'text/css');
    expect($result)->not->toBeNull();
    $expectedEncoded = base64url($originalUrl);
    expect($result)->toContain($this->proxyBaseUrl . '/i/' . $expectedEncoded);
});

test('css rewrites protocol relative url to proxy', function (): void {
    $css = 'body { background: url("//cdn.example.com/bg.png"); }';
    $result = $this->sanitizerWithProxy->sanitize($css, 'text/css');
    expect($result)->not->toBeNull();
    expect($result)->not->toContain('cdn.example.com');
    // Protocol-relative URLs get https: prepended before encoding
    $expectedEncoded = base64url('https://cdn.example.com/bg.png');
    expect($result)->toContain($this->proxyBaseUrl . '/i/' . $expectedEncoded);
});

test('css rewrites url in font face', function (): void {
    $originalUrl = 'https://fonts.example.com/roboto.woff2';
    $css = "@font-face { src: url(\"{$originalUrl}\"); }";
    $result = $this->sanitizerWithProxy->sanitize($css, 'text/css');
    expect($result)->not->toBeNull();
    $expectedEncoded = base64url($originalUrl);
    expect($result)->toContain($this->proxyBaseUrl . '/i/' . $expectedEncoded);
});

test('css rewrites url in media query', function (): void {
    $originalUrl = 'https://cdn.example.com/mobile-bg.png';
    $css = "@media screen { body { background: url(\"{$originalUrl}\"); color: red; } }";
    $result = $this->sanitizerWithProxy->sanitize($css, 'text/css');
    expect($result)->not->toBeNull();
    $expectedEncoded = base64url($originalUrl);
    expect($result)->toContain($this->proxyBaseUrl . '/i/' . $expectedEncoded);
    expect($result)->toContain('color:red');
});

test('css rewrites multiple urls', function (): void {
    $url1 = 'https://a.com/1.png';
    $url2 = 'https://b.com/2.png';
    $css = "body { background: url(\"{$url1}\"), url(\"{$url2}\"); }";
    $result = $this->sanitizerWithProxy->sanitize($css, 'text/css');
    expect($result)->not->toBeNull();
    expect($result)->toContain(base64url($url1));
    expect($result)->toContain(base64url($url2));
});

test('css does not rewrite non proxiable urls', function (): void {
    // Relative paths cannot be proxied (no scheme), should get about:invalid
    $css = 'body { background: url("/images/bg.png"); }';
    $result = $this->sanitizerWithProxy->sanitize($css, 'text/css');
    expect($result)->not->toBeNull();
    expect($result)->toContain('about:invalid');
});

// --- CSS url() preservation (safe URLs remain unchanged) ---

test('css preserves data image uri', function (): void {
    $css = 'body { background: url("data:image/png;base64,iVBOR..."); }';
    $result = $this->sanitizer->sanitize($css, 'text/css');
    expect($result)->not->toBeNull();
    expect($result)->toContain('data:image/png');
});

test('css preserves fragment reference', function (): void {
    $css = '.icon { filter: url(#drop-shadow); }';
    $result = $this->sanitizer->sanitize($css, 'text/css');
    expect($result)->not->toBeNull();
    expect($result)->toContain('#drop-shadow');
});

test('css preserves data font uri', function (): void {
    $css = '@font-face { src: url("data:font/woff2;base64,d09G..."); }';
    $result = $this->sanitizer->sanitize($css, 'text/css');
    expect($result)->not->toBeNull();
    expect($result)->toContain('data:font/woff2');
});

test('css preserves safe urls with proxy enabled', function (): void {
    // Safe URLs (data:, #fragment) should NOT be rewritten even with proxy enabled
    $css = 'body { background: url("data:image/png;base64,abc"); filter: url(#blur); }';
    $result = $this->sanitizerWithProxy->sanitize($css, 'text/css');
    expect($result)->not->toBeNull();
    expect($result)->toContain('data:image/png');
    expect($result)->toContain('#blur');
    expect($result)->not->toContain($this->proxyBaseUrl);
});

// --- Mixed scenarios with proxy ---

test('css mixed safe and external urls with proxy', function (): void {
    $externalUrl = 'https://cdn.example.com/bg.png';
    $css = "body { background: url(\"{$externalUrl}\"), url(\"data:image/png;base64,abc\"); }";
    $result = $this->sanitizerWithProxy->sanitize($css, 'text/css');
    expect($result)->not->toBeNull();
    // External URL rewritten to proxy
    expect($result)->toContain(base64url($externalUrl));
    // Data URI preserved as-is
    expect($result)->toContain('data:image/png');
});

// --- URLs given as strings ---

test('css rewrites string urls of image functions', function (string $css, string $url): void {
    $result = $this->sanitizerWithProxy->sanitize($css, 'text/css');
    expect($result)->not->toBeNull();
    expect($result)->not->toContain('evil.test');
    expect($result)->toContain($this->proxyBaseUrl . '/i/' . base64url($url));
})->with([
    'image-set' => ['a{background:image-set("https://evil.test/a.png" 1x)}', 'https://evil.test/a.png'],
    '-webkit-image-set' => ['a{background:-webkit-image-set("https://evil.test/a.png" 2x)}', 'https://evil.test/a.png'],
    'image' => ['a{background:image("https://evil.test/a.png")}', 'https://evil.test/a.png'],
    'protocol-relative' => ['a{background:image-set("//evil.test/a.png" 1x)}', 'https://evil.test/a.png'],
]);

test('css replaces string urls of image functions without a proxy', function (): void {
    $result = $this->sanitizer->sanitize('a{background:image-set("https://evil.test/a.png" 1x, "/b.png" 2x)}', 'text/css');
    expect($result)->not->toContain('evil.test')->not->toContain('/b.png')->toContain('about:invalid');
});

test('css leaves strings outside image functions alone', function (): void {
    $result = $this->sanitizerWithProxy->sanitize('a::before{content:"https://example.com/"}', 'text/css');
    expect($result)->toContain('content:"https://example.com/"');
});

test('css keeps resolution units of image-set candidates attached', function (): void {
    $css = 'a{background:image-set(url(data:image/png;base64,AA) 1x, url(data:image/png;base64,BB) 2dppx, url(data:image/png;base64,CC) 1.5x)}';
    $result = $this->sanitizer->sanitize($css, 'text/css');
    expect($result)->toContain(') 1x,')->toContain(') 2dppx,')->toContain(') 1.5x)');
});

test('css keeps a number followed by a keyword apart', function (): void {
    $result = $this->sanitizer->sanitize('a{margin:0 auto}', 'text/css');
    expect($result)->toContain('margin:0 auto');
});

// --- Nested blocks ---

test('css sanitizes urls inside keyframes', function (string $css): void {
    $result = $this->sanitizerWithProxy->sanitize($css, 'text/css');
    expect($result)->not->toBeNull();
    expect($result)->not->toContain('evil.test');
    expect($result)->toContain($this->proxyBaseUrl . '/i/');
})->with([
    'keyframes' => '@keyframes x{from{background:url(https://evil.test/kf.png)}}',
    'vendor keyframes' => '@-webkit-keyframes x{50%{background:url(//evil.test/kf.png)}}',
    'keyframes inside media' => '@media screen{@keyframes x{to{background:url("https://evil.test/kf.png")}}}',
    'supports' => '@supports (display:grid){a{background:url(https://evil.test/s.png)}}',
    'page' => '@page{background:url(https://evil.test/p.png)}',
    'counter-style' => '@counter-style x{symbols:url(https://evil.test/c.png)}',
]);

test('css strips dangerous properties inside keyframes', function (): void {
    $css = '@keyframes x{from{behavior:url(x.htc);-moz-binding:url(x.xml#b);color:red}}';
    $result = $this->sanitizer->sanitize($css, 'text/css');
    expect($result)->not->toBeNull();
    expect($result)->not->toContain('behavior');
    expect($result)->not->toContain('binding');
    expect($result)->toContain('color:red');
});

test('css rejects expression inside keyframes', function (): void {
    $css = '@keyframes x{from{width:expression(alert(1))}}';
    expect($this->sanitizer->sanitize($css, 'text/css'))->toBeNull();
});

test('css keeps harmless statements', function (): void {
    $css = '@charset "utf-8"; @layer base; a{color:red}';
    $result = $this->sanitizer->sanitize($css, 'text/css');
    expect($result)->toContain('@charset')->toContain('@layer base')->toContain('color:red');
});
