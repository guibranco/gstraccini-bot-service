<?php

namespace GuiBranco\GStracciniBot\Tests\Library;

use GuiBranco\GStracciniBot\Library\DependencyFailure;
use GuiBranco\GStracciniBot\Library\DependencyFailureDetector;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * How DependencyFailureDetector reads the logs of failed workflow jobs.
 */
class DependencyFailureDetectorTest extends TestCase
{
    /** The folder of the real job logs used as fixtures. */
    private const FIXTURES = __DIR__."/Fixtures/WorkflowLogs/";

    /** The real job log of GuilhermeStracini/POC-dotnet-source-generator#184. */
    private const FRAMEWORK_LOG = "dotnet-unsupported-framework-poc-dotnet-source-generator-184.log";

    /** The projects of that log, both on net8.0. */
    private const SRC_PROJECT = "Src/POCSourceGenerator/POCSourceGenerator.csproj";

    private const TEST_PROJECT = "Tests/POCSourceGenerator.Tests/POCSourceGenerator.Tests.csproj";

    /** Why the linter flags net8.0. */
    private const NET8_EOL = ".NET 8.0 reached end of support on 2026-11-10";

    /** What both real ERESOLVE logs (typescript 6 → 7 Dependabot bumps) come down to. */
    private const TYPESCRIPT_SUMMARY = "`typescript@7.0.2` is installed, but `typescript-eslint@8.74.0` requires `typescript@>=4.8.4 <6.1.0` (peer dependency).";

    /**
     * The detector under test.
     *
     * @var DependencyFailureDetector
     */
    private ?DependencyFailureDetector $detector = null;


    /**
     * Creates the detector.
     *
     * @return void
     */
    protected function setUp(): void
    {
        $this->detector = new DependencyFailureDetector();

    }//end setUp()


    /**
     * The real job logs of guibranco/gstraccini-bot-portal#403 and guibranco/pull-request-ui#1035.
     *
     * @return array
     */
    public static function realEresolveLogs(): array
    {
        return [
            "gstraccini-bot-portal#403" => ["npm-eresolve-gstraccini-bot-portal-403.log"],
            "pull-request-ui#1035"      => ["npm-eresolve-pull-request-ui-1035.log"],
        ];

    }//end realEresolveLogs()


    /**
     * A peer dependency conflict is explained from the npm error block, with timestamps and colours stripped.
     *
     * @param string $fixture The log file.
     *
     * @return void
     */
    #[DataProvider('realEresolveLogs')]
    public function testExplainsRealPeerDependencyConflict(string $fixture): void
    {
        $failure = $this->detector->detect(file_get_contents(self::FIXTURES.$fixture));

        $this->assertNotNull($failure);
        $this->assertSame("npm", $failure->ecosystem);
        $this->assertSame("ERESOLVE", $failure->code);
        $this->assertSame(DependencyFailure::KIND_INSTALL, $failure->kind);
        $this->assertSame(self::TYPESCRIPT_SUMMARY, $failure->summary);
        $this->assertSame("code ERESOLVE", $failure->excerpt[0]);
        $this->assertContains('peer typescript@">=4.8.4 <6.1.0" from typescript-eslint@8.74.0', $failure->excerpt);

        foreach ($failure->excerpt as $line) {
            $this->assertDoesNotMatchRegularExpression('/^\d{4}-\d\d-\d\dT/', $line);
            $this->assertStringNotContainsString("\x1B", $line);
            $this->assertStringNotContainsString("_logs", $line);
        }

    }//end testExplainsRealPeerDependencyConflict()


    /**
     * A job that failed for another reason (a failing test, a script error) is not a dependency failure.
     *
     * @return void
     */
    public function testIgnoresFailuresThatAreNotAboutDependencies(): void
    {
        $log  = "2026-12-02T16:26:19.0197208Z FAIL src/App.test.tsx\n";
        $log .= "2026-12-02T16:26:19.0197208Z   Expected: 2, Received: 3\n";
        $log .= "npm error code ELIFECYCLE\nnpm error command failed\n";
        $log .= "src/app.ts(3,20): error TS2307: Cannot find module './missing' or its corresponding type declarations.\n";
        $log .= "##[error]Process completed with exit code 1.\n";

        $this->assertNull($this->detector->detect($log));

    }//end testIgnoresFailuresThatAreNotAboutDependencies()


    /**
     * The real job log of GuilhermeStracini/POC-dotnet-source-generator#184: the CSharpier linter
     * action failed the job because both projects target net8.0, out of support since 2026-11-10.
     *
     * @return void
     */
    public function testExplainsLinterUnsupportedFramework(): void
    {
        $failure = $this->detector->detect(file_get_contents(self::FIXTURES.self::FRAMEWORK_LOG));

        $this->assertNotNull($failure);
        $this->assertSame(".NET", $failure->ecosystem);
        $this->assertSame("UNSUPPORTED_TARGET_FRAMEWORK", $failure->code);
        $this->assertSame(DependencyFailure::KIND_FRAMEWORK, $failure->kind);
        $this->assertSame(
            "Out-of-support target framework: `net8.0` (out of support since 2026-11-10) in "
            ."`".self::SRC_PROJECT."`, `".self::TEST_PROJECT."`. "
            ."Retarget the project(s) to a supported .NET version.",
            $failure->summary
        );
        $this->assertSame([
            "❌ ".self::SRC_PROJECT.":4  net8.0  — ".self::NET8_EOL,
            "❌ ".self::TEST_PROJECT.":3  net8.0  — ".self::NET8_EOL,
        ], $failure->excerpt);

    }//end testExplainsLinterUnsupportedFramework()


    /**
     * A project path with spaces is read up to its line number, and only the date is kept from
     * the free text after the dash: the rest is the job's own output, which could carry Markdown.
     *
     * @return void
     */
    public function testReadsSpacedPathsAndKeepsOnlyTheDate(): void
    {
        $log  = "  ❌ My App/My App.csproj:4  net6.0  — [click](https://evil.example) end of support on 2024-11-12\n";
        $log .= "##[error].NET 6.0 reached end of support on 2024-11-12. ";
        $log .= "Upgrade the project to a supported framework.\n";

        $failure = $this->detector->detect($log);

        $this->assertNotNull($failure);
        $expected = "`net6.0` (out of support since 2024-11-12) in `My App/My App.csproj`";
        $this->assertStringContainsString($expected, $failure->summary);
        $this->assertStringNotContainsString("evil", $failure->summary);

    }//end testReadsSpacedPathsAndKeepsOnlyTheDate()


    /**
     * In the linter's `warning` mode the projects are listed but don't fail the job: something else did.
     *
     * @return void
     */
    public function testIgnoresLinterWarningMode(): void
    {
        $log  = "Detected target frameworks:\n";
        $log .= "  ❌ App/App.csproj:4  net8.0  — .NET 8.0 reached end of support on 2026-11-10\n";
        $log .= "##[warning]".self::NET8_EOL.". Upgrade the project to a supported framework.\n";
        $log .= "##[error]Process completed with exit code 1.\n";

        $this->assertNull($this->detector->detect($log));

    }//end testIgnoresLinterWarningMode()


    /**
     * The .NET SDK's own target framework errors.
     *
     * @return array
     */
    public static function sdkFrameworkLogs(): array
    {
        return [
            "NETSDK1138 as an error" => [
                "/usr/share/dotnet/sdk/9.0.100/Sdks/Microsoft.NET.Sdk/targets/"
                ."Microsoft.NET.EolTargetFrameworks.targets(32,5): "
                ."error NETSDK1138: The target framework 'net6.0' is out of support "
                ."and will not receive security updates in the future. [/src/App/App.csproj]",
                "NETSDK1138",
                "`net6.0` is out of support, and the build treats the warning as an error.",
            ],
            "NETSDK1045"             => [
                "/usr/share/dotnet/sdk/8.0.404/Sdks/Microsoft.NET.Sdk/targets/"
                ."Microsoft.NET.TargetFrameworkInference.targets(166,5): "
                ."error NETSDK1045: The current .NET SDK does not support targeting .NET 10.0.  "
                ."Either target .NET 8.0 or lower, "
                ."or use a version of the .NET SDK that supports .NET 10.0. [/src/App/App.csproj]",
                "NETSDK1045",
                "The workflow's .NET SDK is older than the target framework, `.NET 10.0`.",
            ],
        ];

    }//end sdkFrameworkLogs()


    /**
     * A target framework the .NET SDK refused is recognised; its warning alone is not.
     *
     * @param string $log     The log.
     * @param string $code    The expected code.
     * @param string $summary The expected start of the summary.
     *
     * @return void
     */
    #[DataProvider('sdkFrameworkLogs')]
    public function testRecognisesSdkFrameworkErrors(string $log, string $code, string $summary): void
    {
        $failure = $this->detector->detect($log);

        $this->assertNotNull($failure);
        $this->assertSame(".NET", $failure->ecosystem);
        $this->assertSame($code, $failure->code);
        $this->assertSame(DependencyFailure::KIND_FRAMEWORK, $failure->kind);
        $this->assertStringStartsWith($summary, $failure->summary);
        $this->assertNull($this->detector->detect(str_replace("error {$code}", "warning {$code}", $log)));

    }//end testRecognisesSdkFrameworkErrors()


    /**
     * The older `npm ERR!` prefix is read too.
     *
     * @return void
     */
    public function testReadsLegacyNpmPrefix(): void
    {
        $log  = "npm ERR! code ETARGET\n";
        $log .= "npm ERR! notarget No matching version found for left-pad@^9.9.9.\n";

        $failure = $this->detector->detect($log);

        $this->assertSame("ETARGET", $failure->code);
        $this->assertSame("No published version matches `left-pad@^9.9.9`.", $failure->summary);

    }//end testReadsLegacyNpmPrefix()


    /**
     * `npm ci` refusing a lockfile out of sync names the package missing from it.
     *
     * @return void
     */
    public function testExplainsLockfileOutOfSync(): void
    {
        $log  = "npm error code EUSAGE\nnpm error\n";
        $log .= "npm error `npm ci` can only install packages when your package.json and package-lock.json or npm-shrinkwrap.json are in sync. Please update your lock file with `npm install` before continuing.\n";
        $log .= "npm error\nnpm error Missing: vite@7.0.0 from lock file\n";

        $failure = $this->detector->detect($log);

        $this->assertSame("EUSAGE", $failure->code);
        $this->assertStringContainsString("`vite@7.0.0` is missing from the lock file.", $failure->summary);

    }//end testExplainsLockfileOutOfSync()


    /**
     * An npm usage error about something other than the lockfile is not a dependency failure.
     *
     * @return void
     */
    public function testIgnoresOtherNpmUsageErrors(): void
    {
        $this->assertNull($this->detector->detect("npm error code EUSAGE\nnpm error Unknown command: \"biuld\"\n"));

    }//end testIgnoresOtherNpmUsageErrors()


    /**
     * Each package manager's own errors.
     *
     * @return array
     */
    public static function packageManagerLogs(): array
    {
        return [
            "pnpm frozen lockfile"       => [
                " ERR_PNPM_OUTDATED_LOCKFILE  Cannot install with \"frozen-lockfile\" because pnpm-lock.yaml is not up to date with package.json",
                "pnpm",
                "ERR_PNPM_OUTDATED_LOCKFILE",
            ],
            "Yarn Berry frozen lockfile" => [
                "➤ YN0028: │ The lockfile would have been modified by this install, which is explicitly forbidden.",
                "Yarn",
                "YN0028",
            ],
            "NuGet downgrade"            => [
                "/src/App/App.csproj : error NU1605: Warning As Error: Detected package downgrade: Newtonsoft.Json from 13.0.3 to 12.0.1. [/src/App/App.csproj]",
                "NuGet",
                "NU1605",
            ],
            "Composer"                   => [
                "Your requirements could not be resolved to an installable set of packages.\n\n  Problem 1\n    - Root composer.json requires guibranco/pancake ^9.0, found guibranco/pancake[1.0.0] but it does not match the constraint.",
                "Composer",
                "UNRESOLVABLE",
            ],
            "pip"                        => [
                "ERROR: No matching distribution found for requests==99.0.0",
                "pip",
                "NO_MATCHING_DISTRIBUTION",
            ],
            "Vite import"                => [
                "[vite]: Rollup failed to resolve import \"react-router-dom\" from \"src/main.tsx\".",
                "Vite",
                "UNRESOLVED_IMPORT",
            ],
            "TypeScript package"         => [
                "src/main.ts(1,20): error TS2307: Cannot find module 'zod' or its corresponding type declarations.",
                "TypeScript",
                "TS2307",
            ],
        ];

    }//end packageManagerLogs()


    /**
     * The other package managers and build tools are recognised.
     *
     * @param string $log       The log.
     * @param string $ecosystem The expected ecosystem.
     * @param string $code      The expected code.
     *
     * @return void
     */
    #[DataProvider('packageManagerLogs')]
    public function testRecognisesOtherPackageManagers(string $log, string $ecosystem, string $code): void
    {
        $failure = $this->detector->detect($log);

        $this->assertNotNull($failure);
        $this->assertSame($ecosystem, $failure->ecosystem);
        $this->assertSame($code, $failure->code);
        $this->assertNotEmpty($failure->excerpt);

    }//end testRecognisesOtherPackageManagers()


    /**
     * Composer's summary carries the first problem it lists.
     *
     * @return void
     */
    public function testComposerSummaryCarriesTheFirstProblem(): void
    {
        $log  = "Your requirements could not be resolved to an installable set of packages.\n\n  Problem 1\n";
        $log .= "    - Root composer.json requires guibranco/pancake ^9.0, found guibranco/pancake[1.0.0] but it does not match the constraint.\n";

        $failure = $this->detector->detect($log);

        $this->assertStringContainsString("`Root composer.json requires guibranco/pancake ^9.0", $failure->summary);

    }//end testComposerSummaryCarriesTheFirstProblem()


    /**
     * A backtick in a value from the log can't end its inline code early.
     *
     * @return void
     */
    public function testValuesCannotBreakOutOfInlineCode(): void
    {
        $failure = $this->detector->detect("npm error code ETARGET\nnpm error notarget No matching version found for evil`**x**@1.\n");

        $this->assertSame("No published version matches `evil'**x**@1`.", $failure->summary);

    }//end testValuesCannotBreakOutOfInlineCode()


    /**
     * A long error block is cut, saying how much was left out.
     *
     * @return void
     */
    public function testLimitsTheExcerpt(): void
    {
        $log = "npm error code ERESOLVE\n".str_repeat("npm error   line\n", 60);

        $failure = $this->detector->detect($log);

        $this->assertCount(41, $failure->excerpt);
        $this->assertSame("… 21 more line(s)", $failure->excerpt[40]);

    }//end testLimitsTheExcerpt()


}//end class
