<?php

namespace GuiBranco\GStracciniBot\Library;

/**
 * A dependency problem found in the log of a failed workflow job: which
 * package manager reported it, its error code, a one-line explanation and
 * the lines of the log that show it.
 */
class DependencyFailure
{
    /** The packages could not be installed (resolution, lockfile, missing version). */
    public const KIND_INSTALL = "install";

    /** The packages were installed, but the build or the tests could not load one. */
    public const KIND_BUILD = "build";

    /** A project targets a framework the build can't or won't use (out of support, or newer than the SDK). */
    public const KIND_FRAMEWORK = "framework";


    /**
     * Creates the finding.
     *
     * @param string   $ecosystem The package manager or tool, e.g. "npm", "NuGet", "TypeScript".
     * @param string   $code      The error code it reported, e.g. "ERESOLVE", "NU1605".
     * @param string   $kind      One of the KIND_* constants.
     * @param string   $summary   A one-line, Markdown explanation of the problem.
     * @param string[] $excerpt   The relevant log lines, cleaned of timestamps and colours.
     */
    public function __construct(
        public readonly string $ecosystem,
        public readonly string $code,
        public readonly string $kind,
        public readonly string $summary,
        public readonly array $excerpt
    ) {

    }//end __construct()


}//end class
