<?php

declare(strict_types=1);

namespace Semitexa\Orm\Application\Service;

use Semitexa\Orm\Query\OwnerScope;

/**
 * Every call of acrossOwners() or OwnerScope::across() in the given source trees: each is a read or
 * write that sees every account's rows, so each is a line someone reviews.
 * A declaration of the method is not a call; a string or a comment that
 * names it is not code.
 *
 * @api
 */
final class OwnerScopeEscapes
{
    /**
     * The ORM's own files that pass a repository's scope on to its query:
     * plumbing, not an escape. Named one by one, never the whole package, so a
     * new call anywhere else in the ORM is still listed.
     */
    private const PLUMBING = ['src/Repository/DomainRepository.php'];

    /** @param string|null $ormRoot the semitexa/orm package root; tests point it at a copy */
    public function __construct(private readonly ?string $ormRoot = null)
    {
    }

    /** The semitexa/orm package root the plumbing paths are read against. */
    private function packageRoot(): string
    {
        $root = $this->ormRoot ?? dirname(__DIR__, 3);

        return realpath($root) ?: $root;
    }

    /**
     * @param list<string> $directories
     * @return list<array{file: string, line: int}> sorted by file, then line
     */
    public function find(array $directories): array
    {
        $found = [];
        $seen = [];
        $orm = $this->packageRoot();
        $plumbing = [];
        foreach (self::PLUMBING as $file) {
            $plumbing[$orm . '/' . $file] = true;
        }
        foreach ($directories as $directory) {
            $real = realpath($directory);
            // vendor/semitexa/* is often a link to packages/*: one tree, read once.
            if ($real === false || isset($seen[$real])) {
                continue;
            }
            $seen[$real] = true;
            $directory = $real;
            $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS));
            foreach ($files as $file) {
                if (!$file instanceof \SplFileInfo || $file->getExtension() !== 'php') {
                    continue;
                }
                // A tree inside another one given (or linked into it) is read once.
                $path = $file->getRealPath() ?: $file->getPathname();
                if (isset($seen[$path]) || isset($plumbing[$path])) {
                    continue;
                }
                $seen[$path] = true;
                $source = @file_get_contents($file->getPathname());
                // An audit that cannot read a file must not report it clean.
                if ($source === false) {
                    throw new \RuntimeException(sprintf('orm:owner-escapes cannot read %s.', $file->getPathname()));
                }
                if (stripos($source, 'acrossOwners') === false && stripos($source, 'OwnerScope') === false) {
                    continue;
                }
                foreach (self::callLines($source) as $line) {
                    $found[] = ['file' => $path, 'line' => $line];
                }
            }
        }
        usort($found, static fn (array $a, array $b): int => [$a['file'], $a['line']] <=> [$b['file'], $b['line']]);

        return $found;
    }

    /** @return list<int> */
    private static function callLines(string $source): array
    {
        $tokens = token_get_all($source);
        $significant = array_values(array_filter(
            $tokens,
            static fn (mixed $t): bool => !is_array($t) || !in_array($t[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true),
        ));
        // Every import (`use A\B as C;`, `use A, B;`, grouped `use A\{B, C as D};`),
        // short name => full name: what proves a `X::across(` is another class.
        $imports = [];
        $count = count($significant);
        foreach ($significant as $i => $token) {
            if (!is_array($token) || $token[0] !== T_USE) {
                continue;
            }
            $prefix = '';
            $j = $i + 1;
            $first = $significant[$j] ?? null;
            if (is_array($first) && in_array($first[0], [T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED, T_STRING], true)
                && is_array($significant[$j + 1] ?? null) && $significant[$j + 1][0] === T_NS_SEPARATOR && ($significant[$j + 2] ?? null) === '{') {
                $prefix = ltrim($first[1], '\\') . '\\';
                $j += 3;
            }
            // One import, or each entry of the group up to `}`.
            for (; $j < $count; $j++) {
                $name = $significant[$j];
                // `use A\{function f, B}`: the function or const entry imports no class.
                if (is_array($name) && ($name[0] === T_FUNCTION || $name[0] === T_CONST) && $prefix !== '') {
                    $name = $significant[++$j] ?? null;
                    $j = ($significant[$j + 1] ?? null) === ',' ? $j + 1 : $j;
                    continue;
                }
                if (!is_array($name) || !in_array($name[0], [T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED, T_STRING], true)) {
                    break;
                }
                $full = $prefix . ltrim($name[1], '\\');
                $as = $significant[$j + 1] ?? null;
                $alias = $significant[$j + 2] ?? null;
                $aliased = is_array($as) && $as[0] === T_AS && is_array($alias) && $alias[0] === T_STRING;
                $short = $aliased ? $alias[1] : substr(strrchr('\\' . $full, '\\') ?: '', 1);
                $imports[strtolower($short)] = $full;
                $j += $aliased ? 2 : 0;
                // `use A, B as C;` and `use A\{B, C};` go on after a comma.
                if (($significant[$j + 1] ?? null) !== ',') {
                    break;
                }
                $j++;
            }
        }
        $lines = [];
        foreach ($significant as $i => $token) {
            if (!is_array($token) || $token[0] !== T_STRING || ($significant[$i + 1] ?? null) !== '(') {
                continue;
            }
            $before = $significant[$i - 1] ?? null;
            if (!is_array($before)) {
                continue;
            }
            // $repository->acrossOwners(...), or OwnerScope::across(...) handed to a query.
            $method = strcasecmp($token[1], 'acrossOwners') === 0
                && in_array($before[0], [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON], true);
            $class = $significant[$i - 2] ?? null;
            $scope = strcasecmp($token[1], 'across') === 0
                && $before[0] === T_DOUBLE_COLON
                && is_array($class)
                && self::namesOwnerScope($class, $imports);
            if ($method || $scope) {
                $lines[] = $token[2];
            }
        }

        return $lines;
    }

    /**
     * Whether a `X::across(` call may be OwnerScope's. It is left out only when
     * X provably names another class: fully qualified as something else, or
     * resolved through an import of this file to something else. Every other
     * shape (an unimported name, a relative or unusual name, several
     * namespaces in one file) is listed: one line too many is the safe side
     * of an audit, one missed escape is not.
     *
     * @param array{int, string, int} $class
     * @param array<string, string> $imports short name (lower case) => full name
     */
    private static function namesOwnerScope(array $class, array $imports): bool
    {
        $name = ltrim($class[1], '\\');
        $full = match ($class[0]) {
            T_NAME_FULLY_QUALIFIED => $name,
            T_STRING => $imports[strtolower($name)] ?? null,
            T_NAME_QUALIFIED => isset($imports[strtolower(strstr($name, '\\', true) ?: $name)])
                ? $imports[strtolower(strstr($name, '\\', true) ?: $name)] . strstr($name, '\\')
                : null,
            default => null,
        };

        return $full === null || strcasecmp($full, OwnerScope::class) === 0;
    }
}
