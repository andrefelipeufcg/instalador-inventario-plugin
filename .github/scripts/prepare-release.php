<?php

declare(strict_types=1);

$tag = $argv[1] ?? '';
$repository = $argv[2] ?? '';
$root = $argv[3] ?? '';
if (!preg_match('/\Av[0-9]+\.[0-9]+\.[0-9]+(?:-[0-9A-Za-z]+(?:[.-][0-9A-Za-z]+)*)?\z/', $tag)
    || !preg_match('/\A[A-Za-z0-9_-]+\/[A-Za-z0-9_.-]+\z/', $repository)
    || !is_dir($root)
) {
    throw new RuntimeException('Expected a release tag vX.Y.Z or vX.Y.Z-suffix, its GitHub repository and a package directory.');
}

$setupPath = $root . '/setup.php';
require $setupPath;
$version = substr($tag, 1);
$setup = file_get_contents($setupPath);
if ($setup === false) {
    throw new RuntimeException('Unable to read setup.php.');
}
$setup = preg_replace(
    "/^define\('PLUGIN_INSTALADORINVENTARIOPLUGIN_VERSION', '[^'\r\n]+'\);(?=\r?$)/m",
    "define('PLUGIN_INSTALADORINVENTARIOPLUGIN_VERSION', '$version');",
    $setup,
    -1,
    $count
);
if ($setup === null || $count !== 1) {
    throw new RuntimeException('Expected exactly one plugin version declaration in setup.php.');
}

$manifestPath = $root . '/plugin.xml';
$manifest = new DOMDocument();
$manifest->preserveWhiteSpace = false;
$manifest->formatOutput = true;
if (!$manifest->load($manifestPath, LIBXML_NONET)) {
    throw new RuntimeException('Unable to load plugin.xml.');
}
$xpath = new DOMXPath($manifest);
$key = 'instaladorinventarioplugin';
$versions = $xpath->query('/root/versions');
if ($xpath->evaluate('string(/root/key)') !== $key || $versions->length !== 1) {
    throw new RuntimeException('Invalid plugin key or versions section in plugin.xml.');
}
$versions = $versions->item(0);
$compatibility = '>=' . PLUGIN_INSTALADORINVENTARIOPLUGIN_MIN_GLPI_VERSION . ' <=' . PLUGIN_INSTALADORINVENTARIOPLUGIN_MAX_GLPI_VERSION;
$download = "https://github.com/$repository/releases/download/$tag/glpi-$key-$tag.zip";
foreach ($xpath->query("version[num='$version']", $versions) as $previous) {
    $versions->removeChild($previous);
}
$entry = $manifest->createElement('version');
foreach (['num' => $version, 'compatibility' => $compatibility, 'download_url' => $download] as $name => $value) {
    $field = $manifest->createElement($name);
    $field->appendChild($manifest->createTextNode($value));
    $entry->appendChild($field);
}
$versions->insertBefore($entry, $versions->firstChild);
if (file_put_contents($setupPath, $setup) === false || $manifest->save($manifestPath) === false) {
    throw new RuntimeException('Unable to write release metadata.');
}