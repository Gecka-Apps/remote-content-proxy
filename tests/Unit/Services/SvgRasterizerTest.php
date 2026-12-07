<?php

declare(strict_types=1);

use App\Services\SvgRasterizer;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\Process;
use Symfony\Component\Process\ExecutableFinder;

const PNG_SIGNATURE = "\x89PNG\r\n\x1A\n";

// Process::result() ends its output with a line feed.
const FAKE_PNG = PNG_SIGNATURE . "data\n";

function svg(string $attributes, string $body = '<rect width="10" height="10"/>'): string
{
    return '<svg xmlns="http://www.w3.org/2000/svg" ' . $attributes . '>' . $body . '</svg>';
}

function rasterizer(string $binary = 'rsvg-convert', int $maxDimension = 2048, int $maxOutput = 1024 * 1024): SvgRasterizer
{
    return new SvgRasterizer($binary, $maxDimension, 5, $maxOutput);
}

// --- intrinsicSize ---

test('intrinsic size reads the declared size', function (string $attributes, ?array $expected): void {
    $size = rasterizer()->intrinsicSize(svg($attributes));

    if ($expected === null) {
        expect($size)->toBeNull();

        return;
    }

    expect(round($size[0], 1))->toBe($expected[0])
        ->and(round($size[1], 1))->toBe($expected[1]);
})->with([
    'unitless' => ['width="24" height="32"', [24.0, 32.0]],
    'pixels' => ['width="24px" height="32px"', [24.0, 32.0]],
    'centimetres' => ['width="10cm" height="5cm"', [378.0, 189.0]],
    'points' => ['width="72pt" height="36pt"', [96.0, 48.0]],
    'viewBox only' => ['viewBox="0 0 100 50"', [100.0, 50.0]],
    'viewBox with commas' => ['viewBox="0,0,100,50"', [100.0, 50.0]],
    'percentages fall back to the viewBox' => ['width="100%" height="100%" viewBox="0 0 100 50"', [100.0, 50.0]],
    'width scales the viewBox' => ['width="200" viewBox="0 0 100 50"', [200.0, 100.0]],
    'height scales the viewBox' => ['height="200" viewBox="0 0 100 50"', [400.0, 200.0]],
    'nothing declared' => ['', null],
    'relative units without a viewBox' => ['width="10em" height="5em"', null],
    'empty viewBox' => ['viewBox="0 0 0 0"', null],
    'zero width without a viewBox' => ['width="0" height="10"', null],
]);

test('intrinsic size of a document that does not parse is unknown', function (): void {
    expect(rasterizer()->intrinsicSize('<svg'))->toBeNull();
});

// --- command ---

test('a document within the limit is rendered at its own size', function (): void {
    Process::fake(['*' => Process::result(FAKE_PNG)]);

    $svg = svg('width="24" height="31.5"');

    expect(rasterizer()->rasterize($svg))->toBe(FAKE_PNG);

    Process::assertRan(fn(PendingProcess $process) => $process->command === [
        'rsvg-convert', '--format=png', '--width=24', '--height=32', '--keep-aspect-ratio',
    ]
        && $process->input === $svg
        && $process->timeout === 5);
});

test('a document over the limit is scaled to fit', function (string $attributes): void {
    Process::fake(['*' => Process::result(FAKE_PNG)]);

    rasterizer(maxDimension: 512)->rasterize(svg($attributes));

    Process::assertRan(fn(PendingProcess $process) => $process->command === [
        'rsvg-convert', '--format=png', '--width=512', '--height=512', '--keep-aspect-ratio',
    ]);
})->with([
    'too wide' => ['width="20000" height="10"'],
    'too tall' => ['width="10" height="20000"'],
    'huge viewBox' => ['viewBox="0 0 100000 100000"'],
    'overflowing number' => ['width="1e400" height="10"'],
    'no declared size' => [''],
]);

// --- failures ---

test('a failed conversion returns null', function (): void {
    Process::fake(['*' => Process::result('', 'XML parse error', 1)]);

    expect(rasterizer()->rasterize(svg('width="24" height="24"')))->toBeNull();
});

test('output that is not a png returns null', function (): void {
    Process::fake(['*' => Process::result('<svg/>')]);

    expect(rasterizer()->rasterize(svg('width="24" height="24"')))->toBeNull();
});

test('a png over the size limit returns null', function (): void {
    Process::fake(['*' => Process::result(PNG_SIGNATURE . str_repeat('a', 200))]);

    expect(rasterizer(maxOutput: 100)->rasterize(svg('width="24" height="24"')))->toBeNull();
});

test('a missing binary returns null', function (): void {
    expect(rasterizer('/nonexistent/rsvg-convert')->rasterize(svg('width="24" height="24"')))->toBeNull();
});

// --- rsvg-convert itself ---

describe('with rsvg-convert', function (): void {
    beforeEach(function (): void {
        $configured = config('proxy.svg.binary');
        $binary = is_executable($configured) ? $configured : (new ExecutableFinder())->find($configured);

        if ($binary === null) {
            $this->markTestSkipped('rsvg-convert is not installed');
        }

        $this->binary = $binary;
    });

    test('renders at the declared size', function (): void {
        $png = rasterizer($this->binary)->rasterize(svg('width="24" height="32"'));

        expect($png)->toStartWith(PNG_SIGNATURE)
            ->and(array_slice(getimagesizefromstring($png), 0, 2))->toBe([24, 32]);
    });

    test('scales a huge document to the limit, keeping its proportions', function (): void {
        $png = rasterizer($this->binary, maxDimension: 200)->rasterize(svg('width="30000" height="15000"'));

        expect(array_slice(getimagesizefromstring($png), 0, 2))->toBe([200, 100]);
    });

    test('renders physical units at 96 dpi', function (): void {
        $png = rasterizer($this->binary)->rasterize(svg('width="10cm" height="5cm"'));

        expect(array_slice(getimagesizefromstring($png), 0, 2))->toBe([378, 189]);
    });

    test('a size librsvg reads elsewhere than in the attributes cannot enlarge the image', function (string $document): void {
        $png = rasterizer($this->binary)->rasterize($document);

        expect(array_slice(getimagesizefromstring($png), 0, 2))->toBe([24, 24]);
    })->with([
        'style attribute' => [svg('width="24" height="24" style="width:3000px;height:3000px"')],
        'style rule' => [svg('width="24" height="24"', '<style>svg{width:3000px;height:3000px}</style><rect width="24" height="24"/>')],
        'length librsvg rejects' => [svg('width="24 px" height="24 px" viewBox="0 0 3000 3000"')],
    ]);

    test('keeps transparency', function (): void {
        $png = rasterizer($this->binary)->rasterize(svg('width="4" height="4"', ''));
        $image = imagecreatefromstring($png);

        expect(imagecolorsforindex($image, imagecolorat($image, 1, 1))['alpha'])->toBe(127);
    });

    test('refuses a document that is not svg', function (): void {
        expect(rasterizer($this->binary)->rasterize('<html><body>no</body></html>'))->toBeNull();
    });

    test('does not read a local file the document points at', function (): void {
        $directory = storage_path('framework/testing/svg-' . uniqid());
        mkdir($directory, 0o755, true);
        $file = $directory . '/red.png';

        $red = imagecreatetruecolor(4, 4);
        imagefill($red, 0, 0, imagecolorallocate($red, 255, 0, 0));
        imagepng($red, $file);

        try {
            $png = rasterizer($this->binary)->rasterize(svg(
                'width="4" height="4"',
                '<image width="4" height="4" href="file://' . $file . '"/>',
            ));
        } finally {
            removeDirectory($directory);
        }

        $image = imagecreatefromstring($png);

        expect(imagecolorsforindex($image, imagecolorat($image, 1, 1))['alpha'])->toBe(127);
    });
});
