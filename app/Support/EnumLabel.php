<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Container\Container;
use Illuminate\Support\Arr;

/**
 * The display label of an enum case, in the current locale (lang/{en,hi}/enums.php).
 *
 * An enum is plain PHP and may be asked for its label where no application is
 * booted — a test that extends `PHPUnit\Framework\TestCase` directly, say. There
 * the English file is read as it stands, so the label is the same English text
 * the translator would have returned.
 */
final class EnumLabel
{
    /** @var array<string, mixed>|null */
    private static ?array $english = null;

    public static function get(string $key): string
    {
        if (Container::getInstance()->bound('translator')) {
            return (string) __('enums.'.$key);
        }

        self::$english ??= require dirname(__DIR__, 2).'/lang/en/enums.php';

        $label = Arr::get(self::$english, $key);

        return is_string($label) ? $label : 'enums.'.$key;
    }

    /**
     * The canonical English label, for text that is stored — a timeline entry, a
     * signed statement, an exception logged — so that what is recorded does not
     * depend on the language the officer happened to be using (CGPSC correction
     * list, item 3, 2026-12-06). The stored text is shown as it was stored, in
     * English: nothing translates it back on screen (safety audit, 2026-12-06).
     */
    public static function english(\UnitEnum $enum): string
    {
        if (! method_exists($enum, 'label')) {
            return $enum instanceof \BackedEnum ? (string) $enum->value : $enum->name;
        }

        if (! Container::getInstance()->bound('translator')) {
            return (string) $enum->label();
        }

        $translator = Container::getInstance()->make('translator');
        $locale = $translator->getLocale();

        if ($locale === 'en') {
            return (string) $enum->label();
        }

        try {
            $translator->setLocale('en');

            return (string) $enum->label();
        } finally {
            $translator->setLocale($locale);
        }
    }
}
