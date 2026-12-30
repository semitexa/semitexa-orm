<?php

declare(strict_types=1);

namespace Semitexa\Orm\Tests\Integration\Dialect;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Orm\Adapter\DatabaseAdapterInterface;
use Semitexa\Orm\Adapter\UnicodeCi;
use Semitexa\Orm\OrmManager;
use Semitexa\Orm\Tests\Support\RequiresDatabase;
use Semitexa\Orm\Tests\Support\UnicodeCiFile;

/**
 * What SQLite is given for LIKE and ORDER BY is what a MySQL server answers for
 * utf8mb4_unicode_ci: every character of the plane that letters are in, and texts made of the
 * hard ones (tk-orm-sqlite-cyrillic).
 */
final class UnicodeCiMysqlTest extends TestCase
{
    use RequiresDatabase;

    private const LETTERS = [
        'а', 'А', 'г', 'Г', 'ґ', 'Ґ', 'е', 'ё', 'є', 'Є', 'и', 'й', 'Й', 'і', 'І', 'ї', 'Ї', 'ь', 'a', 'A', 'é', 'É', 'z', 'ß', 's', 'œ',
        'o', '1', '2', ' ', ' ', "\u{A0}", "\u{301}", "\u{306}", '’', "'", '-', '–', '!', '\\', '.', '🎉', '😀', '漢', '日', "\u{2F47}", '한',
        "\u{5D0}", '№', 'n', "\u{200B}", "\0", '~', '(', '[', ']', '^', '$', '*', '/', '#', 'ﬁ', 'f',
    ];

    private OrmManager $orm;
    private DatabaseAdapterInterface $db;

    protected function setUp(): void
    {
        $this->orm = self::mysqlOrm('the server is what the letters are compared with');
        $this->db = $this->orm->getAdapter();
    }

    protected function tearDown(): void
    {
        if (isset($this->orm)) {
            $this->orm->shutdown();
        }
    }

    /** To write the file again, put $says into it: it is asked of the server here. */
    #[Test]
    public function the_file_is_what_the_server_says(): void
    {
        $weights = UnicodeCiFile::weights($this->db);
        $says = UnicodeCiFile::text($weights, UnicodeCi::computed(...));
        $file = (string) file_get_contents(__DIR__ . '/../../../resources/utf8mb4_unicode_ci.txt');
        self::assertSame([], array_slice(array_diff(explode("\n", $says), explode("\n", $file)), 0, 5), 'lines the file has not');
        self::assertTrue($says === $file, 'the same lines, but not the same file');

        $wrong = [];
        $space = UnicodeCi::key('');
        foreach ($weights as $number => $weight) {
            $key = '';
            foreach ($weight === '' ? [] : str_split($weight, 4) as $one) {
                $at = (int) hexdec($one);
                $key .= mb_chr($at < 0xD800 ? $at : $at + 0x800, 'UTF-8');
            }
            if (UnicodeCi::key(mb_chr($number, 'UTF-8')) !== ($key === $space ? '' : $key) . $space) {
                $wrong[] = sprintf('U+%04X', $number);
            }
        }
        self::assertSame([], array_slice($wrong, 0, 10), 'characters that are read otherwise');
    }

    #[Test]
    public function like_finds_what_the_server_finds(): void
    {
        mt_srand(20261230);
        foreach (['!' => " ESCAPE '!'", '_' => " ESCAPE '_'", '%' => " ESCAPE '%'", '\\' => ''] as $escape => $clause) {
            $pairs = [];
            for ($i = 0; $i < 2000; $i++) {
                $text = $this->text(7);
                $pairs[] = [$text, $this->pattern($text, $escape)];
            }
            $answers = $this->answers('CONVERT(? USING utf8mb4) COLLATE utf8mb4_unicode_ci LIKE CONVERT(? USING utf8mb4)' . $clause, $pairs);
            $wrong = [];
            foreach ($pairs as $i => [$text, $pattern]) {
                if (UnicodeCi::like($pattern, $text, $escape) !== ($answers[$i] === 1)) {
                    $wrong[] = json_encode([$text, $pattern], JSON_UNESCAPED_UNICODE);
                }
            }
            self::assertSame([], array_slice($wrong, 0, 5), "with {$escape} to escape");
            self::assertGreaterThan(200, array_sum($answers), 'and enough of them match');
        }
    }

    #[Test]
    public function two_texts_stand_in_the_order_the_server_has_them_in(): void
    {
        mt_srand(20261230);
        $pairs = [['🎉', '😀'], ['🎉', "\u{FFFD}"], ['漢', '한'], ['a🎉b', 'a😀c'], ['日', "\u{2F47}"], ['ß', 'ss'], ['№', 'no'], ["а\t", 'а'], ['Їжак', 'їжак  ']];
        for ($i = 0; $i < 6000; $i++) {
            $text = $this->text(6);
            $pairs[] = [$text, mt_rand(0, 3) > 0 ? $this->text(6) : $text . $this->text(1)];
        }
        $answers = $this->answers('STRCMP(CONVERT(? USING utf8mb4) COLLATE utf8mb4_unicode_ci, CONVERT(? USING utf8mb4) COLLATE utf8mb4_unicode_ci)', $pairs);
        $wrong = [];
        foreach ($pairs as $i => [$one, $other]) {
            if ((strcmp(UnicodeCi::key($one), UnicodeCi::key($other)) <=> 0) !== $answers[$i]) {
                $wrong[] = json_encode([$one, $other, $answers[$i]], JSON_UNESCAPED_UNICODE);
            }
        }
        self::assertSame([], array_slice($wrong, 0, 5));
        self::assertGreaterThan(50, count(array_keys($answers, 0, true)), 'and enough of them are equal');
    }

    /** Few letters in most of them, so that two texts are alike often enough. */
    private function text(int $most): string
    {
        $from = mt_rand(0, 2) > 0 ? ['а', 'А', 'ґ', 'г', 'Г', "\u{301}", ' ', 'е', 'ё'] : self::LETTERS;
        $text = '';
        for ($i = mt_rand(0, $most); $i > 0; $i--) {
            $text .= $from[mt_rand(0, count($from) - 1)];
        }

        return $text;
    }

    /** The text with a wildcard, another letter or an escape here and there. */
    private function pattern(string $text, string $escape): string
    {
        $pattern = '';
        foreach (mb_str_split($text, 1, 'UTF-8') as $letter) {
            $pattern .= match (mt_rand(0, 9)) {
                0, 1 => '%',
                2, 3 => '_',
                4 => self::LETTERS[mt_rand(0, count(self::LETTERS) - 1)],
                5 => $escape . $letter,
                default => $letter,
            };
        }

        return $pattern . ['', '', '%', $escape][mt_rand(0, 3)];
    }

    /**
     * @param list<array{string, string}> $pairs
     * @return list<int>
     */
    private function answers(string $expression, array $pairs): array
    {
        $answers = [];
        foreach (array_chunk($pairs, 200) as $chunk) {
            $names = $params = [];
            foreach ($chunk as $i => [$one, $other]) {
                [$before, $between, $after] = explode('?', $expression);
                $names[] = "{$before}:a{$i}{$between}:b{$i}{$after} AS r{$i}";
                $params["a{$i}"] = $one;
                $params["b{$i}"] = $other;
            }
            $row = $this->db->execute('SELECT ' . implode(', ', $names), $params)->rows[0] ?? [];
            foreach (array_keys($chunk) as $i) {
                $answers[] = is_numeric($row["r{$i}"] ?? null) ? (int) $row["r{$i}"] : self::fail("no answer {$i}");
            }
        }

        return $answers;
    }
}
