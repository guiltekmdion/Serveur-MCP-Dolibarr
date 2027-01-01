<?php
/** Profil de recette exhaustive. Ne jamais utiliser sur une instance réelle. */
if (PHP_SAPI !== 'cli' || getenv('MCPSERVER_DEMO') !== '1') {
    exit(1);
}
preg_match_all('/^\| `([a-z0-9_]+)` \|/m', file_get_contents(__DIR__.'/../docs/CATALOGUE.md'), $matches);
if (count($matches[1]) !== 198) {
    throw new RuntimeException('Catalogue de démonstration incomplet.');
}
echo 'custom:'.implode(',', $matches[1]);
