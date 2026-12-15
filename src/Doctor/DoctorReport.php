<?php

declare(strict_types=1);

namespace AlbertoArena\Truss\Doctor;

use AlbertoArena\Truss\Doctor\Contracts\Rule;
use AlbertoArena\Truss\Doctor\Suppression\GeneratedSuppressions;
use AlbertoArena\Truss\Doctor\Suppression\InvalidSuppressionFile;
use AlbertoArena\Truss\Doctor\Suppression\Suppression;
use AlbertoArena\Truss\Doctor\Suppression\SuppressionFile;
use AlbertoArena\Truss\Doctor\Suppression\SuppressionGenerator;
use AlbertoArena\Truss\Doctor\Suppression\SuppressionReview;
use AlbertoArena\Truss\Doctor\Suppression\SuppressionReviewResult;
use AlbertoArena\Truss\Doctor\Suppression\SuppressionSet;
use Illuminate\Container\Container;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Assembles and runs the doctor for one connection: injects the live driver into
 * the snapshot, drops excluded tables, resolves the active rule set from the
 * preset and config, and runs the rules with the configured severity overrides
 * and ignore patterns. Both the `truss:doctor` command and the dashboard schema
 * endpoint go through here, so the CLI and the browser see identical findings.
 *
 * Structure only: it works on the schema snapshot and never touches row data.
 */
final class DoctorReport
{
    /** The suppression file name, relative to the application root or the working directory. */
    public const DEFAULT_SUPPRESSIONS = 'truss-doctor-ignore.json';

    public function __construct(private readonly DoctorRunner $runner = new DoctorRunner) {}

    /**
     * Run the doctor for a connection over an already-loaded snapshot.
     *
     * @param  array<string, mixed>  $snapshot
     * @param  list<string>  $only  category tokens to keep
     * @param  list<string>  $skip  category tokens to drop
     * @param  SuppressionSet|null  $suppressions  the loaded suppression file, or null for none
     * @param  bool  $applicationConnection  false for the binary, whose connection name is its own
     */
    public function for(
        string $connection,
        array $snapshot,
        ?string $preset = null,
        array $only = [],
        array $skip = [],
        ?string $table = null,
        ?SuppressionSet $suppressions = null,
        bool $applicationConnection = true,
    ): FindingCollection {
        $preset ??= (string) config('truss.doctor.preset', 'recommended');

        $snapshot['driver'] = $this->driverFor($connection);
        $snapshot['tables'] = $this->selectTables($snapshot['tables'] ?? [], $connection, $table);

        $rules = $this->activeRules($preset, $only, $skip);

        return $this->runner->run(
            $rules,
            $snapshot,
            $connection,
            $this->severityOverrides(),
            (array) config('truss.doctor.ignore', []),
            $suppressions,
            $applicationConnection,
        );
    }

    /**
     * What `--generate-suppressions` writes: every finding of a normal run
     * (the preset and the config apply, the suppression file does not), with
     * the existing entries in this run's scope replaced.
     *
     * @param  array<string, mixed>  $snapshot
     * @param  string|null  $entryConnection  recorded on each entry when the application manages more than one connection
     */
    public function generateSuppressions(string $connection, array $snapshot, ?string $preset, ?SuppressionSet $existing, ?string $entryConnection, bool $applicationConnection = true): GeneratedSuppressions
    {
        // An entry the config only hides (a rule outside the preset or turned
        // off, an ignored finding, an excluded table) is not fixed, so it is
        // kept. Removing it would fail the build the day the rule is back on.
        $keep = $existing === null
            ? []
            : array_map(
                fn (array $pair): Suppression => $pair[0],
                $this->reviewSuppressions($connection, $snapshot, $existing, $applicationConnection, $preset)->inactive,
            );

        return (new SuppressionGenerator)->generate(
            $this->for($connection, $snapshot, $preset),
            $existing,
            $this->driverFor($connection),
            $entryConnection,
            $keep,
            // The same scope review uses, so an entry review calls "not
            // compared" is never removed here.
            scope: $applicationConnection ? $connection : null,
        );
    }

    /**
     * Sort the file's entries into live, inactive, stale and not compared.
     *
     * Every rule runs, over every table, with no preset, no ignore pattern and
     * no filter, so an entry is stale only when nothing at all produces it.
     * The config is consulted afterwards, to mark an entry inactive and say why.
     *
     * @param  array<string, mixed>  $snapshot
     */
    public function reviewSuppressions(string $connection, array $snapshot, SuppressionSet $set, bool $applicationConnection = true, ?string $preset = null): SuppressionReviewResult
    {
        $preset ??= (string) config('truss.doctor.preset', 'recommended');
        $active = array_map(fn (Rule $rule): string => $rule->code(), $this->activeRules($preset));

        $driver = $this->driverFor($connection);
        $snapshot['driver'] = $driver;

        $all = $this->runner->run(RuleRegistry::default()->all(), $snapshot, $connection);

        $excluded = $this->excludedTables($connection);
        $disabled = array_keys(array_filter($this->enabledOverrides(), fn (bool $on): bool => ! $on));
        $ignore = (array) config('truss.doctor.ignore', []);

        $inactive = fn (Finding $finding): ?string => match (true) {
            in_array($finding->table, $excluded, true) => 'the table is excluded',
            in_array($finding->code, $disabled, true) => 'its rule is disabled in config',
            ! in_array($finding->code, $active, true) => "its rule is not in the {$preset} preset",
            $this->runner->isIgnored($finding, $ignore) => 'an ignore pattern covers it',
            default => null,
        };

        return (new SuppressionReview)->review($set, $all, $inactive, $driver, $applicationConnection ? $connection : null);
    }

    /**
     * The driver name of a connection, or an empty string when it cannot be read.
     */
    public function driverName(string $connection): string
    {
        return $this->driverFor($connection);
    }

    /**
     * The suppression file, or null when the setting is empty or the file does
     * not exist. A relative path is resolved against the application root, or
     * against the working directory where there is no application (the binary).
     *
     * @param  string|null  $path  a path that replaces the configured one
     *
     * @throws InvalidSuppressionFile when the file exists but is not valid
     */
    public function loadSuppressions(?string $path = null): ?SuppressionSet
    {
        $path = $this->suppressionPath($path);

        return $path === null ? null : SuppressionFile::read($path);
    }

    /**
     * The suppression file for a surface that must not fail: the dashboard and
     * the MCP tool. A malformed file is logged and applies nothing, so every
     * finding is shown; the second value says it happened, so the surface can
     * tell the reader why.
     *
     * @return array{0: SuppressionSet|null, 1: bool} the set, and whether the file was unreadable
     */
    public function loadSuppressionsOrWarn(): array
    {
        try {
            return [$this->loadSuppressions(), false];
        } catch (InvalidSuppressionFile $e) {
            $this->warnOnce($e);

            return [null, true];
        }
    }

    /**
     * Log a malformed file at most once an hour for each version of its
     * contents, not on every dashboard load. A cache that cannot be reached or
     * cannot remember means a warning on every load: a repeated warning is
     * better than none.
     */
    private function warnOnce(InvalidSuppressionFile $e): void
    {
        $path = (string) $this->suppressionPath();
        $key = 'truss:doctor:suppressions-warned:'.sha1($path.'|'.(string) @file_get_contents($path));

        try {
            if (Cache::has($key)) {
                return;
            }

            // Not add(): on a store that cannot remember (the null store),
            // add() returns false, which would read as "already logged".
            Cache::put($key, true, 3600);
        } catch (Throwable) {
            // Fall through and log.
        }

        Log::warning($e->getMessage().' Truss shows every finding until the file is fixed.');
    }

    /**
     * The absolute suppression file path, or null when suppressions are off.
     */
    public function suppressionPath(?string $path = null): ?string
    {
        // A config published before suppressions existed has a `doctor` array
        // with no such key, and mergeConfigFrom() merges only the top level, so
        // the packaged default is gone. An absent key means the default; only a
        // key that is present and null turns the file off.
        if ($path === null) {
            $doctor = (array) config('truss.doctor', []);
            $path = array_key_exists('suppressions', $doctor) ? $doctor['suppressions'] : self::DEFAULT_SUPPRESSIONS;
        }

        if (! is_string($path) || trim($path) === '') {
            return null;
        }

        if (str_starts_with($path, '/') || preg_match('#^[A-Za-z]:[\\/]#', $path) === 1) {
            return $path;
        }

        // Ask the container rather than function_exists('base_path'): the
        // helper can be loaded where no application is bound, as in the binary.
        $container = Container::getInstance();

        return method_exists($container, 'basePath')
            ? $container->basePath($path)
            : getcwd().DIRECTORY_SEPARATOR.$path;
    }

    /**
     * The rules a run with this preset and these category filters would run,
     * after the config's per-rule enable and disable.
     *
     * @param  list<string>  $only
     * @param  list<string>  $skip
     * @return list<Rule>
     */
    public function activeRules(?string $preset = null, array $only = [], array $skip = []): array
    {
        return RuleRegistry::default()->resolve(
            $preset ?? (string) config('truss.doctor.preset', 'recommended'),
            $only,
            $skip,
            $this->enabledOverrides(),
        );
    }

    /**
     * A JSON-ready payload: the severity summary plus every finding, each carrying
     * its rule's confidence and category so a client can mark heuristics and group
     * by category without a second lookup.
     *
     * @return array{summary: array<string, int>, findings: list<array<string, mixed>>, suppressions_unreadable?: true}
     */
    public function toArray(FindingCollection $findings, bool $suppressionsUnreadable = false): array
    {
        $meta = $this->ruleMetadata();

        $payload = [
            'summary' => $this->summary($findings),
            'findings' => array_map(fn (Finding $finding): array => [
                'code' => $finding->code,
                'severity' => $finding->severity->value,
                'connection' => $finding->connection,
                'table' => $finding->table,
                'column' => $finding->column,
                'message' => $finding->message,
                'hint' => $finding->hint,
                'suggestion' => $finding->suggestion,
                'confidence' => $meta[$finding->code]['confidence'] ?? Confidence::High->value,
                'category' => $meta[$finding->code]['category'] ?? null,
                'fingerprint' => $finding->fingerprint(),
            ], $findings->all()),
        ];

        // Only when it happened, so the payload keeps its shape otherwise.
        if ($suppressionsUnreadable) {
            $payload['suppressions_unreadable'] = true;
        }

        return $payload;
    }

    private function driverFor(string $connection): string
    {
        try {
            return DB::connection($connection)->getDriverName();
        } catch (Throwable) {
            return '';
        }
    }

    /**
     * Drop excluded tables, and narrow to a single table when given.
     *
     * @param  list<array<string, mixed>>  $tables
     * @return list<array<string, mixed>>
     */
    private function selectTables(array $tables, string $connection, ?string $only): array
    {
        $excluded = $this->excludedTables($connection);

        return array_values(array_filter($tables, fn (array $table): bool => ! in_array($table['name'], $excluded, true)
            && ($only === null || $table['name'] === $only)));
    }

    /**
     * @return list<string>
     */
    private function excludedTables(string $connection): array
    {
        return array_values(array_merge(
            (array) config('truss.excluded_tables', []),
            (array) config("truss.connections.{$connection}.excluded_tables", []),
            (array) config('truss.doctor.exclude', []),
        ));
    }

    /**
     * config('truss.doctor.rules') as a code => on/off map (false disables;
     * true or a severity override enables).
     *
     * @return array<string, bool>
     */
    private function enabledOverrides(): array
    {
        $overrides = [];

        foreach ((array) config('truss.doctor.rules', []) as $code => $value) {
            $overrides[$code] = $value !== false;
        }

        return $overrides;
    }

    /**
     * @return array<string, Severity>
     */
    private function severityOverrides(): array
    {
        $overrides = [];

        foreach ((array) config('truss.doctor.rules', []) as $code => $value) {
            if (is_array($value) && isset($value['severity'])) {
                $overrides[$code] = Severity::from((string) $value['severity']);
            }
        }

        return $overrides;
    }

    /**
     * Rule code => confidence and category, read once from the default registry.
     *
     * @return array<string, array{confidence: string, category: string}>
     */
    private function ruleMetadata(): array
    {
        $meta = [];

        foreach (RuleRegistry::default()->all() as $rule) {
            $meta[$rule->code()] = [
                'confidence' => $rule->confidence()->value,
                'category' => $rule->category()->value,
            ];
        }

        return $meta;
    }

    /**
     * The severity counts, plus `suppressed` and `ignored` only when a
     * suppression file was loaded. Without a file the shape is exactly what it
     * was before suppressions existed, which keeps committed HTML exports
     * stable under `--check`.
     *
     * @return array<string, int>
     */
    private function summary(FindingCollection $findings): array
    {
        $summary = ['total' => count($findings), 'error' => 0, 'warning' => 0, 'info' => 0];

        foreach ($findings as $finding) {
            $summary[$finding->severity->value]++;
        }

        if ($findings->suppressed() !== null) {
            $summary['suppressed'] = count($findings->suppressed());
            $summary['ignored'] = $findings->ignoredCount();
        }

        return $summary;
    }
}
