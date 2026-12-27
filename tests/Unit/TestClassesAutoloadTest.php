<?php

/*
 * Composer finds a class of the tests by its file name. A helper class declared
 * inside a test file is skipped, with a warning on every install, and exists
 * only once that test file has been loaded. Helpers belong in tests/Support,
 * one class per file.
 */

it('declares no class in a test file that Composer would skip', function () {
    $misplaced = [];
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(base_path('tests'), FilesystemIterator::SKIP_DOTS));
    foreach ($files as $file) {
        if ($file->getExtension() !== 'php') {
            continue;
        }
        $path = str_replace('\\', '/', substr($file->getPathname(), strlen(base_path('tests')) + 1));
        $expected = 'Tests\\'.str_replace('/', '\\', substr($path, 0, -4));
        $tokens = array_values(array_filter(PhpToken::tokenize(file_get_contents($file->getPathname())), fn (PhpToken $token) => ! $token->isIgnorable()));
        $namespace = '';
        $classes = [];
        foreach ($tokens as $i => $token) {
            if ($token->is(T_NAMESPACE)) {
                $namespace = $tokens[$i + 1]->text.'\\';
            }
            // An anonymous class and Foo::class have no name after the keyword.
            if ($token->is([T_CLASS, T_INTERFACE, T_TRAIT, T_ENUM]) && $tokens[$i + 1]->is(T_STRING)) {
                $classes[] = $namespace.$tokens[$i + 1]->text;
            }
        }
        // Composer's own rule: the file is skipped when none of its classes has its name.
        if ($classes !== [] && ! in_array($expected, $classes, true)) {
            $misplaced[] = implode(', ', $classes).' in tests/'.$path;
        }
    }

    expect($misplaced)->toBe([]);
});
