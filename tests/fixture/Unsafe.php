<?php

/**
 * A file of functions included once, behind a static property, while the
 * app boots. A thread boots its app once, in both modes, so PHP declares
 * the functions once.
 */
final class OctaneTestUnsafe
{
    private static bool $loaded = false;

    public static function load(): void
    {
        if (!self::$loaded) {
            self::$loaded = true;
            require __DIR__ . '/unsafe_functions.php';
        }
    }
}
