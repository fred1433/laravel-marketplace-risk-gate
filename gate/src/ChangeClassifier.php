<?php

namespace RiskGate;

/**
 * Sorts changed files. Sensitive areas only add a review note; protected
 * paths change the gate itself and turn the run red until reviewed apart.
 */
final class ChangeClassifier
{
    public function __construct(
        private readonly array $sensitiveAreas,
        private readonly array $protectedPaths,
    ) {}

    public static function fromConfig(): self
    {
        return new self((array) config('gate.sensitive_areas'), (array) config('gate.protected_paths'));
    }

    /** @return list<string> */
    public function sensitiveAreas(array $files): array
    {
        $areas = [];
        foreach ($this->sensitiveAreas as $area => $prefixes) {
            foreach ($files as $file) {
                if (self::matches($file, $prefixes)) {
                    $areas[] = $area;
                    break;
                }
            }
        }

        return $areas;
    }

    /** @return list<string> */
    public function protectedChanges(array $files): array
    {
        return array_values(array_filter($files, fn ($file) => self::matches($file, $this->protectedPaths)));
    }

    private static function matches(string $file, array $prefixes): bool
    {
        foreach ($prefixes as $prefix) {
            if ($file === $prefix || (str_ends_with($prefix, '/') && str_starts_with($file, $prefix))) {
                return true;
            }
        }

        return false;
    }
}
