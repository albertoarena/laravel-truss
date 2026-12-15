<?php

declare(strict_types=1);

namespace AlbertoArena\Truss\Doctor;

use ArrayIterator;
use Countable;
use IteratorAggregate;
use Traversable;

/**
 * An immutable list of findings. The runner is the only place that assembles one;
 * rules just return plain Finding arrays.
 *
 * @implements IteratorAggregate<int, Finding>
 */
final class FindingCollection implements Countable, IteratorAggregate
{
    /** @var list<Finding> */
    private array $findings;

    /**
     * The findings a suppression file accepted, or null when no file was
     * loaded. Null and empty are different on purpose: every report keeps its
     * old shape when there is no file, and shows a count of 0 when there is.
     */
    private ?FindingCollection $suppressed = null;

    /** How many findings config ignore patterns removed, counted only with a file. */
    private int $ignored = 0;

    public function __construct(Finding ...$findings)
    {
        $this->findings = array_values($findings);
    }

    /**
     * A new collection ordered for reports: most severe first, then table name,
     * then rule code, so the output is deterministic regardless of rule order.
     */
    public function sorted(): self
    {
        $findings = $this->findings;

        usort($findings, fn (Finding $a, Finding $b): int => $b->severity->rank() <=> $a->severity->rank()
            ?: $a->table <=> $b->table
            ?: $a->code <=> $b->code);

        return (new self(...$findings))->withSuppressionFrom($this);
    }

    /**
     * A copy that also carries what a suppression file accepted and how many
     * findings the config ignore patterns removed.
     */
    public function withSuppression(FindingCollection $suppressed, int $ignored): self
    {
        $copy = new self(...$this->findings);
        $copy->suppressed = $suppressed;
        $copy->ignored = $ignored;

        return $copy;
    }

    public function suppressed(): ?FindingCollection
    {
        return $this->suppressed;
    }

    public function ignoredCount(): int
    {
        return $this->ignored;
    }

    /**
     * @return list<Finding>
     */
    public function all(): array
    {
        return $this->findings;
    }

    private function withSuppressionFrom(self $source): self
    {
        $this->suppressed = $source->suppressed;
        $this->ignored = $source->ignored;

        return $this;
    }

    public function isEmpty(): bool
    {
        return $this->findings === [];
    }

    public function count(): int
    {
        return count($this->findings);
    }

    /**
     * @return Traversable<int, Finding>
     */
    public function getIterator(): Traversable
    {
        return new ArrayIterator($this->findings);
    }
}
