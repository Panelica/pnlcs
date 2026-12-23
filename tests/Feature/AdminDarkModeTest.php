<?php

/*
 * Admin dark mode is a stylesheet plus three attributes, and all four can
 * break silently.
 *
 * The theme only arrives on the first paint if every admin entry view renders
 * data-theme itself and loads the sheet; the server can only read the cookie
 * while it is excepted from encryption; and the sheet may only ever reach the
 * admin area, because it shares the app.css bundle with the client area. None
 * of that shows up as an error - it shows up as a light page, or as the client
 * area changing colour. These assertions read the files, so they hold without
 * a browser.
 */

/** The views that open their own <html> and so must carry the theme. */
const ADMIN_ENTRY_VIEWS = [
    'admin/layouts/app.blade.php',
    'admin/auth/login.blade.php',
    'admin/auth/two-factor.blade.php',
];

test('every admin entry view renders the theme server-side and loads the sheet', function () {
    foreach (ADMIN_ENTRY_VIEWS as $view) {
        $source = (string) file_get_contents(resource_path('views/'.$view));

        expect($source)->toContain('data-app="admin"')
            ->and($source)->toContain("request()->cookie('pnlcs_admin_theme') === 'dark' ? 'dark' : 'light'")
            ->and($source)->toContain('resources/css/admin-dark.css');
    }
});

test('the admin theme cookie is excepted from encryption', function () {
    // The toggle writes the cookie from JavaScript, raw. Encrypted, the server
    // cannot read it, so every page is born light and flashes dark once the
    // head script runs.
    $bootstrap = (string) file_get_contents(base_path('bootstrap/app.php'));

    expect($bootstrap)->toMatch('/encryptCookies\(except: \[[^\]]*\'pnlcs_admin_theme\'/');
});

test('the dark sheet cannot reach the client area', function () {
    // app.css and admin-dark.css are separate @vite entries but one bundle
    // graph; only the admin views set data-app="admin". Every selector must be
    // scoped to it, or the client area inherits the admin dark mode.
    $css = (string) preg_replace('#/\*.*?\*/#s', '', (string) file_get_contents(resource_path('css/admin-dark.css')));

    $unscoped = [];
    foreach (explode('}', $css) as $block) {
        if (! str_contains($block, '{')) {
            continue;
        }
        foreach (explode(',', strstr($block, '{', true)) as $selector) {
            $selector = trim($selector);
            if ($selector !== '' && ! str_starts_with($selector, 'html[data-app="admin"]')) {
                $unscoped[] = $selector;
            }
        }
    }

    expect($unscoped)->toBe([], "Scope these to html[data-app=\"admin\"]:\n".implode("\n", $unscoped));
});

test('the auth-page rules outrank the inline styles they are there to replace', function () {
    // The login and two-factor pages are standalone and style themselves
    // inline. Every property the admin-auth-* rules set is also set in the
    // element's style attribute, so without !important the inline value wins
    // and the rules do nothing - which left the two-factor error banner at
    // 1.74:1 on its light background.
    $css = (string) file_get_contents(resource_path('css/admin-dark.css'));

    $authRules = (string) strstr((string) strstr($css, '.admin-auth-card'), 'INLINE-STYLE SWEEP', true);

    // A declaration with no "!important" between its colon and semicolon.
    expect($authRules)->toContain('.admin-auth-error')
        ->and($authRules)->not->toMatch('/:[^;!{}]+;/');
});

test('the navy chrome keeps its own link colour in dark mode', function () {
    // The content link colour is specific enough to beat app.css's nav, footer
    // and .btn-info colours, none of which are !important. Unrestored, the
    // navbar links drop from white on navy to 3.16:1.
    $css = (string) file_get_contents(resource_path('css/admin-dark.css'));

    foreach (['.navigation a', '.footerbar a', '.btn-info'] as $selector) {
        expect($css)->toContain('html[data-app="admin"][data-theme="dark"] '.$selector);
    }
});
