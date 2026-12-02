<?php

namespace GuiBranco\GStracciniBot\Library;

/**
 * Reads the log of a failed workflow job and tells whether it failed because
 * of a dependency: packages that couldn't be resolved or installed (npm,
 * pnpm, Yarn, NuGet, Composer, pip), or a package the build or the tests
 * couldn't load once installed.
 *
 * Only the error codes and messages each tool prints for a dependency problem
 * count: a failing test or a compiler error in the code itself is not one, so
 * the job is left alone.
 */
class DependencyFailureDetector
{
    /** Most log lines kept in a finding's excerpt. */
    private const EXCERPT_LIMIT = 40;

    /** Lines kept after the matching one, for the tools that print no block of their own. */
    private const CONTEXT_LINES = 10;

    /** Longest value (package name, message) quoted in a summary. */
    private const VALUE_LIMIT = 300;

    /** npm error codes that mean a dependency problem (ELIFECYCLE, a failing script, isn't one). */
    private const NPM_CODES = [
        "ERESOLVE",
        "ETARGET",
        "ENOVERSIONS",
        "E404",
        "EUSAGE",
    ];

    /** pnpm error codes that mean a dependency problem, with their explanation. */
    private const PNPM_CODES = [
        "ERR_PNPM_OUTDATED_LOCKFILE"        => "`pnpm-lock.yaml` is out of date with `package.json` (frozen lockfile).",
        "ERR_PNPM_LOCKFILE_CONFIG_MISMATCH" => "`pnpm-lock.yaml` was written with different settings than the ones used to install.",
        "ERR_PNPM_PEER_DEP_ISSUES"          => "pnpm found unmet peer dependencies.",
        "ERR_PNPM_NO_MATCHING_VERSION"      => "pnpm found no version matching a requested range.",
        "ERR_PNPM_FETCH_404"                => "pnpm could not find a package in the registry.",
    ];

    /** NuGet restore codes that mean a dependency problem. */
    private const NUGET_CODES = [
        "NU1101",
        "NU1102",
        "NU1103",
        "NU1107",
        "NU1202",
        "NU1605",
        "NU1608",
    ];


    /**
     * Looks for a dependency problem in a job log.
     *
     * @param string $log The job log, as GitHub Actions serves it.
     *
     * @return DependencyFailure|null The first problem found, or null when the job failed for another reason.
     */
    public function detect(string $log): ?DependencyFailure
    {
        $lines = $this->clean($log);

        return ($this->detectNpm($lines) ?? $this->detectPnpm($lines) ?? $this->detectYarn($lines) ?? $this->detectNuGet($lines) ?? $this->detectComposer($lines) ?? $this->detectPip($lines) ?? $this->detectModuleResolution($lines));

    }//end detect()


    /**
     * Splits the log in lines without the timestamps GitHub Actions adds nor the ANSI colours.
     *
     * @param string $log The job log.
     *
     * @return string[]
     */
    private function clean(string $log): array
    {
        $log   = preg_replace('/^\xEF\xBB\xBF/', '', $log);
        $lines = preg_split('/\r\n|\r|\n/', $log);
        $clean = [];
        foreach ($lines as $line) {
            $line    = preg_replace('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d(?:\.\d+)?Z ?/', '', $line);
            $line    = preg_replace('/\x1B\[[0-9;]*[A-Za-z]/', '', $line);
            $clean[] = rtrim($line);
        }

        return $clean;

    }//end clean()


    // ------------------------------------------------------------------ npm


    /**
     * npm prints its errors as a block of `npm error` (npm 10+) or `npm ERR!` lines, opened by `code <CODE>`.
     *
     * @param string[] $lines The log lines.
     *
     * @return DependencyFailure|null
     */
    private function detectNpm(array $lines): ?DependencyFailure
    {
        $npmLines = [];
        foreach ($lines as $line) {
            if (preg_match('/^npm (?:error|ERR!)(?: (.*))?$/', $line, $match) === 1) {
                $npmLines[] = ($match[1] ?? "");
            }
        }

        $text = implode("\n", $npmLines);
        if (preg_match('/^code (E[A-Z0-9]+)$/m', $text, $match) !== 1 || in_array($match[1], self::NPM_CODES, true) === false) {
            return null;
        }

        $code    = $match[1];
        $summary = match ($code) {
            "ERESOLVE" => $this->npmResolveSummary($text),
            "ETARGET", "ENOVERSIONS" => $this->npmTargetSummary($text),
            "E404" => $this->npm404Summary($text),
            default => $this->npmUsageSummary($text),
        };
        if ($summary === null) {
            return null;
        }

        return new DependencyFailure("npm", $code, DependencyFailure::KIND_INSTALL, $summary, $this->npmExcerpt($npmLines));

    }//end detectNpm()


    /**
     * Explains an ERESOLVE: which version is installed and which range a package asks for.
     *
     * @param string $text The npm error lines, joined.
     *
     * @return string
     */
    private function npmResolveSummary(string $text): string
    {
        $found = null;
        if (preg_match('/^Found: (\S+)$/m', $text, $match) === 1) {
            $found = $match[1];
        }

        if (preg_match('/^Could not resolve dependency:\n(?:(peer|dev|optional|peerOptional) )?(\S+?)@"([^"]*)" from (\S+)/m', $text, $match) === 1) {
            $type = "dependency";
            if ($match[1] === "peer" || $match[1] === "peerOptional") {
                $type = "peer dependency";
            }

            $requested = $this->code("{$match[2]}@{$match[3]}");
            $requester = $this->code($match[4]);
            if ($found !== null) {
                return "{$this->code($found)} is installed, but {$requester} requires {$requested} ({$type}).";
            }

            return "{$requester} requires {$requested} ({$type}), which conflicts with the rest of the dependency tree.";
        }

        if (preg_match('/^While resolving: (\S+)$/m', $text, $match) === 1) {
            return "npm could not resolve the dependency tree while resolving {$this->code($match[1])}.";
        }

        return "npm could not resolve the dependency tree.";

    }//end npmResolveSummary()


    /**
     * Explains an ETARGET / ENOVERSIONS: no published version matches a range.
     *
     * @param string $text The npm error lines, joined.
     *
     * @return string
     */
    private function npmTargetSummary(string $text): string
    {
        if (preg_match('/No matching version found for (\S+?)\.?$/m', $text, $match) === 1) {
            return "No published version matches {$this->code($match[1])}.";
        }

        return "No published version matches a requested range.";

    }//end npmTargetSummary()


    /**
     * Explains an E404: a package missing from the registry.
     *
     * @param string $text The npm error lines, joined.
     *
     * @return string
     */
    private function npm404Summary(string $text): string
    {
        if (preg_match("/'(\S+)' is not in this registry/", $text, $match) === 1) {
            return "{$this->code($match[1])} is not in the npm registry.";
        }

        return "A package could not be found in the npm registry.";

    }//end npm404Summary()


    /**
     * Explains an EUSAGE, which only counts when `npm ci` refused a lockfile out of sync.
     *
     * @param string $text The npm error lines, joined.
     *
     * @return string|null Null when the usage error is about something else.
     */
    private function npmUsageSummary(string $text): ?string
    {
        if (str_contains($text, "are in sync") === false) {
            return null;
        }

        $summary = "`package.json` and `package-lock.json` are out of sync, so `npm ci` refused to install.";
        if (preg_match("/^(?:Missing: (\S+) from lock file|Invalid: lock file's (\S+) does not satisfy (\S+))$/m", $text, $match) === 1) {
            if (($match[1] ?? "") !== "") {
                return "{$summary} {$this->code($match[1])} is missing from the lock file.";
            }

            return "{$summary} The lock file has {$this->code($match[2])}, which doesn't satisfy {$this->code($match[3])}.";
        }

        return $summary;

    }//end npmUsageSummary()


    /**
     * The npm error block, without the pointers to log files that only exist on the runner.
     *
     * @param string[] $npmLines The npm error lines, without their prefix.
     *
     * @return string[]
     */
    private function npmExcerpt(array $npmLines): array
    {
        $excerpt = [];
        foreach ($npmLines as $line) {
            if (preg_match('/^(?:For a full report see:|A complete log of this run|\/\S*\/_logs\/)/', $line) === 1) {
                continue;
            }

            $excerpt[] = $line;
        }

        return $this->limit($this->trimBlankLines($excerpt));

    }//end npmExcerpt()


    // ------------------------------------------------------------------ other package managers


    /**
     * pnpm prints `ERR_PNPM_<CODE>`.
     *
     * @param string[] $lines The log lines.
     *
     * @return DependencyFailure|null
     */
    private function detectPnpm(array $lines): ?DependencyFailure
    {
        foreach ($lines as $index => $line) {
            if (preg_match('/\b(ERR_PNPM_[A-Z0-9_]+)\b/', $line, $match) === 1 && isset(self::PNPM_CODES[$match[1]]) === true) {
                return new DependencyFailure("pnpm", $match[1], DependencyFailure::KIND_INSTALL, self::PNPM_CODES[$match[1]], $this->context($lines, $index));
            }
        }

        return null;

    }//end detectPnpm()


    /**
     * Yarn Berry prints YN0028 for a frozen lockfile; Yarn classic prints its own sentences.
     *
     * @param string[] $lines The log lines.
     *
     * @return DependencyFailure|null
     */
    private function detectYarn(array $lines): ?DependencyFailure
    {
        foreach ($lines as $index => $line) {
            if (str_contains($line, "YN0028") === true || str_contains($line, "Your lockfile needs to be updated") === true) {
                $summary = "`yarn.lock` is out of date with `package.json` (frozen lockfile).";
                return new DependencyFailure("Yarn", "YN0028", DependencyFailure::KIND_INSTALL, $summary, $this->context($lines, $index));
            }

            if (preg_match('/Couldn\'t find any versions for "([^"]+)" that matches "([^"]+)"/', $line, $match) === 1) {
                $summary = "No published version of {$this->code($match[1])} matches {$this->code($match[2])}.";
                return new DependencyFailure("Yarn", "NO_MATCHING_VERSION", DependencyFailure::KIND_INSTALL, $summary, $this->context($lines, $index));
            }
        }

        return null;

    }//end detectYarn()


    /**
     * NuGet restore errors: `error NU1605: <message> [project]`. Warnings don't fail a job
     * unless they're treated as errors, in which case they're printed as errors too.
     *
     * @param string[] $lines The log lines.
     *
     * @return DependencyFailure|null
     */
    private function detectNuGet(array $lines): ?DependencyFailure
    {
        foreach ($lines as $index => $line) {
            if (preg_match('/\berror (NU\d{4}): (.+?)(?: \[[^\]]+\])?$/', $line, $match) !== 1 || in_array($match[1], self::NUGET_CODES, true) === false) {
                continue;
            }

            $summary = "NuGet restore failed: {$this->code($match[2])}";
            return new DependencyFailure("NuGet", $match[1], DependencyFailure::KIND_INSTALL, $summary, $this->context($lines, $index));
        }

        return null;

    }//end detectNuGet()


    /**
     * Composer explains the problem on the lines after `Problem 1`.
     *
     * @param string[] $lines The log lines.
     *
     * @return DependencyFailure|null
     */
    private function detectComposer(array $lines): ?DependencyFailure
    {
        foreach ($lines as $index => $line) {
            $notResolved   = str_contains($line, "Your requirements could not be resolved to an installable set of packages");
            $notCompatible = str_contains($line, "Your lock file does not contain a compatible set of packages");
            if ($notResolved === false && $notCompatible === false) {
                continue;
            }

            $summary = "Composer could not resolve the requirements.";
            if ($notCompatible === true) {
                $summary = "`composer.lock` does not contain a compatible set of packages.";
            }

            $problem = $this->firstLineAfter($lines, $index, '/^\s*-\s+(.+)$/');
            if ($problem !== null) {
                $summary .= " {$this->code($problem)}";
            }

            return new DependencyFailure("Composer", "UNRESOLVABLE", DependencyFailure::KIND_INSTALL, $summary, $this->context($lines, $index));
        }

        return null;

    }//end detectComposer()


    /**
     * pip's resolver errors.
     *
     * @param string[] $lines The log lines.
     *
     * @return DependencyFailure|null
     */
    private function detectPip(array $lines): ?DependencyFailure
    {
        foreach ($lines as $index => $line) {
            if (preg_match('/No matching distribution found for (\S+)/', $line, $match) === 1) {
                $summary = "No published distribution matches {$this->code($match[1])}.";
                return new DependencyFailure("pip", "NO_MATCHING_DISTRIBUTION", DependencyFailure::KIND_INSTALL, $summary, $this->context($lines, $index));
            }

            if (str_contains($line, "ResolutionImpossible") === true) {
                $summary = "pip found conflicting requirements and could not resolve them.";
                return new DependencyFailure("pip", "RESOLUTION_IMPOSSIBLE", DependencyFailure::KIND_INSTALL, $summary, $this->context($lines, max(0, ($index - self::CONTEXT_LINES))));
            }
        }

        return null;

    }//end detectPip()


    // ------------------------------------------------------------------ build and tests


    /**
     * A package the build or the tests couldn't load. An import of a relative path is a
     * mistake in the code, not a dependency problem, so it's left out.
     *
     * @param string[] $lines The log lines.
     *
     * @return DependencyFailure|null
     */
    private function detectModuleResolution(array $lines): ?DependencyFailure
    {
        $patterns = [
            'TS2307'               => [
                'TypeScript',
                '/error TS2307: Cannot find module \'([^\']+)\'/',
            ],
            'UNRESOLVED_IMPORT'    => [
                'Vite',
                '/(?:Failed|failed) to resolve import "([^"]+)"/',
            ],
            'MODULE_NOT_FOUND'     => [
                'webpack',
                '/Module not found: Error: Can\'t resolve \'([^\']+)\'/',
            ],
            'ERR_MODULE_NOT_FOUND' => [
                'Node.js',
                '/ERR_MODULE_NOT_FOUND\]?:? Cannot find package \'([^\']+)\'/',
            ],
            'CANNOT_FIND_MODULE'   => [
                'Node.js',
                '/Cannot find module \'([^\']+)\'/',
            ],
        ];

        foreach ($lines as $index => $line) {
            foreach ($patterns as $code => [$ecosystem, $pattern]) {
                if (preg_match($pattern, $line, $match) !== 1 || $this->isPackageName($match[1]) === false) {
                    continue;
                }

                $summary = "{$this->code($match[1])} could not be loaded by the build or the tests: it may be missing from `package.json`, or a new version may have changed its exports.";
                return new DependencyFailure($ecosystem, $code, DependencyFailure::KIND_BUILD, $summary, $this->context($lines, $index));
            }
        }

        return null;

    }//end detectModuleResolution()


    /**
     * Whether an import specifier names a package rather than a file of the project.
     *
     * @param string $specifier The import specifier.
     *
     * @return bool
     */
    private function isPackageName(string $specifier): bool
    {
        return preg_match('/^(?:\.{1,2}\/|\/|[A-Za-z]:\\\\|~\/|@\/)/', $specifier) !== 1 && $specifier !== "." && $specifier !== "..";

    }//end isPackageName()


    // ------------------------------------------------------------------ helpers


    /**
     * The first line after a given one that matches a pattern, within the context window.
     *
     * @param string[] $lines   The log lines.
     * @param int      $index   The line to start after.
     * @param string   $pattern The pattern; its first group is returned.
     *
     * @return string|null
     */
    private function firstLineAfter(array $lines, int $index, string $pattern): ?string
    {
        $last = min((count($lines) - 1), ($index + self::CONTEXT_LINES));
        for ($i = ($index + 1); $i <= $last; $i++) {
            if (preg_match($pattern, $lines[$i], $match) === 1) {
                return $match[1];
            }
        }

        return null;

    }//end firstLineAfter()


    /**
     * A line and the ones after it, without GitHub Actions' own markers.
     *
     * @param string[] $lines The log lines.
     * @param int      $index The first line.
     *
     * @return string[]
     */
    private function context(array $lines, int $index): array
    {
        $excerpt = [];
        foreach (array_slice($lines, $index, (self::CONTEXT_LINES + 1)) as $line) {
            if (str_starts_with($line, "##[") === true) {
                break;
            }

            $excerpt[] = $line;
        }

        return $this->limit($this->trimBlankLines($excerpt));

    }//end context()


    /**
     * Drops the blank lines at both ends.
     *
     * @param string[] $lines The lines.
     *
     * @return string[]
     */
    private function trimBlankLines(array $lines): array
    {
        while (empty($lines) === false && trim(reset($lines)) === "") {
            array_shift($lines);
        }

        while (empty($lines) === false && trim(end($lines)) === "") {
            array_pop($lines);
        }

        return array_values($lines);

    }//end trimBlankLines()


    /**
     * Keeps at most EXCERPT_LIMIT lines, saying how many were left out.
     *
     * @param string[] $lines The lines.
     *
     * @return string[]
     */
    private function limit(array $lines): array
    {
        if (count($lines) <= self::EXCERPT_LIMIT) {
            return $lines;
        }

        $kept   = array_slice($lines, 0, self::EXCERPT_LIMIT);
        $kept[] = sprintf("… %d more line(s)", (count($lines) - self::EXCERPT_LIMIT));

        return $kept;

    }//end limit()


    /**
     * A value from the log, as inline code: shortened, and without backticks that would end it early.
     *
     * @param string $value The value.
     *
     * @return string
     */
    private function code(string $value): string
    {
        $value = str_replace("`", "'", trim($value));
        if (mb_strlen($value) > self::VALUE_LIMIT) {
            $value = mb_substr($value, 0, self::VALUE_LIMIT)."…";
        }

        return "`{$value}`";

    }//end code()


}//end class
