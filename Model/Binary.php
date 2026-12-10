<?php
declare(strict_types=1);

namespace Storeframe\Rustprism\Model;

use Magento\Framework\Component\ComponentRegistrar;

/**
 * The rustprism binaries shipped inside this module: bin/rustprism-x86_64 and bin/rustprism-aarch64, builds
 * of the same source against glibc (2.34 or newer on the host), each with its own .sha256. The host's
 * architecture picks one. The module accepts exactly the version it ships with, and only when the chosen
 * file's sha256 equals its pin. Any problem is reported as text and the caller does nothing with the
 * program: no copy is made, and a resized picture is drawn by the framework.
 *
 * The pin shows a damaged file or a build that does not belong to this module release. It is no
 * protection against someone who can write the module's folder: that someone can write the pin too.
 *
 * The check (the hash and a start of the program for its version) is done once per process, the first
 * time it is needed.
 */
class Binary
{
    /** `rustprism --version` output this module release accepts. */
    public const ACCEPTED_VERSION = 'rustprism 0.5.1';

    /** Seconds the program may take to print its version. */
    private const VERSION_LIMIT = 5.0;

    /**
     * Seconds a list of copies may take when the caller names no limit: a base and a part per copy.
     * An AVIF of a very large original takes minutes on one thread.
     */
    private const CONVERT_LIMIT = 120.0;
    private const CONVERT_LIMIT_PER_COPY = 60.0;

    /**
     * Seconds a list of sizes may take on the command line (the resize command, a queue consumer): a
     * base and a part per size. Generous, because nobody waits and a stopped run is drawn again in PHP.
     */
    private const DRAW_LIMIT = 60.0;
    private const DRAW_LIMIT_PER_SIZE = 5.0;

    /**
     * Seconds a list of sizes may take while a web request waits for a missing picture: a base, a part
     * per size, and a ceiling that holds whatever the number of sizes. The ceiling is the longest a
     * hung program can hold a PHP worker before PHP draws the pictures itself. PHP's own
     * max_execution_time does not count the time spent waiting for a program, so this limit is the
     * only one.
     */
    private const DRAW_REQUEST_LIMIT = 5.0;
    private const DRAW_REQUEST_LIMIT_PER_SIZE = 0.5;
    private const DRAW_REQUEST_LIMIT_MOST = 20.0;

    /**
     * An original with more pixels than this is refused by the program, so that one huge upload cannot
     * use up the memory of a small server.
     */
    public const MAX_SOURCE_PIXELS = 25_000_000;

    /** Where the system's `nice` is looked for; it starts the program with the lowest priority. */
    private const NICE_FILES = ['/usr/bin/nice', '/bin/nice'];

    /**
     * @var string
     */
    private readonly string $machine;

    /**
     * @var bool whether the check was done in this process
     */
    private bool $checked = false;

    /**
     * @var string|null what the check found
     */
    private ?string $checkedProblem = null;

    /**
     * @var int the process id of the program started last; 0 when it was not started
     */
    private int $lastPid = 0;

    /**
     * @param ComponentRegistrar $componentRegistrar
     * @param string|null $machine `php_uname('m')` of the host; a value is for tests
     * @param list<string>|null $niceFiles where `nice` is looked for instead of the usual places; for tests
     * @param float|null $drawTimeout seconds a list of sizes may take instead of drawLimit(); for tests
     */
    public function __construct(
        private readonly ComponentRegistrar $componentRegistrar,
        ?string $machine = null,
        private readonly ?array $niceFiles = null,
        private readonly ?float $drawTimeout = null
    ) {
        $this->machine = $machine ?? php_uname('m');
    }

    /**
     * The shipped build for this host.
     *
     * 'x86_64' (x86_64, amd64) or 'aarch64' (aarch64, arm64); null for any other architecture.
     *
     * @return string|null
     */
    public function architecture(): ?string
    {
        return match (strtolower($this->machine)) {
            'x86_64', 'amd64' => 'x86_64',
            'aarch64', 'arm64' => 'aarch64',
            default => null,
        };
    }

    /**
     * Path of the shipped binary for this host's architecture.
     *
     * @return string
     */
    public function path(): string
    {
        return $this->componentRegistrar->getPath(ComponentRegistrar::MODULE, 'Storeframe_Rustprism')
            . '/bin/rustprism-' . ($this->architecture() ?? 'unsupported');
    }

    /**
     * Null when the binary is usable; otherwise why not. Checked once per process.
     *
     * @return string|null
     */
    public function problem(): ?string
    {
        if (!$this->checked) {
            $this->checkedProblem = $this->startProblem() ?? $this->fullCheck();
            $this->checked = true;
        }
        return $this->checkedProblem;
    }

    /**
     * The hash against the pin and the program's own version; null when both are right.
     *
     * @return string|null
     */
    private function fullCheck(): ?string
    {
        $problem = $this->fileProblem();
        if ($problem !== null) {
            return $problem;
        }
        $version = $this->askVersion();
        if ($version !== self::ACCEPTED_VERSION) {
            return sprintf('binary version "%s" is not the accepted "%s"', (string) $version, self::ACCEPTED_VERSION);
        }
        return null;
    }

    /**
     * Null when this PHP can start a program; otherwise why not.
     *
     * @return string|null
     */
    private function startProblem(): ?string
    {
        $disabled = array_map('trim', explode(',', strtolower((string) ini_get('disable_functions'))));
        foreach (['proc_open', 'proc_get_status', 'proc_terminate', 'proc_close'] as $function) {
            if (!function_exists($function) || in_array($function, $disabled, true)) {
                return 'PHP cannot start a program: ' . $function . ' is disabled';
            }
        }
        return null;
    }

    /**
     * Null when there is a build for this host and it is an executable file; otherwise why not.
     *
     * @return string|null
     */
    private function presenceProblem(): ?string
    {
        if ($this->architecture() === null) {
            return sprintf('no rustprism build for architecture "%s" (supported: x86_64, aarch64)', $this->machine);
        }
        $bin = $this->path();
        clearstatcache(true, $bin);
        // phpcs:ignore Magento2.Functions.DiscouragedFunction -- the module's own file, by its absolute path
        if (!is_file($bin)) {
            return 'binary missing: ' . $bin;
        }
        // phpcs:ignore Magento2.Functions.DiscouragedFunction -- the filesystem driver cannot ask this
        if (!is_executable($bin)) {
            return 'binary not executable: ' . $bin;
        }
        return null;
    }

    /**
     * Null when the file may be run: it is there, executable and equal to its sha256 pin; otherwise why not.
     *
     * @return string|null
     */
    private function fileProblem(): ?string
    {
        $problem = $this->presenceProblem();
        if ($problem !== null) {
            return $problem;
        }
        $arch = (string) $this->architecture();
        $bin = $this->path();
        $pinFile = $bin . '.sha256';
        clearstatcache(true, $pinFile);
        // phpcs:ignore Magento2.Functions.DiscouragedFunction -- the module's own file, by its absolute path
        $content = is_file($pinFile) ? (string) file_get_contents($pinFile) : '';
        $pin = strtolower(trim((string) strtok($content, " \n")));
        if (!preg_match('/^[0-9a-f]{64}$/', $pin)) {
            return sprintf('bin/rustprism-%s.sha256 missing or invalid', $arch);
        }
        $actual = hash_file('sha256', $bin);
        if (!is_string($actual) || !hash_equals($pin, $actual)) {
            return sprintf('binary sha256 differs from bin/rustprism-%s.sha256', $arch);
        }
        return null;
    }

    /**
     * The `rustprism --version` output of the binary; null when it may not be run or it fails.
     *
     * It may not be run when no build fits, it is missing, not executable or differs from its pin.
     *
     * @return string|null
     */
    public function version(): ?string
    {
        return ($this->startProblem() ?? $this->fileProblem()) === null ? $this->askVersion() : null;
    }

    /**
     * Runs the binary for its version; the caller has checked the file.
     *
     * @return string|null
     */
    private function askVersion(): ?string
    {
        $r = $this->run(['--version'], self::VERSION_LIMIT);
        return $r['exit'] === 0 ? trim($r['stdout']) : null;
    }

    /**
     * Seconds a list of that many copies may take when the caller names no limit.
     *
     * @param int $copies
     * @return float
     */
    public function convertLimit(int $copies): float
    {
        return self::CONVERT_LIMIT + self::CONVERT_LIMIT_PER_COPY * $copies;
    }

    /**
     * Hands a list of copies to the binary's `convert` mode (no shell) and returns what it answered.
     *
     * $jobs is the program's job list for copies: one entry per copy with `source`, `target`, `format`
     * and its options. $threads 0 lets the program use every core. $limit is the seconds the list may
     * take; null for convertLimit(). With $lowPriority the program is started through the system's
     * `nice` at the lowest priority when that is installed, and as usual when it is not: `nice`
     * replaces itself with the program, so the process that is watched and stopped is the program.
     * `started` says whether the program was started at all: when it is false, nothing was tried and
     * `stderr` holds why. `timed_out` says that the program was stopped because the limit was reached,
     * which says nothing about the pictures of the list; a program that ended by itself, however badly,
     * has it false. A binary with a problem (problem()) is not run. The program gets the cap on the
     * pixels of an original (MAX_SOURCE_PIXELS).
     *
     * @param array $jobs
     * @param int $threads
     * @param float|null $limit
     * @param bool $lowPriority
     * @return array{exit:int, stdout:string, stderr:string, seconds:float, started:bool, timed_out:bool}
     */
    public function convert(array $jobs, int $threads = 0, ?float $limit = null, bool $lowPriority = false): array
    {
        $problem = $this->problem();
        if ($problem !== null) {
            return $this->notStarted($problem);
        }
        $input = json_encode(['jobs' => array_values($jobs)], JSON_UNESCAPED_SLASHES);
        if (!is_string($input)) {
            return $this->notStarted('the job list cannot be written as JSON: ' . json_last_error_msg());
        }
        $args = ['convert', '--max-source-pixels', (string) self::MAX_SOURCE_PIXELS];
        if ($threads > 0) {
            array_push($args, '--threads', (string) $threads);
        }
        return $this->run($args, $limit ?? $this->convertLimit(count($jobs)), $input, $this->nice($lowPriority));
    }

    /**
     * Seconds a list of that many sizes may take.
     *
     * @param int $sizes
     * @param bool $request whether a web request waits for the pictures
     * @return float
     */
    public function drawLimit(int $sizes, bool $request): float
    {
        if ($request) {
            return min(
                self::DRAW_REQUEST_LIMIT_MOST,
                self::DRAW_REQUEST_LIMIT + self::DRAW_REQUEST_LIMIT_PER_SIZE * $sizes
            );
        }
        return self::DRAW_LIMIT + self::DRAW_LIMIT_PER_SIZE * $sizes;
    }

    /**
     * Hands a list of sizes to the binary's `draw` mode (no shell) and returns what it answered.
     *
     * $jobs is the program's job list for resized pictures: one entry per original with `source` and
     * its `sizes`. $threads 0 lets the program use every core. $maxSourcePixels lowers the cap on the
     * pixels of an original below MAX_SOURCE_PIXELS (Model/SourceLimit); it never raises it. $request
     * says a web request waits, which shortens the time limit (drawLimit()). The answer is the one of
     * convert(). The targets are in folders nobody tidies, so the temporary files of a run that was
     * stopped or ended badly are removed here.
     *
     * @param array $jobs
     * @param int $threads
     * @param int|null $maxSourcePixels
     * @param bool $request
     * @return array{exit:int, stdout:string, stderr:string, seconds:float, started:bool, timed_out:bool}
     */
    public function draw(array $jobs, int $threads = 0, ?int $maxSourcePixels = null, bool $request = false): array
    {
        $problem = $this->problem();
        if ($problem !== null) {
            return $this->notStarted($problem);
        }
        $cap = min(self::MAX_SOURCE_PIXELS, $maxSourcePixels ?? self::MAX_SOURCE_PIXELS);
        if ($cap < 1) {
            return $this->notStarted('no original is small enough for the memory PHP has left');
        }
        $jobs = array_values($jobs);
        $input = json_encode(['jobs' => $jobs], JSON_UNESCAPED_SLASHES);
        if (!is_string($input)) {
            return $this->notStarted('the job list cannot be written as JSON: ' . json_last_error_msg());
        }
        $targets = [];
        foreach ($jobs as $job) {
            foreach ($job['sizes'] ?? [] as $size) {
                $targets[] = (string) ($size['target'] ?? '');
            }
        }
        $args = ['draw', '--max-source-pixels', (string) $cap];
        if ($threads > 0) {
            array_push($args, '--threads', (string) $threads);
        }
        $answer = $this->run($args, $this->drawTimeout ?? $this->drawLimit(count($targets), $request), $input);
        if ($answer['started'] && $answer['exit'] !== 0) {
            $this->removeLeftovers($targets, $this->lastPid);
        }
        return $answer;
    }

    /**
     * Removes the temporary files a run of the program left in the target folders.
     *
     * The program writes a picture as `.<target name>.<its process id>-<number>.tmp` next to the target
     * and renames it when it is complete. Only names of exactly that form, for a target of this job
     * list and with the process id of this run, are removed; nothing else in the folders is touched.
     *
     * @param list<string> $targets the files the job list asked for
     * @param int $pid the process id the program ran under
     * @return void
     */
    private function removeLeftovers(array $targets, int $pid): void
    {
        $prefixes = [];
        // phpcs:disable Magento2.Functions.DiscouragedFunction -- local folders the program just wrote into
        foreach ($pid > 0 ? $targets : [] as $target) {
            if ($target !== '') {
                $prefixes[dirname($target)][] = '.' . basename($target) . '.' . $pid . '-';
            }
        }
        // phpcs:disable Generic.PHP.NoSilencedErrors -- a folder or file that is gone has nothing to remove
        foreach ($prefixes as $folder => $names) {
            foreach (@scandir($folder) ?: [] as $entry) {
                if ($this->leftover($entry, $names) && is_file($folder . '/' . $entry)) {
                    @unlink($folder . '/' . $entry);
                }
            }
        }
        // phpcs:enable Magento2.Functions.DiscouragedFunction, Generic.PHP.NoSilencedErrors
    }

    /**
     * Whether a file name is one of the given beginnings followed by a number and `.tmp`.
     *
     * @param string $name
     * @param list<string> $prefixes
     * @return bool
     */
    private function leftover(string $name, array $prefixes): bool
    {
        foreach ($prefixes as $prefix) {
            if (str_starts_with($name, $prefix) && preg_match('/^\d+\.tmp$/', substr($name, strlen($prefix)))) {
                return true;
            }
        }
        return false;
    }

    /**
     * What is put in front of the program to start it with the lowest priority.
     *
     * Nothing when that is not wanted or the system has no `nice`.
     *
     * @param bool $lowPriority
     * @return list<string>
     */
    private function nice(bool $lowPriority): array
    {
        foreach ($lowPriority ? ($this->niceFiles ?? self::NICE_FILES) : [] as $file) {
            // phpcs:ignore Magento2.Functions.DiscouragedFunction -- a system program; the driver cannot ask this
            if (is_file($file) && is_executable($file)) {
                return [$file, '-n', '19'];
            }
        }
        return [];
    }

    /**
     * The answer when the program was not started.
     *
     * @param string $why
     * @return array{exit:int, stdout:string, stderr:string, seconds:float, started:bool, timed_out:bool}
     */
    private function notStarted(string $why): array
    {
        return ['exit' => -1, 'stdout' => '', 'stderr' => $why, 'seconds' => 0.0, 'started' => false,
            'timed_out' => false];
    }

    /**
     * Runs the binary with the given arguments (no shell) and collects its output.
     *
     * The input, when given, is put in an unnamed temporary file that becomes the program's standard
     * input, so a program that never reads cannot block this process. Nothing is thrown from here:
     * whatever goes wrong is an answer with exit -1 and the reason.
     *
     * @param list<string> $args
     * @param float $timeout
     * @param string|null $input
     * @param list<string> $starter a program and its arguments that start the binary in their place
     * @return array{exit:int, stdout:string, stderr:string, seconds:float, started:bool, timed_out:bool}
     */
    private function run(array $args, float $timeout, ?string $input = null, array $starter = []): array
    {
        $this->lastPid = 0;
        $problem = $this->startProblem();
        if ($problem !== null) {
            return $this->notStarted($problem);
        }
        try {
            return $this->start($args, $timeout, $input, $starter);
        } catch (\Throwable $e) {
            return $this->notStarted('the program could not be run: ' . $e->getMessage());
        }
    }

    /**
     * Starts the binary and waits for it; see run().
     *
     * @param list<string> $args
     * @param float $timeout
     * @param string|null $input
     * @param list<string> $starter
     * @return array{exit:int, stdout:string, stderr:string, seconds:float, started:bool, timed_out:bool}
     */
    private function start(array $args, float $timeout, ?string $input, array $starter = []): array
    {
        $start = microtime(true);
        // phpcs:ignore Magento2.Functions.DiscouragedFunction -- the module's own file, by its absolute path
        if (!is_file($this->path())) {
            return $this->notStarted('binary missing: ' . $this->path());
        }
        $stdin = $this->standardInput($input);
        if ($stdin === null) {
            return $this->notStarted('job list could not be handed over');
        }
        $spec = [0 => $stdin, 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        // phpcs:ignore Magento2.Security.InsecureFunction -- the module's own pinned binary, argument list, no shell
        $proc = proc_open([...$starter, $this->path(), ...$args], $spec, $pipes);
        if (!is_resource($proc)) {
            return $this->notStarted('proc_open failed');
        }
        // phpcs:ignore Magento2.Security.InsecureFunction -- status of the process started above
        $this->lastPid = (int) proc_get_status($proc)['pid'];
        try {
            $answer = $this->watch($proc, $pipes[1], $pipes[2], $start + $timeout);
        } finally {
            // phpcs:ignore Magento2.Security.InsecureFunction -- status of the process started above
            if (proc_get_status($proc)['running']) {
                // left early (an error): stop it, or proc_close() would wait for it
                // phpcs:ignore Magento2.Security.InsecureFunction -- stops the process started above
                proc_terminate($proc, 9);
            }
            // phpcs:disable Magento2.Functions.DiscouragedFunction -- pipes of the process, no files of a driver
            fclose($pipes[1]);
            fclose($pipes[2]);
            // phpcs:enable Magento2.Functions.DiscouragedFunction
            // phpcs:ignore Magento2.Security.InsecureFunction -- releases the process started above
            proc_close($proc);
        }
        if ($answer['timed_out']) {
            $answer['stderr'] = trim($answer['stderr'] . "\nstopped after " . round($timeout, 1) . ' s');
        }
        return $answer + ['seconds' => microtime(true) - $start, 'started' => true];
    }

    /**
     * What becomes the program's standard input.
     *
     * Nothing to read, or an unnamed temporary file that holds the input; null when that file could not
     * be written.
     *
     * @param string|null $input
     * @return resource|array{0:string, 1:string, 2:string}|null
     */
    private function standardInput(?string $input)
    {
        if ($input === null) {
            return ['file', '/dev/null', 'r'];
        }
        $file = tmpfile();
        // phpcs:ignore Magento2.Functions.DiscouragedFunction -- an unnamed temporary file, no path for a driver
        if ($file === false || fwrite($file, $input) !== strlen($input) || !rewind($file)) {
            return null;
        }
        return $file;
    }

    /**
     * Collects what a started program writes until it ends, and stops it when its time is up.
     *
     * @param resource $proc the process
     * @param resource $stdout the pipe of its standard output
     * @param resource $stderr the pipe of its standard error
     * @param float $until the time (microtime) at which it is stopped
     * @return array{exit:int, stdout:string, stderr:string, timed_out:bool}
     */
    private function watch($proc, $stdout, $stderr, float $until): array
    {
        $answer = ['exit' => -1, 'stdout' => '', 'stderr' => '', 'timed_out' => false];
        // phpcs:disable Magento2.Functions.DiscouragedFunction -- pipes of the process, no files of a driver
        // phpcs:disable Magento2.Exceptions.TryProcessSystemResources -- the caller's try closes the pipes
        stream_set_blocking($stdout, false);
        stream_set_blocking($stderr, false);
        while (true) {
            $read = [$stdout, $stderr];
            $w = null;
            $e = null;
            $wait = max(0.0, min(1.0, $until - microtime(true)));
            // phpcs:ignore Generic.PHP.NoSilencedErrors -- a signal may interrupt the wait; false is handled
            if (@stream_select($read, $w, $e, (int) $wait, (int) (($wait - (int) $wait) * 1e6)) !== false) {
                foreach ($read as $pipe) {
                    $answer[$pipe === $stdout ? 'stdout' : 'stderr'] .= (string) fread($pipe, 65536);
                }
            }
            // phpcs:ignore Magento2.Security.InsecureFunction -- status of the process started by the caller
            $status = proc_get_status($proc);
            if (!$status['running']) {
                $answer['exit'] = (int) $status['exitcode'];
                $answer['stdout'] .= (string) stream_get_contents($stdout);
                $answer['stderr'] .= (string) stream_get_contents($stderr);
                return $answer;
            }
            if (microtime(true) >= $until) {
                // phpcs:ignore Magento2.Security.InsecureFunction -- stops the process after its time limit
                proc_terminate($proc, 9);
                $answer['timed_out'] = true;
                return $answer;
            }
        }
        // phpcs:enable Magento2.Functions.DiscouragedFunction, Magento2.Exceptions.TryProcessSystemResources
    }
}
