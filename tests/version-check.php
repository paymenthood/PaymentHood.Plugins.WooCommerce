<?php
// Plain-PHP checks that the plugin has one version, and that every file it serves carries it. No WordPress needed:
//   php tests/version-check.php
// Exits 1 when an expectation fails.
//
// A shop, its CDN and its visitors' browsers keep a stylesheet, a script or an image for as long as its address stays
// the same; the version in the address (?ver=) is what makes them take the new file with a release. So the version is
// written once, as PAYMENTHOOD_VERSION, next to the header WordPress reads, and a release raises it everywhere below.

// A check for the command line, and nothing a web server should answer with. (The plugin's zip leaves tests/ out.)
if (PHP_SAPI !== 'cli') {
    http_response_code(404);

    exit;
}

$root     = dirname(__DIR__);
$failures = 0;

function check(string $name, bool $condition): void
{
    global $failures;

    if (!$condition) {
        $failures++;
        echo "FAIL  $name\n";

        return;
    }

    echo "ok    $name\n";
}

function section(string $title): void
{
    echo "\n$title\n";
}

function first_match(string $pattern, string $text): ?string
{
    return preg_match($pattern, $text, $match) === 1 ? $match[1] : null;
}

$plugin    = file_get_contents("$root/paymenthood.php");
$readme    = file_get_contents("$root/readme.txt");
$changelog = file_get_contents("$root/changelog.txt");
$guide     = file_get_contents("$root/README.md");
$template  = file_get_contents("$root/languages/paymenthood.pot");

section('One version');

$version = first_match('/^ \* Version:\s*(\S+)\s*$/m', $plugin);
check('the plugin header names a version', $version !== null && preg_match('/^\d+\.\d+\.\d+$/', $version) === 1);

$places = array(
    'PAYMENTHOOD_VERSION'                     => first_match("/define\\('PAYMENTHOOD_VERSION', '([^']+)'\\);/", $plugin),
    'readme.txt\'s Stable tag'                => first_match('/^Stable tag:\s*(\S+)\s*$/m', $readme),
    'readme.txt\'s latest changelog entry'    => first_match('/== Changelog ==\s+= (\S+) =/', $readme),
    'readme.txt\'s latest upgrade notice'     => first_match('/== Upgrade Notice ==\s+= (\S+) =/', $readme),
    'changelog.txt\'s latest entry'           => first_match('/^\d{4}-\d{2}-\d{2} - version (\S+)\s*$/m', $changelog),
    'README.md\'s table'                      => first_match('/^\| Version \| (\S+) \|/m', $guide),
    'the .pot\'s Project-Id-Version'          => first_match('/^"Project-Id-Version: PaymentHood (\S+)\\\\n"$/m', $template),
);

foreach ($places as $place => $found) {
    check("$place is the header's version ($version)", $found === $version);
}

section('Every file the plugin serves carries the version');

// The plugin's PHP, as the zip ships it: tests/ stays out of the zip.
$sources = array();
$files   = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));

foreach ($files as $file) {
    $path = str_replace('\\', '/', substr($file->getPathname(), strlen($root) + 1));

    if ($file->getExtension() === 'php' && !preg_match('#^(tests|vendor|node_modules)/#', $path)) {
        $sources[$path] = file_get_contents($file->getPathname());
    }
}

check('the plugin\'s PHP files are found', isset($sources['paymenthood.php']) && count($sources) > 3);

// Each wp_enqueue_* or wp_register_* call, from its name to the parenthesis that closes it.
$calls = array();

foreach ($sources as $path => $source) {
    if (!preg_match_all('/\bwp_(?:enqueue|register)_(?:style|script)\s*\(/', $source, $starts, PREG_OFFSET_CAPTURE)) {
        continue;
    }

    foreach ($starts[0] as [$name, $offset]) {
        $depth = 0;

        for ($i = $offset + strlen($name) - 1, $n = strlen($source); $i < $n; $i++) {
            $depth += $source[$i] === '(' ? 1 : ($source[$i] === ')' ? -1 : 0);

            if ($depth === 0) {
                break;
            }
        }

        $line    = substr_count(substr($source, 0, $offset), "\n") + 1;
        $calls[] = array(
            'path' => $path,
            'from' => $offset,
            'to'   => $i,
            'at'   => "$path:$line",
            'text' => substr($source, $offset, $i - $offset + 1),
        );
    }
}

check('the stylesheets and scripts are found', count($calls) >= 4);

foreach ($calls as $call) {
    // WordPress's own handles, which take no address of the plugin's and no version
    if (preg_match("/^wp_enqueue_script\\(\\s*'[a-z-]+'\\s*\\)$/", $call['text'])) {
        continue;
    }

    check("{$call['at']} gives PAYMENTHOOD_VERSION as the version", str_contains($call['text'], 'PAYMENTHOOD_VERSION')
        && preg_match("/['\"]\\d+(?:\\.\\d+)+['\"]/", $call['text']) !== 1);
}

// paymenthood_asset_url(), from its name to its closing brace: the one place an address gets the version by hand
$helper = null;

if (preg_match('/function paymenthood_asset_url\(.*?\n\}/s', $sources['paymenthood.php'], $match, PREG_OFFSET_CAPTURE)) {
    $helper = array('from' => $match[0][1], 'to' => $match[0][1] + strlen($match[0][0]));
}

check('paymenthood_asset_url() is found', $helper !== null);

foreach ($sources as $path => $source) {
    // An address of one of the plugin's files comes from plugins_url(), which has no version: so plugins_url() is
    // called only in an enqueue, which gives the version, or in paymenthood_asset_url(), which adds it.
    preg_match_all('/\bplugins_url\s*\(/', $source, $uses, PREG_OFFSET_CAPTURE);

    foreach ($uses[0] as [, $offset]) {
        $versioned = $path === 'paymenthood.php' && $helper !== null
            && $offset > $helper['from'] && $offset < $helper['to'];

        foreach ($calls as $call) {
            $versioned = $versioned || ($call['path'] === $path && $offset > $call['from'] && $offset < $call['to']);
        }

        $line = substr_count(substr($source, 0, $offset), "\n") + 1;
        check("$path:$line makes an address of the plugin's with the version (an enqueue or paymenthood_asset_url())",
            $versioned);
    }

    check("$path writes no version into an address by hand", preg_match('/[?&]v(?:er)?=\d/', $source) !== 1);
}

echo "\n" . ($failures === 0 ? 'All checks passed.' : "$failures check(s) FAILED.") . "\n";

exit($failures === 0 ? 0 : 1);
