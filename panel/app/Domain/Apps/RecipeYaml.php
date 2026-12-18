<?php

declare(strict_types=1);

namespace App\Domain\Apps;

use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;

/**
 * recipe.yaml text from administrators, packages and archives. Anchors and
 * aliases let a few hundred bytes stand for an exponentially large value,
 * which json_encode and the schema validator would then expand: the parsed
 * value is walked once, with a node budget and a depth limit, before it is
 * used anywhere.
 */
final class RecipeYaml
{
    /** A recipe is a few hundred nodes; this leaves room for long input lists. */
    public const int MAX_NODES = 20000;

    public const int MAX_DEPTH = 32;

    /** Total expanded string bytes across all keys and scalar values (4x MAX_DEFINITION_BYTES). */
    public const int MAX_EXPANDED_BYTES = 262144;

    /**
     * @throws ParseException
     */
    public static function parse(string $text): mixed
    {
        $value = Yaml::parse($text);
        $budget = self::MAX_NODES;
        $bytes = self::MAX_EXPANDED_BYTES;
        self::walk($value, $budget, $bytes, 0);

        return $value;
    }

    /**
     * @throws ParseException
     */
    public static function parseFile(string $path): mixed
    {
        $text = @file_get_contents($path);

        if ($text === false) {
            throw new ParseException("Unable to read {$path}.");
        }

        return self::parse($text);
    }

    /**
     * @throws ParseException
     */
    private static function walk(mixed $value, int &$budget, int &$bytes, int $depth): void
    {
        if (--$budget < 0) {
            throw new ParseException('It has more than '.self::MAX_NODES.' values (anchors and aliases count each time they are used).');
        }

        if ($depth > self::MAX_DEPTH) {
            throw new ParseException('It is nested more than '.self::MAX_DEPTH.' levels deep.');
        }

        if (is_string($value)) {
            $bytes -= strlen($value);
            if ($bytes < 0) {
                throw new ParseException('It expands to more than '.self::MAX_EXPANDED_BYTES.' bytes.');
            }

            return;
        }

        if (is_array($value)) {
            foreach ($value as $key => $item) {
                if (is_string($key)) {
                    $bytes -= strlen($key);
                    if ($bytes < 0) {
                        throw new ParseException('It expands to more than '.self::MAX_EXPANDED_BYTES.' bytes.');
                    }
                }

                self::walk($item, $budget, $bytes, $depth + 1);
            }
        }
    }
}
