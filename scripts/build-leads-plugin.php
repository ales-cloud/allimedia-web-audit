<?php

declare(strict_types=1);

// Offline sestavení pouze zdrojů nového pluginu; tajemství a vývojové nástroje nejsou součástí ZIP.
$source = '/plugin';
if (!preg_match('/Version: ([0-9]+\.[0-9]+\.[0-9]+)/', file_get_contents($source.'/allimedia-leads.php'), $version)) {
    throw new RuntimeException('Chybí platná verze pluginu.');
}
$target = '/builds/allimedia-leads-v'.$version[1].'.zip';
if (file_exists($target)) {
    throw new RuntimeException('Distribuční ZIP již existuje; nesmí se automaticky přepsat.');
}
$files = ['allimedia-leads.php', 'uninstall.php', 'README.md', 'readme.txt', 'CHANGELOG.md'];
foreach (['includes', 'templates', 'assets', 'languages', 'docs'] as $directory) {
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($source.'/'.$directory, FilesystemIterator::SKIP_DOTS)) as $file) {
        if (!$file->isFile() || $file->isLink()) {
            throw new RuntimeException('Nepovolená položka balíčku.');
        }
        $files[] = substr($file->getPathname(), strlen($source) + 1);
    }
}
sort($files);
$zip = new ZipArchive();
if ($zip->open($target, ZipArchive::CREATE | ZipArchive::EXCL) !== true) {
    throw new RuntimeException('Archiv se nepodařilo vytvořit.');
}
foreach ($files as $file) {
    $data = file_get_contents($source.'/'.$file);
    if (str_ends_with($file, '.php') && !str_starts_with($data, '<?php')) {
        throw new RuntimeException('PHP soubor musí začínat bez BOM.');
    }
    $name = 'allimedia-leads/'.$file;
    if (str_contains($name, '\\') || !$zip->addFromString($name, $data)) {
        throw new RuntimeException('Neplatná cesta nebo zápis ZIP.');
    }
    $zip->setMtimeName($name, 315532800);
    $zip->setExternalAttributesName($name, ZipArchive::OPSYS_UNIX, 0100644 << 16);
}
$zip->close();
$check = new ZipArchive();
if ($check->open($target) !== true || $check->numFiles !== count($files)) {
    throw new RuntimeException('Ověření ZIP selhalo.');
}
foreach ($files as $file) {
    if ($check->getFromName('allimedia-leads/'.$file) !== file_get_contents($source.'/'.$file)) {
        throw new RuntimeException('Obsah ZIP se liší od zdrojového souboru.');
    }
}
$check->close();
echo count($files).' ověřených souborů, SHA256 '.hash_file('sha256', $target).PHP_EOL;
