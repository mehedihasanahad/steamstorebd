<?php

/**
 * Pest helper functions share one global namespace.
 *
 * A helper declared in one test file is visible to every other, so two files
 * that happen to pick the same name make the whole suite die with a fatal
 * "Cannot redeclare" -- and neither file fails when run on its own, which is
 * exactly how the clash gets committed. This test is the thing that notices,
 * and it names both files so the fix is obvious.
 */

use Illuminate\Support\Collection;

it('declares each test helper exactly once across the suite', function () {
    $declarations = new Collection;

    $files = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator(base_path('tests'), FilesystemIterator::SKIP_DOTS),
    );

    foreach ($files as $file) {
        if ($file->getExtension() !== 'php') {
            continue;
        }

        preg_match_all(
            '/^\s*function\s+([a-zA-Z_][a-zA-Z0-9_]*)\s*\(/m',
            (string) file_get_contents($file->getPathname()),
            $matches,
        );

        foreach ($matches[1] as $name) {
            $declarations->push([
                'name' => $name,
                'file' => str_replace(base_path() . DIRECTORY_SEPARATOR, '', $file->getPathname()),
            ]);
        }
    }

    $clashes = $declarations
        ->groupBy('name')
        ->filter(fn (Collection $group) => $group->pluck('file')->unique()->count() > 1)
        ->map(fn (Collection $group) => $group->pluck('file')->unique()->values()->implode(' and '));

    expect($clashes->all())->toBe([], $clashes->map(
        fn (string $files, string $name) => "{$name}() is declared in {$files}",
    )->implode('; '));
});
