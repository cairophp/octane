<?php

declare(strict_types=1);

namespace Cairo\Octane;

/**
 * The static properties that Octane's sandbox sets for each request, which
 * the leak detector must not report in isolated mode.
 */
final class AppStatics
{
    /** @var array<class-string, list<string>> */
    public const PROPERTIES = [
        \Illuminate\Container\Container::class => ['instance'],
        \Illuminate\Support\Facades\Facade::class => ['app', 'resolvedInstance'],
        \Illuminate\Database\Eloquent\Model::class => ['resolver', 'dispatcher', 'booted', 'booting', 'bootedCallbacks', 'traitInitializers', 'globalScopes'],
        \Illuminate\Pagination\AbstractPaginator::class => ['currentPathResolver', 'currentPageResolver', 'queryStringResolver', 'viewFactoryResolver'],
        \Illuminate\Pagination\AbstractCursorPaginator::class => ['currentCursorResolver'],
        \Illuminate\Support\Once::class => ['instance'],
        \Illuminate\Support\Number::class => ['locale', 'currency'],
    ];

    /** @return list<string> "Class::$property" of PROPERTIES, as App::detectLeaks() names them */
    public static function names(): array
    {
        $names = [];
        foreach (self::PROPERTIES as $class => $properties) {
            foreach ($properties as $property) {
                $names[] = $class . '::$' . $property;
            }
        }
        return $names;
    }
}
