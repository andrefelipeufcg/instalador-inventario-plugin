<?php

declare(strict_types=1);

$tag = $argv[1] ?? '';
$repository = $argv[2] ?? '';
if (!preg_match('/\Av[0-9]+\.[0-9]+\.[0-9]+(?:-[0-9A-Za-z]+(?:[.-][0-9A-Za-z]+)*)?\z/', $tag) || $repository === '') {
    throw new RuntimeException('Expected a release tag vX.Y.Z or vX.Y.Z-suffix and its GitHub repository.');
}

$root = dirname(__DIR__, 2);
require $root . '/setup.php';
$version = substr($tag, 1);
if (PLUGIN_INSTALADORINVENTARIOPLUGIN_VERSION !== $version) {
    throw new RuntimeException('Release tag does not match the plugin version in setup.php.');
}

$manifest = new DOMDocument();
if (!$manifest->load($root . '/plugin.xml', LIBXML_NONET)) {
    throw new RuntimeException('Unable to load plugin.xml.');
}
$xpath = new DOMXPath($manifest);
$key = 'instaladorinventarioplugin';
$entry = "/root/versions/version[num='$version']";
$compatibility = '>=' . PLUGIN_INSTALADORINVENTARIOPLUGIN_MIN_GLPI_VERSION . ' <=' . PLUGIN_INSTALADORINVENTARIOPLUGIN_MAX_GLPI_VERSION;
$download = "https://github.com/$repository/releases/download/$tag/glpi-$key-$tag.zip";
if ($xpath->evaluate('string(/root/key)') !== $key
    || $xpath->evaluate("count($entry)") !== 1.0
    || $xpath->evaluate("string($entry/compatibility)") !== $compatibility
    || $xpath->evaluate("string($entry/download_url)") !== $download
) {
    throw new RuntimeException('The release entry in plugin.xml must match the package and GLPI requirements.');
}