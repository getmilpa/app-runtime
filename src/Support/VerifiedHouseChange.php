<?php

/**
 * This file is part of Milpa App Runtime — the application runtime of the Milpa PHP framework.
 *
 * (c) Rodrigo Vicente - TeamX Agency — https://teamx.agency <hola@teamx.agency>
 *
 * @license Apache-2.0
 *
 * @link    https://github.com/getmilpa/app-runtime
 */

declare(strict_types=1);

namespace Milpa\AppRuntime\Support;

use Milpa\Plugin\Contracts\BootWitnessInterface;

/**
 * A trial promotion or its inverse. The witness still decides whether its
 * callback can run. The callback checks the entire pre-image before changing
 * any target and keeps enough information to reverse just its own changes.
 *
 * @internal
 */
final class VerifiedHouseChange
{
    /** @var array<string, ?string> original bytes, in actual application order */
    private array $touched = [];

    /**
     * @param array<string, ?string>                                $expected  digest or absence, including read-only neighbours
     * @param array<string, ?string>                                $after     desired bytes or removal
     * @param array<string, array{status: string, sha256: ?string}> $promotion untouched undo receipt
     */
    public function __construct(
        private readonly string $root,
        private readonly array $expected,
        private readonly array $after,
        private readonly ?string $directory = null,
        private readonly array $promotion = [],
        private readonly bool $recovery = true,
    ) {
    }

    /**
     * Keep the copy and any prior receipt until boot, all postconditions and the new receipt succeed.
     *
     * @param null|callable(string): ?string $judge
     *
     * @return array{refused: ?string, said: array<string, mixed>}
     */
    public function apply(?BootWitnessInterface $witness, ?callable $judge = null): array
    {
        try {
            $boot = $this->witness($witness, $judge);
            if ($boot['refused'] === null) {
                $this->verify();
                if ($this->directory !== null) {
                    (new HouseFile($this->root, $this->directory . '/promoted.json'))->replace(
                        null,
                        json_encode($this->promotion, JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR),
                    );
                }
            }
            return $boot;
        } catch (\Throwable $failure) {
            return [
                'refused' => 'House change refused. ' . $failure->getMessage(),
                'said' => ['write_failed' => true] + ($this->rollback() ? [] : ['restoration_incomplete' => true]),
            ];
        }
    }

    /**
     * Capture the whole pre-image after the copy has booted. Recheck each
     * file at the point of replacement and the whole set before live boot.
     */
    public function __invoke(): void
    {
        $originals = [];
        foreach ($this->expected as $rel => $sha) {
            $originals[$rel] = (new HouseFile($this->root, $rel))->expect($sha);
        }
        if ($this->directory !== null) {
            $this->backup($originals, $this->directory);
        }
        foreach ($this->after as $rel => $bytes) {
            (new HouseFile($this->root, $rel))->replace(
                $this->expected[$rel],
                $bytes,
                function () use ($rel, $originals): void {
                    $this->touched[$rel] = $originals[$rel];
                },
            );
        }
        $this->verify();
        CompiledCode::forget($this->root, array_keys($this->after));
    }

    /** A failed live boot delegates to the same checked inverse as a failed write. */
    public function rollback(): bool
    {
        return self::restore($this->root, $this->touched, $this->after, $this->directory);
    }

    /**
     * Roll back in reverse order, checking the bytes still belong to this
     * writer at each step. A conflict on one path never strands the others.
     *
     * @param array<string, ?string> $before
     * @param array<string, ?string> $after
     */
    public static function restore(string $root, array $before, array $after, ?string $directory = null): bool
    {
        $complete = true;
        foreach (array_reverse($before, true) as $rel => $bytes) {
            try {
                $host = new HouseFile($root, $rel);
                if ($host->read() === $bytes) {
                    continue;
                }
                if ($directory !== null && $bytes !== null) {
                    $bytes = (new HouseFile($root, $directory . '/pre/' . $rel))->expect(HouseFile::digest($bytes));
                }
                $host->replace(HouseFile::digest($after[$rel] ?? null), $bytes);
            } catch (\RuntimeException) {
                $complete = false;
            }
        }
        CompiledCode::forget($root, array_keys($before));
        return $complete;
    }

    /**
     * @param null|callable(string): ?string $judge
     *
     * @return array{refused: ?string, said: array<string, mixed>}
     */
    private function witness(?BootWitnessInterface $witness, ?callable $judge): array
    {
        if ($witness === null) {
            $this();
            return ['refused' => null, 'said' => []];
        }
        $writes = array_filter($this->after, 'is_string');
        $deletes = array_keys(array_diff_key($this->after, $writes));
        $recover = $this->recovery && $this->directory === null;

        return $witness instanceof HouseBootWitness
            ? $witness->writeIfItBoots($writes, $this, $recover, $deletes, $judge)
            : $witness->writeIfItBoots($writes, $this, $recover, $deletes);
    }

    /** @param array<string, ?string> $originals */
    private function backup(array $originals, string $directory): void
    {
        (new HouseFile($this->root, $directory . '/promoted.json'))->expect(null);
        $map = array_intersect_key($this->expected, $this->after);
        foreach ($map as $rel => $sha) {
            $pre = new HouseFile($this->root, $directory . '/pre/' . $rel);
            $pre->replace(HouseFile::digest($pre->read()), $originals[$rel]);
        }
        (new HouseFile($this->root, $directory . '/preimages.json'))->record($map);
    }

    private function verify(): void
    {
        if (array_keys($this->touched) !== array_keys($this->after)) {
            throw new \RuntimeException('The witness did not apply the complete change.');
        }
        foreach (array_map(HouseFile::digest(...), $this->after) + $this->expected as $rel => $sha) {
            (new HouseFile($this->root, $rel))->expect($sha);
        }
    }
}
