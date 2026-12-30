<?php

declare(strict_types=1);

namespace AlbertoArena\Truss\Doctor\Suppression;

use JsonException;
use RuntimeException;
use stdClass;

/**
 * Reads and writes `truss-doctor-ignore.json`, the file a team commits to accept
 * known findings.
 *
 * Reading is strict: a missing file is "no suppressions", but a file that
 * exists and cannot be read as one is an error, never an empty list.
 *
 * Writing is atomic and stable. The file goes to a temporary file in the same
 * directory and is then renamed over the target, so a job killed mid-write
 * never leaves a truncated file. Entries are sorted and the keys have a fixed
 * order, so writing an unchanged set produces the same bytes and no diff.
 */
final class SuppressionFile
{
    public static function read(string $path): ?SuppressionSet
    {
        if (! is_file($path)) {
            return null;
        }

        $contents = @file_get_contents($path);

        if ($contents === false) {
            throw InvalidSuppressionFile::at($path, 'the file could not be read.');
        }

        try {
            $decoded = json_decode($contents, false, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw InvalidSuppressionFile::at($path, $e->getMessage().'.');
        }

        // Decoded as objects first: as an array, `{}` and `[]` look the same.
        if (! $decoded instanceof stdClass) {
            throw InvalidSuppressionFile::at($path, 'expected a JSON object.');
        }

        $data = json_decode($contents, true, 512, JSON_THROW_ON_ERROR);

        if (! isset($data['suppressions']) || ! is_array($data['suppressions']) || ! array_is_list($data['suppressions'])) {
            throw InvalidSuppressionFile::at($path, 'expected a "suppressions" list.');
        }

        return new SuppressionSet(...array_map(
            fn (mixed $entry, int $index): Suppression => self::entry($path, $entry, $index),
            $data['suppressions'],
            array_keys($data['suppressions']),
        ));
    }

    public static function write(string $path, SuppressionSet $set, string $version): void
    {
        $data = [
            'truss_version' => $version,
            'suppressions' => array_map(self::encode(...), $set->sorted()->entries()),
        ];

        $json = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)."\n";

        $directory = dirname($path);
        $temporary = @tempnam($directory, basename($path).'.');

        if ($temporary === false || dirname($temporary) !== realpath($directory)) {
            if (is_string($temporary)) {
                @unlink($temporary);
            }

            throw new RuntimeException("Could not write the doctor suppression file [{$path}].");
        }

        // tempnam() creates the file readable by its owner only; give the
        // final file the permissions any other file written here would get.
        @chmod($temporary, 0666 & ~umask());

        if (@file_put_contents($temporary, $json) === false || ! @rename($temporary, $path)) {
            @unlink($temporary);

            throw new RuntimeException("Could not write the doctor suppression file [{$path}].");
        }
    }

    private static function entry(string $path, mixed $entry, int $index): Suppression
    {
        $where = "entry {$index}";

        if (! is_array($entry) || array_is_list($entry)) {
            throw InvalidSuppressionFile::at($path, "{$where} is not an object.");
        }

        foreach (['code', 'table'] as $key) {
            if (! isset($entry[$key]) || ! is_string($entry[$key]) || $entry[$key] === '') {
                throw InvalidSuppressionFile::at($path, "{$where} needs a \"{$key}\" string.");
            }
        }

        foreach (['column', 'driver', 'connection'] as $key) {
            if (isset($entry[$key]) && ! is_string($entry[$key])) {
                throw InvalidSuppressionFile::at($path, "{$where} has a \"{$key}\" that is not a string.");
            }
        }

        return new Suppression(
            $entry['code'],
            $entry['table'],
            $entry['column'] ?? null,
            $entry['driver'] ?? null,
            $entry['connection'] ?? null,
        );
    }

    /**
     * @return array<string, string|null>
     */
    private static function encode(Suppression $entry): array
    {
        $data = ['code' => $entry->code, 'table' => $entry->table, 'column' => $entry->column];

        if ($entry->driver !== null) {
            $data['driver'] = $entry->driver;
        }

        if ($entry->connection !== null) {
            $data['connection'] = $entry->connection;
        }

        return $data;
    }
}
