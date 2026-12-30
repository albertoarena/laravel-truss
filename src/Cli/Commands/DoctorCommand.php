<?php

declare(strict_types=1);

namespace AlbertoArena\Truss\Cli\Commands;

use AlbertoArena\Truss\Cache\SchemaCacheRepository;
use AlbertoArena\Truss\Cli\Version;
use AlbertoArena\Truss\Doctor\Contracts\Formatter;
use AlbertoArena\Truss\Doctor\Contracts\Rule;
use AlbertoArena\Truss\Doctor\DoctorReport;
use AlbertoArena\Truss\Doctor\FindingCollection;
use AlbertoArena\Truss\Doctor\Formatters\DoctorFormats;
use AlbertoArena\Truss\Doctor\Formatters\GithubFormatter;
use AlbertoArena\Truss\Doctor\Severity;
use AlbertoArena\Truss\Doctor\Suppression\InvalidSuppressionFile;
use AlbertoArena\Truss\Doctor\Suppression\SuppressionFile;
use AlbertoArena\Truss\Doctor\Suppression\SuppressionSet;
use AlbertoArena\Truss\Doctor\Suppression\SuppressionText;
use Illuminate\Container\Container;
use RuntimeException;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

/**
 * Review a database's structure for problems visible from the structure alone,
 * from outside any application.
 *
 * **The exit codes are the artisan command's**, and here that matters more than
 * anywhere else in the binary: the thing reading them is a CI job that cannot
 * tell which surface ran. 0 clean, 1 findings at or above the fail level, 2 a
 * bad option or a schema that could not be read.
 *
 * **It renders through the same formatters**, which is what makes the console
 * report byte-identical across the two surfaces: `ConsoleFormatter` builds the
 * whole report into its own buffer and emits no colour, so neither command
 * contributes anything of its own to the output.
 *
 * It keeps the `check` alias the artisan command carries, so muscle memory and
 * documentation both carry across.
 */
#[AsCommand(name: 'doctor', description: 'Review the database structure for problems (structure only)', aliases: ['check'])]
final class DoctorCommand extends ConnectionCommand
{
    protected function configure(): void
    {
        parent::configure();

        $this
            ->addOption('table', null, InputOption::VALUE_REQUIRED, 'Review only this table')
            ->addOption('only', null, InputOption::VALUE_REQUIRED, 'Only these categories, comma-separated (integrity,index,type)')
            ->addOption('skip', null, InputOption::VALUE_REQUIRED, 'Skip these categories, comma-separated')
            ->addOption('preset', null, InputOption::VALUE_REQUIRED, 'recommended, strict, or none (defaults to config)')
            ->addOption('format', null, InputOption::VALUE_REQUIRED, 'console, json, github, or junit', 'console')
            ->addOption('fail-on', null, InputOption::VALUE_REQUIRED, 'error, warning, info, or never (defaults to config)')
            ->addOption('suppressions', null, InputOption::VALUE_REQUIRED, 'The suppression file (defaults to truss-doctor-ignore.json in the working directory)')
            ->addOption('generate-suppressions', null, InputOption::VALUE_NONE, 'Accept every current finding in the suppression file')
            ->addOption('review-suppressions', null, InputOption::VALUE_NONE, 'List suppression entries that are stale, inactive or not compared');
    }

    protected function handle(InputInterface $input, OutputInterface $output, Container $container): int
    {
        $errors = $this->errors($output);

        $format = (string) ($input->getOption('format') ?? 'console');
        $preset = $this->string($input, 'preset') ?? (string) config('truss.doctor.preset', 'recommended');
        $failOn = $this->string($input, 'fail-on') ?? (string) config('truss.doctor.fail_on', 'error');

        if (! $this->valid($format, $preset, $failOn)) {
            $errors->writeln('<error>Invalid --format, --preset, or --fail-on value.</error>');

            return self::INVALID;
        }

        $generate = (bool) $input->getOption('generate-suppressions');
        $review = (bool) $input->getOption('review-suppressions');
        $filtered = $this->string($input, 'table') !== null || $this->list($input, 'only') !== [] || $this->list($input, 'skip') !== [];

        if (($refusal = SuppressionText::refusal($generate, $review, $format, $filtered, $this->string($input, 'preset') !== null)) !== null) {
            $errors->writeln("<error>{$refusal}</error>");

            return self::INVALID;
        }

        try {
            $snapshot = $container->make(SchemaCacheRepository::class)->get();
        } catch (Throwable $e) {
            // The connection is already known good: the base command refused to
            // get this far without one. So this is a snapshot failure, which is
            // a different thing from being unable to connect.
            return $this->schemaLoadFailed($output, $e);
        }

        $report = new DoctorReport;

        try {
            $suppressions = $report->loadSuppressions($this->string($input, 'suppressions'));
        } catch (InvalidSuppressionFile $e) {
            $errors->writeln("<error>{$e->getMessage()}</error>");

            return self::INVALID;
        }

        if ($generate || $review) {
            return $this->suppressionWorkflow($input, $output, $report, $snapshot, $preset, $suppressions, $generate);
        }

        $only = $this->list($input, 'only');
        $skip = $this->list($input, 'skip');

        $findings = $report->for(
            (string) $snapshot['connection'],
            $snapshot,
            $preset,
            $only,
            $skip,
            $this->string($input, 'table'),
            $suppressions,
            applicationConnection: false,
        );

        $formatter = $this->formatterFor($format, $report->activeRules($preset, $only, $skip), $failOn, (string) $snapshot['connection']);

        // Line by line, as the artisan command does, rather than one write of
        // the whole buffer: the formatter's trailing newline is trimmed and the
        // console adds its own, which is what keeps the two outputs equal.
        foreach (explode("\n", rtrim($formatter->format($findings), "\n")) as $line) {
            $output->writeln($line);
        }

        if ($formatter instanceof GithubFormatter && $formatter->summaryError() !== null) {
            $errors->writeln("<comment>{$formatter->summaryError()}</comment>");
        }

        return $this->exitCode($findings, $failOn);
    }

    /**
     * The same workflow as the artisan command, with two differences: an entry
     * never records a connection, since this connection's name is the
     * binary's own, and the version is the binary's.
     *
     * @param  array<string, mixed>  $snapshot
     */
    private function suppressionWorkflow(InputInterface $input, OutputInterface $output, DoctorReport $report, array $snapshot, string $preset, ?SuppressionSet $existing, bool $generate): int
    {
        $errors = $this->errors($output);
        $path = $report->suppressionPath($this->string($input, 'suppressions'));

        if ($path === null) {
            $errors->writeln('<error>'.SuppressionText::turnedOff(acceptsPath: true).'</error>');

            return self::INVALID;
        }

        $connection = (string) $snapshot['connection'];

        if (! $generate) {
            if ($existing === null) {
                $output->writeln(rtrim(SuppressionText::nothingToReview($path)));

                return self::SUCCESS;
            }

            $result = $report->reviewSuppressions($connection, $snapshot, $existing, applicationConnection: false, preset: $preset);

            foreach (explode("\n", rtrim(SuppressionText::review($result, $report->driverName($connection)))) as $line) {
                $output->writeln($line);
            }

            return $result->hasStale() ? self::FAILURE : self::SUCCESS;
        }

        $result = $report->generateSuppressions($connection, $snapshot, $preset, $existing, null, applicationConnection: false);

        try {
            SuppressionFile::write($path, $result->set, Version::current());
        } catch (RuntimeException $e) {
            $errors->writeln("<error>{$e->getMessage()}</error>");

            return self::INVALID;
        }

        foreach (explode("\n", rtrim(SuppressionText::generated($result, $path))) as $line) {
            $output->writeln($line);
        }

        return self::SUCCESS;
    }

    private function valid(string $format, string $preset, string $failOn): bool
    {
        return DoctorFormats::isValid($format)
            && in_array($preset, ['recommended', 'strict', 'none'], true)
            && in_array($failOn, ['error', 'warning', 'info', 'never'], true);
    }

    /**
     * @param  list<Rule>  $rules
     */
    private function formatterFor(string $format, array $rules, string $failOn, string $connection): Formatter
    {
        return DoctorFormats::make(
            $format,
            $rules,
            $failOn === 'never' ? null : Severity::from($failOn),
            $connection,
        );
    }

    /**
     * `--fail-on` is a floor rather than an equality test: a warning threshold
     * still fails on an error.
     */
    private function exitCode(FindingCollection $findings, string $failOn): int
    {
        if ($failOn === 'never') {
            return self::SUCCESS;
        }

        $threshold = Severity::from($failOn);

        foreach ($findings as $finding) {
            if ($finding->severity->meetsOrExceeds($threshold)) {
                return self::FAILURE;
            }
        }

        return self::SUCCESS;
    }

    private function string(InputInterface $input, string $option): ?string
    {
        $value = $input->getOption($option);

        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }

    /**
     * @return list<string>
     */
    private function list(InputInterface $input, string $option): array
    {
        $value = $this->string($input, $option) ?? '';

        return array_values(array_filter(array_map('trim', explode(',', $value)), static fn (string $v): bool => $v !== ''));
    }

    /**
     * The report goes to stdout so `truss doctor --format=json | jq` works;
     * only the refusals go to stderr.
     */
    private function errors(OutputInterface $output): OutputInterface
    {
        return $output instanceof ConsoleOutputInterface ? $output->getErrorOutput() : $output;
    }
}
