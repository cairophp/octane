<?php

/**
 * What fiber mode cannot run: a file of functions included once, behind a
 * static property. Each app's world starts with that property as declared,
 * so the second app on a thread includes the file again, and PHP cannot
 * declare its functions twice.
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
