<?php

declare(strict_types=1);

namespace Semitexa\Orm\Tests\Support;

use Semitexa\Orm\Adapter\DatabaseAdapterInterface;

/**
 * What a MySQL server says utf8mb4_unicode_ci makes of every character of the Basic Multilingual
 * Plane, and the text of resources/utf8mb4_unicode_ci.txt made from it. To write the file again:
 * see the_file_is_what_the_server_says() in UnicodeCiMysqlTest.
 */
final class UnicodeCiFile
{
    private const HEAD = <<<'TXT'
        # How MySQL's utf8mb4_unicode_ci (Unicode Collation Algorithm 4.0.0) reads a character, asked of a
        # MySQL server by tests/Support/UnicodeCiFile.php. Characters of one line are one letter to it, and
        # the lines are in its order. A line is `<weight> <characters>`; a character that counts as several
        # letters has several weights; `<weight>..<weight> <character>..<character>` is a run of them, each
        # one more than the one before; `-` is a run it does not see at all. A character that is not here
        # has the weight the algorithm computes from its number (UnicodeCi::computed()).

        TXT;

    /** @return array<int, string> the character's number => its weights in hexadecimal, '' for none */
    public static function weights(DatabaseAdapterInterface $mysql): array
    {
        $weights = [];
        foreach (array_chunk([...range(0, 0xD7FF), ...range(0xE000, 0xFFFF)], 512) as $numbers) {
            $asked = $params = [];
            foreach ($numbers as $number) {
                $asked[] = "HEX(WEIGHT_STRING(CONVERT(:c{$number} USING utf8mb4) COLLATE utf8mb4_unicode_ci)) AS w{$number}";
                $params["c{$number}"] = mb_chr($number, 'UTF-8');
            }
            $row = $mysql->execute('SELECT ' . implode(', ', $asked), $params)->rows[0] ?? [];
            foreach ($numbers as $number) {
                $weight = $row["w{$number}"] ?? null;
                $weights[$number] = is_string($weight) ? $weight : throw new \RuntimeException(sprintf('no weight for U+%04X', $number));
            }
        }

        return $weights;
    }

    /**
     * @param array<int, string>    $weights  of weights()
     * @param \Closure(int): string $computed the weights a character has when the file does not name it
     */
    public static function text(array $weights, \Closure $computed): string
    {
        $letters = $ignored = [];
        foreach ($weights as $number => $weight) {
            if ($weight === '') {
                $ignored[] = $number;
            } elseif ($weight !== $computed($number)) {
                $letters[$weight][] = $number;
            }
        }
        ksort($letters, SORT_STRING);

        $lines = [];
        for ($i = 0; $i < count($ignored); $i = $end + 1) {
            for ($end = $i; ($ignored[$end + 1] ?? null) === $ignored[$end] + 1; $end++);
            $lines[] = '- ' . self::character($ignored[$i]) . '..' . self::character($ignored[$end]);
        }
        $keys = array_map(strval(...), array_keys($letters));
        for ($i = 0; $i < count($keys); $i = $end + 1) {
            for ($end = $i; self::follows($letters, $keys, $end); $end++);
            if ($end - $i >= 2) {
                $lines[] = sprintf('%s..%s %s..%s', $keys[$i], $keys[$end], self::character($letters[$keys[$i]][0]), self::character($letters[$keys[$end]][0]));
                continue;
            }
            $end = $i;
            $lines[] = $keys[$i] . ' ' . implode('', array_map(self::character(...), $letters[$keys[$i]]));
        }

        return self::HEAD . implode("\n", $lines) . "\n";
    }

    /**
     * @param array<string, list<int>> $letters
     * @param list<string>             $keys
     */
    private static function follows(array $letters, array $keys, int $i): bool
    {
        $next = $keys[$i + 1] ?? '';

        return strlen($keys[$i]) === 4 && strlen($next) === 4 && hexdec($next) === hexdec($keys[$i]) + 1
            && count($letters[$keys[$i]]) === 1 && $letters[$next] === [$letters[$keys[$i]][0] + 1];
    }

    /** As it is written when it can be seen and does not turn the line around, else by its number. */
    private static function character(int $number): string
    {
        $character = mb_chr($number, 'UTF-8');

        return preg_match('/^(?![\\\\\p{Hebrew}\p{Arabic}\p{Syriac}\p{Thaana}\p{Nko}])[\p{L}\p{N}\p{P}\p{S}]$/u', $character) === 1
            ? $character
            : sprintf('\u{%X}', $number);
    }
}
