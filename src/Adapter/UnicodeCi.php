<?php

declare(strict_types=1);

namespace Semitexa\Orm\Adapter;

use Semitexa\Core\Attribute\WorkerState;

/**
 * Text as MySQL's utf8mb4_unicode_ci reads it, the collation orm:sync gives every table there:
 * `Музей` and `музей` are one word, `ґ` is `г`, `ї` comes after `і`. SQLite folds the case of A-Z
 * alone and orders by bytes; {@see SqliteText} gives it these answers.
 *
 * The letters are a file made from MySQL's own answers, not ext-intl: ICU orders by a later version
 * of the algorithm, by a language, and by the version installed.
 *
 * @phpstan-type Search array{shortest: int, start: ?string, middle: list<string>, end: ?string, endLength: int}
 */
final class UnicodeCi
{
    private const FILE = __DIR__ . '/../../resources/utf8mb4_unicode_ci.txt';

    /** More than MySQL looks at: the first 1024 bytes of the weights (max_sort_length), 512 letters. */
    private const SORTED_BYTES = 4096;

    private const KEPT_PATTERNS = 64;

    /** Characters of a pattern: a regular expression has room for 64 KB. SQLite's own LIKE stops at 50,000 bytes. */
    private const LONGEST_PATTERN = 10_000;

    /** Characters of a regular expression that names no class. */
    private const WRITTEN_OUT = 8_000;

    /** @var array<string, string> character => its weights, as written() writes them */
    #[WorkerState('The letters of the collation, read once from a file of the package: they never change and say nothing of a request.')]
    private static array $weights = [];

    /** @var list<array{int, int, ?int}> runs of characters by number: the first, the last, the weight of the first; null: none has one */
    #[WorkerState('The rest of the same file.')]
    private static array $runs = [];

    /** @var array<string, string> weights => all the characters that have them, as a class of a regular expression */
    #[WorkerState('Made from the same file, one for each letter some pattern had: as many as the file has weights at most.')]
    private static array $classes = [];

    /** @var array<string, Search> LIKE pattern => what is looked for, piece by piece */
    #[WorkerState('Regular expressions made from LIKE patterns, a pure function of the pattern, KEPT_PATTERNS at most; matched against, never listed.')]
    private static array $searches = [];

    /**
     * What the text is sorted by: two texts are in the order of their keys, byte by byte, and equal
     * keys are equal texts to the collation. Valid UTF-8, since SQLite keeps it as text.
     */
    public static function key(string $text): string
    {
        self::load();
        $weights = self::$weights;
        $key = '';
        foreach (mb_str_split(self::valid(self::beginning($text)), 1, 'UTF-8') as $character) {
            $key .= $weights[$character] ?? self::weightInARun(mb_ord($character, 'UTF-8'));
        }

        // Spaces at the end do not count, and a shorter text goes on in spaces (PAD SPACE): `a` and a
        // tab sorts before `a`. Not so when a space stands before that tab: `a`, a space and a tab is
        // left behind `a`, and a space and a tab behind the empty text.
        $space = $weights[' '];
        while (str_ends_with($key, $space)) {
            $key = substr($key, 0, -strlen($space));
        }

        return $key . $space;
    }

    /**
     * Whether $text LIKE $pattern, one character against one character, as MySQL does: `г` finds `ґ`,
     * but `ss` does not find `ß`, which `=` takes for the same.
     *
     * What stands between two `%` is looked for once, from the left, and never again: the leftmost
     * place leaves the most text for the rest. The end is looked at from the end. So a long text
     * costs its length, whatever the pattern.
     */
    public static function like(string $pattern, string $text, string $escape = ''): bool
    {
        $id = strlen($escape) . $escape . $pattern;
        if (!isset(self::$searches[$id]) && count(self::$searches) >= self::KEPT_PATTERNS) {
            self::$searches = [];
        }
        $search = self::$searches[$id] ??= self::search(self::valid($pattern), $escape);
        if (strlen($text) < $search['shortest']) {
            return false;
        }
        if ($search['shortest'] > self::LONGEST_PATTERN) {
            throw new \InvalidArgumentException(sprintf('A pattern of LIKE has %d characters at most on SQLite, this one has %d.', self::LONGEST_PATTERN, $search['shortest']));
        }
        $text = self::valid($text);
        $at = 0;
        if ($search['start'] !== null) {
            if (!self::matches($search['start'], $text, $at)) {
                return false;
            }
        }
        foreach ($search['middle'] as $piece) {
            if (!self::matches($piece, $text, $at)) {
                return false;
            }
        }
        if ($search['end'] === null) {
            return true;
        }
        $end = strlen($text);
        for ($i = 0; $i < $search['endLength'] && $end > $at; $i++) {
            do {
                $end--;
            } while ((ord($text[$end]) & 0xC0) === 0x80);
        }

        return self::matches($search['end'], $text, $end);
    }

    /** @param int $at where to look from, in bytes; moved behind what was found */
    private static function matches(string $expression, string $text, int &$at): bool
    {
        $found = preg_match($expression, $text, $match, PREG_OFFSET_CAPTURE, $at);
        if ($found === false) {
            throw new \RuntimeException('LIKE: ' . preg_last_error_msg());
        }
        if ($found === 0) {
            return false;
        }
        $at = $match[0][1] + strlen($match[0][0]);

        return true;
    }

    /** What of a text is sorted by, without a character cut in two. By hand: the polyfill of mbstring has no mb_strcut(). */
    private static function beginning(string $text): string
    {
        $end = self::SORTED_BYTES;
        if (strlen($text) <= $end) {
            return $text;
        }
        // A byte 10xxxxxx goes on with a character, which is four of them at most.
        while ($end > self::SORTED_BYTES - 3 && (ord($text[$end]) & 0xC0) === 0x80) {
            $end--;
        }

        return substr($text, 0, $end);
    }

    /** $text with each piece that is no UTF-8 as the character that stands for one, U+FFFD. */
    private static function valid(string $text): string
    {
        if (mb_check_encoding($text, 'UTF-8')) {
            return $text;
        }
        $substitute = mb_substitute_character();
        mb_substitute_character(0xFFFD);
        try {
            return mb_scrub($text, 'UTF-8');
        } finally {
            mb_substitute_character($substitute);
        }
    }

    /** The weights, in hexadecimal, that the algorithm computes for a character that has none of its own. */
    public static function computed(int $number): string
    {
        if ($number > 0xFFFF) {
            return 'FFFD';
        }
        $base = match (true) {
            $number >= 0x4E00 && $number <= 0x9FFF => 0xFB40,
            $number >= 0x3400 && $number <= 0x4DBF => 0xFB80,
            default => 0xFBC0,
        };

        return sprintf('%04X%04X', $base + ($number >> 15), ($number & 0x7FFF) | 0x8000);
    }

    /** @return Search */
    private static function search(string $pattern, string $escape): array
    {
        self::load();
        $pieces = [[]];
        $at = 0;
        $characters = mb_str_split($pattern, 1, 'UTF-8');
        for ($i = 0, $count = count($characters); $i < $count; $i++) {
            $character = $characters[$i];
            $isEscaped = $character === $escape;
            if ($character === '%' && !$isEscaped) {
                $pieces[++$at] = [];
                continue;
            }
            if ($isEscaped && $i + 1 < $count) {
                $character = $characters[++$i];
            }
            $pieces[$at][] = $character === '_' && !$isEscaped ? '.' : self::oneOf($character);
        }
        $shortest = array_sum(array_map(count(...), $pieces));
        if ($shortest > self::LONGEST_PATTERN) {
            return ['shortest' => $shortest, 'start' => null, 'middle' => [], 'end' => null, 'endLength' => 0];
        }
        if ($at === 0) {
            return ['shortest' => $shortest, 'start' => self::expression('\A', $pieces[0], '\z'), 'middle' => [], 'end' => null, 'endLength' => 0];
        }

        return [
            'shortest' => $shortest,
            'start' => $pieces[0] === [] ? null : self::expression('\A', $pieces[0]),
            'middle' => array_map(static fn (array $piece): string => self::expression('', $piece), array_values(array_filter(array_slice($pieces, 1, -1)))),
            'end' => $pieces[$at] === [] ? null : self::expression('\G', $pieces[$at], '\z'),
            'endLength' => count($pieces[$at]),
        ];
    }

    /**
     * The classes in a row. In a long one each is written once and named by its number after that,
     * which is five times slower and takes little room: some letters have forty others.
     *
     * @param list<string> $classes
     */
    private static function expression(string $before, array $classes, string $after = ''): string
    {
        $piece = implode('', $classes);
        if (strlen($piece) <= self::WRITTEN_OUT) {
            return "~{$before}{$piece}{$after}~su";
        }
        $numbers = [];
        $piece = '';
        foreach ($classes as $class) {
            $piece .= $class[0] === '[' ? '(?' . ($numbers[$class] ??= count($numbers) + 1) . ')' : $class;
        }
        $defined = implode('', array_map(static fn (string $class): string => "({$class})", array_keys($numbers)));
        $expression = "~(?(DEFINE){$defined}){$before}{$piece}{$after}~su";
        if (@preg_match($expression, '') === false) {
            throw new \InvalidArgumentException('A pattern of LIKE has too many different letters for SQLite: ' . count($numbers) . '.');
        }

        return $expression;
    }

    /**
     * The character and all that are the same letter, as a class of a regular expression. One with a
     * computed weight is the same as itself alone, though `=` has other characters of that weight.
     */
    private static function oneOf(string $character): string
    {
        $weight = self::$weights[$character] ?? null;
        if ($weight === null) {
            $number = mb_ord($character, 'UTF-8');

            return self::weightInARun($number) === '' ? self::$classes[''] ??= self::ignored() : sprintf('\x{%X}', $number);
        }

        return self::$classes[$weight] ??= '[' . implode('', array_map(
            static fn (int|string $letter): string => sprintf('\x{%X}', mb_ord((string) $letter, 'UTF-8')),
            array_keys(self::$weights, $weight, true),
        )) . ']';
    }

    /** The class of the characters the collation does not see: a control character, an accent on its own. */
    private static function ignored(): string
    {
        $class = '';
        foreach (self::$runs as [$first, $last, $weight]) {
            $class .= $weight === null ? sprintf('\x{%X}-\x{%X}', $first, $last) : '';
        }

        return "[{$class}]";
    }

    private static function weightInARun(int $number): string
    {
        $low = 0;
        $high = count(self::$runs) - 1;
        while ($low <= $high) {
            $middle = intdiv($low + $high, 2);
            [$first, $last, $weight] = self::$runs[$middle];
            if ($number >= $first && $number <= $last) {
                return $weight === null ? '' : self::written(sprintf('%04X', $weight + $number - $first));
            }
            $number < $first ? $high = $middle - 1 : $low = $middle + 1;
        }

        return self::written(self::computed($number));
    }

    /** Reads the file, once in a process: some 5 ms and 0.7 MB. */
    public static function load(): void
    {
        if (self::$weights !== []) {
            return;
        }
        $lines = file(self::FILE, FILE_IGNORE_NEW_LINES);
        if ($lines === false) {
            throw new \RuntimeException('Cannot read ' . self::FILE);
        }

        $weights = $runs = [];
        foreach ($lines as $line) {
            if ($line === '' || $line[0] === '#') {
                continue;
            }
            [$weight, $characters] = explode(' ', $line, 2);
            if (str_contains($characters, '\\')) {
                $characters = (string) preg_replace_callback('/\\\\u\{([0-9A-F]+)\}/', static fn (array $number): string => mb_chr((int) hexdec($number[1]), 'UTF-8'), $characters);
            }
            $letters = mb_str_split($characters, 1, 'UTF-8');
            if ($weight === '-' || str_contains($weight, '..')) {
                $runs[] = [mb_ord($letters[0], 'UTF-8'), mb_ord($letters[count($letters) - 1], 'UTF-8'), $weight === '-' ? null : (int) hexdec(substr($weight, 0, 4))];
                continue;
            }
            $written = self::written($weight);
            foreach ($letters as $letter) {
                $weights[$letter] = $written;
            }
        }
        sort($runs);
        self::$runs = $runs;
        self::$weights = $weights;
    }

    /**
     * Weights as characters: the order of their bytes is the order of the weights. The numbers from
     * D800 on are moved up by 800, over the surrogates, which are no characters.
     */
    private static function written(string $weights): string
    {
        $written = '';
        foreach (str_split($weights, 4) as $weight) {
            $number = (int) hexdec($weight);
            $written .= mb_chr($number < 0xD800 ? $number : $number + 0x800, 'UTF-8');
        }

        return $written;
    }
}
