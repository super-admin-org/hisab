<?php

namespace OpenHisab\Support;

use RuntimeException;

/**
 * Loads the spec's SQL files and binds their `:name` parameters.
 *
 * Comments are stripped on load. The files use named parameters, sometimes more than once. PDO with real prepared statements
 * rejects repeated names, so they are rewritten to positional `?` here. `::type` casts are left alone.
 */
final class Sql
{
    /** @var array<string, string> */
    private array $cache = [];

    public function __construct(private string $specPath) {}

    public function report(string $name): string
    {
        return $this->cache[$name] ??= $this->read($this->specPath.'/reports/'.$name.'.sql');
    }

    /**
     * @param  array<string, mixed>  $params
     * @return array{0: string, 1: list<mixed>}
     */
    public static function bind(string $sql, array $params): array
    {
        $bindings = [];
        $sql = preg_replace_callback('/(?<![:\w]):([a-z_][a-z0-9_]*)/i', function (array $m) use ($params, &$bindings) {
            if (! array_key_exists($m[1], $params)) {
                throw new RuntimeException("SQL parameter :{$m[1]} has no value.");
            }
            $bindings[] = $params[$m[1]];

            return '?';
        }, $sql);

        return [$sql, $bindings];
    }

    public function path(string $relative): string
    {
        return $this->specPath.'/'.$relative;
    }

    private function read(string $file): string
    {
        if (! is_file($file)) {
            throw new RuntimeException("Spec file not found: {$file}");
        }

        // Comments go first: a `:name` in a comment must not become a placeholder.
        return preg_replace('/--[^\n]*/', '', file_get_contents($file));
    }
}
