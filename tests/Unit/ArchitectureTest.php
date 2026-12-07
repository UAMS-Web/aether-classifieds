<?php

declare(strict_types=1);

use UAMSWeb\Aether\Classifieds\Support\ClassifiedExpiry;

/**
 * The add-on ships no debugging, process-ending or environment-reading call, makes
 * no network call or raw file read or write, and does not reach into the host site's `App` namespace.
 *
 * The function rules are `arch()` rules, paired with a control that runs the same
 * matcher against a call the add-on does make, so a rule whose target matches
 * nothing cannot pass silently. The check is static: a call reached by dynamic
 * dispatch is not seen.
 *
 * The `App` rule is a token scan rather than `arch()`: the arch plugin resolves a
 * namespace to the directories Composer's autoloader maps for it, and this add-on
 * maps nothing to `App\`, so `->not->toUse('App')` passes even when `src/` names
 * `\App\Models\User` (UAMS-Web/aether-classifieds#60).
 *
 * @command  vendor/bin/pest tests/Unit/ArchitectureTest.php
 */
arch('the add-on ships no debugging, process-ending or environment-reading call')
    ->expect('UAMSWeb\Aether\Classifieds')
    ->not->toUse([
        'dd',
        'dump',
        'var_dump',
        'print_r',
        'var_export',
        'ray',
        'die',
        'exit',
        'eval',
        'env',
    ]);

arch('the add-on makes no network call and no raw file read or write')
    ->expect('UAMSWeb\Aether\Classifieds')
    ->not->toUse([
        'GuzzleHttp',
        'curl_init',
        'curl_exec',
        'fsockopen',
        'stream_socket_client',
        'stream_context_create',
        'get_headers',
        'file_get_contents',
        'file_put_contents',
        'fopen',
    ]);

// Control for the two expectations above: the matcher sees a plain function call where the add-on makes one
arch('the function check sees a function call where one is made')
    ->expect(ClassifiedExpiry::class)
    ->toUse('preg_match');

if (! function_exists('appNamespaceReferences')) {
    /**
     * The names in PHP source that point into the `App` namespace.
     *
     * @param  string  $code  PHP source.
     * @return list<string> Each qualified name that starts with `App\`, as written.
     */
    function appNamespaceReferences(string $code): array
    {
        $found = [];

        $tokens = PhpToken::tokenize($code);

        foreach ($tokens as $index => $token) {
            // A group use (`use App\{X, Y}`) names its prefix as `App` followed by a separator
            if ($token->is(T_STRING) && $token->text === 'App' && ($tokens[$index + 1] ?? null)?->is(T_NS_SEPARATOR) === true) {
                $found[] = 'App\\';

                continue;
            }

            // Qualified (`App\X`, in a `use` or a relative name) and fully qualified (`\App\X`) names
            if (! $token->is([T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED])) {
                continue;
            }

            if (str_starts_with(ltrim($token->text, '\\'), 'App\\')) {
                $found[] = $token->text;
            }
        }

        return $found;
    }
}

it("names nothing in the host site's App namespace", function (): void {
    // Read every PHP file the add-on ships
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(__DIR__.'/../../src', FilesystemIterator::SKIP_DOTS));

    $scanned = 0;
    $found = [];
    foreach ($files as $file) {
        if (! $file instanceof SplFileInfo || $file->getExtension() !== 'php') {
            continue;
        }

        $scanned++;
        foreach (appNamespaceReferences((string) file_get_contents($file->getPathname())) as $name) {
            $found[] = $file->getFilename().': '.$name;
        }
    }

    // Expect the scan to have read the source, and found no App reference in it
    expect($scanned)->toBeGreaterThan(0)
        ->and($found)->toBe([]);
});

// Control for the scan above: it finds each form an App reference takes, and not a name that only contains App
it('finds an App reference in each form it takes', function (): void {
    $code = <<<'PHP'
        <?php
        use App\Models\User;
        use Illuminate\Foundation\Application;
        use UAMSWeb\Aether\App\Thing;
        $a = new \App\Models\Post();
        $b = \App\Support\Helper::class;
        use App\{Mail\Notice, Jobs\Run};
        PHP;

    expect(appNamespaceReferences($code))->toBe(['App\Models\User', '\App\Models\Post', '\App\Support\Helper', 'App\\']);
});
