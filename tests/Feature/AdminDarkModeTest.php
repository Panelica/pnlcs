<?php

use App\Models\Admin;
use App\Support\AdminTheme;
use Illuminate\Foundation\Vite;
use Illuminate\Foundation\ViteException;
use Illuminate\Support\Facades\Vite as ViteFacade;
use Illuminate\Support\HtmlString;

/*
 * Admin dark mode is a stylesheet, an attribute and a cookie, and each can
 * break silently.
 *
 * The theme only arrives on the first paint if every admin entry view renders
 * data-theme itself and loads the sheet; the server can only read the cookie
 * while it is excepted from encryption; the sheet may only ever reach the
 * admin area; and a staff view can always bring in a colour the sheet has never
 * heard of. None of that shows up as an error - it shows up as a light page, or
 * as dark text on a dark one.
 */

/** The views that open their own <html> and so must carry the theme. */
const ADMIN_ENTRY_VIEWS = [
    'admin/layouts/app.blade.php',
    'admin/auth/login.blade.php',
    'admin/auth/two-factor.blade.php',
];

/** Tests run without built assets: say whether the build knows the dark sheet. */
function darkSheetBuilt(bool $built): void
{
    ViteFacade::swap(new class($built) extends Vite
    {
        public function __construct(private bool $built) {}

        public function __invoke($entrypoints, $buildDirectory = null)
        {
            return new HtmlString('');
        }

        public function asset($asset, $buildDirectory = null)
        {
            return $this->built ? '/build/assets/admin-dark-test.css' : throw new ViteException('Unable to locate file in Vite manifest.');
        }
    });
}

/** What makes a page dark: the attribute on <html> and the sheet in its head. */
function darkMarks(string $html): array
{
    preg_match('/<html[^>]*>/', $html, $root);

    return [
        'theme' => str_contains($root[0], 'data-theme="dark"'),
        'sheet' => (bool) preg_match('/<link[^>]*id="admin-dark-sheet"/', $html),
    ];
}

test('every admin entry view renders the theme server-side and loads the sheet', function () {
    foreach (ADMIN_ENTRY_VIEWS as $view) {
        $source = (string) file_get_contents(resource_path('views/'.$view));

        expect($source)->toContain('data-app="admin"@if(\App\Support\AdminTheme::isDark()) data-theme="dark"@endif')
            ->and($source)->toContain("@include('admin.partials.dark-sheet')");
    }
});

test('the admin area is light until somebody turns the dark theme on', function () {
    darkSheetBuilt(true);

    $page = $this->actingAs(Admin::factory()->create(), 'admin')->get('/admin')->assertOk()->getContent();

    expect(darkMarks($page))->toBe(['theme' => false, 'sheet' => false])
        // A dark operating system decides nothing here.
        ->and($page)->not->toContain('prefers-color-scheme')
        ->and($page)->toMatch('/id="admin-dark-switch"[^>]*aria-checked="false"[^>]*data-sheet="\/build\/assets\/admin-dark-test.css"/')
        ->and($page)->toContain('document.cookie = "'.AdminTheme::COOKIE.'="');
});

test('the cookie the switch writes makes the pages dark, the sign-in page too', function () {
    darkSheetBuilt(true);

    // Written by JavaScript, so it arrives as it is: were it not excepted from
    // encryption the server could not read it and every page would be light.
    $dark = $this->withUnencryptedCookie(AdminTheme::COOKIE, 'dark');

    expect(darkMarks($dark->get('/admin/login')->assertOk()->getContent()))->toBe(['theme' => true, 'sheet' => true]);

    $page = $dark->actingAs(Admin::factory()->create(), 'admin')->get('/admin')->assertOk()->getContent();
    expect(darkMarks($page))->toBe(['theme' => true, 'sheet' => true])
        ->and($page)->toMatch('/id="admin-dark-switch"[^>]*aria-checked="true"/');
});

test('assets built before the dark sheet existed leave the area light and working', function () {
    darkSheetBuilt(false);

    $dark = $this->withUnencryptedCookie(AdminTheme::COOKIE, 'dark');
    expect(darkMarks($dark->get('/admin/login')->assertOk()->getContent()))->toBe(['theme' => false, 'sheet' => false]);

    $page = $dark->actingAs(Admin::factory()->create(), 'admin')->get('/admin')->assertOk()->getContent();
    expect(darkMarks($page))->toBe(['theme' => false, 'sheet' => false])
        ->and($page)->not->toContain('id="admin-dark-switch"');
});

test('the dark sheet cannot reach the client area, nor a light page', function () {
    // Every selector must be scoped, or the client area inherits the admin dark
    // mode the day a page loads both sheets.
    $scope = 'html[data-app="admin"][data-theme="dark"]';
    $css = (string) preg_replace('#/\*.*?\*/#s', '', (string) file_get_contents(resource_path('css/admin-dark.css')));
    // Only the commas between selectors count, not the ones inside :is(...) or
    // a quoted attribute value.
    $css = (string) preg_replace('/"[^"]*"/', '', str_replace([':where('.$scope.')', $scope], 'SCOPED', $css));
    do {
        $css = (string) preg_replace('/\([^()]*\)/', '', $css, -1, $inner);
    } while ($inner > 0);

    $unscoped = [];
    foreach (explode('}', $css) as $block) {
        if (! str_contains($block, '{')) {
            continue;
        }
        foreach (explode(',', (string) strstr($block, '{', true)) as $selector) {
            $selector = trim($selector);
            if ($selector !== '' && ! str_starts_with($selector, 'SCOPED')) {
                $unscoped[] = $selector;
            }
        }
    }

    expect($unscoped)->toBe([], "Scope these to {$scope}:\n".implode("\n", $unscoped));
});

test('the auth-page rules outrank the inline styles they are there to replace', function () {
    // The login and two-factor pages are standalone and style themselves
    // inline. Every property the admin-auth-* rules set is also set in the
    // element's style attribute, so without !important the inline value wins
    // and the rules do nothing - which left the two-factor error banner at
    // 1.74:1 on its light background.
    $css = (string) file_get_contents(resource_path('css/admin-dark.css'));

    $authRules = (string) strstr((string) strstr($css, '.admin-auth-card'), 'COMPONENTS app.css COLOURS DIRECTLY', true);

    // A declaration with no "!important" between its colon and semicolon.
    expect($authRules)->toContain('.admin-auth-error')
        ->and($authRules)->not->toMatch('/:[^;!{}]+;/');
});

test('the navy chrome keeps its own link colour in dark mode', function () {
    // app.css colours the nav, footer and .btn-info links without !important.
    // A content link colour with any weight beats them: the navbar links drop
    // from white on navy to 3.16:1.
    $css = (string) file_get_contents(resource_path('css/admin-dark.css'));

    expect($css)->toContain(':where(html[data-app="admin"][data-theme="dark"]) a { color:')
        ->and($css)->not->toMatch('/^html\[data-app="admin"\]\[data-theme="dark"\] a[ :]/m');
});

test('every inline colour a dark page cannot carry has a counterpart in the sheet', function () {
    $css = (string) file_get_contents(resource_path('css/admin-dark.css'));

    $luminance = function (string $hex): float {
        $hex = ltrim($hex, '#');
        $hex = strlen($hex) === 3 ? preg_replace('/(.)/', '$1$1', $hex) : $hex;
        [$r, $g, $b] = array_map(fn ($part) => ($v = hexdec($part) / 255) <= 0.03928 ? $v / 12.92 : (($v + 0.055) / 1.055) ** 2.4, str_split($hex, 2));

        return 0.2126 * $r + 0.7152 * $g + 0.0722 * $b;
    };
    $surface = $luminance('#26334d');

    $files = collect([resource_path('views/admin'), app_path('Widgets')])
        ->flatMap(fn ($dir) => Illuminate\Support\Facades\File::allFiles($dir));

    $missing = [];
    foreach ($files as $file) {
        // Style blocks are the sheet's "own" section; swatches show true colours.
        $source = (string) preg_replace('#<style.*?</style>#s', '', $file->getContents());
        preg_match_all('/style=\\\\?"([^"]*)"/', $source, $attributes);

        foreach ($attributes[1] as $attribute) {
            preg_match_all('/(?:^|[;\s])(color|background(?:-color)?|border(?:-(?:top|right|bottom|left|color))?)\s*:([^;]*)/', $attribute, $declarations, PREG_SET_ORDER);

            foreach ($declarations as [, $property, $value]) {
                preg_match_all('/#(?:[0-9a-f]{6}|[0-9a-f]{3})\b/i', $value, $colours);

                foreach ($colours[0] as $colour) {
                    $colour = strtolower($colour);
                    $light = $luminance($colour);
                    [$readable, $known] = match (true) {
                        $property === 'color' => [($light + 0.05) / ($surface + 0.05) >= 4.5, '[style*=";color:'.$colour.'"]'],
                        str_starts_with($property, 'background') => [$light < 0.6, '[style*=";'.$property.':'.$colour.'"]'],
                        default => [$light < 0.55, '[style*="solid '.$colour.'"]'],
                    };

                    if (! $readable && ! str_contains($css, $known)) {
                        $missing[] = $property.':'.$colour.' in '.$file->getRelativePathname();
                    }
                }
            }
        }
    }

    expect(array_values(array_unique($missing)))->toBe([], "Give these a dark counterpart in resources/css/admin-dark.css:\n".implode("\n", array_unique($missing)));
});
