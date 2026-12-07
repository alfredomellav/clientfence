<?php

declare(strict_types=1);

/*
 * Despliegue de Enhance: lo que la versión oficial trae y una copia desde Git no.
 *  1. Version::VERSION = Version::FOSSBILLING (lo mismo que hace el Dockerfile al armar la versión);
 *     con el valor de marcador 0.0.1, ClientFence se cree una versión de prueba.
 *  2. library/ClientFence/release-files.json: el SHA-256 de cada archivo, como tools/build-release.sh,
 *     para que Salud del sistema compruebe todos los archivos. Deja fuera lo que el sitio escribe
 *     mientras funciona (data/, public/uploads/, ajustes de los temas, config.php) y los accesos directos.
 *
 * Uso: php tools/enhance-release-files.php src
 */
$tree = rtrim($argv[1] ?? '', '/');
if ($tree === '' || !is_dir($tree . '/library/ClientFence')) {
    fwrite(STDERR, "Uso: php tools/enhance-release-files.php src\n");
    exit(1);
}

$versionFile = $tree . '/library/ClientFence/Version.php';
$code = (string) file_get_contents($versionFile);
if (preg_match("/public const string FOSSBILLING = '([^']+)';/", $code, $m) !== 1) {
    fwrite(STDERR, "No encontré Version::FOSSBILLING\n");
    exit(1);
}
$code = preg_replace("/public const string VERSION = '[^']+';/", "public const string VERSION = '" . $m[1] . "';", $code, 1, $count);
if ($code === null || $count !== 1) {
    fwrite(STDERR, "No pude poner Version::VERSION\n");
    exit(1);
}
file_put_contents($versionFile, $code);
if (preg_match("/public const string CLIENTFENCE = '([^']+)';/", $code, $v) !== 1) {
    fwrite(STDERR, "No encontré Version::CLIENTFENCE\n");
    exit(1);
}

$listed = 'library/ClientFence/release-files.json';
$hashes = [];
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($tree, FilesystemIterator::SKIP_DOTS));
foreach ($it as $file) {
    $rel = substr($file->getPathname(), strlen($tree) + 1);
    if ($file->isLink() || !$file->isFile() || $rel === $listed || $rel === 'config.php'
        || preg_match('#^(?:data/|public/uploads/|themes/[^/]+/config/settings_data\.json$)#', $rel) === 1
        || (str_starts_with($rel, 'library/ClientFence/GeoIP/Databases/') && str_ends_with($rel, '.mmdb'))) {
        continue;
    }
    $hashes[$rel] = hash_file('sha256', $file->getPathname());
}
ksort($hashes, SORT_STRING);
file_put_contents($tree . '/' . $listed, json_encode(['version' => $v[1], 'files' => $hashes], JSON_UNESCAPED_SLASHES));
echo 'Versión ' . $v[1] . ' (base ' . $m[1] . '): ' . count($hashes) . " archivos en la lista.\n";
