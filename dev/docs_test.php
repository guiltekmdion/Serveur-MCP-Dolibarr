<?php

/** Contrôle hors ligne des guides réellement distribués, avant création du ZIP. */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
$root = isset($argv[1]) ? realpath($argv[1]) : false;
$version = $argv[2] ?? '';
if (!$root || !is_dir($root) || !preg_match('/^\d+\.\d+\.\d+$/D', $version)) {
    fwrite(STDERR, "Usage : php dev/docs_test.php dossier/mcpserver version\n");
    exit(1);
}

$errors = [];
$files = [];
$anchors = [];
foreach (array_merge(glob($root.'/*.md'), glob($root.'/docs/*.md')) as $file) {
    // Ignorer les exemples de code. Les guides emploient des liens Markdown en ligne.
    $text = preg_replace('/^```[^\n]*\n.*?^```[ \t]*\r?$/ms', '', file_get_contents($file));
    if ($file === $root.'/README.md' || $file === $root.'/docs/DEMARRAGE.md') {
        preg_match_all('/module_mcpserver-\d+\.\d+\.\d+\.zip/', $text, $archives);
        $expected = "module_mcpserver-$version.zip";
        if (array_unique($archives[0]) !== [$expected]) {
            $errors[] = substr($file, strlen($root) + 1).' — archive attendue '.$expected;
        }
    }
    $files[$file] = preg_replace('/`[^`\n]*`/', '', $text);
    preg_match_all('/^#{1,6} +(.+)$/m', $text, $titles);
    foreach ($titles[1] as $title) {
        $slug = preg_replace('/[^\pL\pN _-]/u', '', trim($title));
        $slug = function_exists('mb_strtolower') ? mb_strtolower($slug, 'UTF-8') : strtolower($slug);
        $anchors[$file][str_replace(' ', '-', $slug)] = true;
    }
    preg_match_all('/<a\s+(?:id|name)="([^"]+)"/i', $text, $ids);
    foreach ($ids[1] as $id) {
        $anchors[$file][$id] = true;
    }
}
foreach (['README.md' => '# Serveur MCP pour Dolibarr · ', 'docs/CATALOGUE.md' => '# Catalogue MCP '] as $path => $prefix) {
    if (strtok($files[$root.'/'.$path] ?? '', "\r\n") !== $prefix.$version) {
        $errors[] = "$path — titre absent ou différent de $prefix$version";
    }
}
foreach ($files as $file => $text) {
    preg_match_all('/\]\(<?([^\s)>]+)>?(?:\s+"[^"]*")?\)/u', $text, $links);
    foreach ($links[1] as $link) {
        if (preg_match('~^(?:[a-z][a-z0-9+.-]*:|//)~i', $link)) {
            continue;
        }
        [$path, $fragment] = array_pad(explode('#', $link, 2), 2, '');
        $path = rawurldecode(explode('?', $path, 2)[0]);
        $target = $path === '' ? $file : realpath(dirname($file).'/'.$path);
        if (!$target || !str_starts_with($target, $root.'/') || !is_file($target)
            || ($fragment !== '' && str_ends_with($target, '.md') && !isset($anchors[$target][rawurldecode($fragment)]))) {
            $errors[] = substr($file, strlen($root) + 1).' — cible absente du module : '.$link;
        }
    }
}
if ($errors) {
    fwrite(STDERR, implode("\n", $errors)."\n");
    exit(1);
}
echo count($files)." guides vérifiés pour le serveur MCP $version.\n";
