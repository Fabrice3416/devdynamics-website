<?php
/**
 * Adresse courte a partir d'un titre : minuscules, sans accent, tirets.
 * Partagee par les projets et le blog, pour qu'ils ecrivent leurs adresses
 * de la meme facon.
 */

function text_slug($text, $max = 100) {
    $text = strtr((string) $text, [
        'à'=>'a','â'=>'a','ä'=>'a','ç'=>'c','é'=>'e','è'=>'e','ê'=>'e','ë'=>'e','î'=>'i','ï'=>'i',
        'ô'=>'o','ò'=>'o','ö'=>'o','ù'=>'u','û'=>'u','ü'=>'u','ÿ'=>'y','œ'=>'oe','æ'=>'ae',
        'À'=>'a','Â'=>'a','Ç'=>'c','É'=>'e','È'=>'e','Ê'=>'e','Î'=>'i','Ï'=>'i','Ô'=>'o','Ò'=>'o','Ù'=>'u','Û'=>'u',
        'Œ'=>'oe','Æ'=>'ae',
    ]);
    $slug = trim(preg_replace('/[^a-z0-9]+/', '-', strtolower($text)), '-');
    return trim(substr($slug, 0, $max), '-');
}
